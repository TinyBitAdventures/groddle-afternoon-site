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
 * I1226 (ours): a group's name and description, reported from its Group Hall's sign outside, where strangers read them
 * (HallSocial::view `about`; the game's js/hall-sign-about.js), and from its page on the website with its longer About
 * text (I1425, GroupAbout).
 *
 *   POST groddle/v1/groups/{id}/report {"why"}   201 {status: reported, ticket} | 200 {status: already}
 *
 * A report is a ticket like one of a note, a guestbook line or a player (TicketStore: the reporter's Reports, and the
 * console's Reports tab), within the same limits, with the words as they are now, so changing them later hides nothing.
 * Once a login for the same words; new words can be reported at once. A private group is missing to anyone not in it.
 */
final readonly class GroupReports
{
    public const WHY_MAX = GroundNotes::WHY_MAX;

    public const TEXT_OWN = 'That is your own group. You can change its description in Menu, Groups.';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, '/groddle/v1/groups/{id:\d+}/report', policy: new Policy(Access::SignedIn))]
    public function report(Request $request, string $id): Response
    {
        Logins::guard($request, $this->minn->reader->userId);
        $sent = $this->send($request, (int) $id);
        return Response::json($sent, $sent['status'] === 'reported' ? 201 : 200);
    }

    /**
     * The report itself, for the route above and the website's own form (GroupAbout::report), whose callers checked who asks.
     *
     * @return array{status: string, ticket?: int}
     */
    public function send(Request $request, int $gid): array
    {
        $me = $this->minn->reader->userId;
        $db = $this->minn->db;
        $group = GroupVisit::see($db, $gid, $me) ?? throw new RestError('groddle_group_missing', 'Group not found', 404);
        $about = GroupAbout::of($db, $gid);
        $mine = (new Logins($db))->siblings($me) ?: [$me];
        $admin = 0;
        foreach (Groups::membersOf($db, $gid) as $m) {
            $admin = $m['role'] === 'admin' ? $m['id'] : $admin;
        }
        if (in_array($admin, $mine, true)) {
            throw new RestError('groddle_group_own', self::TEXT_OWN, 409);
        }
        $reports = $db->table(LedgerBoard::REPORTS);
        $key = self::reportId($gid, (string) $group['name'], $group['description'] . ($about === '' ? '' : "\n{$about}"));
        if ($db->value("SELECT 1 FROM {$reports} WHERE note_id = ? AND reporter_id IN (?) LIMIT 1", [$key, $mine]) !== null) {
            return ['status' => 'already'];
        }
        $store = new TicketStore($db);
        $now = time();
        if ($store->openedSince($me, BugReports::WINDOW, $now) >= BugReports::PER_WINDOW || $store->openedSince($me, 86400, $now) >= BugReports::PER_DAY) {
            throw new RestError('groddle_feedback_slow', 'Thanks! You have sent a few reports just now. Try again in a little while.', 429);
        }
        $why = $request->json()['why'] ?? '';
        $why = BugReports::clean(is_string($why) ? $why : '', self::WHY_MAX, true);
        $name = (new Characters($db))->namesOf([$admin])[$admin] ?? Groups::UNNAMED_PLAYER;
        $ticket = $store->open($me, self::message($group, $name, $admin, $why, $about), BugReports::context(['page' => "group-about:{$gid}"]), $now);
        if ($ticket <= 0) {
            throw new RestError('groddle_feedback_failed', "That didn't send. Try again in a moment.", 500);
        }
        $db->execute("INSERT IGNORE INTO {$reports} (note_id, reporter_id, ticket_id, created_at) VALUES (?, ?, ?, ?)", [$key, $me, $ticket, gmdate('Y-m-d H:i:s', $now)]);
        return ['status' => 'reported', 'ticket' => $ticket];
    }

    /** PURE: these words of this group in LedgerBoard::REPORTS (note_id, 40 characters; the auctions keep theirs there too). */
    public static function reportId(int $gid, string $name, string $description): string
    {
        return "group-{$gid}-" . substr(md5("{$name}\n{$description}"), 0, 12);
    }

    /** PURE: a report's first message (its first line is the ticket's subject), the About text whole: it can be changed tomorrow. */
    public static function message(array $group, string $admin, int $adminId, string $why, string $about = ''): string
    {
        $words = (string) $group['description'];
        return mb_substr(implode("\n", [
            "Reporting a group: {$group['name']}", '',
            "Administrator: {$admin} (player {$adminId})", '',
            $words === '' ? '(No description.)' : "Description: {$words}", '',
            $why === '' ? 'Why: (no reason given)' : "Why: {$why}", "Group: {$group['id']}",
        ]), 0, BugReports::MAX_MESSAGE) . ($about === '' ? '' : "\n\nAbout the group:\n{$about}");
    }

    /**
     * What a hall's sign says of its group to anyone passing (HallSocial::view): its description, who can join and how
     * many are in it; null for a private group, whose sign says none of it, not even to its members.
     *
     * @return array{text: string, mode: string, members: int}|null
     */
    public static function about(Db $db, int $gid): ?array
    {
        $row = $db->row('SELECT description, mode, (SELECT COUNT(*) FROM ' . $db->table(Groups::MEMBERS) . ' m WHERE m.group_id = g.id) AS members FROM ' . $db->table(Groups::TABLE) . ' g WHERE id = ?', [$gid]);
        if ($row === null || !in_array($row['mode'], ['public', 'request'], true)) {
            return null;
        }
        return ['text' => (string) $row['description'], 'mode' => (string) $row['mode'], 'members' => (int) $row['members']];
    }
}
