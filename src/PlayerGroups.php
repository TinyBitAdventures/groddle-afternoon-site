<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Content\Users;
use Minn\Db;
use Minn\Html;
use Minn\Json;

/**
 * The Groups section of a player's page (idea I964, Austin 2026-12-30: "smaller"; PlayerPages draws the page and
 * takes its forms): the groups that player is in, each with its crest, its size and a way to join.
 *
 * Who sees it: a signed-in player, who may already open any public group and see who is in it (Groups::show). Only
 * groups anybody can join, or ask to join: a private one never shows, on its member's own page either. Nobody the
 * two block, and nobody signed out. A group shows by itself; its member leaves one off their page with one click
 * (HIDDEN_META), and it stays off if they leave the group and come back.
 */
final class PlayerGroups
{
    /** The groups a player leaves off their page: user meta, a JSON list of group ids. */
    public const HIDDEN_META = 'groddle_page_groups_off';

    /** The most ids kept: more than anyone's groups (Groups::MAX_GROUPS), so old ones fall off the end. */
    public const HIDDEN_MAX = 200;

    /** What the form posts. */
    public const ACTIONS = ['join', 'ask', 'off', 'on'];

    /**
     * @return list<int>
     */
    public static function hidden(Db $db, int $owner): array
    {
        $raw = (new Users($db))->meta($owner, self::HIDDEN_META);
        $list = is_string($raw) && $raw !== '' ? Json::decode($raw, or: []) : [];
        return is_array($list) ? array_values(array_unique(array_filter(array_map(intval(...), $list), static fn (int $id): bool => $id > 0))) : [];
    }

    /** Leaves one of $owner's groups off their page, or puts it back. A group they are not in changes nothing. */
    public static function hide(Db $db, int $owner, int $group, bool $off): bool
    {
        if ($db->value('SELECT 1 FROM ' . $db->table(Groups::MEMBERS) . ' WHERE group_id = ? AND user_id = ?', [$group, $owner]) === null) {
            return false;
        }
        $list = array_values(array_diff(self::hidden($db, $owner), [$group]));
        if ($off) {
            array_unshift($list, $group);
        }
        (new Users($db))->setMeta($owner, self::HIDDEN_META, (string) json_encode(array_slice($list, 0, self::HIDDEN_MAX)));
        return true;
    }

    /**
     * The groups $reader sees on $owner's page, the biggest first: all but the private ones, less the ones $owner
     * leaves off (which $owner still sees, marked). `place`: what $reader is to the group.
     *
     * @return list<array{id: int, name: string, mode: string, members: int, hall: bool, crest: ?array, off: bool, place: string}>
     */
    public static function shown(Db $db, int $owner, int $reader): array
    {
        if ($reader <= 0 || Snaps::blocked($db, $reader, $owner)) {
            return [];
        }
        $groups = $db->table(Groups::TABLE);
        $members = $db->table(Groups::MEMBERS);
        $since = gmdate('Y-m-d H:i:s', time() - Groups::REQUEST_DAYS * 86400);
        $rows = $db->rows(
            "SELECT g.id, g.name, g.mode, (SELECT COUNT(*) FROM {$members} c WHERE c.group_id = g.id) AS members,"
            . " (SELECT 1 FROM {$members} x WHERE x.group_id = g.id AND x.user_id = ?) AS mine,"
            . ' (SELECT 1 FROM ' . $db->table(Groups::INVITES) . ' i WHERE i.group_id = g.id AND i.user_id = ?) AS invited,'
            . ' (SELECT 1 FROM ' . $db->table(Groups::REQUESTS) . ' r WHERE r.group_id = g.id AND r.user_id = ? AND r.declined_at IS NULL AND r.asked_at > ?) AS asked,'
            . ' (SELECT 1 FROM ' . $db->table(LedgerHall::TABLE) . " h WHERE h.group_id = g.id AND h.status = 'built' AND h.orphan_at IS NULL LIMIT 1) AS hall"
            . " FROM {$members} m JOIN {$groups} g ON g.id = m.group_id WHERE m.user_id = ? AND g.mode IN ('public', 'request') ORDER BY members DESC, g.name_key ASC",
            [$reader, $reader, $reader, $since, $owner],
        );
        $off = self::hidden($db, $owner);
        if ($owner !== $reader) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => !in_array((int) $r['id'], $off, true)));
        }
        $crests = HallExtras::crestsOf($db, array_map(static fn (array $r): int => (int) $r['id'], $rows));
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'mode' => (string) $r['mode'],
            'members' => (int) $r['members'],
            'hall' => $r['hall'] !== null,
            'crest' => $crests[(int) $r['id']] ?? null,
            'off' => in_array((int) $r['id'], $off, true),
            'place' => match (true) {
                $r['mine'] !== null => 'member',
                $r['mode'] === 'request' && $r['invited'] === null => $r['asked'] !== null ? 'asked' : 'ask',
                default => 'join',
            },
        ], $rows);
    }

    /** "64 members. Anyone can join.", "23 members, with a Group Hall. By request." */
    public static function line(array $group): string
    {
        return number_format($group['members']) . ($group['members'] === 1 ? ' member' : ' members') . ($group['hall'] ? ', with a Group Hall' : '')
            . ($group['mode'] === 'request' ? '. By request.' : '. Anyone can join.');
    }

    /**
     * The section, or '' when there is nothing in it. $s: base (the page's address), name, own, nonce, said and bad
     * (what a press did, and whether it did not work).
     *
     * @param list<array<string, mixed>> $groups shown()
     * @param array{base: string, name: string, own: bool, nonce: string, said: string, bad: bool} $s
     */
    public static function section(array $groups, array $s): string
    {
        if ($groups === [] && $s['said'] === '') {
            return '';
        }
        $rows = '';
        foreach ($groups as $g) {
            $button = match (true) {
                $s['nonce'] === '' => '',
                $s['own'] => self::form($s, $g, $g['off'] ? 'on' : 'off', $g['off'] ? 'Show on my page' : 'Leave off my page'),
                $g['place'] === 'join' => self::form($s, $g, 'join', 'Join'),
                $g['place'] === 'ask' => self::form($s, $g, 'ask', 'Ask to join'),
                default => '<span class="profile-group-place">' . ($g['place'] === 'asked' ? 'You asked to join' : 'You are in it') . '</span>',
            };
            $rows .= "\n        <li class=\"profile-group" . ($g['off'] ? ' is-off' : '') . '">' . self::crest($g['crest'], $g['name'], $g['id'])
                . '<span class="profile-group-words"><b>' . Html::esc($g['name']) . '</b><span>' . Html::esc(self::line($g)) . ($g['off'] ? ' Not on your page.' : '') . '</span></span>'
                . $button . '</li>';
        }
        return "    <section class=\"profile-section\" id=\"groups\" aria-labelledby=\"profile-groups\">\n"
            . "      <div class=\"profile-section-head\"><h2 id=\"profile-groups\">Groups</h2></div>\n"
            . ($s['said'] === '' ? '' : '      <p class="profile-group-said" role="status"' . ($s['bad'] ? ' data-tone="bad"' : '') . '>' . Html::esc($s['said']) . "</p>\n")
            . ($s['own'] && $groups !== [] ? "      <p class=\"profile-snaps-note\">Signed-in players see the groups anybody can join or ask to join. A private group never shows.</p>\n" : '')
            . ($rows === '' ? '' : "      <ul class=\"profile-groups\">{$rows}\n      </ul>\n")
            . "    </section>\n";
    }

    /** One button: a form of its own (PlayerPages::group), so it works with no script. */
    private static function form(array $s, array $g, string $do, string $label): string
    {
        return '<form method="post" action="' . Html::attr($s['base'] . "groups/{$g['id']}/") . '"><input type="hidden" name="_wpnonce" value="' . Html::attr($s['nonce']) . '" />'
            . '<input type="hidden" name="do" value="' . $do . '" /><button type="submit" class="profile-group-btn" aria-label="' . Html::attr("{$label}: {$g['name']}") . '">' . $label . '</button></form>';
    }

    /** What a press that worked says. */
    public static function done(string $do, string $name): string
    {
        return match ($do) {
            'join' => "You joined {$name}. Its chat is in your Chats in the game, and on the Chat page.",
            'ask' => "You asked to join {$name}. Its administrator or an officer will answer.",
            'off' => "{$name} is off your page.",
            default => "{$name} is on your page again.",
        };
    }

    /** The crest's colours (the game's js/hall-extras.js CREST_COLOURS), and where each shield's symbol sits (CREST_SHAPE_ART cy). */
    private const HEX = [
        'cream' => '#f4ead2', 'gold' => '#e0b341', 'orange' => '#e07b39', 'red' => '#c0443c', 'plum' => '#8e3b6e', 'purple' => '#6b4fa3',
        'blue' => '#3c6fb4', 'teal' => '#2f8f8a', 'green' => '#5a9a3c', 'brown' => '#7a5232', 'slate' => '#5b6670', 'ink' => '#2a2633',
    ];
    private const SYMBOL_AT = ['heater' => 33, 'round' => 36, 'banner' => 38];

    /**
     * The group's crest as the game draws it (js/hall-extras.js crestSvg: the shield's face and rim tinted, the symbol
     * over them, in a 64 x 72 box), else the first letter of its name.
     */
    public static function crest(?array $crest, string $name, int $key): string
    {
        if ($crest === null || !isset(self::HEX[$crest['field']], self::HEX[$crest['charge']], self::SYMBOL_AT[$crest['shape']])) {
            return '<span class="profile-group-crest is-plain" aria-hidden="true">' . Html::esc(mb_strtoupper(mb_substr($name, 0, 1))) . '</span>';
        }
        $art = '/assets/sprites/made/group-hall/crest_';
        $tint = static fn (string $id, string $hex): string => "<filter id=\"{$id}\" color-interpolation-filters=\"sRGB\" x=\"0\" y=\"0\" width=\"1\" height=\"1\"><feFlood flood-color=\"{$hex}\" result=\"c\"/><feBlend in=\"SourceGraphic\" in2=\"c\" mode=\"multiply\" result=\"m\"/><feComposite in=\"m\" in2=\"SourceAlpha\" operator=\"in\"/></filter>";
        $layer = static fn (string $part, string $id): string => "<image href=\"{$art}{$crest['shape']}_{$part}@3x.webp\" width=\"64\" height=\"72\" preserveAspectRatio=\"none\" filter=\"url(#{$id})\"/>";
        $y = self::SYMBOL_AT[$crest['shape']] - 20;
        return '<svg class="profile-group-crest" viewBox="0 0 64 72" width="48" height="54" aria-hidden="true"><defs>' . $tint("crest-{$key}-f", self::HEX[$crest['field']]) . $tint("crest-{$key}-r", self::HEX[$crest['charge']]) . '</defs>'
            . $layer('face', "crest-{$key}-f") . $layer('rim', "crest-{$key}-r")
            . ($crest['symbol'] === '' ? '' : "<image href=\"{$art}symbol_{$crest['symbol']}@3x.webp\" x=\"12\" y=\"{$y}\" width=\"40\" height=\"40\"/>") . '</svg>';
    }
}
