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

/**
 * Stripe's webhook (POST /wp-json/groddle/v1/stripe/webhook): how a support settles for certain, server to server.
 * Open to anyone (Stripe signs in no cookie), so nothing is believed until the Stripe-Signature header checks out
 * against a webhook signing secret StripeKeys keeps: HMAC-SHA256 of "<t>.<raw body>", any v1 signature matching,
 * with the timestamp within TOLERANCE seconds of now (verify). Test and live events come signed with their own
 * endpoint's secret (Austin 2026-12-07, live keys): each event is checked against the secret of the mode it claims
 * (its "livemode"), whichever mode the site is in, so a test support still open keeps settling after the switch to
 * live. A mode whose secret isn't saved answers 503 and changes nothing; an event that claims the other mode fails
 * the check, since its claim is inside the signed body. Each event is handled once: its id goes into
 * groddle_stripe_events first, and a repeat (Stripe retries, or a replayed request) answers 200 "duplicate" and
 * changes nothing (Supports::claimEvent).
 *
 * Handled: checkout.session.completed and checkout.session.async_payment_succeeded (Supports::settleSession),
 * invoice.paid (a monthly support's payment, Supports::invoicePaid), customer.subscription.updated and
 * customer.subscription.deleted (its status, Supports::subscriptionChanged). Anything else answers 200 "ignored".
 * Which payments reach the Contribute ledger and get our emails is Supports' rule (in live mode, live payments
 * only). The console's switch is never asked: a support
 * already open still settles while the site offers no new ones. Settling sends the supporter's thanks email, and a
 * monthly support's end its goodbye, each once per support (Supports::mailOnce), so a replay never mails again.
 *
 *   200 {"received":true,"outcome":"..."}    400 bad signature or body    503 no webhook secret saved for the
 *   event's mode
 *   500 when handling failed (the event's claim is let go, so Stripe's retry runs it again)
 *
 * REST answers are never in the host's page cache, and the route asks for no sign-in. Nothing from the event or
 * the header is logged.
 */
final readonly class StripeWebhook
{
    public const PATH = '/groddle/v1/stripe/webhook';
    /** Seconds a signature's timestamp may be from now (Stripe's own libraries use 300). */
    public const TOLERANCE = 300;

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, self::PATH, policy: new Policy(Access::Public))]
    public function receive(Request $request): Response
    {
        $keys = StripeKeys::fromSite($this->minn->site);
        $mode = self::claimedMode($request->body);
        $secret = $keys->webhookSecret($mode);
        if ($secret === '') {
            return self::answer(['received' => false, 'outcome' => 'not configured'], 503);
        }
        $event = self::verify($request->body, (string) ($request->header('stripe-signature') ?? ''), $secret, time());
        if (is_string($event)) {
            return self::answer(['received' => false, 'outcome' => $event], 400);
        }
        if ((($event['livemode'] ?? false) === true ? 'live' : 'test') !== $mode) {
            return self::answer(['received' => false, 'outcome' => 'bad body'], 400);
        }
        $supports = new Supports($this->minn->db, $this->minn->site, $this->minn->http, Supports::mailer($this->minn));
        try {
            $outcome = $supports->handleEvent($event, time());
        } catch (\Throwable) {
            $supports->releaseEvent((string) $event['id']);
            return self::answer(['received' => false, 'outcome' => 'failed'], 500);
        }
        return self::answer(['received' => true, 'outcome' => $outcome], 200);
    }

    private static function answer(array $body, int $status): Response
    {
        return Response::json($body, $status)->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * PURE: the event a signed request carries, or why it is refused ('no signature', 'bad signature', 'stale',
     * 'bad body'). The header is "t=<unix>,v1=<hex>[,v1=<hex>...]" (a v0 is ignored); the signed text is the
     * timestamp, a dot and the body exactly as it came; the key is the whole whsec_ string, as Stripe uses it.
     *
     * @return array<string, mixed>|string
     */
    public static function verify(string $body, string $header, string $secret, int $now, int $tolerance = self::TOLERANCE): array|string
    {
        $t = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't' && preg_match('/^\d{1,12}$/', $v) === 1) {
                $t = (int) $v;
            } elseif ($k === 'v1' && preg_match('/^[0-9a-f]{64}$/', $v) === 1) {
                $signatures[] = $v;
            }
        }
        if ($t === null || $signatures === [] || $secret === '') {
            return 'no signature';
        }
        $expected = hash_hmac('sha256', $t . '.' . $body, $secret);
        $match = false;
        foreach ($signatures as $s) {
            $match = hash_equals($expected, $s) || $match;
        }
        if (!$match) {
            return 'bad signature';
        }
        if (abs($now - $t) > $tolerance) {
            return 'stale';
        }
        $event = json_decode($body, true);
        if (!is_array($event) || !is_string($event['id'] ?? null) || preg_match('/^evt_[A-Za-z0-9]{6,240}$/', $event['id']) !== 1 || !is_string($event['type'] ?? null) || !is_array($event['data']['object'] ?? null)) {
            return 'bad body';
        }
        return $event;
    }

    /**
     * PURE: the mode an event claims before it is checked ('live' when its top-level "livemode" is true, else 'test'),
     * only to choose which signing secret checks it: nothing else is read from a body before verify.
     */
    public static function claimedMode(string $body): string
    {
        $claim = json_decode($body, true);
        return is_array($claim) && ($claim['livemode'] ?? false) === true ? 'live' : 'test';
    }

    /** PURE: a Stripe-Signature header for a body (the tests, and a local replay): "t=<now>,v1=<hex>". */
    public static function sign(string $body, string $secret, int $now): string
    {
        return 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $body, $secret);
    }
}
