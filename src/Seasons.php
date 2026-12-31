<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Html;

/**
 * The restoration report's Seasons section (blocks/restoration-seasons,
 * registered by Restoration): a card per holiday from the `seasons` block of
 * public/restoration/data.json, which groddle-afternoon
 * tools/restoration/seasons.mjs writes from the game's js/seasons.js. Which
 * season is on is worked out here on every request, from the windows the data
 * names, so the "On now" mark moves without a rebuild: the real-world dates on
 * Ur's clock (Pacific, the game's js/seasons.js SEASON_TIME_ZONE), Pi Day in UTC
 * as the original did, and Zilloween on Ur's own Dametime calendar. A season
 * that runs all year (the Egg Hunt, kind "always") is never marked.
 */
final class Seasons
{
    private const DAY_MS = 86_400_000;

    /** Ur's clock, which every player's holidays follow (js/seasons.js SEASON_TIME_ZONE). */
    public const UR_ZONE = 'America/Los_Angeles';

    /** The site's time zone (timezone_string, else gmt_offset), UTC when it names none. */
    public static function zone(?string $name, mixed $offset): \DateTimeZone
    {
        if ($name !== null && $name !== '') {
            try {
                return new \DateTimeZone($name);
            } catch (\Exception) {
                // An unknown name falls through to the offset.
            }
        }
        $hours = (float) $offset;
        if ($hours === 0.0) {
            return new \DateTimeZone('UTC');
        }
        $minutes = (int) round(abs($hours) * 60);
        return new \DateTimeZone(sprintf('%s%02d:%02d', $hours < 0 ? '-' : '+', intdiv($minutes, 60), $minutes % 60));
    }

    /** Whether a season's real-world window holds the moment $ms (Unix milliseconds). */
    public static function onNow(array $when, int $ms, \DateTimeZone $tz): bool
    {
        $at = (new \DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone($tz);
        [$m, $d] = array_map('intval', explode('-', $at->format('n-j')));
        switch ($when['kind'] ?? '') {
            case 'dates':
                $v = $m * 100 + $d;
                $from = (int) $when['from'][0] * 100 + (int) $when['from'][1];
                $to = (int) $when['to'][0] * 100 + (int) $when['to'][1];
                return $from <= $to ? $v >= $from && $v <= $to : $v >= $from || $v <= $to;
            case 'utc-day':
                // isPiDay: the day in UTC, or twelve hours either side of it.
                $year = (int) gmdate('Y', intdiv($ms, 1000));
                $start = (gmmktime(0, 0, 0, (int) $when['month'], (int) $when['day'], $year) - (int) $when['slackHours'] * 3600) * 1000;
                $end = $start + (24 + 2 * (int) $when['slackHours']) * 3_600_000;
                return $ms >= $start && $ms < $end;
        }
        return false;
    }

    /** Where Ur's calendar is in its Dametime Zilloween: ['on' => bool, 'ms' => until it ends, or until it next starts]. */
    public static function dametime(array $dt, int $ms): array
    {
        $year = (int) $dt['yearMs'];
        $t = (($ms - (int) $dt['epochMs']) % $year + $year) % $year;
        $from = (int) $dt['fromMs'];
        $to = (int) $dt['toMs'];
        if ($t >= $from && $t < $to) {
            return ['on' => true, 'ms' => $to - $t];
        }
        return ['on' => false, 'ms' => $t < $from ? $from - $t : $year - $t + $from];
    }

    /** "about 3 days" or "about 20 hours". */
    private static function span(int $ms): string
    {
        $hours = (int) round($ms / 3_600_000);
        if ($hours < 36) {
            $hours = max(1, $hours);
            return 'about ' . $hours . ' hour' . ($hours === 1 ? '' : 's');
        }
        $days = (int) round($ms / self::DAY_MS);
        return "about {$days} days";
    }

    /** The section: a card per season, $ms the moment to draw it for (now unless a test names one). */
    public static function draw(array $s, \DateTimeZone $tz, ?int $ms = null): string
    {
        $ms ??= (int) floor(microtime(true) * 1000);
        $cards = '';
        foreach ($s['seasons'] ?? [] as $season) {
            if (is_array($season)) {
                $cards .= self::card($season, $s, $tz, $ms);
            }
        }
        return '<ul class="season-grid" id="season-grid">' . $cards . '</ul>';
    }

    private static function icon(array $item, int $size, string $class): string
    {
        return '<img class="' . $class . '" src="' . Html::attr((string) $item['icon']) . '"'
            . (empty($item['icon3x']) ? '' : ' srcset="' . Html::attr((string) $item['icon3x']) . ' 3x"')
            . ' alt="' . Html::attr((string) ($item['name'] ?? '')) . '" title="' . Html::attr((string) ($item['name'] ?? '')) . '" width="' . $size . '" height="' . $size . '" loading="lazy" />';
    }

    private static function card(array $season, array $s, \DateTimeZone $tz, int $ms): string
    {
        $id = (string) $season['id'];
        $status = $s['status'][$season['status']] ?? ['label' => (string) $season['status'], 'tone' => 'stone', 'note' => ''];
        $on = self::onNow((array) ($season['when'] ?? []), $ms, $tz);
        $ur = !empty($season['dametime']) && isset($s['dametime']) ? self::dametime($s['dametime'], $ms) : null;

        $when = [Html::esc(ucfirst((string) $season['window']) . '.')];
        if ($ur !== null) {
            $dt = $s['dametime'];
            $line = $ur['on']
                ? sprintf('It is %s %d to %d in Ur right now, for %s more.', $dt['month'], $dt['fromDay'], $dt['toDay'], self::span($ur['ms']))
                : sprintf('Ur’s calendar next reaches %s %d in %s.', $dt['month'], $dt['fromDay'], self::span($ur['ms']));
            $when[] = Html::esc($line);
        }

        $mark = '';
        if ($on || ($ur['on'] ?? false)) {
            $mark = '<span class="season-now">' . Html::esc($on ? 'On now' : 'On now in Ur') . '</span>';
        }

        $facts = '';
        foreach ($season['facts'] ?? [] as $fact) {
            $icons = implode('', array_map(static fn (array $it): string => '<li>' . self::icon($it, 40, 'season-item') . '</li>', (array) ($fact['items'] ?? [])));
            $facts .= '<div class="season-fact"><dt>' . Html::esc((string) $fact['label']) . '</dt><dd><p>' . Html::esc((string) $fact['text']) . '</p>'
                . ($icons === '' ? '' : '<ul class="season-items">' . $icons . '</ul>') . '</dd></div>';
        }

        $badges = '';
        foreach ($season['badges'] ?? [] as $badge) {
            $art = empty($badge['icon']) ? '' : '<img src="' . Html::attr((string) $badge['icon']) . '" alt="" width="36" height="36" loading="lazy" />';
            $badges .= '<li title="' . Html::attr((string) ($badge['desc'] ?? '')) . '">' . $art . '<span>' . Html::esc((string) $badge['name']) . '</span></li>';
        }
        $secret = (int) ($season['secret'] ?? 0);
        $secretLine = $secret === 0 ? '' : ($secret === 1 ? 'And one secret badge, which shows itself once you earn it.' : "And {$secret} secret badges, which show themselves once you earn them.");
        $badgeBlock = $badges === '' && $secretLine === '' ? '' : '<div class="season-badges"><h4>Badges</h4>'
            . ($badges === '' ? '' : '<ul>' . $badges . '</ul>')
            . ($secretLine === '' ? '' : '<p>' . Html::esc($secretLine) . '</p>') . '</div>';

        return '<li class="season-card' . ($mark === '' ? '' : ' is-on') . '" id="season-' . Html::attr($id) . '" style="--season-tone: var(--' . Html::attr(preg_replace('/[^a-z]/', '', (string) ($season['tone'] ?? 'stone'))) . ')">'
            . '<div class="season-head">' . self::icon((array) $season['icon'], 56, 'season-icon')
            . '<div class="season-title"><h3>' . Html::esc((string) $season['label']) . '</h3>'
            . '<div class="season-tags"><span class="pill" style="--tone: var(--' . Html::attr(preg_replace('/[^a-z]/', '', (string) $status['tone'])) . ')" title="' . Html::attr((string) ($status['note'] ?? '')) . '">' . Html::esc((string) $status['label']) . '</span>' . $mark . '</div></div></div>'
            . '<p class="season-when">' . implode(' ', $when) . '</p>'
            . '<p class="season-blurb">' . Html::esc((string) $season['blurb']) . '</p>'
            . ($facts === '' ? '' : '<dl class="season-facts">' . $facts . '</dl>')
            . $badgeBlock
            . (empty($status['note']) ? '' : '<p class="season-source">' . Html::esc((string) $status['note']) . '</p>')
            . (empty($season['play']) ? '' : '<p class="season-play"><a class="play-link" href="' . Html::attr((string) $season['play']) . '" target="_blank" rel="noopener">Try it in solo</a></p>')
            . '</li>';
    }
}
