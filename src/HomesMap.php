<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;

/**
 * Every home in multiplayer at a glance, for the Homes page (HomesPages, /homes/; Austin 2026-11-29:
 * "a visual map overlay showing all of the people's mini houses or apartments ... property
 * boundaries and apartment/floor capacity. Will give visitors some sense of how full the game is.
 * Also useful for me to see when new apartments or streets should be opened up.").
 *
 * The places come from the game's own street JSON, as Quarter's lots do: every street in the street
 * index whose label is "<quarter>, <n> block" or "<tower>, floor <n>" and whose file has
 * `quarter.lots` is a Quarter block or an apartment floor (style "apartment"; the game's
 * js/quarter.js quarterStreet and apartmentQuarter). Nothing here names one, so a new block, quarter
 * or reopened tower shows up with the build that adds it. A tower floor in the index without
 * `quarter.lots` is a tower not reopened yet (js/tower-floors.js TOWERS): listed for the
 * administrators as the next ones that could open.
 *
 * The claims are Quarter's table (groddle_quarter_lots: one home per player across lots and
 * apartments), read in one query (claims()) and folded here (build(), pure). Nothing new is stored
 * about anyone: the answer is kept for KEEP seconds in the option groddle_homes_map, holding only
 * what the public page shows (counts, and each lot's name and house only where its owner
 * shows the name) and the claims per day.
 *
 * Privacy (Quarter #807's own opt-ins, nothing else):
 * - a Quarter lot shows its owner's name only when they leave "show my name" on (show_name, on by
 *   default in the game, as the lot's sign) and their character is public (a Players page: level
 *   Profiles::LISTED_LEVEL up, not retired, not suspended; the name links there), and its lot name
 *   (lot_name, word-filtered when set) unless the owner is suspended; otherwise "Claimed";
 * - a Quarter lot shows its owner's own house (Austin 2026-12-03: "match their real thumbnails, like
 *   shown in my places popup. The generic house icon should only be used for folks that want to hide
 *   their name"), the house the game draws on their lot (Quarter::block: Neighbours::homeHouse and
 *   homeStyle of their save, HouseArt), only where the lot shows their name: a hidden or unshown
 *   name draws the lot's own house, so a house never points to someone the page doesn't name, and so
 *   does an owner whose house style is the lot's own house (home_house, Austin 2026-12-05: one house
 *   style on the home street and the lot alike);
 * - an apartment (Austin 2026-12-01: "show player names on the apartments and make them clickable
 *   for ones that allow it. If a player hides their name, it should be unlisted on the website")
 *   shows its owner's name by the same rule as a lot, from the apartment's own show_name (the name
 *   plaque on its door, #854, POST quarter/look with "kind":"apartment"): a public character with
 *   the plaque on is named and linked to their Players page; one who hides it, or has no public
 *   page, is a taken door with no name and no link. An apartment has no house or lot name.
 * - a model home (own-a-model-home, quarter.kind "model") is an area of kind `model`: the lot's own house as its street
 *   JSON draws it, never its owner's, with the owner's name by the same rule (its own show_name) and no lot name.
 * - a treehouse (Quarter kind treehouse, a Doon Way Treehouses block, quarter.style "treehouse"; ours,
 *   Austin 2026-12-06) shows its owner's name by the same rule, from the treehouse's own show_name
 *   (POST quarter/look with "kind":"treehouse"), apart from the house's and the apartment's; a hidden
 *   one is a held lot with no name and no link. A treehouse has no house or lot name, and a lot nobody
 *   holds is just a lot: never "for sale" or a price, since which ones are for sale is the realtime
 *   server's daily listing (the Gazette tells it), not every lot nobody holds.
 * Never an email, a login, an IP or a user id.
 *
 * A floor kept for something new (Austin 2026-12-12: Sabudana Drama Towers' floor 1, a coffee shop to come; its street
 * JSON's quarter.soon, Quarter::soonOf) is a part marked `soon`: its doors are still listed (their numbers, and a
 * claim where one is held), but none is for sale, so its doors count in no claimed or total, the part's, its area's
 * or the totals on top.
 */
final readonly class HomesMap
{
    public const OPTION = 'groddle_homes_map';

    /** Seconds a snapshot is kept before the next request counts again. */
    public const KEEP = 60;

    /** Ours: the share (percent) at which an area is marked as filling up for the administrators. */
    public const FULL_AT = 80;

    /** The claims-per-day window. */
    public const DAYS = 30;

    /** The pace window for "time to open more?". */
    public const PACE_DAYS = 7;

    /** Free homes left below which an area is called out whatever its share. */
    public const FEW_LEFT = 2;

    /** Days of homes left at the current pace below which it is time to open more. */
    public const SOON_DAYS = 14;

    /** Street labels a Quarter block or a tower floor carries in the street index. */
    public const PLACE_LABEL = '/^(.+), (?:(\d{1,4}) block|floor (\d{1,2}))$/';

    /** Sprites a lot may name (its street JSON's door art, assets/decos/groddle/). */
    public const SPRITE = '/^[a-z0-9_]{1,64}$/';

    /** The format of the snapshot kept in the option; a change drops older snapshots (2: each lot's price; 3: an apartment's name; 4: a lot's house; 5: lotHouse for the old look; 6: treehouses; 7: a treehouse's price; 8: a treehouse's picked style; 9: a part kept for something new, `soon`; 10: single-street Bottletree apartments; 11: model homes, a home with no price it can be sold at; 12: a Bottletree building's rooms and way in; 13: where a treehouse hangs on its street). */
    public const FORMAT = 13;

    /** Street px between two doors of a Bottletree building from which they are in rooms of their own (its doors stand 200 to 250 apart). */
    public const ROOM_GAP = 500;

    /**
     * Austin 2027-01-01 ("design the treehouse section to match their actual layout"): each treehouse's art as the game
     * draws it (js/treehouse.js TREEHOUSE_STYLES, js/treehouse-quarter.js HANG_ART and GROUND_ART; held equal by the game's
     * tests/homes-treehouse-streets.test.js): its width and height in street px, its door's middle across it, its sill from
     * its top (a Ground one's: its foot), and its trunk's middle across it (null: it stands on its own roots).
     */
    public const TREE_ART = [
        'door_asset_treehouse_01' => [314, 290, 0.32, 0.88, 0.93],
        'door_asset_treehouse_02' => [322, 381, 0.35, 0.66, 0.93],
        'door_asset_treehouse_03' => [314, 324, 0.33, 0.92, 0.93],
        'door_asset_treehouse_04' => [314, 291, 0.57, 0.90, 0.06],
        'door_asset_treehouse_05' => [314, 382, 0.60, 0.96, 0.06],
        'door_asset_treehouse_06' => [314, 340, 0.52, 0.90, 0.06],
        'door_asset_treehouse_07' => [429, 348, 0.43, 1.0, null],
        'door_asset_treehouse_08' => [429, 342, 0.40, 1.0, null],
        'door_asset_treehouse_09' => [428, 373, 0.40, 1.0, null],
    ];

    /** What the picture of a low treehouse block shows: the bottom of its street, this many times as wide as high (the game's loading strips, 1680 x 320). */
    public const STRIP_RATIO = 5.25;

    /** What an area is called by the kind of home it sells. */
    public const AREA_KINDS = [Quarter::KIND_MODEL => 'model', Quarter::KIND_LOT => 'quarter', Quarter::KIND_TREEHOUSE => 'treehouse', Quarter::KIND_APARTMENT => 'tower'];

    /** What a block of model homes says beside its number, by the end of its layout's name (Quarter::layoutOf: "alakol-large"). */
    public const SIZES = ['large' => 'Large homes', 'medium' => 'Medium homes', 'small' => 'Small homes'];

    /**
     * Austin's local site only (2026-12-26): a folder with an index.json and street files of its own (the game's
     * tools/build-rebuilt-rooms.mjs --waiting=<dir>) whose homes the Homes page shows beside the real ones, marked not open
     * yet (withPreview). Read here and nowhere else, never kept in the snapshot, and nothing can be claimed from it:
     * Quarter reads the game's own streets.
     */
    public const PREVIEW_OPTION = 'groddle_homes_preview_dir';

    public function __construct(private Seams $minn, private StaticRoot $root)
    {
    }

    /**
     * The snapshot, from the option while younger than KEEP, else counted again (the places read
     * again only when the street index changed).
     *
     * @return array<string, mixed>
     */
    public function snapshot(int $now): array
    {
        $site = $this->minn->site;
        $kept = json_decode((string) ($site->option(self::OPTION) ?? ''), true);
        $key = $this->indexKey();
        if (is_array($kept) && ($kept['format'] ?? 0) === self::FORMAT && ($kept['key'] ?? '') === $key && is_int($kept['at'] ?? null) && $kept['at'] > $now - self::KEEP && $kept['at'] <= $now) {
            return $kept;
        }
        $places = is_array($kept) && ($kept['format'] ?? 0) === self::FORMAT && ($kept['key'] ?? '') === $key && is_array($kept['places'] ?? null) ? $kept['places'] : $this->readPlaces();
        $snap = self::build($places, $this->claims(), $now) + ['format' => self::FORMAT, 'key' => $key, 'places' => $places];
        $site->setOption(self::OPTION, (string) json_encode($snap, JSON_UNESCAPED_SLASHES), 'off');
        return $snap;
    }

    /**
     * Lane homecard: the places alone (no claims counted), for a player's page (PlayerHomes): the kept
     * snapshot's when it is for this street index, else read again (snapshot() keeps them).
     *
     * @return array{areas: list<array<string, mixed>>, unopened: list<array{name: string, floors: int}>}
     */
    public function places(): array
    {
        $kept = json_decode((string) ($this->minn->site->option(self::OPTION) ?? ''), true);
        if (is_array($kept) && ($kept['format'] ?? 0) === self::FORMAT && ($kept['key'] ?? '') === $this->indexKey() && is_array($kept['places'] ?? null)) {
            return $kept['places'];
        }
        return $this->readPlaces();
    }

    /**
     * Every claimed home, one row each, with what the page may show of its owner: the one query, and
     * for a Quarter lot that shows its owner's name and house (shown()) the house from their save
     * (Quarter::block's reading: Neighbours::homeHouse and homeStyle).
     *
     * @return list<array<string, mixed>>
     */
    public function claims(): array
    {
        $db = $this->minn->db;
        // Levels live beside each save; fill any saved before the column (as the Players page does).
        MultiplayerSave::fillLevels($db);
        $q = $db->table(Quarter::TABLE);
        $c = $db->table(Characters::TABLE);
        $s = $db->table(MultiplayerSave::TABLE);
        $l = $db->table(Logins::TABLE);
        $barred = AdminConsole::bannedSql($db, 'q.user_id');
        $rows = $db->rows(
            "SELECT q.street, q.lot, q.kind, q.room, q.user_id, q.claimed_at, q.home_house, q.show_name, q.lot_name, q.tree_style, c.name, {$barred} AS barred,"
            . ' (s.level >= ' . Profiles::LISTED_LEVEL . " AND l.retired_at IS NULL AND NOT {$barred}) AS listed"
            . " FROM {$q} q LEFT JOIN {$c} c ON c.user_id = q.user_id LEFT JOIN {$s} s ON s.user_id = q.user_id LEFT JOIN {$l} l ON l.user_id = q.user_id"
            . ' ORDER BY q.street, q.lot LIMIT ' . Quarter::ROWS_MAX
        );
        $slugs = [];
        foreach ($rows as $r) {
            if ((int) ($r['listed'] ?? 0) === 1 && (int) ($r['show_name'] ?? 0) === 1) {
                // The profile link for a shown name (the id itself never leaves this method).
                $slugs = Profiles::slugs($db);
                break;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $house = null;
            $style = 'meadow';
            if ((int) ($r['listed'] ?? 0) === 1 && (int) ($r['show_name'] ?? 0) === 1 && (int) ($r['home_house'] ?? 0) !== 1 && (string) ($r['name'] ?? '') !== '' && (string) ($r['kind'] ?? Quarter::KIND_LOT) === Quarter::KIND_LOT) {
                $room = (int) ($r['room'] ?? 0);
                $state = Neighbours::storedState($db, (int) $r['user_id']);
                $house = Neighbours::homeHouse($state, $room);
                $style = Neighbours::homeStyle($state, $room);
            }
            $out[] = [
                'street' => (string) $r['street'],
                'lot' => (int) $r['lot'],
                'claimed_at' => (string) $r['claimed_at'],
                'home_house' => (int) ($r['home_house'] ?? 0),
                'show_name' => (int) ($r['show_name'] ?? 1),
                'lot_name' => (string) ($r['lot_name'] ?? ''),
                'name' => (string) ($r['name'] ?? ''),
                'listed' => (int) ($r['listed'] ?? 0),
                'barred' => (int) ($r['barred'] ?? 0),
                'slug' => $slugs[(int) $r['user_id']] ?? '',
                'house' => $house,
                'style' => $style,
                'tree_style' => Quarter::picked((string) ($r['kind'] ?? Quarter::KIND_LOT), $r['tree_style'] ?? ''),
            ];
        }
        return $out;
    }

    /** The street index's size and time, so the places are read again only after a build changes it. */
    private function indexKey(): string
    {
        $file = $this->root->dir . '/assets/streets/index.json';
        return is_file($file) ? filesize($file) . '-' . filemtime($file) : '';
    }

    /** @return array{areas: list<array<string, mixed>>, unopened: list<array{name: string, floors: int}>} */
    private function readPlaces(): array
    {
        return self::placesAt($this->root->dir, self::isLocalSite($this->minn));
    }

    /**
     * The homes the built game at $dir has (its street index and street JSON), as placesFrom reads them; also for
     * one-time scripts with no page (bin/apartment-soon-move.php). $waiting: with the streets that wait to open
     * (Quarter::waits), for the development site only.
     *
     * @return array{areas: list<array<string, mixed>>, unopened: list<array{name: string, floors: int}>}
     */
    public static function placesAt(string $dir, bool $waiting = false): array
    {
        $index = json_decode((string) @file_get_contents($dir . '/assets/streets/index.json'), true);
        $load = static function (string $file) use ($dir): mixed {
            if (preg_match('#^assets/streets/[A-Z0-9]{8,20}\.json$#', $file) !== 1 || !is_file($dir . '/' . $file)) {
                return null;
            }
            return json_decode((string) file_get_contents($dir . '/' . $file), true);
        };
        return self::placesFrom(is_array($index['streets'] ?? null) ? $index['streets'] : [], $load, $waiting);
    }

    // —— Rules (pure: tests run them through php -r) ——

    /**
     * The Quarter's blocks and the reopened towers' floors from the street index (tsid => row with
     * label and file) and a loader of street files; towers with floors but no lots are `unopened`. A street that waits to
     * open is left out unless $waiting.
     *
     * @param array<string, mixed> $index
     * @param callable(string): mixed $load
     * @return array{areas: list<array<string, mixed>>, unopened: list<array{name: string, floors: int}>}
     */
    public static function placesFrom(array $index, callable $load, bool $waiting = false): array
    {
        $areas = [];
        $closed = [];
        foreach ($index as $tsid => $row) {
            $label = is_array($row) ? ($row['label'] ?? null) : null;
            if (!is_string($tsid) || preg_match('/^G[A-Z0-9]{12,14}$/', $tsid) !== 1 || !is_string($label)) {
                continue;
            }
            $matched = preg_match(self::PLACE_LABEL, $label, $m) === 1;
            if (!$matched && !str_starts_with($tsid, 'GQ')) {
                continue;
            }
            $tower = $matched && ($m[3] ?? '') !== '';
            $street = is_string($row['file'] ?? null) ? $load($row['file']) : null;
            if (!$waiting && Quarter::waits($street)) {
                continue;
            }
            $q = is_array($street) && is_array($street['quarter'] ?? null) ? $street['quarter'] : null;
            $kind = Quarter::kindOf($street);
            if ($q !== null && $kind === null) {
                continue; // a kind of home this site does not know is not shown as another
            }
            $lots = [];
            foreach (is_array($q['lots'] ?? null) ? $q['lots'] : [] as $spot) {
                $lot = is_array($spot) ? ($spot['lot'] ?? null) : null;
                if (!is_int($lot) || $lot < 100 || $lot > 9999) {
                    continue;
                }
                $sprite = is_string($spot['sprite'] ?? null) && preg_match(self::SPRITE, $spot['sprite']) === 1 ? $spot['sprite'] : '';
                // What it costs, as Quarter charges it (the street JSON's price, Quarter::priceOf). A treehouse too
                // since every one nobody holds is for sale (Austin 2026-12-07: no daily limit).
                $lots[] = ['lot' => $lot, 'x' => is_numeric($spot['x'] ?? null) ? (int) $spot['x'] : 0, 'sprite' => $sprite, 'price' => Quarter::priceOf($street, $lot) ?? 0];
            }
            if ($lots === []) {
                if ($tower) {
                    $closed[$m[1]] = max($closed[$m[1]] ?? 0, (int) $m[3]);
                }
                continue;
            }
            $apartment = $kind === Quarter::KIND_APARTMENT;
            $single = $apartment && ($q['single'] ?? false) === true;
            if (!$matched && !$single) {
                continue;
            }
            $name = is_string($q['label'] ?? null) && $q['label'] !== '' ? $q['label'] : ($matched ? $m[1] : $label);
            $id = self::slug($name);
            $areas[$id] ??= ['id' => $id, 'kind' => self::AREA_KINDS[$kind], 'name' => $name, 'parts' => []] + ($single ? ['single' => true] : []);
            if ($single) {
                // Single-street Bottletree apartment building (e.g. Froughtful Villa Apartments): group pods by floor digit.
                $byFloor = [];
                foreach ($lots as $spot) {
                    $fl = max(1, intdiv((int) $spot['lot'], 100));
                    $byFloor[$fl][] = $spot;
                }
                ksort($byFloor);
                $way = self::wayIn($street, $q['lots']);
                foreach ($byFloor as $fl => $flLots) {
                    usort($flLots, static fn (array $a, array $b): int => [$a['x'], $a['lot']] <=> [$b['x'], $b['lot']]);
                    // Which room each door is in, left to right: the hollows of the trunk as the building has them.
                    $room = 0;
                    foreach ($flLots as $i => $spot) {
                        $room += $i > 0 && $spot['x'] - $flLots[$i - 1]['x'] > self::ROOM_GAP ? 1 : 0;
                        $flLots[$i]['room'] = $room;
                    }
                    $areas[$id]['parts'][] = [
                        'street' => $tsid,
                        // A street of Bottletrees is numbered as a quarter's blocks are (1108: the 1100 block).
                        'label' => ($q['outdoors'] ?? false) === true ? $fl . '00 block' : 'Floor ' . $fl,
                        'order' => $fl,
                        'lots' => $flLots,
                    ] + ($way !== null && $way['floor'] === $fl ? ['way' => ['sprite' => $way['sprite'], 'to' => $way['to']]] : []) + (Quarter::soonOf($street) ? ['soon' => true] : []);
                }
                continue;
            }
            $scene = $kind === Quarter::KIND_TREEHOUSE ? self::treeScene($street) : null;
            foreach ($lots as $i => $spot) {
                if (isset($scene['at'][$spot['lot']])) {
                    $lots[$i]['at'] = $scene['at'][$spot['lot']];
                }
            }
            unset($scene['at']);
            usort($lots, static fn (array $a, array $b): int => [$a['x'], $a['lot']] <=> [$b['x'], $b['lot']]);
            $size = $kind === Quarter::KIND_MODEL ? (self::SIZES[substr((string) strrchr('-' . Quarter::layoutOf($street), '-'), 1)] ?? null) : null;
            $y = is_int($q['block']['y'] ?? null) ? $q['block']['y'] : 1;
            $x = is_int($q['block']['x'] ?? null) ? $q['block']['x'] : 1;
            $areas[$id]['parts'][] = [
                'street' => $tsid,
                'label' => $apartment ? 'Floor ' . ($m[3] !== '' ? (int) $m[3] : $y) : $m[2] . ' block',
                'order' => $apartment ? ($m[3] !== '' ? (int) $m[3] : $y) : $x * 100 + $y, // as the block is numbered: 1100, 1200, 2100
                'lots' => $lots,
            ] + (Quarter::soonOf($street) ? ['soon' => true] : []) + ($size !== null ? ['size' => $size] : []) + ($scene !== null ? ['scene' => $scene] : []);
        }
        foreach ($areas as &$area) {
            usort($area['parts'], static fn (array $a, array $b): int => [$a['order'], $a['street']] <=> [$b['order'], $b['street']]);
        }
        unset($area);
        // The model homes first (few and dear, Austin 2026-12-26), then the quarters, the treehouses and the towers, each by name.
        $rank = array_flip(array_values(self::AREA_KINDS));
        uasort($areas, static fn (array $a, array $b): int => [$rank[$a['kind']], $a['name']] <=> [$rank[$b['kind']], $b['name']]);
        $unopened = [];
        foreach ($closed as $name => $floors) {
            if (!isset($areas[self::slug($name)])) {
                $unopened[] = ['name' => $name, 'floors' => $floors];
            }
        }
        usort($unopened, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);
        return ['areas' => array_values($areas), 'unopened' => $unopened];
    }

    /**
     * PURE: a treehouse block's street as the page draws it: the game's picture of it (`pic`), what that shows in street px
     * (`w` by `h`, from the street's bottom up), its sky's two colours, and each lot's door (`at`: [x from the left, y from
     * the bottom (a Ground house's: its foot's), its trunk's side, its trunk's x where it hangs from a climbing tree]), or null for a street without them.
     *
     * @return array{pic: string, w: int, h: int, sky: array{string, string}, tall: bool, at: array<int, array{int, int, string, int|null}>}|null
     */
    public static function treeScene(mixed $street): ?array
    {
        $b = is_array($street) ? ($street['bounds'] ?? null) : null;
        $rows = is_array($street) ? ($street['treehouses']['lots'] ?? null) : null;
        $tsid = is_array($street) ? ($street['tsid'] ?? '') : '';
        if (!is_array($b) || !is_array($rows) || !is_string($tsid) || preg_match('/^G[A-Z0-9]{12,14}$/', $tsid) !== 1 || !is_numeric($b['l'] ?? null) || !is_numeric($b['r'] ?? null) || !is_numeric($b['t'] ?? null) || !is_numeric($b['b'] ?? null)) {
            return null;
        }
        $w = (int) $b['r'] - (int) $b['l'];
        $tall = ($street['treehouses']['layout'] ?? '') === 'tall';
        $h = $tall ? (int) $b['b'] - (int) $b['t'] : (int) round($w / self::STRIP_RATIO);
        if ($w <= 0 || $h <= 0) {
            return null;
        }
        $at = [];
        foreach ($rows as $l) {
            if (!is_int($l['lot'] ?? null) || !is_numeric($l['door']['x'] ?? null) || !is_numeric($l['door']['y'] ?? null)) {
                return null;
            }
            $side = in_array($l['trunkSide'] ?? null, ['left', 'right'], true) ? $l['trunkSide'] : '';
            // A Ground house goes by its own foot: how deep its roots stand differs by lot, where the floor slopes.
            $foot = $side === '' && is_numeric($l['y'] ?? null) ? (int) $l['y'] : (int) $l['door']['y'];
            $at[$l['lot']] = [(int) $l['door']['x'] - (int) $b['l'], (int) $b['b'] - $foot, $side, $tall && is_numeric($l['trunkX'] ?? null) ? (int) $l['trunkX'] - (int) $b['l'] : null];
        }
        $sky = [];
        foreach (['top', 'bottom'] as $k) {
            $c = $street['gradient'][$k] ?? '';
            $sky[] = is_string($c) && preg_match('/^[0-9a-fA-F]{6}$/', $c) === 1 ? strtolower($c) : '8ec8e8';
        }
        return ['pic' => $tall ? "assets/street-pictures/{$tsid}.webp" : "assets/loading-strips/{$tsid}.webp", 'w' => $w, 'h' => $h, 'sky' => $sky, 'tall' => $tall, 'at' => $at];
    }

    /**
     * PURE: where a treehouse stands on its block's picture, in hundredths of it: [left, bottom, width, mirrored], and how far
     * down its art its board hangs. Its door
     * is where the lot's is, its sill over the porch; a look whose art hangs the other way is mirrored, as its tree stands
     * where it stands (the game mirrors it on a tall block, and moves the pine on a low one).
     *
     * @param array{int, int, string, int|null} $at @return array{float, float, float, bool, int}|null
     */
    public static function treeBox(array $scene, array $at, string $sprite): ?array
    {
        $art = self::TREE_ART[$sprite] ?? null;
        if ($art === null) {
            return null;
        }
        [$w, $h, $door, $sill, $trunk] = $art;
        [$x, $y, $side, $trunkX] = $at;
        $flip = $trunk !== null && $side !== '' && ($trunk > 0.5 ? 'right' : 'left') !== $side;
        $across = static fn (float $f): float => ($flip ? 1 - $f : $f) * $w;
        // A climbing tree's trunk meets the house's own trunk piece 26 px in from its middle (js/treehouse-quarter.js tallHouseAt).
        $left = $trunkX !== null && $trunk !== null ? $trunkX + ($side === 'right' ? -26 : 26) - $across($trunk) : $x - $across($door);
        // The sill 14 px over the door's foot on the porch (PORCH_DOOR_FOOT).
        $bottom = $trunk === null ? $y : $y + 14 - (1 - $sill) * $h;
        $pc = static fn (float $v, int $of): float => round($v / $of * 100, 2);
        // The Plank Roof's art is empty under its floor. A Ground house near the picture's bottom (Tii Street's low end) keeps its board at its roots.
        $foot = $sprite === 'door_asset_treehouse_02' ? 76 : ($trunk === null && !$scene['tall'] && $bottom / $scene['h'] < 0.2 ? 68 : 100);
        return [$pc($left, $scene['w']), $pc($bottom, $scene['h']), $pc($w, $scene['w']), $flip, $foot];
    }

    /**
     * A Bottletree building's way in: its door to the street outside, on the floor whose apartments' doors it stands
     * nearest (by height), with that street's name; null with none. @param array<string, mixed> $street @param list<mixed> $spots
     *
     * @return array{floor: int, sprite: string, to: string}|null
     */
    private static function wayIn(array $street, array $spots): ?array
    {
        foreach (is_array($street['doors'] ?? null) ? $street['doors'] : [] as $door) {
            $to = is_array($door) && is_array($door['connect'] ?? null) ? ($door['connect']['label'] ?? null) : null;
            if (!is_string($to) || $to === '' || !is_numeric($door['y'] ?? null) || preg_match(self::SPRITE, (string) ($door['sprite'] ?? '')) !== 1) {
                continue;
            }
            $near = null;
            foreach ($spots as $spot) {
                if (is_array($spot) && is_int($spot['lot'] ?? null) && is_numeric($spot['y'] ?? null) && ($near === null || abs($spot['y'] - $door['y']) < $near[0])) {
                    $near = [abs($spot['y'] - $door['y']), max(1, intdiv($spot['lot'], 100))];
                }
            }
            return $near === null ? null : ['floor' => $near[1], 'sprite' => $door['sprite'], 'to' => $to];
        }
        return null;
    }

    /**
     * The snapshot from the places and the claim rows (claims()): each area and part with its counts,
     * each lot with what the page shows of its claim (null: for sale; a treehouse's: nobody holds it), the claims of the last DAYS
     * days, day by day, and the totals.
     *
     * @param array{areas: list<array<string, mixed>>, unopened?: list<array>} $places
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    public static function build(array $places, array $rows, int $now): array
    {
        $byLot = [];
        foreach ($rows as $r) {
            $byLot[$r['street'] . ':' . $r['lot']] = $r;
        }
        $today = gmdate('Y-m-d', $now);
        $days = [];
        for ($i = self::DAYS - 1; $i >= 0; $i--) {
            $days[gmdate('Y-m-d', $now - $i * 86400)] = 0;
        }
        $paceFrom = gmdate('Y-m-d', $now - (self::PACE_DAYS - 1) * 86400);
        $areas = [];
        $totals = array_fill_keys(self::AREA_KINDS, [0, 0]);
        foreach ($places['areas'] ?? [] as $area) {
            $a = ['id' => $area['id'], 'kind' => $area['kind'], 'name' => $area['name'], 'claimed' => 0, 'total' => 0, 'recent' => 0, 'week' => 0, 'parts' => []] + (($area['single'] ?? false) === true ? ['single' => true] : []);
            foreach ($area['parts'] as $part) {
                // Kept for something new: listed, nothing for sale, counted nowhere (the class note).
                $soon = ($part['soon'] ?? false) === true;
                $p = ['street' => $part['street'], 'label' => $part['label'], 'claimed' => 0, 'total' => 0, 'lots' => []] + ($soon ? ['soon' => true] : []) + (isset($part['size']) ? ['size' => $part['size']] : []) + (isset($part['way']) ? ['way' => $part['way']] : []) + (isset($part['scene']) ? ['scene' => $part['scene']] : []);
                foreach ($part['lots'] as $spot) {
                    $r = $byLot[$part['street'] . ':' . $spot['lot']] ?? null;
                    $p['total'] += $soon ? 0 : 1;
                    $claim = null;
                    if ($r !== null) {
                        $p['claimed'] += $soon ? 0 : 1;
                        $day = substr((string) $r['claimed_at'], 0, 10);
                        if (isset($days[$day])) {
                            $days[$day]++;
                            $a['recent']++;
                            if ($day >= $paceFrom && $day <= $today) {
                                $a['week']++;
                            }
                        }
                        $claim = $area['kind'] === 'quarter' ? self::shown($r) : self::door($r);
                    }
                    // Lane treestyle: a held treehouse or snow home shows the look its owner picked (the lot's own with none).
                    $sprite = $r !== null ? Quarter::pickedSprite((string) array_search($area['kind'], self::AREA_KINDS, true), (string) ($r['tree_style'] ?? '')) : '';
                    $p['lots'][] = ['lot' => $spot['lot'], 'sprite' => $sprite !== '' ? $sprite : $spot['sprite'], 'price' => (int) ($spot['price'] ?? 0), 'claim' => $claim] + (isset($spot['room']) ? ['room' => $spot['room']] : []) + (isset($spot['at']) ? ['at' => $spot['at']] : []);
                }
                $a['claimed'] += $p['claimed'];
                $a['total'] += $p['total'];
                $a['parts'][] = $p;
            }
            $totals[$area['kind']][0] += $a['claimed'];
            $totals[$area['kind']][1] += $a['total'];
            $areas[] = $a;
        }
        return [
            'at' => $now,
            'areas' => $areas,
            'lots' => ['claimed' => $totals['quarter'][0], 'total' => $totals['quarter'][1]],
            'apartments' => ['claimed' => $totals['tower'][0], 'total' => $totals['tower'][1]],
            'treehouses' => ['claimed' => $totals['treehouse'][0], 'total' => $totals['treehouse'][1]],
        ] + ($totals['model'][1] > 0 ? ['models' => ['claimed' => $totals['model'][0], 'total' => $totals['model'][1]]] : []) + [
            'days' => $days,
            'unopened' => array_values($places['unopened'] ?? []),
        ];
    }

    /**
     * PREVIEW_OPTION's homes added to a snapshot, for the page asked for at $host: only the areas of streets the game does
     * not have, every home for sale, each area marked `waiting`. The snapshot as it is without the option, and wherever
     * the site or the host is not a local one.
     *
     * @param array<string, mixed> $snap
     * @return array<string, mixed>
     */
    public function withPreview(array $snap, string $host): array
    {
        $dir = (string) ($this->minn->site->option(self::PREVIEW_OPTION) ?? '');
        if ($dir === '' || !self::isLocal($host) || !self::isLocalSite($this->minn) || !is_file($dir . '/index.json')) {
            return $snap;
        }
        $read = static fn (string $file): array => (array) json_decode((string) @file_get_contents($file), true);
        $new = array_diff_key((array) ($read($dir . '/index.json')['streets'] ?? []), (array) ($read($this->root->dir . '/assets/streets/index.json')['streets'] ?? []));
        $places = self::placesFrom($new, static fn (string $file): ?array => preg_match('#^assets/streets/([A-Z0-9]{8,20}\.json)$#', $file, $m) === 1 ? $read($dir . '/' . $m[1]) : null, true);
        return self::merged($snap, self::build($places, [], (int) $snap['at']));
    }

    /** Whether this site is one on this machine or Austin's own network, by its own address: what a street that waits to open is shown on. */
    public static function isLocalSite(Seams $minn): bool
    {
        return self::isLocal((string) parse_url((string) ($minn->site->option('home') ?? ''), PHP_URL_HOST));
    }

    /** PURE: a host name (its port left off) of a site on this machine or Austin's own network. */
    public static function isLocal(string $host): bool
    {
        return preg_match('/^[a-z0-9.-]+\.(?:localhost|ts\.net)(?::\d+)?$/iD', $host) === 1;
    }

    /** PURE: a snapshot with the areas of one that waits put in their order, `waiting`, and its homes counted in. */
    public static function merged(array $snap, array $waiting): array
    {
        if ($waiting['areas'] === []) {
            return $snap;
        }
        foreach (['lots', 'apartments', 'treehouses', 'models'] as $k) {
            if (isset($waiting[$k])) {
                $snap[$k] = ['claimed' => (int) ($snap[$k]['claimed'] ?? 0), 'total' => (int) ($snap[$k]['total'] ?? 0) + (int) $waiting[$k]['total']];
            }
        }
        $areas = [...array_map(static fn (array $a): array => $a + ['waiting' => true], $waiting['areas']), ...$snap['areas']];
        $rank = array_flip(array_values(self::AREA_KINDS));
        usort($areas, static fn (array $a, array $b): int => $rank[$a['kind']] <=> $rank[$b['kind']]); // stable: each kind's stay by name
        return ['areas' => $areas] + $snap;
    }

    /**
     * What a Quarter lot shows of its claim: a name, house and lot name only as its owner chose (see the
     * class note). `lotHouse` true: the owner's house style is the lot's own house (home_house). `house`
     * is their own Glitch house (HouseArt::normalize) only with the name shown and no lotHouse; null
     * draws the lot's own house.
     *
     * @param array<string, mixed> $r a claims() row
     * @return array{lotHouse: bool, name: string, slug: string, lotName: string, house: array<string, mixed>|null}
     */
    public static function shown(array $r): array
    {
        $public = (int) ($r['show_name'] ?? 0) === 1 && (int) ($r['listed'] ?? 0) === 1 && (int) ($r['barred'] ?? 0) === 0 && ($r['name'] ?? '') !== '';
        $lotHouse = (int) ($r['home_house'] ?? 0) === 1;
        return [
            'lotHouse' => $lotHouse,
            'house' => $public && !$lotHouse ? HouseArt::normalize($r['house'] ?? null, is_string($r['style'] ?? null) ? $r['style'] : 'meadow') : null,
            'name' => $public ? (string) $r['name'] : '',
            'slug' => $public ? (string) ($r['slug'] ?? '') : '',
            'lotName' => (int) ($r['barred'] ?? 0) === 0 ? Quarter::cleanLotName((string) ($r['lot_name'] ?? '')) : '',
        ];
    }

    /**
     * What an apartment door (or a treehouse, 2026-12-06, or a model home) shows of its claim: its owner's name and Players page by
     * the lot's rule (shown(), from its own show_name), never a house or a lot name (it has neither).
     *
     * @param array<string, mixed> $r a claims() row
     * @return array{lotHouse: bool, name: string, slug: string, lotName: string}
     */
    public static function door(array $r): array
    {
        $shown = self::shown($r);
        return ['lotHouse' => false, 'name' => $shown['name'], 'slug' => $shown['slug'], 'lotName' => '', 'house' => null];
    }

    /** A whole share in percent (0 for an empty area). */
    public static function percent(int $claimed, int $total): int
    {
        return $total > 0 ? (int) round(100 * $claimed / $total) : 0;
    }

    /**
     * The administrators' "time to open more?" for one area of build(): whether to mark it and the
     * note, from its share, the homes left and the pace (claims a week over PACE_DAYS, else over DAYS).
     *
     * @param array<string, mixed> $area
     * @return array{hot: bool, text: string}
     */
    public static function advice(array $area): array
    {
        $total = (int) $area['total'];
        $free = $total - (int) $area['claimed'];
        $pct = self::percent((int) $area['claimed'], $total);
        [$what, $more] = match ($area['kind']) {
            'tower' => [['apartment', 'apartments'], 'reopen another tower'],
            'treehouse' => [['treehouse', 'treehouses'], 'open another treehouse block'],
            'model' => [['estate', 'estates'], 'open another street of estates'],
            default => [['lot', 'lots'], 'open another block or street'],
        };
        if (($area['waiting'] ?? false) === true) {
            return ['hot' => false, 'text' => HomesPages::WAITING . '.'];
        }
        if ($total === 0) {
            return ['hot' => false, 'text' => 'No homes here.'];
        }
        if ($free <= 0) {
            return ['hot' => true, 'text' => 'Full. Time to open more: ' . $more . '.'];
        }
        $perDay = (int) $area['week'] > 0 ? (int) $area['week'] / self::PACE_DAYS : (int) $area['recent'] / self::DAYS;
        $left = $free . ' ' . ($free === 1 ? $what[0] : $what[1]) . ' left';
        if ($perDay <= 0) {
            return $pct >= self::FULL_AT || $free <= self::FEW_LEFT
                ? ['hot' => true, 'text' => "{$pct}% full, {$left}, but none claimed in the last " . self::DAYS . ' days. Not urgent yet.']
                : ['hot' => false, 'text' => "{$left}. None claimed in the last " . self::DAYS . ' days: no need to open more yet.'];
        }
        $daysLeft = (int) ceil($free / $perDay);
        $pace = self::pace($perDay);
        $soon = $pct >= self::FULL_AT || $free <= self::FEW_LEFT || $daysLeft <= self::SOON_DAYS;
        return $soon
            ? ['hot' => true, 'text' => "Time to open more: {$left}, about {$daysLeft} " . ($daysLeft === 1 ? 'day' : 'days') . " at {$pace}. Plan to {$more}."]
            : ['hot' => false, 'text' => "Not yet: {$left}, about {$daysLeft} days at {$pace}."];
    }

    /** "3 claims a week" from claims a day. */
    public static function pace(float $perDay): string
    {
        $week = round($perDay * 7, 1);
        $n = $week === floor($week) ? (string) (int) $week : (string) $week;
        return $n . ($week === 1.0 ? ' claim' : ' claims') . ' a week';
    }

    /** An area's id for the page's anchors: its name in lower case, words joined by hyphens. */
    public static function slug(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    }
}
