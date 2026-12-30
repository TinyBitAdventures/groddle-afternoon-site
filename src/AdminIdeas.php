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
 * The ideas list in the Explainer (/explainer/ideas, Austin 2026-12-19): the single source of truth
 * for Groddle ideas. Agents add, search, and update ideas directly in this table via bin/explainer.php
 * (ideas-list, ideas-get, ideas-add, ideas-set, ideas-pull, ideas-ack, ideas-export), while Austin
 * browses, notes on ideas, and marks them to build, like, or decline in the browser UI.
 *
 * Player content (names, ticket numbers): these rows live only in the local Cove site's database,
 * never on live. Routes are administrators only (manage_options).
 */
final readonly class AdminIdeas
{
    public const ADMIN = 'manage_options';
    public const IDEAS_TABLE = 'groddle_explainer_ideas';
    public const HISTORY_TABLE = 'groddle_explainer_idea_history';

    /**
     * What an agent thinks of an idea, beside what players said of it (Austin 2026-12-28: this list is the one place
     * for everything, so the "Every open Groddle idea" sheet moved in here): a recommendation, the words under each
     * picture, and one picture file that holds the game today on its left half and the idea on its right.
     */
    public const DESIGNS_TABLE = 'groddle_explainer_idea_designs';
    /** Under uploads, on the local Cove site only. */
    public const PICTURES = 'ideas';
    public const VERDICTS = ['build', 'smaller', 'later', 'skip', 'done'];
    private const DESIGN_TEXTS = ['nav', 'headline', 'rec', 'today', 'after', 'beforeNote', 'risk', 'glitchNote', 'stands', 'nextWhy'];
    private const DESIGN_LISTS = ['how', 'ask', 'with'];
    /** Where an idea nobody has judged yet stands among the judged ones (sort "worth"). */
    private const WORTH_UNJUDGED = 24;

    /** Canonical idea statuses. */
    public const STATUSES = ['new', 'liked', 'planned', 'built', 'declined', 'as-glitch'];
    public const GLITCH = ['restoration', 'new', 'unbuilt', 'unknown'];

    /** Canonical area tags (keeps the filter rail tidy instead of 70+ fragmented spellings). */
    public const AREAS = [
        'homes', 'UI', 'items', 'map', 'social', 'groups', 'art', 'events',
        'phone', 'projects', 'encyclopedia', 'levels', 'economy', 'onboarding',
        'quests', 'audio', 'skills', 'world', 'lab', 'reports',
    ];

    private const AREA_ALIASES = [
        'homes' => 'homes',
        'homes & decor' => 'homes',
        'housing' => 'homes',
        'furniture' => 'homes',
        'gardens' => 'homes',
        'books' => 'homes',
        'ui' => 'UI',
        'ui & quality of life' => 'UI',
        'interface' => 'UI',
        'verbs' => 'UI',
        'items' => 'items',
        'pack' => 'items',
        'pack & items' => 'items',
        'inventory' => 'items',
        'artifacts' => 'items',
        'collections' => 'items',
        'wardrobe' => 'items',
        'avatar & wardrobe' => 'items',
        'avatars' => 'items',
        'clothing' => 'items',
        'food' => 'items',
        'map' => 'map',
        'map & world' => 'map',
        'streets' => 'map',
        'travel' => 'map',
        'social' => 'social',
        'chat' => 'social',
        'mail' => 'social',
        'snaps' => 'social',
        'snaps & camera' => 'social',
        'camera & snaps' => 'social',
        'social & events' => 'social',
        'fun' => 'social',
        'groups' => 'groups',
        'groups & halls' => 'groups',
        'group-halls' => 'groups',
        'halls' => 'groups',
        'art' => 'art',
        'events' => 'events',
        'parties' => 'events',
        'holidays' => 'events',
        'seasons' => 'events',
        'world & holidays' => 'events',
        'phone' => 'phone',
        'projects' => 'projects',
        'street projects' => 'projects',
        'projects & towers' => 'projects',
        'feats' => 'projects',
        'encyclopedia' => 'encyclopedia',
        'guides' => 'encyclopedia',
        'help' => 'encyclopedia',
        'site' => 'encyclopedia',
        'website' => 'encyclopedia',
        'levels' => 'levels',
        'gameplay' => 'levels',
        'gameplay & movement' => 'levels',
        'economy' => 'economy',
        'quoins' => 'economy',
        'world & vendors' => 'economy',
        'onboarding' => 'onboarding',
        'quests' => 'quests',
        'audio' => 'audio',
        'skills' => 'skills',
        'imagination' => 'skills',
        'crafting' => 'skills',
        'making' => 'skills',
        'cooking' => 'skills',
        'machines' => 'skills',
        'world' => 'world',
        'animals' => 'world',
        'world & atmosphere' => 'world',
        'world & history' => 'world',
        'lab' => 'lab',
        'tester lab' => 'lab',
        'testers-lab' => 'lab',
        'reports' => 'reports',
        'support' => 'reports',
        'other' => 'reports',
    ];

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
        $designs = $db->table(self::DESIGNS_TABLE);
        $db->execute(
            "CREATE TABLE IF NOT EXISTS {$designs} ("
            . "idea_key varchar(12) NOT NULL,"
            . "verdict varchar(20) NOT NULL DEFAULT '',"
            . "size varchar(10) NOT NULL DEFAULT '',"
            . "impact varchar(10) NOT NULL DEFAULT '',"
            . "worth int(11) NOT NULL DEFAULT 0,"
            . "next_rank int(11) NOT NULL DEFAULT 0,"
            . "picture varchar(120) NOT NULL DEFAULT '',"
            . "body_json mediumtext NULL,"
            . "designed_at datetime NOT NULL,"
            . "PRIMARY KEY (idea_key)"
            . ") DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        // Austin's "Build smaller": a planned idea's scope ('smaller', or '' for the whole idea).
        if ($db->row("SHOW COLUMNS FROM {$ideas} LIKE 'scope'") === null) {
            $db->execute("ALTER TABLE {$ideas} ADD COLUMN scope varchar(20) NOT NULL DEFAULT '' AFTER status");
        }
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

    public static function normalizeArea(mixed $raw): string
    {
        $s = trim((string) (is_scalar($raw) ? $raw : ''));
        if ($s === '') {
            return 'world';
        }
        $low = strtolower($s);
        if (isset(self::AREA_ALIASES[$low])) {
            return self::AREA_ALIASES[$low];
        }
        return mb_substr($s, 0, 60, 'UTF-8');
    }

    /** @param list<string> $who @param list<string> $sources */
    private static function countMentions(array $who, array $sources, string $origin, int $given = 0): int
    {
        if (count($who) > 0) {
            return max($given, count($who));
        }
        $refCount = count(array_filter($sources, static fn (string $s): bool => preg_match('/^(?:#\d|report\s*#?\d|board|thread)/i', $s) === 1));
        if ($refCount > 0) {
            return max($given, $refCount);
        }
        return max($given, $origin === 'player' ? 1 : 0);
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
            'scope' => (string) ($row['scope'] ?? ''),
            'design' => self::formatDesign($row),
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

    /** The columns of a design that ride along with its idea's row (formatDesign reads them). */
    private const DESIGN_COLUMNS = 'd.idea_key AS d_key, d.verdict, d.size, d.impact, d.next_rank, d.picture, d.body_json, d.designed_at';

    private static function from(Db $db): string
    {
        return $db->table(self::IDEAS_TABLE) . ' i LEFT JOIN ' . $db->table(self::DESIGNS_TABLE) . ' d ON d.idea_key = i.idea_key COLLATE utf8mb4_unicode_ci'; // the older table may have another collation
    }

    /** @return array<string,mixed>|null */
    private static function formatDesign(array $row): ?array
    {
        if (($row['d_key'] ?? null) === null) {
            return null;
        }
        $body = json_decode((string) ($row['body_json'] ?? '{}'), true);
        $body = is_array($body) ? $body : [];
        $picture = (string) ($row['picture'] ?? '');
        $at = (string) ($row['designed_at'] ?? '');
        $out = [
            'verdict' => (string) $row['verdict'],
            'size' => (string) $row['size'],
            'impact' => (string) $row['impact'],
            'next' => (int) $row['next_rank'],
            'picture' => $picture === '' ? '' : '/wp-content/uploads/' . self::PICTURES . '/' . $picture . '?v=' . rawurlencode(preg_replace('/\D/', '', $at) ?? ''),
            'at' => self::iso($at),
        ];
        foreach (self::DESIGN_TEXTS as $k) {
            $out[$k] = (string) ($body[$k] ?? '');
        }
        foreach (self::DESIGN_LISTS as $k) {
            $out[$k] = array_values(array_map('strval', is_array($body[$k] ?? null) ? $body[$k] : []));
        }
        return $out;
    }

    /**
     * An agent's design of an idea (bin/explainer.php ideas-design): only the fields given change. `picture` is a file
     * already in uploads/ideas/. Never touches the idea's status, scope or notes, which are Austin's.
     * @return array<string,mixed>|null the idea
     */
    public static function setDesign(Db $db, string $key, array $patch): ?array
    {
        self::ensureTables($db);
        $idea = self::getIdea($db, $key);
        if ($idea === null) {
            return null;
        }
        $was = $idea['design'] ?? [];
        $pick = static fn (string $k, array $ok): string => in_array($patch[$k] ?? null, [...$ok, ''], true) ? (string) $patch[$k] : (string) ($was[$k] ?? '');
        $verdict = $pick('verdict', self::VERDICTS);
        $size = $pick('size', ['Small', 'Medium', 'Large']);
        $impact = $pick('impact', ['Low', 'Medium', 'High']);
        $body = [];
        foreach (self::DESIGN_TEXTS as $k) {
            $body[$k] = mb_substr(trim((string) (array_key_exists($k, $patch) ? $patch[$k] : ($was[$k] ?? ''))), 0, 4000, 'UTF-8');
        }
        foreach (self::DESIGN_LISTS as $k) {
            $body[$k] = self::cleanList(array_key_exists($k, $patch) ? $patch[$k] : ($was[$k] ?? []), 20, 1000);
        }
        $picture = (string) ($patch['picture'] ?? basename((string) parse_url((string) ($was['picture'] ?? ''), PHP_URL_PATH)));
        if ($picture !== '' && preg_match('/^I\d{1,8}\.webp$/', $picture) !== 1) {
            throw new \InvalidArgumentException('A picture is named after its idea: I816.webp');
        }
        $next = max(0, (int) (array_key_exists('next', $patch) ? $patch['next'] : ($was['next'] ?? 0)));
        $worth = $verdict === '' ? self::WORTH_UNJUDGED
            : ['build' => 40, 'smaller' => 30, 'later' => 15, 'done' => 5, 'skip' => 0][$verdict]
                + (['High' => 9, 'Medium' => 5, 'Low' => 1][$impact] ?? 0) + (['Small' => 4, 'Medium' => 2, 'Large' => 0][$size] ?? 0);
        $db->execute(
            'REPLACE INTO ' . $db->table(self::DESIGNS_TABLE) . ' (idea_key, verdict, size, impact, worth, next_rank, picture, body_json, designed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$idea['id'], $verdict, $size, $impact, $worth, $next, $picture, (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::nowSql()]
        );
        return self::getIdea($db, $idea['id']);
    }

    /**
     * The list, filtered: status (one of STATUSES, 'all', or 'unread'), area, glitch, and a search over
     * the key, title, detail, players, sources, notes and the design's words; `rec` keeps one recommendation
     * (a VERDICT, 'none' for ideas nobody has judged, 'next' for the short list to build next); `pic` yes or no keeps the ones with or without a mockup. Counts by status and area come with it.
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
        // The recommendation and kind counts follow the status shown, so the rail adds up to what the list holds.
        $byRec = array_fill_keys([...self::VERDICTS, 'none', 'next'], 0);
        $statusWhere = array_slice($where, 0, $status === 'all' ? 0 : 1);
        $statusParams = in_array($status, self::STATUSES, true) ? [$status] : [];
        foreach ($db->rows("SELECT COALESCE(d.verdict, '') AS v, COUNT(*) AS n, SUM(COALESCE(d.next_rank, 0) > 0) AS nx FROM " . self::from($db) . ($statusWhere ? ' WHERE ' . $statusWhere[0] : '') . " GROUP BY COALESCE(d.verdict, '')", $statusParams) as $r) {
            $byRec[(string) $r['v'] === '' ? 'none' : (string) $r['v']] = (int) $r['n'];
            $byRec['next'] += (int) $r['nx'];
        }
        $byGlitch = array_fill_keys(self::GLITCH, 0);
        foreach ($db->rows("SELECT i.glitch AS g, COUNT(*) AS n FROM " . self::from($db) . ($statusWhere ? ' WHERE ' . $statusWhere[0] : '') . ' GROUP BY i.glitch', $statusParams) as $r) {
            $byGlitch[(string) $r['g']] = (int) $r['n'];
        }
        $byPic = ['yes' => 0, 'no' => 0];
        foreach ($db->rows("SELECT COALESCE(d.picture, '') <> '' AS p, COUNT(*) AS n FROM " . self::from($db) . ($statusWhere ? ' WHERE ' . $statusWhere[0] : '') . " GROUP BY COALESCE(d.picture, '') <> ''", $statusParams) as $r) {
            $byPic[(int) $r['p'] ? 'yes' : 'no'] = (int) $r['n'];
        }
        $pic = strtolower(trim((string) ($filter['pic'] ?? '')));
        if (isset($byPic[$pic])) {
            $where[] = "COALESCE(d.picture, '') " . ($pic === 'yes' ? '<>' : '=') . " ''";
        }
        $rec = strtolower(trim((string) ($filter['rec'] ?? '')));
        if (in_array($rec, self::VERDICTS, true)) {
            $where[] = 'd.verdict = ?';
            $params[] = $rec;
        } elseif ($rec === 'none') {
            $where[] = "COALESCE(d.verdict, '') = ''";
        } elseif ($rec === 'next') {
            $where[] = 'd.next_rank > 0';
        }
        $q = trim((string) ($filter['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(i.idea_key = ? OR title LIKE ? OR detail LIKE ? OR who_json LIKE ? OR sources_json LIKE ? OR notes LIKE ? OR outcome LIKE ? OR d.body_json LIKE ?)';
            array_push($params, strtoupper($q), $like, $like, $like, $like, $like, $like, $like);
        }
        $sort = (string) ($filter['sort'] ?? 'newest');
        $order = match ($sort) {
            'mentions' => 'mentions DESC, num DESC',
            'worth' => 'COALESCE(d.worth, ' . self::WORTH_UNJUDGED . ') DESC, mentions DESC, num DESC',
            'oldest' => 'num ASC',
            'changed' => 'admin_changed_at IS NULL, admin_changed_at DESC, num DESC',
            default => 'num DESC',
        };
        if (self::cleanKey($q) !== '') {
            // An I-number asked for comes before the ideas that only mention it.
            $order = "i.idea_key = '" . self::cleanKey($q) . "' DESC, " . $order;
        }
        $rows = $db->rows('SELECT i.*, ' . self::DESIGN_COLUMNS . ' FROM ' . self::from($db) . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY {$order} LIMIT 1000", $params);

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
            'counts' => ['status' => $byStatus, 'area' => $byArea, 'rec' => $byRec, 'glitch' => $byGlitch, 'pic' => $byPic, 'unread' => $unread, 'noted' => $noted],
            'total' => $total,
            'next' => self::nextUp($db),
        ];
    }

    /**
     * What an agent would build next, in order: the ones Austin has not settled yet.
     * @return list<array{id: string, nav: string, why: string, picture: string}>
     */
    private static function nextUp(Db $db): array
    {
        $rows = $db->rows('SELECT i.*, ' . self::DESIGN_COLUMNS . ' FROM ' . self::from($db) . " WHERE d.next_rank > 0 AND i.status IN ('new', 'liked') ORDER BY d.next_rank ASC LIMIT 20");
        return array_map(static function (array $r): array {
            $d = self::formatDesign($r) ?? [];
            return ['id' => (string) $r['idea_key'], 'nav' => ($d['nav'] ?? '') !== '' ? $d['nav'] : (string) $r['title'], 'why' => $d['nextWhy'] ?? '', 'picture' => $d['picture'] ?? ''];
        }, $rows);
    }

    /** @return array<string,mixed>|null */
    public static function getIdea(Db $db, string $key): ?array
    {
        self::ensureTables($db);
        $key = self::cleanKey($key);
        if ($key === '') {
            return null;
        }
        $row = $db->row('SELECT i.*, ' . self::DESIGN_COLUMNS . ' FROM ' . self::from($db) . ' WHERE i.idea_key = ?', [$key]);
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
     * Austin's change on one idea: { status?, scope?, notes? } (scope 'smaller' with status planned: build less of it). Marks it unread for Claude's next pull.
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
        $prevScope = (string) ($row['scope'] ?? '');
        $nextScope = $nextStatus !== 'planned' ? '' : (array_key_exists('scope', $patch) ? ($patch['scope'] === 'smaller' ? 'smaller' : '') : $prevScope);
        if ($nextStatus === $prevStatus && $nextScope === $prevScope && $nextNotes === $prevNotes) {
            return self::getIdea($db, $key);
        }
        $now = self::nowSql();
        $db->execute(
            "UPDATE {$t} SET status = ?, scope = ?, notes = ?, admin_changed_at = ?, updated_at = ? WHERE idea_key = ?",
            [$nextStatus, $nextScope, $nextNotes, $now, $now, $key]
        );
        if ($nextStatus !== $prevStatus || $nextScope !== $prevScope) {
            $say = $nextStatus !== 'planned' ? null : ($nextScope === 'smaller' ? 'The smaller version' : ($prevScope !== '' ? 'The whole idea' : null));
            self::record($db, $key, $actorId, $actorName, 'status', $prevStatus, $nextStatus, $say);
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
                'area' => self::normalizeArea($i['area'] ?? ''),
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
     * @return list<array{id: string, title: string, status: string, scope: string, notes: string, changedAt: ?string}>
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
            'scope' => (string) ($r['scope'] ?? ''),
            'notes' => (string) ($r['notes'] ?? ''),
            'changedAt' => self::iso((string) $r['admin_changed_at']),
        ], $rows);
        return $out;
    }

    /**
     * Create a new idea directly in the Explainer DB with the next sequential I-number.
     * @return array<string,mixed>
     */
    public static function createIdea(Db $db, array $data, int $actorId = 0, string $actorName = 'agent'): array
    {
        self::ensureTables($db);
        $t = $db->table(self::IDEAS_TABLE);
        $title = mb_substr(trim((string) ($data['title'] ?? '')), 0, 255, 'UTF-8');
        if ($title === '') {
            throw new \InvalidArgumentException('Idea title is required.');
        }
        $max = (int) ($db->row("SELECT COALESCE(MAX(num), 0) AS m FROM {$t}")['m'] ?? 0);
        $num = $max + 1;
        $key = 'I' . $num;

        $detail = trim((string) ($data['detail'] ?? ''));
        $area = self::normalizeArea($data['area'] ?? 'world');
        $origin = mb_substr(trim((string) ($data['origin'] ?? 'player')), 0, 30, 'UTF-8') ?: 'player';
        $who = self::cleanList($data['who'] ?? [], 60, 80);
        $sources = self::cleanList($data['sources'] ?? [], 60, 160);
        $register = self::cleanList($data['register'] ?? [], 40, 40);
        $firstSeen = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($data['firstSeen'] ?? '')) === 1
            ? (string) $data['firstSeen']
            : gmdate('Y-m-d');
        $glitch = in_array($data['glitch'] ?? '', self::GLITCH, true) ? (string) $data['glitch'] : 'unknown';
        $status = self::cleanStatus($data['status'] ?? 'new', 'new');
        $outcome = trim((string) ($data['outcome'] ?? ''));
        $notes = mb_substr(trim((string) ($data['notes'] ?? '')), 0, 20000, 'UTF-8');
        $mentions = self::countMentions($who, $sources, $origin, max(0, (int) ($data['mentions'] ?? 0)));
        $now = self::nowSql();
        $adminChanged = $actorId > 0 ? $now : null;

        $db->execute(
            "INSERT INTO {$t} (idea_key, num, title, detail, area, origin, who_json, sources_json, first_seen, mentions, glitch, status, outcome, register_json, notes, admin_changed_at, updated_at)"
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $key,
                $num,
                $title,
                $detail,
                $area,
                $origin,
                (string) json_encode($who, JSON_UNESCAPED_UNICODE),
                (string) json_encode($sources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $firstSeen,
                $mentions,
                $glitch,
                $status,
                $outcome,
                (string) json_encode($register, JSON_UNESCAPED_UNICODE),
                $notes,
                $adminChanged,
                $now,
            ]
        );
        self::record($db, $key, $actorId, $actorName, 'created', '', $status, $notes !== '' ? $notes : null);
        return self::getIdea($db, $key) ?? [];
    }

    /**
     * Direct agent update on an existing idea in the single-source DB: status, outcome, title, detail,
     * area, glitch, addWho, addSource, addRegister, notes, ack, force. Preserves Austin's unread status
     * unless force=true, and never overwrites Austin's notes unless notes is explicitly passed.
     * @return array<string,mixed>|null
     */
    public static function agentUpdate(Db $db, string $key, array $patch, string $actorName = 'agent'): ?array
    {
        self::ensureTables($db);
        $key = self::cleanKey($key);
        $t = $db->table(self::IDEAS_TABLE);
        $row = $key === '' ? null : $db->row("SELECT * FROM {$t} WHERE idea_key = ?", [$key]);
        if ($row === null) {
            return null;
        }
        $now = self::nowSql();
        $sets = [];
        $params = [];

        if (isset($patch['title']) && trim((string) $patch['title']) !== '') {
            $sets[] = 'title = ?';
            $params[] = mb_substr(trim((string) $patch['title']), 0, 255, 'UTF-8');
        }
        if (array_key_exists('detail', $patch)) {
            $sets[] = 'detail = ?';
            $params[] = trim((string) $patch['detail']);
        }
        if (array_key_exists('area', $patch)) {
            $sets[] = 'area = ?';
            $params[] = self::normalizeArea($patch['area']);
        }
        if (array_key_exists('origin', $patch)) {
            $sets[] = 'origin = ?';
            $params[] = mb_substr(trim((string) $patch['origin']), 0, 30, 'UTF-8');
        }
        if (array_key_exists('glitch', $patch) && in_array($patch['glitch'], self::GLITCH, true)) {
            $sets[] = 'glitch = ?';
            $params[] = (string) $patch['glitch'];
        }
        if (array_key_exists('outcome', $patch)) {
            $sets[] = 'outcome = ?';
            $params[] = trim((string) $patch['outcome']);
        }

        $who = self::decodeList($row['who_json'] ?? null);
        $sources = self::decodeList($row['sources_json'] ?? null);
        $register = self::decodeList($row['register_json'] ?? null);
        $whoChanged = false;
        $sourcesChanged = false;
        if (isset($patch['who']) && is_array($patch['who'])) {
            $who = self::cleanList($patch['who'], 60, 80);
            $whoChanged = true;
        }
        if (!empty($patch['addWho'])) {
            $who = self::cleanList(array_merge($who, (array) $patch['addWho']), 60, 80);
            $whoChanged = true;
        }
        if (isset($patch['sources']) && is_array($patch['sources'])) {
            $sources = self::cleanList($patch['sources'], 60, 160);
            $sourcesChanged = true;
        }
        if (!empty($patch['addSource'])) {
            $sources = self::cleanList(array_merge($sources, (array) $patch['addSource']), 60, 160);
            $sourcesChanged = true;
        }
        if ($whoChanged) {
            $sets[] = 'who_json = ?';
            $params[] = (string) json_encode($who, JSON_UNESCAPED_UNICODE);
        }
        if ($sourcesChanged) {
            $sets[] = 'sources_json = ?';
            $params[] = (string) json_encode($sources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($whoChanged || $sourcesChanged || isset($patch['mentions'])) {
            $origin = (string) ($patch['origin'] ?? $row['origin'] ?? 'player');
            $given = isset($patch['mentions']) ? max(0, (int) $patch['mentions']) : (int) ($row['mentions'] ?? 0);
            $sets[] = 'mentions = ?';
            $params[] = self::countMentions($who, $sources, $origin, $given);
        }
        if (!empty($patch['addRegister'])) {
            $register = self::cleanList(array_merge($register, (array) $patch['addRegister']), 40, 40);
            $sets[] = 'register_json = ?';
            $params[] = (string) json_encode($register, JSON_UNESCAPED_UNICODE);
        }

        $prevStatus = (string) $row['status'];
        $nextStatus = $prevStatus;
        $changed = (string) ($row['admin_changed_at'] ?? '');
        $pulled = (string) ($row['pulled_at'] ?? '');
        $unread = $changed !== '' && ($pulled === '' || strcmp($changed, $pulled) > 0);
        $force = !empty($patch['force']);
        $keptUnread = false;
        if (array_key_exists('status', $patch)) {
            $want = self::cleanStatus($patch['status'], $prevStatus);
            if ($want !== $prevStatus) {
                if ($unread && !$force) {
                    $keptUnread = true;
                } else {
                    $nextStatus = $want;
                    $sets[] = 'status = ?';
                    $params[] = $nextStatus;
                    if ($nextStatus !== 'planned') {
                        $sets[] = "scope = ''";
                    }
                }
            }
        }
        if (array_key_exists('notes', $patch)) {
            $sets[] = 'notes = ?';
            $params[] = mb_substr(trim((string) $patch['notes']), 0, 20000, 'UTF-8');
        }
        if (!empty($patch['ack']) && $changed !== '') {
            $sets[] = 'pulled_at = admin_changed_at';
        }

        if ($sets !== []) {
            $sets[] = 'updated_at = ?';
            $params[] = $now;
            $params[] = $key;
            $db->execute("UPDATE {$t} SET " . implode(', ', $sets) . ' WHERE idea_key = ?', $params);
        }
        if ($nextStatus !== $prevStatus) {
            $note = isset($patch['outcome']) && trim((string) $patch['outcome']) !== '' ? trim((string) $patch['outcome']) : null;
            self::record($db, $key, 0, $actorName, 'status', $prevStatus, $nextStatus, $note);
        }
        $out = self::getIdea($db, $key);
        if ($out !== null && $keptUnread) {
            $out['keptUnreadStatus'] = true;
        }
        return $out;
    }

    /** Normalize all existing area tags in the DB to canonical AREAS. @return array{updated: int, areas: int} */
    public static function normalizeAllAreas(Db $db, string $actorName = 'agent'): array
    {
        self::ensureTables($db);
        $t = $db->table(self::IDEAS_TABLE);
        $rows = $db->rows("SELECT idea_key, area FROM {$t}");
        $updated = 0;
        $now = self::nowSql();
        foreach ($rows as $r) {
            $cur = (string) ($r['area'] ?? '');
            $norm = self::normalizeArea($cur);
            if ($norm !== $cur) {
                $db->execute("UPDATE {$t} SET area = ?, updated_at = ? WHERE idea_key = ?", [$norm, $now, (string) $r['idea_key']]);
                $updated++;
            }
        }
        $distinct = (int) ($db->row("SELECT COUNT(DISTINCT area) AS n FROM {$t}")['n'] ?? 0);
        return ['updated' => $updated, 'areas' => $distinct];
    }

    /** One-way backup export from the single-source Explainer DB to ideas.json shape. @return array<string,mixed> */
    public static function exportAll(Db $db): array
    {
        self::ensureTables($db);
        $rows = $db->rows('SELECT i.*, ' . self::DESIGN_COLUMNS . ' FROM ' . self::from($db) . ' ORDER BY num ASC');
        $ideas = [];
        foreach ($rows as $r) {
            $item = [
                'id' => (string) $r['idea_key'],
                'title' => (string) $r['title'],
                'detail' => (string) ($r['detail'] ?? ''),
                'area' => (string) ($r['area'] ?? ''),
                'origin' => (string) ($r['origin'] ?? 'player'),
                'who' => self::decodeList($r['who_json'] ?? null),
                'sources' => self::decodeList($r['sources_json'] ?? null),
                'firstSeen' => (string) ($r['first_seen'] ?? ''),
                'mentions' => (int) ($r['mentions'] ?? 0),
                'status' => (string) ($r['status'] ?? 'new'),
                'outcome' => (string) ($r['outcome'] ?? ''),
                'glitch' => (string) ($r['glitch'] ?? 'unknown'),
                'register' => self::decodeList($r['register_json'] ?? null),
            ];
            $note = trim((string) ($r['notes'] ?? ''));
            if ($note !== '') {
                $item['note'] = $note;
            }
            if (($r['scope'] ?? '') !== '') {
                $item['scope'] = (string) $r['scope'];
            }
            $design = self::formatDesign($r);
            if ($design !== null) {
                $item['design'] = array_filter($design, static fn (mixed $v): bool => $v !== '' && $v !== [] && $v !== 0 && $v !== null);
            }
            $ideas[] = $item;
        }
        return [
            'note' => 'Read-only backup export from /explainer/ideas (single source of truth in Cove DB). Do not edit manually; use bin/explainer.php ideas-add / ideas-set.',
            'updated' => gmdate('Y-m-d'),
            'statuses' => [
                'new' => 'not answered or not decided yet',
                'liked' => 'Austin likes it or said later / on the list; not built yet',
                'planned' => 'decided to build; a lane or plan exists',
                'built' => 'shipped or built (outcome says where)',
                'declined' => 'Austin said no or not now',
                'as-glitch' => 'kept as Glitch had it, so no change',
            ],
            'glitchValues' => [
                'restoration' => 'Glitch had it (a restoration)',
                'new' => 'new: Glitch never had it',
                'unbuilt' => 'Tiny Speck planned it but never finished it',
                'unknown' => 'not checked against Glitch yet',
            ],
            'ideas' => $ideas,
        ];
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
            'pic' => (string) ($request->query('pic') ?? ''),
            'rec' => (string) ($request->query('rec') ?? ''),
            'q' => (string) ($request->query('q') ?? ''),
            'sort' => (string) ($request->query('sort') ?? 'newest'),
        ]))->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, '/groddle/v1/admin/explainer/ideas', policy: new Policy(Access::Cap, self::ADMIN))]
    public function create(Request $request): Response
    {
        [$actorId, $actorName] = $this->actor();
        $body = $request->json();
        if (!is_array($body) || trim((string) ($body['title'] ?? '')) === '') {
            throw new RestError('groddle_idea_invalid', 'Idea title is required.', 400);
        }
        $idea = self::createIdea($this->minn->db, $body, $actorId, $actorName);
        return Response::json(['idea' => $idea], 201)->withHeader('Cache-Control', 'no-store');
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
