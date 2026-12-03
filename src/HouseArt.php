<?php

declare(strict_types=1);

namespace Groddle\Minn;

/**
 * A player's house as the game draws it (lane homethumbs1203, Austin 2026-12-03: "fix the house
 * thumbnails on the website to match their real thumbnails, like shown in my places popup"): the
 * Homes page's picture of a claimed Quarter lot. The houses are data/home-house.json, written by the
 * game's tools/house-art/site-data.mjs from its js/home-house.js (--check in the game's tests), and
 * the pieces are the built game's own files (assets/sprites/home-house/, Tiny Speck's CC0 house
 * chassis), so the page shows the same pictures the game's places window does.
 *
 * normalize() is the game's normalizeHouse (a save's house and home style, as js/homes.js keeps it),
 * picture() its housePicture (composeHouse, houseBounds and the places window's layout): the game's
 * tests compare the two for every style and choice.
 */
final class HouseArt
{
    public const DATA = '/data/home-house.json';

    /** @var array<string, mixed>|null */
    private static ?array $data = null;

    /** @return array<string, mixed> */
    public static function data(): array
    {
        if (self::$data === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__) . self::DATA), true);
            self::$data = is_array($json) && is_array($json['styles'] ?? null) ? $json : ['dir' => '', 'facingRight' => false, 'from' => [], 'styles' => []];
        }
        return self::$data;
    }

    /** Where the pieces are in the built game ("assets/sprites/home-house/"). */
    public static function dir(): string
    {
        return (string) (self::data()['dir'] ?? '');
    }

    /**
     * normalizeHouse: { chassis, config: { part: choice }, facingRight } from a save's house
     * (Neighbours::homeHouse, or null) and its home style; a house with no known chassis is the one
     * its home style moved to, facing left, with its start config.
     *
     * @return array{chassis: string, config: array<string, int>, facingRight: bool}|null null when there is no house data
     */
    public static function normalize(mixed $house, string $homeStyle = 'meadow'): ?array
    {
        $d = self::data();
        $styles = $d['styles'];
        if ($styles === []) {
            return null;
        }
        $h = is_object($house) ? get_object_vars($house) : (is_array($house) ? $house : []);
        $chassis = $h['chassis'] ?? null;
        if (!is_string($chassis) || !isset($styles[$chassis])) {
            $id = $d['from'][$homeStyle] ?? 'cottage';
            $id = isset($styles[$id]) ? $id : 'cottage';
            return ['chassis' => $id, 'config' => self::config($id, []), 'facingRight' => ($d['facingRight'] ?? false) === true];
        }
        $config = $h['config'] ?? [];
        return [
            'chassis' => $chassis,
            'config' => self::config($chassis, is_object($config) ? get_object_vars($config) : (is_array($config) ? $config : [])),
            'facingRight' => ($h['facingRight'] ?? false) === true,
        ];
    }

    /**
     * normalizeHouseConfig: every part 1..its choices, the start choice filling in.
     *
     * @param array<mixed> $seed
     * @return array<string, int>
     */
    public static function config(string $id, array $seed): array
    {
        $style = self::data()['styles'][$id] ?? null;
        $out = [];
        foreach (is_array($style) ? $style['parts'] : [] as [$key, $choices, $start]) {
            $v = $seed[$key] ?? null;
            $v = is_int($v) || (is_float($v) && is_finite($v)) ? (int) floor($v) : null;
            $out[$key] = $v !== null && $v >= 1 && $v <= $choices ? $v : (int) $start;
        }
        return $out;
    }

    /**
     * housePicture: the house's name, bounds w and h, and each piece back to front as { file, x3,
     * left, top, width, height, flip } in bound units from the bounds' top left (x3: its 3x twin
     * ships). Null for a house it can't draw.
     *
     * @param array{chassis: string, config: array<string, int>, facingRight: bool} $house normalize()'s
     * @return array{name: string, w: float, h: float, pieces: list<array<string, mixed>>}|null
     */
    public static function picture(array $house): ?array
    {
        $a = self::data()['styles'][$house['chassis'] ?? ''] ?? null;
        if (!is_array($a)) {
            return null;
        }
        [$fsx, $fsy, $fx, $fy] = $a['foot'];
        $mx = ($house['facingRight'] ?? false) === false ? -1 : 1;
        $ops = [];
        foreach ($a['layers'] as $layer) {
            $band = isset($layer['band']);
            $p = $band ? $layer['art'] : ($layer['art'][($house['config'][$layer['part']] ?? 1) - 1] ?? null);
            if (!is_array($p)) {
                continue;
            }
            [$sx, $sy, $cx, $cy] = $band ? [1, 1, 0, 0] : $layer['m'];
            [$file, $ox, $oy, $w, $h] = $p;
            $ops[] = [
                'file' => (string) $file, 'x3' => ($p[5] ?? 0) === 1,
                'anchorX' => $ox / $w, 'anchorY' => $oy / $h, 'w' => $w, 'h' => $h,
                'x' => $mx * ($fx + $fsx * $cx), 'y' => $fy + $fsy * $cy,
                'scaleX' => $mx * $fsx * $sx, 'scaleY' => $fsy * $sy,
            ];
        }
        // houseBounds (opBox of each piece).
        $l = INF;
        $r = -INF;
        $t = INF;
        $b = -INF;
        foreach ($ops as $op) {
            $x0 = $op['x'] - $op['anchorX'] * $op['w'] * $op['scaleX'];
            $x1 = $x0 + $op['w'] * $op['scaleX'];
            $y0 = $op['y'] - $op['anchorY'] * $op['h'] * $op['scaleY'];
            $y1 = $y0 + $op['h'] * $op['scaleY'];
            $l = min($l, $x0, $x1);
            $r = max($r, $x0, $x1);
            $t = min($t, $y0, $y1);
            $b = max($b, $y0, $y1);
        }
        if (!is_finite($l)) {
            return null;
        }
        $pieces = [];
        foreach ($ops as $op) {
            $sx = abs($op['scaleX']);
            $left = $op['scaleX'] < 0 ? $op['x'] - (1 - $op['anchorX']) * $op['w'] * $sx : $op['x'] - $op['anchorX'] * $op['w'] * $op['scaleX'];
            $top = $op['y'] - $op['anchorY'] * $op['h'] * $op['scaleY'];
            $pieces[] = ['file' => $op['file'], 'x3' => $op['x3'], 'left' => $left - $l, 'top' => $top - $t, 'width' => $op['w'] * $sx, 'height' => $op['h'] * abs($op['scaleY']), 'flip' => $op['scaleX'] < 0];
        }
        return ['name' => (string) $a['name'], 'w' => $r - $l, 'h' => $b - $t, 'pieces' => $pieces];
    }
}
