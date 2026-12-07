<?php

declare(strict_types=1);

namespace Groddle\Minn;

/**
 * Occasion banners on held treehouses (Austin 2026-12-07, a player's birthday: "a banner over it that says Happy
 * Birthday Flask"). An administrator holds a treehouse lot (a groddle_quarter_lots row) and sets a short line for it in
 * the site option groddle_lot_banners, a JSON object of "<street>:<lot>" to the words:
 *
 *   wp option update groddle_lot_banners '{"GTRDW1100BLOCK1:1135":"Happy Birthday, flask!"}'
 *
 * The Homes page (HomesPages::treehouseLot) draws the words as a ribbon across the lot's card in place of the owner's
 * name, and the block answer (Quarter::block) carries them as the lot's `banner`, which the game paints on the
 * treehouse's plank in place of the owner's name. The owner's name stays as its show_name says (a hidden one stays
 * hidden). No option, or a key that is not a held treehouse: nothing changes.
 *
 * A banner shows only while an administrator holds the lot (Austin 2026-12-07: the hold is temporary; he deletes
 * the row and the player buys it from the day's listing): its holder must be on the team (Team, manage_options, as
 * the Staff plaque decides it). The moment the lot is free or anyone else holds it, the banner is gone by itself,
 * with no option edit (shown()). Delete the option (or the key) to tidy up afterwards.
 */
final class LotBanners
{
    public const OPTION = 'groddle_lot_banners';

    /** The longest banner (characters): two lines on the plank and the card. */
    public const MAX = 40;

    /** At most this many banners are read. */
    public const COUNT_MAX = 50;

    /** A key: a street TSID and a lot number. */
    public const KEY = '/^G[A-Z0-9]{12,14}:\d{1,6}$/';

    /**
     * The banners in an option's stored value (JSON; a PHP-serialized array, as `wp option update --format=json`
     * stores it, is read too): "<street>:<lot>" => cleaned words. Anything else is dropped.
     *
     * @return array<string, string>
     */
    public static function parse(?string $raw): array
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data) && str_starts_with($raw, 'a:')) {
            $data = @unserialize($raw, ['allowed_classes' => false]);
        }
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $key => $words) {
            if (count($out) >= self::COUNT_MAX) {
                break;
            }
            $key = (string) $key;
            if (!preg_match(self::KEY, $key) || !is_string($words)) {
                continue;
            }
            $words = self::clean($words);
            if ($words !== '') {
                $out[$key] = $words;
            }
        }
        return $out;
    }

    /** A banner's words: control characters out, spaces folded, cut to MAX characters. */
    public static function clean(string $words): string
    {
        $words = (string) preg_replace('/[\p{C}]+/u', ' ', mb_scrub($words, 'UTF-8'));
        $words = trim((string) preg_replace('/\s+/u', ' ', $words));
        return trim(mb_substr($words, 0, self::MAX, 'UTF-8'));
    }

    /** The site's banners (its option), whoever holds the lots. @return array<string, string> */
    public static function of(\Minn\Content\Site $site): array
    {
        return self::parse($site->option(self::OPTION));
    }

    /**
     * The banners that show now: the option's, kept only for a treehouse lot an administrator holds (Team). One query
     * for the holders; none when the option is empty.
     *
     * @return array<string, string>
     */
    public static function shown(\Minn\Db $db, \Minn\Content\Site $site): array
    {
        $banners = self::of($site);
        if ($banners === []) {
            return [];
        }
        $streets = array_values(array_unique(array_map(static fn (string $k): string => explode(':', $k)[0], array_keys($banners))));
        $holders = [];
        foreach ($db->rows('SELECT street, lot, user_id FROM ' . $db->table(Quarter::TABLE) . ' WHERE kind = ? AND street IN (?)', [Quarter::KIND_TREEHOUSE, $streets]) as $r) {
            $key = $r['street'] . ':' . (int) $r['lot'];
            if (isset($banners[$key])) {
                $holders[$key] = (int) $r['user_id'];
            }
        }
        return self::heldByTeam($banners, $holders, Team::of($db, array_values($holders)));
    }

    /**
     * PURE: the banners whose lot is held (`holders`: key => user id) by one of `team`.
     *
     * @param array<string, string> $banners
     * @param array<string, int> $holders
     * @param list<int> $team
     * @return array<string, string>
     */
    public static function heldByTeam(array $banners, array $holders, array $team): array
    {
        $out = [];
        foreach ($banners as $key => $words) {
            if (isset($holders[$key]) && in_array($holders[$key], $team, true)) {
                $out[$key] = $words;
            }
        }
        return $out;
    }

    /** A lot's banner, '' for none. @param array<string, string> $banners */
    public static function for(array $banners, string $street, int $lot): string
    {
        return $banners[$street . ':' . $lot] ?? '';
    }

    /**
     * A HomesMap snapshot with each held treehouse lot that has a banner carrying it (`claim.banner`); with no
     * banners the snapshot as it was.
     *
     * @param array<string, mixed> $snap
     * @param array<string, string> $banners
     * @return array<string, mixed>
     */
    public static function apply(array $snap, array $banners): array
    {
        if ($banners === []) {
            return $snap;
        }
        foreach ($snap['areas'] ?? [] as $a => $area) {
            if (($area['kind'] ?? '') !== 'treehouse') {
                continue;
            }
            foreach ($area['parts'] as $p => $part) {
                foreach ($part['lots'] as $l => $lot) {
                    $words = self::for($banners, (string) $part['street'], (int) $lot['lot']);
                    if ($words !== '' && is_array($lot['claim'] ?? null)) {
                        $snap['areas'][$a]['parts'][$p]['lots'][$l]['claim']['banner'] = $words;
                    }
                }
            }
        }
        return $snap;
    }
}
