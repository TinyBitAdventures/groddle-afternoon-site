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
use Minn\Http\RouteMiss;

/**
 * The films (Austin 2026-12-30): /films/ lists them and /films/<name>/ is each one's own comic page. The words are
 * films/<name>.html; the film and its pictures are in uploads/films/<name>/, never in this repository, and a film
 * whose file is not there has no page and no place in the list (films/README.md).
 */
final readonly class FilmsPage
{
    public const PATH = '/films/';
    /** name => title, length, one line, body class; the newest first. */
    public const FILMS = [
        'next-dream-of-ur' => ['The Next Dream of Ur', '3 minutes', 'How Groddle Afternoon was made: a world sewn back together from what its players remember.', 'films-next'],
        'dream-of-ur' => ['The Dream of Ur', '6 minutes', 'The history of the world itself: eleven sleeping Giants, how their dream began, fell apart and started again.', 'films-first'],
    ];
    private const MEDIA = '/wp-content/uploads/films/';
    private const URL = '/wp-content/themes/groddle/films/';

    public function __construct(private Seams $minn, private string $uploads)
    {
    }

    #[Route(Method::Get, '/films', policy: new Policy(Access::Public))]
    public function bare(Request $request): Response
    {
        return Response::redirect(self::PATH, 301);
    }

    #[Route(Method::Get, self::PATH, policy: new Policy(Access::Public))]
    public function all(Request $request): Response
    {
        $up = array_filter(self::FILMS, $this->isUp(...), ARRAY_FILTER_USE_KEY);
        if ($up === []) {
            throw new RouteMiss();
        }
        $rows = '';
        foreach ($up as $name => [$title, $length, $line, $class]) {
            $rows .= '<li class="' . $class . '"><a href="' . self::PATH . $name . '/"><img src="' . self::esc($this->media($name, 'poster.jpg')) . '" alt="" width="1280" height="720" />'
                . '<span><b>' . self::esc($title) . '</b>' . self::esc($line) . '<i>Watch, ' . $length . "</i></span></a></li>\n";
        }
        return $this->show('Films', 'Short comic book films about Groddle Afternoon and the world it brings back.', '',
            "<div class=\"w\"><h1>Films</h1><p>Short comic book films about the world of Groddle Afternoon and how it came back.</p>\n<ul class=\"bill\">\n{$rows}</ul></div>");
    }

    #[Route(Method::Get, '/films/{name:[a-z-]+}', policy: new Policy(Access::Public))]
    public function bareFilm(Request $request, string $name): Response
    {
        return Response::redirect(self::PATH . $name . '/', 301);
    }

    #[Route(Method::Get, '/films/{name:[a-z-]+}/', policy: new Policy(Access::Public))]
    public function film(Request $request, string $name): Response
    {
        if (!$this->isUp($name)) {
            throw new RouteMiss();
        }
        [$title, , $line, $class] = self::FILMS[$name];
        $words = (string) @file_get_contents(dirname(__DIR__) . "/films/{$name}.html");
        $body = (string) preg_replace_callback('/\{\{([\w-]+\.(?:webp|jpg|mp4))\}\}/', fn (array $m): string => self::esc($this->media($name, $m[1])), $words);
        $others = '';
        foreach (self::FILMS as $other => [$called]) {
            $others .= $other !== $name && $this->isUp($other) ? '<a href="' . self::PATH . $other . '/">Watch ' . self::esc($called) . '</a>' : '';
        }
        return $this->show($title, $line, $class, $body . '<div class="w"><div class="other">' . $others . '<a href="' . self::PATH . '">All films</a></div></div>', $name);
    }

    private function isUp(string $name): bool
    {
        return isset(self::FILMS[$name]) && is_file("{$this->uploads}/films/{$name}/{$name}.mp4");
    }

    private function media(string $name, string $file): string
    {
        return self::MEDIA . "{$name}/{$file}?v=" . (int) @filemtime("{$this->uploads}/films/{$name}/{$file}");
    }

    private function show(string $title, string $description, string $class, string $body, string $name = ''): Response
    {
        $theme = dirname(__DIR__);
        $footer = (string) preg_replace('/<!--.*?-->\s*/s', '', (string) @file_get_contents($theme . '/parts/footer.html'));
        $asset = static fn (string $file): string => self::esc(AssetKeys::url(self::URL . $file, $theme, 'films/' . $file));
        $html = "<!DOCTYPE html>\n<html lang=\"en-US\">\n<head>\n<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n"
            . '<title>' . self::esc($title) . " &#8211; Groddle Afternoon</title>\n"
            . '<meta name="description" content="' . self::esc($description) . "\" />\n"
            . Extension::head()
            . '<link rel="stylesheet" href="' . $asset('fonts.css') . "\" />\n"
            . '<link rel="stylesheet" href="' . $asset('films.css') . "\" />\n"
            . '<script src="' . $asset('films.js') . "\" defer></script>\n"
            . "</head>\n<body class=\"notes films-page\">\n"
            . SiteNav::nav(SiteNav::links($this->minn, 0), self::PATH . ($name === '' ? '' : $name . '/'), SiteNav::badges($this->minn)) . "\n"
            . '<main class="films ' . $class . '">' . $body . "</main>\n"
            . trim($footer) . "\n</body>\n</html>\n";
        $html = SocialTags::insert($html, (string) ($this->minn->site->option('home') ?? ''), $this->minn->request->path);
        return Response::html($this->minn->frontBar($html))
            ->withHeader('Cache-Control', $this->minn->reader->userId > 0 ? 'private, no-cache' : 'public, max-age=300');
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
