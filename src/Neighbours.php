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

// The table of kinds comes with this file, however it is loaded.
require_once __DIR__ . '/HomeKinds.php';

/**
 * Visiting real players' homes and house keys in multiplayer (register
 * G328), the rules of GameServerJS players/inc_houses.js (houses_visit
 * 961-1035 and its errors in admin_houses_visit 933-959),
 * locations/inc_pols.js (pols_canEnter 278-532: a home street is public
 * unless its owner blocks you; the house needs a key, or the owner online
 * and letting you in), players/inc_visiting.js (opting in for random
 * visitors, visiting_can_opt_in 1-37; a random visit, visiting_visit_random
 * 89-129) and players/inc_acl_keys.js with locations/inc_acl_keys.js (keys:
 * acl_keys_grant 7-42 and its limits, config_prod.js:48-49; revoking,
 * acl_keys_remove 67-81; a block takes keys back both ways,
 * acl_keys_handle_ignore 93-117).
 *
 * - groddle/v1/homes/{id}: someone's home as they keep it, read from their
 *   own save here (systems.home and the homes feature's slice: the house,
 *   furniture, yard, cultivations and styles), never sent by the visitor;
 *   and a pass signed with the realtime secret ({k: home, sub: visitor, o:
 *   owner, name, key}) the game hands the realtime server (homes.go home_pass),
 *   which only lets a holder of a pass onto HOME_<owner>, and into
 *   HOUSE_<owner> with a key (or once the owner lets them in). With it, to
 *   look at only, the owner's Garden Gnomes where they stand ("gnomes"), and
 *   the stacks the owner keeps in their house, back yard and Tower ("stacks",
 *   stackRows: G1190), and the Giant Icons the owner placed ("icons",
 *   iconRows: #697), which a visitor may ruminate, revere and reflect on.
 * - groddle/v1/homes/random: a random home among the players who opted in
 *   (callbacks/player_random_go.php is not in the dump: here, a few
 *   opted-in players in random order, the first one houses_visit allows).
 * - groddle/v1/homes/visitors: opting in and out (table groddle_home_visitors,
 *   pc.home_allow_visits), checked against the caller's save.
 * - groddle/v1/keys: keys given and received, per place (Austin 2026-11-30,
 *   apartment keys: Glitch kept each location's own keys, locations/
 *   inc_acl_keys.js acl_keys_player_has_key): a house key in table
 *   groddle_house_keys, an apartment key in groddle_apartment_keys (one row per
 *   key in each; a table of its own, as declarations only add, so a site from
 *   before reads only house keys). A give names its place ({"id", "at":
 *   "house"|"apartment"}, none: the house), a take back too (?at=). The limits
 *   (config_prod.js:48-49) hold per place. Giving or revoking one answers a
 *   proof signed with the realtime secret ({k: house_key, sub: owner, to:
 *   holder, on, at}) so the realtime server tells the holder (the source's
 *   prompt "<b>X</b> sent you a key to their house!") and, on a revoke, walks
 *   them out of that place (pols_kickPlayer). An apartment key opens the
 *   apartment (its furniture and cabinets, homes.apartment), never the house;
 *   a house key the house, never the apartment. Giving a home up takes the
 *   keys to it back (Quarter::release, inc_pols.js 161).
 *
 * I772, a key to one home (ours, Austin 2026-12-24): every home has keys of its own. The house's
 * keys are groddle_house_keys, the first apartment's (room 0) groddle_apartment_keys, and those of each
 * treehouse and each further apartment groddle_home_keys, a row naming the home ("treehouse",
 * "apartment:1": placeName). A key from before (a house key opened every treehouse of its owner, an
 * apartment key every apartment) became one key for each home it opened, once (splitKeys), so it opens
 * what it opened then, one home can be taken back without the rest, and a home bought later has keys of
 * its own. Keys to a home go with it when it is given up, so the next home with its room number starts
 * with none (dropHomeKeys, in the release's own transaction; grantKey locks the home's row, so a key
 * given at that very moment is refused or goes too).
 * A request names one home with "one" ({"id", "at": "apartment", "one": true}, ?at=house&one=1), as
 * the game since does. Without it "house" and "apartment" are an older game's words: a give is one key,
 * to the house or to the first apartment held, and a take back is every key it shows as one (the
 * house's with every treehouse's, or every apartment's). The answer's `given` and `received` are that
 * older game's (one row a player and kind); `homeKeys` lists each key and `homes` the caller's homes with
 * their addresses. A holder is told a home's address unless its owner hides their name there.
 *
 * G1018 (Austin 2026-11-25: "Only key holders should be able to see
 * inside/backyard. Well and also visitors who knock and are let in."): the
 * house (its furniture on every floor, the stacks and gnomes in it) and the
 * back yard (its cultivations, look and state) go only to whoever may enter
 * (mayEnter): the owner, a key-holder (pols_canEnter 461-476), or someone the
 * owner let in or summoned in, which only the realtime server knows (homes.go
 * house_auth): it hands them a proof signed with the shared secret, {k:
 * house_in, sub: visitor, o: owner, exp}, which the game passes here as ?in=.
 * Everyone else gets the home street and the house from outside. The same
 * holds for the back yard's own answers (HomeYard ?place=yard, HomeMachines'
 * house machines, HomeStreet's house Note Poles).
 *
 * The treehouse (ours, Austin 2026-12-06: "reuse its door, keys and permissions"): a Doon Way
 * Treehouses lot (Quarter kind treehouse) is a room of the house's, opened by its keys (the house's until
 * I772): the owner, a holder of its key, or someone the realtime server let in at the treehouse's door (a let-in
 * proof with "at":"treehouse", which opens the treehouse only). The visit view carries its furniture
 * (`homes.treehouse`, no cabinet's slots, as the apartment's) and where it is (`treehouse`: {street,
 * lot, style}) to them only (forVisitor). Since I772 its keys are its own.
 *
 * Each place's door setting (PlaceAccess, ours 2026-12-13): the house, the apartment and the treehouse
 * each open, knock (the default, everything above) or locked, read here for the visit view, mayEnter and
 * the pass ("acc": the places not knock), which the realtime server holds to at the door.
 *
 * Every home its own room (#1746, #1747, Austin 2026-12-23): an apartment or a treehouse past the first of its kind
 * is a room of its own (Quarter's `room`), kept in the save as homes.apartmentRooms / homes.treehouseRooms ({"1":
 * {...}}, shaped as homes.apartment / homes.treehouse, which stay the first's). Its place name is "apartment:1",
 * "treehouse:2" (placeName): its door setting, a let-in proof's "at" and (I772) a key name that one place. The visit view
 * adds `rooms` ([{at, kind, room, street, lot, style?}]) and those rooms' furniture for the ones the visitor may
 * enter, and says nothing at all of any other (roomsFor, forVisitor).
 *
 * A model home (own-a-model-home, ours, Austin 2026-12-26) is a room of its own too, from the first: "model:1",
 * homes.modelRooms, no bare "model" anywhere. Its keys, door setting, let-in and visit are a further home's, its row in
 * `rooms` says its `layout` as a treehouse's says its style, and no older game's word for a kind of key means one. The
 * kinds and their names are HomeKinds'.
 *
 * R5 (G1313, Austin 2026-11-25: "as Glitch: key holders and let-in visitors
 * go upstairs; upper floors shared like the ground floor"): every floor of the
 * house is the house (isHousePlace). Glitch's house was one location, its
 * floors stacked in it (locations/inc_homes.js homes_add_floor_at 189-219) and
 * joined by Doors no verb guards (items/furniture_door.js), so whoever
 * pols_canEnter let in stood on every floor. So the upper floors' furniture
 * (`homes.floors`), and the stacks, gnomes, Icons and machines on them
 * ("house:1", "house:2"), go to whoever may enter, as the ground floor's do.
 *
 * REST rules: signed in, the cookie with its nonce; the caller is the
 * signed-in user, never read from the request.
 */
final readonly class Neighbours
{
    /** The places a let-in proof names (the realtime server's homes.go placeHouse, placeApartment). */
    public const PLACE_HOUSE = 'house';
    public const PLACE_APARTMENT = 'apartment';
    /** Ours: the treehouse's door (homes.go TREE_<owner>). */
    public const PLACE_TREEHOUSE = 'treehouse';
    /** Ours: a model home, which always has a number: "model:1" (HomeKinds). */
    public const PLACE_MODEL = 'model';
    /** #2071: an extra Quarter lot house past the starter house, numbered from 1: "lot:1" (HomeKinds). */
    public const PLACE_LOT = 'lot';

    public const KEYS = 'groddle_house_keys';

    /** Keys to the first apartment (a table of its own: keys are per place). */
    public const APT_KEYS = 'groddle_apartment_keys';

    /** I772: keys to every other home, each row naming it (`place`): the treehouses and the apartments past the first. */
    public const HOME_KEYS = 'groddle_home_keys';

    /** I772: the row of HOME_KEYS (owner 0, holder 0) that says the keys from before are split (splitKeys). */
    private const SPLIT = 'split';

    public const VISITORS = 'groddle_home_visitors';

    /** config_prod.js:48 acl_keys_per_house_limit. */
    public const HOUSE_LIMIT = 100;

    /** config_prod.js:49 acl_keys_per_player_limit. */
    public const PLAYER_LIMIT = 100;

    /** visiting_can_opt_in: level 4 (inc_visiting.js:3). */
    public const OPT_IN_LEVEL = 4;

    /** visiting_can_opt_in: three cultivated items on the home street (inc_visiting.js:19). */
    public const OPT_IN_CULTIVATIONS = 3;

    /** Seconds a visit pass is good for (the game asks for a fresh one on every visit). */
    public const PASS_TTL = 1800;

    /** G1018: the longest a realtime server's let-in proof may say it lasts (homes.go homeInLife is 600). */
    public const INSIDE_TTL_MAX = 900;

    /** Seconds a key proof is good for. */
    public const TELL_TTL = 120;

    /** Opted-in players tried for one random visit. */
    public const RANDOM_TRIES = 8;

    /**
     * The most of a homes slice sent to a visitor, as JSON. A house holds any number of pieces, as
     * Glitch (config_base.js home_limits 213-236 limits floors, walls and the yard; inc_homes.js
     * counts no furniture; Austin 2026-11-25): a placed piece is about 125 bytes, so this is some
     * 10,000 pieces on the ground floor, far past any house in play. Past it the visit is refused
     * with TEXT_TOO_FULL, never sent with pieces left out.
     */
    public const HOME_BUDGET = 1500000;

    /**
     * The most of all further homes together sent to one visitor (onlyRooms; each alone has HOME_BUDGET, homesSlice).
     * They shared one HOME_BUDGET, so one big second apartment left the next home out of the visit. This is the most a
     * whole save may hold (SaveShape::MAX_BYTES), so homes that came out of one save all fit and only an answer nobody's
     * furniture can make is cut short.
     */
    public const ROOMS_BUDGET = 4 * 1024 * 1024;

    /**
     * The most of the owner's own stacks one visit lists for one room (the house, a Tower floor):
     * what they set on their furniture, which a room with any number of pieces can carry many of.
     * The game's normalizeOwnerStacks keeps 11 rooms of this.
     */
    public const STACKS_MAX = 1000;

    /**
     * R5 (G1313): a place that is a floor of the house: "house" (the ground floor, HOUSE_<id>) or an
     * upper floor, "house:1" / "house:2" (HOUSE_<id>_<floor>; config_base.js home_limits MAX_FLOORS 3).
     */
    public const HOUSE_PLACE = '/^house(:[12])?$/';

    /** The most Garden Gnomes one visit lists. */
    public const GNOMES_MAX = 24;

    /** The most placed Giant Icons one visit lists (#697; the game's ICON_VISIT_MAX). */
    public const ICONS_MAX = 24;

    /** The Giant Icon classes (items/icon_*.js; the game's js/giant-icons-data.js giants). */
    public const ICON_GIANTS = ['alph', 'cosma', 'friendly', 'grendaline', 'humbaba', 'lem', 'mab', 'pot', 'spriggan', 'ti', 'zille'];

    /** npc_garden_gnome.js: three phrases (369), 150 characters each (571). */
    public const GNOME_PHRASES = 3;
    public const GNOME_PHRASE_MAX = 150;

    // The source's words (admin_houses_visit 937-956, visiting_stone.js 136-138, inc_acl_keys.js 9-35, inc_visiting.js 41-46, 128).
    public const TEXT_NOT_FOUND = 'Could not find that player.';
    public const TEXT_BLOCKED = 'You are blocked by that player.';
    public const TEXT_NO_HOUSE = 'Could not find their house.';
    /** Ours: a homes slice over HOME_BUDGET. */
    public const TEXT_TOO_FULL = 'That house holds more than a visit can show.';
    public const TEXT_NEWXP = "That player has not finished the tutorial, and can't be visited until they do.";
    public const TEXT_NEWXP_US = "You can't do that until you finish the tutorial.";
    public const TEXT_RANDOM_NONE = 'Hmm, something went wrong :(';
    /** The remake's own line (the source has none): nobody else is opted in for random visitors at all. */
    public const TEXT_RANDOM_EMPTY = "Nobody's taking visitors right now. Try again later.";
    public const TEXT_LOW_LEVEL = 'You need to reach level 4 first.';
    public const TEXT_NO_CULTIVATION = 'You need to cultivate 3 items.';
    public const TEXT_NO_BUTLER = "You haven't yet unboxed your butler in your front yard.";
    public const TEXT_NO_HOME = 'You need a home street first.';
    public const TEXT_OPTED_IN = "You've been opted in - you will recieve random visitors to your street.";
    public const TEXT_OPTED_OUT = "You've been opted out - you will no longer receive random visitors to your street.";
    public const TEXT_KEY_THEY_BLOCK = "You can't give them a key.";
    public const TEXT_KEY_YOU_BLOCK = "You can't give that player a key because you're blocking them.";
    public const TEXT_KEY_NO_HOUSE = "You can't give out keys because you don't have a house!";
    public const TEXT_KEY_HOUSE_FULL = "You've already given out the maximum number of keys for your house.";
    /** inc_acl_keys.js 9-35's words, the place named (one keyring, two places). */
    public const TEXT_KEY_NO_APARTMENT = "You can't give out keys because you don't have an apartment!";
    public const TEXT_KEY_APARTMENT_FULL = "You've already given out the maximum number of keys for your apartment.";
    /** I772: the same words, the treehouse named. */
    public const TEXT_KEY_NO_TREEHOUSE = "You can't give out keys because you don't have a treehouse!";
    public const TEXT_KEY_TREEHOUSE_FULL = "You've already given out the maximum number of keys for your treehouse.";
    /** Ours, the same words: the model home named. */
    public const TEXT_KEY_NO_MODEL = "You can't give out keys because you don't have an estate!";
    public const TEXT_KEY_MODEL_FULL = "You've already given out the maximum number of keys for your estate.";
    public const TEXT_KEY_NOT_YET = 'Keys are not ready yet. Try again in a moment.';
    public const TEXT_KEY_RING_FULL = 'They already have too many keys on their keyring!';

    public function __construct(private Seams $minn)
    {
    }

    /** Someone's home for a visit (houses_visit), with the pass the realtime server lets you in with. */
    #[Route(Method::Get, '/groddle/v1/homes/{id:\d+}', policy: new Policy(Access::SignedIn))]
    public function home(Request $request, string $id): Response
    {
        // A hidden Quarter lot is asked for by its stand-in number: whoever holds it, never named (Quarter::standIn).
        $owner = Quarter::ownerOf($this->minn->db, (int) $id);
        if ($owner <= 0 || (new Users($this->minn->db))->find($owner) === null) {
            throw new RestError('groddle_home_player', self::TEXT_NOT_FOUND, 404);
        }
        $me = $this->me();
        // I1426: a visit from a profile's link, which anybody can write: the profile's own rule again, with one answer for every no.
        if ($request->query('via') === HomeLink::VIA && ($owner !== (int) $id || ($owner !== $me && !HomeLink::may($this->minn->db, $owner, $me)))) {
            throw new RestError('groddle_home_player', self::TEXT_NOT_FOUND, 404);
        }
        // Austin 2026-12-01: a visit through a Quarter lot's front or an apartment door (`via`) names an
        // owner who hides their name there only to those Quarter::nameShownTo allows.
        $via = (string) ($request->query('via') ?? '');
        // A treehouse's (2026-12-06) by its own show_name, apart from the house's and the apartment's; and each
        // apartment's and treehouse's by its own door (#1746: via=apartment:1; the bare kind is the first).
        $door = self::placeParts($via) ?? ['kind' => $via, 'room' => 0];
        $hide = in_array($door['kind'], Quarter::SIGN_KINDS, true)
            && !Quarter::nameShownTo($this->minn->db, $owner, $me, $door['kind'], Quarter::showsName($this->minn->db, $owner, $door['kind'], $door['room']), $door['room']);
        // A model home always has a number: the bare kind is nobody's door, so it names nobody.
        $hide = $hide || $via === self::PLACE_MODEL || Quarter::standInHides($this->minn->db, (int) $id, $me);
        $view = $this->visit($me, $owner, $this->letIn($request, $me, $owner), $hide);
        if (is_string($view)) {
            throw self::refusal($view);
        }
        return Response::json($view);
    }

    /** A random opted-in player's home (visiting_visit_random, player_random_go.php). */
    #[Route(Method::Post, '/groddle/v1/homes/random', policy: new Policy(Access::SignedIn))]
    public function random(Request $request): Response
    {
        $me = $this->me();
        if (self::inTutorial(self::state($this->minn->db, $me))) {
            throw self::refusal('newxp_us');
        }
        $db = $this->minn->db;
        $visitors = $db->table(self::VISITORS);
        $ignores = $db->table(Buddies::IGNORES);
        // Opted in, not me, and not blocking me (houses_visit 'blocked'): the stone's targets.
        $ids = $db->rows("SELECT v.user_id FROM {$visitors} v WHERE v.user_id <> ?
            AND NOT EXISTS (SELECT 1 FROM {$ignores} i WHERE i.user_id = v.user_id AND i.ignored_id = ?)
            ORDER BY RAND() LIMIT " . self::RANDOM_TRIES, [$me, $me]);
        if ($ids === []) {
            throw new RestError('groddle_home_random_empty', self::TEXT_RANDOM_EMPTY, 404);
        }
        foreach ($ids as $row) {
            $view = $this->visit($me, (int) $row['user_id']);
            if (is_array($view)) {
                return Response::json($view + ['random' => true]);
            }
        }
        throw new RestError('groddle_home_random', self::TEXT_RANDOM_NONE, 404);
    }

    /** Whether the caller gets random visitors, and whether they could opt in now. */
    #[Route(Method::Get, '/groddle/v1/homes/visitors', policy: new Policy(Access::SignedIn))]
    public function visitors(Request $request): Response
    {
        return Response::json($this->visitorsAnswer());
    }

    /** Opts in for random visitors (visiting_opt_in), if visiting_can_opt_in allows. */
    #[Route(Method::Post, '/groddle/v1/homes/visitors', policy: new Policy(Access::SignedIn))]
    public function optIn(Request $request): Response
    {
        $me = $this->me();
        $can = self::canOptIn(self::state($this->minn->db, $me));
        if (!$this->optedIn($me) && !$can['ok']) {
            throw new RestError('groddle_home_' . $can['error'], $can['reason'], 400);
        }
        $db = $this->minn->db;
        $db->execute('INSERT IGNORE INTO ' . $db->table(self::VISITORS) . ' (user_id, opted_at) VALUES (?, ?)', [$me, gmdate('Y-m-d H:i:s')]);
        return Response::json($this->visitorsAnswer() + ['text' => self::TEXT_OPTED_IN]);
    }

    /** Opts out (visiting_opt_out). */
    #[Route(Method::Delete, '/groddle/v1/homes/visitors', policy: new Policy(Access::SignedIn))]
    public function optOut(Request $request): Response
    {
        $db = $this->minn->db;
        $db->execute('DELETE FROM ' . $db->table(self::VISITORS) . ' WHERE user_id = ?', [$this->me()]);
        return Response::json($this->visitorsAnswer() + ['text' => self::TEXT_OPTED_OUT]);
    }

    /** Keys given out and received (acl_keys_build_client_msg). */
    #[Route(Method::Get, '/groddle/v1/keys', policy: new Policy(Access::SignedIn))]
    public function keys(Request $request): Response
    {
        return Response::json($this->keysAnswer());
    }

    /** Gives a player a key to one of your homes (acl_keys_grant; "at" and "one": keyRequest). */
    #[Route(Method::Post, '/groddle/v1/keys', policy: new Policy(Access::SignedIn))]
    public function grant(Request $request): Response
    {
        $me = $this->me();
        $body = $request->json();
        [$place, $one] = self::keyRequest($body['at'] ?? null, $body['one'] ?? null);
        $to = $this->target($body['id'] ?? null);
        $db = $this->minn->db;
        if ($this->ignoring($to, $me)) {
            throw new RestError('groddle_key_blocked', self::TEXT_KEY_THEY_BLOCK, 403);
        }
        if ($this->ignoring($me, $to)) {
            throw new RestError('groddle_key_blocking', self::TEXT_KEY_YOU_BLOCK, 403);
        }
        // An older game names the kind alone: the least it can mean, a key to the first apartment held.
        if (!$one && $place === self::PLACE_APARTMENT) {
            $place = self::firstHome($db, $me, self::PLACE_APARTMENT) ?? $place;
        }
        $held = self::grantKey($db, $me, $to, $place, PlaceAccess::holds($db, $me, $place), gmdate('Y-m-d H:i:s'));
        return Response::json($this->keysAnswer() + ['given' => $to, 'at' => $place, 'told' => $this->tell($me, $to, true, $place)], $held ? 200 : 201);
    }

    /** Takes a key back (acl_keys_remove; ?at= and ?one=: keyRequest): the holder leaves that home if they are in it. */
    #[Route(Method::Delete, '/groddle/v1/keys/{id:\d+}', policy: new Policy(Access::SignedIn))]
    public function revoke(Request $request, string $id): Response
    {
        $me = $this->me();
        [$place, $one] = self::keyRequest($request->query('at'), $request->query('one'));
        $db = $this->minn->db;
        self::splitKeys($db);
        if (!($one ? self::revokeKey($db, $me, (int) $id, $place) : self::revokeKind($db, $me, (int) $id, $place))) {
            throw new RestError('groddle_key_missing', 'They do not have a key to your ' . HomeKinds::noun(self::placeParts($place)['kind'] ?? '') . '.', 404);
        }
        return Response::json($this->keysAnswer() + ['revoked' => (int) $id, 'at' => $place, 'told' => $this->tell($me, (int) $id, false, $place, $one)]);
    }

    /** A key's place from a request: a home's place name, none the house; anything else is refused. */
    public static function keyPlace(mixed $at): string
    {
        if ($at === null || $at === '') {
            return self::PLACE_HOUSE;
        }
        if (self::placeParts($at) !== null) {
            return $at;
        }
        throw new RestError('groddle_key_place', 'Name the house, the apartment or the treehouse.', 400);
    }

    /**
     * I772: the home a request names, and whether it means that one home only: with `one`, or by a name no older
     * game sends. "house" or "apartment" without it is an older game's, whose keys were the kind's.
     *
     * @return array{0: string, 1: bool}
     */
    public static function keyRequest(mixed $at, mixed $one): array
    {
        $place = self::keyPlace($at);
        return [$place, in_array($one, [true, 1, '1'], true) || !in_array($place, [self::PLACE_HOUSE, self::PLACE_APARTMENT], true)];
    }

    /** The table that keeps the keys to a place. */
    public static function keysTable(Db $db, string $place): string
    {
        return $db->table(match ($place) {
            self::PLACE_HOUSE => self::KEYS,
            self::PLACE_APARTMENT => self::APT_KEYS,
            default => self::HOME_KEYS,
        });
    }

    /** PURE: what picks one place's keys in its table (keysTable), with its values. @return array{0: string, 1: list<string>} */
    private static function atPlace(string $place): array
    {
        return in_array($place, [self::PLACE_HOUSE, self::PLACE_APARTMENT], true) ? ['', []] : [' AND place = ?', [$place]];
    }

    /** I772: whether the keys from before are one a home now (splitKeys); false until its table is there. */
    public static function keysSplit(Db $db): bool
    {
        try {
            return $db->value('SELECT 1 FROM ' . $db->table(self::HOME_KEYS) . ' WHERE owner_id = 0 AND holder_id = 0 AND place = ?', [self::SPLIT]) !== null;
        } catch (\mysqli_sql_exception $e) {
            return self::notYet($e);
        }
    }

    /** A table or column minn.json declares that is not there yet (1146, 1054): false, and the next request asks again. */
    private static function notYet(\mysqli_sql_exception $e): bool
    {
        if (!in_array($e->getCode(), [1146, 1054], true)) {
            throw $e;
        }
        return false;
    }

    /**
     * I772, once: every key from before becomes one key for each home it opens now. A house key stays the house's,
     * with one more for each treehouse its owner holds; an apartment key stays the first apartment's, with one more
     * for each other apartment, and goes where the first is given up. The mark goes in with the rows in one
     * transaction, so a second run, or one at the same time, changes nothing: a key taken back since stays taken
     * back. Until it has run every key opens its kind, as before (keyIn). Whether it has.
     */
    public static function splitKeys(Db $db): bool
    {
        if (self::keysSplit($db)) {
            return true;
        }
        $new = $db->table(self::HOME_KEYS);
        $house = $db->table(self::KEYS);
        $apt = $db->table(self::APT_KEYS);
        $lots = $db->table(Quarter::TABLE);
        try {
            return Ledger::atomically($db, static function () use ($db, $new, $house, $apt, $lots): bool {
                // Two homes of a kind with one number: Quarter::migrateRooms has not numbered them yet.
                if ($db->value("SELECT 1 FROM {$lots} WHERE kind IN (?) GROUP BY user_id, kind, room HAVING COUNT(*) > 1 LIMIT 1", [[self::PLACE_APARTMENT, self::PLACE_TREEHOUSE]]) !== null) {
                    return false;
                }
                if ($db->execute("INSERT IGNORE INTO {$new} (owner_id, holder_id, place, granted_at) VALUES (0, 0, ?, ?)", [self::SPLIT, gmdate('Y-m-d H:i:s')]) === 0) {
                    return true; // another request has just done it
                }
                $db->execute("INSERT IGNORE INTO {$new} (owner_id, holder_id, place, granted_at)
                    SELECT k.owner_id, k.holder_id, IF(q.room = 0, 'treehouse', CONCAT('treehouse:', q.room)), k.granted_at
                    FROM {$house} k JOIN {$lots} q ON q.user_id = k.owner_id AND q.kind = 'treehouse'");
                $db->execute("INSERT IGNORE INTO {$new} (owner_id, holder_id, place, granted_at)
                    SELECT k.owner_id, k.holder_id, CONCAT('apartment:', q.room), k.granted_at
                    FROM {$apt} k JOIN {$lots} q ON q.user_id = k.owner_id AND q.kind = 'apartment' AND q.room > 0");
                $db->execute("DELETE k FROM {$apt} k LEFT JOIN {$lots} q ON q.user_id = k.owner_id AND q.kind = 'apartment' AND q.room = 0 WHERE q.user_id IS NULL");
                return true;
            });
        } catch (\mysqli_sql_exception $e) {
            return self::notYet($e);
        }
    }

    /** The place whose key opened $place before I772: the house's for a treehouse, the apartment's for any apartment, '' for a home there was none of then. */
    private static function oldKeyPlace(string $place): string
    {
        return match (self::placeParts($place)['kind'] ?? '') {
            self::PLACE_APARTMENT => self::PLACE_APARTMENT,
            self::PLACE_HOUSE, self::PLACE_TREEHOUSE => self::PLACE_HOUSE,
            default => '',
        };
    }

    /** The first home of a kind a player holds, by its place name (the lowest room number), or null. */
    private static function firstHome(Db $db, int $id, string $kind): ?string
    {
        $room = $db->value('SELECT MIN(room) FROM ' . $db->table(Quarter::TABLE) . ' WHERE user_id = ? AND kind = ?', [$id, $kind]);
        return $room === null ? null : self::placeName($kind, (int) $room);
    }

    /** What a player hears who gives a key to a home they do not hold. */
    private static function noPlace(Db $db, int $owner, string $kind): RestError
    {
        if ($kind !== '' && $kind !== self::PLACE_HOUSE && self::firstHome($db, $owner, $kind) !== null) {
            return new RestError('groddle_key_place', PlaceAccess::TEXT_NO_PLACE, 404); // another of theirs, not that one
        }
        return match ($kind) {
            self::PLACE_APARTMENT => new RestError('groddle_key_no_apartment', self::TEXT_KEY_NO_APARTMENT, 400),
            self::PLACE_TREEHOUSE => new RestError('groddle_key_no_treehouse', self::TEXT_KEY_NO_TREEHOUSE, 400),
            self::PLACE_MODEL => new RestError('groddle_key_no_model', self::TEXT_KEY_NO_MODEL, 400),
            self::PLACE_LOT, self::PLACE_HOUSE => new RestError('groddle_key_no_house', self::TEXT_KEY_NO_HOUSE, 400),
            default => new RestError('groddle_key_place', PlaceAccess::TEXT_NO_PLACE, 404),
        };
    }

    /**
     * acl_keys_grant 7-42 for one place: refused without the place ($has) or past a limit
     * (config_prod.js:48-49: what one place gave out, per place; what the holder holds, across every
     * place, receivedKeys); true when they held that key already (nothing changes). An apartment's or a
     * treehouse's row is locked meanwhile, so a key is never given to a home being given up (dropHomeKeys).
     */
    public static function grantKey(Db $db, int $owner, int $to, string $place, bool $has, string $at): bool
    {
        $home = self::placeParts($place);
        if ($home === null || !$has) {
            throw self::noPlace($db, $owner, $home['kind'] ?? '');
        }
        $split = self::splitKeys($db);
        [$and, $named] = self::atPlace($place);
        if ($named !== [] && !$split) {
            throw new RestError('groddle_key_not_yet', self::TEXT_KEY_NOT_YET, 503);
        }
        return Ledger::atomically($db, static function () use ($db, $owner, $to, $place, $home, $and, $named, $at): bool {
            if ($home['kind'] !== self::PLACE_HOUSE && $db->value('SELECT 1 FROM ' . $db->table(Quarter::TABLE) . ' WHERE user_id = ? AND kind = ? AND room = ? LIMIT 1 FOR UPDATE', [$owner, $home['kind'], $home['room']]) === null) {
                throw self::noPlace($db, $owner, $home['kind']);
            }
            $keys = self::keysTable($db, $place);
            if ($db->value("SELECT 1 FROM {$keys} WHERE owner_id = ? AND holder_id = ?{$and}", [$owner, $to, ...$named]) !== null) {
                return true;
            }
            if ((int) $db->value("SELECT COUNT(*) FROM {$keys} WHERE owner_id = ?{$and}", [$owner, ...$named]) >= self::HOUSE_LIMIT) {
                throw match ($home['kind']) {
                    self::PLACE_APARTMENT => new RestError('groddle_key_apartment_full', self::TEXT_KEY_APARTMENT_FULL, 400, ['limit' => self::HOUSE_LIMIT]),
                    self::PLACE_TREEHOUSE => new RestError('groddle_key_treehouse_full', self::TEXT_KEY_TREEHOUSE_FULL, 400, ['limit' => self::HOUSE_LIMIT]),
                    self::PLACE_MODEL => new RestError('groddle_key_model_full', self::TEXT_KEY_MODEL_FULL, 400, ['limit' => self::HOUSE_LIMIT]),
                    default => new RestError('groddle_key_house_full', self::TEXT_KEY_HOUSE_FULL, 400, ['limit' => self::HOUSE_LIMIT]),
                };
            }
            if (self::receivedKeys($db, $to) >= self::PLAYER_LIMIT) {
                throw new RestError('groddle_key_ring_full', self::TEXT_KEY_RING_FULL, 400, ['limit' => self::PLAYER_LIMIT]);
            }
            $db->execute("INSERT IGNORE INTO {$keys} (owner_id, holder_id, " . ($named === [] ? '' : 'place, ') . 'granted_at) VALUES (?, ?, ' . ($named === [] ? '' : '?, ') . '?)', [$owner, $to, ...$named, $at]);
            return false;
        });
    }

    /** The tables with keys in them: HOME_KEYS once splitKeys has run. @return list<string> */
    private static function keyTables(Db $db): array
    {
        return array_map($db->table(...), self::keysSplit($db) ? [self::KEYS, self::APT_KEYS, self::HOME_KEYS] : [self::KEYS, self::APT_KEYS]);
    }

    /**
     * How many keys a player holds on their one keyring (players/inc_acl_keys.js acl_keys_count_received
     * 121-125: every location's key, so every home's together; the per-player limit,
     * config_prod.js:49, is on this count, where the per-place limit is on what one place gave out).
     */
    public static function receivedKeys(Db $db, int $holder): int
    {
        $n = 0;
        foreach (self::keyTables($db) as $keys) {
            $n += (int) $db->value("SELECT COUNT(*) FROM {$keys} WHERE holder_id = ?", [$holder]);
        }
        return $n;
    }

    /** acl_keys_remove for one place: whether there was a key to take back. */
    public static function revokeKey(Db $db, int $owner, int $holder, string $place): bool
    {
        [$and, $named] = self::atPlace($place);
        if ($named !== [] && !self::keysSplit($db)) {
            return false;
        }
        return $db->execute('DELETE FROM ' . self::keysTable($db, $place) . " WHERE owner_id = ? AND holder_id = ?{$and}", [$owner, $holder, ...$named]) > 0;
    }

    /** I772: what an older game shows as one key taken back: the house's with every treehouse's, or every apartment's. */
    public static function revokeKind(Db $db, int $owner, int $holder, string $place): bool
    {
        $gone = self::revokeKey($db, $owner, $holder, $place);
        // Only those two words are an older game's (keyRequest): a model home's key is never taken back with them.
        $kind = [self::PLACE_APARTMENT => self::PLACE_APARTMENT, self::PLACE_HOUSE => self::PLACE_TREEHOUSE][$place] ?? '';
        if ($kind !== '' && self::keysSplit($db)) {
            $gone = $db->execute('DELETE FROM ' . $db->table(self::HOME_KEYS) . ' WHERE owner_id = ? AND holder_id = ? AND (place = ? OR place LIKE ?)', [$owner, $holder, $kind, $kind . ':%']) > 0 || $gone;
        }
        return $gone;
    }

    /**
     * Giving a home up takes every key to it back (inc_pols.js pols_sellHouse 161): how many went. For the release's
     * transaction, after its row is gone (Quarter::release), so no key is left for the next home with that number.
     */
    public static function dropHomeKeys(Db $db, int $owner, string $kind, int $room): int
    {
        if (!in_array($kind, HomeKinds::roomKinds(), true)) {
            return 0; // a Quarter lot leads to the house, whose keys stay
        }
        if (!self::splitKeys($db)) {
            // Keys are the kind's still: the apartment's go with the last one.
            return $kind === self::PLACE_APARTMENT && !self::hasApartment($db, $owner) ? $db->execute('DELETE FROM ' . $db->table(self::APT_KEYS) . ' WHERE owner_id = ?', [$owner]) : 0;
        }
        $place = self::placeName($kind, $room);
        [$and, $named] = self::atPlace($place);
        return $db->execute('DELETE FROM ' . self::keysTable($db, $place) . " WHERE owner_id = ?{$and}", [$owner, ...$named]);
    }

    /** I1328: who holds a key to that one home of $owner's, with the day each was given. @return list<array{holder_id: int|string, granted_at: string}> */
    public static function holdersAt(Db $db, int $owner, string $place): array
    {
        if (self::placeParts($place) === null || !self::splitKeys($db)) {
            return [];
        }
        [$and, $named] = self::atPlace($place);
        return $db->rows('SELECT holder_id, granted_at FROM ' . self::keysTable($db, $place) . " WHERE owner_id = ?{$and}", [$owner, ...$named]);
    }

    /** I1328: the keys holdersAt read, to the home $owner has in its place (HomeSwap): nobody holds more keys than before. */
    public static function keysTo(Db $db, int $owner, string $place, array $holders): void
    {
        [, $named] = self::atPlace($place);
        $keys = self::keysTable($db, $place);
        foreach ($holders as $h) {
            $db->execute("INSERT IGNORE INTO {$keys} (owner_id, holder_id, " . ($named === [] ? '' : 'place, ') . 'granted_at) VALUES (?, ?, ' . ($named === [] ? '' : '?, ') . '?)', [$owner, (int) $h['holder_id'], ...$named, $h['granted_at']]);
        }
    }

    /** Whether a player holds an apartment (Quarter: a row of kind apartment). */
    public static function hasApartment(Db $db, int $id): bool
    {
        return $id > 0 && $db->value('SELECT 1 FROM ' . $db->table(Quarter::TABLE) . " WHERE user_id = ? AND kind = 'apartment'", [$id]) !== null;
    }

    /** PURE (#1746): the place name of a player's home of that kind and room number: the kind alone for the first (0), '' for no such home (HomeKinds). */
    public static function placeName(string $kind, int $room): string
    {
        return HomeKinds::placeOf($kind, $room);
    }

    /**
     * PURE (#1746): the kind and room number a place name names ("house", "apartment", "treehouse:2", "model:1"), or
     * null for anything else, a bare "model" too (HomeKinds).
     *
     * @return array{kind: string, room: int}|null
     */
    public static function placeParts(mixed $place): ?array
    {
        return HomeKinds::read($place);
    }

    /** PURE (#1746): a player's room of that kind in their homes slice: homes.apartment for 0, homes.apartmentRooms.<n> past it; null for none. */
    public static function savedRoom(?object $homes, string $kind, int $room): ?object
    {
        return HomeKinds::savedRoom($homes, $kind, $room);
    }

    /** PURE: whether a lamp is on inside a player's house, or in the treehouse (or other `$kind` of home) of theirs kept as `$room` (HouseLamps). */
    public static function lampOn(?object $state, ?int $room = null, string $kind = self::PLACE_TREEHOUSE): bool
    {
        $homes = self::feature($state, 'homes');
        return $room === null ? HouseLamps::house($homes) : HouseLamps::room(self::savedRoom($homes, $kind, $room));
    }

    /** Whether holder has a key to owner's place, that very home (pure on the tables; a block is the caller's to check). */
    public static function keyIn(Db $db, int $owner, int $holder, string $place): bool
    {
        if ($owner <= 0 || $holder <= 0 || $owner === $holder || self::placeParts($place) === null) {
            return false;
        }
        $at = self::keysSplit($db) ? $place : self::oldKeyPlace($place);
        if ($at === '') {
            return false;
        }
        [$and, $named] = self::atPlace($at);
        return $db->value('SELECT 1 FROM ' . self::keysTable($db, $at) . " WHERE owner_id = ? AND holder_id = ?{$and}", [$owner, $holder, ...$named]) !== null;
    }

    /**
     * I772: the homes of owner's that holder has a key to, by place name, of those the owner holds now ($held: their
     * apartments' and treehouses' place names; the house always).
     *
     * @param list<string> $held
     * @return list<string>
     */
    public static function placesKeyed(Db $db, int $owner, int $holder, array $held): array
    {
        return array_values(array_filter([self::PLACE_HOUSE, ...$held], static fn (string $p): bool => self::keyIn($db, $owner, $holder, $p)));
    }

    /** PURE (I772, #1851): the home whose key tends a garden's yard (HomeTending): "balcony:1" / "bog_cellar:1" that apartment's, "tree" the treehouse's, "model:1" that model home's, the street's and "back" the house's; '' for no such yard. */
    public static function yardPlace(string $yard): string
    {
        $at = $yard === 'street' ? ['kind' => self::PLACE_HOUSE, 'room' => 0] : HomeKinds::readYard($yard);
        return $at === null ? '' : self::placeName($at['kind'], $at['room']);
    }

    private function me(): int
    {
        return $this->minn->reader->userId;
    }

    /**
     * The visit view, or the houses_visit error: player_not_found, blocked,
     * house_not_found, newxp, newxp_us (or too_full: over HOME_BUDGET).
     *
     * @return array<string, mixed>|string
     */
    private function visit(int $me, int $owner, ?string $letIn = null, bool $hideName = false): array|string
    {
        $db = $this->minn->db;
        if ($owner !== $me && $this->ignoring($owner, $me)) {
            return 'blocked';
        }
        $theirs = self::state($db, $owner);
        if (!self::hasHome($theirs)) {
            return 'house_not_found';
        }
        if ($owner !== $me) {
            if (self::inTutorial($theirs)) {
                return 'newxp';
            }
            if (self::inTutorial(self::state($db, $me))) {
                return 'newxp_us';
            }
        }
        $homes = self::homesSlice($theirs);
        if ($homes === null) {
            return 'too_full';
        }
        $name = (new Characters($db))->namesOf([$owner])[$owner] ?? null;
        if ($name === null) {
            return 'player_not_found';
        }
        // I772: a key opens one home. The owner has them all.
        $held = Quarter::roomsOf($this->minn, $owner);
        $tree = Quarter::treehouseOf($this->minn, $owner);
        $aptRow = Quarter::heldRow($db, $owner, Quarter::KIND_APARTMENT, 0);
        $homesHeld = [...($aptRow !== null ? [self::PLACE_APARTMENT] : []), ...($tree !== null ? [self::PLACE_TREEHOUSE] : []), ...array_column($held, 'at')];
        if ($owner !== $me) {
            $this->dropBlockedKeys($me);
        }
        $keys = $owner === $me ? array_values(array_unique([self::PLACE_HOUSE, self::PLACE_APARTMENT, self::PLACE_TREEHOUSE, ...$homesHeld])) : self::placesKeyed($db, $owner, $me, $homesHeld);
        $key = in_array(self::PLACE_HOUSE, $keys, true);
        $aptKey = in_array(self::PLACE_APARTMENT, $keys, true);
        // The places this visitor may see inside: the house (and its back yard) by its key or a let-in at
        // its door; the apartment by its key or a let-in at its door (keys are per place: Glitch kept a
        // location's own keys, inc_acl_keys.js acl_keys_player_has_key). The owner sees both.
        // Each place's own door setting (PlaceAccess, ours 2026-12-13): open lets anyone in, knock (the default,
        // as before) a key or a let-in, locked a key only.
        $access = PlaceAccess::of($db, $owner);
        $house = PlaceAccess::opens($access[self::PLACE_HOUSE], $key, $letIn === self::PLACE_HOUSE);
        $apartment = PlaceAccess::opens($access[self::PLACE_APARTMENT], $aptKey, $letIn === self::PLACE_APARTMENT);
        // The treehouse by its key, or a let-in at the treehouse's own door (a house let-in is not one).
        $treehouse = PlaceAccess::opens($access[self::PLACE_TREEHOUSE], in_array(self::PLACE_TREEHOUSE, $keys, true), $letIn === self::PLACE_TREEHOUSE);
        $aptPlace = $aptRow !== null ? ['street' => $aptRow['street'], 'lot' => (int) $aptRow['lot']] : null;
        if ($tree === null && is_object($homes) && property_exists($homes, 'treehouse')) {
            // Given up (or never held): its furniture is no room anyone can stand in.
            $homes = clone $homes;
            unset($homes->treehouse);
        }
        // #1746: the apartments and treehouses past the first of each, only those this visitor may enter.
        $others = array_column($held, 'kind');
        if ($aptRow === null) {
            // Room 0 apartment given up (or never held): no room anyone can stand in, as above.
            if (in_array(self::PLACE_APARTMENT, $others, true)) {
                $apartment = false;
            }
            if (is_object($homes) && property_exists($homes, 'apartment')) {
                $homes = clone $homes;
                unset($homes->apartment);
            }
        }
        if ($tree === null && in_array(self::PLACE_TREEHOUSE, $others, true)) {
            $treehouse = false;
        }
        $rooms = self::roomsFor($held, $access, $keys, $letIn);
        // W148: the Patches of each apartment held, as the treehouse's: a tower's on its balcony, a Bottletree's in its root cellar.
        if (is_object($homes) && ($aptRow !== null || in_array(self::PLACE_APARTMENT, $others, true))) {
            $bog = $aptRow !== null ? [0 => Quarter::isBogApartment($this->minn, $owner, 0)] : [];
            foreach ($held as $r) {
                if ($r['kind'] === self::PLACE_APARTMENT) {
                    $bog[(int) $r['room']] = Quarter::isBogApartment($this->minn, $owner, (int) $r['room']);
                }
            }
            $homes = self::liveApartments($homes, $theirs, $bog);
        }
        // The game's I417: its windows glow at night, for whoever stands outside. One word, nothing of the rooms.
        if (self::lampOn($theirs)) {
            $homes = clone $homes;
            $homes->lampOn = true;
        }
        // A hidden name (home() `via`): none in the answer, nor in the pass the realtime server reads.
        if ($hideName) {
            $name = '';
        }
        return self::forVisitor([
            // The Staff plaque (StaffPlaque) and Tier 5 Architect of Ur plaque (TesterLab), the name hidden or not.
            'owner' => StaffPlaque::mark(
                TesterLab::markPlaque(
                    $hideName ? ['id' => $owner, 'name' => null, 'hidden' => true] : ['id' => $owner, 'name' => $name],
                    TesterLab::plaqueShows($db, $owner),
                ),
                StaffPlaque::shows($db, $owner),
            ),
            // Austin 2026-12-04/05: the owner's Quarter lot's house when it is their house style (Quarter::lotHouse, home_house);
            // #1026: a hidden lot's street and number only to its owner, the sprite alone to anyone else;
            // #2122: Tier 5 Architect of Ur Lab Quarter exterior (systems.home.lotHouse) takes precedence when picked.
            'home' => ['owned' => true, 'style' => self::homeStyle($theirs), 'house' => self::homeHouse($theirs), 'lotHouse' => self::labLotHouse($this->minn, $owner, $theirs) ?? Quarter::lotHouse($this->minn, $owner, $me)],
            // Slice 2: the gardens with the key-holders' waiting acts on them (HomeTending), and the Butler as it looks.
            'homes' => HomeTending::overlay($homes, HomeTending::rowsFor($db, $owner, $theirs)),
            'butler' => self::butlerView($theirs, (self::feature($theirs, 'butler')?->owned ?? false) === true ? ButlerParcels::waitingFor($db, $owner) : []),
            'gnomes' => self::gnomeRows($theirs, $house),
            // #697: with each one's shared actions and last tither as the site keeps them (HomeIcons).
            'icons' => HomeIcons::overlay($db, $owner, self::iconRows($theirs)),
            'stacks' => self::stackRows(self::savedEntry($db, $owner, 'droppedItems'), self::feature($theirs, 'homes')),
            'key' => $key,
            // An older game asks this of whichever apartment it is in: only a key to every one of them says yes.
            'aptKey' => self::keysAll($keys, $homesHeld, self::PLACE_APARTMENT),
            // I772: the homes here the visitor has a key to, by place name.
            'keys' => $keys,
            // Where the owner's treehouse is ({street, lot, style}, null for none): forVisitor keeps it for who may enter.
            'treehouse' => $tree,
            // Where the owner's apartment is ({street, lot}, null for none): forVisitor keeps it for who may enter (so Bog Apartments show their Shimla Mirch view).
            'apartment' => $aptPlace,
            // Each place's door setting (PlaceAccess): the door's verb and a locked door's line.
            'access' => $owner === $me ? $access : self::accessShown($access, $held, $rooms),
            // The realtime server holds the door to every setting, so its pass carries them all: those the visitor is
            // not told (a hidden home's) sealed.
            'pass' => $this->pass($me, $owner, $name, $keys, $homesHeld, $access, $owner === $me ? $access : self::accessShown($access, $held, $rooms)),
        ], $house, $apartment, $treehouse, $rooms);
    }

    /**
     * PURE (#1746): the held rooms (Quarter::roomsOf) a visitor may enter, each by its own door setting, with its
     * own key (I772, $keys: placesKeyed) or with a let-in at that very door ($letIn: the one place
     * its proof names). Each as the visit says it, without whether its name shows.
     *
     * @param list<array<string, mixed>> $held
     * @param array<string, string> $access PlaceAccess::of
     * @param list<string> $keys
     * @return list<array{at: string, kind: string, room: int, street: string, lot: int, style?: string}>
     */
    public static function roomsFor(array $held, array $access, array $keys, ?string $letIn): array
    {
        $out = [];
        foreach ($held as $r) {
            if (PlaceAccess::opens($access[$r['at']] ?? PlaceAccess::DEFAULT, in_array($r['at'], $keys, true), $letIn === $r['at'])) {
                unset($r['showName']);
                $out[] = $r;
            }
        }
        return $out;
    }

    /** PURE (I772): whether $keys has a key to every home of that kind among $held, and there is one. */
    public static function keysAll(array $keys, array $held, string $kind): bool
    {
        $of = array_filter($held, static fn (string $p): bool => (self::placeParts($p)['kind'] ?? '') === $kind);
        return $of !== [] && array_diff($of, $keys) === [];
    }

    /**
     * PURE (#1746): the door settings a visitor is told: the house's, the apartment's and the treehouse's as always, and
     * a further home's only when they may enter it or its owner shows their name there, so a hidden home stays unknown.
     *
     * @param array<string, string> $access PlaceAccess::of
     * @param list<array<string, mixed>> $held Quarter::roomsOf
     * @param list<array<string, mixed>> $rooms roomsFor
     * @return array<string, string>
     */
    public static function accessShown(array $access, array $held, array $rooms): array
    {
        $told = array_column($rooms, 'at');
        foreach ($held as $r) {
            if (!$r['showName'] && !in_array($r['at'], $told, true)) {
                unset($access[$r['at']]);
            }
        }
        return $access;
    }

    /**
     * G1018: a visit answer as someone who may (or may not) enter the house sees it. Inside: all of
     * it, and `inside` true. Outside: the home street (its cultivations and look, the Tower, the
     * Butler, the gnomes and stacks out there) and the house from outside (`home.house`), with no
     * furniture or swatches of any floor (`decor`, the upper floors' `floors`) or of the apartment
     * (`apartment`), no back yard (`backYard`, `yardStyle`), and no gnome, stack or Icon on any floor of the house (R5).
     * The treehouse (`homes.treehouse` and where it is, `treehouse`) goes only with $treehouse (the owner, its
     * key, or a let-in at its door); `insideTreehouse` says which.
     * #1746: the further apartments' and treehouses' rooms go only for the $rooms given (roomsFor); with none, neither
     * they nor `rooms` are in the answer, the same as for an owner who has no other home. So does each model home's.
     *
     * @param array<string, mixed> $view
     * @param list<array<string, mixed>> $rooms
     * @return array<string, mixed>
     */
    public static function forVisitor(array $view, bool $inside, bool $apartment = false, bool $treehouse = false, array $rooms = []): array
    {
        if (is_object($view['homes'] ?? null)) {
            $view['homes'] = self::onlyRooms($view['homes'], $rooms);
        }
        if ($rooms !== []) {
            $view['rooms'] = $rooms;
        }
        // I1397: a gnome in an estate, and what it says, is for who may be in that estate.
        if (is_array($view['gnomes'] ?? null)) {
            $in = array_map(static fn (array $r): int => (int) $r['room'], array_filter($rooms, static fn (array $r): bool => $r['kind'] === Quarter::KIND_MODEL));
            $view['gnomes'] = array_values(array_filter($view['gnomes'], static fn (array $g): bool => ($n = self::estateRoom((string) ($g['place'] ?? ''))) === 0 || in_array($n, $in, true)));
        }
        $view['inside'] = $inside;
        $view['insideApartment'] = $apartment;
        $view['insideTreehouse'] = $treehouse;
        if (!$apartment) {
            unset($view['apartment']);
            if (is_object($view['homes'] ?? null)) {
                $homes = clone $view['homes'];
                unset($homes->apartment);
                $view['homes'] = $homes;
            }
        }
        if (!$treehouse) {
            unset($view['treehouse']);
            if (is_object($view['homes'] ?? null)) {
                $homes = clone $view['homes'];
                unset($homes->treehouse);
                $view['homes'] = $homes;
            }
        }
        if ($inside) {
            return $view;
        }
        if (is_object($view['homes'] ?? null)) {
            $homes = clone $view['homes'];
            unset($homes->decor, $homes->floors, $homes->backYard, $homes->yardStyle);
            $view['homes'] = $homes;
        }
        foreach (['gnomes', 'stacks', 'icons'] as $k) {
            if (is_array($view[$k] ?? null)) {
                $view[$k] = array_values(array_filter($view[$k], static fn (array $r): bool => !self::isHousePlace((string) ($r['place'] ?? ''))));
            }
        }
        return $view;
    }

    /**
     * PURE (#1746): a homes slice with only the rooms named ({kind, room}) of apartmentRooms, treehouseRooms and
     * modelRooms, none of the three when it has none of them. No more than ROOMS_BUDGET together, counted here, over the
     * rooms this visitor may enter alone, so one they may not never changes what they are told of the rest.
     */
    private static function onlyRooms(object $homes, array $rooms): object
    {
        $left = self::ROOMS_BUDGET;
        foreach (HomeKinds::savedRooms() as $kind => $key) {
            if (!property_exists($homes, $key)) {
                continue;
            }
            $kept = (object) [];
            foreach ($rooms as $r) {
                $room = $r['kind'] === $kind ? self::savedRoom($homes, $kind, (int) $r['room']) : null;
                if ($room !== null && ($size = self::bytes($room)) <= $left) {
                    $left -= $size;
                    $kept->{(string) $r['room']} = $room;
                }
            }
            $homes = clone $homes;
            unset($homes->{$key});
            if ((array) $kept !== []) {
                $homes->{$key} = $kept;
            }
        }
        return $homes;
    }

    /** I1397: the room number of an estate's place ("model:1"), 0 for any other. */
    private static function estateRoom(string $place): int
    {
        return preg_match('/^model:([1-9]\d?)$/', $place, $m) === 1 ? (int) $m[1] : 0;
    }

    /** R5 (G1313): whether a place is a floor of the house, any of them (HOUSE_PLACE). */
    public static function isHousePlace(string $place): bool
    {
        return preg_match(self::HOUSE_PLACE, $place) === 1;
    }

    /**
     * G1018: whether me may enter owner's house and back yard (pols_canEnter 461-532): the owner, a
     * key-holder, or someone the realtime server let in (the proof in ?in=, insideProof); and, by the
     * house's own door setting (PlaceAccess), anyone not blocked while it is open, and no let-in while locked.
     * #1258: $place PLACE_APARTMENT or PLACE_TREEHOUSE asks the same of that place (its own door setting and
     * let-in; its own key), for the animals kept there (HomeYard); #1746: or of
     * one past the first by its place name ("apartment:1").
     */
    public function mayEnter(Request $request, int $owner, int $me, string $place = self::PLACE_HOUSE): bool
    {
        // #1258: the apartment and the treehouse by their own doors; one given up (or never held) is no place to stand in.
        $at = self::placeParts($place);
        if ($at === null || ($owner !== $me && $at['kind'] !== self::PLACE_HOUSE && !Quarter::holdsRoom($this->minn->db, $owner, $at['kind'], $at['room']))) {
            return false;
        }
        $access = $owner === $me ? PlaceAccess::DEFAULT : PlaceAccess::get($this->minn->db, $owner, $place);
        if ($access === PlaceAccess::OPEN && $this->ignoring($owner, $me)) {
            $access = PlaceAccess::LOCKED;
        }
        $key = $owner !== $me && $this->holdsKeyTo($owner, $me, $place);
        $token = $this->letIn($request, $me, $owner) === $place ? $request->query('in') : null;
        return self::mayEnterWith($owner, $me, $key, $token, (new RealtimeTicket($this->minn))->secret(), time(), $access, $place);
    }

    /**
     * mayEnter's rule (pure): the owner, a key-holder ($key), a good let-in proof for that place ($token)
     * while it is knock, or anyone while it is open ($access, PlaceAccess; a blocked visitor's is the caller's).
     */
    public static function mayEnterWith(int $owner, int $me, bool $key, ?string $token, ?string $secret, int $now, string $access = 'knock', string $place = self::PLACE_HOUSE): bool
    {
        // PlaceAccess::opens's rule, spelled out so this stays pure without it ('open', 'knock', 'locked').
        $letIn = $access === 'knock' && $token !== null && $token !== '' && self::insidePlace($token, $secret, $me, $owner, $now) === $place;
        return $owner === $me || $key || $access === 'open' || $letIn;
    }

    /** The place the realtime server's let-in proof in the request (?in=) lets me into at owner's, or null. */
    private function letIn(Request $request, int $me, int $owner): ?string
    {
        $token = $request->query('in');
        $place = $token !== null && $token !== '' ? self::insidePlace($token, (new RealtimeTicket($this->minn))->secret(), $me, $owner, time()) : null;
        return $place !== null && $this->letInNow($token, $owner, $place) ? $place : null;
    }

    /** Whether a good proof ($token, insidePlace) is of the home its owner has at $place now: one given up since, and another bought with its number, is not it. */
    private function letInNow(string $token, int $owner, string $place): bool
    {
        $at = self::placeParts($place);
        if ($at['kind'] === self::PLACE_HOUSE) {
            return true;
        }
        $since = Quarter::heldSince($this->minn->db, $owner, $at['kind'], $at['room']);
        $iat = json_decode((string) base64_decode(strtr(explode('.', $token)[0], '-_', '+/'), true), true)['iat'] ?? null;
        return $since !== null && is_int($iat) && $iat >= Quarter::unixAt($since);
    }

    /**
     * Whether a let-in proof is good: signed with the shared secret (homes.go insideProof), kind
     * house_in, for me at owner's, not expired, and not made to last past the server's ten minutes.
     */
    public static function insideProof(string $token, ?string $secret, int $me, int $owner, int $now): bool
    {
        return self::insidePlace($token, $secret, $me, $owner, $now) === self::PLACE_HOUSE;
    }

    /**
     * The place a good let-in proof lets me into (homes.go insideProof's "at"): PLACE_HOUSE (the house and
     * its back yard), PLACE_APARTMENT or PLACE_TREEHOUSE (ours: the treehouse only), a further one's place name
     * ("apartment:1", #1746: that one only), or null for a bad proof.
     * A proof from before "at" (an older realtime server) is the house's, the one place it meant then.
     */
    public static function insidePlace(string $token, ?string $secret, int $me, int $owner, int $now): ?string
    {
        if ($secret === null || strlen($token) > 1024 || preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/', $token, $m) !== 1) {
            return null;
        }
        $want = rtrim(strtr(base64_encode(hash_hmac('sha256', $m[1], $secret, true)), '+/', '-_'), '=');
        if (!hash_equals($want, $m[2])) {
            return null;
        }
        $claims = json_decode((string) base64_decode(strtr($m[1], '-_', '+/'), true), true);
        $good = is_array($claims) && ($claims['k'] ?? null) === 'house_in' && ($claims['sub'] ?? null) === $me && ($claims['o'] ?? null) === $owner
            && is_int($claims['exp'] ?? null) && $claims['exp'] >= $now && $claims['exp'] <= $now + self::INSIDE_TTL_MAX && $me !== $owner;
        if (!$good) {
            return null;
        }
        $at = $claims['at'] ?? self::PLACE_HOUSE;
        return self::placeParts($at) !== null ? $at : null;
    }

    private static function refusal(string $error): RestError
    {
        return match ($error) {
            'blocked' => new RestError('groddle_home_blocked', self::TEXT_BLOCKED, 403),
            'house_not_found' => new RestError('groddle_home_none', self::TEXT_NO_HOUSE, 404),
            'too_full' => new RestError('groddle_home_too_full', self::TEXT_TOO_FULL, 413),
            'newxp' => new RestError('groddle_home_newxp', self::TEXT_NEWXP, 403),
            'newxp_us' => new RestError('groddle_home_newxp_us', self::TEXT_NEWXP_US, 403),
            default => new RestError('groddle_home_player', self::TEXT_NOT_FOUND, 404),
        };
    }

    /**
     * The visit pass. "keys" names each home the visitor has a key to (I772); "key" and "aptKey" are for a realtime
     * server from before it, where they open the house with every treehouse and every apartment, so they say yes only
     * to one with a key to all of those.
     *
     * @param list<string> $keys the homes the visitor has a key to (placesKeyed)
     * @param list<string> $held the owner's apartments and treehouses, by place name
     * @param array<string, string> $access every place's door setting
     * @param array<string, string> $shown those the visit's answer tells (PlaceAccess::passClaims: "acc"; the rest sealed, "acx")
     * @return array{token: string, expiresIn: int}|null
     */
    private function pass(int $me, int $owner, string $name, array $keys, array $held, array $access, array $shown): ?array
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null) {
            return null;
        }
        $now = time();
        $payload = ['k' => 'home', 'sub' => $me, 'o' => $owner, 'name' => $name, ...self::passKeys($keys, $held), 'iat' => $now, 'exp' => $now + self::PASS_TTL, ...PlaceAccess::passClaims($access, $shown, $secret)];
        return ['token' => RealtimeTicket::sign($payload, $secret), 'expiresIn' => self::PASS_TTL];
    }

    /** PURE (I772): the pass's key claims (pass()). @return array{key: int, aptKey: int, keys: list<string>} */
    public static function passKeys(array $keys, array $held): array
    {
        $house = in_array(self::PLACE_HOUSE, $keys, true);
        $trees = array_filter($held, static fn (string $p): bool => (self::placeParts($p)['kind'] ?? '') === self::PLACE_TREEHOUSE);
        return ['key' => $house && array_diff($trees, $keys) === [] ? 1 : 0, 'aptKey' => self::keysAll($keys, $held, self::PLACE_APARTMENT) ? 1 : 0, 'keys' => $keys];
    }

    /** The proof of a key given (on) or taken back, for the realtime server: to that one home ("one"), or to every one of an older game's kind (revokeKind). */
    private function tell(int $owner, int $holder, bool $on, string $place = self::PLACE_HOUSE, bool $one = true): ?string
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null) {
            return null;
        }
        $now = time();
        return RealtimeTicket::sign(['k' => 'house_key', 'sub' => $owner, 'to' => $holder, 'on' => $on ? 1 : 0, 'at' => $place, 'one' => $one ? 1 : 0, 'iat' => $now, 'exp' => $now + self::TELL_TTL, 'n' => bin2hex(random_bytes(8))], $secret);
    }

    /** A player id from the body: a number, not the caller, an account that exists. */
    private function target(mixed $id): int
    {
        if (!is_int($id) && !(is_string($id) && preg_match('/^[1-9]\d{0,18}$/', $id) === 1)) {
            throw new RestError('groddle_key_id', 'Name a player by their id.', 400);
        }
        $id = (int) $id;
        if ($id <= 0) {
            throw new RestError('groddle_key_id', 'Name a player by their id.', 400);
        }
        if ($id === $this->me()) {
            throw new RestError('groddle_key_self', 'You already have a key to your own house.', 400);
        }
        if ((new Users($this->minn->db))->find($id) === null) {
            throw new RestError('groddle_key_unknown', self::TEXT_NOT_FOUND, 404);
        }
        return $id;
    }

    private function ignoring(int $ignorer, int $other): bool
    {
        $ignores = $this->minn->db->table(Buddies::IGNORES);
        return $this->minn->db->value("SELECT 1 FROM {$ignores} WHERE user_id = ? AND ignored_id = ?", [$ignorer, $other]) !== null;
    }

    /**
     * Whether holder has a key to owner's place (a home's place name): the one check for "may
     * this player open this owner's home by a key" (HomeTending: a key-holder tends the
     * gardens; LedgerBoxes: opens the cabinets).
     */
    public function holdsKeyTo(int $owner, int $holder, string $place = self::PLACE_HOUSE): bool
    {
        return $owner > 0 && $holder > 0 && $owner !== $holder && $this->holdsKey($owner, $holder, $place);
    }

    /** Whether holder has a key to owner's place; a block either way takes it back (acl_keys_handle_ignore). */
    private function holdsKey(int $owner, int $holder, string $place = self::PLACE_HOUSE): bool
    {
        $this->dropBlockedKeys($holder);
        return self::keyIn($this->minn->db, $owner, $holder, $place);
    }

    /** acl_keys_handle_ignore 93-117: keys between two players where one blocks the other go, for every key of id's, to every home. */
    private function dropBlockedKeys(int $id): void
    {
        $db = $this->minn->db;
        $ignores = $db->table(Buddies::IGNORES);
        foreach (self::keyTables($db) as $keys) {
            $db->execute("DELETE k FROM {$keys} k JOIN {$ignores} i
                ON (i.user_id = k.owner_id AND i.ignored_id = k.holder_id) OR (i.user_id = k.holder_id AND i.ignored_id = k.owner_id)
                WHERE k.owner_id = ? OR k.holder_id = ?", [$id, $id]);
        }
    }

    private function optedIn(int $id): bool
    {
        $db = $this->minn->db;
        return $db->value('SELECT 1 FROM ' . $db->table(self::VISITORS) . ' WHERE user_id = ?', [$id]) !== null;
    }

    /** @return array{allow: bool, can: array{ok: bool, error?: string, reason?: string}} */
    private function visitorsAnswer(): array
    {
        $me = $this->me();
        return ['allow' => $this->optedIn($me), 'can' => self::canOptIn(self::state($this->minn->db, $me))];
    }

    /**
     * acl_keys_build_client_msg: keys_given and keys_received, newest first, with names; each row names its place.
     * `given` and `received` are an older game's rows (oldRows), `homeKeys` each key by its home, `homes` the
     * caller's homes (I772).
     */
    private function keysAnswer(): array
    {
        $db = $this->minn->db;
        $me = $this->me();
        self::splitKeys($db);
        $this->dropBlockedKeys($me);
        $keys = self::keyRows($db, $me);
        $hasHouse = self::hasHome(self::state($db, $me));
        return ['given' => self::oldRows($keys['given'], true), 'received' => self::oldRows($keys['received'], false)] + [
            'houseLimit' => self::HOUSE_LIMIT,
            'playerLimit' => self::PLAYER_LIMIT,
            'hasHouse' => $hasHouse,
            'hasApartment' => self::hasApartment($db, $me),
            'homeKeys' => $keys,
            'homes' => array_values(array_filter(self::addresses($db, [$me])[$me] ?? [], static fn (array $h): bool => $hasHouse || $h['place'] !== self::PLACE_HOUSE)),
        ];
    }

    /**
     * PURE (I772): key rows as a game from before reads them, one a player and kind: "apartment" for any apartment's,
     * else "house". Received, a treehouse's key alone is left out (that game would offer the house); given, it shows,
     * so it can be taken back.
     *
     * @param list<array<string, mixed>> $rows newest first
     * @return list<array{id: int, name: string, at: string, place: string}>
     */
    public static function oldRows(array $rows, bool $given): array
    {
        $out = [];
        foreach ($rows as $r) {
            $place = self::oldKeyPlace((string) $r['place']);
            if ($place === '') {
                continue; // a model home's: no word that game has
            }
            if ($given || $r['place'] === self::PLACE_HOUSE || $place === self::PLACE_APARTMENT) {
                $out[$r['id'] . ':' . $place] ??= ['id' => $r['id'], 'name' => $r['name'], 'at' => $r['at'], 'place' => $place];
            }
        }
        return array_values($out);
    }

    /**
     * I772: where players' homes are, by player: [{place, street, lot, hidden}], the house first ({place: "house"},
     * with the Quarter lot whose house it is, if any), each apartment and treehouse by its place name. `hidden`: the
     * owner hides their name there.
     *
     * @param list<int> $ids
     * @return array<int, list<array{place: string, street?: string, lot?: int, hidden?: bool}>>
     */
    private static function addresses(Db $db, array $ids): array
    {
        $out = array_fill_keys($ids, [self::PLACE_HOUSE => ['place' => self::PLACE_HOUSE]]);
        $rows = $ids === [] ? [] : $db->rows('SELECT user_id, street, lot, kind, room, show_name, home_house FROM ' . $db->table(Quarter::TABLE) . ' WHERE user_id IN (?) ORDER BY kind, room, claimed_at, street, lot', [$ids]);
        foreach ($rows as $r) {
            $lot0 = $r['kind'] === Quarter::KIND_LOT && (int) $r['room'] === 0;
            $place = $lot0 ? self::PLACE_HOUSE : self::placeName((string) $r['kind'], (int) $r['room']);
            $at = &$out[(int) $r['user_id']][$place];
            // The house's own lot (Quarter::lotHouse): room 0 with home_house; room > 0 lots get their own address entry (#2071).
            if (self::placeParts($place) !== null && (!$lot0 || ((int) $r['home_house'] === 1 && !isset($at['street'])))) {
                $at = ['place' => $place, 'street' => (string) $r['street'], 'lot' => (int) $r['lot'], 'hidden' => (int) $r['show_name'] === 0];
            }
            unset($at);
        }
        return array_map(static fn (array $homes): array => array_values(array_filter($homes)), $out);
    }

    /**
     * Keys given and received by me to every home, newest first, with names (a key whose player has no character is
     * left out). A received one says where its home is (street, lot), or `hidden` where its owner hides their name.
     *
     * @return array{given: list<array>, received: list<array>}
     */
    public static function keyRows(Db $db, int $me): array
    {
        $given = [];
        $received = [];
        foreach (self::keyTables($db) as $keys) {
            $place = match ($keys) {
                $db->table(self::KEYS) => "'" . self::PLACE_HOUSE . "'",
                $db->table(self::APT_KEYS) => "'" . self::PLACE_APARTMENT . "'",
                default => 'place',
            };
            $given = [...$given, ...$db->rows("SELECT holder_id AS id, granted_at, {$place} AS place FROM {$keys} WHERE owner_id = ?", [$me])];
            $received = [...$received, ...$db->rows("SELECT owner_id AS id, granted_at, {$place} AS place FROM {$keys} WHERE holder_id = ?", [$me])];
        }
        $order = static fn (array $a, array $b): int => [(string) $b['granted_at'], (int) $b['id'], $a['place']] <=> [(string) $a['granted_at'], (int) $a['id'], $b['place']];
        usort($given, $order);
        usort($received, $order);
        $idsOf = static fn (array $list): array => array_values(array_unique(array_map(static fn (array $r): int => (int) $r['id'], $list)));
        $names = (new Characters($db))->namesOf([...$idsOf($given), ...$idsOf($received)]);
        $rows = static function (array $list) use ($names): array {
            $out = [];
            foreach ($list as $r) {
                $id = (int) $r['id'];
                if (isset($names[$id])) {
                    $out[] = ['id' => $id, 'name' => $names[$id], 'at' => SaveShape::time((string) $r['granted_at']), 'place' => $r['place']];
                }
            }
            return $out;
        };
        $homes = array_map(static fn (array $list): array => array_column($list, null, 'place'), self::addresses($db, $idsOf($received)));
        return ['given' => $rows($given), 'received' => array_map(static function (array $r) use ($homes): array {
            $at = $homes[$r['id']][$r['place']] ?? [];
            // Its address only where the owner shows their name (#1026: a hidden lot's street and number are its owner's).
            return $r + (($at['hidden'] ?? false) ? ['hidden' => true] : array_intersect_key($at, ['street' => 1, 'lot' => 1]));
        }, $rows($received))];
    }

    // —— Reading a save ——

    /**
     * A character's playerState from their multiplayer save, as objects (empty objects stay objects), or null.
     * #883: a restoration or Tower floor finished at their home that the save has not taken yet is on it
     * (HomeRestored), as it is in the location for everyone at once in Glitch.
     */
    public static function state(Db $db, int $id): ?object
    {
        $state = self::storedState($db, $id);
        // #883: with what the realtime server finished at this home and the save has not taken yet.
        return is_object($state) ? HomeRestored::apply($db, $id, $state) : null;
    }

    /**
     * The stored save's playerState as objects, as it is, or null: state() without #883's finished
     * restorations and Tower floors (HomeRestored, which also clears the rows the save has taken). For a
     * reader that needs neither and must not write, such as the Homes page's houses (HomesMap::claims).
     */
    public static function storedState(Db $db, int $id): ?object
    {
        $stored = $db->value('SELECT data FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [$id]);
        if (!is_string($stored) || $stored === '') {
            return null;
        }
        $save = json_decode($stored, false, 64);
        $raw = is_object($save) && is_object($save->entries ?? null) ? ($save->entries->playerState ?? null) : null;
        if (!is_string($raw)) {
            return null;
        }
        $state = json_decode($raw, false, 128);
        return is_object($state) ? $state : null;
    }

    /** One entry of a character's stored multiplayer save (each is JSON text), as objects, or null. */
    public static function savedEntry(Db $db, int $id, string $entry): ?object
    {
        $stored = $db->value('SELECT data FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [$id]);
        if (!is_string($stored) || $stored === '') {
            return null;
        }
        $save = json_decode($stored, false, 64);
        $raw = is_object($save) && is_object($save->entries ?? null) ? ($save->entries->{$entry} ?? null) : null;
        $value = is_string($raw) ? json_decode($raw, false, 64) : null;
        return is_object($value) ? $value : null;
    }

    /**
     * G1190: the stacks the owner keeps in their own save in the house (with its back yard) and on
     * the Tower's floors, for a visitor to see where they lie. In Glitch the house and Tower were
     * locations like the street (takeable.js 157-213): everything set down there lay in sight of
     * anyone inside. Since G1190 a plain drop there is shared through the realtime server
     * (drops.go); what stays in the save is what the owner set on furniture, which house_lock
     * locked to the owner (takeable.js 33-36, 179-198), and what was dropped before (kept, never
     * moved: the game shows it to visitors, locked to the owner). Only what is needed to draw one:
     * no bag contents, names or copy words (a visitor cannot open or read them).
     * place: "house" (x from the house's left end: the homes slice's houseX, which the game saves
     * the indoor stacks against), "house:1" / "house:2" (an upper floor, R5: its own x) or
     * "tower:<floor>" (the floor's own x), or "street" (the home street in front, its own x).
     *
     * @return list<array{id: string, place: string, c: string, n: int, x: int, y: int, on?: int}>
     */
    public static function stackRows(?object $dropped, ?object $homes): array
    {
        $streets = $dropped?->streets ?? null;
        if (!is_object($streets)) {
            return [];
        }
        $houseX = $homes !== null && is_numeric($homes->houseX ?? null) ? (int) round((float) $homes->houseX) : 0;
        // The home street's own (2026-12-30), where the gnomes there stand: its own x, as the visitor's game draws it.
        $places = ['RH_HOME_EXT' => ['street', 0], 'RH_HOME_INT' => ['house', $houseX]];
        // R5 (G1313): an upper floor of the house (homes-feature HOUSE_FLOOR_DROP_PREFIX), its own x.
        for ($f = 1; $f <= 2; $f++) {
            $places['RH_HOME_FLOOR_' . $f] = ['house:' . $f, 0];
        }
        for ($f = 0; $f <= 9; $f++) {
            $places['RH_HOME_TOWER_' . $f] = ['tower:' . $f, 0];
        }
        $out = [];
        foreach ($places as $key => [$place, $origin]) {
            $rows = $streets->{$key} ?? null;
            if (!is_array($rows)) {
                continue;
            }
            $n = 0;
            foreach ($rows as $row) {
                if ($n >= self::STACKS_MAX) {
                    break;
                }
                if (!is_object($row)) {
                    continue;
                }
                $id = is_scalar($row->id ?? null) ? (string) $row->id : '';
                $class = $row->classTsid ?? null;
                $count = $row->count ?? null;
                if (preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id) !== 1 || !is_string($class) || preg_match('/^[a-z0-9_]{1,64}$/', $class) !== 1
                    || !is_int($count) || $count < 1 || $count > 9999 || !is_numeric($row->x ?? null) || !is_numeric($row->y ?? null)) {
                    continue;
                }
                $one = ['id' => $id, 'place' => $place, 'c' => $class, 'n' => $count, 'x' => (int) round((float) $row->x) - $origin, 'y' => (int) round((float) $row->y)];
                if (is_int($row->on ?? null) && $row->on > 0) {
                    $one['on'] = $row->on;
                }
                if (is_int($row->rot ?? null) && $row->rot >= -90 && $row->rot <= 90 && $row->rot !== 0) {
                    $one['rot'] = $row->rot;
                }
                if (($row->flip ?? null) === true) {
                    $one['flip'] = true;
                }
                if (is_string($row->band ?? null) && in_array($row->band, ['bookshelf', 'chair', 'front'], true)) {
                    $one['band'] = $row->band;
                }
                if (($row->float ?? null) === true) {
                    $one['float'] = true;
                }
                // A Book the owner set down shows its cover and opens for a visitor (Austin 2026-12-12: a Book
                // goes everywhere a normal item goes): its key, as a Book travels (CopyTags `book`), whose
                // words the visitor reads from Books. Other classes' words stay the owner's. ('book' is CopyTags::BOOK.)
                if ($class === 'book' && $count === 1 && is_array($row->tags ?? null) && isset($row->tags[0])) {
                    $t = CopyTags::json(Economy::shared(), $class, 1, json_decode((string) json_encode($row->tags[0]), true));
                    if ($t !== null) {
                        $one['t'] = CopyTags::decode($t);
                    }
                }
                $out[] = $one;
                $n++;
            }
        }
        return $out;
    }

    private static function feature(?object $state, string $id): ?object
    {
        $features = $state?->systems?->features ?? null;
        $slice = is_object($features) ? ($features->{$id} ?? null) : null;
        return is_object($slice) ? $slice : null;
    }

    /** The home is made (js/homes.js: systems.home.owned). */
    public static function hasHome(?object $state): bool
    {
        return ($state?->systems?->home?->owned ?? false) === true;
    }

    /** systems.home.style, one of the three. */
    public static function homeStyle(?object $state, int $room = 0): string
    {
        if ($room > 0) {
            $slice = self::savedRoom(self::feature($state, 'homes'), self::PLACE_LOT, $room);
            $style = $slice?->style ?? null;
            if (in_array($style, ['meadow', 'firebog', 'uralia'], true)) {
                return $style;
            }
        }
        $style = $state?->systems?->home?->style ?? 'meadow';
        return in_array($style, ['meadow', 'firebog', 'uralia'], true) ? $style : 'meadow';
    }

    /**
     * G796: systems.home.house (or homes.lotRooms.<room>.house for extra Quarter lots, #2071), the furniture_chassis
     * as the owner customized it ({ chassis, config: { part: choice }, facingRight }), checked for shape only: the game
     * normalizes it against its own art (js/home-house.js normalizeHouse). Null when the save has none.
     *
     * @return array{chassis: string, config: object, facingRight: bool}|null
     */
    public static function homeHouse(?object $state, int $room = 0): ?array
    {
        $house = $room > 0
            ? (self::savedRoom(self::feature($state, 'homes'), self::PLACE_LOT, $room)?->house ?? null)
            : ($state?->systems?->home?->house ?? null);
        if (!is_object($house) || !is_string($house->chassis ?? null) || preg_match('/^[a-z]{1,24}$/', $house->chassis) !== 1) {
            return null;
        }
        $config = [];
        foreach (is_object($house->config ?? null) ? get_object_vars($house->config) : [] as $part => $choice) {
            if (count($config) >= 16) {
                break;
            }
            if (is_string($part) && preg_match('/^[a-z]{1,24}$/', $part) === 1 && is_int($choice) && $choice >= 1 && $choice <= 64) {
                $config[$part] = $choice;
            }
        }
        return ['chassis' => $house->chassis, 'config' => (object) $config, 'facingRight' => ($house->facingRight ?? false) === true];
    }

    /**
     * #2122: Tier 5 Architect of Ur Quarter exterior kept on systems.home.lotHouse ({ lab: true, picked: true, sprite }).
     * Verified against the Quarter house sprite list and the owner's current Lab tier (>= 5). Returns null otherwise.
     *
     * @return array{lab: true, sprite: string}|null
     */
    public static function labLotHouse(Seams $minn, int $owner, ?object $state): ?array
    {
        if ($owner <= 0) {
            return null;
        }
        $lotHouse = $state?->systems?->home?->lotHouse ?? null;
        if (!is_object($lotHouse) || ($lotHouse->lab ?? false) !== true || ($lotHouse->picked ?? false) !== true) {
            return null;
        }
        $sprite = $lotHouse->sprite ?? null;
        if (!is_string($sprite) || preg_match('/^door_asset_(?:alakol_[1-5]|house_(?:large|medium|small)_0[1-5])$/', $sprite) !== 1) {
            return null;
        }
        if ((TesterLab::access($minn->db, $owner)['tier'] ?? 0) < 5) {
            return null;
        }
        return ['lab' => true, 'sprite' => $sprite];
    }

    /** Still on Gentle Island (the newxp feature 'active': has_done_intro unset, leave_gentle_island todo). */
    public static function inTutorial(?object $state): bool
    {
        return (self::feature($state, 'newxp')?->status ?? '') === 'active';
    }

    /**
     * The tutorial was played to its end: newxp status 'done' (the game's js/newxp.js). It is also what
     * finishing Back to Gentle Island leaves (features/newxp-feature.js finishTutorial, replayDone).
     * 'off' counts as finished too (Austin 2026-11-28): a character made before the tutorial existed
     * keeps that status and never had one to play. 'skipped', 'paused' (left partway) and 'active'
     * (in it, a replay included) are not.
     */
    public static function finishedTutorial(?object $state): bool
    {
        return in_array(self::feature($state, 'newxp')?->status ?? '', ['done', 'off'], true);
    }

    public static function level(?object $state): int
    {
        $level = $state?->player?->level ?? 1;
        return is_numeric($level) ? max(1, min(999, (int) $level)) : 1;
    }

    /** visiting_can_opt_in 1-37: level 4, a home, 3 cultivated items, an unboxed Butler. */
    public static function canOptIn(?object $state): array
    {
        if (self::level($state) < self::OPT_IN_LEVEL) {
            return ['ok' => false, 'error' => 'low_level', 'reason' => self::TEXT_LOW_LEVEL];
        }
        if (!self::hasHome($state)) {
            return ['ok' => false, 'error' => 'no_home', 'reason' => self::TEXT_NO_HOME];
        }
        $items = self::feature($state, 'homes')?->cult?->items ?? [];
        $jobs = is_array($items) ? count($items) : 0;
        if ($jobs < self::OPT_IN_CULTIVATIONS) {
            return ['ok' => false, 'error' => 'no_cultivation', 'reason' => self::TEXT_NO_CULTIVATION, 'jobs' => $jobs];
        }
        if ((self::feature($state, 'butler')?->owned ?? false) !== true) {
            return ['ok' => false, 'error' => 'no_butler', 'reason' => self::TEXT_NO_BUTLER];
        }
        return ['ok' => true];
    }

    /**
     * The owner's Butler as a visitor sees it (G328 slice 2: bag_butler.js
     * stands at its post on the home street): whether it is there, its name,
     * its eight parts (the customizer's, js/butler.js normalizeButlerParts
     * checks them), its post relative to the house, the line its owner left
     * for visitors (leave info), word-filtered, and (#1373) whether its
     * package or message capacity is full (ButlerParcels::room). Not what it holds.
     *
     * @param list<array{id: string, item: bool, text: bool}> $waiting untaken rows in groddle_butler_parcels
     * @return array{owned: bool, name?: string, parts?: object, post?: int|null, info?: string, packagesFull?: bool, messagesFull?: bool}
     */
    public static function butlerView(?object $state, array $waiting = []): array
    {
        $b = self::feature($state, 'butler');
        if ($b === null || ($b->owned ?? false) !== true) {
            return ['owned' => false];
        }
        $name = is_string($b->name ?? null) ? WordFilter::text(mb_substr(trim(WordFilter::untag($b->name)), 0, 19)) : ''; // the remake's own word filter
        $parts = (object) [];
        foreach (is_object($b->parts ?? null) ? get_object_vars($b->parts) : [] as $k => $v) {
            if (is_string($k) && preg_match('/^[a-zA-Z]{1,16}$/', $k) === 1 && is_string($v) && preg_match('/^[a-z0-9_]{1,32}$/', $v) === 1) {
                $parts->{$k} = $v;
            }
        }
        $post = is_numeric($b->post ?? null) ? (int) round((float) $b->post) : null;
        // leave info (bag_butler.js verbs.record_info; 141 characters, 3419): what a visitor reads under "tell me about...".
        $info = is_string($b->info ?? null) ? WordFilter::text(mb_substr(trim((string) preg_replace('/\s+/', ' ', WordFilter::untag($b->info))), 0, 141)) : '';
        return [
            'owned' => true,
            'name' => $name,
            'parts' => $parts,
            'post' => $post,
            'info' => $info,
            'packagesFull' => ButlerParcels::room($b, $waiting, true, false) !== null,
            'messagesFull' => ButlerParcels::room($b, $waiting, false, true) !== null,
        ];
    }

    /**
     * The owner's Garden Gnomes as a visitor sees them: in the original a
     * gnome set down was an item in the location, so everyone there saw it,
     * anyone who bumped it made it hop and say one of the phrases its owner
     * taught it, chat-filtered, to the whole location (items/npc_garden_gnome.js
     * idle0_onMsg 452-484, talk_onRun 611-619), and only its owner could
     * teach it, flip it or pick it up (232-243, 303-312, 354-364). From the
     * owner's save (the garden-gnome feature's `placed`): where each stands
     * (the home street, any floor of the house, R5, a Tower floor, an estate's
     * rooms, I1397, which forVisitor leaves to who may be in them: the rooms a
     * visitor can reach), which way it faces and its phrases through the
     * remake's own word filter. A gnome in the house says its phrases to
     * whoever may be inside (`$key`: the owner, a key-holder, or someone let
     * in, G1018); forVisitor leaves it out for anyone else.
     *
     * @return list<array{id: string, place: string, x: int, y: int, facingLeft: bool, phrases: list<string>}>
     */
    public static function gnomeRows(?object $state, bool $key): array
    {
        $placed = self::feature($state, 'garden-gnome')?->placed ?? [];
        $out = [];
        foreach (is_array($placed) ? $placed : [] as $g) {
            if (count($out) >= self::GNOMES_MAX) {
                break;
            }
            if (!is_object($g) || !is_string($g->id ?? null) || !is_string($g->place ?? null) || !is_numeric($g->x ?? null) || !is_numeric($g->y ?? null)) {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9_-]{1,40}$/', $g->id) !== 1 || (preg_match('/^(street|tower:[0-9])$/', $g->place) !== 1 && !self::isHousePlace($g->place) && self::estateRoom($g->place) === 0)) {
                continue;
            }
            $phrases = [];
            foreach (!self::isHousePlace($g->place) || $key ? (is_array($g->phrases ?? null) ? $g->phrases : []) : [] as $p) {
                if (count($phrases) >= self::GNOME_PHRASES) {
                    break;
                }
                $text = is_string($p) ? WordFilter::text(mb_substr(trim((string) preg_replace('/\s+/', ' ', WordFilter::untag($p))), 0, self::GNOME_PHRASE_MAX)) : '';
                if ($text !== '') {
                    $phrases[] = $text;
                }
            }
            $out[] = [
                'id' => $g->id,
                'place' => $g->place,
                'x' => (int) round(max(-1000000.0, min(1000000.0, (float) $g->x))),
                'y' => (int) round(max(-1000000.0, min(1000000.0, (float) $g->y))),
                'facingLeft' => ($g->facingLeft ?? true) !== false,
                'phrases' => $phrases,
            ];
        }
        return $out;
    }

    /**
     * #697 (G1302): the Giant Icons the owner placed in their home, as a visitor sees them. A home
     * is a POL (locations/inc_pols.js 731), so an Icon set down there stood in the location for
     * anyone in it, only its owner could pick it up (items/include/icon.js canPickup 1-12), and
     * whoever was there could ruminate, revere and reflect on it (52, 118, 183) and be bestowed
     * upon (doPlayerResponse). From the owner's save (the giant-icons feature's `placed`, kept under
     * home:<place> at its world x): where each stands (the home street, any floor of the house, R5,
     * a Tower floor: the rooms a visitor can reach), whose Giant, the actions it has left and its
     * last tither (a player's id, or null), as the save has them: HomeIcons keeps them from the
     * first use that came through the site (HomeIcons::overlay). forVisitor leaves out the house's
     * for anyone who may not enter (G1018).
     *
     * `in` (#1881, ours): the Giant's Wall Crest the owner put it in, its furniture id; that crest answers for it.
     *
     * @return list<array{id: string, giant: string, place: string, x: int, y: int, actions: int, tither: ?int, in?: int}>
     */
    public static function iconRows(?object $state, int $max = self::ICONS_MAX): array
    {
        $placed = self::feature($state, 'giant-icons')?->placed ?? null;
        $out = [];
        foreach (is_object($placed) ? get_object_vars($placed) : [] as $key => $rows) {
            if (preg_match('/^home:(street|house|house:[12]|tower:[0-9])$/', (string) $key, $m) !== 1 || !is_array($rows)) {
                continue;
            }
            foreach ($rows as $r) {
                if (count($out) >= $max) {
                    break 2;
                }
                if (!is_object($r) || !is_string($r->id ?? null) || preg_match('/^icon[0-9]{1,9}$/', $r->id) !== 1 || !in_array($r->giant ?? null, self::ICON_GIANTS, true) || !is_numeric($r->x ?? null) || !is_numeric($r->y ?? null)) {
                    continue;
                }
                $out[] = [
                    'id' => $r->id,
                    'giant' => $r->giant,
                    'place' => $m[1],
                    'x' => (int) round(max(-1000000.0, min(1000000.0, (float) $r->x))),
                    'y' => (int) round(max(-1000000.0, min(1000000.0, (float) $r->y))),
                    'actions' => is_numeric($r->actions ?? null) ? max(0, min(10000, (int) $r->actions)) : 0,
                    'tither' => is_int($r->tither ?? null) && $r->tither > 0 ? $r->tither : null,
                ] + (is_int($r->in ?? null) && $r->in > 0 ? ['in' => $r->in] : []) + (($r->float ?? false) === true ? ['float' => true] : []) + (($r->flip ?? false) === true ? ['flip' => true] : []);
            }
        }
        return $out;
    }

    /**
     * What a visitor sees of the homes feature's slice: the house's decor,
     * the street's and back yard's cultivations and their styles, and where
     * the house stands. Not the Magic Rock's flags or the house visit counts.
     * MPVISIT: the Tower too, as it stands (the home-tower slice's look and
     * floors, without its project, secrets or visit counts) and each floor's
     * furniture, since the source's Tower is a public home location anyone
     * the owner has not blocked may enter and ride to every floor
     * (locations/tower.js:2-22, 584-620; inc_pols.js:452-458).
     */
    /** A copy of a floor's decor with no cabinet's slots in it (the rows' `contents`). */
    public static function withoutCabinets(object $decor): object
    {
        if (!is_array($decor->placed ?? null)) {
            return $decor;
        }
        $copy = clone $decor;
        $copy->placed = array_map(static function (mixed $row): mixed {
            if (!is_object($row)) {
                return $row;
            }
            $r = $row;
            if (property_exists($row, 'contents')) {
                $r = clone $row;
                unset($r->contents);
            }
            // I845: words on a shop box are the ones the site keeps and checks (BoxSlips), never a save's own.
            if (property_exists($row, 'slip')) {
                $r = $r === $row ? clone $row : $r;
                unset($r->slip);
            }
            // #1055: a box's copies' own words (a Cubimal's name, a note's words) as a visitor is shown
            // them (LedgerBoxes::shownWords: cleaned, a note's title only, a Plop's seeds not at all).
            if (is_object($r->display ?? null) && is_array($r->display->tags ?? null)) {
                $r = $r === $row ? clone $row : $r;
                $r->display = clone $r->display;
                $class = (string) ($r->display->classTsid ?? '');
                $economy = Economy::shared();
                $shown = array_map(static fn ($t) => LedgerBoxes::shownWords($economy, $class, $t), json_decode((string) json_encode(array_values($r->display->tags)), true));
                if (array_filter($shown, static fn ($t) => $t !== null) === []) {
                    unset($r->display->tags);
                } else {
                    $r->display->tags = json_decode((string) json_encode($shown), false);
                }
            }
            return $r;
        }, $decor->placed);
        return $copy;
    }

    /**
     * $furniture false leaves the house's and the Tower's furniture out (the yard and machine
     * answers read only the cultivations), so no number of pieces can empty those.
     */
    public static function homesSlice(?object $state, bool $furniture = true): ?object
    {
        $homes = self::feature($state, 'homes');
        if ($homes === null) {
            return (object) [];
        }
        $out = (object) [];
        foreach ($furniture ? ['decor', 'cult', 'backYard'] : ['cult', 'backYard'] as $key) {
            if (is_object($homes->{$key} ?? null)) {
                $out->{$key} = $homes->{$key};
            }
        }
        // Ticket 51: what a cabinet holds is for its owner and their key-holders (LedgerBoxes, the cabinets route).
        if (is_object($out->decor ?? null)) {
            $out->decor = self::withoutCabinets($out->decor);
        }
        // R5 (G1313): the upper floors (homes-feature floors: each floor's decor and the Doors joining
        // them), as the ground floor; not the floor the owner stands on or the Door being built.
        $floors = $homes->floors ?? null;
        if ($furniture && is_object($floors) && is_array($floors->upper ?? null) && $floors->upper !== []) {
            $out->floors = (object) [
                'upper' => array_map(static fn (mixed $d): mixed => is_object($d) ? self::withoutCabinets($d) : $d, array_slice($floors->upper, 0, 2)),
                'links' => is_array($floors->links ?? null) ? array_slice($floors->links, 0, 2) : [],
            ];
        }
        // The owner's apartment (the game's js/apartment.js, homes-feature `apartment`): a room of the
        // house's for who may enter (forVisitor), as Glitch's apartment let in a key-holder or one let
        // in after a knock (inc_pols.js pols_canEnter 461-532).
        if ($furniture && is_object($homes->apartment ?? null)) {
            $out->apartment = self::withoutCabinets($homes->apartment);
            if (property_exists($out->apartment, 'bogFixtures')) {
                $out->apartment = ApartmentFixtures::cleanRoom($out->apartment);
            }
        }
        // The owner's treehouse (the game's js/treehouse.js, homes-feature `treehouse`; ours): a room of the
        // house's as the apartment is, for who may enter it (forVisitor: the house's keys or its own let-in).
        if ($furniture && is_object($homes->treehouse ?? null)) {
            $out->treehouse = clone self::withoutCabinets($homes->treehouse);
            self::livePlots($out->treehouse, 0, $state);
        }
        foreach (['streetStyle', 'yardStyle'] as $key) {
            $value = $homes->{$key} ?? null;
            if (is_string($value) && preg_match('/^[a-z0-9_]{1,64}$/', $value) === 1) {
                $out->{$key} = $value;
            }
        }
        $tower = self::feature($state, 'home-tower');
        if (($tower->built ?? false) === true) {
            $look = (object) [];
            foreach (['built', 'floors', 'expanding', 'style', 'config', 'facingRight', 'name', 'floorLabels'] as $key) {
                if (isset($tower->{$key})) {
                    $look->{$key} = $tower->{$key};
                }
            }
            // The names the owner gave the Tower and its floors, through the remake's own word filter.
            if (is_string($look->name ?? null)) {
                $look->name = WordFilter::text($look->name);
            }
            if (is_object($look->floorLabels ?? null) || is_array($look->floorLabels ?? null)) {
                $labels = $look->floorLabels;
                foreach ($labels as $k => $v) {
                    if (is_string($v)) {
                        is_array($labels) ? $labels[$k] = WordFilter::text($v) : $labels->{$k} = WordFilter::text($v);
                    }
                }
                $look->floorLabels = $labels;
            }
            $out->tower = $look;
            if ($furniture && is_array($homes->towerDecor ?? null)) {
                $out->towerDecor = array_map(static fn (mixed $d): mixed => is_object($d) ? self::withoutCabinets($d) : $d, $homes->towerDecor);
            }
        }
        $json = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($json) && strlen($json) > self::HOME_BUDGET && isset($out->towerDecor)) {
            // The Tower's floors are the first to go: the street and house still show.
            unset($out->towerDecor);
            $json = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if (!is_string($json) || strlen($json) > self::HOME_BUDGET) {
            return null;
        }
        // #1746: the further apartments and treehouses, each a room as the first is, measured apart from the home above
        // so that a room a visitor may not enter never changes what they are told of the rest (forVisitor keeps those
        // they may). Each has the home's budget to itself (own-a-model-home: they shared one, and a big second apartment
        // hid the next home); a room past it is left out, as the Tower's floors are. All of them together: onlyRooms.
        foreach ($furniture ? HomeKinds::savedRooms() : [] as $kind => $key) {
            $rooms = (object) [];
            for ($n = 1; $n <= HomeKinds::roomMax() && is_object($homes->{$key} ?? null); $n++) {
                $room = self::savedRoom($homes, $kind, $n);
                $room = $room === null ? null : self::visitRoom($room, $kind, $n, $state);
                if ($room !== null && self::bytes($room) <= self::HOME_BUDGET) {
                    $rooms->{(string) $n} = $room;
                }
            }
            if ((array) $rooms !== []) {
                $out->{$key} = $rooms;
            }
        }
        return $out;
    }

    /** PURE: how much a room is as JSON, for the budgets; more than any of them when it can't be written. */
    private static function bytes(object $room): int
    {
        $json = json_encode($room, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($json) ? strlen($json) : PHP_INT_MAX;
    }

    /** A further home as a visitor is given it, as the first is above: no cabinet's slots, an apartment's fixtures cleaned, a treehouse's and a model home's Patches as they stand now. */
    private static function visitRoom(object $saved, string $kind, int $n, ?object $state): object
    {
        $room = clone self::withoutCabinets($saved);
        if ($kind === self::PLACE_APARTMENT) {
            return property_exists($room, 'bogFixtures') ? ApartmentFixtures::cleanRoom($room) : $room;
        }
        self::livePlots($room, $n, $state, $kind);
        return $room;
    }

    /**
     * PURE (W148): a visit's homes with each apartment's Patches as they stand now (livePlots), for the apartments given.
     *
     * @param array<int, bool> $bog room number => whether it is a Bottletree apartment
     */
    public static function liveApartments(object $homes, ?object $state, array $bog): object
    {
        $homes = clone $homes;
        foreach ($bog as $n => $isBog) {
            $room = $n === 0 ? ($homes->apartment ?? null) : ($homes->apartmentRooms->{(string) $n} ?? null);
            if (!is_object($room)) {
                continue;
            }
            $room = clone $room;
            self::livePlots($room, $n, $state, self::PLACE_APARTMENT, $isBog);
            if ($n === 0) {
                $homes->apartment = $room;
            } else {
                $homes->apartmentRooms = clone $homes->apartmentRooms;
                $homes->apartmentRooms->{(string) $n} = $room;
            }
        }
        return $homes;
    }

    /**
     * Lane treeyard: a treehouse's yard's Patches as they stand now (HomeYard::treeYardPlots), so a visitor sees what grows there.
     * #1820: `yardLive` says they take a visitor's verbs (HomeYard::placeAnimalsView `trees`), so the game draws those instead.
     */
    private static function livePlots(object $room, int $n, ?object $state, string $kind = self::PLACE_TREEHOUSE, bool $bog = false): void
    {
        unset($room->yardLive);
        $hasYard = $kind === self::PLACE_APARTMENT || is_object($room->yard ?? null);
        $plots = $hasYard ? HomeYard::treeYardPlots($state, (int) floor(microtime(true) * 1000), $n, $kind, $bog) : [];
        if ($plots !== []) {
            $room->plots = (object) $plots;
            $room->yardLive = true;
        } else {
            unset($room->plots);
            if ($hasYard && HomeYard::hasRoomStock($state, $n, $kind, $bog)) {
                $room->yardLive = true;
            }
        }
    }
}
