<?php

declare(strict_types=1);

namespace Lyn\Integration;

use Closure;
use Lyn\Project;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Html;
use Lyn\Runtime\RawHtml;

/**
 * Puts Lyn components into pages rendered by something else (Blade, Twig, plain PHP templates):
 * render() components where they go, then add scripts() at the end of the body, or let inject() do it.
 *
 * One instance serves one request at a time; call reset() at the start of each request (long-running
 * servers such as Octane or RoadRunner reuse the process).
 */
final class Islands
{
    private bool $booted = false;
    /** @var \WeakReference<object>|null the request the project was last brought up to date for */
    private ?\WeakReference $bootedFor = null;
    private bool $scriptsEmitted = false;

    /**
     * @param string $rpcPath where the browser sends server function calls
     * @param string $runtimeUrl where the browser loads runtime/lyn.js from (null: inline it)
     * @param (Closure(): ?string)|null $nonce the Content-Security-Policy nonce for script tags, if any
     */
    private ?string $hmrUrl = null;

    public function __construct(
        private readonly Project $project,
        private readonly string $rpcPath = '/_lyn/rpc',
        private readonly ?string $runtimeUrl = '/_lyn/lyn.js',
        private readonly ?Closure $nonce = null,
    ) {
    }

    public function project(): Project
    {
        return $this->project;
    }

    /** @param string $idPrefix island ids start with it ('pe-'); give each page render its own to keep them unique */
    public function reset(string $idPrefix = 'pe-'): void
    {
        $this->booted = false;
        $this->scriptsEmitted = false;
        ComponentRegistry::resetRenderSession($idPrefix);
    }

    /** The Content-Security-Policy nonce for this request, if one is configured. */
    public function nonce(): ?string
    {
        $nonce = $this->nonce !== null ? ($this->nonce)() : null;
        return $nonce === '' ? null : $nonce;
    }

    /** Turns on hot reloading (development only): the browser polls this URL for source changes. */
    public function hmr(?string $url): self
    {
        $this->hmrUrl = $url;
        return $this;
    }

    public function hmrUrl(): ?string
    {
        return $this->hmrUrl;
    }

    public function rpcPath(): string
    {
        return $this->rpcPath;
    }

    /**
     * Renders a component. $component is its fully qualified name, or a short name only one component has.
     */
    public function render(string $component, array $props = [], mixed $children = null): RawHtml
    {
        $this->boot();
        return ComponentRegistry::render($this->project->resolveComponentName($component), $props, $children);
    }

    /** Whether interactive components were rendered and their scripts are not on the page yet. */
    public function needsScripts(): bool
    {
        return !$this->scriptsEmitted && ComponentRegistry::collectScripts() !== '';
    }

    /**
     * The script tags for the interactive components rendered so far ('' if there are none): the runtime,
     * then the components. Put it before </body>, after every component. With $always, the runtime is
     * included even without interactive components (pages navigating in the browser need it); with $spa, the
     * navigation part is too.
     */
    public function scripts(?string $nonce = null, bool $always = false, bool $spa = false): string
    {
        $chunks = ComponentRegistry::scriptChunks();
        $this->scriptsEmitted = true;
        if ($chunks === [] && !$always) {
            return '';
        }

        $nonce ??= $this->nonce();
        $nonceAttr = $nonce !== null && $nonce !== '' ? ' nonce="' . Html::escape($nonce) . '"' : '';

        // The core, then the parts this page uses (each its own cacheable file)
        $parts = BrowserRuntime::parts($spa, $this->hmrUrl !== null);
        if ($this->runtimeUrl === null) {
            $code = self::runtimeSource();
            foreach ($parts as $part) {
                $code .= "\n" . BrowserRuntime::source($part);
            }
            $runtime = '<script data-lyn-runtime' . $nonceAttr . ">\n" . self::safeInline($code) . "\n</script>";
        } else {
            $separator = str_contains($this->runtimeUrl, '?') ? '&' : '?';
            $version = 'v=' . self::runtimeVersion($this->project->cacheDir());
            $runtime = '';
            foreach ([null, ...$parts] as $part) {
                $query = $part === null ? $version : 'part=' . $part . '&' . $version;
                $runtime .= ($runtime === '' ? '' : "\n") . '<script data-lyn-runtime src="' . Html::escape($this->runtimeUrl . $separator . $query) . '"' . $nonceAttr . '></script>';
            }
        }

        $config = 'window.__lyn && (window.__lyn.rpcUrl = ' . json_encode($this->rpcPath, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ");\n";
        if ($this->hmrUrl !== null) {
            $config .= 'window.__lyn && window.__lyn.hot(' . json_encode($this->hmrUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ");\n";
        }
        // The components' code: one script, or while debugging (ComponentRegistry::debug()), one per component
        $html = $runtime;
        foreach ($chunks === [] ? [''] : $chunks as $i => $chunk) {
            $html .= "\n<script data-lyn-components" . $nonceAttr . ">\n" . ($i === 0 ? $config : '') . self::safeInline($chunk) . "\n</script>";
        }
        return $html . "\n";
    }

    /**
     * Adds scripts() to an HTML document before </body> if components need them and they're not there yet.
     */
    public function inject(string $html): string
    {
        if (!$this->needsScripts()) {
            return $html;
        }
        $scripts = $this->scripts();
        $pos = strripos($html, '</body>');
        return $pos === false ? $html . $scripts : substr($html, 0, $pos) . $scripts . substr($html, $pos);
    }

    /** The core runtime (null), or one of its parts ('nav', 'hmr'). */
    public static function runtimeSource(?string $part = null): string
    {
        return BrowserRuntime::source($part);
    }

    public static function runtimePath(): string
    {
        return BrowserRuntime::path();
    }

    /** Changes with the runtime's files, for cache busting (?v=...); see BrowserRuntime::version(). */
    public static function runtimeVersion(?string $cacheDir = null): string
    {
        return BrowserRuntime::version($cacheDir);
    }

    /**
     * Brings the project up to date once per request: reset() starts a new one, unless $request says that it is still
     * the same (App asks the endpoints first, then the pages).
     */
    public function boot(?object $request = null): void
    {
        if ($request === null ? !$this->booted : $this->bootedFor?->get() !== $request) {
            $this->project->boot();
            $this->bootedFor = $request !== null ? \WeakReference::create($request) : null;
        }
        $this->booted = true;
    }

    /** Never let script text end the <script> element early. */
    private static function safeInline(string $js): string
    {
        return str_ireplace(['</script', '<!--'], ['<\/script', '<\!--'], $js);
    }
}
