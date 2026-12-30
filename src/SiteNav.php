<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Blocks\Block;
use Minn\Blocks\Parser;
use Minn\Extension\Seams;
use Minn\Html;

/**
 * The site header (blocks/site-nav): the wordmark, then the links of a
 * Navigation menu, a wp_navigation post edited in Minn Admin under Design,
 * Navigation. `ref` names the menu; 0 takes the newest published one. Each
 * link is a core/navigation-link; its className rides along (site-nav-play
 * makes Play the button). A core/navigation-submenu is a link with a
 * dropdown of the links inside it: the link, a toggle button and a hidden
 * panel, all on one line, which site/theme.js opens. A submenu inside that
 * submenu (its links join it from any deeper submenu) is drawn one of two
 * ways. With a url it is a third level (Austin 2026-11-12, Project's
 * Restoration over History and Known gaps): a link like the others, its
 * links a list indented beneath it, the panel keeping its one column and
 * order. Without a url its label is a heading: the panel then lays its
 * submenus out as headed groups side by side (a heading with a url there is
 * a link), and its own plain links make the footer row (Austin 2026-11-05,
 * the Encyclopedia's Things, World and Doing). A plain link there with a
 * description leads the panel as a larger row instead (Austin 2026-12-29,
 * The Game's What's New, Guide and Encyclopedia). A submenu of plain links
 * only keeps its one list. The link
 * whose section holds the path being read is marked aria-current, as the
 * built pages mark theirs; a link in SECTIONS, or a submenu through its
 * links (in its groups too), also stands for the pages it gathers, and the
 * panel marks its own link to the page too. The sync writes
 * the same menu into the built pages (groddle-afternoon tools/site-nav/apply.mjs), so one
 * edit changes every page.
 */
final class SiteNav
{
    /** The links when no menu exists yet: the header the built pages ship with. */
    public const FALLBACK = [
        ['Restoration', '/restoration/', ''],
        ['Compare', '/compare/', ''],
        ['Items', '/encyclopedia/items/', ''],
        ['Early beginnings', '/early-beginnings/', ''],
        ['Play', '/play/', 'site-nav-play'],
    ];

    /**
     * Pages a link stands for besides its own path, so its section is
     * marked on them too: Project gathers the restoration story (Austin
     * 2026-10-28, register G338). A link straight to the page still wins.
     * groddle-afternoon tools/site-nav/apply.mjs keeps the same list.
     */
    public const SECTIONS = [
        '/project/' => ['/restoration/', '/compare/', '/early-beginnings/', '/code/'],
        '/encyclopedia/items/' => ['/encyclopedia/'],
        '/items/' => ['/encyclopedia/'],
    ];

    public static function register(Seams $minn): void
    {
        $minn->block('blocks/site-nav', static fn (array $a): string => self::nav(self::links($minn, (int) $a['ref']), $minn->request->path, self::badges($minn)));
    }

    /**
     * Counts the header shows on links for the signed-in reader, href =>
     * n: the Community link's unread notifications (a reply to your topic, a
     * quote, replies under your chat line, IMs you haven't answered, buddy
     * adds, the team's answer to a report; Notifications::unread), the same
     * count as the chat app's bell. Only pages drawn here carry them; the
     * built pages' copy of the menu (tools/site-nav/apply.mjs) has none.
     *
     * @return array<string, int>
     */
    public static function badges(Seams $minn): array
    {
        $reader = $minn->reader->userId;
        if ($reader <= 0) {
            return [];
        }
        $n = (new Notifications($minn))->unread($reader);
        return $n > 0 ? [self::COMMUNITY => $n] : [];
    }

    /** The Community boards' address (CommunityPages), whose menu link carries the unread badge. */
    public const COMMUNITY = '/chat/';

    /**
     * The menu's top-level links as [label, href, class], a submenu's with
     * its links as a fourth item, [[label, href, class], ...], where a group
     * (a submenu inside it) is [heading, href or '', class, [[label, href,
     * class], ...]].
     *
     * @return list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string}>}>}>
     */
    public static function links(Seams $minn, int $ref): array
    {
        $db = $minn->db;
        $posts = $db->table('posts');
        $row = $ref > 0
            ? $db->row("SELECT post_content FROM {$posts} WHERE ID = ? AND post_type = 'wp_navigation' AND post_status = 'publish'", [$ref])
            : $db->row("SELECT post_content FROM {$posts} WHERE post_type = 'wp_navigation' AND post_status = 'publish' ORDER BY post_date DESC, ID DESC LIMIT 1");
        $links = self::parse((string) ($row['post_content'] ?? ''));
        return $links === [] ? self::FALLBACK : $links;
    }

    /**
     * The top-level links of wp_navigation block markup (links() without the database).
     *
     * @return list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string}>}>}>
     */
    public static function parse(string $markup): array
    {
        $links = [];
        foreach (Parser::parse($markup) as $block) {
            $link = self::link($block);
            if ($link === null) {
                continue;
            }
            $children = self::children($block);
            $links[] = $children === [] ? $link : [...$link, $children];
        }
        return $links;
    }

    /**
     * A submenu's panel: its links, and each submenu inside it with links of
     * its own as a group, [label, href or '', class, links] (a third level
     * when it has a url and no sibling is a heading, panel()). A group's
     * deeper submenus' links join it; an empty one is a plain link, and one
     * without a label gives its links to the panel.
     *
     * @return list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string}>}>
     */
    private static function children(Block $block): array
    {
        if ($block->name !== 'core/navigation-submenu') {
            return [];
        }
        $out = [];
        foreach ($block->innerBlocks as $inner) {
            if ($inner->name === 'core/navigation-submenu') {
                $links = [];
                foreach (self::inner($inner) as $deeper) {
                    $link = self::link($deeper);
                    if ($link !== null) {
                        $links[] = $link;
                    }
                }
                $head = self::link($inner, false);
                if ($links !== [] && $head !== null) {
                    $out[] = [...$head, $links];
                    continue;
                }
                if ($links !== []) {
                    $out = [...$out, ...$links];
                    continue;
                }
            }
            $link = self::link($inner);
            if ($link !== null) {
                $out[] = $link;
            }
        }
        return $out;
    }

    /** @return list<Block> A submenu's blocks, deeper submenus' links in their place after them. */
    private static function inner(Block $block): array
    {
        if ($block->name !== 'core/navigation-submenu') {
            return [];
        }
        $out = [];
        foreach ($block->innerBlocks as $inner) {
            $out = [...$out, $inner, ...self::inner($inner)];
        }
        return $out;
    }

    /** @return array{0: string, 1: string, 2: string}|null A link, or with $needsUrl false a group's heading (its url may be ''); its description as 'd' when it has one. */
    private static function link(Block $block, bool $needsUrl = true): ?array
    {
        if ($block->name !== 'core/navigation-link' && $block->name !== 'core/navigation-submenu') {
            return null;
        }
        $label = trim(html_entity_decode(strip_tags((string) $block->attr('label', '')), ENT_QUOTES | ENT_HTML5));
        $href = trim((string) $block->attr('url', ''));
        if ($label === '' || ($href === '' && $needsUrl)) {
            return null;
        }
        $about = trim(html_entity_decode(strip_tags((string) $block->attr('description', '')), ENT_QUOTES | ENT_HTML5));
        return [$label, $href, trim((string) $block->attr('className', '')), ...($about === '' ? [] : ['d' => $about])];
    }

    /**
     * The header. $app draws the chat app's layout instead (Austin 2026-11-04, /chat/ only,
     * CommunityPages): the same block, links and theme button, full width in one compact row,
     * the wordmark over the app's left rail, and for a signed-in reader ($app['bell'], the unread
     * count) the notifications bell; on a phone the links fold behind its menu button into the
     * site's own phone menu, each section behind its toggle (site/theme.js shows the button, #899). site/site-nav.css names the header, its mark and name, the links and the theme
     * button for the page-to-page View Transition, so the centred header stretches into this one and back.
     * The console draws the same layout ($app['console']: the Console link, as the page being read
     * on /console/ and under it), and so does the editor's shell (AdminBuilderPage::shell: the map
     * maker at /maps/make/ and the level builder at /console/builder/; Austin 2026-11-29), where
     * $app['console'] is the reader being an administrator.
     *
     * @param list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string}>}>}> $links
     * @param array<string, int> $badges href => a count its link shows (badges())
     * @param array{bell?: int|null, console?: bool}|null $app
     */
    public static function nav(array $links, string $path, array $badges = [], ?array $app = null): string
    {
        $current = self::current($links, $path);
        $items = '';
        foreach ($links as $i => $link) {
            $item = self::item($link, $i, $i === $current, $path);
            $n = $badges[rtrim((string) (parse_url($link[1], PHP_URL_PATH) ?? ''), '/') . '/'] ?? 0;
            if ($n > 0) {
                // The count inside the link, read with it ("Community, 2 new").
                $item = (string) preg_replace('~</a>~', self::badge($n) . '</a>', $item, 1);
            }
            $items .= "\n      " . $item;
        }
        $wordmark = '    <a class="wordmark" href="/"' . ($path === '/' ? ' aria-current="page"' : '') . '><img src="/favicon.svg?v=arch" alt="" width="28" height="28" /><span>Groddle Afternoon</span></a>' . "\n";
        $theme = '    <button class="site-nav-theme" type="button" aria-label="Colour theme"></button>' . "\n  </div>\n</nav>";
        if ($app === null) {
            return '<nav class="site-nav" aria-label="Site">' . "\n"
                . '  <div class="wrap site-nav-row">' . "\n"
                . $wordmark
                . '    <div class="site-nav-links">' . $items . "\n    </div>\n"
                . $theme;
        }
        $bell = isset($app['bell']) ? self::bell((int) $app['bell']) . "\n" : '';
        $console = !empty($app['console']) ? '    ' . self::consoleLink(str_starts_with($path, self::CONSOLE)) . "\n" : '';
        return '<nav class="site-nav site-nav-app" aria-label="Site">' . "\n"
            . '  <div class="site-nav-row">' . "\n"
            . $wordmark
            . '    <button class="site-nav-menu" type="button" aria-expanded="false" aria-controls="site-nav-links" aria-label="Menu" hidden></button>' . "\n"
            . '    <div class="site-nav-links" id="site-nav-links">' . $items . "\n    </div>\n"
            . $bell
            . $console
            . $theme;
    }

    /**
     * The administrators' Console link (Austin 2026-11-09): a round icon beside the bell and the theme
     * button, its word for a screen reader and a tooltip, and on /console/ itself the page being read,
     * a pill with the word showing (site/site-nav.css). Drawn here only on the console, a page only an
     * administrator is ever served (AdminConsolePage, no-store), and on the editor's shell for an
     * administrator (AdminBuilderPage::shell, no-store, per reader). Every other page, built, cached or drawn
     * by Minn, gets it from site/theme.js after GET /console/me says the reader is an administrator, so
     * no page's HTML carries it. The same markup as theme.js builds.
     */
    /** The console's address (AdminConsolePage::PATH), which site/theme.js links to as well. */
    public const CONSOLE = '/console/';

    public static function consoleLink(bool $current): string
    {
        return '<a class="site-nav-console" href="' . self::CONSOLE . '" title="Console"' . ($current ? ' aria-current="page"' : '') . '><span class="site-nav-console-word">Console</span></a>';
    }

    /** The chat app's notifications bell with its unread count (community/notifications.js opens its panel). */
    public static function bell(int $n): string
    {
        return '    <div class="site-nav-bell" data-notif><button class="site-nav-bell-btn" type="button" aria-haspopup="dialog" aria-expanded="false" aria-controls="site-nav-notif" data-notif-open>'
            . '<span class="visually-hidden">Notifications</span><span class="site-nav-bell-n" data-notif-n' . ($n > 0 ? '' : ' hidden') . '><span class="visually-hidden">, </span><span data-notif-count>' . ($n > 9 ? '9+' : ($n > 0 ? (string) $n : '')) . '</span><span class="visually-hidden"> new</span></span></button></div>';
    }

    /**
     * One top-level item on one line (the built pages' rewrite reads a line
     * per item): a link, or a submenu's link, toggle and panel. The same
     * markup as renderItem in groddle-afternoon tools/site-nav/apply.mjs.
     *
     * @param array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string}>}>} $link
     */
    public static function item(array $link, int $index, bool $current, string $path): string
    {
        [$label, $href, $class] = $link;
        $a = self::anchor($label, $href, $class, $current);
        $children = $link[3] ?? [];
        if ($children === []) {
            return $a;
        }
        $id = 'site-nav-sub-' . $index;
        $child = $current ? self::currentChild($children, $path) : null;
        return '<div class="site-nav-sub">' . $a
            . '<button class="site-nav-toggle" type="button" aria-expanded="false" aria-controls="' . $id . '" aria-label="' . Html::attr('More in ' . $label) . '"></button>'
            . self::panel($children, $id, $child) . '</div>';
    }

    /**
     * A submenu's panel. Plain links: one list. With submenus that all have
     * a url: a nested list (.site-nav-panel-nest), each submenu's link with
     * its links in a list indented beneath it, in the menu's order. With a
     * heading (a submenu without a url): the groups side by side
     * (.site-nav-groups; site-nav.css stacks them on a phone), each a
     * labelled group under its heading, then the panel's own links in the
     * footer row (.site-nav-panel-foot). Its own links with a description come
     * first, as larger rows (.site-nav-lead). A plain list with a description
     * in it is all larger rows, in the menu's order (.site-nav-panel-rows,
     * Austin 2026-12-30: Multiplayer). $child counts the links in
     * panelLinks() order.
     *
     * @param list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string}>}> $children
     */
    private static function panel(array $children, string $id, ?int $child): string
    {
        $k = 0;
        $mark = static function () use (&$k, $child): bool {
            return $k++ === $child;
        };
        $columns = self::columns($children);
        $loose = static function () use ($children, $mark, $columns): string {
            $out = '';
            foreach ($children as $c) {
                if (!isset($c[3]) && !($columns && self::isLead($c))) {
                    $out .= self::anchor($c[0], $c[1], $c[2], $mark());
                }
            }
            return $out;
        };
        if (!self::grouped($children)) {
            if (array_filter($children, self::isLead(...)) !== []) {
                $rows = '';
                foreach ($children as $c) {
                    $rows .= self::anchor($c[0], $c[1], $c[2], $mark(), $c['d'] ?? '');
                }
                return '<div class="site-nav-panel site-nav-panel-rows" id="' . $id . '" hidden><div class="site-nav-lead">' . $rows . '</div></div>';
            }
            return '<div class="site-nav-panel" id="' . $id . '" hidden>' . $loose() . '</div>';
        }
        if (!$columns) {
            $list = '';
            foreach ($children as $c) {
                $list .= '<li>' . self::anchor($c[0], $c[1], $c[2], $mark());
                if (isset($c[3])) {
                    $list .= '<ul class="site-nav-nest">';
                    foreach ($c[3] as [$l, $h, $cl]) {
                        $list .= '<li>' . self::anchor($l, $h, $cl, $mark()) . '</li>';
                    }
                    $list .= '</ul>';
                }
                $list .= '</li>';
            }
            return '<div class="site-nav-panel site-nav-panel-nest" id="' . $id . '" hidden><ul class="site-nav-list">' . $list . '</ul></div>';
        }
        $lead = '';
        foreach ($children as $c) {
            if (self::isLead($c)) {
                $lead .= self::anchor($c[0], $c[1], $c[2], $mark(), $c['d']);
            }
        }
        $groups = '';
        $g = 0;
        foreach ($children as $c) {
            if (!isset($c[3])) {
                continue;
            }
            [$head, $headHref, $class, $links] = $c;
            $hid = $id . '-h' . $g++;
            $groups .= '<div class="site-nav-group' . ($class === '' ? '' : ' ' . Html::attr($class)) . '" role="group" aria-labelledby="' . $hid . '">'
                . '<span class="site-nav-head" id="' . $hid . '">' . ($headHref === '' ? Html::esc($head) : self::anchor($head, $headHref, '', $mark())) . '</span>';
            foreach ($links as [$l, $h, $cl]) {
                $groups .= self::anchor($l, $h, $cl, $mark());
            }
            $groups .= '</div>';
        }
        $foot = $loose();
        return '<div class="site-nav-panel site-nav-panel-groups' . ($lead === '' ? '' : ' site-nav-panel-lead') . '" id="' . $id . '" hidden>'
            . ($lead === '' ? '' : '<div class="site-nav-lead">' . $lead . '</div>') . '<div class="site-nav-groups">' . $groups . '</div>'
            . ($foot === '' ? '' : '<div class="site-nav-panel-foot">' . $foot . '</div>') . '</div>';
    }

    /** @param array<int|string, mixed> $c Whether a panel of columns draws this plain link as a larger row before them. */
    private static function isLead(array $c): bool
    {
        return !isset($c[3]) && isset($c['d']);
    }

    /** @param list<array<int, mixed>> $children Whether a panel holds a submenu. */
    private static function grouped(array $children): bool
    {
        foreach ($children as $c) {
            if (isset($c[3])) {
                return true;
            }
        }
        return false;
    }

    /** @param list<array<int, mixed>> $children Whether a panel's submenus are columns: one of them is a heading without a url. */
    private static function columns(array $children): bool
    {
        foreach ($children as $c) {
            if (isset($c[3]) && $c[1] === '') {
                return true;
            }
        }
        return false;
    }

    /**
     * A panel's links in the order it draws them: a plain panel's list, a
     * nested one's links each followed by the links beneath it, or the larger
     * rows and each
     * group's heading link (when it has a url) and links, then the footer
     * row's.
     *
     * @param list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string}>}> $children
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function panelLinks(array $children): array
    {
        if (!self::grouped($children)) {
            return $children;
        }
        $out = [];
        if (!self::columns($children)) {
            foreach ($children as $c) {
                $out = [...$out, [$c[0], $c[1], $c[2]], ...($c[3] ?? [])];
            }
            return $out;
        }
        foreach ($children as $c) {
            if (self::isLead($c)) {
                $out[] = $c;
            }
        }
        foreach ($children as $c) {
            if (isset($c[3])) {
                if ($c[1] !== '') {
                    $out[] = [$c[0], $c[1], ''];
                }
                $out = [...$out, ...$c[3]];
            }
        }
        foreach ($children as $c) {
            if (!isset($c[3]) && !self::isLead($c)) {
                $out[] = $c;
            }
        }
        return $out;
    }

    /** A link's count badge: the number shown, ", N new" for a screen reader. */
    public static function badge(int $n): string
    {
        return '<span class="site-nav-badge"><span class="visually-hidden">, </span>' . ($n > 9 ? '9+' : $n) . '<span class="visually-hidden"> new</span></span>';
    }

    private static function anchor(string $label, string $href, string $class, bool $current, string $about = ''): string
    {
        return '<a' . ($class === '' ? '' : ' class="' . Html::attr($class) . '"') . ' href="' . Html::attr($href) . '"' . ($current ? ' aria-current="page"' : '') . '>' . Html::esc($label) . ($about === '' ? '' : ' <small>' . Html::esc($about) . '</small>') . '</a>';
    }

    /**
     * The link whose section holds the path: the longest site path that
     * starts it (the link's own, one it stands for in SECTIONS, or one of a
     * submenu's links; the others lose a tie to a link's own), never the
     * home page or the play button.
     *
     * @param list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string}>}>}> $links
     */
    public static function current(array $links, string $path): ?int
    {
        $best = null;
        $score = 0;
        $page = rtrim($path, '/') . '/';
        foreach ($links as $i => $link) {
            [, $href, $class] = $link;
            if (!self::sitePath($href) || str_contains($class, 'site-nav-play')) {
                continue;
            }
            $own = rtrim($href, '/') . '/';
            $sections = [$own, ...(self::SECTIONS[$own] ?? [])];
            foreach (self::panelLinks($link[3] ?? []) as [, $childHref]) {
                if (self::sitePath($childHref)) {
                    $sections[] = rtrim($childHref, '/') . '/';
                }
            }
            foreach ($sections as $section) {
                $points = strlen($section) * 2 + ($section === $own ? 1 : 0);
                if (str_starts_with($page, $section) && $points > $score) {
                    $best = $i;
                    $score = $points;
                }
            }
        }
        return $best;
    }

    /**
     * The submenu link whose path holds the page (the longest), or none: an
     * index into panelLinks(), so a link inside a group counts too.
     *
     * @param list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string}>}> $children
     */
    public static function currentChild(array $children, string $path): ?int
    {
        $best = null;
        $length = 0;
        $page = rtrim($path, '/') . '/';
        foreach (self::panelLinks($children) as $j => [, $href]) {
            $own = rtrim($href, '/') . '/';
            if (self::sitePath($href) && str_starts_with($page, $own) && strlen($own) > $length) {
                $best = $j;
                $length = strlen($own);
            }
        }
        return $best;
    }

    /** A path on this site other than the home page. */
    private static function sitePath(string $href): bool
    {
        return $href !== '/' && str_starts_with($href, '/') && !str_starts_with($href, '//');
    }
}
