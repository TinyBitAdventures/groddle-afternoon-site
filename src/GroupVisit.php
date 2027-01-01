<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Html;

/**
 * A group's page for a signed-in player who is not in it (I1424, Austin 2026-12-31; GroupPages draws and answers
 * /chat/groups/<id>/): its name, its description, how many are in it and who, with the one thing they may do:
 * Join a public group, Ask to join one by request, or Accept or Decline an invitation. Its board and chat stay its
 * members' alone. Glitch's group pages were open the same way, with Accept and Decline for somebody invited.
 *
 * A private group is only there for somebody invited: to anyone else it is the site's 404, the same answer, found by
 * the same one question (see), as a group that does not exist. What a press does is the game's own (Groups::join,
 * askToJoin, decline), with its rules and its words.
 *
 * The list of members leaves out anybody the reader and they block, and anybody who left the group off their own page
 * (PlayerGroups): they are in the "and 4 more" under it, which says nothing of why.
 */
final class GroupVisit
{
    /** Members named; the rest are counted. */
    public const PEOPLE = 30;

    /** What the page's forms post (do). */
    public const ACTIONS = ['join', 'ask', 'accept', 'decline'];

    public const COPY = [
        'join' => 'Join',
        'ask' => 'Ask to join',
        'accept' => 'Accept',
        'decline' => 'Decline',
        'public' => 'Anyone can join. The group\'s chat and board open to you then.',
        'request' => 'People ask to join, and its administrator or an officer answers.',
        'asked' => 'You asked to join. Its administrator or an officer will answer.',
        'notPlayer' => 'Only players can join. Make a character in the game first.',
        'invited' => 'You are invited to join this group.',
        'invitedBy' => '%s invited you to join this group.',
        'notInvited' => 'That invitation is not there any more.',
        'about' => 'About the group',
        'noAbout' => 'No description yet.',
        'joined' => 'You are in the group now. Its chat is here and in your Chats in the game.',
        'made' => 'Your group is made. Its chat is here and in your Chats in the game.',
        'declined' => 'You declined the invitation.',
    ];

    /**
     * The group as $reader may know it, or null: one that is not there and a private one they are not in or invited
     * to are the same null, from the same query.
     *
     * @return array{id: int, name: string, description: string, mode: string, members: int, role: ?string, invitedBy: ?int, place: string}|null
     */
    public static function see(Db $db, int $gid, int $reader): ?array
    {
        if ($gid <= 0 || $reader <= 0) {
            return null;
        }
        $of = static fn (string $table, string $what): string => "(SELECT {$what} FROM " . $db->table($table) . ' x WHERE x.group_id = g.id AND x.user_id = ?';
        $r = $db->row('SELECT g.id, g.name, g.description, g.mode, (SELECT COUNT(*) FROM ' . $db->table(Groups::MEMBERS) . ' c WHERE c.group_id = g.id) AS members, '
            . $of(Groups::MEMBERS, 'x.role') . ') AS role, ' . $of(Groups::INVITES, 'x.invited_by') . ') AS invited_by, '
            . $of(Groups::REQUESTS, '1') . ' AND x.declined_at IS NULL AND x.asked_at > ?) AS asked'
            . ' FROM ' . $db->table(Groups::TABLE) . ' g WHERE g.id = ? AND ' . Groups::knownSql($db),
            [$reader, $reader, $reader, gmdate('Y-m-d H:i:s', time() - Groups::REQUEST_DAYS * 86400), $gid, $reader, $reader]);
        if ($r === null) {
            return null;
        }
        $mode = in_array($r['mode'], Groups::MODES, true) ? (string) $r['mode'] : 'public';
        return [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'description' => (string) $r['description'],
            'mode' => $mode,
            'members' => (int) $r['members'],
            'role' => is_string($r['role']) ? $r['role'] : null,
            'invitedBy' => $r['invited_by'] === null ? null : (int) $r['invited_by'],
            'place' => match (true) {
                $r['role'] !== null => 'member',
                $r['invited_by'] !== null => 'invited',
                $mode === 'request' => $r['asked'] !== null ? 'asked' : 'ask',
                default => 'join',
            },
        ];
    }

    /**
     * The page's conversation pane. $form(do, label, primary) draws one button as a form of its own; '' for a reader
     * who can't press it.
     *
     * @param array<string, mixed> $group see()
     * @param array<string, mixed> $viewer
     */
    public static function html(Db $db, Community $community, array $group, array $viewer, \Closure $form, string $said): string
    {
        $gid = (int) $group['id'];
        $note = 'Group · ' . GroupPages::COPY[$group['mode']] . ' · ' . CommunityText::count($group['members'], 'member', 'members');
        $words = $group['description'] === '' ? '<p class="cgroup-hint">' . self::COPY['noAbout'] . '</p>' : '<p class="cgroup-words">' . Html::esc($group['description']) . '</p>';
        return '<section class="cx-conv cgroup cgroup-visit" aria-labelledby="cx-conv-title" data-group-visit="' . $gid . '">'
            . CommunityPages::head($group['name'], $note, 'cx-conv-title', '', true, '', GroupsPage::BASE, '', self::face($db, $gid, $group['name']))
            . '<div class="cx-log cgroup-log">' . $said . self::door($db, $group, $viewer, $form)
            . '<section class="cgroup-sec" aria-labelledby="cgroup-about"><h3 class="cgroup-title" id="cgroup-about">' . self::COPY['about'] . '</h3>' . $words . '</section>'
            . self::people($db, $community, $gid, (int) $viewer['id'], $group['members'])
            . '</div></section>';
    }

    /** The group's crest for the bar over its page, or '' (the bar draws its first letter). */
    public static function face(Db $db, int $gid, string $name): string
    {
        $crest = HallExtras::crestsOf($db, [$gid])[$gid] ?? null;
        return $crest === null ? '' : '<span class="cgroup-crest">' . PlayerGroups::crest($crest, $name, $gid) . '</span>';
    }

    /** What the reader may do: the one line and its buttons. */
    private static function door(Db $db, array $group, array $viewer, \Closure $form): string
    {
        $player = (bool) ($viewer['player'] ?? false);
        if ($group['place'] === 'invited') {
            $text = self::invitedLine($db, (int) $group['invitedBy'], (int) $viewer['id']);
            $buttons = $form('accept', self::COPY['accept'], true) . $form('decline', self::COPY['decline'], false);
        } elseif (!$player) {
            [$text, $buttons] = [Html::esc(self::COPY['notPlayer']), ''];
        } else {
            $text = Html::esc(self::COPY[['join' => 'public', 'ask' => 'request', 'asked' => 'asked'][$group['place']]]);
            $buttons = $group['place'] === 'asked' ? '' : $form($group['place'], self::COPY[$group['place']], true);
        }
        return '<div class="cpanel cgroup-door" data-place="' . $group['place'] . '"><p>' . $text . '</p>' . ($buttons === '' ? '' : '<div class="cgroup-row">' . $buttons . '</div>') . '</div>';
    }

    /** "Mossy Quill invited you to join this group.", without the name when either blocks the other or they have none. */
    private static function invitedLine(Db $db, int $by, int $reader): string
    {
        $name = $by > 0 && !Snaps::blocked($db, $reader, $by) ? (new Characters($db))->namesOf([$by])[$by] ?? null : null;
        return $name === null ? Html::esc(self::COPY['invited']) : str_replace('%s', '<strong>' . Html::esc($name) . '</strong>', Html::esc(self::COPY['invitedBy']));
    }

    /** Who is in it, its administrator and officers first. */
    private static function people(Db $db, Community $community, int $gid, int $reader, int $total): string
    {
        $out = [];
        $people = Groups::membersOf($db, $gid);
        $off = self::leftOut($db, $gid, $reader, array_column($people, 'id'));
        $people = array_slice(array_values(array_filter($people, static fn (array $m): bool => !isset($off[$m['id']]))), 0, self::PEOPLE);
        $ids = array_column($people, 'id');
        $names = (new Characters($db))->namesOf($ids);
        $authors = $community->authors($ids);
        foreach ($people as $m) {
            $name = $names[$m['id']] ?? null;
            if ($name === null) {
                continue;
            }
            $page = $authors[$m['id']]['profile'] ?? null;
            $out[] = '<li class="cgroup-person">' . CommunityPages::avatar($name, 'cx-av-lg', $authors[$m['id']]['tile'] ?? null)
                . '<span class="cx-txt"><span class="cx-name">' . ($page === null ? '<span class="cx-label">' . Html::esc($name) . '</span>' : '<a class="cx-label" href="' . Html::attr($page) . '">' . Html::esc($name) . '</a>')
                . '<span class="ctag cgroup-role" data-role="' . $m['role'] . '">' . Groups::ROLE_TEXT[$m['role']] . '</span></span></span></li>';
        }
        $more = $total - count($out);
        return '<section class="cgroup-sec" aria-labelledby="cgroup-members"><h3 class="cgroup-title" id="cgroup-members">' . Html::esc(GroupPages::COPY['members']) . ' <span class="cx-note">' . number_format($total) . '</span></h3>'
            . ($out === [] ? '' : '<ul class="cx-list cgroup-people">' . implode('', $out) . '</ul>')
            . ($more > 0 ? '<p class="cgroup-hint">' . ($out === [] ? CommunityText::count($more, 'member', 'members') : 'and ' . number_format($more) . ' more') . '.</p>' : '') . '</section>';
    }

    /**
     * The members a reader is not shown: a block either way, or the group left off their own page.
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
}
