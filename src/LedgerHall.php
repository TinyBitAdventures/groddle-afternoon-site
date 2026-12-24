<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * groddle/v1/ledger/hall: a group hall's claim and its owner (G331,
 * groddle-afternoon-server group_halls.go). The realtime server runs the
 * project (its phases, contributions and rewards, projects.go); what makes
 * it a group's is decided here, where the groups and the ledger are
 * (GameServerJS quests/quest.js):
 *
 *   claim  claimJob 1297-1338: the claimer is in the group (pc.groups_get),
 *          the group owns no hall yet (group.hasPol()), and the claim's
 *          currants come out of the claimer's ledger, all in one
 *          transaction, recorded once per id like a street project's
 *          contribution (LedgerProject: groddle_trades, b_id 0), so the
 *          save catches up the same way (the Job Board's applied list).
 *   own    doJobEffects 1831-1863: the finished hall is the group's, unless
 *          it owns one by now ("Suckers!": refused, the server resets the job).
 *   expire onJobTimeout 1356-1380: the claimed phase ran out of time. Glitch
 *          kept everything put in; ours (Austin 2026-12-08, lane hallrules):
 *          "back" lists what each contributor gave (the claimer's claim
 *          currants with it), and each gets it back by mail, once
 *          (groddle_hall_refunds keeps the op and id).
 *   back   a give the ledger took after its claim ran out: back by mail, once.
 *   check  a starting realtime server asks whether the hall's group ended
 *          (orphan_at, set by Groups::leave for its last member).
 *   release a hall with no members, its 7 days' grace over: what is in it
 *          (cabinet, shop boxes, placed furniture, hopper, bank) goes to its
 *          last member by mail (HallSocial::release), and the lot is free
 *          (status 'released').
 *
 * For the realtime server only, signed with the realtime secret (ServiceCall):
 *
 *   POST {"op":"claim","id":"job-g-…","job":"694","user":7,"group":12,"currants":200}
 *        200 {"status":"settled","group":{"id","name","private"}}
 *        409 {"status":"refused","why":"member"|"owns"|"currants"}
 *   POST {"op":"own","id":"job-g-…","job":"694"}   200 settled + group | 409 {"why":"owns"|"gone"}
 *   POST {"op":"expire","id":"job-g-…","job":"694","back":[{"user":7,"items":{"plank":4},"currants":200}]} 200 settled
 *   POST {"op":"back","id":"job-g-…","job":"694","back":[…]}                   200 settled
 *   POST {"op":"check","id":"job-g-…","job":"694"}    200 {"status":"settled","orphan":unix|0}
 *   POST {"op":"release","id":"job-g-…","job":"694"}  200 settled | 409 {"why":"members"|"gone"}
 *
 * Each op answers the same when asked again. The hall itself (its street)
 * is not in the public dump: a row with status 'built' is the group's
 * ownership, kept for the day there is a street to open to its members
 * (locations/inc_pols.js pols_canEnter 278-352).
 */
final readonly class LedgerHall
{
    public const ROUTE = '/groddle/v1/ledger/hall';

    public const TABLE = 'groddle_group_halls';

    /** Most a claim can cost (the remake's 200 of the source's 10,000; never more than the source's). */
    public const CLAIM_MAX = 10000;

    /** What went back by mail, once per op and id (lane hallrules). */
    public const REFUNDS = 'groddle_hall_refunds';

    /** Bounds on a "back" list, against a bug rather than a forger (only the realtime server signs). */
    public const BACK_USERS = 500;
    public const BACK_CLASSES = 64;
    public const BACK_COUNT = 1000000;
    public const BACK_CURRANTS = 100000000;

    /** The letters (ours, Austin 2026-12-08; plain, at most LedgerMail::TEXT_MAX, no em-dashes; fallbacks when a group name is unknown). */
    public const BACK_TEXT = 'A Group Hall you put things into ran out of time before it was finished, so here is what you gave back.';
    public const BACK_SUBJECT = 'Back from a Group Hall';
    public const RELEASED_TEXT = "Your group's Group Hall had no members for 7 days, so its lot is free for a new claim. Here is what was in it.";
    public const RELEASED_SUBJECT = 'Your Group Hall\'s things';
    /** Mask for a private group in BACK_TEXT sent to non-members (#1308). */
    public const PRIVATE_GROUP = 'a private group';

    /** PURE: the expired-hall refund letter naming the group (or 'a private group' for non-members), else BACK_TEXT. */
    public static function backText(string $group = ''): string
    {
        $name = trim($group);
        return $name === '' ? self::BACK_TEXT : "The Group Hall for {$name} ran out of time before it was finished, so here is what you gave back.";
    }

    /** PURE: the released-hall letter naming the group (#1308), else RELEASED_TEXT. */
    public static function releasedText(string $group = ''): string
    {
        $name = trim($group);
        return $name === '' ? self::RELEASED_TEXT : "The Group Hall for {$name} had no members for 7 days, so its lot is free for a new claim. Here is what was in it.";
    }

    /** PURE: the mailbox subject for a LedgerHall letter (old unnamed or #1308 named), or null. */
    public static function subject(string $text): ?string
    {
        if ($text === self::BACK_TEXT || (str_starts_with($text, 'The Group Hall for ') && str_ends_with($text, ' ran out of time before it was finished, so here is what you gave back.'))) {
            return self::BACK_SUBJECT;
        }
        if ($text === self::RELEASED_TEXT || (str_starts_with($text, 'The Group Hall for ') && str_ends_with($text, ' had no members for 7 days, so its lot is free for a new claim. Here is what was in it.'))) {
            return self::RELEASED_SUBJECT;
        }
        return null;
    }

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, self::ROUTE, policy: new Policy(Access::Public))]
    public function hall(Request $request): Response
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', self::ROUTE, $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $body = json_decode($request->body, true);
        $op = is_array($body) ? ($body['op'] ?? null) : null;
        $id = is_array($body) ? ($body['id'] ?? null) : null;
        $job = is_array($body) ? ($body['job'] ?? null) : null;
        if (!in_array($op, ['claim', 'own', 'expire', 'back', 'check', 'release'], true) || !self::id($id) || !is_string($job) || preg_match('/^[0-9]{1,6}$/', $job) !== 1) {
            throw new RestError('groddle_ledger_invalid', 'Not a group hall call.', 400);
        }
        if ($op === 'claim') {
            $user = $body['user'] ?? null;
            $group = $body['group'] ?? null;
            $currants = $body['currants'] ?? null;
            if (!is_int($user) || $user <= 0 || !is_int($group) || $group <= 0 || !is_int($currants) || $currants < 0 || $currants > self::CLAIM_MAX) {
                throw new RestError('groddle_ledger_invalid', 'Not a group hall claim.', 400);
            }
            $out = Ledger::atomically($this->minn->db, fn () => $this->claim($id, $job, $user, $group, $currants, time()));
        } else {
            $back = self::back($body['back'] ?? []);
            if ($back === null) {
                throw new RestError('groddle_ledger_invalid', 'Not a list of things to send back.', 400);
            }
            $now = time();
            $groupArg = is_int($body['group'] ?? null) && $body['group'] > 0 ? $body['group'] : 0;
            $out = Ledger::atomically($this->minn->db, fn () => match ($op) {
                'own' => $this->own($id, $now),
                'expire' => $this->expire($id, $job, $back, $now),
                'back' => self::mailBack($this->minn->db, 'back', $id, $job, $back, $now, $groupArg),
                'check' => $this->check($id),
                default => $this->release($id, $now),
            });
        }
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /** group_halls.go: a claim's id is a project give's (job-g-…), at most 40. */
    public static function id(mixed $id): bool
    {
        return is_string($id) && strlen($id) <= 40 && preg_match('/^job-g-[a-z0-9-]{1,34}$/', $id) === 1;
    }

    /** @return array{status: string, why?: string, group?: array} */
    private function claim(string $id, string $job, int $user, int $group, int $currants, int $now): array
    {
        $db = $this->minn->db;
        $halls = $db->table(self::TABLE);
        $row = $db->row("SELECT group_id FROM {$halls} WHERE claim_id = ? FOR UPDATE", [$id]);
        if ($row !== null) {
            return ['status' => 'settled', 'group' => $this->group((int) $row['group_id'])];
        }
        $member = $db->value('SELECT 1 FROM ' . $db->table(Groups::MEMBERS) . ' WHERE group_id = ? AND user_id = ?', [$group, $user]);
        if ($member === null) {
            return ['status' => 'refused', 'why' => 'member'];
        }
        // One hall a group (group.hasPol): lock the group's rows so two claims cannot both pass.
        $groupRow = $db->row('SELECT id, name FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ? FOR UPDATE', [$group]);
        if ($this->owns($group)) {
            return ['status' => 'refused', 'why' => 'owns'];
        }
        $paid = (new LedgerProject($this->minn))->settle($id, $user, ['items' => [], 'currants' => $currants], ['items' => [], 'currants' => 0], $now);
        if ($paid['status'] !== 'settled') {
            return ['status' => 'refused', 'why' => 'currants'];
        }
        $groupName = $groupRow !== null ? (string) $groupRow['name'] : '';
        $db->execute("INSERT INTO {$halls} (claim_id, job_id, group_id, group_name, claimer_id, currants, status, claimed_at) VALUES (?, ?, ?, ?, ?, ?, 'claimed', ?)", [$id, $job, $group, $groupName, $user, $currants, gmdate('Y-m-d H:i:s', $now)]);
        return ['status' => 'settled', 'group' => $this->group($group)];
    }

    /** @return array{status: string, why?: string, group?: array} */
    private function own(string $id, int $now): array
    {
        $db = $this->minn->db;
        $halls = $db->table(self::TABLE);
        $row = $db->row("SELECT group_id, status FROM {$halls} WHERE claim_id = ? FOR UPDATE", [$id]);
        if ($row === null) {
            return ['status' => 'refused', 'why' => 'gone'];
        }
        $group = (int) $row['group_id'];
        if ($row['status'] === 'built') {
            return ['status' => 'settled', 'group' => $this->group($group)];
        }
        if ($row['status'] === 'lost') {
            return ['status' => 'refused', 'why' => 'owns'];
        }
        $db->row('SELECT id FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ? FOR UPDATE', [$group]);
        if ($this->owns($group)) {
            $db->execute("UPDATE {$halls} SET status = 'lost' WHERE claim_id = ?", [$id]);
            return ['status' => 'refused', 'why' => 'owns'];
        }
        $db->execute("UPDATE {$halls} SET status = 'built', built_at = ? WHERE claim_id = ?", [gmdate('Y-m-d H:i:s', $now), $id]);
        // A hall finished after its group ended is built with no members (hallrules): the server's lot says so.
        $orphan = self::unix($db->value("SELECT orphan_at FROM {$halls} WHERE claim_id = ?", [$id]));
        return ['status' => 'settled', 'group' => $this->group($group)] + ($orphan > 0 ? ['orphan' => $orphan] : []);
    }

    /** @return array{status: string} */
    private function expire(string $id, string $job, array $back, int $now): array
    {
        $db = $this->minn->db;
        $halls = $db->table(self::TABLE);
        $row = $db->row("SELECT group_id FROM {$halls} WHERE claim_id = ?", [$id]);
        $db->execute("UPDATE {$halls} SET status = 'expired' WHERE claim_id = ? AND status = 'claimed'", [$id]);
        return self::mailBack($db, 'expire', $id, $job, $back, $now, $row !== null ? (int) $row['group_id'] : 0);
    }

    /**
     * The hall's group as it is now goes with the answer, so a hall that still shows the group's old name is put
     * right when the realtime server starts (groddle-afternoon-server group_rename.go hallNameChecked).
     *
     * @return array{status: string, orphan: int, group?: array}
     */
    private function check(string $id): array
    {
        $row = $this->minn->db->row('SELECT group_id, orphan_at FROM ' . $this->minn->db->table(self::TABLE) . ' WHERE claim_id = ?', [$id]);
        return ['status' => 'settled', 'orphan' => self::unix($row['orphan_at'] ?? null)] + ($row !== null ? ['group' => $this->group((int) $row['group_id'])] : []);
    }

    /**
     * A hall with no members, its grace over (the realtime server's clock): its things go to its last member
     * by mail and the row is released, once (the row's status; the refunds table records what went).
     *
     * @return array{status: string, why?: string}
     */
    private function release(string $id, int $now): array
    {
        $db = $this->minn->db;
        $halls = $db->table(self::TABLE);
        $row = $db->row("SELECT group_id, group_name, job_id, status, orphan_at, last_member FROM {$halls} WHERE claim_id = ? FOR UPDATE", [$id]);
        if ($row === null || $row['status'] === 'released') {
            return ['status' => 'settled'];
        }
        if ($row['orphan_at'] === null) {
            return ['status' => 'refused', 'why' => 'members'];
        }
        if ($row['status'] !== 'built') {
            return ['status' => 'refused', 'why' => 'gone'];
        }
        $to = (int) $row['last_member'];
        $text = self::releasedText((string) ($row['group_name'] ?? ''));
        $sent = HallSocial::release($db, (int) $row['group_id'], (string) $row['job_id'], $to, $now, $text);
        // The hall's books: one letter each, with their words (HallLibrary::release).
        $books = HallLibrary::release($db, (int) $row['group_id'], (string) $row['job_id'], $to, $text, gmdate('Y-m-d H:i:s', $now));
        if ($books > 0) {
            $sent['items']['book'] = $books;
            $sent['letters'] += $books;
        }
        $db->execute("UPDATE {$halls} SET status = 'released' WHERE claim_id = ?", [$id]);
        $db->execute('INSERT IGNORE INTO ' . $db->table(self::REFUNDS) . ' (refund_id, op, job_id, back, letters, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$id, 'release', (string) $row['job_id'], (string) json_encode([['user' => $to, 'items' => (object) $sent['items'], 'currants' => $sent['currants']]], JSON_UNESCAPED_SLASHES), $sent['letters'], gmdate('Y-m-d H:i:s', $now)]);
        return ['status' => 'settled'];
    }

    /**
     * Mails each contributor in $back what they gave, once per op and id (groddle_hall_refunds): asked
     * again, it answers settled and sends nothing. Runs inside Ledger::atomically.
     *
     * @param list<array{user: int, items: array<string,int>, currants: int}> $back
     * @return array{status: string}
     */
    public static function mailBack(\Minn\Db $db, string $op, string $id, string $job, array $back, int $now, int $groupId = 0): array
    {
        $t = $db->table(self::REFUNDS);
        if ($db->row("SELECT refund_id FROM {$t} WHERE refund_id = ? AND op = ? FOR UPDATE", [$id, $op]) !== null) {
            return ['status' => 'settled'];
        }
        $group = $groupId > 0 ? $db->row('SELECT name, mode FROM ' . $db->table(Groups::TABLE) . ' WHERE id = ?', [$groupId]) : null;
        $groupName = $group !== null ? trim((string) $group['name']) : '';
        $isPrivate = $group !== null && (string) $group['mode'] === 'private';
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $letters = 0;
        foreach ($back as $b) {
            if ($groupName === '') {
                $text = self::BACK_TEXT;
            } elseif ($isPrivate && Groups::memberOf($db, $groupId, $b['user']) === null) {
                $text = self::backText(self::PRIVATE_GROUP);
            } else {
                $text = self::backText($groupName);
            }
            $letters += self::mail($db, $b['user'], $b['items'], $b['currants'], $text, $stamp);
        }
        $db->execute("INSERT INTO {$t} (refund_id, op, job_id, back, letters, created_at) VALUES (?, ?, ?, ?, ?, ?)", [$id, $op, $job, (string) json_encode($back, JSON_UNESCAPED_SLASHES), $letters, $stamp]);
        return ['status' => 'settled'];
    }

    /** Letters from nobody (GardenPayout::mail's), delivered at once: the items, then the currants. Returns how many. */
    public static function mail(\Minn\Db $db, int $user, array $items, int $currants, string $text, string $stamp): int
    {
        if ($user <= 0) {
            return 0;
        }
        $n = GardenPayout::mail($db, $user, $items, $text, $stamp);
        for ($left = $currants; $left > 0; $left -= LedgerMail::CURRANTS_MAX) {
            $db->execute('INSERT INTO ' . $db->table(LedgerMail::TABLE) . " (id, from_id, to_id, deliver_to, text, class_tsid, count, currants, postage, status, created_at, deliver_at) VALUES (?, 0, ?, ?, ?, '', 0, ?, 0, 'sent', ?, ?)",
                [bin2hex(random_bytes(8)), $user, $user, $text, min($left, LedgerMail::CURRANTS_MAX), $stamp, $stamp]);
            $n++;
        }
        return $n;
    }

    /**
     * A "back" list as the realtime server sends it, or null when it is not one.
     *
     * @return list<array{user: int, items: array<string,int>, currants: int}>|null
     */
    public static function back(mixed $raw): ?array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::BACK_USERS) {
            return null;
        }
        $out = [];
        foreach ($raw as $b) {
            $user = is_array($b) ? ($b['user'] ?? null) : null;
            $currants = is_array($b) ? ($b['currants'] ?? 0) : null;
            $items = is_array($b) ? ($b['items'] ?? []) : null;
            if (!is_int($user) || $user <= 0 || !is_int($currants) || $currants < 0 || $currants > self::BACK_CURRANTS || !is_array($items) || count($items) > self::BACK_CLASSES) {
                return null;
            }
            $clean = [];
            foreach ($items as $c => $n) {
                if (!is_string($c) || preg_match('/^[a-z0-9_]{1,64}$/', $c) !== 1 || !is_int($n) || $n < 0 || $n > self::BACK_COUNT) {
                    return null;
                }
                if ($n > 0) {
                    $clean[$c] = $n;
                }
            }
            $out[] = ['user' => $user, 'items' => $clean, 'currants' => $currants];
        }
        return $out;
    }

    private static function unix(mixed $at): int
    {
        $t = is_string($at) && $at !== '' ? strtotime($at . ' UTC') : false;
        return $t === false ? 0 : $t;
    }

    private function owns(int $group): bool
    {
        $n = $this->minn->db->value('SELECT COUNT(*) FROM ' . $this->minn->db->table(self::TABLE) . " WHERE group_id = ? AND status = 'built' AND orphan_at IS NULL", [$group]);
        return (int) $n > 0;
    }

    /** What the realtime server shows of a group (Groups::card's name and mode); a group since deleted keeps its id. */
    private function group(int $id): array
    {
        $row = $this->minn->db->row('SELECT name, mode FROM ' . $this->minn->db->table(Groups::TABLE) . ' WHERE id = ?', [$id]);
        return ['id' => $id, 'name' => $row === null ? '' : (string) $row['name'], 'private' => $row === null || $row['mode'] === 'private'];
    }
}
