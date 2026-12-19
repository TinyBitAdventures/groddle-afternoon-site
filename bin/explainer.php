<?php
/**
 * CLI helper for the local Explainer decision studio (/explainer, AdminExplainer).
 *
 * Run from Cove's WordPress webroot (~/Cove/Sites/groddle.localhost/public):
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php list
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php push file=/path/to/round.json
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php read slug=dec-14-15-checks
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php mark-built slug=dec-14-15-checks
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php ideas-push file=/path/to/research/ideas/ideas.json
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php ideas-pull
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php ideas-ack file=/path/to/changes.json
 *
 * The ideas commands back /explainer/ideas (AdminIdeas); research/ideas/explainer-sync.mjs runs them
 * in order (pull Austin's changes into ideas.json, rebuild, push the list back).
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Groddle\\Minn\\';
    if (str_starts_with($class, $prefix) && is_file($file = dirname(__DIR__) . '/src/' . substr($class, strlen($prefix)) . '.php')) {
        require $file;
    }
});

$given = $args ?? [];
$cmd = $given[0] ?? 'list';
$opts = [];
foreach (array_slice($given, 1) as $a) {
    if (str_contains($a, '=')) {
        [$k, $v] = explode('=', $a, 2);
        $opts[$k] = $v;
    }
}

$db = Minn\Runtime\Runtime::current()->db;
Groddle\Minn\AdminExplainer::ensureTables($db);
Groddle\Minn\AdminIdeas::ensureTables($db);

if ($cmd === 'list') {
    $rounds = Groddle\Minn\AdminExplainer::listRounds($db, $opts['status'] ?? 'all', $opts['q'] ?? '');
    echo json_encode(['rounds' => $rounds], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    return;
}

if ($cmd === 'read') {
    $target = $opts['slug'] ?? ($opts['id'] ?? '');
    if ($target === '') {
        fwrite(STDERR, "Pass slug=<slug> or id=<id>\n");
        exit(1);
    }
    $round = Groddle\Minn\AdminExplainer::getRound($db, $target);
    if ($round === null) {
        fwrite(STDERR, "Round not found: {$target}\n");
        exit(1);
    }
    echo json_encode(['round' => $round], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    return;
}

if ($cmd === 'push') {
    $file = $opts['file'] ?? '';
    if ($file === '' || !is_file($file)) {
        fwrite(STDERR, "Pass file=/path/to/round.json\n");
        exit(1);
    }
    $payload = json_decode((string) file_get_contents($file), true);
    if (!is_array($payload)) {
        fwrite(STDERR, "Invalid JSON in {$file}\n");
        exit(1);
    }
    $actor = $opts['actor'] ?? 'agent';
    $round = Groddle\Minn\AdminExplainer::upsertRound($db, $payload, 0, $actor);
    echo json_encode([
        'ok' => true,
        'id' => $round['id'] ?? 0,
        'slug' => $round['slug'] ?? '',
        'url' => '/explainer/' . ($round['slug'] ?? ''),
        'calls' => count($round['calls'] ?? []),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    return;
}

if ($cmd === 'mark-built') {
    $target = $opts['slug'] ?? ($opts['id'] ?? '');
    if ($target === '') {
        fwrite(STDERR, "Pass slug=<slug> or id=<id>\n");
        exit(1);
    }
    $round = Groddle\Minn\AdminExplainer::getRound($db, $target);
    if ($round === null) {
        fwrite(STDERR, "Round not found: {$target}\n");
        exit(1);
    }
    $actor = $opts['actor'] ?? 'agent';
    foreach ($round['calls'] as $c) {
        if ($c['status'] === 'decided') {
            Groddle\Minn\AdminExplainer::updateCall($db, (int) $c['id'], ['status' => 'built'], 0, $actor);
        }
    }
    $updated = Groddle\Minn\AdminExplainer::updateRound($db, (int) $round['id'], ['status' => 'built'], 0, $actor);
    echo json_encode(['ok' => true, 'slug' => $updated['slug'], 'status' => $updated['status']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    return;
}

if ($cmd === 'ideas-push') {
    $file = $opts['file'] ?? '';
    $payload = $file !== '' && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($payload) || !is_array($payload['ideas'] ?? null)) {
        fwrite(STDERR, "Pass file=/path/to/ideas.json (an object with an ideas list)\n");
        exit(1);
    }
    $out = Groddle\Minn\AdminIdeas::push($db, $payload['ideas']);
    echo json_encode(['ok' => true] + $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    return;
}

if ($cmd === 'ideas-pull') {
    echo json_encode(['changes' => Groddle\Minn\AdminIdeas::pull($db)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    return;
}

if ($cmd === 'ideas-ack') {
    $file = $opts['file'] ?? '';
    $payload = $file !== '' && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($payload) || !is_array($payload['changes'] ?? null)) {
        fwrite(STDERR, "Pass file=/path/to/changes.json (ideas-pull's output)\n");
        exit(1);
    }
    echo json_encode(['ok' => true, 'acked' => Groddle\Minn\AdminIdeas::ack($db, $payload['changes'])]) . "\n";
    return;
}

fwrite(STDERR, "Unknown command: {$cmd} (use list, read, push, mark-built, ideas-push, ideas-pull, ideas-ack)\n");
exit(1);
