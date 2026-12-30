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
 * The What's New page (/whats-new/; idea I967, Austin 2026-12-29: players "can't keep up with all of the improvements and
 * changes"): the highlights with their pictures, then every change by day or by version, with a calendar, a search and
 * filters. The game's What's new window shows the same lists.
 *
 *   /whats-new/#2026-12-10    that day
 *   /whats-new/#v0.100.0      that version
 *   /whats-new/#before        where the weeks before the first release are told
 *
 * It took the place of /restoration/history/, the list of every commit (Austin 2026-12-30): that address comes here, and
 * its old links to a day (#day=, #d-) open the day (whats-new.js). The commits themselves are on GitHub.
 *
 * The lists are the game's own files, never copied here: play/whats-new-all.json (each release's few lines),
 * play/changes.json (every change) and play/highlights.json with play/whats-new/ (the pictures); their rules are in the
 * game's js/whats-new-days.js. Live ships the site and the game separately, so either of the last two may not be there
 * yet: the page then reads from the releases' lines alone. The server draws the highlights and the newest releases, so the
 * page reads without JavaScript; whats-new/whats-new.js draws the rest from the same files.
 */
final readonly class WhatsNewPage
{
    public const PATH = '/whats-new/';
    public const TITLE = 'What&#8217;s New';
    public const DESCRIPTION = 'Everything new in Groddle Afternoon: the highlights with pictures, and every change by day or by version, with a calendar and a search.';

    /** The page this one replaced. */
    public const OLD = '/restoration/history/';

    /** The theme's folder as the browser asks for it. */
    private const URL = '/wp-content/themes/groddle/whats-new/';
    /** How many highlights show before "All highlights". */
    public const FEW = 4;
    /** The first highlights are the biggest of this many days up to the newest release; older ones follow, newest first. */
    public const RECENT_DAYS = 7;
    /** A newest release with fewer pictures than this also has its other lines in words. */
    public const ENOUGH_PICTURES = 3;
    /** How many releases a reader without JavaScript gets. */
    public const PLAIN = 12;

    public function __construct(private Seams $minn, private StaticRoot $root)
    {
    }

    #[Route(Method::Get, '/whats-new', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        return Response::redirect(self::PATH, 301);
    }

    /** A browser keeps the address's #day through a redirect that names none of its own. */
    #[Route(Method::Get, '/restoration/history', policy: new Policy(Access::Public))]
    #[Route(Method::Get, self::OLD, policy: new Policy(Access::Public))]
    public function old(Request $request): Response
    {
        return Response::redirect(self::PATH, 301);
    }

    #[Route(Method::Get, self::PATH, policy: new Policy(Access::Public))]
    public function page(Request $request): Response
    {
        $theme = dirname(__DIR__);
        $footer = (string) preg_replace('/<!--.*?-->\s*/s', '', (string) @file_get_contents($theme . '/parts/footer.html'));
        $asset = static fn (string $file): string => self::esc(AssetKeys::url(self::URL . $file, $theme, 'whats-new/' . $file));
        $html = "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . '<title>' . self::TITLE . " &#8211; Groddle Afternoon</title>\n"
            . '<meta name="description" content="' . self::esc(self::DESCRIPTION) . "\" />\n"
            . Extension::head()
            . '<link rel="stylesheet" href="' . $asset('whats-new.css') . "\" />\n"
            . '<script src="' . $asset('whats-new.js') . "\" defer></script>\n"
            . "</head>\n<body class=\"notes whats-new-page\">\n"
            . SiteNav::nav(SiteNav::links($this->minn, 0), self::PATH, SiteNav::badges($this->minn)) . "\n"
            . self::body(self::data($this->root->dir)) . "\n"
            . trim($footer) . "\n</body>\n</html>\n";
        $html = SocialTags::insert($html, (string) ($this->minn->site->option('home') ?? ''), $this->minn->request->path);
        return Response::html($this->minn->frontBar($html))
            ->withHeader('Cache-Control', $this->minn->reader->userId > 0 ? 'private, no-cache' : 'public, max-age=300');
    }

    // —— Pure from here on: the tests run it through php -r ——

    /**
     * What the page draws, from the built game's folder. A file that is missing or broken is an empty list and no address.
     *
     * @return array{releases: list<array<string, mixed>>, changes: int, days: int, highlights: list<array<string, mixed>>, files: array<string, string>}
     */
    public static function data(string $dir): array
    {
        $read = static function (string $file, string $list) use ($dir): array {
            $data = json_decode((string) @file_get_contents("{$dir}/play/{$file}"), true);
            return is_array($data) && is_array($data[$list] ?? null) ? array_values(array_filter($data[$list], is_array(...))) : [];
        };
        $releases = array_values(array_filter($read('whats-new-all.json', 'releases'), static fn (array $r): bool => is_string($r['version'] ?? null) && preg_match('/^\d{4}-\d\d-\d\d$/', (string) ($r['date'] ?? '')) === 1 && is_array($r['lines'] ?? null)));
        $changed = $read('changes.json', 'releases');
        $highlights = array_values(array_filter($read('highlights.json', 'highlights'), static fn (array $h): bool => isset($h['id'], $h['version'], $h['name'], $h['text']) && preg_match('/^[\w-]+\.webp$/', (string) ($h['file'] ?? '')) === 1));
        $dates = array_column($releases, 'date', 'version');
        foreach ($highlights as &$h) {
            $h['date'] = $dates[$h['version']] ?? '';
            $h['src'] = AssetKeys::url('/play/whats-new/' . $h['file'], $dir, 'play/whats-new/' . $h['file']);
        }
        unset($h);
        $files = [];
        foreach (['releases' => ['whats-new-all.json', $releases], 'changes' => ['changes.json', $changed], 'highlights' => ['highlights.json', $highlights]] as $key => [$file, $list]) {
            if ($list !== []) {
                $files[$key] = AssetKeys::url("/play/{$file}", $dir, "play/{$file}");
            }
        }
        return [
            'releases' => $releases,
            'changes' => array_sum(array_map(static fn (array $r): int => count((array) ($r['changes'] ?? [])), $changed)),
            'days' => count(array_unique(array_column($changed, 'date'))),
            'highlights' => self::order(array_values(array_filter($highlights, static fn (array $h): bool => $h['date'] !== '')), $releases[0]['date'] ?? ''),
            'files' => $files,
        ];
    }

    /** The highlights as shown: the last week's by size, then the rest, the newest first in each. @return list<array<string, mixed>> */
    public static function order(array $highlights, string $newest): array
    {
        $from = $newest === '' ? '' : gmdate('Y-m-d', strtotime($newest . ' UTC') - self::RECENT_DAYS * 86400);
        $rank = static fn (array $h): array => $h['date'] > $from ? [1, (int) ($h['size'] ?? 1), $h['date']] : [0, 0, $h['date']];
        usort($highlights, static fn (array $a, array $b): int => $rank($b) <=> $rank($a));
        return $highlights;
    }

    /** The newest release's lines that no picture speaks for, when it has too few pictures to tell its own news. @return list<string> */
    public static function untold(array $data): array
    {
        $newest = $data['releases'][0] ?? null;
        $own = array_filter($data['highlights'], static fn (array $h): bool => $h['version'] === ($newest['version'] ?? ''));
        if ($newest === null || count($own) >= self::ENOUGH_PICTURES) {
            return [];
        }
        $told = array_merge([], ...array_map(static fn (array $h): array => (array) ($h['covers'] ?? []), array_values($own)));
        return array_values(array_filter($newest['lines'], static fn (int $i): bool => !in_array($i, $told, true), ARRAY_FILTER_USE_KEY));
    }

    public static function body(array $data): string
    {
        $newest = $data['releases'][0] ?? null;
        $lead = $data['changes'] > 0
            ? '<b>' . number_format($data['changes']) . '</b> changes in <b>' . number_format($data['days']) . '</b> days. Start with the highlights, or pick any day and read all of it.'
            : 'What came with every update, newest first.';
        $cards = '';
        foreach ($data['highlights'] as $h) {
            $cards .= '<a href="#' . self::esc($h['version']) . '" data-e="' . self::esc($h['id']) . '"><img src="' . self::esc($h['src']) . '" alt="" width="1080" height="720" loading="lazy" />'
                . '<b>' . self::esc($h['name']) . '</b><small>' . self::day($h['date']) . '</small></a>';
        }
        $lines = self::untold($data);
        $plain = '';
        foreach (array_slice($data['releases'], 0, self::PLAIN) as $r) {
            $plain .= '<section><h3 id="' . self::esc($r['version']) . '">' . self::esc($r['version']) . ' <small>' . self::day($r['date']) . '</small></h3>' . self::list($r['lines']) . '</section>';
        }
        $files = '';
        foreach ($data['files'] as $key => $url) {
            $files .= ' data-' . $key . '="' . self::esc($url) . '"';
        }
        return '<main class="wnp"' . $files . '><div class="wrap">'
            . '<h1>' . self::TITLE . '</h1><p class="wnp-lead">' . $lead . '</p>'
            . ($lines === [] ? '' : '<section class="wnp-text"><h2>New in ' . self::esc($newest['version']) . '</h2>' . self::list($lines) . '</section>')
            . ($cards === '' ? '' : '<div class="top"><h2>Highlights</h2><button type="button" class="btn" data-all="" hidden="">All ' . count($data['highlights']) . ' highlights</button></div><div class="hi" data-hi="" data-few="">' . $cards . '</div>')
            . self::tools()
            . '<section class="wnp-plain" data-plain=""><h2>The newest versions</h2>' . ($plain === '' ? '<p>The list is not here right now. Please try again in a moment.</p>' : $plain) . '</section>'
            . '<section class="wnp-before" id="before"><h2>Before the first release</h2><p>The first release was on October 27, 2026. The work before it, from July on, is told in <a href="/early-beginnings/">Early beginnings</a>.</p></section>'
            . '</div><dialog aria-label="Highlight"></dialog></main>';
    }

    /** The calendar, the search and the list, empty and hidden until whats-new.js has the files. */
    private static function tools(): string
    {
        return '<div data-live="" hidden=""><section class="dig" aria-labelledby="dig-h"><div class="dig-top"><h2 id="dig-h">Dig in</h2>'
            . '<div class="row" id="mode" role="group" aria-label="Look by"><button type="button" class="btn" data-mode="day">By day</button><button type="button" class="btn" data-mode="ver">By version</button></div></div>'
            . '<div class="find"><input id="q" type="search" placeholder="Search, like piggy or tower" aria-label="Search every change" />'
            . '<div class="row" id="kinds" role="group" aria-label="Kind of change"></div><div class="row areas" id="areas" role="group" aria-label="Part of the game"></div></div>'
            . '<div class="cal" id="cal" role="group" aria-label="Changes by day"></div>'
            . '<p class="legend"><span>Fewer</span><i class="s1"></i><i class="s2"></i><i class="s3"></i><i class="s4"></i><span>More</span><span id="how"></span></p></section>'
            . '<div class="feed-top"><h2 id="what" aria-live="polite"></h2><div class="row"><button type="button" class="btn" id="prev">&#8249; Before</button><button type="button" class="btn" id="next">After &#8250;</button>'
            . '<button type="button" class="btn" id="since" hidden="">Since my last visit</button><button type="button" class="btn" id="every">Every day</button></div></div>'
            . '<div id="feed"></div><div class="more" id="more"><button type="button" class="btn"></button></div></div>';
    }

    /** @param list<string> $lines */
    private static function list(array $lines): string
    {
        return '<ul class="short">' . implode('', array_map(static fn (string $l): string => '<li>' . self::esc($l) . '</li>', array_filter($lines, is_string(...)))) . '</ul>';
    }

    private static function day(string $date): string
    {
        return gmdate('F j', (int) strtotime($date . ' UTC'));
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
