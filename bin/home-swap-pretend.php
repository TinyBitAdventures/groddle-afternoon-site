<?php
/**
 * I1328: makes the pretend player a home swap can be tried with, on the development site only
 * (src/HomeSwapPretend.php; it refuses anywhere else). Safe to run again: it tops its currants up and
 * gives it a home of each kind it is missing. From the site's webroot:
 *
 *   wp eval-file wp-content/themes/groddle/bin/home-swap-pretend.php
 */

// No declare(strict_types): wp eval-file runs this through eval().

spl_autoload_register(static function (string $class): void {
    $prefix = 'Groddle\\Minn\\';
    if (str_starts_with($class, $prefix) && is_file($file = dirname(__DIR__) . '/src/' . substr($class, strlen($prefix)) . '.php')) {
        require $file;
    }
});

$rt = Minn\Runtime\Runtime::current();
$request = $rt->request ?? new Minn\Http\Request(Minn\Http\Method::Get, '/', [], [], [], '', true, 'localhost');
$minn = new Minn\Extension\Seams($rt->db, $rt->site, $request, $rt->reader);
$root = Groddle\Minn\StaticRoot::fromSite($minn)->dir;
echo json_encode(Groddle\Minn\HomeSwapPretend::seed($minn, $root), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
