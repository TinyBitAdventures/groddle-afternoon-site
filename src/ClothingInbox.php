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
 * The Clothing Sandbox's inbox (Austin 2026-12-22: "How can I have other Claude users point to
 * /clothing-sandbox/ and just prompt whatever they want and see the images loaded up in their clothing
 * sandbox?"). The open page asks for a code; a player gives the code to their own Claude, which sends its
 * outfit drawing to it (the game's clothing-sandbox/claude.md says how); the page picks the drawing up and
 * puts it on. No account and no key: the code is the only link, a random one, good for a day.
 *
 *   POST clothing/inbox                 201 {"code","expiresIn"}: a new code (CODES_PER_HOUR an address)
 *   POST clothing/inbox/{code}          the drawing as the body (image/svg+xml or plain text): 201 {"id"}
 *   GET  clothing/inbox/{code}?after=N  {"drawings":[{"id","svg"}]}: what came after N, oldest first
 *
 * A drawing is kept as text for a day and is only ever handed back inside JSON, to whoever holds the code; the
 * page reads it with a parser of its own (js/outfit-svg.js) and never as markup. Codes are kept hashed. Off
 * (404) unless the option groddle_clothing_inbox is on.
 */
final readonly class ClothingInbox
{
    public const TABLE = 'groddle_clothing_inbox';
    public const ENABLED = 'groddle_clothing_inbox';
    /** js/outfit-svg.js OUTFIT_MAX_BYTES. */
    public const MAX_BYTES = 400_000;
    public const TTL = 86400;
    public const CODES_PER_HOUR = 12;
    public const SENDS_PER_HOUR = 60;
    public const SENDS_PER_CODE = 40;
    /** The most rows kept for everyone: past it, no new codes or drawings until some expire. */
    public const MAX_ROWS = 2000;
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, '/groddle/v1/clothing/inbox', policy: new Policy(Access::Public))]
    public function open(Request $request): Response
    {
        $this->on();
        $this->limit($request, 'clothing-code', self::CODES_PER_HOUR);
        $this->room();
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= ($i > 0 && $i % 4 === 0 ? '-' : '') . self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        $db = $this->minn->db;
        $db->execute('INSERT INTO ' . $db->table(self::TABLE) . ' (code_hash, body, created_at) VALUES (?, NULL, ?)', [self::hash($code), gmdate('Y-m-d H:i:s')]);
        return Response::json(['code' => $code, 'expiresIn' => self::TTL], 201)->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, '/groddle/v1/clothing/inbox/{code:[a-z0-9-]{12,16}}', policy: new Policy(Access::Public))]
    public function send(Request $request, string $code): Response
    {
        $this->on();
        $this->limit($request, 'clothing-send', self::SENDS_PER_HOUR);
        $hash = $this->known($code);
        $why = BuilderOps::outfitRefusal($request->body, self::MAX_BYTES);
        if ($why !== null) {
            throw new RestError('clothing_refused', $why, strlen($request->body) > self::MAX_BYTES ? 413 : 422);
        }
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        if ((int) $db->value("SELECT COUNT(*) FROM {$t} WHERE code_hash = ? AND body IS NOT NULL", [$hash]) >= self::SENDS_PER_CODE) {
            throw new RestError('clothing_full', 'That sandbox has had a lot of drawings today. Ask for a new code on the page.', 429);
        }
        $this->room();
        $db->execute("INSERT INTO {$t} (code_hash, body, created_at) VALUES (?, ?, ?)", [$hash, $request->body, gmdate('Y-m-d H:i:s')]);
        return Response::json(['id' => $db->insertId(), 'received' => true], 201)->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, '/groddle/v1/clothing/inbox/{code:[a-z0-9-]{12,16}}', policy: new Policy(Access::Public))]
    public function read(Request $request, string $code): Response
    {
        $this->on();
        $hash = $this->known($code);
        $db = $this->minn->db;
        $rows = $db->rows('SELECT id, body FROM ' . $db->table(self::TABLE) . ' WHERE code_hash = ? AND id > ? AND body IS NOT NULL ORDER BY id LIMIT 5', [$hash, max(0, (int) $request->query('after'))]);
        return Response::json(['drawings' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'svg' => (string) $r['body']], $rows)])->withHeader('Cache-Control', 'no-store');
    }

    private static function hash(string $code): string
    {
        return hash('sha256', 'clothing:' . str_replace('-', '', $code));
    }

    private function on(): void
    {
        if (!in_array(strtolower(trim((string) ($this->minn->site->option(self::ENABLED) ?? ''))), ['1', 'yes', 'true', 'on'], true)) {
            throw new RestError('clothing_inbox_off', 'The clothing inbox is not turned on. Paste the drawing into the sandbox instead.', 404);
        }
    }

    /** A code's hash while it is good. */
    private function known(string $code): string
    {
        $hash = self::hash($code);
        $db = $this->minn->db;
        if ($db->value('SELECT 1 FROM ' . $db->table(self::TABLE) . ' WHERE code_hash = ? AND body IS NULL AND created_at > ? LIMIT 1', [$hash, gmdate('Y-m-d H:i:s', time() - self::TTL)]) === null) {
            throw new RestError('clothing_code_unknown', 'No open sandbox has that code. Codes last a day: open the sandbox and copy the new one.', 404);
        }
        return $hash;
    }

    private function limit(Request $request, string $name, int $limit): void
    {
        $throttle = new Throttle($this->minn->db, 'groddle-afternoon.' . $name, $limit, 3600);
        $key = Throttle::address(PlayerNet::clientIp($request));
        if (($wait = $throttle->retryAfter($key)) !== null || $throttle->hit($key) > $limit) {
            throw new RestError('clothing_rate', 'That is a lot of clothes at once. Try again in a while.', 429, ['retryAfter' => $wait ?? 3600]);
        }
    }

    /** Yesterday's rows go, and there must be room for one more. */
    private function room(): void
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $db->execute("DELETE FROM {$t} WHERE created_at < ? LIMIT 200", [gmdate('Y-m-d H:i:s', time() - self::TTL - 3600)]);
        if ((int) $db->value("SELECT COUNT(*) FROM {$t}") >= self::MAX_ROWS) {
            throw new RestError('clothing_busy', 'The clothing inbox is full just now. Paste the drawing into the sandbox instead.', 503);
        }
    }
}
