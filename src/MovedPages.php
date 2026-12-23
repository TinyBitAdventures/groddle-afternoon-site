<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Http\RouteMiss;

/**
 * Built pages that moved keep their old addresses: the Item catalog went from
 * /items/ into the encyclopedia at /encyclopedia/items/ (Austin 2026-11-02),
 * so /items/, /items/<id>/ and the files under it answer a 301 to the same
 * path at the new place, query kept. The Giants page went the same way, from
 * /giants/ to the encyclopedia's Giants section (Austin 2026-11-05). Archimedes Acres's group hall street
 * page moved from /encyclopedia/streets/a-group-hall/ to its TSID-suffixed slug when Doon Way's hall street
 * (G1312) gave a second street the same name (2026-12-02). The Clothing maker left /clothing-sandbox/ for
 * /clothing-maker/, beside /map-maker/ (Austin 2026-12-23). Registered before StaticPages, so it
 * answers first. On groddle.localhost every folder address reaches PHP (Caddy
 * serves files, not folder indexes); on Kinsta nginx serves a folder's
 * index.html itself, so this only answers there once the old folder is gone
 * (the game's tools/deploy/kinsta.sh drops it with the webroot link).
 */
final readonly class MovedPages
{
    /** Old first path segment => where its pages are now. */
    public const MOVED = [
        'items' => '/encyclopedia/items',
        'giants' => '/encyclopedia/giants',
        'clothing-sandbox' => '/clothing-maker',
        'encyclopedia/streets/a-group-hall' => '/encyclopedia/streets/a-group-hall-ga51318odpb2uf7',
    ];

    /** /items, /items/ and everything under it. */
    #[Route(Method::Get, '/items{rest:(?:/[A-Za-z0-9_.@-]*)*}', policy: new Policy(Access::Public))]
    public function items(Request $request, string $rest = ''): Response
    {
        return Response::redirect(self::target('items', $rest, $request->query), 301);
    }

    /** /giants, /giants/ and everything under it (a Giant's page: /giants/ti/). */
    #[Route(Method::Get, '/giants{rest:(?:/[A-Za-z0-9_.@-]*)*}', policy: new Policy(Access::Public))]
    public function giants(Request $request, string $rest = ''): Response
    {
        return Response::redirect(self::target('giants', $rest, $request->query), 301);
    }

    /** /clothing-sandbox, /clothing-sandbox/ and everything under it: the Clothing maker's first address (2026-12-23). */
    #[Route(Method::Get, '/clothing-sandbox{rest:(?:/[A-Za-z0-9_.@-]*)*}', policy: new Policy(Access::Public))]
    public function clothingMaker(Request $request, string $rest = ''): Response
    {
        return Response::redirect(self::target('clothing-sandbox', $rest, $request->query), 301);
    }

    /** /encyclopedia/streets/a-group-hall and its slash: Archimedes Acres's hall street, now under its TSID slug. */
    #[Route(Method::Get, '/encyclopedia/streets/a-group-hall{rest:/?}', policy: new Policy(Access::Public))]
    public function groupHall(Request $request, string $rest = ''): Response
    {
        return Response::redirect(self::target('encyclopedia/streets/a-group-hall', '', $request->query), 301);
    }

    /**
     * The new address of a moved path: the new folder, the rest of the path as
     * it was (a bare /items gets its slash), then the query.
     *
     * @param array<string, mixed> $query
     */
    public static function target(string $from, string $rest, array $query = []): string
    {
        $to = self::MOVED[$from] ?? null;
        // While the hall work is held back (HallFeatures off) Doon Way's street has no page, so
        // Archimedes Acres's is at the old address again (the game's encyclopedia writes it there).
        if ($from === 'encyclopedia/streets/a-group-hall' && !HallFeatures::on()) {
            throw new RouteMiss();
        }
        if ($to === null || str_contains($rest, '..') || str_contains($rest, '//')) {
            throw new RouteMiss();
        }
        return $to . ($rest === '' ? '/' : $rest) . ($query === [] ? '' : '?' . http_build_query($query));
    }
}
