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

/**
 * The Idea List at /chat/idea-list/ (Austin 2026-12-20, Explainer dec-20-public-ideas): every idea collected from
 * players' reports and where it stands, in the Community app beside the boards (the Ideas board stays, for talking
 * ideas over: Austin's note on call 1). Drawn whole on the server, so it reads without JavaScript.
 *
 *   /chat/idea-list/   ?tab= yours (a signed-in player's: the ideas from their own reports, each linking back to the
 *                      report) | all | built | list | glitch | no; ?area=, ?q= (title and note), ?page=,
 *                      ?sort= asked (the most asked for, first unless told otherwise) | new | old | name, ?pics=1, ?built=1
 *                      (All leaves out what is already in the game until asked, Austin 2026-12-30; In the game and Yours show it)
 *   GET groddle/v1/idea-list   the same page as JSON, for the game's own Idea List window (js/ui/idea-list-window.js)
 *
 * An idea with pictures shows one, which opens them all over the page (the game's js/ui/idea-pictures.js, both places).
 * No voting, no names (call 3: how many players asked is shown, never who). A new idea comes in as a report: the
 * page's one button, Suggest an idea, opens a new report.
 */
final readonly class IdeaListPages
{
    public const SLUG = 'idea-list';
    public const ACTIVE = 'idea-list';
    public const BASE = '/chat/idea-list/';
    public const PER_PAGE = 50;

    public const COPY = [
        'name' => 'Idea List',
        'lead' => 'This is our running list of ideas collected from players\' reports. Every idea sent in a report is added here, and you can see where each one stands. Have one of your own? Press Suggest an idea: it opens a report, and what you write there is added here.',
        'rail' => 'Every idea from players\' reports',
        // Austin 2027-01-02: he decides, and a report is how a player is heard (so no voting, here or anywhere).
        'how' => ['A note from ', 'Aeghor', ' on how decisions get made'],
        'howFinal' => 'I make the final call on what goes into Groddle Afternoon. There are no votes or committees.',
        'howSay' => 'You already have a real say. Send a report with your idea, feedback or bug. A lot of what\'s in the game today started that way.',
        'yours' => 'Ideas from your reports. Each one links back to the report it came from.',
        'yoursNone' => 'None of your reports has become an idea on the list yet. Have one? Send a report.',
        'none' => 'No ideas match.',
        'signIn' => 'Sign in to see the ideas from your own reports.',
        'send' => 'Suggest an idea',
        'pics' => 'With pictures',
        'built' => 'In the game too',
        'builtTip' => 'Also show the ideas already in the game',
        'showBuilt' => 'Show them',
        'sketch' => 'A sketch, to show the idea. It may change, and not every idea is built.',
        'sketchBuilt' => 'A sketch from before it was built. The game may look a little different.',
    ];

    /** The tabs after Yours: everything, then each status. */
    public const TABS = ['all' => 'All ideas'] + IdeaList::STATUSES;

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/chat/idea-list', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        return Response::redirect(self::BASE . ($request->query === [] ? '' : '?' . http_build_query($request->query)), 301);
    }

    #[Route(Method::Get, '/chat/idea-list/', policy: new Policy(Access::Public))]
    public function index(Request $request): Response
    {
        $community = new Community($this->minn);
        $viewer = $community->viewer();
        $me = (int) ($viewer['id'] ?? 0);
        ['counts' => $counts, 'yours' => $yours, 'tab' => $tab, 'area' => $area, 'q' => $q, 'sort' => $sort, 'pics' => $pics, 'built' => $built, 'shownAll' => $shownAll, 'hidden' => $hidden, 'page' => $page, 'pages' => $pages, 'rows' => $found] = $this->read($request, $me);
        $link = static fn (string $t, int $n = 1, ?string $a = null, ?string $qq = null, ?bool $b = null): string => self::BASE . self::listQuery($t, $n, $a ?? $area, $qq ?? $q, $sort, $pics, $b ?? $built);

        $tabs = '';
        if ($me > 0) {
            $tabs .= self::tabLink($link('yours', 1, '', ''), 'Yours', $yours, $tab === 'yours');
        }
        foreach (self::TABS as $key => $label) {
            $tabs .= self::tabLink($link($key, 1, '', ''), $label, $key === 'all' ? $shownAll : $counts[$key] ?? 0, $tab === $key);
        }
        $options = '<option value="">Every area</option>';
        foreach (IdeaList::AREAS as $key => $label) {
            $options .= '<option value="' . Html::attr($key) . '"' . ($key === $area ? ' selected' : '') . '>' . Html::esc($label) . '</option>';
        }
        $sorts = '';
        foreach (IdeaList::SORTS as $key => $label) {
            $sorts .= '<option value="' . Html::attr($key) . '"' . ($key === $sort ? ' selected' : '') . '>' . Html::esc($label) . '</option>';
        }
        $tools = '<form class="cidea-tools" method="get" action="' . self::BASE . '" role="search">'
            . '<input type="hidden" name="tab" value="' . Html::attr($tab) . '" />'
            . '<input type="search" name="q" value="' . Html::attr($q) . '" placeholder="Search ideas" aria-label="Search ideas" maxlength="80" />'
            . '<select name="area" aria-label="Area" data-idea-area="">' . $options . '</select>'
            . '<select name="sort" aria-label="Sort by" data-idea-sort="">' . $sorts . '</select>'
            . '<label class="cx-chip cidea-pics-only"><input type="checkbox" name="pics" value="1" data-idea-pics-only=""' . ($pics ? ' checked' : '') . ' />' . Html::esc(self::COPY['pics']) . '</label>'
            // Only All leaves anything out; the other tabs carry the choice along.
            . ($tab === 'all'
                ? '<label class="cx-chip cidea-pics-only" title="' . Html::attr(self::COPY['builtTip']) . '"><input type="checkbox" name="built" value="1" data-idea-built=""' . ($built ? ' checked' : '') . ' />' . Html::esc(self::COPY['built']) . '</label>'
                : ($built ? '<input type="hidden" name="built" value="1" />' : ''))
            . '<button type="submit" class="cx-chip">Search</button></form>';

        $rows = '';
        foreach ($found as $r) {
            $rows .= "\n      " . self::rowHtml($r, $tab === 'yours');
        }
        $empty = $tab === 'yours' && $yours === 0 ? self::COPY['yoursNone'] : self::COPY['none'];
        $intro = $tab === 'yours' ? '<p class="cidea-intro">' . Html::esc(self::COPY['yours']) . '</p>' : '';
        $more = $q !== '' && $hidden > 0 ? '<p class="cidea-intro" data-idea-hidden="">' . Html::esc(self::hiddenWords($hidden)) . ' <a href="' . Html::attr($link($tab, 1, null, null, true)) . '">' . Html::esc(self::COPY['showBuilt']) . '</a></p>' : '';
        $signIn = $me <= 0 ? '<div class="cidea-intro cidea-signin"><p>' . Html::esc(self::COPY['signIn']) . '</p>' . CommunityPages::signInLinks() . '</div>' : '';
        // On the list's first page only: a search or a later page goes straight to the ideas.
        $how = $page === 1 && $q === '' ? '<aside class="cidea-how" aria-labelledby="cidea-how"><h3 id="cidea-how">' . Html::esc(self::COPY['how'][0]) . '<a href="/players/aeghor/">' . Html::esc(self::COPY['how'][1]) . '</a>' . Html::esc(self::COPY['how'][2]) . '</h3>'
            . '<p>' . Html::esc(self::COPY['howFinal']) . '</p><p>' . Html::esc(self::COPY['howSay']) . '</p></aside>' : '';
        $note = CommunityText::count($counts['all'], 'idea', 'ideas') . ' · ' . number_format($counts['built']) . ' in the game';
        $main = '<section class="cx-conv cidea" aria-labelledby="cx-conv-title" data-idea-list="">'
            . CommunityPages::head(self::COPY['name'], $note, 'cx-conv-title', '<a class="cx-chip cbutton" href="' . SupportPages::BASE . 'new/">' . Html::esc(self::COPY['send']) . '</a>', true, self::COPY['lead'])
            . '<div class="cx-log cx-list-log">' . $how
            . '<nav class="cidea-tabs" aria-label="Ideas by where they stand">' . $tabs . '</nav>'
            . $tools . $intro . $more . $signIn
            . ($rows === '' ? '<p class="cempty cx-empty">' . Html::esc($empty) . '</p>' : "<ul class=\"cidea-list\">{$rows}\n    </ul>")
            . CommunityPages::pager($page, $pages, static fn (int $n): string => $link($tab, $n))
            // The area and sort pickers become autocompletes in community.js (area-combo.js); without it the select stays as it is.
            . '</div></section>';
        $title = self::COPY['name'] . ' · Community' . ($tab !== 'all' ? ' · ' . ($tab === 'yours' ? 'Yours' : self::TABS[$tab]) : '') . ($page > 1 ? " · page {$page}" : '');
        return (new CommunityPages($this->minn))->appPage($community, $viewer, self::ACTIVE, $main, $title, self::COPY['lead']);
    }

    /** The page as JSON (IdeaList's GET groddle/v1/idea-list, with the REST routes). */
    public function asJson(Request $request): Response
    {
        $user = $this->minn->user();
        $read = $this->read($request, $user === null ? 0 : $user->id);
        $tabs = [];
        if ($read['yours'] > 0) {
            $tabs[] = ['id' => 'yours', 'label' => 'Yours', 'count' => $read['yours']];
        }
        foreach (self::TABS as $key => $label) {
            $tabs[] = ['id' => $key, 'label' => $label, 'count' => $key === 'all' ? $read['shownAll'] : $read['counts'][$key] ?? 0];
        }
        $named = static fn (array $list): array => array_map(static fn (string $id, string $label): array => ['id' => $id, 'label' => $label], array_keys($list), array_values($list));
        return Response::json([
            'tabs' => $tabs,
            'areas' => $named(IdeaList::AREAS),
            'sorts' => $named(IdeaList::SORTS),
            'tab' => $read['tab'], 'area' => $read['area'], 'q' => $read['q'], 'sort' => $read['sort'], 'pics' => $read['pics'],
            'built' => $read['built'], 'hidden' => $read['hidden'], 'hiddenWords' => $read['q'] !== '' && $read['hidden'] > 0 ? self::hiddenWords($read['hidden']) : '',
            'every' => $read['counts']['all'], 'inGame' => $read['counts']['built'],
            'page' => $read['page'], 'pages' => $read['pages'], 'total' => $read['total'],
            'ideas' => array_map(static fn (array $r): array => [
                'num' => (int) $r['num'], 'title' => (string) $r['title'], 'note' => (string) $r['note'], 'area' => IdeaList::AREAS[(string) $r['area']] ?? '',
                'status' => (string) $r['status'], 'statusLabel' => self::statusLabel((string) $r['status'], (string) $r['version']), 'statusHint' => IdeaList::STATUS_HINTS[(string) $r['status']] ?? '',
                'asked' => self::askedWords((int) $r['asked']), 'report' => (int) ($r['mine'] ?? 0),
                'pics' => IdeaList::picturesOf($r), 'sketch' => self::sketchWords((string) $r['status']),
            ], $read['rows']),
        ])->withHeader('Cache-Control', 'private, no-store');
    }

    /** The page asked for, as the website and the game both show it. @return array<string, mixed> */
    private function read(Request $request, int $me): array
    {
        $db = $this->minn->db;
        $yours = $me > 0 ? IdeaList::countFor($db, $me) : 0;
        $tab = self::tab($request->query('tab'), $yours > 0);
        $area = self::area($request->query('area'));
        $q = mb_substr(trim((string) ($request->query('q') ?? '')), 0, 80);
        $sort = self::sort($request->query('sort'));
        $pics = $request->query('pics') === '1';
        $built = $request->query('built') === '1';
        $unbuilt = $tab === 'all' && !$built;
        $status = isset(IdeaList::STATUSES[$tab]) ? $tab : null;
        $player = $tab === 'yours' ? $me : 0;
        $total = IdeaList::page($db, $status, $area, $q, $player, 1, 1, $sort, $pics, $unbuilt)['total'];
        $hidden = $unbuilt ? IdeaList::page($db, 'built', $area, $q, 0, 1, 1, $sort, $pics)['total'] : 0;
        $counts = IdeaList::counts($db);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, (int) ($request->query('page') ?? '1')));
        $rows = IdeaList::page($db, $status, $area, $q, $player, $page, self::PER_PAGE, $sort, $pics, $unbuilt)['rows'];
        return ['counts' => $counts, 'shownAll' => $counts['all'] - ($built ? 0 : $counts['built']), 'built' => $built, 'hidden' => $hidden, 'yours' => $yours, 'tab' => $tab, 'area' => $area, 'q' => $q, 'sort' => $sort, 'pics' => $pics, 'page' => $page, 'pages' => $pages, 'total' => $total, 'rows' => $rows];
    }

    /** PURE: what a search left out because it is in the game already. */
    public static function hiddenWords(int $n): string
    {
        return number_format($n) . ($n === 1 ? ' more match is' : ' more matches are') . ' already in the game.';
    }

    /** PURE: how many players asked, in words; nothing for an idea of our own. */
    public static function askedWords(int $asked): string
    {
        return $asked < 1 ? '' : 'Asked by ' . number_format($asked) . ($asked === 1 ? ' player' : ' players');
    }

    public static function sketchWords(string $status): string
    {
        return self::COPY[$status === 'built' ? 'sketchBuilt' : 'sketch'];
    }

    /** An idea's picture on its row: the idea itself, opening them all (idea-pictures.js); without the script, the picture. @param array<string, mixed> $r */
    private static function pictureLink(array $r): string
    {
        $pics = IdeaList::picturesOf($r);
        if ($pics === []) {
            return '';
        }
        $at = array_search('The idea', array_column($pics, 'label'), true) ?: 0;
        $n = count($pics);
        return '<a class="cidea-pic" href="' . Html::attr($pics[$at]['src']) . '" data-idea-pics="' . Html::attr((string) json_encode($pics, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '" data-idea-at="' . $at . '"'
            . ' data-idea-title="' . Html::attr((string) $r['title']) . '" data-idea-note="' . Html::attr(self::sketchWords((string) $r['status'])) . '" aria-label="' . Html::attr(($n === 1 ? 'Picture' : "{$n} pictures") . ' of ' . $r['title']) . '">'
            . '<img src="' . Html::attr($pics[$at]['thumb']) . '" width="' . IdeaList::THUMB_W . '" height="' . IdeaList::THUMB_H . '" alt="" loading="lazy" decoding="async" />'
            . ($n > 1 ? '<span class="cidea-pic-n" aria-hidden="true">' . $n . '</span>' : '') . '</a>';
    }

    /** One idea: its title and note, the report it came from (Yours), how many asked, its area and where it stands. @param array<string, mixed> $r */
    public static function rowHtml(array $r, bool $mine): string
    {
        $asked = self::askedWords((int) $r['asked']);
        $from = $mine && (int) ($r['mine'] ?? 0) > 0
            ? '<a class="cidea-from" href="' . Html::attr(SupportPages::BASE . (int) $r['mine'] . '/') . '">From your report #' . (int) $r['mine'] . '</a>'
            : '';
        return '<li class="cidea-row" id="idea-' . (int) $r['num'] . '" data-idea="' . (int) $r['num'] . '">' . self::pictureLink($r) . '<div class="cidea-main">'
            . '<span class="cidea-title">' . Html::esc((string) $r['title']) . '</span>'
            . ((string) $r['note'] !== '' ? '<span class="cidea-note">' . Html::esc((string) $r['note']) . '</span>' : '')
            . ($asked !== '' ? '<span class="cidea-asked">' . Html::esc($asked) . '</span>' : '')
            . $from . '</div>'
            . '<span class="cidea-tags">'
            . ((string) $r['area'] !== '' && isset(IdeaList::AREAS[(string) $r['area']]) ? '<span class="ctag cidea-area">' . Html::esc(IdeaList::AREAS[(string) $r['area']]) . '</span>' : '')
            . self::statusTag((string) $r['status'], (string) $r['version']) . '</span></li>';
    }

    /** Where an idea stands, with its version when it's in the game. */
    public static function statusTag(string $status, string $version = ''): string
    {
        $label = self::statusLabel($status, $version);
        return '<span class="ctag cidea-status" data-status="' . Html::attr($status) . '" title="' . Html::attr(IdeaList::STATUS_HINTS[$status] ?? $label) . '">' . Html::esc($label) . '</span>';
    }

    private static function statusLabel(string $status, string $version): string
    {
        return (IdeaList::STATUSES[$status] ?? $status) . ($status === 'built' && $version !== '' ? ' · ' . $version : '');
    }

    /** The rail's row for the list, first among the boards (CommunityPages::shell). */
    public static function railRow(bool $current): string
    {
        return '<li><a class="cx-row" href="' . self::BASE . '"' . ($current ? ' aria-current="page"' : '') . '>'
            . CommunityPages::avatar(self::COPY['name'], 'cx-av-lg')
            . '<span class="cx-txt"><span class="cx-name"><span class="cx-label">' . Html::esc(self::COPY['name']) . '</span></span><span class="cx-last">' . Html::esc(self::COPY['rail']) . '</span></span></a></li>';
    }

    /** The ideas a report became, for its page in Support (only its owner sees that page). @param list<array<string, mixed>> $ideas */
    public static function reportSection(array $ideas): string
    {
        if ($ideas === []) {
            return '';
        }
        $items = '';
        foreach ($ideas as $r) {
            $items .= '<li><a href="' . self::BASE . '?tab=yours#idea-' . (int) $r['num'] . '">' . Html::esc((string) $r['title']) . '</a> ' . self::statusTag((string) $r['status'], (string) $r['version']) . '</li>';
        }
        return '<div class="cidea-from-report"><p>' . (count($ideas) === 1 ? 'Saved as an idea on the' : 'Saved as ideas on the') . ' <a href="' . self::BASE . '">Idea List</a>:</p><ul>' . $items . '</ul></div>';
    }

    private static function tabLink(string $href, string $label, int $n, bool $on): string
    {
        return '<a class="cx-chip cidea-tab" href="' . Html::attr($href) . '"' . ($on ? ' aria-current="page"' : '') . '>' . Html::esc($label) . ' <span class="csupport-n">' . number_format($n) . '</span></a>';
    }

    /** PURE: the tab asked for, else Yours for a player with ideas of their own, else All. */
    public static function tab(?string $asked, bool $hasYours): string
    {
        if ($asked === 'yours') {
            return $hasYours ? 'yours' : 'all';
        }
        if ($asked !== null && isset(self::TABS[$asked])) {
            return $asked;
        }
        return $hasYours && $asked === null ? 'yours' : 'all';
    }

    /** PURE: an area of the list's, else none. */
    public static function area(?string $asked): string
    {
        return $asked !== null && isset(IdeaList::AREAS[$asked]) ? $asked : '';
    }

    /** PURE: an order of the list's, else the most asked for. */
    public static function sort(?string $asked): string
    {
        return $asked !== null && isset(IdeaList::SORTS[$asked]) ? $asked : 'asked';
    }

    private static function listQuery(string $tab, int $page, string $area, string $q, string $sort, bool $pics, bool $built): string
    {
        $query = array_filter(['tab' => $tab, 'area' => $area !== '' ? $area : null, 'q' => $q !== '' ? $q : null, 'sort' => $sort !== 'asked' ? $sort : null, 'pics' => $pics ? '1' : null, 'built' => $built ? '1' : null, 'page' => $page > 1 ? $page : null], static fn ($v): bool => $v !== null);
        return '?' . http_build_query($query);
    }
}
