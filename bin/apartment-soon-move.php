<?php
/**
 * Moves every apartment held on a floor kept for something new (Austin 2026-12-12: Sabudana Drama Towers'
 * floor 1, its street JSON's quarter.soon) up the tower, once, with a letter to its owner (src/SoonMove.php).
 * Run it when the update that closes the floor goes out, after the game files are in place (it reads the
 * floors from the built game's street JSON, option groddle_static_root). Prints the plan and writes nothing
 * unless "apply" is given; safe to run again (nobody is left on the floor, so nothing changes). From the
 * site's webroot:
 *
 *   wp eval-file wp-content/themes/groddle/bin/apartment-soon-move.php           (the plan, changes nothing)
 *   wp eval-file wp-content/themes/groddle/bin/apartment-soon-move.php apply     (moves them, one op and letter each)
 */

// No declare(strict_types): wp eval-file runs this through eval().

spl_autoload_register(static function (string $class): void {
    $prefix = 'Groddle\\Minn\\';
    if (str_starts_with($class, $prefix) && is_file($file = dirname(__DIR__) . '/src/' . substr($class, strlen($prefix)) . '.php')) {
        require $file;
    }
});

$rt = Minn\Runtime\Runtime::current();
$apply = in_array('apply', $args ?? [], true);
$root = Groddle\Minn\StaticRoot::named((string) ($rt->site->option('groddle_static_root') ?? ''));
$places = Groddle\Minn\HomesMap::placesAt($root->dir);
if (($places['areas'] ?? []) === []) {
    fwrite(STDERR, "No homes found in the built game at {$root->dir}: is groddle_static_root right?\n");
    return;
}
$result = Groddle\Minn\SoonMove::run($rt->db, $places, $apply);
if ($result['soon'] === []) {
    fwrite(STDERR, "No floor in the built game at {$root->dir} is marked soon: deploy the game update first.\n");
}
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
