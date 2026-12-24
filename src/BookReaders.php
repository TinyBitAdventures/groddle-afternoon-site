<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;

/**
 * How many players have read a Book (idea I588, Austin 2026-12-24), for the players who wrote in it. Ours:
 * Glitch's Books and notes counted no readers.
 *
 * A player counts once per Book, the first time they turn to its first page (the game says so: POST
 * books/{key}/read, Books::readRoute). A login is one player, whichever of its characters reads. The Book's
 * own writers are not counted, one who only wrote in it later included.
 *
 * Nobody can be told who read. What is kept is one mark per Book and login: a keyed hash (the key comes from
 * the site's secrets, outside the database), no id, no name and no time, and it differs from Book to Book, so
 * marks cannot be matched between Books. No route gives a mark. The number itself goes only to a player who
 * wrote a page in the Book, on their own copy of its record (Books::bookRoute), and below FEW only the word
 * that there are not many yet; an administrator gets no more than anyone else. A Book that is unbound loses
 * its marks.
 */
final class BookReaders
{
    public const TABLE = 'groddle_book_readers';

    /** Below this many readers no number is given: with a few, a writer could tell who. */
    public const FEW = 5;

    private const LABEL = 'groddle-book-readers/1';

    /** This login's mark in this Book, or '' while the site has no secret to make one with (then nothing is counted). */
    private static function mark(string $key, int $login): string
    {
        $secret = StripeKeys::material();
        return $secret === '' || $login <= 0 ? '' : substr(hash_hmac('sha256', "{$key}\n{$login}", hash_hkdf('sha256', $secret, 32, self::LABEL)), 0, 32);
    }

    /** The players who wrote a page of a Book. @param array<string, mixed> $row @return list<int> */
    public static function writers(array $row): array
    {
        $pages = json_decode((string) ($row['pages'] ?? ''), true);
        $ids = array_map(static fn (mixed $p): int => is_array($p) ? (int) ($p['author'] ?? 0) : 0, is_array($pages) ? $pages : []);
        return array_values(array_unique(array_filter($ids, static fn (int $i): bool => $i > 0)));
    }

    /** Counts $me as a reader of this Book, once; nothing for its writers. @param array<string, mixed> $row */
    public static function add(Db $db, array $row, int $me): void
    {
        $key = (string) ($row['book_key'] ?? '');
        $logins = new Logins($db);
        $login = $logins->loginOf($me);
        foreach (self::writers($row) as $id) {
            if ($id === $me || $logins->loginOf($id) === $login) {
                return;
            }
        }
        $mark = self::mark($key, $login);
        if ($mark !== '') {
            $db->execute('INSERT IGNORE INTO ' . $db->table(self::TABLE) . ' (book_key, reader) VALUES (?, ?)', [$key, $mark]);
        }
    }

    /**
     * What a Book's record says of its readers to $me: nothing unless $me wrote in it, else ['readers' => n],
     * n null while they are fewer than FEW.
     *
     * @param array<string, mixed> $row
     * @return array{}|array{readers: int|null}
     */
    public static function forWriter(Db $db, array $row, int $me): array
    {
        $writers = self::writers($row);
        if ($me <= 0 || !in_array($me, $writers, true)) {
            return [];
        }
        $key = (string) $row['book_key'];
        $logins = new Logins($db);
        $own = array_values(array_filter(array_unique(array_map(static fn (int $id): string => self::mark($key, $logins->loginOf($id)), $writers))));
        try {
            $n = $own === [] ? 0 : (int) $db->value('SELECT COUNT(*) FROM ' . $db->table(self::TABLE) . ' WHERE book_key = ? AND reader NOT IN (?)', [$key, $own]);
        } catch (\mysqli_sql_exception) {
            // The table is not there yet (the engine makes it when it settles the tables).
            return [];
        }
        return ['readers' => $n < self::FEW ? null : $n];
    }

    /** A Book that is no more: its marks go with it. */
    public static function forget(Db $db, string $key): void
    {
        try {
            $db->execute('DELETE FROM ' . $db->table(self::TABLE) . ' WHERE book_key = ?', [$key]);
        } catch (\mysqli_sql_exception) {
            // No table, no marks.
        }
    }
}
