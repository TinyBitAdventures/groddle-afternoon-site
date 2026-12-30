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
 * A group hall's own room, cabinet, shop and open house (lane hallsocial1203,
 * Austin 2026-12-02; all ours: Glitch never finished its halls, and Tiny
 * Speck meant them to hold private versions of shared places, blog 2011-06-01).
 * Only halls whose street is built (STREETS, the game's js/group-hall-lot.js
 * OPEN_HALL_STREETS) have one. The group (Groups) is the owner; a member's
 * role and whether they decorate are Groups::memberOf.
 *
 * - The room's decor: the same state as a house room (the game's
 *   js/home-decor.js: placed pieces, swatches), changed by a member who may
 *   decorate. What is placed in the hall belongs to the hall (Austin
 *   2026-12-07: "This stays in the hall"): a piece picked up goes to the
 *   hall's own storage (the house decor's `storage` {class: n}, with its
 *   `styles`), never back to a pack, and is placed again from there. So a
 *   change may keep or raise the hall's holdings (holdings(): placed pieces,
 *   what they hold, and storage) but never lower
 *   them; what it raises leaves the decorator's ledger, one settled trade the
 *   decorator's save applies once (classes the ledger does not carry, such as
 *   much furniture and the trophies, in the trade row only).
 *   The Hall Room and the Library share what is put away (I660, ours): one piece stored in the other
 *   room can be stood in this one (`take`, its class), out of the other room's storage and into this
 *   layout in one transaction. What the hall holds is counted over both rooms together.
 *   Every hall is given one plain Ceiling Lamp, once (I703, HALL_LAMP).
 * - The group cabinet (bag_furniture_cabinet's 4 x 8 slots, LedgerBoxes'
 *   slot rules): any member puts in or takes out, through the realtime
 *   server, which checks they stand in the hall's room.
 * - The members' shop: BOXES Storage Display Boxes at the hall's front,
 *   bought from by anyone at the hall's front (through the realtime server),
 *   with bag_furniture_sdb.js sellItem's rules and words. A free box is
 *   stocked by a member who may decorate, and from then it is that member's
 *   (stocked_by; Austin 2026-12-07: a box's currants go to the member who
 *   stocked it): only they add more, reprice, take out and collect its
 *   takings, which wait on the box for them. It is free again once its stock
 *   and takings are both gone.
 * - Open house: the administrator or an officer opens the hall to everyone
 *   for OPEN_SECONDS; Global hears it at most once in ANNOUNCE_EVERY.
 * - Upgrades: the administrator or an officer starts the hall's next upgrade
 *   (the realtime server's hall_up_start; the members then build it).
 *
 * Every move settles once per op id (groddle_hall_ops) under the group's
 * hall row lock, the ledger rows moved as LedgerBoxes::move does, and a
 * trade row (LedgerBoxes::trade, b_id 0) the actor's save applies once (the
 * trade slice's applied list, Ledger::catchUp). Activity lines go to the
 * group's chat through the realtime server (RealtimeCall hall_note, or the
 * `note` of a service answer).
 *
 *   GET    groddle/v1/halls/{gid}
 *   PUT    groddle/v1/halls/{gid}/decor             {op:"hd-<16 hex>", rev, decor, room?: "hall" | "library", take?: class, otherRev?}
 *   POST   groddle/v1/halls/{gid}/open              DELETE the same: close
 *   POST   groddle/v1/halls/{gid}/upgrade           {key:"garden"|"mining"} (administrator, officers)
 *   PUT    groddle/v1/halls/{gid}/boxes/{uid}       {price}
 *   POST   groddle/v1/halls/{gid}/boxes/{uid}/stock {op:"hb-<16 hex>", class, n}
 *   POST   groddle/v1/halls/{gid}/boxes/{uid}/take  {op:"hb-<16 hex>", n}
 *   POST   groddle/v1/halls/{gid}/boxes/{uid}/collect {op:"hbc-<16 hex>"}
 *   POST   groddle/v1/ledger/hall-cabinet           (realtime server, signed)
 *   POST   groddle/v1/ledger/hall-sdb               (realtime server, signed)
 *
 * Tables groddle_hall_social, groddle_hall_boxes, groddle_hall_ops (minn.json).
 */
final readonly class HallSocial
{
    public const TABLE = 'groddle_hall_social';
    public const BOXES_TABLE = 'groddle_hall_boxes';
    public const OPS = 'groddle_hall_ops';
    public const NOTES_TABLE = 'groddle_hall_notes';
    public const MOTIONS_TABLE = 'groddle_hall_motions';
    public const MOTION_VOTES_TABLE = 'groddle_hall_motion_votes';
    /** I886: the picks of a vote where members may pick more than one, a row for each (every other vote keeps one row a member above). */
    public const MOTION_PICKS_TABLE = 'groddle_hall_motion_picks';

    /** #1357: Member Notes on the Group Hall Bulletin Board. */
    public const NOTES_MAX = 20;
    public const NOTE_MAX_CHARS = 280;

    /** #1454 (I521): Group Hall Governance & General Member Voting on the Bulletin Board. */
    public const MOTIONS_MAX = 20;
    public const MOTIONS_OPEN_MAX = 5;
    public const MOTION_TITLE_MAX_CHARS = 120;
    public const MOTION_BODY_MAX_CHARS = 500;
    public const MOTION_OPTION_MAX_CHARS = 80;
    public const MOTION_OPTIONS_MIN = 2;
    public const MOTION_OPTIONS_MAX = 5;
    public const MOTION_DURATIONS = [0, 24, 72, 168, 336];

    public const ROUTE_CABINET = '/groddle/v1/ledger/hall-cabinet';
    public const ROUTE_SDB = '/groddle/v1/ledger/hall-sdb';

    /** The halls with a street (the game's OPEN_HALL_STREETS; tests compare them). */
    public const STREETS = ['689', '690', '691', '692', '693', '694', '695', '696', '697', '698'];

    /** The shop's boxes, uids 1..BOXES. */
    public const BOXES = 4;

    /** The group cabinet's class (LedgerBoxes::CABINETS: 4 x 8 slots). */
    public const CABINET = 'bag_furniture_cabinet';

    public const OPEN_SECONDS = 3600;

    /** One Global announcement a group in this many seconds (ours). */
    public const ANNOUNCE_EVERY = 10800;

    public const PRICE_MAX = 9999999;
    public const MOVE_MAX = 9999;
    public const BUY_MAX = 999;

    /** The most a box holds (ours). */
    public const BOX_MAX = 9999;

    public const DECOR_MAX_BYTES = 65536;
    public const DECOR_MAX_PIECES = 200;

    /** quest.js 1849-1854: a private group's hall shows this name to anyone outside it. */
    public const PRIVATE_NAME = 'A Private Group';

    /** I447 (ours): a shop box that gives its things away: takes per player per box per UTC day, and the most its stocker may allow. */
    public const FREE_TABLE = 'groddle_hall_free';
    public const FREE_MAX = 5;
    private const FREE_KEEP_DAYS = 7;
    public const TEXT_FREE_LIMIT = 'Choose how many each player may take a day, from 1 to 5.';
    public const TEXT_FREE_GONE = "That box isn't giving anything away right now.";
    public const TEXT_FREE_DONE = 'You have had yours from this box today. Come back tomorrow.';
    public const TEXT_NONE = 'That group has no hall yet.';
    public const TEXT_DECORATE = 'Only members the group lets decorate can change the hall.';
    /** Nudgery III, Steward (ours, the game's js/nudgery.js): a member who has learned it may arrange the hall. */
    public const STEWARD = 'nudgery_3';
    /** What arranging may change on a piece (the game's js/home-arrange.js FURNITURE_FIELDS, but `yard`; #1442 adds `light`). */
    public const ARRANGE_FIELDS = ['x', 'y', 'on', 'plat', 'sink', 'facingRight', 'z', 'tilt', 'light', 'over'];
    public const TEXT_ARRANGE = 'Arranging only moves what is already in the hall. Placing, picking up and the walls are for the members the group lets decorate.';
    public const TEXT_REV = 'Someone else changed the hall. Have another look.';
    public const TEXT_DECOR_BIG = 'That hall layout is too big.';
    public const TEXT_DECOR_BAD = 'Not a hall layout.';
    public const TEXT_HALL_CANT = "That can't go in the hall.";
    public const TEXT_SHORT = "You don't have that.";
    /** Ours: a style that is not in the game, or not out yet. */
    public const TEXT_HALL_STYLE = "That style can't be used in a hall.";
    public const TEXT_OPEN_ROLE = "Only the group's administrator and officers can open the hall.";
    public const TEXT_NO_BOX = 'There is no such box.';
    public const TEXT_OTHER = 'That box holds something else.';
    /** I915: a box keeps a count alone, so only copies as good as new go in: each comes out new (points()). */
    public const TEXT_BOX_TOOL = "Only unused tools can go in a hall's shop boxes.";
    public const TEXT_BOX_POTION = "Only full, unused potions can go in a hall's shop boxes.";
    public const TEXT_BOX_POWDER = "Only full, unused powders can go in a hall's shop boxes.";
    /** I915: a tool whose uses only the game counts (not in economy.json's points), so the site can't tell a new one. */
    private const BOX_NOT_TOOLS = ['random_kindness', 'potion_chris'];
    public const TEXT_BOX_NO_SALE = "That can't be sold, so it stays out of the shop.";
    public const TEXT_BOX_EMPTY = 'That box is empty.';
    public const TEXT_BOX_FULL = 'That box is full.';
    public const TEXT_MEMBER = "Only the group's members can use its cabinet.";
    public const TEXT_CAB_USES = "Things with uses can't go in the group cabinet."; // ours
    public const TEXT_CAB_TOOL = 'Tools stay out of the group cabinet.';
    public const TEXT_WRONG = 'That did not work. Try again in a moment.';
    public const TEXT_THEIRS = "That box is another member's.";
    public const TEXT_RELEASE_ROLE = "Only the group's administrator and officers can release a member's box.";
    public const TEXT_RELEASE_MINE = 'That box is yours: take its things out or collect its takings.';
    public const TEXT_RELEASE_FREE = 'That box is free already.';
    public const TEXT_HALLS_OWN = 'That belongs to the hall.';
    /** #1559: a save that would give a room more of its own kit than it has (the kit never comes from a pack). */
    public const TEXT_KIT_HAVE = 'The hall already has that piece. Reopen the hall to see it as it is.';
    /** I660: the piece asked for from the other room is not put away there now. */
    public const TEXT_TAKE_GONE = 'That is not put away in the other room any more. Have another look.';
    public const TEXT_NO_LIBRARY = 'This hall has no Library yet.';
    public const TEXT_UPGRADE_ROLE = "Only the group's administrator and officers can start an upgrade.";
    public const TEXT_UPGRADE_BAD = 'Name the upgrade: garden, mining or library.';
    public const TEXT_UPGRADE_UNKNOWN = "That upgrade isn't on this hall's board yet. Try again after the hall's street has loaded.";
    public const TEXT_UPGRADE_OFFLINE = "The hall can't be reached right now. Try again in a moment.";
    public const TEXT_NOTE_MEMBER = "Only the group's members can read or post bulletin board notes.";
    public const TEXT_NOTE_EMPTY = 'Write a short note before posting it to the board.';
    public const TEXT_NOTE_FULL = 'The bulletin board is full (20 notes). Remove an older note first.';
    public const TEXT_NOTE_MISSING = 'That note is no longer on the board.';
    public const TEXT_NOTE_DELETE = "Only the note's author or a group officer can remove this note.";
    public const TEXT_MOTION_MEMBER = "Only the group's members can view or vote on hall motions.";
    public const TEXT_MOTION_TITLE = 'Give your motion a short title before starting a vote.';
    public const TEXT_MOTION_OPTIONS = 'Provide between 2 and 5 distinct choices for this vote.';
    public const TEXT_MOTION_FULL = 'This hall already has 20 motions on the board. Delete an older motion first.';
    public const TEXT_MOTION_OPEN_FULL = 'This hall already has 5 open votes. Close an open vote before starting another.';
    public const TEXT_MOTION_MISSING = 'That motion is no longer on the board.';
    public const TEXT_MOTION_CLOSED = 'Voting on that motion has already closed.';
    public const TEXT_MOTION_CHOICE = 'Pick one of the listed choices to cast your vote.';
    /** I886 */
    public const TEXT_MOTION_MULTI = 'Only the member who started this vote or a group officer can change how many can be picked.';
    public const TEXT_MOTION_MULTI_FIXED = 'Someone has voted already, so how many can be picked stays as it is.';
    public const TEXT_MOTION_CLOSE = "Only the motion's proposer or a group officer can close this vote.";
    public const TEXT_MOTION_DELETE = "Only the motion's proposer or a group officer can delete this motion.";

    /** The hall's upgrades: the levels', in the order they are built, and the Library beside them (the game's js/group-hall-upgrades.js HALL_UPGRADES, HALL_LIBRARY). */
    public const UPGRADES = ['garden', 'mining', 'library'];

    /**
     * What a new hall's room keeps in its own storage before anyone decorates it: one of each of the
     * hall's own pieces of furniture (ours; the game's js/group-hall-furniture.js HALL_FURNITURE_KIT,
     * as a house's starter kit). They are the hall's, so they cost nothing and never leave it.
     */
    public const HALL_KIT = [
        'hall_furniture_banner' => 1,
        'hall_furniture_bench' => 1,
        'hall_furniture_coat_stand' => 1,
        'hall_furniture_lectern' => 1,
        'hall_furniture_plinth' => 1,
        'hall_furniture_table' => 1,
    ];

    /**
     * I703 (ours; Glitch had no hall kit, but gave every new house one, players/inc_furniture.js 73-86
     * furniture_ceilinglamp 1): the one plain Ceiling Lamp every hall is given, put away in the Hall Room's
     * storage. A hall whose record does not say so yet (LAMP_GIVEN in its stored decor) reads as having one
     * more put away; the first save of the Hall Room writes the lamp and the mark together, so it comes once
     * whoever saves. The mark is the site's own: never sent, and dropped from a layout sent. The lamp is the
     * hall's, so it is not mailed when a hall is released (release()).
     */
    public const HALL_LAMP = 'furniture_ceilinglamp';
    public const LAMP_GIVEN = 'hallLamp';

    /**
     * The Library's reading room (lane library408, idea I408; the game's js/group-hall-library.js): a room
     * of its own, its decor and rev beside the Hall Room's (library_decor, library_rev), decorated by the
     * same members under the same rules; what is placed there is the Library's (its own storage). Its
     * starter kit is the six library pieces (the game's js/group-hall-furniture.js LIBRARY_FURNITURE_KIT).
     */
    public const LIBRARY_KIT = [
        'library_furniture_armchair' => 1,
        'library_furniture_card_catalog' => 1,
        'library_furniture_globe' => 1,
        'library_furniture_ladder' => 1,
        'library_furniture_lamp' => 1,
        'library_furniture_table' => 1,
    ];

    /** The rooms a hall's decor is kept for: the Hall Room and the Library's reading room. */
    public const ROOMS = ['hall', 'library'];

    /** The most of one class the hall keeps in its storage (ours). */
    public const STORED_MAX = 999;

    /**
     * Lane hallfixtures: the Hall Room's fixtures a decorator drags along the room (#1989: the guestbook too), and the most
     * their x (room px) may be: a room of twenty wall segments (the game's js/group-hall-social.js
     * HALL_FIXTURE_IDS, HALL_FIXTURE_X_MAX).
     */
    public const FIXTURES = ['vault', 'cabinet', 'guestbook', self::RADIO];
    public const FIXTURE_X_MAX = 3000;

    /**
     * #1595: the depths they may stand at, back to front, kept as `vaultPlat` and so on beside their x
     * (none: the back wall; the game's HALL_FIXTURE_PLATS).
     */
    public const FIXTURE_PLATS = ['bookshelf', 'chair', 'front'];

    /** #1989: the fixtures that turn the other way, kept as `guestbookFlip: true` (the game's HALL_FIXTURE_FLIPS). */
    public const FIXTURE_FLIPS = ['guestbook'];

    /**
     * I948: the Hall Radio, one free in every hall. It is a fixture and never a piece: no pack, storage or box
     * holds one, so it cannot be taken home, sold or copied. Put away it is `radioOff: true` in the fixtures,
     * beside the spot it had. What it plays is the realtime server's (groddle-afternoon-server hall_radio.go).
     */
    public const RADIO = 'radio';
    private const RADIO_KEYS = [self::RADIO, 'radioPlat', 'radioOff'];

    public function __construct(private Seams $minn)
    {
    }

    // —— Reading ——

    #[Route(Method::Get, '/groddle/v1/halls/{id:\d+}', policy: new Policy(Access::SignedIn))]
    public function show(Request $request, string $id): Response
    {
        HallFeatures::guard();
        return Response::json(self::view($this->minn->db, (int) $id, $this->me(), time()));
    }

    /**
     * What a player sees of a group's hall. Everyone: the group (a private one's name is
     * PRIVATE_NAME to anyone outside it), the job, whether it is open, the shop's boxes. Members:
     * their role, the cabinet, the next announcement. Members, or anyone while it is open: the
     * room's decor. Decorators: each box's takings.
     */
    public static function view(Db $db, int $gid, int $me, int $now): array
    {
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        $row = $db->row('SELECT decor, rev, library_decor, library_rev, cabinet, open_until, announced_at FROM ' . $db->table(self::TABLE) . ' WHERE group_id = ?', [$gid]);
        $open = self::openUntil($row, $now);
        $member = $place !== null;
        $decorate = $member && $place['decorate'];
        // Nudgery III, Steward (ours): a member who has learned it may arrange what is in the hall.
        $arrange = $decorate || ($member && self::steward($db, $me));
        $name = $hall['private'] && !$member ? self::PRIVATE_NAME : $hall['name'];
        $out = [
            'group' => ['id' => $gid, 'name' => $name],
            'job' => $hall['job'],
            'member' => $member,
            'role' => $place['role'] ?? null,
            'decorate' => $decorate,
            'arrange' => $arrange,
            'lead' => $member && $place['role'] !== 'member',
            'open' => $open !== null ? ['until' => $open * 1000] : null,
            'nextAnnounce' => $member ? self::nextAnnounce($row, $now) : null,
            'decor' => $member || $open !== null ? self::decorOf($row) : null,
            'rev' => (int) ($row['rev'] ?? 0),
            // I660: this site moves a piece put away in one room into the other (the decor route's `take`).
            'share' => $decorate,
            // The Library's reading room: members, or read-only visitors during an open house (Austin 2026-12-28 Option A).
            'library' => $member || $open !== null ? ['decor' => self::decorOf($row, 'library'), 'rev' => (int) ($row['library_rev'] ?? 0)] : null,
            'cabinet' => $member ? LedgerBoxes::slots(self::CABINET, self::json($row['cabinet'] ?? null)) : null,
            'boxes' => self::boxes($db, $gid, $me),
            // I845: the longest slip a box that sells may have (BoxSlips).
            'slips' => BoxSlips::MAX,
            // I447: this site takes a box's `free`: the most a day its stocker may allow each player.
            'gives' => self::FREE_MAX,
            // I414: the guestbook on its stand; a private group's is read by whoever may see the room.
            'guestbook' => HallGuestbook::card($db, $gid, $me, $member, $member || $open !== null || !$hall['private']),
            // I1226: what the hall's sign says of its group; null for a private one.
            'about' => GroupReports::about($db, $gid),
            // I948: this site keeps where the Hall Radio stands (the fixtures' `radio`).
            'radio' => true,
        ];
        return $out;
    }

    // —— The room's decor ——

    #[Route(Method::Put, '/groddle/v1/halls/{id:\d+}/decor', policy: new Policy(Access::SignedIn))]
    public function decorRoute(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $body = $request->json();
        $op = $body['op'] ?? null;
        $rev = $body['rev'] ?? null;
        if (!is_string($op) || preg_match('/^hd-[0-9a-f]{16}$/', $op) !== 1 || !is_int($rev) || $rev < 0) {
            throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
        }
        $room = $body['room'] ?? 'hall';
        if (!is_string($room) || !in_array($room, self::ROOMS, true)) {
            throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
        }
        // I660: one piece of this class out of the other room's storage, which the caller saw at otherRev.
        $take = $body['take'] ?? null;
        $otherRev = $body['otherRev'] ?? null;
        if ($take !== null && (!is_string($take) || preg_match('/^[a-z0-9_]{1,64}$/', $take) !== 1 || !is_int($otherRev) || $otherRev < 0)) {
            throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
        }
        $decor = self::cleanDecor($body['decor'] ?? null);
        $db = $this->minn->db;
        $ledger = Ledger::fromSeams($this->minn);
        $gid = (int) $id;
        if ($take !== null) {
            $this->needLibrary($gid);
        }
        $out = Ledger::atomically($db, fn () => self::decorate($db, $ledger, Economy::shared(), $op, $gid, $me, $rev, $decor, time(), $room, $take, $otherRev ?? 0));
        if ($out['status'] === 'settled' && empty($out['again'])) {
            $told = [$room => $out['rev']];
            if ($take !== null) {
                $told[$out['other']['room']] = $out['other']['rev'];
            }
            foreach ($told as $which => $at) {
                $this->tell('hall_note', ['group' => $gid, 'job' => $out['job'], 'kind' => 'decor', 'rev' => $at] + ($which === 'library' ? ['room' => 'library'] : []));
            }
        }
        unset($out['job']);
        if ($out['status'] === 'refused') {
            $out['message'] = $out['text'] ?? self::TEXT_HALL_CANT; // the words the game shows (it reads message)
        }
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /** I660: pieces move between the Hall Room and the Library only once the Library is built, as the realtime server keeps it. */
    private function needLibrary(int $gid): void
    {
        $hall = self::hallOf($this->minn->db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $built = (new HallLibrary($this->minn))->libraryBuilt($hall['job']);
        if ($built !== true) {
            throw $built === null
                ? new RestError('groddle_hall_offline', HallLibrary::TEXT_LIBRARY_OFFLINE, 503)
                : new RestError('groddle_hall_library', self::TEXT_NO_LIBRARY, 409);
        }
    }

    /**
     * A decor change in the caller's transaction: the group's hall row locked, the op settled once,
     * the rev the caller saw still the hall's, the hall's holdings not lowered (what is in the hall
     * is the hall's), then what the change adds moved from the caller's ledger into the hall.
     *
     * Both rooms are on the one locked row and are counted together (I660). `$take`: one piece of that
     * class comes out of the other room's storage in the same change (it was at `$otherRev` when the
     * caller saw it), so it is in one room or the other and never both, and both revs go up: a layout
     * of either room made before is stale.
     */
    public static function decorate(Db $db, Ledger $ledger, Economy $economy, string $op, int $gid, int $me, int $rev, array $decor, int $now, string $room = 'hall', ?string $take = null, int $otherRev = 0): array
    {
        $lib = $room === 'library';
        $otherRoom = $lib ? 'hall' : 'library';
        $otherCol = $lib ? 'rev' : 'library_rev';
        $revCol = $lib ? 'library_rev' : 'rev';
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $row = self::lock($db, $gid, $hall['job'], $now);
        $again = self::again($db, $op, $me, $lib ? 'libdecor' : 'decor');
        $other = self::decorOf($row, $otherRoom);
        $seen = static fn (array $d, int $at): array => ['room' => $otherRoom, 'rev' => $at, 'decor' => $d];
        if ($again !== null) {
            // The other room as it is now (the op's answer keeps only what the op settled).
            return $again + ['job' => $hall['job']] + ($take !== null ? ['other' => $seen($other, (int) ($row[$otherCol] ?? 0))] : []);
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null) {
            throw new RestError('groddle_hall_decorate', self::TEXT_DECORATE, 403);
        }
        $was = self::decorOf($row, $room);
        // (A stale change is told so first, with the room as it is now, before what it may change is checked.)
        $stale = (int) ($row[$revCol] ?? 0) !== $rev;
        if ($stale || $take !== null && (int) ($row[$otherCol] ?? 0) !== $otherRev) {
            throw new RestError('groddle_hall_rev', self::TEXT_REV, 409, [], ['rev' => (int) ($row[$revCol] ?? 0), 'decor' => $was] + ($take !== null ? ['other' => $seen($other, (int) ($row[$otherCol] ?? 0))] : []));
        }
        // I703: a game open since before the lamp came sends the room without it: it is put away, not lost.
        $decor = self::healed($decor, $was, self::grants($row, $room));
        $decor = self::radioKept($decor, $was);
        // Nudgery III, Steward (ours, Austin 2026-12-12: the simplified Nudgery plan): a member the group
        // does not let decorate, who has learned it, may arrange: the same pieces with the same everything,
        // only where they stand (and the vault and the cabinet). Anything else needs the decorate right.
        if (!$place['decorate'] && $take !== null) {
            throw new RestError('groddle_hall_decorate', self::TEXT_DECORATE, 403);
        }
        if (!$place['decorate']) {
            // #1442: any group member may toggle or dim existing hall/library lamps once the room is set out.
            $lightOnly = self::lightOnly($was, $decor);
            if (!$lightOnly && !self::steward($db, $me)) {
                throw new RestError('groddle_hall_decorate', self::TEXT_DECORATE, 403);
            }
            if (!$lightOnly && !self::arrangeOnly($was, $decor)) {
                throw new RestError('groddle_hall_arrange', self::TEXT_ARRANGE, 403);
            }
        }
        $otherNow = $other;
        if ($take !== null) {
            $otherNow = self::taken($other, $take);
            if ($otherNow === null) {
                throw new RestError('groddle_hall_gone', self::TEXT_TAKE_GONE, 409, [], ['rev' => $rev, 'decor' => $was, 'other' => $seen($other, $otherRev)]);
            }
        }
        // I660: both rooms counted together, so a piece moved between them neither comes from a pack nor leaves the hall.
        $before = self::both($was, $other);
        $after = self::both($decor, $otherNow);
        $gave = [];
        $got = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $c) {
            $d = ($after[$c] ?? 0) - ($before[$c] ?? 0);
            if ($d > 0) {
                $gave[$c] = $d;
            } elseif ($d < 0) {
                $got[$c] = -$d;
            }
        }
        if ($got !== [] || self::unstrungTree($was, $decor)) {
            $ledger->log($me, 'refuse', ['hall' => $op, 'why' => 'halls'], $now);
            return ['status' => 'refused', 'why' => 'halls', 'text' => self::TEXT_HALLS_OWN, 'job' => $hall['job']];
        }
        foreach ($gave as $c => $n) {
            if ($c === 'contraband') {
                $ledger->log($me, 'refuse', ['hall' => $op, 'why' => 'cant'], $now);
                return ['status' => 'refused', 'why' => 'cant', 'text' => self::TEXT_HALL_CANT, 'job' => $hall['job']];
            }
        }
        // Only furniture the game has, in styles it offers here (Austin 2026-12-24): what the change adds, never what
        // the hall already holds.
        $odd = HallFurniture::refusal([$was, $other], [$decor, $otherNow]);
        if ($odd !== null) {
            $ledger->log($me, 'refuse', ['hall' => $op, 'why' => $odd], $now);
            return ['status' => 'refused', 'why' => $odd, 'text' => $odd === 'style' ? self::TEXT_HALL_STYLE : self::TEXT_HALL_CANT, 'job' => $hall['job']];
        }
        // #1559: the halls' own kit pieces are in no pack (they never leave a hall), so nobody can give one.
        // The two rooms together hold at most what they had, or their kits. More was a game that put the kit back
        // in storage when the room's storage had been saved empty: refused, as it would be a free copy.
        if (self::kitOver($before, $after) !== []) {
            $ledger->log($me, 'refuse', ['hall' => $op, 'why' => 'kit'], $now);
            return ['status' => 'refused', 'why' => 'kit', 'text' => self::TEXT_KIT_HAVE, 'job' => $hall['job']];
        }
        // A class the ledger carries moves through it (the decorator must hold it); one it does not
        // carry (much furniture, trophies: not in data/economy.json) moves in the trade row only, which
        // the save applies once, as LedgerMath::holdings trusts the save for those: so the save must show it.
        $state = $ledger->lock($me, $now);
        $items = $state['items'];
        $kit = self::HALL_KIT + self::LIBRARY_KIT; // in no pack: kitOver() above is its rule
        $loose = array_filter($gave, static fn (int $n, int|string $c): bool => !$economy->tradeable((string) $c) && !isset($kit[$c]), ARRAY_FILTER_USE_BOTH);
        if (HallFurniture::short($db, $ledger, $me, $loose, $now) !== null) {
            $ledger->log($me, 'refuse', ['hall' => $op, 'why' => 'short'], $now);
            return ['status' => 'refused', 'why' => 'short', 'text' => self::TEXT_SHORT, 'job' => $hall['job']];
        }
        foreach ($gave as $c => $n) {
            if (!$economy->tradeable((string) $c)) {
                continue;
            }
            if ((int) ($items[$c] ?? 0) < $n) {
                $ledger->log($me, 'refuse', ['hall' => $op, 'why' => 'short'], $now);
                return ['status' => 'refused', 'why' => 'short', 'text' => self::TEXT_SHORT, 'job' => $hall['job']];
            }
            $items[$c] -= $n;
        }
        foreach ($got as $c => $n) {
            if ($economy->tradeable((string) $c)) {
                $items[$c] = ($items[$c] ?? 0) + $n;
            }
        }
        $stamp = gmdate('Y-m-d H:i:s', $now);
        if ($gave !== [] || $got !== []) {
            LedgerBoxes::move($db, $me, $state['currants'], $items, $state['items'], $now);
            LedgerBoxes::trade($db, $op, $me, LedgerBoxes::goods($gave, 0), LedgerBoxes::goods($got, 0), $stamp);
            $ledger->log($me, 'hall', ['hall' => $op, 'group' => $gid, 'gave' => (object) $gave, 'got' => (object) $got], $now);
        }
        $next = (int) ($row[$revCol] ?? 0) + 1;
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET ' . ($lib ? 'library_decor' : 'decor') . " = ?, {$revCol} = ?, updated_at = ? WHERE group_id = ?", [self::kept($decor, $room), $next, $stamp, $gid]);
        $out = ['status' => 'settled', 'op' => $op, 'rev' => $next, 'decor' => $decor, 'gave' => (object) $gave, 'got' => (object) $got];
        self::record($db, $op, $gid, $me, $lib ? 'libdecor' : 'decor', $take ?? '', $take !== null ? 1 : 0, 0, $out, $now);
        if ($take !== null) {
            $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET ' . ($lib ? 'decor' : 'library_decor') . " = ?, {$otherCol} = ? WHERE group_id = ?", [self::kept($otherNow, $otherRoom), $otherRev + 1, $gid]);
            $out['other'] = $seen($otherNow, $otherRev + 1);
        }
        return $out + ['job' => $hall['job']];
    }

    /** A room's layout as it is stored: the Hall Room's with the mark that its lamp was given (HALL_LAMP). */
    private static function kept(array $decor, string $room): string
    {
        return self::encode($room === 'library' ? $decor : $decor + [self::LAMP_GIVEN => true]);
    }

    /** What two rooms hold together, by class. @return array<string, int> */
    private static function both(array $a, array $b): array
    {
        $out = self::holdings($a);
        foreach (self::holdings($b) as $c => $n) {
            $out[$c] = ($out[$c] ?? 0) + $n;
        }
        return $out;
    }

    /**
     * I660: a room's layout with one `$class` taken out of its storage, or null when none is put away. A
     * plain one goes first, then the first upgraded one, as the game places them (js/home-decor.js
     * placeFurniture). A room nobody has decorated yet has its kit standing out (hallux), not put away.
     */
    public static function taken(array $decor, string $class): ?array
    {
        $n = (int) ($decor['storage'][$class] ?? 0);
        $out = !empty($decor['fresh']) ? (int) ((self::HALL_KIT + self::LIBRARY_KIT)[$class] ?? 0) : 0;
        if ($n - $out < 1) {
            return null;
        }
        $styles = $decor['styles'][$class] ?? null;
        if (is_array($styles) && array_is_list($styles) && count($styles) >= $n) {
            array_shift($styles);
            $decor['styles'][$class] = $styles;
            if ($styles === []) {
                unset($decor['styles'][$class]);
            }
            if ($decor['styles'] === []) {
                unset($decor['styles']);
            }
        }
        $decor['storage'][$class] = $n - 1;
        if ($n === 1) {
            unset($decor['storage'][$class]);
        }
        return $decor;
    }

    /**
     * What a room's stored layout is owed: the hall's one lamp (HALL_LAMP), and, for a room saved before rooms
     * kept a storage (no storage key), the kit pieces it does not have standing (the game's
     * js/group-hall-library.js hallSavedStorage works out the same). Both once: a save writes the storage and the mark.
     *
     * @return array<string, int>
     */
    private static function grants(?array $row, string $room): array
    {
        $lib = $room === 'library';
        $d = self::json($row[$lib ? 'library_decor' : 'decor'] ?? null);
        $saved = is_array($d) && !array_is_list($d);
        $out = [];
        if ($saved && !isset($d['storage'])) {
            $has = self::holdings(['placed' => $d['placed'] ?? []]);
            foreach ($lib ? self::LIBRARY_KIT : self::HALL_KIT as $c => $n) {
                if ($n > ($has[$c] ?? 0)) {
                    $out[$c] = $n - ($has[$c] ?? 0);
                }
            }
        }
        if (!$lib && !($saved && ($d[self::LAMP_GIVEN] ?? null) === true)) {
            $out[self::HALL_LAMP] = 1;
        }
        return $out;
    }

    /**
     * A layout sent, its storage always there (so it is never read as one from before rooms kept a storage),
     * with whatever it is short of `$was` put back in it as far as `$grants` goes: what the room was only just
     * given, which the game that made the layout had not seen.
     */
    private static function healed(array $decor, array $was, array $grants): array
    {
        $decor['storage'] ??= [];
        if ($grants === []) {
            return $decor;
        }
        $had = self::holdings($was);
        $has = self::holdings($decor);
        foreach ($grants as $c => $n) {
            $short = min($n, ($had[$c] ?? 0) - ($has[$c] ?? 0));
            if ($short > 0) {
                $decor['storage'][$c] = ($decor['storage'][$c] ?? 0) + $short;
            }
        }
        ksort($decor['storage']);
        return $decor;
    }

    /**
     * I948: a game from before the Hall Radio drops its keys from the fixtures (one with it always sends its spot
     * once anything is kept): the radio stays where it was, or put away.
     */
    private static function radioKept(array $decor, array $was): array
    {
        $had = array_intersect_key((array) ($was['fixtures'] ?? []), array_flip(self::RADIO_KEYS));
        if ($had !== [] && !isset($decor['fixtures'][self::RADIO])) {
            $decor['fixtures'] = array_diff_key((array) ($decor['fixtures'] ?? []), array_flip(self::RADIO_KEYS)) + $had;
        }
        return $decor;
    }

    /**
     * #1559: the halls' kit classes (HALL_KIT, LIBRARY_KIT) of which `$after` holds more than
     * max(`$before`, the kits): {class: how many over}. Both are what the two rooms hold together (I660),
     * as holdings() counts it.
     *
     * @return array<string, int>
     */
    public static function kitOver(array $before, array $after): array
    {
        $over = [];
        foreach (self::HALL_KIT + self::LIBRARY_KIT as $c => $kit) {
            $most = max($before[$c] ?? 0, $kit);
            if (($after[$c] ?? 0) > $most) {
                $over[$c] = ($after[$c] ?? 0) - $most;
            }
        }
        return $over;
    }

    /** Whether the player has learned Nudgery III, Steward (the learned skills of their stored save). */
    public static function steward(Db $db, int $me): bool
    {
        return in_array(self::STEWARD, HomeYard::learned(Neighbours::storedState($db, $me)), true);
    }

    /**
     * Whether `$now` only arranges `$was` (Nudgery III): the same pieces (by id, once each) with every
     * field the same but ARRANGE_FIELDS, each of those well formed, the vault and cabinet anywhere
     * cleanDecor allows, and everything else in the layout (walls, storage, styles, ...) unchanged. Putting the
     * Hall Radio away (I948), or out again, is not arranging.
     */
    public static function arrangeOnly(array $was, array $now): bool
    {
        $rest = static function (array $d): ?array {
            $rows = [];
            foreach ((array) ($d['placed'] ?? []) as $row) {
                $id = is_array($row) ? ($row['id'] ?? null) : null;
                if (!is_int($id) || isset($rows[$id])) {
                    return null;
                }
                foreach (self::ARRANGE_FIELDS as $f) {
                    unset($row[$f]);
                }
                $rows[$id] = self::canon($row);
            }
            ksort($rows);
            unset($d['placed'], $d['fixtures']);
            if (empty($d['storage'])) {
                unset($d['storage']); // #1559: an empty storage kept is the same as none
            }
            return ['rest' => self::canon($d), 'rows' => $rows];
        };
        foreach ((array) ($now['placed'] ?? []) as $row) {
            if (!is_array($row) || !self::arrangedWell($row)) {
                return false;
            }
        }
        if (!empty($was['fixtures']['radioOff']) !== !empty($now['fixtures']['radioOff'])) {
            return false;
        }
        $a = $rest($was);
        $b = $rest($now);
        return $a !== null && $b !== null && self::encode($a) === self::encode($b);
    }

    /** A piece's arranged fields are what the game writes: numbers, a host id, a plat name, a side, a lean. */
    private static function arrangedWell(array $row): bool
    {
        $num = static fn (mixed $v): bool => (is_int($v) || is_float($v)) && is_finite((float) $v) && abs((float) $v) <= 100000;
        foreach (['x', 'y', 'z', 'sink'] as $f) {
            if (array_key_exists($f, $row) && $row[$f] !== null && !$num($row[$f])) {
                return false;
            }
        }
        if (array_key_exists('on', $row) && $row['on'] !== null && !(is_int($row['on']) && $row['on'] > 0)) {
            return false;
        }
        if (array_key_exists('plat', $row) && $row['plat'] !== null && !(is_string($row['plat']) && strlen($row['plat']) <= 64)) {
            return false;
        }
        if (array_key_exists('facingRight', $row) && !is_bool($row['facingRight'])) {
            return false;
        }
        if (array_key_exists('light', $row) && $row['light'] !== null && !self::validLightLevel($row['light'])) {
            return false;
        }
        // #1984: the holder a wall piece draws in when it is brought in front (js/home-decor.js WALL_OVER_HOLDERS).
        if (array_key_exists('over', $row) && $row['over'] !== null && !in_array($row['over'], ['rug', 'bookshelf', 'chair'], true)) {
            return false;
        }
        return !array_key_exists('tilt', $row) || (is_int($row['tilt']) && abs($row['tilt']) <= 8);
    }

    /** #1442: a lamp's dimmer level is a finite number in [0, 1]. */
    private static function validLightLevel(mixed $v): bool
    {
        return (is_int($v) || is_float($v)) && is_finite((float) $v) && (float) $v >= 0.0 && (float) $v <= 1.0;
    }

    /**
     * #1442: whether `$now` only changes `light` levels on existing placed pieces of `$was`, leaving
     * everything else (positions, pieces, fixtures, walls, storage, styles) unchanged.
     */
    public static function lightOnly(array $was, array $now): bool
    {
        if (!empty($was['fresh'])) {
            return false;
        }
        $strip = static function (array $d): ?array {
            $rows = [];
            foreach ((array) ($d['placed'] ?? []) as $row) {
                $id = is_array($row) ? ($row['id'] ?? null) : null;
                if (!is_int($id) || isset($rows[$id])) {
                    return null;
                }
                unset($row['light']);
                $rows[$id] = self::canon($row);
            }
            ksort($rows);
            unset($d['placed']);
            if (empty($d['storage'])) {
                unset($d['storage']); // #1559: an empty storage kept is the same as none
            }
            return ['rest' => self::canon($d), 'rows' => $rows];
        };
        foreach ((array) ($now['placed'] ?? []) as $row) {
            if (!is_array($row)) {
                return false;
            }
            if (array_key_exists('light', $row) && $row['light'] !== null && !self::validLightLevel($row['light'])) {
                return false;
            }
        }
        $a = $strip($was);
        $b = $strip($now);
        return $a !== null && $b !== null && self::encode($a) === self::encode($b);
    }

    /** A value with every object's keys in order, so two layouts compare by what they hold. */
    private static function canon(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        $out = array_map(static fn (mixed $x): mixed => self::canon($x), $v);
        if (!array_is_list($out)) {
            ksort($out);
        }
        return $out;
    }

    /**
     * Everything a layout holds, by class (the game's js/home-decor.js rows, as LedgerMath::holdings
     * counts a house's): each placed piece (1), a display box's display ({classTsid, count}), a
     * cabinet's slots ({classTsid, count}, and a bag stored whole: its own contents), and a trophy
     * case's trophies (class names, 1 each; js/old-house-storage.js normalizeCaseTrophies), and the
     * hall's own storage ({class: n}: its pieces picked up, not standing in the room).
     *
     * @return array<string, int>
     */
    public static function holdings(array $decor): array
    {
        $out = [];
        $add = static function (mixed $c, mixed $n) use (&$out): void {
            $k = LedgerMath::count($n);
            if (is_string($c) && preg_match('/^[a-z0-9_]{1,64}$/', $c) === 1 && $k > 0) {
                $out[$c] = ($out[$c] ?? 0) + $k;
            }
        };
        foreach ((array) ($decor['placed'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $add($row['classTsid'] ?? null, 1);
            if (is_array($row['display'] ?? null)) {
                $add($row['display']['classTsid'] ?? null, $row['display']['count'] ?? 0);
            }
            foreach (is_array($row['contents'] ?? null) ? $row['contents'] : [] as $slot) {
                if (is_array($slot)) {
                    $add($slot['classTsid'] ?? null, $slot['count'] ?? 0);
                    foreach (is_array($slot['contents'] ?? null) ? $slot['contents'] : [] as $it) {
                        if (is_array($it)) {
                            $add($it['classTsid'] ?? null, $it['count'] ?? 0);
                        }
                    }
                }
            }
            foreach (is_array($row['trophies'] ?? null) ? $row['trophies'] : [] as $t) {
                $add($t, 1);
            }
        }
        foreach (is_array($decor['storage'] ?? null) ? $decor['storage'] : [] as $c => $n) {
            $add($c, $n);
        }
        ksort($out);
        return $out;
    }

    /**
     * A layout as sent: an object with a list of at most DECOR_MAX_PIECES pieces, and the hall's
     * own storage as a house room keeps it (storage {class: n}, each 0 to STORED_MAX, at most
     * DECOR_MAX_PIECES classes; styles {class: style}, the same classes' upgraded styles), and where
     * the Hall Room's vault, cabinet and guestbook stand (fixtures {vault, cabinet, guestbook}: x 0 to FIXTURE_X_MAX;
     * #1595: and {vaultPlat, ...}: one of FIXTURE_PLATS; #1989: and {guestbookFlip}: true; I948: the radio too, and
     * {radioOff}: true while it is put away).
     */
    public static function cleanDecor(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw) && $raw !== []) {
            throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
        }
        // The hall's own pieces not standing in the room (picked up): a house room's storage.
        $storage = $raw['storage'] ?? [];
        // #1559: a storage sent, even empty, is kept (an empty one says every piece is out in the room,
        // not "never saved": a game that reads a missing storage as the starting kit would copy it).
        $sentStorage = isset($raw['storage']);
        if ($storage === [] || $storage === null) {
            $storage = [];
        } elseif (!is_array($storage) || array_is_list($storage) || count($storage) > self::DECOR_MAX_PIECES) {
            throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
        }
        $kept = [];
        foreach ($storage as $c => $n) {
            if (!is_string($c) || preg_match('/^[a-z0-9_]{1,64}$/', $c) !== 1 || !is_int($n) || $n < 0) {
                throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
            }
            if ($n > 0) {
                $kept[$c] = min(self::STORED_MAX, $n);
            }
        }
        ksort($kept);
        $styles = $raw['styles'] ?? [];
        if ($styles === [] || $styles === null) {
            $styles = [];
        } elseif (!is_array($styles) || array_is_list($styles) || count($styles) > self::DECOR_MAX_PIECES) {
            throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
        }
        foreach ($styles as $c => $v) {
            if (!is_string($c) || preg_match('/^[a-z0-9_]{1,64}$/', $c) !== 1 || !(is_string($v) || is_array($v))) {
                throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
            }
        }
        // Lane hallfixtures: where the vault, the cabinet and the guestbook stand (whole room px), or none.
        $fixtures = $raw['fixtures'] ?? [];
        if ($fixtures === null) {
            $fixtures = [];
        } elseif (!is_array($fixtures) || array_is_list($fixtures) && $fixtures !== []) {
            throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
        }
        foreach ($fixtures as $id => $x) {
            // #1595: a fixture's depth ('bookshelf', the back wall, is kept as none).
            if (is_string($id) && str_ends_with($id, 'Plat') && in_array(substr($id, 0, -4), self::FIXTURES, true)) {
                if (!is_string($x) || !in_array($x, self::FIXTURE_PLATS, true)) {
                    throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
                }
                if ($x === 'bookshelf') {
                    unset($fixtures[$id]);
                }
                continue;
            }
            if (is_string($id) && str_ends_with($id, 'Flip') && in_array(substr($id, 0, -4), self::FIXTURE_FLIPS, true)) {
                if (!is_bool($x)) {
                    throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
                }
                if (!$x) {
                    unset($fixtures[$id]);
                }
                continue;
            }
            if ($id === 'radioOff') {
                if (!is_bool($x)) {
                    throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
                }
                if (!$x) {
                    unset($fixtures[$id]);
                }
                continue;
            }
            if (!in_array($id, self::FIXTURES, true) || !is_int($x) || $x < 0 || $x > self::FIXTURE_X_MAX) {
                throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
            }
        }
        // #1335 (I491): the Group Hall Cabinet's chosen upgrade style and owned style history.
        $cabinetStyle = $raw['cabinetStyle'] ?? null;
        if ($cabinetStyle !== null) {
            if (!is_string($cabinetStyle) || ($cabinetStyle !== '' && preg_match('/^[0-9]{1,6}$/', $cabinetStyle) !== 1)) {
                throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
            }
        }
        // #1333 / #1335 (I491, Job 33): the Group Hall Vault's chosen style ('', guild, timber, copper, stone, gilded).
        $vaultStyle = $raw['vaultStyle'] ?? null;
        if ($vaultStyle !== null) {
            if (!is_string($vaultStyle) || ($vaultStyle !== '' && preg_match('/^(?:guild|timber|copper|stone|gilded)$/', $vaultStyle) !== 1)) {
                throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
            }
        }
        $cabinetHistory = $raw['cabinetHistory'] ?? null;
        $cleanCabinetHistory = [];
        if ($cabinetHistory !== null) {
            if (!is_array($cabinetHistory) || !array_is_list($cabinetHistory) || count($cabinetHistory) > 64) {
                throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
            }
            foreach ($cabinetHistory as $entry) {
                if (!is_array($entry)) {
                    throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
                }
                $from = (string) ($entry['from'] ?? '');
                $to = (string) ($entry['to'] ?? '');
                $when = $entry['when'] ?? 0;
                if (preg_match('/^[0-9]{1,6}$/', $from) !== 1 || preg_match('/^[0-9]{1,6}$/', $to) !== 1 || !is_int($when) || $when < 0) {
                    throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
                }
                $cleanCabinetHistory[] = ['from' => $from, 'to' => $to, 'when' => $when];
            }
        }
        unset($raw['fresh'], $raw[self::LAMP_GIVEN]); // the site's own words for a room, never the game's
        unset($raw['storage'], $raw['styles'], $raw['stored'], $raw['fixtures'], $raw['cabinetStyle'], $raw['cabinetHistory'], $raw['vaultStyle']);
        if ($fixtures !== []) {
            $raw['fixtures'] = $fixtures;
        }
        if (is_string($cabinetStyle) && $cabinetStyle !== '') {
            $raw['cabinetStyle'] = $cabinetStyle;
        }
        if (is_string($vaultStyle) && $vaultStyle !== '') {
            $raw['vaultStyle'] = $vaultStyle;
        }
        if ($cleanCabinetHistory !== []) {
            $raw['cabinetHistory'] = $cleanCabinetHistory;
        }
        if ($kept !== [] || $sentStorage) {
            $raw['storage'] = $kept;
        }
        if ($styles !== []) {
            $raw['styles'] = $styles;
        }
        $placed = $raw['placed'] ?? [];
        if (!is_array($placed) || !array_is_list($placed)) {
            throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
        }
        if (count($placed) > self::DECOR_MAX_PIECES) {
            throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BIG, 400);
        }
        $cleanPlaced = [];
        foreach ($placed as $row) {
            if (!is_array($row) || !is_string($row['classTsid'] ?? null) || preg_match('/^[a-z0-9_]{1,64}$/', $row['classTsid']) !== 1) {
                throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
            }
            if ($row['classTsid'] === 'glitchmas_tree') {
                foreach (['lit', 'strung'] as $flag) {
                    if (array_key_exists($flag, $row) && !is_bool($row[$flag])) {
                        throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
                    }
                }
            } else {
                unset($row['lit'], $row['strung']);
            }
            if (array_key_exists('light', $row)) {
                if ($row['light'] === null) {
                    unset($row['light']);
                } elseif (!self::validLightLevel($row['light'])) {
                    throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BAD, 400);
                }
            }
            $cleanPlaced[] = $row;
        }
        $raw['placed'] = $cleanPlaced;
        if (strlen(self::encode($raw)) > self::DECOR_MAX_BYTES) {
            throw new RestError('groddle_hall_decor', self::TEXT_DECOR_BIG, 400);
        }
        return $raw;
    }

    /**
     * Once a String of Lights is strung on a Group Hall's Glitchmas Tree, it belongs to the hall:
     * reject any decor change that removes or unstrings a previously strung glitchmas_tree.
     */
    private static function unstrungTree(array $was, array $decor): bool
    {
        $wasIds = [];
        $wasCount = 0;
        foreach ((array) ($was['placed'] ?? []) as $row) {
            if (is_array($row) && ($row['classTsid'] ?? null) === 'glitchmas_tree' && ($row['strung'] ?? null) === true) {
                $wasCount++;
                if (is_int($row['id'] ?? null)) {
                    $wasIds[$row['id']] = true;
                }
            }
        }
        if ($wasCount === 0) {
            return false;
        }
        $nowIds = [];
        $nowCount = 0;
        foreach ((array) ($decor['placed'] ?? []) as $row) {
            if (is_array($row) && ($row['classTsid'] ?? null) === 'glitchmas_tree' && ($row['strung'] ?? null) === true) {
                $nowCount++;
                if (is_int($row['id'] ?? null)) {
                    $nowIds[$row['id']] = true;
                }
            }
        }
        if ($nowCount < $wasCount) {
            return true;
        }
        foreach ($wasIds as $id => $_) {
            if (!isset($nowIds[$id])) {
                return true;
            }
        }
        return false;
    }

    // —— Open house ——

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/open', policy: new Policy(Access::SignedIn))]
    public function openRoute(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $db = $this->minn->db;
        $gid = (int) $id;
        $out = Ledger::atomically($db, fn () => self::open($db, $gid, $me, time()));
        $this->tell('hall_open', ['group' => $gid, 'job' => $out['job'], 'name' => $out['name'], 'until' => $out['open']['until'], 'by' => $this->nameOf($me), 'announce' => $out['announced']]);
        unset($out['job'], $out['name']);
        return Response::json($out);
    }

    #[Route(Method::Delete, '/groddle/v1/halls/{id:\d+}/open', policy: new Policy(Access::SignedIn))]
    public function closeRoute(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $db = $this->minn->db;
        $gid = (int) $id;
        $out = Ledger::atomically($db, fn () => self::close($db, $gid, $me, time()));
        $this->tell('hall_open', ['group' => $gid, 'job' => $out['job'], 'name' => $out['name'], 'until' => 0, 'by' => $this->nameOf($me), 'announce' => false]);
        return Response::json(['open' => null]);
    }

    /**
     * Opens the hall for OPEN_SECONDS (already open: as it is). Announced when Global last heard
     * this group's hall ANNOUNCE_EVERY ago or never. {open: {until ms}, announced, nextAnnounce ms}.
     */
    public static function open(Db $db, int $gid, int $me, int $now): array
    {
        [$hall, $row] = self::officer($db, $gid, $me, $now);
        $until = self::openUntil($row, $now);
        $announced = false;
        if ($until === null) {
            $until = $now + self::OPEN_SECONDS;
            $last = self::unix($row['announced_at'] ?? null);
            $announced = $last === null || $last <= $now - self::ANNOUNCE_EVERY;
            $stamp = gmdate('Y-m-d H:i:s', $now);
            $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET open_until = ?' . ($announced ? ', announced_at = ?' : '') . ', updated_at = ? WHERE group_id = ?', $announced ? [gmdate('Y-m-d H:i:s', $until), $stamp, $stamp, $gid] : [gmdate('Y-m-d H:i:s', $until), $stamp, $gid]);
            $row['announced_at'] = $announced ? $stamp : ($row['announced_at'] ?? null);
        }
        return ['open' => ['until' => $until * 1000], 'announced' => $announced, 'nextAnnounce' => self::nextAnnounce($row, $now), 'job' => $hall['job'], 'name' => $hall['private'] ? self::PRIVATE_NAME : $hall['name']];
    }

    public static function close(Db $db, int $gid, int $me, int $now): array
    {
        [$hall] = self::officer($db, $gid, $me, $now);
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET open_until = NULL, updated_at = ? WHERE group_id = ?', [gmdate('Y-m-d H:i:s', $now), $gid]);
        return ['job' => $hall['job'], 'name' => $hall['private'] ? self::PRIVATE_NAME : $hall['name']];
    }

    // —— Upgrades ——

    /**
     * The administrator or an officer starts the hall's next upgrade (Austin 2026-12-07: the founder
     * and officers decide). The realtime server keeps the hall's projects, so it decides whether this
     * one may start now (the hall owned, the one before it finished); the members then build it.
     * The service call is hall_up_start {job, key, group, by} (RealtimeCall names are at most 16
     * characters); the server answers {status: "started" | "already"} or {status: "refused", why, text}.
     * {status: "started", key} or {status: "refused", why, text} (409; 503 when it does not answer).
     */
    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/upgrade', policy: new Policy(Access::SignedIn))]
    public function upgradeRoute(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $key = $request->json()['key'] ?? null;
        if (!is_string($key) || !in_array($key, self::UPGRADES, true)) {
            throw new RestError('groddle_hall_upgrade', self::TEXT_UPGRADE_BAD, 400);
        }
        $db = $this->minn->db;
        $gid = (int) $id;
        $hall = Ledger::atomically($db, fn () => self::upgrader($db, $gid, $me, time()));
        $answer = null;
        try {
            $answer = (new RealtimeCall($this->minn))->post('hall_up_start', ['job' => $hall['job'], 'key' => $key, 'group' => $gid, 'by' => $this->nameOf($me)]);
        } catch (\Throwable) {
        }
        if ($answer === null) {
            return Response::json(['status' => 'refused', 'why' => 'offline', 'text' => self::TEXT_UPGRADE_OFFLINE], 503);
        }
        // "already": an officer or the founder started it first (the realtime server's hall_up_start).
        if ((int) ($answer['http'] ?? 200) >= 400 || !in_array($answer['status'] ?? '', ['started', 'already'], true)) {
            // hallux: a refusal without words says what it means: the realtime server's 400 is an upgrade this
            // hall's board does not offer, its 503 that it is starting up (group_hall_upgrades.go).
            $http = (int) ($answer['http'] ?? 200);
            $fallback = $http === 400 ? self::TEXT_UPGRADE_UNKNOWN : ($http >= 500 ? self::TEXT_UPGRADE_OFFLINE : self::TEXT_WRONG);
            $text = is_string($answer['text'] ?? null) && $answer['text'] !== '' ? $answer['text'] : $fallback;
            return Response::json(['status' => 'refused', 'why' => is_string($answer['why'] ?? null) ? $answer['why'] : 'server', 'text' => $text], 409);
        }
        return Response::json(['status' => 'started', 'key' => $key]);
    }

    /** The hall, for its administrator or an officer to start an upgrade. */
    public static function upgrader(Db $db, int $gid, int $me, int $now): array
    {
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null || $place['role'] === 'member') {
            throw new RestError('groddle_hall_upgrade_role', self::TEXT_UPGRADE_ROLE, 403);
        }
        return $hall;
    }

    /** The hall and its locked row, for its administrator or an officer. */
    private static function officer(Db $db, int $gid, int $me, int $now): array
    {
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null || $place['role'] === 'member') {
            throw new RestError('groddle_hall_open_role', self::TEXT_OPEN_ROLE, 403);
        }
        return [$hall, self::lock($db, $gid, $hall['job'], $now)];
    }

    // —— The shop, for its decorators ——

    #[Route(Method::Put, '/groddle/v1/halls/{id:\d+}/boxes/{uid:\d+}', policy: new Policy(Access::SignedIn))]
    public function priceRoute(Request $request, string $id, string $uid): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $price = $request->json()['price'] ?? null;
        if (!is_int($price) || $price < 0 || $price > self::PRICE_MAX) {
            throw new RestError('groddle_box_invalid', 'Name a price of 0 to 9999999 currants.', 400);
        }
        // I447: how many each player may take a day from a box given away (its price is then 0). An older game sends none, so its price ends the giving.
        $free = $request->json()['free'] ?? 0;
        if (!is_int($free) || $free < 0 || $free > self::FREE_MAX || ($free > 0 && $price > 0)) {
            throw new RestError('groddle_box_invalid', self::TEXT_FREE_LIMIT, 400);
        }
        $db = $this->minn->db;
        $gid = (int) $id;
        $box = Ledger::atomically($db, fn () => self::price($db, $gid, $me, (int) $uid, $price, time(), $free, BoxSlips::named($request->json())));
        if ($box['class'] !== '') {
            $who = $this->nameOf($me);
            $name = Economy::shared()->name($box['class'], 2);
            $this->tell('hall_note', ['group' => $gid, 'job' => $box['job'], 'kind' => 'shop', 'uid' => (int) $uid,
                'text' => match (true) {
                    $price > 0 => "{$who} priced the hall's {$name} at " . number_format($price) . ' currants each.',
                    $free > 0 => "{$who} is giving away the hall's {$name}, {$free} a day for each player.",
                    $box['free'] > 0 => "{$who} stopped giving away the hall's {$name}.",
                    default => "{$who} stopped selling the hall's {$name}.",
                }]);
        }
        return Response::json(['boxes' => self::boxes($db, $gid, $me)]);
    }

    /**
     * The box's stocker reprices it (a free box: a member who may decorate), or gives its things away
     * (I447: `free` a day to each player, the price 0). A price always ends the giving. `free` in the
     * answer is what the box gave before. I845: `slip`, the stocker's few words, cleaned (BoxSlips::named;
     * false leaves them); only a box with something for sale has one.
     */
    public static function price(Db $db, int $gid, int $me, int $uid, int $price, int $now, int $free = 0, string|false|null $slip = false): array
    {
        [$hall, $box] = self::boxFor($db, $gid, $me, $uid, $now, true);
        $t = $db->table(self::BOXES_TABLE);
        $was = (string) ($box['slip'] ?? '') !== '' ? (string) $box['slip'] : null;
        $slip = $price > 0 && (int) $box['stock'] > 0 ? ($slip === false ? $was : $slip) : null;
        $db->execute("UPDATE {$t} SET price = ?, free_limit = ?, slip = ?, updated_at = ? WHERE group_id = ? AND uid = ?", [$price, $price > 0 ? 0 : max(0, min(self::FREE_MAX, $free)), $slip, gmdate('Y-m-d H:i:s', $now), $gid, $uid]);
        if ($slip !== null && $slip !== $was) {
            BoxSlips::note($db, $me, BoxSlips::place('hall', $gid, $uid), (string) $box['class_tsid'], $slip, $now);
        }
        return ['class' => (string) ($box['class_tsid'] ?? ''), 'job' => $hall['job'], 'free' => (int) ($box['free_limit'] ?? 0)];
    }

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/boxes/{uid:\d+}/stock', policy: new Policy(Access::SignedIn))]
    public function stockRoute(Request $request, string $id, string $uid): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $body = $request->json();
        $op = $body['op'] ?? null;
        $class = $body['class'] ?? null;
        $n = $body['n'] ?? null;
        $tags = isset($body['tags']) && is_array($body['tags']) ? $body['tags'] : null;
        if (!is_string($op) || preg_match('/^hb-[0-9a-f]{16}$/', $op) !== 1 || !is_string($class) || preg_match('/^[a-z0-9_]{1,64}$/', $class) !== 1 || !is_int($n) || $n <= 0) {
            throw new RestError('groddle_box_invalid', 'Name the box, the item and how many.', 400);
        }
        return $this->boxAnswer((int) $id, fn (Db $db, Ledger $ledger) => self::stock($db, $ledger, Economy::shared(), LedgerStarter::table(), $op, (int) $id, $me, (int) $uid, $class, $n, time(), $tags), 'put', 'in');
    }

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/boxes/{uid:\d+}/take', policy: new Policy(Access::SignedIn))]
    public function takeRoute(Request $request, string $id, string $uid): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $body = $request->json();
        $op = $body['op'] ?? null;
        $n = $body['n'] ?? null;
        if (!is_string($op) || preg_match('/^hb-[0-9a-f]{16}$/', $op) !== 1 || !is_int($n) || $n <= 0) {
            throw new RestError('groddle_box_invalid', 'Name the box and how many.', 400);
        }
        return $this->boxAnswer((int) $id, fn (Db $db, Ledger $ledger) => self::take($db, $ledger, $op, (int) $id, $me, (int) $uid, $n, time()), 'took', 'from');
    }

    /** A stock or take route's answer, and its line in the group's chat. */
    private function boxAnswer(int $gid, callable $work, string $verb, string $prep): Response
    {
        $db = $this->minn->db;
        $ledger = Ledger::fromSeams($this->minn);
        $out = Ledger::atomically($db, fn () => $work($db, $ledger));
        if ($out['status'] === 'settled' && empty($out['again'])) {
            $who = $this->nameOf($this->me());
            $paid = (int) ($out['currants'] ?? 0);
            $this->tell('hall_note', ['group' => $gid, 'job' => $out['job'], 'kind' => 'shop', 'uid' => $out['uid'],
                'text' => "{$who} {$verb} " . Economy::shared()->label($out['class'], $out['n']) . " {$prep} the hall's shop" . ($paid > 0 ? ', and collected ' . number_format($paid) . ' currants.' : '.')]);
        }
        unset($out['job']);
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /**
     * A member's things into a box: a free box (any class it may hold; a member who may decorate,
     * and the box is theirs from then), or their own box holding that class.
     * #1957: giant-tagged potions (Draught of Giant Amicability / potion_favor) keep each copy's
     * giant tag FIFO in `groddle_hall_boxes.tags` so buyers and stockers get the right Giant.
     */
    public static function stock(Db $db, Ledger $ledger, Economy $economy, array $pack, string $op, int $gid, int $me, int $uid, string $class, int $n, int $now, ?array $tags = null): array
    {
        $hall = self::hallFor($db, $gid, $uid);
        self::lock($db, $gid, $hall['job'], $now);
        $again = self::again($db, $op, $me, 'stock');
        if ($again !== null) {
            return $again + ['job' => $hall['job']];
        }
        $refuse = static fn (string $why, string $text): array => ['status' => 'refused', 'why' => $why, 'text' => $text, 'job' => $hall['job']];
        $flags = (string) ($pack['classes'][$class][1] ?? '');
        $shopTagged = $economy->tagKind($class) === 'giant';
        // #2015, I915: unused tools (flag 't') go in, sold or given away (cabinetMove still keeps tools out).
        // What holds something of its own (a Still, a Firefly Jar, an Emotional Bear) or tracks charges outside
        // economy.json (Random Kindness, Door Drink / potion_chris) never does.
        if (in_array($class, self::BOX_NOT_TOOLS, true)) {
            return $refuse('tool', str_starts_with($class, 'potion_') ? self::TEXT_BOX_POTION : self::TEXT_BOX_TOOL);
        }
        if (str_contains($flags, 't') && $economy->tradeable($class) && (isset(LedgerGift::NEW_EMPTY[$class]) || !CopyTags::countable($economy, $class))) {
            return $refuse('tool', self::TEXT_BOX_TOOL);
        }
        if (!$economy->tradeable($class) || $class === 'contraband' || !isset($pack['classes'][$class]) || strpbrk($flags, 'xen') !== false || (!$shopTagged && !CopyTags::countable($economy, $class))) {
            return $refuse('cant', LedgerBoxes::TEXT_CANT);
        }
        // hallux: a shop box sells, and GSJS sells no no_vendor class (inc_stores.js:497: the Giants'
        // emblems and icons, the Million Currant Trophy, ...; flag v in data/pack-slots.json).
        if (str_contains($flags, 'v')) {
            return $refuse('no_sale', self::TEXT_BOX_NO_SALE);
        }
        $t = $db->table(self::BOXES_TABLE);
        $box = self::boxRow($db, $gid, $uid);
        if (self::boxOwner($box) === 0) {
            $place = Groups::memberOf($db, $gid, $me);
            if ($place === null || !$place['decorate']) {
                throw new RestError('groddle_hall_decorate', self::TEXT_DECORATE, 403);
            }
        } elseif (self::boxOwner($box) !== $me) {
            return $refuse('theirs', self::TEXT_THEIRS);
        }
        $stock = (int) $box['stock'];
        if ($stock > 0 && (string) $box['class_tsid'] !== $class) {
            return $refuse('other', self::TEXT_OTHER);
        }
        $n = min($n, self::MOVE_MAX, self::BOX_MAX - $stock);
        if ($n <= 0) {
            return $refuse('full', self::TEXT_BOX_FULL);
        }
        // The save before the ledger, the order a save write takes them.
        $hasWear = $economy->points($class) > 0;
        [$used, $packed] = $hasWear ? self::usedCopies($db, $ledger, $economy, $me, $class, $now) : [0, 0];
        $state = $ledger->lock($me, $now);
        $have = (int) ($state['items'][$class] ?? 0);
        if ($have < $n) {
            return $refuse('short', self::TEXT_SHORT);
        }
        // The ledger counts the ones in cabinets too; only unused copies currently in the pack can be stocked.
        if ($hasWear && ($have - $used < $n || $packed - $used < $n)) {
            $usedMsg = str_starts_with($class, 'potion_')
                ? self::TEXT_BOX_POTION
                : (!str_contains($flags, 't') ? self::TEXT_BOX_POWDER : self::TEXT_BOX_TOOL);
            return $refuse('used', $usedMsg);
        }
        $items = $state['items'];
        $items[$class] -= $n;
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $inTags = $shopTagged ? self::cleanStockTags($economy, $class, $n, $tags, $now) : [];
        $nextTags = $shopTagged ? array_merge($stock > 0 ? self::decodeBoxTags($box['tags'] ?? null, $stock) : [], $inTags) : [];
        $gaveGoods = self::hasBoxTags($inTags) ? self::boxCopyGoods($class, $inTags) : self::boxGoods($class, $n);
        LedgerBoxes::move($db, $me, $state['currants'], $items, $state['items'], $now);
        LedgerBoxes::trade($db, $op, $me, $gaveGoods, LedgerBoxes::goods([], 0), $stamp);
        // I845: what goes into an empty box starts with no slip, whatever was said of the last things in it.
        $db->execute("UPDATE {$t} SET class_tsid = ?, stock = ?, stocked_by = ?, tags = ?, " . ($stock > 0 ? '' : 'slip = NULL, ') . 'updated_at = ? WHERE group_id = ? AND uid = ?', [$class, $stock + $n, $me, self::encodeBoxTags($nextTags), $stamp, $gid, $uid]);
        $ledger->log($me, 'hall', ['box' => $op, 'group' => $gid, 'gave' => [$class => $n]], $now);
        $out = ['status' => 'settled', 'op' => $op, 'uid' => $uid, 'class' => $class, 'n' => $n, 'stock' => $stock + $n] + (self::hasBoxTags($inTags) ? ['tags' => $inTags] : []);
        self::record($db, $op, $gid, $me, 'stock', $class, $n, 0, $out, $now);
        return $out + ['job' => $hall['job']];
    }

    /**
     * The box's stocker takes things back out; an emptied box forgets its class. Taking the last one
     * out also pays the stocker the takings waiting in it, as Collect does (Austin 2026-12-13, #1256:
     * an emptied box no longer stays theirs until they find Collect), so it is free again.
     */
    public static function take(Db $db, Ledger $ledger, string $op, int $gid, int $me, int $uid, int $n, int $now): array
    {
        $hall = self::hallFor($db, $gid, $uid);
        self::lock($db, $gid, $hall['job'], $now);
        $again = self::again($db, $op, $me, 'take');
        if ($again !== null) {
            return $again + ['job' => $hall['job']];
        }
        $t = $db->table(self::BOXES_TABLE);
        $box = self::boxRow($db, $gid, $uid);
        if (self::boxOwner($box) !== 0 && self::boxOwner($box) !== $me) {
            return ['status' => 'refused', 'why' => 'theirs', 'text' => self::TEXT_THEIRS, 'job' => $hall['job']];
        }
        $stock = (int) ($box['stock'] ?? 0);
        $class = (string) ($box['class_tsid'] ?? '');
        $n = min($n, $stock);
        if ($n <= 0 || $class === '') {
            return ['status' => 'refused', 'why' => 'gone', 'text' => self::TEXT_BOX_EMPTY, 'job' => $hall['job']];
        }
        $left = $stock - $n;
        $allTags = self::decodeBoxTags($box['tags'] ?? null, $stock);
        $takenTags = array_slice($allTags, 0, $n);
        $leftTags = $left > 0 ? array_slice($allTags, $n) : [];
        $hasTags = self::hasBoxTags($takenTags);
        // Only the stocker's box holds takings (boxOwner): emptying it pays them out.
        $paid = $left === 0 ? max(0, (int) ($box['income'] ?? 0)) : 0;
        $state = $ledger->lock($me, $now);
        $items = $state['items'];
        $items[$class] = ($items[$class] ?? 0) + $n;
        $stamp = gmdate('Y-m-d H:i:s', $now);
        LedgerBoxes::move($db, $me, $state['currants'] + $paid, $items, $state['items'], $now);
        $gotGoods = $hasTags ? self::boxCopyGoods($class, $takenTags, $paid) : self::boxGoods($class, $n, $paid);
        LedgerBoxes::trade($db, $op, $me, LedgerBoxes::goods([], 0), $gotGoods, $stamp);
        $db->execute("UPDATE {$t} SET class_tsid = ?, stock = ?, income = income - ?, tags = ?, " . ($left > 0 ? '' : 'slip = NULL, ') . "updated_at = ? WHERE group_id = ? AND uid = ?", [$left > 0 ? $class : '', $left, $paid, self::encodeBoxTags($leftTags), $stamp, $gid, $uid]);
        self::freeIfDone($db, $gid, $uid, $stamp);
        $ledger->log($me, 'hall', ['box' => $op, 'group' => $gid, 'got' => [$class => $n]] + ($paid > 0 ? ['collected' => $paid] : []), $now);
        $out = ['status' => 'settled', 'op' => $op, 'uid' => $uid, 'class' => $class, 'n' => $n, 'stock' => $left] + ($paid > 0 ? ['currants' => $paid] : []) + ($hasTags ? ['tags' => $takenTags] : []);
        self::record($db, $op, $gid, $me, 'take', $class, $n, $paid, $out, $now);
        return $out + ['job' => $hall['job']];
    }

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/boxes/{uid:\d+}/collect', policy: new Policy(Access::SignedIn))]
    public function collectRoute(Request $request, string $id, string $uid): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $op = $request->json()['op'] ?? null;
        if (!is_string($op) || preg_match('/^hbc-[0-9a-f]{16}$/', $op) !== 1) {
            throw new RestError('groddle_box_invalid', 'Name the collection.', 400);
        }
        $db = $this->minn->db;
        $ledger = Ledger::fromSeams($this->minn);
        $gid = (int) $id;
        $out = Ledger::atomically($db, fn () => self::collect($db, $ledger, $op, $gid, $me, (int) $uid, time()));
        if ($out === null) {
            throw new RestError('groddle_box_nothing', LedgerBoxes::TEXT_NOTHING, 404);
        }
        if (empty($out['again'])) {
            $this->tell('hall_note', ['group' => $gid, 'job' => $out['job'], 'kind' => 'shop', 'uid' => (int) $uid,
                'text' => $this->nameOf($me) . ' collected ' . number_format($out['currants']) . " currants from the hall's shop."]);
        }
        unset($out['job']);
        return Response::json($out);
    }

    /** A box's takings into its stocker's purse, once per op. Null: nothing to collect. */
    public static function collect(Db $db, Ledger $ledger, string $op, int $gid, int $me, int $uid, int $now): ?array
    {
        $hall = self::hallFor($db, $gid, $uid);
        self::lock($db, $gid, $hall['job'], $now);
        $again = self::again($db, $op, $me, 'collect');
        if ($again !== null) {
            return $again['status'] === 'collected' ? $again + ['job' => $hall['job']] : null;
        }
        $t = $db->table(self::BOXES_TABLE);
        $box = self::boxRow($db, $gid, $uid);
        $income = (int) $box['income'];
        if ($income <= 0) {
            return null;
        }
        if (self::boxOwner($box) !== $me) {
            throw new RestError('groddle_hall_box_theirs', self::TEXT_THEIRS, 403);
        }
        $state = $ledger->lock($me, $now);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        LedgerBoxes::move($db, $me, $state['currants'] + $income, $state['items'], $state['items'], $now);
        LedgerBoxes::trade($db, $op, $me, LedgerBoxes::goods([], 0), LedgerBoxes::goods([], $income), $stamp);
        $db->execute("UPDATE {$t} SET income = 0, updated_at = ? WHERE group_id = ? AND uid = ?", [$stamp, $gid, $uid]);
        self::freeIfDone($db, $gid, $uid, $stamp);
        $ledger->log($me, 'hall', ['collected' => $income, 'group' => $gid, 'box' => $uid, 'op' => $op], $now);
        $out = ['status' => 'collected', 'op' => $op, 'currants' => $income];
        self::record($db, $op, $gid, $me, 'collect', '', 0, $income, $out, $now);
        return $out + ['job' => $hall['job']];
    }

    /**
     * A member who leaves the group takes their part of the shop with them (stage 1 follow-up,
     * 2026-12-07: no box stays locked to someone outside the group): every box they stocked sends
     * its unsold stock and its takings back as letters from the Post (from nobody, delivered at
     * once: GardenPayout::mail, the way returned things come back), and is free again. Returns
     * {op, items: {class: n}, currants, boxes: [uid], letters, job}, or null when they had nothing
     * in the shop. Runs inside Ledger::atomically.
     */
    public static function memberLeft(Db $db, int $gid, int $user, int $now): ?array
    {
        $hall = self::hallOf($db, $gid);
        if ($hall === null || $user <= 0) {
            return null;
        }
        self::lock($db, $gid, $hall['job'], $now);
        $t = $db->table(self::BOXES_TABLE);
        $rows = $db->rows("SELECT uid, class_tsid, stock, income, tags FROM {$t} WHERE group_id = ? AND stocked_by = ? AND (stock > 0 OR income > 0) ORDER BY uid FOR UPDATE", [$gid, $user]);
        if ($rows === []) {
            return null;
        }
        $back = [];
        $tagged = [];
        $currants = 0;
        $uids = [];
        foreach ($rows as $r) {
            $class = (string) $r['class_tsid'];
            $n = (int) $r['stock'];
            if ($class !== '' && $n > 0) {
                $boxTags = self::decodeBoxTags($r['tags'] ?? null, $n);
                if (self::hasBoxTags($boxTags)) {
                    foreach ($boxTags as $tag) {
                        if ($tag !== null) {
                            $tagged[] = [$class, $tag];
                        } else {
                            $back[$class] = ($back[$class] ?? 0) + 1;
                        }
                    }
                } else {
                    $back[$class] = ($back[$class] ?? 0) + $n;
                }
            }
            $currants += (int) $r['income'];
            $uids[] = (int) $r['uid'];
        }
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $groupName = (string) ($db->value('SELECT name FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ?', [$gid]) ?? '');
        $letters = self::mailBack($db, $user, $back, $currants, LedgerMail::hallLeftText($groupName), $stamp, $tagged);
        $db->execute("UPDATE {$t} SET class_tsid = '', stock = 0, price = 0, free_limit = 0, income = 0, stocked_by = 0, pays_to = 'stocker', tags = NULL, slip = NULL, updated_at = ? WHERE group_id = ? AND stocked_by = ?", [$stamp, $gid, $user]);
        $op = 'hbl-' . bin2hex(random_bytes(8));
        $recordedItems = $back;
        foreach ($tagged as [$c, $_tag]) {
            $recordedItems[$c] = ($recordedItems[$c] ?? 0) + 1;
        }
        $out = ['op' => $op, 'items' => $recordedItems, 'currants' => $currants, 'boxes' => $uids, 'letters' => $letters, 'job' => $hall['job']];
        self::record($db, $op, $gid, $user, 'left', '', array_sum($recordedItems), $currants, $out, $now);
        return $out;
    }

    /**
     * A hall with no members, released (lane hallrules, Austin 2026-12-08: "Anything inside the hall is
     * mailed to the last member"): everything in it goes to $to by mail, letters from nobody delivered at
     * once (LedgerHall::mail): the room's placed furniture and what it holds and the hall's storage
     * (holdings()), less every hall kit class (HALL_KIT, LIBRARY_KIT: never anyone's, #1559) and the hall's one
     * given lamp (HALL_LAMP), the group cabinet, the
     * shop boxes' stock and takings, the hopper (its fuel as Fuel Cells, a part cell rounded up) and the
     * group bank (the bookcase's books are HallLibrary::release's). The
     * rows are emptied. Returns {items, currants, letters}. Runs inside Ledger::atomically, under
     * LedgerHall's row lock (LedgerHall::release, once per claim).
     *
     * @return array{items: array<string,int>, currants: int, letters: int}
     */
    public static function release(Db $db, int $gid, string $job, int $to, int $now, string $text = LedgerHall::RELEASED_TEXT): array
    {
        $items = [];
        $currants = 0;
        // #1559: no hall kit class is ever mailed. Kit pieces are in no pack (decorate refuses a give of one,
        // kitOver), so nobody gave one: any past the kit are copies the phantom-kit bug made, not anyone's.
        $kitClasses = self::HALL_KIT + self::LIBRARY_KIT;
        $add = static function (string $c, int $n) use (&$items, $kitClasses): void {
            if ($n > 0 && preg_match('/^[a-z0-9_]{1,64}$/', $c) === 1 && !isset($kitClasses[$c])) {
                $items[$c] = ($items[$c] ?? 0) + $n;
            }
        };
        $t = $db->table(self::TABLE);
        $row = $db->row("SELECT decor, library_decor, cabinet FROM {$t} WHERE group_id = ? FOR UPDATE", [$gid]);
        if ($row !== null) {
            // Both rooms' furniture and storage (the Library's too, lane library408), less the kit ($add skips it).
            // The lamp every hall was given (or, not marked yet, decorOf counts) stays the hall's: any others were members' own.
            foreach (self::both(self::decorOf($row), self::decorOf($row, 'library')) as $c => $n) {
                $add((string) $c, $c === self::HALL_LAMP ? $n - 1 : $n);
            }
            foreach (LedgerBoxes::slots(self::CABINET, self::json($row['cabinet'] ?? null)) as $slot) {
                if ($slot !== null) {
                    $add((string) $slot['classTsid'], (int) $slot['count']);
                }
            }
        }
        $boxes = $db->table(self::BOXES_TABLE);
        $tagged = [];
        foreach ($db->rows("SELECT class_tsid, stock, income, tags FROM {$boxes} WHERE group_id = ? FOR UPDATE", [$gid]) as $b) {
            $class = (string) $b['class_tsid'];
            $stock = (int) $b['stock'];
            if ($class !== '' && $stock > 0) {
                $boxTags = self::decodeBoxTags($b['tags'] ?? null, $stock);
                if (self::hasBoxTags($boxTags)) {
                    foreach ($boxTags as $tag) {
                        if ($tag !== null) {
                            $tagged[] = [$class, $tag];
                        } else {
                            $add($class, 1);
                        }
                    }
                } else {
                    $add($class, $stock);
                }
            }
            $currants += (int) $b['income'];
        }
        $pool = $db->table(HallExtras::POOL);
        $fuel = 0;
        foreach ($db->rows("SELECT class_tsid, n FROM {$pool} WHERE group_id = ? FOR UPDATE", [$gid]) as $p) {
            if ((string) $p['class_tsid'] === HallExtras::FUEL) {
                $fuel += (int) $p['n'];
            } else {
                $add((string) $p['class_tsid'], (int) $p['n']);
            }
        }
        // Whole Fuel Cells, a part cell rounded up so no fuel is lost.
        $per = max(1, (int) HomeMachines::rules()['perCell']);
        $add(HallExtras::FUEL_CELL, intdiv($fuel + $per - 1, $per));
        $extras = $db->table(HallExtras::TABLE);
        $bank = (int) ($db->value("SELECT balance FROM {$extras} WHERE group_id = ? FOR UPDATE", [$gid]) ?? 0);
        $currants += $bank;
        ksort($items);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $letters = LedgerHall::mail($db, $to, $items, $currants, $text, $stamp) + self::mailTagged($db, $to, $tagged, $text, $stamp);
        foreach ($tagged as [$c, $_tag]) {
            $add($c, 1);
        }
        ksort($items);
        $db->execute("DELETE FROM {$t} WHERE group_id = ?", [$gid]);
        $db->execute("DELETE FROM {$boxes} WHERE group_id = ?", [$gid]);
        $db->execute("DELETE FROM {$pool} WHERE group_id = ?", [$gid]);
        $db->execute('DELETE FROM ' . $db->table(self::NOTES_TABLE) . ' WHERE group_id = ?', [$gid]);
        $db->execute('DELETE FROM ' . $db->table(self::FREE_TABLE) . ' WHERE group_id = ?', [$gid]);
        HallGuestbook::release($db, $gid);
        $motionsTable = $db->table(self::MOTIONS_TABLE);
        $votesTable = $db->table(self::MOTION_VOTES_TABLE);
        $db->execute("DELETE FROM {$votesTable} WHERE motion_id IN (SELECT id FROM {$motionsTable} WHERE group_id = ?)", [$gid]);
        $db->execute('DELETE FROM ' . $db->table(self::MOTION_PICKS_TABLE) . " WHERE motion_id IN (SELECT id FROM {$motionsTable} WHERE group_id = ?)", [$gid]);
        $db->execute("DELETE FROM {$motionsTable} WHERE group_id = ?", [$gid]);
        if ($bank > 0) {
            $db->execute("UPDATE {$extras} SET balance = 0, updated_at = ? WHERE group_id = ?", [$stamp, $gid]);
            $db->execute('INSERT INTO ' . $db->table(HallExtras::BANK_LOG) . ' (group_id, actor_id, kind, amount, balance, why, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$gid, $to, 'released', $bank, 0, 'The hall was released: mailed to its last member.', $stamp]);
        }
        return ['items' => $items, 'currants' => $currants, 'letters' => $letters];
    }

    /** The hall's activity line for a member's shop going back to them as they leave. */
    /**
     * A box's things and takings back to its stocker as letters from the Post (from nobody, delivered
     * at once: GardenPayout::mail, the way returned things come back), one for each tagged copy so its
     * Giant/tag survives (#1957), and one for the currants. Returns how many letters.
     *
     * @param list<array{0: string, 1: mixed}> $tagged
     */
    private static function mailBack(Db $db, int $user, array $items, int $currants, string $text, string $stamp, array $tagged = []): int
    {
        $letters = GardenPayout::mail($db, $user, $items, $text, $stamp) + self::mailTagged($db, $user, $tagged, $text, $stamp);
        if ($currants > 0) {
            $db->execute('INSERT INTO ' . $db->table(LedgerMail::TABLE) . " (id, from_id, to_id, deliver_to, text, class_tsid, count, currants, postage, status, created_at, deliver_at) VALUES (?, 0, ?, ?, ?, '', 0, ?, 0, 'sent', ?, ?)",
                [bin2hex(random_bytes(8)), $user, $user, $text, $currants, $stamp, $stamp]);
            $letters++;
        }
        return $letters;
    }

    /** #1957: mail each tagged box copy as a single-item parcel with its CopyTags JSON intact. */
    private static function mailTagged(Db $db, int $user, array $tagged, string $text, string $stamp): int
    {
        if ($user <= 0 || $tagged === []) {
            return 0;
        }
        $economy = Economy::shared();
        $t = $db->table(LedgerMail::TABLE);
        $n = 0;
        foreach ($tagged as [$class, $tag]) {
            $tagJson = CopyTags::json($economy, $class, 1, $tag);
            $db->execute("INSERT INTO {$t} (id, from_id, to_id, deliver_to, text, class_tsid, count, tag, currants, postage, status, created_at, deliver_at) VALUES (?, 0, ?, ?, ?, ?, 1, ?, 0, 0, 'sent', ?, ?)",
                [bin2hex(random_bytes(8)), $user, $user, $text, $class, $tagJson, $stamp, $stamp]);
            $n++;
        }
        return $n;
    }

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/boxes/{uid:\d+}/release', policy: new Policy(Access::SignedIn))]
    public function releaseRoute(Request $request, string $id, string $uid): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $op = $request->json()['op'] ?? null;
        if (!is_string($op) || preg_match('/^hbr-[0-9a-f]{16}$/', $op) !== 1) {
            throw new RestError('groddle_box_invalid', 'Name the box to release.', 400);
        }
        $db = $this->minn->db;
        $gid = (int) $id;
        $out = Ledger::atomically($db, fn () => self::boxRelease($db, $op, $gid, $me, (int) $uid, time()));
        if ($out['status'] === 'released' && empty($out['again'])) {
            $this->tell('hall_note', ['group' => $gid, 'job' => $out['job'], 'kind' => 'shop', 'uid' => (int) $uid,
                'text' => self::releasedText($this->nameOf($me), $this->nameOf($out['stocker']))]);
        }
        unset($out['job']);
        return Response::json($out + ['boxes' => self::boxes($db, $gid, $me)], $out['status'] === 'refused' ? 409 : 200);
    }

    /**
     * #1256 (Austin 2026-12-13): the group's administrator or an officer releases another member's
     * box: what is still in it and its takings go back to its stocker by mail, as when a member
     * leaves (memberLeft), and it is free again. Not their own box (they take out or collect), not a
     * free one; a plain member is refused. Once per op. Runs inside Ledger::atomically.
     */
    public static function boxRelease(Db $db, string $op, int $gid, int $me, int $uid, int $now): array
    {
        [$hall] = self::releaser($db, $gid, $me, $uid, $now);
        $again = self::again($db, $op, $me, 'release');
        if ($again !== null) {
            return $again + ['job' => $hall['job']];
        }
        $refuse = static fn (string $why, string $text): array => ['status' => 'refused', 'why' => $why, 'text' => $text, 'job' => $hall['job']];
        $box = self::boxRow($db, $gid, $uid);
        $owner = self::boxOwner($box);
        if ($owner === 0) {
            return $refuse('free', self::TEXT_RELEASE_FREE);
        }
        if ($owner === $me) {
            return $refuse('mine', self::TEXT_RELEASE_MINE);
        }
        $class = (string) $box['class_tsid'];
        $n = $class !== '' ? max(0, (int) $box['stock']) : 0;
        $boxTags = $n > 0 ? self::decodeBoxTags($box['tags'] ?? null, $n) : [];
        $items = [];
        $tagged = [];
        if ($n > 0) {
            if (self::hasBoxTags($boxTags)) {
                foreach ($boxTags as $tag) {
                    if ($tag !== null) {
                        $tagged[] = [$class, $tag];
                    } else {
                        $items[$class] = ($items[$class] ?? 0) + 1;
                    }
                }
            } else {
                $items[$class] = $n;
            }
        }
        $currants = max(0, (int) $box['income']);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $groupName = (string) ($db->value('SELECT name FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ?', [$gid]) ?? '');
        $letters = self::mailBack($db, $owner, $items, $currants, LedgerMail::hallBoxReleasedText($groupName), $stamp, $tagged);
        $db->execute('UPDATE ' . $db->table(self::BOXES_TABLE) . " SET class_tsid = '', stock = 0, price = 0, free_limit = 0, income = 0, stocked_by = 0, pays_to = 'stocker', tags = NULL, slip = NULL, updated_at = ? WHERE group_id = ? AND uid = ?", [$stamp, $gid, $uid]);
        $allItems = $n > 0 ? [$class => $n] : [];
        $out = ['status' => 'released', 'op' => $op, 'uid' => $uid, 'stocker' => $owner, 'items' => $allItems, 'currants' => $currants, 'letters' => $letters];
        self::record($db, $op, $gid, $me, 'release', $class, $n, $currants, $out, $now);
        return $out + ['job' => $hall['job']];
    }

    /** The hall, locked, and the box's number checked, for its administrator or an officer to release a box. */
    private static function releaser(Db $db, int $gid, int $me, int $uid, int $now): array
    {
        $hall = self::hallFor($db, $gid, $uid);
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null || $place['role'] === 'member') {
            throw new RestError('groddle_hall_release_role', self::TEXT_RELEASE_ROLE, 403);
        }
        return [$hall, self::lock($db, $gid, $hall['job'], $now)];
    }

    /** The hall's line when a box is released. */
    public static function releasedText(string $who, string $whose): string
    {
        return "{$who} released {$whose}'s box in the hall's shop, and what was in it went back to them by mail.";
    }

    public static function leftText(string $name): string
    {
        return "{$name} left the group, and what they had in the hall's shop went back to them by mail.";
    }

    /** The group's hall, for a box that exists. */
    private static function hallFor(Db $db, int $gid, int $uid): array
    {
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        if ($uid < 1 || $uid > self::BOXES) {
            throw new RestError('groddle_hall_box', self::TEXT_NO_BOX, 404);
        }
        return $hall;
    }

    /** A box's row, locked: {class_tsid, stock, price, free_limit, income, stocked_by, tags, slip}. */
    private static function boxRow(Db $db, int $gid, int $uid): array
    {
        $row = $db->row('SELECT class_tsid, stock, price, free_limit, income, stocked_by, tags, slip FROM ' . $db->table(self::BOXES_TABLE) . ' WHERE group_id = ? AND uid = ? FOR UPDATE', [$gid, $uid]);
        return $row ?? ['class_tsid' => '', 'stock' => 0, 'price' => 0, 'free_limit' => 0, 'income' => 0, 'stocked_by' => 0, 'tags' => null, 'slip' => null];
    }

    /** Whose box this is: its stocker while it holds stock or takings, else 0 (free). */
    private static function boxOwner(array $box): int
    {
        return (int) $box['stock'] > 0 || (int) $box['income'] > 0 ? (int) $box['stocked_by'] : 0;
    }

    /** A box with neither stock nor takings left is free again: no stocker, no price. */
    private static function freeIfDone(Db $db, int $gid, int $uid, string $stamp): void
    {
        $db->execute('UPDATE ' . $db->table(self::BOXES_TABLE) . " SET stocked_by = 0, price = 0, free_limit = 0, class_tsid = '', pays_to = 'stocker', tags = NULL, slip = NULL, updated_at = ? WHERE group_id = ? AND uid = ? AND stock = 0 AND income = 0", [$stamp, $gid, $uid]);
    }

    /**
     * The hall, its locked row and a box for `me` to change: their own box, or a free one when they
     * may decorate (`free`: a free box is allowed at all).
     */
    private static function boxFor(Db $db, int $gid, int $me, int $uid, int $now, bool $free): array
    {
        $hall = self::hallFor($db, $gid, $uid);
        self::lock($db, $gid, $hall['job'], $now);
        $box = self::boxRow($db, $gid, $uid);
        $owner = self::boxOwner($box);
        if ($owner === 0) {
            $place = Groups::memberOf($db, $gid, $me);
            if (!$free || $place === null || !$place['decorate']) {
                throw new RestError('groddle_hall_decorate', self::TEXT_DECORATE, 403);
            }
        } elseif ($owner !== $me) {
            throw new RestError('groddle_hall_box_theirs', self::TEXT_THEIRS, 403);
        }
        return [$hall, $box];
    }

    // —— The realtime server ——

    #[Route(Method::Post, self::ROUTE_CABINET, policy: new Policy(Access::Public))]
    public function cabinetRoute(Request $request): Response
    {
        HallFeatures::guard();
        $body = $this->signed($request, self::ROUTE_CABINET);
        $op = $body['op'] ?? null;
        $kind = $body['kind'] ?? null;
        $slot = $body['slot'] ?? null;
        $actor = $body['actor'] ?? null;
        $group = $body['group'] ?? null;
        if (!is_string($op) || preg_match('/^hcab-[0-9a-f]{16}$/', $op) !== 1 || !is_int($actor) || $actor <= 0 || !is_int($group) || $group <= 0) {
            throw new RestError('groddle_ledger_invalid', 'Not a move.', 400);
        }
        $db = $this->minn->db;
        $ledger = Ledger::fromSeams($this->minn);
        if ($kind === 'move') {
            $to = $body['to'] ?? null;
            if (!is_int($slot) || $slot < 0 || $slot > 255 || !is_int($to) || $to < 0 || $to > 255 || $slot === $to) {
                throw new RestError('groddle_ledger_invalid', 'Not a move.', 400);
            }
            $out = Ledger::atomically($db, fn () => self::cabinetRearrange($db, $ledger, LedgerStarter::table(), $op, $actor, $group, $slot, $to, time()));
            return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
        }
        $class = $body['class'] ?? null;
        $n = $body['n'] ?? null;
        if (!in_array($kind, ['take', 'put'], true) || !is_int($n) || $n <= 0 || !is_string($class) || preg_match('/^[a-z0-9_]{1,64}$/', $class) !== 1 || ($slot !== null && (!is_int($slot) || $slot < 0 || $slot > 255))) {
            throw new RestError('groddle_ledger_invalid', 'Not a move.', 400);
        }
        $out = Ledger::atomically($db, fn () => self::cabinetMove($db, $ledger, Economy::shared(), LedgerStarter::table(), $op, $actor, $group, $kind, $slot, $class, $n, time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /**
     * #2079: rearrange or merge two slots inside the group cabinet without changing any item totals.
     */
    public static function cabinetRearrange(Db $db, Ledger $ledger, array $pack, string $op, int $actor, int $gid, int $from, int $to, int $now): array
    {
        $refuse = static function (string $why, string $text) use ($ledger, $actor, $op, $now): array {
            $ledger->log($actor, 'refuse', ['hall_cabinet' => $op, 'why' => $why], $now);
            return ['status' => 'refused', 'why' => $why, 'text' => $text];
        };
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            return $refuse('gone', self::TEXT_NONE);
        }
        $row = self::lock($db, $gid, $hall['job'], $now);
        $again = self::again($db, $op, $actor, 'cab_move');
        if ($again !== null) {
            return $again['status'] === 'settled' ? $again + ['contents' => LedgerBoxes::slots(self::CABINET, self::json($row['cabinet'] ?? null))] : $refuse('gone', self::TEXT_WRONG);
        }
        if (Groups::memberOf($db, $gid, $actor) === null) {
            return $refuse('member', self::TEXT_MEMBER);
        }
        $contents = LedgerBoxes::slots(self::CABINET, self::json($row['cabinet'] ?? null));
        if ($from === $to || !array_key_exists($from, $contents) || !array_key_exists($to, $contents) || !is_array($contents[$from])) {
            return $refuse('slot', self::TEXT_WRONG);
        }
        $src = $contents[$from];
        $dst = $contents[$to];
        if ($dst === null) {
            $contents[$to] = $src;
            $contents[$from] = null;
        } elseif (is_array($dst) && ($dst['classTsid'] ?? '') === ($src['classTsid'] ?? '')) {
            $cls = (string) $src['classTsid'];
            $max = max(1, (int) ($pack['classes'][$cls][0] ?? 1));
            $space = $max - (int) ($dst['count'] ?? 0);
            if ($space > 0) {
                $move = min((int) ($src['count'] ?? 0), $space);
                $contents[$to]['count'] = (int) $dst['count'] + $move;
                $left = (int) $src['count'] - $move;
                $contents[$from] = $left > 0 ? ['classTsid' => $cls, 'count' => $left] : null;
            } else {
                $contents[$to] = $src;
                $contents[$from] = $dst;
            }
        } else {
            $contents[$to] = $src;
            $contents[$from] = $dst;
        }
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET cabinet = ?, updated_at = ? WHERE group_id = ?', [self::encode($contents), $stamp, $gid]);
        $out = ['status' => 'settled', 'kind' => 'move', 'slot' => $from, 'to' => $to];
        self::record($db, $op, $gid, $actor, 'cab_move', '', 0, 0, $out, $now);
        return $out + ['contents' => $contents];
    }

    /**
     * A member's move to or from the group cabinet (CabinetDialog.as), with LedgerBoxes::cabinetMove's
     * rules for what a cabinet takes. The answer's `note` is the group chat's activity line.
     */
    public static function cabinetMove(Db $db, Ledger $ledger, Economy $economy, array $pack, string $op, int $actor, int $gid, string $kind, ?int $slot, string $class, int $n, int $now): array
    {
        $refuse = static function (string $why, string $text) use ($ledger, $actor, $op, $now): array {
            $ledger->log($actor, 'refuse', ['hall_cabinet' => $op, 'why' => $why], $now);
            return ['status' => 'refused', 'why' => $why, 'text' => $text];
        };
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            return $refuse('gone', self::TEXT_NONE);
        }
        $row = self::lock($db, $gid, $hall['job'], $now);
        $again = self::again($db, $op, $actor, 'cab_' . $kind);
        if ($again !== null) {
            return $again['status'] === 'settled' ? $again + ['contents' => LedgerBoxes::slots(self::CABINET, self::json($row['cabinet'] ?? null))] : $refuse('gone', self::TEXT_WRONG);
        }
        if (Groups::memberOf($db, $gid, $actor) === null) {
            return $refuse('member', self::TEXT_MEMBER);
        }
        $flags = (string) ($pack['classes'][$class][1] ?? '');
        if (str_contains($flags, 't')) {
            return $refuse('tool', self::TEXT_CAB_TOOL);
        }
        // A used bottle put in (the cabinet keeps a count alone) would come out full; one already there may come out.
        if ($kind === 'put' && $economy->points($class) > 0) {
            return $refuse('uses', self::TEXT_CAB_USES);
        }
        if (!$economy->tradeable($class) || $class === 'contraband' || !isset($pack['classes'][$class]) || strpbrk($flags, 'xen') !== false || !CopyTags::countable($economy, $class)) {
            return $refuse('cant', LedgerBoxes::TEXT_CANT);
        }
        $max = (int) ($pack['classes'][$class][0] ?? 0);
        $contents = LedgerBoxes::slots(self::CABINET, self::json($row['cabinet'] ?? null));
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
                return $refuse('gone', LedgerBoxes::TEXT_SHORT);
            }
        } else {
            $n = min($n, LedgerBoxes::room($contents, $class, $max, $slot));
            if ($n <= 0) {
                return $refuse('full', LedgerBoxes::TEXT_FULL);
            }
        }
        $state = $ledger->lock($actor, $now);
        $items = $state['items'];
        if ($kind === 'put') {
            if ((int) ($items[$class] ?? 0) < $n) {
                return $refuse('short', LedgerBoxes::TEXT_SHORT);
            }
            $items[$class] -= $n;
        } else {
            $items[$class] = ($items[$class] ?? 0) + $n;
        }
        LedgerBoxes::applyOne($contents, $kind, $class, $n, $slot, $max);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        LedgerBoxes::move($db, $actor, $state['currants'], $items, $state['items'], $now);
        $moved = LedgerBoxes::goods([$class => $n], 0);
        $none = LedgerBoxes::goods([], 0);
        LedgerBoxes::trade($db, $op, $actor, $kind === 'put' ? $moved : $none, $kind === 'take' ? $moved : $none, $stamp);
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET cabinet = ?, updated_at = ? WHERE group_id = ?', [self::encode($contents), $stamp, $gid]);
        $ledger->log($actor, 'hall', ['hall_cabinet' => $op, 'group' => $gid, 'kind' => $kind, 'items' => [$class => $n]], $now);
        $who = (new Characters($db))->namesOf([$actor])[$actor] ?? Groups::UNNAMED_PLAYER;
        $what = $economy->label($class, $n);
        $out = ['status' => 'settled', 'kind' => $kind, 'class' => $class, 'slot' => $slot, 'n' => $n,
            'note' => $kind === 'put' ? "{$who} put {$what} in the group cabinet." : "{$who} took {$what} from the group cabinet."];
        self::record($db, $op, $gid, $actor, 'cab_' . $kind, $class, $n, 0, $out, $now);
        return $out + ['contents' => $contents];
    }

    #[Route(Method::Post, self::ROUTE_SDB, policy: new Policy(Access::Public))]
    public function buyRoute(Request $request): Response
    {
        HallFeatures::guard();
        $body = $this->signed($request, self::ROUTE_SDB);
        $op = $body['op'] ?? null;
        $ints = [];
        foreach (['buyer', 'group', 'uid', 'count', 'price'] as $k) {
            $ints[$k] = $body[$k] ?? null;
            if (!is_int($ints[$k])) {
                throw new RestError('groddle_ledger_invalid', 'Not a purchase.', 400);
            }
        }
        if (!is_string($op) || preg_match('/^hsdb-[0-9a-f]{16}$/', $op) !== 1 || $ints['buyer'] <= 0 || $ints['group'] <= 0 || $ints['uid'] <= 0 || $ints['price'] < 0 || $ints['price'] > self::PRICE_MAX) {
            throw new RestError('groddle_ledger_invalid', 'Not a purchase.', 400);
        }
        $db = $this->minn->db;
        $ledger = Ledger::fromSeams($this->minn);
        // I447: taking from a box that gives its things away says so; a purchase never becomes a take, nor a take a purchase.
        $free = $body['free'] ?? false;
        if (!is_bool($free) || ($free && $ints['price'] !== 0)) {
            throw new RestError('groddle_ledger_invalid', 'Not a purchase.', 400);
        }
        $out = $free
            ? Ledger::atomically($db, fn () => self::give($db, $ledger, Economy::shared(), $op, $ints['buyer'], $ints['group'], $ints['uid'], $ints['count'], time()))
            : Ledger::atomically($db, fn () => self::buy($db, $ledger, Economy::shared(), $op, $ints['buyer'], $ints['group'], $ints['uid'], $ints['count'], $ints['price'], time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /** sellItem (bag_furniture_sdb.js 1139-1278) from a hall's box: the takings stay on the box. */
    public static function buy(Db $db, Ledger $ledger, Economy $economy, string $op, int $buyer, int $gid, int $uid, int $count, int $price, int $now): array
    {
        $refuse = static function (string $why, string $text) use ($ledger, $buyer, $op, $now): array {
            $ledger->log($buyer, 'refuse', ['hall_sdb' => $op, 'why' => $why], $now);
            return ['status' => 'refused', 'why' => $why, 'text' => $text];
        };
        $hall = self::hallOf($db, $gid);
        if ($hall === null || $uid < 1 || $uid > self::BOXES) {
            return $refuse('gone', LedgerBoxes::TEXT_NOT_SELLING);
        }
        self::lock($db, $gid, $hall['job'], $now);
        $t = $db->table(self::BOXES_TABLE);
        $again = self::again($db, $op, $buyer, 'buy');
        if ($again !== null) {
            if ($again['status'] !== 'settled') {
                return $refuse('gone', LedgerBoxes::TEXT_NOT_SELLING);
            }
            $again['stock'] = (int) ($db->value("SELECT stock FROM {$t} WHERE group_id = ? AND uid = ?", [$gid, $uid]) ?? 0);
            return $again;
        }
        if ($count <= 0) {
            return $refuse('zero', LedgerBoxes::TEXT_ZERO);
        }
        $box = $db->row("SELECT class_tsid, stock, price, stocked_by, pays_to, tags FROM {$t} WHERE group_id = ? AND uid = ? FOR UPDATE", [$gid, $uid]);
        $stock = (int) ($box['stock'] ?? 0);
        $class = (string) ($box['class_tsid'] ?? '');
        if ($box === null || $stock <= 0 || $class === '' || (int) $box['price'] <= 0 || !$economy->tradeable($class)) {
            return $refuse('gone', LedgerBoxes::TEXT_NOT_SELLING);
        }
        if ((int) $box['price'] !== $price) {
            return $refuse('price', LedgerBoxes::TEXT_PRICE);
        }
        $n = min($count, $stock, self::BUY_MAX);
        $total = $n * $price;
        $state = $ledger->lock($buyer, $now);
        if ($state['currants'] < $total) {
            return $refuse('short', LedgerBoxes::TEXT_AFFORD);
        }
        $allTags = self::decodeBoxTags($box['tags'] ?? null, $stock);
        $soldTags = array_slice($allTags, 0, $n);
        $left = $stock - $n;
        $leftTags = $left > 0 ? array_slice($allTags, $n) : [];
        $hasTags = self::hasBoxTags($soldTags);
        $items = $state['items'];
        $items[$class] = ($items[$class] ?? 0) + $n;
        $stamp = gmdate('Y-m-d H:i:s', $now);
        LedgerBoxes::move($db, $buyer, $state['currants'] - $total, $items, $state['items'], $now);
        $gotGoods = $hasTags ? self::boxCopyGoods($class, $soldTags) : self::boxGoods($class, $n);
        LedgerBoxes::trade($db, $op, $buyer, LedgerBoxes::goods([], $total), $gotGoods, $stamp);
        // Stage 3 (HallExtras): a box its stocker set to pay the group's bank puts the takings there.
        $banked = HallExtras::shopTakings($db, $gid, (int) $box['stocked_by'], (string) ($box['pays_to'] ?? 'stocker'), $total, $economy->label($class, $n), $now);
        // I845: the slip goes with the last one.
        $db->execute("UPDATE {$t} SET class_tsid = ?, stock = ?, income = income + ?, tags = ?, " . ($left > 0 ? '' : 'slip = NULL, ') . "updated_at = ? WHERE group_id = ? AND uid = ?", [$left > 0 ? $class : '', $left, $banked === null ? $total : 0, self::encodeBoxTags($leftTags), $stamp, $gid, $uid]);
        if ($banked !== null) {
            self::freeIfDone($db, $gid, $uid, $stamp);
        } elseif ($left === 0) {
            self::soldOut($db, $ledger, $op, $gid, $uid, (int) $box['stocked_by'], $now);
        }
        $ledger->log($buyer, 'hall', ['hall_sdb' => $op, 'group' => $gid, 'gave' => ['currants' => $total], 'got' => [$class => $n]], $now);
        $who = (new Characters($db))->namesOf([$buyer])[$buyer] ?? Groups::UNNAMED_PLAYER;
        $out = ['status' => 'settled', 'class' => $class, 'uid' => $uid, 'n' => $n, 'price' => $price, 'total' => $total,
            'note' => "{$who} bought " . $economy->label($class, $n) . " from the hall's shop for " . number_format($total) . ' currants' . ($banked === null ? '.' : ", into the group's bank.")] + ($hasTags ? ['tags' => $soldTags] : []);
        self::record($db, $op, $gid, $buyer, 'buy', $class, $n, $total, $out, $now);
        return $out + ['stock' => $left];
    }

    /**
     * I447 (ours): a player takes from a box its stocker gives away, once per op, as buy moves a sale
     * but for nothing: at most what is left of the box's daily number for that player (counted here per
     * box and UTC day, so on every device; the count outlives the box's things, so restocking gives no
     * second share). The hall's row and the box's row are locked first, so two takers of the last one
     * are served in turn. The last one taken frees the box and pays its stocker any takings still in
     * it from before (soldOut). `today` is what the player may still take from the box today.
     */
    public static function give(Db $db, Ledger $ledger, Economy $economy, string $op, int $taker, int $gid, int $uid, int $count, int $now): array
    {
        $refuse = static function (string $why, string $text) use ($ledger, $taker, $op, $now): array {
            $ledger->log($taker, 'refuse', ['hall_free' => $op, 'why' => $why], $now);
            return ['status' => 'refused', 'why' => $why, 'text' => $text];
        };
        $hall = self::hallOf($db, $gid);
        if ($hall === null || $uid < 1 || $uid > self::BOXES) {
            return $refuse('gone', self::TEXT_FREE_GONE);
        }
        self::lock($db, $gid, $hall['job'], $now);
        $t = $db->table(self::BOXES_TABLE);
        $again = self::again($db, $op, $taker, 'free');
        if ($again !== null) {
            if ($again['status'] !== 'settled') {
                return $refuse('gone', self::TEXT_FREE_GONE);
            }
            $again['stock'] = (int) ($db->value("SELECT stock FROM {$t} WHERE group_id = ? AND uid = ?", [$gid, $uid]) ?? 0);
            return $again;
        }
        if ($count <= 0) {
            return $refuse('zero', LedgerBoxes::TEXT_ZERO);
        }
        $box = self::boxRow($db, $gid, $uid);
        $stock = (int) $box['stock'];
        $class = (string) $box['class_tsid'];
        $limit = min(self::FREE_MAX, (int) $box['free_limit']);
        if ($limit <= 0 || $stock <= 0 || $class === '' || (int) $box['price'] > 0 || !$economy->tradeable($class)) {
            return $refuse('gone', self::TEXT_FREE_GONE);
        }
        $f = $db->table(self::FREE_TABLE);
        $day = gmdate('Y-m-d', $now);
        $had = (int) ($db->value("SELECT n FROM {$f} WHERE group_id = ? AND uid = ? AND user_id = ? AND day = ? FOR UPDATE", [$gid, $uid, $taker, $day]) ?? 0);
        $n = min($count, $stock, $limit - $had);
        if ($n <= 0) {
            return $refuse('today', self::TEXT_FREE_DONE);
        }
        $allTags = self::decodeBoxTags($box['tags'] ?? null, $stock);
        $givenTags = array_slice($allTags, 0, $n);
        $left = $stock - $n;
        $leftTags = $left > 0 ? array_slice($allTags, $n) : [];
        $hasTags = self::hasBoxTags($givenTags);
        $state = $ledger->lock($taker, $now);
        $items = $state['items'];
        $items[$class] = ($items[$class] ?? 0) + $n;
        $stamp = gmdate('Y-m-d H:i:s', $now);
        LedgerBoxes::move($db, $taker, $state['currants'], $items, $state['items'], $now);
        $gotGoods = $hasTags ? self::boxCopyGoods($class, $givenTags) : self::boxGoods($class, $n);
        LedgerBoxes::trade($db, $op, $taker, LedgerBoxes::goods([], 0), $gotGoods, $stamp);
        $db->execute("INSERT INTO {$f} (group_id, uid, user_id, day, n) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE n = n + ?", [$gid, $uid, $taker, $day, $n, $n]);
        $db->execute("DELETE FROM {$f} WHERE group_id = ? AND day < ?", [$gid, gmdate('Y-m-d', $now - self::FREE_KEEP_DAYS * 86400)]);
        $db->execute("UPDATE {$t} SET class_tsid = ?, stock = ?, tags = ?, updated_at = ? WHERE group_id = ? AND uid = ?", [$left > 0 ? $class : '', $left, self::encodeBoxTags($leftTags), $stamp, $gid, $uid]);
        if ($left === 0) {
            self::soldOut($db, $ledger, $op, $gid, $uid, (int) $box['stocked_by'], $now);
        }
        $ledger->log($taker, 'hall', ['hall_free' => $op, 'group' => $gid, 'from' => (int) $box['stocked_by'], 'got' => [$class => $n]], $now);
        $who = (new Characters($db))->namesOf([$taker])[$taker] ?? Groups::UNNAMED_PLAYER;
        $out = ['status' => 'settled', 'free' => true, 'class' => $class, 'uid' => $uid, 'n' => $n, 'price' => 0, 'total' => 0, 'today' => $limit - $had - $n,
            'note' => "{$who} took " . $economy->label($class, $n) . " from the hall's shop, given away free."] + ($hasTags ? ['tags' => $givenTags] : []);
        self::record($db, $op, $gid, $taker, 'free', $class, $n, 0, $out, $now);
        return $out + ['stock' => $left];
    }

    /** I447: what `me` took today from each of the hall's boxes that give things away ({uid: n}). */
    private static function takenToday(Db $db, int $gid, int $me): array
    {
        $out = [];
        foreach ($db->rows('SELECT uid, n FROM ' . $db->table(self::FREE_TABLE) . ' WHERE group_id = ? AND user_id = ? AND day = ?', [$gid, $me, gmdate('Y-m-d')]) as $r) {
            $out[(int) $r['uid']] = (int) $r['n'];
        }
        return $out;
    }

    /**
     * Austin 2026-12-13 ("soldout": pay): a buyer took the last one, so the box's takings go straight to
     * its stocker, online or not, as Collect pays them (their ledger, a settled trade their save applies
     * on its next sync, the op record), and the box is free. Runs inside buy's transaction, under the
     * hall's lock and the box row's lock, as Collect and take do, so whichever comes first pays and the
     * other finds nothing: the takings are paid once. The payment's op comes from the buy's, which is
     * itself recorded once (a replayed buy answers from its record and never gets here).
     */
    private static function soldOut(Db $db, Ledger $ledger, string $buyOp, int $gid, int $uid, int $stocker, int $now): void
    {
        $t = $db->table(self::BOXES_TABLE);
        $income = (int) ($db->value("SELECT income FROM {$t} WHERE group_id = ? AND uid = ? FOR UPDATE", [$gid, $uid]) ?? 0);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        if ($income > 0 && $stocker > 0) {
            $op = 'hbs-' . substr(hash('sha256', $buyOp), 0, 16);
            $state = $ledger->lock($stocker, $now);
            LedgerBoxes::move($db, $stocker, $state['currants'] + $income, $state['items'], $state['items'], $now);
            LedgerBoxes::trade($db, $op, $stocker, LedgerBoxes::goods([], 0), LedgerBoxes::goods([], $income), $stamp);
            $db->execute("UPDATE {$t} SET income = 0, updated_at = ? WHERE group_id = ? AND uid = ?", [$stamp, $gid, $uid]);
            $ledger->log($stocker, 'hall', ['collected' => $income, 'group' => $gid, 'box' => $uid, 'op' => $op, 'sold_out' => $buyOp], $now);
            $out = ['status' => 'collected', 'op' => $op, 'currants' => $income];
            self::record($db, $op, $gid, $stocker, 'soldout', '', 0, $income, $out, $now);
        }
        self::freeIfDone($db, $gid, $uid, $stamp);
    }

    // —— Helpers ——

    /**
     * The group's hall with a street: {job, name, private}, or null (no group, no built hall, or a
     * hall whose street is not open yet). One a group, the first built (Groups::halls).
     */
    public static function hallOf(Db $db, int $gid): ?array
    {
        if ($gid <= 0) {
            return null;
        }
        $group = $db->row('SELECT name, mode FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ?', [$gid]);
        if ($group === null) {
            return null;
        }
        $job = $db->value('SELECT job_id FROM ' . $db->table(LedgerHall::TABLE) . " WHERE group_id = ? AND status = 'built' AND orphan_at IS NULL ORDER BY built_at ASC, claim_id ASC LIMIT 1", [$gid]);
        if (!is_string($job) || !in_array($job, self::STREETS, true)) {
            return null;
        }
        return ['job' => $job, 'name' => (string) $group['name'], 'private' => $group['mode'] === 'private'];
    }

    /**
     * The group's hall row, made with its boxes the first time, locked. The row is locked before anything is
     * written: an INSERT IGNORE of a row already there shares its lock, and two members at once then each wait
     * for the other to let go (a deadlock).
     */
    private static function lock(Db $db, int $gid, string $job, int $now): array
    {
        $t = $db->table(self::TABLE);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $read = static fn (): ?array => $db->row("SELECT decor, rev, library_decor, library_rev, cabinet, open_until, announced_at FROM {$t} WHERE group_id = ? FOR UPDATE", [$gid]);
        $row = $read();
        if ($row === null) {
            $db->execute("INSERT IGNORE INTO {$t} (group_id, job_id, rev, updated_at) VALUES (?, ?, 0, ?)", [$gid, $job, $stamp]);
            $row = $read();
        }
        for ($uid = 1; $uid <= self::BOXES; $uid++) {
            $db->execute('INSERT IGNORE INTO ' . $db->table(self::BOXES_TABLE) . " (group_id, uid, class_tsid, stock, price, income, updated_at) VALUES (?, ?, '', 0, 0, 0, ?)", [$gid, $uid, $stamp]);
        }
        return $row ?? ['decor' => null, 'rev' => 0, 'library_decor' => null, 'library_rev' => 0, 'cabinet' => null, 'open_until' => null, 'announced_at' => null];
    }

    /**
     * An op asked again: its stored answer with again: true; a refusal when it is another
     * player's or another kind; null when it is new.
     */
    private static function again(Db $db, string $op, int $actor, string $kind): ?array
    {
        $had = $db->row('SELECT actor_id, kind, answer FROM ' . $db->table(self::OPS) . ' WHERE op = ? FOR UPDATE', [$op]);
        if ($had === null) {
            return null;
        }
        if ((int) $had['actor_id'] !== $actor || $had['kind'] !== $kind) {
            return ['status' => 'refused', 'why' => 'gone', 'text' => self::TEXT_WRONG];
        }
        $answer = json_decode((string) $had['answer'], true);
        $answer = is_array($answer) ? $answer : ['status' => 'settled'];
        // The group chat heard it the first time.
        unset($answer['note']);
        foreach (['gave', 'got'] as $k) {
            if (array_key_exists($k, $answer)) {
                $answer[$k] = (object) $answer[$k];
            }
        }
        return $answer + ['again' => true];
    }

    private static function record(Db $db, string $op, int $gid, int $actor, string $kind, string $class, int $n, int $total, array $answer, int $now): void
    {
        $db->execute('INSERT INTO ' . $db->table(self::OPS) . ' (op, group_id, actor_id, kind, class_tsid, n, total, answer, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [$op, $gid, $actor, $kind, $class, $n, $total, self::encode($answer), gmdate('Y-m-d H:i:s', $now)]);
    }

    /**
     * The shop's boxes as `me` sees them: [{uid, class, stock, price, selling, stocker: {id, name} or
     * null, mine, income (their own box only), slip (I845: the stocker's few words, while it sells), free, today
     * (a box given away only)}]. I447: `free` is how
     * many a day the box gives each player and `today` what `me` may still take today.
     */
    public static function boxes(Db $db, int $gid, int $me): array
    {
        $rows = $db->rows('SELECT uid, class_tsid, stock, price, free_limit, income, stocked_by, pays_to, tags, slip FROM ' . $db->table(self::BOXES_TABLE) . ' WHERE group_id = ? ORDER BY uid', [$gid]);
        $by = [];
        $ids = [];
        foreach ($rows as $r) {
            $by[(int) $r['uid']] = $r;
            if (self::boxOwner($r) > 0) {
                $ids[] = self::boxOwner($r);
            }
        }
        $names = $ids === [] ? [] : (new Characters($db))->namesOf(array_values(array_unique($ids)));
        $out = [];
        $giving = array_filter($rows, static fn (array $r): bool => (int) $r['free_limit'] > 0) !== [];
        $took = $giving ? self::takenToday($db, $gid, $me) : [];
        for ($uid = 1; $uid <= self::BOXES; $uid++) {
            $r = $by[$uid] ?? ['class_tsid' => '', 'stock' => 0, 'price' => 0, 'free_limit' => 0, 'income' => 0, 'stocked_by' => 0, 'tags' => null];
            $free = (int) $r['price'] > 0 || (int) $r['stock'] <= 0 ? 0 : min(self::FREE_MAX, (int) $r['free_limit']);
            $owner = self::boxOwner($r);
            $stock = (int) $r['stock'];
            $box = ['uid' => $uid, 'class' => (string) $r['class_tsid'], 'stock' => $stock, 'price' => (int) $r['price'], 'selling' => (int) $r['price'] > 0 && $stock > 0,
                'stocker' => $owner > 0 ? ['id' => $owner, 'name' => $names[$owner] ?? Groups::UNNAMED_PLAYER] : null, 'mine' => $owner > 0 && $owner === $me];
            if ($stock > 0) {
                $tags = self::decodeBoxTags($r['tags'] ?? null, $stock);
                if (self::hasBoxTags($tags)) {
                    $box['tags'] = $tags;
                }
            }
            if ($box['selling'] && (string) ($r['slip'] ?? '') !== '') {
                $box['slip'] = (string) $r['slip'];
            }
            if ($free > 0) {
                $box += ['free' => $free, 'today' => max(0, $free - ($took[$uid] ?? 0))];
            }
            if ($box['mine']) {
                $box['income'] = (int) $r['income'];
            }
            // Stage 3 (HallExtras): where the box's takings go, stocker (stage 1's rule) or the group's bank.
            if (HallExtras::on()) {
                $box['pays'] = ($r['pays_to'] ?? 'stocker') === 'bank' ? 'bank' : 'stocker';
            }
            $out[] = $box;
        }
        return $out;
    }

    /** #1957: decode stored per-copy tags JSON aligned to `$stock` entries (FIFO). */
    private static function decodeBoxTags(mixed $raw, int $stock): array
    {
        if ($stock <= 0) {
            return [];
        }
        $list = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($list) || !array_is_list($list)) {
            return array_fill(0, $stock, null);
        }
        $out = [];
        for ($i = 0; $i < $stock; $i++) {
            $v = $list[$i] ?? null;
            $out[] = is_string($v) && $v !== '' ? $v : null;
        }
        return $out;
    }

    /** #1957: clean incoming per-copy tags for a giant-tagged potion stock move. */
    private static function cleanStockTags(Economy $economy, string $class, int $n, ?array $raw, int $now): array
    {
        $kind = $economy->tagKind($class);
        if ($kind !== 'giant' || $n <= 0) {
            return [];
        }
        $rules = $economy->tagRules();
        $list = is_array($raw) && array_is_list($raw) ? $raw : [];
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = CopyTags::clean($rules, 'giant', $list[$i] ?? null, $now * 1000);
        }
        return $out;
    }

    private static function hasBoxTags(array $tags): bool
    {
        foreach ($tags as $t) {
            if ($t !== null) {
                return true;
            }
        }
        return false;
    }

    private static function encodeBoxTags(array $tags): ?string
    {
        return self::hasBoxTags($tags) ? self::encode(array_values($tags)) : null;
    }

    /** #1957: trade goods carrying each tagged copy as a 1-count entry with `t` (mirrors LedgerBoxes::copyGoods). */
    private static function boxCopyGoods(string $class, array $tags, int $currants = 0): string
    {
        $full = Economy::shared()->points($class);
        $list = [];
        foreach (array_values($tags) as $t) {
            $list[] = ['c' => $class, 'n' => 1] + ($full > 0 ? ['r' => $full] : []) + ($t !== null ? ['t' => $t] : []);
        }
        return self::encode(['items' => $list, 'currants' => $currants]);
    }

    /**
     * I915: $n of a class into or out of a box. Tools and bottles say they are full, so a save that takes the
     * move in later (LedgerCopies) loses an unused one, never a worn one, and gains one with all its wear.
     */
    private static function boxGoods(string $class, int $n, int $currants = 0): string
    {
        $full = Economy::shared()->points($class);
        return $full > 0
            ? self::encode(['items' => [['c' => $class, 'n' => $n, 'r' => $full]], 'currants' => $currants])
            : LedgerBoxes::goods([$class => $n], $currants);
    }

    /**
     * I915: how many copies of a class the player's save says are not as good as new, and how many are in the
     * pack, with the settled moves it has not taken in yet. The game saves before it stocks, so a tool just used or mended is seen as it is.
     */
    private static function usedCopies(Db $db, Ledger $ledger, Economy $economy, int $user, string $class, int $now): array
    {
        $stored = $db->value('SELECT data FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ? FOR UPDATE', [$user]);
        $save = is_string($stored) ? json_decode($stored, true) : null;
        if (!is_array($save['entries'] ?? null)) {
            return [0, 0];
        }
        $entries = $ledger->ahead($user, $save['entries'], $class, $now);
        $state = is_string($entries['playerState'] ?? null) ? json_decode($entries['playerState'], true) : null;
        $row = $state['systems']['tools']['condition'][$class] ?? null;
        $packed = LedgerMath::count($state['inventory'][$class] ?? 0);
        $full = $economy->points($class);
        $copies = [];
        if (is_array($row)) {
            // An older save's one value is the first copy's (js/tools.js normalizeToolConditionState).
            $copies = match (true) {
                is_array($row['copies'] ?? null) => array_values($row['copies']),
                ($row['broken'] ?? false) === true => [0],
                default => [$row['remaining'] ?? null],
            };
        }
        $copies = array_pad(array_slice($copies, 0, $packed), $packed, $full);
        $extraUsed = 0;
        // Include server-tracked partial uses (LedgerUse) that have not been flushed back into MultiplayerSave yet.
        if (isset(LedgerUse::CLASSES[$class])) {
            $c = $db->table(Ledger::CREDITED);
            $rows = $db->rows("SELECT ref, n FROM {$c} WHERE user_id = ? AND kind = ? AND (ref = ? OR ref LIKE ?)", [$user, LedgerUse::KIND, $class, $class . '#%']);
            foreach ($rows as $r) {
                $ref = (string) ($r['ref'] ?? '');
                $idx = $ref === $class ? 0 : (str_starts_with($ref, $class . '#') ? (int) substr($ref, strlen($class) + 1) : -1);
                $left = (int) ($r['n'] ?? $full);
                if ($idx < 0 || $left >= $full) {
                    continue;
                }
                if ($idx < $packed) {
                    $cur = $copies[$idx];
                    $copies[$idx] = is_numeric($cur) ? min((float) $cur, (float) $left) : $left;
                } else {
                    $extraUsed++;
                }
            }
        }
        $used = count(array_filter($copies, static fn (mixed $r): bool => is_numeric($r) && $r < $full)) + $extraUsed;
        return [$used, $packed];
    }

    /**
     * The decor stored, or a room nobody has decorated yet ({placed: [], fresh: true}: hallux, the game
     * stands the kit out on its floor for a fresh room, js/group-hall-social.js hallRoomDecor), with what it is
     * owed put away in it (grants()).
     */
    private static function decorOf(?array $row, string $room = 'hall'): array
    {
        $lib = $room === 'library';
        $d = self::json($row[$lib ? 'library_decor' : 'decor'] ?? null);
        $d = is_array($d) && !array_is_list($d) ? $d : ['placed' => [], 'storage' => $lib ? self::LIBRARY_KIT : self::HALL_KIT, 'fresh' => true];
        foreach (self::grants($row, $room) as $c => $n) {
            $d['storage'][$c] = ($d['storage'][$c] ?? 0) + $n;
        }
        unset($d[self::LAMP_GIVEN]);
        return $d;
    }

    /** Unix seconds the hall is open until, or null when it is shut. */
    private static function openUntil(?array $row, int $now): ?int
    {
        $u = self::unix($row['open_until'] ?? null);
        return $u !== null && $u > $now ? $u : null;
    }

    /** Whether the hall's doors are open to anyone now. */
    public static function isOpen(Db $db, int $gid, int $now): bool
    {
        return self::openUntil($db->row('SELECT open_until FROM ' . $db->table(self::TABLE) . ' WHERE group_id = ?', [$gid]), $now) !== null;
    }

    private static function nextAnnounce(?array $row, int $now): ?int
    {
        $last = self::unix($row['announced_at'] ?? null);
        return $last === null || $last + self::ANNOUNCE_EVERY <= $now ? $now * 1000 : ($last + self::ANNOUNCE_EVERY) * 1000;
    }

    private static function unix(mixed $at): ?int
    {
        if (!is_string($at) || $at === '') {
            return null;
        }
        $t = strtotime($at . ' UTC');
        return $t === false ? null : $t;
    }

    private static function json(mixed $text): mixed
    {
        return is_string($text) && $text !== '' ? json_decode($text, true) : null;
    }

    private static function encode(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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

    /** Tells the realtime server; nothing is lost when it does not answer (the next read shows it). */
    private function tell(string $call, array $body): void
    {
        try {
            (new RealtimeCall($this->minn))->post($call, $body);
        } catch (\Throwable) {
        }
    }

    // —— Member Notes on the Hall Bulletin Board (#1357) ——

    /** PURE: clean a community bulletin note body (strip tags/controls, word-filter, cap length). */
    public static function cleanBoardNote(mixed $raw): string
    {
        return LedgerGift::text($raw, self::NOTE_MAX_CHARS, true);
    }

    #[Route(Method::Get, '/groddle/v1/halls/{id:\d+}/notes', policy: new Policy(Access::SignedIn))]
    public function notesRoute(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $gid = (int) $id;
        $me = $this->me();
        $db = $this->minn->db;
        if (self::hallOf($db, $gid) === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null) {
            throw new RestError('groddle_hall_note_member', self::TEXT_NOTE_MEMBER, 403);
        }
        return Response::json(self::boardNotesPayload($db, $gid, $me, $place['role'] !== 'member'));
    }

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/notes', policy: new Policy(Access::SignedIn))]
    public function postNoteRoute(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $gid = (int) $id;
        $me = $this->me();
        Logins::guard($request, $me);
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        if (in_array('chat', Moderation::silenced($db, $me), true)) {
            throw new RestError('groddle_chat_silenced', 'Sorry, you\'re currently suspended from this chat.', 403);
        }
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null) {
            throw new RestError('groddle_hall_note_member', self::TEXT_NOTE_MEMBER, 403);
        }
        $body = self::cleanBoardNote($request->json()['body'] ?? '');
        if ($body === '') {
            throw new RestError('groddle_hall_note_empty', self::TEXT_NOTE_EMPTY, 400);
        }
        $now = time();
        $out = Ledger::atomically($db, static function () use ($db, $gid, $hall, $me, $body, $now): array {
            self::lock($db, $gid, $hall['job'], $now);
            if (self::hallOf($db, $gid) === null) {
                throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
            }
            $place = Groups::memberOf($db, $gid, $me);
            if ($place === null) {
                throw new RestError('groddle_hall_note_member', self::TEXT_NOTE_MEMBER, 403);
            }
            $isLead = $place['role'] !== 'member';
            $table = $db->table(self::NOTES_TABLE);
            $count = (int) ($db->value("SELECT COUNT(*) FROM {$table} WHERE group_id = ?", [$gid]) ?? 0);
            if ($count >= self::NOTES_MAX) {
                throw new RestError('groddle_hall_note_full', self::TEXT_NOTE_FULL, 409);
            }
            $stamp = gmdate('Y-m-d H:i:s', $now);
            $db->execute("INSERT INTO {$table} (group_id, author_id, body, created_at) VALUES (?, ?, ?, ?)", [$gid, $me, $body, $stamp]);
            $noteId = (int) $db->value('SELECT LAST_INSERT_ID()');
            $payload = self::boardNotesPayload($db, $gid, $me, $isLead);
            $created = null;
            foreach ($payload['notes'] as $n) {
                if ((int) $n['id'] === $noteId) {
                    $created = $n;
                    break;
                }
            }
            return ['note' => $created] + $payload;
        });
        $this->tell('hall_note', ['group' => $gid, 'job' => $hall['job'], 'kind' => 'board_notes']);
        return Response::json($out, 201);
    }

    #[Route(Method::Delete, '/groddle/v1/halls/{id:\d+}/notes/{noteId:\d+}', policy: new Policy(Access::SignedIn))]
    public function deleteNoteRoute(Request $request, string $id, string $noteId): Response
    {
        HallFeatures::guard();
        $gid = (int) $id;
        $nid = (int) $noteId;
        $me = $this->me();
        Logins::guard($request, $me);
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null) {
            throw new RestError('groddle_hall_note_member', self::TEXT_NOTE_MEMBER, 403);
        }
        $isLead = $place['role'] !== 'member';
        $out = Ledger::atomically($db, static function () use ($db, $gid, $nid, $me, $isLead): array {
            $table = $db->table(self::NOTES_TABLE);
            $row = $db->row("SELECT id, author_id FROM {$table} WHERE id = ? AND group_id = ? FOR UPDATE", [$nid, $gid]);
            if ($row === null) {
                throw new RestError('groddle_hall_note_missing', self::TEXT_NOTE_MISSING, 404);
            }
            if ((int) $row['author_id'] !== $me && !$isLead) {
                throw new RestError('groddle_hall_note_delete', self::TEXT_NOTE_DELETE, 403);
            }
            $db->execute("DELETE FROM {$table} WHERE id = ? AND group_id = ?", [$nid, $gid]);
            return ['deleted' => $nid] + self::boardNotesPayload($db, $gid, $me, $isLead);
        });
        $this->tell('hall_note', ['group' => $gid, 'job' => $hall['job'], 'kind' => 'board_notes']);
        return Response::json($out, 200);
    }

    /** @return array{notes: list<array<string, mixed>>, max: int, maxChars: int, canPost: bool} */
    public static function boardNotesPayload(Db $db, int $gid, int $me, bool $isLead): array
    {
        $table = $db->table(self::NOTES_TABLE);
        $rows = $db->rows("SELECT id, author_id, body, created_at FROM {$table} WHERE group_id = ? ORDER BY created_at DESC, id DESC LIMIT " . self::NOTES_MAX, [$gid]);
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) $r['author_id'], $rows), static fn (int $i): bool => $i > 0)));
        $names = $ids === [] ? [] : (new Characters($db))->namesOf($ids);
        $notes = array_map(static function (array $r) use ($names, $me, $isLead): array {
            $aid = (int) $r['author_id'];
            return [
                'id' => (int) $r['id'],
                'body' => (string) $r['body'],
                'author' => ['id' => $aid, 'name' => $names[$aid] ?? Groups::UNNAMED_PLAYER],
                'at' => SaveShape::time((string) $r['created_at']),
                'canDelete' => $aid === $me || $isLead,
            ];
        }, $rows);
        return [
            'notes' => $notes,
            'max' => self::NOTES_MAX,
            'maxChars' => self::NOTE_MAX_CHARS,
            'canPost' => true,
        ];
    }

    // -- Group Hall Motions & Votes (#1454 / I521) --

    /** PURE: clean a hall motion title (single line, stripped, word-filtered, capped). */
    public static function cleanMotionTitle(mixed $raw): string
    {
        return LedgerGift::text($raw, self::MOTION_TITLE_MAX_CHARS, false);
    }

    /** PURE: clean a hall motion body (multiline, stripped, word-filtered, capped). */
    public static function cleanMotionBody(mixed $raw): string
    {
        return LedgerGift::text($raw, self::MOTION_BODY_MAX_CHARS, true);
    }

    /**
     * PURE: clean hall motion ballot choices (single line each, non-empty, case-insensitively
     * deduplicated preserving order, capped at MOTION_OPTIONS_MAX).
     *
     * @return list<string>
     */
    public static function cleanMotionOptions(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach (array_slice($raw, 0, 20) as $o) {
            $clean = LedgerGift::text($o, self::MOTION_OPTION_MAX_CHARS, false);
            if ($clean === '') {
                continue;
            }
            $key = mb_strtolower($clean, 'UTF-8');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $clean;
            if (count($out) >= self::MOTION_OPTIONS_MAX) {
                break;
            }
        }
        return $out;
    }

    /** PURE: validate motion duration in hours (0 = manual close, or an allowed preset). */
    public static function cleanMotionDuration(mixed $raw): int
    {
        if (!is_int($raw) && !(is_string($raw) && ctype_digit($raw))) {
            return 0;
        }
        $hours = (int) $raw;
        return in_array($hours, self::MOTION_DURATIONS, true) ? $hours : 0;
    }

    /** @return list<string> */
    private static function decodeMotionOptions(mixed $json): array
    {
        $raw = self::json($json);
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $o) {
            if (is_string($o) && $o !== '') {
                $out[] = $o;
            }
        }
        return $out;
    }

    #[Route(Method::Get, '/groddle/v1/halls/{id:\d+}/motions', policy: new Policy(Access::SignedIn))]
    public function motionsRoute(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $gid = (int) $id;
        $me = $this->me();
        $db = $this->minn->db;
        if (self::hallOf($db, $gid) === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null) {
            throw new RestError('groddle_hall_motion_member', self::TEXT_MOTION_MEMBER, 403);
        }
        return Response::json(self::motionsPayload($db, $gid, $me, $place['role'] !== 'member', time()));
    }

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/motions', policy: new Policy(Access::SignedIn))]
    public function createMotionRoute(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $gid = (int) $id;
        $me = $this->me();
        Logins::guard($request, $me);
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        if (in_array('chat', Moderation::silenced($db, $me), true)) {
            throw new RestError('groddle_chat_silenced', "Sorry, you're currently suspended from this chat.", 403);
        }
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null) {
            throw new RestError('groddle_hall_motion_member', self::TEXT_MOTION_MEMBER, 403);
        }
        $req = $request->json();
        $title = self::cleanMotionTitle($req['title'] ?? '');
        if ($title === '') {
            throw new RestError('groddle_hall_motion_title', self::TEXT_MOTION_TITLE, 400);
        }
        $body = self::cleanMotionBody($req['body'] ?? '');
        $options = self::cleanMotionOptions($req['options'] ?? null);
        if (count($options) < self::MOTION_OPTIONS_MIN || count($options) > self::MOTION_OPTIONS_MAX) {
            throw new RestError('groddle_hall_motion_options', self::TEXT_MOTION_OPTIONS, 400);
        }
        $hours = self::cleanMotionDuration($req['durationHours'] ?? ($req['duration'] ?? 0));
        $multi = ($req['multi'] ?? null) === true;
        $now = time();
        $out = Ledger::atomically($db, static function () use ($db, $gid, $hall, $me, $title, $body, $options, $hours, $multi, $now): array {
            self::lock($db, $gid, $hall['job'], $now);
            if (self::hallOf($db, $gid) === null) {
                throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
            }
            $place = Groups::memberOf($db, $gid, $me);
            if ($place === null) {
                throw new RestError('groddle_hall_motion_member', self::TEXT_MOTION_MEMBER, 403);
            }
            $isLead = $place['role'] !== 'member';
            $table = $db->table(self::MOTIONS_TABLE);
            $stamp = gmdate('Y-m-d H:i:s', $now);
            $count = (int) ($db->value("SELECT COUNT(*) FROM {$table} WHERE group_id = ?", [$gid]) ?? 0);
            if ($count >= self::MOTIONS_MAX) {
                throw new RestError('groddle_hall_motion_full', self::TEXT_MOTION_FULL, 409);
            }
            $openCount = (int) ($db->value("SELECT COUNT(*) FROM {$table} WHERE group_id = ? AND status = 'open' AND (closes_at IS NULL OR closes_at > ?)", [$gid, $stamp]) ?? 0);
            if ($openCount >= self::MOTIONS_OPEN_MAX) {
                throw new RestError('groddle_hall_motion_open_full', self::TEXT_MOTION_OPEN_FULL, 409);
            }
            $closesAt = $hours > 0 ? gmdate('Y-m-d H:i:s', $now + $hours * 3600) : null;
            $db->execute(
                "INSERT INTO {$table} (group_id, author_id, title, body, options_json, status, closes_at, created_at, multi) VALUES (?, ?, ?, ?, ?, 'open', ?, ?, ?)",
                [$gid, $me, $title, $body, self::encode($options), $closesAt, $stamp, $multi ? 1 : 0]
            );
            $motionId = (int) $db->value('SELECT LAST_INSERT_ID()');
            $payload = self::motionsPayload($db, $gid, $me, $isLead, $now);
            $created = null;
            foreach ($payload['motions'] as $m) {
                if ((int) $m['id'] === $motionId) {
                    $created = $m;
                    break;
                }
            }
            return ['motion' => $created] + $payload;
        });
        $this->tell('hall_note', ['group' => $gid, 'job' => $hall['job'], 'kind' => 'board_motions']);
        return Response::json($out, 201);
    }

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/motions/{motionId:\d+}/vote', policy: new Policy(Access::SignedIn))]
    public function voteMotionRoute(Request $request, string $id, string $motionId): Response
    {
        HallFeatures::guard();
        $gid = (int) $id;
        $mid = (int) $motionId;
        $me = $this->me();
        Logins::guard($request, $me);
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        if (in_array('chat', Moderation::silenced($db, $me), true)) {
            throw new RestError('groddle_chat_silenced', "Sorry, you're currently suspended from this chat.", 403);
        }
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null) {
            throw new RestError('groddle_hall_motion_member', self::TEXT_MOTION_MEMBER, 403);
        }
        $choice = $request->json()['choice'] ?? null;
        if (!is_int($choice) || $choice < 0) {
            throw new RestError('groddle_hall_motion_choice', self::TEXT_MOTION_CHOICE, 400);
        }
        // I886: `on` ticks or unticks one line of a vote that takes several. An older game sends none, and its one
        // pick is then the member's only pick, as its board shows.
        $on = $request->json()['on'] ?? null;
        if ($on !== null && !is_bool($on)) {
            throw new RestError('groddle_hall_motion_choice', self::TEXT_MOTION_CHOICE, 400);
        }
        $isLead = $place['role'] !== 'member';
        $now = time();
        $out = Ledger::atomically($db, static function () use ($db, $gid, $mid, $me, $choice, $on, $isLead, $now): array {
            $table = $db->table(self::MOTIONS_TABLE);
            $votesTable = $db->table(self::MOTION_VOTES_TABLE);
            $row = $db->row("SELECT id, status, options_json, closes_at, multi FROM {$table} WHERE id = ? AND group_id = ? FOR UPDATE", [$mid, $gid]);
            if ($row === null) {
                throw new RestError('groddle_hall_motion_missing', self::TEXT_MOTION_MISSING, 404);
            }
            $closesUnix = self::unix($row['closes_at'] ?? null);
            $isOpen = (string) ($row['status'] ?? '') === 'open' && ($closesUnix === null || $closesUnix > $now);
            if (!$isOpen) {
                throw new RestError('groddle_hall_motion_closed', self::TEXT_MOTION_CLOSED, 409);
            }
            $options = self::decodeMotionOptions($row['options_json'] ?? '');
            if ($choice < 0 || $choice >= count($options)) {
                throw new RestError('groddle_hall_motion_choice', self::TEXT_MOTION_CHOICE, 400);
            }
            $stamp = gmdate('Y-m-d H:i:s', $now);
            if ((int) $row['multi'] === 1) {
                $picks = $db->table(self::MOTION_PICKS_TABLE);
                if ($on === null) {
                    $db->execute("DELETE FROM {$picks} WHERE motion_id = ? AND user_id = ? AND choice <> ?", [$mid, $me, $choice]);
                }
                if ($on === false) {
                    $db->execute("DELETE FROM {$picks} WHERE motion_id = ? AND user_id = ? AND choice = ?", [$mid, $me, $choice]);
                } else {
                    $db->execute("INSERT IGNORE INTO {$picks} (motion_id, user_id, choice, voted_at) VALUES (?, ?, ?, ?)", [$mid, $me, $choice, $stamp]);
                }
            } else {
                $db->execute(
                    "INSERT INTO {$votesTable} (motion_id, user_id, choice, voted_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE choice = VALUES(choice), voted_at = VALUES(voted_at)",
                    [$mid, $me, $choice, $stamp]
                );
            }
            $payload = self::motionsPayload($db, $gid, $me, $isLead, $now);
            $updated = null;
            foreach ($payload['motions'] as $m) {
                if ((int) $m['id'] === $mid) {
                    $updated = $m;
                    break;
                }
            }
            return ['motion' => $updated] + $payload;
        });
        $this->tell('hall_note', ['group' => $gid, 'job' => $hall['job'], 'kind' => 'board_motions']);
        return Response::json($out, 200);
    }

    /** I886: whether members may pick more than one, changed by who started the vote or an officer until the first vote is in. */
    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/motions/{motionId:\d+}/multi', policy: new Policy(Access::SignedIn))]
    public function multiMotionRoute(Request $request, string $id, string $motionId): Response
    {
        HallFeatures::guard();
        $gid = (int) $id;
        $mid = (int) $motionId;
        $me = $this->me();
        Logins::guard($request, $me);
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null) {
            throw new RestError('groddle_hall_motion_member', self::TEXT_MOTION_MEMBER, 403);
        }
        $multi = $request->json()['multi'] ?? null;
        if (!is_bool($multi)) {
            throw new RestError('groddle_hall_motion_choice', self::TEXT_WRONG, 400);
        }
        $isLead = $place['role'] !== 'member';
        $now = time();
        $changed = false;
        $out = Ledger::atomically($db, static function () use ($db, $gid, $mid, $me, $multi, $isLead, $now, &$changed): array {
            $changed = false;
            $table = $db->table(self::MOTIONS_TABLE);
            // The motion's row lock: a vote takes it too, so none slips in beside the change.
            $row = $db->row("SELECT author_id, status, closes_at, multi FROM {$table} WHERE id = ? AND group_id = ? FOR UPDATE", [$mid, $gid]);
            if ($row === null) {
                throw new RestError('groddle_hall_motion_missing', self::TEXT_MOTION_MISSING, 404);
            }
            if ((int) $row['author_id'] !== $me && !$isLead) {
                throw new RestError('groddle_hall_motion_multi', self::TEXT_MOTION_MULTI, 403);
            }
            $closesUnix = self::unix($row['closes_at'] ?? null);
            if ((string) $row['status'] !== 'open' || ($closesUnix !== null && $closesUnix <= $now)) {
                throw new RestError('groddle_hall_motion_closed', self::TEXT_MOTION_CLOSED, 409);
            }
            if (((int) $row['multi'] === 1) !== $multi) {
                foreach ([self::MOTION_VOTES_TABLE, self::MOTION_PICKS_TABLE] as $votes) {
                    if ($db->value('SELECT 1 FROM ' . $db->table($votes) . ' WHERE motion_id = ? LIMIT 1 FOR UPDATE', [$mid]) !== null) {
                        throw new RestError('groddle_hall_motion_multi_fixed', self::TEXT_MOTION_MULTI_FIXED, 409);
                    }
                }
                $db->execute("UPDATE {$table} SET multi = ? WHERE id = ? AND group_id = ?", [$multi ? 1 : 0, $mid, $gid]);
                $changed = true;
            }
            return self::motionsPayload($db, $gid, $me, $isLead, $now);
        });
        if ($changed) {
            $this->tell('hall_note', ['group' => $gid, 'job' => $hall['job'], 'kind' => 'board_motions']);
        }
        return Response::json($out, 200);
    }

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/motions/{motionId:\d+}/close', policy: new Policy(Access::SignedIn))]
    public function closeMotionRoute(Request $request, string $id, string $motionId): Response
    {
        HallFeatures::guard();
        $gid = (int) $id;
        $mid = (int) $motionId;
        $me = $this->me();
        Logins::guard($request, $me);
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null) {
            throw new RestError('groddle_hall_motion_member', self::TEXT_MOTION_MEMBER, 403);
        }
        $isLead = $place['role'] !== 'member';
        $now = time();
        $out = Ledger::atomically($db, static function () use ($db, $gid, $mid, $me, $isLead, $now): array {
            $table = $db->table(self::MOTIONS_TABLE);
            $row = $db->row("SELECT id, author_id, status, closes_at FROM {$table} WHERE id = ? AND group_id = ? FOR UPDATE", [$mid, $gid]);
            if ($row === null) {
                throw new RestError('groddle_hall_motion_missing', self::TEXT_MOTION_MISSING, 404);
            }
            if ((int) $row['author_id'] !== $me && !$isLead) {
                throw new RestError('groddle_hall_motion_close', self::TEXT_MOTION_CLOSE, 403);
            }
            $closesUnix = self::unix($row['closes_at'] ?? null);
            $isOpen = (string) ($row['status'] ?? '') === 'open' && ($closesUnix === null || $closesUnix > $now);
            if ($isOpen) {
                $stamp = gmdate('Y-m-d H:i:s', $now);
                $db->execute(
                    "UPDATE {$table} SET status = 'closed', closed_at = ?, closed_by = ? WHERE id = ? AND group_id = ?",
                    [$stamp, $me, $mid, $gid]
                );
            }
            $payload = self::motionsPayload($db, $gid, $me, $isLead, $now);
            $updated = null;
            foreach ($payload['motions'] as $m) {
                if ((int) $m['id'] === $mid) {
                    $updated = $m;
                    break;
                }
            }
            return ['motion' => $updated] + $payload;
        });
        $this->tell('hall_note', ['group' => $gid, 'job' => $hall['job'], 'kind' => 'board_motions']);
        return Response::json($out, 200);
    }

    #[Route(Method::Delete, '/groddle/v1/halls/{id:\d+}/motions/{motionId:\d+}', policy: new Policy(Access::SignedIn))]
    public function deleteMotionRoute(Request $request, string $id, string $motionId): Response
    {
        HallFeatures::guard();
        $gid = (int) $id;
        $mid = (int) $motionId;
        $me = $this->me();
        Logins::guard($request, $me);
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $hall = self::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', self::TEXT_NONE, 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null) {
            throw new RestError('groddle_hall_motion_member', self::TEXT_MOTION_MEMBER, 403);
        }
        $isLead = $place['role'] !== 'member';
        $now = time();
        $out = Ledger::atomically($db, static function () use ($db, $gid, $mid, $me, $isLead, $now): array {
            $table = $db->table(self::MOTIONS_TABLE);
            $votesTable = $db->table(self::MOTION_VOTES_TABLE);
            $row = $db->row("SELECT id, author_id FROM {$table} WHERE id = ? AND group_id = ? FOR UPDATE", [$mid, $gid]);
            if ($row === null) {
                throw new RestError('groddle_hall_motion_missing', self::TEXT_MOTION_MISSING, 404);
            }
            if ((int) $row['author_id'] !== $me && !$isLead) {
                throw new RestError('groddle_hall_motion_delete', self::TEXT_MOTION_DELETE, 403);
            }
            $db->execute("DELETE FROM {$votesTable} WHERE motion_id = ?", [$mid]);
            $db->execute('DELETE FROM ' . $db->table(self::MOTION_PICKS_TABLE) . ' WHERE motion_id = ?', [$mid]);
            $db->execute("DELETE FROM {$table} WHERE id = ? AND group_id = ?", [$mid, $gid]);
            return ['deleted' => $mid] + self::motionsPayload($db, $gid, $me, $isLead, $now);
        });
        $this->tell('hall_note', ['group' => $gid, 'job' => $hall['job'], 'kind' => 'board_motions']);
        return Response::json($out, 200);
    }

    /** @return array{motions: list<array<string, mixed>>, openCount: int, max: int, maxOpen: int, maxTitleChars: int, maxBodyChars: int, maxOptionChars: int, maxOptions: int, canPropose: bool} */
    public static function motionsPayload(Db $db, int $gid, int $me, bool $isLead, int $now): array
    {
        $table = $db->table(self::MOTIONS_TABLE);
        $votesTable = $db->table(self::MOTION_VOTES_TABLE);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $rows = $db->rows(
            "SELECT id, author_id, title, body, options_json, status, closes_at, closed_at, closed_by, created_at, multi FROM {$table} WHERE group_id = ? ORDER BY (CASE WHEN status = 'open' AND (closes_at IS NULL OR closes_at > ?) THEN 0 ELSE 1 END) ASC, created_at DESC, id DESC LIMIT " . self::MOTIONS_MAX,
            [$gid, $stamp]
        );
        $mids = [];
        $userIds = [];
        foreach ($rows as $r) {
            $mids[] = (int) $r['id'];
            if ((int) $r['author_id'] > 0) {
                $userIds[] = (int) $r['author_id'];
            }
            if ((int) ($r['closed_by'] ?? 0) > 0) {
                $userIds[] = (int) $r['closed_by'];
            }
        }
        $counts = [];
        $mine = [];
        // I886: a vote that takes several keeps its picks apart: how many chose each line, who voted at all, and mine.
        $multis = array_values(array_map(static fn (array $r): int => (int) $r['id'], array_filter($rows, static fn (array $r): bool => (int) $r['multi'] === 1)));
        $voters = [];
        $picked = [];
        if ($mids !== []) {
            $ph = implode(',', array_fill(0, count($mids), '?'));
            foreach ($db->rows("SELECT motion_id, choice, COUNT(*) AS n FROM {$votesTable} WHERE motion_id IN ({$ph}) GROUP BY motion_id, choice", $mids) as $vc) {
                $counts[(int) $vc['motion_id']][(int) $vc['choice']] = (int) $vc['n'];
            }
            foreach ($db->rows("SELECT motion_id, choice FROM {$votesTable} WHERE user_id = ? AND motion_id IN ({$ph})", [$me, ...$mids]) as $mv) {
                $mine[(int) $mv['motion_id']] = (int) $mv['choice'];
            }
        }
        if ($multis !== []) {
            $picksTable = $db->table(self::MOTION_PICKS_TABLE);
            $ph = implode(',', array_fill(0, count($multis), '?'));
            foreach ($multis as $mid) {
                $counts[$mid] = [];
                unset($mine[$mid]);
            }
            foreach ($db->rows("SELECT motion_id, choice, COUNT(*) AS n FROM {$picksTable} WHERE motion_id IN ({$ph}) GROUP BY motion_id, choice", $multis) as $p) {
                $counts[(int) $p['motion_id']][(int) $p['choice']] = (int) $p['n'];
            }
            foreach ($db->rows("SELECT motion_id, COUNT(DISTINCT user_id) AS n FROM {$picksTable} WHERE motion_id IN ({$ph}) GROUP BY motion_id", $multis) as $p) {
                $voters[(int) $p['motion_id']] = (int) $p['n'];
            }
            foreach ($db->rows("SELECT motion_id, choice FROM {$picksTable} WHERE user_id = ? AND motion_id IN ({$ph}) ORDER BY choice", [$me, ...$multis]) as $p) {
                $picked[(int) $p['motion_id']][] = (int) $p['choice'];
                $mine[(int) $p['motion_id']] ??= (int) $p['choice']; // an older game shows one
            }
        }
        $userIds = array_values(array_unique($userIds));
        $names = $userIds === [] ? [] : (new Characters($db))->namesOf($userIds);
        $openCount = 0;
        $motions = [];
        foreach ($rows as $r) {
            $mid = (int) $r['id'];
            $aid = (int) $r['author_id'];
            $options = self::decodeMotionOptions($r['options_json'] ?? '');
            $tallies = array_fill(0, count($options), 0);
            foreach ($counts[$mid] ?? [] as $choiceIdx => $n) {
                if ($choiceIdx >= 0 && $choiceIdx < count($options)) {
                    $tallies[$choiceIdx] = $n;
                }
            }
            $totalVotes = array_sum($tallies);
            $myVote = isset($mine[$mid]) && $mine[$mid] >= 0 && $mine[$mid] < count($options) ? $mine[$mid] : null;
            $closesUnix = self::unix($r['closes_at'] ?? null);
            $isOpen = (string) ($r['status'] ?? '') === 'open' && ($closesUnix === null || $closesUnix > $now);
            if ($isOpen) {
                $openCount++;
            }
            $closedAt = null;
            if (!$isOpen) {
                if (is_string($r['closed_at'] ?? null) && $r['closed_at'] !== '') {
                    $closedAt = (string) $r['closed_at'];
                } elseif (is_string($r['closes_at'] ?? null) && $r['closes_at'] !== '') {
                    $closedAt = (string) $r['closes_at'];
                }
            }
            $closedById = (int) ($r['closed_by'] ?? 0);
            $motions[] = [
                'id' => $mid,
                'title' => (string) $r['title'],
                'body' => (string) $r['body'],
                'options' => $options,
                'tallies' => $tallies,
                'totalVotes' => $totalVotes,
                'myVote' => $myVote,
                'status' => $isOpen ? 'open' : 'closed',
                'author' => ['id' => $aid, 'name' => $names[$aid] ?? Groups::UNNAMED_PLAYER],
                'at' => SaveShape::time((string) $r['created_at']),
                'closesAt' => $r['closes_at'] !== null ? SaveShape::time((string) $r['closes_at']) : null,
                'closedAt' => $closedAt !== null ? SaveShape::time($closedAt) : null,
                'closedBy' => $closedById > 0 ? ['id' => $closedById, 'name' => $names[$closedById] ?? Groups::UNNAMED_PLAYER] : null,
                'canClose' => $isOpen && ($aid === $me || $isLead),
                'canDelete' => $aid === $me || $isLead,
                'multi' => (int) $r['multi'] === 1,
                'voters' => (int) $r['multi'] === 1 ? ($voters[$mid] ?? 0) : $totalVotes,
                'myVotes' => (int) $r['multi'] === 1 ? ($picked[$mid] ?? []) : ($myVote !== null ? [$myVote] : []),
                'canSetMulti' => $isOpen && $totalVotes === 0 && ($aid === $me || $isLead),
            ];
        }
        return [
            'motions' => $motions,
            'openCount' => $openCount,
            'max' => self::MOTIONS_MAX,
            'maxOpen' => self::MOTIONS_OPEN_MAX,
            'maxTitleChars' => self::MOTION_TITLE_MAX_CHARS,
            'maxBodyChars' => self::MOTION_BODY_MAX_CHARS,
            'maxOptionChars' => self::MOTION_OPTION_MAX_CHARS,
            'maxOptions' => self::MOTION_OPTIONS_MAX,
            'canPropose' => true,
            'canMulti' => true,
        ];
    }

    private function nameOf(int $id): string
    {
        return (new Characters($this->minn->db))->namesOf([$id])[$id] ?? Groups::UNNAMED_PLAYER;
    }

    private function me(): int
    {
        return $this->minn->reader->userId;
    }
}
