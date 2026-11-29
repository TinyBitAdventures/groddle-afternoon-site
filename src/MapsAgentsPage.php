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
 * The agents' readme for community maps (Austin 2026-11-29: players point their AI agents at a
 * readme to build their own streets): one text, two addresses (PlayerMaps' header):
 *
 *   GET /maps/agents.md   the markdown as it is (text/markdown), what an agent fetches
 *   GET /maps/agents/     the same text as a page in the site's look, drawn here from the markdown
 *
 * The text is the game's docs/maps/agents.md, which the game build copies byte for byte to
 * public/assets/content/maps-agents.md (FILE, under the static root), so the page and the .md
 * never drift. Behind groddle_maps_enabled like the rest of the map maker (off: the site's 404),
 * then public: an agent reads it without signing in. No file yet: the site's 404.
 *
 * The page's markdown is the plain subset the readme uses (markdown()): # to #### headings, fenced
 * code, paragraphs, - and 1. lists, > quotes, --- rules, | tables |, and inline `code`, **bold**,
 * *italic* and [links](url) (http, https, a path or #anchor). Every character is escaped; nothing
 * in the file is passed through as HTML.
 */
final readonly class MapsAgentsPage
{
    public const FILE = 'assets/content/maps-agents.md';
    public const PATH = '/maps/agents/';
    public const MD_PATH = '/maps/agents.md';
    public const TITLE = 'Building maps with an AI agent';
    public const STYLESHEET = '/wp-content/themes/groddle/maps/agents.css';

    public function __construct(private Seams $minn)
    {
    }

    /** Whether the readme can be served: the map maker is on and the build carries the file. */
    public static function available(Seams $minn): bool
    {
        return PlayerMaps::enabled($minn) && self::text($minn) !== null;
    }

    /** The readme's markdown from the static root, or null. */
    public static function text(Seams $minn): ?string
    {
        $file = StaticRoot::fromSite($minn)->dir . '/' . self::FILE;
        $text = is_file($file) ? @file_get_contents($file) : false;
        return is_string($text) && trim($text) !== '' ? $text : null;
    }

    #[Route(Method::Get, self::MD_PATH, policy: new Policy(Access::Public))]
    public function markdownFile(Request $request): Response
    {
        $text = $this->readme();
        return (new Response(200, [
            'Content-Type' => 'text/markdown; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=300',
            'X-Robots-Tag' => 'noindex',
        ], $text));
    }

    #[Route(Method::Get, '/maps/agents', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        $this->readme();
        return Response::redirect(self::PATH, 301);
    }

    #[Route(Method::Get, self::PATH, policy: new Policy(Access::Public))]
    public function page(Request $request): Response
    {
        $text = $this->readme();
        $footer = (string) preg_replace('/<!--.*?-->\s*/s', '', (string) @file_get_contents(dirname(__DIR__) . '/parts/footer.html'));
        $html = self::document(
            SiteNav::nav(SiteNav::links($this->minn, 0), MapsPages::LIST_PATH, SiteNav::badges($this->minn)),
            self::body($text),
            trim($footer),
            Extension::head() . '<link rel="stylesheet" href="' . Html::attr(Extension::keyed(self::STYLESHEET)) . "\" />\n"
        );
        return Response::html($this->minn->frontBar($html))
            ->withHeader('Cache-Control', 'public, max-age=300')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** The readme's text, or the site's 404 when the map maker is off or there is none. */
    private function readme(): string
    {
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RouteMiss();
        }
        return self::text($this->minn) ?? throw new RouteMiss();
    }

    /** PURE: the page's main from the markdown, with a link to the .md. */
    public static function body(string $markdown): string
    {
        return "<main class=\"band maps-agents-doc\">\n  <div class=\"wrap\">\n"
            . '    <p class="maps-agents-raw"><a href="' . self::MD_PATH . '">The same text as markdown, for your agent: ' . self::MD_PATH . "</a></p>\n"
            . '    <article class="maps-agents-text">' . self::markdown($markdown) . "</article>\n"
            . "  </div>\n</main>";
    }

    /** PURE: the whole page around its parts. */
    public static function document(string $nav, string $body, string $footer, string $head): string
    {
        return "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . "<meta name=\"robots\" content=\"noindex\" />\n"
            . '<title>' . Html::esc(self::TITLE) . " &#8211; Groddle Afternoon</title>\n"
            . '<link rel="alternate" type="text/markdown" href="' . self::MD_PATH . "\" />\n"
            . $head
            . "</head>\n<body class=\"notes maps-page maps-agents-page\">\n"
            . $nav . "\n" . $body . "\n" . $footer . "\n</body>\n</html>\n";
    }

    /**
     * PURE: the readme's markdown as HTML (the subset in the class comment). Unknown syntax stays
     * as the words it is, escaped.
     */
    public static function markdown(string $md): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $md) ?: [];
        $out = '';
        $para = [];
        $list = null;   // ['ul'|'ol', [items]]
        $quote = [];
        $ids = [];
        $flushPara = static function () use (&$para, &$out): void {
            if ($para !== []) {
                $out .= '<p>' . self::inline(implode(' ', $para)) . "</p>\n";
                $para = [];
            }
        };
        $flushList = static function () use (&$list, &$out): void {
            if ($list !== null) {
                $out .= '<' . $list[0] . '>' . implode('', array_map(static fn (string $i): string => '<li>' . self::inline($i) . '</li>', $list[1])) . '</' . $list[0] . ">\n";
                $list = null;
            }
        };
        $flushQuote = static function () use (&$quote, &$out): void {
            if ($quote !== []) {
                $out .= '<blockquote><p>' . self::inline(implode(' ', $quote)) . "</p></blockquote>\n";
                $quote = [];
            }
        };
        $flush = static function () use ($flushPara, $flushList, $flushQuote): void {
            $flushPara();
            $flushList();
            $flushQuote();
        };
        $n = count($lines);
        for ($i = 0; $i < $n; $i++) {
            $line = $lines[$i];
            if (preg_match('/^(\s*)(```|~~~)\s*([A-Za-z0-9_+-]*)\s*$/', $line, $m) === 1) {
                $flush();
                $fence = $m[2];
                $code = [];
                for ($i++; $i < $n && rtrim($lines[$i]) !== $fence && trim($lines[$i]) !== $fence; $i++) {
                    $code[] = $lines[$i];
                }
                $lang = $m[3] !== '' ? ' class="language-' . Html::attr($m[3]) . '"' : '';
                $out .= '<pre><code' . $lang . '>' . Html::esc(implode("\n", $code)) . "</code></pre>\n";
                continue;
            }
            if (trim($line) === '') {
                $flush();
                continue;
            }
            if (preg_match('/^(#{1,4})\s+(.+?)\s*#*\s*$/', $line, $m) === 1) {
                $flush();
                $level = strlen($m[1]);
                $id = self::slug($m[2]);
                $base = $id;
                for ($k = 2; isset($ids[$id]); $k++) {
                    $id = $base . '-' . $k;
                }
                $ids[$id] = true;
                $out .= "<h{$level} id=\"" . Html::attr($id) . '">' . self::inline($m[2]) . "</h{$level}>\n";
                continue;
            }
            if (preg_match('/^\s*(-{3,}|\*{3,}|_{3,})\s*$/', $line) === 1) {
                $flush();
                $out .= "<hr />\n";
                continue;
            }
            if (str_starts_with(ltrim($line), '|') && $i + 1 < $n && preg_match('/^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)*\|?\s*$/', $lines[$i + 1]) === 1) {
                $flush();
                $head = self::cells($line);
                $rows = [];
                for ($i += 2; $i < $n && str_starts_with(ltrim($lines[$i]), '|'); $i++) {
                    $rows[] = self::cells($lines[$i]);
                }
                $i--;
                $out .= '<div class="maps-agents-table"><table><thead><tr>' . implode('', array_map(static fn (string $c): string => '<th>' . self::inline($c) . '</th>', $head)) . '</tr></thead><tbody>';
                foreach ($rows as $r) {
                    $out .= '<tr>' . implode('', array_map(static fn (string $c): string => '<td>' . self::inline($c) . '</td>', $r)) . '</tr>';
                }
                $out .= "</tbody></table></div>\n";
                continue;
            }
            if (preg_match('/^\s*>\s?(.*)$/', $line, $m) === 1) {
                $flushPara();
                $flushList();
                $quote[] = $m[1];
                continue;
            }
            if (preg_match('/^\s{0,3}([-*+]|\d{1,3}[.)])\s+(.*)$/', $line, $m) === 1) {
                $flushPara();
                $flushQuote();
                $kind = ctype_digit(rtrim($m[1], '.)')) ? 'ol' : 'ul';
                if ($list !== null && $list[0] !== $kind) {
                    $flushList();
                }
                $list ??= [$kind, []];
                $list[1][] = $m[2];
                continue;
            }
            if ($list !== null && preg_match('/^\s{2,}(\S.*)$/', $line, $m) === 1) {
                // A list item's wrapped line.
                $list[1][count($list[1]) - 1] .= ' ' . $m[1];
                continue;
            }
            $flushList();
            $flushQuote();
            $para[] = trim($line);
        }
        $flush();
        return $out;
    }

    /** PURE: a heading's anchor: lowercase words joined by -. */
    public static function slug(string $text): string
    {
        $s = strtolower((string) preg_replace('/[`*_\[\]()]/', '', $text));
        $s = trim((string) preg_replace('/[^a-z0-9]+/', '-', $s), '-');
        return $s === '' ? 'section' : $s;
    }

    /** @return list<string> a table row's cells */
    private static function cells(string $line): array
    {
        $line = trim($line);
        $line = (string) preg_replace('/^\||\|$/', '', $line);
        // A \| inside a cell is a bar, not a border.
        $cells = preg_split('/(?<!\\\\)\|/', $line) ?: [];
        return array_map(static fn (string $c): string => str_replace('\\|', '|', trim($c)), $cells);
    }

    /** PURE: one line's inline markdown, escaped: `code` first (as typed), then links, **bold**, *italic*. */
    public static function inline(string $text): string
    {
        $parts = preg_split('/(`+)(.+?)\1/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $out = '';
        for ($i = 0, $n = count($parts); $i < $n; $i++) {
            if ($i % 3 === 0) {
                $out .= self::words($parts[$i]);
            } elseif ($i % 3 === 2) {
                $out .= '<code>' . Html::esc(trim($parts[$i])) . '</code>';
            }
        }
        return $out;
    }

    /** PURE: words outside code: links, bold, italic; everything else escaped. */
    private static function words(string $s): string
    {
        $out = '';
        $pos = 0;
        while (preg_match('/\[([^\]]+)\]\(([^)\s]+)\)/', $s, $m, PREG_OFFSET_CAPTURE, $pos) === 1) {
            $out .= self::emphasis(substr($s, $pos, $m[0][1] - $pos));
            $url = $m[2][0];
            $ok = preg_match('#^(https?://|/|\#)#', $url) === 1;
            $out .= $ok ? '<a href="' . Html::attr($url) . '">' . self::emphasis($m[1][0]) . '</a>' : self::emphasis($m[0][0]);
            $pos = $m[0][1] + strlen($m[0][0]);
        }
        return $out . self::emphasis(substr($s, $pos));
    }

    private static function emphasis(string $s): string
    {
        $e = Html::esc($s);
        $e = (string) preg_replace('/\*\*(\S(?:.*?\S)?)\*\*/', '<strong>$1</strong>', $e);
        return (string) preg_replace('/(?<![*\w])\*(\S(?:.*?\S)?)\*(?![*\w])/', '<em>$1</em>', $e);
    }
}
