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
 * The Idea List (Austin 2026-12-20, Explainer dec-20-public-ideas): the players' copy of the ideas collected from
 * their reports. The ideas are kept and edited only on the team's own machine (Cove's Explainer, /explainer/ideas);
 * bin/idea-list.php publishes the public words of each (a title, a note, the area, where it stands, the version it
 * shipped in, how many players asked) here, whole, with every check below. No player's name ever leaves that
 * machine: the reports an idea came from are kept as ticket numbers in REPORTS, read only on the server to show a
 * signed-in player their own ideas (IdeaListPages' Yours tab, SupportPages' report page), never sent to a page.
 *
 *   POST groddle/v1/admin/idea-list {"ideas": [{num, title, note, area, status, version, asked, reports: [ticket ids]}]}
 *        manage_options only: the whole list, replacing what was there; one refused row refuses the lot (400, refusals).
 */
final readonly class IdeaList
{
    public const TABLE = 'groddle_idea_list';
    public const REPORTS = 'groddle_idea_reports';

    /** Where an idea stands, in the players' words (the Explainer's new and liked are both On the list). */
    public const STATUSES = ['built' => 'In the game', 'planned' => 'Planned', 'list' => 'On the list', 'glitch' => 'As in Glitch', 'no' => 'Not planned'];
    /** What each means, for a hover and screen readers. */
    public const STATUS_HINTS = [
        'built' => 'Players can use this now',
        'planned' => 'Chosen to be built',
        'list' => 'Collected, not started',
        'glitch' => 'Kept the way Glitch had it',
        'no' => 'Decided against, with the reason',
    ];
    /** The Explainer's status -> the players' (bin/idea-list.php). */
    public const FROM_EXPLAINER = ['built' => 'built', 'planned' => 'planned', 'new' => 'list', 'liked' => 'list', 'as-glitch' => 'glitch', 'declined' => 'no'];
    /** The Explainer's areas, in the players' words. */
    public const AREAS = [
        'homes' => 'Homes', 'UI' => 'Interface', 'items' => 'Items', 'social' => 'Social', 'map' => 'Map', 'groups' => 'Groups',
        'events' => 'Events', 'skills' => 'Skills', 'art' => 'Art', 'projects' => 'Street projects', 'economy' => 'Economy',
        'encyclopedia' => 'Encyclopedia', 'world' => 'World', 'phone' => 'Phones', 'levels' => 'Levels', 'onboarding' => 'New players',
        'quests' => 'Quests', 'reports' => 'Reports', 'audio' => 'Sound', 'lab' => 'Lab',
    ];

    public const TITLE_MAX = 90;
    public const NOTE_MAX = 220;
    /** Ideas one publish may carry, and reports one idea may name. */
    public const MAX_IDEAS = 5000;
    public const MAX_REPORTS = 200;

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, '/groddle/v1/admin/idea-list', policy: new Policy(Access::Cap, 'manage_options'))]
    public function publish(Request $request): Response
    {
        $ideas = $request->json()['ideas'] ?? null;
        if (!is_array($ideas) || !array_is_list($ideas) || count($ideas) > self::MAX_IDEAS) {
            throw new RestError('groddle_idea_list_bad', 'Send {"ideas": [...]}.', 400);
        }
        $rows = [];
        $refused = [];
        foreach ($ideas as $i => $idea) {
            $why = is_array($idea) ? self::refusal($idea) : 'not an object';
            if ($why !== null) {
                $refused[] = ['at' => $i, 'num' => is_array($idea) ? ($idea['num'] ?? null) : null, 'why' => $why];
                continue;
            }
            $rows[] = self::row($idea);
        }
        $nums = array_column($rows, 'num');
        if (count($nums) !== count(array_unique($nums))) {
            $refused[] = ['at' => null, 'num' => null, 'why' => 'an idea number is there twice'];
        }
        if ($refused !== []) {
            return Response::json(['code' => 'groddle_idea_list_refused', 'message' => count($refused) . ' ideas refused; nothing changed.', 'refused' => array_slice($refused, 0, 50)], 400);
        }
        self::replaceAll($this->minn->db, $rows, time());
        return Response::json(['ok' => true, 'ideas' => count($rows), 'reports' => array_sum(array_map(static fn (array $r): int => count($r['reports']), $rows))])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * PURE: why one idea can't be published, or null. Only the shape and the plain public words are checked here;
     * the publisher also refuses any player's name, which this side never learns.
     *
     * @param array<mixed> $idea
     */
    public static function refusal(array $idea): ?string
    {
        $num = $idea['num'] ?? null;
        if (!is_int($num) || $num < 1) {
            return 'num must be a positive whole number';
        }
        $title = $idea['title'] ?? null;
        $note = $idea['note'] ?? '';
        if (!is_string($title) || mb_strlen(trim($title)) < 3 || mb_strlen($title) > self::TITLE_MAX) {
            return 'title must be 3 to ' . self::TITLE_MAX . ' characters';
        }
        if (!is_string($note) || mb_strlen($note) > self::NOTE_MAX) {
            return 'note must be text of at most ' . self::NOTE_MAX . ' characters';
        }
        foreach (['title' => $title, 'note' => $note] as $field => $text) {
            $why = self::wordsRefusal($text);
            if ($why !== null) {
                return "{$field}: {$why}";
            }
        }
        if (!isset(self::STATUSES[$idea['status'] ?? ''])) {
            return 'status must be one of ' . implode(', ', array_keys(self::STATUSES));
        }
        $area = $idea['area'] ?? '';
        if (!is_string($area) || ($area !== '' && !isset(self::AREAS[$area]))) {
            return 'area is not one of the list\'s';
        }
        $version = $idea['version'] ?? '';
        if (!is_string($version) || ($version !== '' && preg_match('/^v\d{1,3}\.\d{1,3}\.\d{1,3}$/', $version) !== 1)) {
            return 'version must look like v0.113.0';
        }
        if ($version !== '' && $idea['status'] !== 'built') {
            return 'only an idea in the game has a version';
        }
        $asked = $idea['asked'] ?? 0;
        if (!is_int($asked) || $asked < 0 || $asked > 100000) {
            return 'asked must be a whole number';
        }
        $reports = $idea['reports'] ?? [];
        if (!is_array($reports) || !array_is_list($reports) || count($reports) > self::MAX_REPORTS) {
            return 'reports must be a list of at most ' . self::MAX_REPORTS . ' ticket numbers';
        }
        foreach ($reports as $t) {
            if (!is_int($t) || $t < 1) {
                return 'reports must be ticket numbers';
            }
        }
        return null;
    }

    /** PURE: why public words can't go out (the house style and anything that reads as private), or null. */
    public static function wordsRefusal(string $text): ?string
    {
        $checks = [
            '/[\x{2013}\x{2014}]/u' => 'no em or en dashes',
            '/#\s?\d/' => 'no report numbers',
            '/\b[0-9a-f]{7,40}\b/' => 'no commit ids',
            '/\b[GRI]\d{2,5}\b/' => 'no gap, root or idea ids',
            '/\bv\d+\.\d+/' => 'no versions in the words (the list shows the version)',
            '/\b20\d\d-\d\d-\d\d\b/' => 'no dates',
            '/\.(js|php|json|go|mjs|css|md)\b|\/[a-z]+\//i' => 'no file names or paths',
            '/<|>|\bhttps?:/i' => 'no markup or links',
            '/\b(lane|Explainer|register|commit|Austin|Grok|Neon|Claude)\b/' => 'no team or process words',
        ];
        foreach ($checks as $re => $why) {
            if (preg_match($re, $text) === 1) {
                return $why;
            }
        }
        return null;
    }

    /**
     * PURE: an idea as stored.
     *
     * @param array<mixed> $idea a row refusal() passed
     * @return array{num: int, title: string, note: string, area: string, status: string, version: string, asked: int, reports: list<int>}
     */
    public static function row(array $idea): array
    {
        return [
            'num' => (int) $idea['num'],
            'title' => trim((string) $idea['title']),
            'note' => trim((string) ($idea['note'] ?? '')),
            'area' => (string) ($idea['area'] ?? ''),
            'status' => (string) $idea['status'],
            'version' => (string) ($idea['version'] ?? ''),
            'asked' => (int) ($idea['asked'] ?? 0),
            'reports' => array_values(array_unique(array_map('intval', $idea['reports'] ?? []))),
        ];
    }

    /**
     * The whole list, replacing the last one in one transaction.
     *
     * @param list<array{num: int, title: string, note: string, area: string, status: string, version: string, asked: int, reports: list<int>}> $rows
     */
    public static function replaceAll(Db $db, array $rows, int $now): void
    {
        $at = gmdate('Y-m-d H:i:s', $now);
        Ledger::atomically($db, function () use ($db, $rows, $at): void {
            $db->execute('DELETE FROM ' . $db->table(self::REPORTS));
            $db->execute('DELETE FROM ' . $db->table(self::TABLE));
            foreach ($rows as $r) {
                $db->execute('INSERT INTO ' . $db->table(self::TABLE) . ' (num, title, note, area, status, version, asked, changed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$r['num'], $r['title'], $r['note'], $r['area'], $r['status'], $r['version'], $r['asked'], $at]);
                foreach ($r['reports'] as $t) {
                    $db->execute('INSERT INTO ' . $db->table(self::REPORTS) . ' (ticket_id, num) VALUES (?, ?)', [$t, $r['num']]);
                }
            }
        });
    }

    /** How many ideas stand where (all, and each status). @return array<string, int> */
    public static function counts(Db $db): array
    {
        $out = ['all' => 0] + array_fill_keys(array_keys(self::STATUSES), 0);
        foreach ($db->rows('SELECT status, COUNT(*) AS n FROM ' . $db->table(self::TABLE) . ' GROUP BY status') as $r) {
            $out['all'] += (int) $r['n'];
            if (isset($out[(string) $r['status']])) {
                $out[(string) $r['status']] = (int) $r['n'];
            }
        }
        return $out;
    }

    /** How many ideas came from one player's reports. */
    public static function countFor(Db $db, int $player): int
    {
        return (int) $db->value('SELECT COUNT(DISTINCT r.num) FROM ' . $db->table(self::REPORTS) . ' r JOIN ' . $db->table(TicketStore::TABLE) . ' t ON t.id = r.ticket_id WHERE t.player_user_id = ?', [$player]);
    }

    /**
     * A page of the list, the newest ideas first. $status null = every status; $player > 0 = only ideas from that
     * player's reports, each with `mine`, the lowest of their ticket numbers it came from.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function page(Db $db, ?string $status, string $area, string $q, int $player, int $page, int $per): array
    {
        $list = $db->table(self::TABLE);
        $where = [];
        $args = [];
        $from = "{$list} i";
        $select = 'i.*';
        if ($player > 0) {
            $from .= ' JOIN (SELECT r.num, MIN(r.ticket_id) AS mine FROM ' . $db->table(self::REPORTS) . ' r JOIN ' . $db->table(TicketStore::TABLE) . ' t ON t.id = r.ticket_id WHERE t.player_user_id = ? GROUP BY r.num) y ON y.num = i.num';
            $select .= ', y.mine';
            $args[] = $player;
        }
        if ($status !== null) {
            $where[] = 'i.status = ?';
            $args[] = $status;
        }
        if ($area !== '') {
            $where[] = 'i.area = ?';
            $args[] = $area;
        }
        $q = trim($q);
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 80), '%_\\') . '%';
            $where[] = '(i.title LIKE ? OR i.note LIKE ?)';
            $args[] = $like;
            $args[] = $like;
        }
        $sqlWhere = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $total = (int) $db->value("SELECT COUNT(*) FROM {$from}{$sqlWhere}", $args);
        $rows = $db->rows("SELECT {$select} FROM {$from}{$sqlWhere} ORDER BY i.num DESC LIMIT " . max(1, $per) . ' OFFSET ' . max(0, ($page - 1) * $per), $args);
        return ['rows' => $rows, 'total' => $total];
    }

    /** The ideas one report became (SupportPages' report page): only that report's owner ever asks. @return list<array<string, mixed>> */
    public static function ofReport(Db $db, int $ticket): array
    {
        return $db->rows('SELECT i.* FROM ' . $db->table(self::TABLE) . ' i JOIN ' . $db->table(self::REPORTS) . ' r ON r.num = i.num WHERE r.ticket_id = ? ORDER BY i.num', [$ticket]);
    }
}
