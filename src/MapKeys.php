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
 * Map keys: agent access to a player's own maps (Austin 2026-11-29: "allow testers ability to
 * activate an auth token and be able to communicate directly with the editor via API"; "let them
 * generate keys without expiration"). The route shapes and the bearer's rules are in PlayerMaps'
 * header; this holds the keys and the three session routes that make, list and revoke them.
 *
 *   Authorization: Bearer gmk_<16 hex id>_<43 base64url characters>
 *   (or X-Groddle-Map-Key: <the same>)
 *
 * The table keeps the id, the player (owner_id, so the smoke cleanup sweeps a throwaway's keys),
 * the sha256 of the secret (never the secret: it is shown once, when the key is made) and when it
 * was made, last used and revoked. One active key a player; keys never expire. A token signs
 * nobody in: only PlayerMaps' routes read it (PlayerMaps::gate), as the key's player, behind the
 * same gate as their session, so a key stops working the moment its player is no longer let in.
 *
 * Reads through a key are counted in the key's own row, a minute at a time (reads_minute, reads_n);
 * writes are counted from the revisions (PlayerMaps::rateWait, shared with the session) and
 * uploads from the art rows (created_by key:<id>).
 */
final class MapKeys
{
    public const TABLE = 'groddle_map_keys';
    public const PREFIX = 'gmk_';
    public const HEADER = 'x-groddle-map-key';
    /** Revoked keys kept for the list, a player. */
    public const KEEP = 10;
    /** Seconds between writes of last_used_at. */
    public const TOUCH_EVERY = 60;
    /** Keyed reads a key may make in a minute. */
    public const READS_PER_MINUTE = 120;
    /** Pieces of art a player may upload through keys in an hour. */
    public const ART_PER_HOUR = 20;
    private const BASE = '/groddle/v1/maps/keys';

    /** @var \WeakMap<Request, array{id: string, owner: int}>|null the key each request was judged by, once */
    private static ?\WeakMap $seen = null;

    public function __construct(private Seams $minn)
    {
    }

    // —— The token (pure) ——

    /** The token a request's headers carry (Bearer gmk_..., else X-Groddle-Map-Key), or null. */
    public static function fromHeaders(?string $authorization, ?string $header): ?string
    {
        $a = trim((string) $authorization);
        if (preg_match('/^Bearer\s+(\S+)$/i', $a, $m) === 1 && str_starts_with($m[1], self::PREFIX)) {
            return $m[1];
        }
        $h = trim((string) $header);
        return $h !== '' ? $h : null;
    }

    /** The token a request carries, or null (then it is the session's). */
    public static function tokenOf(Request $request): ?string
    {
        return self::fromHeaders($request->header('authorization'), $request->header(self::HEADER));
    }

    /** [id, secret] from a token's text, or null when it is not one. @return array{0: string, 1: string}|null */
    public static function parse(string $token): ?array
    {
        return preg_match('/^gmk_([0-9a-f]{16})_([A-Za-z0-9_-]{43})$/', $token, $m) === 1 ? [$m[1], $m[2]] : null;
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', 'groddle-map-key/1' . "\n" . $secret);
    }

    /** The revision log's author for a keyed write. */
    public static function author(string $id): string
    {
        return 'key:' . $id;
    }

    // —— The store ——

    /**
     * A new key for a player, revoking the one before. The token is in the answer and nowhere else.
     *
     * @return array{key: array<string, mixed>, token: string, revoked: list<string>}
     */
    public static function make(Db $db, int $owner, ?int $now = null): array
    {
        $now ??= time();
        $t = $db->table(self::TABLE);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        return $db->transaction(static function () use ($db, $t, $owner, $stamp): array {
            $revoked = array_map(static fn (array $r): string => (string) $r['key_id'], $db->rows("SELECT key_id FROM {$t} WHERE owner_id = ? AND revoked_at IS NULL FOR UPDATE", [$owner]));
            if ($revoked !== []) {
                $db->execute("UPDATE {$t} SET revoked_at = ? WHERE owner_id = ? AND revoked_at IS NULL", [$stamp, $owner]);
            }
            $id = bin2hex(random_bytes(8));
            $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $db->execute("INSERT INTO {$t} (key_id, owner_id, secret_hash, created_at) VALUES (?, ?, ?, ?)", [$id, $owner, self::hash($secret), $stamp]);
            if ($db->refused()) {
                throw new RestError('maps_key_failed', 'The key could not be made. Try again.', 500);
            }
            // The list keeps the newest KEEP revoked keys; older ones go.
            $old = $db->rows("SELECT key_id FROM {$t} WHERE owner_id = ? AND revoked_at IS NOT NULL ORDER BY revoked_at DESC, key_id LIMIT 100000 OFFSET " . self::KEEP, [$owner]);
            foreach ($old as $r) {
                $db->execute("DELETE FROM {$t} WHERE key_id = ?", [(string) $r['key_id']]);
            }
            return ['key' => self::one($db, $id) ?? [], 'token' => self::PREFIX . $id . '_' . $secret, 'revoked' => $revoked];
        });
    }

    /** A player's keys, newest first. @return list<array<string, mixed>> */
    public static function owned(Db $db, int $owner): array
    {
        $rows = $db->rows('SELECT key_id, created_at, last_used_at, revoked_at FROM ' . $db->table(self::TABLE) . ' WHERE owner_id = ? ORDER BY created_at DESC, key_id DESC LIMIT ' . (self::KEEP + 1), [$owner]);
        return array_map(self::shape(...), $rows);
    }

    /** One key's row as the routes show it, or null. @return array<string, mixed>|null */
    public static function one(Db $db, string $id): ?array
    {
        $r = $db->row('SELECT key_id, created_at, last_used_at, revoked_at FROM ' . $db->table(self::TABLE) . ' WHERE key_id = ?', [$id]);
        return $r === null ? null : self::shape($r);
    }

    /** Revokes one of a player's keys (at once); null when it is not theirs. @return array<string, mixed>|null */
    public static function revoke(Db $db, int $owner, string $id, ?int $now = null): ?array
    {
        $t = $db->table(self::TABLE);
        if ($db->value("SELECT 1 FROM {$t} WHERE key_id = ? AND owner_id = ?", [$id, $owner]) === null) {
            return null;
        }
        $db->execute("UPDATE {$t} SET revoked_at = ? WHERE key_id = ? AND revoked_at IS NULL", [gmdate('Y-m-d H:i:s', $now ?? time()), $id]);
        return self::one($db, $id);
    }

    /**
     * The live key a token names: {id, owner}. 401 maps_key_refused {reason} otherwise (shape: not
     * a map key's text; unknown: no such key or a wrong secret; revoked).
     *
     * @return array{id: string, owner: int}
     */
    public static function verify(Db $db, string $token, ?int $now = null): array
    {
        $refuse = static fn (string $reason, string $message): RestError => new RestError('maps_key_refused', $message, 401, ['reason' => $reason]);
        $parts = self::parse($token);
        if ($parts === null) {
            throw $refuse('shape', 'A map key is gmk_<16 hex>_<43 characters>, sent as Authorization: Bearer <key>.');
        }
        [$id, $secret] = $parts;
        $row = $db->row('SELECT key_id, owner_id, secret_hash, last_used_at, revoked_at FROM ' . $db->table(self::TABLE) . ' WHERE key_id = ?', [$id]);
        if ($row === null || !hash_equals((string) $row['secret_hash'], self::hash($secret))) {
            throw $refuse('unknown', 'That is not a map key. Make one in the map maker\'s Agent access panel.');
        }
        if ($row['revoked_at'] !== null) {
            throw $refuse('revoked', 'That map key was revoked. Make a new one in the map maker.');
        }
        $now ??= time();
        $used = $row['last_used_at'] === null ? 0 : (int) strtotime((string) $row['last_used_at'] . ' UTC');
        if ($now - $used >= self::TOUCH_EVERY) {
            $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET last_used_at = ? WHERE key_id = ?', [gmdate('Y-m-d H:i:s', $now), $id]);
        }
        return ['id' => $id, 'owner' => (int) $row['owner_id']];
    }

    /**
     * The key a request carries, judged once per request (PlayerMaps asks more than once): {id,
     * owner}, or null when it carries none. Throws as verify.
     *
     * @return array{id: string, owner: int}|null
     */
    public static function caller(Db $db, Request $request, ?int $now = null): ?array
    {
        self::$seen ??= new \WeakMap();
        if (isset(self::$seen[$request])) {
            return self::$seen[$request];
        }
        $token = self::tokenOf($request);
        if ($token === null) {
            return null;
        }
        return self::$seen[$request] = self::verify($db, $token, $now);
    }

    /**
     * Counts one keyed read: null while the key has made fewer than READS_PER_MINUTE this minute,
     * else the 429 (and it is not counted). A request with no key is never counted.
     */
    public static function readWait(Db $db, Request $request, ?int $now = null): ?Response
    {
        $key = isset(self::$seen[$request]) ? self::$seen[$request] : null;
        if ($key === null) {
            return null;
        }
        $now ??= time();
        $minute = intdiv($now, 60);
        $t = $db->table(self::TABLE);
        $n = $db->execute("UPDATE {$t} SET reads_n = IF(reads_minute = ?, reads_n + 1, 1), reads_minute = ? WHERE key_id = ? AND (reads_minute <> ? OR reads_n < ?)", [$minute, $minute, $key['id'], $minute, self::READS_PER_MINUTE]);
        if ($n > 0) {
            return null;
        }
        $wait = max(1, 60 - ($now % 60));
        return BuilderAuth::refusal(new RestError('maps_rate', 'That is a lot of calls with one key. Try again in a moment.', 429, ['retryAfter' => $wait]));
    }

    /** A 429 when a player has uploaded ART_PER_HOUR pieces through keys in the last hour, else null. */
    public static function artWait(Db $db, int $owner, ?int $now = null): ?Response
    {
        $now ??= time();
        $r = $db->row('SELECT COUNT(*) AS n, MIN(created_at) AS first FROM ' . $db->table(BuilderAssets::TABLE) . " WHERE owner_id = ? AND created_by LIKE 'key:%' AND created_at >= ?", [$owner, gmdate('Y-m-d H:i:s', $now - 3600)]);
        if ((int) ($r['n'] ?? 0) < self::ART_PER_HOUR) {
            return null;
        }
        $wait = max(1, 3601 - ($now - (int) strtotime(((string) ($r['first'] ?? '')) . ' UTC')));
        return BuilderAuth::refusal(new RestError('maps_rate', 'An agent may upload ' . self::ART_PER_HOUR . ' pieces of art an hour. Try again later.', 429, ['retryAfter' => $wait]));
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function shape(array $r): array
    {
        $revoked = $r['revoked_at'] === null ? null : SaveShape::time((string) $r['revoked_at']);
        return [
            'id' => (string) $r['key_id'],
            'createdAt' => SaveShape::time((string) $r['created_at']),
            'lastUsedAt' => $r['last_used_at'] === null ? null : SaveShape::time((string) $r['last_used_at']),
            'revokedAt' => $revoked,
            'state' => $revoked === null ? 'active' : 'revoked',
        ];
    }

    // —— The routes (the session only) ——

    #[Route(Method::Get, self::BASE, policy: new Policy(Access::Public))]
    public function list(Request $request): Response
    {
        $user = $this->sessionOnly($request);
        $keys = self::owned($this->minn->db, $user);
        $active = null;
        foreach ($keys as $k) {
            if ($k['state'] === 'active') {
                $active = $k;
                break;
            }
        }
        return Response::json(['keys' => $keys, 'active' => $active])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, self::BASE, policy: new Policy(Access::Public))]
    public function create(Request $request): Response
    {
        $user = $this->sessionOnly($request);
        return Response::json(self::make($this->minn->db, $user), 201)->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, self::BASE . '/{id:[0-9a-f]{16}}/revoke', policy: new Policy(Access::Public))]
    public function revokeRoute(Request $request, string $id): Response
    {
        $user = $this->sessionOnly($request);
        $key = self::revoke($this->minn->db, $user, $id) ?? throw new RestError('maps_key_not_found', 'You have no map key with that id.', 404);
        return Response::json(['id' => $key['id'], 'state' => $key['state'], 'revokedAt' => $key['revokedAt']])->withHeader('Cache-Control', 'no-store');
    }

    /** The player's session behind the maps gate; a key is refused (keys never make or revoke keys). */
    private function sessionOnly(Request $request): int
    {
        if (self::tokenOf($request) !== null) {
            throw new RestError('maps_key_scope', 'A map key cannot make, list or revoke keys. Do that in the map maker.', 403);
        }
        [$status, $user] = PlayerMaps::access($this->minn);
        return match ($status) {
            'allowed' => $user,
            'disabled' => throw new RestError('maps_disabled', 'The map maker is not turned on for this site.', 404),
            'signed_out' => throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401),
            'suspended' => throw new RestError('maps_suspended', AdminConsole::SUSPENDED, 403),
            default => throw new RestError('maps_not_allowed', 'The map maker is with a few testers for now.', 403),
        };
    }
}
