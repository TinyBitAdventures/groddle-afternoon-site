<?php

declare(strict_types=1);

namespace Groddle\Minn;

/**
 * GET groddle/v1/maps/guide (PlayerMaps' header): what an AI agent building a player's map needs in
 * one answer, the community maps' cousin of the level builder's guide (the game's
 * tools/builder/guide.mjs, which the builder worker serves; there is no worker on the live host,
 * so this one is drawn here, in PHP, from the same files the game ships):
 *
 * - limits, rates and the allowlist: BuilderOps::PLAYER_LIMITS, PlayerMaps and MapKeys' constants,
 *   PlayerMaps::OP_REFUSED (the same numbers the routes enforce);
 * - the shipped streets' bands: assets/content/style-profiles.json's default profile, in the shape
 *   the builder's guide prints (layerRoles: z [median, min, max], widthOfStreet, decoW, decoH,
 *   densityPer1000px and filter bands [p10, median, p90]);
 * - the templates: the editor's own list (js/builder/templates.js TEMPLATES), read from the built
 *   game so the guide names what the maker offers.
 *
 * Every part reads from the static root ($root, StaticRoot::dir); a file that is missing leaves its
 * part empty rather than failing the guide.
 */
final class MapsGuide
{
    public const FORMAT = 'groddle-maps-guide/1';
    public const README = '/maps/agents.md';
    public const DECO_CATALOG = '/assets/content/deco-catalog.json';
    public const DECO_ART = '/assets/decos/groddle/<name>.webp';
    public const PROFILES = 'assets/content/style-profiles.json';
    public const TEMPLATES = 'js/builder/templates.js';
    /** The layer roles, in the editor's order (js/builder/layer-role.js LAYER_ROLES). */
    public const ROLES = ['sky', 'bg', 'middleground', 'middleplus', 'foreground'];
    /** The ops BuilderOps::apply names; the geometry kinds' add/remove/set follow (BuilderOps::GEOMETRY). */
    public const NAMED_OPS = ['zone.set', 'hub.set', 'asset.set', 'street.add', 'street.remove', 'street.set', 'editor.set', 'layer.set', 'deco.add', 'deco.remove', 'deco.set', 'deco.move'];
    public const LATER_OPS = ['connect.add', 'connect.remove', 'connect.set', 'population.set', 'hubmap.set', 'wardrobe.set', 'item.set', 'item.remove', 'badge.set', 'badge.remove', 'station.set', 'station.remove', 'recipe.set', 'recipe.remove', 'quest.set', 'quest.remove', 'shop.set', 'shop.remove', 'buff.set', 'buff.remove', 'journal.set', 'edit.add', 'edit.remove'];
    /** Ops a player's map never takes, with PlayerMaps::OP_REFUSED's key. */
    public const REFUSED_OPS = ['hub.set' => 'hub', 'edit.add' => 'edit', 'edit.remove' => 'edit'];
    /** Ops the allowlist looks inside (PlayerMaps::allow), and what it checks. */
    public const CHECKED_OPS = [
        'asset.set' => 'library art (origin tinyspeck-cc0) or your own upload into this map (gz_u<you>_..., origin player)',
        'deco.add' => 'the sprite is library art or your own upload into this map',
        'deco.set' => 'the sprite is library art or your own upload into this map',
        'creature.add' => 'its picture, and those of things it hands over, are library art or your own uploads into this map; its words are kind',
        'creature.set' => 'its picture, and those of things it hands over, are library art or your own uploads into this map; its words are kind',
        'emitter.add' => 'its picture, if it has one, is library art or your own upload into this map',
        'emitter.set' => 'its picture, if it has one, is library art or your own upload into this map',
        'journal.set' => 'a kind name of at most 24 characters',
        'item.set' => 'its picture is library art or your own upload into this map; its words are kind; 48 a map',
        'badge.set' => 'its picture is library art or your own upload into this map; its words are kind; 16 a map',
        'station.set' => 'its picture, if it has one, is library art or your own upload into this map; 6 a map',
        'recipe.set' => '1 to 4 kinds of item in, one kind out; 32 a map',
        'quest.set' => 'its words are kind; 16 a map',
        'shop.set' => 'sells at most 16 kinds of item; 6 a map',
        'buff.set' => 'its picture, if it has one, is library art or your own upload into this map; its words are kind; 8 a map',
        'gadget.add' => 'its picture, if it has one, is library art or your own upload into this map',
        'gadget.set' => 'its picture, if it has one, is library art or your own upload into this map',
        'street.add' => 'hubId is the map\'s hub; its decos, creatures, gadgets and effects use allowed art; its signposts lead only to the map\'s own streets',
        'street.set' => 'hubId stays the map\'s hub',
        'signpost.add' => 'its connects lead only to the map\'s own streets',
        'connect.add' => 'it leads only to one of the map\'s own streets',
        'connect.set' => 'tsid stays one of the map\'s own streets',
        'hubmap.set' => 'its lines are the map\'s own streets, its bg your own upload, no exits',
        'wardrobe.set' => 'an outfit drawing (clothing-maker/claude.md) of at most 60 KB with a kind name, twelve a map',
        'zone.set' => 'a title of 1 to 48 characters, no rude words, no "glitch", no em dash',
    ];

    /** @return list<string> every op name, in the builder's order */
    public static function ops(): array
    {
        $out = self::NAMED_OPS;
        foreach (array_keys(BuilderOps::GEOMETRY) as $kind) {
            foreach (['add', 'remove', 'set'] as $verb) {
                $out[] = $kind . '.' . $verb;
            }
        }
        return [...$out, ...self::LATER_OPS];
    }

    /**
     * PURE: the editor's templates from js/builder/templates.js's text: [{id, name, words, profile,
     * height, roles}], in its order; [] when the text has none.
     *
     * @return list<array{id: string, name: string, words: string, profile: string, height: int, roles: list<string>}>
     */
    public static function templates(string $js): array
    {
        $start = strpos($js, 'export const TEMPLATES');
        if ($start === false) {
            return [];
        }
        $end = strpos($js, ']);', $start);
        $block = substr($js, $start, $end === false ? null : $end - $start);
        $q = "'((?:[^'\\\\]|\\\\.)*)'";
        $out = [];
        preg_match_all("/\\{\\s*id:\\s*{$q},\\s*name:\\s*{$q},\\s*words:\\s*{$q},\\s*profile:\\s*{$q},\\s*height:\\s*(\\d+),[^}]*?roles:\\s*Object\\.freeze\\(\\[([^\\]]*)\\]\\)/", $block, $m, PREG_SET_ORDER);
        foreach ($m as $t) {
            preg_match_all("/'([a-z0-9_]+)'/", $t[6], $roles);
            $out[] = [
                'id' => stripcslashes($t[1]),
                'name' => stripcslashes($t[2]),
                'words' => stripcslashes($t[3]),
                'profile' => stripcslashes($t[4]),
                'height' => (int) $t[5],
                'roles' => $roles[1],
            ];
        }
        return $out;
    }

    /**
     * PURE: the shipped streets' bands from style-profiles.json's decoded text (its default
     * profile), as the builder's guide gives them; null when the file has no default profile.
     *
     * @param array<string, mixed>|null $profiles
     * @return array{size: mixed, flipped: mixed, rotated: mixed, layerRoles: array<string, array<string, mixed>>}|null
     */
    public static function bands(?array $profiles): ?array
    {
        $world = $profiles['profiles']['default'] ?? null;
        if (!is_array($world)) {
            return null;
        }
        $roles = [];
        foreach (self::ROLES as $r) {
            $b = is_array($world['roles'][$r] ?? null) ? $world['roles'][$r] : [];
            $filters = [];
            foreach (is_array($b['filters'] ?? null) ? $b['filters'] : [] as $k => $v) {
                $filters[$k] = is_array($v) ? ($v['band'] ?? null) : null;
            }
            $roles[$r] = ['z' => $b['z'] ?? null, 'widthOfStreet' => $b['w'] ?? null, 'decoW' => $b['decoW'] ?? null, 'decoH' => $b['decoH'] ?? null, 'densityPer1000px' => $b['density'] ?? null, 'filters' => (object) $filters];
        }
        return ['size' => $world['size'] ?? null, 'flipped' => $world['flipped'] ?? null, 'rotated' => $world['rotated'] ?? null, 'layerRoles' => $roles];
    }

    /**
     * The guide, from the static root's files.
     *
     * @return array<string, mixed>
     */
    public static function guide(string $root): array
    {
        $profilesText = @file_get_contents($root . '/' . self::PROFILES);
        $profiles = is_string($profilesText) ? json_decode($profilesText, true) : null;
        $bands = self::bands(is_array($profiles) ? $profiles : null);
        $templatesText = @file_get_contents($root . '/' . self::TEMPLATES);
        $limits = BuilderOps::PLAYER_LIMITS;
        $ops = [];
        foreach (self::ops() as $op) {
            $row = ['op' => $op, 'allowed' => !isset(self::REFUSED_OPS[$op])];
            if (isset(self::REFUSED_OPS[$op])) {
                $row['why'] = PlayerMaps::OP_REFUSED[self::REFUSED_OPS[$op]];
            } elseif (isset(self::CHECKED_OPS[$op])) {
                $row['checked'] = self::CHECKED_OPS[$op];
            }
            $ops[] = $row;
        }
        return [
            'format' => self::FORMAT,
            'readme' => self::README,
            'read' => 'Bands are [p10, median, p90] over the shipped streets; a z band is [median, min, max]. They are advice, never a block. The limits and the allowlist are checked on every write.',
            'auth' => [
                'header' => 'Authorization: Bearer gmk_<16 hex>_<43 characters>',
                'or' => 'X-Groddle-Map-Key: <the same key>',
                'make' => MapsPages::PATH . ' (Agent access): one key a player, shown once, never expiring; revoke it there any time',
                'never' => 'A key cannot share or unshare a map, or make or revoke keys.',
            ],
            'routes' => self::routes(),
            'limits' => $limits,
            'maxDrafts' => PlayerMaps::MAX_DRAFTS,
            'hubId' => PlayerMaps::HUB_ID,
            'rates' => [
                'writesPerMinute' => $limits['writesPerMinute'],
                'artPerMinute' => PlayerMaps::ART_PER_MINUTE,
                'artPerHourByKey' => MapKeys::ART_PER_HOUR,
                'readsPerMinuteByKey' => MapKeys::READS_PER_MINUTE,
                'over' => '429 maps_rate {retryAfter} with Retry-After',
            ],
            'art' => [
                'dedicateCC0' => 'Send "dedicateCC0": true with every upload: ' . PlayerMaps::CC0_TICK,
                'licence' => 'CC0-1.0',
                'name' => 'lowercase words joined by _ (mossy_stump); kept as gz_u<your user id>_<name>',
                'files' => 'file2 (the 2x picture, PNG or WebP, base64) and file3 (the 3x, optional)',
                'maxBody' => PlayerMaps::MAX_ART_BODY,
                'maxBytes' => BuilderIntake::MAX_BYTES,
                'maxSide' => BuilderIntake::MAX_SIDE,
                'minSide' => BuilderIntake::MIN_SIDE,
                'roles' => BuilderIntake::ROLES,
                'pieces' => $limits['artPieces'],
                'mb' => $limits['artMB'],
                'place' => 'the upload answers op: send it through ops (If-Match) to put the art in the map, then name it as a deco\'s sprite',
            ],
            'templates' => is_string($templatesText) ? self::templates($templatesText) : [],
            'ops' => $ops,
            // The map's own items, badges, recipes, shops and quests (MapReal): how many, how long, how much.
            'own' => ['limits' => MapReal::LIMITS, 'words' => MapReal::WORDS, 'ranges' => MapReal::RANGES, 'giants' => MapReal::GIANTS, 'counts' => array_keys(MapReal::COUNTS)],
            'refused' => PlayerMaps::OP_REFUSED,
            'street' => [
                'size' => $bands['size'] ?? null,
                'max' => ['w' => $limits['boundsW'], 'h' => $limits['boundsH']],
                'tsid' => 'GZ + 13 capitals or digits',
                'hubId' => PlayerMaps::HUB_ID,
            ],
            'layerRoles' => $bands['layerRoles'] ?? (object) [],
            'flipped' => $bands['flipped'] ?? null,
            'rotated' => $bands['rotated'] ?? null,
            'decoCatalog' => self::DECO_CATALOG,
            'decoArt' => self::DECO_ART,
            'validate' => 'POST maps/drafts/{id}/validate answers 501 maps_validate_local with the context the game repo\'s validator needs; run it locally (see the readme).',
        ];
    }

    /** Every route a key reaches, as [method, path, what]. @return list<array{0: string, 1: string, 2: string}> */
    public static function routes(): array
    {
        $b = '/wp-json/groddle/v1/maps';
        return [
            ['GET', "{$b}/me", 'who you are here: allowed, your maps, the limits, the key'],
            ['GET', "{$b}/guide", 'this guide'],
            ['GET', "{$b}/drafts", 'your maps'],
            ['POST', "{$b}/drafts", 'a new map {title, fork?: <shipped street tsid>}'],
            ['GET', "{$b}/drafts/{id}", 'a map (the zone); ETag is its rev'],
            ['POST', "{$b}/drafts/{id}/ops", 'change a map {ops, note?} with If-Match: "<rev>"'],
            ['POST', "{$b}/drafts/{id}/archive", 'archive a map'],
            ['GET', "{$b}/drafts/{id}/art", 'your art in a map, and its quota'],
            ['POST', "{$b}/drafts/{id}/art", 'upload a piece {name, file2, file3?, dedicateCC0: true, tool?, prompt?, role?}'],
            ['POST', "{$b}/drafts/{id}/validate", 'the context for the local validator (501 maps_validate_local)'],
            ['GET', "{$b}/drafts/{id}/play", 'the play bundle'],
            ['GET', "{$b}/shared", 'maps the testers share'],
        ];
    }
}
