<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;

/**
 * Early beginnings (/early-beginnings/; Austin 2026-12-30): how the game was made before its first release, as one long
 * page with drawings. It took the place of the Notes blog and its 21 posts (Austin 2026-12-30): each has its place here
 * under its own name, /changelog/2026-07-27-red-tape/ leads to #2026-07-27-red-tape, and any other address under
 * /changelog/ to the top (the folder itself still holds changelog.css, which the built pages share).
 *
 * beginnings/page.html holds the words, by hand. In it {{name.webp}} is a picture's address and {{svg:name}} a drawing
 * put into the page (tools/beginnings/scenes.py draws them). The July pictures are the game's first commit started up
 * again (tools/beginnings/README.md). Everything reads without beginnings.js, which turns the lists into one at a time.
 */
final readonly class BeginningsPage
{
    public const PATH = '/early-beginnings/';
    public const TITLE = 'Early beginnings';
    public const DESCRIPTION = 'How a test for AI models became Groddle Afternoon, from a box of leftovers on July 20, 2026 to the first release on October 27: the first street, two long nights, and nine days in bloom.';
    private const URL = '/wp-content/themes/groddle/beginnings/';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/early-beginnings', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        return Response::redirect(self::PATH, 301);
    }

    #[Route(Method::Get, '/changelog', policy: new Policy(Access::Public))]
    #[Route(Method::Get, '/changelog/', policy: new Policy(Access::Public))]
    #[Route(Method::Get, '/changelog.html', policy: new Policy(Access::Public))]
    public function notes(Request $request): Response
    {
        return Response::redirect(self::PATH, 301);
    }

    #[Route(Method::Get, '/changelog/{note:[a-z0-9-]+}', policy: new Policy(Access::Public))]
    #[Route(Method::Get, '/changelog/{note:[a-z0-9-]+}/', policy: new Policy(Access::Public))]
    public function note(Request $request, string $note): Response
    {
        $here = str_contains((string) @file_get_contents(dirname(__DIR__) . '/beginnings/page.html'), 'id="' . $note . '"');
        return Response::redirect(self::PATH . ($here ? '#' . $note : ''), 301);
    }

    #[Route(Method::Get, self::PATH, policy: new Policy(Access::Public))]
    public function page(Request $request): Response
    {
        $theme = dirname(__DIR__);
        $footer = (string) preg_replace('/<!--.*?-->\s*/s', '', (string) @file_get_contents($theme . '/parts/footer.html'));
        $html = "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . '<title>' . self::TITLE . " &#8211; Groddle Afternoon</title>\n"
            . '<meta name="description" content="' . self::esc(self::DESCRIPTION) . "\" />\n"
            . Extension::head()
            . '<link rel="stylesheet" href="' . self::asset($theme, 'beginnings.css') . "\" />\n"
            . '<script src="' . self::asset($theme, 'beginnings.js') . "\" defer></script>\n"
            . "</head>\n<body class=\"notes beginnings-page\">\n"
            . SiteNav::nav(SiteNav::links($this->minn, 0), self::PATH, SiteNav::badges($this->minn)) . "\n"
            . '<main class="bg">' . self::body($theme) . "</main>\n"
            . trim($footer) . "\n</body>\n</html>\n";
        $html = SocialTags::insert($html, (string) ($this->minn->site->option('home') ?? ''), $this->minn->request->path);
        return Response::html($this->minn->frontBar($html))
            ->withHeader('Cache-Control', $this->minn->reader->userId > 0 ? 'private, no-cache' : 'public, max-age=300');
    }

    /** The words with their drawings and pictures in place. */
    public static function body(string $theme): string
    {
        $drawn = (string) preg_replace_callback('/\{\{svg:([a-z]+)\}\}/', static fn (array $m): string => trim((string) @file_get_contents("{$theme}/beginnings/{$m[1]}.svg")), (string) @file_get_contents($theme . '/beginnings/page.html'));
        return (string) preg_replace_callback('/\{\{([\w-]+\.webp)\}\}/', static fn (array $m): string => self::asset($theme, $m[1]), $drawn);
    }

    private static function asset(string $theme, string $file): string
    {
        return self::esc(AssetKeys::url(self::URL . $file, $theme, 'beginnings/' . $file));
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
