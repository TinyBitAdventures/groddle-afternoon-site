<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;

/**
 * The numbers page (/numbers/; Austin 2026-12-28, of the December month card: "Can we do an interactive version of this
 * on the website?"). The card's headline, players curve and ten tiles, for any month and any day in it.
 *
 *   /numbers/            the newest month with a day counted
 *   ?month=2026-11       that month; ?month=all everything since the start
 *
 * The data is data/numbers.json: totals by UTC day, whole days only, written from live by a read-only count outside this
 * repo (research/social/numbers.mjs). A daily job uploads a fresher copy beside the built game (numbers.json in the static
 * root's folder, ~/web on Kinsta; Austin 2026-12-29: "Daily upload"), which a release never touches: the page reads
 * whichever of the two counts more days. Nothing in it is about one player: no name, id or time of day. The server draws the headline, the tiles and the
 * month by month table, so the page reads without JavaScript; numbers/numbers.js draws the chart from the same data and
 * lets a reader pick a tile, a month or a day, or play the days through.
 */
final readonly class NumbersPage
{
    public const PATH = '/numbers/';
    public const TITLE = 'Groddle in numbers';
    public const DESCRIPTION = 'Groddle Afternoon month by month: players, hours played, streets built, homes, snaps and gifts, and what went into the game, day by day.';

    /** The theme's folder as the browser asks for it. */
    private const URL = '/wp-content/themes/groddle/numbers/';

    /** The tiles, in the card's order: the count => its words after the number, and after a 1. */
    public const TILES = [
        'players' => ['players', 'player'],
        'hours' => ['hours played', 'hour played'],
        'projects' => ['street projects built', 'street project built'],
        'houses' => ['houses made home', 'house made home'],
        'quarter' => ['new Quarter homes', 'new Quarter home'],
        'towers' => ['new Towers', 'new Tower'],
        'quoins' => ['quoins grabbed', 'quoin grabbed'],
        'auctions' => ['auctions sold', 'auction sold'],
        'reports' => ['bug reports sent', 'bug report sent'],
        'snaps' => ['snaps taken', 'snap taken'],
        'gifts' => ['gifts given', 'gift given'],
    ];

    /**
     * The second card's rows (Austin 2026-12-28: "a similar usage chart plotting out things like new ideas, reports, releases
     * and other things being adding to the game"): what players sent in, then what went into the game. New, better and fixed are
     * the kinds of the public commits (the game's restoration/history.json).
     */
    public const GROWTH = [
        'sent' => ['From players', ['ideas' => 'ideas', 'reports' => 'bug reports']],
        'made' => ['Into the game', ['releases' => 'releases', 'added' => 'new things', 'better' => 'things made better', 'fixed' => 'things fixed', 'built' => 'ideas built', 'closed' => 'reports closed']],
    ];

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/numbers', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        return Response::redirect(self::PATH . ($request->query === [] ? '' : '?' . http_build_query($request->query)), 301);
    }

    #[Route(Method::Get, self::PATH, policy: new Policy(Access::Public))]
    public function page(Request $request): Response
    {
        $theme = dirname(__DIR__);
        $data = self::newest([$theme . '/data/numbers.json', dirname(StaticRoot::fromSite($this->minn)->dir) . '/numbers.json']);
        $footer = (string) preg_replace('/<!--.*?-->\s*/s', '', (string) @file_get_contents($theme . '/parts/footer.html'));
        $asset = static fn (string $file): string => self::esc(AssetKeys::url(self::URL . $file, $theme, 'numbers/' . $file));
        $html = "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . '<title>' . self::TITLE . " &#8211; Groddle Afternoon</title>\n"
            . '<meta name="description" content="' . self::esc(self::DESCRIPTION) . "\" />\n"
            . Extension::head()
            . '<link rel="stylesheet" href="' . $asset('numbers.css') . "\" />\n"
            . '<script src="' . $asset('numbers.js') . "\" defer></script>\n"
            . "</head>\n<body class=\"notes numbers-page\">\n"
            . SiteNav::nav(SiteNav::links($this->minn, 0), self::PATH, SiteNav::badges($this->minn)) . "\n"
            . self::body($data, self::month($data, $request->query('month')), $asset('butterfly.webp')) . "\n"
            . trim($footer) . "\n</body>\n</html>\n";
        $html = SocialTags::insert($html, (string) ($this->minn->site->option('home') ?? ''), $this->minn->request->path);
        return Response::html($this->minn->frontBar($html))
            ->withHeader('Cache-Control', $this->minn->reader->userId > 0 ? 'private, no-cache' : 'public, max-age=300');
    }

    // —— Pure from here on: the tests run it through php -r ——

    /** @return array{from: string, to: string, since: array<string, string>, undated: int, versions: array<string, list<string>>, counts: array<string, list<int>>} */
    public static function data(string $file): array
    {
        return json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
    }

    /** Of these data files, the one that counts up to the latest day (the first on a tie); a missing or broken one is passed over. */
    public static function newest(array $files): array
    {
        $best = null;
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            try {
                $data = self::data($file);
            } catch (\JsonException) {
                continue;
            }
            if (is_string($data['to'] ?? null) && isset($data['counts']['players']) && ($best === null || strcmp($data['to'], $best['to']) > 0)) {
                $best = $data;
            }
        }
        return $best ?? self::data($files[0]);
    }

    /** The months counted, oldest first: 'YYYY-MM' => [first day's index, last day's index]. @return array<string, array{int, int}> */
    public static function months(array $data): array
    {
        $out = [];
        $start = strtotime($data['from'] . ' UTC');
        foreach (array_keys($data['counts']['players']) as $i) {
            $key = gmdate('Y-m', $start + $i * 86400);
            $out[$key] = [$out[$key][0] ?? $i, $i];
        }
        return $out;
    }

    /** The month asked for ('all' too), else the newest. */
    public static function month(array $data, ?string $asked): string
    {
        $months = self::months($data);
        return $asked === 'all' || isset($months[$asked ?? '']) ? (string) $asked : (string) array_key_last($months);
    }

    /** A count over days $a to $b; players is everyone so far. Null: nobody counted it yet by then. */
    public static function total(array $data, string $key, int $a, int $b): ?int
    {
        $row = $key === 'hours' ? 'seconds' : $key;
        $since = $data['since'][$row] ?? null;
        if ($since !== null && strtotime($data['from'] . ' UTC') + $b * 86400 < strtotime($since . ' UTC')) {
            return null;
        }
        $a = $key === 'players' ? 0 : $a;
        $sum = array_sum(array_slice($data['counts'][$row], $a, $b - $a + 1));
        return $key === 'hours' ? intdiv($sum, 3600) : $sum;
    }

    /** A number as the card writes it: big play time and quoin counts rounded down, with a plus. numbers.js has the same rule. */
    public static function shown(string $key, ?int $n): string
    {
        if ($n === null) {
            return 'Not counted yet';
        }
        $step = $key === 'hours' && $n >= 1000 ? 100 : ($key === 'quoins' && $n >= 10000 ? 1000 : 1);
        return number_format(intdiv($n, $step) * $step) . ($step > 1 ? '+' : '');
    }

    public static function body(array $data, string $month, string $butterfly): string
    {
        $months = self::months($data);
        $keys = array_keys($months);
        [$a, $b] = $month === 'all' ? [0, end($months)[1]] : $months[$month];
        $name = static fn (string $key): string => gmdate('F', strtotime($key . '-01 UTC'));
        $players = self::total($data, 'players', $a, $b);
        $before = $a > 0 ? self::total($data, 'players', 0, $a - 1) : 0;
        $title = $before > 0 ? 'From ' . number_format($before) . ' to ' . number_format($players) . ' players in ' . $name($month) : 'From nobody to ' . number_format($players) . ' players' . ($month === 'all' ? '' : ' in ' . $name($month));

        $tabs = '';
        foreach ([...$keys, 'all'] as $key) {
            $tabs .= '<a class="nums-tab" href="' . self::PATH . '?month=' . $key . '" data-month="' . $key . '"' . ($key === $month ? ' aria-current="true"' : '') . '>' . ($key === 'all' ? 'Since the start' : $name($key)) . '</a>';
        }
        $tiles = '';
        foreach (self::TILES as $key => [$many, $one]) {
            $n = self::total($data, $key, $a, $b);
            $tiles .= '<button type="button" class="nums-tile" data-key="' . $key . '" data-many="' . $many . '" data-one="' . $one . '" aria-pressed="' . ($key === 'players' ? 'true' : 'false') . '">'
                . '<b' . ($n === null ? ' data-none=""' : '') . '>' . self::shown($key, $n) . '</b><span>' . self::words($data, $key, $a, $b) . '</span></button>';
        }
        $head = '';
        foreach ($keys as $key) {
            $head .= '<th scope="col">' . $name($key) . '</th>';
        }
        $lines = array_map(static fn (array $w): string => $w[0], self::TILES);
        $lines['players'] = 'players by the end';
        $bodies = '';
        $grow = '';
        foreach ([['Playing', $lines], ...array_values(self::GROWTH)] as $at => [$group, $counts]) {
            $rows = '';
            foreach ($counts as $key => $words) {
                if ($at > 0 && $key === 'reports') {
                    continue; // The tiles have it.
                }
                $rows .= '<tr><th scope="row">' . ucfirst($words) . '</th>';
                foreach ($months as [$x, $y]) {
                    $n = self::total($data, $key, $x, $y);
                    $rows .= '<td>' . ($n === null ? '<span class="nums-none">Not counted yet</span>' : number_format($n)) . '</td>';
                }
                $rows .= '</tr>';
            }
            $bodies .= '<tbody><tr class="nums-group"><th scope="rowgroup" colspan="' . (count($keys) + 1) . '">' . $group . '</th></tr>' . $rows . '</tbody>';
        }
        foreach (self::GROWTH as $kind => [$group, $counts]) {
            $grow .= '<div class="nums-set" data-kind="' . $kind . '"><h3>' . $group . '</h3>';
            foreach ($counts as $key => $words) {
                $grow .= '<div class="nums-row" data-row="' . $key . '"><p><b>' . self::shown($key, self::total($data, $key, $a, $b)) . '</b> <span>' . $words . '</span></p><svg aria-hidden="true"></svg><output></output></div>';
            }
            $grow .= '</div>';
        }
        $day = static fn (string $d): string => gmdate('F j', strtotime($d . ' UTC'));
        return '<main class="nums"><div class="wrap">'
            . '<section class="nums-card" data-nums="" data-month="' . $month . '">'
            . '<div class="nums-top"><p class="nums-kicker">Groddle Afternoon in numbers</p><h1 data-nums-title="">' . self::esc($title) . '</h1>'
            . '<nav class="nums-tabs" aria-label="Month">' . $tabs . '</nav></div>'
            . '<div class="nums-chart" hidden=""><p class="nums-label" data-nums-label=""></p>'
            . '<div class="nums-plot"><svg aria-hidden="true"></svg><img class="nums-fly" src="' . $butterfly . '" alt="" width="240" height="210" /><div class="nums-tip" hidden=""></div></div>'
            . '<div class="nums-scrub"><button type="button" class="nums-play">Play</button><input type="range" min="0" step="1" aria-label="Day" /><output></output></div></div>'
            . '<div class="nums-side"><p class="nums-label" data-nums-range="">' . self::esc(self::range($data, $month, $b)) . '</p><div class="nums-tiles">' . $tiles . '</div></div>'
            . '</section>'
            . '<section class="nums-card nums-grow" data-nums-grow=""><div class="nums-grow-top"><h2>What players sent in, and what went into the game</h2><p class="nums-label"><span data-nums-range="">' . self::esc(self::range($data, $month, $b)) . '</span><span data-nums-day=""></span></p></div>'
            . $grow . '<div class="nums-axis" hidden=""><svg aria-hidden="true"></svg></div>'
            . '<p class="nums-more"><span data-nums-news=""></span> <a href="/whats-new/" data-nums-link="">What&#8217;s New</a> <a href="' . IdeaListPages::BASE . '">The Idea List</a></p></section>'
            . '<section class="nums-months"><h2>Month by month</h2><div class="nums-scroll" tabindex="0" role="region" aria-label="Month by month"><table><thead><tr><td></td>' . $head . '</tr></thead>' . $bodies . '</table></div>'
            . '<p class="nums-note">Counted up to the end of ' . $day($data['to']) . ', in whole days by UTC. The team\'s own characters are left out. Play time has been counted since ' . $day($data['since']['seconds']) . ' and quoins since ' . $day($data['since']['quoins']) . '. The list of changes starts on ' . $day($data['since']['added']) . '. An idea counts on the day it was first asked for, and again on the day of the release it came in; ' . number_format($data['undated']) . ' built ideas have no release on record and are left out.</p></section>'
            . '<script type="application/json" data-nums-data="">' . json_encode($data, JSON_HEX_TAG | JSON_THROW_ON_ERROR) . '</script>'
            . '</div></main>';
    }

    /** A tile's words: the Towers' floors are in theirs. */
    public static function words(array $data, string $key, int $a, int $b): string
    {
        $floors = $key === 'towers' ? (int) self::total($data, 'floors', $a, $b) : 0;
        return self::TILES[$key][self::total($data, $key, $a, $b) === 1 ? 1 : 0] . ($floors > 0 ? ', ' . number_format($floors) . ($floors === 1 ? ' floor' : ' floors') : '');
    }

    /** What the tiles count: the month, or the month so far. numbers.js writes the same words. */
    private static function range(array $data, string $month, int $b): string
    {
        $last = strtotime($data['from'] . ' UTC') + $b * 86400;
        if ($month === 'all') {
            return 'Since the start, up to ' . gmdate('M j', $last);
        }
        return 'In ' . gmdate('F', $last) . (gmdate('t', $last) === gmdate('j', $last) ? '' : ', up to ' . gmdate('M j', $last));
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
