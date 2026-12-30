<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\RestError;
use stdClass;

/**
 * Whole-house storage for the owner's Crafty Bot online (I572, register G1338):
 *
 * In Glitch a player's house was a single multi-floor location, so Crafty Bot
 * searched every floor's ground stacks, Storage Display Boxes and cabinets
 * (items/npc_crafty_bot.js findItem 1885-1932). Online in Groddle Afternoon the
 * realtime server only streams ground stacks for the floor the owner is
 * standing on, and ground-floor SDBs and cabinets can also be mutated by
 * visitors (LedgerBoxes::buy) or key-holders (LedgerBoxes::cabinetMove).
 *
 * These owner-only endpoints let the owner's Crafty Bot inspect and atomically
 * take or wear items across every floor of their own house (floors 0, 1 and 2)
 * or, I755, of their own Tower (floors 0 to 8, "place":"tower"); never another
 * player's, never an Apartment, Treehouse or Group Hall. The same take feeds a
 * cook from the Refrigerator on the floor they stand on (I574, kind "cab"), and
 * a make from their display boxes there (I919, kind "sdb" with "unsold": a box
 * that is for sale is refused, so a make never uses up a shop's stock).
 *
 * I919: that same take, and it alone, also reaches a display box in another home of the owner's (roomOf): "place"
 * is that home's name (HomeKinds::placeOf: "apartment", "treehouse:1", "model:1"), its floor 0. Nobody buys from a
 * box there and no key opens one, so the stored save is all there is to count; it is read under the save's lock,
 * and a home the owner does not hold gives nothing. The bot's list and its other kinds stay the house's and Tower's.
 *
 * I1277 (Austin 2026-12-30: Make uses your own Refrigerator in every home you own, the owner only): a cook's take
 * from a Refrigerator (kind "cab", FOOD_ONLY_CABINETS; no other cabinet) reaches those homes too. Someone with that
 * home's key may move food in and out of it (LedgerBoxes::cabinetMove) before this save has applied it, so its slots
 * are counted as on an open floor. The take is always from the signed-in player's own save, so a key opens nothing here.
 *
 * I1324 (Austin 2026-12-30: "Yes, with a switch that starts off"): a make's take ("making") reaches a plain cabinet in
 * all those places too, but only one whose own row says `making`, read here under the save's lock, and only a plain
 * stack in it: no bag, nothing with a name, words or wear of its own. Off, or never set: refused "switch".
 *
 * Every test is the same in both. What the house's ground floor is alone in the
 * house, every Tower floor is: a place whose Storage Display Boxes sell to
 * visitors and may have purchases or moves this save has not applied yet
 * (openFloor, LedgerBoxes' uids for a Tower floor: siteUid).
 *
 *   GET  groddle/v1/homes/crafty/storage[?place=tower]
 *        200 {"owner":7,"place":"house","floors":2,"version":12,"items":[...]}
 *   POST groddle/v1/homes/crafty/take
 *        {"op":"cb-<16 hex>","kind":"drop|sdb|cab|cabbag","id":"...","cls":"...","n":3,"floor":1,"pid"?:9,"slot"?:0,"bagIndex"?:0,"expectedCount"?:5,"place"?:"tower"|"model:1","unsold"?:true,"making"?:true}
 *        200 {"status":"settled","kind":"...","id":"...","cls":"...","taken":3,"remaining":2,"op"?:"drop-...-t5","item"?:{...}}
 *        | 409 {"status":"refused","why":"gone|stale|place|for_sale|switch|class|rare|...","available"?:2}
 *   POST groddle/v1/homes/crafty/wear
 *        {"kind":"drop|cab|cabbag","id":"...","cls":"...","wear":10,"floor":1,"pid"?:9,"slot"?:0,"bagIndex"?:0,"place"?:"tower"}
 *        (or {"empty":true,"full":7,"n":1,...} for emptying a full jar in a cabinet)
 *        200 {"status":"settled","id":"...","r":20,"broke":false}
 *        | 409 {"status":"refused","why":"gone|place|stale|bad|..."}
 *
 * Lock order (identical to LedgerBoxes::buy and LedgerBoxes::cabinetMove so
 * concurrent visitor sales, key-holder cabinet moves, save writes and Crafty
 * Bot takes serialize cleanly with zero deadlocks and zero duplication):
 *   1. groddle_ledger_credited (idempotency op row FOR UPDATE)
 *   2. groddle_mp_saves (owner row FOR UPDATE) for sdb/cab/cabbag, or
 *      groddle_drops (stack row FOR UPDATE) for shared floor drops
 *   3. groddle_home_boxes (owner+uid row FOR UPDATE) for floor-0 and Tower SDBs
 *   4. groddle_ledger (Ledger::lock) when moving a shared floor drop into the
 *      owner's ledger via LedgerDrop::give.
 */
final readonly class CraftyStorage
{
    public const ROUTE_LIST = '/groddle/v1/homes/crafty/storage';
    public const ROUTE_TAKE = '/groddle/v1/homes/crafty/take';
    public const ROUTE_WEAR = '/groddle/v1/homes/crafty/wear';

    /** Idempotency kind in groddle_ledger_credited (not in DAILY_KINDS). */
    public const CREDITED_KIND = 'cb_take';

    /** Ground floor (0) plus up to two upper house floors (1, 2; home_limits MAX_FLOORS 3). */
    public const MAX_FLOORS = 3;

    /** I755: the two buildings a bot may stand in, each a location of its own. */
    public const HOUSE = 'house';
    public const TOWER = 'tower';

    /** Maximum items taken in a single Crafty Bot take request. */
    public const MAX_TAKE = 9999;

    public const OP_RE = '/^cb-[0-9a-f]{16}$/';
    public const CLASS_RE = '/^[a-z0-9_]{1,64}$/';

    // —— Pure helpers ——

    /** The building a request names: the house when it names none (an older game's), null for anything else. */
    public static function placeOf(mixed $place): ?string
    {
        return match ($place) {
            null, '', self::HOUSE => self::HOUSE,
            self::TOWER => self::TOWER,
            default => null,
        };
    }

    /** I919: the home with rooms of its own a place names ("apartment", "model:1"), null for the house, the Tower and anything else. @return array{kind: string, room: int}|null */
    public static function roomOf(mixed $place): ?array
    {
        $home = HomeKinds::read($place);
        return $home !== null && HomeKinds::row($home['kind'])['rooms'] ? $home : null;
    }

    /** The most floors a building has. */
    public static function maxFloors(string $place): int
    {
        if (self::roomOf($place) !== null) {
            return 1;
        }
        return $place === self::TOWER ? LedgerBoxes::TOWER_FLOORS : self::MAX_FLOORS;
    }

    /** Whether others may have bought or moved things there that the save has not applied: the house's ground floor, any Tower floor. */
    public static function openFloor(string $place, int $floor): bool
    {
        return $place === self::TOWER || ($floor === 0 && self::roomOf($place) === null);
    }

    /** The uid LedgerBoxes and LedgerFurniture know a piece on an open floor by. */
    public static function siteUid(string $place, int $floor, int $pid): int
    {
        $home = self::roomOf($place);
        if ($home !== null) {
            return HomeKinds::boxOf($home['kind'], $home['room'], $pid);
        }
        return $place === self::TOWER ? LedgerBoxes::towerUid($floor, $pid) : $pid;
    }

    /** The streets of a building's floors: houseStreets, or TOWER-<owner>-<floor>. @return list<string> */
    public static function streets(int $owner, int $floors, string $place): array
    {
        if ($place !== self::TOWER) {
            return self::houseStreets($owner, $floors);
        }
        $out = [];
        for ($f = 0; $owner > 0 && $f < min(LedgerBoxes::TOWER_FLOORS, $floors); $f++) {
            $out[] = "TOWER-{$owner}-{$f}";
        }
        return $out;
    }

    /** Which floor of $owner's own building a street is, null for any other place. */
    public static function floorIn(string $street, int $owner, string $place): ?int
    {
        if ($place !== self::TOWER) {
            return self::floorOfStreet($street, $owner);
        }
        $at = array_search($street, self::streets($owner, LedgerBoxes::TOWER_FLOORS, $place), true);
        return $at === false ? null : (int) $at;
    }

    /**
     * The shared-floor street names for an owner's house floors only:
     * HOUSE-<owner>, HOUSE-<owner>-1, HOUSE-<owner>-2. Never a Tower,
     * Apartment, Treehouse, Group Hall or another player's house.
     *
     * @return list<string>
     */
    public static function houseStreets(int $owner, int $floors = self::MAX_FLOORS): array
    {
        if ($owner <= 0) {
            return [];
        }
        $n = max(1, min(self::MAX_FLOORS, $floors));
        $out = ["HOUSE-{$owner}"];
        for ($f = 1; $f < $n; $f++) {
            $out[] = "HOUSE-{$owner}-{$f}";
        }
        return $out;
    }

    /**
     * Which floor of `$owner`'s house `$street` names (0, 1 or 2), or null for
     * anything else (another owner's house, a Tower, an Apartment, a Group
     * Hall, a public street, etc.).
     */
    public static function floorOfStreet(string $street, int $owner): ?int
    {
        if ($owner <= 0) {
            return null;
        }
        if ($street === "HOUSE-{$owner}") {
            return 0;
        }
        if ($street === "HOUSE-{$owner}-1") {
            return 1;
        }
        if ($street === "HOUSE-{$owner}-2") {
            return 2;
        }
        return null;
    }

    /** Number of floors in the owner's house (0 when they have no home, else 1..3), or in their Tower (0 until it is built, else 2..9; not the one going up). Another home of theirs is one, once it has been used. */
    public static function floorCount(?object $state, string $place = self::HOUSE): int
    {
        if (self::roomOf($place) !== null) {
            return self::floorDecor($state, 0, $place) !== null ? 1 : 0;
        }
        if (!Neighbours::hasHome($state)) {
            return 0;
        }
        if ($place === self::TOWER) {
            $tower = $state?->systems?->features?->{'home-tower'} ?? null;
            // js/home-tower.js normalizeTowerState: a built Tower has at least START_FLOORS (2).
            return is_object($tower) && ($tower->built ?? null) === true
                ? max(2, min(LedgerBoxes::TOWER_FLOORS, is_numeric($tower->floors ?? null) ? (int) $tower->floors : 2))
                : 0;
        }
        $upper = $state?->systems?->features?->homes?->floors?->upper ?? null;
        $extra = is_array($upper) ? min(self::MAX_FLOORS - 1, count($upper)) : 0;
        return 1 + $extra;
    }

    /** The decor object for house floor 0, 1 or 2, for a Tower floor (homes.towerDecor) or for another home (HomeKinds::savedRoom), or null. */
    public static function floorDecor(?object $state, int $floor, string $place = self::HOUSE): ?stdClass
    {
        $homes = $state?->systems?->features?->homes ?? null;
        if (!$homes instanceof stdClass || $floor < 0 || $floor >= self::maxFloors($place)) {
            return null;
        }
        $home = self::roomOf($place);
        if ($home !== null) {
            $row = HomeKinds::savedRoom($homes, $home['kind'], $home['room']);
            return $row instanceof stdClass ? $row : null;
        }
        if ($place === self::TOWER) {
            $row = is_array($homes->towerDecor ?? null) ? ($homes->towerDecor[$floor] ?? null) : null;
            return $row instanceof stdClass ? $row : null;
        }
        if ($floor === 0) {
            return ($homes->decor ?? null) instanceof stdClass ? $homes->decor : null;
        }
        $upper = $homes->floors->upper ?? null;
        $row = is_array($upper) ? ($upper[$floor - 1] ?? null) : null;
        return $row instanceof stdClass ? $row : null;
    }

    /** Floor suffix matching craftybot-feature.js floorTag: '' for 0, '@1' or '@2' for upper floors, '@t0' to '@t8' for the Tower's, '@model:1' for another home. */
    public static function floorTag(int $floor, string $place = self::HOUSE): string
    {
        if (self::roomOf($place) !== null) {
            return '@' . $place;
        }
        if ($place === self::TOWER) {
            return '@t' . $floor;
        }
        return $floor > 0 ? '@' . $floor : '';
    }

    /**
     * Validate and normalize a take request body for `$owner`.
     * Rejects mismatched `owner` (returns `['error' => 'forbidden']`) or bad shape (returns null).
     *
     * @return array<string, mixed>|null
     */
    public static function parseTake(array $body, int $owner): ?array
    {
        if ($owner <= 0) {
            return ['error' => 'forbidden'];
        }
        if (array_key_exists('owner', $body) && (int) $body['owner'] !== $owner) {
            return ['error' => 'forbidden'];
        }
        $op = $body['op'] ?? null;
        $kind = $body['kind'] ?? null;
        $id = $body['id'] ?? null;
        $cls = $body['cls'] ?? null;
        $n = $body['n'] ?? null;
        $floor = $body['floor'] ?? 0;
        $unsold = ($body['unsold'] ?? false) === true;
        $making = ($body['making'] ?? false) === true;
        $place = self::placeOf($body['place'] ?? null);
        // I919: a make's take from a display box may name any home of the owner's. I1277: a cook's from a Refrigerator too.
        if ($place === null && (($kind === 'sdb' && $unsold) || $kind === 'cab') && self::roomOf($body['place']) !== null) {
            $place = $body['place'];
        }
        if ($place === null) {
            return null;
        }
        $expected = $body['expectedCount'] ?? null;
        if (!is_string($op) || preg_match(self::OP_RE, $op) !== 1
            || !in_array($kind, ['drop', 'sdb', 'cab', 'cabbag'], true)
            || !is_string($id) || $id === '' || strlen($id) > 80
            || !is_string($cls) || preg_match(self::CLASS_RE, $cls) !== 1
            || !is_int($n) || $n < 1 || $n > self::MAX_TAKE
            || !is_int($floor) || $floor < 0 || $floor >= self::maxFloors($place)) {
            return null;
        }
        if ($expected !== null && (!is_int($expected) || $expected < 1 || $expected > 10000000)) {
            return null;
        }
        $out = [
            'op' => $op,
            'kind' => $kind,
            'id' => $id,
            'cls' => $cls,
            'n' => $n,
            'floor' => $floor,
            'place' => $place,
            'expectedCount' => $expected,
            'unsold' => $unsold,
            'making' => $making,
        ];
        if ($kind === 'drop') {
            if (!LedgerDrop::opId($id)) {
                return null;
            }
            return $out;
        }
        $pid = $body['pid'] ?? null;
        if (!is_int($pid) || $pid <= 0 || $pid >= LedgerBoxes::TOWER_UID_BASE) {
            return null;
        }
        $out['pid'] = $pid;
        $tag = self::floorTag($floor, $place);
        if ($kind === 'sdb') {
            if ($id !== "sdb:{$pid}{$tag}") {
                return null;
            }
            return $out;
        }
        $slot = $body['slot'] ?? null;
        if (!is_int($slot) || $slot < 0 || $slot > 255) {
            return null;
        }
        $out['slot'] = $slot;
        if ($kind === 'cab') {
            if ($id !== "cab:{$pid}:{$slot}{$tag}") {
                return null;
            }
            return $out;
        }
        $bagIndex = $body['bagIndex'] ?? null;
        if (!is_int($bagIndex) || $bagIndex < 0 || $bagIndex > 255) {
            return null;
        }
        if ($id !== "cabbag:{$pid}:{$slot}:{$bagIndex}{$tag}") {
            return null;
        }
        $out['bagIndex'] = $bagIndex;
        return $out;
    }

    /**
     * Validate and normalize a wear/empty request body for `$owner`.
     * Rejects mismatched `owner` (`['error' => 'forbidden']`) or bad shape (`null`).
     *
     * @return array<string, mixed>|null
     */
    public static function parseWear(array $body, int $owner): ?array
    {
        if ($owner <= 0) {
            return ['error' => 'forbidden'];
        }
        if (array_key_exists('owner', $body) && (int) $body['owner'] !== $owner) {
            return ['error' => 'forbidden'];
        }
        $kind = $body['kind'] ?? null;
        $id = $body['id'] ?? null;
        $cls = $body['cls'] ?? null;
        $floor = $body['floor'] ?? 0;
        $place = self::placeOf($body['place'] ?? null);
        if ($place === null) {
            return null;
        }
        $empty = ($body['empty'] ?? false) === true;
        if (!in_array($kind, ['drop', 'cab', 'cabbag'], true)
            || !is_string($id) || $id === '' || strlen($id) > 80
            || !is_string($cls) || preg_match(self::CLASS_RE, $cls) !== 1
            || !is_int($floor) || $floor < 0 || $floor >= self::maxFloors($place)) {
            return null;
        }
        $out = ['kind' => $kind, 'id' => $id, 'cls' => $cls, 'floor' => $floor, 'place' => $place, 'empty' => $empty];
        if ($empty) {
            if ($kind === 'drop') {
                return null;
            }
            $full = $body['full'] ?? null;
            $n = $body['n'] ?? 1;
            if (!is_int($full) || $full < 1 || $full > 1000000 || !is_int($n) || $n < 1 || $n > 999) {
                return null;
            }
            $out['full'] = $full;
            $out['n'] = $n;
        } else {
            $wear = $body['wear'] ?? null;
            if (!is_int($wear) || $wear < 1 || $wear > 1000000) {
                return null;
            }
            $out['wear'] = $wear;
        }
        if ($kind === 'drop') {
            return LedgerDrop::opId($id) ? $out : null;
        }
        $pid = $body['pid'] ?? null;
        $slot = $body['slot'] ?? null;
        if (!is_int($pid) || $pid <= 0 || $pid >= LedgerBoxes::TOWER_UID_BASE || !is_int($slot) || $slot < 0 || $slot > 255) {
            return null;
        }
        $out['pid'] = $pid;
        $out['slot'] = $slot;
        $tag = self::floorTag($floor, $place);
        if ($kind === 'cab') {
            return $id === "cab:{$pid}:{$slot}{$tag}" ? $out : null;
        }
        $bagIndex = $body['bagIndex'] ?? null;
        if (!is_int($bagIndex) || $bagIndex < 0 || $bagIndex > 255 || $id !== "cabbag:{$pid}:{$slot}:{$bagIndex}{$tag}") {
            return null;
        }
        $out['bagIndex'] = $bagIndex;
        return $out;
    }

    // —— Reading ——

    /**
     * Lists every Crafty Bot-reachable item across all floors of `$owner`'s own house (or Tower):
     * shared floor stacks (`groddle_drops`), SDBs (reconciled with `groddle_home_boxes` &
     * `groddle_home_box_ops`) and cabinets/stored bags (reconciled with `groddle_home_box_ops`).
     *
     * @return array{owner: int, place: string, floors: int, version: int, items: list<array<string, mixed>>}
     */
    public static function listStorage(Db $db, int $owner, mixed $place = null): array
    {
        $place = self::placeOf($place);
        if ($place === null) {
            throw new RestError('groddle_crafty_invalid', 'Not a place a Crafty Bot can stand.', 400);
        }
        if ($owner <= 0) {
            throw new RestError('groddle_crafty_auth', 'Sign in to read your house storage.', 401);
        }
        $saveRow = $db->row('SELECT data, version FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [$owner]);
        $version = $saveRow !== null ? (int) $saveRow['version'] : 0;
        $state = self::decodePlayerState($saveRow['data'] ?? null);
        $floors = self::floorCount($state, $place);
        if ($floors === 0 || $state === null) {
            return ['owner' => $owner, 'place' => $place, 'floors' => 0, 'version' => $version, 'items' => []];
        }
        $economy = Economy::shared();
        $items = [];

        // 1. Shared floor stacks across every floor of the owner's house or Tower.
        $streets = self::streets($owner, $floors, $place);
        if ($streets !== []) {
            $in = implode(', ', array_fill(0, count($streets), '?'));
            $dropRows = $db->rows(
                'SELECT id, dropper_id, street, x, y, class_tsid, count, points, tag FROM '
                . $db->table(LedgerDrop::TABLE)
                . " WHERE status = 'ground' AND street IN ({$in}) ORDER BY created_at, id LIMIT " . LedgerDrop::LIST_MAX,
                $streets
            );
            foreach ($dropRows as $r) {
                $floor = self::floorIn((string) $r['street'], $owner, $place);
                $cls = (string) $r['class_tsid'];
                $count = (int) $r['count'];
                if ($floor === null || $count <= 0 || ($r['tag'] ?? null) !== null) {
                    continue;
                }
                // R64: a rare item another player dropped stays theirs.
                if ((int) $r['dropper_id'] !== $owner && $economy->rare($cls)) {
                    continue;
                }
                $items[] = [
                    'kind' => 'drop',
                    'id' => (string) $r['id'],
                    'floor' => $floor,
                    'street' => (string) $r['street'],
                    'cls' => $cls,
                    'count' => $count,
                    'x' => (int) $r['x'],
                    'y' => (int) $r['y'],
                    'wear' => $r['points'] !== null ? (int) $r['points'] : null,
                ];
            }
        }

        // Furniture listings and selling SDB flags on floor 0 and the Tower's floors.
        $listed = self::listedUids($db, $owner);
        $selling = self::sellingUids($db, $owner);
        $hasLedger = $db->value('SELECT 1 FROM ' . $db->table(Ledger::TABLE) . ' WHERE user_id = ?', [$owner]) !== null;

        // 2. SDBs and cabinets across every floor of the owner's house.
        for ($floor = 0; $floor < $floors; $floor++) {
            $decor = self::floorDecor($state, $floor, $place);
            $open = self::openFloor($place, $floor);
            if ($decor === null || !is_array($decor->placed ?? null)) {
                continue;
            }
            $tag = self::floorTag($floor, $place);
            foreach ($decor->placed as $p) {
                if (!$p instanceof stdClass || !is_numeric($p->id ?? null)) {
                    continue;
                }
                $pid = (int) $p->id;
                $pieceCls = (string) ($p->classTsid ?? '');
                $px = is_numeric($p->x ?? null) ? (int) round((float) $p->x) : 0;
                if ($pid <= 0 || $pid >= LedgerBoxes::TOWER_UID_BASE) {
                    continue;
                }
                $uid = self::siteUid($place, $floor, $pid);
                if ($open && isset($listed[$uid])) {
                    continue;
                }
                if ($pieceCls === LedgerBoxes::SDB) {
                    $disp = $p->display ?? null;
                    if (!$disp instanceof stdClass) {
                        continue;
                    }
                    $cls = (string) ($disp->classTsid ?? '');
                    if ($cls === '' || preg_match(self::CLASS_RE, $cls) !== 1) {
                        continue;
                    }
                    $box = self::sdbAvailable($db, $owner, $state, $p, $open, $uid, $cls, $economy, $hasLedger);
                    if ($box['count'] <= 0) {
                        continue;
                    }
                    $entry = [
                        'kind' => 'sdb',
                        'id' => "sdb:{$pid}{$tag}",
                        'floor' => $floor,
                        'pid' => $pid,
                        'cls' => $cls,
                        'count' => $box['count'],
                        'x' => $px,
                        'sdb' => true,
                        'selling' => $open && isset($selling[$uid]),
                    ];
                    if ($box['points'] !== null) {
                        $entry['points'] = $box['points'];
                    }
                    $items[] = $entry;
                } elseif (isset(LedgerBoxes::CABINETS[$pieceCls]) && is_array($p->contents ?? null)) {
                    $slots = $open
                        ? self::reconciledCabinetSlots($db, $owner, $p, $uid)
                        : self::rawCabinetSlots($p);
                    foreach ($slots as $i => $slot) {
                        if ($slot === null) {
                            continue;
                        }
                        if ($slot['bags'] !== []) {
                            foreach ($slot['bags'] as $j => $held) {
                                $entry = [
                                    'kind' => 'cabbag',
                                    'id' => "cabbag:{$pid}:{$i}:{$j}{$tag}",
                                    'floor' => $floor,
                                    'pid' => $pid,
                                    'slot' => $i,
                                    'bagIndex' => $j,
                                    'cls' => $held['cls'],
                                    'count' => $held['count'],
                                    'x' => $px,
                                ];
                                if ($held['points'] !== null) {
                                    $entry['points'] = $held['points'];
                                }
                                $items[] = $entry;
                            }
                            continue;
                        }
                        $entry = [
                            'kind' => 'cab',
                            'id' => "cab:{$pid}:{$i}{$tag}",
                            'floor' => $floor,
                            'pid' => $pid,
                            'slot' => $i,
                            'cls' => $slot['cls'],
                            'count' => $slot['count'],
                            'x' => $px,
                        ];
                        if ($slot['points'] !== null) {
                            $entry['points'] = $slot['points'];
                        }
                        $items[] = $entry;
                    }
                }
            }
        }

        return ['owner' => $owner, 'place' => $place, 'floors' => $floors, 'version' => $version, 'items' => $items];
    }

    // —— Atomic Take ——

    /**
     * Atomically takes up to `$req['n']` of `$req['cls']` from a shared floor stack,
     * SDB or cabinet slot in `$owner`'s own house. Runs inside the caller's
     * `Ledger::atomically` transaction.
     *
     * @param array<string, mixed> $req validated by parseTake()
     * @return array<string, mixed>
     */
    public static function take(Db $db, Ledger $ledger, int $owner, array $req, int $now): array
    {
        $credited = $db->table(Ledger::CREDITED);
        $op = (string) $req['op'];
        $had = $db->row("SELECT n FROM {$credited} WHERE user_id = ? AND kind = ? AND ref = ? FOR UPDATE", [$owner, self::CREDITED_KIND, $op]);
        if ($had !== null) {
            return [
                'status' => 'settled',
                'again' => true,
                'kind' => $req['kind'],
                'id' => $req['id'],
                'cls' => $req['cls'],
                'taken' => (int) $had['n'],
            ];
        }

        if ($req['kind'] === 'drop') {
            return self::takeDrop($db, $ledger, $owner, $req, $now);
        }
        return self::takeStored($db, $ledger, $owner, $req, $now);
    }

    /** @return array<string, mixed> */
    private static function takeDrop(Db $db, Ledger $ledger, int $owner, array $req, int $now): array
    {
        $drops = $db->table(LedgerDrop::TABLE);
        $dropId = (string) $req['id'];
        $cls = (string) $req['cls'];
        $row = $db->row("SELECT dropper_id, street, class_tsid, count, points, tag, status FROM {$drops} WHERE id = ? FOR UPDATE", [$dropId]);
        if ($row === null || (string) $row['status'] !== 'ground') {
            return ['status' => 'refused', 'why' => 'gone', 'available' => 0];
        }
        $floor = self::floorIn((string) $row['street'], $owner, (string) $req['place']);
        if ($floor === null || $floor !== (int) $req['floor']) {
            return ['status' => 'refused', 'why' => 'place'];
        }
        if ((string) $row['class_tsid'] !== $cls) {
            return ['status' => 'refused', 'why' => 'class'];
        }
        if (($row['tag'] ?? null) !== null) {
            return ['status' => 'refused', 'why' => 'tagged'];
        }
        if ((int) $row['dropper_id'] !== $owner && Economy::shared()->rare($cls)) {
            return ['status' => 'refused', 'why' => 'rare'];
        }
        $have = (int) $row['count'];
        if ($have <= 0) {
            return ['status' => 'refused', 'why' => 'gone', 'available' => 0];
        }
        if ($req['expectedCount'] !== null && $have !== (int) $req['expectedCount']) {
            return ['status' => 'refused', 'why' => 'stale', 'available' => $have];
        }
        $takeN = min((int) $req['n'], $have);
        $partial = $takeN < $have;
        $res = LedgerDrop::give($db, $ledger, $dropId, $owner, 'pickup', $now, $partial ? $takeN : null, $partial ? $have : null);
        if (($res['status'] ?? '') !== 'settled') {
            return $res;
        }
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $db->execute('INSERT INTO ' . $db->table(Ledger::CREDITED) . ' (user_id, kind, ref, n, at) VALUES (?, ?, ?, ?, ?)', [$owner, self::CREDITED_KIND, $req['op'], $takeN, $stamp]);
        return [
            'status' => 'settled',
            'kind' => 'drop',
            'op' => (string) ($res['op'] ?? ''),
            'id' => $dropId,
            'cls' => $cls,
            'taken' => $takeN,
            'remaining' => max(0, $have - $takeN),
            'item' => $res['item'] ?? ['c' => $cls, 'n' => $takeN],
        ];
    }

    /** @return array<string, mixed> */
    private static function takeStored(Db $db, Ledger $ledger, int $owner, array $req, int $now): array
    {
        $saves = $db->table(MultiplayerSave::TABLE);
        // Lock order matches LedgerBoxes::buy / cabinetMove: save row first, then box row.
        $saveRow = $db->row("SELECT data, version FROM {$saves} WHERE user_id = ? FOR UPDATE", [$owner]);
        if ($saveRow === null || !is_string($saveRow['data'] ?? null)) {
            return ['status' => 'refused', 'why' => 'gone', 'available' => 0];
        }
        $floor = (int) $req['floor'];
        $pid = (int) $req['pid'];
        $cls = (string) $req['cls'];
        $kind = (string) $req['kind'];
        $place = (string) $req['place'];
        $home = self::roomOf($place);
        // I1277: a key opens a cabinet in any home (LedgerBoxes::keyPlace), so a room's may have moves waiting as well.
        $open = self::openFloor($place, $floor) || ($home !== null && $kind === 'cab');
        $uid = self::siteUid($place, $floor, $pid);
        if ($home !== null && !Quarter::holdsRoom($db, $owner, $home['kind'], $home['room'])) {
            return ['status' => 'refused', 'why' => 'place', 'available' => 0];
        }

        if ($kind === 'sdb' && $open) {
            // Serialize against concurrent LedgerBoxes::buy / setPrice on this SDB.
            $sale = $db->row('SELECT selling, price, keep_back FROM ' . $db->table(LedgerBoxes::TABLE) . ' WHERE owner_id = ? AND uid = ? FOR UPDATE', [$owner, $uid]);
            // I919: the site's own word on the sale, read under the lock a buyer takes too.
            if ($req['unsold'] && $sale !== null && (int) $sale['selling'] === 1 && (int) $sale['price'] > 0) {
                return ['status' => 'refused', 'why' => 'for_sale', 'available' => 0];
            }
        }
        if ($open && self::isListed($db, $owner, $uid)) {
            return ['status' => 'refused', 'why' => 'for_sale', 'available' => 0];
        }

        $save = SaveShape::decode($saveRow['data']);
        $rawPlayer = is_string($save?->entries?->playerState ?? null) ? $save->entries->playerState : null;
        $state = $rawPlayer !== null && $rawPlayer !== '' ? json_decode($rawPlayer, false) : null;
        if (!$state instanceof stdClass || $floor >= self::floorCount($state, $place)) {
            return ['status' => 'refused', 'why' => 'place', 'available' => 0];
        }
        $decor = self::floorDecor($state, $floor, $place);
        $piece = self::findPiece($decor, $pid);
        if ($piece === null) {
            return ['status' => 'refused', 'why' => 'gone', 'available' => 0];
        }

        $economy = Economy::shared();
        $hasLedger = $db->value('SELECT 1 FROM ' . $db->table(Ledger::TABLE) . ' WHERE user_id = ?', [$owner]) !== null;
        $taken = 0;
        $available = 0;

        if ($kind === 'sdb') {
            if ((string) ($piece->classTsid ?? '') !== LedgerBoxes::SDB || !($piece->display ?? null) instanceof stdClass || (string) ($piece->display->classTsid ?? '') !== $cls) {
                return ['status' => 'refused', 'why' => 'gone', 'available' => 0];
            }
            // Where nobody can buy, a price is on the box's own row alone (js/home-storage.js sdbSelling).
            if ($req['unsold'] && !$open && ($piece->selling ?? false) === true && (int) ($piece->price ?? 0) > 0 && $economy->tradeable($cls)) {
                return ['status' => 'refused', 'why' => 'for_sale', 'available' => 0];
            }
            $box = self::sdbAvailable($db, $owner, $state, $piece, $open, $uid, $cls, $economy, $hasLedger);
            $available = $box['count'];
            $rawCount = max(0, (int) ($piece->display->count ?? 0));
            // Red-team v0.118.0: never deduct more than $rawCount committed in groddle_mp_saves.
            if ($open && $available > $rawCount) {
                return ['status' => 'refused', 'why' => 'stale', 'available' => $rawCount];
            }
            $available = min($available, $rawCount);
            if ($available <= 0) {
                return ['status' => 'refused', 'why' => 'gone', 'available' => 0];
            }
            if ($req['expectedCount'] !== null && $available !== (int) $req['expectedCount']) {
                return ['status' => 'refused', 'why' => 'stale', 'available' => $available];
            }
            $taken = min((int) $req['n'], $available);
            // Deduct from raw display count (leaving pending visitor buys intact for catchUp).
            $newRaw = max(0, $rawCount - $taken);
            $meta = self::extractSlotMeta($piece->display, $newRaw, $taken);
            if ($newRaw <= 0) {
                unset($piece->display, $piece->selling);
            } else {
                $piece->display->count = $newRaw;
                self::trimSlotMeta($piece->display, $newRaw);
            }
            if ($open && $available - $taken <= 0) {
                $db->execute('UPDATE ' . $db->table(LedgerBoxes::TABLE) . ' SET selling = 0, slip = NULL, updated_at = ? WHERE owner_id = ? AND uid = ?', [gmdate('Y-m-d H:i:s', $now), $owner, $uid]);
            }
        } elseif ($kind === 'cab') {
            // I1277: past the house and the Tower only a cook asks, and it uses the Refrigerators; I1324: or a make, of a cabinet switched on.
            $making = $req['making'] === true;
            $cabinets = $home !== null && !$making ? LedgerBoxes::FOOD_ONLY_CABINETS : LedgerBoxes::CABINETS;
            if (!isset($cabinets[(string) ($piece->classTsid ?? '')]) || !is_array($piece->contents ?? null)) {
                return ['status' => 'refused', 'why' => 'gone', 'available' => 0];
            }
            if ($making && !isset(LedgerBoxes::FOOD_ONLY_CABINETS[(string) $piece->classTsid]) && ($piece->making ?? null) !== true) {
                return ['status' => 'refused', 'why' => 'switch', 'available' => 0];
            }
            $slotIdx = (int) $req['slot'];
            $rawSlot = $piece->contents[$slotIdx] ?? null;
            if (!$rawSlot instanceof stdClass || (string) ($rawSlot->classTsid ?? '') !== $cls || (is_array($rawSlot->contents ?? null) && $rawSlot->contents !== [])) {
                return ['status' => 'refused', 'why' => 'gone', 'available' => 0];
            }
            if ($making && !self::plainStack($rawSlot)) {
                return ['status' => 'refused', 'why' => 'gone', 'available' => 0];
            }
            $slots = $open
                ? self::reconciledCabinetSlots($db, $owner, $piece, $uid)
                : self::rawCabinetSlots($piece);
            $effective = $slots[$slotIdx] ?? null;
            $available = ($effective !== null && $effective['cls'] === $cls) ? (int) $effective['count'] : 0;
            $rawCount = max(0, (int) ($rawSlot->count ?? 0));
            // Red-team v0.118.0: refuse as stale if an unapplied key-holder put op pushed $available
            // above $rawCount, preventing clamp-to-zero + catchUp replay duplication.
            if ($open && $available > $rawCount) {
                return ['status' => 'refused', 'why' => 'stale', 'available' => $rawCount];
            }
            $available = min($available, $rawCount);
            if ($available <= 0) {
                return ['status' => 'refused', 'why' => 'gone', 'available' => 0];
            }
            if ($req['expectedCount'] !== null && $available !== (int) $req['expectedCount']) {
                return ['status' => 'refused', 'why' => 'stale', 'available' => $available];
            }
            $taken = min((int) $req['n'], $available);
            $newRaw = max(0, $rawCount - $taken);
            $meta = self::extractSlotMeta($rawSlot, $newRaw, $taken);
            if ($newRaw <= 0) {
                $piece->contents[$slotIdx] = null;
            } else {
                $rawSlot->count = $newRaw;
                self::trimSlotMeta($rawSlot, $newRaw);
            }
        } else {
            // cabbag: held stack inside a bag stored in a cabinet slot (#979).
            if (!isset(LedgerBoxes::CABINETS[(string) ($piece->classTsid ?? '')]) || !is_array($piece->contents ?? null)) {
                return ['status' => 'refused', 'why' => 'gone', 'available' => 0];
            }
            $slotIdx = (int) $req['slot'];
            $bagIdx = (int) $req['bagIndex'];
            $rawSlot = $piece->contents[$slotIdx] ?? null;
            $held = ($rawSlot instanceof stdClass && is_array($rawSlot->contents ?? null)) ? ($rawSlot->contents[$bagIdx] ?? null) : null;
            if (!$held instanceof stdClass || (string) ($held->classTsid ?? '') !== $cls) {
                return ['status' => 'refused', 'why' => 'gone', 'available' => 0];
            }
            $available = max(0, (int) ($held->count ?? 0));
            if ($available <= 0) {
                return ['status' => 'refused', 'why' => 'gone', 'available' => 0];
            }
            if ($req['expectedCount'] !== null && $available !== (int) $req['expectedCount']) {
                return ['status' => 'refused', 'why' => 'stale', 'available' => $available];
            }
            $taken = min((int) $req['n'], $available);
            $newRaw = max(0, $available - $taken);
            $meta = self::extractSlotMeta($held, $newRaw, $taken);
            if ($newRaw <= 0) {
                array_splice($rawSlot->contents, $bagIdx, 1);
                if ($rawSlot->contents === []) {
                    unset($rawSlot->contents);
                }
            } else {
                $held->count = $newRaw;
                self::trimSlotMeta($held, $newRaw);
            }
        }

        // Conserve total holdings AND per-copy wear/tags in the stored save: if the client crashes
        // before saving its updated bot holder, reloading recovers the exact items and their wear/tags
        // in the pack (zero loss, zero dupe, zero free tool repair).
        if (!($state->inventory ?? null) instanceof stdClass) {
            $state->inventory = new stdClass();
        }
        $prevInv = max(0, LedgerMath::count($state->inventory->{$cls} ?? 0));
        $state->inventory->{$cls} = $prevInv + $taken;
        self::appendPackCopyMeta($state, $cls, $prevInv, $taken, $meta['points'], $meta['tags'], $economy);

        $entries = array_filter((array) $save->entries, 'is_string');
        $entries['playerState'] = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $json = SaveShape::encode(SaveShape::with($save, $entries));
        $stamp = gmdate('Y-m-d H:i:s', $now);
        // Keep writer and seq intact so the owning browser tab continues saving seamlessly.
        $db->execute("UPDATE {$saves} SET data = ?, level = ?, version = version + 1, updated_at = ? WHERE user_id = ?", [$json, MultiplayerSave::levelOf($entries), $stamp, $owner]);
        $db->execute('INSERT INTO ' . $db->table(Ledger::CREDITED) . ' (user_id, kind, ref, n, at) VALUES (?, ?, ?, ?, ?)', [$owner, self::CREDITED_KIND, $req['op'], $taken, $stamp]);
        $ledger->log($owner, 'crafty_take', ['op' => $req['op'], 'kind' => $kind, 'id' => $req['id'], 'place' => $place, 'floor' => $floor, 'cls' => $cls, 'n' => $taken], $now);

        $out = [
            'status' => 'settled',
            'kind' => $kind,
            'id' => $req['id'],
            'cls' => $cls,
            'taken' => $taken,
            'remaining' => max(0, $available - $taken),
        ];
        if ($meta['points'] !== null) {
            $out['points'] = $meta['points'];
        }
        if ($meta['tags'] !== null) {
            $out['tags'] = $meta['tags'];
        }
        return $out;
    }

    /** I1324: a stack with nothing of its own (js/making-larder.js plainSlot): a make uses no other out of a cabinet. */
    private static function plainStack(stdClass $slot): bool
    {
        $some = static fn (mixed $list): bool => is_array($list) && array_filter($list, static fn (mixed $v): bool => $v !== null) !== [];
        return ($slot->name ?? '') === '' && !$some($slot->points ?? null) && !$some($slot->tags ?? null);
    }

    /**
     * Extract the exact per-copy `points` and `tags` slices for the `$taken` copies removed from
     * indices `$newRaw .. $newRaw + $taken - 1` of a stored slot (red-team v0.118.0).
     *
     * @return array{points: ?list<int>, tags: ?list<?string>}
     */
    private static function extractSlotMeta(object $slot, int $newRaw, int $taken): array
    {
        $points = null;
        if (is_array($slot->points ?? null)) {
            $slice = array_slice(array_values($slot->points), $newRaw, $taken);
            if ($slice !== []) {
                $points = array_map(static fn ($v): int => max(0, (int) $v), $slice);
            }
        }
        $tags = null;
        if (is_array($slot->tags ?? null)) {
            $slice = array_slice(array_values($slot->tags), $newRaw, $taken);
            if ($slice !== [] && array_filter($slice, static fn ($t): bool => $t !== null) !== []) {
                $tags = array_map(static fn ($t): ?string => is_string($t) && $t !== '' ? $t : null, $slice);
            }
        }
        return ['points' => $points, 'tags' => $tags];
    }

    private static function trimSlotMeta(object $slot, int $newRaw): void
    {
        if (is_array($slot->points ?? null)) {
            $slot->points = array_slice(array_values($slot->points), 0, $newRaw);
        }
        if (is_array($slot->tags ?? null)) {
            $slot->tags = array_slice(array_values($slot->tags), 0, $newRaw);
            if (array_filter($slot->tags, static fn ($t): bool => $t !== null) === []) {
                unset($slot->tags);
            }
        }
    }

    /**
     * Append taken copies' wear (`points`) and `tags` onto `state.systems.tools.condition[cls]`
     * aligned to `$prevInv` so reloading after `crafty/take` never repairs worn tools or strips tags.
     *
     * @param ?list<int> $takenPoints
     * @param ?list<?string> $takenTags
     */
    private static function appendPackCopyMeta(
        object $state,
        string $cls,
        int $prevInv,
        int $taken,
        ?array $takenPoints,
        ?array $takenTags,
        Economy $economy
    ): void {
        $cap = $economy->points($cls);
        if ($cap <= 0 && $takenPoints === null && $takenTags === null) {
            return;
        }
        $defaultPts = LedgerGift::NEW_EMPTY[$cls] ?? $cap;
        if (!($state->systems ?? null) instanceof stdClass) {
            $state->systems = new stdClass();
        }
        if (!($state->systems->tools ?? null) instanceof stdClass) {
            $state->systems->tools = new stdClass();
        }
        if (!($state->systems->tools->condition ?? null) instanceof stdClass) {
            $state->systems->tools->condition = new stdClass();
        }
        $row = $state->systems->tools->condition->{$cls} ?? null;
        if (!$row instanceof stdClass) {
            $row = new stdClass();
            $state->systems->tools->condition->{$cls} = $row;
        }
        $copies = [];
        if (is_array($row->copies ?? null)) {
            $copies = array_values(array_map(static fn ($v): int => max(0, $cap > 0 ? min($cap, (int) $v) : (int) $v), $row->copies));
        } elseif (is_numeric($row->remaining ?? null)) {
            $copies = [($row->broken ?? false) === true ? 0 : max(0, $cap > 0 ? min($cap, (int) $row->remaining) : (int) $row->remaining)];
        }
        if (count($copies) > $prevInv) {
            $copies = array_slice($copies, 0, $prevInv);
        }
        while (count($copies) < $prevInv) {
            $copies[] = $defaultPts;
        }
        for ($i = 0; $i < $taken; $i++) {
            $p = ($takenPoints !== null && array_key_exists($i, $takenPoints)) ? $takenPoints[$i] : $defaultPts;
            $copies[] = max(0, $cap > 0 ? min($cap, (int) $p) : (int) $p);
        }
        $row->copies = $copies;
        $row->remaining = $copies[0] ?? 0;
        $row->broken = ($row->remaining <= 0 && $cap > 0 && !isset(LedgerGift::NEW_EMPTY[$cls]));

        if ($takenTags !== null || is_array($row->tags ?? null)) {
            $tags = is_array($row->tags ?? null) ? array_values($row->tags) : [];
            if (count($tags) > $prevInv) {
                $tags = array_slice($tags, 0, $prevInv);
            }
            while (count($tags) < $prevInv) {
                $tags[] = null;
            }
            for ($i = 0; $i < $taken; $i++) {
                $tags[] = ($takenTags !== null && array_key_exists($i, $takenTags)) ? $takenTags[$i] : null;
            }
            $row->tags = $tags;
        }
    }

    // —— Atomic Wear / Empty ——

    /**
     * Atomically wears a tool (or empties a full jar) on another floor of `$owner`'s house.
     * Runs inside the caller's `Ledger::atomically` transaction.
     *
     * @param array<string, mixed> $req validated by parseWear()
     * @return array<string, mixed>
     */
    public static function wear(Db $db, Ledger $ledger, int $owner, array $req, int $now): array
    {
        if ($req['kind'] === 'drop') {
            $drops = $db->table(LedgerDrop::TABLE);
            $dropId = (string) $req['id'];
            $cls = (string) $req['cls'];
            $row = $db->row("SELECT status, street, class_tsid, points FROM {$drops} WHERE id = ? FOR UPDATE", [$dropId]);
            if ($row === null || (string) $row['status'] !== 'ground') {
                return ['status' => 'refused', 'why' => 'gone'];
            }
            $floor = self::floorIn((string) $row['street'], $owner, (string) $req['place']);
            if ($floor === null || $floor !== (int) $req['floor']) {
                return ['status' => 'refused', 'why' => 'place'];
            }
            if ((string) $row['class_tsid'] !== $cls) {
                return ['status' => 'refused', 'why' => 'class'];
            }
            $cap = Economy::shared()->points($cls);
            if ($cap <= 0) {
                return ['status' => 'settled', 'id' => $dropId, 'r' => null, 'broke' => false];
            }
            $from = $row['points'] === null ? $cap : min($cap, max(0, (int) $row['points']));
            if ($from <= 0) {
                return ['status' => 'settled', 'id' => $dropId, 'r' => 0, 'broke' => false];
            }
            $w = (int) $req['wear'];
            $r = max(0, $from - $w);
            $res = LedgerDrop::wear($db, $ledger, $dropId, $owner, $from, $r, $now);
            if (($res['status'] ?? '') !== 'settled') {
                return $res;
            }
            return ['status' => 'settled', 'id' => $dropId, 'r' => $r, 'broke' => $from <= $w];
        }

        // Cabinet / cabbag tool wear or jar empty inside the owner's stored save.
        $saves = $db->table(MultiplayerSave::TABLE);
        $saveRow = $db->row("SELECT data FROM {$saves} WHERE user_id = ? FOR UPDATE", [$owner]);
        if ($saveRow === null || !is_string($saveRow['data'] ?? null)) {
            return ['status' => 'refused', 'why' => 'gone'];
        }
        $save = SaveShape::decode($saveRow['data']);
        $rawPlayer = is_string($save?->entries?->playerState ?? null) ? $save->entries->playerState : null;
        $state = $rawPlayer !== null && $rawPlayer !== '' ? json_decode($rawPlayer, false) : null;
        $floor = (int) $req['floor'];
        $place = (string) $req['place'];
        if (!$state instanceof stdClass || $floor >= self::floorCount($state, $place)) {
            return ['status' => 'refused', 'why' => 'place'];
        }
        $piece = self::findPiece(self::floorDecor($state, $floor, $place), (int) $req['pid']);
        if ($piece === null || !isset(LedgerBoxes::CABINETS[(string) ($piece->classTsid ?? '')]) || !is_array($piece->contents ?? null)) {
            return ['status' => 'refused', 'why' => 'gone'];
        }
        $slotObj = $piece->contents[(int) $req['slot']] ?? null;
        $target = $req['kind'] === 'cabbag'
            ? (($slotObj instanceof stdClass && is_array($slotObj->contents ?? null)) ? ($slotObj->contents[(int) $req['bagIndex']] ?? null) : null)
            : $slotObj;
        $cls = (string) $req['cls'];
        if (!$target instanceof stdClass || (string) ($target->classTsid ?? '') !== $cls) {
            return ['status' => 'refused', 'why' => 'gone'];
        }
        $count = max(0, (int) ($target->count ?? 0));
        if ($count <= 0) {
            return ['status' => 'refused', 'why' => 'gone'];
        }
        $cap = Economy::shared()->points($cls);
        if ($req['empty'] === true) {
            $full = (int) $req['full'];
            $left = (int) $req['n'];
            $pts = is_array($target->points ?? null) ? array_values($target->points) : [];
            while (count($pts) < $count) {
                $pts[] = 0;
            }
            for ($i = 0; $i < $count && $left > 0; $i++) {
                if ((int) ($pts[$i] ?? 0) >= $full) {
                    $pts[$i] = 0;
                    $left--;
                }
            }
            $target->points = $pts;
            $broke = false;
            $r = 0;
        } else {
            if ($cap <= 0) {
                return ['status' => 'settled', 'id' => $req['id'], 'r' => null, 'broke' => false];
            }
            $w = (int) $req['wear'];
            $pts = is_array($target->points ?? null) ? array_values($target->points) : [];
            while (count($pts) < $count) {
                $pts[] = $cap;
            }
            for ($k = 0; $k < $count; $k++) {
                if ($pts[$k] === null) {
                    $pts[$k] = $cap;
                }
            }
            $idx = -1;
            foreach ($pts as $k => $p) {
                if ((int) $p >= max(1, $w)) {
                    $idx = $k;
                    break;
                }
            }
            if ($idx < 0) {
                foreach ($pts as $k => $p) {
                    if ((int) $p > 0) {
                        $idx = $k;
                        break;
                    }
                }
            }
            if ($idx < 0) {
                return ['status' => 'settled', 'id' => $req['id'], 'r' => 0, 'broke' => false];
            }
            $before = (int) $pts[$idx];
            $broke = $before <= $w;
            $r = $broke ? 0 : $before - $w;
            $pts[$idx] = $r;
            $target->points = $pts;
        }

        $entries = array_filter((array) $save->entries, 'is_string');
        $entries['playerState'] = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $json = SaveShape::encode(SaveShape::with($save, $entries));
        $db->execute("UPDATE {$saves} SET data = ?, level = ?, version = version + 1, updated_at = ? WHERE user_id = ?", [$json, MultiplayerSave::levelOf($entries), gmdate('Y-m-d H:i:s', $now), $owner]);
        return ['status' => 'settled', 'id' => $req['id'], 'r' => $r, 'broke' => $broke, 'points' => $target->points];
    }

    // —— Internal helpers ——

    private static function decodePlayerState(mixed $rawData): ?stdClass
    {
        if (!is_string($rawData) || $rawData === '') {
            return null;
        }
        $save = SaveShape::decode($rawData);
        $raw = is_string($save?->entries?->playerState ?? null) ? $save->entries->playerState : null;
        if ($raw === null || $raw === '') {
            return null;
        }
        $state = json_decode($raw, false);
        return $state instanceof stdClass ? $state : null;
    }

    private static function findPiece(?stdClass $decor, int $pid): ?stdClass
    {
        if ($decor === null || !is_array($decor->placed ?? null)) {
            return null;
        }
        foreach ($decor->placed as $p) {
            if ($p instanceof stdClass && is_numeric($p->id ?? null) && (int) $p->id === $pid) {
                return $p;
            }
        }
        return null;
    }

    /** @return array<int, true> */
    private static function listedUids(Db $db, int $owner): array
    {
        $out = [];
        foreach ($db->rows('SELECT uid FROM ' . $db->table(LedgerFurniture::TABLE) . " WHERE owner_id = ? AND status = 'listed'", [$owner]) as $r) {
            $out[(int) $r['uid']] = true;
        }
        return $out;
    }

    private static function isListed(Db $db, int $owner, int $uid): bool
    {
        return $db->value('SELECT 1 FROM ' . $db->table(LedgerFurniture::TABLE) . " WHERE owner_id = ? AND uid = ? AND status = 'listed'", [$owner, $uid]) !== null;
    }

    /** @return array<int, true> */
    private static function sellingUids(Db $db, int $owner): array
    {
        $out = [];
        foreach ($db->rows('SELECT uid FROM ' . $db->table(LedgerBoxes::TABLE) . ' WHERE owner_id = ? AND selling = 1 AND price > 0', [$owner]) as $r) {
            $out[(int) $r['uid']] = true;
        }
        return $out;
    }

    /**
     * Authoritative stock of an SDB for its owner's Crafty Bot:
     * on an open floor (openFloor), reconciles pending unapplied visitor buys from `groddle_home_box_ops`
     * (and caps tradeable classes to the owner's ledger if seeded); on upper floors,
     * reads the stored display directly.
     *
     * @return array{count: int, points: ?list<?int>}
     */
    private static function sdbAvailable(Db $db, int $owner, stdClass $state, stdClass $piece, bool $open, int $uid, string $cls, Economy $economy, bool $hasLedger): array
    {
        $disp = $piece->display ?? null;
        if (!$disp instanceof stdClass || (string) ($disp->classTsid ?? '') !== $cls) {
            return ['count' => 0, 'points' => null];
        }
        if ($open && $economy->tradeable($cls) && $hasLedger) {
            $now = LedgerBoxes::boxNow($db, $owner, $state, $uid, $cls, 0);
            return ['count' => $now['stock'], 'points' => $now['points']];
        }
        $count = max(0, (int) ($disp->count ?? 0));
        $hasPoints = is_array($disp->points ?? null);
        $points = $hasPoints ? array_slice(array_map(static fn ($r): ?int => LedgerBoxes::copyPoint($r), array_values($disp->points)), 0, $count) : null;
        if ($open && $count > 0) {
            // Even before a ledger row exists, deduct any pending visitor buys recorded in groddle_home_box_ops.
            $copies = [];
            $tags = is_array($disp->tags ?? null) ? json_decode((string) json_encode(array_values($disp->tags)), true) : [];
            for ($i = 0; $i < $count; $i++) {
                $copies[] = ['r' => $points[$i] ?? null, 't' => $tags[$i] ?? null];
            }
            foreach (LedgerBoxes::pending($db, $owner, $uid) as $o) {
                if ($o['kind'] === 'buy' && $o['class'] === $cls) {
                    $copies = LedgerBoxes::withoutSold($copies, $o['tags'], $o['n']);
                }
            }
            $count = count($copies);
            $points = $hasPoints ? array_map(static fn (array $c): ?int => $c['r'], $copies) : null;
        }
        return ['count' => $count, 'points' => $points];
    }

    /**
     * Floor-0 cabinet slots reconciled with pending key-holder moves (`groddle_home_box_ops`),
     * preserving per-slot tool points and stored bags (`contents`).
     *
     * @return array<int, ?array{cls: string, count: int, points: ?list<?int>, bags: list<array{cls: string, count: int, points: ?list<?int>}>}>
     */
    private static function reconciledCabinetSlots(Db $db, int $owner, stdClass $piece, int $pid): array
    {
        $raw = self::rawCabinetSlots($piece);
        $reconciled = LedgerBoxes::cabinetNow($db, $owner, $piece, $pid);
        $out = [];
        foreach ($reconciled as $i => $s) {
            $r = $raw[$i] ?? null;
            if ($r !== null && $r['bags'] !== []) {
                // #108: stored bags with items inside cannot be moved by key-holders.
                $out[$i] = $r;
                continue;
            }
            if ($s === null || (int) ($s['count'] ?? 0) <= 0) {
                $out[$i] = null;
                continue;
            }
            $cls = (string) $s['classTsid'];
            $count = (int) $s['count'];
            $pts = ($r !== null && $r['cls'] === $cls && $r['points'] !== null)
                ? array_slice($r['points'], 0, $count)
                : null;
            $out[$i] = ['cls' => $cls, 'count' => $count, 'points' => $pts, 'bags' => []];
        }
        return $out;
    }

    /**
     * Raw cabinet slots for a placed cabinet, including nested bag contents (#979).
     *
     * @return array<int, ?array{cls: string, count: int, points: ?list<?int>, bags: list<array{cls: string, count: int, points: ?list<?int>}>}>
     */
    private static function rawCabinetSlots(stdClass $piece): array
    {
        $out = [];
        foreach (is_array($piece->contents ?? null) ? $piece->contents : [] as $i => $slot) {
            if (!$slot instanceof stdClass) {
                $out[$i] = null;
                continue;
            }
            $cls = (string) ($slot->classTsid ?? '');
            $count = max(0, (int) ($slot->count ?? 0));
            if ($cls === '' || $count <= 0) {
                $out[$i] = null;
                continue;
            }
            $bags = [];
            if (is_array($slot->contents ?? null) && $slot->contents !== []) {
                foreach ($slot->contents as $held) {
                    if (!$held instanceof stdClass) {
                        continue;
                    }
                    $hCls = (string) ($held->classTsid ?? '');
                    $hCount = max(0, (int) ($held->count ?? 0));
                    if ($hCls === '' || $hCount <= 0) {
                        continue;
                    }
                    $hPts = is_array($held->points ?? null)
                        ? array_slice(array_map(static fn ($r): ?int => LedgerBoxes::copyPoint($r), array_values($held->points)), 0, $hCount)
                        : null;
                    $bags[] = ['cls' => $hCls, 'count' => $hCount, 'points' => $hPts];
                }
            }
            $pts = is_array($slot->points ?? null)
                ? array_slice(array_map(static fn ($r): ?int => LedgerBoxes::copyPoint($r), array_values($slot->points)), 0, $count)
                : null;
            $out[$i] = ['cls' => $cls, 'count' => $count, 'points' => $pts, 'bags' => $bags];
        }
        return $out;
    }
}
