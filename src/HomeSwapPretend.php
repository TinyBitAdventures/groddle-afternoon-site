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
 * I1328: a second player to try a home swap with, alone. On the development site only (Austin 2026-12-30: "I'd want a
 * tailscale preview link to test out this work flow").
 *
 *   POST groddle/v1/homes/swaps/pretend  {"do":"accept"|"decline","id"} or {"do":"offer","street","lot","toStreet","toLot","mode"}
 *
 * The pretend player is an ordinary character with homes and currants, made by bin/home-swap-pretend.php and marked in its
 * usermeta (META). What it does here goes through HomeSwap itself, so what is tried is what players get. Nothing here
 * answers unless the site's own address is on this machine or Austin's network (HomesMap::isLocalSite) and such a
 * character is there: on groddleafternoon.com it is a 404.
 */
final readonly class HomeSwapPretend
{
    public const META = 'groddle_pretend_neighbour';
    public const LOGIN = 'pretend-neighbour';
    public const NAME = 'Pretend Neighbour';
    public const CURRANTS = 100000;

    public function __construct(private Seams $minn)
    {
    }

    /** The pretend player's number, or 0: none, or not the development site. */
    public static function id(Seams $minn): int
    {
        return HomesMap::isLocalSite($minn) ? (int) $minn->db->value('SELECT user_id FROM ' . $minn->db->table('usermeta') . " WHERE meta_key = ? AND meta_value = '1' LIMIT 1", [self::META]) : 0;
    }

    #[Route(Method::Post, '/groddle/v1/homes/swaps/pretend', policy: new Policy(Access::SignedIn))]
    public function act(Request $request): Response
    {
        $them = self::id($this->minn);
        $body = $request->json();
        $do = $body['do'] ?? null;
        if ($them === 0 || !in_array($do, ['accept', 'decline', 'offer'], true)) {
            throw new RestError('groddle_no_route', 'Not found.', 404);
        }
        $me = $this->minn->reader->userId;
        $swap = new HomeSwap($this->minn);
        $now = time();
        if ($do === 'offer') {
            $swap->offerAs($them, $body, $now);
        } else {
            $id = (int) ($body['id'] ?? 0);
            $terms = (string) $this->minn->db->value('SELECT terms FROM ' . $this->minn->db->table(HomeSwap::TABLE) . ' WHERE id = ? AND from_id = ? AND to_id = ?', [$id, $me, $them]);
            $swap->act($them, $id, $do, $terms, $now);
        }
        return Response::json($swap->mine($me, $now));
    }

    /**
     * Makes the pretend player, or sets it up again: 100,000 currants, the swap switch on, and a home of each kind that
     * is for sale where it has none. Returns what it has, or a word on why not.
     *
     * @return array<string, mixed>
     */
    public static function seed(Seams $minn, string $gameDir): array
    {
        if (!HomesMap::isLocalSite($minn)) {
            return ['refused' => 'Only on the development site.'];
        }
        $db = $minn->db;
        self::table($db);
        (new Quarter($minn))->migrate();
        $now = time();
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $id = self::id($minn);
        if ($id === 0) {
            // No password works: nobody signs in as it.
            $db->execute('INSERT INTO ' . $db->table('users') . " (user_login, user_pass, user_nicename, user_email, user_registered, display_name) VALUES (?, '!', ?, ?, ?, ?)", [self::LOGIN, self::LOGIN, self::LOGIN . '@groddle.invalid', $stamp, self::NAME]);
            $id = (int) $db->insertId();
            $meta = 'INSERT INTO ' . $db->table('usermeta') . ' (user_id, meta_key, meta_value) VALUES (?, ?, ?)';
            $db->execute($meta, [$id, $db->table('capabilities'), serialize(['subscriber' => true])]);
            $db->execute($meta, [$id, self::META, '1']);
            $db->execute('INSERT INTO ' . $db->table(Characters::TABLE) . ' (user_id, name, name_key, created_at) VALUES (?, ?, ?, ?)', [$id, self::NAME, strtolower(self::NAME), $stamp]);
        }
        $state = ['inventory' => (object) [], 'player' => ['currants' => self::CURRANTS, 'level' => 40], 'systems' => [
            'home' => ['owned' => true, 'style' => 'meadow'], 'quests' => ['active' => (object) [], 'completed' => []],
            'features' => ['homes' => (object) [], HomeSwap::SLICE => ['on' => true]],
        ]];
        $data = json_encode(['kind' => 'groddle-multiplayer', 'format' => 1, 'entries' => ['playerState' => json_encode($state)]], JSON_THROW_ON_ERROR);
        $saves = $db->table(MultiplayerSave::TABLE);
        $db->execute("INSERT INTO {$saves} (user_id, data, version, updated_at) VALUES (?, ?, 1, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), version = version + 1, updated_at = VALUES(updated_at)", [$id, $data, $stamp]);
        Ledger::atomically($db, static fn (): array => Ledger::fromSeams($minn)->lock($id, $now));
        $db->execute('UPDATE ' . $db->table(Ledger::TABLE) . ' SET currants = ? WHERE user_id = ?', [self::CURRANTS, $id]);
        $db->execute('INSERT IGNORE INTO ' . $db->table(Quarter::UNLOCKS) . ' (user_id, tier, slots, paid, op, unlocked_at) VALUES (?, 1, 1, 0, ?, ?), (?, 2, 2, 0, ?, ?)', [$id, 'pretend-1-' . $id, $stamp, $id, 'pretend-2-' . $id, $stamp]);
        $t = $db->table(Quarter::TABLE);
        foreach (self::shapes($gameDir) as [$kind, $street, $lots, $price]) {
            if ($db->value("SELECT 1 FROM {$t} WHERE user_id = ? AND kind = ? LIMIT 1", [$id, $kind]) !== null) {
                continue;
            }
            $held = array_map('intval', array_column($db->rows("SELECT lot FROM {$t} WHERE street = ?", [$street]), 'lot'));
            $free = array_values(array_diff($lots, $held));
            if ($free !== []) {
                $db->execute("INSERT IGNORE INTO {$t} (street, lot, user_id, kind, claimed_at, paid, room) VALUES (?, ?, ?, ?, ?, ?, ?)", [$street, $free[0], $id, $kind, $stamp, $price($free[0]), Quarter::roomFor([], $kind)]);
            }
        }
        return ['id' => $id, 'name' => self::NAME, 'homes' => array_map(static fn (array $h): string => "{$h['kind']} {$h['street']} {$h['lot']}", Quarter::holdingsOf($db, $id))];
    }

    /** One block of each kind that sells homes. @return list<array{0: string, 1: string, 2: list<int>, 3: callable(int): int}> */
    private static function shapes(string $gameDir): array
    {
        $out = [];
        foreach (glob($gameDir . '/assets/streets/G*.json') ?: [] as $file) {
            $raw = (string) file_get_contents($file);
            if (!str_contains($raw, '"quarter"')) {
                continue;
            }
            $street = json_decode($raw, true);
            $kind = Quarter::kindOf($street);
            $lots = Quarter::lotsOf($street);
            if ($kind === null || isset($out[$kind]) || $lots === [] || Quarter::soonOf($street) || Quarter::waits($street) || Quarter::priceOf($street, $lots[0]) === null) {
                continue;
            }
            $out[$kind] = [$kind, basename($file, '.json'), $lots, static fn (int $lot): int => (int) Quarter::priceOf($street, $lot)];
        }
        return array_values($out);
    }

    /** The offers' table from minn.json, where the site has not made it yet. */
    private static function table(Db $db): void
    {
        $lines = json_decode((string) file_get_contents(dirname(__DIR__) . '/minn.json'), true)['tables'][HomeSwap::TABLE];
        $db->execute('CREATE TABLE IF NOT EXISTS ' . $db->table(HomeSwap::TABLE) . ' (' . implode(', ', $lines) . ') DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci');
    }
}
