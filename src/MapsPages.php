<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Html;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Http\RouteMiss;

/**
 * /maps/make/, the players' map maker (community maps phase A; PlayerMaps holds the maps). For a
 * player PlayerMaps lets in, it is the level builder's editor shell (AdminBuilderPage::shell) in
 * mode player: the editor reads data-builder-mode="player" and talks to groddle/v1/maps/ only.
 * ?draft=<id> is the editor's to read. Otherwise a plain page says why:
 *
 * - groddle_maps_enabled off: no page at all (a 404, like /console/builder/ with the builder off);
 * - signed out: sign in, or make a player (the game's gate, CommunityPages::signInLinks);
 * - signed in but not let in yet (phase A: not on groddle_maps_testers; or no character, or
 *   suspended): "The map maker is with a few testers for now."
 *
 * Every answer is no-store and noindex: the page differs by who is reading.
 */
final readonly class MapsPages
{
    public const PATH = '/maps/make/';
    public const TITLE = 'Map maker';
    public const COPY = [
        'signedOut' => 'Sign in to make your own maps for Groddle Afternoon.',
        'notAllowed' => 'The map maker is with a few testers for now.',
        'suspended' => 'This account is suspended.',
        'noscript' => 'The map maker needs JavaScript.',
    ];

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/maps/make', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RouteMiss();
        }
        return Response::redirect(self::PATH, 301);
    }

    #[Route(Method::Get, self::PATH, policy: new Policy(Access::Public))]
    public function page(Request $request): Response
    {
        [$status] = PlayerMaps::access($this->minn);
        $html = match ($status) {
            'disabled' => throw new RouteMiss(),
            'allowed' => AdminBuilderPage::shell($this->minn, self::PATH, 'player', self::TITLE, self::COPY['noscript'], '<p><a href="/play/">Back to the game</a></p>'),
            'signed_out' => $this->note(self::COPY['signedOut'], CommunityPages::signInLinks()),
            'suspended' => $this->note(self::COPY['suspended'], ''),
            default => $this->note(self::COPY['notAllowed'], '<p><a href="/play/">Back to the game</a></p>'),
        };
        return Response::html($this->minn->frontBar($html))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** A plain page with the site's header and one note. */
    private function note(string $words, string $more): string
    {
        return "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . "<meta name=\"robots\" content=\"noindex\" />\n"
            . '<title>' . Html::esc(self::TITLE) . " &#8211; Groddle Afternoon</title>\n"
            . Extension::head()
            . "</head>\n<body class=\"notes maps-make-page\">\n"
            . SiteNav::nav(SiteNav::links($this->minn, 0), self::PATH) . "\n"
            . '<main class="band"><div class="wrap"><h1>' . Html::esc(self::TITLE) . '</h1><p data-maps-note>' . Html::esc($words) . '</p>' . $more . "</div></main>\n"
            . "</body>\n</html>\n";
    }
}
