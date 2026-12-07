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
 * The console's Stripe panel, in the Contribute tab (console/stripe.js; Austin 2026-12-05: "On Console I should be
 * able to add Stripe test key pairs"; 2026-12-07: "I want live keys wired in this release"). Administrators only
 * (manage_options, as every admin/* route: 401 signed out, 403 without it; the REST nonce as always). Two sets of keys,
 * test and live (StripeKeys), and the mode that is active: a key of the other mode is refused, and live mode is
 * refused until its three keys are saved.
 *
 *   GET    admin/stripe                         State
 *   PUT    admin/stripe/keys {"mode":"test"|"live","publishable","secret","webhook"}   State + {"text"}: one set's
 *                                               keys (test when no mode is sent); a blank field keeps the saved one
 *   DELETE admin/stripe/keys[?mode=live][&only=webhook]   State + {"text"}: one set, or its webhook secret alone (the
 *                                               live set is refused while live mode is on)
 *   PUT    admin/stripe/mode {"mode":"test"|"live"}   State + {"text"}: the active mode (live refused, naming what is
 *                                               missing, until the live publishable key, secret key and webhook
 *                                               signing secret are saved)
 *   POST   admin/stripe/test {"mode"?}          State + {"ok":bool,"text"}: GET /v1/balance with a set's secret key
 *                                               (the active set by default), ok only when Stripe answers in that mode
 *   PUT    admin/stripe/settings {"enabled":bool,"portalLogin":url|""}   State + {"text"}
 *
 *   400 groddle_stripe_invalid (the reason in words)
 *
 *   State: {"mode": "test"|"live", "keys": StripeKeys::view() (the active set masked, "sk_live_…4242", both sets
 *           under "sets", what live mode still needs in "liveMissing"; never a secret), "enabled" (the switch),
 *           "offered" (keys ready AND the switch on: the chooser and Support show), "webhookUrl", "ledgerImported"
 *           (every payment is a ledger gift; before the import they wait for it), "portalLogin",
 *           "supports": [Supports::recent()], "pages": {"chooser","thanks"}}
 *
 * The switch (Austin 2026-12-06: off by default; Supports::ENABLED_OPTION, its own option, never autoloaded) turns
 * the chooser and the Contribute page's Support on and off, and is separate from the mode: switching to live never
 * turns support on. The webhook and Manage support work either way.
 *
 * A key never comes back after it is saved, and no key is written to the activity log: its line names the set, which
 * keys changed and their masks (groddle_admin_actions, kind contribute, op stripe_keys / stripe_remove / stripe_mode /
 * stripe_settings).
 * Saving or removing keys, or flipping the switch, changes where the Contribute page's Support goes, so /contribute/
 * is purged from the host's page cache.
 */
final readonly class AdminStripe
{
    private const ADMIN = 'manage_options';
    private const BASE = '/groddle/v1/admin/stripe';

    public function __construct(private Seams $minn, private ?string $material = null)
    {
    }

    #[Route(Method::Get, self::BASE, policy: new Policy(Access::Cap, self::ADMIN))]
    public function show(Request $request): Response
    {
        return $this->answer([]);
    }

    #[Route(Method::Put, self::BASE . '/keys', policy: new Policy(Access::Cap, self::ADMIN))]
    public function saveKeys(Request $request): Response
    {
        $admin = $this->admin();
        $keys = $this->keys();
        $in = $request->json();
        $mode = self::mode($in['mode'] ?? 'test');
        $write = StripeKeys::checkSave($in, $keys->has($mode), $mode);
        if (is_string($write)) {
            throw new RestError('groddle_stripe_invalid', $write, 400);
        }
        $keys->save($this->minn->site, $write, time(), $mode);
        $masks = array_map(static fn (string $k): string => StripeKeys::mask($k), $write);
        $this->log($admin, ['op' => 'stripe_keys', 'mode' => $mode, 'keys' => $masks]);
        $this->purge();
        return $this->answer(['text' => 'Saved ' . self::listWords(array_keys($write)) . ($mode === 'live' ? ' (live)' : ' (test)') . '. Try Test connection next.']);
    }

    #[Route(Method::Delete, self::BASE . '/keys', policy: new Policy(Access::Cap, self::ADMIN))]
    public function removeKeys(Request $request): Response
    {
        $admin = $this->admin();
        $only = $request->query('only') === 'webhook';
        $mode = self::mode($request->query('mode') ?? 'test');
        $keys = $this->keys();
        $done = $keys->remove($this->minn->site, $only, $mode);
        if (is_string($done)) {
            throw new RestError('groddle_stripe_invalid', $done, 400);
        }
        $this->log($admin, ['op' => 'stripe_remove', 'mode' => $mode, 'only' => $only ? 'webhook' : 'all']);
        $this->purge();
        $active = $mode === $keys->mode();
        return $this->answer(['text' => $only ? "Removed the {$mode} webhook signing secret." : "Removed the {$mode} keys." . ($active ? ' The Contribute page\'s Support goes to GitHub Sponsors again.' : '')]);
    }

    #[Route(Method::Post, self::BASE . '/test', policy: new Policy(Access::Cap, self::ADMIN))]
    public function test(Request $request): Response
    {
        $this->admin();
        $keys = $this->keys();
        $in = $request->json();
        $mode = isset($in['mode']) ? self::mode($in['mode']) : $keys->mode();
        if ($keys->secret($mode) === '') {
            return $this->answer(['ok' => false, 'text' => $keys->has($mode)['secret'] ? "The saved {$mode} secret key can't be opened (the site's keys changed): add it again." : "Save a {$mode} secret key first."]);
        }
        $r = (new StripeApi($this->minn->http, $keys->secret($mode)))->balance();
        if (!$r['ok']) {
            return $this->answer(['ok' => false, 'text' => 'Stripe said: ' . $r['error']]);
        }
        $live = ($r['data']['livemode'] ?? false) === true;
        $ok = $live === ($mode === 'live');
        return $this->answer(['ok' => $ok, 'text' => $ok ? "Connected to Stripe in {$mode} mode." : 'Stripe answered in ' . ($live ? 'live' : 'test') . " mode for the {$mode} key: remove it."]);
    }

    #[Route(Method::Put, self::BASE . '/mode', policy: new Policy(Access::Cap, self::ADMIN))]
    public function setMode(Request $request): Response
    {
        $admin = $this->admin();
        $mode = StripeKeys::modeOf($request->json()['mode'] ?? null);
        if ($mode === null) {
            throw new RestError('groddle_stripe_invalid', 'Choose test or live.', 400);
        }
        $done = $this->keys()->setMode($this->minn->site, $mode);
        if (is_string($done)) {
            throw new RestError('groddle_stripe_invalid', $done, 400);
        }
        $this->log($admin, ['op' => 'stripe_mode', 'mode' => $mode]);
        $this->purge();
        return $this->answer(['text' => $mode === 'live'
            ? 'Live mode: Checkout now takes real payments' . (Supports::switchedOn($this->minn->site) ? '.' : ' once support is switched on.')
            : 'Test mode: Checkout takes test payments only, and no real money moves.']);
    }

    #[Route(Method::Put, self::BASE . '/settings', policy: new Policy(Access::Cap, self::ADMIN))]
    public function settings(Request $request): Response
    {
        $admin = $this->admin();
        $in = $request->json();
        $set = [];
        $words = 'Saved.';
        if (array_key_exists('enabled', $in)) {
            $on = $in['enabled'] === true;
            $this->minn->site->setOption(Supports::ENABLED_OPTION, $on ? '1' : '0', 'off');
            $set['enabled'] = $on;
            $ready = $this->keys()->ready();
            $words = match (true) {
                $on && $ready => 'Support is on: the Contribute page\'s Support opens the chooser.',
                $on => 'Support is on, but it waits for a ' . $this->keys()->mode() . ' publishable and secret key.',
                default => 'Support is off: the chooser is hidden and the Contribute page\'s Support goes to GitHub Sponsors. The webhook and Manage support keep working.',
            };
        }
        if (array_key_exists('portalLogin', $in)) {
            $url = is_string($in['portalLogin']) ? trim($in['portalLogin']) : '';
            if ($url !== '' && DonatePages::portalLogin($url) === '') {
                throw new RestError('groddle_stripe_invalid', 'The Customer Portal login link starts https://billing.stripe.com/p/login/ (Stripe\'s Settings, Billing, Customer portal).', 400);
            }
            $this->minn->site->setOption(Supports::PORTAL_LOGIN_OPTION, $url, 'off');
            $set['portalLogin'] = $url !== '';
        }
        if ($set === []) {
            throw new RestError('groddle_stripe_invalid', 'Nothing to change.', 400);
        }
        $this->log($admin, ['op' => 'stripe_settings'] + $set);
        if (isset($set['enabled'])) {
            $this->purge();
        }
        return $this->answer(['text' => $words]);
    }

    // == Helpers ==

    private function admin(): int
    {
        $user = $this->minn->user();
        if ($user === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        return $user->id;
    }

    private function keys(): StripeKeys
    {
        return StripeKeys::fromSite($this->minn->site, $this->material);
    }

    private function log(int $admin, array $detail): void
    {
        AdminConsole::recordAction($this->minn->db, $admin, 0, 'contribute', $detail, 'stored');
    }

    private function purge(): void
    {
        PageCache::purge((string) ($this->minn->site->option('home') ?? ''), ['contribute' => '/contribute/']);
    }

    /** PURE: a mode as sent, checked: 'test' or 'live', else a 400. */
    private static function mode(mixed $mode): string
    {
        return StripeKeys::modeOf($mode) ?? throw new RestError('groddle_stripe_invalid', 'Choose test or live.', 400);
    }

    /** PURE: field names in words: "the publishable key, the secret key and the webhook signing secret". */
    public static function listWords(array $fields): string
    {
        $w = array_map(static fn (string $f): string => ['publishable' => 'the publishable key', 'secret' => 'the secret key', 'webhook' => 'the webhook signing secret'][$f] ?? $f, $fields);
        return count($w) > 1 ? implode(', ', array_slice($w, 0, -1)) . ' and ' . end($w) : (string) ($w[0] ?? 'nothing');
    }

    private function answer(array $extra): Response
    {
        $home = rtrim((string) ($this->minn->site->option('home') ?? ''), '/');
        $state = [
            'mode' => $this->keys()->mode(),
            'keys' => $this->keys()->view(),
            'enabled' => Supports::switchedOn($this->minn->site),
            'offered' => Supports::switchedOn($this->minn->site) && $this->keys()->ready(),
            'webhookUrl' => $home . '/wp-json' . StripeWebhook::PATH,
            'ledgerImported' => ContributeLedger::loadSafely($this->minn->db) !== null,
            'portalLogin' => DonatePages::portalLogin((string) ($this->minn->site->option(Supports::PORTAL_LOGIN_OPTION) ?? '')),
            'supports' => (new Supports($this->minn->db, $this->minn->site, $this->minn->http))->recent(50),
            'pages' => ['chooser' => DonatePages::BASE, 'thanks' => DonatePages::THANKS],
        ];
        return Response::json($state + $extra)->withHeader('Cache-Control', 'private, no-store');
    }
}
