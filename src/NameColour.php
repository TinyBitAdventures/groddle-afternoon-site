<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
use Minn\Content\Users;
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
 * The colour of a player's name in chat, picked by them (I1309, Austin 2026-12-30): one of the six the
 * chat already uses, or none, when the game picks one by player id as before (its js/name-colours.js,
 * whose NAME_PALETTE the numbers 0 to 5 point into). No colour is kept for the team.
 *
 *   GET groddle/v1/name-colours                  {"picks": {"7": 3, ...}, "mine": 3|null, "team": [1]}
 *   PUT groddle/v1/account/name-colour {"c": 3}  {"c": 3, "live": true}   null: the game's own choice again
 *
 * team: the characters who run the game (their account is an administrator's), whose names wear a small Team
 * mark in chat (I1008, Austin 2026-12-30). Only this answer says so: no line, name or picked colour can.
 *
 * Signed in only. The player is the caller, never read from the request; anything but a whole number
 * from 0 to 5, or null, is refused. Kept in user meta groddle_name_colour. The realtime server is told
 * at once (its signed name_colour), so everybody online sees it; a game or a chat page asks for all the
 * picks when it opens.
 */
final readonly class NameColour
{
    public const META = 'groddle_name_colour';
    public const BADGE_META = 'groddle_team_badge';
    /** Default custom badge labels for specific team accounts (Austin = user 1: Dev). */
    public const DEFAULT_BADGES = [1 => 'Dev'];

    /** How many colours there are (the game's NAME_PALETTE). */
    public const COLOURS = 6;

    /** Changes one player may make in WINDOW seconds (each is told to everybody online). */
    public const LIMIT = 12;
    public const WINDOW = 60;

    public function __construct(private Seams $minn)
    {
    }

    /** Whether $c is one of the six, or null for the game's own choice. */
    public static function valid(mixed $c): bool
    {
        return $c === null || (is_int($c) && $c >= 0 && $c < self::COLOURS);
    }

    /** Every pick: player => 0 to 5. @return array<int, int> */
    public static function picks(Db $db): array
    {
        $out = [];
        foreach ($db->rows('SELECT m.user_id, m.meta_value FROM ' . $db->table('usermeta') . ' m JOIN ' . $db->table(Characters::TABLE) . ' c ON c.user_id = m.user_id WHERE m.meta_key = ?', [self::META]) as $r) {
            if (preg_match('/^[0-5]$/', (string) $r['meta_value']) === 1) {
                $out[(int) $r['user_id']] = (int) $r['meta_value'];
            }
        }
        return $out;
    }

    /** The team's characters. @return list<int> */
    public static function team(Db $db): array
    {
        $caps = Capabilities::fromDb($db);
        $ids = array_map(static fn (array $r): int => (int) $r['user_id'], $db->rows('SELECT m.user_id FROM ' . $db->table('usermeta') . ' m JOIN ' . $db->table(Characters::TABLE) . ' c ON c.user_id = m.user_id WHERE m.meta_key = ? AND m.meta_value LIKE ? ORDER BY m.user_id ASC', [$db->table('capabilities'), '%administrator%']));
        return array_values(array_filter($ids, static fn (int $id): bool => $caps->can($id, 'manage_options')));
    }

    /** Custom badge labels for team characters (user_id => label, e.g. 1 => 'Dev'). @param ?list<int> $ids @return array<int, string> */
    public static function teamLabels(Db $db, ?array $ids = null): array
    {
        $team = $ids ?? self::team($db);
        if ($team === []) {
            return [];
        }
        $meta = [];
        $ph = implode(',', array_fill(0, count($team), '?'));
        foreach ($db->rows('SELECT user_id, meta_value FROM ' . $db->table('usermeta') . ' WHERE meta_key = ? AND user_id IN (' . $ph . ')', array_merge([self::BADGE_META], $team)) as $r) {
            $v = trim((string) $r['meta_value']);
            if ($v !== '') {
                $meta[(int) $r['user_id']] = mb_substr($v, 0, 20);
            }
        }
        $out = [];
        foreach ($team as $id) {
            if (isset($meta[$id])) {
                $out[$id] = $meta[$id];
            } elseif (isset(self::DEFAULT_BADGES[$id])) {
                $out[$id] = self::DEFAULT_BADGES[$id];
            }
        }
        return $out;
    }

    #[Route(Method::Get, '/groddle/v1/name-colours', policy: new Policy(Access::SignedIn))]
    public function all(Request $request): Response
    {
        $picks = self::picks($this->minn->db);
        $team = self::team($this->minn->db);
        return self::private(Response::json([
            'picks' => (object) $picks,
            'mine' => $picks[$this->me()] ?? null,
            'team' => $team,
            'teamLabels' => (object) self::teamLabels($this->minn->db, $team),
        ]));
    }

    #[Route(Method::Put, '/groddle/v1/account/name-colour', policy: new Policy(Access::SignedIn))]
    public function put(Request $request): Response
    {
        $me = $this->me();
        $body = $request->json();
        $c = $body['c'] ?? null;
        if (!array_key_exists('c', $body) || !self::valid($c)) {
            throw new RestError('groddle_name_colour_bad', 'Pick one of the six colours.', 400);
        }
        $db = $this->minn->db;
        if ($db->value('SELECT 1 FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$me]) === null) {
            throw new RestError('groddle_name_colour_not_player', 'Make a character in the game first.', 403);
        }
        $throttle = new Throttle($db, 'groddle-afternoon.name-colour', self::LIMIT, self::WINDOW);
        if ($throttle->retryAfter((string) $me) !== null || $throttle->hit((string) $me) > self::LIMIT) {
            throw new RestError('groddle_name_colour_slow', 'That is a lot of changes at once. Wait a minute, then try again.', 429);
        }
        $users = new Users($db);
        if ($c === null) {
            $users->deleteMeta($me, self::META);
        } else {
            $users->setMeta($me, self::META, (string) $c);
        }
        $answer = (new RealtimeCall($this->minn))->post('name_colour', ['player' => $me, 'c' => $c]);
        return self::private(Response::json(['c' => $c, 'live' => ($answer['status'] ?? null) === 'ok']));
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
