<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Html;

/**
 * What is in a community map, in numbers, for its card and maps/shared (Austin 2026-12-22: "more info/stats per
 * each map: number of streets; total asset size and number of files; number of animals/characters; number of
 * quests. If it's 0 we don't have to list it"). Ours: Glitch had no player maps.
 *
 *   {streets, animals, quests, items, badges, pictures, bytes}
 *   animals   everyone the game's field guide counts (js/map-creatures.js fieldGuide): named, not guide: false,
 *             not hidden
 *   quests    the map's own quests (js/map-real.js) when it has any; else who asks something of you (js/map-routines.js): a creature to make friends with (friend) or with
 *             something to bring it (a verb with takes), each once
 *   items, badges  the map's own (js/map-real.js)
 *   pictures  the maker's own art the map names, each picture once, and bytes its kept files, 2x and 3x. Tiny
 *             Speck's library is not the maker's, so it is not counted
 *
 * Counted once for each kept version (MapVersions keep) and once for each rev of a draft players see
 * (MapVersions::shownRows), and kept beside it, so a page view never unpacks a zone or weighs a file for it.
 */
final class MapFacts
{
    public const NONE = ['streets' => 0, 'animals' => 0, 'quests' => 0, 'items' => 0, 'badges' => 0, 'pictures' => 0, 'bytes' => 0];

    /**
     * PURE: a zone's facts. $sizes: the map's own pieces and their kept bytes (MapVersions::sizes); one a
     * moderator removed is not among them, and is not counted.
     *
     * @param array<string, int> $sizes
     * @return array{streets: int, animals: int, quests: int, items: int, badges: int, pictures: int, bytes: int}
     */
    public static function of(\stdClass $zone, array $sizes): array
    {
        $out = self::NONE;
        foreach (is_array($zone->streets ?? null) ? $zone->streets : [] as $row) {
            $out['streets']++;
            foreach (is_array($row->street->creatures ?? null) ? $row->street->creatures : [] as $c) {
                if (!$c instanceof \stdClass || !is_string($c->name ?? null) || trim($c->name) === '' || ($c->hidden ?? null) === true) {
                    continue;
                }
                $out['animals'] += ($c->guide ?? null) === false ? 0 : 1;
                $out['quests'] += self::asks($c) ? 1 : 0;
            }
        }
        if (is_array($zone->quests ?? null) && $zone->quests !== []) {
            $out['quests'] = count($zone->quests);
        }
        foreach (['items', 'badges'] as $k) {
            $out[$k] = is_array($zone->{$k} ?? null) ? count($zone->{$k}) : 0;
        }
        $once = [];
        foreach (MapVersions::artOf($zone) as $name => $sha) {
            if (isset($sizes[$name]) && !isset($once[$sha])) {
                $once[$sha] = true;
                $out['pictures']++;
                $out['bytes'] += $sizes[$name];
            }
        }
        return $out;
    }

    /** PURE: facts as kept (JSON), or NONE for what cannot be read. @return array{streets: int, animals: int, quests: int, items: int, badges: int, pictures: int, bytes: int} */
    public static function read(mixed $json): array
    {
        $v = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        $out = self::NONE;
        foreach (is_array($v) ? array_intersect_key($v, $out) : [] as $k => $n) {
            $out[$k] = is_int($n) ? max(0, $n) : 0;
        }
        return $out;
    }

    /**
     * PURE: facts in words, what is 0 left out: ['streets' => '5 streets', 'animals' => '20 animals', 'quests' =>
     * '20 quests', 'pictures' => '24 pictures, 6.1 MB'].
     *
     * @param array<string, int> $facts
     * @return array<string, string>
     */
    public static function words(array $facts): array
    {
        $out = [];
        foreach (['streets' => 'street', 'animals' => 'animal', 'quests' => 'quest', 'items' => 'item', 'badges' => 'badge', 'pictures' => 'picture'] as $k => $one) {
            $n = (int) ($facts[$k] ?? 0);
            if ($n > 0) {
                $out[$k] = number_format($n) . ' ' . $one . ($n === 1 ? '' : 's');
            }
        }
        $size = self::size((int) ($facts['bytes'] ?? 0));
        if (isset($out['pictures']) && $size !== '') {
            $out['pictures'] .= ', ' . $size;
        }
        return $out;
    }

    /** PURE: bytes as a player reads them ("6.1 MB", "340 KB"), '' for none. */
    public static function size(int $bytes): string
    {
        return $bytes <= 0 ? '' : ($bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB');
    }

    /** PURE: a map's facts as a row of small labels, each with its picture; '' when there are none. @param array<string, int> $facts */
    public static function row(array $facts, string $label): string
    {
        $items = '';
        foreach (self::words($facts) as $k => $words) {
            $items .= '<li class="map-stat" title="' . Html::attr(self::TITLES[$k]) . '"><svg class="map-stat-icon" viewBox="0 0 18 18" aria-hidden="true" focusable="false">' . self::ICONS[$k] . '</svg>' . Html::esc($words) . '</li>';
        }
        return $items === '' ? '' : '<ul class="map-stats" aria-label="' . Html::attr($label) . '">' . $items . '</ul>';
    }

    private static function asks(\stdClass $c): bool
    {
        if (is_string($c->friend ?? null) && $c->friend !== '') {
            return true;
        }
        foreach (is_array($c->verbs ?? null) ? $c->verbs : [] as $v) {
            if ($v instanceof \stdClass && ((is_string($v->takes ?? null) && $v->takes !== '') || ($v->takes ?? null) instanceof \stdClass || is_array($v->takes ?? null))) {
                return true;
            }
        }
        return false;
    }

    private const TITLES = [
        'streets' => 'Streets to walk',
        'animals' => 'Animals and characters to meet',
        'quests' => 'Quests, and characters that ask something of you',
        'items' => 'Things of its own to find, make and trade',
        'badges' => 'Badges to earn',
        'pictures' => 'Pictures its maker drew for it',
    ];
    /** Small line drawings, 18 by 18: a signpost, a paw, a speech bubble that wants something, a pack, a rosette, a framed picture. */
    private const ICONS = [
        'streets' => '<path d="M9 16V3M9 4.2h5l1.8 1.9L14 8H9M9 9.2H4.6L3 10.9l1.6 1.7H9M6 16h6"/>',
        'animals' => '<path d="M9 9.4c-2 0-4 2.2-4 4 0 1.3.9 1.9 2 1.7.8-.1 1.3-.4 2-.4s1.2.3 2 .4c1.1.2 2-.4 2-1.7 0-1.8-2-4-4-4Z"/><ellipse cx="3.7" cy="8.3" rx="1.2" ry="1.6"/><ellipse cx="7" cy="4.7" rx="1.3" ry="1.8"/><ellipse cx="11" cy="4.7" rx="1.3" ry="1.8"/><ellipse cx="14.3" cy="8.3" rx="1.2" ry="1.6"/>',
        'quests' => '<path d="M4.5 3h9A1.5 1.5 0 0 1 15 4.5v6a1.5 1.5 0 0 1-1.5 1.5H9.2L6 15v-3H4.5A1.5 1.5 0 0 1 3 10.5v-6A1.5 1.5 0 0 1 4.5 3Z"/><path d="M9 5.2v2.6M9 9.7v.1"/>',
        'items' => '<path d="M4.5 7.5h9V15h-9zM6.5 7.5V5.6a2.5 2.5 0 0 1 5 0v1.9M7 11h4"/>',
        'badges' => '<circle cx="9" cy="7" r="4"/><path d="m6.6 10.4-1.1 5L9 13.6l3.5 1.8-1.1-5"/>',
        'pictures' => '<rect x="2.5" y="3.5" width="13" height="11" rx="1.5"/><path d="m3 12.7 3.6-3.8 3 3 1.9-1.8 3.5 3.2"/><circle cx="11.7" cy="6.9" r="1.1"/>',
    ];
}
