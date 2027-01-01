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
 * Stacks dropped on a public street for everyone (register G332): in the
 * original a dropped stack lay in the location for whoever picked it up
 * first (GameServerJS items/include/takeable.js takeable_drop 157-213,
 * takeable_pickup_conditions 5-51, takeable_pickup 53-102). The realtime
 * server (groddle-afternoon-server drops.go) decides who is on the street,
 * the dropper's 100 px guard and who asked first; this keeps the stacks and
 * moves the goods through the ledger (Ledger, G335):
 *
 *   POST groddle/v1/ledger/drop       (the realtime server, signed: ServiceCall)
 *        {"op":"drop-<16 hex>","id":7,"street":"LA5…","x":1200,"y":-120,"item":{"c":"apple","n":3,"r"?:40}}
 *        200 {"status":"settled"} | 409 {"status":"refused","why":"type|short|waiting","text":"…","c"?,"clears"?}
 *   (waiting, #691: the pack holds it but it is past today's limit, not in the ledger until the next
 *   00:00 UTC, clears; Ledger::waitingFor)
 *
 *   The stack leaves the dropper's ledger at once, recorded as a settled
 *   trade with nobody (groddle_trades, b_id 0, as LedgerSpend does), and
 *   waits in groddle_drops, in nobody's ledger.
 *
 *   POST groddle/v1/ledger/drop/take  (signed) {"op":"drop-…","id":9,"why":"pickup"|"return"}
 *        200 {"status":"settled","op":"drop-…-t","item":{…}} | 409 {"status":"refused","why":"gone","by":9}
 *        | 409 {"status":"refused","why":"rare","text":"This does not belong to you!"}
 *
 *   A rare item (Economy::rare, the rare_item classes) is its dropper's alone: anyone else's
 *   take is refused (R64; rare_item canPickup, antique_spigot.js 326-334, Austin 2026-12-01
 *   "Owner only, like Glitch"). A rare stack already on the ground keeps its dropper.
 *
 *   The first take has it: the stack goes into the taker's ledger, recorded
 *   as a settled credit with nobody (a: the taker, who got it; the id
 *   <op>-t, as ButlerParcels' <op>-in). Asking again for the same taker
 *   answers as recorded; anyone else hears it is gone. A return is the
 *   dropper's own take of a stack nobody picked up (drops.go dropKeep).
 *
 *   POST groddle/v1/ledger/drop/take  (signed) {"op":"drop-…","id":9,"why":"pickup","n":3,"from":10}
 *        200 {"status":"settled","op":"drop-…-t10","item":{…,"n":3},"n":7}
 *        | 409 {"status":"refused","why":"gone","by":9} | 409 {"status":"refused","why":"stale","n":7}
 *
 *   A part of the stack (G560, Pick up how many: main.js 3227-3240 splits
 *   the stack, the rest stays on the ground): n of the from the realtime
 *   server holds, with n < from. Its credit is <op>-t<from>: a stack's count
 *   only ever falls (takes, bites), so each part taken has its own id, and
 *   the server's retry of the same ask finds it recorded and answers as
 *   recorded. A take on a count the stack no longer has (two at once, or an
 *   answer the server missed) is refused as stale with the count there is,
 *   so nobody takes more than lies there. The row keeps the rest; a whole
 *   take or a return later moves what is left under <op>-t.
 *
 *   POST groddle/v1/ledger/drop/eat   (signed) {"op":"drop-…","from":3}
 *        200 {"status":"settled","n":2} | 409 {"status":"refused","why":"gone|stale"}
 *
 *   A street Piggy ate one of the stack (GameServerJS items/npc_piggy.js
 *   onFoodPathing 1489-1500, apiConsume(1); the realtime server's
 *   objects_pigs.go decides which Piggy and when). The stack is in nobody's
 *   ledger, so only its count moves; from is the count the server holds, so
 *   asking again answers as recorded. The last one eaten leaves the row
 *   'eaten'. A dropper's missed drop still applies what was dropped (the
 *   trade's goods), a picker's take what was there when they took it.
 *
 *   POST groddle/v1/ledger/drop/place (signed) {"op":"drop-…","id":7,"street":"LA5…","x":1200,"y":-120,"item":{"c":"plop","n":1,"t"?:{…}}}
 *        200 {"status":"settled"} | 409 {"status":"refused","why":"type","text":"…"}
 *
 *   A stack the street makes (G605): a Plop a fed street Piggy leaves (npc_animal doPlop
 *   1315-1350) or the Piglet a Potion of Animal Youth leaves where its Piggy stood
 *   (potion_animal_youth.js onPour 547-569). It comes out of nobody's ledger, so no trade is
 *   recorded for it: the row waits under the player whose act made it (dropper_id, for the
 *   realtime server's 100 px guard and a return after its keep), an outcome of that act
 *   (logged as "place"). Recorded once per op. From then on it is any stack on the ground.
 *
 *   POST groddle/v1/ledger/drops      (signed) {}  → {"stacks":[{id, by, name, street, x, y, c, n, r?, at}]}
 *        every stack on the ground, for a realtime server that has just started; {"street":"HOUSE-7"}
 *        one place's (G1224: drops.go asks when someone joins a house or Tower floor, for the old
 *        floor drops HouseFloors moved there on the owner's load).
 *
 *   On a house or Tower floor (HOUSE-<owner>, TOWER-<owner>-<floor>) a drop may name a like stack:
 *   POST groddle/v1/ledger/drop {…, "into":"drop-…", "max"?:9999}
 *        200 {"status":"settled","into":"drop-…","joined":2,"in":3,"n":1}   (no "into": it lies on its own)
 *   takeable_drop put the stack in with apiPutItemIntoPosition, which merged it into a like stack
 *   there below its stackmax (GameServerJS items/include/takeable.js 202-207; Eleven Location.addItem
 *   475-503): as many as the stack takes join it in the drop's own transaction, the rest lies on its
 *   own ("n"). A stack takes only from its own dropper (joins; Austin 2026-11-24: each row keeps its
 *   dropper, so drops.go's return after dropKeep never sends anyone's goods to someone else). The
 *   drop keeps its row, 'merged' when all of it joined, so its op is found as any drop's. A pile there
 *   has no stack limit for any class, only the most a stack holds anywhere (pileCap, 9999; Austin
 *   2026-11-24: "Let's remove the pile limits", a difference from Glitch, whose stackmax capped every
 *   pile); a tool or a class whose copies carry words never joins. The site reads the pile from its own
 *   table: the "max" drops.go sends is not needed (a realtime server from before sent the stackmax).
 *
 *   POST groddle/v1/ledger/drop/move  (signed) {"op":"move-<16 hex>","id":<owner>,"drop":"drop-…","street":"HOUSE-7","x":900,"y":620,"into"?:"drop-…","max"?:9999}
 *        200 {"status":"settled","n":3,"x":900,"y":620,"into"?,"joined"?,"in"?} | 409 {"status":"refused","why":"place|gone"}
 *   The owner's Decoration Mode move of a stack on their floor (main.js doModifyItem 4852-4890 moved any
 *   stack in the house, merging onto a like one): it stays on the ground for everyone, recorded once per
 *   move op on the row.
 *
 *   POST groddle/v1/ledger/drop/shift (signed) {"op":"shift-<16 hex>","id":<owner>,"streets":["HOUSE-7","HOUSE-7-1","HOUSE-7-2"],"from":1750,"dx":-150}
 *        200 {"status":"settled","moved":[{"id":"drop-…","x":1600}]} | 409 {"status":"refused","why":"place"}
 *   G1327: the owner un-expanded their house (or a Tower floor). homes_unexpand (GameServerJS
 *   locations/inc_homes.js 154-183) moved every item in the last 300 px 150 px left (166-172), ground
 *   stacks too; drops.go (drops_shift.go) sends the shift and this moves every stack on the ground on those
 *   floors at x >= from by dx in one transaction, recorded once per op (groddle_ledger_credited kind
 *   "shift"): asked again it moves nothing more and answers where the stacks it moved lie now.
 *
 *   POST groddle/v1/ledger/drop/carry (signed) {"op":"carry-<16 hex>","id":<owner>,"street":"HOUSE-7","moves":[{"drop":"drop-…","street":"HOUSE-7-1","x":300,"y":153}]}
 *        200 {"status":"settled","carried":[{"id":"drop-…","street":"HOUSE-7-1","x":300,"y":153}]} | 409 {"status":"refused","why":"place"}
 *   Lane roofkeep: the owner's house changed (a style kept, a floor built). As GameServerJS items/include/
 *   furniture.js applyUpgrade 15-80 set what lay on the old style's plats on the new style's top line, the
 *   owner's game says where each stack on the old house goes, and drops.go (drops_carry.go) sends it: on their
 *   home street or a floor of their house, each stack still on the ground there goes to its place (the same
 *   street, or from a floor of the house to another floor of it), all in one transaction, recorded once per op
 *   (groddle_ledger_credited kind "carry"): asked again it moves nothing more and answers where they lie now.
 *
 *   POST groddle/v1/ledger/drop/wear  (signed) {"op":"drop-…","id":<owner>,"from":100,"r":79}
 *        200 {"status":"settled","r":79} | 409 {"status":"refused","why":"gone|place|stale|bad","r"?:<its points>}
 *   #964: the owner's Crafty Bot used a tool lying on their shared floor (their house, a Tower floor or
 *   their home street), and the tool it held wears, as Glitch (npc_crafty_bot.js wearTool 3143-3186):
 *   its points go from `from` (what drops.go holds; a row with no points is a new tool) to `r`, never
 *   up and never below 0. A tool at 0 stays where it lies, broken. A row whose points moved since is
 *   refused as stale with its points.
 *
 *   A merge raises a stack's count, which a part's id (<op>-t<from>) relied on never happening: each
 *   rise moves the stack's generation on, and a part of a grown stack is <op>-t<from>-g<gen>, so an id
 *   recorded before the rise is never answered "as recorded" for a new take (partId).
 *
 *   GET  groddle/v1/drops             the signed-in player's drops and takes their save has not applied
 *        {"drops":[{"op","side":"dropped"|"took","id","item":{c,n,r?},"why"?}]}
 *
 * Each save applies a drop or a take through the trade slice's applied list
 * (features/drops-mp-feature.js, ledgerReceipt), and until it does a write
 * is compared as if it had not happened; a load applies it to the stored
 * save (Ledger::catchUp, a plain stack in or out of the pack).
 *
 * Streets: a public street's tsid; a player's home street, house (with its back
 * yard), the house's upper floors and Tower floors as the realtime server names them with "-" for "_"
 * (HOME-<owner>, HOUSE-<owner>, HOUSE-<owner>-<floor>, TOWER-<owner>-<floor>; drops.go dropSiteStreet,
 * G627, G1190 and R5, G1313), all within the street rule below.
 *
 * A Note keeps its words on the ground (#891, GroundNotes): a drop's "t" is the note's title, body and
 * the writer the game names, kept as the row's tag once the writer is found; a take, the ground list
 * and a missed op send them out with the writer's name, and a load applies them to the carried notes.
 * A wrapped Gift Box (Austin 2026-12-25: "build the presents so anyone can find them"; from #1828) lies on a
 * public street for whoever finds it, still wrapped (takeable.js 157-213 moved the bag_gift_box_wrapped
 * itemstack with its hiddenItems; bag_gift_box_wrapped.js verbs.drop 174-193, verbs.pickup 78-98):
 *   POST groddle/v1/ledger/drop {…,"item":{"c":"bag_gift_box_wrapped","n":1},"box":[{c,n,r?,t?}],"ref":"w2"}
 *   POST groddle/v1/ledger/drop/take → {…,"item":{"c":"bag_gift_box_wrapped","n":1},"box":[…]}
 * The box and the one to three stacks in it leave the dropper's ledger together and wait in the row's own
 * `box` column, which no list of the ground carries: only the take's answer says what is inside. The taker
 * gets the same box; a load that missed either side moves it as LedgerGift::apply does a give's box. Never at
 * a home (a present set down there stays its owner's, in their save).
 *
 * Ours: only a class the ledger carries (Economy) is shared; the game drops
 * anything else as its own, as in solo. Words: inc_trading.js:456 for a
 * dropper whose ledger lacks the stack.
 */
final readonly class LedgerDrop
{
    public const TABLE = 'groddle_drops';

    public const DROP = '/groddle/v1/ledger/drop';
    public const TAKE = '/groddle/v1/ledger/drop/take';
    public const GROUND = '/groddle/v1/ledger/drops';
    public const EAT = '/groddle/v1/ledger/drop/eat';
    public const PLACE = '/groddle/v1/ledger/drop/place';
    public const MOVE = '/groddle/v1/ledger/drop/move';
    public const SHIFT = '/groddle/v1/ledger/drop/shift';
    public const WEAR = '/groddle/v1/ledger/drop/wear';
    public const CARRY = '/groddle/v1/ledger/drop/carry';

    /** Lane roofkeep: the most stacks one carry moves (drops.go carryMax). */
    public const CARRY_MAX = 60;

    /** G1327: homes_unexpand's one shift (inc_homes.js:170, x - 150), and a room x no house reaches. */
    public const SHIFT_DX = -150;
    public const SHIFT_FROM_MAX = 100000;

    /** Stacks one list carries (drops.go holds 60 a street; a house or Tower floor any number, G1224). */
    public const LIST_MAX = 50000;

    public const TEXT_SHORT = "You don't have enough of that item.";
    public const TEXT_TYPE = "That can't be dropped for others to find.";
    /** rare_item canPickup (antique_spigot.js:332). */
    public const TEXT_RARE = 'This does not belong to you!';
    /** I357 (Austin Option B): Nudgery III mid-air placement in owned homes only. */
    public const FLOAT_SKILL = 'nudgery_3';
    public const TEXT_FLOAT_SKILL = 'You need Nudgery III (Steward) to place items in mid-air.';
    /**
     * The row's `floated`: what holds a stack where it was put, off the floor. 0 nothing (it lies on the floor),
     * 1 mid-air (Nudgery III, I357), HELD_OPEN the owner's own table, with "Guests may take this" on (I1613).
     */
    public const HELD_OPEN = 2;
    public const TEXT_OPEN_PLACE = "Guests can't take things from here."; // ours, I1613
    public const TEXT_FLOAT_PLACE = 'Mid-air placement only works in your own home street or rooms.';

    private const NONE = '{"items":[],"currants":0}';

    /** #891: the Note, whose words its stack keeps (GroundNotes). */
    private const NOTE = 'note';

    /** A wrapped Gift Box on the ground (settleBox, boxOf). */
    public const WRAPPED = 'bag_gift_box_wrapped';

    public function __construct(private Seams $minn)
    {
    }

    // —— The realtime server ——

    #[Route(Method::Post, self::DROP, policy: new Policy(Access::Public))]
    public function drop(Request $request): Response
    {
        $this->signed($request, self::DROP);
        $body = json_decode($request->body, true);
        $drop = is_array($body) ? self::call($body) : null;
        if ($drop === null) {
            throw new RestError('groddle_ledger_invalid', 'Not a drop.', 400);
        }
        $db = $this->minn->db;
        $out = Ledger::atomically($db, fn () => self::settle($db, Ledger::fromSeams($this->minn), $drop, time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    #[Route(Method::Post, self::PLACE, policy: new Policy(Access::Public))]
    public function place(Request $request): Response
    {
        $this->signed($request, self::PLACE);
        $body = json_decode($request->body, true);
        $drop = is_array($body) ? self::call($body) : null;
        if ($drop === null) {
            throw new RestError('groddle_ledger_invalid', 'Not a placed stack.', 400);
        }
        $db = $this->minn->db;
        $out = Ledger::atomically($db, fn () => self::put($db, Ledger::fromSeams($this->minn), $drop, time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    #[Route(Method::Post, self::MOVE, policy: new Policy(Access::Public))]
    public function moveOnFloor(Request $request): Response
    {
        $this->signed($request, self::MOVE);
        $body = json_decode($request->body, true);
        $m = is_array($body) ? self::moveCall($body) : null;
        if ($m === null) {
            throw new RestError('groddle_ledger_invalid', 'Not a move.', 400);
        }
        $db = $this->minn->db;
        $out = Ledger::atomically($db, fn () => self::moveStack($db, Ledger::fromSeams($this->minn), $m, time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    #[Route(Method::Post, self::SHIFT, policy: new Policy(Access::Public))]
    public function shift(Request $request): Response
    {
        $this->signed($request, self::SHIFT);
        $body = json_decode($request->body, true);
        $s = is_array($body) ? self::shiftCall($body) : null;
        if ($s === null) {
            throw new RestError('groddle_ledger_invalid', 'Not a shift.', 400);
        }
        $db = $this->minn->db;
        $out = Ledger::atomically($db, fn () => self::shiftStacks($db, Ledger::fromSeams($this->minn), $s, time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    #[Route(Method::Post, self::CARRY, policy: new Policy(Access::Public))]
    public function carry(Request $request): Response
    {
        $this->signed($request, self::CARRY);
        $body = json_decode($request->body, true);
        $c = is_array($body) ? self::carryCall($body) : null;
        if ($c === null) {
            throw new RestError('groddle_ledger_invalid', 'Not a carry.', 400);
        }
        $db = $this->minn->db;
        $out = Ledger::atomically($db, fn () => self::carryStacks($db, Ledger::fromSeams($this->minn), $c, time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    #[Route(Method::Post, self::WEAR, policy: new Policy(Access::Public))]
    public function wearRoute(Request $request): Response
    {
        $this->signed($request, self::WEAR);
        $body = json_decode($request->body, true);
        $op = is_array($body) ? ($body['op'] ?? null) : null;
        $id = is_array($body) ? ($body['id'] ?? null) : null;
        $from = is_array($body) ? ($body['from'] ?? null) : null;
        $r = is_array($body) ? ($body['r'] ?? null) : null;
        if (!self::opId($op) || !is_int($id) || $id <= 0 || !is_int($from) || !is_int($r) || $from < 1 || $from > 1000000 || $r < 0) {
            throw new RestError('groddle_ledger_invalid', 'Not a wear.', 400);
        }
        $db = $this->minn->db;
        $out = Ledger::atomically($db, fn () => self::wear($db, Ledger::fromSeams($this->minn), $op, $id, $from, $r, time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /** The owner of a place whose shared floor is theirs: a house or Tower floor (floorOwner), or their home street. */
    public static function placeOwner(string $street): int
    {
        if (preg_match('/^HOME-([1-9][0-9]{0,17})$/', $street, $m) === 1) {
            return (int) $m[1];
        }
        return self::floorOwner($street);
    }

    /**
     * PURE (#964): why `$id` may not wear the tool on `$row` from `$from` to `$r` points ('' when they may):
     * 'gone' (not on the ground), 'place' (not on their own floor), 'stale' (its points moved), 'bad'
     * (wear goes only down, never below 0).
     *
     * @param array{status: string, street: string, points: mixed}|null $row
     */
    public static function mayWear(?array $row, int $id, int $from, int $r): string
    {
        if ($row === null || ($row['status'] ?? '') !== 'ground') {
            return 'gone';
        }
        if (self::placeOwner((string) $row['street']) !== $id) {
            return 'place';
        }
        if ($row['points'] !== null && (int) $row['points'] !== $from) {
            return 'stale';
        }
        return $r >= 0 && $r < $from ? '' : 'bad';
    }

    /** @return array{status: string, why?: string, r?: int} */
    public static function wear(Db $db, Ledger $ledger, string $op, int $id, int $from, int $r, int $now): array
    {
        $drops = $db->table(self::TABLE);
        $row = $db->row("SELECT status, street, points FROM {$drops} WHERE id = ? FOR UPDATE", [$op]);
        $why = self::mayWear($row, $id, $from, $r);
        if ($why !== '') {
            return ['status' => 'refused', 'why' => $why] + ($why === 'stale' ? ['r' => (int) $row['points']] : []);
        }
        $db->execute("UPDATE {$drops} SET points = ? WHERE id = ?", [$r, $op]);
        $ledger->log($id, 'drop_wear', ['drop' => $op, 'from' => $from, 'r' => $r], $now);
        return ['status' => 'settled', 'r' => $r];
    }

    #[Route(Method::Post, self::TAKE, policy: new Policy(Access::Public))]
    public function take(Request $request): Response
    {
        $this->signed($request, self::TAKE);
        $body = json_decode($request->body, true);
        $op = is_array($body) ? ($body['op'] ?? null) : null;
        $id = is_array($body) ? ($body['id'] ?? null) : null;
        $why = is_array($body) ? ($body['why'] ?? null) : null;
        $n = is_array($body) ? ($body['n'] ?? null) : null;
        $from = is_array($body) ? ($body['from'] ?? null) : null;
        if (!self::opId($op) || !is_int($id) || $id <= 0 || !in_array($why, ['pickup', 'return'], true) || !self::part($why, $n, $from)) {
            throw new RestError('groddle_ledger_invalid', 'Not a pickup.', 400);
        }
        $db = $this->minn->db;
        $out = Ledger::atomically($db, fn () => self::give($db, Ledger::fromSeams($this->minn), $op, $id, $why, time(), $n, $from));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    #[Route(Method::Post, self::EAT, policy: new Policy(Access::Public))]
    public function eat(Request $request): Response
    {
        $this->signed($request, self::EAT);
        $body = json_decode($request->body, true);
        $op = is_array($body) ? ($body['op'] ?? null) : null;
        $from = is_array($body) ? ($body['from'] ?? null) : null;
        if (!self::opId($op) || !is_int($from) || $from < 1 || $from > 9999) {
            throw new RestError('groddle_ledger_invalid', 'Not a bite.', 400);
        }
        $out = Ledger::atomically($this->minn->db, fn () => $this->bite($op, $from, time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /**
     * One of a stack on the ground eaten, once for each count the server held.
     *
     * @param array{status: string, count: int} $row the row as it stands (status, count)
     * @return array{status: string, n?: int, why?: string, set?: array{status: string, count: int}}
     */
    public static function biteOf(array $row, int $from): array
    {
        $count = (int) $row['count'];
        if ($row['status'] === 'eaten' && $count === 0 && $from === 1) {
            return ['status' => 'settled', 'n' => 0];
        }
        if ($row['status'] !== 'ground') {
            return ['status' => 'refused', 'why' => 'gone'];
        }
        if ($count === $from - 1) {
            return ['status' => 'settled', 'n' => $count];
        }
        if ($count !== $from) {
            return ['status' => 'refused', 'why' => 'stale'];
        }
        $left = $count - 1;
        return ['status' => 'settled', 'n' => $left, 'set' => ['status' => $left > 0 ? 'ground' : 'eaten', 'count' => $left]];
    }

    /** @return array{status: string, n?: int, why?: string} */
    private function bite(string $op, int $from, int $now): array
    {
        $db = $this->minn->db;
        $drops = $db->table(self::TABLE);
        $row = $db->row("SELECT dropper_id, class_tsid, count, status FROM {$drops} WHERE id = ? FOR UPDATE", [$op]);
        if ($row === null) {
            return ['status' => 'refused', 'why' => 'gone'];
        }
        $out = self::biteOf(['status' => (string) $row['status'], 'count' => (int) $row['count']], $from);
        if (isset($out['set'])) {
            $set = $out['set'];
            unset($out['set']);
            if ($set['status'] === 'eaten') {
                $db->execute("UPDATE {$drops} SET count = 0, status = 'eaten', why = 'eaten', taken_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s', $now), $op]);
            } else {
                $db->execute("UPDATE {$drops} SET count = ? WHERE id = ?", [$set['count'], $op]);
            }
            Ledger::fromSeams($this->minn)->log((int) $row['dropper_id'], 'eaten', ['drop' => $op, 'ate' => [(string) $row['class_tsid'] => 1], 'left' => $set['count']], $now);
        }
        return $out;
    }

    #[Route(Method::Post, self::GROUND, policy: new Policy(Access::Public))]
    public function ground(Request $request): Response
    {
        $this->signed($request, self::GROUND);
        $db = $this->minn->db;
        // G1224: {"street": "HOUSE-7"} lists one place (drops.go refresh: stacks moved there on the owner's load).
        $street = $request->json()['street'] ?? null;
        $one = is_string($street) && preg_match('/^[A-Za-z0-9-]{1,32}$/', $street) === 1;
        $rows = $db->rows('SELECT id, dropper_id, street, x, y, floated, class_tsid, count, points, tag, created_at FROM ' . $db->table(self::TABLE) . " WHERE status = 'ground'" . ($one ? ' AND street = ?' : '') . ' ORDER BY created_at, id LIMIT ' . self::LIST_MAX, $one ? [$street] : []);
        // #891: a note's writer is named too.
        $who = array_map(static fn (array $r): int => (int) $r['dropper_id'], $rows);
        foreach ($rows as $r) {
            if ($r['class_tsid'] === self::NOTE) {
                array_push($who, ...GroundNotes::peopleOf($r['tag'] ?? null));
            }
        }
        $names = (new Characters($db))->namesOf(array_values(array_unique(array_filter($who))));
        return Response::json(['stacks' => self::stacksOut($rows, $names)]);
    }

    /**
     * Ground rows as the lists carry them (ground, homeFloors): { id, by, name, street, x, y, c, n, at, r?, t? }.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, string> $names
     * @return list<array<string, mixed>>
     */
    public static function stacksOut(array $rows, array $names): array
    {
        $out = [];
        foreach ($rows as $r) {
            $by = (int) $r['dropper_id'];
            $row = ['id' => (string) $r['id'], 'by' => $by, 'name' => $names[$by] ?? 'Someone', 'street' => (string) $r['street'], 'x' => (int) $r['x'], 'y' => (int) $r['y'],
                'c' => (string) $r['class_tsid'], 'n' => (int) $r['count'], 'at' => (int) strtotime((string) $r['created_at'] . ' UTC')];
            if ((int) ($r['floated'] ?? 0) === self::HELD_OPEN) {
                $row['open'] = true;
            } elseif (!empty($r['floated'])) {
                $row['float'] = true;
            }
            if ($r['points'] !== null) {
                $row['r'] = (int) $r['points'];
            }
            // One copy's own words (CopyTags): a named Cubimal lies on the street with its name.
            if (isset($r['tag']) && ($t = CopyTags::decode($r['tag'])) !== null && (int) $r['count'] === 1) {
                $row['t'] = $r['class_tsid'] === self::NOTE ? GroundNotes::out($t, $names) : $t;
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * A drop as the realtime server sends it, checked: null when it is not one.
     *
     * @return array{op: string, id: int, street: string, x: int, y: int, c: string, n: int, r: ?int, t?: string}|null
     */
    public static function call(array $body): ?array
    {
        $op = $body['op'] ?? null;
        $id = $body['id'] ?? null;
        $street = $body['street'] ?? null;
        $item = $body['item'] ?? null;
        $x = $body['x'] ?? 0;
        $y = $body['y'] ?? 0;
        if (!self::opId($op) || !is_int($id) || $id <= 0 || !is_string($street) || preg_match('/^[A-Za-z0-9-]{1,32}$/', $street) !== 1
            || !is_int($x) || !is_int($y) || abs($x) > 1000000 || abs($y) > 1000000 || !is_array($item)) {
            return null;
        }
        $c = $item['c'] ?? null;
        $n = $item['n'] ?? null;
        if (!is_string($c) || preg_match('/^[a-z0-9_]{1,64}$/', $c) !== 1 || !is_int($n) || $n < 1 || $n > 9999) {
            return null;
        }
        if ($c === self::WRAPPED) {
            $box = $n === 1 && self::placeOwner($street) === 0 ? self::boxCall($body['box'] ?? null) : null;
            $ref = $body['ref'] ?? '';
            return $box === null ? null : ['op' => $op, 'id' => $id, 'street' => $street, 'x' => $x, 'y' => $y, 'c' => $c, 'n' => 1, 'r' => null,
                'box' => $box, 'ref' => is_string($ref) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $ref) === 1 ? $ref : ''];
        }
        $r = is_int($item['r'] ?? null) && $item['r'] >= 0 && $item['r'] <= 1000000 ? $item['r'] : null;
        // The dropper's own copy's words, checked again (the realtime server checked them first).
        $t = isset($item['t']) ? CopyTags::json(Economy::shared(), $c, $n, $item['t']) : null;
        $out = ['op' => $op, 'id' => $id, 'street' => $street, 'x' => $x, 'y' => $y, 'c' => $c, 'n' => $n, 'r' => $r] + ($t !== null ? ['t' => $t] : []);
        // #891: a Note's words (GroundNotes): the claim, until settle finds its writer. A note goes down one at a time.
        if ($c === self::NOTE) {
            if ($n !== 1) {
                return null;
            }
            $out['note'] = GroundNotes::claim($item['t'] ?? null);
        }
        // The like stack it lands on (a house or Tower floor, drops.go); its pile is the site's own (pileCap).
        $into = $body['into'] ?? null;
        if (self::opId($into) && $into !== $op) {
            $out += ['into' => $into];
        }
        // I357: explicit opt-in Nudgery III mid-air placement (omitted when false so wire shape stays minimal).
        if (($body['float'] ?? false) === true) {
            $out += ['float' => true];
        }
        if (($body['open'] ?? false) === true) {
            $out += ['open' => true];
        }
        return $out;
    }

    /**
     * What is inside a wrapped box, checked (ButlerParcels::boxOf): one to three stacks of different classes, never
     * a box, a bag, furniture, an element (gifts.go giftNoBoxRe) or a note (its writing goes only on its own).
     *
     * @return list<array{c: string, n: int, r?: int, t?: mixed}>|null
     */
    public static function boxCall(mixed $box): ?array
    {
        if (!is_array($box) || !array_is_list($box) || $box === []) {
            return null;
        }
        $gave = [LedgerGift::BOX => 1];
        foreach ($box as $it) {
            $c = is_array($it) ? ($it['c'] ?? null) : null;
            $n = is_array($it) ? ($it['n'] ?? null) : null;
            if (!is_string($c) || !is_int($n) || $c === self::NOTE || preg_match('/^(bag_|furniture_|element_)|^npc_crafty_bot$/', $c) === 1) {
                return null;
            }
            $gave[$c] = $n;
        }
        ksort($gave);
        $out = ButlerParcels::boxOf($box, ['items' => $gave, 'currants' => 0]);
        return $out === [] ? null : $out;
    }

    /**
     * A row's wrapped box: { items, ref }, or null for any other stack.
     *
     * @return array{items: list<array{c: string, n: int, r?: int, t?: mixed}>, ref: string}|null
     */
    public static function boxOf(mixed $raw): ?array
    {
        $box = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $items = is_array($box) && is_array($box['items'] ?? null) ? array_values($box['items']) : [];
        return $items === [] ? null : ['items' => $items, 'ref' => (string) ($box['ref'] ?? '')];
    }

    /**
     * A wrapped Gift Box set down on a public street, settled once per op (settle): the box and everything in it
     * leave the dropper's ledger at once, or nothing does.
     *
     * @return array{status: string, why?: string, text?: string}
     */
    private static function settleBox(Db $db, Ledger $ledger, array $drop, int $now): array
    {
        $t = $db->table(Ledger::TRADES);
        $counts = ButlerParcels::countsOf(['box' => $drop['box']]);
        $goods = ['items' => $counts, 'currants' => 0];
        $held = $db->row("SELECT status FROM {$t} WHERE trade_id = ? FOR UPDATE", [$drop['op']]);
        if ($held !== null) {
            return $held['status'] === 'settled' ? ['status' => 'settled'] : ($ledger->waitingFor($drop['id'], $goods, 'drop', $now) ?? ['status' => 'refused', 'why' => 'short', 'text' => self::TEXT_SHORT]);
        }
        foreach (array_keys($counts) as $c) {
            // A rare item is its owner's alone on the ground (give, R64), so it can't go down hidden in a box either.
            if (!Economy::shared()->tradeable((string) $c) || Economy::shared()->rare((string) $c)) {
                $ledger->log($drop['id'], 'refuse', ['drop' => $drop['op'], 'why' => 'type', 'c' => $c], $now);
                return ['status' => 'refused', 'why' => 'type', 'text' => self::TEXT_TYPE];
            }
        }
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $gave = self::goodsOf($counts);
        // Red-team 12-19, as a give's box: never more wear left on a tool than the giver's stored save says.
        $worn = LedgerGift::heldWear(Neighbours::storedState($db, $drop['id']), [['c' => LedgerGift::BOX, 'n' => 1], ...$drop['box']], true, $drop['ref']);
        $state = $ledger->lock($drop['id'], $now);
        foreach ($counts as $c => $n) {
            if (($state['items'][$c] ?? 0) < $n) {
                $db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'void', ?, 0, ?, ?, NULL, ?)", [$drop['op'], $drop['id'], $gave, self::NONE, $stamp]);
                $waiting = $ledger->waitingFor($drop['id'], $goods, 'drop', $now);
                $ledger->log($drop['id'], 'refuse', ['drop' => $drop['op'], 'why' => $waiting === null ? 'short' : 'waiting', 'c' => $c, 'n' => $n], $now);
                return $waiting ?? ['status' => 'refused', 'why' => 'short', 'text' => self::TEXT_SHORT];
            }
        }
        foreach ($counts as $c => $n) {
            self::move($db, $drop['id'], $state, (string) $c, -$n, $now);
        }
        $db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, ?, ?, ?, ?)", [$drop['op'], $drop['id'], $gave, self::NONE, $stamp, $stamp]);
        $box = json_encode(['ref' => $drop['ref'], 'items' => array_slice($worn, 1)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $db->execute('INSERT INTO ' . $db->table(self::TABLE) . " (id, dropper_id, street, x, y, class_tsid, count, box, status, created_at) VALUES (?, ?, ?, ?, ?, ?, 1, ?, 'ground', ?)", [
            $drop['op'], $drop['id'], $drop['street'], $drop['x'], $drop['y'], self::WRAPPED, $box, $stamp,
        ]);
        $ledger->log($drop['id'], 'drop', ['drop' => $drop['op'], 'street' => $drop['street'], 'gave' => $counts, 'box' => true], $now);
        return ['status' => 'settled'];
    }

    /** Whether a trade is a wrapped box's drop (its dropper's side), for Ledger::applyOne. */
    public static function isBoxDrop(Db $db, string $trade): bool
    {
        return self::opId($trade) && self::boxOf($db->value('SELECT box FROM ' . $db->table(self::TABLE) . ' WHERE id = ? AND class_tsid = ?', [$trade, self::WRAPPED])) !== null;
    }

    /** One side of a wrapped box's drop or take on a stored save: the box out of (or into) the gifts slice (LedgerGift::apply). */
    public static function applyBox(array $entries, string $side, string $trade, array $box, int $user, int $at): array
    {
        // Who left it on the street is never told: the taker's box names nobody.
        return LedgerGift::apply($entries, $side, ['op' => $trade, 'from' => 0, 'to' => $user, 'items' => [['c' => LedgerGift::BOX, 'n' => 1], ...$box['items']], 'box' => true,
            'ref' => $side === 'gave' ? $box['ref'] : '', 'note' => null, 'at' => $at]);
    }

    /** Ledger::catchUp for a wrapped box's drop that the dropper's save missed. */
    public static function catchUpBoxDrop(Db $db, array $entries, int $user, array $p): array
    {
        $box = self::boxOf($db->value('SELECT box FROM ' . $db->table(self::TABLE) . ' WHERE id = ?', [$p['trade']]));
        return $box === null ? $entries : self::applyBox($entries, 'gave', $p['trade'], $box, $user, 0);
    }

    /** I357: whether the player's stored multiplayer save has learned Nudgery III (nudgery_3). */
    public static function hasNudgeryFloatSkill(Db $db, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $stored = $db->value('SELECT data FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [$userId]);
        if (!is_string($stored) || $stored === '') {
            return false;
        }
        $save = json_decode($stored, true);
        $raw = is_array($save) ? ($save['entries']['playerState'] ?? null) : null;
        $state = is_string($raw) ? json_decode($raw, true) : null;
        $learned = is_array($state) ? ($state['systems']['skills']['learned'] ?? []) : [];
        return is_array($learned) && in_array(self::FLOAT_SKILL, $learned, true);
    }

    /**
     * A house or a Tower floor as the site names it (drops.go dropSiteStreet), and whose it is; 0 for any
     * other street. Every floor of the house is the house (R5, G1313): HOUSE-<owner> and an upper floor,
     * HOUSE-<owner>-<floor> (1 or 2). So is each home of theirs with a room number (HomeKinds::ofStreet: an
     * apartment, a treehouse, a model home), whose floor is shared as the house's is (Austin 2026-12-26).
     */
    public static function floorOwner(string $street): int
    {
        if (preg_match('/^HOUSE-([1-9][0-9]{0,17})(-[12])?$/', $street, $m) === 1 || preg_match('/^TOWER-([1-9][0-9]{0,17})-[0-9]$/', $street, $m) === 1) {
            return (int) $m[1];
        }
        return HomeKinds::ofStreet($street)['owner'] ?? 0;
    }

    /**
     * How many of a drop (or a moved stack) of `c`, `n`, wear `r`, words `t`, dropped by `by` on
     * `street`, the like stack `$into` takes (its row locked): 0 when it takes none. Only on a house
     * or Tower floor; a stack still on the ground there, of the same class, with no wear or words on
     * either; dropped by the same player (Austin 2026-11-24: only one player's own stacks join, so each
     * row keeps its dropper's return after dropKeep and nobody's goods change hands); and no more than
     * the class's pile (pileCap: 9999, the rest lying beside it).
     *
     * @param array{status: string, street: string, class_tsid: string, count: int|string, points: mixed, tag: mixed, dropper_id: int|string}|null $into
     */
    public static function joins(?array $into, string $street, string $c, int $n, ?int $r, ?string $t, int $by): int
    {
        $owner = self::floorOwner($street);
        if ($into === null || $owner === 0 || $into['status'] !== 'ground' || (string) $into['street'] !== $street || (string) $into['class_tsid'] !== $c) {
            return 0;
        }
        if (!empty($into['floated'])) {
            return 0;
        }
        if ($r !== null || $t !== null || $into['points'] !== null || ($into['tag'] ?? null) !== null) {
            return 0;
        }
        if ((int) $into['dropper_id'] !== $by) {
            return 0;
        }
        return max(0, min($n, self::pileCap($c) - (int) $into['count']));
    }

    /** The most one pile holds on a house or Tower floor (the most a drop or a take moves, call and part). */
    public const PILE_MAX = 9999;

    /**
     * How many of class `c` one pile on a house or Tower floor holds (floors, shelves and tables): PILE_MAX
     * for every class, except one whose copies keep their own identity, which never joins (1): a tool (its
     * points) or a class whose copies carry words (its tag kind; the game's keepsOwnStack classes, a Still
     * and a Teleportation Script, are tagged). A drop that would pass it joins up to it, the rest beside it.
     * ours: Austin 2026-11-24, "Let's remove the pile limits": piles at home have no limit for any class;
     * Glitch's stackmax capped every pile (Eleven Location.addItem 475-503: emblems 1, moonstones 3). The
     * pack keeps Glitch's stackmax. The game (js/world-items.js pileMaxOf) and the realtime server
     * (drops.go pileMax) apply the same rule.
     */
    public static function pileCap(string $c): int
    {
        $economy = Economy::shared();
        if ($economy->points($c) > 0 || $economy->tagKind($c) !== '') {
            return 1;
        }
        return self::PILE_MAX;
    }

    /**
     * Whether a take's n and from are none (the whole stack) or a part of it: a pickup of
     * 1 <= n < from <= 9999.
     */
    public static function part(string $why, mixed $n, mixed $from): bool
    {
        if ($n === null && $from === null) {
            return true;
        }
        return $why === 'pickup' && is_int($n) && is_int($from) && $n >= 1 && $n < $from && $from <= 9999;
    }

    /**
     * A drop settled once per op (the transaction is the caller's: Ledger::atomically).
     *
     * @return array{status: string, why?: string, text?: string}
     */
    public static function settle(Db $db, Ledger $ledger, array $drop, int $now): array
    {
        if (isset($drop['box'])) {
            return self::settleBox($db, $ledger, $drop, $now);
        }
        $t = $db->table(Ledger::TRADES);
        $drops = $db->table(self::TABLE);
        $held = $db->row("SELECT status FROM {$t} WHERE trade_id = ? FOR UPDATE", [$drop['op']]);
        if ($held !== null) {
            if ($held['status'] !== 'settled') {
                return $ledger->waitingFor($drop['id'], ['items' => [$drop['c'] => $drop['n']], 'currants' => 0], 'drop', $now) ?? ['status' => 'refused', 'why' => 'short', 'text' => self::TEXT_SHORT];
            }
            // As recorded: the part that joined a like stack, and what lies on its own.
            $mine = $db->row("SELECT count, status, merged_into FROM {$drops} WHERE id = ?", [$drop['op']]);
            if ($mine !== null && $mine['merged_into'] !== null) {
                $in = $db->value("SELECT count FROM {$drops} WHERE id = ?", [(string) $mine['merged_into']]);
                $rest = $mine['status'] === 'ground' ? (int) $mine['count'] : 0;
                return ['status' => 'settled', 'into' => (string) $mine['merged_into'], 'joined' => $drop['n'] - $rest, 'in' => (int) $in, 'n' => $rest];
            }
            if (isset($drop['note']) && $mine !== null) {
                $tag = $db->value("SELECT tag FROM {$drops} WHERE id = ?", [$drop['op']]);
                return ['status' => 'settled', 't' => GroundNotes::outOne($db, $tag)];
            }
            return ['status' => 'settled'];
        }
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $gave = self::goodsJson($drop['c'], $drop['n']);
        if (!Economy::shared()->tradeable($drop['c'])) {
            $ledger->log($drop['id'], 'refuse', ['drop' => $drop['op'], 'why' => 'type', 'c' => $drop['c']], $now);
            return ['status' => 'refused', 'why' => 'type', 'text' => self::TEXT_TYPE];
        }
        $floated = !empty($drop['float']);
        if ($floated) {
            if (self::placeOwner($drop['street']) !== $drop['id']) {
                $ledger->log($drop['id'], 'refuse', ['drop' => $drop['op'], 'why' => 'float_place', 'street' => $drop['street']], $now);
                return ['status' => 'refused', 'why' => 'float_place', 'text' => self::TEXT_FLOAT_PLACE];
            }
            if (!self::hasNudgeryFloatSkill($db, $drop['id'])) {
                $ledger->log($drop['id'], 'refuse', ['drop' => $drop['op'], 'why' => 'float_skill', 'street' => $drop['street']], $now);
                return ['status' => 'refused', 'why' => 'float_skill', 'text' => self::TEXT_FLOAT_SKILL];
            }
        }
        // I1613: only the owner opens a thing on their table to guests, and only inside their own home.
        $open = !$floated && !empty($drop['open']);
        if ($open && self::floorOwner($drop['street']) !== $drop['id']) {
            $ledger->log($drop['id'], 'refuse', ['drop' => $drop['op'], 'why' => 'open_place', 'street' => $drop['street']], $now);
            return ['status' => 'refused', 'why' => 'open_place', 'text' => self::TEXT_OPEN_PLACE];
        }
        $state = $ledger->lock($drop['id'], $now);
        if (($state['items'][$drop['c']] ?? 0) < $drop['n']) {
            // Recorded void, so asking again answers the same.
            $db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'void', ?, 0, ?, ?, NULL, ?)", [$drop['op'], $drop['id'], $gave, self::NONE, $stamp]);
            // #691: a ticket (bead, piece ...) past today's limit is in the pack but not the ledger yet: say so.
            $waiting = $ledger->waitingFor($drop['id'], ['items' => [$drop['c'] => $drop['n']], 'currants' => 0], 'drop', $now);
            $ledger->log($drop['id'], 'refuse', ['drop' => $drop['op'], 'why' => $waiting === null ? 'short' : 'waiting', 'c' => $drop['c'], 'n' => $drop['n']], $now);
            return $waiting ?? ['status' => 'refused', 'why' => 'short', 'text' => self::TEXT_SHORT];
        }
        self::move($db, $drop['id'], $state, $drop['c'], -$drop['n'], $now);
        $db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, ?, ?, ?, ?)", [$drop['op'], $drop['id'], $gave, self::NONE, $stamp, $stamp]);
        // Onto a like stack on a house or Tower floor (takeable_drop's apiPutItemIntoPosition merges): as many
        // as it takes join it, in this same transaction; the rest lies on its own. The drop keeps a row of its
        // own either way (the trade's stack: GET groddle/v1/drops and catchUp find it), 'merged' when all joined.
        $joined = 0;
        $into = null;
        if (!$floated && !$open && isset($drop['into']) && !isset($drop['note'])) {
            $into = $db->row("SELECT status, street, class_tsid, count, points, tag, dropper_id, floated FROM {$drops} WHERE id = ? FOR UPDATE", [$drop['into']]);
            $joined = self::joins($into, $drop['street'], $drop['c'], $drop['n'], $drop['r'], $drop['t'] ?? null, $drop['id']);
        }
        $rest = $drop['n'] - $joined;
        if (isset($drop['note'])) {
            // #891: the note's words and the writer found (GroundNotes::settledTag).
            $drop['t'] = GroundNotes::settledTag($db, $drop['id'], $drop['note'], true);
        }
        $db->execute("INSERT INTO {$drops} (id, dropper_id, street, x, y, floated, class_tsid, count, points, tag, status, created_at, taken_at, why, merged_into) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", [
            $drop['op'], $drop['id'], $drop['street'], $drop['x'], $drop['y'], $open ? self::HELD_OPEN : ($floated ? 1 : 0), $drop['c'], $rest, $drop['r'], $drop['t'] ?? null,
            $rest > 0 ? 'ground' : 'merged', $stamp, $rest > 0 ? null : $stamp, $rest > 0 ? '' : 'merged', $joined > 0 ? $drop['into'] : null,
        ]);
        $ledger->log($drop['id'], 'drop', ['drop' => $drop['op'], 'street' => $drop['street'], 'gave' => [$drop['c'] => $drop['n']]] + ($joined > 0 ? ['into' => $drop['into'], 'joined' => $joined] : []), $now);
        if ($joined < 1) {
            return ['status' => 'settled'] + (isset($drop['note']) ? ['t' => GroundNotes::outOne($db, $drop['t'])] : []);
        }
        $in = self::grow($db, (string) $drop['into'], (int) $into['count'], $joined);
        return ['status' => 'settled', 'into' => (string) $drop['into'], 'joined' => $joined, 'in' => $in, 'n' => $rest];
    }

    /**
     * A like stack takes `$joined` more (its row locked): its count rises, so its generation moves on and
     * a part taken from it from now on has a new id (takePart: <op>-t<from>-g<gen>); an id recorded before
     * the rise is never answered as recorded for a new take. Returns its count now.
     */
    private static function grow(Db $db, string $id, int $had, int $joined): int
    {
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET count = ?, gen = gen + 1 WHERE id = ?', [$had + $joined, $id]);
        return $had + $joined;
    }

    /**
     * A floor-to-floor move in a house or on a Tower floor (doModifyItem, main.js 4852-4890: the owner moves
     * any stack in their house, merging into a like stack it is set on): the realtime server's op once per
     * move ("move-<16 hex>", recorded on the moved row). The stack stays where everyone can take it, with its
     * own dropper; onto `into` as many as it takes join it (joins, grow) and the rest is set down at (x, y).
     * The transaction is the caller's (Ledger::atomically).
     *
     * @param array{op: string, id: int, drop: string, street: string, x: int, y: int, into?: string} $m
     * @return array{status: string, why?: string, n?: int, x?: int, y?: int, into?: string, joined?: int, in?: int}
     */
    public static function moveStack(Db $db, Ledger $ledger, array $m, int $now): array
    {
        $drops = $db->table(self::TABLE);
        $owner = self::floorOwner($m['street']);
        if ($owner === 0 || $owner !== $m['id']) {
            return ['status' => 'refused', 'why' => 'place'];
        }
        // Both rows locked in one order, so two moves at once never wait on each other.
        $ids = isset($m['into']) ? [$m['drop'], $m['into']] : [$m['drop']];
        sort($ids);
        $rows = [];
        foreach ($ids as $id) {
            $rows[$id] = $db->row("SELECT id, status, street, x, y, class_tsid, count, points, tag, dropper_id, floated, merged_into, moved_op FROM {$drops} WHERE id = ? FOR UPDATE", [$id]);
        }
        $row = $rows[$m['drop']];
        if ($row === null) {
            return ['status' => 'refused', 'why' => 'gone'];
        }
        $into = isset($m['into']) ? $rows[$m['into']] : null;
        if ($row['moved_op'] === $m['op']) {
            // As recorded.
            $left = $row['status'] === 'ground' ? (int) $row['count'] : 0;
            $out = ['status' => 'settled', 'n' => $left, 'x' => (int) $row['x'], 'y' => (int) $row['y']];
            if ($row['merged_into'] !== null && $into !== null && (string) $row['merged_into'] === $m['into']) {
                $out += ['into' => $m['into'], 'in' => (int) $into['count']];
            }
            return $out;
        }
        if ($row['status'] !== 'ground' || (string) $row['street'] !== $m['street']) {
            return ['status' => 'refused', 'why' => 'gone'];
        }
        $n = (int) $row['count'];
        $tag = $row['tag'] ?? null;
        $joined = $into === null ? 0 : self::joins($into, $m['street'], (string) $row['class_tsid'], $n, $row['points'] === null ? null : (int) $row['points'], $tag === null ? null : (string) $tag, (int) $row['dropper_id']);
        $left = $n - $joined;
        $stamp = gmdate('Y-m-d H:i:s', $now);
        if ($left > 0) {
            // A count that falls needs no new generation: an earlier part's id was taken from more.
            // I1613: a thing opened to guests on a table and set down elsewhere is an ordinary stack there.
            $db->execute("UPDATE {$drops} SET floated = CASE WHEN floated = " . self::HELD_OPEN . " THEN 0 ELSE floated END, x = ?, y = ?, count = ?, moved_op = ?" . ($joined > 0 ? ', merged_into = ?' : '') . ' WHERE id = ?', array_merge([$m['x'], $m['y'], $left, $m['op']], $joined > 0 ? [$m['into']] : [], [$m['drop']]));
        } else {
            $db->execute("UPDATE {$drops} SET count = 0, status = 'merged', why = 'merged', taken_at = ?, merged_into = ?, moved_op = ? WHERE id = ?", [$stamp, $m['into'], $m['op'], $m['drop']]);
        }
        $out = ['status' => 'settled', 'n' => $left, 'x' => $left > 0 ? $m['x'] : (int) $row['x'], 'y' => $left > 0 ? $m['y'] : (int) $row['y']];
        if ($joined > 0) {
            $out += ['into' => $m['into'], 'joined' => $joined, 'in' => self::grow($db, $m['into'], (int) $into['count'], $joined)];
        }
        $ledger->log($m['id'], 'move', ['drop' => $m['drop'], 'move' => $m['op'], 'street' => $m['street'], 'x' => $m['x'], 'y' => $m['y']] + ($joined > 0 ? ['into' => $m['into'], 'joined' => $joined] : []), $now);
        return $out;
    }

    /**
     * G1327: a shift as the realtime server sends it, checked: null when it is not one. Every street is a
     * floor of the owner's own house or Tower (floorOwner), named once.
     *
     * @return array{op: string, id: int, streets: list<string>, from: int, dx: int}|null
     */
    public static function shiftCall(array $body): ?array
    {
        $op = $body['op'] ?? null;
        $id = $body['id'] ?? null;
        $streets = $body['streets'] ?? null;
        $from = $body['from'] ?? null;
        $dx = $body['dx'] ?? null;
        if (!is_string($op) || preg_match('/^shift-[0-9a-f]{16}$/', $op) !== 1 || !is_int($id) || $id <= 0 || !is_array($streets) || !array_is_list($streets)
            || $streets === [] || count($streets) > 3 || !is_int($from) || $from < 0 || $from > self::SHIFT_FROM_MAX || $dx !== self::SHIFT_DX) {
            return null;
        }
        foreach ($streets as $street) {
            if (!is_string($street) || self::floorOwner($street) === 0) {
                return null;
            }
        }
        if (count(array_unique($streets)) !== count($streets)) {
            return null;
        }
        return ['op' => $op, 'id' => $id, 'streets' => $streets, 'from' => $from, 'dx' => $dx];
    }

    /**
     * G1327: the owner's un-expand moves every stack on the ground on those floors at x >= from by dx, all in
     * this transaction (the caller's, Ledger::atomically), once per op. Only the owner's own floors (the
     * realtime server checks who stands there; this checks whose floors they are). Asked again: nothing more
     * moves, and the answer is where the stacks this op moved lie now (one taken since is left out).
     *
     * @param array{op: string, id: int, streets: list<string>, from: int, dx: int} $s
     * @return array{status: string, why?: string, moved?: list<array{id: string, x: int}>}
     */
    public static function shiftStacks(Db $db, Ledger $ledger, array $s, int $now): array
    {
        foreach ($s['streets'] as $street) {
            if (self::floorOwner($street) !== $s['id']) {
                return ['status' => 'refused', 'why' => 'place'];
            }
        }
        $drops = $db->table(self::TABLE);
        $credited = $db->table(Ledger::CREDITED);
        $in = implode(', ', array_fill(0, count($s['streets']), '?'));
        $recorded = $db->row("SELECT n FROM {$credited} WHERE user_id = ? AND kind = 'shift' AND ref = ? FOR UPDATE", [$s['id'], $s['op']]) !== null;
        if (!$recorded) {
            // Every row moved is locked first, in one order, so a take or a move at the same time waits on it.
            $ids = array_map(static fn (array $r): string => (string) $r['id'], $db->rows("SELECT id FROM {$drops} WHERE status = 'ground' AND street IN ({$in}) AND x >= ? ORDER BY id FOR UPDATE", [...$s['streets'], $s['from']]));
            if ($ids !== []) {
                $db->execute("UPDATE {$drops} SET x = x + ?, moved_op = ? WHERE id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')', [$s['dx'], $s['op'], ...$ids]);
            }
            $db->execute("INSERT INTO {$credited} (user_id, kind, ref, n, at) VALUES (?, 'shift', ?, ?, ?)", [$s['id'], $s['op'], count($ids), gmdate('Y-m-d H:i:s', $now)]);
            $ledger->log($s['id'], 'shift', ['shift' => $s['op'], 'streets' => $s['streets'], 'from' => $s['from'], 'dx' => $s['dx'], 'moved' => $ids], $now);
        }
        $rows = $db->rows("SELECT id, x FROM {$drops} WHERE status = 'ground' AND street IN ({$in}) AND moved_op = ? ORDER BY id", [...$s['streets'], $s['op']]);
        return ['status' => 'settled', 'moved' => array_map(static fn (array $r): array => ['id' => (string) $r['id'], 'x' => (int) $r['x']], $rows)];
    }

    /** Lane roofkeep: the owner of a home street or a floor of a house (not a Tower floor), or 0. */
    public static function houseOwner(string $street): int
    {
        if (preg_match('/^(?:HOME|HOUSE)-([1-9][0-9]{0,17})$/', $street, $m) === 1 || preg_match('/^HOUSE-([1-9][0-9]{0,17})-[12]$/', $street, $m) === 1) {
            return (int) $m[1];
        }
        return 0;
    }

    /**
     * Lane roofkeep: a carry as the realtime server sends it, checked: null when it is not one. Its street is a
     * home street or a floor of a house; each move names a stack once and goes to that street or, from a floor of
     * the house, to another floor of the same house.
     *
     * @return array{op: string, id: int, street: string, moves: list<array{drop: string, street: string, x: int, y: int}>}|null
     */
    public static function carryCall(array $body): ?array
    {
        $op = $body['op'] ?? null;
        $id = $body['id'] ?? null;
        $street = $body['street'] ?? null;
        $moves = $body['moves'] ?? null;
        if (!is_string($op) || preg_match('/^carry-[0-9a-f]{16}$/', $op) !== 1 || !is_int($id) || $id <= 0 || !is_string($street) || self::houseOwner($street) === 0
            || !is_array($moves) || !array_is_list($moves) || $moves === [] || count($moves) > self::CARRY_MAX) {
            return null;
        }
        $house = str_starts_with($street, 'HOUSE-');
        $out = [];
        $seen = [];
        foreach ($moves as $m) {
            $drop = is_array($m) ? ($m['drop'] ?? null) : null;
            $to = is_array($m) ? ($m['street'] ?? null) : null;
            $x = is_array($m) ? ($m['x'] ?? null) : null;
            $y = is_array($m) ? ($m['y'] ?? null) : null;
            if (!self::opId($drop) || isset($seen[$drop]) || !is_string($to) || !is_int($x) || !is_int($y) || abs($x) > 1000000 || abs($y) > 1000000) {
                return null;
            }
            if ($to !== $street && (!$house || !str_starts_with($to, 'HOUSE-') || self::houseOwner($to) !== self::houseOwner($street))) {
                return null;
            }
            $seen[$drop] = true;
            $out[] = ['drop' => $drop, 'street' => $to, 'x' => $x, 'y' => $y];
        }
        return ['op' => $op, 'id' => $id, 'street' => $street, 'moves' => $out];
    }

    /**
     * Lane roofkeep: the owner's house changed; each stack still on the ground on the carry's street goes where
     * the move sends it, all in this transaction (the caller's, Ledger::atomically), once per op. Only the
     * owner's own place (the realtime server checks who stands there; this checks whose place it is). Asked
     * again: nothing more moves, and the answer is where the stacks this op carried lie now.
     *
     * @param array{op: string, id: int, street: string, moves: list<array{drop: string, street: string, x: int, y: int}>} $c
     * @return array{status: string, why?: string, carried?: list<array{id: string, street: string, x: int, y: int}>}
     */
    public static function carryStacks(Db $db, Ledger $ledger, array $c, int $now): array
    {
        if (self::houseOwner($c['street']) !== $c['id']) {
            return ['status' => 'refused', 'why' => 'place'];
        }
        $drops = $db->table(self::TABLE);
        $credited = $db->table(Ledger::CREDITED);
        $recorded = $db->row("SELECT n FROM {$credited} WHERE user_id = ? AND kind = 'carry' AND ref = ? FOR UPDATE", [$c['id'], $c['op']]) !== null;
        $ids = array_map(static fn (array $m): string => $m['drop'], $c['moves']);
        if (!$recorded) {
            $moves = [];
            foreach ($c['moves'] as $m) {
                $moves[$m['drop']] = $m;
            }
            // Every row carried is locked first, in one order, so a take or a move at the same time waits on it.
            $in = implode(', ', array_fill(0, count($ids), '?'));
            $rows = $db->rows("SELECT id FROM {$drops} WHERE id IN ({$in}) AND status = 'ground' AND street = ? ORDER BY id FOR UPDATE", [...$ids, $c['street']]);
            $moved = [];
            foreach ($rows as $r) {
                $m = $moves[(string) $r['id']];
                $db->execute("UPDATE {$drops} SET street = ?, x = ?, y = ?, moved_op = ? WHERE id = ?", [$m['street'], $m['x'], $m['y'], $c['op'], $m['drop']]);
                $moved[] = $m['drop'];
            }
            $db->execute("INSERT INTO {$credited} (user_id, kind, ref, n, at) VALUES (?, 'carry', ?, ?, ?)", [$c['id'], $c['op'], count($moved), gmdate('Y-m-d H:i:s', $now)]);
            $ledger->log($c['id'], 'carry', ['carry' => $c['op'], 'street' => $c['street'], 'moved' => $moved], $now);
        }
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $rows = $db->rows("SELECT id, street, x, y FROM {$drops} WHERE id IN ({$in}) AND status = 'ground' AND moved_op = ? ORDER BY id", [...$ids, $c['op']]);
        return ['status' => 'settled', 'carried' => array_map(static fn (array $r): array => ['id' => (string) $r['id'], 'street' => (string) $r['street'], 'x' => (int) $r['x'], 'y' => (int) $r['y']], $rows)];
    }

    /** A move as the realtime server sends it, checked: null when it is not one. */
    public static function moveCall(array $body): ?array
    {
        $op = $body['op'] ?? null;
        $id = $body['id'] ?? null;
        $drop = $body['drop'] ?? null;
        $street = $body['street'] ?? null;
        $x = $body['x'] ?? null;
        $y = $body['y'] ?? null;
        if (!is_string($op) || preg_match('/^move-[0-9a-f]{16}$/', $op) !== 1 || !is_int($id) || $id <= 0 || !self::opId($drop) || !is_string($street) || self::floorOwner($street) === 0
            || !is_int($x) || !is_int($y) || abs($x) > 1000000 || abs($y) > 1000000) {
            return null;
        }
        $out = ['op' => $op, 'id' => $id, 'drop' => $drop, 'street' => $street, 'x' => $x, 'y' => $y];
        $into = $body['into'] ?? null;
        if (self::opId($into) && $into !== $drop) {
            $out += ['into' => $into];
        }
        return $out;
    }

    /**
     * G1224 (HouseFloors): an old floor stack of the owner's save moved to the shared floor of their
     * house or Tower, as a drop of theirs already applied (the save loses it in the same transaction:
     * the caller takes the row out of the stored save). Recorded once per op: true when it is on the
     * ground now (or was moved before), false when the owner's ledger lacks it (it stays in the save).
     * The transaction is the caller's (Ledger::atomically).
     *
     * @param array{op: string, street: string, x: int, y: int, c: string, n: int, r: ?int, t: ?string, at: int} $m
     */
    public static function fromFloor(Db $db, Ledger $ledger, array $m, int $user, int $now): bool
    {
        $t = $db->table(Ledger::TRADES);
        $held = $db->row("SELECT status FROM {$t} WHERE trade_id = ? FOR UPDATE", [$m['op']]);
        if ($held !== null) {
            return $held['status'] === 'settled';
        }
        if (!Economy::shared()->tradeable($m['c'])) {
            return false;
        }
        $state = $ledger->lock($user, $now);
        if (($state['items'][$m['c']] ?? 0) < $m['n']) {
            return false;
        }
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $at = $m['at'] > 0 && $m['at'] <= $now ? gmdate('Y-m-d H:i:s', $m['at']) : $stamp;
        self::move($db, $user, $state, $m['c'], -$m['n'], $now);
        // Applied as it is made: the stored save loses the row in this same transaction.
        $db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, a_applied_at, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, ?, ?, ?, ?, ?)", [$m['op'], $user, self::goodsJson($m['c'], $m['n']), self::NONE, $stamp, $stamp, $stamp]);
        $db->execute('INSERT INTO ' . $db->table(self::TABLE) . " (id, dropper_id, street, x, y, class_tsid, count, points, tag, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'ground', ?)", [
            $m['op'], $user, $m['street'], $m['x'], $m['y'], $m['c'], $m['n'], $m['r'], $m['t'], $at,
        ]);
        $ledger->log($user, 'drop', ['drop' => $m['op'], 'street' => $m['street'], 'gave' => [$m['c'] => $m['n']], 'from' => 'floor'], $now);
        return true;
    }

    /**
     * G1224 (HouseFloors::revert, and #670 HouseFloors::returnKept, why 'kept'): a moved floor stack
     * still on the ground goes back to its owner's ledger (the caller puts the row back in the stored
     * save, in this same transaction), recorded once as <op>-r, applied as it is made. False when it is
     * no longer on the ground (picked up, eaten).
     */
    public static function backToFloor(Db $db, Ledger $ledger, string $op, int $user, int $now, string $why = 'revert'): bool
    {
        $drops = $db->table(self::TABLE);
        $row = $db->row("SELECT class_tsid, count, status, dropper_id FROM {$drops} WHERE id = ? FOR UPDATE", [$op]);
        if ($row === null || $row['status'] !== 'ground' || (int) $row['dropper_id'] !== $user) {
            return false;
        }
        $c = (string) $row['class_tsid'];
        $n = (int) $row['count'];
        $state = $ledger->lock($user, $now);
        self::move($db, $user, $state, $c, $n, $now);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $db->execute("UPDATE {$drops} SET status = 'reverted', taker_id = ?, why = ?, taken_at = ? WHERE id = ?", [$user, $why, $stamp, $op]);
        $db->execute('INSERT IGNORE INTO ' . $db->table(Ledger::TRADES) . " (trade_id, status, a_id, b_id, a_gave, b_gave, a_applied_at, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, ?, ?, ?, ?, ?)", [$op . '-r', $user, self::NONE, self::goodsJson($c, $n), $stamp, $stamp, $stamp]);
        $ledger->log($user, 'credit', ['trade' => $op . '-r', 'got' => [$c => $n], 'from' => 'floor ' . $why], $now);
        return true;
    }

    /**
     * A stack the street made, placed once per op under the player whose act made it (no ledger
     * gives it up). The transaction is the caller's (Ledger::atomically).
     *
     * @return array{status: string, why?: string, text?: string}
     */
    public static function put(Db $db, Ledger $ledger, array $drop, int $now): array
    {
        $drops = $db->table(self::TABLE);
        if ($db->row("SELECT id FROM {$drops} WHERE id = ? FOR UPDATE", [$drop['op']]) !== null) {
            return ['status' => 'settled'];
        }
        if (!Economy::shared()->tradeable($drop['c'])) {
            return ['status' => 'refused', 'why' => 'type', 'text' => self::TEXT_TYPE];
        }
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $db->execute("INSERT INTO {$drops} (id, dropper_id, street, x, y, class_tsid, count, points, tag, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'ground', ?)", [
            $drop['op'], $drop['id'], $drop['street'], $drop['x'], $drop['y'], $drop['c'], $drop['n'], $drop['r'], $drop['t'] ?? null, $stamp,
        ]);
        $ledger->log($drop['id'], 'place', ['drop' => $drop['op'], 'street' => $drop['street'], 'placed' => [$drop['c'] => $drop['n']]], $now);
        return ['status' => 'settled'];
    }

    /**
     * A take of a stack on the ground: the whole of it ($n null), or $n of the $from the realtime
     * server holds (takePart). The transaction is the caller's (Ledger::atomically).
     *
     * @return array{status: string, op?: string, item?: array, why?: string, by?: int, n?: int}
     */
    public static function give(Db $db, Ledger $ledger, string $op, int $id, string $why, int $now, ?int $n = null, ?int $from = null): array
    {
        $drops = $db->table(self::TABLE);
        $row = $db->row("SELECT dropper_id, class_tsid, count, points, tag, box, status, taker_id, gen FROM {$drops} WHERE id = ? FOR UPDATE", [$op]);
        if ($row === null) {
            return ['status' => 'refused', 'why' => 'gone'];
        }
        $item = ['c' => (string) $row['class_tsid'], 'n' => (int) $row['count']];
        if ($row['points'] !== null) {
            $item['r'] = (int) $row['points'];
        }
        // Whoever takes it gets the stack's own words, never a picker's (a note's with its writer's name, #891).
        if (isset($row['tag']) && ($t = CopyTags::decode($row['tag'])) !== null && $item['n'] === 1) {
            $item['t'] = $item['c'] === self::NOTE ? GroundNotes::outOne($db, $t) : $t;
        }
        // R64, rare_item canPickup (antique_spigot.js 326-334): a rare item on the ground is its dropper's
        // alone ("This does not belong to you!"); the realtime server refuses it first (drops.go).
        if ($row['status'] === 'ground' && (int) $row['dropper_id'] !== $id && Economy::shared()->rare($item['c'])) {
            return ['status' => 'refused', 'why' => 'rare', 'text' => self::TEXT_RARE];
        }
        $box = self::boxOf($row['box'] ?? null);
        if ($box !== null && $n !== null) {
            return ['status' => 'refused', 'why' => 'stale', 'n' => $item['n']]; // a present is one
        }
        // What the ledger moves: a wrapped box is the box and everything in it.
        $counts = $box === null ? [$item['c'] => $item['n']] : ButlerParcels::countsOf(['box' => $box['items']]);
        $inside = $box === null ? [] : ['box' => $box['items']];
        if ($n !== null && $from !== null) {
            return self::takePart($db, $ledger, $op, $row, $item, $id, $n, $from, $now);
        }
        $credit = $op . '-t';
        if ($row['status'] !== 'ground') {
            return (int) $row['taker_id'] === $id ? ['status' => 'settled', 'op' => $credit, 'item' => $item] + $inside : ['status' => 'refused', 'why' => 'gone', 'by' => (int) $row['taker_id']];
        }
        if ($why === 'return' && (int) $row['dropper_id'] !== $id) {
            return ['status' => 'refused', 'why' => 'gone', 'by' => 0];
        }
        $state = $ledger->lock($id, $now);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        foreach ($counts as $c => $k) {
            self::move($db, $id, $state, (string) $c, $k, $now);
        }
        $db->execute('INSERT IGNORE INTO ' . $db->table(Ledger::TRADES) . " (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, ?, ?, ?, ?)", [$credit, $id, self::NONE, self::goodsOf($counts), $stamp, $stamp]);
        $db->execute("UPDATE {$drops} SET status = 'taken', taker_id = ?, why = ?, taken_at = ? WHERE id = ?", [$id, $why, $stamp, $op]);
        $ledger->log($id, $why, ['drop' => $op, 'from' => (int) $row['dropper_id'], 'took' => $counts] + ($box === null ? [] : ['box' => true]), $now);
        return ['status' => 'settled', 'op' => $credit, 'item' => $item] + $inside;
    }

    /**
     * $n of a stack the realtime server says holds $from (the row is locked). The credit
     * <op>-t<from> is recorded once: asked again for the same taker it answers as recorded,
     * for anyone else the count they saw is gone. $item is the stack's (class, wear).
     *
     * @return array{status: string, op?: string, item?: array, why?: string, by?: int, n?: int}
     */
    private static function takePart(Db $db, Ledger $ledger, string $op, array $row, array $item, int $id, int $n, int $from, int $now): array
    {
        $t = $db->table(Ledger::TRADES);
        $credit = self::partId($op, $from, (int) ($row['gen'] ?? 0));
        $left = $row['status'] === 'ground' ? (int) $row['count'] : 0;
        unset($item['t']); // a copy's own words ride only with a stack of one, never a part
        $held = $db->row("SELECT a_id, b_gave FROM {$t} WHERE trade_id = ? FOR UPDATE", [$credit]);
        if ($held !== null) {
            return (int) $held['a_id'] === $id
                ? ['status' => 'settled', 'op' => $credit, 'item' => ['n' => self::movedCount((string) $held['b_gave'], $n)] + $item, 'n' => $left]
                : ['status' => 'refused', 'why' => 'stale', 'n' => $left];
        }
        if ($row['status'] !== 'ground') {
            return ['status' => 'refused', 'why' => 'gone', 'by' => (int) $row['taker_id']];
        }
        if ($left !== $from) {
            return ['status' => 'refused', 'why' => 'stale', 'n' => $left];
        }
        $state = $ledger->lock($id, $now);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        self::move($db, $id, $state, $item['c'], $n, $now);
        $db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, ?, ?, ?, ?)", [$credit, $id, self::NONE, self::goodsJson($item['c'], $n), $stamp, $stamp]);
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET count = ? WHERE id = ?', [$from - $n, $op]);
        $ledger->log($id, 'pickup', ['drop' => $op, 'from' => (int) $row['dropper_id'], 'took' => [$item['c'] => $n], 'left' => $from - $n], $now);
        return ['status' => 'settled', 'op' => $credit, 'item' => ['n' => $n] + $item, 'n' => $from - $n];
    }

    // —— The player ——

    /**
     * #846: what lies on the ground on every floor of my own house and Tower (homeFloorStreets), for my
     * home's pictures (the Tower picture on my player page, the camera's whole-house snap): the game draws
     * the floors I am not standing on, and the realtime server tells it only the floor I am on. Glitch drew
     * everything in the location (TSFrontController.as saveHomeImg). Only the owner's own home.
     */
    #[Route(Method::Get, '/groddle/v1/homes/drops', policy: new Policy(Access::SignedIn))]
    public function homeFloors(Request $request): Response
    {
        $db = $this->minn->db;
        $me = $this->minn->reader->userId;
        $streets = self::homeFloorStreets($me);
        if ($streets === []) {
            return Response::json(['stacks' => []]);
        }
        $in = implode(', ', array_fill(0, count($streets), '?'));
        $rows = $db->rows('SELECT id, dropper_id, street, x, y, floated, class_tsid, count, points, tag, created_at FROM ' . $db->table(self::TABLE) . " WHERE status = 'ground' AND street IN ({$in}) ORDER BY created_at, id LIMIT " . self::LIST_MAX, $streets);
        $who = array_map(static fn (array $r): int => (int) $r['dropper_id'], $rows);
        foreach ($rows as $r) {
            if ($r['class_tsid'] === self::NOTE) {
                array_push($who, ...GroundNotes::peopleOf($r['tag'] ?? null));
            }
        }
        $names = (new Characters($db))->namesOf(array_values(array_unique(array_filter($who))));
        return Response::json(['stacks' => self::stacksOut($rows, $names)]);
    }

    /**
     * #846: the ledger's streets for every floor of `owner`'s house and Tower, as floorOwner reads them:
     * HOUSE-<owner> and its upper floors HOUSE-<owner>-1 and -2 (R5, G1313), TOWER-<owner>-0 to -9.
     *
     * @return list<string>
     */
    public static function homeFloorStreets(int $owner): array
    {
        if ($owner <= 0) {
            return [];
        }
        $out = ["HOUSE-{$owner}", "HOUSE-{$owner}-1", "HOUSE-{$owner}-2"];
        for ($f = 0; $f <= 9; $f++) {
            $out[] = "TOWER-{$owner}-{$f}";
        }
        return $out;
    }

    /** The signed-in player's drops and takes their save has not applied, oldest first (a missed answer). */
    #[Route(Method::Get, '/groddle/v1/drops', policy: new Policy(Access::SignedIn))]
    public function mine(Request $request): Response
    {
        return Response::json(['drops' => self::unapplied($this->minn->db, $this->minn->reader->userId)]);
    }

    /**
     * A character's settled drops and takes their save has not applied, oldest first: a drop's op
     * is the stack's id, a take's that id and -t, a part's -t and the count it was taken from.
     * However long ago, as Ledger::pending has them.
     *
     * @return list<array{op: string, side: string, id: string, item: array, why?: string}>
     */
    public static function unapplied(Db $db, int $me): array
    {
        $rows = $db->rows('SELECT t.trade_id, t.a_gave, t.b_gave, d.id, d.class_tsid, d.count, d.points, d.tag, d.box, d.why FROM ' . $db->table(Ledger::TRADES) . ' t JOIN ' . $db->table(self::TABLE) . " d ON d.id = LEFT(t.trade_id, 21)
            WHERE t.status = 'settled' AND t.a_id = ? AND t.a_applied_at IS NULL AND t.trade_id LIKE 'drop-%'
            ORDER BY t.created_at, t.trade_id LIMIT 40", [$me]);
        $out = [];
        foreach ($rows as $r) {
            $trade = (string) $r['trade_id'];
            $took = self::isTake($trade);
            if (!$took && $trade !== (string) $r['id']) {
                continue;
            }
            $part = $took && !str_ends_with($trade, '-t');
            // What moved is the trade's: a Piggy may have eaten some of a stack since it was dropped.
            $item = ['c' => (string) $r['class_tsid'], 'n' => self::movedCount((string) ($took ? $r['b_gave'] : $r['a_gave']), (int) $r['count'])];
            if ($r['points'] !== null) {
                $item['r'] = (int) $r['points'];
            }
            if (!$part && isset($r['tag']) && ($t = CopyTags::decode($r['tag'])) !== null && $item['n'] === 1) {
                $item['t'] = $item['c'] === self::NOTE ? GroundNotes::outOne($db, $t) : $t;
            }
            $box = self::boxOf($r['box'] ?? null);
            if ($box !== null) {
                $item = ['c' => $item['c'], 'n' => 1, 'box' => $box['items']] + ($took ? [] : ['ref' => $box['ref']]);
            }
            $entry = ['op' => $trade, 'side' => $took ? 'took' : 'dropped', 'id' => (string) $r['id'], 'item' => $item];
            if ($took) {
                // A part is always a pickup, whatever later became of the rest of the stack.
                $entry['why'] = $part ? 'pickup' : (string) $r['why'];
            }
            $out[] = $entry;
        }
        return $out;
    }

    // —— Helpers ——

    /** The count a drop's or a take's goods JSON (goodsJson) moved, or $else. */
    public static function movedCount(string $goods, int $else): int
    {
        $g = json_decode($goods, true);
        $n = is_array($g) ? ($g['items'][0]['n'] ?? null) : null;
        return is_int($n) && $n > 0 ? $n : $else;
    }

    /**
     * A take of a stack on the ground, as Ledger::catchUp sees its trade id: drop-<16 hex>-t for
     * the whole of it, -t<from> for a part (takePart), -t<from>-g<gen> for a part of a stack that a
     * merge has grown (its count rose, so the same count can come round again: grow).
     */
    public static function isTake(string $trade): bool
    {
        return preg_match('/^drop-[0-9a-f]{16}-t(?:[1-9][0-9]{0,3}(?:-g[1-9][0-9]{0,8})?)?$/', $trade) === 1;
    }

    /** A part's credit id: <op>-t<from>, and -g<gen> once merges have grown the stack (gen > 0). */
    public static function partId(string $op, int $from, int $gen): string
    {
        return $op . '-t' . $from . ($gen > 0 ? '-g' . $gen : '');
    }

    /**
     * Ledger::catchUp for a take: the stack into the pack (LedgerMath::applyTrade) and, for a
     * tool, its wear (the stack's points), as the game applies one (features/drops-mp-feature.js
     * apply: the tools picked up take the stack's points, the ones held keep their own;
     * systems.tools.condition, js/tools.js receiveToolCopy).
     *
     * @param array{trade: string, gave: array, got: array} $p
     */
    public static function catchUp(Db $db, array $entries, int $user, array $p): array
    {
        $row = $db->row('SELECT class_tsid, count, points, tag, box, taken_at FROM ' . $db->table(self::TABLE) . ' WHERE id = ?', [substr($p['trade'], 0, 21)]);
        $box = $row === null ? null : self::boxOf($row['box'] ?? null);
        if ($box !== null) {
            return self::applyBox($entries, 'got', $p['trade'], $box, $user, 1000 * (int) strtotime((string) $row['taken_at'] . ' UTC'));
        }
        $class = $row === null ? '' : (string) $row['class_tsid'];
        $had = self::packCount($entries, $class);
        $entries = LedgerMath::applyTrade($entries, $p['trade'], $p['gave'], $p['got']);
        if ($row === null || $row['points'] === null) {
            return $entries;
        }
        $tag = (int) $row['count'] === 1 && isset($row['tag']) && str_ends_with($p['trade'], '-t') ? CopyTags::decode($row['tag']) : null;
        return self::withToolPoints($entries, $class, (int) $row['points'], $had, max(1, self::packCount($entries, $class) - $had), $tag);
    }

    private static function packCount(array $entries, string $class): int
    {
        $raw = $entries['playerState'] ?? null;
        $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        return LedgerMath::count(is_array($state) ? ($state['inventory'][$class] ?? 0) : 0);
    }

    /** withToolPoints writes out every new copy a pack holds up to this many, so what comes stands last, as the game has it. */
    private const COPIES_WRITTEN = 1000;

    /**
     * A stored save's tools after a take (systems.tools.condition[class], js/tools.js): each tool
     * held keeps its own wear in `copies` (pack order), the $had held before keep theirs and the
     * $n picked up are added last with the stack's $points. An older save's one value per class
     * is the first tool's; a held tool with no value of its own is new (null: full). `remaining`
     * and `broken` repeat the tool in use, the first with points left (tool_base isWorking).
     * $tag: the one copy's own words (CopyTags), kept in `tags` beside `copies` (js/tools.js row.tags).
     * #922: $points may be a list, one per copy added (null: a new one), for copies that each came with
     * their own (a purchase from a Storage Display Box, LedgerBoxes::catchUpBuyer); $n is then its length.
     * #1055: $tags, one copy's words each, lined up with $points (the same purchase).
     */
    public static function withToolPoints(array $entries, string $class, int|array $points, int $had, int $n = 1, mixed $tag = null, ?array $tags = null): array
    {
        $add = is_array($points)
            ? array_map(static fn ($r): ?int => is_numeric($r) ? max(0, (int) $r) : null, array_values($points))
            : array_fill(0, max(1, $n), max(0, $points));
        $n = count($add);
        if ($n === 0) {
            return $entries;
        }
        $raw = $entries['playerState'] ?? null;
        $state = is_string($raw) && $raw !== '' ? json_decode($raw, false) : null;
        if (!$state instanceof \stdClass) {
            return $entries;
        }
        $at = $state;
        foreach (['systems', 'tools', 'condition'] as $k) {
            if (!($at->{$k} ?? null) instanceof \stdClass) {
                $at->{$k} = new \stdClass();
            }
            $at = $at->{$k};
        }
        $cond = $at;
        $row = ($cond->{$class} ?? null) instanceof \stdClass ? $cond->{$class} : null;
        if ($row !== null && is_array($row->copies ?? null)) {
            $copies = array_map(static fn ($r) => is_numeric($r) ? max(0, (int) $r) : null, array_values($row->copies));
        } elseif ($row !== null && is_numeric($row->remaining ?? null)) {
            $copies = [($row->broken ?? false) === true ? 0 : max(0, (int) $row->remaining)];
        } else {
            $copies = [];
        }
        // What the save claims to hold is not written out past what it lists and what comes (LedgerCopies::span): the copies after
        // its list are new ones, all alike, and a list that stops before them says as much.
        $had = min(max(0, $had), max(count($copies), is_array($row->tags ?? null) ? count($row->tags) : 0, self::COPIES_WRITTEN) + $n);
        $copies = array_pad(array_slice($copies, 0, $had), $had, null);
        foreach ($add as $r) {
            $copies[] = $r;
        }
        $inUse = null;
        foreach ($copies as $r) {
            if ($r === null || $r >= 1) {
                $inUse = $r;
                break;
            }
        }
        $first = $inUse ?? $copies[0];
        if ($row === null) {
            $row = (object) ['uses' => 0, 'repairs' => 0];
        }
        $row->copies = $copies;
        $each = $tags !== null ? array_values($tags) : null;
        if ($tag !== null || $each !== null || is_array($row->tags ?? null)) {
            $list = array_pad(array_slice(is_array($row->tags ?? null) ? array_values($row->tags) : [], 0, $had), $had, null);
            for ($i = 0; $i < max(1, $n); $i++) {
                $list[] = $each !== null ? ($each[$i] ?? null) : ($n === 1 ? $tag : null);
            }
            $row->tags = $list;
        }
        if ($first !== null) {
            $row->remaining = $first;
            $row->broken = $first <= 0;
        } else {
            unset($row->remaining);
            $row->broken = false;
        }
        $cond->{$class} = $row;
        $entries['playerState'] = (string) json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $entries;
    }

    /** drops.go: drop- and 16 hex. */
    public static function opId(mixed $op): bool
    {
        return is_string($op) && preg_match('/^drop-[0-9a-f]{16}$/', $op) === 1;
    }

    /** Moves one class in a character's ledger by $by (the row is locked: Ledger::lock). */
    private static function move(Db $db, int $user, array $state, string $class, int $by, int $now): void
    {
        $count = ($state['items'][$class] ?? 0) + $by;
        $items = $db->table(Ledger::ITEMS);
        $db->execute('UPDATE ' . $db->table(Ledger::TABLE) . ' SET updated_at = ? WHERE user_id = ?', [gmdate('Y-m-d H:i:s', $now), $user]);
        if ($count <= 0) {
            $db->execute("DELETE FROM {$items} WHERE user_id = ? AND class_tsid = ?", [$user, $class]);
        } else {
            $db->execute("INSERT INTO {$items} (user_id, class_tsid, count) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE count = VALUES(count)", [$user, $class, $count]);
        }
    }

    /** @param array<string, int> $counts */
    private static function goodsOf(array $counts): string
    {
        $items = [];
        foreach ($counts as $c => $n) {
            $items[] = ['c' => (string) $c, 'n' => (int) $n];
        }
        return (string) json_encode(['items' => $items, 'currants' => 0], JSON_UNESCAPED_SLASHES);
    }

    private static function goodsJson(string $c, int $n): string
    {
        return (string) json_encode(['items' => [['c' => $c, 'n' => $n]], 'currants' => 0], JSON_UNESCAPED_SLASHES);
    }

    private function signed(Request $request, string $route): void
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', $route, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
    }
}
