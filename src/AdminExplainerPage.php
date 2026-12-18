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
    public const ASSET_KEY = 'exp-5';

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

    private function page(Request $request, string $slug = ''): Response
    {
        $user = $this->minn->user();
        if ($user === null) {
            $back = self::isExplainerPath($request->path) ? $request->path . $request->queryStringWithout() : self::PATH;
            return Response::redirect('/minn-admin/login?redirect_to=' . rawurlencode($back), 302)->withHeader('Cache-Control', 'no-store');
        }
        if (!Capabilities::fromDb($this->minn->db)->can($user->id, 'manage_options')) {
            return Response::html(AdminConsolePage::refused(), 403)->withHeader('Cache-Control', 'no-store');
        }
        return Response::html($this->minn->frontBar($this->document($slug)))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    public static function isExplainerPath(string $path): bool
    {
        return preg_match('#^/explainer(?:/(?:[a-z0-9-]+/?)?)?$#', $path) === 1;
    }

    private function document(string $initialSlug): string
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
            . "<script type=\"module\" src=\"{$a}explainer.js?v={$v}\"></script>\n"
            . "</head>\n<body class=\"notes explainer-page\">\n"
            . SiteNav::nav(SiteNav::links($this->minn, 0), $path, $badges, ['bell' => $badges[SiteNav::COMMUNITY] ?? 0, 'console' => true]) . "\n"
            . '<main class="exp-shell" id="explainer" data-explainer data-initial-slug="' . Html::attr($initialSlug) . '">'
            . <<<'HTML'

  <aside class="exp-rail" aria-label="Decision rounds">
    <div class="exp-rail-head">
      <div class="exp-rail-title-row">
        <h1>Explainer</h1>
        <button type="button" class="exp-btn exp-btn-subtle exp-rail-close" data-exp-rail-close aria-label="Close rounds list">Done</button>
      </div>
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
