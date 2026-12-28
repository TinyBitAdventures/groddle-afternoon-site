<?php

declare(strict_types=1);

namespace Groddle\Minn;

/**
 * The level builder's op vocabulary (the game's docs/level-builder/spec.md 6.6 and 8.3), a
 * line-for-line port of the game's public/js/builder/ops.js: the store applies the same ops the
 * editor and an agent send, and the game's tests/builder-ops.test.js runs one script of ops
 * through both and compares the bytes. A zone is held as json_decode gives it without $assoc
 * (objects stay stdClass), so {} and [] come back as they went.
 *
 * Key order is kept as ops.js keeps it: an inverse that puts back a removed field carries
 * `order`, the object's keys as they were (reorder).
 *
 * Also the store's cheap structural check (spec 7.1: JSON shape, sizes and limits). The physics
 * and the schema proper are the validator's, in the game.
 */
final class BuilderOps
{
    public const STREET_FIELDS = ['label', 'internalLabel', 'hubId', 'hubName', 'gradient', 'musicFile', 'noMap', 'fogMap', 'bounds', 'rumble', 'ownLight', 'ownEnds', 'shrine'];
    public const LAYER_FIELDS = ['name', 'z', 'w', 'h', 'hidden', 'filters'];
    public const DECO_FIELDS = ['sprite', 'name', 'signText', 'x', 'y', 'w', 'h', 'z', 'r', 'flip', 'hidden', 'animated', 'alpha', 'frame', 'seat'];
    private const ZONE_FIELDS = ['title', 'notes', 'proposal', 'ledges'];

    /** Geometry kinds: the street list each lives in, its id prefix and the fields an op may set. */
    public const GEOMETRY = [
        'platform' => ['list' => 'platforms', 'prefix' => 'plat_', 'fields' => ['x1', 'y1', 'x2', 'y2', 'pc_perm', 'item_perm']],
        'barrier' => ['list' => 'barriers', 'prefix' => 'wall_', 'fields' => ['x', 'y', 'h', 'pc_perm']],
        'ladder' => ['list' => 'ladders', 'prefix' => 'ladder_', 'fields' => ['x', 'y', 'w', 'h', 'tiling']],
        'signpost' => ['list' => 'signposts', 'prefix' => 'signpost_', 'fields' => ['x', 'y', 'w', 'h', 'bare']],
        // Zone ambient effects (the game's js/street-effects.js): steam vents, lava squirts, embers.
        'emitter' => ['list' => 'emitters', 'prefix' => 'fx_', 'fields' => ['kind', 'layer', 'x', 'y', 'sprite', 'rate', 'size', 'height', 'spread', 'period', 'burst', 'hidden', 'when', 'w', 'sway', 'speed', 'frame']],
        // A map maker's own animals and moving things (the game's js/map-creatures.js).
        'creature' => ['list' => 'creatures', 'prefix' => 'creature_', 'fields' => ['sprite', 'layer', 'x', 'y', 'w', 'h', 'z', 'flip', 'alpha', 'sheet', 'clips', 'move', 'rest', 'habits', 'name', 'about', 'says', 'verbs', 'guide', 'click', 'glow', 'hidden', 'friend', 'near', 'shy', 'swoop', 'moods', 'when', 'flicker', 'hearts', 'long']],
        // Lava, steam lifts, rafts and floors that come and go (the game's js/map-gadgets.js).
        'gadget' => ['list' => 'gadgets', 'prefix' => 'gadget_', 'fields' => ['kind', 'look', 'x', 'y', 'w', 'x2', 'y2', 'rise', 'secs', 'wait', 'on', 'off', 'z', 'sprite', 'pic', 'sheet', 'fps', 'hidden', 'when', 'speed', 'runs']],
    ];
    public const CONNECT_FIELDS = ['tsid', 'label', 'hub_id', 'hidden', 'arrive', 'when', 'why'];
    /** A zone edit's fields (schema $defs/streetEdit) and its two kinds. */
    public const EDIT_FIELDS = ['tsid', 'op', 'signpost', 'connect', 'newSignpost'];
    public const EDIT_KINDS = ['add-connect', 'add-signpost'];
    /** Fields whose null is a value (a perm of null is hard both ways), not a missing value. */
    private const NULLABLE = ['pc_perm', 'item_perm'];

    /** Spec section 12. */
    public const MAX_ZONE_BYTES = 4194304;
    public const MAX_OPS = 500;
    public const MAX_STREETS = 40;
    public const MAX_LAYERS = 24;
    public const MAX_DECOS = 1500;
    public const MAX_PLATFORMS = 600;
    /** Zone ambient effects per street (the game's js/street-effects.js EFFECT_LIMITS). */
    public const MAX_EMITTERS = 40;
    public const EFFECT_KINDS = ['steam', 'lava', 'embers', 'fall'];
    /** The numbers only what falls has, and how far down a fall or up a plume goes (EFFECT_RANGES). */
    public const EFFECT_NUMBERS = ['w' => [40, 6000], 'sway' => [0, 200], 'speed' => [10, 300], 'height' => [10, 3000]];
    /** A map's wardrobe: how many outfit drawings, how big, and their names (the game's js/outfit-rules.js WARDROBE_LIMITS, OUTFIT_ID). */
    public const OUTFITS = 12;
    public const OUTFIT_BYTES = 60_000;
    public const OUTFIT_NAME = 48;
    public const OUTFIT_ID = '/^[a-z][a-z0-9-]{0,31}\z/';

    /** A map maker's creatures per street, and what one may carry (the game's js/map-creatures.js CREATURE_LIMITS). */
    public const MAX_CREATURES = 60;
    public const CREATURE_MOVES = ['walk', 'float', 'pass', 'path'];
    /** A path's points: how many, and the most seconds it waits at one. */
    public const CREATURE_POINTS = [2, 12];
    public const CREATURE_WAIT = 120;
    public const CREATURE_FRAMES = 240;
    public const CREATURE_WORDS = ['name' => 40, 'about' => 60, 'line' => 160, 'label' => 24, 'tip' => 80, 'why' => 120, 'thing' => 40, 'armWhy' => 80];
    public const CREATURE_VERBS = 12;

    /**
     * A creature's routine (the game's js/map-routines.js): what its flags look like, its numbers' ranges, how
     * many of each, and the game's own sounds a verb may make (CREATURE_SOUNDS there; a test holds them equal).
     */
    public const ROUTINE_FLAG = '/^[a-z][a-z0-9_]{0,23}\z/';
    public const ROUTINE_CONDITION = '/^!?(?:[a-z][a-z0-9_]{0,23}|hearts:[1-5]|map:[a-z][a-z0-9_]{0,23}|has:[a-z][a-z0-9_]{0,39}(?::[1-9][0-9]?)?|quest:[a-z][a-z0-9_]{0,23}(?::(?:done|now))?|badge:[a-z][a-z0-9_]{0,39}|skill:[a-z][a-z0-9_]{0,39}|level:[1-9][0-9]?|knows:[a-z][a-z0-9_]{0,23}|buff:[a-z][a-z0-9_]{0,23}|wearing:[a-z][a-z0-9-]{0,31}|time:(?:day|night)|holiday:[a-z][a-z0-9_]{0,39}|round:[1-9][0-9]{0,3}:[0-9]{1,4}-[0-9]{1,4}(?:\+[0-9]{1,4}-[0-9]{1,4}){0,3})\z/';
    /** One that is the whole map's, for a gadget, an effect, a road or a quest (MAP_CONDITION there). */
    public const MAP_CONDITION = '/^!?(?:map:[a-z][a-z0-9_]{0,23}|has:[a-z][a-z0-9_]{0,39}(?::[1-9][0-9]?)?|quest:[a-z][a-z0-9_]{0,23}(?::(?:done|now))?|badge:[a-z][a-z0-9_]{0,39}|skill:[a-z][a-z0-9_]{0,39}|level:[1-9][0-9]?|knows:[a-z][a-z0-9_]{0,23}|buff:[a-z][a-z0-9_]{0,23}|wearing:[a-z][a-z0-9-]{0,31}|time:(?:day|night)|holiday:[a-z][a-z0-9_]{0,39}|round:[1-9][0-9]{0,3}:[0-9]{1,4}-[0-9]{1,4}(?:\+[0-9]{1,4}-[0-9]{1,4}){0,3})\z/';
    public const MAP_SETTING = '/^-?map:[a-z][a-z0-9_]{0,23}\z/';
    public const ROUTINE_SETTING = '/^-?(?:map:)?[a-z][a-z0-9_]{0,23}\z/';
    /** A swoop's numbers (js/map-swoop.js SWOOP_RANGES). */
    public const SWOOP = ['range' => [60, 1500], 'every' => [1, 120], 'speed' => [100, 700], 'energy' => [-20, 0], 'mood' => [-20, 0]];
    public const ROUTINE_RANGES = ['secs' => [1, 600], 'dist' => [20, 800], 'rest' => [1, 600], 'run' => [40, 1000], 'back' => [1, 60], 'pic' => [4, 400], 'count' => [1, 99]];
    public const ROUTINE_COUNTS = ['flags' => 10, 'moods' => 6, 'nearSays' => 4, 'gives' => 4, 'afters' => 4];
    /** What a verb may open (OPENS there). */
    public const ROUTINE_OPENS = ['journal', 'map', 'quests'];
    public const CREATURE_SOUNDS = [
        'PET_PIGGY', 'FEED_PIGGY', 'NIBBLE_PIGGY', 'PIGGY_SCOFFS', 'PIGGY_PLOP', 'HAPPY_CHICKEN',
        'CHICKEN_SQUEEZED', 'BUTTERFLY_SING', 'BUTTERFLY_MILK', 'BUTTERFLY_LOTION', 'KITTY_MEW', 'FLYING_KITTY_PURR',
        'FOX_EAT', 'FOX_BRUSH', 'SLOTH_EAT', 'SLOTH_SPIT', 'CROAK', 'EMO_BEAR_HUG',
        'EMOTIONAL_BEAR_HIGH_5', 'KISS_SEND', 'ITEM_PICKUP', 'ITEM_GIVE', 'ITEM_DROP', 'ITEM_EAT',
        'ITEM_DRINK', 'WATER_SPLASH', 'WATERING_CAN', 'HARVEST', 'SHOVEL', 'DOOR_OPEN',
        'DOOR_CLOSE', 'DOOR_CREAK', 'BURP', 'SNEEZING_AHCHOO', 'HEARTBEAT', 'GONG_GIANTS',
        'SPLANK', 'CAMERA_SHUTTER', 'LITTLE_STAR_1', 'CLICK_SUCCESS', 'CLICK_FAILURE',
    ];

    /** Gadgets per street, their kinds and each number's range (the game's js/map-gadgets.js GADGET_RANGES). */
    public const MAX_GADGETS = 32;
    public const GADGET_KINDS = ['pool', 'vent', 'mover', 'floor', 'stream'];
    public const GADGET_LOOKS = ['lava', 'mud', 'water'];
    public const GADGET_RANGES = ['w' => [40, 3000], 'rise' => [60, 1500], 'secs' => [1, 60], 'wait' => [0, 30], 'on' => [0.5, 60], 'off' => [0, 60], 'fps' => [1, 30], 'speed' => [-900, 900]];

    /**
     * The limits check() holds a zone to: an administrator's draft (spec section 12, the constants
     * above; null where the store has never checked a limit) and a player's map (the community maps
     * plan, 2.4: PlayerMaps). The game's public/js/builder/limits.js keeps the same player table and
     * a test there holds the two equal. bounds are width and height; decos is per street, forkDecos
     * a copy of a shipped street (it keeps its decos), forkW, forkH, forkLayers and forkPlatforms how big such a copy may be; zoneBytes the
     * document; opsPerBatch and writesPerMinute the routes'; emitters, particles and rumble (px) a
     * street's effects; populationPerClass, population and quoins a street's population;
     * textureMB, thumbW, thumbH and thumbBytes are the game's and phase B's (not checked here);
     * artPieces and artMB a player's map's own uploads (PlayerMaps' art routes: pieces, and MiB of
     * kept files, 2x and 3x).
     */
    public const LIMITS = [
        'streets' => self::MAX_STREETS,
        'boundsW' => 8000,
        'boundsH' => 6000,
        'layers' => self::MAX_LAYERS,
        'decos' => self::MAX_DECOS,
        'forkDecos' => self::MAX_DECOS,
        'forkW' => 8000,
        'forkH' => 6000,
        'forkLayers' => self::MAX_LAYERS,
        'forkPlatforms' => self::MAX_PLATFORMS,
        'platforms' => self::MAX_PLATFORMS,
        'connects' => null,
        'zoneBytes' => self::MAX_ZONE_BYTES,
        'opsPerBatch' => self::MAX_OPS,
        'writesPerMinute' => 120,
        'emitters' => self::MAX_EMITTERS,
        'particles' => 400,
        'creatures' => self::MAX_CREATURES,
        'gadgets' => self::MAX_GADGETS,
        'rumble' => null,
        'populationPerClass' => null,
        'population' => null,
        'quoins' => null,
        'textureMB' => 192,
        'thumbW' => null,
        'thumbH' => null,
        'thumbBytes' => null,
    ];
    public const PLAYER_LIMITS = [
        'streets' => 8,
        'boundsW' => 6000,
        'boundsH' => 3000,
        'layers' => 12,
        'decos' => 800,
        'forkDecos' => 1500,
        'forkW' => 8000,
        'forkH' => 6000,
        'forkLayers' => 24,
        'forkPlatforms' => 600,
        'platforms' => 200,
        'connects' => 4,
        'zoneBytes' => 524288,
        'opsPerBatch' => 200,
        'writesPerMinute' => 20,
        'emitters' => 10,
        'particles' => 150,
        'creatures' => 60,
        'gadgets' => 16,
        'rumble' => 8,
        'populationPerClass' => 12,
        'population' => 40,
        'quoins' => 30,
        'textureMB' => 160,
        'artPieces' => 160,
        'artMB' => 32,
        'thumbW' => 640,
        'thumbH' => 272,
        'thumbBytes' => 153600,
    ];

    /** The JSON the store writes and compares: slashes and Unicode as they are. */
    public static function encode(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** JSON to a zone or op tree (objects as stdClass), or null when it is not JSON. */
    public static function decode(string $json): mixed
    {
        try {
            return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    private static function copy(mixed $v): mixed
    {
        return json_decode(self::encode($v), false);
    }

    private static function need(bool $cond, string $code, string $message): void
    {
        if (!$cond) {
            throw new BuilderOpError($code, $message);
        }
    }

    private static function isObj(mixed $v): bool
    {
        return $v instanceof \stdClass;
    }

    private static function has(object $o, string $k): bool
    {
        return property_exists($o, $k);
    }

    private static function prop(object $o, string $k): mixed
    {
        return property_exists($o, $k) ? $o->{$k} : null;
    }

    public static function streetRow(\stdClass $zone, mixed $key): \stdClass
    {
        foreach (is_array($zone->streets ?? null) ? $zone->streets : [] as $row) {
            if (self::isObj($row) && ($row->key ?? null) === $key) {
                return $row;
            }
        }
        throw new BuilderOpError('builder_no_street', 'No street "' . (is_string($key) ? $key : '') . '" in this draft.');
    }

    /** @return array{0: ?\stdClass, 1: int} */
    public static function findDeco(\stdClass $street, mixed $id): array
    {
        foreach (is_array($street->layers ?? null) ? $street->layers : [] as $layer) {
            foreach (is_array($layer->decos ?? null) ? $layer->decos : [] as $i => $d) {
                if (self::isObj($d) && ($d->id ?? null) === $id) {
                    return [$layer, $i];
                }
            }
        }
        return [null, -1];
    }

    public static function findLayer(\stdClass $street, mixed $id): \stdClass
    {
        foreach (is_array($street->layers ?? null) ? $street->layers : [] as $layer) {
            if (self::isObj($layer) && ($layer->id ?? null) === $id) {
                return $layer;
            }
        }
        throw new BuilderOpError('builder_no_layer', 'No layer "' . (is_string($id) ? $id : '') . '" on this street.');
    }

    /** The next free id of a geometry kind on a street (plat_<n>, wall_<n>, ladder_<n>, signpost_<n>). */
    public static function nextGeometryId(\stdClass $street, string $kind): string
    {
        self::need(array_key_exists($kind, self::GEOMETRY), 'builder_bad_op', "No geometry kind \"{$kind}\".");
        $g = self::GEOMETRY[$kind];
        $n = 0;
        $list = $street->{$g['list']} ?? null;
        foreach (is_array($list) ? $list : [] as $item) {
            $id = self::isObj($item) ? ($item->id ?? null) : null;
            if (is_string($id) && str_starts_with($id, $g['prefix']) && preg_match('/^(\d+)$/D', substr($id, strlen($g['prefix'])), $m) === 1) {
                $n = max($n, (int) $m[1]);
            }
        }
        return $g['prefix'] . ($n + 1);
    }

    /**
     * [list, index] of a geometry item by id (list is null when the street has none). The list is
     * a copy (a PHP array): a caller that changes it writes it back.
     *
     * @return array{0: ?list<mixed>, 1: int}
     */
    public static function findGeometry(\stdClass $street, string $kind, mixed $id): array
    {
        $list = $street->{self::GEOMETRY[$kind]['list']} ?? null;
        if (!is_array($list)) {
            return [null, -1];
        }
        foreach ($list as $i => $g) {
            if (self::isObj($g) && ($g->id ?? null) === $id) {
                return [$list, $i];
            }
        }
        return [$list, -1];
    }

    /** Put an object's keys in $order (the keys it names first, the rest after, as they are), in place. */
    private static function reorder(\stdClass $target, mixed $order): void
    {
        if (!is_array($order)) {
            return;
        }
        $vars = get_object_vars($target);
        $keys = [];
        foreach ($order as $k) {
            if (is_string($k) && array_key_exists($k, $vars) && !in_array($k, $keys, true)) {
                $keys[] = $k;
            }
        }
        foreach (array_keys($vars) as $k) {
            if (!in_array((string) $k, $keys, true)) {
                $keys[] = (string) $k;
            }
        }
        foreach (array_keys($vars) as $k) {
            unset($target->{$k});
        }
        foreach ($keys as $k) {
            $target->{$k} = $vars[$k];
        }
    }

    /** @return array{set: \stdClass, unset: list<string>, order?: list<string>} */
    private static function patch(\stdClass $target, mixed $set, mixed $unset, array $allowed, string $what, mixed $order = null, array $nullable = []): array
    {
        $set ??= new \stdClass();
        $unset ??= [];
        self::need(self::isObj($set), 'builder_bad_op', "{$what}: set must be an object.");
        self::need(is_array($unset) && array_is_list($unset), 'builder_bad_op', "{$what}: unset must be a list.");
        $keys = array_map('strval', array_keys(get_object_vars($set)));
        foreach ($keys as $k) {
            self::need(in_array($k, $allowed, true), 'builder_bad_op', "{$what}: \"{$k}\" cannot be set here.");
            self::need($set->{$k} !== null || in_array($k, $nullable, true), 'builder_bad_op', "{$what}: \"{$k}\" needs a value (unset removes a field).");
        }
        foreach ($unset as $k) {
            self::need(is_string($k) && in_array($k, $allowed, true), 'builder_bad_op', "{$what}: \"" . (is_string($k) ? $k : '') . '" cannot be unset here.');
        }
        $inv = ['set' => new \stdClass(), 'unset' => []];
        foreach ($keys as $k) {
            if (self::has($target, $k)) {
                $inv['set']->{$k} = self::copy($target->{$k});
            } else {
                $inv['unset'][] = $k;
            }
        }
        $before = array_map('strval', array_keys(get_object_vars($target)));
        $removed = false;
        foreach ($unset as $k) {
            if (self::has($target, $k) && !in_array($k, $keys, true)) {
                $inv['set']->{$k} = self::copy($target->{$k});
                $removed = true;
            }
        }
        foreach ($keys as $k) {
            $target->{$k} = self::copy($set->{$k});
        }
        foreach ($unset as $k) {
            if (!in_array($k, $keys, true)) {
                unset($target->{$k});
            }
        }
        self::reorder($target, $order);
        if ($removed) {
            $inv['order'] = $before;
        }
        return $inv;
    }

    private static function at(mixed $at, int $length): int
    {
        return is_int($at) ? max(0, min($at, $length)) : $length;
    }

    /** @param array<string, mixed> $fields */
    private static function op(array $fields): \stdClass
    {
        return (object) $fields;
    }

    /**
     * Apply one op to the zone (mutating it).
     *
     * @return array{inverse: \stdClass, changed: list<string>}
     */
    public static function apply(\stdClass $zone, mixed $op): array
    {
        self::need(self::isObj($op) && is_string($op->op ?? null), 'builder_bad_op', 'An op is an object with an "op" name.');
        $street = self::prop($op, 'street');
        switch ($op->op) {
            case 'zone.set':
                $inv = self::patch($zone, self::prop($op, 'set'), self::prop($op, 'unset'), self::ZONE_FIELDS, 'zone.set', self::prop($op, 'order'));
                return ['inverse' => self::op(['op' => 'zone.set'] + $inv), 'changed' => ['zone']];
            case 'hub.set':
                $hub = self::prop($op, 'hub');
                self::need($hub === null || self::isObj($hub), 'builder_bad_op', 'hub.set needs a hub or null.');
                $before = self::has($zone, 'hub') ? self::copy($zone->hub) : null;
                $keys = array_map('strval', array_keys(get_object_vars($zone)));
                if ($hub === null) {
                    unset($zone->hub);
                } else {
                    $zone->hub = self::copy($hub);
                }
                self::reorder($zone, self::prop($op, 'order'));
                $inverse = ['op' => 'hub.set', 'hub' => $before];
                if ($hub === null && $before !== null) {
                    $inverse['order'] = $keys;
                }
                return ['inverse' => self::op($inverse), 'changed' => ['hub']];
            case 'asset.set':
                $name = self::prop($op, 'name');
                $asset = self::prop($op, 'asset');
                self::need(is_string($name) && $name !== '', 'builder_bad_op', 'asset.set needs a name.');
                self::need($asset === null || self::isObj($asset), 'builder_bad_op', 'asset.set needs an asset or null.');
                if (!self::isObj($zone->assets ?? null)) {
                    $zone->assets = new \stdClass();
                }
                $before = self::has($zone->assets, $name) ? self::copy($zone->assets->{$name}) : null;
                $keys = array_map('strval', array_keys(get_object_vars($zone->assets)));
                if ($asset === null) {
                    unset($zone->assets->{$name});
                } else {
                    $zone->assets->{$name} = self::copy($asset);
                }
                self::reorder($zone->assets, self::prop($op, 'order'));
                $inverse = ['op' => 'asset.set', 'name' => $name, 'asset' => $before];
                if ($asset === null && $before !== null) {
                    $inverse['order'] = $keys;
                }
                return ['inverse' => self::op($inverse), 'changed' => ["asset:{$name}"]];
            case 'street.add':
                $row = self::prop($op, 'draftStreet');
                self::need(self::isObj($row) && ($row->key ?? null) === $street && is_string($street) && self::isObj($row->street ?? null), 'builder_bad_op', "street.add needs a draftStreet whose key is the op's street.");
                $streets = is_array($zone->streets ?? null) ? $zone->streets : [];
                foreach ($streets as $s) {
                    self::need(($s->key ?? null) !== $street, 'builder_exists', "This draft already has a street \"{$street}\".");
                    self::need(($s->street->tsid ?? null) !== ($row->street->tsid ?? null), 'builder_exists', 'This draft already has a street ' . (string) ($row->street->tsid ?? '') . '.');
                }
                $at = self::at(self::prop($op, 'at'), count($streets));
                array_splice($streets, $at, 0, [self::copy($row)]);
                $zone->streets = $streets;
                return ['inverse' => self::op(['op' => 'street.remove', 'street' => $street]), 'changed' => [$street]];
            case 'street.remove':
                $row = self::streetRow($zone, $street);
                $at = array_search($row, $zone->streets, true);
                array_splice($zone->streets, (int) $at, 1);
                return ['inverse' => self::op(['op' => 'street.add', 'street' => $street, 'draftStreet' => $row, 'at' => (int) $at]), 'changed' => [$street]];
            case 'street.set':
                $s = self::streetRow($zone, $street)->street;
                $inv = self::patch($s, self::prop($op, 'set'), self::prop($op, 'unset'), self::STREET_FIELDS, 'street.set', self::prop($op, 'order'));
                return ['inverse' => self::op(['op' => 'street.set', 'street' => $street] + $inv), 'changed' => [$street]];
            case 'editor.set':
                $row = self::streetRow($zone, $street);
                $editor = self::prop($op, 'editor');
                self::need($editor === null || self::isObj($editor), 'builder_bad_op', 'editor.set needs editor state or null.');
                $before = self::has($row, 'editor') ? self::copy($row->editor) : null;
                $keys = array_map('strval', array_keys(get_object_vars($row)));
                if ($editor === null) {
                    unset($row->editor);
                } else {
                    $row->editor = self::copy($editor);
                }
                self::reorder($row, self::prop($op, 'order'));
                $inverse = ['op' => 'editor.set', 'street' => $street, 'editor' => $before];
                if ($editor === null && $before !== null) {
                    $inverse['order'] = $keys;
                }
                return ['inverse' => self::op($inverse), 'changed' => ["{$street}/editor"]];
            case 'layer.set':
                $layerId = self::prop($op, 'layer');
                $layer = self::findLayer(self::streetRow($zone, $street)->street, $layerId);
                $inv = self::patch($layer, self::prop($op, 'set'), self::prop($op, 'unset'), self::LAYER_FIELDS, 'layer.set', self::prop($op, 'order'));
                return ['inverse' => self::op(['op' => 'layer.set', 'street' => $street, 'layer' => $layerId] + $inv), 'changed' => ["{$street}/{$layerId}"]];
            case 'deco.add':
                $s = self::streetRow($zone, $street)->street;
                $layer = self::findLayer($s, self::prop($op, 'layer'));
                $deco = self::prop($op, 'deco');
                self::need(self::isObj($deco) && is_string($deco->id ?? null) && $deco->id !== '' && is_string($deco->sprite ?? null), 'builder_bad_op', 'deco.add needs a deco with an id and a sprite.');
                self::need(self::findDeco($s, $deco->id)[0] === null, 'builder_exists', "A deco {$deco->id} is already on this street.");
                foreach (array_keys(get_object_vars($deco)) as $k) {
                    self::need($k === 'id' || in_array((string) $k, self::DECO_FIELDS, true), 'builder_bad_op', "deco.add: \"{$k}\" is not a deco field.");
                }
                $decos = is_array($layer->decos ?? null) ? $layer->decos : [];
                array_splice($decos, self::at(self::prop($op, 'at'), count($decos)), 0, [self::copy($deco)]);
                $layer->decos = $decos;
                return ['inverse' => self::op(['op' => 'deco.remove', 'street' => $street, 'id' => $deco->id]), 'changed' => ["{$street}/{$deco->id}"]];
            case 'deco.remove':
                $id = self::prop($op, 'id');
                [$layer, $i] = self::findDeco(self::streetRow($zone, $street)->street, $id);
                self::need($layer !== null, 'builder_no_deco', 'No deco ' . (is_string($id) ? $id : '') . ' on this street.');
                [$deco] = array_splice($layer->decos, $i, 1);
                return ['inverse' => self::op(['op' => 'deco.add', 'street' => $street, 'layer' => $layer->id, 'deco' => $deco, 'at' => $i]), 'changed' => ["{$street}/{$id}"]];
            case 'deco.set':
                $id = self::prop($op, 'id');
                [$layer, $i] = self::findDeco(self::streetRow($zone, $street)->street, $id);
                self::need($layer !== null, 'builder_no_deco', 'No deco ' . (is_string($id) ? $id : '') . ' on this street.');
                $inv = self::patch($layer->decos[$i], self::prop($op, 'set'), self::prop($op, 'unset'), self::DECO_FIELDS, 'deco.set', self::prop($op, 'order'));
                return ['inverse' => self::op(['op' => 'deco.set', 'street' => $street, 'id' => $id] + $inv), 'changed' => ["{$street}/{$id}"]];
            case 'deco.move':
                $id = self::prop($op, 'id');
                $s = self::streetRow($zone, $street)->street;
                [$from, $i] = self::findDeco($s, $id);
                self::need($from !== null, 'builder_no_deco', 'No deco ' . (is_string($id) ? $id : '') . ' on this street.');
                $to = self::findLayer($s, self::prop($op, 'layer'));
                [$deco] = array_splice($from->decos, $i, 1);
                $inv = self::patch($deco, self::prop($op, 'set') ?? new \stdClass(), [], ['x', 'y'], 'deco.move');
                $decos = is_array($to->decos ?? null) ? $to->decos : [];
                array_splice($decos, self::at(self::prop($op, 'at'), count($decos)), 0, [$deco]);
                $to->decos = $decos;
                $back = ['op' => 'deco.move', 'street' => $street, 'id' => $id, 'layer' => $from->id, 'at' => $i];
                if (get_object_vars($inv['set']) !== []) {
                    $back['set'] = $inv['set'];
                }
                return ['inverse' => self::op($back), 'changed' => ["{$street}/{$id}"]];
            case 'connect.add':
                $s = self::streetRow($zone, $street)->street;
                $postId = self::prop($op, 'signpost');
                [$list, $i] = self::findGeometry($s, 'signpost', $postId);
                self::need($i >= 0, 'builder_no_signpost', 'No signpost ' . (is_string($postId) ? $postId : '') . ' on this street.');
                $post = $list[$i];
                $c = self::prop($op, 'connect');
                self::need(self::isObj($c) && is_string($c->tsid ?? null) && is_string($c->label ?? null), 'builder_bad_op', 'connect.add needs a connect with a tsid and a label.');
                foreach (array_keys(get_object_vars($c)) as $k) {
                    self::need(in_array((string) $k, self::CONNECT_FIELDS, true), 'builder_bad_op', "connect.add: \"{$k}\" is not a connect field.");
                }
                $connects = is_array($post->connects ?? null) ? $post->connects : [];
                $at = self::at(self::prop($op, 'at'), count($connects));
                array_splice($connects, $at, 0, [self::copy($c)]);
                $post->connects = $connects;
                return ['inverse' => self::op(['op' => 'connect.remove', 'street' => $street, 'signpost' => $postId, 'at' => $at]), 'changed' => ["{$street}/{$postId}"]];
            case 'connect.remove':
                $s = self::streetRow($zone, $street)->street;
                $postId = self::prop($op, 'signpost');
                [$list, $i] = self::findGeometry($s, 'signpost', $postId);
                self::need($i >= 0, 'builder_no_signpost', 'No signpost ' . (is_string($postId) ? $postId : '') . ' on this street.');
                $post = $list[$i];
                $at = self::prop($op, 'at');
                self::need(is_int($at) && $at >= 0 && $at < (is_array($post->connects ?? null) ? count($post->connects) : 0), 'builder_no_connect', 'Signpost ' . (is_string($postId) ? $postId : '') . ' has no arm ' . (is_int($at) ? $at : '') . '.');
                [$c] = array_splice($post->connects, $at, 1);
                return ['inverse' => self::op(['op' => 'connect.add', 'street' => $street, 'signpost' => $postId, 'connect' => $c, 'at' => $at]), 'changed' => ["{$street}/{$postId}"]];
            case 'connect.set':
                $s = self::streetRow($zone, $street)->street;
                $postId = self::prop($op, 'signpost');
                [$list, $i] = self::findGeometry($s, 'signpost', $postId);
                self::need($i >= 0, 'builder_no_signpost', 'No signpost ' . (is_string($postId) ? $postId : '') . ' on this street.');
                $post = $list[$i];
                $at = self::prop($op, 'at');
                self::need(is_int($at) && $at >= 0 && $at < (is_array($post->connects ?? null) ? count($post->connects) : 0), 'builder_no_connect', 'Signpost ' . (is_string($postId) ? $postId : '') . ' has no arm ' . (is_int($at) ? $at : '') . '.');
                $inv = self::patch($post->connects[$at], self::prop($op, 'set'), self::prop($op, 'unset'), self::CONNECT_FIELDS, 'connect.set', self::prop($op, 'order'));
                return ['inverse' => self::op(['op' => 'connect.set', 'street' => $street, 'signpost' => $postId, 'at' => $at] + $inv), 'changed' => ["{$street}/{$postId}"]];
            case 'population.set':
                $row = self::streetRow($zone, $street);
                $pop = self::prop($op, 'population');
                self::need($pop === null || (self::isObj($pop) && self::isObj($pop->counts ?? null)), 'builder_bad_op', 'population.set needs a population with counts, or null.');
                $before = self::has($row, 'population') ? self::copy($row->population) : null;
                $keys = array_map('strval', array_keys(get_object_vars($row)));
                if ($pop === null) {
                    unset($row->population);
                } else {
                    $row->population = self::copy($pop);
                }
                self::reorder($row, self::prop($op, 'order'));
                $inverse = ['op' => 'population.set', 'street' => $street, 'population' => $before];
                if ($pop === null && $before !== null) {
                    $inverse['order'] = $keys;
                }
                return ['inverse' => self::op($inverse), 'changed' => ["{$street}/population"]];
            case 'hubmap.set':
                self::need(self::isObj($zone->hub ?? null), 'builder_no_hub', 'This draft has no hub yet.');
                $map = self::prop($op, 'map');
                self::need($map === null || (self::isObj($map) && is_array($map->streets ?? null)), 'builder_bad_op', 'hubmap.set needs a map with a streets list, or null.');
                $before = self::has($zone->hub, 'map') ? self::copy($zone->hub->map) : null;
                $keys = array_map('strval', array_keys(get_object_vars($zone->hub)));
                if ($map === null) {
                    unset($zone->hub->map);
                } else {
                    $zone->hub->map = self::copy($map);
                }
                self::reorder($zone->hub, self::prop($op, 'order'));
                $inverse = ['op' => 'hubmap.set', 'map' => $before];
                if ($map === null && $before !== null) {
                    $inverse['order'] = $keys;
                }
                return ['inverse' => self::op($inverse), 'changed' => ['hub']];
            case 'wardrobe.set':
                // An outfit drawing the map lends its visitors (the game's js/outfit-rules.js), as ops.js does it.
                $id = self::prop($op, 'id');
                self::need(is_string($id) && preg_match(self::OUTFIT_ID, $id) === 1, 'builder_bad_op', 'wardrobe.set needs an id: lowercase words joined by -.');
                $o = self::prop($op, 'outfit');
                if ($o !== null) {
                    self::need(self::isObj($o) && is_string($o->name ?? null) && trim($o->name) !== '' && mb_strlen($o->name) <= self::OUTFIT_NAME && array_diff(array_keys(get_object_vars($o)), ['name', 'svg']) === [], 'builder_bad_op', 'An outfit has a name of 1 to ' . self::OUTFIT_NAME . ' characters and its svg.');
                    $why = self::outfitRefusal(is_string($o->svg ?? null) ? $o->svg : '');
                    self::need($why === null, 'builder_bad_op', (string) $why);
                }
                $keys = array_map('strval', array_keys(get_object_vars($zone)));
                $fresh = !is_array($zone->wardrobe ?? null);
                $list = $fresh ? [] : $zone->wardrobe;
                $at = -1;
                foreach ($list as $i => $x) {
                    if (self::isObj($x) && ($x->id ?? null) === $id) {
                        $at = $i;
                        break;
                    }
                }
                $inverse = ['op' => 'wardrobe.set', 'id' => $id, 'outfit' => $at < 0 ? null : (object) ['name' => $list[$at]->name, 'svg' => $list[$at]->svg]];
                $new = $o === null ? null : (object) ['id' => $id, 'name' => $o->name, 'svg' => $o->svg];
                if ($new === null) {
                    self::need($at >= 0, 'builder_not_found', "There is no outfit \"{$id}\".");
                    array_splice($list, $at, 1);
                    $inverse['at'] = $at;
                } elseif ($at >= 0) {
                    $list[$at] = $new;
                } else {
                    self::need(count($list) < self::OUTFITS, 'builder_bad_op', 'A map lends at most ' . self::OUTFITS . ' outfits.');
                    $to = self::prop($op, 'at');
                    array_splice($list, is_int($to) ? max(0, min($to, count($list))) : count($list), 0, [$new]);
                }
                if ($list === []) {
                    unset($zone->wardrobe);
                    if (!$fresh) {
                        $inverse['order'] = $keys;
                    }
                } else {
                    $zone->wardrobe = $list;
                }
                self::reorder($zone, self::prop($op, 'order'));
                return ['inverse' => self::op($inverse), 'changed' => ['wardrobe']];
            case 'journal.set':
                // What the map's journal is called (the game's js/map-real.js), as ops.js does it.
                $v = self::prop($op, 'journal');
                $why = $v === null ? null : MapReal::problem('journal', $v);
                self::need($why === null, 'builder_bad_op', (string) $why);
                $before = self::has($zone, 'journal') ? $zone->journal : null;
                $keys = array_map('strval', array_keys(get_object_vars($zone)));
                if ($v === null) {
                    unset($zone->journal);
                } else {
                    $zone->journal = self::copy($v);
                }
                self::reorder($zone, self::prop($op, 'order'));
                $inverse = ['op' => 'journal.set', 'journal' => $before];
                if ($v === null && $before !== null) {
                    $inverse['order'] = $keys;
                }
                return ['inverse' => self::op($inverse), 'changed' => ['journal']];
            case 'edit.add':
                $e = self::prop($op, 'edit');
                self::need(self::isObj($e) && is_string($e->tsid ?? null) && in_array($e->op ?? null, self::EDIT_KINDS, true), 'builder_bad_op', 'edit.add needs an edit with a tsid and an op (add-connect or add-signpost).');
                foreach (array_keys(get_object_vars($e)) as $k) {
                    self::need(in_array((string) $k, self::EDIT_FIELDS, true), 'builder_bad_op', "edit.add: \"{$k}\" is not an edit field.");
                }
                $c = $e->op === 'add-connect' ? ($e->connect ?? null) : null;
                if ($e->op === 'add-connect') {
                    self::need(is_string($e->signpost ?? null) && $e->signpost !== '' && self::isObj($c) && is_string($c->tsid ?? null) && is_string($c->label ?? null), 'builder_bad_op', 'An add-connect edit names a signpost and a connect with a tsid and a label.');
                } else {
                    self::need(self::isObj($e->newSignpost ?? null), 'builder_bad_op', 'An add-signpost edit carries the new signpost.');
                }
                if ($c !== null) {
                    foreach (array_keys(get_object_vars($c)) as $k) {
                        self::need(in_array((string) $k, self::CONNECT_FIELDS, true), 'builder_bad_op', "edit.add: \"{$k}\" is not a connect field.");
                    }
                }
                $fresh = !is_array($zone->edits ?? null);
                $edits = $fresh ? [] : $zone->edits;
                $at = self::at(self::prop($op, 'at'), count($edits));
                array_splice($edits, $at, 0, [self::copy($e)]);
                $zone->edits = $edits;
                self::reorder($zone, self::prop($op, 'order'));
                $inverse = ['op' => 'edit.remove', 'at' => $at];
                if ($fresh) {
                    $inverse['prune'] = true;
                }
                return ['inverse' => self::op($inverse), 'changed' => ['edits']];
            case 'edit.remove':
                $edits = is_array($zone->edits ?? null) ? $zone->edits : [];
                $at = self::prop($op, 'at');
                self::need(is_int($at) && $at >= 0 && $at < count($edits), 'builder_no_edit', 'This draft has no edit ' . (is_int($at) ? $at : (is_string($at) ? $at : '')) . '.');
                $keys = array_map('strval', array_keys(get_object_vars($zone)));
                [$e] = array_splice($edits, $at, 1);
                $inverse = ['op' => 'edit.add', 'edit' => $e, 'at' => $at];
                if (self::prop($op, 'prune') === true && $edits === []) {
                    unset($zone->edits);
                    $inverse['order'] = $keys;
                } else {
                    $zone->edits = $edits;
                }
                return ['inverse' => self::op($inverse), 'changed' => ['edits']];
            default:
                $parts = explode('.', $op->op);
                $kind = $parts[0];
                $verb = $parts[1] ?? null;
                if (array_key_exists($kind, self::GEOMETRY) && in_array($verb, ['add', 'remove', 'set'], true)) {
                    return self::applyGeometry($zone, $op, $kind, $verb);
                }
                if (isset(MapReal::KINDS[$kind]) && in_array($verb, ['set', 'remove'], true)) {
                    return self::applyReal($zone, $op, $kind, $verb);
                }
                throw new BuilderOpError('builder_bad_op', "Unknown op \"{$op->op}\".");
        }
    }

    /**
     * item.*, badge.*, station.*, recipe.*, quest.* and shop.*: one of the map's own, put in, changed or taken
     * out by its id (the game's js/map-real.js), as ops.js applyRealOp does it.
     *
     * @return array{inverse: \stdClass, changed: list<string>}
     */
    private static function applyReal(\stdClass $zone, \stdClass $op, string $kind, string $verb): array
    {
        $key = MapReal::KINDS[$kind];
        $list = is_array($zone->{$key} ?? null) ? $zone->{$key} : [];
        $v = $verb === 'set' ? self::prop($op, $kind) : null;
        if ($verb === 'set') {
            $why = MapReal::problem($kind, $v);
            self::need($why === null, 'builder_bad_op', (string) $why);
        }
        $id = $v === null ? self::prop($op, 'id') : $v->id;
        $at = -1;
        foreach ($list as $i => $x) {
            if (self::isObj($x) && ($x->id ?? null) === $id) {
                $at = $i;
                break;
            }
        }
        $changed = ["{$kind}/" . (is_string($id) ? $id : '')];
        if ($v === null) {
            self::need($at >= 0, 'builder_not_found', "There is no {$kind} \"" . (is_string($id) ? mb_substr($id, 0, 40) : '') . '".');
            $inverse = ['op' => "{$kind}.set", $kind => $list[$at], 'at' => $at];
            array_splice($list, $at, 1);
            if ($list === []) {
                $inverse['order'] = array_map('strval', array_keys(get_object_vars($zone)));
                unset($zone->{$key});
            } else {
                $zone->{$key} = $list;
            }
            return ['inverse' => self::op($inverse), 'changed' => $changed];
        }
        if ($at >= 0) {
            $inverse = ['op' => "{$kind}.set", $kind => $list[$at]];
            $list[$at] = self::copy($v);
            $zone->{$key} = $list;
            return ['inverse' => self::op($inverse), 'changed' => $changed];
        }
        self::need(count($list) < MapReal::LIMITS[$key], 'builder_bad_op', 'A map has at most ' . MapReal::LIMITS[$key] . " {$key}.");
        array_splice($list, self::at(self::prop($op, 'at'), count($list)), 0, [self::copy($v)]);
        $zone->{$key} = $list;
        self::reorder($zone, self::prop($op, 'order'));
        return ['inverse' => self::op(['op' => "{$kind}.remove", 'id' => $id]), 'changed' => $changed];
    }

    /**
     * platform.*, barrier.*, ladder.*, signpost.*, emitter.*, creature.* and gadget.* (ops.js applyGeometryOp).
     *
     * @return array{inverse: \stdClass, changed: list<string>}
     */
    private static function applyGeometry(\stdClass $zone, \stdClass $op, string $kind, string $verb): array
    {
        $g = self::GEOMETRY[$kind];
        $name = $op->op;
        $key = self::prop($op, 'street');
        $street = self::streetRow($zone, $key)->street;
        if ($verb === 'add') {
            $item = self::prop($op, $kind);
            self::need(self::isObj($item), 'builder_bad_op', "{$name} needs a {$kind}.");
            $allowed = $kind === 'signpost' ? [...$g['fields'], 'connects'] : $g['fields'];
            foreach (array_keys(get_object_vars($item)) as $k) {
                self::need($k === 'id' || in_array((string) $k, $allowed, true), 'builder_bad_op', "{$name}: \"{$k}\" is not a {$kind} field.");
            }
            $hasId = self::has($item, 'id');
            self::need(!$hasId || (is_string($item->id) && $item->id !== ''), 'builder_bad_op', "{$name}: an id is a string.");
            if ($kind === 'signpost' && self::has($item, 'connects')) {
                self::need(is_array($item->connects), 'builder_bad_op', 'signpost.add: connects is a list.');
                foreach ($item->connects as $c) {
                    self::need(self::isObj($c) && is_string($c->tsid ?? null) && is_string($c->label ?? null), 'builder_bad_op', 'signpost.add: each connect has a tsid and a label.');
                    foreach (array_keys(get_object_vars($c)) as $k) {
                        self::need(in_array((string) $k, self::CONNECT_FIELDS, true), 'builder_bad_op', "signpost.add: \"{$k}\" is not a connect field.");
                    }
                }
            }
            $id = $hasId ? $item->id : self::nextGeometryId($street, $kind);
            self::need(self::findGeometry($street, $kind, $id)[1] < 0, 'builder_exists', "A {$kind} {$id} is already on this street.");
            if ($hasId) {
                $copy = self::copy($item);
            } else {
                // { id, ...item }: the id goes first.
                $copy = new \stdClass();
                $copy->id = $id;
                foreach (get_object_vars(self::copy($item)) as $k => $v) {
                    $copy->{$k} = $v;
                }
            }
            $fresh = !is_array($street->{$g['list']} ?? null);
            $list = $fresh ? [] : $street->{$g['list']};
            array_splice($list, self::at(self::prop($op, 'at'), count($list)), 0, [$copy]);
            $street->{$g['list']} = $list;
            self::reorder($street, self::prop($op, 'order'));
            $inverse = ['op' => "{$kind}.remove", 'street' => $key, 'id' => $id];
            if ($fresh) {
                $inverse['prune'] = true;
            }
            return ['inverse' => self::op($inverse), 'changed' => ["{$key}/{$id}"]];
        }
        $id = self::prop($op, 'id');
        [$list, $i] = self::findGeometry($street, $kind, $id);
        self::need($i >= 0, "builder_no_{$kind}", "No {$kind} " . (is_string($id) ? $id : '') . ' on this street.');
        if ($verb === 'remove') {
            $keys = array_map('strval', array_keys(get_object_vars($street)));
            [$item] = array_splice($list, $i, 1);
            $inverse = ['op' => "{$kind}.add", 'street' => $key, $kind => $item, 'at' => $i];
            if (self::prop($op, 'prune') === true && $list === []) {
                unset($street->{$g['list']});
                $inverse['order'] = $keys;
            } else {
                $street->{$g['list']} = $list;
            }
            return ['inverse' => self::op($inverse), 'changed' => ["{$key}/{$id}"]];
        }
        $inv = self::patch($list[$i], self::prop($op, 'set'), self::prop($op, 'unset'), $g['fields'], $name, self::prop($op, 'order'), self::NULLABLE);
        return ['inverse' => self::op(['op' => $name, 'street' => $key, 'id' => $id] + $inv), 'changed' => ["{$key}/{$id}"]];
    }

    /**
     * A batch, all or nothing: a failing op leaves the zone as it was and the error carries its index.
     *
     * @return array{inverses: list<\stdClass>, changed: list<string>}
     */
    public static function applyAll(\stdClass $zone, mixed $ops): array
    {
        self::need(is_array($ops) && array_is_list($ops), 'builder_bad_op', 'ops must be a list.');
        $done = [];
        $changed = [];
        foreach ($ops as $i => $op) {
            try {
                $r = self::apply($zone, $op);
            } catch (BuilderOpError $e) {
                for ($j = count($done) - 1; $j >= 0; $j--) {
                    self::apply($zone, $done[$j]);
                }
                throw $e->at($i);
            }
            $done[] = $r['inverse'];
            foreach ($r['changed'] as $c) {
                if (!in_array($c, $changed, true)) {
                    $changed[] = $c;
                }
            }
        }
        return ['inverses' => array_reverse($done), 'changed' => $changed];
    }

    /** "3 deco.set, 1 deco.add". @param list<mixed> $ops */
    public static function summary(array $ops): string
    {
        $n = [];
        foreach ($ops as $op) {
            $k = is_object($op) && is_string($op->op ?? null) ? $op->op : '?';
            $n[$k] = ($n[$k] ?? 0) + 1;
        }
        $out = [];
        foreach ($n as $k => $v) {
            $out[] = "{$v} {$k}";
        }
        return implode(', ', $out);
    }

    /**
     * What is wrong with a hub's map (the game's js/map-region.js and hub maps): a line a street on the
     * 760 x 460 map, #rrggbb colours, the name of the picture it is painted with. @return list<string>
     */
    private static function hubMapProblems(mixed $map, int $max): array
    {
        if (!self::isObj($map) || !is_array($map->streets ?? null) || !array_is_list($map->streets)) {
            return ['A hub map has a list of streets.'];
        }
        $bad = [];
        if (count($map->streets) > $max * 2) {
            $bad[] = 'A hub map has a line for each street.';
        }
        foreach ($map->streets as $l) {
            $ok = self::isObj($l) && is_string($l->tsid ?? null) && is_string($l->name ?? null) && mb_strlen($l->name) <= 80;
            foreach (['x1' => 760, 'y1' => 460, 'x2' => 760, 'y2' => 460] as $k => $to) {
                $v = $ok ? ($l->{$k} ?? null) : null;
                $ok = $ok && (is_int($v) || is_float($v)) && $v >= 0 && $v <= $to;
            }
            if (!$ok) {
                $bad[] = 'A street on the hub map has a tsid, a name, and x1, y1, x2, y2 on the 760 by 460 map.';
                break;
            }
        }
        foreach (['color', 'top_color', 'btm_color'] as $k) {
            if (self::has($map, $k) && (!is_string($map->{$k}) || preg_match('/^#?[0-9a-f]{6}$/i', $map->{$k}) !== 1)) {
                $bad[] = 'A hub map\'s colours are written #rrggbb.';
                break;
            }
        }
        if (self::has($map, 'bg') && (!is_string($map->bg) || preg_match('/^[A-Za-z0-9_.-]{1,96}$/', $map->bg) !== 1)) {
            $bad[] = 'A hub map\'s bg is the name of a picture.';
        }
        return $bad;
    }

    /** PURE: whether a map's proposal may stand: anybody reads it on the map's own page. */
    public static function proposal(mixed $v): bool
    {
        return is_string($v) && mb_strlen($v) <= 4000 && preg_match('/[\x00-\x08\x0b-\x1f]/', $v) !== 1 && !WordFilter::has($v);
    }

    /**
     * What is wrong with the rides a hub's map draws (the game's js/map-rides.js rideProblems, the same rules): each
     * goes round in whole seconds, stands at two to eight stops in turn, and only on the map's own streets. @return list<string>
     */
    private static function rideProblems(mixed $rides, mixed $streets): array
    {
        if ($rides === null) {
            return [];
        }
        if (!is_array($rides) || !array_is_list($rides) || count($rides) > 4) {
            return ['rides is a list of up to 4.'];
        }
        $own = [];
        foreach (is_array($streets) ? $streets : [] as $row) {
            $own[] = $row->street->tsid ?? null;
        }
        $name = static fn (mixed $v): bool => is_string($v) && trim($v) !== '' && mb_strlen($v) <= 40;
        $on = static fn (mixed $v, int $to): bool => (is_int($v) || is_float($v)) && $v >= 0 && $v <= $to;
        $ids = [];
        foreach ($rides as $r) {
            $id = self::isObj($r) ? ($r->id ?? null) : null;
            if (!is_string($id) || preg_match('/^[a-z][a-z0-9_]{0,23}$/', $id) !== 1 || isset($ids[$id]) || !$name($r->name ?? null)) {
                return ['A ride has an id of its own and a name of up to 40 letters.'];
            }
            $ids[$id] = true;
            if (array_diff(array_keys(get_object_vars($r)), ['id', 'name', 'kind', 'color', 'round', 'inside', 'stops']) !== []
                || (self::has($r, 'kind') && !in_array($r->kind, ['truck', 'bus', 'train', 'boat', 'balloon'], true))
                || (self::has($r, 'color') && (!is_string($r->color) || preg_match('/^#[0-9a-f]{6}$/i', $r->color) !== 1))
                || !is_int($r->round ?? null) || $r->round < 10 || $r->round > 3600
                || (self::has($r, 'inside') && !in_array($r->inside, $own, true))) {
                return ['A ride is a truck, bus, train, boat or balloon with a #rrggbb colour, goes round in 10 to 3600 whole seconds, and is ridden in one of the map\'s own streets.'];
            }
            $stops = $r->stops ?? null;
            if (!is_array($stops) || !array_is_list($stops) || count($stops) < 2 || count($stops) > 8) {
                return ['A ride has 2 to 8 stops.'];
            }
            $last = -1;
            foreach ($stops as $s) {
                $ok = self::isObj($s) && in_array($s->tsid ?? null, $own, true) && $name($s->name ?? null) && $on($s->x ?? null, 760) && $on($s->y ?? null, 460)
                    && is_int($s->from ?? null) && is_int($s->to ?? null) && $s->from > $last && $s->to > $s->from && $s->to <= $r->round;
                $via = $ok ? ($s->via ?? []) : null;
                $ok = $ok && is_array($via) && array_is_list($via) && count($via) <= 6;
                foreach ($ok ? $via : [] as $p) {
                    $ok = $ok && is_array($p) && count($p) === 2 && $on($p[0] ?? null, 760) && $on($p[1] ?? null, 460);
                }
                if (!$ok) {
                    return ['A ride\'s stop is on one of the map\'s own streets, with a name, a place on the 760 by 460 map, and the seconds it stands there, after the stop before.'];
                }
                $last = $s->to;
            }
        }
        return [];
    }

    /** PURE: why a body is not an outfit drawing, or null. As the game's js/outfit-rules.js outfitRefusal; whoever wears it reads the drawing itself (js/outfit-svg.js). */
    public static function outfitRefusal(string $body, int $max = self::OUTFIT_BYTES): ?string
    {
        if (strlen($body) > $max) {
            return 'The drawing is too big: at most ' . intdiv($max, 1000) . ' KB. Use fewer, larger shapes.';
        }
        if (!mb_check_encoding($body, 'UTF-8') || preg_match('/^\s*(?:<\?xml[^>]*>\s*)?(?:<!--.*?-->\s*)*<svg\b[^>]*\bdata-groddle-outfit\b/s', $body) !== 1 || !str_contains($body, '</svg>')) {
            return 'Send the outfit drawing itself: one <svg data-groddle-outfit="1" ...> ... </svg>, as clothing-maker/claude.md describes.';
        }
        if (preg_match('/<\s*(?:script|image|foreignObject|iframe)\b|\bon[a-z]+\s*=|(?:data|javascript|https?):(?!\/\/www\.w3\.org\/)/i', $body) === 1) {
            return 'Only shapes and colours: no scripts, pictures or links.';
        }
        return null;
    }

    /**
     * What is wrong with a street's creatures (the game's js/map-creatures.js): the shape and sizes the game
     * relies on, and the words a player reads, which take the rules a street's name does. @return list<array{0: string, 1: string}>
     */
    private static function creatureProblems(mixed $list, ?int $max): array
    {
        if ($list === null) {
            return [];
        }
        if (!is_array($list) || !array_is_list($list)) {
            return [['', 'creatures is a list.']];
        }
        if ($max !== null && count($list) > $max) {
            return [['', "At most {$max} creatures on a street."]];
        }
        $bad = [];
        $words = static fn (mixed $v, string $k): bool => is_string($v) && trim($v) !== '' && mb_strlen($v) <= self::CREATURE_WORDS[$k] && preg_match('/[\x00-\x1f\x{2014}]|glitch/iu', $v) !== 1 && !WordFilter::has($v);
        foreach ($list as $j => $c) {
            $say = static function (string $why) use (&$bad, $j): void {
                $bad[] = ["/{$j}", $why];
            };
            if (!self::isObj($c) || !is_string($c->sprite ?? null) || $c->sprite === '' || !is_numeric($c->x ?? null) || !is_numeric($c->y ?? null) || !is_numeric($c->w ?? null) || !is_numeric($c->h ?? null)) {
                $say('A creature has a sprite, x, y, w and h.');
                continue;
            }
            $sheet = $c->sheet ?? null;
            $frames = 1;
            if ($sheet !== null) {
                $rects = self::isObj($sheet) ? ($sheet->rects ?? null) : null;
                if (is_array($rects)) {
                    $frames = count($rects);
                    foreach ($rects as $r) {
                        if (!is_array($r) || count($r) < 4 || count($r) > 6 || count(array_filter($r, 'is_numeric')) !== count($r)) {
                            $say('Each of a sheet\'s rects is [x, y, w, h, ox, oy].');
                            break;
                        }
                    }
                } elseif (self::isObj($sheet) && is_int($sheet->cols ?? null) && is_int($sheet->rows ?? null) && $sheet->cols > 0 && $sheet->rows > 0) {
                    $frames = $sheet->cols * $sheet->rows;
                } else {
                    $say('A sheet has cols and rows, or rects.');
                }
                if ($frames < 1 || $frames > self::CREATURE_FRAMES) {
                    $say('A sheet has 1 to ' . self::CREATURE_FRAMES . ' frames.');
                }
            }
            $clips = $c->clips ?? null;
            if ($clips !== null && (!self::isObj($clips) || count(get_object_vars($clips)) > 16)) {
                $say('clips is an object of up to 16 runs of frames.');
            }
            $move = $c->move ?? null;
            if ($move !== null && self::isObj($move) && ($move->kind ?? null) === 'path') {
                foreach (self::pathProblems($move) as $why) {
                    $say($why);
                }
            } elseif ($move !== null && (!self::isObj($move) || !in_array($move->kind ?? null, self::CREATURE_MOVES, true) || !is_numeric($move->from ?? null) || !is_numeric($move->to ?? null))) {
                $say('A move has a kind (walk, float or pass), from and to, or is a path with points.');
            } elseif ($move !== null && self::has($move, 'ground') && !is_bool($move->ground)) {
                $say('A move\'s ground is true or false.');
            }
            $said = [];
            foreach (['name', 'about'] as $k) {
                if (self::has($c, $k)) {
                    $said[] = [$c->{$k}, $k];
                }
            }
            $says = $c->says ?? [];
            $verbs = $c->verbs ?? [];
            if (!is_array($says) || !array_is_list($says) || count($says) > 8 || !is_array($verbs) || !array_is_list($verbs) || count($verbs) > self::CREATURE_VERBS) {
                $say('A creature says at most 8 lines and has at most ' . self::CREATURE_VERBS . ' verbs.');
                continue;
            }
            foreach ($says as $line) {
                $said[] = [$line, 'line'];
            }
            foreach ($verbs as $v) {
                $said[] = [self::isObj($v) ? ($v->label ?? null) : null, 'label'];
                if (self::isObj($v) && self::has($v, 'says')) {
                    $said[] = [$v->says, 'line'];
                }
                if (self::isObj($v) && self::has($v, 'wear') && (!is_string($v->wear) || preg_match(self::OUTFIT_ID, $v->wear) !== 1)) {
                    $say('A verb\'s wear is the id of an outfit in the map\'s wardrobe.');
                }
            }
            if (self::has($c, 'when') && !self::conditions($c->when, self::ROUTINE_CONDITION)) {
                $say('when is a list of 1 to ' . self::ROUTINE_COUNTS['flags'] . ' conditions.');
            }
            if (self::has($c, 'flicker') && !is_bool($c->flicker)) {
                $say('flicker is true or false.');
            }
            foreach (self::routineProblems($c, $said) as $why) {
                $say($why);
            }
            foreach ($said as [$v, $k]) {
                if (!$words($v, $k)) {
                    $say('A creature\'s ' . ['name' => 'name', 'about' => 'line under its name', 'line' => 'words', 'label' => 'verb', 'tip' => 'verb\'s tip', 'why' => 'reason', 'thing' => 'thing to hold'][$k] . ' is 1 to ' . self::CREATURE_WORDS[$k] . ' characters, with no rude words.');
                    break;
                }
            }
        }
        return $bad;
    }

    /**
     * What is wrong with a creature's routine (the game's js/map-routines.js): the shapes of its flags, things
     * and numbers. Every word a visitor would read is added to $said, for the check its other words get.
     *
     * @param list<array{0: mixed, 1: string}> $said @return list<string>
     */
    private static function routineProblems(\stdClass $c, array &$said): array
    {
        $bad = [];
        $flags = static function (mixed $v, string $re, string $what) use (&$bad): void {
            if (!is_array($v) || !array_is_list($v) || $v === [] || count($v) > self::ROUTINE_COUNTS['flags'] || count(array_filter($v, static fn (mixed $f): bool => is_string($f) && preg_match($re, $f) === 1)) !== count($v)) {
                $bad[] = "{$what} is a list of 1 to " . self::ROUTINE_COUNTS['flags'] . ' short lowercase words.';
            }
        };
        $only = static function (mixed $o, array $keys, string $what) use (&$bad): bool {
            if (!self::isObj($o)) {
                $bad[] = "{$what} is an object.";
                return false;
            }
            $extra = array_diff(array_keys(get_object_vars($o)), $keys);
            if ($extra !== []) {
                $bad[] = "{$what} has no field \"" . mb_substr((string) reset($extra), 0, 24) . '".';
            }
            return true;
        };
        $range = static function (\stdClass $o, string $k, string $r, string $what) use (&$bad): void {
            [$lo, $hi] = self::ROUTINE_RANGES[$r];
            if (self::has($o, $k) && (!self::finite($o->{$k}) || $o->{$k} < $lo || $o->{$k} > $hi)) {
                $bad[] = "{$what} is {$lo} to {$hi}.";
            }
        };
        $bools = static function (\stdClass $o, array $keys) use (&$bad): void {
            foreach ($keys as $k) {
                if (self::has($o, $k) && !is_bool($o->{$k})) {
                    $bad[] = "{$k} is true or false.";
                }
            }
        };
        $clips = static function (\stdClass $o, array $keys) use (&$bad): void {
            foreach ($keys as $k) {
                if (self::has($o, $k) && (!is_string($o->{$k}) || $o->{$k} === '' || strlen($o->{$k}) > 24)) {
                    $bad[] = "{$k} names one of its clips.";
                }
            }
        };
        $lines = static function (\stdClass $o, string $what, int $max) use (&$bad, &$said): void {
            if (!self::has($o, 'says')) {
                return;
            }
            if (!is_array($o->says) || !array_is_list($o->says) || count($o->says) > $max) {
                $bad[] = "{$what} says up to {$max} lines.";
                return;
            }
            foreach ($o->says as $line) {
                $said[] = [$line, 'line'];
            }
        };
        $sound = static function (\stdClass $o) use (&$bad): void {
            if (self::has($o, 'sound') && !in_array($o->sound, self::CREATURE_SOUNDS, true)) {
                $bad[] = 'A verb\'s sound is one of the game\'s own.';
            }
        };
        $thing = static function (mixed $t) use (&$bad, &$said, $only, $range): void {
            // An id alone (and maybe how many) is a real item, the map's own or the game's.
            if (is_string($t) || (self::isObj($t) && !self::has($t, 'name'))) {
                $id = is_string($t) ? $t : ($t->id ?? null);
                if (!is_string($id) || preg_match(MapReal::ITEM, $id) !== 1 || (self::isObj($t) && (array_diff(array_keys(get_object_vars($t)), ['id', 'n']) !== [] || (self::has($t, 'n') && !self::counts($t->n))))) {
                    $bad[] = 'gives is an item\'s id, or { id, n } with n from 1 to 99, or a thing to hold with a name.';
                }
                return;
            }
            if (!$only($t, ['id', 'name', 'pic'], 'A thing to hold')) {
                return;
            }
            if (!is_string($t->id ?? null) || preg_match(self::ROUTINE_FLAG, $t->id) !== 1) {
                $bad[] = 'A thing to hold has an id of short lowercase letters.';
            }
            $said[] = [$t->name ?? null, 'thing'];
            if (!self::has($t, 'pic')) {
                return;
            }
            if (!$only($t->pic, ['sprite', 'frame', 'w', 'h'], 'A thing\'s pic')) {
                return;
            }
            $f = $t->pic->frame ?? [0, 0, 1, 1];
            if (!is_string($t->pic->sprite ?? null) || preg_match('/^[A-Za-z0-9_.-]{1,96}\z/', $t->pic->sprite) !== 1 || !self::finite($t->pic->w ?? null) || !self::finite($t->pic->h ?? null)
                || !is_array($f) || count($f) !== 4 || count(array_filter($f, static fn (mixed $n): bool => self::finite($n) && $n >= 0)) !== 4) {
                $bad[] = 'A thing\'s pic is a sprite, w and h, and maybe a frame [x, y, w, h].';
            }
            $range($t->pic, 'w', 'pic', 'A thing\'s width');
            $range($t->pic, 'h', 'pic', 'A thing\'s height');
        };
        $things = static function (mixed $g) use (&$bad, $thing): void {
            if (is_array($g) && ($g === [] || !array_is_list($g) || count($g) > self::ROUTINE_COUNTS['gives'])) {
                $bad[] = 'gives is a thing, or a list of up to ' . self::ROUTINE_COUNTS['gives'] . '.';
                return;
            }
            foreach (is_array($g) ? $g : [$g] as $t) {
                $thing($t);
            }
        };
        if (self::has($c, 'hearts')) {
            $why = MapReal::problem('hearts', $c->hearts);
            if ($why !== null) {
                $bad[] = $why;
            }
            foreach ($why === null && is_array($c->hearts->at ?? null) ? $c->hearts->at : [] as $h) {
                if (self::has($h, 'gives')) {
                    $things($h->gives);
                }
            }
        }
        if (self::has($c, 'friend') && (!is_string($c->friend) || preg_match(self::ROUTINE_FLAG, $c->friend) !== 1)) {
            $bad[] = 'friend is one of its flags.';
        }
        if (self::has($c, 'near') && $only($c->near, ['dist', 'clip', 'says', 'when', 'sets', 'once', 'rest', 'goes'], 'near')) {
            if (self::has($c->near, 'goes') && (!is_string($c->near->goes) || preg_match('/^signpost_[0-9]{1,6}\z/', $c->near->goes) !== 1)) {
                $bad[] = 'near goes by one of the street\'s signposts.';
            }
            $range($c->near, 'dist', 'dist', 'near\'s dist');
            $range($c->near, 'rest', 'rest', 'near\'s rest');
            $clips($c->near, ['clip']);
            $bools($c->near, ['once']);
            $lines($c->near, 'near', self::ROUTINE_COUNTS['nearSays']);
            if (self::has($c->near, 'when')) {
                $flags($c->near->when, self::ROUTINE_CONDITION, 'near\'s when');
            }
            if (self::has($c->near, 'sets')) {
                $flags($c->near->sets, self::ROUTINE_SETTING, 'near\'s sets');
            }
        }
        if (self::has($c, 'shy') && $only($c->shy, ['run', 'back', 'hide'], 'shy')) {
            $range($c->shy, 'run', 'run', 'shy\'s run');
            $range($c->shy, 'back', 'back', 'shy\'s back');
            $clips($c->shy, ['hide']);
        }
        if (self::has($c, 'swoop') && $only($c->swoop, ['range', 'every', 'speed', 'clip', 'at', 'hit', 'when', 'energy', 'mood', 'says', 'sets', 'sound', 'sitting', 'foiled'], 'swoop')) {
            $s = $c->swoop;
            foreach (self::SWOOP as $k => [$lo, $hi]) {
                foreach (self::has($s, $k) ? ($k === 'every' && is_array($s->every) ? $s->every : [$s->{$k}]) : [] as $v) {
                    if ((!is_int($v) && !is_float($v)) || $v < $lo || $v > $hi || (in_array($k, ['energy', 'mood'], true) && !is_int($v))) {
                        $bad[] = "swoop's {$k} goes from {$lo} to {$hi}.";
                    }
                }
            }
            if (self::has($s, 'every') && (!is_array($s->every) || !array_is_list($s->every) || count($s->every) !== 2)) {
                $bad[] = 'swoop comes every [least, most] seconds.';
            }
            if (self::has($s, 'at') && (!is_string($s->at) || preg_match('/^creature_[0-9]{1,6}\z/', $s->at) !== 1)) {
                $bad[] = 'swoop goes at one of the street\'s creatures.';
            }
            if (self::has($s, 'hit') && (!is_string($s->hit) || $s->hit === '' || strlen($s->hit) > 24)) {
                $bad[] = 'swoop\'s hit is a clip\'s name.';
            }
            $clips($s, ['clip']);
            $bools($s, ['sitting']);
            foreach ([[$s, 'swoop'], ...(self::has($s, 'foiled') && $only($s->foiled, ['when', 'says', 'sound', 'lasts', 'breaks'], 'foiled') ? [[$s->foiled, 'foiled']] : [])] as [$o, $name]) {
                $lines($o, $name, 4);
                if (self::has($o, 'when') || $name === 'foiled') {
                    $flags($o->when ?? null, self::ROUTINE_CONDITION, "{$name}'s when");
                }
                if (self::has($o, 'sound') && !in_array($o->sound, self::CREATURE_SOUNDS, true)) {
                    $bad[] = "{$name}'s sound is one of the game's own.";
                }
            }
            if (self::has($s, 'sets')) {
                $flags($s->sets, self::ROUTINE_SETTING, 'swoop\'s sets');
            }
            // What it bounces off wears out (js/map-swoop.js): lasts knocks, then breaks.
            $f = self::isObj($s->foiled ?? null) ? $s->foiled : new \stdClass();
            if (self::has($f, 'lasts') && (!is_int($f->lasts) || $f->lasts < 1 || $f->lasts > 99)) {
                $bad[] = 'foiled\'s lasts goes from 1 to 99 knocks.';
            }
            if (self::has($f, 'breaks') && $only($f->breaks, ['says', 'sound', 'sets'], 'breaks')) {
                $lines($f->breaks, 'breaks', 4);
                if (self::has($f->breaks, 'sound') && !in_array($f->breaks->sound, self::CREATURE_SOUNDS, true)) {
                    $bad[] = "breaks's sound is one of the game's own.";
                }
                if (self::has($f->breaks, 'sets')) {
                    $flags($f->breaks->sets, self::ROUTINE_SETTING, 'breaks\'s sets');
                }
            }
        }
        if (self::has($c, 'long')) {
            $why = MapReal::problem('long', $c->long);
            if ($why === null) {
                foreach (get_object_vars($c->long->ways) as $name => $way) {
                    $why ??= preg_match(self::ROUTINE_FLAG, (string) $name) === 1 ? MapReal::problem('way', $way) : 'A way\'s name is a short lowercase word.';
                }
                $why ??= in_array(count(get_object_vars($c->long->ways)), range(1, 8), true) ? null : 'A long body has 1 to 8 ways.';
            }
            if ($why !== null) {
                $bad[] = $why;
            }
        }
        if (self::has($c, 'moods')) {
            if (!is_array($c->moods) || !array_is_list($c->moods) || count($c->moods) > self::ROUTINE_COUNTS['moods']) {
                $bad[] = 'A creature has at most ' . self::ROUTINE_COUNTS['moods'] . ' moods.';
            } else {
                foreach ($c->moods as $m) {
                    if (!$only($m, ['when', 'idle', 'walk', 'hello', 'refuse', 'says', 'about', 'still', 'way', 'skin'], 'A mood')) {
                        continue;
                    }
                    $flags($m->when ?? null, self::ROUTINE_CONDITION, 'A mood\'s when');
                    $clips($m, ['idle', 'walk', 'hello', 'refuse']);
                    $bools($m, ['still']);
                    foreach (['way', 'skin'] as $k) {
                        if (self::has($m, $k) && (!is_string($m->{$k}) || preg_match(self::ROUTINE_FLAG, $m->{$k}) !== 1)) {
                            $bad[] = "A mood's {$k} names one of its long body's.";
                        }
                    }
                    $lines($m, 'A mood', 8);
                    if (self::has($m, 'about')) {
                        $said[] = [$m->about, 'about'];
                    }
                }
            }
        }
        foreach (is_array($c->verbs ?? null) ? $c->verbs : [] as $v) {
            if (!$only($v, ['label', 'clip', 'says', 'wear', 'tip', 'needs', 'takes', 'why', 'refuse', 'hide', 'sets', 'gives', 'sound', 'once', 'after', 'cancel', 'open', ...array_keys(MapReal::verb())], 'A verb')) {
                continue;
            }
            foreach (['tip', 'why'] as $k) {
                if (self::has($v, $k)) {
                    $said[] = [$v->{$k}, $k];
                }
            }
            if (self::has($v, 'needs')) {
                $flags($v->needs, self::ROUTINE_CONDITION, 'needs');
            }
            if (self::has($v, 'sets')) {
                $flags($v->sets, self::ROUTINE_SETTING, 'sets');
            }
            foreach (array_keys(MapReal::verb()) as $k) {
                $why = self::has($v, $k) ? MapReal::verbProblem($k, $v->{$k}) : null;
                if ($why !== null) {
                    $bad[] = $why;
                }
            }
            if (self::has($v, 'open') && !in_array($v->open, self::ROUTINE_OPENS, true)) {
                $bad[] = 'open is journal, map or quests.';
            }
            if (self::has($v, 'hide') && !is_bool($v->hide) && $v->hide !== 'needs') {
                $bad[] = 'hide is true, false or "needs".';
            }
            $bools($v, ['once', 'cancel']);
            $sound($v);
            if (self::has($v, 'gives')) {
                $things($v->gives);
            }
            if (self::has($v, 'refuse') && $only($v->refuse, ['says', 'clip'], 'refuse')) {
                $clips($v->refuse, ['clip']);
                if (self::has($v->refuse, 'says')) {
                    $said[] = [$v->refuse->says, 'line'];
                }
            }
            $afters = $v->after ?? null;
            if (is_array($afters) && ($afters === [] || !array_is_list($afters) || count($afters) > self::ROUTINE_COUNTS['afters'])) {
                $bad[] = 'after is something later, or a list of up to ' . self::ROUTINE_COUNTS['afters'] . ' of them.';
                continue;
            }
            foreach (is_array($afters) ? $afters : (self::has($v, 'after') ? [$afters] : []) as $a) {
                if (!$only($a, ['secs', 'sets', 'clip', 'says', 'gives', 'sound'], 'after')) {
                    continue;
                }
                if (!self::has($a, 'secs')) {
                    $bad[] = 'after needs secs.';
                }
                $range($a, 'secs', 'secs', 'after\'s secs');
                $clips($a, ['clip']);
                $sound($a);
                if (self::has($a, 'sets')) {
                    $flags($a->sets, self::ROUTINE_SETTING, 'after\'s sets');
                }
                if (self::has($a, 'says')) {
                    $said[] = [$a->says, 'line'];
                }
                if (self::has($a, 'gives')) {
                    $things($a->gives);
                }
            }
        }
        return array_values(array_unique($bad));
    }

    /**
     * PURE: every picture a creature draws, its own and those of the things it hands over (the art checks read
     * this; $c may be a whole creature or a creature.set's set). @return list<mixed>
     */
    public static function creatureSprites(mixed $c): array
    {
        if (!$c instanceof \stdClass) {
            return [];
        }
        $out = property_exists($c, 'sprite') ? [$c->sprite] : [];
        if (($c->long ?? null) instanceof \stdClass) {
            foreach ([...(is_array($c->long->skins ?? null) ? $c->long->skins : []), $c->long->limbs ?? null] as $p) {
                if ($p instanceof \stdClass && property_exists($p, 'sprite')) {
                    $out[] = $p->sprite;
                }
            }
        }
        foreach (is_array($c->verbs ?? null) ? $c->verbs : [] as $v) {
            $later = $v->after ?? null;
            foreach ([$v, ...(is_array($later) ? $later : [$later])] as $from) {
                $out = [...$out, ...self::thingSprites($from->gives ?? null)];
            }
        }
        return $out;
    }

    /** The pictures of a thing, or a list of them. @return list<mixed> */
    private static function thingSprites(mixed $gives): array
    {
        $out = [];
        foreach (is_array($gives) ? $gives : [$gives] as $t) {
            if ($t instanceof \stdClass && ($t->pic ?? null) instanceof \stdClass) {
                $out[] = $t->pic->sprite ?? null;
            }
        }
        return $out;
    }

    /** A list of 1 to 10 conditions of a shape (ROUTINE_CONDITION or MAP_CONDITION). */
    private static function conditions(mixed $v, string $re = self::MAP_CONDITION): bool
    {
        return is_array($v) && array_is_list($v) && $v !== [] && count($v) <= self::ROUTINE_COUNTS['flags'] && count(array_filter($v, static fn (mixed $f): bool => is_string($f) && preg_match($re, $f) === 1)) === count($v);
    }

    private static function counts(mixed $n): bool
    {
        return is_int($n) && $n >= self::ROUTINE_RANGES['count'][0] && $n <= self::ROUTINE_RANGES['count'][1];
    }

    /** Whether words may be read by a visitor: this long, and kind (CREATURE_WORDS). */
    private static function kind(mixed $v, string $k): bool
    {
        return is_string($v) && trim($v) !== '' && mb_strlen($v) <= self::CREATURE_WORDS[$k] && preg_match('/[\x00-\x1f\x{2014}]|glitch/iu', $v) !== 1 && !WordFilter::has($v);
    }

    /** What is wrong with a creature's path (the game's js/map-creatures.js). @return list<string> */
    private static function pathProblems(\stdClass $move): array
    {
        [$lo, $hi] = self::CREATURE_POINTS;
        $points = $move->points ?? null;
        $ok = is_array($points) && array_is_list($points) && count($points) >= $lo && count($points) <= $hi;
        foreach ($ok ? $points : [] as $p) {
            $ok = $ok && is_array($p) && array_is_list($p) && (count($p) === 2 || count($p) === 3) && count(array_filter($p, self::finite(...))) === count($p) && ($p[2] ?? 0) >= 0 && ($p[2] ?? 0) <= self::CREATURE_WAIT;
        }
        $bad = $ok ? [] : ["A path has {$lo} to {$hi} points, each [x, y] or [x, y, seconds to wait]."];
        if (self::has($move, 'loop') && !in_array($move->loop, ['round', 'back', 'once'], true)) {
            $bad[] = 'A path goes round, back or once.';
        }
        if (self::has($move, 'speed') && (!self::finite($move->speed) || $move->speed < 2 || $move->speed > 600)) {
            $bad[] = 'A path\'s speed is 2 to 600.';
        }
        if (array_diff(array_keys(get_object_vars($move)), ['kind', 'points', 'loop', 'speed', 'clips', 'ease']) !== [] || (self::has($move, 'ease') && !is_bool($move->ease))) {
            $bad[] = 'A path has points, a speed, a loop, clips and ease (true or false).';
        }
        // One for each point: the clip it waits there in, and the clip it goes on in.
        $clips = $move->clips ?? [];
        $fine = is_array($clips) && array_is_list($clips) && count($clips) <= $hi;
        foreach ($fine ? $clips : [] as $c) {
            if ($c === null) {
                continue;
            }
            $fine = $fine && self::isObj($c) && array_diff(array_keys(get_object_vars($c)), ['wait', 'walk']) === [];
            foreach ($fine ? get_object_vars($c) : [] as $name) {
                $fine = $fine && is_string($name) && preg_match('/^[a-z][a-z0-9_]{0,23}$/D', $name) === 1;
            }
        }
        if (!$fine) {
            $bad[] = 'A path\'s clips are one for each point: { wait, walk }, each the name of a clip, or null.';
        }
        return $bad;
    }

    /** What is wrong with a street's gadgets (the game's js/map-gadgets.js). @return list<array{0: string, 1: string}> */
    private static function gadgetProblems(mixed $list, ?int $max): array
    {
        if ($list === null) {
            return [];
        }
        if (!is_array($list) || !array_is_list($list)) {
            return [['', 'gadgets is a list.']];
        }
        if ($max !== null && count($list) > $max) {
            return [['', "At most {$max} gadgets on a street."]];
        }
        $bad = [];
        foreach ($list as $j => $g) {
            if (!self::isObj($g) || !in_array($g->kind ?? null, self::GADGET_KINDS, true) || !self::finite($g->x ?? null) || !self::finite($g->y ?? null) || !self::finite($g->w ?? null)) {
                $bad[] = ["/{$j}", 'A gadget has a kind (pool, vent, mover, floor or stream), x, y and w.'];
                continue;
            }
            if (self::has($g, 'look') && !in_array($g->look, self::GADGET_LOOKS, true)) {
                $bad[] = ["/{$j}", 'A pool looks like lava, mud or water.'];
            }
            if (self::has($g, 'when') && !self::conditions($g->when)) {
                $bad[] = ["/{$j}", 'A gadget\'s when is a list of 1 to ' . self::ROUTINE_COUNTS['flags'] . ' conditions of the map\'s (map:, has: or quest:).'];
            }
            if (self::has($g, 'runs') && !self::conditions($g->runs)) {
                $bad[] = ["/{$j}", 'Scenery\'s runs is a list of 1 to ' . self::ROUTINE_COUNTS['flags'] . ' conditions of the map\'s (map:, has: or quest:).'];
            }
            foreach (['x2', 'y2', 'z'] as $k) {
                if (self::has($g, $k) && !self::finite($g->{$k})) {
                    $bad[] = ["/{$j}", "A gadget's {$k} is a number."];
                }
            }
            foreach (self::GADGET_RANGES as $k => [$lo, $hi]) {
                if (self::has($g, $k) && (!self::finite($g->{$k}) || $g->{$k} < $lo || $g->{$k} > $hi)) {
                    $bad[] = ["/{$j}", "A gadget's {$k} is {$lo} to {$hi}."];
                }
            }
            if (self::has($g, 'sprite') && (!is_string($g->sprite) || preg_match('/^[A-Za-z0-9_.-]{1,96}\z/', $g->sprite) !== 1)) {
                $bad[] = ["/{$j}", 'A gadget\'s sprite is the name of a picture.'];
            }
            if (self::has($g, 'pic') && (!self::isObj($g->pic) || !self::finite($g->pic->w ?? null) || !self::finite($g->pic->h ?? null) || !self::finite($g->pic->drop ?? 0))) {
                $bad[] = ["/{$j}", 'A gadget\'s pic is w, h and drop.'];
            }
            if (self::has($g, 'sheet') && !self::sheetOk($g->sheet)) {
                $bad[] = ["/{$j}", 'A sheet has cols and rows, or rects, and 1 to ' . self::CREATURE_FRAMES . ' frames.'];
            }
        }
        return $bad;
    }

    /** A deco's own seat (the game's js/deco-seats.js mapSeat). */
    private static function seat(mixed $s): bool
    {
        $in = static fn (string $k, float $lo, float $hi): bool => self::finite($s->{$k} ?? null) && $s->{$k} >= $lo && $s->{$k} <= $hi;
        return self::isObj($s) && array_diff(array_keys(get_object_vars($s)), ['kind', 'x', 'y', 'w', 'label']) === []
            && in_array($s->kind ?? null, ['chair', 'couch'], true) && $in('y', 0, 1) && $in('w', 0.05, 1) && (!self::has($s, 'x') || $in('x', -0.5, 0.5))
            && (!self::has($s, 'label') || (is_string($s->label) && mb_strlen($s->label) <= 24 && preg_match('/[<>`]/', $s->label) !== 1));
    }

    /** What is wrong with the later parts of an effect (the game's js/street-effects.js). @return list<string> */
    private static function effectProblems(\stdClass $e): array
    {
        $bad = [];
        foreach (self::EFFECT_NUMBERS as $k => [$lo, $hi]) {
            if (self::has($e, $k) && (!self::finite($e->{$k}) || $e->{$k} < $lo || $e->{$k} > $hi)) {
                $bad[] = "An effect's {$k} is {$lo} to {$hi}.";
            }
        }
        if (self::has($e, 'when') && !self::conditions($e->when)) {
            $bad[] = 'An effect\'s when is a list of 1 to ' . self::ROUTINE_COUNTS['flags'] . ' conditions of the map\'s (map:, has: or quest:).';
        }
        if (self::has($e, 'frame') && (!is_array($e->frame) || !array_is_list($e->frame) || count($e->frame) !== 4 || count(array_filter($e->frame, static fn (mixed $n): bool => self::finite($n) && $n >= 0)) !== 4)) {
            $bad[] = 'An effect\'s frame is [x, y, w, h].';
        }
        if (self::has($e, 'sprite') && (!is_string($e->sprite) || preg_match('/^[A-Za-z0-9_.-]{1,96}\z/', $e->sprite) !== 1)) {
            $bad[] = 'An effect\'s sprite is the name of a picture.';
        }
        return $bad;
    }

    private static function finite(mixed $v): bool
    {
        return (is_int($v) || is_float($v)) && is_finite((float) $v);
    }

    /** An even grid (cols, rows), or packed frames (rects of 4 to 6 numbers), as a creature's sheet. */
    private static function sheetOk(mixed $sheet): bool
    {
        if (!self::isObj($sheet)) {
            return false;
        }
        $rects = $sheet->rects ?? null;
        if ($rects === null) {
            return is_int($sheet->cols ?? null) && is_int($sheet->rows ?? null) && $sheet->cols > 0 && $sheet->rows > 0 && $sheet->cols * $sheet->rows <= self::CREATURE_FRAMES;
        }
        if (!is_array($rects) || $rects === [] || count($rects) > self::CREATURE_FRAMES || !self::finite($sheet->w ?? null) || !self::finite($sheet->h ?? null)) {
            return false;
        }
        foreach ($rects as $r) {
            if (!is_array($r) || count($r) < 4 || count($r) > 6 || count(array_filter($r, self::finite(...))) !== count($r)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The store's structural check before anything is kept: the shape the editor and the game
     * rely on, and the limits of spec section 12 (LIMITS), or a player's map's (PLAYER_LIMITS, with
     * $forkTsid the street of it that was forked from a shipped street and keeps forkDecos). A list
     * of {rule, path, message}; empty is good.
     *
     * @param array<string, int|null> $limits
     * @return list<array{rule: string, path: string, message: string}>
     */
    public static function check(mixed $zone, string $id, array $limits = self::LIMITS, ?string $forkTsid = null): array
    {
        $limit = static fn (string $k): ?int => $limits[$k] ?? null;
        $bad = [];
        $say = static function (string $path, string $message) use (&$bad): void {
            if (count($bad) < 20) {
                $bad[] = ['rule' => 'SCH-001', 'path' => $path, 'message' => $message];
            }
        };
        if (!self::isObj($zone)) {
            $say('', 'A zone is a JSON object.');
            return $bad;
        }
        if (($zone->format ?? null) !== 'groddle-zone/1') {
            $say('/format', 'The format is groddle-zone/1.');
        }
        if (($zone->id ?? null) !== $id) {
            $say('/id', "The zone's id is the draft's, {$id}.");
        }
        $title = $zone->title ?? null;
        if (!is_string($title) || $title === '' || mb_strlen($title) > 80) {
            $say('/title', 'A title of 1 to 80 characters.');
        }
        if (self::has($zone, 'proposal') && !self::proposal($zone->proposal)) {
            $say('/proposal', 'What it would take to bring the map to Ur: up to 4,000 letters, with no rude words.');
        }
        if (self::has($zone, 'hub') && (!self::isObj($zone->hub) || !is_string($zone->hub->id ?? null) || preg_match('/^[0-9]{1,4}$/', $zone->hub->id) !== 1 || !is_string($zone->hub->name ?? null))) {
            $say('/hub', 'A hub has an id (digits) and a name.');
        }
        if (!self::isObj($zone->assets ?? null)) {
            $say('/assets', 'assets is an object.');
        }
        if (self::isObj($zone->hub ?? null) && self::has($zone->hub, 'map')) {
            foreach (self::hubMapProblems($zone->hub->map, (int) $limit('streets')) as $why) {
                $say('/hub/map', $why);
            }
            foreach (self::rideProblems($zone->hub->map->rides ?? null, $zone->streets ?? null) as $why) {
                $say('/hub/map/rides', $why);
            }
        }
        foreach (MapReal::zoneProblems($zone) as [$at, $why]) {
            $say($at, $why);
        }
        $streets = $zone->streets ?? null;
        if (!is_array($streets) || !array_is_list($streets)) {
            $say('/streets', 'streets is a list.');
            return $bad;
        }
        if (count($streets) > $limit('streets')) {
            $say('/streets', 'At most ' . $limit('streets') . ' streets in a zone.');
        }
        $keys = $tsids = [];
        foreach ($streets as $n => $row) {
            $p = "/streets/{$n}";
            if (!self::isObj($row) || !is_string($row->key ?? null) || preg_match('/^[a-z][a-z0-9-]{0,31}$/', $row->key) !== 1) {
                $say("{$p}/key", 'A street key is lowercase letters, digits and hyphens.');
                continue;
            }
            if (isset($keys[$row->key])) {
                $say("{$p}/key", "Two streets share the key {$row->key}.");
            }
            $keys[$row->key] = true;
            $s = $row->street ?? null;
            if (!self::isObj($s)) {
                $say("{$p}/street", 'A street is an object.');
                continue;
            }
            $tsid = $s->tsid ?? null;
            if (!is_string($tsid) || preg_match('/^GZ[0-9A-Z]{13}$/', $tsid) !== 1) {
                $say("{$p}/street/tsid", 'A builder street tsid is GZ and 13 capitals or digits.');
            } elseif (isset($tsids[$tsid])) {
                $say("{$p}/street/tsid", "Two streets share the tsid {$tsid}.");
            } else {
                $tsids[$tsid] = true;
            }
            foreach (['events', 'eventBoxes', 'physics'] as $f) {
                if (self::has($s, $f)) {
                    $say("{$p}/street/{$f}", "Builder streets carry no {$f}.");
                }
            }
            $label = $s->label ?? null;
            if (!is_string($label) || $label === '' || mb_strlen($label) > 48) {
                $say("{$p}/street/label", 'A label of 1 to 48 characters.');
            }
            // A copy of one of the game's streets (its source names it, js/street-changes.js originalOf) keeps that street's size and scenery.
            $copy = is_string($s->source ?? null) && preg_match('/\(fork of [GL][0-9A-Z]{5,24}\)/', $s->source) === 1;
            [$maxW, $maxH] = $copy ? [$limit('forkW'), $limit('forkH')] : [$limit('boundsW'), $limit('boundsH')];
            $b = $s->bounds ?? null;
            if (!self::isObj($b) || !is_numeric($b->l ?? null) || !is_numeric($b->r ?? null) || !is_numeric($b->t ?? null) || !is_numeric($b->b ?? null)) {
                $say("{$p}/street/bounds", 'bounds has l, r, t and b.');
            } elseif ($b->r - $b->l > $maxW || $b->b - $b->t > $maxH || $b->r <= $b->l || $b->b <= $b->t) {
                $say("{$p}/street/bounds", 'A street is at most ' . number_format((int) $maxW) . ' by ' . number_format((int) $maxH) . '.');
            }
            $plats = $s->platforms ?? null;
            if (!is_array($plats) || $plats === []) {
                $say("{$p}/street/platforms", 'A street has at least one platform.');
            } elseif (count($plats) > $limit($copy ? 'forkPlatforms' : 'platforms')) {
                $say("{$p}/street/platforms", 'At most ' . $limit($copy ? 'forkPlatforms' : 'platforms') . ' platforms.');
            }
            $emitters = $s->emitters ?? null;
            if ($emitters !== null) {
                if (!is_array($emitters) || !array_is_list($emitters)) {
                    $say("{$p}/street/emitters", 'emitters is a list.');
                } elseif (count($emitters) > $limit('emitters')) {
                    $say("{$p}/street/emitters", 'At most ' . $limit('emitters') . ' effects on a street.');
                } else {
                    foreach ($emitters as $j => $e) {
                        if (!self::isObj($e) || !in_array($e->kind ?? null, self::EFFECT_KINDS, true) || !is_numeric($e->x ?? null) || !is_numeric($e->y ?? null)) {
                            $say("{$p}/street/emitters/{$j}", 'An effect has a kind (steam, lava, embers or fall), x and y.');
                            continue;
                        }
                        foreach (self::effectProblems($e) as $why) {
                            $say("{$p}/street/emitters/{$j}", $why);
                        }
                    }
                }
            }
            foreach (self::gadgetProblems($s->gadgets ?? null, $limit('gadgets')) as [$at, $why]) {
                $say("{$p}/street/gadgets{$at}", $why);
            }
            foreach (self::creatureProblems($s->creatures ?? null, $limit('creatures')) as [$at, $why]) {
                $say("{$p}/street/creatures{$at}", $why);
            }
            $why = self::has($s, 'shrine') ? MapReal::problem('shrine', $s->shrine) : null;
            if ($why !== null) {
                $say("{$p}/street/shrine", $why);
            }
            foreach (['ownLight', 'ownEnds'] as $k) {
                if (self::has($s, $k) && !is_bool($s->{$k})) {
                    $say("{$p}/street/{$k}", "{$k} is true or false.");
                }
            }
            $rumble = $s->rumble ?? null;
            if ($rumble !== null && (!self::isObj($rumble) || !is_array($rumble->every ?? null) || count($rumble->every) !== 2 || !is_numeric($rumble->duration ?? null) || !is_numeric($rumble->strength ?? null))) {
                $say("{$p}/street/rumble", 'A rumble has every [min, max], a duration and a strength.');
            } elseif ($rumble !== null && $limit('rumble') !== null && abs((float) $rumble->strength) > $limit('rumble')) {
                $say("{$p}/street/rumble", 'A rumble shakes at most ' . $limit('rumble') . ' px.');
            }
            foreach (is_array($s->signposts ?? null) ? $s->signposts : [] as $j => $post) {
                foreach (self::isObj($post) && is_array($post->connects ?? null) ? $post->connects : [] as $c) {
                    if (self::isObj($c) && ((self::has($c, 'when') && !self::conditions($c->when)) || (self::has($c, 'why') && !self::kind($c->why, 'armWhy')))) {
                        $say("{$p}/street/signposts/{$j}/connects", 'An arm opens when up to ' . self::ROUTINE_COUNTS['flags'] . ' conditions of the map\'s hold, and its why is 1 to ' . self::CREATURE_WORDS['armWhy'] . ' characters, with no rude words.');
                    }
                }
            }
            if ($limit('connects') !== null) {
                foreach (is_array($s->signposts ?? null) ? $s->signposts : [] as $j => $post) {
                    if (self::isObj($post) && is_array($post->connects ?? null) && count($post->connects) > $limit('connects')) {
                        $say("{$p}/street/signposts/{$j}/connects", 'At most ' . $limit('connects') . ' arms on a signpost.');
                    }
                }
            }
            $pop = $row->population ?? null;
            if (self::isObj($pop) && self::isObj($pop->counts ?? null) && $limit('population') !== null) {
                $all = 0;
                foreach (get_object_vars($pop->counts) as $cls => $n) {
                    $n = is_int($n) ? $n : 0;
                    $all += $n;
                    if ($n > $limit('populationPerClass')) {
                        $say("{$p}/population/counts/{$cls}", 'At most ' . $limit('populationPerClass') . " of a kind on a street ({$cls}).");
                    }
                }
                if ($all > $limit('population')) {
                    $say("{$p}/population/counts", 'At most ' . $limit('population') . ' animals, trees and rocks on a street.');
                }
                if (is_int($pop->quoins ?? null) && $pop->quoins > $limit('quoins')) {
                    $say("{$p}/population/quoins", 'At most ' . $limit('quoins') . ' quoins on a street.');
                }
            }
            $layers = $s->layers ?? null;
            if (!is_array($layers) || !array_is_list($layers) || $layers === []) {
                $say("{$p}/street/layers", 'A street has layers.');
                continue;
            }
            if (count($layers) > $limit($copy ? 'forkLayers' : 'layers')) {
                $say("{$p}/street/layers", 'At most ' . $limit($copy ? 'forkLayers' : 'layers') . ' layers.');
            }
            $middle = 0;
            $decos = 0;
            $layerIds = $decoIds = [];
            foreach ($layers as $i => $layer) {
                $lp = "{$p}/street/layers/{$i}";
                if (!self::isObj($layer) || !is_string($layer->id ?? null) || $layer->id === '' || !is_array($layer->decos ?? null) || !is_numeric($layer->z ?? null)) {
                    $say($lp, 'A layer has an id, a z and a list of decos.');
                    continue;
                }
                if (isset($layerIds[$layer->id])) {
                    $say("{$lp}/id", "Two layers share the id {$layer->id}.");
                }
                $layerIds[$layer->id] = true;
                $middle += $layer->id === 'middleground' ? 1 : 0;
                foreach ($layer->decos as $j => $d) {
                    $decos++;
                    if (!self::isObj($d) || !is_string($d->sprite ?? null) || !is_numeric($d->x ?? null) || !is_numeric($d->y ?? null)) {
                        $say("{$lp}/decos/{$j}", 'A deco has a sprite, x and y.');
                        continue;
                    }
                    if (is_string($d->id ?? null)) {
                        if (isset($decoIds[$d->id])) {
                            $say("{$lp}/decos/{$j}/id", "Two decos share the id {$d->id}.");
                        }
                        $decoIds[$d->id] = true;
                    }
                    if (self::has($d, 'seat') && !self::seat($d->seat)) {
                        $say("{$lp}/decos/{$j}/seat", 'A seat is a chair or a couch: kind, y (0 to 1, how high), w (0.05 to 1, how wide), x (-0.5 to 0.5) and a label of up to 24 letters.');
                    }
                }
            }
            if ($middle !== 1) {
                $say("{$p}/street/layers", 'A street has exactly one middleground layer.');
            }
            $maxDecos = (int) ($copy || ($forkTsid !== null && $tsid === $forkTsid) ? $limit('forkDecos') : $limit('decos'));
            if ($decos > $maxDecos) {
                $say("{$p}/street/layers", 'At most ' . number_format($maxDecos) . ' decos on a street.');
            }
        }
        return $bad;
    }
}
