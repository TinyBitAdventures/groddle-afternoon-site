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
 * The console's Reports tab (AdminConsolePage, console/console.js): every
 * player's bug report tickets (TicketStore), manage_options only like the
 * console's other routes, each action a line in groddle_admin_actions
 * (AdminConsole::recordAction: reply, close, reopen, working, migrate).
 *
 *   GET  admin/tickets?status=open|answered|working|closed|all&offset=n   {"tickets":[Row],"counts":{open,answered,working,closed,unread},"more":bool,"total":n,"legacy":n}
 *                                  unread first, then open, working, answered, closed, the newest news first; a page of
 *                                  TicketStore::LIST_MAX from offset (0 when left out; digits only, else 400); more: a
 *                                  later page holds some (Show older); total: every ticket for that status (or all);
 *                                  legacy: old report posts not brought in yet
 *   GET  admin/tickets?…&q=words   the same, narrowed to a search (Austin 2026-11-24; TicketStore::listAll): the
 *                                  subject, any message's words, the player's name, or the report number (#123 or
 *                                  123), letter case aside; status still applies; paged and counted the same (total:
 *                                  every match). + "q": the search as taken (TicketStore::searchQuery: one line, at
 *                                  most 100 characters); each row + "match": the first message holding it, cut short
 *                                  around it, when one does. counts stay every ticket's
 *   GET  admin/tickets/{id}        {"ticket":Row,"messages":[Message],"context":{..},"picture":{"url","width","height"}|null}   and marks it read
 *   POST admin/tickets/{id}/reply  {"message","email"?}  the thread + {"delivery","text"}; emails the player (below)
 *                                  unless "email" is false: a note (delivery note), for closing many related reports
 *                                  a waiting draft (below) is gone with it: this was the reply
 *   Drafts (Austin 2026-12-27; TicketDrafts, its Draft): the reply that goes out with a release, seen and changed in the console first
 *   GET  admin/tickets?status=drafts   the reports with one; every row + "draft":{"line","hold","edited","wroteSince","release"}|null and
 *                                  "coveredBy": the report whose waiting reply answers and closes this one, or null; counts + "drafts"
 *   GET  admin/tickets/drafts      {"drafts":[Draft + {"ticket","subject","status","player":{"id","name"}}]}   all of them, for the release
 *   PUT  admin/tickets/{id}/draft  {"message"?,"email"?,"hold"?,"closes"?:[ids],"release"?,"rev"?,"by"?:"agent"}  {"draft":Draft}; what is left out
 *                                  stays; 409 groddle_draft_moved / _edited / _gone (+ data.draft) for words the writer has not read
 *   DELETE admin/tickets/{id}/draft   the thread
 *   POST admin/tickets/{id}/draft/send  {"release"?:true}  sends it as it stands, as reply does, then closes its closes (never one the
 *                                  player wrote in since: "left":[ids]). release: 409 groddle_draft_held, or groddle_draft_since when
 *                                  the player wrote in the report since the draft was last changed. A second send: 404
 *   a thread also has "draft":Draft|null and "coveredBy"
 *   POST admin/tickets/{id}/close  the thread (closedBy admin)
 *   POST admin/tickets/{id}/reopen the thread (open, or answered when an administrator wrote last; closedBy null again)
 *   POST admin/tickets/{id}/working {"working":bool}  the thread: Working on it (ticket 49, 2026-11-02), or
 *                                  taken off (open, or answered when an administrator wrote last). Read marks untouched;
 *                                  no email: a status, like Close, not a reply
 *   POST admin/tickets/{id}/messages/{message}/reactions  {"e","on"}  {"message","reactions"}  one of the chat's
 *                                  reactions on (or off) any message, as the administrator (TicketReactions, Austin
 *                                  2026-11-18): no email, no activity line, status, read marks and lastMessageAt untouched
 *   POST admin/tickets/migrate     {"made","already","posts","text"}   TicketMigration, once (safe again)
 *   Row: Tickets' Summary (unread for the administrators) + {"player":{"id","name","admin"},"closedBy":"player"|"admin"|null,"closedAt":time|null}
 *                                  + "playerReport":{"reported":{"id","name"}} on a player's report of another player (G872)
 *                                  closedBy: who closed it, the player (withdrew it) or an administrator; null while it is
 *                                  not closed, and for reports closed before 2026-11-11 (unknown)
 *   Message: Tickets' Message; "edited" is when the player changed the report's words before it was read;
 *                                "pictures" the message's own pictures in order ([{"url","width","height"}], up to ReportPicture::MAX_PER_MESSAGE;
 *                                a new report's own picture is the thread's "picture"), and "picture" the first of them
 *                                for older readers (G791), or null; "reactions" as Tickets' Message, "you" the
 *                                administrator asking; "files" the text files the player added on the website
 *                                ([{"url","name","bytes"}], /report-files/{ticket}/{message}/{n}, TicketFiles)
 *                                  "context": what the game knew when that message was written (the thread's "context"
 *                                  keys: the device and graphics line, build, street; #1000 follow-up), or null when
 *                                  none came (an administrator's, an older game's, a reply before 2026-12-06); the
 *                                  thread's "context" stays the report's own, as sent with its first message
 *   A player's report of another player (PlayerReports, G872) also has "playerReport" in its thread:
 *                                  {"reported":{"id","name"},"linesStatus":"ok"|"off"|"down","windowMinutes":30,
 *                                  "lines":[{"at","kind":"local"|"channel"|"party","place","id","name","text","shown","deleted","reported"}]}
 *                                  the public chat the reporter could see, oldest first (never an IM); null on any other report
 *   A report of a note listed at the Auction House also has "auctionReport" (AdminAuctions::forContext): the listing
 *                                  as it is now, for Take down (admin/auction_takedown); null on any other report
 *
 * A reply emails the player (PlayerMail::ticketReply, in the site's look,
 * by their character name, never the username), unless the administrator
 * ticked Don't email (a note: the player still sees it in the game, with the
 * bug icon's badge), the thread already held an emailed reply they had not
 * read (one email until they look; a note does not count), or the site is at
 * its hourly mail ceiling (MailLimits; each reply mail is a 'reply' row
 * there). The delivery says which: mailed, note, unread (not mailed: they
 * have an unread emailed reply already), busy, failed.
 */
final readonly class AdminTickets
{
    private const ADMIN = 'manage_options';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/admin/tickets', policy: new Policy(Access::Cap, self::ADMIN))]
    public function index(Request $request): Response
    {
        $status = (string) ($request->query('status') ?? 'all');
        $offset = (string) ($request->query('offset') ?? '0');
        if (!ctype_digit($offset) || strlen($offset) > 9) {
            throw new RestError('groddle_ticket_offset', 'The offset is a whole number, 0 or more.', 400);
        }
        $q = TicketStore::searchQuery($request->query('q') ?? '');
        $store = $this->store();
        $list = $store->listAll(in_array($status, TicketStore::STATUSES, true) ? $status : null, (int) $offset, $q, $status === 'drafts', (string) ($request->query('credit') ?? ''));
        $drafts = $this->drafts()->all();
        $covered = TicketDrafts::covered($drafts);
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $list['rows']);
        $players = array_map(static fn (array $r): int => (int) $r['player_user_id'], $list['rows']);
        $names = (new Characters($this->minn->db))->namesOf($players);
        $reported = PlayerReports::reportedOf($this->minn->db, $ids);
        $team = Team::of($this->minn->db, $players);
        $credits = new ReportCredits($this->minn->db);
        $marks = $credits->marks($ids);
        $matches = $q === '' ? [] : $store->matchesIn($ids, $q);
        $out = [];
        foreach ($list['rows'] as $r) {
            $d = $drafts[(int) $r['id']] ?? null;
            $out[] = $this->row($r, $names, $reported, $team) + [
                'draft' => $d === null ? null : ['line' => TicketDrafts::line($d['message']), 'hold' => $d['hold'], 'edited' => $d['editedAt'] !== null, 'wroteSince' => $d['wroteSince'], 'release' => $d['release']],
                'coveredBy' => $covered[(int) $r['id']] ?? null,
                // Austin 2026-12-30: what the report has been scored, on its row (ReportCredits::marks).
                'credit' => $marks[(int) $r['id']] ?? null,
            ] + (isset($matches[(int) $r['id']]) ? ['match' => $matches[(int) $r['id']]] : []);
        }
        return Response::json([
            'q' => $q,
            'tickets' => $out,
            'counts' => $store->counts() + ['drafts' => count($drafts), 'unscored' => $credits->unscoredCount()],
            'more' => $list['more'],
            'total' => $list['total'],
            'legacy' => (new TicketMigration($this->minn->db))->pending(),
        ])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, '/groddle/v1/admin/tickets/{id:\d+}', policy: new Policy(Access::Cap, self::ADMIN))]
    public function show(Request $request, string $id): Response
    {
        $row = $this->ticket((int) $id);
        $this->store()->markRead((int) $row['id'], TicketStore::ADMIN, time());
        return $this->thread((int) $row['id']);
    }

    #[Route(Method::Get, '/groddle/v1/admin/tickets/drafts', policy: new Policy(Access::Cap, self::ADMIN))]
    public function draftList(Request $request): Response
    {
        $out = [];
        foreach ($this->drafts()->all() as $id => $d) {
            $row = $this->ticket($id);
            $player = (int) $row['player_user_id'];
            $out[] = ['ticket' => $id, 'subject' => (string) $row['subject'], 'status' => (string) $row['status'], 'player' => ['id' => $player, 'name' => $this->nameOf($player)]] + $d;
        }
        return Response::json(['drafts' => $out])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Put, '/groddle/v1/admin/tickets/{id:\d+}/draft', policy: new Policy(Access::Cap, self::ADMIN))]
    public function draft(Request $request, string $id): Response
    {
        $this->admin();
        $body = $request->json();
        return Response::json(['draft' => $this->drafts()->save($this->ticket((int) $id), $body, ($body['by'] ?? '') === 'agent', time())])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Delete, '/groddle/v1/admin/tickets/{id:\d+}/draft', policy: new Policy(Access::Cap, self::ADMIN))]
    public function dropDraft(Request $request, string $id): Response
    {
        $this->admin();
        $row = $this->ticket((int) $id);
        return $this->thread((int) $row['id'], ['text' => $this->drafts()->take((int) $row['id']) ? 'Draft discarded. Nothing was sent.' : 'There is no draft here any more.']);
    }

    #[Route(Method::Post, '/groddle/v1/admin/tickets/{id:\d+}/draft/send', policy: new Policy(Access::Cap, self::ADMIN))]
    public function sendDraft(Request $request, string $id): Response
    {
        $admin = $this->admin();
        $row = $this->ticket((int) $id);
        $d = $this->drafts()->find((int) $row['id']) ?? throw new RestError('groddle_draft_gone', 'There is no draft here any more.', 404);
        if (($request->json()['release'] ?? false) === true) {
            if ($d['hold']) {
                throw new RestError('groddle_draft_held', 'That reply is held back.', 409);
            }
            if ($d['wroteSince']) {
                throw new RestError('groddle_draft_since', 'The player has written since that reply was drafted. Read it first.', 409);
            }
        }
        // Taken before it is sent, as it was read: two sends at once are one message.
        if (!$this->drafts()->take((int) $row['id'], $d['rev'])) {
            throw new RestError('groddle_draft_moved', 'This draft changed just now. Nothing was sent.', 409, ['draft' => $this->drafts()->find((int) $row['id'])]);
        }
        $sent = $this->say($admin, $row, $d['message'], $d['email'], time());
        $left = [];
        $closed = 0;
        foreach ($d['closes'] as $also) {
            $other = $this->store()->find($also);
            if ($other === null || $other['status'] === TicketStore::CLOSED) {
                continue;
            }
            if ($also !== (int) $row['id'] && $other['last_author_role'] === TicketStore::PLAYER && SaveShape::time((string) $other['last_message_at']) > $d['updatedAt']) {
                $left[] = $also;
                continue;
            }
            $this->shut($admin, $other, $also !== (int) $row['id'] ? (int) $row['id'] : null);
            $closed++;
        }
        $text = $sent['text'] . ($closed > 1 ? " Closed {$closed} reports." : ($closed === 1 ? ' Closed.' : '')) . ($left === [] ? '' : ' Left open, they wrote since: #' . implode(', #', $left) . '.');
        return $this->thread((int) $row['id'], ['delivery' => $sent['delivery'], 'text' => $text, 'left' => $left]);
    }

    #[Route(Method::Post, '/groddle/v1/admin/tickets/{id:\d+}/reply', policy: new Policy(Access::Cap, self::ADMIN))]
    public function reply(Request $request, string $id): Response
    {
        $admin = $this->admin();
        $row = $this->ticket((int) $id);
        $body = $request->json();
        $message = BugReports::message($body['message'] ?? null, TicketStore::MAX_ADMIN_MESSAGE, 'groddle_ticket_long');
        if ($message === '') {
            throw new RestError('groddle_ticket_empty', 'Write your reply first.', 400);
        }
        // Don't email: the console's checkbox sends "email": false.
        $sent = $this->say($admin, $row, $message, ($body['email'] ?? true) !== false, time());
        $this->drafts()->take((int) $row['id']); // this was the reply
        return $this->thread((int) $row['id'], $sent);
    }

    /** An administrator's message in a report, and the player's email about it. @return array{delivery: string, text: string} */
    private function say(UserRecord $admin, array $row, string $message, bool $email, int $now): array
    {
        $waiting = $email && $this->mailWaiting($row);
        $this->store()->add((int) $row['id'], $admin->id, TicketStore::ADMIN, $message, $now);
        $delivery = !$email ? 'note' : ($waiting ? 'unread' : $this->mail((int) $row['player_user_id'], (int) $row['id'], (string) $row['subject'], $message, $now));
        $player = (int) $row['player_user_id'];
        AdminConsole::recordAction($this->minn->db, $admin->id, $player, 'reply', ['ticket' => (int) $row['id'], 'subject' => (string) $row['subject'], 'text' => $message], $delivery, $now);
        $name = $this->nameOf($player);
        $text = match ($delivery) {
            'mailed' => "Replied. {$name} has an email about it.",
            'note' => "Note added. {$name} sees it in the game; no email went.",
            'unread' => "Replied. {$name} has not read your last reply yet, so no new email went.",
            'busy' => "Replied. The site is at its hourly email limit, so {$name} was not emailed; they see it in the game.",
            default => "Replied, but the email to {$name} did not send; they see it in the game.",
        };
        return ['delivery' => $delivery, 'text' => $text];
    }

    #[Route(Method::Post, '/groddle/v1/admin/tickets/{id:\d+}/close', policy: new Policy(Access::Cap, self::ADMIN))]
    public function close(Request $request, string $id): Response
    {
        $admin = $this->admin();
        $row = $this->ticket((int) $id);
        $this->shut($admin, $row);
        return $this->thread((int) $row['id'], ['text' => 'Closed.']);
    }

    private function shut(UserRecord $admin, array $row, ?int $coveredBy = null): void
    {
        $this->store()->setStatus((int) $row['id'], TicketStore::CLOSED, time(), TicketStore::ADMIN);
        $meta = ['ticket' => (int) $row['id'], 'subject' => (string) $row['subject']];
        if ($coveredBy !== null) {
            $meta['coveredBy'] = $coveredBy;
        }
        AdminConsole::recordAction($this->minn->db, $admin->id, (int) $row['player_user_id'], 'close', $meta, 'stored');
    }

    #[Route(Method::Post, '/groddle/v1/admin/tickets/{id:\d+}/reopen', policy: new Policy(Access::Cap, self::ADMIN))]
    public function reopen(Request $request, string $id): Response
    {
        $admin = $this->admin();
        $row = $this->ticket((int) $id);
        $this->store()->setStatus((int) $row['id'], TicketStore::statusAfter((string) $row['last_author_role']), time());
        AdminConsole::recordAction($this->minn->db, $admin->id, (int) $row['player_user_id'], 'reopen', ['ticket' => (int) $row['id'], 'subject' => (string) $row['subject']], 'stored');
        return $this->thread((int) $row['id'], ['text' => 'Open again.']);
    }

    #[Route(Method::Post, '/groddle/v1/admin/tickets/{id:\d+}/working', policy: new Policy(Access::Cap, self::ADMIN))]
    public function working(Request $request, string $id): Response
    {
        $admin = $this->admin();
        $row = $this->ticket((int) $id);
        $on = ($request->json()['working'] ?? true) !== false;
        $this->store()->setStatus((int) $row['id'], TicketStore::workingStatus($on, (string) $row['last_author_role']), time());
        AdminConsole::recordAction($this->minn->db, $admin->id, (int) $row['player_user_id'], 'working', ['ticket' => (int) $row['id'], 'subject' => (string) $row['subject'], 'on' => $on], 'stored');
        return $this->thread((int) $row['id'], ['text' => $on ? 'Marked working on it.' : 'No longer marked working on it.']);
    }

    /** A reaction on (or off) any report message, as the administrator: not a reply, so nothing else changes. */
    #[Route(Method::Post, '/groddle/v1/admin/tickets/{id:\d+}/messages/{message:\d+}/reactions', policy: new Policy(Access::Cap, self::ADMIN))]
    public function react(Request $request, string $id, string $message): Response
    {
        $admin = $this->admin();
        $row = $this->ticket((int) $id);
        $body = $request->json();
        $reactions = new TicketReactions($this->minn->db);
        $reactions->toggle((int) $row['id'], (int) $message, $admin->id, TicketStore::ADMIN, $body['e'] ?? null, ($body['on'] ?? true) !== false, time());
        return Response::json(['message' => (int) $message, 'reactions' => $reactions->ofMessage((int) $row['id'], (int) $message, $admin->id)])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, '/groddle/v1/admin/tickets/migrate', policy: new Policy(Access::Cap, self::ADMIN))]
    public function migrate(Request $request): Response
    {
        $admin = $this->admin();
        $r = (new TicketMigration($this->minn->db))->run();
        AdminConsole::recordAction($this->minn->db, $admin->id, 0, 'migrate', ['made' => $r['made'], 'already' => $r['already']], 'stored');
        $text = $r['made'] === 0
            ? 'Every old report is already a ticket.'
            : ($r['made'] === 1 ? 'Brought in 1 old report as a ticket.' : "Brought in {$r['made']} old reports as tickets.");
        return Response::json(['made' => $r['made'], 'already' => $r['already'], 'posts' => $r['posts'], 'text' => $text]);
    }

    /**
     * Whether the player has an emailed reply in this ticket they have not
     * read yet: news they have not read, and a 'mailed' reply logged for it
     * since they last read it. A note (delivery note) never counts, so a
     * reply after a note still emails.
     */
    private function mailWaiting(array $row): bool
    {
        if (!TicketStore::unreadFor($row, TicketStore::PLAYER)) {
            return false;
        }
        $db = $this->minn->db;
        $read = $row['player_read_at'] ?? null;
        $sql = 'SELECT COUNT(*) FROM ' . $db->table(AdminConsole::ACTIONS) . " WHERE player_user_id = ? AND kind = 'reply' AND delivery = 'mailed' AND detail LIKE ?";
        $args = [(int) $row['player_user_id'], '{"ticket":' . (int) $row['id'] . ',%'];
        if ($read !== null) {
            $sql .= ' AND at > ?';
            $args[] = (string) $read;
        }
        return (int) $db->value($sql, $args) > 0;
    }

    /** Mails the player that an administrator replied: mailed | busy | failed. */
    private function mail(int $player, int $ticket, string $subject, string $message, int $now): string
    {
        $db = $this->minn->db;
        // The login's address (Logins): an extra character's own is never delivered.
        $email = (string) ($db->value('SELECT user_email FROM ' . $db->table('users') . ' WHERE ID = ?', [(new Logins($db))->loginOf($player)]) ?? '');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'failed';
        }
        $limits = new MailLimits($db, $this->minn->site);
        if ($limits->overHourCap($now, 'report reply')) {
            return 'busy';
        }
        $home = rtrim((string) ($this->minn->site->option('home') ?? ''), '/');
        $from = (string) ($this->minn->site->option('groddle_mail_from') ?? '');
        // The character's name, else the display name: never the username underneath.
        $name = (string) ($db->value('SELECT name FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$player]) ?? '');
        $name = $name !== '' ? $name : (string) ($db->value('SELECT display_name FROM ' . $db->table('users') . ' WHERE ID = ?', [$player]) ?? '');
        [$mailSubject, $html, $headers] = PlayerMail::ticketReply($home, $from, $name, $subject, $message, $home . '/play/online/#report=' . $ticket);
        $sent = $this->minn->accounts()->mail($email, $mailSubject, $html, $headers);
        $limits->record(MailLimits::REPLY, $email, '', $sent, $now);
        return $sent ? 'mailed' : 'failed';
    }

    private function thread(int $id, array $extra = []): Response
    {
        $store = $this->store();
        $row = (array) $store->find($id);
        $names = (new Characters($this->minn->db))->namesOf([(int) $row['player_user_id']]);
        $report = PlayerReports::forTicket($this->minn->db, $id, $this->streetIndex());
        $rowReport = $report === null ? [] : [$id => $report['reported'] + [
            'category' => $report['category'] ?? 'general',
            'source' => $report['source'] ?? 'public',
            'urgent' => ($report['urgent'] ?? false) === true,
        ]];
        return Response::json($extra + [
            'ticket' => $this->row($row, $names, $rowReport, Team::of($this->minn->db, [(int) $row['player_user_id']])),
            'messages' => (new TicketReactions($this->minn->db))->attach($id, TicketStore::messagesOut($store->messages($id), $store->revisions($id), $store->messagePictures($id), $store->messageFiles($id), TicketStore::contextOf($row), (int) ($store->first($id)['id'] ?? 0)), (int) ($this->minn->user()?->id ?? 0)),
            'context' => (object) TicketStore::contextOf($row),
            'picture' => $store->pictureOut($id),
            'draft' => $this->drafts()->find($id),
            'coveredBy' => TicketDrafts::covered($this->drafts()->all())[$id] ?? null,
            'playerReport' => $report,
            // calls1203: a report of a note listed at the Auction House, with its listing as it is now (AdminAuctions).
            'auctionReport' => AdminAuctions::forContext($this->minn->db, TicketStore::contextOf($row)),
            // I845: a report of a seller's slip on a shop box, with the slip there now (BoxSlips).
            'slipReport' => BoxSlips::forContext($this->minn->db, TicketStore::contextOf($row)),
        ])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * @param array<int, array{id: int, name: string}> $reported ticket id => the player it reports (PlayerReports::reportedOf)
     * @param list<int> $team the team's ids among the players (Team::of)
     */
    private function row(array $r, array $names, array $reported = [], array $team = []): array
    {
        $player = (int) $r['player_user_id'];
        $closedBy = TicketStore::closedBy($r);
        $about = $reported[(int) $r['id']] ?? null;
        return TicketStore::summary($r, TicketStore::ADMIN) + [
            'player' => ['id' => $player, 'name' => (string) ($names[$player] ?? "#{$player}"), 'admin' => in_array($player, $team, true)],
            'closedBy' => $closedBy,
            'closedAt' => $closedBy !== null && ($r['closed_at'] ?? null) ? SaveShape::time((string) $r['closed_at']) : null,
        ] + ($about === null ? [] : ['playerReport' => [
            'reported' => ['id' => (int) $about['id'], 'name' => (string) $about['name']],
            'category' => (string) ($about['category'] ?? 'general'),
            'source' => (string) ($about['source'] ?? 'public'),
            'urgent' => ($about['urgent'] ?? false) === true,
        ]]);
    }

    /** The game's street index (names for the places a report's lines were said). */
    private function streetIndex(): array
    {
        $file = StaticRoot::fromSite($this->minn)->dir . '/assets/streets/index.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data['streets'] ?? null) ? $data['streets'] : [];
    }

    private function ticket(int $id): array
    {
        $row = $this->store()->find($id);
        if ($row === null) {
            throw new RestError('groddle_ticket_missing', 'No report has that id.', 404);
        }
        return $row;
    }

    private function nameOf(int $player): string
    {
        return (string) ((new Characters($this->minn->db))->namesOf([$player])[$player] ?? 'there');
    }

    private function admin(): UserRecord
    {
        $admin = $this->minn->user();
        if ($admin === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        return $admin;
    }

    private function drafts(): TicketDrafts
    {
        return new TicketDrafts($this->minn->db);
    }

    private function store(): TicketStore
    {
        return new TicketStore($this->minn->db);
    }
}
