<?php

/**
 * One-time / post-deploy backfill: mirror all listed, non-banned players' avatar and tile PNGs
 * into wp-content/uploads/groddle-profiles/ so Nginx serves them directly and Cloudflare caches
 * them at the edge (zero PHP worker boots, zero phpzone 429 bursts).
 *
 * Run from the site webroot:
 *   wp eval-file wp-content/themes/groddle/bin/profile-tiles.php
 */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Groddle\\Minn\\';
    if (str_starts_with($class, $prefix) && is_file($file = dirname(__DIR__) . '/src/' . substr($class, strlen($prefix)) . '.php')) {
        require $file;
    }
});

use Groddle\Minn\AdminConsole;
use Groddle\Minn\MultiplayerSave;
use Groddle\Minn\Profiles;
use Minn\Runtime\Runtime;

$db = Runtime::current()->db;
$profiles = $db->table(Profiles::TABLE);
$saves = $db->table(MultiplayerSave::TABLE);
$levelSql = Profiles::storedLevelSql('s');

$ids = $db->rows(
    "SELECT p.user_id, p.avatar_at, {$levelSql} AS level
     FROM {$profiles} p
     LEFT JOIN {$saves} s ON s.user_id = p.user_id
     WHERE p.avatar_at IS NOT NULL"
);

$written = 0;
$purged = 0;
$skipped = 0;

foreach ($ids as $meta) {
    $id = (int) $meta['user_id'];
    $level = (int) ($meta['level'] ?? 0);
    if ($level < Profiles::LISTED_LEVEL || AdminConsole::banned($db, $id) !== null) {
        Profiles::purgeStatic($id);
        $purged += 1;
        continue;
    }
    $stamp = Profiles::stamp((string) $meta['avatar_at']);
    $tileDest = Profiles::staticFile($id, 'tile', $stamp);
    $avDest = Profiles::staticFile($id, 'avatar', $stamp);
    if ($tileDest !== null && is_file($tileDest) && $avDest !== null && is_file($avDest)) {
        $skipped += 1;
        continue;
    }
    $row = $db->row("SELECT tile, avatar FROM {$profiles} WHERE user_id = ?", [$id]);
    if (is_string($row['tile'] ?? null) && $row['tile'] !== '') {
        if (Profiles::writeStatic($id, 'tile', $stamp, $row['tile'])) {
            $written += 1;
        }
    }
    if (is_string($row['avatar'] ?? null) && $row['avatar'] !== '') {
        if (Profiles::writeStatic($id, 'avatar', $stamp, $row['avatar'])) {
            $written += 1;
        }
    }
}

echo json_encode([
    'dir' => Profiles::staticDir(),
    'checked' => count($ids),
    'written' => $written,
    'alreadyCurrent' => $skipped,
    'purgedUnlistedOrBanned' => $purged,
], JSON_PRETTY_PRINT) . "\n";
