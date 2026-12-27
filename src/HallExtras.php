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
 * Group halls stage 3 (lane hallident, Austin 2026-12-08; players' ideas, I346 among
 * them): a group's bank, the machine room's shared hopper, and the group's crest. Behind its own
 * switch, on by default since v0.100.0 (Austin 2026-12-08: the Group Halls land in this release):
 * GRODDLE_HALL_EXTRAS defined false in wp-config turns it off; off, every route here answers as a route that does not exist and a shop box
 * always pays its stocker (stage 1's rule).
 *
 * The bank (Glitch's organization balance: GameServerJS groups/organization.js 40-110 get_balance,
 * make_deposit, make_withdrawal, transaction_history). Ours where Glitch's was unfinished:
 * - Any member deposits their own currants (their own action, nobody else's: the only way currants
 *   leave a pack here). The founder (role admin) and officers withdraw, saying why; a withdrawal is
 *   never more than the balance (Glitch's subtract_balance clamped at 0 and paid the part it had;
 *   here it is refused whole). Every move is a line in the group's ledger (who, how much, why, the
 *   balance after) that every member reads, and a line in the group's chat.
 * - A box in the members' shop may pay into the bank instead of its stocker: the stocker's own
 *   choice per box (pays_to), "to the stocker" by default (stage 1's rule, Austin 2026-12-07).
 *   HallSocial::buy calls shopTakings.
 * - Settled once per op id (groddle_hall_ops), inside Ledger::atomically, the group's extras row
 *   locked FOR UPDATE, so two withdrawals race to one balance and the second sees the first. Locks
 *   are always taken hall row, then a player's ledger row, then the extras row (HallSocial::buy
 *   takes them in that order too), so they never wait on each other in a circle.
 *
 * The hopper (Friendly I346: "a shared crafting pool"). In the hall's Community Machine Room:
 * - A member puts in what the room's machines make things from (the recipes' inputs) and Fuel Cells,
 *   from their own pack. A Fuel Cell becomes perCell (50) units of the hopper's fuel. They may take
 *   back what of theirs is still there (fuel in whole cells).
 * - Any member who knows the machine's skill runs a batch from it: the recipe's inputs and its fuel
 *   (HomeMachines::jobFuel) come out of the hopper first in, first out, and the batch is made at once.
 * - The rule, said in the game: "What the hopper makes is shared by what went into it: each member's
 *   share is the currant value of their things the batch used." The output is split by largest
 *   remainder (whole items; a tie goes to who put in first), and each share arrives by mail from the
 *   Post. The administrator or an officer may set the hopper to put batches in the group cabinet instead.
 *
 * The crest (a player's idea): a shield shape, a symbol and two colours from one
 * palette (the shield's face and its rim), set by the founder or an officer, read by anyone (it is on
 * the hall's sign). The art is Grok Bot's job 14 (three shields, twelve symbols), drawn by the game
 * from these keys. A crest kept before the art (a kite outline, a Giant's shrine symbol) reads as the
 * shield and no symbol (LEGACY_SHAPES, LEGACY_SYMBOLS), as the game reads it.
 *
 *   GET  groddle/v1/groups/{gid}/extras                      bank, hopper, crest and my ID card
 *   POST groddle/v1/groups/{gid}/bank/deposit  {op:"hbk-<16 hex>", n}
 *   POST groddle/v1/groups/{gid}/bank/withdraw {op:"hbk-<16 hex>", n, why}
 *   POST groddle/v1/groups/{gid}/pool/put      {op:"hpl-<16 hex>", class, n}
 *   POST groddle/v1/groups/{gid}/pool/take     {op:"hpl-<16 hex>", class, n}
 *   POST groddle/v1/groups/{gid}/pool/run      {op:"hpl-<16 hex>", machine, recipe, qty}
 *   PUT  groddle/v1/groups/{gid}/pool          {mode: split|cabinet}
 *   PUT  groddle/v1/groups/{gid}/crest         {shape, symbol, field, charge, cloth?} (all '' clears it; no cloth: it stays as it was)
 *   GET  groddle/v1/groups/crests?ids=1,2      {crests: {id: crest}}
 *   PUT  groddle/v1/halls/{gid}/boxes/{uid}/pays {to: stocker|bank}
 *
 * Tables groddle_group_extras, groddle_group_bank_log, groddle_hall_pool, groddle_hall_pool_runs;
 * column groddle_hall_boxes.pays_to (minn.json).
 */
final readonly class HallExtras
{
    public const TABLE = 'groddle_group_extras';
    public const BANK_LOG = 'groddle_group_bank_log';
    public const POOL = 'groddle_hall_pool';
    public const RUNS = 'groddle_hall_pool_runs';

    public const DEPOSIT_MAX = 1000000;
    public const BALANCE_MAX = 999999999;
    public const WHY_MAX = 80;
    public const LOG_SHOWN = 30;
    public const RUNS_SHOWN = 8;
    public const POOL_MAX = 9999;
    public const FUEL = '@fuel';
    public const FUEL_CELL = 'fuel_cell';

    /** The room's machines (the Meadow room's: js/machine-rooms.js), by the recipe data's keys. */
    public const MACHINES = ['fuelmaker', 'blockmaker', 'metalmaker', 'woodworker'];

    /** The crest's keys (the game's js/hall-extras.js CREST_*; tests compare them). */
    public const SHAPES = ['heater', 'round', 'banner'];
    public const SYMBOLS = ['', 'leaf', 'pickaxe', 'book', 'teapot', 'star', 'mushroom', 'fish', 'hammer', 'note', 'butterfly', 'cog', 'heart'];
    /** Keys a crest could hold before job 14's art, and what they read as now. */
    public const LEGACY_SHAPES = ['kite' => 'heater'];
    public const LEGACY_SYMBOLS = ['alph', 'cosma', 'friendly', 'grendaline', 'humbaba', 'lem', 'mab', 'pot', 'spriggan', 'ti', 'zille'];
    public const COLOURS = ['cream', 'gold', 'orange', 'red', 'plum', 'purple', 'blue', 'teal', 'green', 'brown', 'slate', 'ink'];

    public const TEXT_OFF = 'No route was found matching the URL and request method.';
    public const TEXT_MEMBER = "Only the group's members can use its bank.";
    public const TEXT_MEMBER_POOL = "Only the group's members can use its hopper.";
    public const TEXT_LEAD = "Only the group's administrator and officers can take currants out of the bank.";
    public const TEXT_LEAD_CREST = "Only the group's administrator and officers can change the crest.";
    public const TEXT_LEAD_POOL = "Only the group's administrator and officers can choose where the hopper's batches go.";
    public const TEXT_AFFORD = "You don't have that many currants.";
    public const TEXT_BALANCE = "The bank doesn't have that many currants.";
    public const TEXT_FULL = 'The bank is full.';
    public const TEXT_AMOUNT = 'Say how many currants.';
    public const TEXT_WHY = 'Say what the currants are for.';
    public const TEXT_WRONG = 'That did not work. Try again in a moment.';
    public const TEXT_NO_HALL = 'The hopper is in the hall\'s machine room. This group has no hall yet.';
    public const TEXT_POOL_CANT = "The hopper only takes what the room's machines make things from, and Fuel Cells.";
    public const TEXT_POOL_SHORT = "You don't have that.";
    public const TEXT_POOL_FULL = 'The hopper has all of that it can hold.';
    public const TEXT_POOL_YOURS = "You don't have that many of yours in the hopper.";
    public const TEXT_POOL_NEED = "The hopper doesn't have enough for that.";
    public const TEXT_POOL_FUEL = "The hopper doesn't have enough fuel for that. Put in a Fuel Cell.";
    public const TEXT_RECIPE = "This machine doesn't make that.";
    public const TEXT_QTY = "That's more than it can make at once.";
    public const TEXT_SKILL = 'You need to know %s to use this.';
    public const TEXT_CABINET_FULL = 'The group cabinet has no room for the batch.';
    public const TEXT_CREST = 'Not a crest.';
    public const TEXT_BOX = "Only the box's stocker chooses where its takings go.";
    public const POOL_MAIL = "Your share of a batch from your group hall's hopper.";
    public const POOL_MAIL_SUBJECT = 'Your share from the hopper';

    /** The rule as the game says it (js/hall-extras.js POOL_RULE). */
    public const POOL_RULE = "What the hopper makes is shared by what went into it: each member's share is the currant value of their things the batch used.";

    public function __construct(private Seams $minn)
    {
    }

    /** Stage 3's switch: on unless wp-config defines GRODDLE_HALL_EXTRAS as false. */
    public static function on(): bool
    {
        return !defined('GRODDLE_HALL_EXTRAS') || constant('GRODDLE_HALL_EXTRAS') !== false;
    }

    public static function guard(): void
    {
        if (!self::on()) {
            throw new RestError('rest_no_route', self::TEXT_OFF, 404);
        }
    }

    // —— Reading ——

    #[Route(Method::Get, '/groddle/v1/groups/{id:\d+}/extras', policy: new Policy(Access::SignedIn))]
    public function show(Request $request, string $id): Response
    {
        self::guard();
        return Response::json(self::view($this->minn->db, (int) $id, $this->me(), time()));
    }

    #[Route(Method::Get, '/groddle/v1/groups/crests', policy: new Policy(Access::SignedIn))]
    public function crests(Request $request): Response
    {
        self::guard();
        $raw = (string) ($request->query['ids'] ?? '');
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)), static fn (int $i): bool => $i > 0))), 0, 60);
        return Response::json(['crests' => (object) self::crestsOf($this->minn->db, $ids)]);
    }

    /** What a player sees: the crest (anyone), and for members the bank, the hopper and their ID card. */
    public static function view(Db $db, int $gid, int $me, int $now): array
    {
        $group = $db->row('SELECT id, name, mode FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ?', [$gid]);
        if ($group === null) {
            throw new RestError('groddle_group_missing', 'There is no such group.', 404);
        }
        $place = Groups::memberOf($db, $gid, $me);
        $member = $place !== null;
        if (!$member && $group['mode'] === 'private') {
            throw new RestError('groddle_group_missing', 'There is no such group.', 404);
        }
        $row = $db->row('SELECT balance, pool_mode, crest FROM ' . $db->table(self::TABLE) . ' WHERE group_id = ?', [$gid]);
        $lead = $member && $place['role'] !== 'member';
        $out = [
            'group' => ['id' => $gid, 'name' => (string) $group['name']],
            'member' => $member,
            'role' => $place['role'] ?? null,
            'lead' => $lead,
            'crest' => self::crestFrom($row['crest'] ?? null),
            'bank' => null,
            'pool' => null,
            'card' => null,
            'rule' => self::POOL_RULE,
        ];
        if (!$member) {
            return $out;
        }
        $out['bank'] = ['balance' => (int) ($row['balance'] ?? 0), 'mayWithdraw' => $lead, 'log' => self::bankLog($db, $gid)];
        $hall = HallSocial::hallOf($db, $gid);
        if ($hall !== null) {
            $out['pool'] = self::poolView($db, $gid, $me, (string) ($row['pool_mode'] ?? 'split'));
            $out['pool']['job'] = $hall['job'];
        }
        $out['card'] = self::card($db, $gid, $me, $place['role']);
        return $out;
    }

    /** My ID card: my character's name, the group, my title (the charter wall's, else my role), since when. */
    public static function card(Db $db, int $gid, int $me, string $role): array
    {
        $joined = $db->value('SELECT joined_at FROM ' . $db->table(Groups::MEMBERS) . ' WHERE group_id = ? AND user_id = ?', [$gid, $me]);
        $title = $db->value('SELECT title FROM ' . $db->table(HallLibrary::TITLES) . ' WHERE group_id = ? AND user_id = ?', [$gid, $me]);
        $name = (new Characters($db))->namesOf([$me])[$me] ?? Groups::UNNAMED_PLAYER;
        return [
            'id' => $me,
            'name' => $name,
            'title' => is_string($title) && $title !== '' ? $title : ['admin' => 'Administrator', 'officer' => 'Officer'][$role] ?? 'Member',
            'role' => $role,
            'since' => SaveShape::time(is_string($joined) ? $joined : null),
        ];
    }

    private static function bankLog(Db $db, int $gid): array
    {
        $rows = $db->rows('SELECT actor_id, kind, amount, balance, why, created_at FROM ' . $db->table(self::BANK_LOG) . ' WHERE group_id = ? ORDER BY id DESC LIMIT ' . self::LOG_SHOWN, [$gid]);
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['actor_id'], $rows));
        return array_map(static fn (array $r): array => [
            'at' => SaveShape::time($r['created_at']),
            'who' => ['id' => (int) $r['actor_id'], 'name' => $names[(int) $r['actor_id']] ?? Groups::UNNAMED_PLAYER],
            'kind' => (string) $r['kind'],
            'amount' => (int) $r['amount'],
            'balance' => (int) $r['balance'],
            'why' => (string) $r['why'],
        ], $rows);
    }

    private static function poolView(Db $db, int $gid, int $me, string $mode): array
    {
        $economy = Economy::shared();
        $rows = $db->rows('SELECT user_id, class_tsid, SUM(n) AS n FROM ' . $db->table(self::POOL) . ' WHERE group_id = ? AND n > 0 GROUP BY user_id, class_tsid', [$gid]);
        $classes = [];
        $value = [];
        foreach ($rows as $r) {
            $c = (string) $r['class_tsid'];
            $u = (int) $r['user_id'];
            $n = (int) $r['n'];
            $classes[$c] ??= ['class' => $c, 'n' => 0, 'mine' => 0];
            $classes[$c]['n'] += $n;
            if ($u === $me) {
                $classes[$c]['mine'] += $n;
            }
            $value[$u] = ($value[$u] ?? 0) + $n * self::unitValue($economy, $c);
        }
        ksort($classes);
        $names = (new Characters($db))->namesOf(array_keys($value));
        $all = array_sum($value);
        $shares = [];
        foreach ($value as $u => $v) {
            $shares[] = ['id' => $u, 'name' => $names[$u] ?? Groups::UNNAMED_PLAYER, 'value' => (int) round($v), 'pct' => $all > 0 ? (int) round(100 * $v / $all) : 0];
        }
        usort($shares, static fn (array $a, array $b): int => $b['value'] <=> $a['value'] ?: $a['id'] <=> $b['id']);
        $runs = $db->rows('SELECT actor_id, machine, recipe, qty, made, shares, mode, created_at FROM ' . $db->table(self::RUNS) . ' WHERE group_id = ? ORDER BY id DESC LIMIT ' . self::RUNS_SHOWN, [$gid]);
        $who = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['actor_id'], $runs));
        return [
            'mode' => $mode === 'cabinet' ? 'cabinet' : 'split',
            'hopper' => array_values($classes),
            'shares' => $shares,
            'runs' => array_map(static fn (array $r): array => [
                'at' => SaveShape::time($r['created_at']),
                'who' => ['id' => (int) $r['actor_id'], 'name' => $who[(int) $r['actor_id']] ?? Groups::UNNAMED_PLAYER],
                'machine' => (string) $r['machine'],
                'recipe' => (string) $r['recipe'],
                'qty' => (int) $r['qty'],
                'made' => (object) (json_decode((string) $r['made'], true) ?: []),
                'shares' => json_decode((string) $r['shares'], true) ?: [],
                'mode' => (string) $r['mode'],
            ], $runs),
        ];
    }

    // —— The bank ——

    #[Route(Method::Post, '/groddle/v1/groups/{id:\d+}/bank/deposit', policy: new Policy(Access::SignedIn))]
    public function depositRoute(Request $request, string $id): Response
    {
        return $this->bankRoute($request, (int) $id, 'deposit');
    }

    #[Route(Method::Post, '/groddle/v1/groups/{id:\d+}/bank/withdraw', policy: new Policy(Access::SignedIn))]
    public function withdrawRoute(Request $request, string $id): Response
    {
        return $this->bankRoute($request, (int) $id, 'withdraw');
    }

    private function bankRoute(Request $request, int $gid, string $kind): Response
    {
        self::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $body = $request->json();
        $op = $body['op'] ?? null;
        $n = $body['n'] ?? null;
        if (!self::opId($op, 'hbk')) {
            throw new RestError('groddle_bank_invalid', 'Name the move.', 400);
        }
        $db = $this->minn->db;
        $ledger = Ledger::fromSeams($this->minn);
        $why = (string) ($body['why'] ?? '');
        $out = self::settle($db, fn () => $kind === 'deposit'
            ? self::deposit($db, $ledger, $op, $gid, $me, $n, time())
            : self::withdraw($db, $ledger, $op, $gid, $me, $n, $why, time()));
        if (($out['status'] ?? '') === 'settled' && empty($out['again'])) {
            $this->tell($gid, 'bank', $out['note'] ?? '');
        }
        unset($out['note']);
        return Response::json($out, ($out['status'] ?? '') === 'refused' ? 409 : 200);
    }

    /** A member's own currants into the group's bank, once per op. */
    public static function deposit(Db $db, Ledger $ledger, string $op, int $gid, int $me, mixed $n, int $now): array
    {
        $again = self::again($db, $op, $me, 'bank_in');
        if ($again !== null) {
            return $again;
        }
        if (Groups::memberOf($db, $gid, $me) === null) {
            return self::refuse('member', self::TEXT_MEMBER);
        }
        if (!is_int($n) || $n <= 0 || $n > self::DEPOSIT_MAX) {
            return self::refuse('amount', self::TEXT_AMOUNT);
        }
        $state = $ledger->lock($me, $now);
        if ($state['currants'] < $n) {
            return self::refuse('short', self::TEXT_AFFORD);
        }
        $balance = self::lockExtras($db, $gid, $now)['balance'];
        if ($balance + $n > self::BALANCE_MAX) {
            return self::refuse('full', self::TEXT_FULL);
        }
        $stamp = gmdate('Y-m-d H:i:s', $now);
        LedgerBoxes::move($db, $me, $state['currants'] - $n, $state['items'], $state['items'], $now);
        LedgerBoxes::trade($db, $op, $me, LedgerBoxes::goods([], $n), LedgerBoxes::goods([], 0), $stamp);
        $after = $balance + $n;
        self::setBalance($db, $gid, $after, $stamp);
        self::bankLine($db, $gid, $me, 'deposit', $n, $after, '', $stamp);
        $ledger->log($me, 'hall', ['bank' => $op, 'group' => $gid, 'gave' => ['currants' => $n]], $now);
        $out = ['status' => 'settled', 'op' => $op, 'kind' => 'deposit', 'n' => $n, 'balance' => $after, 'gave' => (object) [], 'got' => (object) [], 'currants' => -$n];
        self::record($db, $op, $gid, $me, 'bank_in', '', $n, $out, $now);
        return $out + ['note' => self::name($db, $me) . ' put ' . number_format($n) . " currants in the group's bank."];
    }

    /** The administrator or an officer takes currants out, saying why, once per op; never more than the balance. */
    public static function withdraw(Db $db, Ledger $ledger, string $op, int $gid, int $me, mixed $n, string $why, int $now): array
    {
        $again = self::again($db, $op, $me, 'bank_out');
        if ($again !== null) {
            return $again;
        }
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null) {
            return self::refuse('member', self::TEXT_MEMBER);
        }
        if ($place['role'] === 'member') {
            return self::refuse('lead', self::TEXT_LEAD);
        }
        if (!is_int($n) || $n <= 0 || $n > self::BALANCE_MAX) {
            return self::refuse('amount', self::TEXT_AMOUNT);
        }
        $why = self::why($why);
        if ($why === '') {
            return self::refuse('why', self::TEXT_WHY);
        }
        $state = $ledger->lock($me, $now);
        $balance = self::lockExtras($db, $gid, $now)['balance'];
        if ($balance < $n) {
            return self::refuse('balance', self::TEXT_BALANCE) + ['balance' => $balance];
        }
        $stamp = gmdate('Y-m-d H:i:s', $now);
        LedgerBoxes::move($db, $me, $state['currants'] + $n, $state['items'], $state['items'], $now);
        LedgerBoxes::trade($db, $op, $me, LedgerBoxes::goods([], 0), LedgerBoxes::goods([], $n), $stamp);
        $after = $balance - $n;
        self::setBalance($db, $gid, $after, $stamp);
        self::bankLine($db, $gid, $me, 'withdraw', $n, $after, $why, $stamp);
        $ledger->log($me, 'hall', ['bank' => $op, 'group' => $gid, 'got' => ['currants' => $n], 'why' => $why], $now);
        $out = ['status' => 'settled', 'op' => $op, 'kind' => 'withdraw', 'n' => $n, 'balance' => $after, 'why' => $why, 'gave' => (object) [], 'got' => (object) [], 'currants' => $n];
        self::record($db, $op, $gid, $me, 'bank_out', '', $n, $out, $now);
        return $out + ['note' => self::name($db, $me) . ' took ' . number_format($n) . " currants from the group's bank: {$why}"];
    }

    /**
     * A shop box set to pay the bank: its sale's takings go to the bank, a ledger line in the
     * stocker's name (HallSocial::buy, inside its transaction, after the buyer's ledger row). Returns
     * the balance after, or null when the box pays its stocker (or stage 3 is off).
     */
    public static function shopTakings(Db $db, int $gid, int $stocker, string $paysTo, int $total, string $what, int $now): ?int
    {
        if (!self::on() || $paysTo !== 'bank' || $total <= 0 || $stocker <= 0) {
            return null;
        }
        $balance = self::lockExtras($db, $gid, $now)['balance'];
        $after = min(self::BALANCE_MAX, $balance + $total);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        self::setBalance($db, $gid, $after, $stamp);
        self::bankLine($db, $gid, $stocker, 'shop', $after - $balance, $after, mb_substr("Shop sale: {$what}", 0, self::WHY_MAX), $stamp);
        return $after;
    }

    #[Route(Method::Put, '/groddle/v1/halls/{id:\d+}/boxes/{uid:\d+}/pays', policy: new Policy(Access::SignedIn))]
    public function paysRoute(Request $request, string $id, string $uid): Response
    {
        self::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $to = $request->json()['to'] ?? null;
        if ($to !== 'stocker' && $to !== 'bank') {
            throw new RestError('groddle_box_invalid', 'Say where the takings go: stocker or bank.', 400);
        }
        $db = $this->minn->db;
        $out = self::settle($db, fn () => self::setPays($db, (int) $id, (int) $uid, $me, $to));
        return Response::json($out);
    }

    /** The box's stocker chooses where its takings go from now on. */
    public static function setPays(Db $db, int $gid, int $uid, int $me, string $to): array
    {
        $t = $db->table(HallSocial::BOXES_TABLE);
        $box = $db->row("SELECT stocked_by FROM {$t} WHERE group_id = ? AND uid = ? FOR UPDATE", [$gid, $uid]);
        if ($box === null || (int) $box['stocked_by'] !== $me || Groups::memberOf($db, $gid, $me) === null) {
            throw new RestError('groddle_hall_box_theirs', self::TEXT_BOX, 403);
        }
        $db->execute("UPDATE {$t} SET pays_to = ? WHERE group_id = ? AND uid = ?", [$to, $gid, $uid]);
        return ['uid' => $uid, 'pays' => $to];
    }

    // —— The hopper ——

    #[Route(Method::Post, '/groddle/v1/groups/{id:\d+}/pool/put', policy: new Policy(Access::SignedIn))]
    public function putRoute(Request $request, string $id): Response
    {
        return $this->poolRoute($request, (int) $id, 'put');
    }

    #[Route(Method::Post, '/groddle/v1/groups/{id:\d+}/pool/take', policy: new Policy(Access::SignedIn))]
    public function takeRoute(Request $request, string $id): Response
    {
        return $this->poolRoute($request, (int) $id, 'take');
    }

    #[Route(Method::Post, '/groddle/v1/groups/{id:\d+}/pool/run', policy: new Policy(Access::SignedIn))]
    public function runRoute(Request $request, string $id): Response
    {
        return $this->poolRoute($request, (int) $id, 'run');
    }

    private function poolRoute(Request $request, int $gid, string $kind): Response
    {
        self::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $body = $request->json();
        $op = $body['op'] ?? null;
        if (!self::opId($op, 'hpl')) {
            throw new RestError('groddle_pool_invalid', 'Name the move.', 400);
        }
        $db = $this->minn->db;
        $ledger = Ledger::fromSeams($this->minn);
        $now = time();
        $out = self::settle($db, function () use ($db, $ledger, $op, $gid, $me, $kind, $body, $now): array {
            if ($kind === 'run') {
                return self::run($db, $op, $gid, $me, (string) ($body['machine'] ?? ''), (string) ($body['recipe'] ?? ''), $body['qty'] ?? null, HomeYard::learned(Neighbours::state($db, $me)), $now);
            }
            return self::move($db, $ledger, $op, $gid, $me, $kind, (string) ($body['class'] ?? ''), $body['n'] ?? null, $now);
        });
        if (($out['status'] ?? '') === 'settled' && empty($out['again'])) {
            $this->tell($gid, 'pool', $out['note'] ?? '');
            if ($kind === 'run' && ($out['mode'] ?? '') === 'cabinet' && !empty($out['job'])) {
                $this->tellCabinet($gid, (string) $out['job']);
            }
        }
        unset($out['note'], $out['job']);
        return Response::json($out, ($out['status'] ?? '') === 'refused' ? 409 : 200);
    }

    /** What the hopper takes: the room's machines' recipe inputs, and Fuel Cells. */
    public static function poolClasses(): array
    {
        $out = [self::FUEL_CELL => true];
        $rules = HomeMachines::rules();
        foreach (self::MACHINES as $m) {
            foreach ($rules['machines'][$m]['recipes'] ?? [] as $r) {
                foreach (array_keys($r['in']) as $c) {
                    $out[(string) $c] = true;
                }
            }
        }
        return array_keys($out);
    }

    /** A member puts their own things in, or takes back what of theirs is still there. */
    public static function move(Db $db, Ledger $ledger, string $op, int $gid, int $me, string $kind, string $class, mixed $n, int $now): array
    {
        $again = self::again($db, $op, $me, 'pool_' . $kind);
        if ($again !== null) {
            return $again;
        }
        $hall = HallSocial::hallOf($db, $gid);
        if ($hall === null) {
            return self::refuse('hall', self::TEXT_NO_HALL);
        }
        if (Groups::memberOf($db, $gid, $me) === null) {
            return self::refuse('member', self::TEXT_MEMBER_POOL);
        }
        if (!in_array($class, self::poolClasses(), true)) {
            return self::refuse('cant', self::TEXT_POOL_CANT);
        }
        if (!is_int($n) || $n <= 0 || $n > self::POOL_MAX) {
            return self::refuse('amount', self::TEXT_POOL_SHORT);
        }
        self::lockHall($db, $gid, $hall['job'], $now);
        $state = $ledger->lock($me, $now);
        self::lockExtras($db, $gid, $now);
        $perCell = (int) HomeMachines::rules()['perCell'];
        $stored = $class === self::FUEL_CELL ? self::FUEL : $class;
        $units = $class === self::FUEL_CELL ? $n * $perCell : $n;
        $p = $db->table(self::POOL);
        $items = $state['items'];
        $stamp = gmdate('Y-m-d H:i:s', $now);
        if ($kind === 'put') {
            if ((int) ($items[$class] ?? 0) < $n) {
                return self::refuse('short', self::TEXT_POOL_SHORT);
            }
            $held = (int) $db->value("SELECT COALESCE(SUM(n), 0) FROM {$p} WHERE group_id = ? AND class_tsid = ?", [$gid, $stored]);
            $cap = $class === self::FUEL_CELL ? self::POOL_MAX * $perCell : self::POOL_MAX;
            if ($held + $units > $cap) {
                return self::refuse('full', self::TEXT_POOL_FULL);
            }
            $items[$class] -= $n;
            $db->execute("INSERT INTO {$p} (group_id, user_id, class_tsid, n, created_at) VALUES (?, ?, ?, ?, ?)", [$gid, $me, $stored, $units, $stamp]);
            LedgerBoxes::move($db, $me, $state['currants'], $items, $state['items'], $now);
            LedgerBoxes::trade($db, $op, $me, LedgerBoxes::goods([$class => $n], 0), LedgerBoxes::goods([], 0), $stamp);
            $gave = [$class => $n];
            $got = [];
        } else {
            // Back out newest first, from your own rows only.
            $rows = $db->rows("SELECT id, n FROM {$p} WHERE group_id = ? AND user_id = ? AND class_tsid = ? AND n > 0 ORDER BY id DESC FOR UPDATE", [$gid, $me, $stored]);
            $mine = array_sum(array_map(static fn (array $r): int => (int) $r['n'], $rows));
            if ($mine < $units) {
                return self::refuse('yours', self::TEXT_POOL_YOURS);
            }
            $left = $units;
            foreach ($rows as $r) {
                if ($left <= 0) {
                    break;
                }
                $take = min($left, (int) $r['n']);
                $db->execute("UPDATE {$p} SET n = n - ? WHERE id = ?", [$take, (int) $r['id']]);
                $left -= $take;
            }
            $db->execute("DELETE FROM {$p} WHERE group_id = ? AND n <= 0", [$gid]);
            $items[$class] = ($items[$class] ?? 0) + $n;
            LedgerBoxes::move($db, $me, $state['currants'], $items, $state['items'], $now);
            LedgerBoxes::trade($db, $op, $me, LedgerBoxes::goods([], 0), LedgerBoxes::goods([$class => $n], 0), $stamp);
            $gave = [];
            $got = [$class => $n];
        }
        $ledger->log($me, 'hall', ['pool' => $op, 'group' => $gid, 'gave' => (object) $gave, 'got' => (object) $got], $now);
        $label = Economy::shared()->label($class, $n);
        $out = ['status' => 'settled', 'op' => $op, 'kind' => $kind, 'class' => $class, 'n' => $n, 'gave' => (object) $gave, 'got' => (object) $got, 'currants' => 0];
        self::record($db, $op, $gid, $me, 'pool_' . $kind, $class, $n, $out, $now);
        return $out + ['note' => self::name($db, $me) . ($kind === 'put' ? " put {$label} in the hall's hopper." : " took {$label} back from the hall's hopper.")];
    }

    /**
     * Any member who knows the machine's skill runs a batch from the hopper (POOL_RULE): inputs and
     * fuel first in, first out; the output shared by the currant value each member's things gave
     * the batch (largest remainder), by mail, or into the group cabinet when the hopper says so.
     *
     * @param list<string> $skills the runner's learned skills
     */
    public static function run(Db $db, string $op, int $gid, int $me, string $machine, string $recipe, mixed $qty, array $skills, int $now): array
    {
        $again = self::again($db, $op, $me, 'pool_run');
        if ($again !== null) {
            return $again;
        }
        $hall = HallSocial::hallOf($db, $gid);
        if ($hall === null) {
            return self::refuse('hall', self::TEXT_NO_HALL);
        }
        if (Groups::memberOf($db, $gid, $me) === null) {
            return self::refuse('member', self::TEXT_MEMBER_POOL);
        }
        $rules = HomeMachines::rules();
        $m = in_array($machine, self::MACHINES, true) ? ($rules['machines'][$machine] ?? null) : null;
        $r = is_array($m) ? ($m['recipes'][$recipe] ?? null) : null;
        if (!is_array($r)) {
            return self::refuse('recipe', self::TEXT_RECIPE);
        }
        if (!in_array((string) $m['skill'], $skills, true)) {
            return self::refuse('skill', sprintf(self::TEXT_SKILL, HomeMachines::skillName((string) $m['skill'])));
        }
        if (!is_int($qty) || $qty < 1 || $qty > max(1, (int) $r['limit'])) {
            return self::refuse('qty', self::TEXT_QTY);
        }
        $hallRow = self::lockHall($db, $gid, $hall['job'], $now);
        $extras = self::lockExtras($db, $gid, $now);
        $need = [];
        foreach ($r['in'] as $c => $n) {
            $need[(string) $c] = (int) $n * $qty;
        }
        $fuel = max(1, HomeMachines::jobFuel($rules, $machine, (int) $r['fuel'], $qty, []));
        $p = $db->table(self::POOL);
        $rows = $db->rows("SELECT id, user_id, class_tsid, n FROM {$p} WHERE group_id = ? AND n > 0 ORDER BY id ASC FOR UPDATE", [$gid]);
        $have = [];
        foreach ($rows as $row) {
            $have[(string) $row['class_tsid']] = ($have[(string) $row['class_tsid']] ?? 0) + (int) $row['n'];
        }
        foreach ($need as $c => $n) {
            if (($have[$c] ?? 0) < $n) {
                return self::refuse('need', self::TEXT_POOL_NEED);
            }
        }
        if (($have[self::FUEL] ?? 0) < $fuel) {
            return self::refuse('fuel', self::TEXT_POOL_FUEL);
        }
        $need[self::FUEL] = $fuel;
        $economy = Economy::shared();
        [$used, $weights, $order] = self::consume($rows, $need, static fn (string $c): float => self::unitValue($economy, $c));
        $made = [];
        foreach ($r['out'] as $c => $n) {
            $made[(string) $c] = (int) $n * $qty;
        }
        $mode = (string) ($extras['pool_mode'] ?? 'split') === 'cabinet' ? 'cabinet' : 'split';
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $split = [];
        $cabinet = null;
        if ($mode === 'cabinet') {
            $pack = LedgerStarter::table();
            $contents = LedgerBoxes::slots(HallSocial::CABINET, is_string($hallRow['cabinet'] ?? null) ? json_decode((string) $hallRow['cabinet'], true) : null);
            foreach ($made as $c => $n) {
                $max = (int) ($pack['classes'][$c][0] ?? 0);
                if (LedgerBoxes::room($contents, $c, $max, null) < $n) {
                    return self::refuse('cabinet', self::TEXT_CABINET_FULL);
                }
                LedgerBoxes::applyOne($contents, 'put', $c, $n, null, $max);
            }
            $db->execute('UPDATE ' . $db->table(HallSocial::TABLE) . ' SET cabinet = ?, updated_at = ? WHERE group_id = ?', [(string) json_encode($contents, JSON_UNESCAPED_SLASHES), $stamp, $gid]);
            $cabinet = $contents;
        } else {
            foreach ($made as $c => $n) {
                foreach (self::split($n, $weights, $order) as $u => $k) {
                    if ($k > 0) {
                        $split[$u][$c] = ($split[$u][$c] ?? 0) + $k;
                    }
                }
            }
            $groupName = (string) ($db->value('SELECT name FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ?', [$gid]) ?? '');
            $mailText = self::poolMailText($groupName);
            foreach ($split as $u => $items) {
                GardenPayout::mail($db, (int) $u, $items, $mailText, $stamp);
            }
        }
        foreach ($used as $id => $take) {
            $db->execute("UPDATE {$p} SET n = n - ? WHERE id = ?", [$take, $id]);
        }
        $db->execute("DELETE FROM {$p} WHERE group_id = ? AND n <= 0", [$gid]);
        $names = (new Characters($db))->namesOf(array_map('intval', array_keys($weights)));
        $total = array_sum($weights);
        $shares = [];
        foreach ($order as $u) {
            $shares[] = ['id' => $u, 'name' => $names[$u] ?? Groups::UNNAMED_PLAYER, 'pct' => $total > 0 ? (int) round(100 * $weights[$u] / $total) : 0, 'items' => (object) ($split[$u] ?? [])];
        }
        $db->execute('INSERT INTO ' . $db->table(self::RUNS) . ' (op, group_id, actor_id, machine, recipe, qty, made, shares, mode, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$op, $gid, $me, $machine, $recipe, $qty, (string) json_encode((object) $made), (string) json_encode($shares, JSON_UNESCAPED_UNICODE), $mode, $stamp]);
        $what = implode(', ', array_map(static fn (string $c, int $n): string => $economy->label($c, $n), array_keys($made), $made));
        $label = HomeMachines::label($rules, $machine);
        $note = self::name($db, $me) . " ran the hall's {$label} from the hopper: {$what}, " . ($mode === 'cabinet' ? 'into the group cabinet.' : 'shared by ' . count($shares) . (count($shares) === 1 ? ' member.' : ' members.'));
        $out = ['status' => 'settled', 'op' => $op, 'machine' => $machine, 'recipe' => $recipe, 'qty' => $qty, 'made' => (object) $made, 'shares' => $shares, 'mode' => $mode, 'gave' => (object) [], 'got' => (object) [], 'currants' => 0];
        self::record($db, $op, $gid, $me, 'pool_run', $recipe, $qty, $out, $now);
        return $out + ['note' => $note] + ($mode === 'cabinet' ? ['job' => (string) $hall['job'], 'cabinet' => $cabinet] : []);
    }

    /**
     * PURE: take `need` (class => units) from the hopper's rows (oldest first). Returns [used: row
     * id => units, weights: user => currant value given, order: users by their first row used].
     *
     * @param list<array{id: mixed, user_id: mixed, class_tsid: mixed, n: mixed}> $rows
     * @param array<string, int> $need
     * @return array{0: array<int, int>, 1: array<int, float>, 2: list<int>}
     */
    public static function consume(array $rows, array $need, callable $value): array
    {
        $used = [];
        $weights = [];
        $order = [];
        foreach ($rows as $row) {
            $c = (string) $row['class_tsid'];
            $left = $need[$c] ?? 0;
            if ($left <= 0) {
                continue;
            }
            $take = min($left, (int) $row['n']);
            if ($take <= 0) {
                continue;
            }
            $need[$c] = $left - $take;
            $used[(int) $row['id']] = $take;
            $u = (int) $row['user_id'];
            if (!isset($weights[$u])) {
                $order[] = $u;
                $weights[$u] = 0.0;
            }
            $weights[$u] += $take * $value($c);
        }
        return [$used, $weights, $order];
    }

    /**
     * PURE: n whole things shared by weight (largest remainder; a tie goes to whoever comes first
     * in `order`).
     *
     * @param array<int, float> $weights
     * @param list<int> $order
     * @return array<int, int>
     */
    public static function split(int $n, array $weights, array $order): array
    {
        $total = array_sum($weights);
        $out = [];
        if ($n <= 0 || $total <= 0) {
            return $out;
        }
        $rest = [];
        $given = 0;
        foreach ($order as $i => $u) {
            $exact = $n * $weights[$u] / $total;
            $out[$u] = (int) floor($exact + 1e-9);
            $given += $out[$u];
            $rest[] = [$exact - $out[$u], $i, $u];
        }
        usort($rest, static fn (array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
        for ($k = 0; $given < $n && $k < count($rest); $k++, $given++) {
            $out[$rest[$k][2]]++;
        }
        return $out;
    }

    /** PURE: the hopper share letter naming the group (#1308), else POOL_MAIL. */
    public static function poolMailText(string $group = ''): string
    {
        $name = trim($group);
        return $name === '' ? self::POOL_MAIL : "Your share of a batch from the hall hopper for {$name}.";
    }

    /** PURE: the mailbox subject for a hopper share letter (old unnamed or #1308 named), or null. */
    public static function subject(string $text): ?string
    {
        if ($text === self::POOL_MAIL || (str_starts_with($text, 'Your share of a batch from the hall hopper for ') && str_ends_with($text, '.'))) {
            return self::POOL_MAIL_SUBJECT;
        }
        return null;
    }

    /** A unit's currant value in the hopper: a fuel unit is a Fuel Cell's over perCell. */
    public static function unitValue(Economy $economy, string $class): float
    {
        if ($class === self::FUEL) {
            return $economy->value(self::FUEL_CELL) / max(1, (int) HomeMachines::rules()['perCell']);
        }
        return $economy->value($class);
    }

    #[Route(Method::Put, '/groddle/v1/groups/{id:\d+}/pool', policy: new Policy(Access::SignedIn))]
    public function modeRoute(Request $request, string $id): Response
    {
        self::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $mode = $request->json()['mode'] ?? null;
        if ($mode !== 'split' && $mode !== 'cabinet') {
            throw new RestError('groddle_pool_invalid', 'Say where batches go: split or cabinet.', 400);
        }
        $db = $this->minn->db;
        $gid = (int) $id;
        self::settle($db, function () use ($db, $gid, $me, $mode): void {
            self::lead($db, $gid, $me, self::TEXT_LEAD_POOL);
            self::lockExtras($db, $gid, time());
            $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET pool_mode = ? WHERE group_id = ?', [$mode, $gid]);
        });
        $this->tell($gid, 'pool', self::name($db, $me) . ($mode === 'cabinet' ? " set the hall's hopper to put its batches in the group cabinet." : " set the hall's hopper to share its batches among the members who filled it."));
        return Response::json(['mode' => $mode]);
    }

    // —— The crest ——

    #[Route(Method::Put, '/groddle/v1/groups/{id:\d+}/crest', policy: new Policy(Access::SignedIn))]
    public function crestRoute(Request $request, string $id): Response
    {
        self::guard();
        $me = $this->me();
        Logins::guard($request, $me);
        $body = $request->json();
        $crest = self::crestOf($body);
        // I406: a game from before the banner's cloth sends none, and does not turn it white.
        $cloth = array_key_exists('cloth', $body);
        $clear = ($body['shape'] ?? null) === '' && ($body['symbol'] ?? null) === '' && ($body['field'] ?? null) === '' && ($body['charge'] ?? null) === '';
        if ($crest === null && !$clear) {
            throw new RestError('groddle_crest_invalid', self::TEXT_CREST, 400);
        }
        $db = $this->minn->db;
        $gid = (int) $id;
        $crest = self::settle($db, function () use ($db, $gid, $me, $crest, $cloth): ?array {
            self::lead($db, $gid, $me, self::TEXT_LEAD_CREST);
            $row = self::lockExtras($db, $gid, time());
            if ($crest !== null && !$cloth) {
                $crest = self::crestOf($crest + ['cloth' => self::crestFrom($row['crest'] ?? null)['cloth'] ?? '']);
            }
            $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET crest = ? WHERE group_id = ?', [$crest === null ? '' : implode(':', $crest), $gid]);
            return $crest;
        });
        $this->tell($gid, 'crest', self::name($db, $me) . ($crest === null ? " took down the group's crest." : " changed the group's crest."));
        return Response::json(['crest' => $crest]);
    }

    /**
     * A crest from a request ({shape, symbol, field, charge, cloth?}), or null when any key is not ours. The
     * cloth (I406, ours) is the Hall Banner's own colour, one of COLOURS; white, every group's until they
     * choose, is '' and left out, so a crest without one is the four parts it always was.
     */
    public static function crestOf(mixed $b): ?array
    {
        if (!is_array($b)) {
            return null;
        }
        $c = ['shape' => $b['shape'] ?? null, 'symbol' => $b['symbol'] ?? null, 'field' => $b['field'] ?? null, 'charge' => $b['charge'] ?? null];
        if (!in_array($c['shape'], self::SHAPES, true) || !in_array($c['symbol'], self::SYMBOLS, true) || !in_array($c['field'], self::COLOURS, true) || !in_array($c['charge'], self::COLOURS, true) || $c['field'] === $c['charge']) {
            return null;
        }
        $cloth = $b['cloth'] ?? '';
        if ($cloth !== '' && !in_array($cloth, self::COLOURS, true)) {
            return null;
        }
        return $cloth === '' ? $c : $c + ['cloth' => $cloth];
    }

    /** The stored crest ("shape:symbol:field:charge", and ":cloth" when it is not white), or null. */
    public static function crestFrom(mixed $s): ?array
    {
        $p = explode(':', is_string($s) ? $s : '');
        if (count($p) !== 4 && count($p) !== 5) {
            return null;
        }
        $shape = self::LEGACY_SHAPES[$p[0]] ?? $p[0];
        $symbol = in_array($p[1], self::LEGACY_SYMBOLS, true) ? '' : $p[1];
        return self::crestOf(['shape' => $shape, 'symbol' => $symbol, 'field' => $p[2], 'charge' => $p[3], 'cloth' => $p[4] ?? '']);
    }

    /**
     * The groups' crests by id (a crest is public: it hangs on the hall's sign).
     *
     * @param list<int> $ids
     * @return array<int, array>
     */
    public static function crestsOf(Db $db, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $rows = $db->rows('SELECT e.group_id, e.crest FROM ' . $db->table(self::TABLE) . ' e JOIN ' . $db->table(Groups::TABLE) . " g ON g.id = e.group_id WHERE e.group_id IN ({$in}) AND e.crest <> ''", $ids);
        $out = [];
        foreach ($rows as $r) {
            $c = self::crestFrom($r['crest']);
            if ($c !== null) {
                $out[(int) $r['group_id']] = $c;
            }
        }
        return $out;
    }

    // —— Helpers ——

    /**
     * MariaDB's codes that say "run the transaction again": snapshot changed (1020), lock wait (1205),
     * deadlock (1213), and a duplicate key (1062): the same op settled by another request a moment
     * before (READ COMMITTED takes no gap lock on an op not yet written), so the next try finds it and
     * answers as that one did.
     */
    private const RETRY_CODES = [1020, 1062, 1205, 1213];

    /**
     * One move in one transaction, READ COMMITTED (as Ledger::atomically, with more retries): every
     * decision here is made from rows read FOR UPDATE (the op, the player's ledger row, the group's
     * extras row, the hopper's rows), so a newer committed row is what it should see. Under the
     * default REPEATABLE READ with MariaDB's snapshot isolation, the members' and officers' moves
     * racing for one group's row were refused "Record has changed since last read" (1020) more times
     * than a retry or two could clear (tests/hall-extras-site.test.js races 10 at once).
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function settle(Db $db, callable $work): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                $db->execute('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                return $db->transaction($work);
            } catch (\mysqli_sql_exception $e) {
                if ($try >= 12 || !in_array($e->getCode(), self::RETRY_CODES, true)) {
                    throw $e;
                }
                usleep(random_int(5000, 20000) * $try);
            }
        }
    }

    public static function opId(mixed $op, string $prefix): bool
    {
        return is_string($op) && preg_match('/^' . $prefix . '-[0-9a-f]{16}$/', $op) === 1;
    }

    /** A withdrawal's reason: one line, word-filtered, at most WHY_MAX. */
    public static function why(string $s): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\p{Cc}\p{Cf}]/u', ' ', $s) ?? '') ?? '');
        return WordFilter::text(mb_substr($s, 0, self::WHY_MAX));
    }

    private static function refuse(string $why, string $text): array
    {
        return ['status' => 'refused', 'why' => $why, 'text' => $text];
    }

    private static function lead(Db $db, int $gid, int $me, string $text): void
    {
        $place = Groups::memberOf($db, $gid, $me);
        if ($place === null || $place['role'] === 'member') {
            throw new RestError('groddle_group_lead', $text, 403);
        }
    }

    /** The group's extras row, made the first time, locked. */
    private static function lockExtras(Db $db, int $gid, int $now): array
    {
        $t = $db->table(self::TABLE);
        $db->execute("INSERT IGNORE INTO {$t} (group_id, balance, pool_mode, crest, updated_at) VALUES (?, 0, 'split', '', ?)", [$gid, gmdate('Y-m-d H:i:s', $now)]);
        $row = $db->row("SELECT balance, pool_mode, crest FROM {$t} WHERE group_id = ? FOR UPDATE", [$gid]) ?? ['balance' => 0, 'pool_mode' => 'split', 'crest' => ''];
        $row['balance'] = (int) $row['balance'];
        return $row;
    }

    /** The group's hall row (HallSocial's), made the first time, locked: the first lock a hopper move takes. */
    private static function lockHall(Db $db, int $gid, string $job, int $now): array
    {
        $t = $db->table(HallSocial::TABLE);
        $db->execute("INSERT IGNORE INTO {$t} (group_id, job_id, rev, updated_at) VALUES (?, ?, 0, ?)", [$gid, $job, gmdate('Y-m-d H:i:s', $now)]);
        return $db->row("SELECT cabinet FROM {$t} WHERE group_id = ? FOR UPDATE", [$gid]) ?? ['cabinet' => null];
    }

    private static function setBalance(Db $db, int $gid, int $balance, string $stamp): void
    {
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET balance = ?, updated_at = ? WHERE group_id = ?', [$balance, $stamp, $gid]);
    }

    private static function bankLine(Db $db, int $gid, int $actor, string $kind, int $amount, int $balance, string $why, string $stamp): void
    {
        $db->execute('INSERT INTO ' . $db->table(self::BANK_LOG) . ' (group_id, actor_id, kind, amount, balance, why, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$gid, $actor, $kind, $amount, $balance, $why, $stamp]);
    }

    /** An op asked again: its stored answer with again: true; a refusal when it is another player's or kind; null when new. */
    private static function again(Db $db, string $op, int $actor, string $kind): ?array
    {
        $had = $db->row('SELECT actor_id, kind, answer FROM ' . $db->table(HallSocial::OPS) . ' WHERE op = ? FOR UPDATE', [$op]);
        if ($had === null) {
            return null;
        }
        if ((int) $had['actor_id'] !== $actor || $had['kind'] !== $kind) {
            return self::refuse('gone', self::TEXT_WRONG);
        }
        $answer = json_decode((string) $had['answer'], true);
        $answer = is_array($answer) ? $answer : ['status' => 'settled'];
        foreach (['gave', 'got', 'made'] as $k) {
            if (array_key_exists($k, $answer)) {
                $answer[$k] = (object) $answer[$k];
            }
        }
        return $answer + ['again' => true];
    }

    private static function record(Db $db, string $op, int $gid, int $actor, string $kind, string $class, int $n, array $answer, int $now): void
    {
        $db->execute('INSERT INTO ' . $db->table(HallSocial::OPS) . ' (op, group_id, actor_id, kind, class_tsid, n, total, answer, created_at) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)', [$op, $gid, $actor, $kind, $class, $n, (string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), gmdate('Y-m-d H:i:s', $now)]);
    }

    private static function name(Db $db, int $id): string
    {
        return (new Characters($db))->namesOf([$id])[$id] ?? Groups::UNNAMED_PLAYER;
    }

    /** Tells the realtime server (its hall_extra: a line in the group's chat, a nudge to members online). */
    private function tell(int $gid, string $kind, string $text): void
    {
        try {
            (new RealtimeCall($this->minn))->post('hall_extra', ['group' => $gid, 'kind' => $kind, 'text' => $text]);
        } catch (\Throwable) {
        }
    }

    /** #1924: notify players in the Hall Room that the group cabinet changed (no chat text: pool already noted it). */
    private function tellCabinet(int $gid, string $job): void
    {
        try {
            (new RealtimeCall($this->minn))->post('hall_note', ['group' => $gid, 'job' => $job, 'kind' => 'cabinet']);
        } catch (\Throwable) {
        }
    }

    private function me(): int
    {
        return $this->minn->reader->userId;
    }
}
