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
 * A player's report of another player (register G872, report #417, Austin 2026-11-16: "public chat
 * only, never IMs"): Report on the player menu in the game (under Block), as
 * Glitch's Report Abuse (glitch-client TSFrontController.as startReportAbuseDialog 2645-2680,
 * reportAbuse 2602-2630; InteractionMenuController.as 869-875).
 *
 *   POST groddle/v1/players/{id}/report  {"note"?}   (signed in)
 *        201 {"status":"reported","ticket":id,"lines":n}
 *        400 groddle_report_self, 404 groddle_report_no_player, 429 groddle_report_again (that player,
 *        within PER_TARGET_SECONDS), groddle_report_slow (PER_DAY in a day, or the bug reports' limits)
 *
 * A report is a ticket like a bug report or a note report (TicketStore: the reporter's Reports sheet,
 * where the administrators can answer; the console's Reports tab, AdminTickets), with the reporter's
 * note in its first message, and a row of TABLE beside it: who was reported and the public chat lines
 * the reporter could see in the last half hour, which the realtime server answers from its chat log
 * (groddle-afternoon-server reports.go, the signed report_lines call: street chat where the reporter
 * stood, the Global, Live Help and Trade channels they are in, party lines sent to them). The chat log
 * never holds an IM, and lines() keeps only those three kinds. A report made from an IM conversation
 * (source im) is the one way an IM reaches anyone else: it carries the reporter's whole conversation
 * with that player (ChatHistory::imReportSnapshot), for the administrators only, never Grok Bot's token
 * (Austin 2026-12-18, replacing 2026-11-09's "never IMs"; the privacy policy and the report window say
 * so). The lines are kept apart from the
 * message so the reporter's edit of their words (Tickets edit) never touches them, and only the
 * administrators see them (AdminTickets thread "playerReport"); the reporter's own Reports sheet shows
 * their words. Names only: no email, IP or login reaches what is shown.
 *
 * Limits are per login (Logins: a player's characters count together): PER_DAY reports a day and one
 * report of the same player each PER_TARGET_SECONDS (Garden Gnome reports apart: gnomeReports), on top of the bug reports' own (a report is a ticket).
 */
final readonly class PlayerReports
{
    public const TABLE = 'groddle_player_reports';

    public const NOTE_MAX = 500;
    /** Player reports from one login in a day. */
    public const PER_DAY = 5;
    /** One report of the same player from one login this often. */
    public const PER_TARGET_SECONDS = 3600;
    /** Lines kept with a report (reports.go reportMaxLines). */
    public const LINES_MAX = 50;
    /** The chat kinds a public realtime report may carry: never an IM. */
    public const KINDS = ['local', 'channel', 'party'];
    /** All chat kinds that linesOut() can render in the console (including participant-flagged IM and Group snapshots). */
    public const ALL_KINDS = ['local', 'channel', 'party', 'im', 'group'];
    /** Allowed report sources. */
    public const SOURCES = ['public', 'im', 'group'];
    /** Allowed report reason categories. */
    public const CATEGORIES = [
        'general' => 'Other / General report',
        'harassment' => 'Harassment or spam',
        'inappropriate' => 'Inappropriate content',
        'child_safety' => 'Child safety / minor at risk',
        'urgent_harm' => 'Self-harm or urgent threat',
    ];
    /** Urgent safety categories that trigger an immediate admin email alert and moderation queue flag. */
    public const URGENT_CATEGORIES = ['child_safety', 'urgent_harm'];
    /** Emergency daily cap when filing urgent safety reports. */
    public const URGENT_PER_DAY = 20;
    /** The channels a public realtime report may name (reports.go reportChannels): no group chat. */
    public const CHANNELS = ['global', 'help', 'newbie', 'trade'];
    /** The window the realtime server reads, in seconds (reports.go reportWindow). */
    public const WINDOW = 1800;
    /** How a Garden Gnome report's context_ref starts (DoorGnomes: gnome:<street>:<lot>). */
    public const GNOME = 'gnome:';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, '/groddle/v1/players/{id:[1-9][0-9]{0,18}}/report', policy: new Policy(Access::SignedIn))]
    public function report(Request $request, string $id): Response
    {
        return $this->take($request->json(), (int) $id);
    }

    /** A report the site writes itself, with these words (I806: an old name on a profile that is not true). */
    public function file(int $reported, string $note): Response
    {
        return $this->take(['note' => $note], $reported);
    }

    /** @param array<string, mixed> $body */
    private function take(array $body, int $reported): Response
    {
        $user = $this->minn->user();
        if ($user === null) {
            throw new RestError('groddle_feedback_signed_out', 'Sign in to send us feedback.', 401);
        }
        $db = $this->minn->db;
        $logins = new Logins($db);
        if ($reported === $user->id || $logins->sameLogin($reported, $user->id)) {
            throw new RestError('groddle_report_self', 'You can\'t report yourself.', 400);
        }
        $name = (new Characters($db))->namesOf([$reported])[$reported] ?? null;
        if ($name === null) {
            throw new RestError('groddle_report_no_player', 'That player could not be found.', 404);
        }
        $now = time();
        $login = $logins->loginOf($user->id);
        $t = $db->table(self::TABLE);
        $category = self::cleanCategory($body['category'] ?? null);
        $urgent = self::isUrgent($category);
        $source = self::cleanSource($body['source'] ?? null);
        $groupId = is_int($body['groupId'] ?? null) ? $body['groupId'] : (is_string($body['groupId'] ?? null) && ctype_digit($body['groupId']) ? (int) $body['groupId'] : 0);
        $alsoBlock = ($body['alsoBlock'] ?? false) === true;

        // A report on a Garden Gnome's words keeps its owner too (DoorGnomes::report): it is counted apart, or a
        // player report refused as a second one would tell the reporter whose gnome that was.
        $players = self::hasMetaColumns($db) ? " AND context_ref NOT LIKE '" . self::GNOME . "%'" : '';
        $today = (int) $db->value("SELECT COUNT(*) FROM {$t} WHERE reporter_login = ? AND created_at >= ?{$players}", [$login, gmdate('Y-m-d H:i:s', $now - 86400)]);
        $again = (int) $db->value("SELECT COUNT(*) FROM {$t} WHERE reporter_login = ? AND reported_id = ? AND created_at >= ?{$players}", [$login, $reported, gmdate('Y-m-d H:i:s', $now - self::PER_TARGET_SECONDS)]);
        $store = new TicketStore($db);
        $tickets = $store->openedSince($user->id, BugReports::WINDOW, $now) >= BugReports::PER_WINDOW || $store->openedSince($user->id, 86400, $now) >= BugReports::PER_DAY;
        $refused = self::refusal($today, $again, $tickets, $urgent);
        if ($refused !== null) {
            throw new RestError($refused, self::refusalText($refused, $name), 429);
        }
        $note = BugReports::clean(is_string($body['note'] ?? null) ? $body['note'] : '', self::NOTE_MAX, true);
        $contextRef = '';
        if ($source === 'im') {
            [$a, $b] = $user->id < $reported ? [$user->id, $reported] : [$reported, $user->id];
            $contextRef = "im:{$a}:{$b}";
            // The whole conversation (Austin 2026-12-18: "I don't think the last 30 messages is enough";
            // reporting grants the administrators the review of every IM with this player, the privacy
            // policy says so and the report window tells the reporter before they send).
            $got = ['status' => 'im', 'lines' => ChatHistory::imReportSnapshot($db, $user->id, $reported)];
        } elseif ($source === 'group') {
            if (BuddyChats::is($groupId) ? !BuddyChats::has($db, $groupId, $user->id) : ($groupId <= 0 || !Groups::memberOf($db, $groupId, $user->id))) {
                throw new RestError('groddle_report_group', 'You can only report group chat for a group you belong to.', 403);
            }
            $contextRef = "group:{$groupId}";
            $got = ['status' => 'group', 'lines' => ChatHistory::groupReportSnapshot($db, $groupId, $reported, 30)];
        } else {
            $answer = (new RealtimeCall($this->minn))->post('report_lines', ['reporter' => $user->id, 'reported' => $reported, 'name' => $name]);
            $got = self::lines($answer);
        }
        $ticket = $store->open($user->id, self::message($name, $note, $category, $source), BugReports::context(['page' => "player-report:{$reported}:{$source}"]), $now);
        if ($ticket <= 0) {
            throw new RestError('groddle_feedback_failed', 'That didn\'t send. Try again in a moment.', 500);
        }
        $linesJson = json_encode($got['lines'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        if (self::hasMetaColumns($db)) {
            $db->execute("INSERT INTO {$t} (ticket_id, reporter_id, reporter_login, reported_id, category, source, context_ref, lines_status, chat_lines, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", [
                $ticket, $user->id, $login, $reported, $category, $source, $contextRef, $got['status'], $linesJson, $stamp,
            ]);
        } else {
            $db->execute("INSERT INTO {$t} (ticket_id, reporter_id, reporter_login, reported_id, lines_status, chat_lines, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)", [
                $ticket, $user->id, $login, $reported, $got['status'], $linesJson, $stamp,
            ]);
        }
        $blocked = false;
        if ($alsoBlock) {
            Buddies::blockPlayer($this->minn, $user->id, $reported);
            $blocked = true;
        }
        if ($urgent) {
            ModReports::flag($db, $reported, 'urgent_safety', 1, 86400);
            $reporterName = (new Characters($db))->namesOf([$user->id])[$user->id] ?? "#{$user->id}";
            $this->alertAdminUrgent($ticket, $category, $source, $reporterName, $name);
        }
        Greeters::afterComplaint($this->minn, $user->id, $reported, 'reported'); // a new player reporting the greeter who came: no more badge (ours)
        return Response::json([
            'status' => 'reported',
            'ticket' => $ticket,
            'lines' => count($got['lines']),
            'category' => $category,
            'source' => $source,
            'urgent' => $urgent,
            'blocked' => $blocked,
        ], 201);
    }

    /** PURE: normalizes a report category to one of CATEGORIES (default 'general'). */
    public static function cleanCategory(mixed $raw): string
    {
        $c = is_string($raw) ? strtolower(trim($raw)) : '';
        return isset(self::CATEGORIES[$c]) ? $c : 'general';
    }

    /** PURE: true for urgent safety categories (child_safety, urgent_harm). */
    public static function isUrgent(string $category): bool
    {
        return in_array($category, self::URGENT_CATEGORIES, true);
    }

    /** PURE: normalizes a report source to one of SOURCES (default 'public'). */
    public static function cleanSource(mixed $raw): string
    {
        $s = is_string($raw) ? strtolower(trim($raw)) : '';
        return in_array($s, self::SOURCES, true) ? $s : 'public';
    }

    /** Sends an immediate high-priority email to admin_email for urgent safety reports (no raw chat text in email). */
    private function alertAdminUrgent(int $ticket, string $category, string $source, string $reporterName, string $reportedName): void
    {
        $to = trim((string) ($this->minn->site->option('admin_email') ?? ''));
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        $home = rtrim((string) ($this->minn->site->option('home') ?? 'https://groddleafternoon.com'), '/');
        $from = (string) ($this->minn->site->option('groddle_mail_from') ?? '');
        $catLabel = self::CATEGORIES[$category] ?? $category;
        $url = "{$home}/console/reports/{$ticket}/";
        $subject = "[URGENT SAFETY] Report #{$ticket}: {$catLabel}";
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = '<p><strong>Urgent safety report filed on Groddle Afternoon</strong></p>'
            . '<ul>'
            . '<li><strong>Ticket:</strong> #' . $ticket . '</li>'
            . '<li><strong>Category:</strong> ' . $esc($catLabel) . '</li>'
            . '<li><strong>Source:</strong> ' . $esc($source) . '</li>'
            . '<li><strong>Reporter:</strong> ' . $esc($reporterName) . '</li>'
            . '<li><strong>Reported player:</strong> ' . $esc($reportedName) . '</li>'
            . '</ul>'
            . '<p>Review the report and attached context in the admin console:<br><a href="' . $esc($url) . '">' . $esc($url) . '</a></p>'
            . '<p><small>Message text is omitted from email for privacy and security.</small></p>';
        $headers = ['Content-Type: text/html; charset=UTF-8'];
        if ($from !== '') {
            $headers[] = "From: {$from}";
        }
        try {
            SiteMail::send($this->minn, $to, $subject, $html, $headers);
        } catch (\Throwable) {
            // Never fail saving a safety report if email delivery glitches.
        }
    }

    private static function hasMetaColumns(Db $db): bool
    {
        return $db->value(
            'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1',
            [$db->table(self::TABLE), 'category']
        ) !== null;
    }

    /**
     * What a login has already sent about Garden Gnomes since `$since`: how many reports, and whether one
     * was this door with these same words. Only the door and the words count, never whose gnome it is:
     * the answer can't tell a reporter that a door changed hands, and new words can be reported at once.
     *
     * @param list<string> $phrases
     * @return array{today: int, already: bool}
     */
    public static function gnomeReports(Db $db, int $login, string $ref, array $phrases, string $since): array
    {
        $rows = $db->rows('SELECT context_ref, chat_lines FROM ' . $db->table(self::TABLE) . " WHERE reporter_login = ? AND context_ref LIKE '" . self::GNOME . "%' AND created_at >= ?", [$login, $since]);
        $already = false;
        foreach ($rows as $row) {
            $lines = json_decode((string) $row['chat_lines'], true);
            $already = $already || ((string) $row['context_ref'] === $ref && is_array($lines) && array_column($lines, 'text') === $phrases);
        }
        return ['today' => count($rows), 'already' => $already];
    }

    /** PURE: why a report is refused (a RestError code), or null: the day's count, the same player within the hour, the tickets' limits. */
    public static function refusal(int $today, int $sameTarget, bool $ticketsFull, bool $urgent = false): ?string
    {
        if ($sameTarget > 0) {
            return 'groddle_report_again';
        }
        if ($urgent) {
            return $today >= self::URGENT_PER_DAY ? 'groddle_report_slow' : null;
        }
        if ($today >= self::PER_DAY || $ticketsFull) {
            return 'groddle_report_slow';
        }
        return null;
    }

    public static function refusalText(string $code, string $name): string
    {
        return $code === 'groddle_report_again'
            ? "You reported {$name} a little while ago. The administrators have it; you can add to it from your Reports."
            : 'You have sent a few reports already today. Try again tomorrow, or add to one from your Reports.';
    }

    /** PURE: the report's first message (its first line is the ticket's subject): who, and the reporter's words. */
    public static function message(string $name, string $note, string $category = 'general', string $source = 'public'): string
    {
        $cat = self::cleanCategory($category);
        $src = self::cleanSource($source);
        $prefix = self::isUrgent($cat) ? '[URGENT SAFETY] ' : '';
        $headline = "{$prefix}Reporting a player: {$name}";
        $meta = $cat !== 'general' ? ('Reason: ' . (self::CATEGORIES[$cat] ?? $cat)) : '';
        $footer = match ($src) {
            'im' => "Your whole IM conversation with {$name} (including edits) goes with this report for the administrators to review.",
            'group' => 'The recent messages from this group chat (including recent edits) go with this report for administrator review.',
            default => 'The public chat you could see goes with it (street chat, Global, Live Help, Trade and party lines from the last 30 minutes). IMs never do.',
        };
        $parts = [$headline];
        if ($meta !== '') {
            $parts[] = $meta;
        }
        $parts[] = '';
        $parts[] = $note === '' ? '(No note.)' : $note;
        $parts[] = '';
        $parts[] = $footer;
        return implode("\n", $parts);
    }

    /**
     * PURE: the realtime server's report_lines answer as kept: status ok (lines), off (no chat log) or down
     * (no answer), and at most LINES_MAX lines of the three public kinds (anything else is dropped: an IM
     * can never be kept), each cut to what a chat line can hold, the newest kept.
     *
     * @return array{status: string, lines: list<array<string, mixed>>}
     */
    public static function lines(mixed $answer): array
    {
        $status = is_array($answer) ? ($answer['status'] ?? null) : null;
        if ($status === 'off') {
            return ['status' => 'off', 'lines' => []];
        }
        if ($status !== 'ok' || !is_array($answer['lines'] ?? null)) {
            return ['status' => 'down', 'lines' => []];
        }
        $str = static fn (mixed $v, int $max): string => is_string($v) ? BugReports::clean($v, $max, false) : '';
        $out = [];
        foreach ($answer['lines'] as $l) {
            if (!is_array($l)) {
                continue;
            }
            $kind = $l['kind'] ?? null;
            $where = $l['where'] ?? null;
            $id = $l['id'] ?? null;
            if (!in_array($kind, self::KINDS, true) || !is_string($where) || preg_match('/^[A-Za-z0-9_-]{1,40}$/', $where) !== 1 || !is_int($id) || $id <= 0) {
                continue;
            }
            if ($kind === 'channel' && !in_array($where, self::CHANNELS, true)) {
                continue;
            }
            $at = is_string($l['at'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?Z$/', $l['at']) === 1 ? $l['at'] : '';
            $out[] = [
                'at' => $at,
                'kind' => $kind,
                'where' => $where,
                'id' => $id,
                'name' => $str($l['name'] ?? null, 64),
                'text' => $str($l['text'] ?? null, ChatHistory::TEXT_MAX),
                'shown' => ($l['filtered'] ?? false) === true ? $str($l['shown'] ?? null, ChatHistory::TEXT_MAX) : '',
                'deleted' => ($l['deleted'] ?? false) === true,
                'reported' => ($l['reported'] ?? false) === true,
            ];
        }
        return ['status' => 'ok', 'lines' => array_slice($out, -self::LINES_MAX)];
    }

    // For the administrators (AdminTickets)

    /**
     * The reported player of each of these tickets that is a player report: ticket id => {id, name}.
     *
     * @param list<int> $tickets
     * @return array<int, array{id: int, name: string}>
     */
    public static function reportedOf(Db $db, array $tickets): array
    {
        $tickets = array_values(array_unique(array_filter($tickets, static fn (int $id): bool => $id > 0)));
        if ($tickets === []) {
            return [];
        }
        $hasMeta = self::hasMetaColumns($db);
        $cols = $hasMeta ? 'ticket_id, reported_id, category, source' : 'ticket_id, reported_id';
        $rows = $db->rows("SELECT {$cols} FROM " . $db->table(self::TABLE) . ' WHERE ticket_id IN (?)', [$tickets]);
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['reported_id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['reported_id'];
            $cat = self::cleanCategory($r['category'] ?? 'general');
            $src = self::cleanSource($r['source'] ?? 'public');
            $out[(int) $r['ticket_id']] = [
                'id' => $id,
                'name' => (string) ($names[$id] ?? "#{$id}"),
                'category' => $cat,
                'source' => $src,
                'urgent' => self::isUrgent($cat),
            ];
        }
        // A report of a Snap (SnapModeration) is of this kind too: it reports the Snap's owner.
        return $out + SnapModeration::reportedOf($db, $tickets);
    }

    /**
     * A ticket's player report for the console's thread, or null when it is not one (a Snap report,
     * SnapModeration::forTicket, is one too: linesStatus "snap", no lines, and "snap"): who was reported
     * (as the game names them now), whether the lines came (linesStatus ok, off, down, im, group) and the lines,
     * oldest first, each with where it was said in words ($streets: the game's street index).
     *
     * @param array<string, mixed> $streets
     * @return array<string, mixed>|null
     */
    public static function forTicket(Db $db, int $ticket, array $streets): ?array
    {
        $row = $db->row('SELECT * FROM ' . $db->table(self::TABLE) . ' WHERE ticket_id = ?', [$ticket]);
        if ($row === null) {
            // A report of a Snap (SnapModeration): its owner, no chat lines, and the Snap.
            return SnapModeration::forTicket($db, $ticket, $streets);
        }
        $reported = (int) $row['reported_id'];
        $names = (new Characters($db))->namesOf([$reported]);
        $lines = json_decode((string) $row['chat_lines'], true);
        $cat = self::cleanCategory($row['category'] ?? 'general');
        $src = self::cleanSource($row['source'] ?? 'public');
        return [
            'reported' => ['id' => $reported, 'name' => (string) ($names[$reported] ?? "#{$reported}")],
            'category' => $cat,
            'categoryLabel' => self::CATEGORIES[$cat] ?? $cat,
            'source' => $src,
            'urgent' => self::isUrgent($cat),
            'linesStatus' => (string) $row['lines_status'],
            'windowMinutes' => intdiv(self::WINDOW, 60),
            'lines' => self::linesOut(is_array($lines) ? $lines : [], $streets),
        ];
    }

    /**
     * PURE: kept lines as the console shows them: where in words (AdminConsole::chatWhere), only the kept fields.
     *
     * @param array<string, mixed> $streets
     * @return list<array<string, mixed>>
     */
    public static function linesOut(array $lines, array $streets): array
    {
        $out = [];
        foreach ($lines as $l) {
            if (!is_array($l) || !in_array($l['kind'] ?? null, self::ALL_KINDS, true)) {
                continue;
            }
            $kind = (string) $l['kind'];
            $where = (string) ($l['where'] ?? '');
            $place = match ($kind) {
                'im' => 'Instant Message',
                'group' => 'Group Chat',
                default => AdminConsole::chatWhere($kind, $where, $streets, []),
            };
            $row = [
                'at' => (string) ($l['at'] ?? ''),
                'kind' => $kind,
                'place' => $place,
                'id' => (int) ($l['id'] ?? 0),
                'name' => (string) ($l['name'] ?? ''),
                'text' => (string) ($l['text'] ?? ''),
                'shown' => (string) ($l['shown'] ?? ''),
                'deleted' => ($l['deleted'] ?? false) === true,
                'reported' => ($l['reported'] ?? false) === true,
            ];
            if (is_array($l['revisions'] ?? null) && $l['revisions'] !== []) {
                $revs = [];
                foreach ($l['revisions'] as $rv) {
                    if (is_array($rv) && is_string($rv['text'] ?? null)) {
                        $revs[] = ['at' => (string) ($rv['at'] ?? ''), 'text' => (string) $rv['text']];
                    }
                }
                if ($revs !== []) {
                    $row['revisions'] = $revs;
                }
            }
            $out[] = $row;
        }
        return $out;
    }
}
