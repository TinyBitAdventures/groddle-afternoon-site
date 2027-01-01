<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
use Minn\Extension\Seams;
use Minn\Html;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;

/**
 * The Explainer page (/explainer): a database-backed visual studio for
 * reviewing development decision calls, choosing options, recording direction
 * notes with instant autosave, and browsing permanent decision history.
 *
 * Strictly gated to signed-in administrators (manage_options), matching
 * AdminConsolePage: signed out redirects to Minn login and back; non-admins
 * receive the plain 403 refusal with no-store/noindex headers.
 */
final readonly class AdminExplainerPage
{
    public const PATH = '/explainer';
    private const ASSETS = '/wp-content/themes/groddle/explainer/';
    public const ASSET_KEY = 'exp-14';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/explainer', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        return $this->page($request, '');
    }

    #[Route(Method::Get, '/explainer/', policy: new Policy(Access::Public))]
    public function slash(Request $request): Response
    {
        return $this->page($request, '');
    }

    #[Route(Method::Get, '/explainer/ideas/{key:[Ii]\d+}', policy: new Policy(Access::Public))]
    public function ideaBare(Request $request, string $key): Response
    {
        return $this->page($request, 'ideas', strtoupper($key));
    }

    #[Route(Method::Get, '/explainer/ideas/{key:[Ii]\d+}/', policy: new Policy(Access::Public))]
    public function ideaSlash(Request $request, string $key): Response
    {
        return $this->page($request, 'ideas', strtoupper($key));
    }

    #[Route(Method::Get, '/explainer/{slug:[a-z0-9-]+}', policy: new Policy(Access::Public))]
    public function roundBare(Request $request, string $slug): Response
    {
        return $this->page($request, $slug);
    }

    #[Route(Method::Get, '/explainer/{slug:[a-z0-9-]+}/', policy: new Policy(Access::Public))]
    public function roundSlash(Request $request, string $slug): Response
    {
        return $this->page($request, $slug);
    }

    private function page(Request $request, string $slug = '', string $idea = ''): Response
    {
        $user = $this->minn->user();
        if ($user === null) {
            $back = self::isExplainerPath($request->path) ? $request->path . $request->queryStringWithout() : self::PATH;
            return Response::redirect('/minn-admin/login?redirect_to=' . rawurlencode($back), 302)->withHeader('Cache-Control', 'no-store');
        }
        if (!Capabilities::fromDb($this->minn->db)->can($user->id, 'manage_options')) {
            return Response::html(AdminConsolePage::refused(), 403)->withHeader('Cache-Control', 'no-store');
        }
        $doc = match ($slug) {
            'ideas' => $this->ideasDocument($idea),
            'release' => $this->releaseDocument(),
            'clothes' => $this->clothesDocument(),
            default => $this->document($slug),
        };
        return Response::html($this->minn->frontBar($doc))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    public static function isExplainerPath(string $path): bool
    {
        return preg_match('#^/explainer(?:/(?:[a-z0-9-]+/?|ideas/[Ii]\d+/?)?)?$#', $path) === 1;
    }

    /** The head shared by both sections, up to the opening of <main>. */
    private function head(string $script): string
    {
        $path = $this->minn->request->path;
        $v = self::ASSET_KEY;
        $a = self::ASSETS;
        $badges = SiteNav::badges($this->minn);
        return "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . "<meta name=\"robots\" content=\"noindex\" />\n"
            . '<title>' . Html::esc('Explainer') . " &#8211; Groddle Afternoon</title>\n"
            . Extension::head()
            . "<link rel=\"stylesheet\" href=\"" . CommunityPages::ASSETS . "community.css?v=" . CommunityPages::ASSET_KEY . "\" />\n"
            . "<link rel=\"stylesheet\" href=\"{$a}explainer.css?v={$v}\" />\n"
            . "<script type=\"module\" src=\"{$a}{$script}?v={$v}\"></script>\n"
            . "</head>\n<body class=\"notes explainer-page\">\n"
            . SiteNav::nav(SiteNav::links($this->minn, 0), $path, $badges, ['bell' => $badges[SiteNav::COMMUNITY] ?? 0, 'console' => true]) . "\n";
    }

    /**
     * The sections' pictures (Austin 2026-12-28: "changing the text to illustrated SVGs"), drawn here, with the
     * word small under each: a signpost, a bulb with a sprout in it, a shirt on a hanger, and a parcel.
     */
    private const ICONS = [
        'decisions' => '<path d="M21.6 9h4.8v31h-4.8z" fill="#9a6a3c"/><path d="M21.6 9h1.9v31h-1.9z" fill="#b98652"/><path d="M12 8.5h22.5l6 5-6 5H12a1.6 1.6 0 0 1-1.600-1.600v-6.800A1.600 1.600 0 0 1 12 8.500z" fill="#e8873a"/><path d="M12 8.500h22.500l2 1.700H10.500A1.600 1.600 0 0 1 12 8.500z" fill="#f6ab66"/><path d="M35.500 21.500H14l-6 5 6 5h21.500a1.600 1.600 0 0 0 1.600-1.600v-6.800a1.600 1.600 0 0 0-1.600-1.600z" fill="#4e9a57"/><path d="M35.500 21.500H14l-2 1.700h25a1.600 1.600 0 0 0-1.500-1.700z" fill="#7fc07f"/><path d="M15.500 13.500h14M18 26.500h14" stroke="#fff6e4" stroke-width="2" stroke-linecap="round" opacity=".85"/><path d="M12 41c1-4 3.500-5 5-2 1-5 4-6 6-1 1.500-5 5-5 6 0 1.500-3 5-2.500 6.500 3z" fill="#5fae5c"/>',
        'ideas' => '<circle cx="24" cy="20" r="18" fill="#ffd65c" opacity=".28"/><path d="M24 5.500c-7.700 0-13 5.600-13 12.700 0 5 2.700 7.900 5 10.800 1.200 1.500 1.700 3 1.900 4.500h12.200c.2-1.500.7-3 1.900-4.500 2.300-2.900 5-5.800 5-10.800 0-7.100-5.300-12.700-13-12.700z" fill="#ffd65c"/><path d="M24 5.500c-7.700 0-13 5.600-13 12.700 0 5 2.700 7.900 5 10.800 1.200 1.500 1.700 3 1.900 4.500h3c-6-8-6.500-20 3.100-28z" fill="#fff0b0"/><path d="M24 33.500V20.500" stroke="#3f8f4a" stroke-width="2.200" stroke-linecap="round"/><path d="M24 22.500c-5 .8-7.500-1.800-7.500-5.500 4.600-.4 7.500 1.500 7.500 5.500zM24 20c0-4 2.700-6.400 7.200-6.200.2 4-2.500 6.800-7.200 6.200z" fill="#4fa95a"/><path d="M17.800 34.500h12.400v3.300H17.800zM19 39h10v2.800H19z" fill="#b79a78"/><path d="M17.800 34.500h4v3.300h-4zM19 39h3.300v2.800H19z" fill="#dcc6a6"/>',
        'clothes' => '<path d="M24 12.500V10.200c0-1.200 2.700-1.600 2.700-3.900A2.700 2.700 0 0 0 21.300 6.300" fill="none" stroke="#8d7a66" stroke-width="2" stroke-linecap="round"/><path d="M24 12 11 18.200M24 12l13 6.200" stroke="#8d7a66" stroke-width="2.400" stroke-linecap="round"/><path d="M17.500 14.500 6.500 20.300l4 8.700 4-1.600V41.500h19V27.400l4 1.600 4-8.700-11-5.800c-1.300 2.700-3.600 4-6.500 4s-5.200-1.300-6.500-4z" fill="#2ba39a"/><path d="M17.500 14.500 6.500 20.300l4 8.700 4-1.600V41.500h4.500c-1.500-9-1-18-1.500-27z" fill="#62c9be"/><path d="M33.500 27.400V41.500h-4c2-5 3-9.500 4-14.100z" fill="#1d7f7a"/><path d="M25.500 24.500l1.500 3.100 3.400.4-2.500 2.400.7 3.400-3.100-1.700-3 1.700.6-3.400-2.500-2.400 3.400-.4z" fill="#ffd65c"/>',
        'release' => '<path d="M8 19h32v5.500H8z" fill="#8f6bc4"/><path d="M10 24.500h28V40a1.800 1.800 0 0 1-1.800 1.800H11.800A1.800 1.800 0 0 1 10 40z" fill="#7a56b0"/><path d="M8 19h32v2H8z" fill="#b596e0"/><path d="M10 24.500h28v2.200H10z" fill="#5f4193"/><path d="M10 26.700h4.500v15.100h-2.700A1.800 1.800 0 0 1 10 40z" fill="#9676cc"/><path d="M20.800 19h6.400v22.800h-6.400z" fill="#f2a63a"/><path d="M20.800 19h2.200v22.800h-2.200z" fill="#ffc871"/><path d="M24 18.500c-7 .5-12.500-1.500-12-6 .5-5 9-4.500 12 6zM24 18.500c7 .5 12.500-1.500 12-6-.5-5-9-4.500-12 6z" fill="#f2a63a"/><path d="M23 17.500c-4.500 0-8.500-1.500-8.200-4.400.4-2.600 5.200-2 8.200 4.400zM25 17.500c4.500 0 8.500-1.500 8.200-4.400-.4-2.600-5.200-2-8.200 4.400z" fill="#c97a1c"/><circle cx="24" cy="17.500" r="3" fill="#ffc871"/>',
    ];

    /** The sections, shared by all four: a picture over its word, and a count where something waits. */
    private function modesNav(string $active): string
    {
        $badge = static fn (?int $n, string $say, string $data): string => $n === null || $n === 0 && $data === ''
            ? '' : '<span class="exp-mode-badge"' . $data . ' title="' . Html::attr($say) . '">' . $n . '</span>';
        $ready = AdminRelease::readyCount();
        $look = AdminClothes::toLookAt($this->minn->db);
        $tab = static function (string $key, string $href, string $label, string $badgeHtml = '') use ($active): string {
            $on = $active === $key;
            return '<a class="exp-mode' . ($on ? ' is-active' : '') . '" href="' . $href . '"'
                . ($on ? ' aria-current="page"' : '') . '><svg viewBox="0 0 48 48" aria-hidden="true" focusable="false">' . self::ICONS[$key]
                . '</svg><span>' . $label . '</span>' . $badgeHtml . '</a>';
        };
        return '<nav class="exp-modes" aria-label="Explainer sections">'
            . $tab('decisions', '/explainer', 'Decisions')
            . $tab('ideas', '/explainer/ideas', 'Ideas')
            . $tab('clothes', '/explainer/clothes', 'Clothes', $badge($look, "{$look} to look at", ''))
            . $tab('release', '/explainer/release', 'Release', $badge($ready, "{$ready} item(s) ready for the next release", ' data-release-badge'))
            . '</nav>';
    }

    /**
     * /explainer/clothes: what players asked to have made for them, and the drafts to look at (AdminClothes,
     * explainer/clothes.js).
     */
    private function clothesDocument(): string
    {
        $nav = $this->modesNav('clothes');
        return $this->head('clothes.js')
            . '<main class="exp-shell exp-clothes" id="explainer" data-clothes>' . "\n"
            . <<<HTML
  <aside class="exp-rail" aria-label="Clothing requests">
    <div class="exp-rail-head">
      <div class="exp-rail-title-row">
        <h1>Explainer</h1>
        <button type="button" class="exp-btn exp-btn-subtle exp-rail-close" data-exp-rail-close aria-label="Close the queue">Done</button>
      </div>
      {$nav}
      <p class="exp-rail-sub">Clothes players asked for, and my drafts</p>
    </div>
    <div class="exp-idea-facets">
      <h2 class="exp-facet-title">Queue</h2>
      <ul class="exp-facet-list" data-clothes-stages></ul>
      <h2 class="exp-facet-title">Player</h2>
      <div class="exp-clothes-players" data-clothes-players></div>
    </div>
    <div class="exp-rail-foot">
      <a href="https://groddleafternoon.com/console/">Live console</a> · <a href="/clothing-maker/">Clothing maker</a>
    </div>
  </aside>

  <section class="exp-pane" aria-live="polite">
    <div class="exp-mobile-bar">
      <button type="button" class="exp-btn exp-btn-subtle" data-exp-rail-open>Queue</button>
      <span class="exp-save-pill" data-exp-save-mobile>Ready</span>
    </div>
    <div class="exp-content" data-clothes-content>
      <div class="exp-loading">Loading the queue...</div>
    </div>
  </section>

  <dialog class="exp-view" data-clothes-view aria-label="A closer look"></dialog>

</main>
</body>
</html>
HTML;
    }

    /**
     * /explainer/release: the next release's "What's New" as the game will show it, then the
     * running total queued in ledger.sqlite behind it (AdminRelease, explainer/release.js).
     */
    private function releaseDocument(): string
    {
        $nav = $this->modesNav('release');
        return $this->head('release.js')
            . '<main class="exp-shell exp-release" id="explainer" data-release>' . "\n"
            . <<<HTML
  <aside class="exp-rail" aria-label="Release filters">
    <div class="exp-rail-head">
      <div class="exp-rail-title-row">
        <h1>Explainer</h1>
        <button type="button" class="exp-btn exp-btn-subtle exp-rail-close" data-exp-rail-close aria-label="Close filters">Done</button>
      </div>
      {$nav}
      <p class="exp-rail-sub">Live What's New preview &amp; release readiness</p>
      <div class="exp-search-wrap">
        <input type="search" class="exp-search" placeholder="Search items, #tickets, players, agents..." aria-label="Search release items" data-rel-search />
      </div>
    </div>
    <div class="exp-idea-facets">
      <h2 class="exp-facet-title">Queue</h2>
      <ul class="exp-facet-list" data-rel-status></ul>
      <h2 class="exp-facet-title">What's New section</h2>
      <ul class="exp-facet-list" data-rel-bucket></ul>
      <h2 class="exp-facet-title">Agent</h2>
      <ul class="exp-facet-list" data-rel-owner></ul>
      <h2 class="exp-facet-title">Players to notify</h2>
      <div class="exp-rel-players-rail" data-rel-players></div>
    </div>
    <div class="exp-rail-foot">
      <a href="/console/">Console</a> · <a href="/console/reports/">Reports</a>
    </div>
  </aside>

  <section class="exp-pane" aria-live="polite">
    <div class="exp-mobile-bar">
      <button type="button" class="exp-btn exp-btn-subtle" data-exp-rail-open>Filters</button>
      <span class="exp-save-pill" data-exp-save-mobile>Live</span>
    </div>
    <div class="exp-content" data-rel-content>
      <div class="exp-loading">Loading next release preview...</div>
    </div>
  </section>

</main>
</body>
</html>
HTML;
    }

    /**
     * /explainer/ideas: the player ideas list (AdminIdeas), filters in the rail, cards in the pane, where
     * Austin notes on an idea and marks it to build, like, or decline (explainer/ideas.js). Since 2026-12-28 each
     * card also has the game today beside the idea, and what Claude recommends (AdminIdeas::DESIGNS_TABLE).
     */
    private function ideasDocument(string $initialIdea): string
    {
        $nav = $this->modesNav('ideas');
        return $this->head('ideas.js')
            . '<main class="exp-shell exp-ideas" id="explainer" data-ideas data-initial-idea="' . Html::attr($initialIdea) . '">' . "\n"
            . <<<HTML
  <aside class="exp-rail" aria-label="Idea filters">
    <div class="exp-rail-head">
      <div class="exp-rail-title-row">
        <h1>Explainer</h1>
        <button type="button" class="exp-btn exp-btn-subtle exp-rail-close" data-exp-rail-close aria-label="Close filters">Done</button>
      </div>
      {$nav}
      <p class="exp-rail-sub">Ideas from players, Glitch and us</p>
      <div class="exp-search-wrap">
        <input type="search" class="exp-search" placeholder="Search ideas, players, #tickets, I-numbers..." aria-label="Search ideas" data-idea-search />
      </div>
    </div>
    <div class="exp-idea-facets">
      <h2 class="exp-facet-title">Status</h2>
      <ul class="exp-facet-list" data-idea-status></ul>
      <h2 class="exp-facet-title">Kind</h2>
      <ul class="exp-facet-list" data-idea-glitch></ul>
      <h2 class="exp-facet-title">Mockup</h2>
      <ul class="exp-facet-list" data-idea-pic></ul>
      <h2 class="exp-facet-title">My recommendation</h2>
      <ul class="exp-facet-list" data-idea-rec></ul>
      <h2 class="exp-facet-title">Area</h2>
      <ul class="exp-facet-list" data-idea-area></ul>
    </div>
    <div class="exp-rail-foot">
      <a href="/console/">Console</a> · <a href="/console/reports/">Reports</a>
    </div>
  </aside>

  <section class="exp-pane" aria-live="polite">
    <div class="exp-mobile-bar">
      <button type="button" class="exp-btn exp-btn-subtle" data-exp-rail-open>Filters</button>
      <span class="exp-save-pill" data-exp-save-mobile>Ready</span>
    </div>
    <div class="exp-content" data-idea-content>
      <div class="exp-loading">Loading ideas...</div>
    </div>
  </section>

  <dialog class="exp-view" data-idea-view aria-label="Before and after"></dialog>

</main>
</body>
</html>
HTML;
    }

    private function document(string $initialSlug): string
    {
        $nav = $this->modesNav('decisions');
        return $this->head('explainer.js')
            . '<main class="exp-shell" id="explainer" data-explainer data-initial-slug="' . Html::attr($initialSlug) . '">' . "\n"
            . <<<HTML
  <aside class="exp-rail" aria-label="Decision rounds">
    <div class="exp-rail-head">
      <div class="exp-rail-title-row">
        <h1>Explainer</h1>
        <button type="button" class="exp-btn exp-btn-subtle exp-rail-close" data-exp-rail-close aria-label="Close rounds list">Done</button>
      </div>
      {$nav}
      <p class="exp-rail-sub">Direction calls, picks, and history</p>
      <div class="exp-search-wrap">
        <input type="search" class="exp-search" placeholder="Search rounds, #tickets, notes..." aria-label="Search rounds and calls" data-exp-search />
      </div>
      <div class="exp-filters" role="tablist" aria-label="Round status filter" data-exp-filters>
        <button type="button" role="tab" class="exp-filter is-active" aria-selected="true" data-exp-filter="all">All</button>
        <button type="button" role="tab" class="exp-filter" aria-selected="false" data-exp-filter="open">Open</button>
        <button type="button" role="tab" class="exp-filter" aria-selected="false" data-exp-filter="decided">Decided</button>
        <button type="button" role="tab" class="exp-filter" aria-selected="false" data-exp-filter="built">Built</button>
        <button type="button" role="tab" class="exp-filter" aria-selected="false" data-exp-filter="history">History</button>
      </div>
    </div>
    <ul class="exp-round-list" data-exp-round-list></ul>
    <p class="exp-rail-empty" data-exp-rail-empty hidden>No matching rounds.</p>
    <div class="exp-rail-foot">
      <a href="/console/">Console</a> · <a href="/console/reports/">Reports</a>
    </div>
  </aside>

  <section class="exp-pane" aria-live="polite">
    <div class="exp-mobile-bar">
      <button type="button" class="exp-btn exp-btn-subtle" data-exp-rail-open>Rounds</button>
      <span class="exp-save-pill" data-exp-save-mobile>Ready</span>
    </div>
    <div class="exp-content" data-exp-content>
      <div class="exp-loading">Loading decision rounds...</div>
    </div>
  </section>

</main>
</body>
</html>
HTML;
    }
}
