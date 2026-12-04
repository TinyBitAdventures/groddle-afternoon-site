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
 * The Staff plaque (Austin 2026-12-04: "an administrator feature where I can put a label on the front of my
 * house that says 'Staff'"; ours, the game's inventions staff-house-plaque). An administrator's house says
 * Staff on the blank plaque beside its door, for everyone who sees it online: the Quarter houses' own plaque
 * (the game's js/staff-plaque.js, where Glitch's showNumber put a house number), the Quarter lot's name
 * mailbox and the apartment door's name plaque.
 *
 * Who is an administrator is the site's word alone, as the team is everywhere else (Team: the account's
 * manage_options, or any character of its login's), never the game's. The owner chooses: on by default for
 * the team, and turned off or on again in the console's Players menu (an administrator's row only), kept as
 * the character's user meta META ('0' off; none or '1' on). A player's row never offers it and the route
 * refuses one (409), and the route is manage_options only (players get 403).
 *
 *   POST groddle/v1/admin/players/{id}/staff-plaque {"show":bool}
 *        200 {"player":{"id","name"},"staffPlaque":bool,"text"} | 409 groddle_admin_not_staff | 404 groddle_admin_no_player
 *
 * The answers that draw a house carry it on the owner: Quarter::block's fronts and Neighbours' visit
 * (`owner.staff` true, only when shown, a hidden name included: it names nobody), and groddle/v1/me
 * (`staffPlaque` true) for the owner's own home street.
 */
final readonly class StaffPlaque
{
    public const META = 'groddle_staff_plaque';
    public const ROUTE = '/groddle/v1/admin/players/{id:\d+}/staff-plaque';
    public const TEXT_NOT_STAFF = 'Only an administrator\'s house can say Staff.'; // ours

    public function __construct(private Seams $minn)
    {
    }

    /**
     * The owners among `ids` whose houses say Staff: on the team (Team) and not turned off.
     *
     * @param list<int> $ids
     * @return array<int, true>
     */
    public static function of(Db $db, array $ids): array
    {
        $team = Team::of($db, $ids);
        if ($team === []) {
            return [];
        }
        $off = [];
        foreach ($db->rows('SELECT user_id FROM ' . $db->table('usermeta') . ' WHERE meta_key = ? AND meta_value = ? AND user_id IN (?)', [self::META, '0', $team]) as $r) {
            $off[(int) $r['user_id']] = true;
        }
        $out = [];
        foreach ($team as $id) {
            if (!isset($off[$id])) {
                $out[$id] = true;
            }
        }
        return $out;
    }

    /** Whether one owner's houses say Staff. */
    public static function shows(Db $db, int $id): bool
    {
        return $id > 0 && isset(self::of($db, [$id])[$id]);
    }

    /** The console's view of a character: null when not on the team (no plaque to show), else whether it shows. */
    public static function setting(Db $db, int $id): ?bool
    {
        if ($id <= 0 || Team::of($db, [$id]) === []) {
            return null;
        }
        return self::shows($db, $id);
    }

    /** An owner row as an answer carries it, with `staff` true when their houses say Staff. @param array<string, mixed> $owner @return array<string, mixed> */
    public static function mark(array $owner, bool $staff): array
    {
        return $staff ? $owner + ['staff' => true] : $owner;
    }

    #[Route(Method::Post, self::ROUTE, policy: new Policy(Access::Cap, Team::CAP))]
    public function set(Request $request, string $id): Response
    {
        $admin = $this->minn->user() ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        $out = self::change($this->minn->db, $admin->id, (int) $id, ($request->json()['show'] ?? null) !== false);
        return Response::json($out)->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * An administrator (`admin`, the route's caller) turns a team character's plaque on or off: the answer, or a
     * RestError for a character that is not there (404) or not on the team (409: a player's house never says Staff).
     *
     * @return array{player: array{id: int, name: string}, staffPlaque: bool, text: string}
     */
    public static function change(Db $db, int $admin, int $player, bool $show): array
    {
        $name = (new Characters($db))->namesOf([$player])[$player] ?? null;
        if ($name === null) {
            throw new RestError('groddle_admin_no_player', 'No player has that id.', 404);
        }
        // The site decides who is staff: a player's house never says it, whoever asks.
        if (Team::of($db, [$player]) === []) {
            throw new RestError('groddle_admin_not_staff', self::TEXT_NOT_STAFF, 409);
        }
        (new Users($db))->setMeta($player, self::META, $show ? '1' : '0');
        AdminConsole::recordAction($db, $admin, $player, 'staff', ['show' => $show], 'stored');
        return [
            'player' => ['id' => $player, 'name' => $name],
            'staffPlaque' => $show,
            'text' => $show ? "{$name}'s house says Staff." : "{$name}'s house no longer says Staff.",
        ];
    }
}
