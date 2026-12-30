<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Html;

/**
 * The website's Snaps page, /snaps/ (idea I471, Austin 2026-12-24; PlayerPages has the routes and the page
 * around it): the snaps players put there, newest first and grouped by day, with a Buddies tab.
 *
 * Glitch's website had a Snaps section in its top menu, everyone's photos. Ours: the days, the Buddies tab,
 * PER_DAY a player a day with a link to the rest of theirs, and the rule for what shows.
 *
 * What shows: a Snap whose owner pressed a button that names this page (Snaps::share, `page_at`: never read
 * from a date or from `public` alone), still public, not hidden by moderators and with no open report. Its
 * owner has a listed profile (Profiles::LISTED_LEVEL, not retired, not suspended) and neither they nor the
 * reader blocks the other. A Snap that hides its street says so here too (Snaps::where). Signed-in players
 * only: anyone else reads how to sign in, and gets no Snap and no count.
 *
 * A day is the day a Snap was put on the page (UTC, as the site's other dates), so an older Snap shared
 * today is seen today; its card says when it was taken.
 *
 * Paging goes by position, not by number: ?before=<time>-<id> starts after that Snap. Each day is one read of
 * the `page` index over that day alone, and a page reads at most DAYS_MAX days.
 */
final class SnapsPage
{
    /** Cards a page. */
    public const PER_PAGE = 24;

    /** A player's Snaps shown for one day; the rest are a link to their profile's Snaps. */
    public const PER_DAY = 4;

    /** Days one page looks through at most (days whose Snaps this reader may not see count too). */
    public const DAYS_MAX = 40;

    /** A day's Snaps read at most, newest first. */
    public const DAY_READ = 1500;

    public const TABS = ['' => 'Everyone', 'buddies' => 'Buddies'];

    public const PATH = '/snaps/';

    /** Which tab ?show= asks for. */
    public static function tabOf(mixed $show): string
    {
        return is_string($show) && isset(self::TABS[$show]) ? $show : '';
    }

    /** ?before= as [time, id], or null for the newest. @return array{int, int}|null */
    public static function before(mixed $value): ?array
    {
        return is_string($value) && preg_match('/^(\d{9,11})-(\d{1,18})$/', $value, $m) === 1 ? [(int) $m[1], (int) $m[2]] : null;
    }

    /** The page's address for a tab, and from a Snap on. @param array{int, int}|null $before */
    public static function href(string $tab, ?array $before = null): string
    {
        $q = array_filter(['show' => $tab, 'before' => $before === null ? '' : $before[0] . '-' . $before[1]], static fn (string $v): bool => $v !== '');
        return self::PATH . ($q === [] ? '' : '?' . http_build_query($q));
    }

    /** A day's heading: Today, Yesterday, else the date ("Monday, December 21"; with its year in another one). */
    public static function dayName(int $day, int $now): string
    {
        $today = intdiv($now, 86400) * 86400;
        return match (true) {
            $day === $today => 'Today',
            $day === $today - 86400 => 'Yesterday',
            default => gmdate(gmdate('Y', $day) === gmdate('Y', $now) ? 'l, F j' : 'l, F j, Y', $day),
        };
    }

    /**
     * PURE: a day's Snaps (newest first) as the page takes them: PER_DAY a player, the last of those carrying
     * how many more that player has that day (`more`).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function capped(array $rows): array
    {
        $all = array_count_values(array_map(static fn (array $r): int => (int) $r['user_id'], $rows));
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $who = (int) $row['user_id'];
            $seen[$who] = ($seen[$who] ?? 0) + 1;
            if ($seen[$who] <= self::PER_DAY) {
                $out[] = $row + ['more' => $seen[$who] === self::PER_DAY ? $all[$who] - self::PER_DAY : 0];
            }
        }
        return $out;
    }

    /**
     * One page for a signed-in reader: its days, each with its cards and the day's whole count, and where the
     * next page starts (null on the last).
     *
     * @param array{int, int}|null $before
     * @return array{days: list<array{day: int, snaps: int, players: int, cards: list<array<string, mixed>>}>, next: array{int, int}|null}
     */
    public static function read(Db $db, int $reader, string $tab, ?array $before, int $perPage = self::PER_PAGE): array
    {
        $days = [];
        if ($reader <= 0 || !Snaps::keepsPage($db)) {
            return ['days' => $days, 'next' => null];
        }
        MultiplayerSave::fillLevels($db);
        [$from, $args] = self::sql($db, $reader, $tab);
        $time = static fn (int $t): string => gmdate('Y-m-d H:i:s', $t);
        // The day to read next is the newest one with a Snap before $end.
        $end = $before === null ? time() + 86400 : $before[0] + 1;
        $room = $perPage;
        for ($i = 0; $i < self::DAYS_MAX; $i++) {
            $last = $db->value('SELECT MAX(page_at) FROM ' . $db->table(Snaps::TABLE) . ' WHERE page_at < ?' . ($tab === 'buddies' ? ' AND user_id IN (SELECT b.buddy_id FROM ' . $db->table(Buddies::TABLE) . ' b WHERE b.user_id = ?)' : ''), [$time($end), ...($tab === 'buddies' ? [$reader] : [])]);
            if (!is_string($last) || $last === '') {
                return ['days' => $days, 'next' => null];
            }
            $day = intdiv((int) strtotime($last . ' UTC'), 86400) * 86400;
            $rows = $db->rows("SELECT s.id, s.user_id, s.file, s.street, s.caption, s.width, s.height, s.created_at, s.place, s.edited_at, s.hide_location, s.page_at, c.name {$from} AND s.page_at >= ? AND s.page_at < ? ORDER BY s.page_at DESC, s.id DESC LIMIT " . self::DAY_READ, [...$args, $time($day), $time($day + 86400)]);
            $cards = [];
            foreach (self::capped($rows) as $row) {
                $at = [(int) strtotime($row['page_at'] . ' UTC'), (int) $row['id']];
                if ($before === null || $at[0] < $before[0] || ($at[0] === $before[0] && $at[1] < $before[1])) {
                    $cards[] = $row + ['at' => $at];
                }
            }
            if ($cards !== []) {
                if ($room === 0) {
                    return ['days' => $days, 'next' => self::endOf($days)];
                }
                $shown = array_slice($cards, 0, $room);
                $days[] = ['day' => $day, 'snaps' => count($rows), 'players' => count(array_unique(array_column($rows, 'user_id'))), 'cards' => $shown];
                $room -= count($shown);
                if (count($cards) > count($shown)) {
                    return ['days' => $days, 'next' => self::endOf($days)];
                }
            }
            $end = $day;
        }
        // Too many days with nothing for this reader: the next page goes on from here.
        return ['days' => $days, 'next' => [$end, 0]];
    }

    /** Where the page after these days starts: after its last card. @return array{int, int}|null */
    private static function endOf(array $days): ?array
    {
        $day = end($days);
        $card = $day === false ? false : end($day['cards']);
        return $card === false ? null : $card['at'];
    }

    // == For the game (idea I961) ==

    /** Cards one read of the game's Buddies tab gets. */
    public const GAME_PAGE = 24;

    /**
     * The game's cursor, a day and a Snap ("20815-123"), as read()'s [time, id]: the time a Snap was shared
     * stays here, as the game says the day only. A Snap no longer on the page: from the end of that day.
     *
     * @return array{int, int}|null
     */
    public static function cursor(Db $db, mixed $value): ?array
    {
        if (!is_string($value) || preg_match('/^(\d{1,6})-(\d{1,18})$/', $value, $m) !== 1) {
            return null;
        }
        $day = (int) $m[1] * 86400;
        if ((int) $m[2] === 0) {
            return [$day, 0];
        }
        $at = Snaps::keepsPage($db) ? $db->value('SELECT page_at FROM ' . $db->table(Snaps::TABLE) . ' WHERE id = ? AND page_at >= ? AND page_at < ?', [(int) $m[2], gmdate('Y-m-d H:i:s', $day), gmdate('Y-m-d H:i:s', $day + 86400)]) : null;
        return is_string($at) ? [(int) strtotime($at . ' UTC'), (int) $m[2]] : [$day + 86399, PHP_INT_MAX];
    }

    /**
     * The Buddies tab as the game's Snaps window reads it: what this page shows the same reader, less their
     * own Snaps. Days only, never a time, so a Snap does not say when somebody who appears offline played.
     *
     * @return array{today: string, snaps: list<array<string, mixed>>, next: ?string}
     */
    public static function forGame(Db $db, int $reader, mixed $before): array
    {
        $page = self::read($db, $reader, 'buddies', self::cursor($db, $before), self::GAME_PAGE);
        $slugs = Profiles::slugs($db);
        $snaps = [];
        foreach ($page['days'] as $day) {
            foreach ($day['cards'] as $row) {
                $slug = $slugs[(int) $row['user_id']] ?? null;
                if ($slug === null) {
                    continue;
                }
                $snaps[] = Snaps::shared($row) + [
                    'owner' => ['id' => (int) $row['user_id'], 'name' => (string) $row['name']],
                    'day' => gmdate('Y-m-d', $day['day']),
                    'more' => $row['more'],
                    'all' => "/players/{$slug}/snaps/",
                ];
            }
        }
        $next = $page['next'];
        return [
            'today' => gmdate('Y-m-d'),
            'snaps' => $snaps,
            'next' => $next === null ? null : intdiv($next[0], 86400) . '-' . $next[1],
        ];
    }

    /** What this reader may see, as FROM and WHERE (the time range follows it). @return array{string, list<int|string>} */
    private static function sql(Db $db, int $reader, string $tab): array
    {
        $ignores = $db->table(Buddies::IGNORES);
        $reports = $db->table(SnapModeration::TABLE);
        $tickets = $db->table(TicketStore::TABLE);
        $from = 'FROM ' . $db->table(Snaps::TABLE) . ' s JOIN ' . $db->table(Characters::TABLE) . ' c ON c.user_id = s.user_id'
            . ' JOIN ' . $db->table(MultiplayerSave::TABLE) . ' v ON v.user_id = s.user_id AND v.level >= ' . Profiles::LISTED_LEVEL
            . ' WHERE s.public = 1 AND s.hidden = 0'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . $db->table(Logins::TABLE) . ' rl WHERE rl.user_id = s.user_id AND rl.retired_at IS NOT NULL)'
            . ' AND NOT ' . AdminConsole::bannedSql($db, 's.user_id')
            . " AND NOT EXISTS (SELECT 1 FROM {$ignores} i WHERE (i.user_id = ? AND i.ignored_id = s.user_id) OR (i.user_id = s.user_id AND i.ignored_id = ?))"
            // A reported Snap waits off the page until its report is closed; for the one who reported it, for good.
            . " AND NOT EXISTS (SELECT 1 FROM {$reports} r LEFT JOIN {$tickets} t ON t.id = r.ticket_id WHERE r.snap_id = s.id AND (r.reporter_login = ? OR t.id IS NULL OR t.status <> 'closed'))";
        $args = [$reader, $reader, (new Logins($db))->loginOf($reader)];
        if ($tab === 'buddies') {
            $from .= ' AND s.user_id IN (SELECT b.buddy_id FROM ' . $db->table(Buddies::TABLE) . ' b WHERE b.user_id = ?)';
            $args[] = $reader;
        }
        return [$from, $args];
    }

    // == Drawing ==

    /** What a reader who is not signed in as a player gets: the way in, and nothing else. */
    public static function signedOut(): string
    {
        return "    <p class=\"players-empty\">Sign in to see the snaps players have shared.</p>\n    " . CommunityPages::signInLinks() . "\n";
    }

    /**
     * The days and their cards. $card draws one Snap (PlayerPages::snapsPageCard), given its row.
     *
     * @param array{days: list<array<string, mixed>>, next: array{int, int}|null} $page
     * @param array<int, string> $slugs
     * @param \Closure(array<string, mixed>): string $card
     */
    public static function days(array $page, array $slugs, int $now, \Closure $card): string
    {
        $out = '';
        foreach ($page['days'] as $d) {
            $items = '';
            foreach ($d['cards'] as $row) {
                $slug = $slugs[(int) $row['user_id']] ?? null;
                if ($slug === null) {
                    continue;
                }
                $items .= "\n        <li>" . $card($row);
                if ($row['more'] > 0) {
                    $items .= '<a class="snaps-more" href="' . Html::attr("/players/{$slug}/snaps/") . '">' . $row['more'] . ' more from ' . Html::esc((string) $row['name']) . '</a>';
                }
                $items .= '</li>';
            }
            $id = 'snaps-' . gmdate('Y-m-d', $d['day']);
            $count = ($d['snaps'] === 1 ? '1 snap' : number_format($d['snaps']) . ' snaps') . ' from ' . ($d['players'] === 1 ? '1 player' : number_format($d['players']) . ' players');
            $out .= "    <section class=\"snaps-day\" aria-labelledby=\"{$id}\">\n"
                . "      <div class=\"profile-section-head\"><h2 id=\"{$id}\">" . self::dayName($d['day'], $now) . "</h2><span class=\"profile-count\">{$count}</span></div>\n"
                . "      <ul class=\"profile-snaps snaps-grid\">{$items}\n      </ul>\n    </section>\n";
        }
        return $out;
    }

    /** The two tabs, the one shown marked. */
    public static function tabs(string $tab): string
    {
        $out = '';
        foreach (self::TABS as $key => $label) {
            $out .= '<a href="' . Html::attr(self::href($key)) . '"' . ($key === $tab ? ' aria-current="page"' : '') . '>' . $label . '</a>';
        }
        return "    <nav class=\"snaps-tabs\" aria-label=\"Whose snaps\">{$out}</nav>\n";
    }

    /** What the page says when it has no Snap to show. */
    public static function none(string $tab, bool $older): string
    {
        $line = match (true) {
            $older => 'No older snaps.',
            $tab === 'buddies' => 'None of your buddies have put a snap here yet.',
            default => 'No snaps here yet.',
        };
        return "    <p class=\"players-empty\">{$line} To add one of yours, open Snaps in the game's Menu, pick a snap and choose Make public.</p>\n";
    }

    /** Older, and back to the newest. @param array{int, int}|null $before @param array{int, int}|null $next */
    public static function pager(string $tab, ?array $before, ?array $next): string
    {
        if ($before === null && $next === null) {
            return '';
        }
        return '    <nav class="players-pager" aria-label="Pages">'
            . ($before === null ? '<span></span>' : '<a href="' . Html::attr(self::href($tab)) . '">Newest snaps</a>')
            . ($next === null ? '<span></span>' : '<a href="' . Html::attr(self::href($tab, $next)) . '" rel="next">Older snaps</a>')
            . "</nav>\n";
    }
}
