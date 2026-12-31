<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

// The table of kinds comes with this file, however it is loaded.
require_once __DIR__ . '/HomeKinds.php';

/**
 * A home project finished for everyone at once (#883, Austin 2026-12-01: "a visitor's restore
 * shows for everyone at once, like Glitch"). In Glitch a finished restoration put the item back in
 * the location at once, for everyone there, owner online or not (GameServerJS quest.js
 * doJobEffects 1871-1890), and a Tower floor built together stood at once (tower.js
 * tower_end_expand). The owner's home here is their stored save, which only their game writes,
 * so the realtime server (home_restored_site.go, signed: ServiceCall) tells the site, which keeps
 * it here until the stored save has it:
 *
 *   POST groddle/v1/homes/restored
 *        {"owner":7,"job":"h7-c-1","kind":"restore","proto":"proto_metal_rock","yard":"street","end":"rock_metal_2"}
 *        {"owner":7,"job":"t7-3","kind":"tower","floor":3}
 *        200 {"status":"settled"}   (once per job: asking again is safe)
 *
 * Every read of the owner's save (Neighbours::state) has it applied, as the owner's game applies
 * home_restored (js/home-cultivation.js restoreCultivation, by someone else: the end item the
 * server chose, wear 0, one more lifespan step unless Wine of the Dead made it, no restorer) or
 * home_tower_floor (js/home-tower.js finishSharedExpansion). So every visitor sees the item back
 * (the visit's copy of the home), the yard's verbs find it, and HomeStreet signs no new
 * restoration for it. A row goes once the stored save has it (the owner's game applied it and
 * saved) or the item has moved on (a later cycle, gone).
 */
final readonly class HomeRestored
{
    public const TABLE = 'groddle_home_restored';
    public const ROUTE = '/groddle/v1/homes/restored';

    /** The two kinds of job ids (HomeStreet::restore, HomeStreet::tower). */
    private const RESTORE_JOB = '/^([hypctml])([0-9a-z]{1,8})-([0-9a-z]{1,4})-([0-9a-z]{1,2})(?:-([1-9][0-9]?))?$/';
    private const TOWER_JOB = '/^t([0-9a-z]{1,8})-([3-9])$/';

    /** js/home-cultivation.js MAX_LIFE_STEPS. */
    private const MAX_LIFE_STEPS = 20;

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, self::ROUTE, policy: new Policy(Access::Public))]
    public function restored(Request $request): Response
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', self::ROUTE, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $row = self::parse(json_decode($request->body, true));
        if ($row === null) {
            throw new RestError('groddle_restored_invalid', 'Not a finished home project.', 400);
        }
        $db = $this->minn->db;
        $db->execute(
            'INSERT IGNORE INTO ' . $db->table(self::TABLE) . ' (job, owner_id, kind, proto, yard, end_class, floor, at_ms, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$row['job'], $row['owner'], $row['kind'], $row['proto'], HomeKinds::yardKept($row['yard']), $row['end'], $row['floor'], (int) floor(microtime(true) * 1000), gmdate('Y-m-d H:i:s')]
        );
        return Response::json(['status' => 'settled']);
    }

    /**
     * PURE (#2241): decodes a restoration wire id's prefix letter and optional room number into
     * its canonical yard name, home kind, yard key and room number, or null if invalid.
     *
     * @return array{yard: string, kind: string, yname: string, room: int}|null
     */
    public static function restoreYardOf(string $letter, string $roomStr = ''): ?array
    {
        if ($letter === 'h') {
            return $roomStr === '' ? ['yard' => 'street', 'kind' => 'street', 'yname' => 'street', 'room' => 0] : null;
        }
        if ($letter === 'y') {
            return $roomStr === '' ? ['yard' => 'back', 'kind' => HomeKinds::HOUSE, 'yname' => 'back', 'room' => 0] : null;
        }
        $room = $roomStr !== '' ? (int) $roomStr : 0;
        foreach (HomeKinds::rows() as $kind => $r) {
            if (!$r['rooms']) {
                continue;
            }
            foreach ($r['yards'] as $yname => $code) {
                if ($code === $letter) {
                    if (!HomeKinds::isRoom($kind, $room)) {
                        return null;
                    }
                    return ['yard' => $room > 0 ? "{$yname}:{$room}" : (string) $yname, 'kind' => $kind, 'yname' => (string) $yname, 'room' => $room];
                }
            }
        }
        return null;
    }

    /**
     * PURE: the server's call checked: the job names the owner, a restoration its yard (h street,
     * y back yard, p balcony, c bog_cellar, t tree, m model, l lot) and a proto, a Tower floor its
     * floor; null otherwise.
     *
     * @return array{job: string, owner: int, kind: string, proto: string, yard: string, end: string, floor: int}|null
     */
    public static function parse(mixed $body): ?array
    {
        if (!is_array($body)) {
            return null;
        }
        $owner = $body['owner'] ?? null;
        $job = $body['job'] ?? null;
        $kind = $body['kind'] ?? null;
        if (!is_int($owner) || $owner <= 0 || !is_string($job)) {
            return null;
        }
        if ($kind === 'restore' && preg_match(self::RESTORE_JOB, $job, $m) === 1) {
            $info = self::restoreYardOf($m[1], $m[5] ?? '');
            $proto = $body['proto'] ?? null;
            $end = $body['end'] ?? '';
            if ($info === null || base_convert($m[2], 36, 10) !== (string) $owner || ($body['yard'] ?? null) !== $info['yard']
                || !is_string($proto) || preg_match('/^proto_[a-z_]{1,48}$/', $proto) !== 1
                || !is_string($end) || preg_match('/^[a-z0-9_]{0,64}$/', $end) !== 1) {
                return null;
            }
            return ['job' => $job, 'owner' => $owner, 'kind' => 'restore', 'proto' => $proto, 'yard' => $info['yard'], 'end' => $end, 'floor' => 0];
        }
        if ($kind === 'tower' && preg_match(self::TOWER_JOB, $job, $m) === 1) {
            if (base_convert($m[1], 36, 10) !== (string) $owner || ($body['floor'] ?? null) !== (int) $m[2]) {
                return null;
            }
            return ['job' => $job, 'owner' => $owner, 'kind' => 'tower', 'proto' => '', 'yard' => '', 'end' => '', 'floor' => (int) $m[2]];
        }
        return null;
    }

    /**
     * The owner's state with what the realtime server finished applied (Neighbours::state). Rows the
     * stored save already has, or has moved past, are dropped here.
     */
    public static function apply(Db $db, int $owner, object $state): object
    {
        try {
            $rows = $db->rows('SELECT job, kind, end_class, floor, at_ms FROM ' . $db->table(self::TABLE) . ' WHERE owner_id = ?', [$owner]);
        } catch (\Throwable) {
            return $state;
        }
        if ($rows === []) {
            return $state;
        }
        $done = [];
        foreach ($rows as $r) {
            $row = ['job' => (string) $r['job'], 'kind' => (string) $r['kind'], 'end' => (string) $r['end_class'], 'floor' => (int) $r['floor'], 'at' => (int) $r['at_ms']];
            if (self::applyRow($state, $row) === 'stale') {
                $done[] = $row['job'];
            }
        }
        if ($done !== []) {
            $db->execute('DELETE FROM ' . $db->table(self::TABLE) . ' WHERE owner_id = ? AND job IN (' . implode(',', array_fill(0, count($done), '?')) . ')', [$owner, ...$done]);
        }
        return $state;
    }

    /**
     * PURE: one finished job onto a decoded playerState: 'applied', or 'stale' when the save already
     * has it or has moved past it (the row can go).
     *
     * @param array{job: string, kind: string, end: string, floor: int, at: int} $row
     */
    public static function applyRow(object $state, array $row): string
    {
        $homes = $state->systems->features->homes ?? null;
        if ($row['kind'] === 'tower') {
            $tower = $state->systems->features->{'home-tower'} ?? null;
            if (!is_object($tower) || ($tower->built ?? false) !== true) {
                return 'stale';
            }
            $floors = is_numeric($tower->floors ?? null) ? (int) $tower->floors : 0;
            if ($floors >= $row['floor']) {
                return 'stale';
            }
            if (($tower->expanding ?? false) !== true || $floors + 1 !== $row['floor']) {
                return 'stale';
            }
            $tower->floors = $row['floor'];
            $tower->expanding = false;
            $tower->expansion = (object) [];
            return 'applied';
        }
        if (preg_match(self::RESTORE_JOB, $row['job'], $m) !== 1 || !is_object($homes)) {
            return 'stale';
        }
        $info = self::restoreYardOf($m[1], $m[5] ?? '');
        if ($info === null) {
            return 'stale';
        }
        $where = match ($info['yname']) {
            'street' => $homes->cult ?? null,
            'back' => $homes->backYard ?? null,
            'balcony' => HomeKinds::savedRoom($homes, HomeKinds::APARTMENT, $info['room'])?->balcony ?? null,
            'bog_cellar' => HomeKinds::savedRoom($homes, HomeKinds::APARTMENT, $info['room'])?->bogCellar ?? null,
            default => HomeKinds::savedRoom($homes, $info['kind'], $info['room'])?->yard ?? null,
        };
        $id = (int) base_convert($m[3], 36, 10);
        $cycle = (int) base_convert($m[4], 36, 10);
        $items = is_object($where) && is_array($where->items ?? null) ? $where->items : [];
        foreach ($items as $it) {
            if (!is_object($it) || !is_numeric($it->id ?? null) || (int) $it->id !== $id) {
                continue;
            }
            $itCycle = is_numeric($it->cycle ?? null) && (int) $it->cycle > 0 ? (int) $it->cycle : 1;
            if ($itCycle !== $cycle || ($it->depleted ?? false) !== true) {
                return 'stale';
            }
            // js/home-cultivation.js restoreCultivation, finished by someone else (byMe false).
            if (($it->wotd ?? false) === true) {
                unset($it->restorer);
            } else {
                $steps = is_numeric($it->lifeSteps ?? null) ? max(0, min(self::MAX_LIFE_STEPS, (int) floor((float) $it->lifeSteps))) : 0;
                $it->lifeSteps = min(self::MAX_LIFE_STEPS, $steps + 1);
                unset($it->restorer);
            }
            unset($it->wotd, $it->depleted);
            if ($row['end'] !== '') {
                $it->endClass = $row['end'];
            }
            $it->wear = 0;
            $it->placedAt = $row['at'];
            return 'applied';
        }
        return 'stale';
    }
}
