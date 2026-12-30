<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;

/**
 * A board for each group (I960, Austin 2026-12-30: "The board uses what the community boards already do"): its
 * topics are the Community boards' own (Community, CommunityPages), kept under the board name group-<id>, at
 * /chat/group-<id>/. What is different from a public board:
 *
 *   - only the group's members read it, start topics, reply, react or search it. Membership is read each time,
 *     so somebody who leaves or is removed loses it at once; to anybody else it is not there (404);
 *   - an administrator of the site who is not in the group opens only a topic with a reported post in it, and
 *     says nothing there; the console lists a group's posts only when they were reported (AdminCommunity);
 *   - it is never in the search of the public boards, a list of boards, a search engine or a shared cache;
 *   - the realtime server tells only the group's members that something was posted (web.go community_note);
 *   - the group's administrator and officers pin and lock its topics.
 */
final class GroupBoards
{
    public const PREFIX = 'group-';

    /** A board's name in an address: a public one's, or a group's. */
    public const ROUTE = '[a-z-]+|group-[1-9]\d{0,17}';

    public const ABOUT = 'Only the group reads this board.';

    /** Topics a group's board keeps pinned at once. */
    public const PINS = 5;

    public static function slug(int $gid): string
    {
        return self::PREFIX . $gid;
    }

    /** The group a board is for, or 0. */
    public static function idOf(mixed $board): int
    {
        return is_string($board) && preg_match('/^group-([1-9]\d{0,17})$/D', $board, $m) === 1 ? (int) $m[1] : 0;
    }

    public static function url(int $gid): string
    {
        return '/chat/' . self::slug($gid) . '/';
    }

    /** What a group's board is called, for a reader who is in the group; null for anybody else. */
    public static function nameFor(Db $db, string $board, int $user): ?string
    {
        $gid = self::idOf($board);
        return $gid <= 0 || $user <= 0 || Groups::memberOf($db, $gid, $user) === null ? null : self::nameOf($db, $gid);
    }

    /** "Pie Club's board", for somebody who may know it. */
    public static function nameOf(Db $db, int $gid): string
    {
        $name = $db->value('SELECT name FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ?', [$gid]);
        return is_string($name) && $name !== '' ? self::called($name) : 'A group\'s board';
    }

    public static function called(string $group): string
    {
        return $group . (str_ends_with($group, 's') ? '\' board' : '\'s board');
    }

    /** Whether the player pins and locks topics there: the group's administrator and its officers. */
    public static function leads(Db $db, string $board, int $user): bool
    {
        $gid = self::idOf($board);
        return $gid > 0 && in_array(Groups::memberOf($db, $gid, $user)['role'] ?? '', ['admin', 'officer'], true);
    }

    /** Whether the team may open a topic of a group they are not in: one of its posts was reported. */
    public static function reported(Db $db, int $thread): bool
    {
        return $db->value('SELECT 1 FROM ' . $db->table(Community::POSTS) . ' WHERE thread_id = ? AND reports > 0 LIMIT 1', [$thread]) !== null;
    }

    /** The boards of the groups the player is in. @return array<string, string> board => what it is called */
    public static function own(Db $db, int $user): array
    {
        $out = [];
        foreach ($db->rows('SELECT g.id, g.name FROM ' . $db->table(Groups::MEMBERS) . ' m JOIN ' . $db->table(Groups::TABLE) . ' g ON g.id = m.group_id WHERE m.user_id = ?', [$user]) as $g) {
            $out[self::slug((int) $g['id'])] = self::called((string) $g['name']);
        }
        return $out;
    }

    /** Somebody is out of the group: what its board had to tell them counts no more. */
    public static function left(Db $db, int $gid, int $user): void
    {
        $db->execute('UPDATE ' . $db->table(Community::NOTICES) . ' SET read_at = ? WHERE user_id = ? AND read_at IS NULL AND thread_id IN (SELECT id FROM ' . $db->table(Community::THREADS) . ' WHERE board = ?)', [gmdate('Y-m-d H:i:s'), $user, self::slug($gid)]);
    }

    /** The group ended: its topics are no more. */
    public static function ended(Db $db, int $gid): void
    {
        $db->execute('UPDATE ' . $db->table(Community::THREADS) . " SET status = 'deleted' WHERE board = ? AND status = 'open'", [self::slug($gid)]);
    }
}
