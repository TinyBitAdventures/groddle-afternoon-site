<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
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
 * Pins and polls in chat (I1345, Austin 2026-12-30: "Pins by the team in channels and by officers in
 * groups. Polls by anybody in a group, and by the team in channels").
 *
 *   GET    groddle/v1/chat/channels/{key}/extras             {"pins": [Pin], "polls": [Poll], "can": {"pin", "poll"}}
 *   PUT    groddle/v1/chat/channels/{key}/pins/{lid}         {"pins": [Pin]}
 *   DELETE groddle/v1/chat/channels/{key}/pins/{lid}         {"pins": [Pin]}
 *   POST   groddle/v1/chat/channels/{key}/polls              {"q", "options": [2 to 6], "multi", "hours"}  201 {"line", "poll"}
 *   POST   groddle/v1/chat/channels/{key}/polls/{lid}/vote   {"choices": [0, 2]}   {"poll"}   [] takes the vote back
 *   POST   groddle/v1/chat/channels/{key}/polls/{lid}/close  {"poll"}
 *   Pin:  {"lid", "id", "name", "text", "at", "by"}
 *   Poll: {"lid", "id", "q", "options": [text], "n": [votes], "voters", "multi", "closes": ms, "closed": bool, "mine": [choice]|absent}
 *
 * key is the chat as ChatHistory names it. Who may read a chat may see both and vote; a player who may not
 * gets 403, as reading it does. Pins are kept lines (a deleted one is gone from here too), the newest
 * PINS_MAX. A poll is a line of the chat like any other, said through the same door (its limits, its
 * silences, its filter), so reporting, deleting and purging it work as for a line and an older game shows
 * its words; what is kept here is the question and the votes. Votes are counted, never shown by name.
 *
 * A change is told to everybody who has the chat open (groddle-afternoon-server chat_tell.go: chat_pins,
 * chat_poll).
 */
final readonly class ChatExtras
{
    public const PINS = 'groddle_chat_pins';
    public const POLLS = 'groddle_chat_polls';
    public const PICKS = 'groddle_chat_poll_picks';

    public const PINS_MAX = 5;

    public const QUESTION_MAX = 160;
    public const OPTION_MAX = 60;
    public const OPTIONS_MIN = 2;
    public const OPTIONS_MAX = 6;
    /** How long a poll may stay open, in hours. */
    public const HOURS = [1, 24, 72, 168];
    /** The polls a chat shows: open ones and those closed in the last days. */
    public const SHOWN = 30;

    /** Polls one player may start in an hour, and votes (changed ones count) in a minute. */
    public const POLL_LIMIT = 3;
    public const VOTE_LIMIT = 30;

    private const KEY = '{key:global|help|trade|group-[1-9][0-9]{0,18}}';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/chat/channels/' . self::KEY . '/extras', policy: new Policy(Access::SignedIn))]
    public function all(Request $request, string $key): Response
    {
        [$me, $rooms] = $this->reader($key);
        $lead = $this->leads($me, $key);
        $blocked = $this->blocked($me);
        $open = static fn (array $x): bool => !isset($blocked[$x['id']]);
        return self::private(Response::json([
            'pins' => array_values(array_filter($this->pins($key, $rooms), $open)),
            'polls' => array_values(array_filter($this->polls($rooms, $me), $open)),
            'can' => ['pin' => $lead, 'poll' => $lead || str_starts_with($key, 'group-')],
        ]));
    }

    #[Route(Method::Put, '/groddle/v1/chat/channels/' . self::KEY . '/pins/{lid:[1-9][0-9]{0,18}}', policy: new Policy(Access::SignedIn))]
    public function pin(Request $request, string $key, string $lid): Response
    {
        [$me, $rooms] = $this->reader($key);
        $this->mustLead($me, $key);
        $db = $this->minn->db;
        $line = $db->value('SELECT lid FROM ' . $db->table(ChatHistory::LINES) . ' WHERE lid = ? AND room IN (?) AND deleted_ms = 0', [(int) $lid, $rooms]);
        if ($line === null) {
            throw new RestError('groddle_chat_no_line', 'That line can\'t be pinned yet. Try again in a moment.', 404);
        }
        $db->execute('INSERT IGNORE INTO ' . $db->table(self::PINS) . ' (chat, lid, pinned_by, pinned_ms) VALUES (?, ?, ?, ?)', [$key, (int) $lid, $me, Community::ms()]);
        // The oldest makes room.
        $kept = array_map(static fn (array $r): int => (int) $r['lid'], $db->rows('SELECT lid FROM ' . $db->table(self::PINS) . ' WHERE chat = ? ORDER BY pinned_ms DESC, lid DESC LIMIT ' . self::PINS_MAX, [$key]));
        $db->execute('DELETE FROM ' . $db->table(self::PINS) . ' WHERE chat = ? AND lid NOT IN (?)', [$key, $kept]);
        return $this->tellPins($key, $rooms);
    }

    #[Route(Method::Delete, '/groddle/v1/chat/channels/' . self::KEY . '/pins/{lid:[1-9][0-9]{0,18}}', policy: new Policy(Access::SignedIn))]
    public function unpin(Request $request, string $key, string $lid): Response
    {
        [$me, $rooms] = $this->reader($key);
        $this->mustLead($me, $key);
        $db = $this->minn->db;
        $db->execute('DELETE FROM ' . $db->table(self::PINS) . ' WHERE chat = ? AND lid = ?', [$key, (int) $lid]);
        return $this->tellPins($key, $rooms);
    }

    #[Route(Method::Post, '/groddle/v1/chat/channels/' . self::KEY . '/polls', policy: new Policy(Access::SignedIn))]
    public function start(Request $request, string $key): Response
    {
        [$me] = $this->reader($key);
        $db = $this->minn->db;
        if (!str_starts_with($key, 'group-')) {
            $this->mustLead($me, $key);
        }
        $body = $request->json();
        $q = self::line($body['q'] ?? null, self::QUESTION_MAX);
        $options = is_array($body['options'] ?? null) ? array_map(static fn (mixed $o): string => self::line($o, self::OPTION_MAX), array_slice($body['options'], 0, self::OPTIONS_MAX + 1)) : [];
        $options = array_values(array_filter($options, static fn (string $o): bool => $o !== ''));
        if ($q === '') {
            throw new RestError('groddle_poll_blank', 'Write the question first.', 400);
        }
        if (count($options) < self::OPTIONS_MIN || count($options) > self::OPTIONS_MAX || count(array_unique(array_map(mb_strtolower(...), $options))) !== count($options)) {
            throw new RestError('groddle_poll_options', 'A poll needs ' . self::OPTIONS_MIN . ' to ' . self::OPTIONS_MAX . ' answers, each one different.', 400);
        }
        $hours = $body['hours'] ?? 24;
        if (!in_array($hours, self::HOURS, true)) {
            throw new RestError('groddle_poll_hours', 'Pick how long the poll stays open.', 400);
        }
        $throttle = new Throttle($db, 'groddle-afternoon.chat-polls', self::POLL_LIMIT, 3600);
        if ($throttle->retryAfter((string) $me) !== null) {
            throw new RestError('groddle_poll_slow', 'You have started ' . self::POLL_LIMIT . ' polls in the last hour. Wait a while before the next one.', 429);
        }
        $text = "Poll: {$q}\n" . implode("\n", array_map(static fn (int $i, string $o): string => ($i + 1) . ". {$o}", array_keys($options), $options));
        $sent = (new ChatHistory($this->minn))->sayLine($me, $key, $text);
        $throttle->hit((string) $me);
        $now = Community::ms();
        $room = (new ChatHistory($this->minn))->readable($me, $key);
        $db->execute('INSERT IGNORE INTO ' . $db->table(self::POLLS) . ' (lid, room, author_id, question, options_json, multi, created_ms, closes_ms) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
            $sent['lid'], $room, $me, $q, (string) json_encode($options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ($body['multi'] ?? false) === true ? 1 : 0, $now, $now + $hours * 3_600_000,
        ]);
        return self::private(Response::json(['line' => $sent, 'poll' => $this->tellPoll($sent['lid'], $me)], 201));
    }

    #[Route(Method::Post, '/groddle/v1/chat/channels/' . self::KEY . '/polls/{lid:[1-9][0-9]{0,18}}/vote', policy: new Policy(Access::SignedIn))]
    public function vote(Request $request, string $key, string $lid): Response
    {
        [$me, $rooms] = $this->reader($key);
        $poll = $this->openPoll($lid, $rooms);
        $choices = $request->json()['choices'] ?? null;
        $n = count(self::options($poll));
        if (!is_array($choices) || count($choices) > $n || array_filter($choices, static fn (mixed $c): bool => !is_int($c) || $c < 0 || $c >= $n) !== [] || ((int) $poll['multi'] === 0 && count($choices) > 1)) {
            throw new RestError('groddle_poll_choice', 'Pick one of the answers.', 400);
        }
        $db = $this->minn->db;
        $throttle = new Throttle($db, 'groddle-afternoon.chat-votes', self::VOTE_LIMIT, 60);
        if ($throttle->retryAfter((string) $me) !== null || $throttle->hit((string) $me) > self::VOTE_LIMIT) {
            throw new RestError('groddle_chat_slow', 'Slow down a little.', 429);
        }
        $db->transaction(function () use ($db, $lid, $me, $choices): void {
            $db->execute('DELETE FROM ' . $db->table(self::PICKS) . ' WHERE lid = ? AND user_id = ?', [(int) $lid, $me]);
            foreach (array_unique($choices) as $c) {
                $db->execute('INSERT IGNORE INTO ' . $db->table(self::PICKS) . ' (lid, user_id, choice) VALUES (?, ?, ?)', [(int) $lid, $me, $c]);
            }
        });
        return self::private(Response::json(['poll' => $this->tellPoll((int) $lid, $me)]));
    }

    #[Route(Method::Post, '/groddle/v1/chat/channels/' . self::KEY . '/polls/{lid:[1-9][0-9]{0,18}}/close', policy: new Policy(Access::SignedIn))]
    public function close(Request $request, string $key, string $lid): Response
    {
        [$me, $rooms] = $this->reader($key);
        $poll = $this->openPoll($lid, $rooms);
        if ((int) $poll['author_id'] !== $me && !$this->leads($me, $key)) {
            throw new RestError('groddle_poll_not_yours', 'Only the player who started the poll, or an officer, can close it.', 403);
        }
        $db = $this->minn->db;
        $db->execute('UPDATE ' . $db->table(self::POLLS) . ' SET closes_ms = ? WHERE lid = ? AND closes_ms > ?', [Community::ms(), (int) $lid, Community::ms()]);
        return self::private(Response::json(['poll' => $this->tellPoll((int) $lid, $me)]));
    }

    /** Whether a line is a poll: its words can't be edited once people vote on them (ChatHistory::editLine). */
    public static function isPoll(Db $db, int $lid): bool
    {
        return $db->value('SELECT 1 FROM ' . $db->table(self::POLLS) . ' WHERE lid = ?', [$lid]) !== null;
    }

    // —— The parts ——

    /** The caller and the rooms the chat's lines are in, or a refusal. Live Help is two (channels.go). @return array{0: int, 1: list<string>} */
    private function reader(string $key): array
    {
        $db = $this->minn->db;
        $me = $this->minn->user()->id ?? 0;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $room = $me > 0 ? (new ChatHistory($this->minn))->readable($me, $key) : null;
        if ($room === null || $db->value('SELECT 1 FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$me]) === null) {
            throw new RestError('groddle_chat_closed', 'That chat is not open to you.', 403);
        }
        return [$me, $key === 'help' ? ['help', 'newbie'] : [$room]];
    }

    /** Whether they look after this chat: the team in a channel, the administrator and the officers in a group. */
    private function leads(int $me, string $key): bool
    {
        $db = $this->minn->db;
        if (BuddyChats::isRoom($key)) {
            return true; // a few buddies: everybody in it
        }
        if (preg_match('/^group-(\d+)$/', $key, $m) === 1) {
            return $db->value('SELECT 1 FROM ' . $db->table(Groups::MEMBERS) . " WHERE group_id = ? AND user_id = ? AND role IN ('admin', 'officer')", [(int) $m[1], $me]) !== null;
        }
        return Capabilities::fromDb($db)->can($me, 'manage_options');
    }

    private function mustLead(int $me, string $key): void
    {
        if (!$this->leads($me, $key)) {
            throw new RestError('groddle_chat_not_lead', str_starts_with($key, 'group-') ? 'Only the group\'s administrator and officers can pin lines.' : 'Only the team can do that here.', 403);
        }
    }

    /** @return array<int, true> the players the reader blocks */
    private function blocked(int $me): array
    {
        $db = $this->minn->db;
        return array_fill_keys(array_map(static fn (array $r): int => (int) $r['ignored_id'], $db->rows('SELECT ignored_id FROM ' . $db->table(Buddies::IGNORES) . ' WHERE user_id = ?', [$me])), true);
    }

    /** One plain, filtered line. */
    private static function line(mixed $s, int $max): string
    {
        return is_string($s) ? mb_substr(trim(WordFilter::text(mb_substr(trim(preg_replace('/[\p{C}\s]+/u', ' ', WordFilter::untag($s)) ?? ''), 0, $max))), 0, $max) : '';
    }

    /** @param list<string> $rooms @return list<array<string, mixed>> newest pin first */
    private function pins(string $key, array $rooms): array
    {
        $db = $this->minn->db;
        $rows = $db->rows('SELECT p.pinned_by, l.lid, l.author_id, l.name, l.text, l.at_ms FROM ' . $db->table(self::PINS) . ' p JOIN ' . $db->table(ChatHistory::LINES) . ' l ON l.lid = p.lid WHERE p.chat = ? AND l.room IN (?) AND l.deleted_ms = 0 ORDER BY p.pinned_ms DESC, p.lid DESC LIMIT ' . self::PINS_MAX, [$key, $rooms]);
        $names = $rows === [] ? [] : (new Characters($db))->namesOf(array_values(array_unique(array_merge(...array_map(static fn (array $r): array => [(int) $r['author_id'], (int) $r['pinned_by']], $rows)))));
        return array_map(static fn (array $r): array => [
            'lid' => (int) $r['lid'], 'id' => (int) $r['author_id'], 'name' => $names[(int) $r['author_id']] ?? (string) $r['name'], 'text' => (string) $r['text'], 'at' => (int) $r['at_ms'], 'by' => $names[(int) $r['pinned_by']] ?? '',
        ], $rows);
    }

    /** @param list<string> $rooms @return list<array<string, mixed>> newest first */
    private function polls(array $rooms, int $me, int $lid = 0): array
    {
        $db = $this->minn->db;
        $rows = $db->rows('SELECT p.* FROM ' . $db->table(self::POLLS) . ' p LEFT JOIN ' . $db->table(ChatHistory::LINES) . ' l ON l.lid = p.lid WHERE ' . ($lid > 0 ? 'p.lid = ?' : 'p.room IN (?)') . ' AND COALESCE(l.deleted_ms, 0) = 0 ORDER BY p.lid DESC LIMIT ' . self::SHOWN, [$lid > 0 ? $lid : $rooms]);
        if ($rows === []) {
            return [];
        }
        $lids = array_map(static fn (array $r): int => (int) $r['lid'], $rows);
        [$n, $voters, $mine] = [[], [], []];
        foreach ($db->rows('SELECT lid, choice, COUNT(*) AS n FROM ' . $db->table(self::PICKS) . ' WHERE lid IN (?) GROUP BY lid, choice', [$lids]) as $r) {
            $n[(int) $r['lid']][(int) $r['choice']] = (int) $r['n'];
        }
        foreach ($db->rows('SELECT lid, COUNT(DISTINCT user_id) AS n FROM ' . $db->table(self::PICKS) . ' WHERE lid IN (?) GROUP BY lid', [$lids]) as $r) {
            $voters[(int) $r['lid']] = (int) $r['n'];
        }
        foreach ($db->rows('SELECT lid, choice FROM ' . $db->table(self::PICKS) . ' WHERE lid IN (?) AND user_id = ? ORDER BY choice ASC', [$lids, $me]) as $r) {
            $mine[(int) $r['lid']][] = (int) $r['choice'];
        }
        $now = Community::ms();
        return array_map(static function (array $r) use ($n, $voters, $mine, $now): array {
            $id = (int) $r['lid'];
            $options = self::options($r);
            return [
                'lid' => $id, 'id' => (int) $r['author_id'], 'q' => (string) $r['question'], 'options' => $options,
                'n' => array_map(static fn (int $i): int => $n[$id][$i] ?? 0, array_keys($options)), 'voters' => $voters[$id] ?? 0,
                'multi' => (int) $r['multi'] === 1, 'closes' => (int) $r['closes_ms'], 'closed' => (int) $r['closes_ms'] <= $now, 'mine' => $mine[$id] ?? [],
            ];
        }, $rows);
    }

    /** @param array<string, mixed> $poll @return list<string> */
    private static function options(array $poll): array
    {
        $o = json_decode((string) $poll['options_json'], true);
        return is_array($o) ? array_values(array_map(strval(...), $o)) : [];
    }

    /** A poll that takes votes, or a refusal. @param list<string> $rooms @return array<string, mixed> */
    private function openPoll(string $lid, array $rooms): array
    {
        $db = $this->minn->db;
        $p = $db->row('SELECT p.*, l.deleted_ms FROM ' . $db->table(self::POLLS) . ' p LEFT JOIN ' . $db->table(ChatHistory::LINES) . ' l ON l.lid = p.lid WHERE p.lid = ? AND p.room IN (?)', [(int) $lid, $rooms]);
        if ($p === null || (int) ($p['deleted_ms'] ?? 0) > 0) {
            throw new RestError('groddle_poll_gone', 'That poll is not there any more.', 404);
        }
        if ((int) $p['closes_ms'] <= Community::ms()) {
            throw new RestError('groddle_poll_closed', 'That poll has closed.', 409);
        }
        return $p;
    }

    /** @param list<string> $rooms */
    private function tellPins(string $key, array $rooms): Response
    {
        $pins = $this->pins($key, $rooms);
        (new RealtimeCall($this->minn))->post('chat_tell', ['rooms' => $rooms, 't' => 'chat_pins', 'by' => 0, 'body' => ['pins' => $pins]]);
        return self::private(Response::json(['pins' => $pins]));
    }

    /** The poll now, for the caller; everybody else hears it without anybody's own choice. @return array<string, mixed> */
    private function tellPoll(int $lid, int $me): array
    {
        $db = $this->minn->db;
        $poll = $this->polls([], $me, $lid)[0] ?? [];
        $room = (string) $db->value('SELECT room FROM ' . $db->table(self::POLLS) . ' WHERE lid = ?', [$lid]);
        (new RealtimeCall($this->minn))->post('chat_tell', ['rooms' => [$room], 't' => 'chat_poll', 'by' => (int) ($poll['id'] ?? 0), 'body' => ['poll' => array_diff_key($poll, ['mine' => 1])]]);
        return $poll;
    }

    private static function private(Response $r): Response
    {
        return $r->withHeader('Cache-Control', 'private, no-store');
    }
}
