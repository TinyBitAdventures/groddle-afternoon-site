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
 * What else stands on a player's home street and in their house for anyone
 * there (register G328 and G332, lane HOMES3), read from the owner's stored
 * save and the site's own rows, never from what a visitor sends:
 *
 *   GET groddle/v1/homes/{id}/street
 *       200 {"owner":{"id","name"},"signpost":[{"position","id","name"}],
 *            "poles":[Pole],"sales":[{"op","uid","class","price"}],
 *            "boxes":[{"uid","class","price","stock"}],"key":true,
 *            "restores":[{"job","proto","yard","item","cycle","mult","token"}],
 *            "towers":[{"job","floor","token"}],"quarter":{"street","lot"}|null,
 *            "guestbook":{"new"}|null}
 *
 * - signpost: the arms of the owner's post (HomeSignpost).
 * - poles: Note Poles (items/note_pole.js) placed on the home street, in
 *   the house or on a floor of the Tower (Austin 2026-12-28), with the note posted on each (post 117-171: title and
 *   contents, last_editor and last_edited; onInputBoxResponse 323-347 keeps
 *   150 and 1000 characters). Kept in the owner's save, the game's
 *   features/home-street-mp-feature.js slice; cleaned here (text).
 * - sales: furniture the owner has put up for sale, at the site's price
 *   (LedgerFurniture).
 * - boxes: what the owner's Storage Display Boxes sell, at the site's
 *   price, and how many are left (LedgerBoxes); key: whether the caller may
 *   open the owner's cabinets (the owner, or a key-holder).
 * - restores: each worn-out cultivation's restoration project, with a
 *   token signed with the realtime secret ({k: home_restore, sub: the
 *   caller, o: owner, job, proto, yard, mult}) the game hands the realtime
 *   server (projects.go project_home), which runs it as a project everyone
 *   on that street or in that house shares (players/inc_jobs.js 420-470,
 *   quest.js type 5): the save is the only word on what is worn out.
 * - towers (G795): the Tower floor the owner has started building, if any,
 *   with a token ({k: home_tower, sub: the caller, o: owner, job, floor,
 *   got}) the game hands the realtime server the same way, which runs the
 *   floor as a project everyone on the floor under construction shares
 *   (home_projects.go kind "tower"). In Glitch the floor was a Workbench job
 *   (items/tower_expander.js, quests/job_tower_floor_3..9.js) and
 *   items/include/jobs.js let anyone put items and work into it; starting it
 *   (tower.js tower_start_expand) was the owner's. got: what the owner had
 *   put in alone before it was shared, from the save (the server takes it
 *   once, when it makes the project, and checks it against the floor's needs).
 *
 * - quarter: the owner's lot in the Quarter (Quarter::lotFor), for the home
 *   street signpost's quarter arm (ours, Austin 2026-11-27), or null; never
 *   an apartment (Austin 2026-12-01, #854); none to anyone but the owner while
 *   they hide their name on the lot's sign (#1026).
 * - apartment: the owner's apartment, its floor and door (Quarter::apartmentFor),
 *   for their house door's "Go to <name>'s apartment" (#1024, Austin 2026-12-05),
 *   or null; none to anyone but the owner while they hide their name on its
 *   door (#1026, Austin 2026-12-05). The two are kept apart: each follows its
 *   own home's show_name.
 * - guestbook: the Tower's guestbook, how many new lines its owner has ({"new"}),
 *   or null without a built Tower (TowerGuestbook).
 *
 * Who may read it: the owner, or anyone Neighbours lets visit (not blocked,
 * neither in the tutorial, the owner has a home).
 */
final readonly class HomeStreet
{
    /** The feature slice the game keeps its poles in. */
    public const SLICE = 'home-street-mp';

    /** Poles on one home (ours: the source capped nothing but the street's width). */
    public const POLES_MAX = 24;

    /** note_pole.js onInputBoxResponse 342-343. */
    public const TITLE_MAX = 150;
    public const BODY_MAX = 1000;

    /** instancePropsChoices 33-38 (the AS3 file has more; the server's lists are these). */
    public const SIZES = ['Tall', 'Medium', 'Short'];
    public const POLE_MAX = 10;
    public const SIGN_MAX = 9;

    /** Seconds a restoration token is good for. */
    public const TOKEN_TTL = 1800;

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/homes/{id:\d+}/street', policy: new Policy(Access::SignedIn))]
    public function street(Request $request, string $id): Response
    {
        $owner = (int) $id;
        $db = $this->minn->db;
        $me = $this->minn->reader->userId;
        $theirs = self::guest($db, $owner, $me);
        $name = (new Characters($db))->namesOf([$owner])[$owner] ?? 'Someone';
        $neighbours = new Neighbours($this->minn);
        $canHouse = $neighbours->mayEnter($request, $owner, $me);
        return Response::json([
            'owner' => ['id' => $owner, 'name' => $name],
            'signpost' => HomeSignpost::neighbors($db, $owner),
            // G1018: a Note Pole in the house is read by whoever may enter (Neighbours::mayEnter).
            'poles' => $canHouse ? self::poles($theirs) : array_values(array_filter(self::poles($theirs), static fn (array $p): bool => $p['room'] !== 'house')),
            'sales' => LedgerFurniture::listed($db, $owner),
            // Ticket 51: what the owner's Storage Display Boxes sell (LedgerBoxes), and whether the caller holds a key.
            'boxes' => LedgerBoxes::shown($db, $owner, $theirs),
            'key' => $owner === $me || LedgerBoxes::hasKey($db, $owner, $me),
            'restores' => $this->restores($request, $theirs, $me, $owner, $neighbours, $canHouse),
            'towers' => $this->towers($theirs, $me, $owner),
            'quarter' => Quarter::lotFor($db, $owner, $me),
            'apartment' => Quarter::apartmentFor($db, $owner, $me),
            'guestbook' => TowerGuestbook::card($db, $owner, $me, $theirs),
        ]);
    }

    /**
     * I947 (a Testers' Lab beta, the game's js/places-signpost.js): the owner's places, for the small signpost that
     * leads from each to the others. A place whose name the owner hides is left out for everybody else, with no
     * buddy or key exception (Quarter::apartmentFor), and a visitor in such a place is told of none of the others,
     * so the post never says whose it is. The house goes by its Quarter lot's sign.
     */
    #[Route(Method::Get, '/groddle/v1/homes/{id:\d+}/places', policy: new Policy(Access::SignedIn))]
    public function places(Request $request, string $id): Response
    {
        $owner = (int) $id;
        $me = (int) $this->minn->reader->userId;
        self::guest($this->minn->db, $owner, $me);
        return Response::json(['places' => Quarter::placesFor($this->minn->db, $owner, $me, (string) ($request->query('at') ?? 'house'))]);
    }

    /**
     * The owner's stored save, for someone who may visit their home street (and so their Tower, a public home in
     * Glitch: locations/tower.js 2-22); refused when they may not.
     */
    public static function guest(Db $db, int $owner, int $me): object
    {
        if ($owner <= 0 || (new Users($db))->find($owner) === null) {
            throw new RestError('groddle_home_player', Neighbours::TEXT_NOT_FOUND, 404);
        }
        $theirs = Neighbours::state($db, $owner);
        if (!Neighbours::hasHome($theirs)) {
            throw new RestError('groddle_home_none', Neighbours::TEXT_NO_HOUSE, 404);
        }
        if ($owner !== $me) {
            $ignores = $db->table(Buddies::IGNORES);
            if ($db->value("SELECT 1 FROM {$ignores} WHERE user_id = ? AND ignored_id = ?", [$owner, $me]) !== null) {
                throw new RestError('groddle_home_blocked', Neighbours::TEXT_BLOCKED, 403);
            }
            if (Neighbours::inTutorial($theirs)) {
                throw new RestError('groddle_home_newxp', Neighbours::TEXT_NEWXP, 403);
            }
            if (Neighbours::inTutorial(Neighbours::state($db, $me))) {
                throw new RestError('groddle_home_newxp_us', Neighbours::TEXT_NEWXP_US, 403);
            }
        }
        return $theirs;
    }

    /** How many finished floors the Tower in this save has (0 without a built one), 9 at most (config_base.js towers MAX_FLOORS). */
    public static function towerFloors(?object $state): int
    {
        $tower = $state?->systems?->features?->{'home-tower'} ?? null;
        return is_object($tower) && ($tower->built ?? false) === true && is_numeric($tower->floors ?? null) ? max(0, min(9, (int) $tower->floors)) : 0;
    }

    /** I572 (G1338): owner-only whole-house storage listing for Crafty Bot online. */
    #[Route(Method::Get, CraftyStorage::ROUTE_LIST, policy: new Policy(Access::SignedIn))]
    public function craftyStorage(Request $request): Response
    {
        $me = (int) $this->minn->reader->userId;
        $askedOwner = $request->query('owner');
        if ($askedOwner !== null && (int) $askedOwner !== $me) {
            throw new RestError('groddle_crafty_forbidden', 'You can only read storage in your own house.', 403);
        }
        return Response::json(CraftyStorage::listStorage($this->minn->db, $me, $request->query('place')));
    }

    /** I572 (G1338): owner-only atomic take from any floor of the owner's house for Crafty Bot online. */
    #[Route(Method::Post, CraftyStorage::ROUTE_TAKE, policy: new Policy(Access::SignedIn))]
    public function craftyTake(Request $request): Response
    {
        $me = (int) $this->minn->reader->userId;
        Logins::guard($request, $me);
        $body = $request->json();
        $req = is_array($body) ? CraftyStorage::parseTake($body, $me) : null;
        if (($req['error'] ?? null) === 'forbidden') {
            throw new RestError('groddle_crafty_forbidden', 'You can only take from storage in your own house.', 403);
        }
        if ($req === null) {
            throw new RestError('groddle_crafty_invalid', 'Not a valid Crafty Bot storage take.', 400);
        }
        $db = $this->minn->db;
        $ledger = Ledger::fromSeams($this->minn);
        $out = Ledger::atomically($db, static fn (): array => CraftyStorage::take($db, $ledger, $me, $req, time()));
        return Response::json($out, ($out['status'] ?? '') === 'refused' ? 409 : 200);
    }

    /** I572 (G1338): owner-only atomic tool wear / jar empty across house floors for Crafty Bot online. */
    #[Route(Method::Post, CraftyStorage::ROUTE_WEAR, policy: new Policy(Access::SignedIn))]
    public function craftyWear(Request $request): Response
    {
        $me = (int) $this->minn->reader->userId;
        Logins::guard($request, $me);
        $body = $request->json();
        $req = is_array($body) ? CraftyStorage::parseWear($body, $me) : null;
        if (($req['error'] ?? null) === 'forbidden') {
            throw new RestError('groddle_crafty_forbidden', 'You can only use tools in your own house.', 403);
        }
        if ($req === null) {
            throw new RestError('groddle_crafty_invalid', 'Not a valid Crafty Bot tool wear.', 400);
        }
        $db = $this->minn->db;
        $ledger = Ledger::fromSeams($this->minn);
        $out = Ledger::atomically($db, static fn (): array => CraftyStorage::wear($db, $ledger, $me, $req, time()));
        return Response::json($out, ($out['status'] ?? '') === 'refused' ? 409 : 200);
    }

    /**
     * The owner's Note Poles as the save keeps them, cleaned: room (street,
     * house or tower), floor (a tower's: 0 its ground floor), rx (x from the
     * house; on a Tower floor from the room's left end), the look and the note.
     * One said to stand on a floor the Tower has not got is left out.
     *
     * @return list<array<string, mixed>>
     */
    public static function poles(?object $state): array
    {
        $slice = $state?->systems?->features?->{self::SLICE} ?? null;
        $list = is_object($slice) && is_array($slice->poles ?? null) ? $slice->poles : [];
        $out = [];
        $floors = self::towerFloors($state);
        foreach (array_slice($list, 0, self::POLES_MAX) as $p) {
            if (!is_object($p) || !is_numeric($p->id ?? null) || !is_numeric($p->rx ?? null)) {
                continue;
            }
            $room = in_array($p->room ?? null, ['house', 'tower'], true) ? $p->room : 'street';
            $floor = is_int($p->floor ?? null) ? $p->floor : 0;
            // I880: a house's upper floors (js/home-street-mp.js HOUSE_POLE_FLOORS) have poles too.
            if (($room === 'tower' && ($floor < 0 || $floor >= $floors)) || ($room === 'house' && ($floor < 0 || $floor > 2))) {
                continue;
            }
            $cfg = is_object($p->cfg ?? null) ? $p->cfg : (object) [];
            $size = in_array($cfg->size ?? null, self::SIZES, true) ? $cfg->size : 'Tall';
            $pole = is_numeric($cfg->pole ?? null) ? max(1, min(self::POLE_MAX, (int) $cfg->pole)) : 1;
            $sign = is_numeric($cfg->sign ?? null) ? max(1, min(self::SIGN_MAX, (int) $cfg->sign)) : 1;
            $row = [
                'id' => max(1, (int) $p->id),
                'room' => $room,
                'rx' => (int) round((float) $p->rx),
                // #1861: a flipped pole is flipped for its visitors too (js/home-street-mp.js poleConfig).
                'cfg' => ['size' => $size, 'pole' => (string) $pole, 'sign' => (string) $sign] + (($cfg->flip ?? null) === true ? ['flip' => true] : []),
                'note' => null,
            ] + ($room === 'tower' || ($room === 'house' && $floor > 0) ? ['floor' => $floor] : [])
                // #2006: how far into the room it stands (js/home-street-mp.js POLE_BANDS); on the walk line, nothing.
                + ($room !== 'street' && in_array($p->band ?? null, ['bookshelf', 'chair', 'front'], true) ? ['band' => $p->band] : []);
            $note = is_object($p->note ?? null) ? $p->note : null;
            if ($note !== null) {
                $by = is_object($note->by ?? null) ? $note->by : (object) [];
                $row['note'] = [
                    'title' => self::text($note->title ?? '', self::TITLE_MAX),
                    'body' => self::text($note->body ?? '', self::BODY_MAX, true),
                    'by' => ['id' => is_numeric($by->id ?? null) ? max(0, (int) $by->id) : 0, 'name' => self::text($by->name ?? '', 40)],
                    'at' => is_numeric($note->at ?? null) ? max(0, (int) $note->at) : 0,
                ];
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Plain text as it was written, < and > too ("I <3 visitors": strip_tags cut a note there; the game draws it as
     * text, never HTML): no control characters (new lines kept in a body), at most max characters, bad words a
     * grawlix (WordFilter, the remake's own).
     */
    public static function text(mixed $s, int $max, bool $lines = false): string
    {
        if (!is_string($s)) {
            return '';
        }
        $s = (string) preg_replace($lines ? '/[^\P{C}\n]/u' : '/\p{C}/u', '', $s);
        if (!$lines) {
            $s = trim((string) preg_replace('/\s+/u', ' ', $s));
        }
        return WordFilter::text(mb_substr($s, 0, $max));
    }

    /**
     * Each worn-out cultivation in the owner's save that $me may restore (the home street's,
     * the back yard's if allowed inside the house, and any held apartment/treehouse/estate/extra-lot
     * room $me owns or may enter via ?place=), with its token for the realtime server (#2241).
     *
     * @return list<array<string, mixed>>
     */
    private function restores(Request $request, ?object $state, int $me, int $owner, Neighbours $neighbours, bool $canHouse): array
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        $homes = $state?->systems?->features?->homes ?? null;
        if ($secret === null || !is_object($homes)) {
            return [];
        }
        if (class_exists(AdminConsole::class) && AdminConsole::banned($this->minn->db, $me, $request) !== null) {
            return [];
        }
        $yards = ['street' => $homes->cult ?? null];
        if ($canHouse) {
            $yards['back'] = $homes->backYard ?? null;
        }
        $addRoom = function (string $kind, int $room) use (&$yards, $homes, $owner): void {
            if ($kind === HomeKinds::HOUSE || ($kind === HomeKinds::LOT && $room === 0) || !HomeKinds::isRoom($kind, $room)) {
                return;
            }
            $slice = HomeKinds::savedRoom($homes, $kind, $room);
            if ($slice === null) {
                return;
            }
            if ($kind === HomeKinds::APARTMENT) {
                $bog = Quarter::isBogApartment($this->minn, $owner, $room);
                $yname = $bog ? 'bog_cellar' : 'balcony';
                $where = $bog ? ($slice->bogCellar ?? null) : ($slice->balcony ?? null);
            } else {
                $yname = (string) array_key_first(HomeKinds::row($kind)['yards'] ?? []);
                $where = $slice->yard ?? null;
            }
            if ($yname !== '' && is_object($where)) {
                $yards[$room > 0 ? "{$yname}:{$room}" : $yname] = $where;
            }
        };
        if ($me === $owner) {
            $rows = $this->minn->db->rows('SELECT kind, room FROM ' . $this->minn->db->table(Quarter::TABLE) . ' WHERE user_id = ?', [$owner]);
            foreach ($rows as $r) {
                $addRoom((string) ($r['kind'] ?? ''), (int) ($r['room'] ?? 0));
            }
        } else {
            $place = (string) ($request->query('place') ?? '');
            $at = $place !== '' ? HomeKinds::read($place) : null;
            if ($at !== null && $at['kind'] !== HomeKinds::HOUSE && $neighbours->mayEnter($request, $owner, $me, $place)) {
                $addRoom($at['kind'], $at['room']);
            }
        }
        $out = [];
        $now = time();
        foreach ($yards as $yard => $where) {
            $items = is_object($where) && is_array($where->items ?? null) ? $where->items : [];
            foreach ($items as $it) {
                $row = self::restore($owner, $yard, $it);
                if ($row === null) {
                    continue;
                }
                if (is_numeric($it->rx ?? null)) {
                    $row['rx'] = (int) round((float) $it->rx);
                }
                $row['token'] = RealtimeTicket::sign(['k' => 'home_restore', 'sub' => $me, 'o' => $owner, 'job' => $row['job'], 'proto' => $row['proto'], 'yard' => $yard, 'mult' => $row['mult'], 'iat' => $now, 'exp' => $now + self::TOKEN_TTL], $secret);
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * G795: the floor the owner's Tower is building (the home-tower slice: built, expanding, floors 2
     * to 8), with its token for the realtime server.
     *
     * @return list<array{job: string, floor: int, token: string}>
     */
    private function towers(?object $state, int $me, int $owner): array
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        $row = self::tower($owner, $state?->systems?->features?->{'home-tower'} ?? null);
        if ($secret === null || $row === null) {
            return [];
        }
        $now = time();
        // Austin 2026-12-07 ("legacy = once"): a floor already being built before R70 names what the
        // owner had put in alone then; the realtime server refunds it the old way at its one cancel.
        $legacy = self::legacyGot($this->minn->db, $owner, $row['job'], $row['got']);
        $token = RealtimeTicket::sign(['k' => 'home_tower', 'sub' => $me, 'o' => $owner, 'job' => $row['job'], 'floor' => $row['floor'], 'got' => (object) $row['got'], 'iat' => $now, 'exp' => $now + self::TOKEN_TTL]
            + ($legacy !== [] ? ['lgot' => (object) $legacy] : []), $secret);
        return [['job' => $row['job'], 'floor' => $row['floor'], 'token' => $token]];
    }

    /** The ledger's credited kind that keeps each owner's Tower floor started before R70 ("<job>|<req>", "*": counted). */
    public const LEGACY = 'tlegacy';

    /**
     * Austin 2026-12-07: what the owner had put in alone on this floor before R70, as counted then,
     * each no more than the save shows now (requirement id => count; [] for a floor started since).
     *
     * @param array<string, int> $got
     * @return array<string, int>
     */
    public static function legacyGot(Db $db, int $owner, string $job, array $got): array
    {
        $out = [];
        $c = $db->table(Ledger::CREDITED);
        foreach ($db->rows("SELECT ref, n FROM {$c} WHERE user_id = ? AND kind = ? AND ref LIKE ?", [$owner, self::LEGACY, $job . '|%']) as $r) {
            $rid = substr((string) $r['ref'], strlen($job) + 1);
            $n = min((int) $r['n'], (int) ($got[$rid] ?? 0));
            if ($n > 0) {
                $out[$rid] = $n;
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Austin 2026-12-07 ("legacy = once"): counts, once per player, the Tower floor their stored save
     * shows being built and what they had put in alone (HomeStreet::tower), so that floor's one cancel
     * refunds it the old way (the realtime server marks it then). A player already counted is
     * skipped, so running it again adds nothing.
     *
     * @return array{players: int, counted: int, floors: int, dryRun: bool}
     */
    public static function snapshotTowerLegacy(Db $db, bool $dryRun = false): array
    {
        $c = $db->table(Ledger::CREDITED);
        $out = ['players' => 0, 'counted' => 0, 'floors' => 0, 'dryRun' => $dryRun];
        $stamp = gmdate('Y-m-d H:i:s');
        foreach ($db->rows('SELECT user_id FROM ' . $db->table(MultiplayerSave::TABLE) . ' ORDER BY user_id') as $r) {
            $user = (int) $r['user_id'];
            $out['players']++;
            if ($db->value("SELECT 1 FROM {$c} WHERE user_id = ? AND kind = ? AND ref = '*'", [$user, self::LEGACY]) !== null) {
                continue;
            }
            $row = self::tower($user, Neighbours::storedState($db, $user)?->systems?->features?->{'home-tower'} ?? null);
            $out['counted']++;
            $out['floors'] += $row !== null && $row['got'] !== [] ? 1 : 0;
            if ($dryRun) {
                continue;
            }
            Ledger::atomically($db, static function () use ($db, $c, $user, $row, $stamp): void {
                if ($db->value("SELECT 1 FROM {$c} WHERE user_id = ? AND kind = ? AND ref = '*' FOR UPDATE", [$user, self::LEGACY]) !== null) {
                    return;
                }
                foreach ($row['got'] ?? [] as $rid => $n) {
                    $db->execute("INSERT INTO {$c} (user_id, kind, ref, n, at) VALUES (?, ?, ?, ?, ?)", [$user, self::LEGACY, $row['job'] . '|' . $rid, $n, $stamp]);
                }
                $db->execute("INSERT INTO {$c} (user_id, kind, ref, n, at) VALUES (?, ?, '*', 0, ?)", [$user, self::LEGACY, $stamp]);
            });
        }
        return $out;
    }

    /**
     * G795: a Tower's floor under construction: the job id both games and the realtime server use
     * (js/home-tower.js towerFloorWire: t, the owner, then the floor being built, base 36), the floor,
     * and what the save says was put in (requirement ids to whole counts; the server checks them).
     *
     * @return array{job: string, floor: int, got: array<string, int>}|null
     */
    public static function tower(int $owner, mixed $tower): ?array
    {
        if ($owner <= 0 || !is_object($tower) || ($tower->built ?? false) !== true || ($tower->expanding ?? false) !== true || !is_numeric($tower->floors ?? null)) {
            return null;
        }
        $floors = (int) $tower->floors;
        if ($floors < 2 || $floors > 8) {
            return null;
        }
        $floor = $floors + 1;
        $got = [];
        foreach (is_object($tower->expansion ?? null) ? get_object_vars($tower->expansion) : [] as $rid => $n) {
            if (preg_match('/^r\d{1,6}$/', (string) $rid) === 1 && is_numeric($n) && (int) $n > 0) {
                $got[(string) $rid] = min(100000, (int) $n);
            }
            if (count($got) >= 16) {
                break;
            }
        }
        return ['job' => 't' . base_convert((string) $owner, 10, 36) . '-' . base_convert((string) $floor, 10, 36), 'floor' => $floor, 'got' => $got];
    }

    /**
     * PURE (#2241): the wire prefix letter and room number for a restoration yard name
     * ("street", "back", "balcony", "bog_cellar:1", "tree", "model:1", "lot:1"), or null if invalid.
     *
     * @return array{letter: string, room: int}|null
     */
    public static function restoreYardSpec(string $yard): ?array
    {
        if ($yard === 'street') {
            return ['letter' => 'h', 'room' => 0];
        }
        if ($yard === 'back') {
            return ['letter' => 'y', 'room' => 0];
        }
        $at = HomeKinds::readYard($yard);
        if ($at === null || $at['kind'] === HomeKinds::HOUSE) {
            return null;
        }
        $letter = HomeKinds::row($at['kind'])['yards'][$at['yard']] ?? null;
        return is_string($letter) && strlen($letter) === 1 ? ['letter' => $letter, 'room' => $at['room']] : null;
    }

    /**
     * A worn-out item's project: the job id the realtime server and both
     * games use (js/home-street-mp.js restoreWireId: h street, y back yard, or a
     * room yard's letter from HomeKinds — p balcony, c bog_cellar, t tree, m model, l lot —
     * then the owner, the item and its cycle, base 36, and -<room> for rooms past 0),
     * the proto and the lifespan multiplier the rewards are scaled by (quest.js:1762-1767
     * getMaxWearMultiplier; js/home-cultivation.js lifespanMultiplier).
     *
     * @return array{job: string, proto: string, yard: string, item: int, cycle: int, mult: float}|null
     */
    public static function restore(int $owner, string $yard, mixed $it): ?array
    {
        $spec = self::restoreYardSpec($yard);
        if ($owner <= 0 || $spec === null || !is_object($it) || ($it->depleted ?? false) !== true || !is_numeric($it->id ?? null)) {
            return null;
        }
        $proto = $it->protoClass ?? null;
        if (!is_string($proto) || preg_match('/^proto_[a-z_]{1,48}$/', $proto) !== 1 || $proto === 'proto_furniture_tower_chassis') {
            return null;
        }
        $id = (int) $it->id;
        $cycle = is_numeric($it->cycle ?? null) && (int) $it->cycle > 0 ? (int) $it->cycle : 1;
        if ($id <= 0) {
            return null;
        }
        $steps = is_numeric($it->lifeSteps ?? null) ? max(0, min(20, (int) floor((float) $it->lifeSteps))) : 0;
        $job = $spec['letter'] . base_convert((string) $owner, 10, 36) . '-' . base_convert((string) $id, 10, 36) . '-' . base_convert((string) $cycle, 10, 36)
            . ($spec['room'] > 0 ? '-' . $spec['room'] : '');
        if (strlen($job) > 16) {
            return null;
        }
        return ['job' => $job, 'proto' => $proto, 'yard' => $yard, 'item' => $id, 'cycle' => $cycle, 'mult' => round(1 + 0.05 * $steps, 2)];
    }
}
