<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Content\Site;

/**
 * The Stripe keys the console's Stripe panel keeps (Austin 2026-12-05: "On Console I should be able to add Stripe
 * test key pairs"; 2026-12-07: "I want live keys wired in this release"; AdminStripe), in one option (OPTION, never
 * autoloaded), two sets side by side:
 *
 * - test: a publishable key (pk_test_), a secret key (sk_test_, or a restricted rk_test_) and the webhook signing
 *   secret (whsec_), at the option's top level (where the test-only lane kept them, so a saved test set carries over);
 * - live: the same three for live mode (pk_live_, sk_live_ or rk_live_, whsec_), under "live".
 *
 * One mode is active ("mode": test, the default, or live; mode()): Checkout, Manage support and the console's Test
 * connection use the active set (a support's own receipts and its Checkout read-back use the set of that support's
 * mode, since Stripe keeps test and live objects apart). A key whose prefix is not its set's mode is refused
 * (checkKey: a live key in the test boxes, a test key in the live boxes), and switching to live is refused until the
 * live publishable key, secret key and webhook signing secret are all saved and open (setMode, missing()). The
 * webhook checks each event against the signing secret of the mode the event claims (StripeWebhook).
 *
 * The secret keys and the webhook secrets are sealed at rest (XChaCha20-Poly1305 from sodium, or AES-256-GCM from
 * OpenSSL where sodium is off; the field's name as the additional data, "secret"/"webhook" for test and
 * "live_secret"/"live_webhook" for live, so no two can be swapped) under a key derived from wp-config.php's
 * SECURE_AUTH_KEY (or GRODDLE_SECRETS_KEY when a site defines one): a copy of the database alone does not give them
 * away. Without either constant they are stored as they are, marked "plain:", and the console says so. When the
 * constant changes the sealed values can no longer be opened: the console says the keys must be added again.
 *
 * Nothing secret leaves this class except through secret() and webhookSecret(), which only the server's calls to
 * Stripe and the webhook check use: view() is what the console sees ("sk_live_…4242" and when it was set).
 */
final class StripeKeys
{
    public const OPTION = 'groddle_stripe';

    public const MODES = ['test', 'live'];

    /** The refusal for a live key typed into the test boxes. */
    public const LIVE = 'That is a live key: paste it in the Live keys boxes.';

    /** The refusal for a test key typed into the live boxes. */
    public const TEST = 'That is a test key: paste it in the Test keys boxes.';

    private const SEAL = 'box1:';
    private const GCM = 'gcm1:';
    private const PLAIN = 'plain:';

    /** @param array<string, mixed> $stored the option's JSON, decoded */
    private function __construct(private array $stored, private string $sealKey)
    {
    }

    public static function fromSite(Site $site, ?string $material = null): self
    {
        $raw = $site->option(self::OPTION);
        $stored = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        return new self(is_array($stored) ? $stored : [], self::sealKey($material ?? self::material()));
    }

    /** PURE: a store over what an option holds (tests). */
    public static function fromArray(array $stored, string $material): self
    {
        return new self($stored, self::sealKey($material));
    }

    /** The site's secret the sealing key comes from: GRODDLE_SECRETS_KEY, else SECURE_AUTH_KEY; '' when neither is a real value. */
    public static function material(): string
    {
        foreach (['GRODDLE_SECRETS_KEY', 'SECURE_AUTH_KEY'] as $name) {
            $v = defined($name) ? (string) constant($name) : '';
            if (strlen($v) >= 32 && !str_contains($v, 'put your unique phrase here')) {
                return $v;
            }
        }
        return '';
    }

    private static function sealKey(string $material): string
    {
        return $material === '' || (!self::sodium() && !self::gcm()) ? '' : hash_hkdf('sha256', $material, 32, 'groddle-stripe-keys/1');
    }

    private static function sodium(): bool
    {
        return function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt');
    }

    private static function gcm(): bool
    {
        return function_exists('openssl_encrypt') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true);
    }

    // == Checking what the console sends ==

    /** PURE: a mode as sent ('test' or 'live'), or null when it is neither. */
    public static function modeOf(mixed $mode): ?string
    {
        return is_string($mode) && in_array($mode, self::MODES, true) ? $mode : null;
    }

    /**
     * PURE: one key typed into the console, checked for its field ('publishable', 'secret' or 'webhook') and its
     * set's mode ('test' or 'live'). Returns the key, trimmed, or the reason it is refused in words: a key of the
     * other mode is refused first (LIVE, TEST), then anything that is not a key of the field's kind.
     */
    public static function checkKey(string $field, mixed $value, string $mode = 'test'): string|array
    {
        $v = trim(is_string($value) ? $value : '');
        $live = $mode === 'live';
        if (!$live && preg_match('/^(?:pk|sk|rk)_live_/', $v) === 1) {
            return ['error' => self::LIVE];
        }
        if ($live && preg_match('/^(?:pk|sk|rk)_test_/', $v) === 1) {
            return ['error' => self::TEST];
        }
        $m = $live ? 'live' : 'test';
        $ok = match ($field) {
            'publishable' => preg_match('/^pk_' . $m . '_[A-Za-z0-9]{16,240}$/', $v) === 1,
            'secret' => preg_match('/^(?:sk|rk)_' . $m . '_[A-Za-z0-9]{16,240}$/', $v) === 1,
            'webhook' => preg_match('/^whsec_[A-Za-z0-9+\/=]{16,200}$/', $v) === 1,
            default => false,
        };
        if ($ok) {
            return $v;
        }
        $looks = match (true) {
            str_starts_with($v, 'pk_') => 'a publishable key',
            str_starts_with($v, 'sk_'), str_starts_with($v, 'rk_') => 'a secret key',
            str_starts_with($v, 'whsec_') => 'a webhook signing secret',
            default => '',
        };
        $want = ['publishable' => "The publishable key starts pk_{$m}_.", 'secret' => "The secret key starts sk_{$m}_ (or rk_{$m}_ for a restricted key).", 'webhook' => 'The webhook signing secret starts whsec_.'][$field] ?? 'Not a Stripe key.';
        return ['error' => ($looks !== '' ? "That looks like {$looks}, in the wrong box. " : "That is not a Stripe {$m} key. ") . $want];
    }

    /**
     * PURE: what a save sends ({"publishable","secret","webhook"}; a blank field keeps the one saved) for one set's
     * mode, checked against what that set holds ($has: which of the three are saved). Returns the fields to write,
     * or the reason in words.
     *
     * @param array<string, bool> $has
     * @return array<string, string>|string
     */
    public static function checkSave(array $in, array $has, string $mode = 'test'): array|string
    {
        $write = [];
        foreach (['publishable', 'secret', 'webhook'] as $field) {
            $raw = is_string($in[$field] ?? null) ? trim($in[$field]) : '';
            if ($raw === '') {
                continue;
            }
            $checked = self::checkKey($field, $raw, $mode);
            if (is_array($checked)) {
                return $checked['error'];
            }
            $write[$field] = $checked;
        }
        if ($write === []) {
            return 'Paste a key to save.';
        }
        $m = $mode === 'live' ? 'live' : 'test';
        foreach (['publishable' => "a publishable key (pk_{$m}_...)", 'secret' => "a secret key (sk_{$m}_...)"] as $field => $words) {
            if (!isset($write[$field]) && !($has[$field] ?? false)) {
                return "Add {$words} too: Checkout needs the pair.";
            }
        }
        return $write;
    }

    /** PURE: a key as the console shows it: its prefix and last four ("sk_test_…4242"). */
    public static function mask(string $key): string
    {
        if (preg_match('/^((?:pk|sk|rk)_(?:test|live)_|whsec_)/', $key, $m) !== 1) {
            return '…' . substr($key, -4);
        }
        return $m[1] . '…' . substr($key, -4);
    }

    // == Sealing ==

    /**
     * PURE given the key: a value as stored: sealed with sodium's XChaCha20-Poly1305 ("box1:" base64 of nonce and
     * box), else OpenSSL's AES-256-GCM ("gcm1:" base64 of nonce, tag and text) where sodium is off, or "plain:" with
     * no key. The field's name is the additional data either way.
     */
    public function seal(string $field, string $value): string
    {
        if ($this->sealKey === '') {
            return self::PLAIN . $value;
        }
        if (self::sodium()) {
            $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            return self::SEAL . base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($value, $field, $nonce, $this->sealKey));
        }
        $iv = random_bytes(12);
        $tag = '';
        $text = (string) openssl_encrypt($value, 'aes-256-gcm', $this->sealKey, OPENSSL_RAW_DATA, $iv, $tag, $field, 16);
        return self::GCM . base64_encode($iv . $tag . $text);
    }

    /** A stored value opened, or null when it cannot be (another key sealed it, it was tampered with, or this PHP lacks its cipher). */
    public function open(string $field, string $stored): ?string
    {
        if (str_starts_with($stored, self::PLAIN)) {
            return substr($stored, strlen(self::PLAIN));
        }
        if ($this->sealKey === '') {
            return null;
        }
        if (str_starts_with($stored, self::SEAL) && self::sodium()) {
            $raw = base64_decode(substr($stored, strlen(self::SEAL)), true);
            $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
            if ($raw === false || strlen($raw) <= $n) {
                return null;
            }
            $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, $n), $field, substr($raw, 0, $n), $this->sealKey);
            return $plain === false ? null : $plain;
        }
        if (str_starts_with($stored, self::GCM) && self::gcm()) {
            $raw = base64_decode(substr($stored, strlen(self::GCM)), true);
            if ($raw === false || strlen($raw) <= 28) {
                return null;
            }
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $this->sealKey, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $field);
            return $plain === false ? null : $plain;
        }
        return null;
    }

    /** Whether new values are sealed here (a site secret to derive the key from, and sodium). */
    public function sealing(): bool
    {
        return $this->sealKey !== '';
    }

    // == Reading ==

    /** The active mode: 'live' once the console switched to it, else 'test'. */
    public function mode(): string
    {
        return ($this->stored['mode'] ?? '') === 'live' ? 'live' : 'test';
    }

    /** The active mode as the site's option holds it, without opening anything. */
    public static function activeMode(Site $site): string
    {
        $raw = $site->option(self::OPTION);
        $stored = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        return is_array($stored) && ($stored['mode'] ?? '') === 'live' ? 'live' : 'test';
    }

    /** One set as stored: the test set at the top level, the live set under "live". @return array<string, mixed> */
    private function set(string $mode): array
    {
        if ($mode === 'live') {
            return is_array($this->stored['live'] ?? null) ? $this->stored['live'] : [];
        }
        return $this->stored;
    }

    /** The additional data a set's secret field is sealed with: "secret" for test (as ever), "live_secret" for live. */
    private static function ad(string $mode, string $field): string
    {
        return $mode === 'live' ? 'live_' . $field : $field;
    }

    private function pick(?string $mode): string
    {
        return $mode === 'live' || $mode === 'test' ? $mode : $this->mode();
    }

    /** The publishable key of a set (the active one when none is named). */
    public function publishable(?string $mode = null): string
    {
        return (string) ($this->set($this->pick($mode))['publishable'] ?? '');
    }

    /** A set's secret key for the server's calls to Stripe, or '' when none is saved or it can't be opened. Never sent to a browser. */
    public function secret(?string $mode = null): string
    {
        $m = $this->pick($mode);
        $s = (string) ($this->set($m)['secret'] ?? '');
        return $s === '' ? '' : ($this->open(self::ad($m, 'secret'), $s) ?? '');
    }

    /** A set's webhook signing secret for StripeWebhook's check, or ''. Never sent to a browser. */
    public function webhookSecret(?string $mode = null): string
    {
        $m = $this->pick($mode);
        $s = (string) ($this->set($m)['webhook'] ?? '');
        return $s === '' ? '' : ($this->open(self::ad($m, 'webhook'), $s) ?? '');
    }

    /** Whether payments can start in a set's mode (the active one by default): its publishable key and a secret key that opens, both of that mode. */
    public function ready(?string $mode = null): bool
    {
        $m = $this->pick($mode);
        return str_starts_with($this->publishable($m), 'pk_' . $m . '_') && preg_match('/^(?:sk|rk)_' . $m . '_/', $this->secret($m)) === 1;
    }

    /** Which of a set's three are saved (whether or not they open). @return array<string, bool> */
    public function has(?string $mode = null): array
    {
        $set = $this->set($this->pick($mode));
        return [
            'publishable' => (string) ($set['publishable'] ?? '') !== '',
            'secret' => (string) ($set['secret'] ?? '') !== '',
            'webhook' => (string) ($set['webhook'] ?? '') !== '',
        ];
    }

    /**
     * What a set still needs before the site may switch to its mode: the fields not saved, or saved but not opening,
     * in order ('publishable', 'secret', 'webhook'). Empty when the set is complete.
     *
     * @return list<string>
     */
    public function missing(string $mode): array
    {
        $out = [];
        if (!str_starts_with($this->publishable($mode), 'pk_' . $mode . '_')) {
            $out[] = 'publishable';
        }
        if (preg_match('/^(?:sk|rk)_' . $mode . '_/', $this->secret($mode)) !== 1) {
            $out[] = 'secret';
        }
        if ($this->webhookSecret($mode) === '') {
            $out[] = 'webhook';
        }
        return $out;
    }

    /** What the console sees of one set: masks, when each was set, sealed and opening. Never a secret. @return array<string, mixed> */
    private function setView(string $mode): array
    {
        $set = $this->set($mode);
        $has = $this->has($mode);
        $secretOpens = !$has['secret'] || $this->secret($mode) !== '';
        $webhookOpens = !$has['webhook'] || $this->webhookSecret($mode) !== '';
        $sealed = static fn (string $v): bool => str_starts_with($v, self::SEAL) || str_starts_with($v, self::GCM);
        return [
            'mode' => $mode,
            'ready' => $this->ready($mode),
            'publishable' => $has['publishable'] ? self::mask($this->publishable($mode)) : null,
            'secret' => $has['secret'] ? ($set['secret_mask'] ?? 'saved') : null,
            'webhook' => $has['webhook'] ? ($set['webhook_mask'] ?? 'saved') : null,
            'setAt' => isset($set['set_at']) ? (int) $set['set_at'] : null,
            'webhookSetAt' => isset($set['webhook_set_at']) ? (int) $set['webhook_set_at'] : null,
            'sealed' => ($has['secret'] ? $sealed((string) $set['secret']) : $this->sealing()) && (!$has['webhook'] || $sealed((string) $set['webhook'])),
            'sealing' => $this->sealing(),
            'opens' => $secretOpens && $webhookOpens,
            'missing' => $this->missing($mode),
        ];
    }

    /**
     * What the console sees: the active set's view at the top level ("mode" names it), both sets under "sets", and
     * what live mode still needs ("liveMissing"). Never a secret.
     *
     * @return array<string, mixed>
     */
    public function view(): array
    {
        $mode = $this->mode();
        return $this->setView($mode) + [
            'sets' => ['test' => $this->setView('test'), 'live' => $this->setView('live')],
            'liveMissing' => $this->missing('live'),
        ];
    }

    // == Writing ==

    /**
     * The option's new value after a checked save (checkSave's fields) to one set: each given field replaced, sealed;
     * the rest kept, the other set and the active mode untouched. The masks are kept beside the sealed values so the
     * console can show them without opening anything.
     *
     * @param array<string, string> $write
     * @return array<string, mixed>
     */
    public function saved(array $write, int $now, string $mode = 'test'): array
    {
        $mode = $mode === 'live' ? 'live' : 'test';
        $set = $this->set($mode);
        if (isset($write['publishable'])) {
            $set['publishable'] = $write['publishable'];
        }
        if (isset($write['secret'])) {
            $set['secret'] = $this->seal(self::ad($mode, 'secret'), $write['secret']);
            $set['secret_mask'] = self::mask($write['secret']);
        }
        if (isset($write['webhook'])) {
            $set['webhook'] = $this->seal(self::ad($mode, 'webhook'), $write['webhook']);
            $set['webhook_mask'] = self::mask($write['webhook']);
            $set['webhook_set_at'] = $now;
        }
        if (isset($write['publishable']) || isset($write['secret'])) {
            $set['set_at'] = $now;
        }
        return $this->with($mode, $set);
    }

    /** The whole option with one set replaced. @param array<string, mixed> $set @return array<string, mixed> */
    private function with(string $mode, array $set): array
    {
        if ($mode === 'live') {
            $next = $this->stored;
            if ($set === []) {
                unset($next['live']);
            } else {
                $next['live'] = $set;
            }
            return $next;
        }
        $next = $set;
        unset($next['live'], $next['mode']);
        foreach (['live', 'mode'] as $k) {
            if (isset($this->stored[$k])) {
                $next[$k] = $this->stored[$k];
            }
        }
        return $next;
    }

    private function write(Site $site, array $next): self
    {
        if ($next === []) {
            $site->deleteOption(self::OPTION);
        } else {
            $site->setOption(self::OPTION, (string) json_encode($next, JSON_UNESCAPED_SLASHES), 'off');
        }
        return new self($next, $this->sealKey);
    }

    /** Writes a checked save to one set. @param array<string, string> $write */
    public function save(Site $site, array $write, int $now, string $mode = 'test'): self
    {
        return $this->write($site, $this->saved($write, $now, $mode));
    }

    /**
     * Removes one set's webhook secret alone, or the whole set; a string says why not: the live set (or its webhook
     * secret) can't be removed while the site is in live mode, since live mode needs all three (switch to test first).
     */
    public function remove(Site $site, bool $webhookOnly, string $mode = 'test'): self|string
    {
        $mode = $mode === 'live' ? 'live' : 'test';
        if ($mode === 'live' && $this->mode() === 'live') {
            return 'The site is in live mode, which needs every live key. Switch to test mode first.';
        }
        $set = $this->set($mode);
        if ($webhookOnly) {
            unset($set['webhook'], $set['webhook_mask'], $set['webhook_set_at']);
        } else {
            $set = [];
        }
        if ($mode === 'test') {
            $set = array_diff_key($set, ['live' => 1, 'mode' => 1]);
        }
        return $this->write($site, $this->with($mode, $set));
    }

    /**
     * PURE: the option's value with the active mode set, or why not: live needs its publishable key, secret key and
     * webhook signing secret all saved and opening (the words name the ones missing).
     *
     * @return array<string, mixed>|string
     */
    public function withMode(string $mode): array|string
    {
        if ($mode === 'live') {
            $missing = $this->missing('live');
            if ($missing !== []) {
                $words = ['publishable' => 'the live publishable key', 'secret' => 'the live secret key', 'webhook' => 'the live webhook signing secret'];
                $w = array_map(static fn (string $f): string => $words[$f], $missing);
                $list = count($w) > 1 ? implode(', ', array_slice($w, 0, -1)) . ' and ' . end($w) : $w[0];
                return 'Live mode needs ' . $list . ' saved first.';
            }
        }
        $next = $this->stored;
        if ($mode === 'live') {
            $next['mode'] = 'live';
        } else {
            unset($next['mode']);
        }
        return $next;
    }

    /** Switches the active mode on the site, or says why not (withMode). */
    public function setMode(Site $site, string $mode): self|string
    {
        $next = $this->withMode($mode === 'live' ? 'live' : 'test');
        return is_string($next) ? $next : $this->write($site, $next);
    }
}
