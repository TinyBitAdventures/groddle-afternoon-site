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
    public const ASSET_KEY = 'exp-9';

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

    /** Top mode switcher shared across Decisions, Ideas, and Next Release (with live ready badge). */
    private function modesNav(string $active): string
    {
        $ready = AdminRelease::readyCount();
        $badge = $ready !== null
            ? ' <span class="exp-mode-badge" data-release-badge title="' . Html::attr("{$ready} item(s) ready for the next release") . '">' . $ready . '</span>'
            : '';
        $tab = static function (string $key, string $href, string $labelHtml) use ($active): string {
            $on = $active === $key;
            return '<a class="exp-mode' . ($on ? ' is-active' : '') . '" href="' . $href . '"'
                . ($on ? ' aria-current="page"' : '') . '>' . $labelHtml . '</a>';
        };
        return '<nav class="exp-modes" aria-label="Explainer sections">'
            . $tab('decisions', '/explainer', 'Decisions')
            . $tab('ideas', '/explainer/ideas', 'Ideas')
            . $tab('release', '/explainer/release', 'Release' . $badge)
            . '</nav>';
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
      <h2 class="exp-facet-title">My recommendation</h2>
      <ul class="exp-facet-list" data-idea-rec></ul>
      <h2 class="exp-facet-title">Glitch</h2>
      <ul class="exp-facet-list" data-idea-glitch></ul>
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
