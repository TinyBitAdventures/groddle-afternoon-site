<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Content\Users;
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
 * The Testers' Lab progression ladder (5 tiers: >25, 100, 250, 500, 1000 login report points;
 * administrators always count as Tier 5):
 *
 *   GET  groddle/v1/tester-lab/honor-roll        (public)
 *        200 {"tiers":[{"tier","minPoints","name"}],"architects":[{"id","name","points"}]}
 *   POST groddle/v1/tester-lab/plaque {"show":bool} (signed in, Tier 5 or admin)
 *        200 {"architectPlaque":bool} | 400 groddle_tester_lab_bad | 403 groddle_tester_lab_tier
 *   GET  groddle/v1/tester-lab/maps              (signed in) the caller's shared maps and what they add (I557, MapLabPoints)
 *        200 {"needed":10,"points":10,"mapsMax":2,"maps":[{"id","title","votes","points"}]}
 *   GET  groddle/v1/admin/tester-lab/alt-link    (manage_options)
 *        200 {"links":[{"user":{"id","name"},"main":{"id","name"},"altOf":int}]}
 *   PUT  groddle/v1/admin/tester-lab/alt-link {"user_id":int,"main_user_id":int} (manage_options; 0 clears)
 *        200 {"user":{"id","name"},"main":{"id","name"}|null,"altOf":int,"text":string}
 *   GET  groddle/v1/admin/tester-lab/lab-tested  (manage_options; reads only)
 *        200 {"bonus":4,"reports":[{"ticket","player","points","worth"}],"appliedAt":string|null}
 *   POST groddle/v1/admin/tester-lab/lab-tested  (manage_options) the same, marked: the one-time #1551 backfill
 *        200 {"bonus":4,"reports":[…],"appliedAt":string,"text":string} | 409 groddle_lab_tested_done (it ran once already)
 *
 * Lab tested (#1551, ReportCredits::LAB_BONUS): a credited report that tested a Lab feature is worth
 * 4 more, so Lab points (loginPoints) and the tier the realtime ticket signs rise with it. The
 * backfill marks the scored reports whose own context says they came from the Lab (ReportCredits::
 * labTested); the GET is its preview.
 *
 * Alt-character Lab access (#1374 Option C): an administrator may link an alt character (separate
 * login) to a main character via usermeta ALT_OF_META (int main user_id). Lab access tier uses
 * max(ownPoints, mainPoints) while ReportCredits::rank / totals stay strictly per character so
 * /contribute/ leaderboard scores are never merged.
 *
 * Maps (I557, MapLabPoints): a shared map enough other players voted for adds to Lab points, and only
 * to them, once report points alone have opened the Lab (withMaps).
 *
 * The Tier 5 "Architect of Ur" house plaque is an explicit per-character opt-in stored in user
 * meta PLAQUE_META ('1' on, absent or '0' off), so administrators who already display StaffPlaque
 * are never clobbered while Tier 5 players and administrators can toggle it on or off anytime.
 */
final readonly class TesterLab
{
    public const PLAQUE_META = 'groddle_architect_plaque';
    public const ALT_OF_META = 'groddle_lab_alt_of';
    public const HONOR_ROLL_ROUTE = '/groddle/v1/tester-lab/honor-roll';
    public const PLAQUE_ROUTE = '/groddle/v1/tester-lab/plaque';
    public const MAPS_ROUTE = '/groddle/v1/tester-lab/maps';
    public const ALT_LINK_ROUTE = '/groddle/v1/admin/tester-lab/alt-link';
    public const LAB_TESTED_ROUTE = '/groddle/v1/admin/tester-lab/lab-tested';
    /** When the #1551 backfill ran (UTC), so it runs once: a report Austin clears afterwards is never marked again. */
    public const LAB_TESTED_OPTION = 'groddle_lab_tested_backfilled';

    public function __construct(private Seams $minn)
    {
    }

    /** The 5-tier ladder definitions for the honor roll and UI. @return list<array{tier: int, minPoints: int, name: string}> */
    public static function tiers(): array
    {
        $out = [];
        foreach (ReportCredits::TESTER_TIERS as $tier => $min) {
            $out[] = [
                'tier' => $tier,
                'minPoints' => $min,
                'name' => ReportCredits::tierName($tier),
            ];
        }
        return $out;
    }

    /**
     * Linked main character user_id for Testers' Lab access (1-hop, non-transitive), or 0 when
     * unlinked. Checks the character itself first, then its login id for extra characters on the
     * same login.
     */
    public static function altOf(Db $db, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $users = new Users($db);
        $raw = $users->meta($userId, self::ALT_OF_META);
        $main = is_string($raw) && ctype_digit(trim($raw)) ? (int) trim($raw) : 0;
        if ($main > 0 && $main !== $userId) {
            return $main;
        }
        $login = (new Logins($db))->loginOf($userId);
        if ($login > 0 && $login !== $userId) {
            $rawLogin = $users->meta($login, self::ALT_OF_META);
            $loginMain = is_string($rawLogin) && ctype_digit(trim($rawLogin)) ? (int) trim($rawLogin) : 0;
            if ($loginMain > 0 && $loginMain !== $userId && $loginMain !== $login) {
                return $loginMain;
            }
        }
        return 0;
    }

    /**
     * Effective points for Testers' Lab tier evaluation: max(ownPoints, mainPoints) when linked
     * as an alt via ALT_OF_META, else the character/login's own ReportCredits::loginPoints(); and
     * their maps' points on top (withMaps). Never alters or merges leaderboard totals.
     */
    public static function labPoints(Db $db, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $credits = new ReportCredits($db);
        $own = $credits->loginPoints($userId);
        $main = self::altOf($db, $userId);
        return self::withMaps($db, $userId, $main > 0 ? max($own, $credits->loginPoints($main)) : $own);
    }

    /** Report points with what the player's maps add (MapLabPoints). Report points alone open the Lab: at TESTER_LAB_MIN or under, maps add nothing. */
    private static function withMaps(Db $db, int $userId, int $reportPoints): int
    {
        return $reportPoints > ReportCredits::TESTER_LAB_MIN ? $reportPoints + MapLabPoints::of($db, $userId) : $reportPoints;
    }

    /**
     * A character's Testers' Lab access summary: own report points (unchanged for leaderboards),
     * effective Lab points (max with linked main when set, and their maps' points), tier (0..5), eligibility, and linked
     * main user_id (0 when unlinked).
     *
     * @return array{points: int, labPoints: int, tier: int, eligible: bool, linkedMain: int}
     */
    public static function access(Db $db, int $userId): array
    {
        if ($userId <= 0) {
            return ['points' => 0, 'labPoints' => 0, 'tier' => 0, 'eligible' => false, 'linkedMain' => 0];
        }
        $credits = new ReportCredits($db);
        $points = $credits->loginPoints($userId);
        $linkedMain = self::altOf($db, $userId);
        $labPoints = self::withMaps($db, $userId, $linkedMain > 0 ? max($points, $credits->loginPoints($linkedMain)) : $points);
        $isAdmin = Player::isAdmin($db, $userId) || Team::is($db, $userId);
        $tier = ReportCredits::tierForPoints($labPoints, $isAdmin);
        return [
            'points' => $points,
            'labPoints' => $labPoints,
            'tier' => $tier,
            'eligible' => $tier >= 1,
            'linkedMain' => $linkedMain,
        ];
    }

    /**
     * Alias of access() for callers reading a character's Testers' Lab status.
     *
     * @return array{points: int, labPoints: int, tier: int, eligible: bool, linkedMain: int}
     */
    public static function status(Db $db, int $userId): array
    {
        return self::access($db, $userId);
    }

    /** A character's tester tier (0..5): administrators / team always count as Tier 5. */
    public static function tierOf(Db $db, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        if (Player::isAdmin($db, $userId) || Team::is($db, $userId)) {
            return 5;
        }
        return ReportCredits::tierForPoints(self::labPoints($db, $userId), false);
    }

    /**
     * The owners among `userIds` whose houses display the Tier 5 "Architect of Ur" plaque:
     * explicitly turned on (PLAQUE_META = '1') and currently Tier 5 (or on the team).
     *
     * @param list<int> $userIds
     * @return array<int, true>
     */
    public static function plaqueOf(Db $db, array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $on = [];
        foreach ($db->rows('SELECT user_id FROM ' . $db->table('usermeta') . ' WHERE meta_key = ? AND meta_value = ? AND user_id IN (?)', [self::PLAQUE_META, '1', $ids]) as $r) {
            $on[] = (int) $r['user_id'];
        }
        if ($on === []) {
            return [];
        }
        $team = array_flip(Team::of($db, $on));
        $out = [];
        foreach ($on as $id) {
            if (isset($team[$id]) || self::labPoints($db, $id) >= ReportCredits::TESTER_TIERS[5]) {
                $out[$id] = true;
            }
        }
        return $out;
    }

    /** Whether one owner's houses display the Tier 5 "Architect of Ur" plaque. */
    public static function plaqueShows(Db $db, int $userId): bool
    {
        return $userId > 0 && isset(self::plaqueOf($db, [$userId])[$userId]);
    }

    /** An owner row as an answer carries it, with `architect` true when their house shows the Architect plaque. @param array<string, mixed> $owner @return array<string, mixed> */
    public static function markPlaque(array $owner, bool $architect): array
    {
        return $architect ? $owner + ['architect' => true] : $owner;
    }

    /**
     * Turns a character's "Architect of Ur" house plaque on or off; refuses callers below Tier 5 (403).
     *
     * @return array{architectPlaque: bool}
     */
    public static function setPlaque(Db $db, int $userId, bool $show): array
    {
        if (self::tierOf($db, $userId) < 5) {
            throw new RestError('groddle_tester_lab_tier', 'Reach Architect of Ur (1,000 report points) to display the Architect plaque.', 403);
        }
        (new Users($db))->setMeta($userId, self::PLAQUE_META, $show ? '1' : '0');
        return ['architectPlaque' => $show];
    }

    /** The Tier 5 Hall of Testers honor roll and 5-tier progression definitions. */
    #[Route(Method::Get, self::HONOR_ROLL_ROUTE, policy: new Policy(Access::Public))]
    public function honorRoll(Request $request): Response
    {
        return Response::json([
            'tiers' => self::tiers(),
            'architects' => (new ReportCredits($this->minn->db))->architects(),
        ]);
    }

    /** The signed-in player's shared maps, each with other players' votes and the Lab points it adds. */
    #[Route(Method::Get, self::MAPS_ROUTE, policy: new Policy(Access::SignedIn))]
    public function maps(Request $request): Response
    {
        $user = $this->minn->user() ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        return Response::json([
            'needed' => MapLabPoints::VOTES,
            'points' => MapLabPoints::POINTS,
            'mapsMax' => MapLabPoints::MAPS_MAX,
            'maps' => MapLabPoints::maps($this->minn->db, $user->id),
        ])->withHeader('Cache-Control', 'private, no-store');
    }

    /** Toggle the signed-in character's Tier 5 "Architect of Ur" house plaque. */
    #[Route(Method::Post, self::PLAQUE_ROUTE, policy: new Policy(Access::SignedIn))]
    public function plaque(Request $request): Response
    {
        $user = $this->minn->user() ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        Logins::guard($request, $user->id);
        if (AdminConsole::banned($this->minn->db, $user->id) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $show = $request->json()['show'] ?? null;
        if (!is_bool($show)) {
            throw new RestError('groddle_tester_lab_bad', 'Say on or off.', 400);
        }
        return Response::json(self::setPlaque($this->minn->db, $user->id, $show))
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * Link or unlink an alt character to a main character for Testers' Lab access only
     * (`$mainUserId === 0` clears the link). Leaderboard points in ReportCredits are untouched.
     *
     * @return array{user: array{id: int, name: string}, main: ?array{id: int, name: string}, altOf: int, text: string}
     */
    public static function setAltLink(Db $db, int $admin, int $userId, int $mainUserId): array
    {
        if ($userId <= 0 || $mainUserId < 0) {
            throw new RestError('groddle_tester_lab_bad', 'Give a valid user_id and main_user_id (0 to clear).', 400);
        }
        $characters = new Characters($db);
        $userName = $characters->namesOf([$userId])[$userId] ?? null;
        if ($userName === null) {
            throw new RestError('groddle_admin_no_player', 'No player has that id.', 404);
        }
        $users = new Users($db);
        if ($mainUserId === 0) {
            $users->deleteMeta($userId, self::ALT_OF_META);
            AdminConsole::recordAction($db, $admin, $userId, 'lab_alt', ['main' => 0], 'stored');
            return [
                'user' => ['id' => $userId, 'name' => $userName],
                'main' => null,
                'altOf' => 0,
                'text' => "Cleared Testers' Lab alt link for {$userName}.",
            ];
        }
        if ($mainUserId === $userId) {
            throw new RestError('groddle_tester_lab_self', 'A character cannot be linked to itself.', 400);
        }
        $mainName = $characters->namesOf([$mainUserId])[$mainUserId] ?? null;
        if ($mainName === null) {
            throw new RestError('groddle_admin_no_player', 'No player has that main_user_id.', 404);
        }
        if (self::altOf($db, $mainUserId) === $userId) {
            throw new RestError('groddle_tester_lab_cycle', 'Those two characters cannot be linked to each other.', 409);
        }
        $users->setMeta($userId, self::ALT_OF_META, (string) $mainUserId);
        AdminConsole::recordAction($db, $admin, $userId, 'lab_alt', ['main' => $mainUserId], 'stored');
        return [
            'user' => ['id' => $userId, 'name' => $userName],
            'main' => ['id' => $mainUserId, 'name' => $mainName],
            'altOf' => $mainUserId,
            'text' => "Linked {$userName} to {$mainName} for Testers' Lab access.",
        ];
    }

    /**
     * All active alt-to-main Testers' Lab access links.
     *
     * @return list<array{user: array{id: int, name: string}, main: array{id: int, name: string}, altOf: int}>
     */
    public static function listAltLinks(Db $db): array
    {
        $rows = $db->rows(
            'SELECT user_id, meta_value FROM ' . $db->table('usermeta') . ' WHERE meta_key = ? ORDER BY user_id ASC',
            [self::ALT_OF_META]
        );
        $pairs = [];
        $ids = [];
        foreach ($rows as $r) {
            $uid = (int) $r['user_id'];
            $raw = trim((string) ($r['meta_value'] ?? ''));
            $mid = ctype_digit($raw) ? (int) $raw : 0;
            if ($uid <= 0 || $mid <= 0 || $uid === $mid) {
                continue;
            }
            $pairs[] = [$uid, $mid];
            $ids[] = $uid;
            $ids[] = $mid;
        }
        if ($pairs === []) {
            return [];
        }
        $names = (new Characters($db))->namesOf(array_values(array_unique($ids)));
        $out = [];
        foreach ($pairs as [$uid, $mid]) {
            $out[] = [
                'user' => ['id' => $uid, 'name' => $names[$uid] ?? "#{$uid}"],
                'main' => ['id' => $mid, 'name' => $names[$mid] ?? "#{$mid}"],
                'altOf' => $mid,
            ];
        }
        return $out;
    }

    /** List all Testers' Lab alt-to-main access links (administrators only). */
    #[Route(Method::Get, self::ALT_LINK_ROUTE, policy: new Policy(Access::Cap, Team::CAP))]
    public function altLinks(Request $request): Response
    {
        return Response::json(['links' => self::listAltLinks($this->minn->db)])
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /** Set or clear an alt-to-main Testers' Lab access link (administrators only). */
    #[Route(Method::Put, self::ALT_LINK_ROUTE, policy: new Policy(Access::Cap, Team::CAP))]
    public function altLink(Request $request): Response
    {
        $admin = $this->minn->user() ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        $body = $request->json();
        $userId = $body['user_id'] ?? null;
        $mainUserId = array_key_exists('main_user_id', $body) ? ($body['main_user_id'] ?? 0) : null;
        if (!is_int($userId) || !is_int($mainUserId)) {
            throw new RestError('groddle_tester_lab_bad', 'Give integer user_id and main_user_id (0 to clear).', 400);
        }
        return Response::json(self::setAltLink($this->minn->db, $admin->id, $userId, $mainUserId))
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /** #1551: the scored reports the Lab tested backfill would mark, and what each would be worth (reads only). */
    #[Route(Method::Get, self::LAB_TESTED_ROUTE, policy: new Policy(Access::Cap, Team::CAP))]
    public function labTestedPreview(Request $request): Response
    {
        return Response::json([
            'bonus' => ReportCredits::LAB_BONUS,
            'reports' => (new ReportCredits($this->minn->db))->labTestedBackfill(false),
            'appliedAt' => $this->minn->site->option(self::LAB_TESTED_OPTION),
        ])->withHeader('Cache-Control', 'private, no-store');
    }

    /** #1551: marks them, once (409 after that), logged like other admin actions. */
    #[Route(Method::Post, self::LAB_TESTED_ROUTE, policy: new Policy(Access::Cap, Team::CAP))]
    public function labTestedBackfill(Request $request): Response
    {
        $admin = $this->minn->user() ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        $db = $this->minn->db;
        if ($this->minn->site->option(self::LAB_TESTED_OPTION) !== null) {
            throw new RestError('groddle_lab_tested_done', 'The Lab tested backfill already ran; mark any other report in its Credit box.', 409);
        }
        $at = gmdate('Y-m-d H:i:s');
        $this->minn->site->setOption(self::LAB_TESTED_OPTION, $at, 'no');
        $marked = (new ReportCredits($db))->labTestedBackfill(true);
        AdminConsole::recordAction($db, $admin->id, 0, 'lab_tested', ['marked' => count($marked), 'tickets' => array_slice(array_map(static fn (array $r): int => $r['ticket'], $marked), 0, 100)], 'stored');
        $n = count($marked);
        return Response::json([
            'bonus' => ReportCredits::LAB_BONUS,
            'reports' => $marked,
            'appliedAt' => $at,
            'text' => $n === 1 ? 'Marked 1 report Lab tested.' : "Marked {$n} reports Lab tested.",
        ])->withHeader('Cache-Control', 'private, no-store');
    }
}
