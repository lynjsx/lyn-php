<?php

declare(strict_types=1);

namespace Lyn\Routing;

use Closure;
use Lyn\Compiler\CompileError;
use Lyn\Compiler\Project\Symbol;
use Lyn\Compiler\Project\SymbolTable;
use Lyn\Compiler\SourceFile;

/**
 * The pages of a project and their URLs.
 *
 * In the pages folder, a file's place gives its URL: Index.lyn is the folder's own URL, About.lyn is
 * /about, Blog/Post.lyn is /blog/post, and the page component's required parameters follow as segments
 * (Post(string $slug) is /blog/post/{slug}). Layout.lyn wraps every page in its folder and below, and
 * NotFound.lyn renders unknown URLs. #[Route('/any/{path}')] on a component gives it a URL of its own.
 *
 * #[Route('/api/x', method: 'POST')] on a plain function makes it a JSON endpoint (see Endpoints).
 */
final class RouteTable
{
    /** @var list<PageRoute> in matching order: literal segments before parameters */
    private array $routes = [];

    /** @var array<string, PageRoute> lowercase component name => route */
    private array $byComponent = [];

    /** @var list<EndpointRoute> in matching order: literal segments before parameters */
    private array $endpoints = [];

    /** @var list<CompileError> */
    private array $problems = [];

    private ?string $notFound = null;

    /** @var list<string> */
    private array $notFoundLayouts = [];

    /** @var (Closure(string): void)|null loads a page component's compiled file (to read its defaults) */
    private ?Closure $load = null;

    /**
     * @param string|null $pagesDir the pages folder (absolute), or null for routes from #[Route] only
     * @param Closure(string): string $displayPath
     * @param (Closure(string): void)|null $load loads a component's compiled file
     */
    public static function build(SymbolTable $table, ?string $pagesDir, Closure $displayPath, ?Closure $load = null): self
    {
        $self = new self();
        $self->load = $load;
        $pagesDir = $pagesDir !== null ? rtrim($pagesDir, DIRECTORY_SEPARATOR) : null;
        $inPages = static fn (string $path): bool => $pagesDir !== null && str_starts_with($path, $pagesDir . DIRECTORY_SEPARATOR);

        $components = array_values(array_filter($table->all(), static fn (Symbol $s): bool => $s->isComponent()));
        usort($components, static fn (Symbol $a, Symbol $b): int => [$a->path, $a->offset] <=> [$b->path, $b->offset]);

        // Layouts by folder, and the 404 page
        $layouts = [];
        $fileComponents = [];
        foreach ($components as $symbol) {
            $fileComponents[$symbol->path][strtolower($symbol->shortName())] = $symbol;
        }
        foreach ($fileComponents as $path => $byName) {
            if (!$inPages($path)) {
                continue;
            }
            $base = SourceFile::name($path);
            if ($base === 'Layout') {
                $layout = $byName['layout'] ?? null;
                if ($layout === null) {
                    $self->problem(basename($path) . ' in the pages folder must declare the component Layout', $path, 0, $displayPath);
                    continue;
                }
                if (!in_array('children', array_column($layout->params, 'name'), true)) {
                    $self->problem('A layout receives the page as $children: declare it as Layout(mixed $children)', $path, $layout->offset, $displayPath);
                }
                foreach ($layout->params as $param) {
                    if ($param['name'] !== 'children' && !$param['optional']) {
                        $self->problem("A layout only receives \$children, so \${$param['name']} needs a default value", $path, $layout->offset, $displayPath);
                    }
                }
                $layouts[dirname($path)] = $layout->fqn;
            } elseif ($base === 'NotFound' && dirname($path) === $pagesDir && isset($byName['notfound'])) {
                $self->notFound = $byName['notfound']->fqn;
            } elseif (preg_match('/^[A-Z][A-Za-z0-9]*$/', $base) && !isset($byName[strtolower($base)])) {
                $self->problem(basename($path) . " is in the pages folder, so it should declare the page component {$base}", $path, 0, $displayPath);
            }
        }

        $layoutsFor = static function (string $file) use ($layouts, $pagesDir, $inPages): array {
            if ($pagesDir === null) {
                return [];
            }
            if (!$inPages($file)) {
                return isset($layouts[$pagesDir]) ? [$layouts[$pagesDir]] : [];
            }
            $chain = [];
            $dir = $pagesDir;
            if (isset($layouts[$dir])) {
                $chain[] = $layouts[$dir];
            }
            $rel = substr(dirname($file), strlen($pagesDir));
            foreach (array_filter(explode(DIRECTORY_SEPARATOR, $rel), static fn (string $s): bool => $s !== '') as $part) {
                $dir .= DIRECTORY_SEPARATOR . $part;
                if (isset($layouts[$dir])) {
                    $chain[] = $layouts[$dir];
                }
            }
            return $chain;
        };
        if ($self->notFound !== null) {
            $self->notFoundLayouts = $layoutsFor($pagesDir . DIRECTORY_SEPARATOR . 'NotFound.lyn');
        }

        $byShape = [];
        foreach ($components as $symbol) {
            $explicit = $symbol->route !== null;
            if ($explicit) {
                $path = $symbol->route;
            } elseif ($inPages($symbol->path) && SourceFile::name($symbol->path) === $symbol->shortName()
                && !in_array($symbol->shortName(), ['Layout', 'NotFound'], true)) {
                $path = self::autoPath($symbol, $pagesDir);
            } else {
                continue;
            }

            $route = new PageRoute($path, $symbol->fqn, $symbol->params, $layoutsFor($symbol->path), $symbol->path, $symbol->offset, $explicit);
            if (!$self->checkParams($route, $displayPath)) {
                continue;
            }
            $shape = $route->shape();
            if (isset($byShape[$shape])) {
                $other = $byShape[$shape];
                $self->problem("<{$symbol->shortName()}> and <{$other->component}> ({$displayPath($other->file)}) both want the URL {$route->path}", $symbol->path, $symbol->offset, $displayPath);
                continue;
            }
            $byShape[$shape] = $route;
            $self->routes[] = $route;
            $self->byComponent[strtolower($symbol->fqn)] = $route;
        }

        $order = static fn (PageRoute|EndpointRoute $r): string => implode('', array_map(static fn (?string $l): string => $l === null ? '1' : '0', $r->literals));
        usort($self->routes, static fn (PageRoute $a, PageRoute $b): int => [$order($a), $a->path] <=> [$order($b), $b->path]);

        // JSON endpoints: #[Route] on plain functions
        $functions = array_values(array_filter($table->all(), static fn (Symbol $s): bool => !$s->isComponent() && $s->route !== null));
        usort($functions, static fn (Symbol $a, Symbol $b): int => [$a->path, $a->offset] <=> [$b->path, $b->offset]);
        $byMethodShape = [];
        foreach ($functions as $symbol) {
            $endpoint = new EndpointRoute($symbol->method ?? 'GET', $symbol->route, $symbol->fqn, $symbol->params, $symbol->path, $symbol->offset);
            if (!$self->checkEndpointParams($endpoint, $displayPath)) {
                continue;
            }
            $key = $endpoint->method . ' ' . $endpoint->shape();
            if (isset($byMethodShape[$key])) {
                $other = $byMethodShape[$key];
                $self->problem("{$symbol->shortName()}() and {$other->function}() ({$displayPath($other->file)}) both answer {$endpoint->method} {$endpoint->path}", $symbol->path, $symbol->offset, $displayPath);
                continue;
            }
            if ($endpoint->method === 'GET' && isset($byShape[$endpoint->shape()])) {
                $page = $byShape[$endpoint->shape()];
                $self->problem("{$symbol->shortName()}() answers GET {$endpoint->path}, which is the URL of the page <{$page->component}> ({$displayPath($page->file)})", $symbol->path, $symbol->offset, $displayPath);
                continue;
            }
            $byMethodShape[$key] = $endpoint;
            $self->endpoints[] = $endpoint;
        }
        usort($self->endpoints, static fn (EndpointRoute $a, EndpointRoute $b): int => [$order($a), $a->path, $a->method] <=> [$order($b), $b->path, $b->method]);
        return $self;
    }

    /** @return list<EndpointRoute> */
    public function endpoints(): array
    {
        return $this->endpoints;
    }

    /**
     * The endpoints whose pattern matches a URL path, by method (the first match for each), with the
     * arguments the path gives.
     *
     * @return array<string, array{0: EndpointRoute, 1: array<string, mixed>}> method => endpoint and path arguments
     */
    public function matchEndpoints(string $path): array
    {
        $segments = array_map('rawurldecode', PageRoute::segments($path));
        $found = [];
        foreach ($this->endpoints as $endpoint) {
            if (isset($found[$endpoint->method])) {
                continue;
            }
            $args = $endpoint->match($segments);
            if ($args !== null) {
                $found[$endpoint->method] = [$endpoint, $args];
            }
        }
        return $found;
    }

    /** @return list<PageRoute> */
    public function all(): array
    {
        return $this->routes;
    }

    /** @return list<CompileError> */
    public function problems(): array
    {
        return $this->problems;
    }

    /**
     * The page for a URL path ('/blog/post/hello') and query, with its props.
     *
     * @param array<string, mixed> $query
     * @return array{0: PageRoute, 1: array<string, mixed>}|null
     */
    public function match(string $path, array $query = []): ?array
    {
        $segments = array_map('rawurldecode', PageRoute::segments($path));
        foreach ($this->routes as $route) {
            $props = $route->match($segments, $query);
            if ($props !== null) {
                return [$route, $props];
            }
        }
        return null;
    }

    public function forComponent(string $component): ?PageRoute
    {
        return $this->byComponent[strtolower(ltrim($component, '\\'))] ?? null;
    }

    /** @param array<string, mixed> $props */
    public function url(string $component, array $props = []): string
    {
        $route = $this->forComponent($component);
        if ($route === null) {
            throw new \InvalidArgumentException("<{$component}> is not a page: put it in the pages folder or give it #[Route('/path')]");
        }
        return $route->url($props, $this->load);
    }

    /** @return (Closure(string): void)|null */
    public function loader(): ?Closure
    {
        return $this->load;
    }

    /** The NotFound page component, if the pages folder has one. */
    public function notFound(): ?string
    {
        return $this->notFound;
    }

    /** @return list<string> */
    public function notFoundLayouts(): array
    {
        return $this->notFoundLayouts;
    }

    /**
     * Serializes a problem-free RouteTable into a plain OPcache-friendly PHP array.
     *
     * @return array<string, mixed>
     */
    public function toCacheArray(): array
    {
        return [
            'routes' => array_map(static fn (PageRoute $r): array => [
                'path' => $r->path,
                'component' => $r->component,
                'params' => $r->params,
                'layouts' => $r->layouts,
                'file' => $r->file,
                'offset' => $r->offset,
                'explicit' => $r->explicit,
            ], $this->routes),
            'endpoints' => array_map(static fn (EndpointRoute $e): array => [
                'method' => $e->method,
                'path' => $e->path,
                'function' => $e->function,
                'params' => $e->params,
                'file' => $e->file,
                'offset' => $e->offset,
            ], $this->endpoints),
            'notFound' => $this->notFound,
            'notFoundLayouts' => $this->notFoundLayouts,
        ];
    }

    /**
     * Rehydrates a RouteTable directly from a cached OPcache array (skips reflection/sorting/validation).
     *
     * @param array<string, mixed> $data
     * @param (Closure(string): void)|null $load
     */
    public static function fromCacheArray(array $data, ?Closure $load = null): self
    {
        $self = new self();
        $self->load = $load;
        $self->notFound = isset($data['notFound']) && is_string($data['notFound']) ? $data['notFound'] : null;
        $self->notFoundLayouts = is_array($data['notFoundLayouts'] ?? null) ? array_values($data['notFoundLayouts']) : [];
        foreach ($data['routes'] ?? [] as $r) {
            $route = new PageRoute(
                $r['path'],
                $r['component'],
                $r['params'],
                $r['layouts'],
                $r['file'],
                $r['offset'],
                $r['explicit'],
            );
            $self->routes[] = $route;
            $self->byComponent[strtolower($route->component)] = $route;
        }
        foreach ($data['endpoints'] ?? [] as $e) {
            $self->endpoints[] = new EndpointRoute(
                $e['method'],
                $e['path'],
                $e['function'],
                $e['params'],
                $e['file'],
                $e['offset'],
            );
        }
        return $self;
    }

    /** Blog/PostList.lyn => /blog/post-list, then {param} for each required parameter. */
    private static function autoPath(Symbol $symbol, string $pagesDir): string
    {
        $rel = substr(dirname($symbol->path), strlen($pagesDir));
        $parts = array_values(array_filter(explode(DIRECTORY_SEPARATOR, $rel), static fn (string $s): bool => $s !== ''));
        if ($symbol->shortName() !== 'Index') {
            $parts[] = $symbol->shortName();
        }
        $segments = array_map(static fn (string $p): string => strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '-', $p)), $parts);
        foreach ($symbol->params as $param) {
            if (!$param['optional'] && !$param['variadic']) {
                $segments[] = '{' . $param['name'] . '}';
            }
        }
        return '/' . implode('/', $segments);
    }

    /** A URL can only fill parameters with strings, numbers, booleans and (from the query) arrays. */
    private function checkParams(PageRoute $route, Closure $displayPath): bool
    {
        $ok = true;
        foreach ($route->params as $param) {
            $inPath = in_array($param['name'], $route->placeholders, true);
            $types = array_map(static fn (string $t): string => strtolower(ltrim(trim($t), '?\\')), explode('|', $param['type'] === '' ? 'mixed' : $param['type']));
            $allowed = $inPath ? ['string', 'int', 'float', 'bool', 'mixed', 'null', 'true', 'false'] : ['string', 'int', 'float', 'bool', 'mixed', 'array', 'iterable', 'null', 'true', 'false'];
            $bad = array_diff($types, $allowed);
            if ($param['variadic'] || $param['byRef'] || $bad !== []) {
                $what = $param['variadic'] ? 'is variadic' : ($param['byRef'] ? 'is by reference' : 'has type ' . $param['type']);
                $where = $inPath ? 'the path' : 'the query string';
                $this->problem("<{$route->component}> is the page for {$route->path}, so \${$param['name']} comes from {$where}, but it {$what}. Use string, int, float or bool" . ($inPath ? '' : ', or array'), $route->file, $route->offset, $displayPath);
                $ok = false;
            }
        }
        return $ok;
    }

    /**
     * The path fills parameters with strings, numbers and booleans; the query string also with arrays; a JSON
     * body with anything JSON has.
     */
    private function checkEndpointParams(EndpointRoute $endpoint, Closure $displayPath): bool
    {
        $ok = true;
        $label = "{$endpoint->method} {$endpoint->path}";
        foreach ($endpoint->params as $param) {
            $inPath = in_array($param['name'], $endpoint->placeholders, true);
            $types = array_map(static fn (string $t): string => strtolower(ltrim(trim($t), '?\\')), explode('|', $param['type'] === '' ? 'mixed' : $param['type']));
            [$where, $allowed, $use] = match (true) {
                $inPath => ['the path', ['string', 'int', 'float', 'bool', 'mixed', 'null', 'true', 'false'], 'string, int, float or bool'],
                $endpoint->takesBody() => ['the JSON body', ['string', 'int', 'float', 'bool', 'mixed', 'array', 'null', 'true', 'false', 'request', 'lyn\\http\\request', 'uploadedfile', 'lyn\\http\\uploadedfile'], 'string, int, float, bool, array or mixed'],
                default => ['the query string', ['string', 'int', 'float', 'bool', 'mixed', 'array', 'null', 'true', 'false', 'request', 'lyn\\http\\request'], 'string, int, float, bool or array'],
            };
            $bad = array_diff($types, $allowed);
            if ($param['variadic'] || $param['byRef'] || $bad !== []) {
                $what = $param['variadic'] ? 'is variadic' : ($param['byRef'] ? 'is by reference' : 'has type ' . $param['type']);
                $this->problem("{$endpoint->function}() answers {$label}, so \${$param['name']} comes from {$where}, but it {$what}. Use {$use}", $endpoint->file, $endpoint->offset, $displayPath);
                $ok = false;
            }
        }
        return $ok;
    }

    private function problem(string $message, string $path, int $offset, Closure $displayPath): void
    {
        $error = new CompileError($message, $offset);
        $source = @file_get_contents($path);
        $this->problems[] = $source === false ? $error->withPath($displayPath($path)) : $error->withLocation($source, $displayPath($path));
    }
}
