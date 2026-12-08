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
use Minn\RestError;

/**
 * A group hall's shrine (stage 2A of the group halls, lane hallshrine; all ours: Glitch kept no group
 * favor). The realtime server keeps the shrine: the group's Giant, the members' vote that picks it,
 * the group's favor with each Giant and the perks (groddle-afternoon-server group_hall_shrine.go).
 * The site checks who may ask and passes the question on, signed (RealtimeCall):
 *
 * - Reading it (Menu > Groups, the shrine's window): any member of the group.
 * - Voting: any member, one vote, changed as often as they like while the vote runs.
 * - Opening a vote for the group's Giant: the founder (the group's administrator) or an officer
 *   (Austin's default: the founder and officers decide, the Giant by the members' vote). The server
 *   allows one a week and none while one runs.
 *
 * Donations and the daily blessing are the server's own (the member stands at the shrine, on the
 * hall's street), never this site's.
 *
 *   GET  groddle/v1/halls/{gid}/shrine             {status: "ok", shrine}
 *   POST groddle/v1/halls/{gid}/shrine/vote        {giant}  {status: "voted", shrine}
 *   POST groddle/v1/halls/{gid}/shrine/vote/open            {status: "opened", shrine}
 *
 * A refusal from the server is {status: "refused", why, text} (409); 503 when it does not answer.
 * Behind the hall work's switch (HallFeatures).
 */
final readonly class HallShrine
{
    /** The eleven Giants (the game's js/shrines.js GIANT_IDS; Tii's id is ti). */
    public const GIANTS = ['alph', 'cosma', 'friendly', 'grendaline', 'humbaba', 'lem', 'mab', 'pot', 'spriggan', 'ti', 'zille'];

    public const TEXT_MEMBER = "Only the group's members can see its shrine.";
    public const TEXT_LEAD = "Only the group's administrator and officers can open a vote for its Giant.";
    public const TEXT_GIANT = 'Name one of the Giants.';
    public const TEXT_OFFLINE = "The hall's shrine can't be reached right now. Try again in a moment.";
    public const TEXT_WRONG = 'That did not work. Try again in a moment.';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/halls/{id:\d+}/shrine', policy: new Policy(Access::SignedIn))]
    public function show(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        $hall = self::forMember($this->minn->db, (int) $id, $me);
        return $this->ask('hall_shrine', ['job' => $hall['job'], 'group' => (int) $id, 'me' => $me], 'ok');
    }

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/shrine/vote', policy: new Policy(Access::SignedIn))]
    public function vote(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $giant = $request->json()['giant'] ?? null;
        if (!is_string($giant) || !in_array($giant, self::GIANTS, true)) {
            throw new RestError('groddle_hall_shrine_giant', self::TEXT_GIANT, 400);
        }
        $hall = self::forMember($this->minn->db, (int) $id, $me);
        return $this->ask('hall_vote', ['job' => $hall['job'], 'group' => (int) $id, 'voter' => $me, 'giant' => $giant], 'voted');
    }

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/shrine/vote/open', policy: new Policy(Access::SignedIn))]
    public function open(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $hall = self::forLead($this->minn->db, (int) $id, $me);
        return $this->ask('hall_vote_open', ['job' => $hall['job'], 'group' => (int) $id, 'by' => $this->nameOf($me), 'me' => $me], 'opened');
    }

    /** The group's hall, for one of its members (404 no hall, 403 not a member). */
    public static function forMember(Db $db, int $gid, int $me): array
    {
        $hall = HallSocial::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', HallSocial::TEXT_NONE, 404);
        }
        if (Groups::memberOf($db, $gid, $me) === null) {
            throw new RestError('groddle_hall_shrine_member', self::TEXT_MEMBER, 403);
        }
        return $hall;
    }

    /** The group's hall, for its founder or an officer (403 for anyone else). */
    public static function forLead(Db $db, int $gid, int $me): array
    {
        $hall = self::forMember($db, $gid, $me);
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null || $place['role'] === 'member') {
            throw new RestError('groddle_hall_shrine_lead', self::TEXT_LEAD, 403);
        }
        return $hall;
    }

    /** The realtime server's answer to $call, as {status: $ok, shrine} or a refusal. */
    private function ask(string $call, array $body, string $ok): Response
    {
        $answer = null;
        try {
            $answer = (new RealtimeCall($this->minn))->post($call, $body);
        } catch (\Throwable) {
        }
        if ($answer === null || (int) ($answer['http'] ?? 0) === 404 || (int) ($answer['http'] ?? 0) >= 500) {
            return Response::json(['status' => 'refused', 'why' => 'offline', 'text' => self::TEXT_OFFLINE], 503);
        }
        if ((int) ($answer['http'] ?? 200) >= 400 || ($answer['status'] ?? '') !== $ok || !is_array($answer['shrine'] ?? null)) {
            $text = is_string($answer['text'] ?? null) && $answer['text'] !== '' ? $answer['text'] : self::TEXT_WRONG;
            return Response::json(['status' => 'refused', 'why' => is_string($answer['why'] ?? null) ? $answer['why'] : 'server', 'text' => $text], 409);
        }
        $shrine = $answer['shrine'];
        // The tally is an object of Giants; an empty one decodes to [] here and goes back out as {}.
        if (is_array($shrine['vote'] ?? null) && ($shrine['vote']['tally'] ?? null) === []) {
            $shrine['vote']['tally'] = new \stdClass();
        }
        return Response::json(['status' => $ok, 'shrine' => $shrine]);
    }

    private function nameOf(int $id): string
    {
        return (new Characters($this->minn->db))->namesOf([$id])[$id] ?? Groups::UNNAMED_PLAYER;
    }

    private function me(): int
    {
        return $this->minn->reader->userId;
    }
}
