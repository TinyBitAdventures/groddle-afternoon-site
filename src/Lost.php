<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Html;

/**
 * The page-not-found street (blocks/lost-street, used by templates/404.html; Austin 2026-12-03:
 * "something to communicate, we're lost"). The home page's street grown into a dead end at night:
 * a Glitch looking about by a signpost, a barricade where the road stops, the smiling moon over
 * it, and the game's Modern HUD drawn round it as the player would see it on a street nobody knows.
 *
 * Everything is Tiny Speck's own art (CC0) from the built game: the street decos, the default
 * vector Glitch's idle3 sheet (it looks left and right), Overlay_bubble's thought bubble, the
 * street signpost's post, arm and shadow (SignpostView.as), the barricade the game nails over a
 * closed road, a mystery quoin and a Piggy. The HUD words are the game's own where it has them:
 * "An Unknown Destination" (locations/location.js 2420, a mystery door's label), "No map: You're
 * on your own" (the minimap's fog, js/ui/street-minimap.js), "To: " and "Return to world for
 * directions" (the route card, GpsUI.as); the notice riffs on the Qurazy quoin's "OMG! There's a
 * Qurazy Quoin on this street for you!" (location.js 747).
 *
 * The signpost is the navigation: each arm is a plain link, laid out as the game lays arms out
 * (one under the other, right then left, tilted 5.5 degrees), so it works with the keyboard, a
 * screen reader and no script. The picture and the HUD are aria-hidden; the words, the Return to
 * Ur button and the signpost's links are real text. lost.js, loaded once when the block is on the
 * page, only adds the quoin to grab. The page stays a 404: Minn draws this template for a path
 * nothing answers (Front\Resolution::notFound).
 */
final class Lost
{
    private static bool $used = false;

    /** The signpost's arms, top first: words and where they go. They alternate right and left as the game's do. */
    public const ARMS = [
        ['Play', '/play/online/'],
        ['Encyclopedia', '/encyclopedia/'],
        ['What’s New', '/whats-new/'],
        ['Restoration', '/restoration/'],
        ['Home', '/'],
    ];

    /** The scenery behind the street in stage pixels (a 1200 x 620 stage): file, left, bottom, width, class. */
    private const BACK = [
        ['/assets/decos/groddle/wallpaper_tree_short_1.webp', -560, 110, 820, 'lost-far'],
        ['/assets/decos/groddle/wallpaper_tree_short_1.webp', 160, 110, 820, 'lost-far lost-flip'],
        ['/assets/decos/groddle/wallpaper_tree_short_1.webp', 880, 110, 820, 'lost-far'],
        ['/assets/decos/groddle/tree_coniferous_fg_2.webp', -330, 112, 136, 'lost-pine'],
        ['/assets/decos/groddle/tree_coniferous_fg_1.webp', -60, 112, 122, 'lost-pine'],
        ['/assets/decos/groddle/tree_coniferous_fg_2.webp', 250, 112, 136, 'lost-pine'],
        ['/assets/decos/groddle/tree_coniferous_fg_1.webp', 720, 112, 116, 'lost-pine'],
        ['/assets/decos/groddle/tree_coniferous_fg_2.webp', 1000, 112, 140, 'lost-pine'],
        ['/assets/decos/groddle/tree_coniferous_fg_1.webp', 1290, 112, 126, 'lost-pine'],
        ['/assets/decos/groddle/bush_3.webp', -250, 104, 250, ''],
        ['/assets/decos/groddle/bush_3.webp', 90, 104, 240, ''],
        ['/assets/decos/groddle/bush_3.webp', 820, 104, 300, 'lost-flip'],
        ['/assets/decos/groddle/bush_3.webp', 1180, 104, 260, ''],
    ];

    /** On the street, in front of the ground line. */
    private const FRONT = [
        ['/assets/decos/groddle/groddle_bush1.webp', -200, 92, 170, ''],
        ['/assets/decos/groddle/groddle_bush1.webp', 930, 92, 210, 'lost-flip'],
        ['/assets/decos/groddle/groddle_bush1.webp', 1110, 92, 190, ''],
        ['/assets/decos/groddle/door_barricade_wood_1.webp', 772, 98, 176, 'lost-barricade'],
        ['/assets/decos/groddle/groddle_grass_2.webp', 180, 70, 60, 'lost-tuft'],
        ['/assets/decos/groddle/groddle_grass_2.webp', 520, 70, 70, 'lost-tuft lost-flip'],
        ['/assets/decos/groddle/groddle_grass_2.webp', 880, 70, 64, 'lost-tuft'],
    ];

    public static function register(Seams $minn): void
    {
        $minn->block('blocks/lost-street', static function (array $a): string {
            self::$used = true;
            return self::street($a);
        });
        $minn->footer(static fn (): string => self::$used ? '<script src="' . Extension::keyed('/wp-content/themes/groddle/lost/lost.js') . '" type="module"></script>' . "\n" : '');
    }

    /** One picture: its place and width in stage pixels (the decos are drawn from 2x art, sharp enough at the stage's size). */
    private static function art(array $a): string
    {
        [$src, $x, $b, $w, $cls] = $a;
        return '<img class="lost-art' . ($cls === '' ? '' : ' ' . $cls) . '" src="' . Html::attr($src) . '" alt="" style="left:' . $x . 'px;bottom:' . $b . 'px;width:' . $w . 'px" />';
    }

    /** The signpost: post, shadow and one link per arm (index --i from the top; odd arms point left). */
    public static function signpost(array $arms = self::ARMS): string
    {
        $out = '';
        foreach (array_values($arms) as $i => [$label, $href]) {
            $side = $i % 2 === 1 ? 'lost-arm-l' : 'lost-arm-r';
            $out .= '<li><a class="lost-arm ' . $side . '" href="' . Html::attr((string) $href) . '" style="--i:' . $i . '"><span>' . Html::esc((string) $label) . '</span></a></li>';
        }
        return <<<HTML
        <nav class="lost-post" aria-label="Signpost">
                <img class="lost-post-shadow" src="/assets/ui/signpost/signpost_shadow.webp" alt="" />
                <img class="lost-post-pole" src="/assets/ui/signpost/signpost_post.webp" srcset="/assets/ui/signpost/signpost_post@3x.webp 3x" alt="" />
                <ul class="lost-arms">{$out}</ul>
              </nav>
        HTML;
    }

    /** The whole block. Attributes as block.json sets them; missing ones take its defaults. */
    public static function street(array $a = []): string
    {
        $a += ['kicker' => '404', 'heading' => 'Page not found', 'lead' => "This page isn't part of Ur.", 'button' => 'Return to Ur', 'hint' => 'Or pick a way on the signpost.'];
        $kicker = Html::esc((string) $a['kicker']);
        $heading = Html::esc((string) $a['heading']);
        $lead = Inline::html((string) $a['lead']);
        $button = Html::esc((string) $a['button']);
        $hint = trim((string) $a['hint']) === '' ? '' : '<p class="lost-hint">' . Inline::html((string) $a['hint']) . '</p>';
        $back = implode('', array_map(self::art(...), self::BACK));
        $front = implode('', array_map(self::art(...), self::FRONT));
        $post = self::signpost();
        return <<<HTML
        <section class="lost" aria-labelledby="lost-h">
          <div class="wrap lost-copy">
            <div class="lost-plate">
              <p class="kicker">{$kicker}</p>
              <h1 id="lost-h">{$heading}</h1>
              <p class="lead">{$lead}</p>
              <a class="lost-btn" href="/">{$button}</a>
              {$hint}
            </div>
          </div>
          <div class="lost-scene">
            <div class="lost-sky" aria-hidden="true">
              <span class="lost-stars"></span>
            </div>
            <div class="lost-stage">
              <img class="lost-moon" src="/assets/decos/groddle/moon_asset_smile.svg" alt="" aria-hidden="true" />
              <div class="lost-scenery" aria-hidden="true">
                {$back}
                <div class="lost-ground"></div>
                {$front}
              </div>
              <span class="lost-piggy" aria-hidden="true"><span></span></span>
              <span class="lost-glitch" aria-hidden="true"><span class="lost-glitch-sheet"></span><span class="lost-think"><img src="/assets/sprites/overlays/overlay_bubble.svg" alt="" /><b>?</b></span></span>
              {$post}
              <button class="lost-quoin" type="button" aria-label="Grab the mystery quoin" hidden><span class="sheet sheet-quoin"></span></button>
            </div>
            <div class="lost-hud" aria-hidden="true">
              <p class="lost-loc"><b>An Unknown Destination</b><span class="lost-hub"> · Nowhere in particular</span></p>
              <p class="lost-notice">OMG! There's no page on this street for you!</p>
              <div class="lost-map"><span class="lost-map-fog">No map: You're on your own</span><i class="lost-map-you"></i></div>
              <p class="lost-gps"><span class="lost-gps-arrow">?</span><span><b>To: The page you wanted</b><i>Return to world for directions</i></span></p>
            </div>
            <p class="visually-hidden" aria-live="polite" data-lost-said></p>
          </div>
        </section>
        HTML;
    }
}
