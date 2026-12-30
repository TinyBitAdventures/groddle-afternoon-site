<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Html;

/**
 * Search the forum boards (I957): the words of a search in topics' titles and in every post, on all
 * the boards at once, one row a topic, newest activity first, each opening at the post that matched.
 * Glitch's forums had a search box beside the list of boards on every page.
 *
 *   /chat/<board>/?q=     the board's page with the results where its topics were
 *   /chat/search/?q=      the same from the list of boards
 *
 * Only the boards' tables are read (groddle_community_threads and _posts): never the game's channels,
 * groups, IMs, mail, Support or the Idea List. Topics that are not open, posts deleted or removed, and
 * posts (and titles) by anyone the reader blocks are left out, administrators included. CommunityPages
 * draws the pages, limits how often (refused()) and keeps them out of search engines.
 */
final readonly class CommunitySearch
{
    /** Letters a search needs. */
    public const MIN = 3;
    /** Characters of it that are read, and words. */
    public const MAX = 80;
    public const WORDS = 6;
    /** Topics a page, and the most a search finds. */
    public const PER_PAGE = 20;
    public const FOUND_MAX = 100;
    /** Searches one player, or one address signed out, may make in WINDOW seconds. */
    public const LIMIT = 20;
    public const WINDOW = 60;

    public const COPY = [
        'title' => 'Search the boards',
        'about' => 'Finds words in the titles and replies of every board.',
        'short' => 'Type three letters or more.',
        'none' => 'Nothing on the boards has those words. Try fewer words, or another one.',
        'noneHere' => 'Nothing on this board has those words. Try fewer words, or another one.',
        'slow' => 'That is a lot of searches at once. Wait a minute, then try again.',
    ];

    private const ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m15.5 15.5 5 5"/></svg>';

    public function __construct(private Db $db)
    {
    }

    /** What was typed: one line of at most MAX characters, or ''. */
    public static function query(mixed $q): string
    {
        return is_string($q) ? mb_substr(trim((string) preg_replace('/[\s\p{C}]+/u', ' ', mb_scrub($q))), 0, self::MAX) : '';
    }

    /**
     * The words to find, each once, without the marks around them; none when they come to fewer than
     * MIN letters. A lone letter is left out when there are longer words.
     *
     * @return list<string>
     */
    public static function words(string $q): array
    {
        $words = [];
        foreach (explode(' ', $q) as $w) {
            $w = (string) preg_replace('/^[\s"\'“”‘’.,!?:;()\[\]*_`]+|[\s"\'“”‘’.,!?:;()\[\]*_`]+$/u', '', $w);
            if ($w !== '') {
                $words[mb_strtolower($w)] ??= $w;
            }
        }
        $words = array_values($words);
        if (mb_strlen(implode('', $words)) < self::MIN) {
            return [];
        }
        $long = array_values(array_filter($words, static fn (string $w): bool => mb_strlen($w) > 1));
        return array_slice($long === [] ? [implode(' ', $words)] : $long, 0, self::WORDS);
    }

    /** Whether this reader has searched too often; counts this search when not. */
    public function refused(string $who, ?int $now = null): bool
    {
        $throttle = new Throttle($this->db, 'groddle-afternoon.board-search', self::LIMIT, self::WINDOW);
        return $throttle->retryAfter($who, $now) !== null || $throttle->hit($who, $now) > self::LIMIT;
    }

    /**
     * A page of the topics where every word is in the title or in one post: each with 'hit', the post
     * to open at (the newest with the most of the words; null when only the title has them) and 'said',
     * the post whose words the row shows.
     *
     * @param list<string> $words
     * @param list<int> $blocks players the reader blocks
     * @return array{topics: list<array<string, mixed>>, total: int, more: bool, page: int, pages: int}
     */
    public function find(array $words, array $blocks, int $page, ?array $boards = null): array
    {
        $none = ['topics' => [], 'total' => 0, 'more' => false, 'page' => 1, 'pages' => 1];
        if ($words === []) {
            return $none;
        }
        $t = $this->db->table(Community::THREADS);
        $p = $this->db->table(Community::POSTS);
        $likes = array_map(static fn (string $w): string => '%' . addcslashes($w, '%_\\') . '%', $words);
        $inTitle = $blocks === [] ? 't.title LIKE ?' : '(t.author_id NOT IN (?) AND t.title LIKE ?)';
        $titleArgs = static fn (string $like): array => $blocks === [] ? [$like] : [$blocks, $like];
        $titles = $posts = $args = $postArgs = [];
        foreach ($likes as $like) {
            $titles[] = $inTitle;
            array_push($args, ...$titleArgs($like));
            $posts[] = "(p.body LIKE ? OR {$inTitle})";
            array_push($postArgs, $like, ...$titleArgs($like));
        }
        $shown = "p.thread_id = t.id AND p.status = 'shown'" . ($blocks === [] ? '' : ' AND p.author_id NOT IN (?)');
        $rows = $this->db->rows(
            "SELECT t.* FROM {$t} t WHERE t.status = 'open' AND t.board IN (?) AND ((" . implode(' AND ', $titles) . ") OR EXISTS (SELECT 1 FROM {$p} p WHERE {$shown} AND " . implode(' AND ', $posts) . '))'
            . ' ORDER BY t.last_post_at DESC, t.id DESC LIMIT ' . (self::FOUND_MAX + 1),
            [$boards ?? array_keys(CommunityText::BOARDS), ...$args, ...($blocks === [] ? [] : [$blocks]), ...$postArgs],
        );
        if ($rows === []) {
            return $none;
        }
        $more = count($rows) > self::FOUND_MAX;
        $total = min(count($rows), self::FOUND_MAX);
        $pages = (int) ceil($total / self::PER_PAGE);
        $page = min(max(1, $page), $pages);
        $rows = array_slice($rows, ($page - 1) * self::PER_PAGE, min(self::PER_PAGE, $total - ($page - 1) * self::PER_PAGE));
        $has = implode(' + ', array_fill(0, count($likes), '(p.body LIKE ?)'));
        $any = implode(' OR ', array_fill(0, count($likes), 'p.body LIKE ?'));
        $open = "p.thread_id = ? AND p.status = 'shown'" . ($blocks === [] ? '' : ' AND p.author_id NOT IN (?)');
        foreach ($rows as &$row) {
            $of = [(int) $row['id'], ...($blocks === [] ? [] : [$blocks])];
            $row['hit'] = $this->db->row("SELECT p.id, p.author_id, p.author_name, p.body FROM {$p} p WHERE {$open} AND ({$any}) ORDER BY {$has} DESC, p.id DESC LIMIT 1", [...$of, ...$likes, ...$likes]);
            // Only the title has the words: the row shows how the topic starts.
            $row['said'] = $row['hit'] ?? $this->db->row("SELECT p.id, p.author_id, p.author_name, p.body FROM {$p} p WHERE {$open} AND p.id = ?", [...$of, (int) $row['first_post_id']]);
        }
        unset($row);
        return ['topics' => $rows, 'total' => $total, 'more' => $more, 'page' => $page, 'pages' => $pages];
    }

    // —— Drawing ——

    /** The search box. $action: the page it asks; $q: what it holds; $clear: where Clear goes (none without); $here: only this board (a group's). */
    public static function box(string $action, string $q = '', string $clear = '', string $class = '', bool $here = false): string
    {
        return '<form class="csearch' . ($class === '' ? '' : ' ' . $class) . '" method="get" action="' . Html::attr($action) . '" role="search" data-community-search>'
            . '<button class="csearch-go" type="submit" aria-label="Search" title="Search">' . self::ICON . '</button>'
            . '<input type="search" name="q" value="' . Html::attr($q) . '" maxlength="' . self::MAX . '" minlength="' . self::MIN . '" required autocomplete="off" enterkeyhint="search" aria-label="' . ($here ? 'Search this board' : 'Search all the boards') . '" placeholder="' . ($here ? 'Search this board' : 'Search all the boards') . '" />'
            . ($clear === '' ? '' : '<a class="csearch-clear" href="' . Html::attr($clear) . '" aria-label="Clear the search">Clear</a>') . '</form>';
    }

    /** "4 topics on all boards, newest first". */
    public static function counted(int $total, bool $more): string
    {
        return '<p class="csearch-count"><b>' . ($more ? "The newest {$total} topics" : CommunityText::count($total, 'topic', 'topics')) . '</b> on all boards' . ($more ? '' : ', newest first') . '</p>';
    }

    /** Text escaped, with the words it was searched for marked; words side by side are one mark. @param list<string> $words */
    public static function marked(string $text, array $words): string
    {
        $parts = $words === [] ? [$text] : preg_split('/(' . self::pattern($words) . ')/iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = '';
        foreach (is_array($parts) ? $parts : [$text] as $i => $part) {
            $out .= $i % 2 === 1 ? '<mark>' . Html::esc($part) . '</mark>' : Html::esc($part);
        }
        return $out;
    }

    /** The part of a post around the first word found, on one line. @param list<string> $words */
    public static function around(string $body, array $words, int $max = 120): string
    {
        $one = trim((string) preg_replace('/\s+/u', ' ', CommunityText::plain(mb_scrub($body))));
        if ($words === [] || preg_match('/' . self::pattern($words) . '/iu', $one, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return CommunityText::snippet($one, $max);
        }
        $at = mb_strlen(substr($one, 0, (int) $m[0][1]));
        // Room for about five words before it, from the start of a word.
        if ($at <= 36) {
            return CommunityText::snippet($one, $max);
        }
        $from = $at - 30;
        $space = mb_strpos($one, ' ', $from);
        $from = $space !== false && $space < $at ? $space + 1 : $at;
        return '…' . CommunityText::snippet(mb_substr($one, $from), $max - 1);
    }

    /** @param list<string> $words */
    private static function pattern(array $words): string
    {
        usort($words, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $any = '(?:' . implode('|', array_map(static fn (string $w): string => preg_quote($w, '/'), $words)) . ')';
        return "{$any}(?: {$any})*";
    }
}
