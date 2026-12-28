<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\RestError;

/**
 * The reply that goes out with a release, written on the report beforehand (Austin 2026-12-27: "can we include the
 * prepped draft which is sent out on release on the actual console page? [...] quick see what's sending out and even
 * tweak it directly from there"). One a report, at most; one reply a player, on their main report, which may answer and
 * close others of theirs (closes). Nothing here reaches a player: only AdminTickets reads it, and only sending it
 * (AdminTickets::sendDraft) writes a message.
 *
 * Two sides write: the agents, through the report ledger (rl.py reply, by "agent"), and an administrator in the
 * console. An administrator's words win: once they have changed a draft (edited_at), an agent may not replace them
 * without naming the rev it has read. Every write counts rev up, so neither side writes over what it has not seen.
 *
 *   Draft: {"message","email":bool (an email goes with it),"hold":bool (the release leaves it out),"closes":[ids],
 *           "release":"v0.128.0"|"","rev":n,"editedAt":time|null (an administrator changed it),"updatedAt":time,
 *           "wroteSince":bool (the player has written in the report since the draft was last changed)}
 */
final readonly class TicketDrafts
{
    public const TABLE = 'groddle_ticket_drafts';
    public const CLOSES_MAX = 40;
    public const LINE_MAX = 160;

    public function __construct(private Db $db)
    {
    }

    /** A report's draft, or null. */
    public function find(int $ticket): ?array
    {
        $r = $this->rows('WHERE d.ticket_id = ?', [$ticket])[$ticket] ?? null;
        return $r;
    }

    /** Every draft by its report, the ones that go out first, for the list and the release. @return array<int, array<string, mixed>> */
    public function all(): array
    {
        return $this->rows('', []);
    }

    /** report => the report whose waiting reply answers and closes it. @return array<int, int> */
    public static function covered(array $drafts): array
    {
        $out = [];
        foreach ($drafts as $on => $d) {
            foreach ($d['closes'] as $id) {
                if ($id !== $on && !isset($drafts[$id])) {
                    $out[$id] = $on;
                }
            }
        }
        return $out;
    }

    /** PURE: the draft as one line, cut short, for the list. */
    public static function line(string $message): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', $message));
        return mb_strlen($t) > self::LINE_MAX ? rtrim(mb_substr($t, 0, self::LINE_MAX - 1)) . '…' : $t;
    }

    /**
     * Writes a report's draft. $in: message (left out: the words stay), email, hold, closes, release (each left out:
     * stays), rev (the one the writer has read). $agent: by the ledger, not by an administrator in the console.
     */
    public function save(array $ticket, array $in, bool $agent, int $now): array
    {
        $id = (int) $ticket['id'];
        $was = $this->find($id);
        $rev = is_int($in['rev'] ?? null) ? $in['rev'] : null;
        $words = array_key_exists('message', $in);
        if ($was === null && $rev !== null && $rev > 0) {
            throw new RestError('groddle_draft_gone', 'That draft has been sent or discarded since. Nothing was saved.', 409);
        }
        if ($was !== null && $agent && $words && $was['editedAt'] !== null && $rev !== $was['rev']) {
            throw new RestError('groddle_draft_edited', 'An administrator has changed this draft: read it first, and send the rev you read.', 409, ['draft' => $was]);
        }
        if ($was !== null && $rev !== null && $rev !== $was['rev']) {
            throw new RestError('groddle_draft_moved', 'This draft was rewritten while you were here.', 409, ['draft' => $was]);
        }
        $message = $words ? BugReports::message($in['message'], TicketStore::MAX_ADMIN_MESSAGE, 'groddle_ticket_long') : ($was['message'] ?? '');
        if ($message === '') {
            throw new RestError('groddle_ticket_empty', 'Write the reply first.', 400);
        }
        $closes = array_key_exists('closes', $in) ? $this->closes($in['closes'], (int) $ticket['player_user_id']) : ($was['closes'] ?? [$id]);
        $release = array_key_exists('release', $in) ? (string) $in['release'] : ($was['release'] ?? '');
        if (preg_match('/^(?:v\d{1,3}\.\d{1,3}\.\d{1,3})?$/D', $release) !== 1) {
            throw new RestError('groddle_draft_release', 'The release is a version, like v0.128.0.', 400);
        }
        $flag = static fn (string $k, bool $d): int => (int) (array_key_exists($k, $in) ? $in[$k] === true : ($was[$k] ?? $d));
        $edited = $agent ? null : TicketStore::stamp($now);
        $row = [$message, $flag('email', true), $flag('hold', false), (string) json_encode($closes), $release];
        $t = $this->db->table(self::TABLE);
        if ($was === null) {
            $this->db->execute("INSERT IGNORE INTO {$t} (body, email, hold, closes, release_version, edited_at, updated_at, created_at, rev, ticket_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?)", [...$row, $edited, TicketStore::stamp($now), TicketStore::stamp($now), $id]);
        } elseif ($this->db->execute("UPDATE {$t} SET body = ?, email = ?, hold = ?, closes = ?, release_version = ?, edited_at = COALESCE(?, edited_at), updated_at = ?, rev = rev + 1 WHERE ticket_id = ? AND rev = ?", [...$row, $edited, TicketStore::stamp($now), $id, $was['rev']]) !== 1) {
            throw new RestError('groddle_draft_moved', 'This draft was rewritten while you were here.', 409, ['draft' => $this->find($id)]);
        }
        return $this->find($id) ?? throw new RestError('groddle_draft_failed', 'The draft could not be saved.', 500);
    }

    /** Takes a draft away: true for the one who did (so it is never sent twice). $rev: only as it was read. */
    public function take(int $ticket, ?int $rev = null): bool
    {
        return $this->db->execute('DELETE FROM ' . $this->db->table(self::TABLE) . ' WHERE ticket_id = ?' . ($rev === null ? '' : ' AND rev = ?'), $rev === null ? [$ticket] : [$ticket, $rev]) === 1;
    }

    /** The reports a reply closes: ids of the same player's, the report itself among them when it is to close too. @return list<int> */
    private function closes(mixed $raw, int $player): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::CLOSES_MAX || array_filter($raw, static fn (mixed $v): bool => !is_int($v) || $v < 1) !== []) {
            throw new RestError('groddle_draft_closes', 'closes is a list of at most ' . self::CLOSES_MAX . ' report numbers.', 400);
        }
        $ids = array_values(array_unique($raw));
        sort($ids);
        if ($ids !== []) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            if ((int) $this->db->value('SELECT COUNT(*) FROM ' . $this->db->table(TicketStore::TABLE) . " WHERE id IN ({$marks}) AND player_user_id = ?", [...$ids, $player]) !== count($ids)) {
                throw new RestError('groddle_draft_closes', 'A reply only closes reports of the player it answers.', 400);
            }
        }
        return $ids;
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(string $where, array $args): array
    {
        $out = [];
        $since = "(t.last_author_role = 'player' AND t.last_message_at > d.updated_at)";
        foreach ($this->db->rows("SELECT d.*, {$since} AS wrote_since FROM " . $this->db->table(self::TABLE) . ' d JOIN ' . $this->db->table(TicketStore::TABLE) . " t ON t.id = d.ticket_id {$where} ORDER BY d.hold, d.ticket_id", $args) as $r) {
            $closes = json_decode((string) $r['closes'], true);
            $out[(int) $r['ticket_id']] = [
                'message' => (string) $r['body'],
                'email' => (int) $r['email'] === 1,
                'hold' => (int) $r['hold'] === 1,
                'closes' => is_array($closes) ? array_values(array_map(intval(...), $closes)) : [],
                'release' => (string) $r['release_version'],
                'rev' => (int) $r['rev'],
                'editedAt' => $r['edited_at'] === null ? null : SaveShape::time((string) $r['edited_at']),
                'updatedAt' => SaveShape::time((string) $r['updated_at']),
                'wroteSince' => (int) $r['wrote_since'] === 1,
            ];
        }
        return $out;
    }
}
