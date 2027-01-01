<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Content\Users;
use Minn\Db;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Json;
use Minn\RestError;

/**
 * groddle/v1/groups: player groups in multiplayer (register G326), the
 * rules of GameServerJS groups/group.js and players/inc_groups.js, and the
 * signed list the realtime server lets a player open group chat and the
 * game-wide channels with (groddle-afternoon-server channels.go).
 *
 * A group has a name, a description and a mode (group.js:24-35 doCreate:
 * public, private, or by request, the source's public_apply: I804, Austin
 * 2026-12-28). Its creator is its
 * administrator (group.js:76-80, level 1); everyone joining is a member
 * (group.js:150-202). Anyone may find and join a public group; a private
 * one takes an invitation from a member (group.js:1203-1235 invite: the
 * inviter must be in the group; 1237-1260 accepting joins; 1262-1292
 * declining). A group by request is found like a public one, and joined by
 * asking (group.js:1473-1520 apply): its administrator and officers (Glitch:
 * whoever had can_approve) accept or decline. A request waits REQUEST_DAYS,
 * then it is as if it was never made; one declined keeps that player from
 * asking again as long (ours). A player is in at most MAX_GROUPS groups (config_prod.js:39
 * max_groups; inc_groups.js:261 and group.js:267 report it). Leaving is
 * leaving (group.js:886-939); when the administrator leaves, the
 * longest-standing officer, else the longest-standing member, takes over
 * (get_promote_candidate 826-884: the next level down, earliest joined), and
 * when the last member leaves the group is gone (group.js:931-936 doDelete).
 * The promotion is written at leave(); a group left without an administrator by
 * older code has its heir written as administrator the first time it is read
 * (membersOf), never worked out again on each read. The administrator may hand
 * the role to another member, stepping down to officer (setMember, role admin;
 * groupadmin). The administrator may
 * rename the group and change its description (group.js:494-499
 * admin_edit set label and desc); a new name is told to the realtime
 * server (RealtimeCall group_rename, groddle-afternoon-server
 * group_rename.go), which puts one line in the group's chat (ours, Austin's
 * ruling, register G1300). Removing a member is
 * GroupRemovals (I960). Roles (hallsocial1203, Austin 2026-12-02): Glitch's two default levels
 * kept their names, 1 "Administrator" (role 'admin', the group's creator,
 * every permission) and 2 "Member" (group.js:46-50); Glitch let an
 * administrator add roles of their own between them (admin_add_role
 * 586-679), and the one the remake adds is 'officer', "Officer" (ours). The
 * administrator names officers; the administrator and officers choose which
 * members may decorate the group's hall (the column `decorate`; an
 * administrator or officer always may): PUT groddle/v1/groups/{id}/members/{uid}. A group hall is made on a street (LedgerHall);
 * each card here says which one the group owns (G1301, #696: `hall`, the
 * hall's job id, which the game names by its street), as Glitch made the
 * group the hall's owner (quest.js 1846-1859).
 *
 * Each answer about the caller carries a watch token: their group ids and
 * the channels they may use, signed with the realtime secret
 * (RealtimeTicket::sign), which the game hands the realtime server
 * (groups_watch). The channels (config_prod.js:1290-1294): Global Chat for
 * everyone; Live Help, which is the newbie channel under level 11
 * (main.js:579-585), read from the multiplayer save; the Trade Channel with
 * the Trade Channelling upgrade (player.js:3404 canJoinTradeChat). The
 * cones of silence (player.js:2908-2933, main.js:5809-5833) are the user
 * meta groddle_cone_of_silence: "chat", "help" or "chat,help", set by the
 * site's people (wp user meta update <id> groddle_cone_of_silence chat).
 *
 * The chats a character keeps open (Austin 2026-12-02, #910 and idea I334):
 * the channels opened, the chats muted and the group chats closed, kept per
 * character in user meta groddle_chats (CHATS_META) and carried in every
 * answer about the caller as `chats` (null until the game first stores one),
 * so a phone and a computer show the same chats. PUT groddle/v1/groups/chats
 * stores them. A group's chat opens by itself for its members unless they
 * closed it. A character's first list keeps its groups quiet (calls1203,
 * Austin 2026-12-02): joined, out of sight until a line comes, then shown
 * with its count. Ours: Glitch's client kept its open chat panes itself.
 *
 * An invitation is told to the realtime server (RealtimeCall group_invite,
 * groddle-afternoon-server group_invite.go), which tells the invitee's game
 * at once, as Glitch told the invitee (group.js:1203-1235 invite,
 * invitee.groups_invited and its groups_invite callback).
 *
 * REST rules: signed in, the cookie with its nonce; the user is the caller,
 * never read from the request.
 */
final readonly class Groups
{
    public const TABLE = 'groddle_groups';

    public const MEMBERS = 'groddle_group_members';

    public const INVITES = 'groddle_group_invites';

    /** I804: who asks to join a group that is by request, and when; declined_at once somebody said no. */
    public const REQUESTS = 'groddle_group_requests';

    /** How long a request waits, and how long a declined one keeps the player from asking again (ours). */
    public const REQUEST_DAYS = 14;

    /** The most groups a player may be asking to join at once (ours). */
    public const REQUESTS_MAX = 10;

    /** config_prod.js:39 max_groups. */
    public const MAX_GROUPS = 20;

    /** main.js:580 stats_get_level() < 11: the newbie Live Help. */
    public const NEWBIE_BELOW = 11;

    /** The imagination upgrade the Trade Channel needs (player.js:3404). */
    public const TRADE_UPGRADE = 'trade_channel';

    /** A group's name: a character name's letters (PlayerAccount::NAME), up to 32 of them. */
    public const NAME = '/^[A-Za-z0-9](?:[A-Za-z0-9 _-]{1,30})[A-Za-z0-9]$/';

    public const DESCRIPTION_MAX = 300;

    /** Another group has the name (create and edit). */
    public const TAKEN = 'There is already a group with that name. Try another.';

    /** An inviter with no character name: "Someone", as LedgerBoard.php and the realtime server say (the game's js/player-names.js UNNAMED_PLAYER). Our own word: no fallback name survives in the original. */
    public const UNNAMED_PLAYER = 'Someone';

    public const MODES = ['public', 'request', 'private'];

    /** Seconds a watch token is good for (the game asks for a fresh one well before). */
    public const WATCH_TTL = 3600;

    /** Groups one search answers. */
    public const SEARCH_LIMIT = 30;

    public const SILENCE_META = 'groddle_cone_of_silence';

    /** The chats a character keeps open (chats()): user meta, JSON. */
    public const CHATS_META = 'groddle_chats';

    /** The game-wide channels a character may keep open (the game's js/groups.js CHANNELS). */
    public const CHANNELS = ['global', 'help', 'trade', 'greeters'];

    /** The most chats muted, and group chats closed, kept. */
    public const CHATS_MAX = 64;

    /** Roles, highest first: Glitch's level 1 and 2 (group.js:46-50), and the officer between them (ours). */
    public const ROLES = ['admin', 'officer', 'member'];

    /** The roles' names (group.js:46-50 label_single; Officer ours), as the game's js/group-hall-social.js ROLE_TEXT. */
    public const ROLE_TEXT = ['admin' => 'Administrator', 'officer' => 'Officer', 'member' => 'Member'];

    /**
     * What an officer may do, said where Make officer is offered (the game's GROUP_TEXT.officerLine says the
     * same): every check that refuses a member and lets an officer by (HallExtras withdraw, crest and hopper
     * output; HallSocial open house and upgrades; HallShrine the Giant's vote; setMember decorate) and what
     * stays the administrator's (edit, setMember role, HallLibrary titles).
     */
    public const OFFICER_LINE = "Officers can take currants out of the group bank, change the crest, choose where the hopper's batches go, open the hall, start its upgrades, open a vote for its Giant, name the Library's bays, release a member's shop box, answer people who ask to join, and choose who decorates. Only the administrator renames the group, names officers and removes members.";

    /**
     * I461: who can join, changed by the administrator (ours: Glitch asked only when the group was made,
     * group.js:33). The game says the same words (js/group-privacy.js; tests/group-privacy-site.test.js
     * keeps them equal).
     */
    public const PUBLIC_YES = 'Make it public';
    public const MODE_BAD = 'A group is public, by request or private.';
    /** Groups whose name or privacy the realtime server has not heard yet: {"at": last try, "ids": [...]}. */
    public const UNSENT_OPTION = 'groddle_groups_unsent';
    /** How long between tries, in seconds, for the whole site. */
    public const UNSENT_EVERY = 60;

    /** The question before a private group goes public. */
    public static function publicAsk(string $name): string
    {
        return "Make {$name} public? Anyone can join, and new members can read the group chat's recent lines.";
    }

    /** What happens if the group goes to $mode. */
    public static function privacyLine(string $mode, int $members, bool $hall): string
    {
        if ($mode === 'private') {
            $stay = $members === 1 ? 'You stay in it.' : "Your {$members} members stay.";
            return $stay . ($hall ? ' Your hall\'s sign will read "A Private Group" to everyone else, and the group leaves Find Groups.' : ' The group leaves Find Groups, and new members need an invitation.');
        }
        if ($mode === 'request') {
            return 'Anyone can find the group and ask to join. Its administrator and officers say yes or no.' . ($hall ? " Your hall's sign will show the group's name." : '');
        }
        return "Anyone can find the group and join it. New members can read the group chat's recent lines." . ($hall ? " Your hall's sign will show the group's name." : '');
    }

    /** The hand-over's question, naming the person (the game's GROUP_TEXT.handOverAsk). */
    public static function handOverAsk(string $name, bool $officers = true): string
    {
        return "Make {$name} the group's administrator? You'll become " . ($officers ? 'an officer.' : 'a member.');
    }

    public function __construct(private Seams $minn)
    {
    }

    /** The caller's groups, invitations, channels and the watch token. */
    #[Route(Method::Get, '/groddle/v1/groups', policy: new Policy(Access::SignedIn))]
    public function mine(Request $request): Response
    {
        $this->tellUnsent();
        return Response::json($this->answer());
    }

    /**
     * Stores the chats the caller keeps open: {channels: ["global", ...], muted: ["help", "group:12", ...],
     * closed: [12, ...], quiet: [14, ...]} (each list checked: known channels, chat names, group ids; at most CHATS_MAX).
     * Answers {chats} as stored.
     */
    #[Route(Method::Put, '/groddle/v1/groups/chats', policy: new Policy(Access::SignedIn))]
    public function keepChats(Request $request): Response
    {
        $body = $request->json();
        foreach (['channels', 'muted', 'closed', 'quiet'] as $k) {
            if (array_key_exists($k, $body) && !is_array($body[$k])) {
                throw new RestError('groddle_chats_invalid', 'Say which chats as lists.', 400);
            }
        }
        $chats = self::chatsShape($body);
        (new Users($this->minn->db))->setMeta($this->me(), self::CHATS_META, (string) json_encode($chats));
        return Response::json(['chats' => $chats])->withHeader('Cache-Control', 'private, no-store');
    }

    /** The groups anyone can join or ask to join, by name (or the biggest, with no words), for Find a group. */
    #[Route(Method::Get, '/groddle/v1/groups/search', policy: new Policy(Access::SignedIn))]
    public function search(Request $request): Response
    {
        $q = self::query($request->query('q', ''));
        $rows = self::listed($this->minn->db, $q);
        $in = array_flip(array_map(static fn (array $r): int => (int) $r['group_id'], $this->minn->db->rows('SELECT group_id FROM ' . $this->minn->db->table(self::MEMBERS) . ' WHERE user_id = ?', [$this->me()])));
        $out = [];
        $halls = $this->halls(array_map(static fn (array $r): int => (int) $r['id'], $rows));
        foreach ($rows as $r) {
            $out[] = self::card($r, $halls) + ['member' => isset($in[(int) $r['id']])];
        }
        return Response::json(['q' => $q, 'groups' => $out]);
    }

    /** What was typed to find a group: one line, no longer than a name. */
    public static function query(mixed $q): string
    {
        return mb_substr(trim(preg_replace('/[\s\p{C}]+/u', ' ', is_string($q) ? mb_scrub($q) : '') ?? ''), 0, 32);
    }

    /**
     * The groups anybody may find, those with $q in their name: the biggest first, or the newest. Never a private one.
     * The game's Find Groups and the website's Groups page (GroupsPage) both ask here.
     *
     * @return list<array<string, mixed>> rowsOf
     */
    public static function listed(Db $db, string $q, int $limit = self::SEARCH_LIMIT, bool $newest = false): array
    {
        $where = "WHERE g.mode IN ('public', 'request')" . ($q === '' ? '' : ' AND g.name_key LIKE ?');
        return self::rowsOf($db, $where, $q === '' ? [] : ['%' . addcslashes(strtolower($q), '%_\\') . '%'], ($newest ? '' : 'members DESC, ') . 'g.created_at DESC, g.id DESC LIMIT ' . max(1, $limit));
    }

    /** Groups as a list shows them (g: the groups): $from joins and narrows them. @return list<array<string, mixed>> */
    public static function rowsOf(Db $db, string $from, array $params, string $order, string $more = ''): array
    {
        return $db->rows('SELECT g.id, g.name, g.description, g.mode, g.created_at, (SELECT COUNT(*) FROM ' . $db->table(self::MEMBERS) . ' m WHERE m.group_id = g.id) AS members, '
            . '(SELECT 1 FROM ' . $db->table(LedgerHall::TABLE) . " h WHERE h.group_id = g.id AND h.status = 'built' AND h.orphan_at IS NULL LIMIT 1) AS hall" . ($more === '' ? '' : ', ' . $more)
            . ' FROM ' . $db->table(self::TABLE) . " g {$from} ORDER BY {$order}", $params);
    }

    /** One group: what it is and who is in it (public groups and those by request to anyone, private ones to members and invitees). */
    #[Route(Method::Get, '/groddle/v1/groups/{id:\d+}', policy: new Policy(Access::SignedIn))]
    public function show(Request $request, string $id): Response
    {
        $group = $this->group((int) $id);
        return Response::json($this->shown($group));
    }

    /**
     * The group's administrator changes it (group.js:494-499 admin_edit,
     * which the website's group pages called; level 1, Administrator, held
     * every permission, group.js:46-50, 310): its name, with every rule a new
     * group's name has (create), its description, and who can join (I461:
     * mode, public or private; a private group goes public only with
     * confirm: true, since new members read the chat's recent lines). Each
     * field the body may change is checked into $changes. A new name or mode
     * goes to the realtime server, which tells the members in the group's
     * chat and corrects the hall's sign (group_rename.go, group_mode.go); it
     * is kept whether or not the server answers, and told again until it
     * does (tellUnsent). Members and invitations stay as they are. Anyone
     * else is refused; answers as show() does.
     */
    #[Route(Method::Put, '/groddle/v1/groups/{id:\d+}', policy: new Policy(Access::SignedIn))]
    public function edit(Request $request, string $id): Response
    {
        $group = $this->group((int) $id);
        $me = $this->me();
        if ($this->memberRole($group, $me) !== 'admin') {
            throw new RestError('groddle_group_not_admin', 'Only the group\'s administrator can change it.', 403);
        }
        $body = $request->json();
        $changes = [];
        $fields = [];
        if (array_key_exists('name', $body)) {
            $name = self::name($body['name']);
            $problem = self::nameProblem($name);
            if ($problem !== null) {
                $fields['name'] = $problem;
            } elseif ($name !== (string) $group['name']) {
                $changes['name'] = $name;
                $changes['name_key'] = strtolower($name);
            }
        }
        if (array_key_exists('description', $body)) {
            $description = self::description($body['description']);
            if ($description === null) {
                $fields['description'] = 'Descriptions are up to ' . self::DESCRIPTION_MAX . ' characters.';
            } else {
                $changes['description'] = $description;
            }
        }
        if (array_key_exists('mode', $body)) {
            $mode = $body['mode'];
            if (!in_array($mode, self::MODES, true)) {
                $fields['mode'] = self::MODE_BAD;
            } elseif ($mode !== (string) $group['mode']) {
                $changes['mode'] = $mode;
            }
        }
        if ($fields !== []) {
            throw new RestError('groddle_group_invalid', (string) reset($fields), 400, ['fields' => $fields]);
        }
        if (($changes['mode'] ?? '') === 'public' && !in_array($body['confirm'] ?? null, [true, 'yes'], true)) {
            throw new RestError('groddle_group_confirm', self::publicAsk($changes['name'] ?? (string) $group['name']), 409);
        }
        if ($changes === []) {
            throw new RestError('groddle_group_unchanged', 'Nothing to change.', 400);
        }
        $db = $this->minn->db;
        $groups = $db->table(self::TABLE);
        $gid = (int) $group['id'];
        if (isset($changes['name_key']) && $db->value("SELECT 1 FROM {$groups} WHERE name_key = ? AND id <> ?", [$changes['name_key'], $gid]) !== null) {
            throw self::taken();
        }
        $set = implode(', ', array_map(static fn (string $col): string => "{$col} = ?", array_keys($changes)));
        // IGNORE: another group taking the name a moment ago leaves this row as it was (checked next).
        $db->execute("UPDATE IGNORE {$groups} SET {$set} WHERE id = ?", [...array_values($changes), $gid]);
        if (isset($changes['name_key']) && $db->value("SELECT name_key FROM {$groups} WHERE id = ?", [$gid]) !== $changes['name_key']) {
            throw self::taken();
        }
        if (isset($changes['name']) || isset($changes['mode'])) {
            $by = (new Characters($db))->namesOf([$me])[$me] ?? self::UNNAMED_PLAYER;
            $heard = true;
            // Privacy first: a name changed with it never reaches a player it is hidden from.
            if (isset($changes['mode'])) {
                $heard = $this->tellGroup($gid, $by);
            }
            if (isset($changes['name'])) {
                $answer = (new RealtimeCall($this->minn))->post('group_rename', ['group' => $gid, 'name' => $changes['name'], 'by' => $by]);
                $heard = $heard && $answer !== null && ($answer['http'] ?? 0) === 200;
            }
            if (!$heard) {
                $this->keepUnsent([$gid], true);
            }
        }
        return Response::json($this->shown($this->group($gid)));
    }

    /**
     * Tells the realtime server a group's name and privacy as stored now (group_mode.go): its hall's sign
     * and open house for everyone, the members' lists, and one line in the chat, or none when $by is ''
     * (told again). True when the server took it, or when the group is gone.
     */
    private function tellGroup(int $gid, string $by): bool
    {
        $row = $this->minn->db->row('SELECT name, mode FROM ' . $this->minn->db->table(self::TABLE) . ' WHERE id = ?', [$gid]);
        if ($row === null) {
            return true;
        }
        $answer = (new RealtimeCall($this->minn))->post('group_mode', ['group' => $gid, 'name' => (string) $row['name'], 'private' => $row['mode'] === 'private'] + ($row['mode'] === 'request' ? ['request' => true] : []) + ($by !== '' ? ['by' => $by] : ['quiet' => true]));
        return $answer !== null && ($answer['http'] ?? 0) === 200;
    }

    /** @return array{at: int, ids: list<int>} */
    private function unsent(): array
    {
        $kept = json_decode((string) ($this->minn->site->option(self::UNSENT_OPTION) ?? ''), true);
        $ids = is_array($kept['ids'] ?? null) ? array_values(array_filter($kept['ids'], 'is_int')) : [];
        return ['at' => is_int($kept['at'] ?? null) ? $kept['at'] : 0, 'ids' => $ids];
    }

    /** Adds groups to those the realtime server has yet to hear about ($still), or takes them out. @param list<int> $ids */
    private function keepUnsent(array $ids, bool $still): void
    {
        $now = $this->unsent()['ids'];
        $now = $still ? array_values(array_unique([...$now, ...$ids])) : array_values(array_diff($now, $ids));
        $this->minn->site->setOption(self::UNSENT_OPTION, $now === [] ? '' : (string) json_encode(['at' => time(), 'ids' => $now]));
    }

    /**
     * Tells the realtime server again about a group it did not hear about (it was starting, or an older one),
     * so a hall never keeps showing the name of a group that went private. Runs as any player's groups list
     * loads, at most once in UNSENT_EVERY seconds, and stops at the first call that gets no answer.
     */
    private function tellUnsent(): void
    {
        $kept = $this->unsent();
        if ($kept['ids'] === [] || $kept['at'] > time() - self::UNSENT_EVERY) {
            return;
        }
        $this->keepUnsent([], true); // the time of this try, before it: one player's request makes it
        foreach ($kept['ids'] as $gid) {
            if (!$this->tellGroup($gid, '')) {
                return;
            }
            $this->keepUnsent([$gid], false);
        }
    }

    /** Makes a group with the caller as its administrator (inc_groups.js:38-73 groups_create, group.js:24-88 doCreate). */
    #[Route(Method::Post, '/groddle/v1/groups', policy: new Policy(Access::SignedIn))]
    public function create(Request $request): Response
    {
        $body = $request->json();
        $name = self::name($body['name'] ?? '');
        $description = self::description($body['description'] ?? '');
        $mode = is_string($body['mode'] ?? 'public') ? ($body['mode'] ?? 'public') : '';
        $fields = [];
        $problem = self::nameProblem($name);
        if ($problem !== null) {
            $fields['name'] = $problem;
        }
        if (!in_array($mode, self::MODES, true)) {
            $fields['mode'] = self::MODE_BAD;
        }
        if ($description === null) {
            $fields['description'] = 'Descriptions are up to ' . self::DESCRIPTION_MAX . ' characters.';
        }
        if ($fields !== []) {
            throw new RestError('groddle_group_invalid', (string) reset($fields), 400, ['fields' => $fields]);
        }
        $me = $this->me();
        $this->underLimit($me);
        $db = $this->minn->db;
        $groups = $db->table(self::TABLE);
        $key = strtolower($name);
        if ($db->value("SELECT 1 FROM {$groups} WHERE name_key = ?", [$key]) !== null) {
            throw self::taken();
        }
        $now = gmdate('Y-m-d H:i:s');
        $db->execute("INSERT IGNORE INTO {$groups} (name, name_key, description, mode, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)", [$name, $key, $description, $mode, $me, $now]);
        $id = $db->insertId();
        if ($id <= 0 || (int) $db->value("SELECT id FROM {$groups} WHERE name_key = ?", [$key]) !== $id) {
            // Two players racing for one name: the first keeps it.
            throw self::taken();
        }
        $db->execute('INSERT IGNORE INTO ' . $db->table(self::MEMBERS) . ' (group_id, user_id, role, joined_at) VALUES (?, ?, ?, ?)', [$id, $me, 'admin', $now]);
        return Response::json($this->answer() + ['created' => $id], 201);
    }

    /** Joins a group: a public one, or a private one the caller is invited to (group.js:150-202 join, 1237-1260). */
    #[Route(Method::Post, '/groddle/v1/groups/{id:\d+}/members', policy: new Policy(Access::SignedIn))]
    public function join(Request $request, string $id): Response
    {
        $me = $this->me();
        $group = $this->group((int) $id);
        $gid = (int) $group['id'];
        if ($this->memberRole($group, $me) !== null) {
            // group.js:154 already in: ok.
            return Response::json($this->answer() + ['joined' => $gid]);
        }
        $invite = $this->invite($gid, $me);
        if ($group['mode'] === 'request' && $invite === null) {
            throw new RestError('groddle_group_by_request', 'That group is by request. Ask to join it.', 403);
        }
        if ($group['mode'] !== 'public' && $invite === null) {
            // Their invitation went a moment ago.
            throw self::missing();
        }
        GroupRemovals::refuse($this->minn->db, $gid, $me);
        $this->underLimit($me);
        $db = $this->minn->db;
        // groupjoin (Austin 2026-12-12): who sent the invitation is kept on the membership (invited_by, 0 for a
        // public group joined without one), read before the invitation row goes; never shown to players, for traces.
        $new = $db->execute('INSERT IGNORE INTO ' . $db->table(self::MEMBERS) . ' (group_id, user_id, role, joined_at, invited_by) VALUES (?, ?, ?, ?, ?)', [$gid, $me, 'member', gmdate('Y-m-d H:i:s'), (int) ($invite['invited_by'] ?? 0)]);
        // group.js:189-193: joining takes up the invitation.
        $db->execute('DELETE FROM ' . $db->table(self::INVITES) . ' WHERE group_id = ? AND user_id = ?', [$gid, $me]);
        // group.js:195-202: and their request.
        $db->execute('DELETE FROM ' . $db->table(self::REQUESTS) . ' WHERE group_id = ? AND user_id = ?', [$gid, $me]);
        if ($new > 0) {
            self::tellMember($this->minn, $gid, $me, 'joined');
        }
        return Response::json($this->answer() + ['joined' => $gid]);
    }

    /**
     * Asks to join a group by request (I804; group.js:1473-1520 apply). Invited already, or the group is public by
     * now: they join. Its administrator and officers hear it at once (group_request.go) and find it in their groups.
     */
    #[Route(Method::Post, '/groddle/v1/groups/{id:\d+}/requests', policy: new Policy(Access::SignedIn))]
    public function askToJoin(Request $request, string $id): Response
    {
        $me = $this->me();
        $group = $this->group((int) $id);
        $gid = (int) $group['id'];
        if ($group['mode'] === 'public' || $this->memberRole($group, $me) !== null || $this->invite($gid, $me) !== null) {
            return $this->join($request, $id);
        }
        GroupRemovals::refuse($this->minn->db, $gid, $me);
        $this->underLimit($me);
        $db = $this->minn->db;
        $t = $db->table(self::REQUESTS);
        $since = self::requestsSince();
        $old = $db->row("SELECT asked_at, declined_at FROM {$t} WHERE group_id = ? AND user_id = ? AND COALESCE(declined_at, asked_at) > ?", [$gid, $me, $since]);
        if ($old !== null && $old['declined_at'] !== null) {
            $again = gmdate('F j', (int) strtotime($old['declined_at'] . ' UTC') + self::REQUEST_DAYS * 86400);
            throw new RestError('groddle_group_declined', "That group said no for now. You can ask again after {$again}.", 409);
        }
        if ($old === null) {
            if ((int) $db->value("SELECT COUNT(*) FROM {$t} WHERE user_id = ? AND declined_at IS NULL AND asked_at > ?", [$me, $since]) >= self::REQUESTS_MAX) {
                throw new RestError('groddle_group_asking', 'You are asking to join ' . self::REQUESTS_MAX . ' groups already. Wait for an answer, or take one back.', 400);
            }
            $deciders = $this->deciders($gid);
            $ignores = $db->table(Buddies::IGNORES);
            foreach ($deciders as $m) {
                if ($m['role'] === 'admin' && $db->value("SELECT 1 FROM {$ignores} WHERE (user_id = ? AND ignored_id = ?) OR (user_id = ? AND ignored_id = ?)", [$m['id'], $me, $me, $m['id']]) !== null) {
                    throw new RestError('groddle_group_blocked', 'You are blocking or blocked by that group\'s administrator.', 403);
                }
            }
            $db->execute("REPLACE INTO {$t} (group_id, user_id, asked_at, declined_at) VALUES (?, ?, ?, NULL)", [$gid, $me, gmdate('Y-m-d H:i:s')]);
            $this->tellRequest('asked', array_map(static fn (array $m): int => $m['id'], $deciders), $group);
        }
        return Response::json($this->answer() + ['asked' => $gid], 201);
    }

    /** Takes the caller's own request back; one already declined stays, so it cannot be asked again at once. */
    #[Route(Method::Delete, '/groddle/v1/groups/{id:\d+}/requests', policy: new Policy(Access::SignedIn))]
    public function takeBack(Request $request, string $id): Response
    {
        $db = $this->minn->db;
        $db->execute('DELETE FROM ' . $db->table(self::REQUESTS) . ' WHERE group_id = ? AND user_id = ? AND declined_at IS NULL', [(int) $id, $this->me()]);
        return Response::json($this->answer() + ['takenBack' => (int) $id]);
    }

    /** Lets somebody who asked in (group.js:1535 admin_accept_application): a member from now on. */
    #[Route(Method::Post, '/groddle/v1/groups/{id:\d+}/requests/{uid:\d+}', policy: new Policy(Access::SignedIn))]
    public function accept(Request $request, string $id, string $uid): Response
    {
        [$group, $who, $name] = $this->requestOf((int) $id, (int) $uid);
        $gid = (int) $group['id'];
        $db = $this->minn->db;
        if ((int) $db->value('SELECT COUNT(*) FROM ' . $db->table(self::MEMBERS) . ' WHERE user_id = ?', [$who]) >= self::maxGroups($db, $who)) {
            throw new RestError('groddle_group_limit', "{$name} is in as many groups as a player can be.", 400);
        }
        $new = $db->execute('INSERT IGNORE INTO ' . $db->table(self::MEMBERS) . ' (group_id, user_id, role, joined_at, invited_by) VALUES (?, ?, ?, ?, ?)', [$gid, $who, 'member', gmdate('Y-m-d H:i:s'), $this->me()]);
        foreach ([self::REQUESTS, self::INVITES] as $table) {
            $db->execute('DELETE FROM ' . $db->table($table) . ' WHERE group_id = ? AND user_id = ?', [$gid, $who]);
        }
        $this->tellRequest('accepted', [$who], $group);
        if ($new > 0) {
            self::tellMember($this->minn, $gid, $who, 'joined');
        }
        return Response::json($this->answer() + ['group' => $gid, 'accepted' => ['id' => $who, 'name' => $name]]);
    }

    /** Says no (group.js:1560 admin_decline_application). They are not told; asking again waits REQUEST_DAYS. */
    #[Route(Method::Delete, '/groddle/v1/groups/{id:\d+}/requests/{uid:\d+}', policy: new Policy(Access::SignedIn))]
    public function turnDown(Request $request, string $id, string $uid): Response
    {
        [$group, $who, $name] = $this->requestOf((int) $id, (int) $uid);
        $db = $this->minn->db;
        $db->execute('UPDATE ' . $db->table(self::REQUESTS) . ' SET declined_at = ? WHERE group_id = ? AND user_id = ?', [gmdate('Y-m-d H:i:s'), (int) $group['id'], $who]);
        return Response::json($this->answer() + ['group' => (int) $group['id'], 'turnedDown' => ['id' => $who, 'name' => $name]]);
    }

    /** The oldest asked_at (or declined_at) that still counts. */
    private static function requestsSince(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::REQUEST_DAYS * 86400);
    }

    /** Who may answer a group's requests: its administrator and officers. @return list<array{id: int, role: string}> */
    private function deciders(int $gid): array
    {
        return array_values(array_filter($this->members($gid), static fn (array $m): bool => $m['role'] !== 'member'));
    }

    /**
     * A waiting request the caller may answer: [the group, who asked, their name].
     *
     * @return array{0: array<string, mixed>, 1: int, 2: string}
     */
    private function requestOf(int $id, int $who): array
    {
        $group = $this->group($id);
        $gid = (int) $group['id'];
        if (!in_array($this->memberRole($group, $this->me()), ['admin', 'officer'], true)) {
            throw new RestError('groddle_group_not_officer', "Only the group's administrator and officers can answer requests.", 403);
        }
        $db = $this->minn->db;
        if ($group['mode'] !== 'request' || $db->value('SELECT 1 FROM ' . $db->table(self::REQUESTS) . ' WHERE group_id = ? AND user_id = ? AND declined_at IS NULL AND asked_at > ?', [$gid, $who, self::requestsSince()]) === null) {
            throw new RestError('groddle_group_no_request', 'They are not asking to join any more.', 404);
        }
        return [$group, $who, (new Characters($db))->namesOf([$who])[$who] ?? self::UNNAMED_PLAYER];
    }

    /** The line in the group's chat that somebody joined or left the group itself (group_member.go); lost when the server does not answer. */
    public static function tellMember(Seams $minn, int $gid, int $who, string $what): void
    {
        try {
            $name = (new Characters($minn->db))->namesOf([$who])[$who] ?? self::UNNAMED_PLAYER;
            (new RealtimeCall($minn))->post('group_member', ['group' => $gid, 'player' => $who, 'name' => $name, 'what' => $what]);
        } catch (\Throwable) {
            // The members list has it either way.
        }
    }

    /** Tells these players' games about a request now (group_request.go); it is kept whether or not the server answers. @param list<int> $players */
    private function tellRequest(string $what, array $players, array $group): void
    {
        $by = (new Characters($this->minn->db))->namesOf([$this->me()])[$this->me()] ?? self::UNNAMED_PLAYER;
        (new RealtimeCall($this->minn))->post('group_request', ['what' => $what, 'players' => $players, 'group' => (int) $group['id'], 'name' => (string) $group['name'], 'by' => $by]);
    }

    /**
     * The requests waiting in the groups of $gids that are by request, oldest first, by group id.
     *
     * @param list<int> $gids
     * @return array<int, list<array{id: int, name: string, askedAt: mixed}>>
     */
    public static function requestsIn(Db $db, array $gids): array
    {
        if ($gids === []) {
            return [];
        }
        $rows = $db->rows('SELECT r.group_id, r.user_id, r.asked_at FROM ' . $db->table(self::REQUESTS) . ' r JOIN ' . $db->table(self::TABLE) . " g ON g.id = r.group_id AND g.mode = 'request'
            WHERE r.group_id IN (" . implode(', ', array_fill(0, count($gids), '?')) . ') AND r.declined_at IS NULL AND r.asked_at > ? ORDER BY r.asked_at ASC, r.user_id ASC', [...$gids, self::requestsSince()]);
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['user_id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $who = (int) $r['user_id'];
            // A character gone since asks no more.
            if (isset($names[$who])) {
                $out[(int) $r['group_id']][] = ['id' => $who, 'name' => $names[$who], 'askedAt' => SaveShape::time((string) $r['asked_at'])];
            }
        }
        return $out;
    }

    /** Leaves a group (inc_groups.js:163-197 groups_leave, group.js:886-939). */
    #[Route(Method::Delete, '/groddle/v1/groups/{id:\d+}/members', policy: new Policy(Access::SignedIn))]
    public function leave(Request $request, string $id): Response
    {
        $gid = (int) $id;
        $db = $this->minn->db;
        $members = $db->table(self::MEMBERS);
        $me = $this->me();
        $heir = self::heirOf($db, $gid, $me);
        if ($db->execute("DELETE FROM {$members} WHERE group_id = ? AND user_id = ?", [$gid, $me]) === 0) {
            throw new RestError('groddle_group_not_member', 'You are not in that group.', 404);
        }
        // group.js leave: the administrator going promotes the longest-standing officer, else member.
        $promoted = null;
        if ($heir !== null && $db->execute("UPDATE {$members} SET role = 'admin' WHERE group_id = ? AND user_id = ?", [$gid, $heir]) > 0) {
            $promoted = ['id' => $heir, 'name' => (new Characters($db))->namesOf([$heir])[$heir] ?? self::UNNAMED_PLAYER];
        }
        GroupBoards::left($db, $gid, $me);
        $back = $this->boxesBack($gid, $me);
        // group.js:931-936: the last member leaving ends the group.
        if ((int) $db->value("SELECT COUNT(*) FROM {$members} WHERE group_id = ?", [$gid]) === 0) {
            $groupName = (string) ($db->value('SELECT name FROM ' . $db->table(self::TABLE) . ' WHERE id = ?', [$gid]) ?? '');
            $db->execute('DELETE FROM ' . $db->table(self::INVITES) . ' WHERE group_id = ?', [$gid]);
            $db->execute('DELETE FROM ' . $db->table(self::REQUESTS) . ' WHERE group_id = ?', [$gid]);
            GroupBoards::ended($db, $gid);
            GroupAbout::forget($db, $gid);
            $db->execute('DELETE FROM ' . $db->table(self::TABLE) . ' WHERE id = ?', [$gid]);
            $now = time();
            foreach (Ledger::atomically($db, fn () => self::hallAfterGroupEnds($db, $gid, $me, $now, $groupName)) as $hall) {
                try {
                    (new RealtimeCall($this->minn))->post('hall_orphan', ['job' => $hall['job'], 'claim' => $hall['claim'], 'at' => $now]);
                } catch (\Throwable) {
                    // A starting realtime server asks (LedgerHall check), so a lost call is caught then.
                }
            }
        } else {
            self::tellMember($this->minn, $gid, $me, 'left');
        }
        return Response::json($this->answer() + ['left' => $gid] + ($promoted !== null ? ['promoted' => $promoted] : []) + ($back !== null ? ['shop' => ['items' => $back['items'], 'currants' => $back['currants']]] : []));
    }

    /**
     * The boxes in the hall's shop of somebody who is out of the group are not left locked to them: what is
     * unsold and their takings come back to them by mail, the boxes free (HallSocial::memberLeft).
     */
    public function boxesBack(int $gid, int $who): ?array
    {
        $db = $this->minn->db;
        $back = Ledger::atomically($db, fn () => HallSocial::memberLeft($db, $gid, $who, time()));
        if ($back !== null) {
            $name = (new Characters($db))->namesOf([$who])[$who] ?? self::UNNAMED_PLAYER;
            try {
                (new RealtimeCall($this->minn))->post('hall_note', ['group' => $gid, 'job' => $back['job'], 'kind' => 'shop', 'uid' => $back['boxes'][0], 'text' => HallSocial::leftText($name)]);
            } catch (\Throwable) {
            }
        }
        return $back;
    }

    /**
     * What becomes of a group's hall when its last member leaves (hallux #2; Austin 2026-12-08, lane
     * hallrules): the hall row (built, or claimed and still being built) is marked with no members
     * (orphan_at) and who was last ($last). The grace is the row's, not the group's: the group is gone, and
     * a group made later never takes the hall back (every "the group's hall" read skips orphan_at). The
     * realtime server keeps the 7 days' clock (group_hall_rules.go): its lot says "This hall has no
     * members", then it asks LedgerHall release, which mails what is in the hall to $last and frees the
     * lot. Returns [{job, claim}] for the caller to tell the realtime server.
     *
     * @return list<array{job: string, claim: string}>
     */
    public static function hallAfterGroupEnds(Db $db, int $gid, int $last, int $now, string $groupName = ''): array
    {
        $t = $db->table(LedgerHall::TABLE);
        $rows = $db->rows("SELECT claim_id, job_id FROM {$t} WHERE group_id = ? AND status IN ('claimed', 'built') AND orphan_at IS NULL FOR UPDATE", [$gid]);
        if ($rows === []) {
            return [];
        }
        if ($groupName === '') {
            $groupName = (string) ($db->value('SELECT name FROM ' . $db->table(self::TABLE) . ' WHERE id = ?', [$gid]) ?? '');
        }
        $db->execute("UPDATE {$t} SET orphan_at = ?, last_member = ?, group_name = CASE WHEN ? <> '' THEN ? ELSE group_name END WHERE group_id = ? AND status IN ('claimed', 'built') AND orphan_at IS NULL", [gmdate('Y-m-d H:i:s', $now), $last, $groupName, $groupName, $gid]);
        // Its open house ends with the group (the realtime server closes its own on hall_orphan).
        $db->execute('UPDATE ' . $db->table(HallSocial::TABLE) . ' SET open_until = NULL, updated_at = ? WHERE group_id = ?', [gmdate('Y-m-d H:i:s', $now), $gid]);
        return array_map(static fn (array $r): array => ['job' => (string) $r['job_id'], 'claim' => (string) $r['claim_id']], $rows);
    }

    /**
     * GET groddle/v1/groups/{id}/skills (hallux, the hall claim window): which of the group's members
     * are playing now (the realtime server's online list, as BuddiesOnline asks it, and the caller), and
     * which skills at least one of them knows (their multiplayer saves, Profiles::fromSave). The game
     * marks the hall's tool work no online member can do. Members only. {"live": bool, "online": n,
     * "skills": [ids]}; live false when the realtime server did not answer (then only the caller counts).
     */
    #[Route(Method::Get, '/groddle/v1/groups/{id:\d+}/skills', policy: new Policy(Access::SignedIn))]
    public function skills(Request $request, string $id): Response
    {
        $gid = (int) $id;
        $db = $this->minn->db;
        $me = $this->me();
        if (self::memberOf($db, $gid, $me) === null) {
            throw new RestError('groddle_group_not_member', 'You are not in that group.', 404);
        }
        $members = array_map(static fn (array $m): int => $m['id'], self::membersOf($db, $gid));
        $answer = (new RealtimeCall($this->minn))->post('online', []);
        $live = is_array($answer['players'] ?? null);
        $on = [$me => true];
        foreach ($live ? $answer['players'] : [] as $p) {
            $pid = is_array($p) && is_int($p['id'] ?? null) ? $p['id'] : 0;
            if ($pid > 0 && ($pid === $me || empty($p['off'])) && in_array($pid, $members, true)) {
                $on[$pid] = true;
            }
        }
        $known = [];
        foreach (array_keys($on) as $pid) {
            foreach (Profiles::fromSave($db, $pid)['skills'] as $skill) {
                $known[$skill] = true;
            }
        }
        $skills = array_keys($known);
        sort($skills);
        return Response::json(['live' => $live, 'online' => count($on), 'skills' => $skills])->withHeader('Cache-Control', 'no-store');
    }

    /** A member invites another player (group.js:1180-1235 admin_invite, invite). */
    #[Route(Method::Post, '/groddle/v1/groups/{id:\d+}/invites', policy: new Policy(Access::SignedIn))]
    public function inviteSomeone(Request $request, string $id): Response
    {
        $me = $this->me();
        $group = $this->group((int) $id);
        $gid = (int) $group['id'];
        if ($this->memberRole($group, $me) === null) {
            throw new RestError('groddle_group_not_member', 'You are not in that group.', 403); // invite(): not_in_group
        }
        $who = $request->json()['id'] ?? null;
        if (!is_int($who) && !(is_string($who) && preg_match('/^[1-9]\d{0,18}$/', $who) === 1)) {
            throw new RestError('groddle_group_invitee', 'Name a player by their id.', 400);
        }
        $who = (int) $who;
        if ($who <= 0 || (new Users($this->minn->db))->find($who) === null) {
            throw new RestError('groddle_group_invitee', 'There is no player with that id.', 404); // bad_invitee
        }
        if ($who === $me || $this->memberRole($group, $who) !== null) {
            throw new RestError('groddle_group_member', 'They are already in the group.', 409); // already_member
        }
        if (GroupRemovals::has($this->minn->db, $gid, $who)) {
            throw new RestError('groddle_group_kept_out', 'They were removed from this group and are kept out. Its administrator can let them back.', 403);
        }
        if ($this->invite($gid, $who) !== null) {
            throw new RestError('groddle_group_invited', 'They are invited already.', 409); // already_invited
        }
        $ignores = $this->minn->db->table(Buddies::IGNORES);
        if ($this->minn->db->value("SELECT 1 FROM {$ignores} WHERE (user_id = ? AND ignored_id = ?) OR (user_id = ? AND ignored_id = ?)", [$who, $me, $me, $who]) !== null) {
            // inc_trading.js:125-130's words for a block either way.
            throw new RestError('groddle_group_blocked', 'You are blocking or blocked by that player.', 403);
        }
        $db = $this->minn->db;
        $db->execute('INSERT IGNORE INTO ' . $db->table(self::INVITES) . ' (group_id, user_id, invited_by, invited_at) VALUES (?, ?, ?, ?)', [$gid, $who, $me, gmdate('Y-m-d H:i:s')]);
        // The invitee's game hears it now (group_invite.go); the invitation is kept whether or not the server answers.
        $by = (new Characters($db))->namesOf([$me])[$me] ?? self::UNNAMED_PLAYER;
        (new RealtimeCall($this->minn))->post('group_invite', ['player' => $who, 'group' => $gid, 'name' => (string) $group['name'], 'by' => $by]);
        return Response::json($this->answer() + ['invited' => $who, 'group' => $gid], 201);
    }

    /** Declines the caller's own invitation (group.js:1262-1292 admin_decline_invite). */
    #[Route(Method::Delete, '/groddle/v1/groups/{id:\d+}/invites', policy: new Policy(Access::SignedIn))]
    public function decline(Request $request, string $id): Response
    {
        $db = $this->minn->db;
        if ($db->execute('DELETE FROM ' . $db->table(self::INVITES) . ' WHERE group_id = ? AND user_id = ?', [(int) $id, $this->me()]) === 0) {
            throw new RestError('groddle_group_not_invited', 'You have no invitation to that group.', 404); // not_invited
        }
        return Response::json($this->answer() + ['declined' => (int) $id]);
    }

    /**
     * A member's role and whether they may decorate the hall (hallsocial1203): the administrator
     * names officers (or makes one a member again), as group.js admin_set_member_role let level 1
     * move a member between roles; the administrator and officers choose which members decorate.
     * An administrator stays one (the source moved the role when they left, group.js:886-939).
     *
     * Hand over (groupadmin, Austin 2026-12-10: "make it easier for folks to do that themselves"):
     * {role: "admin"} from the administrator makes that member the group's administrator and steps the
     * caller down to officer (a member while the hall work is switched off, which has no officers), in one
     * transaction, so a group always has one administrator, as the remake keeps it. Glitch let level 1 set
     * another member to level 1 and kept several (group.js:796-840 admin_set_member_role); one is ours.
     * The game and the website ask first, naming the person. Answers as show() does, with
     * `handedOver: {id, name}`.
     *
     * Body {role?: "admin"|"officer"|"member", decorate?: bool}; answers as show() does.
     */
    #[Route(Method::Put, '/groddle/v1/groups/{id:\d+}/members/{uid:\d+}', policy: new Policy(Access::SignedIn))]
    public function setMember(Request $request, string $id, string $uid): Response
    {
        $body = $request->json();
        $role = $body['role'] ?? null;
        $decorate = $body['decorate'] ?? null;
        // The officer role and choosing who decorates are the hall work's; handing over is the group's own.
        if ($role !== 'admin' || $decorate !== null) {
            HallFeatures::guard();
        }
        $me = $this->me();
        Logins::guard($request, $me);
        $group = $this->group((int) $id);
        $gid = (int) $group['id'];
        $db = $this->minn->db;
        $mine = self::memberOf($db, $gid, $me);
        if ($mine === null) {
            throw new RestError('groddle_group_not_member', 'You are not in that group.', 403);
        }
        $who = (int) $uid;
        $theirs = self::memberOf($db, $gid, $who);
        if ($theirs === null) {
            throw new RestError('groddle_group_not_member', 'They are not in the group.', 404);
        }
        if (($role !== null && !in_array($role, self::ROLES, true)) || ($decorate !== null && !is_bool($decorate)) || ($role === null && $decorate === null) || ($role === 'admin' && $decorate !== null)) {
            throw new RestError('groddle_group_invalid', 'Name a role (administrator, officer or member) or whether they decorate.', 400);
        }
        if ($role === 'admin') {
            $handed = $this->handOver($gid, $me, $who);
            return Response::json($this->shown($this->group($gid)) + ['handedOver' => $handed]);
        }
        $members = $db->table(self::MEMBERS);
        if ($role !== null) {
            if ($mine['role'] !== 'admin') {
                throw new RestError('groddle_group_not_admin', "Only the group's administrator can name officers.", 403);
            }
            if ($who === $me || $theirs['role'] === 'admin') {
                throw new RestError('groddle_group_role', 'An administrator stays an administrator.', 400);
            }
        }
        if ($decorate !== null && $mine['role'] === 'member') {
            throw new RestError('groddle_group_not_officer', "Only the group's administrator and officers can choose who decorates.", 403);
        }
        if ($role !== null) {
            $db->execute("UPDATE {$members} SET role = ? WHERE group_id = ? AND user_id = ?", [$role, $gid, $who]);
        }
        if ($decorate !== null) {
            $db->execute("UPDATE {$members} SET decorate = ? WHERE group_id = ? AND user_id = ?", [$decorate ? 1 : 0, $gid, $who]);
        }
        return Response::json($this->shown($this->group($gid)));
    }

    /**
     * setMember's hand-over: $to becomes the administrator and $from (the administrator) an officer, both
     * rows locked and checked again inside the transaction, so two hand-overs at once leave one
     * administrator. Answers {id, name} of the new administrator.
     *
     * @return array{id: int, name: string}
     */
    private function handOver(int $gid, int $from, int $to): array
    {
        if ($to === $from) {
            throw new RestError('groddle_group_role', 'You are the administrator already.', 400);
        }
        $db = $this->minn->db;
        $members = $db->table(self::MEMBERS);
        $stepDown = HallFeatures::on() ? 'officer' : 'member';
        Ledger::atomically($db, static function () use ($db, $members, $gid, $from, $to, $stepDown): void {
            $rows = $db->rows("SELECT user_id, role FROM {$members} WHERE group_id = ? AND user_id IN (?, ?) FOR UPDATE", [$gid, $from, $to]);
            $roles = array_column($rows, 'role', 'user_id');
            if (($roles[$from] ?? null) !== 'admin') {
                throw new RestError('groddle_group_not_admin', "Only the group's administrator can hand the role over.", 403);
            }
            if (!isset($roles[$to])) {
                throw new RestError('groddle_group_not_member', 'They are not in the group.', 404);
            }
            $db->execute("UPDATE {$members} SET role = 'admin' WHERE group_id = ? AND user_id = ?", [$gid, $to]);
            $db->execute("UPDATE {$members} SET role = ? WHERE group_id = ? AND user_id = ?", [$stepDown, $gid, $from]);
        });
        return ['id' => $to, 'name' => (new Characters($db))->namesOf([$to])[$to] ?? self::UNNAMED_PLAYER];
    }

    private function me(): int
    {
        return $this->minn->reader->userId;
    }

    private static function missing(): RestError
    {
        // inc_groups.js:329 sendActivity("Group not found").
        return new RestError('groddle_group_missing', 'Group not found', 404);
    }

    /**
     * The group, for the caller. A private one is missing to anyone not in it or invited to it, by the one question a
     * group that does not exist is asked too, so neither the answer nor the time it takes says that there is one.
     *
     * @return array<string, mixed>
     */
    private function group(int $id): array
    {
        $db = $this->minn->db;
        $row = $id > 0 ? $db->row('SELECT g.id, g.name, g.description, g.mode, g.created_by, g.created_at FROM ' . $db->table(self::TABLE) . ' g WHERE g.id = ? AND ' . self::knownSql($db), [$id, $this->me(), $this->me()]) : null;
        if ($row === null) {
            throw self::missing();
        }
        return $row;
    }

    /** SQL for the groups (g) a player may know of: two parameters, both that player's id. */
    public static function knownSql(Db $db): string
    {
        return "(g.mode <> 'private' OR EXISTS (SELECT 1 FROM " . $db->table(self::MEMBERS) . ' k WHERE k.group_id = g.id AND k.user_id = ?)'
            . ' OR EXISTS (SELECT 1 FROM ' . $db->table(self::INVITES) . ' i WHERE i.group_id = g.id AND i.user_id = ?))';
    }

    /** A group as show() answers it, for a caller already let in (GroupRemovals). */
    public function whole(int $gid): array
    {
        return $this->shown($this->group($gid));
    }

    /** One group as show() answers it: the card, the caller's place in it, and its people. */
    private function shown(array $group): array
    {
        $gid = (int) $group['id'];
        $me = $this->me();
        $role = $this->memberRole($group, $me);
        $member = $role !== null;
        $invite = $this->invite($gid, $me);
        $people = $this->members($gid);
        $off = $member ? [] : self::leftOut($this->minn->db, $gid, $me, array_map(static fn (array $m): int => $m['id'], $people));
        $visible = $off === [] ? $people : array_values(array_filter($people, static fn (array $m): bool => !isset($off[$m['id']])));
        $names = (new Characters($this->minn->db))->namesOf(array_map(static fn (array $m): int => $m['id'], $visible));
        $list = [];
        foreach ($visible as $m) {
            if (isset($names[$m['id']])) {
                $list[] = ['id' => $m['id'], 'name' => $names[$m['id']], 'role' => $m['role'], 'decorate' => $m['decorate'], 'joinedAt' => SaveShape::time($m['joined_at'])];
            }
        }
        return self::card($group + ['members' => count($people)], $this->halls([$gid])) + ['member' => $member, 'invited' => $invite !== null, 'people' => $list]
            // I960: who is kept out is the administrator's to see.
            + ($role === 'admin' ? GroupRemovals::of($this->minn->db, $gid) : []);
    }

    /**
     * Members a non-member caller is not shown: a block either way, or the group hidden from their own page
     * (mirrors GroupVisit::leftOut).
     *
     * @param list<int> $ids
     * @return array<int, true>
     */
    private static function leftOut(Db $db, int $gid, int $reader, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($db->rows('SELECT user_id, ignored_id FROM ' . $db->table(Buddies::IGNORES) . ' WHERE user_id = ? OR ignored_id = ?', [$reader, $reader]) as $r) {
            $out[(int) $r['user_id'] === $reader ? (int) $r['ignored_id'] : (int) $r['user_id']] = true;
        }
        foreach ($db->rows('SELECT user_id, meta_value FROM ' . $db->table('usermeta') . ' WHERE meta_key = ? AND user_id IN (?)', [PlayerGroups::HIDDEN_META, $ids]) as $r) {
            $list = json_decode((string) $r['meta_value'], true);
            if (is_array($list) && in_array($gid, array_map(intval(...), $list), true)) {
                $out[(int) $r['user_id']] = true;
            }
        }
        return $out;
    }

    /** A name as typed, its runs of spaces one space. */
    private static function name(mixed $value): string
    {
        return trim(preg_replace('/\s+/', ' ', is_scalar($value) ? (string) $value : '') ?? '');
    }

    /** Why a group can't have this name (create and edit), or null. */
    private static function nameProblem(string $name): ?string
    {
        if (preg_match(self::NAME, $name) !== 1) {
            return 'Group names are 3 to 32 letters, numbers, spaces, - or _, starting and ending with a letter or number.';
        }
        // The remake's own word filter: a name is refused, like a character's.
        return WordFilter::has($name) ? WordFilter::NAME_REFUSED : null;
    }

    private static function taken(): RestError
    {
        return new RestError('groddle_group_taken', self::TAKEN, 409, ['fields' => ['name' => self::TAKEN]]);
    }

    /** A description: one paragraph of plain text with bad words a grawlix (WordFilter), or null when too long. */
    private static function description(mixed $value): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\p{Cc}\p{Cf}]/u', ' ', (string) (is_scalar($value) ? $value : '')) ?? '') ?? '');
        return mb_strlen($text) > self::DESCRIPTION_MAX ? null : WordFilter::text($text);
    }

    private function underLimit(int $me): void
    {
        $count = (int) $this->minn->db->value('SELECT COUNT(*) FROM ' . $this->minn->db->table(self::MEMBERS) . ' WHERE user_id = ?', [$me]);
        $max = self::maxGroups($this->minn->db, $me);
        if ($count >= $max) {
            throw new RestError('groddle_group_limit', 'You are in ' . $max . ' groups, the most you can be in. Leave one to join another.', 400, ['max' => $max]);
        }
    }

    /** MAX_GROUPS, one more for a greeter who is opted in (group.js 268: if (pc.isGreeter()) out.max_groups++). */
    public static function maxGroups(Db $db, int $me): int
    {
        return self::MAX_GROUPS + (Greeters::gr($db, $me) !== '' ? 1 : 0);
    }

    /** @return array<string, mixed>|null */
    private function invite(int $gid, int $userId): ?array
    {
        return $this->minn->db->row('SELECT invited_by, invited_at FROM ' . $this->minn->db->table(self::INVITES) . ' WHERE group_id = ? AND user_id = ?', [$gid, $userId]);
    }

    /**
     * A group's members, the administrators first then by joining; a group with
     * no administrator stored gets one written, as get_promote_candidate picks
     * (group.js:826-884; membersOf).
     *
     * @return list<array{id: int, role: string, joined_at: string}>
     */
    private function members(int $gid): array
    {
        return self::membersOf($this->minn->db, $gid);
    }

    /**
     * members() for any caller (HallSocial): each member's role (admin, officer or member) and
     * whether they may decorate the group's hall (an administrator or officer always may; a member
     * when the column says so).
     *
     * @return list<array{id: int, role: string, decorate: bool, joined_at: string}>
     */
    public static function membersOf(Db $db, int $gid): array
    {
        $rows = $db->rows('SELECT user_id, role, decorate, joined_at FROM ' . $db->table(self::MEMBERS) . ' WHERE group_id = ? ORDER BY joined_at ASC, user_id ASC', [$gid]);
        $out = array_map(static fn (array $r): array => ['id' => (int) $r['user_id'], 'role' => in_array($r['role'], self::ROLES, true) ? (string) $r['role'] : 'member', 'decorate' => (int) $r['decorate'] === 1, 'joined_at' => (string) $r['joined_at']], $rows);
        if ($out !== [] && !in_array('admin', array_column($out, 'role'), true)) {
            // groupadmin (2026-12-10): a group with no administrator stored (one left before leave() promoted
            // anyone) has its heir written as administrator here, once. Working it out on every read instead let
            // the role move: naming an officer made that officer the heir, so the administrator on the next read.
            // Written, the role stays where it is until a hand-over or a leave moves it. The heir is the same for
            // the same rows, so two first reads at once write the same player.
            $heir = self::heirIndex($out);
            $db->execute('UPDATE ' . $db->table(self::MEMBERS) . " SET role = 'admin' WHERE group_id = ? AND user_id = ?", [$gid, $out[$heir]['id']]);
            $out[$heir]['role'] = 'admin';
        }
        foreach ($out as &$m) {
            if ($m['role'] !== 'member') {
                $m['decorate'] = true;
            }
        }
        unset($m);
        $rank = static fn (string $role): int => (int) array_search($role, self::ROLES, true);
        usort($out, static fn (array $a, array $b): int => [$rank($a['role']), $a['joined_at'], $a['id']] <=> [$rank($b['role']), $b['joined_at'], $b['id']]);
        return $out;
    }

    /**
     * Who takes over when the administrator goes (group.js:826-884 get_promote_candidate): the
     * longest-standing member of the next role down, so an officer before a member, the earliest
     * joined first. $rows are membersOf's shape in joining order; answers an index into them.
     *
     * @param list<array{id: int, role: string, joined_at: string}> $rows
     */
    private static function heirIndex(array $rows): int
    {
        $best = 0;
        foreach ($rows as $i => $m) {
            $rank = static fn (array $r): array => [$r['role'] === 'officer' ? 0 : 1, $r['joined_at'], $r['id']];
            if ($rank($m) < $rank($rows[$best])) {
                $best = $i;
            }
        }
        return $best;
    }

    /**
     * The member who would become the group's administrator if $leaving left now (group.js leave:
     * only an administrator leaving promotes anyone, and only when no other administrator stays),
     * or null: nobody would be promoted.
     */
    public static function heirOf(Db $db, int $gid, int $leaving): ?int
    {
        // memberOf first: it stores an administrator for a group that has none, so the rows read next have one.
        $mine = self::memberOf($db, $gid, $leaving);
        if ($mine === null || $mine['role'] !== 'admin') {
            return null;
        }
        $rows = $db->rows('SELECT user_id, role, joined_at FROM ' . $db->table(self::MEMBERS) . ' WHERE group_id = ? ORDER BY joined_at ASC, user_id ASC', [$gid]);
        $rows = array_map(static fn (array $r): array => ['id' => (int) $r['user_id'], 'role' => in_array($r['role'], self::ROLES, true) ? (string) $r['role'] : 'member', 'joined_at' => (string) $r['joined_at']], $rows);
        $rest = array_values(array_filter($rows, static fn (array $r): bool => $r['id'] !== $leaving));
        if ($rest === [] || in_array('admin', array_column($rest, 'role'), true)) {
            return null;
        }
        return $rest[self::heirIndex($rest)]['id'];
    }

    /** One player's place in a group ({role, decorate}), or null when they are not in it. */
    public static function memberOf(Db $db, int $gid, int $userId): ?array
    {
        foreach (self::membersOf($db, $gid) as $m) {
            if ($m['id'] === $userId) {
                return ['role' => $m['role'], 'decorate' => $m['decorate']];
            }
        }
        return null;
    }

    private function memberRole(array $group, int $userId): ?string
    {
        foreach ($this->members((int) $group['id']) as $m) {
            if ($m['id'] === $userId) {
                return $m['role'];
            }
        }
        return null;
    }

    /**
     * What a list shows of a group (group.js:473-483 get_basic_info), and
     * the hall it owns from halls() (null for none).
     *
     * @param array<int, array{job: string}> $halls
     */
    private static function card(array $row, array $halls = []): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'description' => (string) $row['description'],
            'mode' => in_array($row['mode'], self::MODES, true) ? (string) $row['mode'] : 'public',
            'members' => (int) ($row['members'] ?? 0),
            'hall' => $halls[(int) $row['id']] ?? null,
        ];
    }

    /**
     * G1301 (#696): the group hall each of these groups owns, by group id:
     * a LedgerHall row whose project finished (status 'built'; a claim
     * still under way, one that ran out and one lost to a hall the group
     * already had are not a hall). One a group (group.hasPol, quest.js:1325).
     *
     * @param list<int> $ids
     * @return array<int, array{job: string}>
     */
    private function halls(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $db = $this->minn->db;
        $rows = $db->rows('SELECT group_id, job_id FROM ' . $db->table(LedgerHall::TABLE) . " WHERE status = 'built' AND orphan_at IS NULL AND group_id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY built_at ASC, claim_id ASC', $ids);
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['group_id']] ??= ['job' => (string) $r['job_id']];
        }
        return $out;
    }

    /** The caller's groups, invitations and channels, and the watch token over them. */
    public function answer(): array
    {
        $db = $this->minn->db;
        $me = $this->me();
        $groups = $db->table(self::TABLE);
        $members = $db->table(self::MEMBERS);
        $invites = $db->table(self::INVITES);
        $count = static fn (string $alias): string => "(SELECT COUNT(*) FROM {$members} c WHERE c.group_id = {$alias}.id)";
        $mine = $db->rows("SELECT g.id, g.name, g.description, g.mode, g.created_by, m.joined_at, {$count('g')} AS members FROM {$members} m JOIN {$groups} g ON g.id = m.group_id
            WHERE m.user_id = ? ORDER BY g.name_key ASC", [$me]);
        $asked = $db->rows("SELECT g.id, g.name, g.description, g.mode, i.invited_by, i.invited_at, {$count('g')} AS members FROM {$invites} i JOIN {$groups} g ON g.id = i.group_id
            WHERE i.user_id = ? AND NOT EXISTS (SELECT 1 FROM {$members} x WHERE x.group_id = i.group_id AND x.user_id = i.user_id) ORDER BY i.invited_at DESC", [$me]);
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['invited_by'], $asked));
        $out = ['max' => self::maxGroups($db, $me), 'groups' => [], 'invites' => []];
        $halls = $this->halls(array_map(static fn (array $r): int => (int) $r['id'], [...$mine, ...$asked]));
        foreach ($mine as $r) {
            $place = self::memberOf($db, (int) $r['id'], $me) ?? ['role' => 'member', 'decorate' => false];
            // founder: the player who made the group (doCreate's creator), whatever their role now.
            // heir: who becomes the administrator if the caller leaves (the leave confirm names them).
            $heir = $place['role'] === 'admin' ? self::heirOf($db, (int) $r['id'], $me) : null;
            $out['groups'][] = self::card($r, $halls) + ['role' => $place['role'], 'decorate' => $place['decorate'], 'founder' => (int) $r['created_by'] === $me, 'joinedAt' => SaveShape::time((string) $r['joined_at'])]
                + ($heir !== null ? ['heir' => ['id' => $heir, 'name' => (new Characters($db))->namesOf([$heir])[$heir] ?? self::UNNAMED_PLAYER]] : []);
        }
        foreach ($asked as $r) {
            $by = (int) $r['invited_by'];
            $out['invites'][] = self::card($r, $halls) + ['invitedBy' => ['id' => $by, 'name' => $names[$by] ?? self::UNNAMED_PLAYER], 'invitedAt' => SaveShape::time((string) $r['invited_at'])];
        }
        $waiting = self::requestsIn($db, array_values(array_map(static fn (array $g): int => $g['id'], array_filter($out['groups'], static fn (array $g): bool => $g['mode'] === 'request' && $g['role'] !== 'member'))));
        foreach ($out['groups'] as &$g) {
            if (isset($waiting[$g['id']])) {
                $g['requests'] = $waiting[$g['id']];
            }
        }
        unset($g);
        // The groups the caller is asking to join (I804).
        $out['asking'] = array_map(static fn (array $r): int => (int) $r['group_id'], $db->rows('SELECT r.group_id FROM ' . $db->table(self::REQUESTS) . " r JOIN {$groups} g ON g.id = r.group_id AND g.mode = 'request' WHERE r.user_id = ? AND r.declined_at IS NULL AND r.asked_at > ?", [$me, self::requestsSince()]));
        $out['count'] = count($out['groups']);
        // I960: each group has a board on the website (GroupBoards); a game asks before it offers the way there.
        $out['boards'] = true;
        $out['chats'] = $this->chats($me);
        $out['channels'] = $this->channels($me);
        $leads = array_values(array_filter($out['groups'], static fn (array $g): bool => $g['role'] !== 'member'));
        // I1344: the private chats of a few buddies, signed with the groups: a group's room each (BuddyChats).
        $out['buddyChats'] = BuddyChats::of($db, $me);
        // I922: an administrator or a chat helper may hide a line and slow a channel (ChatHelpers).
        $role = ChatHelpers::role($db, $me);
        if ($role !== '') {
            $out['chatHelp'] = ['role' => $role, 'slow' => (object) ChatHelpers::slow($this->minn->site)];
        }
        $out['watch'] = $this->watch([...array_map(static fn (array $g): int => $g['id'], $out['groups']), ...array_column($out['buddyChats'], 'id')], $out['channels'], array_map(static fn (array $g): int => $g['id'], $leads), $role !== '');
        return $out;
    }

    /**
     * The channels this player may use, from their multiplayer save: Live
     * Help is the newbie channel under level 11 (main.js:579-585), the Trade
     * Channel needs the upgrade (player.js:3404). The Greeters channel is an
     * opted-in greeter's (Greeters; config_prod.js greeter_group's chat, main.js 5794).
     *
     * Also the website's channels (ChatHistory): who may read and post where.
     *
     * @return array{global: bool, help: string, trade: bool, greeters: bool, silenced: list<string>}
     */
    public function channels(int $me): array
    {
        $level = Profiles::fromSave($this->minn->db, $me)['level'];
        $silence = $this->cones($me);
        return ['global' => true, 'help' => $level < self::NEWBIE_BELOW ? 'newbie' : 'help', 'trade' => $this->hasUpgrade($me, self::TRADE_UPGRADE), 'greeters' => Greeters::gr($this->minn->db, $me) !== '', 'silenced' => $silence];
    }

    private function hasUpgrade(int $me, string $upgrade): bool
    {
        $db = $this->minn->db;
        $stored = $db->value('SELECT data FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [$me]);
        if (!is_string($stored) || $stored === '') {
            return false;
        }
        $save = Json::decode($stored, or: null);
        $state = is_array($save) && is_string($save['entries']['playerState'] ?? null) ? Json::decode($save['entries']['playerState'], or: null) : null;
        $owned = is_array($state) ? ($state['player']['imaginationUpgrades'] ?? []) : [];
        return is_array($owned) && in_array($upgrade, $owned, true);
    }

    /**
     * The signed list the realtime server reads (channels.go): {k: "groups",
     * sub, g: the group ids (Buddies::ids), c: the channel rooms, s: the
     * cones, iat, exp, gr "f" or "t" for an opted-in greeter (Greeters), and o:
     * the groups of g they are the administrator or an officer of, none left out
     * (I948: who may lock the Hall Radio, groddle-afternoon-server hall_radio.go)}.
     *
     * @param list<int> $ids
     * @return array{token: string, expiresIn: int}|null null when the site has no realtime secret
     */
    /**
     * The cones of silence on a player, from the user meta.
     *
     * @return list<string>
     */
    public function cones(int $me): array
    {
        $meta = (string) ((new Users($this->minn->db))->meta($me, self::SILENCE_META) ?? '');
        $words = array_map('trim', explode(',', strtolower($meta)));
        return array_values(array_filter(['chat', 'help'], static fn (string $cone): bool => in_array($cone, $words, true)));
    }

    /**
     * The chats a character keeps open (keepChats), or null when the game has stored none yet (it then
     * sends the list this browser kept, once).
     *
     * @return array{channels: list<string>, muted: list<string>, closed: list<int>, quiet: list<int>}|null
     */
    public function chats(int $me): ?array
    {
        $raw = (new Users($this->minn->db))->meta($me, self::CHATS_META);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = Json::decode($raw, or: null);
        return is_array($data) ? self::chatsShape($data) : null;
    }

    /**
     * A chats list checked: channels from CHANNELS, muted chat names (a channel or group:<id>), closed group
     * ids, quiet group ids (calls1203: joined, shown once a line comes; none also closed); each once, at most
     * CHATS_MAX.
     *
     * @return array{channels: list<string>, muted: list<string>, closed: list<int>, quiet: list<int>}
     */
    public static function chatsShape(array $data): array
    {
        $list = static fn (string $k): array => is_array($data[$k] ?? null) ? array_values($data[$k]) : [];
        $channels = array_values(array_intersect(self::CHANNELS, array_filter($list('channels'), 'is_string')));
        $muted = [];
        foreach ($list('muted') as $ch) {
            if (is_string($ch) && (in_array($ch, self::CHANNELS, true) || preg_match('/^group:[1-9]\d{0,18}$/', $ch) === 1) && !in_array($ch, $muted, true)) {
                $muted[] = $ch;
            }
        }
        $ids = static function (array $raw, array $not = []): array {
            $out = [];
            foreach ($raw as $id) {
                if ((is_int($id) || (is_string($id) && preg_match('/^[1-9]\d{0,18}$/', $id) === 1)) && (int) $id > 0 && !in_array((int) $id, $out, true) && !in_array((int) $id, $not, true)) {
                    $out[] = (int) $id;
                }
            }
            return array_slice($out, 0, self::CHATS_MAX);
        };
        $closed = $ids($list('closed'));
        // calls1203: group chats kept joined but out of sight until a line comes (a first list's groups); never also closed.
        $quiet = $ids($list('quiet'), $closed);
        return ['channels' => $channels, 'muted' => array_slice($muted, 0, self::CHATS_MAX), 'closed' => $closed, 'quiet' => $quiet];
    }

    private function watch(array $ids, array $channels, array $leads = [], bool $free = false): ?array
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null) {
            return null;
        }
        $rooms = ['global', $channels['help']];
        if ($channels['trade']) {
            $rooms[] = 'trade';
        }
        // An opted-in greeter: the Greeters channel, and "gr" (f graduated, t a trainee) for the server's paging (greeters.go).
        $gr = Greeters::gr($this->minn->db, $this->me());
        if ($gr !== '') {
            $rooms[] = 'greeters';
        }
        $now = time();
        $payload = ['k' => 'groups', 'sub' => $this->me(), 'g' => Buddies::ids($ids), 'c' => implode(',', $rooms), 's' => implode(',', $channels['silenced']), 'iat' => $now, 'exp' => $now + self::WATCH_TTL];
        if ($gr !== '') {
            $payload['gr'] = $gr;
        }
        // chat_slow.go: what is slow now, and whether it holds this player.
        $slow = ChatHelpers::slowWords($this->minn->site);
        if ($slow !== '') {
            $payload['slow'] = $slow;
        }
        if ($free) {
            $payload['free'] = 1;
        }
        if ($leads !== []) {
            $payload['o'] = Buddies::ids($leads);
        }
        return ['token' => RealtimeTicket::sign($payload, $secret), 'expiresIn' => self::WATCH_TTL];
    }
}
