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
 *
 * The Tier 5 "Architect of Ur" house plaque is an explicit per-character opt-in stored in user
 * meta PLAQUE_META ('1' on, absent or '0' off), so administrators who already display StaffPlaque
 * are never clobbered while Tier 5 players and administrators can toggle it on or off anytime.
 */
final readonly class TesterLab
{
    public const PLAQUE_META = 'groddle_architect_plaque';
    public const HONOR_ROLL_ROUTE = '/groddle/v1/tester-lab/honor-roll';
    public const PLAQUE_ROUTE = '/groddle/v1/tester-lab/plaque';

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

    /** A character's tester tier (0..5): administrators / team always count as Tier 5. */
    public static function tierOf(Db $db, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        if (Player::isAdmin($db, $userId) || PatchHoodie::team($db, $userId)) {
            return 5;
        }
        return ReportCredits::tierForPoints((new ReportCredits($db))->loginPoints($userId), false);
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
        $credits = new ReportCredits($db);
        $out = [];
        foreach ($on as $id) {
            if (isset($team[$id]) || $credits->loginPoints($id) >= ReportCredits::TESTER_TIERS[5]) {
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
}
