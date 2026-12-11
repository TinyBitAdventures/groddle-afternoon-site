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
use Minn\Http\RouteMiss;
use Minn\RestError;

/**
 * The Mailbox (Austin 2026-12-05: "There are other in-game communications channels, like the mailbox,
 * which aren't currently wired into the /chat/ page ... the inbox should have a bit of a different UI.
 * It should [show] in-game attachments with ability to receive them. It should operate like an inbox
 * with ability to read, open and close messages."): a signed-in player's letters from other players
 * (and from the game, and ones that came back from the Post) in the Community app, drawn whole on the
 * server like Support (CommunityPages' frame and rail), so it reads and works without JavaScript:
 *
 *   /chat/mail/              the letters, newest first: who from, the subject or first line, when, a chip
 *                            for what is enclosed (the item's icon and count, the currants), unread ones
 *                            bold; ?box=sent your sent letters. On a wide screen a reading pane beside it
 *   /chat/mail/<id>/         one letter open: the whole letter, what it holds with Receive, Delete once
 *                            nothing is left in it, and Close. Opening it reads it, here and in the game
 *   POST <id>/receive/, <id>/delete/   the forms, back to the letter or the list (303)
 *
 * The same letters and rules as the game's mailbox: every read and write goes through LedgerMail
 * (boxFor, markRead, collectFor, deleteFor), so a letter read here is read in the game and the other
 * way round (read_at), Receive is the game's own collect (one move under the letter's op, which each
 * save applies once), and a delete reaches the game at its next look (GET mail's "deleted").
 *
 * What differs from the game, and why:
 * - Receive away from a mailbox: the game keeps a player's parcel for a mailbox (HOMES2, js/player-mail.js);
 *   Austin asked for Receive here. The website cannot see the pack, so a full pack is not refused as the
 *   game refuses it (get_message_goodies 646): what has no room waits with the magic rock, the game's own
 *   overflow (js/pack-slots.js), and comes back when room frees. The letter says so before Receive.
 * - No writing or replying here (a call for Austin); the letter says to reply from a mailbox in the game.
 * - No Archive: the game's archive is kept in its save only, so the website shows archived letters in
 *   the Inbox.
 * - Letters still on their way are not shown, as the game shows none (build_mail_check_msg 1347).
 *
 * Forms carry the page's REST nonce (CommunityPages::nonceRefusal), as the boards' do. Another player's
 * letter, and a letter that is not there, are the site's 404.
 */
final readonly class MailPages
{
    /** The address under /chat/ (never a board's slug: CommunityText::BOARDS). */
    public const SLUG = 'mail';
    /** What CommunityPages' rail marks on these pages. */
    public const ACTIVE = 'mail';
    public const BASE = '/chat/mail/';

    public const COPY = [
        'lead' => 'Letters from other players and from the game. Only you can read your mail.',
        'signedOut' => 'Sign in to read your mail.',
        'rail' => 'Letters and parcels',
        'empty' => 'This folder is pleasingly empty.', // game.js renderMailboxPanel
        'emptySent' => 'Letters you send from a mailbox in the game show here.',
        'pick' => 'Choose an envelope to read it.',
        'reply' => 'To reply, open a mailbox in the game.',
        'collectedHint' => 'It reaches your pack in the game within a few minutes, or when you next play.',
        'roomHint' => 'Anything your pack has no room for waits with your magic rock until you make room.',
        'waiting' => 'Waiting in this envelope', // game.js renderMailboxReader
        'collected' => 'Collected',
        'sentWith' => 'Sent with it',
        'nothingLeft' => 'There is nothing left to receive.', // game.js receive toast
        'deleted' => 'Letter deleted.',
        'deleteHint' => 'Delete takes it out of your mailbox here and in the game.',
    ];

    /** The folders, in the game's order (game.js mailbox folders; Archive stays in the game). */
    public const BOXES = ['in' => 'Inbox', 'sent' => 'Sent'];

    public function __construct(private Seams $minn)
    {
    }

    // The list

    #[Route(Method::Get, '/chat/mail', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        return Response::redirect(self::BASE . self::query($request), 301);
    }

    #[Route(Method::Get, '/chat/mail/', policy: new Policy(Access::Public))]
    public function index(Request $request): Response
    {
        return $this->boxPage($request, null, '', 200);
    }

    // One letter

    #[Route(Method::Get, '/chat/mail/{id:[0-9a-f]+}', policy: new Policy(Access::Public))]
    public function bareLetter(Request $request, string $id): Response
    {
        if (!LedgerMail::isId($id)) {
            throw new RouteMiss();
        }
        return Response::redirect(self::BASE . $id . '/' . self::query($request), 301);
    }

    #[Route(Method::Get, '/chat/mail/{id:[0-9a-f]+}/', policy: new Policy(Access::Public))]
    public function letter(Request $request, string $id): Response
    {
        if (!LedgerMail::isId($id)) {
            throw new RouteMiss();
        }
        return $this->boxPage($request, $id, '', 200);
    }

    #[Route(Method::Post, '/chat/mail/{id:[0-9a-f]+}/receive/', policy: new Policy(Access::Public))]
    public function receive(Request $request, string $id): Response
    {
        if (!LedgerMail::isId($id)) {
            throw new RouteMiss();
        }
        $form = $request->json();
        try {
            $me = $this->writer($form);
            $out = (new LedgerMail($this->minn))->collectFor($me, $id);
            $said = match (true) {
                $out['status'] === 'collected' => 'received',
                $out['status'] === 'done' => 'done',
                ($out['why'] ?? '') === 'early' => 'early',
                default => 'nothing',
            };
            if ($said === 'nothing' && !$this->ownsLetter($me, $id)) {
                throw new RouteMiss();
            }
            // A letter not here yet is not shown (as the game shows none): the list says so.
            return Response::redirect(self::BASE . ($said === 'early' ? '' : $id . '/') . '?said=' . $said, 303);
        } catch (RestError $e) {
            return $this->boxPage($request, $id, $e->getMessage(), $e->status);
        }
    }

    #[Route(Method::Post, '/chat/mail/{id:[0-9a-f]+}/delete/', policy: new Policy(Access::Public))]
    public function delete(Request $request, string $id): Response
    {
        if (!LedgerMail::isId($id)) {
            throw new RouteMiss();
        }
        $form = $request->json();
        try {
            $me = $this->writer($form);
            $out = (new LedgerMail($this->minn))->deleteFor($me, [$id], time());
            if (in_array($id, $out['deleted'], true)) {
                return Response::redirect(self::BASE . '?said=deleted', 303);
            }
            if ($out['refused'] === []) {
                throw new RouteMiss();
            }
            return $this->boxPage($request, $id, LedgerMail::TEXT_ATTACHED, 409);
        } catch (RestError $e) {
            return $this->boxPage($request, $id, $e->getMessage(), $e->status);
        }
    }

    /**
     * The Mailbox: the folder's letters, and the letter $open beside them (read as it opens). $error: a
     * refused form's words, shown on the letter.
     */
    private function boxPage(Request $request, ?string $open, string $error, int $status): Response
    {
        $community = new Community($this->minn);
        $viewer = $community->viewer();
        if ($viewer['id'] <= 0) {
            return $this->signedOut($community, $viewer);
        }
        $me = (int) $viewer['id'];
        $mail = new LedgerMail($this->minn);
        if ($open !== null) {
            // Opening it reads it (mail_read), as the game's reader does; a letter that is not theirs is untouched.
            $mail->markRead($me, [$open], time());
        }
        $box = $mail->boxFor($me);
        // Sent is your letters as you sent them (js/player-mail.js sentRow): one that came back is in the Inbox too, from the Post.
        $box['sent'] = array_map(static function (array $l): array {
            unset($l['read'], $l['returned'], $l['why']);
            return ['box' => 'sent'] + $l;
        }, $box['sent']);
        $letter = null;
        foreach ([...$box['letters'], ...$box['sent']] as $l) {
            if ($open !== null && $l['id'] === $open && $letter === null) {
                $letter = $l;
            }
        }
        if ($open !== null && $letter === null) {
            throw new RouteMiss();
        }
        $folder = $letter !== null ? ($letter['box'] === 'sent' ? 'sent' : 'in') : self::box($request->query('box'));
        $rows = $folder === 'sent' ? $box['sent'] : $box['letters'];
        $unread = count(array_filter($box['letters'], static fn (array $l): bool => empty($l['read'])));
        $now = time();
        $tiles = $community->authors(array_values(array_unique(array_filter(array_map(static fn (array $l): int => (int) $l[$l['box'] === 'sent' ? 'to' : 'from']['id'], $rows)))));
        $items = new MailItems(StaticRoot::fromSite($this->minn)->dir);
        $list = '';
        foreach ($rows as $l) {
            $list .= "\n      " . self::rowHtml($l, $now, $items, $l['id'] === $open, $tiles);
        }
        $folders = '';
        foreach (self::BOXES as $key => $label) {
            $n = $key === 'sent' ? count($box['sent']) : count($box['letters']);
            $folders .= '<a class="cx-chip cmail-folder" href="' . Html::attr(self::BASE . ($key === 'in' ? '' : '?box=' . $key)) . '"' . ($key === $folder ? ' aria-current="page"' : '') . '>'
                . Html::esc($label) . ' <span class="cmail-n">' . number_format($n) . '</span></a>';
        }
        $note = CommunityText::count(count($box['letters']), 'letter', 'letters') . ($unread > 0 ? ' · ' . number_format($unread) . ' unread' : '');
        $empty = '<p class="cempty cx-empty cmail-empty">' . Html::esc(self::COPY[$folder === 'sent' ? 'emptySent' : 'empty']) . '</p>';
        $reader = $letter === null
            ? '<div class="cmail-pick" data-mail-pick><p>' . Html::esc(self::COPY['pick']) . '</p></div>'
            : self::letterHtml($letter, $viewer, $now, $items, self::said($request, $letter, $items), $error, $tiles);
        $main = '<section class="cx-conv cmail" aria-labelledby="cx-conv-title" data-mail-box="' . $folder . '" data-mail-view="' . ($letter === null ? 'list' : 'letter') . '" data-mail-unread="' . $unread . '"' . ($letter === null ? '' : ' data-mail-open="' . Html::attr($letter['id']) . '"') . '>'
            . CommunityPages::head('Mailbox', $note, 'cx-conv-title', '', true, self::COPY['lead'])
            . '<div class="cmail-split">'
            . '<div class="cmail-listcol cx-log" data-cx-log>'
            . '<nav class="cmail-folders" aria-label="Your mail by folder">' . $folders . '</nav>'
            . ($letter === null ? self::saidLine(self::said($request, null, $items)) : '')
            . ($list === '' ? $empty : "<ul class=\"cx-list cmail-list\" data-mail-list>{$list}\n    </ul>")
            . '</div>'
            . '<div class="cmail-reader" data-mail-reader>' . $reader . '</div>'
            . '</div></section>';
        $title = $letter === null ? 'Mailbox – Community' : self::title($letter) . ' – Mailbox';
        return (new CommunityPages($this->minn))->appPage($community, $viewer, self::ACTIVE, $main, $title, self::COPY['lead'], $status);
    }

    /** The rail's Mailbox entry (CommunityPages::shell, signed-in players with a character): the letters, with how many are unread. */
    public static function railSection(int $unread, bool $current): string
    {
        return '<section class="cx-sec" aria-labelledby="cx-sec-mail"><h2 class="cx-sec-title" id="cx-sec-mail">Mailbox</h2><ul class="cx-list">'
            . '<li><a class="cx-row cmail-rail" href="' . self::BASE . '"' . ($current ? ' aria-current="page"' : '') . ' data-cx-mail>'
            . '<span class="cx-av cx-av-lg cmail-rail-icon" aria-hidden="true">' . self::ICON_ENVELOPE . '</span>'
            . '<span class="cx-txt"><span class="cx-name"><span class="cx-label">Your mail</span></span><span class="cx-last">' . Html::esc(self::COPY['rail']) . '</span></span>'
            . '<span class="cx-badge" data-cx-mail-unread title="' . Html::attr(number_format($unread) . ' unread') . '"' . ($unread > 0 ? '' : ' hidden') . '>' . ($unread > 99 ? '99+' : $unread) . '</span>'
            . '</a></li></ul></section>';
    }

    /**
     * One letter as a row of the list: who it is from (to, in Sent), the subject or the first line,
     * when it came, a chip for each thing enclosed, unread ones bold with a dot.
     *
     * @param array<string, mixed> $l a Letter (LedgerMail::letters)
     * @param array<int, array<string, mixed>> $tiles Community::authors
     */
    public static function rowHtml(array $l, int $now, MailItems $items, bool $current = false, array $tiles = []): string
    {
        $sent = $l['box'] === 'sent';
        $unread = !$sent && empty($l['read']);
        $who = self::party($l);
        $line = isset($l['subject']) || $l['box'] === 'returned' ? self::title($l) : CommunityText::snippet((string) $l['text'], 90);
        $chips = self::chips($l, $items);
        return '<li><a class="cx-row cmail-row' . ($unread ? ' is-unread' : '') . '" href="' . Html::attr(self::BASE . $l['id'] . '/') . '" data-mail-letter="' . Html::attr($l['id']) . '"' . ($current ? ' aria-current="true"' : '') . '>'
            . self::face($l, $tiles)
            . '<span class="cx-txt"><span class="cx-name"><span class="cx-label cmail-who">' . ($sent ? '<span class="cmail-to">To </span>' : '') . Html::esc($who) . '</span>'
            . ($unread ? '<span class="visually-hidden">, unread</span>' : '') . '</span>'
            . '<span class="cx-last cmail-line">' . Html::esc($line === '' ? '(no words)' : $line) . '</span>'
            . ($chips === '' ? '' : '<span class="cmail-chips">' . $chips . '</span>') . '</span>'
            . '<span class="cx-meta">' . CommunityPages::time((int) intdiv((int) ($sent ? $l['sent'] : $l['at']), 1000), $now)
            . ($unread ? '<span class="cmail-dot" aria-hidden="true"></span>' : '') . '</span></a></li>';
    }

    /**
     * One letter open: its title, who from and when, the words it answers, its words, what it holds
     * (with Receive while something waits), and Delete and Close.
     *
     * @param array<string, mixed> $l
     * @param array<string, mixed> $viewer
     * @param array<int, array<string, mixed>> $tiles
     */
    public static function letterHtml(array $l, array $viewer, int $now, MailItems $items, string $said, string $error, array $tiles = []): string
    {
        $id = (string) $l['id'];
        $sent = $l['box'] === 'sent';
        $returned = $l['box'] === 'returned';
        $holds = $l['item'] !== null || (int) $l['currants'] > 0;
        $waiting = $holds && !$sent && empty($l['collected']);
        $at = (int) intdiv((int) ($sent ? $l['sent'] : $l['at']), 1000);
        $nonce = '<input type="hidden" name="_wpnonce" value="' . Html::attr((string) $viewer['nonce']) . '" />';
        $bar = '<div class="cmail-bar">'
            . '<a class="cx-back cmail-back" href="' . self::BASE . ($sent ? '?box=sent' : '') . '" data-mail-back>' . self::ICON_BACK . '<span>Mailbox</span></a>'
            . '<a class="cx-chip cmail-close" href="' . self::BASE . ($sent ? '?box=sent' : '') . '" data-mail-close>Close</a></div>';
        $head = '<header class="cmail-head">' . self::face($l, $tiles)
            . '<div class="cmail-head-txt"><p class="cmail-from">' . ($sent ? 'To ' : 'From ') . '<b>' . Html::esc(self::party($l)) . '</b></p>'
            . '<h3 class="cmail-title" id="cmail-title">' . Html::esc(self::title($l)) . '</h3>'
            . '<p class="cmail-when">' . ($sent ? 'Sent ' : 'Received ') . CommunityPages::time($at, $now) . '</p></div></header>';
        $quote = is_array($l['reply'] ?? null) && (string) ($l['reply']['text'] ?? '') !== ''
            ? '<blockquote class="cmail-quote"><cite>' . Html::esc((string) ($l['reply']['from']['name'] ?? '')) . ' wrote</cite>' . self::words((string) $l['reply']['text']) . '</blockquote>'
            : '';
        $words = $returned
            ? '<p class="cmail-returned">' . Html::esc((string) ($l['returned'] ?? '')) . '</p>' . ((string) $l['text'] !== '' ? '<blockquote class="cmail-quote">' . self::words((string) $l['text']) . '</blockquote>' : '')
            : ((string) $l['text'] !== '' ? self::words((string) $l['text']) : '');
        $enclosed = '';
        if ($holds) {
            $parts = '';
            if ($l['item'] !== null) {
                $c = (string) $l['item']['c'];
                $n = (int) $l['item']['n'];
                $parts .= '<li class="cmail-thing">' . $items->icon($c, 48, 'cmail-thing-icon') . '<span class="cmail-thing-txt"><b>' . Html::esc($items->label($c, $n)) . '</b>'
                    . ($items->page($c) !== null ? '<a class="cmail-thing-link" href="' . Html::attr((string) $items->page($c)) . '">About ' . Html::esc($items->name($c, 1)) . '</a>' : '') . '</span></li>';
            }
            if ((int) $l['currants'] > 0) {
                $parts .= '<li class="cmail-thing"><span class="cmail-coin" aria-hidden="true">' . self::CURRANT_SIGN . '</span><span class="cmail-thing-txt"><b>' . Html::esc(self::currants((int) $l['currants'])) . '</b></span></li>';
            }
            $state = $sent ? self::COPY['sentWith'] : (empty($l['collected']) ? self::COPY['waiting'] : self::COPY['collected']);
            $enclosed = '<div class="cmail-enclosed" data-mail-enclosed="' . ($waiting ? 'waiting' : ($sent ? 'sent' : 'collected')) . '">'
                . '<p class="cmail-state">' . Html::esc($state) . '</p><ul class="cmail-things">' . $parts . '</ul>'
                . ($waiting
                    ? '<form class="cmail-receive" method="post" action="' . self::BASE . $id . '/receive/" data-mail-receive>' . $nonce
                        . '<button type="submit" class="cbutton cmail-primary">Receive</button></form>'
                        . '<p class="chint cmail-hint">' . Html::esc(self::COPY['roomHint']) . '</p>'
                    : '')
                . '</div>';
        }
        $acts = '';
        if (!$sent) {
            $acts = $waiting
                ? '<button type="button" class="cbutton cbutton-quiet cmail-delete" aria-disabled="true" title="' . Html::attr(LedgerMail::TEXT_ATTACHED) . '" data-why-off="' . Html::attr(LedgerMail::TEXT_ATTACHED) . '">Delete</button>'
                : '<form class="cmail-del" method="post" action="' . self::BASE . $id . '/delete/" data-mail-delete>' . $nonce
                    . '<button type="submit" class="cbutton cbutton-quiet cmail-delete" title="' . Html::attr(self::COPY['deleteHint']) . '">Delete</button></form>';
        }
        $replyHint = !$sent && !$returned && (int) $l['from']['id'] > 0 ? '<p class="chint cmail-hint">' . Html::esc(self::COPY['reply']) . '</p>' : '';
        return '<article class="cmail-letter" aria-labelledby="cmail-title" data-mail-letter-open="' . Html::attr($id) . '">'
            . $bar
            . '<div class="cmail-paper">'
            . $head
            . self::saidLine($said) . self::saidLine($error, true)
            . $quote
            . '<div class="cmail-body">' . $words . '</div>'
            . $enclosed
            . '<div class="cmail-acts">' . $acts . '<a class="cx-chip cmail-close cmail-close-foot" href="' . self::BASE . ($sent ? '?box=sent' : '') . '">Close</a></div>'
            . $replyHint
            . '</div></article>';
    }

    /** A chip for each thing a letter holds: the item's icon and count, the currants; "Collected" once taken. @param array<string, mixed> $l */
    private static function chips(array $l, MailItems $items): string
    {
        $out = '';
        if ($l['item'] !== null) {
            $c = (string) $l['item']['c'];
            $n = (int) $l['item']['n'];
            $out .= '<span class="cmail-chip" title="' . Html::attr($items->label($c, $n)) . '">' . $items->icon($c, 20, 'cmail-chip-icon') . '<span>' . ($n > 1 ? '×' . number_format($n) : Html::esc($items->name($c, 1))) . '</span>'
                . '<span class="visually-hidden">' . Html::esc(' ' . $items->label($c, $n)) . '</span></span>';
        }
        if ((int) $l['currants'] > 0) {
            $out .= '<span class="cmail-chip"><span>' . Html::esc(self::currants((int) $l['currants'])) . '</span></span>';
        }
        if ($out !== '' && $l['box'] !== 'sent' && !empty($l['collected'])) {
            $out .= '<span class="cmail-chip cmail-chip-done">' . Html::esc(self::COPY['collected']) . '</span>';
        }
        return $out;
    }

    /** Who a letter is from (to, in Sent), as the game names them (js/player-mail.js letterRow). @param array<string, mixed> $l */
    public static function party(array $l): string
    {
        return match ($l['box']) {
            'sent' => (string) $l['to']['name'],
            'returned' => self::POST_SENDER,
            default => (string) $l['from']['name'],
        };
    }

    /**
     * A letter's title, as the game's reader titles it (js/mailbox.js mailTitle): the subject of a letter
     * from the game, "Your letter came back" for one returned, else "Delivered message" ("Sent message"),
     * with "Re: " for a reply.
     *
     * @param array<string, mixed> $l
     */
    public static function title(array $l): string
    {
        $base = match (true) {
            $l['box'] === 'returned' => self::RETURNED_SUBJECT,
            isset($l['subject']) && (string) $l['subject'] !== '' => (string) $l['subject'],
            $l['box'] === 'sent' => 'Sent message',
            default => 'Delivered message',
        };
        return (is_array($l['reply'] ?? null) ? 'Re: ' : '') . $base;
    }

    /** A letter's avatar: the sender's (the receiver's in Sent) profile picture or initial; the game's envelope for the game and the Post. @param array<string, mixed> $l @param array<int, array<string, mixed>> $tiles */
    private static function face(array $l, array $tiles): string
    {
        $id = (int) $l[$l['box'] === 'sent' ? 'to' : 'from']['id'];
        if ($l['box'] === 'returned' || $id === 0) {
            return '<span class="cx-av cx-av-lg cmail-rail-icon" aria-hidden="true">' . self::ICON_ENVELOPE . '</span>';
        }
        return CommunityPages::avatar(self::party($l), 'cx-av-lg', $tiles[$id]['tile'] ?? null);
    }

    /** A letter's words, escaped, with its line breaks. */
    private static function words(string $text): string
    {
        return '<p>' . implode('<br />', array_map(static fn (string $line): string => Html::esc($line), explode("\n", $text))) . '</p>';
    }

    /** "1,250₡" (js/price.js priceText, #743). */
    public static function currants(int $n): string
    {
        return number_format(max(0, $n)) . self::CURRANT_SIGN;
    }

    /**
     * The line after a form came back (?said=), in the game's words: Receive's "Received 3 Cherries and
     * 25 currants." (player-mail-feature.js receive, goodsWords) with where it goes; the letter is the one
     * shown ($l), null on the list.
     *
     * @param array<string, mixed>|null $l
     */
    public static function said(Request $request, ?array $l, MailItems $items): string
    {
        $key = $request->query('said');
        if ($l === null) {
            return match ($key) {
                'deleted' => self::COPY['deleted'],
                'early' => LedgerMail::TEXT_EARLY,
                default => '',
            };
        }
        return match ($key) {
            'received' => 'Received ' . self::goodsWords($l, $items) . '. ' . self::COPY['collectedHint'],
            'done' => self::COPY['nothingLeft'],
            'early' => LedgerMail::TEXT_EARLY,
            'nothing' => LedgerMail::TEXT_NOTHING,
            default => '',
        };
    }

    /** "3 Cherries and 25 currants" (js/player-mail.js goodsWords). @param array<string, mixed> $l */
    public static function goodsWords(array $l, MailItems $items): string
    {
        $bits = [];
        if ($l['item'] !== null) {
            $bits[] = $items->label((string) $l['item']['c'], (int) $l['item']['n']);
        }
        $c = (int) $l['currants'];
        if ($c > 0) {
            $bits[] = number_format($c) . ($c === 1 ? ' currant' : ' currants');
        }
        return implode(' and ', $bits);
    }

    private static function saidLine(string $words, bool $refused = false): string
    {
        return $words === '' ? '' : '<p class="csupport-said cmail-said' . ($refused ? ' is-refused' : '') . '" role="' . ($refused ? 'alert' : 'status') . '">' . Html::esc($words) . '</p>';
    }

    /** A folder the list may show (BOXES' keys); anything else is the Inbox. */
    public static function box(mixed $asked): string
    {
        return is_string($asked) && isset(self::BOXES[$asked]) ? $asked : 'in';
    }

    /** Whether a letter is in $me's box at all (so a refusal on someone else's is the site's 404). */
    private function ownsLetter(int $me, string $id): bool
    {
        $db = $this->minn->db;
        return $db->value('SELECT 1 FROM ' . $db->table(LedgerMail::TABLE) . ' WHERE id = ? AND deliver_to = ?', [$id, $me]) !== null;
    }

    /**
     * The signed-in player behind a form, its nonce checked (CommunityPages::nonceRefusal, the boards'
     * rule), else a RestError.
     *
     * @param array<string, mixed> $form
     */
    private function writer(array $form): int
    {
        $viewer = (new Community($this->minn))->viewer();
        $refusal = (new CommunityPages($this->minn))->nonceRefusal($form, $viewer);
        if ($refusal !== null) {
            throw new RestError($refusal, CommunityText::said($refusal), $viewer['id'] <= 0 ? 401 : 403);
        }
        return (int) $viewer['id'];
    }

    private static function query(Request $request): string
    {
        return $request->query === [] ? '' : '?' . http_build_query($request->query);
    }

    /** A signed-out reader's page: what the Mailbox is, and the sign-in links. @param array<string, mixed> $viewer */
    private function signedOut(Community $community, array $viewer): Response
    {
        $main = '<section class="cx-conv cmail cmail-out" aria-labelledby="cx-conv-title">'
            . CommunityPages::head('Mailbox', 'Your mail', 'cx-conv-title', '', true, self::COPY['lead'])
            . '<div class="cx-log"><div class="cpanel csupport-signin"><p>' . Html::esc(self::COPY['signedOut']) . '</p>' . CommunityPages::signInLinks() . '</div></div></section>';
        return (new CommunityPages($this->minn))->appPage($community, $viewer, self::ACTIVE, $main, 'Mailbox – Community', self::COPY['lead']);
    }

    /** Who returned letters come from, and their title (js/mailbox.js MAIL_POST_SENDER, js/player-mail.js returnedSubject). */
    public const POST_SENDER = 'Groddle Afternoon Post';
    public const RETURNED_SUBJECT = 'Your letter came back';
    /** Glitch's currants sign (js/price.js CURRANT_SIGN). */
    public const CURRANT_SIGN = '₡';

    private const ICON_BACK = '<svg viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="m7.5 3-3 3 3 3"/></svg>';
    /** An envelope (ours, drawn for this page), for the rail and the game's own letters. */
    private const ICON_ENVELOPE = '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="2.5" y="4.5" width="15" height="11" rx="2"/><path d="m3 5.5 7 5.5 7-5.5"/></svg>';
}
