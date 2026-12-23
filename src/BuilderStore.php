<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\RestError;

/**
 * The level builder's drafts (the game's docs/level-builder/spec.md section 5): one row per draft
 * in groddle_builder_drafts holding the whole zone at its current rev, and every rev kept in full
 * (gzip) in groddle_builder_revisions, thinned past REVISIONS_KEPT to one an hour. A write names
 * the rev it was made against (If-Match): a stale one is refused with 409 builder_rev_conflict and
 * the current rev, so two editors (or an editor and an agent) never overwrite each other. Restore
 * copies an old rev forward as a new one, so nothing is lost; a delete only archives.
 *
 * Each write is one line in groddle_admin_actions (kind builder, player 0). An open editor saves
 * every few seconds, so a run of writes to one draft by one administrator within LOG_MERGE_S
 * updates that line (rev from and to, how many ops) rather than adding one a save.
 *
 * A player's map (community maps phase A, PlayerMaps) is a draft with an owner_id: administrators'
 * drafts keep owner 0, and list() shows only theirs unless asked for all. A player's draft is held
 * to BuilderOps::PLAYER_LIMITS, keeps its newest PLAYER_REVISIONS_KEPT revs and the first of each day
 * after those, carries based_on (the shipped street it was forked from, JSON {tsid, name, street}),
 * and makes no line in the administrators' log. Its owner may share it with the other testers
 * (shared_at, community maps A+: share(), sharedMaps()); archiving unshares.
 */
final class BuilderStore
{
    public const DRAFTS = 'groddle_builder_drafts';
    public const REVISIONS = 'groddle_builder_revisions';
    public const REVISIONS_KEPT = 200;
    public const PLAYER_REVISIONS_KEPT = 20;
    public const LOG_MERGE_S = 600;
    public const ID = '/^[a-z][a-z0-9-]{2,47}$/';
    public const STATES = ['draft', 'archived', 'published'];

    public function __construct(private Db $db)
    {
    }

    /**
     * The drafts for the console: administrators' only (owner 0) and not archived, or with $all
     * every draft, players' maps and archived ones too.
     *
     * @return list<array<string, mixed>>
     */
    public function list(bool $all = false): array
    {
        $t = $this->db->table(self::DRAFTS);
        return $this->rows($this->db->rows("SELECT id, title, rev, zone, state, owner_id, based_on, shared_at, updated_by, updated_at, created_at FROM {$t}" . ($all ? '' : " WHERE state <> 'archived' AND owner_id = 0") . ' ORDER BY updated_at DESC, id'));
    }

    /** A player's own maps that are not archived, newest first. @return list<array<string, mixed>> */
    public function owned(int $owner): array
    {
        $t = $this->db->table(self::DRAFTS);
        return $this->rows($this->db->rows("SELECT id, title, rev, zone, state, owner_id, based_on, shared_at, updated_by, updated_at, created_at FROM {$t} WHERE owner_id = ? AND state <> 'archived' ORDER BY updated_at DESC, id", [$owner]));
    }

    /**
     * Every shared map that is not archived, newest first: the rows for maps/shared (the caller
     * leaves out owners the gate does not allow). A map with versions is its main one, as players see
     * it (MapVersions), with `version` and `versions` on its row.
     *
     * @return list<array<string, mixed>>
     */
    public function sharedMaps(int $limit = 200): array
    {
        $t = $this->db->table(self::DRAFTS);
        return $this->rows((new MapVersions($this->db))->shownRows($this->db->rows("SELECT id, title, rev, zone, state, owner_id, based_on, shared_at, updated_by, updated_at, created_at, facts FROM {$t} WHERE shared_at IS NOT NULL AND owner_id > 0 AND state <> 'archived' ORDER BY shared_at DESC, id LIMIT " . max(1, min(1000, $limit)))), true);
    }

    /** Share a player's map with the testers, or stop (null); returns when it was shared, or null. */
    public function share(string $id, bool $on, ?int $now = null): ?string
    {
        $t = $this->db->table(self::DRAFTS);
        if ($on) {
            $this->db->execute("UPDATE {$t} SET shared_at = COALESCE(shared_at, ?) WHERE id = ? AND state <> 'archived'", [gmdate('Y-m-d H:i:s', $now ?? time()), $id]);
        } else {
            $this->db->execute("UPDATE {$t} SET shared_at = NULL WHERE id = ?", [$id]);
        }
        $at = $this->db->value("SELECT shared_at FROM {$t} WHERE id = ?", [$id]);
        return is_string($at) && $at !== '' ? SaveShape::time($at) : null;
    }

    /** How many of a player's maps are not archived (the quota counts these). */
    public function live(int $owner): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM ' . $this->db->table(self::DRAFTS) . " WHERE owner_id = ? AND state <> 'archived'", [$owner]);
    }

    /** based_on as stored, or null. @return array{tsid: string, name: string, street: string}|null */
    public static function basedOn(mixed $raw): ?array
    {
        $v = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        return is_array($v) && is_string($v['tsid'] ?? null) ? ['tsid' => $v['tsid'], 'name' => (string) ($v['name'] ?? ''), 'street' => (string) ($v['street'] ?? '')] : null;
    }

    /**
     * PURE: a map's own picture for its card: a piece of its maker's art named cover (gz_u7_cover, or
     * gz_u7_zoo_cover), as the players' art route serves it, or null. It need not stand on a street.
     */
    public static function cover(string $id, mixed $zone): ?string
    {
        $assets = $zone instanceof \stdClass && ($zone->assets ?? null) instanceof \stdClass ? get_object_vars($zone->assets) : [];
        foreach ($assets as $name => $row) {
            if (preg_match('/^gz_u\d+_(?:[a-z0-9_]+_)?cover$/', (string) $name) === 1 && $row instanceof \stdClass && ($row->origin ?? null) === BuilderAssets::PLAYER && is_string($row->sha256 ?? null) && preg_match('/^[0-9a-f]{64}$/', $row->sha256) === 1) {
                return "/maps-art/{$id}/{$row->sha256}";
            }
        }
        return null;
    }

    /**
     * $sky: each row also carries `cover` (its card's own picture, or null) and `sky`, its first street's gradient {top, bottom} or null (the
     * shared maps, for the Community maps card's drawn picture, MapsPages::picture).
     *
     * @param list<array<string, mixed>> $rows @return list<array<string, mixed>>
     */
    private function rows(array $rows, bool $sky = false): array
    {
        $out = [];
        foreach ($rows as $r) {
            $zone = BuilderOps::decode((string) $r['zone']);
            $streets = [];
            $first = null;
            foreach (is_object($zone) && is_array($zone->streets ?? null) ? $zone->streets : [] as $s) {
                $streets[] = ['key' => (string) ($s->key ?? ''), 'tsid' => (string) ($s->street->tsid ?? ''), 'label' => (string) ($s->street->label ?? '')];
                $g = $s->street->gradient ?? null;
                if ($sky && $first === null && $g instanceof \stdClass && is_string($g->top ?? null) && is_string($g->bottom ?? null)) {
                    $first = ['top' => $g->top, 'bottom' => $g->bottom];
                }
            }
            $row = [
                'id' => (string) $r['id'],
                'title' => (string) $r['title'],
                'rev' => (int) $r['rev'],
                'state' => (string) $r['state'],
                'streets' => $streets,
                'hub' => is_object($zone) && ($zone->hub ?? null) instanceof \stdClass ? ['id' => (string) ($zone->hub->id ?? ''), 'name' => (string) ($zone->hub->name ?? ''), 'isNew' => ($zone->hub->isNew ?? false) === true] : null,
                'owner' => (int) $r['owner_id'],
                'basedOn' => self::basedOn($r['based_on'] ?? null),
                'shared' => is_string($r['shared_at'] ?? null) && $r['shared_at'] !== '',
                'updatedBy' => (string) $r['updated_by'],
                'updatedAt' => SaveShape::time((string) $r['updated_at']),
                'createdAt' => SaveShape::time((string) $r['created_at']),
            ] + (isset($r['facts']) ? ['facts' => $r['facts']] : []) + (isset($r['versions']) ? ['version' => MapVersions::main($r['versions']), 'versions' => $r['versions']] : []);
            $out[] = $sky ? $row + ['sky' => $first, 'cover' => self::cover($row['id'], $zone)] : $row;
        }
        return $out;
    }

    /** The draft row (zone decoded), or null. @return array{id: string, title: string, rev: int, state: string, owner: int, basedOn: ?array, shared: bool, zone: \stdClass}|null */
    public function find(string $id, bool $lock = false): ?array
    {
        $r = $this->db->row('SELECT id, title, rev, state, owner_id, based_on, shared_at, zone FROM ' . $this->db->table(self::DRAFTS) . ' WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
        if ($r === null) {
            return null;
        }
        $zone = BuilderOps::decode((string) $r['zone']);
        return ['id' => (string) $r['id'], 'title' => (string) $r['title'], 'rev' => (int) $r['rev'], 'state' => (string) $r['state'], 'owner' => (int) $r['owner_id'], 'basedOn' => self::basedOn($r['based_on']), 'shared' => is_string($r['shared_at'] ?? null) && $r['shared_at'] !== '', 'zone' => $zone instanceof \stdClass ? $zone : new \stdClass()];
    }

    /** The limits a draft is held to: a player's map's or an administrator's draft's. @return array<string, int|null> */
    public static function limitsFor(int $owner): array
    {
        return $owner > 0 ? BuilderOps::PLAYER_LIMITS : BuilderOps::LIMITS;
    }

    /** An old rev's zone, or null. */
    public function revision(string $id, int $rev): ?\stdClass
    {
        $blob = $this->db->value('SELECT zone FROM ' . $this->db->table(self::REVISIONS) . ' WHERE draft_id = ? AND rev = ?', [$id, $rev]);
        if (!is_string($blob)) {
            return null;
        }
        $json = @gzdecode($blob);
        $zone = is_string($json) ? BuilderOps::decode($json) : null;
        return $zone instanceof \stdClass ? $zone : null;
    }

    /** @return list<array{rev: int, at: string, author: string, note: string, ops: string, bytes: int}> */
    public function revisions(string $id, int $limit = 100): array
    {
        $rows = $this->db->rows('SELECT rev, at, author, note, ops_summary, LENGTH(zone) AS bytes FROM ' . $this->db->table(self::REVISIONS) . ' WHERE draft_id = ? ORDER BY rev DESC LIMIT ' . max(1, min(500, $limit)), [$id]);
        return array_map(static fn (array $r): array => ['rev' => (int) $r['rev'], 'at' => SaveShape::time((string) $r['at']), 'author' => (string) $r['author'], 'note' => (string) $r['note'], 'ops' => (string) $r['ops_summary'], 'bytes' => (int) $r['bytes']], $rows);
    }

    /**
     * A new draft at rev 1. A player's map ($owner > 0) may start with streets and their art's
     * provenance (a fork, PlayerMaps), and names the street it was based on.
     *
     * @param list<\stdClass> $streets
     * @param array{tsid: string, name: string, street: string}|null $basedOn
     * @param array<string, mixed> $story its own items, badges, quests and the rest (MapReal::of)
     */
    public function create(string $id, string $title, ?\stdClass $hub, string $author, int $admin, ?int $now = null, int $owner = 0, array $streets = [], ?\stdClass $assets = null, ?array $basedOn = null, array $wardrobe = [], array $story = []): \stdClass
    {
        $zone = (object) ['format' => 'groddle-zone/1', 'id' => $id, 'title' => $title, 'rev' => 1];
        if ($hub !== null) {
            $zone->hub = $hub;
        }
        $zone->streets = $streets;
        $zone->edits = [];
        $zone->assets = $assets ?? new \stdClass();
        // Outfits an imported map lends, each already through wardrobe.set (AdminMapImport).
        if ($wardrobe !== []) {
            $zone->wardrobe = $wardrobe;
        }
        // And its own items, badges, quests and the rest, each already through its own op.
        foreach ([...MapReal::KEYS, 'proposal'] as $k) {
            if (isset($story[$k])) {
                $zone->{$k} = $story[$k];
            }
        }
        $bad = $owner === 0 ? BuilderOps::check($zone, $id) : BuilderOps::check($zone, $id, BuilderOps::PLAYER_LIMITS, $basedOn['street'] ?? null);
        if ($bad !== []) {
            throw new RestError('builder_invalid', $bad[0]['message'], 422, ['findings' => $bad]);
        }
        $now ??= time();
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $json = BuilderOps::encode($zone);
        if (strlen($json) > self::limitsFor($owner)['zoneBytes']) {
            throw new RestError('builder_too_large', 'That street is too big to start a map from.', 413);
        }
        $based = $basedOn === null ? '' : (string) json_encode($basedOn, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $this->db->transaction(function () use ($id, $title, $zone, $json, $author, $admin, $stamp, $now, $owner, $based): \stdClass {
            if ($this->db->value('SELECT 1 FROM ' . $this->db->table(self::DRAFTS) . ' WHERE id = ?', [$id]) !== null) {
                throw new RestError('builder_exists', 'A draft already has that id.', 409);
            }
            $this->db->execute('INSERT INTO ' . $this->db->table(self::DRAFTS) . " (id, title, rev, zone, sha256, state, created_by, updated_by, created_at, updated_at, owner_id, based_on) VALUES (?, ?, 1, ?, ?, 'draft', ?, ?, ?, ?, ?, ?)", [$id, $title, $json, hash('sha256', $json), $author, $author, $stamp, $stamp, $owner, $based]);
            $this->keepRevision($id, 1, $json, $author, 'created', '', $stamp, $owner);
            if ($owner === 0) {
                $this->log($admin, $id, $title, 1, 'created', 0, $now);
            }
            return $zone;
        });
    }

    /**
     * One write: lock the row, refuse a stale rev, let $change make the next zone, check it, keep it.
     * $change gets the zone (a copy it may change) and returns [zone, ops summary, op count, extra].
     *
     * @param callable(\stdClass): array{0: \stdClass, 1: string, 2: int, 3?: array<string, mixed>} $change
     * @return array{rev: int, zone: \stdClass, extra: array<string, mixed>}
     */
    public function write(string $id, int $ifMatch, callable $change, string $author, int $admin, string $note = '', ?int $now = null): array
    {
        $now ??= time();
        return $this->db->transaction(function () use ($id, $ifMatch, $change, $author, $admin, $note, $now): array {
            $row = $this->find($id, true);
            if ($row === null) {
                throw new RestError('builder_not_found', 'No draft has that id.', 404);
            }
            if ($row['state'] === 'archived') {
                throw new RestError('builder_archived', 'That draft is archived.', 409, ['rev' => $row['rev']]);
            }
            if ($ifMatch !== $row['rev']) {
                throw new RestError('builder_rev_conflict', "The draft has moved on to rev {$row['rev']}.", 409, ['rev' => $row['rev']]);
            }
            $result = $change($row['zone']);
            [$zone, $summary, $count] = $result;
            $extra = $result[3] ?? [];
            $rev = $row['rev'] + 1;
            $zone->rev = $rev;
            $limits = self::limitsFor($row['owner']);
            $bad = BuilderOps::check($zone, $id, $limits, $row['basedOn']['street'] ?? null);
            if ($bad !== []) {
                throw new RestError('builder_invalid', $bad[0]['message'], 422, ['findings' => $bad]);
            }
            // New art's provenance is set at intake (BuilderAssets), never by an edit.
            $art = (new BuilderAssets($this->db))->checkZone($zone);
            if ($art !== []) {
                throw new RestError('builder_invalid', $art[0], 422, ['findings' => array_map(static fn (string $m): array => ['path' => '/assets', 'message' => $m], $art)]);
            }
            $json = BuilderOps::encode($zone);
            if (strlen($json) > $limits['zoneBytes']) {
                if ($row['owner'] > 0) {
                    throw new RestError('builder_too_large', 'A map is at most ' . intdiv((int) $limits['zoneBytes'], 1024) . ' KB.', 413);
                }
                throw new RestError('builder_too_large', 'A draft is at most 4 MB.', 413);
            }
            $stamp = gmdate('Y-m-d H:i:s', $now);
            $title = is_string($zone->title ?? null) ? $zone->title : $row['title'];
            $this->db->execute('UPDATE ' . $this->db->table(self::DRAFTS) . ' SET title = ?, rev = ?, zone = ?, sha256 = ?, updated_by = ?, updated_at = ? WHERE id = ?', [$title, $rev, $json, hash('sha256', $json), $author, $stamp, $id]);
            $this->keepRevision($id, $rev, $json, $author, $note, $summary, $stamp, $row['owner']);
            if ($row['owner'] === 0) {
                $this->log($admin, $id, $title, $rev, $summary, $count, $now, $author);
            }
            return ['rev' => $rev, 'zone' => $zone, 'extra' => $extra];
        });
    }

    public function archive(string $id, int $admin, ?int $now = null): void
    {
        $row = $this->db->row('SELECT title, owner_id FROM ' . $this->db->table(self::DRAFTS) . ' WHERE id = ?', [$id]);
        if ($row === null) {
            throw new RestError('builder_not_found', 'No draft has that id.', 404);
        }
        $title = $row['title'];
        $this->db->execute('UPDATE ' . $this->db->table(self::DRAFTS) . " SET state = 'archived', shared_at = NULL, updated_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s', $now ?? time()), $id]);
        if ((int) $row['owner_id'] > 0) {
            return;
        }
        AdminConsole::recordAction($this->db, $admin, 0, 'builder', ['draft' => $id, 'title' => (string) $title, 'text' => 'archived'], 'stored', $now);
    }

    private function keepRevision(string $id, int $rev, string $json, string $author, string $note, string $summary, string $stamp, int $owner = 0): void
    {
        $t = $this->db->table(self::REVISIONS);
        // Binary goes in as base64 and FROM_BASE64 (raw bytes are not a valid string to bind; TicketStore does the same).
        $this->db->execute("INSERT INTO {$t} (draft_id, rev, zone, sha256, author, at, note, ops_summary) VALUES (?, ?, FROM_BASE64(?), ?, ?, ?, ?, ?)", [$id, $rev, base64_encode((string) gzencode($json, 6)), hash('sha256', $json), $author, $stamp, mb_substr($note, 0, 200), mb_substr($summary, 0, 2000)]);
        if ($this->db->refused()) {
            throw new RestError('builder_store_failed', 'The revision could not be kept.', 500);
        }
        $older = $this->db->rows("SELECT rev, at FROM {$t} WHERE draft_id = ? ORDER BY rev DESC LIMIT 100000 OFFSET " . ($owner > 0 ? self::PLAYER_REVISIONS_KEPT : self::REVISIONS_KEPT), [$id]);
        if ($older === []) {
            return;
        }
        // Past the newest REVISIONS_KEPT: the first rev of each hour stays (rev 1 always); a
        // player's map keeps its newest PLAYER_REVISIONS_KEPT, then the first rev of each day.
        $drop = [];
        $seen = [];
        foreach (array_reverse($older) as $r) {
            $hour = substr((string) $r['at'], 0, $owner > 0 ? 10 : 13);
            if ((int) $r['rev'] === 1 || !isset($seen[$hour])) {
                $seen[$hour] = true;
                continue;
            }
            $drop[] = (int) $r['rev'];
        }
        if ($drop !== []) {
            $this->db->execute("DELETE FROM {$t} WHERE draft_id = ? AND rev IN (?)", [$id, $drop]);
        }
    }

    /** One log line per run of saves (see the class comment). */
    private function log(int $admin, string $id, string $title, int $rev, string $summary, int $count, int $now, string $author = ''): void
    {
        // A builder key's writes (author "key:<id>") name the key, and merge only with that key's own line.
        $key = str_starts_with($author, 'key:') ? substr($author, 4) : null;
        $t = $this->db->table(AdminConsole::ACTIONS);
        $last = $this->db->row("SELECT id, at, admin_user_id, kind, detail FROM {$t} ORDER BY id DESC LIMIT 1");
        $detail = is_array($last) ? json_decode((string) $last['detail'], true) : null;
        if (is_array($last) && $last['kind'] === 'builder' && (int) $last['admin_user_id'] === $admin && is_array($detail) && ($detail['draft'] ?? null) === $id && isset($detail['from']) && ($detail['key'] ?? null) === $key
            && $now - (int) strtotime($last['at'] . ' UTC') <= self::LOG_MERGE_S) {
            $detail['rev'] = $rev;
            $detail['title'] = $title;
            $detail['ops'] = (int) ($detail['ops'] ?? 0) + $count;
            $detail['saves'] = (int) ($detail['saves'] ?? 1) + 1;
            $detail['text'] = mb_substr($summary, 0, 200);
            $this->db->execute("UPDATE {$t} SET at = ?, detail = ? WHERE id = ?", [gmdate('Y-m-d H:i:s', $now), (string) json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $last['id']]);
            return;
        }
        AdminConsole::recordAction($this->db, $admin, 0, 'builder', ['draft' => $id, 'title' => $title, 'from' => $rev, 'rev' => $rev, 'ops' => $count, 'saves' => 1, 'text' => mb_substr($summary, 0, 200)] + ($key === null ? [] : ['key' => $key]), 'stored', $now);
    }
}
