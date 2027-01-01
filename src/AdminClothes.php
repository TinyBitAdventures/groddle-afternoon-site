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
 * The Clothes tab of the Explainer (/explainer/clothes, Austin 2026-12-28: "a place to see the queue of requested
 * clothing as well as to see your first drafts"). The requests are live's (MadeForYou), copied here to read; the drafts
 * are drawn on the team's own machine and kept here until Austin has looked at them:
 *
 * - He says "Send it", or "Change something" with what to change, and may reword the note that goes with it.
 * - Nothing here writes to live. bin/explainer.php clothes-send sends what he marked, once he says so.
 *
 * Only on the team's machine (here(): the live site's application password is there). Anywhere else every answer
 * is empty and no table is made.
 *
 *   GET  admin/explainer/clothes               {here, pulledAt, requests}
 *   POST admin/explainer/clothes/refresh       reads live's requests again, then the same answer
 *   PUT  admin/explainer/clothes/drafts/{id}   {state?: new|send|change, ask?, note?}
 */
final readonly class AdminClothes
{
    public const ADMIN = 'manage_options';
    public const TABLE = 'groddle_explainer_clothes';
    public const DRAFTS = 'groddle_explainer_clothes_drafts';
    /** Under the site's uploads: draft-<id>-<pose>.webp, and piece-<line>-<pose>.webp for what was sent. */
    public const PICTURES = 'clothes';
    public const POSES = ['stand', 'walk', 'jump', 'back'];
    /** What Austin may set; `sent`, `replaced` (by a newer draft of the same name) and `dropped` are ours. */
    public const PICKS = ['new', 'send', 'change'];
    private const LIVE = 'https://groddleafternoon.com';
    private const BASE = '/groddle/v1/admin/explainer/clothes';

    public function __construct(private Seams $minn)
    {
    }

    private static function env(): string
    {
        $set = getenv('GRODDLE_LIVE_API_ENV');
        return is_string($set) && $set !== '' ? $set : (getenv('HOME') ?: '/home/austin') . '/.config/groddle/live-api.env';
    }

    public static function here(): bool
    {
        return is_readable(self::env());
    }

    public static function ensureTables(Db $db): void
    {
        $db->execute('CREATE TABLE IF NOT EXISTS ' . $db->table(self::TABLE) . ' ('
            . 'request_id bigint(20) unsigned NOT NULL,'
            . 'body_json mediumtext NOT NULL,'
            . 'pulled_at datetime NOT NULL,'
            . 'PRIMARY KEY (request_id)'
            . ') DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $db->execute('CREATE TABLE IF NOT EXISTS ' . $db->table(self::DRAFTS) . ' ('
            . 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,'
            . 'request_id bigint(20) unsigned NOT NULL,'
            . "name varchar(80) NOT NULL DEFAULT '',"
            . 'svg mediumtext NOT NULL,'
            . 'changed text NULL,'
            . 'note text NULL,'
            . 'ask text NULL,'
            . "state varchar(12) NOT NULL DEFAULT 'new',"
            . 'created_at datetime NOT NULL,'
            . 'updated_at datetime NOT NULL,'
            . 'PRIMARY KEY (id),'
            . 'KEY request_state (request_id, state)'
            . ') DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    /** One call to live's clothing routes: [status, answer]. @return array{0: int, 1: mixed} */
    public static function live(string $path, ?array $body = null): array
    {
        $env = @parse_ini_file(self::env()) ?: [];
        if (($env['GRODDLE_API_USER'] ?? '') === '' || ($env['GRODDLE_API_PASS'] ?? '') === '') {
            return [0, null];
        }
        $answer = @file_get_contents(self::LIVE . '/wp-json/groddle/v1/' . $path, false, stream_context_create(['http' => [
            'method' => $body === null ? 'GET' : 'POST',
            'header' => "Content-Type: application/json\r\nAuthorization: Basic " . base64_encode($env['GRODDLE_API_USER'] . ':' . $env['GRODDLE_API_PASS']) . "\r\n",
            'content' => $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => $body === null ? 12 : 60,
        ]]));
        $head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        $code = preg_match('#^HTTP/\S+ (\d{3})#', (string) ($head[0] ?? ''), $m) === 1 ? (int) $m[1] : 0;
        return [$code, json_decode((string) $answer, true)];
    }

    /** Live's requests, copied over what was here. How many, or null when live did not answer. */
    public static function pull(Db $db): ?int
    {
        [$code, $data] = self::live('admin/clothing/requests');
        if ($code !== 200 || !is_array($data['requests'] ?? null)) {
            return null;
        }
        self::ensureTables($db);
        $t = $db->table(self::TABLE);
        $now = gmdate('Y-m-d H:i:s');
        $ids = [0];
        foreach ($data['requests'] as $r) {
            if (is_array($r) && (int) ($r['id'] ?? 0) > 0) {
                $ids[] = (int) $r['id'];
                $db->execute("INSERT INTO {$t} (request_id, body_json, pulled_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE body_json = VALUES(body_json), pulled_at = VALUES(pulled_at)", [(int) $r['id'], json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $now]);
            }
        }
        // One a player took back is gone from live's list.
        $db->execute("DELETE FROM {$t} WHERE request_id NOT IN (" . implode(',', $ids) . ')');
        return count($ids) - 1;
    }

    /** PURE: where a request stands, from live's state and its open drafts' states. */
    public static function stage(string $state, array $drafts): string
    {
        foreach (['new' => 'look', 'change' => 'change', 'send' => 'send'] as $has => $stage) {
            if (in_array($has, $drafts, true)) {
                return $stage;
            }
        }
        return match ($state) {
            'waiting' => 'draw',
            'ready' => 'player',
            default => 'done',
        };
    }

    /**
     * Drafts Austin has not decided on, for the tab's badge; null where there are none to keep. Only those whose
     * request is still here, as listing() shows them: a draft for one the player took back stays in its table and
     * is on no page, so the badge said 1 on every other tab and nothing on this one.
     */
    public static function toLookAt(Db $db): ?int
    {
        if (!self::here()) {
            return null;
        }
        self::ensureTables($db);
        return (int) $db->value('SELECT COUNT(*) FROM ' . $db->table(self::DRAFTS) . ' d INNER JOIN ' . $db->table(self::TABLE) . " r ON r.request_id = d.request_id WHERE d.state = 'new'");
    }

    /** @return array{here: bool, pulledAt: string|null, requests: list<array<string, mixed>>} */
    public static function listing(Db $db, string $uploads): array
    {
        if (!self::here()) {
            return ['here' => false, 'pulledAt' => null, 'requests' => []];
        }
        self::ensureTables($db);
        $drafts = [];
        foreach ($db->rows('SELECT id, request_id, name, changed, note, ask, state, created_at, updated_at FROM ' . $db->table(self::DRAFTS) . " WHERE state IN ('new', 'send', 'change') ORDER BY id") as $d) {
            $drafts[(int) $d['request_id']][] = [
                'id' => (int) $d['id'],
                'name' => (string) $d['name'],
                'changed' => (string) $d['changed'],
                'note' => (string) $d['note'],
                'ask' => (string) $d['ask'],
                'state' => (string) $d['state'],
                'at' => str_replace(' ', 'T', (string) $d['created_at']) . 'Z',
                'pics' => self::pictures($uploads, 'draft-' . (int) $d['id']),
            ];
        }
        $out = [];
        $pulled = null;
        foreach ($db->rows('SELECT request_id, body_json, pulled_at FROM ' . $db->table(self::TABLE) . ' ORDER BY request_id DESC') as $row) {
            $r = json_decode((string) $row['body_json'], true);
            if (!is_array($r)) {
                continue;
            }
            $id = (int) $row['request_id'];
            $pulled = max($pulled ?? '', (string) $row['pulled_at']);
            $mine = $drafts[$id] ?? [];
            $lines = array_map(static fn (array $l): array => $l + ($l['kind'] === 'piece' ? ['pics' => self::pictures($uploads, 'piece-' . (int) $l['id'])] : []), array_values(array_filter($r['lines'] ?? [], 'is_array')));
            $out[] = ['lines' => $lines, 'drafts' => $mine, 'stage' => self::stage((string) ($r['state'] ?? ''), array_column($mine, 'state'))] + $r;
        }
        return ['here' => true, 'pulledAt' => $pulled === null ? null : str_replace(' ', 'T', $pulled) . 'Z', 'requests' => $out];
    }

    /** The poses drawn for one version: pose => URL, stamped so a redrawn one shows. @return array<string, string> */
    private static function pictures(string $uploads, string $name): array
    {
        $out = [];
        foreach (self::POSES as $pose) {
            $file = $uploads . '/' . self::PICTURES . "/{$name}-{$pose}.webp";
            if (is_file($file)) {
                $out[$pose] = '/wp-content/uploads/' . self::PICTURES . "/{$name}-{$pose}.webp?v=" . filemtime($file);
            }
        }
        return $out;
    }

    /** A new draft from bin/explainer.php; an open one of the same name for that request makes way for it. */
    public static function addDraft(Db $db, int $request, string $name, string $svg, string $changed, string $note): int
    {
        self::ensureTables($db);
        $t = $db->table(self::DRAFTS);
        $now = gmdate('Y-m-d H:i:s');
        $name = mb_substr(trim($name), 0, MadeForYou::NAME_MAX);
        $db->execute("UPDATE {$t} SET state = 'replaced', updated_at = ? WHERE request_id = ? AND name = ? AND state IN ('new', 'send', 'change')", [$now, $request, $name]);
        $db->execute("INSERT INTO {$t} (request_id, name, svg, changed, note, ask, state, created_at, updated_at) VALUES (?, ?, ?, ?, ?, '', 'new', ?, ?)", [$request, $name, $svg, trim($changed), mb_substr(trim($note), 0, MadeForYou::TEXT_MAX), $now, $now]);
        return $db->insertId();
    }

    #[Route(Method::Get, self::BASE, policy: new Policy(Access::Cap, self::ADMIN))]
    public function index(Request $request): Response
    {
        return $this->answer();
    }

    #[Route(Method::Post, self::BASE . '/refresh', policy: new Policy(Access::Cap, self::ADMIN))]
    public function refresh(Request $request): Response
    {
        if (self::here() && self::pull($this->minn->db) === null) {
            throw new RestError('groddle_clothes_live', 'The live site did not answer. This is the last copy.', 502);
        }
        return $this->answer();
    }

    #[Route(Method::Put, self::BASE . '/drafts/{id:[0-9]{1,18}}', policy: new Policy(Access::Cap, self::ADMIN))]
    public function decide(Request $request, string $id): Response
    {
        $db = $this->minn->db;
        $t = $db->table(self::DRAFTS);
        $row = self::here() ? $db->row("SELECT state, ask, note FROM {$t} WHERE id = ?", [(int) $id]) : null;
        if ($row === null) {
            throw new RestError('groddle_draft_not_found', 'There is no such draft.', 404);
        }
        if (!in_array($row['state'], self::PICKS, true)) {
            throw new RestError('groddle_draft_closed', 'That draft was sent, or there is a newer one.', 409);
        }
        $b = $request->json();
        $state = in_array($b['state'] ?? null, self::PICKS, true) ? $b['state'] : (string) $row['state'];
        $ask = is_string($b['ask'] ?? null) ? mb_substr(trim($b['ask']), 0, 4000) : (string) $row['ask'];
        $note = is_string($b['note'] ?? null) ? mb_substr(trim($b['note']), 0, MadeForYou::TEXT_MAX) : (string) $row['note'];
        $db->execute("UPDATE {$t} SET state = ?, ask = ?, note = ?, updated_at = ? WHERE id = ? AND state IN ('new', 'send', 'change')", [$state, $ask, $note, gmdate('Y-m-d H:i:s'), (int) $id]);
        return $this->answer();
    }

    private function answer(): Response
    {
        return Response::json(self::listing($this->minn->db, rtrim(ABSPATH, '/') . '/wp-content/uploads'))->withHeader('Cache-Control', 'no-store');
    }
}
