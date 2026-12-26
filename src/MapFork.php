<?php

declare(strict_types=1);

namespace Groddle\Minn;

/**
 * A shipped street copied into a player's map (community maps phase A, Austin's ruling: players may
 * start a map from any shipped street; it is CC0). The game's public/js/builder/zone.js forkStreet
 * does the same for the admin editor; this is its server half, so the copy a player gets is made
 * from the game's own files and never sent by the client:
 *
 * - the street's file from the build (assets/streets/index.json names it), its fields as they are
 *   but those a builder street never carries (FORK_DROPS);
 * - a new GZ tsid, the map's title as its label, the players' hub (PlayerMaps::HUB_ID, named after
 *   the map) and a sky when it had none;
 * - no signposts: every arm of a shipped street leads out of the map, which a player's map may not
 *   do, and a post with no arm is not drawn (js/zone-streets.js withoutZoneConnects drops it too);
 *   the field stays as an empty list, because the zone schema requires it (the validator's SCH-001);
 * - every deco numbered d_1..d_n in layer order, its library art's provenance from
 *   assets/content/deco-catalog.json (DECO_TWINS for the few that name another), and its stats;
 * - its population from assets/content/street-ecology.json, kept to the schema's classes.
 */
final class MapFork
{
    /** zone.js FORK_DROPS. */
    public const DROPS = ['events', 'eventBoxes', 'physics', 'reconstructed', 'why', 'template', 'ownLight', 'subway', 'enchantedForest', 'starJinglers', 'glowOrbs', 'soilArt', 'walls', 'internalLabel', 'swf_file', 'signposts'];
    /** zone.js DEFAULT_GRADIENT. */
    public const GRADIENT = ['top' => '87A8C9', 'bottom' => 'FFE7A0'];
    /** zone.js POPULATION_CLASSES. */
    public const POPULATION_CLASSES = ['street_spirit', 'trant_fruit', 'trant_bean', 'trant_bubble', 'trant_egg', 'trant_gas', 'trant_spice', 'wood_tree', 'paper_tree', 'rock_metal_1', 'rock_beryl_1', 'rock_dullite_1', 'rock_sparkly_1', 'dirt_pile', 'dust_trap', 'peat_1', 'mortar_barnacle', 'jellisac', 'ice_knob', 'npc_piggy', 'npc_chicken', 'npc_butterfly', 'npc_salmon', 'npc_firefly', 'npc_sloth', 'garden', 'npc_fire_dragon'];
    /** js/street-render.js DECO_TWINS. */
    public const TWINS = [
        'grass_texture3' => 'grass_texture_3',
        'house_back_medium_05' => 'house_back_medium05',
        'ladder_tile_center_00_basicWood' => 'groddle_ladder_tile_center_00_basicWood',
        'ladder_tile_cap_1_basicWood' => 'groddle_ladder_tile_cap_1_basicWood',
        'signpost_asset_elevator_noBG' => 'signpost_asset_elevator',
        'rook_hall_placeholder_painting' => 'rook_hall_placeholder_painting_frame',
    ];
    private const TSID_CHARS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /** The shipped street's index row ({label, file, hubId, hubName, ...}), or null; an `unlisted` street (the Testers' Lab's own) is not copied. @return array<string, mixed>|null */
    public static function indexRow(string $root, string $tsid): ?array
    {
        if (preg_match('/^[A-Z][A-Z0-9]{8,15}$/', $tsid) !== 1) {
            return null;
        }
        $index = self::json($root . '/assets/streets/index.json', true);
        $row = is_array($index) ? ($index['streets'][$tsid] ?? null) : null;
        return is_array($row) && ($row['unlisted'] ?? false) !== true && is_string($row['file'] ?? null) && preg_match('#^assets/streets/[A-Za-z0-9_-]+\.json$#', $row['file']) === 1 ? $row : null;
    }

    /** A new builder street tsid: GZ and 13 capitals or digits (zone.js newTsid). */
    public static function tsid(): string
    {
        $out = 'GZ';
        foreach (str_split(random_bytes(13)) as $b) {
            $out .= self::TSID_CHARS[ord($b) % 36];
        }
        return $out;
    }

    /** A street key from a label (zone.js streetKeyFrom with nothing taken). */
    public static function key(string $label): string
    {
        $plain = class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($label, \Normalizer::FORM_KD) : $label;
        $base = strtolower((string) preg_replace('/[^\x00-\x7F]+/', '', $plain));
        $base = (string) preg_replace('/[^a-z0-9]+/', '-', $base);
        $base = (string) preg_replace('/^[^a-z]+/', '', $base);
        $base = rtrim(substr(rtrim($base, '-'), 0, 28), '-');
        return $base === '' ? 'street' : $base;
    }

    /**
     * The fork: {draftStreet, assets, basedOn}, or null when the build has no such street.
     *
     * @return array{draftStreet: \stdClass, assets: \stdClass, basedOn: array{tsid: string, name: string, street: string}}|null
     */
    public static function fork(string $root, string $from, string $zoneId, string $title, string $hubId): ?array
    {
        $row = self::indexRow($root, $from);
        $street = $row === null ? null : self::json($root . '/' . $row['file'], false);
        if (!$street instanceof \stdClass) {
            return null;
        }
        foreach (self::DROPS as $f) {
            unset($street->{$f});
        }
        $street->signposts = [];
        $tsid = self::tsid();
        $label = mb_substr($title, 0, 48);
        $street->source = "groddle-builder {$zoneId} (fork of {$from})";
        $street->tsid = $tsid;
        $street->label = $label;
        $street->hubId = $hubId;
        $street->hubName = $label;
        if (!($street->gradient ?? null) instanceof \stdClass) {
            $street->gradient = (object) self::GRADIENT;
        }
        $catalog = self::catalog($root);
        $assets = new \stdClass();
        $n = 0;
        $decos = 0;
        foreach (is_array($street->layers ?? null) ? $street->layers : [] as $layer) {
            if (!$layer instanceof \stdClass || !is_array($layer->decos ?? null)) {
                continue;
            }
            $list = [];
            foreach ($layer->decos as $deco) {
                if (!$deco instanceof \stdClass) {
                    continue;
                }
                $n++;
                $copy = new \stdClass();
                $copy->id = "d_{$n}";
                foreach (get_object_vars($deco) as $k => $v) {
                    if ($k !== 'id') {
                        $copy->{$k} = $v;
                    }
                }
                $list[] = $copy;
                $sprite = is_string($copy->sprite ?? null) ? $copy->sprite : '';
                $art = isset($catalog[$sprite]) ? $sprite : (self::TWINS[$sprite] ?? '');
                if ($art !== '' && isset($catalog[$art]) && !property_exists($assets, $sprite)) {
                    $assets->{$sprite} = (object) ['origin' => 'tinyspeck-cc0', 'licence' => 'CC0-1.0', 'source' => $catalog[$art]];
                }
            }
            $layer->decos = $list;
            $decos += count($list);
        }
        $stats = ['platformCount' => count(is_array($street->platforms ?? null) ? $street->platforms : []), 'layerCount' => count(is_array($street->layers ?? null) ? $street->layers : []), 'decoCount' => $decos, 'signpostCount' => 0];
        foreach (['doors' => 'doorCount', 'ladders' => 'ladderCount', 'barriers' => 'barrierCount'] as $list => $count) {
            if (is_array($street->{$list} ?? null)) {
                $stats[$count] = count($street->{$list});
            }
        }
        $street->stats = (object) $stats;
        $draft = (object) ['key' => self::key($label), 'street' => $street];
        $population = self::population($root, $from);
        if ($population !== null) {
            $draft->population = $population;
        }
        return ['draftStreet' => $draft, 'assets' => $assets, 'basedOn' => ['tsid' => $from, 'name' => (string) ($row['label'] ?? $from), 'street' => $tsid]];
    }

    /** zone.js populationFrom over the street's ecology row, or null. */
    private static function population(string $root, string $tsid): ?\stdClass
    {
        $eco = self::json($root . '/assets/content/street-ecology.json', true);
        $streets = is_array($eco) && is_array($eco['streets'] ?? null) ? $eco['streets'] : [];
        $row = $streets[$tsid] ?? $streets['G' . substr($tsid, 1)] ?? $streets['L' . substr($tsid, 1)] ?? null;
        if (!is_array($row)) {
            return null;
        }
        $counts = new \stdClass();
        foreach (is_array($row['counts'] ?? null) ? $row['counts'] : [] as $cls => $n) {
            if (in_array($cls, self::POPULATION_CLASSES, true) && is_int($n) && $n > 0) {
                $counts->{$cls} = min(12, $n);
            }
        }
        // Within a player's map's population (BuilderOps::PLAYER_LIMITS): the first classes keep theirs.
        $room = (int) BuilderOps::PLAYER_LIMITS['population'];
        foreach (get_object_vars($counts) as $cls => $n) {
            $keep = min($n, $room);
            $room -= $keep;
            if ($keep > 0) {
                $counts->{$cls} = $keep;
            } else {
                unset($counts->{$cls});
            }
        }
        $out = (object) ['counts' => $counts];
        if (is_int($row['quoins'] ?? null)) {
            $out->quoins = max(0, min((int) BuilderOps::PLAYER_LIMITS['quoins'], $row['quoins']));
        }
        foreach (['interior', 'exact'] as $k) {
            if (is_bool($row[$k] ?? null)) {
                $out->{$k} = $row[$k];
            }
        }
        if (is_string($row['giantId'] ?? null)) {
            $out->giantId = $row['giantId'];
        }
        return $out;
    }

    /** The deco library: name => source. @return array<string, string> */
    private static function catalog(string $root): array
    {
        $out = [];
        $c = self::json($root . '/assets/content/deco-catalog.json', true);
        foreach (is_array($c) && is_array($c['decos'] ?? null) ? $c['decos'] : [] as $row) {
            if (is_array($row) && is_string($row['name'] ?? null) && is_string($row['source'] ?? null)) {
                $out[$row['name']] = $row['source'];
            }
        }
        return $out;
    }

    private static function json(string $path, bool $assoc): mixed
    {
        if (!is_file($path)) {
            return null;
        }
        try {
            return json_decode((string) file_get_contents($path), $assoc, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }
}
