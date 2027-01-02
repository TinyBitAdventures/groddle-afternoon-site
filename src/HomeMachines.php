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
 * Machines set down on a home street (lane MACHINES; Austin 2026-11-01: "Let
 * owners set an assembled machine down on their street, as the original
 * did."). A Fuelmaker, Blockmaker, Metal Machine or Woodworker the owner put
 * down stands on their home street for everyone there, as a placed machine
 * did in the original (GameServerJS machine_base, the same in the four
 * files; fuelmaker.js lines):
 *
 * - Anyone on the street may use it, refuel it and collect what they made
 *   (verbs.use 633-684, refuel 442-558, collect 560-631: no owner check).
 *   One job at a time (canUse 1011-1021): the ingredients leave the maker's
 *   pack when it starts (players/inc_making.js 306-308), it runs count *
 *   wait_ms + 2200 ms (:187, :230-231), the tank pays the job's fuel when it
 *   is done (:760-777; Better / Betterer Blockmaker take 20 / 40% off the
 *   whole job, :768-776), and the outputs wait in the machine for whoever
 *   made it (setContents 1533-1544). While yours waits you cannot start
 *   another there (use 664-668). Anyone's but the owner's is gone after 6
 *   game days (expireOldContents 1146-1158, days_to_store_contents).
 * - A finished job by someone who is not the owner adds 7 to the owner's
 *   Magic Rock pool (inc_making.js:836; HomePool, inc_cultivation.js 168-178),
 *   on the game day it finished, whether or not anyone is online. (The source
 *   credited the street the maker stood on at that moment; here it is the
 *   machine's home: the intent of bug 8964.)
 * - Only the owner or a key-holder may take it away (disassemble 322,
 *   fully_disassemble 76, pick up 372), with Engineering (316), never while
 *   it runs (325-330), and other players' output in it is destroyed when they
 *   do (verifyDisassemble 1568-1581): here it is picked up whole, its tank
 *   with it (the remake's machines are pack tools).
 * - Where it may stand (machine_stand.js canDrop 770-788): the one setting
 *   it down not within 200 px of another machine (G1303, #669: canDrop asked
 *   pc.findCloseStack, which measured from the player, players/player.js
 *   1152-1186, while a stack dragged in Decoration Mode landed at the pointer,
 *   takeable.js 164-170; the realtime server sends where the player stands as
 *   "from", else they stand where it goes) and the machine not within 70 px
 *   of an end of the street. Ours: at most
 *   8 in one place; only the owner's own home: the home street, every floor
 *   of the house (the ground floor HOUSE_<id>, the upper ones HOUSE_<id>_<n>:
 *   G1249, #669, Glitch's house was one location; whoever may enter reaches
 *   every floor, R5, G1313) and
 *   the Tower's floors (lane HOMES2, Austin 2026-11-01: "Machines may stand on
 *   the home street, in the house and in the Tower"; the source allowed any
 *   location but an instance). Each row keeps its place ("street", "house",
 *   "house:1", "house:2", "tower:<floor>"; an upper floor only while the
 *   stored save has it), named by the
 *   realtime server from the street the actor stands on; the 200 px counts
 *   only machines in the same place (findCloseStack looks through one
 *   location's items, players/player.js 1152-1186), and in a room the ends
 *   are its inner walls (the house's side walls 76 px inside each end
 *   segment, a Tower floor's 130 to 1102: the game's home-decor
 *   interiorBounds, data "rooms"). #774 (Austin 2026-11-28: "allow machines
 *   in the back yard, as Glitch"): the ground floor's place takes in its back
 *   yard, room x from minus the yard's width (the stored save's
 *   homes.backYard) to the way into the house, 70 px from the yard's far end
 *   as from any end (Glitch's house began at minus the yard's width,
 *   locations/inc_homes.js 521-526), and kept off the way in (ours).
 * - The owner slides a placed machine along its floor of the house or the
 *   Tower (#730, G1333; Austin 2026-11-27: "slide them as Glitch: drag to
 *   move, no 200 px rule on a move"): verb "move" with the new rx, kept
 *   between the room's inner walls, its job and tank untouched. Glitch's
 *   move was itemstackModify (main.js doModifyItem 4852-4867: only "at
 *   home", no canDrop) where the owner could decorate (WorldModel.as 59).
 * - Only a machine on the home street pays the owner's pool: the house is not
 *   public (inc_cultivation.js:170) and the Magic Rock reads only the home
 *   street's rewards (players/inc_houses.js 1706-1709), so a Tower's were
 *   never collected.
 *
 * The Community Machine Rooms (lane machines, report #152; Austin
 * 2026-11-08: "Allow machines in the community machine rooms only."): a
 * player may also set their own machine down in the Meadow, Besara or Forest
 * room (config_prod.js:1332 machine_rooms), place "mr:meadow", "mr:besara",
 * "mr:forest", named by the realtime server from the room the actor stands
 * in. The row's owner is whoever set it down. There canDrop counts every
 * machine in the room, everyone's and the room's own (data "machineRooms":
 * the room's ends and its own machines' x, from the game's
 * js/machine-rooms.js), anyone uses, refuels and collects as anywhere, a
 * room is no POL so everyone's output goes after 6 game days, the owner's
 * too (expireOldContents 1146-1158), no pool is paid (no home), and only the
 * owner picks it up (ours: the source hid disassemble in a machine room,
 * isInCraftingAltar, fuelmaker.js 64 and 310, so nobody could). A machine
 * stays where it was set down while its owner is away, or for good.
 *
 * The owner's other homes (I1277, Austin 2026-12-30; the source's canDrop, machine_stand.js 770-794, let a stand down in
 * any of them): a tower apartment ("apartment", "apartment:1"), a treehouse ("treehouse"), an extra Quarter house with
 * its back yard ("lot:1"), named by HomeKinds::placeOf and kept in the `place` column as placeKept says. Not an Alakol
 * estate, and not a Bottletree apartment, whose rooms are on several levels while a row remembers only its x. All of it
 * is as in the house: whoever may enter that very home uses, refuels and collects; its owner and those with its own key
 * (not the house's) pick one up; at most 8 there, 200 px and 70 px as anywhere. An act there locks the holding's row
 * (Quarter::TABLE) before the machines', as Quarter::release does, so none is set down in a home given up meanwhile.
 * Giving the home up sends its machines back (giveBack); moving house keeps the home's number, so they go along.
 *
 * Everything that moves items goes through the ledger (G335), the same
 * bookkeeping LedgerSpend uses: a job's ingredients and a refuel's Fuel Cells
 * are a spend (a settled trade with nobody, a_id the player, the trade id the
 * act's op), output collected is a credit from nobody (a_id the player,
 * b_gave the items, b's side applied), so a save applies each once (the trade
 * slice's applied list; a load applies a missed one, Ledger::catchUp). The
 * site decides from the recipe data (data/home-machines.json, the game's
 * tools/build-home-machines.mjs), the machine's row and the player's ledger
 * and stored save (skills, cards), never from an amount the client names. A
 * machine's fuel comes from the owner's pack when it is set down (tool
 * points are the client's, as for any tool, G335 2.6) and is the site's from
 * then on. The machine itself is not a ledger class (no_trade): setting it
 * down and picking it up are applied by the owner's game once each, from
 * this feature's own slice (systems.features['home-machines'] placed and
 * taken). R70: an assembled machine set down is made of what was recorded
 * for it, once (backing): one picked up whole, what building one in the pack
 * took (the ledger's bank of built things), or its parts in the ledger; what
 * none covers stands as unbacked and comes off for nothing (apart). A machine
 * picked up before that (Austin 2026-12-07, "legacy = once"): the stored saves
 * as they stood are counted once (snapshotLegacy, bin/machine-legacy.php), and
 * each machine counted is set down whole and comes apart as before, once.
 *
 *   POST groddle/v1/homes/machines   (the realtime server, signed; home_machines.go)
 *        {"op":"hm-<16 hex>","owner":7,"actor":9,"place":"street|house|house:<1..2>|tower:<0..8>|apartment[:<n>]|treehouse[:<n>]|lot:<n>","verb":"place|take|use|collect|refuel|music|check|move|disassemble|disassemble_full|pickup|stand_assemble|add|install|assemble_full",
 *         "id":"hm-…","class":"fuelmaker","rx":120,"from":{"rx":340,"dy":0},"fuel":50,"key":"fuel_cell","qty":2,"all":true,"force":true,"on":true}
 *        200 {"status":"settled","machine":{…}|null,"gone":"hm-…"?,"receipt":{"op","gave"|"got"}?,"taken":{"class","fuel"}?,"paid":[…],"now":ms}
 *        | 409 {"status":"refused","why":"…","text":"…","machine":{…}|null,"now":ms}
 *   GET  groddle/v1/homes/{owner}/machines   anyone not blocked: the machines as they stand (each with its place), whether I may pick one up, and the house's back yard and wall segments
 *        ?rooms=1 also lists the machines in the owner's other homes the asker may enter; &at=lot:1 adds "room": that home's own mayTake, back yard and segments
 *   GET  groddle/v1/homes/machines           mine to apply: my placed machines (id, class), what I picked up (dropped once my save lists it), and credits my save has not applied
 *   GET  groddle/v1/machine-rooms/{meadow|besara|forest}/machines   anyone signed in: every player's machine in that room as it stands, with its owner and their name
 *
 * Table groddle_home_machines.
 */
final readonly class HomeMachines
{
    public const TABLE = 'groddle_home_machines';
    public const ROUTE = '/groddle/v1/homes/machines';
    public const SLICE = 'home-machines';
    public const STREET = 'RH_HOME_EXT';
    public const VERBS = ['place', 'take', 'use', 'collect', 'refuel', 'music', 'check', 'move', 'disassemble', 'disassemble_full', 'pickup', 'stand_assemble', 'add', 'install', 'assemble_full'];
    /** Lane partsback: the parts-back acts (build()), as Glitch's machine_stand and machine_base verbs. */
    public const BUILD_VERBS = ['stand_assemble', 'add', 'install', 'assemble_full'];
    /** machine_stand.js assemble_*'s card (Master Assembler). */
    public const ASSEMBLER = 'engineering_assemble_machine';
    /** #781: the taking-apart acts (apart()), as Glitch's machine_base and machine_part_base verbs. */
    public const APART_VERBS = ['disassemble', 'disassemble_full', 'pickup'];
    public const STAND = 'machine_stand';
    /** fuelmaker.js fully_disassemble's card (Master Exploder). */
    public const EXPLODER = 'engineering_disassemble_machine';
    public const PLACE_STREET = 'street';
    public const PLACE_HOUSE = 'house';
    /** The machine rooms' places (the game's js/home-machines.js MACHINE_ROOM_PLACES). */
    public const ROOMS = ['meadow', 'besara', 'forest'];
    /** #1507: built-in Community Machine Room machines (status 'fixed', owner_id 0, id 'rm-...'). */
    public const STATUS_FIXED = 'fixed';
    public const FIXED_VERBS = ['use', 'collect', 'refuel', 'music', 'check'];
    /** #1507: the ten built Group Halls with a Community Machine Room (HallSocial::STREETS). */
    public const HALL_JOBS = ['689', '690', '691', '692', '693', '694', '695', '696', '697', '698'];
    public const ENGINEERING = 'engineering_1';
    /** I1277: the owner's other homes a machine may stand in, and how the `place` column (10 wide) begins for each. */
    public const HOME_ROOMS = ['apartment' => 'apt', 'treehouse' => 'tree', 'lot' => 'lot'];
    /** The furthest from the house a machine may stand (ours: past any yard). */
    public const RX_MAX = 20000;

    /** #1507: fixed room machines cannot be picked up, moved, or disassembled. */
    public const TEXT_FIXED = 'That community machine cannot be picked up or taken apart.';
    public const TEXT_HALL_DENIED = 'You do not have access to this Group Hall machine room.';

    // fuelmaker.js and machine_stand.js where marked; ours otherwise.
    public const TEXT_GONE = 'That is not there any more.';
    public const TEXT_HERE = 'This %s cannot be placed here.'; // machine_stand.js canDrop
    /** #730 (G1333): ours. The 200 px is from where you stand (placeWhy 'near'); the game's js/home-machines.js placeNear. */
    public const TEXT_NEAR = 'Stand further from the other machines to set this one down.';
    /** #774: ours, between the back yard and the room (placeWhy 'door'); the game's js/home-machines.js placeWayIn. */
    public const TEXT_DOOR = 'Keep the way into your house clear.';
    public const TEXT_MANY = 'You have a lot of machines out already.';
    public const TEXT_RUNNING = 'The machine is still running. %s remaining.'; // verbs.use 657
    public const TEXT_OTHER = 'Someone else is using this. %s remaining.'; // verbs.use 659
    public const TEXT_IN_USE = 'The machine is still in use.'; // disassemble 327
    public const TEXT_SOMEONE = 'Someone else is using this.'; // disassemble 329
    public const TEXT_SKILL = 'You need to know %s to use this.'; // inc_making.js:96
    public const TEXT_FUEL = 'This %s does not have enough fuel remaining.'; // inc_making.js:100
    public const TEXT_SHORT = "You don't have enough of that item."; // inc_trading.js:456
    public const TEXT_ROOM = 'There is not enough space for a fuel cell. Current level: %d/%d'; // refuel 458
    public const TEXT_CELLS = "You don't have any fuel cells."; // refuel 462
    public const TEXT_NOTHING = 'There is nothing in it for you.';
    public const TEXT_WAITING = 'Collect what is in the machine first.';
    public const TEXT_DENIED = 'Only the owner or a keyholder of this location can pick up this %s.'; // disassemble 322
    public const TEXT_ENGINEERING = 'You need to know Engineering to do this.'; // disassemble 316
    public const TEXT_OTHERS = 'Are you sure you want to pick this up? The machine contains items belonging to other players that will be destroyed.'; // 1573
    public const TEXT_RECIPE = "This machine doesn't make that.";
    public const TEXT_QTY = "That's more than it can make at once.";
    public const TEXT_OWN = 'Only the owner can set a machine down here.';
    /** #781: ours (Glitch hid use, refuel, collect and pick up on a machine part way apart: state null). */
    public const TEXT_APART = 'The machine is not assembled.';
    public const TEXT_DENIED_APART = 'Only the owner or a keyholder of this location can disassemble this %s'; // fuelmaker.js:322
    public const TEXT_OTHERS_APART = 'Are you sure you want to disassemble this? The machine contains items belonging to other players that will be destroyed.'; // fuelmaker.js:1573
    public const TEXT_EXPLODER = 'You need the Master Exploder upgrade.'; // ours (Glitch hid fully disassemble without it, fuelmaker.js:55)
    /** A part that does not go on next, out of order or for another machine (machine_stand.js:584, the part's own place). */
    public const TEXT_NOT_NEEDED = 'There are no nearby machines currently in need of this part.';
    public const TEXT_STAND_DOWN = 'The Machine Stand must be assembled'; // machine_stand.js:166
    public const TEXT_ASSEMBLER = 'You need the Master Assembler upgrade.'; // ours (Glitch hid assemble_* without it, machine_stand.js:153)
    /** Ours: Glitch let anyone place and install; here, as for taking apart, the owner or a key-holder. */
    public const TEXT_DENIED_BUILD = 'Only the owner or a keyholder of this location can build this %s.';
    /** #730 (G1333): ours. Glitch's move (main.js doModifyItem 4853) said "You are not at home". */
    public const TEXT_MOVE = 'Only the owner can move a machine.';
    public const TEXT_BLOCKED = 'You can\'t do that here.';
    /** #781 (reopened): ours (the game's js/home-machines.js standHome): a stand goes down only where its Assemble works. */
    public const TEXT_STAND_HOME = 'You can only set a Machine Stand down at home: on your home street, in your house, its back yard or your Tower, or in a treehouse, tower apartment or extra Quarter house of yours.';
    /** I1277: the most picked up machines one answer lists: fewer than a game keeps the ids of (its TAKEN_KEEP, 24), so none is taken in twice. The rest come once a save lists these. */
    private const TAKEN_MOST = 20;
    /** I1277: ours (the game's js/home-machines.js placeBog says the first). */
    public const TEXT_BOG = "Machines can't stand in a Bottletree apartment. Its rooms are on different levels.";
    public const TEXT_NOT_HELD = 'You need to own this home to do that.';

    public function __construct(private Seams $minn)
    {
    }

    // —— The realtime server ——

    #[Route(Method::Post, self::ROUTE, policy: new Policy(Access::Public))]
    public function act(Request $request): Response
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', self::ROUTE, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $b = json_decode($request->body, true);
        $b = is_array($b) ? $b : [];
        $op = $b['op'] ?? null;
        $owner = $b['owner'] ?? null;
        $actor = $b['actor'] ?? null;
        $verb = $b['verb'] ?? null;
        $place = $b['place'] ?? self::PLACE_STREET;
        $isFixed = $owner === 0;
        if (!self::opId($op) || !is_int($owner) || !is_int($actor) || $owner < 0 || $actor <= 0 || !in_array($verb, self::VERBS, true)
            || !self::placeId($place)) {
            throw new RestError('groddle_machine_invalid', 'Name the act.', 400);
        }
        if ($isFixed) {
            if (!self::isAnyRoom($place) || !self::fixedId($b['id'] ?? null)) {
                throw new RestError('groddle_machine_invalid', 'Name the act.', 400);
            }
            if (!in_array($verb, self::FIXED_VERBS, true)) {
                return Response::json(['status' => 'refused', 'why' => 'fixed', 'text' => self::TEXT_FIXED, 'now' => self::nowMs()], 409);
            }
        } else {
            if (($verb !== 'place' && $verb !== 'check' && !self::opId($b['id'] ?? null))
                || (($verb === 'add' || $verb === 'assemble_full') && (!is_string($b['class'] ?? null) || !preg_match('/^[a-z][a-z_]{2,40}$/', $b['class'])))) {
                throw new RestError('groddle_machine_invalid', 'Name the act.', 400);
            }
            if (self::isHallRoom($place)) {
                return Response::json(['status' => 'refused', 'why' => 'room', 'text' => self::TEXT_BLOCKED, 'now' => self::nowMs()], 409);
            }
        }
        if (self::isHallRoom($place) && !$this->canAccessHallRoom($place, $actor)) {
            return Response::json(['status' => 'refused', 'why' => 'denied', 'text' => self::TEXT_HALL_DENIED, 'now' => self::nowMs()], 409);
        }
        if ($owner > 0 && $owner !== $actor && $this->blocked($owner, $actor)) {
            return Response::json(['status' => 'refused', 'why' => 'blocked', 'text' => self::TEXT_BLOCKED, 'now' => self::nowMs()], 409);
        }
        $b['place'] = $place;
        // A machine room has no key-holders: only the owner picks one up there. I1277: another home of theirs has keys of its own.
        $keyTo = self::homeRoom($place) !== null ? $place : Neighbours::PLACE_HOUSE;
        $mayTake = !$isFixed && ($verb === 'take' || in_array($verb, self::APART_VERBS, true) || in_array($verb, self::BUILD_VERBS, true)) && ($owner === $actor || (!self::isRoom($place) && (new Neighbours($this->minn))->holdsKeyTo($owner, $actor, $keyTo)));
        $out = Ledger::atomically($this->minn->db, fn (): array => $this->run($op, $owner, $actor, $verb, $b, $mayTake));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /** @return array<string, mixed> */
    private function run(string $op, int $owner, int $actor, string $verb, array $b, bool $mayTake): array
    {
        $db = $this->minn->db;
        $rules = self::rules();
        $now = self::nowMs();
        $t = $db->table(self::TABLE);
        $rows = [];
        // I1277: the home it is in, first and locked: never one given up a moment ago (Quarter::release locks it first too).
        $home = self::homeRoom($b['place']);
        if ($home !== null && $db->value('SELECT 1 FROM ' . $db->table(Quarter::TABLE) . ' WHERE user_id = ? AND kind = ? AND room = ? LIMIT 1 FOR UPDATE', [$owner, $home['kind'], $home['room']]) === null) {
            return ['status' => 'refused', 'now' => $now, 'paid' => [], 'why' => 'gone', 'text' => $actor === $owner ? self::TEXT_NOT_HELD : self::TEXT_GONE, 'machine' => null];
        }
        if ($owner === 0) {
            $place = (string) $b['place'];
            $this->ensureFixedRoom($place, $rules);
            foreach ($db->rows("SELECT * FROM {$t} WHERE owner_id = 0 AND place = ? AND status = ? FOR UPDATE", [$place, self::STATUS_FIXED]) as $r) {
                $rows[(string) $r['id']] = self::rowOf($r);
            }
        } else {
            foreach ($db->rows("SELECT * FROM {$t} WHERE owner_id = ? FOR UPDATE", [$owner]) as $r) {
                $rows[(string) $r['id']] = self::rowOf($r);
            }
        }
        $paid = $this->settleAll($rules, $owner, $rows, $now);
        $answer = fn (string $status, array $extra = []): array => ['status' => $status, 'now' => $now, 'paid' => $paid] + $extra;
        $refuse = fn (string $why, string $text, ?array $row = null): array => $answer('refused', ['why' => $why, 'text' => $text, 'machine' => $row !== null ? self::view($row) : null]);

        if ($verb === 'place') {
            $trades = $db->table(Ledger::TRADES);
            if (isset($rows[$op])) {
                // #781 (reopened): a retried stand's place brings its receipt again (the pack applies it once).
                $had = $rows[$op]['class'] === self::STAND ? $db->row("SELECT a_gave FROM {$trades} WHERE trade_id = ? AND status = 'settled'", [$op]) : null;
                return $answer('settled', ['machine' => self::view($rows[$op])] + ($had !== null ? ['receipt' => ['op' => $op, 'gave' => json_decode((string) $had['a_gave'], true)]] : []));
            }
            if ($actor !== $owner) {
                return $refuse('own', self::TEXT_OWN);
            }
            $class = $b['class'] ?? null;
            $place = (string) $b['place'];
            $start = self::placeStart($rules, $class, $place, $b['fuel'] ?? null, $class !== self::STAND || in_array(self::ENGINEERING, HomeYard::learned(Neighbours::state($db, $owner)), true));
            if (isset($start['why'])) {
                return $refuse($start['why'], $start['why'] === 'room' ? self::TEXT_STAND_HOME : self::TEXT_ENGINEERING);
            }
            $fixed = [];
            if (self::isRoom($place)) {
                // Everyone's machines in the room, locked so two never land within 200 px of each other.
                $placed = [];
                foreach ($db->rows("SELECT * FROM {$t} WHERE place = ? AND status = 'placed' FOR UPDATE", [$place]) as $r) {
                    $placed[] = self::rowOf($r);
                }
                $span = self::roomSpan($rules, $place);
                $fixed = self::roomFixed($rules, $place);
            } else {
                $state = Neighbours::state($db, $owner);
                if (!Neighbours::hasHome($state)) {
                    return $refuse('no_home', HomePool::TEXT_NO_HOME);
                }
                if ($home !== null && $home['kind'] === HomeKinds::APARTMENT && Quarter::isBogApartment($this->minn, $owner, $home['room'])) {
                    return $refuse('levels', self::TEXT_BOG);
                }
                $placed = array_values(array_filter($rows, static fn (array $r): bool => $r['status'] === 'placed' && $r['place'] === $place));
                $span = self::span($rules, $place, $state);
            }
            if ($span === false) {
                return $refuse('here', sprintf(self::TEXT_HERE, self::label($rules, is_string($class) ? $class : '')));
            }
            $from = self::fromOf($b['from'] ?? null);
            $why = $from === false ? 'here' : self::placeWhy($rules, $placed, $class, $b['rx'] ?? null, $span, $fixed, $from);
            if ($why !== null) {
                return $refuse($why, match ($why) {
                    'many' => self::TEXT_MANY,
                    'near' => self::TEXT_NEAR,
                    'door' => self::TEXT_DOOR,
                    default => sprintf(self::TEXT_HERE, self::label($rules, is_string($class) ? $class : '')),
                });
            }
            $fuel = $start['fuel'];
            $spend = $start['spend'];
            $unbacked = [];
            if ($class !== self::STAND) {
                $backing = $this->backing($op, $owner, (string) $class, $b['fuel'] ?? null, $rules);
                $fuel = $backing['fuel'];
                $unbacked = $backing['unbacked'];
            }
            $row = ['id' => $op, 'owner' => $owner, 'class' => $class, 'place' => $place, 'rx' => (int) $b['rx'], 'fuel' => $fuel, 'music' => true, 'job' => null, 'contents' => [], 'status' => 'placed', 'taken_op' => null, 'taker' => null, 'step' => $start['step'], 'loose' => false, 'unbacked' => $unbacked];
            if ($spend !== []) {
                // #781 (reopened): the stand leaves the owner's ledger here, once (the op its trade id), as a part put on does (build).
                $ledger = Ledger::fromSeams($this->minn);
                $state = $ledger->lock($owner, time());
                foreach ($spend as $c => $n) {
                    if (($state['items'][$c] ?? 0) < $n) {
                        $db->execute("INSERT INTO {$trades} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'void', ?, 0, ?, '{\"items\":[],\"currants\":0}', NULL, ?)", [$op, $owner, self::goodsJson($spend), gmdate('Y-m-d H:i:s')]);
                        $ledger->log($owner, 'refuse', ['spend' => $op, 'why' => 'home_machine_stand', 'short' => ['id' => $owner, 'c' => (string) $c]], time());
                        $waiting = $ledger->waitingFor($owner, ['items' => $spend, 'currants' => 0], 'use', time());
                        return $waiting === null ? $refuse('short', self::TEXT_SHORT) : $answer('refused', $waiting + ['machine' => null]);
                    }
                }
                $this->spend($ledger, $op, $owner, $state, $spend, 'home_machine_stand');
            }
            $stamp = gmdate('Y-m-d H:i:s');
            $db->execute("INSERT INTO {$t} (id, owner_id, class_tsid, place, rx, fuel, music, job, contents, status, step, loose, unbacked, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 1, NULL, '{}', 'placed', ?, 0, ?, ?, ?)",
                [$op, $owner, $class, self::placeKept($place), $row['rx'], $fuel, $start['step'], self::unbackedJson($unbacked), $stamp, $stamp]);
            return $answer('settled', ['machine' => self::view($row)] + ($spend !== [] ? ['receipt' => ['op' => $op, 'gave' => self::goods($spend)]] : []));
        }

        if ($verb === 'check') {
            $id = $b['id'] ?? null;
            $okRow = is_string($id) && isset($rows[$id]) && ($rows[$id]['status'] === 'placed' || $rows[$id]['status'] === self::STATUS_FIXED) && $rows[$id]['place'] === $b['place'];
            return $answer('settled', ['machine' => $okRow ? self::view($rows[$id]) : null]);
        }

        $id = (string) $b['id'];
        if (in_array($verb, self::BUILD_VERBS, true)) {
            return $this->build($op, $owner, $actor, $verb, $b, $mayTake, $rows, $rules, $now, $answer, $refuse);
        }
        if (in_array($verb, self::APART_VERBS, true)) {
            return $this->apart($op, $owner, $actor, $verb, $b, $mayTake, $rows, $rules, $now, $answer, $refuse);
        }
        if ($verb === 'take') {
            foreach ($rows as $r) {
                if ($r['taken_op'] === $op) {
                    return $answer('settled', ['gone' => $r['id'], 'taken' => ['op' => $op, 'class' => $r['class'], 'fuel' => $r['fuel']]]);
                }
            }
        }
        $row = $rows[$id] ?? null;
        // The actor stands where the machine does (the verbs' ok_states "in_location").
        if ($row === null || ($row['status'] !== 'placed' && $row['status'] !== self::STATUS_FIXED) || $row['place'] !== $b['place']) {
            return $refuse('gone', self::TEXT_GONE);
        }
        if (self::isFixed($row) && !in_array($verb, self::FIXED_VERBS, true)) {
            return $refuse('fixed', self::TEXT_FIXED, $row);
        }
        $label = self::label($rules, $row['class']);
        // #781: a machine part way apart, or the stand left standing, has only the taking-apart acts.
        if (!self::assembled($row) && $verb !== 'move') {
            return $refuse('apart', self::TEXT_APART, $row);
        }

        if ($verb === 'take') {
            $actorState = $actor === $owner ? Neighbours::state($db, $owner) : Neighbours::state($db, $actor);
            $why = self::takeWhy($row, $actor, $mayTake, in_array(self::ENGINEERING, HomeYard::learned($actorState), true), ($b['force'] ?? false) === true, $now);
            if ($why !== null) {
                $text = match ($why) {
                    'denied' => sprintf(self::TEXT_DENIED, $label),
                    'engineering' => self::TEXT_ENGINEERING,
                    'running' => (string) ($row['job']['user'] ?? 0) === (string) $actor ? self::TEXT_IN_USE : self::TEXT_SOMEONE,
                    'waiting' => self::TEXT_WAITING,
                    default => self::TEXT_OTHERS,
                };
                return $refuse($why, $text, $row);
            }
            $db->execute("UPDATE {$t} SET status = 'taken', taken_op = ?, taker_id = ?, job = NULL, contents = '{}', updated_at = ? WHERE id = ?", [$op, $actor, gmdate('Y-m-d H:i:s'), $id]);
            return $answer('settled', ['gone' => $id, 'taken' => ['op' => $op, 'class' => $row['class'], 'fuel' => $row['fuel']]]);
        }

        if ($verb === 'move') {
            // #730 (G1333, Austin 2026-11-27: "slide them as Glitch: drag to move, no 200 px rule on a move"):
            // the owner slides it along its floor (the realtime server names the floor, so it stays on it),
            // job and tank untouched. Glitch's move was itemstackModify (main.js doModifyItem 4852-4867: at
            // home, then put there; no canDrop) on a floor of the house or the Tower (can_decorate).
            if ($actor !== $owner) {
                return $refuse('own', self::TEXT_MOVE, $row);
            }
            $span = self::isRoom($row['place']) || $row['place'] === self::PLACE_STREET ? false : self::span($rules, $row['place'], Neighbours::state($db, $owner));
            $rx = $b['rx'] ?? null;
            if (self::moveWhy($span, $rx) !== null) {
                return $refuse('here', sprintf(self::TEXT_HERE, $label), $row);
            }
            $db->execute("UPDATE {$t} SET rx = ?, updated_at = ? WHERE id = ?", [$rx, gmdate('Y-m-d H:i:s'), $id]);
            $row['rx'] = $rx;
            return $answer('settled', ['machine' => self::view($row)]);
        }

        if ($verb === 'music') {
            $on = ($b['on'] ?? true) === true;
            $db->execute("UPDATE {$t} SET music = ?, updated_at = ? WHERE id = ?", [$on ? 1 : 0, gmdate('Y-m-d H:i:s'), $id]);
            $row['music'] = $on;
            return $answer('settled', ['machine' => self::view($row)]);
        }

        $ledger = Ledger::fromSeams($this->minn);
        $trades = $db->table(Ledger::TRADES);
        $had = $db->row("SELECT status, a_gave, b_gave FROM {$trades} WHERE trade_id = ? FOR UPDATE", [$op]);
        if ($had !== null) {
            // The same act asked again (the server's retry): as recorded.
            $receipt = $verb === 'collect'
                ? ['op' => $op, 'got' => json_decode((string) $had['b_gave'], true)]
                : ['op' => $op, 'gave' => json_decode((string) $had['a_gave'], true)];
            return $had['status'] === 'settled' ? $answer('settled', ['machine' => self::view($row), 'receipt' => $receipt]) : $refuse('short', self::TEXT_SHORT, $row);
        }

        if ($verb === 'refuel') {
            $fit = self::refuelFit($rules, $row['fuel'], ($b['all'] ?? false) === true ? (int) floor((int) $rules['maxFuel'] / (int) $rules['perCell']) : 1);
            if ($fit === 0) {
                return $refuse('full', sprintf(self::TEXT_ROOM, $row['fuel'], (int) $rules['maxFuel']), $row);
            }
            $state = $ledger->lock($actor, time());
            $cells = min($fit, (int) ($state['items']['fuel_cell'] ?? 0));
            if ($cells < 1) {
                return $refuse('cells', self::TEXT_CELLS, $row);
            }
            $this->spend($ledger, $op, $actor, $state, ['fuel_cell' => $cells], 'home_machine_fuel');
            $row['fuel'] = min((int) $rules['maxFuel'], $row['fuel'] + $cells * (int) $rules['perCell']);
            $db->execute("UPDATE {$t} SET fuel = ?, updated_at = ? WHERE id = ?", [$row['fuel'], gmdate('Y-m-d H:i:s'), $id]);
            return $answer('settled', ['machine' => self::view($row), 'receipt' => ['op' => $op, 'gave' => self::goods(['fuel_cell' => $cells])], 'cells' => $cells]);
        }

        if ($verb === 'collect') {
            $items = $row['contents'][(string) $actor]['items'] ?? [];
            if ($items === []) {
                return $refuse('nothing', self::TEXT_NOTHING, $row);
            }
            $this->credit($ledger, $op, $actor, $items);
            unset($row['contents'][(string) $actor]);
            $db->execute("UPDATE {$t} SET contents = ?, updated_at = ? WHERE id = ?", [self::contentsJson($row['contents']), gmdate('Y-m-d H:i:s'), $id]);
            return $answer('settled', ['machine' => self::view($row), 'receipt' => ['op' => $op, 'got' => self::goods($items)]]);
        }

        // use: start a job.
        $actorState = Neighbours::state($db, $actor);
        $key = $b['key'] ?? null;
        $judged = self::start($rules, $row, $actor, is_string($key) ? $key : '', is_int($b['qty'] ?? null) ? $b['qty'] : 0, HomeYard::learned($actorState), HomeYard::upgrades($actorState), $now);
        if (isset($judged['why'])) {
            return $refuse($judged['why'], $judged['text'], $row);
        }
        $state = $ledger->lock($actor, time());
        foreach ($judged['held'] as $c => $n) {
            if (($state['items'][$c] ?? 0) < $n) {
                $db->execute("INSERT INTO {$trades} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'void', ?, 0, ?, '{\"items\":[],\"currants\":0}', NULL, ?)", [$op, $actor, self::goodsJson($judged['held']), gmdate('Y-m-d H:i:s')]);
                $ledger->log($actor, 'refuse', ['spend' => $op, 'why' => 'home_machine', 'short' => ['id' => $actor, 'c' => (string) $c]], time());
                // #691: past today's limit, not yet in the ledger (Ledger::waitingFor).
                $waiting = $ledger->waitingFor($actor, ['items' => $judged['held'], 'currants' => 0], 'use', time());
                return $waiting === null ? $refuse('short', self::TEXT_SHORT, $row) : $answer('refused', $waiting + ['machine' => self::view($row)]);
            }
        }
        $this->spend($ledger, $op, $actor, $state, $judged['held'], 'home_machine');
        $row['job'] = $judged['job'];
        $db->execute("UPDATE {$t} SET job = ?, updated_at = ? WHERE id = ?", [json_encode($row['job'], JSON_UNESCAPED_SLASHES), gmdate('Y-m-d H:i:s'), $id]);
        return $answer('settled', ['machine' => self::view($row), 'receipt' => ['op' => $op, 'gave' => self::goods($judged['held'])]]);
    }

    // —— Anyone at the home ——

    /** The machines on a home street as they stand now, and whether I may pick one up (the owner or a key-holder). */
    #[Route(Method::Get, '/groddle/v1/homes/{id:\d+}/machines', policy: new Policy(Access::SignedIn))]
    public function view_(Request $request, string $id): Response
    {
        $owner = (int) $id;
        $me = $this->minn->reader->userId;
        $db = $this->minn->db;
        if ($owner <= 0 || ($owner !== $me && $this->blocked($owner, $me))) {
            throw new RestError('groddle_machines_blocked', self::TEXT_BLOCKED, 403);
        }
        $rules = self::rules();
        $out = Ledger::atomically($db, function () use ($db, $rules, $owner): array {
            $now = self::nowMs();
            $rows = [];
            foreach ($db->rows('SELECT * FROM ' . $db->table(self::TABLE) . " WHERE owner_id = ? AND status = 'placed' FOR UPDATE", [$owner]) as $r) {
                $rows[(string) $r['id']] = self::rowOf($r);
            }
            $this->settleAll($rules, $owner, $rows, $now);
            return ['now' => $now, 'machines' => array_values(array_map(self::view(...), $rows))];
        });
        $state = Neighbours::state($db, $owner);
        $homes = Neighbours::homesSlice($state, false);
        // G1018: the house's machines and its back yard are for whoever may enter (Neighbours::mayEnter).
        $inside = (new Neighbours($this->minn))->mayEnter($request, $owner, $me);
        // I1277: each other home's machines for whoever may enter that very one, and only to a game that asks: an older one would draw them on the street.
        $rooms = $request->query('rooms') === '1';
        $may = [];
        $enters = function (string $place) use (&$may, $rooms, $request, $owner, $me): bool {
            return $may[$place] ??= $rooms && (new Neighbours($this->minn))->mayEnter($request, $owner, $me, $place);
        };
        $out['machines'] = array_values(array_filter($out['machines'], static fn (array $m): bool => match (true) {
            self::homeRoom($m['place']) !== null => $enters($m['place']),
            default => $inside || $m['place'] === self::PLACE_STREET,
        }));
        $at = self::homeRoom($request->query('at'));
        if ($at !== null && $enters($place = HomeKinds::placeOf($at['kind'], $at['room']))) {
            $slice = $state?->systems?->features?->homes ?? null;
            $saved = HomeKinds::savedRoom(is_object($slice) ? $slice : null, $at['kind'], $at['room']);
            $out['room'] = [
                'place' => $place,
                'mayTake' => $owner === $me || (new Neighbours($this->minn))->holdsKeyTo($owner, $me, $place),
                'backYard' => $at['kind'] === HomeKinds::LOT && is_object($saved?->yard ?? null) ? $saved->yard : (object) [],
                'segments' => self::segmentsOf(self::rules(), $saved),
            ];
        }
        return Response::json($out + [
            'owner' => $owner,
            'name' => (new Characters($db))->namesOf([$owner])[$owner] ?? '',
            'cult' => is_object($homes?->cult ?? null) ? $homes->cult : (object) [],
            // Where the house's machines stand: past the back yard, between the house's walls.
            'backYard' => $inside && is_object($homes?->backYard ?? null) ? $homes->backYard : (object) [],
            'inside' => $inside,
            'segments' => self::houseSegments(self::rules(), $state),
            'mayTake' => $owner === $me || (new Neighbours($this->minn))->holdsKeyTo($owner, $me),
        ]);
    }

    /** What my game applies once: the ids of my placed machines, and what I picked up (gone once my stored save lists it). */
    #[Route(Method::Get, self::ROUTE, policy: new Policy(Access::SignedIn))]
    public function mine(Request $request): Response
    {
        $db = $this->minn->db;
        $me = $this->minn->reader->userId;
        $t = $db->table(self::TABLE);
        $applied = self::sliceList(Neighbours::state($db, $me), 'taken');
        if ($applied !== []) {
            Ledger::atomically($db, function () use ($db, $me, $applied): void {
                self::settleTakenOps($db, $me, $applied, time());
            });
        }
        $placed = array_map(static fn (array $r): array => ['id' => (string) $r['id'], 'class' => (string) $r['class_tsid']], $db->rows("SELECT id, class_tsid FROM {$t} WHERE owner_id = ? AND status = 'placed' ORDER BY created_at, id", [$me]));
        $taken = [];
        foreach ($db->rows("SELECT id, owner_id, taken_op, class_tsid, fuel FROM {$t} WHERE taker_id = ? AND status = 'taken' ORDER BY updated_at, id LIMIT " . self::TAKEN_MOST, [$me]) as $r) {
            // `id`, of my own only: a game that never heard it was set down takes it out of the pack before it puts it back.
            $taken[] = ['op' => (string) $r['taken_op'], 'class' => (string) $r['class_tsid'], 'fuel' => (int) $r['fuel']] + ((int) $r['owner_id'] === $me ? ['id' => (string) $r['id']] : []);
        }
        return Response::json(['placed' => $placed, 'taken' => $taken, 'credits' => $this->creditsFor($me)]);
    }

    /**
     * I1277: what came out of machines for me that my stored save has not applied (giveBack's, or a Collect whose answer
     * was lost), so an open game has it now and not at its next load. Its own list of applied trades takes each once; a few
     * at a time, for that list is short (LedgerMath::APPLIED_KEEP): the rest come once a save has these.
     *
     * @return list<array{op: string, got: mixed}>
     */
    private function creditsFor(int $me): array
    {
        $db = $this->minn->db;
        $out = [];
        foreach ($db->rows('SELECT trade_id, a_gave, b_gave FROM ' . $db->table(Ledger::TRADES) . " WHERE a_id = ? AND a_applied_at IS NULL AND status = 'settled' AND trade_id LIKE 'hm-%' ORDER BY created_at, trade_id LIMIT 12", [$me]) as $r) {
            $gave = json_decode((string) $r['a_gave'], true);
            if (($gave['items'] ?? []) === [] && (int) ($gave['currants'] ?? 0) === 0) {
                $out[] = ['op' => (string) $r['trade_id'], 'got' => json_decode((string) $r['b_gave'], true)];
            }
        }
        return $out;
    }

    /**
     * I1277: a home given up sends its machines back, inside the caller's transaction (Quarter::clearRoom, the
     * holding's row locked). A job running there ends now, its fuel paid and what it makes kept. What waits in a
     * machine goes to whoever made it, as their Collect would have brought it (their game has it at its next load).
     * A whole machine waits for its owner as one picked up does (mine), its tank and what it is made of with it; one
     * part way built or taken apart, and a Machine Stand, come back as the parts on it. The ids are made from the
     * machine's own, which stands once, so nothing comes twice.
     */
    public function giveBack(int $owner, string $kind, int $room): void
    {
        $place = HomeKinds::placeOf($kind, $room);
        if ($owner <= 0 || self::homeRoom($place) === null) {
            return;
        }
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $found = $db->rows("SELECT * FROM {$t} WHERE owner_id = ? AND place = ? AND status = 'placed' ORDER BY id FOR UPDATE", [$owner, self::placeKept($place)]);
        if ($found === []) {
            return;
        }
        $rules = self::rules();
        $now = self::nowMs();
        $stamp = gmdate('Y-m-d H:i:s');
        $back = static fn (string $id, string $to): string => 'hm-' . substr(hash('sha256', "back {$id} {$to}"), 0, 16);
        $credits = [];
        foreach ($found as $r) {
            $row = self::rowOf($r);
            if (is_array($row['job'])) {
                $row['job']['ready'] = min($now, (int) $row['job']['ready']);
            }
            [$row] = self::settle($rules, $row, $owner, $now);
            foreach ($row['contents'] as $user => $c) {
                $credits[(int) $user][$back($row['id'], (string) $user)] = $c['items'];
            }
            if (self::assembled($row)) {
                $db->execute("UPDATE {$t} SET status = 'taken', taken_op = ?, taker_id = ?, fuel = ?, job = NULL, contents = '{}', updated_at = ? WHERE id = ?", [$back($row['id'], 'whole'), $owner, $row['fuel'], $stamp, $row['id']]);
                continue;
            }
            [$parts] = self::backedPart(self::partsOn($rules, $row), $row['unbacked']);
            if ($parts !== []) {
                $credits[$owner][$back($row['id'], 'parts')] = $parts;
            }
            $db->execute("DELETE FROM {$t} WHERE id = ?", [$row['id']]);
        }
        $ledger = Ledger::fromSeams($this->minn);
        ksort($credits);
        foreach ($credits as $user => $ops) {
            foreach ($ops as $op => $items) {
                $this->credit($ledger, $op, $user, $items);
            }
        }
        $ledger->log($owner, 'machines_back', ['place' => $place, 'ids' => array_map(static fn (array $r): string => (string) $r['id'], $found)], time());
    }

    /** What stands there of a machine part way built or taken apart, or of a Machine Stand: its parts (apartStep takes them off one by one). @return array<string, int> */
    public static function partsOn(array $rules, array $row): array
    {
        $on = [self::STAND => 1];
        if ($row['class'] !== self::STAND) {
            $parts = array_values(array_filter(array_keys($rules['machines'][$row['class']]['parts'] ?? []), static fn (string $c): bool => $c !== self::STAND));
            foreach (array_slice($parts, 0, max(0, (int) ($row['step'] ?? 4) - 1)) as $part) {
                $on[$part] = ($on[$part] ?? 0) + 1;
            }
        }
        return $on;
    }

    /** Every machine in a Community Machine Room (player-placed in `machines`, built-in in `fixed`). */
    #[Route(Method::Get, '/groddle/v1/machine-rooms/{room:[a-z]+}/machines', policy: new Policy(Access::SignedIn))]
    #[Route(Method::Get, '/groddle/v1/machine-rooms/{room:h\d{3,5}}/machines', policy: new Policy(Access::SignedIn))]
    public function room(Request $request, string $room): Response
    {
        $place = 'mr:' . $room;
        if (!self::isAnyRoom($place)) {
            throw new RestError('groddle_machines_room', 'No such room.', 404);
        }
        $me = $this->minn->reader->userId;
        if (self::isHallRoom($place) && !$this->canAccessHallRoom($place, $me)) {
            throw new RestError('groddle_machines_hall_denied', self::TEXT_HALL_DENIED, 403);
        }
        $db = $this->minn->db;
        $rules = self::rules();
        $out = Ledger::atomically($db, function () use ($db, $rules, $place): array {
            $now = self::nowMs();
            $t = $db->table(self::TABLE);
            $this->ensureFixedRoom($place, $rules);
            $rows = [];
            $fixed = [];
            foreach ($db->rows("SELECT * FROM {$t} WHERE place = ? AND status IN ('placed', ?) ORDER BY created_at, id FOR UPDATE", [$place, self::STATUS_FIXED]) as $r) {
                $row = self::rowOf($r);
                // A room pays no pool: settle only finishes jobs and lets old output go.
                [$next] = self::settle($rules, $row, $row['owner'], $now);
                if ($next !== $row) {
                    $db->execute("UPDATE {$t} SET fuel = ?, job = ?, contents = ?, updated_at = ? WHERE id = ?",
                        [$next['fuel'], $next['job'] === null ? null : json_encode($next['job'], JSON_UNESCAPED_SLASHES), self::contentsJson($next['contents']), gmdate('Y-m-d H:i:s'), $next['id']]);
                }
                if (self::isFixed($next)) {
                    $fixed[] = $next;
                } else {
                    $rows[] = $next;
                }
            }
            return ['now' => $now, 'rows' => $rows, 'fixed' => $fixed];
        });
        $ownerIds = array_values(array_unique(array_filter(array_map(static fn (array $r): int => $r['owner'], $out['rows']), static fn (int $id): bool => $id > 0)));
        $names = $ownerIds !== [] ? (new Characters($db))->namesOf($ownerIds) : [];
        $machines = array_map(static fn (array $r): array => self::view($r) + ['ownerName' => $names[$r['owner']] ?? ''], $out['rows']);
        $fixed = array_map(self::view(...), $out['fixed']);
        return Response::json(['now' => $out['now'], 'room' => $room, 'machines' => $machines, 'fixed' => $fixed]);
    }

    /** #1507: auto-provision a Community Machine Room's built-in fixed machines (idempotent, race-safe). */
    private function ensureFixedRoom(string $place, array $rules): void
    {
        $defs = self::fixedRoomDefs($place);
        if ($defs === []) {
            return;
        }
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $fresh = (int) $rules['fresh'];
        $stamp = gmdate('Y-m-d H:i:s');
        foreach ($defs as $def) {
            $db->execute(
                "INSERT IGNORE INTO {$t} (id, owner_id, class_tsid, place, rx, fuel, music, job, contents, status, step, loose, unbacked, created_at, updated_at) VALUES (?, 0, ?, ?, ?, ?, 1, NULL, '{}', ?, 4, 0, NULL, ?, ?)",
                [$def['id'], $def['class'], $place, $def['rx'], $fresh, self::STATUS_FIXED, $stamp, $stamp]
            );
        }
    }

    /** #1507: a Group Hall machine room is open to the owning group's members, or to anyone during Open House. */
    private function canAccessHallRoom(string $place, int $userId): bool
    {
        $job = self::hallRoomJob($place);
        if ($job === '') {
            return true;
        }
        $db = $this->minn->db;
        $gid = (int) ($db->value(
            'SELECT group_id FROM ' . $db->table(LedgerHall::TABLE) . " WHERE job_id = ? AND status = 'built' AND orphan_at IS NULL ORDER BY built_at DESC, claim_id DESC LIMIT 1",
            [$job]
        ) ?? 0);
        if ($gid <= 0) {
            return false;
        }
        if (Groups::memberOf($db, $gid, $userId) !== null) {
            return true;
        }
        $openUntil = $db->value('SELECT open_until FROM ' . $db->table(HallSocial::TABLE) . ' WHERE group_id = ?', [$gid]);
        if (is_string($openUntil) && $openUntil !== '') {
            $ts = strtotime($openUntil . ' UTC');
            if ($ts !== false && $ts > time()) {
                return true;
            }
        }
        return false;
    }

    // —— The rules (pure; tests: php -r) ——

    /** @return array<string, mixed> data/home-machines.json */
    public static function rules(): array
    {
        static $rules = null;
        return $rules ??= json_decode((string) file_get_contents(dirname(__DIR__) . '/data/home-machines.json'), true);
    }

    public static function opId(mixed $op): bool
    {
        return is_string($op) && preg_match('/^hm-[0-9a-f]{16}$/', $op) === 1;
    }

    /** #1507: a built-in Community Machine Room machine id ('rm-<localId>'). */
    public static function fixedId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^rm-[A-Za-z0-9_-]{1,32}$/', $id) === 1;
    }

    /** #1507: whether a machine row is a fixed built-in Community Machine Room machine. */
    public static function isFixed(array $row): bool
    {
        return ($row['status'] ?? '') === self::STATUS_FIXED
            || ((int) ($row['owner'] ?? -1) === 0 && self::fixedId($row['id'] ?? ''));
    }

    /**
     * #1507: deterministic fixed built-in machines for all 13 Community Machine Rooms (3 public + 10 Group Halls),
     * matching the game's js/machine-rooms.js MACHINE_ROOM_LAYOUTS and hallRoomLayout().
     * An id keeps its class for good: its row is made once (ensureFixedRoom) and holds the tank and the job.
     *
     * @return list<array{id: string, class: string, rx: int}>
     */
    public static function fixedRoomDefs(string $place): array
    {
        if ($place === 'mr:meadow') {
            return [
                ['id' => 'rm-IA56S8OHNQ52CNI', 'class' => 'blockmaker', 'rx' => -494],
                ['id' => 'rm-IA5RL1JTRQS2J4J', 'class' => 'woodworker', 'rx' => -247],
                ['id' => 'rm-IA5A0MC9AHV27GT', 'class' => 'metalmaker', 'rx' => -39],
                ['id' => 'rm-IDOOVGC4SRJ2PBN', 'class' => 'fuelmaker', 'rx' => 169],
                ['id' => 'rm-IDOM9CJS0UJ2SQ6', 'class' => 'blockmaker', 'rx' => 496],
            ];
        }
        if ($place === 'mr:besara') {
            return [
                ['id' => 'rm-IHV17TANAHV25N4', 'class' => 'fuelmaker', 'rx' => -490],
                ['id' => 'rm-IA9LA103LQA2J8U', 'class' => 'blockmaker', 'rx' => -249],
                ['id' => 'rm-IHV13PMKAHV2IEG', 'class' => 'woodworker', 'rx' => -29],
                ['id' => 'rm-IHV10AAIAHV2S0H', 'class' => 'metalmaker', 'rx' => 194],
            ];
        }
        if ($place === 'mr:forest') {
            return [
                ['id' => 'rm-forest-0', 'class' => 'fuelmaker', 'rx' => -486],
                ['id' => 'rm-forest-3', 'class' => 'metalmaker', 'rx' => -247],
                ['id' => 'rm-forest-1', 'class' => 'blockmaker', 'rx' => -29],
                ['id' => 'rm-forest-4', 'class' => 'woodworker', 'rx' => 185],
                ['id' => 'rm-forest-2', 'class' => 'fuelmaker', 'rx' => 496],
            ];
        }
        $job = self::hallRoomJob($place);
        if ($job !== '') {
            return [
                ['id' => "rm-hall{$job}-0", 'class' => 'blockmaker', 'rx' => -494],
                ['id' => "rm-hall{$job}-3", 'class' => 'woodworker', 'rx' => -247],
                ['id' => "rm-hall{$job}-4", 'class' => 'metalmaker', 'rx' => -39],
                ['id' => "rm-hall{$job}-2", 'class' => 'fuelmaker', 'rx' => 169],
                ['id' => "rm-hall{$job}-1", 'class' => 'blockmaker', 'rx' => 496],
            ];
        }
        return [];
    }

    public static function label(array $rules, string $class): string
    {
        return (string) ($rules['machines'][$class]['label'] ?? ($class === ($rules['stand']['class'] ?? self::STAND) ? ($rules['stand']['label'] ?? 'Machine Stand') : $class));
    }

    /**
     * #781 (reopened): how a placed row starts. A machine (no ledger class: it leaves the pack by the save's
     * placed list) keeps its tank; the folded Machine Stand out of the pack (machine_stand.js place 507-650,
     * takeable_drop after canDrop 770-794) stands folded (step 0, no tank), is taken from the owner's ledger
     * (spend, the op its trade id: a retried place takes it once), and goes down only in the owner's own home
     * (its Assemble and Pick up are refused in a machine room, which is no POL), by someone with Engineering
     * (place conditions 563-566). Its row is the owner's like any machine's: only the owner or a key-holder
     * stands it up or picks it up (apart, build: $mayTake), never a floor stack anyone takes.
     *
     * @return array{step: int, fuel: int, spend: array<string, int>}|array{why: string}
     */
    public static function placeStart(array $rules, mixed $class, string $place, mixed $fuel, bool $engineering): array
    {
        if ($class === self::STAND) {
            if (self::isRoom($place)) {
                return ['why' => 'room'];
            }
            return $engineering ? ['step' => 0, 'fuel' => 0, 'spend' => [self::STAND => 1]] : ['why' => 'engineering'];
        }
        return ['step' => 4, 'fuel' => max(0, min((int) $rules['maxFuel'], is_int($fuel) ? $fuel : (int) $rules['fresh'])), 'spend' => []];
    }

    public static function placeId(mixed $place): bool
    {
        return (is_string($place) && preg_match('/^(street|house|house:[12]|tower:[0-8]|mr:(meadow|besara|forest))$/', $place) === 1)
            || self::isHallRoom($place) || self::homeRoom($place) !== null;
    }

    /** I1277: which of the owner's other homes a place names ("apartment", "treehouse:1", "lot:1"), or null: the house, the Tower, an Alakol estate and anything else. @return array{kind: string, room: int}|null */
    public static function homeRoom(mixed $place): ?array
    {
        $home = HomeKinds::read($place);
        return $home !== null && isset(self::HOME_ROOMS[$home['kind']]) ? $home : null;
    }

    /** A place as the table keeps it: "treehouse:12" is "tree:12"; the others as they are. */
    public static function placeKept(string $place): string
    {
        $home = self::homeRoom($place);
        return $home === null ? $place : self::HOME_ROOMS[$home['kind']] . ($home['room'] > 0 ? ':' . $home['room'] : '');
    }

    /** placeKept read back. */
    public static function placeNamed(string $kept): string
    {
        [$at, $room] = explode(':', $kept, 2) + [1 => '0'];
        $kind = array_search($at, self::HOME_ROOMS, true);
        $place = is_string($kind) && ctype_digit($room) ? HomeKinds::placeOf($kind, (int) $room) : '';
        return $place !== '' ? $place : $kept;
    }

    /** A public Community Machine Room's place ("mr:meadow", "mr:besara", "mr:forest"). */
    public static function isRoom(mixed $place): bool
    {
        return is_string($place) && preg_match('/^mr:(meadow|besara|forest)$/', $place) === 1;
    }

    /** #1507: a Group Hall Community Machine Room's place ("mr:h689".."mr:h698"). */
    public static function isHallRoom(mixed $place): bool
    {
        return is_string($place) && str_starts_with($place, 'mr:h') && in_array(substr($place, 4), self::HALL_JOBS, true);
    }

    /** #1507: the hall job id for a Group Hall machine room place, or ''. */
    public static function hallRoomJob(mixed $place): string
    {
        return self::isHallRoom($place) ? substr((string) $place, 4) : '';
    }

    /** #1507: any of the 13 Community Machine Rooms (3 public + 10 Group Hall rooms). */
    public static function isAnyRoom(mixed $place): bool
    {
        return self::isRoom($place) || self::isHallRoom($place);
    }

    /** A machine room's ends in room x (data machineRooms: the rooms' bounds, -700..700). @return array{0: int, 1: int}|false */
    public static function roomSpan(array $rules, string $place): array|false
    {
        $room = $rules['machineRooms'][substr($place, 3)] ?? null;
        return is_array($room) ? [(int) $room['l'], (int) $room['r']] : false;
    }

    /** The room's own machines' x (they count for canDrop's 200 px as any machine does). @return list<int> */
    public static function roomFixed(array $rules, string $place): array
    {
        return array_map('intval', $rules['machineRooms'][substr($place, 3)]['fixed'] ?? []);
    }

    /** The house's wall segments in a stored save (home-decor normalizeHomeDecorState: 6 to 20, 7 when unset). */
    public static function houseSegments(array $rules, ?object $state): int
    {
        return self::segmentsOf($rules, $state?->systems?->features?->homes?->decor ?? null);
    }

    /** The same of any home's decor (I1277: an extra Quarter house's grows as the house does). */
    public static function segmentsOf(array $rules, mixed $decor): int
    {
        $room = $rules['rooms'];
        $n = is_object($decor) && is_numeric($decor->wallSegments ?? null) ? (int) floor((float) $decor->wallSegments) : (int) $room['startSegments'];
        return max((int) $room['minSegments'], min((int) $room['maxSegments'], $n));
    }

    /**
     * #774: the back yard's width in a stored save (homes.backYard yardLeft expansions on top of the
     * start, held to the most: the game's home-cultivation yardSegments and normalizeCultivationState).
     */
    public static function yardWidth(array $rules, ?object $state): int
    {
        return self::yardOf($rules, $state?->systems?->features?->homes?->backYard ?? null);
    }

    /** The same of any back yard's saved state. */
    public static function yardOf(array $rules, mixed $yard): int
    {
        $room = $rules['rooms'];
        $grown = is_object($yard) ? ($yard->yardLeft ?? null) : null;
        $n = is_int($grown) || is_float($grown) ? (int) floor((float) $grown) : 0;
        $start = (int) $room['yardStart'];
        return ($start + max(0, min((int) $room['yardMax'] - $start, $n))) * (int) $room['segmentW'];
    }

    /** The house's upper floors in a stored save (homes-feature floors.upper, home-floors.js: 0 to 2). */
    public static function upperFloors(?object $state): int
    {
        $upper = $state?->systems?->features?->homes?->floors?->upper ?? null;
        return is_array($upper) ? min(2, count($upper)) : 0;
    }

    /**
     * Where a machine may go in a place: null on the home street (the game
     * checks its ends from the street's layout), [lo, hi] in room x for a
     * floor of the house or a Tower floor (the inner walls), or false when there
     * is no such room (no Tower, or a floor the house or Tower does not have). I1277:
     * an apartment's and a treehouse's floor, and an extra Quarter house as the ground floor.
     * #774 (Austin 2026-11-28: "allow machines in the back yard, as Glitch"):
     * the ground floor runs on into its back yard, as Glitch's house-right
     * location began at minus the yard's width (locations/inc_homes.js
     * homes_rebuild_rooms 521-526): [yard's far end, right wall, parts], the
     * parts the yard (to the way into the house, rooms yardWayIn) and the room,
     * each kept 70 px from its own ends (the game's js/home-machines.js roomSpan).
     *
     * @return array{0: int, 1: int, 2?: list<array{0: int, 1: int}>}|false|null
     */
    public static function span(array $rules, string $place, ?object $state): array|false|null
    {
        $room = $rules['rooms'];
        if ($place === self::PLACE_STREET) {
            return null;
        }
        if ($place === self::PLACE_HOUSE || str_starts_with($place, self::PLACE_HOUSE . ':')) {
            // G1249: an upper floor the house has (homes-feature floors.upper; every floor as wide as the ground floor).
            $floor = $place === self::PLACE_HOUSE ? 0 : (int) substr($place, strlen(self::PLACE_HOUSE) + 1);
            if ($floor > self::upperFloors($state)) {
                return false;
            }
            $w = self::houseSegments($rules, $state) * (int) $room['segmentW'];
            if ($floor === 0) {
                $yard = -self::yardWidth($rules, $state);
                return [$yard, $w - (int) $room['endCap'], [[$yard, (int) $room['yardWayIn']], [(int) $room['endCap'], $w - (int) $room['endCap']]]];
            }
            return [(int) $room['endCap'], $w - (int) $room['endCap']];
        }
        $home = self::homeRoom($place);
        if ($home !== null) {
            // I1277: an apartment and a treehouse are as big as their art (data rooms); an extra Quarter house grows, its back yard too.
            if ($home['kind'] !== HomeKinds::LOT) {
                return is_array($room[$home['kind']] ?? null) ? [(int) $room[$home['kind']][0], (int) $room[$home['kind']][1]] : false;
            }
            $homes = $state?->systems?->features?->homes ?? null;
            $saved = HomeKinds::savedRoom(is_object($homes) ? $homes : null, $home['kind'], $home['room']);
            $yard = -self::yardOf($rules, $saved?->yard ?? null);
            $hi = self::segmentsOf($rules, $saved) * (int) $room['segmentW'] - (int) $room['endCap'];
            return [$yard, $hi, [[$yard, (int) $room['yardWayIn']], [(int) $room['endCap'], $hi]]];
        }
        $tower = $state?->systems?->features?->{'home-tower'} ?? null;
        $floor = (int) substr($place, 6);
        if (!is_object($tower) || ($tower->built ?? false) !== true || $floor >= (int) ($tower->floors ?? 0)) {
            return false;
        }
        return [(int) $room['towerLeft'], (int) $room['towerRight']];
    }

    /**
     * Where the player stands, as the realtime server sends it ({"rx", "dy"}: in the place's x, and above or
     * below its walk line): null when not sent, false when not one.
     *
     * @return array{rx: int, dy: int}|false|null
     */
    public static function fromOf(mixed $from): array|false|null
    {
        if ($from === null) {
            return null;
        }
        if (!is_array($from) || !is_int($from['rx'] ?? null) || !is_int($from['dy'] ?? null) || abs($from['rx']) > 2000000 || abs($from['dy']) > 2000000) {
            return false;
        }
        return ['rx' => $from['rx'], 'dy' => $from['dy']];
    }

    /**
     * machine_stand.js canDrop and ours: why a machine may not stand at rx (in the place's span, when it has one), or null.
     * $fixed: x of machines nobody placed (a machine room's own), as near as any other.
     * G1303 (#669): the 200 px is from the player, $from ({rx, dy}, fromOf), as canDrop's pc.findCloseStack measured
     * it (players/player.js 1152-1186, Euclidean from this.x / this.y); without it the player stands where it goes.
     * The ends are checked where the machine goes (the game's js/home-machines.js placeCheck, the same cases:
     * the game's tests/fixtures/machine-place-vectors.json).
     *
     * @param list<int> $fixed
     * @param array{rx: int, dy: int}|null $from
     */
    public static function placeWhy(array $rules, array $placed, mixed $class, mixed $rx, ?array $span = null, array $fixed = [], ?array $from = null): ?string
    {
        // #781 (reopened): the four machines, and the folded Machine Stand (data/home-machines.json stand).
        if (!is_string($class) || (!isset($rules['machines'][$class]) && $class !== ($rules['stand']['class'] ?? null))) {
            return 'class';
        }
        if (count($placed) >= (int) $rules['max']) {
            return 'many';
        }
        if (!is_int($rx) || abs($rx) > self::RX_MAX) {
            return 'here';
        }
        if ($span !== null) {
            $edge = (int) $rules['edge'];
            if ($rx <= $span[0] + $edge || $rx >= $span[1] - $edge) {
                return 'edge';
            }
            // #774: between the back yard and the room, the way in (each part keeps 70 px from its ends).
            $in = false;
            foreach ($span[2] ?? [[$span[0], $span[1]]] as [$lo, $hi]) {
                $in = $in || ($rx > $lo + $edge && $rx < $hi - $edge);
            }
            if (!$in) {
                return 'door';
            }
        }
        $px = $from['rx'] ?? $rx;
        $dy = $from['dy'] ?? 0;
        $xs = array_merge(array_map(static fn (array $r): int => (int) $r['rx'], $placed), array_map('intval', $fixed));
        foreach ($xs as $x) {
            if (hypot($x - $px, $dy) < (int) $rules['spacing']) {
                return 'near';
            }
        }
        return null;
    }

    /**
     * #730: why a slide may not end at rx, or null. Only a floor of the house or the Tower slides (a span:
     * Glitch's can_decorate, WorldModel.as 59, location.js 2699-2706), and the machine stays between the
     * inner walls (HandOfDecorator.as checkXIsInBounds). No 200 px and no 70 px edge: those were canDrop's,
     * for a stand out of the pack (machine_stand.js 770-794); the game's js/home-machines.js moveCheck.
     *
     * @param array{0: int, 1: int}|false|null $span
     */
    public static function moveWhy(array|false|null $span, mixed $rx): ?string
    {
        if (!is_array($span) || !is_int($rx)) {
            return 'here';
        }
        // #774: on the ground floor within the back yard or the room, never on the way in between.
        foreach ($span[2] ?? [[$span[0], $span[1]]] as [$lo, $hi]) {
            if ($rx >= $lo && $rx <= $hi) {
                return null;
            }
        }
        return 'here';
    }

    /** How many Fuel Cells go in (refuel 457-470: only while 50 or more fit). */
    public static function refuelFit(array $rules, int $fuel, int $want): int
    {
        return max(0, min($want, intdiv((int) $rules['maxFuel'] - $fuel, (int) $rules['perCell'])));
    }

    /** Why the actor may not pick it up (disassemble 296-349), or null. */
    public static function takeWhy(array $row, int $actor, bool $mayTake, bool $engineering, bool $force, int $nowMs): ?string
    {
        if (!$mayTake) {
            return 'denied';
        }
        if (!$engineering) {
            return 'engineering';
        }
        if (is_array($row['job']) && $nowMs < (int) $row['job']['ready']) {
            return 'running';
        }
        if (isset($row['contents'][(string) $actor])) {
            return 'waiting';
        }
        foreach ($row['contents'] as $user => $c) {
            if ((string) $user !== (string) $actor && !$force) {
                return 'others';
            }
        }
        return null;
    }

    /**
     * Starting a job (verbs.use, making_check_allowed, making_make_known):
     * ['job' => …, 'held' => [class => n]] or ['why' => …, 'text' => …].
     *
     * @param list<string> $skills the maker's learned skills
     * @param list<string> $upgrades the maker's cards
     * @return array<string, mixed>
     */
    public static function start(array $rules, array $row, int $actor, string $key, int $qty, array $skills, array $upgrades, int $nowMs): array
    {
        $m = $rules['machines'][$row['class']] ?? null;
        $label = self::label($rules, $row['class']);
        if (is_array($row['job']) && $nowMs < (int) $row['job']['ready']) {
            $left = self::secondsToString((int) round(((int) $row['job']['ready'] - $nowMs) / 1000));
            return ['why' => 'busy', 'text' => sprintf((string) $row['job']['user'] === (string) $actor ? self::TEXT_RUNNING : self::TEXT_OTHER, $left)];
        }
        if (isset($row['contents'][(string) $actor])) {
            return ['why' => 'waiting', 'text' => self::TEXT_WAITING];
        }
        $r = is_array($m) ? ($m['recipes'][$key] ?? null) : null;
        if (!is_array($r)) {
            return ['why' => 'recipe', 'text' => self::TEXT_RECIPE];
        }
        if (!in_array((string) $m['skill'], $skills, true)) {
            return ['why' => 'skill', 'text' => sprintf(self::TEXT_SKILL, self::skillName((string) $m['skill']))];
        }
        if ($qty < 1 || $qty > self::jobLimit($rules, (int) $r['limit'], $upgrades)) {
            return ['why' => 'qty', 'text' => self::TEXT_QTY];
        }
        $need = self::jobFuel($rules, $row['class'], (int) $r['fuel'], $qty, $upgrades);
        if ($row['fuel'] < max(1, $need)) {
            return ['why' => 'fuel', 'text' => sprintf(self::TEXT_FUEL, $label)];
        }
        $held = [];
        foreach ($r['in'] as $c => $n) {
            $held[(string) $c] = (int) $n * $qty;
        }
        $ms = $qty * (int) $r['waitMs'] + (int) $rules['extraMs'];
        return [
            'held' => $held,
            'job' => ['user' => $actor, 'key' => $key, 'id' => (string) $r['id'], 'name' => (string) $r['name'], 'qty' => $qty, 'need' => $need, 'at' => $nowMs, 'ready' => $nowMs + $ms],
        ];
    }

    /** inc_making.js 760-777: per-unit fuel times the count, less the Blockmaker cards' share of the whole. */
    public static function jobFuel(array $rules, string $class, int $perUnit, int $qty, array $upgrades): int
    {
        $uses = $perUnit * $qty;
        if ($class === 'blockmaker') {
            foreach ($rules['saveFuel'] as $card => $share) {
                if (in_array($card, $upgrades, true)) {
                    $uses -= (int) round($uses * (float) $share);
                    break;
                }
            }
        }
        return $uses;
    }

    /** main.js 795-799 with the Mad Machinist cards. */
    public static function jobLimit(array $rules, int $limit, array $upgrades): int
    {
        foreach ($rules['taskCards'] as $card => $m) {
            if (in_array($card, $upgrades, true)) {
                return (int) round(max(1, $limit) * (float) $m);
            }
        }
        return max(1, $limit);
    }

    /**
     * A job whose time is up is done (finishMakingKnown): the tank pays its
     * fuel, the outputs wait for the maker, and a maker who is not the owner
     * pays the owner's pool. Expired output goes (expireOldContents).
     * Returns [row, paid] (paid: null or ['user' => id, 'amount' => 7, 'day' => d]).
     *
     * @return array{0: array, 1: ?array}
     */
    public static function settle(array $rules, array $row, int $owner, int $nowMs): array
    {
        $paid = null;
        $job = $row['job'];
        if (is_array($job) && $nowMs >= (int) $job['ready']) {
            $r = $rules['machines'][$row['class']]['recipes'][(string) $job['key']] ?? null;
            $row['fuel'] = max(0, $row['fuel'] - (int) $job['need']);
            $user = (string) $job['user'];
            $items = $row['contents'][$user]['items'] ?? [];
            foreach (is_array($r) ? $r['out'] : [] as $c => $n) {
                $items[(string) $c] = ($items[(string) $c] ?? 0) + (int) $n * (int) $job['qty'];
            }
            if ($items !== []) {
                $row['contents'][$user] = ['items' => $items, 'at' => (int) $job['ready']];
            }
            // Only the home street pays (inc_cultivation.js:170 is_public; inc_houses.js 1706-1709 reads the street's alone).
            if ((int) $job['user'] !== $owner && ($row['place'] ?? self::PLACE_STREET) === self::PLACE_STREET) {
                $paid = ['user' => (int) $job['user'], 'amount' => (int) $rules['pool'], 'day' => HomePool::dayOf((int) $job['ready']), 'id' => $row['id']];
            }
            $row['job'] = null;
        }
        // expireOldContents 1146-1158: only a POL's owner keeps theirs; a machine room is no POL.
        $keepOwner = !self::isAnyRoom($row['place'] ?? self::PLACE_STREET) && !self::isFixed($row);
        foreach ($row['contents'] as $user => $c) {
            $diff = $nowMs - (int) $c['at'];
            if ((!$keepOwner || (string) $user !== (string) $owner) && $diff >= 0 && (int) round($diff / (int) $rules['dayMs']) > (int) $rules['storeDays']) {
                unset($row['contents'][$user]);
            }
        }
        return [$row, $paid];
    }

    /**
     * #781 (Austin 2026-11-28: placed machines are taken apart where they stand, "as Glitch did"; the
     * game's js/home-machines.js APART and apartAct, the same rules): disassemble loosens the top part
     * (fuelmaker.js disassemble 296-349, onDisassemblePart 814-841; what is in it is gone), pickup takes
     * a loose part to the actor's ledger (pick up 351-420, onUninstallPart 894-933), and the last part
     * off leaves the Machine Stand standing, assembled (replaceWith('machine_stand')); fully_disassemble
     * (46-105, Master Exploder) takes every part off at once; the standing stand is disassembled (folded,
     * machine_stand.js 425-505, onDisassembleStand 916-921) and then picked up (114-134, canPickup
     * 836-848). Only the owner or a key-holder, never in a machine room (isInCraftingAltar 64, 310),
     * with Engineering, never while it runs, never with one's own output in it, others' only with a yes.
     * The parts come as a credit from nobody (the op its trade id), so a retried act gives them once.
     * Energy is the actor's game's, as for every act here.
     *
     * @return array<string, mixed>
     */
    private function apart(string $op, int $owner, int $actor, string $verb, array $b, bool $mayTake, array $rows, array $rules, int $now, callable $answer, callable $refuse): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $trades = $db->table(Ledger::TRADES);
        $had = $db->row("SELECT status, b_gave FROM {$trades} WHERE trade_id = ? FOR UPDATE", [$op]);
        if ($had !== null) {
            $id = (string) $b['id'];
            $row = $rows[$id] ?? null;
            return $answer('settled', ['machine' => $row !== null && $row['status'] === 'placed' ? self::view($row) : null, 'receipt' => ['op' => $op, 'got' => json_decode((string) $had['b_gave'], true)]] + ($row === null || $row['status'] !== 'placed' ? ['gone' => $id] : []));
        }
        $id = (string) $b['id'];
        $row = $rows[$id] ?? null;
        if ($row === null || $row['status'] !== 'placed' || $row['place'] !== $b['place']) {
            return $refuse('gone', self::TEXT_GONE);
        }
        $label = $row['class'] === self::STAND ? 'Machine Stand' : self::label($rules, $row['class']);
        if (self::isRoom($row['place'])) {
            return $refuse('room', self::TEXT_BLOCKED, $row);
        }
        if (!$mayTake) {
            return $refuse('denied', sprintf(self::TEXT_DENIED_APART, $label), $row);
        }
        $actorState = Neighbours::state($db, $actor);
        if (!in_array(self::ENGINEERING, HomeYard::learned($actorState), true)) {
            return $refuse('engineering', self::TEXT_ENGINEERING, $row);
        }
        if (is_array($row['job']) && $now < (int) $row['job']['ready']) {
            return $refuse('running', (string) ($row['job']['user'] ?? 0) === (string) $actor ? self::TEXT_IN_USE : self::TEXT_SOMEONE, $row);
        }
        if ($verb !== 'pickup' && self::assembled($row)) {
            if (isset($row['contents'][(string) $actor])) {
                return $refuse('waiting', self::TEXT_WAITING, $row);
            }
            if ($row['contents'] !== [] && ($b['force'] ?? false) !== true) {
                return $refuse('others', self::TEXT_OTHERS_APART, $row);
            }
        }
        if ($verb === 'disassemble_full' && !in_array(self::EXPLODER, HomeYard::upgrades($actorState), true)) {
            return $refuse('card', self::TEXT_EXPLODER, $row);
        }
        $step = self::apartStep($rules, $row, $verb, $actor);
        if ($step === null) {
            return $refuse('state', self::TEXT_GONE, $row);
        }
        [$next, $items] = $step;
        // R70: a part the machine was set down without (nothing recorded it) comes off for nothing.
        [$items, $left] = self::backedPart($items, $row['unbacked'] ?? []);
        if ($next !== null) {
            $next['unbacked'] = $left;
        }
        $stamp = gmdate('Y-m-d H:i:s');
        if ($items !== []) {
            $this->credit(Ledger::fromSeams($this->minn), $op, $actor, $items);
        }
        if ($next === null) {
            $db->execute("DELETE FROM {$t} WHERE id = ?", [$id]);
            return $answer('settled', ['machine' => null, 'gone' => $id, 'receipt' => ['op' => $op, 'got' => self::goods($items)]]);
        }
        $this->store($id, $next, $stamp);
        return $answer('settled', ['machine' => self::view($next)] + ($items !== [] ? ['receipt' => ['op' => $op, 'got' => self::goods($items)]] : []));
    }

    /** A row's build state written back (apart and build). */
    private function store(string $id, array $next, string $stamp): void
    {
        $t = $this->minn->db->table(self::TABLE);
        $this->minn->db->execute("UPDATE {$t} SET class_tsid = ?, step = ?, loose = ?, fuel = ?, job = ?, contents = ?, assembler = ?, disassembler = ?, unbacked = ?, updated_at = ? WHERE id = ?",
            [$next['class'], $next['step'], $next['loose'] ? 1 : 0, $next['fuel'], $next['job'] === null ? null : json_encode($next['job'], JSON_UNESCAPED_SLASHES), self::contentsJson($next['contents']),
                ($next['assembler'] ?? null) ?: null, ($next['disassembler'] ?? null) ?: null, self::unbackedJson($next['unbacked'] ?? []), $stamp, $id]);
    }

    /**
     * Lane partsback (Austin 2026-11-28: "players can put parts back onto a placed machine stand in place";
     * the game's js/home-machines.js BUILD and buildAct, the same rules): stand_assemble stands a folded
     * stand up (machine_stand.js assemble 652-740), add puts a part on (the standing stand's add component
     * 31-111, any first part, the stand becoming that part's machine with a quarter tank; a machine's
     * place 107-200, only getNextPartClass), install fixes a loose part on (202-294; the fourth assembles
     * it), assemble_full builds the whole machine on the standing stand with Master Assembler (136-400).
     * A part is taken from the actor's ledger as a spend (the op its trade id, so a retried act takes it
     * once); a part out of order or for another machine is refused with the part's own words. Only the
     * owner or a key-holder, never in a machine room, with Engineering. Energy is the actor's game's.
     *
     * @return array<string, mixed>
     */
    private function build(string $op, int $owner, int $actor, string $verb, array $b, bool $mayTake, array $rows, array $rules, int $now, callable $answer, callable $refuse): array
    {
        $db = $this->minn->db;
        $id = (string) $b['id'];
        $row = $rows[$id] ?? null;
        $trades = $db->table(Ledger::TRADES);
        $had = $db->row("SELECT status, a_gave FROM {$trades} WHERE trade_id = ? FOR UPDATE", [$op]);
        if ($had !== null) {
            $view = $row !== null && $row['status'] === 'placed' ? self::view($row) : null;
            return $had['status'] === 'settled'
                ? $answer('settled', ['machine' => $view, 'receipt' => ['op' => $op, 'gave' => json_decode((string) $had['a_gave'], true)]])
                : $answer('refused', ['why' => 'short', 'text' => self::TEXT_SHORT, 'machine' => $view]);
        }
        if ($row === null || $row['status'] !== 'placed' || $row['place'] !== $b['place']) {
            return $refuse('gone', self::TEXT_GONE);
        }
        $label = $row['class'] === self::STAND ? 'Machine Stand' : self::label($rules, $row['class']);
        if (self::isRoom($row['place'])) {
            return $refuse('room', self::TEXT_BLOCKED, $row);
        }
        if (!$mayTake) {
            return $refuse('denied', sprintf(self::TEXT_DENIED_BUILD, $label), $row);
        }
        $actorState = Neighbours::state($db, $actor);
        if (!in_array(self::ENGINEERING, HomeYard::learned($actorState), true)) {
            return $refuse('engineering', self::TEXT_ENGINEERING, $row);
        }
        if ($verb === 'assemble_full' && !in_array(self::ASSEMBLER, HomeYard::upgrades($actorState), true)) {
            return $refuse('card', self::TEXT_ASSEMBLER, $row);
        }
        $step = self::buildStep($rules, $row, $verb, (string) ($b['class'] ?? ''), $actor);
        if (isset($step['why'])) {
            return $refuse($step['why'], $step['text'], $row);
        }
        $next = $step['row'];
        $spend = $step['spend'];
        if ($spend !== []) {
            $ledger = Ledger::fromSeams($this->minn);
            $state = $ledger->lock($actor, time());
            foreach ($spend as $c => $n) {
                if (($state['items'][$c] ?? 0) < $n) {
                    $db->execute("INSERT INTO {$trades} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'void', ?, 0, ?, '{\"items\":[],\"currants\":0}', NULL, ?)", [$op, $actor, self::goodsJson($spend), gmdate('Y-m-d H:i:s')]);
                    $ledger->log($actor, 'refuse', ['spend' => $op, 'why' => 'home_machine_part', 'short' => ['id' => $actor, 'c' => (string) $c]], time());
                    $waiting = $ledger->waitingFor($actor, ['items' => $spend, 'currants' => 0], 'use', time());
                    return $waiting === null ? $refuse('short', self::TEXT_SHORT, $row) : $answer('refused', $waiting + ['machine' => self::view($row)]);
                }
            }
            $this->spend($ledger, $op, $actor, $state, $spend, 'home_machine_part');
        }
        $this->store($id, $next, gmdate('Y-m-d H:i:s'));
        return $answer('settled', ['machine' => self::view($next)] + ($spend !== [] ? ['receipt' => ['op' => $op, 'gave' => self::goods($spend)]] : []));
    }

    /**
     * Lane partsback: one parts-back act on a row (the game's home-machines.js buildAct): ['row' => after,
     * 'spend' => items from the actor, 'counts' => this act assembled it and the actor is the stand's
     * assembler (machines_assembled, onAssembled 1279-1282)] or ['why' => 'order'|'fit'|'state', 'text'].
     * A machine's parts in the order they go on are data/home-machines.json parts after the stand.
     *
     * @return array<string, mixed>
     */
    public static function buildStep(array $rules, array $row, string $verb, string $part, int $actor): array
    {
        $no = static fn (string $why): array => ['why' => $why, 'text' => $why === 'state' ? self::TEXT_GONE : self::TEXT_NOT_NEEDED];
        $partsOf = static fn (string $m): array => array_values(array_filter(array_keys($rules['machines'][$m]['parts'] ?? []), static fn (string $c): bool => $c !== self::STAND));
        $firstFor = static function (string $cls) use ($rules, $partsOf): string {
            foreach (array_keys($rules['machines']) as $m) {
                if (($partsOf((string) $m)[0] ?? null) === $cls) {
                    return (string) $m;
                }
            }
            return '';
        };
        $isPart = static function (string $cls) use ($rules, $partsOf): bool {
            foreach (array_keys($rules['machines']) as $m) {
                if (in_array($cls, $partsOf((string) $m), true)) {
                    return true;
                }
            }
            return false;
        };
        $step = (int) ($row['step'] ?? ($row['class'] === self::STAND ? 1 : 4));
        $loose = (bool) ($row['loose'] ?? false);
        $assembler = (int) ($row['assembler'] ?? 0);
        $keep = $assembler === $actor ? $actor : null; // another's place or install drops it (fuelmaker.js 183-186, 270-273)
        $fresh = (int) $rules['fresh']; // machine_base onCreate 1295-1299: a quarter tank
        if ($verb === 'stand_assemble') {
            return $row['class'] === self::STAND && $step === 0 ? ['row' => ['step' => 1, 'assembler' => $actor] + $row, 'spend' => [], 'counts' => false] : $no('state');
        }
        if ($verb === 'assemble_full') {
            $parts = $partsOf($part);
            if ($row['class'] !== self::STAND || $step !== 1 || count($parts) !== 3) {
                return $no('state');
            }
            $spend = [];
            foreach ($parts as $p) {
                $spend[$p] = ($spend[$p] ?? 0) + 1;
            }
            return ['row' => ['class' => $part, 'step' => 4, 'loose' => false, 'fuel' => $fresh, 'job' => null, 'contents' => [], 'assembler' => $actor, 'disassembler' => null] + $row, 'spend' => $spend, 'counts' => true];
        }
        if ($verb === 'add') {
            if ($row['class'] === self::STAND) {
                if ($step !== 1) {
                    return $no('state');
                }
                $m = $firstFor($part);
                if ($m === '') {
                    return $no($isPart($part) ? 'order' : 'fit');
                }
                // applyPart copies the stand's assembler to the machine (machine_stand.js 829-831).
                return ['row' => ['class' => $m, 'step' => 2, 'loose' => true, 'fuel' => $fresh, 'job' => null, 'contents' => [], 'disassembler' => null] + $row, 'spend' => [$part => 1], 'counts' => false];
            }
            $parts = $partsOf((string) $row['class']);
            if (count($parts) !== 3 || $loose || $step < 2 || $step > 3) {
                return $no('state');
            }
            if ($part !== $parts[$step - 1]) {
                return $no(in_array($part, $parts, true) ? 'order' : 'fit');
            }
            return ['row' => ['step' => $step + 1, 'loose' => true, 'assembler' => $keep] + $row, 'spend' => [$part => 1], 'counts' => false];
        }
        if ($verb === 'install') {
            if ($row['class'] === self::STAND || !$loose || count($partsOf((string) $row['class'])) !== 3) {
                return $no('state');
            }
            return ['row' => ['loose' => false, 'assembler' => $keep] + $row, 'spend' => [], 'counts' => $step === 4 && $keep !== null];
        }
        return $no('state');
    }

    /** A machine whole and working (is_assembled): every part on, none loose. */
    public static function assembled(array $row): bool
    {
        return $row['class'] !== self::STAND && (int) ($row['step'] ?? 4) === 4 && !($row['loose'] ?? false);
    }

    /**
     * #781: one taking-apart act on a row (the game's home-machines.js apartAct): [the row after or null
     * (the folded stand picked up), the items to the actor], or null when the row is not in a state for it.
     * A machine's parts in the order they go on are data/home-machines.json parts after the stand.
     *
     * @return array{0: ?array, 1: array<string, int>}|null
     */
    public static function apartStep(array $rules, array $row, string $verb, int $actor = 0): ?array
    {
        $step = (int) ($row['step'] ?? 4);
        if ($row['class'] === self::STAND) {
            if ($verb === 'disassemble' && $step === 1) {
                return [['step' => 0, 'assembler' => null] + $row, []];
            }
            if ($verb === 'pickup' && $step === 0) {
                return [null, [self::STAND => 1]];
            }
            return null;
        }
        $parts = array_values(array_filter(array_keys($rules['machines'][$row['class']]['parts'] ?? []), static fn (string $c): bool => $c !== self::STAND));
        if (count($parts) !== 3 || $step < 2 || $step > 4) {
            return null;
        }
        $stand = ['class' => self::STAND, 'step' => 1, 'loose' => false, 'fuel' => 0, 'job' => null, 'contents' => [], 'assembler' => null, 'disassembler' => null] + $row;
        if ($verb === 'disassemble' && !($row['loose'] ?? false)) {
            // onDisassemble 1347-1352: fuel in it makes the actor its disassembler; none keeps the actor's, drops another's.
            $was = (int) ($row['disassembler'] ?? 0);
            $dis = (int) $row['fuel'] >= 1 || $was === $actor ? ($actor ?: null) : null;
            return [['loose' => true, 'job' => null, 'contents' => [], 'disassembler' => $dis] + $row, []];
        }
        if ($verb === 'pickup' && ($row['loose'] ?? false)) {
            $part = $parts[$step - 2];
            return [$step <= 2 ? $stand : ['step' => $step - 1, 'loose' => false] + $row, [$part => 1]];
        }
        if ($verb === 'disassemble_full' && self::assembled($row)) {
            $items = [];
            foreach ($parts as $p) {
                $items[$p] = ($items[$p] ?? 0) + 1;
            }
            return [$stand, $items];
        }
        return null;
    }

    /** What everyone sees of a machine: no ingredients, no one's output, only who has some waiting and what kind it is (I1658: its bubble), never how much. */
    public static function view(array $row): array
    {
        $waiting = [];
        foreach ($row['contents'] as $user => $c) {
            $cls = array_key_first((array) ($c['items'] ?? []));
            if ($cls !== null) {
                $waiting[(string) $user] = (string) $cls;
            }
        }
        $job = is_array($row['job']) ? ['user' => (int) $row['job']['user'], 'name' => (string) $row['job']['name'], 'qty' => (int) $row['job']['qty'], 'at' => (int) $row['job']['at'], 'ready' => (int) $row['job']['ready']] : null;
        return [
            'id' => $row['id'],
            'owner' => (int) ($row['owner'] ?? 0),
            'class' => $row['class'],
            'place' => $row['place'] ?? self::PLACE_STREET,
            'rx' => $row['rx'],
            'fuel' => $row['fuel'],
            'music' => $row['music'],
            'job' => $job,
            'waiting' => array_map('intval', array_keys($row['contents'])),
            // #781: how far it is built (4 assembled; the stand 1 standing, 0 folded) and a loose top part.
            'step' => (int) ($row['step'] ?? ($row['class'] === self::STAND ? 1 : 4)),
            'loose' => (bool) ($row['loose'] ?? false),
            // Lane partsback: who assembled the stand under it and who began taking it apart (the items' assembler, disassembler).
            'assembler' => isset($row['assembler']) && (int) $row['assembler'] > 0 ? (int) $row['assembler'] : null,
            'disassembler' => isset($row['disassembler']) && (int) $row['disassembler'] > 0 ? (int) $row['disassembler'] : null,
        ] + ($waiting === [] ? [] : ['waitingClass' => (object) $waiting]) + (self::isFixed($row) ? ['fixed' => true] : []);
    }

    /** A table row as the rules take it. */
    public static function rowOf(array $r): array
    {
        $job = json_decode((string) ($r['job'] ?? ''), true);
        $contents = json_decode((string) ($r['contents'] ?? ''), true);
        $clean = [];
        foreach (is_array($contents) ? $contents : [] as $user => $c) {
            $items = [];
            foreach (is_array($c['items'] ?? null) ? $c['items'] : [] as $cls => $n) {
                if ((int) $n > 0) {
                    $items[(string) $cls] = (int) $n;
                }
            }
            if ($items !== []) {
                $clean[(string) $user] = ['items' => $items, 'at' => (int) ($c['at'] ?? 0)];
            }
        }
        return [
            'id' => (string) $r['id'],
            'owner' => (int) $r['owner_id'],
            'class' => (string) $r['class_tsid'],
            'place' => self::placeId($place = self::placeNamed((string) ($r['place'] ?? ''))) ? $place : self::PLACE_STREET,
            'rx' => (int) $r['rx'],
            'fuel' => (int) $r['fuel'],
            'music' => (int) $r['music'] === 1,
            'job' => is_array($job) && isset($job['ready'], $job['user'], $job['key']) ? $job : null,
            'contents' => $clean,
            'status' => (string) $r['status'],
            'taken_op' => isset($r['taken_op']) ? (string) $r['taken_op'] : null,
            'taker' => isset($r['taker_id']) ? (int) $r['taker_id'] : null,
            'step' => isset($r['step']) ? (int) $r['step'] : ((string) $r['class_tsid'] === self::STAND ? 1 : 4),
            'loose' => isset($r['loose']) && (int) $r['loose'] === 1,
            'assembler' => isset($r['assembler']) ? (int) $r['assembler'] : null,
            'disassembler' => isset($r['disassembler']) ? (int) $r['disassembler'] : null,
            'unbacked' => self::unbackedOf($r['unbacked'] ?? null),
        ];
    }

    /** common.js secondsToString (machine-rooms.js). */
    public static function secondsToString(int $secs): string
    {
        $s = max(0, $secs);
        if ($s >= 60) {
            $mins = intdiv($s, 60);
            $rest = $s - $mins * 60;
            $mw = $mins === 1 ? 'minute' : 'minutes';
            $sw = $rest === 1 ? 'second' : 'seconds';
            return $rest ? "{$mins} {$mw} and {$rest} {$sw}" : "{$mins} {$mw}";
        }
        return $s . ' ' . ($s === 1 ? 'second' : 'seconds');
    }

    /** "fuelmaking_1" -> "Fuelmaking" (the game's skill names for the four). */
    public static function skillName(string $id): string
    {
        return match ($id) {
            'fuelmaking_1' => 'Fuelmaking',
            'blockmaking_1' => 'Blockmaking',
            'woodworking_1' => 'Woodworking',
            'metalwork_1' => 'Metalwork',
            default => ucfirst(str_replace('_', ' ', (string) preg_replace('/_\d+$/', '', $id))),
        };
    }

    /** systems.features['home-machines'][$list] of a stored save. @return list<string> */
    public static function sliceList(object|array|null $state, string $list): array
    {
        if (is_array($state)) {
            $slice = is_array($state['systems'] ?? null) && is_array($state['systems']['features'] ?? null)
                ? ($state['systems']['features'][self::SLICE] ?? null)
                : null;
            $ids = is_array($slice) && is_array($slice[$list] ?? null) ? $slice[$list] : [];
            return array_values(array_filter($ids, self::opId(...)));
        }
        $slice = $state?->systems?->features?->{self::SLICE} ?? null;
        $ids = is_object($slice) && is_array($slice->{$list} ?? null) ? $slice->{$list} : [];
        return array_values(array_filter($ids, self::opId(...)));
    }

    // —— Settling ——

    /** Every due job on the owner's machines, written back; the pool paid. @param array<string, array> $rows */
    private function settleAll(array $rules, int $owner, array &$rows, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $paid = [];
        foreach ($rows as $id => $row) {
            if ($row['status'] !== 'placed' && $row['status'] !== self::STATUS_FIXED) {
                continue;
            }
            [$next, $pay] = self::settle($rules, $row, $owner, $now);
            if ($next !== $row) {
                $db->execute("UPDATE {$t} SET fuel = ?, job = ?, contents = ?, updated_at = ? WHERE id = ?",
                    [$next['fuel'], $next['job'] === null ? null : json_encode($next['job'], JSON_UNESCAPED_SLASHES), self::contentsJson($next['contents']), gmdate('Y-m-d H:i:s'), $id]);
                $rows[$id] = $next;
            }
            if ($pay !== null) {
                HomePool::add($db, $owner, $pay['amount'], $pay['day']);
                $paid[] = $pay;
            }
        }
        return $paid;
    }

    // —— The ledger ——

    /** A spend: a settled trade with nobody (LedgerSpend's bookkeeping); the items leave the ledger now. */
    /**
     * R70: what an assembled machine set down is made of, recorded once, and the tank it brings. In
     * order: one this owner picked up whole and has not set down again (its row, with its tank); what
     * building one in the pack took (the ledger's bank of built things, LedgerMath::built); when the
     * stored save shows none of the class yet (built since the last write), its parts from the ledger
     * (a spend, the op its trade id). What none of them covers is set down all the same, as unbacked:
     * it comes off for nothing (apart). The tank is the recorded one (the row's, else a new machine's
     * quarter); a fuller tank from the pack is paid from the earning budget, else it stands at that.
     *
     * @return array{fuel: int, unbacked: array<string, int>}
     */
    private function backing(string $op, int $owner, string $class, mixed $claim, array $rules): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $ledger = Ledger::fromSeams($this->minn);
        $now = time();
        $state = $ledger->lock($owner, $now);
        $max = (int) $rules['maxFuel'];
        $recorded = (int) $rules['fresh'];
        $claim = is_int($claim) ? max(0, min($max, $claim)) : $recorded;
        $need = LedgerMath::machineParts($class);
        $unbacked = [];
        $taken = $db->row("SELECT id, fuel, unbacked FROM {$t} WHERE taker_id = ? AND status = 'taken' AND class_tsid = ? ORDER BY updated_at, id LIMIT 1 FOR UPDATE", [$owner, $class]);
        if ($taken !== null) {
            $db->execute("DELETE FROM {$t} WHERE id = ?", [(string) $taken['id']]);
            $recorded = max(0, min($max, (int) $taken['fuel']));
            $unbacked = self::unbackedOf($taken['unbacked'] ?? null);
        } else {
            $c = $db->table(Ledger::CREDITED);
            $left = [];
            $bank = [];
            foreach ($need as $part => $n) {
                $bank[$part] = (int) ($db->value("SELECT n FROM {$c} WHERE user_id = ? AND kind = ? AND ref = ? FOR UPDATE", [$owner, LedgerMath::BUILT, 'm:' . $class . '|' . $part]) ?? 0);
            }
            $whole = $need !== [] && array_filter($need, static fn (int $n, string $part): bool => $bank[$part] < $n, ARRAY_FILTER_USE_BOTH) === [];
            $storedEntries = self::storedEntries($db, $owner);
            $held = LedgerMath::heldMachines($storedEntries)[$class] ?? 0;
            if (!$whole && $held > 0 && $this->legacyOnce($owner, $class, $now)) {
                // Picked up before R70 and counted then: set down whole, it comes apart as before, once.
                $need = [];
            }
            foreach ($need as $part => $n) {
                $ref = 'm:' . $class . '|' . $part;
                $have = $bank[$part];
                $use = min($n, $have);
                if ($use > 0) {
                    $db->execute("UPDATE {$c} SET n = ?, at = ? WHERE user_id = ? AND kind = ? AND ref = ?", [$have - $use, gmdate('Y-m-d H:i:s', $now), $owner, LedgerMath::BUILT, $ref]);
                }
                if ($n > $use) {
                    $left[$part] = $n - $use;
                }
            }
            // #1408: draw remaining parts from the ledger if the ledger holds them and either:
            //  - the stored save holds none of this class (built since the last write),
            //  - at least as many of this class are already placed (all stored copies accounted for), or
            //  - the stored save itself held those parts (so a player holding another copy in pack/storage
            //    who assembled a new one since the last save isn't falsely marked unbacked, while unapplied
            //    disassembly credits cannot back extra uncounted legacy copies).
            $fromLedger = $left !== [];
            foreach ($left as $part => $n) {
                if (($state['items'][$part] ?? 0) < $n) {
                    $fromLedger = false;
                    break;
                }
            }
            if ($fromLedger && $held > 0) {
                $placedSame = (int) $db->value("SELECT COUNT(*) FROM {$t} WHERE owner_id = ? AND status = 'placed' AND class_tsid = ?", [$owner, $class]);
                if ($placedSame < $held) {
                    $storedItems = LedgerMath::holdings($storedEntries, Economy::shared())['items'];
                    foreach ($left as $part => $n) {
                        if (($storedItems[$part] ?? 0) < $n) {
                            $fromLedger = false;
                            break;
                        }
                    }
                }
            }
            if ($fromLedger) {
                $this->spend($ledger, $op, $owner, $state, $left, 'home_machine_place');
            } else {
                $unbacked = $left;
            }
        }
        $fuel = min($claim, $recorded);
        if ($claim > $recorded && $ledger->charge($owner, ($claim - $recorded) / max(1, (int) $rules['perCell']) * Economy::shared()->value('fuel_cell'), $now)) {
            $fuel = $claim;
        }
        return ['fuel' => $fuel, 'unbacked' => $unbacked];
    }

    /** The ledger's credited kind that counts each owner's machines from before R70, by class ("*": counted). */
    public const LEGACY = 'mlegacy';

    /** Austin 2026-12-07: one of this owner's machines counted from before R70, used up now (true), or none left. */
    private function legacyOnce(int $owner, string $class, int $now): bool
    {
        $db = $this->minn->db;
        $c = $db->table(Ledger::CREDITED);
        $n = (int) ($db->value("SELECT n FROM {$c} WHERE user_id = ? AND kind = ? AND ref = ? FOR UPDATE", [$owner, self::LEGACY, $class]) ?? 0);
        if ($n <= 0) {
            return false;
        }
        $db->execute("UPDATE {$c} SET n = ?, at = ? WHERE user_id = ? AND kind = ? AND ref = ?", [$n - 1, gmdate('Y-m-d H:i:s', $now), $owner, self::LEGACY, $class]);
        return true;
    }

    /**
     * Austin 2026-12-07 ("legacy = once"): counts, once per player, the assembled machines their
     * stored save holds that nothing recorded (picked up before R70, when the record of one was
     * dropped once the save showed it): the save's count of each class less the ones still recorded
     * as picked up and the whole sets in the bank of built things. Each counted machine is set down
     * whole once (legacyOnce). A player already counted is skipped, so running it again adds nothing.
     *
     * @return array{players: int, counted: int, machines: int, dryRun: bool}
     */
    public static function snapshotLegacy(Db $db, bool $dryRun = false): array
    {
        $c = $db->table(Ledger::CREDITED);
        $t = $db->table(self::TABLE);
        $classes = array_keys(self::rules()['machines'] ?? []);
        $out = ['players' => 0, 'counted' => 0, 'machines' => 0, 'dryRun' => $dryRun];
        $stamp = gmdate('Y-m-d H:i:s');
        foreach ($db->rows('SELECT user_id FROM ' . $db->table(MultiplayerSave::TABLE) . ' ORDER BY user_id') as $r) {
            $user = (int) $r['user_id'];
            $out['players']++;
            if ($db->value("SELECT 1 FROM {$c} WHERE user_id = ? AND kind = ? AND ref = '*'", [$user, self::LEGACY]) !== null) {
                continue;
            }
            $heldMap = LedgerMath::heldMachines(self::storedEntries($db, $user));
            $count = [];
            foreach ($classes as $class) {
                $held = $heldMap[$class] ?? 0;
                if ($held <= 0) {
                    continue;
                }
                $taken = (int) $db->value("SELECT COUNT(*) FROM {$t} WHERE taker_id = ? AND status = 'taken' AND class_tsid = ?", [$user, $class]);
                $sets = PHP_INT_MAX;
                foreach (LedgerMath::machineParts($class) as $part => $n) {
                    $sets = min($sets, intdiv((int) ($db->value("SELECT n FROM {$c} WHERE user_id = ? AND kind = ? AND ref = ?", [$user, LedgerMath::BUILT, 'm:' . $class . '|' . $part]) ?? 0), max(1, $n)));
                }
                $n = max(0, $held - $taken - ($sets === PHP_INT_MAX ? 0 : $sets));
                if ($n > 0) {
                    $count[$class] = $n;
                }
            }
            $out['counted']++;
            $out['machines'] += array_sum($count);
            if ($dryRun) {
                continue;
            }
            Ledger::atomically($db, static function () use ($db, $c, $user, $count, $stamp): void {
                if ($db->value("SELECT 1 FROM {$c} WHERE user_id = ? AND kind = ? AND ref = '*' FOR UPDATE", [$user, self::LEGACY]) !== null) {
                    return;
                }
                foreach ($count as $class => $n) {
                    $db->execute("INSERT INTO {$c} (user_id, kind, ref, n, at) VALUES (?, ?, ?, ?, ?)", [$user, self::LEGACY, $class, $n, $stamp]);
                }
                $db->execute("INSERT INTO {$c} (user_id, kind, ref, n, at) VALUES (?, ?, '*', 0, ?)", [$user, self::LEGACY, $stamp]);
            });
        }
        return $out;
    }

    /** The entries map (`playerState`, `droppedItems`, ...) of a character's stored multiplayer save (#1408). */
    private static function storedEntries(Db $db, int $id): array
    {
        $stored = $db->value('SELECT data FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [$id]);
        if (!is_string($stored) || $stored === '') {
            return [];
        }
        $save = json_decode($stored, true);
        $entries = is_array($save['entries'] ?? null) ? $save['entries'] : [];
        return array_filter($entries, 'is_string');
    }

    /**
     * N3 (#1408): settles any status='taken' rows whose taken_op the save lists in
     * systems.features['home-machines'].taken — banking their backed parts into BUILT once and
     * deleting the rows — and returns the settled count per machine class (e.g. ['metalmaker' => 1]).
     * Called inside Ledger::write() before LedgerMath::check() so picking up a placed machine whole
     * and saving before HomeMachines::mine() never drains earning budget or double-banks BUILT.
     *
     * @return array<string, int>
     */
    public static function settleTaken(Db $db, int $user, object|array|null $state, int $now): array
    {
        $applied = self::sliceList($state, 'taken');
        return $applied === [] ? [] : self::settleTakenOps($db, $user, $applied, $now);
    }

    /**
     * @param list<string> $applied
     * @return array<string, int>
     */
    private static function settleTakenOps(Db $db, int $user, array $applied, int $now): array
    {
        $t = $db->table(self::TABLE);
        $rows = $db->rows("SELECT class_tsid, unbacked FROM {$t} WHERE taker_id = ? AND status = 'taken' AND taken_op IN (?) FOR UPDATE", [$user, $applied]);
        if ($rows === []) {
            return [];
        }
        self::keepPartsDb($db, $user, $rows, $now);
        $db->execute("DELETE FROM {$t} WHERE taker_id = ? AND status = 'taken' AND taken_op IN (?)", [$user, $applied]);
        $counts = [];
        foreach ($rows as $r) {
            $class = (string) $r['class_tsid'];
            $counts[$class] = ($counts[$class] ?? 0) + 1;
        }
        return $counts;
    }

    /** R70: a machine picked up whole and now in the pack: what it was built of joins the bank of built things. */
    private static function keepPartsDb(Db $db, int $user, array $rows, int $now): void
    {
        $c = $db->table(Ledger::CREDITED);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        foreach ($rows as $r) {
            $class = (string) $r['class_tsid'];
            $unbacked = self::unbackedOf($r['unbacked'] ?? null);
            foreach (LedgerMath::machineParts($class) as $part => $n) {
                $n -= (int) ($unbacked[$part] ?? 0);
                if ($n > 0) {
                    $db->execute("INSERT INTO {$c} (user_id, kind, ref, n, at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE n = n + VALUES(n), at = VALUES(at)", [$user, LedgerMath::BUILT, 'm:' . $class . '|' . $part, $n, $stamp]);
                }
            }
        }
    }

    /**
     * R70: of the parts an act takes off, those the machine was set down with (credited) and what stays
     * unbacked on it.
     *
     * @param array<string, int> $items
     * @param array<string, int> $unbacked
     * @return array{0: array<string, int>, 1: array<string, int>}
     */
    public static function backedPart(array $items, array $unbacked): array
    {
        foreach ($items as $c => $n) {
            $none = min((int) $n, (int) ($unbacked[$c] ?? 0));
            if ($none > 0) {
                $unbacked[$c] -= $none;
                $items[$c] -= $none;
                if ($unbacked[$c] <= 0) {
                    unset($unbacked[$c]);
                }
                if ($items[$c] <= 0) {
                    unset($items[$c]);
                }
            }
        }
        return [$items, $unbacked];
    }

    /** @return array<string, int> */
    public static function unbackedOf(mixed $json): array
    {
        $v = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        $out = [];
        foreach (is_array($v) ? $v : [] as $c => $n) {
            if (is_string($c) && is_int($n) && $n > 0) {
                $out[$c] = $n;
            }
        }
        return $out;
    }

    private static function unbackedJson(array $unbacked): ?string
    {
        return $unbacked === [] ? null : (string) json_encode($unbacked, JSON_UNESCAPED_SLASHES);
    }

    private function spend(Ledger $ledger, string $op, int $id, array $state, array $items, string $why): void
    {
        $db = $this->minn->db;
        $now = time();
        $this->moveItems($id, $state, $items, -1);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $db->execute('INSERT INTO ' . $db->table(Ledger::TRADES) . " (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, ?, '{\"items\":[],\"currants\":0}', ?, ?)", [$op, $id, self::goodsJson($items), $stamp, $stamp]);
        $ledger->log($id, 'spend', ['spend' => $op, 'why' => $why, 'gave' => ['items' => (object) $items, 'currants' => 0]], $now);
    }

    /** Output collected: a settled trade from nobody (LedgerSpend's refund shape); the items join the ledger now. */
    private function credit(Ledger $ledger, string $op, int $id, array $items): void
    {
        $db = $this->minn->db;
        $now = time();
        $state = $ledger->lock($id, $now);
        $this->moveItems($id, $state, $items, 1);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $db->execute('INSERT INTO ' . $db->table(Ledger::TRADES) . " (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, '{\"items\":[],\"currants\":0}', ?, ?, ?)", [$op, $id, self::goodsJson($items), $stamp, $stamp]);
        $ledger->log($id, 'credit', ['machine' => $op, 'got' => ['items' => (object) $items, 'currants' => 0]], $now);
    }

    private function moveItems(int $id, array $state, array $items, int $sign): void
    {
        $db = $this->minn->db;
        $t = $db->table(Ledger::ITEMS);
        foreach ($items as $c => $n) {
            $count = ($state['items'][$c] ?? 0) + $sign * (int) $n;
            if ($count <= 0) {
                $db->execute("DELETE FROM {$t} WHERE user_id = ? AND class_tsid = ?", [$id, (string) $c]);
            } else {
                $db->execute("INSERT INTO {$t} (user_id, class_tsid, count) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE count = VALUES(count)", [$id, (string) $c, $count]);
            }
        }
        $db->execute('UPDATE ' . $db->table(Ledger::TABLE) . ' SET updated_at = ? WHERE user_id = ?', [gmdate('Y-m-d H:i:s'), $id]);
    }

    /** @return array{items: list<array{c: string, n: int}>, currants: int} */
    public static function goods(array $items): array
    {
        $out = [];
        ksort($items);
        foreach ($items as $c => $n) {
            $out[] = ['c' => (string) $c, 'n' => (int) $n];
        }
        return ['items' => $out, 'currants' => 0];
    }

    private static function goodsJson(array $items): string
    {
        return (string) json_encode(self::goods($items), JSON_UNESCAPED_SLASHES);
    }

    private static function contentsJson(array $contents): string
    {
        return $contents === [] ? '{}' : (string) json_encode($contents, JSON_UNESCAPED_SLASHES);
    }

    private static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    private function blocked(int $a, int $b): bool
    {
        $t = $this->minn->db->table(Buddies::IGNORES);
        return $this->minn->db->value("SELECT 1 FROM {$t} WHERE (user_id = ? AND ignored_id = ?) OR (user_id = ? AND ignored_id = ?)", [$a, $b, $b, $a]) !== null;
    }
}
