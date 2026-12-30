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
 * A Group Hall's Bookcase and its charter wall (lane hallbooks1203, idea I270: clubs running a
 * "university" or a "historical society" wanted to publish little papers again, keep a reading room,
 * grant degrees and keep a list of their members' publications). All of it is ours: Glitch had no
 * books, no bookcase you could shelve in and no charter wall (inventions: hall-books, hall-charter).
 * What it echoes: a group's levels had a name of their own the administrators chose ("label_single",
 * GameServerJS groups/group.js 46-58), and a Notice Board kept notes for everyone on its street
 * (bag_notice_board.js; LedgerBoard here).
 *
 * The hall is its group's: the built row of groddle_group_halls for the hall job (LedgerHall), and
 * only the group's members may use what is in it (pols_canEnter, locations/inc_pols.js 286-349).
 * The game offers these on the hall's street only (js/features/hall-books-feature.js); the site
 * checks the membership on every call.
 *
 *   GET  groddle/v1/hall-library/{job}               the bookcase: {job, group, admin, officer, capacity, bays: [Bay], books: [Card], log: [Line]}
 *   GET  groddle/v1/hall-library/books/{key}         one book's words: Book (members of the group whose hall holds or held it)
 *   POST groddle/v1/hall-library/{job}/shelve        {"op":"hb-<16 hex>","bay"?:1-3,"book":{"key"?,"title","pages":[{"title","body","author"}],"cover"?,"pic"?}}
 *        200 {"status":"shelved","book":Book} | 409 {"status":"refused","why":"full|empty|library","text"} | 503 {"why":"offline"}
 *   PUT  groddle/v1/hall-library/{job}/bays/{bay}    {"name"}   the Library's bay names: the administrator and officers; '' takes it away
 *        200 {"bays":[Bay]}
 *   POST groddle/v1/hall-library/{job}/take          {"key":"<16 hex>"}
 *        200 {"status":"taken","book":Book} | 409 {"status":"refused","why":"gone","text"}
 *   POST groddle/v1/hall-library/books/{key}/report  {"why"}  201 {"status":"reported","ticket"} | 200 {"status":"already"}
 *   POST groddle/v1/hall-library/books/{key}/unbind  the taker unbound it: 200 {"status":"ended"} (its record is gone) | 409 {"status":"refused","why":"kept|locked","text"}
 *   GET  groddle/v1/hall-charter/{job}               {job, group: {id, name, founded, founder}, builtAt, upgrades, members: [Member], admin}
 *   PUT  groddle/v1/hall-charter/{job}/titles/{user} {"title"}   the group's administrators only; '' takes it away
 *
 *   Card: {key, title, authors: [{id, name}], pages, shelvedBy: {id, name}, at, cover, bay}
 *   Bay: {bay, name, count}  (name '' when none was given: the game calls it "Bay 1")
 *   Book: Card + {pages: [{title, body, author: {id, name} | null, copier?: {id, name}}], locked, boundBy: {id, name} | null}  (pages is then the list; copier on a copied page)
 *   Line: {what: shelved|took, key, title, who: {id, name}, at}
 *   Member: {id, name, role: admin|member, title, books: [{key, title}]}
 *
 * A book's words. A Book is bound from written notes in the game (js/books.js). Since Austin's
 * 2026-12-12 decision ("expand books to work everywhere like normal items", reversing #1201 #1207) a
 * Book also goes between players as any item does (dropped, given, traded, mailed, auctioned), its
 * words carried as its key alone (the game's js/copy-tags.js `book`, CopyTags), and this table is
 * where they wait: a Book the game publishes before it travels (Books, status 'out') and a Book on a
 * shelf are the same kind of record. The site keeps its words: title and pages cleaned as a note's
 * (LedgerGift::text, the word filter) when it is shelved or published. Each page names its writer as a
 * note does: the one shelving it (author 0), or another player whose very words reached the shelver
 * unchanged (a gift, a trade, a letter, an auction, a board, the ground: LedgerBoard::reachedBy,
 * NoteTrail), or whose page it is on the record of the Book it was copied from (from, pagesOf); any
 * other name falls back to the one shelving it, as a note handed on does (NoteTrail). A book with a
 * key keeps it: put back on any hall's bookcase by whoever holds it now (taken out, or published to
 * travel), it is the same book with the words and writers the site kept, whatever the game sends; only
 * its cover colour follows the game's (a Book's holder may change it, lane bookcraft I428).
 *
 * A book's cover colour (lane bookcraft, I428, #1182): one of COVERS (the game's js/copy-tags.js
 * BOOK_COVERS, Tiny Speck's blue book and eight repainted from it), blue when the game sends none or
 * another word. The cover column is additive (default 'blue'), so books shelved before it read blue.
 *
 * The Library (lane library408, idea I408, Austin 2026-12-10/11; the game's js/group-hall-library.js): a
 * hall upgrade the realtime server builds (hall<job>-library). Its reading room has three bays of sixty
 * Books (BAYS, CAPACITY each), each named by the group's administrator or an officer (groddle_hall_bays).
 * Every Book on a shelf has a bay (the bay column, 1 by default): the Bookcase on the hall street before
 * the Library is bay 1, so its Books are the Library's first bay when it is built, with nothing moved.
 * Bays 2 and 3 take Books only once the realtime server says the Library is built (hall_upgrades); while
 * it does not answer they are refused with the offline words, never filled past the Bookcase.
 *
 * The log: every shelving and every taking out, with who and when ("who took what is logged").
 * The publications list on the charter wall: every book of the group's halls whose pages a member
 * wrote, on the shelf or out.
 */
final readonly class HallLibrary
{
    public const BOOKS = 'groddle_hall_books';
    public const LOG = 'groddle_hall_book_log';
    public const REPORTS = 'groddle_hall_book_reports';
    public const TITLES = 'groddle_group_titles';
    public const BAYS_TABLE = 'groddle_hall_bays';

    /** Books one bookcase holds (ours), and each of the Library's bays (the game's js/group-hall-library.js LIBRARY_BAY_CAPACITY). */
    public const CAPACITY = 60;
    /** The Library's bays (js/group-hall-library.js LIBRARY_BAYS): the Bookcase's shelf is the first. */
    public const BAYS = 3;
    /** A bay's name (js/group-hall-library.js LIBRARY_BAY_NAME_MAX). */
    public const BAY_NAME = 24;
    /** The Library's upgrade (the realtime server's hall<job>-library). */
    public const LIBRARY = 'library';
    /** Pages one book holds (js/books.js BOOK_LIMITS.pages). */
    public const PAGES = 10;
    /** A book's title (js/books.js BOOK_LIMITS.title). */
    public const TITLE = 64;
    /** A member's title on the charter wall (js/group-hall-books.js CHARTER_TITLE_MAX). */
    public const MEMBER_TITLE = 24;
    /** Log lines the bookcase shows. */
    public const LOG_SHOWN = 20;
    /** A book's cover colours (the game's js/copy-tags.js BOOK_COVERS); the first is the default. */
    public const COVERS = ['blue', 'burgundy', 'forest', 'navy', 'ochre', 'plum', 'teal', 'cream', 'chestnut'];

    /** A report's own words, at most. */
    public const WHY_MAX = 500;

    /** A hall's upgrades by the realtime server's id (the game's js/group-hall-upgrades.js, ours: lane hall1203). */
    public const UPGRADE_LABELS = ['garden' => 'Community Garden', 'mining' => 'Mining Area', 'library' => 'Library'];

    /** How long the charter waits for the realtime server's list of upgrades (none listed when it does not answer). */
    public const UPGRADES_TIMEOUT = 1.5;

    public const TEXT_FULL = 'The bookcase is full. Take a book out first.';
    public const TEXT_EMPTY = 'That book has no words in it.';
    public const TEXT_GONE = 'Someone else took that book out.';
    public const TEXT_KEPT = 'That book is not out with you.';
    public const TEXT_NOT_MEMBER = 'Only its members can use what is in this hall.';
    public const TEXT_NO_HALL = 'This group hall isn\'t built yet.';
    public const TEXT_NOT_ADMIN = 'Only the group\'s administrators can give titles.';
    public const TEXT_BAY_FULL = 'That bay is full. Shelve it in another bay, or take a book out first.';
    public const TEXT_NO_LIBRARY = 'This hall has no Library yet, so its books go in the Bookcase.';
    public const TEXT_LIBRARY_OFFLINE = 'The Library can\'t be reached right now. Try again in a moment.';
    public const TEXT_NOT_OFFICER = 'Only the group\'s administrator and officers can name the bays.';
    public const TEXT_NO_BAY = 'The Library has three bays.';
    public const TEXT_SHORT = 'You don\'t have a book to shelve.';
    public const TEXT_BUSY = 'Slow down a little. Try again in a moment.';

    /** Shelve and take calls one player may make per minute (ours). */
    public const MOVE_LIMIT = 30;
    public const MOVE_WINDOW = 60;

    public function __construct(private Seams $minn)
    {
    }

    // —— The bookcase ——

    #[Route(Method::Get, '/groddle/v1/hall-library/{job:\d{1,6}}', policy: new Policy(Access::SignedIn))]
    public function library(Request $request, string $job): Response
    {
        HallFeatures::guard();
        $hall = $this->readableHall($job);
        $member = $hall['member'];
        $db = $this->minn->db;
        $rows = $db->rows('SELECT book_key, title, authors, page_count, pages, poster_id, shelved_at, cover, bay FROM ' . $db->table(self::BOOKS) . " WHERE group_id = ? AND job_id = ? AND status = 'shelved' ORDER BY shelved_at DESC, book_key ASC LIMIT " . (self::CAPACITY * self::BAYS), [$hall['group'], $job]);
        $log = $member
            ? $db->rows('SELECT what, book_key, title, user_id, at FROM ' . $db->table(self::LOG) . ' WHERE group_id = ? AND job_id = ? ORDER BY at DESC, id DESC LIMIT ' . self::LOG_SHOWN, [$hall['group'], $job])
            : [];
        $ids = [];
        foreach ($rows as $r) {
            $ids = [...$ids, (int) $r['poster_id'], ...self::authorIds((string) $r['authors'])];
        }
        foreach ($log as $l) {
            $ids[] = (int) $l['user_id'];
        }
        $names = $this->names($ids);
        $withText = (string) ($request->query('catalog') ?? '') === '1';
        return Response::json([
            'job' => $job,
            'group' => ['id' => $hall['group'], 'name' => $hall['name']],
            'member' => $member,
            'admin' => $hall['admin'],
            // The administrator and officers name the Library's bays (Groups' roles).
            'officer' => $member && $hall['role'] !== 'member',
            'capacity' => self::CAPACITY,
            'bays' => self::bays($db, $hall['group'], $job, $rows),
            'books' => array_map(static fn (array $r): array => self::card($r, $names, $withText), $rows),
            'log' => array_map(static fn (array $l): array => [
                'what' => $l['what'] === 'took' ? 'took' : 'shelved',
                'key' => (string) $l['book_key'],
                'title' => (string) $l['title'],
                'who' => self::person((int) $l['user_id'], $names),
                'at' => SaveShape::time((string) $l['at']),
            ], $log),
        ]);
    }

    #[Route(Method::Get, '/groddle/v1/hall-library/books/{key:[0-9a-f]{16}}', policy: new Policy(Access::SignedIn))]
    public function book(Request $request, string $key): Response
    {
        HallFeatures::guard();
        $row = $this->bookRow($key);
        if ($row === null || $row['status'] === 'removed') {
            throw new RestError('groddle_hall_book_missing', 'That book is not in any bookcase.', 404);
        }
        $me = $this->me();
        // Its group's members read it, whoever has it out, or Open House visitors for shelved books.
        $openShelved = $row['status'] === 'shelved' && HallSocial::isOpen($this->minn->db, (int) $row['group_id'], time());
        if (!$openShelved && ((int) $row['taker_id'] !== $me || $row['status'] !== 'taken')) {
            $this->requireMember((int) $row['group_id']);
        }
        $row = self::withBinder($this->minn->db, $row);
        return Response::json(self::full($row, $this->names(self::rowIds($row))));
    }

    #[Route(Method::Post, '/groddle/v1/hall-library/{job:\d{1,6}}/shelve', policy: new Policy(Access::SignedIn))]
    public function shelveRoute(Request $request, string $job): Response
    {
        HallFeatures::guard();
        $hall = $this->memberHall($job);
        $me = $this->me();
        $throttle = new Throttle($this->minn->db, 'groddle-afternoon.hall-book-shelve', self::MOVE_LIMIT, self::MOVE_WINDOW);
        if ($throttle->retryAfter('u' . $me) !== null) {
            throw new RestError('groddle_hall_book_busy', self::TEXT_BUSY, 429);
        }
        $throttle->hit('u' . $me);
        $body = $request->json();
        $op = $body['op'] ?? null;
        if (!is_string($op) || preg_match('/^hb-[0-9a-f]{16}$/', $op) !== 1 || !is_array($body['book'] ?? null)) {
            throw new RestError('groddle_hall_book_invalid', 'Not a book.', 400);
        }
        $bay = self::bay($body['bay'] ?? 1);
        if ($bay === 0) {
            throw new RestError('groddle_hall_book_bay', self::TEXT_NO_BAY, 400);
        }
        // Bays 2 and 3 are the Library's: built, as the realtime server keeps it.
        if ($bay > 1) {
            $built = $this->libraryBuilt($job);
            if ($built === null) {
                return Response::json(self::refused('offline', self::TEXT_LIBRARY_OFFLINE), 503);
            }
            if (!$built) {
                return Response::json(self::refused('library', self::TEXT_NO_LIBRARY), 409);
            }
        }
        $out = Ledger::atomically($this->minn->db, fn () => $this->shelve($hall, $job, $op, $body['book'], $me, time(), $bay, array_key_exists('bay', $body)));
        if ($out['status'] === 'shelved') {
            $this->tellLibrary($hall, $job);
        }
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    #[Route(Method::Post, '/groddle/v1/hall-library/{job:\d{1,6}}/take', policy: new Policy(Access::SignedIn))]
    public function takeRoute(Request $request, string $job): Response
    {
        HallFeatures::guard();
        $hall = $this->memberHall($job);
        $me = $this->me();
        $throttle = new Throttle($this->minn->db, 'groddle-afternoon.hall-book-take', self::MOVE_LIMIT, self::MOVE_WINDOW);
        if ($throttle->retryAfter('u' . $me) !== null) {
            throw new RestError('groddle_hall_book_busy', self::TEXT_BUSY, 429);
        }
        $throttle->hit('u' . $me);
        $key = $request->json()['key'] ?? null;
        if (!self::isKey($key)) {
            throw new RestError('groddle_hall_book_invalid', 'Not a book.', 400);
        }
        $out = Ledger::atomically($this->minn->db, fn () => $this->take($hall, $job, $key, $me, time()));
        if ($out['status'] === 'taken') {
            $this->tellLibrary($hall, $job);
        }
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /**
     * The Library's bay names (lane library408): the group's administrator or an officer names a bay; ''
     * takes its name away. Word-filtered, one short line (BAY_NAME). Answers every bay.
     */
    #[Route(Method::Put, '/groddle/v1/hall-library/{job:\d{1,6}}/bays/{bay:\d{1,2}}', policy: new Policy(Access::SignedIn))]
    public function nameBayRoute(Request $request, string $job, string $bay): Response
    {
        HallFeatures::guard();
        $hall = $this->memberHall($job);
        if ($hall['role'] === 'member') {
            throw new RestError('groddle_hall_not_officer', self::TEXT_NOT_OFFICER, 403);
        }
        $n = self::bay($bay);
        if ($n === 0) {
            throw new RestError('groddle_hall_book_bay', self::TEXT_NO_BAY, 400);
        }
        $name = self::bayName($request->json()['name'] ?? '');
        $db = $this->minn->db;
        $bays = $db->table(self::BAYS_TABLE);
        if ($name === '') {
            $db->execute("DELETE FROM {$bays} WHERE group_id = ? AND job_id = ? AND bay = ?", [$hall['group'], $job, $n]);
        } else {
            $db->execute("INSERT INTO {$bays} (group_id, job_id, bay, name, set_by, set_at) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), set_by = VALUES(set_by), set_at = VALUES(set_at)", [$hall['group'], $job, $n, $name, $this->me(), gmdate('Y-m-d H:i:s')]);
        }
        $this->tellLibrary($hall, $job);
        $rows = $db->rows('SELECT bay FROM ' . $db->table(self::BOOKS) . " WHERE group_id = ? AND job_id = ? AND status = 'shelved'", [$hall['group'], $job]);
        return Response::json(['bays' => self::bays($db, $hall['group'], $job, $rows)]);
    }

    /** PURE: a bay number 1..BAYS, else 0. */
    public static function bay(mixed $n): int
    {
        $i = is_int($n) ? $n : (is_string($n) && preg_match('/^\d{1,2}$/', $n) === 1 ? (int) $n : 0);
        return $i >= 1 && $i <= self::BAYS ? $i : 0;
    }

    /** PURE: a bay's name as the Library keeps it: one short line, no tags or control characters, the word filter. */
    public static function bayName(mixed $s): string
    {
        return LedgerGift::text($s, self::BAY_NAME, false);
    }

    /**
     * Every bay of hall `job`'s Library: [{bay, name, count}], `rows` the shelved Books (their bay). A Book with
     * no bay of the Library's (none, or one past BAYS) is the first bay's, as the Bookcase's Books are.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{bay: int, name: string, count: int}>
     */
    public static function bays(Db $db, int $gid, string $job, array $rows): array
    {
        $names = [];
        foreach ($db->rows('SELECT bay, name FROM ' . $db->table(self::BAYS_TABLE) . ' WHERE group_id = ? AND job_id = ?', [$gid, $job]) as $b) {
            $names[(int) $b['bay']] = (string) $b['name'];
        }
        $counts = array_fill(1, self::BAYS, 0);
        foreach ($rows as $r) {
            $counts[self::bay((int) ($r['bay'] ?? 1)) ?: 1]++;
        }
        $out = [];
        for ($i = 1; $i <= self::BAYS; $i++) {
            $out[] = ['bay' => $i, 'name' => $names[$i] ?? '', 'count' => $counts[$i]];
        }
        return $out;
    }

    /** Is hall `job`'s Library built, as the realtime server keeps its projects (null: it did not answer). */
    public function libraryBuilt(string $job): ?bool
    {
        try {
            $answer = (new RealtimeCall($this->minn))->post('hall_upgrades', ['job' => $job], self::UPGRADES_TIMEOUT);
        } catch (\Throwable) {
            return null;
        }
        if (($answer['status'] ?? '') !== 'ok' || !is_array($answer['upgrades'] ?? null)) {
            return null;
        }
        foreach ($answer['upgrades'] as $u) {
            if (is_array($u) && ($u['id'] ?? '') === self::LIBRARY && is_numeric($u['at'] ?? null) && (int) $u['at'] > 0) {
                return true;
            }
        }
        return false;
    }

    /** The members in the Library and on the hall street see its shelves change (the realtime server's hall_note kind library). */
    private function tellLibrary(array $hall, string $job): void
    {
        try {
            (new RealtimeCall($this->minn))->post('hall_note', ['group' => $hall['group'], 'job' => $job, 'kind' => 'library'], self::UPGRADES_TIMEOUT);
        } catch (\Throwable) {
        }
    }

    /**
     * A Book taken out and then unbound in the game (lane callfixes, Austin 2026-12-11; the game's
     * js/features/hall-books-feature.js unbindHeldBook): the book is no more, so its record ends and the
     * library keeps no entry marked taken for good. Only its taker ends it; a book on a shelf, or out with
     * someone else, stays. The log keeps its lines (who shelved and took it, as happened). A record already
     * gone answers as ended, so a retry is safe. No membership asked: the taker may have left the group.
     * #1545: a Book its binder locked is refused to anyone else ("locked"), whoever holds it and wherever it is.
     */
    #[Route(Method::Post, '/groddle/v1/hall-library/books/{key:[0-9a-f]{16}}/unbind', policy: new Policy(Access::SignedIn))]
    public function unbindRoute(Request $request, string $key): Response
    {
        HallFeatures::guard();
        $out = Ledger::atomically($this->minn->db, fn () => self::unbound($this->minn->db, $key, $this->me()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /** @return array{status: string, why?: string, text?: string} */
    public static function unbound(Db $db, string $key, int $me): array
    {
        $books = $db->table(self::BOOKS);
        $row = $db->row("SELECT book_key, status, taker_id, locked, binder_id FROM {$books} WHERE book_key = ? FOR UPDATE", [$key]);
        if ($row === null) {
            return ['status' => 'ended'];
        }
        if (!self::mayChange($db, $row, $me)) {
            return self::refused('locked', Books::TEXT_LOCKED);
        }
        if ($row['status'] !== 'taken' || (int) $row['taker_id'] !== $me) {
            return self::refused('kept', self::TEXT_KEPT);
        }
        $db->execute("DELETE FROM {$books} WHERE book_key = ?", [$key]);
        // I588: and how many had read it.
        BookReaders::forget($db, $key);
        return ['status' => 'ended'];
    }

    #[Route(Method::Post, '/groddle/v1/hall-library/books/{key:[0-9a-f]{16}}/report', policy: new Policy(Access::SignedIn))]
    public function report(Request $request, string $key): Response
    {
        HallFeatures::guard();
        $user = $this->minn->user();
        if ($user === null) {
            throw new RestError('groddle_feedback_signed_out', 'Sign in to send us feedback.', 401);
        }
        $db = $this->minn->db;
        $row = $this->bookRow($key);
        if ($row === null || $row['status'] === 'removed') {
            throw new RestError('groddle_hall_book_missing', 'That book is not in any bookcase.', 404);
        }
        $openShelved = $row['status'] === 'shelved' && HallSocial::isOpen($db, (int) $row['group_id'], time());
        if (!$openShelved && ((int) $row['taker_id'] !== $user->id || $row['status'] !== 'taken')) {
            $this->requireMember((int) $row['group_id']);
        }
        $reports = $db->table(self::REPORTS);
        // Once a login a book (Logins), as a board note.
        if ($db->value("SELECT 1 FROM {$reports} WHERE book_key = ? AND reporter_id IN (?) LIMIT 1", [$key, (new Logins($db))->siblings($user->id)]) !== null) {
            return Response::json(['status' => 'already']);
        }
        $store = new TicketStore($db);
        $now = time();
        if ($store->openedSince($user->id, BugReports::WINDOW, $now) >= BugReports::PER_WINDOW || $store->openedSince($user->id, 86400, $now) >= BugReports::PER_DAY) {
            throw new RestError('groddle_feedback_slow', 'Thanks! You have sent a few reports just now. Try again in a little while.', 429);
        }
        $body = $request->json();
        $why = BugReports::clean(is_string($body['why'] ?? null) ? $body['why'] : '', self::WHY_MAX, true);
        $book = self::full($row, $this->names(self::rowIds($row)));
        $group = (string) ($db->value('SELECT name FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ?', [(int) $row['group_id']]) ?? '');
        $message = self::reportMessage($group, $book, $why);
        $context = BugReports::context(['page' => "hall-book:{$key}"]);
        $ticket = $store->open($user->id, $message, $context, $now);
        if ($ticket <= 0) {
            throw new RestError('groddle_feedback_failed', 'That didn\'t send. Try again in a moment.', 500);
        }
        $made = $db->execute("INSERT IGNORE INTO {$reports} (book_key, reporter_id, ticket_id, created_at) VALUES (?, ?, ?, ?)", [$key, $user->id, $ticket, gmdate('Y-m-d H:i:s', $now)]);
        if ($made > 0) {
            $db->execute('UPDATE ' . $db->table(self::BOOKS) . ' SET reports = reports + 1 WHERE book_key = ?', [$key]);
        }
        return Response::json(['status' => 'reported', 'ticket' => $ticket], 201);
    }

    /** A report's first message: whose hall (its first line is the ticket's subject), the book, every page and its writer, and why. */
    public static function reportMessage(string $group, array $book, string $why): string
    {
        $lines = ['Reporting a book in ' . ($group === '' ? 'a Group Hall' : "{$group}'s Group Hall"), '', 'Title: ' . ($book['title'] === '' ? '(none)' : $book['title']), 'Shelved by: ' . ($book['shelvedBy']['name'] ?? 'Someone'), ''];
        foreach ($book['pages'] as $i => $p) {
            $lines[] = 'Page ' . ($i + 1) . ': ' . ($p['title'] === '' ? '(no title)' : $p['title']) . ' (written by ' . ($p['author']['name'] ?? 'nobody') . ')';
            $lines[] = $p['body'] === '' ? '(blank)' : $p['body'];
            $lines[] = '';
        }
        $lines[] = $why === '' ? 'Why: (no reason given)' : "Why: {$why}";
        $lines[] = "Book: {$book['key']}";
        return mb_substr(implode("\n", $lines), 0, BugReports::MAX_MESSAGE);
    }

    /** @return array{status: string, book?: array, why?: string, text?: string} */
    private function shelve(array $hall, string $job, string $op, array $sent, int $me, int $now, int $bay = 1, bool $named = false): array
    {
        $db = $this->minn->db;
        $books = $db->table(self::BOOKS);
        $log = $db->table(self::LOG);
        // The same op again answers as it was settled (a lost answer, a retry).
        $done = $db->row("SELECT book_key FROM {$log} WHERE op = ?", [$op]);
        if ($done !== null) {
            $row = $this->bookRow((string) $done['book_key']);
            return $row === null ? self::refused('empty', self::TEXT_EMPTY) : ['status' => 'shelved', 'book' => self::full($row, $this->names(self::rowIds($row)))];
        }
        // One bookcase's shelf at a time, so two shelvings never pass the capacity together.
        $db->row('SELECT id FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ? FOR UPDATE', [$hall['group']]);
        // Each bay holds CAPACITY; the Bookcase is the first bay (a Book of no other bay counts there).
        $count = (int) $db->value("SELECT COUNT(*) FROM {$books} WHERE group_id = ? AND job_id = ? AND status = 'shelved' AND " . ($bay === 1 ? '(bay <= 1 OR bay > ' . self::BAYS . ')' : 'bay = ' . $bay), [$hall['group'], $job]);
        if ($count >= self::CAPACITY) {
            return self::refused('full', $named ? self::TEXT_BAY_FULL : self::TEXT_FULL);
        }
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $key = $sent['key'] ?? null;
        $back = self::isKey($key) ? $db->row("SELECT * FROM {$books} WHERE book_key = ? FOR UPDATE", [$key]) : null;
        $returning = $back !== null && in_array($back['status'], ['taken', Books::OUT], true);
        $words = null;
        if (!$returning) {
            $words = self::words($sent);
            if ($words === null) {
                return self::refused('empty', self::TEXT_EMPTY);
            }
        }
        // Symmetric book ledger accounting: shelving requires and deducts 1 book from the caller's ledger.
        $ledger = Ledger::fromSeams($this->minn);
        $state = $ledger->lock($me, $now);
        if ((int) ($state['items'][CopyTags::BOOK] ?? 0) < 1) {
            $waiting = $ledger->waitingFor($me, ['items' => [CopyTags::BOOK => 1], 'currants' => 0], 'shelve', $now);
            $ledger->log($me, 'refuse', ['hall_book' => $op, 'why' => $waiting !== null ? 'waiting' : 'short'], $now);
            return $waiting ?? self::refused('short', self::TEXT_SHORT);
        }
        $items = $state['items'];
        $items[CopyTags::BOOK] = (int) $items[CopyTags::BOOK] - 1;
        LedgerBoxes::move($db, $me, $state['currants'], $items, $state['items'], $now);
        if ($returning) {
            // The book that was taken out, or published to travel, comes back with whoever holds it now:
            // its words and writers are the site's (Austin 2026-12-12: a Book goes between players).
            $db->execute("UPDATE {$books} SET status = 'shelved', group_id = ?, job_id = ?, poster_id = ?, shelved_at = ?, taker_id = 0, taken_at = NULL, cover = ?, pic = ?, bay = ? WHERE book_key = ?", [$hall['group'], $job, $me, $stamp, self::cover($sent['cover'] ?? $back['cover'] ?? null), self::pic($sent['pic'] ?? $back['pic'] ?? null), $bay, $key]);
        } else {
            $pages = self::pagesOf($db, $me, $words, self::isKey($sent['from'] ?? null) ? $db->row("SELECT pages FROM {$books} WHERE book_key = ?", [$sent['from']]) : null);
            $key = bin2hex(random_bytes(8));
            $authors = array_values(array_unique(array_map(static fn (array $p): int => $p['author'], $pages)));
            // #1545: its binder is whoever shelves it new (binderOf).
            $db->execute("INSERT INTO {$books} (book_key, group_id, job_id, title, pages, authors, page_count, poster_id, shelved_at, status, taker_id, reports, cover, pic, bay, binder_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'shelved', 0, 0, ?, ?, ?, ?)", [
                $key, $hall['group'], $job, $words['title'], (string) json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::authorText($authors), count($pages), $me, $stamp, $words['cover'], $words['pic'], $bay, $me,
            ]);
        }
        $row = $this->bookRow($key);
        $db->execute("INSERT INTO {$log} (op, group_id, job_id, book_key, title, user_id, what, at) VALUES (?, ?, ?, ?, ?, ?, 'shelved', ?)", [$op, $hall['group'], $job, $key, (string) $row['title'], $me, $stamp]);
        $ledger->log($me, 'hall_book', ['op' => $op, 'group' => $hall['group'], 'key' => $key, 'gave' => [CopyTags::BOOK => 1]], $now);
        return ['status' => 'shelved', 'book' => self::full($row, $this->names(self::rowIds($row)))];
    }

    /** @return array{status: string, book?: array, why?: string, text?: string} */
    private function take(array $hall, string $job, string $key, int $me, int $now): array
    {
        $db = $this->minn->db;
        $books = $db->table(self::BOOKS);
        $row = $db->row("SELECT * FROM {$books} WHERE book_key = ? AND group_id = ? AND job_id = ? FOR UPDATE", [$key, $hall['group'], $job]);
        if ($row === null || $row['status'] === 'removed') {
            return self::refused('gone', self::TEXT_GONE);
        }
        if ($row['status'] === 'taken') {
            // Asking again for the same taker answers as recorded; anyone else hears it is gone.
            return (int) $row['taker_id'] === $me ? ['status' => 'taken', 'book' => self::full($row, $this->names(self::rowIds($row)))] : self::refused('gone', self::TEXT_GONE);
        }
        if ($row['status'] !== 'shelved') {
            return self::refused('gone', self::TEXT_GONE);
        }
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $db->execute("UPDATE {$books} SET status = 'taken', taker_id = ?, taken_at = ? WHERE book_key = ?", [$me, $stamp, $key]);
        $db->execute('INSERT INTO ' . $db->table(self::LOG) . " (op, group_id, job_id, book_key, title, user_id, what, at) VALUES (NULL, ?, ?, ?, ?, ?, 'took', ?)", [$hall['group'], $job, $key, (string) $row['title'], $me, $stamp]);
        // Symmetric book ledger accounting: taking a book credits +1 book item to the taker's ledger
        // (never refilling earning budget via Ledger::refund).
        $ledger = Ledger::fromSeams($this->minn);
        $state = $ledger->lock($me, $now);
        $items = $state['items'];
        $items[CopyTags::BOOK] = (int) ($items[CopyTags::BOOK] ?? 0) + 1;
        LedgerBoxes::move($db, $me, $state['currants'], $items, $state['items'], $now);
        $ledger->log($me, 'hall_book', ['group' => $hall['group'], 'key' => $key, 'got' => [CopyTags::BOOK => 1]], $now);
        $row = $this->bookRow($key);
        return ['status' => 'taken', 'book' => self::full($row, $this->names(self::rowIds($row)))];
    }

    /**
     * A Book's pages as the site keeps them, each page's writer (and a copied page's copier) found
     * (writerOf). $source: the record of the Book it was copied from (its pages column), or null.
     *
     * @param array{pages: list<array>} $words as words() cleans them
     * @return list<array{title: string, body: string, author: int, copier?: int}>
     */
    public static function pagesOf(Db $db, int $me, array $words, ?array $source = null): array
    {
        $from = $source === null ? [] : json_decode((string) ($source['pages'] ?? ''), true);
        $from = is_array($from) ? array_values(array_filter($from, 'is_array')) : [];
        $pages = [];
        foreach ($words['pages'] as $p) {
            $page = ['title' => $p['title'], 'body' => $p['body'], 'author' => self::writerOf($db, $me, $p, $from)];
            if (array_key_exists('copier', $p)) {
                $page['copier'] = self::writerOf($db, $me, ['author' => $p['copier']] + $p, $from, 'copier');
            }
            $pages[] = $page;
        }
        return $pages;
    }

    /**
     * A page's writer: the shelver (0, or their own id), or another player whose very words reached
     * the shelver (LedgerBoard::reachedBy: the ground, a board, a gift, a trade, a letter, an auction,
     * a Butler parcel), or who is that page's writer ($field: its copier) on the record of the Book it
     * was copied from ($from, the source's pages: Copy, I429, keeps the writers); anyone else falls back
     * to the shelver (NoteTrail's rule).
     *
     * @param list<array> $from
     */
    public static function writerOf(Db $db, int $me, array $page, array $from = [], string $field = 'author'): int
    {
        $claim = $page['author'];
        if ($claim <= 0 || $claim === $me) {
            return $me;
        }
        foreach ($from as $f) {
            if ((int) ($f[$field] ?? 0) === $claim && (string) ($f['title'] ?? '') === $page['title'] && (string) ($f['body'] ?? '') === $page['body']) {
                return $claim;
            }
        }
        return LedgerBoard::reachedBy($db, $me, $claim, $page['title'], $page['body']) ? $claim : $me;
    }

    /**
     * PURE: a book as the game sends it, cleaned as notes are (LedgerGift::text, the word filter):
     * {title, pages: [{title, body, author, copier?}], cover, pic}, at most PAGES pages with words, or null with none.
     * A book with no title takes its first page's; a cover not in COVERS is blue, a pic not on the list is ''. copier: a copied page's.
     *
     * @return array{title: string, pages: list<array{title: string, body: string, author: int, copier?: int}>, cover: string, pic: string}|null
     */
    public static function words(array $sent): ?array
    {
        $pages = [];
        foreach (array_slice(is_array($sent['pages'] ?? null) ? array_values($sent['pages']) : [], 0, self::PAGES) as $p) {
            if (!is_array($p)) {
                continue;
            }
            $title = LedgerGift::text($p['title'] ?? '', LedgerBoard::TITLE, false);
            $body = LedgerGift::text($p['body'] ?? '', LedgerBoard::BODY, true);
            if ($title === '' && $body === '') {
                continue;
            }
            $author = $p['author'] ?? 0;
            $page = ['title' => $title, 'body' => $body, 'author' => is_int($author) && $author > 0 && $author < 1e15 ? $author : 0];
            // A copied page (lane callfixes): its copier as the game names it, 0 for the one shelving it.
            if (array_key_exists('copier', $p)) {
                $copier = $p['copier'];
                $page['copier'] = is_int($copier) && $copier > 0 && $copier < 1e15 ? $copier : 0;
            }
            $pages[] = $page;
        }
        if ($pages === []) {
            return null;
        }
        $title = LedgerGift::text($sent['title'] ?? '', self::TITLE, false);
        if ($title === '') {
            $title = mb_substr($pages[0]['title'], 0, self::TITLE);
        }
        return ['title' => $title, 'pages' => $pages, 'cover' => self::cover($sent['cover'] ?? null), 'pic' => self::pic($sent['pic'] ?? null)];
    }

    /** PURE: a cover colour as the site keeps it: one of COVERS, else blue (lane bookcraft, I428). */
    public static function cover(mixed $cover): string
    {
        return is_string($cover) && in_array($cover, self::COVERS, true) ? $cover : self::COVERS[0];
    }

    /**
     * I428: the item pictured on a Book's cover as the site keeps it, its class id and nothing else: one the
     * Encyclopedia shows (data/economy.json tags.book.pics, the game's list), so never a file or an address;
     * '' for none and for anything else.
     */
    public static function pic(mixed $pic): string
    {
        return is_string($pic) && in_array($pic, (array) (Economy::shared()->tagRules()['book']['pics'] ?? []), true) ? $pic : '';
    }

    // —— The charter wall ——

    #[Route(Method::Get, '/groddle/v1/hall-charter/{job:\d{1,6}}', policy: new Policy(Access::SignedIn))]
    public function charter(Request $request, string $job): Response
    {
        HallFeatures::guard();
        $hall = $this->memberHall($job);
        return Response::json($this->charterOf($hall, $job));
    }

    #[Route(Method::Put, '/groddle/v1/hall-charter/{job:\d{1,6}}/titles/{user:\d+}', policy: new Policy(Access::SignedIn))]
    public function setTitle(Request $request, string $job, string $user): Response
    {
        HallFeatures::guard();
        $hall = $this->memberHall($job);
        if (!$hall['admin']) {
            throw new RestError('groddle_hall_not_admin', self::TEXT_NOT_ADMIN, 403);
        }
        $db = $this->minn->db;
        $who = (int) $user;
        if ($db->value('SELECT 1 FROM ' . $db->table(Groups::MEMBERS) . ' WHERE group_id = ? AND user_id = ?', [$hall['group'], $who]) === null) {
            throw new RestError('groddle_hall_not_member', 'That player is not in the group.', 404);
        }
        $title = self::memberTitle($request->json()['title'] ?? '');
        $titles = $db->table(self::TITLES);
        if ($title === '') {
            $db->execute("DELETE FROM {$titles} WHERE group_id = ? AND user_id = ?", [$hall['group'], $who]);
        } else {
            $db->execute("INSERT INTO {$titles} (group_id, user_id, title, set_by, set_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE title = VALUES(title), set_by = VALUES(set_by), set_at = VALUES(set_at)", [$hall['group'], $who, $title, $this->me(), gmdate('Y-m-d H:i:s')]);
        }
        return Response::json($this->charterOf($hall, $job));
    }

    /** PURE: a member's title as the wall keeps it: one short line, no tags or control characters, the word filter. */
    public static function memberTitle(mixed $s): string
    {
        return LedgerGift::text($s, self::MEMBER_TITLE, false);
    }

    /**
     * PURE (#1453): group charter publications per author id, deduplicating copies of the same book
     * shelved across multiple halls by normalized title (preserving earliest shelved_at / book_key order).
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, list<array{key: string, title: string}>>
     */
    public static function charterWrittenBooks(array $rows): array
    {
        $written = [];
        $seen = [];
        foreach ($rows as $b) {
            $title = (string) ($b['title'] ?? '');
            $trimmed = trim($title);
            $norm = function_exists('mb_strtolower') ? mb_strtolower($trimmed, 'UTF-8') : strtolower($trimmed);
            foreach (self::authorIds((string) ($b['authors'] ?? '')) as $a) {
                if ($norm !== '' && isset($seen[$a][$norm])) {
                    continue;
                }
                if ($norm !== '') {
                    $seen[$a][$norm] = true;
                }
                $written[$a][] = ['key' => (string) ($b['book_key'] ?? ''), 'title' => $title];
            }
        }
        return $written;
    }

    private function charterOf(array $hall, string $job): array
    {
        $db = $this->minn->db;
        $group = $db->row('SELECT id, name, mode, created_by, created_at FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ?', [$hall['group']]);
        $members = $db->rows('SELECT user_id, role, joined_at FROM ' . $db->table(Groups::MEMBERS) . ' WHERE group_id = ? ORDER BY joined_at ASC, user_id ASC', [$hall['group']]);
        $titles = [];
        foreach ($db->rows('SELECT user_id, title FROM ' . $db->table(self::TITLES) . ' WHERE group_id = ?', [$hall['group']]) as $t) {
            $titles[(int) $t['user_id']] = (string) $t['title'];
        }
        // Publications: every book of the group's halls a member wrote a page of, shelved or out.
        // #1453: deduplicate books shelved in multiple halls of the group by normalized title per author.
        $written = self::charterWrittenBooks(
            $db->rows('SELECT book_key, title, authors FROM ' . $db->table(self::BOOKS) . " WHERE group_id = ? AND status <> 'removed' ORDER BY shelved_at ASC, book_key ASC", [$hall['group']])
        );
        $founder = (int) ($group['created_by'] ?? 0);
        $names = $this->names([$founder, ...array_map(static fn (array $m): int => (int) $m['user_id'], $members)]);
        $list = array_map(static fn (array $m): array => [
            'id' => (int) $m['user_id'],
            'name' => $names[(int) $m['user_id']] ?? 'Someone',
            'role' => $m['role'] === 'admin' ? 'admin' : 'member',
            'title' => $titles[(int) $m['user_id']] ?? '',
            'books' => $written[(int) $m['user_id']] ?? [],
            'joined' => (string) $m['joined_at'],
        ], $members);
        // As Groups lists them: the administrators first, then by joining.
        usort($list, static fn (array $a, array $b): int => [$a['role'] !== 'admin', $a['joined'], $a['id']] <=> [$b['role'] !== 'admin', $b['joined'], $b['id']]);
        $built = $db->value('SELECT built_at FROM ' . $db->table(LedgerHall::TABLE) . " WHERE job_id = ? AND group_id = ? AND status = 'built' AND orphan_at IS NULL ORDER BY built_at ASC LIMIT 1", [$job, $hall['group']]);
        return [
            'job' => $job,
            'group' => [
                'id' => $hall['group'],
                'name' => $hall['name'],
                'founded' => SaveShape::time((string) ($group['created_at'] ?? '')),
                'founder' => $founder > 0 && isset($names[$founder]) ? ['id' => $founder, 'name' => $names[$founder]] : null,
            ],
            'builtAt' => is_string($built) ? SaveShape::time($built) : null,
            // The hall's finished upgrades, {id, label, at}, as the realtime server keeps them (hall_upgrades).
            'upgrades' => self::upgradesFrom((new RealtimeCall($this->minn))->post('hall_upgrades', ['job' => $job], self::UPGRADES_TIMEOUT), is_string($built) ? $built : null),
            // Lane hallgoals: the Giant's Requests the hall has fulfilled (HallGoals; null while they are off).
            'requests' => HallGoals::fulfilled($this->minn, (int) $hall['group']),
            'members' => array_map(static function (array $m): array {
                unset($m['joined']);
                return $m;
            }, $list),
            'admin' => $hall['admin'],
        ];
    }

    // —— Helpers ——

    /**
     * The charter's upgrades from the realtime server's hall_upgrades answer: [{id, label, at}], oldest
     * first, only those finished since this group's hall was built (`builtAt`, the stored UTC datetime;
     * five minutes' grace for the two clocks). Nothing when the server did not answer.
     *
     * @return list<array{id: string, label: string, at: string}>
     */
    public static function upgradesFrom(?array $answer, ?string $builtAt): array
    {
        if (($answer['status'] ?? '') !== 'ok' || !is_array($answer['upgrades'] ?? null)) {
            return [];
        }
        $since = $builtAt !== null && ($t = strtotime($builtAt . ' UTC')) !== false ? ($t - 300) * 1000 : 0;
        $out = [];
        foreach ($answer['upgrades'] as $u) {
            $id = is_array($u) ? (string) ($u['id'] ?? '') : '';
            $at = is_array($u) && is_numeric($u['at'] ?? null) ? (int) $u['at'] : 0;
            if (!isset(self::UPGRADE_LABELS[$id]) || $at <= 0 || $at < $since) {
                continue;
            }
            $out[$id] = ['id' => $id, 'label' => self::UPGRADE_LABELS[$id], 'at' => gmdate('Y-m-d\\TH:i:s\\Z', intdiv($at, 1000))];
        }
        $out = array_values($out);
        usort($out, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        return $out;
    }

    /**
     * The built hall of `job` for read-only Library browsing: members always, or any signed-in
     * visitor while the hall is hosting an Open House (Austin 2026-12-28 Option A).
     */
    private function readableHall(string $job): array
    {
        $db = $this->minn->db;
        $gid = $db->value('SELECT group_id FROM ' . $db->table(LedgerHall::TABLE) . " WHERE job_id = ? AND status = 'built' AND orphan_at IS NULL ORDER BY built_at ASC LIMIT 1", [$job]);
        if ($gid === null) {
            throw new RestError('groddle_hall_unbuilt', self::TEXT_NO_HALL, 404);
        }
        $gid = (int) $gid;
        $place = Groups::memberOf($db, $gid, $this->me());
        $member = $place !== null;
        if (!$member && !HallSocial::isOpen($db, $gid, time())) {
            throw new RestError('groddle_hall_not_member', self::TEXT_NOT_MEMBER, 403);
        }
        $group = $db->row('SELECT name, mode FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ?', [$gid]);
        $private = (($group['mode'] ?? '') === 'private');
        $name = ($private && !$member) ? HallSocial::PRIVATE_NAME : (string) ($group['name'] ?? '');
        $role = $member ? $place['role'] : null;
        return ['group' => $gid, 'name' => $name, 'admin' => $role === 'admin', 'role' => $role, 'member' => $member];
    }

    /** The built hall of `job` and the caller's place in its group: {group, name, admin}; refused unless a member. */
    private function memberHall(string $job): array
    {
        $db = $this->minn->db;
        $gid = $db->value('SELECT group_id FROM ' . $db->table(LedgerHall::TABLE) . " WHERE job_id = ? AND status = 'built' AND orphan_at IS NULL ORDER BY built_at ASC LIMIT 1", [$job]);
        if ($gid === null) {
            throw new RestError('groddle_hall_unbuilt', self::TEXT_NO_HALL, 404);
        }
        $role = $this->requireMember((int) $gid);
        $group = $db->row('SELECT name, mode FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ?', [(int) $gid]);
        return ['group' => (int) $gid, 'name' => (string) ($group['name'] ?? ''), 'admin' => $role === 'admin', 'role' => $role];
    }

    /** The caller's role in the group; refused (403) unless a member. */
    private function requireMember(int $gid): string
    {
        // Groups::memberOf: the stored role (a group with no administrator has its heir written as one first).
        $place = Groups::memberOf($this->minn->db, $gid, $this->me());
        if ($place === null) {
            throw new RestError('groddle_hall_not_member', self::TEXT_NOT_MEMBER, 403);
        }
        return $place['role'];
    }

    private function bookRow(string $key): ?array
    {
        return $this->minn->db->row('SELECT * FROM ' . $this->minn->db->table(self::BOOKS) . ' WHERE book_key = ?', [$key]);
    }

    private function me(): int
    {
        return $this->minn->reader->userId;
    }

    /** @param list<int> $ids @return array<int, string> */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $i): bool => $i > 0)));
        return $ids === [] ? [] : (new Characters($this->minn->db))->namesOf($ids);
    }

    public static function isKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/^[0-9a-f]{16}$/', $key) === 1;
    }

    /** @return list<int> */
    private static function authorIds(string $text): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $text)), static fn (int $i): bool => $i > 0));
    }

    /** @param list<int> $ids */
    public static function authorText(array $ids): string
    {
        return implode(',', array_slice($ids, 0, self::PAGES));
    }

    /** @return list<int> */
    public static function rowIds(array $row): array
    {
        $pages = json_decode((string) ($row['pages'] ?? ''), true);
        $copiers = is_array($pages) ? array_map(static fn (mixed $p): int => is_array($p) ? (int) ($p['copier'] ?? 0) : 0, $pages) : [];
        return [(int) $row['poster_id'], (int) ($row['binder_id'] ?? 0), ...self::authorIds((string) $row['authors']), ...$copiers];
    }

    private static function person(int $id, array $names): ?array
    {
        return $id > 0 ? ['id' => $id, 'name' => $names[$id] ?? 'Someone'] : null;
    }

    /** PURE (#1385): short single-line blurb / first line from a book's stored pages JSON. */
    public static function blurb(mixed $pagesJson, int $max = 120): string
    {
        $pages = is_string($pagesJson) ? json_decode($pagesJson, true) : (is_array($pagesJson) ? $pagesJson : null);
        if (!is_array($pages)) {
            return '';
        }
        $raw = '';
        foreach ($pages as $p) {
            if (!is_array($p)) {
                continue;
            }
            $body = trim((string) ($p['body'] ?? ''));
            if ($body !== '') {
                $raw = $body;
                break;
            }
        }
        if ($raw === '' && is_array($pages[0] ?? null)) {
            $raw = trim((string) ($pages[0]['title'] ?? ''));
        }
        if ($raw === '') {
            return '';
        }
        $first = '';
        foreach (preg_split('/\r\n?|\n/', $raw) ?: [] as $line) {
            $clean = trim((string) preg_replace('/[\x00-\x1f\x7f\s]+/u', ' ', $line));
            if ($clean !== '') {
                $first = $clean;
                break;
            }
        }
        if ($first === '' || mb_strlen($first) <= $max) {
            return $first;
        }
        return rtrim(mb_substr($first, 0, max(1, $max - 3))) . '...';
    }

    /** PURE (#1422): extract page headings & bodies for Card Catalog full-text indexing. */
    public static function pageTexts(mixed $pagesJson): array
    {
        $pages = is_string($pagesJson) ? json_decode($pagesJson, true) : (is_array($pagesJson) ? $pagesJson : null);
        if (!is_array($pages)) {
            return [];
        }
        $out = [];
        foreach (array_slice($pages, 0, self::PAGES) as $p) {
            if (!is_array($p)) {
                continue;
            }
            $out[] = [
                'title' => (string) ($p['title'] ?? ''),
                'body' => (string) ($p['body'] ?? ''),
            ];
        }
        return $out;
    }

    public static function card(array $r, array $names, bool $withText = false): array
    {
        $out = [
            'key' => (string) $r['book_key'],
            'title' => (string) $r['title'],
            'authors' => array_map(static fn (int $a): array => self::person($a, $names), self::authorIds((string) $r['authors'])),
            'pages' => (int) $r['page_count'],
            'blurb' => self::blurb($r['pages'] ?? null),
            'shelvedBy' => self::person((int) $r['poster_id'], $names),
            'at' => SaveShape::time((string) $r['shelved_at']),
            'cover' => self::cover($r['cover'] ?? null),
            'pic' => self::pic($r['pic'] ?? null),
            // The Library's bay (1 for the Bookcase's, and for a Book of no other bay).
            'bay' => self::bay((int) ($r['bay'] ?? 1)) ?: 1,
        ];
        if ($withText) {
            $out['pageTexts'] = self::pageTexts($r['pages'] ?? null);
        }
        return $out;
    }

    public static function full(array $r, array $names): array
    {
        $pages = json_decode((string) $r['pages'], true);
        $out = self::card($r, $names);
        $out['pages'] = array_map(static fn (array $p): array => [
            'title' => (string) ($p['title'] ?? ''),
            'body' => (string) ($p['body'] ?? ''),
            'author' => self::person((int) ($p['author'] ?? 0), $names),
        ] + (((int) ($p['copier'] ?? 0)) > 0 ? ['copier' => self::person((int) $p['copier'], $names)] : []), is_array($pages) ? array_values(array_filter($pages, 'is_array')) : []);
        // #1545: its binder's lock, and who bound it (binderOf; null when the site never knew).
        $out['locked'] = (int) ($r['locked'] ?? 0) === 1;
        $out['boundBy'] = self::person((int) ($r['binder_id'] ?? 0), $names);
        return $out;
    }

    /**
     * #1545 (Austin 2026-12-18, pick A): who bound a Book, its "author" for the lock. A Book's pages each
     * name their own writer (often several: "By Ada, Bo and you"), so the one Lock belongs to the player
     * who bound it, kept as binder_id when its record is made (Books::publish, shelve): online the game
     * publishes a new Book from its binder's pack before it can go to anyone (the game's
     * js/book-travel.js, BOOK_WAIT), and a Copy is a new Book its copier bound. A record made before the
     * column has 0 there: its first publish or shelving in the log names the same player.
     */
    public static function binderOf(Db $db, array $row): int
    {
        $id = (int) ($row['binder_id'] ?? 0);
        if ($id > 0 || !self::isKey($row['book_key'] ?? null)) {
            return max(0, $id);
        }
        $first = $db->value('SELECT user_id FROM ' . $db->table(self::LOG) . " WHERE book_key = ? AND what IN ('publish', 'shelved') ORDER BY id ASC LIMIT 1", [(string) $row['book_key']]);
        return $first === null ? 0 : (int) $first;
    }

    /** #1545: a record with its binder found (binderOf), so full() names them. */
    public static function withBinder(Db $db, array $row): array
    {
        $row['binder_id'] = self::binderOf($db, $row);
        return $row;
    }

    /** #1545: whether $me may change or unbind a Book: unlocked, or $me bound it. */
    public static function mayChange(Db $db, array $row, int $me): bool
    {
        return (int) ($row['locked'] ?? 0) !== 1 || ($me > 0 && self::binderOf($db, $row) === $me);
    }

    /**
     * A hall with no members, released (lane hallrules, Austin 2026-12-08): every book on its bookcase goes
     * to its last member by mail, one letter a book carrying its key as a Book travels (a letter's "t",
     * which the game's mail collect gives the copy, then reads its words from Books), and is
     * marked taken out by them, so it keeps its key and may go back on a bookcase as any book taken out.
     * Runs inside Ledger::atomically, under LedgerHall's row lock. Returns how many books went.
     */
    public static function release(Db $db, int $gid, string $job, int $to, string $text, string $stamp): int
    {
        if ($to <= 0) {
            return 0;
        }
        $books = $db->table(self::BOOKS);
        $rows = $db->rows("SELECT * FROM {$books} WHERE group_id = ? AND job_id = ? AND status = 'shelved' ORDER BY shelved_at ASC, book_key ASC FOR UPDATE", [$gid, $job]);
        if ($rows === []) {
            return 0;
        }
        $mail = $db->table(LedgerMail::TABLE);
        $log = $db->table(self::LOG);
        foreach ($rows as $r) {
            // The Book goes as it travels everywhere (Austin 2026-12-12): its key and its cover, its
            // words read from here by the game that collects it (the game's js/copy-tags.js `book`).
            $tag = ['key' => (string) $r['book_key']];
            if (self::cover($r['cover'] ?? null) !== self::COVERS[0]) {
                $tag['cover'] = self::cover($r['cover']);
            }
            if (self::pic($r['pic'] ?? null) !== '') {
                $tag['pic'] = self::pic($r['pic']);
            }
            $tag = json_encode($tag, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $db->execute("INSERT INTO {$mail} (id, from_id, to_id, deliver_to, text, class_tsid, count, tag, currants, postage, status, created_at, deliver_at) VALUES (?, 0, ?, ?, ?, ?, 1, ?, 0, 0, 'sent', ?, ?)",
                [bin2hex(random_bytes(8)), $to, $to, $text, 'book', $tag, $stamp, $stamp]);
            $db->execute("UPDATE {$books} SET status = 'taken', taker_id = ?, taken_at = ? WHERE book_key = ?", [$to, $stamp, (string) $r['book_key']]);
            $db->execute("INSERT INTO {$log} (op, group_id, job_id, book_key, title, user_id, what, at) VALUES (NULL, ?, ?, ?, ?, ?, 'took', ?)", [$gid, $job, (string) $r['book_key'], (string) $r['title'], $to, $stamp]);
        }
        return count($rows);
    }

    private static function refused(string $why, string $text): array
    {
        return ['status' => 'refused', 'why' => $why, 'text' => $text];
    }
}
