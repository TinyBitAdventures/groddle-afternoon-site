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
 * The console's Greeters panel (console/greeters.js, Players tab; Austin 2026-11-28): every player who has
 * opted in as a greeter, been rated or been barred (Greeters), with their Great!s and Meh.s, and three
 * presses: Graduate (a trainee becomes a full greeter, as Glitch's three Great!s did, player.js 2803-2811),
 * Revoke (the badge goes and they wait Greeters::BAR_DAYS days to opt in again) and Clear bar (they may opt
 * in again now; a bar for Meh.s also wipes the Meh.s, so the next rating does not remove them again).
 * Administrators only (manage_options, as every admin/* route); each press writes one line in
 * groddle_admin_actions (kind greeter) and tells the realtime server (RealtimeCall greeter), which pages
 * or stops paging them at once.
 *
 *   GET  admin/greeters                                    {"greeters":[Row],"now":unix}
 *   POST admin/greeters {"player":7,"op":"graduate"|"revoke"|"clear"}
 *                                                          {"delivery":"live"|"offline"|"down","greeter":Row,"text"}
 *        400 groddle_admin_greeter (not an op), 404 groddle_admin_greeter_missing (not a greeter row)
 *
 *   Row: {"id","name","opted","graduated","seed","great","meh","optedAt","barredUntil","barredWhy"}  (times unix, 0 none)
 */
final readonly class AdminGreeters
{
    public const OPS = ['graduate', 'revoke', 'clear'];

    private const ADMIN = 'manage_options';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/admin/greeters', policy: new Policy(Access::Cap, self::ADMIN))]
    public function list(Request $request): Response
    {
        $db = $this->minn->db;
        $rows = $db->rows('SELECT * FROM ' . $db->table(Greeters::TABLE) . ' ORDER BY opted DESC, updated_at DESC LIMIT 500');
        $names = (new Characters($db))->namesOf(array_map(static fn (array $r): int => (int) $r['user_id'], $rows));
        return Response::json([
            'greeters' => array_map(static fn (array $r): array => self::rowOf($r, $names[(int) $r['user_id']] ?? Groups::UNNAMED_PLAYER), $rows),
            'now' => time(),
        ])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, '/groddle/v1/admin/greeters', policy: new Policy(Access::Cap, self::ADMIN))]
    public function press(Request $request): Response
    {
        $admin = $this->minn->user();
        if ($admin === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        $body = $request->json();
        $op = is_array($body) ? ($body['op'] ?? null) : null;
        $player = is_array($body) && is_int($body['player'] ?? null) ? $body['player'] : 0;
        if (!is_string($op) || !in_array($op, self::OPS, true) || $player <= 0) {
            throw new RestError('groddle_admin_greeter', 'Choose Graduate, Revoke or Clear bar for a greeter.', 400);
        }
        $db = $this->minn->db;
        if (Greeters::row($db, $player) === null) {
            throw new RestError('groddle_admin_greeter_missing', 'That player has never been a greeter.', 404);
        }
        self::apply($db, $player, $op, time());
        $delivery = Greeters::notify($this->minn, $player);
        $name = (new Characters($db))->namesOf([$player])[$player] ?? Groups::UNNAMED_PLAYER;
        AdminConsole::recordAction($db, $admin->id, $player, 'greeter', ['op' => $op, 'name' => $name], $delivery);
        $row = self::rowOf(Greeters::row($db, $player) ?? [], $name);
        return Response::json(['delivery' => $delivery, 'greeter' => $row, 'text' => self::text($op, $name, $delivery)]);
    }

    /** One press on a greeter row. */
    public static function apply(Db $db, int $id, string $op, int $now): void
    {
        $t = $db->table(Greeters::TABLE);
        $at = gmdate('Y-m-d H:i:s', $now);
        match ($op) {
            'graduate' => $db->execute("UPDATE {$t} SET graduated = 1, graduated_at = COALESCE(graduated_at, ?), updated_at = ? WHERE user_id = ?", [$at, $at, $id]),
            'revoke' => Greeters::bar($db, $id, 'admin', $now),
            'clear' => $db->execute("UPDATE {$t} SET meh = IF(barred_why = 'meh', 0, meh), barred_until = NULL, barred_why = NULL, updated_at = ? WHERE user_id = ?", [$at, $id]),
        };
    }

    /**
     * PURE: a greeter row as the panel reads it.
     *
     * @param array<string, mixed> $r
     * @return array{id: int, name: string, opted: bool, graduated: bool, seed: bool, great: int, meh: int, optedAt: int, barredUntil: int, barredWhy: string}
     */
    public static function rowOf(array $r, string $name): array
    {
        $id = (int) ($r['user_id'] ?? 0);
        $unix = static fn (mixed $at): int => is_string($at) && $at !== '' ? (int) strtotime($at . ' UTC') : 0;
        return [
            'id' => $id,
            'name' => $name,
            'opted' => (int) ($r['opted'] ?? 0) === 1,
            'graduated' => (int) ($r['graduated'] ?? 0) === 1 || Greeters::isSeed($id),
            'seed' => Greeters::isSeed($id),
            'great' => (int) ($r['great'] ?? 0),
            'meh' => (int) ($r['meh'] ?? 0),
            'optedAt' => $unix($r['opted_at'] ?? null),
            'barredUntil' => $unix($r['barred_until'] ?? null),
            'barredWhy' => (string) ($r['barred_why'] ?? ''),
        ];
    }

    /** PURE: the panel's line after a press. */
    public static function text(string $op, string $name, string $delivery): string
    {
        $done = match ($op) {
            'graduate' => "{$name} is a full greeter now.",
            'revoke' => "{$name} is no longer a greeter, and can opt in again in " . Greeters::BAR_DAYS . ' days.',
            default => "{$name} can opt in as a greeter again.",
        };
        return $done . ($delivery === 'down' ? ' The realtime server did not answer: it catches up when their game next asks.' : '');
    }
}
