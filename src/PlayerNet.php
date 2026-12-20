<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Extension\Seams;
use Minn\Http\Request;

/**
 * Privacy-preserving network/household fingerprint per player (groddle_player_net).
 *
 * Stores ONLY keyed HMAC hashes of the /24 IPv4 (or /48 IPv6) subnet and full IP, plus
 * optional coarse country/region header (CF-IPCountry / X-Country). Raw IP addresses are
 * never written to the database. Rows older than KEEP_DAYS are pruned opportunistically.
 *
 * Used by PlayerAudit to distinguish same-household players (e.g. family on one router)
 * from external strangers when auditing house/apartment keys and alt/ban-evasion clusters.
 */
final readonly class PlayerNet
{
    public const TABLE = 'groddle_player_net';
    public const SALT_OPTION = 'groddle_net_salt';
    public const PRUNE_OPTION = 'groddle_net_prune_next';
    public const KEEP_DAYS = 90;

    /** Records the player's current salted subnet hash + coarse region on ticket claim / sign-in. */
    public static function record(Seams $minn, int $userId, int $loginId, Request $request): void
    {
        if ($userId <= 0) {
            return;
        }
        $ip = self::clientIp($request);
        if ($ip === '') {
            return;
        }
        $subnet = self::subnetOf($ip);
        if ($subnet === '') {
            return;
        }
        $salt = self::salt($minn);
        $subnetHash = substr(hash_hmac('sha256', 'subnet:' . $subnet, $salt), 0, 32);
        $ipHash = substr(hash_hmac('sha256', 'ip:' . $ip, $salt), 0, 32);
        $region = self::regionOf($request);
        $now = gmdate('Y-m-d H:i:s');
        try {
            $db = $minn->db;
            $t = $db->table(self::TABLE);
            $db->execute(
                "INSERT INTO {$t} (user_id, login_id, subnet_hash, ip_hash, region, first_seen, last_seen, hits) VALUES (?, ?, ?, ?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE login_id = VALUES(login_id), ip_hash = VALUES(ip_hash), region = IF(VALUES(region) <> '', VALUES(region), region), last_seen = VALUES(last_seen), hits = hits + 1",
                [$userId, $loginId > 0 ? $loginId : $userId, $subnetHash, $ipHash, $region, $now, $now]
            );
            $next = (int) ($minn->site->option(self::PRUNE_OPTION) ?? 0);
            if ($next <= time()) {
                $minn->site->setOption(self::PRUNE_OPTION, (string) (time() + 86400));
                $db->execute("DELETE FROM {$t} WHERE last_seen < ?", [gmdate('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400)]);
            }
        } catch (\Throwable) {
            // Never block sign-in/ticket claim if migration hasn't run yet.
        }
    }

    /** Extracts the client's IP from proxy headers or REMOTE_ADDR (validated via filter_var). */
    public static function clientIp(Request $request): string
    {
        $candidates = [
            $request->header('cf-connecting-ip'),
            $request->header('x-real-ip'),
        ];
        $xff = $request->header('x-forwarded-for');
        if (is_string($xff) && $xff !== '') {
            $parts = explode(',', $xff);
            $candidates[] = trim($parts[0]);
        }
        $candidates[] = $request->remoteAddress;
        $candidates[] = is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : '';
        foreach ($candidates as $raw) {
            if (!is_string($raw)) {
                continue;
            }
            $clean = trim($raw);
            if ($clean !== '' && filter_var($clean, FILTER_VALIDATE_IP) !== false) {
                return $clean;
            }
        }
        return '';
    }

    /** Reduces an IPv4 address to /24 or IPv6 address to /48 for household-level matching. */
    public static function subnetOf(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return '';
        }
        if (strlen($bin) === 4) {
            // IPv4 /24
            $bin[3] = "\x00";
            return (string) inet_ntop($bin) . '/24';
        }
        if (strlen($bin) === 16) {
            // IPv6 /48
            $masked = substr($bin, 0, 6) . str_repeat("\x00", 10);
            return (string) inet_ntop($masked) . '/48';
        }
        return '';
    }

    /** Coarse 2-letter country/region from Cloudflare or reverse-proxy header, or ''. */
    public static function regionOf(Request $request): string
    {
        foreach (['cf-ipcountry', 'x-country', 'x-vercel-ip-country'] as $h) {
            $v = $request->header($h);
            if (is_string($v)) {
                $clean = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', trim($v)) ?? '');
                if ($clean !== '' && $clean !== 'XX' && $clean !== 'T1') {
                    return substr($clean, 0, 16);
                }
            }
        }
        return '';
    }

    private static function salt(Seams $minn): string
    {
        $saved = (string) ($minn->site->option(self::SALT_OPTION) ?? '');
        if (strlen($saved) >= 32) {
            return $saved;
        }
        $fresh = bin2hex(random_bytes(32));
        $minn->site->setOption(self::SALT_OPTION, $fresh);
        return $fresh;
    }

    /**
     * Loads subnet hashes per user_id (and login_id) for the given user ids within the last $days days.
     *
     * @param list<int> $userIds
     * @return array{byUser: array<int, list<string>>, regionByUser: array<int, string>}
     */
    public static function subnetsFor(Db $db, array $userIds, int $days = 90): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $n): bool => $n > 0)));
        if ($ids === []) {
            return ['byUser' => [], 'regionByUser' => []];
        }
        $t = $db->table(self::TABLE);
        if ($db->value('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1', [$t]) === null) {
            return ['byUser' => [], 'regionByUser' => []];
        }
        $since = gmdate('Y-m-d H:i:s', time() - max(1, $days) * 86400);
        $rows = $db->rows("SELECT user_id, subnet_hash, region FROM {$t} WHERE user_id IN (?) AND last_seen >= ? ORDER BY last_seen DESC", [$ids, $since]);
        $byUser = [];
        $regionByUser = [];
        foreach ($rows as $r) {
            $uid = (int) $r['user_id'];
            $sh = (string) $r['subnet_hash'];
            if ($sh !== '') {
                $byUser[$uid][] = $sh;
            }
            $reg = (string) $r['region'];
            if ($reg !== '' && !isset($regionByUser[$uid])) {
                $regionByUser[$uid] = $reg;
            }
        }
        foreach ($byUser as $uid => $list) {
            $byUser[$uid] = array_values(array_unique($list));
        }
        return ['byUser' => $byUser, 'regionByUser' => $regionByUser];
    }

    /**
     * Finds other characters/logins that share at least one recent subnet_hash with $userId.
     *
     * @return list<array{id: int, loginId: int, region: string, lastSeen: string, sameLogin: bool}>
     */
    public static function peersOf(Db $db, int $userId, int $loginId, int $days = 90): array
    {
        $t = $db->table(self::TABLE);
        if ($db->value('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1', [$t]) === null) {
            return [];
        }
        $since = gmdate('Y-m-d H:i:s', time() - max(1, $days) * 86400);
        $mine = $db->rows("SELECT DISTINCT subnet_hash FROM {$t} WHERE (user_id = ? OR login_id = ?) AND last_seen >= ?", [$userId, $loginId, $since]);
        $hashes = array_values(array_filter(array_map(static fn (array $r): string => (string) $r['subnet_hash'], $mine)));
        if ($hashes === []) {
            return [];
        }
        $rows = $db->rows(
            "SELECT user_id, login_id, MAX(region) AS region, MAX(last_seen) AS last_seen FROM {$t} WHERE subnet_hash IN (?) AND user_id <> ? AND last_seen >= ? GROUP BY user_id, login_id ORDER BY last_seen DESC LIMIT 50",
            [$hashes, $userId, $since]
        );
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['user_id'],
            'loginId' => (int) $r['login_id'],
            'region' => (string) $r['region'],
            'lastSeen' => SaveShape::time((string) $r['last_seen']),
            'sameLogin' => (int) $r['login_id'] === $loginId,
        ], $rows);
    }
}
