<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Json;
use Minn\RestError;

/**
 * Credit for bug reports that led to a change (Austin 2026-11-03: "rank
 * Glitchen who have submitted reports which are tied to a bug fix or
 * improvement"). One row per ticket in groddle_report_credits (minn.json):
 * how many points it earned, the kind of change it led to, a short reason
 * and the commits or releases that carry the change (refs, JSON), and who
 * scored it: 'agent' (groddle-afternoon tools/reports/credits.mjs, the
 * scoring agent's proposals once Austin has looked at them) or 'admin' (the
 * console's Credit box). Scoring again replaces the row.
 *
 * The rubric: a fix that kept saves, accounts or security safe 5, a bug
 * fixed 3, an idea that shipped 2, a clue or a partial fix 1, nothing 0
 * (working as Glitch intended, the same player's repeat, withdrawn). A report with several
 * changes in it scores its best one plus 1 for each other, at most CAP.
 *
 * The Contribute page's board (ContributeCredits) ranks players by their
 * total: more points first, then more reports that led to a change, then
 * whoever's first such report came earliest (the ticket's created_at), then
 * the lower id. A report that tested a Testers' Lab feature (lab_tested) is
 * worth LAB_BONUS more once it earned anything (worth(); #1551), on the board,
 * in a login's Lab points and on the honor roll alike. Banned players, the team (Team: an administrator's
 * characters, by capability, Austin 2026-11-24), the accounts in EXCLUDED
 * and players with no points are left off it; the team's reports are still
 * scored and kept, only never on a board or in its totals. The rules are
 * static and pure so the game's tests run them without a database
 * (tests/fixtures/minn-accounts/credits.php).
 */
final readonly class ReportCredits
{
    public const TABLE = 'groddle_report_credits';

    /** Each kind of change and the points it is worth. */
    public const KINDS = [
        'safety_fix' => 5,
        'bug_fixed' => 3,
        'improvement_shipped' => 2,
        'partial_or_clue' => 1,
        'none' => 0,
    ];

    /** The kinds in the console's words. */
    public const KIND_WORDS = [
        'safety_fix' => 'Safety fix',
        'bug_fixed' => 'Bug fixed',
        'improvement_shipped' => 'Improvement shipped',
        'partial_or_clue' => 'Partial fix or clue',
        'none' => 'No change',
    ];

    /** The most one report can earn (its best change, plus 1 for each other). */
    public const CAP = 8;

    /**
     * #1551 Lab tested (ours; Austin 2026-12-18, "Credit results, not time": "extra points for
     * testing out lab features, like maybe 4 points"). A report that tested a Testers' Lab feature
     * earns LAB_BONUS on top of its credit, and only when that credit is more than 0: the bonus
     * rewards Lab testing that led to a change, never filing from the Lab alone. It rides on top
     * of CAP (a report is worth at most CAP + LAB_BONUS), so a report scored at the cap keeps it.
     * The flag is kept per credit (lab_tested) and only an administrator sets it: the console's
     * Credit box sends it on every save, pre-ticked on a first score from the report's context
     * (labSuggested()). The game writes that context, so it is only ever a hint: a score that does
     * not say keeps an earlier score's flag, and a first score that does not say is not Lab tested
     * (v0.115.0 red team: a player could write a Lab street into a report and earn the bonus).
     */
    public const LAB_BONUS = 4;

    /** The Lab's streets: the Testers' Lab (solo tsid and its realtime street) and the Climb Lab. */
    public const LAB_STREETS = ['GIFTESTERSLAB01', 'LAB_TESTERS', 'LCLIMBLAB000001'];

    /**
     * A Lab feature in the report's `panels` line (the game's bug-report-feature.js reportContext):
     * the realtime Lab street, the Climb Lab and Housing Showroom states, and a visit to one of them
     * or to a map maker map or draft. (Key Ring graduated from the Lab for everyone in v0.128.0.)
     */
    public const LAB_PANELS = '/(?:^|,\s*)(?:rt LAB_TESTERS\b|climblab:|showroom:|visit:(?:climblab|showroom|mapdraft|map):)/';

    /** A report sent from the map maker's own pages. */
    public const LAB_PAGES = '#^/maps/#';

    public const REASON_MAX = 200;
    public const REFS_MAX = 12;
    public const REF_MAX = 64;

    public const AGENT = 'agent';
    public const ADMIN = 'admin';

    /** Players on the board. */
    public const BOARD = 10;

    /** Strictly more than this many points (26+) across a login's characters opens the Testers' Lab. */
    public const TESTER_LAB_MIN = 25;

    /** The 5-tier Testers' Lab progression ladder: tier => minimum login points (Tier 1 is strictly > 25, i.e. 26+). */
    public const TESTER_TIERS = [
        1 => 26,
        2 => 100,
        3 => 250,
        4 => 500,
        5 => 1000,
    ];

    /** Display titles for each tester tier. */
    public const TESTER_TIER_NAMES = [
        1 => 'Field Tester',
        2 => 'Lab Technician',
        3 => 'Lead Investigator',
        4 => 'Chief Debugger',
        5 => 'Architect of Ur',
    ];

    /**
     * Accounts that are not the team but are never on the board nor waiting to be scored: Austin's
     * review account, which plays with a player's role. The team itself (administrators) is decided
     * by capability (Team), never listed here.
     */
    public const EXCLUDED = [54];

    /** The ticket statuses a report can be scored in: done with, or answered. */
    public const SCORABLE = [TicketStore::CLOSED, TicketStore::ANSWERED];

    public function __construct(private Db $db)
    {
    }

    // —— The rules ——

    /**
     * A credit as given to PUT admin/tickets/{id}/credit: {"kind"?, "points"?,
     * "reason", "refs"?, "by"?}. The kind's own points when no points are
     * given; points alone name their kind when they are one kind's points.
     * Points run 0 to CAP, and no points is exactly kind none. "lab_tested"
     * (#1551) is true or false, or left out (null): put() then keeps an
     * earlier score's flag or, for a first score, leaves it off.
     *
     * @return array{kind: string, points: int, reason: string, refs: list<string>, by: string, lab_tested: ?bool}
     */
    public static function input(array $body): array
    {
        $kind = $body['kind'] ?? null;
        $points = $body['points'] ?? null;
        if ($kind !== null && (!is_string($kind) || !array_key_exists($kind, self::KINDS))) {
            throw new RestError('groddle_credit_kind', 'That is not a kind of change: safety_fix, bug_fixed, improvement_shipped, partial_or_clue or none.', 400);
        }
        if ($points !== null && (!is_int($points) || $points < 0 || $points > self::CAP)) {
            throw new RestError('groddle_credit_points', 'Points are a whole number from 0 to ' . self::CAP . '.', 400);
        }
        if ($kind === null && $points === null) {
            throw new RestError('groddle_credit_kind', 'Say what kind of change the report led to.', 400);
        }
        if ($kind === null) {
            $kind = array_search($points, self::KINDS, true);
            if ($kind === false) {
                throw new RestError('groddle_credit_kind', "Say what kind of change {$points} points is for.", 400);
            }
        }
        $points ??= self::KINDS[$kind];
        if (($points === 0) !== ($kind === 'none')) {
            throw new RestError('groddle_credit_points', $kind === 'none' ? 'A report that changed nothing has no points.' : 'A report that led to a change has at least 1 point.', 400);
        }
        $reason = $body['reason'] ?? '';
        // One plain line, refused rather than cut when it is too long.
        $reason = is_string($reason) ? trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/\p{C}+/u', ' ', mb_scrub($reason, 'UTF-8')))) : '';
        if ($reason === '') {
            throw new RestError('groddle_credit_reason', 'Write a short reason.', 400);
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            throw new RestError('groddle_credit_reason', 'A reason is at most ' . self::REASON_MAX . ' characters.', 400);
        }
        $by = $body['by'] ?? self::ADMIN;
        if ($by !== self::ADMIN && $by !== self::AGENT) {
            throw new RestError('groddle_credit_by', 'Scored by is agent or admin.', 400);
        }
        $lab = $body['lab_tested'] ?? null;
        if ($lab !== null && !is_bool($lab)) {
            throw new RestError('groddle_credit_lab', 'Lab tested is true or false.', 400);
        }
        return ['kind' => $kind, 'points' => $points, 'reason' => $reason, 'refs' => self::refs($body['refs'] ?? []), 'by' => $by, 'lab_tested' => $lab];
    }

    /**
     * Refs as kept: plain one-line strings (a commit id, a release tag,
     * "game v0.12.0"), each at most REF_MAX characters, at most REFS_MAX of
     * them, blanks and repeats dropped. A list, or one string split on commas.
     *
     * @return list<string>
     */
    public static function refs(mixed $refs): array
    {
        if (is_string($refs)) {
            $refs = explode(',', $refs);
        }
        if (!is_array($refs) || !array_is_list($refs)) {
            throw new RestError('groddle_credit_refs', 'Refs are a list of commit ids or release tags.', 400);
        }
        $out = [];
        foreach ($refs as $ref) {
            if (!is_string($ref)) {
                throw new RestError('groddle_credit_refs', 'Each ref is text: a commit id or a release tag.', 400);
            }
            $ref = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/\p{C}+/u', ' ', mb_scrub($ref, 'UTF-8'))));
            if ($ref === '') {
                continue;
            }
            if (mb_strlen($ref) > self::REF_MAX) {
                throw new RestError('groddle_credit_refs', 'A ref is at most ' . self::REF_MAX . ' characters.', 400);
            }
            if (!in_array($ref, $out, true)) {
                $out[] = $ref;
            }
        }
        if (count($out) > self::REFS_MAX) {
            throw new RestError('groddle_credit_refs', 'At most ' . self::REFS_MAX . ' refs.', 400);
        }
        return $out;
    }

    /**
     * #1551: whether a report tested a Testers' Lab feature, from its context (BugReports::context,
     * TicketStore::contextOf): sent from a Lab street, with a Lab feature in its panels line, or
     * from the map maker's pages. The game sends the context, so this only proposes the flag (the
     * Credit box's pre-tick, labSuggested()): put() never reads it.
     *
     * @param array<string, mixed> $context
     */
    public static function labTested(array $context): bool
    {
        $text = static fn (string $key): string => is_scalar($context[$key] ?? null) ? (string) $context[$key] : '';
        return in_array($text('street'), self::LAB_STREETS, true)
            || preg_match(self::LAB_PANELS, $text('panels')) === 1
            || preg_match(self::LAB_PAGES, $text('page')) === 1;
    }

    /** #1551: what one credit counts for: its points, plus LAB_BONUS for a Lab-tested report that earned any. */
    public static function worth(int $points, bool $labTested): int
    {
        return $points > 0 && $labTested ? $points + self::LAB_BONUS : max(0, $points);
    }

    /** worth() in SQL, for a credit row aliased $c: every sum of points goes through it. */
    public static function worthSql(string $c = 'c'): string
    {
        return "({$c}.points + CASE WHEN {$c}.points > 0 AND {$c}.lab_tested = 1 THEN " . self::LAB_BONUS . ' ELSE 0 END)';
    }

    /** A credit row as the console reads it: points as scored, labTested and worth (points with the Lab bonus, #1551). */
    public static function out(array $row): array
    {
        $refs = Json::decode((string) ($row['refs'] ?? '[]'), or: []);
        $lab = (int) ($row['lab_tested'] ?? 0) === 1;
        return [
            'ticket' => (int) $row['ticket_id'],
            'points' => (int) $row['points'],
            'labTested' => $lab,
            'worth' => self::worth((int) $row['points'], $lab),
            'kind' => (string) $row['kind'],
            'reason' => (string) $row['reason'],
            'refs' => is_array($refs) ? array_values(array_filter($refs, 'is_string')) : [],
            'by' => (string) $row['scored_by'],
            'at' => SaveShape::time((string) $row['scored_at']),
        ];
    }

    /**
     * The board from each player's totals ({id, points, reports, first,
     * banned, admin}; first is when their first report that led to a change
     * was sent; admin: on the team, Team): players with points, not banned,
     * not the team and not EXCLUDED, most points
     * first, then more reports, then the earliest first report, then the lower
     * id; at most $limit.
     *
     * @param list<array{id: int, points: int, reports: int, first: ?string, banned?: bool, admin?: bool}> $totals
     * @return list<array{id: int, points: int, reports: int, first: ?string, banned?: bool, admin?: bool}>
     */
    public static function rank(array $totals, int $limit = self::BOARD): array
    {
        $rows = array_values(array_filter($totals, static fn (array $t): bool => (int) $t['points'] > 0
            && empty($t['banned'])
            && empty($t['admin'])
            && !in_array((int) $t['id'], self::EXCLUDED, true)));
        usort($rows, static fn (array $a, array $b): int => [(int) $b['points'], (int) $b['reports'], (string) ($a['first'] ?? '9999'), (int) $a['id']]
            <=> [(int) $a['points'], (int) $a['reports'], (string) ($b['first'] ?? '9999'), (int) $b['id']]);
        return array_slice($rows, 0, max(0, $limit));
    }

    // —— The table ——

    public function find(int $ticket): ?array
    {
        return $this->db->row('SELECT * FROM ' . $this->db->table(self::TABLE) . ' WHERE ticket_id = ?', [$ticket]);
    }

    /**
     * Scores a ticket, replacing any earlier score. $credit is input()'s; a lab_tested it leaves
     * out (null) keeps the earlier score's flag, or for a first score is false. Only an explicit
     * true from an administrator's save marks a report Lab tested, never the report's context.
     */
    public function put(int $ticket, int $player, array $credit, int $now): void
    {
        $lab = $credit['lab_tested'] ?? null;
        if (!is_bool($lab)) {
            $was = $this->find($ticket);
            $lab = $was !== null && (int) ($was['lab_tested'] ?? 0) === 1;
        }
        $this->db->execute('REPLACE INTO ' . $this->db->table(self::TABLE) . ' (ticket_id, player_user_id, points, kind, reason, refs, scored_by, scored_at, lab_tested) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $ticket, $player, $credit['points'], $credit['kind'], $credit['reason'], json_encode($credit['refs'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $credit['by'], gmdate('Y-m-d H:i:s', $now), $lab ? 1 : 0,
        ]);
    }

    /**
     * #1551: whether a ticket's own context (the report as sent) says it tested a Lab feature: the
     * credit GET's labSuggested, the Credit box's pre-tick on a first score. A hint for Austin only.
     */
    public function labSuggested(int $ticket): bool
    {
        $raw = $this->db->value('SELECT context FROM ' . $this->db->table(TicketStore::TABLE) . ' WHERE id = ?', [$ticket]);
        return self::labTested(TicketStore::contextOf(['context' => $raw]));
    }

    /**
     * #1551 backfill: the scored reports not yet marked Lab tested whose context says they tested a
     * Lab feature (labTested()), oldest first, each {ticket, player, points, worth}; with $apply
     * they are marked (one UPDATE per ticket, only from 0 to 1). It is meant to run once, as the
     * column arrives (TesterLab's LAB_TESTED_ROUTE keeps it to once), since it cannot tell a report
     * Austin cleared from one never looked at. Reports filed elsewhere about a Lab feature are not
     * found here: the console's Credit box marks those.
     *
     * @return list<array{ticket: int, player: int, points: int, worth: int}>
     */
    public function labTestedBackfill(bool $apply = false): array
    {
        $rows = $this->db->rows('SELECT c.ticket_id, c.player_user_id, c.points, t.context FROM ' . $this->db->table(self::TABLE) . ' c JOIN '
            . $this->db->table(TicketStore::TABLE) . ' t ON t.id = c.ticket_id WHERE c.lab_tested = 0 ORDER BY c.ticket_id ASC');
        $out = [];
        foreach ($rows as $r) {
            if (!self::labTested(TicketStore::contextOf($r))) {
                continue;
            }
            $points = (int) $r['points'];
            $out[] = ['ticket' => (int) $r['ticket_id'], 'player' => (int) $r['player_user_id'], 'points' => $points, 'worth' => self::worth($points, true)];
            if ($apply) {
                $this->db->execute('UPDATE ' . $this->db->table(self::TABLE) . ' SET lab_tested = 1 WHERE ticket_id = ? AND lab_tested = 0', [(int) $r['ticket_id']]);
            }
        }
        return $out;
    }

    /** Every credit, newest scored first, with its ticket's subject, status and player. */
    public function all(): array
    {
        $t = $this->db->table(TicketStore::TABLE);
        return $this->db->rows('SELECT c.*, t.subject, t.status, t.created_at AS ticket_created_at FROM ' . $this->db->table(self::TABLE) . " c JOIN {$t} t ON t.id = c.ticket_id ORDER BY c.scored_at DESC, c.ticket_id DESC");
    }

    /**
     * Closed and answered tickets nobody has scored yet, oldest first (not EXCLUDED's: never on the board).
     * The team's are listed (the console marks them Admin: scoring them is fine, they stay off the boards).
     */
    public function unscored(): array
    {
        $t = $this->db->table(TicketStore::TABLE);
        return $this->db->rows("SELECT t.id, t.player_user_id, t.status, t.subject, t.created_at FROM {$t} t LEFT JOIN " . $this->db->table(self::TABLE) . ' c ON c.ticket_id = t.id WHERE c.ticket_id IS NULL AND t.status IN (?) AND t.player_user_id NOT IN (?) ORDER BY t.id ASC', [self::SCORABLE, self::EXCLUDED]);
    }

    /**
     * Total report credit points across every character of this account's login (Logins: the login's
     * own row and its extra characters, retired ones included; EXCLUDED's never count, as they are
     * never on the board), each credit at its worth() (#1551's Lab bonus included). One indexed
     * query matching PlayerMaps::scored().
     */
    public function loginPoints(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $logins = $this->db->table(Logins::TABLE);
        $sum = $this->db->value('SELECT COALESCE(SUM(' . self::worthSql() . '), 0) FROM ' . $this->db->table(self::TABLE) . ' c WHERE c.points > 0 AND c.player_user_id NOT IN (?) AND c.player_user_id IN ('
            . 'SELECT ?'
            . " UNION SELECT login_id FROM {$logins} WHERE user_id = ?"
            . " UNION SELECT user_id FROM {$logins} WHERE login_id = ?"
            . " UNION SELECT s.user_id FROM {$logins} s JOIN {$logins} me ON me.login_id = s.login_id WHERE me.user_id = ?"
            . ')', [self::EXCLUDED, $userId, $userId, $userId, $userId]);
        return (int) ($sum ?? 0);
    }

    /**
     * Whether a character may enter the Testers' Lab: an administrator (the character's own account
     * or its login) or a login with strictly more than TESTER_LAB_MIN report credit points (26+).
     */
    public static function testerLabEligible(Db $db, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        if (Player::isAdmin($db, $userId)) {
            return true;
        }
        $login = (new Logins($db))->loginOf($userId);
        if ($login !== $userId && Player::isAdmin($db, $login)) {
            return true;
        }
        return TesterLab::labPoints($db, $userId) > self::TESTER_LAB_MIN;
    }

    /** Highest tester tier (0..5) for a login's point total; administrators always count as Tier 5. */
    public static function tierForPoints(int $points, bool $isAdmin = false): int
    {
        if ($isAdmin) {
            return 5;
        }
        $tier = 0;
        foreach (self::TESTER_TIERS as $n => $min) {
            if ($points >= $min) {
                $tier = $n;
            }
        }
        return $tier;
    }

    /** Display title for a tester tier (1..5), or '' when untiered / unknown. */
    public static function tierName(int $tier): string
    {
        return self::TESTER_TIER_NAMES[$tier] ?? '';
    }

    /**
     * All non-banned, non-excluded, non-team logins whose combined report credit points reach
     * Tier 5 (1000+), ordered by points DESC then id ASC, for the Testers' Lab Hall of Testers
     * honor roll.
     *
     * @return list<array{id: int, name: string, points: int}>
     */
    public function architects(): array
    {
        $db = $this->db;
        $credits = $db->table(self::TABLE);
        $logins = $db->table(Logins::TABLE);
        $users = $db->table('users');
        $rows = $db->rows(
            'SELECT u.ID AS id, SUM(' . self::worthSql() . ') AS points'
            . " FROM {$credits} c"
            . " LEFT JOIN {$logins} l ON l.user_id = c.player_user_id"
            . " JOIN {$users} u ON u.ID = COALESCE(l.login_id, c.player_user_id)"
            . " WHERE c.points > 0 AND c.player_user_id NOT IN (?) AND u.ID NOT IN (?)"
            . ' AND NOT ' . AdminConsole::bannedSql($db, 'u.ID')
            . " GROUP BY u.ID"
            . ' HAVING SUM(' . self::worthSql() . ') >= ?'
            . " ORDER BY points DESC, id ASC",
            [self::EXCLUDED, self::EXCLUDED, self::TESTER_TIERS[5]]
        );
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $team = array_flip(Team::of($db, $ids));
        $rows = array_values(array_filter($rows, static fn (array $r): bool => !isset($team[(int) $r['id']])));
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $names = (new Characters($db))->namesOf($ids);
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            if (!isset($names[$id])) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'name' => $names[$id],
                'points' => (int) $r['points'],
            ];
        }
        return $out;
    }

    /**
     * Each player's totals for rank(): points (each credit at its worth(), #1551), reports that led to a change,
     * when the first of those was sent, whether they are banned and whether
     * they are on the team (Team). Players whose account is gone are left out.
     *
     * @return list<array{id: int, points: int, reports: int, first: ?string, banned: bool, admin: bool}>
     */
    public function totals(): array
    {
        $db = $this->db;
        $rows = $db->rows('SELECT c.player_user_id AS id, SUM(' . self::worthSql() . ') AS points, SUM(CASE WHEN c.points > 0 THEN 1 ELSE 0 END) AS reports,'
            . ' MIN(CASE WHEN c.points > 0 THEN t.created_at END) AS first, MAX(b.user_id) AS banned'
            . ' FROM ' . $db->table(self::TABLE) . ' c'
            . ' JOIN ' . $db->table(TicketStore::TABLE) . ' t ON t.id = c.ticket_id'
            . ' JOIN ' . $db->table('users') . ' u ON u.ID = c.player_user_id'
            . ' LEFT JOIN ' . $db->table(AdminConsole::BANS) . ' b ON b.user_id = c.player_user_id AND (b.expires_at IS NULL OR b.expires_at > UTC_TIMESTAMP())'
            . ' GROUP BY c.player_user_id');
        $team = array_flip(Team::of($db, array_map(static fn (array $r): int => (int) $r['id'], $rows)));
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'points' => (int) $r['points'],
            'reports' => (int) $r['reports'],
            'first' => $r['first'] === null ? null : (string) $r['first'],
            'banned' => $r['banned'] !== null,
            'admin' => isset($team[(int) $r['id']]),
        ], $rows);
    }
}
