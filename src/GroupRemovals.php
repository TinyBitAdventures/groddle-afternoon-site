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
 * A group's administrator removes a member, and may keep them out (I960, Austin 2026-12-30; Glitch had both:
 * groups/group.js can_ban, banned[], 161-164).
 *
 *   DELETE groddle/v1/groups/{id}/members/{uid} {"keepOut": bool}   answers as Groups::show, with removed: {id, name}
 *   DELETE groddle/v1/groups/{id}/removed/{uid}                     lets them back in: they may join again
 *
 * Only the administrator, and never an administrator. The member goes as one who leaves does: what is in their
 * boxes in the hall's shop comes back to them by mail (HallSocial::memberLeft), and what they gave the group
 * stays. Their game is told at once (the realtime server's group_out, which also takes them out of the group's
 * chat) and so is their bell on /chat/ (Notifications); the group's chat gets no line about it.
 *
 * Kept out covers every character of that player's login: joining and asking are refused to them
 * (refuse, in Groups::join and askToJoin). An invitation is refused only for the character who was removed: a
 * refusal for another one would tell a member whose it is.
 *
 * A group with a hall removes at most A_DAY people a day (ours): its members paid for that hall.
 *
 * The rows stay when the group lets somebody back or ends, so the team can see who was removed by whom.
 */
final readonly class GroupRemovals
{
    public const TABLE = 'groddle_group_removals';

    /** Removals a group with a hall may make in 24 hours. */
    public const A_DAY = 2;

    public const KEPT_OUT = 'You can\'t join that group.';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Delete, '/groddle/v1/groups/{id:\d+}/members/{uid:\d+}', policy: new Policy(Access::SignedIn))]
    public function remove(Request $request, string $id, string $uid): Response
    {
        $me = $this->minn->reader->userId;
        Logins::guard($request, $me);
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $gid = (int) $id;
        $who = (int) $uid;
        $keepOut = in_array($request->json()['keepOut'] ?? false, [true, 'yes', 1], true);
        $this->lead($gid, $me, 'Only the group\'s administrator can remove a member.');
        if ($who === $me) {
            throw new RestError('groddle_group_role', 'You can\'t remove yourself. Leave the group instead.', 400);
        }
        $name = (string) $db->value('SELECT name FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ?', [$gid]);
        $logins = new Logins($db);
        $login = $logins->loginOf($who);
        $all = $keepOut ? array_values(array_unique([$who, ...$logins->siblings($who)])) : [$who];
        $now = time();
        $hall = self::hall($db, $gid);
        Ledger::atomically($db, static function () use ($db, $gid, $me, $who, $login, $all, $keepOut, $now, $name, $hall): void {
            $members = $db->table(Groups::MEMBERS);
            $t = $db->table(self::TABLE);
            // The group's row holds two removals at once apart, for the count below.
            $db->rows('SELECT id FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ? FOR UPDATE', [$gid]);
            $roles = array_column($db->rows("SELECT user_id, role FROM {$members} WHERE group_id = ? AND user_id IN (?, ?) FOR UPDATE", [$gid, $me, $who]), 'role', 'user_id');
            if (($roles[$me] ?? '') !== 'admin') {
                throw new RestError('groddle_group_not_admin', 'Only the group\'s administrator can remove a member.', 403);
            }
            if (!isset($roles[$who])) {
                throw new RestError('groddle_group_not_member', 'They are not in the group.', 404);
            }
            if ($roles[$who] === 'admin') {
                throw new RestError('groddle_group_role', 'An administrator can\'t be removed.', 400);
            }
            if ($hall && self::left($db, $gid, $now) <= 0) {
                throw new RestError('groddle_group_removals', 'A group with a hall can remove ' . self::A_DAY . ' people a day. Try again tomorrow.', 429);
            }
            $db->execute("DELETE FROM {$members} WHERE group_id = ? AND user_id = ?", [$gid, $who]);
            $db->execute("INSERT INTO {$t} (group_id, user_id, login_id, removed_by, removed_at, group_name, keep_out) VALUES (?, ?, ?, ?, ?, ?, ?)", [$gid, $who, $login, $me, gmdate('Y-m-d H:i:s', $now), mb_substr($name, 0, 64), $keepOut ? 1 : 0]);
            if ($keepOut) {
                foreach ([Groups::REQUESTS, Groups::INVITES] as $waiting) {
                    $db->execute('DELETE FROM ' . $db->table($waiting) . ' WHERE group_id = ? AND user_id IN (?)', [$gid, $all]);
                }
            }
        });
        GroupBoards::left($db, $gid, $who);
        (new Groups($this->minn))->boxesBack($gid, $who);
        try {
            (new RealtimeCall($this->minn))->post('group_out', ['player' => $who, 'group' => $gid, 'name' => $name]);
        } catch (\Throwable) {
            // Their next groups list has it, within the hour at most.
        }
        Groups::tellMember($this->minn, $gid, $who, 'left');
        return $this->answer($gid, ['removed' => ['id' => $who, 'name' => (new Characters($db))->namesOf([$who])[$who] ?? Groups::UNNAMED_PLAYER, 'keptOut' => $keepOut]]);
    }

    #[Route(Method::Delete, '/groddle/v1/groups/{id:\d+}/removed/{uid:\d+}', policy: new Policy(Access::SignedIn))]
    public function letBack(Request $request, string $id, string $uid): Response
    {
        $me = $this->minn->reader->userId;
        Logins::guard($request, $me);
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $gid = (int) $id;
        $this->lead($gid, $me, 'Only the group\'s administrator can do that.');
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET keep_out = 0 WHERE group_id = ? AND user_id = ?', [$gid, (int) $uid]);
        return $this->answer($gid, ['letBack' => ['id' => (int) $uid, 'name' => (new Characters($db))->namesOf([(int) $uid])[(int) $uid] ?? Groups::UNNAMED_PLAYER]]);
    }

    /** The caller has to be the group's administrator; a group they are not in is missing. */
    private function lead(int $gid, int $me, string $words): void
    {
        $mine = Groups::memberOf($this->minn->db, $gid, $me);
        if ($mine === null) {
            throw new RestError('groddle_group_missing', 'Group not found', 404);
        }
        if ($mine['role'] !== 'admin') {
            throw new RestError('groddle_group_not_admin', $words, 403);
        }
    }

    private function answer(int $gid, array $more): Response
    {
        return Response::json((new Groups($this->minn))->whole($gid) + $more);
    }

    /** Refuses a player kept out of the group, whichever of their characters it is. */
    public static function refuse(Db $db, int $gid, int $who): void
    {
        if ($db->value('SELECT 1 FROM ' . $db->table(self::TABLE) . ' WHERE group_id = ? AND keep_out = 1 AND login_id = ? LIMIT 1', [$gid, (new Logins($db))->loginOf($who)]) !== null) {
            throw new RestError('groddle_group_kept_out', self::KEPT_OUT, 403);
        }
    }

    /** Whether this very character is kept out of the group (what an inviter may be told). */
    public static function has(Db $db, int $gid, int $who): bool
    {
        return $db->value('SELECT 1 FROM ' . $db->table(self::TABLE) . ' WHERE group_id = ? AND keep_out = 1 AND user_id = ? LIMIT 1', [$gid, $who]) !== null;
    }

    /**
     * Who is kept out of a group, the last first: for its administrator.
     *
     * @return array{keptOut: list<array{id: int, name: string}>}
     */
    public static function of(Db $db, int $gid): array
    {
        $ids = array_map(static fn (array $r): int => (int) $r['user_id'], $db->rows('SELECT user_id, MAX(id) AS n FROM ' . $db->table(self::TABLE) . ' WHERE group_id = ? AND keep_out = 1 GROUP BY user_id ORDER BY n DESC', [$gid]));
        $names = (new Characters($db))->namesOf($ids);
        return ['keptOut' => array_map(static fn (int $id): array => ['id' => $id, 'name' => $names[$id] ?? Groups::UNNAMED_PLAYER], $ids)];
    }

    private static function hall(Db $db, int $gid): bool
    {
        return $db->value('SELECT 1 FROM ' . $db->table(LedgerHall::TABLE) . " WHERE group_id = ? AND status IN ('claimed', 'built') AND orphan_at IS NULL LIMIT 1", [$gid]) !== null;
    }

    private static function left(Db $db, int $gid, int $now): int
    {
        return self::A_DAY - (int) $db->value('SELECT COUNT(*) FROM ' . $db->table(self::TABLE) . ' WHERE group_id = ? AND removed_at > ?', [$gid, gmdate('Y-m-d H:i:s', $now - 86400)]);
    }

    /** The removals of one player since $since, for their bell (Notifications). @return list<array{id: int, group: string, at: int}> */
    public static function told(Db $db, int $who, int $since): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'group' => (string) $r['group_name'], 'at' => (int) strtotime($r['removed_at'] . ' UTC')],
            $db->rows('SELECT id, group_name, removed_at FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ? AND removed_at >= ? ORDER BY id DESC LIMIT 10', [$who, gmdate('Y-m-d H:i:s', $since)]));
    }

    /** The question first, as the game asks it (js/groups.js GROUP_TEXT.removeAsk). */
    public static function ask(string $name, string $group, bool $hall): string
    {
        return implode(' ', array_filter([
            "Remove {$name} from {$group}?",
            $hall ? 'They can\'t go into its hall any more, and anything in their hall shop boxes goes back to them by mail.' : '',
            'What they gave the group stays, and they are told they are no longer in it.',
            $hall ? 'A group with a hall can remove ' . self::A_DAY . ' people a day.' : '',
        ]));
    }
}
