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
 * A Group Hall's guestbook (I414, ours: Glitch had none). A visitor signs one line a day; the book
 * lies on its stand in the Hall Room and opens at the hall's front too (the game's
 * js/features/hall-guestbook-feature.js).
 *
 *   GET    groddle/v1/halls/{group}/guestbook               Book
 *   POST   groddle/v1/halls/{group}/guestbook               {"text"}  201 Book | 409 (signed today already)
 *   PUT    groddle/v1/halls/{group}/guestbook/seen          {"page"}  {new} (members: the pages they have looked at)
 *   DELETE groddle/v1/halls/{group}/guestbook/{page}        Book
 *   POST   groddle/v1/halls/{group}/guestbook/{page}/report {"why"}   201 {status: reported, ticket} | 200 {status: already}
 *
 *   Book: {group: {id, name}, job, member, lead, new, max, sign: {ok, text}, pages: [Page]} newest first
 *   Page: {id, by: {id, name}, text, at, mine, remove, fresh}
 *
 * Reading: anyone signed in, for a public group's hall. A private group's: whoever may see its room
 * (its members, and anyone while its hall is open), as HallSocial::view shows the room.
 * Signing: whoever may read it, with a character of level LEVEL or higher on their login (as a map
 * vote asks), not suspended, not silenced in chat, and not blocked by the group's administrator or an
 * officer. One line a UTC day for a login (the unique key), a removed line included.
 * The words are cleaned as a board note's (LedgerGift::text, the word filter), on one line.
 * A reader never sees lines by a player they block, nor by a suspended one.
 * Removing: the group's administrator and officers any line, and the writer their own. A removed line
 * leaves the book; a report of it made before keeps its words in the administrators' ticket.
 * The lines themselves (signing, the newest hundred, what is new, reports) are GuestbookPages, a Tower's
 * guestbook's too (TowerGuestbook).
 */
final readonly class HallGuestbook
{
    public const TABLE = 'groddle_hall_guestbook';
    public const SEEN = 'groddle_hall_guestbook_seen';
    public const REPORTS = 'groddle_hall_guestbook_reports';

    public const MAX = GuestbookPages::MAX;

    public const TEXT_PRIVATE = "This hall's guestbook can be read by the group's members, and by visitors while the hall is open.";
    public const TEXT_REMOVE = "Only the group's administrator and officers can remove another visitor's line.";

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/halls/{id:\d+}/guestbook', policy: new Policy(Access::SignedIn))]
    public function show(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $db = $this->minn->db;
        $me = $this->me();
        return Response::json(self::book($db, self::reader($db, (int) $id, $me, time()), $me, time()));
    }

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/guestbook', policy: new Policy(Access::SignedIn))]
    public function signRoute(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $db = $this->minn->db;
        $now = time();
        $hall = self::reader($db, (int) $id, $me, $now);
        self::pages($db)->sign($hall['id'], $me, $request->json()['text'] ?? null, $now, self::refusal($db, $hall['id'], $me, $now));
        return Response::json(self::book($db, $hall, $me, $now), 201);
    }

    #[Route(Method::Put, '/groddle/v1/halls/{id:\d+}/guestbook/seen', policy: new Policy(Access::SignedIn))]
    public function seenRoute(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $page = $request->json()['page'] ?? null;
        if (!is_int($page) || $page < 0) {
            throw new RestError('groddle_guestbook_invalid', GuestbookPages::TEXT_MISSING, 400);
        }
        $db = $this->minn->db;
        $hall = self::reader($db, (int) $id, $me, time());
        if ($hall['member']) {
            self::pages($db)->see($hall['id'], $me, $page);
        }
        return Response::json(['new' => $hall['member'] ? self::pages($db)->fresh($hall['id'], $me) : 0]);
    }

    #[Route(Method::Delete, '/groddle/v1/halls/{id:\d+}/guestbook/{page:\d+}', policy: new Policy(Access::SignedIn))]
    public function removeRoute(Request $request, string $id, string $page): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $db = $this->minn->db;
        $hall = self::reader($db, (int) $id, $me, time());
        self::pages($db)->remove($hall['id'], $me, $hall['lead'], (int) $page, self::TEXT_REMOVE);
        return Response::json(self::book($db, $hall, $me, time()));
    }

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/guestbook/{page:\d+}/report', policy: new Policy(Access::SignedIn))]
    public function report(Request $request, string $id, string $page): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $db = $this->minn->db;
        $now = time();
        $hall = self::reader($db, (int) $id, $me, $now);
        // The one reporting reads the ticket too, so a private group they are not in keeps its name.
        $a = self::pages($db)->report($hall['id'], $me, (int) $page, $request->json()['why'] ?? '', $now, "{$hall['shown']}'s Group Hall", "Group: {$hall['id']}", 'hall-guestbook');
        return Response::json($a, $a['status'] === 'reported' ? 201 : 200);
    }

    /** The hall as this reader may read its book: {id, job, name, member, lead}. Refused when they may not. */
    private static function reader(Db $db, int $gid, int $me, int $now): array
    {
        $hall = HallSocial::hallOf($db, $gid);
        if ($hall === null) {
            throw new RestError('groddle_hall_none', HallSocial::TEXT_NONE, 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null && $hall['private'] && !HallSocial::isOpen($db, $gid, $now)) {
            throw new RestError('groddle_guestbook_private', self::TEXT_PRIVATE, 403);
        }
        return ['id' => $gid, 'job' => $hall['job'], 'name' => $hall['name'], 'shown' => $place === null && $hall['private'] ? HallSocial::PRIVATE_NAME : $hall['name'], 'member' => $place !== null, 'lead' => $place !== null && $place['role'] !== 'member'];
    }

    /** The hall answer's short word on its book: whether this player may read it, and how many new lines a member has. */
    public static function card(Db $db, int $gid, int $me, bool $member, bool $readable): array
    {
        return ['read' => $readable, 'new' => $member ? self::pages($db)->fresh($gid, $me) : 0];
    }

    private static function book(Db $db, array $hall, int $me, int $now): array
    {
        return ['group' => ['id' => $hall['id'], 'name' => $hall['shown']], 'job' => $hall['job'], 'member' => $hall['member'], 'lead' => $hall['lead'],
            ...self::pages($db)->book($hall['id'], $me, $hall['lead'], $hall['member'], self::refusal($db, $hall['id'], $me, $now))];
    }

    /** Why this player may not sign now, or null: a block is one by the group's administrator or an officer. */
    private static function refusal(Db $db, int $gid, int $me, int $now): ?array
    {
        return self::pages($db)->refusal($gid, $me, $now, static fn (array $mine): bool => $db->value('SELECT 1 FROM ' . $db->table(Buddies::IGNORES) . ' g JOIN ' . $db->table(Groups::MEMBERS) . " m ON m.user_id = g.user_id WHERE m.group_id = ? AND m.role IN ('admin', 'officer') AND g.ignored_id IN (?) LIMIT 1", [$gid, $mine]) !== null);
    }

    private static function pages(Db $db): GuestbookPages
    {
        return new GuestbookPages($db, self::TABLE, self::SEEN, self::REPORTS, 'group_id');
    }

    /** A released hall's book goes with it (HallSocial::release). */
    public static function release(Db $db, int $gid): void
    {
        self::pages($db)->drop($gid);
    }

    private function me(): int
    {
        return $this->minn->reader->userId;
    }
}
