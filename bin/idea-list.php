<?php
/**
 * The Idea List's publisher (Austin 2026-12-20, Explainer dec-20-public-ideas). The ideas live only in Cove's
 * Explainer (groddle_explainer_ideas, /explainer/ideas); each one's public words (a title and a note for players, or
 * hidden) live beside them in Cove's groddle_idea_words. This builds the players' list from both and publishes it:
 * to this site's own tables (to=local, the preview at /chat/idea-list/) or to the live site's
 * POST groddle/v1/admin/idea-list (to=live, the application password in ~/.config/groddle/live-api.env).
 * Names never leave this machine: a public word that matches a player's name is refused here, and the reports an
 * idea came from go as ticket numbers only.
 *
 * Run from Cove's webroot (~/Cove/Sites/groddle.localhost/public):
 *   wp eval-file wp-content/themes/groddle/bin/idea-list.php words-import file=/path/a.json[,/path/b.json]
 *        rows {id: "I123", title, note, hidden: bool, why?, version?}: the public words, replacing an idea's earlier ones
 *   wp eval-file wp-content/themes/groddle/bin/idea-list.php words-missing      ideas with no public words yet
 *   wp eval-file wp-content/themes/groddle/bin/idea-list.php check              what publishing would send, and what it refuses
 *   wp eval-file wp-content/themes/groddle/bin/idea-list.php publish to=local|live
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Groddle\\Minn\\';
    if (str_starts_with($class, $prefix) && is_file($file = dirname(__DIR__) . '/src/' . substr($class, strlen($prefix)) . '.php')) {
        require $file;
    }
});

use Groddle\Minn\IdeaList;

$given = $args ?? [];
$cmd = $given[0] ?? 'check';
$opts = [];
foreach (array_slice($given, 1) as $a) {
    if (str_contains($a, '=')) {
        [$k, $v] = explode('=', $a, 2);
        $opts[$k] = $v;
    }
}
$out = static function (array $data): void {
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
};

$db = Minn\Runtime\Runtime::current()->db;
$words = $db->table('groddle_idea_words');
$db->execute(
    "CREATE TABLE IF NOT EXISTS {$words} ("
    . 'idea_key varchar(12) NOT NULL,'
    . 'title varchar(160) NOT NULL,'
    . "note varchar(400) NOT NULL DEFAULT '',"
    . 'hidden tinyint(1) NOT NULL DEFAULT 0,'
    . "why varchar(255) NOT NULL DEFAULT '',"
    . "version varchar(16) NOT NULL DEFAULT '',"
    . 'updated_at datetime NOT NULL,'
    . 'PRIMARY KEY (idea_key)'
    . ') DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);
$ideasTable = $db->table('groddle_explainer_ideas');

if ($cmd === 'words-import') {
    $files = array_filter(explode(',', $opts['file'] ?? ''));
    if ($files === []) {
        fwrite(STDERR, "Pass file=/path/a.json[,/path/b.json]\n");
        exit(1);
    }
    $n = 0;
    $now = gmdate('Y-m-d H:i:s');
    foreach ($files as $file) {
        $rows = json_decode((string) @file_get_contents($file), true);
        if (!is_array($rows) || !array_is_list($rows)) {
            fwrite(STDERR, "Not a JSON list: {$file}\n");
            exit(1);
        }
        foreach ($rows as $r) {
            $key = (string) ($r['id'] ?? '');
            if (preg_match('/^I\d{1,6}$/', $key) !== 1 || !is_string($r['title'] ?? null)) {
                fwrite(STDERR, "Skipped a row without id/title in {$file}\n");
                continue;
            }
            $db->execute(
                "REPLACE INTO {$words} (idea_key, title, note, hidden, why, version, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
                [$key, mb_substr(trim($r['title']), 0, 160), mb_substr(trim((string) ($r['note'] ?? '')), 0, 400), !empty($r['hidden']) ? 1 : 0, mb_substr((string) ($r['why'] ?? ''), 0, 255), (string) ($r['version'] ?? ''), $now]
            );
            $n++;
        }
    }
    $out(['ok' => true, 'imported' => $n]);
    return;
}

/** The players' list from the Explainer and the public words: [rows, refused, missing, hidden]. */
$build = static function () use ($db, $ideasTable, $words): array {
    $ideas = $db->rows("SELECT i.idea_key, i.num, i.status, i.area, i.outcome, i.who_json, i.sources_json, w.title AS w_title, w.note AS w_note, w.hidden AS w_hidden, w.version AS w_version FROM {$ideasTable} i LEFT JOIN {$words} w ON w.idea_key = i.idea_key COLLATE utf8mb4_unicode_ci ORDER BY i.num");
    $names = [];
    foreach ($ideas as $i) {
        foreach (json_decode((string) $i['who_json'], true) ?: [] as $who) {
            if (is_string($who) && mb_strlen(trim($who)) >= 3) {
                $names[trim($who)] = true;
            }
        }
    }
    // Whole-word, as written: a player called "flask" never blocks an item called Flask.
    $nameRe = $names === [] ? null : '/(?<![\p{L}\p{N}_])(' . implode('|', array_map(static fn (string $n): string => preg_quote($n, '/'), array_keys($names))) . ')(?![\p{L}\p{N}_])/u';
    $rows = [];
    $refused = [];
    $missing = [];
    $hidden = 0;
    foreach ($ideas as $i) {
        $key = (string) $i['idea_key'];
        if ($i['w_title'] === null) {
            $missing[] = $key;
            continue;
        }
        if ((int) $i['w_hidden'] === 1) {
            $hidden++;
            continue;
        }
        $status = IdeaList::FROM_EXPLAINER[(string) $i['status']] ?? null;
        if ($status === null) {
            $refused[] = ['id' => $key, 'why' => 'unknown status ' . $i['status']];
            continue;
        }
        $version = '';
        if ($status === 'built') {
            $version = (string) $i['w_version'];
            if ($version === '' && preg_match('/(?<!after )\bv(\d{1,3}\.\d{1,3}\.\d{1,3})\b/i', (string) $i['outcome'], $m) === 1) {
                $version = 'v' . $m[1];
            }
        }
        $reports = [];
        foreach (json_decode((string) $i['sources_json'], true) ?: [] as $s) {
            if (is_string($s) && preg_match_all('/#(\d{1,7})\b/', $s, $mm)) {
                foreach ($mm[1] as $t) {
                    $reports[(int) $t] = true;
                }
            }
        }
        $who = array_unique(array_filter(array_map('trim', json_decode((string) $i['who_json'], true) ?: []), 'strlen'));
        $row = [
            'num' => (int) $i['num'],
            'title' => (string) $i['w_title'],
            'note' => (string) $i['w_note'],
            'area' => isset(IdeaList::AREAS[(string) $i['area']]) ? (string) $i['area'] : '',
            'status' => $status,
            'version' => $version,
            'asked' => count($who),
            'reports' => array_keys($reports),
        ];
        $why = IdeaList::refusal($row);
        if ($why === null && $nameRe !== null && preg_match($nameRe, $row['title'] . ' ' . $row['note'], $hit) === 1) {
            $why = 'names a player (' . $hit[1] . ')';
        }
        if ($why !== null) {
            $refused[] = ['id' => $key, 'why' => $why, 'title' => $row['title']];
            continue;
        }
        $rows[] = $row;
    }
    return [$rows, $refused, $missing, $hidden];
};

if ($cmd === 'words-missing') {
    [, , $missing] = $build();
    $out(['missing' => $missing]);
    return;
}

if ($cmd === 'check' || $cmd === 'publish') {
    [$rows, $refused, $missing, $hidden] = $build();
    $summary = ['ideas' => count($rows), 'hidden' => $hidden, 'missing words' => count($missing), 'refused' => $refused];
    if ($cmd === 'check') {
        $summary['missing'] = $missing;
        $out($summary);
        return;
    }
    if ($refused !== []) {
        $out(['ok' => false, 'message' => 'Fix the refused ideas first (their public words), then publish.'] + $summary);
        exit(1);
    }
    $to = $opts['to'] ?? 'local';
    if ($to === 'local') {
        IdeaList::replaceAll($db, $rows, time());
        $out(['ok' => true, 'to' => 'local'] + $summary);
        return;
    }
    if ($to !== 'live') {
        fwrite(STDERR, "to=local or to=live\n");
        exit(1);
    }
    $env = @parse_ini_file((getenv('HOME') ?: '/home/austin') . '/.config/groddle/live-api.env') ?: [];
    if (($env['GRODDLE_API_USER'] ?? '') === '' || ($env['GRODDLE_API_PASS'] ?? '') === '') {
        fwrite(STDERR, "No live application password in ~/.config/groddle/live-api.env\n");
        exit(1);
    }
    $site = rtrim($opts['site'] ?? 'https://groddleafternoon.com', '/');
    $body = json_encode(['ideas' => $rows], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\nAuthorization: Basic " . base64_encode($env['GRODDLE_API_USER'] . ':' . $env['GRODDLE_API_PASS']) . "\r\n",
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 60,
    ]]);
    $answer = @file_get_contents($site . '/wp-json/groddle/v1/admin/idea-list', false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m) === 1) {
            $code = (int) $m[1];
        }
    }
    $out(['ok' => $code === 200, 'to' => $site, 'status' => $code, 'answer' => json_decode((string) $answer, true) ?? mb_substr((string) $answer, 0, 300)] + $summary);
    if ($code !== 200) {
        exit(1);
    }
    return;
}

fwrite(STDERR, "Unknown command: {$cmd} (words-import, words-missing, check, publish)\n");
exit(1);
