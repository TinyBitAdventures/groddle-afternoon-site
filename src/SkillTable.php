<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Html;

/**
 * I1148 (Austin 2026-12-31): the table of skills on a profile's Skills page, as Glitch's own Skills page
 * had it: every skill in its seven groups, the learned ones in colour and the rest faint, a count for each
 * group, and each one a link to its Encyclopedia page. The player's own page also has what they are
 * learning now, from their last save (Profiles::fromSave 'learning'); nobody else's page says so.
 */
final class SkillTable
{
    /** js/skill-tree.js SKILL_CATEGORIES, in its SKILL_CATEGORY_ORDER. */
    public const GROUPS = [14 => 'Animals', 17 => 'Growing', 16 => 'Gathering', 8 => 'Cooking', 6 => 'Alchemy', 11 => 'Industrial', 19 => 'Intellectual'];

    /** Skills nobody can learn (the Encyclopedia leaves them out too): Bureaucratic Arts III needs a badge that can't be earned. */
    public const NEVER = ['bureaucraticarts_3'];

    /** js/skills.js SKILL_POINTS_PER_SECOND. */
    private const POINTS_PER_SECOND = 10;

    /**
     * The game's whole skill list: skills.json plus the game's own ranks (js/nudgery.js withNudgery,
     * js/better-learning.js withBetterLearning), which that file does not hold.
     *
     * @param array<string, mixed> $catalog
     * @return array<string, array{name: string, level: int, group: int}>
     */
    public static function all(array $catalog): array
    {
        $out = [];
        foreach ($catalog as $id => $def) {
            if (is_array($def) && is_string($def['name'] ?? null) && $def['name'] !== '' && isset(self::GROUPS[(int) ($def['categoryId'] ?? 0)])) {
                $out[(string) $id] = ['name' => $def['name'], 'level' => (int) ($def['level'] ?? 0), 'group' => (int) $def['categoryId']];
            }
        }
        foreach ([2, 3] as $rank) {
            $out["nudgery_{$rank}"] ??= ['name' => 'Nudgery', 'level' => $rank, 'group' => 17];
        }
        for ($rank = 1; $rank <= 5; $rank++) {
            $out["betterlearning_{$rank}"] ??= ['name' => 'Better Learning', 'level' => $rank, 'group' => 19];
        }
        return $out;
    }

    /**
     * The seven groups with their skills, by name and rank.
     *
     * @param array<string, mixed> $catalog
     * @param list<string> $learned
     * @return list<array{name: string, have: int, skills: list<array{id: string, learned: bool}>}>
     */
    public static function groups(array $catalog, array $learned): array
    {
        $has = array_fill_keys($learned, true);
        $all = array_diff_key(self::all($catalog), array_fill_keys(self::NEVER, true));
        uasort($all, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: $a['level'] <=> $b['level']);
        $out = [];
        foreach (self::GROUPS as $key => $name) {
            $skills = [];
            foreach ($all as $id => $def) {
                if ($def['group'] === $key) {
                    $skills[] = ['id' => $id, 'learned' => isset($has[$id])];
                }
            }
            $out[] = ['name' => $name, 'have' => count(array_filter(array_column($skills, 'learned'))), 'skills' => $skills];
        }
        return $out;
    }

    /**
     * The one skill being learned in a save's queue (js/skills.js getActiveStudy), or null: a paused one
     * is not being learned. `left` and `total` are seconds; a study ends by the clock, so one that has run
     * out since the save is at 0 until they next play.
     *
     * @return array{id: string, left: int, total: int}|null
     */
    public static function learning(mixed $queue, int $nowMs): ?array
    {
        foreach (is_array($queue) ? $queue : [] as $id => $row) {
            if (!is_array($row) || ($row['isPaused'] ?? false) === true || !is_numeric($row['endsAt'] ?? null) || preg_match('/^[a-z0-9_]{1,80}$/', (string) $id) !== 1) {
                continue;
            }
            $points = is_numeric($row['totalPoints'] ?? null) ? max(1.0, (float) $row['totalPoints']) : 1.0;
            $factor = is_numeric($row['timeFactor'] ?? null) && $row['timeFactor'] > 0 ? (float) $row['timeFactor'] : 1.0;
            $total = max(1, (int) round(min(1e9, $points / self::POINTS_PER_SECOND * $factor)));
            $left = (int) max(0, min($total, ceil(((float) $row['endsAt'] - $nowMs) / 1000)));
            return ['id' => (string) $id, 'left' => $left, 'total' => $total];
        }
        return null;
    }

    /** "2 h 5 min left", in whole minutes. */
    public static function left(int $seconds): string
    {
        if ($seconds <= 0) {
            return 'Learned when you next play';
        }
        if ($seconds < 60) {
            return 'Less than a minute left';
        }
        $minutes = (int) ceil($seconds / 60);
        [$days, $hours, $mins] = [intdiv($minutes, 1440), intdiv($minutes % 1440, 60), $minutes % 60];
        $parts = $days > 0 ? [[$days, $days === 1 ? 'day' : 'days'], [$hours, 'h']] : [[$hours, 'h'], [$mins, 'min']];
        return implode(' ', array_map(static fn (array $p): string => "{$p[0]} {$p[1]}", array_filter($parts, static fn (array $p): bool => $p[0] > 0))) . ' left';
    }

    /**
     * The Skills page's section. `$rows` titles and pictures any list of ids (PlayerPages::skillRows).
     *
     * @param array<string, mixed> $catalog
     * @param list<string> $learned
     * @param array{id: string, left: int, total: int}|null $learning the reader's own page only
     * @param \Closure(list<string>): list<array{0: string, 1: string, 2: string}> $rows
     */
    public static function section(array $catalog, array $learned, ?array $learning, \Closure $rows): string
    {
        $groups = self::groups($catalog, $learned);
        $faces = [];
        foreach ($rows(array_merge(...array_map(static fn (array $g): array => array_column($g['skills'], 'id'), $groups))) as [$id, $title, $art]) {
            $faces[$id] = [$title, $art];
        }
        if ($learning !== null && (!isset($faces[$learning['id']]) || in_array($learning['id'], $learned, true))) {
            $learning = null;
        }
        $have = array_sum(array_column($groups, 'have'));
        $total = count($faces);
        $out = "    <section class=\"profile-section\" aria-labelledby=\"profile-skills\">\n"
            . '      <div class="profile-section-head"><h2 id="profile-skills">Skills learned</h2> <span class="profile-count">' . "{$have} of {$total} skills</span></div>\n"
            . ($learning === null ? '' : self::bar($learning, $faces[$learning['id']][0]))
            . '      <div class="skill-table">';
        foreach ($groups as $g) {
            $slug = strtolower($g['name']);
            $out .= "\n        <section class=\"skill-group\" aria-labelledby=\"skills-{$slug}\">"
                . "<div class=\"skill-group-head\"><h3 id=\"skills-{$slug}\">{$g['name']}</h3><span class=\"skill-group-n\">{$g['have']} of " . count($g['skills']) . '</span></div>'
                . '<ul class="skill-cells">';
            foreach ($g['skills'] as ['id' => $id, 'learned' => $got]) {
                [$title, $art] = $faces[$id];
                $now = $learning !== null && $learning['id'] === $id;
                $rank = preg_match('/ ([IVX]+)$/', $title, $m) === 1 ? $m[1] : '';
                $out .= '<li><a class="skill-cell' . ($got ? ' is-learned' : '') . ($now ? ' is-learning' : '') . '" href="/encyclopedia/skills/' . Html::attr($id) . '/">'
                    . '<span class="skill-cell-art' . (str_ends_with($art, '/art_brain.svg') ? ' is-brain' : '') . '"><img src="' . Html::attr($art) . '" width="77" height="104" alt="" loading="lazy" decoding="async" /></span>'
                    . "<span class=\"skill-cell-rank\" aria-hidden=\"true\">{$rank}</span>"
                    . '<span class="skill-cell-name">' . Html::esc($title) . '<span class="visually-hidden">, ' . ($got ? 'learned' : ($now ? 'learning now' : 'not learned yet')) . '</span></span></a></li>';
            }
            $out .= '</ul></section>';
        }
        return $out . "\n      </div>\n    </section>\n";
    }

    /** What the player is learning, on their own page. @param array{id: string, left: int, total: int} $learning */
    private static function bar(array $learning, string $title): string
    {
        $percent = (int) floor(100 * ($learning['total'] - $learning['left']) / $learning['total']);
        $title = Html::esc($title);
        return '      <div class="skill-learning"><img src="/assets/sprites/icons/magic_rock.webp" width="48" height="48" alt="" />'
            . '<div class="skill-learning-what"><p><span>Learning <strong>' . $title . '</strong></span> <strong class="skill-learning-left">' . self::left($learning['left']) . '</strong></p>'
            . '<div class="skill-learning-bar" role="progressbar" aria-label="Learning ' . $title . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $percent . '"><span style="width:' . $percent . '%"></span></div>'
            . "<p class=\"skill-learning-note\">From your last save. Only you can see this.</p></div></div>\n";
    }
}
