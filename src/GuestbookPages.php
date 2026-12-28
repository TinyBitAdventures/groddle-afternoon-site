<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Closure;
use Minn\Db;
use Minn\RestError;

/**
 * The lines of a guestbook, whoever's it is: a Group Hall's (HallGuestbook) or a player's Tower's
 * (TowerGuestbook). Those two settle who may read a book and who runs it; here is what is the same for both:
 * a line cleaned and signed once a UTC day for a login, the newest KEEP kept, what a reader is shown of it, how many
 * are new to someone who runs it, removing one, and reporting one to the administrators' tickets.
 *
 * A book's tables hold the same columns under their own names; $of is the column that says whose book a
 * line is in (group_id, owner_id).
 */
final readonly class GuestbookPages
{
    public const MAX = 140;
    public const KEEP = 100;
    public const LEVEL = 3;
    /** Days a removed line's row stays before it is cleared away. */
    private const REMOVED_DAYS = 30;

    public const TEXT_LEVEL = 'You can sign guestbooks once you reach level 3.';
    public const TEXT_TODAY = 'You have signed today. Come back tomorrow for another line.';
    public const TEXT_BLOCKED = "You can't sign this guestbook.";
    public const TEXT_EMPTY = 'Write a line before you sign.';
    public const TEXT_MISSING = 'That line is no longer in the guestbook.';

    public function __construct(private Db $db, private string $table, private string $seen, private string $reports, private string $of)
    {
    }

    /** The book as this reader sees it, newest first: {new, max, sign, pages}. $lead runs the book; $counts is told which lines are new. */
    public function book(int $id, int $me, bool $lead, bool $counts, ?array $refusal): array
    {
        $rows = $this->db->rows("SELECT p.id, p.author_id, p.body, p.created_at FROM {$this->t($this->table)} p WHERE p.{$this->of} = ? AND p.removed_at IS NULL AND {$this->shownSql()} ORDER BY p.id DESC LIMIT " . self::KEEP, [$id, $me]);
        $names = $rows === [] ? [] : (new Characters($this->db))->namesOf(array_values(array_unique(array_map(static fn (array $r): int => (int) $r['author_id'], $rows))));
        $seen = $counts ? $this->seenTo($id, $me) : PHP_INT_MAX;
        $pages = array_map(static function (array $r) use ($names, $me, $lead, $seen): array {
            $by = (int) $r['author_id'];
            return ['id' => (int) $r['id'], 'by' => ['id' => $by, 'name' => $names[$by] ?? Groups::UNNAMED_PLAYER], 'text' => (string) $r['body'],
                'at' => ((int) strtotime($r['created_at'] . ' UTC')) * 1000, 'mine' => $by === $me, 'remove' => $lead || $by === $me, 'fresh' => $by !== $me && (int) $r['id'] > $seen];
        }, $rows);
        return ['new' => count(array_filter($pages, static fn (array $p): bool => $p['fresh'])), 'max' => self::MAX, 'sign' => ['ok' => $refusal === null, 'text' => $refusal[1] ?? ''], 'pages' => $pages];
    }

    /** SQL (one parameter: the reader) true of a line this reader sees: not by someone they block, nor by a suspended player. */
    private function shownSql(): string
    {
        return "NOT EXISTS (SELECT 1 FROM {$this->t(Buddies::IGNORES)} g WHERE g.user_id = ? AND g.ignored_id = p.author_id) AND NOT " . AdminConsole::bannedSql($this->db, 'p.author_id');
    }

    private function seenTo(int $id, int $me): int
    {
        return (int) ($this->db->value("SELECT page_id FROM {$this->t($this->seen)} WHERE {$this->of} = ? AND user_id = ?", [$id, $me]) ?? 0);
    }

    /** Lines someone who runs the book has not looked at yet, their own aside. */
    public function fresh(int $id, int $me): int
    {
        return min(self::KEEP, (int) $this->db->value("SELECT COUNT(*) FROM {$this->t($this->table)} p WHERE p.{$this->of} = ? AND p.id > ? AND p.author_id <> ? AND p.removed_at IS NULL AND {$this->shownSql()}", [$id, $this->seenTo($id, $me), $me, $me]));
    }

    /** They have looked at the book up to line $page: never past the newest there is, so a wrong number cannot hide lines still to come. */
    public function see(int $id, int $me, int $page): void
    {
        $last = (int) ($this->db->value("SELECT MAX(id) FROM {$this->t($this->table)} WHERE {$this->of} = ?", [$id]) ?? 0);
        $this->db->execute("INSERT INTO {$this->t($this->seen)} ({$this->of}, user_id, page_id) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE page_id = GREATEST(page_id, VALUES(page_id))", [$id, $me, min($page, $last)]);
    }

    /**
     * Why this player may not sign now: [code, words, status], or null. $blocked, given every character of
     * their login, says whether someone who runs the book blocks one of them.
     *
     * @param Closure(list<int>): bool $blocked
     */
    public function refusal(int $id, int $me, int $now, Closure $blocked): ?array
    {
        if (AdminConsole::banned($this->db, $me) !== null) {
            return ['groddle_suspended', AdminConsole::SUSPENDED, 403];
        }
        if (in_array('chat', Moderation::silenced($this->db, $me), true)) {
            return ['groddle_chat_silenced', "Sorry, you're currently suspended from this chat.", 403];
        }
        $logins = new Logins($this->db);
        $mine = $logins->siblings($me) ?: [$me];
        if ($blocked($mine)) {
            return ['groddle_guestbook_blocked', self::TEXT_BLOCKED, 403];
        }
        if ((int) $this->db->value("SELECT MAX(level) FROM {$this->t(MultiplayerSave::TABLE)} WHERE user_id IN (?)", [$mine]) < self::LEVEL) {
            return ['groddle_guestbook_level', self::TEXT_LEVEL, 403];
        }
        if ($this->db->value("SELECT 1 FROM {$this->t($this->table)} WHERE {$this->of} = ? AND login_id = ? AND day = ?", [$id, $logins->loginOf($me), gmdate('Y-m-d', $now)]) !== null) {
            return ['groddle_guestbook_today', self::TEXT_TODAY, 409];
        }
        return null;
    }

    /** PURE: a line as the book keeps it: one line, no control or direction marks, word-filtered, at most MAX letters. */
    public static function clean(mixed $raw): string
    {
        $text = is_string($raw) ? (string) preg_replace('/[\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '', mb_scrub($raw, 'UTF-8')) : '';
        return trim((string) preg_replace('/\s+/u', ' ', LedgerGift::text($text, self::MAX, false)));
    }

    /** One line more in the book ($refusal is refusal()'s answer). */
    public function sign(int $id, int $me, mixed $raw, int $now, ?array $refusal): void
    {
        if ($refusal !== null) {
            throw new RestError($refusal[0], $refusal[1], $refusal[2]);
        }
        $text = self::clean($raw);
        if ($text === '') {
            throw new RestError('groddle_guestbook_empty', self::TEXT_EMPTY, 400);
        }
        $db = $this->db;
        $t = $this->t($this->table);
        // The unique key (whose book, login, day) keeps it to one, two devices at once included.
        $made = $db->execute("INSERT IGNORE INTO {$t} ({$this->of}, author_id, login_id, day, body, created_at) VALUES (?, ?, ?, ?, ?, ?)", [$id, $me, (new Logins($db))->loginOf($me), gmdate('Y-m-d', $now), $text, gmdate('Y-m-d H:i:s', $now)]);
        if ($made <= 0) {
            throw new RestError('groddle_guestbook_today', self::TEXT_TODAY, 409);
        }
        // The newest KEEP stay. Today's rows are kept whatever their number: they are what holds a login to one line a day.
        $day = gmdate('Y-m-d', $now);
        $edge = $db->value("SELECT id FROM {$t} WHERE {$this->of} = ? AND removed_at IS NULL ORDER BY id DESC LIMIT 1 OFFSET " . self::KEEP, [$id]);
        if ($edge !== null) {
            $db->execute("DELETE FROM {$t} WHERE {$this->of} = ? AND id <= ? AND removed_at IS NULL AND day < ?", [$id, (int) $edge, $day]);
        }
        $db->execute("DELETE FROM {$t} WHERE {$this->of} = ? AND removed_at < ? AND day < ?", [$id, gmdate('Y-m-d H:i:s', $now - self::REMOVED_DAYS * 86400), $day]);
    }

    /** Line $page leaves book $id: any line for someone who runs it ($lead), a writer's own; $words say who may otherwise. */
    public function remove(int $id, int $me, bool $lead, int $page, string $words): void
    {
        $row = $this->page($id, $page);
        if (!$lead && (int) $row['author_id'] !== $me) {
            throw new RestError('groddle_guestbook_remove', $words, 403);
        }
        $this->db->execute("UPDATE {$this->t($this->table)} SET removed_by = ?, removed_at = ? WHERE id = ? AND removed_at IS NULL", [$me, gmdate('Y-m-d H:i:s'), (int) $row['id']]);
    }

    /**
     * A line of book $id reported by $me: a ticket for the administrators, once a login a line (as a book on a
     * hall's shelf, HallLibrary::report). $where names the book in the ticket, $kind it in the ticket's context.
     *
     * @return array{status: string, ticket?: int}
     */
    public function report(int $id, int $me, int $page, mixed $why, int $now, string $where, string $whose, string $kind): array
    {
        $db = $this->db;
        $row = $this->page($id, $page);
        $mine = (new Logins($db))->siblings($me) ?: [$me];
        if (in_array((int) $row['author_id'], $mine, true)) {
            throw new RestError('groddle_guestbook_own', 'That line is yours. You can remove it.', 409);
        }
        $reports = $this->t($this->reports);
        if ($db->value("SELECT 1 FROM {$reports} WHERE page_id = ? AND reporter_id IN (?) LIMIT 1", [(int) $row['id'], $mine]) !== null) {
            return ['status' => 'already'];
        }
        $store = new TicketStore($db);
        if ($store->openedSince($me, BugReports::WINDOW, $now) >= BugReports::PER_WINDOW || $store->openedSince($me, 86400, $now) >= BugReports::PER_DAY) {
            throw new RestError('groddle_feedback_slow', 'Thanks! You have sent a few reports just now. Try again in a little while.', 429);
        }
        $why = BugReports::clean(is_string($why) ? $why : '', HallLibrary::WHY_MAX, true);
        $by = (new Characters($db))->namesOf([(int) $row['author_id']])[(int) $row['author_id']] ?? Groups::UNNAMED_PLAYER;
        $ticket = $store->open($me, self::reportMessage($where, $whose, $by, (int) $row['author_id'], $row, $why), BugReports::context(['page' => "{$kind}:{$row['id']}"]), $now);
        if ($ticket <= 0) {
            throw new RestError('groddle_feedback_failed', "That didn't send. Try again in a moment.", 500);
        }
        $db->execute("INSERT IGNORE INTO {$reports} (page_id, reporter_id, ticket_id, created_at) VALUES (?, ?, ?, ?)", [(int) $row['id'], $me, $ticket, gmdate('Y-m-d H:i:s', $now)]);
        return ['status' => 'reported', 'ticket' => $ticket];
    }

    /** A report's first message: whose book (the ticket's subject), the line, its writer and day, and why. The words stay here when the line is removed. */
    public static function reportMessage(string $where, string $whose, string $by, int $author, array $row, string $why): string
    {
        return mb_substr(implode("\n", [
            "Reporting a guestbook line in {$where}", '',
            "Signed by: {$by} (player {$author})", 'On: ' . (string) $row['created_at'] . ' UTC', 'Line: ' . (string) $row['body'], '',
            $why === '' ? 'Why: (no reason given)' : "Why: {$why}", $whose, "Guestbook line: {$row['id']}",
        ]), 0, BugReports::MAX_MESSAGE);
    }

    /** A line still in this book. */
    private function page(int $id, int $page): array
    {
        $row = $this->db->row("SELECT id, author_id, body, created_at FROM {$this->t($this->table)} WHERE id = ? AND {$this->of} = ? AND removed_at IS NULL", [$page, $id]);
        if ($row === null) {
            throw new RestError('groddle_guestbook_missing', self::TEXT_MISSING, 404);
        }
        return $row;
    }

    /** The whole book gone, with what was seen of it. */
    public function drop(int $id): void
    {
        $this->db->execute("DELETE FROM {$this->t($this->table)} WHERE {$this->of} = ?", [$id]);
        $this->db->execute("DELETE FROM {$this->t($this->seen)} WHERE {$this->of} = ?", [$id]);
    }

    private function t(string $name): string
    {
        return $this->db->table($name);
    }
}
