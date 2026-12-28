<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Html;

/**
 * The Contribute page's data blocks (blocks/contribute-shrine,
 * blocks/contribute-ledger). The shrine is drawn from public/contribute/data.json,
 * which groddle-afternoon tools/contribute/build-data.mjs writes from its
 * ledger.json. The ledger's source of truth is the site's database since
 * 2026-12-03 (ContributeLedger: the costs with their price histories and the
 * gifts, managed in the console's Contribute tab, AdminContribute), so a gift
 * shows without a deployment; until the console's one-time import has run, or
 * if the tables cannot be read, the ledger is drawn from data.json as before
 * (the game's ledger.json and build-data.mjs stay as that fallback and seed).
 *
 * The shrine is a small street of Tiny Speck's own art (CC0) with a Giant's
 * shrine on it. Drawn here it is a plain link to GitHub Sponsors, so it works
 * without scripts; contribute.js, loaded once when the block is on the page,
 * turns it into the game's verb menu (the shrine's name, what the Giant is,
 * "1 Support" and a footer line; no icon, as the game shows none for a shrine), whose Support opens Sponsors in a new tab.
 *
 * The ledger is worked out per request from the data and today's date in the
 * site's time zone (totals), so it stays current without a build: a monthly
 * cost is charged on the start date's day of every month, a yearly one on the
 * start date and each anniversary (a day past a short month's end is its last
 * day), each charge at the price in effect that day (a cost's `amounts`, its
 * price history; data.json from before price histories has one `cents`). A
 * cost is charged from its first price's day (a cost added later starts then;
 * every cost in the seed starts on or before the ledger's start) and, once
 * ended (`ends`), not on that day or after. The game's build-data.mjs
 * ledgerTotals is the same arithmetic, and the game's tests hold the two to
 * each other, from data.json and from the database. Each cost's row opens (a
 * details element, no script) on its charges, one line a charge, and their total.
 *
 * Kinsta's page cache keeps /contribute/ for visitors whatever the page's
 * Cache-Control says, so every change in the console purges it (PageCache).
 */
final class Contribute
{
    private static bool $used = false;
    private static ?array $data = null;
    private static ?array $book = null;

    /** How many of the most recent Money in entries show inline before "See all payments" opens the rest. */
    public const GIFTS_PREVIEW = 5;

    /** The street's art in design pixels (a 960 x 500 stage, scaled by the .ct-* styles in style.css): file, left, bottom, width, and a class. */
    private const DECOR = [
        ['/assets/decos/groddle/wallpaper_tree_short_1.webp', -140, 70, 820, 'ct-forest'],
        ['/assets/decos/groddle/wallpaper_tree_short_1.webp', 460, 70, 820, 'ct-forest ct-flip'],
        ['/assets/decos/groddle/tree_coniferous_fg_1.webp', 40, 82, 150, 'ct-pine'],
        ['/assets/decos/groddle/tree_coniferous_fg_2.webp', 300, 82, 170, 'ct-pine'],
        ['/assets/decos/groddle/tree_coniferous_fg_1.webp', 640, 82, 140, 'ct-pine'],
        ['/assets/decos/groddle/tree_coniferous_fg_2.webp', 840, 82, 160, 'ct-pine'],
        ['/assets/decos/groddle/bush_3.webp', 330, 90, 300, ''],
        ['/assets/decos/groddle/bush_3.webp', 700, 90, 240, 'ct-flip'],
    ];

    /** The art in front of the ground line. */
    private const FRONT = [
        ['/assets/sprites/trants/frames/trant_fruit_m10.webp', 120, 94, 230, ''],
        ['/assets/decos/groddle/groddle_bush1.webp', -30, 86, 170, ''],
        ['/assets/sprites/street-furniture/mailbox-left-idle.webp', 760, 96, 62, ''],
        ['/assets/decos/groddle/groddle_bush1.webp', 830, 86, 160, 'ct-flip'],
        ['/assets/decos/groddle/groddle_grass_2.webp', 380, 70, 70, 'ct-front'],
        ['/assets/decos/groddle/groddle_grass_2.webp', 590, 70, 64, 'ct-front ct-flip'],
    ];

    public static function register(Seams $minn, StaticRoot $root): void
    {
        $file = $root->dir . '/contribute/data.json';
        $data = static function () use ($file): array {
            if (self::$data === null) {
                $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
                self::$data = is_array($decoded) ? $decoded : [];
            }
            return self::$data;
        };
        $pending = static fn (string $what): string => '<p class="report-pending">' . Html::esc("The {$what} appears once the game is built (public/contribute/data.json).") . '</p>';
        $minn->block('blocks/contribute-shrine', static function (array $a) use ($minn, $data, $pending): string {
            $d = $data();
            if ($d === []) {
                return $pending('shrine');
            }
            self::$used = true;
            // With Stripe keys ready and the console's switch on, Support opens the site's own chooser (DonatePages); else
            // GitHub Sponsors as before.
            $stripe = Supports::offered($minn->site);
            return self::shrine($d, (string) $a['hint'], (string) $a['footer'], $stripe ? DonatePages::BASE : '');
        });
        $minn->block('blocks/contribute-ledger', static function (array $a) use ($minn, $data, $pending): string {
            // The database's ledger once imported (ContributeLedger::load reads nothing it cannot), else data.json's.
            self::$book ??= ['ledger' => ContributeLedger::loadSafely($minn->db)];
            $d = ContributeLedger::merged($data(), self::$book['ledger']);
            if (($d['costs'] ?? []) === []) {
                return $pending('ledger');
            }
            $zone = Seasons::zone((string) ($minn->site->option('timezone_string') ?? ''), $minn->site->option('gmt_offset') ?? 0);
            return self::ledger($d, (new \DateTimeImmutable('now', $zone))->format('Y-m-d'), (string) $a['note'], self::monthly($minn));
        });
        $script = $root->dir . '/contribute/contribute.js';
        $minn->footer(static fn (): string => self::$used ? '<script src="/contribute/contribute.js?v=' . (is_file($script) ? filemtime($script) : 0) . '" type="module"></script>' . "\n" : '');
    }

    /** A ledger date (YYYY-MM-DD) as [year, month, day], or null when it is no real date. */
    public static function date(string $iso): ?array
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        return [(int) $m[1], (int) $m[2], (int) $m[3]];
    }

    private static function daysIn(int $y, int $m): int
    {
        return (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->format('t');
    }

    /** How many times a cost charged every month or year from $start has been charged by $today. */
    public static function charges(array $start, string $every, array $today): int
    {
        [$y0, $m0, $d0] = $start;
        [$y, $m, $d] = $today;
        if ([$y, $m, $d] < [$y0, $m0, $d0]) {
            return 0;
        }
        if ($every === 'month') {
            return ($y - $y0) * 12 + ($m - $m0) + ($d >= min($d0, self::daysIn($y, $m)) ? 1 : 0);
        }
        $day = min($d0, self::daysIn($y, $m0));
        return ($y - $y0) + ($m > $m0 || ($m === $m0 && $d >= $day) ? 1 : 0);
    }

    /** The day of a cost's charge number $k (0 the first, on the start date), as [year, month, day]. */
    public static function chargeDay(array $start, string $every, int $k): array
    {
        [$y0, $m0, $d0] = $start;
        if ($every === 'month') {
            $n = $m0 - 1 + $k;
            $y = $y0 + intdiv($n, 12);
            $m = $n % 12 + 1;
            return [$y, $m, min($d0, self::daysIn($y, $m))];
        }
        return [$y0 + $k, $m0, min($d0, self::daysIn($y0 + $k, $m0))];
    }

    /** A cost's price history in cents, [[from, cents], ...] in date order: its `amounts`, or its one `cents` from the start. */
    private static function prices(array $c, string $start): array
    {
        if (is_array($c['amounts'] ?? null) && $c['amounts'] !== []) {
            return array_map(static fn (array $p): array => [(string) $p['from'], (int) $p['cents']], $c['amounts']);
        }
        return [[$start, (int) ($c['cents'] ?? 0)]];
    }

    /** The day a cost ended (YYYY-MM-DD, not charged on it or after), or null while it runs. */
    private static function ends(array $c): ?string
    {
        $ends = (string) ($c['ends'] ?? '');
        return self::date($ends) === null ? null : $ends;
    }

    /** The price in effect on a day (YYYY-MM-DD): the last one from on or before it (the first before them all). */
    private static function priceOn(array $prices, string $iso): int
    {
        $cents = $prices[0][1];
        foreach ($prices as [$from, $p]) {
            if ($from <= $iso) {
                $cents = $p;
            }
        }
        return $cents;
    }

    /**
     * The ledger on a day (YYYY-MM-DD): each cost's times charged, its charges
     * (day and price), total and price now, money out and in (cents), the gifts
     * counted, the difference and the months.
     */
    public static function totals(array $d, string $iso): array
    {
        $start = self::date((string) ($d['start'] ?? ''));
        $today = self::date($iso);
        if ($start === null || $today === null) {
            throw new \InvalidArgumentException('not a date: ' . ($start === null ? (string) ($d['start'] ?? '') : $iso));
        }
        $costs = [];
        $out = 0;
        foreach ($d['costs'] ?? [] as $c) {
            $every = (string) $c['every'];
            $due = self::charges($start, $every, $today);
            $prices = self::prices($c, (string) $d['start']);
            $ends = self::ends($c);
            $list = [];
            $sum = 0;
            for ($k = 0; $k < $due; $k++) {
                $on = vsprintf('%04d-%02d-%02d', self::chargeDay($start, $every, $k));
                if ($on < $prices[0][0]) {
                    continue;
                }
                if ($ends !== null && $on >= $ends) {
                    break;
                }
                $cents = self::priceOn($prices, $on);
                $list[] = ['date' => $on, 'cents' => $cents];
                $sum += $cents;
            }
            $costs[] = ['id' => (string) $c['id'], 'times' => count($list), 'cents' => $sum, 'now' => self::priceOn($prices, $iso), 'charges' => $list];
            $out += $sum;
        }
        $in = 0;
        $gifts = 0;
        foreach ($d['in'] ?? [] as $e) {
            $on = self::date((string) $e['date']);
            if ($on !== null && $on <= $today) {
                $in += (int) $e['cents'];
                $gifts++;
            }
        }
        return ['months' => self::charges($start, 'month', $today), 'costs' => $costs, 'out' => $out, 'in' => $in, 'gifts' => $gifts, 'difference' => $in - $out];
    }

    /** Cents as dollars: $86, $5.50, and a minus sign below zero. */
    public static function money(int $cents): string
    {
        $abs = abs($cents);
        return ($cents < 0 ? "\u{2212}" : '') . '$' . number_format($abs / 100, $abs % 100 === 0 ? 0 : 2);
    }

    private static function day(string $iso): string
    {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
        return $at === false ? $iso : $at->format('j F Y');
    }

    /** A ledger date (YYYY-MM-DD) as its month: Nov 2026. */
    private static function month(string $iso): string
    {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
        return $at === false ? $iso : $at->format('M Y');
    }

    /** A ledger date (YYYY-MM-DD) in a table's row: 3 Dec 2026, so it keeps to one line on a phone. */
    private static function shortDay(string $iso): string
    {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
        return $at === false ? $iso : $at->format('j M Y');
    }

    private static function ordinal(int $n): string
    {
        $tens = $n % 100;
        return $n . (($tens >= 11 && $tens <= 13) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th'));
    }

    /** One picture on the street: its place and width in design pixels (the --x, --b, --w the styles scale).
     * A sprite also names its 3x copy (every sprite here has one beside its 1x file), so a sharp screen
     * draws the tree and the mailbox sharp; the decos are already drawn from 2x art. */
    private static function art(array $a): string
    {
        [$src, $x, $b, $w, $cls] = $a;
        $set = str_starts_with($src, '/assets/sprites/') ? ' srcset="' . Html::attr(substr($src, 0, -5) . '@3x.webp') . ' 3x"' : '';
        return '<img class="ct-art' . ($cls === '' ? '' : ' ' . $cls) . '" src="' . Html::attr($src) . '"' . $set . ' alt="" loading="lazy" style="--x:' . $x . ';--b:' . $b . ';--w:' . $w . '" />';
    }

    /** The menu's foot while Support opens the support page (the block's own footer names GitHub Sponsors). */
    public const SUPPORT_FOOTER = 'Opens the support page: support the game once or monthly, to help with what it costs to run.';

    /**
     * The street with the shrine, and the verb menu its script opens over it. With $support (the Stripe chooser's
     * address, DonatePages::BASE) Support opens it in the same tab, and a line under the street links Manage your
     * support; else Support is GitHub Sponsors in a new tab. The same for every visitor, so the host's page cache can
     * keep it. No supporter is ever named here (Austin 2026-12-06: support gives nothing back, not even a thank-you
     * by name, since a benefit would mean collecting tax on it; Supports).
     */
    public static function shrine(array $d, string $hint, string $footer, string $support = ''): string
    {
        $s = $d['shrine'] ?? [];
        $sponsors = (string) ($d['sponsors'] ?? '');
        $url = Html::attr($support !== '' ? $support : $sponsors);
        $away = $support !== '' ? '' : ' target="_blank" rel="noopener"';
        $where = $support !== '' ? ': help with the costs, one time or monthly' : ': help with the costs on GitHub Sponsors (opens in a new tab)';
        $row = $support !== ''
            ? '<span class="ct-sr"> (one time or monthly)</span>'
            : '<span class="ct-ext" aria-hidden="true">↗</span><span class="ct-sr"> (GitHub Sponsors, opens in a new tab)</span>';
        // Without Stripe the line under the street is GitHub Sponsors (Austin 2026-12-06: the page's own words no longer
        // name it, so they hold either way); with it, Support is the support page and the menu's foot says so.
        $more = $sponsors === '' ? '' : '<p class="ct-sponsors-line">Or go straight to <a href="' . Html::attr($sponsors) . '" target="_blank" rel="noopener">GitHub Sponsors</a>.</p>';
        if ($support !== '') {
            $footer = self::SUPPORT_FOOTER;
            $more = '<p class="ct-support-more" data-ct-support><a href="' . Html::attr($support . '#yours') . '">Manage your support</a>'
                . ($sponsors !== '' ? ' <span aria-hidden="true">·</span> <a href="' . Html::attr($sponsors) . '" target="_blank" rel="noopener">GitHub Sponsors</a>' : '') . '</p>';
        }
        $name = Html::esc('Shrine to ' . (string) ($s['name'] ?? ''));
        $sheet = Html::attr("url('" . (string) ($s['sheet3x'] ?? $s['sheet'] ?? '') . "')");
        $back = implode('', array_map(self::art(...), self::DECOR));
        $front = implode('', array_map(self::art(...), self::FRONT));
        $hint = $hint === '' ? '' : '<p class="ct-hint" aria-hidden="true">' . Inline::html($hint) . '</p>';
        $about = Html::esc((string) ($s['description'] ?? ''));
        $footer = Inline::html($footer);
        return <<<HTML
        <div class="ct-street" data-ct-street>
          <div class="ct-frame">
            <div class="ct-stage">
              <div class="ct-sky"></div>
              {$back}
              <div class="ct-ground"></div>
              {$front}
              <span class="ct-butterfly" aria-hidden="true"></span>
              <a class="ct-shrine" id="ct-shrine" href="{$url}"{$away} data-ct-shrine>
                <span class="ct-shrine-art" style="--sheet:{$sheet}"></span>
                <span class="ct-nameplate">{$name}</span><span class="ct-sr" data-ct-sr>{$where}</span>
              </a>
            </div>
            {$hint}
          </div>
          {$more}
          <div class="ct-menu" id="ct-shrine-menu" role="menu" aria-labelledby="ct-shrine-menu-title" hidden>
            <div class="ct-menu-head">
              <div class="ct-menu-titles"><p class="ct-menu-title" id="ct-shrine-menu-title">{$name}</p><p class="ct-menu-sub">{$about}</p></div>
            </div>
            <a class="ct-menu-row" role="menuitem" href="{$url}"{$away} aria-keyshortcuts="1"><span class="ct-key" aria-hidden="true">1</span><span class="ct-label">Support</span>{$row}</a>
            <p class="ct-menu-foot">{$footer}</p>
          </div>
        </div>
        HTML;
    }

    /** The monthly support now, here and as typed in the console from elsewhere (Supports), or null when it cannot be read. */
    private static function monthly(Seams $minn): ?array
    {
        try {
            $here = (new Supports($minn->db, $minn->site, $minn->http))->monthly();
        } catch (\Throwable) {
            return null;
        }
        $there = Supports::elsewhere($minn->site);
        return ['people' => $here['people'] + $there['people'], 'cents' => $here['cents'] + $there['cents']];
    }

    /**
     * PURE: what the ledger opens with (Austin 2026-12-27: "We should be highlight number of monthly supporters and
     * monthly support. People seeing the raw profit is a discouragement"): who gives every month, what that comes to,
     * and what the game costs a month, with a bar of how much of it that covers. What came in and went out all time
     * stays in the tables under it. $m null (it cannot be read): the cost alone.
     */
    public static function tiles(?array $m, int $month, int $year): string
    {
        $tile = static fn (string $label, string $value, string $line, string $cls): string => '<div class="tile ' . $cls . '"><p class="tile-label">' . Html::esc($label) . '</p><div class="tile-num">' . Html::esc($value) . '</div><p class="tile-note">' . Html::esc($line) . '</p></div>';
        $cost = $tile('What it costs', self::money($month), 'a month' . ($year > 0 ? ', and ' . self::money($year) . ' a year' : ''), 'ct-cost');
        if ($m === null) {
            return '<div class="tiles ct-tiles">' . $cost . '</div>';
        }
        $out = '<div class="tiles ct-tiles">'
            . $tile('Monthly supporters', (string) $m['people'], $m['people'] === 0 ? 'You could be the first' : 'Thank you!', 'ct-people')
            . $tile('Monthly support', self::money($m['cents']), 'a month', 'ct-monthly')
            . $cost . '</div>';
        if ($month <= 0) {
            return $out;
        }
        $part = (int) min(100, floor($m['cents'] * 100 / $month));
        $line = $m['cents'] >= $month ? 'Monthly support covers what the game costs each month. Thank you!' : 'Monthly support covers ' . self::money($m['cents']) . ' of the ' . self::money($month) . ' the game costs each month.';
        return $out . '<div class="ct-cover"><p id="ct-cover-line">' . Html::esc($line) . '</p><div class="ct-bar" role="meter" aria-labelledby="ct-cover-line" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $part . '">' . ($part > 0 ? '<span style="width:' . $part . '%"></span>' : '') . '</div></div>';
    }

    /** The open ledger on a day: the monthly support and cost as tiles, the recurring costs, then what came in. */
    public static function ledger(array $d, string $iso, string $note, ?array $support = null): string
    {
        $t = self::totals($d, $iso);
        $start = self::date((string) $d['start']) ?? [0, 0, 0];
        $rows = '';
        $monthly = 0;
        $yearly = 0;
        foreach ($d['costs'] as $i => $c) {
            $every = (string) $c['every'];
            $cost = $t['costs'][$i];
            $now = $cost['now'];
            $from = self::prices($c, (string) $d['start'])[0][0];
            $ends = self::ends($c);
            // What a month or a year costs now: the costs that have started and not ended.
            $running = $from <= $iso && ($ends === null || $iso < $ends);
            if ($every === 'month') {
                $monthly += $running ? $now : 0;
                $when = 'Every month, on the ' . self::ordinal($start[2]);
            } else {
                $yearly += $running ? $now : 0;
                $when = 'Every year, on ' . (\DateTimeImmutable::createFromFormat('!Y-m-d', (string) $d['start']) ?: new \DateTimeImmutable())->format('j F');
            }
            if ($from > (string) $d['start']) {
                $when .= ', from ' . self::day($from);
            }
            if ($ends !== null) {
                $when .= ($ends <= $iso ? '; ended ' : ', until ') . self::day($ends);
            }
            $name = Html::esc((string) $c['name']);
            $was = '';
            foreach (array_reverse($cost['charges']) as $x) {
                if ($x['cents'] !== $now) {
                    $was = '<span class="ct-was">was ' . self::money($x['cents']) . ' until ' . Html::esc(self::month($x['date'])) . '</span>';
                    break;
                }
            }
            $lines = '';
            foreach ($cost['charges'] as $x) {
                $lines .= '<li><time datetime="' . Html::attr($x['date']) . '">' . Html::esc(self::month($x['date'])) . '</time> <span class="ct-num">' . self::money($x['cents']) . '</span></li>';
            }
            $history = $lines === ''
                ? '<p class="ct-hist-none">Not charged yet.</p>'
                : '<ul class="ct-charges" aria-label="' . Html::attr('Charges for ' . (string) $c['name']) . '">' . $lines . '</ul><p class="ct-hist-total">Total so far <span class="ct-num">' . self::money($cost['cents']) . '</span></p>';
            $rows .= '<tr><th scope="row"><details class="ct-hist"><summary><span class="ct-name">' . $name . '</span><span class="ct-every">' . Html::esc($when) . '</span></summary><div class="ct-hist-body">' . $history . '</div></details></th>'
                . '<td class="ct-when">' . Html::esc($when) . '</td><td class="ct-num ct-each">' . self::money($now) . $was . '</td><td class="ct-num ct-times">' . Html::esc((string) $cost['times']) . '</td><td class="ct-num">' . self::money($cost['cents']) . '</td></tr>';
        }
        $each = implode(' and ', array_filter([$monthly > 0 ? self::money($monthly) . ' a month' : '', $yearly > 0 ? self::money($yearly) . ' a year' : '']));
        $costs = '<h3 class="ct-sub-h" id="ct-costs-h">Recurring costs</h3><div class="ct-table-wrap"><table class="ct-table" aria-labelledby="ct-costs-h">'
            . '<thead><tr><th scope="col">Cost</th><th scope="col" class="ct-when">Charged</th><th scope="col" class="ct-num">Each time</th><th scope="col" class="ct-num ct-times">Times</th><th scope="col" class="ct-num">All time</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody>'
            . '<tfoot><tr><th scope="row">Money out<span class="ct-every">' . Html::esc($each) . '</span></th><td class="ct-when">' . Html::esc($each) . '</td><td></td><td class="ct-times"></td><td class="ct-num">' . self::money($t['out']) . '</td></tr></tfoot></table></div>';
        $today = self::date($iso);
        $entries = [];
        foreach (array_values($d['in'] ?? []) as $idx => $e) {
            $on = self::date((string) $e['date']);
            if ($on !== null && $on <= $today) {
                $entries[] = [
                    'date' => (string) $e['date'],
                    'source' => (string) $e['source'],
                    'cents' => (int) $e['cents'],
                    'idx' => $idx,
                ];
            }
        }
        // Compute chronological running totals oldest-first, then display newest-first.
        usort($entries, static fn (array $a, array $b): int => [$a['date'], $a['idx']] <=> [$b['date'], $b['idx']]);
        $running = 0;
        foreach ($entries as &$e) {
            $running += $e['cents'];
            $e['running'] = $running;
        }
        unset($e);
        $entries = array_reverse($entries);

        $count = count($entries);
        $preview = array_slice($entries, 0, self::GIFTS_PREVIEW);
        $gifts = '';
        foreach ($preview as $e) {
            $gifts .= '<tr><td class="ct-date"><time datetime="' . Html::attr($e['date']) . '">' . Html::esc(self::shortDay($e['date'])) . '</time></td><td>' . Html::esc($e['source']) . '</td><td class="ct-num">' . self::money($e['cents']) . '</td></tr>';
        }
        $more = '';
        if ($count > self::GIFTS_PREVIEW) {
            // Numbered in the order they came, as the running total counts them: the newest row is the highest.
            $sheetRows = '';
            foreach ($entries as $i => $e) {
                $sheetRows .= '<tr>'
                    . '<td class="ct-sheet-rn">' . ($count - $i) . '</td>'
                    . '<td class="ct-date"><time datetime="' . Html::attr($e['date']) . '">' . Html::esc(self::shortDay($e['date'])) . '</time></td>'
                    . '<td>' . Html::esc($e['source']) . '</td>'
                    . '<td class="ct-num">' . self::money($e['cents']) . '</td>'
                    . '<td class="ct-num ct-sheet-run">' . self::money($e['running']) . '</td>'
                    . '</tr>';
            }
            $totalMoney = self::money($t['in']);
            $more = '<p class="ct-more"><button type="button" class="ct-more-open" popovertarget="ct-gifts-all">See all ' . $count . ' payments</button></p>'
                . '<div class="ct-sheet-pop" id="ct-gifts-all" popover role="dialog" aria-labelledby="ct-gifts-all-title">'
                . '<header class="ct-sheet-head">'
                . '<div class="ct-sheet-titles"><h3 class="ct-sheet-title" id="ct-gifts-all-title">Money in</h3>'
                . '<p class="ct-sheet-sub">' . Html::esc($count . ' payments, newest first') . '</p></div>'
                . '<button type="button" class="ct-sheet-close" popovertarget="ct-gifts-all" popovertargetaction="hide" aria-label="Close" autofocus>×</button>'
                . '</header>'
                . '<div class="ct-sheet-scroll" tabindex="0" role="region" aria-label="All payments">'
                . '<table class="ct-sheet" aria-labelledby="ct-gifts-all-title">'
                . '<thead><tr><th scope="col" class="ct-sheet-rn">#</th><th scope="col">Date</th><th scope="col">From</th><th scope="col" class="ct-num">Amount</th><th scope="col" class="ct-num ct-sheet-run">Running total</th></tr></thead>'
                . '<tbody>' . $sheetRows . '</tbody>'
                . '<tfoot><tr><td class="ct-sheet-rn" aria-hidden="true"></td><th scope="row" colspan="2">Total</th><td class="ct-num">' . $totalMoney . '</td><td class="ct-sheet-run"></td></tr></tfoot>'
                . '</table></div></div>';
        }
        $in = $gifts === ''
            ? '<p class="ct-none">Nothing has come in yet.</p>'
            : '<div class="ct-table-wrap"><table class="ct-table ct-gifts" aria-labelledby="ct-in-h"><thead><tr><th scope="col">Date</th><th scope="col">From</th><th scope="col" class="ct-num">Amount</th></tr></thead><tbody>' . $gifts . '</tbody>'
                . '<tfoot><tr><th scope="row" colspan="2">' . ($more === '' ? 'Money in' : 'Money in, all ' . $count . ' payments') . '</th><td class="ct-num">' . self::money($t['in']) . '</td></tr></tfoot></table></div>' . $more;
        $asOf = 'As of ' . self::day($iso) . '.' . ($note === '' ? '' : ' ');
        return '<div class="ct-ledger" data-ct-ledger="' . Html::attr($iso) . '">'
            . self::tiles($support, $monthly, $yearly)
            . $costs
            . '<h3 class="ct-sub-h" id="ct-in-h">Money in</h3>' . $in
            . '<p class="ct-ledger-note">' . Html::esc($asOf) . Inline::html($note) . '</p>'
            . '</div>';
    }
}
