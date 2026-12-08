<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\RestError;

/**
 * The group hall work's switch: a hall's room, its decorating, cabinet, members' shop, open house and
 * upgrades (HallSocial), the Officer role (Groups setMember), and Books, the Bookcase and the charter
 * wall (HallLibrary). Held back for v0.91.0 (Austin 2026-12-02), on for stage 1 (2026-12-07) and held
 * back again (Austin 2026-12-08: the halls stay in development and do not turn on in the next
 * release). Off by default; defining GRODDLE_HALL_FEATURES as true (wp-config, groddle.localhost for
 * online testing) turns it on. Off, their routes answer as a route that does not exist, and their
 * tables stay as they are. The realtime server keeps its own switch (hall_features.go,
 * GRODDLE_HALL_FEATURES=1) and tells the game (hello's "halls").
 */
final class HallFeatures
{
    public static function on(): bool
    {
        return defined('GRODDLE_HALL_FEATURES') && constant('GRODDLE_HALL_FEATURES') === true;
    }

    /** Refuses as a missing route while the hall work is switched off. */
    public static function guard(): void
    {
        if (!self::on()) {
            throw new RestError('rest_no_route', 'No route was found matching the URL and request method.', 404);
        }
    }
}
