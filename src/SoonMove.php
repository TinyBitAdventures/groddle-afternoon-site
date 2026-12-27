<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;

/**
 * Austin 2026-12-12: Sabudana Drama Towers' floor 1 is kept for something new (a coffee shop to come; its
 * street JSON's quarter.soon, Quarter::soonOf). It closes with the next update, with no hotfix before it: an
 * apartment bought there before then moves up, once, at deploy (bin/apartment-soon-move.php).
 *
 * Each row of groddle_quarter_lots on a floor marked soon moves to the same door on the next floor up that has it
 * free (the same last two digits: 110 to 210, else 310, else 410), else the lowest free door on the lowest floor
 * above. Only street and
 * lot change: user_id, claimed_at, paid, show_name, lot_name, kind, home_house and tree_style stay. What is in
 * the apartment follows on its own, since none of it names the door: its furniture, balcony gardens and
 * cabinets are the owner's save (systems.features.homes.apartment; LedgerBoxes' APARTMENT_UID_BASE uids,
 * HomeTending's balcony), its keys are groddle_apartment_keys by owner_id, its name plaque is the row's
 * show_name, and the realtime server's apartment is APT_<owner> (its quarter table reloads from the site, and
 * any claim or release sends it the whole table again). Each move writes a groddle_quarter_ops row (kind
 * "moved", op "soonmove-<from street>-<from lot>-<user>") and a letter from nobody to the owner (TEXT).
 *
 * A second run finds nobody on the floor and changes nothing. Without apply it only returns the plan.
 */
final class SoonMove
{
    /** The op's kind (groddle_quarter_ops.kind is varchar(8)). */
    public const KIND = 'moved';

    /** Ours (Austin 2026-12-12), plain, no em-dashes: floor label, tower, door. */
    public const TEXT = '%s of %s is closing for something new, so your apartment has moved to door %d, with everything in it.';

    /** The letter's title in the mailbox (LedgerMail::subject). */
    public const SUBJECT = 'Your apartment has moved';

    /** The letter's words for a move. */
    public static function text(string $floor, string $tower, int $door): string
    {
        return sprintf(self::TEXT, $floor, $tower, $door);
    }

    /** The subject of a letter from nobody with these words, or null when they are not a move's. */
    public static function subject(string $text): ?string
    {
        return preg_match('/^Floor \d+ of .+ is closing for something new, so your apartment has moved to door \d+, with everything in it\.$/', $text) === 1 ? self::SUBJECT : null;
    }

    /**
     * The moves, pure. $areas: HomesMap::placesFrom's areas (each tower's floors in order, a floor kept for
     * something new marked soon). $rows: every held row, [street, lot, user_id]. A row on a soon floor gets
     * `to` (the door it moves to) or null when every floor above is full.
     *
     * @param list<array<string, mixed>> $areas
     * @param list<array<string, mixed>> $rows
     * @return list<array{user: int, from: array{street: string, lot: int, floor: string}, to: ?array{street: string, lot: int, floor: string}, tower: string}>
     */
    public static function plan(array $areas, array $rows): array
    {
        $taken = [];
        foreach ($rows as $r) {
            $taken[(string) $r['street'] . ':' . (int) $r['lot']] = true;
        }
        $out = [];
        foreach ($areas as $area) {
            if (($area['kind'] ?? '') !== 'tower') {
                continue;
            }
            $parts = array_values($area['parts'] ?? []);
            foreach ($parts as $i => $part) {
                if (($part['soon'] ?? false) !== true) {
                    continue;
                }
                $here = array_values(array_filter($rows, static fn (array $r): bool => (string) $r['street'] === $part['street']));
                usort($here, static fn (array $a, array $b): int => (int) $a['lot'] <=> (int) $b['lot']);
                $above = array_values(array_filter(array_slice($parts, $i + 1), static fn (array $p): bool => ($p['soon'] ?? false) !== true));
                foreach ($here as $r) {
                    $to = null;
                    // The same door (its last two digits) on the next floor up that has it free.
                    foreach ($above as $p) {
                        foreach ($p['lots'] as $l) {
                            $lot = (int) $l['lot'];
                            if ($lot % 100 === (int) $r['lot'] % 100 && !isset($taken[$p['street'] . ':' . $lot])) {
                                $to = ['street' => (string) $p['street'], 'lot' => $lot, 'floor' => (string) $p['label']];
                                break 2;
                            }
                        }
                    }
                    // Else the lowest free door on the lowest floor above.
                    foreach ($to === null ? $above : [] as $p) {
                        $free = array_values(array_filter(array_map(static fn (array $l): int => (int) $l['lot'], $p['lots']), static fn (int $lot): bool => !isset($taken[$p['street'] . ':' . $lot])));
                        sort($free);
                        if ($free !== []) {
                            $to = ['street' => (string) $p['street'], 'lot' => $free[0], 'floor' => (string) $p['label']];
                            break;
                        }
                    }
                    if ($to !== null) {
                        $taken[$to['street'] . ':' . $to['lot']] = true;
                    }
                    $out[] = ['user' => (int) $r['user_id'], 'from' => ['street' => (string) $part['street'], 'lot' => (int) $r['lot'], 'floor' => (string) $part['label']], 'to' => $to, 'tower' => (string) $area['name']];
                }
            }
        }
        return $out;
    }

    /**
     * Plans the moves from the database and the built game's street JSON, and with $apply makes them: each in its
     * own transaction, the row moved only if it is still the owner's on that door and the new door still free.
     *
     * @param array{areas: list<array<string, mixed>>} $places HomesMap::placesFrom
     * @return array{apply: bool, soon: list<string>, moves: list<array<string, mixed>>}
     */
    public static function run(Db $db, array $places, bool $apply, ?int $now = null): array
    {
        $now ??= time();
        $soon = [];
        foreach ($places['areas'] ?? [] as $area) {
            if (($area['kind'] ?? '') !== 'tower') {
                continue;
            }
            foreach ($area['parts'] ?? [] as $part) {
                if (($part['soon'] ?? false) === true) {
                    $soon[] = (string) $part['street'];
                }
            }
        }
        if ($soon === []) {
            return ['apply' => $apply, 'soon' => [], 'moves' => []];
        }
        $t = $db->table(Quarter::TABLE);
        $ops = $db->table(Quarter::OPS);
        $mail = $db->table(LedgerMail::TABLE);
        // Every held row: the doors above must be free. Small (one row a home).
        $rows = $db->rows("SELECT street, lot, user_id FROM {$t} ORDER BY street, lot");
        $moves = [];
        foreach (self::plan($places['areas'], $rows) as $m) {
            $op = 'soonmove-' . $m['from']['street'] . '-' . $m['from']['lot'] . '-' . $m['user'];
            $m['op'] = $op;
            $m['letter'] = $m['to'] === null ? '' : self::text($m['from']['floor'], $m['tower'], $m['to']['lot']);
            $m['moved'] = false;
            if ($apply && $m['to'] !== null) {
                $m['moved'] = Ledger::atomically($db, static function () use ($db, $t, $ops, $mail, $m, $op, $now): bool {
                    $mine = $db->value("SELECT user_id FROM {$t} WHERE street = ? AND lot = ? FOR UPDATE", [$m['from']['street'], $m['from']['lot']]);
                    $there = $db->value("SELECT user_id FROM {$t} WHERE street = ? AND lot = ? FOR UPDATE", [$m['to']['street'], $m['to']['lot']]);
                    if ($mine === null || (int) $mine !== $m['user'] || $there !== null) {
                        return false;
                    }
                    $stamp = gmdate('Y-m-d H:i:s', $now);
                    $db->execute("UPDATE {$t} SET street = ?, lot = ? WHERE street = ? AND lot = ? AND user_id = ?", [$m['to']['street'], $m['to']['lot'], $m['from']['street'], $m['from']['lot'], $m['user']]);
                    $db->execute("INSERT INTO {$ops} (op, user_id, kind, street, lot, currants, at) VALUES (?, ?, ?, ?, ?, 0, ?)", [$op, $m['user'], self::KIND, $m['to']['street'], $m['to']['lot'], $stamp]);
                    $db->execute("INSERT INTO {$mail} (id, from_id, to_id, deliver_to, text, class_tsid, count, currants, postage, status, created_at, deliver_at) VALUES (?, 0, ?, ?, ?, '', 0, 0, 0, 'sent', ?, ?)",
                        [bin2hex(random_bytes(8)), $m['user'], $m['user'], $m['letter'], $stamp, $stamp]);
                    return true;
                });
            }
            $moves[] = $m;
        }
        return ['apply' => $apply, 'soon' => $soon, 'moves' => $moves];
    }
}
