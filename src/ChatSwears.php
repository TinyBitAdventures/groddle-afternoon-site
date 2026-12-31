<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Content\Users;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * "Swear words in chat" (I922, Austin 2026-12-30: "for your own screen only, starting off"), the account's own
 * setting: a player who has it on is sent ordinary swearing in the game's chat as it was typed. Which words may show
 * is the realtime server's to say (groddle-afternoon-server swears.go): slurs, hate and anything about minors stay
 * covered for everybody, and nothing this site keeps, shows or logs changes.
 *
 *   GET groddle/v1/account/swears          {"on": false}
 *   PUT groddle/v1/account/swears {"on"}   {"on": true, "live": true}   live: the realtime server took it now
 *
 * Kept in user meta groddle_chat_swears ("1" on) for every character of the login, as Appear offline is
 * (PresenceSetting). Every realtime ticket of the game's carries it (RealtimeTicket "swears"), and a change is told
 * to the server at once (its signed chat_swears). Signed in only; the user is the caller, never read from the request.
 */
final readonly class ChatSwears
{
    public const META = 'groddle_chat_swears';

    public function __construct(private Seams $minn)
    {
    }

    /** Whether a character (or their login) asked to see ordinary swearing. */
    public static function on(\Minn\Db $db, int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $users = new Users($db);
        $val = $users->meta($id, self::META);
        if ($val !== null) {
            return (string) $val === '1';
        }
        try {
            $login = (new Logins($db))->loginOf($id);
        } catch (\Throwable) {
            return false;
        }
        return $login > 0 && $login !== $id && (string) ($users->meta($login, self::META) ?? '') === '1';
    }

    #[Route(Method::Get, '/groddle/v1/account/swears', policy: new Policy(Access::SignedIn))]
    public function get(Request $request): Response
    {
        return self::private(Response::json(['on' => self::on($this->minn->db, $this->me())]));
    }

    #[Route(Method::Put, '/groddle/v1/account/swears', policy: new Policy(Access::SignedIn))]
    public function put(Request $request): Response
    {
        $me = $this->me();
        $on = $request->json()['on'] ?? null;
        if (!is_bool($on)) {
            throw new RestError('groddle_swears_bad', 'Say on or off.', 400);
        }
        $ids = [$me];
        try {
            $sibs = (new Logins($this->minn->db))->siblings($me);
            if ($sibs !== []) {
                $ids = array_values(array_unique([$me, ...array_map(intval(...), $sibs)]));
            }
        } catch (\Throwable) {
            // Minimal fixtures without the character_logins table: the caller only.
        }
        $users = new Users($this->minn->db);
        $rt = new RealtimeCall($this->minn);
        $live = false;
        foreach ($ids as $id) {
            $users->setMeta($id, self::META, $on ? '1' : '0');
            $answer = $rt->post('chat_swears', ['player' => $id, 'on' => $on]);
            if ($id === $me) {
                $live = in_array($answer['status'] ?? null, ['ok', 'offline'], true);
            }
        }
        return self::private(Response::json(['on' => $on, 'live' => $live]));
    }

    private function me(): int
    {
        $user = $this->minn->user();
        if ($user === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        return $user->id;
    }

    private static function private(Response $r): Response
    {
        return $r->withHeader('Cache-Control', 'private, no-store');
    }
}
