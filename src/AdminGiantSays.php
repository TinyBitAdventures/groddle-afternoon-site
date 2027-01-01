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
 * Speak as a Giant (I928): GET/POST groddle/v1/admin/giant-says, administrators only (manage_options), the console's
 * /console/giants/ page (console/giants.js). One of the 11 Giants says a few words to everyone online.
 *
 * The realtime server's signed POST /ws?call=giant_says (groddle-afternoon-server giant_says.go) sends them and keeps
 * one message every ten minutes; the gap is checked here too, from the activity log (groddle_admin_actions, kind
 * giant_says, player 0), so a restart of that server does not forget it.
 */
final readonly class AdminGiantSays
{
    private const ADMIN = 'manage_options';

    /** The Giants' names as the game writes them (js/giant-love.js GIANT_SCREEN: Ti's screen says Tii). */
    public const GIANTS = [
        'alph' => 'Alph', 'cosma' => 'Cosma', 'friendly' => 'Friendly', 'grendaline' => 'Grendaline', 'humbaba' => 'Humbaba', 'lem' => 'Lem',
        'mab' => 'Mab', 'pot' => 'Pot', 'spriggan' => 'Spriggan', 'ti' => 'Tii', 'zille' => 'Zille',
    ];

    /** The words' cap in characters, and the seconds between two messages (giant_says.go giantSaysMax, giantSaysGap). */
    public const MAX = 140;
    public const GAP = 600;

    public function __construct(private Seams $minn)
    {
    }

    /** Who is online and how long until a Giant may speak again. */
    #[Route(Method::Get, '/groddle/v1/admin/giant-says', policy: new Policy(Access::Cap, self::ADMIN))]
    public function status(Request $request): Response
    {
        $answer = (new RealtimeCall($this->minn))->post('giant_says', ['op' => 'status']);
        $up = ($answer['status'] ?? null) === 'ok';
        return Response::json([
            'up' => $up,
            'players' => $up ? max(0, (int) ($answer['players'] ?? 0)) : null,
            'wait' => max($this->waitLeft(time()), $up ? (int) ($answer['wait'] ?? 0) : 0),
        ])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, '/groddle/v1/admin/giant-says', policy: new Policy(Access::Cap, self::ADMIN))]
    public function say(Request $request): Response
    {
        $admin = $this->minn->user();
        if ($admin === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        $call = self::callOf($request->json());
        if (is_string($call)) {
            throw new RestError('groddle_admin_giant', $call, 400);
        }
        $now = time();
        $wait = $this->waitLeft($now);
        $answer = $wait > 0
            ? ['status' => 'wait', 'wait' => $wait]
            : (new RealtimeCall($this->minn))->post('giant_says', ['op' => 'say', 'id' => 'gs-' . bin2hex(random_bytes(8))] + $call);
        $delivery = self::deliveryOf($answer);
        $players = $delivery === 'live' ? max(0, (int) ($answer['players'] ?? 0)) : 0;
        $left = $delivery === 'live' ? self::GAP : max(0, (int) ($answer['wait'] ?? 0));
        AdminConsole::recordAction($this->minn->db, $admin->id, 0, 'giant_says', $call + ['players' => $players], $delivery, $now);
        return Response::json(['delivery' => $delivery, 'players' => $players, 'wait' => $left, 'text' => self::text(self::GIANTS[$call['giant']], $delivery, $players, $left)]);
    }

    /** Seconds left of the ten minutes, from the last message that went out. */
    private function waitLeft(int $now): int
    {
        $db = $this->minn->db;
        $last = $db->value('SELECT at FROM ' . $db->table(AdminConsole::ACTIONS) . " WHERE kind = 'giant_says' AND delivery = 'live' ORDER BY id DESC LIMIT 1");
        return is_string($last) ? self::waitOf((int) strtotime($last . ' UTC'), $now) : 0;
    }

    /** PURE: seconds left at $now of the gap after a message at $last. */
    public static function waitOf(int $last, int $now): int
    {
        return max(0, min(self::GAP, self::GAP - ($now - $last)));
    }

    /**
     * PURE: what the page asked for, checked, or the words for what is wrong. The words become one plain line.
     *
     * @return array{giant: string, text: string}|string
     */
    public static function callOf(mixed $body): array|string
    {
        $giant = is_array($body) ? ($body['giant'] ?? null) : null;
        if (!is_string($giant) || !isset(self::GIANTS[$giant])) {
            return 'Choose a Giant first.';
        }
        $text = is_string($body['text'] ?? null) ? mb_scrub($body['text'], 'UTF-8') : '';
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{Cc}\x{2028}\x{2029}]+/u', ' ', $text)));
        if ($text === '') {
            return 'Write a few words first.';
        }
        if (mb_strlen($text, 'UTF-8') > self::MAX) {
            return 'That is too long. ' . self::MAX . ' characters at most.';
        }
        return ['giant' => $giant, 'text' => $text];
    }

    /** PURE: the realtime server's answer as live | wait | none | down. */
    public static function deliveryOf(?array $answer): string
    {
        return match ($answer['status'] ?? null) {
            'sent' => 'live',
            'wait' => 'wait',
            'nobody' => 'none',
            default => 'down',
        };
    }

    /** PURE: plain words for the page after Send. */
    public static function text(string $name, string $delivery, int $players, int $wait): string
    {
        return match ($delivery) {
            'live' => "{$name} spoke to " . ($players === 1 ? '1 player' : "{$players} players") . ' online.',
            'wait' => 'A Giant spoke a short while ago. Try again in ' . self::minutes($wait) . '.',
            'none' => 'Nobody is online, so nothing was sent.',
            default => 'The realtime server did not answer. Look at the game before you try again.',
        };
    }

    private static function minutes(int $seconds): string
    {
        $n = max(1, (int) ceil($seconds / 60));
        return $n === 1 ? '1 minute' : "{$n} minutes";
    }
}
