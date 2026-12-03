<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\RestError;

/**
 * The group hall work landed for v0.91.0 and held back (Austin 2026-12-02: more feedback on the
 * Ideas board first): a hall's room, its decorating, cabinet, members' shop and open house
 * (HallSocial), the Officer role (Groups setMember), and Books, the Bookcase and the charter wall
 * (HallLibrary). While it is off their routes answer as a route that does not exist, so the site
 * is as v0.66.0 was for players; their tables may still be made (harmless). On when
 * GRODDLE_HALL_FEATURES is defined true (wp-config for local QA, the game's test fixtures). The
 * game (js/group-hall-lot.js HALL_FEATURES) and the realtime server (hall_features.go) keep their
 * own switch, all three off.
 */
final class HallFeatures
{
    public static function on(): bool
    {
        return defined('GRODDLE_HALL_FEATURES') && constant('GRODDLE_HALL_FEATURES') === true;
    }

    /** Refuses as a missing route while the hall work is off. */
    public static function guard(): void
    {
        if (!self::on()) {
            throw new RestError('rest_no_route', 'No route was found matching the URL and request method.', 404);
        }
    }
}
