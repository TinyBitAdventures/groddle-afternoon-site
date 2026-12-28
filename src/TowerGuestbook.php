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
 * A Tower's guestbook (ours, Austin 2026-12-28: the Group Hall's, I414, for a player's Tower; Glitch had none).
 * It lies on its stand on the Tower's ground floor (the game's js/features/tower-guestbook-feature.js). The lines
 * and their limits are GuestbookPages, the same as a hall's; the Tower's owner has the part of the hall's
 * administrator and officers.
 *
 *   GET    groddle/v1/homes/{owner}/tower/guestbook               Book
 *   POST   groddle/v1/homes/{owner}/tower/guestbook               {"text"}  201 Book | 409 (signed today already)
 *   PUT    groddle/v1/homes/{owner}/tower/guestbook/seen          {"page"}  {new} (the owner: the lines they have looked at)
 *   DELETE groddle/v1/homes/{owner}/tower/guestbook/{page}        Book
 *   POST   groddle/v1/homes/{owner}/tower/guestbook/{page}/report {"why"}   201 {status: reported, ticket} | 200 {status: already}
 *
 *   Book: {owner: {id, name}, member, lead, new, max, sign: {ok, text}, pages: [Page]} newest first
 *         (member and lead: the caller is the owner; Page as HallGuestbook's)
 *
 * Reading: whoever may walk into that Tower. Glitch's Tower was a public home (locations/tower.js 2-22), so
 * that is anyone who may visit the home street (HomeStreet::guest: not blocked by its owner, neither in the
 * tutorial), while the owner's stored save has a built Tower.
 * Signing: whoever may read it, by a hall's rules (GuestbookPages::refusal), the owner's blocks counting for
 * every character of a login. Removing: the owner any line, a writer their own.
 */
final readonly class TowerGuestbook
{
    public const TABLE = 'groddle_tower_guestbook';
    public const SEEN = 'groddle_tower_guestbook_seen';
    public const REPORTS = 'groddle_tower_guestbook_reports';

    public const TEXT_NONE = 'Could not find their Tower.';
    public const TEXT_REMOVE = "Only the Tower's owner can remove another visitor's line.";

    private const PATH = '/groddle/v1/homes/{id:\d+}/tower/guestbook';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, self::PATH, policy: new Policy(Access::SignedIn))]
    public function show(Request $request, string $id): Response
    {
        $me = $this->me();
        return $this->book($this->owner($id, $me), $me);
    }

    #[Route(Method::Post, self::PATH, policy: new Policy(Access::SignedIn))]
    public function signRoute(Request $request, string $id): Response
    {
        $me = $this->me();
        Logins::guard($request, $me);
        $owner = $this->owner($id, $me);
        $now = time();
        $this->pages()->sign($owner, $me, $request->json()['text'] ?? null, $now, $this->refusal($owner, $me, $now));
        return $this->book($owner, $me, 201);
    }

    #[Route(Method::Put, self::PATH . '/seen', policy: new Policy(Access::SignedIn))]
    public function seenRoute(Request $request, string $id): Response
    {
        $me = $this->me();
        Logins::guard($request, $me);
        $page = $request->json()['page'] ?? null;
        if (!is_int($page) || $page < 0) {
            throw new RestError('groddle_guestbook_invalid', GuestbookPages::TEXT_MISSING, 400);
        }
        $owner = $this->owner($id, $me);
        if ($owner !== $me) {
            return Response::json(['new' => 0]);
        }
        $this->pages()->see($owner, $me, $page);
        return Response::json(['new' => $this->pages()->fresh($owner, $me)]);
    }

    #[Route(Method::Delete, self::PATH . '/{page:\d+}', policy: new Policy(Access::SignedIn))]
    public function removeRoute(Request $request, string $id, string $page): Response
    {
        $me = $this->me();
        Logins::guard($request, $me);
        $owner = $this->owner($id, $me);
        $this->pages()->remove($owner, $me, $owner === $me, (int) $page, self::TEXT_REMOVE);
        return $this->book($owner, $me);
    }

    #[Route(Method::Post, self::PATH . '/{page:\d+}/report', policy: new Policy(Access::SignedIn))]
    public function report(Request $request, string $id, string $page): Response
    {
        $me = $this->me();
        Logins::guard($request, $me);
        $owner = $this->owner($id, $me);
        $name = self::nameOf($this->minn->db, $owner);
        $a = $this->pages()->report($owner, $me, (int) $page, $request->json()['why'] ?? '', time(), "{$name}'s Tower", "Tower of: {$name} (player {$owner})", 'tower-guestbook');
        return Response::json($a, $a['status'] === 'reported' ? 201 : 200);
    }

    /**
     * What a home's answer says of its Tower's book (HomeStreet::street, whose caller may visit): how many new
     * lines its owner has; null without a built Tower.
     *
     * @return array{new: int}|null
     */
    public static function card(Db $db, int $owner, int $me, ?object $state): ?array
    {
        if (HomeStreet::towerFloors($state) < 1) {
            return null;
        }
        return ['new' => $owner === $me ? (new GuestbookPages($db, self::TABLE, self::SEEN, self::REPORTS, 'owner_id'))->fresh($owner, $me) : 0];
    }

    /** The Tower's owner, when this player may walk into it; refused otherwise. */
    private function owner(string $id, int $me): int
    {
        $owner = (int) $id;
        if (HomeStreet::towerFloors(HomeStreet::guest($this->minn->db, $owner, $me)) < 1) {
            throw new RestError('groddle_tower_none', self::TEXT_NONE, 404);
        }
        return $owner;
    }

    private function book(int $owner, int $me, int $status = 200): Response
    {
        $mine = $owner === $me;
        return Response::json(['owner' => ['id' => $owner, 'name' => self::nameOf($this->minn->db, $owner)], 'member' => $mine, 'lead' => $mine,
            ...$this->pages()->book($owner, $me, $mine, $mine, $this->refusal($owner, $me, time()))], $status);
    }

    private function refusal(int $owner, int $me, int $now): ?array
    {
        $db = $this->minn->db;
        return $this->pages()->refusal($owner, $me, $now, static fn (array $mine): bool => $db->value('SELECT 1 FROM ' . $db->table(Buddies::IGNORES) . ' WHERE user_id = ? AND ignored_id IN (?) LIMIT 1', [$owner, $mine]) !== null);
    }

    private function pages(): GuestbookPages
    {
        return new GuestbookPages($this->minn->db, self::TABLE, self::SEEN, self::REPORTS, 'owner_id');
    }

    private static function nameOf(Db $db, int $id): string
    {
        return (new Characters($db))->namesOf([$id])[$id] ?? Groups::UNNAMED_PLAYER;
    }

    private function me(): int
    {
        return $this->minn->reader->userId;
    }
}
