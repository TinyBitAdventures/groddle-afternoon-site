<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Http\RouteMiss;

/**
 * GET /maps-art/{draft id}/{sha256}[?size=3]: a player's own art in their map (community maps A+,
 * PlayerMaps' header), the file BuilderIntake wrote, for the editor and the play-test to draw. A page
 * route rather than REST, as BuilderArt is, so an image request with the session cookie loads it;
 * it changes nothing.
 *
 * Served only while groddle_maps_enabled is on, only for art of origin player that the map names
 * (its zone's assets{} row with that sha256, or for a map with versions any kept one's, MapVersions) or, for the map's owner, art uploaded into it and not
 * placed yet, and only to someone the play route would answer: the owner (while the gate lets them
 * make maps), or anyone, signed in or not, on a shared map whose owner the gate still allows (the
 * maps /maps/ lists, Austin 2026-11-29); administrators (manage_options) may look at any map's, for
 * moderation. Unplaced art is the owner's and the administrators' only. Art a moderator removed has no file. Every miss is the site's 404. The
 * bytes come from the database, only a WebP intake wrote, with /builder-art/'s closed headers
 * (BuilderArt::headers: image/webp, nosniff, CSP default-src 'none'; sandbox, private, no-store).
 */
final readonly class MapsArt
{
    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/maps-art/{id:[a-z0-9-]+}/{sha:[0-9a-f]{64}}', policy: new Policy(Access::Public))]
    public function art(Request $request, string $id, string $sha): Response
    {
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RouteMiss();
        }
        $viewer = $this->minn->user()?->id ?? 0;
        $draft = (new BuilderStore($this->minn->db))->find($id);
        if ($draft === null || $draft['owner'] <= 0 || $draft['state'] === 'archived') {
            throw new RouteMiss();
        }
        $admin = $viewer > 0 && Capabilities::fromDb($this->minn->db)->can($viewer, 'manage_options');
        $mine = $viewer > 0 && $draft['owner'] === $viewer && PlayerMaps::allowedUser($this->minn, $viewer) === 'allowed';
        // A shared map's art is anyone's to see (signed in or not), as its play bundle is; the rest only its owner's.
        $listed = $draft['shared'] && PlayerMaps::allowedUser($this->minn, $draft['owner']) === 'allowed';
        if (!$admin && !$mine && !$listed) {
            throw new RouteMiss();
        }
        $assets = new BuilderAssets($this->minn->db);
        // What a map with versions shows is its kept versions; what only its draft names is the maker's.
        $versions = new MapVersions($this->minn->db);
        $name = $versions->artNamed($id, $sha);
        if ($name === null && ($mine || $admin || !$versions->any($id))) {
            $name = self::named($draft['zone'], $sha);
        }
        if ($name === null && ($mine || $admin)) {
            foreach ($assets->forDraft($id) as $a) {
                if ($a['origin'] === BuilderAssets::PLAYER && ($a['asset']['sha256'] ?? null) === $sha) {
                    $name = $a['name'];
                    break;
                }
            }
        }
        $row = $name === null ? null : $assets->find($name);
        if ($row === null || $row['draft'] !== $id || $row['origin'] !== BuilderAssets::PLAYER || ($row['asset']['sha256'] ?? null) !== $sha) {
            throw new RouteMiss();
        }
        $three = $request->query('size') === '3';
        $bytes = $assets->playerFile((string) $name, $three);
        // Only a WebP intake wrote is ever served, and only as one; the 2x is the picture its hash names.
        if ($bytes === null || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP' || (!$three && hash('sha256', $bytes) !== $sha)) {
            throw new RouteMiss();
        }
        return new Response(200, BuilderArt::headers(strlen($bytes)), $bytes);
    }

    /** PURE: the gz_ name of the zone's origin player row with this sha256, or null. */
    public static function named(\stdClass $zone, string $sha): ?string
    {
        $assets = $zone->assets ?? null;
        foreach ($assets instanceof \stdClass ? get_object_vars($assets) : [] as $name => $row) {
            if (str_starts_with((string) $name, 'gz_') && $row instanceof \stdClass && ($row->origin ?? null) === BuilderAssets::PLAYER && ($row->sha256 ?? null) === $sha) {
                return (string) $name;
            }
        }
        return null;
    }
}
