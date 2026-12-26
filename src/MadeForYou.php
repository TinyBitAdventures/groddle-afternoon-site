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
 * Made for you (I838, Austin 2026-12-25: "a sample request for a unique clothing item made only for them [...] a
 * way to take in a prompt/description from them. Make a place to send followup revisions as items come back";
 * "Only one clothing item slot per tester"; ours, Glitch had nothing like it). A tester describes one piece of
 * clothing in their Look window; Austin has it drawn and sends it back; they look at it on their own Glitch, ask
 * for changes, and keep the one they like. Nothing reaches a player that an administrator did not send, so there
 * is nothing else to moderate.
 *
 * - Who: the Testers' Lab's own gate (TesterLab::access eligible).
 * - One slot a login, whatever its characters (the UNIQUE slot_login; NULL once a request is taken back or
 *   declined, which frees it). A kept piece holds the slot for good.
 * - The piece belongs to the character who asked: `for` on GET made says whose, and the game draws it on nobody
 *   else (js/made-for-you.js), so a look naming another player's piece wears nothing.
 * - NOTES_MAX notes from the player a request, after the first words. A note on a piece sends it back to waiting.
 *
 * A gift (Austin 2026-12-25: "as an admin I'd like to be able to add custom sets to any player with or without a
 * free slot [...] with various versions to sample and try on") is a set an administrator sends to one character,
 * tester or not. It takes no slot, every version of it may be worn, changed at will, and the player can write back
 * the same way. groddle/v1/me says `madeForYou` when a character has one, so the game shows the tab without the Lab.
 *
 * The Testers' Lab's lab coats (Austin 2026-12-26) are worn the same way but are no request: they come with the game
 * (its js/lab-coats.js) under numbers from LAB_COATS_FROM, for any tester. worn() is the only place that needs them.
 *
 * States: waiting (for us), ready (a piece to look at), kept, declined, cancelled.
 *
 *   GET  clothing/mine                {"allowed","request","gifts": [Request]}: gifts are this character's own
 *   POST clothing/mine {text}         201: the first words, the slot taken
 *   POST clothing/mine/note {text, gift?}  a change to a piece, or something forgotten; `gift` a gift's id
 *   POST clothing/mine/keep {piece}   this version is the one
 *   POST clothing/mine/cancel         before anything has come back
 *   GET  clothing/made/{id}           {"id","name","for","svg"}: a kept piece or a gift's to anyone, any other to its login and administrators
 *   GET  admin/clothing/requests      {"requests"}: open ones first
 *   POST admin/clothing/requests/{id} {act: "send", svg, name?, note?} | {act: "decline", note} | {act: "withdraw"} (a gift)
 *   POST admin/clothing/gifts {player: id, name or "#report", title, note?, pieces: [{svg, name?}]}  201 {"id","player"}
 *
 *   Request: {id, gift, title, state, character, here, notesLeft, kept, lines: [{id, kind: ask|note|piece|answer, text, name, at}]}
 *   (`here`: the character playing is the one who asked)
 */
final readonly class MadeForYou
{
    public const TABLE = 'groddle_made_requests';
    public const LINES = 'groddle_made_lines';
    public const TEXT_MIN = 10;
    public const TEXT_MAX = 600;
    public const NOTES_MAX = 6;
    public const NAME_MAX = 48;
    /** The most versions one gift starts with. */
    public const GIFT_PIECES = 8;
    /** The Lab's coats: LAB_COATS of them, numbered from the next one up (the game's js/lab-coats.js). */
    public const LAB_COATS_FROM = 1_000_000_000_000;
    public const LAB_COATS = 4;
    public const NOT_ALLOWED = 'Made for you is open to testers with over 25 report points.';
    private const BASE = '/groddle/v1/clothing';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, self::BASE . '/mine', policy: new Policy(Access::SignedIn))]
    public function mine(Request $request): Response
    {
        $me = $this->me();
        return self::fresh(Response::json($this->answer($me)));
    }

    #[Route(Method::Post, self::BASE . '/mine', policy: new Policy(Access::SignedIn))]
    public function ask(Request $request): Response
    {
        $me = $this->tester();
        $text = self::words($request->json()['text'] ?? null);
        $this->limit($me);
        $db = $this->minn->db;
        $now = gmdate('Y-m-d H:i:s');
        $login = (new Logins($db))->loginOf($me);
        // The unique slot_login decides, however many windows ask at once.
        if ($db->execute('INSERT IGNORE INTO ' . $db->table(self::TABLE) . " (user_id, login_id, slot_login, state, created_at, updated_at) VALUES (?, ?, ?, 'waiting', ?, ?)", [$me, $login, $login, $now, $now]) !== 1) {
            throw new RestError('made_slot_used', 'Your slot is already in use.', 409);
        }
        self::line($db, $db->insertId(), 'ask', $me, $text);
        return self::fresh(Response::json($this->answer($me), 201));
    }

    #[Route(Method::Post, self::BASE . '/mine/{act:note|keep|cancel}', policy: new Policy(Access::SignedIn))]
    public function change(Request $request, string $act): Response
    {
        $gift = (int) ($request->json()['gift'] ?? 0);
        $me = $gift > 0 ? $this->me() : $this->tester();
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        if ($gift > 0 && $act !== 'note') {
            throw new RestError('made_gift', 'That one is yours already. Wear any version you like.', 409);
        }
        $row = ($gift > 0 ? $db->row("SELECT * FROM {$t} WHERE id = ? AND gift = 1 AND user_id = ? AND state <> 'cancelled'", [$gift, $me]) : $this->held($me)) ?? throw new RestError('made_none', 'There is no request in your slot.', 404);
        $id = (int) $row['id'];
        $now = gmdate('Y-m-d H:i:s');
        if ($act === 'note') {
            $text = self::words($request->json()['text'] ?? null, 3);
            $this->limit($me);
            if (!in_array($row['state'], ['waiting', 'ready'], true)) {
                throw new RestError('made_kept', 'You kept this one, so it is finished.', 409);
            }
            if ($this->notesLeft($id) < 1) {
                throw new RestError('made_notes', 'That was the last change for this one. Keep the version you like best.', 409);
            }
            self::line($db, $id, 'note', $me, $text);
            $db->execute("UPDATE {$t} SET state = 'waiting', updated_at = ? WHERE id = ? AND state IN ('waiting', 'ready')", [$now, $id]);
        } elseif ($act === 'keep') {
            $piece = (int) ($request->json()['piece'] ?? 0);
            if ($piece <= 0 || $db->value('SELECT 1 FROM ' . $db->table(self::LINES) . " WHERE id = ? AND request_id = ? AND kind = 'piece'", [$piece, $id]) === null) {
                throw new RestError('made_no_piece', 'That version is not one of yours.', 404);
            }
            if ($db->execute("UPDATE {$t} SET state = 'kept', kept_piece = ?, updated_at = ? WHERE id = ? AND state IN ('waiting', 'ready')", [$piece, $now, $id]) !== 1) {
                throw new RestError('made_kept', 'You kept this one already.', 409);
            }
        } else {
            if (self::pieces($db, $id) > 0 || $db->execute("UPDATE {$t} SET state = 'cancelled', slot_login = NULL, updated_at = ? WHERE id = ? AND state = 'waiting'", [$now, $id]) !== 1) {
                throw new RestError('made_started', 'A piece has already been made for this one. Ask for changes instead.', 409);
            }
        }
        return self::fresh(Response::json($this->answer($me)));
    }

    #[Route(Method::Get, self::BASE . '/made/{id:[0-9]{1,18}}', policy: new Policy(Access::Public))]
    public function made(Request $request, string $id): Response
    {
        $db = $this->minn->db;
        $row = $db->row('SELECT l.id, l.name, l.svg, r.user_id, r.login_id, r.kept_piece, r.gift FROM ' . $db->table(self::LINES) . ' l JOIN ' . $db->table(self::TABLE) . " r ON r.id = l.request_id WHERE l.id = ? AND l.kind = 'piece' AND r.state <> 'cancelled'", [(int) $id]);
        $kept = $row !== null && ((int) $row['gift'] === 1 || (int) $row['kept_piece'] === (int) $row['id']);
        if (!$kept) {
            $me = (int) ($this->minn->user()?->id ?? 0);
            if ($row === null || $me <= 0 || ((new Logins($db))->loginOf($me) !== (int) $row['login_id'] && !Player::isAdmin($db, $me))) {
                throw new RestError('made_not_found', 'There is no such piece.', 404);
            }
        }
        $r = Response::json(['id' => (int) $row['id'], 'name' => (string) $row['name'], 'for' => (int) $row['user_id'], 'svg' => (string) $row['svg']]);
        // A version never changes, but who may see one does until it is kept.
        return $kept ? $r->withHeader('Cache-Control', 'private, max-age=86400') : self::fresh($r);
    }

    #[Route(Method::Get, '/groddle/v1/admin/clothing/requests', policy: new Policy(Access::Cap, Team::CAP))]
    public function requests(Request $request): Response
    {
        $db = $this->minn->db;
        $rows = $db->rows('SELECT * FROM ' . $db->table(self::TABLE) . " WHERE state <> 'cancelled' ORDER BY FIELD(state, 'waiting', 'ready', 'kept', 'declined'), updated_at DESC LIMIT 200");
        $names = (new Characters($db))->namesOf(array_values(array_unique(array_map(static fn (array $r): int => (int) $r['user_id'], $rows))));
        return self::fresh(Response::json(['requests' => array_map(fn (array $r): array => $this->shape($r, $names, 0) + ['player' => (int) $r['user_id'], 'updatedAt' => SaveShape::time((string) $r['updated_at'])], $rows)]));
    }

    #[Route(Method::Post, '/groddle/v1/admin/clothing/requests/{id:[0-9]{1,18}}', policy: new Policy(Access::Cap, Team::CAP))]
    public function decide(Request $request, string $id): Response
    {
        $b = $request->json();
        $text = static fn (string $k): string => is_string($b[$k] ?? null) ? $b[$k] : '';
        self::act($this->minn->db, (int) $id, $text('act'), $text('svg'), $text('note'), $text('name'), (int) ($this->minn->user()?->id ?? 0));
        return self::fresh(Response::json(['id' => (int) $id, 'done' => $text('act')]));
    }

    #[Route(Method::Post, '/groddle/v1/admin/clothing/gifts', policy: new Policy(Access::Cap, Team::CAP))]
    public function give(Request $request): Response
    {
        $b = $request->json();
        $pieces = is_array($b['pieces'] ?? null) ? array_values(array_filter($b['pieces'], 'is_array')) : [];
        return self::fresh(Response::json(self::gift($this->minn->db, $b['player'] ?? '', is_string($b['title'] ?? null) ? $b['title'] : '', is_string($b['note'] ?? null) ? $b['note'] : '', $pieces, (int) ($this->minn->user()?->id ?? 0)), 201));
    }

    /**
     * A set for one character, from the route above and bin/made-for-you.php: every drawing is checked before
     * anything is written. The note goes with the first version.
     *
     * @param list<array{svg?: mixed, name?: mixed}> $pieces
     * @return array{id: int, player: array{id: int, name: string}, pieces: list<int>}
     */
    public static function gift(Db $db, mixed $player, string $title, string $note, array $pieces, int $by): array
    {
        [$to, $name] = self::playerOf($db, $player);
        $title = trim(mb_substr(trim($title), 0, self::NAME_MAX));
        if ($title === '') {
            throw new RestError('made_title', 'Give the set a name.', 400);
        }
        if ($pieces === [] || count($pieces) > self::GIFT_PIECES) {
            throw new RestError('made_pieces', 'Send 1 to ' . self::GIFT_PIECES . ' drawings.', 400);
        }
        foreach ($pieces as $i => $p) {
            $why = BuilderOps::outfitRefusal(is_string($p['svg'] ?? null) ? $p['svg'] : '');
            if ($why !== null) {
                throw new RestError('made_refused', 'Drawing ' . ($i + 1) . ': ' . $why, 422);
            }
        }
        $now = gmdate('Y-m-d H:i:s');
        $db->execute('INSERT INTO ' . $db->table(self::TABLE) . " (user_id, login_id, slot_login, gift, title, state, created_at, updated_at) VALUES (?, ?, NULL, 1, ?, 'ready', ?, ?)", [$to, (new Logins($db))->loginOf($to), $title, $now, $now]);
        $id = $db->insertId();
        $lines = [];
        foreach ($pieces as $i => $p) {
            $lines[] = self::line($db, $id, 'piece', $by, $i === 0 ? trim(mb_substr(trim($note), 0, self::TEXT_MAX)) : '', self::pieceName($p['svg'], is_string($p['name'] ?? null) ? $p['name'] : ''), $p['svg']);
        }
        AdminConsole::recordAction($db, $by, $to, 'clothes', ['text' => 'gave them a set of clothes: ' . $title], 'stored');
        return ['id' => $id, 'player' => ['id' => $to, 'name' => $name], 'pieces' => $lines];
    }

    /** A character by id, exact name, or "#<report>" (whoever sent it). @return array{0: int, 1: string} */
    private static function playerOf(Db $db, mixed $who): array
    {
        $who = trim(is_scalar($who) ? (string) $who : '');
        $id = 0;
        if (preg_match('/^#(\d{1,9})$/', $who, $m) === 1) {
            $id = (int) $db->value('SELECT player_user_id FROM ' . $db->table(TicketStore::TABLE) . ' WHERE id = ?', [(int) $m[1]]);
        } elseif (ctype_digit($who)) {
            $id = (int) $who;
        } elseif ($who !== '') {
            $id = (int) $db->value('SELECT user_id FROM ' . $db->table(Characters::TABLE) . ' WHERE name_key = ?', [strtolower($who)]);
        }
        $name = $id > 0 ? ((new Characters($db))->namesOf([$id])[$id] ?? null) : null;
        if ($name === null) {
            throw new RestError('made_no_player', 'No character goes by that. Use their exact name, their id, or a report\'s number like #12.', 404);
        }
        return [$id, $name];
    }

    /** The name a piece goes by: the one given, else the drawing's own. */
    private static function pieceName(string $svg, string $name): string
    {
        if (trim($name) === '' && preg_match('/<svg\b[^>]*\bdata-name="([^"]*)"/', $svg, $m) === 1) {
            $name = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        return trim(mb_substr(trim($name), 0, self::NAME_MAX)) ?: 'Your piece';
    }

    /**
     * The piece a character's save says it wears (the game's js/made-for-you.js: {on, worn}), if it is one of theirs
     * to wear and the window that puts it on is theirs too: a set's, the kept one with the Lab's switch on, or for a
     * tester one of the Lab's coats. Else 0.
     */
    public static function worn(Db $db, int $user, mixed $slice): int
    {
        $id = is_array($slice) && is_int($slice['worn'] ?? null) ? $slice['worn'] : 0;
        if ($id <= 0) {
            return 0;
        }
        if ($id > self::LAB_COATS_FROM) {
            return $id <= self::LAB_COATS_FROM + self::LAB_COATS && TesterLab::access($db, $user)['eligible'] ? $id : 0;
        }
        $row = $db->row('SELECT r.gift, r.kept_piece FROM ' . $db->table(self::LINES) . ' l JOIN ' . $db->table(self::TABLE) . " r ON r.id = l.request_id WHERE l.id = ? AND l.kind = 'piece' AND r.user_id = ? AND r.state <> 'cancelled'", [$id, $user]);
        if ($row === null) {
            return 0;
        }
        return (int) $row['gift'] === 1 || ((int) $row['kept_piece'] === $id && (($slice['on'] ?? null) === true || self::given($db, $user))) ? $id : 0;
    }

    /** Whether this character has been given a set (groddle/v1/me `madeForYou`). */
    public static function given(Db $db, int $user): bool
    {
        return $user > 0 && $db->value('SELECT 1 FROM ' . $db->table(self::TABLE) . " WHERE user_id = ? AND gift = 1 AND state <> 'cancelled' LIMIT 1", [$user]) !== null;
    }

    /** What an administrator does to a request, from the route above and bin/made-for-you.php: send a piece, or decline. */
    public static function act(Db $db, int $id, string $act, string $svg, string $note, string $name, int $by): int
    {
        $t = $db->table(self::TABLE);
        $row = $db->row("SELECT id, user_id, state, gift FROM {$t} WHERE id = ?", [$id]) ?? throw new RestError('made_none', 'There is no such request.', 404);
        if (!in_array($row['state'], ['waiting', 'ready'], true)) {
            throw new RestError('made_closed', 'That request is ' . $row['state'] . '.', 409);
        }
        $note = trim(mb_substr(trim($note), 0, self::TEXT_MAX));
        $now = gmdate('Y-m-d H:i:s');
        if ($act === 'withdraw' && (int) $row['gift'] === 1) {
            $db->execute("UPDATE {$t} SET state = 'cancelled', updated_at = ? WHERE id = ?", [$now, $id]);
            $line = 0;
        } elseif ($act === 'decline') {
            if ($note === '') {
                throw new RestError('made_note', 'Say why, so they know what to ask for next time.', 400);
            }
            if (self::pieces($db, $id) > 0) {
                throw new RestError('made_started', 'They already have a piece to choose. Send another version instead.', 409);
            }
            $db->execute("UPDATE {$t} SET state = 'declined', slot_login = NULL, updated_at = ? WHERE id = ?", [$now, $id]);
            $line = self::line($db, $id, 'answer', $by, $note);
        } elseif ($act === 'send') {
            $why = BuilderOps::outfitRefusal($svg);
            if ($why !== null) {
                throw new RestError('made_refused', $why, 422);
            }
            $line = self::line($db, $id, 'piece', $by, $note, self::pieceName($svg, $name), $svg);
            $db->execute("UPDATE {$t} SET state = 'ready', updated_at = ? WHERE id = ? AND state IN ('waiting', 'ready')", [$now, $id]);
        } else {
            throw new RestError('made_act', 'Send act "send" or "decline".', 400);
        }
        AdminConsole::recordAction($db, $by, (int) $row['user_id'], 'clothes', ['text' => ['send' => 'sent a piece made for them', 'withdraw' => 'took back a set of clothes', 'decline' => 'declined their clothing request'][$act]], 'stored');
        return $line;
    }

    /** PURE: what a player wrote, tidied, or a refusal. */
    public static function words(mixed $raw, int $min = self::TEXT_MIN): string
    {
        $s = is_string($raw) && mb_check_encoding($raw, 'UTF-8') ? $raw : '';
        $s = trim((string) preg_replace(['/\r\n?/', '/[\x00-\x09\x0b-\x1f\x7f\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2060}-\x{2069}]/u', '/\n{3,}/'], ["\n", ' ', "\n\n"], $s));
        if (mb_strlen($s) < $min) {
            throw new RestError('made_short', 'Say a little more, so it can be drawn.', 400);
        }
        if (mb_strlen($s) > self::TEXT_MAX) {
            throw new RestError('made_long', 'That is a little long: at most ' . self::TEXT_MAX . ' characters.', 400);
        }
        return $s;
    }

    /** @return array{allowed: bool, request: array<string, mixed>|null, gifts: list<array<string, mixed>>} */
    private function answer(int $me): array
    {
        $db = $this->minn->db;
        // The one in the slot, or a declined one until they ask again.
        $row = $db->row('SELECT * FROM ' . $db->table(self::TABLE) . " WHERE login_id = ? AND gift = 0 AND state <> 'cancelled' ORDER BY id DESC LIMIT 1", [(new Logins($db))->loginOf($me)]);
        $gifts = $db->rows('SELECT * FROM ' . $db->table(self::TABLE) . " WHERE user_id = ? AND gift = 1 AND state <> 'cancelled' ORDER BY id DESC LIMIT 20", [$me]);
        return [
            'allowed' => TesterLab::access($db, $me)['eligible'],
            'request' => $row === null ? null : $this->shape($row, (new Characters($db))->namesOf([(int) $row['user_id']]), $me),
            'gifts' => array_map(fn (array $g): array => $this->shape($g, [], $me), $gifts),
        ];
    }

    /** @param array<string, mixed> $row @param array<int, string> $names @return array<string, mixed> */
    private function shape(array $row, array $names, int $me): array
    {
        $db = $this->minn->db;
        $id = (int) $row['id'];
        $lines = $db->rows('SELECT id, kind, body, name, created_at FROM ' . $db->table(self::LINES) . ' WHERE request_id = ? ORDER BY id', [$id]);
        return [
            'id' => $id,
            'gift' => (int) $row['gift'] === 1,
            'title' => (string) $row['title'],
            'state' => (string) $row['state'],
            'character' => (string) ($names[(int) $row['user_id']] ?? ''),
            'here' => (int) $row['user_id'] === $me,
            'notesLeft' => max(0, self::NOTES_MAX - count(array_filter($lines, static fn (array $l): bool => $l['kind'] === 'note'))),
            'kept' => (int) $row['kept_piece'],
            'lines' => array_map(static fn (array $l): array => ['id' => (int) $l['id'], 'kind' => (string) $l['kind'], 'text' => (string) $l['body'], 'name' => (string) $l['name'], 'at' => SaveShape::time((string) $l['created_at'])], $lines),
        ];
    }

    /** The request in this login's slot. @return array<string, mixed>|null */
    private function held(int $me): ?array
    {
        $db = $this->minn->db;
        return $db->row('SELECT * FROM ' . $db->table(self::TABLE) . ' WHERE slot_login = ?', [(new Logins($db))->loginOf($me)]);
    }

    private static function pieces(Db $db, int $id): int
    {
        return (int) $db->value('SELECT COUNT(*) FROM ' . $db->table(self::LINES) . " WHERE request_id = ? AND kind = 'piece'", [$id]);
    }

    private function notesLeft(int $id): int
    {
        $db = $this->minn->db;
        return self::NOTES_MAX - (int) $db->value('SELECT COUNT(*) FROM ' . $db->table(self::LINES) . " WHERE request_id = ? AND kind = 'note'", [$id]);
    }

    private static function line(Db $db, int $request, string $kind, int $by, string $text, string $name = '', ?string $svg = null): int
    {
        $db->execute('INSERT INTO ' . $db->table(self::LINES) . ' (request_id, kind, user_id, body, name, svg, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$request, $kind, $by, $text, $name, $svg, gmdate('Y-m-d H:i:s')]);
        return $db->insertId();
    }

    private function me(): int
    {
        return $this->minn->user()?->id ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
    }

    private function tester(): int
    {
        $me = $this->me();
        if (!TesterLab::access($this->minn->db, $me)['eligible']) {
            throw new RestError('made_not_allowed', self::NOT_ALLOWED, 403);
        }
        return $me;
    }

    private function limit(int $me): void
    {
        $throttle = new Throttle($this->minn->db, 'groddle-afternoon.made-for-you', 20, 3600);
        if (($wait = $throttle->retryAfter((string) $me)) !== null || $throttle->hit((string) $me) > 20) {
            throw new RestError('made_rate', 'That is a lot of notes at once. Try again in a while.', 429, ['retryAfter' => $wait ?? 3600]);
        }
    }

    private static function fresh(Response $r): Response
    {
        return $r->withHeader('Cache-Control', 'private, no-store');
    }
}
