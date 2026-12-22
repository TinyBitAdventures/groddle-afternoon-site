<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\RestError;

/**
 * Versions of a community map (Austin 2026-12-22: "It would be great if we can continue to see the
 * current created map as v1 next to a finely retuned and reworked v2. With ways for users to try out
 * any version they'd like"). Ours: Glitch had no player maps.
 *
 * A map with none behaves as it always did: players get the maker's draft as it stands. Once its maker
 * keeps one, players only ever get kept versions, and the draft is the maker's own until the next is
 * kept. A version is the draft's zone as it stood, whole (gzip, as BuilderStore's revisions), numbered
 * 1, 2, 3 ... in the order kept (n), and called by a name its maker may choose: "1", "2", "2.1" (Austin
 * 2026-12-22, "let's start fresh with a v2.1"), the next whole number when left blank. Players see and
 * link to the name; it is never used again (drafts.version_names), so a link to v1 is always that v1
 * or nothing. A row kept before versions had names is called by its n.
 *
 * - One of them is the main one, what Play opens: the newest, unless its maker pinned another
 *   (drafts.main_version; null is "always the newest").
 * - At most MAX kept at once. The last one cannot be removed (players would be back on the draft):
 *   keep another first, or stop sharing the map.
 * - The map's address, votes, plays, sharing and entrance are the map's, whatever version is main.
 * - Its art: a piece is one picture under one name for good (BuilderAssets), and nothing a maker does
 *   deletes one, so an old version always draws. `art` holds each version's own art (name => sha256),
 *   so MapsArt can answer without unpacking the zone. The player limits (artPieces, artMB) hold what
 *   one version names; all of a map's art together is held to TOTAL_ART_MB. usage() counts for the
 *   draft: the pieces it names, and the uploads no version names.
 *
 * The routes are PlayerMaps' (its header has their shapes) and AdminMapImport's `into`.
 */
final readonly class MapVersions
{
    public const TABLE = 'groddle_map_versions';
    /** Versions a map keeps at once. */
    public const MAX = 5;
    /** The longest note ("What is new in it"). */
    public const NOTE_MAX = 120;
    /** All of one map's art, whichever versions name it (MiB of kept files, 2x and 3x). */
    public const TOTAL_ART_MB = 96;
    /** What a version may be called: 1 to 99, with .1 to .99 after it if they like. */
    public const NAME = '/^(?:[1-9][0-9]?|0(?=\.))(?:\.[1-9][0-9]?)?\z/';
    /** Refusals, in player words (no em dashes). */
    public const WORDS = [
        'note' => 'Keep the note to 120 characters, with no long dashes or rude words.',
        'name' => 'Call it a number, like 3 or 2.1.',
        'taken' => 'This map has had a version with that number. Pick another.',
        'full' => 'A map keeps up to 5 versions. Remove one to make room.',
        'none' => 'That version of this map is not here.',
        'last' => 'This is the only version players have. Keep a new one first, or stop sharing the map.',
        'same' => 'Nothing has changed since the last version.',
        'empty' => 'Add a street before you keep a version.',
        'moved' => 'Your map changed while you were doing that. Try again.',
        'key' => 'A map key cannot keep or change versions. Do that in the map maker.',
    ];

    public function __construct(private Db $db)
    {
    }

    /** PURE: a note as kept (one line, trimmed; '' for none), or null when it may not be one. */
    public static function note(mixed $raw): ?string
    {
        if ($raw === null) {
            return '';
        }
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        $t = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $raw));
        return mb_strlen($t) > self::NOTE_MAX || stripos($t, 'glitch') !== false || preg_match('/[\x{2013}\x{2014}]/u', $t) === 1 || WordFilter::has($t) ? null : $t;
    }

    /**
     * Each map's versions, newest first, without their zones: id => [{n, name, note, at, streets, facts, main,
     * newest}] (no key for a map with none). facts: MapFacts.
     *
     * @param list<string> $ids
     * @return array<string, list<array{n: int, name: string, note: string, at: string, streets: int, main: bool, newest: bool}>>
     */
    public function lists(array $ids): array
    {
        $ids = array_values(array_unique(array_map('strval', $ids)));
        if ($ids === []) {
            return [];
        }
        $by = [];
        foreach ($this->db->rows('SELECT map_id, n, name, note, created_at, streets, facts FROM ' . $this->db->table(self::TABLE) . ' WHERE map_id IN (?) ORDER BY map_id, n DESC', [$ids]) as $r) {
            $by[(string) $r['map_id']][] = ['n' => (int) $r['n'], 'name' => self::nameOf($r), 'note' => (string) $r['note'], 'at' => SaveShape::time((string) $r['created_at']), 'streets' => (int) $r['streets'], 'facts' => MapFacts::read($r['facts'])];
        }
        if ($by === []) {
            return [];
        }
        $pinned = [];
        foreach ($this->db->rows('SELECT id, main_version FROM ' . $this->db->table(BuilderStore::DRAFTS) . ' WHERE id IN (?)', [array_map('strval', array_keys($by))]) as $r) {
            $pinned[(string) $r['id']] = $r['main_version'] === null ? null : (int) $r['main_version'];
        }
        $out = [];
        foreach ($by as $id => $list) {
            $pin = $pinned[$id] ?? null;
            $main = in_array($pin, array_column($list, 'n'), true) ? $pin : $list[0]['n'];
            $out[(string) $id] = array_map(static fn (array $v): array => $v + ['main' => $v['n'] === $main, 'newest' => $v['n'] === $list[0]['n']], $list);
        }
        return $out;
    }

    /** One map's versions, newest first ([] for none). @return list<array{n: int, name: string, note: string, at: string, streets: int, main: bool, newest: bool}> */
    public function of(string $id): array
    {
        return $this->lists([$id])[$id] ?? [];
    }

    /** PURE: a row's name; one kept before versions had names is called by its n. @param array<string, mixed> $r */
    private static function nameOf(array $r): string
    {
        return (string) $r['name'] !== '' ? (string) $r['name'] : (string) (int) $r['n'];
    }

    /** PURE: the version of a list called $name (a play's ?v=), or null. @param list<array<string, mixed>> $list */
    public static function named(array $list, string $name): ?int
    {
        foreach ($list as $v) {
            if ($v['name'] === $name) {
                return $v['n'];
            }
        }
        return null;
    }

    /** PURE: a name as asked for: '' for none (the next whole number), or null when it may not be one. */
    public static function name(mixed $raw): ?string
    {
        if ($raw === null) {
            return '';
        }
        $t = is_string($raw) ? trim($raw) : null;
        return $t === '' || ($t !== null && preg_match(self::NAME, $t) === 1) ? $t : null;
    }

    /** Every name a map's versions have had, removed ones too. @return list<string> */
    private function names(string $id): array
    {
        $d = $this->db->row('SELECT versions_made, version_names FROM ' . $this->db->table(BuilderStore::DRAFTS) . ' WHERE id = ?', [$id]) ?? [];
        $had = (string) ($d['version_names'] ?? '');
        // Versions kept before they had names were called by their numbers.
        $out = $had !== '' ? explode(',', $had) : array_map('strval', (int) ($d['versions_made'] ?? 0) > 0 ? range(1, (int) $d['versions_made']) : []);
        foreach ($this->db->rows('SELECT n, name FROM ' . $this->db->table(self::TABLE) . ' WHERE map_id = ?', [$id]) as $r) {
            $out[] = self::nameOf($r);
        }
        return array_values(array_unique($out));
    }

    /** What the next version is called unless its maker says: the whole number above every name so far. */
    public function next(string $id): string
    {
        return self::after($this->names($id));
    }

    /** PURE: the whole number above every one of these names. @param list<string> $names */
    private static function after(array $names): string
    {
        return (string) (1 + max([0, ...array_map(static fn (string $n): int => (int) $n, $names)]));
    }

    /** PURE: the main version's number in a list, or null for a map with none. @param list<array<string, mixed>> $list */
    public static function main(array $list): ?int
    {
        foreach ($list as $v) {
            if ($v['main']) {
                return $v['n'];
            }
        }
        return null;
    }

    /** A version's zone, or null. */
    public function zone(string $id, int $n): ?\stdClass
    {
        $blob = $this->db->value('SELECT zone FROM ' . $this->db->table(self::TABLE) . ' WHERE map_id = ? AND n = ?', [$id, $n]);
        return self::unpack($blob);
    }

    /**
     * A map as players see it (BuilderStore::find's row): its main version's zone and title in place of
     * the draft's, or the row itself when it has none.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function shown(array $row): array
    {
        $n = self::main($this->of($row['id']));
        $zone = $n === null ? null : $this->zone($row['id'], $n);
        return $zone === null ? $row : ['zone' => $zone, 'title' => is_string($zone->title ?? null) ? $zone->title : $row['title']] + $row;
    }

    /**
     * Drafts table rows (id, title, zone as JSON, updated_at) as players see them: a map with versions
     * gets its main one's zone and title, the newest one's date, and `versions` (lists()). Every row gets
     * `facts` (MapFacts): its main version's, or its draft's, counted once a rev (drafts.facts).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function shownRows(array $rows): array
    {
        $lists = $this->lists(array_column($rows, 'id'));
        foreach ($rows as &$r) {
            $list = $lists[(string) $r['id']] ?? [];
            $zone = $list === [] ? null : $this->zone((string) $r['id'], (int) self::main($list));
            if ($zone === null) {
                $r['facts'] = $this->draftFacts($r);
            } else {
                $r = ['facts' => $list[array_search(true, array_column($list, 'main'), true)]['facts'], 'zone' => BuilderOps::encode($zone), 'title' => is_string($zone->title ?? null) ? $zone->title : $r['title'], 'updated_at' => gmdate('Y-m-d H:i:s', (int) strtotime($list[0]['at'])), 'versions' => $list] + $r;
            }
        }
        return $rows;
    }

    /**
     * A drafts row's facts: the kept ones when they are its rev's, else counted now and kept.
     *
     * @param array<string, mixed> $r id, rev, zone, facts
     * @return array{streets: int, animals: int, quests: int, pictures: int, bytes: int}
     */
    private function draftFacts(array $r): array
    {
        $kept = (string) ($r['facts'] ?? '');
        if ($kept !== '' && (json_decode($kept, true)['rev'] ?? null) === (int) $r['rev']) {
            return MapFacts::read($kept);
        }
        $zone = BuilderOps::decode((string) $r['zone']);
        $facts = $zone instanceof \stdClass ? MapFacts::of($zone, $this->sizes((string) $r['id'])) : MapFacts::NONE;
        $this->db->execute('UPDATE ' . $this->db->table(BuilderStore::DRAFTS) . ' SET facts = ? WHERE id = ? AND rev = ?', [(string) json_encode($facts + ['rev' => (int) $r['rev']]), $r['id'], (int) $r['rev']]);
        return $facts;
    }

    /**
     * Keeps the draft as it stands as the next version; answers its number (n). $rev: the rev the maker is
     * looking at (null takes the draft as it is). $name: what to call it (name()), '' for next(). 400
     * maps_version_name; 409 maps_version_name_taken {next}, maps_versions_full, maps_version_same,
     * builder_rev_conflict; 422 maps_version_empty; 413 maps_art_quota.
     */
    public function keep(string $id, string $note, string $author, ?int $rev = null, ?int $now = null, string $name = ''): int
    {
        return $this->db->transaction(function () use ($id, $note, $author, $rev, $now, $name): int {
            $t = $this->db->table(self::TABLE);
            $drafts = $this->db->table(BuilderStore::DRAFTS);
            $row = (new BuilderStore($this->db))->find($id, true) ?? throw new RestError('maps_not_found', 'You have no map with that id.', 404);
            if ($rev !== null && $rev !== $row['rev']) {
                throw new RestError('builder_rev_conflict', self::WORDS['moved'], 409, ['rev' => $row['rev']]);
            }
            $zone = $row['zone'];
            $streets = is_array($zone->streets ?? null) ? count($zone->streets) : 0;
            if ($streets === 0) {
                throw new RestError('maps_version_empty', self::WORDS['empty'], 422);
            }
            $kept = $this->db->rows("SELECT n, sha256 FROM {$t} WHERE map_id = ? ORDER BY n DESC", [$id]);
            if (count($kept) >= self::MAX) {
                throw new RestError('maps_versions_full', self::WORDS['full'], 409, ['max' => self::MAX]);
            }
            $sha = self::hash($zone);
            if (($kept[0]['sha256'] ?? '') === $sha) {
                throw new RestError('maps_version_same', self::WORDS['same'], 409);
            }
            $names = $this->names($id);
            $name = $name === '' ? self::after($names) : $name;
            if (preg_match(self::NAME, $name) !== 1) {
                throw new RestError('maps_version_name', self::WORDS['name'], 400);
            }
            if (in_array($name, $names, true)) {
                throw new RestError('maps_version_name_taken', self::WORDS['taken'], 409, ['next' => self::after($names)]);
            }
            $art = self::artOf($zone);
            $this->hold($id, array_keys($art));
            $n = 1 + max((int) $this->db->value("SELECT versions_made FROM {$drafts} WHERE id = ?", [$id]), (int) ($kept[0]['n'] ?? 0));
            // Binary goes in as base64 and FROM_BASE64, as BuilderStore's revisions do.
            $this->db->execute("INSERT INTO {$t} (map_id, n, name, note, zone, sha256, art, facts, streets, created_at, created_by, owner_id) VALUES (?, ?, ?, ?, FROM_BASE64(?), ?, ?, ?, ?, ?, ?, ?)", [$id, $n, $name, $note, base64_encode((string) gzencode(BuilderOps::encode($zone), 6)), $sha, (string) json_encode((object) $art), (string) json_encode(MapFacts::of($zone, $this->sizes($id))), $streets, gmdate('Y-m-d H:i:s', $now ?? time()), $author, $row['owner']]);
            if ($this->db->refused()) {
                throw new RestError('builder_store_failed', 'The version could not be kept.', 500);
            }
            $this->db->execute("UPDATE {$drafts} SET versions_made = ?, version_names = ? WHERE id = ?", [$n, implode(',', [...$names, $name]), $id]);
            return $n;
        });
    }

    /** Changes a version's note. */
    public function rename(string $id, int $n, string $note): void
    {
        $this->must($id, $n);
        $this->db->execute('UPDATE ' . $this->db->table(self::TABLE) . ' SET note = ? WHERE map_id = ? AND n = ?', [$note, $id, $n]);
    }

    /** Makes a version the main one. The newest is kept as "always the newest", so the next one kept becomes main. */
    public function setMain(string $id, int $n): void
    {
        $newest = $this->must($id, $n)[0]['n'];
        $this->db->execute('UPDATE ' . $this->db->table(BuilderStore::DRAFTS) . ' SET main_version = ? WHERE id = ?', [$n === $newest ? null : $n, $id]);
    }

    /** Removes a version for good; a pinned main one gives way to the newest. 409 maps_version_last for the only one. */
    public function remove(string $id, int $n): void
    {
        $this->db->transaction(function () use ($id, $n): void {
            (new BuilderStore($this->db))->find($id, true);
            if (count($this->must($id, $n)) === 1) {
                throw new RestError('maps_version_last', self::WORDS['last'], 409);
            }
            $this->db->execute('DELETE FROM ' . $this->db->table(self::TABLE) . ' WHERE map_id = ? AND n = ?', [$id, $n]);
            $this->db->execute('UPDATE ' . $this->db->table(BuilderStore::DRAFTS) . ' SET main_version = NULL WHERE id = ? AND main_version = ?', [$id, $n]);
        });
    }

    /** Puts a version back in the draft, as a new rev (the draft as it was stays in the revisions); answers the rev. */
    public function restore(string $id, int $n, int $rev, string $author, int $user): int
    {
        $zone = $this->zone($id, $n) ?? throw new RestError('maps_version_not_found', self::WORDS['none'], 404);
        $name = array_column($this->of($id), 'name', 'n')[$n];
        return (new BuilderStore($this->db))->write($id, $rev, static fn (\stdClass $_): array => [$zone, "version {$name}", 1], $author, $user, "Back to v{$name}")['rev'];
    }

    /** Every version of a map deleted (an archived draft purged for good). */
    public static function purge(Db $db, string $id): int
    {
        return $db->execute('DELETE FROM ' . $db->table(self::TABLE) . ' WHERE map_id = ?', [$id]);
    }

    /** The gz_ name a kept version of this map gives a picture, or null: what a shared map's art route may serve. */
    public function artNamed(string $id, string $sha): ?string
    {
        foreach ($this->db->rows('SELECT art FROM ' . $this->db->table(self::TABLE) . ' WHERE map_id = ? AND art LIKE ? ORDER BY n DESC', [$id, '%"' . $sha . '"%']) as $r) {
            $name = array_search($sha, (array) json_decode((string) $r['art'], true), true);
            if (is_string($name)) {
                return $name;
            }
        }
        return null;
    }

    /** Whether a map has any version. */
    public function any(string $id): bool
    {
        return $this->db->value('SELECT 1 FROM ' . $this->db->table(self::TABLE) . ' WHERE map_id = ? LIMIT 1', [$id]) !== null;
    }

    /**
     * What the draft's art counts to: {pieces, bytes} of the pieces its zone names and the uploads no
     * version names, and total, the bytes of all the map's art. For a map with no versions pieces and
     * bytes are every upload, as before.
     *
     * @return array{pieces: int, bytes: int, total: int}
     */
    public function usage(string $id, \stdClass $zone): array
    {
        $kept = [];
        foreach ($this->db->rows('SELECT art FROM ' . $this->db->table(self::TABLE) . ' WHERE map_id = ?', [$id]) as $r) {
            $kept += (array) json_decode((string) $r['art'], true);
        }
        $named = self::artOf($zone);
        $out = ['pieces' => 0, 'bytes' => 0, 'total' => 0];
        foreach ($this->sizes($id) as $name => $bytes) {
            $out['total'] += $bytes;
            if (isset($named[$name]) || !isset($kept[$name])) {
                $out['pieces']++;
                $out['bytes'] += $bytes;
            }
        }
        return $out;
    }

    /** 413 maps_art_quota past the whole map's art. */
    public static function totalRefusal(int $total): RestError
    {
        return new RestError('maps_art_quota', 'All the versions of a map together hold at most ' . self::TOTAL_ART_MB . ' MB of your own art. Remove a version, or make the pictures smaller.', 413, ['usage' => ['total' => $total], 'totalMB' => self::TOTAL_ART_MB]);
    }

    /** PURE: the art of its maker's a zone names: name => sha256. @return array<string, string> */
    public static function artOf(\stdClass $zone): array
    {
        $out = [];
        foreach (($zone->assets ?? null) instanceof \stdClass ? get_object_vars($zone->assets) : [] as $name => $row) {
            if (str_starts_with((string) $name, 'gz_') && $row instanceof \stdClass && ($row->origin ?? null) === BuilderAssets::PLAYER && is_string($row->sha256 ?? null)) {
                $out[(string) $name] = $row->sha256;
            }
        }
        return $out;
    }

    /** PURE: a zone's hash, whatever its rev (the same map kept twice is the same). */
    public static function hash(\stdClass $zone): string
    {
        $copy = clone $zone;
        unset($copy->rev);
        return hash('sha256', BuilderOps::encode($copy));
    }

    /** A version's art held to the player limits, and the whole map's to TOTAL_ART_MB. @param list<string> $names */
    private function hold(string $id, array $names): void
    {
        $sizes = $this->sizes($id);
        $usage = ['pieces' => count($names), 'bytes' => array_sum(array_intersect_key($sizes, array_flip($names)))];
        $l = BuilderOps::PLAYER_LIMITS;
        if ($usage['pieces'] > $l['artPieces'] || $usage['bytes'] > $l['artMB'] * 1048576) {
            throw PlayerMaps::quotaRefusal($usage);
        }
        if (array_sum($sizes) > self::TOTAL_ART_MB * 1048576) {
            throw self::totalRefusal((int) array_sum($sizes));
        }
    }

    /** Each of a map's own pieces and its kept bytes (2x and 3x). @return array<string, int> */
    private function sizes(string $id): array
    {
        $out = [];
        foreach ($this->db->rows('SELECT name, bytes + COALESCE(LENGTH(file3), 0) AS b FROM ' . $this->db->table(BuilderAssets::TABLE) . ' WHERE draft_id = ? AND origin = ?', [$id, BuilderAssets::PLAYER]) as $r) {
            $out[(string) $r['name']] = (int) $r['b'];
        }
        return $out;
    }

    /** The map's versions when $n is one of them, else 404. @return list<array<string, mixed>> */
    private function must(string $id, int $n): array
    {
        $list = $this->of($id);
        if (!in_array($n, array_column($list, 'n'), true)) {
            throw new RestError('maps_version_not_found', self::WORDS['none'], 404);
        }
        return $list;
    }

    private static function unpack(mixed $blob): ?\stdClass
    {
        $json = is_string($blob) ? @gzdecode($blob) : false;
        $zone = is_string($json) ? BuilderOps::decode($json) : null;
        return $zone instanceof \stdClass ? $zone : null;
    }
}
