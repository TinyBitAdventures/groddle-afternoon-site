<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
use Minn\Db;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * groddle/v1/realtime: a short-lived ticket the game hands the realtime
 * server (groddle-afternoon-server, Go) when it opens the /ws socket. The ticket names the
 * signed-in player and expires in a minute; the server checks its HMAC with
 * the secret both sides read and never asks Minn who someone is.
 *
 * The secret is the GRODDLE_REALTIME_SECRET constant, else the file the
 * groddle_realtime_secret_file option names, else realtime.secret beside
 * the webroot. With none of them the route answers 503 and the game plays
 * on without other players.
 *
 * Where the socket is: /ws on the site's own host, unless the
 * GRODDLE_REALTIME_URL constant names the realtime server's own address
 * (wss://play.example.com/ws, for a server on another host than the site;
 * that server then needs the site's host in its -origins). The answer's
 * url carries it; path stays /ws for pages that only know path.
 *
 * Ticket: base64url(JSON payload) "." base64url(HMAC-SHA256(secret, payload part)).
 *
 * A game ticket carries "swears" when the account asked to see ordinary swearing in chat (ChatSwears).
 * Every ticket carries "off", the account's "Appear offline" (PresenceSetting),
 * and "cone" for a player under the chat cone of silence (Groups, G480).
 * A body {"via":"web"} asks for the website's ticket (the /chat/ page,
 * Austin 2026-11-04): "via":"web" opens a light socket beside the game's
 * (groddle-afternoon-server web.go), never replacing it.
 *
 * "acct" is the character's login (Logins::loginOf; its own id for a first
 * character): the server lets one character of a login play at a time (a
 * second one closes the first with 4012) and refuses every character of a
 * banned login. A page that names another character than the signed-in one
 * (X-Groddle-Character, Logins::guard) gets 409 character_changed.
 *
 * "lvl" is the level the character's ledger has credited (ledgerLevel): the
 * server credits a currants quoin at no more than the quoin multiplier that
 * level's imagination could have bought (groddle-afternoon-server quoins.go
 * quoinMultCeiling), whatever the game reports.
 */
final readonly class RealtimeTicket
{
    /** Seconds a ticket stays good for opening a socket. */
    public const TTL = 60;

    public function __construct(private Seams $minn)
    {
    }

    /** A fresh ticket for the signed-in player. */
    #[Route(Method::Post, '/groddle/v1/realtime', policy: new Policy(Access::SignedIn))]
    public function ticket(Request $request): Response
    {
        Logins::guard($request, (int) $this->minn->reader->userId); // 409 character_changed from a page of another character
        $user = $this->minn->user();
        $secret = $this->secret();
        if ($user === null) {
            throw new RestError('groddle_realtime_signed_out', 'Sign in to play with others.', 401);
        }
        if ($secret === null) {
            throw new RestError('groddle_realtime_off', 'Playing with others is not set up on this site.', 503);
        }
        // A suspended account (the administrators' console, AdminConsole) gets no ticket; the server refuses it too.
        if (AdminConsole::banned($this->minn->db, $user->id) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        // Deleted in another window (Logins): no way back in from this one.
        (new Logins($this->minn->db))->refuseRetired($user->id);
        // Online play needs a character: an account made outside the game takes its display name (Characters::claimOwnName).
        (new Characters($this->minn->db))->claimOwnName($user);
        $now = time();
        $payload = [
            'sub' => $user->id,
            'name' => (new Characters($this->minn->db))->nameOf($user),
            'iat' => $now,
            'exp' => $now + self::TTL,
            'jti' => bin2hex(random_bytes(8)),
            // The login the character belongs to (Logins): one character of a login plays at a time, and a ban covers the login.
            'acct' => (new Logins($this->minn->db))->loginOf($user->id),
        ];
        // Privacy-safe salted subnet hash + coarse region for moderation household/stranger checks.
        PlayerNet::record($this->minn, $user->id, (int) $payload['acct'], $request);
        $body = $request->body === '' ? [] : $request->json();
        if (is_array($body) && ($body['via'] ?? null) === 'web') {
            $payload['via'] = 'web';
        }
        if (PresenceSetting::off($this->minn->db, $user->id)) {
            $payload['off'] = true;
        }
        // The game's own chat only: the website's /chat/ stays covered (ChatSwears).
        if (!isset($payload['via']) && ChatSwears::on($this->minn->db, $user->id)) {
            $payload['swears'] = true;
        }
        // The chat cone of silence holds in Local chat too (main.js doLocalChat 1708-1710), which needs no groups list.
        if (in_array('chat', (new Groups($this->minn))->cones($user->id), true)) {
            $payload['cone'] = true;
        }
        // A moderator's restrictions that stand now (Moderation: silence, IM pause), so they hold from the first frame.
        $mod = Moderation::claim($this->minn->db, $user->id);
        if ($mod !== null) {
            $payload['mod'] = $mod;
        }
        // The level the ledger has credited (lvl): the server holds a reported quoin multiplier to what that level could have bought.
        $payload['lvl'] = self::ledgerLevel($this->minn->db, $user->id);
        // A site administrator (the character's own user or its login): the birthday party's radio lock (birthday.go mayLock).
        $caps = Capabilities::fromDb($this->minn->db);
        if ($caps->can($user->id, 'manage_options') || ($payload['acct'] !== $user->id && $caps->can((int) $payload['acct'], 'manage_options'))) {
            $payload['adm'] = true;
        }
        // The team (Team::is): the team's /code seat.
        if (Team::is($this->minn->db, $user->id)) {
            $payload['team'] = true;
        }
        // The Testers' Lab (ReportCredits, TesterLab): 5-tier progression ladder (>25, 100, 250, 500, 1000 points; admins are Tier 5; linked alts inherit main's tier via #1374).
        $tier = !empty($payload['adm']) ? 5 : TesterLab::tierOf($this->minn->db, $user->id);
        if ($tier >= 1) {
            $payload['lab'] = true;
            $payload['labTier'] = $tier;
        }
        $answer = ['ticket' => self::sign($payload, $secret), 'expiresIn' => self::TTL, 'path' => '/ws'];
        $url = self::socketUrl();
        if ($url !== null) {
            $answer['url'] = $url;
        }
        return Response::json($answer);
    }

    /**
     * The GRODDLE_REALTIME_URL constant when it is a ws:// or wss:// address
     * with a host and no credentials or fragment, else null (the page's own /ws).
     */
    public static function socketUrl(): ?string
    {
        if (!defined('GRODDLE_REALTIME_URL')) {
            return null;
        }
        $value = trim((string) constant('GRODDLE_REALTIME_URL'));
        $parts = parse_url($value);
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['ws', 'wss'], true) || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }
        return $value;
    }

    /**
     * The level the character's ledger has credited (Ledger CREDITED, kind
     * level: set from the save on its first checked write and moved on as
     * the xp reaches each level, LedgerMath::credits), 1 for a character
     * with no checked save yet.
     */
    public static function ledgerLevel(Db $db, int $user): int
    {
        $n = $db->value('SELECT n FROM ' . $db->table(Ledger::CREDITED) . " WHERE user_id = ? AND kind = 'level' AND ref = 'level'", [$user]);
        return max(1, min(60, (int) ($n ?? 1)));
    }

    /** Signs a payload into a ticket. */
    public static function sign(array $payload, string $secret): string
    {
        $body = self::b64(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return $body . '.' . self::b64(hash_hmac('sha256', $body, $secret, true));
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** The shared secret, or null when this site has none (at least 32 bytes counts). Buddies signs with it too. */
    public function secret(): ?string
    {
        if (defined('GRODDLE_REALTIME_SECRET')) {
            $value = (string) constant('GRODDLE_REALTIME_SECRET');
            return strlen($value) >= 32 ? $value : null;
        }
        $named = trim((string) ($this->minn->site->option('groddle_realtime_secret_file') ?? ''));
        $file = $named !== '' ? $named : (defined('ABSPATH') ? dirname(rtrim(ABSPATH, '/')) . '/realtime.secret' : '');
        if ($file === '' || !is_file($file) || !is_readable($file)) {
            return null;
        }
        $value = trim((string) file_get_contents($file));
        return strlen($value) >= 32 ? $value : null;
    }
}
