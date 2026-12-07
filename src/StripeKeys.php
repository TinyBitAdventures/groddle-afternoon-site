<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Content\Site;

/**
 * The Stripe keys the console's Stripe panel keeps (Austin 2026-12-05: "On Console I should be able to add Stripe
 * test key pairs"; AdminStripe): a publishable key (pk_test_), a secret key (sk_test_, or a restricted rk_test_)
 * and the webhook signing secret (whsec_), in one option (OPTION, never autoloaded). TEST MODE ONLY for now: a
 * live key (pk_live_, sk_live_, rk_live_) is refused with LIVE, and so is anything that is not a key of the field's
 * kind.
 *
 * The secret key and the webhook secret are sealed at rest (XChaCha20-Poly1305 from sodium, or AES-256-GCM from
 * OpenSSL where sodium is off; the field's name as the additional data, so the two can't be swapped) under a key derived from wp-config.php's SECURE_AUTH_KEY (or
 * GRODDLE_SECRETS_KEY when a site defines one): a copy of the database alone does not give them away. Without either
 * constant they are stored as they are, marked "plain:", and the console says so. When the constant changes the
 * sealed values can no longer be opened: the console says the keys must be added again.
 *
 * Nothing secret leaves this class except through secret() and webhookSecret(), which only the server's calls to
 * Stripe and the webhook check use: view() is what the console sees ("sk_test_…4242" and when it was set).
 */
final class StripeKeys
{
    public const OPTION = 'groddle_stripe';

    /** The refusal for a live key, in this lane (test mode only). */
    public const LIVE = 'Live keys are not accepted yet: this site takes Stripe test keys only (pk_test_..., sk_test_...). Live payments come later.';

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

    /**
     * PURE: one key typed into the console, checked for its field: 'publishable', 'secret' or 'webhook'. Returns the
     * key, trimmed, or the reason it is refused in words.
     */
    public static function checkKey(string $field, mixed $value): string|array
    {
        $v = trim(is_string($value) ? $value : '');
        if (preg_match('/^(?:pk|sk|rk)_live_/', $v) === 1) {
            return ['error' => self::LIVE];
        }
        $ok = match ($field) {
            'publishable' => preg_match('/^pk_test_[A-Za-z0-9]{16,240}$/', $v) === 1,
            'secret' => preg_match('/^(?:sk|rk)_test_[A-Za-z0-9]{16,240}$/', $v) === 1,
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
        $want = ['publishable' => 'The publishable key starts pk_test_.', 'secret' => 'The secret key starts sk_test_ (or rk_test_ for a restricted key).', 'webhook' => 'The webhook signing secret starts whsec_.'][$field] ?? 'Not a Stripe key.';
        return ['error' => ($looks !== '' ? "That looks like {$looks}, in the wrong box. " : 'That is not a Stripe test key. ') . $want];
    }

    /**
     * PURE: what a save sends ({"publishable","secret","webhook"}; a blank field keeps the one saved), checked
     * against what is saved ($has: which of the three are saved). Returns the fields to write, or the reason in words.
     *
     * @param array<string, bool> $has
     * @return array<string, string>|string
     */
    public static function checkSave(array $in, array $has): array|string
    {
        $write = [];
        foreach (['publishable', 'secret', 'webhook'] as $field) {
            $raw = is_string($in[$field] ?? null) ? trim($in[$field]) : '';
            if ($raw === '') {
                continue;
            }
            $checked = self::checkKey($field, $raw);
            if (is_array($checked)) {
                return $checked['error'];
            }
            $write[$field] = $checked;
        }
        if ($write === []) {
            return 'Paste a key to save.';
        }
        foreach (['publishable' => 'a publishable key (pk_test_...)', 'secret' => 'a secret key (sk_test_...)'] as $field => $words) {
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

    public function publishable(): string
    {
        return (string) ($this->stored['publishable'] ?? '');
    }

    /** The secret key for the server's calls to Stripe, or '' when none is saved or it can't be opened. Never sent to a browser. */
    public function secret(): string
    {
        $s = (string) ($this->stored['secret'] ?? '');
        return $s === '' ? '' : ($this->open('secret', $s) ?? '');
    }

    /** The webhook signing secret for StripeWebhook's check, or ''. Never sent to a browser. */
    public function webhookSecret(): string
    {
        $s = (string) ($this->stored['webhook'] ?? '');
        return $s === '' ? '' : ($this->open('webhook', $s) ?? '');
    }

    /** Whether payments can start: a publishable key and a secret key that opens, both test keys. */
    public function ready(): bool
    {
        return str_starts_with($this->publishable(), 'pk_test_') && preg_match('/^(?:sk|rk)_test_/', $this->secret()) === 1;
    }

    /** Which of the three are saved (whether or not they open). @return array<string, bool> */
    public function has(): array
    {
        return [
            'publishable' => $this->publishable() !== '',
            'secret' => (string) ($this->stored['secret'] ?? '') !== '',
            'webhook' => (string) ($this->stored['webhook'] ?? '') !== '',
        ];
    }

    /**
     * What the console sees: masked keys, when each was set, whether they are sealed and open. Never a secret.
     *
     * @return array<string, mixed>
     */
    public function view(): array
    {
        $has = $this->has();
        $secretOpens = !$has['secret'] || $this->secret() !== '';
        $webhookOpens = !$has['webhook'] || $this->webhookSecret() !== '';
        $sealed = static fn (string $v): bool => str_starts_with($v, self::SEAL) || str_starts_with($v, self::GCM);
        return [
            'ready' => $this->ready(),
            'mode' => 'test',
            'publishable' => $has['publishable'] ? self::mask($this->publishable()) : null,
            'secret' => $has['secret'] ? ($this->stored['secret_mask'] ?? 'saved') : null,
            'webhook' => $has['webhook'] ? ($this->stored['webhook_mask'] ?? 'saved') : null,
            'setAt' => isset($this->stored['set_at']) ? (int) $this->stored['set_at'] : null,
            'webhookSetAt' => isset($this->stored['webhook_set_at']) ? (int) $this->stored['webhook_set_at'] : null,
            'sealed' => ($has['secret'] ? $sealed((string) $this->stored['secret']) : $this->sealing()) && (!$has['webhook'] || $sealed((string) $this->stored['webhook'])),
            'sealing' => $this->sealing(),
            'opens' => $secretOpens && $webhookOpens,
        ];
    }

    // == Writing ==

    /**
     * The option's new value after a checked save (checkSave's fields): each given field replaced, sealed; the rest
     * kept. The masks are kept beside the sealed values so the console can show them without opening anything.
     *
     * @param array<string, string> $write
     * @return array<string, mixed>
     */
    public function saved(array $write, int $now): array
    {
        $next = $this->stored;
        if (isset($write['publishable'])) {
            $next['publishable'] = $write['publishable'];
        }
        if (isset($write['secret'])) {
            $next['secret'] = $this->seal('secret', $write['secret']);
            $next['secret_mask'] = self::mask($write['secret']);
        }
        if (isset($write['webhook'])) {
            $next['webhook'] = $this->seal('webhook', $write['webhook']);
            $next['webhook_mask'] = self::mask($write['webhook']);
            $next['webhook_set_at'] = $now;
        }
        if (isset($write['publishable']) || isset($write['secret'])) {
            $next['set_at'] = $now;
        }
        return $next;
    }

    /** Writes a checked save to the site. @param array<string, string> $write */
    public function save(Site $site, array $write, int $now): self
    {
        $next = $this->saved($write, $now);
        $site->setOption(self::OPTION, (string) json_encode($next, JSON_UNESCAPED_SLASHES), 'off');
        return new self($next, $this->sealKey);
    }

    /** Removes the webhook secret alone, or every key. */
    public function remove(Site $site, bool $webhookOnly): self
    {
        if (!$webhookOnly) {
            $site->deleteOption(self::OPTION);
            return new self([], $this->sealKey);
        }
        $next = $this->stored;
        unset($next['webhook'], $next['webhook_mask'], $next['webhook_set_at']);
        $site->setOption(self::OPTION, (string) json_encode($next, JSON_UNESCAPED_SLASHES), 'off');
        return new self($next, $this->sealKey);
    }
}
