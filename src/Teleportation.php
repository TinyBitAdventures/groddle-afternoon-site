<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Json;
use Minn\RestError;

/**
 * groddle/v1/teleportation: the Teleportation rank the multiplayer save has
 * learned, signed with the realtime secret (RealtimeTicket::sign), so the
 * realtime server (summon.go) takes a summons' Teleportation V from the save
 * and never from the summoner's game (lane tphard, Austin 2026-12-09). GSJS
 * players/inc_teleportation.js teleportation_get_max_summons 969-976: two
 * summonses a game day with teleportation_5, none without.
 *
 * Token: {k: "teleportation", sub, r: 0-5, iat, exp}.
 * REST rules: signed in, the cookie with its nonce; the caller only.
 */
final readonly class Teleportation
{
    /** Seconds a token is good for (the game asks again before a summons once it is old). */
    public const TTL = 900;

    /** inc_data_skills.js teleportation_1..5. */
    public const RANKS = ['teleportation_1' => 1, 'teleportation_2' => 2, 'teleportation_3' => 3, 'teleportation_4' => 4, 'teleportation_5' => 5];

    public function __construct(private Seams $minn)
    {
    }

    /** The caller's rank and the token over it. */
    #[Route(Method::Get, '/groddle/v1/teleportation', policy: new Policy(Access::SignedIn))]
    public function mine(Request $request): Response
    {
        $me = $this->minn->reader->userId;
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null) {
            throw new RestError('groddle_realtime_off', 'Playing with others is not set up on this site.', 503);
        }
        $rank = self::fromSave($this->minn->db, $me);
        $now = time();
        $payload = ['k' => 'teleportation', 'sub' => $me, 'r' => $rank, 'iat' => $now, 'exp' => $now + self::TTL];
        return Response::json(['rank' => $rank, 'watch' => ['token' => RealtimeTicket::sign($payload, $secret), 'expiresIn' => self::TTL]]);
    }

    /** The highest Teleportation rank a multiplayer save has learned (playerState.systems.skills.learned), 0 for none. */
    public static function fromSave(Db $db, int $id): int
    {
        $stored = $db->value('SELECT data FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [$id]);
        if (!is_string($stored) || $stored === '') {
            return 0;
        }
        $save = Json::decode($stored, or: null);
        $state = is_array($save) && is_string($save['entries']['playerState'] ?? null) ? Json::decode($save['entries']['playerState'], or: null) : null;
        $learned = is_array($state) ? ($state['systems']['skills']['learned'] ?? []) : [];
        $rank = 0;
        if (is_array($learned)) {
            foreach (self::RANKS as $skill => $r) {
                if (in_array($skill, $learned, true)) {
                    $rank = max($rank, $r);
                }
            }
        }
        return $rank;
    }
}
