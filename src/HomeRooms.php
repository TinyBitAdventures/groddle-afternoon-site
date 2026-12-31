<?php

declare(strict_types=1);

namespace Groddle\Minn;

/**
 * The apartments' and treehouses' rooms past the first of each, as a save carries them (every home its own room,
 * #1746, #1747, Austin 2026-12-23): homes.apartmentRooms and homes.treehouseRooms, {"1": {...}, "2": {...}} by room
 * number (HomeKinds::savedRooms, Quarter's `room`), each shaped as homes.apartment / homes.treehouse; and every model
 * home (own-a-model-home), homes.modelRooms.
 *
 * The game always sends each ({} with none). A save without one is from a tab opened before there were any: its
 * furniture there is not gone, that game only doesn't know of it, so the stored rooms go on in the new save
 * (carry). They are added before the ledger counts the save (MultiplayerSave::write), so nothing in them reads as
 * lost, nor as new the next time.
 *
 * A room is kept whether or not a home with its number is held: what stands in it is the player's, the ledger counts it
 * like any furniture, and nobody else is shown a room whose home is not held (Neighbours::roomsFor).
 *
 * I1366: what a large estate's owner put over its two roof beds (a room's `roofBeds`) goes to everyone who visits, so only
 * the beds and covers the game has are kept (goodRoofBeds); any other is taken out of the save as it comes in.
 */
final class HomeRooms
{
    /** The game's js/roof-beds.js ROOF_BED_LAYOUT, ROOF_BEDS and ROOF_COVERS (tests/roof-beds-i1366.test.js holds them to it). */
    public const ROOF_BED_LAYOUT = 'alakol-large';
    public const ROOF_BEDS = ['roof_1', 'roof_2'];
    public const ROOF_COVERS = ['meadow', 'boards', 'cobbles'];

    /**
     * PURE: the save's entries with every key right: a key not sent (or not an object) is the stored save's; in one
     * that was sent, only "1" to "99", each an object (a room sent as anything else is the stored one). The same
     * entries when nothing changes, so a save with no such rooms is byte for byte what came.
     *
     * When the caller already decoded the incoming and stored playerState arrays (MultiplayerSave::write inside
     * FOR UPDATE), passing them avoids 3 extra full json_decode passes on 700 KB-1.24 MB saves in the common case
     * where every savedRooms key is already clean.
     *
     * @param array<string, string> $entries
     * @param string $stored the stored save's JSON ('' for none)
     * @param array<string, mixed>|null $incomingState optional pre-decoded incoming playerState array
     * @param array<string, mixed>|null $storedState optional pre-decoded stored playerState array
     * @return array<string, string>
     */
    public static function carry(array $entries, string $stored, ?array $incomingState = null, ?array $storedState = null): array
    {
        $raw = $entries['playerState'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return $entries;
        }
        // Only a key sent with something in it is checked, and only one not sent at all while the stored save has something in it goes on.
        $look = array_filter(HomeKinds::savedRooms(), static fn (string $key): bool => str_contains($raw, "\"{$key}\":") ? !str_contains($raw, "\"{$key}\":{}") : self::hasStored($stored, $key));
        if ($look === []) {
            return $entries;
        }
        if ($incomingState !== null && !self::needsCarry($raw, $incomingState, $storedState)) {
            return $entries;
        }
        $kept = array_filter(HomeKinds::savedRooms(), static fn (string $key): bool => self::hasStored($stored, $key)) !== [];
        $state = json_decode($raw, false, 512);
        $homes = $state->systems->features->homes ?? null;
        if (!$homes instanceof \stdClass) {
            return $entries;
        }
        $before = $kept ? self::storedHomes($stored) : null;
        $changed = false;
        foreach (HomeKinds::savedRooms() as $kind => $key) {
            $was = self::clean($kind, $before?->{$key} ?? null, null);
            $now = $homes->{$key} ?? null;
            if ($now instanceof \stdClass) {
                $good = self::clean($kind, $now, $was);
                if (array_keys((array) $good) !== array_keys((array) $now) || array_filter((array) $now, static fn (mixed $r): bool => !$r instanceof \stdClass) !== []) {
                    $homes->{$key} = $good;
                    $changed = true;
                }
                $changed = self::cleanRoofBeds($homes->{$key}) || $changed;
            } elseif ((array) $was !== []) {
                $homes->{$key} = $was;
                $changed = true;
            } elseif (property_exists($homes, $key)) {
                unset($homes->{$key});
                $changed = true;
            }
        }
        if ($changed) {
            $entries['playerState'] = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        return $entries;
    }

    /**
     * PURE fast-path check using already-decoded associative arrays: returns false ONLY when the stdClass path is
     * guaranteed to produce $changed === false, avoiding redundant full json_decode passes on multi-home saves.
     *
     * @param array<string, mixed> $incomingState
     * @param array<string, mixed>|null $storedState
     */
    private static function needsCarry(string $raw, array $incomingState, ?array $storedState): bool
    {
        $homes = $incomingState['systems']['features']['homes'] ?? null;
        if (!is_array($homes) || ($homes !== [] && array_is_list($homes))) {
            return false;
        }
        $storedHomes = is_array($storedState) ? ($storedState['systems']['features']['homes'] ?? null) : null;
        foreach (HomeKinds::savedRooms() as $kind => $key) {
            if (!array_key_exists($key, $homes)) {
                $sRooms = is_array($storedHomes) ? ($storedHomes[$key] ?? null) : null;
                if (is_array($sRooms) && $sRooms !== [] && !array_is_list($sRooms)) {
                    foreach ($sRooms as $sn => $sr) {
                        if (HomeKinds::read($kind . ':' . (string) $sn) !== null && is_array($sr)) {
                            return true;
                        }
                    }
                }
                continue;
            }
            $now = $homes[$key];
            if (!is_array($now)) {
                return true;
            }
            if ($now === []) {
                // Distinguish JSON [] (invalid; must fall back to stdClass carry) from {}.
                if (preg_match('/"' . preg_quote($key, '/') . '"\s*:\s*\[/', $raw) === 1) {
                    return true;
                }
                continue;
            }
            if (array_is_list($now)) {
                return true;
            }
            foreach ($now as $n => $room) {
                if (HomeKinds::read($kind . ':' . (string) $n) === null) {
                    return true;
                }
                if (!is_array($room) || $room === [] || array_is_list($room)) {
                    // Empty array [] could be {} or [] in raw JSON; let the stdClass path verify cleanly.
                    return true;
                }
                if (array_key_exists('roofBeds', $room) && !self::goodRoofBeds($room['roofBeds'], $room['layout'] ?? null)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** PURE: only the rooms "1" to "99" that are objects; one that is not is taken from $was when that has it. */
    private static function clean(string $kind, mixed $rooms, ?\stdClass $was): \stdClass
    {
        $out = new \stdClass();
        foreach ($rooms instanceof \stdClass ? get_object_vars($rooms) : [] as $n => $room) {
            $n = (string) $n;
            if (HomeKinds::read($kind . ':' . $n) === null) {
                continue;
            }
            $room = $room instanceof \stdClass ? $room : ($was?->{$n} ?? null);
            if ($room instanceof \stdClass) {
                $out->{$n} = $room;
            }
        }
        return $out;
    }

    /** PURE: whether a room's `roofBeds` names only beds and covers there are, in the one layout that has them. */
    private static function goodRoofBeds(mixed $beds, mixed $layout): bool
    {
        if ($layout !== self::ROOF_BED_LAYOUT || !is_array($beds) || $beds === []) {
            return false;
        }
        foreach ($beds as $bed => $cover) {
            if (!in_array($bed, self::ROOF_BEDS, true) || !in_array($cover, self::ROOF_COVERS, true)) {
                return false;
            }
        }
        return true;
    }

    /** Takes what is not a bed or a cover out of each room's `roofBeds`. True when anything went. */
    private static function cleanRoofBeds(\stdClass $rooms): bool
    {
        $changed = false;
        foreach (get_object_vars($rooms) as $room) {
            if (!$room instanceof \stdClass || !property_exists($room, 'roofBeds')) {
                continue;
            }
            $beds = $room->roofBeds instanceof \stdClass ? get_object_vars($room->roofBeds) : null;
            if (self::goodRoofBeds($beds, $room->layout ?? null)) {
                continue;
            }
            $kept = array_filter($beds ?? [], static fn (mixed $cover, string|int $bed): bool => self::goodRoofBeds([$bed => $cover], $room->layout ?? null), ARRAY_FILTER_USE_BOTH);
            if ($kept === []) {
                unset($room->roofBeds);
            } else {
                $room->roofBeds = (object) $kept;
            }
            $changed = true;
        }
        return $changed;
    }

    /** Whether a stored save has something in that key: the playerState is JSON text in the save's own JSON, so its quotes are escaped. */
    private static function hasStored(string $stored, string $key): bool
    {
        return preg_match('/' . $key . '\\\\"\s*:\s*\{\s*\\\\"/', $stored) === 1;
    }

    /** The stored save's homes slice, or null. */
    private static function storedHomes(string $stored): ?\stdClass
    {
        $raw = json_decode($stored, false, 64)->entries->playerState ?? null;
        $state = is_string($raw) ? json_decode($raw, false, 512) : null;
        $homes = $state->systems->features->homes ?? null;
        return $homes instanceof \stdClass ? $homes : null;
    }
}
