<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;

/**
 * Which copies a settled move takes out of a stored save, and what the ones it brings hold (W168, root R63: a
 * stack copied field by field loses what the path forgets).
 *
 * The pack is a count for each class; what tells its copies apart (wear, uses, a name, a note's words) lies
 * beside it in pack order (systems.tools.condition[class].copies and .tags, js/tools.js). A count going down
 * alone takes the last copy (the game drops it on load), whichever the player chose: a letter carried the
 * chosen Pick at 45 while the pack lost another, so one copy was doubled and one was gone. The game moves the
 * chosen copies last before the count goes down (js/copy-picks.js takeCopies); here they are taken out by
 * what the move's own record says they held (r, t).
 *
 * Only which copy goes is decided here, never how many: LedgerMath::applyTrade moves the counts and lists the
 * trade as applied. A copy the save does not hold (its wear moved on since) leaves the last one, as before.
 */
final class LedgerCopies
{
    /** A Butler's parcel: the visitor's record, and the owner's take (-in). */
    private const PARCEL = '/^(butler-[0-9a-f]{16})(-in)?$/';

    /**
     * A settled move applied to a stored save (Ledger::applyOne): the counts, the copies that leave and the wear
     * and words of the ones that come, all as the move's own record keeps them.
     *
     * @param array{trade: string, gave: array, got: array} $p
     */
    public static function apply(Db $db, array $entries, int $user, array $p): array
    {
        if (in_array($p['trade'], LedgerMath::applied($entries), true)) {
            return $entries;
        }
        $moved = self::recorded($db, $user, $p);
        $out = LedgerMath::applyTrade($entries, $p['trade'], $p['gave'], $p['got'], $moved['gave']);
        // Unchanged: a save that can't be read took nothing in.
        return $out === $entries ? $out : self::arrive($db, $out, $moved['got']);
    }

    /**
     * The stacks a move took from this player and brought them, each with its wear (r) and words (t) where its
     * record has them: a letter's or a listing's row, a drop's, a parcel's, else the trade's own goods.
     *
     * @param array{trade: string, gave: array, got: array} $p
     * @return array{gave: list<array{c: string, n: int, r?: int, t?: mixed}>, got: list<array{c: string, n: int, r?: int, t?: mixed}>}
     */
    public static function recorded(Db $db, int $user, array $p): array
    {
        $op = $p['trade'];
        $row = null;
        $side = 'gave';
        if (preg_match('/^mail-([0-9a-f]{16})-s$/', $op, $m) === 1) {
            $row = $db->row('SELECT class_tsid, r, tag FROM ' . $db->table(LedgerMail::TABLE) . ' WHERE id = ?', [$m[1]]);
        } elseif (preg_match('/^auc-([0-9a-f]{16})-l$/', $op, $m) === 1) {
            $row = $db->row('SELECT class_tsid, r, tag FROM ' . $db->table(LedgerAuction::TABLE) . ' WHERE id = ?', [$m[1]]);
        } elseif (LedgerDrop::opId($op)) {
            $row = $db->row('SELECT class_tsid, points AS r, tag FROM ' . $db->table(LedgerDrop::TABLE) . ' WHERE id = ?', [$op]);
        } elseif (preg_match(self::PARCEL, $op, $m) === 1) {
            $row = $db->row('SELECT class_tsid, r, tag FROM ' . $db->table(ButlerParcels::TABLE) . ' WHERE id = ?', [$m[1]]);
            $side = isset($m[2]) ? 'got' : 'gave';
        }
        if ($row !== null) {
            $c = (string) $row['class_tsid'];
            $n = (int) ($p[$side]['items'][$c] ?? 0);
            $t = $n === 1 ? CopyTags::decode($row['tag']) : null;
            $it = ['c' => $c, 'n' => $n] + ($row['r'] === null ? [] : ['r' => (int) $row['r']]) + ($t === null ? [] : ['t' => $t]);
            return ['gave' => [], 'got' => [], $side => $n > 0 ? [$it] : []];
        }
        $trade = $db->row('SELECT a_id, a_gave, b_gave FROM ' . $db->table(Ledger::TRADES) . ' WHERE trade_id = ?', [$op]);
        if ($trade === null) {
            return ['gave' => [], 'got' => []];
        }
        $a = json_decode((string) $trade['a_gave'], true);
        $b = json_decode((string) $trade['b_gave'], true);
        return (int) $trade['a_id'] === $user ? ['gave' => self::stacks($a), 'got' => self::stacks($b)] : ['gave' => self::stacks($b), 'got' => self::stacks($a)];
    }

    /** Whether a trade id is a Butler's parcel of one plain stack (a wrapped box is ButlerParcels'). */
    public static function isPlainParcel(Db $db, string $trade): bool
    {
        return preg_match(self::PARCEL, $trade, $m) === 1
            && $db->value('SELECT 1 FROM ' . $db->table(ButlerParcels::TABLE) . " WHERE id = ? AND (box IS NULL OR box = '')", [$m[1]]) !== null;
    }

    /**
     * $n copies of a class leave a decoded save's pack, which held $held of it: those $stacks name, else the last.
     * The caller moves the count. A class the save keeps no copies of is left alone: they are all alike.
     *
     * @param list<array{n: int, r?: ?int, t?: mixed}> $stacks the stacks of this class that left
     */
    public static function leave(\stdClass $state, string $class, int $held, int $n, array $stacks): void
    {
        $row = $state->systems->tools->condition->{$class} ?? null;
        $row = $row instanceof \stdClass ? $row : null;
        // The pack's notes are the street furniture slice's list on a load, in the same order (syncCarried).
        $slice = $class === CopyTags::NOTE ? ($state->systems->features->{LedgerGift::NOTES_SLICE} ?? null) : null;
        $carried = $slice instanceof \stdClass && is_array($slice->carried ?? null) ? array_values($slice->carried) : null;
        if ($n < 1 || $held < 1 || ($row === null && $carried === null)) {
            return;
        }
        $points = [];
        if ($row !== null && is_array($row->copies ?? null)) {
            $points = array_values($row->copies);
        } elseif ($row !== null && is_numeric($row->remaining ?? null)) {
            // An older save's one value is the first copy's (js/tools.js normalizeToolConditionState).
            $points = [($row->broken ?? false) === true ? 0 : (int) $row->remaining];
        }
        $points = array_pad(array_slice($points, 0, $held), $held, null);
        $tags = array_pad(array_slice(is_array($row->tags ?? null) ? array_values($row->tags) : [], 0, $held), $held, null);
        $words = $carried === null ? $tags : array_replace($tags, array_slice($carried, 0, $held));
        $gone = array_flip(self::choose($class, self::pairs($points, $words), $n, $stacks));
        if ($carried !== null) {
            $slice->carried = array_values(array_diff_key($carried, $gone));
        }
        if ($row === null) {
            return;
        }
        $row->copies = array_values(array_diff_key($points, $gone));
        if (is_array($row->tags ?? null)) {
            $row->tags = array_values(array_diff_key($tags, $gone));
        }
        // The copy in use, repeated for older readers (LedgerDrop::withToolPoints).
        $use = array_filter($row->copies, static fn (mixed $r): bool => $r === null || $r >= 1);
        $first = $use !== [] ? reset($use) : ($row->copies[0] ?? null);
        if ($first === null) {
            unset($row->remaining);
        } else {
            $row->remaining = $first;
        }
        $row->broken = $first !== null && $first <= 0;
    }

    /**
     * PURE: a trade's hold (points and tags beside its counts) of one class, $held of it, when the trade took $gave:
     * the copies that go back to the pack, and the stacks the hold did not have (they leave the pack).
     *
     * @param list<array{n: int, r?: ?int, t?: mixed}> $stacks
     * @return array{back: list<array{r: ?int, t: mixed}>, left: list<array{n: int, r: ?int, t: mixed}>}
     */
    public static function fromHold(\stdClass $hold, string $class, int $held, int $gave, array $stacks): array
    {
        $list = static fn (mixed $l): array => array_pad(array_slice(is_array($l) ? array_values($l) : [], 0, $held), $held, null);
        $copies = self::pairs($list($hold->points->{$class} ?? null), $list($hold->tags->{$class} ?? null));
        if ($gave <= $held) {
            return ['back' => array_values(array_diff_key($copies, array_flip(self::choose($class, $copies, $gave, $stacks)))), 'left' => []];
        }
        $units = [];
        foreach ($stacks as $it) {
            for ($k = 0; $k < $it['n']; $k++) {
                $units[] = ['n' => 1, 'r' => $it['r'] ?? null, 't' => $it['n'] === 1 ? ($it['t'] ?? null) : null];
            }
        }
        $had = self::choose($class, $units, $held, array_map(static fn (array $c): array => ['n' => 1] + $c, $copies));
        return ['back' => [], 'left' => array_values(array_diff_key($units, array_flip($had)))];
    }

    /**
     * PURE: which $n of these copies are the ones $stacks name: for each, the copy with its words and its wear, else
     * the one with its words (a named copy worn since is still that copy); the last copies for what none answers to.
     *
     * @param list<array{r: mixed, t: mixed}> $copies in pack order
     * @param list<array{n: int, r?: ?int, t?: mixed}> $stacks
     * @return list<int> their places
     */
    public static function choose(string $class, array $copies, int $n, array $stacks): array
    {
        $n = min($n, count($copies));
        $new = LedgerGift::NEW_EMPTY[$class] ?? (Economy::shared()->points($class) ?: null);
        $own = array_map(static fn (array $c): array => self::words($class, $c['t']), $copies);
        $gone = [];
        foreach ($stacks as $it) {
            $r = $it['r'] ?? null;
            $want = self::words($class, (int) $it['n'] === 1 ? ($it['t'] ?? null) : null);
            for ($k = 0; $k < (int) $it['n'] && count($gone) < $n; $k++) {
                $best = null;
                $score = 0;
                foreach ($copies as $i => $c) {
                    if (isset($gone[$i]) || $own[$i][1] !== $want[1]) {
                        continue;
                    }
                    // A copy with no value of its own is new; a class with no points to be new with has no wear to differ in.
                    $worn = $r === null || ($c['r'] === null ? $new === null || $new === $r : (int) $c['r'] === $r);
                    $s = ($worn ? 2 : ($want[1] !== null ? 0 : -9)) + ($own[$i][0] === $want[0] ? 2 : 1);
                    if ($s > 0 && $s >= $score) {
                        $score = $s;
                        $best = $i;
                    }
                }
                if ($best === null) {
                    break;
                }
                $gone[$best] = true;
            }
        }
        for ($i = count($copies) - 1; $i >= 0 && count($gone) < $n; $i--) {
            $gone[$i] = true;
        }
        return array_keys($gone);
    }

    /**
     * The copies that just came into a stored save (the counts already moved) take the wear and words they came
     * with, the newest of their class (LedgerDrop::withToolPoints); a class whose stacks say neither stays as it is.
     *
     * @param list<array{c: string, n: int, r?: int, t?: mixed}> $stacks
     */
    private static function arrive(Db $db, array $entries, array $stacks): array
    {
        $by = [];
        foreach ($stacks as $it) {
            for ($k = 0; $k < $it['n']; $k++) {
                $by[$it['c']][] = ['r' => $it['r'] ?? null, 't' => $it['n'] === 1 ? self::arrived($db, $it['c'], $it['t'] ?? null) : null];
            }
        }
        foreach ($by as $c => $list) {
            $points = array_column($list, 'r');
            $tags = array_column($list, 't');
            if (array_filter([...$points, ...$tags], static fn (mixed $v): bool => $v !== null) === []) {
                continue;
            }
            $state = json_decode((string) $entries['playerState'], true);
            $had = max(0, LedgerMath::count($state['inventory'][$c] ?? 0) - count($list));
            $entries = LedgerDrop::withToolPoints($entries, (string) $c, $points, $had, 1, null, array_filter($tags, static fn (mixed $t): bool => $t !== null) === [] ? null : $tags);
        }
        return $entries;
    }

    /** One copy's words as they come into a pack, checked again (CopyTags), a note's with the writer the site found. */
    public static function arrived(Db $db, string $class, mixed $raw): mixed
    {
        $t = CopyTags::decode(CopyTags::json(Economy::shared(), $class, 1, $raw));
        // Its cleaned words with the writer's name, as the ground shows them.
        return $t !== null && $class === CopyTags::NOTE ? ['title' => $t['title'], 'body' => $t['body']] + (array) GroundNotes::outOne($db, $raw) : $t;
    }

    /** @return list<array{r: mixed, t: mixed}> */
    public static function pairs(array $points, array $tags): array
    {
        return array_map(static fn (mixed $r, mixed $t): array => ['r' => is_numeric($r) ? (int) $r : null, 't' => $t], $points, $tags);
    }

    /** Goods' stacks, each with the wear and words it kept. */
    private static function stacks(mixed $goods): array
    {
        $out = [];
        foreach (is_array($goods) && is_array($goods['items'] ?? null) ? $goods['items'] : [] as $it) {
            if (is_array($it) && is_string($it['c'] ?? null) && ($n = LedgerMath::count($it['n'] ?? 0)) > 0) {
                $out[] = ['c' => $it['c'], 'n' => $n] + (is_int($it['r'] ?? null) ? ['r' => $it['r']] : []) + (isset($it['t']) ? ['t' => $it['t']] : []);
            }
        }
        return $out;
    }

    /**
     * One copy's words to compare: as written, and as they travel (CopyTags: what a letter or a trade keeps of
     * them; of a note its title and body, whoever its writer). Null for none.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function words(string $class, mixed $t): array
    {
        if ($t === null) {
            return [null, null];
        }
        $t = json_decode((string) json_encode($t), true);
        $json = static fn (mixed $v): string => (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $eco = Economy::shared();
        $clean = CopyTags::clean($eco->tagRules(), $eco->tagKind($class), $class === CopyTags::NOTE ? LedgerBoxes::packNote($t) : $t, (int) floor(microtime(true) * 1000));
        if ($class === CopyTags::NOTE && is_array($clean)) {
            unset($clean['author']);
        }
        return [$json($t), $clean === null ? null : $json($clean)];
    }
}
