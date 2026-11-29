<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;

/**
 * The Map maker page's one data block (blocks/map-maker-limits, on /map-maker/, a Minn page the game's
 * tools/map-maker/to-minn.mjs made; its words are core blocks edited in Minn Admin). It says how big
 * a player's map may be, drawn from the limits the site keeps on every map (BuilderOps::PLAYER_LIMITS,
 * whose game twin is public/js/builder/limits.js) and PlayerMaps::MAX_DRAFTS: nothing here is typed
 * in, and a limit changed later shows up with no page edit.
 *
 * Plain PHP with no engine classes in draw(), so tests run it with php -r.
 */
final class MapMakerPage
{
    public static function register(Seams $minn): void
    {
        $minn->block('blocks/map-maker-limits', static fn (array $a): string => self::draw(BuilderOps::PLAYER_LIMITS, PlayerMaps::MAX_DRAFTS));
    }

    /**
     * PURE: the limits as a list of facts, the number first.
     *
     * @param array<string, int> $limits BuilderOps::PLAYER_LIMITS
     */
    public static function draw(array $limits, int $maxDrafts): string
    {
        $n = static fn (string $key): string => number_format((int) ($limits[$key] ?? 0));
        $rows = [
            [(string) $maxDrafts, 'maps of your own at a time'],
            [$n('streets'), 'streets in one map'],
            [$n('boundsW') . ' x ' . $n('boundsH'), 'pixels, the biggest a street can be'],
            [$n('decos'), 'pieces of scenery on a street, or ' . $n('forkDecos') . ' on a copy of one of the game\'s streets'],
            [$n('artPieces'), 'pictures of your own in one map, ' . $n('artMB') . ' MB in all'],
            [$n('population'), 'animals, trees and rocks on a street, and up to ' . $n('quoins') . ' quoins'],
        ];
        $out = '<ul class="maker-limits">';
        foreach ($rows as [$value, $words]) {
            $out .= '<li><b>' . htmlspecialchars($value, ENT_QUOTES) . '</b> <span>' . htmlspecialchars($words, ENT_QUOTES) . '</span></li>';
        }
        return $out . '</ul>';
    }
}
