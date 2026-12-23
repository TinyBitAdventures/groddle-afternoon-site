<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * Votes on community maps (Austin 2026-11-29: "Everyone should be able to vote on maps"; the plan's
 * phase B rule, research/coverage/community-maps-plan-2026-11-29.md 3.2: up only, after playing,
 * your own too, below). A map here is a map shared with testers (PlayerMaps share) whose owner the maps
 * gate still allows: the maps /maps/ lists. The clothes players submit (CommunityClothes, Austin 2026-12-22:
 * "a unified voting system with filters for maps and clothing") are voted on by these same rules, routes and
 * tables, under the key "c-<id>", which no map id can be; trying them on is what playing is to a map.
 *
 * - Up only: a vote is there or not. One a login (Logins: a login's characters share one vote, so
 *   alternate characters never stack), kept on the map (groddle_map_votes, PRIMARY KEY map_id and
 *   login_id; user_id is the character that cast it, so the smoke cleanup sweeps a throwaway's).
 * - After playing: a player's play is recorded here when the map's play bundle loads for them
 *   (PlayerMaps play, the session's, any of a login's characters counts; once a day a character:
 *   groddle_map_plays). A guest's play is not recorded, and a map key's fetch never is (an agent
 *   playing is not the person playing).
 * - Your own too (Austin 2026-12-22, "Let makers vote too"; until then a maker's login could not): the same rules,
 *   so a maker plays it first and has the one vote.
 * - A minimum (Austin 2026-11-29): the voter's login has a character at MIN_LEVEL (5) or higher and
 *   an account at least MIN_DAYS (3) old (minimum()). Below it the button says why. Taking a vote
 *   back never needs it.
 * - Versions (Austin 2026-12-22: "For voting on community creations, votes need tracked per version"): a vote is
 *   for the version it was cast on (groddle_map_version_votes), and each version shows its own. The map's own
 *   count stays one number over all of them: groddle_map_votes still has one row a login, so a player who
 *   votes for v1, v2 and v2.1 counts once for the map and once for each. A version is voted on after playing
 *   that version (groddle_map_version_plays). Votes and plays from before a map had versions, or before they
 *   were tracked, are the first version's: that is what was there to vote on.
 * - Players only: signed in, with a character, not suspended. A map key cannot vote (a vote is
 *   the person's): 403 maps_key_scope.
 * - Rate: PER_MINUTE changes a minute and PER_HOUR an hour a login (a cast or a take-back, logged in
 *   groddle_map_vote_log); past either 429 maps_rate {retryAfter} with Retry-After.
 * - Who voted is for administrators only (GET admin/maps/votes); players see counts and their own.
 *
 * Routes (groddle/v1/, the session's cookie and REST nonce; behind groddle_maps_enabled like the
 * rest of the maps, 404 maps_disabled when it is off):
 *
 *   POST   maps/{id}/vote[?v=<name>]  the version called that (else the main one; none on a map without any);
 *                                  the answer then has version and versionVotes too. 404 maps_version_not_found
 *                                  {"id","votes","mine":Mine}: the caller's login votes (200 the same
 *                                  when it already had). 401 signed out; 403 maps_key_scope,
 *                                  maps_not_player, maps_suspended,
 *                                  maps_vote_minimum {why, minLevel, minDays}, maps_vote_not_played;
 *                                  404 maps_not_found (not a listed map); 429 maps_rate
 *   DELETE maps/{id}/vote          {"id","votes","mine":Mine}: the vote taken back (200 the same when
 *                                  there was none); the same refusals but the minimum and not played
 *   GET    admin/maps/votes[?map=] {"maps":[{id, title, owner:{id, name}, votes, plays,
 *                                  voters:[{user:{id, name}, login, at}]}]}: manage_options only,
 *                                  every listed map (or the one asked for), most votes first;
 *                                  plays counts the characters who loaded it. 404 maps_disabled too
 *
 *   GET    admin/maps/proposals    {"proposals":[Proposal]}: manage_options only. Propose for Ur (#1551,
 *                                  Austin 2026-12-18 pick A; ours): every map its maker proposed
 *                                  (PlayerMaps propose), the waiting ones first (oldest first), then
 *                                  the decided ones (newest decision first). 404 maps_disabled too
 *   POST   admin/maps/proposals/{id} {decision: "accept"|"decline"}
 *                                  {"proposal":Proposal}: records the administrator's decision and
 *                                  nothing more (linking a map into the world stays the builder CLI's
 *                                  tools/builder/cli.mjs link-world, by hand). A decision may be
 *                                  changed. 400 maps_bad_decision; 404 maps_not_found (no proposal)
 *
 *   Proposal: {id, title, owner:{id, name}, votes, plays, shared, archived, ownerAllowed, ur:
 *   PlayerMaps' Ur, decidedBy:{id, name}|null, play: "/play/?mapdraft=<id>", card: "/maps/#map-<id>"}
 *
 *   Mine: {voted, played, canVote, why}: why is null when canVote, else signed_out, not_player,
 *   suspended, level_new, level, new (the minimum) or not_played (the reason the vote button
 *   is off; WHY has each in words). The play bundle carries the
 *   same under draft.vote with the count (PlayerMaps play), and maps/shared on each row.
 *
 * The /maps/ cards' button posts to MapsPages' form route (no JavaScript), or calls these routes
 * (maps/maps.js); both go through cast() and takeBack().
 */
final readonly class MapVotes
{
    public const VOTES = 'groddle_map_votes';
    public const PLAYS = 'groddle_map_plays';
    public const LOG = 'groddle_map_vote_log';
    public const VERSION_VOTES = 'groddle_map_version_votes';
    public const VERSION_PLAYS = 'groddle_map_version_plays';
    /** Vote changes (cast or take back) a login may make in a minute, and in an hour. */
    public const PER_MINUTE = 10;
    public const PER_HOUR = 60;
    /** The minimum to vote (Austin 2026-11-29): a character of the login at this level or higher ... */
    public const MIN_LEVEL = 5;
    /** ... and the login's account at least this many days old. */
    public const MIN_DAYS = 3;
    public const WHY = [
        'signed_out' => 'Sign in and play a map to vote on it.',
        'not_player' => 'Make a character to vote on maps.',
        'suspended' => 'This account is suspended.',
        'level_new' => 'You can vote once you reach level 5 and your account is 3 days old.',
        'level' => 'You can vote once you reach level 5.',
        'new' => 'You can vote once your account is 3 days old.',
        'not_played' => 'Play this map first, then you can vote on it.',
    ];
    /** The same for clothes players submit (CommunityClothes, under the key "c-<id>"), where the words differ. */
    public const WHY_CLOTHES = [
        'signed_out' => 'Sign in and try it on to vote for it.',
        'not_player' => 'Make a character to vote.',
        'not_played' => 'Try it on first, then you can vote for it.',
    ];
    private const BASE = '/groddle/v1/maps';

    public function __construct(private Seams $minn)
    {
    }

    /**
     * Who the session's user is to the votes: 'signed_out', 'not_player' (no character),
     * 'suspended' or 'player'; and the user id.
     *
     * @return array{0: string, 1: int}
     */
    public static function viewer(Seams $minn): array
    {
        $user = $minn->user();
        if ($user === null) {
            return ['signed_out', 0];
        }
        return [self::standing($minn->db, $user->id), $user->id];
    }

    /** 'not_player', 'suspended' or 'player' for a signed-in user. */
    public static function standing(Db $db, int $id): string
    {
        if ($id <= 0 || $db->value('SELECT 1 FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$id]) === null) {
            return 'not_player';
        }
        return AdminConsole::banned($db, $id) !== null ? 'suspended' : 'player';
    }

    /** Whether a map (BuilderStore::find's row) is one players vote on: shared, live, its owner allowed. @param array<string, mixed>|null $row */
    public static function listed(Seams $minn, ?array $row): bool
    {
        return $row !== null && $row['state'] !== 'archived' && $row['owner'] > 0 && $row['shared'] && PlayerMaps::allowedUser($minn, $row['owner']) === 'allowed';
    }

    /** PURE: a WHY key in words, for a map or a piece of clothing ("c-<id>"). */
    public static function words(string $id, string $why): string
    {
        return (str_starts_with($id, 'c-') ? self::WHY_CLOTHES[$why] ?? null : null) ?? self::WHY[$why] ?? self::WHY['signed_out'];
    }

    /** Who made what players vote on: a listed map, or clothes on the rail ("c-<id>"); null when it is neither. */
    public static function maker(Seams $minn, string $id): ?int
    {
        if (str_starts_with($id, 'c-')) {
            return CommunityClothes::ownerOf($minn, $id);
        }
        $row = (new BuilderStore($minn->db))->find($id);
        return self::listed($minn, $row) ? (int) $row['owner'] : null;
    }

    /** Record that a character played a map (or tried clothes on) today (UTC); nothing for a guest. */
    public static function recordPlay(Db $db, string $map, int $user, ?int $now = null, ?int $n = null): void
    {
        if ($user <= 0) {
            return;
        }
        if ($n !== null) {
            // Played before versions were tracked: that was the first one, and stays so beside this.
            $first = (int) $db->value('SELECT MIN(n) FROM ' . $db->table(MapVersions::TABLE) . ' WHERE map_id = ?', [$map]);
            if ($first > 0 && $db->value('SELECT 1 FROM ' . $db->table(self::PLAYS) . ' WHERE map_id = ? AND user_id = ? LIMIT 1', [$map, $user]) !== null && $db->value('SELECT 1 FROM ' . $db->table(self::VERSION_PLAYS) . ' WHERE map_id = ? AND user_id = ? LIMIT 1', [$map, $user]) === null) {
                $db->execute('INSERT IGNORE INTO ' . $db->table(self::VERSION_PLAYS) . ' (map_id, n, user_id) VALUES (?, ?, ?)', [$map, $first, $user]);
            }
            $db->execute('INSERT IGNORE INTO ' . $db->table(self::VERSION_PLAYS) . ' (map_id, n, user_id) VALUES (?, ?, ?)', [$map, $n, $user]);
        }
        $db->execute('INSERT IGNORE INTO ' . $db->table(self::PLAYS) . ' (map_id, user_id, day) VALUES (?, ?, ?)', [$map, $user, gmdate('Y-m-d', $now ?? time())]);
    }

    /**
     * Votes on each map: id => count (0 for a map with none).
     *
     * @param list<string> $maps
     * @return array<string, int>
     */
    public static function counts(Db $db, array $maps): array
    {
        $out = array_fill_keys($maps, 0);
        if ($maps === []) {
            return $out;
        }
        $marks = implode(',', array_fill(0, count($maps), '?'));
        foreach ($db->rows('SELECT map_id, COUNT(*) AS n FROM ' . $db->table(self::VOTES) . " WHERE map_id IN ({$marks}) GROUP BY map_id", $maps) as $r) {
            $out[(string) $r['map_id']] = (int) $r['n'];
        }
        return $out;
    }

    /**
     * PURE: which of a map's versions a vote is about: the one called $name, else the main one; and the first,
     * whose the votes from before versions are. Null for a map without versions, false for a name it has not.
     *
     * @param list<array<string, mixed>> $versions MapVersions::of's list, newest first
     * @return array{n: int, first: int, name: string}|null|false
     */
    public static function at(array $versions, string $name = ''): array|null|false
    {
        if ($versions === []) {
            return $name === '' ? null : false;
        }
        foreach ($versions as $v) {
            if ($name === '' ? $v['main'] : $v['name'] === $name) {
                return ['n' => (int) $v['n'], 'first' => min(array_column($versions, 'n')), 'name' => (string) $v['name']];
            }
        }
        return false;
    }

    /**
     * Votes for each version: map id => n => count. A login that voted for the map and for no version in
     * particular (before they were tracked) counts for the first.
     *
     * @param array<string, list<array<string, mixed>>> $versions map id => MapVersions::of's list
     * @return array<string, array<int, int>>
     */
    public static function versionCounts(Db $db, array $versions): array
    {
        $versions = array_filter($versions);
        $out = [];
        foreach ($versions as $id => $list) {
            $out[$id] = array_fill_keys(array_column($list, 'n'), 0);
        }
        if ($out === []) {
            return [];
        }
        $ids = array_map('strval', array_keys($out));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        [$votes, $by] = [$db->table(self::VOTES), $db->table(self::VERSION_VOTES)];
        foreach ($db->rows("SELECT map_id, n, COUNT(*) AS votes FROM {$by} WHERE map_id IN ({$marks}) GROUP BY map_id, n", $ids) as $r) {
            if (isset($out[$r['map_id']][(int) $r['n']])) {
                $out[$r['map_id']][(int) $r['n']] = (int) $r['votes'];
            }
        }
        foreach ($db->rows("SELECT v.map_id, COUNT(*) AS votes FROM {$votes} v WHERE v.map_id IN ({$marks}) AND NOT EXISTS (SELECT 1 FROM {$by} b WHERE b.map_id = v.map_id AND b.login_id = v.login_id) GROUP BY v.map_id", $ids) as $r) {
            $out[$r['map_id']][min(array_keys($out[$r['map_id']]))] += (int) $r['votes'];
        }
        return $out;
    }

    /** Each map's versions with the votes each has: MapVersions::lists' shape, plus votes. @param array<string, list<array<string, mixed>>> $versions @return array<string, list<array<string, mixed>>> */
    public static function withVotes(Db $db, array $versions): array
    {
        $counts = self::versionCounts($db, $versions);
        $out = [];
        foreach (array_filter($versions) as $id => $list) {
            $out[$id] = array_map(static fn (array $v): array => $v + ['votes' => $counts[$id][$v['n']] ?? 0], $list);
        }
        return $out;
    }

    /**
     * The viewer's own side of each map ($owners: map id => owner id): Mine per map; of one version of it
     * where $at says which (at()).
     *
     * @param array<string, int> $owners
     * @param array<string, array{n: int, first: int}|null|false> $at
     * @return array<string, array{voted: bool, played: bool, canVote: bool, why: ?string}>
     */
    public static function mine(Db $db, array $owners, string $standing, int $viewer, array $at = []): array
    {
        $out = [];
        $maps = array_map('strval', array_keys($owners));
        $voted = [];
        $played = [];
        $logins = new Logins($db);
        $login = $viewer > 0 ? $logins->loginOf($viewer) : 0;
        if ($maps !== [] && $viewer > 0) {
            $marks = implode(',', array_fill(0, count($maps), '?'));
            foreach ($db->rows('SELECT map_id FROM ' . $db->table(self::VOTES) . " WHERE login_id = ? AND map_id IN ({$marks})", [$login, ...$maps]) as $r) {
                $voted[(string) $r['map_id']] = true;
            }
            $chars = $logins->siblings($viewer) ?: [$viewer];
            $cm = implode(',', array_fill(0, count($chars), '?'));
            foreach ($db->rows('SELECT DISTINCT map_id FROM ' . $db->table(self::PLAYS) . " WHERE user_id IN ({$cm}) AND map_id IN ({$marks})", [...$chars, ...$maps]) as $r) {
                $played[(string) $r['map_id']] = true;
            }
            // Of one version: its own votes and plays; the first also has those of no version in particular.
            $asked = array_filter(array_intersect_key($at, $owners));
            if ($asked !== []) {
                $ids = array_map('strval', array_keys($asked));
                $am = implode(',', array_fill(0, count($ids), '?'));
                foreach ([
                    [&$voted, $db->rows('SELECT map_id, n FROM ' . $db->table(self::VERSION_VOTES) . " WHERE login_id = ? AND map_id IN ({$am})", [$login, ...$ids])],
                    [&$played, $db->rows('SELECT DISTINCT map_id, n FROM ' . $db->table(self::VERSION_PLAYS) . " WHERE user_id IN ({$cm}) AND map_id IN ({$am})", [...$chars, ...$ids])],
                ] as [&$have, $rows]) {
                    $ns = [];
                    foreach ($rows as $r) {
                        $ns[(string) $r['map_id']][(int) $r['n']] = true;
                    }
                    foreach ($asked as $map => $a) {
                        if (!(isset($ns[$map]) ? isset($ns[$map][$a['n']]) : isset($have[$map]) && $a['n'] === $a['first'])) {
                            unset($have[$map]);
                        }
                    }
                }
                unset($have);
            }
        }
        $ownerLogins = $logins->loginsOf(array_values($owners));
        $short = $viewer > 0 && $standing === 'player' ? self::minimum($db, $viewer) : null;
        foreach ($owners as $map => $owner) {
            $map = (string) $map;
            $own = $viewer > 0 && ($ownerLogins[$owner] ?? $owner) === $login;
            $why = match (true) {
                $standing === 'signed_out' => 'signed_out',
                $standing !== 'player' => $standing,
                $short !== null => $short,
                !isset($played[$map]) => 'not_played',
                default => null,
            };
            $out[$map] = ['voted' => isset($voted[$map]), 'played' => isset($played[$map]), 'canVote' => $why === null, 'why' => $why] + ($own ? ['own' => true] : []);
        }
        return $out;
    }

    /**
     * The viewer's own side of every version of each map: map id => n => Mine, for the button each version has
     * (Austin 2026-12-22: "Each item and version should be votable").
     *
     * @param array<string, int> $owners
     * @param array<string, list<array<string, mixed>>> $versions map id => MapVersions::of's list
     * @return array<string, array<int, array{voted: bool, played: bool, canVote: bool, why: ?string}>>
     */
    public static function mineByVersion(Db $db, array $owners, array $versions, string $standing, int $viewer): array
    {
        $out = [];
        $versions = array_intersect_key(array_filter($versions), $owners);
        for ($i = 0; ($row = array_filter(array_map(static fn (array $l): ?array => array_values($l)[$i] ?? null, $versions))) !== []; $i++) {
            $at = [];
            foreach ($row as $id => $v) {
                $at[$id] = self::at($versions[$id], (string) $v['name']);
            }
            foreach (self::mine($db, array_intersect_key($owners, $at), $standing, $viewer, $at) as $id => $mine) {
                $out[$id][(int) $row[$id]['n']] = $mine;
            }
        }
        return $out;
    }

    /**
     * The minimum to vote, for the viewer's login (Logins: every character of it, retired ones
     * included): one of its characters at MIN_LEVEL or higher (the level the players page reads,
     * the multiplayer save's level column) and the login's account at least MIN_DAYS old (the
     * oldest of its characters' accounts, users.user_registered). Null when both are met, else the
     * WHY key: level_new, level or new.
     */
    public static function minimum(Db $db, int $viewer, ?int $now = null): ?string
    {
        $now ??= time();
        $chars = (new Logins($db))->siblings($viewer) ?: [$viewer];
        $marks = implode(',', array_fill(0, count($chars), '?'));
        $level = (int) $db->value('SELECT MAX(level) FROM ' . $db->table(MultiplayerSave::TABLE) . " WHERE user_id IN ({$marks})", $chars);
        $since = $db->value('SELECT MIN(user_registered) FROM ' . $db->table('users') . " WHERE ID IN ({$marks})", $chars);
        $at = is_string($since) && $since !== '' ? strtotime($since . ' UTC') : false;
        $low = $level < self::MIN_LEVEL;
        $new = $at === false || $at > $now - self::MIN_DAYS * 86400;
        return match (true) {
            $low && $new => 'level_new',
            $low => 'level',
            $new => 'new',
            default => null,
        };
    }

    /**
     * The viewer votes ($up) or takes their vote back on a listed map: the answer's {id, votes,
     * mine}. Refusals as RestError (the REST routes throw them; the page form says them).
     *
     * @return array{id: string, votes: int, mine: array{voted: bool, played: bool, canVote: bool, why: ?string}}
     */
    public static function change(Seams $minn, string $map, bool $up, string $standing, int $viewer, ?int $now = null, string $version = ''): array
    {
        $now ??= time();
        $db = $minn->db;
        if ($standing === 'signed_out' || $viewer <= 0) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        if ($standing === 'suspended') {
            throw new RestError('maps_suspended', AdminConsole::SUSPENDED, 403);
        }
        if ($standing !== 'player') {
            throw new RestError('maps_not_player', self::words($map, 'not_player'), 403);
        }
        $maker = self::maker($minn, $map);
        if ($maker === null) {
            throw new RestError('maps_not_found', str_starts_with($map, 'c-') ? 'That one is not on the rail any more.' : 'There is no map like that to vote on.', 404);
        }
        $versions = str_starts_with($map, 'c-') ? [] : (new MapVersions($db))->of($map);
        $at = self::at($versions, $version);
        if ($at === false) {
            throw new RestError('maps_version_not_found', MapVersions::WORDS['none'], 404);
        }
        $mine = self::mine($db, [$map => $maker], $standing, $viewer, [$map => $at])[$map];
        $login = (new Logins($db))->loginOf($viewer);
        $votes = $db->table(self::VOTES);
        $by = $db->table(self::VERSION_VOTES);
        if ($up && !$mine['voted']) {
            if (in_array($mine['why'], ['level_new', 'level', 'new'], true)) {
                throw new RestError('maps_vote_minimum', self::WHY[$mine['why']], 403, ['why' => $mine['why'], 'minLevel' => self::MIN_LEVEL, 'minDays' => self::MIN_DAYS]);
            }
            if ($mine['why'] === 'not_played') {
                throw new RestError('maps_vote_not_played', self::words($map, 'not_played'), 403);
            }
            self::rateWait($db, $login, $now);
            $when = gmdate('Y-m-d H:i:s', $now);
            $cast = 0;
            if ($at !== null) {
                // A vote from before versions were tracked is the first one's, and stays so beside this.
                $db->execute("INSERT IGNORE INTO {$by} (map_id, n, login_id, user_id, created_at) SELECT v.map_id, ?, v.login_id, v.user_id, v.created_at FROM {$votes} v WHERE v.map_id = ? AND v.login_id = ? AND NOT EXISTS (SELECT 1 FROM {$by} b WHERE b.map_id = v.map_id AND b.login_id = v.login_id)", [$at['first'], $map, $login]);
                $cast = $db->execute("INSERT IGNORE INTO {$by} (map_id, n, login_id, user_id, created_at) VALUES (?, ?, ?, ?, ?)", [$map, $at['n'], $login, $viewer, $when]);
            }
            $cast += $db->execute("INSERT IGNORE INTO {$votes} (map_id, login_id, user_id, created_at) VALUES (?, ?, ?, ?)", [$map, $login, $viewer, $when]);
            if ($cast > 0) {
                self::log($db, $map, $login, $viewer, 'up', $now);
            }
        } elseif (!$up && $mine['voted']) {
            self::rateWait($db, $login, $now);
            $gone = $at === null ? 0 : $db->execute("DELETE FROM {$by} WHERE map_id = ? AND n = ? AND login_id = ?", [$map, $at['n'], $login]);
            // The map's own vote goes with the last of them.
            if ($db->value("SELECT 1 FROM {$by} WHERE map_id = ? AND login_id = ?", [$map, $login]) === null) {
                $gone += $db->execute("DELETE FROM {$votes} WHERE map_id = ? AND login_id = ?", [$map, $login]);
            }
            if ($gone > 0) {
                self::log($db, $map, $login, $viewer, 'back', $now);
            }
        }
        $after = self::mine($db, [$map => $maker], $standing, $viewer, [$map => $at])[$map];
        return ['id' => $map, 'votes' => self::counts($db, [$map])[$map], 'mine' => $after]
            + ($at === null ? [] : ['version' => $at['name'], 'versionVotes' => self::versionCounts($db, [$map => $versions])[$map][$at['n']]]);
    }

    /** Throws 429 maps_rate when the login has made PER_MINUTE changes in a minute or PER_HOUR in an hour. */
    public static function rateWait(Db $db, int $login, int $now): void
    {
        $log = $db->table(self::LOG);
        foreach ([[60, self::PER_MINUTE], [3600, self::PER_HOUR]] as [$span, $max]) {
            $r = $db->row("SELECT COUNT(*) AS n, MIN(at) AS first FROM {$log} WHERE login_id = ? AND at >= ?", [$login, gmdate('Y-m-d H:i:s', $now - $span)]);
            if ((int) ($r['n'] ?? 0) >= $max) {
                $wait = max(1, $span + 1 - ($now - (int) strtotime(((string) ($r['first'] ?? '')) . ' UTC')));
                throw new RestError('maps_rate', 'That is a lot of voting at once. Try again in a moment.', 429, ['retryAfter' => $wait]);
            }
        }
    }

    private static function log(Db $db, string $map, int $login, int $user, string $act, int $now): void
    {
        $db->execute('INSERT INTO ' . $db->table(self::LOG) . ' (map_id, login_id, user_id, act, at) VALUES (?, ?, ?, ?, ?)', [$map, $login, $user, $act, gmdate('Y-m-d H:i:s', $now)]);
    }

    #[Route(Method::Post, self::BASE . '/{id:[a-z0-9-]+}/vote', policy: new Policy(Access::Public))]
    public function vote(Request $request, string $id): Response
    {
        return $this->answer($request, $id, true);
    }

    #[Route(Method::Delete, self::BASE . '/{id:[a-z0-9-]+}/vote', policy: new Policy(Access::Public))]
    public function unvote(Request $request, string $id): Response
    {
        return $this->answer($request, $id, false);
    }

    private function answer(Request $request, string $id, bool $up): Response
    {
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RestError('maps_disabled', 'The map maker is not turned on for this site.', 404);
        }
        if (MapKeys::tokenOf($request) !== null) {
            throw new RestError('maps_key_scope', 'A map key cannot vote. Vote on the Community maps page.', 403);
        }
        [$standing, $viewer] = self::viewer($this->minn);
        try {
            $v = $request->query('v');
            $done = self::change($this->minn, $id, $up, $standing, $viewer, null, is_string($v) ? $v : '');
        } catch (RestError $e) {
            if ($e->errorCode === 'maps_rate') {
                return BuilderAuth::refusal($e);
            }
            throw $e;
        }
        return Response::json($done)->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, '/groddle/v1/admin/maps/votes', policy: new Policy(Access::Cap, 'manage_options'))]
    public function voters(Request $request): Response
    {
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RestError('maps_disabled', 'The map maker is not turned on for this site.', 404);
        }
        return Response::json(['maps' => self::voterList($this->minn, is_string($request->query('map')) ? (string) $request->query('map') : null)])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, '/groddle/v1/admin/maps/proposals', policy: new Policy(Access::Cap, 'manage_options'))]
    public function proposals(Request $request): Response
    {
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RestError('maps_disabled', 'The map maker is not turned on for this site.', 404);
        }
        return Response::json(['proposals' => self::proposalList($this->minn)])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, '/groddle/v1/admin/maps/proposals/{id:[a-z0-9-]+}', policy: new Policy(Access::Cap, 'manage_options'))]
    public function decide(Request $request, string $id): Response
    {
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RestError('maps_disabled', 'The map maker is not turned on for this site.', 404);
        }
        $body = BuilderOps::decode($request->body);
        $decision = is_object($body) && is_string($body->decision ?? null) ? $body->decision : '';
        $by = (int) ($this->minn->user()?->id ?? 0);
        $done = self::record($this->minn, $id, $decision, $by);
        return Response::json(['proposal' => $done])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Records an administrator's decision on a proposed map ($decision accept or decline): the
     * map's Proposal after it. Only records: the map stays where it is.
     *
     * @return array<string, mixed>
     */
    public static function record(Seams $minn, string $id, string $decision, int $by, ?int $now = null): array
    {
        $state = PlayerMaps::UR_DECISIONS[$decision] ?? null;
        if ($state === null) {
            throw new RestError('maps_bad_decision', 'Send decision "accept" or "decline".', 400);
        }
        $db = $minn->db;
        $at = gmdate('Y-m-d H:i:s', $now ?? time());
        $db->execute('UPDATE ' . $db->table(BuilderStore::DRAFTS) . ' SET ur_decision = ?, ur_decided_at = ?, ur_decided_by = ? WHERE id = ? AND ur_proposed_at IS NOT NULL AND owner_id > 0', [$state, $at, $by, $id]);
        $list = self::proposalList($minn, $id);
        if ($list === []) {
            throw new RestError('maps_not_found', 'No map with that id has been proposed for Ur.', 404);
        }
        return $list[0];
    }

    /**
     * Every proposed map (or the one asked for): the waiting ones first, oldest first, then the
     * decided ones, newest decision first. For administrators.
     *
     * @return list<array<string, mixed>>
     */
    public static function proposalList(Seams $minn, ?string $only = null): array
    {
        $db = $minn->db;
        $t = $db->table(BuilderStore::DRAFTS);
        $where = 'ur_proposed_at IS NOT NULL AND owner_id > 0' . ($only === null ? '' : ' AND id = ?');
        $rows = $db->rows("SELECT id, title, state, owner_id, shared_at, ur_proposed_at, ur_decision, ur_decided_at, ur_decided_by FROM {$t} WHERE {$where} ORDER BY (ur_decision = '') DESC, CASE WHEN ur_decision = '' THEN ur_proposed_at END ASC, ur_decided_at DESC, id LIMIT 500", $only === null ? [] : [$only]);
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $r): string => (string) $r['id'], $rows);
        $votes = self::counts($db, $ids);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $plays = [];
        foreach ($db->rows('SELECT map_id, COUNT(DISTINCT user_id) AS n FROM ' . $db->table(self::PLAYS) . " WHERE map_id IN ({$marks}) GROUP BY map_id", $ids) as $p) {
            $plays[(string) $p['map_id']] = (int) $p['n'];
        }
        $people = [];
        foreach ($rows as $r) {
            $people[] = (int) $r['owner_id'];
            if ((int) $r['ur_decided_by'] > 0) {
                $people[] = (int) $r['ur_decided_by'];
            }
        }
        $names = (new Characters($db))->namesOf(array_values(array_unique($people)));
        $allowed = [];
        $out = [];
        foreach ($rows as $r) {
            $id = (string) $r['id'];
            $owner = (int) $r['owner_id'];
            $allowed[$owner] ??= PlayerMaps::allowedUser($minn, $owner) === 'allowed';
            $by = (int) $r['ur_decided_by'];
            $out[] = [
                'id' => $id,
                'title' => (string) $r['title'],
                'owner' => ['id' => $owner, 'name' => $names[$owner] ?? ''],
                'votes' => $votes[$id] ?? 0,
                'plays' => $plays[$id] ?? 0,
                'shared' => is_string($r['shared_at'] ?? null) && $r['shared_at'] !== '',
                'archived' => $r['state'] === 'archived',
                'ownerAllowed' => $allowed[$owner],
                'ur' => PlayerMaps::urRow($r),
                'decidedBy' => $by > 0 ? ['id' => $by, 'name' => $names[$by] ?? ''] : null,
                'play' => '/play/?mapdraft=' . rawurlencode($id),
                'card' => '/maps/#map-' . rawurlencode($id),
            ];
        }
        return $out;
    }

    /**
     * Every listed map's voters (or one map's), most votes first: for administrators.
     *
     * @return list<array<string, mixed>>
     */
    public static function voterList(Seams $minn, ?string $only = null): array
    {
        $db = $minn->db;
        $maps = [];
        foreach ((new BuilderStore($db))->sharedMaps(PlayerMaps::MAX_SHARED) as $r) {
            if (($only === null || $only === $r['id']) && PlayerMaps::allowedUser($minn, $r['owner']) === 'allowed') {
                $maps[$r['id']] = ['id' => $r['id'], 'title' => $r['title'], 'owner' => $r['owner']];
            }
        }
        if ($maps === []) {
            return [];
        }
        $ids = array_keys($maps);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $voters = [];
        $users = [];
        foreach ($db->rows('SELECT map_id, login_id, user_id, created_at FROM ' . $db->table(self::VOTES) . " WHERE map_id IN ({$marks}) ORDER BY created_at, login_id", $ids) as $v) {
            $voters[(string) $v['map_id']][] = ['user' => (int) $v['user_id'], 'login' => (int) $v['login_id'], 'at' => SaveShape::time((string) $v['created_at'])];
            $users[] = (int) $v['user_id'];
        }
        $plays = [];
        foreach ($db->rows('SELECT map_id, COUNT(DISTINCT user_id) AS n FROM ' . $db->table(self::PLAYS) . " WHERE map_id IN ({$marks}) GROUP BY map_id", $ids) as $p) {
            $plays[(string) $p['map_id']] = (int) $p['n'];
        }
        $names = (new Characters($db))->namesOf(array_values(array_unique([...$users, ...array_column($maps, 'owner')])));
        $out = [];
        foreach ($maps as $id => $m) {
            $list = array_map(static fn (array $v): array => ['user' => ['id' => $v['user'], 'name' => $names[$v['user']] ?? ''], 'login' => $v['login'], 'at' => $v['at']], $voters[$id] ?? []);
            $out[] = ['id' => $id, 'title' => $m['title'], 'owner' => ['id' => $m['owner'], 'name' => $names[$m['owner']] ?? ''], 'votes' => count($list), 'plays' => $plays[$id] ?? 0, 'voters' => $list];
        }
        usort($out, static fn (array $a, array $b): int => $b['votes'] <=> $a['votes']);
        return $out;
    }
}
