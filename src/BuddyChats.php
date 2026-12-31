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
 * Private chats of up to ten buddies (I1344, Austin 2026-12-30: "Pick them, name it if you like, leave when you
 * want. Private like IMs: nobody else reads it, me included").
 *
 *   POST   groddle/v1/buddy-chats               {people: [ids], name}   201 the groups list, "created": the chat's id
 *   POST   groddle/v1/buddy-chats/{id}/people   {people: [ids]}         more of your buddies
 *   PUT    groddle/v1/buddy-chats/{id}          {name}                  a name, or '' for none
 *   DELETE groddle/v1/buddy-chats/{id}/people                           you leave
 *
 * Each answers as GET groups does (Groups::answer), which carries the chats as "buddyChats" and signs their ids
 * into the watch token. An id is BASE + the row's: above every group's, so the realtime server (buddy_chats.go)
 * and ChatHistory give the chat a group's room, and with it lines, threads, edits, reactions and pins, while
 * nothing about groups (their list, halls, banks, search) ever meets one.
 *
 * Everybody in it may add their buddies and name it; nobody can put anybody else out. Only buddies who have you
 * as a buddy too can be added, so a stranger cannot pull a player into a chat. Who is added reads what was said
 * before, and the form says so. The last one out takes the chat and its lines with them.
 *
 * Private: ChatSearch never looks here, no administrator's page reads it (PlayerAudit leaves it out), the
 * server's chat log keeps none of it, and a report sends only the reported player's lines (ChatHistory::
 * groupReportSnapshot). A player whose IMs a moderator paused can neither start one nor write in one.
 */
final readonly class BuddyChats
{
    public const TABLE = 'groddle_buddy_chats';

    public const PEOPLE = 'groddle_buddy_chat_people';

    /** What an id is above (the server's buddyChatBase, the game's js/buddy-chats.js BUDDY_CHAT_BASE). */
    public const BASE = 1_000_000_000;

    /** The most in one, you too. */
    public const MOST = 10;

    /** The most a character is in. */
    public const CHATS_MAX = 20;

    public const NAME_MAX = 32;

    private const PER_HOUR = 30;

    public function __construct(private Seams $minn)
    {
    }

    public static function is(int $id): bool
    {
        return $id > self::BASE;
    }

    /** Whether a chat's room or key ('group:1000000012', 'group-1000000012') is one of these. */
    public static function isRoom(string $room): bool
    {
        return preg_match('/^group[:-]([1-9]\d{0,18})$/', $room, $m) === 1 && self::is((int) $m[1]);
    }

    /** What keeps these chats' lines out of a query on the kept lines. */
    public static function notThese(string $room = 'room'): string
    {
        return "({$room} NOT LIKE 'group:%' OR CAST(SUBSTRING({$room}, 7) AS UNSIGNED) <= " . self::BASE . ')';
    }

    public static function has(Db $db, int $id, int $me): bool
    {
        return self::is($id) && $db->value('SELECT 1 FROM ' . $db->table(self::PEOPLE) . ' WHERE chat_id = ? AND user_id = ?', [$id - self::BASE, $me]) !== null;
    }

    /** @return list<array{id: int, name: string, people: list<array{id: int, name: string}>}> the chats a player is in, oldest first */
    public static function of(Db $db, int $me): array
    {
        $p = $db->table(self::PEOPLE);
        $rows = $db->rows('SELECT c.id, c.name, o.user_id FROM ' . $db->table(self::TABLE) . " c JOIN {$p} m ON m.chat_id = c.id AND m.user_id = ? JOIN {$p} o ON o.chat_id = c.id ORDER BY c.id ASC, o.joined_at ASC, o.user_id ASC", [$me]);
        $names = (new Characters($db))->namesOf(array_values(array_unique(array_map(static fn (array $r): int => (int) $r['user_id'], $rows))));
        $out = [];
        foreach ($rows as $r) {
            $id = self::BASE + (int) $r['id'];
            $out[$id] ??= ['id' => $id, 'name' => (string) $r['name'], 'people' => []];
            if (isset($names[(int) $r['user_id']])) {
                $out[$id]['people'][] = ['id' => (int) $r['user_id'], 'name' => $names[(int) $r['user_id']]];
            }
        }
        return array_values($out);
    }

    /** What a chat is called for a player: its name, or who else is in it. @param array{name: string, people: list<array{id: int, name: string}>} $chat */
    public static function label(array $chat, int $me): string
    {
        $others = array_values(array_map(static fn (array $p): string => $p['name'], array_filter($chat['people'], static fn (array $p): bool => $p['id'] !== $me)));
        return $chat['name'] !== '' ? $chat['name'] : ($others === [] ? 'Just you' : implode(', ', $others));
    }

    #[Route(Method::Post, '/groddle/v1/buddy-chats', policy: new Policy(Access::SignedIn))]
    public function start(Request $request): Response
    {
        $me = $this->mayWrite();
        $db = $this->minn->db;
        $body = $request->json();
        $people = $this->buddies($body['people'] ?? null, $me);
        $name = self::name($body['name'] ?? '');
        if (count($people) >= self::MOST) {
            throw self::full();
        }
        $this->noBlocks([$me, ...$people]);
        $mine = self::of($db, $me);
        // The same buddies again, and no name: the chat you have with them.
        $same = [...$people, $me];
        sort($same);
        foreach ($name === '' ? $mine : [] as $c) {
            $ids = array_column($c['people'], 'id');
            sort($ids);
            if ($c['name'] === '' && $ids === $same) {
                return $this->list(['created' => $c['id']], 200);
            }
        }
        if (count($mine) >= self::CHATS_MAX) {
            throw new RestError('groddle_buddy_chat_many', 'You are in ' . self::CHATS_MAX . ' of these chats. Leave one first.', 409);
        }
        $this->paced($me);
        $now = gmdate('Y-m-d H:i:s');
        $db->execute('INSERT INTO ' . $db->table(self::TABLE) . ' (name, created_by, created_at) VALUES (?, ?, ?)', [$name, $me, $now]);
        $id = $db->insertId();
        foreach ([$me, ...$people] as $who) {
            $db->execute('INSERT IGNORE INTO ' . $db->table(self::PEOPLE) . ' (chat_id, user_id, added_by, joined_at) VALUES (?, ?, ?, ?)', [$id, $who, $me, $now]);
        }
        $this->tell($people, self::BASE + $id, 'new', $me);
        return $this->list(['created' => self::BASE + $id], 201);
    }

    #[Route(Method::Post, '/groddle/v1/buddy-chats/{id:[1-9]\d{9,18}}/people', policy: new Policy(Access::SignedIn))]
    public function add(Request $request, string $id): Response
    {
        $me = $this->mayWrite();
        $chat = $this->mine((int) $id, $me);
        $db = $this->minn->db;
        $in = array_column($chat['people'], 'id');
        $people = array_values(array_diff($this->buddies($request->json()['people'] ?? null, $me), $in));
        if ($people === []) {
            throw new RestError('groddle_buddy_chat_in', 'They are in this chat.', 409);
        }
        if (count($in) + count($people) > self::MOST) {
            throw self::full();
        }
        $this->noBlocks([...$in, ...$people]);
        $this->paced($me);
        foreach ($people as $who) {
            $db->execute('INSERT IGNORE INTO ' . $db->table(self::PEOPLE) . ' (chat_id, user_id, added_by, joined_at) VALUES (?, ?, ?, ?)', [$chat['id'] - self::BASE, $who, $me, gmdate('Y-m-d H:i:s')]);
        }
        $names = (new Characters($db))->namesOf([$me, ...$people]);
        $this->tell($people, $chat['id'], 'new', $me);
        $this->tell(array_values(array_diff($in, [$me])), $chat['id'], 'changed', $me, ($names[$me] ?? 'Someone') . ' added ' . self::listed(array_map(static fn (int $p): string => $names[$p] ?? 'someone', $people)) . '.');
        return $this->list([], 200);
    }

    #[Route(Method::Put, '/groddle/v1/buddy-chats/{id:[1-9]\d{9,18}}', policy: new Policy(Access::SignedIn))]
    public function rename(Request $request, string $id): Response
    {
        $me = $this->mayWrite();
        $chat = $this->mine((int) $id, $me);
        $name = self::name($request->json()['name'] ?? '');
        if ($name !== $chat['name']) {
            $this->paced($me);
            $db = $this->minn->db;
            $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET name = ? WHERE id = ?', [$name, $chat['id'] - self::BASE]);
            $by = (new Characters($db))->namesOf([$me])[$me] ?? 'Someone';
            $this->tell(array_values(array_diff(array_column($chat['people'], 'id'), [$me])), $chat['id'], 'changed', $me, $name === '' ? "{$by} took the chat's name off." : "{$by} named the chat {$name}.");
        }
        return $this->list([], 200);
    }

    #[Route(Method::Delete, '/groddle/v1/buddy-chats/{id:[1-9]\d{9,18}}/people', policy: new Policy(Access::SignedIn))]
    public function leave(Request $request, string $id): Response
    {
        $me = $this->minn->user()->id ?? 0;
        $chat = $this->mine((int) $id, $me);
        $db = $this->minn->db;
        $row = $chat['id'] - self::BASE;
        $db->execute('DELETE FROM ' . $db->table(self::PEOPLE) . ' WHERE chat_id = ? AND user_id = ?', [$row, $me]);
        $this->tell([$me], $chat['id'], 'out', $me);
        if ($db->value('SELECT 1 FROM ' . $db->table(self::PEOPLE) . ' WHERE chat_id = ? LIMIT 1', [$row]) === null) {
            $db->execute('DELETE FROM ' . $db->table(self::TABLE) . ' WHERE id = ?', [$row]);
            ChatHistory::forgetRoom($db, 'group:' . $chat['id']);
        } else {
            $by = (new Characters($db))->namesOf([$me])[$me] ?? 'Someone';
            $this->tell(array_values(array_diff(array_column($chat['people'], 'id'), [$me])), $chat['id'], 'changed', $me, "{$by} left the chat.");
        }
        return $this->list([], 200);
    }

    /** The caller's chat, or 404: what one is not in is not there. @return array{id: int, name: string, people: list<array{id: int, name: string}>} */
    private function mine(int $id, int $me): array
    {
        foreach ($me > 0 ? self::of($this->minn->db, $me) : [] as $c) {
            if ($c['id'] === $id) {
                return $c;
            }
        }
        throw new RestError('groddle_buddy_chat_gone', 'That chat is not there.', 404);
    }

    /** The ids asked for, each a buddy both ways, or a refusal that names who is not. @return list<int> */
    private function buddies(mixed $ids, int $me): array
    {
        $people = is_array($ids) ? array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => is_int($id) && $id > 0 && $id !== $me))) : [];
        if ($people === []) {
            throw new RestError('groddle_buddy_chat_nobody', 'Pick at least one buddy.', 400);
        }
        if (count($people) >= self::MOST) {
            throw self::full();
        }
        $db = $this->minn->db;
        $b = $db->table(Buddies::TABLE);
        $i = $db->table(Buddies::IGNORES);
        $ok = array_map(static fn (array $r): int => (int) $r['buddy_id'], $db->rows("SELECT m.buddy_id FROM {$b} m JOIN {$b} t ON t.user_id = m.buddy_id AND t.buddy_id = m.user_id
            WHERE m.user_id = ? AND m.buddy_id IN (?) AND NOT EXISTS (SELECT 1 FROM {$i} x WHERE (x.user_id = m.user_id AND x.ignored_id = m.buddy_id) OR (x.user_id = m.buddy_id AND x.ignored_id = m.user_id))", [$me, $people]));
        $ok = array_values(array_filter($ok, static fn (int $uid): bool => AdminConsole::banned($db, $uid) === null));
        $not = array_values(array_diff($people, $ok));
        if ($not !== []) {
            $who = (new Characters($db))->namesOf([$not[0]])[$not[0]] ?? 'That player';
            throw new RestError('groddle_buddy_chat_not_buddy', "{$who} has to be your buddy, and have you as theirs.", 403);
        }
        foreach ($people as $p) {
            if ((int) $db->value('SELECT COUNT(*) FROM ' . $db->table(self::PEOPLE) . ' WHERE user_id = ?', [$p]) >= self::CHATS_MAX) {
                $who = (new Characters($db))->namesOf([$p])[$p] ?? 'That player';
                throw new RestError('groddle_buddy_chat_theirs', "{$who} is in as many of these chats as there can be.", 409);
            }
        }
        return $people;
    }

    /**
     * Refuses when any two participants in the chat block each other in either direction, without revealing who.
     *
     * @param list<int> $members
     */
    private function noBlocks(array $members): void
    {
        $members = array_values(array_unique(array_filter($members, static fn (int $id): bool => $id > 0)));
        if (count($members) < 2) {
            return;
        }
        $db = $this->minn->db;
        $i = $db->table(Buddies::IGNORES);
        if ($db->value("SELECT 1 FROM {$i} WHERE user_id IN (?) AND ignored_id IN (?) AND user_id <> ignored_id LIMIT 1", [$members, $members]) !== null) {
            throw new RestError('groddle_buddy_chat_blocked', "One of those buddies can't be added to this chat.", 403);
        }
    }

    private function mayWrite(): int
    {
        $db = $this->minn->db;
        $me = $this->minn->user()->id ?? 0;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        if ($me <= 0 || $db->value('SELECT 1 FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$me]) === null) {
            throw new RestError('groddle_chat_not_player', 'Make a character in the game first.', 403);
        }
        if (Moderation::standing($db, $me)['im'] !== '') {
            throw new RestError('groddle_im_restricted', Moderation::IM_PAUSED, 403);
        }
        return $me;
    }

    private function paced(int $me): void
    {
        $throttle = new Throttle($this->minn->db, 'groddle-afternoon.buddy-chat', self::PER_HOUR, 3600);
        if ($throttle->retryAfter((string) $me) !== null || $throttle->hit((string) $me) > self::PER_HOUR) {
            throw new RestError('groddle_buddy_chat_slow', 'That is a lot of changes at once. Try again later.', 429);
        }
    }

    private static function full(): RestError
    {
        return new RestError('groddle_buddy_chat_full', 'A chat holds ten, you included.', 409);
    }

    private static function name(mixed $value): string
    {
        $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', is_string($value) ? mb_scrub($value, 'UTF-8') : ''));
        if (mb_strlen($name) > self::NAME_MAX) {
            throw new RestError('groddle_buddy_chat_name', 'A name is up to ' . self::NAME_MAX . ' letters.', 400);
        }
        if (WordFilter::has($name)) {
            throw new RestError('groddle_buddy_chat_name', WordFilter::NAME_REFUSED, 400);
        }
        return $name;
    }

    /** @param list<string> $names */
    private static function listed(array $names): string
    {
        $last = array_pop($names);
        return $names === [] ? (string) $last : implode(', ', $names) . ' and ' . $last;
    }

    /** @param list<int> $to */
    private function tell(array $to, int $chat, string $what, int $by, string $note = ''): void
    {
        if ($to === [] && $note === '') {
            return;
        }
        (new RealtimeCall($this->minn))->post('buddy_chat', ['to' => $to, 'chat' => $chat, 'what' => $what, 'by' => $by, 'name' => (new Characters($this->minn->db))->namesOf([$by])[$by] ?? '', 'note' => $note]);
    }

    /** @param array<string, mixed> $more */
    private function list(array $more, int $status): Response
    {
        return Response::json((new Groups($this->minn))->answer() + $more, $status)->withHeader('Cache-Control', 'private, no-store');
    }
}
