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
use Minn\Http\RouteMiss;

/**
 * /maps/make/, the players' map maker (community maps phase A; PlayerMaps holds the maps). For a
 * player PlayerMaps lets in, it is the level builder's editor shell (AdminBuilderPage::shell) in
 * mode player: the editor reads data-builder-mode="player" and talks to groddle/v1/maps/ only.
 * ?draft=<id> is the editor's to read. Otherwise a plain page says why:
 *
 * - groddle_maps_enabled off: no page at all (a 404, like /console/builder/ with the builder off);
 * - signed out: sign in, or make a player (the game's gate, CommunityPages::signInLinks);
 * - signed in but not let in yet (PlayerMaps::letIn: not an administrator, not on
 *   groddle_maps_testers and no report credited with points; or no character): PlayerMaps::NOT_ALLOWED,
 *   which says how to get in; suspended: that the account is suspended.
 *
 * Every answer is no-store and noindex: the page differs by who is reading.
 *
 * /maps/, "Community maps" (plan section 3.1, the start of phase B's public section): the maps a
 * player may play, as cards drawn here so the page reads without JavaScript. Behind the same gate as
 * the maker; while phase A it lists the maps shared with testers (BuilderStore::sharedMaps, the rows
 * GET maps/shared answers) to signed-in testers only, and says why to everyone else. Each card: the
 * map's picture (its `thumb` when there is one; phase A stores none, so a picture drawn from its
 * first street's sky and its title), title, "by <author>" (their profile linked when it is public),
 * "Based on <street>" for a fork, streets, last updated, its up-votes (shown, inert until voting
 * opens in phase B: up only, after playing, never your own) and Play: "Play as <character>"
 * (/play/?mapdraft=<id>&as=online, scratchpad maps-visit.md) and "Fresh character". Tabs New and
 * Top (Top waits for votes). The header points at the maker and the agents' readme (/maps/agents/).
 */
final readonly class MapsPages
{
    public const PATH = '/maps/make/';
    public const LIST_PATH = '/maps/';
    public const LIST_TITLE = 'Community maps';
    public const AGENTS_PATH = '/maps/agents/';
    /** The listing's own stylesheet (the theme's file, keyed by its content). */
    public const STYLESHEET = '/wp-content/themes/groddle/maps/maps.css';
    public const LIST_COPY = [
        'kicker' => 'Made by players',
        'lead' => 'Streets that players build with the map maker. Play any map in solo, as your own character or a fresh one. Nothing you do on a map is saved.',
        'testers' => 'Only testers can see this page for now. These are the maps testers have shared with each other.',
        'signedOut' => 'Community maps are open to players whose reports have helped the game. Sign in to see them.',
        'notAllowed' => PlayerMaps::NOT_ALLOWED,
        'empty' => 'No maps shared yet. Make one in the map maker and share it with the testers.',
        'make' => 'Make a map',
        'agents' => 'Building with an AI agent? Read the agents\' guide',
        'soon' => 'coming soon',
        'cc0' => 'Every map here is dedicated to the public domain (CC0), with its maker credited on its card.',
        'votes' => 'Voting opens when maps go public: one up-vote each, after you play a map, never on your own.',
        'top' => 'Top opens once maps can be voted on.',
        'fresh' => 'Fresh character',
        'noPicture' => 'No picture yet',
    ];
    /** The sorts: New is the only one with an order until votes exist. */
    public const SORTS = ['new' => 'New', 'top' => 'Top'];
    public const TITLE = 'Map maker';
    public const COPY = [
        'signedOut' => 'Sign in to make your own maps for Groddle Afternoon.',
        'notAllowed' => PlayerMaps::NOT_ALLOWED,
        'suspended' => 'This account is suspended.',
        'noscript' => 'The map maker needs JavaScript.',
    ];

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/maps/make', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RouteMiss();
        }
        return Response::redirect(self::PATH, 301);
    }

    #[Route(Method::Get, '/maps', policy: new Policy(Access::Public))]
    public function bareList(Request $request): Response
    {
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RouteMiss();
        }
        return Response::redirect(self::LIST_PATH, 301);
    }

    #[Route(Method::Get, self::LIST_PATH, policy: new Policy(Access::Public))]
    public function listing(Request $request): Response
    {
        [$status, $user] = PlayerMaps::access($this->minn);
        if ($status === 'disabled') {
            throw new RouteMiss();
        }
        $now = time();
        $note = match ($status) {
            'allowed' => '',
            'signed_out' => '<p class="maps-note" data-maps-note>' . Html::esc(self::LIST_COPY['signedOut']) . '</p>' . CommunityPages::signInLinks(),
            'suspended' => '<p class="maps-note" data-maps-note>' . Html::esc(self::COPY['suspended']) . '</p>',
            default => '<p class="maps-note" data-maps-note>' . Html::esc(self::LIST_COPY['notAllowed']) . '</p>',
        };
        $maps = $status === 'allowed' ? $this->sharedCards() : [];
        $as = $status === 'allowed' ? PlayerMaps::nameOf($this->minn, $user) : '';
        $body = self::listBody($maps, ['as' => $as, 'me' => $user, 'now' => $now, 'note' => $note, 'testers' => $status === 'allowed', 'agents' => MapsAgentsPage::available($this->minn)]);
        return $this->listPage($body);
    }

    #[Route(Method::Get, self::PATH, policy: new Policy(Access::Public))]
    public function page(Request $request): Response
    {
        [$status] = PlayerMaps::access($this->minn);
        $html = match ($status) {
            'disabled' => throw new RouteMiss(),
            'allowed' => AdminBuilderPage::shell($this->minn, self::PATH, 'player', self::TITLE, self::COPY['noscript'], '<p><a href="/play/">Back to the game</a></p>'),
            'signed_out' => $this->note(self::COPY['signedOut'], CommunityPages::signInLinks()),
            'suspended' => $this->note(self::COPY['suspended'], ''),
            default => $this->note(self::COPY['notAllowed'], '<p><a href="/play/">Back to the game</a></p>'),
        };
        return Response::html($this->minn->frontBar($html))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /**
     * The maps shared with testers as cards' data, newest first: GET maps/shared's rows (owners the
     * gate allows), with each street count, the first street's sky and the author's profile slug
     * when their profile is public (level Profiles::LISTED_LEVEL or more).
     *
     * @return list<array<string, mixed>>
     */
    private function sharedCards(): array
    {
        $db = $this->minn->db;
        $rows = (new BuilderStore($db))->sharedMaps(PlayerMaps::MAX_SHARED);
        $owners = [];
        foreach ($rows as $r) {
            $owners[$r['owner']] ??= PlayerMaps::allowedUser($this->minn, $r['owner']) === 'allowed';
        }
        $ids = array_keys(array_filter($owners));
        $names = (new Characters($db))->namesOf($ids);
        $listed = [];
        if ($ids !== []) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            foreach ($db->rows('SELECT user_id, level FROM ' . $db->table(MultiplayerSave::TABLE) . " WHERE user_id IN ({$marks})", $ids) as $l) {
                if ((int) $l['level'] >= Profiles::LISTED_LEVEL) {
                    $listed[(int) $l['user_id']] = true;
                }
            }
        }
        $slugs = $listed === [] ? [] : Profiles::slugs($db);
        $out = [];
        foreach ($rows as $r) {
            $owner = (int) $r['owner'];
            if (!$owners[$owner]) {
                continue;
            }
            $out[] = [
                'id' => $r['id'],
                'title' => $r['title'],
                'author' => ['id' => $owner, 'name' => $names[$owner] ?? '', 'slug' => isset($listed[$owner]) ? ($slugs[$owner] ?? null) : null],
                'basedOn' => $r['basedOn'],
                'streets' => count($r['streets']),
                'updatedAt' => $r['updatedAt'],
                'sky' => $r['sky'] ?? null,
                'thumb' => null,
                'votes' => 0,
            ];
        }
        return $out;
    }

    /**
     * PURE: the listing's masthead and main: the header (what Community maps are, the maker, the
     * agents' guide), then $o['note'] (why a reader sees no maps) or the tabs and cards.
     * $o: as (the reader's character name, '' for none), me (their user id), now, note (HTML),
     * testers (phase A: say only testers see it), agents (the agents' readme is served: no "coming soon").
     *
     * @param list<array<string, mixed>> $maps
     * @param array{as?: string, me?: int, now?: int, note?: string, testers?: bool, sort?: string, agents?: bool} $o
     */
    public static function listBody(array $maps, array $o = []): string
    {
        $c = self::LIST_COPY;
        $now = (int) ($o['now'] ?? time());
        $note = (string) ($o['note'] ?? '');
        $sort = 'new';
        $tabs = '';
        foreach (self::SORTS as $key => $label) {
            $tabs .= $key === $sort
                ? '<span class="maps-tab" aria-current="true">' . $label . '</span>'
                // Top has no order until votes exist: shown so the page's shape is known, not a link yet.
                : '<span class="maps-tab" aria-disabled="true" title="' . Html::attr($c['top']) . '">' . $label . '<span class="maps-sr"> (' . Html::esc($c['top']) . ')</span></span>';
        }
        $head = '<header class="masthead note-head maps-head">' . "\n  <div class=\"wrap\">\n"
            . '    <p class="kicker">' . Html::esc($c['kicker']) . "</p>\n"
            . '    <h1>' . Html::esc(self::LIST_TITLE) . "</h1>\n"
            . '    <p class="lead">' . Html::esc($c['lead']) . "</p>\n"
            . '    <p class="maps-links"><a class="maps-make" href="' . self::PATH . '">' . Html::esc($c['make']) . '</a>'
            . '<span class="maps-agents-line"><a class="maps-agents" href="' . self::AGENTS_PATH . '">' . Html::esc($c['agents']) . '</a>' . (empty($o['agents']) ? ' <span class="maps-soon">(' . Html::esc($c['soon']) . ')</span>' : '') . "</span></p>\n"
            . "  </div>\n</header>\n";
        $main = "<main class=\"band maps\">\n  <div class=\"wrap\">\n";
        if ($note !== '') {
            return $head . $main . '    ' . $note . "\n  </div>\n</main>";
        }
        if (!empty($o['testers'])) {
            $main .= '    <p class="maps-testers">' . Html::esc($c['testers']) . "</p>\n";
        }
        $count = count($maps) === 1 ? '1 map' : number_format(count($maps)) . ' maps';
        $main .= '    <div class="maps-bar"><nav class="maps-tabs" aria-label="Sort maps">' . $tabs . '</nav><p class="maps-count">' . $count . "</p></div>\n";
        if ($maps === []) {
            $main .= '    <p class="maps-empty">' . Html::esc($c['empty']) . "</p>\n";
        } else {
            $items = '';
            foreach ($maps as $m) {
                $items .= self::card($m, (string) ($o['as'] ?? ''), (int) ($o['me'] ?? 0), $now);
            }
            $main .= "    <ul class=\"maps-grid\">{$items}\n    </ul>\n";
        }
        $main .= '    <p class="maps-foot">' . Html::esc($c['cc0']) . ' ' . Html::esc($c['votes']) . "</p>\n";
        return $head . $main . "  </div>\n</main>";
    }

    /**
     * PURE: one map's card. $m: id, title, author {id, name, slug?}, basedOn {name}|null, streets
     * (a count or the list), updatedAt (ISO), sky {top, bottom}|null, thumb (a picture's address)|null,
     * votes, sample (a made-up card in a preview: a "Sample" chip). $as: the reader's character
     * name ('' plays a fresh character only); $me: the reader's user id.
     *
     * @param array<string, mixed> $m
     */
    public static function card(array $m, string $as, int $me, int $now): string
    {
        $c = self::LIST_COPY;
        $id = (string) $m['id'];
        $title = trim((string) ($m['title'] ?? '')) !== '' ? (string) $m['title'] : 'A map';
        $hid = 'map-' . preg_replace('/[^a-z0-9-]/', '', $id);
        $author = is_array($m['author'] ?? null) ? $m['author'] : [];
        $name = trim((string) ($author['name'] ?? '')) !== '' ? (string) $author['name'] : 'a tester';
        $slug = is_string($author['slug'] ?? null) && $author['slug'] !== '' ? $author['slug'] : null;
        $mine = $me > 0 && (int) ($author['id'] ?? 0) === $me;
        $by = $slug !== null ? '<a href="/players/' . Html::attr($slug) . '/">' . Html::esc($name) . '</a>' : Html::esc($name);
        $based = is_array($m['basedOn'] ?? null) && trim((string) ($m['basedOn']['name'] ?? '')) !== '' ? (string) $m['basedOn']['name'] : '';
        $n = is_array($m['streets'] ?? null) ? count($m['streets']) : (int) ($m['streets'] ?? 0);
        $at = is_string($m['updatedAt'] ?? null) ? strtotime($m['updatedAt']) : false;
        $votes = max(0, (int) ($m['votes'] ?? 0));
        $facts = [];
        if ($n > 0) {
            $facts[] = $n === 1 ? '1 street' : $n . ' streets';
        }
        if ($at !== false) {
            $facts[] = 'Updated ' . CommunityPages::time($at, $now);
        }
        $play = '/play/?mapdraft=' . rawurlencode($id);
        $buttons = ($as !== '' ? '<a class="map-play-as" href="' . Html::attr($play . '&as=online') . '" data-map-play="online">Play as ' . Html::esc($as) . '</a>' : '')
            . '<a class="' . ($as !== '' ? 'map-play-fresh' : 'map-play-as') . '" href="' . Html::attr($play) . '" data-map-play="fresh">' . Html::esc($as !== '' ? $c['fresh'] : 'Play') . '</a>';
        $voteWhy = $mine ? 'You can\'t vote on your own map.' : $c['votes'];
        $voteWords = $votes === 1 ? '1 up-vote' : number_format($votes) . ' up-votes';
        return "\n      <li class=\"map-card\"><article class=\"map-card-in\" aria-labelledby=\"{$hid}\">"
            . self::picture($m, $title)
            . '<div class="map-body">'
            . '<h2 class="map-title" id="' . $hid . '">' . Html::esc($title) . (!empty($m['sample']) ? ' <span class="map-chip">Sample</span>' : '') . '</h2>'
            . '<p class="map-by">by ' . $by . ($mine ? ' <span class="map-you">(you)</span>' : '') . '</p>'
            . ($based !== '' ? '<p class="map-based">Based on <span>' . Html::esc($based) . '</span></p>' : '')
            . '<div class="map-meta"><p class="map-facts">' . implode('<span aria-hidden="true"> · </span>', $facts) . '</p>'
            . '<span class="map-votes" aria-disabled="true" title="' . Html::attr($voteWhy) . '">' . self::ICON_UP . '<span aria-hidden="true">' . number_format($votes) . '</span><span class="maps-sr">' . $voteWords . '. ' . Html::esc($voteWhy) . '</span></span></div>'
            . '<div class="map-play">' . $buttons . '</div>'
            . '</div></article></li>';
    }

    /**
     * PURE: a card's picture: its thumbnail when it has one (640 x 272, plan 3.4), else one drawn
     * here: its sky's two colours, two rows of hills shaped by its id, and its title.
     *
     * @param array<string, mixed> $m
     */
    public static function picture(array $m, string $title): string
    {
        $thumb = is_string($m['thumb'] ?? null) && $m['thumb'] !== '' ? $m['thumb'] : null;
        if ($thumb !== null) {
            return '<div class="map-pic"><img src="' . Html::attr($thumb) . '" width="640" height="272" alt="" loading="lazy" decoding="async" /></div>';
        }
        $hex = static fn (mixed $v): ?string => is_string($v) && preg_match('/^#?([0-9a-f]{6})$/i', $v, $mm) === 1 ? '#' . strtolower($mm[1]) : null;
        $sky = is_array($m['sky'] ?? null) ? $m['sky'] : [];
        $top = $hex($sky['top'] ?? null);
        $bottom = $hex($sky['bottom'] ?? null);
        $style = $top !== null && $bottom !== null ? ' style="--map-sky-top:' . $top . ';--map-sky-bottom:' . $bottom . '"' : '';
        // A pale sky (most of the meadows) takes a dark title, so it stays readable.
        $light = $top !== null && $bottom !== null && (self::lightness($top) + self::lightness($bottom)) / 2 > 0.62;
        $seed = crc32((string) ($m['id'] ?? $title));
        return '<div class="map-pic map-pic-drawn' . ($light ? ' map-pic-light' : '') . '"' . $style . ' role="img" aria-label="' . Html::attr(self::LIST_COPY['noPicture']) . '">'
            . '<svg class="map-hills" viewBox="0 0 640 272" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
            . '<path class="map-hills-far" d="' . self::hills($seed, 150, 46) . '"/>'
            . '<path class="map-hills-near" d="' . self::hills($seed >> 7, 196, 34) . '"/></svg>'
            . '<span class="map-pic-title" aria-hidden="true">' . Html::esc($title) . '</span></div>';
    }

    /** PURE: a #rrggbb colour's relative lightness, 0 (black) to 1 (white). */
    public static function lightness(string $hex): float
    {
        [$r, $g, $b] = array_map(static fn (string $h): float => hexdec($h) / 255, str_split(ltrim($hex, '#'), 2));
        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** PURE: a row of soft hills across the 640 x 272 picture, around height $base, from $seed. */
    public static function hills(int $seed, int $base, int $rise): string
    {
        $points = [];
        for ($i = 0; $i <= 5; $i++) {
            $points[] = [$i * 128, $base - (($seed >> ($i * 3)) & 7) * $rise / 7];
        }
        $d = 'M0 272L0 ' . round($points[0][1]);
        for ($i = 1; $i < count($points); $i++) {
            [$x0, $y0] = $points[$i - 1];
            [$x1, $y1] = $points[$i];
            $mid = ($x0 + $x1) / 2;
            $d .= 'C' . round($mid) . ' ' . round($y0) . ' ' . round($mid) . ' ' . round($y1) . ' ' . round($x1) . ' ' . round($y1);
        }
        return $d . 'L640 272Z';
    }

    private const ICON_UP = '<svg class="map-votes-icon" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M8 3.2 13.4 10H9.8v3.4H6.2V10H2.6z" fill="currentColor"/></svg>';

    /** The listing in the site's look (PlayerPages' frame: header, the page, the footer). */
    private function listPage(string $body): Response
    {
        $path = self::LIST_PATH;
        $footer = (string) preg_replace('/<!--.*?-->\s*/s', '', (string) @file_get_contents(dirname(__DIR__) . '/parts/footer.html'));
        $html = self::listDocument(
            SiteNav::nav(SiteNav::links($this->minn, 0), $path, SiteNav::badges($this->minn)),
            $body,
            trim($footer),
            Extension::head() . '<link rel="stylesheet" href="' . Html::attr(Extension::keyed(self::STYLESHEET)) . "\" />\n"
        );
        return Response::html($this->minn->frontBar($html))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** PURE: the whole listing document around its parts (a static preview draws it too). */
    public static function listDocument(string $nav, string $body, string $footer, string $head): string
    {
        return "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . "<meta name=\"robots\" content=\"noindex\" />\n"
            . '<title>' . Html::esc(self::LIST_TITLE) . " &#8211; Groddle Afternoon</title>\n"
            . '<meta name="description" content="Maps made by Groddle Afternoon players, to play in solo." />' . "\n"
            . $head
            . "</head>\n<body class=\"notes maps-page\">\n"
            . $nav . "\n" . $body . "\n" . $footer . "\n</body>\n</html>\n";
    }

    /** A plain page with the site's header and one note. */
    private function note(string $words, string $more): string
    {
        return "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . "<meta name=\"robots\" content=\"noindex\" />\n"
            . '<title>' . Html::esc(self::TITLE) . " &#8211; Groddle Afternoon</title>\n"
            . Extension::head()
            . "</head>\n<body class=\"notes maps-make-page\">\n"
            . SiteNav::nav(SiteNav::links($this->minn, 0), self::PATH) . "\n"
            . '<main class="band"><div class="wrap"><h1>' . Html::esc(self::TITLE) . '</h1><p data-maps-note>' . Html::esc($words) . '</p>' . $more . "</div></main>\n"
            . "</body>\n</html>\n";
    }
}
