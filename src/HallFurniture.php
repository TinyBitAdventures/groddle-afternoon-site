<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;

/**
 * What a decor change may add to a Group Hall (HallSocial::decorate): furniture the game has, in styles
 * Change Style offers there, from data/hall-furniture.json (made from the game's own modules by the game's
 * tools/build-hall-furniture.mjs).
 *
 * Only what a change adds is looked at, both rooms counted together. A hall that already holds a style or a
 * piece the list does not know (picked before this check, or in a game since changed) still loads, and its
 * pieces move, go into storage, come out again and cross to the other room as they did. A plain piece is
 * always allowed. Nothing here is about paying for a style.
 */
final class HallFurniture
{
    /** @var array{kinds: array<string, true>, styles: array<string, array<string, true>>}|null */
    private static ?array $list = null;

    /** The list by class, or null when the file is not there (then nothing is refused by it). @return array{kinds: array<string, true>, styles: array<string, array<string, true>>}|null */
    private static function list(): ?array
    {
        if (self::$list === null) {
            $raw = @file_get_contents(dirname(__DIR__) . '/data/hall-furniture.json');
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($data) || !is_array($data['kinds'] ?? null) || !is_array($data['styles'] ?? null) || $data['kinds'] === []) {
                return null;
            }
            self::$list = [
                'kinds' => array_fill_keys($data['kinds'], true),
                'styles' => array_map(static fn (array $ids): array => array_fill_keys(array_map(strval(...), $ids), true), $data['styles']),
            ];
        }
        return self::$list;
    }

    /** Whether the game has this piece of furniture. */
    public static function isKind(string $class): bool
    {
        $list = self::list();
        return $list === null || isset($list['kinds'][$class]);
    }

    /** Whether Change Style offers this style of a class ('' and '0' are the plain piece). */
    public static function isStyle(string $class, string $id): bool
    {
        $list = self::list();
        return $list === null || $id === '' || $id === '0' || isset($list['styles'][$class][$id]);
    }

    /**
     * Why a change from `$was` to `$now` (each both rooms' layouts) may not be: 'kind' (it adds furniture the
     * game does not have), 'style' (it adds a style that does not exist or is not out yet), or null.
     *
     * @param list<array<string, mixed>> $was
     * @param list<array<string, mixed>> $now
     */
    public static function refusal(array $was, array $now): ?string
    {
        $before = self::read($was);
        $after = self::read($now);
        foreach ($after['pieces'] as $c => $n) {
            if ($n > ($before['pieces'][$c] ?? 0) && !self::isKind((string) $c)) {
                return 'kind';
            }
        }
        foreach ($after['worn'] as $key => $n) {
            [$c, $id] = explode(':', (string) $key, 2);
            if ($n > ($before['worn'][$key] ?? 0) && !self::isStyle($c, $id)) {
                return 'style';
            }
        }
        // A style in a piece's history is one it had before, free to put on again: a new one must be real too.
        foreach (array_diff_key($after['had'], $before['had'], $before['worn']) as $key => $_) {
            [$c, $id] = explode(':', (string) $key, 2);
            if (!self::isStyle($c, $id)) {
                return 'style';
            }
        }
        return null;
    }

    /**
     * Two rooms' pieces by class (standing and put away), the styles they wear ("class:id", how many) and the
     * ones in their histories ("class:id"): placed rows, the storage's styles, and the hall's cabinet.
     *
     * @param list<array<string, mixed>> $rooms
     * @return array{pieces: array<string, int>, worn: array<string, int>, had: array<string, true>}
     */
    private static function read(array $rooms): array
    {
        $out = ['pieces' => [], 'worn' => [], 'had' => []];
        $wear = static function (string $c, mixed $id) use (&$out): void {
            $id = self::id($id);
            if ($id !== '') {
                $out['worn']["{$c}:{$id}"] = ($out['worn']["{$c}:{$id}"] ?? 0) + 1;
            }
        };
        $had = static function (string $c, mixed $rows) use (&$out): void {
            foreach (is_array($rows) ? $rows : [] as $row) {
                $id = self::id(is_array($row) ? ($row['to'] ?? '') : $row);
                if ($id !== '') {
                    $out['had']["{$c}:{$id}"] = true;
                }
            }
        };
        foreach ($rooms as $room) {
            foreach (is_array($room['placed'] ?? null) ? $room['placed'] : [] as $row) {
                $c = is_array($row) ? ($row['classTsid'] ?? null) : null;
                if (!is_string($c)) {
                    continue;
                }
                $out['pieces'][$c] = ($out['pieces'][$c] ?? 0) + 1;
                $wear($c, $row['upgradeId'] ?? '');
                $had($c, $row['upgradeHistory'] ?? null);
                $had($c, [$row['indoorStyle'] ?? '']);
            }
            foreach (is_array($room['storage'] ?? null) ? $room['storage'] : [] as $c => $n) {
                $out['pieces'][(string) $c] = ($out['pieces'][(string) $c] ?? 0) + LedgerMath::count($n);
            }
            foreach (is_array($room['styles'] ?? null) ? $room['styles'] : [] as $c => $styles) {
                // One style, or a row per upgraded piece put away ({upgradeId, upgradeHistory}).
                foreach (is_array($styles) && array_is_list($styles) ? $styles : [$styles] as $row) {
                    $wear((string) $c, is_array($row) ? ($row['upgradeId'] ?? '') : $row);
                    $had((string) $c, is_array($row) ? ($row['upgradeHistory'] ?? null) : null);
                }
            }
            $wear(HallSocial::CABINET, $room['cabinetStyle'] ?? '');
            $had(HallSocial::CABINET, $room['cabinetHistory'] ?? null);
        }
        return $out;
    }

    /** A style's number as the game reads it (js/furniture-upgrades.js cleanUpgradeId): '' the plain piece, '?' for what is no number at all. */
    private static function id(mixed $raw): string
    {
        if ($raw === null || $raw === false || $raw === '') {
            return '';
        }
        if (!is_string($raw) && !is_int($raw)) {
            return '?';
        }
        $id = substr((string) preg_replace('/[^0-9]/', '', (string) $raw), 0, 6);
        return $id === '0' ? '' : $id;
    }

    /**
     * The first class of `$gave` ({class: n}) the player's stored save does not show enough of, or null. For
     * what the ledger does not carry (trophies, old cabinets, a Snap Frame, ...): it counts the save's pack,
     * every room of their homes, their Moving Boxes and what a trade holds, less what settled trades the save
     * has yet to apply took (giving the same piece twice before a save) and with what they brought.
     *
     * @param array<string, int> $gave
     */
    public static function short(Db $db, Ledger $ledger, int $me, array $gave, int $now): ?string
    {
        if ($gave === []) {
            return null;
        }
        $stored = $db->value('SELECT data FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [$me]);
        $save = is_string($stored) ? json_decode($stored, true) : null;
        $state = is_string($save['entries']['playerState'] ?? null) ? json_decode($save['entries']['playerState'], true) : null;
        $state = is_array($state) ? $state : [];
        $features = is_array($state['systems']['features'] ?? null) ? $state['systems']['features'] : [];
        $held = [];
        foreach ([$state['inventory'] ?? null, $features['trade']['hold']['items'] ?? null] as $map) {
            foreach (is_array($map) ? $map : [] as $c => $n) {
                $held[$c] = ($held[$c] ?? 0) + LedgerMath::count($n);
            }
        }
        self::count([$features['homes'] ?? null, $features['moving-box'] ?? null], $held);
        foreach ($ledger->pending($me, null, $now) as $trade) {
            foreach ($trade['gave']['items'] as $c => $n) {
                $held[$c] = ($held[$c] ?? 0) - $n;
            }
            foreach ($trade['got']['items'] as $c => $n) {
                $held[$c] = ($held[$c] ?? 0) + $n;
            }
        }
        foreach ($gave as $c => $n) {
            if (($held[$c] ?? 0) < $n) {
                return (string) $c;
            }
        }
        return null;
    }

    /** Adds every piece in a part of a save to `$held`: storage and furniture maps, rows with a class, and a case's trophies. @param array<string, int> $held */
    private static function count(array $part, array &$held): void
    {
        if (is_string($part['classTsid'] ?? null)) {
            $held[$part['classTsid']] = ($held[$part['classTsid']] ?? 0) + (isset($part['count']) ? LedgerMath::count($part['count']) : 1);
        }
        foreach ($part as $key => $v) {
            if (!is_array($v)) {
                continue;
            }
            if ($key === 'storage' || $key === 'furniture' || $key === 'trophies') {
                foreach ($v as $c => $n) {
                    if (is_string($c) && is_int($n)) {
                        $held[$c] = ($held[$c] ?? 0) + LedgerMath::count($n);
                    } elseif ($key === 'trophies' && is_string($n)) {
                        $held[$n] = ($held[$n] ?? 0) + 1;
                    }
                }
            }
            self::count($v, $held);
        }
    }
}
