<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Content\Site;
use Minn\Extension\Seams;
use Minn\Mail\Composer;
use Minn\Mail\Draft;
use Minn\Mail\MailHeaders;
use Minn\Mail\MailLog;
use Minn\Mail\MailSettings;
use Minn\Mail\Smtp;
use Minn\Runtime\Runtime;
use RuntimeException;
use Throwable;

/**
 * Sends one of the site's HTML emails from any route, with or without the WordPress layer (Austin 2026-12-06: "let's
 * just handle sending emails from Groddle itself without a webhook"). It follows the engine's own Mailer
 * (Minn\Mail\Mailer::send): when the layer is loaded (the groddle/v1 REST routes, so the Stripe webhook) the email
 * goes through wp_mail, as the account emails do (Accounts::mail: its filters, an SMTP plugin); on a public page an
 * extension route answers without the layer (MINN_WP_API 'auto': the support thanks page) it goes out on the site's
 * own transport, the minn_mail option (smtp, log, or PHP mail() when unset), composed by the engine's Composer as
 * HTML. The engine's Mailer only sends plain text there, so the HTML message is put together here from its public
 * parts (Draft, Composer, Smtp, MailLog), as Mailer::viaSmtp and ::viaMail do.
 *
 * A send that fails throws a RuntimeException whose message says why in words that carry no address and no secret.
 */
final class SiteMail
{
    /** Whether wp_mail answers in this request (the WordPress layer is loaded). */
    public static function layerLoaded(): bool
    {
        return Runtime::booted() && function_exists('wp_mail');
    }

    /**
     * Sends an HTML email (headers as PlayerMail writes them: Content-Type, From); true once it is accepted.
     *
     * @param list<string> $headers
     * @throws RuntimeException when it is not sent (the reason, never the address)
     */
    public static function send(Seams $minn, string $to, string $subject, string $html, array $headers): bool
    {
        if (self::layerLoaded()) {
            if (!$minn->accounts()->mail($to, $subject, $html, $headers)) {
                throw new RuntimeException('wp_mail did not take it');
            }
            return true;
        }
        return self::direct($minn->site, $to, $subject, $html, $headers);
    }

    /**
     * Sends through the site's own transport (minn_mail), never wp_mail.
     *
     * @param list<string> $headers
     * @throws RuntimeException when it is not sent
     */
    public static function direct(Site $site, string $to, string $subject, string $html, array $headers): bool
    {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('the address is not valid');
        }
        $settings = MailSettings::fromSite($site);
        $parsed = MailHeaders::parse($headers);
        $from = (string) ($parsed->fromEmail ?? '') ?: $settings->fromEmail;
        $fromName = (string) ($parsed->fromName ?? '') ?: $settings->fromName;
        try {
            $sent = match ($settings->transport) {
                'smtp' => (new Smtp($settings))->sendRaw($from, [$to], self::compose('smtp', $from, $fromName, $to, $subject, $html)['message']),
                'log' => MailLog::write(MailLog::forSite(), $from, $fromName, [$to], $subject, $html),
                default => self::viaMail($from, $fromName, $to, $subject, $html),
            };
        } catch (Throwable $e) {
            throw new RuntimeException('the ' . $settings->transport . ' transport failed (' . (new \ReflectionClass($e))->getShortName() . ')');
        }
        if (!$sent) {
            throw new RuntimeException(match ($settings->transport) {
                'smtp' => 'the SMTP server could not be reached or did not take it',
                'log' => 'the mail log could not be written',
                default => 'PHP mail() did not take it',
            });
        }
        return true;
    }

    /**
     * PURE but for the date and the message id: an HTML message as the engine's Composer writes it for a transport
     * ('smtp' or 'mail'): the headers (no To or Subject for 'mail', which takes them as arguments) and the body.
     *
     * @return array{subject: string, headers: string, body: string, message: string}
     */
    public static function compose(string $transport, string $from, string $fromName, string $to, string $subject, string $html): array
    {
        $draft = new Draft($transport, "\r\n", 'UTF-8', 'text/html', '8bit', $subject, $html, '', '', $from, $fromName, [[$to, '']], [], [], [], '', '', null, '', '', [], []);
        $id = bin2hex(random_bytes(16));
        $body = Composer::body($draft, $id);
        $head = Composer::headers($draft, $id, (string) (gethostname() ?: 'localhost'), $body['encoding']);
        return ['subject' => $draft->encodeHeader(Composer::secure($subject)), 'headers' => $head, 'body' => $body['body'], 'message' => $head . "\r\n" . $body['body']];
    }

    private static function viaMail(string $from, string $fromName, string $to, string $subject, string $html): bool
    {
        $m = self::compose('mail', $from, $fromName, $to, $subject, $html);
        return mail($to, $m['subject'], $m['body'], rtrim($m['headers']));
    }
}
