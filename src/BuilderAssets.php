<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\RestError;

/**
 * The level builder's new art (the game's docs/level-builder/spec.md 5, 9.1; phase P5): one row per
 * gz_ sprite in groddle_builder_assets, holding the file intake wrote (BuilderIntake: a lossless
 * WebP, never the bytes as sent), an optional 3x file, the zone's assets{} row for it (meta: the
 * provenance) and the intake report. Bytes live in the database, never in a served folder;
 * AdminBuilderAssets::art serves them as image/webp to administrators only.
 *
 * A gz_ name is one picture everywhere (publishing writes it as public/assets/decos/groddle/<name>.webp),
 * so the name is the key and a picture is kept once (sha256 is unique too). Sending the same picture
 * under the same name again answers with the row already kept.
 *
 * Provenance is set at intake and is not an edit: BuilderStore::write calls checkZone, so a draft's
 * assets{} row for new art must be the stored row exactly (an op cannot make up a licence, a maker
 * or a sha256).
 *
 * A player's own art (community maps A+, PlayerMaps: origin "player", owner_id the uploader, one
 * map's, named gz_u<owner>_<name>) is kept the same way (keepPlayer), with one difference: the same
 * picture may already be kept under another name (an administrator's draft it was exported from,
 * or another player's upload), so a player row's sha256 column is then a key made from its name and
 * the picture's hash (playerKey), and the picture's own hash stays in its meta (the zone's row).
 * Player art is found by name, never by that column. A moderator's removal (remove) empties a
 * player row's files and marks its origin "removed": the name and the picture stay taken. A piece an
 * administrator sends ahead of an import (AdminMapImport) is a player row with draft_id '' until the
 * import attaches it; one no import takes within PENDING_TTL is swept (sweepPending), and a
 * throwaway's go with its owner_id in the smoke cleanup like its other uploads.
 */
final class BuilderAssets
{
    public const TABLE = 'groddle_builder_assets';
    /** New art a draft may bring in (spec 12). */
    public const PER_DRAFT = 200;
    /** A player's upload; and one a moderator removed (its files emptied, its name and picture kept taken). */
    public const PLAYER = 'player';
    public const REMOVED = 'removed';
    /** A piece sent ahead of an administrator's import (AdminMapImport) is a player row in no map yet: draft_id ''. */
    public const PENDING = '';
    /** How long a piece no import took is kept (seconds). */
    public const PENDING_TTL = 86400;
    private const COLUMNS = 'name, sha256, draft_id, origin, licence, meta, width, height, bytes, LENGTH(file3) AS bytes3, report, created_by, created_at, owner_id';

    public function __construct(private Db $db)
    {
    }

    /**
     * Keep what intake made. Returns [row, kept now?]: the row already kept for the same name and
     * picture, or the new one.
     *
     * @param array{report: array<string, mixed>, file2: string, file3: ?string, asset: array<string, mixed>} $done BuilderIntake::intake's answer (ok)
     * @return array{0: array<string, mixed>, 1: bool}
     */
    public function keep(string $draft, array $done, string $author, ?int $now = null): array
    {
        $t = $this->db->table(self::TABLE);
        $asset = $done['asset'];
        $name = (string) $done['report']['name'];
        $sha = (string) $asset['sha256'];
        return $this->db->transaction(function () use ($t, $draft, $done, $asset, $name, $sha, $author, $now): array {
            $same = $this->db->row("SELECT name, sha256, draft_id FROM {$t} WHERE name = ? OR sha256 = ? FOR UPDATE", [$name, $sha]);
            if ($same !== null) {
                if ($same['name'] === $name && $same['sha256'] === $sha) {
                    return [$this->meta($name) ?? [], false];
                }
                if ($same['name'] === $name) {
                    throw new RestError('builder_asset_name_taken', "{$name} is already another picture (from the draft {$same['draft_id']}). Pick a new name.", 409, ['name' => $name]);
                }
                throw new RestError('builder_asset_exists', "That picture is already in as {$same['name']}. Use that name.", 409, ['name' => (string) $same['name']]);
            }
            $count = (int) $this->db->value("SELECT COUNT(*) FROM {$t} WHERE draft_id = ?", [$draft]);
            if ($count >= self::PER_DRAFT) {
                throw new RestError('builder_too_large', 'A draft brings in at most ' . self::PER_DRAFT . ' pieces of new art.', 413);
            }
            $kept = $done['report']['kept'] ?? [];
            // Binary goes in as base64 and FROM_BASE64 (raw bytes are not a valid string to bind; TicketStore does the same).
            $this->db->execute(
                "INSERT INTO {$t} (name, sha256, draft_id, origin, licence, meta, file2, file3, width, height, bytes, report, created_by, created_at) VALUES (?, ?, ?, 'new', ?, ?, FROM_BASE64(?), " . ($done['file3'] !== null ? 'FROM_BASE64(?)' : 'NULL') . ', ?, ?, ?, ?, ?, ?)',
                array_merge(
                    [$name, $sha, $draft, (string) $asset['licence'], self::json($asset), base64_encode($done['file2'])],
                    $done['file3'] !== null ? [base64_encode($done['file3'])] : [],
                    [(int) ($kept['w'] ?? 0), (int) ($kept['h'] ?? 0), strlen($done['file2']), self::json($done['report']), $author, gmdate('Y-m-d H:i:s', $now ?? time())]
                )
            );
            if ($this->db->refused()) {
                throw new RestError('builder_store_failed', 'The art could not be kept.', 500);
            }
            return [$asset, true];
        });
    }

    /**
     * Keep a player's upload into their own map (PlayerMaps, AdminMapImport). $done is intake's
     * answer with its asset already made the player's row (origin player, licence CC0-1.0). Returns
     * [row, kept now?]: the row already kept when this map holds this name with this picture.
     * Quotas are the caller's (usage()).
     *
     * @param array{report: array<string, mixed>, file2: string, file3: ?string, asset: array<string, mixed>} $done
     * @return array{0: array<string, mixed>, 1: bool}
     */
    public function keepPlayer(string $draft, int $owner, array $done, string $author, ?int $now = null): array
    {
        $t = $this->db->table(self::TABLE);
        $asset = $done['asset'];
        $name = (string) $done['report']['name'];
        $sha = (string) $asset['sha256'];
        return $this->db->transaction(function () use ($t, $draft, $owner, $done, $asset, $name, $sha, $author, $now): array {
            $same = $this->db->row("SELECT name, draft_id, origin, owner_id, meta FROM {$t} WHERE name = ? FOR UPDATE", [$name]);
            if ($same !== null) {
                $meta = json_decode((string) $same['meta'], true);
                if ($same['origin'] === self::PLAYER && $same['draft_id'] === $draft && (int) $same['owner_id'] === $owner && is_array($meta) && ($meta['sha256'] ?? null) === $sha) {
                    return [$meta, false];
                }
                throw new RestError('builder_asset_name_taken', "{$name} is already another picture. Pick a new name.", 409, ['name' => $name]);
            }
            if ($this->removedPicture($sha)) {
                throw new RestError('maps_art_removed', 'That picture was removed by a moderator and cannot be used.', 409);
            }
            $taken = $this->db->value("SELECT 1 FROM {$t} WHERE sha256 = ?", [$sha]) !== null;
            $key = $taken ? self::playerKey($name, $sha) : $sha;
            $kept = $done['report']['kept'] ?? [];
            $this->db->execute(
                "INSERT INTO {$t} (name, sha256, draft_id, origin, licence, meta, file2, file3, width, height, bytes, report, created_by, created_at, owner_id) VALUES (?, ?, ?, ?, ?, ?, FROM_BASE64(?), " . ($done['file3'] !== null ? 'FROM_BASE64(?)' : 'NULL') . ', ?, ?, ?, ?, ?, ?, ?)',
                array_merge(
                    [$name, $key, $draft, self::PLAYER, (string) $asset['licence'], self::json($asset), base64_encode($done['file2'])],
                    $done['file3'] !== null ? [base64_encode($done['file3'])] : [],
                    [(int) ($kept['w'] ?? 0), (int) ($kept['h'] ?? 0), strlen($done['file2']), self::json($done['report']), $author, gmdate('Y-m-d H:i:s', $now ?? time()), $owner]
                )
            );
            if ($this->db->refused()) {
                throw new RestError('builder_store_failed', 'The art could not be kept.', 500);
            }
            return [$asset, true];
        });
    }

    /** A pending piece of one owner by name (draft_id ''), or null. @return array<string, mixed>|null */
    public function pending(int $owner, string $name): ?array
    {
        $row = $this->find($name);
        return $row !== null && $row['draft'] === self::PENDING && $row['owner'] === $owner && $row['origin'] === self::PLAYER ? $row : null;
    }

    /** One owner's pending pieces: how many and their kept bytes (2x and 3x). @return array{pieces: int, bytes: int} */
    public function pendingUsage(int $owner): array
    {
        $r = $this->db->row('SELECT COUNT(*) AS n, COALESCE(SUM(bytes + COALESCE(LENGTH(file3), 0)), 0) AS b FROM ' . $this->db->table(self::TABLE) . ' WHERE draft_id = ? AND owner_id = ? AND origin = ?', [self::PENDING, $owner, self::PLAYER]);
        return ['pieces' => (int) ($r['n'] ?? 0), 'bytes' => (int) ($r['b'] ?? 0)];
    }

    /** Pending pieces of one owner by name: their meta (the zone's row) and kept bytes. @param list<string> $names @return array<string, array{asset: array<string, mixed>, bytes: int}> */
    public function pendingRows(int $owner, array $names): array
    {
        return $this->playerRows(self::PENDING, $owner, $names);
    }

    /** @param list<string> $names @return array<string, array{asset: array<string, mixed>, bytes: int}> */
    private function playerRows(string $draft, int $owner, array $names): array
    {
        if ($names === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->rows('SELECT name, meta, bytes + COALESCE(LENGTH(file3), 0) AS b FROM ' . $this->db->table(self::TABLE) . ' WHERE draft_id = ? AND owner_id = ? AND origin = ? AND name IN (?)', [$draft, $owner, self::PLAYER, $names]) as $r) {
            $meta = json_decode((string) $r['meta'], true);
            if (is_array($meta)) {
                $out[(string) $r['name']] = ['asset' => $meta, 'bytes' => (int) $r['b']];
            }
        }
        return $out;
    }

    /** A map's own pieces by name, not removed (a new version may name them again): their meta and kept bytes. @param list<string> $names @return array<string, array{asset: array<string, mixed>, bytes: int}> */
    public function mapRows(string $draft, int $owner, array $names): array
    {
        return $draft === self::PENDING ? [] : $this->playerRows($draft, $owner, $names);
    }

    /** Pending pieces of one owner put into a map (inside the import's transaction). @param list<string> $names */
    public function attach(int $owner, array $names, string $draft): void
    {
        if ($names !== []) {
            $this->db->execute('UPDATE ' . $this->db->table(self::TABLE) . ' SET draft_id = ? WHERE draft_id = ? AND owner_id = ? AND origin = ? AND name IN (?)', [$draft, self::PENDING, $owner, self::PLAYER, $names]);
        }
    }

    /** Delete one pending piece (a newer picture under its name replaces it). */
    public function dropPending(int $owner, string $name): void
    {
        $this->db->execute('DELETE FROM ' . $this->db->table(self::TABLE) . ' WHERE name = ? AND draft_id = ? AND owner_id = ? AND origin = ?', [$name, self::PENDING, $owner, self::PLAYER]);
    }

    /** Delete pending pieces older than PENDING_TTL (no import took them); how many went. */
    public function sweepPending(?int $now = null): int
    {
        $t = $this->db->table(self::TABLE);
        $cut = gmdate('Y-m-d H:i:s', ($now ?? time()) - self::PENDING_TTL);
        $n = (int) $this->db->value("SELECT COUNT(*) FROM {$t} WHERE draft_id = ? AND origin = ? AND created_at < ?", [self::PENDING, self::PLAYER, $cut]);
        if ($n > 0) {
            $this->db->execute("DELETE FROM {$t} WHERE draft_id = ? AND origin = ? AND created_at < ?", [self::PENDING, self::PLAYER, $cut]);
        }
        return $n;
    }

    /** PURE: a player row's sha256 column when the picture's own hash is already another row's. */
    public static function playerKey(string $name, string $sha): string
    {
        return hash('sha256', 'player:' . $name . ':' . $sha);
    }

    /** Whether a moderator removed this picture (by its own hash, under any name). */
    public function removedPicture(string $sha): bool
    {
        $t = $this->db->table(self::TABLE);
        return $this->db->value("SELECT 1 FROM {$t} WHERE origin = ? AND (sha256 = ? OR meta LIKE ?) LIMIT 1", [self::REMOVED, $sha, '%"sha256":"' . $sha . '"%']) !== null;
    }

    /** A map's own uploads that count: how many and their kept bytes (2x and 3x). @return array{pieces: int, bytes: int} */
    public function usage(string $draft): array
    {
        $r = $this->db->row('SELECT COUNT(*) AS n, COALESCE(SUM(bytes + COALESCE(LENGTH(file3), 0)), 0) AS b FROM ' . $this->db->table(self::TABLE) . ' WHERE draft_id = ? AND origin = ?', [$draft, self::PLAYER]);
        return ['pieces' => (int) ($r['n'] ?? 0), 'bytes' => (int) ($r['b'] ?? 0)];
    }

    /** The names of a map's own uploads by its owner that may be placed (not removed), as name => true. @return array<string, bool> */
    public function ownedNames(string $draft, int $owner): array
    {
        $rows = $this->db->rows('SELECT name FROM ' . $this->db->table(self::TABLE) . ' WHERE draft_id = ? AND owner_id = ? AND origin = ?', [$draft, $owner, self::PLAYER]);
        return array_fill_keys(array_map(static fn (array $r): string => (string) $r['name'], $rows), true);
    }

    /** Every player upload (no bytes), removed ones too, newest first. @return list<array<string, mixed>> */
    public function players(int $limit = 500): array
    {
        $rows = $this->db->rows('SELECT ' . self::COLUMNS . ' FROM ' . $this->db->table(self::TABLE) . ' WHERE origin IN (?) ORDER BY created_at DESC, name LIMIT ' . max(1, min(2000, $limit)), [[self::PLAYER, self::REMOVED]]);
        return array_map(self::shape(...), $rows);
    }

    /** A player row's kept bytes by name (2x, or 3x), or null; never a removed row's. */
    public function playerFile(string $name, bool $three = false): ?string
    {
        $bytes = $this->db->value('SELECT ' . ($three ? 'file3' : 'file2') . ' FROM ' . $this->db->table(self::TABLE) . ' WHERE name = ? AND origin = ?', [$name, self::PLAYER]);
        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    /**
     * A moderator's removal of a player upload: its files emptied, origin "removed" (the map's asset
     * row still matches its meta, so the owner's saves go on; the play bundle leaves it out).
     * Returns the row as it was, or null when there is no player upload by that name.
     *
     * @return array<string, mixed>|null
     */
    public function remove(string $name): ?array
    {
        $row = $this->find($name);
        if ($row === null || $row['origin'] !== self::PLAYER) {
            return null;
        }
        $this->db->execute('UPDATE ' . $this->db->table(self::TABLE) . " SET origin = ?, file2 = '', file3 = NULL, bytes = 0 WHERE name = ? AND origin = ?", [self::REMOVED, $name, self::PLAYER]);
        return $row;
    }

    /** A kept asset's zone row (the provenance), by name, or null. @return array<string, mixed>|null */
    public function meta(string $name): ?array
    {
        $json = $this->db->value('SELECT meta FROM ' . $this->db->table(self::TABLE) . ' WHERE name = ?', [$name]);
        $row = is_string($json) ? json_decode($json, true) : null;
        return is_array($row) ? $row : null;
    }

    /** Metadata and report (no bytes) by sha256 or name, or null. @return array<string, mixed>|null */
    public function find(string $key): ?array
    {
        $col = preg_match('/^[0-9a-f]{64}$/', $key) === 1 ? 'sha256' : 'name';
        $r = $this->db->row('SELECT ' . self::COLUMNS . ' FROM ' . $this->db->table(self::TABLE) . " WHERE {$col} = ?", [$key]);
        return $r === null ? null : self::shape($r);
    }

    /** A draft's new art (no bytes), newest first. @return list<array<string, mixed>> */
    public function forDraft(string $draft): array
    {
        $rows = $this->db->rows('SELECT ' . self::COLUMNS . ' FROM ' . $this->db->table(self::TABLE) . ' WHERE draft_id = ? ORDER BY created_at DESC, name', [$draft]);
        return array_map(self::shape(...), $rows);
    }

    /** The kept bytes (2x, or 3x when asked and kept), or null. */
    public function file(string $sha, bool $three = false): ?string
    {
        $bytes = $this->db->value('SELECT ' . ($three ? 'file3' : 'file2') . ' FROM ' . $this->db->table(self::TABLE) . ' WHERE sha256 = ?', [$sha]);
        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    /**
     * Problems with a zone's new-art rows: each origin "new" or "player" row must be a kept asset's row exactly.
     * @return list<string>
     */
    public function checkZone(\stdClass $zone): array
    {
        $assets = $zone->assets ?? null;
        if (!$assets instanceof \stdClass) {
            return [];
        }
        $rows = [];
        foreach (get_object_vars($assets) as $name => $row) {
            if ($row instanceof \stdClass && in_array($row->origin ?? null, ['new', self::PLAYER], true)) {
                $rows[(string) $name] = $row;
            }
        }
        if ($rows === []) {
            return [];
        }
        $kept = [];
        foreach ($this->db->rows('SELECT name, meta FROM ' . $this->db->table(self::TABLE) . ' WHERE name IN (?)', [array_keys($rows)]) as $r) {
            $kept[(string) $r['name']] = (string) $r['meta'];
        }
        $bad = [];
        foreach ($rows as $name => $row) {
            if (!isset($kept[$name])) {
                $bad[] = "{$name} is marked as new art but never came in through asset intake.";
            } elseif (self::canonical(json_decode((string) json_encode($row), true)) !== self::canonical(json_decode($kept[$name], true))) {
                $bad[] = "{$name}'s provenance is set at intake and cannot be changed by an edit.";
            }
        }
        return $bad;
    }

    /** @return array<string, mixed> */
    private static function shape(array $r): array
    {
        return [
            'name' => (string) $r['name'],
            'sha256' => (string) $r['sha256'],
            'draft' => (string) $r['draft_id'],
            'origin' => (string) $r['origin'],
            'licence' => (string) $r['licence'],
            'owner' => (int) ($r['owner_id'] ?? 0),
            'asset' => json_decode((string) $r['meta'], true),
            'w' => (int) $r['width'],
            'h' => (int) $r['height'],
            'bytes' => (int) $r['bytes'],
            'has3x' => (int) ($r['bytes3'] ?? 0) > 0,
            'report' => json_decode((string) $r['report'], true),
            'createdBy' => (string) $r['created_by'],
            'createdAt' => SaveShape::time((string) $r['created_at']),
            'url' => BuilderArt::PATH . $r['sha256'],
        ];
    }

    /** The same JSON whatever order the keys came in. */
    private static function canonical(mixed $v): string
    {
        $sort = static function (mixed $v) use (&$sort): mixed {
            if (!is_array($v)) {
                return is_float($v) && floor($v) === $v && abs($v) < 1e15 ? (int) $v : $v;
            }
            $v = array_map($sort, $v);
            if (!array_is_list($v)) {
                ksort($v, SORT_STRING);
            }
            return $v;
        };
        return self::json($sort($v));
    }

    private static function json(mixed $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
