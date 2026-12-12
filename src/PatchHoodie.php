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
 * The Patch Hoodie (Austin 2026-12-12: something unique for his administrator character; ours, the game's
 * inventions patch-hoodie). An administrator's Glitch wears Tiny Speck's plain hoodie in a colour no player
 * can pick, with a small print on the chest, for everyone who sees them online. Nothing in the game offers
 * it: no store, catalog, wardrobe picker or trade, and a look a player saves or sends cannot ask for it.
 *
 * Who wears it is the site's word alone, as the team is everywhere else (Team: the account's manage_options,
 * or any character of its login's), never the game's. The wearer chooses, as with the Staff plaque: on by
 * default for the team, turned off or on again in the console's Players menu (an administrator's row only),
 * kept as the character's user meta META ('0' off; none or '1' on). A player's row never offers it and the
 * route refuses one (409); the route is manage_options only (players get 403).
 *
 *   POST groddle/v1/admin/players/{id}/patch-hoodie {"wear":bool}
 *        200 {"player":{"id","name"},"patchHoodie":bool,"text"} | 409 groddle_admin_not_staff | 404 groddle_admin_no_player
 *
 * It reaches the game two ways: groddle/v1/me (`patchHoodie` true, the wearer's own Glitch) and the realtime
 * ticket (claim `hood`: the server tells the street with the player, groddle-afternoon-server Player.Hood).
 * A change shows at the wearer's next ticket (the next connect). The team's `/code` (a sit with a laptop) is
 * the ticket's `team` claim and /me's `team`, the same Team.
 */
final readonly class PatchHoodie
{
    public const META = 'groddle_patch_hoodie';
    public const ROUTE = '/groddle/v1/admin/players/{id:\d+}/patch-hoodie';
    public const TEXT_NOT_STAFF = 'Only an administrator can wear the Patch Hoodie.'; // ours

    public function __construct(private Seams $minn)
    {
    }

    /**
     * The characters among `ids` who wear it: on the team (Team) and not turned off.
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

    /** Whether one character wears it. */
    public static function wears(Db $db, int $id): bool
    {
        return $id > 0 && isset(self::of($db, [$id])[$id]);
    }

    /** Whether one character is on the team (the team's /code; Team). */
    public static function team(Db $db, int $id): bool
    {
        return $id > 0 && Team::of($db, [$id]) !== [];
    }

    /** The console's view of a character: null when not on the team (nothing to wear), else whether they wear it. */
    public static function setting(Db $db, int $id): ?bool
    {
        if (!self::team($db, $id)) {
            return null;
        }
        return self::wears($db, $id);
    }

    #[Route(Method::Post, self::ROUTE, policy: new Policy(Access::Cap, Team::CAP))]
    public function set(Request $request, string $id): Response
    {
        $admin = $this->minn->user() ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        $out = self::change($this->minn->db, $admin->id, (int) $id, ($request->json()['wear'] ?? null) !== false);
        return Response::json($out)->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * An administrator (`admin`, the route's caller) puts a team character's hoodie on or takes it off: the
     * answer, or a RestError for a character that is not there (404) or not on the team (409: a player never
     * wears it, whoever asks).
     *
     * @return array{player: array{id: int, name: string}, patchHoodie: bool, text: string}
     */
    public static function change(Db $db, int $admin, int $player, bool $wear): array
    {
        $name = (new Characters($db))->namesOf([$player])[$player] ?? null;
        if ($name === null) {
            throw new RestError('groddle_admin_no_player', 'No player has that id.', 404);
        }
        if (!self::team($db, $player)) {
            throw new RestError('groddle_admin_not_staff', self::TEXT_NOT_STAFF, 409);
        }
        (new Users($db))->setMeta($player, self::META, $wear ? '1' : '0');
        AdminConsole::recordAction($db, $admin, $player, 'hoodie', ['wear' => $wear], 'stored');
        return [
            'player' => ['id' => $player, 'name' => $name],
            'patchHoodie' => $wear,
            'text' => $wear ? "{$name} wears the Patch Hoodie (from their next connect)." : "{$name} no longer wears the Patch Hoodie (from their next connect).",
        ];
    }
}
