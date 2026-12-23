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
 * Take down a reported Auction House listing from the console (calls1203, Austin 2026-12-02, card
 * takedown). A player's Report on a note listed at the Auction House (LedgerAuction::report) makes a
 * ticket in Reports; its thread carries "auctionReport" (forContext) and a Take down button.
 * Administrators only (manage_options); the console sends the session's REST nonce, as every other write.
 *
 *   POST groddle/v1/admin/auction_takedown {"id":"<16 hex>"}
 *        200 {"id","status":"taken_down","closed":[ticket ids],"listing":AuctionReport,"text"}
 *        409 groddle_admin_auction_ended (sold, cancelled or expired meanwhile) | 404 groddle_admin_auction_gone
 *
 *   AuctionReport: {"id","status":"active"|"sold"|"cancelled"|"expired"|"removed","title","body",
 *        "author":{id,name}|null,"remake","seller":{id,name},"cost","removed":{"by":{id,name},"at"(ms)}|null,
 *        "slip"?: the seller's own words with it (I718), "item"?: what it sells ("3 Cherries") when no note}
 *
 * Taking down ends the listing as a cancel does (LedgerAuction::takeDown): the note goes back to its
 * seller by mail, with its words and writer, and the seller collects it at a mailbox (or the Frog
 * brings it) like any cancelled auction; the row keeps who took it down and when. Every report ticket of
 * that listing still open is closed by the administrators (no email, as Close). One
 * groddle_admin_actions line (kind auction_down, the seller as the player).
 */
final readonly class AdminAuctions
{
    private const ADMIN = 'manage_options';

    /** A ticket's context page for a listed note's report (LedgerAuction::report). */
    public const PAGE = 'auction-note:';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, '/groddle/v1/admin/auction_takedown', policy: new Policy(Access::Cap, self::ADMIN))]
    public function takeDown(Request $request): Response
    {
        $admin = $this->minn->user();
        if ($admin === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        $id = $request->json()['id'] ?? null;
        if (!LedgerAuction::isId($id)) {
            throw new RestError('groddle_admin_no_auction', 'Choose a listing first.', 400);
        }
        $db = $this->minn->db;
        $now = time();
        $done = (new LedgerAuction($this->minn))->takeDown($id, $admin->id, $now);
        if ($done['status'] === 'gone') {
            throw new RestError('groddle_admin_auction_gone', 'No listing has that id.', 404);
        }
        if ($done['status'] === 'ended') {
            throw new RestError('groddle_admin_auction_ended', self::endedText((string) $done['was']), 409);
        }
        $row = $done['row'];
        // Its reports, still open, are closed by the administrators (Close: no email).
        $store = new TicketStore($db);
        $closed = [];
        foreach ($db->rows('SELECT r.ticket_id FROM ' . $db->table(LedgerBoard::REPORTS) . ' r JOIN ' . $db->table(TicketStore::TABLE) . " t ON t.id = r.ticket_id WHERE r.note_id = ? AND r.ticket_id > 0 AND t.status <> 'closed' ORDER BY r.ticket_id", [LedgerAuction::reportId($id)]) as $r) {
            $store->setStatus((int) $r['ticket_id'], TicketStore::CLOSED, $now, TicketStore::ADMIN);
            $closed[] = (int) $r['ticket_id'];
        }
        $listing = self::listing($db, $row);
        $detail = ['auction' => $id, 'title' => mb_substr($listing['title'], 0, 80), 'by' => $listing['remake'] ? 'the remake' : ($listing['author']['name'] ?? ''), 'seller' => $listing['seller']['name'], 'cost' => $listing['cost'], 'tickets' => $closed]
            + (isset($listing['item']) ? ['item' => $listing['item']] : []) + (isset($listing['slip']) ? ['slip' => mb_substr($listing['slip'], 0, 80)] : []);
        AdminConsole::recordAction($db, $admin->id, (int) $row['seller_id'], 'auction_down', $detail, 'stored', $now);
        return Response::json(['id' => $id, 'status' => 'taken_down', 'closed' => $closed, 'listing' => $listing, 'text' => self::doneText($listing['seller']['name'], count($closed), isset($listing['item']) ? 'item' : 'note')]);
    }

    /**
     * A ticket's listing, when it is a report of a note at the Auction House (its context page
     * "auction-note:<id>"), as the listing is now; null for any other ticket.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>|null
     */
    public static function forContext(Db $db, array $context): ?array
    {
        $page = is_string($context['page'] ?? null) ? $context['page'] : '';
        if (!str_starts_with($page, self::PAGE) || !LedgerAuction::isId($id = substr($page, strlen(self::PAGE)))) {
            return null;
        }
        $row = $db->row('SELECT * FROM ' . $db->table(LedgerAuction::TABLE) . ' WHERE id = ?', [$id]);
        return $row === null ? null : self::listing($db, $row);
    }

    /**
     * One listing as the console shows it: the note's words and writer, the seller, the price, and how it
     * stands (removed: taken down here, with who and when).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function listing(Db $db, array $row): array
    {
        $seller = (int) $row['seller_id'];
        $by = (int) ($row['removed_by'] ?? 0);
        $note = $row['class_tsid'] === CopyTags::NOTE ? GroundNotes::outOne($db, $row['tag'] ?? null) : null;
        $names = (new Characters($db))->namesOf(array_values(array_unique(array_filter([$seller, $by]))));
        $status = (string) $row['status'];
        if ($status === 'active' && strtotime((string) $row['expires_at'] . ' UTC') <= time()) {
            $status = 'expired'; // the next auction request sweeps it
        }
        return [
            'id' => (string) $row['id'],
            'status' => $by > 0 ? 'removed' : ($status === 'bought' ? 'sold' : $status),
            'title' => (string) ($note['title'] ?? ''),
            'body' => (string) ($note['body'] ?? ''),
            'author' => $note['author'] ?? null,
            'remake' => ($note['remake'] ?? false) === true,
            'seller' => ['id' => $seller, 'name' => $names[$seller] ?? "#{$seller}"],
            'cost' => (int) $row['cost'],
            'removed' => $by > 0 ? ['by' => ['id' => $by, 'name' => $names[$by] ?? "#{$by}"], 'at' => (int) strtotime((string) $row['removed_at'] . ' UTC') * 1000] : null,
        ] + ((string) ($row['slip'] ?? '') !== '' ? ['slip' => (string) $row['slip']] : [])
            + ($note === null && $row['class_tsid'] !== CopyTags::NOTE ? ['item' => Economy::shared()->label((string) $row['class_tsid'], (int) $row['count'])] : []);
    }

    /** PURE: what the console says after a takedown. */
    public static function doneText(string $seller, int $closed, string $what = 'note'): string
    {
        $reports = match ($closed) {
            0 => '',
            1 => ' Its report is closed.',
            default => " Its {$closed} reports are closed.",
        };
        return "The listing is down. The {$what} goes back to {$seller} by mail, as a cancelled auction does.{$reports}";
    }

    /** PURE: why a listing can't be taken down any more. */
    public static function endedText(string $was): string
    {
        return match ($was) {
            'sold' => 'That listing has already sold.',
            'cancelled' => 'That listing has already ended: its seller cancelled it, or it was taken down.',
            default => 'That listing has already ended without a buyer.',
        };
    }
}
