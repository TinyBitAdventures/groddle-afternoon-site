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
 * A signed Glitchmas Card's words while it goes between players (R63, 2026-12-13). In Glitch a card was
 * one item (glitch-GameServerJS items/glitchmas_card.js): its poem (which_poem, onCreate 272-285), and once
 * signed its title, contents and last_editor (Sign 157-193 makes the signer its last_editor, who alone may
 * change the title and body, onInputBoxResponse 287-306: at most 150 and 1000 characters), went wherever it
 * went, and Read showed them through the chat filter, "Signed by" the signer (readNote 340-366).
 *
 * Here a card's words ride on its copy (the game's js/glitchmas-cards.js, CopyTags `card`), and between
 * players it travels as { poem, key } alone: a signed card's words wait here under its key, kept with the
 * signer this site saw sign it (the signed-in player who published them), so no path can drop the words or
 * the signer and no player's game can sign a card for another (as a Book's words wait under its key, Books):
 *
 *   POST groddle/v1/glitchmas-cards        {"op":"gc-<16 hex>","card":{"poem","title","body"}}
 *        200 {"status":"published","card":Card}
 *   GET  groddle/v1/glitchmas-cards/{key}  200 Card | 404
 *   Card {"key","poem","title","body","signer":{"id","name"},"at"}   at: when it was signed (unix seconds)
 *
 * The words are cleaned and word-filtered as a letter's and a gift note's (LedgerGift::text: no control
 * characters or angle brackets, a line break only in the body), at most 150 and 1000 characters. A card
 * changed by its signer is published again (new words, a new key). The same op again answers as it was
 * settled. Anyone signed in reads a card by its key: the key is known only to whoever has held the card
 * (16 random hex), and a card handed on is meant to be read.
 */
final readonly class GlitchmasCards
{
    public const TABLE = 'groddle_glitchmas_cards';

    /** glitchmas_card.js onInputBoxResponse 300-301; four poems (include/glitchmas_2011.js getPoemChoices). */
    public const TITLE = 150;
    public const BODY = 1000;
    public const POEMS = 4;

    /** Cards one player may sign or change an hour (ours). */
    public const PUBLISH_LIMIT = 120;
    public const PUBLISH_WINDOW = 3600;

    public const TEXT_BUSY = 'Too many cards at once. Try again in a little while.';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, '/groddle/v1/glitchmas-cards', policy: new Policy(Access::SignedIn))]
    public function publishRoute(Request $request): Response
    {
        $body = $request->json();
        $op = $body['op'] ?? null;
        if (!is_string($op) || preg_match('/^gc-[0-9a-f]{16}$/', $op) !== 1 || !is_array($body['card'] ?? null)) {
            throw new RestError('groddle_card_invalid', 'Not a Glitchmas Card.', 400);
        }
        $me = $this->minn->reader->userId;
        $throttle = new Throttle($this->minn->db, 'groddle-afternoon.card-publish', self::PUBLISH_LIMIT, self::PUBLISH_WINDOW);
        if ($throttle->retryAfter('u' . $me) !== null) {
            throw new RestError('groddle_card_busy', self::TEXT_BUSY, 429);
        }
        $throttle->hit('u' . $me);
        $row = Ledger::atomically($this->minn->db, fn () => self::publish($this->minn->db, $op, $body['card'], $me, time()));
        return Response::json(['status' => 'published', 'card' => $this->cardOut($row)]);
    }

    #[Route(Method::Get, '/groddle/v1/glitchmas-cards/{key:[0-9a-f]{16}}', policy: new Policy(Access::SignedIn))]
    public function cardRoute(Request $request, string $key): Response
    {
        $row = $this->minn->db->row('SELECT * FROM ' . $this->minn->db->table(self::TABLE) . ' WHERE card_key = ?', [$key]);
        if ($row === null) {
            throw new RestError('groddle_card_missing', 'That card is no more.', 404);
        }
        return Response::json($this->cardOut($row));
    }

    /** A card's words as they are kept: the poem, and the title and body as a letter's. */
    public static function words(array $sent): array
    {
        return [
            'poem' => max(0, CopyTags::below($sent['poem'] ?? null, self::POEMS)),
            'title' => LedgerGift::text($sent['title'] ?? '', self::TITLE, false),
            'body' => LedgerGift::text($sent['body'] ?? '', self::BODY, true),
        ];
    }

    /**
     * Keeps a card's words under a new key with $me its signer (see the class comment), or answers the row
     * the same op kept before. Runs inside Ledger::atomically.
     */
    public static function publish(Db $db, string $op, array $sent, int $me, int $now): array
    {
        $t = $db->table(self::TABLE);
        $done = $db->row("SELECT * FROM {$t} WHERE op = ?", [$op]);
        if ($done !== null) {
            return $done;
        }
        $w = self::words($sent);
        $key = bin2hex(random_bytes(8));
        $db->execute("INSERT INTO {$t} (card_key, op, author_id, poem, title, body, signed_at) VALUES (?, ?, ?, ?, ?, ?, ?)", [
            $key, $op, $me, $w['poem'], $w['title'], $w['body'], gmdate('Y-m-d H:i:s', $now),
        ]);
        return (array) $db->row("SELECT * FROM {$t} WHERE card_key = ?", [$key]);
    }

    /** A kept card as the game reads it, with its signer's name. */
    public static function out(array $row, array $names): array
    {
        $id = (int) $row['author_id'];
        return [
            'key' => (string) $row['card_key'],
            'poem' => (int) $row['poem'],
            'title' => (string) $row['title'],
            'body' => (string) $row['body'],
            'signer' => ['id' => $id, 'name' => (string) ($names[$id] ?? 'Someone')],
            'at' => (int) strtotime((string) $row['signed_at'] . ' UTC'),
        ];
    }

    private function cardOut(array $row): array
    {
        $id = (int) $row['author_id'];
        return self::out($row, $id > 0 ? (new Characters($this->minn->db))->namesOf([$id]) : []);
    }
}
