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
 * The console's Daily cleanups card (console/upkeep.js; lane upkeep, the game's js/upkeep.js, the realtime
 * server's upkeep.go). Ours: Glitch never had upkeep projects. Automatic cleanups run at 9 AM Eastern on Mon, Wed,
 * Fri, Sat (restored apartment towers in turn) and Sun, with Tue and Thu as rest days. This card shows what cleanup
 * is running (or finished), lets an administrator pause or resume the automatic schedule, and lets them start or
 * force-start a cleanup now. Administrators only (manage_options, as every admin/* route); each press writes one
 * line in groddle_admin_actions (kind upkeep, player 0), as the other console actions do.
 *
 *   GET  admin/upkeep                                            Status
 *   POST admin/upkeep {"op":"pause"}                             Pause automatic schedule
 *   POST admin/upkeep {"op":"resume"}                            Resume automatic schedule
 *   POST admin/upkeep {"op":"start","job":"clean-s05"|"","force":true|false}
 *                                                                Status + {"delivery":"live"|"blocked"|"unrest"|"bad"|"none"|"down"}
 */
final readonly class AdminUpkeep
{
    public const OPS = ['start', 'pause', 'resume'];
    /** Every valid cleanup job id: the two apartment towers and the 24 streets. */
    public const JOB_PATTERN = '/^clean-(?:gregarious|sabudana|s(?:0[1-9]|1[0-9]|2[0-4]))$/';
    /** The Activity log's kind (groddle_admin_actions.kind holds 12 characters). */
    public const KIND = 'upkeep';

    private const ADMIN = 'manage_options';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/admin/upkeep', policy: new Policy(Access::Cap, self::ADMIN))]
    public function status(Request $request): Response
    {
        $answer = (new RealtimeCall($this->minn))->post('upkeep', ['op' => 'status']);
        return Response::json(self::statusOf($answer))->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, '/groddle/v1/admin/upkeep', policy: new Policy(Access::Cap, self::ADMIN))]
    public function press(Request $request): Response
    {
        $admin = $this->minn->user();
        if ($admin === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        $call = self::callOf($request->json());
        if ($call === null) {
            throw new RestError('groddle_admin_upkeep', 'Choose start, pause, or resume (with an optional valid cleanup job id and force flag).', 400);
        }
        $answer = (new RealtimeCall($this->minn))->post('upkeep', $call);
        $out = self::statusOf($answer);
        $out['delivery'] = self::deliveryOf($answer);
        $detail = $call + ['running' => $out['job'], 'label' => $out['label'], 'paused' => $out['paused']];
        AdminConsole::recordAction($this->minn->db, $admin->id, 0, self::KIND, $detail, $out['delivery']);
        return Response::json($out);
    }

    /**
     * PURE: the server call a press asks for, or null. Nothing else is sent.
     *
     * @return array{op: string, job?: string, force?: bool}|null
     */
    public static function callOf(mixed $body): ?array
    {
        if (!is_array($body)) {
            return null;
        }
        $op = $body['op'] ?? null;
        if (!is_string($op) || !in_array($op, self::OPS, true)) {
            return null;
        }
        if ($op !== 'start') {
            return ['op' => $op];
        }
        $call = ['op' => 'start'];
        if (array_key_exists('job', $body) && $body['job'] !== null && $body['job'] !== '') {
            if (!is_string($body['job'])) {
                return null;
            }
            $job = trim($body['job']);
            if ($job !== '') {
                if (preg_match(self::JOB_PATTERN, $job) !== 1) {
                    return null;
                }
                $call['job'] = $job;
            }
        }
        if (array_key_exists('force', $body) && $body['force'] !== null) {
            if (!is_bool($body['force'])) {
                return null;
            }
            if ($body['force']) {
                $call['force'] = true;
            }
        }
        return $call;
    }

    /** PURE: what a press's answer means for the log (its delivery holds 8 characters). */
    public static function deliveryOf(?array $answer): string
    {
        return match ($answer['status'] ?? null) {
            'ok' => 'live',
            'blocked' => 'blocked',
            'not restored' => 'unrest',
            'bad' => 'bad',
            'none' => 'none',
            default => 'down',
        };
    }

    /**
     * PURE: the server's answer, checked, as the card reads it.
     *
     * @return array<string, mixed>
     */
    public static function statusOf(?array $a): array
    {
        $status = is_array($a) ? ($a['status'] ?? null) : null;
        $up = in_array($status, ['ok', 'blocked', 'not restored', 'bad', 'none'], true);
        $has = in_array($status, ['ok', 'blocked'], true);
        $job = $has && is_string($a['job'] ?? null) && preg_match(self::JOB_PATTERN, $a['job']) === 1 ? $a['job'] : '';
        $int = static fn (string $k): int => $has && is_numeric($a[$k] ?? null) ? max(0, (int) $a[$k]) : 0;
        $str = static fn (string $k, int $max = 120): string => $has && is_string($a[$k] ?? null) ? substr(trim($a[$k]), 0, $max) : '';
        $kind = $job !== '' && in_array($a['kind'] ?? null, ['tower', 'street'], true) ? $a['kind'] : '';
        $tower = $has && in_array($a['tower'] ?? null, ['gregarious', 'sabudana'], true) ? $a['tower'] : '';
        return [
            'server' => $up ? 'up' : 'down',
            'job' => $job,
            'label' => $job !== '' ? $str('label', 80) : '',
            'kind' => $kind,
            'since' => $job !== '' ? $int('since') : 0,
            'phase' => $job !== '' ? $int('phase') : 0,
            'phases' => $job !== '' ? $int('phases') : 0,
            'percent' => $job !== '' ? min(100, $int('percent')) : 0,
            'done' => $job !== '' && ($a['done'] ?? false) === true,
            'day' => $str('day', 16),
            'note' => $str('note', 160),
            'paused' => $has && ($a['paused'] ?? false) === true,
            'tower' => $tower,
            'next' => $int('next'),
            'blocked' => $str('blocked', 160),
        ];
    }
}
