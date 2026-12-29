<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Extension\Seams;

/**
 * The authoritative ledger of each multiplayer character: currants and the
 * tradeable classes it holds (tables groddle_ledger, groddle_ledger_items),
 * the trades settled between two ledgers (groddle_trades) and a log of what
 * the site decided (groddle_ledger_log). G335; the design and its reasons
 * are glitch-audit research/coverage/g335-economy.md, the arithmetic is
 * LedgerMath.
 *
 * - A save write (MultiplayerSave) is compared with the ledger: losses
 *   stand, gains stand while the character's earning budget lasts (a token
 *   bucket in currants of value: groddle_ledger_rate for each minute the
 *   character is connected to the realtime server, up to
 *   groddle_ledger_capacity, site options; slice 4, Austin 2026-10-28: the
 *   realtime server reports connected time through its credits,
 *   LedgerCredits, and the wall clock refills nothing), and the rest is
 *   taken back out of the stored save and logged.
 * - A trade the realtime server finished settles here (LedgerService):
 *   both ledgers move at once, or neither does when a giver's ledger does
 *   not hold what it gives.
 * - A character with a save from before the ledger is seeded from it once
 *   (with a full budget); a new character starts at zero with NEW_BUDGET,
 *   enough for the tutorial's first finds.
 * - The characters the site option groddle_ledger_start_empty names (a
 *   comma list of user ids; the live site's deploy sets "1,54", Austin
 *   2026-10-28: the developer's and the reviewer's characters, whose saves
 *   carry developer-kit goods) start at a new player's zero instead of
 *   from their saves: seeded "zeroing" with an empty ledger, or put back to
 *   zero once if their ledger had already been seeded from the save
 *   ("migrated", as the live database copied from groddle.localhost has
 *   it). Their next save write is checked with no budget at all, so every
 *   currant and tradeable thing the save shows beyond what exact credits,
 *   receipts and transforms explain is taken back out of it; then the
 *   ledger reads "zeroed" and the budget is a new player's NEW_BUDGET (plus
 *   any connected time since). What is not in the ledger (levels, iMG,
 *   skills, quests, things that cannot be traded) stays as the save has it.
 *   Unset (groddle.localhost), nobody starts empty.
 * - Slice 2 explains gains so the rate can be small: transforms the
 *   write's own losses cover, exact credits for what the save says it did
 *   (quests, badges, level-ups, imagination cards; groddle_ledger_credited
 *   keeps each to once per character, and what a character had done before
 *   its first checked write is marked without paying), and a daily count
 *   for classes only drop tables grant (LedgerMath).
 *
 * Every method runs inside the caller's Db::transaction and locks the
 * ledger rows it reads (FOR UPDATE), so a save write and a settlement for
 * the same character never interleave.
 */
final readonly class Ledger
{
    public const TABLE = 'groddle_ledger';
    public const ITEMS = 'groddle_ledger_items';
    public const TRADES = 'groddle_trades';
    public const LOG = 'groddle_ledger_log';
    public const CREDITED = 'groddle_ledger_credited';

    /**
     * Defaults for the site options: value a minute, and the most the budget
     * holds. Slice 2 explains crafting, Cubimal boxes, artifacts, quests,
     * badges, level-ups and card items; slice 3 credits what the realtime
     * server decides (quoins, race wins, shared rocks, trees and nodes,
     * LedgerCredits), so the rate covers only what is still unexplained
     * (drops, skill bonuses, animals, gardens, private trees): two honest
     * players with quoins, mining, harvesting and a race paid 0.6 to 38.7 a
     * minute (g335-economy.md section 7). 60 (G742, ours; it was 100) keeps
     * a margin of half again over the worst, now that losses no longer
     * refill the budget (LedgerMath::reconcile), and CAPACITY holds about
     * 14 hours of it for a long session. The site options
     * groddle_ledger_rate and groddle_ledger_capacity, when set, still win
     * (fromSeams); the deploy sets neither.
     */
    public const RATE = 60.0;
    public const CAPACITY = 50000.0;

    /** How far back reapply looks for a copy that does not say when it was saved (seconds). Nothing is ever taken for applied by its age (pending). */
    public const PENDING_FOR = 86400;

    /** One clamp log row per character per this many seconds (repeats are counted on it). */
    public const CLAMP_LOG_EVERY = 60;

    /** A new character's budget to start with (the first harvests of the tutorial; slice 1's 5 minutes of 1,000). */
    public const NEW_BUDGET = 5000.0;

    /**
     * MariaDB errors that mean "run the transaction again": a deadlock (1213),
     * a lock wait timeout (1205) and, under innodb_snapshot_isolation, a row
     * another transaction changed after this one's snapshot (1020: both
     * players' saves stamping the same settled trade at once).
     */
    private const RETRY_CODES = [1020, 1205, 1213];

    /** The site option naming the characters that start at a new player's zero (see the class comment). */
    public const START_EMPTY_OPTION = 'groddle_ledger_start_empty';

    /**
     * @param list<int> $startEmpty characters whose ledger starts at a new player's zero
     */
    public function __construct(private Db $db, private Economy $economy, private float $rate, private float $capacity, private array $startEmpty = [])
    {
    }

    public static function fromSeams(Seams $minn): self
    {
        $num = static function (string $name, float $default) use ($minn): float {
            $v = $minn->site->option($name);
            return is_numeric($v) && (float) $v >= 0 ? (float) $v : $default;
        };
        return new self($minn->db, Economy::shared(), $num('groddle_ledger_rate', self::RATE), $num('groddle_ledger_capacity', self::CAPACITY), self::startEmptyIds($minn->site->option(self::START_EMPTY_OPTION)));
    }

    /**
     * The user ids an option value names ("1,54", spaces allowed), positive
     * whole numbers only.
     *
     * @return list<int>
     */
    public static function startEmptyIds(?string $value): array
    {
        $ids = [];
        foreach (preg_split('/[\s,]+/', trim((string) $value)) ?: [] as $part) {
            if (preg_match('/^[1-9][0-9]{0,18}$/', $part) === 1) {
                $ids[] = (int) $part;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * How a missing ledger row is seeded: "zeroing" for a character named to
     * start empty, else "migrated" from a stored save, else "new"; and the
     * budget it starts with.
     *
     * @return array{seeded: string, budget: float, fromSave: bool}
     */
    public static function seedFor(bool $startEmpty, bool $hasSave, float $capacity): array
    {
        if ($startEmpty) {
            return ['seeded' => 'zeroing', 'budget' => 0.0, 'fromSave' => false];
        }
        return $hasSave
            ? ['seeded' => 'migrated', 'budget' => $capacity, 'fromSave' => true]
            : ['seeded' => 'new', 'budget' => min($capacity, self::NEW_BUDGET), 'fromSave' => false];
    }

    /**
     * Runs work in one transaction, again (up to three times in all) when the
     * database says to restart it. Every ledger write goes through here.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function atomically(Db $db, callable $work): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return $db->transaction($work);
            } catch (\mysqli_sql_exception $e) {
                if ($try >= 3 || !in_array($e->getCode(), self::RETRY_CODES, true)) {
                    throw $e;
                }
                usleep(20000 * $try);
            }
        }
    }

    // —— Rows ——

    /**
     * The character's ledger row, locked, made when missing: seeded from the
     * stored save when there is one (a character from before the ledger),
     * else at zero.
     *
     * @return array{currants: int, items: array<string,int>, budget: float, budget_at: int, seeded: string}
     */
    public function lock(int $user, int $now): array
    {
        $t = $this->db->table(self::TABLE);
        $row = $this->db->row("SELECT currants, budget, budget_at, seeded FROM {$t} WHERE user_id = ? FOR UPDATE", [$user]);
        if ($row === null) {
            $stored = $this->db->value('SELECT data FROM ' . $this->db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [$user]);
            $entries = [];
            if (is_string($stored)) {
                $save = json_decode($stored, true);
                $entries = is_array($save['entries'] ?? null) ? $save['entries'] : [];
            }
            $how = self::seedFor(in_array($user, $this->startEmpty, true), $entries !== [], $this->capacity);
            $seed = $how['fromSave'] ? LedgerMath::holdings($entries, $this->economy) : ['items' => [], 'currants' => 0];
            $seeded = $how['seeded'];
            $this->db->execute("INSERT IGNORE INTO {$t} (user_id, currants, budget, budget_at, seeded, updated_at) VALUES (?, ?, ?, ?, ?, ?)", [$user, $seed['currants'], $how['budget'], $now, $seeded, gmdate('Y-m-d H:i:s', $now)]);
            $this->writeItems($user, [], $seed['items']);
            if ($seeded === 'migrated') {
                $this->log($user, 'seed', ['currants' => $seed['currants'], 'items' => (object) $seed['items']], $now);
            } elseif ($seeded === 'zeroing') {
                $had = $entries === [] ? ['items' => [], 'currants' => 0] : LedgerMath::holdings($entries, $this->economy);
                $this->log($user, 'seed', ['zeroed' => true, 'save had' => ['currants' => $had['currants'], 'items' => (object) $had['items']]], $now);
            }
            $row = $this->db->row("SELECT currants, budget, budget_at, seeded FROM {$t} WHERE user_id = ? FOR UPDATE", [$user]);
        } elseif ((string) $row['seeded'] === 'migrated' && in_array($user, $this->startEmpty, true)) {
            // Seeded from the save before the option named this character: back to a new player's zero, once.
            $was = $this->db->rows('SELECT class_tsid, count FROM ' . $this->db->table(self::ITEMS) . ' WHERE user_id = ?', [$user]);
            $items = [];
            foreach ($was as $r) {
                $items[(string) $r['class_tsid']] = (int) $r['count'];
            }
            $this->db->execute('DELETE FROM ' . $this->db->table(self::ITEMS) . ' WHERE user_id = ?', [$user]);
            $this->db->execute("UPDATE {$t} SET currants = 0, budget = 0, budget_at = ?, seeded = 'zeroing', updated_at = ? WHERE user_id = ?", [$now, gmdate('Y-m-d H:i:s', $now), $user]);
            $this->log($user, 'seed', ['zeroed' => true, 'ledger had' => ['currants' => (int) $row['currants'], 'items' => (object) $items]], $now);
            $row = $this->db->row("SELECT currants, budget, budget_at, seeded FROM {$t} WHERE user_id = ? FOR UPDATE", [$user]);
        }
        $items = [];
        foreach ($this->db->rows('SELECT class_tsid, count FROM ' . $this->db->table(self::ITEMS) . ' WHERE user_id = ?', [$user]) as $r) {
            $items[(string) $r['class_tsid']] = (int) $r['count'];
        }
        ksort($items);
        return ['currants' => (int) $row['currants'], 'items' => $items, 'budget' => (float) $row['budget'], 'budget_at' => (int) $row['budget_at'], 'seeded' => (string) $row['seeded']];
    }

    /** The ledger as the player may see it (no lock). */
    public function peek(int $user): ?array
    {
        $row = $this->db->row('SELECT currants, budget, budget_at, seeded FROM ' . $this->db->table(self::TABLE) . ' WHERE user_id = ?', [$user]);
        if ($row === null) {
            return null;
        }
        $items = [];
        foreach ($this->db->rows('SELECT class_tsid, count FROM ' . $this->db->table(self::ITEMS) . ' WHERE user_id = ? ORDER BY class_tsid', [$user]) as $r) {
            $items[(string) $r['class_tsid']] = (int) $r['count'];
        }
        return ['currants' => (int) $row['currants'], 'items' => (object) $items, 'budget' => $this->refilled((float) $row['budget'], (int) $row['budget_at'], time()), 'seeded' => (string) $row['seeded']];
    }

    private function store(int $user, array $before, array $after, float $budget, int $now): void
    {
        $this->db->execute('UPDATE ' . $this->db->table(self::TABLE) . ' SET currants = ?, budget = ?, budget_at = ?, updated_at = ? WHERE user_id = ?', [$after['currants'], $budget, $now, gmdate('Y-m-d H:i:s', $now), $user]);
        $this->writeItems($user, $before['items'], $after['items']);
    }

    private function writeItems(int $user, array $before, array $after): void
    {
        $t = $this->db->table(self::ITEMS);
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $c) {
            $n = (int) ($after[$c] ?? 0);
            if ($n === (int) ($before[$c] ?? 0)) {
                continue;
            }
            if ($n <= 0) {
                $this->db->execute("DELETE FROM {$t} WHERE user_id = ? AND class_tsid = ?", [$user, (string) $c]);
            } else {
                $this->db->execute("INSERT INTO {$t} (user_id, class_tsid, count) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE count = VALUES(count)", [$user, (string) $c, $n]);
            }
        }
    }

    /**
     * The budget as it stands: it refills only from connected time
     * (addOnline, from the realtime server's credits), never on the wall
     * clock (g335-economy.md question 1, Austin 2026-10-28), so time away
     * earns nothing. $at and $now are kept for the callers' sake.
     */
    private function refilled(float $budget, int $at, int $now): float
    {
        return min($this->capacity, max(0.0, $budget));
    }

    /** What $seconds connected to the realtime server put into a budget at $rate a minute (never above $capacity). */
    public static function onlineRefill(float $budget, int $seconds, float $rate, float $capacity): float
    {
        return min($capacity, max(0.0, $budget) + max(0, $seconds) / 60 * $rate);
    }

    /**
     * Refills a character's budget for $seconds connected to the realtime
     * server (LedgerCredits, "online" credits), at the site's rate. Returns
     * the value put in.
     */
    public function addOnline(int $user, int $seconds, int $now): float
    {
        $state = $this->lock($user, $now);
        $was = $this->refilled($state['budget'], $state['budget_at'], $now);
        $budget = self::onlineRefill($was, $seconds, $this->rate, $this->capacity);
        $this->db->execute('UPDATE ' . $this->db->table(self::TABLE) . ' SET budget = ?, budget_at = ? WHERE user_id = ?', [$budget, $now, $user]);
        return $budget - $was;
    }

    /**
     * Gives value back into a character's budget (never above its capacity):
     * a realtime server credit that came after the write that showed it,
     * which the budget paid for then (LedgerCredits::record).
     */
    public function refund(int $user, float $value, int $now): void
    {
        $state = $this->lock($user, $now);
        $budget = min($this->capacity, $this->refilled($state['budget'], $state['budget_at'], $now) + max(0.0, $value));
        $this->db->execute('UPDATE ' . $this->db->table(self::TABLE) . ' SET budget = ?, budget_at = ? WHERE user_id = ?', [$budget, $now, $user]);
    }

    /**
     * Takes value out of a character's budget when it holds that much
     * (ButlerGifts adopting a gift a save kept outside the ledger): true when
     * taken, false (nothing changed) when the budget is short.
     */
    public function charge(int $user, float $value, int $now): bool
    {
        $state = $this->lock($user, $now);
        $budget = $this->refilled($state['budget'], $state['budget_at'], $now);
        if ($budget < max(0.0, $value)) {
            return false;
        }
        $this->db->execute('UPDATE ' . $this->db->table(self::TABLE) . ' SET budget = ?, budget_at = ? WHERE user_id = ?', [$budget - max(0.0, $value), $now, $user]);
        return true;
    }

    public function log(int $user, string $kind, array $detail, int $now): void
    {
        $this->db->execute('INSERT INTO ' . $this->db->table(self::LOG) . ' (user_id, at, kind, detail) VALUES (?, ?, ?, ?)', [$user, gmdate('Y-m-d H:i:s', $now), $kind, json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    }

    private function logClamp(int $user, array $detail, int $now): void
    {
        $t = $this->db->table(self::LOG);
        $last = $this->db->row("SELECT id, detail FROM {$t} WHERE user_id = ? AND kind = 'clamp' AND at >= ? ORDER BY id DESC LIMIT 1", [$user, gmdate('Y-m-d H:i:s', $now - self::CLAMP_LOG_EVERY)]);
        if ($last !== null) {
            $was = json_decode((string) $last['detail'], true);
            $was = is_array($was) ? $was : [];
            $was['repeats'] = (int) ($was['repeats'] ?? 0) + 1;
            $was['last'] = $detail;
            $this->db->execute("UPDATE {$t} SET detail = ? WHERE id = ?", [json_encode($was, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $last['id']]);
            return;
        }
        $this->log($user, 'clamp', $detail, $now);
    }

    // —— Settled trades a save has not applied ——

    /**
     * Settled trades this character has not applied, as LedgerMath::view
     * takes them, after stamping those the save lists as applied. $applied: the save's applied trade ids, or
     * null to stamp nothing (a read).
     *
     * Only a save settles one, never a clock: every side waits until a save lists it or a load applies it
     * (catchUp), however long the player is away. Until 2026-12-27 a day was taken for applied, and what came
     * to a player who was away longer was lost: a stack sent back, a sale from their box, a letter taken on
     * the website (#1884), a street project's Emblem. What the player gave waits as well, since the two go
     * together: a drop taken for applied leaves the stack in the save, and its return would bring it twice.
     *
     * @return list<array{trade: string, gave: array, got: array}>
     */
    public function pending(int $user, ?array $applied, int $now): array
    {
        $t = $this->db->table(self::TRADES);
        $out = [];
        $listed = array_fill_keys($applied ?? [], true);
        $rows = $this->db->rows("SELECT trade_id, a_id, b_id, a_gave, b_gave, a_applied_at, b_applied_at, created_at FROM {$t} WHERE status = 'settled' AND ((a_id = ? AND a_applied_at IS NULL) OR (b_id = ? AND b_applied_at IS NULL)) ORDER BY created_at, trade_id", [$user, $user]);
        foreach ($rows as $r) {
            $mine = (int) $r['a_id'] === $user && $r['a_applied_at'] === null ? 'a' : 'b';
            $id = (string) $r['trade_id'];
            if (isset($listed[$id])) {
                $this->stamp($id, $mine, $now);
                continue;
            }
            $gaveA = LedgerMath::goods(json_decode((string) $r['a_gave'], true));
            $gaveB = LedgerMath::goods(json_decode((string) $r['b_gave'], true));
            $out[] = $mine === 'a' ? ['trade' => $id, 'gave' => $gaveA, 'got' => $gaveB] : ['trade' => $id, 'gave' => $gaveB, 'got' => $gaveA];
        }
        return $out;
    }

    public function stamp(string $trade, string $side, int $now): void
    {
        $col = $side === 'a' ? 'a_applied_at' : 'b_applied_at';
        $this->db->execute('UPDATE ' . $this->db->table(self::TRADES) . " SET {$col} = ? WHERE trade_id = ? AND {$col} IS NULL", [gmdate('Y-m-d H:i:s', $now), $trade]);
    }

    /**
     * #691: the answer for an act the ledger is short for when the shortfall stands in the pack outside
     * the ledger, past today's limit (LedgerMath::WAIT_DAY, what the last write let wait): why "waiting",
     * the words naming the class and when it clears, the class (c, "$" for currants) and clears (the
     * next 00:00 UTC, unix seconds: the day's first write credits it). Null when what the ledger holds
     * and what waits still fall short of any part of $goods (a plain short). Every act that checks the
     * ledger (a drop, gift, trade, sale, letter, machine or party spend) asks this before it says "You
     * don't have enough of that item". Ours: Glitch had no such count; the daily limits and their
     * waits are ours (LedgerMath TICKET_DAILY, CRACK_WAIT, the caps, #246's). Emblems never wait
     * (G1299: as Glitch, items/emblem_alph.js 73 dropped them freely).
     *
     * @param array{items: array<string,int>, currants: int} $goods what the act takes
     * @return array{status: string, why: string, text: string, c: string, clears: int}|null
     */
    public function waitingFor(int $user, array $goods, string $verb, int $now): ?array
    {
        $state = $this->lock($user, $now);
        $need = $goods['items'];
        if (($goods['currants'] ?? 0) > 0) {
            $need['$'] = (int) $goods['currants'];
        }
        $day = gmdate('Y-m-d', $now);
        $first = null;
        foreach ($need as $c => $n) {
            $c = (string) $c;
            $n = (int) $n;
            $have = $c === '$' ? $state['currants'] : (int) ($state['items'][$c] ?? 0);
            if ($have >= $n) {
                continue;
            }
            $waits = (int) ($this->db->value('SELECT n FROM ' . $this->db->table(self::CREDITED) . ' WHERE user_id = ? AND kind = ? AND ref = ?', [$user, LedgerMath::WAIT_DAY, "{$day}:{$c}"]) ?? 0);
            if ($have + $waits < $n) {
                return null;
            }
            $first ??= [$c, $n, $n - max(0, $have)];
        }
        if ($first === null) {
            return null;
        }
        [$c, $n, $k] = $first;
        $clears = LedgerMath::nextDay($now);
        return ['status' => 'refused', 'why' => 'waiting', 'text' => LedgerMath::waitingText($this->economy, $c, $n, $k, $verb, $now, $clears), 'c' => $c, 'clears' => $clears];
    }

    // —— Save writes and reads ——

    /**
     * Checks a save write against the ledger and moves the ledger by what
     * stands. Returns the entries to store (with anything clamped taken
     * out), what was clamped and the words for the player.
     *
     * @return array{entries: array, clamped: array, text: string}
     */
    public function write(int $user, array $entries, int $now, ?array $stateArr = null): array
    {
        $state = $this->lock($user, $now);
        $ledger = ['items' => $state['items'], 'currants' => $state['currants']];
        $day = gmdate('Y-m-d', $now);
        $credited = $this->credited($user, $day);
        $storedLoaded = false;
        $storedEntries = null;
        $loadStored = function () use ($user, &$storedLoaded, &$storedEntries): ?array {
            if (!$storedLoaded) {
                $storedLoaded = true;
                $stored = $this->db->value('SELECT data FROM ' . $this->db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [$user]);
                $was = is_string($stored) ? json_decode($stored, true) : null;
                $storedEntries = is_array($was['entries'] ?? null) ? array_filter($was['entries'], 'is_string') : null;
            }
            return $storedEntries;
        };
        if (!isset($credited['base']) || !isset($credited[LedgerMath::MARK]['base']) || !isset($credited[LedgerMath::MARK]['base905'])) {
            // First checked write (or the first since slice 2): what the save had done already is marked, not paid.
            // G895: so are the records the earned rules follow, the first write they see (the stored save's, so
            // what this write earns still counts).
            $base = $loadStored() ?? $entries;
            $this->credit($user, array_merge(
                isset($credited['base']) ? [] : LedgerMath::baseline($base, $this->economy),
                // G905: a character the G895 baseline saw has the records G905 follows marked once more.
                isset($credited[LedgerMath::MARK]['base905']) ? [] : (isset($credited[LedgerMath::MARK]['base']) ? LedgerMath::markBaseline905($base) : LedgerMath::markBaseline($base, $this->featRewards($user))),
            ), $day, $now);
            $credited = $this->credited($user, $day);
        }
        // G1334: what the character has built is counted from the stored save once (LedgerMath::builtBaseline);
        // a character named to start empty banks nothing from it (its save's machines came with a kit).
        if (!isset($credited[LedgerMath::BUILT_COUNT][LedgerMath::BUILT_BASE])) {
            $empty = $state['seeded'] === 'zeroing' || in_array($user, $this->startEmpty, true);
            $this->credit($user, LedgerMath::builtBaseline($empty ? null : $loadStored(), $entries), $day, $now);
            $credited = $this->credited($user, $day);
        }
        // #766: the 100 Planks each upper floor from before cost, banked once from the stored save
        // (LedgerMath::floorsBaseline), so un-expanding gives back its share (Austin 2026-11-28: refund what was paid).
        if (!isset($credited[LedgerMath::BUILT_COUNT][LedgerMath::BUILT_FLOORS])) {
            $empty = $state['seeded'] === 'zeroing' || in_array($user, $this->startEmpty, true);
            $this->credit($user, LedgerMath::floorsBaseline($empty ? null : $loadStored(), $entries, $credited), $day, $now);
            $credited = $this->credited($user, $day);
        }
        // #1754: existing characters already had placed Animal Husbandry sticks/collectors/feeders in their
        // stored save before LedgerMath::holdings() counted them. Seed what the stored save already held once
        // so the first write after deploy is a clean no-op and never clamps pre-existing devices.
        if (!isset($credited[LedgerMath::MARK][LedgerMath::HUSBANDRY_PLACED_MARK])) {
            $empty = $state['seeded'] === 'zeroing' || in_array($user, $this->startEmpty, true);
            $prev = $empty ? null : $loadStored();
            if (is_array($prev)) {
                $already = LedgerMath::husbandryPlaced($prev, $this->economy);
                if ($already !== []) {
                    $nextItems = $ledger['items'];
                    foreach ($already as $class => $n) {
                        $nextItems[$class] = ($nextItems[$class] ?? 0) + $n;
                    }
                    $this->writeItems($user, $ledger['items'], $nextItems);
                    $ledger['items'] = $nextItems;
                }
            }
            $this->credit($user, [[LedgerMath::MARK, LedgerMath::HUSBANDRY_PLACED_MARK, 1]], $day, $now);
            $credited = $this->credited($user, $day);
        }
        // #1920 / #1953: existing characters already held Confetti Poppers in their stored save before
        // the ledger carried them. Seed from the server-side stored save once (never trusting incoming
        // PUT gains, so new or empty saves cannot mint poppers for free), and unconditionally mark all
        // five classes done even when the stored save held 0.
        $needPopperSeed = false;
        foreach (LedgerMath::POPPER_CLASSES as $popperClass) {
            if (!isset($credited[LedgerMath::MARK][LedgerMath::POPPERS_MARK . $popperClass])) {
                $needPopperSeed = true;
                break;
            }
        }
        if ($needPopperSeed) {
            $empty = $state['seeded'] === 'zeroing' || in_array($user, $this->startEmpty, true);
            $prev = $empty ? null : $loadStored();
            $storedItems = is_array($prev) ? LedgerMath::holdings($prev, $this->economy)['items'] : [];
            $nextItems = $ledger['items'];
            $addedAny = false;
            $markRows = [];
            foreach (LedgerMath::POPPER_CLASSES as $popperClass) {
                $mark = LedgerMath::POPPERS_MARK . $popperClass;
                if (isset($credited[LedgerMath::MARK][$mark])) {
                    continue;
                }
                if ($this->economy->tradeable($popperClass)) {
                    $have = (int) ($nextItems[$popperClass] ?? 0);
                    $stored = (int) ($storedItems[$popperClass] ?? 0);
                    $grant = min(max(0, $stored - $have), LedgerMath::POPPERS_SEED);
                    if ($grant > 0) {
                        $nextItems[$popperClass] = $have + $grant;
                        $addedAny = true;
                    }
                }
                $markRows[] = [LedgerMath::MARK, $mark, 1];
            }
            if ($addedAny) {
                $this->writeItems($user, $ledger['items'], $nextItems);
                $ledger['items'] = $nextItems;
            }
            if ($markRows !== []) {
                $this->credit($user, $markRows, $day, $now);
                $credited = $this->credited($user, $day);
            }
        }
        $rawState = is_string($entries['playerState'] ?? null) && $entries['playerState'] !== '' ? $entries['playerState'] : null;
        if ($stateArr === null && $rawState !== null) {
            $decoded = json_decode($rawState, true);
            $stateArr = is_array($decoded) ? $decoded : null;
        }
        if ($rawState !== null && $stateArr !== null) {
            LedgerMath::primeDecodeCache($rawState, $stateArr);
        }
        try {
            // N3 (#1408): settle any picked-up home machines (status = 'taken') listed in this save before
            // LedgerMath::check() so their parts bank into BUILT exactly once and never drain earning budget.
            $takenMachines = HomeMachines::settleTaken($this->db, $user, $stateArr, $now);
            if ($takenMachines !== []) {
                $credited = $this->credited($user, $day);
            }
            $pending = $this->pending($user, LedgerMath::applied($entries), $now);
            // A character named to start empty: its first write after the reset gets no budget, so the save's old goods go.
            $zeroing = $state['seeded'] === 'zeroing';
            $budget = $zeroing ? 0.0 : $this->refilled($state['budget'], $state['budget_at'], $now);
            // Slice 3: what the realtime server credited and the save has not shown yet (LedgerCredits).
            $receipts = LedgerCredits::open($this->db, $user, $now);
            // G895: a cracked rock's pieces stand within the rocks the realtime server's Feat rewards gave (asked only then).
            $c = LedgerMath::check($ledger, $credited, $pending, $entries, $budget, $this->capacity, $this->economy, $receipts['goods'], fn (): int => $this->featRewards($user), $now, $takenMachines);
            $r = $c['reconciled'];
            $this->store($user, $ledger, $c['after'], $zeroing ? min($this->capacity, $state['budget'] + self::NEW_BUDGET) : $r['budget'], $now);
            if ($zeroing) {
                $this->db->execute('UPDATE ' . $this->db->table(self::TABLE) . " SET seeded = 'zeroed' WHERE user_id = ?", [$user]);
                $this->log($user, 'seed', ['zeroed' => 'first write checked', 'clamped' => ['items' => (object) $r['clamped']['items'], 'currants' => $r['clamped']['currants']], 'budget' => min($this->capacity, $state['budget'] + self::NEW_BUDGET)], $now);
            }
            // Slice 4: the open jar's or bottle's charges follow what the save shows (LedgerUse).
            LedgerUse::observe($this->db, $user, $entries, $credited[LedgerUse::KIND] ?? [], $now, $stateArr);
            $this->credit($user, $c['rows'], $day, $now);
            // G905: spent inputs the pool used up, or that waited past POOL_HOURS, go; I779: so do vendor sales bought back or let go.
            $this->db->execute('DELETE FROM ' . $this->db->table(self::CREDITED) . ' WHERE user_id = ? AND kind IN (?, ?) AND n = 0', [$user, LedgerMath::POOL, LedgerMath::BUYBACK]);
            // G905: receipts a transform in the write used up count as used too.
            LedgerCredits::used($this->db, $user, $receipts, LedgerMath::add($c['allowed'], $c['inputs']), LedgerCredits::charged($r), $now);
            $credits = $c['credits'];
            // G895: capped drops the budget could not pay yet, waiting in the save (LedgerMath::reconcile held).
            if ($r['held'] !== []) {
                $credits['detail']['waiting'] = (object) $r['held'];
            }
            if ($credits['detail'] !== []) {
                $this->log($user, 'credit', $credits['detail'] + ['goods' => ['items' => (object) $credits['goods']['items'], 'currants' => $credits['goods']['currants']]], $now);
            }
            $text = '';
            if (!LedgerMath::nothing($r['clamped'])) {
                $entries = LedgerMath::remove($entries, $r['clamped']);
                $text = LedgerMath::correctedText($r['clamped'], $this->economy);
                $this->logClamp($user, ['clamped' => ['items' => (object) $r['clamped']['items'], 'currants' => $r['clamped']['currants']], 'budget' => round($budget, 1), 'kept' => round($r['gained'], 1), 'made' => (object) $r['made']], $now);
            }
            // #217: a letter that took an unpriced class is applied to the stored copy at once, as a load
            // would (catchUp), and listed there as applied; the game's copy still applies its receipt.
            // So the stored save never holds what a letter carries, however long the game waits.
            foreach ($pending as $p) {
                if (self::givesUnpriced($p, $this->economy)) {
                    $entries = $this->applyOne($entries, $user, $p);
                }
            }
            return ['entries' => $entries, 'clamped' => $r['clamped'], 'text' => $text];
        } finally {
            LedgerMath::clearDecodeCache();
        }
    }

    /**
     * G895: the Feat rewards the realtime server settled for this character (feats.go, signed:
     * LedgerService::feat records each feat-r- id once, LedgerProject, b_id 0). Each gave a Small
     * Petrified Rock and, to places 1 to 26, a Large or Medium one too.
     */
    private function featRewards(int $user): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM ' . $this->db->table(self::TRADES) . " WHERE a_id = ? AND b_id = 0 AND status = 'settled' AND trade_id LIKE 'feat-r-%'", [$user]);
    }

    // —— Credited markers (slice 2) ——

    /**
     * What this character has been credited: kind -> ref -> n. Daily rows
     * (cap: a capped class's gains, cardday: a card's credited purchases,
     * lvlday: level-ups credited) come back for today only, their ref without the day; older ones are
     * deleted.
     *
     * @return array<string, array<string, int>>
     */
    private function credited(int $user, string $day): array
    {
        $t = $this->db->table(self::CREDITED);
        $out = [];
        $stale = false;
        foreach ($this->db->rows("SELECT kind, ref, n FROM {$t} WHERE user_id = ?", [$user]) as $r) {
            $kind = (string) $r['kind'];
            $ref = (string) $r['ref'];
            if (in_array($kind, LedgerMath::DAILY_KINDS, true)) {
                $parts = explode(':', $ref, 2);
                if ($parts[0] !== $day || !isset($parts[1])) {
                    $stale = true;
                    continue;
                }
                $ref = $parts[1];
            }
            $out[$kind][$ref] = (int) $r['n'];
        }
        if ($stale) {
            $kinds = LedgerMath::DAILY_KINDS;
            $this->db->execute("DELETE FROM {$t} WHERE user_id = ? AND kind IN (" . implode(', ', array_fill(0, count($kinds), '?')) . ') AND ref < ?', [$user, ...$kinds, $day]);
        }
        return $out;
    }

    /** Stores credited rows ([kind, ref, n], n the new total); daily kinds get today's date in front of their ref. */
    private function credit(int $user, array $rows, string $day, int $now): void
    {
        $t = $this->db->table(self::CREDITED);
        $at = gmdate('Y-m-d H:i:s', $now);
        foreach (array_chunk($rows, 100) as $chunk) {
            $sql = [];
            $args = [];
            foreach ($chunk as [$kind, $ref, $n]) {
                $sql[] = '(?, ?, ?, ?, ?)';
                array_push($args, $user, $kind, in_array($kind, LedgerMath::DAILY_KINDS, true) ? "{$day}:{$ref}" : $ref, max(0, (int) $n), $at);
            }
            $this->db->execute("INSERT INTO {$t} (user_id, kind, ref, n, at) VALUES " . implode(', ', $sql) . ' ON DUPLICATE KEY UPDATE n = VALUES(n), at = VALUES(at)', $args);
        }
    }

    /**
     * Applies to a stored save every settled trade it has not applied (a
     * boot read: the page holds no copy yet). Returns the entries and
     * whether anything changed.
     *
     * @return array{entries: array, changed: bool}
     */
    public function catchUp(int $user, array $entries, int $now): array
    {
        $this->lock($user, $now);
        $pending = $this->pending($user, LedgerMath::applied($entries), $now);
        foreach ($pending as $p) {
            $entries = $this->applyOne($entries, $user, $p);
            $this->stamp($p['trade'], $this->sideOf($p['trade'], $user), $now);
            $this->log($user, 'credit', ['trade' => $p['trade'], 'applied' => 'on load'], $now);
        }
        return ['entries' => self::alsoListed($entries, array_column($pending, 'trade')), 'changed' => $pending !== []];
    }

    /**
     * I915: a stored save as it will be once it has taken in the settled moves of one class it has not applied
     * yet. Only looked at: nothing is stored, and the moves stay pending for the save's own catch up.
     */
    public function ahead(int $user, array $entries, string $class, int $now): array
    {
        foreach ($this->pending($user, LedgerMath::applied($entries), $now) as $p) {
            if (isset($p['gave']['items'][$class]) || isset($p['got']['items'][$class])) {
                $entries = $this->applyOne($entries, $user, $p);
            }
        }
        return $entries;
    }

    /**
     * A load that applied more trades than the trade slice's list keeps (a sold home's floor, weeks of box sales): the page
     * is given every one of them in `stamp`, which it lists until its first write lands and knows for ten minutes after
     * (features/trade-feature.js stampKnown), so one the realtime server still tells of (a refund, a sale) is not applied again.
     *
     * @param list<string> $ids
     */
    private static function alsoListed(array $entries, array $ids): array
    {
        $ids = array_values(array_filter($ids, static fn (string $id): bool => !LedgerMath::isProject($id) && !LedgerMath::isFeat($id)));
        $state = count($ids) > LedgerMath::APPLIED_KEEP && is_string($entries['playerState'] ?? null) ? json_decode($entries['playerState'], false, 128) : null;
        $slice = $state?->systems?->features?->{LedgerMath::TRADE_SLICE} ?? null;
        if (!$slice instanceof \stdClass) {
            return $entries;
        }
        $slice->stamp = array_slice(array_values(array_unique([...(is_array($slice->stamp ?? null) ? $slice->stamp : []), ...$ids])), -1000);
        $entries['playerState'] = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $entries;
    }

    /**
     * A copy the player keeps over one saved elsewhere (MultiplayerSave takeover): every
     * settled trade the other copy applied since this copy was last saved ($since, the
     * server's time of that save, however long ago: G1320) and this copy does not list is
     * applied to it, as a boot read applies what nobody has. So a gift, sale, pickup, swap or
     * Still put back that the other window or the site took in counts once, and what it gave
     * away does not come back. A trade applied before $since is in this copy already (it was
     * saved after), even when its id has left the copy's short applied list, so it never
     * counts twice. With no time for the copy (0) it goes PENDING_FOR back, as before.
     * Trades not applied anywhere yet stay pending for the write's own check.
     *
     * The cost is this character's trades applied since then, read through the
     * (a_id, a_applied_at) and (b_id, b_applied_at) keys (minn.json), never the whole table.
     */
    public function reapply(int $user, array $entries, int $since, int $now): array
    {
        $this->lock($user, $now);
        $from = gmdate('Y-m-d H:i:s', $since > 0 ? min($since, $now) - 2 : $now - self::PENDING_FOR);
        $t = $this->db->table(self::TRADES);
        $cols = 'trade_id, a_id, b_id, a_gave, b_gave, a_applied_at, b_applied_at, created_at';
        $rows = $this->db->rows("SELECT {$cols} FROM {$t} WHERE a_id = ? AND a_applied_at >= ? AND status = 'settled' UNION SELECT {$cols} FROM {$t} WHERE b_id = ? AND b_applied_at >= ? AND status = 'settled' ORDER BY created_at, trade_id", [$user, $from, $user, $from]);
        $listed = array_flip(LedgerMath::applied($entries));
        foreach ($rows as $r) {
            $id = (string) $r['trade_id'];
            $gaveA = LedgerMath::goods(json_decode((string) $r['a_gave'], true));
            $gaveB = LedgerMath::goods(json_decode((string) $r['b_gave'], true));
            $appliedCol = (int) $r['a_id'] === $user ? ($r['a_applied_at'] ?? null) : ($r['b_applied_at'] ?? null);
            $appliedAt = is_string($appliedCol) && $appliedCol !== '' ? strtotime($appliedCol . ' UTC') : false;
            // H10: for trades carrying an unpriced item applied strictly after $since + 2s, never let a
            // client-forged trade.applied entry skip reapplying it.
            $forceUnpriced = $since > 0
                && is_int($appliedAt)
                && $appliedAt > $since + 2
                && LedgerMail::waitsForSave($id, $gaveA, $gaveB, $this->economy);
            if (isset($listed[$id]) && !$forceUnpriced) {
                continue;
            }
            if ($forceUnpriced && isset($listed[$id])) {
                $entries = self::unapplyId($entries, $id);
            }
            $p = (int) $r['a_id'] === $user ? ['trade' => $id, 'gave' => $gaveA, 'got' => $gaveB] : ['trade' => $id, 'gave' => $gaveB, 'got' => $gaveA];
            $entries = $this->applyOne($entries, $user, $p);
            $this->log($user, 'credit', ['trade' => $id, 'applied' => 'on takeover'], $now);
        }
        return $entries;
    }

    /** H10: strips a forged trade id from playerState applied lists so applyOne/applyTrade force-applies it. */
    private static function unapplyId(array $entries, string $trade): array
    {
        if (!is_string($entries['playerState'] ?? null) || $entries['playerState'] === '') {
            return $entries;
        }
        $state = json_decode($entries['playerState'], false, 128);
        if (!$state instanceof \stdClass) {
            return $entries;
        }
        $features = ($state->systems ?? null) instanceof \stdClass ? ($state->systems->features ?? null) : null;
        if (!$features instanceof \stdClass) {
            return $entries;
        }
        $changed = false;
        foreach ([LedgerMath::TRADE_SLICE, LedgerMath::PROJECT_SLICE, LedgerMath::FEAT_SLICE] as $sliceId) {
            $slice = $features->{$sliceId} ?? null;
            if ($slice instanceof \stdClass && is_array($slice->applied ?? null)) {
                $next = array_values(array_filter($slice->applied, static fn ($v) => $v !== $trade));
                if (count($next) !== count($slice->applied)) {
                    $slice->applied = $next;
                    $changed = true;
                }
            }
        }
        if ($changed) {
            $entries['playerState'] = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        return $entries;
    }

    /**
     * #217: a pending move that gives away a class the ledger does not carry, which a stored save
     * write applies at once (write): a letter's send receipt (LedgerMail::waitsForSave).
     *
     * @param array{trade: string, gave: array, got: array} $p
     */
    public static function givesUnpriced(array $p, Economy $economy): bool
    {
        return LedgerMail::waitsForSave($p['trade'], $p['gave'], ['items' => [], 'currants' => 0], $economy);
    }

    /**
     * The time reapply goes back to on a takeover: the client's (when this copy was last saved),
     * never after the stored copy's own save, which came after it (a later one would skip trades).
     */
    public static function takeoverSince(int $since, ?string $storedAt): int
    {
        $at = $storedAt === null || $storedAt === '' ? false : strtotime($storedAt . ' UTC');
        return $at === false ? $since : min($since, $at);
    }

    /** One settled trade applied to a stored save, the way its kind needs. */
    private function applyOne(array $entries, int $user, array $p): array
    {
        // G332: a give carries a note's writing or a wrapped box (LedgerGift), which a count alone cannot; a furniture sale takes that very piece out of the house (LedgerFurniture); a picked-up tool its wear (LedgerDrop).
        return match (true) {
            LedgerGift::isGift($p['trade']) => LedgerGift::catchUp($this->db, $entries, $user, $p),
            LedgerFurniture::isSale($p['trade']) => LedgerFurniture::catchUp($this->db, $entries, $user, $p),
            // Ticket 51: a purchase from a box, or a key-holder's take or put, comes out of (or goes into) that very box or cabinet.
            LedgerBoxes::isOwnerSide($p['trade']) => LedgerBoxes::catchUp($this->db, $entries, $user, $p),
            // #922: the buyer's side of a purchase of tools from a box keeps each one's wear.
            LedgerBoxes::isBuyerSide($p['trade']) => LedgerBoxes::catchUpBuyer($this->db, $entries, $user, $p),
            // #891: a note dropped or picked up leaves (or joins) the carried notes with its words (GroundNotes).
            GroundNotes::isNoteOp($this->db, $p['trade']) => GroundNotes::catchUp($this->db, $entries, $user, $p),
            // A tool picked up keeps its wear (the stack's points), as a live pickup does.
            LedgerDrop::isTake($p['trade']) => LedgerDrop::catchUp($this->db, $entries, $user, $p),
            // Austin 2026-12-25: a wrapped Gift Box set down on a street leaves the gifts slice whole.
            LedgerDrop::isBoxDrop($this->db, $p['trade']) => LedgerDrop::catchUpBoxDrop($this->db, $entries, $user, $p),
            // G1224: an old floor stack moved to the shared floor comes off a kept copy's floor, never its pack.
            ($move = HouseFloors::moveOf($this->db, $user, $p['trade'])) !== null => HouseFloors::catchUp($entries, $move),
            // #670: a moved stack put back (a revert, or a Still returned) goes back on a kept copy's floor with its words.
            ($back = HouseFloors::backOf($this->db, $user, $p['trade'])) !== null => HouseFloors::catchUpBack($entries, $back),
            // A note pinned on a board or taken off one keeps its words (LedgerBoard).
            LedgerBoard::isBoard($p['trade']) => LedgerBoard::catchUp($this->db, $entries, $user, $p),
            // An emptied jar or bottle (slice 4): it leaves the pack, and its charges with it.
            LedgerUse::isUse($p['trade']) => LedgerUse::catchUp($entries, $p + ['k' => LedgerUse::spentCopies($this->db, $p['trade'])]),
            // W168: a plain parcel takes the copy left with the Butler, and brings its wear and words to the owner.
            LedgerCopies::isPlainParcel($this->db, $p['trade']) => LedgerCopies::apply($this->db, $entries, $user, $p),
            // G332: a wrapped Gift Box left with a Butler leaves (or comes into) the gifts slice whole.
            ButlerParcels::isParcel($p['trade']) => ButlerParcels::catchUp($this->db, $entries, $user, $p),
            // What came out of a letter or an auction delivery keeps its wear and words.
            LedgerMail::isCollect($p['trade']) => LedgerMail::catchUp($this->db, $entries, $p),
            // W168: what was sent, listed, traded, dropped or given to your Butler is the copy chosen, not the class's last.
            default => LedgerCopies::apply($this->db, $entries, $user, $p),
        };
    }

    private function sideOf(string $trade, int $user): string
    {
        $row = $this->db->row('SELECT a_id, a_applied_at FROM ' . $this->db->table(self::TRADES) . ' WHERE trade_id = ?', [$trade]);
        return $row !== null && (int) $row['a_id'] === $user && $row['a_applied_at'] === null ? 'a' : 'b';
    }

    // —— Settling trades (LedgerService) ——

    /**
     * Settles a trade the realtime server finished: both givers' ledgers
     * must hold what they give, then both move and the trade is recorded
     * once. A trade already recorded answers as it was recorded.
     *
     * @param array{0: int, 1: int} $ids
     * @param array{0: array, 1: array} $gave the realtime server's goods for each side
     * @param string $verb the act, for the words when what the giver lacks waits past today's limit (#691: waiting)
     * @return array{status: string, short?: array, waiting?: array}
     */
    public function settle(string $trade, array $ids, array $gave, int $now, string $verb = 'trade'): array
    {
        $t = $this->db->table(self::TRADES);
        $held = $this->db->row("SELECT status FROM {$t} WHERE trade_id = ? FOR UPDATE", [$trade]);
        if ($held !== null) {
            return ['status' => (string) $held['status']];
        }
        $goods = [LedgerMath::goods($gave[0]), LedgerMath::goods($gave[1])];
        $states = [];
        foreach ($ids[0] < $ids[1] ? [0, 1] : [1, 0] as $i) {
            $states[$i] = $this->lock($ids[$i], $now);
        }
        $short = null;
        foreach ([0, 1] as $i) {
            foreach ($goods[$i]['items'] as $c => $n) {
                if (!$this->economy->tradeable((string) $c) || ($states[$i]['items'][$c] ?? 0) < $n) {
                    $short ??= ['id' => $ids[$i], 'c' => (string) $c];
                }
            }
            if ($short === null && $states[$i]['currants'] < $goods[$i]['currants']) {
                $short = ['id' => $ids[$i], 'currants' => true];
            }
        }
        $row = [$trade, $ids[0], $ids[1], json_encode($gave[0], JSON_UNESCAPED_SLASHES), json_encode($gave[1], JSON_UNESCAPED_SLASHES), gmdate('Y-m-d H:i:s', $now)];
        if ($short !== null) {
            $this->db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, created_at) VALUES (?, 'void', ?, ?, ?, ?, ?)", $row);
            $this->log((int) $short['id'], 'refuse', ['trade' => $trade, 'short' => $short, 'gave' => $goods[$ids[0] === $short['id'] ? 0 : 1]], $now);
            // #691: what the giver lacks may only wait past today's limit; the caller's words say so.
            $waiting = $this->waitingFor((int) $short['id'], $goods[$ids[0] === $short['id'] ? 0 : 1], $verb, $now);
            return ['status' => 'refused', 'short' => $short] + ($waiting === null ? [] : ['waiting' => $waiting]);
        }
        foreach ([0, 1] as $i) {
            $o = 1 - $i;
            $before = ['items' => $states[$i]['items'], 'currants' => $states[$i]['currants']];
            $delta = ['items' => [], 'currants' => $goods[$o]['currants'] - $goods[$i]['currants']];
            foreach ($goods[$i]['items'] as $c => $n) {
                $delta['items'][$c] = ($delta['items'][$c] ?? 0) - $n;
            }
            foreach ($goods[$o]['items'] as $c => $n) {
                $delta['items'][$c] = ($delta['items'][$c] ?? 0) + $n;
            }
            $after = LedgerMath::add($before, $delta);
            $this->db->execute('UPDATE ' . $this->db->table(self::TABLE) . ' SET currants = ?, updated_at = ? WHERE user_id = ?', [$after['currants'], gmdate('Y-m-d H:i:s', $now), $ids[$i]]);
            $this->writeItems($ids[$i], $before['items'], $after['items']);
            $this->log($ids[$i], 'trade', ['trade' => $trade, 'with' => $ids[$o], 'gave' => ['items' => (object) $goods[$i]['items'], 'currants' => $goods[$i]['currants']], 'got' => ['items' => (object) $goods[$o]['items'], 'currants' => $goods[$o]['currants']]], $now);
        }
        $this->db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, created_at) VALUES (?, 'settled', ?, ?, ?, ?, ?)", $row);
        return ['status' => 'settled'];
    }

    /**
     * Makes sure a trade never settles from now on, unless it already has:
     * the answer is its final status, with what each side gave when settled.
     * $ids name the two players (kept on the void row, for the record).
     *
     * @return array{status: string, ids?: array, gave?: array}
     */
    public function void(string $trade, array $ids, int $now): array
    {
        $t = $this->db->table(self::TRADES);
        $row = $this->db->row("SELECT status, a_id, b_id, a_gave, b_gave FROM {$t} WHERE trade_id = ? FOR UPDATE", [$trade]);
        if ($row === null) {
            $this->db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, created_at) VALUES (?, 'void', ?, ?, '{}', '{}', ?)", [$trade, max(0, (int) $ids[0]), max(0, (int) $ids[1]), gmdate('Y-m-d H:i:s', $now)]);
            return ['status' => 'void'];
        }
        if ($row['status'] !== 'settled') {
            return ['status' => (string) $row['status']];
        }
        return ['status' => 'settled', 'ids' => [(int) $row['a_id'], (int) $row['b_id']], 'gave' => [json_decode((string) $row['a_gave']), json_decode((string) $row['b_gave'])]];
    }
}
