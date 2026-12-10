<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Html;

/**
 * The Restored animations page's data block (blocks/anim-showcase, /restoration/animations/),
 * drawn in full from public/restoration/animations/data.json, which groddle-afternoon
 * tools/anim-showcase/build-data.mjs writes from the game: every item animation the remake plays
 * again from Tiny Speck's files, each card with its name, a one-line note and its Encyclopedia
 * page. The page's words are core blocks in Minn (tools/anim-showcase/to-minn.mjs made it once).
 *
 * Everything is drawn here, server-side, so the page reads without JavaScript. Each card's
 * picture is the Encyclopedia's own preview (figure.cat-anim, the JSON its item pages carry),
 * which the game's encyclopedia/items/anim-preview.js plays: nothing loads until a card nears
 * the screen, a card plays only while on screen and the tab is shown, under reduced motion it
 * draws a still, and on a phone it shows its still and plays on a tap. The script goes in the footer only on a page that draws a card.
 *
 * groddle/anim-showcase `part`:
 * - facts: the counts in a row of tiles;
 * - styles, pieces, tools, potions, powders: one group's cards;
 * - still: the styles whose source frames never move, named.
 */
final class AnimShowcase
{
    public const SCRIPT = '/encyclopedia/items/anim-preview.js';
    private const GROUPS = ['styles', 'pieces', 'tools', 'potions', 'powders'];

    private static bool $cards = false;
    private static bool $drawn = false;
    private static ?array $data = null;

    public static function register(Seams $minn, StaticRoot $root): void
    {
        $file = $root->dir . '/restoration/animations/data.json';
        $minn->block('blocks/anim-showcase', static function (array $a) use ($file, $root): string {
            if (self::$data === null) {
                $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
                self::$data = is_array($decoded) ? $decoded : [];
            }
            if (self::$data === []) {
                return '<p class="report-pending">The animations appear once the game is built (public/restoration/animations/data.json).</p>';
            }
            self::$drawn = true;
            return self::part(self::$data, (string) ($a['part'] ?? 'facts'), DataKeys::map($root->dir));
        });
        $minn->footer(static fn (): string => self::$cards
            ? '<script src="' . Html::attr(AssetKeys::url(self::SCRIPT, $root->dir, ltrim(self::SCRIPT, '/'))) . '" type="module"></script>' . "\n"
            : '');
    }

    /** Whether this request drew a part (the page then gets the report's section menu, ReportMenu). */
    public static function drawn(): bool
    {
        return self::$drawn;
    }

    /** One part of the page, as its block asks. */
    public static function part(array $d, string $part, array $keys = ['epoch' => '', 'files' => []]): string
    {
        if (in_array($part, self::GROUPS, true)) {
            return self::group($d, $part, $keys);
        }
        return match ($part) {
            'facts' => self::facts($d),
            'still' => self::still($d),
            default => '<p class="report-pending">' . Html::esc("There is no part called {$part}.") . '</p>',
        };
    }

    private static function n(int|float $v): string
    {
        return number_format((float) $v);
    }

    private static function facts(array $d): string
    {
        $c = $d['counts'] ?? [];
        $fps = array_map('intval', (array) ($d['fps'] ?? []));
        $use = (int) ($c['tools'] ?? 0) + (int) ($c['potions'] ?? 0) + (int) ($c['powders'] ?? 0);
        $tiles = [
            [self::n((int) ($c['animations'] ?? 0)), 'animations playing again'],
            [self::n((int) ($c['items'] ?? 0)), 'items in the Encyclopedia that move'],
            [self::n((int) ($c['styles'] ?? 0)), 'furniture styles'],
            [self::n($use), 'tools, potions and powders, as you use them'],
            [self::n((int) ($c['frames'] ?? 0)), 'frames, each one drawn from Tiny Speck’s files'],
            [implode(' or ', array_map(self::n(...), $fps)), 'frames a second, the speed Glitch played them'],
        ];
        $out = '';
        foreach ($tiles as [$num, $words]) {
            $out .= '<li class="gh-fact"><span class="gh-fact-num">' . Html::esc($num) . '</span><span class="gh-fact-words">' . Html::esc($words) . '</span></li>';
        }
        return '<ul class="gh-facts as-facts">' . $out . '</ul>';
    }

    private static function group(array $d, string $id, array $keys): string
    {
        foreach ($d['groups'] ?? [] as $group) {
            if (($group['id'] ?? '') === $id) {
                $cards = implode('', array_map(static fn (array $c): string => self::card($c, $keys), $group['cards'] ?? []));
                if ($cards !== '') {
                    self::$cards = true;
                }
                return '<ul class="as-grid" data-group="' . Html::attr($id) . '">' . $cards . '</ul>';
            }
        }
        return '<p class="report-pending">' . Html::esc("There is no group called {$id}.") . '</p>';
    }

    /** A path from the site root without its leading slash, content-keyed (the preview adds data-root's "/"). */
    private static function rel(string $path, array $keys): string
    {
        return $path === '' ? '' : ltrim(DataKeys::url('/' . ltrim($path, '/'), $keys), '/');
    }

    private static function card(array $c, array $keys): string
    {
        $cfg = (array) ($c['cfg'] ?? []);
        $cfg['src'] = self::rel((string) ($cfg['src'] ?? ''), $keys);
        if (isset($cfg['sheets'])) {
            $cfg['sheets'] = array_map(static fn ($s): ?string => is_string($s) ? self::rel($s, $keys) : null, (array) $cfg['sheets']);
        }
        if (is_string($cfg['poster'] ?? null)) {
            $cfg['poster'] = self::rel($cfg['poster'], $keys);
        }
        $w = max(1, (int) ($c['w'] ?? 1));
        $h = max(1, (int) ($c['h'] ?? 1));
        $name = (string) ($c['name'] ?? '');
        $icon = (string) ($c['icon'] ?? '');
        // Without JavaScript the canvas stays empty: the item's own icon stands in.
        $still = $icon === '' ? '' : '<noscript><img class="as-icon" src="/' . Html::attr(self::rel($icon, $keys)) . '" alt="" loading="lazy" decoding="async" /></noscript>';
        $meta = [self::n((int) ($c['frames'] ?? 0)) . ' frames', (string) ($c['where'] ?? '')];
        $status = (string) ($c['status'] ?? '');
        return '<li class="as-card">'
            . '<figure class="cat-anim as-pic" data-anim="' . Html::attr((string) json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '" data-root="/">'
            . '<canvas class="cat-anim-pic" width="' . $w . '" height="' . $h . '" aria-hidden="true"></canvas>' . $still
            . '</figure>'
            . '<h3 class="as-name"><a href="' . Html::attr((string) ($c['url'] ?? '')) . '">' . Html::esc($name) . '</a></h3>'
            . '<p class="as-note">' . Html::esc((string) ($c['note'] ?? '')) . '</p>'
            . '<p class="as-meta">' . Html::esc(implode(' · ', array_filter($meta))) . ($status !== '' ? ' <span class="as-status">' . Html::esc($status) . '</span>' : '') . '</p>'
            . '</li>';
    }

    private static function still(array $d): string
    {
        $rows = (array) ($d['still'] ?? []);
        if ($rows === []) {
            return '';
        }
        $items = '';
        foreach ($rows as $s) {
            $items .= '<li><a href="' . Html::attr((string) ($s['url'] ?? '')) . '">' . Html::esc((string) ($s['name'] ?? '')) . '</a>'
                . ' <span class="as-still-of">' . Html::esc((string) ($s['of'] ?? '')) . ', ' . self::n((int) ($s['frames'] ?? 0)) . ' frames alike</span></li>';
        }
        return '<p class="as-still-count">' . Html::esc(self::n(count($rows)) . (count($rows) === 1 ? ' style' : ' styles') . ' that stay still:') . '</p><ul class="as-still">' . $items . '</ul>';
    }
}
