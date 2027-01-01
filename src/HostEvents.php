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
 * Host an Event (Testers' Lab Beta, Groddle__Host_an_Event_design 2026-12-13):
 * User-driven one-time event spaces wired into The Testers' Lab.
 *
 * Routes (groddle/v1):
 *   POST  /groddle/v1/events                  Create event, pay currants, enter prep
 *   PATCH /groddle/v1/events/{id}             Edit name, message, style or decor in prep
 *   POST  /groddle/v1/events/{id}/invite      Send invite (Everyone or Link) -> gathering
 *   POST  /groddle/v1/events/{id}/cancel      Cancel in prep/gathering -> full refund
 *   POST  /groddle/v1/events/{id}/link        Generate new 8-char base32 link code
 *   GET   /groddle/v1/events/mine             Host's active event + latest unfilled draft
 *   GET   /groddle/v1/events/open             Public "What's on" open events list
 *   GET   /groddle/v1/events/code/{code}      Lookup an active event by 8-char code
 *   POST  /groddle/v1/events/service/status   Signed realtime server lifecycle updates
 *   POST  /groddle/v1/admin/events/{id}/close Admin force-close (no refund)
 *   POST  /groddle/v1/admin/events/{id}/hide  Admin hide from Global & What's on
 */
final readonly class HostEvents
{
    public const TABLE = 'groddle_events';
    public const GUESTS_TABLE = 'groddle_event_guests';
    public const SERVICE_STATUS_ROUTE = '/groddle/v1/events/service/status';

    private const ADMIN = 'manage_options';
    private const MAX_LIVE_WORLD = 12;
    private const GAME_DAY_SECONDS = 4 * 3600;
    private const PREP_HOLD_SECONDS = 3600;
    /** The realtime server's eventMaxTotal: base length plus Party ATM time. */
    private const MAX_TOTAL_SECONDS = 3 * 3600;
    /** Slack for the realtime server pushing deadlines back after downtime. */
    private const STALE_GRACE_SECONDS = 600;
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const KINDS = ['birthday', 'together', 'dance', 'meeting', 'games', 'other'];
    private const LENGTHS = [10, 30, 60, 120];
    private const FILLS = [5, 10, 15, 30];

    /** Style id => [venue, capacity, quoinVenue] */
    private const STYLES = [
        'birthday'  => ['staff_room', 16, false],
        'disco'     => ['party_hall', 30, false],
        'garden'    => ['party_hall', 30, false],
        'meeting'   => ['party_hall', 30, false],
        'games'     => ['party_hall', 30, false],
        'cosy'      => ['party_hall', 30, false],
        'moon'      => ['moon', 71, true],
        'mazzala'   => ['mazzala', 71, false],
        'rainbow'   => ['rainbow', 71, false],
        'pitchen'   => ['pitchen', 71, false],
        'nylon'     => ['nylon', 71, false],
        'val_holla' => ['val_holla', 71, true],
        'aquarius'  => ['aquarius', 71, true],
        'glitchmas' => ['glitchmas', 71, false],
    ];

    private const STANDARD_PRICES = [10 => 200, 30 => 500, 60 => 1000, 120 => 1800];
    private const QUOIN_PRICES = [10 => 300, 30 => 750, 60 => 1500, 120 => 2700];

    public function __construct(private Seams $minn)
    {
    }

    public static function price(string $style, int $minutes, bool $free = false): int
    {
        if ($free) {
            return 0;
        }
        $meta = self::STYLES[$style] ?? self::STYLES['birthday'];
        $table = $meta[2] ? self::QUOIN_PRICES : self::STANDARD_PRICES;
        return $table[$minutes] ?? $table[30];
    }

    #[Route(Method::Post, '/groddle/v1/events', policy: new Policy(Access::SignedIn))]
    public function create(Request $request): Response
    {
        $user = $this->signedInUser($request);
        $db = $this->minn->db;
        if (in_array('chat', Moderation::silenced($db, $user->id), true)) {
            throw new RestError('groddle_chat_silenced', 'You cannot host events while silenced from chat.', 403);
        }
        $isAdmin = Player::isAdmin($db, $user->id);
        if (!$isAdmin && TesterLab::tierOf($db, $user->id) < 1) {
            throw new RestError('groddle_event_lab_only', "Host an Event is in Testers' Lab Beta (requires over 25 report points).", 403);
        }

        $body = $request->json();
        $kind = is_string($body['kind'] ?? null) && in_array($body['kind'], self::KINDS, true) ? $body['kind'] : 'together';
        $style = is_string($body['style'] ?? null) && isset(self::STYLES[$body['style']]) ? $body['style'] : 'birthday';
        [$venue, $capacity] = self::STYLES[$style];

        $title = self::cleanText((string) ($body['title'] ?? ''), 40);
        if (mb_strlen($title) < 3) {
            throw new RestError('groddle_event_title', 'Give your event a name (3 to 40 characters).', 400);
        }
        if (WordFilter::has($title)) {
            throw new RestError('groddle_event_name_refused', 'Please pick a different event name.', 400);
        }
        $message = WordFilter::text(self::cleanText((string) ($body['message'] ?? ''), 140));
        $honoreeName = $kind === 'birthday' ? self::cleanText((string) ($body['honoreeName'] ?? ''), 32) : '';
        if ($honoreeName !== '' && WordFilter::has($honoreeName)) {
            throw new RestError('groddle_event_name_refused', 'Please pick a different name.', 400);
        }

        $lengthMin = (int) ($body['lengthMinutes'] ?? 30);
        if (!in_array($lengthMin, self::LENGTHS, true)) {
            $lengthMin = 30;
        }
        $fillMin = (int) ($body['fillMinutes'] ?? 15);
        if (!in_array($fillMin, self::FILLS, true)) {
            $fillMin = 15;
        }
        $maxNeeded = min(20, max(1, $capacity - 1));
        $minGuests = max(1, min($maxNeeded, (int) ($body['minGuests'] ?? 3)));
        $invite = ($body['invite'] ?? 'everyone') === 'link' ? 'link' : 'everyone';

        // I1335: the Party Hall's size is chosen here and never changes after; the price is the same.
        $wide = $venue === 'party_hall' && is_array($body['decor'] ?? null) && ($body['decor']['size'] ?? null) === 'wide';
        $decor = self::cleanDecor($body['decor'] ?? null, $wide);
        $cost = self::price($style, $lengthMin, $isAdmin);
        $hostName = self::cleanText((string) ($user->displayName ?? 'Glitch'), 64) ?: 'Glitch';
        $t = $db->table(self::TABLE);
        $users = $db->table('users');

        // Atomically serialize per-host creation, enforce single active event, charge currants, and insert.
        $created = Ledger::atomically($db, function () use (
            $db, $t, $users, $user, $hostName, $honoreeName, $kind, $title, $message,
            $style, $venue, $capacity, $minGuests, $lengthMin, $fillMin, $invite, $decor, $cost
        ): array {
            $db->row("SELECT ID FROM {$users} WHERE ID = ? FOR UPDATE", [$user->id]);
            $active = $db->rows("SELECT id, status, invited_at, fill_s, started_at, ends_at FROM {$t} WHERE host_id = ? AND status IN ('prep','queued','gathering','running') FOR UPDATE", [$user->id]);
            $nowCheck = time();
            foreach ($active as $r) {
                // A running row past its end is over (#1508); a stale gathering row still blocks so the host can cancel it for the refund.
                if (self::effectiveStatus($r, $nowCheck) !== 'over') {
                    throw new RestError('groddle_event_busy', 'You already have an active event. Finish or cancel it first.', 409);
                }
            }
            $spendOp = '';
            if ($cost > 0) {
                $spendOp = 'event-' . bin2hex(random_bytes(8));
                $res = (new LedgerSpend($this->minn))->spendDirect($spendOp, $user->id, 'event', $cost);
                if (($res['status'] ?? '') !== 'settled') {
                    throw new RestError('groddle_event_currants', "You don't have enough currants for this event.", 409);
                }
            }
            $now = time();
            $stamp = gmdate('Y-m-d H:i:s', $now);
            $code = $this->uniqueCode();
            $street = 'PARTY_EV_' . strtoupper(bin2hex(random_bytes(6)));
            $db->execute(
                "INSERT INTO {$t} (code, street, host_id, host_name, honoree_name, kind, title, message, style, venue, capacity, min_guests, length_s, fill_s, invite, status, created_at, cost, spend_op, decor) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'prep', ?, ?, ?, ?)",
                [
                    $code,
                    $street,
                    $user->id,
                    $hostName,
                    $honoreeName,
                    $kind,
                    $title,
                    $message,
                    $style,
                    $venue,
                    $capacity,
                    $minGuests,
                    $lengthMin * 60,
                    $fillMin * 60,
                    $invite,
                    $stamp,
                    $cost,
                    $spendOp,
                    (string) json_encode($decor, JSON_UNESCAPED_SLASHES),
                ]
            );
            $id = (int) $db->insertId();
            $row = $db->row("SELECT * FROM {$t} WHERE id = ?", [$id]);
            return ['id' => $id, 'view' => self::view($row), 'spendOp' => $spendOp, 'stamp' => $stamp];
        });
        $id = $created['id'];
        $view = $created['view'];
        $spendOp = $created['spendOp'];
        $stamp = $created['stamp'];

        // Notify realtime server (best-effort; refund if down so player never loses currants).
        $rt = (new RealtimeCall($this->minn))->post('event_open', $view);
        if (!is_array($rt) || ($rt['status'] ?? '') !== 'ok') {
            Ledger::atomically($db, function () use ($db, $t, $id, $stamp, $spendOp, $user): void {
                $row = $db->row("SELECT id, refund_op FROM {$t} WHERE id = ? FOR UPDATE", [$id]);
                if ($row === null) {
                    return;
                }
                $refundOp = (string) ($row['refund_op'] ?? '');
                if ($spendOp !== '' && $refundOp === '') {
                    (new LedgerSpend($this->minn))->refundDirect($spendOp, $user->id);
                    $refundOp = $spendOp . '-r';
                }
                $db->execute("UPDATE {$t} SET status = 'cancelled', ended_at = ?, refund_op = ? WHERE id = ?", [$stamp, $refundOp, $id]);
            });
            throw new RestError('groddle_event_down', 'The realtime server is not answering right now. No currants were taken.', 503);
        }

        return Response::json(['event' => $view, 'spendOp' => $spendOp])
            ->withHeader('Cache-Control', 'private, no-store');
    }

    #[Route(Method::Patch, '/groddle/v1/events/{id:\d+}', policy: new Policy(Access::SignedIn))]
    public function update(Request $request, string $id): Response
    {
        $user = $this->signedInUser($request);
        $id = (int) $id;
        $row = $this->ownedEvent($id, $user->id);
        if ($row['status'] !== 'prep') {
            throw new RestError('groddle_event_locked', 'Decor and details are locked once invites go out.', 409);
        }
        $body = $request->json();
        $title = isset($body['title']) ? self::cleanText((string) $body['title'], 40) : (string) $row['title'];
        if (mb_strlen($title) < 3) {
            throw new RestError('groddle_event_title', 'Give your event a name (3 to 40 characters).', 400);
        }
        if (WordFilter::has($title)) {
            throw new RestError('groddle_event_name_refused', 'Please pick a different event name.', 400);
        }
        $message = isset($body['message']) ? WordFilter::text(self::cleanText((string) $body['message'], 140)) : (string) $row['message'];
        $held = json_decode((string) $row['decor'], true) ?: ['pieces' => [], 'swatches' => null];
        $decor = array_key_exists('decor', $body) ? self::cleanDecor($body['decor'], ($held['size'] ?? null) === 'wide') : $held;

        $t = $this->minn->db->table(self::TABLE);
        $this->minn->db->execute(
            "UPDATE {$t} SET title = ?, message = ?, decor = ? WHERE id = ?",
            [$title, $message, (string) json_encode($decor, JSON_UNESCAPED_SLASHES), $id]
        );
        $fresh = $this->minn->db->row("SELECT * FROM {$t} WHERE id = ?", [$id]);
        $view = self::view($fresh);
        (new RealtimeCall($this->minn))->post('event_decor', [
            'id' => $id,
            'title' => $title,
            'message' => $message,
            'decor' => $decor,
        ]);
        return Response::json(['event' => $view])->withHeader('Cache-Control', 'private, no-store');
    }

    #[Route(Method::Post, '/groddle/v1/events/{id:\d+}/invite', policy: new Policy(Access::SignedIn))]
    public function invite(Request $request, string $id): Response
    {
        $user = $this->signedInUser($request);
        $db = $this->minn->db;
        if (in_array('chat', Moderation::silenced($db, $user->id), true)) {
            throw new RestError('groddle_chat_silenced', 'You cannot invite players to events while silenced from chat.', 403);
        }
        $id = (int) $id;
        $t = $db->table(self::TABLE);
        $isAdmin = Player::isAdmin($db, $user->id);
        $body = $request->json();

        $invited = Ledger::atomically($db, function () use ($db, $t, $id, $user, $isAdmin, $body): array {
            $row = $db->row("SELECT * FROM {$t} WHERE id = ? FOR UPDATE", [$id]);
            if ($row === null) {
                throw new RestError('groddle_event_not_found', 'Event not found.', 404);
            }
            if ((int) $row['host_id'] !== $user->id && !$isAdmin) {
                throw new RestError('groddle_event_owner', 'Only the host can change this event.', 403);
            }
            if ($row['status'] !== 'prep') {
                throw new RestError('groddle_event_phase', 'Invites have already gone out for this event.', 409);
            }

            $invite = is_string($body['invite'] ?? null)
                ? ($body['invite'] === 'link' ? 'link' : 'everyone')
                : (string) $row['invite'];

            if ($invite === 'everyone' && !$isAdmin) {
                // Limit: 1 Everyone invite per host per game day (4 real hours), allowing 1 retry if previous was unfilled.
                $since = gmdate('Y-m-d H:i:s', time() - self::GAME_DAY_SECONDS);
                $recent = $db->rows(
                    "SELECT id, status FROM {$t} WHERE host_id = ? AND invite = 'everyone' AND invited_at >= ? AND id <> ?",
                    [$user->id, $since, $id]
                );
                $nonRetryCount = 0;
                $unfilledCount = 0;
                foreach ($recent as $r) {
                    if (($r['status'] ?? '') === 'unfilled') {
                        $unfilledCount++;
                    } else {
                        $nonRetryCount++;
                    }
                }
                if ($nonRetryCount >= 1 || $unfilledCount >= 2) {
                    throw new RestError('groddle_event_rate', 'You can send one Everyone invite per game day (4 hours). You can still invite with a link!', 429);
                }
            }

            $now = time();
            $live = $db->rows("SELECT status, invited_at, fill_s, started_at, ends_at FROM {$t} WHERE status IN ('gathering','running')");
            $liveCount = count(array_filter($live, static fn (array $r): bool => !self::expired($r, $now)));
            $nextStatus = $liveCount >= self::MAX_LIVE_WORLD ? 'queued' : 'gathering';
            $stamp = gmdate('Y-m-d H:i:s', $now);
            $db->execute(
                "UPDATE {$t} SET invite = ?, status = ?, invited_at = ? WHERE id = ?",
                [$invite, $nextStatus, $stamp, $id]
            );
            $fresh = $db->row("SELECT * FROM {$t} WHERE id = ?", [$id]);
            return ['view' => self::view($fresh), 'invite' => $invite, 'status' => $nextStatus];
        });

        $rt = (new RealtimeCall($this->minn))->post('event_invite_send', [
            'id' => $id,
            'invite' => $invited['invite'],
            'status' => $invited['status'],
        ]);
        return Response::json([
            'event' => $invited['view'],
            'globalQueuedUntil' => is_array($rt) ? ($rt['globalQueuedUntil'] ?? 0) : 0,
        ])->withHeader('Cache-Control', 'private, no-store');
    }

    #[Route(Method::Post, '/groddle/v1/events/{id:\d+}/cancel', policy: new Policy(Access::SignedIn))]
    public function cancel(Request $request, string $id): Response
    {
        $user = $this->signedInUser($request);
        $id = (int) $id;
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $result = Ledger::atomically($db, function () use ($db, $t, $id, $user): array {
            $row = $db->row("SELECT * FROM {$t} WHERE id = ? FOR UPDATE", [$id]);
            if ($row === null) {
                throw new RestError('groddle_event_not_found', 'Event not found.', 404);
            }
            if ((int) $row['host_id'] !== $user->id && !Player::isAdmin($db, $user->id)) {
                throw new RestError('groddle_event_owner', 'Only the host can change this event.', 403);
            }
            if (!in_array($row['status'], ['prep', 'queued', 'gathering'], true)) {
                throw new RestError('groddle_event_started', 'This event has already started and cannot be cancelled for a refund.', 409);
            }
            $stamp = gmdate('Y-m-d H:i:s', time());
            $refundOp = (string) ($row['refund_op'] ?? '');
            $refunded = 0;
            if (($row['spend_op'] ?? '') !== '' && $refundOp === '') {
                (new LedgerSpend($this->minn))->refundDirect((string) $row['spend_op'], (int) $row['host_id']);
                $refundOp = (string) $row['spend_op'] . '-r';
                $refunded = (int) $row['cost'];
            }
            $db->execute(
                "UPDATE {$t} SET status = 'cancelled', ended_at = ?, refund_op = ? WHERE id = ?",
                [$stamp, $refundOp, $id]
            );
            return ['refundOp' => $refundOp, 'refunded' => $refunded];
        });
        (new RealtimeCall($this->minn))->post('event_cancel', ['id' => $id, 'refundOp' => $result['refundOp'], 'refunded' => $result['refunded']]);
        return Response::json(['status' => 'cancelled', 'refundOp' => $result['refundOp'], 'refunded' => $result['refunded']])
            ->withHeader('Cache-Control', 'private, no-store');
    }

    #[Route(Method::Post, '/groddle/v1/events/{id:\d+}/link', policy: new Policy(Access::SignedIn))]
    public function rotateLink(Request $request, string $id): Response
    {
        $user = $this->signedInUser($request);
        $id = (int) $id;
        $row = $this->ownedEvent($id, $user->id);
        if (!in_array(self::effectiveStatus($row, time()), ['prep', 'queued', 'gathering', 'running'], true)) {
            throw new RestError('groddle_event_over', 'This event has already ended.', 409);
        }
        $code = $this->uniqueCode();
        $t = $this->minn->db->table(self::TABLE);
        $this->minn->db->execute("UPDATE {$t} SET code = ? WHERE id = ?", [$code, $id]);
        (new RealtimeCall($this->minn))->post('event_link', ['id' => $id, 'code' => $code]);
        return Response::json(['code' => $code])->withHeader('Cache-Control', 'private, no-store');
    }

    #[Route(Method::Get, '/groddle/v1/events/mine', policy: new Policy(Access::SignedIn))]
    public function mine(Request $request): Response
    {
        $user = $this->signedInUser($request);
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $now = time();
        $active = null;
        $rows = $db->rows(
            "SELECT * FROM {$t} WHERE host_id = ? AND status IN ('prep','queued','gathering','running') ORDER BY id DESC LIMIT 10",
            [$user->id]
        );
        foreach ($rows as $row) {
            if (self::effectiveStatus($row, $now) !== 'over') {
                $active = $row;
                break;
            }
        }
        $draft = $db->row(
            "SELECT * FROM {$t} WHERE host_id = ? AND status = 'unfilled' ORDER BY id DESC LIMIT 1",
            [$user->id]
        );
        return Response::json([
            'active' => $active !== null ? self::view($active) : null,
            'draft' => $draft !== null ? self::view($draft) : null,
        ])->withHeader('Cache-Control', 'private, no-store');
    }

    #[Route(Method::Get, '/groddle/v1/events/open', policy: new Policy(Access::Public))]
    public function open(Request $request): Response
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $rows = $db->rows(
            "SELECT * FROM {$t} WHERE status IN ('gathering','running') AND invite = 'everyone' AND hidden_by IS NULL ORDER BY id DESC LIMIT 200"
        );
        $now = time();
        $rows = array_slice(array_values(array_filter($rows, static fn (array $r): bool => !self::expired($r, $now))), 0, 20);
        $events = array_map(static fn (array $r): array => self::view($r), $rows);
        return Response::json(['events' => $events])->withHeader('Cache-Control', 'private, no-store');
    }

    #[Route(Method::Get, '/groddle/v1/events/code/{code:[A-Za-z0-9]{4,12}}', policy: new Policy(Access::Public))]
    public function byCode(Request $request, string $code): Response
    {
        $code = strtoupper($code);
        $t = $this->minn->db->table(self::TABLE);
        $row = $this->minn->db->row("SELECT * FROM {$t} WHERE code = ? LIMIT 1", [$code]);
        if ($row === null) {
            throw new RestError('groddle_event_not_found', 'That event link is no longer active.', 404);
        }
        return Response::json(['event' => self::view($row)])->withHeader('Cache-Control', 'private, no-store');
    }

    #[Route(Method::Post, self::SERVICE_STATUS_ROUTE, policy: new Policy(Access::Public))]
    public function serviceStatus(Request $request): Response
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', self::SERVICE_STATUS_ROUTE, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $body = json_decode($request->body, true);
        if (!is_array($body)) {
            throw new RestError('groddle_event_bad', 'Bad payload.', 400);
        }
        $id = (int) ($body['id'] ?? 0);
        $status = is_string($body['status'] ?? null) ? $body['status'] : '';
        $allowed = ['prep', 'queued', 'gathering', 'running', 'over', 'unfilled', 'cancelled', 'closed'];
        if ($id <= 0 || !in_array($status, $allowed, true)) {
            throw new RestError('groddle_event_bad', 'Bad status.', 400);
        }
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $out = Ledger::atomically($db, function () use ($db, $t, $id, $status, $body): array {
            $row = $db->row("SELECT * FROM {$t} WHERE id = ? FOR UPDATE", [$id]);
            if ($row === null) {
                return ['status' => 'missing'];
            }
            $curStatus = (string) $row['status'];
            if (in_array($curStatus, ['cancelled', 'closed', 'over'], true) && in_array($status, ['prep', 'queued', 'gathering', 'running'], true)) {
                return ['status' => 'ok', 'refundOp' => (string) $row['refund_op']];
            }
            $now = time();
            $stamp = gmdate('Y-m-d H:i:s', $now);
            $startedAt = $row['started_at'];
            $endsAt = $row['ends_at'];
            $endedAt = $row['ended_at'];
            if ($status === 'running' && $startedAt === null) {
                $startedAt = $stamp;
            }
            if (isset($body['endsAt']) && is_numeric($body['endsAt']) && (int) $body['endsAt'] > 0) {
                $endsAt = gmdate('Y-m-d H:i:s', (int) floor((float) $body['endsAt'] / 1000));
            }
            if (in_array($status, ['over', 'unfilled', 'cancelled', 'closed'], true) && $endedAt === null) {
                $endedAt = $stamp;
            }
            $peak = max((int) $row['peak_guests'], (int) ($body['peakGuests'] ?? 0));
            $refundOp = (string) $row['refund_op'];
            if (in_array($status, ['unfilled', 'cancelled'], true) && $startedAt === null && ($row['spend_op'] ?? '') !== '' && $refundOp === '') {
                (new LedgerSpend($this->minn))->refundDirect((string) $row['spend_op'], (int) $row['host_id']);
                $refundOp = (string) $row['spend_op'] . '-r';
            }
            $db->execute(
                "UPDATE {$t} SET status = ?, started_at = ?, ends_at = ?, ended_at = ?, peak_guests = ?, refund_op = ? WHERE id = ?",
                [$status, $startedAt, $endsAt, $endedAt, $peak, $refundOp, $id]
            );
            return ['status' => 'ok', 'refundOp' => $refundOp];
        });
        return Response::json($out);
    }

    #[Route(Method::Post, '/groddle/v1/admin/events/{id:\d+}/close', policy: new Policy(Access::Cap, self::ADMIN))]
    public function adminClose(Request $request, string $id): Response
    {
        $id = (int) $id;
        $t = $this->minn->db->table(self::TABLE);
        $this->minn->db->execute("UPDATE {$t} SET status = 'closed', ended_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s'), $id]);
        (new RealtimeCall($this->minn))->post('event_close', ['id' => $id]);
        return Response::json(['status' => 'closed']);
    }

    #[Route(Method::Post, '/groddle/v1/admin/events/{id:\d+}/hide', policy: new Policy(Access::Cap, self::ADMIN))]
    public function adminHide(Request $request, string $id): Response
    {
        $admin = $this->minn->user();
        $id = (int) $id;
        $t = $this->minn->db->table(self::TABLE);
        $this->minn->db->execute("UPDATE {$t} SET hidden_by = ? WHERE id = ?", [$admin?->id ?? 1, $id]);
        (new RealtimeCall($this->minn))->post('event_hide', ['id' => $id]);
        return Response::json(['status' => 'hidden']);
    }

    private function signedInUser(Request $request): object
    {
        $user = $this->minn->user() ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        Logins::guard($request, $user->id);
        if (AdminConsole::banned($this->minn->db, $user->id) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        return $user;
    }

    /** @return array<string, mixed> */
    private function ownedEvent(int $id, int $userId): array
    {
        $t = $this->minn->db->table(self::TABLE);
        $row = $this->minn->db->row("SELECT * FROM {$t} WHERE id = ?", [$id]);
        if ($row === null) {
            throw new RestError('groddle_event_not_found', 'Event not found.', 404);
        }
        if ((int) $row['host_id'] !== $userId && !Player::isAdmin($this->minn->db, $userId)) {
            throw new RestError('groddle_event_owner', 'Only the host can change this event.', 403);
        }
        return $row;
    }

    private function uniqueCode(): string
    {
        $t = $this->minn->db->table(self::TABLE);
        $chars = self::CODE_ALPHABET;
        $n = strlen($chars);
        for ($try = 0; $try < 12; $try++) {
            $code = '';
            $bytes = random_bytes(8);
            for ($i = 0; $i < 8; $i++) {
                $code .= $chars[ord($bytes[$i]) % $n];
            }
            if ($this->minn->db->row("SELECT id FROM {$t} WHERE code = ? LIMIT 1", [$code]) === null) {
                return $code;
            }
        }
        return strtoupper(bin2hex(random_bytes(4)));
    }

    private static function cleanText(string $s, int $max): string
    {
        $s = WordFilter::untag($s);
        $s = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s) ?? '';
        $s = trim(preg_replace('/\s+/', ' ', $s) ?? '');
        return mb_substr($s, 0, $max);
    }

    /**
     * $wide: this event has the wide Party Hall (2,700 px, else 1,800), so its pieces may stand further out.
     *
     * @return array{pieces: list<array{slot: string, piece: string, x: int}>, swatches: ?array<string, string>, size?: string}
     */
    private static function cleanDecor(mixed $raw, bool $wide = false): array
    {
        $half = $wide ? 1350 : 900;
        $list = is_array($raw) && is_array($raw['pieces'] ?? null) ? $raw['pieces'] : (is_array($raw) ? $raw : []);
        $pieces = [];
        foreach ($list as $row) {
            if (count($pieces) >= 40) {
                break;
            }
            if (!is_array($row)) {
                continue;
            }
            $slot = is_string($row['slot'] ?? null) ? $row['slot'] : '';
            $piece = is_string($row['piece'] ?? null) ? $row['piece'] : '';
            if (preg_match('/^[a-z_]{1,24}$/', $slot) !== 1 || preg_match('/^[a-z0-9_]{1,32}$/', $piece) !== 1) {
                continue;
            }
            $x = max(-$half, min($half, (int) ($row['x'] ?? 0)));
            $item = ['slot' => $slot, 'piece' => $piece, 'x' => $x];
            if (!empty($row['flip'])) {
                $item['flip'] = true;
            }
            $pieces[] = $item;
        }
        $swatches = null;
        if (is_array($raw) && is_array($raw['swatches'] ?? null)) {
            $sw = [];
            foreach (['wall', 'floor', 'ceiling'] as $k) {
                if (is_string($raw['swatches'][$k] ?? null) && preg_match('/^[a-z0-9_]{1,32}$/', $raw['swatches'][$k]) === 1) {
                    $sw[$k] = $raw['swatches'][$k];
                }
            }
            if ($sw !== []) {
                $swatches = $sw;
            }
        }
        return ['pieces' => $pieces, 'swatches' => $swatches] + ($wide ? ['size' => 'wide'] : []);
    }

    /**
     * #1508: the realtime server can lose an event (its save file) and never
     * report the end, leaving the row 'gathering' or 'running' for good. Read
     * such a row as finished once it is past any time the server could still
     * hold it: a running row past its end, a gathering row past its fill
     * window. Read only: nothing is written and nothing is refunded.
     *
     * @param array<string, mixed> $r
     */
    public static function expired(array $r, int $now): bool
    {
        $status = (string) ($r['status'] ?? '');
        if ($status === 'running') {
            $end = self::utc($r['ends_at'] ?? null);
            if ($end === null) {
                $start = self::utc($r['started_at'] ?? null);
                if ($start === null) {
                    return false;
                }
                $end = $start + self::MAX_TOTAL_SECONDS;
            }
            return $now > $end + self::STALE_GRACE_SECONDS;
        }
        if ($status === 'gathering') {
            $invited = self::utc($r['invited_at'] ?? null);
            if ($invited === null) {
                return false;
            }
            return $now > $invited + max(60, (int) ($r['fill_s'] ?? 0)) + self::STALE_GRACE_SECONDS;
        }
        return false;
    }

    /**
     * The status to show and gate on. Only a running row reads as 'over': a
     * stale gathering row keeps its status so the host still sees it and can
     * cancel it for the refund (cancel() works from 'gathering').
     *
     * @param array<string, mixed> $r
     */
    public static function effectiveStatus(array $r, int $now): string
    {
        $status = (string) ($r['status'] ?? '');
        return $status === 'running' && self::expired($r, $now) ? 'over' : $status;
    }

    /** Unix seconds from a UTC 'Y-m-d H:i:s' column, null when unset. */
    private static function utc(mixed $v): ?int
    {
        if (!is_string($v) || $v === '' || str_starts_with($v, '0000')) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', substr($v, 0, 19), new \DateTimeZone('UTC'));
        return $d === false ? null : $d->getTimestamp();
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    public static function view(array $r): array
    {
        $now = time();
        $invited = self::utc($r['invited_at'] ?? null);
        $decor = json_decode((string) ($r['decor'] ?? ''), true);
        if (!is_array($decor)) {
            $decor = ['pieces' => [], 'swatches' => null];
        }
        return [
            'id' => (int) $r['id'],
            'code' => (string) $r['code'],
            'street' => (string) $r['street'],
            'hostId' => (int) $r['host_id'],
            'hostName' => (string) $r['host_name'],
            'honoreeName' => (string) ($r['honoree_name'] ?? ''),
            'kind' => (string) $r['kind'],
            'title' => (string) $r['title'],
            'message' => (string) ($r['message'] ?? ''),
            'style' => (string) $r['style'],
            'venue' => (string) $r['venue'],
            'capacity' => (int) $r['capacity'],
            'minGuests' => (int) $r['min_guests'],
            'lengthSeconds' => (int) $r['length_s'],
            'fillSeconds' => (int) $r['fill_s'],
            'invite' => (string) $r['invite'],
            'phase' => self::effectiveStatus($r, $now),
            'expired' => self::expired($r, $now),
            'cost' => (int) $r['cost'],
            'spendOp' => (string) ($r['spend_op'] ?? ''),
            'refundOp' => (string) ($r['refund_op'] ?? ''),
            'decor' => $decor,
            'peakGuests' => (int) ($r['peak_guests'] ?? 0),
            'hidden' => $r['hidden_by'] !== null,
            'createdAt' => (string) $r['created_at'],
            'invitedAt' => $r['invited_at'],
            'startedAt' => $r['started_at'],
            'endsAt' => $r['ends_at'],
            'fillUntil' => $invited !== null ? ($invited + max(60, (int) ($r['fill_s'] ?? 0))) * 1000 : 0,
        ];
    }
}
