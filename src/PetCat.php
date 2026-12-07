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
 * The staff pet cat (Austin 2026-12-06: "I want a pet cat on my home street. I assume that wasn't possible in
 * Glitch. Can we do that, but just as a staff feature? I also want to name my cat."; ours, the game's
 * inventions staff-pet-cat). Glitch had no owned pets: its Heli Kitties lived wild on streets
 * (items/npc_kitty_chicken.js). An administrator's character may keep one Heli Kitty on their home street;
 * everyone who comes by sees it and may pet it, and only its owner names it (no Animal Kinship V needed).
 *
 * Who may have one is the site's word alone, as the team is everywhere else (Team: the account's
 * manage_options, or any character of its login's). An administrator gives one, or takes it away, from the
 * console's Players menu (an administrator's row only), as the Staff plaque is switched: nothing in the game
 * offers it. It is kept as the character's user meta META, one per character: {"name": "..."} ('' unnamed).
 * A cat whose owner left the team is not shown (the answers check Team each time) and comes back if they
 * return.
 *
 *   GET  groddle/v1/pet-cat/{id}                       {"cat": {"name"} | null} (signed in; the name through
 *                                                       the word filter for anyone but its owner)
 *   POST groddle/v1/pet-cat/name {"name"}              the caller's own cat only: 200 {"cat"} | 404 groddle_pet_cat_none
 *                                                       | 422 groddle_invalid (nothing left once cleaned)
 *   POST groddle/v1/admin/players/{id}/pet-cat {"keep":bool}
 *        200 {"player":{"id","name"},"petCat":bool,"text"} | 409 groddle_admin_not_staff | 404 groddle_admin_no_player
 *
 * The name is cleaned as the game's js/heli-kitties.js sanitizeKittyName cleans a Heli Kitty's (its
 * onInputBoxResponse: 32 characters, letters, digits and spaces).
 */
final readonly class PetCat
{
    public const META = 'groddle_pet_cat';
    public const ROUTE = '/groddle/v1/admin/players/{id:\d+}/pet-cat';
    public const NAME_MAX = 32;
    public const TEXT_NOT_STAFF = 'Only an administrator can keep a pet cat.'; // ours
    public const TEXT_NONE = 'You do not have a pet cat.'; // ours
    public const TEXT_EMPTY = 'Use letters, digits and spaces.'; // ours

    public function __construct(private Seams $minn)
    {
    }

    /** sanitizeKittyName: the first 32 characters, then only letters, digits and spaces. */
    public static function sanitize(mixed $value): string
    {
        $s = is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
        return (string) preg_replace('/[^a-z0-9 ]/i', '', mb_substr($s, 0, self::NAME_MAX, 'UTF-8'));
    }

    /** The owner's cat as stored, or null (none kept, or the owner is not on the team). @return array{name: string}|null */
    public static function of(Db $db, int $owner): ?array
    {
        if ($owner <= 0 || Team::of($db, [$owner]) === []) {
            return null;
        }
        $raw = (new Users($db))->meta($owner, self::META);
        if ($raw === null || $raw === '') {
            return null;
        }
        $row = json_decode($raw, true);
        return ['name' => self::sanitize(is_array($row) ? ($row['name'] ?? '') : '')];
    }

    /** The cat as `viewer` sees it: its owner the name as given, anyone else through the word filter. @return array{name: string}|null */
    public static function view(Db $db, int $owner, int $viewer): ?array
    {
        $cat = self::of($db, $owner);
        if ($cat === null || $owner === $viewer) {
            return $cat;
        }
        return ['name' => WordFilter::text($cat['name'])];
    }

    /** The console's view of a character: null when not on the team (no cat to keep), else whether they keep one. */
    public static function setting(Db $db, int $id): ?bool
    {
        if ($id <= 0 || Team::of($db, [$id]) === []) {
            return null;
        }
        return self::of($db, $id) !== null;
    }

    /** Whose cat each of `ids` keeps, among the team. @param list<int> $ids @return array<int, true> */
    public static function keptBy(Db $db, array $ids): array
    {
        $team = Team::of($db, $ids);
        if ($team === []) {
            return [];
        }
        $out = [];
        foreach ($db->rows('SELECT user_id FROM ' . $db->table('usermeta') . ' WHERE meta_key = ? AND user_id IN (?)', [self::META, $team]) as $r) {
            $out[(int) $r['user_id']] = true;
        }
        return $out;
    }

    // —— The game ——

    #[Route(Method::Get, '/groddle/v1/pet-cat/{id:\d+}', policy: new Policy(Access::SignedIn))]
    public function show(Request $request, string $id): Response
    {
        $me = (int) $this->minn->reader->userId;
        return Response::json(['cat' => self::view($this->minn->db, (int) $id, $me)])->withHeader('Cache-Control', 'private, no-store');
    }

    #[Route(Method::Post, '/groddle/v1/pet-cat/name', policy: new Policy(Access::SignedIn))]
    public function name(Request $request): Response
    {
        $me = (int) $this->minn->reader->userId;
        Logins::guard($request, $me); // 409 character_changed from a page of another character
        if (AdminConsole::banned($this->minn->db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $body = json_decode($request->body, true);
        $cat = self::rename($this->minn->db, $me, is_array($body) ? ($body['name'] ?? '') : '');
        return Response::json(['cat' => $cat])->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * The owner names their own cat (the caller is always the owner: there is no other cat to name): the cat,
     * or a RestError when they keep none (404) or nothing is left of the name once cleaned (422).
     *
     * @return array{name: string}
     */
    public static function rename(Db $db, int $owner, mixed $value): array
    {
        if (self::of($db, $owner) === null) {
            throw new RestError('groddle_pet_cat_none', self::TEXT_NONE, 404);
        }
        $name = self::sanitize($value);
        if (trim($name) === '') {
            throw new RestError('groddle_invalid', self::TEXT_EMPTY, 422, ['fields' => ['name' => self::TEXT_EMPTY]]);
        }
        (new Users($db))->setMeta($owner, self::META, (string) json_encode(['name' => $name]));
        return ['name' => $name];
    }

    // —— The console ——

    #[Route(Method::Post, self::ROUTE, policy: new Policy(Access::Cap, Team::CAP))]
    public function set(Request $request, string $id): Response
    {
        $admin = $this->minn->user() ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        $out = self::change($this->minn->db, $admin->id, (int) $id, ($request->json()['keep'] ?? null) !== false);
        return Response::json($out)->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * An administrator (`admin`, the route's caller) gives a team character a pet cat or takes it away: the
     * answer, or a RestError for a character that is not there (404) or not on the team (409: a player never
     * keeps one). Giving one to a character who has one keeps it as it is (one each, its name kept).
     *
     * @return array{player: array{id: int, name: string}, petCat: bool, text: string}
     */
    public static function change(Db $db, int $admin, int $player, bool $keep): array
    {
        $name = (new Characters($db))->namesOf([$player])[$player] ?? null;
        if ($name === null) {
            throw new RestError('groddle_admin_no_player', 'No player has that id.', 404);
        }
        // The site decides who is staff: a player never keeps a cat, whoever asks.
        if ($keep && Team::of($db, [$player]) === []) {
            throw new RestError('groddle_admin_not_staff', self::TEXT_NOT_STAFF, 409);
        }
        $users = new Users($db);
        if ($keep && self::of($db, $player) === null) {
            $users->setMeta($player, self::META, (string) json_encode(['name' => '']));
        } elseif (!$keep) {
            $users->deleteMeta($player, self::META);
        }
        AdminConsole::recordAction($db, $admin, $player, 'petcat', ['keep' => $keep], 'stored');
        return [
            'player' => ['id' => $player, 'name' => $name],
            'petCat' => $keep,
            'text' => $keep ? "{$name} has a pet cat on their home street." : "{$name}'s pet cat is gone.",
        ];
    }
}
