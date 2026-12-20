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
 * Giving things to another player (register G332): the pack's Give verb
 * (GameServerJS items/include/takeable.js takeable_give 248-292), a written
 * Note given with its writing (items/note.js), and a wrapped Gift Box given
 * whole (items/bag_gift_box.js wrap 254-297, bag_gift_box_wrapped.js unwrap
 * 419-484). The realtime server (groddle-afternoon-server gifts.go) only asks
 * for two players on the same street; it never takes a client's word for
 * who is there. Anything of value moves through the ledger (Ledger, G335):
 *
 *   POST groddle/v1/ledger/gift  (the realtime server, signed: ServiceCall)
 *        {"op":"gift-<16 hex>","from":7,"to":9,"gave":Goods,"box":false,"ref":"…","note":{"title","body","author"?,"remake"?}|null,"bag":{"key":"b2"}|null}
 *        200 {"status":"settled","level":4,"note"?:{"title","body","author":{"id","name"}|null,"remake"?}} | 409 {"status":"refused","why":"blocked|blocking|type|short|bad","text":"…"}
 *
 *   A note's "author" is the writer the giver's game names (0 or none: the
 *   giver); who wrote it the site finds itself (notes2, NoteTrail: the giver,
 *   unless the named writer's very words reached them), keeps it with the gift
 *   (note_author) and answers it with the writer's name, so a note Ada wrote
 *   reads "Ada" in the hands of whoever Bo gives it to, as Glitch's note kept
 *   its last_editor (items/note.js 228-260).
 *
 *   A give is a settled trade (groddle_trades: a the giver, who gave the
 *   goods; b the receiver, who gave nothing), made by Ledger::settle, so the
 *   ledger's own bookkeeping carries it: both ledgers move at once or
 *   neither does, the op is recorded once (asking again answers as
 *   recorded), and each save applies it through the trade slice's applied
 *   list. What a give carries besides counts (a note's writing, whether it
 *   was a wrapped box) waits in groddle_gifts for whoever has not applied it.
 *   level: the receiver's level as their save has it, for the giver's
 *   kindly_randomness (takeable.js 283-289).
 *
 *   #1586 (Austin 2026-12-19): a bag given whole with what it holds, as Glitch's Give moved the bag's
 *   own itemstack (takeable.js 276 targetPC.addItemStack(this)), refused when anything inside can't
 *   go (takeable_give_conditions 225-233: soulbound; ours: anything the ledger does not carry).
 *   "bag" names the giver's pack key for it; gave.items is the bag, then each slot it held (a class
 *   may fill two). The ledger moves the bag and every class inside at once, or refuses it all.
 *
 *   GET  groddle/v1/gifts       the signed-in player's gifts, either way, that their save has not applied
 *        {"gifts":[{"op","side":"gave"|"got","with":{"id","name"},"items":[{"c","n","r"?}],"box":bool,"bag"?:true,"bagKey"?,"ref"?,"note"|null,"at"}]}
 *
 *   A load applies a pending give to the stored save as the game does
 *   (Ledger::catchUp calls catchUp here): a stack in or out of the pack, a
 *   note with its writing in or out of the carried notes, a wrapped box in
 *   or out of the gifts slice, a bag in or out of the bags slice's arrangement with its slots (#1586).
 *
 * Words: takeable.js 259, 263; inc_trading.js:456 for a giver whose ledger
 * lacks the goods.
 */
final readonly class LedgerGift
{
    public const TABLE = 'groddle_gifts';

    public const ROUTE = '/groddle/v1/ledger/gift';

    /** features/gifts-feature.js keeps wrapped boxes in this slice; street-furniture keeps carried notes. */
    public const SLICE = 'gifts';
    public const NOTES_SLICE = 'street-furniture';
    public const WRAPPED = 'bag_gift_box_wrapped';
    public const BOX = 'bag_gift_box';
    public const NOTE = 'note';

    /** bag_gift_box.js onCreate 687: capacity 3. */
    public const BOX_SLOTS = 3;

    /** note.js:246-247. */
    public const NOTE_TITLE = 150;
    public const NOTE_BODY = 1000;

    /** Wrapped boxes the gifts slice keeps (js/gifts.js BOX_KEEP, where a wrap past it is refused). */
    public const BOX_KEEP = 400;

    public const TEXT_BLOCKED_BY = 'You are blocked by that player and cannot give them anything.';
    public const TEXT_BLOCKING = 'You are blocking that player and cannot give them anything.';
    public const TEXT_SHORT = "You don't have enough of that item.";
    public const TEXT_TYPE = "That can't be given to another player.";
    public const TEXT_BAG = "Something in this bag can't be given. Take it out first.";

    /** Red-team 12-19: a class with points whose new copy holds none (js/tools.js newPoints: firefly_jar and emotional_bear contents, empty 0); any other, its points. */
    private const NEW_EMPTY = ['firefly_jar' => 0, 'emotional_bear' => 0];

    /** #1586: the bags slice (features/bags-feature.js), the pack's slots (js/pack-slots.js PACK_CAPACITY) and a given bag's most slots. */
    public const BAGS_SLICE = 'bags';
    public const PACK_SLOTS = 16;
    public const BAG_SLOTS = 16;

    /** #1586: the bags a pack slot holds (js/pack-slots.js BAG_DEFS, gifts.go giftPackBagRe). */
    public const PACK_BAG = '/^bag_(generic|bigger)(_(blue|gray|green|pink))?$|^bag_toolbox_(red|green|chrome)$|^bag_(spicerack|alchemistry_kit|cubimal_case|elemental_pouch)$/';

    /** #1586: never inside a given bag (gifts.go giftNoBagRe), nor a note (its writing goes only on its own). */
    public const NOT_IN_BAG = '/^(bag_|furniture_)|^npc_crafty_bot$|^note$/';

    public function __construct(private Seams $minn)
    {
    }

    // —— The realtime server ——

    #[Route(Method::Post, self::ROUTE, policy: new Policy(Access::Public))]
    public function give(Request $request): Response
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', self::ROUTE, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $body = json_decode($request->body, true);
        $gift = is_array($body) ? self::call($body) : null;
        if ($gift === null) {
            throw new RestError('groddle_ledger_invalid', 'Not a gift.', 400);
        }
        $out = Ledger::atomically($this->minn->db, fn () => $this->settle($gift, time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /**
     * A give as the realtime server sends it, checked: null when it is not one.
     *
     * @return array{op: string, from: int, to: int, items: list<array{c: string, n: int, r?: int}>, box: bool, ref: string, note: ?array{title: string, body: string}, bag?: string}|null
     */
    public static function call(array $body): ?array
    {
        $op = $body['op'] ?? null;
        $from = $body['from'] ?? null;
        $to = $body['to'] ?? null;
        $box = ($body['box'] ?? false) === true;
        $gave = $body['gave'] ?? null;
        // #1586: a bag with what it holds names the giver's pack key for it (js/pack-slots.js cleanKey; never the pack's own).
        $bag = null;
        if (($body['bag'] ?? null) !== null) {
            $key = is_array($body['bag']) ? ($body['bag']['key'] ?? null) : null;
            if (!is_string($key) || preg_match('/^[A-Za-z0-9_]{1,40}$/', $key) !== 1 || $key === 'pack' || $box) {
                return null;
            }
            $bag = $key;
        }
        if (!self::opId($op) || !is_int($from) || $from <= 0 || !is_int($to) || $to <= 0 || $from === $to || !is_array($gave) || !is_array($gave['items'] ?? null)) {
            return null;
        }
        if (LedgerMath::count($gave['currants'] ?? 0) !== 0) {
            return null;
        }
        $items = [];
        $seen = [];
        foreach ($gave['items'] as $it) {
            $c = is_array($it) ? ($it['c'] ?? null) : null;
            $n = is_array($it) ? ($it['n'] ?? null) : null;
            // A bag's slots may hold one class twice; a stack or a box never names one twice.
            if (!is_string($c) || preg_match('/^[a-z0-9_]{1,64}$/', $c) !== 1 || !is_int($n) || $n < 1 || $n > 9999 || (isset($seen[$c]) && $bag === null)) {
                return null;
            }
            $seen[$c] = true;
            $row = ['c' => $c, 'n' => $n];
            if (is_int($it['r'] ?? null) && $it['r'] >= 0 && $it['r'] <= 1000000) {
                $row['r'] = $it['r'];
            }
            // The giver's own copy's words, checked again (the realtime server checked them first).
            if (isset($it['t']) && ($t = CopyTags::json(Economy::shared(), $c, $n, $it['t'])) !== null) {
                $row['t'] = CopyTags::decode($t);
            }
            $items[] = $row;
        }
        if ($box) {
            // The box itself first, then one to three stacks (gifts.go).
            if (count($items) < 2 || count($items) > self::BOX_SLOTS + 1 || $items[0]['c'] !== self::BOX || $items[0]['n'] !== 1) {
                return null;
            }
        } elseif ($bag !== null) {
            // The bag itself first (one, no wear or words), then one to BAG_SLOTS slots, no bag or note among them.
            if (count($items) < 2 || count($items) > self::BAG_SLOTS + 1 || preg_match(self::PACK_BAG, $items[0]['c']) !== 1 || $items[0]['n'] !== 1 || isset($items[0]['r']) || isset($items[0]['t'])) {
                return null;
            }
            foreach (array_slice($items, 1) as $it) {
                if (preg_match(self::NOT_IN_BAG, $it['c']) === 1) {
                    return null;
                }
            }
        } elseif (count($items) !== 1) {
            return null;
        }
        $note = null;
        if (is_array($body['note'] ?? null)) {
            if ($box || $bag !== null || $items[0]['c'] !== self::NOTE || $items[0]['n'] !== 1) {
                return null;
            }
            $author = $body['note']['author'] ?? 0;
            // notes2: the writer the giver's game names (a claim, checked in settle) and the server's word on the remake's own words.
            $note = ['title' => self::text($body['note']['title'] ?? '', self::NOTE_TITLE, false), 'body' => self::text($body['note']['body'] ?? '', self::NOTE_BODY, true),
                'author' => is_int($author) && $author > 0 && $author !== $from ? $author : 0, 'remake' => ($body['note']['remake'] ?? false) === true];
        }
        $ref = $body['ref'] ?? '';
        $ref = is_string($ref) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $ref) === 1 ? $ref : '';
        return ['op' => $op, 'from' => $from, 'to' => $to, 'items' => $items, 'box' => $box, 'ref' => $ref, 'note' => $note] + ($bag === null ? [] : ['bag' => $bag]);
    }

    /** @return array{status: string, why?: string, text?: string, level?: int} */
    private function settle(array $gift, int $now): array
    {
        $db = $this->minn->db;
        $gifts = $db->table(self::TABLE);
        $trades = $db->table(Ledger::TRADES);
        $level = fn (): int => self::level(Neighbours::state($db, $gift['to']));
        $answer = fn (): array => ['status' => 'settled', 'level' => $level()] + self::noteAnswer($db, $gift['op']) + self::itemsAnswer($db, $gift['op']);
        if ($db->value("SELECT 1 FROM {$gifts} WHERE id = ?", [$gift['op']]) !== null) {
            return $answer();
        }
        $held = $db->row("SELECT status FROM {$trades} WHERE trade_id = ? FOR UPDATE", [$gift['op']]);
        if ($held !== null) {
            return $held['status'] === 'settled' ? $answer() : ['status' => 'refused', 'why' => 'short', 'text' => self::TEXT_SHORT];
        }
        $ledger = Ledger::fromSeams($this->minn);
        $refuse = function (string $why, string $text) use ($ledger, $gift, $now): array {
            $ledger->log($gift['from'], 'refuse', ['gift' => $gift['op'], 'to' => $gift['to'], 'why' => $why], $now);
            return ['status' => 'refused', 'why' => $why, 'text' => $text];
        };
        $ignores = $db->table(Buddies::IGNORES);
        if ($db->value("SELECT 1 FROM {$ignores} WHERE user_id = ? AND ignored_id = ?", [$gift['to'], $gift['from']]) !== null) {
            return $refuse('blocked', self::TEXT_BLOCKED_BY);
        }
        if ($db->value("SELECT 1 FROM {$ignores} WHERE user_id = ? AND ignored_id = ?", [$gift['from'], $gift['to']]) !== null) {
            return $refuse('blocking', self::TEXT_BLOCKING);
        }
        foreach ($gift['items'] as $it) {
            if (!Economy::shared()->tradeable($it['c'])) {
                return ($gift['bag'] ?? null) !== null && $it !== $gift['items'][0] ? $refuse('type', self::TEXT_BAG) : $refuse('type', self::TEXT_TYPE);
            }
        }
        // Red-team 12-19: a give never raises a tool's points; the giver's stored save says what each tool has left (heldWear).
        $gift['items'] = self::heldWear(Neighbours::storedState($db, $gift['from']), $gift['items'], $gift['box'], $gift['ref']);
        // notes2: who wrote the note, from the site's own records (NoteTrail), before the give is recorded.
        $author = null;
        if ($gift['note'] !== null) {
            $claim = $gift['note'] + ['author' => 0, 'remake' => false];
            $reached = $claim['author'] > 0 && LedgerBoard::reachedBy($db, $gift['from'], $claim['author'], $claim['title'], $claim['body']);
            $author = GroundNotes::writer($gift['from'], $claim, $reached);
        }
        $goods = ['items' => $gift['items'], 'currants' => 0];
        $out = $ledger->settle($gift['op'], [$gift['from'], $gift['to']], [$goods, ['items' => [], 'currants' => 0]], $now, 'give');
        if ($out['status'] !== 'settled') {
            // #691: past today's limit, not yet in the ledger (Ledger::waitingFor).
            return $out['waiting'] ?? ['status' => 'refused', 'why' => 'short', 'text' => self::TEXT_SHORT];
        }
        // #1586: a bag's row keeps the giver's key for it on the bag itself (row() reads it back).
        $kept = $gift['items'];
        if (($gift['bag'] ?? null) !== null) {
            $kept[0]['bag'] = $gift['bag'];
        }
        $db->execute("INSERT INTO {$gifts} (id, from_id, to_id, goods, box, ref, note_title, note_body, note_author, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", [
            $gift['op'], $gift['from'], $gift['to'], (string) json_encode($kept, JSON_UNESCAPED_SLASHES), $gift['box'] ? 1 : 0, $gift['ref'],
            $gift['note']['title'] ?? null, $gift['note']['body'] ?? null, $author, gmdate('Y-m-d H:i:s', $now),
        ]);
        $ledger->log($gift['from'], 'gift', ['gift' => $gift['op'], 'to' => $gift['to'], 'box' => $gift['box'], 'note' => $gift['note'] !== null] + ($author === null ? [] : ['author' => $author]) + (($gift['bag'] ?? null) === null ? [] : ['bag' => true]), $now);
        return $answer();
    }

    /**
     * Red-team 12-19: a settled give's items as recorded, the wear heldWear allowed on each tool, for the
     * realtime server to hand both games (gifts.go siteWear) in place of the giver's claim.
     *
     * @return array{items?: list<array{c: string, n: int, r?: int}>}
     */
    private static function itemsAnswer(Db $db, string $op): array
    {
        $goods = json_decode((string) $db->value('SELECT goods FROM ' . $db->table(self::TABLE) . ' WHERE id = ?', [$op]), true);
        if (!is_array($goods)) {
            return [];
        }
        $items = [];
        foreach ($goods as $it) {
            if (!is_array($it) || !is_string($it['c'] ?? null)) {
                return [];
            }
            $items[] = ['c' => $it['c'], 'n' => LedgerMath::count($it['n'] ?? 0)] + (is_int($it['r'] ?? null) ? ['r' => $it['r']] : []);
        }
        return ['items' => $items];
    }

    /**
     * PURE (red-team 12-19): a give never raises a tool's points. The ledger keeps counts only and "r"
     * (points left) is the giver's game's word, so a nearly broken tool given as full (or with no "r",
     * which the receiver's game reads as new: js/tools.js clampPoints) arrived repaired. Each tool given
     * takes the LOWER of its claim and a distinct copy the giver's stored save holds (systems.tools.condition
     * [class].copies, in pack order, an older save's one `remaining` the first copy's, a copy it names no
     * value for new: js/tools.js ensureToolCondition). Claims are matched highest first against the smallest
     * stored copy >= the claim (or, when none is high enough, clamped to the largest remaining stored copy),
     * so carrying a worn copy alongside a repaired/fresh copy never crushes the repaired copy down to the worn
     * one's points, while no give can manufacture points beyond the copies held. A wrapped box's tools are
     * the stored box's (the gifts slice, by its ref) when the save has it. Copies the save never saw (they
     * arrived after the last write) keep their claim, at most the class's points. A class with no points
     * (Economy::points) is left as it is.
     *
     * @param list<array{c: string, n: int, r?: int}> $items
     * @return list<array{c: string, n: int, r?: int}>
     */
    public static function heldWear(?object $state, array $items, bool $box = false, string $ref = ''): array
    {
        $eco = Economy::shared();
        $by = [];
        foreach ($items as $i => $it) {
            if ($eco->points($it['c']) > 0) {
                $by[$it['c']][] = $i;
            }
        }
        if ($by === [] || !$state instanceof \stdClass) {
            return $items;
        }
        $wrapped = null;
        if ($box && $ref !== '') {
            $boxes = $state->systems->features->{self::SLICE}->boxes ?? null;
            foreach (is_array($boxes) ? $boxes : [] as $b) {
                if (is_object($b) && ($b->id ?? null) === $ref && is_array($b->items ?? null)) {
                    $wrapped = $b->items;
                }
            }
        }
        foreach ($by as $c => $at) {
            $cap = $eco->points($c);
            $new = self::NEW_EMPTY[$c] ?? $cap;
            $pool = [];
            if ($wrapped !== null) {
                foreach ($wrapped as $w) {
                    $w = (array) $w;
                    if (($w['c'] ?? null) === $c) {
                        for ($k = 0; $k < min(9999, LedgerMath::count($w['n'] ?? 0)); $k++) {
                            $pool[] = is_numeric($w['r'] ?? null) ? max(0, min($cap, (int) $w['r'])) : $new;
                        }
                    }
                }
            } else {
                $row = $state->systems->tools->condition->{$c} ?? null;
                $copies = [];
                if (is_object($row) && is_array($row->copies ?? null)) {
                    $copies = array_values($row->copies);
                } elseif (is_object($row) && is_numeric($row->remaining ?? null)) {
                    $copies = [($row->broken ?? false) === true ? 0 : $row->remaining];
                }
                $held = min(9999, LedgerMath::count($state->inventory->{$c} ?? 0));
                for ($k = 0; $k < $held; $k++) {
                    $pool[] = is_numeric($copies[$k] ?? null) ? max(0, min($cap, (int) $copies[$k])) : $new;
                }
            }
            sort($pool);
            $totalGiven = 0;
            foreach ($at as $i) {
                $totalGiven += LedgerMath::count($items[$i]['n'] ?? 0);
            }
            // Copies the stored save never saw (acquired after the last write) may hold up to $cap.
            $unseen = max(0, $totalGiven - count($pool));
            $claim = static fn (int $i): int => max(0, min($cap, is_int($items[$i]['r'] ?? null) ? $items[$i]['r'] : $new));
            usort($at, static fn (int $a, int $b): int => $claim($b) <=> $claim($a) ?: $a <=> $b);
            foreach ($at as $i) {
                $n = LedgerMath::count($items[$i]['n'] ?? 0);
                if ($n < 1) {
                    continue;
                }
                $want = $claim($i);
                $idx = count($pool);
                foreach ($pool as $j => $v) {
                    if ($v >= $want) {
                        $idx = $j;
                        break;
                    }
                }
                $avail = count($pool) - $idx;
                if ($avail + $unseen >= $n) {
                    $takeReal = min($n, $avail);
                    if ($takeReal > 0) {
                        array_splice($pool, $idx, $takeReal);
                    }
                    $unseen -= ($n - $takeReal);
                    $r = $want;
                } else {
                    $needReal = $n - $unseen;
                    $unseen = 0;
                    $picked = array_splice($pool, -$needReal);
                    $r = min($want, $picked[0]);
                }
                if (isset($items[$i]['r']) || $r !== $new) {
                    $items[$i]['r'] = $r;
                }
            }
        }
        return $items;
    }

    /** notes2: a settled give's note as both games get it, its writer named ([] when it gave no note). */
    private static function noteAnswer(Db $db, string $op): array
    {
        $r = $db->row('SELECT from_id, note_title, note_body, note_author FROM ' . $db->table(self::TABLE) . ' WHERE id = ?', [$op]);
        if ($r === null || ($r['note_title'] === null && $r['note_body'] === null)) {
            return [];
        }
        $author = self::noteAuthor($r);
        $names = $author > 0 ? (new Characters($db))->namesOf([$author]) : [];
        return ['note' => self::noteOut($r, $names)];
    }

    /** The writer a gift row names: note_author (0: nobody), or the giver on a gift from before it was kept. */
    public static function noteAuthor(array $r): int
    {
        return $r['note_author'] === null ? (int) $r['from_id'] : (int) $r['note_author'];
    }

    /**
     * PURE: a gift row's note as it goes out, its writer with their name (GroundNotes::out's shape).
     *
     * @param array<int, string> $names
     * @return array{title: string, body: string, author: ?array{id: int, name: string}}
     */
    public static function noteOut(array $r, array $names): array
    {
        $author = self::noteAuthor($r);
        return ['title' => (string) $r['note_title'], 'body' => (string) $r['note_body'], 'author' => $author > 0 ? ['id' => $author, 'name' => $names[$author] ?? 'Someone'] : null];
    }

    // —— The player ——

    /** The signed-in player's gifts (given or got) their save has not applied, oldest first. */
    #[Route(Method::Get, '/groddle/v1/gifts', policy: new Policy(Access::SignedIn))]
    public function mine(Request $request): Response
    {
        $db = $this->minn->db;
        $me = $this->minn->reader->userId;
        $since = gmdate('Y-m-d H:i:s', time() - Ledger::PENDING_FOR);
        $rows = $db->rows('SELECT g.id, g.from_id, g.to_id, g.goods, g.box, g.ref, g.note_title, g.note_body, g.note_author, g.created_at FROM ' . $db->table(self::TABLE) . ' g JOIN ' . $db->table(Ledger::TRADES) . " t ON t.trade_id = g.id
            WHERE t.status = 'settled' AND g.created_at >= ? AND ((t.a_id = ? AND t.a_applied_at IS NULL) OR (t.b_id = ? AND t.b_applied_at IS NULL))
            ORDER BY g.created_at, g.id LIMIT 40", [$since, $me, $me]);
        $other = array_map(static fn (array $r): int => (int) $r['from_id'] === $me ? (int) $r['to_id'] : (int) $r['from_id'], $rows);
        $writers = array_map(static fn (array $r): int => $r['note_title'] === null && $r['note_body'] === null ? 0 : self::noteAuthor($r), $rows);
        $names = (new Characters($db))->namesOf(array_values(array_unique(array_filter([...$other, ...$writers]))));
        $out = [];
        foreach ($rows as $i => $r) {
            $g = self::row($r, $names);
            $with = $other[$i];
            $entry = ['op' => $g['op'], 'side' => $g['from'] === $me ? 'gave' : 'got', 'with' => ['id' => $with, 'name' => $names[$with] ?? 'Someone'], 'items' => $g['items'], 'box' => $g['box'], 'note' => $g['note'], 'at' => $g['at']];
            if ($entry['side'] === 'gave' && $g['ref'] !== '') {
                $entry['ref'] = $g['ref'];
            }
            if ($g['bag'] !== null) {
                // #1586: a bag and its slots; the giver's own key for it, to the giver only.
                $entry['bag'] = true;
                if ($entry['side'] === 'gave') {
                    $entry['bagKey'] = $g['bag'];
                }
            }
            $out[] = $entry;
        }
        return Response::json(['gifts' => $out]);
    }

    // —— A load (Ledger::catchUp) ——

    /** A give's ledger record (gifts.go gift-). */
    public static function isGift(string $id): bool
    {
        return self::opId($id);
    }

    /**
     * Applies one pending give to a stored save (Ledger::catchUp): $p is the
     * pending trade (trade, gave, got as counts), the gift row says the rest.
     */
    public static function catchUp(Db $db, array $entries, int $user, array $p): array
    {
        $r = $db->row('SELECT id, from_id, to_id, goods, box, ref, note_title, note_body, note_author, created_at FROM ' . $db->table(self::TABLE) . ' WHERE id = ?', [$p['trade']]);
        if ($r === null) {
            return LedgerMath::applyTrade($entries, $p['trade'], $p['gave'], $p['got']);
        }
        $names = (new Characters($db))->namesOf(array_values(array_unique(array_filter([(int) $r['from_id'], self::noteAuthor($r)]))));
        $g = self::row($r, $names);
        $g['fromName'] = $names[$g['from']] ?? 'Someone';
        return self::apply($entries, $g['from'] === $user ? 'gave' : 'got', $g);
    }

    /**
     * The game's own apply (js/gifts.js applyGiftToGame), on a stored save:
     * a plain stack moves through LedgerMath::applyTrade; a note keeps its
     * writing (the street-furniture slice's carried notes); a wrapped box is
     * a box in the gifts slice and one bag_gift_box_wrapped in the pack.
     *
     * #1586: a bag ($g['bag'], the giver's key for it) moves its counts through LedgerMath::applyTrade and
     * the bags slice's arrangement with them: the giver's bag row (that key) goes, its slot left empty; the
     * receiver's bag comes in as a new row holding the same slots, in the first empty pack slot.
     *
     * @param array{op: string, from: int, to: int, items: list<array>, box: bool, ref: string, note: ?array, at: int, fromName?: string, bag?: ?string} $g
     */
    public static function apply(array $entries, string $side, array $g): array
    {
        $counts = ['items' => [], 'currants' => 0];
        foreach ($g['items'] as $it) {
            $counts['items'][$it['c']] = ($counts['items'][$it['c']] ?? 0) + $it['n'];
        }
        $none = ['items' => [], 'currants' => 0];
        $raw = $entries['playerState'] ?? null;
        $state = is_string($raw) && $raw !== '' ? json_decode($raw, false) : null;
        if (!$state instanceof \stdClass || in_array($g['op'], LedgerMath::applied($entries), true)) {
            return $entries;
        }
        if (($g['bag'] ?? null) !== null && !$g['box'] && $g['note'] === null) {
            return self::applyBag($entries, $side, $g, $counts, $state);
        }
        if (!$g['box'] && $g['note'] === null) {
            if ($side === 'gave') {
                return LedgerMath::applyTrade($entries, $g['op'], $counts, $none);
            }
            $it = $g['items'][0] ?? null;
            $had = is_array($it) ? LedgerMath::count($state->inventory->{$it['c']} ?? 0) : 0;
            $entries = LedgerMath::applyTrade($entries, $g['op'], $none, $counts);
            // A tool that came keeps the giver's wear, and one copy its own words (as the game's apply).
            if (is_array($it) && is_int($it['r'] ?? null)) {
                $entries = LedgerDrop::withToolPoints($entries, $it['c'], $it['r'], $had, $it['n'], $it['n'] === 1 ? ($it['t'] ?? null) : null);
            }
            return $entries;
        }
        foreach (['inventory', 'systems'] as $k) {
            if (!($state->{$k} ?? null) instanceof \stdClass) {
                $state->{$k} = new \stdClass();
            }
        }
        if (!($state->systems->features ?? null) instanceof \stdClass) {
            $state->systems->features = new \stdClass();
        }
        $features = $state->systems->features;
        $inv = $state->inventory;
        $put = static function (string $c, int $n) use ($inv): void {
            $inv->{$c} = max(0, LedgerMath::count($inv->{$c} ?? 0) + $n);
        };
        if ($g['box']) {
            if (!($features->{self::SLICE} ?? null) instanceof \stdClass) {
                $features->{self::SLICE} = new \stdClass();
            }
            $slice = $features->{self::SLICE};
            $boxes = is_array($slice->boxes ?? null) ? $slice->boxes : [];
            $inside = array_slice($g['items'], 1);
            if ($side === 'gave') {
                $at = null;
                foreach ($boxes as $i => $b) {
                    if (is_object($b) && ($b->id ?? null) === $g['ref'] && $g['ref'] !== '') {
                        $at = $i;
                    }
                }
                if ($at === null) {
                    foreach ($boxes as $i => $b) {
                        if ($at === null && is_object($b) && self::sameItems($b->items ?? [], $inside)) {
                            $at = $i;
                        }
                    }
                }
                if ($at !== null) {
                    array_splice($boxes, $at, 1);
                    $put(self::WRAPPED, -1);
                }
            } else {
                $boxes[] = (object) ['id' => $g['op'], 'items' => array_map(static fn (array $it): object => (object) $it, $inside), 'from' => (object) ['id' => $g['from'], 'name' => $g['fromName'] ?? 'Someone'], 'at' => $g['at']];
                $boxes = array_slice($boxes, -self::BOX_KEEP);
                $put(self::WRAPPED, 1);
            }
            $slice->boxes = array_values($boxes);
        } else {
            if (!($features->{self::NOTES_SLICE} ?? null) instanceof \stdClass) {
                $features->{self::NOTES_SLICE} = new \stdClass();
            }
            $slice = $features->{self::NOTES_SLICE};
            $carried = is_array($slice->carried ?? null) ? $slice->carried : [];
            $next = max(1, (int) ($slice->nextNoteId ?? 0), count($carried) + 1);
            $note = $g['note'];
            if ($side === 'gave') {
                $at = null;
                foreach ($carried as $i => $n) {
                    if (is_object($n) && (string) ($n->title ?? '') === $note['title'] && (string) ($n->body ?? '') === $note['body']) {
                        $at = $i;
                    }
                }
                if ($at !== null) {
                    array_splice($carried, $at, 1);
                }
                $put(self::NOTE, -1);
            } else {
                // notes2: the writer the site found (the receiver's own note back is theirs; nobody's has none).
                $author = array_key_exists('author', $note) ? (int) ($note['author']['id'] ?? 0) : $g['from'];
                $row = ['id' => 'n' . $next, 'title' => $note['title'], 'body' => $note['body']];
                if ($author > 0) {
                    $row['lastEditor'] = $author === $g['to'] ? 'player' : 'player:' . $author;
                    if ($author !== $g['to'] && is_string($note['author']['name'] ?? null)) {
                        $row['authorName'] = $note['author']['name'];
                    }
                }
                $carried[] = (object) ($row + ['lastEdited' => intdiv($g['at'], 1000), 'history' => []]);
                $slice->nextNoteId = $next + 1;
                $put(self::NOTE, 1);
            }
            $slice->carried = array_values($carried);
        }
        $entries['playerState'] = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        // Remembered as applied in the trade slice (the counts already moved above).
        return LedgerMath::applyTrade($entries, $g['op'], $none, $none);
    }

    /** #1586: a bag given whole, on a stored save (apply). */
    private static function applyBag(array $entries, string $side, array $g, array $counts, \stdClass $state): array
    {
        $none = ['items' => [], 'currants' => 0];
        $bagCls = (string) ($g['items'][0]['c'] ?? '');
        $slots = array_slice($g['items'], 1);
        if ($side === 'gave') {
            $entries = LedgerMath::applyTrade($entries, $g['op'], $counts, $none);
        } else {
            $had = [];
            foreach ($slots as $it) {
                $had[$it['c']] ??= LedgerMath::count($state->inventory->{$it['c']} ?? 0);
            }
            $entries = LedgerMath::applyTrade($entries, $g['op'], $none, $counts);
            // The tools that came keep the giver's wear, slot by slot (as a single give's do).
            foreach ($slots as $it) {
                if (is_int($it['r'] ?? null)) {
                    $entries = LedgerDrop::withToolPoints($entries, $it['c'], $it['r'], $had[$it['c']], $it['n'], $it['n'] === 1 ? ($it['t'] ?? null) : null);
                }
                $had[$it['c']] += $it['n'];
            }
        }
        $raw = $entries['playerState'] ?? null;
        $after = is_string($raw) && $raw !== '' ? json_decode($raw, false) : null;
        $prefs = $after instanceof \stdClass ? ($after->systems->features->{self::BAGS_SLICE}->prefs ?? null) : null;
        // A save with no arrangement yet: the counts alone (the game lays them out on load).
        if (!$prefs instanceof \stdClass || !is_array($prefs->bags ?? null) || !($prefs->place ?? null) instanceof \stdClass || !is_array($prefs->place->pack ?? null)) {
            return $entries;
        }
        if (!($prefs->n ?? null) instanceof \stdClass) {
            $prefs->n = new \stdClass();
        }
        if (!is_array($prefs->n->pack ?? null)) {
            $prefs->n->pack = [];
        }
        $prefs->bags = self::bagRows($prefs->bags, $side, (string) $g['bag'], $bagCls, $prefs, $slots);
        $entries['playerState'] = json_encode($after, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $entries;
    }

    /**
     * #1586: the bags slice's rows once a bag has gone (the giver's: its key, of its class, its slot
     * left empty as js/pack-slots.js takeBag leaves it) or come (a new key, the slots it held, the first
     * empty pack slot, as giveBag; none free: the game places it on load). $prefs place and n change in place.
     *
     * @param list<array{c: string, n: int}> $slots
     */
    private static function bagRows(array $rows, string $side, string $key, string $cls, \stdClass $prefs, array $slots): array
    {
        $rows = array_values(array_filter($rows, static fn ($r): bool => is_object($r)));
        if ($side === 'gave') {
            $at = null;
            foreach ($rows as $i => $r) {
                if (($r->key ?? null) === $key && ($r->cls ?? null) === $cls) {
                    $at = $i;
                }
            }
            if ($at === null) {
                return $rows;
            }
            array_splice($rows, $at, 1);
            unset($prefs->place->{$key}, $prefs->n->{$key});
            $slot = array_search('@' . $key, $prefs->place->pack, true);
            if ($slot !== false) {
                $prefs->place->pack[$slot] = '';
                $n = $prefs->n->pack;
                $n[$slot] = 0;
                $prefs->n->pack = $n;
            }
            return $rows;
        }
        $used = array_flip(array_map(static fn ($r): string => (string) ($r->key ?? ''), $rows));
        $k = 1;
        while (isset($used['b' . $k])) {
            $k++;
        }
        $new = 'b' . $k;
        $rows[] = (object) ['key' => $new, 'cls' => $cls];
        $prefs->place->{$new} = array_map(static fn (array $it): string => $it['c'], $slots);
        $prefs->n->{$new} = array_map(static fn (array $it): int => $it['n'], $slots);
        $pack = array_values($prefs->place->pack);
        $counts = array_values(is_array($prefs->n->pack) ? $prefs->n->pack : []);
        $slot = null;
        foreach ($pack as $i => $entry) {
            if ($slot === null && $i < self::PACK_SLOTS && ($entry === '' || $entry === null)) {
                $slot = $i;
            }
        }
        if ($slot === null && count($pack) < self::PACK_SLOTS) {
            $slot = count($pack);
        }
        if ($slot !== null) {
            $pack[$slot] = '@' . $new;
            while (count($counts) < count($pack)) {
                $counts[] = 0;
            }
            $counts[$slot] = 0;
        }
        $prefs->place->pack = $pack;
        $prefs->n->pack = $counts;
        return $rows;
    }

    // —— Helpers ——

    /**
     * A gift row as the apply and the list read it; a note with its writer named (noteOut).
     *
     * @param array<int, string> $names
     */
    private static function row(array $r, array $names = []): array
    {
        $items = [];
        $goods = json_decode((string) $r['goods'], true) ?: [];
        // #1586: a bag given whole keeps the giver's key for it on the bag (settle).
        $bag = is_array($goods[0] ?? null) && is_string($goods[0]['bag'] ?? null) ? $goods[0]['bag'] : null;
        foreach ($goods as $it) {
            if (is_array($it) && is_string($it['c'] ?? null) && LedgerMath::count($it['n'] ?? 0) > 0) {
                $row = ['c' => $it['c'], 'n' => LedgerMath::count($it['n'])];
                if (is_int($it['r'] ?? null)) {
                    $row['r'] = $it['r'];
                }
                if ((is_string($it['t'] ?? null) || is_array($it['t'] ?? null)) && $row['n'] === 1) {
                    $row['t'] = $it['t'];
                }
                $items[] = $row;
            }
        }
        $note = $r['note_title'] === null && $r['note_body'] === null ? null : self::noteOut($r + ['note_author' => null], $names);
        return [
            'op' => (string) $r['id'], 'from' => (int) $r['from_id'], 'to' => (int) $r['to_id'], 'items' => $items, 'box' => (int) $r['box'] === 1,
            'ref' => (string) $r['ref'], 'note' => $note, 'at' => (int) (strtotime((string) $r['created_at'] . ' UTC') * 1000), 'bag' => $bag,
        ];
    }

    private static function sameItems(mixed $a, array $b): bool
    {
        $key = static function (mixed $list): array {
            $out = [];
            foreach (is_array($list) ? $list : [] as $it) {
                $it = (array) $it;
                if (is_string($it['c'] ?? null)) {
                    $out[$it['c']] = ($out[$it['c']] ?? 0) + LedgerMath::count($it['n'] ?? 0);
                }
            }
            ksort($out);
            return $out;
        };
        return $key($a) === $key($b);
    }

    /** The level a save says (Profiles' rule: 1 to 999), 0 with no save. */
    public static function level(?object $state): int
    {
        $level = $state?->player?->level ?? null;
        if (is_int($level) || (is_numeric($level) && (int) $level == $level)) {
            return max(1, min(999, (int) $level));
        }
        return 0;
    }

    /** gifts.go cleanNoteText: no tags or control characters, a body keeps its lines, at most $max characters. */
    public static function text(mixed $s, int $max, bool $lines): string
    {
        if (!is_string($s)) {
            return '';
        }
        $s = (string) mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        $s = str_replace(["\r\n", "\r", "\t"], [' ', ' ', ' '], $s);
        if (!$lines) {
            $s = str_replace("\n", ' ', $s);
        }
        $s = (string) preg_replace('/[<>\x{0}-\x{8}\x{b}-\x{1f}\x{7f}]/u', '', $s);
        return WordFilter::text(trim(mb_substr(trim($s), 0, $max))); // the remake's own word filter (a gift note, a letter)
    }

    /** gifts.go: gift- and 16 hex. */
    public static function opId(mixed $op): bool
    {
        return is_string($op) && preg_match('/^gift-[0-9a-f]{16}$/', $op) === 1;
    }
}
