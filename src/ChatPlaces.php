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

/**
 * Where a player has read to in each channel and group chat (I1341, Austin 2026-12-30), so the game and
 * /chat/ count the same new lines after a reload, a night away or on another computer. IMs keep their own
 * marks (the realtime server's im_read).
 *
 *   GET groddle/v1/chat/places   {"places": {"global": {"lid": 1730000000123, "n": 12}, "group:5": {…}}}
 *
 * The chats are named as the game names them (help is Live Help, whichever of its two rooms the level
 * gives), only those the player may read, checked as each is asked for. n is the lines after the place that
 * the player would see: not their own, not by somebody they block, not deleted, not thread replies; it
 * stops at MOST. A chat with no place yet starts at its newest line, so nothing of the past counts as new.
 *
 * The places arrive in the realtime server's batches (ChatHistory::store, "read"), and only move forward.
 * They are the player's own: no route gives anybody else's.
 */
final readonly class ChatPlaces
{
    public const TABLE = 'groddle_chat_places';

    /** The count stops here (the badges say 99+). */
    public const MOST = 100;

    public function __construct(private Seams $minn)
    {
    }

    /** A player read a room to a line; 1 when it moved. Never back. */
    public static function keep(Db $db, int $player, string $room, int $lid): int
    {
        return min(1, $db->execute('INSERT INTO ' . $db->table(self::TABLE) . ' (user_id, room, lid) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE lid = GREATEST(lid, VALUES(lid))', [$player, $room, $lid]));
    }

    #[Route(Method::Get, '/groddle/v1/chat/places', policy: new Policy(Access::SignedIn))]
    public function all(Request $request): Response
    {
        $me = $this->minn->user()->id ?? 0;
        return Response::json(['places' => (object) $this->of($me)])->withHeader('Cache-Control', 'private, no-store');
    }

    /** @return array<string, array{lid: int, n: int}> by the game's name for the chat */
    public function of(int $me): array
    {
        $db = $this->minn->db;
        $history = new ChatHistory($this->minn);
        $rooms = [];
        foreach ($history->open($me) as $key => [, $room]) {
            $rooms[$key] = $room;
        }
        if ($rooms === []) {
            return [];
        }
        if (Greeters::gr($db, $me) !== '') {
            $rooms['greeters'] = 'greeters';
        }
        foreach ($history->groupChats($me) as [, $room]) {
            $rooms[$room] = $room;
        }
        $t = $db->table(ChatHistory::LINES);
        $at = [];
        foreach ($db->rows('SELECT room, lid FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ?', [$me]) as $r) {
            $at[(string) $r['room']] = (int) $r['lid'];
        }
        $blocked = array_map(static fn (array $r): int => (int) $r['ignored_id'], $db->rows('SELECT ignored_id FROM ' . $db->table(Buddies::IGNORES) . ' WHERE user_id = ?', [$me]));
        $skip = implode(',', [$me, ...$blocked]);
        $out = [];
        foreach ($rooms as $name => $room) {
            if (!isset($at[$room])) {
                $newest = (int) $db->value("SELECT MAX(lid) FROM {$t} WHERE room = ? AND parent_lid = 0", [$room]);
                self::keep($db, $me, $room, $newest);
                $out[$name] = ['lid' => $newest, 'n' => 0];
                continue;
            }
            $n = (int) $db->value("SELECT COUNT(*) FROM (SELECT l.lid FROM {$t} l JOIN " . $db->table('users') . " u ON u.ID = l.author_id WHERE l.room = ? AND l.parent_lid = 0 AND l.lid > ? AND l.deleted_ms = 0 AND l.author_id NOT IN ({$skip}) ORDER BY l.lid ASC LIMIT " . self::MOST . ') x', [$room, $at[$room]]);
            $out[$name] = ['lid' => $at[$room], 'n' => $n];
        }
        return $out;
    }
}
