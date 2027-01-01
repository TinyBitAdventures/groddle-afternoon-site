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
 * The game's chat kept for good (Austin 2026-11-04): the realtime server
 * stays the live relay and sends every channel and group line, every IM line
 * and every change to their reactions here in signed batches
 * (groddle-afternoon-server chatstore.go); this keeps them and serves them
 * to signed-in players, and carries a line written on the website's /chat/
 * to the server as a real channel line (webchat.go web_say).
 *
 *   POST chat/ingest {"entries":[…]}         the server's signed call (ServiceCall), idempotent:
 *                                            a line by its lid, an IM line by its pair, id and time; reactions as the whole set
 *   POST chat/line {"room","lid"}            the server's signed call: is that a kept line of the room (threads.go, R5)?
 *                                            {"status":"settled"} | {"status":"refused"}
 *   GET  chat/channels                       {"channels":[{"key","label","room"}],"silenced":[…]}  the ones this player may read
 *   GET  chat/channels/{key}?before=<lid>&limit=n           {"lines":[Line…] newest first,"more":bool}
 *   GET  chat/channels/{key}?after=<lid>&since=<ms>         {"lines":[Line…] oldest first,"changed":[{"lid","r"}],"now":ms}
 *   POST chat/channels/{key} {"text"}        said from the web: 201 {"line":Line} | 403/429 with the game's words
 *   GET  chat/ims/{with}?before_at=<ms>&limit=n             {"lines":[{"id","from","text","at","r","th"?}…] newest first,"more","blocked"}
 *   GET  chat/channels/{key}/threads/{lid}                  {"parent":Line|null,"lines":[Line…] oldest first,"now"}  a line's thread
 *   POST chat/channels/{key}/threads/{lid} {"text"}         a reply from the web (web_say with "parent"): 201 {"line":Line}
 *   GET  chat/ims/{with}/threads/{line}                     {"lines":[…] oldest first,"blocked"}  an IM line's thread, the two players only
 *   DELETE chat/channels/{key}/lines/{lid}                  administrators only: the line (or thread reply) deleted for everyone,
 *                                            {"status":"deleted","lid","parent","live":bool} | 404 groddle_chat_no_line
 *   DELETE chat/channels/{key}/lines/{lid}/own              the line's author, for ten minutes: the same, for everyone (key: greeters too)
 *
 *   key: global, help (Live Help: the newbie room under level 11, as the
 *   game), trade (with the Trade Channelling upgrade), group-<id> (a group's
 *   chat, for its members only: read and written here as in the game, Austin
 *   2026-12-02, idea I338; the server's web_say checks the group is one the
 *   site names as theirs, as channel_join does).
 *   Line: {"lid","id","name","text","at","web","r":[{"e","by":[{id,name}]}],"th"?:{"n","last":{id,name}}}
 *
 * Threads (Austin 2026-11-04, groddle-afternoon-server threads.go): a reply
 * under a line is kept with its parent (parent_lid, an IM's parent_id) and is
 * never a line of the channel or conversation: the lists above leave replies
 * out and give each line with replies its "th" (how many, who replied last),
 * counted as the reader may see them (replies by players they block left
 * out). A reply changes its parent's changed_ms, so a page polling with
 * since= sees the count move.
 *
 * Who reads what (Austin 2026-11-04: "keep game communication for logged in
 * users only"): every route but ingest needs a signed-in player (a
 * character; administrators too) with the REST nonce, and answers private,
 * no-store; nothing here is ever in a page a visitor or a crawler gets. Kept:
 * channel and group lines for good, IMs for good but private: an IM
 * conversation is answered to its two players only, never to an
 * administrator (no console route reads groddle_im_lines). Local and party
 * chat are not kept. Blocks apply on reading as they do live: lines by a
 * player you block are left out, and so are their reactions; an IM
 * conversation with a player either of you blocks answers nothing. A removed
 * account's lines are left out at once (no user row), and its rows go with
 * the account, as every groddle_* row keyed to it does (author_id, from_id).
 *
 * Deleting a line (Austin 2026-11-07: "as an admin I should be able to delete
 * mistakes like this"): an administrator (manage_options, as the console;
 * the menu's Delete line on /chat/ is drawn for them only, and this route
 * checks it) deletes a line of Global Chat, Live Help or the Trade Channel,
 * or a reply in a line's thread, for everyone. The row stays, marked
 * (deleted_ms, deleted_by), and every read here leaves it out: the lists,
 * the threads (a deleted line takes its replies out of sight with it), the
 * reply counts and the notifications. The realtime server's chat_delete
 * (groddle-afternoon-server chatdelete.go) takes it out of its history and
 * tells the game and the website's readers at once (chat_deleted); its chat
 * log keeps the line with who deleted it and when, for moderation, and the
 * console's log has one groddle_admin_actions line (kind chat_delete). A page
 * polling with since= gets the deleted lids in "gone". A line said a moment
 * ago may not be kept here yet: the server holds it and marks the row when its
 * line arrives (ingest "delete").
 *
 * A player deletes their own line for ten minutes after saying it (Austin 2026-12-24: "It leaves everyone's
 * screen. You still see it in the console."): deleteOwnLine, in every channel, group and thread they may edit
 * in. It goes the same way (the server's chat_delete_own, groddle-afternoon-server chatdelete_own.go), its
 * earlier versions out of reach with it, and nothing is wiped: the row stays with deleted_by its own author,
 * its revisions stay, the chat log marks every version deleted by its author, and a report keeps its copy.
 *
 * A deleted line's words go after 30 days (register G568, Austin 2026-11-07),
 * as the realtime server's chat log keeps a day's file 30 days (chatlog.go,
 * deleted.jsonl pruned the same): clearDeletedText empties the row's text,
 * and the text of every reply hidden with it, once deleted_ms is 30 days old,
 * and takes the words out of the console's record of the deletion
 * (groddle_admin_actions chat_delete: text "", cleared true). What stays is
 * the record: the row, who said it (author_id, name), when, which room, when
 * it was deleted and by whom (deleted_ms, deleted_by), and the console's line
 * naming the administrator, the player and the channel. The site has no
 * scheduled job of its own (Minn gives an extension no cron seam), so it runs
 * from the chat routes that run anyway, at most once an hour (option
 * groddle_chat_clear_next): the realtime server's batches (ingest, every few
 * seconds while anyone chats) and an administrator's delete.
 */
final readonly class ChatHistory
{
    public const LINES = 'groddle_chat_lines';
    public const REVISIONS = 'groddle_chat_line_revisions';
    public const IMS = 'groddle_im_lines';
    public const IM_REVISIONS = 'groddle_im_line_revisions';
    public const KNOCKS = 'groddle_mod_knocks';

    public const PAGE = 50;
    public const PAGE_MAX = 100;
    /** Entries one ingest takes (the server sends at most 200). */
    public const INGEST_MAX = 500;
    public const TEXT_MAX = 1000;

    /** The most lines a message keeps (cleanLines; the server's chat_lines.go maxChatLines). */
    public const LINES_MAX = 8;
    /** Edit rate limit per player per minute (aligned with chat/IM burst rates). */
    public const EDIT_LIMIT = 12;
    public const EDIT_WINDOW = 60;
    /** Maximum stored revisions per line (matches chatedit.go / imedit.go). */
    public const EDIT_REVISIONS_MAX = 50;
    /** How long after saying a line its author may delete it, ms (chatdelete_own.go chatDeleteOwnFor; the pages' DELETE_OWN_MS). */
    public const DELETE_OWN_MS = 600_000;
    /** deleteOwnLine's rate, per player per minute: the edits' own. */
    public const DELETE_OWN_LIMIT = 12;

    /** The channels by the website's key: [the game's label, the server's channel word]. */
    public const CHANNELS = ['global' => 'Global Chat', 'help' => 'Live Help', 'trade' => 'Trade Channel'];

    /**
     * The rooms a line is kept for. "greeters" (the Greeters channel, Greeters) is kept like the others, for the
     * record and moderation, but is no website channel (not in CHANNELS), so /chat/ never reads or posts it.
     */
    private const ROOM = '/^(?:global|help|newbie|trade|greeters|group:[1-9]\d{0,18})$/';

    /** Who may delete a channel line: the administrators, as the console (AdminConsole). */
    private const ADMIN = 'manage_options';

    /** Days before a deleted line's words are cleared; 0 keeps deleted text forever (Austin 2026-12-20). */
    public const DELETED_KEEP_DAYS = 0;
    /** clearDeletedText runs at most this often (seconds); the option holds when it is next due (unix seconds). */
    public const CLEAR_EVERY = 3600;
    public const CLEAR_OPTION = 'groddle_chat_clear_next';

    public function __construct(private Seams $minn)
    {
    }

    // —— The server's batches ——

    #[Route(Method::Post, '/groddle/v1/chat/ingest', policy: new Policy(Access::Public))]
    public function ingest(Request $request): Response
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', '/groddle/v1/chat/ingest', $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $entries = $request->json()['entries'] ?? null;
        if (!is_array($entries) || !array_is_list($entries) || count($entries) > self::INGEST_MAX) {
            throw new RestError('groddle_chat_bad', 'Not a batch.', 400);
        }
        $db = $this->minn->db;
        $stored = 0;
        Ledger::atomically($db, function () use ($db, $entries, &$stored): void {
            foreach ($entries as $e) {
                $stored += self::store($db, is_array($e) ? $e : []);
            }
        });
        // The words of lines deleted 30 days ago go (G568), at most once an hour.
        self::clearWhenDue($this->minn->site, $db, Community::ms());
        return Response::json(['status' => 'ok', 'stored' => $stored]);
    }

    /**
     * R5 (G1025): whether a line is kept here as a line of a room (not a thread reply, not deleted), for
     * the realtime server's threads.go: a reply in the game to a line older than the server's own history
     * (or from before a restart) goes when the line is here. The server's signed call (ServiceCall), as
     * ingest; the room is the one the player has the channel open in, so nothing is told that the player
     * could not read. 200 {"status":"settled"} kept | {"status":"refused"} not kept.
     */
    #[Route(Method::Post, '/groddle/v1/chat/line', policy: new Policy(Access::Public))]
    public function line(Request $request): Response
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', '/groddle/v1/chat/line', $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $body = $request->json();
        $room = $body['room'] ?? null;
        $lid = $body['lid'] ?? null;
        if (!is_string($room) || preg_match(self::ROOM, $room) !== 1 || !is_int($lid) || $lid <= 0) {
            throw new RestError('groddle_chat_bad', 'Not a line.', 400);
        }
        $row = $this->minn->db->row('SELECT parent_lid, deleted_ms FROM ' . $this->minn->db->table(self::LINES) . ' WHERE room = ? AND lid = ?', [$room, $lid]);
        $kept = $row !== null && (int) $row['parent_lid'] === 0 && (int) $row['deleted_ms'] === 0;
        return self::private(Response::json(['status' => $kept ? 'settled' : 'refused']));
    }

    /**
     * Older channel and thread lines kept here for reactions (groddle-afternoon-server reactions.go):
     * returns room, kind ('channel' or 'thread'), author and current reactions (never message text)
     * so players can react to lines older than the realtime server's in-memory cache or before a restart.
     */
    #[Route(Method::Post, '/groddle/v1/chat/react-line', policy: new Policy(Access::Public))]
    public function reactLine(Request $request): Response
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', '/groddle/v1/chat/react-line', $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $body = $request->json();
        $lid = $body['lid'] ?? null;
        if (!is_int($lid) || $lid <= 0) {
            throw new RestError('groddle_chat_bad', 'Not a line.', 400);
        }
        $row = $this->minn->db->row('SELECT room, author_id, parent_lid, reactions, deleted_ms FROM ' . $this->minn->db->table(self::LINES) . ' WHERE lid = ?', [$lid]);
        if ($row === null || (int) $row['deleted_ms'] !== 0) {
            return self::private(Response::json(['status' => 'refused']));
        }
        $names = $this->names([$row]);
        return self::private(Response::json([
            'status' => 'settled',
            'room' => (string) $row['room'],
            'kind' => (int) $row['parent_lid'] > 0 ? 'thread' : 'channel',
            'author' => (int) $row['author_id'],
            'r' => self::reactionsOut((string) ($row['reactions'] ?? ''), $names, []),
        ]));
    }

    /**
     * Older IM lines kept here for reactions (groddle-afternoon-server im.go): returns sender, at_ms
     * and current reactions (never IM text) so either side of a conversation can react to lines older
     * than -im-file's window.
     */
    #[Route(Method::Post, '/groddle/v1/chat/im-react-line', policy: new Policy(Access::Public))]
    public function imReactLine(Request $request): Response
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null || !ServiceCall::verify($request->header(ServiceCall::HEADER), 'POST', '/groddle/v1/chat/im-react-line', $request->body, $secret, time())) {
            throw new RestError('groddle_service_unsigned', 'Not signed.', 401);
        }
        $body = $request->json();
        $a = $body['a'] ?? null;
        $b = $body['b'] ?? null;
        $line = $body['line'] ?? null;
        if (!is_int($a) || !is_int($b) || $a <= 0 || $b <= $a || !is_int($line) || $line <= 0) {
            throw new RestError('groddle_chat_bad', 'Not a line.', 400);
        }
        $row = $this->minn->db->row('SELECT from_id, at_ms, reactions FROM ' . $this->minn->db->table(self::IMS) . ' WHERE a_id = ? AND b_id = ? AND line_id = ? AND deleted_ms = 0 ORDER BY at_ms DESC, id DESC LIMIT 1', [$a, $b, $line]);
        if ($row === null) {
            return self::private(Response::json(['status' => 'refused']));
        }
        $names = (new Characters($this->minn->db))->namesOf([$a, $b]);
        return self::private(Response::json([
            'status' => 'settled',
            'from' => (int) $row['from_id'],
            'at' => (int) $row['at_ms'],
            'r' => self::reactionsOut((string) ($row['reactions'] ?? ''), $names, []),
        ]));
    }

    /**
     * Runs clearDeletedText when it is due (CLEAR_OPTION, at most once every CLEAR_EVERY seconds) and
     * says what it cleared; null when it was not due.
     *
     * @return array{lines: int, replies: int, actions: int}|null
     */
    public static function clearWhenDue(\Minn\Content\Site $site, \Minn\Db $db, int $nowMs, ?int $keepDays = null): ?array
    {
        $days = $keepDays ?? self::DELETED_KEEP_DAYS;
        if ($days <= 0) {
            return null;
        }
        $now = intdiv($nowMs, 1000);
        if ((int) ($site->option(self::CLEAR_OPTION) ?? 0) > $now) {
            return null;
        }
        $site->setOption(self::CLEAR_OPTION, (string) ($now + self::CLEAR_EVERY));
        return self::clearDeletedText($db, $nowMs, $days);
    }

    /**
     * The words of every line an administrator deleted $keepDays ago or more, and of the
     * replies hidden with it, cleared (text ""); the console's record of the deletion loses its copy of
     * the words too. Everything else stays: the row, its author and time, deleted_ms and deleted_by, and
     * the console's line. When $keepDays (default DELETED_KEEP_DAYS) is <= 0, nothing is ever cleared.
     * Idempotent: a cleared row is not touched again.
     *
     * @return array{lines: int, replies: int, actions: int} rows cleared now
     */
    public static function clearDeletedText(\Minn\Db $db, int $nowMs, ?int $keepDays = null): array
    {
        $days = $keepDays ?? self::DELETED_KEEP_DAYS;
        if ($days <= 0) {
            return ['lines' => 0, 'replies' => 0, 'actions' => 0];
        }
        $cutoff = $nowMs - $days * 86_400_000;
        if ($cutoff <= 0) {
            return ['lines' => 0, 'replies' => 0, 'actions' => 0];
        }
        $t = $db->table(self::LINES);
        $rev = $db->table(self::REVISIONS);
        // Never wipe deleted chat text or revisions for any account under an active Safety Hold.
        $held = Moderation::heldUserIds($db);
        $notHeldL = $held === [] ? '' : ' AND l.author_id NOT IN (' . implode(',', $held) . ')';
        $notHeldR = $held === [] ? '' : ' AND r.author_id NOT IN (' . implode(',', $held) . ') AND p.author_id NOT IN (' . implode(',', $held) . ')';
        $notHeld = $held === [] ? '' : ' AND author_id NOT IN (' . implode(',', $held) . ')';
        // Clear revision histories of deleted lines (and hidden replies under deleted parents) too, if the table exists.
        if ($db->value('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1', [$rev]) !== null) {
            $db->execute("DELETE v FROM {$rev} v JOIN {$t} r ON r.lid = v.lid JOIN {$t} p ON p.room = r.room AND p.lid = r.parent_lid WHERE p.deleted_ms > 0 AND p.deleted_ms <= ? AND r.parent_lid > 0{$notHeldR}", [$cutoff]);
            $db->execute("DELETE v FROM {$rev} v JOIN {$t} l ON l.lid = v.lid WHERE l.deleted_ms > 0 AND l.deleted_ms <= ?{$notHeldL}", [$cutoff]);
        }
        // The replies under a deleted line, hidden with it (they keep their own deleted_ms: the line above is the deleted one).
        $replies = $db->execute("UPDATE {$t} r JOIN {$t} p ON p.room = r.room AND p.lid = r.parent_lid SET r.text = '' WHERE p.deleted_ms > 0 AND p.deleted_ms <= ? AND r.parent_lid > 0 AND r.text <> ''{$notHeldR}", [$cutoff]);
        $lines = $db->execute("UPDATE {$t} SET text = '' WHERE deleted_ms > 0 AND deleted_ms <= ? AND text <> ''{$notHeld}", [$cutoff]);
        // The console's record of each deletion (deleteLine's recordAction) kept the first words.
        $a = $db->table(AdminConsole::ACTIONS);
        $actions = 0;
        $rows = $db->rows("SELECT id, detail FROM {$a} WHERE kind = 'chat_delete' AND at <= ? AND detail NOT LIKE ? ORDER BY id LIMIT 1000", [gmdate('Y-m-d H:i:s', intdiv($cutoff, 1000)), '%"cleared":true%']);
        foreach ($rows as $row) {
            $d = json_decode((string) $row['detail'], true);
            if (!is_array($d)) {
                continue;
            }
            $d['text'] = '';
            $d['cleared'] = true;
            $actions += $db->execute("UPDATE {$a} SET detail = ? WHERE id = ?", [(string) json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int) $row['id']]);
        }
        return ['lines' => $lines, 'replies' => $replies, 'actions' => $actions];
    }

    /** One entry into the tables; 1 when it changed something. Bad entries are skipped (the batch still lands). @param array<string, mixed> $e */
    public static function store(\Minn\Db $db, array $e): int
    {
        $ms = Community::ms();
        $int = static fn (mixed $v): int => is_int($v) && $v > 0 ? $v : 0;
        $react = static fn (mixed $r): ?string => self::reactionsJson($r);
        switch ($e['k'] ?? '') {
            case 'line':
                $lid = $int($e['lid'] ?? null);
                $id = $int($e['id'] ?? null);
                $room = is_string($e['room'] ?? null) && preg_match(self::ROOM, $e['room']) === 1 ? $e['room'] : '';
                $text = is_string($e['text'] ?? null) ? mb_substr($e['text'], 0, self::TEXT_MAX) : '';
                if ($lid === 0 || $id === 0 || $room === '' || $text === '') {
                    return 0;
                }
                $parent = $int($e['parent'] ?? null);
                $n = $db->execute('INSERT IGNORE INTO ' . $db->table(self::LINES) . ' (lid, room, author_id, name, text, at_ms, web, changed_ms, parent_lid) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                    $lid, $room, $id, mb_substr(is_string($e['name'] ?? null) ? $e['name'] : '', 0, 80), $text, $int($e['at'] ?? null), ($e['web'] ?? false) === true ? 1 : 0, $ms, $parent,
                ]);
                if ($n > 0 && $parent > 0) {
                    // The parent's count moved: a reader polling with since= gets it again.
                    $db->execute('UPDATE ' . $db->table(self::LINES) . ' SET changed_ms = ? WHERE lid = ? AND room = ?', [$ms, $parent, $room]);
                }
                return $n;
            case 'delete':
                // An administrator or its author deleted it (chatdelete.go, chatdelete_own.go; the routes here mark it first when they can).
                $lid = $int($e['lid'] ?? null);
                if ($lid === 0) {
                    return 0;
                }
                return self::markDeleted($db, $lid, $int($e['by'] ?? null), $int($e['at'] ?? null) ?: $ms);
            case 'edit':
                // The author edited a line (chatedit.go; editLine stores it first when the row is already here).
                $lid = $int($e['lid'] ?? null);
                $text = is_string($e['text'] ?? null) ? mb_substr($e['text'], 0, self::TEXT_MAX) : '';
                $prev = is_string($e['prev'] ?? null) ? mb_substr($e['prev'], 0, self::TEXT_MAX) : '';
                $at = $int($e['at'] ?? null) ?: $ms;
                $prevAt = $int($e['prev_at'] ?? null);
                if ($lid === 0 || $text === '') {
                    return 0;
                }
                return self::applyEdit($db, $lid, $prev, $text, $prevAt, $at);
            case 'read':
                // How far a player has read a chat (chat_places.go; ChatPlaces gives it to nobody but them).
                [$id, $lid, $room] = [$int($e['id'] ?? null), $int($e['lid'] ?? null), is_string($e['room'] ?? null) ? $e['room'] : ''];
                return $id === 0 || $lid === 0 || preg_match(self::ROOM, $room) !== 1 ? 0 : ChatPlaces::keep($db, $id, $room, $lid);
            case 'react':
                $lid = $int($e['lid'] ?? null);
                $r = $react($e['r'] ?? null);
                if ($lid === 0 || $r === null) {
                    return 0;
                }
                return $db->execute('UPDATE ' . $db->table(self::LINES) . ' SET reactions = ?, changed_ms = ? WHERE lid = ?', [$r, $ms, $lid]);
            case 'im':
                [$a, $b] = [$int($e['a'] ?? null), $int($e['b'] ?? null)];
                $from = $int($e['from'] ?? null);
                $text = is_string($e['text'] ?? null) ? mb_substr($e['text'], 0, self::TEXT_MAX) : '';
                if ($a === 0 || $b <= $a || ($from !== $a && $from !== $b) || $int($e['line'] ?? null) === 0 || $text === '') {
                    return 0;
                }
                return $db->execute('INSERT IGNORE INTO ' . $db->table(self::IMS) . ' (a_id, b_id, line_id, from_id, text, at_ms, parent_id) VALUES (?, ?, ?, ?, ?, ?, ?)', [$a, $b, $e['line'], $from, $text, $int($e['at'] ?? null), $int($e['parent'] ?? null)]);
            case 'purge':
                // A moderator purged what a player said (groddle-afternoon-server moderation.go; Moderation marks first when it can).
                $id = $int($e['id'] ?? null);
                return $id === 0 ? 0 : array_sum(self::purge($db, $id, is_int($e['at'] ?? null) && $e['at'] >= 0 ? $e['at'] : 0, $int($e['by'] ?? null)));
            case 'flag':
                // A moderation signal with no words in it (groddle-afternoon-server modsignals.go).
                return ModReports::flag($db, $int($e['id'] ?? null), is_string($e['signal'] ?? null) ? $e['signal'] : '', $int($e['n'] ?? null), $int($e['window'] ?? null));
            case 'knock':
                // Door knock metadata for moderation audit (groddle-afternoon-server homes.go -> modsignals.go).
                $knocker = $int($e['id'] ?? null);
                $owner = $int($e['owner'] ?? null);
                $place = is_string($e['place'] ?? null) ? substr(preg_replace('/[^a-z]/', '', $e['place']) ?? '', 0, 16) : '';
                $outcome = is_string($e['outcome'] ?? null) ? substr(preg_replace('/[^a-z_]/', '', $e['outcome']) ?? '', 0, 16) : '';
                $at = $int($e['at'] ?? null) ?: $ms;
                if ($knocker === 0 || $owner === 0 || $knocker === $owner || $outcome === '') {
                    return 0;
                }
                $kt = $db->table(self::KNOCKS);
                if ($db->value('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1', [$kt]) === null) {
                    return 0;
                }
                return $db->execute("INSERT INTO {$kt} (knocker_id, owner_id, place, outcome, at_ms) VALUES (?, ?, ?, ?, ?)", [$knocker, $owner, $place, $outcome, $at]);
            case 'im_react':
                [$a, $b] = [$int($e['a'] ?? null), $int($e['b'] ?? null)];
                $r = $react($e['r'] ?? null);
                if ($a === 0 || $b <= $a || $int($e['line'] ?? null) === 0 || $r === null) {
                    return 0;
                }
                return $db->execute('UPDATE ' . $db->table(self::IMS) . ' SET reactions = ? WHERE a_id = ? AND b_id = ? AND line_id = ? AND at_ms = ?', [$r, $a, $b, $e['line'], $int($e['at'] ?? null)]);
            case 'im_edit':
                // The author edited an IM line (imedit.go; editImLine stores it first when the row is already here).
                [$a, $b] = [$int($e['a'] ?? null), $int($e['b'] ?? null)];
                $lineId = $int($e['line'] ?? null);
                $text = is_string($e['text'] ?? null) ? mb_substr($e['text'], 0, self::TEXT_MAX) : '';
                $prev = is_string($e['prev'] ?? null) ? mb_substr($e['prev'], 0, self::TEXT_MAX) : '';
                $at = $int($e['at'] ?? null) ?: $ms;
                $prevAt = $int($e['prev_at'] ?? null);
                $lineAt = $int($e['line_at'] ?? null);
                if ($a === 0 || $b <= $a || $lineId === 0 || $text === '') {
                    return 0;
                }
                return self::applyImEdit($db, $a, $b, $lineId, $lineAt, $prev, $text, $prevAt, $at);
        }
        return 0;
    }

    /** Marks a kept line deleted (once: the first deletion's time and whose it was stay; $by its own author: they did it); 1 when it did. */
    public static function markDeleted(\Minn\Db $db, int $lid, int $by, int $atMs): int
    {
        $t = $db->table(self::LINES);
        $row = $db->row("SELECT room, parent_lid FROM {$t} WHERE lid = ? AND deleted_ms = 0", [$lid]);
        if ($row === null) {
            return 0;
        }
        $ms = Community::ms();
        $n = $db->execute("UPDATE {$t} SET deleted_ms = ?, deleted_by = ?, changed_ms = ? WHERE lid = ? AND deleted_ms = 0", [max(1, $atMs), $by, $ms, $lid]);
        if ($n > 0 && (int) $row['parent_lid'] > 0) {
            // The parent's count moved: a reader polling with since= gets it again.
            $db->execute("UPDATE {$t} SET changed_ms = ? WHERE lid = ? AND room = ?", [$ms, (int) $row['parent_lid'], (string) $row['room']]);
        }
        return $n;
    }

    /**
     * A moderator's purge (Moderation::purge, and the realtime server's chat store "purge"): every
     * channel, group and thread line the player wrote since $sinceMs (0: all) marked deleted, as an
     * administrator's delete is (out of every read; the words go after DELETED_KEEP_DAYS), and every IM
     * line they sent marked deleted with its words emptied at once: an IM is private, so nobody, the
     * moderator included, reads a purged one, and none is kept for evidence. Idempotent; counts only.
     *
     * @return array{lines: int, ims: int}
     */
    public static function purge(\Minn\Db $db, int $player, int $sinceMs, int $by): array
    {
        if ($player <= 0) {
            return ['lines' => 0, 'ims' => 0];
        }
        $ms = Community::ms();
        $t = $db->table(self::LINES);
        $parents = $db->rows("SELECT DISTINCT room, parent_lid FROM {$t} WHERE author_id = ? AND at_ms >= ? AND deleted_ms = 0 AND parent_lid > 0", [$player, $sinceMs]);
        $lines = $db->execute("UPDATE {$t} SET deleted_ms = ?, deleted_by = ?, changed_ms = ? WHERE author_id = ? AND at_ms >= ? AND deleted_ms = 0", [$ms, $by, $ms, $player, $sinceMs]);
        foreach ($parents as $p) {
            // The thread's count moved: a reader polling with since= gets the parent again.
            $db->execute("UPDATE {$t} SET changed_ms = ? WHERE lid = ? AND room = ?", [$ms, (int) $p['parent_lid'], (string) $p['room']]);
        }
        (new \Minn\Content\Users($db))->deleteMeta($player, StatusWords::META); // the words beside their name too
        $imTable = $db->table(self::IMS);
        $imRev = $db->table(self::IM_REVISIONS);
        if ($db->value('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1', [$imRev]) !== null) {
            $db->execute("DELETE v FROM {$imRev} v JOIN {$imTable} i ON i.a_id = v.a_id AND i.b_id = v.b_id AND i.line_id = v.line_id AND i.at_ms = v.line_at_ms WHERE i.from_id = ? AND i.at_ms >= ?", [$player, $sinceMs]);
        }
        $ims = $db->execute("UPDATE {$imTable} SET text = '', reactions = NULL, deleted_ms = ?, deleted_by = ? WHERE from_id = ? AND at_ms >= ? AND deleted_ms = 0", [$ms, $by, $player, $sinceMs]);
        return ['lines' => $lines, 'ims' => $ims];
    }

    /**
     * Content-free IM traffic counts per (a_id, b_id, from_id) since $sinceMs for moderation behavioral audit.
     * Strictly metadata (counts & player IDs only): never selects text.
     *
     * @return list<array<string, mixed>>
     */
    public static function imPairCounts(\Minn\Db $db, int $sinceMs): array
    {
        $t = $db->table(self::IMS);
        return $db->rows(
            "SELECT a_id, b_id, from_id, COUNT(*) AS n FROM {$t} WHERE at_ms >= ? AND deleted_ms = 0 GROUP BY a_id, b_id, from_id",
            [$sinceMs]
        );
    }

    /**
     * Content-free IM partner counts for one player since $sinceMs for moderation behavioral audit.
     * Strictly metadata (counts, player IDs & timestamps only): never selects text.
     *
     * @return list<array<string, mixed>>
     */
    public static function imPlayerPairCounts(\Minn\Db $db, int $uid, int $sinceMs): array
    {
        $t = $db->table(self::IMS);
        return $db->rows(
            "SELECT a_id, b_id, from_id, COUNT(*) AS n, MAX(at_ms) AS last_at FROM {$t} WHERE (a_id = ? OR b_id = ?) AND at_ms >= ? AND deleted_ms = 0 GROUP BY a_id, b_id, from_id",
            [$uid, $uid, $sinceMs]
        );
    }

    /** A reaction set as kept: [{e, by:[ids]}], known reactions only, each player once; null when it is not a set. */
    public static function reactionsJson(mixed $r): ?string
    {
        if (!is_array($r) || !array_is_list($r)) {
            return null;
        }
        $out = [];
        foreach ($r as $x) {
            $e = is_array($x) ? ($x['e'] ?? null) : null;
            $by = is_array($x) ? ($x['by'] ?? null) : null;
            if (!CommunityText::isReaction($e) || !is_array($by)) {
                continue;
            }
            $ids = array_values(array_unique(array_filter($by, static fn (mixed $id): bool => is_int($id) && $id > 0)));
            if ($ids !== []) {
                $out[] = ['e' => $e, 'by' => $ids];
            }
        }
        return (string) json_encode($out);
    }

    // —— Reading ——

    #[Route(Method::Get, '/groddle/v1/chat/channels', policy: new Policy(Access::SignedIn))]
    public function channels(Request $request): Response
    {
        $me = $this->player();
        $c = (new Groups($this->minn))->channels($me);
        $out = [];
        foreach (self::CHANNELS as $key => $label) {
            $room = $this->roomFor($key, $c);
            if ($room !== null) {
                $out[] = ['key' => $key, 'label' => $label, 'room' => $room];
            }
        }
        return self::private(Response::json(['channels' => $out, 'silenced' => $c['silenced']]));
    }

    #[Route(Method::Get, '/groddle/v1/chat/channels/{key:global|help|trade|group-[1-9][0-9]{0,18}}', policy: new Policy(Access::SignedIn))]
    public function lines(Request $request, string $key): Response
    {
        $me = $this->player();
        $room = $this->readable($me, $key) ?? throw new RestError('groddle_chat_closed', 'That chat is not open to you.', 403);
        $db = $this->minn->db;
        $t = $db->table(self::LINES);
        $users = $db->table('users');
        $blocks = $this->blocks($me, BuddyChats::isRoom($room));
        $notBlocked = $blocks === [] ? '' : ' AND l.author_id NOT IN (' . implode(',', array_keys($blocks)) . ')';
        $from = "FROM {$t} l JOIN {$users} u ON u.ID = l.author_id WHERE l.room = ? AND l.parent_lid = 0 AND l.deleted_ms = 0{$notBlocked}";
        $after = $request->query('after');
        // ?html=1: each line also drawn as the website's /chat/ shows it (CommunityPages::channelLineHtml).
        $hosts = CommunityText::homeHosts($this->minn->request->host);
        $draw = $request->query('html') === '1'
            ? static fn (array $l): array => $l + ['html' => CommunityPages::channelLineHtml($l, $me, $hosts)]
            : static fn (array $l): array => $l;
        if ($after !== null) {
            $rows = $db->rows("SELECT l.* {$from} AND l.lid > ? ORDER BY l.lid ASC LIMIT " . self::PAGE_MAX, [$room, max(0, (int) $after)]);
            $since = max(0, (int) ($request->query('since') ?? '0'));
            $changed = $since > 0 ? $db->rows("SELECT l.* {$from} AND l.changed_ms > ? AND l.lid <= ? ORDER BY l.lid DESC LIMIT 200", [$room, $since, max(0, (int) $after)]) : [];
            $names = $this->names([...$rows, ...$changed]);
            $th = $this->threadSums($room, array_map(static fn (array $r): int => (int) $r['lid'], [...$rows, ...$changed]), $blocks);
            // Lines (and thread replies) deleted since the page last asked: it takes them away.
            $gone = $since > 0 ? array_map(static fn (array $r): array => ['lid' => (int) $r['lid'], 'parent' => (int) $r['parent_lid']], $db->rows("SELECT lid, parent_lid FROM {$t} WHERE room = ? AND changed_ms > ? AND deleted_ms > 0 ORDER BY lid DESC LIMIT 200", [$room, $since])) : [];
            return self::private(Response::json([
                'lines' => array_map(static fn (array $r): array => $draw(self::lineOut($r, $names, $blocks, $th)), $rows),
                'changed' => array_map(static fn (array $r): array => $draw(self::lineOut($r, $names, $blocks, $th)), $changed),
                'gone' => $gone,
                'now' => Community::ms(),
            ]));
        }
        $limit = min(self::PAGE_MAX, max(1, (int) ($request->query('limit') ?? (string) self::PAGE)));
        $before = $request->query('before');
        [$lines, $more] = $this->latest($me, $room, $before === null ? null : max(0, (int) $before), $limit);
        return self::private(Response::json(['lines' => array_map($draw, $lines), 'more' => $more, 'now' => Community::ms()]));
    }

    /**
     * A room's lines for a reader, newest first: before a lid (null: the newest), at most $limit, and
     * whether there are more (CommunityPages draws the first page with this).
     *
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    public function latest(int $me, string $room, ?int $before, int $limit): array
    {
        $db = $this->minn->db;
        $blocks = $this->blocks($me, BuddyChats::isRoom($room));
        $notBlocked = $blocks === [] ? '' : ' AND l.author_id NOT IN (' . implode(',', array_keys($blocks)) . ')';
        $from = 'FROM ' . $db->table(self::LINES) . ' l JOIN ' . $db->table('users') . " u ON u.ID = l.author_id WHERE l.room = ? AND l.parent_lid = 0 AND l.deleted_ms = 0{$notBlocked}";
        $rows = $before !== null
            ? $db->rows("SELECT l.* {$from} AND l.lid < ? ORDER BY l.lid DESC LIMIT " . ($limit + 1), [$room, $before])
            : $db->rows("SELECT l.* {$from} ORDER BY l.lid DESC LIMIT " . ($limit + 1), [$room]);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $names = $this->names($rows);
        $th = $this->threadSums($room, array_map(static fn (array $r): int => (int) $r['lid'], $rows), $blocks);
        return [array_map(static fn (array $r): array => self::lineOut($r, $names, $blocks, $th), $rows), $more];
    }

    /**
     * The channels a reader may read on the website, key => [label, room] (Global, Live Help, and the
     * Trade Channel with the upgrade); none for a reader who is not a player.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public function open(int $me): array
    {
        if ($me <= 0) {
            return [];
        }
        try {
            $this->playerCheck($me);
        } catch (RestError) {
            return [];
        }
        $c = (new Groups($this->minn))->channels($me);
        $out = [];
        foreach (self::CHANNELS as $key => $label) {
            $room = $this->roomFor($key, $c);
            if ($room !== null) {
                $out[$key] = [$label, $room];
            }
        }
        return $out;
    }

    /**
     * The chats of the groups a player is in, by group id: [the group's name, its room], by name as the
     * game's Groups list has them (Groups::answer); none for a reader who is not a player. /chat/ lists
     * them under Groups (Austin 2026-12-02, idea I338: "I'd like to be able to check in on group chats
     * here, too."). A group is never listed, read or written by a player outside it. Their private chats with
     * buddies come after them (BuddyChats, ids above its BASE), but for a reader who may not see those ($private
     * false: ChatSearch).
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function groupChats(int $me, bool $private = true): array
    {
        if ($me <= 0) {
            return [];
        }
        try {
            $this->playerCheck($me);
        } catch (RestError) {
            return [];
        }
        $db = $this->minn->db;
        $out = [];
        foreach ($db->rows('SELECT g.id, g.name FROM ' . $db->table(Groups::MEMBERS) . ' m JOIN ' . $db->table(Groups::TABLE) . ' g ON g.id = m.group_id WHERE m.user_id = ? ORDER BY g.name_key ASC, g.id ASC', [$me]) as $r) {
            $out[(int) $r['id']] = [(string) $r['name'], 'group:' . (int) $r['id']];
        }
        foreach ($private ? BuddyChats::of($db, $me) : [] as $c) {
            $out[$c['id']] = [BuddyChats::label($c, $me), 'group:' . $c['id']];
        }
        return $out;
    }

    /** A line written on the website: the server makes it a real channel line (webchat.go web_say). */
    #[Route(Method::Post, '/groddle/v1/chat/channels/{key:global|help|trade|group-[1-9][0-9]{0,18}}', policy: new Policy(Access::SignedIn))]
    public function say(Request $request, string $key): Response
    {
        return $this->sayFrom($request, $this->player(), $key, 0, false);
    }

    /** A line (or, with a parent, a thread reply) said from the website, through the realtime server. */
    private function sayFrom(Request $request, int $me, string $key, int $parent, bool $kept): Response
    {
        $text = $request->json()['text'] ?? '';
        $l = $this->sayLine($me, $key, is_string($text) ? $text : '', $parent, $kept);
        return self::private(Response::json(['line' => $l + ['html' => CommunityPages::channelLineHtml($l, $me, CommunityText::homeHosts($this->minn->request->host), $parent === 0)]], 201));
    }

    /**
     * The player says a line in a chat, under every rule of saying one; a refusal is thrown.
     *
     * @return array<string, mixed> the line as it was said
     */
    public function sayLine(int $me, string $key, string $text, int $parent = 0, bool $kept = false): array
    {
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $c = (new Groups($this->minn))->channels($me);
        // A group's chat: its members only (readable), as the game's channel_join (channels.go roomFor).
        $group = preg_match('/^group-([1-9]\d{0,18})$/', $key, $g) === 1 ? (int) $g[1] : 0;
        if ($group > 0 ? $this->readable($me, $key) === null : $this->roomFor($key, $c) === null) {
            throw new RestError('groddle_chat_closed', $key === 'trade' ? 'The Trade Channel needs the Trade Channelling upgrade.' : 'That chat is not open to you.', 403);
        }
        $text = self::cleanLines($text);
        if ($text === '') {
            throw new RestError('groddle_chat_blank', 'Write something first.', 400);
        }
        $rooms = ['global', $c['help']];
        if ($c['trade']) {
            $rooms[] = 'trade';
        }
        $name = (new Characters($db))->namesOf([$me])[$me] ?? '';
        $silence = array_values(array_unique([...$c['silenced'], ...Moderation::silenced($db, $me)])); // a moderator's silence too
        $call = ['player' => $me, 'name' => $name, 'channel' => $group > 0 ? "group:{$group}" : $key, 'rooms' => implode(',', $rooms), 'silence' => implode(',', $silence), 'text' => mb_substr($text, 0, self::TEXT_MAX)];
        if ($group > 0) {
            // The groups the player is in, the token's g (the server opens group:<id> only when it is one of them).
            $call['groups'] = array_keys($this->groupChats($me));
        }
        if ($parent > 0) {
            $call['parent'] = $parent;
            $call['kept'] = $kept;
        }
        // I922: slow mode, which holds neither the team nor its chat helpers (chat_slow.go).
        $slow = $group > 0 ? '' : ChatHelpers::slowWords($this->minn->site);
        if ($slow !== '') {
            $call['slow'] = $slow;
            $call['free'] = ChatHelpers::role($db, $me) !== '';
        }
        $answer = (new RealtimeCall($this->minn))->post('web_say', $call);
        return match ($answer['status'] ?? null) {
            'sent' => self::sentLine(is_array($answer['line'] ?? null) ? $answer['line'] : []),
            'silenced' => throw new RestError('groddle_chat_silenced', is_string($answer['message'] ?? null) ? $answer['message'] : 'Sorry, you\'re currently suspended from this chat.', 403),
            'slow_down' => throw new RestError('groddle_chat_slow', 'Slow down a little.', 429),
            'slow_mode' => throw new RestError('groddle_chat_slow', is_string($answer['message'] ?? null) ? $answer['message'] : 'Slow mode is on here. Wait a little.', 429),
            'banned' => throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403),
            'closed' => throw new RestError('groddle_chat_closed', 'That chat is not open to you.', 403),
            'no_line' => throw new RestError('groddle_chat_no_line', 'That line is not there to reply to.', 404),
            default => throw new RestError('groddle_chat_down', 'The game\'s chat is not answering. Try again in a moment.', 503),
        };
    }

    /**
     * The reader's IM conversations, newest first (the drawer's Chats list on the website): the other
     * player, whether they are a buddy either way, the last line of the conversation (not a thread
     * reply) and when. Never one with a player either of them blocks, nor with an account that is gone.
     */
    #[Route(Method::Get, '/groddle/v1/chat/ims', policy: new Policy(Access::SignedIn))]
    public function conversations(Request $request): Response
    {
        $me = $this->player();
        $db = $this->minn->db;
        $t = $db->table(self::IMS);
        $ignores = $db->table(Buddies::IGNORES);
        $blocked = [];
        foreach ($db->rows("SELECT ignored_id AS id FROM {$ignores} WHERE user_id = ? UNION SELECT user_id AS id FROM {$ignores} WHERE ignored_id = ?", [$me, $me]) as $r) {
            $blocked[(int) $r['id']] = true;
        }
        $rows = $db->rows("(SELECT a_id, b_id, MAX(at_ms) AS last_at FROM {$t} WHERE a_id = ? AND parent_id = 0 AND deleted_ms = 0 GROUP BY a_id, b_id) UNION ALL (SELECT a_id, b_id, MAX(at_ms) AS last_at FROM {$t} WHERE b_id = ? AND parent_id = 0 AND deleted_ms = 0 GROUP BY a_id, b_id) ORDER BY last_at DESC LIMIT 100", [$me, $me]);
        $others = [];
        foreach ($rows as $r) {
            $other = (int) $r['a_id'] === $me ? (int) $r['b_id'] : (int) $r['a_id'];
            if (!isset($blocked[$other])) {
                $others[$other] = $r;
            }
        }
        $names = $others === [] ? [] : (new Characters($db))->namesOf(array_keys($others));
        $buddies = $db->table(Buddies::TABLE);
        $held = [];
        foreach ($db->rows("SELECT buddy_id AS id FROM {$buddies} WHERE user_id = ? UNION SELECT user_id AS id FROM {$buddies} WHERE buddy_id = ?", [$me, $me]) as $r) {
            $held[(int) $r['id']] = true;
        }
        $out = [];
        foreach ($others as $other => $r) {
            if (!isset($names[$other]) || count($out) >= 50) {
                continue;
            }
            $last = $db->row("SELECT from_id, text, at_ms FROM {$t} WHERE a_id = ? AND b_id = ? AND parent_id = 0 AND deleted_ms = 0 ORDER BY at_ms DESC, id DESC LIMIT 1", [(int) $r['a_id'], (int) $r['b_id']]);
            $out[] = ['with' => ['id' => $other, 'name' => $names[$other], 'buddy' => isset($held[$other])], 'last' => $last === null ? null : ['from' => (int) $last['from_id'], 'text' => (string) $last['text'], 'at' => (int) $last['at_ms']]];
        }
        return self::private(Response::json(['convs' => $out]));
    }

    /** An IM written on the website (or a reply in a line's thread): the realtime server sends it as the game would (web_im). */
    #[Route(Method::Post, '/groddle/v1/chat/ims/{with:[1-9][0-9]{0,18}}', policy: new Policy(Access::SignedIn))]
    public function imSay(Request $request, string $with): Response
    {
        $me = $this->player();
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $body = $request->json();
        $text = is_string($body['text'] ?? null) ? self::cleanLines($body['text']) : '';
        if ($text === '') {
            throw new RestError('groddle_chat_blank', 'Write something first.', 400);
        }
        $parent = is_int($body['parent'] ?? null) && $body['parent'] > 0 ? $body['parent'] : 0;
        // A moderator paused this player's IMs (Moderation; the realtime server refuses them too).
        if (Moderation::imRestricted($db, $me, (int) $with)) {
            throw new RestError('groddle_im_restricted', Moderation::IM_PAUSED, 403);
        }
        $name = (new Characters($db))->namesOf([$me])[$me] ?? '';
        $answer = (new RealtimeCall($this->minn))->post('web_im', ['player' => $me, 'name' => $name, 'to' => (int) $with, 'text' => mb_substr($text, 0, self::TEXT_MAX), 'parent' => $parent]);
        return match ($answer['status'] ?? null) {
            'sent' => self::private(Response::json(['status' => 'sent'], 201)),
            'no' => throw new RestError('groddle_im_' . preg_replace('/[^a-z]+/', '_', (string) ($answer['reason'] ?? 'no')), is_string($answer['message'] ?? null) ? $answer['message'] : 'That IM did not go.', ($answer['reason'] ?? '') === 'slow_down' ? 429 : 403),
            'banned' => throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403),
            default => throw new RestError('groddle_chat_down', 'The game\'s chat is not answering. Try again in a moment.', 503),
        };
    }

    /** An IM conversation, newest first: only for one of its two players. */
    #[Route(Method::Get, '/groddle/v1/chat/ims/{with:[1-9][0-9]{0,18}}', policy: new Policy(Access::SignedIn))]
    public function ims(Request $request, string $with): Response
    {
        $me = $this->player();
        $other = (int) $with;
        if ($other === $me) {
            throw new RestError('groddle_chat_self', 'You can\'t IM yourself.', 400);
        }
        $db = $this->minn->db;
        $ignores = $db->table(Buddies::IGNORES);
        if ($db->value("SELECT 1 FROM {$ignores} WHERE (user_id = ? AND ignored_id = ?) OR (user_id = ? AND ignored_id = ?) LIMIT 1", [$me, $other, $other, $me]) !== null) {
            return self::private(Response::json(['lines' => [], 'more' => false, 'blocked' => true]));
        }
        [$a, $b] = $me < $other ? [$me, $other] : [$other, $me];
        $limit = min(self::PAGE_MAX, max(1, (int) ($request->query('limit') ?? (string) self::PAGE)));
        $before = $request->query('before_at');
        $t = $db->table(self::IMS);
        $users = $db->table('users');
        $where = "FROM {$t} i JOIN {$users} u ON u.ID = i.from_id WHERE i.a_id = ? AND i.b_id = ? AND i.parent_id = 0 AND i.deleted_ms = 0";
        $rows = $before !== null
            ? $db->rows("SELECT i.* {$where} AND i.at_ms < ? ORDER BY i.at_ms DESC, i.id DESC LIMIT " . ($limit + 1), [$a, $b, max(0, (int) $before)])
            : $db->rows("SELECT i.* {$where} ORDER BY i.at_ms DESC, i.id DESC LIMIT " . ($limit + 1), [$a, $b]);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $names = (new Characters($db))->namesOf([$a, $b]);
        $th = [];
        $ids = array_map(static fn (array $r): int => (int) $r['line_id'], $rows);
        if ($ids !== []) {
            $in = implode(',', array_map('intval', $ids));
            foreach ($db->rows("SELECT i.parent_id, COUNT(*) AS n, MAX(i.id) AS last_row FROM {$t} i JOIN {$users} u ON u.ID = i.from_id WHERE i.a_id = ? AND i.b_id = ? AND i.parent_id IN ({$in}) AND i.deleted_ms = 0 GROUP BY i.parent_id", [$a, $b]) as $g) {
                $from = (int) $db->value("SELECT from_id FROM {$t} WHERE id = ?", [(int) $g['last_row']]);
                $th[(int) $g['parent_id']] = ['n' => (int) $g['n'], 'last' => ['id' => $from, 'name' => (string) ($names[$from] ?? '')]];
            }
        }
        $out = array_map(static fn (array $r): array => self::imOut($r, $names) + (isset($th[(int) $r['line_id']]) ? ['th' => $th[(int) $r['line_id']]] : []), $rows);
        return self::private(Response::json(['lines' => $out, 'more' => $more, 'blocked' => false]));
    }

    /** An IM report carries at most this many lines, the newest (a conversation's whole history, in practice). */
    public const IM_REPORT_MAX = 5000;

    /**
     * Participant-consented IM snapshot for PlayerReports (called ONLY when $reporterId explicitly
     * reports $reportedId from their own IM conversation): the whole conversation (Austin 2026-12-18:
     * reporting grants the administrators the review of every IM with that player), up to IM_REPORT_MAX
     * of the newest lines. Returns oldest-first lines including any stored edit revisions from
     * groddle_im_line_revisions.
     *
     * @return list<array<string, mixed>>
     */
    public static function imReportSnapshot(\Minn\Db $db, int $reporterId, int $reportedId, int $limit = self::IM_REPORT_MAX): array
    {
        if ($reporterId <= 0 || $reportedId <= 0 || $reporterId === $reportedId) {
            return [];
        }
        $limit = max(1, min(self::IM_REPORT_MAX, $limit));
        [$a, $b] = $reporterId < $reportedId ? [$reporterId, $reportedId] : [$reportedId, $reporterId];
        $t = $db->table(self::IMS);
        $rows = $db->rows(
            "SELECT line_id, from_id, text, at_ms, edited_ms, deleted_ms FROM {$t} WHERE a_id = ? AND b_id = ? ORDER BY at_ms DESC, id DESC LIMIT {$limit}",
            [$a, $b]
        );
        if ($rows === []) {
            return [];
        }
        $rows = array_reverse($rows);
        $names = (new Characters($db))->namesOf([$a, $b]);
        $revMap = [];
        $revTable = $db->table(self::IM_REVISIONS);
        if ($db->value('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1', [$revTable]) !== null) {
            $lineIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['line_id'], $rows)));
            if ($lineIds !== []) {
                $in = implode(',', $lineIds);
                foreach ($db->rows("SELECT line_id, line_at_ms, text, written_ms FROM {$revTable} WHERE a_id = ? AND b_id = ? AND line_id IN ({$in}) ORDER BY id ASC", [$a, $b]) as $rv) {
                    $k = ((int) $rv['line_id']) . ':' . ((int) $rv['line_at_ms']);
                    $revMap[$k][] = [
                        'at' => gmdate('Y-m-d\TH:i:s\Z', intdiv(max(0, (int) $rv['written_ms']), 1000)),
                        'text' => BugReports::clean((string) $rv['text'], self::TEXT_MAX, true),
                    ];
                }
            }
        }
        $where = "im:{$a}:{$b}";
        $out = [];
        foreach ($rows as $r) {
            $from = (int) $r['from_id'];
            $atMs = max(0, (int) $r['at_ms']);
            $k = ((int) $r['line_id']) . ':' . $atMs;
            $item = [
                'at' => gmdate('Y-m-d\TH:i:s\Z', intdiv($atMs, 1000)),
                'kind' => 'im',
                'where' => $where,
                'id' => $from,
                'name' => BugReports::clean((string) ($names[$from] ?? "#{$from}"), 64, false),
                'text' => BugReports::clean((string) $r['text'], self::TEXT_MAX, true),
                'shown' => '',
                'deleted' => ((int) ($r['deleted_ms'] ?? 0)) > 0,
                'reported' => $from === $reportedId,
            ];
            if (isset($revMap[$k])) {
                $item['revisions'] = $revMap[$k];
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * Group chat snapshot for PlayerReports (caller must verify reporter membership in $groupId first). Of a
     * private chat of buddies (BuddyChats) only the lines of the player it is about.
     * Returns oldest-first lines including any stored edit revisions from groddle_chat_line_revisions.
     *
     * @return list<array<string, mixed>>
     */
    public static function groupReportSnapshot(\Minn\Db $db, int $groupId, int $reportedId, int $limit = 30): array
    {
        if ($groupId <= 0) {
            return [];
        }
        $limit = max(1, min(50, $limit));
        $room = "group:{$groupId}";
        $t = $db->table(self::LINES);
        $rows = $db->rows(
            "SELECT lid, author_id, text, at_ms, edited_ms, deleted_ms FROM {$t} WHERE room = ?" . (BuddyChats::is($groupId) ? ' AND author_id = ' . $reportedId : '') . " ORDER BY lid DESC LIMIT {$limit}",
            [$room]
        );
        if ($rows === []) {
            return [];
        }
        $rows = array_reverse($rows);
        $authors = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) $r['author_id'], $rows))));
        $names = $authors === [] ? [] : (new Characters($db))->namesOf($authors);
        $revMap = [];
        $revTable = $db->table(self::REVISIONS);
        if ($db->value('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1', [$revTable]) !== null) {
            $lids = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['lid'], $rows)));
            if ($lids !== []) {
                $in = implode(',', $lids);
                foreach ($db->rows("SELECT lid, text, written_ms FROM {$revTable} WHERE lid IN ({$in}) ORDER BY id ASC") as $rv) {
                    $revMap[(int) $rv['lid']][] = [
                        'at' => gmdate('Y-m-d\TH:i:s\Z', intdiv(max(0, (int) $rv['written_ms']), 1000)),
                        'text' => BugReports::clean((string) $rv['text'], self::TEXT_MAX, true),
                    ];
                }
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $from = (int) $r['author_id'];
            $atMs = max(0, (int) $r['at_ms']);
            $lid = (int) $r['lid'];
            $item = [
                'at' => gmdate('Y-m-d\TH:i:s\Z', intdiv($atMs, 1000)),
                'kind' => 'group',
                'where' => $room,
                'id' => $from,
                'name' => BugReports::clean((string) ($names[$from] ?? "#{$from}"), 64, false),
                'text' => BugReports::clean((string) $r['text'], self::TEXT_MAX, true),
                'shown' => '',
                'deleted' => ((int) ($r['deleted_ms'] ?? 0)) > 0,
                'reported' => $from === $reportedId,
            ];
            if (isset($revMap[$lid])) {
                $item['revisions'] = $revMap[$lid];
            }
            $out[] = $item;
        }
        return $out;
    }

    /** An IM line as one of its two players gets it. @param array<string, mixed> $r @param array<int, string> $names */
    private static function imOut(array $r, array $names): array
    {
        $edited = (int) ($r['edited_ms'] ?? 0);
        return [
            'id' => (int) $r['line_id'],
            'from' => (int) $r['from_id'],
            'text' => (string) $r['text'],
            'at' => (int) $r['at_ms'],
            'r' => self::reactionsOut((string) ($r['reactions'] ?? ''), $names, []),
        ]
            + ($edited > 0 ? ['edited' => $edited] : [])
            + ((int) ($r['parent_id'] ?? 0) > 0 ? ['parent' => (int) $r['parent_id']] : []);
    }

    // —— Threads ——

    /** A channel line's thread: the line and its replies, oldest first, as the reader may see them. */
    #[Route(Method::Get, '/groddle/v1/chat/channels/{key:global|help|trade|group-[1-9][0-9]{0,18}}/threads/{lid:[1-9][0-9]{0,18}}', policy: new Policy(Access::SignedIn))]
    public function thread(Request $request, string $key, string $lid): Response
    {
        $me = $this->player();
        $room = $this->readable($me, $key) ?? throw new RestError('groddle_chat_closed', 'That chat is not open to you.', 403);
        $db = $this->minn->db;
        $t = $db->table(self::LINES);
        $users = $db->table('users');
        $blocks = $this->blocks($me, BuddyChats::isRoom($room));
        $notBlocked = $blocks === [] ? '' : ' AND l.author_id NOT IN (' . implode(',', array_keys($blocks)) . ')';
        $parent = $db->row("SELECT l.* FROM {$t} l JOIN {$users} u ON u.ID = l.author_id WHERE l.room = ? AND l.lid = ? AND l.parent_lid = 0 AND l.deleted_ms = 0{$notBlocked}", [$room, (int) $lid]);
        $rows = $parent === null ? [] : $db->rows("SELECT l.* FROM {$t} l JOIN {$users} u ON u.ID = l.author_id WHERE l.room = ? AND l.parent_lid = ? AND l.deleted_ms = 0{$notBlocked} ORDER BY l.lid ASC LIMIT 500", [$room, (int) $lid]);
        $names = $this->names($parent === null ? $rows : [$parent, ...$rows]);
        $hosts = CommunityText::homeHosts($this->minn->request->host);
        $draw = $request->query('html') === '1'
            ? static fn (array $l): array => $l + ['html' => CommunityPages::channelLineHtml($l, $me, $hosts, false)]
            : static fn (array $l): array => $l;
        $th = $parent === null ? [] : $this->threadSums($room, [(int) $lid], $blocks);
        return self::private(Response::json([
            'parent' => $parent === null ? null : $draw(self::lineOut($parent, $names, $blocks, $th)),
            'lines' => array_map(static fn (array $r): array => $draw(self::lineOut($r, $names, $blocks)), $rows),
            'now' => Community::ms(),
        ]));
    }

    /** A reply written on the website, under a line of the channel (the server's web_say with "parent"). */
    #[Route(Method::Post, '/groddle/v1/chat/channels/{key:global|help|trade|group-[1-9][0-9]{0,18}}/threads/{lid:[1-9][0-9]{0,18}}', policy: new Policy(Access::SignedIn))]
    public function reply(Request $request, string $key, string $lid): Response
    {
        $me = $this->player();
        $db = $this->minn->db;
        $room = $this->readable($me, $key) ?? throw new RestError('groddle_chat_closed', 'That chat is not open to you.', 403);
        // A line said a moment ago may not be kept here yet (the server sends its batches every few
        // seconds): the server knows its own recent lines, and refuses one it has never had.
        $row = $db->row('SELECT parent_lid, deleted_ms FROM ' . $db->table(self::LINES) . ' WHERE room = ? AND lid = ?', [$room, (int) $lid]);
        if ($row !== null && (int) $row['parent_lid'] !== 0) {
            throw new RestError('groddle_chat_no_line', 'A reply takes no thread of its own.', 404);
        }
        if ($row !== null && (int) $row['deleted_ms'] > 0) {
            throw new RestError('groddle_chat_no_line', 'That line is not there to reply to.', 404);
        }
        return $this->sayFrom($request, $me, $key, (int) $lid, $row !== null);
    }

    /**
     * Applies an author edit to a kept line (idempotent by edited_ms / (lid, replaced_ms)),
     * recording the previous text in groddle_chat_line_revisions so every viewer can inspect edit history.
     */
    public static function applyEdit(\Minn\Db $db, int $lid, string $oldText, string $newText, int $writtenMs, int $editedMs): int
    {
        $t = $db->table(self::LINES);
        $rev = $db->table(self::REVISIONS);
        $row = $db->row("SELECT text, at_ms, edited_ms, deleted_ms FROM {$t} WHERE lid = ?", [$lid]);
        if ($row === null || (int) $row['deleted_ms'] > 0) {
            return 0;
        }
        $curEdited = (int) ($row['edited_ms'] ?? 0);
        if ($curEdited >= $editedMs) {
            return 0;
        }
        $prevText = $oldText !== '' ? $oldText : (string) $row['text'];
        $prevAt = $writtenMs > 0 ? $writtenMs : ($curEdited > 0 ? $curEdited : (int) $row['at_ms']);
        if ($prevText !== '' && $prevText !== $newText) {
            $exists = $db->value("SELECT 1 FROM {$rev} WHERE lid = ? AND replaced_ms = ? LIMIT 1", [$lid, $editedMs]);
            if ($exists === null) {
                $revCount = (int) ($db->value("SELECT COUNT(*) FROM {$rev} WHERE lid = ?", [$lid]) ?? 0);
                if ($revCount >= self::EDIT_REVISIONS_MAX) {
                    return 0;
                }
                $db->execute("INSERT INTO {$rev} (lid, text, written_ms, replaced_ms) VALUES (?, ?, ?, ?)", [$lid, $prevText, $prevAt, $editedMs]);
            }
        }
        $changed = max(Community::ms(), $editedMs);
        return $db->execute("UPDATE {$t} SET text = ?, edited_ms = ?, changed_ms = ? WHERE lid = ? AND deleted_ms = 0", [$newText, $editedMs, $changed, $lid]);
    }

    /**
     * All prior revisions of a kept line, oldest first, for every viewer who may read the room.
     *
     * @return list<array{text: string, at: int, replacedAt: int}>
     */
    public static function revisionsOf(\Minn\Db $db, int $lid): array
    {
        $rev = $db->table(self::REVISIONS);
        return array_map(static fn (array $r): array => [
            'text' => (string) $r['text'],
            'at' => (int) $r['written_ms'],
            'replacedAt' => (int) $r['replaced_ms'],
        ], $db->rows("SELECT text, written_ms, replaced_ms FROM {$rev} WHERE lid = ? ORDER BY id ASC LIMIT 200", [$lid]));
    }

    /**
     * Author edits one of their own channel/group lines (or thread replies), keeping every earlier
     * text in groddle_chat_line_revisions for all viewers and broadcasting chat_edited live.
     */
    #[Route(Method::Post, '/groddle/v1/chat/channels/{key:global|help|trade|greeters|group-[1-9][0-9]{0,18}}/lines/{lid:[1-9][0-9]{0,18}}/edit', policy: new Policy(Access::SignedIn))]
    public function editLine(Request $request, string $key, string $lid): Response
    {
        $me = $this->player();
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $c = (new Groups($this->minn))->channels($me);
        $room = $this->readableRoom($me, $key, $c) ?? throw new RestError('groddle_chat_closed', 'That chat is not open to you.', 403);
        $silence = array_values(array_unique([...$c['silenced'], ...Moderation::silenced($db, $me)]));
        if ((($room === 'global' || $room === 'trade') && in_array('chat', $silence, true))
            || (($room === 'help' || $room === 'newbie') && in_array('help', $silence, true))) {
            throw new RestError('groddle_chat_silenced', 'Sorry, you\'re currently suspended from this chat.', 403);
        }
        $throttle = new Throttle($db, 'groddle-afternoon.chat-edit', self::EDIT_LIMIT, self::EDIT_WINDOW);
        if ($throttle->retryAfter('u' . $me) !== null) {
            throw new RestError('groddle_chat_slow', 'Slow down a little.', 429);
        }
        $throttle->hit('u' . $me);
        $raw = $request->json()['text'] ?? '';
        $clean = is_string($raw) ? self::cleanLines($raw) : '';
        if ($clean === '') {
            throw new RestError('groddle_chat_blank', 'Write something first.', 400);
        }
        $clean = mb_substr($clean, 0, self::TEXT_MAX);
        $filtered = WordFilter::text($clean);
        $id = (int) $lid;
        if (ChatExtras::isPoll($db, $id)) {
            throw new RestError('groddle_poll_fixed', 'A poll stays as it was asked.', 409);
        }
        $rooms = [$room];
        $linesTable = $db->table(self::LINES);
        $row = $db->row("SELECT room, author_id, text, at_ms, edited_ms, parent_lid, deleted_ms FROM {$linesTable} WHERE lid = ? AND room = ?", [$id, $room]);
        if ($row !== null && (int) $row['deleted_ms'] > 0) {
            throw new RestError('groddle_chat_no_line', 'That line is not there any more.', 404);
        }
        if ($row !== null && (int) $row['parent_lid'] > 0) {
            $parentOk = $db->value("SELECT 1 FROM {$linesTable} WHERE lid = ? AND room = ? AND deleted_ms = 0 LIMIT 1", [(int) $row['parent_lid'], $room]);
            if ($parentOk === null) {
                throw new RestError('groddle_chat_no_line', 'That line is not there any more.', 404);
            }
        }
        if ($row !== null && (int) $row['author_id'] !== $me) {
            throw new RestError('groddle_chat_not_yours', 'You can only edit your own messages.', 403);
        }
        if ($row !== null && (string) $row['text'] === $filtered) {
            throw new RestError('groddle_chat_unchanged', 'Nothing changed.', 400);
        }
        $byName = (new Characters($db))->namesOf([$me])[$me] ?? '';
        $editedMs = Community::ms();
        $call = [
            'lid' => $id,
            'rooms' => implode(',', $rooms),
            'by' => $me,
            'by_name' => $byName,
            'text' => $clean,
            'silence' => implode(',', $silence),
        ];
        $oldText = '';
        $writtenMs = 0;
        if ($row !== null) {
            $existingRevs = self::revisionsOf($db, $id);
            if (count($existingRevs) >= self::EDIT_REVISIONS_MAX) {
                throw new RestError('groddle_chat_edit_limit', 'This message has reached the edit limit.', 409);
            }
            $oldText = (string) $row['text'];
            $writtenMs = (int) ($row['edited_ms'] ?? 0) > 0 ? (int) $row['edited_ms'] : (int) $row['at_ms'];
            $pendingRevs = [...$existingRevs, ['text' => $oldText, 'at' => $writtenMs, 'replacedAt' => $editedMs]];
            $call += [
                'room' => (string) $row['room'],
                'parent' => (int) $row['parent_lid'],
                'at' => (int) $row['at_ms'],
                'prev' => $oldText,
                'prev_at' => $writtenMs,
                'edited' => $editedMs,
                'revisions' => $pendingRevs,
            ];
        }
        // Call realtime BEFORE committing to MySQL so rate-limit/ban/silence/restriction refusals never persist.
        $answer = (new RealtimeCall($this->minn))->post('chat_edit', $call);
        $status = is_array($answer) ? ($answer['status'] ?? null) : null;
        if ($answer !== null && $status !== 'edited') {
            match ($status) {
                'not_yours' => throw new RestError('groddle_chat_not_yours', 'You can only edit your own messages.', 403),
                'unchanged' => throw new RestError('groddle_chat_unchanged', 'Nothing changed.', 400),
                'silenced', 'restricted' => throw new RestError('groddle_chat_silenced', is_string($answer['message'] ?? null) ? $answer['message'] : 'Sorry, you\'re currently suspended from this chat.', 403),
                'slow_down' => throw new RestError('groddle_chat_slow', 'Slow down a little.', 429),
                'banned' => throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403),
                'unknown' => throw new RestError('groddle_chat_no_line', 'That line is not there any more.', 404),
                default => throw new RestError('groddle_chat_down', 'The game\'s chat is not answering. Try again in a moment.', 503),
            };
        }
        if ($row === null) {
            if ($status !== 'edited') {
                throw new RestError('groddle_chat_down', 'The game\'s chat is not answering. Try again in a moment.', 503);
            }
            return self::private(Response::json([
                'status' => 'edited',
                'lid' => $id,
                'parent' => max(0, (int) ($answer['parent'] ?? 0)),
                'text' => is_string($answer['text'] ?? null) ? $answer['text'] : $filtered,
                'edited' => max(1, (int) ($answer['edited'] ?? $editedMs)),
                'revisions' => is_array($answer['revisions'] ?? null) ? $answer['revisions'] : [],
                'live' => true,
            ]));
        }
        $live = $status === 'edited';
        $commitText = $live && is_string($answer['text'] ?? null) ? $answer['text'] : $filtered;
        $commitEdited = $live && is_int($answer['edited'] ?? null) && $answer['edited'] > 0 ? $answer['edited'] : $editedMs;
        $revTable = $db->table(self::REVISIONS);
        Ledger::atomically($db, function () use ($db, $linesTable, $revTable, $id, $oldText, $commitText, $writtenMs, $commitEdited): void {
            $locked = $db->row("SELECT lid FROM {$linesTable} WHERE lid = ? AND deleted_ms = 0 FOR UPDATE", [$id]);
            if ($locked === null) {
                throw new RestError('groddle_chat_no_line', 'That line is not there any more.', 404);
            }
            $revCount = (int) ($db->value("SELECT COUNT(*) FROM {$revTable} WHERE lid = ?", [$id]) ?? 0);
            if ($revCount >= self::EDIT_REVISIONS_MAX) {
                throw new RestError('groddle_chat_edit_limit', 'This message has reached the edit limit.', 409);
            }
            self::applyEdit($db, $id, $oldText, $commitText, $writtenMs, $commitEdited);
        });
        $revs = self::revisionsOf($db, $id);
        $outRevs = $live && is_array($answer['revisions'] ?? null) && $answer['revisions'] !== [] ? $answer['revisions'] : $revs;
        return self::private(Response::json([
            'status' => 'edited',
            'lid' => $id,
            'parent' => (int) $row['parent_lid'],
            'text' => $commitText,
            'edited' => $commitEdited,
            'revisions' => $outRevs,
            'live' => $live,
        ]));
    }

    /**
     * Edit history for a channel/group line (or thread reply), viewable by ALL signed-in viewers who
     * may read that room (respecting blocks and excluding deleted lines or removed accounts).
     */
    #[Route(Method::Get, '/groddle/v1/chat/channels/{key:global|help|trade|greeters|group-[1-9][0-9]{0,18}}/lines/{lid:[1-9][0-9]{0,18}}/revisions', policy: new Policy(Access::SignedIn))]
    public function revisions(Request $request, string $key, string $lid): Response
    {
        $me = $this->player();
        $c = (new Groups($this->minn))->channels($me);
        $room = $this->readableRoom($me, $key, $c) ?? throw new RestError('groddle_chat_closed', 'That chat is not open to you.', 403);
        $db = $this->minn->db;
        $t = $db->table(self::LINES);
        $users = $db->table('users');
        $blocks = $this->blocks($me, BuddyChats::isRoom($room));
        $row = $db->row("SELECT l.* FROM {$t} l JOIN {$users} u ON u.ID = l.author_id WHERE l.lid = ? AND l.room = ? AND l.deleted_ms = 0", [(int) $lid, $room]);
        if ($row === null || isset($blocks[(int) $row['author_id']])) {
            throw new RestError('groddle_chat_no_line', 'That line is not there any more.', 404);
        }
        if ((int) $row['parent_lid'] > 0) {
            $parent = $db->row("SELECT l.author_id FROM {$t} l JOIN {$users} u ON u.ID = l.author_id WHERE l.lid = ? AND l.room = ? AND l.deleted_ms = 0", [(int) $row['parent_lid'], $room]);
            if ($parent === null || isset($blocks[(int) $parent['author_id']])) {
                throw new RestError('groddle_chat_no_line', 'That line is not there any more.', 404);
            }
        }
        $authorId = (int) $row['author_id'];
        $names = $this->names([$row]);
        $revs = self::revisionsOf($db, (int) $lid);
        return self::private(Response::json([
            'lid' => (int) $row['lid'],
            'parent' => (int) $row['parent_lid'],
            'author' => ['id' => $authorId, 'name' => $names[$authorId] ?? (string) $row['name']],
            'at' => (int) $row['at_ms'],
            'edited' => (int) ($row['edited_ms'] ?? 0),
            'current' => ['text' => (string) $row['text'], 'at' => (int) ($row['edited_ms'] ?? 0) ?: (int) $row['at_ms']],
            'revisions' => $revs,
        ]));
    }

    /**
     * An administrator deletes a channel line, or a reply in a line's thread, for everyone: the kept row
     * is marked (it stays, out of every read here), and the realtime server takes it out of what it
     * sends and tells everyone reading, in the game and here (chatdelete.go chat_delete). A line said a
     * moment ago that is not kept yet is the server's to find; a line neither has answers 404.
     */
    #[Route(Method::Delete, '/groddle/v1/chat/channels/{key:global|help|trade}/lines/{lid:[1-9][0-9]{0,18}}', policy: new Policy(Access::Cap, self::ADMIN))]
    public function deleteLine(Request $request, string $key, string $lid): Response
    {
        $admin = $this->minn->user() ?? throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        $db = $this->minn->db;
        $done = $this->deleteAs($admin->id, (new Characters($db))->namesOf([$admin->id])[$admin->id] ?? '', $key, (int) $lid);
        if ($done['again']) {
            return self::private(Response::json(['status' => 'deleted', 'lid' => $done['lid'], 'parent' => $done['parent'], 'live' => false]));
        }
        AdminConsole::recordAction($db, $admin->id, $done['author'], 'chat_delete', [
            'where' => self::CHANNELS[$key], 'lid' => $done['lid'], 'reply' => $done['parent'] > 0, 'text' => mb_substr($done['text'], 0, 200),
        ], $done['live'] ? 'live' : 'down');
        return self::private(Response::json(['status' => 'deleted', 'lid' => $done['lid'], 'parent' => $done['parent'], 'live' => $done['live']]));
    }

    /**
     * A player deletes a line they said in the last DELETE_OWN_MS, or a reply in a line's thread, for
     * everyone (Austin 2026-12-24). Whose it is goes by who is signed in, and when by when it was said,
     * checked here on the kept row and by the realtime server on its own copy (chat_delete_own), which
     * alone knows a line said a moment ago. The server goes first: when it does not answer, nothing is
     * deleted (a line gone here only would still be on everyone's screen). A silenced player may take
     * their words back; a banned one is refused, as everywhere.
     */
    #[Route(Method::Delete, '/groddle/v1/chat/channels/{key:global|help|trade|greeters|group-[1-9][0-9]{0,18}}/lines/{lid:[1-9][0-9]{0,18}}/own', policy: new Policy(Access::SignedIn))]
    public function deleteOwnLine(Request $request, string $key, string $lid): Response
    {
        $me = $this->player();
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        $throttle = new Throttle($db, 'groddle-afternoon.chat-delete', self::DELETE_OWN_LIMIT, self::EDIT_WINDOW);
        if ($throttle->retryAfter('u' . $me) !== null) {
            throw new RestError('groddle_chat_slow', 'Slow down a little.', 429);
        }
        $throttle->hit('u' . $me);
        $room = $this->readableRoom($me, $key, (new Groups($this->minn))->channels($me)) ?? throw new RestError('groddle_chat_closed', 'That chat is not open to you.', 403);
        // Live Help is the newbie room under level 11 and the regular one above: a player who has just passed it said the line in the other.
        $rooms = $key === 'help' ? ['help', 'newbie'] : [$room];
        $id = (int) $lid;
        $gone = new RestError('groddle_chat_no_line', 'That line is not there any more.', 404);
        $notYours = new RestError('groddle_chat_not_yours', 'You can only delete your own messages.', 403);
        $late = new RestError('groddle_chat_delete_late', 'It\'s too late to delete that line. You can delete a line for ' . intdiv(self::DELETE_OWN_MS, 60_000) . ' minutes after you say it.', 403);
        $answered = new RestError('groddle_chat_answered', 'Someone has replied to that line, so it stays. You can still edit it.', 409);
        $row = $db->row('SELECT room, author_id, text, at_ms, parent_lid, deleted_ms, deleted_by FROM ' . $db->table(self::LINES) . ' WHERE lid = ? AND room IN (?)', [$id, $rooms]);
        $call = ['lid' => $id, 'rooms' => implode(',', $rooms), 'by' => $me, 'by_name' => (new Characters($db))->namesOf([$me])[$me] ?? ''];
        if ($row !== null) {
            if ((int) $row['author_id'] !== $me) {
                throw $notYours;
            }
            if ((int) $row['deleted_ms'] > 0) {
                // Asked twice (a lost answer): done already when it was theirs.
                return (int) $row['deleted_by'] === $me
                    ? self::private(Response::json(['status' => 'deleted', 'lid' => $id, 'parent' => (int) $row['parent_lid'], 'live' => false]))
                    : throw $gone;
            }
            if (Community::ms() - (int) $row['at_ms'] > self::DELETE_OWN_MS) {
                throw $late;
            }
            // Somebody else's replies would go with it (Austin 2026-12-25). The server asks the same of those not kept here yet.
            if ($db->value('SELECT 1 FROM ' . $db->table(self::LINES) . ' WHERE parent_lid = ? AND author_id <> ? AND deleted_ms = 0 LIMIT 1', [$id, $me]) !== null) {
                throw $answered;
            }
            $call += ['room' => (string) $row['room'], 'parent' => (int) $row['parent_lid'], 'author' => $me, 'at' => (int) $row['at_ms'], 'text' => (string) $row['text']];
        }
        $answer = (new RealtimeCall($this->minn))->post('chat_delete_own', $call);
        match ($answer['status'] ?? null) {
            'deleted' => null,
            'not_yours' => throw $notYours,
            'too_late' => throw $late,
            'answered' => throw $answered,
            'slow_down' => throw new RestError('groddle_chat_slow', 'Slow down a little.', 429),
            'banned' => throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403),
            'unknown' => throw $gone,
            default => throw new RestError('groddle_chat_down', 'The game\'s chat is not answering. Try again in a moment.', 503),
        };
        // A line not kept here yet is marked by the server's batch, right behind the line itself (store "delete").
        self::markDeleted($db, $id, $me, Community::ms());
        return self::private(Response::json(['status' => 'deleted', 'lid' => $id, 'parent' => $row !== null ? (int) $row['parent_lid'] : max(0, (int) ($answer['parent'] ?? 0)), 'live' => true]));
    }

    /**
     * A line of a channel (global, help, trade) or of a group's chat (group-<id>, Moderation) deleted
     * for everyone by $by (an administrator, or the moderator token's maker with the token's name in
     * $byName): the kept row marked, the realtime server's chat_delete. again: it was deleted already.
     * Refuses 404 groddle_chat_no_line when neither has it, 503 groddle_chat_down when the server is
     * down and the site has no row.
     *
     * @return array{lid: int, parent: int, author: int, text: string, room: string, live: bool, again: bool}
     */
    public function deleteAs(int $by, string $byName, string $key, int $id): array
    {
        $db = $this->minn->db;
        if (preg_match('/^group-([1-9]\d{0,18})$/', $key, $g) === 1) {
            $rooms = ["group:{$g[1]}"];
        } elseif (isset(self::CHANNELS[$key])) {
            // Live Help is the newbie room under level 11 and the regular one above (Groups::channels): either.
            $rooms = $key === 'help' ? ['help', 'newbie'] : [$key];
        } else {
            throw new RestError('groddle_chat_no_line', 'That line is not there any more.', 404);
        }
        $row = $db->row('SELECT room, author_id, text, at_ms, parent_lid, deleted_ms FROM ' . $db->table(self::LINES) . ' WHERE lid = ? AND room IN (?)', [$id, $rooms]);
        if ($row !== null && (int) $row['deleted_ms'] > 0) {
            return ['lid' => $id, 'parent' => (int) $row['parent_lid'], 'author' => (int) $row['author_id'], 'text' => (string) $row['text'], 'room' => (string) $row['room'], 'live' => false, 'again' => true];
        }
        if ($row !== null) {
            self::markDeleted($db, $id, $by, Community::ms());
        }
        $call = ['lid' => $id, 'rooms' => implode(',', $rooms), 'by' => $by, 'by_name' => $byName];
        if ($row !== null) {
            $call += ['room' => (string) $row['room'], 'parent' => (int) $row['parent_lid'], 'author' => (int) $row['author_id'], 'at' => (int) $row['at_ms'], 'text' => (string) $row['text']];
        }
        $answer = (new RealtimeCall($this->minn))->post('chat_delete', $call);
        $live = ($answer['status'] ?? null) === 'deleted';
        if ($row === null && !$live) {
            throw ($answer === null
                ? new RestError('groddle_chat_down', 'The game\'s chat is not answering. Try again in a moment.', 503)
                : new RestError('groddle_chat_no_line', 'That line is not there any more.', 404));
        }
        // An administrator's chat route runs the 30-day clearing too (G568), at most once an hour.
        self::clearWhenDue($this->minn->site, $db, Community::ms());
        return [
            'lid' => $id,
            'parent' => $row !== null ? (int) $row['parent_lid'] : max(0, (int) ($answer['parent'] ?? 0)),
            'author' => $row !== null ? (int) $row['author_id'] : max(0, (int) ($answer['author'] ?? 0)),
            'text' => $row !== null ? (string) $row['text'] : (string) ($answer['text'] ?? ''),
            'room' => $row !== null ? (string) $row['room'] : (string) ($answer['room'] ?? $rooms[0]),
            'live' => $live,
            'again' => false,
        ];
    }

    // —— Shared ——

    /** The signed-in player (a character, or an administrator), or a refusal. */
    private function player(): int
    {
        $user = $this->minn->user();
        if ($user === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        $this->playerCheck($user->id);
        return $user->id;
    }

    private function playerCheck(int $id): void
    {
        $db = $this->minn->db;
        $player = $db->value('SELECT 1 FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$id]) !== null;
        if (!$player && !\Minn\Auth\Capabilities::fromDb($db)->can($id, 'manage_options')) {
            throw new RestError('groddle_chat_not_player', 'Only players can read the game\'s chat. Make a character in the game first.', 403);
        }
    }

    /** Nobody is left in a private chat of buddies: its lines go, with what was kept beside them. */
    public static function forgetRoom(\Minn\Db $db, string $room): void
    {
        if (!BuddyChats::isRoom($room)) {
            return;
        }
        $lines = $db->table(self::LINES);
        $db->execute('DELETE FROM ' . $db->table(self::REVISIONS) . " WHERE lid IN (SELECT lid FROM {$lines} WHERE room = ?)", [$room]);
        foreach ([[ChatPlaces::TABLE, 'room'], [ChatExtras::PINS, 'chat'], [self::LINES, 'room']] as [$table, $col]) {
            $db->execute('DELETE FROM ' . $db->table($table) . " WHERE {$col} = ?", [$room]);
        }
        $polls = $db->table(ChatExtras::POLLS);
        $db->execute('DELETE FROM ' . $db->table(ChatExtras::PICKS) . " WHERE lid IN (SELECT lid FROM {$polls} WHERE room = ?)", [$room]);
        $db->execute("DELETE FROM {$polls} WHERE room = ?", [$room]);
    }

    /** The room behind a website key for these channels (Groups::channels), or null. @param array<string, mixed> $c */
    private function roomFor(string $key, array $c): ?string
    {
        return match ($key) {
            'global' => 'global',
            'help' => (string) $c['help'],
            'trade' => $c['trade'] ? 'trade' : null,
            default => null,
        };
    }

    /** The room a player may read under a key, or null: a channel as the game allows it, a group by membership. */
    public function readable(int $me, string $key): ?string
    {
        if (preg_match('/^group-([1-9]\d{0,18})$/', $key, $m) === 1) {
            $db = $this->minn->db;
            if (BuddyChats::is((int) $m[1])) {
                return BuddyChats::has($db, (int) $m[1], $me) ? "group:{$m[1]}" : null;
            }
            return $db->value('SELECT 1 FROM ' . $db->table(Groups::MEMBERS) . ' WHERE group_id = ? AND user_id = ?', [(int) $m[1], $me]) !== null ? "group:{$m[1]}" : null;
        }
        return isset(self::CHANNELS[$key]) ? $this->roomFor($key, (new Groups($this->minn))->channels($me)) : null;
    }

    /** Like readable(), also allowing the greeters channel when the player is an active greeter. @param array<string, mixed> $c */
    private function readableRoom(int $me, string $key, array $c): ?string
    {
        if ($key === 'greeters') {
            return ($c['greeters'] ?? false) === true ? 'greeters' : null;
        }
        if (preg_match('/^group-([1-9]\d{0,18})$/', $key, $m) === 1) {
            return $this->readable($me, $key);
        }
        return isset(self::CHANNELS[$key]) ? $this->roomFor($key, $c) : null;
    }

    /** @return array<int, true> */
    private function blocks(int $me, bool $bothWays = false): array
    {
        $db = $this->minn->db;
        $i = $db->table(Buddies::IGNORES);
        $out = [];
        foreach ($db->rows("SELECT ignored_id FROM {$i} WHERE user_id = ?", [$me]) as $r) {
            $out[(int) $r['ignored_id']] = true;
        }
        if ($bothWays) {
            foreach ($db->rows("SELECT user_id FROM {$i} WHERE ignored_id = ?", [$me]) as $r) {
                $out[(int) $r['user_id']] = true;
            }
        }
        return $out;
    }

    /** Names for the lines' writers and reactors, as the game names them now. @param list<array<string, mixed>> $rows @return array<int, string> */
    private function names(array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            if (isset($r['author_id'])) {
                $ids[] = (int) $r['author_id'];
            }
            foreach (json_decode((string) ($r['reactions'] ?? ''), true) ?: [] as $x) {
                foreach ($x['by'] ?? [] as $id) {
                    $ids[] = (int) $id;
                }
            }
        }
        $ids = array_values(array_unique(array_filter($ids)));
        return $ids === [] ? [] : (new Characters($this->minn->db))->namesOf($ids);
    }

    /** A kept line as the reader gets it. @param array<string, mixed> $r @param array<int, string> $names @param array<int, true> $blocks */
    public static function lineOut(array $r, array $names, array $blocks, array $threads = []): array
    {
        $id = (int) $r['author_id'];
        $lid = (int) $r['lid'];
        $edited = (int) ($r['edited_ms'] ?? 0);
        return (isset($threads[$lid]) ? ['th' => $threads[$lid]] : [])
            + ($edited > 0 ? ['edited' => $edited] : [])
            + [
                'lid' => (int) $r['lid'],
                'id' => $id,
                'name' => $names[$id] ?? (string) $r['name'],
                'text' => (string) $r['text'],
                'at' => (int) $r['at_ms'],
                'web' => (int) $r['web'] === 1,
                'r' => self::reactionsOut((string) ($r['reactions'] ?? ''), $names, $blocks),
            ];
    }

    /**
     * Kept reactions as the reader sees them: the set's order, names now, none by a player they block
     * (reactions.go shownTo), none by an account that is gone.
     *
     * @param array<int, string> $names
     * @param array<int, true> $blocks
     * @return list<array{e: string, by: list<array{id: int, name: string}>}>
     */
    public static function reactionsOut(string $json, array $names, array $blocks): array
    {
        $kept = json_decode($json, true);
        if (!is_array($kept)) {
            return [];
        }
        $by = [];
        foreach ($kept as $x) {
            if (!CommunityText::isReaction($x['e'] ?? null)) {
                continue;
            }
            foreach ($x['by'] ?? [] as $id) {
                $id = (int) $id;
                if ($id > 0 && !isset($blocks[$id]) && isset($names[$id])) {
                    $by[$x['e']][] = ['id' => $id, 'name' => $names[$id]];
                }
            }
        }
        $out = [];
        foreach (array_keys(CommunityText::reactions()) as $e) {
            if (isset($by[$e])) {
                $out[] = ['e' => $e, 'by' => $by[$e]];
            }
        }
        return $out;
    }

    /** The server's answer to web_say as a line. @param array<string, mixed> $l */
    private static function sentLine(array $l): array
    {
        return ['lid' => (int) ($l['lid'] ?? 0), 'id' => (int) ($l['id'] ?? 0), 'name' => (string) ($l['name'] ?? ''), 'text' => (string) ($l['text'] ?? ''), 'at' => (int) ($l['at'] ?? 0), 'web' => true, 'r' => []]
            + ((int) ($l['parent'] ?? 0) > 0 ? ['parent' => (int) $l['parent']] : []);
    }

    /**
     * The threads under some lines of a room, as a reader may see them: lid => {n, last:{id,name}}
     * (replies by players they block, and by accounts that are gone, not counted).
     *
     * @param list<int> $lids
     * @param array<int, true> $blocks
     * @return array<int, array{n: int, last: array{id: int, name: string}}>
     */
    public function threadSums(string $room, array $lids, array $blocks): array
    {
        $lids = array_values(array_unique(array_filter($lids, static fn (int $l): bool => $l > 0)));
        if ($lids === []) {
            return [];
        }
        $db = $this->minn->db;
        $t = $db->table(self::LINES);
        $users = $db->table('users');
        $notBlocked = $blocks === [] ? '' : ' AND l.author_id NOT IN (' . implode(',', array_keys($blocks)) . ')';
        $in = implode(',', array_map('intval', $lids));
        $groups = $db->rows("SELECT l.parent_lid, COUNT(*) AS n, MAX(l.lid) AS last_lid FROM {$t} l JOIN {$users} u ON u.ID = l.author_id WHERE l.room = ? AND l.parent_lid IN ({$in}) AND l.deleted_ms = 0{$notBlocked} GROUP BY l.parent_lid", [$room]);
        if ($groups === []) {
            return [];
        }
        $last = [];
        foreach ($db->rows("SELECT lid, author_id FROM {$t} WHERE lid IN (" . implode(',', array_map(static fn (array $g): int => (int) $g['last_lid'], $groups)) . ')') as $r) {
            $last[(int) $r['lid']] = (int) $r['author_id'];
        }
        $names = (new Characters($db))->namesOf(array_values(array_unique($last)));
        $out = [];
        foreach ($groups as $g) {
            $who = $last[(int) $g['last_lid']] ?? 0;
            $out[(int) $g['parent_lid']] = ['n' => (int) $g['n'], 'last' => ['id' => $who, 'name' => (string) ($names[$who] ?? '')]];
        }
        return $out;
    }

    /** An IM line's thread, oldest first: only for one of its two players. */
    #[Route(Method::Get, '/groddle/v1/chat/ims/{with:[1-9][0-9]{0,18}}/threads/{line:[1-9][0-9]{0,18}}', policy: new Policy(Access::SignedIn))]
    public function imThread(Request $request, string $with, string $line): Response
    {
        $me = $this->player();
        $other = (int) $with;
        if ($other === $me) {
            throw new RestError('groddle_chat_self', 'You can\'t IM yourself.', 400);
        }
        $db = $this->minn->db;
        $ignores = $db->table(Buddies::IGNORES);
        if ($db->value("SELECT 1 FROM {$ignores} WHERE (user_id = ? AND ignored_id = ?) OR (user_id = ? AND ignored_id = ?) LIMIT 1", [$me, $other, $other, $me]) !== null) {
            return self::private(Response::json(['lines' => [], 'blocked' => true]));
        }
        [$a, $b] = $me < $other ? [$me, $other] : [$other, $me];
        $t = $db->table(self::IMS);
        $users = $db->table('users');
        $rows = $db->rows("SELECT i.* FROM {$t} i JOIN {$users} u ON u.ID = i.from_id WHERE i.a_id = ? AND i.b_id = ? AND i.parent_id = ? AND i.deleted_ms = 0 ORDER BY i.at_ms ASC, i.id ASC LIMIT 500", [$a, $b, (int) $line]);
        $names = (new Characters($db))->namesOf([$a, $b]);
        return self::private(Response::json(['lines' => array_map(static fn (array $r): array => self::imOut($r, $names), $rows), 'blocked' => false]));
    }

    /**
     * A message as it is said (I899): its line breaks kept, each line trimmed, no empty ones, the words past the
     * last of LINES_MAX lines joined to it. The realtime server decides (chat_lines.go); the game's js/chat-lines.js
     * is the third copy, and all three pass tests/fixtures/chat-lines.json.
     */
    public static function cleanLines(string $s): string
    {
        $out = '';
        $n = 0;
        $gap = false;
        foreach (preg_split('/\r\n|[\n-\r\x{85}\x{2028}\x{2029}]/u', mb_scrub($s, 'UTF-8')) ?: [] as $line) {
            $line = trim((string) preg_replace('/\s+/u', ' ', $line));
            if ($line === '') {
                $gap = true;
                continue;
            }
            if ($n > 0) {
                $out .= $n >= self::LINES_MAX ? ' ' : ($gap ? "\n\n" : "\n");
            }
            $out .= $line;
            $n++;
            $gap = false;
        }
        return $out;
    }

    /** Strips tags up to 4 passes the same way im.go stripMarkup does; "<3" and ">:)" stay. */
    private static function stripImMarkup(string $s): string
    {
        for ($i = 0; $i < 4; $i++) {
            $next = (string) preg_replace('~</?[a-z!][^<>]*>~i', '', $s);
            if ($next === $s) {
                break;
            }
            $s = $next;
        }
        return $s;
    }

    /**
     * Applies an author edit to a kept IM line (idempotent by edited_ms / replaced_ms),
     * recording the previous text in groddle_im_line_revisions for both participants only.
     */
    public static function applyImEdit(\Minn\Db $db, int $a, int $b, int $lineId, int $lineAtMs, string $oldText, string $newText, int $writtenMs, int $editedMs): int
    {
        $t = $db->table(self::IMS);
        $rev = $db->table(self::IM_REVISIONS);
        $row = $lineAtMs > 0
            ? $db->row("SELECT id, text, at_ms, edited_ms, deleted_ms FROM {$t} WHERE a_id = ? AND b_id = ? AND line_id = ? AND at_ms = ? AND deleted_ms = 0 LIMIT 1", [$a, $b, $lineId, $lineAtMs])
            : $db->row("SELECT id, text, at_ms, edited_ms, deleted_ms FROM {$t} WHERE a_id = ? AND b_id = ? AND line_id = ? AND deleted_ms = 0 ORDER BY at_ms DESC, id DESC LIMIT 1", [$a, $b, $lineId]);
        if ($row === null || (int) $row['deleted_ms'] > 0) {
            return 0;
        }
        $curEdited = (int) ($row['edited_ms'] ?? 0);
        if ($curEdited >= $editedMs) {
            return 0;
        }
        $atMs = (int) $row['at_ms'];
        $prevText = $oldText !== '' ? $oldText : (string) $row['text'];
        $prevAt = $writtenMs > 0 ? $writtenMs : ($curEdited > 0 ? $curEdited : $atMs);
        if ($prevText !== '' && $prevText !== $newText) {
            $exists = $db->value("SELECT 1 FROM {$rev} WHERE a_id = ? AND b_id = ? AND line_id = ? AND line_at_ms = ? AND replaced_ms = ? LIMIT 1", [$a, $b, $lineId, $atMs, $editedMs]);
            if ($exists === null) {
                $revCount = (int) ($db->value("SELECT COUNT(*) FROM {$rev} WHERE a_id = ? AND b_id = ? AND line_id = ? AND line_at_ms = ?", [$a, $b, $lineId, $atMs]) ?? 0);
                if ($revCount >= self::EDIT_REVISIONS_MAX) {
                    return 0;
                }
                $db->execute("INSERT INTO {$rev} (a_id, b_id, line_id, line_at_ms, text, written_ms, replaced_ms) VALUES (?, ?, ?, ?, ?, ?, ?)", [$a, $b, $lineId, $atMs, $prevText, $prevAt, $editedMs]);
            }
        }
        return $db->execute("UPDATE {$t} SET text = ?, edited_ms = ? WHERE id = ? AND deleted_ms = 0", [$newText, $editedMs, (int) $row['id']]);
    }

    /**
     * All prior revisions of a kept IM line, oldest first, strictly for the conversation's two players.
     *
     * @return list<array{text: string, at: int, replacedAt: int}>
     */
    public static function imRevisionsOf(\Minn\Db $db, int $a, int $b, int $lineId, int $lineAtMs): array
    {
        $rev = $db->table(self::IM_REVISIONS);
        return array_map(static fn (array $r): array => [
            'text' => (string) $r['text'],
            'at' => (int) $r['written_ms'],
            'replacedAt' => (int) $r['replaced_ms'],
        ], $db->rows("SELECT text, written_ms, replaced_ms FROM {$rev} WHERE a_id = ? AND b_id = ? AND line_id = ? AND line_at_ms = ? ORDER BY id ASC LIMIT 200", [$a, $b, $lineId, $lineAtMs]));
    }

    /**
     * Author edits one of their own IM lines (or IM thread replies), keeping every earlier version
     * in groddle_im_line_revisions for both participants and sending im_edited live to both sides.
     */
    #[Route(Method::Post, '/groddle/v1/chat/ims/{with:[1-9][0-9]{0,18}}/lines/{line:[1-9][0-9]{0,18}}/edit', policy: new Policy(Access::SignedIn))]
    public function editImLine(Request $request, string $with, string $line): Response
    {
        $me = $this->player();
        $other = (int) $with;
        if ($other === $me) {
            throw new RestError('groddle_chat_self', 'You can\'t IM yourself.', 400);
        }
        $db = $this->minn->db;
        if (AdminConsole::banned($db, $me) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
        if (Moderation::imRestricted($db, $me, $other)) {
            throw new RestError('groddle_im_restricted', Moderation::IM_PAUSED, 403);
        }
        $ignores = $db->table(Buddies::IGNORES);
        if ($db->value("SELECT 1 FROM {$ignores} WHERE (user_id = ? AND ignored_id = ?) OR (user_id = ? AND ignored_id = ?) LIMIT 1", [$me, $other, $other, $me]) !== null) {
            throw new RestError('groddle_im_blocked', 'That conversation is blocked.', 403);
        }
        $throttle = new Throttle($db, 'groddle-afternoon.im-edit', self::EDIT_LIMIT, self::EDIT_WINDOW);
        if ($throttle->retryAfter('u' . $me) !== null) {
            throw new RestError('groddle_chat_slow', 'Slow down a little.', 429);
        }
        $throttle->hit('u' . $me);
        $body = $request->json();
        $raw = is_string($body['text'] ?? null) ? $body['text'] : '';
        $clean = self::cleanLines(self::stripImMarkup(self::cleanLines($raw)));
        if ($clean === '') {
            throw new RestError('groddle_chat_blank', 'Write something first.', 400);
        }
        $clean = mb_substr($clean, 0, self::TEXT_MAX);
        $filtered = WordFilter::text($clean);
        [$a, $b] = $me < $other ? [$me, $other] : [$other, $me];
        $lineId = (int) $line;
        $hintAt = is_int($body['at'] ?? null) && $body['at'] > 0 ? $body['at'] : 0;
        $t = $db->table(self::IMS);
        $row = $hintAt > 0
            ? $db->row("SELECT id, from_id, text, at_ms, edited_ms, parent_id, deleted_ms FROM {$t} WHERE a_id = ? AND b_id = ? AND line_id = ? AND at_ms = ? AND deleted_ms = 0 LIMIT 1", [$a, $b, $lineId, $hintAt])
            : $db->row("SELECT id, from_id, text, at_ms, edited_ms, parent_id, deleted_ms FROM {$t} WHERE a_id = ? AND b_id = ? AND line_id = ? AND deleted_ms = 0 ORDER BY at_ms DESC, id DESC LIMIT 1", [$a, $b, $lineId]);
        if ($row !== null && (int) $row['from_id'] !== $me) {
            throw new RestError('groddle_chat_not_yours', 'You can only edit your own messages.', 403);
        }
        if ($row !== null && (string) $row['text'] === $filtered) {
            throw new RestError('groddle_chat_unchanged', 'Nothing changed.', 400);
        }
        $editedMs = Community::ms();
        $call = [
            'from' => $me,
            'to' => $other,
            'line' => $lineId,
            'text' => $clean,
        ];
        $atMs = 0;
        $oldText = '';
        $writtenMs = 0;
        if ($row !== null) {
            $atMs = (int) $row['at_ms'];
            $existingRevs = self::imRevisionsOf($db, $a, $b, $lineId, $atMs);
            if (count($existingRevs) >= self::EDIT_REVISIONS_MAX) {
                throw new RestError('groddle_chat_edit_limit', 'This message has reached the edit limit.', 409);
            }
            $oldText = (string) $row['text'];
            $writtenMs = (int) ($row['edited_ms'] ?? 0) > 0 ? (int) $row['edited_ms'] : $atMs;
            $pendingRevs = [...$existingRevs, ['text' => $oldText, 'at' => $writtenMs, 'replacedAt' => $editedMs]];
            $call += [
                'parent' => (int) $row['parent_id'],
                'at' => $atMs,
                'prev' => $oldText,
                'prev_at' => $writtenMs,
                'edited' => $editedMs,
                'revisions' => $pendingRevs,
            ];
        }
        // Call realtime BEFORE committing to MySQL so rate-limit/ban/silence/restriction refusals never persist.
        $answer = (new RealtimeCall($this->minn))->post('im_edit', $call);
        $status = is_array($answer) ? ($answer['status'] ?? null) : null;
        if ($answer !== null && $status !== 'edited') {
            match ($status) {
                'not_yours' => throw new RestError('groddle_chat_not_yours', 'You can only edit your own messages.', 403),
                'unchanged' => throw new RestError('groddle_chat_unchanged', 'Nothing changed.', 400),
                'restricted', 'silenced' => throw new RestError('groddle_im_restricted', Moderation::IM_PAUSED, 403),
                'blocked' => throw new RestError('groddle_im_blocked', 'That conversation is blocked.', 403),
                'slow_down' => throw new RestError('groddle_chat_slow', 'Slow down a little.', 429),
                'banned' => throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403),
                'unknown' => throw new RestError('groddle_chat_no_line', 'That line is not there any more.', 404),
                default => throw new RestError('groddle_chat_down', 'The game\'s chat is not answering. Try again in a moment.', 503),
            };
        }
        if ($row === null) {
            if ($status !== 'edited') {
                throw new RestError('groddle_chat_down', 'The game\'s chat is not answering. Try again in a moment.', 503);
            }
            return self::private(Response::json([
                'status' => 'edited',
                'with' => $other,
                'line' => $lineId,
                'parent' => max(0, (int) ($answer['parent'] ?? 0)),
                'text' => is_string($answer['text'] ?? null) ? $answer['text'] : $filtered,
                'edited' => max(1, (int) ($answer['edited'] ?? $editedMs)),
                'revisions' => is_array($answer['revisions'] ?? null) ? $answer['revisions'] : [],
                'live' => true,
            ]));
        }
        $live = $status === 'edited';
        $commitText = $live && is_string($answer['text'] ?? null) ? $answer['text'] : $filtered;
        $commitEdited = $live && is_int($answer['edited'] ?? null) && $answer['edited'] > 0 ? $answer['edited'] : $editedMs;
        $rowDbId = (int) $row['id'];
        $revTable = $db->table(self::IM_REVISIONS);
        Ledger::atomically($db, function () use ($db, $t, $revTable, $rowDbId, $a, $b, $lineId, $atMs, $oldText, $commitText, $writtenMs, $commitEdited): void {
            $locked = $db->row("SELECT id FROM {$t} WHERE id = ? AND deleted_ms = 0 FOR UPDATE", [$rowDbId]);
            if ($locked === null) {
                throw new RestError('groddle_chat_no_line', 'That line is not there any more.', 404);
            }
            $revCount = (int) ($db->value("SELECT COUNT(*) FROM {$revTable} WHERE a_id = ? AND b_id = ? AND line_id = ? AND line_at_ms = ?", [$a, $b, $lineId, $atMs]) ?? 0);
            if ($revCount >= self::EDIT_REVISIONS_MAX) {
                throw new RestError('groddle_chat_edit_limit', 'This message has reached the edit limit.', 409);
            }
            self::applyImEdit($db, $a, $b, $lineId, $atMs, $oldText, $commitText, $writtenMs, $commitEdited);
        });
        $revs = self::imRevisionsOf($db, $a, $b, $lineId, $atMs);
        $outRevs = $live && is_array($answer['revisions'] ?? null) && $answer['revisions'] !== [] ? $answer['revisions'] : $revs;
        return self::private(Response::json([
            'status' => 'edited',
            'with' => $other,
            'line' => $lineId,
            'parent' => (int) $row['parent_id'],
            'text' => $commitText,
            'edited' => $commitEdited,
            'revisions' => $outRevs,
            'live' => $live,
        ]));
    }

    /**
     * Edit history for an IM line (or IM thread reply), strictly viewable only by its two participants
     * (never across a block, never for a deleted line).
     */
    #[Route(Method::Get, '/groddle/v1/chat/ims/{with:[1-9][0-9]{0,18}}/lines/{line:[1-9][0-9]{0,18}}/revisions', policy: new Policy(Access::SignedIn))]
    public function imRevisions(Request $request, string $with, string $line): Response
    {
        $me = $this->player();
        $other = (int) $with;
        if ($other === $me) {
            throw new RestError('groddle_chat_self', 'You can\'t IM yourself.', 400);
        }
        $db = $this->minn->db;
        $ignores = $db->table(Buddies::IGNORES);
        if ($db->value("SELECT 1 FROM {$ignores} WHERE (user_id = ? AND ignored_id = ?) OR (user_id = ? AND ignored_id = ?) LIMIT 1", [$me, $other, $other, $me]) !== null) {
            throw new RestError('groddle_im_blocked', 'That conversation is blocked.', 403);
        }
        [$a, $b] = $me < $other ? [$me, $other] : [$other, $me];
        $lineId = (int) $line;
        $hintAt = max(0, (int) ($request->query('at') ?? '0'));
        $t = $db->table(self::IMS);
        $users = $db->table('users');
        $row = $hintAt > 0
            ? $db->row("SELECT i.* FROM {$t} i JOIN {$users} u ON u.ID = i.from_id WHERE i.a_id = ? AND i.b_id = ? AND i.line_id = ? AND i.at_ms = ? AND i.deleted_ms = 0 LIMIT 1", [$a, $b, $lineId, $hintAt])
            : $db->row("SELECT i.* FROM {$t} i JOIN {$users} u ON u.ID = i.from_id WHERE i.a_id = ? AND i.b_id = ? AND i.line_id = ? AND i.deleted_ms = 0 ORDER BY i.at_ms DESC, i.id DESC LIMIT 1", [$a, $b, $lineId]);
        if ($row === null) {
            throw new RestError('groddle_chat_no_line', 'That line is not there any more.', 404);
        }
        $fromId = (int) $row['from_id'];
        $atMs = (int) $row['at_ms'];
        $names = (new Characters($db))->namesOf([$a, $b]);
        $revs = self::imRevisionsOf($db, $a, $b, $lineId, $atMs);
        return self::private(Response::json([
            'line' => $lineId,
            'parent' => (int) $row['parent_id'],
            'from' => ['id' => $fromId, 'name' => (string) ($names[$fromId] ?? '')],
            'at' => $atMs,
            'edited' => (int) ($row['edited_ms'] ?? 0),
            'current' => ['text' => (string) $row['text'], 'at' => (int) ($row['edited_ms'] ?? 0) ?: $atMs],
            'revisions' => $revs,
        ]));
    }

    // —— For the notifications panel (Notifications) ——

    /**
     * Replies under the reader's own channel lines since $sinceMs (one entry a line, newest reply
     * first), in the channels they may read on the website (open()), by players they don't block and
     * accounts that still exist: [key, label, lid, text (their line), n, people, last {id, name},
     * at (the newest reply), mine (their own newest reply in it, 0 when none)].
     *
     * @return list<array{key: string, label: string, lid: int, reply: int, text: string, n: int, people: int, last: array{id: int, name: string}, at: int, mine: int}>
     */
    public function threadNotices(int $me, int $sinceMs, int $limit = 20): array
    {
        $rooms = [];
        foreach ($this->open($me) as $key => [$label, $room]) {
            $rooms[$room] = [$key, $label];
        }
        if ($rooms === []) {
            return [];
        }
        $db = $this->minn->db;
        $t = $db->table(self::LINES);
        $users = $db->table('users');
        $blocks = $this->blocks($me);
        $notBlocked = $blocks === [] ? '' : ' AND r.author_id NOT IN (' . implode(',', array_keys($blocks)) . ')';
        $rows = $db->rows("SELECT p.lid, p.room, p.text, COUNT(*) AS n, COUNT(DISTINCT r.author_id) AS people, MAX(r.lid) AS last_lid, MAX(r.at_ms) AS last_at FROM {$t} p JOIN {$t} r ON r.room = p.room AND r.parent_lid = p.lid JOIN {$users} u ON u.ID = r.author_id WHERE p.author_id = ? AND p.parent_lid = 0 AND p.deleted_ms = 0 AND r.deleted_ms = 0 AND p.room IN (?) AND r.author_id <> ? AND r.at_ms >= ?{$notBlocked} GROUP BY p.lid, p.room ORDER BY last_at DESC LIMIT " . max(1, $limit), [$me, array_keys($rooms), $me, $sinceMs]);
        if ($rows === []) {
            return [];
        }
        $lastBy = [];
        foreach ($db->rows("SELECT lid, author_id FROM {$t} WHERE lid IN (" . implode(',', array_map(static fn (array $r): int => (int) $r['last_lid'], $rows)) . ')') as $r) {
            $lastBy[(int) $r['lid']] = (int) $r['author_id'];
        }
        $names = (new Characters($db))->namesOf(array_values(array_unique($lastBy)));
        $out = [];
        foreach ($rows as $r) {
            $who = $lastBy[(int) $r['last_lid']] ?? 0;
            $mine = (int) ($db->value("SELECT MAX(at_ms) FROM {$t} WHERE room = ? AND parent_lid = ? AND author_id = ? AND deleted_ms = 0", [$r['room'], (int) $r['lid'], $me]) ?? 0);
            [$key, $label] = $rooms[(string) $r['room']];
            $out[] = ['key' => $key, 'label' => $label, 'lid' => (int) $r['lid'], 'reply' => (int) $r['last_lid'], 'text' => (string) $r['text'], 'n' => (int) $r['n'], 'people' => (int) $r['people'], 'last' => ['id' => $who, 'name' => (string) ($names[$who] ?? '')], 'at' => (int) $r['last_at'], 'mine' => $mine];
        }
        return $out;
    }

    /**
     * Lines that call the reader by name ("@Femke", I1340) in the channels they may read on the website, since
     * $sinceMs, newest first, by players they don't block and accounts that still exist. The game's
     * js/chat-mentions.js holds the same rule (callsName).
     *
     * @return list<array{key: string, label: string, lid: int, parent: int, text: string, from: array{id: int, name: string}, at: int}>
     */
    public function callNotices(int $me, int $sinceMs, int $limit = 20): array
    {
        $db = $this->minn->db;
        $rooms = [];
        foreach ($this->open($me) as $key => [$label, $room]) {
            $rooms[$room] = [$key, $label];
        }
        $name = $rooms === [] ? '' : (string) ((new Characters($db))->namesOf([$me])[$me] ?? '');
        if (mb_strlen($name) < 2) {
            return [];
        }
        $blocks = $this->blocks($me);
        $t = $db->table(self::LINES);
        // The words after "The " are in the whole name too, so one search finds both; callsName decides.
        $word = str_starts_with(mb_strtolower($name), 'the ') ? mb_substr($name, 4) : $name;
        $like = '%' . addcslashes($word, '%_\\') . '%';
        $rows = $db->rows("SELECT l.lid, l.room, l.parent_lid, l.author_id, l.text, l.at_ms FROM {$t} l JOIN {$db->table('users')} u ON u.ID = l.author_id WHERE l.room IN (?) AND l.at_ms >= ? AND l.deleted_ms = 0 AND l.author_id <> ? AND l.text LIKE '%@%' AND l.text LIKE ? ORDER BY l.at_ms DESC LIMIT 100", [array_keys($rooms), $sinceMs, $me, $like]);
        $rows = array_slice(array_values(array_filter($rows, static fn (array $r): bool => !isset($blocks[(int) $r['author_id']]) && self::callsName((string) $r['text'], $name))), 0, $limit);
        $names = $rows === [] ? [] : (new Characters($db))->namesOf(array_values(array_unique(array_map(static fn (array $r): int => (int) $r['author_id'], $rows))));
        return array_map(static function (array $r) use ($rooms, $names): array {
            [$key, $label] = $rooms[(string) $r['room']];
            $who = (int) $r['author_id'];
            return ['key' => $key, 'label' => $label, 'lid' => (int) $r['lid'], 'parent' => (int) $r['parent_lid'], 'text' => (string) $r['text'], 'from' => ['id' => $who, 'name' => (string) ($names[$who] ?? '')], 'at' => (int) $r['at_ms']];
        }, $rows);
    }

    /** Whether a line calls this player: "@" and their name, with or without a leading "The ", at a word's start and to its end. */
    public static function callsName(string $text, string $name): bool
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if (mb_strlen($name) < 2 || !str_contains($text, '@')) {
            return false;
        }
        $calls = [preg_quote($name, '/')];
        if (preg_match('/^the (.{2,})$/iu', $name, $m) === 1) {
            $calls[] = preg_quote($m[1], '/');
        }
        return preg_match('/(?<![\p{L}\p{N}_@.\/:])@(?:' . implode('|', $calls) . ')(?![\p{L}\p{N}_])/iu', $text) === 1;
    }

    /**
     * IMs the reader has not answered (lines from the other player after the reader's own last line
     * in the conversation, thread replies too), since $sinceMs: one entry a conversation, newest
     * first, never with a player either of them blocks nor an account that is gone. Only the reader's
     * own conversations are read, as every route here: [with {id, name}, n, fresh (how many came
     * after $seen[their id], the reader's last look), text and parent of the newest, at].
     *
     * @param array<int, int> $seen other player id => ms the reader last read the conversation
     * @param int $seenAll ms the reader last read them all
     * @return list<array{with: array{id: int, name: string}, n: int, fresh: int, text: string, line: int, parent: int, at: int}>
     */
    public function imNotices(int $me, int $sinceMs, int $limit = 20, array $seen = [], int $seenAll = 0): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::IMS);
        $ignores = $db->table(Buddies::IGNORES);
        $blocked = [];
        foreach ($db->rows("SELECT ignored_id AS id FROM {$ignores} WHERE user_id = ? UNION SELECT user_id AS id FROM {$ignores} WHERE ignored_id = ?", [$me, $me]) as $r) {
            $blocked[(int) $r['id']] = true;
        }
        $rows = $db->rows("(SELECT a_id, b_id, MAX(CASE WHEN from_id = ? THEN at_ms ELSE 0 END) AS mine, MAX(CASE WHEN from_id <> ? THEN at_ms ELSE 0 END) AS theirs FROM {$t} WHERE a_id = ? AND at_ms >= ? AND deleted_ms = 0 GROUP BY a_id, b_id) UNION ALL (SELECT a_id, b_id, MAX(CASE WHEN from_id = ? THEN at_ms ELSE 0 END) AS mine, MAX(CASE WHEN from_id <> ? THEN at_ms ELSE 0 END) AS theirs FROM {$t} WHERE b_id = ? AND at_ms >= ? AND deleted_ms = 0 GROUP BY a_id, b_id) ORDER BY theirs DESC LIMIT " . (max(1, $limit) * 2), [$me, $me, $me, $sinceMs, $me, $me, $me, $sinceMs]);
        $others = [];
        foreach ($rows as $r) {
            $other = (int) $r['a_id'] === $me ? (int) $r['b_id'] : (int) $r['a_id'];
            if ((int) $r['theirs'] > (int) $r['mine'] && !isset($blocked[$other])) {
                $others[$other] = $r;
            }
        }
        $names = $others === [] ? [] : (new Characters($db))->namesOf(array_keys($others));
        $out = [];
        foreach ($others as $other => $r) {
            if (!isset($names[$other]) || count($out) >= $limit) {
                continue;
            }
            $after = max((int) $r['mine'], $sinceMs - 1);
            $n = (int) $db->value("SELECT COUNT(*) FROM {$t} WHERE a_id = ? AND b_id = ? AND from_id = ? AND at_ms > ? AND deleted_ms = 0", [(int) $r['a_id'], (int) $r['b_id'], $other, $after]);
            $last = $db->row("SELECT line_id, text, parent_id, at_ms FROM {$t} WHERE a_id = ? AND b_id = ? AND from_id = ? AND deleted_ms = 0 ORDER BY at_ms DESC, id DESC LIMIT 1", [(int) $r['a_id'], (int) $r['b_id'], $other]);
            if ($last === null || $n < 1) {
                continue;
            }
            $look = max($seen[$other] ?? 0, $seenAll);
            $fresh = $look > $after
                ? (int) $db->value("SELECT COUNT(*) FROM {$t} WHERE a_id = ? AND b_id = ? AND from_id = ? AND at_ms > ? AND deleted_ms = 0", [(int) $r['a_id'], (int) $r['b_id'], $other, $look])
                : $n;
            $out[] = ['with' => ['id' => $other, 'name' => $names[$other]], 'n' => $n, 'fresh' => $fresh, 'text' => (string) $last['text'], 'line' => (int) $last['line_id'], 'parent' => (int) $last['parent_id'], 'at' => (int) $last['at_ms']];
        }
        return $out;
    }

    private static function private(Response $r): Response
    {
        return $r->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Robots-Tag', 'noindex');
    }
}
