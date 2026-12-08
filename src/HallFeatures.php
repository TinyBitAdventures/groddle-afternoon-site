<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\RestError;

/**
 * The group hall work's kill switch (stage 1, Austin 2026-12-07: "go", every hall feature on).
 * Landed for v0.91.0 and held back until then: a hall's room, its decorating, cabinet, members'
 * shop, open house and upgrades (HallSocial), the Officer role (Groups setMember), and Books, the
 * Bookcase and the charter wall (HallLibrary). On by default; defining GRODDLE_HALL_FEATURES as
 * false (wp-config) turns it all off again without a release: their routes then answer as a route
 * that does not exist, and their tables stay as they are. The realtime server keeps its own kill
 * switch (hall_features.go, GRODDLE_HALL_FEATURES=0) and tells the game (hello's "halls").
 */
final class HallFeatures
{
    public static function on(): bool
    {
        return !defined('GRODDLE_HALL_FEATURES') || constant('GRODDLE_HALL_FEATURES') !== false;
    }

    /** Refuses as a missing route while the hall work is switched off. */
    public static function guard(): void
    {
        if (!self::on()) {
            throw new RestError('rest_no_route', 'No route was found matching the URL and request method.', 404);
        }
    }
}
