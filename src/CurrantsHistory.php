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
 * What the site already wrote down about a character's currants, for the currants ledger (I774,
 * Austin 2026-12-24): the days before the game began to note every change itself (the game's
 * js/currants-ledger.js, kept in the save).
 *
 *   GET groddle/v1/currants/history   {"days": 14, "rows": [{"at": ms, "k": kind, "a": -1450, "c": class, "n": 1, "l": words}]}
 *
 * Settled moves (groddle_trades) and the quests, badges and levels paid (groddle_ledger_log). Vendors, quoins,
 * fares and other spending inside the game were never recorded, so they are not here. Reads only. Signed in
 * only: the character is the caller, never read from the request, and no other player is named.
 */
final readonly class CurrantsHistory
{
    public const ROUTE = '/groddle/v1/currants/history';
    public const DAYS = 14;
    public const MOST = 1000;

    /** A settled move's kind and words by its id's prefix (js/currants-ledger.js CURRANTS_KINDS): [kind, spent, earned]. */
    private const MOVES = [
        'auc' => ['auction', '', 'Sold'],
        'mail' => ['mail', 'Letters sent, with postage', 'Came in a letter'],
        'party' => ['game', 'More party time', 'Given back'],
        'gtele' => ['game', 'Crown Game Teleporter', 'Given back'],
        'event' => ['game', 'Hosted an event', 'Given back'],
        'crowns' => ['game', '', 'Won the Game of Crowns'],
        'mayhem' => ['game', '', 'Won Math Mayhem'],
        'quarter' => ['home', 'Home bought or moved', 'Home sold'],
        'deed' => ['home', 'Another home deed', ''],
        'job' => ['project', 'Given to projects', 'Project rewards'],
        'feat' => ['quest', '', 'Feat reward'],
        'hbk' => ['group', 'Put in the bank', 'Taken from the bank'],
        'furn' => ['shop', '', 'Furniture sold'],
        'sdb' => ['shop', '', ''],
        'sdbc' => ['shop', '', ''],
        'hsdb' => ['shop', '', ''],
        'hb' => ['shop', '', 'Group hall boxes'],
        'hbc' => ['shop', '', 'Group hall boxes'],
        'hbr' => ['shop', '', 'Group hall boxes'],
        'admin' => ['gift', '', 'From the Groddle Afternoon team'],
        'rename' => ['papers', 'New character name', ''],
    ];

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, self::ROUTE, policy: new Policy(Access::SignedIn))]
    public function get(Request $request): Response
    {
        $user = $this->minn->user();
        if ($user === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        return Response::json(['days' => self::DAYS, 'rows' => self::rows($this->minn->db, $user->id, time())])
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /** @return list<array{at: int, k: string, a: int, c: string, n: int, l: string}> newest first */
    public static function rows(Db $db, int $user, int $now): array
    {
        $from = gmdate('Y-m-d H:i:s', $now - self::DAYS * 86400);
        $trades = $db->table(Ledger::TRADES);
        $most = self::MOST;
        $moves = $db->rows("SELECT trade_id, a_id, b_id, a_gave, b_gave, created_at FROM {$trades} WHERE (a_id = ? OR b_id = ?) AND status = 'settled' AND created_at >= ? ORDER BY created_at DESC LIMIT {$most}", [$user, $user, $from]);
        $sold = self::auctioned($db, array_column($moves, 'trade_id'));
        $out = [];
        foreach ($moves as $r) {
            array_push($out, ...self::move($r, $user, $sold));
        }
        $log = $db->table(Ledger::LOG);
        foreach ($db->rows("SELECT at, detail FROM {$log} WHERE user_id = ? AND kind = 'credit' AND at >= ? AND detail LIKE '%\"goods\"%' ORDER BY id DESC LIMIT {$most}", [$user, $from]) as $r) {
            array_push($out, ...self::paid($r));
        }
        usort($out, static fn (array $x, array $y): int => $y['at'] <=> $x['at']);
        return array_slice($out, 0, $most);
    }

    /** One settled move as this character's rows: what it spent, and what it got. */
    public static function move(array $r, int $user, array $sold = []): array
    {
        $mine = (int) $r['a_id'] === $user;
        $gave = LedgerMath::goods(json_decode((string) $r[$mine ? 'a_gave' : 'b_gave'], true));
        $got = LedgerMath::goods(json_decode((string) $r[$mine ? 'b_gave' : 'a_gave'], true));
        $id = (string) $r['trade_id'];
        [$kind, $spent, $earned] = self::MOVES[explode('-', $id, 2)[0]] ?? ((int) $r['b_id'] > 0 ? ['trade', 'Trade', 'Trade'] : ['other', '', '']);
        $at = self::ms((string) $r['created_at']);
        $out = [];
        foreach ([[-$gave['currants'], $spent, $got['items']], [$got['currants'], $earned, $gave['items']]] as [$a, $words, $items]) {
            if ($a === 0) {
                continue;
            }
            [$c, $n] = [(string) (array_key_first($items) ?? ''), (int) (reset($items) ?: 0)];
            if ($kind === 'auction') {
                [$c, $n] = $sold[substr($id, 4, 16)] ?? ['', 0];
                $words = str_ends_with($id, '-l') ? 'Listing fees' : '';
            }
            // One thing for the currants names itself; a trade, or words of its own, keeps its words.
            $named = $c !== '' && $words === '' && ($kind === 'auction' || count($items) === 1);
            $out[] = ['at' => $at, 'k' => $kind, 'a' => $a, 'c' => $named ? $c : '', 'n' => $named ? $n : 0, 'l' => $named ? '' : $words];
        }
        return $out;
    }

    /** One save's exact credits (LedgerMath::credits): its quests, badges and levels. */
    public static function paid(array $r): array
    {
        $d = json_decode((string) $r['detail'], true);
        if (!is_array($d)) {
            return [];
        }
        $sum = static fn (mixed $map): int => is_array($map) ? (int) array_sum(array_map(static fn (mixed $v): int => is_numeric($v) ? max(0, (int) $v) : 0, $map)) : 0;
        $level = is_array($d['level'] ?? null) ? $d['level'] : [];
        $at = self::ms((string) $r['at']);
        $out = [];
        foreach ([['Quest rewards', $sum($d['quests'] ?? null)], ['Badge rewards', $sum($d['badges'] ?? null)], ['Level rewards', (int) ($level[2] ?? 0) + $sum($d['waited'] ?? null)]] as [$words, $a]) {
            if ($a > 0) {
                $out[] = ['at' => $at, 'k' => 'quest', 'a' => $a, 'c' => '', 'n' => 0, 'l' => $words];
            }
        }
        return $out;
    }

    /** What each auction among these moves was for: auction id => [class, count]. */
    private static function auctioned(Db $db, array $ids): array
    {
        $want = [];
        foreach ($ids as $id) {
            if (preg_match('/^auc-([0-9a-f]{16})-[bp]$/', (string) $id, $m) === 1) {
                $want[$m[1]] = true;
            }
        }
        if ($want === []) {
            return [];
        }
        $want = array_map('strval', array_keys($want));
        $out = [];
        foreach ($db->rows('SELECT id, class_tsid, count FROM ' . $db->table(LedgerAuction::TABLE) . ' WHERE id IN (' . implode(',', array_fill(0, count($want), '?')) . ')', $want) as $a) {
            $out[(string) $a['id']] = [(string) $a['class_tsid'], (int) $a['count']];
        }
        return $out;
    }

    private static function ms(string $utc): int
    {
        return (int) strtotime($utc . ' UTC') * 1000;
    }
}
