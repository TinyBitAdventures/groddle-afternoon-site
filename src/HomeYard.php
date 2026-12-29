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
 * Visitors' verbs on the animals, Patches and trees of another player's
 * home street (registers G328 and G201). In the original a home street was
 * public: anyone standing there could use the ordinary verbs of what grew
 * and walked on it, and nothing in those verbs asked for the owner or a key:
 *
 * - Piggies: pet and nibble (items/npc_piggy.js verbs.pet 912-960,
 *   verbs.nibble 818-910), Butterflies: massage and milk (npc_butterfly.js
 *   753, 695), Chickens: squeeze (npc_chicken.js 739). Each has a daily
 *   limit per player and animal (canPet / canNibble ...: the player's own
 *   Animal Kinship package, checkSkillPackageOverLimit). Setting an animal
 *   free is the owner's (set_free: container.owner == pc).
 * - Patches: dig with a shovel and tend with a hoe (items/patch.js verbs.dig
 *   120-214, verbs.tend 315-); removing one is the owner's (verbs.remove 63).
 *   HOMES2: plant a Seasoned Bean in a tended Patch (verbs.plant 216-310,
 *   no owner check; not planted, messy or dug, 235-254): the bean leaves the
 *   visitor's ledger as a spend, the Seedling is the owner's street's with
 *   the visitor as its planter (plantBean 742-790, owner = pc :747), and the
 *   planter's grow card sets its timers (patch_seedling.js 218-226); pet a
 *   Seedling, three pets in all from anyone (patch_seedling.js onPetted
 *   196-250). Neither adds to the pool.
 * - Trees grown in them: pet, water and harvest (trant_base verbs 463-600,
 *   include/trants.js; wood_tree.js 474-560), a harvest limited per player
 *   and tree a game day (canHarvest). Remove, trantsform and poison are the
 *   owner's or a key-holder's (wood_tree.js 117, 152, 303). A Wood Tree takes
 *   each player's pet and water once every 5 minutes (canPet / canWater
 *   614-640, the visitor's last one the created_at of their pet or water
 *   mark), and every one counts on the owner's tree as it lands
 *   (onTendComplete 955-1010: woodCare below, the game's js/woodcutting.js
 *   noteWoodCare, which the owner's game runs on the act). HOMES2: a Wood
 *   Tree's harvest too (once a game day per player, canHarvest 586-612): the
 *   Planks by its maturity are the visitor's (plankProdMap 880-887), and it
 *   loses a maturity every second harvest (744-764); no pool.
 *
 * - Rocks and resource nodes the owner cultivated (MPVISIT; game
 *   js/yard-stock-mp.js): mine a rock (items/include/mining.js verbs.mine:
 *   a pick and Mining I), harvest a Peat Bog (peat_1.js), dig a Dirt Pile
 *   (dirt_pile.js), scrape a Mortar Barnacle (mortar_barnacle.js), scoop a
 *   Jellisac (jellisac.js). None asks for the owner or a key; the yield is
 *   the actor's (mining.js:344, peat_1.js:268, dirt_pile.js 413/431,
 *   mortar_barnacle.js:261). Here the site rolls a swing's chunks and keeps
 *   the rock's chunks, each node's stock and daily limits per visitor and
 *   the cultivation's wear, from the owner's stored street (the world rock
 *   slots, the resource-nodes slot, the cultivations' wear) and the acts
 *   still waiting for the owner's game, so every visitor and the owner see
 *   one rock. A worn-out cultivation takes no more (cultivation.js addWear,
 *   replaceWithDepleted: the owner's game turns it into its proto).
 * - HOMES2: a Firefly Hive's Fireflies (firefly_hive.js: one every 60 s up to
 *   10), whistled into the visitor's own jar (firefly_jar.js verbs.open
 *   129-216, no owner check); each caught is gone 10 s for everyone and wears
 *   the hive a use. A jar filled on a home street pays its pool 25
 *   (firefly_jar.js:383); the site cannot see the visitor's jar, so each
 *   seventh Firefly a visitor catches there in a game day counts as one
 *   (data "jarFull").
 *
 * Each of these acts by someone who is not the owner adds a fixed amount to
 * the owner's Magic Rock pool (inc_cultivation.js cultivation_add_img_rewards
 * 168-178; the amounts are in data/yard-verbs.json "pool", from the handlers:
 * npc_piggy.js 1664/1764, npc_butterfly.js 1187/1356, npc_chicken.js 1560,
 * patch.js 615/714, include/trants.js 90/196/420, wood_tree.js 1018; a rock
 * mined out include/mining.js 388-401, peat_1.js:301, dirt_pile.js:470,
 * mortar_barnacle.js:304, jellisac.js:234).
 *
 * The realtime server sees the visitor on HOME_<owner> and asks here, signed
 * (groddle-afternoon-server home_yard.go); this class decides from the
 * owner's stored save, the acts already waiting for the owner (table
 * groddle_home_yard) and the visitor's own skills in their stored save, and
 * never from an amount the client names. A visitor's uses of a thing today
 * are marks in HomePool's groddle_home_pool_marks ("y-<verb>-<id>-<n>", the
 * amount it added), so the source's daily limits hold and each act counts
 * into the pool once. The owner's game applies the waiting acts to its own
 * home on load, or at once when the realtime server tells it, and lists the
 * ids it applied in its slice (systems.features['yard-verbs-mp'].applied);
 * those leave the table. What the visitor gets (mood, energy, iMG, tool
 * wear) is their own game's, as with any verb; the items an act gives that
 * the site can count (the Animal Kinship items, a dig's earth, a harvest's
 * fruit taken from the owner's tree) are a credit receipt in the ledger
 * (LedgerCredits, why "take"), so the visitor's next save shows them exactly.
 *
 *   POST groddle/v1/homes/yard            (the realtime server, signed)
 *        {"op":"yd-<16 hex>","owner":7,"visitor":9,"kind":"animal|plot|tree","id":"a3|patch:0","verb":"pet"}
 *        200 {"status":"settled","act":{…},"added":4,"today":12} | 409 {"status":"refused","why":"…","text":"…"}
 *        (G947: a swing or dig a home crew helped names "help":{"bonus":3} or {"items":1,"class":"earth","loam":false};
 *        the act's "help" is the bonus it took and credited, inside "took" for a rock)
 *   GET  groddle/v1/homes/{owner}/yard    a visitor: the owner's Patches, trees and animals as they stand, and my uses today
 *        (and, to look at only, the owner's placed Magic Sticks and yard machines: "sticks", "machines")
 *   GET  groddle/v1/homes/yard            the owner: the acts waiting for my game
 *
 * G1018 (M28; Austin 2026-11-25): the back yard is the house's, and whoever may
 * enter it (the owner, a key-holder, someone let in: Neighbours::mayEnter, the
 * realtime server's HOUSE_<owner>) may use the same verbs on its own
 * cultivations (homes.backYard, its world slots on RH_HOME_INT), with the same
 * rules, limits, pool and receipts: Dirt Piles dug with a working shovel
 * (dirt_pile.js verbs.dig 102-115: "There isn't enough dirt left to dig." at
 * 113; Wine of the Dead's pour, 67, is the owner's: container.owner == pc),
 * Peat Bogs harvested with a hoe (peat_1.js), barnacles scraped, Jellisacs
 * scooped, rocks mined, Patches dug, tended and planted. Its things are named
 * with the prefix "b:" ("b:node:dirt_pile:0", "b:rock:1", "b:patch:0"), so one
 * table, one set of marks and one waiting list hold both yards, and each pile's
 * digs are one count for the owner and every guest.
 *   GET  groddle/v1/homes/{owner}/yard?place=yard[&in=…]   the back yard as it stands now, to those who may enter
 *        (and the house's sticks and Remote Herdkeeping machines, ground floor and back yard, to look at)
 *
 * #1258 (Austin 2026-12-13: visitors see a player's animals wherever the owner keeps them): the
 * owner's animals in the back yard (the house's ground floor herd, RH_HOME_INT: G1225 keeps them to
 * the yard), in the treehouse and its yard (RH_HOME_TREE) and in the apartment with its balcony
 * (RH_HOME_APT) are shown to whoever may stand there, roaming as the owner's game draws them (their
 * spot, the game's js/yard-wander.js), and take the visitor's animal verbs the home street's take
 * (pet, nibble, massage, milk, squeeze; the same limits, pool and receipts). Their ids carry the
 * place: "b:a3" in the back yard, "t:a3" in the treehouse, "p:a3" in the apartment.
 *   GET  groddle/v1/homes/{owner}/yard?place=treehouse|apartment[&in=…]   that place's animals, to those who may enter it
 *
 * #1746 (every home its own room): an apartment or a treehouse past the first is asked by its place name
 * (?place=treehouse:1, Neighbours::placeName), its animals are named "t1:a3" / "p1:a3", and the save keeps its world
 * under the first's key and its number (RH_HOME_TREE_1, RH_HOME_APT_1).
 *
 * #1820 (Austin 2026-12-24: any visitor allowed inside a treehouse may tend its trees, by the home street's
 * rules): the trees in a treehouse yard's Patches (homes.treehouse.yard, the patches slot of RH_HOME_TREE) take
 * a visitor's pet, water and harvest, and a Seedling there its pet, judged, limited, paid and applied as the
 * street's are: "t:patch:0" ("t1:patch:0"). Digging, tending and planting a Patch there stay the owner's, and so
 * does everything else in that yard (its garden by key: HomeTending). The view lists those Patches as "trees".
 *
 * W148 (Austin 2026-12-25: apartments the same): so do the trees in an apartment's Patches, on a tower's balcony
 * (homes.apartment.balcony) or in a Bottletree apartment's root cellar (homes.apartment.bogCellar; which of the two
 * is the building's: Quarter::isBogApartment), kept in the patches slot of RH_HOME_APT: "p:patch:0" ("p1:patch:0").
 *
 * A model home (own-a-model-home, ours) the same, as a further treehouse: ?place=model:1, "m1:a3" and "m1:patch:0",
 * its yard homes.modelRooms.1.yard and its world RH_HOME_MODEL_1. A place or a prefix that is no home's is refused.
 */
final readonly class HomeYard
{
    public const TABLE = 'groddle_home_yard';
    /** R70: each rock's chunks and node's stock as the site's own acts last left them (stockBacked). */
    public const STOCK = 'groddle_home_yard_stock';
    public const ROUTE = '/groddle/v1/homes/yard';

    /** The home street's tsid in a save (js/features/homes-feature.js HOME_STREET_TSID). */
    public const STREET = 'RH_HOME_EXT';
    /** G1018: the house and its back yard (js/homes.js HOME_INTERIOR_TSID). */
    public const INTERIOR = 'RH_HOME_INT';
    /** G1018: what names a thing in the back yard. */
    public const BACK = 'b:';
    /** The most of a treehouse's or an apartment's Patches a visitor is shown (the game's homes-feature visitorPlots). */
    public const TREE_YARD_PATCHES = 24;
    /** The table's target column (minn.json varchar(32)). */
    public const TARGET_MAX = 32;
    public const TEXT_NOT_INSIDE = "You can't see into their back yard from here."; // the remake's line (G1018)
    /** #1258: the same for the treehouse and the apartment. */
    public const TEXT_NOT_INSIDE_PLACE = ['treehouse' => "You can't see into their treehouse from here.", 'apartment' => "You can't see into their apartment from here.", 'model' => "You can't see into their estate from here.", 'lot' => "You can't see into their house from here."];
    /** The game's js/animal-husbandry.js MAGIC_STICKS. */
    public const MAGIC_STICKS = ['magic_pig_stick', 'magic_chicken_stick', 'magic_butterfly_stick'];
    /** The game's js/animal-husbandry.js REMOTE_MACHINES: what Remote Herdkeeping sets down at home (the street, the house, its back yard). */
    public const YARD_MACHINES = ['meat_collector', 'butterfly_milker', 'piggy_feeder'];
    /** The most yard machines one view lists (the game works three collectors of a kind at most; more fail). */
    public const YARD_MACHINES_MAX = 24;
    public const SLICE = 'yard-verbs-mp';
    /** #1258: herdCap's width away from the home street: wide enough that each class's ceiling holds. */
    public const PLACE_WIDTH = 1.0e7;

    public const WAITING_MAX = 200;

    public const KINDS = ['animal', 'plot', 'tree', 'rock', 'node'];
    public const ANIMAL_VERBS = ['npc_piggy' => ['pet', 'nibble'], 'npc_butterfly' => ['massage', 'milk', 'sing_to'], 'npc_chicken' => ['squeeze']];
    public const PLOT_VERBS = ['dig', 'tend', 'pet', 'plant'];
    /** #1820, W148: a visitor's verbs on a Patch in a treehouse's yard, an apartment or a model home: a Seedling's pet only. */
    public const TREEHOUSE_PLOT_VERBS = ['pet'];
    public const TREE_VERBS = ['pet', 'water', 'harvest'];
    public const WOOD_VERBS = ['pet', 'water', 'harvest'];
    /** wood_tree.js canPet / canWater 614-640: each player's pet, and water, once every 5*60 s (js/woodcutting.js WOOD_TREE_CARE). */
    public const WOOD_CARE_MS = 300000;
    /** wood_tree.js onTendComplete 1002-1003: the petted and watered marks clear 10 minutes after a tending that finds both (onNeedsReset 904-909). */
    public const WOOD_RESET_MS = 600000;
    /** wood_tree.js maturityMap 889-896: the pets and waters each maturity takes to grow (checked at 1005-1007). */
    public const WOOD_MATURITY_MAP = [2, 3, 4, 5, 6, 0];
    public const LABELS = ['npc_piggy' => 'Piggy', 'npc_butterfly' => 'Butterfly', 'npc_chicken' => 'Chicken'];

    /**
     * W147 (as Glitch): a Chicken's 2,000 life points and a Butterfly's 400 (instanceProps.life_points), and what a
     * squeeze (npc_chicken.js 1436) and a milking (npc_butterfly.js 1212) take, a visitor's as the owner's: on a
     * home's own ground every one counts (removeLifePoints 1649-1653, pols_is_pol). The use that ends the life is the
     * visitor's act, marked "ascend" in the row's `what`: their game pays them the 50 iMG once, the owner's takes the
     * animal out of its herd, and from then on it is gone here. The game's js/animal-husbandry.js animalLife.
     */
    public const LIFE = ['npc_chicken' => 2000, 'npc_butterfly' => 400];
    public const LIFE_COST = ['squeeze' => 1, 'milk' => 2];
    public const ASCEND = 'ascend';

    /** Animal Kinship VI lets you nibble without petting and milk without a massage first (js/animal-kinship.js). */
    public const AK_NO_WARMUP = 6;

    public const TEXT_GONE = 'That is not there any more.';
    // WAITING_MAX acts wait until the owner's own game applies them, not until tomorrow.
    public const TEXT_BUSY = 'Their yard has had a lot of help. Try again after they next play.';
    public const TEXT_BLOCKED = 'You can\'t do that here.';
    public const TEXT_NEEDS_PET = 'Give that Piggy some love first!'; // js/animal-kinship.js
    public const TEXT_NEEDS_MASSAGE = 'What? No warmup? Massage this Butterfly first.'; // js/animal-kinship.js
    public const TEXT_NO_TEND = 'Nope, no tending needed.'; // patch.js verbs.tend
    public const TEXT_DUG = 'There is already a hole there.'; // patch.js verbs.dig
    public const TEXT_SEEDLING = 'A seedling is growing - why would you dig it out?'; // patch.js verbs.dig
    public const TEXT_PETTED = 'I don\'t want to be petted!'; // trant_base verbs.pet
    public const TEXT_WATERED = 'I don\'t want to be watered!'; // trant_base verbs.water
    public const TEXT_WOOD_PETTED = 'I don\'t want to be petted right now!'; // wood_tree.js verbs.pet
    public const TEXT_WOOD_WATERED = 'I don\'t want to be watered right now!'; // wood_tree.js verbs.water
    public const TEXT_NOTHING = 'There\'s nothing to pick, cowboy!'; // trant_base verbs.harvest
    public const TEXT_SMALL = 'This tree is too small to harvest.'; // js/trants.js canHarvestTrant
    public const TEXT_MINED = 'This rock is mined out. Wait for it to respawn.'; // js/mining.js mineRock
    public const TEXT_WORN = 'That has been used up. It needs restoring first.'; // ours: cultivation.js replaceWithDepleted
    public const TEXT_WOOD_DAILY = 'You can only harvest from this tree once per game day.'; // wood_tree.js:495
    public const TEXT_PET_NO_MORE = "You don't need to pet this seedling any more. Just wait a few minutes."; // patch_seedling.js:249
    public const TEXT_PLANTED = "There's already a seedling here."; // patch.js:238
    public const TEXT_MESSY = 'You should probably tend to the weeds first.'; // patch.js:245
    public const TEXT_HOLE = 'You need to wait for the hole to fill in first.'; // patch.js:252
    public const TEXT_NO_BEAN = "You don't have a seasoned bean to plant."; // ours (js/patches.js NO_SEASONED_BEAN_MSG)
    /** js/resource-nodes.js gateVerb (the objects.go notReady words). */
    public const NOT_READY = [
        'mortar_barnacle' => 'This barnacle is not ready yet!', // mortar_barnacle.js:64
        'jellisac' => 'This Jellisac is not ready yet!', // jellisac.js:54
        'dirt_pile' => 'There isn\'t enough dirt left to dig.', // dirt_pile.js:113
        'peat_1' => 'No more peat here!', // peat_1.js:143
    ];
    /** js/resource-nodes.js gateVerb daily limit words. */
    public const DAILY_TEXT = [
        'dirt_pile' => 'You\'ve dug this dirt pile enough for today.',
        'peat_1' => 'You can\'t harvest this peat more than once per game day.',
        'peat_1:2' => 'You can\'t harvest this peat more than twice per game day.',
    ];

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
        $op = is_array($b) ? ($b['op'] ?? null) : null;
        $owner = is_array($b) ? ($b['owner'] ?? null) : null;
        $visitor = is_array($b) ? ($b['visitor'] ?? null) : null;
        $kind = is_array($b) ? ($b['kind'] ?? null) : null;
        $id = is_array($b) ? ($b['id'] ?? null) : null;
        $verb = is_array($b) ? ($b['verb'] ?? null) : null;
        $what = is_array($b) ? ($b['what'] ?? null) : null;
        // G947 (M3): the help a home crew gave this swing or dig (the realtime server's home_crew.go).
        $help = is_array($b) && is_array($b['help'] ?? null) ? self::crewHelp($b['help']) : [];
        // When a crew member's swing started (Unix ms): one that started while the rock had chunks is paid.
        if (is_array($b) && is_int($b['started'] ?? null) && $b['started'] > 0) {
            $help['started'] = $b['started'];
        }
        if ($verb === 'plant' && (!is_string($what) || !isset(self::rules()['beans'][$what]))) {
            throw new RestError('groddle_yard_invalid', 'Name the bean.', 400);
        }
        if (!is_string($op) || preg_match('/^yd-[0-9a-f]{16}$/', $op) !== 1 || !is_int($owner) || !is_int($visitor) || $owner <= 0 || $visitor <= 0
            || !in_array($kind, self::KINDS, true) || !self::validId($kind, $id) || !is_string($verb) || preg_match('/^[a-z_]{2,8}$/', $verb) !== 1) {
            throw new RestError('groddle_yard_invalid', 'Name the act.', 400);
        }
        if ($owner === $visitor) {
            return Response::json(['status' => 'refused', 'why' => 'own', 'text' => HomePool::TEXT_OWN], 409);
        }
        if ($this->blocked($owner, $visitor)) {
            return Response::json(['status' => 'refused', 'why' => 'blocked', 'text' => self::TEXT_BLOCKED], 409);
        }
        $db = $this->minn->db;
        // #1746 / #2071: any roomed home (apartment, treehouse, model, extra Quarter lot) is a place only while its owner holds that room.
        $home = HomeKinds::ofThing($id);
        if ($home !== null && $home['kind'] !== HomeKinds::HOUSE && !Quarter::holdsRoom($db, $owner, $home['kind'], $home['room'])) {
            return Response::json(['status' => 'refused', 'why' => 'gone', 'text' => self::TEXT_GONE], 409);
        }
        $rules = self::rules();
        $ledger = Ledger::fromSeams($this->minn);
        $out = Ledger::atomically($db, function () use ($db, $ledger, $rules, $op, $owner, $visitor, $kind, $id, $verb, $what, $help): array {
            $db->value('SELECT version FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ? FOR UPDATE', [$owner]);
            $day = HomePool::today();
            $opMark = 'op-' . substr($op, 3);
            $had = $db->value('SELECT amount FROM ' . $db->table(HomePool::MARKS) . ' WHERE owner_id = ? AND visitor_id = ? AND mark = ?', [$owner, $visitor, $opMark]);
            if ($had !== null) {
                // The same act asked again (the server's retry): a planting's spend as recorded.
                $spent = $db->value('SELECT a_gave FROM ' . $db->table(Ledger::TRADES) . " WHERE trade_id = ? AND a_id = ? AND status = 'settled'", [$op, $visitor]);
                return ['status' => 'settled', 'again' => true, 'added' => (int) $had, 'act' => null] + ($spent !== null ? ['receipt' => ['op' => $op, 'gave' => json_decode((string) $spent, true)]] : []);
            }
            $state = Neighbours::state($db, $owner);
            if (!Neighbours::hasHome($state)) {
                return ['status' => 'refused', 'why' => 'no_home', 'text' => HomePool::TEXT_NO_HOME];
            }
            $t = $db->table(self::TABLE);
            $waiting = self::unapplied($state, $db->rows("SELECT id, kind, target, verb, took, what, at_ms FROM {$t} WHERE owner_id = ? ORDER BY at_ms, id", [$owner]));
            if (count($waiting) >= self::WAITING_MAX) {
                return ['status' => 'refused', 'why' => 'busy', 'text' => self::TEXT_BUSY];
            }
            // #1958: jellisac scoop never inspects visitor skills or upgrades in judgeStock; skip full save decode.
            $needVisitor = !($kind === 'node' && $verb === 'scoop');
            $visitorState = $needVisitor ? Neighbours::state($db, $visitor) : [];
            $skills = $needVisitor ? self::learned($visitorState) : [];
            $uses = self::usesOf($db, $owner, $visitor, $day);
            $nowMs = (int) floor(microtime(true) * 1000);
            // G1018: the back yard's things are judged on its own cultivations and slots, as the street's are.
            $place = self::placeOf($id);
            $at = self::placeState($state, $place, self::bogAt($this->minn, $owner, $place));
            $here = self::placeRows($waiting, $place);
            $usesHere = self::placeKeyed($uses, $place);
            $bare = self::bare($id);
            $judged = $kind === 'rock' || $kind === 'node'
                ? self::judgeStock($rules, $at, $here, $usesHere, $needVisitor ? self::upgrades($visitorState) : [], $kind, $bare, $verb, $nowMs, static fn (int $lo, int $hi): int => random_int($lo, $hi), $help)
                : self::judge($rules, $at, $here, $usesHere, $skills, $kind, $bare, $verb, $nowMs, $kind === 'tree' ? self::placeKeyed(self::careOf($db, $owner, $visitor, $day), $place) : []);
            if (isset($judged['why'])) {
                return ['status' => 'refused', 'why' => $judged['why'], 'text' => $judged['text']];
            }
            // HOMES2: a bean planted leaves the visitor's ledger as a spend (LedgerSpend's bookkeeping), once.
            $receipt = null;
            $planted = null;
            if ($verb === 'plant') {
                $bean = (string) $what;
                $vstate = $ledger->lock($visitor, time());
                if (($vstate['items'][$bean] ?? 0) < 1) {
                    return ['status' => 'refused', 'why' => 'short', 'text' => self::TEXT_NO_BEAN];
                }
                self::spendOne($db, $ledger, $op, $visitor, $vstate, $bean);
                $receipt = ['op' => $op, 'gave' => ['items' => [['c' => $bean, 'n' => 1]], 'currants' => 0]];
                $card = self::growCard($rules, self::upgrades($visitorState));
                $planted = $bean . ($card !== null ? ':' . $card : '');
            }
            if (($judged['ascend'] ?? false) === true) {
                $planted = self::ASCEND; // W147: the row's `what`, which the owner's game and the visitor's read
            }
            $pool = (int) ($rules['pool'][$judged['pool'] ?? ''] ?? 0);
            $n = ($uses[$verb . ':' . $id] ?? 0) + 1;
            HomePool::mark($db, $owner, $visitor, $day, 'y-' . $verb . '-' . $id . '-' . $n, $pool);
            HomePool::mark($db, $owner, $visitor, $day, $opMark, $pool);
            $took = (int) ($judged['took'] ?? 0);
            $db->execute("INSERT INTO {$t} (id, owner_id, visitor_id, kind, target, verb, took, what, at_ms, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$op, $owner, $visitor, $kind, $id, $verb, $took, $planted, $nowMs, gmdate('Y-m-d H:i:s')]);
            HomePool::add($db, $owner, $pool, $day);
            // What the visitor's game will show of the act, as a receipt (credits.go's "take"; LedgerCredits).
            $got = $judged['got'] ?? [];
            // R70: a rock's or node's yield is credited while the site's own record of it has stock; past
            // that the act still lands, and the visitor's save carries the yield like any other gain.
            if ($got !== [] && ($kind === 'rock' || $kind === 'node')
                && !self::stockBacked($db, $rules, $owner, $at, $kind, $id, $judged, $nowMs, (int) ($help['started'] ?? 0))) {
                $got = [];
            }
            if ($got !== []) {
                $items = array_map(static fn (string $c, int $n): array => ['c' => $c, 'n' => $n], array_keys($got), array_values($got));
                $ev = LedgerCredits::event(['id' => 'cr-y-' . substr($op, 3), 'user' => $visitor, 'why' => 'take', 'got' => ['items' => $items, 'currants' => 0], 'at' => time()], Economy::shared());
                if ($ev !== null) {
                    LedgerCredits::record($db, $ledger, $visitor, [$ev], Economy::shared(), time());
                }
            }
            $today = (int) ($db->value('SELECT amount FROM ' . $db->table(HomePool::TABLE) . ' WHERE owner_id = ? AND day = ?', [$owner, $day]) ?? 0);
            return [
                'status' => 'settled',
                'added' => $pool,
                'today' => $today,
                'act' => ['id' => $op, 'kind' => $kind, 'target' => $id, 'verb' => $verb, 'took' => $took, 'at' => $nowMs, 'got' => (object) ($judged['got'] ?? [])] + (isset($judged['left']) ? ['left' => $judged['left']] : []) + (isset($judged['help']) ? ['help' => $judged['help']] : []) + ($planted !== null ? ['what' => $planted] : []),
            ] + ($receipt !== null ? ['receipt' => $receipt] : []);
        });
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    // —— A visitor ——

    /**
     * The owner's Patches, trees and animals on their home street as they stand now, and my uses of
     * them today. G1018: ?place=yard is the back yard's rocks, nodes and Patches (ids "b:…"), only
     * to whoever may enter the house (Neighbours::mayEnter: ?in= is the realtime server's proof).
     */
    #[Route(Method::Get, '/groddle/v1/homes/{id:\d+}/yard', policy: new Policy(Access::SignedIn))]
    public function view(Request $request, string $id): Response
    {
        $owner = (int) $id;
        $me = $this->minn->reader->userId;
        $db = $this->minn->db;
        if ($owner <= 0 || ($owner !== $me && $this->blocked($owner, $me))) {
            throw new RestError('groddle_yard_blocked', self::TEXT_BLOCKED, 403);
        }
        $place = (string) ($request->query('place') ?? '') ?: 'street';
        // A name that is no place of a home's is none of theirs, never the street.
        if ($place !== 'street' && self::prefixOf($place) === null) {
            throw new RestError('groddle_yard_place', PlaceAccess::TEXT_NO_PLACE, 404);
        }
        // #1258, #1746: any of the owner's treehouses, apartments and model homes.
        $home = !in_array($place, ['street', 'yard'], true);
        $neighbours = new Neighbours($this->minn);
        if ($place === 'yard' && !$neighbours->mayEnter($request, $owner, $me)) {
            throw new RestError('groddle_yard_inside', self::TEXT_NOT_INSIDE, 403);
        }
        // #1258: any other home, each to whoever its own door lets in.
        if ($home && !$neighbours->mayEnter($request, $owner, $me, $place)) {
            throw new RestError('groddle_yard_inside', self::TEXT_NOT_INSIDE_PLACE[explode(':', $place)[0]], 403);
        }
        $saved = Neighbours::state($db, $owner);
        if (!Neighbours::hasHome($saved)) {
            throw new RestError('groddle_yard_none', HomePool::TEXT_NO_HOME, 404);
        }
        $all = self::unapplied($saved, $db->rows('SELECT id, kind, target, verb, took, what, at_ms FROM ' . $db->table(self::TABLE) . ' WHERE owner_id = ? ORDER BY at_ms, id', [$owner]));
        if ($home) {
            return Response::json(self::placeAnimalsView($saved, $place, self::mineOf($db, $owner, $me, HomePool::today()), $all, null, self::bogAt($this->minn, $owner, $place))
                + ['owner' => $owner, 'name' => (new Characters($db))->namesOf([$owner])[$owner] ?? '', 'day' => HomePool::today()]);
        }
        if ($place === 'yard') {
            return Response::json(self::backYardView(self::rules(), $saved, $all, self::mineOf($db, $owner, $me, HomePool::today()), (int) floor(microtime(true) * 1000))
                + ['owner' => $owner, 'name' => (new Characters($db))->namesOf([$owner])[$owner] ?? '', 'day' => HomePool::today()]);
        }
        $state = $saved;
        $waiting = self::placeRows($all, 'street');
        $nowMs = (int) floor(microtime(true) * 1000);
        $rules = self::rules();
        // MPVISIT: the rocks and resource nodes as they stand now (worn-out ones are protos: not listed).
        $rocks = [];
        foreach (self::homeRocks($rules, $state) as $r) {
            if (!self::worn($rules, $state, $waiting, $r['item'])) {
                $rocks[] = ['id' => $r['id'], 'classId' => $r['classId'], 'rx' => $r['rx'], 'rock' => self::rockNow($rules, $state, $waiting, $r, $nowMs)];
            }
        }
        $nodes = [];
        foreach (self::homeNodes($rules, $state, $nowMs) as $n) {
            if (!self::worn($rules, $state, $waiting, $n['item'], $nowMs)) {
                $node = self::nodeNow($rules, $state, $waiting, $n, $nowMs);
                // A Firefly caught is away until it comes back (resource-nodes 'respawn' stock).
                if ($n['cls'] === 'npc_firefly' && $node['units'] < 1) {
                    $node += ['depleted' => true, 'respawnAt' => $node['regrowAt']];
                }
                $nodes[] = ['id' => $n['id'], 'classTsid' => $n['classTsid'], 'rx' => $n['rx'], 'dy' => $n['dy'], 'node' => $node];
            }
        }
        $patches = [];
        foreach (self::patchItems($state) as $key => $rx) {
            $plot = self::plotNow(self::storedPlot($state, $key), $key, $waiting, $nowMs, $rules);
            if ($plot !== null) {
                $patches[] = ['key' => $key, 'rx' => $rx, 'plot' => $plot];
            }
        }
        $animals = self::animalView(self::livingRows($state, $waiting), '', $waiting);
        $mine = [];
        foreach (self::placeKeyed(self::mineOf($db, $owner, $me, HomePool::today()), 'street') as $what => $n) {
            $mine[$what] = $n;
        }
        $homes = Neighbours::homesSlice($state, false);
        return Response::json([
            'owner' => $owner,
            'name' => (new Characters($db))->namesOf([$owner])[$owner] ?? '',
            'day' => HomePool::today(),
            'cult' => is_object($homes?->cult ?? null) ? $homes->cult : (object) [],
            'patches' => $patches,
            'animals' => $animals,
            'sticks' => self::stickRows($state),
            'machines' => self::machineRows($state),
            'rocks' => $rocks,
            'nodes' => $nodes,
            'mine' => (object) $mine,
        ]);
    }

    // —— The owner ——

    /** The acts waiting for my game; those my stored save says it applied go. */
    #[Route(Method::Get, self::ROUTE, policy: new Policy(Access::SignedIn))]
    public function waiting(Request $request): Response
    {
        $db = $this->minn->db;
        $me = $this->minn->reader->userId;
        $t = $db->table(self::TABLE);
        $applied = self::applied(Neighbours::state($db, $me));
        if ($applied !== []) {
            $db->execute("DELETE FROM {$t} WHERE owner_id = ? AND id IN (?)", [$me, $applied]);
        }
        $rows = $db->rows("SELECT id, visitor_id, kind, target, verb, took, what, at_ms FROM {$t} WHERE owner_id = ? ORDER BY at_ms, id LIMIT " . self::WAITING_MAX, [$me]);
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['visitor_id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $v = (int) $r['visitor_id'];
            $out[] = ['id' => (string) $r['id'], 'from' => ['id' => $v, 'name' => $names[$v] ?? 'Someone'], 'kind' => (string) $r['kind'], 'target' => (string) $r['target'], 'verb' => (string) $r['verb'], 'took' => (int) $r['took'], 'at' => (int) $r['at_ms']]
                + (is_string($r['what'] ?? null) && $r['what'] !== '' ? ['what' => (string) $r['what']] : []);
        }
        return Response::json(['acts' => $out]);
    }

    // —— The rules (pure; tests: php -r) ——

    /**
     * G1018: the back yard as it stands now for someone inside: its cultivations (`cult`), rocks,
     * nodes and Patches with their real state (a Dirt Pile's digs left, a Peat Bog's, a pod's
     * barnacle, each Patch's stage), named "b:…", and my uses of them today (`mine`, "<verb>:b:…").
     * The same reading as the street's (rockNow, nodeNow, plotNow), on the back yard's own slots
     * and the acts still waiting for the owner's game.
     *
     * @param list<array<string, mixed>> $waiting every waiting act at this home (both yards)
     * @param array<string, int> $uses every use of mine there today (usesOf)
     * @return array<string, mixed>
     */
    public static function backYardView(array $rules, ?object $saved, array $waiting, array $uses, int $nowMs): array
    {
        $state = self::placeState($saved, 'yard');
        $here = self::placeRows($waiting, 'yard');
        $rocks = [];
        foreach (self::homeRocks($rules, $state) as $r) {
            if (!self::worn($rules, $state, $here, $r['item'], $nowMs)) {
                $rocks[] = ['id' => self::BACK . $r['id'], 'classId' => $r['classId'], 'rx' => $r['rx'], 'rock' => self::rockNow($rules, $state, $here, $r, $nowMs)];
            }
        }
        $nodes = [];
        foreach (self::homeNodes($rules, $state, $nowMs) as $n) {
            if (!self::worn($rules, $state, $here, $n['item'], $nowMs)) {
                $node = self::nodeNow($rules, $state, $here, $n, $nowMs);
                if ($n['cls'] === 'npc_firefly' && $node['units'] < 1) {
                    $node += ['depleted' => true, 'respawnAt' => $node['regrowAt']];
                }
                $nodes[] = ['id' => self::BACK . $n['id'], 'classTsid' => $n['classTsid'], 'rx' => $n['rx'], 'dy' => $n['dy'], 'node' => $node];
            }
        }
        $patches = [];
        foreach (self::patchItems($state) as $key => $rx) {
            $plot = self::plotNow(self::storedPlot($state, $key), $key, $here, $nowMs, $rules);
            if ($plot !== null) {
                $patches[] = ['key' => self::BACK . $key, 'rx' => $rx, 'plot' => $plot];
            }
        }
        $mine = [];
        foreach (self::placeKeyed($uses, 'yard') as $what => $n) {
            [$verb, $thing] = explode(':', $what, 2);
            $mine[$verb . ':' . self::BACK . $thing] = $n;
        }
        $cult = $saved?->systems?->features?->homes?->backYard ?? null;
        return [
            'place' => 'yard',
            'cult' => is_object($cult) ? $cult : (object) [],
            'patches' => $patches,
            // #1258: the house's ground floor herd, which keeps to the back yard (G1225), named "b:…".
            'animals' => self::animalView(self::livingRows($state, $here), self::BACK, $here),
            // Austin 2026-11-28 (as Glitch): Magic Sticks and Remote Herdkeeping's machines work in the house and
            // its back yard too, so a guest there sees them as on the home street (RH_HOME_INT's ground floor).
            'sticks' => self::stickRows($saved, self::INTERIOR),
            'machines' => self::machineRows($saved, self::INTERIOR),
            'rocks' => $rocks,
            'nodes' => $nodes,
            'mine' => (object) $mine,
        ];
    }

    /**
     * #1258: the owner's animals in their treehouse or apartment as they stand now (place
     * 'treehouse' or 'apartment', or "treehouse:1" for one past the first), named "t:…" or "p:…" ("t1:…"), and my uses
     * of them today (`mine`).
     * #1820: and a treehouse yard's Patches as `trees` ("t:patch:0"), as they stand now with the acts still
     * waiting for the owner's game, for their trees' verbs. A page from before that reads no `trees` and draws
     * them to look at (Neighbours::livePlots), so they are not in `patches`. W148: an apartment's Patches the same
     * ($bog: a Bottletree apartment, whose are in its root cellar). Nothing else of those places is a visitor's to use here: no rocks or nodes, and no sticks or machines (they work only in a home location,
     * js/animal-husbandry.js herdHomeKey).
     *
     * @param array<string, int> $uses every use of mine at this home today (usesOf)
     * @param list<array<string, mixed>> $waiting every waiting act at this home
     * @return array<string, mixed>
     */
    public static function placeAnimalsView(?object $saved, string $place, array $uses, array $waiting = [], ?int $nowMs = null, bool $bog = false): array
    {
        $prefix = (string) self::prefixOf($place);
        $nowMs ??= (int) floor(microtime(true) * 1000);
        $state = self::placeState($saved, $place, $bog);
        $here = self::placeRows($waiting, $place);
        $rules = self::rules();
        $trees = [];
        foreach (array_slice(self::patchItems($state), 0, self::TREE_YARD_PATCHES, true) as $key => $rx) {
            $plot = self::plotNow(self::storedPlot($state, $key), $key, $here, $nowMs, $rules);
            if ($plot !== null) {
                $trees[] = ['key' => $prefix . $key, 'rx' => $rx, 'plot' => $plot];
            }
        }
        // #1851: rocks and resource nodes cultivated in an apartment cellar or treehouse yard (e.g. Dirt Pile).
        $rocks = [];
        foreach (self::homeRocks($rules, $state) as $r) {
            if (!self::worn($rules, $state, $here, $r['item'], $nowMs)) {
                $rocks[] = ['id' => $prefix . $r['id'], 'classId' => $r['classId'], 'rx' => $r['rx'], 'rock' => self::rockNow($rules, $state, $here, $r, $nowMs)];
            }
        }
        $nodes = [];
        foreach (self::homeNodes($rules, $state, $nowMs) as $n) {
            if (!self::worn($rules, $state, $here, $n['item'], $nowMs)) {
                $node = self::nodeNow($rules, $state, $here, $n, $nowMs);
                if ($n['cls'] === 'npc_firefly' && $node['units'] < 1) {
                    $node += ['depleted' => true, 'respawnAt' => $node['regrowAt']];
                }
                $nodes[] = ['id' => $prefix . $n['id'], 'classTsid' => $n['classTsid'], 'rx' => $n['rx'], 'dy' => $n['dy'], 'node' => $node];
            }
        }
        $mine = [];
        foreach (self::placeKeyed($uses, $place) as $what => $n) {
            [$verb, $thing] = explode(':', $what, 2);
            $mine[$verb . ':' . $prefix . $thing] = $n;
        }
        $tsid = (string) self::tsidOf($place);
        return [
            'place' => $place,
            'cult' => $state?->systems?->features?->homes?->cult ?? (object) [],
            'patches' => [],
            'trees' => $trees,
            'animals' => self::animalView(self::livingRows($state, $here), $prefix, $here),
            'sticks' => self::stickRows($saved, $tsid),
            'machines' => self::machineRows($saved, $tsid),
            'rocks' => $rocks,
            'nodes' => $nodes,
            'mine' => (object) $mine,
        ];
    }

    /**
     * W147: the life a Chicken or Butterfly has left, the acts still waiting for the owner's game counted (null for any
     * other animal). `lifeSince` is the game's mark that it counts this one's life: without it (every animal from
     * before) the life is whole. The act that ended it is 0; short of that one, what waits never brings it under 1.
     *
     * @param list<array<string, mixed>> $waiting that place's waiting acts, named bare
     */
    public static function lifeOf(object $row, array $waiting): ?int
    {
        $whole = self::LIFE[$row->classId ?? ''] ?? null;
        if ($whole === null) {
            return null;
        }
        $s = is_object($row->state ?? null) ? $row->state : (object) [];
        $life = ($s->lifeSince ?? null) === 1 && is_numeric($s->lifePoints ?? null) ? max(1, min($whole, (int) $s->lifePoints)) : $whole;
        foreach ($waiting as $w) {
            if ((string) $w['kind'] !== 'animal' || (string) $w['target'] !== $row->id) {
                continue;
            }
            if (($w['what'] ?? null) === self::ASCEND) {
                return 0;
            }
            $verb = (string) $w['verb'];
            $life = $verb === 'sing_to' ? min($whole, $life + 1) : max(1, $life - (self::LIFE_COST[$verb] ?? 0));
        }
        return $life;
    }

    /** The owner's animals but those a visitor's act has seen off already (W147). */
    public static function livingRows(?object $state, array $waiting): array
    {
        return array_values(array_filter(self::animalRows($state), static fn (object $r): bool => self::lifeOf($r, $waiting) !== 0));
    }

    /** #1851: whether an apartment cellar or treehouse yard holds live rocks or resource nodes. */
    public static function hasRoomStock(?object $saved, int $n = 0, string $kind = 'treehouse', bool $bog = false): bool
    {
        $state = self::placeState($saved, HomeKinds::placeOf($kind, $n), $bog);
        if ($state === null) {
            return false;
        }
        $rules = self::rules();
        return self::homeRocks($rules, $state) !== [] || self::homeNodes($rules, $state, (int) floor(microtime(true) * 1000)) !== [];
    }

    /**
     * Animal rows as a visitor is sent them: id (with the place's prefix), class, where it stands, its
     * own spot (ticket 99: the middle of its walk, the game's js/yard-wander.js) and its state.
     * #1909: replays waiting `pet` acts onto Piggy mood so a refresh after petting keeps the Piggy nibblable.
     *
     * @param list<object> $rows animalRows
     * @param list<array<string, mixed>> $waiting that place's waiting acts, named bare
     * @return list<array<string, mixed>>
     */
    public static function animalView(array $rows, string $prefix, array $waiting = []): array
    {
        $out = [];
        foreach ($rows as $row) {
            $x = is_numeric($row->x ?? null) ? (int) $row->x : 0;
            $homeX = is_numeric($row->homeX ?? null) ? (int) $row->homeX : $x;
            $st = is_object($row->state ?? null) ? clone $row->state : (object) [];
            if (($row->classId ?? '') === 'npc_piggy' && $waiting !== []) {
                foreach ($waiting as $w) {
                    if ((string) ($w['kind'] ?? '') === 'animal' && (string) ($w['target'] ?? '') === (string) $row->id && (string) ($w['verb'] ?? '') === 'pet') {
                        $st->mood = min(2, max(0, (int) ($st->mood ?? 1)) + 1);
                        $st->hasBeenPetted = 1;
                    }
                }
            }
            $item = ['id' => $prefix . $row->id, 'classId' => $row->classId, 'x' => $x, 'homeX' => $homeX, 'state' => $st];
            if (is_numeric($row->homeY ?? null)) {
                $item['homeY'] = (int) $row->homeY;
            }
            $out[] = $item;
        }
        return $out;
    }

    /** What names a thing in that place ('yard', 'treehouse', "apartment:1"), or null for the street or no such place. */
    public static function prefixOf(string $place): ?string
    {
        $at = self::homeAt($place);
        return $place === 'yard' ? self::BACK : ($at === null ? null : HomeKinds::things($at['kind'], $at['room']));
    }

    /** The save's key for that place's world ("apartment:1": RH_HOME_APT_1), or null for the street or no such place. */
    public static function tsidOf(string $place): ?string
    {
        $at = self::homeAt($place);
        return $place === 'yard' ? self::INTERIOR : ($at === null ? null : HomeKinds::scene($at['kind'], $at['room']));
    }

    /** The home a place here names, of those apart from the house (its back yard is 'yard' here), or null. @return array{kind: string, room: int}|null */
    private static function homeAt(string $place): ?array
    {
        $at = HomeKinds::read($place);
        return $at === null || $at['kind'] === HomeKinds::HOUSE ? null : $at;
    }

    /**
     * G1018: 'yard' for a thing in the back yard ("b:…"), #1258 'treehouse' ("t:…") or 'apartment' ("p:…"), #1746 one
     * past the first ("t1:…": "treehouse:1", "m1:…": "model:1"), else 'street' (whose rules know no id with a prefix).
     */
    public static function placeOf(string $id): string
    {
        $at = HomeKinds::ofThing($id);
        return match ($at['kind'] ?? null) {
            null => 'street',
            HomeKinds::HOUSE => 'yard',
            default => HomeKinds::placeOf($at['kind'], $at['room']),
        };
    }

    /** A thing's id without its place's prefix. */
    public static function bare(string $id): string
    {
        $place = self::placeOf($id);
        return $place === 'street' ? $id : substr($id, strlen((string) self::prefixOf($place)));
    }

    /**
     * G1018: the owner's save as one yard's rules read it. The street: as it is. The back yard: its
     * cultivations (homes.backYard) where the street's are read (homes.cult) and its world slots
     * (RH_HOME_INT: rocks, resource nodes, Patches) where the street's are (RH_HOME_EXT), the home
     * and the applied acts as they are; no animals (backYardView reads the house's sticks and
     * Remote Herdkeeping machines from the whole save). A treehouse (#1820): its yard's cultivations
     * and its Patches' slot, for its trees (its rocks and nodes are no visitor's: validId); an apartment
     * (W148) the same, its balcony's or, with $bog, its root cellar's.
     */
    public static function placeState(?object $state, string $place, bool $bog = false): ?object
    {
        $tsid = self::tsidOf($place);
        if ($tsid === null || $state === null) {
            return $state;
        }
        $features = $state->systems->features ?? null;
        // #1258: the place's herd, as the street's is kept (the house's: its ground floor, the back yard's).
        $herd = $state->world->streets->{$tsid}->features->{'animal-husbandry'}->animals ?? [];
        $herd = array_values(array_filter(is_array($herd) ? $herd : [], static fn (mixed $r): bool => is_object($r) && self::groundFloor($r)));
        if ($place !== 'yard') {
            $slots = (object) ['features' => (object) ['animal-husbandry' => (object) ['animals' => $herd]]];
            $yard = self::roomYard($state, $place, $bog);
            if ($yard !== null) {
                $roomStreet = $state->world->streets->{$tsid} ?? null;
                $slots->features->patches = $roomStreet->features->patches ?? null;
                // #1851: copy cultivated rocks and resource nodes (e.g. Dirt Pile in a Bog apartment cellar).
                if (is_object($roomStreet) && isset($roomStreet->rocks)) {
                    $slots->rocks = $roomStreet->rocks;
                }
                if (is_object($roomStreet->features ?? null) && isset($roomStreet->features->{'resource-nodes'})) {
                    $slots->features->{'resource-nodes'} = $roomStreet->features->{'resource-nodes'};
                }
            }
            return (object) [
                'place' => $place,
                'systems' => (object) [
                    'home' => $state->systems->home ?? null,
                    'features' => (object) [
                        'homes' => (object) ['cult' => $yard ?? (object) ['items' => []]],
                        self::SLICE => is_object($features) ? ($features->{self::SLICE} ?? null) : null,
                    ],
                ],
                'world' => (object) ['streets' => (object) [self::STREET => $slots]],
                'player' => $state->player ?? null,
            ];
        }
        $features = $state->systems->features ?? null;
        $back = is_object($features) ? ($features->homes->backYard ?? null) : null;
        $inside = $state->world->streets->{self::INTERIOR} ?? null;
        $slots = (object) [];
        foreach (['rocks', 'features'] as $k) {
            if (is_object($inside) && isset($inside->{$k})) {
                $slots->{$k} = $inside->{$k};
            }
        }
        if (is_object($slots->features ?? null)) {
            $f = (object) [];
            foreach (['resource-nodes', 'patches'] as $k) {
                if (isset($slots->features->{$k})) {
                    $f->{$k} = $slots->features->{$k};
                }
            }
            $slots->features = $f;
        }
        if ($herd !== []) {
            $slots->features ??= (object) [];
            $slots->features->{'animal-husbandry'} = (object) ['animals' => $herd];
        }
        return (object) [
            'place' => 'yard',
            'systems' => (object) [
                'home' => $state->systems->home ?? null,
                'features' => (object) [
                    'homes' => (object) ['cult' => is_object($back) ? $back : (object) ['items' => []]],
                    self::SLICE => is_object($features) ? ($features->{self::SLICE} ?? null) : null,
                ],
            ],
            'world' => (object) ['streets' => (object) [self::STREET => $slots]],
            'player' => $state->player ?? null,
        ];
    }

    /**
     * #1820: the yard a treehouse's save keeps (homes.treehouse.yard, "treehouse:1" homes.treehouseRooms.1.yard); W148: an
     * apartment's, its balcony or ($bog) its root cellar (homes.apartment, homes.apartmentRooms.1); a model home's
     * (homes.modelRooms.1.yard). Null for any other place or none kept.
     */
    private static function roomYard(?object $state, string $place, bool $bog): ?object
    {
        $homes = $state?->systems?->features?->homes ?? null;
        $at = self::homeAt($place);
        if (!is_object($homes) || $at === null) {
            return null;
        }
        $yard = HomeKinds::savedRoom($homes, $at['kind'], $at['room'])?->{match ($at['kind']) {
            HomeKinds::APARTMENT => $bog ? 'bogCellar' : 'balcony',
            default => 'yard',
        }} ?? null;
        return is_object($yard) ? $yard : null;
    }

    /** W148: whether a place is a Bottletree apartment (its Patches are in its root cellar, not on a balcony). */
    private static function bogAt(Seams $minn, int $owner, string $place): bool
    {
        [$kind, $n] = explode(':', $place) + [1 => '0'];
        return $kind === 'apartment' && Quarter::isBogApartment($minn, $owner, (int) $n);
    }

    /** G1018: the waiting acts on one yard's things, named as that yard's rules know them (bare). */
    public static function placeRows(array $rows, string $place): array
    {
        $out = [];
        foreach ($rows as $r) {
            $target = (string) ($r['target'] ?? '');
            if (self::placeOf($target) === $place) {
                $r['target'] = self::bare($target);
                $out[] = $r;
            }
        }
        return $out;
    }

    /** G1018: "<verb>:<id>" counts of one yard's things, bare. */
    public static function placeKeyed(array $keyed, string $place): array
    {
        $out = [];
        foreach ($keyed as $what => $n) {
            $parts = explode(':', (string) $what, 2);
            if (count($parts) === 2 && self::placeOf($parts[1]) === $place) {
                $out[$parts[0] . ':' . self::bare($parts[1])] = $n;
            }
        }
        return $out;
    }

    public static function validId(mixed $kind, mixed $id): bool
    {
        if (!is_string($id) || strlen($id) > self::TARGET_MAX) {
            return false;
        }
        // G1018: the back yard's rocks, nodes and Patches; #1258: its animals, and the treehouse's and
        // the apartment's; #1820, W148: the Patches of either and their trees. One prefix, never two.
        $place = self::placeOf($id);
        if ($place !== 'street') {
            $rest = self::bare($id);
            return self::placeOf($rest) === 'street' && self::validId($kind, $rest);
        }
        return match ($kind) {
            'animal' => preg_match('/^a\d{1,6}$/', $id) === 1,
            'rock' => preg_match('/^rock:\d{1,2}$/', $id) === 1,
            'node' => preg_match('/^node:[a-z][a-z0-9_]{2,19}:\d{1,2}$/', $id) === 1,
            default => preg_match('/^patch(_dark)?:\d{1,2}$/', $id) === 1,
        };
    }

    /**
     * Whether the act may happen now, and what it does: the pool key, the
     * fruit it takes off the owner's tree, the items the visitor's game will
     * show. A refusal is ['why' => …, 'text' => …].
     *
     * @param array<string, int> $uses "<verb>:<id>" => the visitor's uses today
     * @param list<string> $skills the visitor's learned skills
     * @param array<string, int> $careAt "<pet|water>:<id>" => ms of the visitor's last one (careOf)
     * @return array<string, mixed>
     */
    public static function judge(array $rules, ?object $state, array $waiting, array $uses, array $skills, string $kind, string $id, string $verb, int $nowMs, array $careAt = []): array
    {
        if ($kind === 'animal') {
            $row = null;
            foreach (self::animalRows($state) as $r) {
                if ($r->id === $id) {
                    $row = $r;
                }
            }
            if ($row === null || !in_array($verb, self::ANIMAL_VERBS[$row->classId] ?? [], true)) {
                return ['why' => 'gone', 'text' => self::TEXT_GONE];
            }
            $life = self::lifeOf($row, $waiting);
            if ($life !== null && $life <= 0) {
                return ['why' => 'gone', 'text' => self::TEXT_GONE];
            }
            if ($row->classId === 'npc_butterfly' && $verb === 'sing_to') {
                $used = $uses[$verb . ':' . $id] ?? 0;
                if ($used >= 1) {
                    return ['why' => 'limit', 'text' => 'You already sang to this Butterfly enough today.'];
                }
                return ['pool' => '', 'got' => []];
            }
            $rank = self::akRank($skills);
            $pkg = $rules['ak'][$row->classId . ':' . $verb][$rank] ?? ['l' => 1, 'b' => 0];
            $used = $uses[$verb . ':' . $id] ?? 0;
            if ($used >= (int) $pkg['l']) {
                $l = (int) $pkg['l'];
                return ['why' => 'limit', 'text' => 'You can only ' . $verb . ' this ' . self::LABELS[$row->classId] . ' ' . $l . ' ' . ($l === 1 ? 'time' : 'times') . ' per game day.'];
            }
            if ($verb === 'nibble' && $rank < self::AK_NO_WARMUP && ($uses['pet:' . $id] ?? 0) < 1) {
                return ['why' => 'warmup', 'text' => self::TEXT_NEEDS_PET];
            }
            if ($verb === 'milk' && $rank < self::AK_NO_WARMUP && ($uses['massage:' . $id] ?? 0) < 1) {
                return ['why' => 'warmup', 'text' => self::TEXT_NEEDS_MASSAGE];
            }
            $item = $rules['akItems'][$row->classId . ':' . $verb] ?? null;
            $got = is_string($item) && (int) $pkg['b'] > 0 ? [$item => (int) $pkg['b']] : [];
            $ends = $life !== null && isset(self::LIFE_COST[$verb]) && $life - self::LIFE_COST[$verb] <= 0;
            return ['pool' => $row->classId . ':' . $verb, 'got' => $got] + ($ends ? ['ascend' => true] : []);
        }
        $plot = self::plotNow(self::storedPlot($state, $id), $id, $waiting, $nowMs, $rules);
        if ($plot === null || !array_key_exists($id, self::patchItems($state))) {
            return ['why' => 'gone', 'text' => self::TEXT_GONE];
        }
        $stage = (string) ($plot->stage ?? 'dirty');
        // #1820, W148: a treehouse's, an apartment's and a model home's Patches are their owner's to dig, tend and plant; a Quarter lot house back yard (`lot:n`) matches the starter back yard.
        $homeAt = self::homeAt((string) ($state?->place ?? ''));
        if ($kind === 'plot' && $homeAt !== null && $homeAt['kind'] !== HomeKinds::LOT && !in_array($verb, self::TREEHOUSE_PLOT_VERBS, true)) {
            return ['why' => 'owner', 'text' => self::TEXT_BLOCKED];
        }
        if ($kind === 'plot') {
            if (!in_array($verb, self::PLOT_VERBS, true) || $stage === 'tree' || $stage === 'dead') {
                return ['why' => 'gone', 'text' => self::TEXT_GONE];
            }
            if ($verb === 'pet') {
                if ($stage !== 'seedling') {
                    return ['why' => 'gone', 'text' => self::TEXT_GONE];
                }
                return (int) ($plot->seedling->petted ?? 0) >= (int) $rules['seedling']['pets'] ? ['why' => 'petted', 'text' => self::TEXT_PET_NO_MORE] : ['pool' => 'patch_seedling:pet'];
            }
            if ($verb === 'plant') {
                return match ($stage) {
                    'seedling' => ['why' => 'stage', 'text' => self::TEXT_PLANTED],
                    'dirty' => ['why' => 'stage', 'text' => self::TEXT_MESSY],
                    'dug' => ['why' => 'stage', 'text' => self::TEXT_HOLE],
                    default => ['pool' => 'patch:plant'],
                };
            }
            if ($verb === 'tend') {
                return $stage === 'dirty' ? ['pool' => 'patch:tend'] : ['why' => 'stage', 'text' => self::TEXT_NO_TEND];
            }
            if ($stage === 'seedling') {
                return ['why' => 'stage', 'text' => self::TEXT_SEEDLING];
            }
            if ($stage === 'dug') {
                return ['why' => 'stage', 'text' => self::TEXT_DUG];
            }
            return ['pool' => 'patch:dig', 'got' => ['earth' => self::digEarth($rules, $skills)]];
        }
        $tree = $plot->tree ?? null;
        if ($stage !== 'tree' || !is_object($tree) || !is_object($tree->state ?? null)) {
            return ['why' => 'gone', 'text' => self::TEXT_GONE];
        }
        $wood = ($tree->classId ?? '') === 'wood_tree';
        if (!in_array($verb, $wood ? self::WOOD_VERBS : self::TREE_VERBS, true)) {
            return ['why' => 'gone', 'text' => self::TEXT_GONE];
        }
        $s = $tree->state;
        $poolKey = ($wood ? 'wood_tree:' : 'trant:') . $verb;
        if ($wood && ($verb === 'pet' || $verb === 'water')) {
            // wood_tree.js canPet / canWater 614-640: this visitor's own 5-minute clock, refused 525 / 564.
            // A pet before the tree grew was its Seedling's (the same mark), not this tree's.
            $at = (int) ($careAt[$verb . ':' . $id] ?? 0);
            if ($at > 0 && $at >= (int) ($tree->grownAt ?? 0) && $nowMs - $at < self::WOOD_CARE_MS) {
                return ['why' => 'tended', 'text' => $verb === 'pet' ? self::TEXT_WOOD_PETTED : self::TEXT_WOOD_WATERED];
            }
            return ['pool' => $poolKey];
        }
        if ($verb === 'pet') {
            return ($s->petted ?? false) === true ? ['why' => 'tended', 'text' => self::TEXT_PETTED] : ['pool' => $poolKey];
        }
        if ($verb === 'water') {
            return ($s->watered ?? false) === true ? ['why' => 'tended', 'text' => self::TEXT_WATERED] : ['pool' => $poolKey];
        }
        if ($wood) {
            // wood_tree.js doHarvest: once a game day per player (canHarvest 586-612), Planks by maturity (plankProdMap 880-887).
            $m = (int) ($s->maturity ?? 0);
            if ($m < 1) {
                return ['why' => 'gone', 'text' => self::TEXT_GONE];
            }
            if (($uses['harvest:' . $id] ?? 0) >= 1) {
                return ['why' => 'limit', 'text' => self::TEXT_WOOD_DAILY];
            }
            $map = ($s->enchanted ?? false) === true ? $rules['wood']['enchanted'] : $rules['wood']['planks'];
            return ['pool' => $poolKey, 'got' => ['plank' => (int) $map[min(6, $m) - 1]]];
        }
        $arbor = self::arbor($rules, $skills);
        if ((int) ($s->maturity ?? 0) < 3) {
            return ['why' => 'small', 'text' => self::TEXT_SMALL];
        }
        $fruit = max(0, (int) ($s->fruitCount ?? 0));
        if ($fruit <= 0) {
            return ['why' => 'empty', 'text' => self::TEXT_NOTHING];
        }
        $l = (int) $arbor['l'];
        if (($uses['harvest:' . $id] ?? 0) >= $l) {
            return ['why' => 'limit', 'text' => 'You can only harvest from each tree ' . $l . ' ' . ($l === 1 ? 'time' : 'times') . ' per game day.'];
        }
        $took = min((int) $arbor['b'], $fruit);
        $class = $rules['fruit'][(string) ($tree->classId ?? '')] ?? null;
        return ['pool' => $poolKey, 'took' => $took, 'got' => is_string($class) ? [$class => $took] : []];
    }

    /**
     * A plot as it stands at now: the stored one (a copy), a trant's day's
     * tending flags gone when the owner's game has not turned the day over (a
     * Wood Tree's care has no day: woodState, woodCare), then each
     * waiting act on it in turn, a tended or dug Patch going back to weeds
     * when its time is up (patch.js onRegrowTimer / onFillTimer), and a
     * Seedling petted three times growing into its tree when its least time is
     * up (report #200: growTree below), so its tree takes a visitor's pet and
     * water before the owner's game has come back to grow it.
     */
    public static function plotNow(?object $stored, string $key, array $waiting, int $nowMs, array $rules): ?object
    {
        if ($stored === null) {
            return null;
        }
        $plot = json_decode((string) json_encode($stored), false);
        $dayStartOf = static fn (int $ms): int => HomePool::GAME_EPOCH_MS + HomePool::dayOf($ms) * HomePool::GAME_DAY_MS;
        $dayStart = $dayStartOf($nowMs);
        $s = is_object($plot->tree ?? null) && is_object($plot->tree->state ?? null) ? $plot->tree->state : null;
        $resetAt = (int) ($plot->tree->resetAt ?? 0);
        $resetDay = $resetAt > 0 ? $dayStartOf($resetAt) : 0;
        if ($s !== null && ($plot->tree->classId ?? '') === 'wood_tree') {
            self::woodState($s);
        }
        $pets = (int) $rules['seedling']['pets'];
        foreach ($waiting as $w) {
            if ((string) $w['target'] !== $key || (string) $w['kind'] === 'animal') {
                continue;
            }
            $at = (int) $w['at_ms'];
            self::regrow($plot, $at);
            if (self::growTree($plot, $at, $rules)) {
                $s = $plot->tree->state;
                $resetAt = (int) ($plot->tree->resetAt ?? $at);
                $resetDay = $resetAt > 0 ? $dayStartOf($resetAt) : 0;
            }
            $verb = (string) $w['verb'];
            if ((string) $w['kind'] === 'plot') {
                if ($verb === 'pet') {
                    if (($plot->stage ?? '') === 'seedling' && is_object($plot->seedling ?? null)) {
                        $was = (int) ($plot->seedling->petted ?? 0);
                        $plot->seedling->petted = min($pets, $was + 1);
                        // onPetted: the third pet sets the grow level of the planter's card (the game's applyYardAct).
                        if ($was < $pets && $plot->seedling->petted === $pets) {
                            $plot->seedling->thirdPetAt = $at;
                            $plot->seedling->growLevel = (int) ($plot->seedling->upgradeGrowLevel ?? 0);
                        }
                    }
                    if (self::growTree($plot, $at, $rules)) {
                        $s = $plot->tree->state;
                        $resetAt = (int) ($plot->tree->resetAt ?? $at);
                        $resetDay = $resetAt > 0 ? $dayStartOf($resetAt) : 0;
                    }
                    continue;
                }
                if ($verb === 'plant') {
                    [$bean, $card] = array_pad(explode(':', (string) ($w['what'] ?? '')), 2, '');
                    if (($plot->stage ?? '') === 'clean' && isset($rules['beans'][$bean])) {
                        // plantBean: the planter's grow card sets its least time and grow level (patch_seedling.js setTimers 218-226).
                        $grow = $rules['seedling']['grow'][$card] ?? null;
                        $plot->stage = 'seedling';
                        $plot->dueAt = 0;
                        $plot->since = $at;
                        $plot->seedling = (object) [
                            'trantClass' => $rules['beans'][$bean], 'beanClass' => $bean, 'plantedAt' => $at,
                            'minAt' => $at + (int) ($grow['minMs'] ?? $rules['seedling']['minMs']), 'maxAt' => $at + (int) $rules['seedling']['maxMs'],
                            'upgradeGrowLevel' => (int) ($grow['level'] ?? 0), 'petted' => 0, 'petters' => 0, 'growLevel' => 0, 'thirdPetAt' => 0,
                        ];
                    }
                    continue;
                }
                if ($verb === 'tend' && ($plot->stage ?? '') === 'dirty') {
                    $plot->stage = 'clean';
                    $plot->dueAt = $at + (int) $rules['soil']['cleanRegrowMs'];
                } elseif ($verb === 'dig' && in_array($plot->stage ?? '', ['dirty', 'clean'], true)) {
                    $plot->stage = 'dug';
                    $plot->dueAt = $at + (int) $rules['soil']['dugFillMs'];
                }
                $plot->since = $at;
                continue;
            }
            if ($s === null) {
                continue;
            }
            if (($verb === 'pet' || $verb === 'water') && ($plot->tree->classId ?? '') === 'wood_tree') {
                // The owner's game applies it the same way (js/yard-verbs-mp.js applyTreeAct, noteWoodCare own: false).
                self::woodCare($s, $verb, $at);
            } elseif ($verb === 'pet' || $verb === 'water') {
                // #1909: mirror js/yard-verbs-mp.js applyTreeAct — replay living-trant pet+water cycles across
                // days, incrementing health and running trantFruitCycle when both land on the same game day.
                $actDay = $dayStartOf($at);
                if ($actDay < $resetDay) {
                    continue;
                }
                if ($actDay > $resetDay) {
                    $s->petted = false;
                    $s->watered = false;
                    $resetDay = $actDay;
                    // Only a turned day moves it: a tree that grew or turned later this same day keeps its time.
                    $plot->tree->resetAt = $actDay;
                    $resetAt = $actDay;
                }
                $flag = $verb === 'pet' ? 'petted' : 'watered';
                if (!($s->{$flag} ?? false)) {
                    $s->{$flag} = true;
                    if (($s->petted ?? false) && ($s->watered ?? false)) {
                        $s->health = max(1, min(10, (int) ($s->health ?? 5) + 1));
                        self::trantFruitCycle($s, (string) ($plot->tree->classId ?? ''), $rules);
                    }
                }
            } elseif ($verb === 'harvest' && ($plot->tree->classId ?? '') === 'wood_tree') {
                // wood_tree.js 744-764: a maturity off every second harvest, at once at 2 or less.
                $m = (int) ($s->maturity ?? 0);
                if ($m > 0 && ($m <= 2 || (int) ($s->harvestCount ?? 0) !== 0)) {
                    $s->maturity = $m - 1;
                    $s->harvestCount = 0;
                } elseif ($m > 0) {
                    $s->harvestCount = 1;
                }
            } elseif ($verb === 'harvest') {
                $s->fruitCount = max(0, (int) ($s->fruitCount ?? 0) - (int) $w['took']);
            }
        }
        if ($s !== null && ($plot->tree->classId ?? '') !== 'wood_tree' && $resetDay < $dayStart) {
            $s->petted = false;
            $s->watered = false;
        }
        self::regrow($plot, $nowMs);
        self::growTree($plot, $nowMs, $rules);
        return $plot;
    }

    /** #1909: js/trant-care.js trantFruitCycle — refresh capacity and regrow fruit for maturity/health. */
    private static function trantFruitCycle(object $s, string $class, array $rules): void
    {
        $t = $rules['trants'][$class] ?? null;
        if (!is_array($t)) {
            return;
        }
        $m = max(1, min(10, (int) ($s->maturity ?? 1)));
        $h = max(1, min(10, (int) ($s->health ?? 1)));
        $cap = (int) ($t['cap'][$m - 1][$h - 1] ?? 0);
        $prod = max(0, (int) ($t['prod'][$m - 1][$h - 1] ?? 0));
        $s->fruitCapacity = $cap;
        $before = min($cap, max(0, (int) ($s->fruitCount ?? 0)));
        $s->fruitCount = min($cap, $before + $prod);
    }

    /**
     * The game's js/woodcutting.js ensureWoodTreeState for what a visitor's
     * care reads: maturity (6 when missing), the care counts, the petted and
     * watered marks and when they clear. Marks left from the daily model (both
     * set, no clearing time) clear, so nothing blocks the next pet or water.
     */
    public static function woodState(object $s): object
    {
        $whole = static function (object $s, string $k, int $fallback, int $min, int $max): int {
            if (!property_exists($s, $k)) {
                return max($min, min($max, $fallback));
            }
            $v = $s->{$k};
            $n = match (true) {
                $v === null => 0,
                is_bool($v) => (int) $v,
                is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) => is_finite((float) $v) ? (int) floor((float) $v) : $fallback,
                default => $fallback,
            };
            return max($min, min($max, $n));
        };
        $s->maturity = $whole($s, 'maturity', 6, 0, 6);
        $s->carePets = $whole($s, 'carePets', 0, 0, 999999);
        $s->careWaters = $whole($s, 'careWaters', 0, 0, 999999);
        $s->petted = ($s->petted ?? false) === true;
        $s->watered = ($s->watered ?? false) === true;
        $reset = is_numeric($s->needsResetAt ?? null) ? (int) floor((float) $s->needsResetAt) : 0;
        $s->needsResetAt = $reset > 0 ? $reset : 0;
        if ($s->petted && $s->watered && $s->needsResetAt === 0) {
            $s->petted = false;
            $s->watered = false;
        }
        return $s;
    }

    /**
     * Someone's pet or water landing on a Wood Tree at $at (ms), the game's
     * js/woodcutting.js noteWoodCare with own false (wood_tree.js
     * onTendComplete 955-1010): it counts (petted_count / watered_count) and
     * marks the tree; once a tending finds both marks set they clear 10
     * minutes on (1002-1003, onNeedsReset 904-909), and when both counts reach
     * maturityMap[m-1] the tree grows one maturity and the counts start over
     * (1005-1007, plusMaturity 1091-1095). 'grew', true (counted) or false (a
     * cleared tree).
     */
    public static function woodCare(object $s, string $verb, int $at): string|bool
    {
        self::woodState($s);
        if (($verb !== 'pet' && $verb !== 'water') || $s->maturity <= 0) {
            return false;
        }
        if ($s->needsResetAt > 0 && $at >= $s->needsResetAt) {
            $s->petted = false;
            $s->watered = false;
            $s->needsResetAt = 0;
        }
        if ($verb === 'pet') {
            $s->carePets += 1;
            $s->petted = true;
        } else {
            $s->careWaters += 1;
            $s->watered = true;
        }
        if (!($s->petted && $s->watered)) {
            return true;
        }
        $s->needsResetAt = $at + self::WOOD_RESET_MS;
        if ($s->maturity < 6) {
            $need = self::WOOD_MATURITY_MAP[$s->maturity - 1];
            if ($s->carePets >= $need && $s->careWaters >= $need) {
                $s->maturity += 1;
                $s->harvestCount = 0;
                $s->carePets = 0;
                $s->careWaters = 0;
                return 'grew';
            }
        }
        return true;
    }

    /**
     * Report #200: a Seedling petted three times grows into its tree at
     * max(least time, third pet), unless that is past its most time (the
     * game's js/patches.js tickPlot and growTree, patch_seedling.js
     * onMinTimePassed / growUp). The tree is the one the owner's game grows
     * then: maturity the grow level (1 without a card), health 7, no fruit
     * yet, untended; the game fills in the rest (js/yard-verbs-mp.js
     * visitorTreeState). True when it grew.
     */
    private static function growTree(object $plot, int $at, array $rules): bool
    {
        $seed = $plot->seedling ?? null;
        if (($plot->stage ?? '') !== 'seedling' || !is_object($seed) || (int) ($seed->petted ?? 0) < (int) $rules['seedling']['pets']) {
            return false;
        }
        $class = is_string($seed->trantClass ?? null) ? $seed->trantClass : '';
        $min = is_numeric($seed->minAt ?? null) ? (int) $seed->minAt : 0;
        if ($class === '' || $min <= 0) {
            return false;
        }
        $ready = max($min, is_numeric($seed->thirdPetAt ?? null) ? (int) $seed->thirdPetAt : 0);
        $max = is_numeric($seed->maxAt ?? null) && (int) $seed->maxAt > 0 ? (int) $seed->maxAt : PHP_INT_MAX;
        if ($ready > $at || $ready > $max) {
            return false;
        }
        $level = is_numeric($seed->growLevel ?? null) ? (int) $seed->growLevel : 0;
        $maturity = $level > 0 ? $level : 1;
        $state = $class === 'wood_tree'
            ? (object) ['maturity' => min(6, $maturity), 'harvestCount' => 0, 'harvestedToday' => false, 'totalHarvests' => 0, 'petted' => false, 'watered' => false]
            : (object) ['classTsid' => $class, 'maturity' => $maturity, 'health' => is_numeric($seed->health ?? null) && (int) $seed->health > 0 ? (int) $seed->health : 7, 'fruitCount' => 0, 'harvestsToday' => 0, 'petted' => false, 'watered' => false];
        $plot->stage = 'tree';
        $plot->since = $ready;
        $plot->dueAt = 0;
        $plot->seedling = null;
        $plot->tree = (object) ['classId' => $class, 'state' => $state, 'grownAt' => $ready, 'lastCycleAt' => $ready, 'resetAt' => $ready];
        return true;
    }

    private static function regrow(object $plot, int $at): void
    {
        $stage = $plot->stage ?? 'dirty';
        $due = is_numeric($plot->dueAt ?? null) ? (int) $plot->dueAt : 0;
        if (($stage === 'clean' || $stage === 'dug') && $due > 0 && $at >= $due) {
            $plot->stage = 'dirty';
            $plot->since = $due;
            $plot->dueAt = 0;
        }
    }

    // —— Rocks and resource nodes (MPVISIT; game js/yard-stock-mp.js) ——

    /**
     * Whether a visitor's mining swing or node verb may happen now, and what it
     * does: the pool key (a rock pays only when the swing mines it out), the
     * chunks a swing takes ("took", rolled here), the items credited. A refusal
     * is ['why' => …, 'text' => …].
     *
     * @param array<string, int> $uses "<verb>:<id>" => the visitor's uses today
     * @param list<string> $upgrades the visitor's imagination upgrades (daily limits)
     * @param callable(int, int): int $roll random_int
     * @param array{bonus?: int, items?: int, class?: string, loam?: bool, started?: int} $help the home crew's help
     *        (G947: the realtime server's home_crew.go, cleaned by crewHelp): a rock's bonus chunks
     *        come off the rock with the swing's own and are credited (include/mining.js 327-383: "the
     *        whole take"; "took" is the whole, "help" the bonus); a Dirt Pile's bonus items are credited,
     *        Loam when the crew's chance came up, the dig's own yield too (dirt_pile.js 345-450);
     *        "started": when a crew member's swing started (Unix ms), so one that started while the
     *        rock had chunks is paid after another emptied it
     * @return array<string, mixed>
     */
    public static function judgeStock(array $rules, ?object $state, array $waiting, array $uses, array $upgrades, string $kind, string $id, string $verb, int $nowMs, callable $roll, array $help = []): array
    {
        if ($kind === 'rock') {
            $row = null;
            foreach (self::homeRocks($rules, $state) as $r) {
                if ($r['id'] === $id) {
                    $row = $r;
                }
            }
            $def = $row !== null ? ($rules['rocks'][$row['classId']] ?? null) : null;
            if ($row === null || $def === null || $verb !== 'mine') {
                return ['why' => 'gone', 'text' => self::TEXT_GONE];
            }
            if (self::worn($rules, $state, $waiting, $row['item'])) {
                return ['why' => 'worn', 'text' => self::TEXT_WORN];
            }
            $rock = self::rockNow($rules, $state, $waiting, $row, $nowMs);
            $late = false;
            if ($rock['depleted'] || $rock['chunksRemaining'] <= 0) {
                // G947: a crew member's swing that started while the rock had chunks lands though another
                // emptied it since (include/mining.js startMining 215-217 checks isUseable only as the
                // swing starts; onMiningComplete 293-383 never again): its take, the rock stays at 0.
                $started = (int) ($help['started'] ?? 0);
                $then = $started > 0 && $started <= $nowMs && $nowMs - $started < 120000
                    ? self::rockNow($rules, $state, array_values(array_filter($waiting, static fn (array $w): bool => (int) $w['at_ms'] <= $started)), $row, $started)
                    : null;
                if ($then === null || $then['depleted'] || $then['chunksRemaining'] <= 0) {
                    return ['why' => 'empty', 'text' => self::TEXT_MINED];
                }
                $late = true;
            }
            // include/mining.js: the whole roll, even past what is left (js/mining.js mineRock).
            $bonus = (int) ($help['bonus'] ?? 0);
            $took = $roll((int) $def['min'], (int) $def['max']) + $bonus;
            if ($late) {
                // Only the swing that mined it out pays the pool (include/mining.js 388-401).
                return ['pool' => '', 'took' => $took, 'got' => [(string) $def['chunk'] => $took], 'left' => 0, 'late' => true] + ($bonus > 0 ? ['help' => $bonus] : []);
            }
            $cleared = $rock['chunksRemaining'] - $took <= 0;
            return ['pool' => $cleared ? 'rock:' . $def['type'] : '', 'took' => $took, 'got' => [(string) $def['chunk'] => $took], 'left' => max(0, $rock['chunksRemaining'] - $took)]
                + ($bonus > 0 ? ['help' => $bonus] : []);
        }
        $row = null;
        foreach (self::homeNodes($rules, $state, $nowMs) as $n) {
            if ($n['id'] === $id) {
                $row = $n;
            }
        }
        $rule = $row !== null ? ($rules['nodes'][$row['cls']] ?? null) : null;
        if ($row === null || $rule === null || $verb !== $rule['verb']) {
            return ['why' => 'gone', 'text' => self::TEXT_GONE];
        }
        if (self::worn($rules, $state, $waiting, $row['item'], $nowMs)) {
            return ['why' => 'worn', 'text' => self::TEXT_WORN];
        }
        $node = self::nodeNow($rules, $state, $waiting, $row, $nowMs);
        if ($node['units'] < (int) $rule['ready']) {
            return ['why' => 'not_ready', 'text' => self::NOT_READY[$row['cls']] ?? self::TEXT_GONE];
        }
        if (is_array($rule['daily'] ?? null)) {
            $limit = (int) $rule['daily']['base'];
            foreach ($rule['daily']['upgrades'] as $up => $n) {
                if (in_array($up, $upgrades, true)) {
                    $limit = max($limit, (int) $n);
                }
            }
            if (($uses[$verb . ':' . $id] ?? 0) >= $limit) {
                return ['why' => 'limit', 'text' => self::DAILY_TEXT[$row['cls'] . ($limit > 1 ? ':2' : '')] ?? self::DAILY_TEXT[$row['cls']] ?? 'You have done that enough for today.'];
            }
        }
        $left = $rule['after'] !== null ? (int) $rule['after'] : max((int) $rule['min'], $node['units'] - max(1, (int) $rule['consume']));
        if ($row['cls'] === 'npc_firefly') {
            // Into the visitor's jar (a tool's state): nothing credited; every jarFull-th catch here today pays as a full jar (firefly_jar.js:383).
            $caught = 1;
            foreach ($uses as $what => $count) {
                if (str_starts_with((string) $what, 'open:node:npc_firefly:')) {
                    $caught += (int) $count;
                }
            }
            return ['pool' => $caught % (int) $rules['jarFull'] === 0 ? 'firefly_jar:full' : '', 'took' => 1, 'got' => [], 'left' => $left];
        }
        [$c, $n] = $rule['yield'];
        $got = [(string) $c => (int) $n];
        $items = $row['cls'] === 'dirt_pile' ? (int) ($help['items'] ?? 0) : 0;
        if ($items > 0) {
            // dirt_pile.js 380-450: the crew's Loam chance turns the dig's yield and the bonus items to Loam.
            $loam = ($help['loam'] ?? false) === true;
            $bonusClass = $loam || ($help['class'] ?? '') === 'loam' ? 'loam' : (string) $c;
            $got = [($loam ? 'loam' : (string) $c) => (int) $n];
            $got[$bonusClass] = ($got[$bonusClass] ?? 0) + $items;
        }
        return ['pool' => 'node:' . $row['cls'], 'took' => 1, 'got' => $got, 'left' => $left] + ($items > 0 ? ['help' => $items] : []);
    }

    /**
     * R70: whether the site's own record of a rock or node backs this act's yield, and the record
     * after it. The owner's stored save says what the act may take (judgeStock); the record is the
     * stock the site's acts last left (a fresh rock or node before the first), carried forward by
     * the same rules: a rock comes back respawnMs after it was mined out, a node regrows a unit
     * every shortest regrow delay, so an owner's own timer is never ahead of it. A crew member's
     * late swing is backed when the rock was mined out after it started.
     *
     * @param array<string, mixed> $judged judgeStock's answer
     */
    public static function stockBacked(Db $db, array $rules, int $owner, ?object $at, string $kind, string $id, array $judged, int $nowMs, int $started = 0): bool
    {
        $bare = self::bare($id);
        $row = null;
        foreach ($kind === 'rock' ? self::homeRocks($rules, $at) : self::homeNodes($rules, $at, $nowMs) as $r) {
            if ($r['id'] === $bare) {
                $row = $r;
            }
        }
        if ($row === null) {
            return false;
        }
        $t = $db->table(self::STOCK);
        $rec = $db->row("SELECT n, due_ms, at_ms FROM {$t} WHERE owner_id = ? AND target = ? FOR UPDATE", [$owner, $id]);
        $act = [['kind' => $kind, 'target' => $bare, 'took' => (int) ($judged['took'] ?? 1), 'at_ms' => $nowMs]];
        if ($kind === 'rock') {
            $rocks = array_fill(0, $row['index'] + 1, null);
            if ($rec !== null) {
                $rocks[$row['index']] = (object) ['classId' => $row['classId'], 'rock' => (object) ['chunksRemaining' => max(0, (int) $rec['n']), 'depleted' => (int) $rec['n'] <= 0, 'respawnAt' => (int) $rec['due_ms']]];
            }
            $kept = (object) ['world' => (object) ['streets' => (object) [self::STREET => (object) ['rocks' => $rocks]]]];
            $now = self::rockNow($rules, $kept, [], $row, $nowMs);
            if ($now['depleted'] || $now['chunksRemaining'] <= 0) {
                return ($judged['late'] ?? false) === true && $rec !== null && $started > 0 && (int) $rec['at_ms'] >= $started;
            }
            if (($judged['late'] ?? false) === true) {
                return true;
            }
            $after = self::rockNow($rules, $kept, $act, $row, $nowMs);
            $n = $after['depleted'] ? 0 : $after['chunksRemaining'];
            $due = $after['respawnAt'];
        } else {
            $cls = $row['cls'];
            [$lo, , $step] = array_map('intval', $rules['nodes'][$cls]['regrow']);
            $fast = $rules;
            $fast['nodes'][$cls]['regrow'] = [$lo, $lo, $step];
            $nodes = (object) [];
            if ($rec !== null) {
                $nodes->{$row['key']} = (object) ['units' => (int) $rec['n'], 'regrowAt' => (int) $rec['due_ms']];
            }
            $kept = (object) ['world' => (object) ['streets' => (object) [self::STREET => (object) ['features' => (object) ['resource-nodes' => (object) ['nodes' => $nodes]]]]]];
            if (self::nodeNow($fast, $kept, [], $row, $nowMs)['units'] < (int) $rules['nodes'][$cls]['ready']) {
                return false;
            }
            $after = self::nodeNow($fast, $kept, $act, $row, $nowMs);
            $n = $after['units'];
            $due = $after['regrowAt'];
        }
        $db->execute("INSERT INTO {$t} (owner_id, target, n, due_ms, at_ms) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE n = VALUES(n), due_ms = VALUES(due_ms), at_ms = VALUES(at_ms)",
            [$owner, $id, $n, $due, $nowMs]);
        return true;
    }

    /**
     * The home crew's help as the realtime server sends it, bounded: a rock's bonus is at most 9
     * helps' worth (include/mining.js 327-342: 1+2+3+4*6 = 30), a dig's at most 3 items
     * (dirt_pile.js 345-358), its class Earth or Loam.
     *
     * @return array{bonus?: int, items?: int, class?: string, loam?: bool}
     */
    public static function crewHelp(array $h): array
    {
        $out = [];
        $bonus = is_int($h['bonus'] ?? null) ? $h['bonus'] : 0;
        if ($bonus > 0) {
            $out['bonus'] = min(30, $bonus);
        }
        $items = is_int($h['items'] ?? null) ? $h['items'] : 0;
        if ($items > 0) {
            $out['items'] = min(3, $items);
            $out['class'] = ($h['class'] ?? '') === 'loam' ? 'loam' : 'earth';
            $out['loam'] = ($h['loam'] ?? false) === true;
        }
        return $out;
    }

    /** The street's live rocks in cultivation order (homes-feature rockItems): id, class, rx, the cultivation. */
    public static function homeRocks(array $rules, ?object $state): array
    {
        $out = [];
        foreach (self::cultItems($state) as $item) {
            if (($rules['cult'][$item->protoClass ?? '']['kind'] ?? '') !== 'rock' || ($item->depleted ?? false) === true) {
                continue;
            }
            $i = count($out);
            $class = preg_replace('/_\d+$/', '_1', is_string($item->endClass ?? null) ? $item->endClass : 'rock_metal_1');
            $out[] = ['id' => 'rock:' . $i, 'index' => $i, 'classId' => $class, 'rx' => is_numeric($item->rx ?? null) ? (int) $item->rx : 0, 'item' => $item];
        }
        return $out;
    }

    /** The street's resource nodes a visitor may use (homes-feature nodeKeyMap order), each with its cultivation. */
    public static function homeNodes(array $rules, ?object $state, ?int $nowMs = null): array
    {
        $out = [];
        $counters = [];
        $nowMs ??= (int) floor(microtime(true) * 1000);
        foreach (self::cultItems($state) as $item) {
            $cult = $rules['cult'][$item->protoClass ?? ''] ?? null;
            if ($cult !== null && $cult['kind'] === 'hive' && ($item->depleted ?? false) !== true && isset($rules['nodes']['npc_firefly'])) {
                // HOMES2: the hive's Fireflies (game home-cultivation hiveFireflySpots), keyed npc_firefly:<n>.
                [$every, $most, $radius] = array_map('intval', $cult['hive']);
                $placed = is_numeric($item->placedAt ?? null) ? (int) $item->placedAt : 0;
                $count = min($most, 1 + intdiv(max(0, $nowMs - $placed), max(1, $every)));
                for ($i = 0; $i < $count; $i++) {
                    $n = $counters['npc_firefly'] ?? 0;
                    $counters['npc_firefly'] = $n + 1;
                    $a = ($i / max(1, $count)) * M_PI * 2 + 0.6;
                    $out[] = [
                        'id' => 'node:npc_firefly:' . $n, 'key' => 'npc_firefly:' . $n, 'cls' => 'npc_firefly', 'classTsid' => 'npc_firefly',
                        'rx' => (is_numeric($item->rx ?? null) ? (int) $item->rx : 0) + (int) round(cos($a) * $radius * 0.6),
                        'dy' => -40 - ($i % 3) * 22,
                        'item' => $item,
                    ];
                }
                continue;
            }
            if ($cult === null || $cult['kind'] !== 'node' || ($item->depleted ?? false) === true) {
                continue;
            }
            foreach ($cult['nodes'] as [$cls, $dx, $dy]) {
                $n = $counters[$cls] ?? 0;
                $counters[$cls] = $n + 1;
                if (!isset($rules['nodes'][$cls])) {
                    continue;
                }
                $end = is_string($item->endClass ?? null) && preg_match('/^peat_[123]$/', $item->endClass) === 1 ? $item->endClass : 'peat_1';
                $out[] = [
                    'id' => 'node:' . $cls . ':' . $n,
                    'key' => $cls . ':' . $n,
                    'cls' => $cls,
                    'classTsid' => $cls === 'peat_1' ? $end : $cls,
                    'rx' => (is_numeric($item->rx ?? null) ? (int) $item->rx : 0) + (int) $dx,
                    'dy' => (int) $dy,
                    'item' => $item,
                ];
            }
        }
        return $out;
    }

    /**
     * A rock as it stands at now: the stored world slot (game.js
     * streetWorldState().rocks[i]), then each waiting swing on it, a mined-out
     * rock reforming respawnMs on with its full chunks (js/mining.js tickMineRock).
     * respawnMs is the game's js/pace.js ROCK_RESPAWN_MS (data/yard-verbs.json);
     * the fallback is the same 144 s (Glitch's 8 min at the remake's 0.3, #521),
     * which the game's tests/pace-waits.test.js checks against pace.js.
     *
     * @return array{chunksRemaining: int, depleted: bool, respawnAt: int}
     */
    public static function rockNow(array $rules, ?object $state, array $waiting, array $row, int $nowMs, int &$minedOut = 0): array
    {
        $def = $rules['rocks'][$row['classId']] ?? ['chunks' => 50];
        $full = (int) $def['chunks'];
        $slot = $state?->world?->streets?->{self::STREET}?->rocks[$row['index']] ?? null;
        $s = is_object($slot) && ($slot->classId ?? '') === $row['classId'] && is_object($slot->rock ?? null) ? $slot->rock : null;
        $rock = [
            'chunksRemaining' => $s !== null && is_numeric($s->chunksRemaining ?? null) ? max(0, (int) $s->chunksRemaining) : $full,
            'depleted' => $s !== null && ($s->depleted ?? false) === true,
            'respawnAt' => $s !== null && is_numeric($s->respawnAt ?? null) ? (int) $s->respawnAt : 0,
        ];
        $back = $s !== null && is_numeric($s->respawnChunks ?? null) && (int) $s->respawnChunks > 0 ? (int) $s->respawnChunks : $full;
        $tick = static function (int $at) use (&$rock, &$back, $full): void {
            if ($rock['depleted'] && $at >= $rock['respawnAt']) {
                $rock = ['chunksRemaining' => $back, 'depleted' => false, 'respawnAt' => 0];
                $back = $full;
            }
        };
        foreach ($waiting as $w) {
            if ((string) $w['kind'] !== 'rock' || (string) $w['target'] !== $row['id']) {
                continue;
            }
            $at = (int) $w['at_ms'];
            $tick($at);
            if ($rock['depleted']) {
                continue;
            }
            $rock['chunksRemaining'] -= (int) $w['took'];
            if ($rock['chunksRemaining'] <= 0) {
                $rock = ['chunksRemaining' => 0, 'depleted' => true, 'respawnAt' => $at + (int) ($rules['respawnMs'] ?? 144000)];
                $minedOut++;
            }
        }
        $tick($nowMs);
        return $rock;
    }

    /**
     * A node as it stands at now: the stored resource-nodes slot (or a fresh
     * one), then each waiting use, one regrow step every mean regrow delay
     * (js/resource-nodes.js tickResourceNode runs the owner's own timer).
     *
     * @return array{units: int, regrowAt: int, totalHarvests: int}
     */
    public static function nodeNow(array $rules, ?object $state, array $waiting, array $row, int $nowMs): array
    {
        $rule = $rules['nodes'][$row['cls']];
        $s = $state?->world?->streets?->{self::STREET}?->features?->{'resource-nodes'}?->nodes?->{$row['key']} ?? null;
        $node = [
            'units' => is_object($s) && is_numeric($s->units ?? null) ? (int) $s->units : (int) $rule['initial'],
            'regrowAt' => is_object($s) && is_numeric($s->regrowAt ?? null) ? (int) $s->regrowAt : 0,
            'totalHarvests' => is_object($s) && is_numeric($s->totalHarvests ?? null) ? (int) $s->totalHarvests : 0,
        ];
        [$lo, $hi, $step] = array_map('intval', $rule['regrow']);
        $step = max(1, $step);
        $mean = (int) (round((($lo + $hi) / 2) / $step) * $step);
        $max = (int) $rule['max'];
        $tick = static function (int $at) use (&$node, $mean, $max): void {
            if ($node['units'] >= $max) {
                $node['regrowAt'] = 0;
                return;
            }
            if ($node['regrowAt'] <= 0) {
                $node['regrowAt'] = $at + $mean;
                return;
            }
            for ($guard = 0; $guard < 64 && $node['units'] < $max && $at >= $node['regrowAt']; $guard++) {
                $node['units']++;
                $node['regrowAt'] = $node['units'] < $max ? $node['regrowAt'] + $mean : 0;
            }
        };
        foreach ($waiting as $w) {
            if ((string) $w['kind'] !== 'node' || (string) $w['target'] !== $row['id']) {
                continue;
            }
            $at = (int) $w['at_ms'];
            $tick($at);
            $node['units'] = $rule['after'] !== null ? (int) $rule['after'] : max((int) $rule['min'], $node['units'] - max(1, (int) $rule['consume']));
            $node['regrowAt'] = $at + $mean;
            $node['totalHarvests']++;
        }
        $tick($nowMs);
        return $node;
    }

    /**
     * Whether a cultivation is worn out (include/cultivation.js addWear,
     * getMaxWear: max wear x 1 + 0.05 a restore, js/home-cultivation.js): its
     * stored wear (a node cultivation's harvests the owner's game has not
     * counted in yet too) and the waiting acts on its rocks or nodes: each
     * node use, and each swing that mined a rock out (G778, #360:
     * include/mining.js 388-389 adds wear only when chunks_remaining reaches 0).
     */
    public static function worn(array $rules, ?object $state, array $waiting, object $item, ?int $nowMs = null): bool
    {
        $cult = $rules['cult'][$item->protoClass ?? ''] ?? null;
        if ($cult === null) {
            return true;
        }
        $life = $rules['life'] ?? ['step' => 0.05, 'max' => 20];
        $steps = max(0, min((int) $life['max'], is_numeric($item->lifeSteps ?? null) ? (int) floor((float) $item->lifeSteps) : 0));
        $max = (float) $cult['maxWear'] * (1 + (float) $life['step'] * $steps);
        $used = is_numeric($item->wear ?? null) ? (float) $item->wear : 0.0;
        $mine = [];
        if ($cult['kind'] === 'rock') {
            foreach (self::homeRocks($rules, $state) as $r) {
                if ($r['item'] === $item) {
                    $outs = 0;
                    self::rockNow($rules, $state, $waiting, $r, $nowMs ?? (int) floor(microtime(true) * 1000), $outs);
                    $used += $outs;
                }
            }
            return $max > 0 && $used >= $max;
        }
        $harvests = 0;
        foreach (self::homeNodes($rules, $state, $nowMs ?? (int) floor(microtime(true) * 1000)) as $n) {
            if ($n['item'] === $item) {
                $mine[] = $n['id'];
                $s = $state?->world?->streets?->{self::STREET}?->features?->{'resource-nodes'}?->nodes?->{$n['key']} ?? null;
                $harvests += is_object($s) && is_numeric($s->totalHarvests ?? null) ? (int) $s->totalHarvests : 0;
            }
        }
        $used = max($used, (float) $harvests);
        foreach ($waiting as $w) {
            if (in_array((string) $w['target'], $mine, true) && (string) $w['kind'] === 'node') {
                $used += 1;
            }
        }
        return $max > 0 && $used >= $max;
    }

    /** The home street's cultivations in the owner's save. */
    private static function cultItems(?object $state): array
    {
        $items = $state?->systems?->features?->homes?->cult?->items ?? [];
        return array_values(array_filter(is_array($items) ? $items : [], static fn ($i): bool => is_object($i) && is_string($i->protoClass ?? null)));
    }

    /** playerState.player.imaginationUpgrades of a stored save. */
    public static function upgrades(?object $state): array
    {
        $list = $state?->player?->imaginationUpgrades ?? [];
        return array_values(array_filter(is_array($list) ? $list : [], 'is_string'));
    }

    /** The planter's grow card (patch_seedling.js 218-226: the better one first), or null. */
    public static function growCard(array $rules, array $upgrades): ?string
    {
        foreach (array_keys($rules['seedling']['grow']) as $card) {
            if (in_array($card, $upgrades, true)) {
                return (string) $card;
            }
        }
        return null;
    }

    /** One bean leaves the visitor's ledger: a settled trade with nobody (LedgerSpend's bookkeeping), op the act's id. */
    private static function spendOne(Db $db, Ledger $ledger, string $op, int $id, array $state, string $class): void
    {
        $now = time();
        $t = $db->table(Ledger::ITEMS);
        $count = (int) ($state['items'][$class] ?? 0) - 1;
        if ($count <= 0) {
            $db->execute("DELETE FROM {$t} WHERE user_id = ? AND class_tsid = ?", [$id, $class]);
        } else {
            $db->execute("INSERT INTO {$t} (user_id, class_tsid, count) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE count = VALUES(count)", [$id, $class, $count]);
        }
        $db->execute('UPDATE ' . $db->table(Ledger::TABLE) . ' SET updated_at = ? WHERE user_id = ?', [gmdate('Y-m-d H:i:s', $now), $id]);
        $gave = (string) json_encode(['items' => [['c' => $class, 'n' => 1]], 'currants' => 0], JSON_UNESCAPED_SLASHES);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $db->execute('INSERT INTO ' . $db->table(Ledger::TRADES) . " (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, ?, '{\"items\":[],\"currants\":0}', ?, ?)", [$op, $id, $gave, $stamp, $stamp]);
        $ledger->log($id, 'spend', ['spend' => $op, 'why' => 'home_plant', 'gave' => ['items' => (object) [$class => 1], 'currants' => 0]], $now);
    }

    /** Waiting acts the owner's stored save does not yet list as applied (those are in its things already). */
    public static function unapplied(?object $state, array $rows): array
    {
        $done = array_flip(self::applied($state));
        return array_values(array_filter($rows, static fn (array $r): bool => !isset($done[(string) $r['id']])));
    }

    /**
     * Lane treeyard (Austin 2026-12-07: a visitor sees the treehouse yard's garden and Patches, and
     * what grows in them, as a house's back yard): each of the treehouse yard's live Patches
     * (homes.treehouse.yard, keyed as the game's soilKeyMap) as it stands now (plotNow: its regrowth
     * and a Seedling's growing), from the owner's save (the patches slot of RH_HOME_TREE). To look at
     * only, for a page from before #1820: the ones a visitor tends are placeAnimalsView's `trees`.
     * $room: which treehouse (#1746: homes.treehouseRooms.<room>.yard and RH_HOME_TREE_<room> past the first).
     * W148: an apartment's ($kind 'apartment', $bog its root cellar's) and a model home's ('model') the same.
     *
     * @return array<string, object> plot key => plot
     */
    public static function treeYardPlots(?object $state, int $nowMs, int $room = 0, string $kind = 'treehouse', bool $bog = false): array
    {
        $place = $kind . ($room > 0 ? ':' . $room : '');
        $yard = self::roomYard($state, $place, $bog);
        if ($yard === null) {
            return [];
        }
        $keys = self::patchItems((object) ['systems' => (object) ['features' => (object) ['homes' => (object) ['cult' => $yard]]]]);
        $stored = $state?->world?->streets?->{(string) self::tsidOf($place)}?->features?->patches?->plots ?? null;
        $rules = self::rules();
        $out = [];
        foreach (array_slice(array_keys($keys), 0, self::TREE_YARD_PATCHES) as $key) {
            $plot = is_object($stored) && is_object($stored->{$key} ?? null) ? self::plotNow($stored->{$key}, $key, [], $nowMs, $rules) : null;
            if ($plot !== null) {
                $out[$key] = $plot;
            }
        }
        return $out;
    }

    /** cultivation_get_available / js/homes-feature.js soilKeyMap: the home street's Patches as plot keys => their x from the house. */
    public static function patchItems(?object $state): array
    {
        $items = $state?->systems?->features?->homes?->cult?->items ?? [];
        $out = [];
        $counters = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (!is_object($item) || ($item->protoClass ?? '') !== 'proto_patch' || ($item->depleted ?? false) === true) {
                continue;
            }
            $end = ($item->endClass ?? 'patch') === 'patch_dark' ? 'patch_dark' : 'patch';
            $idx = $counters[$end] ?? 0;
            $counters[$end] = $idx + 1;
            $out[$end . ':' . $idx] = is_numeric($item->rx ?? null) ? (int) $item->rx : 0;
        }
        return $out;
    }

    public static function storedPlot(?object $state, string $key): ?object
    {
        $plot = $state?->world?->streets?->{self::STREET}?->features?->patches?->plots?->{$key} ?? null;
        return is_object($plot) ? $plot : null;
    }

    /**
     * The owner's animals on the home street (features/animal-husbandry-feature.js
     * slot animals) as anyone else is shown them, and so the only ones a
     * visitor's verb can reach (judge). HERDCAP (Austin 2026-11-09): the save
     * is the owner's game's own (G335) and only that game keeps the crowding
     * limit, so a save edited by hand could hold thousands of animals; no more
     * of a class than capAnimals keeps.
     */
    public static function animalRows(?object $state): array
    {
        $rows = $state?->world?->streets?->{self::STREET}?->features?->{'animal-husbandry'}?->animals ?? [];
        $crowd = self::crowd();
        // #1258: in another home place (placeState's `place`) no street width caps a class: the most it can hold.
        $width = isset($state->place) ? self::PLACE_WIDTH : self::herdWidth($crowd, $state?->systems?->features?->homes?->cult ?? null);
        $upgrades = self::upgrades($state);
        $kept = self::capAnimals(is_array($rows) ? $rows : [], $crowd, static fn (string $classId): int => self::herdCap($crowd, $classId, $width, $upgrades));
        return array_values(array_filter($kept, static fn (object $r): bool => isset(self::ANIMAL_VERBS[$r->classId])));
    }

    /**
     * HERDCAP, the game's js/animal-crowding.js capYardAnimals: the first
     * `scan` rows read, a row whose id was seen before skipped, and of each
     * class the cap with the lowest ids (the oldest: the husbandry slot's ids
     * count up), so the same save always shows the same animals; kept rows
     * stay in their saved order. Rows without an a<n> id or a class go.
     *
     * @param list<mixed> $rows
     * @param callable(string): int $capFor
     * @return list<object>
     */
    public static function capAnimals(array $rows, array $crowd, callable $capFor): array
    {
        $seen = [];
        $valid = [];
        $byClass = [];
        foreach (array_slice($rows, 0, max(0, (int) ($crowd['scan'] ?? 0))) as $r) {
            if (!is_object($r) || !is_string($r->id ?? null) || preg_match('/^a(\d{1,6})$/', $r->id, $m) !== 1 || !is_string($r->classId ?? null) || $r->classId === '' || isset($seen[$r->id])) {
                continue;
            }
            $seen[$r->id] = true;
            $i = count($valid);
            $valid[] = $r;
            $byClass[$r->classId][] = [$i, (int) $m[1]];
        }
        $keep = [];
        foreach ($byClass as $classId => $entries) {
            usort($entries, static fn (array $a, array $b): int => $a[1] <=> $b[1] ?: $a[0] <=> $b[0]);
            foreach (array_slice($entries, 0, max(0, $capFor((string) $classId))) as $e) {
                $keep[$e[0]] = true;
            }
        }
        $out = [];
        foreach ($valid as $i => $r) {
            if (isset($keep[$i])) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /**
     * HERDCAP: the most of a class anyone else is shown on the owner's home
     * street, the game's js/animal-crowding.js yardClassCap: getSadnessMax
     * (items/include/animal_sadness.js 126-151) for a POL, not halved, with
     * the owner's best herdkeeping_animal_sadness card; our cap for a class
     * the source never limits (Batterflies, the babies, anything else).
     *
     * @param list<string> $upgrades the owner's imagination cards
     */
    public static function herdCap(array $crowd, string $classId, float $width, array $upgrades): int
    {
        $c = $crowd['controls'][$classId] ?? null;
        if (!is_array($c) || count($c) !== 3) {
            return (int) ($crowd['ours'] ?? 0);
        }
        $max = (int) min(max((int) round($width / 1000) * (int) $c[0], (int) $c[1]), (int) $c[2]);
        foreach ($crowd['cards'] ?? [] as $card) {
            if (is_array($card) && in_array($card[0] ?? null, $upgrades, true)) {
                $max += (int) round($max * (float) $card[1]);
                break;
            }
        }
        return $max;
    }

    /**
     * The home street's width from the owner's street cultivation state, the
     * game's js/yard-verbs-mp.js yardStreetWidth (js/home-cultivation.js
     * homeStreetLayout: the left yard, the house lot, the right yard), each
     * side's expansions held to what the owner's game allows
     * (normalizeCultivationState: 0 up to most - start); a count that is not a
     * number is none.
     */
    public static function herdWidth(array $crowd, mixed $cult): float
    {
        $st = is_array($crowd['street'] ?? null) ? $crowd['street'] : [];
        $side = static function (mixed $parts, mixed $v): float {
            [$start, $most] = is_array($parts) && count($parts) === 2 ? [(float) $parts[0], (float) $parts[1]] : [0.0, 0.0];
            $f = (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) ? (float) $v : 0.0;
            return $start + (is_finite($f) ? floor(max(0.0, min($most - $start, $f))) : 0.0);
        };
        $left = $side($st['left'] ?? null, is_object($cult) ? ($cult->yardLeft ?? null) : null);
        $right = $side($st['right'] ?? null, is_object($cult) ? ($cult->yardRight ?? null) : null);
        return ($left + $right) * (float) ($st['segment'] ?? 0) + (float) ($st['lot'] ?? 0);
    }

    /** data/yard-verbs.json "crowd" (HERDCAP); without it every class at 40 and 300 rows read. */
    public static function crowd(): array
    {
        $crowd = self::rules()['crowd'] ?? null;
        return is_array($crowd) ? $crowd : ['controls' => [], 'cards' => [], 'ours' => 40, 'scan' => 300, 'street' => []];
    }

    /**
     * The owner's placed Magic Sticks on the home street ({ classTsid, x, distance }): where the animals of each class stay.
     * `$tsid` INTERIOR: the house's ground floor and back yard (a row on an upper floor names its `floor`: not this view's).
     */
    public static function stickRows(?object $state, string $tsid = self::STREET): array
    {
        $rows = $state?->world?->streets?->{$tsid}?->features?->{'animal-husbandry'}?->sticks ?? [];
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $k) {
            if (is_object($k) && in_array($k->classTsid ?? '', self::MAGIC_STICKS, true) && is_numeric($k->x ?? null) && self::groundFloor($k)) {
                $out[] = ['classTsid' => $k->classTsid, 'x' => (int) $k->x, 'distance' => is_numeric($k->distance ?? null) && (int) $k->distance > 0 ? (int) $k->distance : 250];
            }
        }
        return $out;
    }

    /**
     * The owner's Meat Collectors, Butterfly Milkers and Piggy Feeders on the home street (or, `$tsid`
     * INTERIOR, in the house's ground floor and back yard: Austin 2026-11-28, they work in any home
     * location the owner has, as Glitch), for a visitor to see standing there ({ classTsid, x }). In the original each was an item in the
     * location, so everyone there saw it; someone who was not the owner and held no key had no verb
     * on a collector or a milker (meat_collector.js collect 131-134, canPickup 171-180;
     * butterfly_milker.js 131-134, 172-181). What one holds is not sent: it is the owner's.
     *
     * @return list<array{classTsid: string, x: int}>
     */
    public static function machineRows(?object $state, string $tsid = self::STREET): array
    {
        $rows = $state?->world?->streets?->{$tsid}?->features?->{'animal-husbandry'}?->machines ?? [];
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $m) {
            if (count($out) >= self::YARD_MACHINES_MAX) {
                break;
            }
            if (is_object($m) && in_array($m->classTsid ?? '', self::YARD_MACHINES, true) && is_numeric($m->x ?? null) && self::groundFloor($m)) {
                $out[] = ['classTsid' => $m->classTsid, 'x' => (int) $m->x];
            }
        }
        return $out;
    }

    /** A herd row on the ground floor (or the street): it names no upper `floor` (the game's js/animal-husbandry.js rowFloor). */
    public static function groundFloor(object $row): bool
    {
        return !(is_numeric($row->floor ?? null) && (int) $row->floor > 0);
    }

    /** systems.skills.learned of a stored save. */
    public static function learned(?object $state): array
    {
        $list = $state?->systems?->skills?->learned ?? [];
        return array_values(array_filter(is_array($list) ? $list : [], 'is_string'));
    }

    /** js/animal-kinship.js highestAnimalKinshipRank. */
    public static function akRank(array $skills): int
    {
        $rank = 0;
        for ($i = 1; $i <= 7; $i++) {
            if (in_array('animalkinship_' . $i, $skills, true)) {
                $rank = $i;
            }
        }
        return $rank;
    }

    /** js/trants.js resolveArborologyPackage: the highest gardening_<n> row. */
    public static function arbor(array $rules, array $skills): array
    {
        $best = null;
        foreach ($rules['arbor'] as $row) {
            if ($row['skill'] === null) {
                $best ??= $row;
            } elseif (in_array($row['skill'], $skills, true)) {
                $best = $row;
            }
        }
        return $best ?? ['l' => 1, 'b' => 3];
    }

    /** js/patches.js resolveSoilPackage('dig_patch'): the earth a dig gives. */
    public static function digEarth(array $rules, array $skills): int
    {
        $b = 2;
        foreach ($rules['dig'] as $row) {
            if ($row['skill'] === null || in_array($row['skill'], $skills, true)) {
                $b = (int) $row['b'];
            }
        }
        return $b;
    }

    /** A visitor's uses today of what is on an owner's street: "<verb>:<id>" => n. */
    public static function usesOf(Db $db, int $owner, int $visitor, int $day): array
    {
        $out = [];
        foreach ($db->rows('SELECT mark FROM ' . $db->table(HomePool::MARKS) . " WHERE owner_id = ? AND visitor_id = ? AND day = ? AND mark LIKE 'y-%'", [$owner, $visitor, $day]) as $r) {
            if (preg_match('/^y-([a-z_]{2,8})-(.+)-\d+$/', (string) $r['mark'], $m) === 1) {
                $out[$m[1] . ':' . $m[2]] = ($out[$m[1] . ':' . $m[2]] ?? 0) + 1;
            }
        }
        return $out;
    }

    /**
     * A visitor's last pet and water of each thing on an owner's street, today
     * or yesterday (the marks HomePool keeps): "<pet|water>:<id>" => ms. The
     * marks' created_at is whole seconds, as wood_tree.js keeps
     * pet_intervals[pc] = time() (onTendComplete 987-998).
     */
    public static function careOf(Db $db, int $owner, int $visitor, int $day): array
    {
        $out = [];
        $rows = $db->rows('SELECT mark, created_at FROM ' . $db->table(HomePool::MARKS) . " WHERE owner_id = ? AND visitor_id = ? AND day >= ? AND (mark LIKE 'y-pet-%' OR mark LIKE 'y-water-%')", [$owner, $visitor, $day - 1]);
        foreach ($rows as $r) {
            $t = strtotime((string) $r['created_at'] . ' UTC');
            if ($t !== false && preg_match('/^y-(pet|water)-(.+)-\d+$/', (string) $r['mark'], $m) === 1) {
                $k = $m[1] . ':' . $m[2];
                $out[$k] = max($out[$k] ?? 0, $t * 1000);
            }
        }
        return $out;
    }

    /**
     * What a visitor's view calls mine (`mine`): my uses of each thing today (usesOf), and my last pet
     * and water of each (careOf) as "petat:<id>" / "waterat:<id>" ms (careMine), so a visitor's copy
     * of a Wood Tree keeps my own 5-minute clocks (wood_tree.js pet_intervals[pc], canPet / canWater
     * 614-640) and does not offer a pet the judge refuses (yard1205).
     */
    public static function mineOf(Db $db, int $owner, int $visitor, int $day): array
    {
        return self::usesOf($db, $owner, $visitor, $day) + self::careMine(self::careOf($db, $owner, $visitor, $day));
    }

    /** careOf's "<pet|water>:<id>" => ms as `mine` keys: "petat:<id>" / "waterat:<id>" => ms. */
    public static function careMine(array $care): array
    {
        $out = [];
        foreach ($care as $k => $ms) {
            [$verb, $id] = array_pad(explode(':', (string) $k, 2), 2, '');
            if (($verb === 'pet' || $verb === 'water') && $id !== '' && is_int($ms) && $ms > 0) {
                $out[$verb . 'at:' . $id] = $ms;
            }
        }
        return $out;
    }

    /** The yard act ids the save says it applied (the yard-verbs-mp slice). */
    public static function applied(?object $state): array
    {
        $list = $state?->systems?->features?->{self::SLICE}?->applied ?? [];
        $out = [];
        foreach (is_array($list) ? $list : [] as $id) {
            if (is_string($id) && preg_match('/^yd-[0-9a-f]{16}$/', $id) === 1) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** data/yard-verbs.json (the game's tools/build-yard-verbs.mjs). */
    public static function rules(): array
    {
        static $rules = null;
        if ($rules === null) {
            $raw = @file_get_contents(dirname(__DIR__) . '/data/yard-verbs.json');
            $json = is_string($raw) ? json_decode($raw, true) : null;
            $rules = is_array($json) ? $json : ['pool' => [], 'ak' => [], 'akItems' => [], 'arbor' => [], 'dig' => [], 'soil' => ['cleanRegrowMs' => 90000, 'dugFillMs' => 600000], 'fruit' => []];
        }
        return $rules;
    }

    private function blocked(int $a, int $b): bool
    {
        $t = $this->minn->db->table(Buddies::IGNORES);
        return $this->minn->db->value("SELECT 1 FROM {$t} WHERE (user_id = ? AND ignored_id = ?) OR (user_id = ? AND ignored_id = ?)", [$a, $b, $b, $a]) !== null;
    }
}
