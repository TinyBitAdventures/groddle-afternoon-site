<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Nonce;
use Minn\Extension\Seams;
use Minn\Html;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Http\RouteMiss;
use Minn\Http\Throttle;

/**
 * Supporting Groddle with Stripe Checkout (Austin 2026-12-05), the pages: drawn whole on the server in the site's
 * look (the header menu, restoration.css's tokens for both themes, donate/donate.css), working without JavaScript
 * (donate/donate.js only ticks "Other" when an amount is typed). Checkout runs in the mode the console chose
 * (StripeKeys: test or live, Austin 2026-12-07); the chooser says "Test mode" and gives the test card only in test
 * mode. A support's own Stripe objects are read with the keys of that support's mode (the thanks page's read-back,
 * Manage support, Receipt), since Stripe keeps test and live apart.
 *
 *   /contribute/support/              the chooser: one time ($5, $10, $25 or other) or monthly ($3, $5, $10 a
 *                                     month or other), a signed-in player's own supports and Manage support,
 *                                     GitHub Sponsors as another way. No naming box: support gives nothing back,
 *                                     no public name, badge or perk (Austin 2026-12-06; Supports).
 *                                     Only while the site offers support: keys ready AND the console's switch on
 *                                     (Supports::offered). Otherwise the site's 404, except for a signed-in
 *                                     supporter with a monthly support to manage, who sees Your support alone
 *   POST /contribute/support/checkout/  a choice: checked (Supports::choice), a support opened and its Checkout
 *                                     Session made, then 303 to Stripe's page (no card field is ever on ours)
 *   /contribute/support/thanks/?session_id=   back from Checkout: the session read back from Stripe (so the
 *                                     support settles even without webhooks), and thanks. Settling sends the
 *                                     thanks email from here (no WordPress layer: SiteMail's own transport); a
 *                                     live support whose thanks never went out is sent it on a reload, once
 *   /contribute/support/cancelled/    Checkout closed before paying: nothing was charged
 *   POST /contribute/support/manage/  a signed-in supporter's monthly support: 303 to a Stripe Customer Portal
 *                                     session (change the amount's card, cancel, invoices). Needs the keys, never
 *                                     the switch: existing supporters can always manage what they have
 *   /contribute/support/receipt/{id}/  one of a signed-in supporter's own payments (Austin 2026-12-06): Stripe is
 *                                     asked for its receipt there and then (an invoice's hosted page, a one-time
 *                                     payment's charge receipt) and the answer is a 303 to it. Receipt addresses
 *                                     are bearer links, so none is stored or put on our page. Another person's
 *                                     payment, a missing one, or no one signed in: the site's 404, before Stripe
 *                                     is asked. Needs the keys, never the switch; throttled per player
 *                                     (RECEIPT_LIMIT a RECEIPT_WINDOW)
 *
 * Checkout, thanks and cancelled are the site's 404 too while support isn't offered (the webhook still settles).
 * Your support lists each support's payments under it (newest first, PAYMENTS_SHOWN at most, then how many
 * earlier), each with a Receipt link; switched off, a signed-in supporter with payments still sees that section.
 *
 * Every POST is checked: a signed-in player's form carries the page's REST nonce (Nonce, as the Community forms);
 * a visitor's must come from this site (its Origin, else its Referer, names this host), since there is no session to
 * bind a token to and the host's page cache shares one copy of the page among visitors. Starting Checkout is
 * throttled per player or address (CHECKOUT_LIMIT a CHECKOUT_WINDOW). Amounts are never taken from the browser as
 * a price. Every answer is Cache-Control private, no-store.
 */
final readonly class DonatePages
{
    public const BASE = '/contribute/support/';
    public const CHECKOUT = '/contribute/support/checkout/';
    public const THANKS = '/contribute/support/thanks/';
    public const CANCELLED = '/contribute/support/cancelled/';
    public const MANAGE = '/contribute/support/manage/';
    public const RECEIPT = '/contribute/support/receipt/';

    public const CSS = '/wp-content/themes/groddle/donate/donate.css';
    public const JS = '/wp-content/themes/groddle/donate/donate.js';

    public const CHECKOUT_LIMIT = 8;
    public const CHECKOUT_WINDOW = 600;
    public const RECEIPT_LIMIT = 30;
    public const RECEIPT_WINDOW = 600;

    /** Payments listed under one support in Your support; older ones are counted ("and 3 earlier payments"). */
    public const PAYMENTS_SHOWN = 12;

    public const COPY = [
        'title' => 'Support Groddle Afternoon',
        'lead' => 'Groddle Afternoon is free to play, with no ads. Support helps pay for the servers, backups and tools that keep it running, and every payment shows in the open ledger on the Contribute page.',
        'test' => 'Test mode: payments go to Stripe\'s test system and no real money moves. Pay with the test card 4242 4242 4242 4242, any future date and any three digits.',
        'once' => 'One time',
        'onceLead' => 'A single payment.',
        'month' => 'Monthly',
        'monthLead' => 'A little every month. Change or cancel it any time.',
        'stripe' => 'Stripe handles the payment on its own page, so your card details never reach this site. Stripe emails you a receipt.',
        'go' => 'Continue to Stripe',
        'yours' => 'Your support',
        'yoursNone' => 'Nothing yet on this account.',
        'yoursOut' => 'Supported while signed in? Sign in to see your support here and manage it.',
        'portalLogin' => 'Supported without signing in? Manage a monthly support on Stripe\'s page: it emails you a link to sign in with.',
        'noPortal' => 'Supported without signing in? Each receipt Stripe emails you has a link to your payment. To change or stop a monthly support, reply to the receipt or write to us from the game\'s bug button, and we will sort it out.',
        'manage' => 'Manage support',
        'manageLead' => 'Change your card, see your receipts or cancel, on Stripe\'s page.',
        'sponsors' => 'Prefer GitHub? You can also support the game through GitHub Sponsors.',
        'expired' => 'That page was open a long time. Choose again and it will go through.',
        'origin' => 'That form did not come from this page. Choose again here.',
        'slow' => 'That is a lot of tries in a short time. Wait a few minutes and try again.',
        'nothingToManage' => 'There is no monthly support on this account to manage.',
        'unavailable' => 'Stripe isn\'t answering right now. Try again in a little while.',
        'closed' => 'The site isn\'t taking new support right now. You can still manage the monthly support you have.',
        'closedPast' => 'The site isn\'t taking new support right now. Your past support and its receipts are below.',
        'receipt' => 'Receipt',
        'receipts' => 'Each Receipt opens Stripe\'s page for that payment, which has the official receipt.',
        'earlier' => 'and %d earlier payments',
        'earlierOne' => 'and 1 earlier payment',
        'receiptDown' => 'Stripe isn\'t answering right now, so the receipt can\'t be shown. Try again in a little while.',
        'receiptKeys' => 'Receipts can\'t be shown right now. Stripe\'s emails to you have them too.',
        'thanksTitle' => 'Thank you',
        'thanksPaid' => 'Your support of %s came through. Stripe emails you a receipt.',
        'thanksActive' => 'Your monthly support of %s is set up. Stripe emails you a receipt each month.',
        'thanksProcessing' => 'Stripe is still confirming your payment of %s. This page shows it once it has gone through, and Stripe emails you a receipt.',
        'thanksUnknown' => 'Thank you for supporting Groddle Afternoon. If your payment went through, Stripe emails you a receipt.',
        'thanksManage' => 'You can change or cancel it any time from Your support.',
        'cancelledTitle' => 'Nothing was charged',
        'cancelledLead' => 'Checkout was closed before paying, so no money moved. You can choose again whenever you like.',
        'terms' => 'Support is voluntary and isn\'t tax-deductible. It doesn\'t buy anything in the game.',
        'company' => 'Groddle Afternoon is a project of Anchor Development LLC.',
        'back' => 'Back to the Contribute page',
        'again' => 'Choose again',
    ];

    public function __construct(private Seams $minn, private StaticRoot $root)
    {
    }

    // == Pages ==

    #[Route(Method::Get, '/contribute/support', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        return Response::redirect(self::BASE, 301);
    }

    #[Route(Method::Get, self::BASE, policy: new Policy(Access::Public))]
    public function chooser(Request $request): Response
    {
        if (!$this->offered()) {
            // Switched off: only a signed-in supporter with a monthly support to manage, or payments to see, still
            // sees the page (Your support).
            $userId = $this->minn->reader->userId;
            $supports = $this->supports();
            if ($userId <= 0 || !$this->keys()->ready() || ($supports->manageable($userId) === null && $supports->minePayments($userId) === [])) {
                throw new RouteMiss();
            }
            return $this->chooserPage(self::said((string) ($request->query('said') ?? '')), [], 200, true);
        }
        return $this->chooserPage(self::said((string) ($request->query('said') ?? '')), [], 200);
    }

    #[Route(Method::Post, self::CHECKOUT, policy: new Policy(Access::Public))]
    public function checkout(Request $request): Response
    {
        if (!$this->offered()) {
            throw new RouteMiss();
        }
        $keys = $this->keys();
        $form = $request->json();
        $refusal = $this->formRefusal($request, $form);
        if ($refusal !== null) {
            return $this->chooserPage(self::COPY[$refusal], $form, 403);
        }
        $userId = $this->minn->reader->userId;
        $throttle = new Throttle($this->minn->db, 'groddle-afternoon.stripe-checkout', self::CHECKOUT_LIMIT, self::CHECKOUT_WINDOW);
        $key = $userId > 0 ? 'u' . $userId : Throttle::address($request->remoteAddress);
        if ($throttle->retryAfter($key) !== null) {
            return $this->chooserPage(self::COPY['slow'], $form, 429);
        }
        $throttle->hit($key);
        $choice = Supports::choice($form);
        if (is_string($choice)) {
            return $this->chooserPage($choice, $form, 422);
        }
        $email = $userId > 0 ? (string) ($this->minn->user()?->email ?? '') : '';
        $made = $this->supports()->startCheckout(new StripeApi($this->minn->http, $keys->secret()), $choice, $userId, $email, $this->home(), time());
        if (isset($made['error'])) {
            return $this->chooserPage($made['error'], $form, 502);
        }
        return self::see($made['url']);
    }

    #[Route(Method::Get, self::THANKS, policy: new Policy(Access::Public))]
    public function thanks(Request $request): Response
    {
        if (!$this->offered()) {
            throw new RouteMiss();
        }
        $session = (string) ($request->query('session_id') ?? '');
        $supports = $this->supports();
        $row = preg_match('/^cs_(?:test|live)_[A-Za-z0-9]{10,240}$/', $session) === 1 ? $supports->bySession($session) : null;
        $keys = $this->keys();
        $rowMode = $row !== null && (int) $row['livemode'] === 1 ? 'live' : 'test';
        if ($row !== null && in_array($row['status'], ['open', 'processing'], true) && $keys->secret($rowMode) !== '') {
            $read = (new StripeApi($this->minn->http, $keys->secret($rowMode)))->checkoutSession($session);
            if ($read['ok']) {
                $supports->settleSession($read['data'], time());
                $row = $supports->bySession($session);
            }
        } elseif ($row !== null && in_array($row['status'], Supports::LIVE, true) && ($row['thanks_mailed_at'] ?? null) === null) {
            // Live, but its thanks never went out (a send that failed): this page sends it, once.
            $supports->thankIfOwed((int) $row['id'], time());
        }
        return $this->doc(self::COPY['thanksTitle'], self::thanksBody($row, $this->minn->reader->userId, $this->nonce()), true);
    }

    #[Route(Method::Get, self::CANCELLED, policy: new Policy(Access::Public))]
    public function cancelled(Request $request): Response
    {
        if (!$this->offered()) {
            throw new RouteMiss();
        }
        return $this->doc(self::COPY['cancelledTitle'], self::cancelledBody(true), true);
    }

    #[Route(Method::Post, self::MANAGE, policy: new Policy(Access::Public))]
    public function manage(Request $request): Response
    {
        $keys = $this->keys();
        $userId = $this->minn->reader->userId;
        if (!$keys->ready() || $userId <= 0) {
            return self::see(self::BASE . '#yours');
        }
        $form = $request->json();
        $refusal = $this->formRefusal($request, $form);
        if ($refusal !== null) {
            return $this->chooserPage(self::COPY[$refusal], [], 403);
        }
        $row = $this->supports()->manageable($userId);
        if ($row === null) {
            if (!$this->offered()) {
                throw new RouteMiss();
            }
            return $this->chooserPage(self::COPY['nothingToManage'], [], 404);
        }
        $made = (new StripeApi($this->minn->http, $keys->secret((int) ($row['livemode'] ?? 0) === 1 ? 'live' : 'test')))->portal((string) $row['customer_id'], $this->home() . self::BASE);
        $url = $made['ok'] ? (string) ($made['data']['url'] ?? '') : '';
        if (!str_starts_with($url, 'https://billing.stripe.com/')) {
            return $this->chooserPage(self::COPY['unavailable'], [], 502, !$this->offered());
        }
        return self::see($url);
    }

    #[Route(Method::Get, self::RECEIPT . '{id:[1-9][0-9]{0,18}}/', policy: new Policy(Access::Public))]
    public function receipt(Request $request, string $id): Response
    {
        // The owner's own payment or the site's 404, with no detail and before anything is asked of Stripe.
        $userId = $this->minn->reader->userId;
        $payment = $this->supports()->paymentOf((int) $id, $userId);
        $ref = $payment === null ? null : Supports::receiptRef((string) $payment['ref']);
        if ($ref === null) {
            throw new RouteMiss();
        }
        $keys = $this->keys();
        $payMode = (int) ($payment['livemode'] ?? 0) === 1 ? 'live' : 'test';
        if (!$keys->ready() || $keys->secret($payMode) === '') {
            return $this->chooserPage(self::COPY['receiptKeys'], [], 503, !$this->offered());
        }
        $throttle = new Throttle($this->minn->db, 'groddle-afternoon.stripe-receipt', self::RECEIPT_LIMIT, self::RECEIPT_WINDOW);
        if ($throttle->retryAfter('u' . $userId) !== null) {
            return $this->chooserPage(self::COPY['slow'], [], 429, !$this->offered());
        }
        $throttle->hit('u' . $userId);
        $api = new StripeApi($this->minn->http, $keys->secret($payMode));
        $read = $ref[0] === 'invoice' ? $api->invoice($ref[1]) : $api->paymentIntent($ref[1]);
        $url = $read['ok'] ? Supports::receiptUrl($read['data']) : '';
        if ($url === '') {
            return $this->chooserPage(self::COPY['receiptDown'], [], 502, !$this->offered());
        }
        return self::see($url);
    }

    // == Helpers ==

    private function keys(): StripeKeys
    {
        return StripeKeys::fromSite($this->minn->site);
    }

    private function supports(): Supports
    {
        return new Supports($this->minn->db, $this->minn->site, $this->minn->http, Supports::mailer($this->minn));
    }

    /** Whether the site offers support now: keys ready and the console's switch on. */
    private function offered(): bool
    {
        return Supports::offered($this->minn->site);
    }

    private function home(): string
    {
        return rtrim((string) ($this->minn->site->option('home') ?? ''), '/');
    }

    /** The signed-in player's REST nonce for the forms, or ''. */
    private function nonce(): string
    {
        $r = $this->minn->reader;
        return $r->userId > 0 && $r->sessionToken !== '' ? Nonce::create($r->userId, $r->sessionToken) : '';
    }

    /** Why a POST from our pages is refused (a COPY key), or null: the nonce for a signed-in player, the origin for a visitor. */
    private function formRefusal(Request $request, array $form): ?string
    {
        $r = $this->minn->reader;
        if ($r->userId > 0) {
            $nonce = is_string($form['_wpnonce'] ?? null) ? $form['_wpnonce'] : '';
            return $nonce !== '' && $r->sessionToken !== '' && Nonce::verify($nonce, $r->userId, $r->sessionToken) ? null : 'expired';
        }
        return self::sameOrigin($request->header('origin'), $request->header('referer'), $request->host) ? null : 'origin';
    }

    /** PURE: whether a form came from this host: its Origin names it, or (no Origin) its Referer does. */
    public static function sameOrigin(?string $origin, ?string $referer, string $host): bool
    {
        $from = $origin !== null && $origin !== '' && $origin !== 'null' ? $origin : (string) $referer;
        $h = parse_url($from, PHP_URL_HOST);
        $p = parse_url($from, PHP_URL_PORT);
        return is_string($h) && $host !== '' && strtolower($h . ($p !== null ? ':' . $p : '')) === strtolower($host);
    }

    /** A message from ?said= on the chooser (a fixed set, never words from the address). */
    private static function said(string $key): string
    {
        return in_array($key, ['expired', 'nothingToManage', 'unavailable'], true) ? self::COPY[$key] : '';
    }

    /** 303 to an address, never cached. */
    private static function see(string $url): Response
    {
        return Response::redirect($url, 303)->withHeader('Cache-Control', 'private, no-store');
    }

    private function sponsors(): string
    {
        $file = $this->root->dir . '/contribute/data.json';
        $d = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $url = is_array($d) ? (string) ($d['sponsors'] ?? '') : '';
        return str_starts_with($url, 'https://github.com/') ? $url : '';
    }

    private function chooserPage(string $message, array $form, int $status, bool $closed = false): Response
    {
        $userId = $this->minn->reader->userId;
        $supports = $this->supports();
        $mine = $supports->mine($userId);
        $body = self::chooserBody([
            'signedIn' => $userId > 0,
            'nonce' => $this->nonce(),
            'message' => $message,
            'form' => $form,
            'mine' => $mine,
            'payments' => $supports->minePayments($userId),
            'manageable' => $supports->manageable($userId) !== null,
            'portalLogin' => self::portalLogin((string) ($this->minn->site->option(Supports::PORTAL_LOGIN_OPTION) ?? '')),
            'sponsors' => $this->sponsors(),
            'test' => !$closed && $this->keys()->mode() === 'test',
            'closed' => $closed,
        ]);
        return $this->doc(self::COPY['title'], $body, false, $status);
    }

    /** PURE: Stripe's Customer Portal login link when it is one, else ''. */
    public static function portalLogin(string $url): string
    {
        return preg_match('#^https://billing\.stripe\.com/p/login/[A-Za-z0-9_]{6,120}$#', trim($url)) === 1 ? trim($url) : '';
    }

    /** The whole page in the site's look: the themed head, the header menu, the body, the footer. */
    private function doc(string $title, string $body, bool $noindex, int $status = 200): Response
    {
        $path = $this->minn->request->path;
        $footer = (string) preg_replace('/<!--.*?-->\s*/s', '', (string) @file_get_contents(dirname(__DIR__) . '/parts/footer.html'));
        $html = "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . ($noindex ? "<meta name=\"robots\" content=\"noindex\" />\n" : '')
            . '<title>' . Html::esc($title) . " &#8211; Groddle Afternoon</title>\n"
            . '<meta name="description" content="' . Html::attr(self::COPY['lead']) . "\" />\n"
            . Extension::head()
            . '<link rel="stylesheet" href="' . Html::attr(AssetKeys::url(self::CSS, dirname(__DIR__), 'donate/donate.css')) . "\" />\n"
            . "</head>\n<body class=\"notes donate-page\">\n"
            . SiteNav::nav(SiteNav::links($this->minn, 0), '/contribute/', SiteNav::badges($this->minn)) . "\n"
            . $body . "\n" . trim($footer) . "\n"
            . '<script type="module" src="' . Html::attr(AssetKeys::url(self::JS, dirname(__DIR__), 'donate/donate.js')) . "\"></script>\n"
            . "</body>\n</html>\n";
        $html = SocialTags::insert($html, $this->home(), $path);
        return Response::html($this->minn->frontBar($html), $status)
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    // == Drawing (PURE: the tests run these through php -r) ==

    private static function head(string $kicker, string $title, string $lead): string
    {
        return '<header class="masthead note-head">' . "\n  <div class=\"wrap\">\n"
            . '    <p class="kicker"><span>' . Html::esc($kicker) . "</span></p>\n"
            . '    <h1>' . Html::esc($title) . "</h1>\n"
            . '    <p class="lead">' . Html::esc($lead) . "</p>\n"
            . "  </div>\n</header>\n";
    }

    /**
     * PURE: one of the two choices as a form: amount chips (radio buttons), Other with a dollars box, and the button.
     * $form is what was sent last (kept after a refusal). Nothing to ask for in return: no naming box (Supports).
     */
    public static function choiceForm(string $kind, array $v): string
    {
        $month = $kind === 'month';
        $presets = $month ? Supports::MONTH_PRESETS : Supports::ONCE_PRESETS;
        [$min, $max] = $month ? [Supports::MONTH_MIN, Supports::MONTH_MAX] : [Supports::ONCE_MIN, Supports::ONCE_MAX];
        $sent = $v['form'] ?? [];
        $mine = ($sent['kind'] ?? '') === $kind;
        $picked = $mine ? (string) ($sent['amount'] ?? '') : '';
        if ($picked === '') {
            $picked = (string) $presets[1];
        }
        $per = $month ? '<span class="donate-per"> a month</span>' : '';
        $chips = '';
        foreach ($presets as $c) {
            $chips .= '<label class="donate-chip"><input type="radio" name="amount" value="' . $c . '"' . ($picked === (string) $c ? ' checked' : '') . ' /><span>' . Html::esc(Contribute::money($c)) . $per . '</span></label>';
        }
        $id = "donate-{$kind}-custom";
        $custom = $mine && $picked === 'custom' ? (string) ($sent['custom'] ?? '') : '';
        $chips .= '<label class="donate-chip donate-chip-other"><input type="radio" name="amount" value="custom"' . ($picked === 'custom' ? ' checked' : '') . ' data-donate-other /><span>Other</span></label>';
        $range = 'From ' . Contribute::money($min) . ' to ' . Contribute::money($max) . ($month ? ' a month' : '');
        $other = '<label class="donate-custom" for="' . $id . '"><span class="donate-custom-label">Other amount</span><span class="donate-dollar" aria-hidden="true">$</span>'
            . '<input id="' . $id . '" name="custom" type="text" inputmode="decimal" autocomplete="off" size="6" maxlength="9" value="' . Html::attr($custom) . '" aria-describedby="' . $id . '-range" data-donate-custom /></label>'
            . '<p class="donate-range" id="' . $id . '-range">' . Html::esc($range) . '</p>';
        $nonce = ($v['nonce'] ?? '') !== '' ? '<input type="hidden" name="_wpnonce" value="' . Html::attr((string) $v['nonce']) . '" />' : '';
        $title = $month ? self::COPY['month'] : self::COPY['once'];
        return '<form class="donate-card" method="post" action="' . self::CHECKOUT . '" data-donate-kind="' . $kind . '" aria-labelledby="donate-' . $kind . '-h">'
            . '<h2 id="donate-' . $kind . '-h">' . Html::esc($title) . '</h2>'
            . '<p class="donate-card-lead">' . Html::esc($month ? self::COPY['monthLead'] : self::COPY['onceLead']) . '</p>'
            . '<input type="hidden" name="kind" value="' . $kind . '" />' . $nonce
            . '<fieldset class="donate-amounts"><legend class="donate-sr">Amount' . ($month ? ' a month' : '') . '</legend>' . $chips . '</fieldset>'
            . $other
            . '<button type="submit" class="donate-go">' . Html::esc(self::COPY['go']) . '</button>'
            . '</form>';
    }

    /** PURE: a support of one's own in words, for Your support: "$5 a month, active since 5 Dec 2026". */
    public static function mineWords(array $r): string
    {
        $when = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) $r['created_at'], new \DateTimeZone('UTC'));
        $day = $when === false ? '' : $when->format('j M Y');
        $status = (string) $r['status'];
        $state = match (true) {
            $r['kind'] === 'month' && $status === 'active' && (int) ($r['cancel_at_end'] ?? 0) === 1 => 'ends at the end of this month',
            $r['kind'] === 'month' && $status === 'active' => 'active',
            $status === 'paid' => 'paid',
            $status === 'canceled' => 'cancelled',
            $status === 'processing' => 'being confirmed',
            $status === 'past_due', $status === 'unpaid' => 'payment due',
            default => str_replace('_', ' ', $status),
        };
        return Supports::words((int) $r['cents'], (string) $r['kind']) . ', ' . $state . ($day !== '' ? ', from ' . $day : '');
    }

    /** PURE: a payment in words, for the list under its support: "6 Dec 2026, $5" (the day in UTC, as mineWords). */
    public static function paymentWords(array $p): string
    {
        $when = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) ($p['paid_at'] ?? ''), new \DateTimeZone('UTC'));
        return ($when === false ? '' : $when->format('j M Y') . ', ') . Contribute::money((int) $p['cents']);
    }

    /**
     * PURE: one support's payments as a list, newest first, PAYMENTS_SHOWN at most and then how many earlier; a
     * Receipt link (our route, by the payment's row id) where Stripe has a receipt for it. No Stripe id on the page.
     *
     * @param list<array<string, mixed>> $payments that support's own
     */
    public static function paymentsList(array $payments): string
    {
        usort($payments, static fn (array $a, array $b): int => [(string) $b['paid_at'], (int) $b['id']] <=> [(string) $a['paid_at'], (int) $a['id']]);
        $items = '';
        foreach (array_slice($payments, 0, self::PAYMENTS_SHOWN) as $p) {
            $link = Supports::receiptRef((string) ($p['ref'] ?? '')) === null ? ''
                : ' <a href="' . self::RECEIPT . (int) $p['id'] . '/" rel="nofollow noopener" data-donate-receipt>' . Html::esc(self::COPY['receipt']) . '</a>';
            $items .= '<li>' . Html::esc(self::paymentWords($p)) . $link . '</li>';
        }
        $earlier = count($payments) - self::PAYMENTS_SHOWN;
        $more = $earlier > 0 ? '<p class="donate-paid-more">' . Html::esc($earlier === 1 ? self::COPY['earlierOne'] : sprintf(self::COPY['earlier'], $earlier)) . '</p>' : '';
        return '<ul class="donate-paid">' . $items . '</ul>' . $more;
    }

    /**
     * PURE: the plain terms line on the chooser and the thanks page (Austin 2026-12-06: Anchor Development LLC is a
     * for-profit S corp in PA, so support is voluntary, buys nothing in the game and is not a tax-deductible donation).
     */
    public static function terms(): string
    {
        return '<p class="donate-terms" data-donate-terms>' . Html::esc(self::termsText()) . '</p>';
    }

    /** PURE: the terms line's words, as the pages and the supporters' emails (PlayerMail) say them. */
    public static function termsText(): string
    {
        return self::COPY['terms'] . ' ' . self::COPY['company'];
    }

    /** PURE: the chooser's body: the two forms, a refusal or notice on top, Your support and the other way to support. */
    public static function chooserBody(array $v): string
    {
        $note = ($v['message'] ?? '') !== '' ? '<p class="donate-said" role="alert">' . Html::esc((string) $v['message']) . '</p>' : '';
        $test = ($v['test'] ?? true) ? '<p class="donate-test">' . Html::esc(self::COPY['test']) . '</p>' : '';
        $rows = '';
        $paidBy = [];
        foreach ($v['payments'] ?? [] as $p) {
            $paidBy[(int) $p['support_id']][] = $p;
        }
        foreach ($v['mine'] ?? [] as $r) {
            $paid = ($v['signedIn'] ?? false) && isset($paidBy[(int) $r['id']]) ? self::paymentsList($paidBy[(int) $r['id']]) : '';
            $rows .= '<li data-support="' . (int) $r['id'] . '">' . Html::esc(self::mineWords($r)) . $paid . '</li>';
        }
        if ($v['signedIn'] ?? false) {
            $yours = ($rows === '' ? '<p>' . Html::esc(self::COPY['yoursNone']) . '</p>' : '<ul class="donate-mine">' . $rows . '</ul>');
            if (str_contains($rows, 'data-donate-receipt')) {
                $yours .= '<p class="donate-receipts">' . Html::esc(self::COPY['receipts']) . '</p>';
            }
            if ($v['manageable'] ?? false) {
                $yours .= '<form method="post" action="' . self::MANAGE . '" class="donate-manage"><input type="hidden" name="_wpnonce" value="' . Html::attr((string) ($v['nonce'] ?? '')) . '" />'
                    . '<button type="submit" class="donate-go donate-go-quiet" data-donate-manage>' . Html::esc(self::COPY['manage']) . '</button> <span>' . Html::esc(self::COPY['manageLead']) . '</span></form>';
            }
        } else {
            $yours = '<p>' . Html::esc(self::COPY['yoursOut']) . ' <a href="/play/online/">Sign in</a></p>';
            $login = (string) ($v['portalLogin'] ?? '');
            $yours .= $login !== ''
                ? '<p>' . Html::esc(self::COPY['portalLogin']) . ' <a href="' . Html::attr($login) . '" rel="noopener" data-donate-portal-login>Manage on Stripe</a></p>'
                : '<p>' . Html::esc(self::COPY['noPortal']) . '</p>';
        }
        $sponsors = ($v['sponsors'] ?? '') !== '' ? '<p class="donate-other">' . Html::esc(self::COPY['sponsors']) . ' <a href="' . Html::attr((string) $v['sponsors']) . '" target="_blank" rel="noopener">GitHub Sponsors</a></p>' : '';
        $choose = ($v['closed'] ?? false)
            ? '<p class="donate-stripe donate-closed" data-donate-closed>' . Html::esc(($v['manageable'] ?? false) ? self::COPY['closed'] : self::COPY['closedPast']) . '</p>'
            : '<div class="donate-cards">' . self::choiceForm('once', $v) . self::choiceForm('month', $v) . '</div>'
                . '<p class="donate-stripe">' . Html::esc(self::COPY['stripe']) . '</p>';
        return self::head('Contribute', self::COPY['title'], self::COPY['lead'])
            . "<main class=\"band donate\">\n  <div class=\"wrap\">\n"
            . $test . $note
            . $choose
            . self::terms()
            . '<section class="donate-yours" id="yours" aria-labelledby="donate-yours-h"><h2 id="donate-yours-h">' . Html::esc(self::COPY['yours']) . '</h2>' . $yours . '</section>'
            . $sponsors
            . '<p class="donate-back"><a href="/contribute/">' . Html::esc(self::COPY['back']) . '</a></p>'
            . "\n  </div>\n</main>";
    }

    /** PURE: the thanks page's body for a support row (null when the session is not one of ours). */
    public static function thanksBody(?array $row, int $viewer, string $nonce): string
    {
        $lines = [];
        $manage = '';
        if ($row === null) {
            $lines[] = self::COPY['thanksUnknown'];
        } else {
            $words = Supports::words((int) $row['cents'], (string) $row['kind']);
            $status = (string) $row['status'];
            if ($status === 'paid') {
                $lines[] = sprintf(self::COPY['thanksPaid'], $words);
            } elseif ($row['kind'] === 'month' && in_array($status, ['active', 'trialing'], true)) {
                $lines[] = sprintf(self::COPY['thanksActive'], $words);
                if ($viewer > 0 && (int) $row['user_id'] === $viewer) {
                    $lines[] = self::COPY['thanksManage'];
                    $manage = '<p><a class="donate-go donate-go-quiet" href="' . self::BASE . '#yours">' . Html::esc(self::COPY['yours']) . '</a></p>';
                }
            } elseif (in_array($status, ['open', 'processing'], true)) {
                $lines[] = sprintf(self::COPY['thanksProcessing'], $words);
            } else {
                $lines[] = self::COPY['thanksUnknown'];
            }
        }
        $p = implode('', array_map(static fn (string $l): string => '<p>' . Html::esc($l) . '</p>', $lines));
        return self::head('Contribute', self::COPY['thanksTitle'], 'From all of us at Groddle Afternoon.')
            . "<main class=\"band donate donate-done\">\n  <div class=\"wrap\">\n"
            . '<div class="donate-note" data-donate-thanks="' . Html::attr($row === null ? 'unknown' : (string) $row['status']) . '">' . $p . $manage . '</div>'
            . self::terms()
            . '<p class="donate-back"><a href="/contribute/">' . Html::esc(self::COPY['back']) . '</a></p>'
            . "\n  </div>\n</main>";
    }

    /** PURE: the cancelled page's body. */
    public static function cancelledBody(bool $ready): string
    {
        return self::head('Contribute', self::COPY['cancelledTitle'], self::COPY['cancelledLead'])
            . "<main class=\"band donate donate-done\">\n  <div class=\"wrap\">\n"
            . '<p class="donate-back">' . ($ready ? '<a class="donate-go" href="' . self::BASE . '">' . Html::esc(self::COPY['again']) . '</a> ' : '')
            . '<a href="/contribute/">' . Html::esc(self::COPY['back']) . '</a></p>'
            . "\n  </div>\n</main>";
    }
}
