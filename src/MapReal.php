<?php

declare(strict_types=1);

namespace Groddle\Minn;

/**
 * A community map's own items, badges, stations, recipes, quests, shops, buffs and shrines (the game's js/map-real.js):
 * what each may look like, as the store checks it before it keeps one. The shapes are written down as data
 * (SHAPES), read by one small checker, so a field here is a field there; the game's tests hold the limits, words
 * and ranges equal. Whether the names in them lead anywhere is the game's validator's to say.
 *
 * A shape is [kind, ...]: words (1 to n characters, kind ones), id (a pattern), int and num (from, to), enum (one of),
 * yes (true only), bool, list (of a shape, from, to), obj (the fields it must have, the fields it may have), any (of
 * these shapes), conds (conditions or settings of a pattern).
 */
final class MapReal
{
    /** Op kind to the zone's list of them (REAL_KINDS). */
    public const KINDS = ['item' => 'items', 'badge' => 'badges', 'station' => 'stations', 'recipe' => 'recipes', 'quest' => 'quests', 'shop' => 'shops', 'buff' => 'buffs'];
    /** The zone keys (REAL_KEYS). */
    public const KEYS = ['items', 'badges', 'stations', 'recipes', 'quests', 'shops', 'buffs', 'journal'];
    /** REAL_LIMITS, REAL_WORDS and REAL_RANGES. */
    public const LIMITS = ['items' => 48, 'badges' => 16, 'stations' => 6, 'recipes' => 32, 'quests' => 16, 'shops' => 6, 'buffs' => 8, 'sells' => 16, 'offer' => 6, 'closing' => 4, 'steps' => 8, 'takes' => 7, 'rewardItems' => 4, 'rewardRecipes' => 4, 'conditions' => 10];
    public const WORDS = [
        'itemName' => 40, 'itemAbout' => 160, 'eatSays' => 160, 'badgeName' => 48, 'badgeAbout' => 120, 'badgeSays' => 240, 'stationName' => 40, 'shopName' => 40, 'recipeName' => 40, 'buffName' => 32, 'buffAbout' => 120,
        'questTitle' => 48, 'questAbout' => 240, 'questFrom' => 40, 'offerSays' => 300, 'offerAnswer' => 60, 'stepText' => 100, 'bookName' => 24, 'why' => 80,
    ];
    public const RANGES = [
        'stack' => [1, 250], 'cost' => [0, 2000], 'price' => [1, 5000], 'eatEnergy' => [-100, 200], 'eatMood' => [-100, 200], 'eatImg' => [0, 50], 'n' => [1, 99],
        'recipeSecs' => [1, 6], 'recipeEnergy' => [0, 30], 'recipeImg' => [0, 30], 'img' => [0, 500], 'currants' => [0, 500], 'mood' => [0, 200], 'energy' => [0, 200], 'favor' => [0, 50],
        'buffSecs' => [10, 3600], 'buffEvery' => [5, 600], 'buffTick' => [-10, 10], 'buffMove' => [0.5, 1.5],
    ];
    public const GIANTS = ['alph', 'cosma', 'friendly', 'grendaline', 'humbaba', 'lem', 'mab', 'pot', 'spriggan', 'ti', 'zille'];
    public const ITEM = '/^[a-z][a-z0-9_]{0,39}\z/';
    public const EVENT = '/^[a-z][a-z0-9_]{0,39}(?::[A-Za-z0-9_]{1,60}){0,2}\z/';
    /** What a step may count, each with how many (COUNTS). */
    public const COUNTS = ['item' => self::ITEM, 'make' => self::ITEM, 'event' => self::EVENT, 'flag' => BuilderOps::ROUTINE_FLAG, 'sell' => self::ITEM, 'donate' => self::ITEM];

    /** What a creature's verb may have of all this (ROUTINE_RANGES, ROUTINE_LIMITS); the rest is BuilderOps'. @return array<string, list<mixed>> */
    public static function verb(): array
    {
        $flag = ['id', BuilderOps::ROUTINE_FLAG];
        return [
            'takes' => self::portions(4), 'secs' => ['num', 0.3, 12], 'energy' => ['int', -50, 50], 'mood' => ['int', -50, 50], 'img' => ['int', 0, 30], 'currants' => ['int', 0, 200],
            'every' => ['any', [['enum', ['day']], ['int', 10, 86400]]], 'times' => ['int', 1, 20], 'gone' => ['bool'], 'hearts' => ['enum', [1]],
            'maybe' => ['list', ['obj', ['id', 'chance'], ['id' => ['id', self::ITEM], 'n' => self::range('n'), 'chance' => ['num', 0.01, 1]]], 0, 4],
            'offers' => $flag, 'goes' => ['id', '/^signpost_[0-9]{1,6}\z/'], 'make' => $flag, 'shop' => $flag, 'teaches' => ['list', $flag, 0, 4],
            'buffs' => ['list', ['id', '/^-?[a-z][a-z0-9_]{0,23}\z/'], 1, 4], 'pose' => ['enum', ['sit', 'nap', 'ride']],
        ];
    }

    /** @return list<mixed> */
    private static function range(string $k): array
    {
        return ['int', ...self::RANGES[$k]];
    }

    /** One item, or how many of it; or up to $max of them. @return list<mixed> */
    private static function portions(int $max = 1): array
    {
        $id = ['id', self::ITEM];
        $one = ['any', [$id, ['obj', ['id'], ['id' => $id, 'n' => self::range('n')]]]];
        return $max === 1 ? $one : ['any', [...$one[1], ['list', $one, 1, $max]]];
    }

    /** The shape of one of a kind. @return list<mixed> */
    private static function shape(string $kind): array
    {
        $w = static fn (string $k): array => ['words', self::WORDS[$k]];
        $r = self::range(...);
        $flag = ['id', BuilderOps::ROUTINE_FLAG];
        $item = ['id', self::ITEM];
        $L = self::LIMITS;
        $pic = ['obj', ['sprite', 'w', 'h'], ['sprite' => ['id', '/^[A-Za-z0-9_.-]{1,96}\z/'], 'frame' => ['list', ['num', 0, 100000], 4, 4], 'w' => ['num', ...BuilderOps::ROUTINE_RANGES['pic']], 'h' => ['num', ...BuilderOps::ROUTINE_RANGES['pic']]]];
        $when = ['conds', BuilderOps::MAP_CONDITION];
        $sprite = ['id', '/^[A-Za-z0-9_.-]{1,96}\z/'];
        $two = ['list', ['num', -1, 2], 2, 2];
        $spot = ['list', ['num', -100000, 100000], 2, 3];
        $beat = ['obj', ['says'], ['says' => $w('offerSays'), 'answer' => $w('offerAnswer')]];
        $pays = ['img' => $r('img'), 'currants' => $r('currants'), 'mood' => $r('mood'), 'energy' => $r('energy')];
        return match ($kind) {
            'item' => ['obj', ['id', 'name', 'pic'], ['id' => $item, 'name' => $w('itemName'), 'plural' => $w('itemName'), 'about' => $w('itemAbout'), 'pic' => $pic, 'stack' => $r('stack'), 'cost' => $r('cost'), 'keep' => ['bool'],
                'eat' => ['obj', ['verb'], ['verb' => ['enum', ['Eat', 'Drink']], 'energy' => $r('eatEnergy'), 'mood' => $r('eatMood'), 'img' => $r('eatImg'), 'says' => $w('eatSays')]]]],
            'badge' => ['obj', ['id', 'name', 'pic'], ['id' => $flag, 'name' => $w('badgeName'), 'about' => $w('badgeAbout'), 'says' => $w('badgeSays'), 'pic' => $pic, 'rewards' => ['obj', [], $pays]]],
            'buff' => ['obj', ['id', 'name', 'secs'], ['id' => $flag, 'name' => $w('buffName'), 'about' => $w('buffAbout'), 'pic' => $pic, 'secs' => $r('buffSecs'), 'bad' => ['bool'], 'every' => $r('buffEvery'), 'energy' => $r('buffTick'), 'mood' => $r('buffTick'), 'speed' => ['num', ...self::RANGES['buffMove']], 'jump' => ['num', ...self::RANGES['buffMove']]]],
            'station' => ['obj', ['id', 'name'], ['id' => $flag, 'name' => $w('stationName'), 'pic' => $pic]],
            'recipe' => ['obj', ['id', 'at', 'takes', 'gives'], ['id' => $flag, 'at' => $flag, 'name' => $w('recipeName'), 'takes' => ['list', self::portions(), 1, $L['takes']], 'gives' => self::portions(), 'secs' => ['num', ...self::RANGES['recipeSecs']], 'energy' => $r('recipeEnergy'), 'img' => $r('recipeImg'), 'secret' => ['bool']]],
            'shop' => ['obj', ['id', 'name'], ['id' => $flag, 'name' => $w('shopName'), 'sells' => ['list', ['obj', ['id'], ['id' => $item, 'price' => $r('price')]], 0, $L['sells']], 'buys' => ['bool']]],
            'quest' => ['obj', ['id', 'title', 'steps'], [
                'id' => $flag, 'title' => $w('questTitle'), 'about' => $w('questAbout'), 'from' => $w('questFrom'), 'offer' => ['list', $beat, 1, $L['offer']], 'start' => $when, 'repeat' => ['enum', ['day']],
                'steps' => ['list', ['obj', ['text'], ['text' => $w('stepText'), 'when' => $when, 'count' => ['count']]], 1, $L['steps']],
                'rewards' => ['obj', [], $pays + ['favor' => ['obj', ['giant', 'points'], ['giant' => ['enum', self::GIANTS], 'points' => $r('favor')]], 'items' => ['list', self::portions(), 0, $L['rewardItems']], 'recipes' => ['list', $flag, 0, $L['rewardRecipes']], 'badge' => $flag]],
                'done' => ['obj', [], ['says' => ['list', $beat, 1, $L['closing']], 'sets' => ['conds', BuilderOps::MAP_SETTING], 'wear' => ['id', BuilderOps::OUTFIT_ID]]],
            ]],
            'journal' => ['obj', ['name'], ['name' => $w('bookName')]],
            'shrine' => ['obj', ['giant', 'x'], ['giant' => ['enum', self::GIANTS], 'x' => ['num', -20000, 20000], 'y' => ['num', -20000, 20000]]],
            // How a creature is won over; what a heart hands over is checked with its other gifts.
            // A long body, and the ways its head goes (the game's js/map-long.js LONG_RANGES, LONG_LIMITS); each way is looked at by itself.
            'long' => ['obj', ['skins', 'ways'], [
                'skins' => ['list', ['obj', ['name', 'sprite'], ['name' => $flag, 'sprite' => $sprite, 'whisker' => ['id', '/^#[0-9a-fA-F]{6}\z/']]], 1, 2],
                'length' => ['num', 200, 6000], 'width' => ['num', 16, 400], 'behind' => ['num', -100000, 100000], 'back' => ['bool'], 'neck' => $two,
                'strip' => ['obj', [], ['w' => ['num', 100, 4096], 'neck' => ['num', 0, 4096], 'tail' => ['num', 0, 4096], 'fin' => ['num', 0, 0.8]]],
                'girth' => ['list', ['list', ['num', 0, 6000], 2, 2], 1, 16],
                'limbs' => ['obj', ['sprite', 'w', 'h', 'on'], ['sprite' => $sprite, 'sheet' => ['obj', ['cols', 'rows'], ['cols' => ['int', 1, 16], 'rows' => ['int', 1, 2]]], 'w' => ['num', 8, 600], 'h' => ['num', 8, 600], 'hip' => $two, 'on' => ['list', ['obj', ['at'], ['at' => ['num', 0, 6000], 'frame' => ['int', 0, 15], 'tail' => ['bool']]], 1, 8]]],
                'whiskers' => ['list', ['obj', ['x', 'y'], ['x' => ['num', 0, 1], 'y' => ['num', 0, 1], 'len' => ['num', 20, 900], 'w' => ['num', 1, 40]]], 0, 4],
                'seat' => ['obj', ['at'], ['at' => ['num', 0, 6000], 'w' => ['num', 40, 400]]],
                'ways' => ['obj*'],
            ]],
            'way' => ['obj', ['points'], ['points' => ['list', $spot, 2, 60], 'lead' => ['list', $spot, 1, 12], 'speed' => ['num', 20, 900], 'loop' => ['bool'], 'trip' => ['bool'], 'wait' => ['num', 0, 60], 'sway' => ['num', 0, 60], 'sets' => ['conds', BuilderOps::ROUTINE_SETTING]]],
            'hearts' => ['obj', [], ['max' => ['int', 1, 5], 'at' => ['list', ['obj', ['n'], ['n' => ['int', 1, 5], 'says' => ['words', BuilderOps::CREATURE_WORDS['line']], 'sets' => ['conds', BuilderOps::ROUTINE_SETTING], 'gives' => ['free'], 'teaches' => ['list', $flag, 0, 4]]], 0, 5]]],
        };
    }

    /** Why this is not one of a kind, or null. $kind: an op kind, journal, shrine or hearts. */
    public static function problem(string $kind, mixed $v): ?string
    {
        return self::look(self::shape($kind), $v, ucfirst($kind));
    }

    /** Why a verb's field is not right, or null. */
    public static function verbProblem(string $k, mixed $v): ?string
    {
        return self::look(self::verb()[$k], $v, "A verb's {$k}");
    }

    /** Whether words are 1 to $max characters and fit to be read by a visitor. */
    private static function kind(mixed $v, int $max): bool
    {
        return is_string($v) && trim($v) !== '' && mb_strlen($v) <= $max && preg_match('/[\x00-\x1f\x{2014}]|glitch/iu', $v) === 0 && !WordFilter::has($v);
    }

    /** @param list<mixed> $s the shape */
    private static function look(array $s, mixed $v, string $what): ?string
    {
        $number = is_int($v) || (is_float($v) && is_finite($v));
        switch ($s[0]) {
            case 'words':
                return self::kind($v, $s[1]) ? null : "{$what} is 1 to {$s[1]} characters, with no rude words.";
            case 'id':
                return is_string($v) && preg_match($s[1], $v) === 1 ? null : "{$what} is not an id of the right shape (short lowercase words joined by _).";
            case 'int':
            case 'num':
                return $number && ($s[0] === 'num' || is_int($v)) && $v >= $s[1] && $v <= $s[2] ? null : "{$what} is " . ($s[0] === 'int' ? 'a whole number ' : '') . "from {$s[1]} to {$s[2]}.";
            case 'enum':
                return in_array($v, $s[1], true) ? null : "{$what} is " . implode(', ', array_map(strval(...), $s[1])) . '.';
            case 'bool':
                return is_bool($v) ? null : "{$what} is true or false.";
            case 'obj*':
                return $v instanceof \stdClass ? null : "{$what} is an object.";
            case 'free':
                return null;
            case 'conds':
                $ok = is_array($v) && array_is_list($v) && $v !== [] && count($v) <= self::LIMITS['conditions'] && count(array_filter($v, static fn (mixed $c): bool => is_string($c) && preg_match($s[1], $c) === 1)) === count($v);
                return $ok ? null : "{$what} is a list of 1 to " . self::LIMITS['conditions'] . ' conditions or flags of the right shape.';
            case 'count':
                $keys = $v instanceof \stdClass ? array_map(strval(...), array_keys(get_object_vars($v))) : [];
                $k = array_values(array_diff($keys, ['n']))[0] ?? '';
                $ok = count($keys) === 2 && isset(self::COUNTS[$k]) && self::look(['id', self::COUNTS[$k]], $v->{$k}, '') === null && self::look(self::range('n'), $v->n ?? null, '') === null;
                return $ok ? null : "{$what} counts one of " . implode(', ', array_keys(self::COUNTS)) . ', and n from 1 to ' . self::RANGES['n'][1] . '.';
            case 'any':
                foreach ($s[1] as $one) {
                    if (self::look($one, $v, $what) === null) {
                        return null;
                    }
                }
                return "{$what} is not of the right shape.";
            case 'list':
                if (!is_array($v) || !array_is_list($v) || count($v) < $s[2] || count($v) > $s[3]) {
                    return "{$what} is a list of {$s[2]} to {$s[3]}.";
                }
                foreach ($v as $i => $x) {
                    $why = self::look($s[1], $x, $what . ' ' . ($i + 1));
                    if ($why !== null) {
                        return $why;
                    }
                }
                return null;
        }
        if (!$v instanceof \stdClass) {
            return "{$what} is an object.";
        }
        foreach ($s[1] as $k) {
            if (!property_exists($v, $k)) {
                return "{$what} needs \"{$k}\".";
            }
        }
        foreach (get_object_vars($v) as $k => $x) {
            if (!isset($s[2][$k])) {
                return "{$what} has no field \"" . mb_substr((string) $k, 0, 24) . '".';
            }
            $why = self::look($s[2][$k], $x, "{$what}, {$k}");
            if ($why !== null) {
                return $why;
            }
        }
        return null;
    }

    /**
     * What is wrong with a zone's own things: [[path, why]].
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function zoneProblems(\stdClass $zone): array
    {
        $bad = [];
        foreach (self::KINDS as $kind => $key) {
            if (!property_exists($zone, $key)) {
                continue;
            }
            $list = $zone->{$key};
            if (!is_array($list) || !array_is_list($list) || count($list) > self::LIMITS[$key]) {
                $bad[] = ["/{$key}", 'A map has at most ' . self::LIMITS[$key] . " {$key}."];
                continue;
            }
            foreach ($list as $i => $v) {
                $why = self::problem($kind, $v);
                if ($why !== null) {
                    $bad[] = ["/{$key}/{$i}", $why];
                }
            }
        }
        $why = property_exists($zone, 'journal') ? self::problem('journal', $zone->journal) : null;
        return $why === null ? $bad : [...$bad, ['/journal', $why]];
    }

    /** The zone's own things that are there, by key. @return array<string, mixed> */
    public static function of(\stdClass $zone): array
    {
        return array_filter(array_intersect_key(get_object_vars($zone), array_flip(self::KEYS)), static fn (mixed $v): bool => $v !== null);
    }

    /** Every picture the zone's own things draw. @return list<mixed> */
    public static function sprites(\stdClass $zone): array
    {
        $out = [];
        foreach (['items', 'badges', 'stations', 'buffs'] as $key) {
            foreach (is_array($zone->{$key} ?? null) ? $zone->{$key} : [] as $x) {
                if ($x instanceof \stdClass && ($x->pic ?? null) instanceof \stdClass) {
                    $out[] = $x->pic->sprite ?? null;
                }
            }
        }
        return $out;
    }
}
