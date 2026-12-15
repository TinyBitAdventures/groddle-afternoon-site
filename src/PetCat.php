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
 *   GET  groddle/v1/pet-cat/{id}                       {"cat": {"name", "skin"?} | null} (signed in; the name through
 *                                                       the word filter for anyone but its owner; "skin" omitted when classic '')
 *   POST groddle/v1/pet-cat/name {"name"}              the caller's own cat only: 200 {"cat"} | 404 groddle_pet_cat_none
 *                                                       | 422 groddle_invalid (nothing left once cleaned; keeps skin)
 *   POST groddle/v1/pet-cat/skin {"skin": ""|"tigger"} the caller's own cat only: 200 {"cat"} | 404 groddle_pet_cat_none
 *                                                       | 422 groddle_invalid (unknown coat)
 *   POST groddle/v1/admin/players/{id}/pet-cat {"keep":bool, "skin"?:""|"tigger"}
 *        200 {"player":{"id","name"},"petCat":bool,"petCatSkin":string,"text"} | 409 groddle_admin_not_staff | 404 groddle_admin_no_player
 *
 * The name is cleaned by the unified NFC Unicode object-naming rule (spike js/object-names.js,
 * js/heli-kitties.js sanitizeKittyName): NFC-normalized, curly apostrophes straightened, up to 32
 * characters of Unicode letters, numbers, spaces and ' - . , ! ? ¡ ¿, with at least one letter or number.
 */
final readonly class PetCat
{
    public const META = 'groddle_pet_cat';
    public const ROUTE = '/groddle/v1/admin/players/{id:\d+}/pet-cat';
    public const NAME_MAX = 32;
    public const SKINS = ['', 'tigger'];
    public const TEXT_NOT_STAFF = 'Only an administrator can keep a pet cat.'; // ours
    public const TEXT_NONE = 'You do not have a pet cat.'; // ours
    public const TEXT_EMPTY = 'Names need at least one letter or number.'; // ours
    public const TEXT_BAD_SKIN = 'Unknown cat coat.'; // ours

    public function __construct(private Seams $minn)
    {
    }

    /** Unified NFC Unicode object naming rule (matches js/object-names.js & sanitizeKittyName). */
    public static function sanitize(mixed $value): string
    {
        $s = is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
        if ($s === '' || !mb_check_encoding($s, 'UTF-8')) {
            return '';
        }
        if (class_exists(\Normalizer::class)) {
            $norm = \Normalizer::normalize($s, \Normalizer::FORM_C);
            if ($norm !== false) {
                $s = $norm;
            }
        }
        $s = str_replace(["\u{2018}", "\u{2019}"], "'", $s);
        $s = (string) preg_replace('/\s+/u', ' ', $s);
        $s = (string) preg_replace("/[^\\p{L}\\p{N} '.,!?\u{00A1}\u{00BF}-]/u", '', $s);
        $s = trim((string) preg_replace('/ +/', ' ', $s));
        $s = trim(mb_substr($s, 0, self::NAME_MAX, 'UTF-8'));
        return preg_match('/[\p{L}\p{N}]/u', $s) === 1 ? $s : '';
    }

    /** Valid coat skin id: 'tigger' for Tigger tortoiseshell, '' for classic grey. */
    public static function sanitizeSkin(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $s = strtolower(trim($value));
        return $s === 'tigger' ? 'tigger' : '';
    }

    /**
     * Shapes the stored/returned cat record: omits 'skin' when classic ('') so legacy callers and
     * exact-shape tests see ['name' => ...], and carries 'skin' when a custom coat is active.
     *
     * @return array{name: string, skin?: string}
     */
    private static function pack(string $name, string $skin): array
    {
        return $skin === '' ? ['name' => $name] : ['name' => $name, 'skin' => $skin];
    }

    /** The owner's cat as stored, or null (none kept, or the owner is not on the team). @return array{name: string, skin?: string}|null */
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
        $name = self::sanitize(is_array($row) ? ($row['name'] ?? '') : '');
        $skin = self::sanitizeSkin(is_array($row) ? ($row['skin'] ?? '') : '');
        return self::pack($name, $skin);
    }

    /** The cat as `viewer` sees it: its owner the name as given, anyone else through the word filter. @return array{name: string, skin?: string}|null */
    public static function view(Db $db, int $owner, int $viewer): ?array
    {
        $cat = self::of($db, $owner);
        if ($cat === null || $owner === $viewer) {
            return $cat;
        }
        return self::pack(WordFilter::text($cat['name']), $cat['skin'] ?? '');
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

    /** Whose cat skin each of `ids` keeps, among the team ('' classic, 'tigger' tortoiseshell). @param list<int> $ids @return array<int, string> */
    public static function skinsBy(Db $db, array $ids): array
    {
        $team = Team::of($db, $ids);
        if ($team === []) {
            return [];
        }
        $out = [];
        foreach ($db->rows('SELECT user_id, meta_value FROM ' . $db->table('usermeta') . ' WHERE meta_key = ? AND user_id IN (?)', [self::META, $team]) as $r) {
            $row = json_decode((string) ($r['meta_value'] ?? ''), true);
            $out[(int) $r['user_id']] = self::sanitizeSkin(is_array($row) ? ($row['skin'] ?? '') : '');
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
     * Preserves any custom coat skin already set on the cat.
     *
     * @return array{name: string, skin?: string}
     */
    public static function rename(Db $db, int $owner, mixed $value): array
    {
        $existing = self::of($db, $owner);
        if ($existing === null) {
            throw new RestError('groddle_pet_cat_none', self::TEXT_NONE, 404);
        }
        $name = self::sanitize($value);
        if (trim($name) === '') {
            throw new RestError('groddle_invalid', self::TEXT_EMPTY, 422, ['fields' => ['name' => self::TEXT_EMPTY]]);
        }
        $next = self::pack($name, $existing['skin'] ?? '');
        (new Users($db))->setMeta($owner, self::META, (string) json_encode($next));
        return $next;
    }

    #[Route(Method::Post, '/groddle/v1/pet-cat/skin', policy: new Policy(Access::SignedIn))]
    public function skin(Request $request): Response
    {
        $me = (int) $this->minn->reader->userId;
        Logins::guard($request, $me); // 409 character_changed from a page of another character
        if (AdminConsole::banned($this->minn->db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $body = json_decode($request->body, true);
        $has = is_array($body) && array_key_exists('skin', $body);
        $cat = self::setSkin($this->minn->db, $me, $has ? $body['skin'] : null);
        return Response::json(['cat' => $cat])->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * The owner changes their own cat's coat skin ('' classic grey, 'tigger' Tigger tortoiseshell): the cat,
     * or a RestError when they keep none (404) or the skin is unknown (422).
     *
     * @return array{name: string, skin?: string}
     */
    public static function setSkin(Db $db, int $owner, mixed $value): array
    {
        $existing = self::of($db, $owner);
        if ($existing === null) {
            throw new RestError('groddle_pet_cat_none', self::TEXT_NONE, 404);
        }
        $skin = is_string($value) ? strtolower(trim($value)) : null;
        if ($skin === null || !in_array($skin, self::SKINS, true)) {
            throw new RestError('groddle_invalid', self::TEXT_BAD_SKIN, 422, ['fields' => ['skin' => self::TEXT_BAD_SKIN]]);
        }
        $next = self::pack($existing['name'], $skin);
        (new Users($db))->setMeta($owner, self::META, (string) json_encode($next));
        return $next;
    }

    // —— The console ——

    #[Route(Method::Post, self::ROUTE, policy: new Policy(Access::Cap, Team::CAP))]
    public function set(Request $request, string $id): Response
    {
        $admin = $this->minn->user() ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        $body = $request->json();
        $keep = ($body['keep'] ?? null) !== false;
        $skin = null;
        if ($keep && array_key_exists('skin', $body)) {
            $raw = is_string($body['skin']) ? strtolower(trim($body['skin'])) : null;
            if ($raw === null || !in_array($raw, self::SKINS, true)) {
                throw new RestError('groddle_invalid', self::TEXT_BAD_SKIN, 422, ['fields' => ['skin' => self::TEXT_BAD_SKIN]]);
            }
            $skin = $raw;
        }
        $out = self::change($this->minn->db, $admin->id, (int) $id, $keep, $skin);
        return Response::json($out)->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * An administrator (`admin`, the route's caller) gives a team character a pet cat or takes it away: the
     * answer, or a RestError for a character that is not there (404), not on the team (409: a player never
     * keeps one), or given an unknown coat skin (422). Giving one to a character who has one keeps it as it is
     * (one each, its name and coat kept) unless `skin` is explicitly provided to switch coats.
     *
     * @return array{player: array{id: int, name: string}, petCat: bool, petCatSkin: string, text: string}
     */
    public static function change(Db $db, int $admin, int $player, bool $keep, ?string $skin = null): array
    {
        $name = (new Characters($db))->namesOf([$player])[$player] ?? null;
        if ($name === null) {
            throw new RestError('groddle_admin_no_player', 'No player has that id.', 404);
        }
        // The site decides who is staff: a player never keeps a cat, whoever asks.
        if ($keep && Team::of($db, [$player]) === []) {
            throw new RestError('groddle_admin_not_staff', self::TEXT_NOT_STAFF, 409);
        }
        if ($keep && $skin !== null) {
            $skin = strtolower(trim($skin));
            if (!in_array($skin, self::SKINS, true)) {
                throw new RestError('groddle_invalid', self::TEXT_BAD_SKIN, 422, ['fields' => ['skin' => self::TEXT_BAD_SKIN]]);
            }
        }
        $users = new Users($db);
        $current = self::of($db, $player);
        $finalSkin = '';
        if ($keep) {
            if ($current === null) {
                $finalSkin = $skin ?? '';
                $users->setMeta($player, self::META, (string) json_encode(self::pack('', $finalSkin)));
            } elseif ($skin !== null) {
                $finalSkin = $skin;
                $users->setMeta($player, self::META, (string) json_encode(self::pack($current['name'], $finalSkin)));
            } else {
                $finalSkin = $current['skin'] ?? '';
            }
        } else {
            $users->deleteMeta($player, self::META);
        }
        $detail = $keep && $skin !== null ? ['keep' => true, 'skin' => $skin] : ['keep' => $keep];
        AdminConsole::recordAction($db, $admin, $player, 'petcat', $detail, 'stored');
        if (!$keep) {
            $text = "{$name}'s pet cat is gone.";
        } elseif ($current !== null && $skin !== null) {
            $text = $skin === 'tigger'
                ? "{$name}'s pet cat now has the Tigger tortoiseshell coat."
                : "{$name}'s pet cat now has the classic coat.";
        } else {
            $text = "{$name} has a pet cat on their home street.";
        }
        return [
            'player' => ['id' => $player, 'name' => $name],
            'petCat' => $keep,
            'petCatSkin' => $keep ? $finalSkin : '',
            'text' => $text,
        ];
    }
}
