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
 * Greeters (Austin 2026-11-28, report #773): players who meet new players when a new player waves
 * the Greeter Twig. In Glitch a greeter was a member of the Greeters group holding the Greeter Badge
 * (GameServerJS players/player.js 2776-2778 isGreeter), picked by the staff (forum "Join the Greeter
 * Program!", level 10 at least); a new greeter was a trainee, badge muted, never paged
 * (bag_greeter_badge.js 258, player.js 2797), until three full greeters said Great! about a greet
 * they shared (player.js 2817-2834 greeter_training_callback, location.js 580-615), and then
 * graduated: "You did it! You can now unmute your Greeter Badge and fly solo." (2807).
 *
 * Ours (ruling "Austin 2026-11-28 (in chat): self-sufficient greeters, level 10+ and tutorial
 * finished"): no staff pick. Any character the ledger has credited level LEVEL or more who has
 * finished the tutorial (Neighbours::finishedTutorial on a stored multiplayer save; Austin 2026-11-28:
 * skipping it does not count, a skipper finishes it through Back to Gentle Island first; a character
 * from before the tutorial, newxp status 'off', counts as finished) opts in or out
 * from the game; the site checks it, never the client. SEEDS (Austin's characters) are graduated
 * greeters who may always opt in (as Glitch's staff were). New players rate the greeter who came
 * as well as full greeters rating a trainee, and both count toward GRADUATE Great!s, so training
 * never waits for a full greeter to be online. Trainees are called to new players too, after the
 * full greeters free at the time (Austin 2026-12-01, report #868: "New players' Great ratings count,
 * trainees get called too"; the realtime server's greeters.go), and may unmute the badge. So nobody
 * farms ratings, a rating counts (toward graduation or removal) only when the greet's new player was
 * a new character (newCharacter: under LEVEL, no greeter, made at most NEW_DAYS before the greet),
 * and once for each new player: a new player's own rating once for each greeter, a full greeter's
 * once for each trainee and new player they greeted together. A greeter loses the badge, and may not opt in again
 * for BAR_DAYS days (until an administrator clears it), when a new player they greeted blocks or
 * reports them, or once MEH_LIMIT Meh.s stand with fewer Great!s than Meh.s.
 *
 *   GET    groddle/v1/greeters/me     State
 *   POST   groddle/v1/greeters/me     opt in: 200 State with "text" the welcome | 400 groddle_greeter_<why> (level|tutorial|barred|save)
 *   DELETE groddle/v1/greeters/me     opt out: State with "text" the goodbye
 *   POST   groddle/v1/greeters/greets {"token","rating":"great"|"meh"|null}
 *          200 {"status":"recorded"|"rated"|"already","greeter":{"id","name"},"counted":bool,"graduated":bool,"removed":bool}
 *          400 groddle_greet_token, 403 groddle_greet_rater, 503 groddle_greet_off (no realtime secret)
 *
 *   State: {"opted","graduated","trainee","great","meh","eligible","why","text","level","need","barredUntil"}
 *
 * A greet token is signed by the realtime server (groddle-afternoon-server greeters.go) exactly as
 * RealtimeTicket::sign signs, with JSON {"k":"greet","n":16 hex,"kind":"newbie"|"mentor","rater",
 * "greeter","newbie","iat","exp"}: "newbie" is a new player rating the greeter who came, "mentor" a
 * full greeter rating the trainee they greeted beside. The game hands it over when the greet
 * happens (recorded: the row a block or report looks for) and again with a rating (once per token,
 * table groddle_greets keyed on n). A character never rates another of their own login.
 *
 * Whenever the site changes someone else's greeting (graduation, removal, the console), it tells
 * the realtime server (RealtimeCall greeter {"player","gr":"f"|"t"|""}), which stops or starts
 * paging them at once and tells their game to ask again. The groups watch (Groups::watch) carries
 * the same "gr" and the "greeters" channel room for an opted-in greeter.
 */
final class Greeters
{
    public const TABLE = 'groddle_greeters';
    public const GREETS = 'groddle_greets';

    /** The level to opt in (the forum's Greeter Program minimum; the ledger's credited level). */
    public const LEVEL = 10;
    /** Great!s that graduate a trainee (player.js 2826 successful_greets >= 3). */
    public const GRADUATE = 3;
    /** Meh.s that can remove a greeter, when they outnumber the Great!s. */
    public const MEH_LIMIT = 3;
    /** Days a removed greeter waits before opting in again. */
    public const BAR_DAYS = 30;
    /** Austin's characters: graduated, always eligible, never removed automatically. */
    public const SEEDS = [1, 54];
    /** A new character, whose rating counts: made at most this many days before the greet (ours, #868). */
    public const NEW_DAYS = 30;
    /** The longest a greet token lives (greeters.go signs exp = iat + 7 days). */
    public const TOKEN_LIFE = 7 * 86400;

    public const RATINGS = ['great', 'meh'];
    public const BAR_WHYS = ['blocked', 'reported', 'meh', 'admin'];

    public const TEXT_LEVEL = "Greeters are level 10 or higher. You're level %d.";
    public const TEXT_TUTORIAL = 'Finish the tutorial first. If you skipped it, the Magic Rock can send you back to Gentle Island to finish it.';
    public const TEXT_SAVE = 'Play online once first.';
    public const TEXT_BARRED = 'You can be a greeter again on %s.';
    public const TEXT_TRAINEE = "You're a greeter in training. Your Greeter Badge is in your pack: unmute it to be called when a new player needs you. Three Great! ratings graduate you.";
    public const TEXT_GREETER = "You're a greeter. Your Greeter Badge is in your pack: unmute it to be called when a new player needs you.";
    public const TEXT_OPTED_OUT = "You've stopped being a greeter. Thank you for all you did!";
    public const TEXT_TOKEN = "That greeting can't be rated any more.";
    public const TEXT_RATER = "You can't rate that greeting.";
    public const TEXT_OFF = 'Greeters are not set up on this site.';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/greeters/me', policy: new Policy(Access::SignedIn))]
    public function me(Request $request): Response
    {
        return Response::json(self::state($this->minn->db, $this->id()))->withHeader('Cache-Control', 'no-store');
    }

    /** Opts in, when eligible; again while opted in only answers the state. */
    #[Route(Method::Post, '/groddle/v1/greeters/me', policy: new Policy(Access::SignedIn))]
    public function optIn(Request $request): Response
    {
        $db = $this->minn->db;
        $me = $this->id();
        $state = self::state($db, $me);
        if (!$state['opted']) {
            if (!$state['eligible']) {
                throw new RestError('groddle_greeter_' . $state['why'], $state['text'], 400, ['why' => $state['why']]);
            }
            self::optInRow($db, $me, time());
            $state = self::state($db, $me);
        }
        return Response::json(['text' => $state['graduated'] ? self::TEXT_GREETER : self::TEXT_TRAINEE] + $state);
    }

    #[Route(Method::Delete, '/groddle/v1/greeters/me', policy: new Policy(Access::SignedIn))]
    public function optOut(Request $request): Response
    {
        $db = $this->minn->db;
        $me = $this->id();
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET opted = 0, updated_at = ? WHERE user_id = ?', [gmdate('Y-m-d H:i:s'), $me]);
        return Response::json(['text' => self::TEXT_OPTED_OUT] + self::state($db, $me));
    }

    /** Records a greet the realtime server signed and, with a rating, rates it once. */
    #[Route(Method::Post, '/groddle/v1/greeters/greets', policy: new Policy(Access::SignedIn))]
    public function greets(Request $request): Response
    {
        $db = $this->minn->db;
        $me = $this->id();
        $secret = (new RealtimeTicket($this->minn))->secret();
        if ($secret === null) {
            throw new RestError('groddle_greet_off', self::TEXT_OFF, 503);
        }
        $body = $request->json();
        $now = time();
        $claims = self::verifyToken(is_string($body['token'] ?? null) ? $body['token'] : '', $secret, $now);
        if ($claims === null) {
            throw new RestError('groddle_greet_token', self::TEXT_TOKEN, 400);
        }
        $rating = $body['rating'] ?? null;
        if ($rating !== null && !in_array($rating, self::RATINGS, true)) {
            throw new RestError('groddle_greet_rating', 'Choose Great! or Meh.', 400);
        }
        if ($claims['rater'] !== $me || (new Logins($db))->sameLogin($claims['rater'], $claims['greeter'])) {
            throw new RestError('groddle_greet_rater', self::TEXT_RATER, 403);
        }
        $out = Ledger::atomically($db, static fn (): array => self::rate($db, $claims, $rating, $now));
        if ($out['graduated'] || $out['removed']) {
            self::notify($this->minn, $claims['greeter']);
        }
        $name = (new Characters($db))->namesOf([$claims['greeter']])[$claims['greeter']] ?? Groups::UNNAMED_PLAYER;
        return Response::json(['status' => $out['status'], 'greeter' => ['id' => $claims['greeter'], 'name' => $name], 'counted' => $out['counted'], 'graduated' => $out['graduated'], 'removed' => $out['removed']]);
    }

    private function id(): int
    {
        return (int) $this->minn->reader->userId;
    }

    // —— The rules ——

    public static function isSeed(int $id): bool
    {
        return in_array($id, self::SEEDS, true);
    }

    /**
     * PURE: why a character may not opt in now ('' when they may): barred (until a time still to come),
     * save (no stored multiplayer save), tutorial (not played to its end: in it, skipped or left
     * partway; a character from before the tutorial counts as finished), level (under LEVEL). A seed
     * is only ever barred.
     */
    public static function why(bool $seed, int $level, bool $hasSave, bool $tutorialDone, int $barredUntil, int $now): string
    {
        if ($barredUntil > $now) {
            return 'barred';
        }
        if ($seed) {
            return '';
        }
        if (!$hasSave) {
            return 'save';
        }
        if (!$tutorialDone) {
            return 'tutorial';
        }
        return $level < self::LEVEL ? 'level' : '';
    }

    /** PURE: the reason in words. */
    public static function whyText(string $why, int $level, int $barredUntil): string
    {
        return match ($why) {
            'level' => sprintf(self::TEXT_LEVEL, $level),
            'tutorial' => self::TEXT_TUTORIAL,
            'save' => self::TEXT_SAVE,
            'barred' => sprintf(self::TEXT_BARRED, gmdate('F j', $barredUntil)),
            default => '',
        };
    }

    /**
     * PURE: what a rating did to the rated greeter, from their counts after it: a trainee graduates at
     * GRADUATE Great!s; a greeter who is opted in (never a seed) is removed once MEH_LIMIT Meh.s stand
     * with fewer Great!s than Meh.s (removal wins over graduating).
     *
     * @return array{graduated: bool, removed: bool}
     */
    public static function judgeRating(int $great, int $meh, bool $graduated, bool $opted, bool $seed): array
    {
        $removed = $opted && !$seed && $meh >= self::MEH_LIMIT && $great < $meh;
        return ['graduated' => !$removed && !$graduated && !$seed && $great >= self::GRADUATE, 'removed' => $removed];
    }

    /**
     * PURE: whether a greet's new player was a new character, whose rating counts (ours, #868): under
     * LEVEL (one who could not be a greeter yet), no greeter themselves, and made at most NEW_DAYS
     * before the greet ($madeAt 0: no character row).
     */
    public static function newCharacter(int $level, bool $greeter, int $madeAt, int $greetAt): bool
    {
        return $level < self::LEVEL && !$greeter && $madeAt > 0 && $greetAt - $madeAt <= self::NEW_DAYS * 86400;
    }

    /** PURE: "f" a graduated greeter, "t" a trainee, "" not opted in (the watch's and the server's word). */
    public static function grOf(?array $row, int $id): string
    {
        if ($row === null || (int) ($row['opted'] ?? 0) !== 1) {
            return '';
        }
        return (int) ($row['graduated'] ?? 0) === 1 || self::isSeed($id) ? 'f' : 't';
    }

    /**
     * The claims of a greet token the realtime server signed with the realtime secret (as
     * RealtimeTicket::sign), or null: a bad shape or signature, not k "greet", expired, or living
     * longer than TOKEN_LIFE.
     *
     * @return array{n: string, kind: string, rater: int, greeter: int, newbie: int, iat: int, exp: int}|null
     */
    public static function verifyToken(string $token, string $secret, int $now): ?array
    {
        if (strlen($token) > 2048 || preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]{43})$/', $token, $m) !== 1) {
            return null;
        }
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $m[1], $secret, true)), '+/', '-_'), '=');
        if (!hash_equals($sig, $m[2])) {
            return null;
        }
        $json = base64_decode(strtr($m[1], '-_', '+/'), true);
        $c = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($c) || ($c['k'] ?? null) !== 'greet' || !is_string($c['n'] ?? null) || preg_match('/^[0-9a-f]{16}$/', $c['n']) !== 1
            || !in_array($c['kind'] ?? null, ['newbie', 'mentor'], true)) {
            return null;
        }
        foreach (['rater', 'greeter', 'newbie', 'iat', 'exp'] as $k) {
            if (!is_int($c[$k] ?? null) || $c[$k] <= 0) {
                return null;
            }
        }
        if ($c['exp'] < $now || $c['exp'] - $c['iat'] > self::TOKEN_LIFE || $c['rater'] === $c['greeter']) {
            return null;
        }
        return ['n' => $c['n'], 'kind' => $c['kind'], 'rater' => $c['rater'], 'greeter' => $c['greeter'], 'newbie' => $c['newbie'], 'iat' => $c['iat'], 'exp' => $c['exp']];
    }

    // —— Rows ——

    /** @return array<string, mixed>|null */
    public static function row(Db $db, int $id): ?array
    {
        return $db->row('SELECT * FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ?', [$id]);
    }

    /** The character's greeting as the server reads it ("f", "t" or ""). */
    public static function gr(Db $db, int $id): string
    {
        return self::grOf(self::row($db, $id), $id);
    }

    private static function unix(mixed $at): int
    {
        return is_string($at) && $at !== '' ? (int) strtotime($at . ' UTC') : 0;
    }

    /** @return array<string, mixed> */
    public static function state(Db $db, int $id, ?int $now = null): array
    {
        $now ??= time();
        $row = self::row($db, $id);
        $seed = self::isSeed($id);
        $level = RealtimeTicket::ledgerLevel($db, $id);
        $save = Neighbours::state($db, $id);
        $barred = self::unix($row['barred_until'] ?? null);
        $opted = (int) ($row['opted'] ?? 0) === 1;
        $graduated = $seed || (int) ($row['graduated'] ?? 0) === 1;
        $why = self::why($seed, $level, $save !== null, Neighbours::finishedTutorial($save), $barred, $now);
        return [
            'opted' => $opted,
            'graduated' => $graduated,
            'trainee' => $opted && !$graduated,
            'great' => (int) ($row['great'] ?? 0),
            'meh' => (int) ($row['meh'] ?? 0),
            'eligible' => $why === '',
            'why' => $why,
            'text' => self::whyText($why, $level, $barred),
            'level' => $level,
            'need' => self::LEVEL,
            'barredUntil' => $barred > $now ? $barred : 0,
        ];
    }

    /**
     * Opts a character in. One who served a bar comes back as a trainee with fresh counts (a seed stays
     * graduated); otherwise the counts and graduation they had stand.
     */
    public static function optInRow(Db $db, int $id, int $now): void
    {
        $t = $db->table(self::TABLE);
        $at = gmdate('Y-m-d H:i:s', $now);
        $seed = self::isSeed($id) ? 1 : 0;
        $db->execute("INSERT INTO {$t} (user_id, opted, graduated, great, meh, opted_at, graduated_at, updated_at) VALUES (?, 1, ?, 0, 0, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                great = IF(barred_why IS NULL, great, 0), meh = IF(barred_why IS NULL, meh, 0),
                graduated = IF(barred_why IS NULL, graduated, 0) OR VALUES(graduated),
                opted = 1, opted_at = VALUES(opted_at), barred_until = NULL, barred_why = NULL, updated_at = VALUES(updated_at)",
            [$id, $seed, $at, $seed ? $at : null, $at]);
    }

    /** Takes the badge away and bars opting in again for BAR_DAYS days. */
    public static function bar(Db $db, int $id, string $why, int $now): void
    {
        $t = $db->table(self::TABLE);
        $at = gmdate('Y-m-d H:i:s', $now);
        $db->execute("INSERT INTO {$t} (user_id, opted, barred_until, barred_why, updated_at) VALUES (?, 0, ?, ?, ?)
            ON DUPLICATE KEY UPDATE opted = 0, barred_until = VALUES(barred_until), barred_why = VALUES(barred_why), updated_at = VALUES(updated_at)",
            [$id, gmdate('Y-m-d H:i:s', $now + self::BAR_DAYS * 86400), in_array($why, self::BAR_WHYS, true) ? $why : 'admin', $at]);
    }

    /**
     * One token: the greet row (once per n) and, with a rating, the rating (once per n) on the rated
     * greeter's counts, then graduation or removal. In a transaction (Ledger::atomically). A rating is
     * kept but not counted ("counted" false) when the greet's new player was no new character
     * (newCharacter) or the same kind of rating from the same rater about the same greeter and new
     * player was rated before (a new player rating a trainee once for each greet they call: #868).
     *
     * @param array{n: string, kind: string, rater: int, greeter: int, newbie: int, iat: int, exp: int} $c
     * @return array{status: string, counted: bool, graduated: bool, removed: bool}
     */
    public static function rate(Db $db, array $c, ?string $rating, int $now): array
    {
        $greets = $db->table(self::GREETS);
        $t = $db->table(self::TABLE);
        $at = gmdate('Y-m-d H:i:s', $now);
        $new = $db->execute("INSERT IGNORE INTO {$greets} (n, kind, greeter_id, rater_id, newbie_id, at) VALUES (?, ?, ?, ?, ?, ?)",
            [$c['n'], $c['kind'], $c['greeter'], $c['rater'], $c['newbie'], gmdate('Y-m-d H:i:s', $c['iat'])]) > 0;
        $none = ['counted' => false, 'graduated' => false, 'removed' => false];
        if ($rating === null) {
            return ['status' => $new ? 'recorded' : 'already'] + $none;
        }
        // The rated greeter's row first: ratings of one greeter take turns, so two at once can't both count as the first.
        $db->value("SELECT user_id FROM {$t} WHERE user_id = ? FOR UPDATE", [$c['greeter']]);
        if ($db->execute("UPDATE {$greets} SET rated = ?, rated_at = ? WHERE n = ? AND rated IS NULL", [$rating, $at, $c['n']]) === 0) {
            return ['status' => 'already'] + $none;
        }
        $before = $db->value("SELECT 1 FROM {$greets} WHERE kind = ? AND greeter_id = ? AND rater_id = ? AND newbie_id = ? AND rated IS NOT NULL AND n <> ? LIMIT 1 FOR UPDATE",
            [$c['kind'], $c['greeter'], $c['rater'], $c['newbie'], $c['n']]) !== null;
        $made = self::unix((new Characters($db))->madeOf([$c['newbie']])[$c['newbie']] ?? null);
        if ($before || !self::newCharacter(RealtimeTicket::ledgerLevel($db, $c['newbie']), self::gr($db, $c['newbie']) !== '', $made, $c['iat'])) {
            return ['status' => 'rated'] + $none;
        }
        $col = $rating === 'great' ? 'great' : 'meh';
        $db->execute("INSERT INTO {$t} (user_id, {$col}, updated_at) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE {$col} = {$col} + 1, updated_at = VALUES(updated_at)", [$c['greeter'], $at]);
        $row = $db->row("SELECT * FROM {$t} WHERE user_id = ? FOR UPDATE", [$c['greeter']]) ?? [];
        $j = self::judgeRating((int) $row['great'], (int) $row['meh'], (int) $row['graduated'] === 1, (int) $row['opted'] === 1, self::isSeed($c['greeter']));
        if ($j['removed']) {
            self::bar($db, $c['greeter'], 'meh', $now);
        } elseif ($j['graduated']) {
            $db->execute("UPDATE {$t} SET graduated = 1, graduated_at = ?, updated_at = ? WHERE user_id = ?", [$at, $at, $c['greeter']]);
        }
        return ['status' => 'rated', 'counted' => true] + $j;
    }

    /**
     * A block or a report by $by of $who: when $who greeted $by as a new player (a greets row, kind
     * newbie), $who loses the badge and is barred (why "blocked" or "reported"). A seed never is.
     * True when it barred them.
     */
    public static function afterComplaint(Seams $minn, int $by, int $who, string $why): bool
    {
        $db = $minn->db;
        if (self::isSeed($who) || $db->value('SELECT 1 FROM ' . $db->table(self::GREETS) . " WHERE kind = 'newbie' AND rater_id = ? AND greeter_id = ? LIMIT 1", [$by, $who]) === null) {
            return false;
        }
        self::bar($db, $who, $why, time());
        self::notify($minn, $who);
        return true;
    }

    /**
     * Tells the realtime server what someone's greeting is now (RealtimeCall greeter): live, offline,
     * or down when the server did not answer (it reads the next groups watch then).
     */
    public static function notify(Seams $minn, int $id): string
    {
        $answer = (new RealtimeCall($minn))->post('greeter', ['player' => $id, 'gr' => self::gr($minn->db, $id)]);
        return match ($answer['status'] ?? null) {
            'sent' => 'live',
            'offline' => 'offline',
            default => 'down',
        };
    }
}
