<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
use Minn\Auth\Nonce;
use Minn\Extension\Seams;
use Minn\Html;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Http\RouteMiss;
use Minn\Json;
use Minn\RestError;

/**
 * The Players pages (register G338): /players/, a grid of every multiplayer
 * character in their own look, and /players/<name>/, one character's
 * profile: the avatar large, the name and level, the description they
 * wrote, a picture of their home street, their newest badges and skills and
 * some buddies, with a page each for all of them: /players/<name>/skills/,
 * /achievements/ and /buddies/. Glitch's website had the same (a profile
 * per player at /profiles/<tsid>/: the avatar's _172 still, level, latest
 * badge and count, skills count, the profile-bio, "View <name>'s Home
 * Street", and buddy grids of _100 avatars; and /skills/, /achievements/ and
 * /friends/ under it; Wayback captures in research/wayback/raw/profiles/).
 * Snaps lived on the profile too (GlitchrSavedDialog.as 160-225 gave the
 * photo's page): here the Snaps a player made public (G1240, Snaps), newest
 * first, on the profile and at /players/<name>/snaps/, each with a page of
 * its own at /players/<name>/snaps/<id>/; their pictures come through
 * snapPicture, which asks Snaps::viewable.
 * The data is Profiles', the save's and Buddies'; the pictures are the ones
 * the game uploaded, served here.
 *
 * G1283: a public page for the Tower, as Glitch's site had (a Tower's
 * location page "<Tower name>, Owned by <name>" with its cutaway of every
 * floor and Zoom, raw/locations-np/): /players/<name>/tower/ (the cutaway,
 * Zoom), only when the picture is there, under the profile's own rule
 * (who()). House interiors are never shown: Glitch never did. Glitch's
 * profile also had "View <name>'s Home Street" (to /locations/<home
 * street>/, research/wayback/raw/profiles/); here the profile itself draws
 * the home street (the diorama), so a page of its static picture added
 * nothing (Austin 2026-11-25): /players/<name>/home-street/ answers 301 to
 * the profile, so links already shared still work.
 *
 * A signed-in player looking at someone else's page gets "Add to buddy list"
 * (or "Remove from buddy list"), as glitch.com's profiles had (the archived
 * profile in research/wayback/raw/profiles/, friendAdd and friendRemove): a
 * one-way add, as in the game (Buddies), which works whether or not they are
 * online; the game tells them at their next sign-in. Nothing is offered when
 * either of them blocks the other. With JavaScript (players/buddy.js) the
 * button calls groddle/v1/buddies with the page's REST nonce; without, the
 * form posts here (buddy()) and comes back to the page.
 *
 * The owner, signed in as this very character, gets "Edit bio" under the description on their own
 * profile (#1975; bioControl(), players/bio.js): the game's Menu > Account editor, on the page. It is
 * drawn for them alone, as the buddy button is for its reader, and saves through groddle/v1/profile.
 *
 * The save keeps no times for skills or
 * badges, so "newest" is the order they came in, with no dates.
 * Beside it, "Send them an IM" opens the game on an IM to them
 * (/play/online/#im=<id>&name=<name>; the realtime server's im.go decides).
 *
 * G1298: the grid sorts by Newest, Level, Age, Recently played or Name,
 * filters (public Snaps, a Tower, a home street picture), shows as cards
 * or as one long neighbourhood of home street pictures, and offers "Visit a
 * neighbour" (PlayerList, index(), visit()).
 *
 * Drawn whole on the server in the site's look (the header menu, the
 * restoration report's tokens, light and dark) so they read without
 * JavaScript. Everything a player wrote is escaped. Only characters show:
 * accounts with a row in Characters' table, never an email or a username.
 */
final readonly class PlayerPages
{
    /** Ours: seconds a versioned picture is kept by browsers and the CDN (no longer immutable: a ban must reach it). */
    public const IMAGE_KEEP = 3600;

    /** Ours: seconds a suspended player's picture's 404 is kept. */
    public const MISS_KEEP = 60;

    /** Tiles on one page of the grid: whole rows at each number across style.css .players-grid has (8, 6, 4, 3, 2; I949), and under Kinsta's phpzone burst of 50. */
    public const PER_PAGE = 48;

    /** A picture's path word => [its column, the column it was saved at, the column naming its type (null: PNG)]. */
    private const KINDS = [
        'avatar' => ['avatar', 'avatar_at', null],
        'tile' => ['tile', 'avatar_at', null],
        'home' => ['home', 'home_at', 'home_type'],
        'home-small' => ['home_small', 'home_at', 'home_type'],
        // G1283: the Tower's cutaway (HomePicture 'tower').
        'tower-image' => ['tower', 'tower_at', 'tower_type'],
    ];

    /** G1283: the public page of a player's home, path under /players/<name>/ (Glitch had no page for a house's inside). */
    private const PLACES = ['tower'];

    /** G1283: the Tower picture's frame before Zoom (its top floors; two floors, 909 px, show whole), in CSS px; Glitch's strip was 120 px. */
    public const TOWER_FRAME_H = 960;

    /**
     * How wide the home street shows (srcset sizes): the page's column,
     * restoration.css .wrap (1160 less 32 px gutters, 16 px under 641 px).
     */
    private const HOME_SIZES = '(min-width: 1160px) 1096px, (min-width: 641px) calc(100vw - 64px), calc(100vw - 32px)';

    /** A profile's pages: path under /players/<name>/ => tab label (the path keeps the original site's word). */
    private const TABS = ['' => 'Profile', 'snaps' => 'Snaps', 'skills' => 'Skills', 'achievements' => 'Badges', 'buddies' => 'Buddies'];

    /** Public Snaps the profile shows before "See all" (G1240). */
    public const SNAPS_SHOWN = 6;

    /** How wide a Snap card shows (srcset sizes): a third of the page column, the whole column on a phone. */
    private const SNAP_SIZES = '(min-width: 1160px) 352px, (min-width: 641px) calc((100vw - 96px) / 3), calc(100vw - 32px)';

    /** Seconds a public Snap's picture may be kept before asking again (0: every view asks, so private is private at once). */
    public const SNAP_KEEP = 0;

    /** Badges and skills the profile shows before "See all". */
    public const LATEST = 8;

    /** Buddies the profile shows before "See all". */
    public const BUDDIES_SHOWN = 12;

    /** The buddy button's script (the theme folder is the site repo); the key is bumped when it changes. */
    public const BUDDY_JS = '/wp-content/themes/groddle/players/buddy.js';

    /** The home street's camera (players/home-pan.js, a module); the key is bumped when it changes. */
    public const HOME_PAN_JS = '/wp-content/themes/groddle/players/home-pan.js';

    public const HOME_PAN_JS_KEY = 'pan-2';

    public const BUDDY_JS_KEY = 'buddy-2';

    /** I964: the button that downloads all your snaps (allSnapsButton(); keyed by its content, AssetKeys). */
    public const SNAPS_ALL_JS = '/wp-content/themes/groddle/players/snaps-all.js';

    /** The owner's "Edit bio" on their own profile (bioControl(); keyed by its content, AssetKeys). */
    public const BIO_JS = '/wp-content/themes/groddle/players/bio.js';

    /** G1298: the Players page's script (swaps the list in place; keyed by its content, AssetKeys). */
    public const PLAYERS_JS = '/wp-content/themes/groddle/players/players.js';

    /** #1299 (I478): earned-badges search and category filter on /players/<name>/achievements/ (content-keyed by AssetKeys). */
    public const BADGES_JS = '/wp-content/themes/groddle/players/badges.js';

    /** The site's picture pop-up (a Snap's page, a profile's snaps grids and a Support report share it; keyed by its content, AssetKeys). */
    public const PICTURE_DIALOG_JS = '/wp-content/themes/groddle/community/picture-dialog.js';

    /** The snaps grids packed, a short picture's column filled up (runs as the page is read, before it is drawn; AssetKeys). */
    public const SNAPS_PACKED_JS = '/wp-content/themes/groddle/players/snaps-packed.js';

    /** Report on a Snap's page (SnapModeration; content-keyed by AssetKeys). */
    public const SNAP_REPORT_JS = '/wp-content/themes/groddle/players/snap-report.js';

    /** The buddy button's labels, glitch.com's (the archived profile's buddyadd and buddyremove). */
    public const BUDDY_LABELS = ['add' => 'Add to buddy list', 'remove' => 'Remove from buddy list'];

    /** The client's player info had "Send them an IM" (PlayerInfoDialog.as 172-175): it opens the game on that IM. */
    public const IM_LABEL = 'Send them an IM';

    /** The game opens the IM from the link's fragment (its js/player-im.js imLinkFrom); the fragment never reaches a server log. */
    public static function imLink(int $id, string $name): string
    {
        return '/play/online/#im=' . $id . '&name=' . rawurlencode($name);
    }

    /**
     * What the page says after the form posted without JavaScript (?buddy=),
     * in the game's words (js/buddies.js BUDDY_TEXT added, removed, limit, failed).
     */
    private const BUDDY_SAID = [
        'added' => '%s is on your buddy list now.',
        'removed' => '%s is off your buddy list.',
        'limit' => 'You currently have the maximum number of friends (' . Buddies::BUDDY_LIMIT . ' or more!)',
        'failed' => 'That didn\'t work. Try again in a moment.',
    ];

    public function __construct(private Seams $minn, private StaticRoot $root)
    {
    }

    #[Route(Method::Get, '/players', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        return Response::redirect('/players/' . self::query($request), 301);
    }

    /**
     * The grid, or the neighbourhood, sorted and filtered by its query (G1298, PlayerList):
     * ?sort=newest|level|age|played|name, ?snaps=1 ?tower=1 ?home=1 (?street=1 before), ?view=street,
     * ?page=n; ?visit=1 goes to a random listed player with a home street picture. All drawn here, so
     * the page works without JavaScript (players/players.js swaps the list in place).
     */
    #[Route(Method::Get, '/players/', policy: new Policy(Access::Public))]
    public function index(Request $request): Response
    {
        $db = $this->minn->db;
        $now = time();
        $reader = $this->minn->reader->userId;
        // Who is online and when they last played are for signed-in players only (Austin 2026-11-25).
        $player = $reader > 0 && $this->isPlayer($reader);
        $o = PlayerList::options($request->query, $player);
        $characters = $db->table(Characters::TABLE);
        $users = $db->table('users');
        $profiles = $db->table(Profiles::TABLE);
        $saves = $db->table(MultiplayerSave::TABLE);
        $meta = $db->table('usermeta');
        // Only characters at Profiles::LISTED_LEVEL or above are listed, by the level stored beside each save
        // (never parsed out of the save here: that cost seconds a view); saves from before the column get theirs first.
        MultiplayerSave::fillLevels($db);
        $listed = "JOIN {$saves} s ON s.user_id = c.user_id AND s.level >= " . Profiles::LISTED_LEVEL;
        // Retired characters (Logins) are hidden.
        $listed .= ' AND NOT EXISTS (SELECT 1 FROM ' . $db->table(Logins::TABLE) . ' rl WHERE rl.user_id = c.user_id AND rl.retired_at IS NOT NULL)';
        // So are suspended ones (a ban on any character of the login, AdminConsole::banned).
        $listed .= ' AND NOT ' . AdminConsole::bannedSql($db, 'c.user_id');
        $from = "FROM {$characters} c JOIN {$users} u ON u.ID = c.user_id {$listed} LEFT JOIN {$profiles} p ON p.user_id = c.user_id";
        if ($request->query('visit') !== null) {
            return $this->visit($from, $reader);
        }
        // The leaderboards (Leaderboards): ?board=xp|badges|streets|quests, over the same players.
        $board = Leaderboards::boardOf($request->query('board'));
        if ($board !== null) {
            return $this->board($board, $from, Leaderboards::pageOf($request->query('page')), $player, $now);
        }
        // "Appear offline" (PresenceSetting): never online here, and sorted as never seen; their last time is never read.
        $hidden = "EXISTS (SELECT 1 FROM {$meta} ho WHERE ho.user_id = c.user_id AND ho.meta_key = '" . PresenceSetting::META . "' AND ho.meta_value = '1')";
        $played = $player ? "CASE WHEN {$hidden} THEN NULL ELSE (SELECT MAX(CAST(pl.meta_value AS UNSIGNED)) FROM {$meta} pl WHERE pl.user_id = c.user_id AND pl.meta_key = '" . PlayTime::LAST . "') END" : 'NULL';
        // Public Snaps (G1240), none for a reader either of them blocks, as the profile (Snaps::publicOf).
        $snaps = '(SELECT COUNT(*) FROM ' . $db->table(Snaps::TABLE) . ' sn WHERE sn.user_id = c.user_id AND sn.public = 1 AND sn.hidden = 0)';
        if ($reader > 0) {
            $snaps = 'CASE WHEN EXISTS (SELECT 1 FROM ' . $db->table(Buddies::IGNORES) . " ig WHERE (ig.user_id = {$reader} AND ig.ignored_id = c.user_id) OR (ig.user_id = c.user_id AND ig.ignored_id = {$reader})) THEN 0 ELSE {$snaps} END";
        }
        $online = $player ? $this->onlineNow($now) : [];
        $where = [];
        if ($o['filters']['snaps']) {
            $where[] = "{$snaps} > 0";
        }
        if ($o['filters']['tower']) {
            $where[] = 'p.tower_at IS NOT NULL';
        }
        if ($o['filters']['home']) {
            $where[] = 'p.home_at IS NOT NULL';
        }
        // I806: by the name here, or the one they say they had in Glitch.
        $find = [];
        if ($o['q'] !== '') {
            $like = '%' . addcslashes(mb_strtolower($o['q']), '%_\\') . '%';
            $where[] = '(c.name_key LIKE ? OR LOWER(p.was_name) LIKE ?)';
            $find = [$like, $like];
        }
        $filtered = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        // Everyone listed, those the filters keep and those with a home street, in one pass.
        $match = $where === [] ? '1' : implode(' AND ', $where);
        $counts = $db->row("SELECT COUNT(*) AS everyone, SUM(CASE WHEN {$match} THEN 1 ELSE 0 END) AS matching, SUM(CASE WHEN p.home_at IS NOT NULL THEN 1 ELSE 0 END) AS streets {$from}", $find);
        $all = (int) ($counts['everyone'] ?? 0);
        $total = (int) ($counts['matching'] ?? 0);
        $streets = (int) ($counts['streets'] ?? 0);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $o['page'] = min($o['page'], $pages);
        $level = 's.level';
        $rows = $db->rows("SELECT c.user_id, c.name, c.created_at, p.avatar_at, p.home_at, p.home_w, p.home_h, p.home_small IS NOT NULL AS home_has_small, p.was_name, {$level} AS level, {$snaps} AS snaps, {$hidden} AS hidden, {$played} AS played {$from}{$filtered} ORDER BY " . PlayerList::orderSql($o['sort'], $level, $played) . ' LIMIT ? OFFSET ?', [...$find, self::PER_PAGE, ($o['page'] - 1) * self::PER_PAGE]);
        $slugs = Profiles::slugs($db);
        $isOnline = array_fill_keys($online, true);

        $items = '';
        foreach ($rows as $row) {
            $id = (int) $row['user_id'];
            if (!isset($slugs[$id])) {
                continue;
            }
            $text = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;
            $c = [
                'id' => $id,
                'name' => (string) $row['name'],
                'slug' => $slugs[$id],
                'avatar_at' => $text($row['avatar_at'] ?? null),
                'was' => $o['q'] === '' ? '' : (string) ($row['was_name'] ?? ''),
                'level' => (int) $row['level'],
                'joined' => strtotime(((string) $row['created_at']) . ' UTC'),
                'played' => $row['played'] === null ? null : (int) $row['played'],
                'snaps' => (int) $row['snaps'],
                'online' => isset($isOnline[$id]) && !(int) $row['hidden'],
                'home_at' => $text($row['home_at'] ?? null),
                'home_w' => (int) ($row['home_w'] ?? 0),
                'home_h' => (int) ($row['home_h'] ?? 0),
                'home_small' => (bool) ($row['home_has_small'] ?? false),
            ];
            $items .= $o['view'] === 'street' ? PlayerList::lot($c, '        ') : PlayerList::card($c, $o['sort'], $now, '      ');
        }

        $tabs = [];
        foreach (PlayerList::sorts($player) as $sort => $label) {
            $tabs[] = $sort === $o['sort'] ? '<span aria-current="true">' . $label . '</span>' : '<a href="' . Html::attr(PlayerList::href($o, ['sort' => $sort])) . '" data-players-nav="">' . $label . '</a>';
        }
        $views = [];
        foreach (PlayerList::VIEWS as $view => $label) {
            $views[] = $view === $o['view'] ? '<span aria-current="true">' . $label . '</span>' : '<a href="' . Html::attr(PlayerList::href($o, ['view' => $view, 'page' => $o['page']])) . '" data-players-nav="">' . $label . '</a>';
        }
        // The filters are a form (GET), so they work without JavaScript; the script sends it on each change.
        $form = '';
        foreach (['sort' => array_key_first(PlayerList::SORTS), 'view' => array_key_first(PlayerList::VIEWS)] as $key => $default) {
            $form .= $o[$key] === $default ? '' : '<input type="hidden" name="' . $key . '" value="' . Html::attr($o[$key]) . '" />';
        }
        // Find a player: a form of its own that keeps the rest of what is chosen.
        $kept = $form;
        foreach ($o['filters'] as $key => $on) {
            $kept .= $on ? '<input type="hidden" name="' . $key . '" value="1" />' : '';
        }
        $finder = '    <form class="players-find" method="get" action="/players/" role="search" data-players-filters="">' . $kept
            . '<input type="search" name="q" value="' . Html::attr($o['q']) . '" maxlength="' . Profiles::WAS_MAX . '" autocomplete="off" aria-label="A player\'s name, here or in Glitch" placeholder="A name, here or in Glitch" />'
            . "<button type=\"submit\">Find a player</button></form>\n";
        $form .= $o['q'] === '' ? '' : '<input type="hidden" name="q" value="' . Html::attr($o['q']) . '" />';
        foreach (PlayerList::FILTERS as $key => $label) {
            $form .= '<label class="players-filter"><input type="checkbox" name="' . $key . '" value="1"' . ($o['filters'][$key] ? ' checked' : '') . ' /> ' . $label . '</label>';
        }
        $count = static fn (int $n): string => $n === 1 ? '1 character' : number_format($n) . ' characters';
        $visit = $streets > 0 ? '<a class="players-visit" href="/players/?visit=1" rel="nofollow">Visit a neighbour</a>' : '';
        $body = '<header class="masthead note-head">' . "\n  <div class=\"wrap\">\n"
            . "    <p class=\"kicker\">Multiplayer</p>\n"
            . "    <h1>Players</h1>\n"
            . "    <p class=\"lead\">Every character in Groddle Afternoon's multiplayer from level " . Profiles::LISTED_LEVEL . " up, each in their own look. Pick one to see their home and badges.</p>\n"
            . "  </div>\n</header>\n"
            . "<main class=\"band players\">\n  <div class=\"wrap\" data-players-list=\"\">\n"
            . '    <div class="players-bar"><p class="players-count">' . ($filtered === '' ? $count($all) : number_format($total) . ' of ' . $count($all)) . "</p>{$visit}</div>\n"
            . $finder
            // I471: the Snaps page's way in (it takes a signed-in player).
            . ($player ? '    <p class="players-snaps-link"><a href="' . SnapsPage::PATH . "\">See everyone's snaps</a></p>\n" : '')
            . '    <nav class="players-sort" aria-label="Sort players">' . implode(' · ', $tabs) . "</nav>\n"
            . self::boardsNav(null)
            . '    <div class="players-tools"><form class="players-filters" method="get" action="/players/" data-players-filters="">' . $form . '<button type="submit" class="players-apply">Show</button></form>'
            . '<nav class="players-view" aria-label="View">' . implode(' / ', $views) . "</nav></div>\n";
        $pager = static fn (string $where): string => PageButtons::html($o['page'], $pages, static fn (int $n): string => PlayerList::href($o, ['page' => $n]), $where);
        if ($items === '') {
            $body .= $filtered === '' || $all === 0
                ? "    <p class=\"players-empty\">No characters here yet. A character appears once it reaches level " . Profiles::LISTED_LEVEL . ".</p>\n"
                : '    <p class="players-empty">No characters match. <a href="' . Html::attr(PlayerList::href($o, ['filters' => [], 'q' => ''])) . "\" data-players-nav=\"\">Show everyone</a></p>\n";
        } elseif ($o['view'] === 'street') {
            $body .= $pager('top') . "    <div class=\"hood\" role=\"region\" aria-label=\"Neighbourhood\" tabindex=\"0\">\n      <ol class=\"hood-street\">{$items}\n      </ol>\n    </div>\n"
                . "    <p class=\"hood-hint\">Scroll along the street and pick a house to visit it.</p>\n";
        } else {
            $body .= $pager('top') . "    <ul class=\"players-grid\">{$items}\n    </ul>\n";
        }
        $body .= $pager('bottom');
        $body .= "  </div>\n</main>";
        $script = '<script src="' . Html::attr(AssetKeys::url(self::PLAYERS_JS, dirname(__DIR__), 'players/players.js')) . "\" defer></script>\n";
        return $this->page('Players', 'Every character in Groddle Afternoon multiplayer.', $body, $script);
    }

    /**
     * G1298: "Visit a neighbour": a random listed player's profile (which draws their home
     * street), chosen here so it works without JavaScript; never the reader's own while there is
     * anyone else. Only players with a home street picture are picked.
     */
    private function visit(string $from, int $reader): Response
    {
        $db = $this->minn->db;
        $streets = "{$from} WHERE p.home_at IS NOT NULL";
        $others = $reader > 0 ? "{$streets} AND c.user_id <> {$reader}" : $streets;
        $n = (int) $db->value("SELECT COUNT(*) {$others}");
        if ($n === 0) {
            $others = $streets;
            $n = (int) $db->value("SELECT COUNT(*) {$others}");
        }
        $id = $n === 0 ? null : $db->value("SELECT c.user_id {$others} ORDER BY c.user_id LIMIT 1 OFFSET ?", [random_int(0, $n - 1)]);
        $slugs = Profiles::slugs($db);
        $to = $id !== null && isset($slugs[(int) $id]) ? '/players/' . $slugs[(int) $id] . '/' : '/players/';
        return Response::redirect($to, 302)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * The leaderboards' row of links (Leaderboards::BOARDS), the one being read marked; under the
     * sorts on the list and on each board, so every board is one click from anywhere on the page.
     */
    private static function boardsNav(?string $current): string
    {
        $links = [];
        foreach (Leaderboards::BOARDS as $board => [$label]) {
            $links[] = $board === $current ? '<span aria-current="true">' . $label . '</span>' : '<a href="' . Html::attr(Leaderboards::href($board)) . '" data-players-nav="">' . $label . '</a>';
        }
        return '    <nav class="players-boards" aria-label="Leaderboards"><span class="players-boards-label">Leaderboards:</span> ' . implode(' · ', $links) . "</nav>\n";
    }

    /**
     * One leaderboard (Leaderboards): the players the list shows (the same $from), less staff and
     * anyone with none of the count, highest first, PER_PAGE a page; ties share a rank. Reads the
     * kept numbers only, refreshing them first when they are older than Leaderboards::REFRESH.
     */
    private function board(string $board, string $from, int $page, bool $player, int $now): Response
    {
        $db = $this->minn->db;
        Leaderboards::refresh($db, $this->minn->site, $now);
        [$label, $column, $unit, $about] = Leaderboards::BOARDS[$board];
        $from .= ' JOIN ' . $db->table(Leaderboards::TABLE) . " lb ON lb.user_id = c.user_id AND lb.staff = 0 AND lb.{$column} > 0";
        $total = (int) $db->value("SELECT COUNT(*) {$from}");
        $pages = max(1, (int) ceil($total / Leaderboards::PER_PAGE));
        $page = min($page, $pages);
        $offset = ($page - 1) * Leaderboards::PER_PAGE;
        $rows = $db->rows("SELECT c.user_id, c.name, s.level, p.avatar_at, lb.{$column} AS n {$from} ORDER BY lb.{$column} DESC, c.name_key ASC, c.user_id ASC LIMIT ? OFFSET ?", [Leaderboards::PER_PAGE, $offset]);
        $counts = array_map(static fn (array $r): int => (int) $r['n'], $rows);
        $above = $counts === [] ? 0 : (int) $db->value("SELECT COUNT(*) {$from} WHERE lb.{$column} > ?", [$counts[0]]);
        $ranks = Leaderboards::ranks($counts, $above, $offset);
        $slugs = Profiles::slugs($db);
        $items = '';
        foreach ($rows as $i => $row) {
            $id = (int) $row['user_id'];
            if (!isset($slugs[$id])) {
                continue;
            }
            $at = $row['avatar_at'] ?? null;
            $items .= Leaderboards::row(['id' => $id, 'name' => (string) $row['name'], 'slug' => $slugs[$id], 'avatar_at' => is_string($at) && $at !== '' ? $at : null, 'level' => (int) $row['level'], 'count' => $counts[$i], 'rank' => $ranks[$i]], $unit, '      ');
        }
        $list = PlayerList::options([], $player);
        $tabs = [];
        foreach (PlayerList::sorts($player) as $sort => $sortLabel) {
            $tabs[] = '<a href="' . Html::attr(PlayerList::href($list, ['sort' => $sort])) . '" data-players-nav="">' . $sortLabel . '</a>';
        }
        $count = static fn (int $n): string => $n === 1 ? '1 character ranked' : number_format($n) . ' characters ranked';
        $body = '<header class="masthead note-head">' . "\n  <div class=\"wrap\">\n"
            . "    <p class=\"kicker\">Multiplayer</p>\n"
            . "    <h1>Players</h1>\n"
            . "    <p class=\"lead\">Every character in Groddle Afternoon's multiplayer from level " . Profiles::LISTED_LEVEL . " up, each in their own look. Pick one to see their home and badges.</p>\n"
            . "  </div>\n</header>\n"
            . "<main class=\"band players\">\n  <div class=\"wrap\" data-players-list=\"\">\n"
            . '    <div class="players-bar"><p class="players-count">' . $count($total) . "</p></div>\n"
            . '    <nav class="players-sort" aria-label="Sort players">' . implode(' · ', $tabs) . "</nav>\n"
            . self::boardsNav($board)
            . '    <section class="board" aria-labelledby="board-title">' . "\n"
            . '      <h2 id="board-title" class="board-title">' . Html::esc($label) . "</h2>\n"
            . '      <p class="board-about">' . Html::esc($about) . ' The numbers update every ' . intdiv(Leaderboards::REFRESH, 60) . " minutes.</p>\n";
        $pager = static fn (string $where): string => PageButtons::html($page, $pages, static fn (int $n): string => Leaderboards::href($board, $n), $where);
        $body .= $items === ''
            ? "      <p class=\"players-empty\">Nobody on this board yet.</p>\n"
            : $pager('top') . "      <ol class=\"board-list\" start=\"" . ($offset + 1) . "\">{$items}\n      </ol>\n";
        $body .= $pager('bottom') . "    </section>\n";
        $body .= "  </div>\n</main>";
        $script = '<script src="' . Html::attr(AssetKeys::url(self::PLAYERS_JS, dirname(__DIR__), 'players/players.js')) . "\" defer></script>\n";
        return $this->page($label . ' - Players', $label . ' among Groddle Afternoon\'s multiplayer characters.', $body, $script);
    }

    /**
     * G1298: the connected players' ids (PlayerList::onlineSnapshot: none who appear offline),
     * asked of the realtime server at most every ONLINE_REFRESH seconds by the page view that
     * finds the kept list stale (the site has no scheduled job), and none at all when the list
     * is older than ONLINE_KEEP.
     *
     * @return list<int>
     */
    private function onlineNow(int $now): array
    {
        $site = $this->minn->site;
        $snap = PlayerList::readOnline($site->option(PlayerList::ONLINE_OPTION));
        if (PlayerList::onlineDue($snap, (int) ($site->option(PlayerList::ONLINE_TRIED) ?? 0), $now)) {
            $site->setOption(PlayerList::ONLINE_TRIED, (string) $now, 'off');
            $fresh = PlayerList::onlineSnapshot((new RealtimeCall($this->minn))->post('online', [], PlayerList::ONLINE_TIMEOUT), $now);
            if ($fresh !== null) {
                $site->setOption(PlayerList::ONLINE_OPTION, (string) json_encode($fresh), 'off');
                $snap = $fresh;
            }
        }
        return PlayerList::onlineIds($snap, $now);
    }

    #[Route(Method::Get, '/snaps', policy: new Policy(Access::Public))]
    public function bareSnaps(Request $request): Response
    {
        return Response::redirect(SnapsPage::PATH . self::query($request), 301);
    }

    /**
     * I471: the Snaps page (SnapsPage): the snaps players put there, newest first, by day; ?show=buddies the
     * reader's buddies', ?before= older. Signed-in players only: anyone else reads how to sign in. It has no
     * place in a search engine, and no copy of it is kept between readers (page()).
     */
    #[Route(Method::Get, '/snaps/', policy: new Policy(Access::Public))]
    public function snapsPage(Request $request): Response
    {
        $reader = $this->minn->reader->userId;
        $player = $reader > 0 && $this->isPlayer($reader);
        $tab = SnapsPage::tabOf($request->query('show'));
        $before = SnapsPage::before($request->query('before'));
        $script = '';
        if (!$player) {
            $main = SnapsPage::signedOut();
        } else {
            $db = $this->minn->db;
            $page = SnapsPage::read($db, $reader, $tab, $before);
            $slugs = Profiles::slugs($db);
            $streets = $this->streetIndex();
            $who = static function (array $row) use ($slugs, $streets): array {
                $id = (int) $row['user_id'];
                return ['id' => $id, 'name' => (string) $row['name'], 'base' => '/players/' . ($slugs[$id] ?? '') . '/', 'streets' => $streets];
            };
            $main = SnapsPage::tabs($tab)
                . ($page['days'] === [] ? SnapsPage::none($tab, $before !== null) : SnapsPage::days($page, $slugs, time(), static fn (array $row): string => self::snapCard($who($row), $row, true)))
                . SnapsPage::pager($tab, $before, $page['next']);
            $cards = array_values(array_filter(array_merge(...array_column($page['days'], 'cards')), static fn (array $row): bool => isset($slugs[(int) $row['user_id']])));
            if ($cards !== []) {
                $main .= self::snapsDialog($who($cards[0]), $cards);
                $script = '<script src="' . Html::attr(AssetKeys::url(self::SNAPS_PACKED_JS, dirname(__DIR__), 'players/snaps-packed.js')) . "\"></script>\n"
                    . '<script type="module" src="' . Html::attr(AssetKeys::url(self::PICTURE_DIALOG_JS, dirname(__DIR__), 'community/picture-dialog.js')) . "\"></script>\n";
            }
        }
        $body = '<header class="masthead note-head">' . "\n  <div class=\"wrap\">\n"
            . "    <p class=\"kicker\"><a href=\"/players/\">Players</a></p>\n"
            . "    <h1>Snaps</h1>\n"
            . "    <p class=\"lead\">Pictures players took around Ur and made public, newest first.</p>\n"
            . "  </div>\n</header>\n"
            . "<main class=\"band players snaps-all\">\n  <div class=\"wrap\">\n" . $main . "  </div>\n</main>";
        return $this->page('Snaps', 'Snaps players shared in Groddle Afternoon multiplayer.', $body, $script, "<meta name=\"robots\" content=\"noindex\" />\n");
    }

    #[Route(Method::Get, '/players/{slug:[a-z0-9][a-z0-9.-]*}', policy: new Policy(Access::Public))]
    public function bareProfile(Request $request, string $slug): Response
    {
        if ($this->find($slug) === null) {
            throw new RouteMiss();
        }
        return Response::redirect("/players/{$slug}/" . self::query($request), 301);
    }

    /** One character's profile. */
    #[Route(Method::Get, '/players/{slug:[a-z0-9][a-z0-9.-]*}/', policy: new Policy(Access::Public))]
    public function profile(Request $request, string $slug): Response
    {
        return $this->tab($request, $slug, '');
    }

    #[Route(Method::Get, '/players/{slug:[a-z0-9][a-z0-9.-]*}/{tab:snaps|skills|achievements|buddies}', policy: new Policy(Access::Public))]
    public function bareTab(Request $request, string $slug, string $tab): Response
    {
        if ($this->find($slug) === null) {
            throw new RouteMiss();
        }
        return Response::redirect("/players/{$slug}/{$tab}/" . self::query($request), 301);
    }

    /** A profile's page of snaps, skills, badges or buddies. */
    #[Route(Method::Get, '/players/{slug:[a-z0-9][a-z0-9.-]*}/{tab:snaps|skills|achievements|buddies}/', policy: new Policy(Access::Public))]
    public function subpage(Request $request, string $slug, string $tab): Response
    {
        return $this->tab($request, $slug, $tab);
    }

    #[Route(Method::Get, '/players/{slug:[a-z0-9][a-z0-9.-]*}/{place:home-street|tower}', policy: new Policy(Access::Public))]
    public function barePlace(Request $request, string $slug, string $place): Response
    {
        [, $canonical] = $this->find($slug) ?? throw new RouteMiss();
        if ($place === 'home-street') {
            return Response::redirect("/players/{$canonical}/", 301);
        }
        return Response::redirect("/players/{$slug}/{$place}/" . self::query($request), 301);
    }

    /**
     * G1283: the Tower's public page (its cutaway of every floor, with Zoom), as Glitch's location
     * pages for a Tower, there only when its picture is, under the profile's own rule (who(): below
     * the listed level the owner's alone, a suspended player's gone for everyone, a retired one never
     * found), signed in or not. The home street's page answers 301 to the profile, which draws the
     * home street itself (Austin 2026-11-25), so links already shared still work.
     */
    #[Route(Method::Get, '/players/{slug:[a-z0-9][a-z0-9.-]*}/{place:home-street|tower}/', policy: new Policy(Access::Public))]
    public function place(Request $request, string $slug, string $place): Response
    {
        [$id, $canonical] = $this->find($slug) ?? throw new RouteMiss();
        if ($place === 'home-street') {
            return Response::redirect("/players/{$canonical}/", 301);
        }
        if (!in_array($place, self::PLACES, true)) {
            throw new RouteMiss();
        }
        if ($canonical !== $slug) {
            return Response::redirect("/players/{$canonical}/{$place}/" . self::query($request), 301);
        }
        $who = $this->who($request, $id, $canonical, '');
        $profile = $who['profile'];
        $at = $profile['tower_at'] ?? null;
        if (!is_string($at) || $at === '') {
            throw new RouteMiss();
        }
        $name = $who['name'];
        $base = $who['base'];
        $listed = $who['facts']['level'] >= Profiles::LISTED_LEVEL;
        $private = $listed ? '' : '    <p class="profile-private">Only you can see this page for now. Everyone can once you reach level ' . Profiles::LISTED_LEVEL . ".</p>\n";
        $back = '<a href="' . Html::attr($base) . '">Back to ' . Html::esc($name) . "'s profile</a>";
        $title = self::towerTitle($name, (string) ($profile['tower_name'] ?? ''));
        $w = (int) ($profile['tower_w'] ?? 0);
        $h = (int) ($profile['tower_h'] ?? 0);
        $picture = Profiles::imageUrl($id, 'tower-image', $at);
        // Glitch showed a strip of the cutaway with Zoom for the whole of it; without JavaScript, ?zoom=1.
        $tall = $w > 0 && $h * min($w, 720) / $w > self::TOWER_FRAME_H;
        $zoomed = $tall && $request->query('zoom') === '1';
        $size = $w > 0 && $h > 0 ? " width=\"{$w}\" height=\"{$h}\"" : '';
        $main = '    <figure class="place-tower' . ($tall && !$zoomed ? ' place-tower-framed' : '') . "\" id=\"tower\">\n"
            . '      <img src="' . Html::attr($picture) . '"' . $size . ' alt="' . Html::attr("{$title}, every floor") . "\" decoding=\"async\" />\n"
            . "    </figure>\n"
            . '    <p class="place-links">'
            . ($tall ? '<a class="place-zoom" href="' . Html::attr($zoomed ? "{$base}tower/" : "{$base}tower/?zoom=1#tower") . '">' . ($zoomed ? 'Zoom out' : 'Zoom') . '</a>' : '')
            . $back
            . "</p>\n";
        $description = "{$title}, owned by {$name}: every floor, in Groddle Afternoon.";
        $avatarAt = is_string($profile['avatar_at'] ?? null) && $profile['avatar_at'] !== '' ? $profile['avatar_at'] : null;
        $face = $avatarAt === null
            ? self::ghost('profile-mini-art')
            : '<img class="profile-mini-art" src="' . Html::attr(Profiles::imageUrl($id, 'tile', $avatarAt)) . '" width="100" height="144" alt="" />';
        $nameHtml = Html::esc($name);
        $body = '<header class="masthead note-head profile-head profile-head-mini place-head">' . "\n  <div class=\"wrap profile-top\">\n"
            . "    <figure class=\"profile-mini\"><a href=\"" . Html::attr($base) . "\">{$face}</a></figure>\n"
            . "    <div class=\"profile-who\">\n"
            . '      <p class="kicker"><a href="/players/">Players</a> <a href="' . Html::attr($base) . "\">{$nameHtml}</a></p>\n"
            . '      <h1>' . Html::esc($title) . "</h1>\n"
            . '      <p class="place-owner">Owned by <a href="' . Html::attr($base) . "\"><strong>{$nameHtml}</strong></a></p>\n"
            . "    </div>\n  </div>\n</header>\n"
            . "<main class=\"band profile profile-place profile-place-{$place}\">\n  <div class=\"wrap\">\n" . $private . $main . "  </div>\n</main>";
        // The link preview is the picture itself, as Glitch's Tower pages had (og:image); none for a page that is not public.
        $head = $listed ? self::previewTags($title, $description, rtrim((string) ($this->minn->site->option('home') ?? ''), '/'), "{$base}{$place}/", $picture, $w, $h) : "<meta name=\"robots\" content=\"noindex\" />\n";
        return $this->page($title, $description, $body, '', $head);
    }

    /** G1283: a Tower's title: its name, else "<owner>'s Tower" as Glitch named one. */
    public static function towerTitle(string $owner, string $tower): string
    {
        $tower = trim($tower);
        return $tower !== '' ? $tower : "{$owner}'s Tower";
    }

    /**
     * G1283: the profile's way to the Tower's page, in the archived profile's "View <name>'s Home
     * Street" button's look (profile-visit-home, button-tiny); only when its picture is there. No
     * home street button: the profile draws the home street itself (Austin 2026-11-25).
     */
    public static function visitLinks(array $who): string
    {
        $profile = $who['profile'];
        $links = '';
        if (is_string($profile['tower_at'] ?? null) && $profile['tower_at'] !== '') {
            $links .= '<a class="button-tiny" href="' . Html::attr($who['base'] . 'tower/') . '">View ' . Html::esc(self::towerTitle($who['name'], (string) ($profile['tower_name'] ?? ''))) . '</a>';
        }
        return $links === '' ? '' : "      <p class=\"profile-visit-home\">{$links}</p>\n";
    }

    /** A page's link preview (Open Graph and Twitter cards) with its own picture (SocialTags leaves such a page alone). */
    private static function previewTags(string $title, string $description, string $origin, string $path, string $picture, int $w, int $h): string
    {
        $tags = [
            ['property', 'og:type', 'website'], ['property', 'og:site_name', 'Groddle Afternoon'], ['property', 'og:title', $title],
            ['property', 'og:description', $description], ['property', 'og:url', $origin . $path],
            ['property', 'og:image', $origin . $picture], ['property', 'og:image:width', (string) $w], ['property', 'og:image:height', (string) $h],
            ['property', 'og:image:alt', $title], ['name', 'twitter:card', 'summary_large_image'], ['name', 'twitter:image', $origin . $picture],
        ];
        $head = '';
        foreach ($tags as [$kind, $key, $value]) {
            $head .= "<meta {$kind}=\"{$key}\" content=\"" . Html::attr($value) . "\" />\n";
        }
        return $head;
    }

    /** The profile ('') or one of its pages, under the same rule: below the listed level, the owner's alone. */
    private function tab(Request $request, string $slug, string $tab, ?RestError $groupRefused = null): Response
    {
        if (!isset(self::TABS[$tab])) {
            throw new RouteMiss();
        }
        $found = $this->find($slug);
        if ($found === null) {
            throw new RouteMiss();
        }
        [$id, $canonical] = $found;
        $here = "/players/{$canonical}/" . ($tab === '' ? '' : "{$tab}/");
        if ($canonical !== $slug) {
            return Response::redirect($here, 301);
        }
        $who = $this->who($request, $id, $canonical, $tab) + ['groupRefused' => $groupRefused];
        ['name' => $name, 'facts' => $facts] = $who;
        $private = $facts['level'] < Profiles::LISTED_LEVEL
            ? '    <p class="profile-private">Only you can see this page for now. It goes on the Players page when you reach level ' . Profiles::LISTED_LEVEL . ".</p>\n"
            : '';
        $page = max(1, (int) ($request->query('page') ?? '1'));
        $badgeQuery = trim((string) ($request->query('q') ?? ''));
        $badgeCat = trim((string) ($request->query('cat') ?? ''));
        [$title, $description, $main] = match ($tab) {
            '' => [$name, "{$name}, a player in Groddle Afternoon.", $this->overview($who, $request)],
            'snaps' => ["{$name}: Snaps", "The snaps {$name} has shared from Groddle Afternoon.", self::snapsSection($who, null, $this->everySnap($who))],
            'skills' => ["{$name}: Skills", "The skills {$name} has learned in Groddle Afternoon.", $this->skillTable($who)],
            'achievements' => ["{$name}: Badges", "The badges {$name} has earned in Groddle Afternoon.", self::badgesSection($who, null, $badgeQuery, $badgeCat)],
            'buddies' => ["{$name}: Buddies", "{$name}'s buddies in Groddle Afternoon.", $this->buddiesSection($who, $page)],
        };
        $body = self::masthead($who, $tab)
            . '<main class="band profile' . ($tab === '' ? '' : " profile-page-{$tab}") . "\">\n  <div class=\"wrap\">\n"
            . $private . $main
            . "  </div>\n</main>";
        $scripts = $who['buddy'] === '' ? '' : '<script src="' . self::BUDDY_JS . '?v=' . self::BUDDY_JS_KEY . "\" defer></script>\n";
        if (($who['bio'] ?? '') !== '') {
            $scripts .= '<script src="' . Html::attr(AssetKeys::url(self::BIO_JS, dirname(__DIR__), 'players/bio.js')) . "\" defer></script>\n";
        }
        // A snaps grid's pop-up (snapsDialog): the site's picture pop-up, keyed by its content.
        if (str_contains($main, 'data-snap-modal')) {
            $scripts .= '<script src="' . Html::attr(AssetKeys::url(self::SNAPS_PACKED_JS, dirname(__DIR__), 'players/snaps-packed.js')) . "\"></script>\n"
                . '<script type="module" src="' . Html::attr(AssetKeys::url(self::PICTURE_DIALOG_JS, dirname(__DIR__), 'community/picture-dialog.js')) . "\"></script>\n";
        }
        // A home street to pan along (HomeLayout version 2): its camera.
        if (str_contains($main, 'hd-pan')) {
            $scripts .= '<script type="module" src="' . self::HOME_PAN_JS . '?v=' . self::HOME_PAN_JS_KEY . "\"></script>\n";
        }
        // #1299 (I478): instant search and category filtering on /players/<name>/achievements/.
        if (str_contains($main, 'data-profile-badges-tools')) {
            $scripts .= '<script src="' . Html::attr(AssetKeys::url(self::BADGES_JS, dirname(__DIR__), 'players/badges.js')) . "\" defer></script>\n";
        }
        // I964: the button that downloads all your snaps.
        if (str_contains($main, 'data-snaps-all')) {
            $scripts .= '<script type="module" src="' . Html::attr(AssetKeys::url(self::SNAPS_ALL_JS, dirname(__DIR__), 'players/snaps-all.js')) . "\"></script>\n";
        }
        $page = $this->page($title, $description, $body, $scripts);
        return $groupRefused === null ? $page : new Response($groupRefused->status, $page->headers, $page->body);
    }

    /**
     * I964: a press in the Groups section: join a group, ask to join it, or (your own page) leave one off it and put
     * it back. Joining and asking are the game's own (Groups::join, askToJoin), with their rules and their words when
     * they say no; only a group this page shows the reader can be pressed here.
     */
    #[Route(Method::Post, '/players/{slug:[a-z0-9][a-z0-9.-]*}/groups/{gid:\d+}/', policy: new Policy(Access::Public))]
    public function group(Request $request, string $slug, string $gid): Response
    {
        [$id, $canonical] = $this->find($slug) ?? throw new RouteMiss();
        $db = $this->minn->db;
        $reader = $this->minn->reader;
        $back = "/players/{$canonical}/";
        $form = $request->json();
        $do = in_array($form['do'] ?? null, PlayerGroups::ACTIONS, true) ? $form['do'] : '';
        $nonce = is_string($form['_wpnonce'] ?? null) ? $form['_wpnonce'] : '';
        if ($do === '' || $reader->userId <= 0 || $reader->sessionToken === '' || !$this->isPlayer($reader->userId) || self::shown($db, $id, $reader->userId) === null) {
            return Response::redirect($back . '#groups', 303);
        }
        $group = array_column(PlayerGroups::shown($db, $id, $reader->userId), null, 'id')[(int) $gid] ?? null;
        try {
            if ($nonce === '' || !Nonce::verify($nonce, $reader->userId, $reader->sessionToken)) {
                throw new RestError('groddle_page_nonce', 'That took too long. Try it again.', 403);
            }
            if (AdminConsole::banned($db, $reader->userId) !== null) {
                throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
            }
            if ($group === null) {
                throw new RestError('groddle_group_missing', 'That group is not on this page any more.', 404);
            }
            if ($do === 'join' || $do === 'ask') {
                $groups = new Groups($this->minn);
                $do === 'join' ? $groups->join($request, $gid) : $groups->askToJoin($request, $gid);
            } elseif ($reader->userId === $id) {
                PlayerGroups::hide($db, $id, (int) $gid, $do === 'off');
            }
        } catch (RestError $e) {
            return $this->tab($request, $canonical, '', $e);
        }
        return Response::redirect("{$back}?did={$do}&group={$group['id']}#groups", 303);
    }

    /**
     * Everything a profile page shows of a character, under the profile's
     * rule: below the listed level the owner's alone, a suspended player's
     * page gone for everyone (RouteMiss).
     *
     * @return array<string, mixed>
     */
    private function who(Request $request, int $id, string $canonical, string $tab): array
    {
        $db = $this->minn->db;
        $character = $db->row('SELECT name, created_at FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$id]);
        $profile = $db->row('SELECT about, was_name, avatar_at, home_at, home_w, home_h, home_small IS NOT NULL AS home_has_small, home_layout, tower_at, tower_w, tower_h, tower_name FROM ' . $db->table(Profiles::TABLE) . ' WHERE user_id = ?', [$id]) ?? [];
        $facts = self::shown($db, $id, $this->minn->reader->userId) ?? throw new RouteMiss();
        $own = $this->minn->reader->userId === $id;
        $name = (string) ($character['name'] ?? '');
        $who = [
            'id' => $id,
            'name' => $name,
            'base' => "/players/{$canonical}/",
            'own' => $own,
            'facts' => $facts,
            'profile' => $profile,
            'joined' => strtotime(((string) ($character['created_at'] ?? '')) . ' UTC'),
            'badges' => $this->badges($facts['badges']),
            'skills' => self::skillRows($facts['skills'], $this->skillCatalog(), $this->root->dir),
            'buddyCount' => $this->buddies($id, 0, 0)['total'],
            // G1240: the Snaps they made public, newest first (none for a reader either of them blocks).
            'snaps' => Snaps::publicOf($db, $id, $this->minn->reader->userId),
            'streets' => [],
            // ?home=picture shows the uploaded picture even when there is a layout (comparing the two).
            'homePicture' => $request->query('home') === 'picture',
            // G1213: for 30 days after a player's own rename, the old name, so friends still find them.
            'formerly' => CharacterName::formerly($db, [$id], time())[$id] ?? null,
            // I942: whether the leaderboards count them (Leaderboards: listed, not staff).
            'ranked' => $facts['level'] >= Profiles::LISTED_LEVEL && !Capabilities::fromDb($db)->can($id, 'manage_options'),
            // Earned tester tier (2..5, 100+ login report points; excludes team and EXCLUDED).
            'testerTier' => !in_array($id, ReportCredits::EXCLUDED, true) && Team::of($db, [$id]) === []
                ? ReportCredits::tierForPoints((new ReportCredits($db))->loginPoints($id))
                : 0,
        ];
        if ($who['snaps'] !== []) {
            $who['streets'] = $this->streetIndex();
        }
        $who['buddy'] = $this->buddyButton($id, $name, $who['base'], $tab, (string) ($request->query('buddy') ?? ''));
        $reader = $this->minn->reader;
        $who['bio'] = $tab === '' && $own && $reader->sessionToken !== ''
            ? self::bioControl($reader->userId, $id, $name, trim((string) ($profile['about'] ?? '')), Nonce::create($reader->userId, $reader->sessionToken), (string) ($profile['was_name'] ?? ''))
            : '';
        // I1426: to their home street in the game, where the visit would be let in.
        $who['visit'] = $tab === '' ? HomeLink::button($db, $id, $reader->userId) : '';
        $who['was'] = $tab !== '' ? '' : self::wasLine([
            'name' => (string) ($profile['was_name'] ?? ''), 'own' => $own, 'base' => $who['base'],
            'nonce' => !$own && $reader->userId > 0 && $reader->sessionToken !== '' && $this->isPlayer($reader->userId) ? Nonce::create($reader->userId, $reader->sessionToken) : '',
            'said' => (string) (is_string($request->query('reported')) ? $request->query('reported') : ''),
        ]);
        return $who;
    }

    /**
     * The profile's rule, read by its pages (who()) and by the game's question (listing()): what a
     * character's save says about them (Profiles::fromSave), or null when their page is not the
     * reader's to see. Below the listed level the page is the owner's alone; a suspended player's
     * page is gone for everyone (the owner can't sign in to play either). A retired character has
     * no path at all (Profiles::slugs), so neither caller gets this far for one.
     *
     * @return array<string, mixed>|null
     */
    public static function shown(\Minn\Db $db, int $id, int $reader): ?array
    {
        $facts = Profiles::fromSave($db, $id);
        if ($facts['level'] < Profiles::LISTED_LEVEL && $reader !== $id) {
            return null;
        }
        if (AdminConsole::banned($db, $id) !== null) {
            return null;
        }
        return $facts;
    }

    /** The game's street index (tsid => row), or empty: a Snap's street name. */
    private function streetIndex(): array
    {
        $all = Json::file($this->root->dir . '/assets/streets/index.json', or: []);
        return is_array($all['streets'] ?? null) ? $all['streets'] : [];
    }

    /**
     * The form a no-JavaScript buddy button posts (players/buddy.js calls
     * groddle/v1/buddies instead): add or remove the player whose page it is,
     * then back to that page with what happened (?buddy=). Signed in, with
     * the page's REST nonce; the caller is the reader, never the form. Who
     * added the caller stays marked new for the game (Buddies keepNew).
     */
    #[Route(Method::Post, '/players/{slug:[a-z0-9][a-z0-9.-]*}/buddy/', policy: new Policy(Access::Public))]
    public function buddy(Request $request, string $slug): Response
    {
        [$id, $canonical] = $this->find($slug) ?? throw new RouteMiss();
        $form = $request->json();
        $tab = is_string($form['tab'] ?? null) && isset(self::TABS[$form['tab']]) ? $form['tab'] : '';
        $back = "/players/{$canonical}/" . ($tab === '' ? '' : "{$tab}/");
        $reader = $this->minn->reader;
        if ($reader->userId <= 0) {
            return Response::redirect($back, 303);
        }
        $nonce = is_string($form['_wpnonce'] ?? null) ? $form['_wpnonce'] : '';
        $said = 'failed';
        if ($nonce !== '' && $reader->sessionToken !== '' && Nonce::verify($nonce, $reader->userId, $reader->sessionToken)
            && $this->isPlayer($reader->userId) && Profiles::fromSave($this->minn->db, $id)['level'] >= Profiles::LISTED_LEVEL) {
            $remove = ($form['do'] ?? '') === 'remove';
            $buddies = new Buddies($this->minn);
            try {
                $remove ? $buddies->removeBuddy($id, true) : $buddies->addBuddy($id, true);
                $said = $remove ? 'removed' : 'added';
            } catch (RestError $e) {
                $said = match ($e->errorCode) {
                    'groddle_buddy_exists' => 'added',
                    'groddle_buddy_missing' => 'removed',
                    'groddle_buddy_limit' => 'limit',
                    default => 'failed',
                };
            }
        }
        return Response::redirect("{$back}?buddy={$said}", 303);
    }

    /** I806: the old name's words (Austin 2026-12-28: "Their own words. The game cannot check it."). */
    public const WAS = [
        'label' => 'In Glitch I was',
        'placeholder' => 'Your old name, if you had one',
        'line' => 'In Glitch I was %s',
        'claim' => 'Their own words. The game cannot check it.',
        'report' => 'Not true?',
        'send' => 'Tell the team',
        'sent' => 'Thank you. The team will look at it.',
        'failed' => "That didn't send. Try again in a moment.",
    ];

    /**
     * "In Glitch I was ..." on a profile (pure, for tests): the player's own claim, marked as one, with a way to tell the
     * team that it is not true for a signed-in player. Its owner has it always, hidden while empty, for players/bio.js.
     *
     * @param array{name: string, own: bool, base: string, nonce: string, said: string} $s
     */
    public static function wasLine(array $s): string
    {
        if ($s['name'] === '' && !$s['own']) {
            return '';
        }
        $report = '';
        if (in_array($s['said'], ['sent', 'failed'], true)) {
            $report = ' <span class="profile-was-said" role="status">' . Html::esc(self::WAS[$s['said']]) . '</span>';
        } elseif ($s['nonce'] !== '') {
            $report = '<details class="profile-was-report"><summary>' . self::WAS['report'] . '</summary><form method="post" action="' . Html::attr($s['base'] . 'report-name/') . '">'
                . '<input type="hidden" name="_wpnonce" value="' . Html::attr($s['nonce']) . '" /><button type="submit">' . self::WAS['send'] . '</button></form></details>';
        }
        return '      <div class="profile-was" data-profile-was=""' . ($s['name'] === '' ? ' hidden' : '') . '><strong data-was-line="' . Html::attr(self::WAS['line']) . '">' . Html::esc(sprintf(self::WAS['line'], $s['name'])) . '</strong> <span>' . self::WAS['claim'] . '</span>' . $report . "</div>\n";
    }

    /** Somebody says an old name is not true (I806): a player report like the game's, then back to the page. */
    #[Route(Method::Post, '/players/{slug:[a-z0-9][a-z0-9.-]*}/report-name/', policy: new Policy(Access::Public))]
    public function reportName(Request $request, string $slug): Response
    {
        [$id, $canonical] = $this->find($slug) ?? throw new RouteMiss();
        $reader = $this->minn->reader;
        $nonce = $request->json()['_wpnonce'] ?? '';
        $was = (string) ($this->minn->db->value('SELECT was_name FROM ' . $this->minn->db->table(Profiles::TABLE) . ' WHERE user_id = ?', [$id]) ?? '');
        $said = 'failed';
        if ($was !== '' && $reader->userId > 0 && is_string($nonce) && $nonce !== '' && $reader->sessionToken !== '' && Nonce::verify($nonce, $reader->userId, $reader->sessionToken) && $this->isPlayer($reader->userId) && AdminConsole::banned($this->minn->db, $reader->userId) === null) {
            try {
                (new PlayerReports($this->minn))->file($id, 'The old name on their profile: "In Glitch I was ' . $was . '". The reporter says it is not true.');
                $said = 'sent';
            } catch (RestError) {
                $said = 'failed';
            }
        }
        return Response::redirect("/players/{$canonical}/?reported={$said}", 303);
    }

    /** The line a profile shows with no description. */
    private static function noBio(string $name): string
    {
        return "{$name} hasn't written anything about themselves yet.";
    }

    /**
     * "Edit bio" on the reader's own profile (pure, for tests): the button, and the form it opens, in the
     * words of the game's own editor (js/profiles.js PROFILE_COPY). '' for anyone but the character signed
     * in. It needs players/bio.js, which shows it; without JavaScript it stays hidden.
     */
    public static function bioControl(int $viewer, int $id, string $name, string $about, string $nonce, string $was = ''): string
    {
        if ($viewer <= 0 || $viewer !== $id || $nonce === '') {
            return '';
        }
        $max = Profiles::ABOUT_MAX;
        return '      <div class="profile-bio-edit" data-bio-edit="' . $id . '" data-bio-nonce="' . Html::attr($nonce) . '" data-bio-max="' . $max . '" data-bio-empty="' . Html::attr(self::noBio($name)) . "\" hidden>\n"
            . "        <button type=\"button\" class=\"profile-bio-btn\" data-bio-open>Edit bio</button>\n"
            . "        <form class=\"profile-bio-form\" data-bio-form hidden>\n"
            . "          <label for=\"profile-bio-text\">About you</label>\n"
            . '          <textarea id="profile-bio-text" name="about" rows="5" autocomplete="off" placeholder="A few words for other players." aria-describedby="profile-bio-count">' . Html::esc($about) . "</textarea>\n"
            . '          <label for="profile-was">' . self::WAS['label'] . "</label>\n"
            . '          <input id="profile-was" name="was" type="text" maxlength="' . Profiles::WAS_MAX . '" autocomplete="off" value="' . Html::attr($was) . '" placeholder="' . self::WAS['placeholder'] . "\" />\n"
            . '          <div class="profile-bio-row"><span class="profile-bio-count" id="profile-bio-count" data-bio-count>' . mb_strlen($about) . " / {$max}</span>"
            . '<button type="submit" class="profile-bio-btn is-save" data-bio-save>Save</button><button type="button" class="profile-bio-btn" data-bio-cancel>Cancel</button></div>' . "\n"
            . "        </form>\n"
            . "        <p class=\"profile-bio-note\" role=\"status\" aria-live=\"polite\" data-bio-note></p>\n"
            . "      </div>\n";
    }

    /**
     * The buddy button for the reader on this player's page, or '' (signed
     * out, not a player, their own page, or either blocks the other).
     */
    private function buddyButton(int $id, string $name, string $base, string $tab, string $said): string
    {
        $reader = $this->minn->reader;
        if ($reader->userId <= 0 || $reader->userId === $id || $reader->sessionToken === '' || !$this->isPlayer($reader->userId)) {
            return '';
        }
        $between = (new Buddies($this->minn))->between($id);
        return self::buddyControl([
            'viewer' => $reader->userId,
            'id' => $id,
            'name' => $name,
            'base' => $base,
            'tab' => $tab,
            'holds' => $between['holds'],
            'blocked' => $between['blocked'],
            'nonce' => Nonce::create($reader->userId, $reader->sessionToken),
            'said' => $said,
        ]);
    }

    /** Whether a user has a character (only players have buddies). */
    private function isPlayer(int $userId): bool
    {
        return $this->minn->db->value('SELECT 1 FROM ' . $this->minn->db->table(Characters::TABLE) . ' WHERE user_id = ?', [$userId]) !== null;
    }

    /**
     * The buddy button (pure, for tests): a form that posts to buddy() and
     * that players/buddy.js takes over, with a line for what happened.
     * '' when there is nothing to offer: no viewer, their own page, blocked
     * either way, no nonce.
     *
     * @param array{viewer: int, id: int, name: string, base: string, tab: string, holds: bool, blocked: bool, nonce: string, said: string} $s
     */
    public static function buddyControl(array $s): string
    {
        if ($s['viewer'] <= 0 || $s['viewer'] === $s['id'] || $s['blocked'] || $s['nonce'] === '') {
            return '';
        }
        $do = $s['holds'] ? 'remove' : 'add';
        $said = isset(self::BUDDY_SAID[$s['said']]) ? sprintf(self::BUDDY_SAID[$s['said']], $s['name']) : '';
        return '      <form class="profile-buddy" method="post" action="' . Html::attr($s['base'] . 'buddy/') . '" data-buddy-form="" data-buddy-id="' . $s['id'] . '" data-buddy-name="' . Html::attr($s['name']) . '"'
            . ' data-label-add="' . Html::attr(self::BUDDY_LABELS['add']) . '" data-label-remove="' . Html::attr(self::BUDDY_LABELS['remove']) . '">'
            . '<input type="hidden" name="_wpnonce" value="' . Html::attr($s['nonce']) . '" />'
            . '<input type="hidden" name="tab" value="' . Html::attr($s['tab']) . '" />'
            . '<input type="hidden" name="do" value="' . $do . '" />'
            . '<button type="submit" class="profile-buddy-btn" data-buddy-do="' . $do . '">' . self::BUDDY_LABELS[$do] . '</button>'
            . '<a class="profile-im-btn" href="' . Html::attr(self::imLink($s['id'], $s['name'])) . '" data-im-link="' . $s['id'] . '" data-im-name="' . Html::attr($s['name']) . '" data-im-viewer="' . $s['viewer'] . '">' . self::IM_LABEL . '</a>'
            . '<span class="profile-buddy-note" role="status" aria-live="polite"' . ($s['said'] === 'failed' || $s['said'] === 'limit' ? ' data-tone="bad"' : '') . '>' . Html::esc($said) . '</span>'
            . "</form>\n";
    }

    /**
     * The top of every profile page: on the profile the avatar large, the
     * stats and the description they wrote; on its pages the tile and the
     * page's name. Then the tabs.
     *
     * @param array<string, mixed> $who
     */
    private static function masthead(array $who, string $tab): string
    {
        ['id' => $id, 'name' => $name, 'base' => $base, 'facts' => $facts, 'profile' => $profile] = $who;
        $nameHtml = Html::esc($name);
        $formerly = is_string($who['formerly'] ?? null) && $who['formerly'] !== '' ? '      <p class="profile-formerly">formerly ' . Html::esc($who['formerly']) . "</p>\n" : '';
        $testerTier = (int) ($who['testerTier'] ?? 0);
        $testerBadge = $testerTier >= 2 && ($tierLabel = ReportCredits::tierName($testerTier)) !== ''
            ? '      <p class="profile-tester-tier"><span class="cc-tier cc-tier-' . $testerTier . '">' . Html::esc($tierLabel) . "</span></p>\n"
            : '';
        $avatarAt = is_string($profile['avatar_at'] ?? null) && $profile['avatar_at'] !== '' ? $profile['avatar_at'] : null;
        $counts = ['snaps' => count($who['snaps']), 'skills' => count($who['skills']), 'achievements' => count($who['badges']), 'buddies' => $who['buddyCount']];
        $tabs = '';
        foreach (self::TABS as $path => $label) {
            $tabs .= '<a href="' . Html::attr($base . ($path === '' ? '' : "{$path}/")) . '"' . ($path === $tab ? ' aria-current="page"' : '') . '>' . $label
                . ($path === '' ? '' : ' <span class="profile-tab-n">' . number_format($counts[$path]) . '</span>') . '</a>';
        }
        $tabs = '      <nav class="profile-tabs" aria-label="' . Html::attr("{$name}'s pages") . "\">{$tabs}</nav>\n";
        if ($tab !== '') {
            $face = $avatarAt === null
                ? self::ghost('profile-mini-art')
                : '<img class="profile-mini-art" src="' . Html::attr(Profiles::imageUrl($id, 'tile', $avatarAt)) . '" width="100" height="144" alt="" />';
            return '<header class="masthead note-head profile-head profile-head-mini">' . "\n  <div class=\"wrap profile-top\">\n"
                . "    <figure class=\"profile-mini\">{$face}</figure>\n"
                . "    <div class=\"profile-who\">\n"
                . '      <p class="kicker"><a href="/players/">Players</a> <a href="' . Html::attr($base) . "\">{$nameHtml}</a></p>\n"
                . "      <h1>{$nameHtml}: " . self::TABS[$tab] . "</h1>\n"
                . $formerly
                . $who['buddy']
                . $tabs
                . "    </div>\n  </div>\n</header>\n";
        }
        $about = trim((string) ($profile['about'] ?? ''));
        $joined = $who['joined'];
        $avatar = $avatarAt === null
            ? self::ghost('profile-avatar-art')
            : '<img class="profile-avatar-art" src="' . Html::attr(Profiles::imageUrl($id, 'avatar', $avatarAt)) . '" width="172" height="248" alt="' . Html::attr("{$name}'s avatar") . '" />';
        $count = $counts['achievements'];
        return '<header class="masthead note-head profile-head">' . "\n  <div class=\"wrap profile-top\">\n"
            . "    <figure class=\"profile-avatar\">{$avatar}</figure>\n"
            . "    <div class=\"profile-who\">\n"
            . "      <p class=\"kicker\"><a href=\"/players/\">Players</a></p>\n"
            . "      <h1>{$nameHtml}</h1>\n"
            . $formerly
            . $testerBadge
            . ($who['was'] ?? '')
            . '      <ul class="profile-stats">'
            . '<li><strong>' . $facts['level'] . '</strong><span>Level</span></li>'
            . '<li><strong>' . number_format($counts['skills']) . '</strong><span>' . ($counts['skills'] === 1 ? 'Skill' : 'Skills') . '</span></li>'
            . '<li><strong>' . number_format($count) . '</strong><span>' . ($count === 1 ? 'Badge' : 'Badges') . '</span></li>'
            . self::boardStats($who)
            . ($joined ? '<li><strong>' . gmdate('M j, Y', $joined) . '</strong><span>Joined</span></li>' : '')
            . "</ul>\n"
            . ($about === ''
                ? "      <p class=\"profile-bio profile-empty\">" . Html::esc(self::noBio($name)) . "</p>\n"
                : '      <p class="profile-bio">' . nl2br(Html::esc($about), false) . "</p>\n")
            . ($who['bio'] ?? '')
            . ($who['visit'] ?? '')
            . $who['buddy']
            . $tabs
            . "    </div>\n  </div>\n</header>\n";
    }

    /**
     * I942: streets seen and quests done, each linking to its leaderboard, by the boards' own rules
     * (Leaderboards): nobody under LISTED_LEVEL, no staff, and nothing for a count of none.
     */
    private static function boardStats(array $who): string
    {
        if (!$who['ranked']) {
            return '';
        }
        $out = '';
        foreach (['streets' => ['Street seen', 'Streets seen'], 'quests' => ['Quest done', 'Quests done']] as $board => [$one, $many]) {
            $n = $who['facts'][$board];
            if ($n > 0) {
                $out .= '<li><a href="' . Html::attr(Leaderboards::href($board)) . '"><strong>' . number_format($n) . '</strong><span>' . ($n === 1 ? $one : $many) . '</span></a></li>';
            }
        }
        return $out;
    }

    /**
     * The home street's <img>: its size when known (no jump as it loads)
     * and, when the site made a phone copy (HomePicture::SMALL_W), a srcset
     * so a phone fetches that and a wide screen the full picture. A tall
     * one (an upright phone's view, before the game took every picture in
     * the layout's frame) is cut to that frame's shape (style.css).
     */
    private static function homeImg(int $id, string $name, string $at, array $profile, bool $lazy = true): string
    {
        $full = Profiles::imageUrl($id, 'home', $at);
        $w = (int) ($profile['home_w'] ?? 0);
        $h = (int) ($profile['home_h'] ?? 0);
        $attrs = ' src="' . Html::attr($full) . '"';
        if ($w > HomePicture::SMALL_W && !empty($profile['home_has_small'])) {
            $srcset = Profiles::imageUrl($id, 'home-small', $at) . ' ' . HomePicture::SMALL_W . 'w, ' . $full . " {$w}w";
            $attrs .= ' srcset="' . Html::attr($srcset) . '" sizes="' . Html::attr(self::HOME_SIZES) . '"';
        }
        if ($w > 0 && $h > 0) {
            $attrs .= " width=\"{$w}\" height=\"{$h}\"";
            // HOMESHOT: a picture taken on an upright phone (a tall slice) shows in the landscape frame, its foot kept.
            if ($w < $h * HomeLayout::MIN_ASPECT) {
                $attrs .= ' class="profile-home-tall"';
            }
        }
        return '<img' . $attrs . ' alt="' . Html::attr("{$name}'s home street") . '"' . ($lazy ? ' loading="lazy"' : '') . ' decoding="async" />';
    }

    /**
     * The home street as a diorama (HomeLayout) when the game has sent its
     * layout, else the picture it uploaded (players whose game has not sent a
     * layout yet), else a note. null when there is no usable layout.
     */
    private function homeDiorama(array $who, array $ctx = []): ?string
    {
        $layout = self::storedLayout($who);
        if ($layout === null) {
            return null;
        }
        $avatarAt = $who['profile']['avatar_at'] ?? null;
        return HomeLayout::render($layout, $ctx + [
            'owner' => $who['name'],
            'root' => $this->root->dir,
            'avatar' => is_string($avatarAt) && $avatarAt !== '' ? Profiles::imageUrl($who['id'], 'avatar', $avatarAt) : null,
        ]);
    }

    /** The home street's stored layout when it is whole (and ?home=picture does not ask for the picture), else null. */
    private static function storedLayout(array $who): ?array
    {
        $stored = $who['profile']['home_layout'] ?? null;
        if (!is_string($stored) || $stored === '' || $who['homePicture']) {
            return null;
        }
        $layout = Json::decode($stored, or: null);
        $v = is_array($layout) ? ($layout['v'] ?? null) : null;
        $whole = $v === HomeLayout::VERSION ? isset($layout['draw']) : ($v === HomeLayout::STREET_VERSION && isset($layout['layers'], $layout['sw'], $layout['cx']));
        return $whole && isset($layout['w'], $layout['h'], $layout['art'], $layout['spots']) ? $layout : null;
    }

    /**
     * Lane homecard (Austin 2026-12-07): the homes section (PlayerHomes), the home street first, then
     * the Tower as it stands on it, then each Quarter home they show (a lot, an apartment, a treehouse).
     */
    private function homesSection(array $who): string
    {
        ['id' => $id, 'name' => $name, 'profile' => $profile] = $who;
        $nameHtml = Html::esc($name);
        $homeAt = is_string($profile['home_at'] ?? null) && $profile['home_at'] !== '' ? $profile['home_at'] : null;
        $diorama = $this->homeDiorama($who);
        $house = $diorama !== null
            ? "    {$diorama}"
            : ($homeAt === null
            ? "      <p class=\"profile-empty\">No picture of {$nameHtml}'s home yet. It appears after they visit their home street in multiplayer.</p>"
            : '      <figure class="profile-home">' . self::homeImg($id, $name, $homeAt, $profile) . '</figure>');
        $layout = self::storedLayout($who);
        // The Tower's outside: the same street through a narrower view, centred on it (a whole-street layout only).
        $towerAt = $layout !== null ? HomeLayout::spotOf($layout, ['tower', 'scaffolding']) : null;
        $tower = null;
        $towerName = '';
        if ($towerAt !== null && ($layout['v'] ?? null) === HomeLayout::STREET_VERSION) {
            $towerName = HomeLayout::label($layout['spots'][$towerAt], HomeLayout::itemNames($this->root->dir), $name);
            $tower = $this->homeDiorama($who, [
                'focus' => $towerAt, 'hintId' => 'hd-hint-tower', 'class' => 'ph-tower-view',
                'label' => "{$name}'s Tower", 'caption' => "{$name}'s Tower as it stands on their home street, drawn from the game's own art.",
            ]);
        }
        $db = $this->minn->db;
        $homes = PlayerHomes::found((new HomesMap($this->minn, $this->root))->places(), PlayerHomes::claims($db, $id), $who['own']);
        foreach ($homes as $i => $home) {
            // A lot draws its owner's own house (the Homes page's rule) unless their house style is the lot's own.
            if ($home['kind'] === Quarter::KIND_LOT && !$home['homeHouse']) {
                $room = (int) ($home['room'] ?? 0);
                $state = Neighbours::storedState($db, $id);
                $norm = HouseArt::normalize(Neighbours::homeHouse($state, $room), Neighbours::homeStyle($state, $room));
                $homes[$i]['pic'] = $norm !== null ? HouseArt::picture($norm) : null;
            }
        }
        return PlayerHomes::section([
            'name' => $name,
            'own' => $who['own'],
            'house' => $house,
            'houseName' => $layout !== null ? HomeLayout::houseStyleName($layout) : '',
            'tower' => $tower !== null ? "    {$tower}" : null,
            'towerName' => $towerName,
            'homes' => $homes,
            'links' => self::visitLinks($who),
            'root' => $this->root->dir,
        ]);
    }

    /** The profile: their homes, then the newest badges and skills and some buddies, each with a way to the rest. */
    private function overview(array $who, Request $request): string
    {
        // I942: the badges they are closest to, on their own page only.
        $near = $who['own'] ? NearBadges::section(NearBadges::nearest($who['facts']['toward'], (array) Json::file($this->root->dir . '/assets/content/achievements.json', or: []))) : '';
        return $near
            . $this->homesSection($who)
            . self::snapsSection($who, self::SNAPS_SHOWN)
            . self::badgesSection($who, self::LATEST)
            . self::skillsSection($who, self::LATEST)
            . $this->buddiesSection($who, 0)
            . $this->groupsSection($who, $request);
    }

    /** I964: the groups they are in (PlayerGroups), to signed-in players only, and what a press there did (group()). */
    private function groupsSection(array $who, Request $request): string
    {
        $reader = $this->minn->reader;
        if ($reader->userId <= 0 || !$this->isPlayer($reader->userId)) {
            return '';
        }
        $groups = PlayerGroups::shown($this->minn->db, $who['id'], $reader->userId);
        $refused = $who['groupRefused'] ?? null;
        $said = $refused?->getMessage() ?? '';
        $did = $request->query('did');
        $at = array_column($groups, null, 'id')[(int) $request->query('group', '0')] ?? null;
        // Only what is so: the address alone cannot make the page say something happened.
        if ($said === '' && $at !== null && match ($did) {
            'join' => $at['place'] === 'member',
            'ask' => $at['place'] === 'asked',
            'off' => $who['own'] && $at['off'],
            'on' => $who['own'] && !$at['off'],
            default => false,
        }) {
            $said = PlayerGroups::done($did, $at['name']);
        }
        return PlayerGroups::section($groups, [
            'base' => $who['base'], 'name' => $who['name'], 'own' => $who['own'], 'said' => $said, 'bad' => $refused !== null,
            'nonce' => $reader->sessionToken === '' ? '' : Nonce::create($reader->userId, $reader->sessionToken),
        ]);
    }

    /** I964: how many snaps the reader has in all, private ones too, on their own page; 0 on anybody else's. */
    private function everySnap(array $who): int
    {
        return $who['own'] ? (int) $this->minn->db->value('SELECT COUNT(*) FROM ' . $this->minn->db->table(Snaps::TABLE) . ' WHERE user_id = ?', [$who['id']]) : 0;
    }

    /**
     * The Snaps they made public (G1240), newest first: all of them, or the
     * newest $limit with a link to the rest. Each card keeps its picture's
     * own shape and links its page. Its owner is told how one gets here.
     */
    private static function snapsSection(array $who, ?int $limit, int $every = 0): string
    {
        $all = $who['snaps'];
        $shown = $limit === null ? $all : array_slice($all, 0, $limit);
        $out = "    <section class=\"profile-section\" aria-labelledby=\"profile-snaps\">\n"
            . self::sectionHead('profile-snaps', 'Snaps', count($all), $limit, $who['base'] . 'snaps/', 'snap', 'snaps');
        $note = $who['own'] ? '      <p class="profile-snaps-note">Only snaps you make public show here. Open Snaps in the game\'s Menu and choose Make public on one: it goes here, on the <a href="' . SnapsPage::PATH . '">Snaps page</a> and on other players\' Cameras.</p>' . "\n" : '';
        $note .= self::allSnapsButton($every);
        if ($all === []) {
            if ($limit !== null && !$who['own']) {
                return '';
            }
            return $out . $note . "      <p class=\"profile-empty\">No snaps shared yet.</p>\n    </section>\n";
        }
        $out .= $note . '      <ul class="profile-snaps">';
        foreach ($shown as $row) {
            $out .= "\n        <li>" . self::snapCard($who, $row) . '</li>';
        }
        return $out . "\n      </ul>\n" . self::snapsDialog($who, $shown) . "    </section>\n";
    }

    /**
     * I964: "Download all my snaps" on your own Snaps tab: players/snaps-all.js asks the site for the list
     * (Snaps::all) and puts the pictures in one zip in the browser, so the site never holds them all at once.
     * Hidden until that script shows it.
     */
    public static function allSnapsButton(int $count): string
    {
        return $count < 1 ? '' : '      <p class="profile-snaps-all" data-snaps-all="" hidden=""><button type="button" class="profile-group-btn">Download all my snaps</button> '
            . '<span role="status" aria-live="polite">' . ($count === 1 ? 'One zip file, with your snap.' : 'One zip file with all ' . $count . ', public and private.') . "</span></p>\n";
    }

    /**
     * One public Snap's card: the picture in its own shape, the caption, the street and the date,
     * linking its page. A plain click opens it in the site's picture pop-up instead
     * (community/picture-dialog.js, snapsDialog): the card carries its full picture, its download
     * route, its caption and its line for it. A modifier click, or no script, opens its page.
     * With $named (the Snaps page, I471) the line says who took it instead of the date.
     */
    private static function snapCard(array $who, array $row, bool $named = false): string
    {
        $id = (int) $row['id'];
        $w = (int) $row['width'];
        $h = (int) $row['height'];
        $caption = trim((string) $row['caption']);
        $where = Snaps::where($row, $who['streets'])['street'];
        $at = strtotime(((string) $row['created_at']) . ' UTC');
        $size = $w > 0 && $h > 0 ? " width=\"{$w}\" height=\"{$h}\"" : '';
        $small = Snaps::url($who['id'], $id, 'small');
        // The cards' copy (SnapImage::SMALL_W) on most screens, the picture itself where a card is wider than that.
        $srcset = $w > SnapImage::SMALL_W ? ' srcset="' . Html::attr($small . ' ' . SnapImage::SMALL_W . 'w, ' . Snaps::url($who['id'], $id) . " {$w}w") . '" sizes="' . Html::attr(self::SNAP_SIZES) . '"' : '';
        $hooks = ' data-snap-open="" data-snap-src="' . Html::attr(Snaps::url($who['id'], $id)) . '" data-snap-download="' . Html::attr(Snaps::url($who['id'], $id, 'download')) . '"'
            . ' data-snap-caption="' . Html::attr($caption) . '" data-snap-line="' . Html::attr(self::snapLine($who, $row)) . '"';
        return '<a class="profile-snap" href="' . Html::attr($who['base'] . "snaps/{$id}/") . '"' . $hooks . '>'
            . '<img src="' . Html::attr($small) . '"' . $size . $srcset . ' alt="' . Html::attr($caption !== '' ? $caption : 'A snap') . '" loading="lazy" decoding="async" />'
            . ($caption !== '' ? '<span class="profile-snap-caption">' . Html::esc($caption) . '</span>' : '')
            . '<span class="profile-snap-meta">' . ($named
                ? '<b class="snaps-by">' . Html::esc($who['name']) . '</b>' . ($where !== '' ? ' · ' . Html::esc($where) : '')
                : Html::esc(implode(' · ', array_filter([$where, $at ? gmdate('M j, Y', $at) : ''])))) . '</span>'
            . '</a>';
    }

    /** A Snap's line, its page's and the pop-up's: the street and its region, the date, by whom. */
    public static function snapLine(array $who, array $row): string
    {
        $place = Snaps::where($row, $who['streets']);
        $where = implode(', ', array_filter([$place['street'], $place['hub']]));
        $at = strtotime(((string) $row['created_at']) . ' UTC');
        return implode(' · ', array_filter([$where, $at ? gmdate('F j, Y', $at) : '', 'by ' . $who['name']]));
    }

    /**
     * A snaps grid's pop-up (ours, Austin's pick 2026-11-28; the Snap's page's and a Support report's
     * dialog, style.css .snap-modal): drawn closed with the grid's first snap, its full picture, caption,
     * line, an "Open snap page" link, Previous and Next when the page shows more than one, Download
     * (the download route, which names the file) and Close. community/picture-dialog.js fills in the one
     * clicked from its card (snapCard). Only the snaps the grid already shows, so only what this viewer
     * may open (Snaps::publicOf, the owner's own view too; the Snaps page's, SnapsPage). $who is the owner of the first.
     *
     * @param list<array<string, mixed>> $rows
     */
    private static function snapsDialog(array $who, array $rows): string
    {
        if ($rows === []) {
            return '';
        }
        $row = $rows[0];
        $id = (int) $row['id'];
        $w = (int) $row['width'];
        $h = (int) $row['height'];
        $caption = trim((string) $row['caption']);
        $alt = $caption !== '' ? $caption : 'A snap';
        $size = $w > 0 && $h > 0 ? " width=\"{$w}\" height=\"{$h}\"" : '';
        $steps = count($rows) > 1
            ? '<span class="snap-modal-steps"><button type="button" class="snap-modal-step" data-snap-prev="">Previous</button><button type="button" class="snap-modal-step" data-snap-next="">Next</button></span>'
            : '';
        return '      <dialog class="snap-modal profile-snaps-modal" data-snap-modal="" aria-label="' . Html::attr($alt) . '">'
            . '<div class="snap-modal-inner">'
            . '<img class="snap-modal-img" data-snap-img="" src="' . Html::attr(Snaps::url($who['id'], $id)) . '"' . $size . ' alt="' . Html::attr($alt) . '" decoding="async" />'
            . '<div class="snap-modal-foot"><div class="snap-modal-words">'
            . '<p class="snap-modal-caption" data-snap-caption=""' . ($caption === '' ? ' hidden=""' : '') . '>' . Html::esc($caption) . '</p>'
            . '<p class="snap-modal-meta" data-snap-meta="">' . Html::esc(self::snapLine($who, $row)) . '</p>'
            . '<p class="snap-modal-links"><a class="snap-modal-page" href="' . Html::attr($who['base'] . "snaps/{$id}/") . '" data-snap-page="">Open snap page</a></p>'
            . '</div><div class="snap-modal-actions">' . $steps
            . '<a class="snap-modal-download" data-snap-download="" href="' . Html::attr(Snaps::url($who['id'], $id, 'download')) . '" download="">Download</a>'
            . '<button type="button" class="snap-modal-close" data-snap-close="">Close</button>'
            . "</div></div></div></dialog>\n";
    }

    #[Route(Method::Get, '/players/{slug:[a-z0-9][a-z0-9.-]*}/snaps/{snap:\d+}', policy: new Policy(Access::Public))]
    public function bareSnapPage(Request $request, string $slug, string $snap): Response
    {
        [, $canonical] = $this->find($slug) ?? throw new RouteMiss();
        return Response::redirect("/players/{$canonical}/snaps/{$snap}/", 301);
    }

    /**
     * One Snap's page (G1240; Glitch's saved dialog linked the photo's own
     * page): the picture full size, the caption, the street and the date, a
     * download. Anyone may see a public one (Snaps::viewable); a private one
     * is its owner's alone and answers everyone else as a page that is not
     * there, the same as a Snap that never was.
     */
    #[Route(Method::Get, '/players/{slug:[a-z0-9][a-z0-9.-]*}/snaps/{snap:\d+}/', policy: new Policy(Access::Public))]
    public function snapPage(Request $request, string $slug, string $snap): Response
    {
        [$id, $canonical] = $this->find($slug) ?? throw new RouteMiss();
        $db = $this->minn->db;
        $row = Snaps::find($db, $id, (int) $snap);
        if ($row === null || !Snaps::viewable($db, $this->minn->reader->userId, $row)) {
            throw new RouteMiss();
        }
        if ($canonical !== $slug) {
            return Response::redirect("/players/{$canonical}/snaps/{$snap}/", 301);
        }
        $who = $this->who($request, $id, $canonical, 'snaps');
        $who['streets'] = $this->streetIndex();
        $name = $who['name'];
        $sid = (int) $row['id'];
        $w = (int) $row['width'];
        $h = (int) $row['height'];
        $caption = trim((string) $row['caption']);
        $place = Snaps::where($row, $who['streets']);
        $where = implode(', ', array_filter([$place['street'], $place['hub']]));
        $at = strtotime(((string) $row['created_at']) . ' UTC');
        $hidden = Snaps::isHidden($row);
        // Hidden by moderators (SnapModeration): only its owner gets here, and is told; never shared.
        $public = (int) $row['public'] === 1 && !$hidden;
        $picture = Snaps::url($id, $sid);
        $size = $w > 0 && $h > 0 ? " width=\"{$w}\" height=\"{$h}\"" : '';
        $alt = $caption !== '' ? $caption : "A snap by {$name}";
        $meta = self::snapLine($who, $row);
        $download = Snaps::url($id, $sid, 'download');
        $reader = $this->minn->reader;
        $report = $public && $reader->userId > 0 && $reader->userId !== $id && $this->isPlayer($reader->userId) && $reader->sessionToken !== ''
            ? self::snapReportControl($id, $sid, Nonce::create($reader->userId, $reader->sessionToken))
            : '';
        $main = ($hidden ? '    <p class="profile-private" data-snap-hidden="">' . Html::esc(self::SNAP_HIDDEN_NOTE) . "</p>\n" : ($public ? '' : "    <p class=\"profile-private\">Only you can see this snap. Make it public in the game's Snaps to share this page.</p>\n"))
            . "    <figure class=\"snap-page\">\n"
            . '      <a class="snap-page-picture" href="' . Html::attr($picture) . '" data-snap-open=""><img src="' . Html::attr($picture) . '"' . $size . ' alt="' . Html::attr($alt) . "\" decoding=\"async\" /></a>\n"
            . "      <figcaption>\n"
            . ($caption !== '' ? '        <p class="snap-page-caption">' . Html::esc($caption) . "</p>\n" : '')
            . '        <p class="snap-page-meta">' . Html::esc($meta) . "</p>\n"
            . self::meteorTag($row)
            . '        <p class="snap-page-links"><a href="' . Html::attr($download) . '" download="">Download</a> <a href="' . Html::attr($who['base'] . 'snaps/') . '">All of ' . Html::esc($name) . "'s snaps</a></p>\n"
            . $report
            . "      </figcaption>\n    </figure>\n"
            . self::snapModal($picture, $size, $alt, $caption, $meta, $download);
        $body = self::masthead($who, 'snaps')
            . "<main class=\"band profile profile-page-snap\">\n  <div class=\"wrap\">\n" . $main . "  </div>\n</main>";
        $title = $caption !== '' ? "{$caption}: a snap by {$name}" : "A snap by {$name}";
        $taken = Snaps::isLocationHidden($row) ? 'Taken ' . Snaps::HIDDEN_LOCATION : ($where !== '' ? "Taken on {$where}" : 'Taken');
        $description = trim($taken . ($at ? ' on ' . gmdate('F j, Y', $at) : '') . " by {$name} in Groddle Afternoon.");
        // The link preview is the Snap itself (SocialTags leaves a page that has its own og:image alone).
        $origin = rtrim((string) ($this->minn->site->option('home') ?? ''), '/');
        $head = '';
        if ($public) {
            $tags = [
                ['property', 'og:type', 'article'], ['property', 'og:site_name', 'Groddle Afternoon'], ['property', 'og:title', $title],
                ['property', 'og:description', $description], ['property', 'og:url', $origin . $who['base'] . "snaps/{$sid}/"],
                ['property', 'og:image', $origin . $picture], ['property', 'og:image:width', (string) $w], ['property', 'og:image:height', (string) $h],
                ['property', 'og:image:alt', $alt], ['name', 'twitter:card', 'summary_large_image'], ['name', 'twitter:image', $origin . $picture],
            ];
            foreach ($tags as [$kind, $key, $value]) {
                $head .= "<meta {$kind}=\"{$key}\" content=\"" . Html::attr($value) . "\" />\n";
            }
        } else {
            $head = "<meta name=\"robots\" content=\"noindex\" />\n";
        }
        $script = '<script type="module" src="' . Html::attr(AssetKeys::url(self::PICTURE_DIALOG_JS, dirname(__DIR__), 'community/picture-dialog.js')) . "\"></script>\n";
        if ($report !== '') {
            $script .= '<script src="' . Html::attr(AssetKeys::url(self::SNAP_REPORT_JS, dirname(__DIR__), 'players/snap-report.js')) . "\" defer></script>\n";
        }
        return $this->page($title, $description, $body, $script, $head);
    }

    /** What a Snap's owner reads on its page once moderators hid it (SnapModeration). */
    public const SNAP_HIDDEN_NOTE = 'Moderators hid this snap. Only you can see it: it no longer shows on your profile, in Snap Frames or on anyone\'s Camera.';

    /**
     * Report on a public Snap's page (SnapModeration report, ours): for a signed-in player who is not
     * its owner. players/snap-report.js opens a box for why and sends it; without the script the
     * button does nothing (a report needs it, as in the game).
     */
    public static function snapReportControl(int $owner, int $snap, string $nonce): string
    {
        if ($nonce === '') {
            return '';
        }
        return '        <div class="snap-report" data-snap-report="" data-snap-owner="' . $owner . '" data-snap-id="' . $snap . '" data-nonce="' . Html::attr($nonce) . '" hidden="">'
            . '<button type="button" class="snap-report-open" data-snap-report-open="">Report this snap</button>'
            . '<form class="snap-report-form" data-snap-report-form="" hidden=""><label for="snap-report-why">Why are you reporting it? (You can leave this empty.)</label>'
            . '<textarea id="snap-report-why" name="why" maxlength="' . SnapModeration::WHY_MAX . '" rows="3"></textarea>'
            . '<p class="snap-report-hint">It goes to the administrators with the snap\'s picture and caption, and shows in your Reports in the game.</p>'
            . '<span class="snap-report-buttons"><button type="button" data-snap-report-cancel="">Cancel</button><button type="submit" class="snap-report-send">Send report</button></span></form>'
            . '<span class="snap-report-note" role="status" aria-live="polite"></span>'
            . "</div>\n";
    }

    /**
     * A Snap that caught a shooting star in the sky (Snaps `meteor`; the game's js/meteor-shower.js,
     * ours): a small "Shooting star" tag under where and when. Nothing for any other Snap.
     */
    public static function meteorTag(array $row): string
    {
        return (int) ($row['meteor'] ?? 0) === 1 ? "        <p class=\"snap-page-tags\"><span class=\"snap-tag snap-tag-meteor\">Shooting star</span></p>\n" : '';
    }

    /**
     * The Snap's page's larger view (ours; community/picture-dialog.js, the site's picture pop-up,
     * opens it when the picture is clicked): the picture fitted to the screen, its caption and where and when, a Download
     * and a Close. A closed dialog is never shown, so without the script the picture's link
     * opens the picture itself, as before.
     */
    private static function snapModal(string $picture, string $size, string $alt, string $caption, string $meta, string $download): string
    {
        return '    <dialog class="snap-modal" data-snap-modal="" aria-label="' . Html::attr($alt) . "\">\n"
            . "      <div class=\"snap-modal-inner\">\n"
            . '        <img class="snap-modal-img" src="' . Html::attr($picture) . '"' . $size . ' alt="' . Html::attr($alt) . "\" decoding=\"async\" />\n"
            . "        <div class=\"snap-modal-foot\">\n"
            . "          <div class=\"snap-modal-words\">\n"
            . ($caption !== '' ? '            <p class="snap-modal-caption">' . Html::esc($caption) . "</p>\n" : '')
            . '            <p class="snap-modal-meta">' . Html::esc($meta) . "</p>\n"
            . "          </div>\n"
            . "          <div class=\"snap-modal-actions\">\n"
            . '            <a class="snap-modal-download" href="' . Html::attr($download) . "\" download=\"\">Download</a>\n"
            . "            <button type=\"button\" class=\"snap-modal-close\" data-snap-close=\"\">Close</button>\n"
            . "          </div>\n        </div>\n      </div>\n    </dialog>\n";
    }

    /**
     * A Snap's picture (G1240): 'picture' the kept JPEG, 'small' the cards'
     * copy, 'download' the kept JPEG as a file named for its street and date,
     * 'original' (I342) the picture as taken, for its owner's Darkroom only.
     * Snaps::viewable decides: the owner always, anyone else only a public
     * Snap of a public profile with no block between them; everything else
     * is a 404, the same as no Snap. A public one is never kept without
     * asking again (SNAP_KEEP 0, with an ETag), so making it private stops
     * it at once; a private one is never stored at all. The file's own
     * address is never sent anywhere (Snaps).
     */
    #[Route(Method::Get, '/players/{id:\d+}/snaps/{snap:\d+}/{kind:picture|small|download|original}', policy: new Policy(Access::Public))]
    public function snapPicture(Request $request, string $id, string $snap, string $kind): Response
    {
        $db = $this->minn->db;
        $row = Snaps::find($db, (int) $id, (int) $snap);
        // I342: the picture as taken (the Darkroom's start) answers its owner alone, never kept between.
        if ($kind === 'original' && ($row === null || $this->minn->reader->userId <= 0 || $this->minn->reader->userId !== (int) $row['user_id'])) {
            return new Response(404, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'], 'Not found');
        }
        // An administrator also opens the Snaps they moderate, a hidden one too (SnapModeration::adminMay).
        if ($row === null || (!Snaps::viewable($db, $this->minn->reader->userId, $row) && !SnapModeration::adminMay($db, $this->minn->reader->userId, $row))) {
            return new Response(404, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'], 'Not found');
        }
        $bytes = Snaps::bytes($row, $kind);
        if ($bytes === null) {
            return new Response(404, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'], 'Not found');
        }
        // A hidden Snap is never kept by anyone between (its owner and administrators only); nor the picture as taken (I342).
        $public = (int) $row['public'] === 1 && !Snaps::isHidden($row) && $kind !== 'original';
        $etag = '"snap-' . substr(hash('sha256', $kind . $row['file'] . ($kind === 'original' ? (string) ($row['original'] ?? '') : '') . ($public ? '1' : '0')), 0, 20) . '"';
        $headers = [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => $public ? 'public, max-age=' . self::SNAP_KEEP . ', must-revalidate' : 'private, no-store',
            'ETag' => $etag,
        ];
        if ($kind === 'download') {
            $file = Snaps::fileName($row, $this->streetIndex());
            $headers['Content-Disposition'] = 'attachment; filename="' . $file . '"; filename*=UTF-8\'\'' . rawurlencode($file);
        }
        if ($public && trim((string) $request->header('if-none-match')) === $etag) {
            return new Response(304, $headers);
        }
        return new Response(200, $headers + ['Content-Length' => (string) strlen($bytes)], $bytes);
    }

    /** #1299: stable category key for a badge ('__other' when uncategorised, matching js/achievements.js). */
    public static function badgeCategoryKey(string $category): string
    {
        $clean = strtolower(trim($category));
        return $clean === '' ? '__other' : $clean;
    }

    /** #1299: human-readable category label matching js/achievements.js achievementCategoryLabel. */
    public static function badgeCategoryLabel(string $category): string
    {
        $clean = trim($category);
        if ($clean === '' || $clean === '__other') {
            return 'Other';
        }
        return ucwords(strtolower($clean));
    }

    /**
     * #1299 (I478): pure search + category filter over a player's earned badges ([id, name, desc, category]).
     * Works server-side for no-JS GET (?q=&cat=) and matches players/badges.js client-side filtering.
     *
     * @param list<array{0: string, 1: string, 2: string, 3?: string}> $badges
     * @return array{
     *   query: string,
     *   category: string,
     *   categories: list<array{key: string, label: string, count: int}>,
     *   matched: list<bool>,
     *   count: int
     * }
     */
    public static function badgeFilter(array $badges, string $query = '', string $category = ''): array
    {
        $counts = [];
        $labels = [];
        foreach ($badges as $row) {
            $cat = (string) ($row[3] ?? '');
            $key = self::badgeCategoryKey($cat);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $labels[$key] ??= self::badgeCategoryLabel($cat);
        }
        $categories = [];
        foreach ($counts as $key => $n) {
            $categories[] = ['key' => $key, 'label' => $labels[$key], 'count' => $n];
        }
        usort($categories, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        $wantedCat = strtolower(trim($category));
        if ($wantedCat !== '' && !isset($counts[$wantedCat])) {
            $wantedCat = '';
        }
        $cleanQuery = trim($query);
        $tokens = $cleanQuery === '' ? [] : (preg_split('/\s+/u', strtolower($cleanQuery), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        $matched = [];
        $count = 0;
        foreach ($badges as $row) {
            $cat = (string) ($row[3] ?? '');
            $key = self::badgeCategoryKey($cat);
            $ok = $wantedCat === '' || $key === $wantedCat;
            if ($ok && $tokens !== []) {
                $haystack = strtolower($row[1] . ' ' . $row[2] . ' ' . self::badgeCategoryLabel($cat));
                foreach ($tokens as $tok) {
                    if (!str_contains($haystack, $tok)) {
                        $ok = false;
                        break;
                    }
                }
            }
            $matched[] = $ok;
            if ($ok) {
                $count++;
            }
        }
        return [
            'query' => $cleanQuery,
            'category' => $wantedCat,
            'categories' => $categories,
            'matched' => $matched,
            'count' => $count,
        ];
    }

    /**
     * Badges, newest first: all of them (with #1299 search & category filter on
     * /players/<name>/achievements/), or the newest $limit on the profile overview
     * with a link to the rest. The art is Tiny Speck's (assets/badges, CC0).
     */
    public static function badgesSection(array $who, ?int $limit, string $query = '', string $category = ''): string
    {
        $all = $who['badges'];
        $shown = $limit === null ? $all : array_slice($all, 0, $limit);
        $total = count($all);
        $out = "    <section class=\"profile-section\" aria-labelledby=\"profile-badges\">\n"
            . self::sectionHead('profile-badges', $limit === null ? 'Badges earned' : 'Badges', $total, $limit, $who['base'] . 'achievements/', 'badge', 'badges');
        if ($all === []) {
            return $out . "      <p class=\"profile-empty\">No badges yet.</p>\n    </section>\n";
        }
        $filter = $limit === null ? self::badgeFilter($all, $query, $category) : null;
        $filtered = $filter !== null && ($filter['query'] !== '' || $filter['category'] !== '');
        if ($filter !== null) {
            $action = $who['base'] . 'achievements/';
            $options = '<option value="">All categories (' . number_format($total) . ')</option>';
            foreach ($filter['categories'] as $c) {
                $sel = $c['key'] === $filter['category'] ? ' selected' : '';
                $options .= '<option value="' . Html::attr($c['key']) . "\"{$sel}>" . Html::esc($c['label']) . ' (' . number_format($c['count']) . ')</option>';
            }
            $out .= '      <form class="profile-badge-tools" method="get" action="' . Html::attr($action) . '" data-profile-badges-tools="">'
                . '<label class="profile-badge-search"><span class="visually-hidden">Search earned badges</span>'
                . '<input type="search" name="q" value="' . Html::attr($filter['query']) . '" placeholder="Search earned badges..." autocomplete="off" /></label>'
                . '<label class="profile-badge-cat"><span>Category</span><select name="cat">' . $options . '</select></label>'
                . '<button type="submit" class="profile-badge-apply">Show</button>'
                . "</form>\n"
                . '      <p class="profile-badge-status" data-profile-badges-status="" aria-live="polite"' . ($filtered ? '' : ' hidden') . '>'
                . ($filtered ? 'Showing ' . number_format($filter['count']) . ' of ' . number_format($total) . ($total === 1 ? ' badge' : ' badges') : '')
                . "</p>\n";
        }
        $out .= '      <ul class="profile-badges"' . ($filter !== null ? ' data-profile-badges-list=""' : '') . '>';
        foreach ($shown as $i => $row) {
            $badge = (string) $row[0];
            $label = (string) $row[1];
            $desc = (string) $row[2];
            $cat = (string) ($row[3] ?? '');
            $attrs = ' title="' . Html::attr($desc) . '"';
            $tag = '';
            if ($filter !== null) {
                $catKey = self::badgeCategoryKey($cat);
                $catLabel = self::badgeCategoryLabel($cat);
                $searchBlob = strtolower(trim($label . ' ' . $desc . ' ' . $catLabel));
                $attrs .= ' data-badge-cat="' . Html::attr($catKey) . '" data-badge-search="' . Html::attr($searchBlob) . '"';
                if (!($filter['matched'][$i] ?? true)) {
                    $attrs .= ' hidden';
                }
                $tag = '<span class="profile-badge-tag">' . Html::esc($catLabel) . '</span>';
            }
            $out .= "\n        <li{$attrs}>" . '<img src="/assets/badges/' . Html::attr($badge) . '.webp" width="72" height="72" alt="" loading="lazy" decoding="async" /><span>' . Html::esc($label) . '</span>'
                . ($limit === null && $desc !== '' ? '<small class="profile-badge-desc">' . Html::esc($desc) . '</small>' : '')
                . $tag . '</li>';
        }
        $out .= "\n      </ul>\n";
        if ($filter !== null) {
            $resetHref = $who['base'] . 'achievements/';
            $out .= '      <p class="profile-empty profile-badge-empty" data-profile-badges-empty=""' . ($filter['count'] > 0 ? ' hidden' : '') . '>'
                . 'No badges match those filters. <a href="' . Html::attr($resetHref) . '" data-profile-badges-reset="">Show all badges</a>'
                . "</p>\n";
        }
        return $out . "    </section>\n";
    }

    /** I1148: the Skills page: every skill in its group (SkillTable), and what the player is learning on their own page. */
    private function skillTable(array $who): string
    {
        $catalog = $this->skillCatalog();
        return SkillTable::section($catalog, $who['facts']['skills'], $who['own'] ? $who['facts']['learning'] : null, fn (array $ids): array => self::skillRows($ids, $catalog, $this->root->dir));
    }

    /** The profile's newest skills, with a link to all of them (skillTable). */
    private static function skillsSection(array $who, int $limit): string
    {
        $all = $who['skills'];
        $shown = array_slice($all, 0, $limit);
        $out = "    <section class=\"profile-section\" aria-labelledby=\"profile-skills\">\n"
            . self::sectionHead('profile-skills', 'Skills', count($all), $limit, $who['base'] . 'skills/', 'skill', 'skills');
        if ($all === []) {
            return $out . "      <p class=\"profile-empty\">No skills learned yet.</p>\n    </section>\n";
        }
        $out .= '      <ul class="profile-skills">';
        foreach ($shown as [, $title, $art]) {
            // The card art is 230x310 with the picture near its middle; .profile-skill-art shows that middle.
            $out .= "\n        <li><span class=\"profile-skill-art\"><img src=\"" . Html::attr($art) . '" width="128" height="172" alt="" loading="lazy" decoding="async" /></span><span>' . Html::esc($title) . '</span></li>';
        }
        return $out . "\n      </ul>\n    </section>\n";
    }

    /**
     * Buddies who are public (a character at the listed level or above),
     * newest added first: some on the profile ($page 0), a page of them on
     * /buddies/. Someone who ignores this player, or whom they ignore, is
     * left out, as Buddies leaves them out of every list.
     */
    private function buddiesSection(array $who, int $page): string
    {
        $total = $who['buddyCount'];
        $limit = $page === 0 ? self::BUDDIES_SHOWN : self::PER_PAGE;
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = $page === 0 ? 1 : min($page, $pages);
        $rows = $total === 0 ? [] : $this->buddies($who['id'], $limit, ($page - 1) * $limit)['rows'];
        $out = "    <section class=\"profile-section\" aria-labelledby=\"profile-buddies\">\n"
            . self::sectionHead('profile-buddies', 'Buddies', $total, $limit === self::PER_PAGE ? null : $limit, $who['base'] . 'buddies/', 'buddy', 'buddies');
        if ($rows === []) {
            return $out . '      <p class="profile-empty">No buddies on the Players page yet.' . "</p>\n    </section>\n";
        }
        $slugs = Profiles::slugs($this->minn->db);
        $tiles = '';
        foreach ($rows as $row) {
            $tiles .= self::tile((int) $row['buddy_id'], (string) $row['name'], $row['avatar_at'] ?? null, $slugs, '        ');
        }
        $base = $who['base'] . 'buddies/';
        $pager = static fn (string $where): string => $limit !== self::PER_PAGE ? '' : PageButtons::html($page, $pages, static fn (int $n): string => $base . ($n > 1 ? "?page={$n}" : ''), $where);
        return $out . $pager('top') . "      <ul class=\"players-grid\">{$tiles}\n      </ul>\n" . $pager('bottom') . "    </section>\n";
    }

    /** A section's heading, with how many there are and, when only some show, the way to all of them. */
    private static function sectionHead(string $id, string $title, int $total, ?int $limit, string $all, string $one, string $many): string
    {
        $more = $limit !== null && $total > $limit
            ? ' <a class="profile-more" href="' . Html::attr($all) . '">See all ' . number_format($total) . " {$many}</a>"
            : ($limit === null && $total > 0 ? ' <span class="profile-count">' . number_format($total) . ' ' . ($total === 1 ? $one : $many) . '</span>' : '');
        return "      <div class=\"profile-section-head\"><h2 id=\"{$id}\">{$title}</h2>{$more}</div>\n";
    }

    /**
     * A picture the game uploaded, as its stored type (the avatar's two PNGs; the home's WebP, JPEG
     * or PNG, and its phone copy home-small); versioned URLs are kept for IMAGE_KEEP (an hour, ours;
     * it was a year and immutable), so a suspended player's pictures leave caches soon after the ban:
     * from then on they answer 404, kept MISS_KEEP. The path has no
     * .png: Kinsta's nginx answers any missing .png file itself, so PHP never saw those (2026-10-29).
     */
    #[Route(Method::Get, '/players/{id:\d+}/{kind:avatar|tile|home|home-small|tower-image}', policy: new Policy(Access::Public))]
    public function image(Request $request, string $id, string $kind): Response
    {
        [$column, $at, $typeColumn] = self::KINDS[$kind] ?? throw new RouteMiss();
        $db = $this->minn->db;
        $type = $typeColumn === null ? "'image/png'" : $typeColumn;
        $row = $db->row("SELECT {$column} AS bytes, {$at} AS at, {$type} AS type FROM " . $db->table(Profiles::TABLE) . ' WHERE user_id = ?', [(int) $id]);
        if (!is_string($row['bytes'] ?? null) || $row['bytes'] === '' || !is_string($row['at'] ?? null)) {
            throw new RouteMiss();
        }
        // Only a type HomePicture keeps is ever sent (nosniff below holds the browser to it).
        $contentType = in_array($row['type'] ?? null, HomePicture::TYPES, true) ? $row['type'] : 'image/png';
        // An unlisted character's pictures are its owner's alone, so a new account can't host images here.
        // Read the stored level integer directly (with JSON fallback only for unmigrated rows) rather than
        // decoding the full save JSON on every tile request.
        $level = (int) ($db->value('SELECT ' . Profiles::storedLevelSql('s') . ' FROM ' . $db->table(MultiplayerSave::TABLE) . ' s WHERE s.user_id = ?', [(int) $id]) ?? 0);
        $listed = $level >= Profiles::LISTED_LEVEL;
        if (!$listed && $this->minn->reader->userId !== (int) $id) {
            throw new RouteMiss();
        }
        if ($listed && AdminConsole::banned($db, (int) $id) !== null) {
            Profiles::purgeStatic((int) $id);
        }
        if (AdminConsole::banned($db, (int) $id) !== null) {
            return new Response(404, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'public, max-age=' . self::MISS_KEEP, 'X-Content-Type-Options' => 'nosniff'], 'Not found');
        }
        $stamp = Profiles::stamp($row['at']);
        if ($listed && in_array($kind, Profiles::STATIC_KINDS, true)) {
            Profiles::ensureStatic((int) $id, $kind, $stamp, $row['bytes']);
        }
        $etag = "\"{$kind}-{$stamp}\"";
        $headers = [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => !$listed ? 'private, no-store' : ($request->query('v') === $stamp ? 'public, max-age=' . self::IMAGE_KEEP : 'public, max-age=900, stale-while-revalidate=3600'),
            'ETag' => $etag,
        ];
        if (trim((string) $request->header('if-none-match')) === $etag) {
            return new Response(304, $headers);
        }
        return new Response(200, $headers + ['Content-Length' => (string) strlen($row['bytes'])], $row['bytes']);
    }

    /**
     * The character a path names, with the path that is theirs: [id, slug],
     * or null.
     *
     * @return array{0: int, 1: string}|null
     */
    private function find(string $slug): ?array
    {
        return self::owner($this->minn->db, $slug);
    }

    /**
     * The character a profile path names, with the path that is theirs now: [id, slug], or null (find(),
     * and the game's Snap cards in chat, SnapCards, which follow a Snap's link the way its page does).
     *
     * `slugs`: Profiles::slugs, when the caller has it already (several paths in one request).
     *
     * @param array<int, string>|null $slugs
     * @return array{0: int, 1: string}|null
     */
    public static function owner(\Minn\Db $db, string $slug, ?array $slugs = null): ?array
    {
        $slugs ??= Profiles::slugs($db);
        $id = array_search($slug, $slugs, true);
        if ($id !== false) {
            return [(int) $id, $slug];
        }
        // bo-peep.57 for a character whose name is the first owner's: theirs only if the id is theirs.
        if (preg_match('/^(.+)\.(\d+)$/', $slug, $m) === 1 && isset($slugs[(int) $m[2]]) && str_starts_with($slugs[(int) $m[2]], $m[1])) {
            return [(int) $m[2], $slugs[(int) $m[2]]];
        }
        // A character an administrator renamed (AdminConsole::rename): its old address finds it, and the
        // caller answers a 301 to the new one. A path someone holds now (above) always wins.
        return self::renamed($db, $slug, $slugs);
    }

    /**
     * The character a renamed path belonged to, with its path now: [id, slug], or null.
     *
     * @param array<int, string> $slugs
     * @return array{0: int, 1: string}|null
     */
    public static function renamed(\Minn\Db $db, string $slug, array $slugs): ?array
    {
        $id = $db->value('SELECT user_id FROM ' . $db->table(AdminConsole::RENAMES) . ' WHERE old_slug = ? ORDER BY id DESC LIMIT 1', [$slug]);
        return $id !== null && isset($slugs[(int) $id]) ? [(int) $id, $slugs[(int) $id]] : null;
    }

    /**
     * Badges by id as [id, name, description, category], the ones the game knows
     * (assets/content/achievements.json from the build), in the order given.
     *
     * @param list<string> $ids
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private function badges(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $all = Json::file($this->root->dir . '/assets/content/achievements.json', or: []);
        $out = [];
        foreach ($ids as $id) {
            $def = is_array($all) ? ($all[$id] ?? null) : null;
            if (is_array($def) && is_string($def['name'] ?? null)) {
                $out[] = [
                    $id,
                    $def['name'],
                    is_string($def['desc'] ?? null) ? $def['desc'] : '',
                    is_string($def['category'] ?? null) ? trim($def['category']) : '',
                ];
            }
        }
        return $out;
    }

    /**
     * The character's public buddies, newest added first: how many, and a
     * page of them as user id, name and when their pictures were saved.
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    private function buddies(int $id, int $limit, int $offset): array
    {
        $db = $this->minn->db;
        $buddies = $db->table(Buddies::TABLE);
        $ignores = $db->table(Buddies::IGNORES);
        MultiplayerSave::fillLevels($db);
        $from = "FROM {$buddies} b JOIN " . $db->table(Characters::TABLE) . ' c ON c.user_id = b.buddy_id JOIN ' . $db->table('users') . ' u ON u.ID = b.buddy_id'
            . ' JOIN ' . $db->table(MultiplayerSave::TABLE) . ' s ON s.user_id = b.buddy_id AND s.level >= ' . Profiles::LISTED_LEVEL;
        $where = "WHERE b.user_id = ? AND b.buddy_id <> b.user_id AND NOT EXISTS (SELECT 1 FROM {$ignores} i WHERE (i.user_id = b.buddy_id AND i.ignored_id = b.user_id) OR (i.user_id = b.user_id AND i.ignored_id = b.buddy_id))";
        $total = (int) $db->value("SELECT COUNT(*) {$from} {$where}", [$id]);
        if ($limit < 1 || $total === 0) {
            return ['total' => $total, 'rows' => []];
        }
        $rows = $db->rows("SELECT b.buddy_id, c.name, p.avatar_at {$from} LEFT JOIN " . $db->table(Profiles::TABLE) . " p ON p.user_id = b.buddy_id {$where} ORDER BY b.added_at DESC, b.buddy_id DESC LIMIT ? OFFSET ?", [$id, $limit, $offset]);
        return ['total' => $total, 'rows' => $rows];
    }

    /** The game's skills (assets/content/skills.json from the build), by class id. */
    private function skillCatalog(): array
    {
        $all = Json::file($this->root->dir . '/assets/content/skills.json', or: []);
        return is_array($all) ? $all : [];
    }

    /**
     * Learned skills as [id, title, picture], in the order given, the ones
     * the game knows. The title is the original client's (js/skill-tree.js
     * skillTitle): the name, and the rank in Roman numerals when the skill
     * has ranks. The picture is the one the game shows for a skill
     * (js/familiar.js skillArtFor): Tiny Speck's imagination card art for
     * its family (CC0, assets/imagination/cards), else the brain.
     *
     * @param list<string> $ids
     * @param array<string, mixed> $catalog
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function skillRows(array $ids, array $catalog, string $dir): array
    {
        // Nudgery II (Fine Touch) and III (Steward) are the game's own (js/nudgery.js NUDGERY_2_SKILL and
        // NUDGERY_3_SKILL, added by withNudgery), not in skills.json; as there, they are the second and third
        // ranks of Nudgery, so Nudgery I is titled with its rank too.
        foreach ([2, 3] as $rank) {
            if (!is_array($catalog["nudgery_{$rank}"] ?? null)) {
                $catalog["nudgery_{$rank}"] = ['name' => 'Nudgery', 'level' => $rank];
            }
        }
        $ranks = [];
        foreach ($catalog as $def) {
            if (is_array($def) && is_string($def['name'] ?? null)) {
                $ranks[$def['name']] = ($ranks[$def['name']] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($ids as $id) {
            $def = $catalog[$id] ?? null;
            // Better Learning I-V is the game's own (js/better-learning.js BETTER_LEARNING_SKILLS), not in skills.json.
            if (!is_array($def) && preg_match('/^betterlearning_([1-5])$/', $id, $m) === 1) {
                $def = ['name' => 'Better Learning', 'level' => (int) $m[1]];
                $ranks['Better Learning'] = 5;
            }
            if (!is_array($def) || !is_string($def['name'] ?? null) || $def['name'] === '') {
                continue;
            }
            $level = (int) ($def['level'] ?? 0);
            $title = ($ranks[$def['name']] ?? 1) > 1 && $level > 0 ? $def['name'] . ' ' . self::roman($level) : $def['name'];
            $family = str_replace('_', '', (string) preg_replace('/_\d+$/', '', $id));
            $art = is_file("{$dir}/assets/imagination/cards/art_skill_{$family}.svg") ? "art_skill_{$family}" : 'art_brain';
            $out[] = [$id, $title, "/assets/imagination/cards/{$art}.svg"];
        }
        return $out;
    }

    /** js/skill-tree.js romanRank. */
    private static function roman(int $n): string
    {
        return ['', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X'][$n] ?? (string) $n;
    }

    /** One character in a grid: their tile picture (or the silhouette) and name, linking their profile. */
    private static function tile(int $id, string $name, mixed $at, array $slugs, string $indent): string
    {
        if (!isset($slugs[$id])) {
            return '';
        }
        $at = is_string($at) && $at !== '' ? $at : null;
        $face = $at === null
            ? self::ghost('player-tile-art')
            : '<img class="player-tile-art" src="' . Html::attr(Profiles::imageUrl($id, 'tile', $at)) . '" width="100" height="144" alt="" loading="lazy" decoding="async" />';
        return "\n{$indent}<li><a class=\"player-tile\" href=\"/players/" . Html::attr($slugs[$id]) . "/\">{$face}<span class=\"player-tile-name\">" . Html::esc($name) . '</span></a></li>';
    }

    /** Our own plain silhouette for a character with no picture yet (not Tiny Speck art). */
    public static function ghost(string $class): string
    {
        return '<svg class="' . $class . ' player-ghost" viewBox="0 0 100 144" width="100" height="144" role="img" aria-label="No picture yet">'
            . '<g fill="currentColor"><ellipse cx="50" cy="46" rx="29" ry="31"/><path d="M29 84c13-7 29-7 42 0l5 34H24z"/>'
            . '<rect x="33" y="114" width="12" height="24" rx="6"/><rect x="55" y="114" width="12" height="24" rx="6"/></g></svg>';
    }

    private static function query(Request $request): string
    {
        return $request->query === [] ? '' : '?' . http_build_query($request->query);
    }

    /** A whole page in the site's look: the head the themed pages carry, the header menu, the footer. */
    private function page(string $title, string $description, string $body, string $scripts = '', string $head = ''): Response
    {
        $path = $this->minn->request->path;
        $footer = (string) preg_replace('/<!--.*?-->\s*/s', '', (string) @file_get_contents(dirname(__DIR__) . '/parts/footer.html'));
        $html = "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . '<title>' . Html::esc($title) . " &#8211; Groddle Afternoon</title>\n"
            . '<meta name="description" content="' . Html::attr($description) . "\" />\n"
            . Extension::head()
            . $head
            . "</head>\n<body class=\"notes players-page\">\n"
            . SiteNav::nav(SiteNav::links($this->minn, 0), $path, SiteNav::badges($this->minn)) . "\n"
            . $body . "\n"
            . trim($footer) . "\n" . $scripts . "</body>\n</html>\n";
        $html = SocialTags::insert($html, (string) ($this->minn->site->option('home') ?? ''), $path);
        // A signed-in reader's page can carry their nonce (the buddy button): theirs alone.
        return Response::html($this->minn->frontBar($html))->withHeader('Cache-Control', $this->minn->reader->userId > 0 ? 'private, no-cache' : 'no-cache');
    }
}
