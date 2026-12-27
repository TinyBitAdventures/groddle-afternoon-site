<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * Notes on the shared ground (#891, Austin 2026-12-02, "as Glitch, with the filter and Report"). In the
 * original a note dropped on a street or at someone's home lay there for everyone, its title, contents
 * and last editor on the item itself (GameServerJS items/note.js onInputBoxResponse 228-260): anyone
 * there could Read it, its last editor (anyone, on a note nobody wrote) could Write on it (ok_states
 * in_location, 109/166; 126), and whoever picked it up first had it, words and all. The realtime server
 * (groddle-afternoon-server drops_notes.go) decides who is there and who asked first; the stack is a
 * ground drop like any other (LedgerDrop), and this keeps its words in the drop's own row (groddle_drops
 * tag), so a note can't be duplicated (one row, one take) or blanked (the words are stored with the
 * stack, not sent by a picker's game):
 *
 *   stored tag:  {"title":"…","body":"…","author":7,"copier"?:9,"remake"?:true}     author 0: nobody
 *   sent out:    {"title":"…","body":"…","author":{"id":7,"name":"Ada"}|null,"copier"?:{"id":9,"name":"Bo"},"remake"?:true}
 *
 * A copy (I202, the game's Copy verb on a note it can read): the game says so ("copied", and "copier"
 * when another player made it). The site never takes that word for the writer: a copy of Ada's note
 * keeps Ada as its writer only when Ada's very words are in the site's own records of notes left in
 * the open (NoteTrail::published: a note on the ground, a board's), and its copier is the dropper,
 * or the copier the game names when that copier's own copy is on record; else the dropper wrote it.
 *
 * The words: LedgerGift::text (as typed, no control characters, 150 / 1000 characters, note.js 246-247,
 * the word filter) after the realtime server's own filter. A filtered word shows as chat shows one.
 *
 * The writer (note.js last_editor): nobody on a blank note (onCreate) or the remake's own words; else
 * the dropper, unless the server says the game names another player and that player's very words reached
 * the dropper unchanged (a pickup off the ground, a take off a board, or any hand the site recorded with
 * the writer it found: a gift, a trade, a letter, an auction, a Butler parcel; NoteTrail), as a board pin
 * finds it (LedgerBoard::writer).
 *
 *   POST groddle/v1/ledger/drop/write   (the realtime server, signed) {"op":"drop-…","id":7,"title":"…","body":"…"}
 *        200 {"status":"settled","t":{…}} | 409 {"status":"refused","why":"gone|mine"}
 *   Write on, on a note lying on the ground: only its writer, or anyone on a note with no writer.
 *
 *   POST groddle/v1/drops/{id}/report  {"why":"…"}  (signed in)
 *        201 {"status":"reported","ticket":id} | 200 {"status":"already"} | 404 groddle_drop_no_note
 *   A player's report of a note on the ground is a ticket like any bug report or player report (G872:
 *   TicketStore, the game's Reports sheet, the console's Reports tab, /groddle-check), with the note's
 *   words and writer in it, never an IM; once a login a note (groddle_board_reports, the drop's id as its
 *   note id). The console's Boards tab (AdminBoards) lists ground notes beside board notes, reported
 *   first, and Remove takes one off the ground (remove).
 *
 * A load applies a note's missed drop or take to the stored save as a board's pin or take is applied
 * (LedgerBoard::apply: the note out of, or into, the street-furniture slice's carried notes with its words).
 */
final readonly class GroundNotes
{
    public const CLASS_ID = 'note';

    public const WRITE = '/groddle/v1/ledger/drop/write';

    /** A report's own words, at most. */
    public const WHY_MAX = 500;

    public function __construct(private Seams $minn)
    {
    }

    // —— The words ——

    /**
     * A note's words as the realtime server sends them with a drop, checked: title, body and the writer
     * the game names (0: the dropper), and whether they are the remake's own (the server's say).
     *
     * @return array{title: string, body: string, author: int, remake: bool, copied?: true, copier?: int}
     */
    public static function claim(mixed $t): array
    {
        $t = is_array($t) ? $t : [];
        $author = $t['author'] ?? 0;
        if (is_array($author)) {
            $author = $author['id'] ?? 0;
        }
        $copier = $t['copier'] ?? 0;
        if (is_array($copier)) {
            $copier = $copier['id'] ?? 0;
        }
        $out = [
            'title' => LedgerGift::text($t['title'] ?? '', LedgerBoard::TITLE, false),
            'body' => LedgerGift::text($t['body'] ?? '', LedgerBoard::BODY, true),
            'author' => is_int($author) && $author > 0 ? $author : 0,
            'remake' => ($t['remake'] ?? false) === true,
        ];
        // I202: the game's word that this is a copy, and who made it (checked in copier(), never believed alone).
        if (($t['copied'] ?? false) === true) {
            $out['copied'] = true;
            $out['copier'] = is_int($copier) && $copier > 0 ? $copier : 0;
        }
        return $out;
    }

    /**
     * PURE: who wrote a note dropped by $dropper: nobody on a blank note or the remake's words, else
     * LedgerBoard::writer ($reached: the named writer's words reached the dropper unchanged).
     */
    public static function writer(int $dropper, array $claim, bool $reached): int
    {
        if ($claim['title'] === '' && $claim['body'] === '') {
            return 0;
        }
        return LedgerBoard::writer($dropper, $claim['author'], $claim['remake'], $reached);
    }

    /** The tag a note's row keeps (JSON). $copier: who copied it (I202), only on a note somebody wrote. */
    public static function stored(string $title, string $body, int $author, bool $remake, int $copier = 0): string
    {
        $out = ['title' => $title, 'body' => $body, 'author' => $remake ? 0 : max(0, $author)];
        if (!$remake && $author > 0 && $copier > 0 && $copier !== $author) {
            $out['copier'] = $copier;
        }
        if ($remake) {
            $out['remake'] = true;
        }
        return (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * PURE: a stored tag as it goes out (a stack's "t"), the writer with their name; null when it is not one.
     *
     * @param array<int, string> $names
     * @return array{title: string, body: string, author: ?array{id: int, name: string}, remake?: bool}|null
     */
    public static function out(mixed $tag, array $names): ?array
    {
        $t = is_string($tag) ? json_decode($tag, true) : $tag;
        if (!is_array($t)) {
            return null;
        }
        $author = $t['author'] ?? 0;
        if (is_array($author)) {
            $author = $author['id'] ?? 0;
        }
        $remake = ($t['remake'] ?? false) === true;
        $id = !$remake && is_int($author) && $author > 0 ? $author : 0;
        $out = ['title' => is_string($t['title'] ?? null) ? $t['title'] : '', 'body' => is_string($t['body'] ?? null) ? $t['body'] : '',
            'author' => $id > 0 ? ['id' => $id, 'name' => $names[$id] ?? 'Someone'] : null];
        $copier = $id > 0 ? self::copierOf($t) : 0;
        if ($copier > 0) {
            $out['copier'] = ['id' => $copier, 'name' => $names[$copier] ?? 'Someone'];
        }
        if ($remake) {
            $out['remake'] = true;
        }
        return $out;
    }

    /** The writer a stored tag names (0: nobody). */
    public static function authorOf(mixed $tag): int
    {
        $t = is_string($tag) ? json_decode($tag, true) : $tag;
        $a = is_array($t) ? ($t['author'] ?? 0) : 0;
        if (is_array($a)) {
            $a = $a['id'] ?? 0;
        }
        return is_array($t) && ($t['remake'] ?? false) !== true && is_int($a) && $a > 0 ? $a : 0;
    }

    /** Who copied a note (I202), as a stored tag names them (0: it is no copy). */
    public static function copierOf(mixed $tag): int
    {
        $t = is_string($tag) ? json_decode($tag, true) : $tag;
        $c = is_array($t) ? ($t['copier'] ?? 0) : 0;
        if (is_array($c)) {
            $c = $c['id'] ?? 0;
        }
        return self::authorOf($t) > 0 && is_int($c) && $c > 0 ? $c : 0;
    }

    /** The players a stored tag names (its writer and its copier), for a names lookup. @return list<int> */
    public static function peopleOf(mixed $tag): array
    {
        return array_values(array_filter([self::authorOf($tag), self::copierOf($tag)]));
    }

    /** A stored tag as it goes out, with its writer's (and copier's) name looked up. */
    public static function outOne(Db $db, mixed $tag): ?array
    {
        $ids = self::peopleOf($tag);
        return self::out($tag, $ids !== [] ? (new Characters($db))->namesOf($ids) : []);
    }

    /**
     * A note as the game's carried notes hold it (LedgerBoard::apply's shape): the stored words, the
     * writer, when it was dropped.
     *
     * @return array{id: string, title: string, body: string, author: ?array{id: int, name: string}, remake: bool, at: int}
     */
    public static function asBoardNote(string $id, ?array $out, int $atMs): array
    {
        return ['id' => $id, 'title' => (string) ($out['title'] ?? ''), 'body' => (string) ($out['body'] ?? ''), 'author' => $out['author'] ?? null,
            'remake' => ($out['remake'] ?? false) === true, 'at' => $atMs];
    }

    /** Whether $writer's very words reached $poster off the ground: a note of theirs that $poster picked up. */
    public static function tookFromGround(Db $db, int $poster, int $writer, string $title, string $body): bool
    {
        $rows = $db->rows('SELECT tag FROM ' . $db->table(LedgerDrop::TABLE) . " WHERE taker_id = ? AND class_tsid = ? AND status = 'taken' ORDER BY taken_at DESC LIMIT 200", [$poster, self::CLASS_ID]);
        foreach ($rows as $r) {
            $t = json_decode((string) ($r['tag'] ?? ''), true);
            if (is_array($t) && self::authorOf($t) === $writer && ($t['title'] ?? null) === $title && ($t['body'] ?? null) === $body) {
                return true;
            }
        }
        return false;
    }

    /**
     * A note's drop settles (LedgerDrop::settle, the row about to be written): its stored tag, the
     * writer found. $claim is the server's (claim()). $copies: keep who copied it (I202; the ground,
     * where the stack shows it to everyone there).
     */
    public static function settledTag(Db $db, int $dropper, array $claim, bool $copies = false): string
    {
        $reached = $claim['author'] > 0 && $claim['author'] !== $dropper && LedgerBoard::reachedBy($db, $dropper, $claim['author'], $claim['title'], $claim['body']);
        $writer = self::writer($dropper, $claim, $reached);
        return self::stored($claim['title'], $claim['body'], $writer, $claim['remake'], $copies ? self::copier($db, $dropper, $writer, $claim) : 0);
    }

    /**
     * I202: who copied a note being dropped: none unless the game says it is a copy of a note the site
     * credits to somebody else; then the copier the game names when that copier's own copy of these
     * very words is on record (NoteTrail::published), else the dropper.
     */
    public static function copier(Db $db, int $dropper, int $writer, array $claim): int
    {
        if (!($claim['copied'] ?? false) || $writer <= 0 || $writer === $dropper) {
            return 0;
        }
        $named = (int) ($claim['copier'] ?? 0);
        if ($named > 0 && $named !== $writer && $named !== $dropper && NoteTrail::published($db, $writer, $claim['title'], $claim['body'], $named)) {
            return $named;
        }
        return $dropper;
    }

    // —— Write on ——

    #[Route(Method::Post, self::WRITE, policy: new Policy(Access::Public))]
    public function writeRoute(Request $request): Response
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', self::WRITE, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $body = json_decode($request->body, true);
        $op = is_array($body) ? ($body['op'] ?? null) : null;
        $id = is_array($body) ? ($body['id'] ?? null) : null;
        if (!LedgerDrop::opId($op) || !is_int($id) || $id <= 0) {
            throw new RestError('groddle_ledger_invalid', 'Not a write.', 400);
        }
        $title = LedgerGift::text($body['title'] ?? '', LedgerBoard::TITLE, false);
        $text = LedgerGift::text($body['body'] ?? '', LedgerBoard::BODY, true);
        $db = $this->minn->db;
        $out = Ledger::atomically($db, fn () => self::write($db, Ledger::fromSeams($this->minn), $op, $id, $title, $text, time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /**
     * PURE: whether $id may write on a note whose row is $row (status, class, count, tag): '' when they may,
     * else why ('gone': not a note of one on the ground; 'mine': someone else wrote it, note.js:126).
     */
    public static function mayWrite(?array $row, int $id): string
    {
        if ($row === null || ($row['status'] ?? '') !== 'ground' || ($row['class_tsid'] ?? '') !== self::CLASS_ID || (int) ($row['count'] ?? 0) !== 1) {
            return 'gone';
        }
        $author = self::authorOf($row['tag'] ?? null);
        return $author === 0 || $author === $id ? '' : 'mine';
    }

    /** @return array{status: string, why?: string, t?: array} */
    public static function write(Db $db, Ledger $ledger, string $op, int $id, string $title, string $body, int $now): array
    {
        $drops = $db->table(LedgerDrop::TABLE);
        $row = $db->row("SELECT status, class_tsid, count, tag FROM {$drops} WHERE id = ? FOR UPDATE", [$op]);
        $why = self::mayWrite($row, $id);
        if ($why !== '') {
            return ['status' => 'refused', 'why' => $why];
        }
        // note.js onInputBoxResponse 240-252: the words, and its writer is now this player.
        $tag = self::stored($title, $body, $id, false);
        $db->execute("UPDATE {$drops} SET tag = ? WHERE id = ?", [$tag, $op]);
        $ledger->log($id, 'note_write', ['drop' => $op, 'title' => mb_substr($title, 0, 80)], $now);
        return ['status' => 'settled', 't' => self::outOne($db, $tag)];
    }

    // —— A load (Ledger::catchUp) ——

    /** A note's drop or a take of it (drop-<16 hex>, -t), as Ledger::catchUp sees its trade id. */
    public static function isNoteOp(Db $db, string $trade): bool
    {
        if (preg_match('/^(drop-[0-9a-f]{16})(-t)?$/', $trade, $m) !== 1) {
            return false;
        }
        return $db->value('SELECT 1 FROM ' . $db->table(LedgerDrop::TABLE) . ' WHERE id = ? AND class_tsid = ? AND count <= 1', [$m[1], self::CLASS_ID]) !== null;
    }

    /** Applies one pending note drop or take to a stored save: the note out of, or into, the carried notes with its words. */
    public static function catchUp(Db $db, array $entries, int $user, array $p): array
    {
        $trade = $p['trade'];
        $took = str_ends_with($trade, '-t');
        $id = $took ? substr($trade, 0, -2) : $trade;
        $r = $db->row('SELECT tag, created_at FROM ' . $db->table(LedgerDrop::TABLE) . ' WHERE id = ?', [$id]);
        if ($r === null) {
            return LedgerMath::applyTrade($entries, $trade, $p['gave'], $p['got']);
        }
        $note = self::asBoardNote($id, self::outOne($db, $r['tag'] ?? null), (int) (strtotime((string) $r['created_at'] . ' UTC') * 1000));
        return LedgerBoard::apply($entries, $trade, $took ? 'took' : 'pinned', $note, $user);
    }

    // —— Report ——

    #[Route(Method::Post, '/groddle/v1/drops/{id:drop-[0-9a-f]{16}}/report', policy: new Policy(Access::SignedIn))]
    public function report(Request $request, string $id): Response
    {
        $user = $this->minn->user();
        if ($user === null) {
            throw new RestError('groddle_feedback_signed_out', 'Sign in to send us feedback.', 401);
        }
        $db = $this->minn->db;
        $row = $db->row('SELECT id, dropper_id, street, class_tsid, count, tag, status FROM ' . $db->table(LedgerDrop::TABLE) . ' WHERE id = ?', [$id]);
        if ($row === null || $row['class_tsid'] !== self::CLASS_ID || $row['status'] !== 'ground') {
            throw new RestError('groddle_drop_no_note', 'That note is no longer here.', 404);
        }
        $reports = $db->table(LedgerBoard::REPORTS);
        // Once a login a note (Logins): another character of the same login has already reported it.
        if ($db->value("SELECT 1 FROM {$reports} WHERE note_id = ? AND reporter_id IN (?) LIMIT 1", [$id, (new Logins($db))->siblings($user->id)]) !== null) {
            return Response::json(['status' => 'already']);
        }
        $store = new TicketStore($db);
        $now = time();
        if ($store->openedSince($user->id, BugReports::WINDOW, $now) >= BugReports::PER_WINDOW || $store->openedSince($user->id, 86400, $now) >= BugReports::PER_DAY) {
            throw new RestError('groddle_feedback_slow', 'Thanks! You have sent a few reports just now. Try again in a little while.', 429);
        }
        $body = $request->json();
        $why = BugReports::clean(is_string($body['why'] ?? null) ? $body['why'] : '', self::WHY_MAX, true);
        $street = (string) $row['street'];
        $dropper = (int) $row['dropper_id'];
        $owner = LedgerDrop::placeOwner($street);
        $names = (new Characters($db))->namesOf(array_values(array_unique(array_filter([$dropper, $owner]))));
        $label = self::placeLabel($street, (new LedgerBoard($this->minn))->streetIndex(), $names);
        $note = self::outOne($db, $row['tag'] ?? null) ?? ['title' => '', 'body' => '', 'author' => null];
        $message = self::reportMessage($label, $id, $note, $names[$dropper] ?? 'Someone', $why);
        $context = BugReports::context(['street' => $street, 'streetName' => $label, 'page' => "ground-note:{$id}"]);
        $ticket = $store->open($user->id, $message, $context, $now);
        if ($ticket <= 0) {
            throw new RestError('groddle_feedback_failed', 'That didn\'t send. Try again in a moment.', 500);
        }
        $db->execute("INSERT IGNORE INTO {$reports} (note_id, reporter_id, ticket_id, created_at) VALUES (?, ?, ?, ?)", [$id, $user->id, $ticket, gmdate('Y-m-d H:i:s', $now)]);
        return Response::json(['status' => 'reported', 'ticket' => $ticket], 201);
    }

    /**
     * PURE: a report's first message (its first line is the ticket's subject): where, the note's words,
     * who wrote it and who dropped it, and why (the reporter's own, when given). Never an IM.
     *
     * @param array{title: string, body: string, author: ?array{id: int, name: string}, remake?: bool} $note
     */
    public static function reportMessage(string $label, string $id, array $note, string $dropper, string $why): string
    {
        $by = ($note['remake'] ?? false) === true ? 'the remake' : (($note['author']['name'] ?? '') !== '' ? $note['author']['name'] . ' (#' . $note['author']['id'] . ')' : 'nobody (a blank note)');
        $lines = ["Reporting a note on the ground in {$label}", '', 'Title: ' . ($note['title'] === '' ? '(none)' : $note['title']), "Written by: {$by}", "Dropped by: {$dropper}", '',
            $note['body'] === '' ? '(The note is blank.)' : $note['body'], ''];
        $lines[] = $why === '' ? 'Why: (no reason given)' : "Why: {$why}";
        $lines[] = "Note: {$id}";
        $lines[] = 'An administrator can take it off the ground in the console\'s Boards tab (Remove).';
        return mb_substr(implode("\n", $lines), 0, BugReports::MAX_MESSAGE);
    }

    /**
     * PURE: where a ground note lies, in words: the street's name, or a home as "<owner>'s home" (the
     * site's street names: HOME-7, HOUSE-7, HOUSE-7-1, TOWER-7-2; APT-7-1: HomeKinds::ofStreet).
     *
     * @param array<string, array<string, mixed>> $streets
     */
    public static function placeLabel(string $street, array $streets, array $names = []): string
    {
        if (preg_match('/^(HOME|HOUSE|TOWER)-([1-9][0-9]{0,17})(?:-([0-9]))?$/', $street, $m) === 1) {
            $owner = (int) $m[2];
            $who = isset($names[$owner]) ? "{$names[$owner]}'s" : "player #{$owner}'s";
            return match ($m[1]) {
                'HOME' => "{$who} home street",
                'HOUSE' => "{$who} house",
                default => "{$who} Tower",
            };
        }
        $room = HomeKinds::ofStreet($street);
        if ($room !== null) {
            return (isset($names[$room['owner']]) ? "{$names[$room['owner']]}'s" : "player #{$room['owner']}'s") . ' ' . HomeKinds::noun($room['kind']);
        }
        $g = preg_replace('/^L/', 'G', $street);
        return (string) ($streets[$street]['label'] ?? $streets[$g]['label'] ?? $street);
    }

    // —— The console (AdminBoards) ——

    /**
     * Notes on the ground (and those taken or removed) as the console's Boards tab lists them, with
     * the reports on each: rows shaped as AdminBoards::row's.
     *
     * @return list<array<string, mixed>>
     */
    public static function consoleRows(Db $db, string $show, array $streets, int $max): array
    {
        $t = $db->table(LedgerDrop::TABLE);
        $r = $db->table(LedgerBoard::REPORTS);
        $where = match ($show) {
            'reported' => 'n > 0',
            'all' => '1 = 1',
            default => "status = 'ground'",
        };
        $rows = $db->rows("SELECT * FROM (SELECT d.id, d.street, d.dropper_id, d.tag, d.status, d.created_at, (SELECT COUNT(*) FROM {$r} WHERE note_id = d.id) AS n FROM {$t} d WHERE d.class_tsid = ? AND d.count <= 1) x WHERE {$where} ORDER BY (status = 'ground' AND n > 0) DESC, created_at DESC, id DESC LIMIT " . max(1, $max), [self::CLASS_ID]);
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['dropper_id'];
            array_push($ids, ...self::peopleOf($row['tag'] ?? null));
            $ids[] = LedgerDrop::placeOwner((string) $row['street']);
        }
        $ids = array_values(array_unique(array_filter($ids)));
        $names = $ids === [] ? [] : (new Characters($db))->namesOf($ids);
        return array_map(static fn (array $row): array => self::consoleRow($row, $names, $streets), $rows);
    }

    /**
     * PURE: one ground note as the console lists it (AdminBoards::row's shape; status "pinned" while it
     * lies on the ground, so the console offers Remove).
     *
     * @param array<string, mixed> $row
     * @param array<int, string> $names
     * @param array<string, array<string, mixed>> $streets
     * @return array<string, mixed>
     */
    public static function consoleRow(array $row, array $names, array $streets): array
    {
        $note = self::out($row['tag'] ?? null, $names) ?? ['title' => '', 'body' => '', 'author' => null];
        $dropper = (int) $row['dropper_id'];
        $street = (string) $row['street'];
        return [
            'id' => (string) $row['id'],
            'street' => ['tsid' => $street, 'label' => self::placeLabel($street, $streets, $names) . ' (on the ground)'],
            'title' => $note['title'],
            'body' => $note['body'],
            'author' => $note['author'],
            'remake' => ($note['remake'] ?? false) === true,
            'poster' => $dropper > 0 ? ['id' => $dropper, 'name' => $names[$dropper] ?? "#{$dropper}"] : null,
            'status' => match ((string) $row['status']) {
                'ground' => 'pinned',
                'removed' => 'removed',
                default => 'taken',
            },
            'reports' => max(0, (int) ($row['n'] ?? 0)),
            'at' => (int) (strtotime((string) $row['created_at'] . ' UTC') * 1000),
            'ground' => true,
        ];
    }

    /**
     * An administrator's Remove of a note on the ground (AdminBoards::remove): marked removed at the
     * site (the row stays, for the record; nobody's take of it settles from now on) and taken off the
     * ground for everyone there by the realtime server (drop_remove). Nothing goes back to anyone.
     * Returns the row as it was, or null when it is no longer on the ground.
     *
     * @return array<string, mixed>|null
     */
    public static function remove(Db $db, Ledger $ledger, string $id, int $admin, int $now): ?array
    {
        $t = $db->table(LedgerDrop::TABLE);
        return Ledger::atomically($db, function () use ($db, $ledger, $t, $id, $admin, $now): ?array {
            $row = $db->row("SELECT id, street, dropper_id, class_tsid, count, tag, status, created_at FROM {$t} WHERE id = ? FOR UPDATE", [$id]);
            if ($row === null || $row['status'] !== 'ground' || $row['class_tsid'] !== self::CLASS_ID) {
                return null;
            }
            $db->execute("UPDATE {$t} SET status = 'removed', why = 'removed', taker_id = 0, taken_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s', $now), $id]);
            $ledger->log((int) $row['dropper_id'], 'note_removed', ['drop' => $id, 'by' => $admin], $now);
            return $row;
        });
    }
}
