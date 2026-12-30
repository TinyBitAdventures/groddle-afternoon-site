<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
use Minn\Content\Site;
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
 * Trusted helpers and slow mode in the public channels (I922, Austin 2026-12-30: "A few Greeters you choose can
 * hide a line until you have looked, and slow a channel down for an hour. They cannot delete or ban.").
 *
 * An administrator chooses them in the console (Players, Greeters: Make a chat helper); only an opted-in greeter
 * can be one, and a helper who stops greeting or loses the badge helps no more until they greet again.
 *
 *   POST chat/channels/{global|help|trade}/lines/{lid}/hide          {"status":"hidden","lid","parent"}
 *        a line, or a thread reply, off everybody's screen until an administrator has looked. It goes the way an
 *        administrator's delete goes (ChatHistory::deleteAs), and a groddle_chat_held row says it only waits:
 *        nothing is lost, and Show again puts it back. Not a line of the team's; HIDES an hour.
 *   POST chat/channels/{global|help|trade}/slow {"on":true|false}    {"slow":{"global":<until ms>}}
 *        one line every 30 seconds from each player for an hour, or over now. The realtime server holds everybody
 *        to it but the team and the helpers (groddle-afternoon-server chat_slow.go), in the game and on the website.
 *   GET  admin/chat-helpers                                          {"greeters":[{"id","name","helper"}],"hidden":[Held],"slow":{}}
 *   POST admin/chat-helpers {"player":7,"on":true|false}
 *   POST admin/chat-hidden {"lid":…,"op":"show"|"delete"}            the administrator has looked
 *
 *   Held: {"lid","channel","reply","text","author":{id,name},"by":{id,name},"at","hiddenAt"}  (unix)
 *
 * Every press is a line in the Activity log (groddle_admin_actions: chat_hide, chat_slow, chat_helper, chat_look).
 */
final readonly class ChatHelpers
{
    public const TABLE = 'groddle_chat_helpers';
    public const HELD = 'groddle_chat_held';
    /** The channels that are slow now: {"global": until ms}. */
    public const SLOW_OPTION = 'groddle_chat_slow';
    public const SLOW_MS = 3_600_000;
    /** The lines a helper may hide in an hour. */
    public const HIDES = 10;

    private const ADMIN = 'manage_options';

    public function __construct(private Seams $minn)
    {
    }

    /** What a character may do here: 'team' an administrator, 'helper' a greeter chosen as one, '' neither. */
    public static function role(Db $db, int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        if (Capabilities::fromDb($db)->can($id, self::ADMIN)) {
            return 'team';
        }
        return $db->value('SELECT 1 FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ?', [$id]) !== null && Greeters::gr($db, $id) !== '' ? 'helper' : '';
    }

    /** The channels slow now, each with when it ends (ms). @return array<string, int> */
    public static function slow(Site $site, ?int $nowMs = null): array
    {
        $kept = json_decode((string) ($site->option(self::SLOW_OPTION) ?? ''), true);
        $now = $nowMs ?? Community::ms();
        $out = [];
        foreach (is_array($kept) ? $kept : [] as $key => $until) {
            if (isset(ChatHistory::CHANNELS[$key]) && is_int($until) && $until > $now) {
                $out[$key] = $until;
            }
        }
        return $out;
    }

    /** The same as the realtime server reads it, by room (chat_slow.go learn): "help:<ms>,newbie:<ms>". */
    public static function slowWords(Site $site): string
    {
        $out = [];
        foreach (self::slow($site) as $key => $until) {
            foreach (self::rooms($key) as $room) {
                $out[] = "{$room}:{$until}";
            }
        }
        return implode(',', $out);
    }

    #[Route(Method::Post, '/groddle/v1/chat/channels/{key:global|help|trade}/lines/{lid:[1-9][0-9]{0,18}}/hide', policy: new Policy(Access::SignedIn))]
    public function hide(Request $request, string $key, string $lid): Response
    {
        [$me, $role] = $this->helper();
        $db = $this->minn->db;
        $id = (int) $lid;
        $held = $db->table(self::HELD);
        $line = $db->row('SELECT author_id, deleted_ms FROM ' . $db->table(ChatHistory::LINES) . ' WHERE lid = ? AND room IN (?)', [$id, self::rooms($key)]);
        if ($line === null) {
            // The game's server hands its lines over every few seconds.
            throw new RestError('groddle_chat_no_line', 'That line is not there any more, or was said a moment ago. Try again in a few seconds.', 404);
        }
        if ((int) $line['deleted_ms'] > 0) {
            return self::private(['status' => 'hidden', 'lid' => $id, 'parent' => 0]);
        }
        if ((int) $line['author_id'] !== $me && Capabilities::fromDb($db)->can((int) $line['author_id'], self::ADMIN)) {
            throw new RestError('groddle_chat_helper', 'That line is the team\'s.', 403);
        }
        if ($role === 'helper' && (int) $db->value("SELECT COUNT(*) FROM {$held} WHERE by_user_id = ? AND at > ?", [$me, gmdate('Y-m-d H:i:s', time() - 3600)]) >= self::HIDES) {
            throw new RestError('groddle_chat_helper_slow', 'That is ' . self::HIDES . ' lines in an hour. Tell the team if there are more.', 429);
        }
        $done = (new ChatHistory($this->minn))->deleteAs($me, $this->nameOf($me), $key, $id);
        $db->execute("INSERT INTO {$held} (lid, channel, author_id, by_user_id, at, looked_at, looked_by, verdict) VALUES (?, ?, ?, ?, ?, NULL, 0, '')
            ON DUPLICATE KEY UPDATE by_user_id = VALUES(by_user_id), at = VALUES(at), looked_at = NULL, looked_by = 0, verdict = ''", [$id, $key, $done['author'], $me, gmdate('Y-m-d H:i:s')]);
        AdminConsole::recordAction($db, $me, $done['author'], 'chat_hide', ['where' => ChatHistory::CHANNELS[$key], 'lid' => $id], $done['live'] ? 'live' : 'down');
        return self::private(['status' => 'hidden', 'lid' => $id, 'parent' => $done['parent']]);
    }

    #[Route(Method::Post, '/groddle/v1/chat/channels/{key:global|help|trade}/slow', policy: new Policy(Access::SignedIn))]
    public function slowRoute(Request $request, string $key): Response
    {
        [$me] = $this->helper();
        $on = $request->json()['on'] ?? null;
        if (!is_bool($on)) {
            throw new RestError('groddle_chat_helper', 'Say whether the channel is slow (true or false).', 400);
        }
        $slow = self::slow($this->minn->site);
        if ($on === isset($slow[$key])) {
            return self::private(['slow' => (object) $slow]);
        }
        $until = $on ? Community::ms() + self::SLOW_MS : 0;
        $answer = (new RealtimeCall($this->minn))->post('chat_slow', ['rooms' => self::rooms($key), 'until' => $until, 'note' => true]);
        if (($answer['status'] ?? null) !== 'ok') {
            throw new RestError('groddle_chat_down', 'The game\'s chat is not answering. Try again in a moment.', 503);
        }
        unset($slow[$key]);
        if ($on) {
            $slow[$key] = $until;
        }
        $this->minn->site->setOption(self::SLOW_OPTION, (string) json_encode((object) $slow));
        AdminConsole::recordAction($this->minn->db, $me, $me, 'chat_slow', ['where' => ChatHistory::CHANNELS[$key], 'on' => $on], 'live');
        return self::private(['slow' => (object) $slow]);
    }

    #[Route(Method::Get, '/groddle/v1/admin/chat-helpers', policy: new Policy(Access::Cap, self::ADMIN))]
    public function console(Request $request): Response
    {
        $db = $this->minn->db;
        $chosen = array_map(static fn (array $r): int => (int) $r['user_id'], $db->rows('SELECT user_id FROM ' . $db->table(self::TABLE) . ' ORDER BY user_id'));
        $rows = $db->rows('SELECT h.lid, h.channel, h.author_id, h.by_user_id, h.at AS hidden_at, l.text, l.at_ms, l.parent_lid FROM ' . $db->table(self::HELD) . ' h JOIN ' . $db->table(ChatHistory::LINES) . ' l ON l.lid = h.lid WHERE h.looked_at IS NULL ORDER BY h.at LIMIT 200');
        $names = (new Characters($db))->namesOf([...$chosen, ...array_map(static fn (array $r): int => (int) $r['author_id'], $rows), ...array_map(static fn (array $r): int => (int) $r['by_user_id'], $rows)]);
        $who = static fn (int $id): array => ['id' => $id, 'name' => $names[$id] ?? Groups::UNNAMED_PLAYER];
        return self::private([
            'helpers' => array_map(static fn (int $id): array => $who($id) + ['greeting' => Greeters::gr($db, $id) !== ''], $chosen),
            'hidden' => array_map(static fn (array $r): array => [
                'lid' => (int) $r['lid'], 'channel' => ChatHistory::CHANNELS[$r['channel']] ?? '', 'reply' => (int) $r['parent_lid'] > 0, 'text' => (string) $r['text'],
                'author' => $who((int) $r['author_id']), 'by' => $who((int) $r['by_user_id']), 'at' => intdiv((int) $r['at_ms'], 1000), 'hiddenAt' => (int) strtotime($r['hidden_at'] . ' UTC'),
            ], $rows),
            'slow' => (object) self::slow($this->minn->site),
        ]);
    }

    #[Route(Method::Post, '/groddle/v1/admin/chat-helpers', policy: new Policy(Access::Cap, self::ADMIN))]
    public function choose(Request $request): Response
    {
        $admin = $this->minn->user() ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        $body = $request->json();
        $player = is_int($body['player'] ?? null) ? $body['player'] : 0;
        $on = $body['on'] ?? null;
        if ($player <= 0 || !is_bool($on)) {
            throw new RestError('groddle_chat_helper', 'Choose a greeter.', 400);
        }
        $db = $this->minn->db;
        if ($on && Greeters::gr($db, $player) === '') {
            throw new RestError('groddle_chat_helper', 'Only a player who greets now can be a chat helper.', 400);
        }
        $t = $db->table(self::TABLE);
        if ($on) {
            $db->execute("INSERT IGNORE INTO {$t} (user_id, by_user_id, created_at) VALUES (?, ?, ?)", [$player, $admin->id, gmdate('Y-m-d H:i:s')]);
        } else {
            $db->execute("DELETE FROM {$t} WHERE user_id = ?", [$player]);
        }
        $delivery = Greeters::notify($this->minn, $player); // their game asks again, and has the buttons or not
        $name = $this->nameOf($player);
        AdminConsole::recordAction($db, $admin->id, $player, 'chat_helper', ['on' => $on], $delivery);
        return self::private(['helper' => $on, 'text' => $on ? "{$name} can hide lines and slow a channel now." : "{$name} is no longer a chat helper."]);
    }

    #[Route(Method::Post, '/groddle/v1/admin/chat-hidden', policy: new Policy(Access::Cap, self::ADMIN))]
    public function look(Request $request): Response
    {
        $admin = $this->minn->user() ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        $body = $request->json();
        $lid = is_int($body['lid'] ?? null) ? $body['lid'] : 0;
        $op = $body['op'] ?? null;
        if ($lid <= 0 || ($op !== 'show' && $op !== 'delete')) {
            throw new RestError('groddle_chat_helper', 'Choose Show again or Delete.', 400);
        }
        $db = $this->minn->db;
        $lines = $db->table(ChatHistory::LINES);
        $held = $db->row('SELECT author_id FROM ' . $db->table(self::HELD) . ' WHERE lid = ? AND looked_at IS NULL', [$lid]);
        $line = $db->row("SELECT * FROM {$lines} WHERE lid = ?", [$lid]);
        if ($held === null || $line === null) {
            throw new RestError('groddle_chat_no_line', 'Somebody has already looked at that line.', 404);
        }
        $db->execute('UPDATE ' . $db->table(self::HELD) . ' SET looked_at = ?, looked_by = ?, verdict = ? WHERE lid = ?', [gmdate('Y-m-d H:i:s'), $admin->id, $op, $lid]);
        $delivery = 'live';
        if ($op === 'show') {
            $ms = Community::ms();
            $db->execute("UPDATE {$lines} SET deleted_ms = 0, deleted_by = 0, changed_ms = ? WHERE lid = ?", [$ms, $lid]);
            $parent = (int) $line['parent_lid'];
            if ($parent > 0) {
                $db->execute("UPDATE {$lines} SET changed_ms = ? WHERE lid = ?", [$ms, $parent]); // its count moved back
            } else {
                $answer = (new RealtimeCall($this->minn))->post('chat_restore', ['room' => (string) $line['room'], 'line' => [
                    'lid' => $lid, 'id' => (int) $line['author_id'], 'name' => $this->nameOf((int) $line['author_id'], (string) $line['name']), 'text' => (string) $line['text'],
                    'at' => (int) $line['at_ms'], 'web' => (int) $line['web'] === 1, 'edited' => (int) ($line['edited_ms'] ?? 0),
                ]]);
                $delivery = ($answer['status'] ?? null) === 'ok' ? 'live' : 'down';
            }
        } else {
            $db->execute("UPDATE {$lines} SET deleted_by = ? WHERE lid = ?", [$admin->id, $lid]);
        }
        AdminConsole::recordAction($db, $admin->id, (int) $line['author_id'], 'chat_look', ['op' => $op, 'lid' => $lid], $delivery);
        return self::private(['status' => $op === 'show' ? 'shown' : 'deleted', 'text' => $op === 'show' ? 'The line is back for whoever opens the chat next.' : 'The line stays away for good.']);
    }

    /** The caller, who may help here. @return array{0: int, 1: string} */
    private function helper(): array
    {
        $me = $this->minn->user()?->id ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        $role = self::role($this->minn->db, $me);
        if ($role === '' || AdminConsole::banned($this->minn->db, $me) !== null) {
            throw new RestError('groddle_chat_helper', 'Only the team and its chat helpers can do that.', 403);
        }
        return [$me, $role];
    }

    /** Live Help is two rooms to the realtime server. @return list<string> */
    private static function rooms(string $key): array
    {
        return $key === 'help' ? ['help', 'newbie'] : [$key];
    }

    private function nameOf(int $id, string $else = Groups::UNNAMED_PLAYER): string
    {
        return (new Characters($this->minn->db))->namesOf([$id])[$id] ?? $else;
    }

    /** @param array<string, mixed> $body */
    private static function private(array $body): Response
    {
        return Response::json($body)->withHeader('Cache-Control', 'private, no-store');
    }
}
