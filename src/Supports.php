<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Content\Site;
use Minn\Db;
use Minn\Http;

/**
 * Supporting Groddle with Stripe (Austin 2026-12-05: "players that want to support Groddle directly ... donate one
 * time and also recurring support"): the records, the amounts and the settling, TEST MODE for now (StripeKeys).
 *
 * The choice (choice()): one time (ONCE_PRESETS or a custom amount from ONCE_MIN to ONCE_MAX) or monthly
 * (MONTH_PRESETS or custom, MONTH_MIN to MONTH_MAX), in US dollars, checked here and never taken from the browser
 * as a price: the form sends which preset or the dollars typed, and the server builds the Checkout Session's
 * price_data itself (checkoutParams; no Products or Prices to make in Stripe beforehand). A signed-in supporter may
 * ask to be named on the Contribute page by their character's name (off unless ticked); a supporter who is not
 * signed in is never named.
 *
 * The tables (minn.json, additive): groddle_supports, one row a Checkout (its Stripe ids: the session, the
 * payment_intent or subscription, the customer; the amount, the interval, the status, the Minn user when signed in,
 * named or not), groddle_support_payments, one row a payment that came in (keyed by its Stripe reference: the
 * payment_intent of a one-time support, the invoice of each month, so the same payment is never counted twice,
 * whether the webhook or the success page saw it first), and groddle_stripe_events, the webhook events handled.
 * No card details ever: Checkout keeps them on Stripe's page.
 *
 * Statuses: open (sent to Checkout), failed (Checkout could not start), paid (one time, settled), processing
 * (Checkout done, the payment not yet), active / past_due / unpaid / canceled / incomplete... (a monthly support:
 * Stripe's subscription status), expired (Checkout left unfinished).
 *
 * Optionally (the console's toggle, LEDGER_OPTION, off by default) each payment that comes in is also a gift on the
 * Contribute ledger (ContributeLedger, once imported): "Stripe (one time)" or "Stripe (monthly)", and ", from
 * <character>" only for a named supporter. Either way, a payment that changes the page purges it from the host's
 * page cache (PageCache).
 */
final class Supports
{
    public const TABLE = 'groddle_supports';
    public const PAYMENTS = 'groddle_support_payments';
    public const EVENTS = 'groddle_stripe_events';

    /** One-time presets and the custom range, in cents. */
    public const ONCE_PRESETS = [500, 1000, 2500];
    public const ONCE_MIN = 200;
    public const ONCE_MAX = 50000;
    /** Monthly presets and the custom range, in cents a month. */
    public const MONTH_PRESETS = [300, 500, 1000];
    public const MONTH_MIN = 200;
    public const MONTH_MAX = 10000;

    public const CURRENCY = 'usd';

    /** '1' when settled payments are also written into the Contribute ledger as gifts (the console's toggle). */
    public const LEDGER_OPTION = 'groddle_stripe_ledger_gifts';
    /** Stripe's no-code Customer Portal login link (https://billing.stripe.com/p/login/...), for supporters who gave without signing in. */
    public const PORTAL_LOGIN_OPTION = 'groddle_stripe_portal_login';

    /** Statuses a support counts as live with: paid once, or a monthly one Stripe still charges. */
    public const LIVE = ['paid', 'active', 'past_due', 'trialing'];
    /** A monthly support's statuses that have a subscription to manage. */
    public const MANAGEABLE = ['active', 'past_due', 'unpaid', 'trialing', 'paused', 'incomplete'];

    public function __construct(private Db $db, private Site $site, private Http $http)
    {
    }

    // == The choice (PURE) ==

    /** PURE: dollars as typed ("5", "$7.50", "12.5") to cents, or null when it is not an amount. */
    public static function dollars(mixed $text): ?int
    {
        $s = str_replace(',', '', trim(is_string($text) ? $text : (is_int($text) ? (string) $text : '')));
        $s = ltrim($s, '$');
        if (preg_match('/^(\d{1,6})(?:\.(\d{1,2}))?$/', $s, $m) !== 1) {
            return null;
        }
        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    /**
     * PURE: the choice a form sends, checked: {"kind": "once"|"month", "amount": a preset's cents or "custom",
     * "custom": dollars, "named": "1"}. Returns ['kind', 'cents', 'named'] or the reason in words. A preset must be
     * one of the kind's presets; a custom amount must be in the kind's range; named only counts when signed in.
     *
     * @return array{kind: string, cents: int, named: bool}|string
     */
    public static function choice(array $form, bool $signedIn): array|string
    {
        $kind = $form['kind'] ?? '';
        if ($kind !== 'once' && $kind !== 'month') {
            return 'Choose one time or monthly.';
        }
        [$presets, $min, $max] = $kind === 'once' ? [self::ONCE_PRESETS, self::ONCE_MIN, self::ONCE_MAX] : [self::MONTH_PRESETS, self::MONTH_MIN, self::MONTH_MAX];
        $amount = is_string($form['amount'] ?? null) ? trim($form['amount']) : '';
        $words = $kind === 'once' ? '' : ' a month';
        if ($amount === 'custom') {
            $cents = self::dollars($form['custom'] ?? '');
            if ($cents === null) {
                return 'Type an amount in dollars, like 15 or 7.50.';
            }
            if ($cents < $min || $cents > $max) {
                return 'Choose an amount from ' . Contribute::money($min) . ' to ' . Contribute::money($max) . $words . '.';
            }
        } else {
            $cents = preg_match('/^\d{1,7}$/', $amount) === 1 ? (int) $amount : -1;
            if (!in_array($cents, $presets, true)) {
                return 'Choose an amount.';
            }
        }
        $named = $signedIn && in_array($form['named'] ?? '', ['1', 'on', 'yes', true], true);
        return ['kind' => $kind, 'cents' => $cents, 'named' => $named];
    }

    /** PURE: a support's amount in words: "$5 one time", "$3 a month". */
    public static function words(int $cents, string $kind): string
    {
        return Contribute::money($cents) . ($kind === 'month' ? ' a month' : ' one time');
    }

    /**
     * PURE: the Checkout Session's params for a checked choice: price_data in USD (a monthly one recurring), the
     * success and cancel pages on the site, and the support's id in the metadata of the session and of the payment
     * or subscription it makes (so every webhook finds its row). A signed-in supporter's user id rides as
     * client_reference_id, and their customer is reused when one is known (else their email fills Checkout in).
     *
     * @param array{kind: string, cents: int, named: bool} $choice
     * @return array<string, mixed>
     */
    public static function checkoutParams(array $choice, int $supportId, string $home, int $userId = 0, string $email = '', string $customer = ''): array
    {
        $home = rtrim($home, '/');
        $month = $choice['kind'] === 'month';
        $meta = ['groddle' => '1', 'support_id' => (string) $supportId, 'user_id' => (string) $userId, 'named' => $choice['named'] ? '1' : '0'];
        $price = [
            'currency' => self::CURRENCY,
            'unit_amount' => $choice['cents'],
            'product_data' => ['name' => $month ? 'Monthly support for Groddle Afternoon' : 'Support for Groddle Afternoon'],
        ];
        if ($month) {
            $price['recurring'] = ['interval' => 'month'];
        }
        $p = [
            'mode' => $month ? 'subscription' : 'payment',
            'line_items' => [['price_data' => $price, 'quantity' => 1]],
            'success_url' => $home . DonatePages::THANKS . '?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $home . DonatePages::CANCELLED,
            'metadata' => $meta,
        ];
        if ($month) {
            $p['subscription_data'] = ['metadata' => $meta];
        } else {
            $p['submit_type'] = 'donate';
            $p['payment_intent_data'] = ['metadata' => $meta];
        }
        if ($userId > 0) {
            $p['client_reference_id'] = (string) $userId;
            if ($customer !== '') {
                $p['customer'] = $customer;
            } else {
                if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                    $p['customer_email'] = $email;
                }
                if (!$month) {
                    // A signed-in supporter's one-time gift makes a customer too, so a monthly one later shares it.
                    $p['customer_creation'] = 'always';
                }
            }
        }
        return $p;
    }

    // == Records ==

    private function t(string $name): string
    {
        return $this->db->table($name);
    }

    private static function at(int $now): string
    {
        return gmdate('Y-m-d H:i:s', $now);
    }

    /** A new support, sent to Checkout next: its id. @param array{kind: string, cents: int, named: bool} $choice */
    public function open(array $choice, int $userId, int $now): int
    {
        $this->db->execute('INSERT INTO ' . $this->t(self::TABLE) . ' (kind, cents, currency, status, user_id, named, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
            $choice['kind'], $choice['cents'], self::CURRENCY, 'open', $userId, $choice['named'] ? 1 : 0, self::at($now), self::at($now),
        ]);
        return $this->db->insertId();
    }

    public function byId(int $id): ?array
    {
        return $this->db->row('SELECT * FROM ' . $this->t(self::TABLE) . ' WHERE id = ?', [$id]);
    }

    public function bySession(string $session): ?array
    {
        return $session === '' ? null : $this->db->row('SELECT * FROM ' . $this->t(self::TABLE) . ' WHERE session_id = ?', [$session]);
    }

    public function bySubscription(string $sub): ?array
    {
        return $sub === '' ? null : $this->db->row('SELECT * FROM ' . $this->t(self::TABLE) . ' WHERE subscription_id = ? ORDER BY id LIMIT 1', [$sub]);
    }

    /** The customer a signed-in supporter's last support made, to reuse in Checkout and the portal; '' when none. */
    public function customerFor(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }
        return (string) ($this->db->value('SELECT customer_id FROM ' . $this->t(self::TABLE) . " WHERE user_id = ? AND customer_id IS NOT NULL AND customer_id <> '' ORDER BY id DESC LIMIT 1", [$userId]) ?? '');
    }

    /** A signed-in supporter's own supports that came to something, newest first. @return list<array<string, mixed>> */
    public function mine(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        return $this->db->rows('SELECT id, kind, cents, status, named, cancel_at_end, paid_cents, payments, created_at, subscription_id, customer_id FROM ' . $this->t(self::TABLE)
            . " WHERE user_id = ? AND status NOT IN ('open', 'failed', 'expired') ORDER BY id DESC LIMIT 20", [$userId]);
    }

    /** The monthly support a signed-in supporter can manage in Stripe's portal (the newest), or null. */
    public function manageable(int $userId): ?array
    {
        foreach ($this->mine($userId) as $r) {
            if ($r['kind'] === 'month' && in_array($r['status'], self::MANAGEABLE, true) && (string) $r['customer_id'] !== '') {
                return $r;
            }
        }
        return null;
    }

    /** The names of signed-in supporters who asked to be named and whose support is live, A to Z. @return list<string> */
    public function namedSupporters(): array
    {
        $live = implode(',', array_map(static fn (string $s): string => "'{$s}'", self::LIVE));
        $rows = $this->db->rows('SELECT DISTINCT u.display_name AS name FROM ' . $this->t(self::TABLE) . ' s JOIN ' . $this->t('users') . ' u ON u.ID = s.user_id'
            . " WHERE s.named = 1 AND s.user_id > 0 AND s.status IN ({$live}) ORDER BY u.display_name");
        return array_values(array_filter(array_map(static fn (array $r): string => trim((string) $r['name']), $rows), static fn (string $n): bool => $n !== ''));
    }

    /** The newest supports for the console: no card details (there are none here), the supporter's name only when signed in. @return list<array<string, mixed>> */
    public function recent(int $limit = 50): array
    {
        $rows = $this->db->rows('SELECT s.*, u.display_name AS name FROM ' . $this->t(self::TABLE) . ' s LEFT JOIN ' . $this->t('users') . ' u ON u.ID = s.user_id ORDER BY s.id DESC LIMIT ' . max(1, min(200, $limit)));
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'kind' => (string) $r['kind'],
            'cents' => (int) $r['cents'],
            'status' => (string) $r['status'],
            'cancelAtEnd' => (int) $r['cancel_at_end'] === 1,
            'named' => (int) $r['named'] === 1,
            'signedIn' => (int) $r['user_id'] > 0,
            'name' => (int) $r['user_id'] > 0 ? (string) ($r['name'] ?? '') : '',
            'paidCents' => (int) $r['paid_cents'],
            'payments' => (int) $r['payments'],
            'created' => (string) $r['created_at'],
            'dashboard' => self::dashboardUrl($r),
        ], $rows);
    }

    /** PURE: where a support is in the Stripe dashboard (test mode's own address), or null before it has an id. */
    public static function dashboardUrl(array $r): ?string
    {
        $base = 'https://dashboard.stripe.com/' . ((int) ($r['livemode'] ?? 0) === 1 ? '' : 'test/');
        foreach (['subscription_id' => 'subscriptions/', 'payment_intent' => 'payments/', 'customer_id' => 'customers/'] as $col => $path) {
            $id = (string) ($r[$col] ?? '');
            if ($id !== '' && preg_match('/^[a-z]+_[A-Za-z0-9]+$/', $id) === 1) {
                return $base . $path . $id;
            }
        }
        return null;
    }

    // == Starting Checkout ==

    /**
     * Opens a support and its Checkout Session: ['url' => Stripe's page] or ['error' => words for the supporter].
     * Stripe's own error never reaches a supporter (the console's Test connection shows it).
     *
     * @param array{kind: string, cents: int, named: bool} $choice
     */
    public function startCheckout(StripeApi $api, array $choice, int $userId, string $email, string $home, int $now): array
    {
        $id = $this->open($choice, $userId, $now);
        $made = $api->createCheckout(self::checkoutParams($choice, $id, $home, $userId, $email, $this->customerFor($userId)), 'groddle-support-' . $id);
        $session = $made['ok'] ? $made['data'] : [];
        $url = (string) ($session['url'] ?? '');
        if (!$made['ok'] || !str_starts_with($url, 'https://checkout.stripe.com/') || !is_string($session['id'] ?? null)) {
            $this->db->execute('UPDATE ' . $this->t(self::TABLE) . " SET status = 'failed', updated_at = ? WHERE id = ?", [self::at($now), $id]);
            return ['error' => 'Stripe isn\'t answering right now, so nothing was charged. Try again in a little while.'];
        }
        $this->db->execute('UPDATE ' . $this->t(self::TABLE) . ' SET session_id = ?, customer_id = ?, livemode = ?, updated_at = ? WHERE id = ?', [
            (string) $session['id'], self::idOf($session['customer'] ?? null) ?: null, ($session['livemode'] ?? false) === true ? 1 : 0, self::at($now), $id,
        ]);
        return ['url' => $url, 'id' => $id];
    }

    /** PURE: a Stripe id from a field that may be the id or the expanded object. */
    public static function idOf(mixed $v): string
    {
        if (is_array($v)) {
            $v = $v['id'] ?? '';
        }
        return is_string($v) && preg_match('/^[a-z]+_[A-Za-z0-9]{4,240}$/', $v) === 1 ? $v : '';
    }

    // == Settling ==

    /**
     * A Checkout Session as Stripe tells it (the webhook's checkout.session.completed, or the success page reading it
     * back): its support settles. Only a session this site made counts (its metadata names the support, whose row
     * holds the session's id). Returns what happened: 'paid', 'active', 'processing', 'expired', 'unchanged',
     * 'unknown' (not ours).
     */
    public function settleSession(array $s, int $now): string
    {
        $sessionId = (string) ($s['id'] ?? '');
        $row = $this->bySession($sessionId);
        if ($row === null || ($s['metadata']['support_id'] ?? '') !== (string) $row['id']) {
            return 'unknown';
        }
        $status = (string) ($s['status'] ?? '');
        $paid = in_array($s['payment_status'] ?? '', ['paid', 'no_payment_required'], true);
        if ($status === 'expired') {
            if ($row['status'] === 'open') {
                $this->set((int) $row['id'], ['status' => 'expired'], $now);
                return 'expired';
            }
            return 'unchanged';
        }
        if ($status !== 'complete') {
            return 'unchanged';
        }
        $customer = self::idOf($s['customer'] ?? null);
        $fields = ['customer_id' => $customer !== '' ? $customer : ($row['customer_id'] ?: null)];
        if ($row['kind'] === 'month') {
            $sub = self::idOf($s['subscription'] ?? null);
            $fields['subscription_id'] = $sub !== '' ? $sub : ($row['subscription_id'] ?: null);
            if (!in_array($row['status'], ['open', 'processing'], true)) {
                $this->set((int) $row['id'], $fields, $now);
                $outcome = 'unchanged';
            } else {
                $fields['status'] = $paid ? 'active' : 'processing';
                $outcome = $fields['status'];
                $this->set((int) $row['id'], $fields + ($paid ? ['settled_at' => self::at($now)] : []), $now);
            }
            $invoice = self::idOf($s['invoice'] ?? null);
            if ($paid && $invoice !== '') {
                $this->recordPayment((int) $row['id'], $invoice, (int) ($s['amount_total'] ?? $row['cents']), (string) ($s['currency'] ?? self::CURRENCY), $now);
            }
            return $outcome;
        }
        $pi = self::idOf($s['payment_intent'] ?? null);
        $fields['payment_intent'] = $pi !== '' ? $pi : ($row['payment_intent'] ?: null);
        if (!$paid) {
            if ($row['status'] === 'open') {
                $this->set((int) $row['id'], $fields + ['status' => 'processing'], $now);
                return 'processing';
            }
            return 'unchanged';
        }
        $was = $row['status'];
        $this->set((int) $row['id'], $fields + ['status' => 'paid'] + ($was === 'paid' ? [] : ['settled_at' => self::at($now)]), $now);
        $this->recordPayment((int) $row['id'], $pi !== '' ? $pi : $sessionId, (int) ($s['amount_total'] ?? $row['cents']), (string) ($s['currency'] ?? self::CURRENCY), $now);
        return $was === 'paid' ? 'unchanged' : 'paid';
    }

    /** PURE: the subscription an invoice belongs to, in the API's older shape (invoice.subscription) or newer (invoice.parent.subscription_details.subscription). */
    public static function invoiceSubscription(array $inv): string
    {
        return self::idOf($inv['subscription'] ?? null) ?: self::idOf($inv['parent']['subscription_details']['subscription'] ?? null);
    }

    /** PURE: our support id from an invoice's subscription metadata (either shape), or 0. */
    public static function invoiceSupportId(array $inv): int
    {
        $meta = $inv['parent']['subscription_details']['metadata'] ?? $inv['subscription_details']['metadata'] ?? [];
        $id = is_array($meta) ? ($meta['support_id'] ?? '') : '';
        return is_string($id) && preg_match('/^\d{1,18}$/', $id) === 1 ? (int) $id : 0;
    }

    /** The row a subscription's event belongs to: by its id, else by our support id in its metadata (an event that came before the session's). */
    private function rowForSubscription(string $sub, int $supportId): ?array
    {
        $row = $this->bySubscription($sub);
        if ($row === null && $supportId > 0) {
            $row = $this->byId($supportId);
            if ($row !== null && ($row['kind'] !== 'month' || ((string) ($row['subscription_id'] ?? '') !== '' && $row['subscription_id'] !== $sub))) {
                return null;
            }
        }
        return $row;
    }

    /** invoice.paid: a monthly support's payment came in (the first month or a later one). */
    public function invoicePaid(array $inv, int $now): string
    {
        $sub = self::invoiceSubscription($inv);
        $row = $sub === '' ? null : $this->rowForSubscription($sub, self::invoiceSupportId($inv));
        $invoice = self::idOf($inv['id'] ?? null);
        if ($row === null || $invoice === '') {
            return 'unknown';
        }
        $fields = ['subscription_id' => $sub];
        $customer = self::idOf($inv['customer'] ?? null);
        if ($customer !== '') {
            $fields['customer_id'] = $customer;
        }
        if (in_array($row['status'], ['open', 'processing', 'past_due', 'unpaid', 'incomplete'], true)) {
            $fields['status'] = 'active';
            if ($row['settled_at'] === null) {
                $fields['settled_at'] = self::at($now);
            }
        }
        $this->set((int) $row['id'], $fields, $now);
        $new = $this->recordPayment((int) $row['id'], $invoice, (int) ($inv['amount_paid'] ?? 0), (string) ($inv['currency'] ?? self::CURRENCY), $now);
        return $new ? 'payment' : 'duplicate payment';
    }

    /** customer.subscription.updated / .deleted: a monthly support's status as Stripe has it (deleted is canceled). */
    public function subscriptionChanged(array $sub, bool $deleted, int $now): string
    {
        $id = self::idOf($sub['id'] ?? null);
        $meta = is_array($sub['metadata'] ?? null) ? $sub['metadata'] : [];
        $supportId = is_string($meta['support_id'] ?? null) && preg_match('/^\d{1,18}$/', $meta['support_id']) === 1 ? (int) $meta['support_id'] : 0;
        $row = $id === '' ? null : $this->rowForSubscription($id, $supportId);
        if ($row === null) {
            return 'unknown';
        }
        $status = $deleted ? 'canceled' : (string) ($sub['status'] ?? '');
        if (preg_match('/^[a-z_]{3,20}$/', $status) !== 1) {
            return 'unknown';
        }
        // An open row stays open until Checkout completes; once settled, Stripe's word is the status.
        $fields = ['subscription_id' => $id, 'cancel_at_end' => ($sub['cancel_at_period_end'] ?? false) === true && !$deleted ? 1 : 0];
        if ($row['status'] !== 'open' || $status === 'active') {
            $fields['status'] = $status;
        }
        $customer = self::idOf($sub['customer'] ?? null);
        if ($customer !== '') {
            $fields['customer_id'] = $customer;
        }
        $this->set((int) $row['id'], $fields, $now);
        if ((int) $row['named'] === 1 && ($fields['status'] ?? $row['status']) !== $row['status']) {
            $this->purge();
        }
        return $deleted ? 'canceled' : 'status ' . ($fields['status'] ?? $row['status']);
    }

    /**
     * Records a payment that came in, once per Stripe reference: true when it is new (the support's paid total and
     * count go up, and with the console's toggle on it becomes a ledger gift), false when it was already recorded.
     */
    public function recordPayment(int $supportId, string $ref, int $cents, string $currency, int $now): bool
    {
        if ($ref === '' || $cents < 0) {
            return false;
        }
        $added = $this->db->execute('INSERT IGNORE INTO ' . $this->t(self::PAYMENTS) . ' (support_id, ref, cents, currency, paid_at) VALUES (?, ?, ?, ?, ?)', [$supportId, $ref, $cents, strtolower(substr($currency, 0, 3)), self::at($now)]);
        if ($added !== 1) {
            return false;
        }
        $paymentId = $this->db->insertId();
        $this->db->execute('UPDATE ' . $this->t(self::TABLE) . ' SET paid_cents = paid_cents + ?, payments = payments + 1 WHERE id = ?', [$cents, $supportId]);
        $row = $this->byId($supportId) ?? [];
        $gift = $this->ledgerGift($row, $cents, $now);
        if ($gift > 0) {
            $this->db->execute('UPDATE ' . $this->t(self::PAYMENTS) . ' SET gift_id = ? WHERE id = ?', [$gift, $paymentId]);
        }
        if ($gift > 0 || (int) ($row['named'] ?? 0) === 1) {
            $this->purge();
        }
        return true;
    }

    /** Whether payments become ledger gifts (the console's toggle, off by default). */
    public function ledgerGifts(): bool
    {
        return ($this->site->option(self::LEDGER_OPTION) ?? '') === '1';
    }

    /** PURE: a payment's ledger source: where it came from, and the character only for a named supporter. */
    public static function giftSource(string $kind, bool $named, string $name): string
    {
        $source = $kind === 'month' ? 'Stripe (monthly)' : 'Stripe (one time)';
        $name = trim((string) preg_replace('/[\x00-\x1f@]+/', '', $name));
        return $named && $name !== '' ? mb_substr($source . ', from ' . $name, 0, ContributeLedger::SOURCE_MAX) : $source;
    }

    /** With the toggle on and the ledger imported: the payment as a gift on today's date (the site's), its id; else 0. */
    private function ledgerGift(array $row, int $cents, int $now): int
    {
        if ($row === [] || $cents <= 0 || !$this->ledgerGifts()) {
            return 0;
        }
        $ledger = new ContributeLedger($this->db);
        $book = ContributeLedger::loadSafely($this->db);
        if ($book === null) {
            return 0;
        }
        $zone = Seasons::zone((string) ($this->site->option('timezone_string') ?? ''), $this->site->option('gmt_offset') ?? 0);
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d');
        $name = (int) $row['user_id'] > 0 ? (string) ($this->db->value('SELECT display_name FROM ' . $this->t('users') . ' WHERE ID = ?', [(int) $row['user_id']]) ?? '') : '';
        $g = ContributeLedger::gift(['date' => $today, 'source' => self::giftSource((string) $row['kind'], (int) $row['named'] === 1, $name), 'cents' => $cents], (string) $book['start'], $today);
        return is_array($g) ? $ledger->addGift($g, $now) : 0;
    }

    private function purge(): void
    {
        PageCache::purge((string) ($this->site->option('home') ?? ''), ['contribute' => '/contribute/']);
    }

    /** @param array<string, mixed> $fields columns to set */
    private function set(int $id, array $fields, int $now): void
    {
        $fields['updated_at'] = self::at($now);
        $cols = implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($fields)));
        $this->db->execute('UPDATE ' . $this->t(self::TABLE) . " SET {$cols} WHERE id = ?", [...array_values($fields), $id]);
    }

    // == Webhook events ==

    /** Claims an event id, once: false when it was handled before (a retry or a replay). */
    public function claimEvent(string $id, string $type, int $now): bool
    {
        return $this->db->execute('INSERT IGNORE INTO ' . $this->t(self::EVENTS) . ' (event_id, type, received_at) VALUES (?, ?, ?)', [$id, substr($type, 0, 80), self::at($now)]) === 1;
    }

    /** Lets an event's claim go after handling it failed, so Stripe's retry runs it again. */
    public function releaseEvent(string $id): void
    {
        $this->db->execute('DELETE FROM ' . $this->t(self::EVENTS) . ' WHERE event_id = ?', [$id]);
    }

    /** A verified event (StripeWebhook::verify), handled once: what happened, in a word or two. */
    public function handleEvent(array $event, int $now): string
    {
        if (($event['livemode'] ?? false) === true) {
            return 'ignored live';
        }
        $type = (string) $event['type'];
        $handled = ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed', 'checkout.session.expired', 'invoice.paid', 'customer.subscription.updated', 'customer.subscription.deleted'];
        if (!in_array($type, $handled, true)) {
            return 'ignored';
        }
        if (!$this->claimEvent((string) $event['id'], $type, $now)) {
            return 'duplicate';
        }
        $o = $event['data']['object'];
        $outcome = match ($type) {
            'checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.expired' => $this->settleSession($o, $now),
            'checkout.session.async_payment_failed' => $this->asyncFailed($o, $now),
            'invoice.paid' => $this->invoicePaid($o, $now),
            'customer.subscription.updated' => $this->subscriptionChanged($o, false, $now),
            'customer.subscription.deleted' => $this->subscriptionChanged($o, true, $now),
        };
        $this->db->execute('UPDATE ' . $this->t(self::EVENTS) . ' SET outcome = ? WHERE event_id = ?', [substr($outcome, 0, 20), (string) $event['id']]);
        return $outcome;
    }

    private function asyncFailed(array $s, int $now): string
    {
        $row = $this->bySession((string) ($s['id'] ?? ''));
        if ($row === null || $row['status'] !== 'processing') {
            return $row === null ? 'unknown' : 'unchanged';
        }
        $this->set((int) $row['id'], ['status' => 'failed'], $now);
        return 'failed';
    }
}
