<?php
/**
 * Made for you (src/MadeForYou.php): the clothing requests testers sent, and sending their pieces back.
 * Run from Cove's webroot (~/Cove/Sites/groddle.localhost/public). to=live talks to the live site with the
 * application password in ~/.config/groddle/live-api.env; without it, to this site.
 *
 *   wp eval-file wp-content/themes/groddle/bin/made-for-you.php list [to=live]
 *   wp eval-file wp-content/themes/groddle/bin/made-for-you.php send id=12 file=/path/hat.svg [name="..."] [note="..."] [to=live]
 *   wp eval-file wp-content/themes/groddle/bin/made-for-you.php give player=<id, name or \#report> title="..." file=/a.svg[,/b.svg] [note="..."] [to=live]
 *        a set for any player: it takes no slot, and they can wear every version
 *   wp eval-file wp-content/themes/groddle/bin/made-for-you.php withdraw id=12 [to=live]   (a gift)
 *   wp eval-file wp-content/themes/groddle/bin/made-for-you.php decline id=12 note="..." [to=live]
 *
 * A piece is an outfit drawing as the game's clothing-maker/claude.md describes, at most 60 KB: check it first
 * with the game's public/clothing-maker/check.mjs. A send reaches the player at once: Austin sees it first.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Groddle\\Minn\\';
    if (str_starts_with($class, $prefix) && is_file($file = dirname(__DIR__) . '/src/' . substr($class, strlen($prefix)) . '.php')) {
        require $file;
    }
});

use Groddle\Minn\MadeForYou;

$given = $args ?? [];
$cmd = $given[0] ?? 'list';
$opts = [];
foreach (array_slice($given, 1) as $a) {
    if (str_contains($a, '=')) {
        [$k, $v] = explode('=', $a, 2);
        $opts[$k] = $v;
    }
}
$fail = static function (string $why): never {
    fwrite(STDERR, $why . "\n");
    exit(1);
};
$out = static function (array $data): void {
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
};
if (!in_array($cmd, ['list', 'send', 'decline', 'give', 'withdraw'], true)) {
    $fail("Unknown command: {$cmd} (list, send, give, withdraw, decline)");
}
$id = (int) ($opts['id'] ?? 0);
$body = ['act' => $cmd, 'note' => $opts['note'] ?? '', 'name' => $opts['name'] ?? '', 'svg' => ''];
if (!in_array($cmd, ['list', 'give'], true) && $id <= 0) {
    $fail('Pass id=<request>.');
}
if ($cmd === 'send') {
    $body['svg'] = (string) @file_get_contents($opts['file'] ?? '');
    if ($body['svg'] === '') {
        $fail('Pass file=/path/piece.svg.');
    }
}

if ($cmd === 'give') {
    $body = ['player' => $opts['player'] ?? '', 'title' => $opts['title'] ?? '', 'note' => $opts['note'] ?? '', 'pieces' => array_map(static fn (string $f): array => ['svg' => (string) @file_get_contents(trim($f))], array_filter(explode(',', $opts['file'] ?? '')))];
}

if (($opts['to'] ?? 'local') !== 'live') {
    $runtime = Minn\Runtime\Runtime::current();
    $db = $runtime->db;
    if ($cmd === 'list') {
        $r = $db->table(MadeForYou::TABLE);
        $l = $db->table(MadeForYou::LINES);
        $out(['requests' => array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'player' => (int) $row['user_id'], 'state' => $row['state'], 'kept' => (int) $row['kept_piece'], 'gift' => (int) $row['gift'] === 1, 'title' => $row['title'], 'lines' => $db->rows("SELECT id, kind, body AS text, name, created_at AS at FROM {$l} WHERE request_id = ? ORDER BY id", [(int) $row['id']])], $db->rows("SELECT * FROM {$r} WHERE state <> 'cancelled' ORDER BY FIELD(state, 'waiting', 'ready', 'kept', 'declined'), id"))]);
        return;
    }
    try {
        if ($cmd === 'give') {
            $out(['ok' => true] + MadeForYou::gift($db, $body['player'], $body['title'], $body['note'], $body['pieces'], (int) ($opts['by'] ?? 1)));
            return;
        }
        $line = MadeForYou::act($db, $id, $cmd, $body['svg'], $body['note'], $body['name'], (int) ($opts['by'] ?? 1));
    } catch (Minn\RestError $e) {
        $fail($e->getMessage());
    }
    $out(['ok' => true, 'id' => $id, 'done' => $cmd, 'line' => $line]);
    return;
}

$env = @parse_ini_file((getenv('HOME') ?: '/home/austin') . '/.config/groddle/live-api.env') ?: [];
if (($env['GRODDLE_API_USER'] ?? '') === '' || ($env['GRODDLE_API_PASS'] ?? '') === '') {
    $fail('No live application password in ~/.config/groddle/live-api.env');
}
$path = '/wp-json/groddle/v1/admin/clothing/' . ($cmd === 'give' ? 'gifts' : 'requests' . ($cmd === 'list' ? '' : '/' . $id));
$ctx = stream_context_create(['http' => [
    'method' => $cmd === 'list' ? 'GET' : 'POST',
    'header' => "Content-Type: application/json\r\nAuthorization: Basic " . base64_encode($env['GRODDLE_API_USER'] . ':' . $env['GRODDLE_API_PASS']) . "\r\n",
    'content' => $cmd === 'list' ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    'ignore_errors' => true,
    'timeout' => 60,
]]);
$answer = @file_get_contents('https://groddleafternoon.com' . $path, false, $ctx);
$code = preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m) === 1 ? (int) $m[1] : 0;
$out(['status' => $code, 'answer' => json_decode((string) $answer, true) ?? mb_substr((string) $answer, 0, 300)]);
exit($code >= 200 && $code < 300 ? 0 : 1);
