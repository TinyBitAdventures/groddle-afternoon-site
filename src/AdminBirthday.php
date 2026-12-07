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
 * The birthday party (ours, Austin 2026-12-07): an administrator starts a one-time event for a
 * player's birthday from the console (/console/, manage_options only). The realtime server runs it
 * (groddle-afternoon-server birthday.go): every player online not in the tutorial is taken into
 * one Party Space instance, the birthday room (the game's js/birthday-party.js), for 10 minutes
 * (or 5, 15 or 30, picked in the console), and so is anyone who signs in while it runs; Leave is for
 * good; at the end everyone goes back. Warnings at 1 minute, and at 5 when the party is longer.
 *
 * - POST groddle/v1/admin/birthday {name, message?, gifts?: [{c, n}], minutes?: 5|10|15|30}: start
 *   (409 while one runs; one at a time). The name and message are plain text (markup characters dropped, as the server and
 *   the game drop them); the gifts default to the game's BDAY_GIFTS and must be tradeable classes.
 * - POST groddle/v1/admin/birthday/end: end it now (everyone goes back).
 * - POST groddle/v1/ledger/event-cake (signed by the realtime server): a guest's one slice of the
 *   cake, one CAKE_CLASS (lane bdayfun, Austin 2026-12-07), idempotent by its op (birthday.go bdayCakeOp).
 * - GET  groddle/v1/admin/birthday: what is running (the server's answer: time left, who is inside).
 * - POST groddle/v1/ledger/event-gift (the realtime server's, signed): one gift from the table to
 *   one player, a settled trade from nobody under the op the server made from the event, the
 *   player and the class (admin-give-<16 hex>, the console give's shape, so the page applies it
 *   once and a missed one comes back at the next load). Only the running event's list, at its
 *   count; asking again answers as recorded, so each player gets each gift once.
 * One console log line a start and an end (kind birthday).
 */
final readonly class AdminBirthday
{
    public const OPTION = 'groddle_birthday_event';
    public const GIFT_ROUTE = '/groddle/v1/ledger/event-gift';
    public const CAKE_ROUTE = '/groddle/v1/ledger/event-cake';
    /**
     * A slice of the party's cake: one Pumpkin Pie (Tiny Speck's own food: Glitch had no cake to eat;
     * birthday.go bdayCakeClass, the game's BDAY_CAKE.c).
     */
    public const CAKE_CLASS = 'pumpkin_pie';
    public const NAME_MAX = 32;
    public const MESSAGE_MAX = 140;
    public const GIFTS_MAX = 12;
    public const GIFT_EACH = 5;
    public const MINUTES = 10;
    /** The console's lengths (minutes): birthday.go bdayLengths, the game's BDAY_LENGTHS. */
    public const LENGTHS = [5, 10, 15, 30];

    /** The game's BDAY_GIFTS (js/birthday-party.js). */
    public const DEFAULT_GIFTS = [
        ['c' => 'pumpkin_pie', 'n' => 1],
        ['c' => 'gammas_pancakes', 'n' => 1],
        ['c' => 'bubble_tea', 'n' => 1],
        ['c' => 'fruity_juice', 'n' => 1],
        ['c' => 'birch_candy', 'n' => 2],
        ['c' => 'fortune_cookie', 'n' => 1],
    ];

    private const ADMIN = 'manage_options';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/admin/birthday', policy: new Policy(Access::Cap, self::ADMIN))]
    public function status(Request $request): Response
    {
        $answer = (new RealtimeCall($this->minn))->post('birthday', []);
        if (!is_array($answer)) {
            return Response::json(['delivery' => 'down', 'event' => null, 'gifts' => self::DEFAULT_GIFTS, 'lengths' => self::LENGTHS]);
        }
        $guests = array_values(array_filter((array) ($answer['guests'] ?? []), 'is_string'));
        return Response::json(['delivery' => 'live', 'event' => $answer['event'] ?? null, 'inside' => (int) ($answer['inside'] ?? 0), 'guests' => $guests, 'left' => (int) ($answer['left'] ?? 0), 'gifts' => self::DEFAULT_GIFTS, 'lengths' => self::LENGTHS]);
    }

    #[Route(Method::Post, '/groddle/v1/admin/birthday', policy: new Policy(Access::Cap, self::ADMIN))]
    public function start(Request $request): Response
    {
        $admin = $this->minn->user();
        if ($admin === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        $body = $request->json();
        $name = self::clean(is_string($body['name'] ?? null) ? $body['name'] : '', self::NAME_MAX);
        if ($name === '') {
            throw new RestError('groddle_birthday_name', 'Whose birthday is it? Type their name.', 400);
        }
        $message = self::clean(is_string($body['message'] ?? null) ? $body['message'] : '', self::MESSAGE_MAX);
        $economy = Economy::shared();
        $gifts = self::cleanGifts(is_array($body['gifts'] ?? null) ? $body['gifts'] : self::DEFAULT_GIFTS, static fn (string $c): bool => $economy->tradeable($c));
        $minutes = (int) ($body['minutes'] ?? self::MINUTES);
        if (!in_array($minutes, self::LENGTHS, true)) {
            throw new RestError('groddle_birthday_minutes', 'Pick 5, 10, 15 or 30 minutes.', 400);
        }
        $by = (string) ($admin->displayName ?? '') ?: 'An administrator';
        $answer = (new RealtimeCall($this->minn))->post('birthday_start', ['name' => $name, 'message' => $message, 'gifts' => $gifts, 'by' => self::clean($by, 60), 'minutes' => $minutes]);
        $status = $answer['status'] ?? null;
        $event = is_array($answer['event'] ?? null) ? $answer['event'] : null;
        if ($status === 'going') {
            throw new RestError('groddle_birthday_going', 'A birthday party is already going. End it first.', 409);
        }
        if ($status !== 'started' || $event === null || !is_string($event['id'] ?? null)) {
            throw new RestError('groddle_birthday_down', 'The realtime server is not answering, so no party started.', 503);
        }
        // What ledger/event-gift checks a take against: this event, its list, its end.
        // The name names a Snap taken in the room (Snaps::place: "Flask's birthday party"); the cake's class its slices.
        $this->minn->site->setOption(self::OPTION, (string) json_encode([
            'id' => $event['id'],
            'name' => $name,
            'gifts' => $gifts,
            'cake' => self::CAKE_CLASS,
            'until' => time() + $minutes * 60 + 300,
        ], JSON_UNESCAPED_SLASHES), 'off');
        $captured = (int) ($answer['captured'] ?? 0);
        AdminConsole::recordAction($this->minn->db, $admin->id, 0, 'birthday', ['name' => $name, 'message' => $message, 'gifts' => $gifts, 'minutes' => $minutes, 'captured' => $captured], 'live');
        $who = $captured === 1 ? '1 player' : "{$captured} players";
        $minutes = (int) ($event['minutes'] ?? $minutes);
        return Response::json(['delivery' => 'live', 'event' => $event, 'captured' => $captured, 'text' => "{$name}'s birthday party started; {$who} online went in. Anyone who signs in in the next {$minutes} minutes goes in too."]);
    }

    #[Route(Method::Post, '/groddle/v1/admin/birthday/end', policy: new Policy(Access::Cap, self::ADMIN))]
    public function end(Request $request): Response
    {
        $admin = $this->minn->user();
        if ($admin === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        $answer = (new RealtimeCall($this->minn))->post('birthday_end', []);
        $status = $answer['status'] ?? null;
        if ($status === null) {
            throw new RestError('groddle_birthday_down', 'The realtime server is not answering.', 503);
        }
        AdminConsole::recordAction($this->minn->db, $admin->id, 0, 'birthday_end', [], $status === 'ended' ? 'live' : 'none');
        return Response::json(['delivery' => $status === 'ended' ? 'live' : 'none', 'text' => $status === 'ended' ? 'The party is over; everyone went back where they came from.' : 'No birthday party is going.']);
    }

    #[Route(Method::Post, self::GIFT_ROUTE, policy: new Policy(Access::Public))]
    public function gift(Request $request): Response
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', self::GIFT_ROUTE, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $body = json_decode($request->body, true);
        $op = is_array($body) ? ($body['op'] ?? null) : null;
        $user = is_array($body) ? ($body['id'] ?? null) : null;
        $eventId = is_array($body) ? ($body['event'] ?? null) : null;
        $c = is_array($body) ? ($body['c'] ?? null) : null;
        if (!is_string($op) || !is_int($user) || $user <= 0 || !is_string($eventId) || !is_string($c) || $op !== self::giftOp($eventId, $user, $c)) {
            throw new RestError('groddle_ledger_invalid', 'Not a birthday gift.', 400);
        }
        $event = json_decode((string) ($this->minn->site->option(self::OPTION) ?? ''), true);
        if (!is_array($event) || ($event['id'] ?? null) !== $eventId || (int) ($event['until'] ?? 0) < time()) {
            return Response::json(['status' => 'refused'], 409);
        }
        $n = 0;
        foreach ((array) ($event['gifts'] ?? []) as $row) {
            if (is_array($row) && ($row['c'] ?? null) === $c) {
                $n = (int) ($row['n'] ?? 0);
            }
        }
        if ($n <= 0 || !Economy::shared()->tradeable($c)) {
            return Response::json(['status' => 'refused'], 409);
        }
        $project = new LedgerProject($this->minn);
        $out = Ledger::atomically($this->minn->db, fn () => $project->settle($op, $user, ['items' => [], 'currants' => 0], ['items' => [$c => $n], 'currants' => 0], time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /**
     * A guest's slice of the cake (birthday.go slice): signed by the realtime server, one per event and
     * player (its op), one CAKE_CLASS, while the event the console started is going.
     */
    #[Route(Method::Post, self::CAKE_ROUTE, policy: new Policy(Access::Public))]
    public function cake(Request $request): Response
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', self::CAKE_ROUTE, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $body = json_decode($request->body, true);
        $op = is_array($body) ? ($body['op'] ?? null) : null;
        $user = is_array($body) ? ($body['id'] ?? null) : null;
        $eventId = is_array($body) ? ($body['event'] ?? null) : null;
        $c = is_array($body) ? ($body['c'] ?? null) : null;
        if (!is_string($op) || !is_int($user) || $user <= 0 || !is_string($eventId) || $c !== self::CAKE_CLASS || $op !== self::cakeOp($eventId, $user)) {
            throw new RestError('groddle_ledger_invalid', 'Not a slice of birthday cake.', 400);
        }
        $event = json_decode((string) ($this->minn->site->option(self::OPTION) ?? ''), true);
        if (!is_array($event) || ($event['id'] ?? null) !== $eventId || (int) ($event['until'] ?? 0) < time() || !Economy::shared()->tradeable(self::CAKE_CLASS)) {
            return Response::json(['status' => 'refused'], 409);
        }
        $project = new LedgerProject($this->minn);
        $out = Ledger::atomically($this->minn->db, fn () => $project->settle($op, $user, ['items' => [], 'currants' => 0], ['items' => [self::CAKE_CLASS => 1], 'currants' => 0], time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /** birthday.go bdayCakeOp: one slice per event and player. */
    public static function cakeOp(string $event, int $user): string
    {
        return AdminConsole::GIVE_PREFIX . substr(hash('sha256', "groddle-birthday-cake/1|{$event}|{$user}"), 0, 16);
    }

    /**
     * Where a Snap taken in the party room was (Snaps::place): "<name>'s birthday party" while the
     * event the console started is going (and its few minutes' grace), else ''.
     */
    public static function placeName(Seams $minn): string
    {
        $event = json_decode((string) ($minn->site->option(self::OPTION) ?? ''), true);
        if (!is_array($event) || (int) ($event['until'] ?? 0) < time()) {
            return '';
        }
        $name = self::clean(is_string($event['name'] ?? null) ? $event['name'] : '', self::NAME_MAX);
        return $name === '' ? '' : "{$name}'s birthday party";
    }

    /** birthday.go bdayGiftOp: one op per event, player and class. */
    public static function giftOp(string $event, int $user, string $c): string
    {
        return AdminConsole::GIVE_PREFIX . substr(hash('sha256', "groddle-birthday-gift/1|{$event}|{$user}|{$c}"), 0, 16);
    }

    /** A dedication field as shown: controls and markup characters dropped, spaces folded, at most $max characters. */
    public static function clean(string $text, int $max): string
    {
        $text = (string) preg_replace('/[\t\n\r]/', ' ', $text);
        $text = (string) preg_replace('/[\x{0000}-\x{001f}\x{007f}-\x{009f}\x{200b}-\x{200f}\x{2028}-\x{202e}\x{2066}-\x{2069}]/u', '', $text);
        $text = str_replace(['<', '>', '&', '"', '`', '\\'], '', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return trim(mb_substr($text, 0, $max));
    }

    /**
     * The gifts list: tradeable classes, 1..GIFT_EACH each, no repeats, at most GIFTS_MAX.
     *
     * @param array<mixed> $list
     * @return list<array{c: string, n: int}>
     */
    public static function cleanGifts(array $list, callable $tradeable): array
    {
        $out = [];
        $seen = [];
        foreach ($list as $row) {
            $c = is_array($row) && is_string($row['c'] ?? null) ? $row['c'] : '';
            if (preg_match('/^[a-z0-9_]{1,64}$/', $c) !== 1 || isset($seen[$c]) || !$tradeable($c)) {
                continue;
            }
            $seen[$c] = true;
            $out[] = ['c' => $c, 'n' => max(1, min(self::GIFT_EACH, (int) ($row['n'] ?? 1)))];
            if (count($out) >= self::GIFTS_MAX) {
                break;
            }
        }
        return $out;
    }
}
