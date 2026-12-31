<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Json;
use Minn\RestError;

/**
 * I1307: every piece of one kind and style in a room changes to another style at once, paid for in one step
 * (the game's js/furniture-style-group.js). Glitch changed one piece at a time (inc_furniture.js
 * furniture_upgrade_purchase 737-785); the group is ours.
 *
 *   POST groddle/v1/homes/pieces/style  {"op":"hps-<16 hex>","writer":"<page>","at":"house","class":"bag_furniture_sdb","style":"127","ids":[3,4,9],"cost":30000}
 *        200 {"status":"styled","op","at","style","ids","cost","again"?} | 409 groddle_style_* with the words
 *
 * - The site prices it, never the page: a paid style's price (data/hall-furniture.json, written from the game's own
 *   list) for each piece that has not worn it before (its upgradeHistory), as js/furniture-upgrades.js pieceOwns has
 *   it. A cost the page shows that is not the site's is refused, so nobody pays more than the button said.
 * - All or none: the pieces and the purse are one write of the save, under its row lock. A piece that is gone, up
 *   for sale or wears the style already refuses the lot, with nothing paid.
 * - An op settles once (groddle_home_box_ops, kind "style"): asked again after a lost answer it answers as it did,
 *   and a piece it paid for has the style in its history, so no later op can charge for it again.
 * - When something is to pay, the ledger settles the debit once under the op (LedgerProject::settle, groddle_trades)
 *   and the op is listed in the saved trade slice's applied list, so the currants leave the authoritative ledger at
 *   once and are never counted twice on save or load.
 * Free changes need none of this (the page's own save is one write); the page asks only when something is to pay.
 */
final class HomePieceStyle
{
    public const KIND = 'style';
    public const OP_RE = '/^hps-[0-9a-f]{16}$/';

    /** Pieces at once, and asks an hour (ours): each one writes the whole save. */
    public const MOST = 400;
    public const HOURLY = 120;

    // Ours, as the game says them (js/furniture-style-group.js STYLE_GROUP_TEXT).
    public const TEXT_GONE = 'Some of those pieces have changed. Try again.';
    public const TEXT_PRICE = 'The price has changed. Try again.';
    public const TEXT_SHORT = "You don't have enough currants.";
    public const TEXT_LISTED = 'One of them is up for sale. Take it off sale first.';
    public const TEXT_ELSEWHERE = 'Your game is open in another window.';

    /** What a paid style costs in currants on a piece that has not worn it, or null for one the site does not price. */
    public static function price(string $class, string $style): ?int
    {
        static $prices = null;
        if ($prices === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/hall-furniture.json'), true);
            $prices = is_array($json['prices'] ?? null) ? $json['prices'] : [];
        }
        $n = $prices[$class][$style] ?? null;
        return is_int($n) && $n > 0 ? $n : null;
    }

    /** The saved room a place name means: a house or Tower floor ("house:1", "tower:0"), or a home of any other kind ("apartment:1"). */
    public static function room(\stdClass $state, string $at): ?\stdClass
    {
        $floor = HomePieceFloor::place($at);
        if ($floor !== null) {
            return HomePieceFloor::room($state, $floor);
        }
        $home = HomeKinds::read($at);
        $homes = $state->systems->features->homes ?? null;
        $room = $home === null || $home['kind'] === HomeKinds::HOUSE || !is_object($homes) ? null : HomeKinds::savedRoom($homes, $home['kind'], $home['room']);
        return $room instanceof \stdClass ? $room : null;
    }

    /** Whether a piece has worn a style before (the game's pieceOwns). */
    private static function owns(\stdClass $piece, string $style): bool
    {
        foreach (is_array($piece->upgradeHistory ?? null) ? $piece->upgradeHistory : [] as $h) {
            if ($h instanceof \stdClass && (string) ($h->to ?? '') === $style) {
                return true;
            }
        }
        return false;
    }

    /**
     * The change, in the caller's transaction (Ledger::atomically). Refuses by throwing, before anything is written.
     *
     * @param list<int> $ids
     * @return array{status: string, op: string, at: string, style: string, ids: list<int>, cost: int, again?: bool}
     */
    public static function change(Seams $minn, Ledger $ledger, int $owner, string $op, string $writer, string $at, string $class, string $style, array $ids, int $cost, int $now): array
    {
        $db = $minn->db;
        $refuse = static fn (string $why, string $text): RestError => new RestError('groddle_style_' . $why, $text, 409);
        $ids = array_values(array_unique($ids));
        sort($ids);
        $table = $db->table(MultiplayerSave::TABLE);
        // The save row first, as every other hand on it takes it (HomePieceFloor::move).
        $row = $db->row("SELECT data, version, writer FROM {$table} WHERE user_id = ? FOR UPDATE", [$owner]);
        $ops = $db->table(LedgerBoxes::OPS);
        $had = $db->row("SELECT owner_id, kind, class_tsid, price, tags FROM {$ops} WHERE op = ? FOR UPDATE", [$op]);
        if ($had !== null) {
            $was = json_decode((string) $had['tags'], true);
            if ((int) $had['owner_id'] !== $owner || $had['kind'] !== self::KIND || $had['class_tsid'] !== $class || !is_array($was) || $was['at'] !== $at || $was['style'] !== $style || $was['ids'] !== $ids) {
                throw $refuse('gone', self::TEXT_GONE);
            }
            return ['status' => 'styled', 'op' => $op, 'at' => $at, 'style' => $style, 'ids' => $ids, 'cost' => (int) $had['price'], 'again' => true];
        }
        if ($row !== null && (string) $row['writer'] !== '' && (string) $row['writer'] !== $writer) {
            throw $refuse('elsewhere', self::TEXT_ELSEWHERE);
        }
        $save = $row === null ? null : SaveShape::decode((string) $row['data']);
        $entries = $save === null ? [] : (array) $save->entries;
        $raw = $entries['playerState'] ?? null;
        $state = is_string($raw) && $raw !== '' ? json_decode($raw, false) : null;
        $room = $state instanceof \stdClass ? self::room($state, $at) : null;
        if ($room === null || !is_array($room->placed ?? null) || !($state->player ?? null) instanceof \stdClass) {
            throw $refuse('gone', self::TEXT_GONE);
        }
        $price = self::price($class, $style);
        if ($price === null) {
            throw $refuse('price', self::TEXT_PRICE);
        }
        $pieces = [];
        foreach ($room->placed as $r) {
            if (!$r instanceof \stdClass || !in_array($id = (int) ($r->id ?? 0), $ids, true)) {
                continue;
            }
            if (isset($pieces[$id]) || (string) ($r->classTsid ?? '') !== $class || (string) ($r->upgradeId ?? '') === $style) {
                throw $refuse('gone', self::TEXT_GONE);
            }
            $pieces[$id] = $r;
        }
        if (count($pieces) !== count($ids)) {
            throw $refuse('gone', self::TEXT_GONE);
        }
        $due = $price * count(array_filter($pieces, static fn (\stdClass $r): bool => !self::owns($r, $style)));
        if ($due !== $cost) {
            throw $refuse('price', self::TEXT_PRICE);
        }
        $purse = $state->player->currants ?? 0;
        $purse = is_int($purse) || is_float($purse) ? (int) $purse : 0;
        if ($purse < $due) {
            throw $refuse('short', self::TEXT_SHORT);
        }
        $floor = HomePieceFloor::place($at);
        if ($floor !== null) {
            $uids = array_values(array_filter(array_map(static fn (int $id): int => HomePieceFloor::uid($floor, $id), $ids)));
            $marks = implode(',', array_fill(0, count($uids), '?'));
            if ($uids !== [] && $db->value('SELECT 1 FROM ' . $db->table(LedgerFurniture::TABLE) . " WHERE owner_id = ? AND status = 'listed' AND uid IN ({$marks}) LIMIT 1", [$owner, ...$uids]) !== null) {
                throw $refuse('listed', self::TEXT_LISTED);
            }
        }
        if ($due > 0) {
            if ($ledger->lock($owner, $now)['currants'] < $due) {
                throw $refuse('short', self::TEXT_SHORT);
            }
            $paid = (new LedgerProject($minn))->settle($op, $owner, ['items' => [], 'currants' => $due], ['items' => [], 'currants' => 0], $now);
            if ($paid['status'] !== 'settled') {
                throw $refuse('short', self::TEXT_SHORT);
            }
            if (!($state->systems ?? null) instanceof \stdClass) {
                $state->systems = new \stdClass();
            }
            if (!($state->systems->features ?? null) instanceof \stdClass) {
                $state->systems->features = new \stdClass();
            }
            $sliceId = LedgerMath::TRADE_SLICE;
            if (!($state->systems->features->{$sliceId} ?? null) instanceof \stdClass) {
                $state->systems->features->{$sliceId} = new \stdClass();
            }
            $slice = $state->systems->features->{$sliceId};
            $applied = is_array($slice->applied ?? null) ? $slice->applied : [];
            if (!in_array($op, $applied, true)) {
                $applied[] = $op;
            }
            $slice->applied = array_values(array_slice($applied, -LedgerMath::APPLIED_KEEP));
        }
        foreach ($pieces as $r) {
            $history = is_array($r->upgradeHistory ?? null) ? $r->upgradeHistory : [];
            $history[] = (object) ['from' => (string) ($r->upgradeId ?? '') ?: '0', 'to' => $style, 'when' => $now];
            $r->upgradeHistory = $history;
            $r->upgradeId = $style;
        }
        $state->player->currants = $purse - $due;
        $entries['playerState'] = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        // The page keeps the save (its writer and its count of writes stay), so its next write goes in as ever.
        $db->execute("UPDATE {$table} SET data = ?, level = ?, version = version + 1, updated_at = ? WHERE user_id = ? AND version = ?", [SaveShape::encode(SaveShape::with($save, $entries)), MultiplayerSave::levelOf($entries), $stamp, $owner, (int) $row['version']]);
        $db->execute("INSERT INTO {$ops} (op, owner_id, actor_id, uid, kind, class_tsid, n, price, slot, tags, created_at) VALUES (?, ?, ?, 0, ?, ?, ?, ?, -1, ?, ?)",
            [$op, $owner, $owner, self::KIND, $class, count($ids), $due, Json::encode(['at' => $at, 'style' => $style, 'ids' => $ids]), $stamp]);
        $ledger->log($owner, 'style', ['op' => $op, 'class' => $class, 'style' => $style, 'at' => $at, 'n' => count($ids), 'cost' => $due], $now);
        return ['status' => 'styled', 'op' => $op, 'at' => $at, 'style' => $style, 'ids' => $ids, 'cost' => $due];
    }
}
