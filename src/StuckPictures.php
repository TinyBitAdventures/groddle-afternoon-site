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
 * GET /stuck-pictures/{id}: the small picture of the street a stuck press carries (StuckPresses, taken by the
 * game before /stuck moved the player, other players and speech bubbles left out), as image/jpeg, to
 * administrators (manage_options) only. Everyone else, signed out included, gets the site's 404, as for a
 * press with no picture. Private and never stored by a cache.
 */
final readonly class StuckPictures
{
    public function __construct(private Seams $minn)
    {
    }

    /**
     * A press's picture as image/jpeg, to administrators only; anyone else (and a press with none) gets the 404.
     * A page route so an <img> shows it with the session cookie, as TicketPictures does.
     */
    #[Route(Method::Get, '/stuck-pictures/{id:\d+}', policy: new Policy(Access::Public))]
    public function picture(Request $request, string $id): Response
    {
        $user = $this->minn->user();
        if ($user === null || !Capabilities::fromDb($this->minn->db)->can($user->id, StuckPresses::ADMIN)) {
            throw new RouteMiss();
        }
        $row = $this->minn->db->row('SELECT picture FROM ' . $this->minn->db->table(StuckPresses::TABLE) . ' WHERE id = ? AND picture IS NOT NULL', [(int) $id]);
        if ($row === null) {
            throw new RouteMiss();
        }
        $bytes = (string) $row['picture'];
        return new Response(200, [
            'Content-Type' => 'image/jpeg',
            'Content-Length' => (string) strlen($bytes),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
        ], $bytes);
    }

}
