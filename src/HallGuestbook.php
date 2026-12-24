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
 */
final readonly class HallGuestbook
{
    public const TABLE = 'groddle_hall_guestbook';
    public const SEEN = 'groddle_hall_guestbook_seen';
    public const REPORTS = 'groddle_hall_guestbook_reports';

    public const MAX = 140;
    public const KEEP = 100;
    public const LEVEL = 3;
    /** Days a removed line's row stays before it is cleared away. */
    private const REMOVED_DAYS = 30;

    public const TEXT_PRIVATE = "This hall's guestbook can be read by the group's members, and by visitors while the hall is open.";
    public const TEXT_LEVEL = 'You can sign guestbooks once you reach level 3.';
    public const TEXT_TODAY = 'You have signed today. Come back tomorrow for another line.';
    public const TEXT_BLOCKED = "You can't sign this guestbook.";
    public const TEXT_EMPTY = 'Write a line before you sign.';
    public const TEXT_MISSING = 'That line is no longer in the guestbook.';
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
        self::sign($db, $hall, $me, $request->json()['text'] ?? null, $now);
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
            throw new RestError('groddle_guestbook_invalid', self::TEXT_MISSING, 400);
        }
        $db = $this->minn->db;
        $hall = self::reader($db, (int) $id, $me, time());
        if ($hall['member']) {
            // Never past the newest line there is, so a wrong number cannot hide lines still to come.
            $last = (int) ($db->value('SELECT MAX(id) FROM ' . $db->table(self::TABLE) . ' WHERE group_id = ?', [$hall['id']]) ?? 0);
            $db->execute('INSERT INTO ' . $db->table(self::SEEN) . ' (group_id, user_id, page_id) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE page_id = GREATEST(page_id, VALUES(page_id))', [$hall['id'], $me, min($page, $last)]);
        }
        return Response::json(['new' => self::fresh($db, $hall, $me)]);
    }

    #[Route(Method::Delete, '/groddle/v1/halls/{id:\d+}/guestbook/{page:\d+}', policy: new Policy(Access::SignedIn))]
    public function removeRoute(Request $request, string $id, string $page): Response
    {
        HallFeatures::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $db = $this->minn->db;
        $hall = self::reader($db, (int) $id, $me, time());
        $row = self::page($db, $hall['id'], (int) $page);
        if (!$hall['lead'] && (int) $row['author_id'] !== $me) {
            throw new RestError('groddle_guestbook_remove', self::TEXT_REMOVE, 403);
        }
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET removed_by = ?, removed_at = ? WHERE id = ? AND removed_at IS NULL', [$me, gmdate('Y-m-d H:i:s'), (int) $row['id']]);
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
        $row = self::page($db, $hall['id'], (int) $page);
        $mine = (new Logins($db))->siblings($me) ?: [$me];
        if (in_array((int) $row['author_id'], $mine, true)) {
            throw new RestError('groddle_guestbook_own', 'That line is yours. You can remove it.', 409);
        }
        $reports = $db->table(self::REPORTS);
        // Once a login a line, as a book on a hall's shelf (HallLibrary::report).
        if ($db->value("SELECT 1 FROM {$reports} WHERE page_id = ? AND reporter_id IN (?) LIMIT 1", [(int) $row['id'], $mine]) !== null) {
            return Response::json(['status' => 'already']);
        }
        $store = new TicketStore($db);
        if ($store->openedSince($me, BugReports::WINDOW, $now) >= BugReports::PER_WINDOW || $store->openedSince($me, 86400, $now) >= BugReports::PER_DAY) {
            throw new RestError('groddle_feedback_slow', 'Thanks! You have sent a few reports just now. Try again in a little while.', 429);
        }
        $why = $request->json()['why'] ?? '';
        $why = BugReports::clean(is_string($why) ? $why : '', HallLibrary::WHY_MAX, true);
        $by = (new Characters($db))->namesOf([(int) $row['author_id']])[(int) $row['author_id']] ?? Groups::UNNAMED_PLAYER;
        $ticket = $store->open($me, self::reportMessage($hall['shown'], $hall['id'], $by, (int) $row['author_id'], $row, $why), BugReports::context(['page' => "hall-guestbook:{$row['id']}"]), $now);
        if ($ticket <= 0) {
            throw new RestError('groddle_feedback_failed', "That didn't send. Try again in a moment.", 500);
        }
        $db->execute("INSERT IGNORE INTO {$reports} (page_id, reporter_id, ticket_id, created_at) VALUES (?, ?, ?, ?)", [(int) $row['id'], $me, $ticket, gmdate('Y-m-d H:i:s', $now)]);
        return Response::json(['status' => 'reported', 'ticket' => $ticket], 201);
    }

    /** A report's first message: whose hall (the ticket's subject; the one reporting reads it too, so a private group they are not in keeps its name), the line, its writer and day, and why. The words stay here when the line is removed. */
    public static function reportMessage(string $group, int $gid, string $by, int $author, array $row, string $why): string
    {
        return mb_substr(implode("\n", [
            "Reporting a guestbook line in {$group}'s Group Hall", '',
            "Signed by: {$by} (player {$author})", 'On: ' . (string) $row['created_at'] . ' UTC', 'Line: ' . (string) $row['body'], '',
            $why === '' ? 'Why: (no reason given)' : "Why: {$why}", "Group: {$gid}", "Guestbook line: {$row['id']}",
        ]), 0, BugReports::MAX_MESSAGE);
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
        return ['read' => $readable, 'new' => $member ? self::fresh($db, ['id' => $gid, 'member' => true], $me) : 0];
    }

    private static function book(Db $db, array $hall, int $me, int $now): array
    {
        $rows = $db->rows('SELECT p.id, p.author_id, p.body, p.created_at FROM ' . $db->table(self::TABLE) . ' p WHERE p.group_id = ? AND p.removed_at IS NULL AND ' . self::shownSql($db) . ' ORDER BY p.id DESC LIMIT ' . self::KEEP, [$hall['id'], $me]);
        $names = $rows === [] ? [] : (new Characters($db))->namesOf(array_values(array_unique(array_map(static fn (array $r): int => (int) $r['author_id'], $rows))));
        $seen = $hall['member'] ? self::seen($db, $hall['id'], $me) : PHP_INT_MAX;
        $pages = array_map(static function (array $r) use ($names, $me, $hall, $seen): array {
            $by = (int) $r['author_id'];
            return ['id' => (int) $r['id'], 'by' => ['id' => $by, 'name' => $names[$by] ?? Groups::UNNAMED_PLAYER], 'text' => (string) $r['body'],
                'at' => ((int) strtotime($r['created_at'] . ' UTC')) * 1000, 'mine' => $by === $me, 'remove' => $hall['lead'] || $by === $me, 'fresh' => $by !== $me && (int) $r['id'] > $seen];
        }, $rows);
        $why = self::refusal($db, $hall['id'], $me, $now);
        return ['group' => ['id' => $hall['id'], 'name' => $hall['shown']], 'job' => $hall['job'], 'member' => $hall['member'], 'lead' => $hall['lead'],
            'new' => count(array_filter($pages, static fn (array $p): bool => $p['fresh'])), 'max' => self::MAX, 'sign' => ['ok' => $why === null, 'text' => $why[1] ?? ''], 'pages' => $pages];
    }

    /** SQL (one parameter: the reader) true of a line this reader sees: not by someone they block, nor by a suspended player. */
    private static function shownSql(Db $db): string
    {
        return 'NOT EXISTS (SELECT 1 FROM ' . $db->table(Buddies::IGNORES) . ' g WHERE g.user_id = ? AND g.ignored_id = p.author_id) AND NOT ' . AdminConsole::bannedSql($db, 'p.author_id');
    }

    private static function seen(Db $db, int $gid, int $me): int
    {
        return (int) ($db->value('SELECT page_id FROM ' . $db->table(self::SEEN) . ' WHERE group_id = ? AND user_id = ?', [$gid, $me]) ?? 0);
    }

    /** Lines a member has not looked at yet, their own aside. */
    private static function fresh(Db $db, array $hall, int $me): int
    {
        if (!$hall['member']) {
            return 0;
        }
        return min(self::KEEP, (int) $db->value('SELECT COUNT(*) FROM ' . $db->table(self::TABLE) . ' p WHERE p.group_id = ? AND p.id > ? AND p.author_id <> ? AND p.removed_at IS NULL AND ' . self::shownSql($db), [$hall['id'], self::seen($db, $hall['id'], $me), $me, $me]));
    }

    /** Why this player may not sign now: [code, words, status], or null. */
    private static function refusal(Db $db, int $gid, int $me, int $now): ?array
    {
        if (AdminConsole::banned($db, $me) !== null) {
            return ['groddle_suspended', AdminConsole::SUSPENDED, 403];
        }
        if (in_array('chat', Moderation::silenced($db, $me), true)) {
            return ['groddle_chat_silenced', "Sorry, you're currently suspended from this chat.", 403];
        }
        $logins = new Logins($db);
        $mine = $logins->siblings($me) ?: [$me];
        $blocked = $db->value('SELECT 1 FROM ' . $db->table(Buddies::IGNORES) . ' g JOIN ' . $db->table(Groups::MEMBERS) . " m ON m.user_id = g.user_id WHERE m.group_id = ? AND m.role IN ('admin', 'officer') AND g.ignored_id IN (?) LIMIT 1", [$gid, $mine]);
        if ($blocked !== null) {
            return ['groddle_guestbook_blocked', self::TEXT_BLOCKED, 403];
        }
        if ((int) $db->value('SELECT MAX(level) FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id IN (?)', [$mine]) < self::LEVEL) {
            return ['groddle_guestbook_level', self::TEXT_LEVEL, 403];
        }
        if ($db->value('SELECT 1 FROM ' . $db->table(self::TABLE) . ' WHERE group_id = ? AND login_id = ? AND day = ?', [$gid, $logins->loginOf($me), gmdate('Y-m-d', $now)]) !== null) {
            return ['groddle_guestbook_today', self::TEXT_TODAY, 409];
        }
        return null;
    }

    /** PURE: a line as the book keeps it: one line, no control or direction marks, word-filtered, at most MAX letters. */
    public static function clean(mixed $raw): string
    {
        $text = is_string($raw) ? (string) preg_replace('/[\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '', mb_scrub($raw, 'UTF-8')) : '';
        return trim((string) preg_replace('/\s+/u', ' ', LedgerGift::text($text, self::MAX, false)));
    }

    private static function sign(Db $db, array $hall, int $me, mixed $raw, int $now): void
    {
        $why = self::refusal($db, $hall['id'], $me, $now);
        if ($why !== null) {
            throw new RestError($why[0], $why[1], $why[2]);
        }
        $text = self::clean($raw);
        if ($text === '') {
            throw new RestError('groddle_guestbook_empty', self::TEXT_EMPTY, 400);
        }
        $t = $db->table(self::TABLE);
        // The unique key (group, login, day) keeps it to one, two devices at once included.
        $made = $db->execute("INSERT IGNORE INTO {$t} (group_id, author_id, login_id, day, body, created_at) VALUES (?, ?, ?, ?, ?, ?)", [$hall['id'], $me, (new Logins($db))->loginOf($me), gmdate('Y-m-d', $now), $text, gmdate('Y-m-d H:i:s', $now)]);
        if ($made <= 0) {
            throw new RestError('groddle_guestbook_today', self::TEXT_TODAY, 409);
        }
        // The newest KEEP stay. Today's rows are kept whatever their number: they are what holds a login to one line a day.
        $day = gmdate('Y-m-d', $now);
        $edge = $db->value("SELECT id FROM {$t} WHERE group_id = ? AND removed_at IS NULL ORDER BY id DESC LIMIT 1 OFFSET " . self::KEEP, [$hall['id']]);
        if ($edge !== null) {
            $db->execute("DELETE FROM {$t} WHERE group_id = ? AND id <= ? AND removed_at IS NULL AND day < ?", [$hall['id'], (int) $edge, $day]);
        }
        $db->execute("DELETE FROM {$t} WHERE group_id = ? AND removed_at < ? AND day < ?", [$hall['id'], gmdate('Y-m-d H:i:s', $now - self::REMOVED_DAYS * 86400), $day]);
    }

    /** A line still in this hall's book. */
    private static function page(Db $db, int $gid, int $page): array
    {
        $row = $db->row('SELECT id, author_id, body, created_at FROM ' . $db->table(self::TABLE) . ' WHERE id = ? AND group_id = ? AND removed_at IS NULL', [$page, $gid]);
        if ($row === null) {
            throw new RestError('groddle_guestbook_missing', self::TEXT_MISSING, 404);
        }
        return $row;
    }

    /** A released hall's book goes with it (HallSocial::release). */
    public static function release(Db $db, int $gid): void
    {
        $db->execute('DELETE FROM ' . $db->table(self::TABLE) . ' WHERE group_id = ?', [$gid]);
        $db->execute('DELETE FROM ' . $db->table(self::SEEN) . ' WHERE group_id = ?', [$gid]);
    }

    private function me(): int
    {
        return $this->minn->reader->userId;
    }
}
