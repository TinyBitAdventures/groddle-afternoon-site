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
use Minn\Http\RouteMiss;

/**
 * /console/builder/, the level builder (the game's docs/level-builder/spec.md 6.1): a gated shell
 * page that loads the editor from the built game, so the editor draws streets with the game's own
 * renderer and never drifts from it. The page carries no data: the editor reads drafts from
 * AdminBuilder's routes with the session's REST nonce, and shipped streets from the game's files.
 *
 * The gate is the console's (AdminConsolePage): signed out it sends you to the sign-in and back,
 * signed in without manage_options it answers the plain 403. With the site option
 * groddle_builder_enabled off (AdminBuilder::enabled) the page does not exist (a 404).
 *
 * In order: <base href="/"> (the game's relative asset paths resolve from the site root, as
 * /play/'s <base href="../"> does), the site's stylesheets and theme script, the builder's
 * stylesheet, Pixi, js/data-versions.js and js/data-urls.js (content keys for data and art), then
 * the editor module. Each game file is keyed by a hash of its own bytes as this build has it; the
 * editor's bytes carry its imports' content keys (tools/module-keys), so its key changes whenever
 * anything it loads does. The players' map maker (MapsPages, /maps/make/) draws the same shell
 * (shell(), data-builder-mode="player").
 */
final readonly class AdminBuilderPage
{
    public const PATH = '/console/builder/';
    public const EDITOR = 'js/builder/editor.js';
    public const STYLES = 'css/builder.css';
    public const PIXI = 'vendor/pixi/pixi-8.23.0.min.js';
    /** The shell's header: the editor's side of the chat app's header (its palette and the bell). */
    public const HEADER_CSS = CommunityPages::ASSETS . 'app-header.css';
    public const HEADER_JS = CommunityPages::ASSETS . 'app-header.js';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/console/builder', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        if (!AdminBuilder::enabled($this->minn)) {
            throw new RouteMiss();
        }
        return Response::redirect(self::PATH, 301);
    }

    #[Route(Method::Get, self::PATH, policy: new Policy(Access::Public))]
    public function page(Request $request): Response
    {
        if (!AdminBuilder::enabled($this->minn)) {
            throw new RouteMiss();
        }
        $user = $this->minn->user();
        if ($user === null) {
            return Response::redirect('/minn-admin/login?redirect_to=' . rawurlencode(self::PATH), 302)->withHeader('Cache-Control', 'no-store');
        }
        if (!Capabilities::fromDb($this->minn->db)->can($user->id, 'manage_options')) {
            return Response::html(AdminConsolePage::refused(), 403)->withHeader('Cache-Control', 'no-store');
        }
        return Response::html($this->minn->frontBar($this->document()))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** A game file's key: the first 8 hex of its bytes' sha256, or '' when this build lacks it. */
    public static function key(string $root, string $file): string
    {
        $path = $root . '/' . $file;
        return is_file($path) ? substr((string) hash_file('sha256', $path), 0, 8) : '';
    }

    private function document(): string
    {
        return self::shell($this->minn, self::PATH, 'admin', 'Level builder', 'The level builder needs JavaScript.', '<p><a href="/console/">Back to the console</a></p>');
    }

    /**
     * The editor's shell page, shared by the level builder (mode admin, /console/builder/) and the
     * players' map maker (mode player, MapsPages at /maps/make/): the same game files, keyed the
     * same way, and the mode on the editor's element (data-builder-mode) so the editor knows which
     * routes and tools are its. $back is the HTML under the "no level builder in this build" note.
     */
    public static function shell(Seams $minn, string $path, string $mode, string $title, string $noscript, string $back = ''): string
    {
        $root = StaticRoot::fromSite($minn)->dir;
        $user = $minn->user();
        $admin = $user !== null && Capabilities::fromDb($minn->db)->can($user->id, 'manage_options');
        $nav = self::header(SiteNav::links($minn, 0), $path, SiteNav::badges($minn), $user !== null, $admin);
        $keys = [];
        foreach ([self::EDITOR, self::STYLES, self::PIXI, 'js/data-versions.js', 'js/data-urls.js'] as $file) {
            $keys[$file] = self::key($root, $file);
        }
        $head = Extension::head() . self::headerAssets(Extension::keyed(self::HEADER_CSS), Extension::keyed(self::HEADER_JS));
        return self::shellDocument($head, $nav, $keys, $mode, $title, $noscript, $back);
    }

    /**
     * PURE: what the header needs beside the site's head, and no more of the chat app: community.css
     * (the app header's layout, its phone bar and the bell's panel, at CommunityPages::ASSET_KEY as
     * /chat/ and the console load it), app-header.css over it (the editor's palette on that header)
     * and app-header.js (the bell; it loads community/notifications.js at the key on its script,
     * data-community-v). The phone menu is the site's own (site/theme.js, site/site-nav.css). $css and $js are those two files' content-keyed addresses.
     */
    public static function headerAssets(string $css, string $js): string
    {
        $v = Html::attr(CommunityPages::ASSET_KEY);
        return '<link rel="stylesheet" href="' . CommunityPages::ASSETS . 'community.css?v=' . $v . "\" />\n"
            . '<link rel="stylesheet" href="' . Html::attr($css) . "\" />\n"
            . '<script type="module" src="' . Html::attr($js) . '" data-community-v="' . $v . "\"></script>\n";
    }

    /**
     * PURE: the shell's header, the chat app's (Austin 2026-11-29: "The map maker should have the
     * expanded header treatment, same as the community pages"; CommunityPages::page, the console):
     * SiteNav::nav with the app layout, full width over the editor, the menu's badges, the bell for a
     * signed-in reader, and the Console link for an administrator (the page being read under
     * /console/, so on the level builder). The page is no-store and drawn per reader, so the link
     * may be in its HTML.
     *
     * @param list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string, 3?: list<array{0: string, 1: string, 2: string}>}>}> $links
     * @param array<string, int> $badges
     */
    public static function header(array $links, string $path, array $badges, bool $signed, bool $admin): string
    {
        return SiteNav::nav($links, $path, $badges, ['bell' => $signed ? ($badges[SiteNav::COMMUNITY] ?? 0) : null, 'console' => $admin]);
    }

    /**
     * PURE: the whole shell document around its parts: $head the site's head with the header's
     * assets (Extension::head, headerAssets()), $nav the header (header()), $keys each game file's
     * key (key(); '' when this build lacks it). The editor's stylesheet loads after the head.
     *
     * @param array<string, string> $keys
     */
    public static function shellDocument(string $head, string $nav, array $keys, string $mode, string $title, string $noscript, string $back = ''): string
    {
        $url = static fn (string $file): string => '/' . $file . '?v=' . (($keys[$file] ?? '') ?: 'none');
        $head = "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<base href=\"/\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . "<meta name=\"robots\" content=\"noindex\" />\n"
            . '<title>' . Html::esc($title) . " &#8211; Groddle Afternoon</title>\n"
            . $head
            . '<link rel="stylesheet" href="' . Html::esc($url(self::STYLES)) . "\" />\n";
        $editor = $keys[self::EDITOR] ?? '';
        if ($editor === '') {
            return $head . "</head>\n<body class=\"notes builder-page\">\n" . $nav
                . "\n<main class=\"band\"><div class=\"wrap\"><h1>" . Html::esc($title) . '</h1><p>This build of the game has no level builder yet. Sync a build that has <code>js/builder/editor.js</code>.</p>' . $back . "</div></main>\n</body>\n</html>\n";
        }
        return $head
            . '<script src="' . Html::esc($url(self::PIXI)) . "\"></script>\n"
            . '<script src="' . Html::esc($url('js/data-versions.js')) . "\"></script>\n"
            . '<script src="' . Html::esc($url('js/data-urls.js')) . "\"></script>\n"
            . '<script type="module" src="/' . self::EDITOR . '?v=' . $editor . "\"></script>\n"
            . "</head>\n<body class=\"notes builder-page" . ($mode === 'admin' ? '' : ' builder-page-' . Html::esc($mode)) . "\">\n"
            . $nav . "\n"
            . '<main class="builder" id="builder" data-builder data-builder-mode="' . Html::esc($mode) . '" aria-label="' . Html::esc($title) . "\">\n"
            . '  <p class="builder-loading" data-builder-loading role="status">Loading the ' . Html::esc(strtolower($title)) . "</p>\n"
            . '  <noscript><p>' . Html::esc($noscript) . "</p></noscript>\n"
            . "</main>\n</body>\n</html>\n";
    }
}
