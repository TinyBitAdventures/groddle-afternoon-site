<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Html;

/**
 * "Nearly there" on your own player page (idea I942, the smaller version: Austin 2026-12-30): the three
 * badges you are closest to, seen only by the page's owner. The order is the Achievements window's Closest
 * to done (the game's js/badge-sort.js sortBadgeRows: how far along on average over a badge's conditions,
 * then how many are left, then the name), from the counts the save already keeps. Ours: glitch.com's
 * profiles showed earned badges only.
 *
 * Never here: an earned badge, one nobody can earn yet, one not begun, so a secret badge says nothing
 * until its owner has started it, as in the window.
 */
final class NearBadges
{
    /** How many show. */
    public const SHOWN = 3;

    /** Badges asking for more than the game has (the game's js/achievements.js achievementOutOfReach). */
    public const OUT_OF_REACH = ['covered_in_epic_win', 'epic_poet', 'epic_urian'];

    /**
     * The nearest badges, nearest first.
     *
     * @param mixed $kept the save's systems.achievements (unlocked, progress)
     * @param array<string, mixed> $catalogue assets/content/achievements.json, by id
     * @return list<array{id: string, name: string, desc: string, part: float, left: int, says: string}>
     */
    public static function nearest(mixed $kept, array $catalogue, int $limit = self::SHOWN): array
    {
        $progress = is_array($kept) && is_array($kept['progress'] ?? null) ? $kept['progress'] : [];
        $unlocked = is_array($kept['unlocked'] ?? null) ? $kept['unlocked'] : [];
        $out = [];
        foreach ($progress as $id => $at) {
            $def = $catalogue[$id] ?? null;
            if (!is_array($def) || !is_string($def['name'] ?? null) || in_array($id, self::OUT_OF_REACH, true) || in_array($id, $unlocked, true)) {
                continue;
            }
            $counts = is_array($at) && is_array($at['progress'] ?? null) ? $at['progress'] : [];
            $far = self::far(is_array($def['conditions'] ?? null) ? $def['conditions'] : [], $counts);
            if ($far !== null && $far['part'] > 0) {
                $out[] = ['id' => (string) $id, 'name' => $def['name'], 'desc' => is_string($def['desc'] ?? null) ? $def['desc'] : ''] + $far;
            }
        }
        usort($out, static fn (array $a, array $b): int => $b['part'] <=> $a['part'] ?: $a['left'] <=> $b['left'] ?: strcasecmp($a['name'], $b['name']));
        return array_slice($out, 0, $limit);
    }

    /**
     * How far along a badge is (js/badge-sort.js badgeProgress): 0 to 1, how many it still asks for, and
     * its words: "38 of 41" for one count, "12 to go" for several, hours for time played (kept in seconds).
     *
     * @param array<mixed> $conditions
     * @param array<mixed> $counts
     * @return array{part: float, left: int, says: string}|null
     */
    private static function far(array $conditions, array $counts): ?array
    {
        $part = 0.0;
        $left = 0;
        $n = 0;
        $says = '';
        foreach ($conditions as $c) {
            $num = is_array($c) && is_numeric($c['num'] ?? null) ? (float) $c['num'] : 0.0;
            if ($num <= 0) {
                continue;
            }
            $cur = $counts[$c['name'] ?? ''] ?? 0;
            $cur = min($num, max(0.0, is_numeric($cur) ? (float) $cur : 0.0));
            $hours = ($c['group'] ?? '') === 'time_played';
            $part += $cur / $num;
            $left += (int) ceil($hours ? ($num - $cur) / 3600 : $num - $cur);
            $n++;
            $h = static fn (float $s): string => (string) (floor($s / 360) / 10);
            $says = $hours ? $h($cur) . ' of ' . $h($num) . ' hours' : number_format(floor($cur)) . ' of ' . number_format($num);
        }
        return $n === 0 ? null : ['part' => $part / $n, 'left' => $left, 'says' => $n === 1 ? $says : number_format($left) . ' to go'];
    }

    /** The section, or nothing when no badge is begun. @param list<array<string, mixed>> $near */
    public static function section(array $near): string
    {
        if ($near === []) {
            return '';
        }
        $cards = '';
        foreach ($near as $b) {
            $cards .= "\n        <li><img src=\"/assets/badges/" . Html::attr($b['id']) . '.webp" width="60" height="60" alt="" loading="lazy" decoding="async" />'
                . '<span class="profile-near-words"><b>' . Html::esc($b['name']) . '</b>'
                . ($b['desc'] === '' ? '' : '<small>' . Html::esc($b['desc']) . '</small>')
                . '<span class="profile-near-bar" aria-hidden="true"><i style="width:' . max(2, (int) floor($b['part'] * 100)) . '%"></i></span>'
                . '<span class="profile-near-says">' . Html::esc($b['says']) . '</span></span></li>';
        }
        return "    <section class=\"profile-section\" aria-labelledby=\"profile-near\">\n"
            . "      <div class=\"profile-section-head\"><h2 id=\"profile-near\">Nearly there</h2> <span class=\"profile-count\">Only you see this part</span></div>\n"
            . "      <ul class=\"profile-near\">{$cards}\n      </ul>\n    </section>\n";
    }
}
