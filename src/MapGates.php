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
 * Entrances: a shared community map's way in from a street of Ur (Austin 2026-12-22: "I'd like to put
 * zoo entrance on one of the Groddle Forest streets. Folks would enter the zoo through the entrance").
 * The maker draws the entrance (a picture of theirs named entrance, or <something>_entrance, as a cover
 * is named) and says where the way out stands (the street's editor.wayOut); an administrator picks the
 * street and the spot. The game (js/map-gates.js, features/map-gate-feature.js) draws the picture there
 * with one verb, Enter, which opens the map as a visit; nothing of the map ever reaches the world, and
 * nothing a visitor does in it reaches their saved game.
 *
 * Kept as the option groddle_map_gates, a JSON list of at most MAX rows, one a map:
 *   {map, tsid, x, y, scale, flip, by, at}   x, y: the picture's bottom centre on the ground, the
 *   street's own coordinates (y 0 is its floor, up is minus).
 *
 *   GET  maps/gates                 {"gates":[{map, title, author, tsid, x, y, w, h, flip, art}]}: to
 *                                   anyone, the entrances of maps the Community maps list shows (shared,
 *                                   by a maker the gate still allows) that have an entrance picture; w, h
 *                                   the size it stands at; art its address (/maps-art/<id>/<sha256>).
 *                                   Unsharing, archiving or removing the picture takes the gate away.
 *   GET  admin/maps/gates           {"gates":[row + {title, shared, picture: bool}]}  every row kept
 *   POST admin/maps/gates           {map, tsid, x, y, scale?, flip?} puts it up or moves it; {map,
 *                                   remove: true} takes it down. {"gates": as above}
 */
final readonly class MapGates
{
    public const OPTION = 'groddle_map_gates';
    /** The most entrances in Ur at once. */
    public const MAX = 24;
    /** The widest an entrance stands, in street pixels. */
    public const MAX_W = 900;

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/maps/gates', policy: new Policy(Access::Public))]
    public function gates(Request $request): Response
    {
        if (!PlayerMaps::enabled($this->minn)) {
            return Response::json(['gates' => []])->withHeader('Cache-Control', 'public, max-age=60');
        }
        return Response::json(['gates' => self::open($this->minn)])->withHeader('Cache-Control', 'public, max-age=60');
    }

    #[Route(Method::Get, '/groddle/v1/admin/maps/gates', policy: new Policy(Access::Cap, 'manage_options'))]
    public function all(Request $request): Response
    {
        return Response::json(['gates' => self::kept($this->minn)])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, '/groddle/v1/admin/maps/gates', policy: new Policy(Access::Cap, 'manage_options'))]
    public function put(Request $request): Response
    {
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RestError('maps_disabled', 'The map maker is not turned on for this site.', 404);
        }
        $body = BuilderOps::decode($request->body);
        $map = $body instanceof \stdClass && is_string($body->map ?? null) ? $body->map : '';
        if (preg_match('/^m\d+-[0-9a-f]{4,12}$/', $map) !== 1) {
            throw new RestError('maps_gate_map', 'Say which map: its id, like m7-3fa2c1.', 400);
        }
        $rows = array_values(array_filter(self::rows($this->minn), static fn (array $r): bool => $r['map'] !== $map));
        if (($body->remove ?? null) !== true) {
            $row = self::row($body, $map, (int) ($this->minn->user()?->id ?? 0), gmdate('c'));
            if ($row === null) {
                throw new RestError('maps_gate_place', 'An entrance needs a street (tsid) and a spot on it (x, y).', 400);
            }
            $draft = (new BuilderStore($this->minn->db))->find($map);
            if ($draft === null || !MapVotes::listed($this->minn, $draft)) {
                throw new RestError('maps_gate_not_shared', 'Share the map first: only a shared map can have an entrance in Ur.', 409);
            }
            if (self::picture($map, (new MapVersions($this->minn->db))->shown($draft)['zone']) === null) {
                throw new RestError('maps_gate_no_picture', 'The map has no entrance picture yet. Upload one named entrance.', 409);
            }
            if (count($rows) >= self::MAX) {
                throw new RestError('maps_gate_full', 'Ur has as many entrances as it can hold. Take one down first.', 409);
            }
            $rows[] = $row;
        }
        $this->minn->site->setOption(self::OPTION, (string) json_encode($rows, JSON_UNESCAPED_SLASHES), 'off');
        $text = isset($row) ? "put an entrance to map {$map} on {$row['tsid']} at x {$row['x']}" : "took down the entrance to map {$map}";
        AdminConsole::recordAction($this->minn->db, (int) ($this->minn->user()?->id ?? 0), 0, 'builder', ['draft' => $map, 'text' => $text], 'stored');
        return Response::json(['gates' => self::kept($this->minn)])->withHeader('Cache-Control', 'no-store');
    }

    /** PURE: a row from a request's body (or a kept one), or null when it names no street or spot. @return array{map: string, tsid: string, x: int, y: int, scale: float, flip: bool, by: int, at: string}|null */
    public static function row(mixed $o, string $map, int $by, string $at): ?array
    {
        $tsid = $o instanceof \stdClass && is_string($o->tsid ?? null) ? $o->tsid : '';
        $x = $o->x ?? null;
        $y = $o->y ?? null;
        if (preg_match('/^[GL][A-Z0-9]{9,17}$/', $tsid) !== 1 || !(is_int($x) || is_float($x)) || !(is_int($y) || is_float($y)) || abs($x) > 20000 || abs($y) > 20000) {
            return null;
        }
        $scale = $o->scale ?? 1;
        $scale = is_int($scale) || is_float($scale) ? max(0.4, min(1.6, (float) $scale)) : 1.0;
        return ['map' => $map, 'tsid' => $tsid, 'x' => (int) round($x), 'y' => (int) round($y), 'scale' => round($scale, 2), 'flip' => ($o->flip ?? null) === true, 'by' => $by, 'at' => $at];
    }

    /** The rows kept, bad ones left out. @return list<array{map: string, tsid: string, x: int, y: int, scale: float, flip: bool, by: int, at: string}> */
    public static function rows(Seams $minn): array
    {
        $list = json_decode((string) ($minn->site->option(self::OPTION) ?? ''), false);
        $out = [];
        foreach (is_array($list) ? $list : [] as $o) {
            $row = $o instanceof \stdClass && is_string($o->map ?? null) ? self::row($o, $o->map, (int) ($o->by ?? 0), (string) ($o->at ?? '')) : null;
            if ($row !== null) {
                $out[] = $row;
            }
        }
        return array_slice($out, 0, self::MAX);
    }

    /**
     * PURE: a map's entrance picture: a piece of its maker's art named entrance (gz_u7_entrance, or
     * gz_u7_zoo_entrance) and the size it stands at, half its own so it is sharp on every screen.
     *
     * @return array{name: string, art: string, w: int, h: int}|null
     */
    public static function picture(string $id, mixed $zone): ?array
    {
        $assets = $zone instanceof \stdClass && ($zone->assets ?? null) instanceof \stdClass ? get_object_vars($zone->assets) : [];
        foreach ($assets as $name => $a) {
            if (preg_match('/^gz_u\d+_(?:[a-z0-9_]+_)?entrance$/', (string) $name) !== 1 || !$a instanceof \stdClass || ($a->origin ?? null) !== BuilderAssets::PLAYER) {
                continue;
            }
            $sha = is_string($a->sha256 ?? null) ? $a->sha256 : '';
            $w = (float) ($a->w ?? 0) / 2;
            $h = (float) ($a->h ?? 0) / 2;
            if (preg_match('/^[0-9a-f]{64}$/', $sha) === 1 && $w >= 20 && $h >= 20) {
                return ['name' => (string) $name, 'art' => "/maps-art/{$id}/{$sha}", 'w' => (int) round($w), 'h' => (int) round($h)];
            }
        }
        return null;
    }

    /** The entrances players see. @return list<array<string, mixed>> */
    public static function open(Seams $minn): array
    {
        $store = new BuilderStore($minn->db);
        $out = [];
        $owners = [];
        foreach (self::rows($minn) as $r) {
            $draft = $store->find($r['map']);
            // The way in leads to the map as players see it: its main version (MapVersions).
            $draft = $draft !== null && MapVotes::listed($minn, $draft) ? (new MapVersions($minn->db))->shown($draft) : null;
            $pic = $draft !== null ? self::picture($r['map'], $draft['zone']) : null;
            if ($pic === null) {
                continue;
            }
            $k = min($r['scale'], self::MAX_W / $pic['w']);
            $out[] = ['map' => $r['map'], 'title' => $draft['title'], 'author' => $draft['owner'], 'tsid' => $r['tsid'], 'x' => $r['x'], 'y' => $r['y'], 'w' => (int) round($pic['w'] * $k), 'h' => (int) round($pic['h'] * $k), 'flip' => $r['flip'], 'art' => $pic['art']];
            $owners[] = $draft['owner'];
        }
        $names = $owners === [] ? [] : (new Characters($minn->db))->namesOf(array_values(array_unique($owners)));
        return array_map(static fn (array $g): array => ['author' => (string) ($names[$g['author']] ?? '')] + $g, $out);
    }

    /** Every row kept, with whether players see it, for the administrators. @return list<array<string, mixed>> */
    public static function kept(Seams $minn): array
    {
        $store = new BuilderStore($minn->db);
        $out = [];
        foreach (self::rows($minn) as $r) {
            $draft = $store->find($r['map']);
            $draft = $draft === null ? null : (new MapVersions($minn->db))->shown($draft);
            $out[] = $r + ['title' => (string) ($draft['title'] ?? ''), 'shared' => $draft !== null && MapVotes::listed($minn, $draft), 'picture' => $draft !== null && self::picture($r['map'], $draft['zone']) !== null];
        }
        return $out;
    }
}
