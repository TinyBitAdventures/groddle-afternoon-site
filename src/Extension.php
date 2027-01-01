<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Blocks\Block;
use Minn\Extension\Extension as MinnExtension;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Http\RouteMiss;
use Minn\RestError;
use ReflectionClass;
use ReflectionMethod;

/**
 * Groddle Afternoon on Minn, the theme's own extension (its minn.json): on
 * while Groddle is the theme. The templates draw notes, pages and posts in
 * the site's look; this adds what templates cannot: the site's stylesheets,
 * the note blocks (Blocks), the restoration report's data sections
 * (Restoration) and its section menu (ReportMenu), the Known gaps list (RestorationGaps), the report's Made for Groddle art (RestorationMade), the Maps page (RestorationMaps), the Restored animations page (AnimShowcase), the Musicblocks and Street music pages' players
 * (Musicblocks, StreetMusic), the Contribute page's shrine and open ledger
 * (Contribute; the ledger kept in the database, ContributeLedger, and managed in the console's Contribute tab, AdminContribute; support through Stripe Checkout, DonatePages over Supports, with its keys in the console's Stripe panel, AdminStripe and StripeKeys, and Stripe's webhook, StripeWebhook) and its board of testers whose reports led to a change (ContributeCredits), the page-not-found street (Lost), the header's menu (SiteNav), and the built game
 * and generated pages served beside the content, with the old addresses of the
 * ones that moved (MovedPages). For players: the
 * groddle/v1 REST routes: the game's own sign-up and sign-in by email
 * (PlayerAccount) and with Google (GoogleSignIn), who is signed in (Player), a login's alternate characters (Logins, CharacterRoutes) and a character's paid change of name (CharacterName), the saves over the tables
 * minn.json declares (MultiplayerSave, SoloBackups), the realtime
 * server's ticket (RealtimeTicket), buddy lists (Buddies) and which buddies are online for the phone companion (BuddiesOnline), groups and their chat (Groups), profiles
 * (Profiles) and visiting each other's homes with house keys (Neighbours) and each place's own door setting, open, knock or locked (PlaceAccess), the Quarter's shared street of house lots (Quarter), the owner's Butler taking visitors' parcels (ButlerParcels) and handing them the owner's gift, noting who came (ButlerGifts) and key-holders tending their gardens (HomeTending), the shared actions and last tither of the Giant Icons placed in a home (HomeIcons), the one-time payout by mail of players' own plots when the public gardens became shared (GardenPayout, administrators only) and the hand-over of their own street Patches when those became shared (PatchPayout: one winner per Patch for the realtime server, the rest refunded by mail; administrators only), the Magic Rock's daily iMG from visitors (HomePool) and what they pet, dig and water on a home street (HomeYard), the machines an owner sets down there for everyone to use (HomeMachines), selling from a Storage Display Box and a key-holder's cabinet moves (LedgerBoxes), a group hall's room, cabinet, shop and open house (HallSocial) and its shrine, the members' vote for its Giant (HallShrine), finding who sells an item from their Tower boxes (BoxSellers), the Auction House (LedgerAuction), mail between players (LedgerMail), bug reports as threads with the administrators (Tickets) and a player's report of another player with the public chat they could see, never IMs (PlayerReports), a report of a Snap with its picture and the console's Hide (SnapModeration), signed-in players only, nonce-checked; an administrator's teleport for a stuck player (AdminTeleport, manage_options only) and the administrators' console (AdminConsole, an administrator's Staff plaque StaffPlaque, the staff pet cat PetCat, its Night sky panel's meteor showers AdminSky, its Glitchmas Tree card AdminGlitchmasTree, its Apartment towers card AdminAptTowers, its Daily cleanups card AdminUpkeep, its Reports tab AdminTickets, the credit a report earned AdminReportCredits, AdminConsolePage at /console/, manage_options only), moderation (ModReports: the content-free signals' flags, no IM words ever; Moderation: the moderators' feed and actions for Grok Bot's token, ModTokens, and the administrators, groddle/v1/mod/*), and the level builder's drafts, page and new art (AdminBuilder, AdminBuilderPage at /console/builder/, AdminBuilderAssets and BuilderArt, and for agents builder keys (AdminBuilderKeys, BuilderKeys, BuilderAuth) and the builder worker's validate, render, guide, catalog and style (AdminBuilderAgent, BuilderWorker), behind the option groddle_builder_enabled), and the players' map maker (PlayerMaps, MapsPages at /maps/make/ and the Community maps list at /maps/, their own art MapsArt, agent access with map keys MapKeys and the agents' readme MapsAgentsPage, votes on shared maps MapVotes (the list and its votes open to everyone), a map's entrance on a street of Ur MapGates (administrators put it up), an administrator's import of a whole map AdminMapImport, the Clothing Sandbox's inbox ClothingInbox (behind groddle_clothing_inbox) and the clothes players submit and vote on CommunityClothes (behind groddle_clothes_enabled), behind groddle_maps_enabled and, for now, the testers in groddle_maps_testers); the public
 * Players pages (PlayerPages), the Homes page's map of every Quarter lot and apartment (HomesPages, HomesMap), and the Community boards at /chat/ (CommunityPages, with a player's own bug reports at /chat/support/, SupportPages, their letters at /chat/mail/, MailPages, and their text files TicketFiles; their data and
 * notices Community, the console's Community tab AdminCommunity, the chat app's bell Notifications), and the game's chat kept for good (ChatHistory: the realtime server's
 * batches in, channel lines and a player's own IMs out to signed-in players, a line from the website to the server), and each
 * player's play time in user meta for the administrators (PlayTime: the realtime server's signed batches in, a read-only
 * admin list and a one-time estimate from the saves, manage_options only; nothing a player sees), and the console's
 * Analytics tab's daily counts (Analytics: the pages' pageview beacon, the play-time batches' active players and the
 * world's tallies, read in the console only), and its Ledger tab's watch (LedgerWatch: what each character's ledger
 * credited, clamped and sent out a day, flagged past the honest maxima, read only, manage_options only).
 */
final class Extension implements MinnExtension
{
    /** The built site's stylesheets the templates are drawn against, then the theme's own fixes. */
    private const STYLESHEETS = [
        '/restoration/restoration.css',
        '/changelog/changelog.css',
        '/site/site-nav.css',
        '/wp-content/themes/groddle/style.css',
    ];

    /** The theme's own files, served from this repo through the theme folder. */
    private const THEME_URL = '/wp-content/themes/groddle/';

    /**
     * The modules the site's scripts import by a plain address (G966, root R19): importMap() sends
     * each to its keyed address. A script under community/ or console/ writes these imports bare,
     * the game's module-keys rule; tests/site-module-keys.test.js (game repo) fails on an import
     * that is neither listed here nor carries its importer's key.
     */
    public const MODULE_IMPORTS = [
        '/js/chat-links.js',
        '/js/buddy-chats.js',
        '/js/chat-extras.js',
        '/js/chat-helpers.js',
        '/js/chat-places.js',
        '/js/chat-snap-pick.js',
        '/js/chat-typing.js',
        '/js/features/chat-snaps-feature.js',
        '/js/name-colours.js',
        '/js/name-marks.js',
        '/js/ui/chat-picker.js',
        '/js/ui/context-menu.js',
        '/js/ui/idea-pictures.js',
        '/wp-content/themes/groddle/console/charts.js',
        // The site's picture pop-up (a Support report's pictures; a Snap's page loads it itself).
        '/wp-content/themes/groddle/community/picture-dialog.js',
    ];

    /** The built game's folder (StaticRoot), for the keys of the files head() links; set in register(). */
    private static string $staticDir = '';

    public function register(Seams $minn): void
    {
        $minn->head(static fn (): string => self::head());
        // Link previews (Open Graph and Twitter cards) on every page Minn renders.
        $home = (string) ($minn->site->option('home') ?? '');
        $path = $minn->request->path;
        $minn->filterDocument(static fn (string $html): string => SocialTags::insert($html, $home, $path));
        $minn->bodyClass('notes');
        // The editor's block previews wear the same stylesheets (the theme's own style.css it loads already).
        $minn->editorStyles(...array_slice(self::STYLESHEETS, 0, -1));
        // The Notes list under month headings (the query loop draws one list).
        $minn->filterBlocks(static fn (Block $block, string $html): string => $block->name === 'core/post-template' && str_contains($html, 'note-cards') ? NoteMonths::group($html) : $html);
        $root = StaticRoot::fromSite($minn);
        self::$staticDir = $root->dir;
        // Old addresses of built pages that moved (/items/ is /encyclopedia/items/ now), before the built folders.
        $minn->routes(new MovedPages());
        // Early beginnings (/early-beginnings/): how the game was made before its first release, on one page. Before
        // StaticPages: the old Notes addresses under /changelog/ lead here even while a built folder of that name is there.
        $minn->routes(new BeginningsPage($minn));
        // The films (/films/), each on its own page; only those whose file is in uploads.
        $minn->routes(new FilmsPage($minn, rtrim(ABSPATH, '/') . '/wp-content/uploads'));
        $minn->routes(new StaticPages($minn, $root));
        // The Players pages and the pictures on them (G338), after the built folders.
        $minn->routes(new PlayerPages($minn, $root));
        // The Homes page (/homes/): every Quarter lot and tower apartment as a map, and /homes/admin/ for administrators (HomesMap).
        $minn->routes(new HomesPages($minn, $root));
        // The numbers page (/numbers/): the month card's players and totals, for any month and day (data/numbers.json).
        $minn->routes(new NumbersPage($minn));
        // The What's New page (/whats-new/): the highlights, and every change by day or version, from the built game's own lists.
        $minn->routes(new WhatsNewPage($minn, $root));
        // Support (/chat/support/): a player's own bug reports in the Community app, before the boards so a report's address is never a board's.
        $minn->routes(new SupportPages($minn));
        // The Idea List (/chat/idea-list/): every idea from players' reports and where it stands, before the boards too; its publish route is IdeaList in $rest below.
        $minn->routes(new IdeaListPages($minn));
        // Managing a group (/chat/groups/<id>/, groupadmin): its members, roles and the administrator's controls, before the boards too.
        $minn->routes(new GroupPages($minn));
        // The Groups page (/chat/groups/, I1406): your invitations and groups, a search, the popular and the new ones; starting one.
        $minn->routes(new GroupsPage($minn));
        // A group's longer About text on its page, and reporting a group there (I1425).
        $minn->routes(new GroupAbout($minn));
        // The Mailbox (/chat/mail/): a player's letters in the Community app, before the boards so a letter's address is never a board's.
        $minn->routes(new MailPages($minn));
        // The Community boards (/chat/; their data is Community's REST routes).
        $minn->routes(new CommunityPages($minn));
        // The administrators' console page (/console/; its data is AdminConsole's REST routes).
        $minn->routes(new AdminConsolePage($minn));
        // The local/admin Explainer decision studio (/explainer; its data is AdminExplainer's REST routes).
        $minn->routes(new AdminExplainerPage($minn));
        // The level builder's page (/console/builder/; its drafts are AdminBuilder's REST routes), when groddle_builder_enabled is on.
        $minn->routes(new AdminBuilderPage($minn));
        // The level builder's new art (BuilderAssets), as image/webp to administrators, when the builder is on.
        $minn->routes(new BuilderArt($minn));
        // The players' map maker (/maps/make/) and the Community maps list (/maps/; their maps are PlayerMaps' REST routes), when groddle_maps_enabled is on.
        $minn->routes(new MapsPages($minn));
        // A player's own art in their map (/maps-art/<draft>/<sha256>), behind the same gate as the map maker.
        $minn->routes(new MapsArt($minn));
        // The agents' readme for community maps (/maps/agents/ and /maps/agents.md), behind the same gate.
        $minn->routes(new MapsAgentsPage($minn));
        // A bug report's picture of the game, to its player and the administrators.
        $minn->routes(new TicketPictures($minn));
        $minn->routes(new BoardPictures($minn));
        // A text file a player added to a report on the website, to its player and the administrators.
        $minn->routes(new TicketFiles($minn));
        // A stuck press's picture of the street (I390), to the administrators only.
        $minn->routes(new StuckPictures($minn));
        // Supporting Groddle with Stripe Checkout (/contribute/support/: the chooser, thanks, cancelled, Manage support), while test keys are saved and the console's switch is on (DonatePages, Supports::offered).
        $minn->routes(new DonatePages($minn, $root));
        // /privacy goes to the privacy policy page.
        $minn->routes(new PrivacyLinks($minn));
        $rest = [new Player($minn), new PlayerAccount($minn), new MultiplayerSave($minn), new SoloBackups($minn), new RealtimeTicket($minn), new Buddies($minn), new BuddiesOnline($minn), new Profiles($minn), new LedgerService($minn), new Groups($minn), new GroupRemovals($minn), new GroupReports($minn), new LedgerSpend($minn), new Neighbours($minn), new PlaceAccess($minn), new Greeters($minn), new ButlerParcels($minn), new ButlerGifts($minn), new HomeTending($minn), new HomeIcons($minn), new HomeSwap($minn), new HomeSwapPretend($minn), new GardenPayout($minn), new PatchPayout($minn), new HomePool($minn), new HomeYard($minn), new HomeMachines($minn), new Radiance($minn), new Teleportation($minn), new LedgerGift($minn), new LedgerAuction($minn), new LedgerMail($minn), new LedgerCrowns($minn), new LedgerMayhem($minn), new LedgerCredits($minn), new LedgerUse($minn), new LedgerDrop($minn), new GroundNotes($minn), new LedgerBoard($minn), new BugReports($minn), new Tickets($minn), new StuckPresses($minn), new AdminRaces($minn), new PlayerReports($minn), new PlayerPageListing($minn), new LedgerHall($minn), new HallSocial($minn), new HallExtras($minn), new HallGoals($minn), new HallShrine($minn), new HallLibrary($minn), new HallGuestbook($minn), new TowerGuestbook($minn), new Books($minn), new GlitchmasCards($minn), new LedgerStarter($minn), new HomeSignpost($minn), new Quarter($minn), new HomeStreet($minn), new HomeRestored($minn), new LedgerFurniture($minn), new LedgerBoxes($minn), new BoxSellers($minn), new BoxSlips($minn), new Snaps($minn), new SnapCards($minn), new SnapModeration($minn), new AdminTeleport($minn), new AdminConsole($minn), new AdminExplainer($minn), new AdminIdeas($minn), new AdminClothes($minn), new AdminRelease($minn), new IdeaList($minn), new AdminBirthday($minn), new StaffPlaque($minn), new PetCat($minn), new AdminTickets($minn), new AdminBoards($minn), new AdminAuctions($minn), new AdminButler($minn), new AdminSky($minn), new AdminFireworks($minn), new AdminGiantSays($minn), new AdminGlitchmasTree($minn), new AdminAptTowers($minn), new AdminUpkeep($minn), new AdminGreeters($minn), new AdminContribute($minn), new AdminStripe($minn), new StripeWebhook($minn), new Community($minn), new AdminCommunity($minn), new ChatHistory($minn), new PresenceSetting($minn), new ChatSwears($minn), new NameColour($minn), new PlayTime($minn), new ChatPeople($minn), new ChatSearch($minn), new ChatPlaces($minn), new StatusWords($minn), new ChatExtras($minn), new ChatHelpers($minn), new BuddyChats($minn), new Notifications($minn), new AdminReportCredits($minn), new TesterLab($minn), new HostEvents($minn), new AdminBuilder($minn), new AdminBuilderAssets($minn), new AdminBuilderKeys($minn), new AdminBuilderAgent($minn), new PlayerMaps($minn), new MapVotes($minn), new MapGates($minn), new MapKeys($minn), new AdminMapImport($minn), new ClothingInbox($minn), new CommunityClothes($minn), new MadeForYou($minn), new Moderation($minn), new CharacterRoutes($minn), new CharacterName($minn), new LedgerWatch($minn), new Analytics($minn), new CurrantsHistory($minn), new GoogleSignIn($minn), new StreetLive($minn), new SaveErrors($minn)];
        // Central ban guard first: any mutating Access::SignedIn /groddle/v1/ route refuses banned accounts with 403 groddle_banned,
        // exempting only logout and support/bug-report tickets so banned players can sign out and appeal.
        $minn->rest(self::banGuard($minn, $rest), ...$rest);
        // House files (G1285): administrators may upload .json to the media library, for housefile play links.
        HouseFileUploads::register();
        Blocks::register($minn);
        Restoration::register($minn, $root);
        // The report's section menu, drawn over its rendered content (nothing is written to the page); the Maps and Restored animations pages have one too.
        $minn->filterContent(static fn (string $html): string => Restoration::drawn() || RestorationMaps::drawn() || AnimShowcase::drawn() ? ReportMenu::insert($html) : $html);
        RestorationGaps::register($minn, $root);
        RestorationMade::register($minn, $root);
        RestorationMaps::register($minn, $root);
        // The Restored animations page's cards, each playing the Encyclopedia's preview (public/restoration/animations/data.json).
        AnimShowcase::register($minn, $root);
        Musicblocks::register($minn, $root);
        StreetMusic::register($minn, $root);
        // The Group Halls page's figures, lists and pictures (public/group-halls/data.json).
        GroupHallsPage::register($minn, $root);
        MapMakerPage::register($minn);
        Codebase::register($minn, $root);
        Contribute::register($minn, $root);
        ContributeCredits::register($minn);
        // The page-not-found street (templates/404.html).
        Lost::register($minn);
        SiteNav::register($minn);
    }

    /**
     * Paths a suspended account may still call with a mutating method: signing out
     * (DELETE /groddle/v1/session, plus /groddle/v1/players/logout if aliased) and
     * filing or replying to support/appeal tickets (/groddle/v1/tickets*, /groddle/v1/feedback).
     */
    public static function banExempt(string $path): bool
    {
        $path = rtrim($path, '/');
        return $path === '/groddle/v1/session'
            || $path === '/groddle/v1/players/logout'
            || $path === '/groddle/v1/tickets'
            || str_starts_with($path, '/groddle/v1/tickets/')
            || $path === '/groddle/v1/feedback';
    }

    /**
     * Central REST ban guard registered ahead of the extension's controllers: catches any
     * mutating (POST, PUT, PATCH, DELETE) Access::SignedIn /groddle/v1/ route for a banned
     * login and rejects with 403 groddle_banned (exempting only banExempt() paths). Uses
     * policy: null and index: false so it never appears in the REST index, never widens Allow
     * headers, and never intercepts anonymous callers before public routes or PolicyGate.
     *
     * @param list<object> $controllers
     */
    public static function banGuard(Seams $minn, array $controllers): object
    {
        return new class ($minn, $controllers) {
            /** @var list<array{0: Method, 1: string}>|null */
            private ?array $signedInMutating = null;

            /** @param list<object> $controllers */
            public function __construct(private readonly Seams $minn, private readonly array $controllers)
            {
            }

            #[Route(Method::Post, '/groddle/v1/{path*}', index: false)]
            #[Route(Method::Put, '/groddle/v1/{path*}', index: false)]
            #[Route(Method::Patch, '/groddle/v1/{path*}', index: false)]
            #[Route(Method::Delete, '/groddle/v1/{path*}', index: false)]
            public function check(Request $request): Response
            {
                $userId = (int) $this->minn->reader->userId;
                if ($userId <= 0 || Extension::banExempt($request->path)) {
                    throw new RouteMiss();
                }
                if (AdminConsole::banned($this->minn->db, $userId, $request) === null) {
                    throw new RouteMiss();
                }
                if (!$this->matchesSignedInMutating($request->method, $request->path)) {
                    throw new RouteMiss();
                }
                throw new RestError('groddle_banned', AdminConsole::SUSPENDED, 403);
            }

            private function matchesSignedInMutating(Method $method, string $path): bool
            {
                if ($this->signedInMutating === null) {
                    $list = [];
                    $mutating = [Method::Post, Method::Put, Method::Patch, Method::Delete];
                    foreach ($this->controllers as $controller) {
                        foreach ((new ReflectionClass($controller))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
                            foreach ($m->getAttributes(Route::class) as $attr) {
                                $route = $attr->newInstance();
                                if ($route->policy?->access === Access::SignedIn && in_array($route->method, $mutating, true)) {
                                    $list[] = [$route->method, $route->regex()];
                                }
                            }
                        }
                    }
                    $this->signedInMutating = $list;
                }
                foreach ($this->signedInMutating as [$routeMethod, $regex]) {
                    if ($method->matches($routeMethod) && preg_match($regex, $path) === 1) {
                        return true;
                    }
                }
                return false;
            }
        };
    }

    /**
     * `$href` with its file's content key (AssetKeys): the theme's own files from this repo, the
     * rest from the built game; as it is when the file is not there. Report 95: the stylesheets
     * went out with no version, so a browser kept an old style.css after a deploy and the
     * Contribute page's new boards came out unstyled.
     */
    public static function keyed(string $href): string
    {
        return str_starts_with($href, self::THEME_URL)
            ? AssetKeys::url($href, dirname(__DIR__), substr($href, strlen(self::THEME_URL)))
            : AssetKeys::url($href, self::$staticDir, ltrim($href, '/'));
    }

    /**
     * The import map for the pages that load the site's modules (/chat/ and the console): each of
     * MODULE_IMPORTS mapped to its content-keyed address, so a deploy that changes chat-links.js
     * or charts.js changes the address the browser fetches (G540 #95, G559: a module imported by a
     * bare path stayed cached). Goes before the page's first module script; a file this build
     * lacks is left out and loads at its plain address.
     */
    public static function importMap(): string
    {
        $imports = [];
        foreach (self::MODULE_IMPORTS as $href) {
            $keyed = self::keyed($href);
            if ($keyed !== $href) {
                $imports[$href] = $keyed;
            }
        }
        if ($imports === []) {
            return '';
        }
        return '<script type="importmap">' . json_encode(['imports' => $imports], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . "</script>\n";
    }

    /** The stylesheets, theme script and icons every page in the site's look carries (PlayerPages draws its own pages with it). */
    public static function head(): string
    {
        $out = '';
        foreach (self::STYLESHEETS as $href) {
            $out .= '<link rel="stylesheet" href="' . self::keyed($href) . '" />' . "\n";
        }
        return $out
            // The colour theme before anything paints, and the header's theme button (/site/theme.js).
            . '<script src="' . self::keyed('/site/theme.js') . '"></script>' . "\n"
            . '<link rel="icon" href="/favicon.svg?v=arch" type="image/svg+xml" />' . "\n"
            . '<link rel="icon" href="/favicon.ico?v=arch" sizes="32x32" />' . "\n"
            . '<link rel="apple-touch-icon" href="/apple-touch-icon.png?v=arch" />' . "\n"
            // Fathom analytics, counted only on the live domain (groddle.localhost stays out).
            . '<!-- Fathom - beautiful, simple website analytics -->' . "\n"
            . '<script src="https://cdn.usefathom.com/script.js" data-site="OTSJXDRZ" data-included-domains="groddleafternoon.com" defer></script>' . "\n"
            . '<!-- / Fathom -->' . "\n";
    }
}
