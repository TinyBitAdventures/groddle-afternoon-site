<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Http;
use Minn\Http\Outbound;

/**
 * Purges pages from the host's page cache after a change that must show at once (the Contribute ledger's
 * gifts and costs, AdminContribute). On Kinsta, nginx keeps a page for visitors whatever its Cache-Control
 * says (checked 2026-12-03: /contribute/, /community/ and /players/ answer x-kinsta-cache HIT, no-cache or
 * not), so a page drawn from the database shows a change only once its copy is purged. This asks Kinsta's own
 * purge endpoint exactly as Kinsta's must-use plugin does for a post (kinsta-mu-plugins cache/class-cache-purge.php
 * send_cache_purge_request: a form POST to https://localhost/kinsta-clear-cache/v2/immediate, each address
 * without its scheme under a "single|<key>" name, the certificate not checked since it is the host's own
 * localhost). Elsewhere (groddle.localhost, a test) there is no such cache and nothing is sent.
 *
 * The engine's $minn->http is bound to the hosts minn.json asks for and always checks certificates, so the
 * purge goes through a client of its own, to that one fixed address.
 */
final class PageCache
{
    public const KINSTA_PURGE = 'https://localhost/kinsta-clear-cache/v2/immediate';

    /** The file Kinsta installs in every site's webroot: its page cache is in front of this site. */
    public const KINSTA_PLUGIN = 'wp-content/mu-plugins/kinsta-mu-plugins.php';

    /** Whether the host's page cache is in front of this site (Kinsta's plugin in the webroot). */
    public static function present(?string $webroot = null): bool
    {
        $webroot ??= defined('ABSPATH') ? (string) ABSPATH : '';
        return $webroot !== '' && is_file(rtrim($webroot, '/') . '/' . self::KINSTA_PLUGIN);
    }

    /**
     * PURE: the purge request's form fields for paths on the site's home: {"single|<key>": "host/path/"}.
     *
     * @param array<string, string> $paths key => path ('contribute' => '/contribute/')
     * @return array<string, string>
     */
    public static function kinstaForm(string $home, array $paths): array
    {
        $host = rtrim((string) preg_replace('#^https?://#i', '', $home), '/');
        $form = [];
        foreach ($paths as $key => $path) {
            $form['single|' . $key] = $host . '/' . ltrim($path, '/');
        }
        return $form;
    }

    /**
     * Purges those paths: 'purged', 'failed' (the endpoint did not take it; the page shows the change when its
     * copy expires), or 'none' (no page cache here).
     *
     * @param array<string, string> $paths
     */
    public static function purge(string $home, array $paths, ?string $webroot = null, ?Http $http = null): string
    {
        if (!self::present($webroot) || $home === '' || $paths === []) {
            return 'none';
        }
        try {
            $reply = ($http ?? new Http())->send(new Outbound(
                'POST',
                self::KINSTA_PURGE,
                ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query(self::kinstaForm($home, $paths)),
                timeout: 5.0,
                redirects: 0,
                verifySsl: false,
                connectTimeout: 3.0,
            ));
            return $reply->code >= 200 && $reply->code < 300 ? 'purged' : 'failed';
        } catch (\Throwable) {
            return 'failed';
        }
    }
}
