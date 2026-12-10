<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;

/**
 * The Made for Groddle section of the restoration report (blocks/restoration-made):
 * the art made for the remake rather than restored from Tiny Speck, drawn in
 * full from public/restoration/made.json, which groddle-afternoon
 * tools/made-art/build-data.mjs writes from the game's provenance list and its
 * curated words: nothing here is typed in.
 *
 * Each piece is a card: the Tiny Speck original beside the made art at the
 * same display size (the original's pixels kept sharp, image-rendering:
 * pixelated, so the difference is honest), or, where there is no original,
 * what it was made from; then its caption and facts. A sprite sheet shows one
 * frame, and a one-row walk steps through its frames in CSS where motion is
 * welcome. No JavaScript: the page reads the same without it.
 *
 * The Our additions section (blocks/restoration-ours, Austin 2026-11-25,
 * #699, G1308) is drawn the same way from made.json `ours`: each addition of
 * ours (an icon set, a colourway) beside the Tiny Speck original it stands in
 * for, from groddle-afternoon tools/made-art/compare.json, so the same compare
 * popup (restoration/made-compare.js) flips between them. A new way to play
 * (kind "feature", lane promo1202: a house and an apartment) has no Tiny Speck
 * picture: its In Glitch words stand in that place, beside the game's picture.
 *
 * Plain PHP with no engine classes in draw(), so tests run it with php -r.
 */
final class RestorationMade
{
    public static function register(Seams $minn, StaticRoot $root): void
    {
        $file = $root->dir . '/restoration/made.json';
        $minn->block('blocks/restoration-made', static function () use ($file, $root): string {
            $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            return is_array($decoded)
                ? DataKeys::html(self::draw($decoded), DataKeys::map($root->dir))
                : '<p class="report-pending">The art made for Groddle appears once the game is built (public/restoration/made.json).</p>';
        });
        $minn->block('blocks/restoration-ours', static function () use ($file, $root): string {
            $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            return is_array($decoded)
                ? DataKeys::html(self::drawOurs($decoded), DataKeys::map($root->dir))
                : '<p class="report-pending">Our additions appear once the game is built (public/restoration/made.json).</p>';
        });
    }

    /** Every addition in made.json `ours`, each beside its Tiny Speck original, as the made pieces are drawn. */
    public static function drawOurs(array $d): string
    {
        $out = '';
        foreach ($d['ours'] ?? [] as $piece) {
            if (is_array($piece)) {
                $out .= self::piece($piece);
            }
        }
        return '<div class="made-list made-ours" data-kicker="Our addition">' . $out . '</div>';
    }

    /** Every piece in made.json (register() adds the game's content keys to the images, DataKeys). */
    public static function draw(array $d): string
    {
        $out = '';
        foreach ($d['pieces'] ?? [] as $piece) {
            if (is_array($piece)) {
                $out .= self::piece($piece);
            }
        }
        return '<div class="made-list">' . $out . '</div>';
    }

    private static function esc(mixed $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** An image address under the built game's assets, or null (nothing else reaches src). */
    private static function src(mixed $src): ?string
    {
        $src = (string) $src;
        return preg_match('#^/assets/[A-Za-z0-9_@./-]+\.(?:webp|png|jpe?g|svg)$#', $src) === 1 && !str_contains($src, '..') ? $src : null;
    }

    /**
     * Austin 2026-12-10: the pictures span the card, the words under them. The pair may grow past its
     * display size up to the pictures' own pixels (a pixelated original grows with its partner, its pixels
     * kept sharp), never taller than this, and centres in the card when it stops growing.
     */
    private const PAIR_MAX_H = 500;
    /** How far a pair whose every picture is pixelated may grow past its display size. */
    private const PIXEL_GROW = 3;
    /** The gap between two pictures of a pair (style.css .made-pair). */
    private const PAIR_GAP = 14;

    private static function piece(array $p): string
    {
        $anchor = preg_replace('/[^a-z0-9-]/', '', (string) ($p['anchor'] ?? '')) ?: 'made-piece';
        $height = max(1, (int) ($p['display']['h'] ?? 150));
        $figures = [];
        $glitch = null;
        if (is_array($p['original'] ?? null)) {
            $figures[] = self::figure($p['original'], $height, 'made-fig-' . (($p['original']['kind'] ?? '') === 'guide' ? 'guide' : 'original'));
        } elseif (is_array($p['inGlitch'] ?? null) && is_array($p['before'] ?? null)) {
            // A new way to play shown by two pictures of ours (made.json `ours` `before`, lane madeshow: a room
            // by day, then at night): both pictures span the card and the In Glitch words open the words.
            $figures[] = self::figure($p['before'], $height, 'made-fig-before');
            $glitch = self::inGlitch($p['inGlitch'], false);
        } elseif (is_array($p['inGlitch'] ?? null)) {
            $figures[] = self::inGlitch($p['inGlitch']);
        }
        if (is_array($p['image'] ?? null)) {
            $figures[] = self::figure($p['image'], $height, 'made-fig-made');
        }
        $figures = array_values(array_filter($figures));
        $pairWidth = array_sum(array_map(static fn (array $f): int => $f[1], $figures));
        // How far the pair may grow: to the smallest picture's own pixels, no taller than PAIR_MAX_H.
        $grows = array_filter(array_map(static fn (array $f): ?float => $f[2], $figures), static fn (?float $g): bool => $g !== null);
        $pictures = count(array_filter($figures, static fn (array $f): bool => $f[3]));
        $grow = $grows === [] ? ($pictures > 0 ? (float) self::PIXEL_GROW : 1.0) : min($grows);
        $grow = max(1.0, min($grow, self::PAIR_MAX_H / $height));
        $html = '';
        $pairMax = self::PAIR_GAP * max(0, count($figures) - 1);
        foreach ($figures as $f) {
            $max = $f[3] ? (int) round($f[1] * $grow) : self::GLITCH_MAX;
            $pairMax += $max;
            // The figure's style closes at its first '">'; its widest goes last.
            $at = (int) strpos($f[0], '">');
            $html .= substr($f[0], 0, $at) . ';--wmax:' . $max . substr($f[0], $at);
        }
        $facts = '';
        foreach ($p['facts'] ?? [] as $fact) {
            $facts .= '<div><dt>' . self::esc($fact['label'] ?? '') . '</dt><dd>' . self::esc($fact['text'] ?? '') . '</dd></div>';
        }
        $feature = !is_array($p['original'] ?? null) && is_array($p['inGlitch'] ?? null);
        return '<article class="made-piece' . ($feature ? ' made-piece-feature' : '') . '" id="' . $anchor . '" aria-labelledby="' . $anchor . '-h" style="--pair:' . $pairWidth . ';--pairmax:' . $pairMax . '">'
            . '<div class="made-pair">' . $html . '</div>'
            . '<div class="made-words"><div class="made-words-main">'
            . '<h3 id="' . $anchor . '-h">' . self::esc($p['name'] ?? '') . '</h3>'
            . (!empty($p['when']) ? '<p class="made-when">' . self::esc($p['when']) . '</p>' : (empty($p['madeLabel']) ? '' : '<p class="made-when">Made ' . self::esc($p['madeLabel']) . '</p>'))
            . ($glitch === null ? '' : $glitch[0])
            . '<p class="made-caption">' . self::esc($p['caption'] ?? '') . '</p></div>'
            . ($facts === '' ? '' : '<dl class="made-facts">' . $facts . '</dl>')
            . '</div></article>';
    }

    /** How wide the In Glitch words stand beside a new way to play's picture (style.css .made-fig-glitch). */
    private const GLITCH_WIDTH = 200;
    /** The widest the In Glitch words grow beside a picture that spans the card. */
    private const GLITCH_MAX = 320;

    /**
     * A new way to play's In Glitch words (made.json `ours` kind "feature", lane promo1202): a short
     * text where a Tiny Speck picture would stand, so the card still reads Glitch first, then Groddle.
     * With two pictures of ours (`$figure` false) the words open the card's words instead.
     *
     * @return array{0: string, 1: int, 2: null, 3: false}|null
     */
    private static function inGlitch(array $g, bool $figure = true): ?array
    {
        $text = trim((string) ($g['text'] ?? ''));
        if ($text === '') {
            return null;
        }
        if (!$figure) {
            return ['<div class="made-glitch-words"><p class="made-glitch-label">' . self::esc($g['label'] ?? 'In Glitch') . '</p><blockquote class="made-glitch"><p>' . self::esc($text) . '</p></blockquote></div>', 0, null, false];
        }
        return [
            '<figure class="made-fig made-fig-glitch" style="--w:' . self::GLITCH_WIDTH . '"><blockquote class="made-glitch"><p>' . self::esc($text) . '</p></blockquote>'
                . '<figcaption>' . self::esc($g['label'] ?? 'In Glitch') . '</figcaption></figure>',
            self::GLITCH_WIDTH,
            null,
            false,
        ];
    }

    /**
     * One picture at the piece's display height: [html, display width, how far
     * it may grow before passing its own pixels (null when pixelated: its pixels
     * are kept sharp at any size), true], or null when its address is not one of
     * the game's images. A sheet shows its first frame; a one-row sheet with a
     * frame rate also walks (style.css).
     *
     * @return array{0: string, 1: int, 2: ?float, 3: true}|null
     */
    private static function figure(array $img, int $height, string $class): ?array
    {
        $src = self::src($img['src'] ?? '');
        $w = (int) ($img['w'] ?? 0);
        $h = (int) ($img['h'] ?? 0);
        if ($src === null || $w < 1 || $h < 1) {
            return null;
        }
        $width = max(1, (int) round($height * $w / $h));
        $sheet = is_array($img['sheet'] ?? null) ? $img['sheet'] : null;
        $cols = max(1, (int) ($sheet['cols'] ?? 1));
        $rows = max(1, (int) ($sheet['rows'] ?? 1));
        $frames = max(1, (int) ($sheet['frames'] ?? 1));
        $fps = (int) ($sheet['fps'] ?? 0);
        $walks = $sheet !== null && $rows === 1 && $frames === $cols && $frames > 1 && $fps > 0;
        $style = '--w:' . $width . ';--h:' . $height . ($sheet === null ? '' : ';--cols:' . $cols . ';--rows:' . $rows . ($walks ? ';--frames:' . $frames . ';--fps:' . $fps : ''));
        $frame = '<span class="made-frame' . ($sheet === null ? '' : ' made-sheet') . ($walks ? ' made-walk' : '') . '">'
            . '<img' . (empty($img['pixelated']) ? '' : ' class="made-px"') . ' src="' . self::esc($src) . '" alt="' . self::esc($img['alt'] ?? '') . '"'
            . ' width="' . ($w * $cols) . '" height="' . ($h * $rows) . '" loading="lazy" decoding="async" /></span>';
        return [
            '<figure class="made-fig ' . $class . '" style="' . $style . '">' . $frame . '<figcaption>' . self::esc($img['label'] ?? '') . '</figcaption></figure>',
            $width,
            empty($img['pixelated']) ? $w / $width : null,
            true,
        ];
    }
}
