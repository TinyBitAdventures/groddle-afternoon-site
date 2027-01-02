<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Json;
use Minn\RestError;

/**
 * I1278: a piece of furniture sent to another floor of the same house or Tower, with everything still inside
 * (the game's js/home-piece-floor.js). Glitch's floors were one location, so a full cabinet was dragged from one
 * to the next (main.js doFurnitureMove 7051-7106) and only picking it up asked for it to be empty
 * (bag_furniture_cabinet.js canPickup 446-450). Each floor is a room of its own here, so the row goes over.
 *
 * What a cabinet or a box holds is its owner's save's, and others reach it there: a key-holder in a cabinet, a
 * buyer in a Storage Display Box (LedgerBoxes). Both lock the owner's save row first, and so does this, so the
 * whole move is one step for them: before it they find the piece on its floor, after it they do not.
 *
 *   POST groddle/v1/homes/pieces/floor  {"op":"hpf-<16 hex>","writer":"<page>","from":"house","to":"house:1","id":5,"class":"bag_furniture_cabinet","x":320}
 *        200 {"status":"moved","op","from","to","id":<its id there>,"x","again"?} | 409 groddle_piece_* with the words
 *   I1672, several picked pieces: "pieces":[{"id","class","x"},…] in place of id, class and x
 *        200 {"status":"moved","op","from","to","pieces":[{"id","now","x"}],"stayed":[{"id","why","text"}],"again"?}
 *
 * - The page saves first, then asks: the row moved is the stored save's, never a page's word for what is in it.
 *   Only the page that holds the save may ask (writer), so a second tab with an older copy moves nothing.
 * - An op settles once (groddle_home_box_ops, kind "floor"): asked again it answers as it did, so a lost answer
 *   is asked for again. The page then moves its own row the same way; should a save of it from just before land
 *   in between, the piece is back on its old floor in that whole save, in one place either way.
 * - Nothing may be waiting on it: a box that sells or has currants on it, a piece listed for sale, one with others
 *   standing on it, and (the page asks its side again, then once more) a buy or a key-holder's move its save has
 *   not applied. The row keeps the number it had (`was`), so a move settled in that gap still finds it (catchUp).
 */
final class HomePieceFloor
{
    public const KIND = 'floor';
    public const OP_RE = '/^hpf-[0-9a-f]{16}$/';

    /** config_base.js home_limits MAX_FLOORS (the game's js/home-floors.js): the ground floor and two above. */
    public const HOUSE_FLOORS = 3;

    /** Moves an hour (ours): each one writes the whole save. */
    public const HOURLY = 240;

    /** Pieces in one ask (I1672). */
    public const MOST = 200;

    /** Never sent: a Door is the way between two floors, a closet is built in, a Light Switch is always ready in storage. */
    public const FIXED = ['furniture_door', 'bag_cabinet_estate', 'furniture_light_switch'];

    // Ours, as the game says them (js/home-piece-floor.js FLOOR_MOVE_TEXT).
    public const TEXT_GONE = 'That piece is not on this floor any more.';
    public const TEXT_NO_FLOOR = 'There is no such floor.';
    public const TEXT_FIXED = 'That stays on its own floor.';
    public const TEXT_ON_IT = 'Take the things standing on it off first.';
    public const TEXT_YARD = 'Bring it inside first.';
    public const TEXT_SELLING = 'Stop selling what is in it first.';
    public const TEXT_COLLECT = 'Collect its currants first.';
    public const TEXT_LISTED = 'It is up for sale. Take it off sale first.';
    public const TEXT_BUSY = 'Somebody just used it. Try again in a moment.';
    public const TEXT_ELSEWHERE = 'Your game is open in another window.';

    /** A floor's name read: ['tower' => bool, 'floor' => int], or null. */
    public static function place(mixed $name): ?array
    {
        if (!is_string($name) || preg_match('/^(house|tower)(?::(\d))?$/', $name, $m) !== 1) {
            return null;
        }
        $n = isset($m[2]) ? (int) $m[2] : 0;
        if (isset($m[2]) && $m[1] === 'house' && $n === 0) {
            return null; // the ground floor is "house"
        }
        return $n < ($m[1] === 'tower' ? LedgerBoxes::TOWER_FLOORS : self::HOUSE_FLOORS) ? ['tower' => $m[1] === 'tower', 'floor' => $n] : null;
    }

    /** The number others know a piece on that floor by (LedgerBoxes::place), 0 on a house's upper floors: nobody reaches those. */
    public static function uid(array $place, int $id): int
    {
        return $place['tower'] ? LedgerBoxes::towerUid($place['floor'], $id) : ($place['floor'] === 0 ? $id : 0);
    }

    /** A floor's saved room, or null where there is none. */
    public static function room(\stdClass $state, array $place): ?\stdClass
    {
        $homes = $state->systems->features->homes ?? null;
        if (!$homes instanceof \stdClass) {
            return null;
        }
        if ($place['tower']) {
            $tower = $state->systems->features->{'home-tower'} ?? null;
            $up = $tower instanceof \stdClass && ($tower->built ?? false) === true && $place['floor'] < (int) ($tower->floors ?? 0);
            $room = $up && is_array($homes->towerDecor ?? null) ? ($homes->towerDecor[$place['floor']] ?? null) : null;
        } elseif ($place['floor'] === 0) {
            $room = $homes->decor ?? null;
        } else {
            $upper = ($homes->floors ?? null) instanceof \stdClass ? ($homes->floors->upper ?? null) : null;
            $room = is_array($upper) ? ($upper[$place['floor'] - 1] ?? null) : null;
        }
        return $room instanceof \stdClass ? $room : null;
    }

    /**
     * The move of one piece, in the caller's transaction (Ledger::atomically). Refuses by throwing, before anything is written.
     *
     * @return array{status: string, op: string, from: string, to: string, id: int, x: int, again?: bool}
     */
    public static function move(Db $db, Ledger $ledger, int $owner, string $op, string $writer, string $from, string $to, int $id, string $class, int $x, int $now): array
    {
        $res = self::send($db, $ledger, $owner, $op, $writer, $from, $to, [['id' => $id, 'class' => $class, 'x' => $x]], $now, false);
        $done = $res['pieces'][0];
        return ['status' => 'moved', 'op' => $op, 'from' => $from, 'to' => $to, 'id' => $done['now'], 'x' => $done['x']] + (isset($res['again']) ? ['again' => true] : []);
    }

    /**
     * I1672: several picked pieces in one write of the save. One that has to stay (TEXT_*) stays and is told in
     * `stayed`; with nothing left to go it refuses as one piece does. One somebody is using just now holds back
     * the lot: the page hears of that use, saves and asks again.
     *
     * @param list<array{id: int, class: string, x: int}> $pieces
     * @return array{status: string, op: string, from: string, to: string, pieces: list<array{id: int, now: int, x: int}>, stayed: list<array{id: int, why: string, text: string}>, again?: bool}
     */
    public static function moveAll(Db $db, Ledger $ledger, int $owner, string $op, string $writer, string $from, string $to, array $pieces, int $now): array
    {
        return self::send($db, $ledger, $owner, $op, $writer, $from, $to, $pieces, $now, true);
    }

    /**
     * The one write behind move and moveAll.
     *
     * @param list<array{id: int, class: string, x: int}> $pieces
     */
    private static function send(Db $db, Ledger $ledger, int $owner, string $op, string $writer, string $from, string $to, array $pieces, int $now, bool $many): array
    {
        $refuse = static fn (string $why, string $text): RestError => new RestError('groddle_piece_' . $why, $text, 409);
        $table = $db->table(MultiplayerSave::TABLE);
        // The save row first, as a save write, a buyer and a key-holder take it: they wait here in turn.
        $row = $db->row("SELECT data, version, writer FROM {$table} WHERE user_id = ? FOR UPDATE", [$owner]);
        $ops = $db->table(LedgerBoxes::OPS);
        $ids = array_column($pieces, 'id');
        $had = $db->row("SELECT owner_id, kind, n, tags FROM {$ops} WHERE op = ? FOR UPDATE", [$op]);
        if ($had !== null) {
            $at = json_decode((string) $had['tags'], true);
            $same = (int) $had['owner_id'] === $owner && $had['kind'] === self::KIND && is_array($at) && $at['from'] === $from && $at['to'] === $to
                && ($many ? ($at['ids'] ?? null) === $ids : ($at['id'] ?? null) === $ids[0]);
            if (!$same) {
                throw $refuse('gone', self::TEXT_GONE);
            }
            return ['status' => 'moved', 'op' => $op, 'from' => $from, 'to' => $to,
                'pieces' => $many ? $at['pieces'] : [['id' => $ids[0], 'now' => (int) $had['n'], 'x' => (int) $at['x']]], 'stayed' => $many ? $at['stayed'] : [], 'again' => true];
        }
        $a = self::place($from);
        $b = self::place($to);
        if ($a === null || $b === null || $a['tower'] !== $b['tower'] || $a['floor'] === $b['floor']) {
            throw $refuse('floor', self::TEXT_NO_FLOOR);
        }
        if ($row !== null && (string) $row['writer'] !== '' && (string) $row['writer'] !== $writer) {
            throw $refuse('elsewhere', self::TEXT_ELSEWHERE);
        }
        $save = $row === null ? null : SaveShape::decode((string) $row['data']);
        $entries = $save === null ? [] : (array) $save->entries;
        $raw = $entries['playerState'] ?? null;
        $state = is_string($raw) && $raw !== '' ? json_decode($raw, false) : null;
        if (!$state instanceof \stdClass) {
            throw $refuse('gone', self::TEXT_GONE);
        }
        $here = self::room($state, $a);
        $there = self::room($state, $b);
        if ($there === null) {
            throw $refuse('floor', self::TEXT_NO_FLOOR);
        }
        $placed = $here !== null && is_array($here->placed ?? null) ? $here->placed : [];
        $others = is_array($there->placed ?? null) ? $there->placed : [];
        $top = 0;
        $z = 0;
        foreach ($others as $r) {
            $top = max($top, $r instanceof \stdClass ? (int) ($r->id ?? 0) : 0);
            $z = max($z, $r instanceof \stdClass ? (int) ($r->z ?? 0) : 0);
        }
        // home-decor.js interiorWidth: a segment is 150 wide; a Tower floor's room is one size. The game fits it on the floor.
        $width = $b['tower'] ? 1178 : 150 * max(6, min(20, (int) (($state->systems->features->homes->decor ?? null)?->wallSegments ?? 7)));
        $done = [];
        $stayed = [];
        $last = null;
        $uid = 0;
        foreach ($pieces as $ask) {
            $id = $ask['id'];
            $uid = self::uid($a, $id);
            try {
                $piece = self::ready($db, $owner, $placed, $uid, $id, $ask['class']);
                $newId = max($top + 1, (int) ($there->nextId ?? 1), 1);
                if ($newId >= LedgerBoxes::TOWER_UID_BASE) {
                    throw $refuse('floor', self::TEXT_NO_FLOOR); // past what a box's number can say
                }
            } catch (RestError $e) {
                if (!$many || $e->errorCode === 'groddle_piece_busy') {
                    throw $e;
                }
                $last = $e;
                $stayed[] = ['id' => $id, 'why' => substr($e->errorCode, strlen('groddle_piece_')), 'text' => $e->getMessage()];
                continue;
            }
            $x = max(0, min($width, $ask['x']));
            // Where it stood on this floor goes; what it is and what it holds stays, untouched.
            foreach (['plat', 'side', 'builtInShelf', 'over', 'sink', 'fg', 'was'] as $k) {
                unset($piece->{$k});
            }
            $piece->id = $newId;
            $piece->x = $x;
            $piece->on = null;
            $piece->z = ++$z;
            if ($uid > 0) {
                $piece->was = $uid;
            }
            $placed = array_values(array_filter($placed, static fn (mixed $r): bool => $r !== $piece));
            $others[] = $piece;
            $top = $newId;
            $there->nextId = $newId + 1;
            $done[] = ['id' => $id, 'now' => $newId, 'x' => $x];
        }
        if ($done === []) {
            throw $last ?? $refuse('gone', self::TEXT_GONE);
        }
        $here->placed = $placed;
        $there->placed = $others;
        $entries['playerState'] = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        // The page keeps the save (its writer and its count of writes stay), so its next write goes in as ever.
        $db->execute("UPDATE {$table} SET data = ?, level = ?, version = version + 1, updated_at = ? WHERE user_id = ? AND version = ?", [SaveShape::encode(SaveShape::with($save, $entries)), MultiplayerSave::levelOf($entries), $stamp, $owner, (int) $row['version']]);
        $tags = ['from' => $from, 'to' => $to] + ($many ? ['ids' => $ids, 'pieces' => $done, 'stayed' => $stayed] : ['id' => $ids[0], 'x' => $done[0]['x']]);
        $db->execute("INSERT INTO {$ops} (op, owner_id, actor_id, uid, kind, class_tsid, n, price, slot, tags, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 0, -1, ?, ?)",
            [$op, $owner, $owner, $many ? 0 : $uid, self::KIND, $pieces[0]['class'], $many ? count($done) : $done[0]['now'], Json::encode($tags), $stamp]);
        $ledger->log($owner, 'floor', ['op' => $op, 'class' => $pieces[0]['class'], 'from' => $from, 'to' => $to] + ($many ? ['pieces' => $done] : ['id' => $ids[0], 'now' => $done[0]['now']]), $now);
        return ['status' => 'moved', 'op' => $op, 'from' => $from, 'to' => $to, 'pieces' => $done, 'stayed' => $stayed];
    }

    /** The piece as it stands in `$placed`, when it may go now; else its refusal is thrown. */
    private static function ready(Db $db, int $owner, array $placed, int $uid, int $id, string $class): \stdClass
    {
        $refuse = static fn (string $why, string $text): RestError => new RestError('groddle_piece_' . $why, $text, 409);
        $piece = null;
        $loaded = false;
        foreach ($placed as $r) {
            if (!$r instanceof \stdClass) {
                continue;
            }
            if ((int) ($r->id ?? 0) === $id) {
                if ($piece !== null) {
                    throw $refuse('gone', self::TEXT_GONE); // two of one number: no telling which
                }
                $piece = $r;
            } elseif ((int) ($r->on ?? 0) === $id) {
                $loaded = true;
            }
        }
        if ($piece === null || (string) ($piece->classTsid ?? '') !== $class) {
            throw $refuse('gone', self::TEXT_GONE);
        }
        if (in_array($class, self::FIXED, true)) {
            throw $refuse('fixed', self::TEXT_FIXED);
        }
        if (($piece->yard ?? false) === true) {
            throw $refuse('yard', self::TEXT_YARD);
        }
        if ($loaded) {
            throw $refuse('on_it', self::TEXT_ON_IT);
        }
        if ($uid > 0) {
            $box = $db->row('SELECT selling, income FROM ' . $db->table(LedgerBoxes::TABLE) . ' WHERE owner_id = ? AND uid = ? FOR UPDATE', [$owner, $uid]);
            if ($box !== null && (int) $box['selling'] === 1) {
                throw $refuse('selling', self::TEXT_SELLING);
            }
            if ($box !== null && (int) $box['income'] > 0) {
                throw $refuse('collect', self::TEXT_COLLECT);
            }
            if ($db->value('SELECT 1 FROM ' . $db->table(LedgerFurniture::TABLE) . " WHERE owner_id = ? AND uid = ? AND status = 'listed'", [$owner, $uid]) !== null) {
                throw $refuse('listed', self::TEXT_LISTED);
            }
            if (LedgerBoxes::pending($db, $owner, $uid) !== []) {
                throw $refuse('busy', self::TEXT_BUSY);
            }
        }
        return $piece;
    }

    /** The row a piece sent on from number $uid is now (its `was`), on any floor of the house or the Tower; null for none. */
    public static function sentOn(\stdClass $state, int $uid): ?\stdClass
    {
        if ($uid <= 0) {
            return null;
        }
        $places = [];
        for ($f = 0; $f < self::HOUSE_FLOORS; $f++) {
            $places[] = ['tower' => false, 'floor' => $f];
        }
        for ($f = 0; $f < LedgerBoxes::TOWER_FLOORS; $f++) {
            $places[] = ['tower' => true, 'floor' => $f];
        }
        foreach ($places as $p) {
            foreach (self::room($state, $p)?->placed ?? [] as $r) {
                if ($r instanceof \stdClass && (int) ($r->was ?? 0) === $uid) {
                    return $r;
                }
            }
        }
        return null;
    }
}
