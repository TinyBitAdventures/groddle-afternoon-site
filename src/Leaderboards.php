<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
use Minn\Content\Site;
use Minn\Db;
use Minn\Html;
use Minn\Json;

/**
 * The Players page's leaderboards (systems audit 2026-11-29, row "Leaderboards"; Austin: "Could this
 * similar be an evolved /players/ page?"): /players/?board=xp|currants|streets|badges|quests, beside
 * the list's sorts, each player linking to their profile.
 *
 * Glitch ranked players on its website (glitch.com/leaderboards/xp/, /achievements/, /travellers/;
 * Wayback 2011-09-30): Rank, the player with their avatar and "Level N", and the count; ten a page,
 * paged to the end; equal counts share a rank (1, 2, 2, 4). The numbers came from the game server,
 * GSJS players/inc_admin.js 936-951 admin_get_leaderboards: xp (stats_get_xp), currants
 * (stats_get_currants), locations (counters_get_group_count('locations_visited')), achievements
 * (inc_achievements.js 691-700 achievements_get_leaderboard_count: every badge but the eight
 * "ascended" ones) and quests (inc_quests.js 1072-1076 quests_get_complete_count, each finished
 * quest once). Staff were left out (inc_admin.js 938: is_god, is_help): here, administrators.
 *
 * Here the same five come from what the site already keeps: XP, streets visited (the distinct
 * labels of the save's locations_visited group, the counter Glitch read), badges and finished
 * quests from each multiplayer save, and currants from the ledger (Ledger, the authoritative
 * count; the save's own for a character the ledger has not seen). Nothing new is collected.
 *
 * Computed and kept, not worked out on every view: a table (TABLE) holds each listed character's
 * five numbers and the save version they were read from. A board's view refreshes it at most
 * every REFRESH seconds (the site has no scheduled job), reading again only the saves whose
 * version changed, then the ledger's currants in one statement. The ranking reads that table only.
 *
 * Who appears is who the Players page lists (PlayerPages::index: level Profiles::LISTED_LEVEL and
 * up, not retired, not suspended), less administrators, and only with more than none of the count.
 */
final class Leaderboards
{
    /** The kept numbers, one row a character (minn.json). */
    public const TABLE = 'groddle_leaderboard';

    /** Site option: when the kept numbers were last refreshed (unix s). */
    public const REFRESHED = 'groddle_leaderboard_at';

    /** Ours: seconds the kept numbers are used before a board's view reads the changed saves again. */
    public const REFRESH = 600;

    /** Rows on one page of a board (Glitch's were ten; Austin asked for "top 50 or paged"). */
    public const PER_PAGE = 50;

    /** GSJS players/inc_achievements.js 691: badges that never counted on the leaderboard. */
    public const LEADERBOARDLESS = ['ascended', 'ascended_level11', 'ascended_level23', 'ascended_level31', 'ascended_level41', 'ascended_level61', 'ascended_level83', 'ascended_level101'];

    /**
     * The boards, query value => [tab label, column, [the count's word for one, for more], one line about it]. The order and
     * the first three follow glitch.com's Individuals menu (Top XP, Most Achievements, Top Travellers);
     * currants and quests are the other two numbers admin_get_leaderboards gave. Our words.
     */
    public const BOARDS = [
        'xp' => ['Top XP', 'xp', ['XP', 'XP'], 'XP comes from almost everything: learning skills, finishing quests, making things and seeing the world.'],
        'badges' => ['Most badges', 'badges', ['badge', 'badges'], 'Badges earned, each one counted once.'],
        'streets' => ['Top travellers', 'streets', ['street', 'streets'], 'Streets set foot on, each one counted once.'],
        'currants' => ['Most currants', 'currants', ['currant', 'currants'], 'Currants held right now.'],
        'quests' => ['Most quests', 'quests', ['quest', 'quests'], 'Quests finished, each one counted once.'],
    ];

    /** The board a query names, or null for the Players list. */
    public static function boardOf(mixed $value): ?string
    {
        return is_string($value) && isset(self::BOARDS[$value]) ? $value : null;
    }

    /** The page of a board from its query, at least 1. */
    public static function pageOf(mixed $value): int
    {
        return is_string($value) && ctype_digit($value) ? max(1, (int) $value) : 1;
    }

    /** A board's address (page 1 is left out). */
    public static function href(string $board, int $page = 1): string
    {
        return '/players/?' . http_build_query($page > 1 ? ['board' => $board, 'page' => (string) $page] : ['board' => $board]);
    }

    /**
     * The five numbers from one save's player state (the playerState entry, decoded). Currants are
     * the save's; the ledger's replace them when it has the character.
     *
     * @return array{xp: int, currants: int, streets: int, badges: int, quests: int}
     */
    public static function statsOf(mixed $state): array
    {
        $out = ['xp' => 0, 'currants' => 0, 'streets' => 0, 'badges' => 0, 'quests' => 0];
        if (!is_array($state)) {
            return $out;
        }
        $player = is_array($state['player'] ?? null) ? $state['player'] : [];
        $whole = static fn (mixed $v): int => is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? max(0, min(PHP_INT_MAX, (int) $v)) : 0;
        $out['xp'] = $whole($player['xp'] ?? 0);
        $out['currants'] = $whole($player['currants'] ?? 0);
        $systems = is_array($state['systems'] ?? null) ? $state['systems'] : [];
        $out['streets'] = self::distinct($systems['achievements']['groups']['locations_visited'] ?? []);
        $badges = is_array($systems['achievements']['unlocked'] ?? null) ? $systems['achievements']['unlocked'] : [];
        $out['badges'] = self::distinct(array_filter($badges, static fn (mixed $id): bool => !in_array($id, self::LEADERBOARDLESS, true)));
        $out['quests'] = self::distinct($systems['quests']['completed'] ?? []);
        return $out;
    }

    /** How many different non-empty strings a list holds. */
    private static function distinct(mixed $list): int
    {
        if (!is_array($list)) {
            return 0;
        }
        $seen = [];
        foreach ($list as $v) {
            if (is_string($v) && trim($v) !== '') {
                $seen[trim($v)] = true;
            }
        }
        return count($seen);
    }

    /**
     * Ranks for one page of counts, highest first: equal counts share a rank and the next one skips
     * (1, 2, 2, 4), as glitch.com's boards did. $above is how many characters have more than the
     * page's first count (its rank less one); $offset is how many rows come before the page.
     *
     * @param list<int> $counts
     * @return list<int>
     */
    public static function ranks(array $counts, int $above, int $offset): array
    {
        $out = [];
        $prev = null;
        $rank = $above + 1;
        foreach ($counts as $i => $n) {
            if ($prev !== null && $n !== $prev) {
                $rank = $offset + $i + 1;
            }
            $out[] = $rank;
            $prev = $n;
        }
        return $out;
    }

    /** Whether the kept numbers are due for a refresh. */
    public static function due(mixed $refreshed, int $now): bool
    {
        $at = is_string($refreshed) && ctype_digit($refreshed) ? (int) $refreshed : 0;
        return $at <= $now - self::REFRESH || $at > $now + 60;
    }

    /**
     * Brings the kept numbers up to date when they are older than REFRESH: rows for listed saves
     * whose version changed (or that have none), the ledger's currants, who is staff, and no row
     * for a save that is gone. Returns how many saves were read (0 when nothing was due).
     */
    public static function refresh(Db $db, Site $site, int $now, bool $force = false): int
    {
        if (!$force && !self::due($site->option(self::REFRESHED), $now)) {
            return 0;
        }
        // Marked first, so views arriving meanwhile use the kept numbers instead of reading too.
        $site->setOption(self::REFRESHED, (string) $now, 'off');
        $table = $db->table(self::TABLE);
        $saves = $db->table(MultiplayerSave::TABLE);
        MultiplayerSave::fillLevels($db);
        $changed = $db->rows("SELECT s.user_id, s.version FROM {$saves} s LEFT JOIN {$table} b ON b.user_id = s.user_id WHERE s.level >= " . Profiles::LISTED_LEVEL . ' AND (b.user_id IS NULL OR b.version <> s.version)');
        $read = 0;
        foreach ($changed as $row) {
            $id = (int) $row['user_id'];
            $saved = $db->row("SELECT data, version FROM {$saves} WHERE user_id = ?", [$id]);
            if ($saved === null) {
                continue;
            }
            $save = Json::decode((string) $saved['data'], or: null);
            $state = is_array($save) && is_string($save['entries']['playerState'] ?? null) ? Json::decode($save['entries']['playerState'], or: null) : null;
            $s = self::statsOf($state);
            $db->execute("REPLACE INTO {$table} (user_id, version, xp, currants, streets, badges, quests, staff, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)", [$id, (int) $saved['version'], $s['xp'], $s['currants'], $s['streets'], $s['badges'], $s['quests'], gmdate('Y-m-d H:i:s', $now)]);
            $read++;
        }
        $db->execute("DELETE b FROM {$table} b LEFT JOIN {$saves} s ON s.user_id = b.user_id WHERE s.user_id IS NULL");
        // The ledger holds the authoritative currants (Ledger); the save's stand only where it has no row.
        $db->execute("UPDATE {$table} b JOIN " . $db->table(Ledger::TABLE) . ' l ON l.user_id = b.user_id SET b.currants = l.currants');
        // Staff are left out, as Glitch's admin_get_leaderboards did (inc_admin.js 938).
        $caps = Capabilities::fromDb($db);
        foreach ($db->rows("SELECT user_id, staff FROM {$table}") as $row) {
            $staff = $caps->can((int) $row['user_id'], 'manage_options') ? 1 : 0;
            if ($staff !== (int) $row['staff']) {
                $db->execute("UPDATE {$table} SET staff = ? WHERE user_id = ?", [$staff, (int) $row['user_id']]);
            }
        }
        return $read;
    }

    /**
     * One row of a board: the rank, the tile picture (small), the name with "Level N" under it, and
     * the count, the whole row opening the profile.
     *
     * @param array{id: int, name: string, slug: string, avatar_at: ?string, level: int, count: int, rank: int} $r
     * @param array{0: string, 1: string} $unit
     */
    public static function row(array $r, array $unit, string $indent): string
    {
        $face = $r['avatar_at'] === null
            ? PlayerPages::ghost('board-art')
            : '<img class="board-art" src="' . Html::attr(Profiles::imageUrl($r['id'], 'tile', $r['avatar_at'])) . '" width="100" height="144" alt="" loading="lazy" decoding="async" />';
        $medal = $r['rank'] <= 3 ? ' board-top board-top-' . $r['rank'] : '';
        return "\n{$indent}<li class=\"board-row{$medal}\"><a href=\"/players/" . Html::attr($r['slug']) . '/">'
            . '<span class="board-rank"><span class="players-sr">Rank </span>' . $r['rank'] . '</span>'
            . "<span class=\"board-pic\">{$face}</span>"
            . '<span class="board-who"><span class="board-name">' . Html::esc($r['name']) . '</span><span class="board-level">Level ' . $r['level'] . '</span></span>'
            . '<span class="board-count">' . number_format($r['count']) . ' <span class="board-unit">' . Html::esc($r['count'] === 1 ? $unit[0] : $unit[1]) . '</span></span>'
            . '</a></li>';
    }
}
