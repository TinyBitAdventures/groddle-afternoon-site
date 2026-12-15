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

/**
 * Local/administrator Explainer decision studio API (/explainer, AdminExplainerPage).
 *
 * Backs visual decision rounds, interactive option selection, autosaved direction
 * notes, and an immutable decision history log in the local MariaDB database:
 *   groddle_explainer_rounds
 *   groddle_explainer_calls
 *   groddle_explainer_history
 *
 * All REST routes require manage_options (administrators only).
 */
final readonly class AdminExplainer
{
    public const ADMIN = 'manage_options';
    public const ROUNDS_TABLE = 'groddle_explainer_rounds';
    public const CALLS_TABLE = 'groddle_explainer_calls';
    public const HISTORY_TABLE = 'groddle_explainer_history';

    public const ROUND_STATUSES = ['open', 'decided', 'built', 'archived'];
    public const CALL_STATUSES = ['open', 'decided', 'built', 'skipped'];

    public function __construct(private Seams $minn)
    {
    }

    /** Ensure the three explainer tables exist (safe idempotent DDL matching minn.json). */
    public static function ensureTables(Db $db): void
    {
        $rounds = $db->table(self::ROUNDS_TABLE);
        $calls = $db->table(self::CALLS_TABLE);
        $history = $db->table(self::HISTORY_TABLE);

        $db->execute(
            "CREATE TABLE IF NOT EXISTS {$rounds} ("
            . "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,"
            . "slug varchar(80) NOT NULL,"
            . "title varchar(160) NOT NULL,"
            . "summary text NULL,"
            . "status varchar(20) NOT NULL DEFAULT 'open',"
            . "notes mediumtext NULL,"
            . "created_at datetime NOT NULL,"
            . "updated_at datetime NOT NULL,"
            . "PRIMARY KEY (id),"
            . "UNIQUE KEY slug (slug),"
            . "KEY status_created (status, created_at)"
            . ") DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $db->execute(
            "CREATE TABLE IF NOT EXISTS {$calls} ("
            . "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,"
            . "round_id bigint(20) unsigned NOT NULL,"
            . "sort_order int(11) NOT NULL DEFAULT 0,"
            . "title varchar(200) NOT NULL,"
            . "tag varchar(60) NOT NULL DEFAULT '',"
            . "size varchar(40) NOT NULL DEFAULT '',"
            . "refs_json text NULL,"
            . "happening mediumtext NULL,"
            . "found mediumtext NULL,"
            . "options_json mediumtext NOT NULL,"
            . "recommended varchar(16) NOT NULL DEFAULT '',"
            . "chosen varchar(16) NOT NULL DEFAULT '',"
            . "notes mediumtext NULL,"
            . "status varchar(20) NOT NULL DEFAULT 'open',"
            . "decided_by bigint(20) unsigned NOT NULL DEFAULT 0,"
            . "decided_at datetime NULL,"
            . "updated_at datetime NOT NULL,"
            . "PRIMARY KEY (id),"
            . "KEY round_sort (round_id, sort_order),"
            . "KEY status (status)"
            . ") DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $db->execute(
            "CREATE TABLE IF NOT EXISTS {$history} ("
            . "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,"
            . "round_id bigint(20) unsigned NOT NULL,"
            . "call_id bigint(20) unsigned NOT NULL DEFAULT 0,"
            . "actor_id bigint(20) unsigned NOT NULL DEFAULT 0,"
            . "actor_name varchar(80) NOT NULL DEFAULT '',"
            . "action varchar(40) NOT NULL,"
            . "prev_chosen varchar(16) NOT NULL DEFAULT '',"
            . "next_chosen varchar(16) NOT NULL DEFAULT '',"
            . "notes mediumtext NULL,"
            . "created_at datetime NOT NULL,"
            . "PRIMARY KEY (id),"
            . "KEY round_at (round_id, created_at),"
            . "KEY call_at (call_id, created_at)"
            . ") DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    private function actor(): array
    {
        $user = $this->minn->user();
        if ($user === null) {
            return [0, 'admin'];
        }
        $name = trim((string) ($user->displayName !== '' ? $user->displayName : $user->login));
        return [$user->id, $name !== '' ? $name : 'admin'];
    }

    private static function nowSql(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private static function iso(?string $sql): ?string
    {
        if ($sql === null || $sql === '' || str_starts_with($sql, '0000-00-00')) {
            return null;
        }
        return str_replace(' ', 'T', $sql) . 'Z';
    }

    public static function cleanSlug(string $raw): string
    {
        $s = strtolower(trim($raw));
        $s = (string) preg_replace('/[^a-z0-9]+/', '-', $s);
        $s = trim($s, '-');
        if ($s === '') {
            $s = 'round-' . gmdate('Ymd-His');
        }
        return substr($s, 0, 80);
    }

    private static function cleanStatus(mixed $raw, array $allowed, string $fallback): string
    {
        $s = is_string($raw) ? strtolower(trim($raw)) : '';
        return in_array($s, $allowed, true) ? $s : $fallback;
    }

    private static function cleanOptionKey(mixed $raw): string
    {
        if (!is_string($raw)) {
            return '';
        }
        $s = trim($raw);
        if ($s === '') {
            return '';
        }
        $low = strtolower($s);
        if ($low === 'custom' || $low === 'defer') {
            return $low;
        }
        $up = strtoupper($s);
        return preg_match('/^[A-Z0-9]{1,8}$/', $up) === 1 ? $up : '';
    }

    /** @return list<array{key:string,title:string,body:string,recommended:bool}> */
    private static function cleanOptions(mixed $raw, string &$recommended): array
    {
        $out = [];
        if (!is_array($raw)) {
            return $out;
        }
        $seen = [];
        foreach ($raw as $idx => $opt) {
            if (!is_array($opt)) {
                continue;
            }
            $key = self::cleanOptionKey($opt['key'] ?? chr(65 + min(25, (int) $idx)));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $rec = !empty($opt['recommended']) || ($recommended !== '' && $recommended === $key);
            if ($rec && $recommended === '') {
                $recommended = $key;
            }
            $out[] = [
                'key' => $key,
                'title' => trim((string) ($opt['title'] ?? '')),
                'body' => trim((string) ($opt['body'] ?? '')),
                'recommended' => $rec,
            ];
        }
        return $out;
    }

    /** @return list<string> */
    private static function cleanRefs(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $r) {
            $s = trim((string) $r);
            if ($s !== '' && !in_array($s, $out, true)) {
                $out[] = mb_substr($s, 0, 32, 'UTF-8');
            }
        }
        return array_slice($out, 0, 12);
    }

    private static function recordHistory(
        Db $db,
        int $roundId,
        int $callId,
        int $actorId,
        string $actorName,
        string $action,
        string $prevChosen,
        string $nextChosen,
        ?string $notes
    ): void {
        $history = $db->table(self::HISTORY_TABLE);
        $now = self::nowSql();

        // Coalesce consecutive note-only autosaves from the same actor within 120s so typing doesn't spam history.
        if ($action === 'note' || $action === 'round_note') {
            $recent = $db->row(
                "SELECT id, created_at FROM {$history} WHERE round_id = ? AND call_id = ? AND actor_id = ? AND action = ? ORDER BY id DESC LIMIT 1",
                [$roundId, $callId, $actorId, $action]
            );
            if ($recent !== null) {
                $age = time() - (int) strtotime((string) $recent['created_at'] . ' UTC');
                if ($age >= 0 && $age <= 120) {
                    $db->execute(
                        "UPDATE {$history} SET notes = ?, created_at = ? WHERE id = ?",
                        [$notes, $now, (int) $recent['id']]
                    );
                    return;
                }
            }
        }

        $db->execute(
            "INSERT INTO {$history} (round_id, call_id, actor_id, actor_name, action, prev_chosen, next_chosen, notes, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$roundId, $callId, $actorId, mb_substr($actorName, 0, 80, 'UTF-8'), $action, $prevChosen, $nextChosen, $notes, $now]
        );
    }

    /** @return array<string,mixed> */
    private static function formatCall(array $row, int $historyCount = 0): array
    {
        $refs = json_decode((string) ($row['refs_json'] ?? '[]'), true);
        $options = json_decode((string) ($row['options_json'] ?? '[]'), true);
        return [
            'id' => (int) $row['id'],
            'roundId' => (int) $row['round_id'],
            'sortOrder' => (int) $row['sort_order'],
            'title' => (string) $row['title'],
            'tag' => (string) ($row['tag'] ?? ''),
            'size' => (string) ($row['size'] ?? ''),
            'refs' => is_array($refs) ? array_values($refs) : [],
            'happening' => (string) ($row['happening'] ?? ''),
            'found' => (string) ($row['found'] ?? ''),
            'options' => is_array($options) ? array_values($options) : [],
            'recommended' => (string) ($row['recommended'] ?? ''),
            'chosen' => (string) ($row['chosen'] ?? ''),
            'notes' => (string) ($row['notes'] ?? ''),
            'status' => (string) ($row['status'] ?? 'open'),
            'decidedBy' => (int) ($row['decided_by'] ?? 0),
            'decidedAt' => self::iso(isset($row['decided_at']) ? (string) $row['decided_at'] : null),
            'updatedAt' => self::iso((string) ($row['updated_at'] ?? '')),
            'historyCount' => $historyCount,
        ];
    }

    /** @return array<string,mixed> */
    private static function formatHistory(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'roundId' => (int) $row['round_id'],
            'roundSlug' => isset($row['round_slug']) ? (string) $row['round_slug'] : '',
            'roundTitle' => isset($row['round_title']) ? (string) $row['round_title'] : '',
            'callId' => (int) $row['call_id'],
            'callTitle' => isset($row['call_title']) ? (string) $row['call_title'] : '',
            'actorId' => (int) $row['actor_id'],
            'actorName' => (string) ($row['actor_name'] ?? ''),
            'action' => (string) ($row['action'] ?? ''),
            'prevChosen' => (string) ($row['prev_chosen'] ?? ''),
            'nextChosen' => (string) ($row['next_chosen'] ?? ''),
            'notes' => (string) ($row['notes'] ?? ''),
            'at' => self::iso((string) ($row['created_at'] ?? '')),
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function listRounds(Db $db, string $status = 'all', string $q = ''): array
    {
        self::ensureTables($db);
        $roundsTable = $db->table(self::ROUNDS_TABLE);
        $callsTable = $db->table(self::CALLS_TABLE);

        $where = [];
        $params = [];
        $statusClean = strtolower(trim($status));
        if ($statusClean !== '' && $statusClean !== 'all' && in_array($statusClean, self::ROUND_STATUSES, true)) {
            $where[] = 'r.status = ?';
            $params[] = $statusClean;
        }
        $qClean = trim($q);
        if ($qClean !== '') {
            $like = '%' . $qClean . '%';
            $where[] = "(r.title LIKE ? OR r.summary LIKE ? OR r.notes LIKE ? OR EXISTS (SELECT 1 FROM {$callsTable} c WHERE c.round_id = r.id AND (c.title LIKE ? OR c.refs_json LIKE ? OR c.notes LIKE ? OR c.happening LIKE ?)))";
            array_push($params, $like, $like, $like, $like, $like, $like, $like);
        }
        $sql = "SELECT r.* FROM {$roundsTable} r"
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . " ORDER BY FIELD(r.status, 'open', 'decided', 'built', 'archived'), r.created_at DESC, r.id DESC LIMIT 200";
        $rows = $db->rows($sql, $params);
        if (!$rows) {
            return [];
        }

        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $countsRaw = $db->rows(
            "SELECT round_id, status, COUNT(*) AS n, SUM(CASE WHEN chosen <> '' THEN 1 ELSE 0 END) AS picked FROM {$callsTable} WHERE round_id IN ({$placeholders}) GROUP BY round_id, status",
            $ids
        );
        $countsByRound = [];
        foreach ($countsRaw as $c) {
            $rid = (int) $c['round_id'];
            $countsByRound[$rid] ??= ['total' => 0, 'open' => 0, 'decided' => 0, 'built' => 0, 'skipped' => 0, 'picked' => 0];
            $st = (string) $c['status'];
            $n = (int) $c['n'];
            $countsByRound[$rid]['total'] += $n;
            $countsByRound[$rid]['picked'] += (int) $c['picked'];
            if (isset($countsByRound[$rid][$st])) {
                $countsByRound[$rid][$st] += $n;
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $rid = (int) $r['id'];
            $out[] = [
                'id' => $rid,
                'slug' => (string) $r['slug'],
                'title' => (string) $r['title'],
                'summary' => (string) ($r['summary'] ?? ''),
                'status' => (string) $r['status'],
                'notes' => (string) ($r['notes'] ?? ''),
                'createdAt' => self::iso((string) $r['created_at']),
                'updatedAt' => self::iso((string) $r['updated_at']),
                'counts' => $countsByRound[$rid] ?? ['total' => 0, 'open' => 0, 'decided' => 0, 'built' => 0, 'skipped' => 0, 'picked' => 0],
            ];
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public static function getRound(Db $db, int|string $idOrSlug): ?array
    {
        self::ensureTables($db);
        $roundsTable = $db->table(self::ROUNDS_TABLE);
        $callsTable = $db->table(self::CALLS_TABLE);
        $historyTable = $db->table(self::HISTORY_TABLE);

        $row = is_int($idOrSlug) || ctype_digit((string) $idOrSlug)
            ? $db->row("SELECT * FROM {$roundsTable} WHERE id = ?", [(int) $idOrSlug])
            : $db->row("SELECT * FROM {$roundsTable} WHERE slug = ?", [self::cleanSlug((string) $idOrSlug)]);
        if ($row === null) {
            return null;
        }
        $rid = (int) $row['id'];
        $callRows = $db->rows("SELECT * FROM {$callsTable} WHERE round_id = ? ORDER BY sort_order ASC, id ASC", [$rid]);
        $histCountsRaw = $db->rows(
            "SELECT call_id, COUNT(*) AS n FROM {$historyTable} WHERE round_id = ? AND call_id > 0 GROUP BY call_id",
            [$rid]
        );
        $histCounts = [];
        foreach ($histCountsRaw as $h) {
            $histCounts[(int) $h['call_id']] = (int) $h['n'];
        }
        $calls = [];
        $counts = ['total' => 0, 'open' => 0, 'decided' => 0, 'built' => 0, 'skipped' => 0, 'picked' => 0];
        foreach ($callRows as $c) {
            $cid = (int) $c['id'];
            $formatted = self::formatCall($c, $histCounts[$cid] ?? 0);
            $calls[] = $formatted;
            $counts['total']++;
            if ($formatted['chosen'] !== '') {
                $counts['picked']++;
            }
            if (isset($counts[$formatted['status']])) {
                $counts[$formatted['status']]++;
            }
        }
        $recentHist = $db->rows(
            "SELECT h.*, c.title AS call_title, r.slug AS round_slug, r.title AS round_title"
            . " FROM {$historyTable} h"
            . " LEFT JOIN {$callsTable} c ON c.id = h.call_id"
            . " LEFT JOIN {$roundsTable} r ON r.id = h.round_id"
            . " WHERE h.round_id = ? ORDER BY h.id DESC LIMIT 60",
            [$rid]
        );
        return [
            'id' => $rid,
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'summary' => (string) ($row['summary'] ?? ''),
            'status' => (string) $row['status'],
            'notes' => (string) ($row['notes'] ?? ''),
            'createdAt' => self::iso((string) $row['created_at']),
            'updatedAt' => self::iso((string) $row['updated_at']),
            'counts' => $counts,
            'calls' => $calls,
            'history' => array_map([self::class, 'formatHistory'], $recentHist),
        ];
    }

    /**
     * Create a new round (or update an existing round by slug, preserving existing decisions when calls match by sort_order/title).
     * @return array<string,mixed>
     */
    public static function upsertRound(Db $db, array $payload, int $actorId = 0, string $actorName = 'agent'): array
    {
        self::ensureTables($db);
        $roundsTable = $db->table(self::ROUNDS_TABLE);
        $callsTable = $db->table(self::CALLS_TABLE);

        $title = trim((string) ($payload['title'] ?? ''));
        if ($title === '') {
            throw new RestError('groddle_explainer_title', 'A round needs a title.', 422);
        }
        $title = mb_substr($title, 0, 160, 'UTF-8');
        $slug = self::cleanSlug((string) ($payload['slug'] ?? $title));
        $summary = trim((string) ($payload['summary'] ?? ''));
        $status = self::cleanStatus($payload['status'] ?? 'open', self::ROUND_STATUSES, 'open');
        $roundNotes = isset($payload['notes']) ? trim((string) $payload['notes']) : null;
        $now = self::nowSql();

        $existing = $db->row("SELECT * FROM {$roundsTable} WHERE slug = ?", [$slug]);
        if ($existing === null) {
            $db->execute(
                "INSERT INTO {$roundsTable} (slug, title, summary, status, notes, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
                [$slug, $title, $summary, $status, $roundNotes ?? '', $now, $now]
            );
            $roundId = $db->insertId();
            self::recordHistory($db, $roundId, 0, $actorId, $actorName, 'created_round', '', $status, $title);
        } else {
            $roundId = (int) $existing['id'];
            $db->execute(
                "UPDATE {$roundsTable} SET title = ?, summary = ?, status = ?, notes = ?, updated_at = ? WHERE id = ?",
                [
                    $title,
                    $summary !== '' ? $summary : (string) ($existing['summary'] ?? ''),
                    isset($payload['status']) ? $status : (string) $existing['status'],
                    $roundNotes !== null ? $roundNotes : (string) ($existing['notes'] ?? ''),
                    $now,
                    $roundId,
                ]
            );
        }

        if (isset($payload['calls']) && is_array($payload['calls'])) {
            $existingCalls = $db->rows("SELECT * FROM {$callsTable} WHERE round_id = ? ORDER BY sort_order ASC, id ASC", [$roundId]);
            $byTitle = [];
            foreach ($existingCalls as $ec) {
                $byTitle[strtolower(trim((string) $ec['title']))] = $ec;
            }

            foreach ($payload['calls'] as $idx => $c) {
                if (!is_array($c)) {
                    continue;
                }
                $cTitle = mb_substr(trim((string) ($c['title'] ?? '')), 0, 200, 'UTF-8');
                if ($cTitle === '') {
                    continue;
                }
                $sortOrder = isset($c['sortOrder']) ? (int) $c['sortOrder'] : ($idx + 1);
                $tag = mb_substr(trim((string) ($c['tag'] ?? '')), 0, 60, 'UTF-8');
                $size = mb_substr(trim((string) ($c['size'] ?? '')), 0, 40, 'UTF-8');
                $refsJson = (string) json_encode(self::cleanRefs($c['refs'] ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $happening = trim((string) ($c['happening'] ?? ''));
                $found = trim((string) ($c['found'] ?? ''));
                $recommended = self::cleanOptionKey($c['recommended'] ?? '');
                $options = self::cleanOptions($c['options'] ?? [], $recommended);
                $optionsJson = (string) json_encode($options, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                $match = $byTitle[strtolower($cTitle)] ?? null;
                if ($match === null) {
                    $chosen = self::cleanOptionKey($c['chosen'] ?? '');
                    $cNotes = trim((string) ($c['notes'] ?? ''));
                    $cStatus = self::cleanStatus($c['status'] ?? ($chosen !== '' ? 'decided' : 'open'), self::CALL_STATUSES, 'open');
                    $decidedAt = ($chosen !== '' || $cStatus === 'built' || $cStatus === 'decided') ? $now : null;
                    $decidedBy = $decidedAt !== null ? $actorId : 0;
                    $db->execute(
                        "INSERT INTO {$callsTable} (round_id, sort_order, title, tag, size, refs_json, happening, found, options_json, recommended, chosen, notes, status, decided_by, decided_at, updated_at)"
                        . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                        [$roundId, $sortOrder, $cTitle, $tag, $size, $refsJson, $happening, $found, $optionsJson, $recommended, $chosen, $cNotes, $cStatus, $decidedBy, $decidedAt, $now]
                    );
                    $newCallId = $db->insertId();
                    if ($chosen !== '') {
                        self::recordHistory($db, $roundId, $newCallId, $actorId, $actorName, 'picked', '', $chosen, $cNotes !== '' ? $cNotes : null);
                    }
                } else {
                    // Update wording/options while preserving Austin's existing chosen/notes unless explicitly supplied.
                    $chosen = isset($c['chosen']) && $c['chosen'] !== '' ? self::cleanOptionKey($c['chosen']) : (string) $match['chosen'];
                    $cNotes = isset($c['notes']) && $c['notes'] !== '' ? trim((string) $c['notes']) : (string) ($match['notes'] ?? '');
                    $cStatus = isset($c['status']) ? self::cleanStatus($c['status'], self::CALL_STATUSES, (string) $match['status']) : (string) $match['status'];
                    $db->execute(
                        "UPDATE {$callsTable} SET sort_order = ?, tag = ?, size = ?, refs_json = ?, happening = ?, found = ?, options_json = ?, recommended = ?, chosen = ?, notes = ?, status = ?, updated_at = ? WHERE id = ?",
                        [$sortOrder, $tag, $size, $refsJson, $happening, $found, $optionsJson, $recommended, $chosen, $cNotes, $cStatus, $now, (int) $match['id']]
                    );
                }
            }
        }

        return self::getRound($db, $roundId) ?? [];
    }

    /** @return array<string,mixed>|null */
    public static function updateRound(Db $db, int $id, array $patch, int $actorId, string $actorName): ?array
    {
        self::ensureTables($db);
        $roundsTable = $db->table(self::ROUNDS_TABLE);
        $row = $db->row("SELECT * FROM {$roundsTable} WHERE id = ?", [$id]);
        if ($row === null) {
            return null;
        }
        $now = self::nowSql();
        $prevStatus = (string) $row['status'];
        $nextStatus = array_key_exists('status', $patch) ? self::cleanStatus($patch['status'], self::ROUND_STATUSES, $prevStatus) : $prevStatus;
        $prevNotes = (string) ($row['notes'] ?? '');
        $nextNotes = array_key_exists('notes', $patch) ? trim((string) $patch['notes']) : $prevNotes;
        $nextTitle = array_key_exists('title', $patch) && trim((string) $patch['title']) !== ''
            ? mb_substr(trim((string) $patch['title']), 0, 160, 'UTF-8')
            : (string) $row['title'];

        $db->execute(
            "UPDATE {$roundsTable} SET title = ?, status = ?, notes = ?, updated_at = ? WHERE id = ?",
            [$nextTitle, $nextStatus, $nextNotes, $now, $id]
        );

        if ($nextStatus !== $prevStatus) {
            self::recordHistory($db, $id, 0, $actorId, $actorName, 'round_status', $prevStatus, $nextStatus, null);
        }
        if ($nextNotes !== $prevNotes) {
            self::recordHistory($db, $id, 0, $actorId, $actorName, 'round_note', '', '', $nextNotes);
        }
        return self::getRound($db, $id);
    }

    /** @return array<string,mixed>|null */
    public static function acceptRecommended(Db $db, int $roundId, int $actorId, string $actorName): ?array
    {
        self::ensureTables($db);
        $roundsTable = $db->table(self::ROUNDS_TABLE);
        $callsTable = $db->table(self::CALLS_TABLE);
        $round = $db->row("SELECT * FROM {$roundsTable} WHERE id = ?", [$roundId]);
        if ($round === null) {
            return null;
        }
        $calls = $db->rows("SELECT * FROM {$callsTable} WHERE round_id = ? ORDER BY sort_order ASC, id ASC", [$roundId]);
        $now = self::nowSql();
        $picked = 0;
        foreach ($calls as $c) {
            $rec = (string) ($c['recommended'] ?? '');
            if ($rec === '' || (string) ($c['chosen'] ?? '') !== '' || (string) $c['status'] === 'built' || (string) $c['status'] === 'skipped') {
                continue;
            }
            $cid = (int) $c['id'];
            $db->execute(
                "UPDATE {$callsTable} SET chosen = ?, status = 'decided', decided_by = ?, decided_at = ?, updated_at = ? WHERE id = ?",
                [$rec, $actorId, $now, $now, $cid]
            );
            self::recordHistory($db, $roundId, $cid, $actorId, $actorName, 'accept_recommended', '', $rec, null);
            $picked++;
        }
        if ($picked > 0) {
            self::syncRoundStatus($db, $roundId, $now);
        }
        return self::getRound($db, $roundId);
    }

    /** @return array<string,mixed>|null */
    public static function updateCall(Db $db, int $callId, array $patch, int $actorId, string $actorName): ?array
    {
        self::ensureTables($db);
        $callsTable = $db->table(self::CALLS_TABLE);
        $roundsTable = $db->table(self::ROUNDS_TABLE);
        $row = $db->row("SELECT * FROM {$callsTable} WHERE id = ?", [$callId]);
        if ($row === null) {
            return null;
        }
        $roundId = (int) $row['round_id'];
        $now = self::nowSql();

        $prevChosen = (string) ($row['chosen'] ?? '');
        $nextChosen = array_key_exists('chosen', $patch) ? self::cleanOptionKey($patch['chosen']) : $prevChosen;

        $prevStatus = (string) ($row['status'] ?? 'open');
        if (array_key_exists('status', $patch)) {
            $nextStatus = self::cleanStatus($patch['status'], self::CALL_STATUSES, $prevStatus);
        } elseif ($nextChosen !== $prevChosen) {
            if ($nextChosen === '') {
                $nextStatus = 'open';
            } elseif ($nextChosen === 'defer') {
                $nextStatus = 'skipped';
            } elseif ($prevStatus === 'open' || $prevStatus === 'skipped') {
                $nextStatus = 'decided';
            } else {
                $nextStatus = $prevStatus;
            }
        } else {
            $nextStatus = $prevStatus;
        }

        $prevNotes = (string) ($row['notes'] ?? '');
        $nextNotes = array_key_exists('notes', $patch) ? (string) $patch['notes'] : $prevNotes;

        $decidedBy = (int) ($row['decided_by'] ?? 0);
        $decidedAt = isset($row['decided_at']) ? (string) $row['decided_at'] : null;
        if ($nextChosen !== $prevChosen) {
            if ($nextChosen !== '') {
                $decidedBy = $actorId;
                $decidedAt = $now;
            } else {
                $decidedBy = 0;
                $decidedAt = null;
            }
        }

        $db->execute(
            "UPDATE {$callsTable} SET chosen = ?, notes = ?, status = ?, decided_by = ?, decided_at = ?, updated_at = ? WHERE id = ?",
            [$nextChosen, $nextNotes, $nextStatus, $decidedBy, $decidedAt, $now, $callId]
        );

        if ($nextChosen !== $prevChosen) {
            self::recordHistory($db, $roundId, $callId, $actorId, $actorName, 'picked', $prevChosen, $nextChosen, $nextNotes !== '' ? $nextNotes : null);
        } elseif ($nextStatus !== $prevStatus) {
            self::recordHistory($db, $roundId, $callId, $actorId, $actorName, 'status', $prevStatus, $nextStatus, null);
        }
        if (trim($nextNotes) !== trim($prevNotes)) {
            self::recordHistory($db, $roundId, $callId, $actorId, $actorName, 'note', $nextChosen, $nextChosen, trim($nextNotes));
        }

        $db->execute("UPDATE {$roundsTable} SET updated_at = ? WHERE id = ?", [$now, $roundId]);
        self::syncRoundStatus($db, $roundId, $now);

        $updated = $db->row("SELECT * FROM {$callsTable} WHERE id = ?", [$callId]);
        $histCount = (int) $db->value("SELECT COUNT(*) FROM " . $db->table(self::HISTORY_TABLE) . " WHERE call_id = ?", [$callId]);
        return [
            'call' => self::formatCall($updated ?? $row, $histCount),
            'roundStatus' => (string) $db->value("SELECT status FROM {$roundsTable} WHERE id = ?", [$roundId]),
        ];
    }

    /** Auto-promote an open round to decided once all calls are resolved, or reopen if a call returns to open. */
    private static function syncRoundStatus(Db $db, int $roundId, string $now): void
    {
        $roundsTable = $db->table(self::ROUNDS_TABLE);
        $callsTable = $db->table(self::CALLS_TABLE);
        $current = (string) $db->value("SELECT status FROM {$roundsTable} WHERE id = ?", [$roundId]);
        if ($current === 'archived') {
            return;
        }
        $rows = $db->rows("SELECT status FROM {$callsTable} WHERE round_id = ?", [$roundId]);
        if (!$rows) {
            return;
        }
        $open = 0;
        $built = 0;
        $skipped = 0;
        foreach ($rows as $r) {
            $st = (string) $r['status'];
            if ($st === 'open') {
                $open++;
            } elseif ($st === 'built') {
                $built++;
            } elseif ($st === 'skipped') {
                $skipped++;
            }
        }
        $next = $current;
        if ($open > 0) {
            $next = 'open';
        } elseif ($built > 0 && $built + $skipped === count($rows)) {
            $next = 'built';
        } elseif ($current === 'open' || $current === 'built') {
            $next = 'decided';
        }
        if ($next !== $current) {
            $db->execute("UPDATE {$roundsTable} SET status = ?, updated_at = ? WHERE id = ?", [$next, $now, $roundId]);
        }
    }

    /** @return list<array<string,mixed>> */
    public static function callHistory(Db $db, int $callId): array
    {
        self::ensureTables($db);
        $historyTable = $db->table(self::HISTORY_TABLE);
        $callsTable = $db->table(self::CALLS_TABLE);
        $roundsTable = $db->table(self::ROUNDS_TABLE);
        $rows = $db->rows(
            "SELECT h.*, c.title AS call_title, r.slug AS round_slug, r.title AS round_title"
            . " FROM {$historyTable} h"
            . " LEFT JOIN {$callsTable} c ON c.id = h.call_id"
            . " LEFT JOIN {$roundsTable} r ON r.id = h.round_id"
            . " WHERE h.call_id = ? ORDER BY h.id DESC LIMIT 100",
            [$callId]
        );
        return array_map([self::class, 'formatHistory'], $rows);
    }

    /** @return list<array<string,mixed>> */
    public static function globalHistory(Db $db, int $limit = 120, string $q = ''): array
    {
        self::ensureTables($db);
        $historyTable = $db->table(self::HISTORY_TABLE);
        $callsTable = $db->table(self::CALLS_TABLE);
        $roundsTable = $db->table(self::ROUNDS_TABLE);
        $limit = max(1, min(300, $limit));
        $params = [];
        $where = '';
        $qClean = trim($q);
        if ($qClean !== '') {
            $like = '%' . $qClean . '%';
            $where = ' WHERE (r.title LIKE ? OR c.title LIKE ? OR c.refs_json LIKE ? OR h.notes LIKE ? OR h.actor_name LIKE ?)';
            $params = [$like, $like, $like, $like, $like];
        }
        $rows = $db->rows(
            "SELECT h.*, c.title AS call_title, r.slug AS round_slug, r.title AS round_title"
            . " FROM {$historyTable} h"
            . " LEFT JOIN {$callsTable} c ON c.id = h.call_id"
            . " LEFT JOIN {$roundsTable} r ON r.id = h.round_id"
            . $where
            . " ORDER BY h.id DESC LIMIT {$limit}",
            $params
        );
        return array_map([self::class, 'formatHistory'], $rows);
    }

    // —— REST Endpoints ——

    #[Route(Method::Get, '/groddle/v1/admin/explainer/rounds', policy: new Policy(Access::Cap, self::ADMIN))]
    public function roundsIndex(Request $request): Response
    {
        $status = (string) ($request->query('status') ?? 'all');
        $q = (string) ($request->query('q') ?? '');
        return Response::json([
            'rounds' => self::listRounds($this->minn->db, $status, $q),
        ])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, '/groddle/v1/admin/explainer/rounds/{id:\d+}', policy: new Policy(Access::Cap, self::ADMIN))]
    public function roundShow(Request $request, string $id): Response
    {
        $round = self::getRound($this->minn->db, (int) $id);
        if ($round === null) {
            throw new RestError('groddle_explainer_not_found', 'Round not found.', 404);
        }
        return Response::json(['round' => $round])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, '/groddle/v1/admin/explainer/rounds/slug/{slug:[a-z0-9-]+}', policy: new Policy(Access::Cap, self::ADMIN))]
    public function roundShowBySlug(Request $request, string $slug): Response
    {
        $round = self::getRound($this->minn->db, $slug);
        if ($round === null) {
            throw new RestError('groddle_explainer_not_found', 'Round not found.', 404);
        }
        return Response::json(['round' => $round])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, '/groddle/v1/admin/explainer/rounds', policy: new Policy(Access::Cap, self::ADMIN))]
    public function roundCreate(Request $request): Response
    {
        [$actorId, $actorName] = $this->actor();
        $body = $request->json();
        $round = self::upsertRound($this->minn->db, is_array($body) ? $body : [], $actorId, $actorName);
        return Response::json(['round' => $round], 201)->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Put, '/groddle/v1/admin/explainer/rounds/{id:\d+}', policy: new Policy(Access::Cap, self::ADMIN))]
    public function roundUpdate(Request $request, string $id): Response
    {
        [$actorId, $actorName] = $this->actor();
        $body = $request->json();
        $round = self::updateRound($this->minn->db, (int) $id, is_array($body) ? $body : [], $actorId, $actorName);
        if ($round === null) {
            throw new RestError('groddle_explainer_not_found', 'Round not found.', 404);
        }
        return Response::json(['round' => $round])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, '/groddle/v1/admin/explainer/rounds/{id:\d+}/accept-recommended', policy: new Policy(Access::Cap, self::ADMIN))]
    public function roundAcceptRecommended(Request $request, string $id): Response
    {
        [$actorId, $actorName] = $this->actor();
        $round = self::acceptRecommended($this->minn->db, (int) $id, $actorId, $actorName);
        if ($round === null) {
            throw new RestError('groddle_explainer_not_found', 'Round not found.', 404);
        }
        return Response::json(['round' => $round])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Put, '/groddle/v1/admin/explainer/calls/{id:\d+}', policy: new Policy(Access::Cap, self::ADMIN))]
    public function callUpdate(Request $request, string $id): Response
    {
        [$actorId, $actorName] = $this->actor();
        $body = $request->json();
        $out = self::updateCall($this->minn->db, (int) $id, is_array($body) ? $body : [], $actorId, $actorName);
        if ($out === null) {
            throw new RestError('groddle_explainer_not_found', 'Call not found.', 404);
        }
        return Response::json($out)->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, '/groddle/v1/admin/explainer/calls/{id:\d+}/history', policy: new Policy(Access::Cap, self::ADMIN))]
    public function callHistoryRoute(Request $request, string $id): Response
    {
        return Response::json([
            'history' => self::callHistory($this->minn->db, (int) $id),
        ])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, '/groddle/v1/admin/explainer/history', policy: new Policy(Access::Cap, self::ADMIN))]
    public function globalHistoryRoute(Request $request): Response
    {
        $limit = ctype_digit((string) ($request->query('limit') ?? '')) ? (int) $request->query('limit') : 120;
        $q = (string) ($request->query('q') ?? '');
        return Response::json([
            'history' => self::globalHistory($this->minn->db, $limit, $q),
        ])->withHeader('Cache-Control', 'no-store');
    }
}
