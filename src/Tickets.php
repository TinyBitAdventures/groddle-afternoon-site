<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Content\UserRecord;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * groddle/v1/tickets: a signed-in player's bug reports as threads
 * (TicketStore), the game's Reports sheet (the header's bug icon). A player
 * only ever reaches their own tickets: every route that names one reads it
 * through TicketStore::mine, and anyone else's answers 404 as a missing one
 * would.
 *
 *   GET  tickets?offset=n        {"tickets":[Summary],"unread":n,"more":bool}   yours, the newest news first: a page of
 *                                TicketStore::LIST_MAX from offset (0 when left out; digits only, else 400
 *                                groddle_ticket_offset), the same order on every page; more: a later page holds
 *                                some (#744, the game's Older reports); unread: every report's, not the page's
 *   GET  tickets/unread          {"unread":n}                          the bug icon's badge (polled)
 *   GET  tickets/{id}            {"ticket":Summary,"messages":[Message],"picture":{"url","width","height"}|null,"editable":bool}  and marks it read
 *   POST tickets                 {"message","context","pictures"?,"picture"?} 201 {"status":"sent","id","ticket","message"}   a new report;
 *                                pictures: up to ReportPicture::PER_REQUEST base64 JPEGs (the first is the report's
 *                                own picture, the rest its first message's, whose id is "message"); "picture" alone is
 *                                one (older games); any refused, none is kept: a groddle_report_picture* code
 *   POST tickets/{id}/messages   {"message","context"?,"pictures"?,"picture"?}  {"ticket","messages"}    a reply; opens a closed ticket again;
 *                                context: what the game knew as the player wrote it (a new report's keys, BugReports::context),
 *                                kept with the message for the administrators (TicketStore, #1000 follow-up);
 *                                pictures (G791, several since 2026-11-15): as a new report's, all the reply's; refused
 *                                with a groddle_report_picture* code, so the game sends the words again without them;
 *                                the answer's "message" is the new reply's id
 *   POST tickets/{id}/messages/{message}/pictures  {"pictures"}  {"ticket","messages","message"}   more pictures for
 *                                a message of your own (2026-12-07: a list longer than PER_REQUEST comes in several
 *                                requests), after the ones it has, within ReportPicture::APPEND_SECONDS of it (else 409
 *                                groddle_report_picture_late); the picture rate and checks as any other's
 *   POST tickets/{id}/close      {"ticket","messages"}               withdrawn: closed_by player (the console's Row closedBy)
 *   POST tickets/{id}/edit       {"message"}  {"ticket","messages"}    new words for the report's first message, until an
 *                                administrator has read it (TicketStore::editable); after that 409 groddle_ticket_read
 *   POST tickets/{id}/unread     {"ticket","unread":n}               the new reply dot back (the game's Reports list menu,
 *                                2026-11-12): only on a report an administrator wrote in last, else nothing changes
 *   POST tickets/{id}/messages/{message}/reactions  {"e","on"}  {"message","reactions"}   one of the chat's reactions on
 *                                (or off) any message of your own report (TicketReactions, Austin 2026-11-18); no email,
 *                                the report's status, read marks and lastMessageAt stay as they are
 *   Summary: {"id","status":"open"|"answered"|"working"|"closed","subject","createdAt","updatedAt","lastMessageAt","lastAuthor":"player"|"admin","unread":bool}
 *            adminReplied: an administrator wrote in it at some point, kept after it closes (#225)
 *            readByTeamAt: time|null, when an administrator first opened it after the player's latest
 *            message (the console's GET admin/tickets/{id}, also how /groddle-check reads one); null
 *            while the player wrote last and no administrator has opened it since, and whenever an
 *            administrator wrote last (Read by the team, Austin 2026-11-12; TicketStore::readByTeamAt)
 *   Message: {"id","author":"player"|"admin","body","at","edited":time|null,"pictures":[{"url","width","height"}],
 *             "picture":{"url","width","height"}|null,"files":[{"url","name","bytes"}]}
 *            files: text files the player added on the website (ReportFile, /report-files/{ticket}/{message}/{n})
 *            who wrote is a role, never a name; pictures: the message's own, in order (/report-pictures/{ticket}/
 *            {message}/{n}; a new report's own picture is the thread's "picture", not in its first message's list);
 *            picture: the first of them again for older readers (G791, /report-pictures/{ticket}/{message})
 *            reactions: [{"e","by":[{"id","name","you"}],"mine"}] (TicketReactions::out), the player's by character
 *            name and an administrator's by display name
 *   editable: whether the first message can still be edited (every thread answer carries it)
 *
 * A new report keeps the old one's rules (BugReports: the message required
 * and at most MAX_MESSAGE characters, the context's known keys cut short,
 * PER_WINDOW in WINDOW seconds and PER_DAY a day; a new report's picture
 * comes with it, so those are its limits too). Replies: REPLY_PER_WINDOW
 * in WINDOW seconds and REPLY_PER_DAY a day, the same length. Every other
 * picture (a reply's, G791, and a new report's after its first) counts against
 * PICTURES_PER_WINDOW and PICTURES_PER_DAY, and has a new report's picture's
 * size and type. Text files (from the website only, ReportFile) count against
 * FILES_PER_WINDOW and FILES_PER_DAY. The website's Support pages
 * (SupportPages) write through openFor, replyFor, closeFor and reopenFor, so a
 * report or reply sent there meets every rule the game's does. An edit has
 * the length limit and cleaning of a new message (ticket 49, 2026-11-02).
 */
final readonly class Tickets
{
    public const REPLY_PER_WINDOW = 10;
    public const REPLY_PER_DAY = 60;
    /**
     * Pictures kept with messages (a reply's, a new report's after its first), in WINDOW seconds and a
     * day, by count and by bytes (each is up to ReportPicture::MAX_BYTES). 20 and 60 while a message
     * carried four (2026-11-15); since a message carries 30 (Austin 2026-12-07: players send many region
     * maps at once) two full messages of full-size pictures (60, 18 MB) fit in ten minutes, while a flood
     * stops at 20 MB in ten minutes and 60 MB a day (the old 6 and 18 MB, times about three); the counts
     * stop a flood of tiny ones (a 64 px picture is about 1 KB).
     */
    public const PICTURES_PER_WINDOW = 60;
    public const PICTURES_PER_DAY = 200;
    public const PICTURE_BYTES_PER_WINDOW = 20_971_520;
    public const PICTURE_BYTES_PER_DAY = 62_914_560;
    /** Text files kept with messages (the website's, ReportFile), in WINDOW seconds and a day: at most 2.5 MB in ten minutes. */
    public const FILES_PER_WINDOW = 10;
    public const FILES_PER_DAY = 30;

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/tickets', policy: new Policy(Access::SignedIn))]
    public function index(Request $request): Response
    {
        $offset = (string) ($request->query('offset') ?? '0');
        if (!ctype_digit($offset) || strlen($offset) > 9) {
            throw new RestError('groddle_ticket_offset', 'The offset is a whole number, 0 or more.', 400);
        }
        $me = $this->me();
        $store = $this->store();
        $page = $store->listFor($me->id, (int) $offset);
        $credits = new ReportCredits($this->minn->db);
        $marks = $credits->marks(array_map(static fn (array $r): int => (int) $r['id'], $page['rows']));
        $list = array_map(static fn (array $r): array => TicketStore::summary($r, TicketStore::PLAYER)
            + ['credit' => ($marks[(int) $r['id']]['points'] ?? 0) > 0 ? ['points' => $marks[(int) $r['id']]['points']] : null], $page['rows']);
        return Response::json(['tickets' => $list, 'unread' => $store->unreadCount($me->id), 'more' => $page['more'], 'credits' => $credits->ofPlayer($me->id)])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, '/groddle/v1/tickets/unread', policy: new Policy(Access::SignedIn))]
    public function unread(Request $request): Response
    {
        return Response::json(['unread' => $this->store()->unreadCount($this->me()->id)])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, '/groddle/v1/tickets/{id:\d+}', policy: new Policy(Access::SignedIn))]
    public function show(Request $request, string $id): Response
    {
        $me = $this->me();
        $row = $this->mine($me, (int) $id);
        $this->store()->markRead((int) $row['id'], TicketStore::PLAYER, time());
        return $this->thread((int) $row['id'], $me->id);
    }

    #[Route(Method::Post, '/groddle/v1/tickets', policy: new Policy(Access::SignedIn))]
    public function create(Request $request): Response
    {
        $me = $this->me();
        $body = $request->json();
        $context = BugReports::context(is_array($body['context'] ?? null) ? $body['context'] : []);
        $id = $this->openFor($me, $body['message'] ?? null, $context, static fn (): array => ReportPicture::fromBody($body));
        $store = $this->store();
        // The first message's id: where the game adds the rest of a long list of pictures (addPictures).
        return Response::json(['status' => 'sent', 'id' => $id, 'ticket' => TicketStore::summary((array) $store->find($id), TicketStore::PLAYER), 'message' => (int) ($store->first($id)['id'] ?? 0)], 201);
    }

    /**
     * A new report by $me (the game's POST tickets, the website's New report): the message's rules,
     * the report limits, then the pictures and files ($pictures, $files: called only after the limits
     * passed, each a checked list) with their own limits. The new id; a RestError for any refusal,
     * and nothing is kept then.
     *
     * @param array<string, mixed> $context BugReports::context
     * @param \Closure(): list<array{bytes: string, width: int, height: int}> $pictures the first is the report's own
     * @param (\Closure(): list<array{name: string, text: string, bytes: int}>)|null $files
     */
    public function openFor(UserRecord $me, mixed $raw, array $context, \Closure $pictures, ?\Closure $files = null): int
    {
        $message = BugReports::message($raw, BugReports::MAX_MESSAGE, 'groddle_feedback_long');
        if ($message === '') {
            throw new RestError('groddle_feedback_empty', 'Please describe the problem you are having.', 400);
        }
        $store = $this->store();
        $now = time();
        if ($store->openedSince($me->id, BugReports::WINDOW, $now) >= BugReports::PER_WINDOW || $store->openedSince($me->id, 86400, $now) >= BugReports::PER_DAY) {
            throw new RestError('groddle_feedback_slow', 'Thanks! You have sent a few reports just now. Try again in a little while.', 429);
        }
        // The pictures (the game's own and any the player added): checked after the limits, the first the report's own.
        $list = $this->picturesWithin($store, $me->id, $pictures(), $now, 1);
        $texts = $this->filesWithin($store, $me->id, $files === null ? [] : $files(), $now);
        $id = $store->open($me->id, $message, $context, $now, null, $list[0] ?? null, array_slice($list, 1), $texts);
        if ($id <= 0) {
            throw new RestError('groddle_feedback_failed', 'That didn\'t send. Try again in a moment.', 500);
        }
        return $id;
    }

    #[Route(Method::Post, '/groddle/v1/tickets/{id:\d+}/messages', policy: new Policy(Access::SignedIn))]
    public function reply(Request $request, string $id): Response
    {
        $me = $this->me();
        $row = $this->mine($me, (int) $id);
        $body = $request->json();
        // #1000 follow-up: the device and graphics line as the player wrote this reply, kept with it.
        $context = is_array($body['context'] ?? null) ? BugReports::context($body['context']) : [];
        $this->replyFor($me, (int) $row['id'], $body['message'] ?? null, static fn (): array => ReportPicture::fromBody($body), null, $context);
        return $this->thread((int) $row['id'], $me->id, $this->store()->lastPlayerMessage((int) $row['id'], $me->id));
    }

    /**
     * A reply by $me in one of their reports (the game's POST tickets/{id}/messages, the website's
     * reply box): the report must be theirs (else 404), the message's rules, the reply limits, then
     * the pictures and files (called only after the limits) with their own. Opens a closed report
     * again (TicketStore::add). The report's id.
     *
     * @param \Closure(): list<array{bytes: string, width: int, height: int}> $pictures
     * @param (\Closure(): list<array{name: string, text: string, bytes: int}>)|null $files
     * @param array<string, mixed> $context BugReports::context sent with it ([]: none)
     */
    public function replyFor(UserRecord $me, int $id, mixed $raw, \Closure $pictures, ?\Closure $files = null, array $context = []): int
    {
        $row = $this->mine($me, $id);
        $message = BugReports::message($raw, TicketStore::MAX_MESSAGE, 'groddle_ticket_long');
        if ($message === '') {
            throw new RestError('groddle_ticket_empty', 'Write your reply first.', 400);
        }
        $store = $this->store();
        $now = time();
        if ($store->writtenSince($me->id, BugReports::WINDOW, $now) >= self::REPLY_PER_WINDOW || $store->writtenSince($me->id, 86400, $now) >= self::REPLY_PER_DAY) {
            throw new RestError('groddle_ticket_slow', 'You have sent a lot of replies just now. Try again in a little while.', 429);
        }
        // G791: pictures with the reply, checked after the reply's limits, with a limit of their own.
        $list = $this->picturesWithin($store, $me->id, $pictures(), $now, 0);
        $texts = $this->filesWithin($store, $me->id, $files === null ? [] : $files(), $now);
        $store->add((int) $row['id'], $me->id, TicketStore::PLAYER, $message, $now, $list, $texts, $context);
        return (int) $row['id'];
    }

    /**
     * More pictures for a message of the caller's own (2026-12-07): the rest of a list longer than
     * ReportPicture::PER_REQUEST, sent right after the message. Only the message's writer, only within
     * ReportPicture::APPEND_SECONDS of it, and within the picture rate and MAX_PER_MESSAGE; each picture
     * checked as any other's. The thread, with "message".
     */
    #[Route(Method::Post, '/groddle/v1/tickets/{id:\d+}/messages/{message:\d+}/pictures', policy: new Policy(Access::SignedIn))]
    public function addPictures(Request $request, string $id, string $message): Response
    {
        $me = $this->me();
        $row = $this->mine($me, (int) $id);
        $store = $this->store();
        $msg = $store->playerMessage((int) $row['id'], (int) $message, $me->id);
        if ($msg === null) {
            throw new RestError('groddle_ticket_missing', 'That message is not one of yours.', 404);
        }
        $now = time();
        if (!self::stillAdding((string) $msg['created_at'], $now)) {
            throw new RestError(ReportPicture::CODE . '_late', 'Those pictures came too long after the message. Send them with a new reply.', 409);
        }
        $body = $request->json();
        $list = ReportPicture::fromBody(['pictures' => $body['pictures'] ?? null]);
        if ($list !== []) {
            $list = $this->picturesWithin($store, $me->id, $list, $now, 0);
            if (!$store->appendPictures((int) $row['id'], (int) $msg['id'], $me->id, $list, $now)) {
                throw new RestError(ReportPicture::CODE . '_count', 'A message holds at most ' . ReportPicture::MAX_PER_MESSAGE . ' pictures. Send the rest with a new reply.', 400);
            }
        }
        return $this->thread((int) $row['id'], $me->id, (int) $msg['id']);
    }

    /** PURE: whether a message written at $createdAt (the table's UTC stamp) still takes pictures at $now. */
    public static function stillAdding(string $createdAt, int $now): bool
    {
        return $createdAt !== '' && $createdAt >= TicketStore::stamp($now - ReportPicture::APPEND_SECONDS);
    }

    #[Route(Method::Post, '/groddle/v1/tickets/{id:\d+}/close', policy: new Policy(Access::SignedIn))]
    public function close(Request $request, string $id): Response
    {
        $me = $this->me();
        $row = $this->mine($me, (int) $id);
        return $this->thread($this->closeFor($me, (int) $row['id']), $me->id);
    }

    /** $me withdraws one of their reports: closed, closed_by player, and read. The report's id. */
    public function closeFor(UserRecord $me, int $id): int
    {
        $row = $this->mine($me, $id);
        $store = $this->store();
        $store->setStatus((int) $row['id'], TicketStore::CLOSED, time(), TicketStore::PLAYER);
        $store->markRead((int) $row['id'], TicketStore::PLAYER, time());
        return (int) $row['id'];
    }

    /**
     * $me opens one of their closed reports again, as the console's Reopen does: open, or answered
     * when an administrator wrote last; who closed it is cleared. A report that is not closed is
     * left as it is (Working on it stays the administrators' mark). The report's id.
     */
    public function reopenFor(UserRecord $me, int $id): int
    {
        $row = $this->mine($me, $id);
        if ((string) $row['status'] === TicketStore::CLOSED) {
            $store = $this->store();
            $store->setStatus((int) $row['id'], TicketStore::statusAfter((string) $row['last_author_role']), time());
            $store->markRead((int) $row['id'], TicketStore::PLAYER, time());
        }
        return (int) $row['id'];
    }

    /** New words for the report's first message, until an administrator has read it (ticket 49). */
    #[Route(Method::Post, '/groddle/v1/tickets/{id:\d+}/edit', policy: new Policy(Access::SignedIn))]
    public function edit(Request $request, string $id): Response
    {
        $me = $this->me();
        $row = $this->mine($me, (int) $id);
        $body = $request->json();
        $message = BugReports::message($body['message'] ?? null, BugReports::MAX_MESSAGE, 'groddle_ticket_long');
        if ($message === '') {
            throw new RestError('groddle_ticket_empty', 'Write your report first.', 400);
        }
        if (!$this->store()->editFirst((int) $row['id'], $me->id, $message, time())) {
            throw new RestError('groddle_ticket_read', 'An administrator has read this report, so it can no longer be changed. Write a reply to add to it.', 409);
        }
        return $this->thread((int) $row['id'], $me->id);
    }

    /**
     * Mark as unread (the Reports list's row menu, Austin 2026-11-12): the player's own read mark
     * goes back to just before the newest message, so the reply they already read shows as new
     * again. Only the player's mark is touched (the administrators' decides Edit until read), and
     * only when an administrator wrote last; anything else is left as it is.
     */
    #[Route(Method::Post, '/groddle/v1/tickets/{id:\d+}/unread', policy: new Policy(Access::SignedIn))]
    public function markUnread(Request $request, string $id): Response
    {
        $me = $this->me();
        $row = $this->mine($me, (int) $id);
        $store = $this->store();
        $store->markUnreadForPlayer((int) $row['id']);
        return Response::json([
            'ticket' => TicketStore::summary((array) $store->find((int) $row['id']), TicketStore::PLAYER),
            'unread' => $store->unreadCount($me->id),
        ])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * A reaction on (or off) a message of the caller's own report (TicketReactions). Not a reply:
     * no email, no status, read mark or lastMessageAt change, so it is no news for anyone.
     */
    #[Route(Method::Post, '/groddle/v1/tickets/{id:\d+}/messages/{message:\d+}/reactions', policy: new Policy(Access::SignedIn))]
    public function react(Request $request, string $id, string $message): Response
    {
        $me = $this->me();
        $row = $this->mine($me, (int) $id);
        $body = $request->json();
        $reactions = new TicketReactions($this->minn->db);
        $reactions->toggle((int) $row['id'], (int) $message, $me->id, TicketStore::PLAYER, $body['e'] ?? null, ($body['on'] ?? true) !== false, time());
        return Response::json(['message' => (int) $message, 'reactions' => $reactions->ofMessage((int) $row['id'], (int) $message, $me->id)])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * A message's pictures (already checked: ReportPicture::fromBody or acceptUpload): none kept
     * unless every one passes. At most ReportPicture::MAX_PER_MESSAGE; the ones the picture limit
     * counts ($free: a new report's own picture has the report's limits) must fit in what
     * PICTURES_PER_WINDOW, PICTURES_PER_DAY and the byte budgets beside them leave.
     *
     * @param list<array{bytes: string, width: int, height: int}> $pictures
     * @return list<array{bytes: string, width: int, height: int}>
     */
    private function picturesWithin(TicketStore $store, int $player, array $pictures, int $now, int $free): array
    {
        if (count($pictures) > ReportPicture::MAX_PER_MESSAGE) {
            throw new RestError(ReportPicture::CODE . '_count', 'A message carries at most ' . ReportPicture::MAX_PER_MESSAGE . ' pictures.', 400);
        }
        $counted = max(0, count($pictures) - $free);
        $bytes = array_sum(array_map(static fn (array $p): int => strlen($p['bytes']), array_slice($pictures, $free)));
        if ($counted > 0 && !self::picturesFit(
            $counted,
            $store->picturesSince($player, BugReports::WINDOW, $now),
            $store->picturesSince($player, 86400, $now),
            $bytes,
            $store->pictureBytesSince($player, BugReports::WINDOW, $now),
            $store->pictureBytesSince($player, 86400, $now),
        )) {
            throw new RestError(ReportPicture::CODE . '_slow', 'You have sent a lot of pictures just now. Try again in a little while.', 429);
        }
        return $pictures;
    }

    /**
     * A message's text files (already checked, ReportFile::accept): at most ReportFile::MAX_PER_MESSAGE,
     * and within what FILES_PER_WINDOW and FILES_PER_DAY leave.
     *
     * @param list<array{name: string, text: string, bytes: int}> $files
     * @return list<array{name: string, text: string, bytes: int}>
     */
    private function filesWithin(TicketStore $store, int $player, array $files, int $now): array
    {
        if ($files === []) {
            return [];
        }
        if (count($files) > ReportFile::MAX_PER_MESSAGE) {
            throw new RestError(ReportFile::CODE . '_count', 'A message carries at most ' . ReportFile::MAX_PER_MESSAGE . ' text files.', 400);
        }
        $n = count($files);
        if ($store->filesSince($player, BugReports::WINDOW, $now) + $n > self::FILES_PER_WINDOW || $store->filesSince($player, 86400, $now) + $n > self::FILES_PER_DAY) {
            throw new RestError(ReportFile::CODE . '_slow', 'You have sent a lot of files just now. Try again in a little while.', 429);
        }
        return $files;
    }

    /**
     * PURE: whether $adding more pictures ($addingBytes together) fit the limits, with $window sent in
     * WINDOW seconds and $day in a day ($windowBytes and $dayBytes of them).
     */
    public static function picturesFit(int $adding, int $window, int $day, int $addingBytes = 0, int $windowBytes = 0, int $dayBytes = 0): bool
    {
        return $window + $adding <= self::PICTURES_PER_WINDOW && $day + $adding <= self::PICTURES_PER_DAY
            && $windowBytes + $addingBytes <= self::PICTURE_BYTES_PER_WINDOW && $dayBytes + $addingBytes <= self::PICTURE_BYTES_PER_DAY;
    }

    /** $message: the message just written or added to (reply, addPictures), sent back as "message". */
    private function thread(int $id, int $player, ?int $message = null): Response
    {
        $store = $this->store();
        $row = (array) $store->find($id);
        return Response::json(($message !== null ? ['message' => $message] : []) + [
            'ticket' => TicketStore::summary($row, TicketStore::PLAYER),
            'messages' => (new TicketReactions($this->minn->db))->attach($id, TicketStore::messagesOut($store->messages($id), null, $store->messagePictures($id), $store->messageFiles($id)), $player),
            'picture' => $store->pictureOut($id),
            'editable' => TicketStore::editable($row, $store->first($id), $player),
            // What the report earned its player and for what (Austin 2026-12-30), or null.
            'credit' => ReportCredits::forPlayer((new ReportCredits($this->minn->db))->items($id)),
        ])->withHeader('Cache-Control', 'no-store');
    }

    /** One of the caller's tickets; anyone else's is missing to them. */
    private function mine(UserRecord $me, int $id): array
    {
        $row = $this->store()->mine($me->id, $id);
        if ($row === null) {
            throw new RestError('groddle_ticket_missing', 'That report is not one of yours.', 404);
        }
        return $row;
    }

    private function me(): UserRecord
    {
        $user = $this->minn->user();
        if ($user === null) {
            throw new RestError('groddle_feedback_signed_out', 'Sign in to send us feedback.', 401);
        }
        return $user;
    }

    private function store(): TicketStore
    {
        return new TicketStore($this->minn->db);
    }
}
