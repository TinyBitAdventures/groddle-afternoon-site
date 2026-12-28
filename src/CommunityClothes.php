<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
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
 * Community clothes (Austin 2026-12-22: "Currently testers can submit custom maps to be voted on. That allows
 * everyone to try them out. Can we do the same for custom clothing? Everyone can submit items to be voted
 * on."; "Maybe it should be a unified voting system with filters for maps and clothing"): outfit drawings
 * players submit from the Clothing Sandbox (the game's js/outfit-svg.js). They hang beside the community maps
 * on one page (MapsPages: /creations/, and /clothes/ for these alone), and are voted on by MapVotes' one set
 * of rules, under the vote key "c-<id>". This class holds the clothes; it has no votes of its own.
 *
 * - Testers may submit (PlayerMaps::allowedUser, the map maker's own gate; Austin 2026-12-22: "We should gate
 *   eligible user to only testers [...] What is open to everyone is the ability to view and vote"), PER_DAY a
 *   day and MAX_OPEN standing at once a login. A tester no longer let in, or suspended, has none on show. The
 *   maker ticks that they made it and give it to the public domain (CC0), as map art does, so a map maker may
 *   lend it (js/map-wardrobe.js). Its name is held to a map title's rules.
 * - A drawing shows at once (Austin 2026-12-22: "any eligible user should be able to post their creation for
 *   others to see"). With the option groddle_clothes_review set to 'first' it waits until an administrator lets
 *   it in (an administrator's own goes straight in). Either way REPORTS_HIDE reports from
 *   different logins put it back to waiting, and an administrator can hide it for good.
 * - Trying it on is what playing is to a map: wearing it in the sandbox (clothing-maker/?wear=<id>) records it.
 *
 * Routes (the session's; behind the option groddle_clothes_enabled, 404 clothes_disabled when it is off):
 *
 *   GET    clothes/{id}                {"item"}: to anyone (a waiting one to its maker and administrators)
 *   POST   clothes {name, svg, cc0: true}  201 {"item"}
 *   POST   clothes/{id}/worn           {"mine"}: the caller tried it on
 *   POST   clothes/{id}/withdraw       the maker takes it down
 *   POST   clothes/{id}/report         {"reported": true}
 *   POST   admin/clothes/{id} {state: "live"|"hidden"}  {"item"}
 *   POST, DELETE maps/c-{id}/vote      MapVotes'
 *
 *   Item: {id, name, author, svg, pieces: [kinds], state, at, votes, mine: MapVotes' Mine + words}
 */
final readonly class CommunityClothes
{
    public const TABLE = 'groddle_clothes';
    public const REPORTS = 'groddle_clothes_reports';
    public const ENABLED = 'groddle_clothes_enabled';
    public const REVIEW = 'groddle_clothes_review';
    /** The most a listing draws. */
    public const MAX_LISTED = 120;
    public const PER_DAY = 10;
    public const MAX_OPEN = 30;
    public const REPORTS_HIDE = 3;
    public const NOT_ALLOWED = 'I\'ve opened posting clothes to everyone whose reports have helped the game, as with the map maker. Send me a report from the game, and once it leads to a change, you\'re in. Anyone can make clothes here, try them on and vote.';
    public const STATES = ['waiting', 'live', 'hidden', 'withdrawn'];
    private const BASE = '/groddle/v1/clothes';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, self::BASE . '/{id:[0-9]{1,18}}', policy: new Policy(Access::Public))]
    public function show(Request $request, string $id): Response
    {
        $this->on();
        [, $viewer] = MapVotes::viewer($this->minn);
        return self::fresh(Response::json(['item' => $this->one((int) $this->row($id, $viewer)['id'], $viewer)]));
    }

    #[Route(Method::Post, self::BASE, policy: new Policy(Access::Public))]
    public function submit(Request $request): Response
    {
        $viewer = $this->player($request);
        if (!$this->shown($viewer)) {
            throw new RestError('clothes_not_allowed', self::NOT_ALLOWED, 403);
        }
        $body = BuilderOps::decode($request->body);
        $name = $body instanceof \stdClass && is_string($body->name ?? null) ? trim($body->name) : '';
        $svg = $body instanceof \stdClass && is_string($body->svg ?? null) ? $body->svg : '';
        if (!$body instanceof \stdClass || ($body->cc0 ?? null) !== true) {
            throw new RestError('clothes_cc0', 'Tick the box first: it has to be yours to give.', 400);
        }
        if (PlayerMaps::titleRefused($name) !== null) {
            throw new RestError('clothes_name', 'Pick another name: 1 to ' . PlayerMaps::TITLE_MAX . ' characters, and a kind one.', 422);
        }
        $why = BuilderOps::outfitRefusal($svg);
        if ($why !== null) {
            throw new RestError('clothes_refused', $why, 422);
        }
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        $logins = new Logins($db);
        $chars = $logins->siblings($viewer) ?: [$viewer];
        $marks = implode(',', array_fill(0, count($chars), '?'));
        if ((int) $db->value("SELECT COUNT(*) FROM {$t} WHERE user_id IN ({$marks}) AND created_at > ?", [...$chars, gmdate('Y-m-d H:i:s', time() - 86400)]) >= self::PER_DAY) {
            throw new RestError('clothes_rate', 'That is a full rail for one day. Submit more tomorrow.', 429, ['retryAfter' => 3600]);
        }
        if ((int) $db->value("SELECT COUNT(*) FROM {$t} WHERE user_id IN ({$marks}) AND state IN ('waiting', 'live')", $chars) >= self::MAX_OPEN) {
            throw new RestError('clothes_full', 'You have ' . self::MAX_OPEN . ' pieces up already. Take one down first.', 409);
        }
        $sha = hash('sha256', $svg);
        if ($db->value("SELECT 1 FROM {$t} WHERE sha256 = ? AND state <> 'withdrawn' LIMIT 1", [$sha]) !== null) {
            throw new RestError('clothes_again', 'That very drawing has been submitted already.', 409);
        }
        $live = $this->review() === 'after' || $this->admin($viewer);
        $now = gmdate('Y-m-d H:i:s');
        $db->execute("INSERT INTO {$t} (user_id, name, svg, sha256, state, created_at, decided_at, decided_by) VALUES (?, ?, ?, ?, ?, ?, ?, 0)", [$viewer, $name, $svg, $sha, $live ? 'live' : 'waiting', $now, $live ? $now : null]);
        return self::fresh(Response::json(['item' => $this->one($db->insertId(), $viewer)], 201));
    }

    #[Route(Method::Post, self::BASE . '/{id:[0-9]{1,18}}/worn', policy: new Policy(Access::Public))]
    public function worn(Request $request, string $id): Response
    {
        $viewer = $this->player($request);
        $row = $this->row($id, $viewer);
        MapVotes::recordPlay($this->minn->db, 'c-' . $row['id'], $viewer);
        return self::fresh(Response::json(['mine' => $this->one((int) $row['id'], $viewer)['mine']]));
    }

    #[Route(Method::Post, self::BASE . '/{id:[0-9]{1,18}}/{act:withdraw|report}', policy: new Policy(Access::Public))]
    public function change(Request $request, string $id, string $act): Response
    {
        $this->act((int) $id, $act, $this->player($request));
        return self::fresh(Response::json(['id' => (int) $id, 'done' => $act]));
    }

    #[Route(Method::Post, '/groddle/v1/admin/clothes/{id:[0-9]{1,18}}', policy: new Policy(Access::Cap, 'manage_options'))]
    public function decide(Request $request, string $id): Response
    {
        $this->on();
        $body = BuilderOps::decode($request->body);
        $state = $body instanceof \stdClass ? ($body->state ?? null) : null;
        if (!in_array($state, ['live', 'hidden'], true)) {
            throw new RestError('clothes_state', 'Send state "live" or "hidden".', 400);
        }
        $by = (int) ($this->minn->user()?->id ?? 0);
        $this->act((int) $id, $state === 'live' ? 'allow' : 'hide', $by);
        return self::fresh(Response::json(['item' => $this->one((int) $id, $by)]));
    }

    /**
     * What a reader does to a piece, from the routes above and the listing's forms (MapsPages): withdraw (its
     * maker), report (any player), allow or hide (an administrator).
     */
    public function act(int $id, string $act, int $viewer): void
    {
        $db = $this->minn->db;
        $t = $db->table(self::TABLE);
        if ($act === 'withdraw') {
            if ($db->execute("UPDATE {$t} SET state = 'withdrawn' WHERE id = ? AND user_id = ? AND state IN ('waiting', 'live')", [$id, $viewer]) !== 1) {
                throw self::missing();
            }
            return;
        }
        if ($act === 'report') {
            $row = $this->row((string) $id, $viewer);
            $r = $db->table(self::REPORTS);
            $now = gmdate('Y-m-d H:i:s');
            // A second report of the same piece counts again only once an administrator has looked in between.
            $db->execute("INSERT INTO {$r} (cloth_id, login_id, user_id, created_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE created_at = VALUES(created_at)", [$id, (new Logins($db))->loginOf($viewer), $viewer, $now]);
            if ((int) $db->value("SELECT COUNT(*) FROM {$r} WHERE cloth_id = ? AND created_at >= COALESCE(?, '1970-01-02')", [$id, $row['decided_at']]) >= self::REPORTS_HIDE) {
                $db->execute("UPDATE {$t} SET state = 'waiting' WHERE id = ? AND state = 'live'", [$id]);
            }
            return;
        }
        if (!in_array($act, ['allow', 'hide'], true) || !$this->admin($viewer)) {
            throw new RestError('rest_forbidden', 'Sorry, you are not allowed to do that.', 403);
        }
        $row = $db->row("SELECT id, user_id, name FROM {$t} WHERE id = ? AND state <> 'withdrawn'", [$id]);
        if ($row === null) {
            throw self::missing();
        }
        $db->execute("UPDATE {$t} SET state = ?, decided_at = ?, decided_by = ? WHERE id = ?", [$act === 'allow' ? 'live' : 'hidden', gmdate('Y-m-d H:i:s'), $viewer, $id]);
        AdminConsole::recordAction($db, $viewer, (int) $row['user_id'], 'clothes', ['text' => ($act === 'allow' ? 'let in' : 'hid') . ' the outfit ' . $row['name']], 'stored');
    }

    /**
     * Rows as Items, by id.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function items(array $rows, string $standing, int $viewer): array
    {
        if ($rows === []) {
            return [];
        }
        $db = $this->minn->db;
        $owners = [];
        foreach ($rows as $r) {
            $owners['c-' . $r['id']] = (int) $r['user_id'];
        }
        $votes = MapVotes::counts($db, array_keys($owners));
        $mine = MapVotes::mine($db, $owners, $standing, $viewer);
        $names = (new Characters($db))->namesOf(array_values(array_unique($owners)));
        $out = [];
        foreach ($rows as $r) {
            $key = 'c-' . $r['id'];
            $m = $mine[$key];
            $out[(int) $r['id']] = [
                'id' => (int) $r['id'], 'name' => (string) $r['name'], 'owner' => (int) $r['user_id'], 'author' => (string) ($names[(int) $r['user_id']] ?? ''), 'svg' => (string) $r['svg'],
                'at' => SaveShape::time((string) $r['created_at']), 'votes' => $votes[$key], 'pieces' => self::pieces((string) $r['svg']), 'state' => (string) $r['state'], 'mine' => $m + ['words' => $m['why'] === null ? null : MapVotes::words($key, $m['why'])],
            ];
        }
        return $out;
    }

    /** PURE: the kinds of clothing in a drawing, in the words a card uses. @return list<string> */
    public static function pieces(string $svg): array
    {
        preg_match_all('/data-piece="([a-z]+)"/', $svg, $m);
        $words = ['hat' => 'hat', 'glasses' => 'glasses', 'bracelet' => 'bracelet', 'shirt' => 'shirt', 'coat' => 'coat', 'dress' => 'dress', 'skirt' => 'skirt', 'pants' => 'pants', 'shoes' => 'shoes', 'gloves' => 'gloves', 'necklace' => 'neckwear'];
        return array_values(array_unique(array_filter(array_map(static fn (string $k): ?string => $words[$k] ?? null, $m[1]))));
    }

    /** Whether the clothes are open on this site. */
    public static function enabled(Seams $minn): bool
    {
        return in_array(strtolower(trim((string) ($minn->site->option(self::ENABLED) ?? ''))), ['1', 'yes', 'true', 'on'], true);
    }

    /** The maker of a drawing players may vote on ("c-<id>", MapVotes), or null. */
    public static function ownerOf(Seams $minn, string $key): ?int
    {
        if (!self::enabled($minn) || preg_match('/^c-([0-9]{1,18})$/', $key, $m) !== 1) {
            return null;
        }
        $db = $minn->db;
        $owner = $db->value('SELECT user_id FROM ' . $db->table(self::TABLE) . " WHERE id = ? AND state = 'live'", [(int) $m[1]]);
        return $owner === null || PlayerMaps::allowedUser($minn, (int) $owner) !== 'allowed' ? null : (int) $owner;
    }

    /**
     * The clothes as the listing's cards (MapsPages): the live ones newest first, and with $aside those only
     * some may see: the reader's own waiting or hidden ones, and for an administrator all that wait.
     *
     * @return array{live: list<array<string, mixed>>, mine: list<array<string, mixed>>, waiting: list<array<string, mixed>>, admin: bool}
     */
    public static function cards(Seams $minn, string $standing, int $viewer): array
    {
        $me = new self($minn);
        $db = $minn->db;
        $t = $db->table(self::TABLE);
        $cols = 'id, user_id, name, svg, state, created_at';
        $admin = $me->admin($viewer);
        $live = $db->rows("SELECT {$cols} FROM {$t} WHERE state = 'live' ORDER BY id DESC LIMIT " . self::MAX_LISTED);
        $may = [];
        foreach (array_unique(array_map(static fn (array $r): int => (int) $r['user_id'], $live)) as $maker) {
            $may[$maker] = $me->shown($maker);
        }
        $live = array_values(array_filter($live, static fn (array $r): bool => $may[(int) $r['user_id']]));
        $mine = $viewer > 0 ? $db->rows("SELECT {$cols} FROM {$t} WHERE user_id = ? AND state IN ('waiting', 'hidden') ORDER BY id DESC LIMIT " . self::MAX_OPEN, [$viewer]) : [];
        $waiting = $admin ? $db->rows("SELECT {$cols} FROM {$t} WHERE state = 'waiting' ORDER BY id LIMIT 60") : [];
        $all = [];
        foreach ([...$live, ...$mine, ...$waiting] as $r) {
            $all[(int) $r['id']] = $r;
        }
        $items = $me->items(array_values($all), $standing, $viewer);
        $pick = static fn (array $rows): array => array_map(static fn (array $r): array => $items[(int) $r['id']], $rows);
        $seen = array_flip(array_map(static fn (array $r): int => (int) $r['id'], $waiting));
        return ['live' => $pick($live), 'mine' => $pick(array_values(array_filter($mine, static fn (array $r): bool => !isset($seen[(int) $r['id']])))), 'waiting' => $pick($waiting), 'admin' => $admin];
    }

    /** @return array<string, mixed> */
    private function one(int $id, int $viewer): array
    {
        $db = $this->minn->db;
        $row = $db->row('SELECT id, user_id, name, svg, state, created_at FROM ' . $db->table(self::TABLE) . ' WHERE id = ?', [$id]);
        if ($row === null) {
            throw self::missing();
        }
        return $this->items([$row], MapVotes::standing($db, $viewer), $viewer)[$id];
    }

    /** A drawing the viewer may wear: a live one, or a waiting one for its maker and an administrator. @return array<string, mixed> */
    private function row(string $id, int $viewer): array
    {
        $db = $this->minn->db;
        $row = $db->row('SELECT id, user_id, state, decided_at FROM ' . $db->table(self::TABLE) . ' WHERE id = ?', [(int) $id]);
        if ($row === null || ($row['state'] !== 'live' && !($row['state'] === 'waiting' && ($this->admin($viewer) || (int) $row['user_id'] === $viewer))) || ($row['state'] === 'live' && (int) $row['user_id'] !== $viewer && !$this->admin($viewer) && !$this->shown((int) $row['user_id']))) {
            throw self::missing();
        }
        return $row;
    }

    private static function missing(): RestError
    {
        return new RestError('clothes_not_found', 'That one is not on the rail any more.', 404);
    }

    private static function fresh(Response $r): Response
    {
        return $r->withHeader('Cache-Control', 'no-store');
    }

    /** Whether this player may post clothes, and so whether theirs are shown: the map maker's testers. */
    private function shown(int $maker): bool
    {
        return PlayerMaps::allowedUser($this->minn, $maker) === 'allowed';
    }

    /** 'first': a drawing waits for an administrator before it shows. 'after' (as it is without the option): it shows at once. */
    public function review(): string
    {
        return trim((string) ($this->minn->site->option(self::REVIEW) ?? '')) === 'first' ? 'first' : 'after';
    }

    private function admin(int $viewer): bool
    {
        return $viewer > 0 && Capabilities::fromDb($this->minn->db)->can($viewer, 'manage_options');
    }

    private function on(): void
    {
        if (!self::enabled($this->minn)) {
            throw new RestError('clothes_disabled', 'Community clothes are not open yet.', 404);
        }
    }

    /** The signed-in player's id: a person's own session, never a map key. */
    private function player(Request $request): int
    {
        $this->on();
        if (MapKeys::tokenOf($request) !== null) {
            throw new RestError('maps_key_scope', 'A map key cannot do that. Use the Clothing maker page.', 403);
        }
        [$standing, $viewer] = MapVotes::viewer($this->minn);
        if ($standing !== 'player') {
            throw new RestError($standing === 'signed_out' ? 'rest_not_logged_in' : 'clothes_' . $standing, $standing === 'suspended' ? AdminConsole::SUSPENDED : ($standing === 'signed_out' ? 'Sign in first.' : 'Make a character first.'), $standing === 'signed_out' ? 401 : 403);
        }
        return $viewer;
    }
}
