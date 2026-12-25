<?php

declare(strict_types=1);

namespace Lyn;

use Lyn\Routing\NotFound;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Html;
use Lyn\Routing\Redirect;
use Lyn\Routing\RouteTable;

/**
 * What a page (or its layouts) can say about the response, from the component body:
 *
 *     Page::title("Post: {$post['title']}");
 *     if ($post === null) Page::notFound();
 *     if (!$user) Page::redirect('/login');
 *     <a href={Page::url('App\Ui\Pages\Blog\Post', ['slug' => $s])}>...</a>
 */
final class Page
{
    private static ?RouteTable $routes = null;
    private static string $path = '/';
    private static ?string $title = null;
    private static int $titleLayer = PHP_INT_MAX;
    private static int $layer = 0;
    private static int $status = 200;
    /** @var array<string, true> */
    private static array $head = [];

    /**
     * Sets the document title. Pages render before their layouts, so a title set by the page wins over one
     * set by a layout (which acts as the default).
     */
    public static function title(string $title): void
    {
        if (self::$layer <= self::$titleLayer) {
            self::$title = $title;
            self::$titleLayer = self::$layer;
        }
    }

    public static function status(int $status): void
    {
        if ($status < 100 || $status > 599) {
            throw new \InvalidArgumentException("Invalid HTTP status {$status}");
        }
        self::$status = $status;
    }

    /** Adds HTML to the document's <head> (a stylesheet link, a meta tag). Added once however often it's called. */
    public static function head(string $html): void
    {
        self::$head[$html] = true;
    }

    /**
     * Adds <meta name="$name" content="$content"> to the <head>, both escaped: for values from data (a post's title
     * or summary), which Page::head() would take as HTML. Open Graph names (og:title, article:author, fb:app_id)
     * are written as property="...", as that protocol asks.
     */
    public static function meta(string $name, string $content): void
    {
        $key = preg_match('/^(og|article|book|profile|music|video|fb):/i', $name) ? 'property' : 'name';
        self::head((string) Html::element('meta', [$key => $name, 'content' => $content]));
    }

    /**
     * Stops rendering and sends the browser to $url. Only to this site unless $external is true: a URL that names
     * another host ('https://evil.test', '//evil.test', '/\\evil.test') throws, so `Page::redirect($_GET['next'])`
     * can't become an open redirect. In browser code, the same rule holds (navigate() refuses another origin).
     *
     * @throws \InvalidArgumentException for a URL with control characters (CR, LF, NUL), or another site's
     *     without $external
     */
    public static function redirect(string $url, int $status = 302, bool $external = false): never
    {
        throw new Redirect($url, $status, $external);
    }

    public static function notFound(): never
    {
        throw new NotFound();
    }

    /**
     * The URL of a page, from its component and props. Path parameters go in the path, the others in the
     * query string. Names resolve like PHP names: 'Post' is first looked up in the namespace of the component
     * calling Page::url(), then among all pages (if only one is called Post); a full name works anywhere.
     *
     * @param array<string, mixed> $props
     */
    public static function url(string $component, array $props = []): string
    {
        if (self::$routes === null) {
            throw new \LogicException('Page::url() works while a page renders');
        }
        $name = ltrim($component, '\\');
        $route = self::$routes->forComponent($name);
        if ($route === null && !str_contains($name, '\\')) {
            $caller = ComponentRegistry::currentContext()?->componentName;
            if ($caller !== null && str_contains($caller, '\\')) {
                $route = self::$routes->forComponent(substr($caller, 0, (int) strrpos($caller, '\\')) . '\\' . $name);
            }
            if ($route === null) {
                $matches = array_values(array_filter(
                    self::$routes->all(),
                    static fn ($r): bool => strcasecmp(substr($r->component, (int) strrpos('\\' . $r->component, '\\')), $name) === 0,
                ));
                if (count($matches) > 1) {
                    throw new \InvalidArgumentException("Several pages are named {$name}: "
                        . implode(', ', array_map(static fn ($r): string => $r->component, $matches)) . '. Use the full name');
                }
                $route = $matches[0] ?? null;
            }
        }
        if ($route === null) {
            throw new \InvalidArgumentException("<{$component}> is not a page: put it in the pages folder or give it #[Route('/path')]");
        }
        return $route->url($props, self::$routes->loader());
    }

    /** The path of the page being rendered: '/blog/post/hello'. */
    public static function path(): string
    {
        return self::$path;
    }

    /** @internal Called by the page renderer. */
    public static function begin(RouteTable $routes, string $path): void
    {
        self::$routes = $routes;
        self::$path = $path;
        self::$title = null;
        self::$titleLayer = PHP_INT_MAX;
        self::$layer = 0;
        self::$status = 200;
        self::$head = [];
    }

    /** @internal 0 while the page renders, then 1, 2... for its layouts from the innermost out. */
    public static function layer(int $layer): void
    {
        self::$layer = $layer;
    }

    /**
     * @internal
     * @return array{title: string|null, titleLayer: int, status: int, head: list<string>}
     */
    public static function end(): array
    {
        $out = ['title' => self::$title, 'titleLayer' => self::$titleLayer, 'status' => self::$status, 'head' => array_keys(self::$head)];
        self::$routes = null;
        return $out;
    }
}
