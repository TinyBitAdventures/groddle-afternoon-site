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
 * Each of a player's own places has its own door setting (ours, Austin 2026-12-13: "With all of the extra
 * livable spaces, it would be nice if each one could be uniquely managed, whether locked or open"): the
 * house (every floor and its back yard; a Quarter lot's house is the same house), the apartment and the
 * treehouse. Group halls keep their own open house (HallSocial) and are not here.
 *
 * - knock: as every place was before (Glitch's house, locations/inc_pols.js pols_canEnter 461-532): the
 *   owner and key holders go in; anyone else knocks and the owner, online and in that place, lets them in.
 *   The default: a place with no row here is knock, so nothing changed for anyone when this came in.
 * - open: anyone the owner does not block goes in without knocking, whether the owner is online or not,
 *   as Glitch's public places let in all but the blocked (pols_canEnter 448-457, is_public). Inside they
 *   are as one let in: they look, they do not tend the gardens or open cabinets (those stay the keys').
 * - locked: the owner and key holders only; nobody can knock, and a let-in from before the lock opens
 *   nothing.
 *
 * Keys are as before: a house key opens the house and the treehouse, an apartment key the apartment
 * (Neighbours). Blocking beats every setting. Table groddle_place_access (one row per place set to open or
 * locked; knock deletes it), read by Neighbours (the visit view, mayEnter, the pass the realtime server
 * reads: its "acc") and told to the realtime server on a change (a proof signed with the realtime secret,
 * {k: home_access, sub: owner, at, v, iat, exp, n}, homes.go home_access_tell), which walks out of that
 * place whoever the new setting no longer lets in. Giving the apartment or the treehouse up forgets its row
 * (Quarter release), so a new one starts as knock.
 *
 * Every home its own room (#1746): an apartment or a treehouse past the first has a door setting of its own, under its
 * place name "apartment:1", "treehouse:2" (Neighbours::placeName), and so does every model home ("model:1"). The
 * answers list only those held; what a player reads names the kind alone.
 *
 * - GET groddle/v1/homes/access: {access: {house, apartment, treehouse, "apartment:1"?...}, places: {the same}}
 *   (places: which of them you hold).
 * - PUT groddle/v1/homes/access {at, access}: sets one; answers as GET with `text` and `told` (the proof).
 */
final readonly class PlaceAccess
{
    public const TABLE = 'groddle_place_access';

    public const OPEN = 'open';
    public const KNOCK = 'knock';
    public const LOCKED = 'locked';

    /** The settings, in the order the game shows them. */
    public const STATES = [self::OPEN, self::KNOCK, self::LOCKED];

    /** What a place with no row is: as every place was before. */
    public const DEFAULT = self::KNOCK;

    /** The places with a door setting (Neighbours::PLACE_*). */
    public const PLACES = [Neighbours::PLACE_HOUSE, Neighbours::PLACE_APARTMENT, Neighbours::PLACE_TREEHOUSE];

    /** Seconds a change's proof is good for (Neighbours::TELL_TTL). */
    public const TELL_TTL = 120;

    public const TEXT_NO_PLACE = "You don't have that place.";
    public const TEXT_BAD = 'Choose Open, Knock or Locked for your house, apartment or treehouse.';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/homes/access', policy: new Policy(Access::SignedIn))]
    public function show(Request $request): Response
    {
        return Response::json($this->answer($this->minn->reader->userId));
    }

    #[Route(Method::Put, '/groddle/v1/homes/access', policy: new Policy(Access::SignedIn))]
    public function change(Request $request): Response
    {
        $me = $this->minn->reader->userId;
        $body = $request->json();
        $place = $body['at'] ?? null;
        $state = $body['access'] ?? null;
        if (Neighbours::placeParts($place) === null || !in_array($state, self::STATES, true)) {
            throw new RestError('groddle_access_bad', self::TEXT_BAD, 400);
        }
        $db = $this->minn->db;
        if (!self::holds($db, $me, $place)) {
            throw new RestError('groddle_access_place', self::TEXT_NO_PLACE, 404);
        }
        self::set($db, $me, $place, $state);
        (new RealtimeCall($this->minn))->post('home_access', ['owner' => $me, 'at' => $place, 'access' => $state], 0.8);
        return Response::json($this->answer($me) + ['at' => $place, 'text' => self::changedText($place, $state), 'told' => $this->tell($me, $place, $state)]);
    }

    /** @return array{access: array<string, string>, places: array<string, bool>} */
    private function answer(int $me): array
    {
        $db = $this->minn->db;
        $access = self::of($db, $me);
        $places = [];
        foreach (array_keys($access) as $place) {
            $places[$place] = self::holds($db, $me, $place);
        }
        return ['access' => $access, 'places' => $places];
    }

    /** Whether id holds that very place: a home street for the house, the Quarter row with its room for any other. */
    public static function holds(Db $db, int $id, string $place): bool
    {
        $at = Neighbours::placeParts($place);
        return match ($at['kind'] ?? null) {
            null => false,
            Neighbours::PLACE_HOUSE => Neighbours::hasHome(Neighbours::state($db, $id)),
            default => Quarter::holdsRoom($db, $id, $at['kind'], $at['room']),
        };
    }

    /**
     * Every place's setting for owner, knock where none is kept: the house, the apartment and the treehouse always,
     * and each further apartment, treehouse and model home they hold (#1746).
     *
     * @return array<string, string>
     */
    public static function of(Db $db, int $owner): array
    {
        $out = array_fill_keys(self::PLACES, self::DEFAULT);
        if ($owner <= 0) {
            return $out;
        }
        $out += array_fill_keys(Quarter::roomPlaces($db, $owner), self::DEFAULT);
        foreach ($db->rows('SELECT place, access FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ?', [$owner]) as $row) {
            if (isset($out[$row['place']]) && in_array($row['access'], self::STATES, true)) {
                $out[$row['place']] = (string) $row['access'];
            }
        }
        return $out;
    }

    /** One place's setting for owner. */
    public static function get(Db $db, int $owner, string $place): string
    {
        return self::of($db, $owner)[$place] ?? self::DEFAULT;
    }

    /** Keeps owner's setting for place: knock keeps no row (the default). */
    public static function set(Db $db, int $owner, string $place, string $state): void
    {
        $t = $db->table(self::TABLE);
        if ($state === self::DEFAULT) {
            $db->execute("DELETE FROM {$t} WHERE user_id = ? AND place = ?", [$owner, $place]);
            return;
        }
        $db->execute("INSERT INTO {$t} (user_id, place, access, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE access = VALUES(access), updated_at = VALUES(updated_at)", [$owner, $place, $state, gmdate('Y-m-d H:i:s')]);
    }

    /** Forgets owner's setting for place (the apartment or treehouse given up): a new one starts as knock. */
    public static function forget(Db $db, int $owner, string $place): void
    {
        $db->execute('DELETE FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ? AND place = ?', [$owner, $place]);
    }

    /**
     * PURE: whether a visitor may be inside a place set to $state: with its key (the owner counts as
     * one), when it is open, or let in at its door while it is knock. Blocking is the caller's, first.
     */
    public static function opens(string $state, bool $key, bool $letIn): bool
    {
        return $key || $state === self::OPEN || ($state === self::KNOCK && $letIn);
    }

    /**
     * PURE: the settings the pass carries to the realtime server ("acc"): the places not knock, so a
     * pass for a home with none set reads as every pass did before.
     *
     * @param array<string, string> $access
     * @return array<string, string>
     */
    public static function passClaim(array $access): array
    {
        return array_filter($access, static fn (string $s): bool => $s !== self::DEFAULT);
    }

    /** What the seal's key is made from, with the secret the pass is signed with. */
    public const SEAL_KEY = 'groddle home access';

    /** The sealed settings are this long before they are sealed, so their length tells nothing (every place not knock fits). */
    private const SEAL_BYTES = 256;

    /**
     * The door settings a visitor's pass carries: "acc" the ones the visit's answer shows them ($shown:
     * Neighbours::accessShown), and "acx" the rest sealed (AES-256-GCM: iv, text, tag), for the realtime server
     * alone (home_access_seal.go), which holds every door to its setting. A pass's claims can be read by whoever
     * holds it, and a home whose owner hides their name there stays unknown. Always there, always as long.
     *
     * @param array<string, string> $access every place's
     * @param array<string, string> $shown
     * @return array{acc?: array<string, string>, acx?: string}
     */
    public static function passClaims(array $access, array $shown, string $secret): array
    {
        $acc = self::passClaim($shown);
        $hidden = json_encode((object) self::passClaim(array_diff_key($access, $shown)), JSON_THROW_ON_ERROR);
        $iv = random_bytes(12);
        $sealed = openssl_encrypt(str_pad($hidden, self::SEAL_BYTES), 'aes-256-gcm', hash_hmac('sha256', self::SEAL_KEY, $secret, true), OPENSSL_RAW_DATA, $iv, $tag);
        if ($sealed === false) {
            throw new \RuntimeException('The visit pass could not be sealed.');
        }
        return ($acc === [] ? [] : ['acc' => $acc]) + ['acx' => rtrim(strtr(base64_encode($iv . $sealed . $tag), '+/', '-_'), '=')];
    }

    /** PURE: what a visitor hears at a locked place (the realtime server's homeLockedText says the same). */
    public static function lockedText(string $place): string
    {
        return 'That ' . HomeKinds::noun(Neighbours::placeParts($place)['kind'] ?? '') . ' is locked.';
    }

    /** PURE: what the owner reads after a change: the kind of place, never a room's number. */
    public static function changedText(string $place, string $state): string
    {
        $place = HomeKinds::noun(Neighbours::placeParts($place)['kind'] ?? '');
        return match ($state) {
            self::OPEN => "Your {$place} is open. Anyone you don't block can come in.",
            self::LOCKED => "Your {$place} is locked. Only key holders can come in.",
            default => "Visitors knock at your {$place}. Key holders come straight in.",
        };
    }

    /** The proof of a change for the realtime server. */
    private function tell(int $owner, string $place, string $state): ?string
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null) {
            return null;
        }
        $now = time();
        return RealtimeTicket::sign(['k' => 'home_access', 'sub' => $owner, 'at' => $place, 'v' => $state, 'iat' => $now, 'exp' => $now + self::TELL_TTL, 'n' => bin2hex(random_bytes(8))], $secret);
    }
}
