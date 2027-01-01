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
 * Admin on-demand fireworks (GET/POST groddle/v1/admin/fireworks, manage_options):
 * fires a Happy New Ur style fireworks and sparkle burst on one street (/fireworks in chat)
 * or for everyone online (/fireworks all, or the Console Fireworks card in console/fireworks.js).
 *
 * Calls the realtime server's signed POST /ws?call=fireworks (groddle-afternoon-server new_ur.go)
 * and logs each press in groddle_admin_actions (kind fireworks, player 0).
 */
final readonly class AdminFireworks
{
    private const ADMIN = 'manage_options';

    public function __construct(private Seams $minn)
    {
    }

    /** Permission check for /fireworks in chat (non-admins get 401/403). */
    #[Route(Method::Get, '/groddle/v1/admin/fireworks', policy: new Policy(Access::Cap, self::ADMIN))]
    public function check(Request $request): Response
    {
        return Response::json(['ok' => true])->withHeader('Cache-Control', 'no-store');
    }

    /** Fires fireworks and sparkles for one street or everyone online. */
    #[Route(Method::Post, '/groddle/v1/admin/fireworks', policy: new Policy(Access::Cap, self::ADMIN))]
    public function fire(Request $request): Response
    {
        $admin = $this->minn->user();
        if ($admin === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        $call = self::callOf($request->json());
        if ($call === null) {
            throw new RestError('groddle_admin_fireworks', 'Choose a street or everyone online.', 400);
        }
        $label = $call['street'] !== '' ? $this->streetLabel($call['street']) : null;
        $payload = ['party' => $call['party']];
        if ($call['street'] !== '') {
            $payload['street'] = $call['street'];
        }
        $answer = (new RealtimeCall($this->minn))->post('fireworks', $payload);
        $delivery = self::deliveryOf($answer);
        $players = max(0, (int) ($answer['players'] ?? 0));
        $scope = $call['street'] !== '' ? 'street' : 'all';
        $detail = ['scope' => $scope, 'party' => $call['party']];
        if ($call['street'] !== '') {
            $detail['street'] = ['tsid' => $call['street'], 'label' => $label ?? $call['street']];
        }
        if ($delivery === 'live') {
            $detail['players'] = $players;
            if (is_string($answer['id'] ?? null) && $answer['id'] !== '') {
                $detail['id'] = $answer['id'];
            }
        }
        AdminConsole::recordAction($this->minn->db, $admin->id, 0, 'fireworks', $detail, $delivery);
        return Response::json([
            'delivery' => $delivery,
            'scope' => $scope,
            'street' => $label ?? ($call['street'] !== '' ? $call['street'] : null),
            'players' => $players,
            'text' => self::text($scope, $label ?? $call['street'], $delivery, $players),
        ]);
    }

    /**
     * PURE: normalizes the request body into {street: string, party: bool}, or null if invalid.
     *
     * @return array{street: string, party: bool}|null
     */
    public static function callOf(mixed $body): ?array
    {
        if (!is_array($body)) {
            return null;
        }
        $scope = $body['scope'] ?? 'all';
        if (!is_string($scope) || !in_array($scope, ['all', 'street'], true)) {
            return null;
        }
        $party = ($body['party'] ?? true) !== false;
        if ($scope === 'all') {
            return ['street' => '', 'party' => $party];
        }
        $tsid = trim((string) ($body['tsid'] ?? ($body['street'] ?? '')));
        if ($tsid === '' || preg_match('/^[A-Za-z0-9_-]{1,32}$/', $tsid) !== 1) {
            return null;
        }
        return ['street' => $tsid, 'party' => $party];
    }

    /** PURE: maps the realtime server's status to live | busy | down. */
    public static function deliveryOf(?array $answer): string
    {
        return match ($answer['status'] ?? null) {
            'sent' => 'live',
            'busy' => 'busy',
            default => 'down',
        };
    }

    /** PURE: plain words for chat and the console after firing. */
    public static function text(string $scope, string $streetLabel, string $delivery, int $players): string
    {
        if ($delivery === 'down') {
            return 'The realtime server is not answering, so no fireworks went off.';
        }
        if ($delivery === 'busy') {
            return 'Fireworks just went off. Wait a few seconds and try again.';
        }
        $who = match ($players) {
            0 => $scope === 'street' ? 'nobody is there to see them' : 'nobody is online to see them',
            1 => $scope === 'street' ? '1 player there' : '1 player online',
            default => $scope === 'street' ? "{$players} players there" : "{$players} players online",
        };
        if ($scope === 'street') {
            $where = $streetLabel !== '' ? $streetLabel : 'this street';
            return "Fireworks and sparkles are going off on {$where} ({$who}).";
        }
        return "Fireworks and sparkles are going off for everyone online ({$who}).";
    }

    private function streetLabel(string $tsid): ?string
    {
        return self::labelIn(StaticRoot::fromSite($this->minn)->dir, $tsid);
    }

    /** A street's name in the built game at $dir, or null when it has no such street. */
    public static function labelIn(string $dir, string $tsid): ?string
    {
        $path = $dir . '/assets/streets/index.json';
        if (!is_file($path)) {
            return null;
        }
        $index = json_decode((string) file_get_contents($path), true);
        $streets = is_array($index['streets'] ?? null) ? $index['streets'] : [];
        $key = TeleportPlace::streetKey($streets, $tsid);
        if ($key === null) {
            return null;
        }
        $label = trim((string) ($streets[$key]['label'] ?? ''));
        return $label !== '' ? $label : null;
    }
}
