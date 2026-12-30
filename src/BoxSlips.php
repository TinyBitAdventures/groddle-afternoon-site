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
 * I845 (ours, Austin 2026-12-29: Glitch's box let its owner set a price and nothing more): a seller's few
 * words with what a shop box sells, as an auction's slip (I718). For every box that sells to other players: a
 * Storage Display Box in a house or on a Tower floor (LedgerBoxes, groddle_home_boxes.slip) and a Group Hall's
 * shop box (HallSocial, groddle_hall_boxes.slip).
 *
 * The words are the auction slip's (LedgerAuction::slipText: one plain line, 140 characters, the word filter).
 * They are set with the price by the only player who may set it: the house's owner, or the hall box's stocker.
 * They stay only while the box sells: selling out, being emptied, being stopped or given away, or holding
 * another item takes them off, so old words never describe a new thing. They never change what is sold or its
 * price, and a purchase never asks about them.
 *
 *   POST groddle/v1/homes/{owner}/boxes/{uid}/slip/report   {"why"?: "…", "saw"?: the slip as shown}
 *   POST groddle/v1/halls/{gid}/boxes/{uid}/slip/report     {"why"?, "saw"?, "seller"?: whose slip it was}
 *        201 {"status":"reported","ticket"} | 200 {"status":"already"} | 404 no slip there
 *   POST groddle/v1/admin/slip_remove                       {"ticket": 12, "slip": the words to take off}
 *        200 {"status":"removed","closed":[ticket ids],"text"} | 409 the slip there is another one now
 *
 * A box's slip can be changed while a report is written, so each one set is noted in the seller's ledger log
 * (kind "slip"). A report names the words the player saw ("saw"): if they are off the box by now, the report
 * still goes when that log has them, and never with words the seller did not write.
 */
final readonly class BoxSlips
{
    public const MAX = LedgerAuction::SLIP_MAX;

    /** The ledger log's kind for a slip set. */
    public const LOG = 'slip';

    /** How long after a slip is gone it can still be reported by someone who saw it, in seconds. */
    public const REPORT_FOR = 86400;

    /** A ticket's context page for a reported box slip: box-slip:home:<owner>:<uid> or box-slip:hall:<group>:<uid>. */
    public const PAGE = 'box-slip:';

    public const TEXT_GONE = 'That slip is no longer there.';
    public const TEXT_OWN = 'That slip is yours.';

    public function __construct(private Seams $minn)
    {
    }

    /** What a price call says of the slip: its words cleaned, null to take it off, or false when it says nothing (an older game: the slip stays). */
    public static function named(array $body): string|false|null
    {
        return array_key_exists('slip', $body) ? LedgerAuction::slipText($body['slip']) : false;
    }

    /** A box's place in a log line and a ticket: "home:7:4", "hall:12:2". */
    public static function place(string $kind, int $of, int $uid): string
    {
        return "{$kind}:{$of}:{$uid}";
    }

    /** Notes a slip set on a box, in the caller's transaction. */
    public static function note(Db $db, int $seller, string $place, string $class, string $slip, int $now): void
    {
        $db->execute('INSERT INTO ' . $db->table(Ledger::LOG) . ' (user_id, at, kind, detail) VALUES (?, ?, ?, ?)', [$seller, gmdate('Y-m-d H:i:s', $now), self::LOG,
            json_encode(['box' => $place, 'class' => $class, 'slip' => $slip], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    }

    // —— Report ——

    #[Route(Method::Post, '/groddle/v1/homes/{id:\d+}/boxes/{uid:\d+}/slip/report', policy: new Policy(Access::SignedIn))]
    public function homeRoute(Request $request, string $id, string $uid): Response
    {
        $db = $this->minn->db;
        $owner = (int) $id;
        // Only someone who may visit: whoever could not see the box has no slip to report.
        $theirs = HomeStreet::guest($db, $owner, (int) $this->minn->reader->userId);
        $now = null;
        foreach (LedgerBoxes::shown($db, $owner, $theirs) as $b) {
            if ($b['uid'] === (int) $uid && isset($b['slip'])) {
                $now = ['seller' => $owner, 'class' => $b['class'], 'price' => $b['price'], 'slip' => $b['slip']];
            }
        }
        return $this->report($request, self::place('home', $owner, (int) $uid), $now, $owner);
    }

    #[Route(Method::Post, '/groddle/v1/halls/{id:\d+}/boxes/{uid:\d+}/slip/report', policy: new Policy(Access::SignedIn))]
    public function hallRoute(Request $request, string $id, string $uid): Response
    {
        HallFeatures::guard();
        $row = $this->minn->db->row('SELECT class_tsid, price, stocked_by, slip FROM ' . $this->minn->db->table(HallSocial::BOXES_TABLE) . ' WHERE group_id = ? AND uid = ? AND stock > 0 AND price > 0', [(int) $id, (int) $uid]);
        $now = (string) ($row['slip'] ?? '') === '' ? null : ['seller' => (int) $row['stocked_by'], 'class' => (string) $row['class_tsid'], 'price' => (int) $row['price'], 'slip' => (string) $row['slip']];
        $seller = $request->json()['seller'] ?? null;
        return $this->report($request, self::place('hall', (int) $id, (int) $uid), $now, is_int($seller) && $seller > 0 ? $seller : (int) ($now['seller'] ?? 0));
    }

    /**
     * Files the report: of the slip on the box now, or of the one the player saw when the seller's log has it.
     *
     * @param array{seller: int, class: string, price: int, slip: string}|null $now
     */
    private function report(Request $request, string $place, ?array $now, int $seller): Response
    {
        $user = $this->minn->user();
        if ($user === null) {
            throw new RestError('groddle_feedback_signed_out', 'Sign in to send us feedback.', 401);
        }
        $db = $this->minn->db;
        $time = time();
        $body = $request->json();
        $saw = is_string($body['saw'] ?? null) ? trim($body['saw']) : '';
        $about = $now;
        if ($saw !== '' && ($now === null || $now['slip'] !== $saw || $now['seller'] !== $seller)) {
            $about = self::logged($db, $seller, $place, $saw, $time);
        }
        if ($about === null) {
            throw new RestError('groddle_slip_gone', self::TEXT_GONE, 404);
        }
        if ($about['seller'] === $user->id) {
            throw new RestError('groddle_slip_own', self::TEXT_OWN, 400);
        }
        $noteId = self::reportId($place, $about['seller'], $about['slip']);
        $reports = $db->table(LedgerBoard::REPORTS);
        // Once a login a slip (Logins): another character of the same login has already reported it.
        if ($db->value("SELECT 1 FROM {$reports} WHERE note_id = ? AND reporter_id IN (?) LIMIT 1", [$noteId, (new Logins($db))->siblings($user->id)]) !== null) {
            return Response::json(['status' => 'already']);
        }
        $store = new TicketStore($db);
        if ($store->openedSince($user->id, BugReports::WINDOW, $time) >= BugReports::PER_WINDOW || $store->openedSince($user->id, 86400, $time) >= BugReports::PER_DAY) {
            throw new RestError('groddle_feedback_slow', 'Thanks! You have sent a few reports just now. Try again in a little while.', 429);
        }
        $why = BugReports::clean(is_string($body['why'] ?? null) ? $body['why'] : '', GroundNotes::WHY_MAX, true);
        $name = (new Characters($db))->namesOf([$about['seller']])[$about['seller']] ?? 'Someone';
        $message = self::message($place, $about, $name, $why, $now !== null && $now['slip'] === $about['slip']);
        $ticket = $store->open($user->id, $message, BugReports::context(['page' => self::PAGE . $place]), $time);
        if ($ticket <= 0) {
            throw new RestError('groddle_feedback_failed', "That didn't send. Try again in a moment.", 500);
        }
        $db->execute("INSERT IGNORE INTO {$reports} (note_id, reporter_id, ticket_id, created_at) VALUES (?, ?, ?, ?)", [$noteId, $user->id, $ticket, gmdate('Y-m-d H:i:s', $time)]);
        return Response::json(['status' => 'reported', 'ticket' => $ticket], 201);
    }

    /** The slip $saw as that seller set it on that box in the last day, or null. */
    private static function logged(Db $db, int $seller, string $place, string $saw, int $now): ?array
    {
        if ($seller <= 0) {
            return null;
        }
        foreach ($db->rows('SELECT detail FROM ' . $db->table(Ledger::LOG) . ' WHERE user_id = ? AND at >= ? AND kind = ? ORDER BY at DESC, id DESC LIMIT 200', [$seller, gmdate('Y-m-d H:i:s', $now - self::REPORT_FOR), self::LOG]) as $r) {
            $d = json_decode((string) $r['detail'], true);
            if (is_array($d) && ($d['box'] ?? '') === $place && ($d['slip'] ?? '') === $saw) {
                return ['seller' => $seller, 'class' => (string) ($d['class'] ?? ''), 'price' => 0, 'slip' => $saw];
            }
        }
        return null;
    }

    /** One slip among the reported notes (groddle_board_reports note_id, 40 characters): new words are a new one. */
    public static function reportId(string $place, int $seller, string $slip): string
    {
        return 'slip-' . substr(hash('sha256', "{$place}|{$seller}|{$slip}"), 0, 24);
    }

    /**
     * PURE: a report's first message (its first line is the ticket's subject).
     *
     * @param array{seller: int, class: string, price: int, slip: string} $about
     */
    public static function message(string $place, array $about, string $seller, string $why, bool $there): string
    {
        [$kind, $of, $uid] = explode(':', $place);
        $where = $kind === 'hall' ? "a Group Hall's shop (group #{$of}, box {$uid})" : 'a Storage Display Box ' . ((int) $uid >= LedgerBoxes::TOWER_UID_BASE ? 'in their Tower' : 'in their house') . " (box {$uid})";
        $price = $about['price'] > 0 ? ' for ' . number_format($about['price']) . ' currants each' : '';
        return mb_substr(implode("\n", ["Reporting a seller's slip on a shop box", '', 'On: ' . Economy::shared()->name($about['class'], 2) . $price, "Written by: {$seller} (#{$about['seller']}), on {$where}", '', $about['slip'], '',
            $why === '' ? 'Why: (no reason given)' : "Why: {$why}", $there ? 'The slip was on the box when this was sent.' : 'The slip was off the box when this was sent.']), 0, BugReports::MAX_MESSAGE);
    }

    // —— The administrators ——

    /**
     * A ticket's box slip as it is now, when the ticket reports one; null for any other ticket.
     *
     * @param array<string, mixed> $context
     * @return array{place: string, seller: array{id: int, name: string}|null, item: string, slip: string}|null
     */
    public static function forContext(Db $db, array $context): ?array
    {
        $page = is_string($context['page'] ?? null) ? $context['page'] : '';
        if (preg_match('/^box-slip:((home|hall):(\d{1,18}):(\d{1,10}))$/', $page, $m) !== 1) {
            return null;
        }
        $row = $m[2] === 'home'
            ? $db->row('SELECT owner_id AS seller, class_tsid, slip FROM ' . $db->table(LedgerBoxes::TABLE) . ' WHERE owner_id = ? AND uid = ?', [(int) $m[3], (int) $m[4]])
            : $db->row('SELECT stocked_by AS seller, class_tsid, slip FROM ' . $db->table(HallSocial::BOXES_TABLE) . ' WHERE group_id = ? AND uid = ?', [(int) $m[3], (int) $m[4]]);
        $slip = (string) ($row['slip'] ?? '');
        if ($slip === '') {
            return ['place' => $m[1], 'seller' => null, 'item' => '', 'slip' => ''];
        }
        $seller = (int) $row['seller'];
        return ['place' => $m[1], 'seller' => ['id' => $seller, 'name' => (new Characters($db))->namesOf([$seller])[$seller] ?? "#{$seller}"],
            'item' => Economy::shared()->name((string) $row['class_tsid'], 2), 'slip' => $slip];
    }

    /** An administrator takes a reported slip off its box: the words the console showed, and no others. */
    #[Route(Method::Post, '/groddle/v1/admin/slip_remove', policy: new Policy(Access::Cap, 'manage_options'))]
    public function removeRoute(Request $request): Response
    {
        $admin = $this->minn->user();
        if ($admin === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        $body = $request->json();
        $db = $this->minn->db;
        $store = new TicketStore($db);
        $ticket = is_int($body['ticket'] ?? null) ? $store->find($body['ticket']) : null;
        $at = $ticket === null ? null : self::forContext($db, TicketStore::contextOf($ticket));
        if ($at === null) {
            throw new RestError('groddle_admin_no_slip', 'That report is not about a slip.', 404);
        }
        if ($at['slip'] === '' || $at['slip'] !== ($body['slip'] ?? null)) {
            throw new RestError('groddle_admin_slip_changed', 'The slip on that box has changed or is gone. Open the report again.', 409);
        }
        [$kind, $of, $uid] = explode(':', $at['place']);
        [$table, $key] = $kind === 'home' ? [LedgerBoxes::TABLE, 'owner_id'] : [HallSocial::BOXES_TABLE, 'group_id'];
        $db->execute('UPDATE ' . $db->table($table) . " SET slip = NULL WHERE {$key} = ? AND uid = ? AND slip = ?", [(int) $of, (int) $uid, $at['slip']]);
        $now = time();
        $closed = [];
        foreach ($db->rows('SELECT r.ticket_id FROM ' . $db->table(LedgerBoard::REPORTS) . ' r JOIN ' . $db->table(TicketStore::TABLE) . " t ON t.id = r.ticket_id WHERE r.note_id = ? AND r.ticket_id > 0 AND t.status <> 'closed' ORDER BY r.ticket_id", [self::reportId($at['place'], $at['seller']['id'], $at['slip'])]) as $r) {
            $store->setStatus((int) $r['ticket_id'], TicketStore::CLOSED, $now, TicketStore::ADMIN);
            $closed[] = (int) $r['ticket_id'];
        }
        AdminConsole::recordAction($db, $admin->id, $at['seller']['id'], 'slip_off', ['box' => $at['place'], 'item' => $at['item'], 'slip' => $at['slip'], 'seller' => $at['seller']['name'], 'tickets' => $closed], 'stored', $now);
        return Response::json(['status' => 'removed', 'closed' => $closed, 'text' => 'The slip is off the box. What it sells stays as it is.' . (count($closed) > 0 ? ' Its reports are closed.' : '')]);
    }
}
