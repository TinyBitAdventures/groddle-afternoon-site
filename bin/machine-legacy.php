<?php
/**
 * Counts, once per player, the assembled machines their stored save holds that nothing recorded
 * (picked up before R70): each is set down whole and comes apart as before, once (Austin
 * 2026-12-07, "legacy = once"; src/HomeMachines.php snapshotLegacy). Run it when the R70 machine
 * change goes out, before players set those machines down again; safe to run again (a player
 * already counted is skipped). From the site's webroot:
 *
 *   wp eval-file wp-content/themes/groddle/bin/machine-legacy.php            (count them)
 *   wp eval-file wp-content/themes/groddle/bin/machine-legacy.php dry-run    (count only, write nothing)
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
echo json_encode(Groddle\Minn\HomeMachines::snapshotLegacy($db, $dry), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
