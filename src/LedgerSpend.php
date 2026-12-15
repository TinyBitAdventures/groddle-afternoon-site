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
use Minn\RestError;

/**
 * groddle/v1/ledger/spend: the realtime server spends from one character's
 * ledger (Ledger) for something it runs (G334, groddle-afternoon-server
 * party_spaces.go): a Party Pack that opens a party's Party Space, or the
 * currants the Party ATM takes to extend one; and the 50 currants the Crown
 * Game Teleporter takes for a Game of Crowns (G387, crowns_teleporter.go;
 * items/game_teleporter.js onConversation 213, stats_try_remove_currants(50));
 * and a donation Feat's chunks (G786, #361, feats.go donation): the items a
 * player gave a shrine leave the ledger, so the realtime server counts all of
 * them (groups/feat.js increment adds the full amount), one class the Feat
 * names (DONATIONS), the page having marked the spend applied as the items
 * left its pack. For the realtime server only,
 * signed with the realtime secret (ServiceCall), never with a player's
 * cookie:
 *
 *   POST groddle/v1/ledger/spend       {"op":"party-<16 hex>","id":7,"gave":Goods,"why":"party_pack"|"party_atm"}
 *                                      {"op":"gtele-<16 hex>","id":7,"gave":{"items":[],"currants":50},"why":"game_teleporter"}
 *                                      {"op":"fdon-<16 hex>","id":7,"gave":{"items":[{"c":"sparkly","n":189}],"currants":0},"why":"feat_donation"}
 *                                      {"op":"hreq-<16 hex>","id":7,"gave":{"items":[{"c":"plank","n":10}],"currants":0},"why":"hall_request"}   a group hall's Giant's Request (lane hallgoals)
 *        200 {"status":"settled"} | 409 {"status":"refused","short":{"id":7,"c":"party_pack_toxic_moon"}|{"id":7,"currants":true}}
 *        | 200 {"status":"void"} (given back, or voided before it came)
 *   POST groddle/v1/ledger/spend/void  {"op":"party-…","id":7}
 *        200 {"status":"void"} | 200 {"status":"settled"} (the save already applied it)
 *   POST groddle/v1/ledger/spend/refund  {"op":"party-…","id":7}
 *        200 {"status":"void","gave":[Goods]} (given back, now or before) | 200 {"status":"refused"} (nothing was spent)
 *
 * A spend is recorded as a settled trade with nobody (groddle_trades, b_id
 * 0, b's side applied), so the ledger's own bookkeeping carries it: until the
 * player's save lists the spend id as applied (the trade slice's applied
 * list, which the game writes when the realtime server says the space
 * opened or the ATM took the currants) a save write is compared as if the
 * pack were still there, and a load applies it to the stored save
 * (Ledger::catchUp). Idempotent per op: asking again answers as recorded.
 * The void gives a spend back while no save has applied it (a space that
 * could not open after all), and makes sure a late spend never settles.
 *
 * The refund (party_spaces.go refund, party_persist.go: a spend that bought
 * nothing, or a space that could not come back after a restart of the
 * realtime server) gives a settled spend back whether or not a save has
 * applied it: a settled trade from nobody, trade id <op>-r (a_id the player,
 * a_gave nothing, b_gave what was spent, b's side applied), so the ledger has
 * it back at once and the next load applies it to the save (Ledger::catchUp)
 * while a page that hears party_space_refunded applies it by the same id.
 * Once per spend: asking again answers as before. A spend that never came is
 * recorded void (a late one never settles); one refused or voided gives
 * nothing back, and a void after a refund gives nothing either.
 */
final readonly class LedgerSpend
{
    public const SPEND = '/groddle/v1/ledger/spend';
    public const VOID = '/groddle/v1/ledger/spend/void';
    public const REFUND = '/groddle/v1/ledger/spend/refund';

    /** What the realtime server may spend on, and what each takes. */
    private const WHY = ['party_pack', 'party_atm', 'game_teleporter', 'feat_donation', 'hall_request', 'event', 'event_atm'];

    /**
     * Lane hallgoals: a group hall's Giant's Request takes what a member brings (the realtime server's
     * hall_goals.go checks it is the week's class); one class, at most this many, a class the ledger trades.
     */
    public const HALL_REQUEST_MAX = 500;

    /** G786: the classes a donation Feat counts (the game's feats-mp.js MP_DONATIONS; inc_data_feats_prod.js donate_sparkly). */
    public const DONATIONS = ['sparkly'];

    /** The most one donation spends (feats.go featMaxN). */
    public const DONATION_MAX = 100000;

    /** game_teleporter.js onConversation 213: a Game of Crowns at the teleporter is 50 currants. */
    public const TELEPORTER_PRICE = 50;

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, self::SPEND, policy: new Policy(Access::Public))]
    public function spend(Request $request): Response
    {
        $this->signed($request, self::SPEND);
        $body = json_decode($request->body, true);
        $op = is_array($body) ? ($body['op'] ?? null) : null;
        $id = is_array($body) ? ($body['id'] ?? null) : null;
        $why = is_array($body) ? ($body['why'] ?? null) : null;
        $gave = is_array($body) && is_array($body['gave'] ?? null) ? LedgerMath::goods($body['gave']) : null;
        if (!self::opId($op) || !is_int($id) || $id <= 0 || !in_array($why, self::WHY, true) || !self::opFor($op, $why) || $gave === null || !self::fits($why, $gave)) {
            throw new RestError('groddle_ledger_invalid', 'Not a spend.', 400);
        }
        $out = Ledger::atomically($this->minn->db, fn () => $this->settle($op, $id, $why, $gave, time()));
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    #[Route(Method::Post, self::VOID, policy: new Policy(Access::Public))]
    public function void(Request $request): Response
    {
        $this->signed($request, self::VOID);
        $body = json_decode($request->body, true);
        $op = is_array($body) ? ($body['op'] ?? null) : null;
        $id = is_array($body) ? ($body['id'] ?? null) : null;
        if (!self::opId($op) || !is_int($id) || $id <= 0) {
            throw new RestError('groddle_ledger_invalid', 'Not a spend.', 400);
        }
        return Response::json(Ledger::atomically($this->minn->db, fn () => $this->giveBack($op, $id, time())));
    }

    #[Route(Method::Post, self::REFUND, policy: new Policy(Access::Public))]
    public function refund(Request $request): Response
    {
        $this->signed($request, self::REFUND);
        $body = json_decode($request->body, true);
        $op = is_array($body) ? ($body['op'] ?? null) : null;
        $id = is_array($body) ? ($body['id'] ?? null) : null;
        if (!self::opId($op) || !is_int($id) || $id <= 0) {
            throw new RestError('groddle_ledger_invalid', 'Not a spend.', 400);
        }
        return Response::json(Ledger::atomically($this->minn->db, fn () => $this->refundOnce($op, $id, time())));
    }

    /** A pack is one Party Pack and nothing else; the ATM takes currants and nothing else. */
    private static function fits(string $why, array $gave): bool
    {
        if ($why === 'feat_donation') {
            if ($gave['currants'] !== 0 || count($gave['items']) !== 1) {
                return false;
            }
            $class = (string) array_key_first($gave['items']);
            $n = $gave['items'][$class];
            return in_array($class, self::DONATIONS, true) && $n >= 1 && $n <= self::DONATION_MAX;
        }
        if ($why === 'game_teleporter') {
            return $gave['items'] === [] && $gave['currants'] === self::TELEPORTER_PRICE;
        }
        if ($why === 'hall_request') {
            if ($gave['currants'] !== 0 || count($gave['items']) !== 1) {
                return false;
            }
            $class = (string) array_key_first($gave['items']);
            $n = $gave['items'][$class];
            return $n >= 1 && $n <= self::HALL_REQUEST_MAX && preg_match('/^[a-z0-9_]{1,64}$/', $class) === 1 && Economy::shared()->tradeable($class);
        }
        if ($why === 'party_atm' || $why === 'event' || $why === 'event_atm') {
            return $gave['items'] === [] && $gave['currants'] > 0 && $gave['currants'] <= 100000;
        }
        if ($gave['currants'] !== 0 || count($gave['items']) !== 1) {
            return false;
        }
        $class = (string) array_key_first($gave['items']);
        return $gave['items'][$class] === 1 && preg_match('/^party_pack_[a-z_]{1,48}$/', $class) === 1 && Economy::shared()->tradeable($class);
    }

    /**
     * @param array{items: array<string,int>, currants: int} $gave
     * @return array{status: string, short?: array}
     */
    private function settle(string $op, int $id, string $why, array $gave, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(Ledger::TRADES);
        $held = $db->row("SELECT status FROM {$t} WHERE trade_id = ? FOR UPDATE", [$op]);
        if ($held !== null) {
            return ['status' => (string) $held['status']];
        }
        $ledger = Ledger::fromSeams($this->minn);
        $state = $ledger->lock($id, $now);
        $short = null;
        foreach ($gave['items'] as $c => $n) {
            if (($state['items'][$c] ?? 0) < $n) {
                $short ??= ['id' => $id, 'c' => (string) $c];
            }
        }
        if ($short === null && $state['currants'] < $gave['currants']) {
            $short = ['id' => $id, 'currants' => true];
        }
        $row = [$op, $id, self::json($gave), '{"items":[],"currants":0}', gmdate('Y-m-d H:i:s', $now)];
        if ($short !== null) {
            $db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'void', ?, 0, ?, ?, NULL, ?)", $row);
            $ledger->log($id, 'refuse', ['spend' => $op, 'why' => $why, 'short' => $short], $now);
            // #691: past today's limit, not yet in the ledger (Ledger::waitingFor).
            $waiting = $ledger->waitingFor($id, $gave, 'spend', $now);
            return ['status' => 'refused', 'short' => $short] + ($waiting === null ? [] : ['waiting' => $waiting]);
        }
        $this->move($id, $state, $gave, -1, $now);
        $db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, ?, ?, ?, ?)", [$op, $id, self::json($gave), '{"items":[],"currants":0}', gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d H:i:s', $now)]);
        $ledger->log($id, 'spend', ['spend' => $op, 'why' => $why, 'gave' => ['items' => (object) $gave['items'], 'currants' => $gave['currants']]], $now);
        return ['status' => 'settled'];
    }

    /** @return array{status: string} */
    private function giveBack(string $op, int $id, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(Ledger::TRADES);
        $row = $db->row("SELECT status, a_id, b_id, a_gave, a_applied_at FROM {$t} WHERE trade_id = ? FOR UPDATE", [$op]);
        if ($row === null) {
            $db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, created_at) VALUES (?, 'void', ?, 0, '{}', '{}', ?)", [$op, $id, gmdate('Y-m-d H:i:s', $now)]);
            return ['status' => 'void'];
        }
        if ($row['status'] !== 'settled' || (int) $row['a_id'] !== $id || (int) $row['b_id'] !== 0) {
            return ['status' => (string) $row['status']];
        }
        if ($row['a_applied_at'] !== null) {
            return ['status' => 'settled'];
        }
        if ($db->row("SELECT status FROM {$t} WHERE trade_id = ? FOR UPDATE", [self::refundId($op)]) !== null) {
            return ['status' => 'void']; // refunded already (refundOnce): never twice
        }
        $ledger = Ledger::fromSeams($this->minn);
        $state = $ledger->lock($id, $now);
        $gave = LedgerMath::goods(json_decode((string) $row['a_gave'], true));
        $this->move($id, $state, $gave, 1, $now);
        $db->execute("UPDATE {$t} SET status = 'void' WHERE trade_id = ?", [$op]);
        $ledger->log($id, 'unspend', ['spend' => $op], $now);
        return ['status' => 'void'];
    }

    /** @return array{status: string, gave?: list<array>} */
    private function refundOnce(string $op, int $id, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(Ledger::TRADES);
        $row = $db->row("SELECT status, a_id, b_id, a_gave FROM {$t} WHERE trade_id = ? FOR UPDATE", [$op]);
        if ($row === null) {
            $db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, created_at) VALUES (?, 'void', ?, 0, '{}', '{}', ?)", [$op, $id, gmdate('Y-m-d H:i:s', $now)]);
            return ['status' => 'refused'];
        }
        if ($row['status'] !== 'settled' || (int) $row['a_id'] !== $id || (int) $row['b_id'] !== 0) {
            return ['status' => 'refused'];
        }
        $gave = LedgerMath::goods(json_decode((string) $row['a_gave'], true));
        $answer = ['status' => 'void', 'gave' => [json_decode(self::json($gave), true)]];
        $rid = self::refundId($op);
        if ($db->row("SELECT status FROM {$t} WHERE trade_id = ? FOR UPDATE", [$rid]) !== null) {
            return $answer;
        }
        $ledger = Ledger::fromSeams($this->minn);
        $state = $ledger->lock($id, $now);
        $this->move($id, $state, $gave, 1, $now);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $db->execute("INSERT INTO {$t} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, ?, ?, ?, ?)", [$rid, $id, '{"items":[],"currants":0}', self::json($gave), $stamp, $stamp]);
        $ledger->log($id, 'refund', ['spend' => $op, 'refund' => $rid, 'gave' => ['items' => (object) $gave['items'], 'currants' => $gave['currants']]], $now);
        return $answer;
    }

    /** The refund's trade id: the spend's and -r (party_spaces.go sendRefunded). */
    private static function refundId(string $op): string
    {
        return $op . '-r';
    }

    /** Takes the goods out of the ledger ($sign -1) or puts them back (1). */
    private function move(int $id, array $state, array $gave, int $sign, int $now): void
    {
        $db = $this->minn->db;
        $db->execute('UPDATE ' . $db->table(Ledger::TABLE) . ' SET currants = ?, updated_at = ? WHERE user_id = ?', [max(0, $state['currants'] + $sign * $gave['currants']), gmdate('Y-m-d H:i:s', $now), $id]);
        $items = $db->table(Ledger::ITEMS);
        foreach ($gave['items'] as $c => $n) {
            $count = ($state['items'][$c] ?? 0) + $sign * $n;
            if ($count <= 0) {
                $db->execute("DELETE FROM {$items} WHERE user_id = ? AND class_tsid = ?", [$id, (string) $c]);
            } else {
                $db->execute("INSERT INTO {$items} (user_id, class_tsid, count) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE count = VALUES(count)", [$id, (string) $c, $count]);
            }
        }
    }

    private static function json(array $gave): string
    {
        $items = [];
        foreach ($gave['items'] as $c => $n) {
            $items[] = ['c' => (string) $c, 'n' => $n];
        }
        return (string) json_encode(['items' => $items, 'currants' => $gave['currants']], JSON_UNESCAPED_SLASHES);
    }

    private function signed(Request $request, string $route): void
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', $route, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
    }

    /** party_spaces.go newSpend: party- and 16 hex; crowns_teleporter.go: gtele- and 16 hex; hall_goals.go: hreq- and 16 hex; events.go: event- and 16 hex. */
    private static function opId(mixed $op): bool
    {
        return is_string($op) && preg_match('/^(party|gtele|fdon|hreq|event)-[0-9a-f]{16}$/', $op) === 1;
    }

    /** A teleporter spend carries its own prefix, a donation its own, a party's its own, an event's its own. */
    private static function opFor(string $op, string $why): bool
    {
        return str_starts_with($op, match ($why) {
            'game_teleporter' => 'gtele-',
            'feat_donation' => 'fdon-',
            'hall_request' => 'hreq-',
            'event', 'event_atm' => 'event-',
            default => 'party-',
        });
    }

    /** Site-internal atomic spend for Host an Event (same ledger semantics as /ledger/spend). */
    public function spendDirect(string $op, int $id, string $why, int $currants): array
    {
        $gave = ['items' => [], 'currants' => $currants];
        if (!self::accepts($op, $why, $gave) || $id <= 0) {
            throw new RestError('groddle_ledger_invalid', 'Not a spend.', 400);
        }
        return Ledger::atomically($this->minn->db, fn () => $this->settle($op, $id, $why, $gave, time()));
    }

    /** Site-internal atomic idempotent refund (<op>-r) for Host an Event. */
    public function refundDirect(string $op, int $id): array
    {
        if (!self::opId($op) || $id <= 0) {
            throw new RestError('groddle_ledger_invalid', 'Not a spend.', 400);
        }
        return Ledger::atomically($this->minn->db, fn () => $this->refundOnce($op, $id, time()));
    }

    /** Whether a spend would be taken: its why and goods (for tests). */
    public static function accepts(string $op, string $why, array $gave): bool
    {
        return self::opId($op) && in_array($why, self::WHY, true) && self::opFor($op, $why) && self::fits($why, $gave);
    }

}
