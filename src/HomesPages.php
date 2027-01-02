<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;

/**
 * The Homes page (/homes/; Austin 2026-11-29): every home in multiplayer drawn as a map, so visitors
 * see how full the game is. Each Quarter is its blocks as strips of lots along the road, each lot's
 * boundary drawn as on a plot map, claimed or for sale, with the lot's house where it is claimed
 * (the owner's own house as the game draws it where the lot shows their name, HouseArt; the lot's own
 * house for a hidden name, Austin 2026-12-03, or where the lot's house is the owner's house style); each reopened
 * tower is a building of its floors, each floor's eight doors taken or free, with "5 of 8", and a
 * taken door its owner's name where they show it (2026-12-01); Doon Way Treehouses (ours, Austin
 * 2026-12-06; three blocks since 2026-12-07) is a strip of each block's lots like a Quarter block, a held one
 * its owner's name where they show it for their treehouse, one nobody holds for sale with its price (Austin
 * 2026-12-07: every treehouse nobody holds is for sale, no daily limit). At the top: lots and apartments
 * claimed of all, per quarter and tower, as figures and bars. HomesMap holds the data and the
 * privacy rules (names only as their owners chose, the same rule for lots and apartments).
 *
 * /homes/admin/ is the same page for administrators (manage_options) with their part on top: each
 * area's share marked at HomesMap::FULL_AT, claims a day over HomesMap::DAYS days, a plain "time to
 * open more?" note per area and the towers not reopened yet. Signed out it asks to sign in; anyone
 * else gets the plain refusal (AdminConsolePage::refused). Never an email, an IP or a user id.
 *
 * Model homes (own-a-model-home, ours, Austin 2026-12-26) come first: their two blocks as strips, large and medium, each
 * house as its lot draws it in full colour, with its price or its owner by the same rule as a lot. A sentence under the
 * page's first words says what they are. HomesMap::withPreview adds the ones not open yet, on Austin's local site only.
 *
 * A floor kept for something new (Austin 2026-12-12: Sabudana Drama Towers' floor 1, a coffee shop to come;
 * HomesMap's part `soon`) is drawn "Floor 1" with "Coming soon" where its count and price would be, its doors
 * greyed (not the For sale dashes, no price, no title; screen readers hear "coming soon"), with no bar: it
 * counts in no total.
 *
 * Drawn whole on the server in the site's look (the header menu, the restoration report's tokens,
 * light and dark; homes/homes.css), so it reads without JavaScript. The header menu's link is menu
 * content (Minn Admin, Design, Navigation), not code.
 */
final readonly class HomesPages
{
    public const PATH = '/homes/';
    public const ADMIN_PATH = '/homes/admin/';

    /** The page's stylesheet, from this repo through the theme folder. */
    public const CSS = '/wp-content/themes/groddle/homes/homes.css';

    /** The colours of the cards' scenes and the hollow Bottletrees. */
    public const ART_CSS = '/wp-content/themes/groddle/homes/art.css';

    public const TITLE = 'Homes';
    public const DESCRIPTION = 'Every Quarter lot, tower apartment and treehouse in Groddle Afternoon multiplayer, claimed or still for sale.';
    public const LEAD = "Every Quarter lot, tower apartment and treehouse in Groddle Afternoon's multiplayer, claimed or still for sale. Each player can have one Quarter lot, one apartment and one treehouse, and two later quests make room for up to three more. Buy them in the game.";

    /** What a model home is, said over the estates while there are any (ours, Austin 2026-12-26). */
    public const LEAD_MODELS = 'Estates are big houses you furnish yourself: each counts as a house and uses an extra abode slot, its style can\'t be changed, and giving it up brings back half its price.';

    /** What a house in the snow is (Snowfall Quarter; ours, Austin 2026-12-31). */
    public const LEAD_WINTER = 'Houses in the snow of Nottis that you furnish yourself: pick from four winter houses and change your mind whenever you like. Each uses an extra abode slot, and giving it up brings back half its price.';

    /**
     * The cards on top, one for each kind of home (ours, Austin 2026-12-28): a kind (kindOf) => its name, the words
     * after its count ("16 of 21 taken") and what it is.
     */
    public const KINDS = [
        'estates' => ['Estates', 'Big houses you furnish yourself.'],
        'winter' => ['Winter houses', 'A house in the snow: igloo, castle, cabin or gingerbread.'],
        'quarters' => ['Quarter houses', 'Your own house on a street of neighbors.'],
        'towers' => ['Tower apartments', 'A door of your own on a tower floor.'],
        'treehouses' => ['Treehouses', 'A pod up in the forest, with a yard below.'],
        'bogs' => ['Bog apartments', 'A room in a hollow Bottletree.'],
    ];

    /** The tag on an area that is not open (HomesMap::withPreview). */
    public const WAITING = 'Not open yet';

    /** The key's filters (#1713): the ?show= word => the box's data-state and the key's word. Any other word shows every home. */
    public const SHOWS = [
        'claimed' => ['claimed', 'Claimed'],
        'for-sale' => ['free', 'For sale'],
        'coming-soon' => ['soon', self::SOON],
    ];

    /** A floor kept for something new: its words where the count and price are (ours, Austin 2026-12-12). */
    public const SOON = 'Coming soon';

    /** The apartment door (door_asset_apartment_pol, Tiny Speck CC0), as the floors draw it. */
    public const DOOR = 'assets/decos/groddle/door_asset_apartment_pol.webp';

    public function __construct(private Seams $minn, private StaticRoot $root)
    {
    }

    #[Route(Method::Get, '/homes', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        return Response::redirect(self::PATH, 301);
    }

    #[Route(Method::Get, self::PATH, policy: new Policy(Access::Public))]
    public function page(Request $request): Response
    {
        $snap = LotBanners::apply($this->snapshot($request), LotBanners::shown($this->minn->db, $this->minn->site));
        return $this->document(self::body($snap, false, '/', '', (string) ($request->query('show') ?? '')), false)
            ->withHeader('Cache-Control', $this->minn->reader->userId > 0 ? 'private, no-cache' : 'public, max-age=60');
    }

    #[Route(Method::Get, '/homes/admin', policy: new Policy(Access::Public))]
    public function bareAdmin(Request $request): Response
    {
        return Response::redirect(self::ADMIN_PATH, 301);
    }

    #[Route(Method::Get, self::ADMIN_PATH, policy: new Policy(Access::Public))]
    public function admin(Request $request): Response
    {
        $user = $this->minn->user();
        if ($user === null) {
            return Response::redirect('/minn-admin/login?redirect_to=' . rawurlencode(self::ADMIN_PATH), 302)->withHeader('Cache-Control', 'no-store');
        }
        if (!Capabilities::fromDb($this->minn->db)->can($user->id, 'manage_options')) {
            return Response::html(AdminConsolePage::refused(), 403)->withHeader('Cache-Control', 'no-store');
        }
        $snap = LotBanners::apply($this->snapshot($request), LotBanners::shown($this->minn->db, $this->minn->site));
        return $this->document(self::body($snap, true, '/', '', (string) ($request->query('show') ?? '')), true)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** @return array<string, mixed> the homes as they stand, and on Austin's local site those not open yet */
    private function snapshot(Request $request): array
    {
        $map = new HomesMap($this->minn, $this->root);
        return $map->withPreview($map->snapshot(time()), $request->host);
    }

    /** The whole page in the site's look: the head the themed pages carry, the header menu, the footer. */
    private function document(string $body, bool $admin): Response
    {
        $path = $this->minn->request->path;
        $footer = (string) preg_replace('/<!--.*?-->\s*/s', '', (string) @file_get_contents(dirname(__DIR__) . '/parts/footer.html'));
        $html = self::shell(
            Extension::head() . '<link rel="stylesheet" href="' . self::esc(AssetKeys::url(self::CSS, dirname(__DIR__), 'homes/homes.css')) . "\" />\n"
                . '<link rel="stylesheet" href="' . self::esc(AssetKeys::url(self::ART_CSS, dirname(__DIR__), 'homes/art.css')) . "\" />\n",
            SiteNav::nav(SiteNav::links($this->minn, 0), self::PATH, SiteNav::badges($this->minn)),
            $body,
            trim($footer),
            $admin
        );
        $html = SocialTags::insert($html, (string) ($this->minn->site->option('home') ?? ''), $path);
        return Response::html($this->minn->frontBar($html));
    }

    // —— Drawing (pure: the tests and the preview run it through php -r) ——

    /** The page around a body: $head (stylesheets), the header menu, the footer. */
    public static function shell(string $head, string $nav, string $body, string $footer, bool $admin): string
    {
        return "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . ($admin ? "<meta name=\"robots\" content=\"noindex\" />\n" : '')
            . '<title>' . self::esc($admin ? self::TITLE . ' for administrators' : self::TITLE) . " &#8211; Groddle Afternoon</title>\n"
            . '<meta name="description" content="' . self::esc(self::DESCRIPTION) . "\" />\n"
            . $head
            . "</head>\n<body class=\"notes homes-page\">\n"
            . $nav . "\n" . $body . "\n" . $footer . "\n</body>\n</html>\n";
    }

    /**
     * The page's body from a HomesMap snapshot. $assets is where the built game's files are ("/" on
     * the site); $sample, when set, is a note shown on top (the preview's made-up claims); $show is
     * the key's filter picked (SHOWS), '' for every home.
     *
     * @param array<string, mixed> $snap
     */
    public static function body(array $snap, bool $admin, string $assets = '/', string $sample = '', string $show = ''): string
    {
        $out = '<header class="masthead note-head">' . "\n  <div class=\"wrap\">\n"
            . '    <p class="kicker"><span>Multiplayer</span>' . ($admin ? '<span>For administrators</span>' : '') . "</p>\n"
            . '    <h1>' . self::TITLE . "</h1>\n"
            . '    <p class="lead">' . self::esc(self::LEAD) . "</p>\n"
            . "  </div>\n</header>\n"
            . "<main class=\"band homes\">\n  <div class=\"wrap\">\n";
        if ($sample !== '') {
            $out .= '    <p class="homes-sample" role="note"><strong>Sample claims.</strong> ' . self::esc($sample) . "</p>\n";
        }
        if ($admin) {
            $out .= self::adminPart($snap);
        }
        $out .= self::summary($snap, $assets);
        $counts = self::counts($snap);
        $show = isset(self::SHOWS[$show]) ? $show : '';
        $out .= self::legend($counts, $show, $admin ? self::ADMIN_PATH : self::PATH);
        $out .= '    <div class="homes-list"' . ($show === '' ? '' : ' data-show="' . self::SHOWS[$show][0] . '"') . ">\n";
        if ($show !== '' && $counts[$show] === 0) {
            $out .= '    <p class="homes-empty">' . ($show === 'for-sale' ? 'Every home is taken right now.' : 'Nothing here right now.') . "</p>\n";
        }
        foreach (self::byKind($snap['areas']) as $kind => $areas) {
            $out .= "    <div class=\"homes-group\" data-kind=\"{$kind}\">\n";
            foreach ($areas as $area) {
                $out .= match ($area['kind']) {
                    'tower' => self::tower($area, $admin, $assets),
                    'treehouse' => self::treehouses($area, $admin, $assets),
                    'model' => self::models($area, $admin, $assets),
                    default => self::quarter($area, $admin, $assets),
                };
            }
            $out .= "    </div>\n";
        }
        if ($snap['areas'] === []) {
            $out .= "    <p class=\"homes-empty\">No homes are open yet.</p>\n";
        }
        $out .= "    </div>\n";
        $out .= '    <p class="homes-foot">Counted every minute. A home shows its owner\'s name only where they show it (its sign, door plaque or treehouse) and their character has a public page. Every treehouse nobody holds is for sale: buy one in the game with a Groddle Gazette. A Quarter lot also shows its lot name when they gave it one.'
            . ($admin ? '' : ' <a href="/play/online/">Play Groddle Afternoon</a> to buy one.') . "</p>\n";
        return $out . "  </div>\n</main>";
    }

    /** Which card an area belongs to (KINDS). @param array<string, mixed> $area */
    public static function kindOf(array $area): string
    {
        return match ($area['kind']) {
            'model' => self::isWinter($area) ? 'winter' : 'estates',
            'treehouse' => 'treehouses',
            'tower' => ($area['single'] ?? false) === true ? 'bogs' : 'towers',
            default => 'quarters',
        };
    }

    /** A quarter in the snow: its card, its words and its look are winter's. @param array<string, mixed> $area */
    private static function isWinter(array $area): bool
    {
        return $area['kind'] === 'model' && ($area['id'] ?? '') === 'snowfall-quarter';
    }

    /** The areas by kind, in KINDS' order, without the kinds there are none of. @param list<array<string, mixed>> $areas @return array<string, list<array<string, mixed>>> */
    public static function byKind(array $areas): array
    {
        $by = array_fill_keys(array_keys(self::KINDS), []);
        foreach ($areas as $area) {
            $by[self::kindOf($area)][] = $area;
        }
        return array_filter($by);
    }

    /**
     * The top of the page (Austin 2026-12-28: "The top usage section could use some help"): one line for every home
     * there is, then a card for each kind with its scene (HomesScenes), how many are for sale and from what price, and
     * its streets and buildings as links with what is left in each. @param array<string, mixed> $snap
     */
    public static function summary(array $snap, string $assets = '/'): string
    {
        $by = self::byKind($snap['areas']);
        $claimed = array_sum(array_column($snap['areas'], 'claimed'));
        $total = array_sum(array_column($snap['areas'], 'total'));
        $out = "    <section class=\"homes-summary\" aria-labelledby=\"homes-full\">\n      <h2 id=\"homes-full\">Where there is room</h2>\n"
            . '      <p class="homes-all"><strong>' . number_format($claimed) . '</strong> of <strong>' . number_format($total) . '</strong> homes are taken. ' . ($total > $claimed ? '<strong>' . number_format($total - $claimed) . '</strong> ' . ($total - $claimed === 1 ? 'is' : 'are') . ' for sale.' : 'None are for sale right now.') . "</p>\n"
            . '      ' . self::bar($claimed, $total) . "\n      <ul class=\"homes-kinds\">\n";
        foreach ($by as $kind => $areas) {
            $out .= self::kindCard($kind, $areas, $assets);
        }
        return $out . "      </ul>\n    </section>\n";
    }

    /** One kind's card. @param list<array<string, mixed>> $areas */
    private static function kindCard(string $kind, array $areas, string $assets): string
    {
        [$name, $about] = self::KINDS[$kind];
        $claimed = array_sum(array_column($areas, 'claimed'));
        $total = array_sum(array_column($areas, 'total'));
        $left = $total - $claimed;
        $prices = [];
        foreach ($areas as $area) {
            foreach ($area['parts'] as $part) {
                foreach (($part['soon'] ?? false) === true ? [] : $part['lots'] as $lot) {
                    if ($lot['claim'] === null && ($lot['price'] ?? 0) > 0) {
                        $prices[] = (int) $lot['price'];
                    }
                }
            }
        }
        $price = $prices === [] ? '' : (min($prices) === max($prices) ? self::price(min($prices)) . ' each' : 'From ' . self::price(min($prices)));
        $out = "        <li class=\"homes-kind\" data-kind=\"{$kind}\">" . HomesScenes::draw($kind, $assets, $left > 0) . "<div class=\"homes-kind-body\">\n"
            . "          <div class=\"homes-kind-head\"><h3>{$name}</h3><p class=\"homes-kind-left\">" . ($total === 0 ? self::SOON : ($left > 0 ? '<strong>' . $left . '</strong> for sale' : 'All taken')) . "</p></div>\n"
            . '          <p class="homes-kind-about">' . self::esc($about) . ($price === '' ? '' : " <span class=\"homes-kind-price\">{$price}.</span>") . "</p>\n"
            . "          <ul class=\"homes-places\">\n";
        // One street of blocks (the estates) says its blocks instead of its own name again.
        $rows = count($areas) === 1 && count($areas[0]['parts']) > 1
            ? array_map(static fn (array $p): array => [$areas[0]['id'], ($p['size'] ?? '') !== '' ? $p['size'] . ', ' . $p['label'] : $p['label'], (int) $p['claimed'], (int) $p['total']], $areas[0]['parts'])
            : array_map(static fn (array $a): array => [$a['id'], self::shortName($a['name'], $kind), (int) $a['claimed'], (int) $a['total']], $areas);
        foreach ($rows as [$id, $label, $c, $t]) {
            $out .= '            <li' . ($t > 0 && $c >= $t ? ' data-full=""' : '') . '><a href="#' . self::esc($id) . '">' . self::esc($label) . '</a> <span class="homes-count">' . ($t === 0 ? self::SOON : ($c >= $t ? 'All taken' : ($t - $c) . ' for sale')) . '</span>' . self::bar($c, $t) . "</li>\n";
        }
        return $out . "          </ul>\n          <p class=\"homes-kind-n\">{$claimed} of {$total} taken</p>\n        </div></li>\n";
    }

    /** A street's or building's name on its kind's card, without the kind said again: "Doon Way", "Coci Villa". */
    private static function shortName(string $name, string $kind): string
    {
        $short = (string) preg_replace(['treehouses' => '/ Treehouses$/', 'bogs' => '/ Apartments$/', 'quarters' => '/ Quarter$/', 'towers' => '/ Towers$/'][$kind] ?? '/^$/', '', $name);
        return $short === '' ? $name : $short;
    }

    /**
     * The key to the map, and its filter (#1713): each word shows only those homes, a plain link with its
     * own address (?show=for-sale) so it works without JavaScript and can be bookmarked. Coming soon
     * is there only while something is kept for later. @param array<string, int> $counts
     */
    public static function legend(array $counts, string $show = '', string $path = self::PATH): string
    {
        $link = static fn (string $key, string $inner): string => '      <li><a href="' . self::esc($path . ($key === '' ? '' : "?show={$key}")) . '#homes-key"' . ($key === $show ? ' aria-current="true"' : '') . ">{$inner}</a></li>\n";
        $out = "    <nav id=\"homes-key\" aria-label=\"Show homes\">\n    <ul class=\"homes-legend\">\n" . $link('', 'All homes');
        foreach (self::SHOWS as $key => [$state, $word]) {
            if ($key !== 'coming-soon' || $counts[$key] > 0) {
                $out .= $link($key, "<span class=\"homes-key\" data-state=\"{$state}\" aria-hidden=\"true\"></span>{$word} <span class=\"homes-count\">{$counts[$key]}</span>");
            }
        }
        return $out . "    </ul>\n    </nav>\n";
    }

    /** How many homes each filter shows (SHOWS' words => count). @param array<string, mixed> $snap @return array<string, int> */
    public static function counts(array $snap): array
    {
        $n = array_fill_keys(array_keys(self::SHOWS), 0);
        foreach ($snap['areas'] ?? [] as $area) {
            foreach ($area['parts'] ?? [] as $part) {
                foreach ($part['lots'] ?? [] as $lot) {
                    $n[$lot['claim'] !== null ? 'claimed' : (($part['soon'] ?? false) === true ? 'coming-soon' : 'for-sale')]++;
                }
            }
        }
        return $n;
    }

    /**
     * The treehouses (Doon Way's 2026-12-06): each block drawn simply, as the bogs are (Austin 2027-01-01: "put more focus on
     * the treehouses, rather than the artwork ... an illustrated simplified version so treehouses themselves are more
     * clickable"): big treehouses on plain trees, in their street's order and heights, its sky's colour in the woods behind.
     * A Ground block's stand along its slope; the tall block's go up their climbing trees. A phone folds a low block in two
     * rows. @param array<string, mixed> $area
     */
    public static function treehouses(array $area, bool $admin, string $assets): string
    {
        // A block that sells none yet (`soon`, Austin 2027-01-01: Pasha's 3100 block) says so: no count, no price.
        $selling = array_filter($area['parts'], static fn (array $p): bool => ($p['soon'] ?? false) !== true);
        $free = array_filter(array_merge([], ...array_column($selling, 'lots')), static fn (array $l): bool => $l['claim'] === null);
        $out = self::areaHead($area, $admin, 'treehouses held', self::floorPrice(['lots' => $free])) . "      <div class=\"homes-groves\">\n";
        foreach ($area['parts'] as $part) {
            $scene = is_array($part['scene'] ?? null) ? $part['scene'] : null;
            $soon = ($part['soon'] ?? false) === true;
            $out .= '        <div class="homes-block' . ($scene === null ? '' : ' homes-grove" data-grove="' . self::esc($scene['kind'])) . "\">\n"
                . '          <h3 class="homes-block-name">' . self::esc($part['label']) . ' <span class="homes-count">' . ($soon ? lcfirst(self::SOON) : (int) $part['claimed'] . ' of ' . (int) $part['total']) . "</span></h3>\n"
                . '          <ol class="' . ($scene === null ? 'homes-strip" style="--lots: ' . count($part['lots']) : "homes-trees\" style=\"--lots: {$scene['cols']}; --sky: #{$scene['sky'][0]}; --sky-low: #{$scene['sky'][1]}") . "\">\n";
            foreach ($part['lots'] as $lot) {
                $out .= self::treehouseLot($lot, $assets, $scene, $soon);
            }
            $out .= "          </ol>\n" . ($scene === null ? "          <div class=\"homes-road\" aria-hidden=\"true\"></div>\n" : '') . "        </div>\n";
        }
        return $out . "      </div>\n    </section>\n";
    }

    /** Where a treehouse is in its block's drawing (HomesMap::treeScene), as the lot's attributes. @param array<string, mixed> $lot @param array<string, mixed>|null $scene */
    private static function treePlace(array $lot, ?array $scene): string
    {
        $at = $lot['at'] ?? null;
        if ($scene === null || !is_array($at)) {
            return '';
        }
        $side = HomesMap::TREE_SIDE[$lot['sprite']] ?? '';
        if ($scene['kind'] === 'tall') {
            // The tree stands where it stands: a look whose art holds on the other way is mirrored, as in the game.
            $style = "--col: {$at['col']}; --row: {$at['row']}";
            $flip = $side !== '' && $at['side'] !== '' && $side !== $at['side'];
            $side = $at['side'];
        } else {
            $style = isset($at['up']) ? "--up: {$at['up']}px" : "--from: {$at['from']}px; --to: {$at['to']}px";
            $flip = false;
        }
        return " style=\"{$style}\"" . ($side === '' ? '' : " data-tree=\"{$side}\"") . ($flip ? ' data-flip=""' : '') . ($lot['sprite'] === 'door_asset_treehouse_02' ? ' data-plank=""' : '');
    }

    /**
     * The model homes (own-a-model-home, ours): their blocks as strips of lots, "Large homes" and "Medium homes" by their
     * numbers, each the lot's own house, with a treehouse's card (the owner's name where they show it). A block kept for
     * something new sells nothing. @param array<string, mixed> $area
     */
    public static function models(array $area, bool $admin, string $assets): string
    {
        $out = self::areaHead($area, $admin, self::isWinter($area) ? 'houses claimed' : 'estates claimed') . '      <p class="homes-about">' . self::esc(self::isWinter($area) ? self::LEAD_WINTER : self::LEAD_MODELS) . "</p>\n      <div class=\"homes-map\">\n";
        foreach ($area['parts'] as $part) {
            $soon = ($part['soon'] ?? false) === true;
            $out .= '        <div class="homes-block">' . "\n"
                . '          <h3 class="homes-block-name">' . self::esc($part['label']) . (isset($part['size']) ? ', ' . self::esc(lcfirst($part['size'])) : '') . ' <span class="homes-count">' . ($soon ? lcfirst(self::SOON) : (int) $part['claimed'] . ' of ' . (int) $part['total']) . "</span></h3>\n"
                . '          <ol class="homes-strip" style="--lots: ' . count($part['lots']) . "\">\n";
            foreach ($part['lots'] as $lot) {
                if ($soon && $lot['claim'] === null) {
                    $img = ($lot['sprite'] ?? '') !== '' ? '<img class="homes-house" src="' . self::esc($assets . 'assets/decos/groddle/' . $lot['sprite'] . '.webp') . '" alt="" loading="lazy" />' : '';
                    $out .= '            <li class="homes-lot" data-state="soon"><span class="homes-lot-no">' . (int) $lot['lot'] . '</span>' . $img . '<span class="homes-lot-who">' . self::SOON . "</span></li>\n";
                } else {
                    $out .= self::treehouseLot($lot, $assets);
                }
            }
            $out .= "          </ol>\n          <div class=\"homes-road\" aria-hidden=\"true\"></div>\n        </div>\n";
        }
        return $out . "      </div>\n    </section>\n";
    }

    /**
     * One treehouse lot: held, its owner's name and Players page where they show it for their treehouse (HomesMap::door),
     * else "Claimed" with no name and no link; nobody's, for sale with its price as a Quarter lot (Austin 2026-12-07:
     * every treehouse nobody holds is for sale). A held one with an occasion banner (LotBanners, set by an administrator:
     * `claim.banner`) shows the banner as a ribbon across the card in place of any name. In its block's drawing (`$scene`) it
     * hangs where its street has it. @param array<string, mixed> $lot @param array<string, mixed>|null $scene
     */
    public static function treehouseLot(array $lot, string $assets, ?array $scene = null, bool $soon = false): string
    {
        $at = self::treePlace($lot, $scene);
        $c = $lot['claim'];
        $no = (int) $lot['lot'];
        $img = $lot['sprite'] !== '' ? '<img class="homes-house" src="' . self::esc($assets . 'assets/decos/groddle/' . $lot['sprite'] . '.webp') . '" alt="" loading="lazy" />' : '';
        if ($c === null && $soon) {
            return "            <li class=\"homes-lot\" data-state=\"soon\"{$at}><span class=\"homes-lot-no\">{$no}</span>{$img}<span class=\"homes-lot-who\">" . self::SOON . "</span></li>\n";
        }
        if ($c === null) {
            $price = self::price((int) ($lot['price'] ?? 0));
            $cost = $price === '' ? '' : "<span class=\"homes-lot-price\">{$price}</span>";
            return "            <li class=\"homes-lot\" data-state=\"free\"{$at}><span class=\"homes-lot-no\">{$no}</span>{$img}<span class=\"homes-lot-who\">For sale</span>{$cost}</li>\n";
        }
        $banner = is_string($c['banner'] ?? null) ? $c['banner'] : '';
        if ($banner !== '') {
            return "            <li class=\"homes-lot\" data-state=\"claimed\" data-banner{$at}><span class=\"homes-lot-no\">{$no}</span>{$img}<span class=\"homes-lot-banner\">" . self::esc($banner) . "</span></li>\n";
        }
        $who = $c['name'] !== ''
            ? ($c['slug'] !== '' ? '<a href="/players/' . self::esc(rawurlencode($c['slug'])) . '/">' . self::esc($c['name']) . '</a>' : self::esc($c['name']))
            : 'Claimed';
        return "            <li class=\"homes-lot\" data-state=\"claimed\"{$at}><span class=\"homes-lot-no\">{$no}</span>{$img}<span class=\"homes-lot-who\">{$who}</span></li>\n";
    }

    /** A quarter: its blocks as strips of lots, each lot's boundary, number, house and who. @param array<string, mixed> $area */
    public static function quarter(array $area, bool $admin, string $assets): string
    {
        $out = self::areaHead($area, $admin, 'lots claimed') . "      <div class=\"homes-map\">\n";
        foreach ($area['parts'] as $part) {
            $out .= '        <div class="homes-block">' . "\n"
                . '          <h3 class="homes-block-name">' . self::esc($part['label']) . ' <span class="homes-count">' . (int) $part['claimed'] . ' of ' . (int) $part['total'] . "</span></h3>\n"
                . '          <ol class="homes-strip" style="--lots: ' . count($part['lots']) . "\">\n";
            foreach ($part['lots'] as $lot) {
                $out .= self::lot($lot, $assets);
            }
            $out .= "          </ol>\n          <div class=\"homes-road\" aria-hidden=\"true\"></div>\n        </div>\n";
        }
        return $out . "      </div>\n    </section>\n";
    }

    /**
     * One lot of a strip. A claimed lot whose owner shows their name draws their own house (the
     * claim's `house`, HomesMap::shown), the picture the game's places window shows; a hidden name, or
     * an owner whose house style is the lot's own house (`lotHouse`), draws the lot's own house. @param array<string, mixed> $lot
     */
    public static function lot(array $lot, string $assets): string
    {
        $c = $lot['claim'];
        $no = (int) $lot['lot'];
        $sprite = $lot['sprite'] !== '' ? $assets . 'assets/decos/groddle/' . $lot['sprite'] . '.webp' : '';
        if ($c === null) {
            $img = $sprite === '' ? '' : '<img class="homes-house" src="' . self::esc($sprite) . '" alt="" loading="lazy" />';
            $price = self::price((int) ($lot['price'] ?? 0));
            $cost = $price === '' ? '' : "<span class=\"homes-lot-price\">{$price}</span>";
            return "            <li class=\"homes-lot\" data-state=\"free\"><span class=\"homes-lot-no\">{$no}</span>{$img}<span class=\"homes-lot-who\">For sale</span>{$cost}</li>\n";
        }
        $pic = is_array($c['house'] ?? null) && ($c['lotHouse'] ?? false) !== true && $c['name'] !== '' ? HouseArt::picture($c['house']) : null;
        $img = $pic !== null ? self::house($pic, $assets) : ($sprite === '' ? '' : '<img class="homes-house" src="' . self::esc($sprite) . '" alt="" loading="lazy" />');
        $who = $c['name'] !== ''
            ? ($c['slug'] !== '' ? '<a href="/players/' . self::esc(rawurlencode($c['slug'])) . '/">' . self::esc($c['name']) . '</a>' : self::esc($c['name']))
            : 'Claimed';
        $name = $c['lotName'] !== '' ? '<span class="homes-lot-name">' . self::esc($c['lotName']) . '</span>' : '';
        $look = $pic !== null ? 'their ' . self::esc($pic['name']) : "the lot's house";
        return "            <li class=\"homes-lot\" data-state=\"claimed\"><span class=\"homes-lot-no\">{$no}</span>{$img}<span class=\"homes-lot-who\">{$who}</span>{$name}<span class=\"visually-hidden\">, {$look}</span></li>\n";
    }

    /**
     * A house picture (HouseArt::picture) as the game's places window lays it out (houseThumb): its
     * pieces as images in a box of the house's shape (--ar), standing on the lot's bottom middle and
     * fitted to it (homes.css), each placed in percent of the box, with its 3x twin for sharp screens.
     *
     * @param array{name: string, w: float, h: float, pieces: list<array<string, mixed>>} $pic
     */
    public static function house(array $pic, string $assets): string
    {
        $w = max(1.0, (float) $pic['w']);
        $h = max(1.0, (float) $pic['h']);
        $pct = static fn (float $v, float $of): string => rtrim(rtrim(number_format(100 * $v / $of, 3, '.', ''), '0'), '.') . '%';
        $dir = $assets . HouseArt::dir();
        $out = '<span class="homes-house homes-house-own" aria-hidden="true"><i style="--ar: ' . round($w / $h, 4) . '">';
        foreach ($pic['pieces'] as $p) {
            $src = $dir . $p['file'];
            $set = $p['x3'] ? ' srcset="' . self::esc((string) preg_replace('/\.webp$/', '@3x.webp', $src)) . ' 3x"' : '';
            $out .= '<img src="' . self::esc($src) . '"' . $set . ' alt="" loading="lazy" style="left: ' . $pct((float) $p['left'], $w) . '; top: ' . $pct((float) $p['top'], $h)
                . '; width: ' . $pct((float) $p['width'], $w) . '; height: ' . $pct((float) $p['height'], $h) . ($p['flip'] ? '; transform: scaleX(-1)' : '') . '" />';
        }
        return $out . '</i></span>';
    }

    /** A tower: the building, top floor first, each floor's doors taken or free and "5 of 8". @param array<string, mixed> $area */
    public static function tower(array $area, bool $admin, string $assets): string
    {
        if (($area['single'] ?? false) === true) {
            return self::bottletree($area, $admin, $assets);
        }
        $out = self::areaHead($area, $admin, 'apartments taken')
            . "      <div class=\"homes-building\">\n        <div class=\"homes-roof\" aria-hidden=\"true\"></div>\n        <ol class=\"homes-floors\" reversed>\n";
        foreach (array_reverse($area['parts']) as $part) {
            $half = intdiv(count($part['lots']), 2);
            // Kept for something new: "Coming soon" for the count and price, its doors greyed, no bar (it counts nowhere).
            $soon = ($part['soon'] ?? false) === true;
            $out .= '          <li class="homes-floor"' . ($soon ? ' data-soon=""' : ($part['claimed'] >= $part['total'] ? ' data-full=""' : '')) . ">\n"
                . '            <p class="homes-floor-name">' . self::esc($part['label']) . ' '
                . ($soon ? '<span class="homes-floor-soon">' . self::SOON . '</span>' : '<span class="homes-count">' . (int) $part['claimed'] . ' of ' . (int) $part['total'] . '</span>' . self::floorPrice($part)) . "</p>\n"
                . "            <ol class=\"homes-doors\">\n";
            foreach ($part['lots'] as $i => $lot) {
                $out .= ($i === $half ? "              <li class=\"homes-lift\" aria-hidden=\"true\"></li>\n" : '') . ($soon && $lot['claim'] === null ? self::soonDoor($lot, $assets) : self::door($lot, $assets));
            }
            $out .= "            </ol>\n" . ($soon ? '' : '            ' . self::bar((int) $part['claimed'], (int) $part['total']) . "\n") . "          </li>\n";
        }
        return $out . "        </ol>\n        <p class=\"homes-lobby\" aria-hidden=\"true\">Lobby</p>\n      </div>\n    </section>\n";
    }

    /**
     * A Bottletree building (Austin 2026-12-28: "the dead cells could be removed centered to closer match the real shape
     * of the bogs"): the hollow trunk with its rooms where the game has them (HomesMap's `room`), each room only as wide
     * as its doors, and the way in on its own floor with the street it opens on. @param array<string, mixed> $area
     */
    public static function bottletree(array $area, bool $admin, string $assets): string
    {
        $free = array_filter(array_merge(...array_column($area['parts'], 'lots')), static fn (array $l): bool => $l['claim'] === null);
        $out = self::areaHead($area, $admin, 'taken', self::floorPrice(['lots' => $free])) . "      <div class=\"homes-bog\">\n        <ol class=\"homes-floors\" reversed>\n";
        foreach (array_reverse($area['parts']) as $part) {
            $soon = ($part['soon'] ?? false) === true;
            $out .= '          <li class="homes-floor"' . ($soon ? ' data-soon=""' : ($part['claimed'] >= $part['total'] ? ' data-full=""' : '')) . ">\n"
                . '            <p class="homes-floor-name">' . self::esc($part['label']) . ' ' . ($soon ? '<span class="homes-floor-soon">' . self::SOON . '</span>' : '<span class="homes-count">' . (int) $part['claimed'] . ' of ' . (int) $part['total'] . '</span>') . "</p>\n"
                . "            <div class=\"homes-rooms\">\n";
            $rooms = [];
            foreach ($part['lots'] as $lot) {
                $rooms[(int) ($lot['room'] ?? 0)][] = $lot;
            }
            $way = is_array($part['way'] ?? null) ? $part['way'] : null;
            foreach (array_values($rooms) as $i => $lots) {
                $last = $i === count($rooms) - 1 && $way !== null;
                $out .= '              <div class="homes-room" style="--lots: ' . (count($lots) + ($last ? 2 : 0)) . "\">\n              <ol class=\"homes-doors\">\n";
                foreach ($lots as $lot) {
                    $out .= $soon && $lot['claim'] === null ? self::soonDoor($lot, $assets) : self::door($lot, $assets);
                }
                $out .= "              </ol>\n";
                if ($last) {
                    $out .= '              <p class="homes-way"><img src="' . self::esc($assets . 'assets/decos/groddle/' . $way['sprite'] . '.webp') . '" alt="" loading="lazy" />Way in from ' . self::esc($way['to']) . "</p>\n";
                }
                $out .= "              </div>\n";
            }
            $out .= "            </div>\n          </li>\n";
        }
        return $out . "        </ol>\n      </div>\n    </section>\n";
    }

    /**
     * One apartment door of a floor: free with its price, or taken. A taken door names its owner
     * under the number where they show it (HomesMap::door), linked to their Players page as a lot's
     * name is, the full name in its title for when the narrow door cuts it short; an owner who hides
     * it gets a taken door with no name, no link and no title.
     *
     * @param array<string, mixed> $lot
     */
    public static function door(array $lot, string $assets): string
    {
        $c = $lot['claim'];
        $sprite = is_string($lot['sprite'] ?? null) && $lot['sprite'] !== '' ? 'assets/decos/groddle/' . $lot['sprite'] . '.webp' : self::DOOR;
        $img = '<img src="' . self::esc($assets . $sprite) . '" alt="" loading="lazy" /><span class="homes-door-no">' . (int) $lot['lot'] . '</span>';
        if ($c === null) {
            $price = self::price((int) ($lot['price'] ?? 0));
            $sale = $price === '' ? 'for sale' : "for sale, {$price}";
            return '              <li class="homes-door" data-state="free"' . ($price === '' ? '' : ' title="' . self::esc(ucfirst($sale)) . '"') . ">{$img}<span class=\"visually-hidden\">, " . self::esc($sale) . "</span></li>\n";
        }
        $name = (string) ($c['name'] ?? '');
        if ($name === '') {
            return "              <li class=\"homes-door\" data-state=\"claimed\">{$img}<span class=\"visually-hidden\">, taken</span></li>\n";
        }
        $slug = (string) ($c['slug'] ?? '');
        $who = $slug !== '' ? '<a href="/players/' . self::esc(rawurlencode($slug)) . '/">' . self::esc($name) . '</a>' : self::esc($name);
        return '              <li class="homes-door" data-state="claimed" title="' . self::esc($name) . '">' . "{$img}<span class=\"visually-hidden\">, taken by </span><span class=\"homes-door-who\">{$who}</span></li>\n";
    }

    /**
     * A door of a floor kept for something new, nobody's: greyed, its number, no price or title; screen readers hear
     * "coming soon". @param array<string, mixed> $lot
     */
    public static function soonDoor(array $lot, string $assets): string
    {
        $sprite = is_string($lot['sprite'] ?? null) && $lot['sprite'] !== '' ? 'assets/decos/groddle/' . $lot['sprite'] . '.webp' : self::DOOR;
        return '              <li class="homes-door" data-state="soon"><img src="' . self::esc($assets . $sprite) . '" alt="" loading="lazy" /><span class="homes-door-no">' . (int) $lot['lot'] . "</span><span class=\"visually-hidden\">, coming soon</span></li>\n";
    }

    /** True when every part of an area is marked `soon` (kept for later, none for sale yet). @param array<string, mixed> $area */
    private static function allSoon(array $area): bool
    {
        $parts = $area['parts'] ?? [];
        if ($parts === []) {
            return false;
        }
        foreach ($parts as $part) {
            if (($part['soon'] ?? false) !== true) {
                return false;
            }
        }
        return true;
    }

    /** An area's heading, its count and (administrators) its share and note. @param array<string, mixed> $area */
    private static function areaHead(array $area, bool $admin, string $words, string $price = ''): string
    {
        $allSoon = self::allSoon($area);
        $countText = $allSoon ? self::SOON : ((int) $area['claimed'] . ' of ' . (int) $area['total'] . ' ' . $words);
        $out = '    <section class="homes-area homes-' . ($area['kind'] === 'tower' ? 'tower' : ($area['kind'] === 'treehouse' ? 'quarter homes-treehouses' : ($area['kind'] === 'model' ? 'quarter homes-models' . (self::isWinter($area) ? ' homes-winter' : '') : 'quarter'))) . '" id="' . self::esc($area['id']) . '" aria-labelledby="' . self::esc($area['id']) . "-h\">\n"
            . '      <div class="homes-area-head"><h2 id="' . self::esc($area['id']) . '-h">' . self::esc($area['name']) . '</h2>' . (($area['waiting'] ?? false) === true ? '<p class="homes-waiting">' . self::WAITING . '</p>' : '') . '<p class="homes-count">' . $countText . $price . '</p>';
        if ($admin) {
            $advice = HomesMap::advice($area);
            $out .= '<p class="homes-advice"' . ($advice['hot'] ? ' data-hot=""' : '') . '><strong>' . HomesMap::percent((int) $area['claimed'], (int) $area['total']) . '% full.</strong> ' . self::esc($advice['text']) . '</p>';
        }
        return $out . "</div>\n";
    }

    /** The administrators' part: each area's share and note, claims a day, the towers still closed. @param array<string, mixed> $snap */
    public static function adminPart(array $snap): string
    {
        $out = "    <section class=\"homes-admin\" aria-labelledby=\"homes-admin-h\">\n      <h2 id=\"homes-admin-h\">For administrators</h2>\n"
            . '      <p class="homes-admin-intro">Only administrators see this part. An area is marked from ' . HomesMap::FULL_AT . '% full, with ' . HomesMap::FEW_LEFT . ' or fewer homes left, or when the last ' . HomesMap::PACE_DAYS . " days' pace would fill it within " . HomesMap::SOON_DAYS . " days.</p>\n"
            . "      <ul class=\"homes-admin-areas\">\n";
        foreach ($snap['areas'] as $area) {
            $advice = HomesMap::advice($area);
            $pct = HomesMap::percent((int) $area['claimed'], (int) $area['total']);
            $out .= '        <li class="homes-admin-area"' . ($advice['hot'] ? ' data-hot=""' : '') . '><p class="homes-admin-name"><a href="#' . self::esc($area['id']) . '">' . self::esc($area['name']) . '</a> <strong>' . $pct . "%</strong></p>"
                . self::bar((int) $area['claimed'], (int) $area['total'], $advice['hot'])
                . '<p class="homes-admin-nums">' . self::of($area) . ' · ' . (int) $area['week'] . ' in the last ' . HomesMap::PACE_DAYS . ' days · ' . (int) $area['recent'] . ' in the last ' . HomesMap::DAYS . ' days</p>'
                . '<p class="homes-admin-note">' . self::esc($advice['text']) . "</p></li>\n";
        }
        $out .= "      </ul>\n" . self::days($snap['days']);
        if ($snap['unopened'] !== []) {
            $closed = array_map(static fn (array $t): string => self::esc($t['name']) . ' (' . (int) $t['floors'] . ' ' . ((int) $t['floors'] === 1 ? 'floor' : 'floors') . ')', $snap['unopened']);
            $out .= '      <p class="homes-admin-closed">Towers not reopened yet: ' . implode(', ', $closed) . ".</p>\n";
        }
        return $out . "      <p class=\"homes-admin-small\">Claims a day count the homes still held, by the day they were claimed: a home given up leaves no record.</p>\n    </section>\n";
    }

    /** Claims a day as bars, oldest first, with each day's words for screen readers. @param array<string, int> $days */
    public static function days(array $days): string
    {
        $max = max(1, ...array_values($days ?: [0]));
        $sum = array_sum($days);
        $keys = array_keys($days);
        $out = '      <h3 class="homes-days-h">Claims a day, last ' . count($days) . ' days <span class="homes-count">' . $sum . " in all</span></h3>\n      <ol class=\"homes-days\">\n";
        foreach ($days as $day => $n) {
            $label = gmdate('M j', (int) strtotime($day . ' 00:00:00 UTC'));
            $out .= '        <li style="--h: ' . round(100 * $n / $max) . '%"' . ($n === 0 ? ' data-none=""' : '') . ' title="' . self::esc($label . ': ' . $n) . '"><span class="visually-hidden">' . self::esc($label) . ': ' . $n . ($n === 1 ? ' claim' : ' claims') . "</span></li>\n";
        }
        $first = $keys === [] ? '' : gmdate('M j', (int) strtotime($keys[0] . ' 00:00:00 UTC'));
        $last = $keys === [] ? '' : gmdate('M j', (int) strtotime(end($keys) . ' 00:00:00 UTC'));
        return $out . "      </ol>\n      <p class=\"homes-days-axis\" aria-hidden=\"true\"><span>" . self::esc($first) . '</span><span>' . self::esc($last) . "</span></p>\n";
    }

    /** "8 of 20" (or "Coming soon" when every part of the area is kept for later). @param array<string, mixed> $area */
    private static function of(array $area): string
    {
        return self::allSoon($area) ? self::SOON : ((int) $area['claimed'] . ' of ' . (int) $area['total']);
    }

    /** A bar of claimed over all, its words for screen readers. */
    public static function bar(int $claimed, int $total, bool $hot = false): string
    {
        $pct = HomesMap::percent($claimed, $total);
        return '<div class="homes-bar"' . ($hot ? ' data-hot=""' : '') . ' role="img" aria-label="' . $claimed . ' of ' . $total . ' claimed"><span style="width: ' . $pct . '%"></span></div>';
    }

    /** A For sale box's price: "4,000 currants" ('' for none: a lot with no price in its street JSON). */
    public static function price(int $currants): string
    {
        return $currants > 0 ? number_format($currants) . ' currants' : '';
    }

    /** A floor's price for its doors still for sale, when they share one: " · 1,500 currants each". @param array<string, mixed> $part */
    private static function floorPrice(array $part): string
    {
        $prices = array_unique(array_map(static fn (array $l): int => (int) ($l['price'] ?? 0), array_filter($part['lots'], static fn (array $l): bool => $l['claim'] === null)));
        return count($prices) === 1 && self::price((int) reset($prices)) !== '' ? ' <span class="homes-floor-price">' . self::price((int) reset($prices)) . ' each</span>' : '';
    }

    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
