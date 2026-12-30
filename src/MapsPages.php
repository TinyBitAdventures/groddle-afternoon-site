<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Nonce;
use Minn\Extension\Seams;
use Minn\Html;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Http\RouteMiss;
use Minn\RestError;

/**
 * /maps/make/, the players' map maker (community maps phase A; PlayerMaps holds the maps). For a
 * player PlayerMaps lets in, it is the level builder's editor shell (AdminBuilderPage::shell) in
 * mode player: the editor reads data-builder-mode="player" and talks to groddle/v1/maps/ only.
 * ?draft=<id> is the editor's to read. Otherwise a plain page says why:
 *
 * - groddle_maps_enabled off: no page at all (a 404, like /console/builder/ with the builder off);
 * - signed out: sign in, or make a player (the game's gate, CommunityPages::signInLinks);
 * - signed in but not let in yet (PlayerMaps::letIn: not an administrator, not on
 *   groddle_maps_testers and no report credited with points; or no character): PlayerMaps::NOT_ALLOWED,
 *   which says how to get in; suspended: that the account is suspended.
 *
 * Every answer is no-store and noindex: the page differs by who is reading.
 *
 * /maps/, "Community maps" (plan section 3.1, the start of phase B's public section): every map
 * shared with testers whose owner the gate still allows (BuilderStore::sharedMaps, the rows GET
 * maps/shared answers), as cards drawn here so the page reads without JavaScript, to everyone while
 * groddle_maps_enabled is on: signed in or out, tester or not (Austin 2026-11-29: "Everyone should
 * be able to vote on maps"). The maker stays the testers'. Each card: the map's picture (its `thumb`
 * when there is one; none are stored yet, so a picture drawn from its first street's sky and its
 * title), title, "by <author>" (their profile linked when it is public), "Based on <street>" for a
 * fork, streets, last updated, its up-votes (MapVotes) and Play. A player with a character plays
 * "as <character>" (/play/?mapdraft=<id>&as=online, a visit, scratchpad maps-visit.md) or with a
 * "Fresh character"; anyone else, a guest too, plays with a fresh character (the play bundle and a
 * shared map's art answer guests: play only, a practice copy, nothing saved).
 *
 * The vote button (up only, after playing, one a login): a form that posts to
 * /maps/{id}/vote/ with the page's REST nonce (vote(), below) and comes back to the card, which
 * maps/maps.js takes over to call groddle/v1/maps/{id}/vote in place. Before the reader may vote
 * the count is shown with the reason (sign in, play it first); after voting the card
 * says "You voted", and a second press takes it back. Tabs: New (newest shared first) and Top (most
 * votes, ties newest), ?sort=top. The header points at the maker and the agents' readme (/maps/agents/).
 */
final readonly class MapsPages
{
    public const PATH = '/maps/make/';
    public const LIST_PATH = '/maps/';
    public const LIST_TITLE = 'Community maps';
    public const AGENTS_PATH = '/maps/agents/';
    /** The listing's own stylesheet (the theme's file, keyed by its content). */
    public const STYLESHEET = '/wp-content/themes/groddle/maps/maps.css';
    /** The look of one map's own page (inside()). */
    public const INSIDE_STYLESHEET = '/wp-content/themes/groddle/maps/inside.css';
    public const LIST_COPY = [
        'kicker' => 'Made by players',
        'lead' => 'Streets that players build with the map maker. Play any map in solo, as your own character or a fresh one. Nothing you do on a map is saved.',
        'signedOut' => 'Anyone can play these maps with a fresh character. Sign in to play as your own character and to vote.',
        'empty' => 'No maps shared yet.',
        'make' => 'Make a map',
        'aboutMaker' => 'About the map maker',
        'makeTesters' => PlayerMaps::NOT_ALLOWED,
        'agents' => 'Building with an AI agent? Read the agents\' guide',
        'soon' => 'coming soon',
        'cc0' => 'Every map here is dedicated to the public domain (CC0), with its maker credited on its card.',
        'votes' => 'One up-vote a player for each map and each version of it, after you play it, from level 5 with an account at least 3 days old. Press it again to take your vote back.',
        'fresh' => 'Fresh character',
        'play' => 'Play',
        'inside' => 'See what\'s inside',
        'playFresh' => 'Play with a fresh character. Nothing is saved.',
        'vote' => 'Vote',
        'voted' => 'You voted',
        'voteTitle' => 'Vote for this map',
        'votedTitle' => 'You voted for this map. Press again to take your vote back.',
        'noPicture' => 'No picture yet',
    ];
    /**
     * The listing's filters once players' clothes are open (CommunityClothes; Austin 2026-12-22: "Maybe it should
     * be a unified voting system with filters for maps and clothing"): one page, one vote button, three
     * addresses. While they are closed the page is Community maps alone, as before.
     */
    public const SHOWS = ['all' => ['Everything', '/creations/'], 'maps' => ['Maps', '/maps/'], 'clothes' => ['Clothes', '/clothes/']];
    public const MADE_TITLE = 'Community Creations';
    public const MADE_COPY = [
        'kicker' => 'Made by players',
        'lead' => 'Maps to play and clothes to try on, all made by players. Everyone can look around and vote. Nothing you do here changes your saved game.',
        'signedOut' => 'Anyone can play the maps and try the clothes on. Sign in to use your own character and to vote.',
        'empty' => ['all' => 'Nothing here yet.', 'maps' => 'No maps shared yet.', 'clothes' => 'No clothes on the rail yet.'],
        'cc0' => 'Everything here is dedicated to the public domain (CC0), with its maker credited on its card.',
        'votes' => 'One up-vote a player for each, and for each version of a map, after you have played it or tried it on, from level 5 with an account at least 3 days old. Press it again to take your vote back.',
        'try' => 'Try it on',
        'waiting' => 'Waiting for you',
        'mine' => 'Yours, not up yet',
        'states' => ['waiting' => 'Waiting for a look', 'hidden' => 'Not shown'],
        'voteTitle' => 'Vote for this outfit',
        'votedTitle' => 'You voted for this outfit. Press again to take your vote back.',
        'acts' => ['report' => 'Report', 'withdraw' => 'Take it down', 'allow' => 'Let it in', 'hide' => 'Hide it'],
    ];
    /**
     * The cards that lead to the makers, over the lists of what players made (Austin 2026-12-30: "illustrated cards,
     * side by side"): the list it is for, address, name, words, [the link under it, its words], picture and what it
     * shows. The pictures: spike tools/creations-cards/make.py.
     */
    public const MAKER_CARDS = [
        'clothes' => ['/clothing-maker/', 'Make clothes', 'Draw an outfit or repaint one from the game, watch a character walk in it, then send it in.', [self::GUIDE_PATH, self::GUIDE_LINK], 'make-clothes.webp'],
        'maps' => [self::PATH, 'Make a map', 'Build a street with the game\'s own trees, houses and animals, then share it for everyone to play.', ['/map-maker/', 'About the map maker'], 'make-map.webp'],
    ];
    /** The guidelines for clothes players send in (guide(); Austin 2026-12-28: he approves every piece himself). */
    public const GUIDE_PATH = '/clothes/guidelines/';
    public const GUIDE_TITLE = 'Clothes you send in';
    public const GUIDE_LINK = 'Guidelines for clothes';
    /** What a vote posted without JavaScript came back with (?vote=). */
    public const VOTE_SAID = [
        'voted' => 'Thanks for voting.',
        'back' => 'Your vote is taken back.',
        'not_played' => 'Play the map first, then you can vote on it.',
        'minimum' => 'You can vote once you reach level 5 and your account is 3 days old.',
        'rate' => 'That is a lot of voting at once. Try again in a moment.',
        'signed_out' => 'Sign in to vote.',
        'failed' => 'That didn\'t work. Try again in a moment.',
        'report' => 'Thanks. I will take a look.',
        'withdraw' => 'It is taken down.',
        'allow' => 'It is up.',
        'hide' => 'It is hidden.',
    ];
    /** The sorts: New (newest shared first) and Top (most votes, ties newest). */
    public const SORTS = ['new' => 'New', 'top' => 'Top'];
    /** The vote button's script (takes the form over, calls groddle/v1/maps/{id}/vote in place). */
    public const SCRIPT = '/wp-content/themes/groddle/maps/maps.js';
    public const TITLE = 'Map maker';
    public const COPY = [
        'signedOut' => 'Sign in to make your own maps for Groddle Afternoon.',
        'notAllowed' => PlayerMaps::NOT_ALLOWED,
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

    #[Route(Method::Get, '/maps', policy: new Policy(Access::Public))]
    public function bareList(Request $request): Response
    {
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RouteMiss();
        }
        return Response::redirect(self::LIST_PATH, 301);
    }

    #[Route(Method::Get, self::LIST_PATH, policy: new Policy(Access::Public))]
    public function listing(Request $request): Response
    {
        return $this->show($request, 'maps');
    }

    #[Route(Method::Get, '/{show:creations|clothes}/', policy: new Policy(Access::Public))]
    public function made(Request $request, string $show): Response
    {
        if (!CommunityClothes::enabled($this->minn)) {
            throw new RouteMiss();
        }
        return $this->show($request, $show === 'clothes' ? 'clothes' : 'all');
    }

    #[Route(Method::Get, '/{show:creations|clothes}', policy: new Policy(Access::Public))]
    public function madeBare(Request $request, string $show): Response
    {
        if (!CommunityClothes::enabled($this->minn)) {
            throw new RouteMiss();
        }
        return Response::redirect('/' . $show . '/', 301);
    }

    #[Route(Method::Get, '/clothes/guidelines', policy: new Policy(Access::Public))]
    public function guideBare(Request $request): Response
    {
        if (!CommunityClothes::enabled($this->minn)) {
            throw new RouteMiss();
        }
        return Response::redirect(self::GUIDE_PATH, 301);
    }

    /** The guidelines for clothes: linked from the listing's header and the Clothing maker. */
    #[Route(Method::Get, self::GUIDE_PATH, policy: new Policy(Access::Public))]
    public function guide(Request $request): Response
    {
        if (!CommunityClothes::enabled($this->minn)) {
            throw new RouteMiss();
        }
        return $this->listPage(self::guideBody((new CommunityClothes($this->minn))->review() === 'first'), 'clothes', self::GUIDE_TITLE);
    }

    /**
     * PURE: the guidelines, in Austin's words to a player who has never drawn anything. Who may post is
     * CommunityClothes::NOT_ALLOWED's rule, the terms are the Clothing maker's own tick box (CC0), who may ask
     * is MadeForYou::NOT_ALLOWED's, and $first is the site's own setting: whether a posted piece waits for him.
     */
    public static function guideBody(bool $first): string
    {
        $next = $first
            ? 'It waits until I\'ve looked at it. Then it goes up on <a href="/clothes/">Community Creations</a>, where everyone can try it on and vote.'
            : 'It goes up on <a href="/clothes/">Community Creations</a> straight away, where everyone can try it on and vote. I look at it there, and if it breaks a rule I take it down.';
        return <<<HTML
            <header class="masthead note-head maps-head">
              <div class="wrap">
                <p class="kicker"><a href="/clothes/">Community Creations</a></p>
                <h1>Clothes you send in</h1>
                <p class="lead">You don't need to know how to draw. I look at every piece before it goes in the game, and this is what I look for.</p>
              </div>
            </header>
            <main class="band maps">
              <div class="wrap clothes-guide">
                <h2>What fits the game</h2>
                <ul>
                  <li>Simple, rounded shapes with a few bold details. Your character is small on the screen, so tiny details get lost.</li>
                  <li>Soft light from the top left: a little paler there, a little darker low down.</li>
                  <li>It looks right when it moves. Press Walk, Jump and Climb in the Clothing maker and look for gaps at the elbows and knees. Climb shows the back, so your piece needs one.</li>
                </ul>
                <h2>Make it your own</h2>
                <p>Original work only. No brands, logos, real people, or characters from films or games. A space suit is great. The one from the film isn't. Claude or another helper may draw it with you.</p>
                <p>Keep it friendly for everyone: nothing hateful, sexual or gory.</p>
                <h2>How to send it</h2>
                <ol>
                  <li>Sign in, open the <a href="/clothing-maker/">Clothing maker</a> and stay on Ask Claude. Describe what you want to wear and give the words it makes to Claude.</li>
                  <li>Try the piece on, and ask for changes until you like it.</li>
                  <li>Under Post it for votes, name it, tick the box and press Post it.</li>
                </ol>
                <p>Anyone can make clothes there. Posting is open to players whose reports have helped the game. Send me a report from the game, and once it leads to a change, you're in.</p>
                <p>Testers with over 25 report points can also ask me for one piece. Turn on Made for you in the Testers' Lab, then open your Look.</p>
                <h2>What posting means</h2>
                <p>You give the piece to the public domain (CC0). Other players may wear it freely in the game, and map makers can lend it to visitors. Your name stays on its card.</p>
                <h2>What happens next</h2>
                <p>{$next}</p>
                <p>Votes show me what people like, but I decide what goes in the game.</p>
              </div>
            </main>
            HTML;
    }

    private function show(Request $request, string $show): Response
    {
        [$status] = PlayerMaps::access($this->minn);
        if ($status === 'disabled') {
            throw new RouteMiss();
        }
        $clothes = CommunityClothes::enabled($this->minn);
        [$standing, $user] = MapVotes::viewer($this->minn);
        $now = time();
        $sort = $request->query('sort') === 'top' ? 'top' : 'new';
        $signedOut = $clothes ? self::MADE_COPY['signedOut'] : self::LIST_COPY['signedOut'];
        $note = $standing === 'signed_out'
            ? '<div class="maps-signin"><p class="maps-note" data-maps-note>' . Html::esc($signedOut) . '</p>' . CommunityPages::signInLinks() . '</div>'
            : ($standing === 'suspended' ? '<p class="maps-note" data-maps-note>' . Html::esc(self::COPY['suspended']) . '</p>' : '');
        $said = (string) ($request->query('vote') ?? '');
        $reader = $this->minn->reader;
        $cards = $show === 'clothes' ? [] : $this->cards($standing, $user, $sort);
        $rail = $clothes && $show !== 'maps' ? CommunityClothes::cards($this->minn, $standing, $user) : null;
        if ($rail !== null) {
            $cards = self::together($cards, array_map(self::clothing(...), $rail['live']), $sort);
        }
        $body = self::listBody($cards, [
            'as' => $standing === 'player' ? PlayerMaps::nameOf($this->minn, $user) : '',
            'me' => $user,
            'now' => $now,
            'note' => $note,
            'sort' => $sort,
            'maker' => $status === 'allowed',
            'agents' => MapsAgentsPage::available($this->minn),
            'nonce' => $standing === 'player' && $reader->sessionToken !== '' ? Nonce::create($reader->userId, $reader->sessionToken) : '',
            'said' => isset(self::VOTE_SAID[$said]) ? $said : '',
        ] + ($clothes ? ['show' => $show, 'admin' => $rail['admin'] ?? false, 'waiting' => array_map(self::clothing(...), $rail['waiting'] ?? []), 'yours' => array_map(self::clothing(...), $rail['mine'] ?? [])] : []));
        return $this->listPage($body, $clothes ? $show : null);
    }

    /** PURE: a piece of clothing (CommunityClothes' Item) as a card's data. @param array<string, mixed> $i @return array<string, mixed> */
    public static function clothing(array $i): array
    {
        return ['kind' => 'clothes', 'id' => 'c-' . $i['id'], 'n' => $i['id'], 'title' => $i['name'], 'author' => ['id' => $i['owner'], 'name' => $i['author'], 'slug' => null], 'svg' => $i['svg'], 'pieces' => $i['pieces'], 'state' => $i['state'], 'updatedAt' => $i['at'], 'votes' => $i['votes'], 'mine' => $i['mine']];
    }

    /** PURE: maps and clothes in one list, in the sort's order. @param list<array<string, mixed>> $maps @param list<array<string, mixed>> $clothes @return list<array<string, mixed>> */
    public static function together(array $maps, array $clothes, string $sort): array
    {
        $all = [...$maps, ...$clothes];
        $at = static fn (array $m): int => (int) strtotime((string) ($m['updatedAt'] ?? ''));
        usort($all, static fn (array $a, array $b): int => ($sort === 'top' ? $b['votes'] <=> $a['votes'] : 0) ?: ($at($b) <=> $at($a)));
        return $all;
    }

    /**
     * What is inside one shared map (Austin 2026-12-22: "a similar listing of all that this individual community
     * maps contains ... visually just like that artifact"): its title, maker and Play, drawn here, and under them
     * everything it holds, which the game's own module (public/js/map-inside.js) draws from the bundle the map
     * plays from, so it always says what the map does. ?v= is one of its versions. A map that is not listed
     * (not shared, gone, its maker not allowed) is a 404, as it is not on /maps/ either.
     */
    #[Route(Method::Get, '/maps/{id:m[0-9]+-[a-z0-9]+}/', policy: new Policy(Access::Public))]
    public function inside(Request $request, string $id): Response
    {
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RouteMiss();
        }
        [$standing, $user] = MapVotes::viewer($this->minn);
        $map = null;
        foreach ($this->cards($standing, $user, 'new') as $m) {
            if ($m['id'] === $id) {
                $map = $m;
            }
        }
        $key = AdminBuilderPage::key(StaticRoot::fromSite($this->minn)->dir, 'js/map-inside.js');
        if ($map === null || $key === '') {
            throw new RouteMiss();
        }
        $v = (string) ($request->query('v') ?? '');
        $names = array_column(is_array($map['versions'] ?? null) ? $map['versions'] : [], 'name');
        return $this->listPage(self::insideBody($map, $standing === 'player' ? PlayerMaps::nameOf($this->minn, $user) : '', $user, in_array($v, $names, true) ? $v : ''), null, (string) $map['title'],
            '<link rel="stylesheet" href="' . Html::attr(Extension::keyed(self::INSIDE_STYLESHEET)) . "\" />\n"
            . '<script type="module" src="/js/map-inside.js?v=' . $key . "\"></script>\n");
    }

    #[Route(Method::Get, '/maps/{id:m[0-9]+-[a-z0-9]+}', policy: new Policy(Access::Public))]
    public function insideBare(Request $request, string $id): Response
    {
        return Response::redirect(self::insideUrl($id), 301);
    }

    public static function insideUrl(string $id): string
    {
        return '/maps/' . rawurlencode($id) . '/';
    }

    /** PURE: that page's frame: the map's picture, title, maker, what is in it, Play, and the place its contents are drawn. @param array<string, mixed> $m */
    public static function insideBody(array $m, string $as, int $me, string $v = ''): string
    {
        $c = self::LIST_COPY;
        $id = (string) $m['id'];
        $title = trim((string) ($m['title'] ?? '')) !== '' ? (string) $m['title'] : 'A map';
        $author = is_array($m['author'] ?? null) ? $m['author'] : [];
        $name = trim((string) ($author['name'] ?? '')) !== '' ? (string) $author['name'] : 'a tester';
        $slug = is_string($author['slug'] ?? null) && $author['slug'] !== '' ? $author['slug'] : null;
        $by = $slug !== null ? '<a href="/players/' . Html::attr($slug) . '/">' . Html::esc($name) . '</a>' : Html::esc($name);
        $play = '/play/?mapdraft=' . rawurlencode($id) . ($v === '' ? '' : '&v=' . rawurlencode($v));
        $buttons = $as !== ''
            ? '<a class="cbutton" href="' . Html::attr($play . '&as=online') . '">Play as ' . Html::esc($as) . '</a><a class="cbutton cbutton-quiet" href="' . Html::attr($play) . '">' . Html::esc($c['fresh']) . '</a>'
            : '<a class="cbutton" href="' . Html::attr($play) . '" title="' . Html::attr($c['playFresh']) . '">' . Html::esc($c['play']) . '</a>';
        return '<main class="maps-inside"><header class="in-head">' . self::picture($m, $title)
            . '<div class="wrap"><p class="in-back"><a href="' . Html::attr(self::LIST_PATH . '#map-' . $id) . '">' . Html::esc(self::LIST_TITLE) . '</a></p>'
            . '<h1>' . Html::esc($title) . ($v === '' ? '' : ' <span class="map-chip">v' . Html::esc($v) . '</span>') . '</h1><p class="in-by">by ' . $by . '</p>'
            . (is_array($m['facts'] ?? null) ? MapFacts::row($m['facts'], 'What is in ' . $title) : '')
            . '<div class="in-play">' . $buttons . '</div></div></header>'
            . '<div id="map-inside" data-map="' . Html::attr($id) . '" data-v="' . Html::attr($v) . '"><div class="wrap"><p class="maps-note">Unpacking the map…</p></div></div>'
            . '<noscript><div class="wrap"><p class="maps-note">This page needs JavaScript to draw what is inside.</p></div></noscript></main>';
    }

    /**
     * A vote from a card without JavaScript (maps/maps.js calls groddle/v1/maps/{id}/vote instead):
     * do=up votes, do=back takes it back, as the reader (never the form), with the page's REST
     * nonce; then back to the card with what happened (?vote=, VOTE_SAID). The rules are MapVotes'.
     */
    #[Route(Method::Post, '/maps/{id:[a-z0-9-]+}/vote/', policy: new Policy(Access::Public))]
    public function vote(Request $request, string $id): Response
    {
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RouteMiss();
        }
        $form = $request->json();
        $sort = ($form['sort'] ?? '') === 'top' ? 'top' : 'new';
        $reader = $this->minn->reader;
        $nonce = is_string($form['_wpnonce'] ?? null) ? $form['_wpnonce'] : '';
        $said = 'signed_out';
        if ($reader->userId > 0) {
            $said = 'failed';
            if ($nonce !== '' && $reader->sessionToken !== '' && Nonce::verify($nonce, $reader->userId, $reader->sessionToken)) {
                [$standing, $user] = MapVotes::viewer($this->minn);
                $up = ($form['do'] ?? 'up') !== 'back';
                try {
                    MapVotes::change($this->minn, $id, $up, $standing, $user, version: is_string($form['v'] ?? null) ? $form['v'] : '');
                    $said = $up ? 'voted' : 'back';
                } catch (RestError $e) {
                    $said = match ($e->errorCode) {
                        'maps_vote_not_played' => 'not_played',
                        'maps_vote_minimum' => 'minimum',
                        'maps_rate' => 'rate',
                        'rest_not_logged_in' => 'signed_out',
                        default => 'failed',
                    };
                }
            }
        }
        return Response::redirect(self::listUrl($sort, ['vote' => $said], (string) ($form['show'] ?? '')) . '#map-' . preg_replace('/[^a-z0-9-]/', '', $id), 303);
    }

    /** A clothes card's own buttons (CommunityClothes::act), as the reader, with the page's nonce; then back to the page. */
    #[Route(Method::Post, '/clothes/{id:[0-9]{1,18}}/{act:report|withdraw|allow|hide}/', policy: new Policy(Access::Public))]
    public function clothes(Request $request, string $id, string $act): Response
    {
        if (!CommunityClothes::enabled($this->minn)) {
            throw new RouteMiss();
        }
        $form = $request->json();
        $reader = $this->minn->reader;
        $nonce = is_string($form['_wpnonce'] ?? null) ? $form['_wpnonce'] : '';
        [$standing, $user] = MapVotes::viewer($this->minn);
        $said = 'signed_out';
        if ($standing === 'player' && $nonce !== '' && $reader->sessionToken !== '' && Nonce::verify($nonce, $reader->userId, $reader->sessionToken)) {
            try {
                (new CommunityClothes($this->minn))->act((int) $id, $act, $user);
                $said = $act;
            } catch (RestError) {
                $said = 'failed';
            }
        }
        return Response::redirect(self::listUrl(($form['sort'] ?? '') === 'top' ? 'top' : 'new', ['vote' => $said], (string) ($form['show'] ?? 'clothes')), 303);
    }

    /** PURE: the listing's address for a sort and a filter (SHOWS), with more query ($more). @param array<string, string> $more */
    /** The makers' cards for a list (MAKER_CARDS): both over everything, its own over one. $note: who the map maker is open to, when not to the reader. */
    private static function makerCards(string $show, bool $note): string
    {
        $cards = '';
        foreach (self::MAKER_CARDS as $kind => [$href, $name, $about, [$moreHref, $more], $picture]) {
            if ($show !== 'all' && $show !== $kind) {
                continue;
            }
            $cards .= '<article class="maps-maker" data-maker="' . $kind . '"><img class="maps-maker-pic" src="' . Html::attr(Extension::keyed('/wp-content/themes/groddle/maps/' . $picture)) . '" width="1120" height="480" alt="" decoding="async" />'
                . '<div class="maps-maker-body"><h2 class="maps-maker-name"><a href="' . Html::attr($href) . '">' . Html::esc($name) . '</a></h2><p>' . Html::esc($about) . '</p><p class="maps-maker-more"><a href="' . Html::attr($moreHref) . '">' . Html::esc($more) . '</a></p></div></article>';
        }
        $under = $show === 'clothes' ? '' : '<p class="maps-makers-note">' . ($note ? Html::esc(self::LIST_COPY['makeTesters']) . ' ' : '') . '<a class="maps-agents" href="' . self::AGENTS_PATH . '">' . Html::esc(self::LIST_COPY['agents']) . '</a></p>';
        return '    <div class="maps-makers">' . $cards . '</div>' . $under;
    }

    public static function listUrl(string $sort, array $more = [], string $show = 'maps'): string
    {
        $q = ($sort === 'top' ? ['sort' => 'top'] : []) + $more;
        return (self::SHOWS[$show][1] ?? self::LIST_PATH) . ($q === [] ? '' : '?' . http_build_query($q));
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

    /**
     * The listed maps as cards' data, newest shared first (or most votes first for top): GET
     * maps/shared's rows (owners the gate allows), with each street count, the first street's sky,
     * the author's profile slug when their profile is public (level Profiles::LISTED_LEVEL or
     * more), the votes and the reader's own side of them (MapVotes::mine).
     *
     * @return list<array<string, mixed>>
     */
    private function cards(string $standing, int $user, string $sort): array
    {
        $db = $this->minn->db;
        $rows = PlayerMaps::listedRows($this->minn, (new BuilderStore($db))->sharedMaps(PlayerMaps::MAX_SHARED));
        $ids = array_values(array_unique(array_column($rows, 'owner')));
        $names = (new Characters($db))->namesOf($ids);
        $listed = [];
        if ($ids !== []) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            foreach ($db->rows('SELECT user_id, level FROM ' . $db->table(MultiplayerSave::TABLE) . " WHERE user_id IN ({$marks})", $ids) as $l) {
                if ((int) $l['level'] >= Profiles::LISTED_LEVEL) {
                    $listed[(int) $l['user_id']] = true;
                }
            }
        }
        $slugs = $listed === [] ? [] : Profiles::slugs($db);
        $votes = MapVotes::counts($db, array_column($rows, 'id'));
        $versions = MapVotes::withVotes($db, array_column($rows, 'versions', 'id'));
        $owners = array_column($rows, 'owner', 'id');
        $mine = MapVotes::mine($db, $owners, $standing, $user, array_map(MapVotes::at(...), $versions));
        foreach (MapVotes::mineByVersion($db, $owners, $versions, $standing, $user) as $id => $each) {
            $versions[$id] = array_map(static fn (array $v): array => $v + ['mine' => $each[$v['n']] ?? null], $versions[$id]);
        }
        $out = [];
        foreach ($rows as $r) {
            $owner = (int) $r['owner'];
            $out[] = [
                'id' => $r['id'],
                'title' => $r['title'],
                'author' => ['id' => $owner, 'name' => $names[$owner] ?? '', 'slug' => isset($listed[$owner]) ? ($slugs[$owner] ?? null) : null],
                'basedOn' => $r['basedOn'],
                'streets' => count($r['streets']),
                'updatedAt' => $r['updatedAt'],
                'sky' => $r['sky'] ?? null,
                'thumb' => $r['cover'] ?? null,
                'votes' => $votes[$r['id']] ?? 0,
                'mine' => $mine[$r['id']] ?? null,
                'facts' => $r['facts'] ?? [],
            ] + (isset($r['versions']) ? ['versions' => $versions[$r['id']] ?? $r['versions']] : []);
        }
        return $sort === 'top' ? PlayerMaps::topFirst($out) : $out;
    }

    /**
     * PURE: the listing's masthead and main: the header (what Community maps are, the maker, the
     * agents' guide), $o['note'] (a line for a guest or a suspended reader), what a vote without
     * JavaScript came back with, then the tabs and cards.
     * $o: as (the reader's character name, '' plays fresh only), me (their user id), now, note
     * (HTML), sort (new|top), maker (the reader may use the maker: no "testers only" line), agents
     * (the agents' readme is served: no "coming soon"), nonce (the reader's REST nonce: the vote
     * buttons post with it; '' draws no button), said (a VOTE_SAID key).
     *
     * @param list<array<string, mixed>> $maps
     * @param array{as?: string, me?: int, now?: int, note?: string, sort?: string, maker?: bool, agents?: bool, nonce?: string, said?: string} $o
     */
    public static function listBody(array $maps, array $o = []): string
    {
        $c = self::LIST_COPY;
        $show = isset(self::SHOWS[$o['show'] ?? '']) ? (string) $o['show'] : null;
        $m2 = self::MADE_COPY;
        $now = (int) ($o['now'] ?? time());
        $note = (string) ($o['note'] ?? '');
        $sort = ($o['sort'] ?? 'new') === 'top' ? 'top' : 'new';
        $tabs = '';
        foreach (self::SORTS as $key => $label) {
            $tabs .= $key === $sort
                ? '<span class="maps-tab" aria-current="page">' . $label . '</span>'
                : '<a class="maps-tab" href="' . Html::attr(self::listUrl($key, [], $show ?? 'maps')) . '">' . $label . '</a>';
        }
        $filters = '';
        foreach ($show === null ? [] : self::SHOWS as $key => [$label]) {
            $filters .= $key === $show
                ? '<span class="maps-tab" aria-current="page">' . $label . '</span>'
                : '<a class="maps-tab" href="' . Html::attr(self::listUrl($sort, [], $key)) . '">' . $label . '</a>';
        }
        $maker = !empty($o['maker']) ? '' : '<span class="maps-make-who">' . Html::esc($c['makeTesters']) . '</span>';
        $head = '<header class="masthead note-head maps-head">' . "\n  <div class=\"wrap\">\n"
            . '    <p class="kicker">' . Html::esc($c['kicker']) . "</p>\n"
            . '    <h1>' . Html::esc(self::LIST_TITLE) . "</h1>\n"
            . '    <p class="lead">' . Html::esc($c['lead']) . "</p>\n"
            . '    <p class="maps-links"><span class="maps-make-line"><a class="maps-make" href="' . self::PATH . '">' . Html::esc($c['make']) . '</a><a class="maps-agents" href="/map-maker/">' . Html::esc($c['aboutMaker']) . '</a>' . $maker . '</span>'
            . '<span class="maps-agents-line"><a class="maps-agents" href="' . self::AGENTS_PATH . '">' . Html::esc($c['agents']) . '</a>' . (empty($o['agents']) ? ' <span class="maps-soon">(' . Html::esc($c['soon']) . ')</span>' : '') . "</span></p>\n"
            . "  </div>\n</header>\n";
        if ($show !== null) {
            $head = '<header class="masthead note-head maps-head">' . "\n  <div class=\"wrap\">\n"
                . '    <p class="kicker">' . Html::esc($m2['kicker']) . "</p>\n"
                . '    <h1>' . Html::esc(self::MADE_TITLE) . "</h1>\n"
                . '    <p class="lead">' . Html::esc($m2['lead']) . "</p>\n"
                . self::makerCards($show, empty($o['maker'])) . "\n"
                . "  </div>\n</header>\n";
        }
        $main = "<main class=\"band maps\">\n  <div class=\"wrap\">\n";
        if ($note !== '') {
            $main .= '    ' . $note . "\n";
        }
        $said = (string) ($o['said'] ?? '');
        if (isset(self::VOTE_SAID[$said])) {
            $main .= '    <p class="maps-said" role="status" data-maps-said="' . Html::attr($said) . '">' . Html::esc(self::VOTE_SAID[$said]) . "</p>\n";
        }
        $count = count($maps) === 1 ? '1 map' : number_format(count($maps)) . ' maps';
        if ($show !== null) {
            $n = count(array_filter($maps, static fn (array $m): bool => ($m['kind'] ?? '') === 'clothes'));
            $count = implode(', ', array_filter([$show === 'clothes' ? '' : (count($maps) - $n === 1 ? '1 map' : number_format(count($maps) - $n) . ' maps'), $show === 'maps' ? '' : ($n === 1 ? '1 outfit' : number_format($n) . ' outfits')]));
            foreach (['waiting', 'yours'] as $k) {
                $aside = '';
                foreach ($o[$k] ?? [] as $m) {
                    $aside .= self::card($m, (string) ($o['as'] ?? ''), (int) ($o['me'] ?? 0), $now, ['nonce' => (string) ($o['nonce'] ?? ''), 'sort' => $sort, 'show' => $show, 'admin' => !empty($o['admin'])]);
                }
                if ($aside !== '') {
                    $main .= '    <section class="maps-aside"><h2>' . Html::esc($m2[$k === 'waiting' ? 'waiting' : 'mine']) . "</h2>\n    <ul class=\"maps-grid\">{$aside}\n    </ul></section>\n";
                }
            }
            $filters = '<nav class="maps-tabs maps-filters" aria-label="Show">' . $filters . '</nav>';
        }
        $main .= '    <div class="maps-bar">' . $filters . '<nav class="maps-tabs" aria-label="' . ($show === null ? 'Sort maps' : 'Sort') . '">' . $tabs . '</nav><p class="maps-count">' . $count . "</p></div>\n";
        if ($maps === []) {
            $main .= '    <p class="maps-empty">' . Html::esc($show === null ? $c['empty'] : $m2['empty'][$show]) . "</p>\n";
        } else {
            $items = '';
            foreach ($maps as $m) {
                $items .= self::card($m, (string) ($o['as'] ?? ''), (int) ($o['me'] ?? 0), $now, ['nonce' => (string) ($o['nonce'] ?? ''), 'sort' => $sort] + ($show === null ? [] : ['show' => $show, 'admin' => !empty($o['admin'])]));
            }
            $main .= "    <ul class=\"maps-grid\">{$items}\n    </ul>\n";
        }
        $foot = $show === null ? $c : $m2;
        $main .= '    <p class="maps-foot">' . Html::esc($foot['cc0']) . ' ' . Html::esc($foot['votes']) . "</p>\n";
        return $head . $main . "  </div>\n</main>";
    }

    /**
     * PURE: one map's card. $m: id, title, author {id, name, slug?}, basedOn {name}|null, streets
     * (a count or the list), facts (MapFacts, its row of labels), updatedAt (ISO), sky {top, bottom}|null, thumb (a picture's address)|null,
     * versions (MapVersions::of, left out for a map with none: Play opens the main one, the others are
     * links under it), votes, mine (MapVotes' Mine for the reader, or null), sample (a made-up card in a preview: a
     * "Sample" chip). $as: the reader's character name ('' plays a fresh character only); $me: the
     * reader's user id; $o: nonce (the vote form's; '' draws no button), sort (the form comes back to it).
     *
     * @param array<string, mixed> $m
     * @param array{nonce?: string, sort?: string} $o
     */
    public static function card(array $m, string $as, int $me, int $now, array $o = []): string
    {
        $c = self::LIST_COPY;
        $id = (string) $m['id'];
        $title = trim((string) ($m['title'] ?? '')) !== '' ? (string) $m['title'] : 'A map';
        $hid = 'map-' . preg_replace('/[^a-z0-9-]/', '', $id);
        $author = is_array($m['author'] ?? null) ? $m['author'] : [];
        $name = trim((string) ($author['name'] ?? '')) !== '' ? (string) $author['name'] : 'a tester';
        $slug = is_string($author['slug'] ?? null) && $author['slug'] !== '' ? $author['slug'] : null;
        $mine = $me > 0 && ((int) ($author['id'] ?? 0) === $me || !empty($m['mine']['own']));
        $by = $slug !== null ? '<a href="/players/' . Html::attr($slug) . '/">' . Html::esc($name) . '</a>' : Html::esc($name);
        $based = is_array($m['basedOn'] ?? null) && trim((string) ($m['basedOn']['name'] ?? '')) !== '' ? (string) $m['basedOn']['name'] : '';
        $n = is_array($m['streets'] ?? null) ? count($m['streets']) : (int) ($m['streets'] ?? 0);
        $at = is_string($m['updatedAt'] ?? null) ? strtotime($m['updatedAt']) : false;
        $facts = [];
        // What is in it, as its own row (MapFacts); a card drawn without the counts says its streets as it always did.
        $stats = is_array($m['facts'] ?? null) ? MapFacts::row($m['facts'], 'What is in ' . $title) : '';
        if ($n > 0 && $stats === '') {
            $facts[] = $n === 1 ? '1 street' : $n . ' streets';
        }
        if ($at !== false) {
            $facts[] = 'Updated ' . CommunityPages::time($at, $now);
        }
        if (($m['kind'] ?? '') === 'clothes') {
            return self::clothesCard($m, $hid, $title, $by . ($mine ? ' <span class="map-you">(you)</span>' : ''), $mine, $at === false ? '' : CommunityPages::time($at, $now), $o);
        }
        $play = '/play/?mapdraft=' . rawurlencode($id);
        $buttons = $as !== ''
            ? '<a class="map-play-as" href="' . Html::attr($play . '&as=online') . '" data-map-play="online">Play as ' . Html::esc($as) . '</a>'
                . '<a class="map-play-fresh" href="' . Html::attr($play) . '" data-map-play="fresh">' . Html::esc($c['fresh']) . '</a>'
            : '<a class="map-play-as" href="' . Html::attr($play) . '" data-map-play="fresh" title="' . Html::attr($c['playFresh']) . '">' . Html::esc($c['play']) . '<span class="maps-sr"> (' . Html::esc($c['fresh']) . ')</span></a>';
        return "\n      <li class=\"map-card\"><article class=\"map-card-in\" id=\"{$hid}\" aria-labelledby=\"{$hid}-title\">"
            . self::picture($m, $title)
            . '<div class="map-body">'
            . '<h2 class="map-title" id="' . $hid . '-title">' . Html::esc($title) . (!empty($m['sample']) ? ' <span class="map-chip">Sample</span>' : '') . '</h2>'
            . '<p class="map-by">by ' . $by . ($mine ? ' <span class="map-you">(you)</span>' : '') . '</p>'
            . ($based !== '' ? '<p class="map-based">Based on <span>' . Html::esc($based) . '</span></p>' : '')
            . $stats
            . '<div class="map-meta"><p class="map-facts">' . implode('<span aria-hidden="true"> · </span>', $facts) . '</p>'
            . self::voteControl($m, (string) ($o['nonce'] ?? ''), ($o['sort'] ?? 'new') === 'top' ? 'top' : 'new', (string) ($o['show'] ?? '')) . '</div>'
            . self::voteWhy($m)
            . '<div class="map-play">' . $buttons . '</div>'
            . '<p class="map-inside-link"><a href="' . Html::attr(self::insideUrl($id)) . '">' . Html::esc($c['inside']) . '<span class="maps-sr"> ' . Html::esc($title) . '</span></a></p>'
            . self::versionLinks(is_array($m['versions'] ?? null) ? $m['versions'] : [], $title, $play . ($as !== '' ? '&as=online' : ''), static fn (array $v): string => self::voteControl(['id' => $id, 'version' => $v['name']] + $v, (string) ($o['nonce'] ?? ''), ($o['sort'] ?? 'new') === 'top' ? 'top' : 'new', (string) ($o['show'] ?? '')))
            . '</div></article></li>';
    }

    /**
     * PURE: a map's versions on its card, when it has more than one: what Play opens, then the others,
     * each a plain link that plays it. $versions: MapVersions::of's list, newest first.
     *
     * @param list<array{n: int, name: string, note: string, main: bool, newest: bool}> $versions
     * @param ?\Closure(array<string, mixed>): string $vote draws a version's vote button (voteControl); null shows the count alone
     */
    public static function versionLinks(array $versions, string $title, string $play, ?\Closure $vote = null): string
    {
        if (count($versions) < 2) {
            return '';
        }
        $items = '';
        foreach ($versions as $v) {
            $name = 'v' . Html::esc($v['name']) . ($v['newest'] ? ', newest' : '');
            $note = $v['note'] === '' ? '' : '<span class="map-version-note">' . Html::esc($v['note']) . '</span>';
            // Its own votes, with a button of its own; the card's number is the map's, over all of them.
            if (isset($v['votes'])) {
                $note = ($vote === null ? '<span class="map-version-votes">' . ($v['votes'] === 1 ? '1 vote' : number_format((int) $v['votes']) . ' votes') . '</span>' : $vote($v)) . $note;
            }
            // The main one's are the card's own row, above.
            $what = $v['main'] ? '' : implode(', ', MapFacts::words($v['facts'] ?? []));
            $note .= $what === '' ? '' : '<span class="map-version-facts">' . Html::esc($what) . '</span>';
            $items .= $v['main']
                ? '<li class="map-version map-version-main" data-map-version-main="' . Html::attr($v['name']) . '"><span class="map-version-n">' . $name . '</span><span class="map-version-what"><span class="map-version-is">Play opens this one</span>' . $note . '</span></li>'
                : '<li class="map-version"><a class="map-version-n" href="' . Html::attr($play . '&v=' . $v['name']) . '" data-map-version="' . Html::attr($v['name']) . '">Play ' . $name . '<span class="maps-sr"> of ' . Html::esc($title) . '</span></a><span class="map-version-what">' . $note . '</span></li>';
        }
        return '<ul class="map-versions" aria-label="' . Html::attr('Versions of ' . $title) . '">' . $items . '</ul>';
    }

    /**
     * PURE: a card of clothes (card(), kind clothes): the drawing itself, which clothing-maker/cards.js swaps for
     * the reader's own Glitchen wearing it, what it is made of, the same votes as a map's, and Try it on.
     *
     * @param array<string, mixed> $m
     * @param array{nonce?: string, sort?: string, show?: string, admin?: bool} $o
     */
    private static function clothesCard(array $m, string $hid, string $title, string $by, bool $mine, string $when, array $o): string
    {
        $c = self::MADE_COPY;
        $n = (int) $m['n'];
        $live = ($m['state'] ?? 'live') === 'live';
        $nonce = (string) ($o['nonce'] ?? '');
        $sort = ($o['sort'] ?? 'new') === 'top' ? 'top' : 'new';
        $show = (string) ($o['show'] ?? 'clothes');
        $acts = array_keys(array_filter(['allow' => !empty($o['admin']) && !$live, 'hide' => !empty($o['admin']) && ($m['state'] ?? '') !== 'hidden', 'withdraw' => $mine && ($m['state'] ?? '') !== 'hidden', 'report' => !$mine && $live && empty($o['admin'])]));
        $forms = '';
        foreach ($nonce === '' ? [] : $acts as $act) {
            $forms .= '<form method="post" action="/clothes/' . $n . '/' . $act . '/"><input type="hidden" name="_wpnonce" value="' . Html::attr($nonce) . '" /><input type="hidden" name="sort" value="' . $sort . '" /><input type="hidden" name="show" value="' . Html::attr($show) . '" />'
                . '<button type="submit" class="map-act" aria-label="' . Html::attr($c['acts'][$act] . ': ' . $title) . '">' . Html::esc($c['acts'][$act]) . '</button></form>';
        }
        $facts = implode(', ', array_map('strval', (array) ($m['pieces'] ?? [])));
        return "\n      <li class=\"map-card clothes-card\"><article class=\"map-card-in\" id=\"{$hid}\" aria-labelledby=\"{$hid}-title\">"
            . '<div class="map-pic clothes-pic"><img data-outfit src="data:image/svg+xml;charset=utf-8,' . rawurlencode((string) $m['svg']) . '" width="640" height="493" alt="' . Html::attr($title . ', from the front and the back') . '" decoding="async" /></div>'
            . '<div class="map-body">'
            . '<h2 class="map-title" id="' . $hid . '-title">' . Html::esc($title) . ($live ? '' : ' <span class="map-chip">' . Html::esc($c['states'][$m['state']] ?? '') . '</span>') . '</h2>'
            . '<p class="map-by">by ' . $by . '</p>'
            . '<div class="map-meta"><p class="map-facts">' . Html::esc(ucfirst($facts)) . ($when === '' ? '' : '<span aria-hidden="true"> · </span>' . $when) . '</p>'
            . ($live ? self::voteControl($m, $nonce, $sort, $show) : '') . '</div>'
            . ($live ? self::voteWhy($m) : '')
            . '<div class="map-play"><a class="map-play-as" href="/clothing-maker/?wear=' . $n . '">' . Html::esc($c['try']) . '</a></div>'
            . ($forms === '' ? '' : '<div class="map-acts">' . $forms . '</div>')
            . '</div></article></li>';
    }

    /**
     * PURE: the words under a card's votes when the reader is below the minimum to vote or has not
     * played the map yet (MapVotes::WHY, Austin's words), else ''.
     *
     * @param array<string, mixed> $m
     */
    public static function voteWhy(array $m): string
    {
        $why = is_array($m['mine'] ?? null) && empty($m['mine']['voted']) ? (string) ($m['mine']['why'] ?? '') : '';
        return in_array($why, ['level_new', 'level', 'new', 'not_played'], true)
            ? '<p class="map-vote-why" data-map-vote-why="' . Html::attr($why) . '">' . Html::esc(MapVotes::words((string) ($m['id'] ?? ''), $why)) . '</p>'
            : '';
    }

    /**
     * PURE: a card's votes: the count, and for a reader who may vote (or has) a button, a form
     * posting to vote() that maps/maps.js takes over; otherwise the count with the reason
     * (MapVotes::WHY). A cast vote reads "You voted" and takes it back on a second press. With 'version' it is
     * that version's own button (versionLinks), and its form says which.
     *
     * @param array<string, mixed> $m
     */
    public static function voteControl(array $m, string $nonce, string $sort, string $show = ''): string
    {
        $c = (($m['kind'] ?? '') === 'clothes' ? ['voteTitle' => self::MADE_COPY['voteTitle'], 'votedTitle' => self::MADE_COPY['votedTitle']] : []) + self::LIST_COPY;
        $v = (string) ($m['version'] ?? '');
        $v === '' || $c = ['voteTitle' => "Vote for v{$v}", 'votedTitle' => "You voted for v{$v}. Press again to take your vote back."] + $c;
        $of = $v === '' ? '' : ' for v' . Html::esc($v);
        $id = (string) $m['id'];
        $votes = max(0, (int) ($m['votes'] ?? 0));
        $mine = is_array($m['mine'] ?? null) ? $m['mine'] : null;
        $voted = (bool) ($mine['voted'] ?? false);
        $words = $votes === 1 ? '1 up-vote' : number_format($votes) . ' up-votes';
        if ($mine !== null && $nonce !== '' && ($voted || !empty($mine['canVote']))) {
            return '<form class="map-vote' . ($v === '' ? '' : ' map-vote-of') . '" method="post" action="/maps/' . Html::attr(rawurlencode($id)) . '/vote/" data-map-vote data-map-id="' . Html::attr($id) . '"' . ($v === '' ? '' : ' data-map-v="' . Html::attr($v) . '"')
                . ' data-label-vote="' . Html::attr($c['vote']) . '" data-label-voted="' . Html::attr($c['voted']) . '" data-title-vote="' . Html::attr($c['voteTitle']) . '" data-title-voted="' . Html::attr($c['votedTitle']) . '">'
                . '<input type="hidden" name="_wpnonce" value="' . Html::attr($nonce) . '" />'
                . '<input type="hidden" name="do" value="' . ($voted ? 'back' : 'up') . '" />'
                . ($v === '' ? '' : '<input type="hidden" name="v" value="' . Html::attr($v) . '" />')
                . '<input type="hidden" name="sort" value="' . $sort . '" />' . ($show === '' ? '' : '<input type="hidden" name="show" value="' . Html::attr($show) . '" />')
                . '<button type="submit" class="map-votes map-vote-btn" aria-pressed="' . ($voted ? 'true' : 'false') . '" title="' . Html::attr($voted ? $c['votedTitle'] : $c['voteTitle']) . '">'
                . self::ICON_UP . '<span class="map-vote-n" aria-hidden="true">' . number_format($votes) . '</span>'
                . '<span class="map-vote-word">' . Html::esc($voted ? $c['voted'] : $c['vote']) . '</span>'
                . '<span class="maps-sr map-vote-sr">, ' . $words . $of . '</span></button>'
                . '<span class="map-vote-note maps-sr" role="status"></span></form>';
        }
        $why = (string) ($mine['why'] ?? 'signed_out');
        $reason = $voted ? $c['voted'] : MapVotes::words($id, $why);
        return '<span class="map-votes' . ($v === '' ? '' : ' map-votes-of') . ($voted ? ' map-votes-voted' : '') . '" data-map-votes="' . Html::attr($voted ? 'voted' : $why) . '" title="' . Html::attr($reason) . '">' . self::ICON_UP
            . '<span class="map-vote-n" aria-hidden="true">' . number_format($votes) . '</span>' . ($voted ? '<span class="map-vote-word">' . Html::esc($c['voted']) . '</span>' : '')
            . '<span class="maps-sr">' . $words . $of . '. ' . Html::esc($reason) . '</span></span>';
    }

    /**
     * PURE: a card's picture: its own cover when its maker uploaded one (BuilderStore::cover, 640 x 272 or that shape), else one drawn
     * here: its sky's two colours, two rows of hills shaped by its id, and its title.
     *
     * @param array<string, mixed> $m
     */
    public static function picture(array $m, string $title): string
    {
        $thumb = is_string($m['thumb'] ?? null) && $m['thumb'] !== '' ? $m['thumb'] : null;
        if ($thumb !== null) {
            return '<div class="map-pic"><img src="' . Html::attr($thumb) . '" width="640" height="272" alt="" loading="lazy" decoding="async" /></div>';
        }
        $hex = static fn (mixed $v): ?string => is_string($v) && preg_match('/^#?([0-9a-f]{6})$/i', $v, $mm) === 1 ? '#' . strtolower($mm[1]) : null;
        $sky = is_array($m['sky'] ?? null) ? $m['sky'] : [];
        $top = $hex($sky['top'] ?? null);
        $bottom = $hex($sky['bottom'] ?? null);
        $style = $top !== null && $bottom !== null ? ' style="--map-sky-top:' . $top . ';--map-sky-bottom:' . $bottom . '"' : '';
        // A pale sky (most of the meadows) takes a dark title, so it stays readable.
        $light = $top !== null && $bottom !== null && (self::lightness($top) + self::lightness($bottom)) / 2 > 0.62;
        $seed = crc32((string) ($m['id'] ?? $title));
        return '<div class="map-pic map-pic-drawn' . ($light ? ' map-pic-light' : '') . '"' . $style . ' role="img" aria-label="' . Html::attr(self::LIST_COPY['noPicture']) . '">'
            . '<svg class="map-hills" viewBox="0 0 640 272" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
            . '<path class="map-hills-far" d="' . self::hills($seed, 150, 46) . '"/>'
            . '<path class="map-hills-near" d="' . self::hills($seed >> 7, 196, 34) . '"/></svg>'
            . '<span class="map-pic-title" aria-hidden="true">' . Html::esc($title) . '</span></div>';
    }

    /** PURE: a #rrggbb colour's relative lightness, 0 (black) to 1 (white). */
    public static function lightness(string $hex): float
    {
        [$r, $g, $b] = array_map(static fn (string $h): float => hexdec($h) / 255, str_split(ltrim($hex, '#'), 2));
        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** PURE: a row of soft hills across the 640 x 272 picture, around height $base, from $seed. */
    public static function hills(int $seed, int $base, int $rise): string
    {
        $points = [];
        for ($i = 0; $i <= 5; $i++) {
            $points[] = [$i * 128, $base - (($seed >> ($i * 3)) & 7) * $rise / 7];
        }
        $d = 'M0 272L0 ' . round($points[0][1]);
        for ($i = 1; $i < count($points); $i++) {
            [$x0, $y0] = $points[$i - 1];
            [$x1, $y1] = $points[$i];
            $mid = ($x0 + $x1) / 2;
            $d .= 'C' . round($mid) . ' ' . round($y0) . ' ' . round($mid) . ' ' . round($y1) . ' ' . round($x1) . ' ' . round($y1);
        }
        return $d . 'L640 272Z';
    }

    private const ICON_UP = '<svg class="map-votes-icon" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M8 3.2 13.4 10H9.8v3.4H6.2V10H2.6z" fill="currentColor"/></svg>';

    /** The listing in the site's look (PlayerPages' frame: header, the page, the footer). */
    private function listPage(string $body, ?string $show = null, ?string $title = null, string $more = ''): Response
    {
        $path = $show === null ? self::LIST_PATH : self::SHOWS[$show][1];
        // The reader's own Glitchen in the clothes (the game's module, keyed by its bytes as the editor is).
        $root = StaticRoot::fromSite($this->minn)->dir;
        $cards = $show === null || $show === 'maps' || $title === self::GUIDE_TITLE ? '' : AdminBuilderPage::key($root, 'clothing-maker/cards.js');
        $footer = (string) preg_replace('/<!--.*?-->\s*/s', '', (string) @file_get_contents(dirname(__DIR__) . '/parts/footer.html'));
        $html = self::listDocument(
            SiteNav::nav(SiteNav::links($this->minn, 0), $path, SiteNav::badges($this->minn)),
            $body,
            trim($footer),
            Extension::head() . '<link rel="stylesheet" href="' . Html::attr(Extension::keyed(self::STYLESHEET)) . "\" />\n"
                . '<script src="' . Html::attr(Extension::keyed(self::SCRIPT)) . "\" defer></script>\n"
                . ($cards === '' ? '' : '<script type="module" src="/clothing-maker/cards.js?v=' . $cards . "\"></script>\n") . $more,
            $title ?? ($show === null ? self::LIST_TITLE : self::MADE_TITLE)
        );
        return Response::html($this->minn->frontBar($html))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** PURE: the whole listing document around its parts (a static preview draws it too). */
    public static function listDocument(string $nav, string $body, string $footer, string $head, string $title = self::LIST_TITLE): string
    {
        return "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . "<meta name=\"robots\" content=\"noindex\" />\n"
            . '<title>' . Html::esc($title) . " &#8211; Groddle Afternoon</title>\n"
            . '<meta name="description" content="' . ($title === self::LIST_TITLE ? 'Maps made by Groddle Afternoon players, to play in solo.' : 'Maps and clothes made by Groddle Afternoon players.') . '" />' . "\n"
            . $head
            . "</head>\n<body class=\"notes maps-page\">\n"
            . $nav . "\n" . $body . "\n" . $footer . "\n</body>\n</html>\n";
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
