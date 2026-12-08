<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Html;

/**
 * The Group Halls page's blocks (blocks/group-halls and blocks/group-halls-picture), drawn in full
 * from public/group-halls/data.json, which groddle-afternoon tools/group-halls-page/build-data.mjs
 * writes from the game's hall data. The page's words are core blocks in Minn (the page is made once by
 * tools/group-halls-page/to-minn.mjs); every figure, list and picture on it is drawn here, server-side,
 * so the page reads without JavaScript.
 *
 * groddle/group-halls `part`:
 * - facts: the figures in a row of tiles;
 * - lots: the ten lots by region, each opening on what its two phases ask for;
 * - phase: one lot's phase (`lot`, `phase` 1 or 2) in full;
 * - stages: the build's three stages on the lot, in each region's art;
 * - buildings: the three buildings, Tiny Speck's placeholders beside each region's own;
 * - upgrades: the Community Garden and the Mining Area, what each adds and asks for;
 * - shrine: the shrine's perks at the group's favor;
 * - origins: one step's (`step`) parts that are Glitch's and parts that are new in Groddle.
 * groddle/group-halls-picture `slot`: one picture at a phone's and a laptop's width, or a marked
 * placeholder while its shot is still to come.
 */
final class GroupHallsPage
{
    private static ?array $data = null;

    public static function register(Seams $minn, StaticRoot $root): void
    {
        $file = $root->dir . '/group-halls/data.json';
        $data = static function () use ($file): array {
            if (self::$data === null) {
                $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
                self::$data = is_array($decoded) ? $decoded : [];
            }
            return self::$data;
        };
        $pending = '<p class="report-pending">This part appears once the game is built (public/group-halls/data.json).</p>';
        $minn->block('blocks/group-halls', static function (array $a) use ($data, $pending, $root): string {
            $d = $data();
            return $d === [] ? $pending : DataKeys::html(self::part($d, $a), DataKeys::map($root->dir));
        });
        $minn->block('blocks/group-halls-picture', static function (array $a) use ($data, $pending, $root): string {
            $d = $data();
            return $d === [] ? $pending : DataKeys::html(self::picture($d, (string) ($a['slot'] ?? '')), DataKeys::map($root->dir));
        });
    }

    /** One part of the page, as its block asks. */
    public static function part(array $d, array $a): string
    {
        return match ((string) ($a['part'] ?? 'facts')) {
            'facts' => self::facts($d),
            'lots' => self::lots($d),
            'phase' => self::phase($d, (string) ($a['lot'] ?? '694'), (int) ($a['phase'] ?? 1)),
            'stages' => self::stages($d),
            'buildings' => self::buildings($d),
            'upgrades' => self::upgrades($d),
            'shrine' => self::shrine($d),
            'origins' => self::origins($d, (string) ($a['step'] ?? '')),
            default => '<p class="report-pending">' . Html::esc('There is no part called ' . (string) $a['part'] . '.') . '</p>',
        };
    }

    private static function n(int|float $v): string
    {
        return number_format((float) $v);
    }

    private static function link(array $thing): string
    {
        $name = Html::esc((string) ($thing['name'] ?? ''));
        return ($thing['url'] ?? '') !== '' ? '<a href="' . Html::attr((string) $thing['url']) . '">' . $name . '</a>' : $name;
    }

    private static function minutes(int $m): string
    {
        if ($m > 0 && $m % 60 === 0) {
            $h = intdiv($m, 60);
            return $h === 1 ? '1 hour' : $h . ' hours';
        }
        return $m === 1 ? '1 minute' : $m . ' minutes';
    }

    private static function facts(array $d): string
    {
        $f = $d['facts'] ?? [];
        $tiles = [
            [self::n((int) ($f['lots'] ?? 0)), 'hall lots, in Groddle Meadow and Groddle Forest'],
            [self::n((int) ($f['claim'] ?? 0)), 'currants to claim one (Glitch asked ' . self::n((int) ($f['claimGlitch'] ?? 0)) . ')'],
            [self::minutes((int) ($f['clockMinutes'] ?? 0)), 'to finish the first phase'],
            [self::n((int) ($f['upgrades'] ?? 0)), 'upgrades: a garden, then a mine'],
            [self::minutes((int) ($f['openHouseMinutes'] ?? 0)), 'of open house for everyone'],
            [self::n((int) ($f['groupsMax'] ?? 0)), 'groups you can be in'],
        ];
        $out = '';
        foreach ($tiles as [$num, $words]) {
            $out .= '<li class="gh-fact"><span class="gh-fact-num">' . Html::esc($num) . '</span><span class="gh-fact-words">' . Html::esc($words) . '</span></li>';
        }
        return '<ul class="gh-facts">' . $out . '</ul>';
    }

    private static function lotOf(array $d, string $job): ?array
    {
        foreach ($d['lots'] ?? [] as $lot) {
            if ((string) $lot['job'] === $job) {
                return $lot;
            }
        }
        return null;
    }

    /** The skills a phase's tool work needs, each once, in order. */
    private static function skills(array $phase): array
    {
        $out = [];
        foreach ($phase['work'] ?? [] as $w) {
            if (is_array($w['skill'] ?? null) && !isset($out[$w['skill']['id']])) {
                $out[$w['skill']['id']] = $w['skill'];
            }
        }
        return array_values($out);
    }

    private static function asks(array $phase): string
    {
        $items = '';
        foreach ($phase['items'] ?? [] as $i) {
            $items .= '<li><span class="gh-num">' . self::n((int) $i['num']) . '</span> ' . self::link($i) . '</li>';
        }
        if ((int) ($phase['currants'] ?? 0) > 0) {
            $items .= '<li><span class="gh-num">' . self::n((int) $phase['currants']) . '</span> currants</li>';
        }
        $work = '';
        foreach ($phase['work'] ?? [] as $w) {
            $skill = is_array($w['skill'] ?? null) ? ', needs ' . self::link($w['skill']) : '';
            $work .= '<li><span class="gh-num">' . self::n((int) $w['num']) . '</span> with a ' . self::link($w['tool']) . $skill . '</li>';
        }
        return '<div class="gh-asks">'
            . ($items === '' ? '' : '<div class="gh-ask"><h4 class="gh-ask-h">Things to give</h4><ul class="gh-ask-list">' . $items . '</ul></div>')
            . ($work === '' ? '' : '<div class="gh-ask"><h4 class="gh-ask-h">Tool work</h4><ul class="gh-ask-list">' . $work . '</ul></div>')
            . '</div>';
    }

    private static function lots(array $d): string
    {
        $f = $d['facts'] ?? [];
        $out = '';
        foreach ($d['regions'] ?? [] as $region) {
            $shack = $d['buildings'][$region['art']][0] ?? null;
            $art = is_array($shack) ? self::img($shack, '', 'gh-region-art', 110) : '';
            $rows = '';
            foreach ($region['lots'] as $job) {
                $lot = self::lotOf($d, (string) $job);
                if ($lot === null) {
                    continue;
                }
                $chips = implode('', array_map(static fn (array $s): string => '<li>' . Html::esc((string) $s['name']) . '</li>', self::skills($lot['phases'][0] ?? [])));
                $phases = '';
                foreach ($lot['phases'] as $i => $phase) {
                    $when = $i === 0
                        ? 'Within ' . self::minutes((int) $lot['clockMinutes']) . ' of the claim'
                        : 'Opens ' . self::minutes((int) $phase['waitMinutes']) . ' after the first, no clock';
                    $phases .= '<div class="gh-lot-phase"><h4 class="gh-lot-phase-h">Phase ' . ($i + 1) . ': ' . Html::esc((string) $phase['title']) . ' <span class="gh-when">' . Html::esc($when) . '</span></h4>' . self::asks($phase) . '</div>';
                }
                $rows .= '<li class="gh-lot"><details><summary><span class="gh-lot-name">' . Html::esc((string) $lot['name']) . '</span>'
                    . '<span class="gh-lot-skills-label">First phase tool work needs</span><ul class="gh-chips">' . $chips . '</ul></summary>'
                    . '<div class="gh-lot-body">' . ($lot['url'] !== '' ? '<p class="gh-lot-link">' . self::link(['name' => 'About ' . $lot['name'] . ' in the Encyclopedia', 'url' => $lot['url']]) . '</p>' : '') . $phases . '</div></details></li>';
            }
            $out .= '<section class="gh-region"><div class="gh-region-head">' . $art . '<h3 class="gh-region-h">' . Html::esc((string) $region['name']) . ' <span class="gh-count">' . count($region['lots']) . ' lots</span></h3></div><ul class="gh-lots">' . $rows . '</ul></section>';
        }
        $odd = implode(', ', array_map(static fn (array $o): string => $o['street'] . ' ' . $o['minutes'], $f['phase2WaitOdd'] ?? []));
        $note = 'Every lot costs ' . self::n((int) ($f['claim'] ?? 0)) . ' currants to claim. Amounts are Glitch’s divided by ' . self::n((int) ($f['divisor'] ?? 0)) . '. Open a lot to see everything it asks for.';
        return '<div class="gh-regions">' . $out . '</div><p class="gh-note">' . Html::esc($note) . '</p>';
    }

    private static function phase(array $d, string $job, int $n): string
    {
        $lot = self::lotOf($d, $job);
        $phase = $lot['phases'][$n - 1] ?? null;
        if ($lot === null || !is_array($phase)) {
            return '<p class="report-pending">' . Html::esc("There is no phase {$n} for lot {$job}.") . '</p>';
        }
        $when = $n === 1 ? 'Finish within ' . self::minutes((int) $lot['clockMinutes']) . ' of the claim.' : 'Opens ' . self::minutes((int) $phase['waitMinutes']) . ' after phase 1. No clock.';
        return '<div class="gh-phase"><p class="gh-phase-head"><strong>' . Html::esc((string) $lot['name']) . ', phase ' . $n . ': ' . Html::esc((string) $phase['title']) . '.</strong> ' . Html::esc($when) . '</p>' . self::asks($phase) . '</div>';
    }

    /** A game sprite drawn `$w` px wide: its page copy (pictures.mjs --art) when there is one, else the sprite (its 1x with the @3x beside it where it has both). */
    private static function img(array $pic, string $alt, string $cls, int $w): string
    {
        $h = (int) round($w * (int) $pic['h'] / max(1, (int) $pic['w']));
        $size = '" alt="' . Html::attr($alt) . '" width="' . $w . '" height="' . $h . '" loading="lazy" decoding="async">';
        if (($pic['page'] ?? '') !== '') {
            return '<img class="' . $cls . '" src="' . Html::attr((string) $pic['page']) . $size;
        }
        $url = '/' . ltrim((string) $pic['url'], '/');
        $lo = str_ends_with($url, '@3x.webp') ? substr($url, 0, -strlen('@3x.webp')) . '.webp' : '';
        return '<img class="' . $cls . '" src="' . Html::attr($lo !== '' ? $lo : $url) . '"' . ($lo !== '' ? ' srcset="' . Html::attr($lo) . ' 1x, ' . Html::attr($url) . ' 3x"' : '') . $size;
    }

    private static function stages(array $d): string
    {
        $s = $d['stages'] ?? [];
        $names = ['forest' => 'Groddle Forest', 'meadow' => 'Groddle Meadow'];
        $out = '';
        foreach ($s['art'] ?? [] as $art => $urls) {
            $cells = '';
            foreach ($urls as $i => $pic) {
                $from = (string) ($s['from'][$i] ?? '');
                $cells .= '<figure class="gh-stage">' . self::img(is_array($pic) ? $pic : ['url' => $pic, 'w' => $s['w'], 'h' => $s['h']], ($names[$art] ?? $art) . ' hall, stage ' . ($i + 1), 'gh-stage-img', 208) . '<figcaption><strong>Stage ' . ($i + 1) . '</strong> ' . Html::esc($from) . '</figcaption></figure>';
            }
            $out .= '<div class="gh-stage-row"><h4 class="gh-row-h">' . Html::esc($names[$art] ?? $art) . '</h4><div class="gh-stage-cells">' . $cells . '</div></div>';
        }
        return '<div class="gh-stages">' . $out . '</div>';
    }

    private static function buildings(array $d): string
    {
        $rows = [
            'glitch' => ['Glitch: Tiny Speck’s placeholders', 'gh-from-glitch'],
            'forest' => ['New: Groddle Forest halls', 'gh-from-ours'],
            'meadow' => ['New: Groddle Meadow halls', 'gh-from-ours'],
        ];
        $levels = ['shack' => 'Shack, when it is built', 'clubhouse' => 'Clubhouse, after the garden', 'mansion' => 'Mansion, after the mine'];
        $out = '';
        foreach ($rows as $key => [$title, $cls]) {
            $cells = '';
            foreach ($d['buildings'][$key] ?? [] as $b) {
                $cells .= '<figure class="gh-building">' . self::img($b, $title . ', ' . $b['name'], 'gh-building-img', 220) . '<figcaption>' . Html::esc($levels[$b['name']] ?? $b['name']) . '</figcaption></figure>';
            }
            $out .= '<div class="gh-building-row ' . $cls . '"><h4 class="gh-row-h">' . Html::esc($title) . '</h4><div class="gh-building-cells">' . $cells . '</div></div>';
        }
        return '<div class="gh-buildings">' . $out . '</div>';
    }

    private static function upgrades(array $d): string
    {
        $out = '';
        foreach ($d['upgrades'] ?? [] as $i => $u) {
            $out .= '<li class="gh-upgrade"><h3 class="gh-upgrade-h"><span class="gh-upgrade-n">' . ($i + 1) . '</span> ' . Html::esc((string) $u['title']) . '</h3><p>' . Html::esc((string) $u['desc']) . '</p>' . self::asks($u) . '</li>';
        }
        return '<ol class="gh-upgrades">' . $out . '</ol>';
    }

    private static function shrine(array $d): string
    {
        $out = '';
        foreach ($d['facts']['shrinePerks'] ?? [] as $p) {
            $out .= '<li><span class="gh-num">' . self::n((int) $p['favor']) . '</span> favor: ' . Html::esc((string) $p['label']) . '</li>';
        }
        return '<ul class="gh-perks">' . $out . '</ul>';
    }

    private static function origins(array $d, string $step): string
    {
        foreach ($d['steps'] ?? [] as $s) {
            if ((string) $s['id'] !== $step) {
                continue;
            }
            $list = static fn (array $rows): string => implode('', array_map(static fn (array $r): string => '<li>' . Html::esc((string) $r['label']) . '</li>', $rows));
            $glitch = $s['glitch'] ?? [];
            $ours = $s['ours'] ?? [];
            return '<div class="gh-origins">'
                . ($glitch === [] ? '' : '<div class="gh-origin gh-from-glitch"><h4 class="gh-origin-h">From Glitch</h4><ul>' . $list($glitch) . '</ul></div>')
                . ($ours === [] ? '' : '<div class="gh-origin gh-from-ours"><h4 class="gh-origin-h">New in Groddle</h4><ul>' . $list($ours) . '</ul></div>')
                . '</div>';
        }
        return '<p class="report-pending">' . Html::esc("There is no step called {$step}.") . '</p>';
    }

    /** One picture slot: the phone and laptop files, or the placeholder that marks a shot still to come. */
    public static function picture(array $d, string $slot): string
    {
        $pic = $d['pictures'][$slot] ?? null;
        if (!is_array($pic)) {
            return '<p class="report-pending">' . Html::esc("There is no picture slot called {$slot}.") . '</p>';
        }
        $alt = (string) ($pic['alt'] ?? '');
        if (!empty($pic['placeholder']) || ($pic['files'] ?? []) === []) {
            return '<figure class="gh-shot gh-shot-wait" data-slot="' . Html::attr($slot) . '"><div class="gh-wait" role="img" aria-label="' . Html::attr($alt) . '"><strong>Picture to come</strong><span>' . Html::esc($alt) . '</span><span class="gh-wait-for">' . Html::esc('Waits for ' . (string) ($pic['waits'] ?? 'a new shot')) . '</span></div></figure>';
        }
        // One file per width; a crop narrower than the phone width has one, drawn at its own size (never stretched).
        $files = [];
        foreach ($pic['files'] as $f) {
            $files[(int) $f['w']] ??= $f;
        }
        $big = end($files);
        $srcset = count($files) > 1 ? ' srcset="' . Html::attr(implode(', ', array_map(static fn (array $f): string => $f['url'] . ' ' . (int) $f['w'] . 'w', $files))) . '" sizes="(max-width: 760px) 100vw, ' . min(960, (int) $big['w']) . 'px"' : '';
        $eager = $slot === 'hero';
        return '<figure class="gh-shot" data-slot="' . Html::attr($slot) . '"><a href="' . Html::attr((string) $big['url']) . '"><img src="' . Html::attr((string) $big['url']) . '"' . $srcset . ' alt="' . Html::attr($alt) . '" width="' . (int) $big['w'] . '" height="' . (int) $big['h'] . '"' . ($eager ? ' fetchpriority="high"' : ' loading="lazy"') . ' decoding="async"></a></figure>';
    }
}
