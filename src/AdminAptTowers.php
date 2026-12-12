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
 * The console's Apartment towers card (console/apt-towers.js; lane apttower, the game's js/apartment-tower-restore.js,
 * the realtime server's apt_towers.go). Ours: Glitch never restored a street to an earlier look. Each apartment
 * tower's restoration is a street project that ships dormant (Austin 2026-12-12: Glitchmas first; "Some way for an
 * admin to trigger the tower cleanup project would be helpful"). This card shows each tower as dormant, running (its
 * phase) or restored, and has one press per tower: Start, which puts the project on its street and in its lobby for
 * everyone online (it cannot be taken back). Administrators only (manage_options, as every admin/* route); each
 * press writes one line in groddle_admin_actions (kind apt_tower, player 0), as the other console actions do.
 *
 *   GET  admin/apt-towers                          Status
 *   POST admin/apt-towers {"op":"start","tower":"gregarious"|"sabudana"}
 *                                                  Status + {"delivery":"live"|"started"|"down"}
 *
 *   Status: {"server":"up"|"down","towers":[{"tower","name","state":"dormant"|"running"|"restored","phase","phases",
 *            "perc","started":ms,"done":ms,"ready":ms}]}
 */
final readonly class AdminAptTowers
{
    /** The towers with a restoration (the game's js/tower-floors.js ids) and their names. */
    public const TOWERS = ['gregarious' => 'Gregarious Towers', 'sabudana' => 'Sabudana Drama Towers'];
    public const STATES = ['dormant', 'running', 'restored'];
    /** The Activity log's kind (groddle_admin_actions.kind holds 12 characters). */
    public const KIND = 'apt_tower';

    private const ADMIN = 'manage_options';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/admin/apt-towers', policy: new Policy(Access::Cap, self::ADMIN))]
    public function status(Request $request): Response
    {
        $answer = (new RealtimeCall($this->minn))->post('apt_tower', ['op' => 'status']);
        return Response::json(self::statusOf($answer))->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, '/groddle/v1/admin/apt-towers', policy: new Policy(Access::Cap, self::ADMIN))]
    public function press(Request $request): Response
    {
        $admin = $this->minn->user();
        if ($admin === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        $call = self::callOf($request->json());
        if ($call === null) {
            throw new RestError('groddle_admin_apt_towers', 'Choose Gregarious Towers or Sabudana Drama Towers to start.', 400);
        }
        $answer = (new RealtimeCall($this->minn))->post('apt_tower', $call);
        $out = self::statusOf($answer);
        $out['delivery'] = self::deliveryOf($answer);
        $row = array_values(array_filter($out['towers'], static fn (array $t): bool => $t['tower'] === $call['tower']))[0] ?? null;
        $detail = $call + ['state' => $row['state'] ?? '', 'phase' => $row['phase'] ?? 0];
        AdminConsole::recordAction($this->minn->db, $admin->id, 0, self::KIND, $detail, $out['delivery']);
        return Response::json($out);
    }

    /**
     * PURE: the server call a press asks for, or null: {"op":"start","tower":<a tower id>}. Nothing else is sent.
     *
     * @return array{op: string, tower: string}|null
     */
    public static function callOf(mixed $body): ?array
    {
        if (!is_array($body) || ($body['op'] ?? null) !== 'start') {
            return null;
        }
        $tower = $body['tower'] ?? null;
        if (!is_string($tower) || !array_key_exists($tower, self::TOWERS)) {
            return null;
        }
        return ['op' => 'start', 'tower' => $tower];
    }

    /** PURE: what a press's answer means for the log (its delivery holds 8 characters). */
    public static function deliveryOf(?array $answer): string
    {
        return match ($answer['status'] ?? null) {
            'ok' => 'live',
            'started' => 'started',
            default => 'down',
        };
    }

    /**
     * PURE: the server's answer, checked, as the card reads it: every tower, in TOWERS order.
     *
     * @return array{server: string, towers: list<array<string, mixed>>}
     */
    public static function statusOf(?array $a): array
    {
        $up = is_array($a) && in_array($a['status'] ?? null, ['ok', 'started'], true) && is_array($a['towers'] ?? null);
        $got = [];
        foreach ($up ? $a['towers'] : [] as $t) {
            if (is_array($t) && is_string($t['tower'] ?? null) && array_key_exists($t['tower'], self::TOWERS)) {
                $got[$t['tower']] = $t;
            }
        }
        $towers = [];
        foreach (self::TOWERS as $id => $name) {
            $t = $got[$id] ?? [];
            $int = static fn (string $k): int => is_numeric($t[$k] ?? null) ? max(0, (int) $t[$k]) : 0;
            $state = in_array($t['state'] ?? null, self::STATES, true) ? $t['state'] : ($up ? 'dormant' : '');
            $towers[] = [
                'tower' => $id,
                'name' => $name,
                'state' => $state,
                'phase' => $state === 'dormant' ? 0 : $int('phase'),
                'phases' => $int('phases'),
                'perc' => $state === 'running' && is_numeric($t['perc'] ?? null) ? round(max(0.0, min(100.0, (float) $t['perc'])), 1) : 0.0,
                'started' => $int('started'),
                'done' => $state === 'restored' ? $int('done') : 0,
                'ready' => $state === 'running' ? $int('ready') : 0,
            ];
        }
        return ['server' => $up ? 'up' : 'down', 'towers' => $towers];
    }
}
