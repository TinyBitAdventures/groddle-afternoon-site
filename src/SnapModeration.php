<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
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
 * Report and Hide for Snaps (ours, Austin 2026-12-02, before the Snap Frame ships): until now nobody
 * could report a Snap itself (Report reached only a player, from the player menu) and an
 * administrator could not take a Snap down short of a ban. Glitch had no Snap reports either (its
 * Snaps lived on glitch.com, whose staff removed them by hand). The pattern is the ground notes'
 * (GroundNotes: a ticket for the report, the console for the removal).
 *
 *   POST groddle/v1/snaps/{owner}/{id}/report  {"why"?}   (signed in, a character)
 *        201 {"status":"reported","ticket":id} | 200 {"status":"already"}
 *        400 groddle_snap_report_self, 404 groddle_snap_missing (not shown to you: private, hidden,
 *        deleted, blocked either way), 429 groddle_feedback_slow
 *   A report is a ticket of the player-report kind (TicketStore; AdminTickets' "playerReport" with
 *   linesStatus "snap" and a "snap" block): the Snap's id, its caption, its owner and where it was
 *   taken in the first message, and the Snap's picture as the report's own picture, so it shows in
 *   the console's Reports tab and /groddle-check's digest with the picture. Never an IM. Once a login
 *   a Snap (TABLE), PER_DAY a login a day, on top of the bug reports' own limits.
 *
 *   GET  groddle/v1/admin/snaps?show=reported|public|hidden   (manage_options)
 *        {"snaps":[Row],"counts":{"reported":n,"hidden":n}}
 *   POST groddle/v1/admin/snap_hide {"id":n,"hidden":bool}
 *        {"id","hidden","text"}   404 groddle_admin_no_snap
 *   Row: {"id","owner":{id,name},"caption","street":{tsid,label},"public","hidden","reports","at"(ms),
 *         "small","picture","page"|null,"hiddenAt"(ms)|null}
 *
 * Hide sets the Snap's `hidden` (Snaps): it shows nowhere but to its owner, who sees it marked hidden
 * by moderators (their album, its page, an empty Snap Frame that says why). Un-hide puts it back as it
 * was (public or private, the owner's own choice, is untouched). Each is one groddle_admin_actions line
 * (kinds snap_hide, snap_unhide). Administrators see the pictures of the Snaps they moderate (adminMay:
 * a public, hidden or reported one; never a private Snap nobody reported).
 */
final readonly class SnapModeration
{
    public const TABLE = 'groddle_snap_reports';

    /** A report's own words, at most. */
    public const WHY_MAX = 500;

    /** Snap reports from one login in a day. */
    public const PER_DAY = 10;

    /** Rows the console's list shows. */
    public const LIST_MAX = 120;

    public const SHOWS = ['reported', 'public', 'hidden'];

    /** linesStatus on a Snap report's "playerReport" (PlayerReports::forTicket): no chat lines go with it. */
    public const LINES_STATUS = 'snap';

    private const ADMIN = 'manage_options';

    public const TEXT = [
        'self' => 'You can\'t report your own snap.',
        'missing' => 'That snap is no longer shown.',
        'slow' => 'Thanks! You have sent a few reports just now. Try again in a little while.',
        'failed' => 'That didn\'t send. Try again in a moment.',
        'noSnap' => 'Choose a snap first.',
    ];

    public function __construct(private Seams $minn)
    {
    }

    // —— Report ——

    #[Route(Method::Post, '/groddle/v1/snaps/{owner:[1-9][0-9]{0,18}}/{id:[1-9][0-9]{0,18}}/report', policy: new Policy(Access::SignedIn))]
    public function report(Request $request, string $owner, string $id): Response
    {
        $user = $this->minn->user();
        if ($user === null) {
            throw new RestError('groddle_feedback_signed_out', 'Sign in to send us feedback.', 401);
        }
        $db = $this->minn->db;
        $names = new Characters($db);
        if ($db->value('SELECT 1 FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$user->id]) === null) {
            throw new RestError('groddle_snap_none', 'Only multiplayer characters report snaps.', 403);
        }
        $who = (int) $owner;
        $logins = new Logins($db);
        if ($who === $user->id || $logins->sameLogin($who, $user->id)) {
            throw new RestError('groddle_snap_report_self', self::TEXT['self'], 400);
        }
        $row = Snaps::find($db, $who, (int) $id);
        // Only a Snap this reader is shown (public, not hidden, a listed owner, no block either way).
        if ($row === null || !Snaps::viewable($db, $user->id, $row)) {
            throw new RestError('groddle_snap_missing', self::TEXT['missing'], 404);
        }
        $t = $db->table(self::TABLE);
        $login = $logins->loginOf($user->id);
        if ($db->value("SELECT 1 FROM {$t} WHERE snap_id = ? AND reporter_login = ? LIMIT 1", [(int) $row['id'], $login]) !== null) {
            return Response::json(['status' => 'already']);
        }
        $now = time();
        $store = new TicketStore($db);
        $today = (int) $db->value("SELECT COUNT(*) FROM {$t} WHERE reporter_login = ? AND created_at >= ?", [$login, gmdate('Y-m-d H:i:s', $now - 86400)]);
        if ($today >= self::PER_DAY || $store->openedSince($user->id, BugReports::WINDOW, $now) >= BugReports::PER_WINDOW || $store->openedSince($user->id, 86400, $now) >= BugReports::PER_DAY) {
            throw new RestError('groddle_feedback_slow', self::TEXT['slow'], 429);
        }
        $body = $request->json();
        $why = BugReports::clean(is_string($body['why'] ?? null) ? $body['why'] : '', self::WHY_MAX, true);
        $hideLocation = Snaps::isLocationHidden($row);
        $street = $hideLocation ? '' : (string) $row['street'];
        $label = $hideLocation ? Snaps::HIDDEN_LOCATION : ($street === '' ? '' : GroundNotes::placeLabel($street, (new LedgerBoard($this->minn))->streetIndex()));
        $ownerName = $names->namesOf([$who])[$who] ?? "#{$who}";
        $slug = Profiles::slugs($db)[$who] ?? null;
        $message = self::reportMessage((int) $row['id'], $ownerName, $who, (string) $row['caption'], $label, $slug === null ? null : Snaps::page($slug, (int) $row['id']), $why);
        $context = BugReports::context(['street' => $street, 'streetName' => $label, 'page' => 'snap-report:' . $who . ':' . (int) $row['id']]);
        // The Snap's own picture goes with it: the report's picture (TicketPictures), as a bug report's.
        $bytes = Snaps::bytes($row, 'picture');
        $picture = $bytes === null ? null : ['bytes' => $bytes, 'width' => max(0, min(65535, (int) $row['width'])), 'height' => max(0, min(65535, (int) $row['height']))];
        $ticket = $store->open($user->id, $message, $context, $now, null, $picture);
        if ($ticket <= 0) {
            throw new RestError('groddle_feedback_failed', self::TEXT['failed'], 500);
        }
        $db->execute("INSERT IGNORE INTO {$t} (snap_id, reporter_login, reporter_id, owner_id, ticket_id, created_at) VALUES (?, ?, ?, ?, ?, ?)", [(int) $row['id'], $login, $user->id, $who, $ticket, gmdate('Y-m-d H:i:s', $now)]);
        return Response::json(['status' => 'reported', 'ticket' => $ticket], 201);
    }

    /**
     * PURE: a Snap report's first message (its first line is the ticket's subject): whose Snap, its
     * caption, where it was taken, its page, and why (the reporter's own words, when given).
     */
    public static function reportMessage(int $snap, string $owner, int $ownerId, string $caption, string $where, ?string $page, string $why): string
    {
        $lines = ["Reporting a snap by {$owner}", '', 'Caption: ' . ($caption === '' ? '(none)' : $caption), "Taken by: {$owner} (#{$ownerId})"];
        if ($where !== '') {
            $lines[] = "Taken on: {$where}";
        }
        $lines[] = "Snap: {$snap}" . ($page === null ? '' : " ({$page})");
        $lines[] = '';
        $lines[] = $why === '' ? 'Why: (no reason given)' : "Why: {$why}";
        $lines[] = 'The snap\'s picture goes with this report. An administrator can hide it in the console\'s Boards tab (Snaps).';
        return mb_substr(implode("\n", $lines), 0, BugReports::MAX_MESSAGE);
    }

    // —— For the administrators' Reports tab (PlayerReports, AdminTickets) ——

    /**
     * The owner of each of these tickets that is a Snap report: ticket id => {id, name}.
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
        $rows = $db->rows('SELECT ticket_id, owner_id FROM ' . $db->table(self::TABLE) . ' WHERE ticket_id IN (?)', [$tickets]);
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['owner_id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['owner_id'];
            $out[(int) $r['ticket_id']] = ['id' => $id, 'name' => (string) ($names[$id] ?? "#{$id}")];
        }
        return $out;
    }

    /**
     * A ticket's Snap report as the console's thread reads it ("playerReport"), or null when it is
     * not one: the owner as reported, no chat lines (linesStatus "snap"), and the Snap as it is now
     * (gone: deleted since; hidden; its picture and page for an administrator).
     *
     * @param array<string, mixed> $streets
     * @return array<string, mixed>|null
     */
    public static function forTicket(Db $db, int $ticket, array $streets): ?array
    {
        $r = $ticket > 0 ? $db->row('SELECT snap_id, owner_id FROM ' . $db->table(self::TABLE) . ' WHERE ticket_id = ?', [$ticket]) : null;
        if ($r === null) {
            return null;
        }
        $owner = (int) $r['owner_id'];
        $sid = (int) $r['snap_id'];
        $name = (new Characters($db))->namesOf([$owner])[$owner] ?? "#{$owner}";
        $row = Snaps::find($db, $owner, $sid);
        $snap = ['id' => $sid, 'gone' => $row === null];
        if ($row !== null) {
            $snap += self::rowOut($row + ['n' => 0], [$owner => $name], $streets, Profiles::slugs($db));
        }
        return [
            'reported' => ['id' => $owner, 'name' => $name],
            'linesStatus' => self::LINES_STATUS,
            'windowMinutes' => 0,
            'lines' => [],
            'snap' => $snap,
        ];
    }

    // —— The console ——

    #[Route(Method::Get, '/groddle/v1/admin/snaps', policy: new Policy(Access::Cap, self::ADMIN))]
    public function index(Request $request): Response
    {
        $show = $request->query('show');
        $show = in_array($show, self::SHOWS, true) ? $show : 'reported';
        $db = $this->minn->db;
        return Response::json(self::listFor($db, $show, (new LedgerBoard($this->minn))->streetIndex()))->withHeader('Cache-Control', 'no-store');
    }

    /**
     * The console's Snaps list: reported (any Snap someone reported, those still shown first), public
     * (every public Snap still shown, newest first) or hidden; and the counts for the tab.
     *
     * @param array<string, mixed> $streets
     * @return array{snaps: list<array<string, mixed>>, counts: array{reported: int, hidden: int}}
     */
    public static function listFor(Db $db, string $show, array $streets): array
    {
        $s = $db->table(Snaps::TABLE);
        $r = $db->table(self::TABLE);
        $n = "(SELECT COUNT(*) FROM {$r} rr WHERE rr.snap_id = s.id)";
        $last = "(SELECT MAX(rr.created_at) FROM {$r} rr WHERE rr.snap_id = s.id)";
        [$where, $order] = match ($show) {
            'public' => ['s.public = 1 AND s.hidden = 0', 's.id DESC'],
            'hidden' => ['s.hidden = 1', 's.hidden_at DESC, s.id DESC'],
            default => ["{$n} > 0", "(s.hidden = 0 AND s.public = 1) DESC, {$last} DESC, s.id DESC"],
        };
        $rows = $db->rows("SELECT s.id, s.user_id, s.file, s.street, s.caption, s.width, s.height, s.created_at, s.public, s.hidden, s.hidden_at, s.hide_location, {$n} AS n FROM {$s} s WHERE {$where} ORDER BY {$order} LIMIT " . self::LIST_MAX);
        $owners = array_values(array_unique(array_map(static fn (array $x): int => (int) $x['user_id'], $rows)));
        $names = $owners === [] ? [] : (new Characters($db))->namesOf($owners);
        $slugs = $owners === [] ? [] : Profiles::slugs($db);
        return [
            'snaps' => array_map(static fn (array $x): array => self::rowOut($x, $names, $streets, $slugs), $rows),
            'counts' => [
                'reported' => (int) $db->value("SELECT COUNT(DISTINCT s.id) FROM {$s} s JOIN {$r} rr ON rr.snap_id = s.id WHERE s.public = 1 AND s.hidden = 0"),
                'hidden' => (int) $db->value("SELECT COUNT(*) FROM {$s} WHERE hidden = 1"),
            ],
        ];
    }

    /**
     * PURE: one Snap as the console lists it. Its pictures are the profile's routes, which an
     * administrator may open for a Snap they moderate (adminMay).
     *
     * @param array<string, mixed> $row
     * @param array<int, string> $names
     * @param array<string, mixed> $streets
     * @param array<int, string> $slugs
     * @return array<string, mixed>
     */
    public static function rowOut(array $row, array $names, array $streets, array $slugs = []): array
    {
        $owner = (int) $row['user_id'];
        $id = (int) $row['id'];
        $street = (string) ($row['street'] ?? '');
        $public = (int) ($row['public'] ?? 0) === 1;
        $hidden = Snaps::isHidden($row);
        $hiddenAt = is_string($row['hidden_at'] ?? null) ? strtotime($row['hidden_at'] . ' UTC') : false;
        return [
            'id' => $id,
            'owner' => ['id' => $owner, 'name' => (string) ($names[$owner] ?? "#{$owner}")],
            'caption' => (string) ($row['caption'] ?? ''),
            'street' => ['tsid' => $street, 'label' => $street === '' ? '' : GroundNotes::placeLabel($street, $streets)],
            'hideLocation' => Snaps::isLocationHidden($row),
            'public' => $public,
            'hidden' => $hidden,
            'reports' => max(0, (int) ($row['n'] ?? 0)),
            'at' => (int) (strtotime((string) ($row['created_at'] ?? '') . ' UTC') * 1000),
            'width' => (int) ($row['width'] ?? 0),
            'height' => (int) ($row['height'] ?? 0),
            'small' => Snaps::url($owner, $id, 'small'),
            'picture' => Snaps::url($owner, $id),
            'page' => $public && isset($slugs[$owner]) ? Snaps::page($slugs[$owner], $id) : null,
            'hiddenAt' => $hidden && $hiddenAt ? $hiddenAt * 1000 : null,
        ];
    }

    #[Route(Method::Post, '/groddle/v1/admin/snap_hide', policy: new Policy(Access::Cap, self::ADMIN))]
    public function hide(Request $request): Response
    {
        $admin = $this->minn->user();
        if ($admin === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        $body = $request->json();
        $id = $body['id'] ?? null;
        $on = $body['hidden'] ?? null;
        if (!is_int($id) || $id <= 0 || !is_bool($on)) {
            throw new RestError('groddle_admin_no_snap', self::TEXT['noSnap'], 400);
        }
        $db = $this->minn->db;
        $out = self::setHidden($db, $id, $on, $admin->id, time(), (new LedgerBoard($this->minn))->streetIndex());
        if ($out === null) {
            throw new RestError('groddle_admin_no_snap', 'That snap is gone (its owner deleted it).', 404);
        }
        return Response::json($out);
    }

    /**
     * Hides a Snap (or shows it again) and records it (AdminConsole::recordAction, kinds snap_hide
     * and snap_unhide, the owner as the player): {id, hidden, text}, or null when there is no such Snap.
     *
     * @param array<string, mixed> $streets
     * @return array{id: int, hidden: bool, text: string}|null
     */
    public static function setHidden(Db $db, int $id, bool $on, int $admin, int $now, array $streets = []): ?array
    {
        $s = $db->table(Snaps::TABLE);
        $row = $db->row("SELECT id, user_id, street, caption, public, hidden FROM {$s} WHERE id = ?", [$id]);
        if ($row === null) {
            return null;
        }
        $owner = (int) $row['user_id'];
        $name = (new Characters($db))->namesOf([$owner])[$owner] ?? "#{$owner}";
        $was = Snaps::isHidden($row);
        if ($was !== $on) {
            $db->execute("UPDATE {$s} SET hidden = ?, hidden_by = ?, hidden_at = ? WHERE id = ?", [$on ? 1 : 0, $on ? $admin : 0, $on ? gmdate('Y-m-d H:i:s', $now) : null, $id]);
            $street = (string) $row['street'];
            $detail = ['snap' => $id, 'caption' => mb_substr((string) $row['caption'], 0, 80), 'street' => ['tsid' => $street, 'label' => $street === '' ? '' : GroundNotes::placeLabel($street, $streets)], 'by' => $name];
            AdminConsole::recordAction($db, $admin, $owner, $on ? 'snap_hide' : 'snap_unhide', $detail, 'stored', $now);
        }
        return ['id' => $id, 'hidden' => $on, 'text' => self::hideText($name, $on, (int) $row['public'] === 1)];
    }

    /** What the console says after Hide or Show again. */
    public static function hideText(string $owner, bool $on, bool $public): string
    {
        if ($on) {
            return "{$owner}'s snap is hidden. It shows nowhere now, in Snap Frames too; {$owner} sees it marked hidden by moderators.";
        }
        return $public ? "{$owner}'s snap shows again wherever public snaps show." : "{$owner}'s snap is no longer hidden. It is private, so only {$owner} sees it.";
    }

    /**
     * Whether an administrator may open a Snap's picture though it is not shown to them as a player
     * (PlayerPages::snapPicture): a public, hidden or reported Snap, never a private one nobody reported.
     *
     * @param array<string, mixed> $row
     */
    public static function adminMay(Db $db, int $reader, array $row): bool
    {
        if ($reader <= 0 || !Capabilities::fromDb($db)->can($reader, self::ADMIN)) {
            return false;
        }
        if ((int) ($row['public'] ?? 0) === 1 || Snaps::isHidden($row)) {
            return true;
        }
        return $db->value('SELECT 1 FROM ' . $db->table(self::TABLE) . ' WHERE snap_id = ? LIMIT 1', [(int) $row['id']]) !== null;
    }
}
