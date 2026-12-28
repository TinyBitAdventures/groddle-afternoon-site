<?php

declare(strict_types=1);

namespace Groddle\Minn;

/**
 * Whether a lamp is on inside a house (the game's idea I417, ours; Austin 2026-12-24: passers-by see it): the windows
 * glow at night on the owner's home street and on their lots in the Quarters. This is the one true or false that
 * leaves the site for everyone, visitors who may not go in among them: never which lamp, which room or how many.
 *
 * The game's own rule (js/house-lamps.js), read here from the save: a lamp or a flame placed indoors and switched on,
 * or a lit under-shelf light. A screen, a glowing ornament, a Disco Ball and a piece out in the yard are none.
 * The game's tests/windows-glow-i417.test.js holds the two together.
 */
final class HouseLamps
{
    /** The lamps, any style (js/home-night-lights-data.js, kind lamp). */
    public const LAMPS = [
        'furniture_tablelamp',
        'furniture_floorlamp',
        'furniture_ceilinglamp',
        'furniture_walllamp',
        'furniture_lamp',
        'library_furniture_lamp',
    ];

    /** The table ornaments that are candles, by style (kind fire). */
    public const FLAMES = ['furniture_tabledeco' => ['138', '283', '358', '708'], 'furniture_roomdeco' => ['9324']];

    /** A Fireplace is lit unless its owner put it out (js/home-fireplace.js). */
    public const FIREPLACE = 'furniture_fireplace';

    /** The pieces that take an under-shelf light (js/home-lights.js UNDER_LIGHT_CLASSES). */
    public const UNDER_LIT = ['furniture_shelf', 'bag_furniture_sdb'];

    /** Is a lamp on in the house, its upper floors with it? `$homes` is a save's homes feature. */
    public static function house(?object $homes): bool
    {
        $upper = is_object($homes?->floors ?? null) && is_array($homes->floors->upper ?? null) ? array_slice($homes->floors->upper, 0, 2) : [];
        foreach ([$homes?->decor ?? null, ...$upper] as $room) {
            if (self::room($room)) {
                return true;
            }
        }
        return false;
    }

    /** Is a lamp on in this one room ({placed: [...]})? */
    public static function room(mixed $room): bool
    {
        $placed = is_object($room) ? ($room->placed ?? null) : null;
        foreach (is_array($placed) ? $placed : [] as $piece) {
            if (is_object($piece) && self::on($piece)) {
                return true;
            }
        }
        return false;
    }

    /** Is this placed piece a lamp that is on, indoors? */
    private static function on(object $piece): bool
    {
        $class = $piece->classTsid ?? null;
        if (!is_string($class) || ($piece->yard ?? false) === true || self::isOff($piece->light ?? null)) {
            return false;
        }
        if (in_array($class, self::LAMPS, true)) {
            return true;
        }
        if (in_array($class, self::UNDER_LIT, true)) {
            return ($piece->underLight ?? false) === true;
        }
        if ($class === self::FIREPLACE) {
            return ($piece->lit ?? true) !== false;
        }
        $style = $piece->upgradeId ?? '';
        return (is_string($style) || is_int($style)) && in_array((string) $style, self::FLAMES[$class] ?? [], true);
    }

    /** The dimmer at Off: 0 and nothing else (js/home-lights.js cleanLightLevel; no `light` is Full). */
    private static function isOff(mixed $light): bool
    {
        return is_numeric($light) && (float) $light === 0.0;
    }
}
