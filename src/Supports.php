<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Closure;
use Minn\Content\Site;
use Minn\Db;
use Minn\Extension\Seams;
use Minn\Http;

/**
 * Supporting Groddle with Stripe (Austin 2026-12-05: "players that want to support Groddle directly ... donate one
 * time and also recurring support"): the records, the amounts and the settling, in the mode the console chose
 * (StripeKeys: test, or live since Austin 2026-12-07: "I want live keys wired in this release").
 *
 * The choice (choice()): one time (ONCE_PRESETS or a custom amount from ONCE_MIN to ONCE_MAX) or monthly
 * (MONTH_PRESETS or custom, MONTH_MIN to MONTH_MAX), in US dollars, checked here and never taken from the browser
 * as a price: the form sends which preset or the dollars typed, and the server builds the Checkout Session's
 * price_data itself (checkoutParams; no Products or Prices to make in Stripe beforehand).
 *
 * Support gives nothing back (Austin 2026-12-06: naming a supporter "would be technically providing something that
 * would require us to collect taxes ... it truly needs to be a support without any benefit"; Anchor Development LLC
 * is a for-profit S corp): no supporter is named anywhere, not on the Contribute page, not on the ledger, with no
 * badge or perk. The chooser has no naming box, a form that still sends "named" is ignored, and every new support
 * is stored with named 0. The column stays (no schema change); rows from before 2026-12-06 may hold 1, which
 * nothing reads.
 *
 * The tables (minn.json, additive): groddle_supports, one row a Checkout (its Stripe ids: the session, the
 * payment_intent or subscription, the customer; the amount, the interval, the status, the Minn user when signed in;
 * named, always 0 now and read by nothing), groddle_support_payments, one row a payment that came in (keyed by
 * its Stripe reference: the payment_intent of a one-time support, the invoice of each month, so the same payment is never counted twice,
 * whether the webhook or the success page saw it first), and groddle_stripe_events, the webhook events handled.
 * No card details ever: Checkout keeps them on Stripe's page.
 *
 * Statuses: open (sent to Checkout), failed (Checkout could not start), paid (one time, settled), processing
 * (Checkout done, the payment not yet), active / past_due / unpaid / canceled / incomplete... (a monthly support:
 * Stripe's subscription status), expired (Checkout left unfinished).
 *
 * Every payment that comes in is also a gift on the Contribute ledger (Austin 2026-12-06: "Any support that comes
 * in via Stripe should automatically add to the open ledger"; the console's old toggle is gone, its option row
 * ignored): "Stripe (one time)" or "Stripe (monthly)", never a supporter's name (giftSource), dated the day it
 * came in. One gift per payment row (so per Stripe reference): the row's gift_id is claimed in one
 * UPDATE ... AND gift_id = 0, and a gift that loses the claim is taken back. Before the console's one-time import
 * (ContributeLedger) there is no ledger in the database to add to: the payment keeps gift_id 0, owed, and the
 * import adds every owed one (giftsOwed). Refunds are not followed yet (charge.refunded is ignored): a refunded
 * payment's gift stays until an administrator edits or deletes it in the console. A payment that changes the
 * page purges it from the host's page cache (PageCache).
 *
 * The switch (Austin 2026-12-06; ENABLED_OPTION, off by default, the console's Stripe panel): the chooser and the
 * Contribute page's Support appear only when the keys are ready AND the switch is on (offered()). The webhook and
 * Manage support never ask the switch: a support already open still settles, and a supporter can still manage it.
 *
 * Our own two emails (Austin 2026-12-06; PlayerMail::supportThanks and ::supportStopped, through the mailer handed
 * in): thanks once a support settles (paid once, or a monthly one Stripe charges), and a goodbye when a monthly one
 * that was paid ends (customer.subscription.deleted). Each goes once per support: its column (thanks_mailed_at,
 * stop_mailed_at) is claimed in one UPDATE before sending, so the webhook, its retries and replays, and the thanks
 * page can't send it twice; a send that fails is logged (failureLine) and lets the claim go for the next event.
 * Groddle sends them itself (SiteMail, mailer()): the thanks page runs without the WordPress layer and sends on the
 * site's own transport, so no webhook is needed for the thanks to go out. They go to the address the
 * supporter gave Stripe (Checkout's customer_details, an invoice's customer_email; kept in the row's email column),
 * else the signed-in account's own address, and are never logged. Stripe still sends the official receipts.
 *
 * Test and live (Austin 2026-12-07): every support and every payment row keeps its mode (livemode, 1 for live; the
 * payments' column is new and additive, so a rollback still runs). A support's events must be of its own mode (an
 * event of the other mode is 'unknown' to it). A payment reaches the Contribute ledger, and its support gets our
 * emails, when it is live, or when it is a test payment while the site is in test mode (counts()): in live mode a
 * test payment still settles its own support (a test support left open before the switch) but never reaches the
 * ledger and sends no email, and the import's owed gifts skip it too.
 *
 * TODO: a daily catch-up check that asks Stripe about supports still open or processing and settles them (and sends
 * their emails) when a webhook never came; it needs Minn's scheduled-job seam, being built in another lane.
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

    /** Stripe's no-code Customer Portal login link (https://billing.stripe.com/p/login/...), for supporters who gave without signing in. */
    public const PORTAL_LOGIN_OPTION = 'groddle_stripe_portal_login';

    /** '1' when the site offers support through Stripe (the chooser, Support); off by default (the console's switch). */
    public const ENABLED_OPTION = 'groddle_stripe_enabled';

    /** Statuses a support counts as live with: paid once, or a monthly one Stripe still charges. */
    public const LIVE = ['paid', 'active', 'past_due', 'trialing'];
    /** A monthly support's statuses that have a subscription to manage. */
    public const MANAGEABLE = ['active', 'past_due', 'unpaid', 'trialing', 'paused', 'incomplete'];

    /** @param ?Closure(string, string, string, list<string>): bool $mail sends an email (to, subject, HTML, headers); null sends none */
    public function __construct(private Db $db, private Site $site, private Http $http, private ?Closure $mail = null)
    {
    }

    /**
     * The site's mailer for the supporters' emails (SiteMail): wp_mail where the WordPress layer is loaded (the
     * webhook), else the engine's own transport (the thanks page, a public route that runs without the layer).
     * A send that fails throws with the reason, which mailOnce logs.
     */
    public static function mailer(Seams $minn): Closure
    {
        return static fn (string $to, string $subject, string $html, array $headers): bool => SiteMail::send($minn, $to, $subject, $html, $headers);
    }

    /**
     * Whether a payment of this mode reaches the Contribute ledger and gets our emails: a live payment always (real
     * money came in); a test payment only while the site is in test mode (Austin 2026-12-07).
     */
    public function counts(bool $live): bool
    {
        return $live || StripeKeys::activeMode($this->site) === 'test';
    }

    /**
     * The monthly support right now: how many people give every month here, and what they give together (each one's
     * amount a month), never who. A support set to stop still counts until it does. The page's own count, so no payment
     * row is asked. @return array{people: int, cents: int}
     */
    public function monthly(): array
    {
        $live = array_values(array_diff(self::LIVE, ['paid']));
        $rows = $this->db->rows('SELECT id, customer_id, cents FROM ' . $this->t(self::TABLE) . " WHERE kind = 'month' AND payments > 0 AND status IN (" . implode(',', array_fill(0, count($live), '?')) . ')' . ($this->counts(false) ? '' : ' AND livemode = 1'), $live);
        $who = array_unique(array_map(static fn (array $r): string => (string) ($r['customer_id'] ?? '') !== '' ? (string) $r['customer_id'] : "#{$r['id']}", $rows));
        return ['people' => count($who), 'cents' => array_sum(array_map(static fn (array $r): int => (int) $r['cents'], $rows))];
    }

    /** Monthly supporters somewhere else (GitHub Sponsors), as typed in the console: that site tells no other site. */
    public const ELSEWHERE_OPTION = 'groddle_support_elsewhere';

    /** @return array{people: int, cents: int} */
    public static function elsewhere(Site $site): array
    {
        $d = json_decode((string) ($site->option(self::ELSEWHERE_OPTION) ?? ''), true);
        return ['people' => max(0, (int) ($d['people'] ?? 0)), 'cents' => max(0, (int) ($d['cents'] ?? 0))];
    }

    /** PURE: an object's mode as Stripe gives it (its livemode), else the row's. */
    public static function liveOf(array $o, array $row): bool
    {
        return is_bool($o['livemode'] ?? null) ? $o['livemode'] : (int) ($row['livemode'] ?? 0) === 1;
    }

    /** PURE: whether a Stripe object can belong to a support row: same mode, or the object doesn't say. */
    public static function sameMode(array $o, array $row): bool
    {
        return !is_bool($o['livemode'] ?? null) || $o['livemode'] === ((int) ($row['livemode'] ?? 0) === 1);
    }

    /** Whether the console's switch is on (whatever the keys). */
    public static function switchedOn(Site $site): bool
    {
        return ($site->option(self::ENABLED_OPTION) ?? '') === '1';
    }

    /** Whether the site offers support: the keys are ready and the switch is on. */
    public static function offered(Site $site, ?string $material = null): bool
    {
        return self::switchedOn($site) && StripeKeys::fromSite($site, $material)->ready();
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
     * "custom": dollars}. Returns ['kind', 'cents'] or the reason in words. A preset must be one of the kind's
     * presets; a custom amount must be in the kind's range. Any other field (an old form's "named") is ignored, not
     * refused: support names no one (Austin 2026-12-06).
     *
     * @return array{kind: string, cents: int}|string
     */
    public static function choice(array $form): array|string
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
        return ['kind' => $kind, 'cents' => $cents];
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
     * @param array{kind: string, cents: int} $choice
     * @return array<string, mixed>
     */
    public static function checkoutParams(array $choice, int $supportId, string $home, int $userId = 0, string $email = '', string $customer = ''): array
    {
        $home = rtrim($home, '/');
        $month = $choice['kind'] === 'month';
        $meta = ['groddle' => '1', 'support_id' => (string) $supportId, 'user_id' => (string) $userId];
        $price = [
            'currency' => self::CURRENCY,
            'unit_amount' => $choice['cents'],
            'product_data' => ['name' => $month ? 'Support Groddle Afternoon (monthly)' : 'Support Groddle Afternoon (one time)'],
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
            // 'pay', never 'donate' (Austin 2026-12-06: support for a for-profit S corp's free game, not a donation).
            $p['submit_type'] = 'pay';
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
                    // A signed-in supporter's one-time payment makes a customer too, so a monthly one later shares it.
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

    /** A new support, sent to Checkout next: its id. @param array{kind: string, cents: int} $choice */
    public function open(array $choice, int $userId, int $now): int
    {
        $this->db->execute('INSERT INTO ' . $this->t(self::TABLE) . ' (kind, cents, currency, status, user_id, named, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 0, ?, ?)', [
            $choice['kind'], $choice['cents'], self::CURRENCY, 'open', $userId, self::at($now), self::at($now),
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
        return $this->db->rows('SELECT id, kind, cents, status, cancel_at_end, paid_cents, payments, created_at, subscription_id, customer_id, livemode FROM ' . $this->t(self::TABLE)
            . " WHERE user_id = ? AND status NOT IN ('open', 'failed', 'expired') ORDER BY id DESC LIMIT 20", [$userId]);
    }

    /**
     * A signed-in supporter's own payments (every support of theirs), newest first, for Your support: the row's id
     * (the Receipt link's), its support, its Stripe reference (kept on the server), the amount and when it came in.
     *
     * @return list<array<string, mixed>>
     */
    public function minePayments(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        return $this->db->rows('SELECT p.id, p.support_id, p.ref, p.cents, p.paid_at, p.livemode FROM ' . $this->t(self::PAYMENTS) . ' p JOIN ' . $this->t(self::TABLE) . ' s ON s.id = p.support_id'
            . ' WHERE s.user_id = ? ORDER BY p.paid_at DESC, p.id DESC LIMIT 1000', [$userId]);
    }

    /** One payment when it is the signed-in supporter's own, else null (another person's payment and a missing one alike). */
    public function paymentOf(int $paymentId, int $userId): ?array
    {
        if ($paymentId <= 0 || $userId <= 0) {
            return null;
        }
        return $this->db->row('SELECT p.id, p.support_id, p.ref, p.cents, p.paid_at, p.livemode FROM ' . $this->t(self::PAYMENTS) . ' p JOIN ' . $this->t(self::TABLE) . ' s ON s.id = p.support_id'
            . ' WHERE p.id = ? AND s.user_id = ?', [$paymentId, $userId]);
    }

    /**
     * PURE: where a payment's receipt is asked for, from its Stripe reference: ['invoice', id] for a month's invoice,
     * ['payment_intent', id] for a one-time payment, null for anything else (a session id kept when Stripe gave no
     * payment_intent has no receipt call).
     *
     * @return array{0: 'invoice'|'payment_intent', 1: string}|null
     */
    public static function receiptRef(string $ref): ?array
    {
        return match (true) {
            preg_match('/^in_[A-Za-z0-9]{6,240}$/', $ref) === 1 => ['invoice', $ref],
            preg_match('/^pi_[A-Za-z0-9]{6,240}$/', $ref) === 1 => ['payment_intent', $ref],
            default => null,
        };
    }

    /**
     * PURE: the receipt address in what Stripe answered, read on click and never stored (it is a bearer link): an
     * invoice's hosted_invoice_url, a payment_intent's latest_charge.receipt_url (expanded; the older charges.data
     * shape too). Only an https address on a stripe.com host, else ''.
     */
    public static function receiptUrl(array $data): string
    {
        $url = match ($data['object'] ?? '') {
            'invoice' => $data['hosted_invoice_url'] ?? '',
            'payment_intent' => is_array($data['latest_charge'] ?? null) ? ($data['latest_charge']['receipt_url'] ?? '') : ($data['charges']['data'][0]['receipt_url'] ?? ''),
            default => '',
        };
        if (!is_string($url) || !str_starts_with($url, 'https://')) {
            return '';
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return str_ends_with($host, '.stripe.com') && preg_match('/^[a-z0-9.-]+$/', $host) === 1 ? $url : '';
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
            'signedIn' => (int) $r['user_id'] > 0,
            'name' => (int) $r['user_id'] > 0 ? (string) ($r['name'] ?? '') : '',
            'paidCents' => (int) $r['paid_cents'],
            'payments' => (int) $r['payments'],
            'created' => (string) $r['created_at'],
            'live' => (int) ($r['livemode'] ?? 0) === 1,
            'dashboard' => self::dashboardUrl($r),
        ], $rows);
    }

    /** PURE: where a support is in the Stripe dashboard (test mode's own /test/ address for a test row), or null before it has an id. */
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
     * @param array{kind: string, cents: int} $choice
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
        if ($row === null || ($s['metadata']['support_id'] ?? '') !== (string) $row['id'] || !self::sameMode($s, $row)) {
            return 'unknown';
        }
        $live = self::liveOf($s, $row);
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
        $email = self::emailOf($s['customer_details']['email'] ?? null) ?: self::emailOf($s['customer_email'] ?? null);
        if ($email !== '') {
            $fields['email'] = $email;
        }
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
                $this->recordPayment((int) $row['id'], $invoice, (int) ($s['amount_total'] ?? $row['cents']), (string) ($s['currency'] ?? self::CURRENCY), $now, $live);
            }
            $this->thankOnce((int) $row['id'], $now);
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
        $this->recordPayment((int) $row['id'], $pi !== '' ? $pi : $sessionId, (int) ($s['amount_total'] ?? $row['cents']), (string) ($s['currency'] ?? self::CURRENCY), $now, $live);
        $this->thankOnce((int) $row['id'], $now);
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
        if ($row === null || $invoice === '' || !self::sameMode($inv, $row)) {
            return 'unknown';
        }
        $fields = ['subscription_id' => $sub];
        $customer = self::idOf($inv['customer'] ?? null);
        if ($customer !== '') {
            $fields['customer_id'] = $customer;
        }
        $email = self::emailOf($inv['customer_email'] ?? null);
        if ($email !== '' && (string) ($row['email'] ?? '') === '') {
            $fields['email'] = $email;
        }
        if (in_array($row['status'], ['open', 'processing', 'past_due', 'unpaid', 'incomplete'], true)) {
            $fields['status'] = 'active';
            if ($row['settled_at'] === null) {
                $fields['settled_at'] = self::at($now);
            }
        }
        $this->set((int) $row['id'], $fields, $now);
        $new = $this->recordPayment((int) $row['id'], $invoice, (int) ($inv['amount_paid'] ?? 0), (string) ($inv['currency'] ?? self::CURRENCY), $now, self::liveOf($inv, $row));
        $this->thankOnce((int) $row['id'], $now);
        return $new ? 'payment' : 'duplicate payment';
    }

    /** customer.subscription.updated / .deleted: a monthly support's status as Stripe has it (deleted is canceled). */
    public function subscriptionChanged(array $sub, bool $deleted, int $now): string
    {
        $id = self::idOf($sub['id'] ?? null);
        $meta = is_array($sub['metadata'] ?? null) ? $sub['metadata'] : [];
        $supportId = is_string($meta['support_id'] ?? null) && preg_match('/^\d{1,18}$/', $meta['support_id']) === 1 ? (int) $meta['support_id'] : 0;
        $row = $id === '' ? null : $this->rowForSubscription($id, $supportId);
        if ($row === null || !self::sameMode($sub, $row)) {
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
        // The Contribute page counts the monthly supporters.
        if (($fields['status'] ?? $row['status']) !== $row['status']) {
            $this->purge();
        }
        // Only a monthly support that was paid at least once is told it stopped (not a Checkout left unpaid).
        if ($deleted && $row['settled_at'] !== null) {
            $this->stoppedOnce((int) $row['id'], $now);
        }
        return $deleted ? 'canceled' : 'status ' . ($fields['status'] ?? $row['status']);
    }

    /**
     * Records a payment that came in, once per Stripe reference: true when it is new (the support's paid total and
     * count go up, and it becomes a ledger gift, or is owed one until the ledger is imported, when it counts()),
     * false when it was already recorded. $live is the payment's mode (null: its support row's).
     */
    public function recordPayment(int $supportId, string $ref, int $cents, string $currency, int $now, ?bool $live = null): bool
    {
        if ($ref === '' || $cents < 0) {
            return false;
        }
        $live ??= (int) ($this->byId($supportId)['livemode'] ?? 0) === 1;
        $added = $this->db->execute('INSERT IGNORE INTO ' . $this->t(self::PAYMENTS) . ' (support_id, ref, cents, currency, paid_at, livemode) VALUES (?, ?, ?, ?, ?, ?)', [$supportId, $ref, $cents, strtolower(substr($currency, 0, 3)), self::at($now), $live ? 1 : 0]);
        if ($added !== 1) {
            return false;
        }
        $paymentId = $this->db->insertId();
        $this->db->execute('UPDATE ' . $this->t(self::TABLE) . ' SET paid_cents = paid_cents + ?, payments = payments + 1 WHERE id = ?', [$cents, $supportId]);
        $row = $this->byId($supportId) ?? [];
        $gift = $this->counts($live) ? $this->giftFor($paymentId, $row, $cents, $now, $now) : 0;
        if ($gift > 0) {
            $this->purge();
        }
        return true;
    }

    /**
     * Every payment still owed its ledger gift (gift_id 0: it came in before the ledger was imported), as a gift
     * dated the day it came in, oldest first: how many were added. Nothing before the import, and in live mode no
     * test payment (counts()). The console's import calls it straight after seeding the ledger.
     */
    public function giftsOwed(int $now): int
    {
        if (ContributeLedger::loadSafely($this->db) === null) {
            return 0;
        }
        $added = 0;
        $liveOnly = !$this->counts(false);
        foreach ($this->db->rows('SELECT id, support_id, cents, paid_at FROM ' . $this->t(self::PAYMENTS) . ' WHERE gift_id = 0 AND cents > 0' . ($liveOnly ? ' AND livemode = 1' : '') . ' ORDER BY id') as $p) {
            $paidAt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) $p['paid_at'], new \DateTimeZone('UTC'));
            if ($this->giftFor((int) $p['id'], $this->byId((int) $p['support_id']) ?? [], (int) $p['cents'], $paidAt === false ? $now : $paidAt->getTimestamp(), $now) > 0) {
                $added++;
            }
        }
        return $added;
    }

    /**
     * A payment row's ledger gift, once: added, then the row's gift_id claimed in one UPDATE (a gift that loses the
     * claim to another request is taken back). Its id, or 0 (no ledger yet, nothing to add, or already given).
     */
    private function giftFor(int $paymentId, array $row, int $cents, int $paidAt, int $now): int
    {
        $gift = $this->ledgerGift($row, $cents, $paidAt, $now);
        if ($gift <= 0) {
            return 0;
        }
        if ($this->db->execute('UPDATE ' . $this->t(self::PAYMENTS) . ' SET gift_id = ? WHERE id = ? AND gift_id = 0', [$gift, $paymentId]) !== 1) {
            (new ContributeLedger($this->db))->deleteGift($gift);
            return 0;
        }
        return $gift;
    }

    /** PURE: a payment's ledger source: where it came from and nothing else, never the supporter (Austin 2026-12-06: support names no one). */
    public static function giftSource(string $kind): string
    {
        return $kind === 'month' ? 'Stripe (monthly)' : 'Stripe (one time)';
    }

    /** With the ledger imported: the payment as a gift on the day it came in (the site's), its id; else 0. */
    private function ledgerGift(array $row, int $cents, int $paidAt, int $now): int
    {
        if ($row === [] || $cents <= 0) {
            return 0;
        }
        $ledger = new ContributeLedger($this->db);
        $book = ContributeLedger::loadSafely($this->db);
        if ($book === null) {
            return 0;
        }
        $zone = Seasons::zone((string) ($this->site->option('timezone_string') ?? ''), $this->site->option('gmt_offset') ?? 0);
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d');
        $on = min($today, (new \DateTimeImmutable('@' . $paidAt))->setTimezone($zone)->format('Y-m-d'));
        $g = ContributeLedger::gift(['date' => $on, 'source' => self::giftSource((string) $row['kind']), 'cents' => $cents], (string) $book['start'], $today);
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

    // == The supporters' emails ==

    /** PURE: an email address as Stripe sends one, or '' when it is none. */
    public static function emailOf(mixed $v): string
    {
        $v = is_string($v) ? trim($v) : '';
        return $v !== '' && strlen($v) <= 190 && filter_var($v, FILTER_VALIDATE_EMAIL) !== false ? $v : '';
    }

    /** The thanks email, once, when the support is live (paid once, or a monthly one Stripe charges) and its mode counts(). */
    private function thankOnce(int $id, int $now): void
    {
        $row = $this->byId($id);
        if ($row === null || !in_array($row['status'], self::LIVE, true) || !$this->counts((int) $row['livemode'] === 1)) {
            return;
        }
        $this->mailOnce($row, 'thanks_mailed_at', $now, function (array $row, string $home, string $from, string $name): array {
            $manage = '';
            if ($row['kind'] === 'month') {
                $manage = (int) $row['user_id'] > 0 ? $home . DonatePages::BASE . '#yours' : DonatePages::portalLogin((string) ($this->site->option(self::PORTAL_LOGIN_OPTION) ?? ''));
            }
            return PlayerMail::supportThanks($home, $from, $name, (string) $row['kind'], (int) $row['cents'], $manage, (int) $row['user_id'] > 0);
        });
    }

    /**
     * The thanks email for a support already live whose thanks was never sent (the thanks page reloaded after a send
     * that failed, or a support the webhook settled while mail was down): once, as ever.
     */
    public function thankIfOwed(int $id, int $now): void
    {
        $this->thankOnce($id, $now);
    }

    /** The email that a monthly support stopped, once (when its mode counts()). */
    private function stoppedOnce(int $id, int $now): void
    {
        $row = $this->byId($id);
        if ($row === null || $row['kind'] !== 'month' || !$this->counts((int) $row['livemode'] === 1)) {
            return;
        }
        $this->mailOnce($row, 'stop_mailed_at', $now, function (array $row, string $home, string $from, string $name): array {
            $again = $home . (self::offered($this->site) ? DonatePages::BASE : '/contribute/');
            return PlayerMail::supportStopped($home, $from, $name, (int) $row['cents'], $again);
        });
    }

    /**
     * Claims a support's email column, then sends: the claim is one UPDATE (whoever sets it sends), so two events
     * or a replay never send twice. With no mailer, no address, or a send that fails, the claim is let go for the
     * next event (a later webhook event, or the thanks page loaded again). A send that fails is written to the
     * site's error log with the support's id and the reason (failureLine), never the address or the email.
     *
     * @param Closure(array, string, string, string): array{0: string, 1: string, 2: list<string>} $compose
     */
    private function mailOnce(array $row, string $column, int $now, Closure $compose): void
    {
        $to = $this->recipient($row);
        if ($this->mail === null || $to === '') {
            return;
        }
        $table = $this->t(self::TABLE);
        if ($this->db->execute("UPDATE {$table} SET {$column} = ? WHERE id = ? AND {$column} IS NULL", [self::at($now), (int) $row['id']]) !== 1) {
            return;
        }
        $home = rtrim((string) ($this->site->option('home') ?? ''), '/');
        $from = (string) ($this->site->option('groddle_mail_from') ?? '');
        $why = '';
        try {
            [$subject, $html, $headers] = $compose($row, $home, $from, $this->supporterName($row));
            $why = ($this->mail)($to, $subject, $html, $headers) === true ? '' : 'the mailer did not take it';
        } catch (\Throwable $e) {
            $why = $e->getMessage() !== '' ? $e->getMessage() : (new \ReflectionClass($e))->getShortName();
        }
        if ($why !== '') {
            $this->db->execute("UPDATE {$table} SET {$column} = NULL WHERE id = ?", [(int) $row['id']]);
            error_log(self::failureLine($column === 'stop_mailed_at' ? 'stopped' : 'thanks', (int) $row['id'], $why, $to));
        }
    }

    /**
     * PURE: the error log's line for an email that failed: "Groddle Afternoon: support thanks email failed for
     * support #N: <reason>". Any address in the reason is blanked (the supporter's above all), and it is cut to
     * one short line.
     */
    public static function failureLine(string $which, int $id, string $why, string $to = ''): string
    {
        $why = $to !== '' ? str_ireplace($to, '[address]', $why) : $why;
        $why = (string) preg_replace('/[^\s<>"\'(),;:]+@[^\s<>"\'(),;:]+/', '[address]', $why);
        $why = trim((string) preg_replace('/\s+/', ' ', $why));
        $why = mb_strlen($why) > 200 ? mb_substr($why, 0, 200) . '...' : $why;
        return "Groddle Afternoon: support {$which} email failed for support #{$id}: {$why}";
    }

    /** Where a supporter's email goes: the address they gave Stripe, else their account's (the login's), else ''. */
    private function recipient(array $row): string
    {
        $given = self::emailOf($row['email'] ?? null);
        if ($given !== '' || (int) $row['user_id'] <= 0) {
            return $given;
        }
        $login = (new Logins($this->db))->loginOf((int) $row['user_id']);
        return self::emailOf($this->db->value('SELECT user_email FROM ' . $this->t('users') . ' WHERE ID = ?', [$login]));
    }

    /** The character a signed-in supporter gave as (else the display name), never the username; '' for a visitor. */
    private function supporterName(array $row): string
    {
        $id = (int) $row['user_id'];
        if ($id <= 0) {
            return '';
        }
        $name = (string) ($this->db->value('SELECT name FROM ' . $this->t(Characters::TABLE) . ' WHERE user_id = ?', [$id]) ?? '');
        return $name !== '' ? $name : (string) ($this->db->value('SELECT display_name FROM ' . $this->t('users') . ' WHERE ID = ?', [$id]) ?? '');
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

    /** A verified event (StripeWebhook::verify), test or live, handled once: what happened, in a word or two. */
    public function handleEvent(array $event, int $now): string
    {
        $type = (string) $event['type'];
        $handled = ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed', 'checkout.session.expired', 'invoice.paid', 'customer.subscription.updated', 'customer.subscription.deleted'];
        if (!in_array($type, $handled, true)) {
            return 'ignored';
        }
        if (!$this->claimEvent((string) $event['id'], $type, $now)) {
            return 'duplicate';
        }
        $o = $event['data']['object'];
        // The event's mode is the one its signing secret proved (StripeWebhook): the object is held to it.
        $o['livemode'] = ($event['livemode'] ?? false) === true;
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
