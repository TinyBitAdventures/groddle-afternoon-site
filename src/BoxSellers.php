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
 * Find Sellers (systems audit 2026-11-29, C-client-ui.md and E-records.md
 * M3): who sells an item from the Storage Display Boxes in their house, how
 * many, at what price, and whose home street to go to. Glitch's item card
 * had a "Find Sellers" tab (glitch-client port/GetInfoDialog.as 340-356,
 * 811-820) that asked the web API economy.bestSDBs?class_tsid= (api/
 * APICall.as 653-655) and listed each box as ItemSaleUI.as 67-121 draws it:
 * "<qty> available for <price> each", "at <owner>'s Tower" and a Visit Home
 * Street button (NetOutgoingHousesVisitVO, the owner's home street). The
 * answer fed SDBItemInfo.as (sdb_tsid, qty, price_per_unit, owner_label,
 * owner_tsid, location_type, location_tsid, external_street_tsid,
 * item_class_tsid), sorted by price_per_unit; the game server kept it fresh
 * from each box (GSJS items/include/furniture.js triggerUpdateCallback
 * 415-440: qty and price only while the box isSelling, bag_furniture_sdb.js
 * 1072-1074: something in it, is_selling and a sale_price).
 *
 *   GET groddle/v1/homes/sellers?class=<class_tsid>&page=<n>
 *       200 {"class","page","per","total","more","sellers":[{"owner":{"id","name"},"you","uid","floor","qty","price","street"}]}
 *
 * Only boxes on a floor of the owner's Tower (Austin 2026-11-29, matching
 * Glitch: the sellers tab listed "availability in towers", blog 2012-11-01,
 * and the Tower was public, locations/tower.js is_public; the house is
 * private, knocks and keys, inc_houses.js). A box inside the house still
 * sells to whoever the owner lets in, but is not listed here.
 *
 * Read only from what the site keeps (LedgerBoxes): a Tower box that is set
 * to sell (groddle_home_boxes selling and a price, uid at or past
 * LedgerBoxes::TOWER_UID_BASE) and has the item in it now
 * (LedgerBoxes::stockOf: the owner's stored save, less the purchases their
 * save has not applied, never more than their ledger holds, less the owner's
 * Keep back, #1528), the price the
 * site keeps, the owner's character name, the floor, and the Tower floor's
 * street (TOWER_<owner>_<floor>, which the game reaches through the owner's
 * home street, as houses_visit did). No other part of anyone's house, save
 * or account goes out.
 *
 * Left out, as a visit would refuse them (Neighbours::visit): an owner who
 * blocks the caller, an owner with no home or in the tutorial. Also left
 * out: a retired character (Logins: it has no page and is never online to
 * let anyone in) and a suspended account (AdminConsole::bannedSql).
 *
 * Ours: the blog (2012-11-01, "The Abstrixian Releases") says the tab
 * showed "a randomly-selected five of the eight lowest prices available at
 * the time you search". Here every seller is listed, cheapest first, PER a
 * page (the caller's own boxes included, marked "you", as Glitch did not
 * leave them out).
 */
final readonly class BoxSellers
{
    public const ROUTE = '/groddle/v1/homes/sellers';

    /** Sellers a page (ours). */
    public const PER = 10;

    /** Selling boxes weighed at most for one class, cheapest first: a query bound, far past any item in play. */
    public const CANDIDATES = 300;

    public const PAGE_MAX = 30;

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, self::ROUTE, policy: new Policy(Access::SignedIn))]
    public function route(Request $request): Response
    {
        $class = (string) ($request->query('class') ?? '');
        if (!preg_match('/^[a-z0-9_]{1,64}$/', $class)) {
            throw new RestError('groddle_sellers_class', 'Which item?', 400);
        }
        $page = (int) ($request->query('page') ?? 1);
        return Response::json(self::find($this->minn->db, $this->minn->reader->userId, $class, $page));
    }

    /**
     * One page of the boxes selling $class, cheapest first, as $me may see them.
     *
     * @return array{class: string, page: int, per: int, total: int, more: bool, sellers: list<array<string, mixed>>}
     */
    public static function find(Db $db, int $me, string $class, int $page = 1, int $per = self::PER): array
    {
        $page = max(1, min(self::PAGE_MAX, $page));
        // A class that may not trade is no box's to sell (LedgerBoxes::buy refuses it; G1353): no sellers.
        if (!Economy::shared()->tradeable($class)) {
            return ['class' => $class, 'page' => $page, 'per' => $per, 'total' => 0, 'more' => false, 'sellers' => []];
        }
        $boxes = $db->table(LedgerBoxes::TABLE);
        $players = $db->table(Characters::TABLE);
        $logins = $db->table(Logins::TABLE);
        $ignores = $db->table(Buddies::IGNORES);
        $banned = AdminConsole::bannedSql($db, 'b.owner_id');
        $rows = $db->rows("SELECT b.owner_id, b.uid, b.price, b.keep_back, c.name FROM {$boxes} b
            JOIN {$players} c ON c.user_id = b.owner_id
            LEFT JOIN {$logins} l ON l.user_id = b.owner_id
            WHERE b.class_tsid = ? AND b.selling = 1 AND b.price > 0 AND b.uid >= ? AND c.name <> '' AND l.retired_at IS NULL
            AND NOT EXISTS (SELECT 1 FROM {$ignores} i WHERE i.user_id = b.owner_id AND i.ignored_id = ?)
            AND NOT {$banned}
            ORDER BY b.price ASC, b.updated_at ASC, b.owner_id ASC, b.uid ASC LIMIT " . self::CANDIDATES, [$class, LedgerBoxes::TOWER_UID_BASE, $me]);
        $states = [];
        $out = [];
        foreach ($rows as $r) {
            $owner = (int) $r['owner_id'];
            if (!array_key_exists($owner, $states)) {
                $state = Neighbours::state($db, $owner);
                // houses_visit would refuse these (Neighbours::visit): no house, or still in the tutorial.
                $states[$owner] = Neighbours::hasHome($state) && ($owner === $me || !Neighbours::inTutorial($state)) ? $state : false;
            }
            if ($states[$owner] === false) {
                continue;
            }
            $uid = (int) $r['uid'];
            // A floor the Tower has now (the game's home-tower slice: built, floors).
            $tower = $states[$owner]->systems->features->{'home-tower'} ?? null;
            $at = LedgerBoxes::place($uid);
            if (($tower->built ?? false) !== true || $at['tower'] === null || $at['tower'] >= (int) ($tower->floors ?? 0)) {
                continue;
            }
            // #1528: what is for sale, the owner's Keep back left out (all of it kept: not a seller).
            $qty = LedgerBoxes::stockOf($db, $owner, $states[$owner], $uid, $class, (int) $r['keep_back']);
            if ($qty <= 0) {
                continue;
            }
            $floor = (int) $at['tower'];
            $out[] = [
                'owner' => ['id' => $owner, 'name' => (string) $r['name']],
                'you' => $owner === $me,
                'uid' => $uid,
                'floor' => $floor,
                'qty' => $qty,
                'price' => (int) $r['price'],
                'street' => 'TOWER_' . $owner . '_' . $floor,
            ];
        }
        $total = count($out);
        return [
            'class' => $class,
            'page' => $page,
            'per' => $per,
            'total' => $total,
            'more' => $total > $page * $per,
            'sellers' => array_slice($out, ($page - 1) * $per, $per),
        ];
    }
}
