<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Content\Users;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * A few words of status beside a player's name (I1346, Austin 2026-12-30), in Buddies and in who is
 * around, in the game and at /chat/. They end by themselves after the hours the player picked.
 *
 *   GET groddle/v1/status-words                              {"words": {"7": {"text": "cooking", "until": ms}}}
 *   PUT groddle/v1/account/status-words {"text", "hours"}    {"text", "until", "live"}   "" takes them away
 *
 * Signed in only. The player is the caller, never read from the request. One line of at most MAX characters
 * with no markup, through the word filter before it is kept; a player who is suspended, or silenced in chat,
 * may only take theirs away. Kept in user meta groddle_status_words; the realtime server is told at once
 * (status_words.go), so everybody online sees it.
 */
final readonly class StatusWords
{
    public const META = 'groddle_status_words';

    /** The longest status, in characters (groddle-afternoon-server status_words.go statusWordsMax). */
    public const MAX = 60;

    /** How long it may stay, in hours. */
    public const HOURS = [1, 4, 24];

    /** Changes one player may make in WINDOW seconds (each is told to everybody online). */
    public const LIMIT = 8;
    public const WINDOW = 60;

    public function __construct(private Seams $minn)
    {
    }

    /** One plain line: no markup, no control characters, single spaces, the word filter's. */
    public static function clean(string $text): string
    {
        $text = preg_replace('/[\p{C}\s]+/u', ' ', WordFilter::untag($text)) ?? '';
        return mb_substr(trim(WordFilter::text(mb_substr(trim($text), 0, self::MAX))), 0, self::MAX);
    }

    #[Route(Method::Get, '/groddle/v1/status-words', policy: new Policy(Access::SignedIn))]
    public function all(Request $request): Response
    {
        $db = $this->minn->db;
        $now = Community::ms();
        $out = [];
        foreach ($db->rows('SELECT m.user_id, m.meta_value FROM ' . $db->table('usermeta') . ' m JOIN ' . $db->table(Characters::TABLE) . ' c ON c.user_id = m.user_id WHERE m.meta_key = ?', [self::META]) as $r) {
            $w = json_decode((string) $r['meta_value'], true);
            if (is_array($w) && is_string($w['text'] ?? null) && $w['text'] !== '' && is_int($w['until'] ?? null) && $w['until'] > $now) {
                $out[(int) $r['user_id']] = ['text' => $w['text'], 'until' => $w['until']];
            }
        }
        return self::private(Response::json(['words' => (object) $out]));
    }

    #[Route(Method::Put, '/groddle/v1/account/status-words', policy: new Policy(Access::SignedIn))]
    public function put(Request $request): Response
    {
        $me = $this->minn->user()->id ?? 0;
        $db = $this->minn->db;
        $body = $request->json();
        $text = $body['text'] ?? null;
        $hours = $body['hours'] ?? self::HOURS[1];
        if (!is_string($text) || !in_array($hours, self::HOURS, true)) {
            throw new RestError('groddle_status_bad', 'Write a few words, and pick how long they stay.', 400);
        }
        if ($db->value('SELECT 1 FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$me]) === null) {
            throw new RestError('groddle_status_not_player', 'Make a character in the game first.', 403);
        }
        $text = self::clean($text);
        if ($text !== '' && (AdminConsole::banned($db, $me) !== null || in_array('chat', [...(new Groups($this->minn))->cones($me), ...Moderation::silenced($db, $me)], true))) {
            throw new RestError('groddle_status_silenced', 'You can\'t set a status while you are suspended from chat.', 403);
        }
        $throttle = new Throttle($db, 'groddle-afternoon.status-words', self::LIMIT, self::WINDOW);
        if ($throttle->retryAfter((string) $me) !== null || $throttle->hit((string) $me) > self::LIMIT) {
            throw new RestError('groddle_status_slow', 'That is a lot of changes at once. Wait a minute, then try again.', 429);
        }
        $users = new Users($db);
        $until = $text === '' ? 0 : Community::ms() + $hours * 3_600_000;
        if ($text === '') {
            $users->deleteMeta($me, self::META);
        } else {
            $users->setMeta($me, self::META, (string) json_encode(['text' => $text, 'until' => $until], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $answer = (new RealtimeCall($this->minn))->post('status_words', ['player' => $me, 'text' => $text, 'until' => $until]);
        return self::private(Response::json(['text' => $text, 'until' => $until, 'live' => ($answer['status'] ?? null) === 'ok']));
    }

    private static function private(Response $r): Response
    {
        return $r->withHeader('Cache-Control', 'private, no-store');
    }
}
