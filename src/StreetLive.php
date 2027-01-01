<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Json;

/**
 * What stands on a street now, for its Encyclopedia page (register G1277, report #686). A player
 * found no Wood Trees on Thicket where the page lists 3: all three had been felled, and a felled
 * Wood Tree is a Patch, as in Glitch. Austin 2026-11-25: "Maybe the live count could say last check
 * within last 24 hours, so a cached lookup rather then a realtime check."
 *
 *   GET groddle/v1/streets/live?street=GLI23Q4NDHD11EK
 *       {"checked":1764050000,"street":{"trees":{"wood_tree":[0,3]},"patches":{"empty":5,"seedlings":1,
 *        "dead":1,"grown":{"trant_spice":1}}}}
 *       "street" null: the street has no trees and no shared Patches. {"checked":null}: no count
 *       younger than KEEP (the realtime server has not answered for a day); the page then shows its
 *       starting counts only.
 *
 * The counts come from the realtime server's signed call street_counts (groddle-afternoon-server
 * streetcounts.go: per street, each tree class [standing, gone] and the shared Patch plots by what
 * is in them; object counts only, no player). The site keeps the last answer in the option
 * groddle_street_counts and asks again on the first request after REFRESH, at most once every RETRY
 * while the server does not answer (groddle_street_counts_tried). The site has no scheduled job of
 * its own (Minn gives an extension no cron seam), so the request that finds the count stale asks.
 * Public, cached by browsers for MAX_AGE.
 *
 * THE DAY'S COUNT, for Find on the Map (report #1834, #1857). Find sent players to Wood Trees felled
 * long ago. Austin 2026-12-25: "I think that's okay to not have realtime as that makes hunting for
 * them a bit more tricky. However it needs a threshold. Maybe updated once per 'happy new day'?"
 *
 *   GET groddle/v1/streets/today?day=38813
 *       {"day":38813,"taken":1798236000,"streets":{"GLI23Q4NDHD11EK":{"trant_bean":1,"wood_tree":0}}}
 *       Every street's trees by class: the street's own still standing, plus those grown in its shared
 *       Patches. 0: it had some and none stand. "day" is the game day counted (4 real hours,
 *       js/game-day.js), which is the day before while today has no count yet; null: neither has one.
 *       The request's day only keys the browser's cache.
 *
 * One count a game day, kept in groddle_street_days: the first row of a day stays and every later
 * request that day gets it, so everybody sees the same count and it never gets fresher. With no
 * scheduled job, the day's first request takes it, not the stroke of the new day itself: every
 * online game asks within seconds of its Happy New Day and of signing in (js/finder-day.js), so the
 * count is from the first half minute of the day, or from when the day's first player came along.
 *
 * THE STREETS YOU HAVE WALKED, for the Encyclopedia's region maps (I1221, public/encyclopedia/map.js):
 *
 *   GET groddle/v1/streets/mine      signed in only
 *       {"streets":["GLI23Q4NDHD11EK", ...]}, or null without a multiplayer character.
 *       The reader's own save and nobody else's: whose list it is comes from the sign-in, never from
 *       the request. The pages are one file for everybody in a shared cache, so this is never written
 *       into one and never kept (private, no-store).
 */
final readonly class StreetLive
{
    public const OPTION = 'groddle_street_counts';
    public const TRIED_OPTION = 'groddle_street_counts_tried';

    /** How old a count gets before the next request asks the realtime server again. */
    public const REFRESH = 3600;

    /** How long the site waits after an ask the server did not answer. */
    public const RETRY = 300;

    /** The oldest count a page is shown (Austin: "last check within last 24 hours"). */
    public const KEEP = 86400;

    /** How long a browser keeps an answer. */
    public const MAX_AGE = 600;

    /** The most of the server's answer the site reads (about 40 KB for every street). */
    public const MAX_BYTES = 1048576;

    /** The day's counts: one row a game day (minn.json tables). */
    public const DAYS_TABLE = 'groddle_street_days';

    /** The last failed or running ask for a day's count. */
    public const DAY_TRIED_OPTION = 'groddle_street_days_tried';

    /** js/game-day.js GAME_EPOCH_MS and GAME_DAY_MS, in seconds. */
    public const GAME_EPOCH_S = 1238562000;
    public const GAME_DAY_S = 14400;

    /** How many days' counts the table keeps. */
    public const DAYS_KEPT = 12;

    public const STREET = '/^[A-Z][A-Z0-9]{1,31}$/';

    private const CLASS_NAME = '/^[a-z][a-z0-9_]{0,63}$/';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/streets/live', policy: new Policy(Access::Public))]
    public function live(Request $request): Response
    {
        $street = (string) ($request->query('street') ?? '');
        if (preg_match(self::STREET, $street) !== 1) {
            return Response::json(['code' => 'bad_street', 'message' => 'Name a street by its id.', 'data' => ['status' => 400]], 400)
                ->withHeader('Cache-Control', 'public, max-age=' . self::MAX_AGE);
        }
        $now = time();
        $site = $this->minn->site;
        $snap = self::read($site->option(self::OPTION));
        if (self::due($snap, (int) ($site->option(self::TRIED_OPTION) ?? 0), $now)) {
            $site->setOption(self::TRIED_OPTION, (string) $now, 'off');
            $fresh = self::snapshot((new RealtimeCall($this->minn))->post('street_counts', [], RealtimeCall::TIMEOUT, self::MAX_BYTES), $now);
            if ($fresh !== null) {
                $site->setOption(self::OPTION, (string) json_encode($fresh, JSON_UNESCAPED_SLASHES), 'off');
                $snap = $fresh;
            }
        }
        $out = self::answer($snap, $street, $now);
        return Response::json($out)->withHeader('Cache-Control', 'public, max-age=' . ($out['checked'] === null ? 60 : self::MAX_AGE));
    }

    #[Route(Method::Get, '/groddle/v1/streets/today', policy: new Policy(Access::Public))]
    public function today(Request $request): Response
    {
        $now = time();
        $day = self::gameDay($now);
        try {
            $row = $this->day($day) ?? $this->takeDay($day, $now) ?? $this->day($day - 1);
        } catch (\Throwable) {
            $row = null; // no table yet: the game keeps its built counts
        }
        // Today's count holds until the next new day; an older one or none is asked for again soon.
        $age = $row !== null && $row['day'] === $day ? max(1, min(3600, self::dayStart($day + 1) - $now)) : 30;
        return Response::json($row === null ? ['day' => null] : ['day' => $row['day'], 'taken' => $row['taken'], 'streets' => (object) $row['streets']])
            ->withHeader('Cache-Control', 'public, max-age=' . $age);
    }

    /** The streets the signed-in character has been to (I1221). */
    #[Route(Method::Get, '/groddle/v1/streets/mine', policy: new Policy(Access::SignedIn))]
    public function mine(Request $request): Response
    {
        $db = $this->minn->db;
        $data = $db->value('SELECT data FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [(int) $this->minn->reader->userId]);
        $save = is_string($data) ? Json::decode($data, or: null) : null;
        $state = is_string($save['entries']['playerState'] ?? null) ? Json::decode($save['entries']['playerState'], or: null) : null;
        return Response::json(['streets' => is_array($state) ? self::walked($state) : null])
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * The streets a player state has been to, as the game's own Map tells them (game.js streetVisitsBefore):
     * the visit labels js/exploration.js keeps, a machine room's too, and the streets with a visit counted.
     *
     * @return list<string>
     */
    public static function walked(array $state): array
    {
        $groups = $state['systems']['achievements']['groups'] ?? null;
        $seen = [];
        foreach (['locations_visited', 'hidden_locations_visited'] as $group) {
            foreach (is_array($groups[$group] ?? null) ? $groups[$group] : [] as $tsid) {
                $seen[] = $tsid;
            }
        }
        $streets = $state['world']['streets'] ?? null;
        foreach (is_array($streets) ? $streets : [] as $tsid => $row) {
            $visits = is_array($row) ? $row['features']['street-visits']['visits'] ?? 0 : 0;
            if (is_numeric($visits) && $visits > 0) {
                $seen[] = $tsid;
            }
        }
        $seen = array_values(array_unique(array_filter($seen, static fn (mixed $t): bool => is_string($t) && preg_match(self::STREET, $t) === 1)));
        sort($seen);
        return $seen;
    }

    /** The game day a moment is in, counted from the game's epoch. */
    public static function gameDay(int $now): int
    {
        return intdiv($now - self::GAME_EPOCH_S, self::GAME_DAY_S);
    }

    /** When a game day starts. */
    public static function dayStart(int $day): int
    {
        return self::GAME_EPOCH_S + $day * self::GAME_DAY_S;
    }

    /**
     * A snapshot as Find reads it: every street's trees by class, the street's own standing plus those
     * grown in its Patches. A class the street had and lost stays, at 0.
     *
     * @return array<string, array<string, int>>
     */
    public static function trees(array $snap): array
    {
        $out = [];
        foreach ($snap['streets'] as $tsid => $row) {
            $n = [];
            foreach ($row['trees'] ?? [] as $class => $t) {
                $n[$class] = $t[0];
            }
            foreach ($row['patches']['grown'] ?? [] as $class => $grown) {
                $n[$class] = ($n[$class] ?? 0) + $grown;
            }
            if ($n !== []) {
                ksort($n);
                $out[$tsid] = $n;
            }
        }
        return $out;
    }

    /** @return array{day: int, taken: int, streets: array<string, array<string, int>>}|null */
    private function day(int $day): ?array
    {
        $db = $this->minn->db;
        $row = json_decode((string) $db->value('SELECT counts FROM ' . $db->table(self::DAYS_TABLE) . ' WHERE day = ?', [$day]), true);
        return is_array($row) && is_int($row['taken'] ?? null) && is_array($row['streets'] ?? null) ? ['day' => $day] + $row : null;
    }

    /** Takes the day's count once: of two requests at a time the first row in stays, and both answer it. */
    private function takeDay(int $day, int $now): ?array
    {
        $site = $this->minn->site;
        if ((int) ($site->option(self::DAY_TRIED_OPTION) ?? 0) > $now - 60) {
            return null;
        }
        $site->setOption(self::DAY_TRIED_OPTION, (string) $now, 'off');
        $snap = self::snapshot((new RealtimeCall($this->minn))->post('street_counts', [], RealtimeCall::TIMEOUT, self::MAX_BYTES), $now);
        if ($snap === null || $snap['streets'] === []) {
            return null;
        }
        $db = $this->minn->db;
        $table = $db->table(self::DAYS_TABLE);
        $db->execute("INSERT IGNORE INTO {$table} (day, counts) VALUES (?, ?)", [$day, (string) json_encode(['taken' => $now, 'streets' => (object) self::trees($snap)], JSON_UNESCAPED_SLASHES)]);
        $db->execute("DELETE FROM {$table} WHERE day < ? LIMIT 100", [$day - self::DAYS_KEPT]);
        return $this->day($day);
    }

    /** Whether to ask the server: no count or one older than REFRESH, and no ask in the last RETRY. */
    public static function due(?array $snap, int $tried, int $now): bool
    {
        $stale = $snap === null || $snap['checked'] <= $now - self::REFRESH;
        return $stale && $tried <= $now - self::RETRY;
    }

    /**
     * The page's answer: the count's time and the street's row (null when it has nothing counted),
     * or checked null when there is no count younger than KEEP.
     *
     * @return array{checked: ?int, street?: ?object}
     */
    public static function answer(?array $snap, string $street, int $now): array
    {
        if ($snap === null || $snap['checked'] < $now - self::KEEP || $snap['checked'] > $now + 300) {
            return ['checked' => null];
        }
        $row = $snap['streets'][$street] ?? null;
        return ['checked' => $snap['checked'], 'street' => $row === null ? null : self::rowObject($row)];
    }

    /**
     * The server's answer as the site keeps it, every value checked: ["checked" => $now, "streets" =>
     * [tsid => ["trees" => [class => [standing, gone]], "patches" => [...]]]], or null when it is not
     * a good answer.
     *
     * @return array{checked: int, streets: array<string, array>}|null
     */
    public static function snapshot(mixed $answer, int $now): ?array
    {
        if (!is_array($answer) || ($answer['status'] ?? null) !== 'ok' || ($answer['http'] ?? 200) !== 200 || !is_array($answer['streets'] ?? null)) {
            return null;
        }
        $streets = [];
        foreach ($answer['streets'] as $tsid => $row) {
            if (!is_string($tsid) || preg_match(self::STREET, $tsid) !== 1 || !is_array($row)) {
                continue;
            }
            $clean = [];
            $trees = [];
            foreach (is_array($row['trees'] ?? null) ? $row['trees'] : [] as $class => $t) {
                if (is_string($class) && preg_match(self::CLASS_NAME, $class) === 1 && is_array($t) && count($t) === 2 && self::count($t[0] ?? null) !== null && self::count($t[1] ?? null) !== null) {
                    $trees[$class] = [self::count($t[0]), self::count($t[1])];
                }
            }
            if ($trees !== []) {
                ksort($trees);
                $clean['trees'] = $trees;
            }
            $p = is_array($row['patches'] ?? null) ? $row['patches'] : [];
            $patches = [];
            foreach (['empty', 'seedlings', 'dead'] as $k) {
                if (($n = self::count($p[$k] ?? null)) > 0) {
                    $patches[$k] = $n;
                }
            }
            $grown = [];
            foreach (is_array($p['grown'] ?? null) ? $p['grown'] : [] as $class => $n) {
                if (is_string($class) && preg_match(self::CLASS_NAME, $class) === 1 && ($n = self::count($n)) > 0) {
                    $grown[$class] = $n;
                }
            }
            if ($grown !== []) {
                ksort($grown);
                $patches['grown'] = $grown;
            }
            if ($patches !== []) {
                $clean['patches'] = $patches;
            }
            if ($clean !== []) {
                $streets[$tsid] = $clean;
            }
        }
        ksort($streets);
        return ['checked' => $now, 'streets' => $streets];
    }

    /** The kept count back from its option, or null when there is none or it does not read. */
    public static function read(?string $json): ?array
    {
        $data = json_decode((string) $json, true);
        if (!is_array($data) || !is_int($data['checked'] ?? null) || !is_array($data['streets'] ?? null)) {
            return null;
        }
        return $data;
    }

    /** A street's row with its maps as JSON objects. */
    private static function rowObject(array $row): object
    {
        $out = [];
        if (isset($row['trees'])) {
            $out['trees'] = (object) $row['trees'];
        }
        if (isset($row['patches'])) {
            $p = $row['patches'];
            if (isset($p['grown'])) {
                $p['grown'] = (object) $p['grown'];
            }
            $out['patches'] = (object) $p;
        }
        return (object) $out;
    }

    /** A count from the server (a whole number, 0 to 10,000), or null. */
    private static function count(mixed $n): ?int
    {
        return is_int($n) && $n >= 0 && $n <= 10000 ? $n : null;
    }
}
