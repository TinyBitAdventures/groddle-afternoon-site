<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Html;

/**
 * A player's homes on their public page (lane homecard, Austin 2026-12-07: "there's no good UI to
 * see a player's homes broken out: house, Tower, apartment, treehouse. Unless the player has marked
 * them hidden, expand the preview to all of them, showing the outsides only"). One card per home
 * they hold, each its outside as the game draws it, never a room inside:
 *
 * - House: the home street, the diorama the game sends (HomeLayout, read off its own stage), or
 *   the picture it uploaded, as the profile always showed.
 * - Tower: the same street's diorama seen through a narrower view centred on the Tower
 *   (HomeLayout::focused), the Tower as it stands beside the house; only where the layout has one.
 * - Quarter lot: the house on the lot as the block draws it (the Homes page's rule, HomesMap::shown):
 *   the owner's own house (HouseArt, from their save) or, when their house style is the lot's own
 *   house (home_house), the lot's deco; with the lot's number, block and name.
 * - Apartment: its door in the tower's hall (the floor's street JSON names the door art), with its
 *   number, tower and floor. The balcony is part of the room's own picture (js/apartment.js
 *   apartment_room): no street shows it from outside, so it is not drawn.
 * - Treehouse: the treehouse on its Doon Way lot, the deco its block's street JSON lays there.
 * - Model home: the house on its lot as its street JSON draws it (never the owner's own house).
 *
 * Hidden: a lot, an apartment, a treehouse and a model home each have their own "show my name" (Quarter's
 * show_name, the sign or the plaque, POST quarter/look): off, the card is left out for everyone but
 * the owner, who sees it marked as hidden (the Homes page leaves the name off the same way). The
 * home street and the Tower have no such setting: they show as the profile always showed them.
 * Places come from HomesMap (the game's street JSON); nothing here names a quarter or a tower.
 */
final class PlayerHomes
{
    /** The kinds of home a Quarter row is, in the order the cards show, with their card titles. */
    public const KINDS = [Quarter::KIND_LOT => 'Quarter lot', Quarter::KIND_APARTMENT => 'Apartment', Quarter::KIND_TREEHOUSE => 'Treehouse', Quarter::KIND_MODEL => 'Estate'];

    /** The door an apartment floor draws when its lot names none (HomesPages::DOOR). */
    public const DOOR = HomesPages::DOOR;

    /** The deco art a lot names (HomesMap::SPRITE), under assets/decos/groddle/. */
    private const DECOS = 'assets/decos/groddle/';

    /**
     * The player's Quarter rows (all abodes held across all kinds, I502): street, lot, kind, show_name, home_house, lot_name.
     *
     * @return list<array<string, mixed>>
     */
    public static function claims(Db $db, int $id): array
    {
        return $db->rows('SELECT street, lot, kind, room, show_name, home_house, lot_name FROM ' . $db->table(Quarter::TABLE) . ' WHERE user_id = ? ORDER BY kind, room, street, lot', [$id]);
    }

    /**
     * PURE: each home the rows hold, found in the places (HomesMap::places), in KINDS order (then street, lot):
     * { kind, title, area, part, lot, sprite, lotName, homeHouse, hidden }. A row whose place the
     * build no longer has is left out; a hidden one only for the owner (`own`), marked hidden.
     *
     * @param array{areas?: list<array<string, mixed>>} $places
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function found(array $places, array $rows, bool $own): array
    {
        $at = [];
        foreach ($places['areas'] ?? [] as $area) {
            foreach ($area['parts'] ?? [] as $part) {
                foreach ($part['lots'] ?? [] as $spot) {
                    $at[$part['street'] . ':' . $spot['lot']] = [$area, $part, $spot];
                }
            }
        }
        $byKind = [];
        foreach (array_keys(self::KINDS) as $k) {
            $byKind[$k] = [];
        }
        foreach ($rows as $r) {
            $kind = (string) ($r['kind'] ?? Quarter::KIND_LOT);
            $street = (string) ($r['street'] ?? '');
            $lot = (int) ($r['lot'] ?? 0);
            $place = $at[$street . ':' . $lot] ?? null;
            if (!isset(self::KINDS[$kind]) || $place === null) {
                continue;
            }
            $hidden = (int) ($r['show_name'] ?? 1) !== 1;
            if ($hidden && !$own) {
                continue;
            }
            [$area, $part, $spot] = $place;
            $byKind[$kind][] = [
                'sortStreet' => $street,
                'item' => [
                    'kind' => $kind,
                    'title' => self::KINDS[$kind],
                    'area' => (string) $area['name'],
                    'part' => (string) $part['label'],
                    'lot' => (int) $spot['lot'],
                    'sprite' => (string) ($spot['sprite'] ?? ''),
                    'lotName' => $kind === Quarter::KIND_LOT ? Quarter::cleanLotName((string) ($r['lot_name'] ?? '')) : '',
                    'homeHouse' => (int) ($r['home_house'] ?? 0) === 1,
                    'room' => (int) ($r['room'] ?? 0),
                    'hidden' => $hidden,
                ],
            ];
        }
        $out = [];
        foreach (array_keys(self::KINDS) as $k) {
            usort($byKind[$k], static fn (array $a, array $b): int => [$a['sortStreet'], $a['item']['lot']] <=> [$b['sortStreet'], $b['item']['lot']]);
            foreach ($byKind[$k] as $entry) {
                $out[] = $entry['item'];
            }
        }
        return $out;
    }

    /** Where a home is, in words: "Lot 1105, Mien Evoke Quarter, 1100 block", "Apartment 110, Gregarious Towers, floor 1". */
    public static function where(array $home): string
    {
        $what = match ($home['kind']) {
            Quarter::KIND_APARTMENT => 'Apartment',
            Quarter::KIND_MODEL => 'Estate',
            default => 'Lot',
        };
        $part = $home['kind'] === Quarter::KIND_APARTMENT ? strtolower($home['part']) : $home['part'];
        return "{$what} {$home['lot']}, {$home['area']}, {$part}";
    }

    /**
     * The section: the house (the home street) first and wide, then a card for each other home.
     * `house` is the home street's figure as the profile draws it (diorama, picture or note),
     * `houseName` its house's name ('' when the layout names none), `tower` the Tower's view
     * (HomeLayout::render focused) or null, `towerName` its words ("Spire · Tower · 4 floors"),
     * `homes` found(), each with `pic`: a HouseArt picture for a lot drawing the owner's house.
     *
     * `links` is the way to the Tower's page (PlayerPages::visitLinks), drawn in the Tower card (#1226:
     * after the grid it sat under whichever card wrapped below the Tower); below the grid when there is no card.
     *
     * `root` is the static root (a deco's sharper twin is offered only where it ships).
     *
     * @param array{name: string, own: bool, house: string, houseName: string, tower: ?string, towerName: string, homes: list<array<string, mixed>>, links: string, root: string, assets?: string} $o
     */
    public static function section(array $o): string
    {
        $name = Html::esc($o['name']);
        $assets = $o['assets'] ?? '/';
        $root = $o['root'];
        $cards = '';
        if ($o['tower'] !== null) {
            $cards .= self::card('tower', 'Tower', $o['towerName'] === '' ? 'On ' . $o['name'] . "'s home street" : $o['towerName'], $o['tower'] . ($o['links'] !== '' ? "\n          " . trim($o['links']) : ''), false, false);
        }
        $seenKind = [];
        foreach ($o['homes'] as $home) {
            $pic = match ($home['kind']) {
                Quarter::KIND_LOT => self::lotPicture($home, $assets, $root),
                Quarter::KIND_APARTMENT => self::doorPicture($home, $assets, $root),
                Quarter::KIND_TREEHOUSE => self::deco($home['sprite'], $assets, $root, 'ph-treehouse'),
                Quarter::KIND_MODEL => self::deco($home['sprite'], $assets, $root, 'ph-house'),
                default => '',
            };
            $words = self::where($home) . ($home['lotName'] !== '' ? ' · ' . $home['lotName'] : '');
            $seenKind[$home['kind']] = ($seenKind[$home['kind']] ?? 0) + 1;
            $suffix = $seenKind[$home['kind']] > 1 ? '-' . $seenKind[$home['kind']] : '';
            $cards .= self::card($home['kind'], $home['title'], $words, '<div class="ph-pic ph-pic-' . $home['kind'] . '">' . $pic . '</div>', $home['hidden'], true, '', $suffix);
        }
        $house = $o['houseName'] !== '' ? $o['houseName'] . ' on ' . $o['name'] . "'s home street" : 'On ' . $o['name'] . "'s home street";
        return "    <section class=\"profile-section\" aria-labelledby=\"profile-home\">\n      <h2 id=\"profile-home\">{$name}'s homes</h2>\n"
            . "      <div class=\"profile-homes\">\n"
            . self::card('house', 'House', $house, $o['house'], false, false, ' ph-card-wide')
            . $cards
            . "      </div>\n"
            . ($o['tower'] === null ? $o['links'] : '')
            . "    </section>\n";
    }

    /** One card: its title and where, then its picture. A hidden one tells its owner why only they see it. */
    private static function card(string $kind, string $title, string $words, string $body, bool $hidden, bool $small, string $class = '', string $idSuffix = ''): string
    {
        $id = 'ph-' . $kind . $idSuffix;
        $note = $hidden ? '<p class="ph-hidden">Only you see this card. Your name is hidden on this home, so it is left off your page for everyone else.</p>' : '';
        return '        <article class="ph-card' . $class . ($small ? ' ph-card-small' : '') . '" data-home="' . Html::attr($kind) . '"' . ($hidden ? ' data-hidden=""' : '') . ' aria-labelledby="' . $id . '">'
            . '<h3 id="' . $id . '">' . Html::esc($title) . '</h3>'
            . '<p class="ph-where">' . Html::esc($words) . '</p>'
            . $note . "\n          " . $body . "\n        </article>\n";
    }

    /** A deco the block or floor lays (assets/decos/groddle/<sprite>.webp, with its 1.5x twin where it ships). */
    private static function deco(string $sprite, string $assets, string $root, string $class): string
    {
        if (preg_match(HomesMap::SPRITE, $sprite) !== 1) {
            return '';
        }
        $src = $assets . self::DECOS . $sprite . '.webp';
        $twin = is_file($root . '/' . self::DECOS . $sprite . '@1.5x.webp') ? ' srcset="' . Html::attr($src . ' 1x, ' . $assets . self::DECOS . $sprite . '@1.5x.webp 1.5x') . '"' : '';
        return '<img class="ph-art ' . $class . '" src="' . Html::attr($src) . '"' . $twin . ' alt="" loading="lazy" decoding="async" />';
    }

    /**
     * A Quarter lot's house as its block draws it: the owner's own house (`pic`, HouseArt::picture,
     * the Homes page's pieces) unless their house style is the lot's own house, then the lot's deco.
     */
    private static function lotPicture(array $home, string $assets, string $root): string
    {
        $pic = $home['pic'] ?? null;
        if (!$home['homeHouse'] && is_array($pic)) {
            return HomesPages::house($pic, $assets);
        }
        return self::deco($home['sprite'], $assets, $root, 'ph-house');
    }

    /** An apartment's door in its hall, its number on the plate as the Homes page shows it. */
    private static function doorPicture(array $home, string $assets, string $root): string
    {
        $sprite = $home['sprite'] !== '' ? $home['sprite'] : basename(self::DOOR, '.webp');
        return '<span class="ph-door">' . self::deco($sprite, $assets, $root, 'ph-door-art') . '<span class="ph-door-no" aria-hidden="true">' . (int) $home['lot'] . '</span></span>';
    }
}
