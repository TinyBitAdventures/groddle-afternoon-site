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
 * I1328 (Austin 2026-12-30): two players swap homes. Ours: Glitch had no swap, a home was sold and another bought.
 * A Testers' Lab try-out: both players must be testers with its switch on.
 *
 *   POST groddle/v1/homes/swaps/look    {"street","lot"}                              what could be swapped for that home
 *   GET  groddle/v1/homes/swaps                                                        my offers, both ways, and what was answered
 *   POST groddle/v1/homes/swaps         {"op":"hsw-<16 hex>","street","lot","toStreet","toLot","mode":"keep"|"box","terms"}
 *   POST groddle/v1/homes/swaps/{id}    {"do":"accept"|"decline"|"withdraw"|"seen","terms"}
 *
 * - One player offers one of their homes for one of another's; the offer is their yes. The other sees the same terms
 *   and says yes or no. `terms` is a mark of exactly what was shown (both homes, both holders, the fees, what happens to
 *   the things inside): judged again at the yes, and refused as `changed` when any of it is different.
 * - What happens to the things inside. "keep": homes of one shape (Quarter::shapeOf; estates of one layout) trade
 *   addresses and nothing else: a home's things are its owner's, by its kind and room number, and the number stays, so
 *   every piece, cabinet, wall, garden, animal, machine, key, door setting and sign stays as it is. It costs more. "box": any
 *   two homes; the old one is cleared as a sale clears it (Quarter::clearRoom) and the new one has a room number that
 *   is not the old one's, so each player's game finds a room it no longer holds and packs it, as after any sale
 *   (features/homes-feature.js packLeftRooms), whenever they next play. Keys, the door setting and a hidden name go with
 *   the player to the new home.
 * - A Quarter lot that the house itself stands on (room 0) holds nothing of its own: the house and its street stay the
 *   player's wherever they live, so there is nothing to pack, and two such lots only trade addresses.
 * - Fees are for the movers and leave the game: SWAP_KEEP_FEE or SWAP_BOX_FEE from each player. No currants pass between
 *   the two, and each keeps what their own home would bring back when sold (paidFor), so nobody loses or gains by a swap
 *   with a dearer or a cheaper home.
 * - All or nothing: the two rows, keys, machines and both ledgers change in one transaction (Ledger::atomically), under
 *   the locks a claim, a sale and a move take, in the same order and the lower player number first. The offer is
 *   settled in it too, so a second yes, or a lost answer asked again, gets the first one's result.
 */
final readonly class HomeSwap
{
    public const TABLE = 'groddle_home_swaps';

    /** What the movers ask of each player, in currants: everything left where it is, or packed in boxes. */
    public const SWAP_KEEP_FEE = 2 * Quarter::MOVING_FEE;
    public const SWAP_BOX_FEE = Quarter::MOVING_FEE;

    public const KEEP = 'keep';
    public const BOX = 'box';

    /** An offer nobody answers ends after this long; the most one player has out at once, and offers an hour. */
    public const OFFER_SECONDS = 3 * 86400;
    public const MOST_OUT = 5;
    public const HOURLY = 20;

    /** The Lab switch in a save (js/features/home-swap-feature.js). */
    public const SLICE = 'home-swap';

    public const OP_RE = '/^hsw-[0-9a-f]{16}$/D';

    // Ours. `why` is what the game goes by; the words are for the player.
    public const TEXT = [
        'lab' => "Swapping homes is being tried out in the Testers' Lab.",
        'off' => 'They are not taking swaps right now.',
        'self' => 'That home is already yours.',
        'none' => 'That home is not there to swap any more.',
        'mine' => 'You no longer have the home you offered.',
        'hidden' => 'Whoever lives here keeps their name to themselves, so you can not ask them.',
        'blocked' => 'You can not swap homes with this player.',
        'newxp' => 'Swapping homes starts after the tutorial.',
        'closed' => 'Homes here can not be swapped.',
        'shape' => 'The rooms are not the same, so everything has to be packed.',
        'box' => 'Nothing needs packing here: only the addresses change.',
        'slots' => 'You need a free abode slot for that kind of home.',
        'slots_them' => 'They have no free abode slot for that kind of home.',
        'currants' => "You don't have enough currants for the movers.",
        'currants_them' => "They don't have enough currants for the movers.",
        'tended' => 'Someone has just helped in one of the gardens. Try again in a minute.',
        'look' => 'Go inside your apartment once first, so the movers know its layout.',
        'look_them' => 'They have to go inside their apartment once first, so the movers know its layout.',
        'changed' => 'Something about the two homes has changed. Look at the swap again.',
        'gone' => 'This offer is no longer open.',
        'many' => 'You have five offers out. Take one back first.',
        'slow' => 'That is a lot of offers. Try again later.',
    ];

    public function __construct(private Seams $minn)
    {
    }

    // —— Routes ——

    #[Route(Method::Post, '/groddle/v1/homes/swaps/look', policy: new Policy(Access::SignedIn))]
    public function lookRoute(Request $request): Response
    {
        $me = $this->minn->reader->userId;
        Logins::guard($request, $me);
        if (AdminConsole::banned($this->minn->db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        (new Quarter($this->minn))->migrate();
        $at = self::address($request->json(), 'street', 'lot') ?? throw new RestError('groddle_swap_bad', 'Not a home.', 400);
        return Response::json($this->look($me, $at));
    }

    #[Route(Method::Get, '/groddle/v1/homes/swaps', policy: new Policy(Access::SignedIn))]
    public function listRoute(Request $request): Response
    {
        return Response::json($this->mine($this->minn->reader->userId, time()));
    }

    #[Route(Method::Post, '/groddle/v1/homes/swaps', policy: new Policy(Access::SignedIn))]
    public function offerRoute(Request $request): Response
    {
        $me = $this->minn->reader->userId;
        Logins::guard($request, $me);
        if (AdminConsole::banned($this->minn->db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        (new Quarter($this->minn))->migrate();
        $body = $request->json();
        $from = self::address($body, 'street', 'lot');
        $to = self::address($body, 'toStreet', 'toLot');
        $op = $body['op'] ?? null;
        $mode = $body['mode'] ?? null;
        $terms = $body['terms'] ?? null;
        if ($from === null || $to === null || !is_string($op) || preg_match(self::OP_RE, $op) !== 1 || !in_array($mode, [self::KEEP, self::BOX], true) || !is_string($terms)) {
            throw new RestError('groddle_swap_bad', 'Not an offer.', 400);
        }
        $out = $this->offer($me, $op, $from, $to, $mode, $terms, time());
        $this->tell([$out['to']], 'offer');
        return Response::json($this->mine($me, time()) + ['id' => $out['id']]);
    }

    /** The pretend player's own offer (HomeSwapPretend), of the terms it would be shown itself. */
    public function offerAs(int $them, mixed $body, int $now): void
    {
        $from = self::address($body, 'street', 'lot');
        $to = self::address($body, 'toStreet', 'toLot') ?? throw new RestError('groddle_swap_bad', 'Not an offer.', 400);
        foreach ($this->look($them, $to)['mine'] as $pair) {
            foreach ($pair['modes'] as $m) {
                if ($from !== null && $pair['home']['street'] === $from['street'] && $pair['home']['lot'] === $from['lot'] && $m['mode'] === ($body['mode'] ?? null)) {
                    $this->tell([$this->offer($them, 'hsw-' . bin2hex(random_bytes(8)), $from, $to, $m['mode'], $m['terms'], $now)['to']], 'offer');
                    return;
                }
            }
        }
        throw self::refuse('shape');
    }

    #[Route(Method::Post, '/groddle/v1/homes/swaps/{id:[1-9][0-9]{0,17}}', policy: new Policy(Access::SignedIn))]
    public function answerRoute(Request $request, string $id): Response
    {
        $me = $this->minn->reader->userId;
        Logins::guard($request, $me);
        if (AdminConsole::banned($this->minn->db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        (new Quarter($this->minn))->migrate();
        $body = $request->json();
        $do = $body['do'] ?? null;
        if (!in_array($do, ['accept', 'decline', 'withdraw', 'seen'], true)) {
            throw new RestError('groddle_swap_bad', 'Not an answer.', 400);
        }
        $this->act($me, (int) $id, $do, is_string($body['terms'] ?? null) ? $body['terms'] : '', time());
        return Response::json($this->mine($me, time()) + ['id' => (int) $id]);
    }

    /** One player's answer to an offer, and word of it to the other. Refuses by throwing. */
    public function act(int $me, int $id, string $do, string $terms, int $now): void
    {
        if ($do === 'accept') {
            $done = $this->accept($me, $id, $terms, $now);
            if (!$done['again']) {
                $this->tell($done['players'], 'settled', $done['freed']);
            }
            return;
        }
        $other = $this->close($me, $id, $do, $now);
        if ($other > 0) {
            $this->tell([$other], $do);
        }
    }

    // —— What could be swapped ——

    /**
     * The home at $at and each of $me's own, with what each pair could do. The holder is named only where their name is
     * shown to $me (Quarter::nameShownTo): a home whose name is hidden can not be asked for at all.
     *
     * @param array{street: string, lot: int} $at
     * @return array<string, mixed>
     */
    public function look(int $me, array $at): array
    {
        $db = $this->minn->db;
        if (!$this->tester($me)) {
            throw self::refuse('lab');
        }
        $theirs = $this->rowAt($at) ?? throw self::refuse('none');
        $why = $this->between($me, (int) $theirs['user_id'], $theirs);
        if ($why !== null) {
            throw self::refuse($why);
        }
        $them = (int) $theirs['user_id'];
        $pairs = [];
        foreach ($this->rowsOf($me) as $mine) {
            $modes = [];
            foreach ([self::KEEP, self::BOX] as $mode) {
                $no = $this->judge($mine, $theirs, $mode, $me);
                if ($no === 'shape' || $no === 'box') {
                    continue; // not a choice for these two homes
                }
                $modes[] = ['mode' => $mode, 'fee' => self::fee($mode), 'terms' => self::terms($mine, $theirs, $mode)] + ($no === null ? [] : ['why' => $no, 'text' => self::TEXT[$no]]);
            }
            $pairs[] = ['home' => $this->home($mine), 'modes' => $modes] + ($modes === [] ? ['why' => 'closed', 'text' => self::TEXT['closed']] : []);
        }
        return [
            'with' => ['id' => $them, 'name' => $this->nameOf($them)],
            'home' => $this->home($theirs),
            'mine' => $pairs,
            'purse' => Ledger::fromSeams($this->minn)->peek($me)['currants'] ?? null,
            'hours' => intdiv(self::OFFER_SECONDS, 3600),
        ];
    }

    /** Why these two players do not swap at all, or null. $theirs: the home $me asks about. */
    private function between(int $me, int $them, array $theirs): ?string
    {
        $db = $this->minn->db;
        if ($them === $me) {
            return 'self';
        }
        if (!Quarter::nameShownTo($db, $them, $me, (string) $theirs['kind'], (int) $theirs['show_name'] !== 0, (int) $theirs['room'])) {
            return 'hidden';
        }
        if (HomeSignpost::blockedEither($db, $me, $them)) {
            return 'blocked';
        }
        return $this->takesPart($them) ? null : 'off';
    }

    /** Whether a player tries swaps out: a tester whose save has the switch on, and not one who was deleted or suspended. */
    private function takesPart(int $id): bool
    {
        $db = $this->minn->db;
        $slice = Neighbours::storedState($db, $id)?->systems?->features?->{self::SLICE} ?? null;
        return is_object($slice) && ($slice->on ?? false) === true && $this->tester($id) && (new Logins($db))->retiredAt($id) === null && AdminConsole::banned($db, $id) === null;
    }

    private function tester(int $id): bool
    {
        return TesterLab::access($this->minn->db, $id)['eligible'] || ($id > 0 && $id === HomeSwapPretend::id($this->minn));
    }

    /**
     * Whether two homes can change hands this way, as told to $me (who holds one of them): null, else a key of TEXT.
     * Both ways of the swap are judged; nothing is changed. $a and $b are whole rows.
     */
    private function judge(array $a, array $b, string $mode, int $me): ?string
    {
        $db = $this->minn->db;
        foreach ([$a, $b] as $r) {
            $street = Quarter::streetAt($this->minn, (string) $r['street']);
            if ($street === null || Quarter::soonOf($street) || Quarter::kindOf($street) !== $r['kind'] || !in_array((int) $r['lot'], Quarter::lotsOf($street), true)) {
                return 'closed';
            }
        }
        $same = $this->shape($a) !== '' && $this->shape($a) === $this->shape($b);
        if ($mode === self::KEEP && !$same) {
            return 'shape';
        }
        if ($mode === self::BOX && $same && (self::onlyAnAddress($a) || self::onlyAnAddress($b))) {
            return 'box';
        }
        foreach ([[$a, $b], [$b, $a]] as [$gives, $gets]) {
            $id = (int) $gives['user_id'];
            $whose = $id === $me ? '' : '_them';
            $state = Neighbours::storedState($db, $id);
            if (!Neighbours::hasHome($state) || Neighbours::inTutorial($state)) {
                return $id === $me ? 'newxp' : 'off';
            }
            if ($mode === self::KEEP && $this->shape($gives) === 'apartment-bog' && self::unlaid($state, (int) $gives['room'])) {
                return 'look' . $whose;
            }
            if ($gives['kind'] !== $gets['kind']) {
                $rows = array_values(array_filter($this->rowsOf($id), static fn (array $r): bool => !self::sameHome($r, $gives)));
                $rows[] = ['kind' => $gets['kind'], 'room' => Quarter::roomFor($rows, (string) $gets['kind']) ?? HomeKinds::roomMax() + 1];
                $bonus = (int) ($db->value('SELECT SUM(slots) FROM ' . $db->table(Quarter::UNLOCKS) . ' WHERE user_id = ?', [$id]) ?? 0);
                if (Quarter::slotSummary($rows, $bonus)['bonusUsed'] > $bonus) {
                    return 'slots' . $whose;
                }
            }
        }
        return null;
    }

    /**
     * Whether an apartment in a Bottletree building with things in it still draws the layout its door number gives (js/bog-apartment.js
     * resolveBogStyle): at another number it would be another, and the things would hang in the air. The game writes the
     * layout down as its owner goes in.
     */
    private static function unlaid(?object $state, int $room): bool
    {
        $homes = $state?->systems?->features?->homes ?? null;
        $saved = is_object($homes) ? HomeKinds::savedRoom($homes, Quarter::KIND_APARTMENT, $room) : null;
        return is_object($saved) && ($saved->bogLayout ?? '') === '' && is_array($saved->placed ?? null) && $saved->placed !== [];
    }

    /** The rooms behind a home's door, as Quarter::shapeOf has them, and an estate's by its layout. */
    private function shape(array $row): string
    {
        $street = Quarter::streetAt($this->minn, (string) $row['street']);
        if ($row['kind'] === Quarter::KIND_MODEL) {
            $layout = Quarter::layoutOf($street);
            return $layout === '' ? '' : 'model:' . $layout;
        }
        return Quarter::shapeOf($street, (int) $row['lot']);
    }

    /** A Quarter lot the house stands on: an address, with no rooms of its own to pack. */
    private static function onlyAnAddress(array $row): bool
    {
        return $row['kind'] === Quarter::KIND_LOT && (int) $row['room'] === 0;
    }

    private static function sameHome(array $a, array $b): bool
    {
        return (string) $a['street'] === (string) $b['street'] && (int) $a['lot'] === (int) $b['lot'];
    }

    public static function fee(string $mode): int
    {
        return $mode === self::KEEP ? self::SWAP_KEEP_FEE : self::SWAP_BOX_FEE;
    }

    /** What both players say yes to, as a short mark: either home sold, bought, moved or renumbered since makes another. */
    private static function terms(array $a, array $b, string $mode): string
    {
        $of = static fn (array $r): array => [(int) $r['user_id'], (string) $r['street'], (int) $r['lot'], (string) $r['kind'], (int) $r['room'], (string) $r['claimed_at']];
        return substr(hash('sha256', json_encode([$of($a), $of($b), $mode, self::fee($mode)], JSON_THROW_ON_ERROR)), 0, 16);
    }

    /** A home as either player is told of it: never what was paid for it. @return array<string, mixed> */
    private function home(array $row): array
    {
        $style = Quarter::picked((string) $row['kind'], $row['tree_style'] ?? '');
        return ['street' => (string) $row['street'], 'lot' => (int) $row['lot'], 'kind' => (string) $row['kind'], 'room' => (int) $row['room'], 'size' => $this->shape($row)]
            + ($style !== '' ? ['treeStyle' => $style] : [])
            + (self::onlyAnAddress($row) ? ['address' => true] : []);
    }

    // —— Offers ——

    /**
     * @param array{street: string, lot: int} $from
     * @param array{street: string, lot: int} $to
     * @return array{id: int, to: int}
     */
    public function offer(int $me, string $op, array $from, array $to, string $mode, string $terms, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $asked = static function () use ($db, $t, $op, $me): ?array {
            $row = $db->row("SELECT id, from_id, to_id FROM {$t} WHERE op = ?", [$op]);
            return $row === null ? null : ((int) $row['from_id'] === $me ? ['id' => (int) $row['id'], 'to' => (int) $row['to_id']] : throw self::refuse('gone'));
        };
        $had = $asked();
        if ($had !== null) {
            return $had;
        }
        if (!$this->tester($me)) {
            throw self::refuse('lab');
        }
        $throttle = new Throttle($db, 'groddle-afternoon.home-swap', self::HOURLY, 3600);
        if ($throttle->retryAfter((string) $me) !== null) {
            throw self::refuse('slow', 429);
        }
        $out = Ledger::atomically($db, function () use ($db, $t, $me, $op, $from, $to, $mode, $terms, $now, $asked): array {
            // One offer at a time from one player, so two presses are never two offers.
            $db->row('SELECT ID FROM ' . $db->table('users') . ' WHERE ID = ? FOR UPDATE', [$me]);
            if (($had = $asked()) !== null) {
                return $had;
            }
            $mine = $this->rowAt($from);
            $theirs = $this->rowAt($to);
            if ($theirs === null) {
                throw self::refuse('none');
            }
            if ($mine === null || (int) $mine['user_id'] !== $me) {
                throw self::refuse('mine');
            }
            $them = (int) $theirs['user_id'];
            $why = $this->between($me, $them, $theirs) ?? $this->judge($mine, $theirs, $mode, $me);
            if ($why !== null) {
                throw self::refuse($why);
            }
            if ($terms !== self::terms($mine, $theirs, $mode)) {
                throw self::refuse('changed');
            }
            if (Ledger::fromSeams($this->minn)->lock($me, $now)['currants'] < self::fee($mode)) {
                throw self::refuse('currants');
            }
            $stamp = gmdate('Y-m-d H:i:s', $now);
            // The same two homes offered again: the new offer takes the old one's place.
            $db->execute("UPDATE {$t} SET status = 'void', answered_at = ?, from_seen = 1 WHERE from_id = ? AND status = 'open' AND from_street = ? AND from_lot = ? AND to_street = ? AND to_lot = ?", [$stamp, $me, $from['street'], $from['lot'], $to['street'], $to['lot']]);
            if ((int) $db->value("SELECT COUNT(*) FROM {$t} WHERE from_id = ? AND status = 'open' AND ends_at > ?", [$me, $stamp]) >= self::MOST_OUT) {
                throw self::refuse('many');
            }
            $db->execute("INSERT INTO {$t} (op, from_id, to_id, from_street, from_lot, to_street, to_lot, mode, fee, terms, status, created_at, ends_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', ?, ?)",
                [$op, $me, $them, $from['street'], $from['lot'], $to['street'], $to['lot'], $mode, self::fee($mode), $terms, $stamp, gmdate('Y-m-d H:i:s', $now + self::OFFER_SECONDS)]);
            return ['id' => (int) $db->insertId(), 'to' => $them];
        });
        $throttle->hit((string) $me);
        return $out;
    }

    /** No, taken back, or an answer read. The other player's number when they should hear of it, else 0. */
    private function close(int $me, int $id, string $do, int $now): int
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        return Ledger::atomically($db, static function () use ($db, $t, $me, $id, $do, $now): int {
            $row = $db->row("SELECT from_id, to_id, status FROM {$t} WHERE id = ? FOR UPDATE", [$id]);
            $side = $row === null ? '' : ((int) $row['from_id'] === $me ? 'from' : ((int) $row['to_id'] === $me ? 'to' : ''));
            if ($side === '') {
                throw self::refuse('gone', 404);
            }
            if ($do === 'seen') {
                if ($row['status'] !== 'open') {
                    $db->execute("UPDATE {$t} SET {$side}_seen = 1 WHERE id = ?", [$id]);
                }
                return 0;
            }
            [$who, $next] = $do === 'decline' ? ['to', 'declined'] : ['from', 'withdrawn'];
            if ($row['status'] === $next && $side === $who) {
                return 0; // asked again after a lost answer
            }
            if ($row['status'] !== 'open' || $side !== $who) {
                throw self::refuse('gone');
            }
            $db->execute("UPDATE {$t} SET status = ?, answered_at = ?, {$side}_seen = 1 WHERE id = ?", [$next, gmdate('Y-m-d H:i:s', $now), $id]);
            return (int) $row[$side === 'to' ? 'from_id' : 'to_id'];
        });
    }

    /**
     * The swap itself, in one transaction. $me says yes to the offer $id, whose terms they were shown.
     *
     * @return array{again: bool, players: list<int>, freed: list<array{id: int, kind: string, room: int, last: bool}>}
     */
    public function accept(int $me, int $id, string $terms, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $out = Ledger::atomically($db, function () use ($db, $t, $me, $id, $terms, $now): array {
            $o = $db->row("SELECT * FROM {$t} WHERE id = ? FOR UPDATE", [$id]);
            if ($o === null || (int) $o['to_id'] !== $me) {
                throw self::refuse('gone', 404);
            }
            if ($o['status'] === 'settled') {
                return ['again' => true, 'players' => [], 'freed' => []];
            }
            if ($o['status'] !== 'open' || Quarter::unixAt((string) $o['ends_at']) <= $now) {
                throw self::refuse('gone');
            }
            $a = (int) $o['from_id'];
            $players = [min($a, $me), max($a, $me)];
            // As a claim, a sale and a move lock: the players, their saves, their homes, then the ledgers; the lower number first.
            foreach ($players as $p) {
                $db->row('SELECT ID FROM ' . $db->table('users') . ' WHERE ID = ? FOR UPDATE', [$p]);
            }
            foreach ($players as $p) {
                $db->value('SELECT version FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ? FOR UPDATE', [$p]);
            }
            $db->rows('SELECT street FROM ' . $db->table(Quarter::TABLE) . ' WHERE user_id IN (?) ORDER BY street, lot FOR UPDATE', [$players]);
            $theirs = $this->rowAt(['street' => (string) $o['from_street'], 'lot' => (int) $o['from_lot']], true);
            $mine = $this->rowAt(['street' => (string) $o['to_street'], 'lot' => (int) $o['to_lot']], true);
            $mode = (string) $o['mode'];
            if ($theirs === null || $mine === null || self::terms($theirs, $mine, $mode) !== $o['terms'] || self::fee($mode) !== (int) $o['fee']) {
                $db->execute("UPDATE {$t} SET status = 'void', answered_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s', $now), $id]);
                return ['void' => true];
            }
            if ($terms !== $o['terms']) {
                throw self::refuse('changed');
            }
            // Asked of the one who offered: whatever keeps them out now (the switch off, a block) keeps this shut too.
            if (AdminConsole::banned($db, $me) !== null) {
                throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
            }
            if ((new Logins($db))->retiredAt($me) !== null) {
                throw self::refuse('off');
            }
            if (!$this->tester($me)) {
                throw self::refuse('lab');
            }
            if (HomeSignpost::blockedEither($db, $me, $a)) {
                throw self::refuse('blocked');
            }
            $why = $this->takesPart($a) ? $this->judge($theirs, $mine, $mode, $me) : 'off';
            if ($why !== null) {
                throw self::refuse($why);
            }
            if ($mode === self::BOX) {
                foreach ([$theirs, $mine] as $r) {
                    if (HomeTending::goodsWait($db, (int) $r['user_id'], (string) $r['kind'], (int) $r['room'])) {
                        throw self::refuse('tended');
                    }
                }
            }
            $ledger = Ledger::fromSeams($this->minn);
            foreach ($players as $p) {
                if ($ledger->lock($p, $now)['currants'] < self::fee($mode)) {
                    throw self::refuse($p === $me ? 'currants' : 'currants_them');
                }
            }
            $freed = $mode === self::KEEP ? $this->trade($theirs, $mine) : $this->boxUp($theirs, $mine, $now);
            foreach ($players as $p) {
                $paid = (new LedgerProject($this->minn))->settle(self::feeOp($id, $p === $a ? 'from' : 'to'), $p, ['items' => [], 'currants' => self::fee($mode)], ['items' => [], 'currants' => 0], $now);
                if ($paid['status'] !== 'settled') {
                    // Checked above under the same lock; undoes the swap with the transaction.
                    throw new \RuntimeException("home swap {$id}: the fee of {$p} was {$paid['status']}");
                }
            }
            $homes = json_encode(['from' => $this->home($theirs), 'to' => $this->home($mine)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $db->execute("UPDATE {$t} SET status = 'settled', answered_at = ?, homes = ? WHERE id = ?", [gmdate('Y-m-d H:i:s', $now), $homes, $id]);
            return ['again' => false, 'players' => $players, 'freed' => $freed];
        });
        if (isset($out['void'])) {
            throw self::refuse('changed');
        }
        return $out;
    }

    /** The movers' op in a player's ledger and save: the game takes the fee out of the purse once under it. */
    public static function feeOp(int $id, string $side): string
    {
        return 'quarter-' . substr(hash('sha256', "swap {$id} {$side}"), 0, 16);
    }

    /** Two homes of one shape change addresses: each row keeps its holder, room, sign, keys and look (Quarter::move). @return array{} */
    private function trade(array $a, array $b): array
    {
        $this->replace($a, $b, $this->at($a, $b), $this->at($b, $a));
        return [];
    }

    /** $row at the address of $to. A treehouse or a snow home keeps the look it had, as in a move. */
    private function at(array $row, array $to): array
    {
        $style = '';
        $kind = (string) $row['kind'];
        if (in_array($kind, Quarter::PICK_KINDS, true)) {
            $own = static fn (Seams $minn, array $r): string => Quarter::lotLook($kind, Quarter::streetAt($minn, (string) $r['street']), (int) $r['lot']);
            $shown = Quarter::picked($kind, $row['tree_style'] ?? '') ?: $own($this->minn, $row);
            $style = $shown !== $own($this->minn, $to) ? Quarter::picked($kind, $shown) : '';
        }
        return ['street' => $to['street'], 'lot' => $to['lot'], 'tree_style' => $style] + $row;
    }

    /**
     * Two homes given up and taken over: each player's old rooms are cleared as a sale clears them, and the new home gets
     * a room number that is not the old one's and has nothing left in it.
     *
     * @return list<array{id: int, kind: string, room: int, last: bool}> the rooms people have to leave
     */
    private function boxUp(array $a, array $b, int $now): array
    {
        $db = $this->minn->db;
        $quarter = new Quarter($this->minn);
        $new = [];
        $freed = [];
        $follow = [];
        foreach ([[$a, $b], [$b, $a]] as [$gives, $gets]) {
            $id = (int) $gives['user_id'];
            $kind = (string) $gets['kind'];
            $others = array_values(array_filter($this->rowsOf($id), static fn (array $r): bool => !self::sameHome($r, $gives)));
            $room = $this->freshRoom($id, $kind, [...$others, $gives]) ?? throw self::refuse('slots');
            $new[] = [
                'street' => $gets['street'], 'lot' => $gets['lot'], 'user_id' => $id, 'kind' => $kind, 'room' => $room,
                'claimed_at' => gmdate('Y-m-d H:i:s', $now), 'show_name' => $gives['show_name'],
                'paid' => self::paidFor((int) $gives['paid'], (string) $gives['kind'], $kind),
            ];
            $was = Neighbours::placeName((string) $gives['kind'], (int) $gives['room']);
            $to = Neighbours::placeName($kind, $room);
            if ($was !== '') {
                $freed[] = ['id' => $id, 'kind' => (string) $gives['kind'], 'room' => (int) $gives['room'], 'last' => !in_array($gives['kind'], array_column($others, 'kind'), true)];
                if ($to !== '') {
                    $follow[] = [$id, $to, PlaceAccess::get($db, $id, $was), Neighbours::holdersAt($db, $id, $was)];
                }
            }
        }
        $this->replace($a, $b, $new[0], $new[1]);
        foreach ([$a, $b] as $r) {
            $quarter->clearRoom((int) $r['user_id'], (string) $r['kind'], (int) $r['room']);
        }
        foreach ($new as $r) {
            $quarter->clearRoom((int) $r['user_id'], (string) $r['kind'], (int) $r['room']); // left under the number from before, as a claim clears it
        }
        foreach ($follow as [$id, $place, $door, $holders]) {
            PlaceAccess::set($db, $id, $place, $door);
            Neighbours::keysTo($db, $id, $place, $holders);
        }
        return $freed;
    }

    /** Both rows out, both new ones in: the address is the table's key, so neither can be written over the other. */
    private function replace(array $a, array $b, array $newA, array $newB): void
    {
        $db = $this->minn->db;
        $t = $db->table(Quarter::TABLE);
        foreach ([$a, $b] as $r) {
            if ($db->execute("DELETE FROM {$t} WHERE street = ? AND lot = ? AND user_id = ?", [$r['street'], $r['lot'], $r['user_id']]) !== 1) {
                throw new \RuntimeException("home swap: {$r['street']} {$r['lot']} changed hands under its lock");
            }
        }
        foreach ([$newA, $newB] as $r) {
            $cols = array_keys($r);
            $db->execute("INSERT INTO {$t} (`" . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', array_values($r));
        }
    }

    /** The room number a boxed-up player's new home gets: the first none of $rows has whose room in their save stands empty. */
    private function freshRoom(int $id, string $kind, array $rows): ?int
    {
        $homes = Neighbours::storedState($this->minn->db, $id)?->systems?->features?->homes ?? null;
        while (($n = Quarter::roomFor($rows, $kind)) !== null) {
            $saved = is_object($homes) ? HomeKinds::savedRoom($homes, $kind, $n) : null;
            if (!is_object($saved) || !is_array($saved->placed ?? null) || $saved->placed === []) {
                return $n;
            }
            $rows[] = ['kind' => $kind, 'room' => $n];
        }
        return null;
    }

    /**
     * What counts as paid for a home got in a swap, so selling it brings back what the home given would have, never
     * more: an estate gives back a smaller share than an apartment, and a swap must not turn one share into the other.
     */
    public static function paidFor(int $paid, string $from, string $to): int
    {
        if ($from === $to) {
            return $paid;
        }
        $back = (int) HomeKinds::sellBack($from, $paid);
        $n = $back * 2;
        while ($n > 0 && (int) HomeKinds::sellBack($to, $n) > $back) {
            $n = max(0, $n - max(1, (int) HomeKinds::sellBack($to, $n) - $back));
        }
        return $n;
    }

    // —— The list ——

    /**
     * My open offers, both ways, and what was answered that I have not read. An offer whose homes have changed since is
     * void as it is read.
     *
     * @return array{offers: list<array<string, mixed>>, answered: list<array<string, mixed>>, pretend?: array<string, mixed>}
     */
    public function mine(int $me, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $rows = $db->rows("SELECT * FROM {$t} WHERE from_id = ? AND (status = 'open' OR from_seen = 0) UNION SELECT * FROM {$t} WHERE to_id = ? AND (status = 'open' OR (status = 'settled' AND to_seen = 0)) ORDER BY id DESC LIMIT 60", [$me, $me]);
        $offers = [];
        $answered = [];
        foreach ($rows as $o) {
            $out = (int) $o['from_id'] === $me;
            $them = (int) $o[$out ? 'to_id' : 'from_id'];
            $row = ['id' => (int) $o['id'], 'out' => $out, 'with' => ['id' => $them, 'name' => $this->nameOf($them)], 'mode' => (string) $o['mode'], 'fee' => (int) $o['fee']];
            if ($o['status'] === 'open') {
                $a = $this->rowAt(['street' => (string) $o['from_street'], 'lot' => (int) $o['from_lot']]);
                $b = $this->rowAt(['street' => (string) $o['to_street'], 'lot' => (int) $o['to_lot']]);
                $ended = $o['ends_at'] <= $stamp;
                if ($ended || $a === null || $b === null || self::terms($a, $b, (string) $o['mode']) !== $o['terms'] || self::fee((string) $o['mode']) !== (int) $o['fee']) {
                    $db->execute("UPDATE {$t} SET status = ?, answered_at = ? WHERE id = ? AND status = 'open'", [$ended ? 'ended' : 'void', $stamp, (int) $o['id']]);
                    if ($out) {
                        $answered[] = $row + ['what' => $ended ? 'ended' : 'void'];
                    }
                    continue;
                }
                $offers[] = $row + ['gives' => $this->home($out ? $a : $b), 'gets' => $this->home($out ? $b : $a), 'terms' => (string) $o['terms'], 'ends' => Quarter::unixAt((string) $o['ends_at'])];
                continue;
            }
            $row += ['what' => (string) $o['status']];
            $homes = json_decode((string) ($o['homes'] ?? ''), true);
            if ($o['status'] === 'settled' && is_array($homes)) {
                $row += ['gave' => $homes[$out ? 'from' : 'to'], 'got' => $homes[$out ? 'to' : 'from'], 'op' => self::feeOp((int) $o['id'], $out ? 'from' : 'to')];
            } elseif ($o['status'] === 'withdrawn') {
                continue;
            }
            $answered[] = $row;
        }
        $pretend = HomeSwapPretend::id($this->minn); // 0 anywhere but the development site
        return ['offers' => $offers, 'answered' => $answered] + ($pretend === 0 ? [] : ['pretend' => ['id' => $pretend, 'name' => HomeSwapPretend::NAME, 'homes' => array_map($this->home(...), $this->rowsOf($pretend))]]);
    }

    // —— Small things ——

    /** @return array{street: string, lot: int}|null */
    private static function address(mixed $body, string $street, string $lot): ?array
    {
        $s = is_array($body) ? ($body[$street] ?? null) : null;
        $n = is_array($body) ? ($body[$lot] ?? null) : null;
        return is_string($s) && preg_match('/^G[A-Z0-9]{12,14}$/D', $s) === 1 && is_int($n) && $n > 0 && $n < 100000 ? ['street' => $s, 'lot' => $n] : null;
    }

    /** @return array<string, mixed>|null the whole row, so a column added later is carried along */
    private function rowAt(array $at, bool $lock = false): ?array
    {
        return $this->minn->db->row('SELECT * FROM ' . $this->minn->db->table(Quarter::TABLE) . ' WHERE street = ? AND lot = ?' . ($lock ? ' FOR UPDATE' : ''), [$at['street'], $at['lot']]);
    }

    /** @return list<array<string, mixed>> */
    private function rowsOf(int $id): array
    {
        return $this->minn->db->rows('SELECT * FROM ' . $this->minn->db->table(Quarter::TABLE) . ' WHERE user_id = ? ORDER BY kind, room, street, lot', [$id]);
    }

    private function nameOf(int $id): string
    {
        return (string) ((new Characters($this->minn->db))->namesOf([$id])[$id] ?? '');
    }

    private static function refuse(string $why, int $status = 409): RestError
    {
        return new RestError('groddle_swap_' . $why, self::TEXT[$why], $status);
    }

    /**
     * Word to the realtime server (home_swap.go): who should read their offers again, and after a swap the block tables
     * and the rooms people have to leave. An older server does not know the call; both games then read it when they next ask.
     *
     * @param list<int> $players
     * @param list<array{id: int, kind: string, room: int, last: bool}> $freed
     */
    private function tell(array $players, string $what, array $freed = []): void
    {
        $body = ['players' => $players, 'what' => $what];
        if ($what === 'settled') {
            $body += ['lots' => (new Quarter($this->minn))->table(), 'freed' => $freed];
        }
        (new RealtimeCall($this->minn))->post('home_swap', $body, 0.8);
    }
}
