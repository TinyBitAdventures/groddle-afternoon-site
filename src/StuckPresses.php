<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * Stuck presses (I390, report #1087, Austin 2026-12-08): online, the game's "I'm stuck" (the Menu's row and
 * /stuck) also tells the team where the player got stuck, quietly. No ticket: each press is one row here,
 * gathered in the console's Stuck tab by street and spot (console/stuck.js), and /groddle-check reads new ones.
 *
 *   POST stuck                 {"plan","context","stuck","picture"?}  201 {"status":"noted","id"}
 *                              plan: the move /stuck made (arrival, home-door, tower-door, quest-room); context: a
 *                              report's keys (BugReports::context: street, place, build, screen, browser, panels,
 *                              errors); stuck: what the game knew of the avatar (STUCK keys below); picture: a small
 *                              base64 JPEG of the street taken before the move (ReportPicture's checks; a refused
 *                              picture is left out, the press is still kept). PER_DAY presses a player in any 24
 *                              hours, then 429 groddle_stuck_limit (the game stops sending before that).
 *   GET  admin/stuck?days=n    {"days","since","total","spots":[Spot]}  the last n days (1 to 90, default 30), most
 *                              pressed first, at most SPOTS: Spot {"street","streetName","spot":{"x","y"},"count",
 *                              "players","firstAt","lastAt","presses":[Press]} (its newest PER_SPOT)
 *   GET  admin/stuck/presses?after=id  {"presses":[Press],"maxId"}  presses after an id, oldest first, at most
 *                              PAGE (/groddle-check's "Stuck presses")
 *   GET  /stuck-pictures/{id}  the press's picture, administrators only (StuckPictures)
 *   Press: {"id","at","player":{"id","name"},"street","streetName","x","y","spot":{"x","y"},"plan","context",
 *           "stuck","picture":{"url","width","height"}|null}
 *
 * Privacy: nothing about chat, IMs or other players is taken. The game's picture leaves other players'
 * Glitches, their name plates and every speech bubble out; the player's id and name are shown only on these
 * administrator routes. A spot is the press's place on a SPOT px grid (screen px, as the game's x and y).
 */
final readonly class StuckPresses
{
    public const TABLE = 'groddle_stuck_presses';
    public const PER_DAY = 10;
    public const SPOT = 100;
    public const SPOTS = 200;
    public const PER_SPOT = 5;
    public const PAGE = 200;
    public const KEEP_DAYS = 180;
    public const PLANS = ['arrival', 'home-door', 'tower-door', 'quest-room'];
    public const PICTURE_PATH = '/stuck-pictures/';
    public const ADMIN = 'manage_options';
    /** The most trail samples, physics names and characters kept from `stuck`. */
    private const TRAIL = 12;
    private const PHYSICS = 8;

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, '/groddle/v1/stuck', policy: new Policy(Access::SignedIn))]
    public function press(Request $request): Response
    {
        $user = $this->minn->user();
        if ($user === null) {
            throw new RestError('groddle_stuck_signed_out', 'Sign in first.', 401);
        }
        $body = $request->json();
        $plan = is_string($body['plan'] ?? null) && in_array($body['plan'], self::PLANS, true) ? $body['plan'] : '';
        if ($plan === '') {
            throw new RestError('groddle_stuck_plan', 'Not a move /stuck makes.', 400);
        }
        $context = BugReports::context(is_array($body['context'] ?? null) ? $body['context'] : []);
        $stuck = self::stuck(is_array($body['stuck'] ?? null) ? $body['stuck'] : []);
        $db = $this->minn->db;
        $table = $db->table(self::TABLE);
        $now = time();
        $recent = (int) $db->value("SELECT COUNT(*) FROM {$table} WHERE player_user_id = ? AND created_at > ?", [$user->id, gmdate('Y-m-d H:i:s', $now - 86400)]);
        if ($recent >= self::PER_DAY) {
            throw new RestError('groddle_stuck_limit', 'Noted already today.', 429);
        }
        $picture = null;
        if (($body['picture'] ?? null) !== null && $body['picture'] !== '') {
            try {
                $picture = ReportPicture::accept($body['picture']);
            } catch (RestError) {
                $picture = null;
            }
        }
        $x = (int) round((float) ($stuck['x'] ?? (is_numeric($context['x']) ? $context['x'] : 0)));
        $y = (int) round((float) ($stuck['y'] ?? (is_numeric($context['y']) ? $context['y'] : 0)));
        $db->execute(
            "INSERT INTO {$table} (player_user_id, street, street_name, x, y, spot_x, spot_y, plan, context, picture, width, height, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, FROM_BASE64(?), ?, ?, ?)",
            [$user->id, $context['street'], $context['streetName'], $x, $y, self::spot($x), self::spot($y), $plan,
                (string) json_encode(['report' => $context, 'stuck' => $stuck], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $picture === null ? null : base64_encode($picture['bytes']), $picture['width'] ?? 0, $picture['height'] ?? 0, gmdate('Y-m-d H:i:s', $now)],
        );
        $id = $db->insertId();
        if (random_int(1, 50) === 1) {
            $db->execute("DELETE FROM {$table} WHERE created_at < ? LIMIT 1000", [gmdate('Y-m-d H:i:s', $now - self::KEEP_DAYS * 86400)]);
        }
        return Response::json(['status' => 'noted', 'id' => $id], 201);
    }

    #[Route(Method::Get, '/groddle/v1/admin/stuck', policy: new Policy(Access::Cap, self::ADMIN))]
    public function spots(Request $request): Response
    {
        $days = (string) ($request->query('days') ?? '30');
        $days = ctype_digit($days) ? max(1, min(90, (int) $days)) : 30;
        $since = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $db = $this->minn->db;
        $table = $db->table(self::TABLE);
        $groups = $db->rows(
            "SELECT street, MAX(street_name) AS street_name, spot_x, spot_y, COUNT(*) AS n, COUNT(DISTINCT player_user_id) AS players, MIN(created_at) AS first_at, MAX(created_at) AS last_at, MAX(id) AS latest"
            . " FROM {$table} WHERE created_at >= ? GROUP BY street, spot_x, spot_y ORDER BY n DESC, latest DESC LIMIT " . self::SPOTS,
            [$since],
        );
        $spots = [];
        $rows = [];
        foreach ($groups as $g) {
            $presses = $db->rows(
                'SELECT ' . self::COLUMNS . " FROM {$table} WHERE street = ? AND spot_x = ? AND spot_y = ? AND created_at >= ? ORDER BY id DESC LIMIT " . self::PER_SPOT,
                [(string) $g['street'], (int) $g['spot_x'], (int) $g['spot_y'], $since],
            );
            $rows = array_merge($rows, $presses);
            $spots[] = ['g' => $g, 'presses' => $presses];
        }
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['player_user_id'], $rows));
        $out = [];
        foreach ($spots as ['g' => $g, 'presses' => $presses]) {
            $out[] = [
                'street' => (string) $g['street'],
                'streetName' => (string) $g['street_name'],
                'spot' => ['x' => (int) $g['spot_x'], 'y' => (int) $g['spot_y']],
                'count' => (int) $g['n'],
                'players' => (int) $g['players'],
                'firstAt' => self::iso((string) $g['first_at']),
                'lastAt' => self::iso((string) $g['last_at']),
                'presses' => array_map(fn (array $r): array => $this->out($r, $names), $presses),
            ];
        }
        $total = (int) $db->value("SELECT COUNT(*) FROM {$table} WHERE created_at >= ?", [$since]);
        return Response::json(['days' => $days, 'since' => self::iso($since), 'total' => $total, 'spots' => $out])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, '/groddle/v1/admin/stuck/presses', policy: new Policy(Access::Cap, self::ADMIN))]
    public function presses(Request $request): Response
    {
        $after = (string) ($request->query('after') ?? '0');
        if (!ctype_digit($after) || strlen($after) > 12) {
            throw new RestError('groddle_stuck_after', 'After is a press id, 0 or more.', 400);
        }
        $db = $this->minn->db;
        $table = $db->table(self::TABLE);
        $rows = $db->rows('SELECT ' . self::COLUMNS . " FROM {$table} WHERE id > ? ORDER BY id ASC LIMIT " . self::PAGE, [(int) $after]);
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['player_user_id'], $rows));
        return Response::json([
            'presses' => array_map(fn (array $r): array => $this->out($r, $names), $rows),
            'maxId' => (int) ($db->value("SELECT MAX(id) FROM {$table}") ?? 0),
        ])->withHeader('Cache-Control', 'no-store');
    }

    private const COLUMNS = 'id, player_user_id, street, street_name, x, y, spot_x, spot_y, plan, context, width, height, created_at';

    /** A spot's corner on the SPOT grid. */
    public static function spot(int $v): int
    {
        return (int) (floor($v / self::SPOT) * self::SPOT);
    }

    /**
     * What the game knew of the avatar, kept to known keys, finite numbers and short words:
     * x, y, vx, vy, gravity (against normal; negative while turned over), onGround, physics (the street's event
     * physics in force), questRoom, under (the line under the feet: id, y, dy, perm) and trail (the last
     * positions, newest last: t ms before the press, x, y, vx, vy, g on the ground).
     *
     * @param array<mixed> $raw
     * @return array<string, mixed>
     */
    public static function stuck(array $raw): array
    {
        $num = static fn (mixed $v, float $max = 1e6): ?float => is_int($v) || is_float($v) ? (is_finite((float) $v) ? round(max(-$max, min($max, (float) $v)), 2) : null) : null;
        $word = static fn (mixed $v, int $max): string => is_string($v) ? BugReports::clean($v, $max, false) : '';
        $out = [];
        foreach (['x', 'y', 'vx', 'vy', 'gravity'] as $k) {
            if (($n = $num($raw[$k] ?? null)) !== null) {
                $out[$k] = $n;
            }
        }
        if (is_bool($raw['onGround'] ?? null)) {
            $out['onGround'] = $raw['onGround'];
        }
        $physics = [];
        foreach (array_slice(is_array($raw['physics'] ?? null) ? array_values($raw['physics']) : [], 0, self::PHYSICS) as $p) {
            if (($p = $word($p, 32)) !== '') {
                $physics[] = $p;
            }
        }
        $out['physics'] = $physics;
        if (($room = $word($raw['questRoom'] ?? null, 40)) !== '') {
            $out['questRoom'] = $room;
        }
        $under = is_array($raw['under'] ?? null) ? $raw['under'] : null;
        $out['under'] = $under === null ? null : array_filter([
            'id' => $word($under['id'] ?? null, 40),
            'y' => $num($under['y'] ?? null),
            'dy' => $num($under['dy'] ?? null),
            'perm' => $num($under['perm'] ?? null, 2),
        ], static fn (mixed $v): bool => $v !== null && $v !== '');
        $trail = [];
        foreach (array_slice(is_array($raw['trail'] ?? null) ? array_values($raw['trail']) : [], -self::TRAIL) as $s) {
            if (!is_array($s)) {
                continue;
            }
            $row = [];
            foreach (['t', 'x', 'y', 'vx', 'vy'] as $k) {
                if (($n = $num($s[$k] ?? null)) !== null) {
                    $row[$k] = $n;
                }
            }
            if (is_bool($s['g'] ?? null)) {
                $row['g'] = $s['g'];
            }
            if (isset($row['x'], $row['y'])) {
                $trail[] = $row;
            }
        }
        $out['trail'] = $trail;
        return $out;
    }

    /**
     * @param array<string, mixed> $r
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private function out(array $r, array $names): array
    {
        $id = (int) $r['id'];
        $player = (int) $r['player_user_id'];
        $context = json_decode((string) ($r['context'] ?? ''), true);
        return [
            'id' => $id,
            'at' => self::iso((string) $r['created_at']),
            'player' => ['id' => $player, 'name' => $names[$player] ?? "player {$player}"],
            'street' => (string) $r['street'],
            'streetName' => (string) $r['street_name'],
            'x' => (int) $r['x'],
            'y' => (int) $r['y'],
            'spot' => ['x' => (int) $r['spot_x'], 'y' => (int) $r['spot_y']],
            'plan' => (string) $r['plan'],
            'context' => is_array($context['report'] ?? null) ? $context['report'] : null,
            'stuck' => is_array($context['stuck'] ?? null) ? $context['stuck'] : null,
            'picture' => (int) $r['width'] > 0 ? ['url' => self::PICTURE_PATH . $id, 'width' => (int) $r['width'], 'height' => (int) $r['height']] : null,
        ];
    }

    private static function iso(string $at): string
    {
        return $at === '' ? '' : gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($at . ' UTC'));
    }
}
