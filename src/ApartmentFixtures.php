<?php

declare(strict_types=1);

namespace Groddle\Minn;

/**
 * The built-in things of a Firebog Bottletree apartment as its owner set them (#1715): the way out, and where the
 * exit door, the light switch, the stock lanterns and the stock wall shelves (idea I601) are. The game keeps them
 * with the apartment's room as
 * `bogFixtures[layout] = { exit, door: { pod, x }, switch: { pod, x, y }, lights: { <lantern>: { pod, x } },
 * shelves: { <shelf>: { pod, x, y } } }`
 * (its js/apartment-fixtures.js, which also fits each to its exact spot). Here a save keeps only what is one of
 * those, inside its pod; anything else is left out, and the room shows the layout's own spot.
 *
 * And `bulb` (#1896), the brightness of all the lights an apartment came with, the Tower's too: true Full, false Off,
 * or a dimmer's step between (LEVELS). Anything else is left out, and they show at Full.
 */
final class ApartmentFixtures
{
    /**
     * Each layout's lanterns and shelves that move, and by pod where a door, the switch ([x from, x to, y from,
     * y to]), a lantern and a shelf (as the switch) may be: the game's fixtureLimits (spike
     * tests/apartment-fixtures-1715.test.js holds the two together).
     */
    public const LAYOUTS = [
        'twin' => [
            'lights' => ['right'],
            'shelves' => ['bog-wall-shelf'],
            'pods' => [
                'left' => ['door' => [437, 461], 'switch' => [209, 520, 200, 314], 'light' => [217, 511], 'shelf' => null],
                'right' => ['door' => [729, 1098], 'switch' => [602, 1247, 296, 416], 'light' => [617, 1233], 'shelf' => [701, 1148, 246, 416]],
            ],
        ],
        'stacked' => [
            'lights' => ['upper', 'lower'],
            'shelves' => ['bog-wall-shelf-upper'],
            'pods' => [
                'upper' => ['door' => [342, 583], 'switch' => [206, 764, 98, 214], 'light' => [216, 754], 'shelf' => [304, 535, 124, 214]],
                'lower' => ['door' => [299, 583], 'switch' => [152, 728, 412, 532], 'light' => [164, 618], 'shelf' => [250, 535, 424, 532]],
            ],
        ],
        'grand' => [
            'lights' => ['lowerLeft', 'upperRight'],
            'shelves' => ['bog-wall-shelf'],
            'pods' => [
                'upperLeft' => ['door' => null, 'switch' => [327, 592, 128, 214], 'light' => [334, 584], 'shelf' => null],
                'lowerLeft' => ['door' => [286, 551], 'switch' => [136, 694, 392, 508], 'light' => [146, 684], 'shelf' => [220, 610, 418, 508]],
                'upperRight' => ['door' => [766, 1145], 'switch' => [698, 1292, 106, 224], 'light' => [707, 1283], 'shelf' => [782, 1109, 132, 224]],
            ],
        ],
        'loft' => [
            'lights' => ['left', 'right'],
            'shelves' => ['bog-wall-shelf'],
            'pods' => [
                'left' => ['door' => [362, 611], 'switch' => [138, 665, 296, 416], 'light' => [154, 653], 'shelf' => [237, 566, 220, 416]],
                'right' => ['door' => [829, 1143], 'switch' => [778, 1302, 296, 416], 'light' => [786, 1286], 'shelf' => [877, 1094, 220, 416]],
            ],
        ],
        'den' => [
            'lights' => ['mainLeft', 'mainRight', 'downstairs'],
            'shelves' => ['bog-wall-shelf', 'bog-wall-shelf-den'],
            'pods' => [
                'mainLeft' => ['door' => [288, 613], 'switch' => [138, 661, 110, 230], 'light' => [150, 654], 'shelf' => [237, 562, 128, 230]],
                'mainRight' => ['door' => [827, 1145], 'switch' => [778, 1302, 110, 230], 'light' => [785, 1290], 'shelf' => [877, 1094, 128, 230]],
                'downstairs' => ['door' => [710, 1145], 'switch' => [533, 1193, 416, 536], 'light' => [540, 1178], 'shelf' => [632, 1094, 434, 536]],
            ],
        ],
    ];

    /** The dimmer's steps between Off and Full: the game's home-lights.js LIGHT_STEPS (spike tests/apartment-brightness-1896.test.js). */
    public const LEVELS = [0.75, 0.5, 0.25];

    /** A `bulb` in a save's text that is not one of the settings (most saves have none, so they are not read through). */
    private const ODD_BULB = '/"bulb"\s*:\s*+(?!(?:true|false|0\.75|0\.5|0\.25)\s*+[,}])/';

    /**
     * PURE: the save's entries with every apartment's `bogFixtures` and `bulb` cleaned (the first's and, #1746, each further one's
     * in homes.apartmentRooms); the same entries when there are none or they are already clean.
     *
     * @param array<string, string> $entries
     * @return array<string, string>
     */
    public static function cleanSave(array $entries): array
    {
        $raw = $entries['playerState'] ?? null;
        if (!is_string($raw) || (!str_contains($raw, '"bogFixtures"') && preg_match(self::ODD_BULB, $raw) !== 1)) {
            return $entries;
        }
        $state = json_decode($raw, false, 128);
        $homes = $state->systems->features->homes ?? null;
        $rooms = $homes instanceof \stdClass ? array_merge([$homes->apartment ?? null], array_values((array) ($homes->apartmentRooms ?? []))) : [];
        $changed = false;
        foreach ($rooms as $room) {
            if (!$room instanceof \stdClass) {
                continue;
            }
            $changed = self::cleanBulb($room) || $changed;
            if (!property_exists($room, 'bogFixtures')) {
                continue;
            }
            $clean = self::clean($room->bogFixtures);
            if ($clean !== null && json_encode($clean) === json_encode($room->bogFixtures)) {
                continue;
            }
            $changed = true;
            if ($clean === null) {
                unset($room->bogFixtures);
            } else {
                $room->bogFixtures = $clean;
            }
        }
        if (!$changed) {
            return $entries;
        }
        $entries['playerState'] = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $entries;
    }

    /** A room's `bulb` kept only when it is one of the settings; true when it was left out. */
    private static function cleanBulb(\stdClass $room): bool
    {
        if (!property_exists($room, 'bulb') || is_bool($room->bulb) || in_array($room->bulb, self::LEVELS, true)) {
            return false;
        }
        unset($room->bulb);
        return true;
    }

    /** PURE: a room (as a visitor is given it) copied, its `bogFixtures` and `bulb` cleaned. */
    public static function cleanRoom(object $room): object
    {
        $copy = clone $room;
        if ($copy instanceof \stdClass) {
            self::cleanBulb($copy);
        }
        $copy->bogFixtures = self::clean($room->bogFixtures ?? null);
        if ($copy->bogFixtures === null) {
            unset($copy->bogFixtures);
        }
        return $copy;
    }

    /** PURE: a `bogFixtures` value with only known layouts, exits, pods, lanterns and shelves, whole numbers, each inside its limits; null for none. */
    public static function clean(mixed $raw): ?\stdClass
    {
        $out = new \stdClass();
        foreach (self::LAYOUTS as $layout => $limits) {
            $row = $raw instanceof \stdClass ? ($raw->{$layout} ?? null) : null;
            if (!$row instanceof \stdClass) {
                continue;
            }
            $kept = new \stdClass();
            if (in_array($row->exit ?? null, ['door', 'ladder'], true)) {
                $kept->exit = $row->exit;
            }
            $door = self::spot($row->door ?? null, $limits['pods'], 'door');
            if ($door !== null) {
                $kept->door = $door;
            }
            $switch = self::spot($row->switch ?? null, $limits['pods'], 'switch');
            if ($switch !== null) {
                $kept->switch = $switch;
            }
            foreach (['lights' => 'light', 'shelves' => 'shelf'] as $group => $kind) {
                $spots = new \stdClass();
                foreach ($limits[$group] as $id) {
                    $spot = self::spot(($row->{$group} ?? null) instanceof \stdClass ? ($row->{$group}->{$id} ?? null) : null, $limits['pods'], $kind);
                    if ($spot !== null) {
                        $spots->{$id} = $spot;
                    }
                }
                if ((array) $spots !== []) {
                    $kept->{$group} = $spots;
                }
            }
            if ((array) $kept !== []) {
                $out->{$layout} = $kept;
            }
        }
        return (array) $out === [] ? null : $out;
    }

    /**
     * One place: { pod, x } (and y for the switch and a shelf) clamped to the pod's limits, or null.
     *
     * @param array<string, array<string, list<int>|null>> $pods
     */
    private static function spot(mixed $raw, array $pods, string $kind): ?\stdClass
    {
        $pod = $raw instanceof \stdClass && is_string($raw->pod ?? null) ? $raw->pod : '';
        $limits = $pods[$pod][$kind] ?? null;
        $x = self::whole($raw->x ?? null, $limits, 0);
        if ($limits === null || $x === null) {
            return null;
        }
        $out = (object) ['pod' => $pod, 'x' => $x];
        if ($kind === 'switch' || $kind === 'shelf') {
            $y = self::whole($raw->y ?? null, $limits, 2);
            if ($y === null) {
                return null;
            }
            $out->y = $y;
        }
        return $out;
    }

    /** A number as a whole one between $limits[$at] and $limits[$at + 1], or null when it is not a number. @param list<int>|null $limits */
    private static function whole(mixed $raw, ?array $limits, int $at): ?int
    {
        if ($limits === null || !(is_int($raw) || (is_float($raw) && is_finite($raw)))) {
            return null;
        }
        return (int) round(max($limits[$at], min($limits[$at + 1], $raw)));
    }
}
