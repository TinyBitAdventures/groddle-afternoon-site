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
use Minn\Json;
use Minn\RestError;

/**
 * Save diagnostics and error log (#1792 follow-up): collects BOTH server-side save blocks/errors
 * (recorded directly by MultiplayerSave::read / write after any rolled-back transaction) and
 * client-side load/write/serialize failures reported quietly by the game (POST /groddle/v1/save-errors).
 *
 * Surfaced in /console/server/ (console/server.js) and polled by /groddle-check via
 * GET /groddle/v1/admin/save-errors?days=7 (or ?after=<id>).
 *
 * Privacy: keeps only technical diagnostics (error kind, HTTP status, code, message, save byte size,
 * save version, build, device/UA, street TSID) — never save contents, chat, or email addresses.
 */
final readonly class SaveErrors
{
    public const TABLE = 'groddle_save_errors';
    public const ADMIN = 'manage_options';
    public const PER_HOUR = 30;
    public const KEEP_DAYS = 90;
    public const PAGE_MAX = 200;

    public const CLIENT_KINDS = [
        'boot_load_failed',
        'boot_invalid_save',
        'write_failed',
        'write_timeout',
        'serialize_failed',
    ];

    private const CRITICAL_KINDS = [
        'corrupt_read',
        'regression_blocked',
        'version0_blocked',
        'boot_invalid_save',
    ];

    private const WARN_KINDS = [
        'write_conflict',
        'write_elsewhere',
        'write_outdated',
    ];

    public function __construct(private Seams $minn)
    {
    }

    /** Classify a save error kind into critical | error | warn. */
    public static function severityFor(string $kind): string
    {
        if (in_array($kind, self::CRITICAL_KINDS, true)) {
            return 'critical';
        }
        if (in_array($kind, self::WARN_KINDS, true)) {
            return 'warn';
        }
        return 'error';
    }

    /** Clean a single-line bounded string for diagnostic storage. */
    private static function cleanText(mixed $value, int $max): string
    {
        if (!is_string($value)) {
            return '';
        }
        $clean = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value));
        return strlen($clean) > $max ? substr($clean, 0, $max) : $clean;
    }

    /** Clean an optional flat debug detail map (scalar values only, bounded JSON). */
    private static function cleanDetail(mixed $raw): ?string
    {
        if (!is_array($raw)) {
            return null;
        }
        $out = [];
        foreach ($raw as $k => $v) {
            if (!is_string($k) || preg_match('/^[a-zA-Z0-9_.-]{1,32}$/', $k) !== 1) {
                continue;
            }
            if (is_bool($v) || is_int($v) || is_float($v)) {
                $out[$k] = $v;
            } elseif (is_string($v)) {
                $s = self::cleanText($v, 160);
                if ($s !== '') {
                    $out[$k] = $s;
                }
            }
            if (count($out) >= 16) {
                break;
            }
        }
        if ($out === []) {
            return null;
        }
        $json = (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return strlen($json) <= 1000 ? $json : substr($json, 0, 1000);
    }

    /**
     * Validate and normalize a client POST /groddle/v1/save-errors payload.
     * Returns null when the kind is not recognized.
     *
     * @return array<string, mixed>|null
     */
    public static function sanitizeClientPayload(array $body, string $ua = ''): ?array
    {
        $kind = is_string($body['kind'] ?? null) ? trim($body['kind']) : '';
        if (!in_array($kind, self::CLIENT_KINDS, true)) {
            return null;
        }
        $status = is_numeric($body['status'] ?? null) ? max(0, min(599, (int) $body['status'])) : 0;
        $saveBytes = is_numeric($body['saveBytes'] ?? null) ? max(0, min(50_000_000, (int) $body['saveBytes'])) : 0;
        $version = is_numeric($body['version'] ?? null) ? max(0, min(2_000_000_000, (int) $body['version'])) : 0;
        $browser = self::cleanText($body['browser'] ?? $ua, 160);
        $severity = self::severityFor($kind);
        // Single transient write retries (e.g., one-off Cloudflare 520 or mobile blip that heals on retry)
        // are logged as warn; persistent failures (failures >= 2) or 4xx rejections remain error.
        if (
            in_array($kind, ['write_failed', 'write_timeout'], true)
            && is_array($body['detail'] ?? null)
            && is_numeric($body['detail']['failures'] ?? null)
            && (int) $body['detail']['failures'] === 1
            && ($status === 0 || $status >= 500)
        ) {
            $severity = 'warn';
        }
        return [
            'source' => 'client',
            'kind' => $kind,
            'severity' => $severity,
            'http_status' => $status,
            'code' => self::cleanText($body['code'] ?? '', 48),
            'message' => self::cleanText($body['message'] ?? '', 300),
            'save_bytes' => $saveBytes,
            'version' => $version,
            'build' => self::cleanBuild($body['build'] ?? ''),
            'browser' => $browser,
            'detail' => self::cleanDetail($body['detail'] ?? null),
        ];
    }

    /** Extract a build id string from either a plain string or a SaveShape `{id, at}` object. */
    public static function cleanBuild(mixed $v): string
    {
        if (is_array($v)) {
            $v = $v['id'] ?? '';
        }
        return self::cleanText($v, 32);
    }

    /**
     * Best-effort server-side recorder (must be called OUTSIDE rolled-back transactions).
     * Never throws — logging must never interfere with gameplay or error responses.
     */
    public static function record(Db $db, array $event): int
    {
        try {
            $table = $db->table(self::TABLE);
            $now = time();
            $kind = self::cleanText($event['kind'] ?? 'unknown', 32) ?: 'unknown';
            $source = ($event['source'] ?? 'server') === 'client' ? 'client' : 'server';
            $severity = in_array($event['severity'] ?? '', ['critical', 'error', 'warn'], true)
                ? (string) $event['severity']
                : self::severityFor($kind);
            $detail = is_string($event['detail'] ?? null)
                ? substr($event['detail'], 0, 1000)
                : self::cleanDetail($event['detail'] ?? null);
            $db->execute(
                "INSERT INTO {$table} (at, user_id, source, kind, severity, http_status, code, message, save_bytes, version, build, browser, detail) "
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    gmdate('Y-m-d H:i:s', $now),
                    max(0, (int) ($event['user_id'] ?? 0)),
                    $source,
                    $kind,
                    $severity,
                    max(0, min(599, (int) ($event['http_status'] ?? 0))),
                    self::cleanText($event['code'] ?? '', 48),
                    self::cleanText($event['message'] ?? '', 300),
                    max(0, (int) ($event['save_bytes'] ?? 0)),
                    max(0, (int) ($event['version'] ?? 0)),
                    self::cleanBuild($event['build'] ?? ''),
                    self::cleanText($event['browser'] ?? '', 160),
                    $detail,
                ],
            );
            $id = (int) $db->insertId();
            if (random_int(1, 50) === 1) {
                $db->execute("DELETE FROM {$table} WHERE at < ? LIMIT 1000", [gmdate('Y-m-d H:i:s', $now - self::KEEP_DAYS * 86400)]);
            }
            return $id;
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Client-side quiet save failure report (rate-limited per player). */
    #[Route(Method::Post, '/groddle/v1/save-errors', policy: new Policy(Access::SignedIn))]
    public function report(Request $request): Response
    {
        $user = (int) $this->minn->reader->userId;
        if ($user <= 0) {
            throw new RestError('groddle_save_error_signed_out', 'Sign in first.', 401);
        }
        $ua = (string) ($request->header('user-agent') ?? ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $clean = self::sanitizeClientPayload($request->json(), $ua);
        if ($clean === null) {
            throw new RestError('groddle_save_error_kind', 'Unrecognized save error kind.', 400);
        }
        $db = $this->minn->db;
        $table = $db->table(self::TABLE);
        $recent = (int) $db->value(
            "SELECT COUNT(*) FROM {$table} WHERE user_id = ? AND source = 'client' AND at > ?",
            [$user, gmdate('Y-m-d H:i:s', time() - 3600)],
        );
        if ($recent >= self::PER_HOUR) {
            throw new RestError('groddle_save_error_limit', 'Too many save diagnostics this hour.', 429);
        }
        $clean['user_id'] = $user;
        $id = self::record($db, $clean);
        return Response::json(['status' => 'noted', 'id' => $id], 201);
    }

    /** Administrator feed for /console/server/ and /groddle-check. */
    #[Route(Method::Get, '/groddle/v1/admin/save-errors', policy: new Policy(Access::Cap, self::ADMIN))]
    public function list(Request $request): Response
    {
        $db = $this->minn->db;
        $table = $db->table(self::TABLE);
        $chars = $db->table(Characters::TABLE);
        $saves = $db->table(MultiplayerSave::TABLE);

        $daysRaw = (string) ($request->query('days') ?? '7');
        $days = ctype_digit($daysRaw) ? max(1, min(90, (int) $daysRaw)) : 7;
        $limitRaw = (string) ($request->query('limit') ?? '100');
        $limit = ctype_digit($limitRaw) ? max(1, min(self::PAGE_MAX, (int) $limitRaw)) : 100;
        $afterRaw = (string) ($request->query('after') ?? '0');
        $after = ctype_digit($afterRaw) ? (int) $afterRaw : 0;
        $sev = (string) ($request->query('severity') ?? 'all');

        $now = time();
        $since = gmdate('Y-m-d H:i:s', $now - $days * 86400);
        $since24 = gmdate('Y-m-d H:i:s', $now - 86400);

        $agg24 = $db->row(
            "SELECT COUNT(*) AS total, SUM(severity = 'critical') AS critical, SUM(severity = 'error') AS errors, "
            . "SUM(severity = 'warn') AS warns, COUNT(DISTINCT CASE WHEN user_id > 0 THEN user_id END) AS players "
            . "FROM {$table} WHERE at >= ?",
            [$since24],
        ) ?: [];

        $aggWin = $db->row(
            "SELECT COUNT(*) AS total, SUM(severity = 'critical') AS critical, SUM(severity = 'error') AS errors, "
            . "SUM(severity = 'warn') AS warns, COUNT(DISTINCT CASE WHEN user_id > 0 THEN user_id END) AS players "
            . "FROM {$table} WHERE at >= ?",
            [$since],
        ) ?: [];

        $byKindRows = $db->rows(
            "SELECT kind, COUNT(*) AS n FROM {$table} WHERE at >= ? GROUP BY kind ORDER BY n DESC LIMIT 20",
            [$since],
        );
        $byKind = [];
        foreach ($byKindRows as $kr) {
            $byKind[(string) $kr['kind']] = (int) $kr['n'];
        }

        $where = [];
        $params = [];
        if ($after > 0) {
            $where[] = 'e.id > ?';
            $params[] = $after;
        } else {
            $where[] = 'e.at >= ?';
            $params[] = $since;
        }
        if ($sev === 'errors') {
            $where[] = "e.severity IN ('critical', 'error')";
        } elseif ($sev === 'warn') {
            $where[] = "e.severity = 'warn'";
        } elseif ($sev === 'critical') {
            $where[] = "e.severity = 'critical'";
        }
        $order = $after > 0 ? 'e.id ASC' : 'e.id DESC';
        $rows = $db->rows(
            "SELECT e.id, e.at, e.user_id, c.name AS player_name, e.source, e.kind, e.severity, e.http_status, e.code, "
            . "e.message, e.save_bytes, e.version, e.build, e.browser, e.detail "
            . "FROM {$table} e LEFT JOIN {$chars} c ON c.user_id = e.user_id "
            . 'WHERE ' . implode(' AND ', $where) . " ORDER BY {$order} LIMIT {$limit}",
            $params,
        );

        $events = [];
        $maxId = $after;
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            if ($id > $maxId) {
                $maxId = $id;
            }
            $uid = (int) $r['user_id'];
            $events[] = [
                'id' => $id,
                'at' => SaveShape::time((string) $r['at']),
                'player' => $uid > 0 ? ['id' => $uid, 'name' => (string) ($r['player_name'] ?: "#{$uid}")] : null,
                'source' => (string) $r['source'],
                'kind' => (string) $r['kind'],
                'severity' => (string) $r['severity'],
                'httpStatus' => (int) $r['http_status'],
                'code' => (string) $r['code'],
                'message' => (string) $r['message'],
                'saveBytes' => (int) $r['save_bytes'],
                'version' => (int) $r['version'],
                'build' => (string) $r['build'],
                'browser' => (string) $r['browser'],
                'detail' => is_string($r['detail'] ?? null) && $r['detail'] !== '' ? Json::decode($r['detail'], or: null) : null,
            ];
        }

        $bigRows = $db->rows(
            "SELECT s.user_id, c.name AS player_name, s.level, LENGTH(s.data) AS bytes, s.version, s.updated_at "
            . "FROM {$saves} s LEFT JOIN {$chars} c ON c.user_id = s.user_id "
            . 'ORDER BY LENGTH(s.data) DESC LIMIT 10',
        );
        $largest = [];
        foreach ($bigRows as $b) {
            $uid = (int) $b['user_id'];
            $largest[] = [
                'player' => ['id' => $uid, 'name' => (string) ($b['player_name'] ?: "#{$uid}")],
                'level' => $b['level'] === null ? null : (int) $b['level'],
                'bytes' => (int) $b['bytes'],
                'version' => (int) $b['version'],
                'updatedAt' => SaveShape::time((string) $b['updated_at']),
            ];
        }

        return Response::json([
            'days' => $days,
            'since' => SaveShape::time($since),
            'maxId' => $maxId,
            'last24h' => [
                'total' => (int) ($agg24['total'] ?? 0),
                'critical' => (int) ($agg24['critical'] ?? 0),
                'error' => (int) ($agg24['errors'] ?? 0),
                'warn' => (int) ($agg24['warns'] ?? 0),
                'players' => (int) ($agg24['players'] ?? 0),
            ],
            'summary' => [
                'total' => (int) ($aggWin['total'] ?? 0),
                'critical' => (int) ($aggWin['critical'] ?? 0),
                'error' => (int) ($aggWin['errors'] ?? 0),
                'warn' => (int) ($aggWin['warns'] ?? 0),
                'players' => (int) ($aggWin['players'] ?? 0),
                'byKind' => (object) $byKind,
            ],
            'largestSaves' => $largest,
            'events' => $events,
        ]);
    }
}
