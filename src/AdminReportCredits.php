<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Content\UserRecord;
use Minn\RestError;

/**
 * The console's report credits (ReportCredits; the Credit box on a report
 * and the Credits tab, console/console.js), manage_options only like the
 * console's other routes. A score is one line in groddle_admin_actions
 * (kind credit: the ticket, subject, points, kind and who scored it).
 *
 *   GET admin/tickets/{id}/credit   {"ticket":{id,subject,status,player},"credit":Credit|null,"items":[Item],
 *                                    "total":{"points","reports"} (that character's),"kinds":{kind:points},"cap":8}
 *                                   credit: the report's sum; items: the things in it, each scored on its own (Austin
 *                                   2026-12-30), a waiting one with kind ""; Item: ReportCredits::itemOut, id 0 for an
 *                                   old score (changing it is fine)
 *   POST   admin/tickets/{id}/credit/items         {"kind"?,"points"?,"reason","lab_tested"?,"shown"?,"refs"?}
 *                                   adds one; no kind: written down, not scored yet. The GET's answer + {"text"}
 *   PUT    admin/tickets/{id}/credit/items/{item}  the same, changes it
 *   DELETE admin/tickets/{id}/credit/items/{item}  takes it off
 *   PUT admin/tickets/{id}/credit   {"kind"?,"points"?,"reason","refs"?:[…],"by"?:"agent"|"admin"}
 *                                   scores the whole report as one thing (409 when it has several items), or
 *                                   {"items":[…],"by"?} scores a report nobody has scored yet, item by item
 *   GET admin/credits               {"credits":[Credit + {subject,status,player}],"unscored":[{id,subject,status,createdAt,player}],
 *                                    "board":[{player,points,reports,first}],"kinds":{…},"cap":8}
 *                                   every scored report, newest first; closed and answered reports nobody has scored yet;
 *                                   the Contribute page's board as it stands (ReportCredits::rank: never the team)
 *                                   player: {"id","name","admin"}: admin true for the team (Team, by capability), whose
 *                                   reports are listed and can be scored but are never on the board (Austin 2026-11-24)
 *   Credit: ReportCredits::out: {"ticket","points","kind","reason","refs":[…],"by","at"}
 *
 * groddle-afternoon tools/reports/credits.mjs reads these (and the ticket
 * routes) and, after Austin's OK, PUTs the scoring agent's proposals with
 * "by": "agent".
 */
final readonly class AdminReportCredits
{
    private const ADMIN = 'manage_options';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/admin/tickets/{id:\d+}/credit', policy: new Policy(Access::Cap, self::ADMIN))]
    public function show(Request $request, string $id): Response
    {
        return $this->answer($this->ticket((int) $id));
    }

    #[Route(Method::Put, '/groddle/v1/admin/tickets/{id:\d+}/credit', policy: new Policy(Access::Cap, self::ADMIN))]
    public function save(Request $request, string $id): Response
    {
        $admin = $this->admin();
        $row = $this->ticket((int) $id);
        $body = $request->json();
        $now = time();
        $player = (int) $row['player_user_id'];
        $store = new ReportCredits($this->minn->db);
        if (array_key_exists('items', $body)) {
            $list = $body['items'];
            if (!is_array($list) || !array_is_list($list) || array_filter($list, static fn (mixed $i): bool => !is_array($i)) !== []) {
                throw new RestError('groddle_credit_items', 'Items are a list.', 400);
            }
            $by = $body['by'] ?? ReportCredits::ADMIN;
            $items = array_map(static fn (array $i): array => ReportCredits::itemInput(['by' => $by] + $i), $list);
            $store->putItems((int) $row['id'], $player, $items, $now);
            foreach ($items as $item) {
                $this->log($admin->id, $row, $item, $now);
            }
            return $this->answer($row, ['text' => self::scored(array_sum(array_map(self::worth(...), $items)))]);
        }
        $credit = ReportCredits::input($body);
        $store->put((int) $row['id'], $player, $credit, $now);
        $this->log($admin->id, $row, $credit, $now);
        return $this->answer($row, ['text' => self::scored(self::worth($credit))]);
    }

    /** One more thing in a report, scored or only written down. */
    #[Route(Method::Post, '/groddle/v1/admin/tickets/{id:\d+}/credit/items', policy: new Policy(Access::Cap, self::ADMIN))]
    public function addItem(Request $request, string $id): Response
    {
        $admin = $this->admin();
        $row = $this->ticket((int) $id);
        $item = ReportCredits::itemInput($request->json());
        $now = time();
        (new ReportCredits($this->minn->db))->add((int) $row['id'], (int) $row['player_user_id'], $item, $now);
        $this->log($admin->id, $row, $item, $now);
        return $this->answer($row, ['text' => $item['kind'] === '' ? 'Added. Not scored yet.' : self::scored(self::worth($item))]);
    }

    #[Route(Method::Put, '/groddle/v1/admin/tickets/{id:\d+}/credit/items/{item:\d+}', policy: new Policy(Access::Cap, self::ADMIN))]
    public function changeItem(Request $request, string $id, string $item): Response
    {
        $admin = $this->admin();
        $row = $this->ticket((int) $id);
        $given = ReportCredits::itemInput($request->json());
        $now = time();
        (new ReportCredits($this->minn->db))->change((int) $row['id'], (int) $row['player_user_id'], (int) $item, $given, $now);
        $this->log($admin->id, $row, $given, $now);
        return $this->answer($row, ['text' => $given['kind'] === '' ? 'Saved. Not scored yet.' : self::scored(self::worth($given))]);
    }

    #[Route(Method::Delete, '/groddle/v1/admin/tickets/{id:\d+}/credit/items/{item:\d+}', policy: new Policy(Access::Cap, self::ADMIN))]
    public function dropItem(Request $request, string $id, string $item): Response
    {
        $admin = $this->admin();
        $row = $this->ticket((int) $id);
        $was = (new ReportCredits($this->minn->db))->remove((int) $row['id'], (int) $row['player_user_id'], (int) $item);
        $this->log($admin->id, $row, $was, time(), true);
        return $this->answer($row, ['text' => $was['points'] > 0 ? "Removed. That takes {$was['worth']} back." : 'Removed.']);
    }

    /** What a score just given counts for, its Lab bonus with it. */
    private static function worth(array $item): int
    {
        return ReportCredits::worth($item['points'], $item['lab_tested'] ?? false);
    }

    private static function scored(int $points): string
    {
        return $points === 0 ? 'Scored: no points.' : ($points === 1 ? 'Scored: 1 point.' : "Scored: {$points} points.");
    }

    /** A line in the console's log for each score given or taken back; one only written down is not a score. */
    private function log(int $admin, array $row, array $item, int $now, bool $removed = false): void
    {
        if ($item['kind'] === '') {
            return;
        }
        AdminConsole::recordAction($this->minn->db, $admin, (int) $row['player_user_id'], 'credit', [
            'ticket' => (int) $row['id'], 'subject' => (string) $row['subject'], 'points' => $item['points'], 'kind' => $item['kind'], 'by' => $item['by'],
        ] + ($removed ? ['removed' => true] : []), 'stored', $now);
    }

    private function admin(): UserRecord
    {
        return $this->minn->user() ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
    }

    #[Route(Method::Get, '/groddle/v1/admin/credits', policy: new Policy(Access::Cap, self::ADMIN))]
    public function index(Request $request): Response
    {
        $db = $this->minn->db;
        $store = new ReportCredits($db);
        $all = $store->all();
        $unscored = $store->unscored();
        $board = ReportCredits::rank($store->totals());
        $ids = array_merge(
            array_map(static fn (array $r): int => (int) $r['player_user_id'], $all),
            array_map(static fn (array $r): int => (int) $r['player_user_id'], $unscored),
            array_map(static fn (array $r): int => $r['id'], $board),
        );
        $names = (new Characters($db))->namesOf($ids);
        $items = $store->itemRows(array_values(array_unique(array_merge(
            array_map(static fn (array $r): int => (int) $r['ticket_id'], $all),
            array_map(static fn (array $r): int => (int) $r['id'], $unscored),
        ))));
        $team = array_flip(Team::of($db, $ids));
        $who = static fn (int $id): array => ['id' => $id, 'name' => (string) ($names[$id] ?? "#{$id}"), 'admin' => isset($team[$id])];
        return Response::json([
            'credits' => array_map(static fn (array $r): array => ReportCredits::out($r) + [
                'subject' => (string) $r['subject'], 'status' => (string) $r['status'], 'player' => $who((int) $r['player_user_id']),
                'items' => array_map(ReportCredits::itemOut(...), $items[(int) $r['ticket_id']] ?? []),
            ], $all),
            'unscored' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'], 'subject' => (string) $r['subject'], 'status' => (string) $r['status'],
                'createdAt' => SaveShape::time((string) $r['created_at']), 'player' => $who((int) $r['player_user_id']),
                'items' => array_map(ReportCredits::itemOut(...), $items[(int) $r['id']] ?? []),
            ], $unscored),
            'board' => array_map(static fn (array $t): array => [
                'player' => $who($t['id']), 'points' => $t['points'], 'reports' => $t['reports'], 'first' => SaveShape::time($t['first']),
            ], $board),
            'kinds' => ReportCredits::KINDS,
            'cap' => ReportCredits::CAP,
        ])->withHeader('Cache-Control', 'no-store');
    }

    private function answer(array $row, array $extra = []): Response
    {
        $player = (int) $row['player_user_id'];
        $store = new ReportCredits($this->minn->db);
        $found = $store->find((int) $row['id']);
        $names = (new Characters($this->minn->db))->namesOf([$player]);
        return Response::json($extra + [
            'ticket' => ['id' => (int) $row['id'], 'subject' => (string) $row['subject'], 'status' => (string) $row['status'], 'player' => ['id' => $player, 'name' => (string) ($names[$player] ?? "#{$player}")]],
            'credit' => $found === null ? null : ReportCredits::out($found),
            'items' => $store->items((int) $row['id']),
            'total' => $store->ofPlayer($player),
            // #1551: the Credit box's pre-tick on a first score; a hint from the player-sent context, never the flag.
            'labSuggested' => $store->labSuggested((int) $row['id']),
            'kinds' => ReportCredits::KINDS,
            'cap' => ReportCredits::CAP,
        ])->withHeader('Cache-Control', 'no-store');
    }

    private function ticket(int $id): array
    {
        $row = (new TicketStore($this->minn->db))->find($id);
        if ($row === null) {
            throw new RestError('groddle_ticket_missing', 'No report has that id.', 404);
        }
        return $row;
    }
}
