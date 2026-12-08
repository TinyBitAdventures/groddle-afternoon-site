<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;

/**
 * The site's signed calls to the realtime server (groddle-afternoon-server
 * teleport.go and admin.go): POST <server>/ws?call=<name>, the body JSON,
 * signed as the server signs its own ledger calls (ServiceCall) over the
 * route /realtime/v1/<name>. Where the server is: TeleportPlace::serviceUrl
 * (option groddle_realtime_service_url, else the socket's host, else this
 * host's 127.0.0.1:8793). The URL must be in minn.json needs.http.
 *
 * QA override (lane hallux): a lane's own realtime server on 127.0.0.1:8890 can take the site's calls
 * (hall_open, hall_note, group_invite...) for a two-player check: `wp option update
 * groddle_realtime_service_url http://127.0.0.1:8890/ws` on groddle.localhost, and delete the option
 * afterwards (every lane's site calls go there while it is set). 8890 is the one QA port needs.http grants.
 */
final readonly class RealtimeCall
{
    /** How long the site waits for the realtime server. */
    public const TIMEOUT = 3.0;

    /** The most of an answer the site reads (health asks for more: AdminConsole::HEALTH_BYTES). */
    public const MAX_BYTES = 262144;

    public function __construct(private Seams $minn)
    {
    }

    /**
     * The server's answer (its JSON, with "http" the status code; at most $maxBytes of it), or null
     * when there is no secret or the server did not answer.
     *
     * @return array<string, mixed>|null
     */
    public function post(string $call, array $body, float $timeout = self::TIMEOUT, int $maxBytes = self::MAX_BYTES): ?array
    {
        if (preg_match('/^[a-z][a-z_]{0,15}$/', $call) !== 1) {
            return null;
        }
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null) {
            return null;
        }
        $json = json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $named = $this->minn->site->option('groddle_realtime_service_url');
        $url = TeleportPlace::serviceUrl(is_string($named) ? $named : null, RealtimeTicket::socketUrl());
        $loopback = TeleportPlace::loopbackHost($url);
        try {
            $reply = $this->minn->http->post($url, body: $json, query: ['call' => $call], headers: [
                'Content-Type' => 'application/json',
                'X-Groddle-Service' => ServiceCall::sign('POST', '/realtime/v1/' . $call, time(), bin2hex(random_bytes(8)), $json, $secret),
            ], timeout: $timeout, redirects: 0, private: $loopback === null ? [] : [$loopback], maxBytes: $maxBytes);
        } catch (\Throwable) {
            return null;
        }
        $answer = json_decode($reply->body, true);
        if (!is_array($answer)) {
            return null;
        }
        return $answer + ['http' => $reply->code];
    }
}
