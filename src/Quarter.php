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

// The table of kinds comes with this file, however it is loaded.
require_once __DIR__ . '/HomeKinds.php';

/**
 * The Quarter's house lots (register G1186, Austin 2026-11-23): a shared block street whose lots
 * players claim, each lot showing its owner's house and leading to their home street (the game's
 * js/quarter.js and features/quarter-feature.js). In Glitch a quarter's houses were bought through
 * the familiar (GameServerJS locations/inc_pols.js pols_canBuy 15-63: not one with an owner,
 * "owned"; not a second, "has_other"; players/inc_houses.js houses_familiar_no_owner 318-361).
 * A lot costs currants as Glitch's did (Austin 2026-11-30, research/plans/housing-prices-2026-11-30.md:
 * "Glitch's own prices"): pols_canBuy 38-43 (no_money) and pols_buyHouse 65-95 (stats_try_remove_currants,
 * "Not enough currants!"), the price being the block's in the game's street JSON (`quarter.price`,
 * inc_data_pols_prod.js: a Groddle quarter lot 4,000, Apartment 1 1,500), read here, never taken from
 * the request. Selling it back pays 80% of what was paid (pols_sellHouse 126-158, factor 0.8), and
 * giving it up puts it back on sale. Lots claimed while they were free keep paid 0, so giving one up
 * brings nothing back (the ruling: current holders keep their lots free).
 *
 * One of each kind (Austin 2026-11-30): a player may hold one Quarter lot and one apartment at once,
 * where Glitch allowed one location in all (pols_canBuy has_other, 31-36). A row's `kind` is
 * "apartment" when its block's street JSON says `quarter.style` "apartment" (a tower floor),
 * "treehouse" when it says "treehouse" (a Doon Way Treehouses block, Austin 2026-12-06: one Quarter lot,
 * one apartment and one treehouse at once; ours, Glitch's treehouses were sold as houses), else
 * "lot" (kindOf). The table's unique key is (user_id, kind); tables declared in minn.json only ever
 * gain columns and keys, so migrate() backfills the kinds of the rows from before and drops the old
 * one-per-player key, once (option groddle_quarter_kinds), before any route reads the table. Treehouses
 * came after that backfill, so every treehouse row is written with its kind and migrate() never looks for one.
 * Every treehouse lot nobody holds is for sale (Austin 2026-12-07: no daily limit; the realtime server's
 * listing, treehouse_listing.go); the site keeps who holds which and what they paid, as for the other two kinds.
 *
 * The realtime server (groddle-afternoon-server quarter.go) decides who asked first and tells the
 * block; this keeps the claims (table groddle_quarter_lots: its primary key is the street and the
 * lot, so a lot has one owner, and (user_id, kind) is unique, so a player has one Quarter lot across
 * every block of every quarter, one apartment across every floor and one treehouse across every
 * treehouse block, however claims race; lot
 * numbers are "<x><y>##", so no two blocks of one quarter
 * share one, but two quarters do: Marylpole Mount Quarter and Mien Evoke Quarter both have an 1105,
 * told apart by the street):
 *
 *   POST groddle/v1/ledger/quarter/lots     (the realtime server, signed: ServiceCall) {}
 *        200 {"lots":[Row]}: every claimed lot, for a server that has just started
 *   POST groddle/v1/ledger/quarter/claim    (signed) {"op":"quarter-<16 hex>","id":7,"street":"GQR…","lot":1105}
 *        200 {"status":"settled","lot":1105,"currants":4000,"room":0,"lots":[Row]} (`room`: the room it was given, #1746)
 *        | 409 {"status":"refused","why":"lot|taken|have|currants|no_home|newxp","text":"…","lots":[Row]}
 *   POST groddle/v1/ledger/quarter/release  (signed) {"op":"quarter-…","id":7,"street"?:"GQR…","lot"?:1105,"kind"?:"lot"|"apartment"|"treehouse"|"model"}
 *        the holding of the kind named, or of the street's kind (the server sends the street and
 *        lot it gives up), or the only one held; several held and none named: refused "which".
 *        200 {"status":"settled","street":"GQR…","lot":1105,"currants":3200,"room":0,"lots":[Row]} (`room`: the one it frees; not said again to a repeated op) | 409 {"status":"refused","why":"none|which","text":"…","lots":[Row]}
 *
 *   POST groddle/v1/ledger/quarter/move     (signed) {"op":"quarter-…","id":7,"street":"GQR…","lot":1115,"fromStreet":"GQR…","fromLot":1105}
 *        Moving house (Austin 2026-12-21): the caller's home at fromStreet/fromLot becomes the free lot named, in one
 *        step. It is a sale and a purchase at once (the new home's price and MOVING_FEE, less 80% of what the old one cost), but the
 *        player is never without a home of the kind, so nothing in it is packed: the row itself changes address and
 *        keeps its sign, name, house style and treehouse style, and the keys and door setting stay. Only between
 *        homes of one kind and one shape (shapeOf), so the furniture still fits.
 *        200 {"status":"settled","street","lot","fromStreet","fromLot","currants":300,"lots":[Row]} (`currants` what the
 *        move cost, below 0 when it brought some back) | 409 {"status":"refused","why":"lot|closed|taken|none|shape|currants|no_home|newxp","text":"…","lots":[Row]}
 *
 *   Row: {"street","lot","owner":7,"name":"Ada","at":1764979200,"room":0}. `room`: which of its owner's apartments
 *   (or treehouses) it is (every home its own room, #1746: roomFor). `at`: when the lot was claimed, unix
 *   seconds (UTC), so the realtime server's treehouse listing can name the lots sold today. `currants`: what this op took out of the
 *   character's ledger (a claim: the price) or put back (a release: floor(paid * 0.8)), recorded once
 *   per op as a settled trade with nobody (LedgerProject::settle: groddle_trades, b_id 0, in the same
 *   transaction as the lot's row), so the game applies it once through its trade slice
 *   (ledgerReceipt) and a save that never did gets it at its next load (Ledger::catchUp). Every op
 *   is kept (groddle_quarter_ops), so asking again with the same op answers as the first time
 *   (the server asks twice after a lost answer); a claim of the lot you already hold under another
 *   op answers settled with currants 0.
 *
 *   GET  groddle/v1/quarter/{street}        (signed in) the block's claimed lots with each owner's
 *        house as they keep it on their home street (G796, Neighbours::homeHouse) and its style,
 *        whether that house style is the lot's own house (homeHouse: home_house, Austin 2026-12-05,
 *        one house style on the home street and the lot alike), the name sign its owner chose (#807),
 *        and the lot the caller holds on any block (null for none) with what they paid for it, so the
 *        game can say "one lot each" before it asks and what selling it back brings:
 *        {"street","lots":[{"lot","owner":{"id","name","staff"?},"house","style","homeHouse","showName","name"}],"mine":{"street","lot","paid","homeHouse"?}|null,
 *         "held":{"lot":…|null,"apartment":…|null,"treehouse":…|null},"signKinds":["lot","apartment"]}
 *        (`mine` is the caller's home of the block's kind; `held` every kind's, as `mine` is, `model` only while one is held)
 *        (owner.staff true: an administrator's house that says Staff, StaffPlaque; a hidden name keeps it)
 *        (owner.hidden true: the owner hides their name here from the caller; `name` is null and `id` the lot's
 *        stand-in number, standIn, which GET homes/{id} takes and finds the owner by, still unnamed)
 *        (signKinds, #854: the kinds whose own sign POST quarter/look keeps; an apartment's name plaque; a treehouse's owner name, 2026-12-06)
 *        (treeStyle, lane treestyle 2026-12-07: on a treehouse block's lots and `held.treehouse`, the style its owner
 *        picked, gf01..gf06; absent for the lot's own)
 *
 *   POST groddle/v1/quarter/look            (signed in) #807 (Austin 2026-11-29: "Also should give ability
 *        to list the player's name, name a sign or something."): whether the caller's name shows on
 *        their lot's sign (shown by default), its short name ('' for none) and whether their house
 *        style is the lot's own house (Customize your house), any of the three:
 *        {"showName"?,"name"?,"homeHouse"?}
 *        200 {"status":"saved","street","lot","showName","name","homeHouse"} | 422 groddle_invalid (a name
 *        the word filter or the rules refuse, as a character's: fields.name) | 409 groddle_quarter_none
 *        (no lot) | 403 groddle_suspended. #854: with "kind":"apartment" the caller's apartment's own
 *        name plaque on its door, showName only ({"kind":"apartment","showName":false}; the answer
 *        carries the kind). Austin 2026-12-06: with "kind":"treehouse" whether the caller's name shows
 *        for their treehouse (its block, the Homes page), showName only ({"kind":"treehouse","showName":false}),
 *        apart from the house's and the apartment's; and (lane treestyle, 2026-12-07) its style, {"kind":"treehouse",
 *        "treeStyle":"gf04"} ('' the lot's own; any other word refused; only a treehouse takes one), answered as
 *        "treeStyle". Kept in the lot's row (show_name, lot_name, home_house, tree_style), so giving
 *        the lot up clears them. The game's js/quarter-lot-look.js checks the same rules first, and
 *        tells the block with an emote word so the other players there read the block again.
 *        House style (Austin 2026-12-05: "It shouldn't be possible to display one thing for the quarter
 *        but another on your street"): a player has one house style, drawn on their home street and on
 *        their lot alike; home_house 1 makes it the lot's own house (0 on a new claim: the owner's
 *        Glitch house), shown to visitors of either through lotHouse and the block's `homeHouse`. The
 *        old per-lot look (#807's "own"/"plain", the look column) is gone: a "look" sent is ignored.
 *
 * Every home its own room (#1746, #1747, Austin 2026-12-23): each apartment a player holds is a room of its own, and
 * each treehouse, told apart by the row's `room` (0 to 99, one of its own among that player's homes of the kind; a
 * Quarter lot's is always 0: every lot leads to the one house). Room 0 is the one there was before. A claim takes the
 * smallest number free (roomFor), moving house keeps it and giving the home up frees it, with its door setting.
 * migrateRooms() numbers the homes held before, in the order they were bought. A block's lots, `mine`, `held` and the
 * home street's apartment say `room` only when it is not 0.
 *
 * Model homes (own-a-model-home, ours, Austin 2026-12-26): a block whose street JSON says `quarter.kind` "model" sells
 * homes of kind "model". One takes the Quarter lot's slot (HomeKinds::slotOf: hold one of the two, or have a deed's
 * extra slot), is a room of its own from 1 ("model:1"), brings half of what was paid back (HomeKinds::sellBack, 80% for
 * the others), shows the lot's own house and never its owner's, and does not move house. Eleven homes at 200,000 and
 * 120,000 are why a price that is missing, not whole or over PRICE_MAX refuses the claim (it once read as 0), and why a
 * block of a kind this site does not know sells nothing.
 * One held by a deleted character goes back on sale when that character's name is free again (30 days, Logins::NAME_HOLD),
 * half of what was paid into that character's purse, once (putBack). Nothing runs by itself here, so it is done when a
 * model block is read, when a home on it is claimed and when the realtime server asks for the table. A character brought
 * back before then keeps the home. Only this kind.
 *
 * A block's lots are the game's own street JSON (assets/streets/<tsid>.json `quarter.lots`): every
 * block (1100, 1200, ...) of every quarter is one street there, and nothing here names one, so a
 * new block or quarter needs no change on the site. HomeStreet sends the owner's lot (lotFor) for the home street's quarter arm.
 */
final readonly class Quarter
{
    public const TABLE = 'groddle_quarter_lots';
    /** Where the stand-in numbers of hidden lots begin (standIn). */
    public const STAND_IN = 100_000_000_000_000;
    /** Every settled claim and release by its op, so asking again answers the same (minn.json). */
    public const OPS = 'groddle_quarter_ops';
    /** Server-authoritative extra abode slot deeds unlocked per player (I502). */
    public const UNLOCKS = 'groddle_abode_unlocks';

    /** What moving house costs on top of the homes' own prices (ours, Austin 2026-12-22; the game's js/home-move.js MOVING_FEE is the same). */
    public const MOVING_FEE = 1000;

    /** pols_sellHouse 126-158: selling a house back paid Math.floor(cost * 0.8) (4/5, exactly). */
    public const SELL_BACK_NUM = 4;
    public const SELL_BACK_DEN = 5;
    /** The most a lot may cost (inc_data_pols_prod.js's dearest house is 50,000; a model home is four times that, ours). Anything over it sells nothing (priceOf). */
    public const PRICE_MAX = 250000;

    public const LOTS = '/groddle/v1/ledger/quarter/lots';
    public const CLAIM = '/groddle/v1/ledger/quarter/claim';
    public const RELEASE = '/groddle/v1/ledger/quarter/release';
    public const MOVE = '/groddle/v1/ledger/quarter/move';
    public const UNLOCK_ROUTE = '/groddle/v1/quarter/unlock';

    /**
     * Hard-earned extra abode slot deeds (I502, Austin Option A):
     * Base slots stay 1 Quarter lot + 1 apartment + 1 treehouse.
     * - Tier 1 (abode_deed_1): +1 additional abode of ANY kind (quest real_estate_deed_1 + level 25+ + 25,000 currants).
     * - Tier 2 (abode_deed_2): +2 additional abodes of ANY kind (Tier 1 + quest real_estate_deed_2 + level 35+ + 75,000 currants).
     * Total up to +3 bonus slots = 6 total abodes.
     */
    public const UNLOCK_TIERS = [
        1 => [
            'id' => 'abode_deed_1',
            'tier' => 1,
            'slots' => 1,
            'price' => 25000,
            'quest' => 'real_estate_deed_1',
            'title' => 'A Second Key',
            'minLevel' => 25,
            'requiresTier' => 0,
        ],
        2 => [
            'id' => 'abode_deed_2',
            'tier' => 2,
            'slots' => 2,
            'price' => 75000,
            'quest' => 'real_estate_deed_2',
            'title' => 'Master of Many Doors',
            'minLevel' => 35,
            'requiresTier' => 1,
        ],
    ];

    public const TEXT_UNLOCK_ALREADY = 'You have already unlocked this extra abode deed.';
    public const TEXT_UNLOCK_PREREQ = 'You must unlock the first extra abode deed (A Second Key) before this one.';
    public const TEXT_UNLOCK_QUEST_1 = 'Complete the "A Second Key" quest before purchasing this deed.';
    public const TEXT_UNLOCK_QUEST_2 = 'Complete the "Master of Many Doors" quest before purchasing this deed.';
    public const TEXT_UNLOCK_LEVEL_1 = 'You need to reach level 25 before purchasing this deed.';
    public const TEXT_UNLOCK_LEVEL_2 = 'You need to reach level 35 before purchasing this deed.';
    public const TEXT_UNLOCK_OP = 'That deed purchase op is already used.';

    /** Rows one answer carries at most (two blocks of ten today). */
    public const ROWS_MAX = 2000;

    public const TEXT_TAKEN = 'Someone else has just claimed that lot.'; // ours
    public const TEXT_HAVE = "This location is for sale. You already own a Quarter lot, which you'll need to sell before you can buy a new one."; // inc_houses.js:344, the kind named (one of each, 2026-11-30)
    public const TEXT_HAVE_APARTMENT = "This location is for sale. You already own an apartment, which you'll need to sell before you can buy a new one."; // inc_houses.js:344, the kind named
    public const TEXT_HAVE_TREEHOUSE = "This location is for sale. You already own a treehouse, which you'll need to sell before you can buy a new one."; // inc_houses.js:344, the kind named
    public const TEXT_HAVE_MODEL = "This location is for sale. You already own an estate, which you'll need to sell before you can buy a new one."; // the same words, ours (HomeKinds)
    /** Ours (Austin 2026-12-27): everyone starts with 1 house (their home street), so buying an estate needs an extra abode slot. */
    public const TEXT_NEED_SLOT_MODEL = "This location is for sale. You already have a house, so you'll need an extra abode slot before you can buy an estate.";
    /** Ours: kept for compatibility; a Quarter lot and an estate no longer block each other's base slot. */
    public const TEXT_HAVE_OTHER = "This location is for sale. You already own %s, and %s takes the same abode slot. You'll need to sell yours before you can buy this one.";
    public const TEXT_WHICH = 'Say which home to give up: your Quarter lot, your apartment or your treehouse.'; // ours
    /** Ours: a friend's pick or planting the owner's game has not taken yet (HomeTending::goodsWait); it does within a minute. */
    public const TEXT_TENDED = 'Someone has just helped in the garden here. Try again in a minute.';
    public const TEXT_WHICH_MODEL = 'Say which home to give up: your Quarter lot, your apartment, your treehouse or your estate.'; // ours
    /** Ours: a block whose price or kind this site can't read (E1, E2). Never sold for nothing instead. */
    public const TEXT_UNPRICED = "This home can't be sold right now. You still have all your currants.";
    /** Ours: a model home stays where it is (moving house is for the other kinds). */
    public const TEXT_NO_MOVE = "You can't move house with an estate. Give yours up first, then buy the other one.";

    /** A row's kind of home (one of each per player, 2026-11-30). */
    public const KIND_LOT = 'lot';
    public const KIND_APARTMENT = 'apartment';
    /** A Doon Way Treehouses lot (quarter.style "treehouse"; ours, Austin 2026-12-06). */
    public const KIND_TREEHOUSE = 'treehouse';
    /** A model home (quarter.kind "model"; ours, Austin 2026-12-26). It takes the Quarter lot's slot. */
    public const KIND_MODEL = 'model';
    /** Every kind. */
    /** The kinds whose owner picks how their home looks on its street (tree_style). */
    public const PICK_KINDS = [self::KIND_TREEHOUSE, self::KIND_MODEL];

    public const KINDS = [self::KIND_LOT, self::KIND_APARTMENT, self::KIND_TREEHOUSE, self::KIND_MODEL];
    /** The abode slots a player has one of each of (HomeKinds::slotOf says which a kind takes). */
    public const SLOTS = [self::KIND_LOT, self::KIND_APARTMENT, self::KIND_TREEHOUSE];
    /** Set once migrate() has backfilled the kinds and dropped the one-per-player key. */
    public const MIGRATED = 'groddle_quarter_kinds';
    /** Set once migrate() has replaced UNIQUE (user_id, kind) with non-unique KEY and created groddle_abode_unlocks (I502). */
    public const MIGRATED_SLOTS = 'groddle_quarter_abode_slots';
    /** Set once migrateRooms() has numbered the apartments and treehouses held before each had a room of its own (#1746). */
    public const MIGRATED_ROOMS = 'groddle_quarter_rooms';
    /** Set once migrateLotRooms() has numbered extra Quarter lots held before each had a room of its own (#2071). */
    public const MIGRATED_LOT_ROOMS = 'groddle_quarter_lot_rooms';
    public const TEXT_CURRANTS = 'Not enough currants!'; // inc_pols.js:83 (pols_buyHouse)
    public const TEXT_LOT = 'There is no lot like that here.'; // ours
    public const TEXT_SHAPE = "The rooms there are a different shape, so your things couldn't stay where they are."; // ours (js/home-move.js)
    public const TEXT_NONE = "You don't have a lot in the Quarter."; // ours

    /** #807: the longest lot name (the game's quarter-lot-look.js LOT_NAME_MAX). */
    public const LOT_NAME_MAX = 24;
    /** #807, #1320: a lot name's characters (unified NFC Unicode object-naming rule, js/object-names.js). */
    public const LOT_NAME = "/^[\\p{L}\\p{N} '.,!?\u{00A1}\u{00BF}-]+$/u";
    public const TEXT_LOT_NAME = 'Lot names are up to 24 letters, numbers, spaces and simple punctuation, with at least one letter or number.'; // ours
    public const TEXT_LOOK = 'Not a lot look.'; // ours
    /**
     * Lane treestyle (Austin 2026-12-07; ours, the game's inventions treehouse-change-style): the treehouse styles an
     * owner may pick for their lot (js/treehouse.js TREEHOUSE_PICKS: Glitch's six hanging ones, gf01..gf06), kept in
     * tree_style ('' the lot's own, its street JSON's quarter.lots[].style). Glitch never let one be changed.
     * Lane treeq (Austin 2026-12-08, "Tii Street on the ground"): a ground quarter's lot (its own style one of Glitch's
     * three Ground treehouses, gf07..gf09) picks among those three, a hanging lot among the six (js/treehouse.js
     * treehousePicksFor).
     */
    public const TREE_STYLES = ['gf01', 'gf02', 'gf03', 'gf04', 'gf05', 'gf06', 'gf07', 'gf08', 'gf09'];
    /** Lane treeq: the Ground treehouses (js/treehouse.js TREEHOUSE_GROUND_PICKS). */
    public const GROUND_TREE_STYLES = ['gf07', 'gf08', 'gf09'];
    /** The door deco a picked treehouse style draws (inc_data_pols_prod.js gf0N: door_asset_treehouse_0N). */
    public const TREE_STYLE_SPRITE = 'door_asset_treehouse_';
    /**
     * #854: the kinds of home whose own sign look/look route keeps (the block answer's signKinds; an apartment's name
     * plaque). Austin 2026-12-06: the treehouse's owner name too, hidden apart from the house's and the apartment's. A model
     * home's owner name the same (own-a-model-home); it has no name of its own.
     */
    public const SIGN_KINDS = [self::KIND_LOT, self::KIND_APARTMENT, self::KIND_TREEHOUSE, self::KIND_MODEL];
    /**
     * Austin 2026-12-01: an owner who hides their name (show_name off) is named by no route to another
     * player, unless that player holds a key to the place or has the owner on their buddy list (they see
     * the name there anyway). The block answer says so (`ownerNames`), so a game trusts the names it gets.
     */
    public const OWNER_NAMES = 'shown-only';
    public const TEXT_NO_APARTMENT = "You don't have an apartment."; // ours
    public const TEXT_NO_TREEHOUSE = "You don't have a treehouse."; // ours
    public const TEXT_NO_MODEL = "You don't have an estate."; // ours
    /** Ours: a treehouse lot not on the listing (an older realtime server's refusal, kept beside the others; since 2026-12-07 every free lot is listed). */
    public const TEXT_UNLISTED = "That treehouse isn't for sale.";
    /**
     * Ours (Austin 2026-12-12): a block kept for something new (Sabudana Drama Towers' floor 1, a coffee shop to come;
     * its street JSON's quarter.soon, the game's js/quarter.js apartmentQuarter `soon`). Its doors stay, none is for
     * sale: a claim there is refused 'closed' with these words (the game's SOON_TEXT.refusal, the server's
     * quarterTextSoon), even when an older realtime server asks.
     */
    public const TEXT_SOON = 'This floor is not for sale. Something new is coming soon.';

    public function __construct(private Seams $minn)
    {
    }

    // —— The realtime server ——

    #[Route(Method::Post, self::LOTS, policy: new Policy(Access::Public))]
    public function lotsRoute(Request $request): Response
    {
        $this->signed($request, self::LOTS);
        $this->migrate();
        $this->putBack(time());
        return Response::json(['lots' => $this->table()]);
    }

    #[Route(Method::Post, self::CLAIM, policy: new Policy(Access::Public))]
    public function claimRoute(Request $request): Response
    {
        $this->signed($request, self::CLAIM);
        $call = self::call(json_decode($request->body, true), true);
        if ($call === null) {
            throw new RestError('groddle_ledger_invalid', 'Not a claim.', 400);
        }
        $this->migrate();
        $street = $this->blockStreet($call['street']);
        $all = self::lotsOf($street);
        // The price is the game's street JSON's, never a number in the request.
        $price = self::priceOf($street, $call['lot']);
        $call['kind'] = self::kindOf($street);
        // A block kept for something new refuses every claim, whatever the realtime server asking (soonOf).
        $call['soon'] = self::soonOf($street);
        if ($call['kind'] === self::KIND_MODEL) {
            $this->putBack(time(), $call['street']);
        }
        $state = Neighbours::state($this->minn->db, $call['id']);
        $out = Ledger::atomically($this->minn->db, fn () => $this->claim($call, $all, $price, Neighbours::hasHome($state), Neighbours::inTutorial($state), time()));
        $out['lots'] = $this->table();
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    #[Route(Method::Post, self::RELEASE, policy: new Policy(Access::Public))]
    public function releaseRoute(Request $request): Response
    {
        $this->signed($request, self::RELEASE);
        $call = self::call(json_decode($request->body, true), false);
        if ($call === null) {
            throw new RestError('groddle_ledger_invalid', 'Not a release.', 400);
        }
        $this->migrate();
        // Which holding: the exact (street, lot) when named, else the kind named, else the street's kind, else the only one.
        $kind = $call['kind'] !== '' ? $call['kind'] : ($call['street'] !== '' && ($street = $this->blockStreet($call['street'])) !== null ? (self::kindOf($street) ?? '') : '');
        $out = Ledger::atomically($this->minn->db, fn () => $this->release($call['op'], $call['id'], $kind, $call['street'], $call['lot'], time()));
        $out['lots'] = $this->table();
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /** Moving house: one of the caller's homes to a free lot of the same kind and shape (move). */
    #[Route(Method::Post, self::MOVE, policy: new Policy(Access::Public))]
    public function moveRoute(Request $request): Response
    {
        $this->signed($request, self::MOVE);
        $call = self::moveCall(json_decode($request->body, true));
        if ($call === null) {
            throw new RestError('groddle_ledger_invalid', 'Not a move.', 400);
        }
        $this->migrate();
        $to = $this->blockStreet($call['street']);
        $from = $this->blockStreet($call['fromStreet']);
        $state = Neighbours::state($this->minn->db, $call['id']);
        $out = Ledger::atomically($this->minn->db, fn () => $this->move($call, $to, $from, Neighbours::hasHome($state), Neighbours::inTutorial($state), time()));
        $out['lots'] = $this->table();
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    // —— The game ——

    /**
     * I502: purchase a hard-earned extra abode slot deed (Tier 1: +1 slot for 25,000 currants after
     * quest real_estate_deed_1 + level 25; Tier 2: +2 slots for 75,000 currants after Tier 1 +
     * quest real_estate_deed_2 + level 35). Atomic ledger debit + idempotent by op.
     */
    #[Route(Method::Post, self::UNLOCK_ROUTE, policy: new Policy(Access::SignedIn))]
    public function unlockRoute(Request $request): Response
    {
        $me = (int) $this->minn->reader->userId;
        Logins::guard($request, $me);
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $call = self::unlockCall(json_decode($request->body, true));
        if ($call === null) {
            throw new RestError('groddle_quarter_unlock_invalid', 'Not an abode deed unlock.', 400);
        }
        $this->migrate();
        $state = Neighbours::storedState($db, $me);
        $out = Ledger::atomically($db, fn () => $this->unlock($me, $call['tier'], $call['op'], $state, time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200)->withHeader('Cache-Control', 'private, no-store');
    }

    /** #807: the caller's lot's name sign, and (Austin 2026-12-05) whether their house style is the lot's own house. */
    #[Route(Method::Post, '/groddle/v1/quarter/look', policy: new Policy(Access::SignedIn))]
    public function look(Request $request): Response
    {
        $me = (int) $this->minn->reader->userId;
        Logins::guard($request, $me); // 409 character_changed from a page of another character
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $read = self::lookRequest(json_decode($request->body, true));
        if ($read['change'] === null) {
            throw new RestError('groddle_invalid', $read['why'], 422, ['fields' => ['name' => $read['why']]]);
        }
        $kind = $read['kind'];
        $this->migrate();
        $t = $db->table(self::TABLE);
        // The Quarter lot's sign and house style, or (#854) the apartment's own name plaque (its show_name only).
        // I502: when a player owns multiple holdings of the same kind, optional (street, lot) selects the exact row.
        // #2122: without (street, lot), toggling `home_house` targets only the primary room-0 lot (matching Quarter::lotHouse)
        // so a player who only owns a room >= 1 lot never gets a mismatched home_house = 1 vs room = 0 lookup.
        if (isset($read['street'], $read['lot'])) {
            $row = $db->row("SELECT street, lot, show_name, lot_name, home_house, tree_style FROM {$t} WHERE user_id = ? AND kind = ? AND street = ? AND lot = ?", [$me, $kind, $read['street'], $read['lot']]);
        } elseif ($kind === self::KIND_LOT && array_key_exists('home_house', $read['change'])) {
            $row = $db->row("SELECT street, lot, show_name, lot_name, home_house, tree_style FROM {$t} WHERE user_id = ? AND kind = ? AND room = 0 ORDER BY claimed_at ASC, street ASC, lot ASC LIMIT 1", [$me, $kind]);
        } else {
            $row = $db->row("SELECT street, lot, show_name, lot_name, home_house, tree_style FROM {$t} WHERE user_id = ? AND kind = ? ORDER BY room ASC, claimed_at ASC, street ASC, lot ASC LIMIT 1", [$me, $kind]);
        }
        if ($row === null) {
            throw new RestError('groddle_quarter_none', self::text('none', $kind), 409);
        }
        $rowStreet = (string) $row['street'];
        $rowLot = (int) $row['lot'];
        // Lane treeq: a treehouse's pick is of its lot's own kind (Ground or hanging); the lot's own style from its street JSON.
        if ($kind === self::KIND_TREEHOUSE && ($read['change']['tree_style'] ?? '') !== '' && !self::treeStyleFits((string) $read['change']['tree_style'], self::lotStyle($this->blockStreet($rowStreet), $rowLot))) {
            throw new RestError('groddle_invalid', self::TEXT_LOOK, 422, ['fields' => ['treeStyle' => self::TEXT_LOOK]]);
        }
        // A home on the snowy block is one of the four winter houses, its lot's own kept as ''; no other model home has a look to pick.
        if ($kind === self::KIND_MODEL && isset($read['change']['tree_style'])) {
            $own = self::lotSprite($this->blockStreet($rowStreet), $rowLot);
            if (!in_array($own, HomeLayout::BLOCK_ONLY_HOUSES, true)) {
                throw new RestError('groddle_invalid', self::TEXT_LOOK, 422, ['fields' => ['treeStyle' => self::TEXT_LOOK]]);
            }
            if ((HomeLayout::BLOCK_ONLY_HOUSES[$read['change']['tree_style']] ?? '') === $own) {
                $read['change']['tree_style'] = '';
            }
        }
        // Its lot's own house is picked only on a street that is one here: never on one that waits to open (streetAt).
        if ($kind === self::KIND_LOT && ($read['change']['home_house'] ?? 0) === 1 && self::lotSprite($this->blockStreet($rowStreet), $rowLot) === '') {
            throw new RestError('groddle_quarter_none', self::text('none', $kind), 409);
        }
        $next = $read['change'] + ['show_name' => (int) $row['show_name'], 'lot_name' => (string) $row['lot_name'], 'home_house' => (int) $row['home_house'], 'tree_style' => self::picked($kind, $row['tree_style'] ?? '')];
        // #2071: each Quarter lot has its own room and its own house exterior (`home_house`), so changing one lot never alters another.
        $db->execute("UPDATE {$t} SET show_name = ?, lot_name = ?, home_house = ?, tree_style = ? WHERE user_id = ? AND street = ? AND lot = ?", [$next['show_name'], $next['lot_name'], $next['home_house'], $next['tree_style'], $me, $rowStreet, $rowLot]);
        if ($next['show_name'] !== (int) $row['show_name']) {
            // The realtime server tells the block who holds each lot: it stops (or starts) naming this one now, not at the next claim.
            $name = $next['show_name'] !== 0 ? ((new Characters($db))->namesOf([$me])[$me] ?? '') : '';
            (new RealtimeCall($this->minn))->post('quarter_look', ['street' => $rowStreet, 'lot' => $rowLot, 'owner' => $me, 'name' => $name], 0.8);
        }
        $out = [
            'status' => 'saved',
            'kind' => $kind,
            'street' => $rowStreet,
            'lot' => $rowLot,
        ] + self::lookOut((bool) $next['show_name'], $next['lot_name']);
        // A Quarter lot's own house as the owner's house style (an apartment is a door: none).
        if ($kind === self::KIND_LOT) {
            $out['homeHouse'] = $next['home_house'] === 1;
        }
        // Lane treestyle: a treehouse's picked style, or a snow home's house ('' the lot's own).
        if (in_array($kind, self::PICK_KINDS, true)) {
            $out['treeStyle'] = $next['tree_style'];
        }
        return Response::json($out)->withHeader('Cache-Control', 'private, no-store');
    }

    /** A block's claimed lots with each owner's house, for drawing the fronts. */
    #[Route(Method::Get, '/groddle/v1/quarter/{street:[GL][A-Z0-9]{12,14}}', policy: new Policy(Access::SignedIn))]
    public function block(Request $request, string $street): Response
    {
        $street = 'G' . substr($street, 1);
        $json = $this->blockStreet($street);
        $kind = self::kindOf($json);
        if ($kind === null || self::lotsOf($json) === []) {
            throw new RestError('groddle_quarter_street', 'That street is not in a Quarter.', 404);
        }
        $this->migrate();
        if ($kind === self::KIND_MODEL) {
            $this->putBack(time(), $street);
        }
        $db = $this->minn->db;
        $rows = $db->rows('SELECT lot, user_id, show_name, lot_name, home_house, tree_style, room FROM ' . $db->table(self::TABLE) . ' WHERE street = ? ORDER BY lot', [$street]);
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['user_id'], $rows));
        // The Staff plaque (StaffPlaque): the owners whose houses say Staff, told to everyone here.
        $ownerIds = array_map(static fn (array $r): int => (int) $r['user_id'], $rows);
        $staff = StaffPlaque::of($db, $ownerIds);
        // The Tier 5 Architect of Ur house plaque (TesterLab): explicit opt-in beside StaffPlaque.
        $architects = TesterLab::plaqueOf($db, $ownerIds);
        $lots = [];
        $me = (int) $this->minn->reader->userId;
        // An occasion banner on a treehouse an administrator holds (LotBanners, 2026-12-07): the game paints it on the plank.
        $banners = $kind === self::KIND_TREEHOUSE ? LotBanners::shown($db, $this->minn->site) : [];
        foreach ($rows as $r) {
            $id = (int) $r['user_id'];
            if (!isset($names[$id])) {
                continue;
            }
            $state = Neighbours::state($db, $id);
            $showName = (int) ($r['show_name'] ?? 1) !== 0;
            $room = (int) ($r['room'] ?? 0);
            // A model home stands as the lot's own house, never its owner's; a Quarter lot past room 0 reads its own room's house (#2071).
            $front = self::front((int) $r['lot'], $id, $names[$id], $kind === self::KIND_MODEL ? null : Neighbours::homeHouse($state, $kind === self::KIND_LOT ? $room : 0), Neighbours::homeStyle($state, $kind === self::KIND_LOT ? $room : 0), $kind === self::KIND_MODEL || ((int) ($r['home_house'] ?? 0) === 1 && $kind === self::KIND_LOT), $showName, (string) ($r['lot_name'] ?? ''));
            if (!self::nameShownTo($id, $me, $showName)) {
                $front = self::withoutName($front, $street);
                // Your key still opens the door of a home that says nothing of whose it is.
                if (self::keyed($db, $id, $me, $kind, $room)) {
                    $front['owner']['key'] = true;
                }
            }
            $front['owner'] = StaffPlaque::mark($front['owner'], isset($staff[$id]));
            $front['owner'] = TesterLab::markPlaque($front['owner'], isset($architects[$id]));
            // Lane treestyle: the style a treehouse's owner picked, told to everyone on the block (its look is public).
            $treeStyle = self::picked($kind, $r['tree_style'] ?? '');
            if ($treeStyle !== '') {
                $front['treeStyle'] = $treeStyle;
            }
            // Which of its owner's homes of the kind is behind this door (#1746, #2071); none said for the first.
            $front += self::roomOut($room);
            // The game's I417: a lamp is on inside, so its windows glow at night. One word, nothing of the rooms.
            if ($kind !== self::KIND_APARTMENT && Neighbours::lampOn($state, $kind === self::KIND_LOT && $room === 0 ? null : $room, $kind)) {
                $front['lampOn'] = true;
            }
            // I704: the Garden Gnome by an apartment's or treehouse's door, with what it says to this player (DoorGnomes).
            $gnome = in_array($kind, DoorGnomes::KINDS, true) ? DoorGnomes::row($state, $json, $street, (int) $r['lot']) : null;
            if ($gnome !== null) {
                $front['gnome'] = $gnome['phrases'] !== [] && DoorGnomes::quiet($db, $id, $me) ? ['phrases' => []] + $gnome : $gnome;
            }
            $banner = LotBanners::for($banners, $street, (int) $r['lot']);
            if ($banner !== '') {
                $front['banner'] = $banner;
            }
            $lots[] = $front;
        }
        // `mine`: the caller's home of this block's kind (preferring one on this block when holding multiple);
        // `held`: primary holding per kind (backward-compatible); `holdings`: every abode owned; `slots`: slot summary (I502).
        $holdings = self::holdingsOf($db, $me);
        $held = [];
        foreach (self::KINDS as $k) {
            $held[$k] = null;
        }
        // The home with room 0 stands for its kind, as an older game (which knows only that room) reads `held`.
        $byRoom = $holdings;
        usort($byRoom, static fn (array $a, array $b): int => $a['room'] <=> $b['room']);
        foreach ($byRoom as $h) {
            $hk = $h['kind'];
            $compat = ['street' => $h['street'], 'lot' => $h['lot'], 'paid' => $h['paid']] + self::roomOut($h['room']);
            if ($h['treeStyle'] !== '') {
                $compat['treeStyle'] = $h['treeStyle'];
            }
            if ($hk === self::KIND_LOT) {
                $compat['homeHouse'] = $h['homeHouse'];
            }
            if (($held[$hk] ?? null) === null || ($hk === $kind && $h['street'] === $street && $held[$hk]['street'] !== $street)) {
                $held[$hk] = $compat;
            }
        }
        if ($held[self::KIND_MODEL] === null && $kind !== self::KIND_MODEL) {
            unset($held[self::KIND_MODEL]); // nothing said of a kind the caller has none of, off its own blocks
        }
        $unlocked = self::unlockedTiersOf($db, $me);
        $slots = self::slotSummary($holdings, $unlocked['bonus'], $unlocked['tiers']);
        // signKinds (#854): the kinds whose own sign look/look keeps, so a game knows an apartment's plaque may be hidden here.
        return Response::json(['street' => $street, 'lots' => $lots, 'mine' => $held[self::kindOf($json)], 'held' => $held, 'holdings' => $holdings, 'slots' => $slots, 'signKinds' => self::SIGN_KINDS, 'ownerNames' => self::OWNER_NAMES, 'moves' => true]);
    }

    /** I704: a report of the Garden Gnome by an apartment's door: {"street","lot","why"?} (DoorGnomes::report). */
    #[Route(Method::Post, '/groddle/v1/quarter/gnome/report', policy: new Policy(Access::SignedIn))]
    public function gnomeReport(Request $request): Response
    {
        $body = $request->json();
        $street = 'G' . substr(is_string($body['street'] ?? null) ? $body['street'] : '', 1);
        return DoorGnomes::report($this->minn, $request, $this->blockStreet($street), $street, is_int($body['lot'] ?? null) ? $body['lot'] : 0);
    }

    /**
     * The Quarter lot a player holds on any block, or null, without what was paid (HomeStreet's quarter
     * arm reads it through lotFor, which keeps a hidden lot back from visitors). Never an apartment (Austin
     * 2026-12-01, #854: "I don't think the apartment should ever be listed on a quarter lot sign as
     * they aren't close to each other"; the Map hops between home, house and apartment). The one of
     * each kind checks read heldRow per kind (block's `mine` and `held`, claim's "have").
     *
     * @return array{street: string, lot: int}|null
     */
    public static function held(Db $db, int $id): ?array
    {
        $row = self::heldRow($db, $id, self::KIND_LOT);
        return $row === null ? null : ['street' => $row['street'], 'lot' => $row['lot']];
    }

    /**
     * #1024 (Austin 2026-12-05: "visiting someone's house also gives us a way to go to their apartment"):
     * the apartment `owner` holds, as its floor and door ({street, lot}, never what was paid), told to
     * `me` on the owner's home street so their house door can lead to it; null with no apartment.
     * #1026 (Austin 2026-12-05: "A hidden apartment should not display a travel option from their house
     * front door"): while the owner hides their name on its door (show_name 0), null to everyone but the
     * owner, with no buddy or key exception (nor is there one for the name on the door, nameShownTo).
     * The Quarter sign stays houses only (lotFor).
     *
     * With several, the one with the lowest room number (its `room` said when not 0).
     *
     * @return array{street: string, lot: int, room?: int}|null
     */
    public static function apartmentFor(Db $db, int $owner, int $me): ?array
    {
        return self::placeFor($db, $owner, $me, self::KIND_APARTMENT);
    }

    /**
     * Ours (Austin 2026-12-06): the treehouse `owner` holds ({street, lot}), told to `me` by the apartment door's
     * rule (placeFor): while the owner hides their name for it, null to everyone but the owner.
     *
     * @return array{street: string, lot: int}|null
     */
    public static function treehouseFor(Db $db, int $owner, int $me): ?array
    {
        return self::placeFor($db, $owner, $me, self::KIND_TREEHOUSE);
    }

    /**
     * I947: every place `owner` has, the house first and then each home in the order bought, told to `me` standing at
     * `$at` ("house", "apartment:1"). By the apartment door's rule (placeFor) a place whose name is hidden is told to
     * nobody but the owner; from inside one of those, or a place the owner does not hold, nothing is.
     *
     * @return list<array{kind: string, room: int, street?: string, lot?: int, treeStyle?: string}>
     */
    public static function placesFor(Db $db, int $owner, int $me, string $at = 'house'): array
    {
        $mine = $me > 0 && $owner === $me;
        $out = [['kind' => HomeKinds::HOUSE, 'room' => 0]];
        $here = $at === 'house';
        $houseShown = true;
        foreach (self::holdingsOf($db, $owner) as $h) {
            $shown = $mine || $h['showName'];
            if ($h['kind'] === self::KIND_LOT && $h['room'] === 0) {
                $houseShown = $shown; // the lot the house itself stands on
                continue;
            }
            if (!$shown) {
                continue;
            }
            $here = $here || $at === Neighbours::placeName($h['kind'], $h['room']);
            $out[] = ['kind' => $h['kind'], 'room' => $h['room'], 'street' => $h['street'], 'lot' => $h['lot']]
                + ($h['treeStyle'] !== '' ? ['treeStyle' => $h['treeStyle']] : []);
        }
        if (!$here) {
            return [];
        }
        return $houseShown || $at === 'house' ? $out : array_slice($out, 1);
    }

    /**
     * #1026: the Quarter lot `owner` holds (held), told to `me` for the home street signpost's quarter arm,
     * by the apartment door's rule (apartmentFor): while the owner hides their name on the lot's sign,
     * null to everyone but the owner, so neither home leads a visitor to a place whose name is hidden.
     *
     * @return array{street: string, lot: int}|null
     */
    public static function lotFor(Db $db, int $owner, int $me): ?array
    {
        return self::placeFor($db, $owner, $me, self::KIND_LOT, 0);
    }

    /** @return array{street: string, lot: int}|null */
    private static function placeFor(Db $db, int $owner, int $me, string $kind, ?int $room = null): ?array
    {
        $row = self::heldRow($db, $owner, $kind, $room);
        if ($row === null || (($me <= 0 || $owner !== $me) && !self::showsName($db, $owner, $kind, $row['room'] ?? 0))) {
            return null;
        }
        return ['street' => $row['street'], 'lot' => $row['lot']] + self::roomOut($row['room'] ?? 0);
    }

    /**
     * The home of one kind a player holds with what they paid for it, or null: only ever told to that player
     * (block's `mine`, for the game's sell verb), never to a visitor (held). With several of the kind, the one with the
     * lowest room number, or the very $room named (`room` is said when it is not 0).
     *
     * @return array{street: string, lot: int, paid: int, room?: int}|null
     */
    public static function heldRow(Db $db, int $id, string $kind = self::KIND_LOT, ?int $room = null): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = $db->row('SELECT street, lot, paid, home_house, tree_style, room FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ? AND kind = ?' . ($room !== null ? ' AND room = ?' : '') . ' ORDER BY room ASC, claimed_at ASC, street ASC, lot ASC LIMIT 1', $room !== null ? [$id, $kind, $room] : [$id, $kind]);
        if ($row === null) {
            return null;
        }
        $out = ['street' => (string) $row['street'], 'lot' => (int) $row['lot'], 'paid' => (int) $row['paid']] + self::roomOut((int) $row['room']);
        // A Quarter lot's `homeHouse`: whether the owner's house style is the lot's own house, so their game
        // keeps their home street and the lot in step (Austin 2026-12-05; an apartment is a door: none).
        if (($style = self::picked($kind, $row['tree_style'] ?? '')) !== '') {
            // Lane treestyle: the style its owner picked, so their game draws it as the block does.
            $out['treeStyle'] = $style;
        }
        return $kind === self::KIND_LOT ? $out + ['homeHouse' => (int) ($row['home_house'] ?? 0) === 1] : $out;
    }

    /**
     * The look a home's owner picked for it, as stored, checked for its kind, or '' (its lot's own): a treehouse's style, or
     * which of the four winter houses a home on the snowy block is (HomeLayout::BLOCK_ONLY_HOUSES, by its word).
     */
    public static function picked(string $kind, mixed $look): string
    {
        return match ($kind) {
            self::KIND_TREEHOUSE => self::treeStyle($look),
            self::KIND_MODEL => is_string($look) && isset(HomeLayout::BLOCK_ONLY_HOUSES[$look]) ? $look : '',
            default => '',
        };
    }

    /** The deco a picked look draws, or '' for none. */
    public static function pickedSprite(string $kind, string $look): string
    {
        return $kind === self::KIND_MODEL ? (HomeLayout::BLOCK_ONLY_HOUSES[$look] ?? '') : self::treeStyleSprite($look);
    }

    /** PURE: the look a lot has by itself, in the words `picked` keeps, or ''. */
    public static function lotLook(string $kind, mixed $street, int $lot): string
    {
        return $kind === self::KIND_MODEL ? (string) array_search(self::lotSprite($street, $lot), HomeLayout::BLOCK_ONLY_HOUSES, true) : self::lotStyle($street, $lot);
    }

    /** Lane treestyle: a stored or sent treehouse style, checked: one of TREE_STYLES, else '' (the lot's own). */
    public static function treeStyle(mixed $style): string
    {
        return is_string($style) && in_array($style, self::TREE_STYLES, true) ? $style : '';
    }

    /** Lane treeq: may a lot whose own style is `own` be drawn as `style`? The same kind only (Ground or hanging). */
    public static function treeStyleFits(string $style, string $own): bool
    {
        if (self::treeStyle($style) === '') {
            return false;
        }
        return in_array($style, self::GROUND_TREE_STYLES, true) === in_array($own, self::GROUND_TREE_STYLES, true);
    }

    /** Lane treestyle: the door deco a treehouse style draws (gf05: door_asset_treehouse_05), or '' for none. */
    public static function treeStyleSprite(string $style): string
    {
        return self::treeStyle($style) === '' ? '' : self::TREE_STYLE_SPRITE . substr($style, 2);
    }

    /**
     * Austin 2026-12-04 ("They can only have it look like this style of house if they select the quarter
     * style"): the owner's Quarter lot's own house when it is their house style (home_house, picked in
     * Customize your house; one style on the home street and the lot alike, 2026-12-05): {street, lot, sprite}, the sprite the
     * block's street JSON stands that lot as; null with no lot, no pick, or no such lot on the block. Read from the claims and the game's street
     * JSON alone, never from a save, so nobody shows a block's house they don't hold. The game draws it
     * (js/home-house.js the `lot` house) where it would draw the owner's house.
     * #1026 (Austin 2026-12-05: "if the name is hidden, only the owner sees the arm"): told to `me`, by lotFor's
     * rule: while the owner hides their name on the lot's sign, everyone but the owner gets the sprite alone
     * ({sprite}), never the lot's street and number, so a visit leads nobody to a lot whose name is hidden.
     *
     * @return array{street?: string, lot?: int, sprite: string}|null
     */
    public static function lotHouse(Seams $minn, int $owner, int $me): ?array
    {
        if ($owner <= 0) {
            return null;
        }
        $db = $minn->db;
        $row = $db->row('SELECT street, lot, show_name, home_house FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ? AND kind = ? AND room = 0 AND home_house = 1 ORDER BY claimed_at ASC, street ASC, lot ASC LIMIT 1', [$owner, self::KIND_LOT]);
        if ($row === null || (int) $row['home_house'] !== 1) {
            return null;
        }
        $street = (string) $row['street'];
        // A street that waits to open is no street here (streetAt), so nor is its house one to show.
        $sprite = self::lotSprite(self::streetAt($minn, $street), (int) $row['lot']);
        if ($sprite === '') {
            return null;
        }
        $shown = ($me > 0 && $me === $owner) || (int) ($row['show_name'] ?? 1) !== 0;
        return $shown ? ['street' => $street, 'lot' => (int) $row['lot'], 'sprite' => $sprite] : ['sprite' => $sprite];
    }

    /** PURE: the house deco a block's street JSON stands a lot as, or ''. */
    public static function lotSprite(mixed $street, int $lot): string
    {
        foreach (is_array($street) && is_array($street['quarter']['lots'] ?? null) ? $street['quarter']['lots'] : [] as $spot) {
            if (is_array($spot) && ($spot['lot'] ?? null) === $lot && is_string($spot['sprite'] ?? null) && preg_match('/^[a-z0-9_]{1,64}$/', $spot['sprite']) === 1) {
                return $spot['sprite'];
            }
        }
        return '';
    }

    /**
     * Ours (Austin 2026-12-06): where the owner's treehouse is, {street, lot, style}, the style being the
     * lot's own in its block's street JSON (`quarter.lots[].style`, '' when the lot names none); null with no
     * treehouse. Neighbours' visit view carries it only to whoever may enter the treehouse (the house's keys).
     * The treehouse with room 0; any other is in roomsOf.
     *
     * @return array{street: string, lot: int, style: string}|null
     */
    public static function treehouseOf(Seams $minn, int $owner): ?array
    {
        $row = self::heldRow($minn->db, $owner, self::KIND_TREEHOUSE, 0);
        if ($row === null) {
            return null;
        }
        return ['street' => $row['street'], 'lot' => $row['lot'], 'style' => self::treeStyleAt($minn, $row['street'], $row['lot'], $row['treeStyle'] ?? '')];
    }

    /** Lane treestyle: a held treehouse's style, the one its owner picked, else the lot's own in its block's street JSON. */
    private static function treeStyleAt(Seams $minn, string $street, int $lot, string $picked): string
    {
        if ($picked !== '') {
            return $picked;
        }
        $file = StaticRoot::fromSite($minn)->dir . '/assets/streets/' . $street . '.json';
        $json = preg_match('/^G[A-Z0-9]{12,14}$/', $street) === 1 && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return self::lotStyle($json, $lot);
    }

    /**
     * #1746: the apartments and treehouses `owner` holds past the first of each (room 1 and up), and every model home,
     * each with its place name (`at`, Neighbours::placeName), whether its owner shows their name there, a treehouse's
     * style and a model home's layout (its address's, layoutAt), with a snow home's house as its style. The visit view passes on only those the visitor may enter.
     *
     * @return list<array{at: string, kind: string, room: int, street: string, lot: int, style?: string, layout?: string, showName: bool}>
     */
    public static function roomsOf(Seams $minn, int $owner): array
    {
        $out = [];
        foreach ($minn->db->rows('SELECT street, lot, kind, room, show_name, tree_style, home_house, lot_name FROM ' . $minn->db->table(self::TABLE) . ' WHERE user_id = ? AND room > 0 ORDER BY kind, room', [$owner]) as $r) {
            $kind = (string) $r['kind'];
            $at = Neighbours::placeName($kind, (int) $r['room']);
            if ($at === '') {
                continue;
            }
            $one = ['at' => $at, 'kind' => $kind, 'room' => (int) $r['room'], 'street' => (string) $r['street'], 'lot' => (int) $r['lot']];
            if ($kind === self::KIND_TREEHOUSE) {
                $one['style'] = self::treeStyleAt($minn, $one['street'], $one['lot'], self::treeStyle($r['tree_style'] ?? ''));
            } elseif ($kind === self::KIND_MODEL) {
                $street = self::streetAt($minn, $one['street']);
                $one['layout'] = self::layoutOf($street);
                // A snow home's rooms go by which of the four winter houses it is.
                $house = self::picked($kind, $r['tree_style'] ?? '') ?: self::lotLook($kind, $street, $one['lot']);
                if ($house !== '') {
                    $one['style'] = $house;
                }
            } elseif ($kind === self::KIND_LOT) {
                $one['homeHouse'] = (int) ($r['home_house'] ?? 0) === 1;
                $lotName = self::cleanLotName((string) ($r['lot_name'] ?? ''));
                if ($lotName !== '') {
                    $one['lotName'] = $lotName;
                }
            }
            $out[] = $one + ['showName' => (int) $r['show_name'] !== 0];
        }
        return $out;
    }

    /** #1746: the place names of the apartments and treehouses past the first of each, and of the model homes, that a player holds. @return list<string> */
    public static function roomPlaces(Db $db, int $id): array
    {
        $out = [];
        foreach ($id > 0 ? $db->rows('SELECT kind, room FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ? AND kind IN (?) AND room > 0 ORDER BY kind, room', [$id, HomeKinds::roomKinds()]) : [] as $r) {
            $out[] = Neighbours::placeName((string) $r['kind'], (int) $r['room']);
        }
        return $out;
    }

    /** Whether a player holds the home of that kind with that very room number. */
    public static function holdsRoom(Db $db, int $id, string $kind, int $room): bool
    {
        return $id > 0 && $db->value('SELECT 1 FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ? AND kind = ? AND room = ? LIMIT 1', [$id, $kind, $room]) !== null;
    }

    /** When a player bought the home of that kind and room (UTC, as stored; moving house keeps it), or null when they hold none. What is older than that was another home's with the number. */
    public static function heldSince(Db $db, int $id, string $kind, int $room): ?string
    {
        $at = $id > 0 ? $db->value('SELECT claimed_at FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ? AND kind = ? AND room = ? LIMIT 1', [$id, $kind, $room]) : null;
        return $at === null ? null : (string) $at;
    }

    /** W148: whether the apartment a player holds (room 0 the first) is in a Bottletree building (shapeOf), whose garden is a root cellar, not a balcony. */
    public static function isBogApartment(Seams $minn, int $owner, int $room = 0): bool
    {
        $row = self::heldRow($minn->db, $owner, self::KIND_APARTMENT, $room);
        if ($row === null || preg_match('/^G[A-Z0-9]{12,14}$/', $row['street']) !== 1) {
            return false;
        }
        $file = StaticRoot::fromSite($minn)->dir . '/assets/streets/' . $row['street'] . '.json';
        return is_file($file) && self::shapeOf(json_decode((string) file_get_contents($file), true), $row['lot']) === 'apartment-bog';
    }

    /** PURE: `room` as an answer about one home says it: nothing for the first (0), as before there were others. @return array{room?: int} */
    public static function roomOut(int $room): array
    {
        return $room > 0 ? ['room' => $room] : [];
    }

    /**
     * PURE (#1746, #2071): the room number a new home of $kind takes: the smallest none of the player's homes of that
     * kind has, from the kind's first (0; a model home's 1; a Quarter lot uses 0 for the starter house's lot and 1..99
     * for additional independent houses). Null when every number is taken, or for an unknown kind.
     *
     * @param list<array<string, mixed>> $rows the player's homes (kind, room)
     */
    public static function roomFor(array $rows, string $kind): ?int
    {
        $taken = [];
        foreach ($rows as $r) {
            if ((string) ($r['kind'] ?? '') === $kind) {
                $taken[(int) ($r['room'] ?? 0)] = true;
            }
        }
        if ($kind === self::KIND_LOT && !isset($taken[0])) {
            return 0;
        }
        for ($n = 0; $n <= HomeKinds::roomMax(); $n++) {
            if (HomeKinds::isRoom($kind, $n) && !isset($taken[$n])) {
                return $n;
            }
        }
        return null;
    }

    /**
     * PURE (#1746, #2071): the room numbers homes held before get: a player's homes of one kind, first claimed first
     * (then by street and lot), are 0, 1, 2 ... A kind whose homes already have a number each is left alone, so running
     * it again, or beside a claim, moves nobody's room.
     *
     * @param list<array<string, mixed>> $rows user_id, kind, street, lot, claimed_at, room
     * @return list<array{street: string, lot: int, room: int}> only the rows whose number changes
     */
    public static function roomPlan(array $rows): array
    {
        $groups = [];
        foreach ($rows as $r) {
            if (in_array($r['kind'] ?? '', [self::KIND_LOT, self::KIND_APARTMENT, self::KIND_TREEHOUSE], true)) {
                $groups[(int) $r['user_id'] . ':' . $r['kind']][] = $r;
            }
        }
        $out = [];
        foreach ($groups as $list) {
            if (count(array_unique(array_map(static fn (array $r): int => (int) $r['room'], $list))) === count($list)) {
                continue;
            }
            usort($list, static fn (array $a, array $b): int => [(string) $a['claimed_at'], (string) $a['street'], (int) $a['lot']] <=> [(string) $b['claimed_at'], (string) $b['street'], (int) $b['lot']]);
            foreach ($list as $n => $r) {
                if ((int) $r['room'] !== $n) {
                    $out[] = ['street' => (string) $r['street'], 'lot' => (int) $r['lot'], 'room' => $n];
                }
            }
        }
        return $out;
    }

    /** A lot's own `style` in its block's street JSON (quarter.lots[].style), checked for shape, or ''. */
    public static function lotStyle(mixed $street, int $lot): string
    {
        $rows = is_array($street) && is_array($street['quarter']['lots'] ?? null) ? $street['quarter']['lots'] : [];
        foreach ($rows as $spot) {
            if (is_array($spot) && ($spot['lot'] ?? null) === $lot) {
                $style = $spot['style'] ?? null;
                return is_string($style) && preg_match('/^[a-z0-9_]{1,64}$/', $style) === 1 ? $style : '';
            }
        }
        return '';
    }

    /**
     * All abodes owned by a player across all kinds (I502), ordered deterministically.
     *
     * @return list<array{street: string, lot: int, kind: string, room: int, paid: int, homeHouse: bool, showName: bool, name: string, treeStyle: string}>
     */
    public static function holdingsOf(Db $db, int $id): array
    {
        if ($id <= 0) {
            return [];
        }
        $rows = $db->rows(
            'SELECT street, lot, kind, paid, home_house, show_name, lot_name, tree_style, room FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ? ORDER BY claimed_at ASC, street ASC, lot ASC',
            [$id]
        );
        $out = [];
        foreach ($rows as $r) {
            $k = (string) ($r['kind'] ?? self::KIND_LOT);
            if (!in_array($k, self::KINDS, true)) {
                continue; // a kind that is none here is not said to be another
            }
            $out[] = [
                'street' => (string) $r['street'],
                'lot' => (int) $r['lot'],
                'kind' => $k,
                'room' => (int) $r['room'],
                'paid' => (int) ($r['paid'] ?? 0),
                'homeHouse' => $k === self::KIND_LOT && (int) ($r['home_house'] ?? 0) === 1,
                'showName' => (int) ($r['show_name'] ?? 1) !== 0,
                'name' => (string) ($r['lot_name'] ?? ''),
                'treeStyle' => self::picked($k, $r['tree_style'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Server-authoritative extra abode slot unlocks held by a player (I502).
     *
     * @return array{bonus: int, tiers: list<int>}
     */
    public static function unlockedTiersOf(Db $db, int $id): array
    {
        if ($id <= 0) {
            return ['bonus' => 0, 'tiers' => []];
        }
        $u = $db->table(self::UNLOCKS);
        try {
            $rows = $db->rows("SELECT tier, slots FROM {$u} WHERE user_id = ? ORDER BY tier ASC", [$id]);
        } catch (\mysqli_sql_exception) {
            return ['bonus' => 0, 'tiers' => []];
        }
        $bonus = 0;
        $tiers = [];
        foreach ($rows as $r) {
            $t = (int) ($r['tier'] ?? 0);
            $s = max(0, (int) ($r['slots'] ?? 0));
            if ($t > 0) {
                $tiers[] = $t;
                $bonus += $s;
            }
        }
        return ['bonus' => $bonus, 'tiers' => $tiers];
    }

    /**
     * PURE (I502, simplified Austin 2026-12-27): slot accounting for a player's holdings and unlocked bonus slots.
     * Three abode kinds: houses (`lot` slot), apartments, and treehouses — everyone gets 1 of each from the start.
     * Everyone starts with 1 house (their home street, whether off-Quarter or placed on 1 Quarter lot). Each estate
     * (`model`) and each extra Quarter lot past the first adds another house and uses 1 extra abode slot.
     * Claiming is allowed iff:
     *   - Quarter lot (`lot`): 0 Quarter lots held yet (places your starter house) OR $bonusRemaining > 0
     *   - Estate (`model`): $bonusRemaining > 0 (always an additional house beyond your starter house)
     *   - Apartment / treehouse: 0 held yet OR $bonusRemaining > 0
     *
     * @param list<array<string, mixed>|string> $rows
     * @param list<int>|null $unlockedTiers
     * @return array<string, mixed>
     */
    public static function slotSummary(array $rows, int $bonusUnlocked = 0, ?array $unlockedTiers = null): array
    {
        $lotRows = 0;
        $hasLot0 = false;
        $extraLots = 0;
        $sawLotRoom = false;
        $modelRows = 0;
        $counts = [self::KIND_LOT => 0, self::KIND_APARTMENT => 0, self::KIND_TREEHOUSE => 0];
        foreach ($rows as $r) {
            $kind = is_array($r) ? (string) ($r['kind'] ?? self::KIND_LOT) : (string) $r;
            if ($kind === self::KIND_LOT) {
                $lotRows++;
                if (is_array($r) && array_key_exists('room', $r)) {
                    $sawLotRoom = true;
                    if ((int) $r['room'] > 0) {
                        $extraLots++;
                    } else {
                        $hasLot0 = true;
                    }
                }
            } elseif ($kind === self::KIND_MODEL) {
                $modelRows++;
            } elseif ($kind === self::KIND_APARTMENT || $kind === self::KIND_TREEHOUSE) {
                $counts[$kind]++;
            }
        }
        // #2071: starter house (off-Quarter or lot room 0) is always 1 house; each room > 0 Quarter lot and each estate adds +1 house.
        $counts[self::KIND_LOT] = ($sawLotRoom ? 1 + $extraLots : max(1, $lotRows)) + $modelRows;
        $bonusUnlocked = max(0, $bonusUnlocked);
        $bonusUsed = 0;
        foreach ($counts as $c) {
            if ($c > 1) {
                $bonusUsed += $c - 1;
            }
        }
        $bonusRemaining = max(0, $bonusUnlocked - $bonusUsed);
        $canClaim = [
            self::KIND_LOT => ($sawLotRoom ? !$hasLot0 : $lotRows === 0) || $bonusRemaining > 0,
            self::KIND_APARTMENT => $counts[self::KIND_APARTMENT] === 0 || $bonusRemaining > 0,
            self::KIND_TREEHOUSE => $counts[self::KIND_TREEHOUSE] === 0 || $bonusRemaining > 0,
            self::KIND_MODEL => $bonusRemaining > 0,
        ];
        $tiers = [];
        foreach (self::UNLOCK_TIERS as $t => $def) {
            $unlocked = $unlockedTiers !== null
                ? in_array($t, $unlockedTiers, true)
                : ($t === 1 ? $bonusUnlocked >= 1 : $bonusUnlocked >= 3);
            $tiers[] = [
                'tier' => $t,
                'id' => $def['id'],
                'slots' => $def['slots'],
                'price' => $def['price'],
                'quest' => $def['quest'],
                'minLevel' => $def['minLevel'],
                'unlocked' => $unlocked,
            ];
        }
        return [
            'base' => [self::KIND_LOT => 1, self::KIND_APARTMENT => 1, self::KIND_TREEHOUSE => 1],
            'counts' => $counts,
            'totalHeld' => array_sum($counts),
            'totalCapacity' => count(self::SLOTS) + $bonusUnlocked,
            'bonusUnlocked' => $bonusUnlocked,
            'bonusUsed' => $bonusUsed,
            'bonusRemaining' => $bonusRemaining,
            'canClaim' => $canClaim,
            'tiers' => $tiers,
        ];
    }

    /** PURE (I502): validate POST /groddle/v1/quarter/unlock body: {"tier": 1|2, "op": "deed-<16 hex>"}. */
    public static function unlockCall(mixed $body): ?array
    {
        if (!is_array($body)) {
            return null;
        }
        $tier = $body['tier'] ?? null;
        $op = $body['op'] ?? null;
        if (!is_int($tier) || !isset(self::UNLOCK_TIERS[$tier])) {
            return null;
        }
        if (!is_string($op) || preg_match('/^deed-[0-9a-f]{16}$/', $op) !== 1) {
            return null;
        }
        return ['tier' => $tier, 'op' => $op];
    }

    /** PURE (I502): true when stored playerState lists $questId in systems.quests.completed. */
    public static function hasCompletedQuest(?object $state, string $questId): bool
    {
        $completed = $state?->systems?->quests?->completed ?? null;
        return is_array($completed) && in_array($questId, $completed, true);
    }

    // —— Rules (pure: tests run them through php -r) ——

    /**
     * A claim or a release as the realtime server sends it, checked: null when it is not one.
     *
     * A release may name the street and lot it gives up and the kind ('' when not named).
     *
     * @return array{op: string, id: int, street: string, lot: int, kind: string}|null
     */
    public static function call(mixed $body, bool $claim): ?array
    {
        if (!is_array($body)) {
            return null;
        }
        $op = $body['op'] ?? null;
        $id = $body['id'] ?? null;
        if (!is_string($op) || preg_match('/^quarter-[0-9a-f]{16}$/', $op) !== 1 || !is_int($id) || $id <= 0) {
            return null;
        }
        $street = $body['street'] ?? null;
        $lot = $body['lot'] ?? null;
        $place = is_string($street) && preg_match('/^G[A-Z0-9]{12,14}$/', $street) === 1 && is_int($lot) && $lot >= 100 && $lot <= 9999;
        if (!$claim) {
            $kind = $body['kind'] ?? '';
            if ($kind !== '' && !in_array($kind, self::KINDS, true)) {
                return null;
            }
            return ['op' => $op, 'id' => $id, 'street' => $place ? $street : '', 'lot' => $place ? $lot : 0, 'kind' => $kind];
        }
        if (!$place) {
            return null;
        }
        return ['op' => $op, 'id' => $id, 'street' => $street, 'lot' => $lot, 'kind' => ''];
    }

    /**
     * A move as the realtime server sends it, checked: a claim's fields and the home moved out of; null when it
     * is not one, or when both are the same place.
     *
     * @return array{op: string, id: int, street: string, lot: int, fromStreet: string, fromLot: int}|null
     */
    public static function moveCall(mixed $body): ?array
    {
        $to = self::call($body, true);
        $from = is_array($body) ? self::call(['street' => $body['fromStreet'] ?? null, 'lot' => $body['fromLot'] ?? null] + $body, true) : null;
        if ($to === null || $from === null || ($to['street'] === $from['street'] && $to['lot'] === $from['lot'])) {
            return null;
        }
        return ['op' => $to['op'], 'id' => $to['id'], 'street' => $to['street'], 'lot' => $to['lot'], 'fromStreet' => $from['street'], 'fromLot' => $from['lot']];
    }

    /**
     * The shape of the home behind a lot, from its block's street JSON: homes of one shape have the same rooms, so
     * what stands in one stands in the other (the game's js/home-move.js homeShape reads the same). Every Quarter
     * lot leads to its owner's own home street: one shape. An apartment is a tower's or a Bottletree building's
     * (`quarter.single`); a treehouse hangs or stands on the ground (its lot's own style); a model home is its
     * layout's. '' for no such lot, or a kind that is none here.
     */
    public static function shapeOf(mixed $street, int $lot): string
    {
        if (!in_array($lot, self::lotsOf($street), true)) {
            return '';
        }
        return match (self::kindOf($street)) {
            self::KIND_APARTMENT => ($street['quarter']['single'] ?? false) === true ? 'apartment-bog' : 'apartment-tower',
            self::KIND_TREEHOUSE => in_array(self::lotStyle($street, $lot), self::GROUND_TREE_STYLES, true) ? 'treehouse-ground' : 'treehouse-hanging',
            self::KIND_MODEL => '',
            self::KIND_LOT => 'lot',
            default => '',
        };
    }

    /**
     * pols_canBuy for one lot: null when $me may claim $lot, else why ('lot' not on the block,
     * 'taken' owned by another, 'have' a home in the block's slot already (one of each), 'currants' fewer than its $price (no_money,
     * inc_pols.js 38-43), 'newxp' in the tutorial, 'no_home' no home street for the front to lead
     * to). $owner is who holds $lot (0: nobody); $mine the lot $me holds anywhere (0: none);
     * $currants what $me's ledger holds. The game (js/quarter.js judgeClaim) checks the same, and the
     * server all but the currants (it keeps no purses).
     *
     * @param list<int> $all the block's lots
     */
    public static function judgeClaim(array $all, int $lot, int $owner, int $me, int $mine, bool $hasHome, bool $tutorial, int $currants = PHP_INT_MAX, int $price = 0, bool $soon = false, int $bonusRemaining = 0): ?string
    {
        if (!in_array($lot, $all, true)) {
            return 'lot';
        }
        // A block kept for something new (soonOf) sells nothing, as the game's and the server's closed block.
        if ($soon) {
            return 'closed';
        }
        if ($owner !== 0 && $owner !== $me) {
            return 'taken';
        }
        if ($owner === $me) {
            return null;
        }
        if ($mine !== 0 && $bonusRemaining <= 0) {
            return 'have';
        }
        if ($currants < $price) {
            return 'currants';
        }
        if ($tutorial) {
            return 'newxp';
        }
        if (!$hasHome) {
            return 'no_home';
        }
        return null;
    }

    /** The words of a refusal. $kind: the home asked for; $held: for 'have', the kind of the one in its slot where that is another. */
    public static function text(string $why, string $kind = self::KIND_LOT, string $held = ''): string
    {
        return match ($why) {
            'taken' => self::TEXT_TAKEN,
            'have' => $kind === self::KIND_MODEL && $held === HomeKinds::HOUSE
                ? self::TEXT_NEED_SLOT_MODEL
                : ($held !== '' && $held !== $kind ? sprintf(self::TEXT_HAVE_OTHER, HomeKinds::aNoun($held), HomeKinds::aNoun($kind)) : match ($kind) {
                    self::KIND_APARTMENT => self::TEXT_HAVE_APARTMENT,
                    self::KIND_TREEHOUSE => self::TEXT_HAVE_TREEHOUSE,
                    self::KIND_MODEL => self::TEXT_HAVE_MODEL,
                    default => self::TEXT_HAVE,
                }),
            'which' => self::TEXT_WHICH,
            'currants' => self::TEXT_CURRANTS,
            // The kind asked for ('' or a lot: the Quarter's words, as before the other kinds).
            'none' => match ($kind) {
                self::KIND_APARTMENT => self::TEXT_NO_APARTMENT,
                self::KIND_TREEHOUSE => self::TEXT_NO_TREEHOUSE,
                self::KIND_MODEL => self::TEXT_NO_MODEL,
                default => self::TEXT_NONE,
            },
            'unlisted' => self::TEXT_UNLISTED,
            'shape' => self::TEXT_SHAPE,
            'closed' => self::TEXT_SOON,
            'newxp' => Neighbours::TEXT_NEWXP_US,
            'no_home' => Neighbours::TEXT_NO_HOME,
            default => self::TEXT_LOT,
        };
    }

    /**
     * A block's lot numbers from its street JSON (`quarter.lots[].lot`), or none.
     *
     * @return list<int>
     */
    public static function lotsOf(mixed $street): array
    {
        $rows = is_array($street) && is_array($street['quarter']['lots'] ?? null) ? $street['quarter']['lots'] : [];
        $out = [];
        foreach ($rows as $row) {
            $lot = is_array($row) ? ($row['lot'] ?? null) : null;
            if (is_int($lot) && $lot >= 100 && $lot <= 9999 && !in_array($lot, $out, true)) {
                $out[] = $lot;
            }
        }
        return $out;
    }

    /** True for a block kept for something new: its street JSON's `quarter.soon` is true (Austin 2026-12-12). */
    public static function soonOf(mixed $street): bool
    {
        return is_array($street) && is_array($street['quarter'] ?? null) && ($street['quarter']['soon'] ?? null) === true;
    }

    /**
     * A block's kind of home from its street JSON: what `quarter.kind` says ('model' for the model homes), and with none
     * (every block from before it) by `quarter.style`: 'apartment' for a tower floor, 'treehouse' for a Doon Way
     * Treehouses block, else 'lot'. Null for a `quarter.kind` this site does not know: nothing is sold or shown there, and
     * it is never read as a lot.
     */
    public static function kindOf(mixed $street): ?string
    {
        $q = is_array($street) && is_array($street['quarter'] ?? null) ? $street['quarter'] : [];
        if (array_key_exists('kind', $q)) {
            return in_array($q['kind'], self::KINDS, true) ? $q['kind'] : null;
        }
        return match ($q['style'] ?? '') {
            'apartment' => self::KIND_APARTMENT,
            'treehouse' => self::KIND_TREEHOUSE,
            default => self::KIND_LOT,
        };
    }

    /** A model block's layout from its street JSON (`quarter.layout`: "alakol-large", "alakol-medium"), checked for shape, or ''. */
    public static function layoutOf(mixed $street): string
    {
        $layout = is_array($street) && is_array($street['quarter'] ?? null) ? ($street['quarter']['layout'] ?? null) : null;
        return is_string($layout) && preg_match('/^[a-z0-9-]{1,32}$/D', $layout) === 1 ? $layout : '';
    }

    /**
     * What a lot costs, from its block's street JSON: the lot's own `price` where it has one, else the
     * block's (`quarter.price`, inc_data_pols_prod.js's template, cited by `quarter.pol`). Null when the
     * street names none, or one that is not whole or is over PRICE_MAX: such a home is not sold, where it
     * once cost 0.
     */
    public static function priceOf(mixed $street, int $lot): ?int
    {
        $q = is_array($street) && is_array($street['quarter'] ?? null) ? $street['quarter'] : [];
        $price = $q['price'] ?? null;
        foreach (is_array($q['lots'] ?? null) ? $q['lots'] : [] as $row) {
            if (is_array($row) && ($row['lot'] ?? null) === $lot && array_key_exists('price', $row)) {
                $price = $row['price'];
            }
        }
        return is_int($price) && $price >= 0 && $price <= self::PRICE_MAX ? $price : null;
    }

    /** pols_sellHouse: what selling a home bought for $paid brings back, floor($paid * 0.8), or its kind's own share (HomeKinds::sellBack: a model home's is half). Null for a kind that is none here. */
    public static function sellBack(int $paid, string $kind = self::KIND_LOT): ?int
    {
        return HomeKinds::sellBack($kind, $paid);
    }

    /**
     * One front as the game draws it: the owner's house style (`homeHouse` true: the lot's own house, else
     * their `house`; Austin 2026-12-05) and their sign (#807). @return array<string, mixed>
     */
    public static function front(int $lot, int $id, string $name, ?array $house, string $style, bool $homeHouse = false, bool $showName = true, string $lotName = ''): array
    {
        return ['lot' => $lot, 'owner' => ['id' => $id, 'name' => $name], 'house' => $house, 'style' => $style, 'homeHouse' => $homeHouse] + self::lookOut($showName, $lotName);
    }

    /**
     * Whether `me` may read the name of `owner`, who holds a place with show_name `showName`: always while it is shown;
     * hidden, the owner alone (Austin 2027-01-01, #2321: "only the owner sees it"; from 2026-12-01 a holder of the
     * place's key and a buddy read it too).
     */
    public static function nameShownTo(int $owner, int $me, bool $showName): bool
    {
        return $showName || ($me > 0 && $owner === $me);
    }

    /** Whether `me` holds the key to that home of `owner`'s (a Quarter lot leads to the house, any other home to itself). */
    private static function keyed(Db $db, int $owner, int $me, string $kind, int $room): bool
    {
        return Neighbours::keyIn($db, $owner, $me, $kind === self::KIND_LOT && $room === 0 ? Neighbours::PLACE_HOUSE : Neighbours::placeName($kind, $room));
    }

    /**
     * Whether the owner of `kind` keeps their name shown there (no row: shown, the default): the home with that room, else
     * their first. A room past the first that nobody holds answers as a hidden one does, so asking tells nothing of either.
     */
    public static function showsName(Db $db, int $owner, string $kind, int $room = 0): bool
    {
        if ($room > 0) {
            return (int) $db->value('SELECT show_name FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ? AND kind = ? AND room = ?', [$owner, $kind, $room]) === 1;
        }
        $v = $db->value('SELECT show_name FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ? AND kind = ? ORDER BY room ASC, claimed_at ASC, street ASC, lot ASC LIMIT 1', [$owner, $kind]);
        return $v === null || (int) $v !== 0;
    }

    /**
     * A front for one who may not read its owner's name: no name, `hidden` says so, and in place of the
     * player's number the lot's stand-in (Austin 2026-12-24), which says nothing the lot itself does not.
     *
     * @param array<string, mixed> $front
     * @return array<string, mixed>
     */
    public static function withoutName(array $front, string $street): array
    {
        $front['owner'] = ['id' => self::standIn($street, (int) $front['lot']), 'name' => null, 'hidden' => true];
        return $front;
    }

    /**
     * PURE: the number a hidden lot is told by, made of its street and lot alone, so the game (an older one
     * too: it drops a row without a number) still has one to ask for the visit with. Far above any player's
     * number and exact in the game's JS. The realtime server makes the same (quarter_hidden.go quarterStandIn).
     */
    public static function standIn(string $street, int $lot): int
    {
        return self::STAND_IN + crc32($street) * 10000 + $lot;
    }

    /** PURE: whether a number asked about is a hidden lot's stand-in, never a player's. */
    public static function isStandIn(int $id): bool
    {
        return $id > self::STAND_IN;
    }

    /** The player a number means: themself, or for a lot's stand-in whoever holds that lot now (0: nobody). */
    public static function ownerOf(Db $db, int $id): int
    {
        return self::isStandIn($id) ? (int) (self::standInRow($db, $id)['user_id'] ?? 0) : $id;
    }

    /** Whether `me`, asking by a lot's stand-in, may not be told who holds it (nameShownTo, by that lot's own setting). */
    public static function standInHides(Db $db, int $id, int $me): bool
    {
        $row = self::isStandIn($id) ? self::standInRow($db, $id) : null;
        return $row !== null && !self::nameShownTo((int) $row['user_id'], $me, (int) $row['show_name'] !== 0);
    }

    /** The claimed lot a stand-in means, or null. @return array<string, mixed>|null */
    private static function standInRow(Db $db, int $id): ?array
    {
        $rest = $id - self::STAND_IN;
        return $db->row('SELECT user_id, kind, show_name, room FROM ' . $db->table(self::TABLE) . ' WHERE lot = ? AND CRC32(street) = ? LIMIT 1', [$rest % 10000, intdiv($rest, 10000)]);
    }

    /** #807: a lot's sign as the game reads it. @return array{showName: bool, name: string} */
    public static function lookOut(bool $showName, string $lotName): array
    {
        return ['showName' => $showName, 'name' => $lotName];
    }

    /** #807, #1320: a name as typed, NFC-normalized with straight apostrophes and runs of whitespace collapsed. */
    public static function cleanLotName(string $name): string
    {
        if ($name !== '' && mb_check_encoding($name, 'UTF-8') && class_exists(\Normalizer::class)) {
            $norm = \Normalizer::normalize($name, \Normalizer::FORM_C);
            if ($norm !== false) {
                $name = $norm;
            }
        }
        $name = str_replace(["\u{2018}", "\u{2019}"], "'", $name);
        return trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    }

    /** #807: why a lot can't have this name ('' clears it), or null: the game's lotNameProblem, a character name's word filter. */
    public static function lotNameProblem(string $name): ?string
    {
        $name = self::cleanLotName($name);
        if ($name === '') {
            return null;
        }
        if (mb_strlen($name, 'UTF-8') > self::LOT_NAME_MAX || preg_match(self::LOT_NAME, $name) !== 1 || preg_match('/[\p{L}\p{N}]/u', $name) !== 1) {
            return self::TEXT_LOT_NAME;
        }
        return WordFilter::has($name) ? WordFilter::NAME_REFUSED : null;
    }

    /**
     * #807: a sign change as the game sends it ({"showName"?: bool, "name"?: string, "homeHouse"?: bool: the
     * lot's own house as the owner's house style}), checked: the columns it sets and null, or null and why.
     * A "look" (the per-lot look, gone 2026-12-05) from an older game is ignored.
     *
     * @return array{change: array<string, string|int>|null, why: string|null}
     */
    public static function lookChange(mixed $body): array
    {
        $bad = ['change' => null, 'why' => self::TEXT_LOOK];
        if (!is_array($body)) {
            return $bad;
        }
        $change = [];
        if (array_key_exists('showName', $body)) {
            if (!is_bool($body['showName'])) {
                return $bad;
            }
            $change['show_name'] = $body['showName'] ? 1 : 0;
        }
        if (array_key_exists('homeHouse', $body)) {
            if (!is_bool($body['homeHouse'])) {
                return $bad;
            }
            $change['home_house'] = $body['homeHouse'] ? 1 : 0;
        }
        if (array_key_exists('treeStyle', $body)) {
            // Lane treestyle: a treehouse's style, one of TREE_STYLES, or a snow home's house, or '' for the lot's own (lookRequest: of its kind).
            if (!is_string($body['treeStyle']) || ($body['treeStyle'] !== '' && self::treeStyle($body['treeStyle']) === '' && self::picked(self::KIND_MODEL, $body['treeStyle']) === '')) {
                return $bad;
            }
            $change['tree_style'] = $body['treeStyle'];
        }
        if (array_key_exists('name', $body)) {
            if (!is_string($body['name'])) {
                return $bad;
            }
            $why = self::lotNameProblem($body['name']);
            if ($why !== null) {
                return ['change' => null, 'why' => $why];
            }
            $change['lot_name'] = self::cleanLotName($body['name']);
        }
        return $change === [] ? $bad : ['change' => $change, 'why' => null];
    }

    /**
     * #854: a look request as the game sends it: lookChange's fields plus "kind" ("lot", the default,
     * "apartment", "treehouse" or "model"). An apartment's door, a treehouse and a model home carry their owner's name
     * only, so for them only showName and a picked look (`treeStyle`, PICK_KINDS) may change (a name or a house style is refused). @return array{kind: string, change: array<string, string|int>|null, why: string|null}
     */
    public static function lookRequest(mixed $body): array
    {
        $kind = is_array($body) && array_key_exists('kind', $body) ? $body['kind'] : self::KIND_LOT;
        if (!in_array($kind, self::SIGN_KINDS, true)) {
            return ['kind' => self::KIND_LOT, 'change' => null, 'why' => self::TEXT_LOOK];
        }
        $target = [];
        if (is_array($body) && (array_key_exists('street', $body) || array_key_exists('lot', $body))) {
            $street = $body['street'] ?? null;
            $lot = $body['lot'] ?? null;
            if (!is_string($street) || preg_match('/^G[A-Z0-9]{12,14}$/', $street) !== 1 || !is_int($lot) || $lot < 100 || $lot > 9999) {
                return ['kind' => $kind, 'change' => null, 'why' => self::TEXT_LOOK];
            }
            $target = ['street' => $street, 'lot' => $lot];
        }
        if ($kind !== self::KIND_LOT && (array_key_exists('name', $body) || array_key_exists('homeHouse', $body))) {
            return ['kind' => $kind, 'change' => null, 'why' => self::TEXT_LOOK];
        }
        // Lane treestyle: only a treehouse and a home on the snowy block have a look to pick, each its own kind's.
        if (array_key_exists('treeStyle', (array) $body) && (!in_array($kind, self::PICK_KINDS, true) || ($body['treeStyle'] !== '' && self::picked($kind, $body['treeStyle']) === ''))) {
            return ['kind' => $kind, 'change' => null, 'why' => self::TEXT_LOOK];
        }
        $read = self::lookChange(is_array($body) ? array_diff_key($body, ['kind' => true, 'street' => true, 'lot' => true]) : $body);
        return ['kind' => $kind] + $target + $read;
    }

    // —— Storage ——

    /**
     * I502: atomic hard-earned extra abode slot unlock (Tier 1: +1 slot, 25k currants + quest real_estate_deed_1
     * + level 25; Tier 2: +2 slots, 75k currants + Tier 1 + quest real_estate_deed_2 + level 35).
     * Idempotent by op: replaying the same op for the same user & tier answers settled without double-charging.
     *
     * @return array<string, mixed>
     */
    private function unlock(int $id, int $tier, string $op, ?object $state, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $u = $db->table(self::UNLOCKS);
        $users = $db->table('users');
        // Serialize concurrent unlocks and claims for this player.
        $db->row("SELECT ID FROM {$users} WHERE ID = ? FOR UPDATE", [$id]);
        $unlockRows = $db->rows("SELECT tier, slots, paid, op FROM {$u} WHERE user_id = ? ORDER BY tier ASC FOR UPDATE", [$id]);
        $myLots = $db->rows("SELECT street, lot, kind FROM {$t} WHERE user_id = ? FOR UPDATE", [$id]);

        $bonus = 0;
        $tiers = [];
        $byTier = [];
        foreach ($unlockRows as $r) {
            $rt = (int) $r['tier'];
            $tiers[] = $rt;
            $bonus += max(0, (int) $r['slots']);
            $byTier[$rt] = $r;
        }
        // By reference: the settled answer is asked for after the new deed is added below (an arrow function copies them here).
        $summary = static function () use ($myLots, &$bonus, &$tiers): array {
            return self::slotSummary($myLots, $bonus, $tiers);
        };

        // Idempotent replay by exact op for this user + tier.
        if (isset($byTier[$tier]) && (string) $byTier[$tier]['op'] === $op) {
            return [
                'status' => 'settled',
                'tier' => $tier,
                'slotsAdded' => (int) $byTier[$tier]['slots'],
                'currants' => (int) $byTier[$tier]['paid'],
                'op' => $op,
                'already' => true,
                'slots' => $summary(),
            ];
        }
        // Op already used by another user or for a different tier.
        $existingOp = $db->row("SELECT user_id, tier FROM {$u} WHERE op = ? FOR UPDATE", [$op]);
        if ($existingOp !== null) {
            return ['status' => 'refused', 'why' => 'op', 'text' => self::TEXT_UNLOCK_OP, 'slots' => $summary()];
        }
        if (isset($byTier[$tier])) {
            return ['status' => 'refused', 'why' => 'already', 'text' => self::TEXT_UNLOCK_ALREADY, 'slots' => $summary()];
        }

        $def = self::UNLOCK_TIERS[$tier];
        if ($def['requiresTier'] > 0 && !isset($byTier[$def['requiresTier']])) {
            return ['status' => 'refused', 'why' => 'prereq', 'text' => self::TEXT_UNLOCK_PREREQ, 'slots' => $summary()];
        }
        if (Neighbours::inTutorial($state)) {
            return ['status' => 'refused', 'why' => 'newxp', 'text' => Neighbours::TEXT_NEWXP_US, 'slots' => $summary()];
        }
        if (!Neighbours::hasHome($state)) {
            return ['status' => 'refused', 'why' => 'no_home', 'text' => Neighbours::TEXT_NO_HOME, 'slots' => $summary()];
        }
        if (!self::hasCompletedQuest($state, $def['quest'])) {
            $qText = $tier === 1 ? self::TEXT_UNLOCK_QUEST_1 : self::TEXT_UNLOCK_QUEST_2;
            return ['status' => 'refused', 'why' => 'quest', 'text' => $qText, 'slots' => $summary()];
        }
        if (Neighbours::level($state) < $def['minLevel']) {
            $lText = $tier === 1 ? self::TEXT_UNLOCK_LEVEL_1 : self::TEXT_UNLOCK_LEVEL_2;
            return ['status' => 'refused', 'why' => 'level', 'text' => $lText, 'slots' => $summary()];
        }

        $price = (int) $def['price'];
        $purse = Ledger::fromSeams($this->minn)->lock($id, $now)['currants'];
        if ($purse < $price) {
            return ['status' => 'refused', 'why' => 'currants', 'text' => self::TEXT_CURRANTS, 'slots' => $summary()];
        }
        $paid = (new LedgerProject($this->minn))->settle($op, $id, ['items' => [], 'currants' => $price], ['items' => [], 'currants' => 0], $now);
        if ($paid['status'] !== 'settled') {
            return ['status' => 'refused', 'why' => 'currants', 'text' => self::TEXT_CURRANTS, 'slots' => $summary()];
        }
        $db->execute(
            "INSERT INTO {$u} (user_id, tier, slots, paid, op, unlocked_at) VALUES (?, ?, ?, ?, ?, ?)",
            [$id, $tier, $def['slots'], $price, $op, gmdate('Y-m-d H:i:s', $now)]
        );
        $tiers[] = $tier;
        sort($tiers);
        $bonus += $def['slots'];
        return [
            'status' => 'settled',
            'tier' => $tier,
            'slotsAdded' => $def['slots'],
            'currants' => $price,
            'op' => $op,
            'slots' => $summary(),
        ];
    }

    /**
     * The claim, in one transaction: an op asked before answers as it did; else pols_canBuy against
     * the locked rows, unlocked abode slots, and the locked ledger, then the lot's row (PRIMARY KEY
     * street+lot prevents double-claim of the same lot, and FOR UPDATE locking all of the player's
     * holdings + unlocks prevents racing claims from exceeding bonusUnlocked) and the price out of
     * the ledger (LedgerProject::settle). A refusal writes nothing.
     *
     * @return array{status: string, why?: string, text?: string, lot?: int, currants?: int, room?: int}
     */
    private function claim(array $call, array $all, ?int $price, bool $hasHome, bool $tutorial, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $u = $db->table(self::UNLOCKS);
        $users = $db->table('users');
        $asked = $this->asked($call['op'], $call['id'], 'claim');
        if ($asked !== null) {
            $room = (int) ($db->value("SELECT room FROM {$t} WHERE user_id = ? AND street = ? AND lot = ?", [$call['id'], $asked['street'], $asked['lot']]) ?? 0);
            return ['status' => 'settled', 'lot' => $asked['lot'], 'currants' => $asked['currants'], 'room' => $room];
        }
        // A block of a kind this site does not know sells nothing (E2): it was once read as a lot.
        if ($call['kind'] === null) {
            return $all === [] ? ['status' => 'refused', 'why' => 'lot', 'text' => self::TEXT_LOT] : ['status' => 'refused', 'why' => 'closed', 'text' => self::TEXT_UNPRICED];
        }
        // Serialize concurrent claims/releases/unlocks for this player even when they currently hold 0 rows.
        $db->row("SELECT ID FROM {$users} WHERE ID = ? FOR UPDATE", [$call['id']]);
        $myRows = $db->rows("SELECT street, lot, kind, room FROM {$t} WHERE user_id = ? FOR UPDATE", [$call['id']]);
        $unlockRows = $db->rows("SELECT tier, slots FROM {$u} WHERE user_id = ? FOR UPDATE", [$call['id']]);
        $held = $db->row("SELECT user_id, room FROM {$t} WHERE street = ? AND lot = ? FOR UPDATE", [$call['street'], $call['lot']]);
        $owner = $held === null ? 0 : (int) $held['user_id'];

        $bonusUnlocked = 0;
        $unlockedTiers = [];
        foreach ($unlockRows as $ur) {
            $unlockedTiers[] = (int) $ur['tier'];
            $bonusUnlocked += max(0, (int) $ur['slots']);
        }
        $slots = self::slotSummary($myRows, $bonusUnlocked, $unlockedTiers);
        // Any other home of this kind the caller already holds elsewhere (told apart by street + lot).
        // Everyone starts with 1 house (their home street): a 1st Quarter lot places that house in a Quarter
        // (no extra slot needed), while any estate adds another house and always requires an extra abode slot.
        $other = 0;
        $otherKind = '';
        foreach ($myRows as $mine) {
            if ((string) $mine['kind'] === $call['kind'] && !((string) $mine['street'] === $call['street'] && (int) $mine['lot'] === $call['lot'])) {
                $other = (int) $mine['lot'];
                $otherKind = (string) $mine['kind'];
                break;
            }
        }
        if ($call['kind'] === self::KIND_MODEL && $other === 0) {
            $other = 1;
            $otherKind = HomeKinds::HOUSE;
        }
        $bonusRemaining = (int) $slots['bonusRemaining'];
        $soon = ($call['soon'] ?? false) === true;
        if (in_array($call['lot'], $all, true) && !$soon && $owner !== $call['id'] && $price === null) {
            return ['status' => 'refused', 'why' => 'closed', 'text' => self::TEXT_UNPRICED]; // E1: no price is no sale, never a free home
        }
        $why = self::judgeClaim($all, $call['lot'], $owner, $call['id'], $other, $hasHome, $tutorial, PHP_INT_MAX, 0, $soon, $bonusRemaining);
        if ($why === null && $owner !== $call['id'] && $price > 0) {
            // pols_canBuy no_money, against the ledger locked for the rest of the transaction.
            $purse = Ledger::fromSeams($this->minn)->lock($call['id'], $now)['currants'];
            $why = self::judgeClaim($all, $call['lot'], $owner, $call['id'], $other, $hasHome, $tutorial, $purse, $price, $soon, $bonusRemaining);
        }
        if ($why !== null) {
            return ['status' => 'refused', 'why' => $why, 'text' => self::text($why, $call['kind'], $otherKind)];
        }
        if ($owner === $call['id']) {
            $this->record($call['op'], $call['id'], 'claim', $call['street'], $call['lot'], 0, $now);
            return ['status' => 'settled', 'lot' => $call['lot'], 'currants' => 0, 'room' => (int) $held['room']];
        }
        // #1746: a room of its own, the first number free among the caller's homes of the kind (locked above).
        $room = self::roomFor($myRows, $call['kind']);
        if ($room === null) {
            return ['status' => 'refused', 'why' => 'have', 'text' => self::text('have', $call['kind'])];
        }
        // PRIMARY KEY (street, lot) holds one owner per lot if two claims race past the reads above.
        $made = $db->execute("INSERT IGNORE INTO {$t} (street, lot, user_id, kind, claimed_at, paid, room) VALUES (?, ?, ?, ?, ?, ?, ?)", [$call['street'], $call['lot'], $call['id'], $call['kind'], gmdate('Y-m-d H:i:s', $now), $price, $room]);
        if ($made === 0) {
            return ['status' => 'refused', 'why' => 'taken', 'text' => self::TEXT_TAKEN];
        }
        if ($price > 0) {
            $paid = (new LedgerProject($this->minn))->settle($call['op'], $call['id'], ['items' => [], 'currants' => $price], ['items' => [], 'currants' => 0], $now);
            if ($paid['status'] !== 'settled') {
                // Checked above under the same lock; never leave a lot nobody paid for.
                $db->execute("DELETE FROM {$t} WHERE user_id = ? AND street = ? AND lot = ?", [$call['id'], $call['street'], $call['lot']]);
                return ['status' => 'refused', 'why' => 'currants', 'text' => self::TEXT_CURRANTS];
            }
        }
        $this->clearRoom($call['id'], $call['kind'], $room); // what a home given up before this was cleared left under the number
        $this->record($call['op'], $call['id'], 'claim', $call['street'], $call['lot'], $price, $now);
        return ['status' => 'settled', 'lot' => $call['lot'], 'currants' => $price, 'room' => $room];
    }

    /**
     * The release, in one transaction: an op asked before answers as it did; else the exact row
     * goes (by street+lot when named, else the single matching row of kind or all holdings; multiple
     * matches without street+lot are refused 'which') and floor(paid * 0.8), half for a model home
     * (sellBack), comes back into the ledger (pols_sellHouse), nothing for a lot claimed free.
     *
     * @return array{status: string, why?: string, text?: string, street?: string, lot?: int, currants?: int, room?: int}
     */
    private function release(string $op, int $id, string $kind, string $street, int $lot, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $asked = $this->asked($op, $id, 'release');
        if ($asked !== null) {
            return ['status' => 'settled', 'street' => $asked['street'], 'lot' => $asked['lot'], 'currants' => $asked['currants']];
        }
        // Their save's row first, as a visitor's help locks it (HomeTending::tend): what is picked and what is sold never cross.
        $db->value('SELECT version FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ? FOR UPDATE', [$id]);
        if ($street !== '' && $lot > 0) {
            $rows = $db->rows("SELECT street, lot, paid, kind, room FROM {$t} WHERE user_id = ? AND street = ? AND lot = ? FOR UPDATE", [$id, $street, $lot]);
        } else {
            $rows = $db->rows("SELECT street, lot, paid, kind, room FROM {$t} WHERE user_id = ?" . ($kind !== '' ? ' AND kind = ?' : '') . ' FOR UPDATE', $kind !== '' ? [$id, $kind] : [$id]);
        }
        if ($rows === []) {
            return ['status' => 'refused', 'why' => 'none', 'text' => self::text('none', $kind)];
        }
        if (count($rows) > 1) {
            return ['status' => 'refused', 'why' => 'which', 'text' => in_array(self::KIND_MODEL, array_column($rows, 'kind'), true) ? self::TEXT_WHICH_MODEL : self::TEXT_WHICH];
        }
        $mine = $rows[0];
        $back = self::sellBack((int) $mine['paid'], (string) $mine['kind']);
        if ($back === null) {
            return ['status' => 'refused', 'why' => 'none', 'text' => self::TEXT_LOT]; // a kind that is none here: its share is not known, so it stays theirs
        }
        if (HomeTending::goodsWait($db, $id, (string) $mine['kind'], (int) $mine['room'])) {
            return ['status' => 'refused', 'why' => 'tended', 'text' => self::TEXT_TENDED];
        }
        $this->vacate($op, 'release', $id, $mine, $back, $now);
        return ['status' => 'settled', 'street' => (string) $mine['street'], 'lot' => (int) $mine['lot'], 'currants' => $back, 'room' => (int) $mine['room']];
    }

    /**
     * One home leaves its owner, for release's transaction or putBack's: its row, its keys and door setting, and $back
     * currants into their ledger, once per $op.
     *
     * @param array<string, mixed> $mine the row (street, lot, paid, kind, room), locked
     */
    private function vacate(string $op, string $did, int $id, array $mine, int $back, int $now): void
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $mineStreet = (string) $mine['street'];
        $mineLot = (int) $mine['lot'];
        $mineKind = (string) $mine['kind'];
        // Only that exact holding: never touch another lot, even of the same kind (I502).
        $db->execute("DELETE FROM {$t} WHERE user_id = ? AND street = ? AND lot = ?", [$id, $mineStreet, $mineLot]);
        $this->clearRoom($id, $mineKind, (int) $mine['room']);
        if ($back > 0) {
            $paid = (new LedgerProject($this->minn))->settle($op, $id, ['items' => [], 'currants' => 0], ['items' => [], 'currants' => $back], $now);
            if ($paid['status'] !== 'settled') {
                throw new \RuntimeException("quarter: release {$op} found its trade {$paid['status']}");
            }
        }
        $this->record($op, $id, $did, $mineStreet, $mineLot, $back, $now);
    }

    /**
     * Nothing kept by a home's number goes on to the next home with it (Austin 2026-12-26: "Doing something in one house
     * shouldn't affect the other house"), so it goes when the home is given up, and again when one is bought:
     * - every key to it (pols_sellHouse acl_keys_remove_all_keys, inc_pols.js 161); their other homes keep theirs (I772).
     * - its door setting (PlaceAccess, #1746), so the next starts as knock.
     * - the help still waiting in its garden (HomeTending) and on its trees and animals (HomeYard). Dropped: the owner's
     *   game packs the home as it stands there, with the help it has taken, and finds no garden for the rest. Never a pick
     *   or a planting, which move goods: release waits for those, and putBack does them to the save.
     * A let-in from before is told by its time (Neighbours::letInNow), and a cabinet's move settles out of or into the pack
     * (LedgerBoxes::ofBefore). Nothing for a Quarter lot, which leads to the house.
     */
    public function clearRoom(int $id, string $kind, int $room): void
    {
        $place = Neighbours::placeName($kind, $room);
        if ($place === '') {
            return;
        }
        $db = $this->minn->db;
        // I1277: machines standing there go back to their owner, and what waits in them to whoever made it.
        (new HomeMachines($this->minn))->giveBack($id, $kind, $room);
        Neighbours::dropHomeKeys($db, $id, $kind, $room);
        PlaceAccess::forget($db, $id, $place);
        foreach (HomeTending::yardsOf($kind, $room) as $yard) {
            $db->execute('DELETE FROM ' . $db->table(HomeTending::TABLE) . ' WHERE owner_id = ? AND yard = ?', [$id, $yard]);
        }
        $prefix = HomeKinds::things($kind, $room) . '%';
        $db->execute('DELETE FROM ' . $db->table(HomeYard::TABLE) . ' WHERE owner_id = ? AND target LIKE ?', [$id, $prefix]);
        $db->execute('DELETE FROM ' . $db->table(HomeYard::STOCK) . ' WHERE owner_id = ? AND target LIKE ?', [$id, $prefix]);
    }

    /**
     * The model homes (on $street, else everywhere) whose owner was deleted NAME_HOLD ago and never brought back, back on
     * sale (Austin 2026-12-26; the class note). Each in a transaction of its own, its op made of the claim itself, so
     * two requests at once give one back once. The half goes into that character's ledger and, in the same
     * transaction, into their stored save: a deleted character
     * loads no save, and what they are owed stands in it when they come back.
     */
    private function putBack(int $now, string $street = ''): void
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $logins = new Logins($db);
        $rows = $db->rows("SELECT street, lot, user_id FROM {$t} WHERE kind = ?" . ($street !== '' ? ' AND street = ?' : ''), $street !== '' ? [self::KIND_MODEL, $street] : [self::KIND_MODEL]);
        $gone = $logins->released(array_map(static fn (array $r): int => (int) $r['user_id'], $rows), $now);
        foreach ($rows as $r) {
            $id = (int) $r['user_id'];
            if (!in_array($id, $gone, true)) {
                continue;
            }
            $work = function () use ($db, $t, $logins, $id, $r, $now): void {
                // Asked again under lock: the character may be coming back at this moment (Logins::restore waits for it).
                if (!$logins->homeReleased($id, $now)) {
                    return;
                }
                $saves = $db->table(MultiplayerSave::TABLE);
                $save = SaveShape::decode((string) ($db->value("SELECT data FROM {$saves} WHERE user_id = ? FOR UPDATE", [$id]) ?? ''));
                $mine = $db->row("SELECT street, lot, paid, kind, room, claimed_at FROM {$t} WHERE user_id = ? AND street = ? AND lot = ? AND kind = ? FOR UPDATE", [$id, $r['street'], $r['lot'], self::KIND_MODEL]);
                if ($mine === null) {
                    return; // another request has just done it
                }
                $op = 'quarter-' . substr(hash('sha256', "deleted {$mine['street']} {$mine['lot']} {$id} {$mine['claimed_at']}"), 0, 16);
                $entries = $save === null ? [] : array_filter((array) $save->entries, 'is_string');
                $tended = HomeTending::intoSave($db, $id, self::KIND_MODEL, (int) $mine['room'], $entries);
                $this->vacate($op, 'deleted', $id, $mine, (int) self::sellBack((int) $mine['paid'], self::KIND_MODEL), $now);
                if ($save === null) {
                    return;
                }
                $caught = Ledger::fromSeams($this->minn)->catchUp($id, $tended, $now);
                if ($caught['changed'] || $tended !== $entries) {
                    // Its own time stays (when they last played); the copy is nobody's page (MultiplayerSave::read).
                    $db->execute("UPDATE {$saves} SET data = ?, level = ?, version = version + 1, writer = '', seq = 0 WHERE user_id = ?", [SaveShape::encode(SaveShape::with($save, $caught['entries'])), MultiplayerSave::levelOf($caught['entries']), $id]);
                }
            };
            try {
                Ledger::atomically($db, $work);
            } catch (\Throwable $e) {
                // Nothing of it happened (the transaction): the block still answers, and the next request tries again.
                error_log("quarter: {$r['street']} {$r['lot']} not put back: " . $e->getMessage());
            }
        }
    }

    /**
     * The move, in one transaction: an op asked before answers as it did; else the caller's row at (fromStreet,
     * fromLot) takes the new address. Judged as a claim that needs no extra slot (the old home leaves as the new
     * one comes), and the currants as a sale and a purchase at once: the new price less sellBack of the old, and
     * MOVING_FEE, so moving is never cheaper than selling and buying. The row keeps its claim time (which home of a kind comes
     * first stays as it was), its sign and its house style. A treehouse keeps the look it had: its owner's pick, or
     * the old lot's own style where the new lot's differs. The row keeps its room too (#1746), so what stood in it stays
     * and so does its door setting. Nothing here touches keys, door settings or the save.
     *
     * @return array{status: string, why?: string, text?: string, street?: string, lot?: int, fromStreet?: string, fromLot?: int, currants?: int}
     */
    private function move(array $call, mixed $to, mixed $from, bool $hasHome, bool $tutorial, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $settled = static fn (int $cost): array => ['status' => 'settled', 'street' => $call['street'], 'lot' => $call['lot'], 'fromStreet' => $call['fromStreet'], 'fromLot' => $call['fromLot'], 'currants' => $cost];
        $asked = $this->asked($call['op'], $call['id'], 'move');
        if ($asked !== null) {
            return $settled($asked['currants']);
        }
        $kind = self::kindOf($to) ?? '';
        if ($kind === self::KIND_MODEL || self::kindOf($from) === self::KIND_MODEL) {
            return ['status' => 'refused', 'why' => 'shape', 'text' => self::TEXT_NO_MOVE];
        }
        $refused = static fn (string $why): array => ['status' => 'refused', 'why' => $why, 'text' => self::text($why, $kind)];
        // The same order of locks as claim: the player, their homes, the lot asked for, then the ledger.
        $db->row('SELECT ID FROM ' . $db->table('users') . ' WHERE ID = ? FOR UPDATE', [$call['id']]);
        $mine = null;
        foreach ($db->rows("SELECT street, lot, kind, paid, tree_style FROM {$t} WHERE user_id = ? FOR UPDATE", [$call['id']]) as $row) {
            if ((string) $row['street'] === $call['fromStreet'] && (int) $row['lot'] === $call['fromLot']) {
                $mine = $row;
            }
        }
        $held = $db->row("SELECT user_id FROM {$t} WHERE street = ? AND lot = ? FOR UPDATE", [$call['street'], $call['lot']]);
        $why = self::judgeClaim(self::lotsOf($to), $call['lot'], $held === null ? 0 : (int) $held['user_id'], $call['id'], 0, $hasHome, $tutorial, PHP_INT_MAX, 0, self::soonOf($to));
        if ($why !== null) {
            return $refused($why);
        }
        if ($held !== null) {
            return $refused('taken'); // your own other home: nothing to move into
        }
        if ($mine === null) {
            return $refused('none');
        }
        $shape = self::shapeOf($to, $call['lot']);
        if ($kind === '' || (string) $mine['kind'] !== $kind || $shape === '' || $shape !== self::shapeOf($from, $call['fromLot'])) {
            return $refused('shape');
        }
        $price = self::priceOf($to, $call['lot']);
        if ($price === null) {
            return ['status' => 'refused', 'why' => 'closed', 'text' => self::TEXT_UNPRICED]; // E1, as a claim
        }
        $cost = $price + self::MOVING_FEE - (int) self::sellBack((int) $mine['paid'], $kind);
        if ($cost > 0 && Ledger::fromSeams($this->minn)->lock($call['id'], $now)['currants'] < $cost) {
            return $refused('currants');
        }
        $style = '';
        if ($kind === self::KIND_TREEHOUSE) {
            $shown = self::treeStyle($mine['tree_style'] ?? '') ?: self::lotStyle($from, $call['fromLot']);
            $style = $shown !== self::lotStyle($to, $call['lot']) ? self::treeStyle($shown) : '';
        }
        // PRIMARY KEY (street, lot): two players racing for one lot, one of them moves nothing.
        $moved = $db->execute("UPDATE IGNORE {$t} SET street = ?, lot = ?, paid = ?, tree_style = ? WHERE user_id = ? AND street = ? AND lot = ?", [$call['street'], $call['lot'], $price, $style, $call['id'], $call['fromStreet'], $call['fromLot']]);
        if ($moved === 0) {
            return $refused('taken');
        }
        if ($cost !== 0) {
            $paid = (new LedgerProject($this->minn))->settle($call['op'], $call['id'], ['items' => [], 'currants' => max(0, $cost)], ['items' => [], 'currants' => max(0, -$cost)], $now);
            if ($paid['status'] !== 'settled') {
                // Checked above under the same lock; undoes the move with the transaction.
                throw new \RuntimeException("quarter: move {$call['op']} found its trade {$paid['status']}");
            }
        }
        $this->record($call['op'], $call['id'], 'move', $call['street'], $call['lot'], $cost, $now);
        return $settled($cost);
    }

    /** A settled op of this player and kind, locked, or null (an op of someone else or the other kind is never answered). @return array{street: string, lot: int, currants: int}|null */
    private function asked(string $op, int $id, string $kind): ?array
    {
        $row = $this->minn->db->row('SELECT user_id, kind, street, lot, currants FROM ' . $this->minn->db->table(self::OPS) . ' WHERE op = ? FOR UPDATE', [$op]);
        if ($row === null || (int) $row['user_id'] !== $id || (string) $row['kind'] !== $kind) {
            return null;
        }
        return ['street' => (string) $row['street'], 'lot' => (int) $row['lot'], 'currants' => (int) $row['currants']];
    }

    private function record(string $op, int $id, string $kind, string $street, int $lot, int $currants, int $now): void
    {
        $this->minn->db->execute('INSERT INTO ' . $this->minn->db->table(self::OPS) . ' (op, user_id, kind, street, lot, currants, at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$op, $id, $kind, $street, $lot, $currants, gmdate('Y-m-d H:i:s', $now)]);
    }

    /**
     * One of each kind, on a table from before it (once; safe to run again and on a live table): the
     * `kind` column and the (user_id, kind) key come from minn.json, which only adds; the rows from
     * before are all one per player, so every one is valid under either key. Each row on an
     * apartment floor (its street JSON's quarter.style) becomes kind "apartment", then the old
     * one-per-player key (user_id) is dropped, the new one added first if it is missing. DDL commits
     * by itself, so this runs before a route's transaction, never inside one. Nothing is deleted.
     */
    public function migrate(): void
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $has = static fn (string $sql, array $args): bool => (int) $db->value($sql, $args) > 0;
        $index = static fn (string $name): bool => $has('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$t, $name]);
        $uniqueIndex = static fn (string $name): bool => $has('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? AND NON_UNIQUE = 0', [$t, $name]);

        if ((string) ($this->minn->site->option(self::MIGRATED) ?? '') !== '1') {
            if (!$has('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, 'kind'])) {
                return; // the declaration is not applied yet: the next request
            }
            // A street whose JSON can't be read now (the deploy's game swap leaves ~/web/game missing for a moment) can't
            // be told apart: leave the keys alone and try again on the next request, so no apartment stays marked a lot.
            $unread = false;
            foreach ($db->rows("SELECT DISTINCT street FROM {$t} WHERE kind = ?", [self::KIND_LOT]) as $r) {
                $block = $this->blockStreet((string) $r['street']);
                if ($block === null) {
                    $unread = true;
                    continue;
                }
                if (self::kindOf($block) === self::KIND_APARTMENT) {
                    $db->execute("UPDATE {$t} SET kind = ? WHERE street = ?", [self::KIND_APARTMENT, (string) $r['street']]);
                }
            }
            if ($unread) {
                return;
            }
            try {
                if (!$index('user_kind')) {
                    $db->execute("ALTER TABLE {$t} ADD UNIQUE KEY user_kind (user_id, kind)");
                }
                if ($index('user_id')) {
                    $db->execute("ALTER TABLE {$t} DROP INDEX user_id");
                }
            } catch (\mysqli_sql_exception) {
                if ($index('user_id') || !$index('user_kind')) {
                    return;
                }
            }
            $this->minn->site->setOption(self::MIGRATED, '1');
        }

        // I502: drop UNIQUE (user_id, kind) in favor of non-unique KEY (user_id, kind) so players with
        // hard-earned extra abode deeds can own multiple abodes of the same kind, while PRIMARY KEY
        // (street, lot) continues to prevent double-ownership of any lot. Also ensure groddle_abode_unlocks.
        if ((string) ($this->minn->site->option(self::MIGRATED_SLOTS) ?? '') === '1') {
            $this->migrateRooms();
            return;
        }
        try {
            if ($uniqueIndex('user_kind')) {
                $db->execute("ALTER TABLE {$t} DROP INDEX user_kind, ADD KEY user_kind (user_id, kind)");
            } elseif (!$index('user_kind')) {
                $db->execute("ALTER TABLE {$t} ADD KEY user_kind (user_id, kind)");
            }
        } catch (\mysqli_sql_exception) {
            if ($uniqueIndex('user_kind') || !$index('user_kind')) {
                return;
            }
        }
        $u = $db->table(self::UNLOCKS);
        try {
            $db->execute(
                "CREATE TABLE IF NOT EXISTS {$u} (\n"
                . "  user_id bigint(20) unsigned NOT NULL,\n"
                . "  tier tinyint(3) unsigned NOT NULL,\n"
                . "  slots int(11) NOT NULL,\n"
                . "  paid int(11) NOT NULL,\n"
                . "  op varchar(64) NOT NULL,\n"
                . "  unlocked_at datetime NOT NULL,\n"
                . "  PRIMARY KEY (user_id, tier),\n"
                . "  UNIQUE KEY op (op)\n"
                . ") DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci"
            );
        } catch (\mysqli_sql_exception) {
            if (!$has('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$u])) {
                return;
            }
        }
        $this->minn->site->setOption(self::MIGRATED_SLOTS, '1');
        $this->migrateRooms();
    }

    /**
     * #1746: a room number for every apartment and treehouse held before each had a room of its own, once: the first
     * claimed keeps room 0 (the furniture there is), later ones get 1, 2 ... (roomPlan). The `room` column comes from
     * minn.json, 0 for every row; until it is there, nothing happens and the next request tries again. The rows are
     * locked, and a player whose homes have a number each already is left alone, so two requests at once agree.
     */
    private function migrateRooms(): void
    {
        if ((string) ($this->minn->site->option(self::MIGRATED_ROOMS) ?? '') !== '1') {
            $db = $this->minn->db;
            $t = $db->table(self::TABLE);
            if ((int) $db->value('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, 'room']) === 0) {
                return; // the declaration is not applied yet: the next request
            }
            Ledger::atomically($db, static function () use ($db, $t): void {
                $rows = $db->rows("SELECT street, lot, user_id, kind, claimed_at, room FROM {$t} WHERE kind IN (?) ORDER BY street, lot FOR UPDATE", [[self::KIND_APARTMENT, self::KIND_TREEHOUSE]]);
                foreach (self::roomPlan($rows) as $r) {
                    $db->execute("UPDATE {$t} SET room = ? WHERE street = ? AND lot = ?", [$r['room'], $r['street'], $r['lot']]);
                }
            });
            $this->minn->site->setOption(self::MIGRATED_ROOMS, '1');
        }
        $this->migrateLotRooms();
    }

    /** #2071: number any duplicate Quarter lots held before extra Quarter lots got independent rooms (0, 1, 2...). */
    private function migrateLotRooms(): void
    {
        if ((string) ($this->minn->site->option(self::MIGRATED_LOT_ROOMS) ?? '') === '1') {
            return;
        }
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        if ((int) $db->value('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, 'room']) === 0) {
            return;
        }
        Ledger::atomically($db, static function () use ($db, $t): void {
            $rows = $db->rows("SELECT street, lot, user_id, kind, claimed_at, room FROM {$t} WHERE kind = ? ORDER BY street, lot FOR UPDATE", [self::KIND_LOT]);
            foreach (self::roomPlan($rows) as $r) {
                $db->execute("UPDATE {$t} SET room = ? WHERE street = ? AND lot = ?", [$r['room'], $r['street'], $r['lot']]);
            }
        });
        $this->minn->site->setOption(self::MIGRATED_LOT_ROOMS, '1');
    }

    /**
     * Every claimed lot with its owner's name ('' when hidden) and when it was claimed (`at`, unix seconds:
     * the realtime server's treehouse listing names the lots sold today) and its `room` (#1746), so the server knows
     * which of the owner's rooms is behind its door.
     *
     * @return list<array{street: string, lot: int, owner: int, name: string, at: int, room: int}>
     */
    public function table(): array
    {
        $db = $this->minn->db;
        $rows = $db->rows('SELECT street, lot, user_id, show_name, claimed_at, room FROM ' . $db->table(self::TABLE) . ' ORDER BY street, lot LIMIT ' . self::ROWS_MAX);
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['user_id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['user_id'];
            // Austin 2026-12-01: the realtime server tells everyone on the block, so a hidden name stays out.
            $shown = (int) ($r['show_name'] ?? 1) !== 0;
            $out[] = ['street' => (string) $r['street'], 'lot' => (int) $r['lot'], 'owner' => $id, 'name' => $shown ? ($names[$id] ?? '') : '', 'at' => self::unixAt((string) ($r['claimed_at'] ?? '')), 'room' => (int) $r['room']];
        }
        return $out;
    }

    /** A stored claimed_at (UTC, as claim() writes it with gmdate) as unix seconds; 0 when it is not one. */
    public static function unixAt(string $stored): int
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $stored) !== 1) {
            return 0;
        }
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $stored, new \DateTimeZone('UTC'));
        return $at === false ? 0 : max(0, $at->getTimestamp());
    }

    /** @return list<int> */
    private function blockLots(string $street): array
    {
        return self::lotsOf($this->blockStreet($street));
    }

    /** A block's street JSON (the game's assets/streets/<tsid>.json), or null. */
    private function blockStreet(string $street): mixed
    {
        return self::streetAt($this->minn, $street);
    }

    public static function streetAt(Seams $minn, string $street): mixed
    {
        $file = StaticRoot::fromSite($minn)->dir . '/assets/streets/' . $street . '.json';
        if (preg_match('/^G[A-Z0-9]{12,14}$/', $street) !== 1 || !is_file($file)) {
            return null;
        }
        $json = json_decode((string) file_get_contents($file), true);
        return self::waits($json) && !HomesMap::isLocalSite($minn) ? null : $json;
    }

    /**
     * PURE: whether a street's homes wait to open (I875, the Bottletree homes off Mucid Memes; Austin 2026-12-29: "keep in
     * development only"). Such a street is no street here (streetAt: nothing to see, buy, sell or move to) and on no page
     * (HomesMap::placesFrom), except on the development site itself, whatever files the game was sent with.
     */
    public static function waits(mixed $street): bool
    {
        return is_array($street) && is_array($street['quarter'] ?? null) && ($street['quarter']['waiting'] ?? false) === true;
    }

    private function signed(Request $request, string $route): void
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', $route, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
    }
}
