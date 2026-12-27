<?php

declare(strict_types=1);

namespace Groddle\Minn;

/**
 * The kinds of home a player can stand in, one row each, as the game's js/home-kinds.js has them (that file says what
 * each field is; its tools/build-home-kinds.mjs writes data/home-kinds.json here and the realtime server's copy).
 * Austin 2026-12-26: "Every house needs a unique key and spaces. Doing something in one house shouldn't affect the
 * other house." So every name, prefix and number that keeps one home apart from the next is read from here, and an
 * unknown kind, or a room a kind does not have (room 0 of a model home), is none: null or '', never another home.
 *
 * A Quarter lot is a holding and no place of its own (it leads to the house), so it has no row: LOT is its kind and
 * the slot it takes, which a model home takes too.
 */
final class HomeKinds
{
    /** A Quarter lot's kind (Quarter::KIND_LOT), and the abode slot of that name. */
    public const LOT = 'lot';

    /** The two kinds the rules name: the house (its back yard a place of its own), and an apartment (whose garden is a balcony or a root cellar). */
    public const HOUSE = 'house';
    public const APARTMENT = 'apartment';

    /** Letters the site keeps a garden's yard in (HomeTending's `yard` column is 8 wide), where its name is longer. */
    private const SHORT_YARDS = ['bog_cellar' => 'cellar'];

    /** @return array<string, mixed> data/home-kinds.json. Without it no home can be told from another, so nothing goes on. */
    private static function table(): array
    {
        static $table = null;
        if ($table === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/home-kinds.json'), true);
            if (!is_array($json['kinds'] ?? null) || !is_int($json['roomMax'] ?? null) || !is_int($json['roomBoxes'] ?? null)) {
                throw new \RuntimeException('data/home-kinds.json can not be read.');
            }
            $table = $json;
        }
        return $table;
    }

    /** @return array<string, array<string, mixed>> every kind's row */
    public static function rows(): array
    {
        return self::table()['kinds'];
    }

    /** A kind's row, or null. @return array<string, mixed>|null */
    public static function row(string $kind): ?array
    {
        return self::rows()[$kind] ?? null;
    }

    /** The highest room number a home may have. */
    public static function roomMax(): int
    {
        return self::table()['roomMax'];
    }

    /** Whether $n is a room of $kind: from its first room to the last; 0 for a kind with no rooms. */
    public static function isRoom(string $kind, int $n): bool
    {
        $r = self::row($kind);
        return $r !== null && ($r['rooms'] ? $n >= $r['firstRoom'] && $n <= self::roomMax() : $n === 0);
    }

    /** The kinds whose homes have room numbers: apartment, treehouse, model. @return list<string> */
    public static function roomKinds(): array
    {
        return array_keys(array_filter(self::rows(), static fn (array $r): bool => $r['rooms']));
    }

    /** Where a save keeps the homes past the first (all of them for a model home), by kind: homes.<key>.<room>. @return array<string, string> */
    public static function savedRooms(): array
    {
        return array_filter(array_map(static fn (array $r): string => $r['savedRooms'], self::rows()));
    }

    /** That home's slice of a save's homes (homes.apartment, homes.apartmentRooms.1, homes.modelRooms.1), or null. */
    public static function savedRoom(?object $homes, string $kind, int $room): ?object
    {
        if ($homes === null || !self::isRoom($kind, $room)) {
            return null;
        }
        $r = self::row($kind);
        $row = $room === 0 ? ($homes->{$r['saved']} ?? null) : ($homes->{$r['savedRooms']}->{(string) $room} ?? null);
        return is_object($row) ? $row : null;
    }

    /** A home's place name: "house", "apartment", "apartment:1", "model:1"; '' for none. */
    public static function placeOf(string $kind, int $room = 0): string
    {
        return self::isRoom($kind, $room) ? $kind . ($room > 0 ? ':' . $room : '') : '';
    }

    /** placeOf read back, or null for anything else. @return array{kind: string, room: int}|null */
    public static function read(mixed $place): ?array
    {
        if (!is_string($place) || preg_match('/^([a-z]+)(?::([1-9][0-9]?))?$/D', $place, $m) !== 1) {
            return null;
        }
        $room = (int) ($m[2] ?? 0);
        return self::isRoom($m[1], $room) ? ['kind' => $m[1], 'room' => $room] : null;
    }

    /** What the player's words call a kind ("estate"), or 'home'. */
    public static function noun(string $kind): string
    {
        return $kind === self::LOT ? 'Quarter lot' : (self::row($kind)['noun'] ?? 'home');
    }

    /** The same with its article ("an estate", "a Quarter lot"). */
    public static function aNoun(string $kind): string
    {
        $noun = self::noun($kind);
        return (preg_match('/^[aeiou]/i', $noun) === 1 ? 'an ' : 'a ') . $noun;
    }

    /** The abode slot a holding of that kind takes ("lot" for a Quarter lot and a model home), or '' for no such kind. */
    public static function slotOf(string $kind): string
    {
        return $kind === self::LOT ? self::LOT : (self::row($kind)['slot'] ?? '');
    }

    /**
     * What giving up a home of that kind brings back of what was paid: its share, whole currants. A Quarter lot's is
     * pols_sellHouse's (Quarter::SELL_BACK_NUM / SELL_BACK_DEN); null for no such kind.
     */
    public static function sellBack(string $kind, int $paid): ?int
    {
        $share = $kind === self::LOT ? [Quarter::SELL_BACK_NUM, Quarter::SELL_BACK_DEN] : (self::row($kind)['sellBack'] ?? null);
        return $share === null ? null : ($paid > 0 ? intdiv($paid * $share[0], $share[1]) : 0);
    }

    /**
     * The home with a room number a street of the realtime server's is, as the site is told it ("APT-7", "APT-7-1",
     * "MODEL-7-1": drops.go dropSiteStreet), or null for any other street, the house's among them.
     *
     * @return array{owner: int, kind: string, room: int}|null
     */
    public static function ofStreet(string $street): ?array
    {
        if (preg_match('/^([A-Z]+)-([1-9][0-9]{0,17})(?:-([1-9][0-9]?))?$/D', $street, $m) !== 1) {
            return null;
        }
        $room = (int) ($m[3] ?? 0);
        foreach (self::rows() as $kind => $r) {
            if ($r['rooms'] && $r['realtime'] === $m[1] . '_') {
                return self::isRoom($kind, $room) ? ['owner' => (int) $m[2], 'kind' => $kind, 'room' => $room] : null;
            }
        }
        return null;
    }

    // —— Gardens (HomeTending) ——

    /** The garden a yard's name names ("back", "balcony:1", "model:2"), or null. @return array{kind: string, yard: string, room: int}|null */
    public static function readYard(string $yard): ?array
    {
        if (preg_match('/^([a-z_]+)(?::([1-9][0-9]?))?$/D', $yard, $m) !== 1) {
            return null;
        }
        $room = (int) ($m[2] ?? 0);
        foreach (self::rows() as $kind => $r) {
            if (isset($r['yards'][$m[1]])) {
                return self::isRoom($kind, $room) ? ['kind' => $kind, 'yard' => $m[1], 'room' => $room] : null;
            }
        }
        return null;
    }

    /** A yard's name as the site keeps it, in 8 letters: a further home's by its letter and room ("balcony:2" is "p2"), any other as it is. */
    public static function yardKept(string $yard): string
    {
        $at = self::readYard($yard);
        return $at !== null && $at['room'] > 0 ? self::rows()[$at['kind']]['yards'][$at['yard']] . $at['room'] : (self::SHORT_YARDS[$yard] ?? $yard);
    }

    /** yardKept read back. */
    public static function yardNamed(string $kept): string
    {
        if (preg_match('/^([a-z])([1-9][0-9]?)$/D', $kept, $m) === 1) {
            foreach (self::rows() as $kind => $r) {
                $yard = $r['rooms'] ? array_search($m[1], $r['yards'], true) : false;
                if ($yard !== false) {
                    return $yard . ':' . $m[2];
                }
            }
        }
        return array_search($kept, self::SHORT_YARDS, true) ?: $kept;
    }

    // —— Animals, trees and nodes (HomeYard) ——

    /** What names a thing in that home ("t:", "m1:"), or null for none. */
    public static function things(string $kind, int $room): ?string
    {
        return self::isRoom($kind, $room) ? self::rows()[$kind]['things'] . ($room > 0 ? $room : '') . ':' : null;
    }

    /** The home a thing's id names ("m1:a3"), or null for one with no home's prefix. @return array{kind: string, room: int}|null */
    public static function ofThing(string $id): ?array
    {
        if (preg_match('/^([a-z])([1-9][0-9]?)?:/', $id, $m) !== 1) {
            return null;
        }
        $kind = array_search($m[1], array_map(static fn (array $r): string => $r['things'], self::rows()), true);
        $room = (int) ($m[2] ?? 0);
        return is_string($kind) && self::isRoom($kind, $room) ? ['kind' => $kind, 'room' => $room] : null;
    }

    /** The save's key for that home's world ("RH_HOME_MODEL_1"), or null for none. */
    public static function scene(string $kind, int $room): ?string
    {
        return self::isRoom($kind, $room) ? self::rows()[$kind]['scene'] . ($room > 0 ? '_' . $room : '') : null;
    }

    // —— Cabinets (LedgerBoxes) ——

    /** The number of piece $id's cabinet in that home, or 0 for no such home. */
    public static function boxOf(string $kind, int $room, int $id): int
    {
        return self::isRoom($kind, $room) && self::rows()[$kind]['rooms'] ? self::rows()[$kind]['boxes'] + $room * self::table()['roomBoxes'] + $id : 0;
    }

    /**
     * boxOf read back: the home and its piece, null for a number under every such home's (the house's and the
     * Tower's), and kind '' for one that is in no home at all.
     *
     * @return array{kind: string, room: int, id: int}|null
     */
    public static function readBox(int $uid): ?array
    {
        $each = self::table()['roomBoxes'];
        $first = PHP_INT_MAX;
        foreach (self::rows() as $kind => $r) {
            if (!$r['rooms']) {
                continue;
            }
            $first = min($first, $r['boxes']);
            $room = intdiv($uid - $r['boxes'], $each);
            if ($uid >= $r['boxes'] && self::isRoom($kind, $room)) {
                return ['kind' => $kind, 'room' => $room, 'id' => ($uid - $r['boxes']) % $each];
            }
        }
        return $uid < $first ? null : ['kind' => '', 'room' => 0, 'id' => 0];
    }
}
