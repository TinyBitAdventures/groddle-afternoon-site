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
 * Storage in a player's house that other players reach (ticket 51, register
 * G404): selling from a Storage Display Box, and a key-holder taking from or
 * putting into a cabinet. The rules of GameServerJS items/bag_furniture_sdb.js
 * and items/bag_furniture_cabinet.js (the game's js/home-storage.js names the
 * lines; the copy is theirs):
 *
 * - set_selling_price / edit_selling_price / stop_selling (219-327): the
 *   owner names a price per unit, 1 to 9999999 currants (input_max_chars 7;
 *   0 stops), for a box with something in it that is not up for sale itself
 *   (canVend). Kept here (groddle_home_boxes), never from a client.
 * - purchase and sellItem (577-609, 1139-1278): anyone but the owner (the
 *   sell_to_owner prop is a debug switch), standing in the owner's house
 *   (the realtime server, home_boxes.go, checks that and signs the call);
 *   the count is cut to what is for sale, the price must be the one shown
 *   ("Oops, the price appears to have changed underneath you. Please try
 *   your purchase again."), the buyer must afford it ("Sorry, you can't
 *   afford that."). The buyer pays, gets the things, and the currants go on
 *   the box (this->income += total_cost) until the owner collects them
 *   (collect_currants 804-853: "You collected N currants from a Storage
 *   Display Box for selling ..."). A box that sells out stops selling
 *   (checkEmpty 896-907).
 * - a cabinet's open (294-340) is for the owner or a key-holder (isOwner
 *   452-466: acl_keys_player_has_key); a key-holder's moves cross between
 *   two players, so they settle here (the owner's own moves are their save's).
 *
 * The ledger (Ledger, G335) moves in one transaction, as the furniture sales
 * do (LedgerFurniture): the owner's save row is locked first (as a save
 * write takes it), so two buyers of the last one wait in turn and the second
 * finds it gone; then the box row, then both ledgers in id order. Every
 * purchase and move has the caller's own op id and settles once: asked
 * again it answers as it settled. Each side is a settled trade the save
 * applies once (the trade slice's applied list): the buyer's or key-holder's
 * op (the pack and the purse, as any trade), and the owner's op-o, which
 * takes that very stack out of the box or the cabinet (catchUp here on a
 * load, the owner's game when it hears). Until the owner's save applies an
 * op-o, what the stored save shows is less what is pending, and never more
 * than the owner's ledger holds. The owner need not be online: a key-holder
 * may stand in the house without them (inc_pols.js pols_canEnter 461-476).
 *
 *   POST groddle/v1/ledger/sdb      {"op":"sdb-<16 hex>","buyer":9,"owner":7,"uid":4,"count":3,"price":12,"points"?:[80,null,3]}
 *        200 {"status":"settled","class","uid","n","price","total","stock","points"?} | 409 {"status":"refused","why","text"}
 *
 * #922 (Austin 2026-12-02: every tool goes in a box, as Glitch's drop_ok_code refused only bags,
 * trophies, furniture and no_bag): a box of tools keeps each one's own wear, uses, charges or
 * contents in the owner's save (display.points beside the count, null for a new one; the game's
 * js/home-storage.js displayCopies). Glitch's box was a bag of stacks, a tool one to a stack with
 * its own points_remaining, and a sale took the bag's stacks in order (sellItem 1215-1219 runs
 * remove, apiBagGetItems), so here a sale takes the oldest first (copiesFor). What a visitor sees
 * lists them (shown: "points"), the buy names the ones it was shown ("points", the first "count")
 * and is refused if the box changed meanwhile (TEXT_CHANGED), so the buyer gets exactly the tools
 * shown; the op keeps their points (groddle_home_box_ops.points), the buyer's side of the trade
 * carries each one's "r" (catchUpBuyer gives a save that missed it their wear), and the owner's
 * side takes them off the front of the box (catchUp). One price for the box, as Glitch's
 * sale_price was per unit of its class whatever a tool's wear.
 *
 * #1055 (Austin 2026-12-07, "Yes, as Glitch" and "Yes, sellable"): a box keeps each copy's own words
 * too (display.tags beside display.points, lined up the same way; the game's js/box-copies.js): a
 * Cubimal's name and battle level, a note's words, a Teleportation Script's destination, a lit
 * pumpkin's phrases, a Still, a Draught's Giant, a Plop's seeds. Glitch's box held the item itself
 * (bag_furniture_sdb.js deposit 718-802), so its instance props went with it to the buyer. Here:
 *  - The words are the owner's stored save's, never a page's (R70). A visitor is shown them cleaned
 *    (shownWords: the word filter, a note's title only, a Plop's seeds hidden until examined) with a key
 *    per copy (keys: keys[i] names exactly the first i + 1 copies, points and words, as stored); the
 *    buy names the key of the copies it takes ("key") and is refused (TEXT_CHANGED_COPIES) if the box
 *    no longer starts with them.
 *  - The buyer gets each copy with its words (CopyTags; a note's writer found as on the ground,
 *    GroundNotes::settledTag, and named, GroundNotes::outOne), in the trade ("t") and the answer
 *    ("tags"); the op keeps them (groddle_home_box_ops.tags: {"own": as the box kept them, "got": as
 *    the buyer got them}), so a save that missed its side catches up with them.
 *  - A copy sold is found by its words wherever it stands (boxNow, catchUp, the game's js/home-storage.js
 *    takeSoldCopies): until the owner's save applies the sale, it is not for sale again even if the
 *    owner took it out and put it back in another place, and the owner's side takes that very copy
 *    (from the box, or from the pack if it was taken back), so no copy is both the owner's and the
 *    buyer's (a sale and a take-back at once).
 * #1528 Keep back (Austin 2026-12-18, pick A). Ours: Glitch had no keep-back (bag_furniture_sdb.js
 * set_selling_price 219-263 asks only the price). The owner names, beside the price, how many of the
 * stack stay unsold (groddle_home_boxes.keep_back, 0 by default, capped to the stack when set; PUT
 * "keep", left as it was when a call names none). The copies kept are the box's newest (a sale takes
 * the oldest first), so a buyer is shown and may buy only the rest (boxNow's $keep: the stock, the
 * points, the words and the keys all cut to them): the visit's boxes, Find Sellers and a buy's
 * answer count only what is for sale, and a box whose whole stack is kept is not for sale to them.
 * The buy reads the keep from the box row it locks, so a buy after the owner raised it, a buy for
 * more than is left and the second of two buyers never reach the kept ones (the count is cut to
 * what is for sale, as sellItem cuts to the stock; nothing left: TEXT_NOT_SELLING). A stack that
 * drops below the keep (the owner took some out) keeps them all: what is kept is never more than the
 * stack (keptOf), and the box still sells what is put in past the keep. A box keeps selling while
 * anything is in it (checkEmpty: only an empty box stops), kept or not.
 * I845 A seller's few words (ours, BoxSlips, groddle_home_boxes.slip): set with the price (PUT "slip"; '' takes
 * them off, none named leaves them) and shown to a visitor beside it. They last while the box sells: selling out,
 * stopping (an emptied box is stopped) and another item in the box each take them off. No buy reads them.
 *   POST groddle/v1/ledger/cabinet  {"op":"cab-<16 hex>","actor":9,"owner":7,"uid":5,"kind":"take|put","slot":2,"class":"apple","n":3}
 *        200 {"status":"settled","kind","class","uid","slot","n","contents"} | 409 {"status":"refused","why","text"}
 *   GET    groddle/v1/homes/boxes                     mine: {"boxes":[{uid,class,price,selling,income,stock,keep?,slip?,untradeable?}],"ops":[the owner's side not applied],"slip":the longest slip}
 *   PUT    groddle/v1/homes/boxes                     {"uid":4,"price":12,"keep"?:3,"slip"?:"…"}  (0 stops selling; #1528 keep: how many stay unsold)
 *   DELETE groddle/v1/homes/boxes/{uid}               stop selling
 *   POST   groddle/v1/homes/boxes/{uid}/collect       {"op":"sdbc-<16 hex>"} 200 {"status":"collected|done","credit","currants","class"}
 *   GET    groddle/v1/homes/{owner}/cabinets/{uid}    the owner or a key-holder: {"uid","class","contents"}
 *   POST   groddle/v1/homes/pieces/floor              the owner: any piece to another floor, full or not (I1278, HomePieceFloor)
 *   POST   groddle/v1/homes/pieces/style              the owner: a paid style on every piece like it in a room (I1307, HomePieceStyle)
 *
 * Apartment keys (Austin 2026-11-30): a cabinet in the owner's apartment (the
 * game's js/apartment.js, systems.features.homes.apartment.placed) opens to the
 * owner and the holders of the apartment's key (bag_cabinet_crap_2_3.js isOwner
 * 88-96: the owner or a key-holder of its location); its uid is
 * APARTMENT_UID_BASE + its piece id (place(), the game's js/home-storage.js
 * boxSiteUid, the realtime server's home_boxes.go cabinetStreet). A house key
 * opens the house's cabinets only, an apartment key the apartment's only.
 *
 * The treehouse (ours, Austin 2026-12-06: "reuse its door, keys and permissions"; Glitch's treehouse came
 * furnished with a bag_cabinet_treehouse_3_3): a cabinet in the owner's treehouse (js/treehouse.js,
 * systems.features.homes.treehouse.placed) opens to the owner and the holders of the HOUSE's key; its uid
 * is TREEHOUSE_UID_BASE + its piece id (past every apartment uid). The game's boxSiteUid and the realtime
 * server's cabinetStreet (TREE_<owner>) must key it the same.
 *
 * Every home its own room (#1746): a cabinet in an apartment or a treehouse past the first is ROOM_UID x its room
 * number further on (a room's piece ids stay under that): apartment 2's piece 5 is APARTMENT_UID_BASE + 2000005. The
 * keys are the kind's; a key-holder reaches it while the owner holds that home (roomHeld).
 *
 * A model home's (own-a-model-home, ours) the same way: the numbers from 300,000,000 (HomeKinds), opened with that very
 * home's key. A number in no home that there is names no cabinet.
 *
 * Find Sellers (Austin 2026-11-29): also a box on a floor of the owner's Tower
 * (systems.features.homes.towerDecor[floor].placed), which every visitor may
 * buy from, as Glitch's Tower was a public home location (GSJS
 * locations/tower.js is_public) where its SDB shops stood (blog 2012-09-04,
 * 2012-11-01); a piece's id is its room's own, so a Tower box's uid is
 * TOWER_UID_BASE x (floor + 1) + id (place(), the game's js/home-storage.js
 * boxSiteUid, the realtime server's home_boxes.go boxStreet). Cabinets stay
 * the house's.
 *
 * Only the ground floor (systems.features.homes.decor.placed), the room
 * visitors walk in, as for furniture sales. Tables groddle_home_boxes and
 * groddle_home_box_ops (minn.json).
 */
final readonly class LedgerBoxes
{
    public const TABLE = 'groddle_home_boxes';
    public const OPS = 'groddle_home_box_ops';

    public const ROUTE_SDB = '/groddle/v1/ledger/sdb';
    public const ROUTE_CABINET = '/groddle/v1/ledger/cabinet';

    public const SDB = 'bag_furniture_sdb';

    /** A Tower box's uid: TOWER_UID_BASE x (floor + 1) + its piece id; floors 0 to TOWER_FLOORS - 1 (locations/tower.js MAX_FLOORS). */
    public const TOWER_UID_BASE = 1000000;
    public const TOWER_FLOORS = 9;

    /** A cabinet in the owner's apartment: APARTMENT_UID_BASE + its piece id (past every Tower floor's uids). */
    public const APARTMENT_UID_BASE = 100000000;

    /** A cabinet in the owner's treehouse: TREEHOUSE_UID_BASE + its piece id (past every apartment uid; ours). */
    public const TREEHOUSE_UID_BASE = 200000000;

    /** #1746: how far one apartment's (or treehouse's) cabinets are from the next one's, as the Tower's floors are. */
    public const ROOM_UID = 1000000;

    /**
     * classProps width (cols) x height (rows): bag_furniture_cabinet.js and its variants, and (G683)
     * the 2011 houses' cabinets, items/bag_cabinet_*.js (the same open and canContain; the game's
     * js/old-house-storage.js, a key-holder may open them as bag_cabinet_base isOwner lets).
     */
    public const CABINETS = [
        'bag_furniture_cabinet' => [4, 8], 'bag_furniture_smallcabinet' => [4, 4], 'bag_furniture_wallcabinet' => [3, 3], 'bag_furniture_largecabinet' => [2, 3],
        'bag_furniture_refrigerator' => [4, 16],
        'bag_cabinet_crap_2_3' => [2, 6], 'bag_cabinet_crap_3_3' => [3, 6], 'bag_cabinet_ok_2_3' => [2, 6], 'bag_cabinet_ok_3_3' => [3, 6], 'bag_cabinet_ok_3_4' => [3, 8],
        'bag_cabinet_ok_4_4' => [4, 8], 'bag_cabinet_nice_3_4' => [3, 8], 'bag_cabinet_nice_4_4' => [4, 8], 'bag_cabinet_fancy_4_4' => [4, 8], 'bag_cabinet_alakol_4_4' => [4, 8],
        'bag_cabinet_bottletree_3_3' => [3, 6], 'bag_cabinet_heights_3_3' => [3, 6], 'bag_cabinet_treehouse_3_3' => [3, 6], 'bag_cabinet_barrel' => [2, 3],
        // An estate's built-in storage closet (the game's js/estate-closet.js), the Alakol cabinet's slots.
        'bag_cabinet_estate' => [4, 8],
    ];

    /** Cabinets that only accept food and drinks (#1329 / I489 Refrigerator, 'f' flag in data/pack-slots.json). */
    public const FOOD_ONLY_CABINETS = ['bag_furniture_refrigerator' => true];

    /** set_selling_price input_max_chars 7. */
    public const PRICE_MAX = 9999999;

    /** #1528 (ours): the most a Keep back names, the game's SDB_COUNT_MAX (a box's count); capped to the stack when set. */
    public const KEEP_MAX = 1000000;

    /** StoreBuyUI.as updateMax: 999 at a time. */
    public const BUY_MAX = 999;

    /** Ours: the most one key-holder move carries. */
    public const MOVE_MAX = 9999;

    /**
     * The boxes one owner's answers list at most: a query bound, not a house limit (a house holds
     * any number of pieces, as Glitch; Austin 2026-11-25). Far past any house in play.
     */
    public const BOXES_MAX = 2000;

    /** Ours: the ops a house lists as pending at most. */
    public const PENDING_MAX = 500;

    // bag_furniture_sdb.js sellItem 1139-1278 and verbs; ours where marked.
    public const TEXT_NOT_SELLING = 'Oops, that store is no longer selling.';
    public const TEXT_ZERO = "You can't buy a negative/zero amount of things!";
    public const TEXT_WRONG = 'Oops, something went wrong with that store.';
    public const TEXT_PRICE = 'Oops, the price appears to have changed underneath you. Please try your purchase again.';
    public const TEXT_AFFORD = "Sorry, you can't afford that.";
    public const TEXT_CANT_FIND = "I couldn't sell you that thing, because I couldn't find it :/";
    public const TEXT_FOR_SALE = "You can't add items while it's for sale.";
    public const TEXT_NOTHING = "There's nothing to collect.";
    public const TEXT_FULL = "I'm full!";
    public const TEXT_OWN = "That's yours already.";                                   // ours: the source shows the owner no purchase verb
    public const TEXT_EMPTY_BOX = 'Put something in the box first.';                     // ours: the source shows no pricer
    public const TEXT_NOT_HERE = "That isn't in your house.";                            // ours
    public const TEXT_UNTRADEABLE = "Not for sale: that item can't be traded.";          // ours (I595 / G1353)
    public const TEXT_NO_KEY = 'Only the owner and their key-holders can open this.';    // ours: isOwner hides the verb
    public const TEXT_CANT = "That can't go in there.";                                  // ours: canContain's drop just fails
    public const TEXT_FOOD_ONLY = 'Only food and drinks can go in a refrigerator.';      // ours (#1329 / I489)
    public const TEXT_TOOLS = 'Only the owner can move tools in and out of a cabinet.';  // ours
    public const TEXT_USES = 'Only the owner can move something with uses in and out of a cabinet.'; // ours
    public const TEXT_LOOK = 'This Note Pole has its own look. Only the owner can move it in or out of a cabinet.'; // ours (#1861)
    public const TEXT_WORDS = 'This has its own name or words. Only the owner can take it out of a cabinet.'; // ours (#1861)
    public const TEXT_BAGS = 'Only the owner can move a bag with things in it in or out of a cabinet.'; // ours (#108)
    public const TEXT_SHORT = "You don't have that many.";                               // ours
    public const TEXT_CHANGED = 'Oops, the tools in that box have changed. Please try your purchase again.'; // ours (#922), as TEXT_PRICE
    public const TEXT_CHANGED_COPIES = 'Oops, what is in that box has changed. Please try your purchase again.'; // ours (#1055), as TEXT_PRICE

    /** #1055: a key names the first copies of a box (keys()): 16 hex. */
    public const KEY_RE = '/^[0-9a-f]{16}$/';

    public function __construct(private Seams $minn)
    {
    }

    // —— The owner ——

    #[Route(Method::Get, '/groddle/v1/homes/boxes', policy: new Policy(Access::SignedIn))]
    public function mineRoute(Request $request): Response
    {
        return Response::json(self::mine($this->minn->db, $this->minn->reader->userId));
    }

    /** set_selling_price / edit_selling_price; 0 is stop_selling (onInputBoxResponse 1088-1101). */
    #[Route(Method::Put, '/groddle/v1/homes/boxes', policy: new Policy(Access::SignedIn))]
    public function priceRoute(Request $request): Response
    {
        Logins::guard($request, (int) $this->minn->reader->userId); // 409 character_changed from a page of another character
        $body = $request->json();
        $uid = $body['uid'] ?? null;
        $price = $body['price'] ?? null;
        if (!is_int($uid) || $uid <= 0 || !is_int($price) || $price < 0 || $price > self::PRICE_MAX) {
            throw new RestError('groddle_box_invalid', 'Name the box and a price of 1 to 9999999 currants.', 400);
        }
        // #1528: how many stay unsold; none named leaves the box's as it was.
        $keep = $body['keep'] ?? null;
        if ($keep !== null && (!is_int($keep) || $keep < 0 || $keep > self::KEEP_MAX)) {
            throw new RestError('groddle_box_invalid', 'Keep back 0 or more.', 400);
        }
        $db = $this->minn->db;
        $me = $this->minn->reader->userId;
        $slip = BoxSlips::named($body);
        Ledger::atomically($db, fn () => self::setPrice($db, $me, $uid, $price, time(), $keep, $slip));
        return Response::json(self::mine($db, $me));
    }

    #[Route(Method::Delete, '/groddle/v1/homes/boxes/{uid:\d+}', policy: new Policy(Access::SignedIn))]
    public function stopRoute(Request $request, string $uid): Response
    {
        Logins::guard($request, (int) $this->minn->reader->userId); // 409 character_changed from a page of another character
        $db = $this->minn->db;
        $me = $this->minn->reader->userId;
        Ledger::atomically($db, fn () => self::setPrice($db, $me, (int) $uid, 0, time()));
        return Response::json(self::mine($db, $me));
    }

    /** collect_currants 804-853. */
    #[Route(Method::Post, '/groddle/v1/homes/boxes/{uid:\d+}/collect', policy: new Policy(Access::SignedIn))]
    public function collectRoute(Request $request, string $uid): Response
    {
        Logins::guard($request, (int) $this->minn->reader->userId); // 409 character_changed from a page of another character
        $op = $request->json()['op'] ?? null;
        if (!is_string($op) || preg_match('/^sdbc-[0-9a-f]{16}$/', $op) !== 1) {
            throw new RestError('groddle_box_invalid', 'Name the collection.', 400);
        }
        $db = $this->minn->db;
        $me = $this->minn->reader->userId;
        $ledger = Ledger::fromSeams($this->minn);
        $out = Ledger::atomically($db, fn () => self::collect($db, $ledger, $me, (int) $uid, $op, time()));
        if ($out === null) {
            throw new RestError('groddle_box_nothing', self::TEXT_NOTHING, 404);
        }
        return Response::json($out);
    }

    /** I1278: a piece to another floor of the owner's house or Tower, with everything still inside (HomePieceFloor). */
    #[Route(Method::Post, '/groddle/v1/homes/pieces/floor', policy: new Policy(Access::SignedIn))]
    public function floorRoute(Request $request): Response
    {
        $me = (int) $this->minn->reader->userId;
        Logins::guard($request, $me); // 409 character_changed from a page of another character
        $b = $request->json();
        [$op, $writer, $from, $to, $id, $class, $x] = [$b['op'] ?? null, $b['writer'] ?? '', $b['from'] ?? null, $b['to'] ?? null, $b['id'] ?? null, $b['class'] ?? null, $b['x'] ?? null];
        // I1672: several picked pieces, each once; else the one.
        $many = array_key_exists('pieces', $b);
        $list = $many ? $b['pieces'] : [['id' => $id, 'class' => $class, 'x' => $x]];
        $ok = is_string($op) && preg_match(HomePieceFloor::OP_RE, $op) === 1 && is_string($writer) && is_string($from) && is_string($to)
            && is_array($list) && array_is_list($list) && $list !== [] && count($list) <= HomePieceFloor::MOST;
        $pieces = [];
        foreach ($ok ? $list : [] as $p) {
            if (!is_array($p) || !is_int($p['id'] ?? null) || $p['id'] <= 0 || isset($pieces[$p['id']]) || !is_string($p['class'] ?? null) || preg_match('/^[a-z0-9_]{1,64}$/', $p['class']) !== 1 || !is_int($p['x'] ?? null)) {
                $ok = false;
                break;
            }
            $pieces[$p['id']] = ['id' => $p['id'], 'class' => $p['class'], 'x' => $p['x']];
        }
        if (!$ok) {
            throw new RestError('groddle_piece_invalid', 'Not a move.', 400);
        }
        $db = $this->minn->db;
        $limit = new Throttle($db, 'groddle-afternoon.piece-floor', HomePieceFloor::HOURLY, 3600);
        if ($limit->retryAfter((string) $me) !== null) {
            throw new RestError('groddle_piece_slow', 'That is a lot of moving. Try again in a while.', 429);
        }
        $limit->hit((string) $me);
        $ledger = Ledger::fromSeams($this->minn);
        return Response::json(Ledger::atomically($db, fn () => $many
            ? HomePieceFloor::moveAll($db, $ledger, $me, $op, $writer, $from, $to, array_values($pieces), time())
            : HomePieceFloor::move($db, $ledger, $me, $op, $writer, $from, $to, $id, $class, $x, time())));
    }

    /** I1307: a paid style on every matching piece in a room of the owner's, all or none, priced here (HomePieceStyle). */
    #[Route(Method::Post, '/groddle/v1/homes/pieces/style', policy: new Policy(Access::SignedIn))]
    public function styleRoute(Request $request): Response
    {
        $me = (int) $this->minn->reader->userId;
        Logins::guard($request, $me); // 409 character_changed from a page of another character
        $b = $request->json();
        [$op, $writer, $at, $class, $style, $ids, $cost] = [$b['op'] ?? null, $b['writer'] ?? '', $b['at'] ?? null, $b['class'] ?? null, $b['style'] ?? null, $b['ids'] ?? null, $b['cost'] ?? null];
        if (!is_string($op) || preg_match(HomePieceStyle::OP_RE, $op) !== 1 || !is_string($writer) || !is_string($at) || strlen($at) > 20
            || !is_string($class) || preg_match('/^[a-z0-9_]{1,64}$/', $class) !== 1 || !is_string($style) || preg_match('/^[1-9][0-9]{0,5}$/', $style) !== 1
            || !is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > HomePieceStyle::MOST || array_filter($ids, static fn (mixed $i): bool => !is_int($i) || $i <= 0) !== []
            || !is_int($cost) || $cost < 0) {
            throw new RestError('groddle_style_invalid', 'Not a change of style.', 400);
        }
        $db = $this->minn->db;
        $limit = new Throttle($db, 'groddle-afternoon.piece-style', HomePieceStyle::HOURLY, 3600);
        if ($limit->retryAfter((string) $me) !== null) {
            throw new RestError('groddle_style_slow', 'That is a lot of changes. Try again in a while.', 429);
        }
        $limit->hit((string) $me);
        $ledger = Ledger::fromSeams($this->minn);
        return Response::json(Ledger::atomically($db, fn () => HomePieceStyle::change($this->minn, $ledger, $me, $op, $writer, $at, $class, $style, $ids, $cost, time())));
    }

    // —— A visitor ——

    /** verbs.open for a key-holder (isOwner 452-466): what the cabinet holds now. */
    #[Route(Method::Get, '/groddle/v1/homes/{id:\d+}/cabinets/{uid:\d+}', policy: new Policy(Access::SignedIn))]
    public function cabinetRoute(Request $request, string $id, string $uid): Response
    {
        $db = $this->minn->db;
        $me = $this->minn->reader->userId;
        $owner = (int) $id;
        if ($me !== $owner && (!self::hasKey($db, $owner, $me, self::keyPlace((int) $uid)) || self::blocked($db, $owner, $me))) {
            throw new RestError('groddle_box_key', self::TEXT_NO_KEY, 403);
        }
        $row = $me === $owner || self::roomHeld($db, $owner, (int) $uid) ? self::cabinetRow(Neighbours::state($db, $owner), (int) $uid) : null;
        if ($row === null || !isset(self::CABINETS[(string) ($row->classTsid ?? '')])) {
            throw new RestError('groddle_box_here', self::TEXT_NOT_HERE, 404);
        }
        return Response::json(['uid' => (int) $uid, 'class' => (string) $row->classTsid, 'contents' => self::cabinetNow($db, $owner, $row, (int) $uid)]);
    }

    // —— The realtime server ——

    #[Route(Method::Post, self::ROUTE_SDB, policy: new Policy(Access::Public))]
    public function buyRoute(Request $request): Response
    {
        $body = $this->signed($request, self::ROUTE_SDB);
        $op = $body['op'] ?? null;
        $ints = [];
        foreach (['buyer', 'owner', 'uid', 'count', 'price'] as $k) {
            $ints[$k] = $body[$k] ?? null;
            if (!is_int($ints[$k])) {
                throw new RestError('groddle_ledger_invalid', 'Not a purchase.', 400);
            }
        }
        if (!is_string($op) || preg_match('/^sdb-[0-9a-f]{16}$/', $op) !== 1 || $ints['buyer'] <= 0 || $ints['owner'] <= 0 || $ints['uid'] <= 0 || $ints['price'] < 0 || $ints['price'] > self::PRICE_MAX) {
            throw new RestError('groddle_ledger_invalid', 'Not a purchase.', 400);
        }
        // #922: the tools the store showed (null: a new one); none for a box of plain things.
        $points = $body['points'] ?? null;
        if ($points !== null && (!is_array($points) || !array_is_list($points) || count($points) > self::BUY_MAX)) {
            throw new RestError('groddle_ledger_invalid', 'Not a purchase.', 400);
        }
        $expect = $points === null ? null : array_map(static fn ($r): ?int => self::copyPoint($r), $points);
        // #1055: the key of the copies the store showed (keys()); none from an older page.
        $key = $body['key'] ?? null;
        if ($key !== null && (!is_string($key) || preg_match(self::KEY_RE, $key) !== 1)) {
            throw new RestError('groddle_ledger_invalid', 'Not a purchase.', 400);
        }
        $db = $this->minn->db;
        $ledger = Ledger::fromSeams($this->minn);
        $out = Ledger::atomically($db, fn () => self::buy($db, $ledger, $op, $ints['buyer'], $ints['owner'], $ints['uid'], $ints['count'], $ints['price'], time(), $expect, $key));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    #[Route(Method::Post, self::ROUTE_CABINET, policy: new Policy(Access::Public))]
    public function cabinetOpRoute(Request $request): Response
    {
        $body = $this->signed($request, self::ROUTE_CABINET);
        $op = $body['op'] ?? null;
        $kind = $body['kind'] ?? null;
        $class = $body['class'] ?? null;
        $slot = $body['slot'] ?? null;
        $ints = [];
        foreach (['actor', 'owner', 'uid', 'n'] as $k) {
            $ints[$k] = $body[$k] ?? null;
            if (!is_int($ints[$k]) || $ints[$k] <= 0) {
                throw new RestError('groddle_ledger_invalid', 'Not a move.', 400);
            }
        }
        if (!is_string($op) || preg_match('/^cab-[0-9a-f]{16}$/', $op) !== 1 || !in_array($kind, ['take', 'put'], true) || !is_string($class) || preg_match('/^[a-z0-9_]{1,64}$/', $class) !== 1 || ($slot !== null && (!is_int($slot) || $slot < 0 || $slot > 255))) {
            throw new RestError('groddle_ledger_invalid', 'Not a move.', 400);
        }
        $db = $this->minn->db;
        $ledger = Ledger::fromSeams($this->minn);
        $out = Ledger::atomically($db, fn () => self::cabinetMove($db, $ledger, Economy::shared(), LedgerStarter::table(), $op, $ints['actor'], $ints['owner'], $ints['uid'], $kind, $slot, $class, $ints['n'], time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    private function signed(Request $request, string $route): array
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', $route, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $body = json_decode($request->body, true);
        return is_array($body) ? $body : [];
    }

    // —— The rules, in the caller's transaction ——

    /**
     * sellItem 1139-1278 in one transaction: the owner's save row, then the
     * box, then both ledgers in id order. The op settles once.
     */
    public static function buy(Db $db, Ledger $ledger, string $op, int $buyer, int $owner, int $uid, int $count, int $price, int $now, ?array $expect = null, ?string $key = null): array
    {
        $refuse = static function (string $why, string $text) use ($ledger, $buyer, $op, $now): array {
            $ledger->log($buyer, 'refuse', ['sdb' => $op, 'why' => $why], $now);
            return ['status' => 'refused', 'why' => $why, 'text' => $text];
        };
        // Every buyer of this house waits here in turn: the second buyer of the last one finds it gone.
        $version = $db->value('SELECT version FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ? FOR UPDATE', [$owner]);
        $ops = $db->table(self::OPS);
        $had = $db->row("SELECT owner_id, actor_id, uid, kind, class_tsid, n, price, points, tags FROM {$ops} WHERE op = ? FOR UPDATE", [$op]);
        if ($had !== null) {
            if ((int) $had['actor_id'] !== $buyer || (int) $had['owner_id'] !== $owner || $had['kind'] !== 'buy') {
                return $refuse('gone', self::TEXT_NOT_SELLING);
            }
            $n = (int) $had['n'];
            $p = (int) $had['price'];
            $sold = self::opPoints($had['points'] ?? null);
            $got = self::opTags($had['tags'] ?? null)['got'];
            // #1528: what is for sale now, the kept ones left out.
            $keepNow = (int) ($db->value('SELECT keep_back FROM ' . $db->table(self::TABLE) . ' WHERE owner_id = ? AND uid = ?', [$owner, (int) $had['uid']]) ?? 0);
            return ['status' => 'settled', 'again' => true, 'class' => (string) $had['class_tsid'], 'uid' => (int) $had['uid'], 'n' => $n, 'price' => $p, 'total' => $n * $p,
                'stock' => self::stockOf($db, $owner, Neighbours::state($db, $owner), (int) $had['uid'], (string) $had['class_tsid'], $keepNow)] + ($sold !== null ? ['points' => $sold] : []) + ($got !== null ? ['tags' => $got] : []);
        }
        if ($buyer === $owner) {
            return $refuse('own', self::TEXT_OWN);
        }
        if ($count <= 0) {
            return $refuse('zero', self::TEXT_ZERO);
        }
        if (self::blocked($db, $owner, $buyer)) {
            return $refuse('blocked', self::blockingText($db, $owner));
        }
        if ($version === null) {
            return $refuse('gone', self::TEXT_NOT_SELLING);
        }
        $t = $db->table(self::TABLE);
        $box = $db->row("SELECT class_tsid, price, selling, income, keep_back FROM {$t} WHERE owner_id = ? AND uid = ? FOR UPDATE", [$owner, $uid]);
        if ($box === null || (int) $box['selling'] !== 1 || (int) $box['price'] <= 0) {
            return $refuse('gone', self::TEXT_NOT_SELLING);
        }
        $class = (string) $box['class_tsid'];
        // A class that may not trade (soulbound, no_trade: not in the ledger's table) is never sold, as the
        // cabinet path refuses it (cabinetMove): a box put on sale while its class still traded keeps its
        // stock, untouched, for the owner (Austin 2026-12-01: "Stop new sales; leave the item in the box").
        if (!Economy::shared()->tradeable($class)) {
            return $refuse('untradeable', self::TEXT_NOT_SELLING);
        }
        $state = Neighbours::state($db, $owner);
        // isForSale: a box up for sale itself sells as furniture, not what is in it (canVend).
        if (LedgerFurniture::opId(self::listingOf($db, $owner, $uid))) {
            return $refuse('gone', self::TEXT_NOT_SELLING);
        }
        // #1528: only what is past the owner's Keep back is for sale (read from the row locked above).
        $now_ = self::boxNow($db, $owner, $state, $uid, $class, (int) $box['keep_back']);
        $stock = $now_['stock'];
        if ($stock <= 0) {
            return $refuse('gone', self::TEXT_NOT_SELLING);
        }
        if ((int) $box['price'] !== $price) {
            return $refuse('price', self::TEXT_PRICE);
        }
        $n = min($count, $stock, self::BUY_MAX);
        $states = [];
        foreach ($buyer < $owner ? [$buyer, $owner] : [$owner, $buyer] as $id) {
            $states[$id] = $ledger->lock($id, $now);
        }
        $n = min($n, (int) ($states[$owner]['items'][$class] ?? 0));
        if ($n <= 0) {
            return $refuse('gone', self::TEXT_CANT_FIND);
        }
        // #922: the tools this sale takes (the box's oldest), exactly the ones the buyer was shown.
        $copies = $now_['points'];
        $sold = $copies === null ? null : array_slice($copies, 0, $n);
        if ($sold !== null && $expect !== null && array_slice($expect, 0, $n) !== $sold) {
            return $refuse('changed', self::TEXT_CHANGED);
        }
        // #1055: and their words, exactly the copies the store showed (the key of the first n).
        $soldOwn = $now_['tags'] === null ? null : array_slice($now_['tags'], 0, $n);
        if ($soldOwn !== null && array_filter($soldOwn, static fn ($t) => $t !== null) === []) {
            $soldOwn = null;
        }
        if ($key !== null && $key !== (self::keys($now_)[$n - 1] ?? '')) {
            return $refuse('changed', self::TEXT_CHANGED_COPIES);
        }
        $soldGot = $soldOwn === null ? null : self::soldWords($db, Economy::shared(), $owner, $class, $soldOwn, $now);
        $total = $n * $price;
        if ($states[$buyer]['currants'] < $total) {
            return $refuse('short', self::TEXT_AFFORD);
        }
        $bItems = $states[$buyer]['items'];
        $bItems[$class] = ($bItems[$class] ?? 0) + $n;
        self::move($db, $buyer, $states[$buyer]['currants'] - $total, $bItems, $states[$buyer]['items'], $now);
        $oItems = $states[$owner]['items'];
        $oItems[$class] -= $n;
        self::move($db, $owner, $states[$owner]['currants'], $oItems, $states[$owner]['items'], $now);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        // #922: each tool bought is its own item in the buyer's side, with its points ("r"); #1055: and its words ("t").
        $got = $sold === null && $soldGot === null ? self::goods([$class => $n], 0) : self::copyGoods($class, $sold ?? array_fill(0, $n, null), $soldGot);
        self::trade($db, $op, $buyer, self::goods([], $total), $got, $stamp);
        self::trade($db, $op . '-o', $owner, $got, self::goods([], 0), $stamp);
        $tagsJson = $soldOwn === null ? null : (string) json_encode(['own' => $soldOwn, 'got' => $soldGot], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $db->execute("INSERT INTO {$ops} (op, owner_id, actor_id, uid, kind, class_tsid, n, price, slot, points, tags, created_at) VALUES (?, ?, ?, ?, 'buy', ?, ?, ?, -1, ?, ?, ?)", [$op, $owner, $buyer, $uid, $class, $n, $price, $sold === null ? null : (string) json_encode($sold), $tagsJson, $stamp]);
        // this.income += total_cost; checkEmpty: a box that sells out stops selling. #1528: one with only
        // kept ones left keeps selling (it is not empty), and has nothing for sale until more go in.
        // I845: sold out, its slip goes with the last one.
        $left = $stock - $n;
        $more = $now_['held'] - $n > 0;
        $db->execute("UPDATE {$t} SET income = income + ?, selling = ?, " . ($more ? '' : 'slip = NULL, ') . 'updated_at = ? WHERE owner_id = ? AND uid = ?', [$total, $more ? 1 : 0, $stamp, $owner, $uid]);
        $ledger->log($buyer, 'sdb', ['sdb' => $op, 'from' => $owner, 'gave' => ['currants' => $total], 'got' => [$class => $n]], $now);
        $ledger->log($owner, 'sdb', ['sdb' => $op, 'to' => $buyer, 'gave' => [$class => $n], 'income' => $total], $now);
        return ['status' => 'settled', 'class' => $class, 'uid' => $uid, 'n' => $n, 'price' => $price, 'total' => $total, 'stock' => $left] + ($sold !== null ? ['points' => $sold] : []) + ($soldGot !== null ? ['tags' => $soldGot] : []);
    }

    /**
     * A key-holder's take from or put into the owner's cabinet (an inventory
     * move to or from a cabinet slot, CabinetDialog.as), in one transaction.
     */
    public static function cabinetMove(Db $db, Ledger $ledger, Economy $economy, array $pack, string $op, int $actor, int $owner, int $uid, string $kind, ?int $slot, string $class, int $n, int $now): array
    {
        $refuse = static function (string $why, string $text) use ($ledger, $actor, $op, $now): array {
            $ledger->log($actor, 'refuse', ['cabinet' => $op, 'why' => $why], $now);
            return ['status' => 'refused', 'why' => $why, 'text' => $text];
        };
        $version = $db->value('SELECT version FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ? FOR UPDATE', [$owner]);
        $ops = $db->table(self::OPS);
        $had = $db->row("SELECT owner_id, actor_id, uid, kind, class_tsid, n, slot FROM {$ops} WHERE op = ? FOR UPDATE", [$op]);
        $state = Neighbours::state($db, $owner);
        $row = self::cabinetRow($state, $uid);
        if ($had !== null) {
            if ((int) $had['actor_id'] !== $actor || (int) $had['owner_id'] !== $owner || $had['kind'] !== $kind) {
                return $refuse('gone', self::TEXT_WRONG);
            }
            return ['status' => 'settled', 'again' => true, 'kind' => $kind, 'class' => (string) $had['class_tsid'], 'uid' => (int) $had['uid'], 'slot' => (int) $had['slot'] >= 0 ? (int) $had['slot'] : null, 'n' => (int) $had['n'],
                'contents' => $row !== null ? self::cabinetNow($db, $owner, $row, $uid) : []];
        }
        if ($actor === $owner) {
            return $refuse('own', self::TEXT_OWN);
        }
        if (!self::hasKey($db, $owner, $actor, self::keyPlace($uid))) {
            return $refuse('key', self::TEXT_NO_KEY);
        }
        if (self::blocked($db, $owner, $actor)) {
            return $refuse('blocked', self::blockingText($db, $owner));
        }
        $cabinet = $row !== null ? (string) ($row->classTsid ?? '') : '';
        if ($version === null || !isset(self::CABINETS[$cabinet]) || !self::roomHeld($db, $owner, $uid)) {
            return $refuse('gone', self::TEXT_NOT_HERE);
        }
        if (LedgerFurniture::opId(self::listingOf($db, $owner, $uid))) {
            return $refuse('for_sale', self::TEXT_FOR_SALE);
        }
        $flags = (string) ($pack['classes'][$class][1] ?? '');
        if (!$economy->tradeable($class) || $class === 'contraband' || !isset($pack['classes'][$class]) || strpbrk($flags, 'xen') !== false) {
            return $refuse('cant', self::TEXT_CANT);
        }
        if (str_contains($flags, 't')) {
            return $refuse('tool', self::TEXT_TOOLS);
        }
        // Only counts move here, so a used bottle or powder would come back full: whatever the economy table gives
        // points (its uses, charges, wear or contents) is the owner's to move, as tools are. The game never asks.
        if ($economy->points($class) > 0) {
            return $refuse('uses', self::TEXT_USES);
        }
        if ($kind === 'put' && isset(self::FOOD_ONLY_CABINETS[$cabinet]) && !str_contains($flags, 'f')) {
            return $refuse('food_only', self::TEXT_FOOD_ONLY);
        }
        $max = (int) ($pack['classes'][$class][0] ?? 0);
        // #108: a bag the owner stored whole (what it holds, its name) moves only by the owner's hand.
        if ($kind === 'take' && self::holdsBag($row, $class, $slot)) {
            return $refuse('bag', self::TEXT_BAGS);
        }
        $contents = self::cabinetNow($db, $owner, $row, $uid);
        $own = self::wordsIn($row);
        $n = min($n, self::MOVE_MAX);
        if ($kind === 'take') {
            $have = 0;
            foreach ($contents as $i => $s) {
                if (is_array($s) && $s['classTsid'] === $class && ($slot === null || $slot === $i)) {
                    $have += $s['count'];
                }
            }
            $n = min($n, $have);
            if ($n <= 0) {
                return $refuse('gone', self::TEXT_SHORT);
            }
            // #1861: only counts move, so a copy with words of its own (a Note Pole's look, a Cubimal's name, a
            // Book) would come out without them: it stays for the owner's hand, and the plain ones go.
            $plain = 0;
            foreach ($contents as $i => $s) {
                if (is_array($s) && $s['classTsid'] === $class && ($slot === null || $slot === $i)) {
                    $plain += max(0, $s['count'] - ($own[$i] ?? 0));
                }
            }
            if ($n > $plain) {
                return $refuse('words', $economy->tagKind($class) === 'pole' ? self::TEXT_LOOK : self::TEXT_WORDS);
            }
        } else {
            $n = min($n, self::room($contents, $class, $max, $slot));
            if ($n <= 0) {
                return $refuse('full', self::TEXT_FULL);
            }
        }
        $states = [];
        foreach ($actor < $owner ? [$actor, $owner] : [$owner, $actor] as $id) {
            $states[$id] = $ledger->lock($id, $now);
        }
        $from = $kind === 'take' ? $owner : $actor;
        $to = $kind === 'take' ? $actor : $owner;
        if ((int) ($states[$from]['items'][$class] ?? 0) < $n) {
            // #754 (as #691): a put of items past today's limit, not yet in the ledger, says so.
            $waiting = $kind === 'put' ? $ledger->waitingFor($actor, ['items' => [$class => $n], 'currants' => 0], 'put', $now) : null;
            return $waiting !== null ? $refuse('waiting', $waiting['text']) : $refuse($kind === 'take' ? 'gone' : 'short', self::TEXT_SHORT);
        }
        $fItems = $states[$from]['items'];
        $fItems[$class] -= $n;
        self::move($db, $from, $states[$from]['currants'], $fItems, $states[$from]['items'], $now);
        $tItems = $states[$to]['items'];
        $tItems[$class] = ($tItems[$class] ?? 0) + $n;
        self::move($db, $to, $states[$to]['currants'], $tItems, $states[$to]['items'], $now);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $moved = self::goods([$class => $n], 0);
        $none = self::goods([], 0);
        // The key-holder's side, then the owner's (op-o): what each gave and got.
        self::trade($db, $op, $actor, $kind === 'put' ? $moved : $none, $kind === 'take' ? $moved : $none, $stamp);
        self::trade($db, $op . '-o', $owner, $kind === 'take' ? $moved : $none, $kind === 'put' ? $moved : $none, $stamp);
        $db->execute("INSERT INTO {$ops} (op, owner_id, actor_id, uid, kind, class_tsid, n, price, slot, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?)", [$op, $owner, $actor, $uid, $kind, $class, $n, $slot ?? -1, $stamp]);
        $ledger->log($actor, 'cabinet', ['cabinet' => $op, 'owner' => $owner, 'kind' => $kind, 'items' => [$class => $n]], $now);
        $ledger->log($owner, 'cabinet', ['cabinet' => $op, 'by' => $actor, 'kind' => $kind, 'items' => [$class => $n]], $now);
        return ['status' => 'settled', 'kind' => $kind, 'class' => $class, 'uid' => $uid, 'slot' => $slot, 'n' => $n, 'contents' => self::cabinetNow($db, $owner, $row, $uid)];
    }

    /** collect_currants: the box's income into the owner's ledger, once per collection op. Null: nothing to collect. */
    public static function collect(Db $db, Ledger $ledger, int $owner, int $uid, string $op, int $now): ?array
    {
        $ops = $db->table(self::OPS);
        $had = $db->row("SELECT owner_id, uid, kind, class_tsid, price FROM {$ops} WHERE op = ? FOR UPDATE", [$op]);
        if ($had !== null) {
            return (int) $had['owner_id'] === $owner && $had['kind'] === 'collect'
                ? ['status' => 'done', 'credit' => $op, 'currants' => (int) $had['price'], 'class' => (string) $had['class_tsid']]
                : null;
        }
        $t = $db->table(self::TABLE);
        $box = $db->row("SELECT class_tsid, income FROM {$t} WHERE owner_id = ? AND uid = ? FOR UPDATE", [$owner, $uid]);
        $income = $box !== null ? (int) $box['income'] : 0;
        if ($income <= 0) {
            return null;
        }
        $state = $ledger->lock($owner, $now);
        self::move($db, $owner, $state['currants'] + $income, $state['items'], $state['items'], $now);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        self::trade($db, $op, $owner, self::goods([], 0), self::goods([], $income), $stamp);
        $db->execute("INSERT INTO {$ops} (op, owner_id, actor_id, uid, kind, class_tsid, n, price, slot, created_at) VALUES (?, ?, ?, ?, 'collect', ?, 0, ?, -1, ?)", [$op, $owner, $owner, $uid, (string) $box['class_tsid'], $income, $stamp]);
        $db->execute("UPDATE {$t} SET income = 0, updated_at = ? WHERE owner_id = ? AND uid = ?", [$stamp, $owner, $uid]);
        $ledger->log($owner, 'sdb', ['collected' => $income, 'box' => $uid, 'op' => $op], $now);
        return ['status' => 'collected', 'credit' => $op, 'currants' => $income, 'class' => (string) $box['class_tsid']];
    }

    /**
     * set_selling_price / stop_selling: the price per unit for the box's class; 0 stops. #1528 $keep: how
     * many stay unsold, capped to the stack now (null: the box's own, capped the same). I845 $slip: the owner's
     * few words, cleaned (BoxSlips::named; null takes them off, false leaves the ones it sells this class with).
     */
    public static function setPrice(Db $db, int $owner, int $uid, int $price, int $now, ?int $keep = null, string|false|null $slip = false): void
    {
        $t = $db->table(self::TABLE);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        if ($price === 0) {
            $db->execute("UPDATE {$t} SET selling = 0, slip = NULL, updated_at = ? WHERE owner_id = ? AND uid = ?", [$stamp, $owner, $uid]);
            return;
        }
        $row = self::boxRow(Neighbours::state($db, $owner), $uid);
        if ($row === null || (string) ($row->classTsid ?? '') !== self::SDB) {
            throw new RestError('groddle_box_here', self::TEXT_NOT_HERE, 404);
        }
        $class = is_object($row->display ?? null) ? (string) ($row->display->classTsid ?? '') : '';
        if ($class === '' || (int) ($row->display->count ?? 0) <= 0) {
            throw new RestError('groddle_box_empty', self::TEXT_EMPTY_BOX, 400);
        }
        // I595 / G1353: an untradeable class (soulbound, no_trade, e.g. npc_combat_cubimal, greeter_twig)
        // may be displayed in a box, never priced for sale (stopping a legacy sale with price 0 still works above).
        if (!Economy::shared()->tradeable($class)) {
            throw new RestError('groddle_box_untradeable', self::TEXT_UNTRADEABLE, 400);
        }
        if (LedgerFurniture::opId(self::listingOf($db, $owner, $uid))) {
            throw new RestError('groddle_box_for_sale', self::TEXT_FOR_SALE, 400);
        }
        // #1528: never below 0, never past the stack in the box now (the stored save, less what is sold).
        $had = $db->row("SELECT class_tsid, selling, keep_back, slip FROM {$t} WHERE owner_id = ? AND uid = ? FOR UPDATE", [$owner, $uid]);
        $keep ??= $had !== null && (string) $had['class_tsid'] === $class ? (int) $had['keep_back'] : 0;
        $keep = self::keptOf($keep, self::boxNow($db, $owner, Neighbours::state($db, $owner), $uid, $class)['stock']);
        $was = $had !== null && (int) $had['selling'] === 1 && (string) $had['class_tsid'] === $class && (string) ($had['slip'] ?? '') !== '' ? (string) $had['slip'] : null;
        $slip = $slip === false ? $was : $slip;
        $db->execute("INSERT INTO {$t} (owner_id, uid, class_tsid, price, selling, income, updated_at, keep_back, slip) VALUES (?, ?, ?, ?, 1, 0, ?, ?, ?) ON DUPLICATE KEY UPDATE class_tsid = VALUES(class_tsid), price = VALUES(price), selling = 1, updated_at = VALUES(updated_at), keep_back = VALUES(keep_back), slip = VALUES(slip)", [$owner, $uid, $class, $price, $stamp, $keep, $slip]);
        if ($slip !== null && $slip !== $was) {
            BoxSlips::note($db, $owner, BoxSlips::place('home', $owner, $uid), $class, $slip, $now);
        }
    }

    /** PURE (#1528): what a Keep back holds of a stack: 0 to the stack, never more (the stack dropped below it: all of it). */
    public static function keptOf(int $keep, int $stack): int
    {
        return max(0, min($keep, $stack));
    }

    // —— Reading ——

    /** The owner's boxes (price, selling, income, stock) and their side of every op not applied yet. */
    public static function mine(Db $db, int $owner): array
    {
        $state = Neighbours::state($db, $owner);
        $economy = Economy::shared();
        $boxes = [];
        foreach ($db->rows('SELECT uid, class_tsid, price, selling, income, keep_back, slip FROM ' . $db->table(self::TABLE) . ' WHERE owner_id = ? ORDER BY uid LIMIT ' . self::BOXES_MAX, [$owner]) as $r) {
            $uid = (int) $r['uid'];
            $class = (string) $r['class_tsid'];
            $stock = self::stockOf($db, $owner, $state, $uid, $class);
            // A class that may not trade is not for sale (G1353, as shown() leaves it out for visitors): its
            // owner's list says so (Austin 2026-12-02, card sdbuntrade), the price kept for the record.
            $tradeable = $class === '' || $economy->tradeable($class);
            // #1528: the stock is the whole stack (the owner's); "keep", when any, what of it stays unsold.
            $kept = self::keptOf((int) $r['keep_back'], $stock);
            $boxes[] = ['uid' => $uid, 'class' => $class, 'price' => (int) $r['price'], 'selling' => (int) $r['selling'] === 1 && $stock > 0 && $tradeable, 'income' => (int) $r['income'], 'stock' => $stock]
                + ($kept > 0 ? ['keep' => $kept] : [])
                + ((int) $r['selling'] === 1 && $stock > 0 && (string) ($r['slip'] ?? '') !== '' ? ['slip' => (string) $r['slip']] : [])
                + ($tradeable ? [] : ['untradeable' => true]);
        }
        // #1055: a sale's words as the box kept them, so the owner's game takes those very copies.
        return ['boxes' => $boxes, 'ops' => array_map(static fn (array $o): array => ['op' => $o['op'] . '-o', 'uid' => $o['uid'], 'kind' => $o['kind'], 'class' => $o['class'], 'n' => $o['n'], 'slot' => $o['slot']] + ($o['tags'] !== null ? ['tags' => $o['tags']] : []), self::pending($db, $owner)), 'slip' => BoxSlips::MAX];
    }

    /**
     * What a visitor sees for sale in the owner's house: each selling box on
     * the ground floor with something left (getStoreInfo 1043-1061). A box
     * holding a class that may not trade is left out (G1353): buy refuses it,
     * and the item stays in the box (Austin 2026-12-01).
     * I1217: and each box just sold out, at stock 0 with "soldOut", so it is drawn faint to whoever comes in
     * (soldOut below).
     *
     * @return list<array{uid: int, class: string, price: int, stock: int, slip?: string, points?: list<?int>, soldOut?: true}>
     */
    public static function shown(Db $db, int $owner, ?object $state): array
    {
        $out = [];
        $economy = Economy::shared();
        foreach ($db->rows('SELECT uid, class_tsid, price, keep_back, slip FROM ' . $db->table(self::TABLE) . ' WHERE owner_id = ? AND selling = 1 AND price > 0 ORDER BY uid LIMIT ' . self::BOXES_MAX, [$owner]) as $r) {
            if (!$economy->tradeable((string) $r['class_tsid'])) {
                continue;
            }
            // #1528: only what is past the Keep back (a box whose whole stack is kept is left out).
            $now = self::boxNow($db, $owner, $state, (int) $r['uid'], (string) $r['class_tsid'], (int) $r['keep_back']);
            if ($now['stock'] > 0) {
                // #922: a box of tools names each one's own wear, in the order a sale takes them;
                // #1055: each copy's words (cleaned), and the keys a buy names.
                $class = (string) $r['class_tsid'];
                $words = $now['tags'] === null ? null : array_map(static fn ($t) => self::shownWords($economy, $class, $t), $now['tags']);
                $out[] = ['uid' => (int) $r['uid'], 'class' => $class, 'price' => (int) $r['price'], 'stock' => $now['stock']]
                    + ((string) ($r['slip'] ?? '') !== '' ? ['slip' => (string) $r['slip']] : [])
                    + ($now['points'] !== null ? ['points' => $now['points']] : [])
                    + ($words !== null && array_filter($words, static fn ($w) => $w !== null) !== [] ? ['tags' => $words] : [])
                    + ($now['points'] !== null || $now['tags'] !== null ? ['keys' => self::keys($now)] : []);
            }
        }
        return [...$out, ...self::soldOut($db, $owner, $state)];
    }

    /**
     * I1217 (bag_furniture_sdb.js previous_class_type: a box that sold out shows faintly what it sold, to
     * everyone): the boxes whose last one is bought while the owner's save still shows it in them, until their
     * game or catchUp() takes it out and writes the row's own `soldOut` (a class, for the picture alone: no
     * count reads it). Nothing here can be bought: the stock is 0, and the box itself no longer sells.
     *
     * @return list<array{uid: int, class: string, price: int, stock: int, soldOut: true}>
     */
    private static function soldOut(Db $db, int $owner, ?object $state): array
    {
        $out = [];
        foreach (self::pending($db, $owner) as $o) {
            $class = (string) (self::boxRow($state, $o['uid'])->display->classTsid ?? '');
            if ($o['kind'] !== 'buy' || isset($out[$o['uid']]) || $class === '' || $class !== $o['class']) {
                continue;
            }
            $box = $db->row('SELECT price, selling FROM ' . $db->table(self::TABLE) . ' WHERE owner_id = ? AND uid = ? AND class_tsid = ?', [$owner, $o['uid'], $class]);
            if ($box !== null && (int) $box['selling'] === 0 && self::boxNow($db, $owner, $state, $o['uid'], $class)['held'] === 0) {
                $out[$o['uid']] = ['uid' => $o['uid'], 'class' => $class, 'price' => (int) $box['price'], 'stock' => 0, 'soldOut' => true];
            }
        }
        return array_values($out);
    }

    /**
     * The owner's side of the box and cabinet ops their save has not applied
     * (its op-o not stamped), oldest first.
     *
     * @return list<array{op: string, uid: int, kind: string, class: string, n: int, slot: ?int}>
     */
    public static function pending(Db $db, int $owner, ?int $uid = null): array
    {
        $ops = $db->table(self::OPS);
        $trades = $db->table(Ledger::TRADES);
        $sql = "SELECT o.op, o.uid, o.kind, o.class_tsid, o.n, o.slot, o.tags, o.created_at FROM {$ops} o JOIN {$trades} t ON t.trade_id = CONCAT(o.op, '-o') WHERE o.owner_id = ? AND o.kind IN ('buy', 'take', 'put') AND t.status = 'settled' AND t.a_applied_at IS NULL";
        $args = [$owner];
        if ($uid !== null) {
            $sql .= ' AND o.uid = ?';
            $args[] = $uid;
        }
        $out = [];
        foreach ($db->rows($sql . ' ORDER BY o.created_at, o.op LIMIT ' . self::PENDING_MAX, $args) as $r) {
            // One in a home given up since is in no cabinet there is now (uid 0): the owner's game settles it with the pack.
            $before = self::ofBefore($db, $owner, (int) $r['uid'], (string) $r['created_at']);
            if ($before && $uid !== null) {
                continue;
            }
            $out[] = ['op' => (string) $r['op'], 'uid' => $before ? 0 : (int) $r['uid'], 'kind' => (string) $r['kind'], 'class' => (string) $r['class_tsid'], 'n' => (int) $r['n'], 'slot' => (int) $r['slot'] >= 0 ? (int) $r['slot'] : null,
                'tags' => self::opTags($r['tags'] ?? null)['own']];
        }
        return $out;
    }

    /**
     * What a box has for sale now: the stored save's count of the class, less
     * the purchases its save has not applied, never more than the owner's
     * ledger holds of the class. #1528: less the $keep the owner keeps back (what is for sale).
     */
    public static function stockOf(Db $db, int $owner, ?object $state, int $uid, string $class, int $keep = 0): int
    {
        return self::boxNow($db, $owner, $state, $uid, $class, $keep)['stock'];
    }

    /**
     * #922: the tools a box sells, in the order a sale takes them (the oldest first): each one's own
     * points from the stored save (display.points; null for a new one), less those the purchases its
     * save has not applied took, cut to what is for sale now (stockOf). Null for a box that keeps no
     * copies (a box of plain things).
     *
     * @return list<?int>|null
     */
    public static function copiesFor(Db $db, int $owner, ?object $state, int $uid, string $class): ?array
    {
        return self::boxNow($db, $owner, $state, $uid, $class)['points'];
    }

    /**
     * A box now, in the order a sale takes its copies (the oldest first): the stored save's display,
     * less what the purchases its save has not applied took, cut to what the owner's ledger holds.
     * `points` (#922) each copy's points and `tags` (#1055) each copy's words as the box keeps them,
     * each null when the box keeps no such list. A purchase took its copies by their words when it
     * named any (withoutSold; the game's js/home-storage.js takeSoldCopies), else off the front.
     * #1528: $keep, the owner's Keep back, leaves the newest copies out (a sale takes the oldest), so
     * `stock` and the lists are what is for sale; `held` is the whole stack, kept ones and all.
     *
     * @return array{stock: int, held: int, points: ?list<?int>, tags: ?list<mixed>}
     */
    public static function boxNow(Db $db, int $owner, ?object $state, int $uid, string $class, int $keep = 0): array
    {
        $row = self::boxRow($state, $uid);
        if ($row === null || (string) ($row->classTsid ?? '') !== self::SDB || !is_object($row->display ?? null) || (string) ($row->display->classTsid ?? '') !== $class) {
            return ['stock' => 0, 'held' => 0, 'points' => null, 'tags' => null];
        }
        $count = max(0, (int) ($row->display->count ?? 0));
        $hasPoints = is_array($row->display->points ?? null);
        $hasTags = is_array($row->display->tags ?? null);
        $points = $hasPoints ? array_values($row->display->points) : [];
        $tags = $hasTags ? json_decode((string) json_encode(array_values($row->display->tags)), true) : [];
        $copies = [];
        for ($i = 0; $i < $count; $i++) {
            $copies[] = ['r' => self::copyPoint($points[$i] ?? null), 't' => $tags[$i] ?? null];
        }
        foreach (self::pending($db, $owner, $uid) as $o) {
            if ($o['kind'] === 'buy' && $o['class'] === $class) {
                $copies = self::withoutSold($copies, $o['tags'], $o['n']);
            }
        }
        $held = (int) ($db->value('SELECT count FROM ' . $db->table(Ledger::ITEMS) . ' WHERE user_id = ? AND class_tsid = ?', [$owner, $class]) ?? 0);
        $copies = array_slice($copies, 0, max(0, min(count($copies), $held)));
        $whole = count($copies);
        $copies = array_slice($copies, 0, $whole - self::keptOf($keep, $whole));
        return [
            'stock' => count($copies),
            'held' => $whole,
            'points' => $hasPoints ? array_map(static fn (array $c): ?int => $c['r'], $copies) : null,
            'tags' => $hasTags ? array_map(static fn (array $c): mixed => $c['t'], $copies) : null,
        ];
    }

    /**
     * PURE (#1055): a box's copies ([{r, t}], oldest first) less the $n a purchase took: each copy it
     * named by its words ($sold, as the box kept them) wherever it stands, one not found having left
     * the box already (taken back to the pack); the rest off the front, copies with no words first.
     *
     * @param list<array{r: ?int, t: mixed}> $copies
     * @return list<array{r: ?int, t: mixed}>
     */
    public static function withoutSold(array $copies, ?array $sold, int $n): array
    {
        return self::takeSold($copies, $sold, $n)['rest'];
    }

    /**
     * PURE (#1055): withoutSold, and what the purchase took that the box no longer had: `missing` the
     * words of each named copy not found (taken back to the pack), `over` how many plain ones more.
     *
     * @param list<array{r: ?int, t: mixed}> $copies
     * @return array{rest: list<array{r: ?int, t: mixed}>, missing: list<mixed>, over: int}
     */
    public static function takeSold(array $copies, ?array $sold, int $n): array
    {
        $gone = [];
        $named = 0;
        $missing = [];
        foreach (array_slice(array_values($sold ?? []), 0, max(0, $n)) as $t) {
            if ($t === null) {
                continue;
            }
            $named++;
            $want = self::wordsKey($t);
            $found = false;
            foreach ($copies as $i => $c) {
                if (!isset($gone[$i]) && $c['t'] !== null && self::wordsKey($c['t']) === $want) {
                    $gone[$i] = true;
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $missing[] = $t;
            }
        }
        $rest = max(0, $n - $named);
        foreach ([true, false] as $plainFirst) {
            foreach ($copies as $i => $c) {
                if ($rest <= 0) {
                    break 2;
                }
                if (isset($gone[$i]) || ($plainFirst && $c['t'] !== null)) {
                    continue;
                }
                $gone[$i] = true;
                $rest--;
            }
        }
        return ['rest' => array_values(array_filter($copies, static fn (int $i): bool => !isset($gone[$i]), ARRAY_FILTER_USE_KEY)), 'missing' => $missing, 'over' => $rest];
    }

    /** One copy's words as compared (the same JSON the game's JSON.stringify writes for them). */
    private static function wordsKey(mixed $t): string
    {
        return (string) json_encode($t, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * PURE (#1055): a box's keys: keys[i] names exactly its first i + 1 copies as stored (points and
     * words), each the last one's hash chained on (sha256, 16 hex). A buy names the key of the copies it
     * takes; the game never makes one, it hands back the one it was shown.
     *
     * @param array{points: ?list<?int>, tags: ?list<mixed>, stock: int} $now
     * @return list<string>
     */
    public static function keys(array $now): array
    {
        $out = [];
        $k = '';
        for ($i = 0; $i < $now['stock']; $i++) {
            $k = substr(hash('sha256', $k . "\n" . self::wordsKey([$now['points'][$i] ?? null, $now['tags'][$i] ?? null])), 0, 16);
            $out[] = $k;
        }
        return $out;
    }

    /**
     * #1055: one copy's words as a visitor is shown them, cleaned as words that go to another player are
     * (CopyTags, the word filter): a note's title only (its words are the buyer's to read), a Plop's
     * seeds not at all (plop.js: unknown until examined). Null for none.
     */
    public static function shownWords(Economy $economy, string $class, mixed $t): mixed
    {
        $kind = $economy->tagKind($class);
        if ($t === null || $kind === '' || $kind === 'plop') {
            return null;
        }
        if ($kind === CopyTags::NOTE) {
            $note = CopyTags::clean($economy->tagRules(), 'note', self::packNote($t), (int) floor(microtime(true) * 1000));
            if (!is_array($note)) {
                return null;
            }
            return $note['title'] !== '' ? ['title' => $note['title']] : ['title' => '', 'body' => '…'];
        }
        return CopyTags::clean($economy->tagRules(), $kind, $t, (int) floor(microtime(true) * 1000));
    }

    /**
     * #1055: the words of the copies sold as the buyer gets them: checked (CopyTags), a note's writer
     * found as for a note left on the ground (GroundNotes::settledTag: the owner, unless the named
     * writer's very words reached them) and named (GroundNotes::outOne). Null each for none.
     *
     * @param list<mixed> $own
     * @return list<mixed>
     */
    public static function soldWords(Db $db, Economy $economy, int $owner, string $class, array $own, int $now): array
    {
        $out = [];
        foreach ($own as $t) {
            if ($t === null) {
                $out[] = null;
                continue;
            }
            if ($economy->tagKind($class) === CopyTags::NOTE) {
                $json = CopyTags::json($economy, $class, 1, self::packNote($t), $now * 1000);
                $out[] = $json === null ? null : GroundNotes::outOne($db, GroundNotes::settledTag($db, $owner, GroundNotes::claim(CopyTags::decode($json))));
                continue;
            }
            $json = CopyTags::json($economy, $class, 1, $t, $now * 1000);
            $out[] = $json === null ? null : CopyTags::decode($json);
        }
        return $out;
    }

    /**
     * PURE (#1055): a note's words as the pack keeps them (the game's js/street-furniture.js noteWords) as
     * its giver would send them, {title, body, author} (the game's js/copy-tags.js cleanNote): a street
     * note's own words win, and the writer is another player ("player:<id>") or the giver (0). Words
     * already in that shape pass as they are.
     */
    public static function packNote(mixed $t): mixed
    {
        if (!is_array($t) || array_key_exists('author', $t)) {
            return $t;
        }
        $pack = false;
        foreach (['lastEditor', 'initialTitle', 'initialText', 'remakeText', 'authorName', 'lastEdited', 'id'] as $k) {
            $pack = $pack || array_key_exists($k, $t);
        }
        if (!$pack) {
            return $t;
        }
        $title = is_string($t['initialTitle'] ?? null) && $t['initialTitle'] !== '' ? $t['initialTitle'] : ($t['title'] ?? '');
        $body = is_string($t['initialText'] ?? null) && $t['initialText'] !== ''
            ? html_entity_decode(str_replace('\\n', "\n", $t['initialText']), ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : ($t['body'] ?? '');
        $author = preg_match('/^player:(\d{1,15})$/', (string) ($t['lastEditor'] ?? ''), $m) === 1 ? (int) $m[1] : 0;
        return ['title' => $title, 'body' => $body, 'author' => $author];
    }

    /** One copy's points as a box keeps them (the game's js/home-storage.js boxCopyPoint): 0 to 1000000, or null for a new one. */
    public static function copyPoint(mixed $r): ?int
    {
        return is_int($r) || (is_float($r) && is_finite($r)) || (is_string($r) && is_numeric($r)) ? max(0, min(1000000, (int) $r)) : null;
    }

    /** An op's sold points as kept (json), or null for a sale of plain things. @return list<?int>|null */
    private static function opPoints(mixed $raw): ?array
    {
        $list = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        return is_array($list) ? array_map(static fn ($r): ?int => self::copyPoint($r), array_values($list)) : null;
    }

    /**
     * #1055: an op's sold words as kept ({"own": as the box kept them, "got": as the buyer got them}),
     * each null for a sale of copies with none.
     *
     * @return array{own: ?list<mixed>, got: ?list<mixed>}
     */
    public static function opTags(mixed $raw): array
    {
        $v = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $list = static fn ($l): ?array => is_array($l) && array_is_list($l) ? $l : null;
        return ['own' => $list($v['own'] ?? null), 'got' => $list($v['got'] ?? null)];
    }

    /**
     * #922: tools as trade goods, one item each with its points ("r", as LedgerDrop's and the auctions');
     * #1055: and its words ("t", as the buyer gets them).
     */
    private static function copyGoods(string $class, array $points, ?array $words = null): string
    {
        $list = [];
        foreach (array_values($points) as $i => $r) {
            $t = $words[$i] ?? null;
            $list[] = ['c' => $class, 'n' => 1] + ($r !== null ? ['r' => $r] : []) + ($t !== null ? ['t' => $t] : []);
        }
        return (string) json_encode(['items' => $list, 'currants' => 0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Where a box's uid stands: ['tower' => floor or null, 'apartment' => true for the owner's apartment,
     * 'id' => the room's piece id], with 'treehouse' => true for one in the owner's treehouse only (read it as
     * `$at['treehouse'] ?? false`); tower null and apartment false with no treehouse is the house's ground floor.
     * 'room' => the room number of an apartment or a treehouse past the first (#1746; read it as `$at['room'] ?? 0`).
     * A model home's says 'model' => true; a number in no home at all, 'none' => true. HomeKinds::readBox names the home.
     */
    public static function place(int $uid): array
    {
        $home = HomeKinds::readBox($uid);
        if ($home !== null) {
            $kind = $home['kind'] === '' ? 'none' : $home['kind'];
            return ['tower' => null, 'apartment' => $kind === HomeKinds::APARTMENT] + ($kind === HomeKinds::APARTMENT ? [] : [$kind => true])
                + ['id' => $home['id']] + ($home['room'] > 0 ? ['room' => $home['room']] : []);
        }
        if ($uid < self::TOWER_UID_BASE) {
            return ['tower' => null, 'apartment' => false, 'id' => $uid];
        }
        return ['tower' => intdiv($uid, self::TOWER_UID_BASE) - 1, 'apartment' => false, 'id' => $uid % self::TOWER_UID_BASE];
    }

    /** The uid of piece $id in the owner's apartment with that room number. */
    public static function apartmentUid(int $id, int $room = 0): int
    {
        return self::APARTMENT_UID_BASE + self::ROOM_UID * $room + $id;
    }

    /** The uid of piece $id in the owner's treehouse with that room number. */
    public static function treehouseUid(int $id, int $room = 0): int
    {
        return self::TREEHOUSE_UID_BASE + self::ROOM_UID * $room + $id;
    }

    /** The saved room a cabinet's number is in: homes.apartment, homes.apartmentRooms.<room> past the first (#1746), homes.modelRooms.<room>. @param array{kind: string, room: int, id: int} $home HomeKinds::readBox */
    private static function roomOf(?object $homes, array $home): ?object
    {
        return HomeKinds::savedRoom($homes, $home['kind'], $home['room']);
    }

    /** #1746: whether the owner holds the home a cabinet's uid is in, asked only of one past the first (a model home always is). */
    private static function roomHeld(Db $db, int $owner, int $uid): bool
    {
        $home = HomeKinds::readBox($uid);
        return $home === null || $home['kind'] === HomeKinds::HOUSE || ($home['kind'] !== '' && Quarter::holdsRoom($db, $owner, $home['kind'], $home['room']));
    }

    /** Whether a cabinet's move at $at (UTC, as stored) was in a home given up since, whose number the owner's next home of the kind has. */
    private static function ofBefore(Db $db, int $owner, int $uid, string $at): bool
    {
        $home = HomeKinds::readBox($uid);
        $since = $home === null || $home['kind'] === '' ? null : Quarter::heldSince($db, $owner, $home['kind'], $home['room']);
        return $since !== null && $at < $since;
    }

    /** The place whose key opens a cabinet: the home it is in (I772: that very one), else the house; '' for a number in no home. */
    public static function keyPlace(int $uid): string
    {
        $home = HomeKinds::readBox($uid);
        return $home === null ? Neighbours::PLACE_HOUSE : Neighbours::placeName($home['kind'], $home['room']);
    }

    /** The placed row a cabinet's uid names: on the house's ground floor, or in another of the owner's homes (cabinets stay off the Tower). */
    public static function cabinetRow(?object $state, int $uid): ?object
    {
        $home = HomeKinds::readBox($uid);
        if ($home === null) {
            return self::place($uid)['tower'] === null ? LedgerFurniture::placed($state, $uid) : null;
        }
        $homes = $state?->systems?->features?->homes ?? null;
        $placed = self::roomOf(is_object($homes) ? $homes : null, $home)?->placed ?? null;
        foreach (is_array($placed) ? $placed : [] as $row) {
            if (is_object($row) && is_numeric($row->id ?? null) && (int) $row->id === $home['id'] && $home['id'] > 0) {
                return $row;
            }
        }
        return null;
    }

    /** The uid of piece $id on Tower floor $floor. */
    public static function towerUid(int $floor, int $id): int
    {
        return self::TOWER_UID_BASE * ($floor + 1) + $id;
    }

    /** The placed row a box's uid names: on the house's ground floor, or on a floor of the Tower. */
    public static function boxRow(?object $state, int $uid): ?object
    {
        if (HomeKinds::readBox($uid) !== null) {
            return null;
        }
        $at = self::place($uid);
        if ($at['tower'] === null) {
            return LedgerFurniture::placed($state, $uid);
        }
        if ($at['tower'] < 0 || $at['tower'] >= self::TOWER_FLOORS || $at['id'] <= 0) {
            return null;
        }
        $floors = $state?->systems?->features?->homes?->towerDecor ?? null;
        $placed = is_array($floors) && is_object($floors[$at['tower']] ?? null) ? ($floors[$at['tower']]->placed ?? null) : null;
        foreach (is_array($placed) ? $placed : [] as $row) {
            if (is_object($row) && is_numeric($row->id ?? null) && (int) $row->id === $at['id']) {
                return $row;
            }
        }
        return null;
    }

    /** A cabinet's slots now: the stored save's, with the ops its save has not applied. */
    public static function cabinetNow(Db $db, int $owner, object $row, int $uid): array
    {
        $class = (string) ($row->classTsid ?? '');
        $slots = self::slots($class, json_decode((string) json_encode($row->contents ?? []), true));
        $pack = LedgerStarter::table();
        $own = self::wordsIn($row);
        foreach (self::pending($db, $owner, $uid) as $o) {
            $max = (int) ($pack['classes'][$o['class']][0] ?? 0);
            self::applyOne($slots, $o['kind'], $o['class'], $o['n'], $o['slot'], $max, $own);
        }
        return $slots;
    }

    /**
     * #1861: how many copies in each slot of a stored cabinet keep words of their own (js/home-storage.js
     * `tags`: a Note Pole's look, a Cubimal's name): slot => count, slots with none left out.
     *
     * @return array<int, int>
     */
    public static function wordsIn(object $row): array
    {
        $out = [];
        foreach (is_array($row->contents ?? null) ? array_values($row->contents) : [] as $i => $s) {
            $tags = is_object($s) && is_array($s->tags ?? null) ? array_slice($s->tags, 0, LedgerMath::count($s->count ?? 0)) : [];
            $n = count(array_filter($tags, static fn (mixed $t): bool => $t !== null));
            if ($n > 0) {
                $out[$i] = $n;
            }
        }
        return $out;
    }

    /**
     * #1861: a slot with $left copies after a key-holder's take: the plain ones went (cabinetMove), the last
     * first, so what stays keeps its own points and words. Never more off than the slot has plain ones.
     *
     * @param array<string, mixed> $slot
     * @return array<string, mixed>
     */
    public static function withoutPlain(array $slot, int $left): array
    {
        if (!is_array($slot['tags'] ?? null)) {
            return $slot;
        }
        $had = LedgerMath::count($slot['count'] ?? 0);
        $tags = array_pad(array_slice(array_values($slot['tags']), 0, $had), $had, null);
        $points = is_array($slot['points'] ?? null) ? array_pad(array_slice(array_values($slot['points']), 0, $had), $had, null) : null;
        for ($i = $had - 1; $i >= 0 && count($tags) > $left; $i--) {
            if ($tags[$i] === null) {
                array_splice($tags, $i, 1);
                if ($points !== null) {
                    array_splice($points, $i, 1);
                }
            }
        }
        $slot['tags'] = $tags;
        if ($points !== null) {
            $slot['points'] = $points;
        }
        return $slot;
    }

    /**
     * #108: whether a take of $class would reach a stored bag that holds something, has a
     * name or a sort (js/home-storage.js slotHoldsBag): the slot named, or any slot of the class.
     */
    public static function holdsBag(object $row, string $class, ?int $slot): bool
    {
        foreach (is_array($row->contents ?? null) ? $row->contents : [] as $i => $s) {
            if (!is_object($s) || (string) ($s->classTsid ?? '') !== $class || ($slot !== null && $slot !== $i)) {
                continue;
            }
            if ((is_array($s->contents ?? null) && $s->contents !== []) || (is_string($s->name ?? null) && trim($s->name) !== '')
                || (is_string($s->sort ?? null) && $s->sort !== '')) {
                return true;
            }
        }
        return false;
    }

    /** Whether a placed row holds anything (a box's display, a cabinet's slots): canSell. */
    public static function holdsSomething(object $row): bool
    {
        // #1881 (ours): a Giant's Wall Crest with its Icon in it (the game's js/giant-crests.js).
        if (($row->imbued ?? false) === true) {
            return true;
        }
        if (is_object($row->display ?? null) && (int) ($row->display->count ?? 0) > 0) {
            return true;
        }
        foreach (is_array($row->contents ?? null) ? $row->contents : [] as $s) {
            if (is_object($s) && (int) ($s->count ?? 0) > 0) {
                return true;
            }
        }
        return false;
    }

    /** Whether holder has a key to owner's place (Neighbours::keyIn: the house's, or the apartment's). */
    public static function hasKey(Db $db, int $owner, int $holder, string $place = Neighbours::PLACE_HOUSE): bool
    {
        return Neighbours::keyIn($db, $owner, $holder, $place);
    }

    /** inc_houses.js 452-457: what a blocked visitor hears in a house or apartment, "<Name> is blocking you." */
    public static function blockingText(Db $db, int $owner): string
    {
        $name = (new Characters($db))->namesOf([$owner])[$owner] ?? '';
        return $name !== '' ? $name . ' is blocking you.' : Neighbours::TEXT_BLOCKED;
    }

    private static function blocked(Db $db, int $owner, int $other): bool
    {
        return $db->value('SELECT 1 FROM ' . $db->table(Buddies::IGNORES) . ' WHERE user_id = ? AND ignored_id = ?', [$owner, $other]) !== null;
    }

    /** The furniture listing of a piece (LedgerFurniture), or null. */
    private static function listingOf(Db $db, int $owner, int $uid): ?string
    {
        $v = $db->value('SELECT id FROM ' . $db->table(LedgerFurniture::TABLE) . " WHERE owner_id = ? AND uid = ? AND status = 'listed'", [$owner, $uid]);
        return is_string($v) ? $v : null;
    }

    // —— The cabinet's slots (js/home-storage.js normalizeContents, cabinetPut, cabinetTake) ——

    /** Slots as the save keeps them: capacity long, null or ['classTsid' => c, 'count' => n]. */
    public static function slots(string $cabinet, mixed $raw): array
    {
        [$cols, $rows] = self::CABINETS[$cabinet] ?? [0, 0];
        $list = is_array($raw) ? array_values($raw) : [];
        $out = [];
        for ($i = 0; $i < $cols * $rows; $i++) {
            $s = $list[$i] ?? null;
            $c = is_array($s) ? ($s['classTsid'] ?? null) : null;
            $n = is_array($s) ? LedgerMath::count($s['count'] ?? 0) : 0;
            $out[] = is_string($c) && $c !== '' && $n > 0 ? ['classTsid' => $c, 'count' => $n] : null;
        }
        return $out;
    }

    /** How many of a class the slots take (into $slot only, when named); $max 0 is no limit. */
    public static function room(array $slots, string $class, int $max, ?int $slot = null): int
    {
        $cap = $max > 0 ? $max : self::MOVE_MAX;
        $one = static fn (mixed $s): int => $s === null ? $cap : ($s['classTsid'] === $class ? max(0, $cap - $s['count']) : 0);
        if ($slot !== null) {
            return array_key_exists($slot, $slots) ? $one($slots[$slot]) : 0;
        }
        $room = 0;
        foreach ($slots as $s) {
            $room += $one($s);
        }
        return $room;
    }

    /** One op on the slots: take from the slot named, then the last stacks; put in the slot named, then top up, then empty slots. $own (wordsIn): how many copies in a slot keep words, taken only when nothing plain is left (#1861). Returns what it could not carry. */
    public static function applyOne(array &$slots, string $kind, string $class, int $n, ?int $slot, int $max, array $own = []): int
    {
        $cap = $max > 0 ? $max : PHP_INT_MAX;
        $left = $n;
        if ($kind === 'take') {
            $order = $slot !== null ? [$slot] : [];
            for ($i = count($slots) - 1; $i >= 0; $i--) {
                $order[] = $i;
            }
            foreach ([$own, []] as $keep) {
                foreach ($order as $i) {
                    $s = $slots[$i] ?? null;
                    if ($left <= 0 || !is_array($s) || $s['classTsid'] !== $class) {
                        continue;
                    }
                    $k = min(max(0, $s['count'] - ($keep[$i] ?? 0)), $left);
                    $left -= $k;
                    $slots[$i] = $s['count'] - $k > 0 ? ['classTsid' => $class, 'count' => $s['count'] - $k] : null;
                }
            }
            return $left;
        }
        if ($kind === 'put') {
            $fill = static function (int $i) use (&$slots, &$left, $class, $cap): void {
                $s = $slots[$i] ?? null;
                if ($left <= 0 || ($s !== null && $s['classTsid'] !== $class)) {
                    return;
                }
                $have = $s['count'] ?? 0;
                $k = min(max(0, $cap - $have), $left);
                if ($k > 0) {
                    $slots[$i] = ['classTsid' => $class, 'count' => $have + $k];
                    $left -= $k;
                }
            };
            if ($slot !== null && array_key_exists($slot, $slots)) {
                $fill($slot);
            }
            foreach ($slots as $i => $s) {
                if ($s !== null && $s['classTsid'] === $class) {
                    $fill($i);
                }
            }
            foreach ($slots as $i => $s) {
                if ($s === null) {
                    $fill($i);
                }
            }
            return $left;
        }
        return $left;
    }

    // —— A missed op on load (Ledger::catchUp) ——

    /** The owner's side of a purchase or a key-holder's move: sdb-/cab- <16 hex> -o. */
    public static function isOwnerSide(string $id): bool
    {
        return preg_match('/^(sdb|cab)-[0-9a-f]{16}-o$/', $id) === 1;
    }

    /**
     * Applies the owner's side of an op to a stored save, as the owner's game
     * does when it hears (js/home-storage.js applyOwnerOp): the box loses what
     * was bought, the cabinet loses or gains the stack; what the house can no
     * longer carry comes out of (or goes into) the pack. The id joins the
     * trade slice's applied list.
     */
    public static function catchUp(Db $db, array $entries, int $user, array $p): array
    {
        $op = substr($p['trade'], 0, -2);
        $o = $db->row('SELECT uid, kind, class_tsid, n, slot, points, tags, created_at FROM ' . $db->table(self::OPS) . ' WHERE op = ? AND owner_id = ?', [$op, $user]);
        $raw = $entries['playerState'] ?? null;
        $state = is_string($raw) && $raw !== '' ? json_decode($raw, false) : null;
        if ($o === null || !$state instanceof \stdClass || in_array($p['trade'], LedgerMath::applied($entries), true)) {
            return LedgerMath::applyTrade($entries, $p['trade'], $p['gave'], $p['got']);
        }
        $at = self::place((int) $o['uid']);
        $homes = $state->systems->features->homes ?? null;
        $home = HomeKinds::readBox((int) $o['uid']);
        $decor = $home !== null ? self::roomOf(is_object($homes) ? $homes : null, $home) : ($at['tower'] === null ? ($homes->decor ?? null) : ($homes->towerDecor[$at['tower']] ?? null));
        $placed = $decor instanceof \stdClass && is_array($decor->placed ?? null) ? $decor->placed : [];
        $uid = $at['id'];
        $class = (string) $o['class_tsid'];
        $n = (int) $o['n'];
        $kind = (string) $o['kind'];
        $row = null;
        foreach ($placed as $r) {
            if ($r instanceof \stdClass && (int) ($r->id ?? 0) === $uid) {
                $row = $r;
            }
        }
        // I1278: a piece sent to another floor since keeps the number it had: the move is that one's.
        $row ??= $home === null ? HomePieceFloor::sentOn($state, (int) $o['uid']) : null;
        // A move in a home given up since goes into the pack, or out of it while it has them: the cabinet here now is the next home's.
        if ($row !== null && self::ofBefore($db, $user, (int) $o['uid'], (string) $o['created_at']) && ($kind === 'put' || LedgerMath::count($state->inventory->{$class} ?? 0) >= $n)) {
            $row = null;
        }
        $left = $n;
        $sold = $kind === 'buy' ? self::opTags($o['tags'] ?? null)['own'] : null;
        $fromPack = $sold ?? [];
        if ($kind === 'buy' && $row !== null && ($row->display ?? null) instanceof \stdClass && (string) ($row->display->classTsid ?? '') === $class) {
            $have = LedgerMath::count($row->display->count ?? 0);
            // #922: the tools sold were the box's oldest (copiesFor), so they come off the front;
            // #1055: a copy sold by its words is that copy, wherever it stands (takeSold), or, taken
            // back meanwhile, that copy in the pack (below).
            $points = is_array($row->display->points ?? null) ? array_values($row->display->points) : null;
            $tags = is_array($row->display->tags ?? null) ? json_decode((string) json_encode(array_values($row->display->tags)), true) : null;
            $copies = [];
            for ($i = 0; $i < $have; $i++) {
                $copies[] = ['r' => $points === null ? null : ($points[$i] ?? null), 't' => $tags[$i] ?? null];
            }
            $took = self::takeSold($copies, $sold, $n);
            $left = count($took['missing']) + $took['over'];
            $fromPack = $took['missing'];
            $rest = $took['rest'];
            if ($points !== null) {
                $row->display->points = array_map(static fn (array $c) => $c['r'], $rest);
            }
            if ($tags !== null) {
                $kept = array_map(static fn (array $c) => $c['t'], $rest);
                if (array_filter($kept, static fn ($t) => $t !== null) === []) {
                    unset($row->display->tags);
                } else {
                    $row->display->tags = json_decode((string) json_encode($kept), false);
                }
            }
            $row->display->count = count($rest);
            if ($row->display->count <= 0) {
                unset($row->display, $row->selling);
                // I1217: sold out, the box remembers what it sold (the game's js/home-storage.js sdbSoldOut).
                $row->soldOut = $class;
            }
        } elseif (($kind === 'take' || $kind === 'put') && $row !== null && isset(self::CABINETS[(string) ($row->classTsid ?? '')])) {
            $slots = self::slots((string) $row->classTsid, json_decode((string) json_encode($row->contents ?? []), true));
            // Keep each slot's tool wear and words as the save had them: only the counts change here.
            $before = json_decode((string) json_encode($row->contents ?? []), true);
            $max = (int) (LedgerStarter::table()['classes'][$class][0] ?? 0);
            $slot = (int) $o['slot'] >= 0 ? (int) $o['slot'] : null;
            $left = self::applyOne($slots, $kind, $class, $n, $slot, $max, self::wordsIn($row));
            $row->contents = array_map(static function (?array $s, int $i) use ($before, $kind): mixed {
                if ($s === null) {
                    return null;
                }
                $was = is_array($before[$i] ?? null) ? $before[$i] : null;
                if ($was !== null && $kind === 'take') {
                    $was = self::withoutPlain($was, $s['count']);
                }
                $out = (object) ['classTsid' => $s['classTsid'], 'count' => $s['count']];
                if ($was !== null && ($was['classTsid'] ?? null) === $s['classTsid'] && is_array($was['points'] ?? null)) {
                    $out->points = array_slice($was['points'], 0, $s['count']);
                }
                // ... and each copy's own words (a Cubimal's name ...: the game's js/home-storage.js tags).
                if ($was !== null && ($was['classTsid'] ?? null) === $s['classTsid'] && is_array($was['tags'] ?? null)) {
                    $out->tags = array_slice($was['tags'], 0, $s['count']);
                }
                // #108: a stored bag keeps what it holds and its name.
                if ($was !== null && ($was['classTsid'] ?? null) === $s['classTsid'] && $s['count'] === 1) {
                    if (is_array($was['contents'] ?? null) && $was['contents'] !== []) {
                        $out->contents = json_decode((string) json_encode($was['contents']), false);
                    }
                    if (is_string($was['name'] ?? null) && $was['name'] !== '') {
                        $out->name = $was['name'];
                    }
                }
                return $out;
            }, $slots, array_keys($slots));
        }
        if ($left > 0) {
            // What the house no longer carries comes out of, or goes into, the pack.
            if (!($state->inventory ?? null) instanceof \stdClass) {
                $state->inventory = new \stdClass();
            }
            $inv = $state->inventory;
            $have = LedgerMath::count($inv->{$class} ?? 0);
            if ($kind !== 'put') {
                // #1055, W168: a copy sold that was taken back to the pack leaves the pack, that very copy: all of the
                // sale's when the box had none of them, else the named ones it lacked. The rest go as any do: plain first.
                $points = $left === $n ? self::opPoints($o['points'] ?? null) : null;
                $stacks = [];
                foreach (array_slice(array_values($points ?? $fromPack), 0, $left) as $i => $_) {
                    $stacks[] = ['n' => 1, 'r' => $points[$i] ?? null, 't' => $fromPack[$i] ?? null];
                }
                LedgerCopies::leave($state, $class, $have, min($have, $left), [...$stacks, ['n' => $left - count($stacks)]]);
            }
            $inv->{$class} = max(0, $have + ($kind === 'put' ? $left : -$left));
        }
        if (!($state->systems->features->{LedgerMath::TRADE_SLICE} ?? null) instanceof \stdClass) {
            $state->systems->features->{LedgerMath::TRADE_SLICE} = new \stdClass();
        }
        $slice = $state->systems->features->{LedgerMath::TRADE_SLICE};
        $applied = is_array($slice->applied ?? null) ? $slice->applied : [];
        $applied[] = $p['trade'];
        $slice->applied = array_values(array_slice($applied, -LedgerMath::APPLIED_KEEP));
        $entries['playerState'] = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $entries;
    }

    /** #922: the buyer's side of a purchase from a box: sdb- <16 hex>. */
    public static function isBuyerSide(string $id): bool
    {
        return preg_match('/^sdb-[0-9a-f]{16}$/', $id) === 1;
    }

    /**
     * #922: the buyer's side applied to a stored save that missed it (the trade's counts, as any
     * trade), and the tools bought keep the wear the store showed: the newest copies of the class
     * take each one's points (js/tools.js copies, LedgerDrop::withToolPoints).
     */
    public static function catchUpBuyer(Db $db, array $entries, int $user, array $p): array
    {
        $o = $db->row('SELECT class_tsid, n, points, tags FROM ' . $db->table(self::OPS) . " WHERE op = ? AND actor_id = ? AND kind = 'buy'", [$p['trade'], $user]);
        $sold = $o === null ? null : self::opPoints($o['points'] ?? null);
        // #1055: and the words each copy came with (as the buyer got them; a Plop's seeds aside).
        $got = $o === null ? null : self::opTags($o['tags'] ?? null)['got'];
        $class = $o === null ? '' : (string) $o['class_tsid'];
        $words = $got !== null && Economy::shared()->tagKind($class) !== 'plop' ? $got : null;
        if (($sold === null || $sold === []) && $words === null || in_array($p['trade'], LedgerMath::applied($entries), true)) {
            return LedgerMath::applyTrade($entries, $p['trade'], $p['gave'], $p['got']);
        }
        $raw = $entries['playerState'] ?? null;
        $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $had = LedgerMath::count(is_array($state) ? ($state['inventory'][$class] ?? 0) : 0);
        $entries = LedgerMath::applyTrade($entries, $p['trade'], $p['gave'], $p['got']);
        return LedgerDrop::withToolPoints($entries, $class, $sold ?? array_fill(0, (int) $o['n'], null), $had, 1, null, $words);
    }

    // —— Helpers ——

    /** Public for HallSocial (a group hall's cabinet and shop settle the same way). */
    public static function trade(Db $db, string $id, int $user, string $gave, string $got, string $stamp): void
    {
        $db->execute('INSERT INTO ' . $db->table(Ledger::TRADES) . " (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, ?, ?, ?, ?)", [$id, $user, $gave, $got, $stamp, $stamp]);
    }

    /** Sets a ledger row's currants and the items that changed (LedgerFurniture::move). */
    public static function move(Db $db, int $user, int $currants, array $after, array $before, int $now): void
    {
        $db->execute('UPDATE ' . $db->table(Ledger::TABLE) . ' SET currants = ?, updated_at = ? WHERE user_id = ?', [max(0, $currants), gmdate('Y-m-d H:i:s', $now), $user]);
        $items = $db->table(Ledger::ITEMS);
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $c) {
            $n = (int) ($after[$c] ?? 0);
            if ($n === (int) ($before[$c] ?? 0)) {
                continue;
            }
            if ($n <= 0) {
                $db->execute("DELETE FROM {$items} WHERE user_id = ? AND class_tsid = ?", [$user, (string) $c]);
            } else {
                $db->execute("INSERT INTO {$items} (user_id, class_tsid, count) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE count = VALUES(count)", [$user, (string) $c, $n]);
            }
        }
    }

    /** @param array<string,int> $items */
    public static function goods(array $items, int $currants): string
    {
        $list = [];
        foreach ($items as $c => $n) {
            $list[] = ['c' => (string) $c, 'n' => (int) $n];
        }
        return (string) json_encode(['items' => $list, 'currants' => $currants], JSON_UNESCAPED_SLASHES);
    }
}
