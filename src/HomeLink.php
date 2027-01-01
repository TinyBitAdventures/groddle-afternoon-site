<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Html;

/**
 * The link that opens the game at a player's home street (I1426): a profile's Visit Home Street, as Glitch's profiles
 * had, for web chat to use too (I1260). The game's side is its js/home-link.js.
 *
 * The link says who and no more (the fragment never reaches a server log), and anybody can write one, so the rule is
 * asked twice: here, for whether the button shows, and again when the game asks for the visit (Neighbours::home with
 * `via` VIA), where every refusal is the same "could not find that player" and names nobody.
 */
final class HomeLink
{
    /** The game's js/home-link.js HOME_LINK_VIA. */
    public const VIA = 'profile';
    /** The player menu's words (the game's js/neighbours-mp.js VISIT_VERB). */
    public const LABEL = 'Visit Home Street';

    public static function url(int $id): string
    {
        return '/play/online/#home=' . $id;
    }

    /**
     * Whether $me may go from $owner's profile to their home street ($me 0: nobody signed in, who signs in at the
     * game's own door, and is asked about again there): the profile is theirs to see (listed, not
     * suspended: PlayerPages::shown), neither blocks the other, and the visit itself would be let in
     * (Neighbours::visit: a home, and neither of them still on Gentle Island).
     */
    public static function may(Db $db, int $owner, int $me): bool
    {
        if ($owner <= 0 || $owner === $me || Snaps::blocked($db, $me, $owner) || PlayerPages::shown($db, $owner, $me) === null) {
            return false;
        }
        $theirs = Neighbours::storedState($db, $owner);
        if (!Neighbours::hasHome($theirs) || Neighbours::inTutorial($theirs)) {
            return false;
        }
        return $me <= 0 || !Neighbours::inTutorial(Neighbours::storedState($db, $me));
    }

    /** The button under a profile's words, or ''. */
    public static function button(Db $db, int $owner, int $me): string
    {
        return self::may($db, $owner, $me) ? '      <p class="profile-visit"><a class="profile-visit-btn" href="' . Html::attr(self::url($owner)) . '">' . self::LABEL . "</a></p>\n" : '';
    }
}
