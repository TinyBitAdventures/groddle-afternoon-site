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
 * /console/, the administrators' console. Each tab has its own address since 2026-11-25 (TABS below:
 * /console/boards/, /console/reports/<id>/, /console/chat/<player>/, /console/reports/?q=<words>, Builder at
 * /console/drafts/); the #names in this comment are the old links, which still open their tab and become its address.
 * Ten tabs, eleven with the level builder on: Players (who is online,
 * the Rook attacks under way with End attack, a message to everyone online, finding a player, and acting on one: message,
 * teleport, give, refill, boot, ban; the bans and the activity log) and Reports (players' bug
 * reports as threads with the picture of the game a report may carry: read,
 * reply or add a note without an email, mark working on it, close, reopen; AdminTickets), searched by
 * words, player or number, and a menu on each report and on the open one. #reports
 * opens the Reports tab, #reports?q=<words> a search, #report=<id> one report. Chat log: what players said on streets, in
 * channels and in parties, from the realtime server's log (AdminConsole::chatlog), searched by
 * player, words, kind and days; a player's menu has Chat history, which opens it filtered to them.
 * #chat opens it, #chat=<id> filtered to one player. Credits: the points each report earned for
 * the Contribute page's testers board (AdminReportCredits; a report's own Credit box sets its
 * score), the board as it stands, and the closed and answered reports not scored yet; #credits opens it. Boards
 * (2026-11-04, AdminBoards): the notes players pinned on the shared Notice Boards, reported first,
 * with Remove; #boards opens it. Community (2026-11-04, AdminCommunity): posts on the Community
 * boards, reported first, with Remove and Restore, Pin and Lock on the thread, Stop posting on the
 * writer, and who is stopped; #community opens it. Moderation (2026-11-09, console/moderation.js over
 * Moderation, ModReports and ModTokens): the game's flags (counts, never an IM's words) with the
 * actions on them, the moderators' log (Grok Bot's lines marked, Undo), who is silenced or IM-paused (Lift), and
 * Grok Bot's token; #moderation opens it. Server (2026-11-11, console/server.js over AdminConsole::health):
 * the realtime server's health over time beside the players online at each moment (CPU, load per core, memory,
 * network, frames, the slowest frame), a load against players scatter with its trend, and the machine now;
 * #server opens it. Analytics (2026-11-11, console/analytics.js over AdminConsole::analytics and Analytics): players
 * over time, active players a day with the week's and month's, new and returning, peak online, play time, pageviews
 * with the sections read most, and the world's tallies (Piggies nibbled, Rocks mined …) with their best days, all
 * counts on UTC days; #analytics opens it. Ledger (2026-11-13, G335 E0, console/ledger.js over LedgerWatch): per character
 * per UTC day what the ledger credited by kind, the budget's refill, clamps and the value sent to other characters,
 * flagged past the honest maxima, read only; #ledger opens it. Contribute (2026-12-03, console/contribute.js over
 * AdminContribute): the Contribute page's money ledger, kept in the database (ContributeLedger): the one-time import
 * from data.json, then gifts (add, edit, delete) and recurring costs (add, a new price from a day, end); its address
 * is /console/contribute/. Builder (only when AdminBuilder::enabled, the
 * option groddle_builder_enabled): the level builder's drafts, a new draft, and links into the
 * builder page (AdminBuilderPage, /console/builder/); #builder opens it. The page is served only to a signed-in
 * administrator (manage_options): signed out it sends you to the Minn
 * sign-in and back; signed in without the capability it answers a plain 403.
 * The page itself carries no data: console/console.js reads everything from
 * groddle/v1/admin/* (AdminConsole, manage_options again) with the session's
 * REST nonce, so a copy of the HTML shows nothing.
 *
 * Judged here rather than by a route Policy: the front's gate answers a
 * refused policy as JSON, and a page wants a redirect and a page.
 *
 * The look (Austin 2026-11-09: "skinned the same way the /community/ page is
 * with its expanded header and re-colored chrome"): the chat app's (/chat/,
 * CommunityPages). The header is SiteNav::nav with the app layout, full width,
 * with the bell and the Console link marked as the page being read; the
 * palette, the header and the bell's panel are community/community.css's, so
 * the two pages stay one look. Under it, a full-window app: the tabs are the
 * rows of a left rail (the chat's CHANNELS), the chosen tab's panels scroll in
 * the pane beside it under a band with the realtime server's state.
 * console/console.css holds the console's own surfaces. Ids, data hooks, tabs
 * and #hash routes are as before, so a new tab is a button in the tablist and
 * a panel in the pane.
 *
 * Reports on a phone (Austin 2026-12-05: "Reading the reports on my phone is cumbersome"): where the list and
 * the open report stack (900 px and under), they are two views, data-console-view on the tab's panel: a row
 * opens its report at the top, at its own address, and Back (the report's bar, or the browser's) shows the list
 * again where it was. The bar (data-console-thread-bar) stays at the top of the report at every width:
 * Previous and Next in the list as filtered, its place in it, its status and its menu.
 *
 * GET /console/me answers {"admin": true|false} for the reader, never cached:
 * site/theme.js (the game's) asks it, only in a browser that has been an
 * administrator's, before it puts the Console link in the header of a built
 * or cached page, so no page's HTML carries the link for anyone.
 */
final readonly class AdminConsolePage
{
    public const PATH = '/console/';

    /** console/ in the theme folder (the theme is the site repo). */
    private const ASSETS = '/wp-content/themes/groddle/console/';

    /** Bumped when console.js or console.css changes. */
    public const ASSET_KEY = 'skin-35';

    /** Bumped when console/server.js or console/server.css changes (console/charts.js has its own content key: Extension::importMap). */
    public const SERVER_ASSET_KEY = 'server-6';

    /** Bumped when console/analytics.js or console/analytics.css changes. */
    public const ANALYTICS_ASSET_KEY = 'analytics-4';

    /** Bumped when console/ledger.js or console/ledger.css changes. */
    public const LEDGER_ASSET_KEY = 'ledger-3';

    /** Bumped when console/contribute.js or console/contribute.css changes (the Contribute tab, AdminContribute). */
    public const CONTRIBUTE_ASSET_KEY = 'contribute-3';

    /** Bumped when console/stripe.js or console/stripe.css changes (the Contribute tab's Stripe panel, AdminStripe). */
    public const STRIPE_ASSET_KEY = 'stripe-6';

    /** Bumped when console/sky.js changes (the Players tab's Night sky panel, AdminSky). */
    public const SKY_ASSET_KEY = 'sky-3';
    /** Bumped when console/fireworks.js changes (the Players tab's Fireworks card, AdminFireworks). */
    public const FIREWORKS_ASSET_KEY = 'fireworks-1';
    /** Bumped when console/glitchmas-tree.js changes (the Players tab's Glitchmas Tree card, AdminGlitchmasTree, G1375). */
    public const XMAS_ASSET_KEY = 'xmas-1';
    /** Bumped when console/apt-towers.js changes (the Players tab's Apartment towers card, AdminAptTowers, lane apttower). */
    public const APT_TOWERS_ASSET_KEY = 'apt-towers-1';
    /** Bumped when console/upkeep.js changes (the Players tab's Daily cleanups card, AdminUpkeep, lane upkeep). */
    public const UPKEEP_ASSET_KEY = 'upkeep-2';

    /** Bumped when console/maps.js changes (the Proposed for Ur card, #1551, MapVotes admin/maps/proposals). */
    public const MAPS_ASSET_KEY = 'maps-2';

    /** Bumped when console/made-for-you.js changes (the Players tab's Made for you card, MadeForYou, I838). */
    public const MADE_ASSET_KEY = 'made-1';

    /** Bumped when console/greeters.js changes (the Players tab's Greeters panel, AdminGreeters). */
    public const GREETERS_ASSET_KEY = 'greeters-2';

    /** Bumped when console/stuck.js or console/stuck.css changes (the Stuck tab, StuckPresses, I390). */
    public const STUCK_ASSET_KEY = 'stuck-1';

    /** Bumped when console/races.js or console/races.css changes (the Races tab, AdminRaces). */
    public const RACES_ASSET_KEY = 'races-1';

    /** Bumped when console/giants.js or console/giants.css changes (the Speak as a Giant tab, AdminGiantSays). */
    public const GIANTS_ASSET_KEY = 'giants-1';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/console', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        return Response::redirect(self::PATH, 301);
    }

    /**
     * Whether the reader may open the console, for the header's Console link
     * (site/theme.js). Private and never stored by a cache: a visitor's answer
     * and an administrator's must never trade places.
     */
    #[Route(Method::Get, self::PATH . 'me', policy: new Policy(Access::Public))]
    public function me(Request $request): Response
    {
        return Response::json(['admin' => $this->isAdmin()])
            ->withHeader('Cache-Control', 'no-store, private, max-age=0')
            ->withHeader('Vary', 'Cookie')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** A signed-in reader with manage_options. */
    private function isAdmin(): bool
    {
        $user = $this->minn->user();
        return $user !== null && Capabilities::fromDb($this->minn->db)->can($user->id, 'manage_options');
    }

    /**
     * Each tab's own address (Austin 2026-11-25: "/console/#boards is changed to /console/boards"): /console/<tab>/,
     * with /console/reports/<id>/ for one report and /console/chat/<player>/ for one player's chat; a search is
     * /console/reports/?q=<words>. The Players tab is /console/ itself, and the Builder tab is /console/drafts/
     * (AdminBuilderPage owns /console/builder/). All of them serve the one page; console/console.js reads the
     * address (consoleRoute) and writes it as tabs change (consolePath), and turns the old #hash links into these.
     */
    public const TABS = 'reports|stuck|chat|credits|boards|community|moderation|server|analytics|races|giants|ledger|contribute|drafts';

    #[Route(Method::Get, self::PATH . '{tab:' . self::TABS . '}', policy: new Policy(Access::Public))]
    public function bareTab(Request $request): Response
    {
        return Response::redirect(rtrim($request->path, '/') . '/' . $request->queryStringWithout(), 301);
    }

    #[Route(Method::Get, self::PATH . '{tab:' . self::TABS . '}/', policy: new Policy(Access::Public))]
    public function tab(Request $request): Response
    {
        return $this->page($request);
    }

    #[Route(Method::Get, self::PATH . '{tab:reports|chat}/{id:\d+}/', policy: new Policy(Access::Public))]
    public function item(Request $request): Response
    {
        return $this->page($request);
    }

    #[Route(Method::Get, self::PATH, policy: new Policy(Access::Public))]
    public function page(Request $request): Response
    {
        $user = $this->minn->user();
        if ($user === null) {
            // Back to the address asked for after signing in (a deep link survives the sign-in).
            $back = self::isConsolePath($request->path) ? $request->path . $request->queryStringWithout() : self::PATH;
            return Response::redirect('/minn-admin/login?redirect_to=' . rawurlencode($back), 302)->withHeader('Cache-Control', 'no-store');
        }
        if (!Capabilities::fromDb($this->minn->db)->can($user->id, 'manage_options')) {
            return Response::html(self::refused(), 403)->withHeader('Cache-Control', 'no-store');
        }
        return Response::html($this->minn->frontBar($this->document()))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** Whether a path is one of the console page's own: /console/, a tab's, or a report's or a player's chat. */
    public static function isConsolePath(string $path): bool
    {
        return preg_match('#^/console/(?:(?:' . self::TABS . ')/|(?:reports|chat)/\d+/)?$#', $path) === 1;
    }

    /** The plain refusal: no header menu, nothing about the console. */
    public static function refused(): string
    {
        return "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . "<meta name=\"robots\" content=\"noindex\" />\n<title>Not allowed &#8211; Groddle Afternoon</title>\n" . Extension::head() . "</head>\n"
            . "<body class=\"notes\">\n<main class=\"band\"><div class=\"wrap\"><h1>Not allowed</h1><p>This page is for the site's administrators.</p><p><a href=\"/\">Back to Groddle Afternoon</a></p></div></main>\n</body>\n</html>\n";
    }

    private function document(): string
    {
        $path = $this->minn->request->path;
        $builder = AdminBuilder::enabled($this->minn);
        $v = self::ASSET_KEY;
        $a = self::ASSETS;
        $badges = SiteNav::badges($this->minn);
        return "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . "<meta name=\"robots\" content=\"noindex\" />\n"
            . '<title>' . Html::esc('Console') . " &#8211; Groddle Afternoon</title>\n"
            . Extension::head()
            // G966: console/charts.js (server.js, analytics.js and ledger.js import it bare) by its content key.
            . Extension::importMap()
            // The chat app's look (Austin 2026-11-09): its palette, header and surfaces come from community.css.
            . "<link rel=\"stylesheet\" href=\"" . CommunityPages::ASSETS . "community.css?v=" . CommunityPages::ASSET_KEY . "\" />\n"
            . "<link rel=\"stylesheet\" href=\"{$a}console.css?v={$v}\" />\n"
            . "<script type=\"module\" src=\"{$a}console.js?v={$v}\"></script>\n"
            . "<script type=\"module\" src=\"{$a}moderation.js?v={$v}\"></script>\n"
            // The Players tab's Night sky panel (console/sky.js, AdminSky): meteor showers and lone shooting stars.
            . "<script type=\"module\" src=\"{$a}sky.js?v=" . self::SKY_ASSET_KEY . "\"></script>\n"
            // The Players tab's Fireworks card (console/fireworks.js, AdminFireworks): on-demand fireworks and sparkles.
            . "<script type=\"module\" src=\"{$a}fireworks.js?v=" . self::FIREWORKS_ASSET_KEY . "\"></script>\n"
            // The Players tab's Glitchmas Tree card (console/glitchmas-tree.js, AdminGlitchmasTree): its size, set out, start again.
            . "<script type=\"module\" src=\"{$a}glitchmas-tree.js?v=" . self::XMAS_ASSET_KEY . "\"></script>\n"
            // The Players tab's Apartment towers card (console/apt-towers.js, AdminAptTowers): start each tower's restoration.
            . "<script type=\"module\" src=\"{$a}apt-towers.js?v=" . self::APT_TOWERS_ASSET_KEY . "\"></script>\n"
            // The Players tab's Daily cleanups card (console/upkeep.js, AdminUpkeep): status, pause/resume, start/force-start.
            . "<script type=\"module\" src=\"{$a}upkeep.js?v=" . self::UPKEEP_ASSET_KEY . "\"></script>\n"
            . "<script type=\"module\" src=\"{$a}maps.js?v=" . self::MAPS_ASSET_KEY . "\"></script>\n"
            // The Players tab's Made for you card (console/made-for-you.js, MadeForYou): testers' clothing requests, and sending a version.
            . "<script type=\"module\" src=\"{$a}made-for-you.js?v=" . self::MADE_ASSET_KEY . "\"></script>\n"
            // The Players tab's Greeters panel (console/greeters.js, AdminGreeters): graduate, revoke, clear a bar.
            . "<script type=\"module\" src=\"{$a}greeters.js?v=" . self::GREETERS_ASSET_KEY . "\"></script>\n"
            // The Stuck tab (console/stuck.js, StuckPresses): where players pressed I'm stuck, by street and spot.
            . "<link rel=\"stylesheet\" href=\"{$a}stuck.css?v=" . self::STUCK_ASSET_KEY . "\" />\n"
            . "<script type=\"module\" src=\"{$a}stuck.js?v=" . self::STUCK_ASSET_KEY . "\"></script>\n"
            // The Server tab (console/server.js, AdminConsole::health): its own files and key, so a change there leaves console.js's cache alone.
            . "<link rel=\"stylesheet\" href=\"{$a}server.css?v=" . self::SERVER_ASSET_KEY . "\" />\n"
            . "<script type=\"module\" src=\"{$a}server.js?v=" . self::SERVER_ASSET_KEY . "\"></script>\n"
            // The Analytics tab (console/analytics.js, AdminConsole::analytics): the same chart kit (charts.js) and server.css's chart styles.
            . "<link rel=\"stylesheet\" href=\"{$a}analytics.css?v=" . self::ANALYTICS_ASSET_KEY . "\" />\n"
            . "<script type=\"module\" src=\"{$a}analytics.js?v=" . self::ANALYTICS_ASSET_KEY . "\"></script>\n"
            // The Races tab (console/races.js, AdminRaces): races, Game of Crowns rounds and cubimal races by day and course, counts only.
            . "<link rel=\"stylesheet\" href=\"{$a}races.css?v=" . self::RACES_ASSET_KEY . "\" />\n"
            . "<script type=\"module\" src=\"{$a}races.js?v=" . self::RACES_ASSET_KEY . "\"></script>\n"
            // I928: the Speak as a Giant tab (console/giants.js, AdminGiantSays).
            . "<link rel=\"stylesheet\" href=\"{$a}giants.css?v=" . self::GIANTS_ASSET_KEY . "\" />\n"
            . "<script type=\"module\" src=\"{$a}giants.js?v=" . self::GIANTS_ASSET_KEY . "\"></script>\n"
            // The Ledger tab (console/ledger.js, LedgerWatch): server.css's range buttons, its own files and key.
            . "<link rel=\"stylesheet\" href=\"{$a}ledger.css?v=" . self::LEDGER_ASSET_KEY . "\" />\n"
            . "<script type=\"module\" src=\"{$a}ledger.js?v=" . self::LEDGER_ASSET_KEY . "\"></script>\n"
            // The Contribute tab (console/contribute.js, AdminContribute): the Contribute page's gifts and costs.
            . "<link rel=\"stylesheet\" href=\"{$a}contribute.css?v=" . self::CONTRIBUTE_ASSET_KEY . "\" />\n"
            . "<script type=\"module\" src=\"{$a}contribute.js?v=" . self::CONTRIBUTE_ASSET_KEY . "\"></script>\n"
            // The Contribute tab's Stripe panel (console/stripe.js, AdminStripe): the mode, test and live keys, and recent supports, after the ledger.
            . "<link rel=\"stylesheet\" href=\"{$a}stripe.css?v=" . self::STRIPE_ASSET_KEY . "\" />\n"
            . "<script type=\"module\" src=\"{$a}stripe.js?v=" . self::STRIPE_ASSET_KEY . "\"></script>\n"
            . ($builder ? "<script type=\"module\" src=\"{$a}builder-keys.js?v={$v}\"></script>\n" : '')
            . "</head>\n<body class=\"notes console-page\">\n"
            // The chat app's header (as /chat/ draws it): full width, the bell, and the Console link marked as the page being read.
            . SiteNav::nav(SiteNav::links($this->minn, 0), $path, $badges, ['bell' => $badges[SiteNav::COMMUNITY] ?? 0, 'console' => true]) . "\n"
            // The chat's reactions for a report message's picker (TicketReactions; data/reactions.json, the game's set).
            . '<main class="console" id="console" data-console data-community-v="' . Html::attr(CommunityPages::ASSET_KEY) . '" data-reactions="' . Html::attr(self::reactionsJson()) . '">'
            . <<<'HTML'

 <nav class="console-rail" aria-label="Console sections">
  <h2 class="console-rail-title" id="console-rail-title">Console</h2>
  <div class="console-tabs" role="tablist" aria-labelledby="console-rail-title" aria-orientation="vertical" data-console-tabs>
    <button type="button" role="tab" id="console-tab-players" aria-controls="console-players" aria-selected="true" data-console-tab="players">Players <span class="console-count console-count-unread" data-console-hidden-count></span></button>
    <button type="button" role="tab" id="console-tab-reports" aria-controls="console-reports" aria-selected="false" tabindex="-1" data-console-tab="reports">Reports <span class="console-count console-count-unread" data-console-reports-unread></span></button>
    <button type="button" role="tab" id="console-tab-stuck" aria-controls="console-stuck" aria-selected="false" tabindex="-1" data-console-tab="stuck">Stuck</button>
    <button type="button" role="tab" id="console-tab-chat" aria-controls="console-chat" aria-selected="false" tabindex="-1" data-console-tab="chat">Chat log</button>
    <button type="button" role="tab" id="console-tab-credits" aria-controls="console-credits" aria-selected="false" tabindex="-1" data-console-tab="credits">Credits <span class="console-count" data-console-credits-unscored></span></button>
    <button type="button" role="tab" id="console-tab-boards" aria-controls="console-boards" aria-selected="false" tabindex="-1" data-console-tab="boards">Boards <span class="console-count console-count-unread" data-console-boards-reported></span></button>
    <button type="button" role="tab" id="console-tab-community" aria-controls="console-community" aria-selected="false" tabindex="-1" data-console-tab="community">Community <span class="console-count console-count-unread" data-console-community-reported></span></button>
    <button type="button" role="tab" id="console-tab-moderation" aria-controls="console-moderation" aria-selected="false" tabindex="-1" data-console-tab="moderation">Moderation</button>
    <button type="button" role="tab" id="console-tab-server" aria-controls="console-server" aria-selected="false" tabindex="-1" data-console-tab="server">Server</button>
    <button type="button" role="tab" id="console-tab-analytics" aria-controls="console-analytics" aria-selected="false" tabindex="-1" data-console-tab="analytics">Analytics</button>
    <button type="button" role="tab" id="console-tab-races" aria-controls="console-races" aria-selected="false" tabindex="-1" data-console-tab="races">Races</button>
    <button type="button" role="tab" id="console-tab-giants" aria-controls="console-giants" aria-selected="false" tabindex="-1" data-console-tab="giants">Speak as a Giant</button>
    <button type="button" role="tab" id="console-tab-ledger" aria-controls="console-ledger" aria-selected="false" tabindex="-1" data-console-tab="ledger">Ledger</button>
    <button type="button" role="tab" id="console-tab-contribute" aria-controls="console-contribute" aria-selected="false" tabindex="-1" data-console-tab="contribute">Contribute</button>
HTML
            . ($builder ? "\n    <button type=\"button\" role=\"tab\" id=\"console-tab-builder\" aria-controls=\"console-builder\" aria-selected=\"false\" tabindex=\"-1\" data-console-tab=\"builder\">Builder</button>" : '')
            . <<<'HTML'

  </div>
  <p class="console-rail-foot">Only administrators see this page. <a href="/chat/">Community</a> · <a href="/minn-admin/">Minn Admin</a></p>
 </nav>
 <div class="console-pane">
  <header class="console-head">
    <span class="console-head-mark" aria-hidden="true"></span>
    <div class="console-head-txt">
      <h1>Console</h1>
      <p class="kicker">Administrators</p>
    </div>
    <p class="console-server" data-console-server role="status" aria-live="polite">Connecting</p>
  </header>
  <div class="console-body">
  <p class="console-note" data-console-note role="status" aria-live="polite" hidden></p>
  <div class="console-grid" id="console-players" role="tabpanel" aria-labelledby="console-tab-players" data-console-tabpanel="players">
   <div class="console-col">
    <section class="console-panel console-online" aria-labelledby="console-online-title">
      <div class="console-panel-head">
        <h2 id="console-online-title">Online now <span class="console-count" data-console-count></span></h2>
        <p class="console-hint">Click or right-click a player, or use their menu button, Shift+F10 or the Menu key.</p>
      </div>
      <table class="console-table" data-console-online>
        <thead><tr><th scope="col">Player</th><th scope="col">Street</th><th scope="col">Online for</th><th scope="col"><span class="console-sr">Actions</span></th></tr></thead>
        <tbody></tbody>
      </table>
      <p class="console-empty" data-console-online-empty hidden>Nobody is connected right now.</p>
    </section>
    <section class="console-panel console-rooks" aria-labelledby="console-rooks-title">
      <div class="console-panel-head">
        <h2 id="console-rooks-title">Rook attacks <span class="console-count" data-console-rooks-count></span></h2>
        <p class="console-hint">End attack sends the Rook off as when it leaves after its third wing beat: no iMG for anyone, and what it rooked stays rooked.</p>
      </div>
      <table class="console-table" data-console-rooks hidden>
        <thead><tr><th scope="col">Street</th><th scope="col">Rook</th><th scope="col">Players there</th><th scope="col"><span class="console-sr">Actions</span></th></tr></thead>
        <tbody></tbody>
      </table>
      <p class="console-empty" data-console-rooks-empty>No Rook is over a street right now.</p>
    </section>
    <section class="console-panel console-broadcast" aria-labelledby="console-broadcast-title">
      <div class="console-panel-head"><h2 id="console-broadcast-title">Message everyone</h2></div>
      <form class="console-reply" data-console-broadcast>
        <label for="console-broadcast-text" class="console-sr">Message to everyone online</label>
        <textarea id="console-broadcast-text" name="text" rows="3" maxlength="500" required placeholder="Plain text. Everyone online sees it as &quot;Message from an administrator&quot;."></textarea>
        <div class="console-reply-foot"><span class="console-sub" data-console-broadcast-count role="status" aria-live="polite">Nobody is online to see it.</span><span class="console-sub" data-console-broadcast-len></span><button type="submit" class="console-primary" data-console-broadcast-send disabled>Send</button></div>
      </form>
    </section>
    <section class="console-panel console-birthday" aria-labelledby="console-birthday-title">
      <div class="console-panel-head">
        <h2 id="console-birthday-title">Event: birthday party</h2>
        <p class="console-hint">Takes everyone online (not new players in the tutorial) into a dark party room, and anyone who signs in while it runs. Each guest may leave at any time and can't come back in; at the end everyone goes back where they were. Each guest may take one of each gift from the table. One event at a time.</p>
      </div>
      <form class="console-reply" data-console-birthday>
        <label for="console-birthday-name">Who is it for?</label>
        <input id="console-birthday-name" name="name" maxlength="32" required autocomplete="off" list="console-birthday-players" placeholder="Start typing a player's name">
        <datalist id="console-birthday-players" data-console-birthday-players></datalist>
        <label for="console-birthday-message">Message on the banner (optional)</label>
        <input id="console-birthday-message" name="message" maxlength="140" placeholder="From all of us in Ur: have the loveliest day.">
        <label for="console-birthday-minutes">Length</label>
        <select id="console-birthday-minutes" name="minutes"><option value="5">5 minutes</option><option value="10" selected>10 minutes</option><option value="15">15 minutes</option><option value="30">30 minutes</option></select>
        <p class="console-sub" data-console-birthday-gifts></p>
        <div class="console-reply-foot"><span class="console-sub" data-console-birthday-state role="status" aria-live="polite"></span><button type="button" class="console-small console-danger" data-console-birthday-end hidden>End now</button><button type="submit" class="console-primary" data-console-birthday-start>Start</button></div>
        <p class="console-sub" data-console-birthday-guests hidden></p>
      </form>
    </section>
    <section class="console-panel console-log" aria-labelledby="console-log-title">
      <div class="console-panel-head"><h2 id="console-log-title">Activity</h2></div>
      <ol class="console-list console-loglist" data-console-log></ol>
      <p class="console-empty" data-console-log-empty hidden>No administrator has acted yet.</p>
      <button type="button" class="console-more" data-console-log-more hidden>Older</button>
    </section>
   </div>
   <div class="console-col">
    <section class="console-panel console-find" aria-labelledby="console-find-title">
      <div class="console-panel-head"><h2 id="console-find-title">Find a player</h2></div>
      <form class="console-search" data-console-search role="search">
        <label for="console-q" class="console-sr">Character name</label>
        <input id="console-q" name="q" type="search" autocomplete="off" spellcheck="false" placeholder="Character name" maxlength="32" />
        <button type="submit">Find</button>
      </form>
      <table class="console-table" data-console-found hidden>
        <thead><tr><th scope="col">Player</th><th scope="col">Last seen on</th><th scope="col">Saved</th><th scope="col"><span class="console-sr">Actions</span></th></tr></thead>
        <tbody></tbody>
      </table>
      <p class="console-empty" data-console-found-empty hidden>No character goes by that name.</p>
    </section>
    <section class="console-panel console-bans" aria-labelledby="console-bans-title">
      <div class="console-panel-head"><h2 id="console-bans-title">Bans <span class="console-count" data-console-bans-count></span></h2></div>
      <ul class="console-list" data-console-bans></ul>
      <p class="console-empty" data-console-bans-empty hidden>Nobody is banned.</p>
    </section>
   </div>
  </div>
  <div class="console-reports" id="console-reports" role="tabpanel" aria-labelledby="console-tab-reports" data-console-tabpanel="reports" data-console-view="list" hidden>
    <section class="console-panel console-tickets" aria-labelledby="console-tickets-title">
      <div class="console-panel-head">
        <h2 id="console-tickets-title">Reports <span class="console-count" data-console-tickets-count></span></h2>
        <div class="console-filter" role="group" aria-label="Show" data-console-ticket-filter>
          <button type="button" aria-pressed="true" data-status="all">All</button>
          <button type="button" aria-pressed="false" data-status="drafts" title="Replies written and waiting for the release">Ready to send <span class="console-sub" data-console-status-count="drafts"></span></button>
          <button type="button" aria-pressed="false" data-status="open">Open <span class="console-sub" data-console-status-count="open"></span></button>
          <button type="button" aria-pressed="false" data-status="working">Working on it <span class="console-sub" data-console-status-count="working"></span></button>
          <button type="button" aria-pressed="false" data-status="answered">Answered <span class="console-sub" data-console-status-count="answered"></span></button>
          <button type="button" aria-pressed="false" data-status="closed">Closed <span class="console-sub" data-console-status-count="closed"></span></button>
        </div>
      </div>
      <form class="console-search console-ticket-search" data-console-ticket-search role="search">
        <label for="console-ticket-q" class="console-sr">Search reports</label>
        <input id="console-ticket-q" name="q" type="search" autocomplete="off" spellcheck="false" placeholder="Words, player or #number" maxlength="100" />
      </form>
      <div class="console-filter console-credit-filter" role="group" aria-label="Credit" data-console-credit-filter>
        <span class="console-sub" aria-hidden="true">Credit</span>
        <button type="button" aria-pressed="true" data-credit="">Any</button>
        <button type="button" aria-pressed="false" data-credit="none" title="Answered and closed reports with something still to score">Not scored <span class="console-sub" data-console-status-count="unscored"></span></button>
        <button type="button" aria-pressed="false" data-credit="scored">Scored</button>
      </div>
      <p class="console-sub console-ticket-search-status" data-console-ticket-search-status aria-live="polite" hidden></p>
      <p class="console-hint">Right-click a report, or use its menu button, Shift+F10 or the Menu key.</p>
      <p class="console-legacy" data-console-legacy hidden><span data-console-legacy-text></span> <button type="button" class="console-small" data-console-migrate>Bring in old reports</button></p>
      <ul class="console-list console-ticketlist" data-console-tickets aria-label="Reports"></ul>
      <button type="button" class="console-more" data-console-tickets-more hidden>Show older</button>
      <p class="console-empty" data-console-tickets-empty hidden>No reports here.</p>
    </section>
    <section class="console-panel console-thread" aria-labelledby="console-thread-title" data-console-thread>
      <div class="console-thread-bar" role="toolbar" aria-label="Report" data-console-thread-bar hidden>
        <button type="button" class="console-thread-back" data-console-thread-back>Reports</button>
        <span class="console-thread-step">
          <button type="button" class="console-step console-step-prev" aria-label="Previous report" title="Previous report" data-console-thread-prev></button>
          <button type="button" class="console-step console-step-next" aria-label="Next report" title="Next report" data-console-thread-next></button>
        </span>
        <span class="console-sub console-thread-pos" data-console-thread-pos></span>
        <span class="console-thread-tools">
          <span class="console-chip" data-console-thread-status></span>
          <button type="button" class="console-menu-btn" aria-haspopup="menu" aria-label="More for this report" data-console-thread-menu>⋯</button>
        </span>
      </div>
      <p class="console-empty" data-console-thread-empty>Choose a report to read it.</p>
      <div data-console-thread-body hidden>
        <div class="console-panel-head console-thread-head">
          <div>
            <h2 id="console-thread-title" tabindex="-1" data-console-thread-subject></h2>
            <p class="console-sub" data-console-thread-meta></p>
          </div>
          <div class="console-thread-acts">
            <button type="button" class="console-small" data-console-thread-working>Mark working on it</button>
            <button type="button" class="console-small" data-console-thread-unworking hidden>Not working on it</button>
            <button type="button" class="console-small" data-console-thread-close>Close</button>
            <button type="button" class="console-small" data-console-thread-reopen hidden>Reopen</button>
          </div>
        </div>
        <section class="console-credit" aria-label="Credit" data-console-credit hidden></section>
        <details class="console-context" data-console-context>
          <summary>What the game knew</summary>
          <dl data-console-context-list></dl>
        </details>
        <section class="console-player-report" aria-labelledby="console-player-report-title" data-console-player-report hidden>
          <h3 id="console-player-report-title" data-console-player-report-title></h3>
          <p class="console-sub" data-console-player-report-note></p>
          <ol class="console-report-lines" data-console-player-report-lines aria-label="Public chat the reporter could see"></ol>
          <p class="console-report-snap" data-console-player-report-snap hidden></p>
        </section>
        <section class="console-player-report console-auction-report" aria-label="The reported Auction House listing" data-console-auction-report hidden></section>
        <section class="console-player-report console-auction-report" aria-label="The reported slip on a shop box" data-console-slip-report hidden></section>
        <figure class="console-picture" data-console-picture hidden>
          <a data-console-picture-link target="_blank" rel="noopener" aria-label="Open the picture of the game full size"><img data-console-picture-img alt="The game when the player reported it" /></a>
          <p class="console-sub console-picture-failed">The picture could not be loaded.</p>
          <figcaption class="console-sub console-picture-hint">The game when they reported it. Click it to see it full size.</figcaption>
        </figure>
        <ol class="console-list console-messages" data-console-messages aria-label="Messages"></ol>
        <p class="console-draft-covered" data-console-covered hidden></p>
        <form class="console-reply" data-console-reply>
          <div class="console-reply-head"><label for="console-reply-text" data-console-reply-title>Reply</label> <span class="console-sub" data-console-draft-state role="status"></span></div>
          <p class="console-sub console-draft-note" data-console-draft-note hidden></p>
          <textarea id="console-reply-text" name="message" rows="4" maxlength="10000" required placeholder="Plain text. The player sees it in the game and gets an email."></textarea>
          <div class="console-reply-foot"><span class="console-sub" data-console-reply-count></span><label class="console-check" data-console-draft-hold hidden><input type="checkbox" name="hold" /> Hold back</label><label class="console-check"><input type="checkbox" name="noemail" data-console-reply-noemail /> Don't email</label><button type="button" class="console-small" data-console-draft-drop hidden>Discard draft</button><button type="button" class="console-small" data-console-draft-save title="Keep it here, and send it with the next release">Save for the release</button><button type="submit" class="console-primary" data-console-reply-send>Send reply</button></div>
        </form>
      </div>
    </section>
  </div>
  <div class="console-chat" id="console-chat" role="tabpanel" aria-labelledby="console-tab-chat" data-console-tabpanel="chat" hidden>
    <section class="console-panel console-chatlog" aria-labelledby="console-chatlog-title">
      <div class="console-panel-head">
        <h2 id="console-chatlog-title">Chat log</h2>
        <p class="console-hint" data-console-chat-kept>What players said on streets, in channels and in parties, refused lines too. Times are in your time zone.</p>
      </div>
      <form class="console-chatsearch" data-console-chat-form role="search" aria-label="Search the chat log">
        <label>Player <input name="player" type="search" maxlength="64" autocomplete="off" spellcheck="false" placeholder="Name or #id" /></label>
        <label>Words <input name="q" type="search" maxlength="200" autocomplete="off" placeholder="Any words" /></label>
        <label>Kind <select name="kind"><option value="">Any</option><option value="local">Street</option><option value="channel">Channel</option><option value="party">Party</option></select></label>
        <label>From <input name="from" type="date" /></label>
        <label>To <input name="to" type="date" /></label>
        <label class="console-check"><input name="refused" type="checkbox" value="1" /> Refused only</label>
        <div class="console-chatsearch-buttons"><button type="submit" class="console-primary">Search</button><button type="button" data-console-chat-clear>Clear</button></div>
      </form>
      <p class="console-sub console-chat-status" data-console-chat-status role="status" aria-live="polite"></p>
      <table class="console-table console-chattable" data-console-chat hidden>
        <thead><tr><th scope="col">When</th><th scope="col">Where</th><th scope="col">Player</th><th scope="col">Said</th></tr></thead>
        <tbody></tbody>
      </table>
      <p class="console-empty" data-console-chat-empty hidden>Nothing in the log matches.</p>
      <button type="button" class="console-more" data-console-chat-more hidden>Older</button>
    </section>
  </div>
  <div class="console-credits" id="console-credits" role="tabpanel" aria-labelledby="console-tab-credits" data-console-tabpanel="credits" hidden>
    <section class="console-panel console-creditlist" aria-labelledby="console-creditlist-title">
      <div class="console-panel-head">
        <h2 id="console-creditlist-title">Scored reports <span class="console-count" data-console-credits-count></span></h2>
        <p class="console-hint">Points a report earned for the Contribute page's testers board. Open a report to change its score.</p>
      </div>
      <table class="console-table console-credittable" data-console-credits hidden>
        <thead><tr><th scope="col">Report</th><th scope="col">Player</th><th scope="col" class="console-num">Points</th><th scope="col">Why</th></tr></thead>
        <tbody></tbody>
      </table>
      <p class="console-empty" data-console-credits-empty hidden>No report has been scored yet.</p>
    </section>
    <div class="console-col">
      <section class="console-panel console-board" aria-labelledby="console-board-title">
        <div class="console-panel-head"><h2 id="console-board-title">Testers board</h2><a class="console-hint" href="/contribute/#thanks">On the Contribute page</a></div>
        <ol class="console-list console-boardlist" data-console-board></ol>
        <p class="console-empty" data-console-board-empty hidden>Nobody has points yet.</p>
      </section>
      <section class="console-panel console-unscored" aria-labelledby="console-unscored-title">
        <div class="console-panel-head"><h2 id="console-unscored-title">Not scored yet <span class="console-count" data-console-unscored-count></span></h2><p class="console-hint">Closed and answered reports.</p></div>
        <ul class="console-list console-unscoredlist" data-console-unscored></ul>
        <p class="console-empty" data-console-unscored-empty hidden>Every closed and answered report is scored.</p>
      </section>
    </div>
  </div>
  <div class="console-boards" id="console-boards" role="tabpanel" aria-labelledby="console-tab-boards" data-console-tabpanel="boards" hidden>
    <section class="console-panel console-boardnotes" aria-labelledby="console-boards-title">
      <div class="console-panel-head">
        <h2 id="console-boards-title">Notice board notes <span class="console-count" data-console-boards-count></span></h2>
        <div class="console-filter" role="group" aria-label="Show" data-console-board-filter>
          <button type="button" aria-pressed="true" data-show="pinned">On the boards</button>
          <button type="button" aria-pressed="false" data-show="reported">Reported</button>
          <button type="button" aria-pressed="false" data-show="all">All</button>
        </div>
      </div>
      <p class="console-hint">What players pinned on the shared Notice Boards and the notes they dropped on the ground, reported ones first. A player's report is also in Reports. Remove takes a note off its board (or the ground) for everyone there; nobody gets it back.</p>
      <table class="console-table console-boardtable" data-console-boards hidden>
        <thead><tr><th scope="col">Board</th><th scope="col">Note</th><th scope="col">Written by</th><th scope="col">Status</th><th scope="col"><span class="console-sr">Actions</span></th></tr></thead>
        <tbody></tbody>
      </table>
      <p class="console-empty" data-console-boards-empty hidden>No notes are pinned on the boards.</p>
    </section>
    <section class="console-panel console-snaps" aria-labelledby="console-snaps-title">
      <div class="console-panel-head">
        <h2 id="console-snaps-title">Snaps <span class="console-count" data-console-snaps-count></span></h2>
        <div class="console-filter" role="group" aria-label="Show" data-console-snap-filter>
          <button type="button" aria-pressed="true" data-show="reported">Reported</button>
          <button type="button" aria-pressed="false" data-show="public">Public</button>
          <button type="button" aria-pressed="false" data-show="hidden">Hidden</button>
        </div>
      </div>
      <p class="console-hint">Players' Snaps: the reported ones (each report is also in Reports, with the picture), every public one, and the ones you hid. Hide takes a Snap off profiles, Snap Frames and Cameras for everyone; its owner sees it marked hidden by moderators. Show again puts it back.</p>
      <ul class="console-snaplist" data-console-snaps hidden></ul>
      <p class="console-empty" data-console-snaps-empty hidden>No snap has been reported.</p>
    </section>
  </div>
  <div class="console-community" id="console-community" role="tabpanel" aria-labelledby="console-tab-community" data-console-tabpanel="community" hidden>
    <section class="console-panel" aria-labelledby="console-community-title">
      <div class="console-panel-head">
        <h2 id="console-community-title">Community posts</h2>
        <div class="console-filter" role="group" aria-label="Show" data-console-community-filter>
          <button type="button" aria-pressed="true" data-show="reported">Reported</button>
          <button type="button" aria-pressed="false" data-show="recent">Newest</button>
          <button type="button" aria-pressed="false" data-show="removed">Removed</button>
        </div>
      </div>
      <p class="console-hint">Posts on the Community boards (/chat/), reported ones first. A player's report is also in Reports. Remove hides a post's words for everyone (removing a thread's first post takes the thread off its board); Restore brings it back. Pin keeps a thread at the top of its board; Lock stops replies. Stop posting lets a player read but not post, react or edit.</p>
      <table class="console-table console-boardtable" data-console-community hidden>
        <thead><tr><th scope="col">Thread</th><th scope="col">Post</th><th scope="col">Written by</th><th scope="col">Status</th><th scope="col"><span class="console-sr">Actions</span></th></tr></thead>
        <tbody></tbody>
      </table>
      <p class="console-empty" data-console-community-empty hidden>No post has been reported.</p>
    </section>
    <section class="console-panel" aria-labelledby="console-community-stops-title">
      <h2 id="console-community-stops-title">Stopped from posting</h2>
      <ul class="console-list" data-console-community-stops></ul>
      <p class="console-empty" data-console-community-stops-empty>Nobody is stopped from posting.</p>
    </section>
  </div>

  <div class="console-community" id="console-moderation" role="tabpanel" aria-labelledby="console-tab-moderation" data-console-tabpanel="moderation" hidden></div>
  <div class="console-health" id="console-server" role="tabpanel" aria-labelledby="console-tab-server" data-console-tabpanel="server" hidden></div>
  <div class="console-health console-analytics" id="console-analytics" role="tabpanel" aria-labelledby="console-tab-analytics" data-console-tabpanel="analytics" hidden></div>
  <div class="console-health console-stuck" id="console-stuck" role="tabpanel" aria-labelledby="console-tab-stuck" data-console-tabpanel="stuck" hidden></div>
  <div class="console-health console-races" id="console-races" role="tabpanel" aria-labelledby="console-tab-races" data-console-tabpanel="races" hidden></div>
  <div class="console-health console-giants" id="console-giants" role="tabpanel" aria-labelledby="console-tab-giants" data-console-tabpanel="giants" hidden></div>
  <div class="console-health console-ledger" id="console-ledger" role="tabpanel" aria-labelledby="console-tab-ledger" data-console-tabpanel="ledger" hidden></div>
  <div class="console-health console-contribute" id="console-contribute" role="tabpanel" aria-labelledby="console-tab-contribute" data-console-tabpanel="contribute" hidden></div>
HTML
            . ($builder ? self::builderPanel() : '')
            . "\n  </div>\n </div>\n</main>\n</body>\n</html>\n";
    }

    /** The Builder tab: drafts (console.js fills them from AdminBuilder) and a new draft. */
    private static function builderPanel(): string
    {
        return <<<'HTML'

  <div class="console-builder" id="console-builder" role="tabpanel" aria-labelledby="console-tab-builder" data-console-tabpanel="builder" hidden>
    <section class="console-panel console-drafts" aria-labelledby="console-drafts-title">
      <div class="console-panel-head">
        <h2 id="console-drafts-title">Drafts <span class="console-count" data-console-drafts-count></span></h2>
        <p class="console-hint">Streets you are building. Nothing here reaches players until it is published from a game checkout. <a href="/console/builder/">Open the builder</a> to look at any street.</p>
      </div>
      <ul class="console-list console-draftlist" data-console-drafts aria-label="Drafts"></ul>
      <p class="console-empty" data-console-drafts-empty hidden>No drafts yet. Start one below, then fork a street into it in the builder.</p>
    </section>
    <section class="console-panel console-newdraft" aria-labelledby="console-newdraft-title">
      <div class="console-panel-head"><h2 id="console-newdraft-title">New draft</h2></div>
      <form class="console-reply" data-console-newdraft>
        <label for="console-draft-title">Title</label>
        <input id="console-draft-title" name="title" type="text" maxlength="80" required autocomplete="off" placeholder="Mossy Hollow" />
        <label for="console-draft-id">Id</label>
        <input id="console-draft-id" name="id" type="text" maxlength="48" required autocomplete="off" spellcheck="false" pattern="[a-z][a-z0-9\-]{2,47}" placeholder="mossy-hollow" />
        <div class="console-reply-foot"><span class="console-sub">Lowercase letters, digits and hyphens. It never changes.</span><button type="submit" class="console-primary">Start the draft</button></div>
      </form>
    </section>
  </div>
HTML;
    }

    /** The chat's reactions as console/console.js reactionSet reads them (CommunityText::reactions(), never a copy). */
    public static function reactionsJson(): string
    {
        $set = [];
        foreach (CommunityText::reactions() as $key => [$glyph, $label, $art]) {
            $set[] = ['key' => $key, 'glyph' => $glyph, 'label' => $label, 'art' => $art];
        }
        return (string) json_encode($set, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
