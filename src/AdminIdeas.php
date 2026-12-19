<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * The ideas list in the Explainer (/explainer/ideas, Austin 2026-12-19): the player ideas Claude
 * collects (research/ideas/ideas.json) shown as a persistent list, where Austin notes on an idea and
 * marks it to build, like, or decline.
 *
 * Ownership: the idea's words and facts come from ideas.json (bin/explainer.php ideas-push); Austin's
 * status changes and notes are made here and go back to ideas.json with ideas-pull, which lists the
 * changes made since the last pull (admin_changed_at after pulled_at). A push never overwrites an
 * unpulled status change or a note.
 *
 * Player content (names, ticket numbers): these rows are pushed only into the local site's database,
 * never live. Routes are administrators only (manage_options).
 */
final readonly class AdminIdeas
{
    public const ADMIN = 'manage_options';
    public const IDEAS_TABLE = 'groddle_explainer_ideas';
    public const HISTORY_TABLE = 'groddle_explainer_idea_history';

    /** ideas.json's statuses (research/ideas/build.mjs STATUSES). */
    public const STATUSES = ['new', 'liked', 'planned', 'built', 'declined', 'as-glitch'];
    public const GLITCH = ['restoration', 'new', 'unbuilt', 'unknown'];

    public function __construct(private Seams $minn)
    {
    }

    public static function ensureTables(Db $db): void
    {
        $ideas = $db->table(self::IDEAS_TABLE);
        $history = $db->table(self::HISTORY_TABLE);
        $db->execute(
            "CREATE TABLE IF NOT EXISTS {$ideas} ("
            . "idea_key varchar(12) NOT NULL,"
            . "num int(11) unsigned NOT NULL DEFAULT 0,"
            . "title varchar(255) NOT NULL,"
            . "detail text NULL,"
            . "area varchar(60) NOT NULL DEFAULT '',"
            . "origin varchar(30) NOT NULL DEFAULT '',"
            . "who_json text NULL,"
            . "sources_json text NULL,"
            . "first_seen varchar(10) NOT NULL DEFAULT '',"
            . "mentions int(11) NOT NULL DEFAULT 0,"
            . "glitch varchar(20) NOT NULL DEFAULT 'unknown',"
            . "status varchar(20) NOT NULL DEFAULT 'new',"
            . "outcome text NULL,"
            . "register_json text NULL,"
            . "notes mediumtext NULL,"
            . "admin_changed_at datetime NULL,"
            . "pulled_at datetime NULL,"
            . "updated_at datetime NOT NULL,"
            . "PRIMARY KEY (idea_key),"
            . "KEY status_num (status, num)"
            . ") DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $db->execute(
            "CREATE TABLE IF NOT EXISTS {$history} ("
            . "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,"
            . "idea_key varchar(12) NOT NULL,"
            . "actor_id bigint(20) unsigned NOT NULL DEFAULT 0,"
            . "actor_name varchar(80) NOT NULL DEFAULT '',"
            . "action varchar(40) NOT NULL,"
            . "prev_value varchar(20) NOT NULL DEFAULT '',"
            . "next_value varchar(20) NOT NULL DEFAULT '',"
            . "notes mediumtext NULL,"
            . "created_at datetime NOT NULL,"
            . "PRIMARY KEY (id),"
            . "KEY idea_at (idea_key, created_at)"
            . ") DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    private static function nowSql(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private static function iso(?string $sql): ?string
    {
        if ($sql === null || $sql === '' || str_starts_with($sql, '0000-00-00')) {
            return null;
        }
        return str_replace(' ', 'T', $sql) . 'Z';
    }

    public static function cleanKey(mixed $raw): string
    {
        $s = strtoupper(trim((string) $raw));
        return preg_match('/^I\d{1,8}$/', $s) === 1 ? $s : '';
    }

    private static function cleanStatus(mixed $raw, string $fallback): string
    {
        $s = is_string($raw) ? strtolower(trim($raw)) : '';
        return in_array($s, self::STATUSES, true) ? $s : $fallback;
    }

    /** @return list<string> */
    private static function cleanList(mixed $raw, int $max = 40, int $len = 120): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            $s = trim((string) (is_scalar($v) ? $v : ''));
            if ($s !== '' && !in_array($s, $out, true)) {
                $out[] = mb_substr($s, 0, $len, 'UTF-8');
            }
        }
        return array_slice($out, 0, $max);
    }

    /** @return list<string> */
    private static function decodeList(?string $json): array
    {
        $v = json_decode((string) ($json ?? '[]'), true);
        return is_array($v) ? array_values(array_map('strval', $v)) : [];
    }

    /** @return array<string,mixed> */
    private static function format(array $row, int $historyCount = 0): array
    {
        $changed = isset($row['admin_changed_at']) ? (string) $row['admin_changed_at'] : '';
        $pulled = isset($row['pulled_at']) ? (string) $row['pulled_at'] : '';
        return [
            'id' => (string) $row['idea_key'],
            'num' => (int) $row['num'],
            'title' => (string) $row['title'],
            'detail' => (string) ($row['detail'] ?? ''),
            'area' => (string) ($row['area'] ?? ''),
            'origin' => (string) ($row['origin'] ?? ''),
            'who' => self::decodeList($row['who_json'] ?? null),
            'sources' => self::decodeList($row['sources_json'] ?? null),
            'firstSeen' => (string) ($row['first_seen'] ?? ''),
            'mentions' => (int) ($row['mentions'] ?? 0),
            'glitch' => (string) ($row['glitch'] ?? 'unknown'),
            'status' => (string) ($row['status'] ?? 'new'),
            'outcome' => (string) ($row['outcome'] ?? ''),
            'register' => self::decodeList($row['register_json'] ?? null),
            'notes' => (string) ($row['notes'] ?? ''),
            'changedAt' => self::iso($changed),
            // Austin changed it since Claude last read the list back.
            'unread' => $changed !== '' && ($pulled === '' || strcmp($changed, $pulled) > 0),
            'updatedAt' => self::iso((string) ($row['updated_at'] ?? '')),
            'historyCount' => $historyCount,
        ];
    }

    /**
     * The list, filtered: status (one of STATUSES, 'all', or 'unread'), area, glitch, and a search over
     * the key, title, detail, players, sources and notes. Counts by status and area come with it.
     * @return array{ideas: list<array<string,mixed>>, counts: array<string,mixed>, total: int}
     */
    public static function listIdeas(Db $db, array $filter = []): array
    {
        self::ensureTables($db);
        $t = $db->table(self::IDEAS_TABLE);
        $where = [];
        $params = [];
        $status = strtolower(trim((string) ($filter['status'] ?? 'all')));
        if (in_array($status, self::STATUSES, true)) {
            $where[] = 'status = ?';
            $params[] = $status;
        } elseif ($status === 'unread') {
            $where[] = 'admin_changed_at IS NOT NULL AND (pulled_at IS NULL OR admin_changed_at > pulled_at)';
        } elseif ($status === 'noted') {
            $where[] = "notes IS NOT NULL AND notes <> ''";
        }
        $area = trim((string) ($filter['area'] ?? ''));
        if ($area !== '') {
            $where[] = 'area = ?';
            $params[] = $area;
        }
        $glitch = strtolower(trim((string) ($filter['glitch'] ?? '')));
        if (in_array($glitch, self::GLITCH, true)) {
            $where[] = 'glitch = ?';
            $params[] = $glitch;
        }
        $q = trim((string) ($filter['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(idea_key = ? OR title LIKE ? OR detail LIKE ? OR who_json LIKE ? OR sources_json LIKE ? OR notes LIKE ? OR outcome LIKE ?)';
            array_push($params, strtoupper($q), $like, $like, $like, $like, $like, $like);
        }
        $sort = (string) ($filter['sort'] ?? 'newest');
        $order = match ($sort) {
            'mentions' => 'mentions DESC, num DESC',
            'oldest' => 'num ASC',
            'changed' => 'admin_changed_at IS NULL, admin_changed_at DESC, num DESC',
            default => 'num DESC',
        };
        $rows = $db->rows("SELECT * FROM {$t}" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY {$order} LIMIT 1000", $params);

        $h = $db->table(self::HISTORY_TABLE);
        $histCounts = [];
        foreach ($db->rows("SELECT idea_key, COUNT(*) AS n FROM {$h} GROUP BY idea_key") as $r) {
            $histCounts[(string) $r['idea_key']] = (int) $r['n'];
        }

        $byStatus = array_fill_keys(self::STATUSES, 0);
        foreach ($db->rows("SELECT status, COUNT(*) AS n FROM {$t} GROUP BY status") as $r) {
            $byStatus[(string) $r['status']] = (int) $r['n'];
        }
        $byArea = [];
        foreach ($db->rows("SELECT area, COUNT(*) AS n FROM {$t} GROUP BY area ORDER BY n DESC, area ASC") as $r) {
            $byArea[] = ['area' => (string) $r['area'], 'n' => (int) $r['n']];
        }
        $unread = (int) ($db->row("SELECT COUNT(*) AS n FROM {$t} WHERE admin_changed_at IS NOT NULL AND (pulled_at IS NULL OR admin_changed_at > pulled_at)")['n'] ?? 0);
        $noted = (int) ($db->row("SELECT COUNT(*) AS n FROM {$t} WHERE notes IS NOT NULL AND notes <> ''")['n'] ?? 0);
        $total = (int) ($db->row("SELECT COUNT(*) AS n FROM {$t}")['n'] ?? 0);

        return [
            'ideas' => array_map(static fn (array $r): array => self::format($r, $histCounts[(string) $r['idea_key']] ?? 0), $rows),
            'counts' => ['status' => $byStatus, 'area' => $byArea, 'unread' => $unread, 'noted' => $noted],
            'total' => $total,
        ];
    }

    /** @return array<string,mixed>|null */
    public static function getIdea(Db $db, string $key): ?array
    {
        self::ensureTables($db);
        $key = self::cleanKey($key);
        if ($key === '') {
            return null;
        }
        $row = $db->row('SELECT * FROM ' . $db->table(self::IDEAS_TABLE) . ' WHERE idea_key = ?', [$key]);
        if ($row === null) {
            return null;
        }
        $n = (int) ($db->row('SELECT COUNT(*) AS n FROM ' . $db->table(self::HISTORY_TABLE) . ' WHERE idea_key = ?', [$key])['n'] ?? 0);
        return self::format($row, $n);
    }

    private static function record(Db $db, string $key, int $actorId, string $actorName, string $action, string $prev, string $next, ?string $notes): void
    {
        $h = $db->table(self::HISTORY_TABLE);
        $now = self::nowSql();
        if ($action === 'note') {
            // Typing autosaves: one history row per two minutes of note edits.
            $recent = $db->row("SELECT id, created_at FROM {$h} WHERE idea_key = ? AND actor_id = ? AND action = 'note' ORDER BY id DESC LIMIT 1", [$key, $actorId]);
            if ($recent !== null) {
                $age = time() - (int) strtotime((string) $recent['created_at'] . ' UTC');
                if ($age >= 0 && $age <= 120) {
                    $db->execute("UPDATE {$h} SET notes = ?, created_at = ? WHERE id = ?", [$notes, $now, (int) $recent['id']]);
                    return;
                }
            }
        }
        $db->execute(
            "INSERT INTO {$h} (idea_key, actor_id, actor_name, action, prev_value, next_value, notes, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            [$key, $actorId, mb_substr($actorName, 0, 80, 'UTF-8'), $action, $prev, $next, $notes, $now]
        );
    }

    /**
     * Austin's change on one idea: { status?, notes? }. Marks it unread for Claude's next pull.
     * @return array<string,mixed>|null
     */
    public static function updateIdea(Db $db, string $key, array $patch, int $actorId, string $actorName): ?array
    {
        self::ensureTables($db);
        $key = self::cleanKey($key);
        $t = $db->table(self::IDEAS_TABLE);
        $row = $key === '' ? null : $db->row("SELECT * FROM {$t} WHERE idea_key = ?", [$key]);
        if ($row === null) {
            return null;
        }
        $prevStatus = (string) $row['status'];
        $nextStatus = array_key_exists('status', $patch) ? self::cleanStatus($patch['status'], $prevStatus) : $prevStatus;
        $prevNotes = (string) ($row['notes'] ?? '');
        $nextNotes = array_key_exists('notes', $patch) ? mb_substr(trim((string) $patch['notes']), 0, 20000, 'UTF-8') : $prevNotes;
        if ($nextStatus === $prevStatus && $nextNotes === $prevNotes) {
            return self::getIdea($db, $key);
        }
        $now = self::nowSql();
        $db->execute(
            "UPDATE {$t} SET status = ?, notes = ?, admin_changed_at = ?, updated_at = ? WHERE idea_key = ?",
            [$nextStatus, $nextNotes, $now, $now, $key]
        );
        if ($nextStatus !== $prevStatus) {
            self::record($db, $key, $actorId, $actorName, 'status', $prevStatus, $nextStatus, null);
        }
        if ($nextNotes !== $prevNotes) {
            self::record($db, $key, $actorId, $actorName, 'note', '', '', $nextNotes);
        }
        return self::getIdea($db, $key);
    }

    /** @return list<array<string,mixed>> */
    public static function history(Db $db, string $key, int $limit = 60): array
    {
        self::ensureTables($db);
        $rows = $db->rows(
            'SELECT * FROM ' . $db->table(self::HISTORY_TABLE) . ' WHERE idea_key = ? ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)),
            [self::cleanKey($key)]
        );
        return array_map(static fn (array $r): array => [
            'action' => (string) $r['action'],
            'prev' => (string) $r['prev_value'],
            'next' => (string) $r['next_value'],
            'notes' => (string) ($r['notes'] ?? ''),
            'actorName' => (string) $r['actor_name'],
            'at' => self::iso((string) $r['created_at']),
        ], $rows);
    }

    /**
     * ideas.json into the table (bin/explainer.php ideas-push). Words and facts always follow the file;
     * the status follows it unless Austin changed it here since the last pull; notes are never touched.
     * @return array{added: int, updated: int, keptStatus: list<string>}
     */
    public static function push(Db $db, array $ideas): array
    {
        self::ensureTables($db);
        $t = $db->table(self::IDEAS_TABLE);
        $now = self::nowSql();
        $added = 0;
        $updated = 0;
        $kept = [];
        foreach ($ideas as $i) {
            if (!is_array($i)) {
                continue;
            }
            $key = self::cleanKey($i['id'] ?? '');
            $title = mb_substr(trim((string) ($i['title'] ?? '')), 0, 255, 'UTF-8');
            if ($key === '' || $title === '') {
                continue;
            }
            $glitch = in_array($i['glitch'] ?? '', self::GLITCH, true) ? (string) $i['glitch'] : 'unknown';
            $fields = [
                'num' => (int) substr($key, 1),
                'title' => $title,
                'detail' => trim((string) ($i['detail'] ?? '')),
                'area' => mb_substr(trim((string) ($i['area'] ?? '')), 0, 60, 'UTF-8'),
                'origin' => mb_substr(trim((string) ($i['origin'] ?? '')), 0, 30, 'UTF-8'),
                'who_json' => (string) json_encode(self::cleanList($i['who'] ?? [], 60, 80), JSON_UNESCAPED_UNICODE),
                'sources_json' => (string) json_encode(self::cleanList($i['sources'] ?? [], 60, 160), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'first_seen' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($i['firstSeen'] ?? '')) === 1 ? (string) $i['firstSeen'] : '',
                'mentions' => max(0, (int) ($i['mentions'] ?? 0)),
                'glitch' => $glitch,
                'outcome' => trim((string) ($i['outcome'] ?? '')),
                'register_json' => (string) json_encode(self::cleanList($i['register'] ?? [], 40, 40), JSON_UNESCAPED_UNICODE),
            ];
            $fileStatus = self::cleanStatus($i['status'] ?? 'new', 'new');
            $row = $db->row("SELECT status, admin_changed_at, pulled_at FROM {$t} WHERE idea_key = ?", [$key]);
            if ($row === null) {
                $cols = array_keys($fields);
                $db->execute(
                    "INSERT INTO {$t} (idea_key, " . implode(', ', $cols) . ', status, updated_at) VALUES (?' . str_repeat(', ?', count($cols)) . ', ?, ?)',
                    [$key, ...array_values($fields), $fileStatus, $now]
                );
                $added++;
                continue;
            }
            $changed = (string) ($row['admin_changed_at'] ?? '');
            $pulled = (string) ($row['pulled_at'] ?? '');
            $unread = $changed !== '' && ($pulled === '' || strcmp($changed, $pulled) > 0);
            $status = $unread ? (string) $row['status'] : $fileStatus;
            if ($unread && $status !== $fileStatus) {
                $kept[] = $key;
            }
            $sets = implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($fields)));
            $db->execute("UPDATE {$t} SET {$sets}, status = ?, updated_at = ? WHERE idea_key = ?", [...array_values($fields), $status, $now, $key]);
            $updated++;
        }
        return ['added' => $added, 'updated' => $updated, 'keptStatus' => $kept];
    }

    /**
     * Austin's changes since the last pull (bin/explainer.php ideas-pull): status, notes and when.
     * Read only: ack() marks them read once they are in ideas.json.
     * @return list<array{id: string, title: string, status: string, notes: string, changedAt: ?string}>
     */
    public static function pull(Db $db): array
    {
        self::ensureTables($db);
        $t = $db->table(self::IDEAS_TABLE);
        $rows = $db->rows("SELECT * FROM {$t} WHERE admin_changed_at IS NOT NULL AND (pulled_at IS NULL OR admin_changed_at > pulled_at) ORDER BY admin_changed_at ASC");
        $out = array_map(static fn (array $r): array => [
            'id' => (string) $r['idea_key'],
            'title' => (string) $r['title'],
            'status' => (string) $r['status'],
            'notes' => (string) ($r['notes'] ?? ''),
            'changedAt' => self::iso((string) $r['admin_changed_at']),
        ], $rows);
        return $out;
    }

    /**
     * Mark changes read back, each only if it is still the change that was read ({id, changedAt} from
     * pull): an edit Austin makes while a sync runs stays unread for the next one. Returns how many.
     * @param list<array{id?: mixed, changedAt?: mixed}> $seen
     */
    public static function ack(Db $db, array $seen): int
    {
        self::ensureTables($db);
        $t = $db->table(self::IDEAS_TABLE);
        $n = 0;
        foreach ($seen as $c) {
            $key = self::cleanKey($c['id'] ?? '');
            $at = is_string($c['changedAt'] ?? null) ? str_replace(['T', 'Z'], [' ', ''], $c['changedAt']) : '';
            if ($key === '' || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at) !== 1) {
                continue;
            }
            $db->execute("UPDATE {$t} SET pulled_at = admin_changed_at WHERE idea_key = ? AND admin_changed_at = ?", [$key, $at]);
            $n++;
        }
        return $n;
    }

    private function actor(): array
    {
        $user = $this->minn->user();
        if ($user === null) {
            return [0, 'admin'];
        }
        $name = trim((string) ($user->displayName !== '' ? $user->displayName : $user->login));
        return [$user->id, $name !== '' ? $name : 'admin'];
    }

    #[Route(Method::Get, '/groddle/v1/admin/explainer/ideas', policy: new Policy(Access::Cap, self::ADMIN))]
    public function index(Request $request): Response
    {
        return Response::json(self::listIdeas($this->minn->db, [
            'status' => (string) ($request->query('status') ?? 'all'),
            'area' => (string) ($request->query('area') ?? ''),
            'glitch' => (string) ($request->query('glitch') ?? ''),
            'q' => (string) ($request->query('q') ?? ''),
            'sort' => (string) ($request->query('sort') ?? 'newest'),
        ]))->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, '/groddle/v1/admin/explainer/ideas/{key:[Ii]\d+}', policy: new Policy(Access::Cap, self::ADMIN))]
    public function show(Request $request, string $key): Response
    {
        $idea = self::getIdea($this->minn->db, $key);
        if ($idea === null) {
            throw new RestError('groddle_idea_not_found', 'Idea not found.', 404);
        }
        return Response::json(['idea' => $idea])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Put, '/groddle/v1/admin/explainer/ideas/{key:[Ii]\d+}', policy: new Policy(Access::Cap, self::ADMIN))]
    public function update(Request $request, string $key): Response
    {
        [$actorId, $actorName] = $this->actor();
        $body = $request->json();
        $idea = self::updateIdea($this->minn->db, $key, is_array($body) ? $body : [], $actorId, $actorName);
        if ($idea === null) {
            throw new RestError('groddle_idea_not_found', 'Idea not found.', 404);
        }
        return Response::json(['idea' => $idea])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, '/groddle/v1/admin/explainer/ideas/{key:[Ii]\d+}/history', policy: new Policy(Access::Cap, self::ADMIN))]
    public function historyRoute(Request $request, string $key): Response
    {
        return Response::json(['history' => self::history($this->minn->db, $key)])->withHeader('Cache-Control', 'no-store');
    }
}
