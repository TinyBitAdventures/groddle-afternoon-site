<?php
/**
 * CLI helper for the local Explainer decision studio (/explainer, AdminExplainer) and the
 * single-source Groddle ideas list (/explainer/ideas, AdminIdeas).
 *
 * Run from Cove's WordPress webroot (~/Cove/Sites/groddle.localhost/public):
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php list
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php push file=/path/to/round.json
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php read slug=dec-14-15-checks
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php mark-built slug=dec-14-15-checks
 *
 * Ideas (single source of truth in Cove's groddle_explainer_ideas table):
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php ideas-list [status=new|planned|liked|unread|all] [area=...] [q=...] [rec=build|smaller|later|skip|done|none|next] [sort=newest|oldest|mentions|changed|worth]
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php ideas-get id=I593
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php ideas-add title="..." detail="..." [area=homes] [who=a,b] [sources="report #123"] [glitch=new] [status=new] [file=/path/to/idea.json]
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php ideas-set id=I593 [status=built] [outcome="..."] [add_who=...] [add_source=...] [area=...] [ack=1] [force=1]
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php ideas-design id=I593 file=design.json [before=today.png after=idea.png | picture=pair.webp]
 *       (a recommendation and its pictures, shown on the idea's card. design.json: verdict build|smaller|later|skip|done, size Small|Medium|Large,
 *        impact Low|Medium|High, headline, rec, today, after, how[], ask[], risk, glitchNote, with[], next (place in "Build next"), nextWhy, nav.
 *        Only what you give changes. before and after are 1280x960 each; a pair is both side by side, 2560x960.)
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php ideas-pull
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php ideas-ack id=I593 | file=/path/to/changes.json
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php ideas-normalize-areas
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php ideas-export [file=/path/to/research/ideas/ideas.json]
 *
 * Clothes players asked for (/explainer/clothes, AdminClothes; the requests are live's Made for you):
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php clothes-pull                (reads live again; what waits, and what Austin said)
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php clothes-draft id=<request> file=/a.svg name="..." changed="what changed, to Austin" note="to the player" pics=/dir/<name>
 *       (a draft for Austin to look at; pics: <name>-stand.webp, -walk, -jump, -back. A draft of the same name replaces the last.)
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php clothes-pics piece=<line id> pics=/dir/<name>   (pictures of a version already sent)
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php clothes-drop draft=<id>[,<id>]   (takes open drafts out of the queue; the player sees nothing)
 *   wp eval-file wp-content/themes/groddle/bin/explainer.php clothes-send [draft=<id>] [go=1] [force=1]
 *       (writes to LIVE, and the player sees it at once: only when Austin says to. Sends the drafts he marked; without go=1 it only lists them.)
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Groddle\\Minn\\';
    if (str_starts_with($class, $prefix) && is_file($file = dirname(__DIR__) . '/src/' . substr($class, strlen($prefix)) . '.php')) {
        require $file;
    }
});

use Groddle\Minn\AdminClothes;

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

if ($cmd === 'ideas-list') {
    $res = Groddle\Minn\AdminIdeas::listIdeas($db, [
        'status' => $opts['status'] ?? 'all',
        'area' => $opts['area'] ?? '',
        'glitch' => $opts['glitch'] ?? '',
        'rec' => $opts['rec'] ?? '',
        'q' => $opts['q'] ?? '',
        'sort' => $opts['sort'] ?? 'newest',
    ]);
    $limit = isset($opts['limit']) ? max(1, (int) $opts['limit']) : 0;
    if ($limit > 0) {
        $res['ideas'] = array_slice($res['ideas'], 0, $limit);
    }
    echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    return;
}

if ($cmd === 'ideas-get') {
    $id = $opts['id'] ?? '';
    $idea = Groddle\Minn\AdminIdeas::getIdea($db, $id);
    if ($idea === null) {
        fwrite(STDERR, "Idea not found: {$id}\n");
        exit(1);
    }
    $idea['history'] = Groddle\Minn\AdminIdeas::history($db, $id);
    echo json_encode(['idea' => $idea], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    return;
}

if ($cmd === 'ideas-add') {
    $payload = [];
    if (!empty($opts['file'])) {
        if (!is_file($opts['file'])) {
            fwrite(STDERR, "File not found: {$opts['file']}\n");
            exit(1);
        }
        $decoded = json_decode((string) file_get_contents($opts['file']), true);
        if (!is_array($decoded)) {
            fwrite(STDERR, "Invalid JSON in {$opts['file']}\n");
            exit(1);
        }
        $payload = $decoded;
    }
    $splitCsv = static fn (string $s): array => array_values(array_filter(array_map('trim', explode(',', $s)), static fn (string $v): bool => $v !== ''));
    foreach (['title', 'detail', 'area', 'origin', 'glitch', 'status', 'outcome', 'notes'] as $k) {
        if (isset($opts[$k])) {
            $payload[$k] = $opts[$k];
        }
    }
    if (isset($opts['first_seen'])) {
        $payload['firstSeen'] = $opts['first_seen'];
    }
    if (isset($opts['who'])) {
        $payload['who'] = $splitCsv($opts['who']);
    }
    if (isset($opts['sources'])) {
        $payload['sources'] = $splitCsv($opts['sources']);
    }
    if (isset($opts['register'])) {
        $payload['register'] = $splitCsv($opts['register']);
    }
    if (trim((string) ($payload['title'] ?? '')) === '') {
        fwrite(STDERR, "Pass title=\"...\" (or file=/path/to/idea.json)\n");
        exit(1);
    }
    $actor = $opts['actor'] ?? 'agent';
    $idea = Groddle\Minn\AdminIdeas::createIdea($db, $payload, 0, $actor);
    echo json_encode(['ok' => true, 'idea' => $idea], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    return;
}

if ($cmd === 'ideas-set') {
    $id = $opts['id'] ?? '';
    if ($id === '') {
        fwrite(STDERR, "Pass id=I593\n");
        exit(1);
    }
    $splitCsv = static fn (string $s): array => array_values(array_filter(array_map('trim', explode(',', $s)), static fn (string $v): bool => $v !== ''));
    $patch = [];
    foreach (['title', 'detail', 'area', 'origin', 'glitch', 'status', 'outcome', 'notes'] as $k) {
        if (isset($opts[$k])) {
            $patch[$k] = $opts[$k];
        }
    }
    if (isset($opts['add_who'])) {
        $patch['addWho'] = $splitCsv($opts['add_who']);
    }
    if (isset($opts['add_source'])) {
        $patch['addSource'] = $splitCsv($opts['add_source']);
    }
    if (isset($opts['add_register'])) {
        $patch['addRegister'] = $splitCsv($opts['add_register']);
    }
    if (!empty($opts['ack']) && $opts['ack'] !== '0') {
        $patch['ack'] = true;
    }
    if (!empty($opts['force']) && $opts['force'] !== '0') {
        $patch['force'] = true;
    }
    $actor = $opts['actor'] ?? 'agent';
    $idea = Groddle\Minn\AdminIdeas::agentUpdate($db, $id, $patch, $actor);
    if ($idea === null) {
        fwrite(STDERR, "Idea not found: {$id}\n");
        exit(1);
    }
    echo json_encode(['ok' => true, 'idea' => $idea], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    return;
}

if ($cmd === 'ideas-design') {
    $id = Groddle\Minn\AdminIdeas::cleanKey($opts['id'] ?? '');
    $patch = [];
    if (!empty($opts['file'])) {
        $patch = json_decode((string) @file_get_contents($opts['file']), true);
        if (!is_array($patch)) {
            fwrite(STDERR, "No readable JSON in {$opts['file']}\n");
            exit(1);
        }
    }
    unset($patch['picture']);
    if ($id === '' || Groddle\Minn\AdminIdeas::getIdea($db, $id) === null) {
        fwrite(STDERR, "Idea not found: {$id}\n");
        exit(1);
    }
    $pair = null;
    if (!empty($opts['picture'])) {
        $bytes = (string) @file_get_contents($opts['picture']);
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] !== 2560 || $size[1] !== 960 || $size['mime'] !== 'image/webp') {
            fwrite(STDERR, "picture= takes a 2560x960 WebP: today on the left half, the idea on the right\n");
            exit(1);
        }
        $pair = $bytes;
    } elseif (!empty($opts['before']) && !empty($opts['after'])) {
        $canvas = imagecreatetruecolor(2560, 960);
        foreach ([$opts['before'], $opts['after']] as $n => $path) {
            $img = @imagecreatefromstring((string) @file_get_contents($path));
            if ($img === false) {
                fwrite(STDERR, "Not a picture: {$path}\n");
                exit(1);
            }
            imagecopyresampled($canvas, $img, $n * 1280, 0, 0, 0, 1280, 960, imagesx($img), imagesy($img));
        }
        ob_start();
        imagewebp($canvas, null, 82);
        $pair = (string) ob_get_clean();
    }
    if ($pair !== null) {
        // The site's own uploads (this runs from its webroot; the theme there is a link to the repo).
        $dir = getcwd() . '/wp-content/uploads/' . Groddle\Minn\AdminIdeas::PICTURES;
        if (!is_dir(dirname($dir)) || (!is_dir($dir) && !mkdir($dir, 0755))) {
            fwrite(STDERR, "Could not make {$dir}\n");
            exit(1);
        }
        file_put_contents("{$dir}/{$id}.webp", $pair);
        $patch['picture'] = "{$id}.webp";
    }
    $idea = Groddle\Minn\AdminIdeas::setDesign($db, $id, $patch);
    echo json_encode(['ok' => true, 'id' => $id, 'design' => $idea['design'] ?? null], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    return;
}

if ($cmd === 'ideas-normalize-areas') {
    $actor = $opts['actor'] ?? 'agent';
    $out = Groddle\Minn\AdminIdeas::normalizeAllAreas($db, $actor);
    echo json_encode(['ok' => true] + $out, JSON_PRETTY_PRINT) . "\n";
    return;
}

if ($cmd === 'ideas-export') {
    $export = Groddle\Minn\AdminIdeas::exportAll($db);
    $json = json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    if (!empty($opts['file'])) {
        file_put_contents($opts['file'], $json);
        echo json_encode(['ok' => true, 'file' => $opts['file'], 'count' => count($export['ideas'])]) . "\n";
    } else {
        echo $json;
    }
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

if (str_starts_with($cmd, 'clothes-')) {
    $say = static function (array $data): void {
        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    };
    $fail = static function (string $why): never {
        fwrite(STDERR, $why . "\n");
        exit(1);
    };
    if (!AdminClothes::here()) {
        $fail('No live application password in ~/.config/groddle/live-api.env');
    }
    AdminClothes::ensureTables($db);
    $drafts = $db->table(AdminClothes::DRAFTS);
    $uploads = getcwd() . '/wp-content/uploads';
    $folder = $uploads . '/' . AdminClothes::PICTURES;
    /** Copies a version's pictures from one name to another. */
    $pictures = static function (string $from, string $to) use ($folder, $fail): int {
        if (!is_dir($folder) && !mkdir($folder, 0755, true)) {
            $fail("Could not make {$folder}");
        }
        $n = 0;
        foreach (AdminClothes::POSES as $pose) {
            $size = is_file("{$from}-{$pose}.webp") ? @getimagesize("{$from}-{$pose}.webp") : false;
            $n += $size !== false && $size['mime'] === 'image/webp' && copy("{$from}-{$pose}.webp", "{$folder}/{$to}-{$pose}.webp") ? 1 : 0;
        }
        return $n;
    };

    if ($cmd === 'clothes-pull') {
        $n = AdminClothes::pull($db) ?? $fail('The live site did not answer.');
        $list = AdminClothes::listing($db, $uploads)['requests'];
        $say(['requests' => $n, 'open' => array_values(array_filter($list, static fn (array $r): bool => in_array($r['stage'], ['look', 'change', 'draw', 'send'], true)))]);
        return;
    }
    if ($cmd === 'clothes-draft') {
        $svg = (string) @file_get_contents($opts['file'] ?? '');
        $why = Groddle\Minn\BuilderOps::outfitRefusal($svg);
        if ($why !== null) {
            $fail($why);
        }
        $request = (int) ($opts['id'] ?? 0);
        if ($db->value('SELECT 1 FROM ' . $db->table(AdminClothes::TABLE) . ' WHERE request_id = ?', [$request]) === null) {
            $fail('No such request here. Run clothes-pull first.');
        }
        if (trim($opts['name'] ?? '') === '') {
            $fail('Pass name="...", what the piece is called.');
        }
        $id = AdminClothes::addDraft($db, $request, $opts['name'], $svg, $opts['changed'] ?? '', $opts['note'] ?? '');
        $say(['ok' => true, 'draft' => $id, 'pictures' => $pictures($opts['pics'] ?? '', "draft-{$id}")]);
        return;
    }
    if ($cmd === 'clothes-pics') {
        $say(['ok' => true, 'pictures' => $pictures($opts['pics'] ?? '', 'piece-' . (int) ($opts['piece'] ?? 0))]);
        return;
    }
    if ($cmd === 'clothes-drop') {
        $dropped = [];
        foreach (array_filter(array_map('intval', explode(',', $opts['draft'] ?? ''))) as $id) {
            if ($db->execute("UPDATE {$drafts} SET state = 'dropped', updated_at = ? WHERE id = ? AND state IN ('new', 'send', 'change')", [gmdate('Y-m-d H:i:s'), $id]) === 1) {
                $dropped[] = $id;
            }
        }
        $say(['ok' => true, 'dropped' => $dropped]);
        return;
    }
    if ($cmd === 'clothes-send') {
        AdminClothes::pull($db) ?? $fail('The live site did not answer.');
        $one = (int) ($opts['draft'] ?? 0);
        $lines = [];
        foreach (AdminClothes::listing($db, $uploads)['requests'] as $r) {
            $lines[(int) $r['id']] = $r;
        }
        foreach ($db->rows("SELECT * FROM {$drafts} WHERE state = 'send'" . ($one > 0 ? " AND id = {$one}" : '') . ' ORDER BY id') as $d) {
            $r = $lines[(int) $d['request_id']] ?? null;
            $row = ['draft' => (int) $d['id'], 'request' => (int) $d['request_id'], 'player' => $r['character'] ?? '', 'name' => $d['name'], 'note' => $d['note']];
            $newer = array_filter($r['lines'] ?? [], static fn (array $l): bool => in_array($l['kind'], ['ask', 'note'], true) && $l['at'] > str_replace(' ', 'T', (string) $d['created_at']) . 'Z');
            if ($r === null || !in_array($r['state'], ['waiting', 'ready'], true)) {
                $say($row + ['skipped' => 'That request is closed.']);
                continue;
            }
            if ($newer !== [] && ($opts['force'] ?? '') !== '1') {
                $say($row + ['skipped' => 'They wrote again after this was drawn (force=1 sends it anyway).']);
                continue;
            }
            if (($opts['go'] ?? '') !== '1') {
                $say($row + ['would' => 'send']);
                continue;
            }
            [$code, $answer] = AdminClothes::live('admin/clothing/requests/' . (int) $d['request_id'], ['act' => 'send', 'svg' => $d['svg'], 'note' => (string) $d['note'], 'name' => $d['name']]);
            if ($code !== 200) {
                $say($row + ['failed' => $code, 'answer' => $answer]);
                continue;
            }
            $db->execute("UPDATE {$drafts} SET state = 'sent', updated_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s'), (int) $d['id']]);
            AdminClothes::pull($db);
            $piece = 0;
            foreach (AdminClothes::listing($db, $uploads)['requests'] as $now) {
                if ((int) $now['id'] === (int) $d['request_id']) {
                    foreach ($now['lines'] as $l) {
                        $piece = $l['kind'] === 'piece' ? (int) $l['id'] : $piece;
                    }
                }
            }
            $say($row + ['sent' => true, 'piece' => $piece, 'pictures' => $piece > 0 ? $pictures("{$folder}/draft-{$d['id']}", "piece-{$piece}") : 0]);
        }
        return;
    }
}

if ($cmd === 'ideas-ack') {
    if (!empty($opts['id'])) {
        $idea = Groddle\Minn\AdminIdeas::getIdea($db, $opts['id']);
        if ($idea === null) {
            fwrite(STDERR, "Idea not found: {$opts['id']}\n");
            exit(1);
        }
        $n = !empty($idea['changedAt']) ? Groddle\Minn\AdminIdeas::ack($db, [['id' => $idea['id'], 'changedAt' => $idea['changedAt']]]) : 0;
        echo json_encode(['ok' => true, 'acked' => $n]) . "\n";
        return;
    }
    $file = $opts['file'] ?? '';
    $payload = $file !== '' && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($payload) || !is_array($payload['changes'] ?? null)) {
        fwrite(STDERR, "Pass id=I593 or file=/path/to/changes.json (ideas-pull's output)\n");
        exit(1);
    }
    echo json_encode(['ok' => true, 'acked' => Groddle\Minn\AdminIdeas::ack($db, $payload['changes'])]) . "\n";
    return;
}

fwrite(STDERR, "Unknown command: {$cmd} (use list, read, push, mark-built, ideas-list, ideas-get, ideas-add, ideas-set, ideas-pull, ideas-ack, ideas-normalize-areas, ideas-export)\n");
exit(1);
