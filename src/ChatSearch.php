<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Html;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * Search what was said in chat (I1342, Austin 2026-12-30): the lines of the game's channels and of the
 * reader's own groups, by word, by player and by day, newest first. Beside the boards' search (I957):
 *
 *   /chat/search/?in=chat&q=&who=&c=&from=&to=&page=   the page (CommunityPages::search hands over to page())
 *   /chat/search/?in=chat&c=global&at=<line>           what was said around one of its lines
 *   GET groddle/v1/chat/search?q=&c=&who=&from=&to=    the same for the game's chat
 *
 * What it can reach, and nothing else: the kept lines of channels and groups (ChatHistory::LINES), in the
 * rooms ChatHistory gives this reader now (open(): Global, Live Help, Trade with its upgrade; groupChats():
 * the groups they are a member of at this moment). Private messages are another table, which this file
 * never names (tests/chat-search-i1342.test.js); Local and party chat are not kept at all. An administrator
 * gets no more than any player: only the groups they are in themselves.
 *
 * Left out: deleted and removed lines, replies under one, lines (and replies under lines) by anyone the
 * reader blocks, and lines by accounts that are gone. Signed-in players only; LIMIT searches a minute;
 * never kept by a cache or indexed. What was looked for is not kept.
 *
 * Lines are kept for good since the first of them (November 2026): the page says since when (oldest()).
 */
final readonly class ChatSearch
{
    public const PER_PAGE = 25;
    /** The most a search finds. */
    public const FOUND_MAX = 200;
    /** Searches one player may make in WINDOW seconds. */
    public const LIMIT = 20;
    public const WINDOW = 60;
    /** Lines shown before and after one (around()). */
    public const AROUND = 12;
    /** Players a part of a name may stand for. */
    private const WHO_MAX = 30;

    public const COPY = [
        'title' => 'Search the chat',
        'about' => 'Finds what was said in the channels and in your groups. Private messages are never searched.',
        'signedOut' => 'Sign in to search the chat.',
        'short' => 'Type three letters or more, or a player\'s name.',
        'none' => 'Nobody said that where you looked. Try fewer words, or other days.',
        'who' => 'No player has that name.',
        'closed' => 'That chat is not open to you.',
        'gone' => 'That line is not there any more.',
        'slow' => 'That is a lot of searches at once. Wait a minute, then try again.',
    ];

    public function __construct(private Seams $minn)
    {
    }

    /** The chats this reader may search now, by the website's key: [name, room]. @return array<string, array{0: string, 1: string}> */
    public function rooms(int $me): array
    {
        $history = new ChatHistory($this->minn);
        $out = $history->open($me);
        foreach ($out === [] ? [] : $history->groupChats($me, false) as $id => $chat) {
            $out['group-' . $id] = $chat;
        }
        return $out;
    }

    /**
     * What was asked, cleaned: the words, a part of a player's name, one chat ('' all), and the days
     * (UTC) as milliseconds, the first included and the last up to its end.
     *
     * @return array{q: string, words: list<string>, who: string, c: string, from: string, to: string, since: ?int, until: ?int, page: int}
     */
    public static function asked(Request $request): array
    {
        $q = CommunitySearch::query($request->query('q'));
        $who = mb_substr(CommunitySearch::query($request->query('who')), 0, 32);
        $c = $request->query('c');
        [$from, $since] = self::day($request->query('from'));
        [$to, $until] = self::day($request->query('to'));
        return [
            'q' => $q,
            'words' => CommunitySearch::words($q),
            'who' => $who,
            // Anything else than a chat's key names no chat, never all of them.
            'c' => $c === null || $c === '' ? '' : (is_string($c) && preg_match('/^[a-z]+(?:-[1-9]\d{0,18})?$/', $c) === 1 ? $c : '-'),
            'from' => $from,
            'to' => $to,
            'since' => $since,
            'until' => $until === null ? null : $until + 86_400_000,
            'page' => max(1, (int) (is_string($request->query('page')) ? $request->query('page') : '1')),
        ];
    }

    /** A day as a date field gives it, and its start in milliseconds; ['', null] for anything else. @return array{0: string, 1: ?int} */
    private static function day(mixed $d): array
    {
        if (!is_string($d) || preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/', $d, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return ['', null];
        }
        return [$d, gmmktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]) * 1000];
    }

    /** Whether there is enough to look for: words that come to three letters, or a name. A day alone is not a search. */
    public static function enough(array $ask): bool
    {
        return $ask['words'] !== [] || ($ask['q'] === '' && mb_strlen($ask['who']) >= 2);
    }

    /** Whether this player has searched too often; counts this search when not. */
    public function refused(int $me, ?int $now = null): bool
    {
        $throttle = new Throttle($this->minn->db, 'groddle-afternoon.chat-search', self::LIMIT, self::WINDOW);
        return $throttle->retryAfter((string) $me, $now) !== null || $throttle->hit((string) $me, $now) > self::LIMIT;
    }

    /**
     * A page of the lines that have every word, by the player and in the days asked for. 'why' says why
     * there are none ('none', 'who', 'closed'), else ''.
     *
     * @param array<string, mixed> $ask asked()
     * @return array{lines: list<array<string, mixed>>, total: int, more: bool, page: int, pages: int, why: string}
     */
    public function find(int $me, array $ask): array
    {
        $none = static fn (string $why): array => ['lines' => [], 'total' => 0, 'more' => false, 'page' => 1, 'pages' => 1, 'why' => $why];
        $rooms = $this->rooms($me);
        if ($ask['c'] !== '') {
            $rooms = array_intersect_key($rooms, [$ask['c'] => true]);
        }
        if ($rooms === [] || !self::enough($ask)) {
            return $none($rooms === [] ? 'closed' : 'short');
        }
        $db = $this->minn->db;
        [$from, $args] = $this->readable($me, $rooms);
        if ($ask['who'] !== '') {
            $by = $this->who($ask['who']);
            if ($by === []) {
                return $none('who');
            }
            $from .= ' AND l.author_id IN (?)';
            $args[] = $by;
        }
        foreach ($ask['words'] as $w) {
            $from .= ' AND l.text LIKE ?';
            $args[] = '%' . addcslashes($w, '%_\\') . '%';
        }
        foreach ([['>=', $ask['since']], ['<', $ask['until']]] as [$is, $at]) {
            if ($at !== null) {
                $from .= " AND l.at_ms {$is} ?";
                $args[] = $at;
            }
        }
        $rows = $db->rows("SELECT l.* {$from} ORDER BY l.at_ms DESC, l.lid DESC LIMIT " . (self::FOUND_MAX + 1), $args);
        if ($rows === []) {
            return $none('none');
        }
        $more = count($rows) > self::FOUND_MAX;
        $total = min(count($rows), self::FOUND_MAX);
        $pages = (int) ceil($total / self::PER_PAGE);
        $page = min($ask['page'], $pages);
        $rows = array_slice($rows, ($page - 1) * self::PER_PAGE, min(self::PER_PAGE, $total - ($page - 1) * self::PER_PAGE));
        return ['lines' => $this->out($rows, $rooms), 'total' => $total, 'more' => $more, 'page' => $page, 'pages' => $pages, 'why' => ''];
    }

    /**
     * The lines around one, oldest first: in its chat, or, for a reply, its thread. Null when it is not
     * one this reader may read now (deleted, in a group they have left, by somebody they block).
     *
     * @return array{lines: list<array<string, mixed>>, chat: string, key: string, thread: bool}|null
     */
    public function around(int $me, int $lid): ?array
    {
        $rooms = $this->rooms($me);
        if ($rooms === [] || $lid <= 0) {
            return null;
        }
        $db = $this->minn->db;
        [$from, $args] = $this->readable($me, $rooms);
        $line = $db->row("SELECT l.* {$from} AND l.lid = ?", [...$args, $lid]);
        if ($line === null) {
            return null;
        }
        $parent = (int) $line['parent_lid'];
        $where = $parent > 0 ? ' AND (l.parent_lid = ? OR l.lid = ?)' : ' AND l.parent_lid = ? AND l.room = ?';
        $in = $parent > 0 ? [$parent, $parent] : [0, (string) $line['room']];
        $older = $db->rows("SELECT l.* {$from}{$where} AND l.lid < ? ORDER BY l.lid DESC LIMIT " . self::AROUND, [...$args, ...$in, $lid]);
        $newer = $db->rows("SELECT l.* {$from}{$where} AND l.lid > ? ORDER BY l.lid ASC LIMIT " . self::AROUND, [...$args, ...$in, $lid]);
        $lines = $this->out([...array_reverse($older), $line, ...$newer], $rooms);
        $mine = $lines[count($older)];
        return ['lines' => $lines, 'chat' => $mine['chat'], 'key' => $mine['key'], 'thread' => $parent > 0];
    }

    /** The first day there is a line of in these chats (ms), or null. */
    public function oldest(int $me): ?int
    {
        $rooms = array_column($this->rooms($me), 1);
        $at = $rooms === [] ? null : $this->minn->db->value('SELECT MIN(at_ms) FROM ' . $this->minn->db->table(ChatHistory::LINES) . ' WHERE room IN (?)', [$rooms]);
        return $at === null ? null : (int) $at;
    }

    /** FROM and WHERE of every line of these rooms the reader may read, and its arguments. @param array<string, array{0: string, 1: string}> $rooms @return array{0: string, 1: list<mixed>} */
    private function readable(int $me, array $rooms): array
    {
        $db = $this->minn->db;
        $t = $db->table(ChatHistory::LINES);
        $sql = "FROM {$t} l JOIN {$db->table('users')} u ON u.ID = l.author_id LEFT JOIN {$t} p ON l.parent_lid > 0 AND p.lid = l.parent_lid"
            . ' WHERE l.room IN (?) AND l.deleted_ms = 0 AND (l.parent_lid = 0 OR p.deleted_ms = 0)';
        $args = [array_values(array_column($rooms, 1))];
        $blocks = array_map('intval', array_column($db->rows('SELECT ignored_id FROM ' . $db->table(Buddies::IGNORES) . ' WHERE user_id = ?', [$me]), 'ignored_id'));
        if ($blocks !== []) {
            $sql .= ' AND l.author_id NOT IN (?) AND (l.parent_lid = 0 OR p.author_id NOT IN (?))';
            array_push($args, $blocks, $blocks);
        }
        return [$sql, $args];
    }

    /** The players a name stands for: the one who has it, else those it is a part of. @return list<int> */
    private function who(string $name): array
    {
        $db = $this->minn->db;
        $t = $db->table(Characters::TABLE);
        $exact = $db->rows("SELECT user_id FROM {$t} WHERE name = ? LIMIT 1", [$name]);
        $rows = $exact !== [] ? $exact : $db->rows("SELECT user_id FROM {$t} WHERE name LIKE ? ORDER BY name LIMIT " . self::WHO_MAX, ['%' . addcslashes($name, '%_\\') . '%']);
        return array_map('intval', array_column($rows, 'user_id'));
    }

    /** Lines as they are shown: the writer's name now, which chat. @param list<array<string, mixed>> $rows @param array<string, array{0: string, 1: string}> $rooms @return list<array<string, mixed>> */
    private function out(array $rows, array $rooms): array
    {
        $ids = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['author_id'], $rows)));
        $names = $ids === [] ? [] : (new Characters($this->minn->db))->namesOf($ids);
        $of = [];
        foreach ($rooms as $key => [$label, $room]) {
            $of[$room] = [$key, $label];
        }
        return array_map(static fn (array $r): array => [
            'lid' => (int) $r['lid'],
            'parent' => (int) $r['parent_lid'],
            'id' => (int) $r['author_id'],
            'name' => $names[(int) $r['author_id']] ?? (string) $r['name'],
            'text' => (string) $r['text'],
            'at' => (int) $r['at_ms'],
            'web' => (int) $r['web'] === 1,
            'key' => $of[(string) $r['room']][0],
            'chat' => $of[(string) $r['room']][1],
        ], $rows);
    }

    // —— The game's chat ——

    #[Route(Method::Get, '/groddle/v1/chat/search', policy: new Policy(Access::SignedIn))]
    public function search(Request $request): Response
    {
        $me = $this->minn->user()?->id ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        $ask = self::asked($request);
        if (!self::enough($ask)) {
            throw new RestError('groddle_chat_search_short', self::COPY['short'], 400);
        }
        if ($this->rooms($me) === []) {
            throw new RestError('groddle_chat_not_player', self::COPY['closed'], 403);
        }
        if ($this->refused($me)) {
            throw new RestError('groddle_chat_search_slow', self::COPY['slow'], 429);
        }
        $found = $this->find($me, $ask);
        return Response::json([
            'lines' => $found['lines'],
            'total' => $found['total'],
            'more' => $found['more'],
            'page' => $found['page'],
            'pages' => $found['pages'],
            'words' => $ask['words'],
            'since' => $this->oldest($me),
            'message' => $found['why'] === '' ? '' : self::COPY[$found['why']],
        ])->withHeader('Cache-Control', 'private, no-store');
    }

    // —— The page (/chat/search/?in=chat) ——

    /** Its title, the pane's HTML and the status. @param array<string, mixed> $viewer @return array{0: string, 1: string, 2: int} */
    public function page(Request $request, array $viewer): array
    {
        $me = (int) $viewer['id'];
        $ask = self::asked($request);
        $rooms = $this->rooms($me);
        $status = 200;
        $form = '';
        if ($me <= 0) {
            $body = self::said(self::COPY['signedOut']) . CommunityPages::signInLinks();
        } elseif ($rooms === []) {
            $body = self::said(CommunityPages::COPY['notPlayer']);
        } elseif (($lid = (int) (is_string($request->query('at')) ? $request->query('at') : '0')) > 0) {
            $body = $this->aroundHtml($me, $lid, $viewer['homeHosts'] ?? CommunityText::HOME_HOSTS);
        } else {
            $form = $this->form($ask, $rooms, $this->oldest($me));
            $body = '';
            if (!self::enough($ask)) {
                $body = $ask['q'] . $ask['who'] === '' ? '' : self::said(self::COPY['short']);
            } elseif ($this->refused($me)) {
                $status = 429;
                $body = self::said(self::COPY['slow']);
            } else {
                $body = $this->foundHtml($this->find($me, $ask), $ask);
            }
        }
        $main = '<section class="cx-conv cx-board" aria-labelledby="cx-conv-title">'
            . CommunityPages::head(self::COPY['title'], '', 'cx-conv-title', '', true, self::COPY['about'])
            . '<div class="cx-log cx-list-log">' . self::tabs('chat', $ask['q']) . $form . $body . '</div></section>';
        return [($ask['q'] === '' ? self::COPY['title'] : 'Search: ' . $ask['q']) . ' – Community', $main, $status];
    }

    /** Boards or Chat: which of the two searches this is, with the same words. */
    public static function tabs(string $on, string $q): string
    {
        $out = '';
        foreach (['boards' => ['The boards', []], 'chat' => ['The chat', ['in' => 'chat']]] as $key => [$label, $args]) {
            $ask = $args + ($q === '' ? [] : ['q' => $q]);
            $out .= '<a class="cx-chip" href="' . Html::attr(CommunityPages::SEARCH . ($ask === [] ? '' : '?' . http_build_query($ask))) . '"' . ($key === $on ? ' aria-current="page"' : '') . '>' . $label . '</a>';
        }
        return '<nav class="csearch-in" aria-label="Where to search">' . $out . '</nav>';
    }

    /** @param array<string, mixed> $ask @param array<string, array{0: string, 1: string}> $rooms */
    private function form(array $ask, array $rooms, ?int $oldest): string
    {
        $options = '<option value="">All my chats</option>';
        foreach ($rooms as $key => [$label]) {
            $options .= '<option value="' . Html::attr($key) . '"' . ($key === $ask['c'] ? ' selected' : '') . '>' . Html::esc($label) . '</option>';
        }
        $first = $oldest === null ? '' : gmdate('Y-m-d', intdiv($oldest, 1000));
        $date = static fn (string $name, string $label): string => '<label class="csearch-f"><span>' . $label . '</span><input class="cinput" type="date" name="' . $name . '" value="' . Html::attr($ask[$name]) . '"' . ($first === '' ? '' : ' min="' . $first . '"') . ' max="' . gmdate('Y-m-d', time() + 86400) . '" /></label>';
        return '<form class="csearch-chat" method="get" action="' . CommunityPages::SEARCH . '" role="search" data-community-search>'
            . '<input type="hidden" name="in" value="chat" />'
            . '<label class="csearch-f csearch-f-q"><span>Words</span><input class="cinput" type="search" name="q" value="' . Html::attr($ask['q']) . '" maxlength="' . CommunitySearch::MAX . '" autocomplete="off" enterkeyhint="search" /></label>'
            . '<label class="csearch-f"><span>Said by</span><input class="cinput" type="text" name="who" value="' . Html::attr($ask['who']) . '" maxlength="32" autocomplete="off" enterkeyhint="search" placeholder="Any player" /></label>'
            . '<label class="csearch-f"><span>Where</span><select class="cinput" name="c">' . $options . '</select></label>'
            . $date('from', 'From') . $date('to', 'To')
            . '<button class="cbutton" type="submit">Search</button>'
            . ($first === '' ? '' : '<p class="cx-note csearch-since">Chat is kept from ' . gmdate('F j, Y', intdiv($oldest, 1000)) . '. Local and party chat are not kept. Days and times are UTC.</p>')
            . '</form>';
    }

    /** @param array<string, mixed> $found find() @param array<string, mixed> $ask */
    private function foundHtml(array $found, array $ask): string
    {
        if ($found['why'] !== '') {
            return self::said(self::COPY[$found['why']]);
        }
        $rows = '';
        $now = time();
        foreach ($found['lines'] as $l) {
            $at = intdiv($l['at'], 1000);
            $rows .= "\n      <li class=\"cthread\"><a class=\"cx-row cthread-row\" href=\"" . Html::attr(CommunityPages::SEARCH . '?' . http_build_query(['in' => 'chat', 'c' => $l['key'], 'at' => $l['lid']])) . '">'
                . CommunityPages::avatar($l['name'], 'cx-av-lg')
                . '<span class="cx-txt"><span class="cx-name"><span class="cx-label">' . Html::esc($l['name']) . '</span><span class="ctag">' . Html::esc($l['chat']) . '</span></span>'
                . '<span class="cx-last csearch-line">' . ($l['parent'] > 0 ? '<span class="cx-note">In a thread:</span> ' : '') . CommunitySearch::marked(CommunitySearch::around(CommunityText::covered($l['text']), $ask['words'], 220), $ask['words']) . '</span></span>'
                . '<span class="cx-meta"><span class="cthread-count">' . gmdate($at > $now - 300 * 86400 ? 'M j, H:i' : 'M j, Y', $at) . '</span>' . ($at > $now - 7 * 86400 ? CommunityPages::time($at, $now) : '') . '</span></a></li>';
        }
        $asked = array_filter(['in' => 'chat', 'q' => $ask['q'], 'who' => $ask['who'], 'c' => $ask['c'], 'from' => $ask['from'], 'to' => $ask['to']], static fn (string $v): bool => $v !== '');
        return '<p class="csearch-count" role="status"><b>' . ($found['more'] ? "The newest {$found['total']} lines" : CommunityText::count($found['total'], 'line', 'lines')) . '</b>' . ($found['more'] ? '' : ', newest first') . '</p>'
            . "<ul class=\"cthread-list cx-list\">{$rows}\n    </ul>"
            . CommunityPages::pager($found['page'], $found['pages'], static fn (int $n): string => CommunityPages::SEARCH . '?' . http_build_query($asked + ($n > 1 ? ['page' => $n] : [])));
    }

    /** @param list<string> $hosts */
    private function aroundHtml(int $me, int $lid, array $hosts): string
    {
        $a = $this->around($me, $lid);
        if ($a === null) {
            return self::said(self::COPY['gone']);
        }
        $rows = '';
        $day = '';
        foreach ($a['lines'] as $l) {
            $d = gmdate('F j, Y', intdiv($l['at'], 1000));
            if ($d !== $day) {
                $rows .= '<li class="cchan-time">' . $d . '</li>';
                $day = $d;
            }
            $html = CommunityPages::channelLineHtml($l, $me, $hosts, false);
            $rows .= $l['lid'] === $lid ? str_replace('<li class="cchan-line', '<li aria-current="true" class="cchan-line csearch-hit', $html) : $html;
        }
        return '<p class="csearch-count"><b>' . Html::esc($a['thread'] ? 'A thread in ' . $a['chat'] : $a['chat']) . '</b>, around that line. <a href="/chat/?c=' . Html::attr($a['key']) . '">Open this chat</a></p>'
            . '<ol class="cchan-lines csearch-around">' . $rows . '</ol>';
    }

    private static function said(string $words): string
    {
        return '<p class="cempty cx-empty" role="status">' . Html::esc($words) . '</p>';
    }
}
