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

// The table of kinds comes with this file, however it is loaded.
require_once __DIR__ . '/HomeKinds.php';

/**
 * Tending another player's gardens (register G328, slice 2; G777). In the
 * source a garden's tend verb (items/garden_new.js 87-140) is the owner's,
 * or anyone holding a key to the owner's house
 * (locations/inc_acl_keys.js acl_keys_player_has_key; the keyring's
 * "Roommate alert! Your friend will have access to everything in your house,
 * including your crops and cabinet.", view/ui/acl/ACLCreateKeyUI.as 81-82);
 * tending is the garden's plots: water, plant, clear (hoe), harvest and
 * Guano (items/include/garden.js). A garden on the outdoor home street is
 * public (#354, #364): the home exterior is_public (players/inc_houses.js
 * 847), include/garden.js isPublic (1244-1247) is true there, and
 * doGardenAction (main.js 6513-6518) asks no key of a public garden, so any
 * visitor the owner has not blocked (either way, as HomeYard's verbs) may
 * plant, water, Guano, clear and harvest it. The back yard's gardens stay
 * the owner's and key-holders' ("Nacho garden!"). In a public garden the
 * planter has the first minute on the ripe crop (include/garden.js 384
 * planter, 1042-1046 the unlock a minute after it ripens, 1229-1231;
 * GardenView.as 481-486): a plot planted here keeps its planter, and one
 * without (the owner's own planting) is the owner's.
 *
 * The owner's save is the owner's: a key-holder's act is checked here
 * against the owner's stored gardens (ticked as the game grows them, with
 * the seeds' times in data/garden-seeds.json, written by the game's
 * tools/build-garden-seeds.mjs from its one garden speed, GARDEN_SPEEDUP:
 * the source's hours at "pace" times Glitch's speed, Austin 2026-11-10) and
 * the acts already waiting, then kept in
 * table groddle_home_tending. The owner's game applies the waiting acts to
 * its own gardens on its next load, or at once when the realtime server
 * tells it (homes.go home_tend_tell), and remembers their ids in its slice
 * (systems.features['neighbours-mp'].tended); an act the stored save lists
 * is done: it is not put on that save again, and goes from the table on the
 * owner's next GET tending. A visit (Neighbours) shows the gardens with the
 * waiting acts on them, so the next visitor sees them watered.
 *
 * Apartment keys (Austin 2026-11-30): the gardens on the owner's apartment balcony
 * (homes slice apartment.balcony, yard "balcony") are tended by the owner and the
 * holders of the apartment's key, as Glitch's POL garden was (doGardenAction,
 * main.js 6513-6518: acl_keys_player_has_key of the garden's own location); a
 * house key is no key to them, nor an apartment key to the back yard's. Being let
 * in (a knock answered) tends neither, as in Glitch (no key, "Nacho garden!").
 *
 * The treehouse's yard (lane treeyard, 2026-12-07: homes slice treehouse.yard, yard "tree"): its
 * garden is tended by the owner and the house's key-holders, as the treehouse's door and cabinets
 * are opened (Neighbours::PLACE_TREEHOUSE, its keys the house's); a let-in tends nothing.
 *
 * #1746 (every home its own room): the gardens of an apartment or a treehouse past the first are in yard
 * "balcony:<room>" / "tree:<room>" (homes.apartmentRooms.<room>.balcony, homes.treehouseRooms.<room>.yard), with the
 * same keys, while the owner holds that home. The table's yard column is 8 wide: a room's is kept as "p<room>" /
 * "t<room>" (yardKept) and read back by its name (yardNamed).
 *
 * A model home's garden (own-a-model-home) is yard "model:<room>" (homes.modelRooms.<room>.yard), kept as "m<room>",
 * tended with that very home's key. A yard no home has is refused, never read as the street's.
 *
 *   POST groddle/v1/homes/{owner}/tend  {"acts":[{"yard":"street"|"back"|"balcony"|"tree","garden":"<item id>","plot":"1-2","act":"water|plant|clear|harvest|guano","seed":"seed_carrot"}]}
 *        200 {"acts":[{"id":"tend-…","ok":true,…}|{"ok":false,"text":"…","plot":Plot}],"tell":"<proof>"}
 *   GET  groddle/v1/homes/tending        the signed-in owner's waiting acts, oldest first
 *
 * What a visitor gets from it (their energy, xp, the crop picked, the seed
 * planted) is their own client's, as any garden is (a crop is a gain the
 * ledger's budget pays for); only the owner's plots are the site's to keep.
 * Words are js/garden.js's (the game's plot answers).
 *
 * A harvest on the home street (not the back yard) also adds 5 iMG to the
 * owner's Magic Rock pool (HomePool, include/garden.js:579: pick by anyone
 * but the owner on the public half).
 */
final readonly class HomeTending
{
    public const TABLE = 'groddle_home_tending';

    /** Acts in one call; acts waiting for one owner. */
    public const PER_CALL = 8;
    public const WAITING_MAX = 200;

    public const TELL_TTL = 120;

    public const ACTS = ['water', 'plant', 'clear', 'harvest', 'guano'];

    /** Where a home's saved room keeps each yard (HomeKinds' yards: homes.apartment.balcony, homes.modelRooms.1.yard). */
    private const YARD_KEYS = ['balcony' => 'balcony', 'bog_cellar' => 'bogCellar', 'tree' => 'yard', 'model' => 'yard', 'lot' => 'yard'];

    public const TEXT_NO_KEY = 'Only a key-holder can tend these gardens.';
    /** GardenView.as 484: someone else's crop in its planter's first minute. */
    public const TEXT_HELD = 'Another player planted those seeds, give them time to snag them up!';
    /** include/garden.js 1045: pushEvent(plot, 0.0167 h, 'unlock'), a minute after the crop ripens. */
    public const HOLD_MS = 60000;
    public const TEXT_NO_PLOT = 'No such plot.';
    public const TEXT_WET = 'That plot is already wet.';
    public const TEXT_NOT_READY = 'That plot is not ready to plant.';
    public const TEXT_HERB_ONLY = 'Only herb seeds go in an herb garden.';
    public const TEXT_CROP_ONLY = 'Only crop seeds go in a crop garden.';
    public const TEXT_CLEAR = 'That plot does not need clearing.';
    public const TEXT_HARVEST = 'Nothing ready to harvest.';
    public const TEXT_FERTILIZE = 'Oops. There is nothing there to fertilize.';
    public const TEXT_FERTILIZE_WATER = 'You need to water it more first!';

    /** #2239 (Austin 2027-01-02): any wet plot (> 0% water left) takes Guano, matching GSJS include/garden.js. */
    public const FERTILIZE_PERC = 0.0;
    // WAITING_MAX acts wait until the owner's own game applies them, not until tomorrow.
    public const TEXT_BUSY = 'Their gardens have had a lot of help. Try again after they next play.';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, '/groddle/v1/homes/{id:\d+}/tend', policy: new Policy(Access::SignedIn))]
    public function tend(Request $request, string $id): Response
    {
        $owner = (int) $id;
        $me = $this->minn->reader->userId;
        $acts = $request->json()['acts'] ?? null;
        if (!is_array($acts) || $acts === [] || count($acts) > self::PER_CALL || !array_is_list($acts)) {
            throw new RestError('groddle_tend_invalid', 'Name the acts.', 400);
        }
        if ($owner === $me) {
            throw new RestError('groddle_tend_key', self::TEXT_NO_KEY, 403);
        }
        $db = $this->minn->db;
        // G777: a key opens the back yard too; without one only the public home street, and not to a blocked player.
        $neighbours = new Neighbours($this->minn);
        // Each yard by the key of the home it is at (I772: Neighbours::yardPlace). A key and a block never stand together.
        if ($this->blocked($owner, $me)) {
            throw new RestError('groddle_tend_blocked', Neighbours::TEXT_BLOCKED, 403);
        }
        $seeds = self::seeds();
        $out = Ledger::atomically($db, function () use ($db, $owner, $me, $neighbours, $acts, $seeds): array {
            $keyed = [];
            $saves = $db->table(MultiplayerSave::TABLE);
            $db->value("SELECT version FROM {$saves} WHERE user_id = ? FOR UPDATE", [$owner]);
            $state = Neighbours::state($db, $owner);
            $homes = self::homesOf($state);
            $t = $db->table(self::TABLE);
            $waiting = self::unapplied($db, $owner, $state);
            if (count($waiting) >= self::WAITING_MAX) {
                throw new RestError('groddle_tend_busy', self::TEXT_BUSY, 429);
            }
            $nowMs = (int) floor(microtime(true) * 1000);
            $results = [];
            $told = [];
            foreach ($acts as $i => $raw) {
                $act = self::act($raw);
                if ($act === null) {
                    $results[] = ['ok' => false, 'text' => self::TEXT_NO_PLOT];
                    continue;
                }
                $place = Neighbours::yardPlace($act['yard']);
                $key = $keyed[$place] ??= $neighbours->holdsKeyTo($owner, $me, $place);
                if (!self::mayTend($act['yard'], $key, $key)) {
                    $results[] = $act + ['ok' => false, 'text' => self::TEXT_NO_KEY];
                    continue;
                }
                $garden = self::yardHeld($db, $owner, $act['yard']) ? self::garden($homes, $act['yard'], $act['garden']) : null;
                $plot = $garden !== null ? self::plotAt($garden, $act, $waiting, $nowMs, $seeds) : null;
                if ($plot === null) {
                    $results[] = $act + ['ok' => false, 'text' => self::TEXT_NO_PLOT];
                    continue;
                }
                $type = ($garden->gardenType ?? 'default') === 'herb' ? 'herb' : 'default';
                $why = self::refuse($plot, $act, $type, $nowMs, $seeds, $act['yard'] === 'street' ? ['me' => $me, 'owner' => $owner] : null);
                if ($why !== null) {
                    // #1899: the plot itself, not the act's key of it (`+` keeps the left one), so the page shows it as it is.
                    $results[] = ['plot' => $plot] + $act + ['ok' => false, 'text' => $why];
                    continue;
                }
                $rowId = 'tend-' . bin2hex(random_bytes(8));
                $at = $nowMs + $i;
                $db->execute("INSERT INTO {$t} (id, owner_id, visitor_id, yard, garden, plot, act, seed, at_ms, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", [$rowId, $owner, $me, self::yardKept($act['yard']), $act['garden'], $act['plot'], $act['act'], $act['seed'], $at, gmdate('Y-m-d H:i:s')]);
                $waiting[] = ['id' => $rowId, 'visitor_id' => $me, 'yard' => $act['yard'], 'garden' => $act['garden'], 'plot' => $act['plot'], 'act' => $act['act'], 'seed' => $act['seed'], 'at_ms' => $at];
                $results[] = $act + ['ok' => true, 'id' => $rowId, 'at' => $at];
                if ($act['act'] === 'plant' && $act['seed'] !== '') {
                    // #1936: credit the owner's timed garden seed pool when a visitor plants a seed in their home garden.
                    $nowSec = intdiv($at, 1000);
                    $db->execute(
                        'INSERT INTO ' . $db->table(Ledger::CREDITED) . ' (user_id, kind, ref, n, at) VALUES (?, ?, ?, 1, ?) ON DUPLICATE KEY UPDATE n = n + 1, at = VALUES(at)',
                        [$owner, LedgerMath::POOL, $act['seed'] . '@t' . $nowSec, gmdate('Y-m-d H:i:s', $nowSec)]
                    );
                }
                if ($act['act'] === 'harvest' && $act['yard'] === 'street') {
                    // G201: a visitor's harvest on the home street fills the owner's Magic Rock pool (include/garden.js:579).
                    HomePool::add($db, $owner, HomePool::HARVEST, HomePool::today());
                }
                $told[] = ['y' => $act['yard'], 'g' => $act['garden'], 'p' => $act['plot'], 'a' => $act['act'], 's' => $act['seed'], 'at' => $at];
            }
            return ['results' => $results, 'told' => $told];
        });
        return Response::json(['acts' => $out['results'], 'tell' => $out['told'] === [] ? null : $this->tell($me, $owner, $out['told'])]);
    }

    /** The owner's waiting acts; those the stored save has applied go. */
    #[Route(Method::Get, '/groddle/v1/homes/tending', policy: new Policy(Access::SignedIn))]
    public function waiting(Request $request): Response
    {
        $db = $this->minn->db;
        $me = $this->minn->reader->userId;
        $t = $db->table(self::TABLE);
        $applied = self::applied(Neighbours::state($db, $me));
        if ($applied !== []) {
            $db->execute("DELETE FROM {$t} WHERE owner_id = ? AND id IN (?)", [$me, $applied]);
        }
        $rows = self::named($db->rows("SELECT id, visitor_id, yard, garden, plot, act, seed, at_ms FROM {$t} WHERE owner_id = ? ORDER BY at_ms, id LIMIT " . self::WAITING_MAX, [$me]));
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['visitor_id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $v = (int) $r['visitor_id'];
            $out[] = ['id' => (string) $r['id'], 'from' => ['id' => $v, 'name' => $names[$v] ?? 'Someone'], 'yard' => (string) $r['yard'], 'garden' => (string) $r['garden'], 'plot' => (string) $r['plot'], 'act' => (string) $r['act'], 'seed' => (string) $r['seed'], 'at' => (int) $r['at_ms']];
        }
        return Response::json(['acts' => $out]);
    }

    /** The waiting acts for an owner, oldest first (for Neighbours' visit view), beside the save they go on ($state). */
    public static function rowsFor(Db $db, int $owner, ?object $state): array
    {
        return self::unapplied($db, $owner, $state, ' LIMIT ' . self::WAITING_MAX);
    }

    /**
     * The owner's acts that $state, their stored save, has not applied, oldest first. One it has applied stays in the
     * table until their next GET tending: done again to that save, a planting the owner had picked and cleared stood
     * ripe a second time. Left out in the query, so the applied ones never use up its LIMIT.
     */
    private static function unapplied(Db $db, int $owner, ?object $state, string $limit = ''): array
    {
        $applied = self::applied($state);
        $not = $applied === [] ? '' : ' AND id NOT IN (?)';
        return self::named($db->rows('SELECT id, visitor_id, yard, garden, plot, act, seed, at_ms FROM ' . $db->table(self::TABLE) . " WHERE owner_id = ?{$not} ORDER BY at_ms, id{$limit}", $applied === [] ? [$owner] : [$owner, $applied]));
    }

    /** PURE (#1746, #1851): a yard as the table keeps it (fits varchar(8)): "bog_cellar" is "cellar", "balcony:2" is "p2", "bog_cellar:2" is "c2", "tree:1" is "t1", "model:1" is "m1", any other itself. */
    public static function yardKept(string $yard): string
    {
        return HomeKinds::yardKept($yard);
    }

    /** PURE (#1746, #1851): the yard a kept one names (yardKept, the other way). */
    public static function yardNamed(string $kept): string
    {
        return HomeKinds::yardNamed($kept);
    }

    /**
     * Whether a pick or a planting still waits in the gardens of $owner's home ($kind, room $room), for its sale
     * (Quarter::release). A picked plot stands ripe in the owner's save until their game takes the pick: sold before that,
     * their Moving Box held the crop the visitor has already (and lacked a seed they planted). Call it with the owner's save
     * row locked, as tend adds an act.
     */
    public static function goodsWait(Db $db, int $owner, string $kind, int $room): bool
    {
        $rows = self::rowsAt($db, $owner, $kind, $room, "act IN ('harvest', 'plant')");
        return $rows !== [] && array_diff(array_column($rows, 'id'), self::applied(Neighbours::storedState($db, $owner))) !== [];
    }

    /**
     * A stored save's entries with the acts still waiting in that home's gardens done to it: for a home that goes with its
     * owner away (Quarter::putBack), so what is packed when they come back is the home as visitors left it.
     */
    public static function intoSave(Db $db, int $owner, string $kind, int $room, array $entries): array
    {
        $rows = self::rowsAt($db, $owner, $kind, $room);
        $state = $rows === [] || !is_string($entries['playerState'] ?? null) ? null : json_decode($entries['playerState'], false, 128);
        $homes = $state instanceof \stdClass ? self::homesOf($state) : null;
        $done = $homes === null ? [] : self::applied($state);
        $rows = array_values(array_filter($rows, static fn (array $r): bool => !in_array($r['id'], $done, true)));
        if ($homes === null || $rows === []) {
            return $entries;
        }
        $state->systems->features->homes = self::overlay($homes, $rows);
        $entries['playerState'] = (string) json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $entries;
    }

    /** The acts waiting in one home's own gardens (its yards, HomeKinds), oldest first; none for a home with no yards. */
    private static function rowsAt(Db $db, int $owner, string $kind, int $room, string $where = '1 = 1'): array
    {
        $yards = self::yardsOf($kind, $room);
        return $yards === [] ? [] : self::named($db->rows('SELECT id, visitor_id, yard, garden, plot, act, seed, at_ms FROM ' . $db->table(self::TABLE) . " WHERE owner_id = ? AND yard IN (?) AND {$where} ORDER BY at_ms, id", [$owner, $yards]));
    }

    /** @return list<string> the yards of a home as the table keeps them (yardKept). */
    public static function yardsOf(string $kind, int $room): array
    {
        return array_map(static fn (int|string $yard): string => self::yardKept($room > 0 ? "{$yard}:{$room}" : (string) $yard), array_keys(HomeKinds::row($kind)['yards'] ?? []));
    }

    /** The table's rows with each yard by its name. */
    private static function named(array $rows): array
    {
        return array_map(static fn (array $r): array => ['yard' => self::yardNamed((string) $r['yard'])] + $r, $rows);
    }

    /** #1746 / #1851: whether a yard is one to tend: a home's past the first only while the owner holds that home. */
    private static function yardHeld(Db $db, int $owner, string $yard): bool
    {
        $at = HomeKinds::readYard($yard);
        return $at === null || $at['kind'] === HomeKinds::HOUSE || Quarter::holdsRoom($db, $owner, $at['kind'], $at['room']);
    }

    /** A visit's homes slice with the waiting acts on its gardens (display: a copy, the save is untouched). */
    public static function overlay(object $homes, array $rows): object
    {
        if ($rows === []) {
            return $homes;
        }
        $copy = json_decode((string) json_encode($homes), false);
        $seeds = self::seeds();
        foreach ($rows as $r) {
            $garden = self::garden($copy, (string) $r['yard'], (string) $r['garden']);
            $plot = $garden?->plots?->{(string) $r['plot']} ?? null;
            if (!is_object($plot)) {
                continue;
            }
            $at = (int) $r['at_ms'];
            self::tickPlot($plot, $at, $seeds);
            self::applyAct($plot, (string) $r['act'], (string) $r['seed'], $at, $seeds, self::planterOf($r));
        }
        return $copy;
    }

    // —— The rules (js/garden.js) ——

    /**
     * Whether a mark (a plot's pace or wetPace) names today's garden clock.
     * A crop keeps the clock it was planted on and a watering the clock it
     * was poured on (js/garden.js sowPlot, wetPlot, LEGACY_GARDEN): a plot
     * stored without the mark is from before the speed changed, and finishes
     * on the old times (l1, l2, legacyWaterMs), so nothing in the ground is
     * lost or made to wait.
     */
    private static function onPace(mixed $mark, array $seeds): bool
    {
        return is_numeric($mark) && (int) $mark === (int) ($seeds['pace'] ?? 0) && (int) $mark > 0;
    }

    /** How long the plot's watering lasts (js/garden.js plotWaterMs). */
    public static function waterMs(object $plot, array $seeds): int
    {
        return self::onPace($plot->wetPace ?? null, $seeds)
            ? (int) ($seeds['waterMs'] ?? 5040000)
            : (int) ($seeds['legacyWaterMs'] ?? 43200000);
    }

    /**
     * Whether the plot takes water now (js/garden.js plotNeedsWater, #1093): a dry plot, or a wet one
     * once rewaterMs (one source hour, config_prod.js 41 garden_water_threshold) of its watering is
     * gone, as Glitch's client offered it (GardenView.as 540-543); never when a new watering would
     * leave it less than it has (a watering poured on the old 12-hour clock).
     */
    public static function needsWater(object $plot, int $now, array $seeds): bool
    {
        if (($plot->wet ?? false) !== true) {
            return true;
        }
        $water = self::waterMs($plot, $seeds);
        $full = (int) ($seeds['waterMs'] ?? 5040000);
        $rewater = (int) ($seeds['rewaterMs'] ?? 360000);
        $wetAt = is_numeric($plot->wetAt ?? null) ? (int) $plot->wetAt : $now;
        $left = max(0, $wetAt + $water - $now);
        return $left < min($water, $full) - $rewater;
    }

    /** One stage of the plot's crop, with its grow modifier (js/garden.js plotStageMs). */
    public static function stageMs(object $plot, string $state, array $seeds): int
    {
        $seed = is_string($plot->seed ?? null) ? ($seeds['seeds'][$plot->seed] ?? null) : null;
        if ($seed === null) {
            return 0;
        }
        $mod = is_numeric($plot->growModifier ?? null) && (float) $plot->growModifier > 0 ? (float) $plot->growModifier : 1.0;
        $base = self::onPace($plot->pace ?? null, $seeds)
            ? ($state === 'seeds' ? $seed['g1'] : $seed['g2'])
            : ($state === 'seeds' ? ($seed['l1'] ?? $seed['g1']) : ($seed['l2'] ?? $seed['g2']));
        return (int) ceil($base * $mod);
    }

    /**
     * tickGarden for one plot, continuously: each stage ends when its time
     * is up (not when the next frame notices), and a watering dries out
     * after its time (waterMs), banking the stage's growth (dryPlot).
     */
    public static function tickPlot(object $plot, int $now, array $seeds): void
    {
        for ($step = 0; $step < 3; $step++) {
            if (($plot->wet ?? false) !== true) {
                return;
            }
            $wetAt = is_numeric($plot->wetAt ?? null) ? (int) $plot->wetAt : $now;
            $dryAt = $wetAt + self::waterMs($plot, $seeds);
            $at = min($now, $dryAt);
            $state = (string) ($plot->state ?? 'clean');
            $seed = is_string($plot->seed ?? null) ? ($seeds['seeds'][$plot->seed] ?? null) : null;
            $started = is_numeric($plot->stageStartedAt ?? null) ? (int) $plot->stageStartedAt : $at;
            $banked = max(0, (int) ($plot->growthMs ?? 0));
            if ($seed !== null && ($state === 'seeds' || $state === 'shoots')) {
                $need = self::stageMs($plot, $state, $seeds);
                $doneAt = $started + max(0, $need - $banked);
                if ($doneAt <= $at) {
                    $plot->state = $state === 'seeds' ? 'shoots' : 'crop';
                    $plot->stageStartedAt = $doneAt;
                    $plot->growthMs = 0;
                    if ($plot->state === 'crop') {
                        // include/garden.js 1043-1054: crop_time, set once when it ripens (js/garden.js tickPlot, #550).
                        $plot->ripeAt = $doneAt;
                    }
                    continue;
                }
            }
            if ($now >= $dryAt) {
                if ($state === 'seeds' || $state === 'shoots') {
                    $plot->growthMs = $banked + max(0, $dryAt - $started);
                }
                $plot->stageStartedAt = $dryAt;
                $plot->wet = false;
                $plot->wetAt = null;
                unset($plot->wetPace);
            }
            return;
        }
    }

    /**
     * Whether a visitor may tend a garden in that yard (G777): the home street's are public
     * (include/garden.js isPublic 1244-1247, main.js doGardenAction 6513-6518), the back
     * yard's need the house's key, the apartment balcony's the apartment's, the treehouse yard's
     * ("tree") the house's (its keys are the house's); the same for each apartment and treehouse (#1746), and a model
     * home's its own ($key: to the home the yard is at, Neighbours::yardPlace). No other yard is anyone's to tend.
     */
    public static function mayTend(string $yard, bool $key, bool $aptKey = false): bool
    {
        return match (explode(':', $yard)[0]) {
            'street' => true,
            'balcony', 'bog_cellar' => $aptKey,
            'back', 'tree', 'model', 'lot' => $key,
            default => false,
        };
    }

    /**
     * Whether a public plot's ripe crop is still its planter's (include/garden.js 1042-1046,
     * 1229-1231; GardenView.as 481-486): for a minute from when it ripened (ripeAt, set once by
     * tickPlot; a watering or its drying restarts the stage clock, never this, #550), anyone but
     * the planter is refused. A crop with no ripeAt is not held. A plot with no planter is the
     * owner's planting.
     */
    public static function held(object $plot, int $me, int $owner, int $now): bool
    {
        if (($plot->state ?? '') !== 'crop') {
            return false;
        }
        // #2010 (Austin 2026-12-28 Option A): the home-street owner is exempt from the 60 s planter hold.
        if ($me > 0 && $me === $owner) {
            return false;
        }
        $ripe = is_numeric($plot->ripeAt ?? null) ? (int) $plot->ripeAt : 0;
        if ($ripe <= 0) {
            return false;
        }
        $planter = is_numeric($plot->planter ?? null) && (int) $plot->planter > 0 ? (int) $plot->planter : $owner;
        return $planter !== $me && $now - $ripe < self::HOLD_MS;
    }

    /**
     * Why the act cannot be done to the plot now (waterPlot, plantPlot, clearPlot, harvestPlot), or null.
     * $public: ['me' => id, 'owner' => id] for a garden on the public home street (the planter's minute).
     */
    public static function refuse(object $plot, array $act, string $type, int $now, array $seeds, ?array $public = null): ?string
    {
        $state = (string) ($plot->state ?? 'clean');
        switch ($act['act']) {
            case 'water':
                // G537: any dry plot takes water, an empty or picked one too (the game's plotNeedsWater).
                return self::needsWater($plot, $now, $seeds) ? null : self::TEXT_WET;
            case 'plant':
                if ($state !== 'clean') {
                    return self::TEXT_NOT_READY;
                }
                $seed = $seeds['seeds'][$act['seed']] ?? null;
                if ($seed === null) {
                    return $type === 'herb' ? self::TEXT_HERB_ONLY : self::TEXT_CROP_ONLY;
                }
                if ($seed['t'] !== $type) {
                    return $type === 'herb' ? self::TEXT_HERB_ONLY : self::TEXT_CROP_ONLY;
                }
                return null;
            case 'clear':
                return $state === 'dirty' ? null : self::TEXT_CLEAR;
            case 'harvest':
                if ($state !== 'crop' || !is_string($plot->seed ?? null)) {
                    return self::TEXT_HARVEST;
                }
                return $public !== null && self::held($plot, (int) $public['me'], (int) $public['owner'], $now) ? self::TEXT_HELD : null;
            case 'guano':
                // G403: the game's fertilizeCheck (GardenPlotView.as 217-222); the Guano is the visitor's own client's.
                if (($state !== 'seeds' && $state !== 'shoots') || !is_string($plot->seed ?? null) || ($plot->fertilized ?? false) === true) {
                    return self::TEXT_FERTILIZE;
                }
                $water = self::waterMs($plot, $seeds);
                $wetAt = is_numeric($plot->wetAt ?? null) ? (int) $plot->wetAt : $now;
                return ($plot->wet ?? false) === true && 1 - ($now - $wetAt) / $water > self::FERTILIZE_PERC ? null : self::TEXT_FERTILIZE_WATER;
        }
        return self::TEXT_NO_PLOT;
    }

    /**
     * The act's change to a plot at time at (wetPlot; plant, clear and harvest each start a stage).
     * $planter: who planted it, on the public home street (include/garden.js 384); 0 elsewhere.
     */
    public static function applyAct(object $plot, string $act, string $seed, int $at, array $seeds = [], int $planter = 0): void
    {
        if ($act === 'water') {
            if (($plot->wet ?? false) !== true) {
                $plot->stageStartedAt = $at;
            }
            $plot->wet = true;
            $plot->wetAt = $at;
            // Poured on today's clock (js/garden.js wetPlot).
            $plot->wetPace = (int) ($seeds['pace'] ?? 0);
            return;
        }
        if ($act === 'guano') {
            // The game's applyFertilizer (include/garden.js 625-639): seeds go to shoots; shoots keep a tenth of what is left.
            $row = is_string($plot->seed ?? null) ? ($seeds['seeds'][$plot->seed] ?? null) : null;
            if ($row === null) {
                return;
            }
            $plot->guanoAt = $at;
            if (($plot->state ?? '') === 'seeds') {
                $plot->state = 'shoots';
                $plot->stageStartedAt = $at;
                $plot->growthMs = 0;
            } elseif (($plot->state ?? '') === 'shoots') {
                $need = self::stageMs($plot, 'shoots', $seeds);
                $started = is_numeric($plot->stageStartedAt ?? null) ? (int) $plot->stageStartedAt : $at;
                $elapsed = max(0, (int) ($plot->growthMs ?? 0)) + (($plot->wet ?? false) === true ? max(0, $at - $started) : 0);
                $plot->stageStartedAt = (int) ceil($at - ($need - 0.1 * max(0, $need - $elapsed)));
                $plot->growthMs = 0;
                $plot->fertilized = true;
            }
            return;
        }
        $plot->state = match ($act) { 'plant' => 'seeds', 'clear' => 'clean', default => 'dirty' };
        $plot->seed = $act === 'plant' ? $seed : null;
        $plot->stageStartedAt = $at;
        $plot->growthMs = 0;
        // include/garden.js 384 and 551: a public plot's planter, kept until the pick; the ripe time goes with the crop.
        unset($plot->planter, $plot->ripeAt);
        if ($act === 'plant' && $planter > 0) {
            $plot->planter = $planter;
        }
        if ($act === 'plant') {
            $plot->growModifier = 1;
            // Planted on today's clock (js/garden.js sowPlot).
            $plot->pace = (int) ($seeds['pace'] ?? 0);
        }
        if ($act !== 'clear' && (isset($plot->fertilized) || isset($plot->guanoAt))) {
            // include/garden.js 553: picking ends the fertilizer with the crop.
            $plot->fertilized = false;
            $plot->guanoAt = null;
        }
    }

    // —— Reading ——

    /** @return array{yard: string, garden: string, plot: string, act: string, seed: string}|null */
    public static function act(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $yard = $raw['yard'] ?? 'street';
        if ($yard !== 'street' && (!is_string($yard) || HomeKinds::readYard($yard) === null)) {
            return null; // no such yard or room
        }
        $garden = $raw['garden'] ?? null;
        $plot = $raw['plot'] ?? null;
        $act = $raw['act'] ?? null;
        $seed = $raw['seed'] ?? '';
        if (!is_string($garden) || preg_match('/^[A-Za-z0-9_:-]{1,80}$/', $garden) !== 1 || !is_string($plot) || preg_match('/^\d{1,2}-\d{1,2}$/', $plot) !== 1
            || !in_array($act, self::ACTS, true) || !is_string($seed) || ($act === 'plant' ? preg_match('/^[a-z_]{1,64}$/', $seed) !== 1 : $seed !== '')) {
            return null;
        }
        return ['yard' => $yard, 'garden' => $garden, 'plot' => $plot, 'act' => $act, 'seed' => $seed];
    }

    private static function homesOf(?object $state): ?object
    {
        $homes = $state?->systems?->features?->homes ?? null;
        return is_object($homes) ? $homes : null;
    }

    /** The garden's plots: the home street's cultivations (cult), the back yard's, or a home's own (YARD_KEYS): the apartment balcony's/Bog cellar's, the treehouse yard's, a model home's. */
    private static function garden(?object $homes, string $yard, string $id): ?object
    {
        $at = HomeKinds::readYard($yard);
        $where = match (true) {
            $yard === 'street' => $homes?->cult ?? null,
            $yard === 'back' => $homes?->backYard ?? null,
            $at !== null => HomeKinds::savedRoom($homes, $at['kind'], $at['room'])?->{self::YARD_KEYS[$at['yard']]} ?? null,
            default => null,
        };
        $garden = is_object($where?->gardens ?? null) ? ($where->gardens->{$id} ?? null) : null;
        return is_object($garden) && is_object($garden->plots ?? null) ? $garden : null;
    }

    /** The plot as it stands now: stored, then each waiting act on it in turn, then ticked to now. */
    private static function plotAt(object $garden, array $act, array $waiting, int $now, array $seeds): ?object
    {
        $plot = $garden->plots->{$act['plot']} ?? null;
        if (!is_object($plot)) {
            return null;
        }
        $plot = json_decode((string) json_encode($plot), false);
        foreach ($waiting as $w) {
            if ($w['yard'] === $act['yard'] && $w['garden'] === $act['garden'] && $w['plot'] === $act['plot']) {
                self::tickPlot($plot, (int) $w['at_ms'], $seeds);
                self::applyAct($plot, (string) $w['act'], (string) $w['seed'], (int) $w['at_ms'], $seeds, self::planterOf($w));
            }
        }
        self::tickPlot($plot, $now, $seeds);
        return $plot;
    }

    /** The planter a waiting row names: its visitor, on the public home street only. */
    private static function planterOf(array $row): int
    {
        return ($row['yard'] ?? '') === 'street' && ($row['act'] ?? '') === 'plant' ? (int) ($row['visitor_id'] ?? 0) : 0;
    }

    /** A block either way (HomeYard's public yard verbs, Buddies' ignores). */
    private function blocked(int $a, int $b): bool
    {
        $t = $this->minn->db->table(Buddies::IGNORES);
        return $this->minn->db->value("SELECT 1 FROM {$t} WHERE (user_id = ? AND ignored_id = ?) OR (user_id = ? AND ignored_id = ?)", [$a, $b, $b, $a]) !== null;
    }

    /**
     * The most of the save's applied ids that are looked at, its newest: the game keeps no more (js/neighbours-mp.js TENDED_KEEP)
     * and the site never has as many waiting (WAITING_MAX), so a save that lists thousands makes no query of thousands.
     */
    public const TENDED_KEEP = 256;

    /** The tending ids the save says it applied (the neighbours-mp slice). */
    public static function applied(?object $state): array
    {
        $list = $state?->systems?->features?->{'neighbours-mp'}?->tended ?? [];
        $out = [];
        foreach (is_array($list) ? array_slice($list, -self::TENDED_KEEP) : [] as $id) {
            if (is_string($id) && preg_match('/^tend-[0-9a-f]{16}$/', $id) === 1) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** data/garden-seeds.json (tools/build-garden-seeds.mjs). */
    public static function seeds(): array
    {
        static $seeds = null;
        if ($seeds === null) {
            $raw = @file_get_contents(dirname(__DIR__) . '/data/garden-seeds.json');
            $json = is_string($raw) ? json_decode($raw, true) : null;
            $seeds = is_array($json) ? $json : ['pace' => 0, 'waterMs' => 43200000, 'rewaterMs' => 3600000, 'legacyWaterMs' => 43200000, 'seeds' => []];
        }
        return $seeds;
    }

    /** The proof for the realtime server to tell the owner (and the others there) at once. */
    private function tell(int $me, int $owner, array $acts): ?string
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null) {
            return null;
        }
        $now = time();
        return RealtimeTicket::sign(['k' => 'home_tend', 'sub' => $me, 'o' => $owner, 'acts' => $acts, 'iat' => $now, 'exp' => $now + self::TELL_TTL, 'n' => bin2hex(random_bytes(8))], $secret);
    }
}
