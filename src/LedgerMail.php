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
 * Mail between real players (register G478), the rules of GameServerJS
 * players/inc_mail.js and main.js doMailSend 6646-6750, with the AS3
 * client's compose limits. Letters outlive sessions and reach players who
 * are offline, so they are the site's (table groddle_player_mail), never a
 * client's; anything of value moves through the ledger (Ledger, G335). Only
 * signed-in players call it; the realtime server only carries the "you have
 * mail" nudge (the answer's tell, a proof signed with the realtime secret:
 * groddle-afternoon-server mail.go).
 *
 *   GET  groddle/v1/mail                   {"letters":[Letter],"sent":[Letter],"next":ms|null,"receipts":[Receipt],"rules":{…},"now":ms}
 *   POST groddle/v1/mail                   {"id":"<16 hex>","to":"Name"|7,"text":"…","item":{"c","n","r"?,"t"?}|null,"currants":0,"reply":"<16 hex>"|null}
 *        (t: a one-copy attachment's own words, a Cubimal's name ...: CopyTags; they go with it)
 *        200 {"status":"sent","letter":Letter,"receipt":Receipt,"tell":"<token>"|null} | 409 {"status":"refused","why","text","cost"?}
 *   POST groddle/v1/mail/{id}/collect      200 {"status":"collected"|"done","receipt":Receipt|null,"letter":Letter} | 409 refused ("early")
 *   POST groddle/v1/mail/read              {"ids":["<16 hex>",…]}  200 {"status":"read","read":[id],"unread":n}
 *   POST groddle/v1/mail/delete            {"ids":["<16 hex>",…]} (at most DELETE_MAX)  200 {"status":"deleted","deleted":[id],"refused":[{"id","why":"attached","text"}],"unread":n}
 *
 *   Letter: {"id","box":"in"|"returned"|"sent","from":{id,name},"to":{id,name},"text","item":{c,n,r?}|null,"currants",
 *            "postage","at" (arrives, ms),"sent" (ms),"collected":bool,"reply":{"text","from":{id,name}}|null,"why"?,
 *            "subject"? (a letter from nobody, G570: LedgerMail::subject), "read":bool (in and returned only)}
 *   GET also lists "deleted": the ids of letters to this player deleted in the last KEEP_DAYS (never in "letters").
 *
 * Read and deleted (mail1206, Austin 2026-12-05: the website's Mailbox, src/MailPages.php): the
 * receiver's own marks on a letter, kept here so the game, the website and the phone agree. Glitch
 * kept is_read on the letter (inc_mail.js mail_read 588-605, doMailRead main.js 6774-6783, with
 * message_ids and is_unread) and told www each time it changed, "so it can update unread count on
 * mobile" (the callback mail_read.php); delete took the letter away (mail_remove_player_message
 * 565-581, doMailDelete 6785-6794), which the client offered only once nothing was left in it
 * (MailReadUI.as:540-541 "You still have attachments!"). Here: read anywhere is read everywhere
 * (read_at, set once and never taken back: no client offers Mark as unread), deleted anywhere is
 * deleted everywhere (deleted_at; refused while the letter still holds things, so a delete never
 * loses them). The game reads both from GET and sends its own (features/player-mail-feature.js).
 * Only the receiver's box carries them: the sender's Sent copy shows no read mark (Glitch had no read
 * receipts), and a letter that comes back from the Post starts unread and undeleted for its sender.
 *   Receipt: {"op":"mail-<id>-s|c","gave":{"items":[{c,n}],"currants"},"got":{…}}, a settled trade with
 *   nobody (groddle_trades, b_id 0, as LedgerAuction records its moves), and for what comes out of a letter the
 *   item's wear and words with it ("r", "t": withCopy), whichever way it was taken: the save applies it once
 *   (the trade slice's applied list); until then a write is compared as if it had not happened, and a
 *   load applies it to the stored save (Ledger::catchUp).
 *
 * The moves (each recorded once per op, so asking again answers as recorded):
 * - Sending (doMailSend): the postage, the enclosed currants and the stack
 *   leave the sender's ledger (op -s) and wait in the letter, in nobody's
 *   ledger (the source moved the stack into the receiver's hidden mail bag,
 *   mail_add_item 1200-1244). Postage is mail_get_message_cost 1295-1312: 2,
 *   plus 10% of the stack's base cost times its count (at least 1), plus 10%
 *   of the currants, at most 200, plus the currants themselves. Never
 *   refunded (the source never refunds it either).
 * - Arriving: a letter with a stack or currants arrives
 *   config.mail_delivery_time_with_attachment later (420 s,
 *   config_prod.js:46; main.js 6689, 6728, 6742-6745), words alone at once
 *   (mail_delivery_time 0, config_prod.js:45). Until then the receiver
 *   cannot see it (build_mail_check_msg 1347).
 * - Collecting (doMailReceive, get_message_goodies 628-655): the stack and
 *   the currants come into the receiver's ledger (op -c).
 * - A reply (doMailSend reply_message_id, mail_get_player_reply 538-563)
 *   carries the words it answers, one level (build_mail_check_msg 1403-1429).
 *
 * Limits: one stack a letter (build_mail_check_msg 1363-1364), of at most
 * 999 (MailItemSlot.as:167); at most 999,999
 * currants (MailReplyUI.as:352); at most 300 characters (MailComposeUI.as:39);
 * something in it (MailComposeUI.as:527). Nobody mails a player who blocks
 * them or whom they block (mail_can_receive 210-216); a plain letter from
 * someone the receiver has since blocked is not shown (build_mail_check_msg
 * 1356-1358, mail_count_messages 175).
 *
 * What may go in a letter (#217, Austin 2026-11-12 "allow it, as Glitch did"):
 * Glitch's server refused only a bag with things in it (inc_mail.js
 * mail_can_send 26-29, doMailSend main.js 6663-6665 and 6691-6693 "Item is
 * not allowed to be mailed"), and its client also refused items tagged
 * no_mail and stacks soulbound to the sender (AbstractMailUI.as isDroppable
 * 60-74; no_mail is conch and faded_heart, items/catalog_tags.js 2198-2201;
 * soulbound are play_cube and greeter_twig) and never let a hogtied piggy be
 * dragged in (RESTRICTED_ITEMS, AbstractMailUI.as:22 and 80). No no_trade
 * rule: a Crabpod Headphones (crabphones.js 102, no_trade) went by mail. So
 * data/mail.json (the game repo's tools/build-mail.mjs) lists the refused
 * classes and the unpriced ones: pack items the ledger does not carry
 * (no_trade) that a letter may still hold. The game refuses a bag with
 * things in it before it asks (player-mail.js composeRefusal).
 *
 * An unpriced class moves exactly once without the ledger: the ledger keeps
 * no count of it (the save alone holds it, Ledger's class comment), so a
 * letter takes it only when the stored save holds that many beyond what its
 * mail receipts not yet applied already took (unpricedShort; the game saves
 * before it sends), and the receipt (op -s, then -c) carries it, so the
 * sender's save loses it and the receiver's gains it once each (the trade
 * slice's applied list, Ledger::catchUp on a load). The ledger's comparison
 * never counts it (LedgerMath::reconcile skips a class it does not carry).
 * Such a receipt is never counted applied by age (waitsForSave: Ledger::pending
 * and receipts keep it until a save applies it), and a save write applies a
 * send receipt to the stored copy at once (Ledger::write), so the stored save
 * never holds what a letter took while the game's tab waits to apply it.
 *
 * Ours, where the source had nothing (its mail lived on one game server and
 * a player never went away):
 * - Not to yourself, and only to a character that exists.
 * - A full mailbox: a receiver holding MAILBOX_MAX letters with things not
 *   collected yet gets no more parcels until they collect some (the limit
 *   inc_auctions.js:383 set for auction deliveries); the sender is refused
 *   at the counter, nothing taken.
 * - Returned mail: a letter with things in it whose receiver is gone (the
 *   account deleted) or has blocked the sender before collecting comes back
 *   to the sender's mailbox from the Post with the same things in it,
 *   postage kept (the source kept such letters forever; blocked senders'
 *   parcels stayed in the inbox).
 * - At most SEND_PER_HOUR letters an hour from one player.
 */
final readonly class LedgerMail
{
    public const TABLE = 'groddle_player_mail';

    /** MailComposeUI.as:39 MAX_CHARS. */
    public const TEXT_MAX = 300;
    /** MailItemSlot.as:167: min(stackmax, held, 999). */
    public const COUNT_MAX = 999;
    /** MailReplyUI.as:352. */
    public const CURRANTS_MAX = 999999;
    /** config_prod.js:45-46. */
    public const DELAY = 0;
    public const DELAY_ATTACHED = 420;
    /** mail_get_message_cost 1296, 1305. */
    public const BASE_COST = 2;
    public const POSTAGE_MAX = 200;
    /** inc_auctions.js:383 (ours for letters). */
    public const MAILBOX_MAX = 50;
    /** Ours. */
    public const SEND_PER_HOUR = 60;
    /** What GET lists: letters this recent, at most this many a box. */
    public const KEEP_DAYS = 60;
    public const LIST_MAX = 100;
    /** The realtime tell's life. */
    public const TELL_TTL = 120;
    /** A letter from nobody (from_id 0: the game itself, GardenPayout's crops) is signed so. */
    public const SYSTEM_NAME = 'Groddle Afternoon';

    /**
     * G570: a letter from nobody carries a subject the mailbox shows as its title. The table keeps
     * no subject, so it is known by its words (every payout letter, sent or still to come, has
     * GardenPayout::TEXT and BED_TEXT, PatchPayout's two letters, LedgerRefund's TEXT, TEXT_G895 and TEXT_G905, HALL_LEFT_TEXT and HALL_BOX_RELEASED_TEXT, SoonMove's letters); a player's letter has none (the game titles it as
     * before).
     */
    public static function subject(array $row): ?string
    {
        if ((int) ($row['from_id'] ?? -1) !== 0) {
            return null;
        }
        $text = (string) ($row['text'] ?? '');
        return match ($text) {
            GardenPayout::TEXT => GardenPayout::SUBJECT,
            GardenPayout::BED_TEXT => GardenPayout::BED_SUBJECT,
            LedgerRefund::TEXT, LedgerRefund::TEXT_G895 => LedgerRefund::SUBJECT,
            LedgerRefund::TEXT_G905 => LedgerRefund::SUBJECT,
            self::HALL_LEFT_TEXT, self::HALL_BOX_RELEASED_TEXT => self::HALL_LEFT_SUBJECT,
            default => self::hallShopSubject($text)
                ?? LedgerHall::subject($text)
                ?? HallGoals::subject($text)
                ?? HallExtras::subject($text)
                ?? PatchPayout::subject($text)
                ?? SoonMove::subject($text),
        };
    }

    /** PURE: the letter when a member leaves a group with things in the hall's shop (#1308). */
    public static function hallLeftText(string $group = ''): string
    {
        $name = trim($group);
        return $name === '' ? self::HALL_LEFT_TEXT : "You left {$name}, so the hall's shop sent back what was still in your box and the currants it took for you.";
    }

    /** PURE: the letter when an administrator or officer releases a member's box in the hall's shop (#1308). */
    public static function hallBoxReleasedText(string $group = ''): string
    {
        $name = trim($group);
        return $name === '' ? self::HALL_BOX_RELEASED_TEXT : "An administrator or officer of {$name} released your box in the hall's shop, so it sent back what was still in it and the currants it took for you.";
    }

    private static function hallShopSubject(string $text): ?string
    {
        if ((str_starts_with($text, 'You left ') && str_ends_with($text, ", so the hall's shop sent back what was still in your box and the currants it took for you."))
            || (str_starts_with($text, 'An administrator or officer of ') && str_ends_with($text, " released your box in the hall's shop, so it sent back what was still in it and the currants it took for you."))) {
            return self::HALL_LEFT_SUBJECT;
        }
        return null;
    }

    /** A member who leaves a group gets their part of the hall's shop back in letters from nobody (HallSocial::memberLeft). */
    public const HALL_LEFT_TEXT = "You left the group, so the hall's shop sent back what was still in your box and the currants it took for you.";
    public const HALL_LEFT_SUBJECT = 'Your things from the hall shop';
    /** #1256 (Austin 2026-12-13): the group's administrator or an officer released a member's box (HallSocial::boxRelease). */
    public const HALL_BOX_RELEASED_TEXT = "Your group's administrator or an officer released your box in the hall's shop, so it sent back what was still in it and the currants it took for you.";

    public const TEXT_EMPTY = 'You need to put *something* in this message!'; // MailComposeUI.as:528
    public const TEXT_NOBODY = "There's nobody by that name.";
    public const TEXT_SELF = "You can't send mail to yourself.";
    public const TEXT_BLOCKED_BY = 'You are blocked by that player and cannot send them mail.';
    public const TEXT_BLOCKING = 'You are blocking that player and cannot send them mail.';
    public const TEXT_SILENCED = 'A moderator has silenced your chat for now, so you cannot send mail.';
    public const TEXT_TYPE = "That can't be sent by mail."; // main.js 6665 "Item is not allowed to be mailed", AbstractMailUI.as:66
    public const TEXT_COUNT = 'Choose how many to send, from 1 to 999.';
    public const TEXT_CURRANTS = 'Enclose from 0 to 999,999 currants.';
    public const TEXT_SHORT = "You don't have that any more.";
    public const TEXT_NO_CASH = 'You need more currants!'; // MailComposeUI.as:621
    public const TEXT_FULL = 'Their mailbox is full of parcels. Try again once they collect some.';
    public const TEXT_BUSY = "You've sent a lot of mail this hour. Try again a little later.";
    public const TEXT_EARLY = 'That letter is still on its way.';
    public const TEXT_NOTHING = 'There is nothing to collect.';
    public const TEXT_ATTACHED = 'You still have attachments!'; // MailReadUI.as:541 (delete refused)
    /** The most ids one read or delete call takes (a GET lists at most LIST_MAX a box). */
    public const MARK_MAX = self::LIST_MAX;
    /** The most ids one delete call takes: a whole mailbox in the game (js/mailbox.js MAILBOX_KEEP), for Delete all read mail (#1884). */
    public const DELETE_MAX = 250;
    // No name: "gone" means the recipient's account is gone, so there is no name left to show (G318).
    public const TEXT_RETURN_GONE = 'Your letter came back: there is nobody at that address any more. Here are your things.';
    public const TEXT_RETURN_BLOCKED = 'Your letter to %s came back: they would not take it. Here are your things.';

    public function __construct(private Seams $minn)
    {
    }

    // —— Reading ——

    #[Route(Method::Get, '/groddle/v1/mail', policy: new Policy(Access::SignedIn))]
    public function mine(Request $request): Response
    {
        $db = $this->minn->db;
        $me = $this->me();
        $now = time();
        $box = $this->boxFor($me);
        $t = $db->table(self::TABLE);
        $since = gmdate('Y-m-d H:i:s', $now - self::KEEP_DAYS * 86400);
        return Response::json([
            'letters' => array_reverse($box['letters']),
            'sent' => array_reverse($box['sent']),
            'next' => $box['next'],
            'deleted' => array_map('strval', array_column($db->rows("SELECT id FROM {$t} WHERE deliver_to = ? AND deleted_at >= ? ORDER BY deleted_at DESC, id LIMIT " . self::DELETE_MAX, [$me, $since]), 'id')),
            'receipts' => $this->receipts($me),
            'rules' => self::rules(),
            'now' => $now * 1000,
        ]);
    }

    // —— Sending ——

    #[Route(Method::Post, '/groddle/v1/mail', policy: new Policy(Access::SignedIn))]
    public function send(Request $request): Response
    {
        Logins::guard($request, (int) $this->minn->reader->userId); // 409 character_changed from a page of another character
        $body = $request->json();
        $call = is_array($body) ? self::call($body) : null;
        if ($call === null) {
            throw new RestError('groddle_mail_invalid', 'Not a letter.', 400);
        }
        $me = $this->me();
        $out = Ledger::atomically($this->minn->db, fn () => $this->post($call, $me, time()));
        if (($out['status'] ?? '') === 'sent' && isset($out['letter'])) {
            $out['tell'] = $this->tell($me, (int) $out['letter']['to']['id'], $call['id'], (int) intdiv((int) $out['letter']['at'], 1000));
        }
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /**
     * A letter as the game sends it, checked: null when it is not one. The
     * limits that have words for the player are post()'s.
     *
     * @return array{id: string, to: int|string, text: string, item: ?array{c: string, n: int, r?: int}, currants: int, reply: ?string}|null
     */
    public static function call(array $body): ?array
    {
        $id = $body['id'] ?? null;
        $to = $body['to'] ?? null;
        $currants = $body['currants'] ?? 0;
        $reply = $body['reply'] ?? null;
        if (!self::isId($id) || !(is_int($to) && $to > 0 || is_string($to) && trim($to) !== '' && mb_strlen($to) <= 64) || !is_int($currants)) {
            return null;
        }
        if ($reply !== null && !self::isId($reply)) {
            return null;
        }
        $item = null;
        if (($body['item'] ?? null) !== null) {
            $it = $body['item'];
            $c = is_array($it) ? ($it['c'] ?? null) : null;
            $n = is_array($it) ? ($it['n'] ?? null) : null;
            if (!is_string($c) || preg_match('/^[a-z0-9_]{1,64}$/', $c) !== 1 || !is_int($n)) {
                return null;
            }
            $item = ['c' => $c, 'n' => $n];
            if (is_int($it['r'] ?? null) && $it['r'] >= 0 && $it['r'] <= 1000000) {
                $item['r'] = $it['r'];
            }
            $tag = isset($it['t']) ? CopyTags::json(Economy::shared(), $c, $n, $it['t']) : null;
            if ($tag !== null) {
                $item['t'] = $tag;
            }
        }
        $text = is_string($body['text'] ?? null) ? LedgerGift::text($body['text'], self::TEXT_MAX, true) : '';
        return ['id' => $id, 'to' => is_string($to) ? trim($to) : $to, 'text' => $text, 'item' => $item, 'currants' => $currants, 'reply' => $reply];
    }

    /** Why a letter is refused before anyone's ledger is asked ([why, words]), or null. */
    public static function sendRefusal(string $text, ?array $item, int $currants): ?array
    {
        if ($text === '' && $item === null && $currants === 0) {
            return ['empty', self::TEXT_EMPTY];
        }
        if ($currants < 0 || $currants > self::CURRANTS_MAX) {
            return ['bad_currants', self::TEXT_CURRANTS];
        }
        if ($item !== null) {
            if (!self::mailable($item['c'])) {
                return ['type', self::TEXT_TYPE];
            }
            if ($item['n'] < 1 || $item['n'] > self::COUNT_MAX) {
                return ['bad_count', self::TEXT_COUNT];
            }
        }
        return null;
    }

    private function post(array $call, int $me, int $now): array
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $was = $db->row("SELECT * FROM {$t} WHERE id = ? FOR UPDATE", [$call['id']]);
        if ($was !== null) {
            return (int) $was['from_id'] === $me
                ? ['status' => 'sent', 'letter' => $this->letters([$was], $me)[0], 'receipt' => $this->receipt(self::op($call['id'], 's'))]
                : self::refused('bad', 'Not a letter.');
        }
        $why = self::sendRefusal($call['text'], $call['item'], $call['currants']);
        if ($why !== null) {
            return self::refused(...$why);
        }
        $to = $this->recipient($call['to']);
        if ($to === null) {
            return self::refused('nobody', self::TEXT_NOBODY);
        }
        if ($to === $me) {
            return self::refused('self', self::TEXT_SELF);
        }
        $ignores = $db->table(Buddies::IGNORES);
        if ($db->value("SELECT 1 FROM {$ignores} WHERE user_id = ? AND ignored_id = ?", [$to, $me]) !== null) {
            return self::refused('blocked', self::TEXT_BLOCKED_BY);
        }
        if ($db->value("SELECT 1 FROM {$ignores} WHERE user_id = ? AND ignored_id = ?", [$me, $to]) !== null) {
            return self::refused('blocking', self::TEXT_BLOCKING);
        }
        if (Moderation::imRestricted($db, $me, $to)) {
            return self::refused('restricted', Moderation::IM_PAUSED);
        }
        if (in_array('chat', Moderation::silenced($db, $me), true)) {
            return self::refused('silenced', self::TEXT_SILENCED);
        }
        if ((int) $db->value("SELECT COUNT(*) FROM {$t} WHERE from_id = ? AND created_at >= ?", [$me, gmdate('Y-m-d H:i:s', $now - 3600)]) >= self::SEND_PER_HOUR) {
            return self::refused('busy', self::TEXT_BUSY);
        }
        $parcel = $call['item'] !== null || $call['currants'] > 0;
        if ($parcel && (int) $db->value("SELECT COUNT(*) FROM {$t} WHERE deliver_to = ? AND collected_at IS NULL AND (class_tsid <> '' OR currants > 0)", [$to]) >= self::MAILBOX_MAX) {
            return self::refused('full', self::TEXT_FULL);
        }
        $cost = self::cost($call['item']['c'] ?? null, $call['item']['n'] ?? 0, $call['currants']);
        $postage = $cost - $call['currants'];
        $gave = ['items' => $call['item'] === null ? [] : [$call['item']['c'] => $call['item']['n']], 'currants' => $cost];
        $op = self::op($call['id'], 's');
        $short = self::settleAlone($this->minn, $op, $me, $gave, ['items' => [], 'currants' => 0], 'send', $now);
        if ($short !== null) {
            // #691: past today's limit, not yet in the ledger (Ledger::waitingFor).
            $waiting = $short === 'void' ? null : Ledger::fromSeams($this->minn)->waitingFor($me, $gave, 'send', $now);
            return $waiting ?? ($short === 'currants' ? self::refused('no_cash', self::TEXT_NO_CASH) + ['cost' => $cost] : self::refused('short', self::TEXT_SHORT));
        }
        // R63: a note sent keeps its words and the writer the site finds (the sender, unless the named
        // writer's very words reached them), as a note on the ground (GroundNotes).
        if (($call['item']['c'] ?? '') === CopyTags::NOTE && isset($call['item']['t'])) {
            $call['item']['t'] = GroundNotes::settledTag($db, $me, GroundNotes::claim(CopyTags::decode($call['item']['t'])));
        }
        $quote = '';
        $quoteFrom = null;
        if ($call['reply'] !== null) {
            $answered = $db->row("SELECT from_id, text FROM {$t} WHERE id = ? AND to_id = ? AND from_id = ?", [$call['reply'], $me, $to]);
            if ($answered !== null) {
                $quote = (string) $answered['text'];
                $quoteFrom = (int) $answered['from_id'];
                $db->execute("UPDATE {$t} SET replied_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s', $now), $call['reply']]);
            }
        }
        $at = $now + ($parcel ? self::DELAY_ATTACHED : self::DELAY);
        $db->execute("INSERT INTO {$t} (id, from_id, to_id, deliver_to, text, class_tsid, count, r, tag, currants, postage, reply_to, quote, quote_from, status, created_at, deliver_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'sent', ?, ?)", [
            $call['id'], $me, $to, $to, $call['text'], $call['item']['c'] ?? '', $call['item']['n'] ?? 0, $call['item']['r'] ?? null, $call['item']['t'] ?? null, $call['currants'], $postage,
            $quoteFrom === null ? null : $call['reply'], $quote, $quoteFrom, gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d H:i:s', $at),
        ]);
        $row = $db->row("SELECT * FROM {$t} WHERE id = ?", [$call['id']]);
        return ['status' => 'sent', 'letter' => $this->letters([$row], $me)[0], 'receipt' => $this->receipt($op)];
    }

    /** A character by id or by name (any letter case); null when there is none. */
    private function recipient(int|string $to): ?int
    {
        $db = $this->minn->db;
        $users = $db->table('users');
        if (is_int($to)) {
            $id = $db->value("SELECT ID FROM {$users} WHERE ID = ?", [$to]);
            return $id === null ? null : (int) $id;
        }
        $players = $db->table(Characters::TABLE);
        $id = $db->value("SELECT c.user_id FROM {$players} c JOIN {$users} u ON u.ID = c.user_id WHERE c.name_key = ?", [strtolower($to)]);
        return $id === null ? null : (int) $id;
    }

    /** The realtime nudge (mail.go): good once, for TELL_TTL, naming who and when it arrives. */
    private function tell(int $from, int $to, string $id, int $at): ?string
    {
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null) {
            return null;
        }
        $now = time();
        return RealtimeTicket::sign(['k' => 'mail', 'sub' => $from, 'to' => $to, 'n' => $id, 'at' => $at, 'iat' => $now, 'exp' => $now + self::TELL_TTL], $secret);
    }

    // —— Collecting ——

    #[Route(Method::Post, '/groddle/v1/mail/{id:[0-9a-f]+}/collect', policy: new Policy(Access::SignedIn))]
    public function collect(Request $request, string $id): Response
    {
        Logins::guard($request, (int) $this->minn->reader->userId); // 409 character_changed from a page of another character
        if (!self::isId($id)) {
            throw new RestError('groddle_mail_unknown', self::TEXT_NOTHING, 404);
        }
        $out = $this->collectFor($this->me(), $id);
        return Response::json($out, $out['status'] === 'refused' ? 409 : 200);
    }

    /**
     * Collecting one letter's things for its receiver (the game's Receive and the website's,
     * MailPages): once. The letter row is locked (FOR UPDATE) and the move is recorded once under its
     * op (settleAlone), so two Receives at once (the game and a web page, two tabs) settle one move and
     * the other answers "done" with the same receipt, which each save applies once (the trade slice's
     * applied list; Ledger::catchUp on a load).
     *
     * @return array{status: string, receipt?: ?array, letter?: array, why?: string, text?: string}
     */
    public function collectFor(int $me, string $id): array
    {
        if (!self::isId($id)) {
            return self::refused('not_found', self::TEXT_NOTHING);
        }
        return Ledger::atomically($this->minn->db, function () use ($id, $me): array {
            $db = $this->minn->db;
            $t = $db->table(self::TABLE);
            $now = time();
            $this->sweep($me, $now);
            $row = $db->row("SELECT * FROM {$t} WHERE id = ? FOR UPDATE", [$id]);
            if ($row === null || (int) $row['deliver_to'] !== $me || ((string) $row['class_tsid'] === '' && (int) $row['currants'] === 0)) {
                return self::refused('not_found', self::TEXT_NOTHING);
            }
            $op = self::op($id, 'c');
            if ($row['collected_at'] !== null) {
                return ['status' => 'done', 'receipt' => $this->receipt($op), 'letter' => $this->letters([$row], $me)[0]];
            }
            if (strtotime((string) $row['deliver_at'] . ' UTC') > $now) {
                return self::refused('early', self::TEXT_EARLY);
            }
            $got = ['items' => (string) $row['class_tsid'] === '' ? [] : [(string) $row['class_tsid'] => (int) $row['count']], 'currants' => (int) $row['currants']];
            self::settleAlone($this->minn, $op, $me, ['items' => [], 'currants' => 0], $got, 'collect', $now);
            $db->execute("UPDATE {$t} SET collected_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s', $now), $id]);
            $row = $db->row("SELECT * FROM {$t} WHERE id = ?", [$id]);
            return ['status' => 'collected', 'receipt' => $this->receipt($op), 'letter' => $this->letters([$row], $me)[0]];
        });
    }

    // —— Read and deleted ——

    #[Route(Method::Post, '/groddle/v1/mail/read', policy: new Policy(Access::SignedIn))]
    public function read(Request $request): Response
    {
        Logins::guard($request, (int) $this->minn->reader->userId);
        $ids = self::idList($request->json());
        if ($ids === null) {
            throw new RestError('groddle_mail_invalid', 'Not a list of letters.', 400);
        }
        $me = $this->me();
        return Response::json(['status' => 'read', 'read' => $this->markRead($me, $ids, time()), 'unread' => $this->unreadCount($me)]);
    }

    #[Route(Method::Post, '/groddle/v1/mail/delete', policy: new Policy(Access::SignedIn))]
    public function delete(Request $request): Response
    {
        Logins::guard($request, (int) $this->minn->reader->userId);
        $ids = self::idList($request->json(), self::DELETE_MAX);
        if ($ids === null) {
            throw new RestError('groddle_mail_invalid', 'Not a list of letters.', 400);
        }
        $me = $this->me();
        $out = $this->deleteFor($me, $ids, time());
        return Response::json(['status' => 'deleted'] + $out + ['unread' => $this->unreadCount($me)]);
    }

    /** The ids a read or delete call names: 1 to $max letter ids, each once; null when it is not that. */
    public static function idList(mixed $body, int $max = self::MARK_MAX): ?array
    {
        $ids = is_array($body) ? ($body['ids'] ?? null) : null;
        if (!is_array($ids) || $ids === [] || count($ids) > $max || !array_is_list($ids)) {
            return null;
        }
        foreach ($ids as $id) {
            if (!self::isId($id)) {
                return null;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Marks letters read for their receiver (mail_read, is_read true): those in $me's box that have
     * arrived and are not deleted. Returns the ids that are read now (marked here or before); a letter
     * that is not theirs, not here yet or deleted is left out.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    public function markRead(int $me, array $ids, int $now): array
    {
        if ($ids === []) {
            return [];
        }
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $db->execute("UPDATE {$t} SET read_at = ? WHERE deliver_to = ? AND id IN ({$marks}) AND deliver_at <= ? AND read_at IS NULL AND deleted_at IS NULL", [$stamp, $me, ...$ids, $stamp]);
        return array_map('strval', array_column($db->rows("SELECT id FROM {$t} WHERE deliver_to = ? AND id IN ({$marks}) AND read_at IS NOT NULL AND deleted_at IS NULL ORDER BY id", [$me, ...$ids]), 'id'));
    }

    /**
     * Deletes letters for their receiver (doMailDelete): those in $me's box that have arrived and hold
     * nothing left to collect (MailReadUI.as:540-541; a letter with things in it is refused, "You still
     * have attachments!", so nothing it holds is ever lost). A deleted letter is read too. Returns the
     * ids deleted (now or before) and the refused ones with why; one that is not theirs or not here yet
     * is in neither. The game's Delete all read mail (#1884) sends a mailbox at once: the rows are locked,
     * judged here one by one, and those that go are marked in one write.
     *
     * @param list<string> $ids
     * @return array{deleted: list<string>, refused: list<array{id: string, why: string, text: string}>}
     */
    public function deleteFor(int $me, array $ids, int $now): array
    {
        $deleted = $refused = [];
        if ($ids === []) {
            return ['deleted' => [], 'refused' => []];
        }
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        Ledger::atomically($db, function () use ($db, $t, $me, $ids, $stamp, &$deleted, &$refused): void {
            $deleted = $refused = $go = [];
            $marks = implode(', ', array_fill(0, count($ids), '?'));
            foreach ($db->rows("SELECT id, class_tsid, currants, collected_at, deleted_at FROM {$t} WHERE deliver_to = ? AND id IN ({$marks}) AND deliver_at <= ? ORDER BY id FOR UPDATE", [$me, ...$ids, $stamp]) as $r) {
                $id = (string) $r['id'];
                if ($r['deleted_at'] !== null) {
                    $deleted[] = $id;
                } elseif (self::holdsThings($r)) {
                    $refused[] = ['id' => $id, 'why' => 'attached', 'text' => self::TEXT_ATTACHED];
                } else {
                    $deleted[] = $go[] = $id;
                }
            }
            if ($go !== []) {
                $db->execute("UPDATE {$t} SET deleted_at = ?, read_at = COALESCE(read_at, ?) WHERE deliver_to = ? AND id IN (" . implode(', ', array_fill(0, count($go), '?')) . ') AND deleted_at IS NULL', [$stamp, $stamp, $me, ...$go]);
            }
        });
        return ['deleted' => $deleted, 'refused' => $refused];
    }

    /** PURE: whether a letter row still holds a stack or currants not collected. */
    public static function holdsThings(array $row): bool
    {
        return ((string) ($row['class_tsid'] ?? '') !== '' || (int) ($row['currants'] ?? 0) > 0) && ($row['collected_at'] ?? null) === null;
    }

    /**
     * How many letters in $me's box are unread: arrived, not deleted, listed by GET (the last
     * KEEP_DAYS, or older with things still in them) and shown (a plain letter from someone they
     * block is not: shown()). The website's Mailbox count. Returns are swept first, as GET does, so a
     * letter that came back is counted where the list shows it.
     */
    public function unreadCount(int $me): int
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $ignores = $db->table(Buddies::IGNORES);
        $now = time();
        Ledger::atomically($db, fn () => $this->sweep($me, $now));
        return (int) $db->value("SELECT COUNT(*) FROM {$t} m LEFT JOIN {$ignores} i ON i.user_id = m.deliver_to AND i.ignored_id = m.from_id
            WHERE m.deliver_to = ? AND m.deliver_at <= ? AND (m.deliver_at >= ? OR m.collected_at IS NULL) AND m.read_at IS NULL AND m.deleted_at IS NULL
              AND NOT (m.status <> 'returned' AND m.class_tsid = '' AND m.currants = 0 AND i.user_id IS NOT NULL)", [$me, gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d H:i:s', $now - self::KEEP_DAYS * 86400)]);
    }

    /**
     * The website's Mailbox (MailPages): the letters GET lists for $me, as Letters, with the next
     * arrival (ms) and the sent ones. Sweeps returns first, as GET does.
     *
     * @return array{letters: list<array>, sent: list<array>, next: ?int}
     */
    public function boxFor(int $me): array
    {
        $db = $this->minn->db;
        $now = time();
        Ledger::atomically($db, fn () => $this->sweep($me, $now));
        $t = $db->table(self::TABLE);
        $since = gmdate('Y-m-d H:i:s', $now - self::KEEP_DAYS * 86400);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $in = $db->rows("SELECT * FROM {$t} WHERE deliver_to = ? AND deliver_at <= ? AND (deliver_at >= ? OR collected_at IS NULL) AND deleted_at IS NULL ORDER BY (collected_at IS NULL AND (class_tsid <> '' OR currants > 0)) DESC, (read_at IS NULL) DESC, deliver_at DESC, id LIMIT " . self::LIST_MAX, [$me, $stamp, $since]);
        // Letters that still hold something, then unread ones, take the page first: over a hundred newer ones never
        // hide goods that wait. Shown newest first all the same.
        usort($in, static fn (array $a, array $b): int => [(string) $b['deliver_at'], (string) $a['id']] <=> [(string) $a['deliver_at'], (string) $b['id']]);
        $ignoring = $this->ignoring($me);
        $in = array_values(array_filter($in, static fn (array $r): bool => self::shown($r, $ignoring)));
        $sent = $db->rows("SELECT * FROM {$t} WHERE from_id = ? AND created_at >= ? ORDER BY created_at DESC, id LIMIT " . self::LIST_MAX, [$me, $since]);
        $next = $db->value("SELECT MIN(deliver_at) FROM {$t} WHERE deliver_to = ? AND deliver_at > ?", [$me, $stamp]);
        return ['letters' => $this->letters($in, $me), 'sent' => $this->letters($sent, $me), 'next' => is_string($next) ? self::ms($next) : null];
    }

    // —— Returns ——

    /**
     * Letters with things in them, not collected, sent by or to this player,
     * whose receiver is gone or blocks the sender now: back to the sender.
     */
    private function sweep(int $me, int $now): void
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $users = $db->table('users');
        $ignores = $db->table(Buddies::IGNORES);
        $rows = $db->rows("SELECT m.id, m.from_id, m.to_id, (u.ID IS NULL) AS gone, (i.user_id IS NOT NULL) AS blocked FROM {$t} m
            LEFT JOIN {$users} u ON u.ID = m.to_id
            LEFT JOIN {$ignores} i ON i.user_id = m.to_id AND i.ignored_id = m.from_id
            WHERE (m.from_id = ? OR m.to_id = ?) AND m.status = 'sent' AND m.collected_at IS NULL AND (m.class_tsid <> '' OR m.currants > 0)
              AND (u.ID IS NULL OR i.user_id IS NOT NULL) LIMIT 100", [$me, $me]);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        foreach ($rows as $r) {
            $why = (int) $r['gone'] === 1 ? 'gone' : 'blocked';
            $db->execute("UPDATE {$t} SET status = 'returned', why = ?, deliver_to = from_id, deliver_at = ?, returned_at = ?, read_at = NULL, deleted_at = NULL WHERE id = ? AND status = 'sent' AND collected_at IS NULL", [$why, $stamp, $stamp, (string) $r['id']]);
            (Ledger::fromSeams($this->minn))->log((int) $r['from_id'], 'mail', ['mail' => (string) $r['id'], 'did' => 'returned', 'why' => $why], $now);
        }
    }

    // —— The ledger ——

    /**
     * One move in one character's ledger, recorded once as a settled trade
     * with nobody (LedgerAuction::settleAlone's record). Returns null when it
     * moved (or was recorded before), else what the ledger lacked: 'currants'
     * or the class ('void' for an op recorded as refused).
     *
     * @param array{items: array<string,int>, currants: int} $gave
     * @param array{items: array<string,int>, currants: int} $got
     */
    public static function settleAlone(Seams $minn, string $op, int $user, array $gave, array $got, string $why, int $now): ?string
    {
        $db = $minn->db;
        $trades = $db->table(Ledger::TRADES);
        $economy = Economy::shared();
        $unpriced = [];
        foreach ($gave['items'] as $c => $n) {
            if (!$economy->tradeable((string) $c)) {
                $unpriced[(string) $c] = $n;
            }
        }
        // #217: the save row first, then the trade and ledger rows, as a save write takes them
        // (MultiplayerSave, Ledger::write; LedgerUse inserts trade rows under it).
        $save = $unpriced === [] ? null : self::lockSave($db, $user);
        $held = $db->row("SELECT status FROM {$trades} WHERE trade_id = ? FOR UPDATE", [$op]);
        if ($held !== null) {
            return $held['status'] === 'settled' ? null : 'void';
        }
        foreach (array_keys($unpriced) as $c) {
            if (!self::unpriced((string) $c)) {
                return (string) $c;
            }
        }
        $ledger = Ledger::fromSeams($minn);
        $state = $ledger->lock($user, $now);
        if ($save !== null && ($short = self::unpricedShort($db, $user, $save, $unpriced)) !== null) {
            return $short;
        }
        foreach ($gave['items'] as $c => $n) {
            if ($economy->tradeable((string) $c) && ($state['items'][$c] ?? 0) < $n) {
                return (string) $c;
            }
        }
        if ($state['currants'] < $gave['currants']) {
            return 'currants';
        }
        // #217: only the classes the ledger carries move in it; an unpriced one moves in the saves, by the receipt.
        $delta = ['items' => [], 'currants' => $got['currants'] - $gave['currants']];
        foreach ($gave['items'] as $c => $n) {
            if ($economy->tradeable((string) $c)) {
                $delta['items'][$c] = ($delta['items'][$c] ?? 0) - $n;
            }
        }
        foreach ($got['items'] as $c => $n) {
            if ($economy->tradeable((string) $c)) {
                $delta['items'][$c] = ($delta['items'][$c] ?? 0) + $n;
            }
        }
        $after = LedgerMath::add(['items' => $state['items'], 'currants' => $state['currants']], $delta);
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $db->execute('UPDATE ' . $db->table(Ledger::TABLE) . ' SET currants = ?, updated_at = ? WHERE user_id = ?', [$after['currants'], $stamp, $user]);
        $items = $db->table(Ledger::ITEMS);
        foreach (array_keys($delta['items']) as $c) {
            $count = (int) ($after['items'][$c] ?? 0);
            if ($count <= 0) {
                $db->execute("DELETE FROM {$items} WHERE user_id = ? AND class_tsid = ?", [$user, (string) $c]);
            } else {
                $db->execute("INSERT INTO {$items} (user_id, class_tsid, count) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE count = VALUES(count)", [$user, (string) $c, $count]);
            }
        }
        $db->execute("INSERT INTO {$trades} (trade_id, status, a_id, b_id, a_gave, b_gave, b_applied_at, created_at) VALUES (?, 'settled', ?, 0, ?, ?, ?, ?)", [$op, $user, self::goodsJson($gave), self::goodsJson($got), $stamp, $stamp]);
        $ledger->log($user, 'mail', ['mail' => $op, 'did' => $why, 'gave' => ['items' => (object) $gave['items'], 'currants' => $gave['currants']], 'got' => ['items' => (object) $got['items'], 'currants' => $got['currants']]], $now);
        return null;
    }

    /**
     * #217: the stored save's entries, its row locked (FOR UPDATE), so two letters cannot both take
     * the last one and a save write waits for the letter.
     *
     * @return array<string, mixed>
     */
    private static function lockSave(Db $db, int $user): array
    {
        $stored = $db->value('SELECT data FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ? FOR UPDATE', [$user]);
        $save = is_string($stored) ? json_decode($stored, true) : null;
        return is_array($save['entries'] ?? null) ? $save['entries'] : [];
    }

    /**
     * #217: the first unpriced class the stored save ($entries, locked by lockSave) does not hold
     * enough of, or null. What the save holds is its pack (playerState inventory) less what this
     * character's settled moves the save has not applied yet give away (a letter sent a moment ago;
     * those it gets are not counted until the save shows them). Called with the save and ledger rows
     * locked: the trade rows are read FOR UPDATE, so a letter another request settled after this
     * transaction's snapshot is seen (a plain read would miss it), in the order a save write takes
     * them (save, ledger, trades). Only a letter's -s receipt can give an unpriced class (Ledger::settle
     * refuses one, and -s is always a_id = sender, b_id = 0), so one read of those rows by the a_id
     * index: no gap lock on the b_id index, where every settleAlone, use and yard receipt inserts.
     *
     * @param array<string, mixed> $entries
     * @param array<string,int> $want class -> count
     */
    private static function unpricedShort(Db $db, int $user, array $entries, array $want): ?string
    {
        $state = is_string($entries['playerState'] ?? null) ? json_decode($entries['playerState'], true) : null;
        $inv = is_array($state['inventory'] ?? null) ? $state['inventory'] : [];
        $applied = LedgerMath::applied($entries);
        $gone = [];
        $t = $db->table(Ledger::TRADES);
        $rows = $db->rows("SELECT trade_id, a_gave AS gave FROM {$t} WHERE a_id = ? AND trade_id LIKE 'mail-%-s' AND status = 'settled' AND a_applied_at IS NULL FOR UPDATE", [$user]);
        foreach ($rows as $r) {
            if (in_array((string) $r['trade_id'], $applied, true)) {
                continue;
            }
            foreach (LedgerMath::goods(json_decode((string) $r['gave'], true))['items'] as $c => $n) {
                $gone[$c] = ($gone[$c] ?? 0) + $n;
            }
        }
        return self::unpricedLacking($inv, $gone, $want);
    }

    /**
     * The pure part of unpricedShort (tests share it): the first class of $want the pack holds fewer
     * of, after $gone, than wanted; null when all are there.
     *
     * @param array<string,mixed> $inv the save's inventory
     * @param array<string,int> $gone
     * @param array<string,int> $want
     */
    public static function unpricedLacking(array $inv, array $gone, array $want): ?string
    {
        foreach ($want as $c => $n) {
            if (LedgerMath::count($inv[$c] ?? 0) - ($gone[$c] ?? 0) < $n) {
                return (string) $c;
            }
        }
        return null;
    }

    /** One recorded move as a save applies it, or null. */
    private function receipt(string $op): ?array
    {
        $r = $this->minn->db->row('SELECT trade_id, a_gave, b_gave FROM ' . $this->minn->db->table(Ledger::TRADES) . " WHERE trade_id = ? AND status = 'settled'", [$op]);
        return $r === null ? null : self::withCopy($this->minn->db, self::receiptOf($r));
    }

    /**
     * The mail moves this character's save has not applied yet: those of the last PENDING_FOR, and
     * before them any older one taken from a letter (isCollect) or with an unpriced class, which waits
     * until the save applies it (waitsForSave, as Ledger::pending keeps it).
     */
    private function receipts(int $me): array
    {
        $db = $this->minn->db;
        $t = $db->table(Ledger::TRADES);
        $cut = gmdate('Y-m-d H:i:s', time() - Ledger::PENDING_FOR);
        $where = "WHERE a_id = ? AND b_id = 0 AND status = 'settled' AND a_applied_at IS NULL AND trade_id LIKE 'mail-%'";
        $economy = Economy::shared();
        $old = array_values(array_filter(
            $db->rows("SELECT trade_id, a_gave, b_gave FROM {$t} {$where} AND created_at < ? ORDER BY created_at, trade_id LIMIT 1000", [$me, $cut]),
            static fn (array $r): bool => self::isCollect((string) $r['trade_id']) || self::waitsForSave((string) $r['trade_id'], LedgerMath::goods(json_decode((string) $r['a_gave'], true)), LedgerMath::goods(json_decode((string) $r['b_gave'], true)), $economy),
        ));
        $rows = $db->rows("SELECT trade_id, a_gave, b_gave FROM {$t} {$where} AND created_at >= ? ORDER BY created_at, trade_id LIMIT 60", [$me, $cut]);
        return array_map(static fn (array $r): array => self::withCopy($db, self::receiptOf($r)), array_slice([...$old, ...$rows], 0, 60));
    }

    /**
     * #217: whether a settled move waits for the save however long that takes (Ledger::pending
     * never counts it applied by age, receipts keeps listing it, as an administrator's give):
     * a letter's receipt (mail-<id>-s or -c) that carries a class the ledger does not carry, which
     * nothing but the receipt moves. Forgiven, a sender's save would keep what the receiver got.
     *
     * @param array{items: array<string,int>, currants: int} $gave
     * @param array{items: array<string,int>, currants: int} $got
     */
    public static function waitsForSave(string $trade, array $gave, array $got, Economy $economy): bool
    {
        if (preg_match('/^mail-[0-9a-f]{16}-[sc]$/', $trade) !== 1) {
            return false;
        }
        foreach ([...array_keys($gave['items']), ...array_keys($got['items'])] as $c) {
            if (!$economy->tradeable((string) $c)) {
                return true;
            }
        }
        return false;
    }

    /**
     * PURE (#1884): a letter's or an auction delivery's goods taken by their receiver (mail-<id>-c, auc-<id>-d).
     * Its receipt is all that brings them, so it waits for the save however long that takes, as an administrator's
     * give does: taken on the website (or in a game that closed before it saved) by a player who came back more
     * than PENDING_FOR later, it was counted applied and what was in the letter never reached the pack.
     */
    public static function isCollect(string $trade): bool
    {
        return preg_match('/^(?:mail-[0-9a-f]{16}-c|auc-[0-9a-f]{16}-d)$/', $trade) === 1;
    }

    /**
     * The wear and words of what a letter or an auction delivery held (isCollect), read from its own row, which
     * keeps them as they were sent (a letter back from the Post and a listing back from the Auction House too):
     * r its points, t one copy's words as they go out, cleaned again (CopyTags). Null when it had neither.
     *
     * @return array{c: string, r: ?int, t: mixed}|null
     */
    public static function copyOf(Db $db, string $op): ?array
    {
        if (!self::isCollect($op)) {
            return null;
        }
        $t = $db->table(str_starts_with($op, 'auc-') ? LedgerAuction::TABLE : self::TABLE);
        $row = $db->row("SELECT class_tsid, count, r, tag FROM {$t} WHERE id = ?", [explode('-', $op)[1]]);
        if ($row === null || (string) $row['class_tsid'] === '') {
            return null;
        }
        $c = (string) $row['class_tsid'];
        $raw = CopyTags::decode($row['tag']);
        $tag = $raw === null ? null : CopyTags::decode(CopyTags::json(Economy::shared(), $c, (int) $row['count'], $raw));
        if ($tag !== null && $c === CopyTags::NOTE) {
            // Its cleaned words with the writer the site found and their name, as the letter shows them.
            $tag = ['title' => $tag['title'], 'body' => $tag['body']] + (array) GroundNotes::outOne($db, $row['tag']);
        }
        $r = $row['r'] === null ? null : max(0, min(1000000, (int) $row['r']));
        return $r === null && $tag === null ? null : ['c' => $c, 'r' => $r, 't' => $tag];
    }

    /** A receipt with the wear ("r") and words ("t") of the copy it brings, beside its class and count. */
    public static function withCopy(Db $db, array $receipt): array
    {
        $copy = self::copyOf($db, $receipt['op']);
        foreach ($copy === null ? [] : $receipt['got']['items'] as $i => $it) {
            if ($it['c'] === $copy['c']) {
                $receipt['got']['items'][$i] = $it + ($copy['r'] === null ? [] : ['r' => $copy['r']]) + ($copy['t'] === null ? [] : ['t' => $copy['t']]);
            }
        }
        return $receipt;
    }

    /**
     * What was taken out of a letter or an auction delivery, applied to a stored save (Ledger::catchUp and
     * reapply): the counts and currants, and the copies that came keep their wear and words (js/tools.js copies,
     * LedgerDrop::withToolPoints), as the game's own apply does (features/player-mail-feature.js applyReceipt).
     *
     * @param array{trade: string, gave: array, got: array} $p
     */
    public static function catchUp(Db $db, array $entries, array $p): array
    {
        if (in_array($p['trade'], LedgerMath::applied($entries), true)) {
            return $entries;
        }
        $state = is_string($entries['playerState'] ?? null) ? json_decode($entries['playerState'], true) : null;
        $out = LedgerMath::applyTrade($entries, $p['trade'], $p['gave'], $p['got']);
        $copy = self::copyOf($db, $p['trade']);
        $n = $copy === null ? 0 : (int) ($p['got']['items'][$copy['c']] ?? 0);
        // Unchanged: a save that can't be read took nothing in.
        if ($n < 1 || $out === $entries) {
            return $out;
        }
        return LedgerDrop::withToolPoints($out, $copy['c'], array_fill(0, $n, $copy['r']), LedgerMath::count($state['inventory'][$copy['c']] ?? 0), $n, null, $copy['t'] === null ? null : [$copy['t']]);
    }

    private static function receiptOf(array $r): array
    {
        $out = ['op' => (string) $r['trade_id']];
        foreach (['gave' => 'a_gave', 'got' => 'b_gave'] as $k => $col) {
            $g = LedgerMath::goods(json_decode((string) $r[$col], true));
            $items = [];
            foreach ($g['items'] as $c => $n) {
                $items[] = ['c' => (string) $c, 'n' => $n];
            }
            $out[$k] = ['items' => $items, 'currants' => $g['currants']];
        }
        return $out;
    }

    // —— Answers ——

    /** @return list<int> the players this one blocks */
    private function ignoring(int $me): array
    {
        $db = $this->minn->db;
        return array_map('intval', array_column($db->rows('SELECT ignored_id FROM ' . $db->table(Buddies::IGNORES) . ' WHERE user_id = ?', [$me]), 'ignored_id'));
    }

    /** build_mail_check_msg 1356-1358: a plain letter from someone the reader blocks is not shown; one with things in it is. */
    public static function shown(array $row, array $ignoring): bool
    {
        if ((string) $row['status'] === 'returned') {
            return true;
        }
        $plain = (string) $row['class_tsid'] === '' && (int) $row['currants'] === 0;
        return !($plain && in_array((int) $row['from_id'], $ignoring, true));
    }

    private function letters(array $rows, int $me): array
    {
        $ids = [];
        foreach ($rows as $r) {
            $ids[] = (int) $r['from_id'];
            $ids[] = (int) $r['to_id'];
            if ($r['quote_from'] !== null) {
                $ids[] = (int) $r['quote_from'];
            }
            if ((string) $r['class_tsid'] === CopyTags::NOTE && ($a = GroundNotes::authorOf($r['tag'] ?? null)) > 0) {
                $ids[] = $a;
            }
        }
        $names = (new Characters($this->minn->db))->namesOf($ids);
        $who = static fn (int $id): array => ['id' => $id, 'name' => $id === 0 ? self::SYSTEM_NAME : ($names[$id] ?? 'Someone')];
        $out = [];
        foreach ($rows as $r) {
            $returned = (string) $r['status'] === 'returned';
            $box = (int) $r['deliver_to'] === $me && (int) $r['from_id'] !== $me ? 'in' : ($returned && (int) $r['deliver_to'] === $me ? 'returned' : 'sent');
            $item = (string) $r['class_tsid'] === '' ? null : ['c' => (string) $r['class_tsid'], 'n' => (int) $r['count']];
            if ($item !== null && $r['r'] !== null) {
                $item['r'] = (int) $r['r'];
            }
            if ($item !== null && $item['n'] === 1 && isset($r['tag']) && ($tag = CopyTags::decode($r['tag'])) !== null) {
                // R63: a note's words go out with their writer's name, as on the ground.
                $item['t'] = $item['c'] === CopyTags::NOTE ? GroundNotes::out($tag, $names) : $tag;
            }
            $letter = [
                'id' => (string) $r['id'], 'box' => $box, 'from' => $who((int) $r['from_id']), 'to' => $who((int) $r['to_id']),
                'text' => (string) $r['text'], 'item' => $item, 'currants' => (int) $r['currants'], 'postage' => (int) $r['postage'],
                'at' => self::ms($r['deliver_at']), 'sent' => self::ms($r['created_at']), 'collected' => $r['collected_at'] !== null,
                'reply' => $r['quote_from'] === null ? null : ['text' => (string) $r['quote'], 'from' => $who((int) $r['quote_from'])],
                'replied' => $r['replied_at'] !== null,
            ];
            if ($box !== 'sent') {
                $letter['read'] = ($r['read_at'] ?? null) !== null;
            }
            if (($subject = self::subject($r)) !== null) {
                $letter['subject'] = $subject;
            }
            if ($returned) {
                $letter['why'] = (string) $r['why'];
                $letter['returned'] = sprintf((string) $r['why'] === 'gone' ? self::TEXT_RETURN_GONE : self::TEXT_RETURN_BLOCKED, $letter['to']['name']);
            }
            $out[] = $letter;
        }
        return $out;
    }

    private static function refused(string $why, string $text): array
    {
        return ['status' => 'refused', 'why' => $why, 'text' => $text];
    }

    private static function ms(mixed $datetime): int
    {
        return is_string($datetime) && $datetime !== '' ? (int) strtotime($datetime . ' UTC') * 1000 : 0;
    }

    private function me(): int
    {
        return $this->minn->reader->userId;
    }

    // —— Pure rules (tests share them) ——

    public static function rules(): array
    {
        return ['textMax' => self::TEXT_MAX, 'countMax' => self::COUNT_MAX, 'currantsMax' => self::CURRANTS_MAX, 'delay' => self::DELAY, 'delayAttached' => self::DELAY_ATTACHED, 'baseCost' => self::BASE_COST, 'postageMax' => self::POSTAGE_MAX, 'mailboxMax' => self::MAILBOX_MAX, 'sendPerHour' => self::SEND_PER_HOUR];
    }

    /**
     * mail_get_message_cost 1295-1312 with the currants included (doMailSend
     * charges cost with them): 2, + round(max(1, base * 0.1 * count)) for a
     * stack, + round(currants * 0.1), at most 200, + the currants. Math.round
     * is floor(x + 0.5).
     */
    public static function cost(?string $class, int $count, int $currants): int
    {
        $cost = self::BASE_COST;
        if ($class !== null && $count > 0) {
            $cost += (int) floor(max(1.0, self::baseCost($class) * 0.1 * $count) + 0.5);
        }
        if ($currants > 0) {
            $cost += (int) floor($currants * 0.1 + 0.5);
        }
        return min(self::POSTAGE_MAX, $cost) + max(0, $currants);
    }

    /** A class's base_cost (data/mail.json, the game repo's tools/build-mail.mjs), 0 when it has none. */
    public static function baseCost(string $class): float
    {
        $v = self::table()['base'][$class] ?? 0;
        return is_int($v) || is_float($v) ? (float) $v : 0.0;
    }

    /**
     * #217: whether a letter may hold this class: one the ledger carries or an unpriced one
     * (data/mail.json), and never one Glitch refused (no_mail, soulbound, the hogtied piggy).
     */
    public static function mailable(string $class): bool
    {
        if (isset(self::table()['refused'][$class])) {
            return false;
        }
        return Economy::shared()->tradeable($class) || self::unpriced($class);
    }

    /** #217: a pack class the ledger does not carry that a letter may still hold (data/mail.json unpriced). */
    public static function unpriced(string $class): bool
    {
        return !isset(self::table()['refused'][$class]) && in_array($class, self::table()['unpriced'], true);
    }

    /** @return array{base: array<string, int|float>, unpriced: list<string>, refused: array<string, string>} */
    private static function table(): array
    {
        static $table = null;
        if ($table === null) {
            $file = dirname(__DIR__) . '/data/mail.json';
            $raw = json_decode(is_file($file) ? (string) file_get_contents($file) : '', true);
            $table = [
                'base' => is_array($raw['base'] ?? null) ? $raw['base'] : [],
                'unpriced' => is_array($raw['unpriced'] ?? null) ? array_values(array_filter($raw['unpriced'], 'is_string')) : [],
                'refused' => is_array($raw['refused'] ?? null) ? $raw['refused'] : [],
            ];
        }
        return $table;
    }

    /** The ledger record of one move: mail-<id>-s (sent), -c (collected). */
    public static function op(string $id, string $what): string
    {
        return "mail-{$id}-{$what}";
    }

    /** A letter's id: 16 hex the sender's game makes, so a letter sent twice is one letter. */
    public static function isId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{16}$/', $id) === 1;
    }

    private static function goodsJson(array $goods): string
    {
        $items = [];
        foreach ($goods['items'] as $c => $n) {
            $items[] = ['c' => (string) $c, 'n' => (int) $n];
        }
        return (string) json_encode(['items' => $items, 'currants' => (int) $goods['currants']], JSON_UNESCAPED_SLASHES);
    }
}
