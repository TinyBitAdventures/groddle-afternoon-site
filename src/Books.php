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
 *   POST groddle/v1/books         {"op":"bk-<16 hex>","book":{"key"?,"from"?,"title","pages":[{"title","body","author","copier"?}],"cover"?}}
 *        200 {"status":"published","book":Book}   (HallLibrary's Book: key, title, pages with author {id, name} | null)
 *        409 {"status":"refused","why":"empty","text"}
 *   GET  groddle/v1/books/{key}   200 Book | 404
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
 */
final readonly class Books
{
    /** A record of a Book out in the world, published to travel (HallLibrary's statuses: shelved, taken, removed). */
    public const OUT = 'out';

    /** Publishes one player may make an hour (a Book is published once; ours). */
    public const PUBLISH_LIMIT = 120;
    public const PUBLISH_WINDOW = 3600;

    public const TEXT_BUSY = 'Too many books at once. Try again in a little while.';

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
        return Response::json($this->bookOut($row));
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
            $db->execute("INSERT INTO {$books} (book_key, group_id, job_id, title, pages, authors, page_count, poster_id, shelved_at, status, taker_id, reports, cover, bay) VALUES (?, 0, '', ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 1)", [
                $key, $words['title'], (string) json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), HallLibrary::authorText($authors), count($pages), $me, gmdate('Y-m-d H:i:s', $now), self::OUT, $me, $words['cover'],
            ]);
            $row = $db->row("SELECT * FROM {$books} WHERE book_key = ?", [$key]);
        }
        $db->execute("INSERT INTO {$log} (op, group_id, job_id, book_key, title, user_id, what, at) VALUES (?, 0, '', ?, ?, ?, 'publish', ?)", [$op, $key, (string) $row['title'], $me, gmdate('Y-m-d H:i:s', $now)]);
        return ['status' => 'published', 'row' => $row];
    }

    /** Refuses removed books (404) and group-hall shelved books to non-members (403). */
    private static function guardAccess(Db $db, array $row, int $me): void
    {
        if (($row['status'] ?? '') === 'removed') {
            throw new RestError('groddle_book_missing', 'That book is no more.', 404);
        }
        if ((int) ($row['group_id'] ?? 0) > 0 && ($row['status'] ?? '') === 'shelved' && Groups::memberOf($db, (int) $row['group_id'], $me) === null) {
            throw new RestError('groddle_hall_not_member', HallLibrary::TEXT_NOT_MEMBER, 403);
        }
    }

    /** Whether $me may read $row's words (for source-copy attribution). */
    private static function mayRead(Db $db, array $row, int $me): bool
    {
        if (($row['status'] ?? '') === 'removed') {
            return false;
        }
        if ((int) ($row['group_id'] ?? 0) > 0 && ($row['status'] ?? '') === 'shelved') {
            return Groups::memberOf($db, (int) $row['group_id'], $me) !== null;
        }
        return true;
    }

    /** A record as the game reads it (HallLibrary's Book), with its writers' names. */
    private function bookOut(array $row): array
    {
        $ids = array_values(array_unique(array_filter(HallLibrary::rowIds($row), static fn (int $i): bool => $i > 0)));
        return HallLibrary::full($row, $ids === [] ? [] : (new Characters($this->minn->db))->namesOf($ids));
    }
}
