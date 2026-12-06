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
 * The console's Glitchmas Tree card (console/glitchmas-tree.js; G1375, the game's js/glitchmas-tree.js, the
 * realtime server's glitchmas_tree.go). Ours: Glitch never had a town tree. The server makes the tree each
 * Glitchmas (December 12 to January 3) on Groddle Forest Junction, sized once from yesterday's players; this card
 * shows how it stands and lets an administrator size it before anything is in, set it out by hand (a missed
 * timer) or start it again. Administrators only (manage_options, as every admin/* route); each press writes one
 * line in groddle_admin_actions (kind xmas_tree, player 0), as the other console actions do.
 *
 *   GET  admin/glitchmas-tree                     Status
 *   POST admin/glitchmas-tree {"op":"scale","scale":0.5..2}   the size, while nothing is in phase 1 yet
 *        {"op":"spawn"}                           this season's tree now (a missed timer)
 *        {"op":"reset"}                           its row and Global lines cleared (start again; keepsakes kept)
 *                                                 Status + {"delivery":"live"|"started"|"held"|"closed"|"none"|"down"}
 *
 *   Status: {"server":"up"|"down","season":bool,"enabled":bool,"job":"xmas-tree-2026"|"","scale","phase","phases",
 *            "done":ms,"bulbs","helpers","scalable":bool}
 */
final readonly class AdminGlitchmasTree
{
    public const OPS = ['scale', 'spawn', 'reset'];
    /** The Activity log's kind (groddle_admin_actions.kind holds 12 characters). */
    public const KIND = 'xmas_tree';
    public const SCALE_MIN = 0.5;
    public const SCALE_MAX = 2.0;

    private const ADMIN = 'manage_options';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/admin/glitchmas-tree', policy: new Policy(Access::Cap, self::ADMIN))]
    public function status(Request $request): Response
    {
        $answer = (new RealtimeCall($this->minn))->post('glitchmas_tree', ['op' => 'status']);
        return Response::json(self::statusOf($answer))->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, '/groddle/v1/admin/glitchmas-tree', policy: new Policy(Access::Cap, self::ADMIN))]
    public function press(Request $request): Response
    {
        $admin = $this->minn->user();
        if ($admin === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        $call = self::callOf($request->json());
        if ($call === null) {
            throw new RestError('groddle_admin_glitchmas_tree', 'Choose a size from 0.5 to 2, set it out, or start again.', 400);
        }
        $answer = (new RealtimeCall($this->minn))->post('glitchmas_tree', $call);
        $out = self::statusOf($answer);
        $out['delivery'] = self::deliveryOf($answer);
        $detail = $call + ['job' => $out['job'], 'phase' => $out['phase'], 'bulbs' => $out['bulbs']];
        AdminConsole::recordAction($this->minn->db, $admin->id, 0, self::KIND, $detail, $out['delivery']);
        return Response::json($out);
    }

    /**
     * PURE: the server call a press asks for, or null: {"op":"scale","scale":x} (0.5 to 2, two places), {"op":"spawn"}
     * or {"op":"reset"}. Nothing else is sent.
     *
     * @return array{op: string, scale?: float}|null
     */
    public static function callOf(mixed $body): ?array
    {
        $op = is_array($body) ? ($body['op'] ?? null) : null;
        if (!is_string($op) || !in_array($op, self::OPS, true)) {
            return null;
        }
        if ($op !== 'scale') {
            return ['op' => $op];
        }
        $scale = $body['scale'] ?? null;
        if (!is_int($scale) && !is_float($scale)) {
            return null;
        }
        $scale = round((float) $scale, 2);
        if ($scale < self::SCALE_MIN || $scale > self::SCALE_MAX) {
            return null;
        }
        return ['op' => 'scale', 'scale' => $scale];
    }

    /** PURE: what a press's answer means for the log. */
    public static function deliveryOf(?array $answer): string
    {
        return match ($answer['status'] ?? null) {
            'ok' => 'live',
            'started', 'held', 'none' => (string) $answer['status'],
            'off-season' => 'closed', // the log's delivery holds 8 characters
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
        $up = is_array($a) && in_array($a['status'] ?? null, ['ok', 'started', 'held', 'off-season', 'none'], true);
        $job = $up && is_string($a['job'] ?? null) && preg_match('/^xmas-tree-\d{4}$/', $a['job']) === 1 ? $a['job'] : '';
        $int = static fn (string $k): int => $up && is_numeric($a[$k] ?? null) ? max(0, (int) $a[$k]) : 0;
        return [
            'server' => $up ? 'up' : 'down',
            'season' => $up && ($a['season'] ?? false) === true,
            'enabled' => $up && ($a['enabled'] ?? false) === true,
            'job' => $job,
            'scale' => $job !== '' && is_numeric($a['scale'] ?? null) ? round((float) $a['scale'], 2) : 0.0,
            'phase' => $job !== '' ? $int('phase') : 0,
            'phases' => $job !== '' ? $int('phases') : 0,
            'done' => $job !== '' ? $int('done') : 0,
            'ready' => $job !== '' ? $int('ready') : 0,
            'bulbs' => $job !== '' ? $int('bulbs') : 0,
            'helpers' => $job !== '' ? $int('helpers') : 0,
            'scalable' => $job !== '' && ($a['scalable'] ?? false) === true,
        ];
    }
}
