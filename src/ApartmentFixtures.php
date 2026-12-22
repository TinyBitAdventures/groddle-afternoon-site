<?php

declare(strict_types=1);

namespace Groddle\Minn;

/**
 * The built-in things of a Firebog Bottletree apartment as its owner set them (#1715): the way out, and where the
 * exit door, the light switch and the stock lanterns are. The game keeps them with the apartment's room as
 * `bogFixtures[layout] = { exit, door: { pod, x }, switch: { pod, x, y }, lights: { <lantern>: { pod, x } } }`
 * (its js/apartment-fixtures.js, which also fits each to its exact spot). Here a save keeps only what is one of
 * those, inside its pod; anything else is left out, and the room shows the layout's own spot.
 */
final class ApartmentFixtures
{
    /**
     * Each layout's lanterns that move, and by pod where a door, the switch ([x from, x to, y from, y to]) and a
     * lantern may be: the game's fixtureLimits (spike tests/apartment-fixtures-1715.test.js holds the two together).
     */
    public const LAYOUTS = [
        'twin' => [
            'lights' => ['right'],
            'pods' => [
                'left' => ['door' => [437, 461], 'switch' => [209, 520, 200, 314], 'light' => [217, 511]],
                'right' => ['door' => [729, 1098], 'switch' => [602, 1247, 296, 416], 'light' => [617, 1233]],
            ],
        ],
        'stacked' => [
            'lights' => ['upper', 'lower'],
            'pods' => [
                'upper' => ['door' => null, 'switch' => [206, 764, 98, 214], 'light' => [216, 754]],
                'lower' => ['door' => [299, 583], 'switch' => [152, 728, 412, 532], 'light' => [164, 618]],
            ],
        ],
        'grand' => [
            'lights' => ['lowerLeft'],
            'pods' => [
                'upperLeft' => ['door' => null, 'switch' => [327, 592, 128, 214], 'light' => [334, 584]],
                'lowerLeft' => ['door' => [286, 551], 'switch' => [136, 694, 392, 508], 'light' => [146, 684]],
                'upperRight' => ['door' => [956, 1145], 'switch' => [698, 1292, 106, 224], 'light' => [707, 1283]],
            ],
        ],
        'loft' => [
            'lights' => ['left', 'right'],
            'pods' => [
                'left' => ['door' => [362, 611], 'switch' => [138, 665, 296, 416], 'light' => [154, 653]],
                'right' => ['door' => [829, 1143], 'switch' => [778, 1302, 296, 416], 'light' => [786, 1286]],
            ],
        ],
        'den' => [
            'lights' => ['mainLeft', 'downstairs'],
            'pods' => [
                'mainLeft' => ['door' => [288, 613], 'switch' => [138, 661, 110, 230], 'light' => [150, 654]],
                'mainRight' => ['door' => [1095, 1145], 'switch' => [778, 1302, 110, 230], 'light' => [785, 1290]],
                'downstairs' => ['door' => [875, 1145], 'switch' => [533, 1193, 416, 536], 'light' => [540, 1178]],
            ],
        ],
    ];

    /**
     * PURE: the save's entries with the apartment's `bogFixtures` cleaned; the same entries when it has none or
     * they are already clean.
     *
     * @param array<string, string> $entries
     * @return array<string, string>
     */
    public static function cleanSave(array $entries): array
    {
        $raw = $entries['playerState'] ?? null;
        if (!is_string($raw) || !str_contains($raw, '"bogFixtures"')) {
            return $entries;
        }
        $state = json_decode($raw, false, 128);
        $homes = $state->systems->features->homes ?? null;
        $room = $homes instanceof \stdClass ? ($homes->apartment ?? null) : null;
        if (!$room instanceof \stdClass || !property_exists($room, 'bogFixtures')) {
            return $entries;
        }
        $clean = self::clean($room->bogFixtures);
        if ($clean !== null && json_encode($clean) === json_encode($room->bogFixtures)) {
            return $entries;
        }
        if ($clean === null) {
            unset($room->bogFixtures);
        } else {
            $room->bogFixtures = $clean;
        }
        $entries['playerState'] = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $entries;
    }

    /** PURE: a room (as a visitor is given it) copied, its `bogFixtures` cleaned. */
    public static function cleanRoom(object $room): object
    {
        $copy = clone $room;
        $copy->bogFixtures = self::clean($room->bogFixtures ?? null);
        if ($copy->bogFixtures === null) {
            unset($copy->bogFixtures);
        }
        return $copy;
    }

    /** PURE: a `bogFixtures` value with only known layouts, exits, pods and lanterns, whole numbers, each inside its limits; null for none. */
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
            $lights = new \stdClass();
            foreach ($limits['lights'] as $id) {
                $light = self::spot(($row->lights ?? null) instanceof \stdClass ? ($row->lights->{$id} ?? null) : null, $limits['pods'], 'light');
                if ($light !== null) {
                    $lights->{$id} = $light;
                }
            }
            if ((array) $lights !== []) {
                $kept->lights = $lights;
            }
            if ((array) $kept !== []) {
                $out->{$layout} = $kept;
            }
        }
        return (array) $out === [] ? null : $out;
    }

    /**
     * One place: { pod, x } (and y for the switch) clamped to the pod's limits, or null.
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
        if ($kind === 'switch') {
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
