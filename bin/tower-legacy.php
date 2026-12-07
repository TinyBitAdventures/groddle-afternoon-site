<?php
/**
 * Counts, once per player, the Tower floor their stored save shows being built and what they had
 * put in alone, so that floor's one cancel refunds it as before (Austin 2026-12-07, "legacy =
 * once"; src/HomeStreet.php snapshotTowerLegacy). Run it when the R70 Tower change goes out; safe
 * to run again (a player already counted is skipped). From the site's webroot:
 *
 *   wp eval-file wp-content/themes/groddle/bin/tower-legacy.php            (count them)
 *   wp eval-file wp-content/themes/groddle/bin/tower-legacy.php dry-run    (count only, write nothing)
 */

// No declare(strict_types): wp eval-file runs this through eval().

spl_autoload_register(static function (string $class): void {
    $prefix = 'Groddle\\Minn\\';
    if (str_starts_with($class, $prefix) && is_file($file = dirname(__DIR__) . '/src/' . substr($class, strlen($prefix)) . '.php')) {
        require $file;
    }
});

$db = Minn\Runtime\Runtime::current()->db;
$dry = in_array('dry-run', $args ?? [], true);
echo json_encode(Groddle\Minn\HomeStreet::snapshotTowerLegacy($db, $dry), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
