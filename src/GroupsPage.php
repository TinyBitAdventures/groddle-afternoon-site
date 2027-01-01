<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Html;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * The Groups page (I1406, Austin 2026-12-31), as Glitch's website had one: the invitations waiting for the reader and
 * their own groups, then a search, Popular groups (the biggest) and New groups. Signed-in players only, in the
 * Community app's frame; its way in is the first row of the rail's Groups (CommunityPages::groupsRail).
 *
 *   /chat/groups/          the page; ?q= the groups with those letters in their name
 *   /chat/groups/new/      starting a group (Groups::create: the game's own rules, limit and words)
 *
 * The lists and the search hold public groups and those by request alone (Groups::listed, which the game's Find Groups
 * asks too): a private group shows only to its members, under Your groups, and to somebody invited, under Your
 * invitations. Each row opens the group's page (GroupPages, GroupVisit); Accept and Decline are its own forms.
 */
final readonly class GroupsPage
{
    public const BASE = GroupPages::BASE;
    public const NEW = GroupPages::BASE . 'new/';
    /** The rail's mark (CommunityPages::groupsRail). */
    public const ACTIVE = 'groups';
    /** Groups in Popular and in New. */
    public const SHOWN = 8;
    /** Letters a search needs, and searches a player may make in a minute. */
    public const MIN = 2;
    public const SEARCHES = 30;

    public const COPY = [
        'title' => 'Groups',
        'note' => 'Clubs, routes and Group Halls',
        'lead' => 'The groups of Groddle Afternoon: yours, your invitations, and the ones you can join.',
        'rail' => 'All groups',
        'railLast' => 'Yours, new and popular',
        'start' => 'Start a group',
        'invites' => 'Your invitations',
        'yours' => 'Your groups',
        'none' => 'You are not in a group yet. Look through the ones below, or start one.',
        'search' => 'Search groups by name',
        'found' => 'Groups found',
        'nothing' => 'No group you can join has that in its name.',
        'slow' => 'That is a lot of searches at once. Wait a minute, then try again.',
        'popular' => 'Popular groups',
        'new' => 'New groups',
        'empty' => 'No groups yet. Start the first one.',
        'name' => 'Name',
        'nameHint' => '3 to 32 letters, numbers, spaces, - or _.',
        'description' => 'Description',
        'who' => 'Who can join',
        'make' => 'Start the group',
    ];

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/chat/groups', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        return Response::redirect(self::BASE . ($request->query === [] ? '' : '?' . http_build_query($request->query)), 301);
    }

    #[Route(Method::Get, '/chat/groups/', policy: new Policy(Access::Public))]
    public function index(Request $request): Response
    {
        $community = new Community($this->minn);
        $viewer = $community->viewer();
        if ($viewer['id'] <= 0) {
            return $this->signedOut($community, $viewer);
        }
        $db = $this->minn->db;
        $me = (int) $viewer['id'];
        $q = Groups::query($request->query('q'));
        $log = $request->query('said') === 'declined' ? '<p class="csupport-said cgroup-said" role="status">' . Html::esc(GroupVisit::COPY['declined']) . '</p>' : '';
        if (mb_strlen($q) >= self::MIN) {
            $slow = new Throttle($db, 'groddle-afternoon.group-search', self::SEARCHES, 60);
            $over = $slow->hit((string) $me) > self::SEARCHES;
            $found = $over ? [] : Groups::listed($db, $q);
            $log .= self::box($q) . self::section('found', count($found), $found === []
                ? '<p class="cempty cx-empty" role="status">' . Html::esc(self::COPY[$over ? 'slow' : 'nothing']) . '</p>'
                : self::rows($found, $this->crests($found), false));
            return $this->page($community, $viewer, self::ACTIVE, $log, 200);
        }
        $invites = $this->invites($me);
        $mine = $this->mine($me);
        [$popular, $new] = [Groups::listed($db, '', self::SHOWN), Groups::listed($db, '', self::SHOWN, true)];
        $crests = $this->crests([...$invites, ...$mine, ...$popular, ...$new]);
        if ($invites !== []) {
            $log .= self::section('invites', count($invites), $this->inviteRows($invites, $crests, $viewer));
        }
        $log .= self::section('yours', count($mine), $mine === [] ? '<p class="cgroup-hint">' . Html::esc(self::COPY['none']) . '</p>' : self::rows($mine, $crests, false, 'cgroups-wide'))
            . self::box('');
        $log .= $popular === [] ? '<p class="cempty cx-empty">' . Html::esc(self::COPY['empty']) . '</p>'
            : '<div class="cgroups-two">' . self::section('popular', 0, self::rows($popular, $crests, false)) . self::section('new', 0, self::rows($new, $crests, true)) . '</div>';
        return $this->page($community, $viewer, self::ACTIVE, $log, 200);
    }

    #[Route(Method::Get, '/chat/groups/new', policy: new Policy(Access::Public))]
    public function bareStart(Request $request): Response
    {
        return Response::redirect(self::NEW, 301);
    }

    #[Route(Method::Get, '/chat/groups/new/', policy: new Policy(Access::Public))]
    public function start(Request $request): Response
    {
        return $this->form([], '', 200);
    }

    /** Starts the group by the game's own route (Groups::create), then opens it; a refusal draws the form again with what was typed. */
    #[Route(Method::Post, '/chat/groups/new/', policy: new Policy(Access::Public))]
    public function create(Request $request): Response
    {
        $form = array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $request->json());
        try {
            (new GroupPages($this->minn))->writer($request);
            if (!(new Community($this->minn))->viewer()['player']) {
                throw new RestError('groddle_community_not_player', GroupVisit::COPY['notPlayer'], 403);
            }
            $made = json_decode((new Groups($this->minn))->create($request)->body, true);
        } catch (RestError $e) {
            return $this->form($form, $e->getMessage(), $e->status);
        }
        return Response::redirect(self::BASE . (int) ($made['created'] ?? 0) . '/?said=made', 303);
    }

    /** @param array<string, string> $was */
    private function form(array $was, string $error, int $status): Response
    {
        $community = new Community($this->minn);
        $viewer = $community->viewer();
        if ($viewer['id'] <= 0) {
            return $this->signedOut($community, $viewer, $status);
        }
        $modes = '';
        $now = in_array($was['mode'] ?? '', Groups::MODES, true) ? $was['mode'] : 'public';
        foreach (Groups::MODES as $mode) {
            $modes .= '<label class="cgroup-keep"><input type="radio" name="mode" value="' . $mode . '"' . ($mode === $now ? ' checked' : '') . ' /> <span>' . Html::esc(GroupPages::COPY['is' . ucfirst($mode)]) . '</span></label>';
        }
        $main = '<section class="cx-conv cgroup" aria-labelledby="cx-conv-title">' . CommunityPages::head(self::COPY['start'], self::COPY['note'], 'cx-conv-title', '', true, '', self::BASE)
            . '<div class="cx-log cgroup-log">' . ($error === '' ? '' : '<p class="csaid cgroup-said" role="status" data-tone="bad">' . Html::esc($error) . '</p>')
            . '<form class="cform cgroup-edit" method="post" action="' . self::NEW . '"><input type="hidden" name="_wpnonce" value="' . Html::attr((string) $viewer['nonce']) . '" />'
            . '<label class="cgroup-label" for="cgroup-name">' . self::COPY['name'] . '</label>'
            . '<input class="cinput" id="cgroup-name" name="name" type="text" required minlength="3" maxlength="32" autocomplete="off" aria-describedby="cgroup-name-hint" value="' . Html::attr($was['name'] ?? '') . '" />'
            . '<p class="cgroup-hint" id="cgroup-name-hint">' . self::COPY['nameHint'] . '</p>'
            . '<label class="cgroup-label" for="cgroup-description">' . self::COPY['description'] . '</label>'
            . '<textarea class="ctext cinput" id="cgroup-description" name="description" rows="3" maxlength="' . Groups::DESCRIPTION_MAX . '">' . Html::esc($was['description'] ?? '') . '</textarea>'
            . '<fieldset class="cgroups-modes"><legend class="cgroup-label">' . self::COPY['who'] . '</legend>' . $modes . '</fieldset>'
            . '<p class="cgroup-row"><button class="cbutton cgroup-yes" type="submit">' . self::COPY['make'] . '</button></p></form></div></section>';
        return (new CommunityPages($this->minn))->appPage($community, $viewer, self::ACTIVE, $main, self::COPY['start'], self::COPY['lead'], $status);
    }

    // —— What the lists hold ——

    /** The reader's own groups, by name. @return list<array<string, mixed>> */
    private function mine(int $me): array
    {
        $db = $this->minn->db;
        return Groups::rowsOf($db, 'JOIN ' . $db->table(Groups::MEMBERS) . ' mine ON mine.group_id = g.id AND mine.user_id = ?', [$me], 'g.name_key ASC');
    }

    /** The invitations waiting for the reader, the last first; `by`: who asked them, '' when either blocks the other. @return list<array<string, mixed>> */
    private function invites(int $me): array
    {
        $db = $this->minn->db;
        $rows = Groups::rowsOf($db, 'JOIN ' . $db->table(Groups::INVITES) . ' inv ON inv.group_id = g.id AND inv.user_id = ? LEFT JOIN ' . $db->table(Groups::MEMBERS) . ' mine ON mine.group_id = g.id AND mine.user_id = inv.user_id WHERE mine.user_id IS NULL', [$me], 'inv.invited_at DESC, g.id DESC', 'inv.invited_by');
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['invited_by'], $rows));
        return array_map(static fn (array $r): array => $r + ['by' => Snaps::blocked($db, $me, (int) $r['invited_by']) ? '' : (string) ($names[(int) $r['invited_by']] ?? '')], $rows);
    }

    /** How many invitations wait, for the rail. */
    public static function waiting(\Minn\Db $db, int $me): int
    {
        return (int) $db->value('SELECT COUNT(*) FROM ' . $db->table(Groups::INVITES) . ' i JOIN ' . $db->table(Groups::TABLE) . ' g ON g.id = i.group_id LEFT JOIN ' . $db->table(Groups::MEMBERS) . ' m ON m.group_id = i.group_id AND m.user_id = i.user_id WHERE i.user_id = ? AND m.user_id IS NULL', [$me]);
    }

    /** @param list<array<string, mixed>> $rows @return array<int, array<string, mixed>> */
    private function crests(array $rows): array
    {
        return HallExtras::crestsOf($this->minn->db, array_values(array_unique(array_map(static fn (array $r): int => (int) $r['id'], $rows))));
    }

    // —— Drawing ——

    private static function section(string $key, int $count, string $inner): string
    {
        return '<section class="cgroup-sec" aria-labelledby="cgroups-' . $key . '"><h3 class="cgroup-title" id="cgroups-' . $key . '">' . Html::esc(self::COPY[$key]) . ($count > 0 ? ' <span class="cx-note">' . $count . '</span>' : '') . '</h3>' . $inner . '</section>';
    }

    /** @param list<array<string, mixed>> $groups @param array<int, array<string, mixed>> $crests */
    private static function rows(array $groups, array $crests, bool $made, string $class = ''): string
    {
        $out = '';
        foreach ($groups as $g) {
            $out .= '<li><a class="cx-row" href="' . self::BASE . (int) $g['id'] . '/">' . self::face($g, $crests) . self::words($g, self::line($g, $made)) . '</a></li>';
        }
        return '<ul class="cx-list cgroups-list' . ($class === '' ? '' : ' ' . $class) . '">' . $out . '</ul>';
    }

    /** @param array<string, mixed> $viewer */
    private function inviteRows(array $invites, array $crests, array $viewer): string
    {
        $out = '';
        foreach ($invites as $g) {
            $base = self::BASE . (int) $g['id'] . '/';
            $button = static fn (string $do, string $class): string => '<form class="cgroup-act" method="post" action="' . $base . 'join/"><input type="hidden" name="_wpnonce" value="' . Html::attr((string) $viewer['nonce']) . '" />'
                . '<input type="hidden" name="do" value="' . $do . '" /><button class="cbutton' . $class . '" type="submit" aria-label="' . Html::attr(GroupVisit::COPY[$do] . ': ' . $g['name']) . '">' . GroupVisit::COPY[$do] . '</button></form>';
            $line = ($g['by'] === '' ? 'You are invited' : $g['by'] . ' invited you') . ' · ' . CommunityText::count((int) $g['members'], 'member', 'members');
            $out .= '<li class="cpanel cgroup-door cgroups-invite"><a class="cgroups-open" href="' . $base . '">' . self::face($g, $crests) . self::words($g, $line) . '</a><div class="cgroup-row">' . $button('accept', ' cgroup-yes') . $button('decline', '') . '</div></li>';
        }
        return '<ul class="cx-list cgroups-invites">' . $out . '</ul>';
    }

    private static function face(array $g, array $crests): string
    {
        $crest = $crests[(int) $g['id']] ?? null;
        // A group in two lists is drawn twice: each drawing's filters need a name of their own.
        static $n = 0;
        return $crest === null ? CommunityPages::avatar((string) $g['name'], 'cx-av-lg') : '<span class="cgroup-crest">' . PlayerGroups::crest($crest, (string) $g['name'], ++$n) . '</span>';
    }

    private static function words(array $g, string $line): string
    {
        return '<span class="cx-txt"><span class="cx-name"><span class="cx-label">' . Html::esc((string) $g['name']) . '</span></span><span class="cx-last">' . Html::esc($line) . '</span></span>';
    }

    /** "64 members · Group Hall · By request · Made yesterday" */
    private static function line(array $g, bool $made): string
    {
        $at = Community::unix((string) $g['created_at']);
        return implode(' · ', array_filter([
            CommunityText::count((int) $g['members'], 'member', 'members'),
            $g['hall'] !== null ? 'Group Hall' : '',
            ['request' => GroupPages::COPY['request'], 'private' => GroupPages::COPY['private']][$g['mode']] ?? '',
            !$made ? '' : 'Made ' . (time() - $at < 86400 ? 'today' : CommunityText::ago($at, time())),
        ]));
    }

    private static function box(string $q): string
    {
        $label = Html::attr(self::COPY['search']);
        return '<form class="csearch cgroups-search" method="get" action="' . self::BASE . '" role="search" data-community-search><button class="csearch-go" type="submit" aria-label="Search" title="Search">' . CommunitySearch::ICON . '</button>'
            . '<input type="search" name="q" value="' . Html::attr($q) . '" maxlength="32" minlength="' . self::MIN . '" required autocomplete="off" enterkeyhint="search" aria-label="' . $label . '" placeholder="' . $label . '" />'
            . ($q === '' ? '' : '<a class="csearch-clear" href="' . self::BASE . '" aria-label="Clear the search">Clear</a>') . '</form>';
    }

    /** @param array<string, mixed> $viewer */
    private function page(Community $community, array $viewer, string $active, string $log, int $status): Response
    {
        $start = $viewer['player'] ? '<a class="cx-chip" href="' . self::NEW . '">' . self::COPY['start'] . '</a>' : '';
        $main = '<section class="cx-conv cgroup cgroups" aria-labelledby="cx-conv-title">' . CommunityPages::head(self::COPY['title'], self::COPY['note'], 'cx-conv-title', $start, true)
            . '<div class="cx-log cgroup-log">' . $log . '</div></section>';
        return (new CommunityPages($this->minn))->appPage($community, $viewer, $active, $main, self::COPY['title'], self::COPY['lead'], $status);
    }

    /** @param array<string, mixed> $viewer */
    private function signedOut(Community $community, array $viewer, int $status = 200): Response
    {
        return $this->page($community, $viewer, self::ACTIVE, '<div class="cpanel"><p>' . Html::esc(GroupPages::COPY['signedOut']) . '</p>' . CommunityPages::signInLinks() . '</div>', $status);
    }
}
