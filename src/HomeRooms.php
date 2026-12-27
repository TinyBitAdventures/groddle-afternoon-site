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
 */
final class HomeRooms
{
    /**
     * PURE: the save's entries with every key right: a key not sent (or not an object) is the stored save's; in one
     * that was sent, only "1" to "99", each an object (a room sent as anything else is the stored one). The same
     * entries when nothing changes, so a save with no such rooms is byte for byte what came.
     *
     * @param array<string, string> $entries
     * @param string $stored the stored save's JSON ('' for none)
     * @return array<string, string>
     */
    public static function carry(array $entries, string $stored): array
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
