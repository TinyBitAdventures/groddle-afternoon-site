<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Http;

/**
 * The few Stripe API calls the site makes, server-side only, with the secret key from StripeKeys (Bearer, never
 * logged): the console's Test connection (GET /v1/balance), a Checkout Session made and read back
 * (POST and GET /v1/checkout/sessions), a Customer Portal session (POST /v1/billing_portal/sessions), and a
 * payment's receipt read on click (GET /v1/invoices/{id}, GET /v1/payment_intents/{id}). Form encoded, as Stripe's
 * API takes it.
 *
 * The client is handed in: the site's $minn->http (bound to minn.json's needs.http, which names
 * https://api.stripe.com/v1/), or a fake's in the tests (Minn\Http\Fake), so the tests never reach the network.
 *
 * Every call answers ['ok' => true, 'data' => array] or ['ok' => false, 'status' => int, 'error' => words]:
 * Stripe's own message for an error it explains (they never carry a whole key), else a plain line.
 */
final readonly class StripeApi
{
    public const BASE = 'https://api.stripe.com/v1/';

    public function __construct(private Http $http, private string $secret)
    {
    }

    /** GET /v1/balance: whether the key works (the console's Test connection). */
    public function balance(): array
    {
        return $this->call('GET', 'balance');
    }

    /** POST /v1/checkout/sessions with the params Supports::checkoutParams built; the idempotency key keeps a retry from making two. */
    public function createCheckout(array $params, string $idempotencyKey): array
    {
        return $this->call('POST', 'checkout/sessions', $params, $idempotencyKey);
    }

    /** GET /v1/checkout/sessions/{id}: the success page's check, so a support settles without webhooks. */
    public function checkoutSession(string $id): array
    {
        if (preg_match('/^cs_(?:test|live)_[A-Za-z0-9]{10,240}$/', $id) !== 1) {
            return ['ok' => false, 'status' => 400, 'error' => 'Not a Checkout Session id.'];
        }
        return $this->call('GET', 'checkout/sessions/' . $id);
    }

    /** POST /v1/billing_portal/sessions: a short-lived link to Stripe's page where a supporter manages their support. */
    public function portal(string $customer, string $returnUrl): array
    {
        if (preg_match('/^cus_[A-Za-z0-9]{6,240}$/', $customer) !== 1) {
            return ['ok' => false, 'status' => 400, 'error' => 'Not a customer id.'];
        }
        return $this->call('POST', 'billing_portal/sessions', ['customer' => $customer, 'return_url' => $returnUrl]);
    }

    /** GET /v1/invoices/{id}: a month's invoice, for its hosted page (the receipt, read when a supporter clicks Receipt). */
    public function invoice(string $id): array
    {
        if (preg_match('/^in_[A-Za-z0-9]{6,240}$/', $id) !== 1) {
            return ['ok' => false, 'status' => 400, 'error' => 'Not an invoice id.'];
        }
        return $this->call('GET', 'invoices/' . $id);
    }

    /** GET /v1/payment_intents/{id} with its latest charge expanded: a one-time payment, for the charge's receipt_url. */
    public function paymentIntent(string $id): array
    {
        if (preg_match('/^pi_[A-Za-z0-9]{6,240}$/', $id) !== 1) {
            return ['ok' => false, 'status' => 400, 'error' => 'Not a PaymentIntent id.'];
        }
        return $this->call('GET', 'payment_intents/' . $id, [], '', ['expand' => ['latest_charge']]);
    }

    private function call(string $method, string $path, array $form = [], string $idempotencyKey = '', array $query = []): array
    {
        if ($this->secret === '') {
            return ['ok' => false, 'status' => 0, 'error' => 'No Stripe secret key is saved.'];
        }
        $headers = ['Authorization' => 'Bearer ' . $this->secret];
        if ($idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        try {
            $reply = $method === 'GET'
                ? $this->http->get(self::BASE . $path, query: $query, headers: $headers, timeout: 15.0, redirects: 0, maxBytes: 1_048_576, hosts: [self::BASE])
                : $this->http->post(self::BASE . $path, form: $form, headers: $headers, timeout: 15.0, redirects: 0, maxBytes: 1_048_576, hosts: [self::BASE]);
        } catch (\Throwable) {
            return ['ok' => false, 'status' => 0, 'error' => 'Stripe could not be reached.'];
        }
        $data = $reply->failed() ? null : $reply->json();
        if ($reply->ok() && is_array($data)) {
            return ['ok' => true, 'data' => $data];
        }
        if ($reply->failed() || $reply->code === 0) {
            return ['ok' => false, 'status' => 0, 'error' => 'Stripe could not be reached.'];
        }
        $message = is_array($data) && is_array($data['error'] ?? null) && is_string($data['error']['message'] ?? null) ? $data['error']['message'] : '';
        return ['ok' => false, 'status' => $reply->code, 'error' => $message !== '' ? self::scrub($message) : "Stripe answered {$reply->code}."];
    }

    /** PURE: a message from Stripe with anything that looks like a whole key cut to its mask, to be safe in the console. */
    public static function scrub(string $message): string
    {
        return (string) preg_replace_callback('/\b(?:sk|rk|pk)_(?:test|live)_[A-Za-z0-9]{8,}|\bwhsec_[A-Za-z0-9+\/=]{8,}/', static fn (array $m): string => StripeKeys::mask($m[0]), mb_substr($message, 0, 300));
    }
}
