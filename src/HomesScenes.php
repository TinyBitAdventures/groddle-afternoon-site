<?php

declare(strict_types=1);

namespace Groddle\Minn;

/**
 * The pictures on the Homes page's cards (HomesPages::summary; Austin 2026-12-28: "maybe custom SVG illustrations and
 * a better layout"): one scene for each kind of home, its land drawn here as SVG and the houses standing on it Tiny
 * Speck's own (CC0), the pictures the game stands on that kind's streets (js/apartment-tower-look.js has the two
 * buildings' pieces). A scene is 560 x 190 with everything that matters in the middle 370, so a narrow card can cut
 * its sides. The colours, day and night, are homes/art.css. With homes for sale a sign stands in front.
 */
final class HomesScenes
{
    public const KINDS = ['estates', 'winter', 'quarters', 'treehouses', 'towers', 'bogs'];

    /** The scene of a kind of home, '' for a kind with none. Drawn only: the card says everything in words. */
    public static function draw(string $kind, string $assets, bool $sale): string
    {
        $in = match ($kind) {
            'estates' => self::estates($assets),
            'winter' => self::winter($assets),
            'quarters' => self::quarters($assets),
            'treehouses' => self::treehouses($assets),
            'towers' => self::towers($assets),
            'bogs' => self::bogs($assets),
            default => '',
        };
        if ($in === '') {
            return '';
        }
        return '<svg class="homes-scene" data-scene="' . $kind . '" viewBox="0 0 560 190" preserveAspectRatio="xMidYMax slice" aria-hidden="true" focusable="false">'
            . '<defs><linearGradient id="hs-' . $kind . '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" class="hs-sky-top"/><stop offset="1" class="hs-sky-low"/></linearGradient></defs>'
            . '<rect width="560" height="190" fill="url(#hs-' . $kind . ')"/>' . self::stars() . $in
            . '<rect class="hs-dusk" width="560" height="190"/>' . ($sale ? self::sign() : '') . '</svg>';
    }

    /** A picture of the game's, by the middle of its foot. */
    private static function img(string $assets, string $file, float $x, float $foot, float $w, float $h): string
    {
        return '<image href="' . HomesPages::esc($assets . 'assets/decos/groddle/' . $file . '.webp') . '" x="' . round($x - $w / 2, 1) . '" y="' . round($foot - $h, 1) . '" width="' . round($w, 1) . '" height="' . round($h, 1) . '" preserveAspectRatio="none"/>';
    }

    private static function p(string $class, string $d): string
    {
        return "<path class=\"{$class}\" d=\"{$d}\"/>";
    }

    /** Out at night only. */
    private static function stars(): string
    {
        $out = '<g class="hs-stars">';
        foreach ([[106, 22, 1.2], [148, 48, 0.9], [196, 16, 1], [247, 34, 1.3], [301, 12, 0.9], [338, 42, 1.1], [392, 20, 1], [431, 50, 1.2], [470, 18, 0.9], [60, 40, 1], [512, 36, 1.1]] as [$x, $y, $r]) {
            $out .= "<circle cx=\"{$x}\" cy=\"{$y}\" r=\"{$r}\"/>";
        }
        return $out . '</g>';
    }

    /** The wooden board on its post, as the lots' own signs say it. */
    private static function sign(): string
    {
        return '<g class="hs-sign" transform="translate(122 183) rotate(-2.5)"><path class="hs-sign-post" d="M-3 2 L-2.4 -38 L2.6 -38 L3.2 2 Z"/><path class="hs-sign-board" d="M-27 -44 L26 -46 L28 -26 L-26 -24 Z"/><path class="hs-sign-edge" d="M-26 -26.4 L28 -28.4 L28 -26 L-26 -24 Z"/><text x="0.5" y="-31.5" text-anchor="middle">For sale</text></g>';
    }

    /** A pine as the Quarter's streets have them, plain: a trunk and three skirts. */
    private static function pine(float $x, float $foot, float $h, string $tone = ''): string
    {
        $w = $h * 0.2;
        $d = '';
        foreach ([[0, 0.42, 0.62], [0.2, 0.66, 0.82], [0.42, 0.9, 1]] as [$top, $low, $wide]) {
            $y1 = round($foot - $h * (1 - $top), 1);
            $y2 = round($foot - $h * (1 - $low), 1);
            $a = round($w * $wide, 1);
            $d .= 'M' . round($x + $w * 0.05, 1) . ' ' . $y1 . 'L' . round($x + $a, 1) . ' ' . $y2 . 'Q' . round($x + $a * 0.5, 1) . ' ' . round($y2 - 3, 1) . ' ' . round($x + $a * 0.2, 1) . ' ' . round($y2 + 1.5, 1) . 'Q' . round($x - $a * 0.4, 1) . ' ' . round($y2 - 3, 1) . ' ' . round($x - $a, 1) . ' ' . round($y2 + 1, 1) . 'Z';
        }
        $t = round($w * 0.16, 1);
        return self::p('hs-trunk', 'M' . ($x - $t) . ' ' . round($foot - $h * 0.3, 1) . 'L' . ($x + $t) . ' ' . round($foot - $h * 0.3, 1) . 'L' . round($x + $t * 1.6, 1) . ' ' . $foot . 'L' . round($x - $t * 1.6, 1) . ' ' . $foot . 'Z') . self::p('hs-pine' . $tone, $d);
    }

    /** Alakol's lake country: snow on the far hills, water between, and the big white houses on the green. */
    private static function estates(string $a): string
    {
        return '<circle class="hs-sun" cx="418" cy="42" r="17"/>'
            . self::p('hs-far', 'M0 92 L36 74 L70 82 L118 56 L150 70 L188 50 L236 78 L280 62 L330 84 L384 58 L430 80 L476 64 L520 80 L560 70 V190 H0 Z')
            . self::p('hs-snow', 'M118 56 L150 70 L138 72 L124 68 L108 73 L98 67 Z M188 50 L214 66 L200 68 L186 63 L172 69 L162 65 Z M384 58 L406 69 L394 73 L382 68 L366 74 L358 71 Z')
            . self::p('hs-water', 'M0 100 Q140 92 280 99 T560 96 V190 H0 Z')
            . self::p('hs-hill-far', 'M0 112 Q60 96 128 106 Q176 114 214 122 L0 134 Z M560 100 Q470 88 392 108 Q350 118 318 124 L560 140 Z')
            . self::p('hs-hill', 'M0 132 Q120 112 250 124 Q400 136 560 118 V190 H0 Z')
            . self::img($a, 'tree_canopy_single_1', 118, 146, 42, 80)
            . self::img($a, 'door_asset_alakol_2', 386, 143, 128, 72)
            . self::img($a, 'tree_canopy_single_1', 470, 154, 50, 95)
            . self::p('hs-ground', 'M0 156 Q90 142 210 146 Q360 152 560 142 V190 H0 Z')
            . self::img($a, 'door_asset_alakol_1', 236, 172, 216, 112.4)
            . self::p('hs-ground-lit', 'M0 176 Q160 164 330 172 Q450 177 560 168 V190 H0 Z');
    }

    /** Snowfall Quarter: white peaks, snow on every pine, its four houses and a snowman, with flakes coming down. */
    private static function winter(string $a): string
    {
        $flakes = '<g class="hs-flakes">';
        foreach ([[24, 30, 1.8], [70, 74, 1.4], [112, 26, 2.2], [150, 60, 1.5], [186, 20, 1.6], [222, 48, 2.1], [262, 16, 1.5], [292, 54, 1.7], [334, 24, 2.2], [372, 58, 1.5], [404, 18, 1.8], [446, 46, 2.1], [486, 22, 1.5], [522, 66, 2], [44, 118, 1.6], [300, 84, 1.5], [540, 112, 1.7], [204, 88, 1.4]] as [$x, $y, $r]) {
            $flakes .= "<circle cx=\"{$x}\" cy=\"{$y}\" r=\"{$r}\"/>";
        }
        return self::p('hs-far', 'M0 104 L34 74 L66 92 L116 44 L156 84 L196 58 L240 94 L292 40 L338 82 L372 60 L414 92 L462 48 L506 86 L534 70 L560 88 V190 H0 Z')
            . self::p('hs-far-shade', 'M116 44 L156 84 L176 108 L136 108 L124 72 Z M292 40 L338 82 L362 108 L314 108 L302 70 Z M462 48 L506 86 L524 108 L480 108 L470 78 Z')
            . self::p('hs-snow', 'M116 44 L138 66 L128 64 L120 72 L112 63 L98 71 L92 67 Z M292 40 L316 62 L306 61 L297 70 L288 60 L274 68 L266 64 Z M462 48 L484 67 L474 66 L467 74 L457 65 L446 71 L440 69 Z M196 58 L212 71 L202 70 L195 75 L184 71 L178 71 Z')
            . self::p('hs-hill-far', 'M0 118 Q84 94 178 110 Q300 128 420 104 Q500 92 560 108 V190 H0 Z')
            . self::img($a, 'k03_tree01_snow_02', 66, 152, 52, 79) . self::img($a, 'k03_tree02_snow_02', 268, 138, 42, 56) . self::img($a, 'k03_tree01_snow_02', 500, 150, 56, 85)
            . self::p('hs-hill', 'M0 142 Q120 122 262 134 Q410 146 560 124 V190 H0 Z')
            . self::img($a, 'k03_igloo_01', 166, 160, 72, 79)
            . self::img($a, 'k03_logcabin_01', 250, 162, 94, 84.8)
            . self::img($a, 'k03_gingerbreadhouse_01', 340, 162, 82, 88.7)
            . self::img($a, 'k03_snowcastle_01', 434, 161, 102, 76.3)
            . self::p('hs-ground', 'M0 160 Q140 150 290 158 T560 152 V190 H0 Z')
            . self::img($a, 'k03_snowman_01', 388, 178, 25, 28.4) . self::img($a, 'k03_candycane_01', 292, 176, 13, 30)
            . self::p('hs-ground-lit', 'M0 176 Q130 166 280 173 T560 167 V190 H0 Z')
            . $flakes . '</g>';
    }

    /** A Quarter block: blue mountains, a green, three neighbours along the road. */
    private static function quarters(string $a): string
    {
        return '<circle class="hs-sun" cx="150" cy="40" r="16"/>'
            . self::p('hs-far', 'M0 96 L40 70 L72 84 L112 52 L146 78 L186 60 L232 88 L282 48 L322 74 L356 58 L404 86 L448 62 L492 82 L528 66 L560 82 V190 H0 Z')
            . self::p('hs-far-shade', 'M112 52 L146 78 L168 96 L128 96 L118 74 Z M282 48 L322 74 L350 98 L300 98 L290 72 Z M448 62 L492 82 L508 98 L462 98 L454 80 Z')
            . self::p('hs-hill-far', 'M0 106 Q90 90 190 100 Q320 112 440 98 Q510 90 560 96 V190 H0 Z')
            . self::pine(92, 134, 62, ' hs-pine-far') . self::pine(330, 126, 44, ' hs-pine-far') . self::pine(488, 132, 66, ' hs-pine-far')
            . self::p('hs-ground', 'M0 128 Q130 114 280 122 Q420 130 560 118 V190 H0 Z')
            . self::img($a, 'door_asset_house_medium_01', 184, 163, 114, 87.4)
            . self::img($a, 'door_asset_house_large_01', 300, 164, 132, 106.2)
            . self::img($a, 'door_asset_house_medium_04', 416, 163, 112, 90.6)
            . self::p('hs-ground-lit', 'M0 163 Q140 158 280 161 T560 158 V190 H0 Z')
            . self::p('hs-road', 'M0 171 Q140 166 280 169 T560 166 V184 Q420 186 280 186 T0 187 Z')
            . self::p('hs-road-line', 'M8 179 L34 178.4 M62 178 L88 177.6 M116 177.2 L142 177 M170 177 L196 177 M224 177.2 L250 177.4 M278 177.6 L304 177.7 M332 177.6 L358 177.4 M386 177 L412 176.6 M440 176.2 L466 176 M494 175.8 L520 175.6');
    }

    /** Groddle Forest at dusk: a moon behind the trunks and two pods on one great tree. */
    private static function treehouses(string $a): string
    {
        return '<circle class="hs-moon" cx="146" cy="52" r="31"/><circle class="hs-moon-lit" cx="146" cy="52" r="24"/>'
            . self::pine(40, 156, 128, ' hs-pine-far') . self::pine(104, 152, 74, ' hs-pine-far') . self::pine(158, 152, 84, ' hs-pine-far') . self::pine(400, 150, 92, ' hs-pine-far') . self::pine(456, 154, 122, ' hs-pine-far') . self::pine(524, 156, 136, ' hs-pine-far')
            . self::p('hs-ground', 'M0 150 Q140 136 280 144 T560 138 V190 H0 Z')
            // The great tree both pods grow from.
            . self::p('hs-bark', 'M262 -4 Q268 60 262 110 Q256 146 230 172 Q262 166 274 172 Q284 164 296 172 Q316 164 338 170 Q310 146 306 108 Q300 56 308 -4 Z')
            . self::p('hs-bark-shade', 'M290 -4 Q288 60 292 112 Q296 148 296 172 Q316 164 338 170 Q310 146 306 108 Q300 56 308 -4 Z')
            . self::p('hs-bark-crease', 'M274 10 Q277 60 272 104 M280 70 Q281 110 274 146')
            . self::img($a, 'door_asset_treehouse_01', 214, 132, 122, 112.3)
            . self::img($a, 'door_asset_treehouse_04', 356, 158, 122, 112.7)
            . self::p('hs-leaf-dark', 'M150 -4 Q168 22 196 12 Q214 30 240 14 Q262 28 284 12 Q308 28 332 12 Q354 28 378 10 Q404 18 416 -4 Z')
            . self::p('hs-leaf', 'M176 -4 Q194 12 214 4 Q232 18 254 4 Q276 16 296 3 Q320 16 342 3 Q362 14 390 -4 Z')
            . self::p('hs-ground-lit', 'M0 176 Q120 164 260 173 T560 166 V190 H0 Z');
    }

    /** The three reopened towers over the rooftops, whitewashed, every floor its own row of windows. */
    private static function towers(string $a): string
    {
        $tower = static fn (float $x, float $foot, float $k): string => self::img($a, 'apartment_exterior', $x, $foot, 646 * $k, 699 * $k)
            . self::img($a, 'apartment_topper_1', $x, $foot - 618 * $k, 645 * $k, 198 * $k)
            . self::img($a, 'apartment_topper_1', $x, $foot - 803 * $k, 645 * $k, 198 * $k)
            . self::img($a, 'door_asset_apartment_exterior', $x - 42 * $k, $foot - 34 * $k, 86 * $k, 157 * $k);
        return self::p('hs-cloud', 'M96 60 Q98 46 114 48 Q122 34 138 44 Q156 40 158 54 Q170 56 166 64 L94 64 Q88 62 96 60 Z M402 40 Q406 28 420 31 Q430 20 442 30 Q458 28 458 40 L464 46 L398 46 Z')
            . self::p('hs-hill-far', 'M0 122 Q80 96 170 108 Q300 122 420 102 Q500 92 560 106 V190 H0 Z')
            . self::p('hs-hill', 'M0 142 Q110 122 240 134 Q400 148 560 126 V190 H0 Z')
            . self::img($a, 'tree_canopy_single_1', 118, 166, 48, 91)
            . $tower(362, 166, 0.128)
            . self::p('hs-ground', 'M0 164 Q140 152 300 158 T560 154 V190 H0 Z')
            . $tower(228, 177, 0.16)
            . self::img($a, 'tree_canopy_single_1', 452, 180, 54, 102)
            . self::p('hs-ground-lit', 'M0 180 Q150 170 300 175 T560 171 V190 H0 Z');
    }

    /** A Firebog evening: pale Bottletrees far off, the one with the door and its balcony in front. */
    private static function bogs(string $a): string
    {
        $k = 0.262;
        $at = static fn (string $file, float $x, float $y, float $w, float $h): string => self::img($a, $file, 262 + ($x + 1814) * $k, 176 + ($y + 245) * $k, $w * $k, $h * $k);
        return self::p('hs-streak', 'M0 24 Q130 8 300 22 T560 10 V20 Q420 34 280 32 T0 38 Z M0 62 Q160 48 330 58 T560 48 V54 Q400 68 250 66 T0 70 Z')
            . self::p('hs-far', 'M70 190 Q58 96 96 58 Q124 40 152 58 Q188 98 178 190 Z M396 190 Q384 86 424 36 Q452 18 480 38 Q520 88 508 190 Z M494 190 Q490 128 520 100 Q548 90 560 98 V190 Z M0 190 V112 Q22 96 44 116 Q64 140 62 190 Z')
            . self::p('hs-far-shade', 'M150 60 Q188 98 178 190 L156 190 Q162 110 150 60 Z M478 40 Q520 88 508 190 L484 190 Q492 100 478 40 Z')
            . self::p('hs-hill-far', 'M0 142 Q120 128 260 138 T560 130 V190 H0 Z')
            . self::p('hs-ground', 'M0 162 Q90 150 210 156 Q380 164 560 150 V190 H0 Z')
            . self::p('hs-pool', 'M396 170 Q432 163 474 168 Q486 172 462 175 Q420 178 398 174 Q388 172 396 170 Z')
            . $at('legs_back_set2', -1810, -245, 609, 404)
            . $at('bottletree_body3', -1814, -416, 723, 460)
            . $at('walkway_2', -1826, -398, 669, 119)
            . $at('sign_apartment_shimla', -1955, -500, 150, 82)
            . $at('door_asset_bottletree_centered', -1778, -441, 158, 187)
            . self::p('hs-ground-lit', 'M0 181 Q150 172 300 177 T560 172 V190 H0 Z');
    }
}
