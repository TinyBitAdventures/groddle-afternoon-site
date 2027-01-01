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
 *
 * Pictures (Austin 2026-12-30): an idea's sketch (uploads/ideas/<I#>.webp, today at the left, the idea at the right)
 * stays here until somebody has looked at it and let it through; one drawn again since has to be looked at again.
 * Look for real players' avatars, names and snaps, photographs, other games' art and anything private.
 *   … idea-list.php pictures-new                    sketches nobody has let through yet, and ones drawn again since
 *   … idea-list.php pictures-ok ids=I7,I8|all       let them through (all = every one pictures-new lists)
 *   … idea-list.php pictures-no ids=I800 [why=...]  never show these (pictures-new leaves them out)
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
// The picture that was looked at: the sha1 of its file when it may be shown, or "no" when it never may.
if ($db->rows("SHOW COLUMNS FROM {$words} LIKE 'picture_ok'") === []) {
    $db->execute("ALTER TABLE {$words} ADD COLUMN picture_ok varchar(40) NOT NULL DEFAULT ''");
}
$ideasTable = $db->table('groddle_explainer_ideas');
$sketch = static fn (string $key): string => rtrim(ABSPATH, '/') . "/wp-content/uploads/ideas/{$key}.webp";

/** What game version is currently live (from live=vX.Y.Z or spike/tools/deploy/live.json), or '' if unknown/all. */
$liveVersion = static function () use ($opts): string {
    $given = trim((string) ($opts['live'] ?? ''));
    if ($given === 'all') {
        return '';
    }
    if ($given !== '') {
        return preg_match('/^v?\d{1,3}\.\d{1,3}\.\d{1,3}$/i', $given) === 1 ? 'v' . ltrim($given, 'vV') : '';
    }
    $candidates = [];
    if (($gameDir = getenv('GRODDLE_GAME_DIR')) !== false && $gameDir !== '') {
        $candidates[] = rtrim($gameDir, '/') . '/tools/deploy/live.json';
    }
    $realBin = realpath(__DIR__) ?: __DIR__;
    $candidates[] = dirname($realBin, 2) . '/spike/tools/deploy/live.json';
    $candidates[] = dirname($realBin, 2) . '/groddle-afternoon/tools/deploy/live.json';
    foreach ($candidates as $path) {
        if (is_file($path)) {
            $d = json_decode((string) @file_get_contents($path), true);
            $g = is_array($d) ? trim((string) ($d['game'] ?? '')) : '';
            if (preg_match('/^v?\d{1,3}\.\d{1,3}\.\d{1,3}$/i', $g) === 1) {
                return 'v' . ltrim($g, 'vV');
            }
        }
    }
    return '';
};
$liveVer = $liveVersion();

/** Not players: our own passes over the old recordings and code, the team, and anybody who argued against the idea. */
$notPlayer = static fn (string $who): bool => preg_match('/^Glitch (CC0|Deep|GSJS|Media|Ref)\b|^(Austin|Aeghor)$|^Neon\'s review\b|\(con\)/', $who) === 1;

if (in_array($cmd, ['pictures-new', 'pictures-ok', 'pictures-no'], true)) {
    $new = [];
    foreach ($db->rows("SELECT idea_key, picture_ok FROM {$words} WHERE hidden = 0 AND picture_ok <> 'no'") as $w) {
        $file = $sketch((string) $w['idea_key']);
        if (is_file($file) && sha1_file($file) !== $w['picture_ok']) {
            $new[] = (string) $w['idea_key'];
        }
    }
    natsort($new);
    $new = array_values($new);
    if ($cmd === 'pictures-new') {
        $out(['to look at' => count($new), 'ids' => $new]);
        return;
    }
    $ids = ($opts['ids'] ?? '') === 'all' && $cmd === 'pictures-ok' ? $new : array_filter(array_map('trim', explode(',', $opts['ids'] ?? '')));
    $done = [];
    $not = [];
    foreach ($ids as $key) {
        if (preg_match('/^I\d{1,6}$/', $key) !== 1 || !is_file($sketch($key)) || (int) $db->value("SELECT COUNT(*) FROM {$words} WHERE idea_key = ?", [$key]) === 0) {
            $not[] = $key;
            continue;
        }
        $db->execute("UPDATE {$words} SET picture_ok = ? WHERE idea_key = ?", [$cmd === 'pictures-ok' ? sha1_file($sketch($key)) : 'no', $key]);
        $done[] = $key;
    }
    $out(['ok' => $not === [], $cmd => count($done), 'no sketch or no public words' => $not]);
    return;
}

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
                "INSERT INTO {$words} (idea_key, title, note, hidden, why, version, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)"
                . ' ON DUPLICATE KEY UPDATE title = VALUES(title), note = VALUES(note), hidden = VALUES(hidden), why = VALUES(why), version = VALUES(version), updated_at = VALUES(updated_at)',
                [$key, mb_substr(trim($r['title']), 0, 160), mb_substr(trim((string) ($r['note'] ?? '')), 0, 400), !empty($r['hidden']) ? 1 : 0, mb_substr((string) ($r['why'] ?? ''), 0, 255), (string) ($r['version'] ?? ''), $now]
            );
            $n++;
        }
    }
    $out(['ok' => true, 'imported' => $n]);
    return;
}

/**
 * One idea's sketch cut into its two pictures with their thumbnails, by the names they are published under:
 * [name => [bytes, small bytes]]. Kept in uploads/ideas/cut/ by the sketch's sha1, as 450 of them take a while.
 */
$cut = static function (int $num, string $file, string $sha): array {
    $dir = dirname($file) . '/cut';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $webp = static function (GdImage $im, int $quality): string {
        ob_start();
        imagewebp($im, null, $quality);
        return (string) ob_get_clean();
    };
    $whole = null;
    $made = [];
    foreach (['before', 'idea'] as $at => $kind) {
        $kept = "{$dir}/{$num}-" . substr($sha, 0, 12) . "-{$kind}";
        if (!is_file("{$kept}.webp") || !is_file("{$kept}-s.webp")) {
            $whole ??= imagecreatefromwebp($file);
            if ($whole === false || $whole === null) {
                return [];
            }
            $w = intdiv(imagesx($whole), 2);
            foreach ([['', IdeaList::PICTURE_W, IdeaList::PICTURE_H, 84], ['-s', IdeaList::THUMB_W, IdeaList::THUMB_H, 78]] as [$end, $tw, $th, $quality]) {
                $one = imagecreatetruecolor($tw, $th);
                imagecopyresampled($one, $whole, 0, 0, $at * $w, 0, $tw, $th, $w, imagesy($whole));
                file_put_contents("{$kept}{$end}.webp", $webp($one, $quality));
            }
        }
        $bytes = (string) file_get_contents("{$kept}.webp");
        $made["{$num}-{$at}-{$kind}-" . substr(sha1($bytes), 0, 12) . '.webp'] = [$bytes, (string) file_get_contents("{$kept}-s.webp")];
    }
    return $made;
};

/** The players' list from the Explainer and the public words: [rows, refused, missing, hidden, pictures by name, sketches to look at, waiting for next release]. */
$build = static function (bool $forLive = false) use ($db, $ideasTable, $words, $sketch, $cut, $notPlayer, $liveVer): array {
    $ideas = $db->rows("SELECT i.idea_key, i.num, i.status, i.area, i.outcome, i.who_json, i.sources_json, w.title AS w_title, w.note AS w_note, w.hidden AS w_hidden, w.version AS w_version, w.picture_ok AS w_picture FROM {$ideasTable} i LEFT JOIN {$words} w ON w.idea_key = i.idea_key COLLATE utf8mb4_unicode_ci ORDER BY i.num");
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
    $pictures = [];
    $unseen = [];
    $waiting = [];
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
            $isFuture = $liveVer !== '' && (
                ($version !== '' && version_compare(ltrim($version, 'vV'), ltrim($liveVer, 'vV'), '>'))
                || ($version === '' && preg_match('/\b(next release|unreleased|not released|on main)\b/i', (string) $i['outcome']) === 1)
            );
            if ($isFuture) {
                $waiting[] = $key;
                if ($forLive) {
                    // Never tell live players an idea is "In the game" before its release ships.
                    $status = 'list';
                    $version = '';
                }
            }
        }
        $reports = [];
        foreach (json_decode((string) $i['sources_json'], true) ?: [] as $s) {
            if (!is_string($s)) {
                continue;
            }
            $trimmed = trim($s);
            // #2329: only treat explicit report/ticket references (or standalone bare #N source tags) as
            // bug report IDs — never board/forum thread/post IDs, refs.db IDs, error codes, or explainer call numbers.
            if (preg_match('/^\s*#(\d{1,7})(?:\s*\([^)]*\))?\s*$/', $trimmed, $bare)) {
                $reports[(int) $bare[1]] = true;
                continue;
            }
            if (preg_match_all('/\b(?:report|ticket)s?\s*#(\d{1,7})(?:\s*(?:,|&|and|\/)\s*#(\d{1,7}))*/i', $trimmed, $groups, PREG_SET_ORDER)) {
                foreach ($groups as $g) {
                    if (preg_match_all('/#(\d{1,7})\b/', $g[0], $mm)) {
                        foreach ($mm[1] as $t) {
                            $reports[(int) $t] = true;
                        }
                    }
                }
            }
        }
        $who = array_unique(array_filter(array_map(static fn (mixed $w): string => mb_strtolower(trim((string) $w)), array_filter(json_decode((string) $i['who_json'], true) ?: [], static fn (mixed $w): bool => is_string($w) && !$notPlayer(trim($w)))), 'strlen'));
        $pics = [];
        $file = $sketch($key);
        if ((string) $i['w_picture'] !== 'no' && is_file($file)) {
            $sha = (string) sha1_file($file);
            if ($sha === (string) $i['w_picture']) {
                $pics = $cut((int) $i['num'], $file, $sha);
            } else {
                $unseen[] = $key;
            }
        }
        $row = [
            'num' => (int) $i['num'],
            'title' => (string) $i['w_title'],
            'note' => (string) $i['w_note'],
            'area' => isset(IdeaList::AREAS[(string) $i['area']]) ? (string) $i['area'] : '',
            'status' => $status,
            'version' => $version,
            'asked' => count($who),
            'reports' => array_keys($reports),
            'pics' => array_keys($pics),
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
        $pictures += $pics;
    }
    return [$rows, $refused, $missing, $hidden, $pictures, $unseen, $waiting];
};

if ($cmd === 'words-missing') {
    [, , $missing] = $build();
    $out(['missing' => $missing]);
    return;
}

if ($cmd === 'check' || $cmd === 'publish') {
    $to = $opts['to'] ?? 'local';
    $forLive = $cmd === 'publish' && $to === 'live';
    if ($forLive && $liveVer === '' && trim((string) ($opts['live'] ?? '')) !== 'all') {
        fwrite(STDERR, "Live version is unknown; pass live=vX.Y.Z (or live=all to publish every built idea).\n");
        exit(1);
    }
    [$rows, $refused, $missing, $hidden, $pictures, $unseen, $waiting] = $build($forLive);
    $summary = [
        'ideas' => count($rows),
        'live version' => $liveVer,
        'waiting for next release' => count($waiting),
        'with pictures' => count(array_filter($rows, static fn (array $r): bool => $r['pics'] !== [])),
        'pictures to look at' => $unseen,
        'hidden' => $hidden,
        'missing words' => count($missing),
        'refused' => $refused,
    ];
    if ($cmd === 'check') {
        $summary['missing'] = $missing;
        $out($summary);
        return;
    }
    if ($refused !== []) {
        $out(['ok' => false, 'message' => 'Fix the refused ideas first (their public words), then publish.'] + $summary);
        exit(1);
    }
    if ($to === 'local') {
        $folder = IdeaList::folder();
        $held = array_fill_keys(IdeaList::pictures($folder), true);
        foreach (array_diff_key($pictures, $held) as $name => [$bytes, $small]) {
            $why = IdeaList::savePicture($folder, $name, $bytes, $small);
            if ($why !== null) {
                fwrite(STDERR, "{$name}: {$why}\n");
                exit(1);
            }
        }
        IdeaList::replaceAll($db, $rows, time());
        IdeaList::prune($folder, $rows);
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
    /** One call to the live site: [status, answer]. */
    $ask = static function (string $method, string $path, ?array $body = null) use ($env, $site): array {
        $http = [
            'method' => $method,
            'header' => "Content-Type: application/json\r\nAuthorization: Basic " . base64_encode($env['GRODDLE_API_USER'] . ':' . $env['GRODDLE_API_PASS']) . "\r\n",
            'ignore_errors' => true,
            'timeout' => 60,
        ];
        if ($body !== null) {
            $http['content'] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $answer = @file_get_contents($site . '/wp-json/groddle/v1/admin/idea-list' . $path, false, stream_context_create(['http' => $http]));
        $code = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m) === 1) {
                $code = (int) $m[1];
            }
        }
        return [$code, (string) $answer];
    };
    // The pictures the site hasn't got go first, one at a time; the list that names them goes last.
    [$code, $answer] = $ask('GET', '/pictures');
    $names = $code === 200 ? (json_decode($answer, true)['pictures'] ?? null) : null;
    if (!is_array($names)) {
        if ($code !== 404) {
            $out(['ok' => false, 'to' => $site, 'status' => $code, 'message' => 'The site did not say which pictures it holds; nothing was sent.']);
            exit(1);
        }
        // A site from before the pictures takes the list as it always has.
        foreach ($rows as $n => $row) {
            unset($rows[$n]['pics']);
        }
        $names = array_keys($pictures);
    }
    $sent = 0;
    foreach (array_diff_key($pictures, array_fill_keys($names, true)) as $name => [$bytes, $small]) {
        [$code, $answer] = $ask('POST', '/pictures', ['name' => $name, 'data' => base64_encode($bytes), 'small' => base64_encode($small)]);
        if ($code !== 200) {
            $out(['ok' => false, 'to' => $site, 'status' => $code, 'picture' => $name, 'sent' => $sent, 'answer' => mb_substr($answer, 0, 300), 'message' => 'Stopped; the list was not changed. Run it again to carry on.']);
            exit(1);
        }
        $sent++;
    }
    [$code, $answer] = $ask('POST', '', ['ideas' => $rows]);
    $out(['ok' => $code === 200, 'to' => $site, 'status' => $code, 'pictures sent' => $sent, 'answer' => json_decode((string) $answer, true) ?? mb_substr((string) $answer, 0, 300)] + $summary);
    if ($code !== 200) {
        exit(1);
    }
    return;
}

fwrite(STDERR, "Unknown command: {$cmd} (words-import, words-missing, pictures-new, pictures-ok, pictures-no, check, publish)\n");
exit(1);
