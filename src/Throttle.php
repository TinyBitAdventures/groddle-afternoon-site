<?php

declare(strict_types=1);

namespace Groddle\Minn;

use InvalidArgumentException;
use Minn\Db;
use Minn\Runtime\Runtime;

/**
 * The site's own named limit (so many events per key in a window of seconds), so the support pages don't
 * need an engine newer than the live one: Minn 0.2.0 has no Http\Throttle, and Checkout answered 500 there
 * (v0.74.1). Same storage as the engine's throttle (options rows "window end:count" under minn_throttle_),
 * so a later engine's sweep tidies these too. Counts in one statement that hands back its own count, so a
 * burst is let through exactly up to the limit. Never touches the engine's sign-in counters.
 */
final readonly class Throttle
{
    public const PREFIX = 'minn_throttle_';
    private const NAME = '/^[a-z0-9][a-z0-9-]{0,59}(?:\.[a-z0-9][a-z0-9-]{0,59})?$/';

    public function __construct(
        private Db $db,
        public string $name,
        public int $limit,
        public int $window,
    ) {
        if (preg_match(self::NAME, $name) !== 1 || $limit < 1 || $window < 1 || $window > 2_592_000) {
            throw new InvalidArgumentException("Not a throttle: {$name}, {$limit} per {$window} s.");
        }
    }

    /** Seconds the key must wait, or null while it is under the limit. */
    public function retryAfter(string $key, ?int $now = null): ?int
    {
        $value = $this->db->storedOption($this->counter($key));
        if ($value === null || preg_match('/^(\d+):(\d+)$/', $value, $m) !== 1) {
            return null;
        }
        $now ??= time();
        $ends = (int) $m[1];
        return (int) $m[2] >= $this->limit && $ends > $now ? $ends - $now : null;
    }

    /** Counts one event for the key in the current window, and returns the count the window reached. */
    public function hit(string $key, ?int $now = null): int
    {
        $now ??= time();
        $option = $this->counter($key);
        $ends = $now + $this->window;
        $affected = $this->db->execute(
            "INSERT INTO {$this->db->table('options')} (option_name, option_value, autoload) VALUES (?, ?, 'off') ON DUPLICATE KEY UPDATE option_value = IF("
            . "CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= ?, CONCAT(?, ':', LAST_INSERT_ID(1)), "
            . "CONCAT(SUBSTRING_INDEX(option_value, ':', 1), ':', LAST_INSERT_ID(CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) + 1)))",
            [$option, "{$ends}:1", $now, (string) $ends],
        );
        $count = $affected === 1 ? 1 : max(1, $this->db->insertId());
        Runtime::optionWritten($option);
        if (random_int(1, 50) === 1) {
            $this->sweep($now);
        }
        return $count;
    }

    /** The key for a client address: an IPv6 client counts by its /64; IPv4 (and ::ffff: mapped) by the whole address. */
    public static function address(string $address): string
    {
        $packed = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? @inet_pton($address) : false;
        $prefix = is_string($packed) ? substr($packed, 0, 8) : '';
        return $prefix !== '' && $prefix !== str_repeat("\0", 8) ? 'v6:' . bin2hex($prefix) : $address;
    }

    /** Drops this throttle's ended windows, at most a thousand at a time. */
    private function sweep(int $now): void
    {
        $like = str_replace('_', '\\_', self::PREFIX . $this->name . '_') . '%';
        $this->db->execute(
            "DELETE FROM {$this->db->table('options')} WHERE option_name LIKE ? AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= ? LIMIT 1000",
            [$like, $now],
        );
    }

    private function counter(string $key): string
    {
        return self::PREFIX . $this->name . '_' . md5($key);
    }
}
