<?php

declare(strict_types=1);

namespace Lyn\Routing;

use Closure;
use Lyn\Http\Attributes;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Integration\Islands;
use Lyn\Page;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Html;
use Lyn\Runtime\RawHtml;

/**
 * Renders the project's pages: matches the URL, renders the page component inside its layouts, and wraps it
 * in an HTML document with the scripts it needs.
 *
 * Each layout's $children is wrapped in <lyn-slot data-pe-slot="Layout\Name">, and the document lists its
 * layouts in <meta name="lyn-layouts">. When the browser navigates (navigation 'spa'), it fetches the next
 * page and swaps only what is inside the deepest layout both pages share, so that layout's islands keep their
 * state. Server responses are the same full documents either way: every URL also works with JavaScript off.
 */
final class Pages
{
    /** The request being answered, for the #[Middleware] of pages and layouts (null: PHP's globals) */
    private ?Request $request = null;

    /**
     * @param (Closure(): string)|null $head extra HTML for every page's <head> (Laravel's CSRF meta tag)
     */
    public function __construct(
        private readonly Islands $islands,
        private readonly string $lang = 'en',
        private readonly ?Closure $head = null,
    ) {
    }

    /**
     * @param string $uri the request's path and query: '/blog/post/hello?page=2'
     * @param array<string, mixed>|null $query the parsed query (default: parsed from $uri)
     * @param Request|null $request the request as global middleware passed it on, for the #[Middleware] of the
     *     page and its layouts (default: built from PHP's globals)
     */
    public function handle(string $method, string $uri, ?array $query = null, ?Request $request = null): Response
    {
        $previous = $this->request;
        $this->request = $request;
        try {
            return $this->answer($method, $uri, $query);
        } finally {
            $this->request = $previous;
        }
    }

    /** @param array<string, mixed>|null $query */
    private function answer(string $method, string $uri, ?array $query): Response
    {
        $method = strtoupper($method);
        $path = \Lyn\Http\Request::pathOf($uri);
        if ($query === null) {
            parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?? ''), $query);
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            return new Response(405, ['Allow' => 'GET, HEAD', 'Content-Type' => 'text/plain; charset=utf-8'], 'Method Not Allowed');
        }
        $canonical = self::canonicalPath($path);
        if ($canonical !== $path) {
            // One URL per page: /about/ redirects to /about, and //about to /about
            $qs = (string) strstr(substr($uri, 0, strcspn($uri, '#')), '?');
            return self::redirect($canonical . ($qs === '?' ? '' : $qs), 308);
        }

        $project = $this->islands->project();
        $this->islands->reset('pe-' . bin2hex(random_bytes(3)) . '-');
        $this->islands->boot($this->request);
        $routes = $project->routes();

        $match = $routes->match($path, $query);
        if ($match === null && $this->islands->hmrUrl() !== null && ($broken = $project->brokenFiles()) !== []) {
            // Development: the page may be in a file that doesn't compile; say so instead of "not found"
            $file = array_key_first($broken);
            throw new \Lyn\Compiler\CompileError("{$file}: {$broken[$file]}");
        }
        $response = $match === null
            ? $this->renderNotFound($routes, $path)
            : $this->render($routes, $path, $match[0]->component, $match[1], $match[0]->layouts);
        if ($method === 'HEAD') {
            return new Response($response->status, $response->headers, '');
        }
        return $response;
    }

    /**
     * Renders one page component inside the given layouts.
     *
     * @param array<string, mixed> $props
     * @param list<string> $layouts outermost first
     */
    public function render(RouteTable $routes, string $path, string $component, array $props, array $layouts, int $status = 200): Response
    {
        // Enforce #[Auth], #[RateLimit], and #[Middleware] on the page component and on each of its layouts
        // before rendering, the outermost layout first: a layout's #[Auth] protects every page inside it
        $req = null;
        $render = fn (): Response => $this->renderDocument($routes, $path, $component, $props, $layouts, $status);
        foreach ([$component, ...array_reverse($layouts)] as $function) {
            if (!function_exists($function)) {
                $this->islands->project()->requireSymbol($function);
            }
            if (function_exists($function)) {
                $ref = new \ReflectionFunction($function);
                if ($ref->getAttributes() !== []) {
                    $req ??= $this->request ?? Request::fromGlobals();
                    $inner = $render;
                    $render = static fn (): Response => Attributes::wrapHttp($ref, $req, $inner, isPage: true, args: $props);
                }
            }
        }
        return $render();
    }

    /**
     * @param array<string, mixed> $props
     * @param list<string> $layouts outermost first
     */
    private function renderDocument(RouteTable $routes, string $path, string $component, array $props, array $layouts, int $status = 200): Response
    {
        Page::begin($routes, $path);
        if ($status !== 200) {
            Page::status($status);
        }
        try {
            Page::layer(0);
            $content = $this->islands->render($component, $props);
            $layer = 1;
            foreach (array_reverse($layouts) as $layout) {
                Page::layer($layer++);
                $content = $this->islands->render($layout, [], self::slot($layout, $content->html));
            }
        } catch (Redirect $r) {
            Page::end();
            if (!$r->external) {
                $this->refuseOtherSite($r->url);
            }
            return self::redirect($r->url, $r->status);
        } catch (NotFound) {
            Page::end();
            if ($status === 404) {
                return self::plainNotFound(); // the NotFound page itself called Page::notFound()
            }
            $this->islands->reset('pe-' . bin2hex(random_bytes(3)) . '-');
            return $this->renderNotFound($routes, $path);
        }
        $meta = Page::end();

        return new Response($meta['status'], [
            'Content-Type' => 'text/html; charset=utf-8',
            'Vary' => 'X-Lyn-Navigate',
        ], $this->document(self::slot('', $content->html)->html, $layouts, $meta));
    }

    private function renderNotFound(RouteTable $routes, string $path): Response
    {
        $component = $routes->notFound();
        if ($component === null) {
            return self::plainNotFound();
        }
        return $this->render($routes, $path, $component, [], $routes->notFoundLayouts(), 404);
    }

    /**
     * @param list<string> $layouts
     * @param array{title: string|null, titleLayer: int, status: int, head: list<string>} $meta
     */
    private function document(string $body, array $layouts, array $meta): string
    {
        $project = $this->islands->project();
        $navigation = $project->navigation();
        $nonce = $this->islands->nonce();
        $nonceAttr = $nonce !== null ? ' nonce="' . Html::escape($nonce) . '"' : '';
        // The runtime is needed on every page when the browser navigates, even pages without islands
        $hmr = $this->islands->hmrUrl();
        $scripts = $this->islands->scripts(null, $navigation === 'spa' || $hmr !== null, $navigation === 'spa');

        $head = [
            '<meta charset="utf-8">',
            '<meta name="viewport" content="width=device-width, initial-scale=1">',
            '<title>' . Html::escape($meta['title'] ?? $project->title()) . '</title>',
            '<meta name="lyn-navigation" content="' . $navigation . '">',
            '<meta name="lyn-layouts" content="' . Html::escape(implode(',', $layouts)) . '">',
            '<meta name="lyn-version" content="' . Html::escape(Islands::runtimeVersion($project->cacheDir())) . '">',
            '<meta name="lyn-rpc" content="' . Html::escape($this->islands->rpcPath()) . '">',
            '<style' . $nonceAttr . '>lyn-slot{display:contents}</style>',
        ];
        if ($layouts !== [] && preg_match('/\bkind: ?"title"/', $scripts) === 1) {
            // A title that follows state: the browser asks which layout's slot holds the one that counts ('': no slot)
            $head[] = '<meta name="title-slot" content="' . Html::escape(array_reverse($layouts)[$meta['titleLayer']] ?? '') . '">';
        }
        if ($hmr !== null) {
            $head[] = '<meta name="lyn-hmr" content="' . Html::escape($hmr) . '">';
        }
        if (ComponentRegistry::asksForPermissions() && \Lyn\Permissions::isActive()) {
            $permsJson = json_encode(\Lyn\Permissions::effectivePermissions(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
            $head[] = '<meta name="lyn-permissions" content="' . Html::escape($permsJson) . '">';
        }
        if ($this->head !== null) {
            $head[] = ($this->head)();
        }
        foreach ($meta['head'] as $html) {
            $head[] = $html;
        }

        return "<!DOCTYPE html>\n<html lang=\"" . Html::escape($this->lang) . "\">\n<head>\n" . implode("\n", $head)
            . "\n</head>\n<body>\n" . $body . "\n" . $scripts . "</body>\n</html>\n";
    }

    private static function slot(string $layout, string $html): RawHtml
    {
        return new RawHtml('<lyn-slot data-pe-slot="' . Html::escape($layout) . '">' . $html . '</lyn-slot>');
    }

    /**
     * A page's one URL: no trailing slash and no empty segments ('//'). The result always starts with one '/'
     * followed by something other than '/' or a backslash (encoded as %5C), so a redirect to it stays on this
     * site: browsers read a Location of '//evil.com', or '/' and a backslash, as another site.
     */
    private static function canonicalPath(string $path): string
    {
        $canonical = rtrim((string) preg_replace('#/{2,}#', '/', $path), '/');
        return $canonical === '' ? '/' : str_replace('\\', '%5C', $canonical);
    }

    /**
     * Page::redirect() goes only to this site unless told external: true, so a `?next=` taken from a link someone
     * sent can't send visitors to another one (an open redirect).
     *
     * @throws \InvalidArgumentException
     */
    private function refuseOtherSite(string $url): void
    {
        $target = Redirect::targetHost($url);
        if ($target === null) {
            return;
        }
        $host = (string) ($this->request?->header('host') ?? ($_SERVER['HTTP_HOST'] ?? ''));
        $here = Redirect::targetHost('//' . $host);
        if ($target === '' || $target !== $here) {
            throw new \InvalidArgumentException("Page::redirect() to another site ('" . substr($url, 0, 100)
                . "'): pass external: true when that is meant, and never with a URL taken from the request");
        }
    }

    private static function redirect(string $url, int $status): Response
    {
        return new Response($status, ['Location' => $url, 'Content-Type' => 'text/plain; charset=utf-8'], 'Redirecting to ' . $url);
    }

    private static function plainNotFound(): Response
    {
        return new Response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not Found');
    }
}
