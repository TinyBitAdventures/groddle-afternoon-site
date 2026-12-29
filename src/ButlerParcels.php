<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * The owner's Butler for real visitors (register G328, slice 2), the rules
 * of GameServerJS items/bag_butler.js: a visitor on someone's home street
 * leaves a package (leave_package 991-1144, onLeavePackage 3776-3845) with
 * or without a message, or a message alone (leave_message 1146-1195,
 * takeMessage 5833-5873), within the Butler's limits (classProps capacity 5,
 * package_limit 5, message_limit 10, bag_butler.js:27-32; a message is at
 * most 431 characters, 3762); the owner, back home, takes them one at a
 * time (giveNextMessage 2547-2630, giveNextPackage 2632-2776, giveStack
 * 2778-2792). Parcels wait in table groddle_butler_parcels until the owner
 * has taken them; the owner's game adds them to its own Butler.
 *
 * Anything of value moves through the ledger (Ledger, G335):
 *
 *   POST groddle/v1/ledger/butler  (the realtime server, signed: ServiceCall)
 *        {"op":"butler-<16 hex>","from":7,"to":9,"gave":Goods,"text":"…"}
 *        200 {"status":"settled"} | 409 {"status":"refused","why":"full|type|blocked|no_butler|short","text":"…"}
 *
 *   The package leaves the visitor's ledger at once, recorded as a settled
 *   trade with nobody (groddle_trades, b_id 0, as LedgerSpend does), so
 *   until the visitor's save lists the op as applied a write is compared as
 *   if it still held the package, and a load takes it out of the stored
 *   save. The realtime server (homes_butler.go) only asks for a visitor who
 *   stands on the owner's home street with a pass, so nobody leaves a
 *   parcel from afar; it never takes the client's word for the owner.
 *
 *   GET  groddle/v1/butler              the signed-in owner's parcels not yet taken, oldest first
 *   POST groddle/v1/butler/{op}/take    the owner takes one: a package goes into the owner's ledger
 *        200 {"status":"taken","id":op,"credit":"<op>-in"|null,"item":{"c":…,"n":…}|null}
 *        | 200 {"status":"done",…} (taken before)
 *
 *   GET  groddle/v1/butler/given?since=ms   I861: the homes whose Butler the signed-in player has left a package with
 *        since then (a gift Feat's start), each once, newest first: 200 {"given":[{"id":9,"name":"Bo"|null,"at":ms}]}.
 *        Only the player's own packages, never what a Butler holds; the name is null for an owner who hides theirs on
 *        any of their places, as a visit through one sends none.
 *
 *   Taking is recorded as a settled credit with nobody (a: the owner, got
 *   the package; the id <op>-in), applied by the owner's save as a trade is
 *   (the trade slice's applied list; a load applies it to the stored save).
 *   Between the two the package is the Butler's: in neither ledger, in
 *   this table.
 *
 * Ours: the Butler takes only what the ledger can carry (a tradeable class:
 * Economy); anything else gets the source's "Sorry, I'm not equipped to
 * carry that." A visitor the owner blocks is refused (the Butler's owner
 * would not have let them on the street: inc_pols.js:448-455).
 *
 * A wrapped Gift Box (G332, bag_butler.js:1013: leave_package lets
 * bag_gift_box_wrapped through though it is no_trade) goes as a give's box
 * does (LedgerGift): the server sends "box", the one to three stacks inside,
 * and "gave" is the box and those stacks, all of which leave the visitor's
 * ledger. The parcel row keeps the stacks (box); the owner's take credits
 * the box and the stacks and hands over one bag_gift_box_wrapped with them
 * inside ("item": {"c":"bag_gift_box_wrapped","n":1,"box":[…]}); a load that
 * missed either side applies it as LedgerGift::apply applies a box.
 *
 * A copy's own wear and words (G974, R18): the package's stack in "gave",
 * and each stack in "box", may carry "r" (wear) and "t" (a Cubimal's name
 * ...: CopyTags), as a trade's stack does; they are checked again here, kept
 * with the parcel (columns r and tag, the box's JSON) and handed to the owner
 * on the item, so a named Cubimal arrives named and a worn tool worn (the
 * source's Butler moved the itemstack itself, bag_butler.js leave_package).
 * A parcel without them goes as before.
 *
 * A written note (notes2) keeps its words and the writer the site finds from
 * its own records (GroundNotes::settledTag, NoteTrail: the visitor, unless the
 * named writer's very words reached them), and goes to the owner with the
 * writer's name (GroundNotes::outOne), as a note on the ground.
 */
final readonly class ButlerParcels
{
    public const TABLE = 'groddle_butler_parcels';

    public const ROUTE = '/groddle/v1/ledger/butler';

    /** bag_butler.js:27-32 classProps. */
    public const CAPACITY = 5;
    public const PACKAGE_LIMIT = 5;
    public const MESSAGE_LIMIT = 10;

    /** bag_butler.js:3762, 5850: input_max_chars and the slice. */
    public const MESSAGE_MAX = 431;

    /** I861: how far back `given` looks at most (a Feat runs a day), and the most homes it names. */
    public const GIVEN_MS = 48 * 3_600_000;
    public const GIVEN_MAX = 200;

    /** The most of one class in a package (a stack). */
    public const COUNT_MAX = 9999;

    // include/butler_strings.js 143, 159, 160; ours for the rest.
    public const TEXT_MESSAGE_FAIL = "Sorry, I can't remember any more messages.";
    public const TEXT_PACKAGE_FAIL = "Sorry, I can't carry any more packages.";
    public const TEXT_TYPE_FAIL = "Sorry, I'm not equipped to carry that.";
    public const TEXT_NO_BUTLER = "They haven't unboxed their Butler yet.";
    public const TEXT_BLOCKED = 'You are blocked by that player.';
    public const TEXT_SHORT = "You don't have that any more.";
    public const TEXT_EMPTY = 'Leave a package or a message.';

    /** A wrapped box (LedgerGift's classes and its three slots). */
    public const WRAPPED = LedgerGift::WRAPPED;
    public const BOX = LedgerGift::BOX;

    public function __construct(private Seams $minn)
    {
    }

    // —— The realtime server ——

    #[Route(Method::Post, self::ROUTE, policy: new Policy(Access::Public))]
    public function leave(Request $request): Response
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', self::ROUTE, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $body = json_decode($request->body, true);
        $op = is_array($body) ? ($body['op'] ?? null) : null;
        $from = is_array($body) ? ($body['from'] ?? null) : null;
        $to = is_array($body) ? ($body['to'] ?? null) : null;
        $gave = is_array($body) && is_array($body['gave'] ?? null) ? LedgerMath::goods($body['gave']) : null;
        $text = is_array($body) ? self::cleanText($body['text'] ?? '') : null;
        $box = is_array($body) && array_key_exists('box', $body) ? self::boxOf($body['box'], $gave) : [];
        $copy = $box === [] && is_array($body) ? self::copyOf($body['gave']['items'][0] ?? null) : ['r' => null, 'tag' => null];
        if (!self::opId($op) || !is_int($from) || $from <= 0 || !is_int($to) || $to <= 0 || $from === $to || $gave === null || $text === null || $box === null
            || $gave['currants'] !== 0 || ($box === [] && (count($gave['items']) > 1 || (int) (array_values($gave['items'])[0] ?? 1) > self::COUNT_MAX))) {
            throw new RestError('groddle_ledger_invalid', 'Not a parcel.', 400);
        }
        if ($gave['items'] === [] && $text === '') {
            throw new RestError('groddle_ledger_invalid', self::TEXT_EMPTY, 400);
        }
        $db = $this->minn->db;
        $out = Ledger::atomically($db, function () use ($db, $op, $from, $to, $gave, $text, $box, $copy): array {
            // notes2: a note's writer, found from the site's records, never the visitor's word.
            if ($copy['tag'] !== null && array_keys($gave['items']) === [CopyTags::NOTE]) {
                $copy['tag'] = GroundNotes::settledTag($db, $from, GroundNotes::claim(CopyTags::decode($copy['tag'])));
            }
            return $this->take($op, $from, $to, $gave, $text, time(), $box, $copy);
        });
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /**
     * @param array{items: array<string,int>, currants: int} $gave
     * @param array{r: ?int, tag: ?string} $copy the package's own wear and words (copyOf)
     * @return array{status: string, why?: string, text?: string}
     */
    private function take(string $op, int $from, int $to, array $gave, string $text, int $now, array $box = [], array $copy = ['r' => null, 'tag' => null]): array
    {
        $db = $this->minn->db;
        $trades = $db->table(Ledger::TRADES);
        $parcels = $db->table(self::TABLE);
        if ($db->value("SELECT 1 FROM {$parcels} WHERE id = ?", [$op]) !== null) {
            return ['status' => 'settled'];
        }
        $held = $db->row("SELECT status FROM {$trades} WHERE trade_id = ? FOR UPDATE", [$op]);
        if ($held !== null) {
            if ($held['status'] === 'settled') {
                return ['status' => 'settled'];
            }
            // #1373: a void row was only ever inserted on a short/waiting ledger refusal (below), never for full.
            $waiting = (Ledger::fromSeams($this->minn))->waitingFor($from, ['items' => $gave['items'], 'currants' => 0], 'leave', $now);
            return $waiting !== null
                ? ['status' => 'refused', 'why' => 'waiting', 'text' => $waiting['text']]
                : ['status' => 'refused', 'why' => 'short', 'text' => self::TEXT_SHORT];
        }
        $refuse = function (string $why, string $words) use ($op, $from, $now): array {
            (Ledger::fromSeams($this->minn))->log($from, 'refuse', ['butler' => $op, 'why' => $why], $now);
            return ['status' => 'refused', 'why' => $why, 'text' => $words];
        };
        $ignores = $db->table(Buddies::IGNORES);
        if ($db->value("SELECT 1 FROM {$ignores} WHERE user_id = ? AND ignored_id = ?", [$to, $from]) !== null) {
            return $refuse('blocked', self::TEXT_BLOCKED);
        }
        // The owner's Butler row first (FOR UPDATE on the save keeps two visitors from both taking the last place).
        $saves = $db->table(MultiplayerSave::TABLE);
        $db->value("SELECT version FROM {$saves} WHERE user_id = ? FOR UPDATE", [$to]);
        $state = Neighbours::state($db, $to);
        $butler = $state?->systems?->features?->butler ?? null;
        if (!is_object($butler) || ($butler->owned ?? false) !== true) {
            return $refuse('no_butler', self::TEXT_NO_BUTLER);
        }
        $room = self::room($butler, $this->waiting($to), $gave['items'] !== [], $text !== '');
        if ($room !== null) {
            return $refuse('full', $room);
        }
        // A wrapped box is one parcel of one bag_gift_box_wrapped; the ledger moves the box and what is inside.
        $class = $box !== [] ? self::WRAPPED : (string) (array_key_first($gave['items']) ?? '');
        $count = $class === '' ? 0 : ($box !== [] ? 1 : (int) $gave['items'][$class]);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        if ($class !== '') {
            foreach (array_keys($gave['items']) as $c) {
                if (!Economy::shared()->tradeable((string) $c)) {
                    return $refuse('type', self::TEXT_TYPE_FAIL);
                }
            }
            $ledger = Ledger::fromSeams($this->minn);
            $mine = $ledger->lock($from, $now);
            foreach ($gave['items'] as $c => $n) {
                if (($mine['items'][$c] ?? 0) < $n) {
                    $db->execute("INSERT INTO {$trades} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'void', ?, 0, ?, '{\"items\":[],\"currants\":0}', ?, ?)", [$op, $from, self::goodsJson($gave), $stamp, $stamp]);
                    // #754 (as #691): past today's limit, not yet in the ledger (Ledger::waitingFor), says so.
                    $waiting = $ledger->waitingFor($from, ['items' => $gave['items'], 'currants' => 0], 'leave', $now);
                    return $waiting !== null ? $refuse('waiting', $waiting['text']) : $refuse('short', self::TEXT_SHORT);
                }
            }
            foreach ($gave['items'] as $c => $n) {
                self::move($db, $from, $mine, (string) $c, -$n, $now);
            }
            $db->execute("INSERT INTO {$trades} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, ?, '{\"items\":[],\"currants\":0}', ?, ?)", [$op, $from, self::goodsJson($gave), $stamp, $stamp]);
            $ledger->log($from, 'butler', ['butler' => $op, 'to' => $to, 'gave' => ['items' => (object) $gave['items'], 'currants' => 0], 'box' => $box !== []], $now);
        }
        $plain = $box === [] && $class !== '';
        $db->execute("INSERT INTO {$parcels} (id, owner_id, from_id, class_tsid, count, r, tag, message, box, at_ms, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", [$op, $to, $from, $class, $count, $plain ? $copy['r'] : null, $plain ? $copy['tag'] : null, $text, $box === [] ? '' : (string) json_encode($box, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $now * 1000, $stamp]);
        return ['status' => 'settled'];
    }

    /**
     * leave_package / leave_message conditions (bag_butler.js 1022-1044,
     * 1159-1176) on the Butler as the owner's save keeps it plus the parcels
     * it has not picked up yet: the reason it is full, or null.
     *
     * @param list<array{id: string, item: bool, text: bool}> $waiting
     */
    public static function room(object $butler, array $waiting, bool $package, bool $message): ?string
    {
        $packages = is_array($butler->packages ?? null) ? $butler->packages : [];
        $messages = is_array($butler->messages ?? null) ? $butler->messages : [];
        $known = [];
        $withPackage = 0;
        foreach ($packages as $p) {
            if (is_object($p) && is_string($p->id ?? null)) {
                $known[$p->id] = true;
            }
        }
        foreach ($messages as $m) {
            if (is_object($m)) {
                if (is_string($m->id ?? null)) {
                    $known[$m->id] = true;
                }
                if (!empty($m->withPackage)) {
                    $withPackage++;
                }
            }
        }
        $nPackages = count($packages);
        $nMessages = count($messages);
        foreach ($waiting as $w) {
            if (isset($known[$w['id']]) || isset($known[$w['id'] . ':m'])) {
                continue;
            }
            if ($w['item']) {
                $nPackages++;
            }
            if ($w['text']) {
                $nMessages++;
                if ($w['item']) {
                    $withPackage++;
                }
            }
        }
        // countContents() >= capacity: the packages and the visitors' gift, against 5 plus one for the gift.
        $gift = is_object($butler->gift ?? null) ? 1 : 0;
        $packagesNoMessages = $nPackages - $withPackage;
        if ($package) {
            if ($nPackages + $gift >= self::CAPACITY + $gift || $nPackages >= self::PACKAGE_LIMIT || $nMessages + $packagesNoMessages >= self::MESSAGE_LIMIT) {
                return self::TEXT_PACKAGE_FAIL;
            }
            return $message && $nMessages >= self::MESSAGE_LIMIT ? self::TEXT_MESSAGE_FAIL : null;
        }
        if ($nMessages >= self::MESSAGE_LIMIT || $nMessages + $packagesNoMessages >= self::MESSAGE_LIMIT) {
            return self::TEXT_MESSAGE_FAIL;
        }
        return null;
    }

    /** @return list<array{id: string, item: bool, text: bool}> */
    private function waiting(int $owner): array
    {
        return self::waitingFor($this->minn->db, $owner);
    }

    /** @return list<array{id: string, item: bool, text: bool}> */
    public static function waitingFor(\Minn\Db $db, int $owner): array
    {
        $out = [];
        foreach ($db->rows('SELECT id, class_tsid, message FROM ' . $db->table(self::TABLE) . ' WHERE owner_id = ? AND taken_at IS NULL', [$owner]) as $r) {
            $out[] = ['id' => (string) $r['id'], 'item' => (string) $r['class_tsid'] !== '', 'text' => (string) $r['message'] !== ''];
        }
        return $out;
    }

    // —— The owner ——

    /** The signed-in owner's parcels the Butler holds for them, oldest first. */
    #[Route(Method::Get, '/groddle/v1/butler', policy: new Policy(Access::SignedIn))]
    public function list(Request $request): Response
    {
        $db = $this->minn->db;
        $me = $this->minn->reader->userId;
        $rows = $db->rows('SELECT id, from_id, class_tsid, count, r, tag, message, box, at_ms FROM ' . $db->table(self::TABLE) . ' WHERE owner_id = ? AND taken_at IS NULL ORDER BY at_ms, id LIMIT 40', [$me]);
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['from_id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $from = (int) $r['from_id'];
            $class = (string) $r['class_tsid'];
            $out[] = [
                'id' => (string) $r['id'],
                'from' => ['id' => $from, 'name' => $names[$from] ?? 'Someone'],
                'item' => $class === '' ? null : self::noteOut($db, self::rowItem($r), $r),
                'text' => (string) $r['message'],
                'at' => (int) $r['at_ms'],
            ];
        }
        return Response::json(['parcels' => $out]);
    }

    /** I861: whose Butler I have left a package with since then. */
    #[Route(Method::Get, '/groddle/v1/butler/given', policy: new Policy(Access::SignedIn))]
    public function given(Request $request): Response
    {
        $db = $this->minn->db;
        $asked = $request->query('since');
        $since = max(is_string($asked) && preg_match('/^\d{1,14}$/', $asked) === 1 ? (int) $asked : 0, time() * 1000 - self::GIVEN_MS);
        $rows = $db->rows('SELECT owner_id, MIN(at_ms) AS first_ms FROM ' . $db->table(self::TABLE) . " WHERE from_id = ? AND class_tsid <> '' AND at_ms >= ? GROUP BY owner_id ORDER BY first_ms DESC, owner_id LIMIT " . self::GIVEN_MAX, [$this->minn->reader->userId, $since]);
        $ids = array_map(static fn (array $r): int => (int) $r['owner_id'], $rows);
        $names = (new Characters($db))->namesOf($ids);
        $hidden = $ids === [] ? [] : array_column($db->rows('SELECT DISTINCT user_id FROM ' . $db->table(Quarter::TABLE) . ' WHERE show_name = 0 AND user_id IN (?)', [$ids]), 'user_id', 'user_id');
        return Response::json(['given' => array_map(static fn (array $r): array => [
            'id' => (int) $r['owner_id'],
            'name' => isset($hidden[$r['owner_id']]) ? null : ($names[(int) $r['owner_id']] ?? null),
            'at' => (int) $r['first_ms'],
        ], $rows)]);
    }

    /** giveStack / the message read: the owner takes one parcel; a package comes into their ledger. */
    #[Route(Method::Post, '/groddle/v1/butler/{id:butler-[0-9a-f]+}/take', policy: new Policy(Access::SignedIn))]
    public function takeOne(Request $request, string $id): Response
    {
        Logins::guard($request, (int) $this->minn->reader->userId); // 409 character_changed from a page of another character
        if (!self::opId($id)) {
            throw new RestError('groddle_butler_parcel', 'The Butler has nothing like that for you.', 404);
        }
        $me = $this->minn->reader->userId;
        $out = Ledger::atomically($this->minn->db, function () use ($id, $me): ?array {
            $db = $this->minn->db;
            $parcels = $db->table(self::TABLE);
            $row = $db->row("SELECT owner_id, class_tsid, count, r, tag, box, taken_at FROM {$parcels} WHERE id = ? FOR UPDATE", [$id]);
            if ($row === null || (int) $row['owner_id'] !== $me) {
                return null;
            }
            $class = (string) $row['class_tsid'];
            $item = $class === '' ? null : self::noteOut($db, self::rowItem($row), $row);
            $credit = $class === '' ? null : $id . '-in';
            if ($row['taken_at'] !== null) {
                return ['status' => 'done', 'id' => $id, 'credit' => $credit, 'item' => $item];
            }
            $now = time();
            $stamp = gmdate('Y-m-d H:i:s', $now);
            if ($item !== null) {
                $ledger = Ledger::fromSeams($this->minn);
                $state = $ledger->lock($me, $now);
                // A wrapped box comes in as the box and what is inside (LedgerMath::holdings counts it so).
                $counts = self::countsOf($item);
                foreach ($counts as $c => $n) {
                    self::move($db, $me, $state, (string) $c, $n, $now);
                }
                $got = self::goodsJson(['items' => $counts, 'currants' => 0]);
                $db->execute('INSERT IGNORE INTO ' . $db->table(Ledger::TRADES) . " (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, '{\"items\":[],\"currants\":0}', ?, ?, ?)", [$credit, $me, $got, $stamp, $stamp]);
                $ledger->log($me, 'butler', ['butler' => $id, 'took' => (object) $counts], $now);
            }
            $db->execute("UPDATE {$parcels} SET taken_at = ? WHERE id = ?", [$stamp, $id]);
            return ['status' => 'taken', 'id' => $id, 'credit' => $credit, 'item' => $item];
        });
        if ($out === null) {
            throw new RestError('groddle_butler_parcel', 'The Butler has nothing like that for you.', 404);
        }
        return Response::json($out);
    }

    // —— A wrapped box (G332) ——

    /**
     * The stacks inside a wrapped box the realtime server sent ("box"),
     * checked against "gave" (the box itself and those stacks, LedgerGift's
     * shape): [] when there is no box, null when it is not one.
     *
     * @param array{items: array<string,int>, currants: int}|null $gave
     * @return list<array{c: string, n: int, r?: int, t?: mixed}>|null
     */
    public static function boxOf(mixed $box, ?array $gave): ?array
    {
        if ($box === null || $box === false || $box === []) {
            return [];
        }
        if (!is_array($box) || $gave === null || !array_is_list($box) || count($box) < 1 || count($box) > LedgerGift::BOX_SLOTS) {
            return null;
        }
        $out = [];
        $want = [self::BOX => 1];
        foreach ($box as $it) {
            $c = is_array($it) ? ($it['c'] ?? null) : null;
            $n = is_array($it) ? ($it['n'] ?? null) : null;
            if (!is_string($c) || preg_match('/^[a-z0-9_]{1,64}$/', $c) !== 1 || in_array($c, [self::BOX, self::WRAPPED], true) || !is_int($n) || $n < 1 || $n > self::COUNT_MAX || isset($want[$c])) {
                return null;
            }
            $row = ['c' => $c, 'n' => $n];
            $copy = self::copyOf($it);
            if ($copy['r'] !== null) {
                $row['r'] = $copy['r'];
            }
            if ($copy['tag'] !== null) {
                $row['t'] = CopyTags::decode($copy['tag']); // G974: the copy's own words, inside the box too
            }
            $want[$c] = $n;
            $out[] = $row;
        }
        ksort($want);
        return $want === $gave['items'] ? $out : null;
    }

    /**
     * A parcel's item as the owner's game reads it: a wrapped box carries what
     * is inside; a stack its copy's own wear (r) and words (t, one copy only).
     */
    public static function itemOf(string $class, int $count, string $box, ?int $r = null, ?string $tag = null): array
    {
        $inside = $box === '' ? [] : json_decode($box, true);
        if ($class === self::WRAPPED && is_array($inside) && $inside !== []) {
            return ['c' => $class, 'n' => 1, 'box' => array_values($inside)];
        }
        $out = ['c' => $class, 'n' => $count];
        if ($r !== null) {
            $out['r'] = $r;
        }
        if ($count === 1 && $tag !== null && ($t = CopyTags::decode($tag)) !== null) {
            $out['t'] = $t;
        }
        return $out;
    }

    /** notes2: a note's words with their writer's name (GroundNotes::outOne), as a note on the ground. */
    private static function noteOut(\Minn\Db $db, array $item, array $row): array
    {
        if ($item['c'] === CopyTags::NOTE && isset($item['t'])) {
            $t = GroundNotes::outOne($db, $row['tag'] ?? null);
            if ($t === null) {
                unset($item['t']);
            } else {
                $item['t'] = $t;
            }
        }
        return $item;
    }

    /** A parcel row's item (itemOf); rows from before G974 have no r or tag. */
    private static function rowItem(array $row): array
    {
        $r = $row['r'] ?? null;
        $tag = $row['tag'] ?? null;
        return self::itemOf((string) $row['class_tsid'], (int) $row['count'], (string) ($row['box'] ?? ''), $r === null ? null : (int) $r, is_string($tag) && $tag !== '' ? $tag : null);
    }

    /**
     * G974: one stack's own wear and words as the realtime server sent them
     * (homes_help.go copyOf, a trade's "r" and "t"), checked again (CopyTags)
     * and as they are stored: r a whole number of points, tag JSON or null.
     *
     * @return array{r: ?int, tag: ?string}
     */
    public static function copyOf(mixed $it): array
    {
        if (!is_array($it)) {
            return ['r' => null, 'tag' => null];
        }
        $c = $it['c'] ?? null;
        $n = $it['n'] ?? null;
        $r = is_int($it['r'] ?? null) && $it['r'] >= 0 && $it['r'] <= 1000000 ? $it['r'] : null;
        $tag = is_string($c) && is_int($n) && isset($it['t']) ? CopyTags::json(Economy::shared(), $c, $n, $it['t']) : null;
        return ['r' => $r, 'tag' => $tag];
    }

    /** What an item moves in a ledger: a wrapped box is the box and the stacks inside. @return array<string,int> */
    public static function countsOf(array $item): array
    {
        if (!is_array($item['box'] ?? null)) {
            return [(string) $item['c'] => (int) $item['n']];
        }
        $out = [self::BOX => 1];
        foreach ($item['box'] as $it) {
            $out[(string) $it['c']] = ($out[(string) $it['c']] ?? 0) + (int) $it['n'];
        }
        ksort($out);
        return $out;
    }

    /** A parcel's ledger records: butler-<16 hex> (the visitor's) and butler-<16 hex>-in (the owner's take). */
    public static function isParcel(string $id): bool
    {
        return preg_match('/^butler-[0-9a-f]{16}(-in)?$/', $id) === 1;
    }

    /**
     * Applies one pending parcel record to a stored save (Ledger::catchUp): a
     * wrapped box leaves the visitor's gifts slice, or comes into the owner's,
     * as LedgerGift::apply does a give's box; anything else is a count.
     */
    public static function catchUp(\Minn\Db $db, array $entries, int $user, array $p): array
    {
        $id = (string) preg_replace('/-in$/', '', $p['trade']);
        $r = $db->row('SELECT owner_id, from_id, class_tsid, count, box, at_ms FROM ' . $db->table(self::TABLE) . ' WHERE id = ?', [$id]);
        $item = $r === null ? null : self::itemOf((string) $r['class_tsid'], (int) $r['count'], (string) ($r['box'] ?? ''));
        if ($item === null || !is_array($item['box'] ?? null)) {
            return LedgerMath::applyTrade($entries, $p['trade'], $p['gave'], $p['got']);
        }
        $from = (int) $r['from_id'];
        $names = (new Characters($db))->namesOf([$from]);
        return self::applyBox($entries, str_ends_with($p['trade'], '-in') ? 'got' : 'gave', $p['trade'], $item['box'], $from, (int) $r['owner_id'], (int) $r['at_ms'], $names[$from] ?? 'Someone');
    }

    /** The box side of catchUp, without the database (tests/g332-butler-box.test.js). */
    public static function applyBox(array $entries, string $side, string $trade, array $inside, int $from, int $to, int $at, string $fromName): array
    {
        $items = [['c' => self::BOX, 'n' => 1]];
        foreach ($inside as $it) {
            $items[] = (array) $it;
        }
        return LedgerGift::apply($entries, $side, ['op' => $trade, 'from' => $from, 'to' => $to, 'items' => $items, 'box' => true, 'ref' => '', 'note' => null, 'at' => $at, 'fromName' => $fromName]);
    }

    // —— Helpers ——

    /** takeMessage: utils.filter_chat, the first 431 characters; null when it is not text. */
    public static function cleanText(mixed $text): ?string
    {
        if (!is_string($text)) {
            return null;
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', WordFilter::untag($text)));
        return WordFilter::text(mb_substr($text, 0, self::MESSAGE_MAX)); // the remake's own word filter (the server's homes_help.go filters it too)
    }

    /** homes_butler.go newParcel: butler- and 16 hex. */
    public static function opId(mixed $op): bool
    {
        return is_string($op) && preg_match('/^butler-[0-9a-f]{16}$/', $op) === 1;
    }

    private static function move(\Minn\Db $db, int $user, array $state, string $class, int $by, int $now): void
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

    /** Goods as the realtime server writes them (LedgerMath::goods reads them back). */
    private static function goodsJson(array $goods): string
    {
        $items = [];
        foreach ($goods['items'] as $c => $n) {
            $items[] = ['c' => (string) $c, 'n' => (int) $n];
        }
        return (string) json_encode(['items' => $items, 'currants' => (int) $goods['currants']], JSON_UNESCAPED_SLASHES);
    }
}
