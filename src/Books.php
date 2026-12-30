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
 * A Book's words while it goes between players (Austin 2026-12-12: "I think we need to expand books to
 * work everywhere like normal items", reversing #1201 #1207). A Book (ours: the game's js/books.js,
 * notes bound into one item) is dropped, given, traded, mailed and auctioned like any pack item, and
 * every one of those paths carries a copy's words as its "t" (CopyTags). A Book's words are up to ten
 * notes' long, with a writer on every page, so they do not ride along: the Book travels as its key
 * alone ({key, cover}, CopyTags `book`), and its words wait here, in the Bookcase's own table
 * (HallLibrary::BOOKS), checked once:
 *
 *   POST groddle/v1/books         {"op":"bk-<16 hex>","book":{"key"?,"from"?,"title","pages":[{"title","body","author","copier"?}],"cover"?,"pic"?}}
 *        200 {"status":"published","book":Book}   (HallLibrary's Book: key, title, pages with author {id, name} | null)
 *        409 {"status":"refused","why":"empty","text"}
 *   GET  groddle/v1/books/{key}   200 Book | 404; to a player who wrote in it, "readers" too (I588, BookReaders)
 *   POST groddle/v1/books/{key}/read          you turned to its first page: counted once (I588)
 *        200 {"status":"read"} | 404
 *   POST groddle/v1/books/{key}/lock          {"locked":bool}   its binder only (#1545)
 *        200 {"status":"locked|unlocked","book":Book} | 409 {"status":"refused","why":"not-binder","text"} | 404
 *   POST groddle/v1/books/{key}/pages/{n}     {"title","body"}  page n (1..10) changed in place (#1545)
 *        200 {"status":"edited|unchanged","book":Book} | 409 {"status":"refused","why":"locked|not-yours|shelved|kept|blank","text"} | 400 | 404
 *
 * Publishing: the game publishes each Book of its pack that has no key before it can travel (its
 * js/book-travel.js). Its words are cleaned as a shelved Book's (HallLibrary::words) and each page's
 * writer found as a shelved Book's (HallLibrary::pagesOf: yours, another's whose very words reached
 * you, or the writer on the record of the Book it was copied from, `from`), and it is kept with status
 * OUT and a new key. A Book that already has a key is answered with the record under it (its words are
 * the site's, whatever the game sends); a key the site does not know (its record ended) is kept for
 * these words. The same op again answers as it was settled.
 *
 * Reading: anyone signed in reads a Book by its key, unless an administrator removed it: the key is
 * known only to whoever has held the Book or seen it on a shelf (16 random hex), and a Book handed on
 * is meant to be read. HallLibrary's own reading stays its members'.
 *
 * A Book on a Bookcase (HallLibrary) is the same record: shelving a published Book puts that record on
 * the shelf, and a Book taken out keeps its key when it travels on. Ours; Glitch had no player books.
 *
 * Editing and the lock (#1545, Austin 2026-12-18, pick A): a page is changed in place, by its own writer
 * only (as Write on a note: the page's author is the caller), its words cleaned as publishing cleans
 * them, the Book keeping its pages, their order and their writers; a Book on a shelf, or one out with
 * someone else from a Bookcase, is not changed. Who bound a Book (HallLibrary::binderOf) may lock it:
 * locked, the site refuses its page edits and its unbinding (HallLibrary unbind) to everyone else. The
 * lock is the record's, so it goes wherever the Book goes (a gift, a trade, a letter, a shelf and back).
 */
final readonly class Books
{
    /** A record of a Book out in the world, published to travel (HallLibrary's statuses: shelved, taken, removed). */
    public const OUT = 'out';

    /** Publishes one player may make an hour (a Book is published once; ours). */
    public const PUBLISH_LIMIT = 120;
    public const PUBLISH_WINDOW = 3600;

    public const TEXT_BUSY = 'Too many books at once. Try again in a little while.';

    /** #1545: page edits and lock changes one player may make a minute (ours). */
    public const CHANGE_LIMIT = 30;
    public const CHANGE_WINDOW = 60;

    /** I588: Books a player may say they read in CHANGE_WINDOW seconds. */
    public const READ_LIMIT = 40;

    public const TEXT_LOCKED = 'This book is locked. Only the one who bound it can change it or unbind it.';
    public const TEXT_NOT_BINDER = 'Only the one who bound this book can lock it.';
    public const TEXT_NOT_YOURS = 'That page is not yours to change.';
    public const TEXT_ON_SHELF = 'That book is on a shelf. Take it out first.';
    public const TEXT_BLANK = 'A page needs a title or some words. Unbind the book to take a page out.';
    public const TEXT_SLOW = 'Slow down a little. Try again in a moment.';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, '/groddle/v1/books', policy: new Policy(Access::SignedIn))]
    public function publishRoute(Request $request): Response
    {
        $body = $request->json();
        $op = $body['op'] ?? null;
        if (!is_string($op) || preg_match('/^bk-[0-9a-f]{16}$/', $op) !== 1 || !is_array($body['book'] ?? null)) {
            throw new RestError('groddle_book_invalid', 'Not a book.', 400);
        }
        $me = $this->minn->reader->userId;
        $throttle = new Throttle($this->minn->db, 'groddle-afternoon.book-publish', self::PUBLISH_LIMIT, self::PUBLISH_WINDOW);
        if ($throttle->retryAfter('u' . $me) !== null) {
            throw new RestError('groddle_book_busy', self::TEXT_BUSY, 429);
        }
        $throttle->hit('u' . $me);
        $out = Ledger::atomically($this->minn->db, fn () => self::publish($this->minn->db, $op, $body['book'], $me, time()));
        if ($out['status'] === 'published') {
            $out['book'] = $this->bookOut($out['row']);
            unset($out['row']);
        }
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    #[Route(Method::Get, '/groddle/v1/books/{key:[0-9a-f]{16}}', policy: new Policy(Access::SignedIn))]
    public function bookRoute(Request $request, string $key): Response
    {
        $row = $this->minn->db->row('SELECT * FROM ' . $this->minn->db->table(HallLibrary::BOOKS) . ' WHERE book_key = ?', [$key]);
        if ($row === null || $row['status'] === 'removed') {
            throw new RestError('groddle_book_missing', 'That book is no more.', 404);
        }
        self::guardAccess($this->minn->db, $row, $this->minn->reader->userId);
        // I588: how many have read it, for a player who wrote in it and nobody else (BookReaders).
        return Response::json($this->bookOut($row) + BookReaders::forWriter($this->minn->db, $row, $this->minn->reader->userId));
    }

    /**
     * I588: you turned to a Book's first page. It counts you once (BookReaders). The answer is the same for a
     * first reading, another one and a writer's, so it tells nothing.
     */
    #[Route(Method::Post, '/groddle/v1/books/{key:[0-9a-f]{16}}/read', policy: new Policy(Access::SignedIn))]
    public function readRoute(Request $request, string $key): Response
    {
        $db = $this->minn->db;
        $me = $this->slowDown('read', self::READ_LIMIT);
        $row = $db->row('SELECT * FROM ' . $db->table(HallLibrary::BOOKS) . ' WHERE book_key = ?', [$key]);
        if ($row === null) {
            throw new RestError('groddle_book_missing', 'That book is no more.', 404);
        }
        self::guardAccess($db, $row, $me);
        if ($db->value('SELECT 1 FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$me]) !== null) {
            BookReaders::add($db, $row, $me);
        }
        return Response::json(['status' => 'read']);
    }

    /** #1545: its binder locks or unlocks a Book (lock). */
    #[Route(Method::Post, '/groddle/v1/books/{key:[0-9a-f]{16}}/lock', policy: new Policy(Access::SignedIn))]
    public function lockRoute(Request $request, string $key): Response
    {
        $me = $this->slowDown();
        $locked = $request->json()['locked'] ?? null;
        if (!is_bool($locked)) {
            throw new RestError('groddle_book_invalid', 'Lock it or unlock it.', 400);
        }
        return $this->answer(Ledger::atomically($this->minn->db, fn () => self::lock($this->minn->db, $key, $me, $locked)));
    }

    /** #1545: one page of a Book changed in place by its writer (editPage). */
    #[Route(Method::Post, '/groddle/v1/books/{key:[0-9a-f]{16}}/pages/{page:\d{1,2}}', policy: new Policy(Access::SignedIn))]
    public function pageRoute(Request $request, string $key, string $page): Response
    {
        $me = $this->slowDown();
        $body = $request->json();
        return $this->answer(Ledger::atomically($this->minn->db, fn () => self::editPage($this->minn->db, $key, (int) $page, $body, $me)));
    }

    /** The caller, once the change throttle lets them through. */
    private function slowDown(string $what = 'change', int $limit = self::CHANGE_LIMIT): int
    {
        $me = $this->minn->reader->userId;
        $throttle = new Throttle($this->minn->db, "groddle-afternoon.book-{$what}", $limit, self::CHANGE_WINDOW);
        if ($throttle->retryAfter('u' . $me) !== null) {
            throw new RestError('groddle_book_busy', self::TEXT_SLOW, 429);
        }
        $throttle->hit('u' . $me);
        return $me;
    }

    /** @param array{status: string, row?: array, why?: string, text?: string} $out */
    private function answer(array $out): Response
    {
        if ($out['status'] === 'missing') {
            throw new RestError('groddle_book_missing', 'That book is no more.', 404);
        }
        if ($out['status'] === 'no-page') {
            throw new RestError('groddle_book_page', 'That book has no such page.', 400);
        }
        if (isset($out['row'])) {
            $out['book'] = $this->bookOut($out['row']);
            unset($out['row']);
        }
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /**
     * #1545: lock or unlock a Book (see the class comment): only its binder (HallLibrary::binderOf). The
     * binder found from the log is kept on the record from then on. Runs inside Ledger::atomically.
     *
     * @return array{status: string, row?: array, why?: string, text?: string}
     */
    public static function lock(Db $db, string $key, int $me, bool $locked): array
    {
        $books = $db->table(HallLibrary::BOOKS);
        $row = $db->row("SELECT * FROM {$books} WHERE book_key = ? FOR UPDATE", [$key]);
        if ($row === null || $row['status'] === 'removed') {
            return ['status' => 'missing'];
        }
        $binder = HallLibrary::binderOf($db, $row);
        if ($me <= 0 || $binder !== $me) {
            return ['status' => 'refused', 'why' => 'not-binder', 'text' => self::TEXT_NOT_BINDER];
        }
        $db->execute("UPDATE {$books} SET locked = ?, binder_id = ? WHERE book_key = ?", [$locked ? 1 : 0, $binder, $key]);
        return ['status' => $locked ? 'locked' : 'unlocked', 'row' => $db->row("SELECT * FROM {$books} WHERE book_key = ?", [$key])];
    }

    /**
     * #1545: page $n (1-based) of a Book changed in place (see the class comment). Refused: locked by its
     * binder to anyone else; a page another wrote; on a shelf; out of a Bookcase with someone else; left
     * with no words. Its words cleaned as publishing cleans a page (HallLibrary::words: LedgerGift::text,
     * the word filter, a note's limits). Only that page's title and words change: no page is added,
     * dropped or moved, and its writer stays the caller. Runs inside Ledger::atomically.
     *
     * @return array{status: string, row?: array, why?: string, text?: string}
     */
    public static function editPage(Db $db, string $key, int $n, array $sent, int $me): array
    {
        $books = $db->table(HallLibrary::BOOKS);
        $row = $db->row("SELECT * FROM {$books} WHERE book_key = ? FOR UPDATE", [$key]);
        if ($row === null || $row['status'] === 'removed') {
            return ['status' => 'missing'];
        }
        if (!HallLibrary::mayChange($db, $row, $me)) {
            return ['status' => 'refused', 'why' => 'locked', 'text' => self::TEXT_LOCKED];
        }
        if ($row['status'] === 'shelved') {
            return ['status' => 'refused', 'why' => 'shelved', 'text' => self::TEXT_ON_SHELF];
        }
        if ($row['status'] === 'taken' && (int) $row['taker_id'] !== $me) {
            return ['status' => 'refused', 'why' => 'kept', 'text' => HallLibrary::TEXT_KEPT];
        }
        $pages = json_decode((string) $row['pages'], true);
        $pages = is_array($pages) ? array_values(array_filter($pages, 'is_array')) : [];
        if ($n < 1 || $n > count($pages) || $n > HallLibrary::PAGES) {
            return ['status' => 'no-page'];
        }
        $page = $pages[$n - 1];
        if ($me <= 0 || (int) ($page['author'] ?? 0) !== $me) {
            return ['status' => 'refused', 'why' => 'not-yours', 'text' => self::TEXT_NOT_YOURS];
        }
        $title = LedgerGift::text($sent['title'] ?? '', LedgerBoard::TITLE, false);
        $body = LedgerGift::text($sent['body'] ?? '', LedgerBoard::BODY, true);
        if ($title === '' && $body === '') {
            return ['status' => 'refused', 'why' => 'blank', 'text' => self::TEXT_BLANK];
        }
        if ($title === (string) ($page['title'] ?? '') && $body === (string) ($page['body'] ?? '')) {
            return ['status' => 'unchanged', 'row' => $row];
        }
        // The page keeps its writer (and a copied page its copier): only its words change.
        $pages[$n - 1] = ['title' => $title, 'body' => $body] + $page;
        $db->execute("UPDATE {$books} SET pages = ? WHERE book_key = ?", [(string) json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $key]);
        return ['status' => 'edited', 'row' => $db->row("SELECT * FROM {$books} WHERE book_key = ?", [$key])];
    }

    /**
     * Keeps a Book's words under a key (see the class comment). Runs inside Ledger::atomically.
     *
     * @return array{status: string, row?: array, why?: string, text?: string}
     */
    public static function publish(Db $db, string $op, array $sent, int $me, int $now): array
    {
        $books = $db->table(HallLibrary::BOOKS);
        $log = $db->table(HallLibrary::LOG);
        $done = $db->row("SELECT book_key FROM {$log} WHERE op = ?", [$op]);
        if ($done !== null) {
            $row = $db->row("SELECT * FROM {$books} WHERE book_key = ?", [(string) $done['book_key']]);
            if ($row !== null) {
                self::guardAccess($db, $row, $me);
                return ['status' => 'published', 'row' => $row];
            }
        }
        $key = HallLibrary::isKey($sent['key'] ?? null) ? (string) $sent['key'] : null;
        $row = $key === null ? null : $db->row("SELECT * FROM {$books} WHERE book_key = ? FOR UPDATE", [$key]);
        if ($row !== null) {
            self::guardAccess($db, $row, $me);
        } else {
            $words = HallLibrary::words($sent);
            if ($words === null) {
                return ['status' => 'refused', 'why' => 'empty', 'text' => HallLibrary::TEXT_EMPTY];
            }
            $source = HallLibrary::isKey($sent['from'] ?? null) ? $db->row("SELECT pages, status, group_id FROM {$books} WHERE book_key = ?", [$sent['from']]) : null;
            if ($source !== null && !self::mayRead($db, $source, $me)) {
                $source = null;
            }
            $pages = HallLibrary::pagesOf($db, $me, $words, $source);
            $key ??= bin2hex(random_bytes(8));
            $authors = array_values(array_unique(array_map(static fn (array $p): int => $p['author'], $pages)));
            // #1545: its binder is whoever publishes it new (HallLibrary::binderOf).
            $db->execute("INSERT INTO {$books} (book_key, group_id, job_id, title, pages, authors, page_count, poster_id, shelved_at, status, taker_id, reports, cover, pic, bay, binder_id) VALUES (?, 0, '', ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, 1, ?)", [
                $key, $words['title'], (string) json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), HallLibrary::authorText($authors), count($pages), $me, gmdate('Y-m-d H:i:s', $now), self::OUT, $me, $words['cover'], $words['pic'], $me,
            ]);
            $row = $db->row("SELECT * FROM {$books} WHERE book_key = ?", [$key]);
        }
        $db->execute("INSERT INTO {$log} (op, group_id, job_id, book_key, title, user_id, what, at) VALUES (?, 0, '', ?, ?, ?, 'publish', ?)", [$op, $key, (string) $row['title'], $me, gmdate('Y-m-d H:i:s', $now)]);
        return ['status' => 'published', 'row' => $row];
    }

    /** Refuses removed books (404) and group-hall shelved books to non-members unless an Open House is running (403). */
    private static function guardAccess(Db $db, array $row, int $me): void
    {
        if (($row['status'] ?? '') === 'removed') {
            throw new RestError('groddle_book_missing', 'That book is no more.', 404);
        }
        $gid = (int) ($row['group_id'] ?? 0);
        if ($gid > 0 && ($row['status'] ?? '') === 'shelved' && Groups::memberOf($db, $gid, $me) === null && !HallSocial::isOpen($db, $gid, time())) {
            throw new RestError('groddle_hall_not_member', HallLibrary::TEXT_NOT_MEMBER, 403);
        }
    }

    /** Whether $me may read $row's words (for source-copy attribution). */
    private static function mayRead(Db $db, array $row, int $me): bool
    {
        if (($row['status'] ?? '') === 'removed') {
            return false;
        }
        $gid = (int) ($row['group_id'] ?? 0);
        if ($gid > 0 && ($row['status'] ?? '') === 'shelved') {
            return Groups::memberOf($db, $gid, $me) !== null || HallSocial::isOpen($db, $gid, time());
        }
        return true;
    }

    /** A record as the game reads it (HallLibrary's Book), with its writers' names. */
    private function bookOut(array $row): array
    {
        $row = HallLibrary::withBinder($this->minn->db, $row);
        $ids = array_values(array_unique(array_filter(HallLibrary::rowIds($row), static fn (int $i): bool => $i > 0)));
        return HallLibrary::full($row, $ids === [] ? [] : (new Characters($this->minn->db))->namesOf($ids));
    }
}
