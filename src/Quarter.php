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
 * The Quarter's house lots (register G1186, Austin 2026-11-23): a shared block street whose lots
 * players claim, each lot showing its owner's house and leading to their home street (the game's
 * js/quarter.js and features/quarter-feature.js). In Glitch a quarter's houses were bought through
 * the familiar (GameServerJS locations/inc_pols.js pols_canBuy 15-63: not one with an owner,
 * "owned"; not a second, "has_other"; players/inc_houses.js houses_familiar_no_owner 318-361).
 * A lot costs currants as Glitch's did (Austin 2026-11-30, research/plans/housing-prices-2026-11-30.md:
 * "Glitch's own prices"): pols_canBuy 38-43 (no_money) and pols_buyHouse 65-95 (stats_try_remove_currants,
 * "Not enough currants!"), the price being the block's in the game's street JSON (`quarter.price`,
 * inc_data_pols_prod.js: a Groddle quarter lot 4,000, Apartment 1 1,500), read here, never taken from
 * the request. Selling it back pays 80% of what was paid (pols_sellHouse 126-158, factor 0.8). One per
 * player, and giving it up puts it back on sale. Lots claimed while they were free keep paid 0, so
 * giving one up brings nothing back (the ruling: current holders keep their lots free).
 *
 * The realtime server (groddle-afternoon-server quarter.go) decides who asked first and tells the
 * block; this keeps the claims (table groddle_quarter_lots: its primary key is the street and the
 * lot, so a lot has one owner, and user_id is unique, so a player has one lot across every block of
 * every quarter, however claims race; lot numbers are "<x><y>##", so no two blocks of one quarter
 * share one, but two quarters do: Marylpole Mount Quarter and Mien Evoke Quarter both have an 1105,
 * told apart by the street):
 *
 *   POST groddle/v1/ledger/quarter/lots     (the realtime server, signed: ServiceCall) {}
 *        200 {"lots":[Row]}: every claimed lot, for a server that has just started
 *   POST groddle/v1/ledger/quarter/claim    (signed) {"op":"quarter-<16 hex>","id":7,"street":"GQR…","lot":1105}
 *        200 {"status":"settled","lot":1105,"currants":4000,"lots":[Row]}
 *        | 409 {"status":"refused","why":"lot|taken|have|currants|no_home|newxp","text":"…","lots":[Row]}
 *   POST groddle/v1/ledger/quarter/release  (signed) {"op":"quarter-…","id":7}
 *        200 {"status":"settled","street":"GQR…","lot":1105,"currants":3200,"lots":[Row]} | 409 {"status":"refused","why":"none","lots":[Row]}
 *
 *   Row: {"street","lot","owner":7,"name":"Ada"}. `currants`: what this op took out of the
 *   character's ledger (a claim: the price) or put back (a release: floor(paid * 0.8)), recorded once
 *   per op as a settled trade with nobody (LedgerProject::settle: groddle_trades, b_id 0, in the same
 *   transaction as the lot's row), so the game applies it once through its trade slice
 *   (ledgerReceipt) and a save that never did gets it at its next load (Ledger::catchUp). Every op
 *   is kept (groddle_quarter_ops), so asking again with the same op answers as the first time
 *   (the server asks twice after a lost answer); a claim of the lot you already hold under another
 *   op answers settled with currants 0.
 *
 *   GET  groddle/v1/quarter/{street}        (signed in) the block's claimed lots with each owner's
 *        house as they keep it on their home street (G796, Neighbours::homeHouse) and its style,
 *        the look and name sign its owner chose (#807), and the lot the caller holds on any block
 *        (null for none) with what they paid for it, so the game can say "one lot each" before it
 *        asks and what selling it back brings:
 *        {"street","lots":[{"lot","owner":{"id","name"},"house","style","look","showName","name"}],"mine":{"street","lot","paid"}|null}
 *
 *   POST groddle/v1/quarter/look            (signed in) #807 (Austin 2026-11-29: "Default to show the
 *        owner's house, with the ability for folks to make it look generic. Also should give ability
 *        to list the player's name, name a sign or something."): the caller's own lot's look ("own",
 *        the default: their home-street house; "plain": the lot's own house, as Glitch's), whether
 *        their name shows on its sign (shown by default) and its short name ('' for none), any of
 *        the three: {"look"?,"showName"?,"name"?}
 *        200 {"status":"saved","street","lot","look","showName","name"} | 422 groddle_invalid (a name
 *        the word filter or the rules refuse, as a character's: fields.name) | 409 groddle_quarter_none
 *        (no lot) | 403 groddle_suspended. Kept in the lot's row (look, show_name, lot_name), so giving
 *        the lot up clears them. The game's js/quarter-lot-look.js checks the same rules first, and
 *        tells the block with an emote word so the other players there read the block again.
 *
 * A block's lots are the game's own street JSON (assets/streets/<tsid>.json `quarter.lots`): every
 * block (1100, 1200, ...) of every quarter is one street there, and nothing here names one, so a
 * new block or quarter needs no change on the site. HomeStreet sends the owner's lot (held) for the home street's quarter arm.
 */
final readonly class Quarter
{
    public const TABLE = 'groddle_quarter_lots';
    /** Every settled claim and release by its op, so asking again answers the same (minn.json). */
    public const OPS = 'groddle_quarter_ops';

    /** pols_sellHouse 126-158: selling a house back paid Math.floor(cost * 0.8) (4/5, exactly). */
    public const SELL_BACK_NUM = 4;
    public const SELL_BACK_DEN = 5;
    /** The most a lot may cost (inc_data_pols_prod.js's dearest house is 50,000). */
    public const PRICE_MAX = 50000;

    public const LOTS = '/groddle/v1/ledger/quarter/lots';
    public const CLAIM = '/groddle/v1/ledger/quarter/claim';
    public const RELEASE = '/groddle/v1/ledger/quarter/release';

    /** Rows one answer carries at most (two blocks of ten today). */
    public const ROWS_MAX = 2000;

    public const TEXT_TAKEN = 'Someone else has just claimed that lot.'; // ours
    public const TEXT_HAVE = "This location is for sale. You already own a location, which you'll need to sell before you can buy a new one."; // inc_houses.js:344
    public const TEXT_CURRANTS = 'Not enough currants!'; // inc_pols.js:83 (pols_buyHouse)
    public const TEXT_LOT = 'There is no lot like that here.'; // ours
    public const TEXT_NONE = "You don't have a lot in the Quarter."; // ours

    /** #807: the longest lot name (the game's quarter-lot-look.js LOT_NAME_MAX). */
    public const LOT_NAME_MAX = 24;
    /** #807: a lot name's letters (the game's NAME_CHARS): letters, numbers, spaces and simple punctuation. */
    public const LOT_NAME = "/^[\\p{L}\\p{N}][\\p{L}\\p{N} '.,!&?-]*$/u";
    public const TEXT_LOT_NAME = 'Lot names are up to 24 letters, numbers, spaces and simple punctuation, starting with a letter or number.'; // ours
    public const TEXT_LOOK = 'Not a lot look.'; // ours

    public function __construct(private Seams $minn)
    {
    }

    // —— The realtime server ——

    #[Route(Method::Post, self::LOTS, policy: new Policy(Access::Public))]
    public function lotsRoute(Request $request): Response
    {
        $this->signed($request, self::LOTS);
        return Response::json(['lots' => $this->table()]);
    }

    #[Route(Method::Post, self::CLAIM, policy: new Policy(Access::Public))]
    public function claimRoute(Request $request): Response
    {
        $this->signed($request, self::CLAIM);
        $call = self::call(json_decode($request->body, true), true);
        if ($call === null) {
            throw new RestError('groddle_ledger_invalid', 'Not a claim.', 400);
        }
        $street = $this->blockStreet($call['street']);
        $all = self::lotsOf($street);
        // The price is the game's street JSON's, never a number in the request.
        $price = self::priceOf($street, $call['lot']);
        $state = Neighbours::state($this->minn->db, $call['id']);
        $out = Ledger::atomically($this->minn->db, fn () => $this->claim($call, $all, $price, Neighbours::hasHome($state), Neighbours::inTutorial($state), time()));
        $out['lots'] = $this->table();
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    #[Route(Method::Post, self::RELEASE, policy: new Policy(Access::Public))]
    public function releaseRoute(Request $request): Response
    {
        $this->signed($request, self::RELEASE);
        $call = self::call(json_decode($request->body, true), false);
        if ($call === null) {
            throw new RestError('groddle_ledger_invalid', 'Not a release.', 400);
        }
        $out = Ledger::atomically($this->minn->db, fn () => $this->release($call['op'], $call['id'], time()));
        $out['lots'] = $this->table();
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    // —— The game ——

    /** #807: the caller's lot's look and name sign. */
    #[Route(Method::Post, '/groddle/v1/quarter/look', policy: new Policy(Access::SignedIn))]
    public function look(Request $request): Response
    {
        $me = (int) $this->minn->reader->userId;
        Logins::guard($request, $me); // 409 character_changed from a page of another character
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $read = self::lookChange(json_decode($request->body, true));
        if ($read['change'] === null) {
            throw new RestError('groddle_invalid', $read['why'], 422, ['fields' => ['name' => $read['why']]]);
        }
        $t = $db->table(self::TABLE);
        $row = $db->row("SELECT street, lot, look, show_name, lot_name FROM {$t} WHERE user_id = ?", [$me]);
        if ($row === null) {
            throw new RestError('groddle_quarter_none', self::TEXT_NONE, 409);
        }
        $next = $read['change'] + ['look' => (string) $row['look'], 'show_name' => (int) $row['show_name'], 'lot_name' => (string) $row['lot_name']];
        $db->execute("UPDATE {$t} SET look = ?, show_name = ?, lot_name = ? WHERE user_id = ?", [$next['look'], $next['show_name'], $next['lot_name'], $me]);
        return Response::json([
            'status' => 'saved',
            'street' => (string) $row['street'],
            'lot' => (int) $row['lot'],
        ] + self::lookOut($next['look'], (bool) $next['show_name'], $next['lot_name']))->withHeader('Cache-Control', 'private, no-store');
    }

    /** A block's claimed lots with each owner's house, for drawing the fronts. */
    #[Route(Method::Get, '/groddle/v1/quarter/{street:[GL][A-Z0-9]{12,14}}', policy: new Policy(Access::SignedIn))]
    public function block(Request $request, string $street): Response
    {
        $street = 'G' . substr($street, 1);
        if ($this->blockLots($street) === []) {
            throw new RestError('groddle_quarter_street', 'That street is not in a Quarter.', 404);
        }
        $db = $this->minn->db;
        $rows = $db->rows('SELECT lot, user_id, look, show_name, lot_name FROM ' . $db->table(self::TABLE) . ' WHERE street = ? ORDER BY lot', [$street]);
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['user_id'], $rows));
        $lots = [];
        foreach ($rows as $r) {
            $id = (int) $r['user_id'];
            if (!isset($names[$id])) {
                continue;
            }
            $state = Neighbours::state($db, $id);
            $lots[] = self::front((int) $r['lot'], $id, $names[$id], Neighbours::homeHouse($state), Neighbours::homeStyle($state), (string) ($r['look'] ?? ''), (int) ($r['show_name'] ?? 1) !== 0, (string) ($r['lot_name'] ?? ''));
        }
        return Response::json(['street' => $street, 'lots' => $lots, 'mine' => self::heldRow($db, (int) $this->minn->reader->userId)]);
    }

    /**
     * The lot a player holds on any block, or null (the home street's quarter arm, HomeStreet; and
     * the game's "one lot each" before it asks, block).
     *
     * @return array{street: string, lot: int}|null
     */
    public static function held(Db $db, int $id): ?array
    {
        $row = self::heldRow($db, $id);
        return $row === null ? null : ['street' => $row['street'], 'lot' => $row['lot']];
    }

    /**
     * The lot a player holds with what they paid for it, or null: only ever told to that player
     * (block's `mine`, for the game's sell verb), never to a visitor (held).
     *
     * @return array{street: string, lot: int, paid: int}|null
     */
    public static function heldRow(Db $db, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = $db->row('SELECT street, lot, paid FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ?', [$id]);
        return $row === null ? null : ['street' => (string) $row['street'], 'lot' => (int) $row['lot'], 'paid' => (int) $row['paid']];
    }

    // —— Rules (pure: tests run them through php -r) ——

    /**
     * A claim or a release as the realtime server sends it, checked: null when it is not one.
     *
     * @return array{op: string, id: int, street: string, lot: int}|null
     */
    public static function call(mixed $body, bool $claim): ?array
    {
        if (!is_array($body)) {
            return null;
        }
        $op = $body['op'] ?? null;
        $id = $body['id'] ?? null;
        if (!is_string($op) || preg_match('/^quarter-[0-9a-f]{16}$/', $op) !== 1 || !is_int($id) || $id <= 0) {
            return null;
        }
        if (!$claim) {
            return ['op' => $op, 'id' => $id, 'street' => '', 'lot' => 0];
        }
        $street = $body['street'] ?? null;
        $lot = $body['lot'] ?? null;
        if (!is_string($street) || preg_match('/^G[A-Z0-9]{12,14}$/', $street) !== 1 || !is_int($lot) || $lot < 100 || $lot > 9999) {
            return null;
        }
        return ['op' => $op, 'id' => $id, 'street' => $street, 'lot' => $lot];
    }

    /**
     * pols_canBuy for one lot: null when $me may claim $lot, else why ('lot' not on the block,
     * 'taken' owned by another, 'have' a lot already, 'currants' fewer than its $price (no_money,
     * inc_pols.js 38-43), 'newxp' in the tutorial, 'no_home' no home street for the front to lead
     * to). $owner is who holds $lot (0: nobody); $mine the lot $me holds anywhere (0: none);
     * $currants what $me's ledger holds. The game (js/quarter.js judgeClaim) checks the same, and the
     * server all but the currants (it keeps no purses).
     *
     * @param list<int> $all the block's lots
     */
    public static function judgeClaim(array $all, int $lot, int $owner, int $me, int $mine, bool $hasHome, bool $tutorial, int $currants = PHP_INT_MAX, int $price = 0): ?string
    {
        if (!in_array($lot, $all, true)) {
            return 'lot';
        }
        if ($owner !== 0 && $owner !== $me) {
            return 'taken';
        }
        if ($owner === $me) {
            return null;
        }
        if ($mine !== 0) {
            return 'have';
        }
        if ($currants < $price) {
            return 'currants';
        }
        if ($tutorial) {
            return 'newxp';
        }
        if (!$hasHome) {
            return 'no_home';
        }
        return null;
    }

    public static function text(string $why): string
    {
        return match ($why) {
            'taken' => self::TEXT_TAKEN,
            'have' => self::TEXT_HAVE,
            'currants' => self::TEXT_CURRANTS,
            'none' => self::TEXT_NONE,
            'newxp' => Neighbours::TEXT_NEWXP_US,
            'no_home' => Neighbours::TEXT_NO_HOME,
            default => self::TEXT_LOT,
        };
    }

    /**
     * A block's lot numbers from its street JSON (`quarter.lots[].lot`), or none.
     *
     * @return list<int>
     */
    public static function lotsOf(mixed $street): array
    {
        $rows = is_array($street) && is_array($street['quarter']['lots'] ?? null) ? $street['quarter']['lots'] : [];
        $out = [];
        foreach ($rows as $row) {
            $lot = is_array($row) ? ($row['lot'] ?? null) : null;
            if (is_int($lot) && $lot >= 100 && $lot <= 9999 && !in_array($lot, $out, true)) {
                $out[] = $lot;
            }
        }
        return $out;
    }

    /**
     * What a lot costs, from its block's street JSON: the lot's own `price` where it has one, else the
     * block's (`quarter.price`, inc_data_pols_prod.js's template, cited by `quarter.pol`); 0 when the
     * street names none.
     */
    public static function priceOf(mixed $street, int $lot): int
    {
        $q = is_array($street) && is_array($street['quarter'] ?? null) ? $street['quarter'] : [];
        $price = $q['price'] ?? 0;
        foreach (is_array($q['lots'] ?? null) ? $q['lots'] : [] as $row) {
            if (is_array($row) && ($row['lot'] ?? null) === $lot && array_key_exists('price', $row)) {
                $price = $row['price'];
            }
        }
        return is_int($price) && $price >= 0 && $price <= self::PRICE_MAX ? $price : 0;
    }

    /** pols_sellHouse: what selling a lot bought for $paid brings back, floor($paid * 0.8). */
    public static function sellBack(int $paid): int
    {
        return $paid > 0 ? intdiv($paid * self::SELL_BACK_NUM, self::SELL_BACK_DEN) : 0;
    }

    /** One front as the game draws it (#807: with its owner's look and sign). @return array<string, mixed> */
    public static function front(int $lot, int $id, string $name, ?array $house, string $style, string $look = '', bool $showName = true, string $lotName = ''): array
    {
        return ['lot' => $lot, 'owner' => ['id' => $id, 'name' => $name], 'house' => $house, 'style' => $style] + self::lookOut($look, $showName, $lotName);
    }

    /** #807: a lot's look as the game reads it ('' stored is the default, "own"). @return array{look: string, showName: bool, name: string} */
    public static function lookOut(string $look, bool $showName, string $lotName): array
    {
        return ['look' => $look === 'plain' ? 'plain' : 'own', 'showName' => $showName, 'name' => $lotName];
    }

    /** #807: a name as typed, its runs of spaces one space. */
    public static function cleanLotName(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    }

    /** #807: why a lot can't have this name ('' clears it), or null: the game's lotNameProblem, a character name's word filter. */
    public static function lotNameProblem(string $name): ?string
    {
        $name = self::cleanLotName($name);
        if ($name === '') {
            return null;
        }
        if (mb_strlen($name) > self::LOT_NAME_MAX || preg_match(self::LOT_NAME, $name) !== 1) {
            return self::TEXT_LOT_NAME;
        }
        return WordFilter::has($name) ? WordFilter::NAME_REFUSED : null;
    }

    /**
     * #807: a look change as the game sends it ({"look"?: "own"|"plain", "showName"?: bool, "name"?: string}),
     * checked: the columns it sets (look '' for own) and null, or null and why.
     *
     * @return array{change: array<string, string|int>|null, why: string|null}
     */
    public static function lookChange(mixed $body): array
    {
        $bad = ['change' => null, 'why' => self::TEXT_LOOK];
        if (!is_array($body)) {
            return $bad;
        }
        $change = [];
        if (array_key_exists('look', $body)) {
            if ($body['look'] !== 'own' && $body['look'] !== 'plain') {
                return $bad;
            }
            $change['look'] = $body['look'] === 'plain' ? 'plain' : '';
        }
        if (array_key_exists('showName', $body)) {
            if (!is_bool($body['showName'])) {
                return $bad;
            }
            $change['show_name'] = $body['showName'] ? 1 : 0;
        }
        if (array_key_exists('name', $body)) {
            if (!is_string($body['name'])) {
                return $bad;
            }
            $why = self::lotNameProblem($body['name']);
            if ($why !== null) {
                return ['change' => null, 'why' => $why];
            }
            $change['lot_name'] = self::cleanLotName($body['name']);
        }
        return $change === [] ? $bad : ['change' => $change, 'why' => null];
    }

    // —— Storage ——

    /**
     * The claim, in one transaction: an op asked before answers as it did; else pols_canBuy against
     * the locked rows and the locked ledger, then the lot's row (its keys hold one owner a lot and one
     * lot a player however claims race) and the price out of the ledger (LedgerProject::settle, as
     * LedgerHall::claim pays). A refusal writes nothing.
     *
     * @return array{status: string, why?: string, text?: string, lot?: int, currants?: int}
     */
    private function claim(array $call, array $all, int $price, bool $hasHome, bool $tutorial, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $asked = $this->asked($call['op'], $call['id'], 'claim');
        if ($asked !== null) {
            return ['status' => 'settled', 'lot' => $asked['lot'], 'currants' => $asked['currants']];
        }
        $mine = $db->row("SELECT street, lot FROM {$t} WHERE user_id = ? FOR UPDATE", [$call['id']]);
        $held = $db->row("SELECT user_id FROM {$t} WHERE street = ? AND lot = ? FOR UPDATE", [$call['street'], $call['lot']]);
        $owner = $held === null ? 0 : (int) $held['user_id'];
        // The lot the caller holds elsewhere (this one counts as $owner).
        $other = $mine !== null && !((string) $mine['street'] === $call['street'] && (int) $mine['lot'] === $call['lot']) ? (int) $mine['lot'] : 0;
        $why = self::judgeClaim($all, $call['lot'], $owner, $call['id'], $other, $hasHome, $tutorial);
        if ($why === null && $owner !== $call['id'] && $price > 0) {
            // pols_canBuy no_money, against the ledger locked for the rest of the transaction.
            $purse = Ledger::fromSeams($this->minn)->lock($call['id'], $now)['currants'];
            $why = self::judgeClaim($all, $call['lot'], $owner, $call['id'], $other, $hasHome, $tutorial, $purse, $price);
        }
        if ($why !== null) {
            return ['status' => 'refused', 'why' => $why, 'text' => self::text($why)];
        }
        if ($owner === $call['id']) {
            $this->record($call['op'], $call['id'], 'claim', $call['street'], $call['lot'], 0, $now);
            return ['status' => 'settled', 'lot' => $call['lot'], 'currants' => 0];
        }
        // The keys hold the rules if two claims race past the reads above: one lot, one owner.
        $made = $db->execute("INSERT IGNORE INTO {$t} (street, lot, user_id, claimed_at, paid) VALUES (?, ?, ?, ?, ?)", [$call['street'], $call['lot'], $call['id'], gmdate('Y-m-d H:i:s', $now), $price]);
        if ($made === 0) {
            return ['status' => 'refused', 'why' => 'taken', 'text' => self::TEXT_TAKEN];
        }
        if ($price > 0) {
            $paid = (new LedgerProject($this->minn))->settle($call['op'], $call['id'], ['items' => [], 'currants' => $price], ['items' => [], 'currants' => 0], $now);
            if ($paid['status'] !== 'settled') {
                // Checked above under the same lock; never leave a lot nobody paid for.
                $db->execute("DELETE FROM {$t} WHERE user_id = ? AND street = ? AND lot = ?", [$call['id'], $call['street'], $call['lot']]);
                return ['status' => 'refused', 'why' => 'currants', 'text' => self::TEXT_CURRANTS];
            }
        }
        $this->record($call['op'], $call['id'], 'claim', $call['street'], $call['lot'], $price, $now);
        return ['status' => 'settled', 'lot' => $call['lot'], 'currants' => $price];
    }

    /**
     * The release, in one transaction: an op asked before answers as it did; else the row goes and
     * floor(paid * 0.8) comes back into the ledger (pols_sellHouse), nothing for a lot claimed free.
     *
     * @return array{status: string, why?: string, text?: string, street?: string, lot?: int, currants?: int}
     */
    private function release(string $op, int $id, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $asked = $this->asked($op, $id, 'release');
        if ($asked !== null) {
            return ['status' => 'settled', 'street' => $asked['street'], 'lot' => $asked['lot'], 'currants' => $asked['currants']];
        }
        $mine = $db->row("SELECT street, lot, paid FROM {$t} WHERE user_id = ? FOR UPDATE", [$id]);
        if ($mine === null) {
            return ['status' => 'refused', 'why' => 'none', 'text' => self::TEXT_NONE];
        }
        $back = self::sellBack((int) $mine['paid']);
        $db->execute("DELETE FROM {$t} WHERE user_id = ?", [$id]);
        if ($back > 0) {
            $paid = (new LedgerProject($this->minn))->settle($op, $id, ['items' => [], 'currants' => 0], ['items' => [], 'currants' => $back], $now);
            if ($paid['status'] !== 'settled') {
                throw new \RuntimeException("quarter: release {$op} found its trade {$paid['status']}");
            }
        }
        $this->record($op, $id, 'release', (string) $mine['street'], (int) $mine['lot'], $back, $now);
        return ['status' => 'settled', 'street' => (string) $mine['street'], 'lot' => (int) $mine['lot'], 'currants' => $back];
    }

    /** A settled op of this player and kind, locked, or null (an op of someone else or the other kind is never answered). @return array{street: string, lot: int, currants: int}|null */
    private function asked(string $op, int $id, string $kind): ?array
    {
        $row = $this->minn->db->row('SELECT user_id, kind, street, lot, currants FROM ' . $this->minn->db->table(self::OPS) . ' WHERE op = ? FOR UPDATE', [$op]);
        if ($row === null || (int) $row['user_id'] !== $id || (string) $row['kind'] !== $kind) {
            return null;
        }
        return ['street' => (string) $row['street'], 'lot' => (int) $row['lot'], 'currants' => (int) $row['currants']];
    }

    private function record(string $op, int $id, string $kind, string $street, int $lot, int $currants, int $now): void
    {
        $this->minn->db->execute('INSERT INTO ' . $this->minn->db->table(self::OPS) . ' (op, user_id, kind, street, lot, currants, at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$op, $id, $kind, $street, $lot, $currants, gmdate('Y-m-d H:i:s', $now)]);
    }

    /** Every claimed lot with its owner's name. @return list<array{street: string, lot: int, owner: int, name: string}> */
    private function table(): array
    {
        $db = $this->minn->db;
        $rows = $db->rows('SELECT street, lot, user_id FROM ' . $db->table(self::TABLE) . ' ORDER BY street, lot LIMIT ' . self::ROWS_MAX);
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['user_id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['user_id'];
            $out[] = ['street' => (string) $r['street'], 'lot' => (int) $r['lot'], 'owner' => $id, 'name' => $names[$id] ?? ''];
        }
        return $out;
    }

    /** @return list<int> */
    private function blockLots(string $street): array
    {
        return self::lotsOf($this->blockStreet($street));
    }

    /** A block's street JSON (the game's assets/streets/<tsid>.json), or null. */
    private function blockStreet(string $street): mixed
    {
        $file = StaticRoot::fromSite($this->minn)->dir . '/assets/streets/' . $street . '.json';
        if (preg_match('/^G[A-Z0-9]{12,14}$/', $street) !== 1 || !is_file($file)) {
            return null;
        }
        return json_decode((string) file_get_contents($file), true);
    }

    private function signed(Request $request, string $route): void
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', $route, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
    }
}
