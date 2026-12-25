<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use ReflectionFunction;
use RuntimeException;

final class ComponentRegistry
{
    /** @var array<string, array{name: string, fn: callable, noParams?: bool}> lowercase name => declared name and function */
    private static array $components = [];

    /** @var array<string, string> */
    private static array $compiledScripts = [];

    /** @var array<string, string> readable code with a source map, by component (see debug()) */
    private static array $debugScripts = [];

    private static bool $debug = false;

    /** @var array<string, bool> */
    private static array $usedComponents = [];

    /** @var ComponentContext[] */
    private static array $contextStack = [];

    /**
     * How deep components may nest (a component inside itself, a tree): deeper, the render fails with an error
     * that says so, a 500 for that request only, before PHP runs out of memory or stack.
     */
    public const MAX_DEPTH = 10_000;

    private static int $instanceCounter = 0;

    /** Island ids are this prefix and a counter. Pages use a random one, so ids stay unique across navigations. */
    private static string $idPrefix = 'pe-';

    private static bool $expectingRenderEntry = false;

    /** How many components being rendered are inside markup the browser re-renders (see ComponentContext::$plain) */
    private static int $plainDepth = 0;

    /** @see liveCursor() */
    private static ?int $liveCursor = null;

    public static function reset(): void
    {
        self::$components = [];
        self::$compiledScripts = [];
        self::$debugScripts = [];
        self::$usedComponents = [];
        self::$contextStack = [];
        self::$instanceCounter = 0;
        self::$idPrefix = 'pe-';
        self::$expectingRenderEntry = false;
        self::$plainDepth = 0;
        self::$liveCursor = null;
    }

    public static function resetRenderSession(string $idPrefix = 'pe-'): void
    {
        self::$usedComponents = [];
        self::$contextStack = [];
        self::$instanceCounter = 0;
        self::$idPrefix = $idPrefix;
        self::$expectingRenderEntry = false;
        self::$plainDepth = 0;
        self::$liveCursor = null;
    }

    public static function consumeRenderEntry(): bool
    {
        if (!self::$expectingRenderEntry) {
            return false;
        }
        self::$expectingRenderEntry = false;
        return true;
    }

    /**
     * @param string|null $compiledJs the component's browser code, minified
     * @param string|null $debugJs the same code readable, named for DevTools and with a source map to the .lyn file
     */
    public static function register(string $name, ?callable $callable = null, ?string $compiledJs = null, ?string $debugJs = null, bool $noParams = false): void
    {
        if ($callable !== null) {
            self::$components[strtolower($name)] = ['name' => $name, 'fn' => $callable, 'noParams' => $noParams];
        }
        if ($compiledJs !== null && $compiledJs !== '') {
            self::$compiledScripts[$name] = $compiledJs;
        }
        if ($debugJs !== null && $debugJs !== '') {
            self::$debugScripts[$name] = $debugJs;
        }
    }

    /**
     * Pages get the components' code for debugging: readable, each component its own script that DevTools lists
     * under its .lyn file, where breakpoints and `debugger;` stop (lyn serve turns this on).
     */
    public static function debug(bool $on = true): void
    {
        self::$debug = $on;
    }

    /** Never in production: the source maps carry the .lyn source, server code included. */
    public static function isDebug(): bool
    {
        return self::$debug && !\Lyn\Config\Env::isProduction();
    }

    public static function isCapitalizedComponentName(string $name): bool
    {
        $short = str_contains($name, '\\')
            ? substr($name, strrpos($name, '\\') + 1)
            : $name;

        return $short !== '' && ctype_upper($short[0]);
    }

    public static function currentContext(): ?ComponentContext
    {
        if (self::$contextStack === []) {
            return null;
        }

        return self::$contextStack[array_key_last(self::$contextStack)];
    }

    /**
     * The number of the newest live event when the first component with live() values began: from there on the page asks
     * for events. Taken before any of these values is read (compiled code calls this first), else a change in between
     * would never be heard of; and once for all of them, for what a component read and passes to the ones inside it.
     */
    public static function liveCursor(): int
    {
        try {
            return self::$liveCursor ??= \Lyn\Live\Live::latestCursor();
        } catch (\Throwable $e) {
            // Redis is down, say. The page has what it needs to be shown; it asks for all events there are once they
            // can be read again
            ErrorLog::write('[lyn] Live: the number of the newest event could not be read. ' . $e::class . ': ' . $e->getMessage());
            return self::$liveCursor = 0;
        }
    }

    /**
     * Calls a server function for markup that updates in the browser, and records the result in the component
     * being rendered so the browser starts with it (compiled code calls this; see ComponentContext::recordCall).
     */
    public static function remember(string $fqn, callable $fn, mixed ...$args): mixed
    {
        $context = self::currentContext();
        if ($context === null) {
            return $fn(...$args);
        }
        $result = $context->askOnce($fqn, $fn, $args);
        $context->recordCall($fqn, $args, $result);
        return $result;
    }

    /**
     * @param bool $inBlock rendered inside markup the browser re-renders: the browser takes it over, and every
     *        component inside it (see ComponentContext::$plain)
     */
    /**
     * remember() for a component the browser takes over (see ComponentContext::$plain): the function can't run in the
     * browser, which renders the component again, so the page carries what it gave. Elsewhere, just the call.
     */
    public static function rememberIfTakenOver(string $fqn, callable $fn, mixed ...$args): mixed
    {
        $context = self::currentContext();
        if ($context === null) {
            return $fn(...$args);
        }
        $result = $context->askOnce($fqn, $fn, $args);
        if ($context->plain) {
            $context->recordCall($fqn, $args, $result);
        }
        return $result;
    }

    public static function render(string $name, array $props = [], mixed $children = null, bool $inBlock = false): RawHtml
    {
        if (!self::isCapitalizedComponentName($name)) {
            throw new RuntimeException("Component '{$name}' must start with an uppercase letter.");
        }

        $name = ltrim($name, '\\');
        $entry = self::$components[strtolower($name)] ?? null;
        if ($entry === null && Loader::loadComponent($name)) {
            $entry = self::$components[strtolower($name)] ?? null;
        }
        if ($entry !== null) {
            $name = $entry['name'];
            $fn = $entry['fn'];
            $noParams = (bool) ($entry['noParams'] ?? false);
        } elseif (function_exists($name)) {
            $fn = $name;
            $noParams = false;
        } else {
            throw new RuntimeException("Component '{$name}' is not defined.");
        }

        // Enforce #[Auth] and #[Permission(...)] on the component before rendering (a page's were checked already)
        $ref = new ReflectionFunction(\Closure::fromCallable($fn));
        foreach ($ref->getAttributes(\Lyn\Auth::class) as $authAttr) {
            /** @var \Lyn\Auth $auth */
            $auth = $authAttr->newInstance();
            if (\Lyn\Auth::guest() || ($auth->ability !== null && !\Lyn\Auth::can($auth->ability))) {
                return new RawHtml('');
            }
        }
        foreach ($ref->getAttributes(\Lyn\Permission::class) as $permAttr) {
            /** @var \Lyn\Permission $perm */
            $perm = $permAttr->newInstance();
            if ($perm->enforce && !\Lyn\Permissions::allowed($perm->key)) {
                return new RawHtml($perm->fallback);
            }
        }

        if (count(self::$contextStack) >= self::MAX_DEPTH) {
            throw new RuntimeException("<{$name}> is nested more than " . self::MAX_DEPTH . ' components deep: a component that renders itself without end?');
        }

        if (self::$contextStack === []) {
            self::$liveCursor = null;
        }
        $instanceId = self::$idPrefix . self::$instanceCounter++;
        $plain = $inBlock || self::$plainDepth > 0;
        $context = new ComponentContext($name, $instanceId, plain: $plain);

        self::$contextStack[] = $context;
        self::$plainDepth += $plain ? 1 : 0;
        try {
            $args = $noParams ? [] : self::bindArguments($fn, $props, $children, $context);
            self::$expectingRenderEntry = true;
            $result = $fn(...$args);
        } finally {
            self::$expectingRenderEntry = false;
            self::$plainDepth -= $plain ? 1 : 0;
            array_pop(self::$contextStack);
        }
        if ($plain && $context->calls() !== []) {
            self::currentContext()?->mergeCalls($context->calls()); // the browser's first render uses them too
        }

        if ($result instanceof RawHtml) {
            $raw = $result;
        } elseif (is_array($result)) {
            $raw = new RawHtml(Html::renderChildren($result));
        } else {
            $raw = new RawHtml(Html::text($result));
        }

        if ($context->isInteractive() && !$plain) {
            self::$usedComponents[$name] = true; // (the browser code of one it takes over comes with its parent's)
        }

        return $context->wrapOutput($raw);
    }

    /**
     * The scripts of the interactive components rendered in this session, each to run in its own <script>: what
     * they use from the runtime and the components' code, or with debug() on, that first and then each component.
     *
     * @return list<string> empty when no interactive component was rendered
     */
    public static function scriptChunks(): array
    {
        if (!self::$debug) {
            $js = self::collectScripts();
            return $js === '' ? [] : [$js];
        }
        $chunks = [];
        foreach (array_keys(self::$usedComponents) as $name) {
            $code = self::$debugScripts[$name] ?? self::$compiledScripts[$name] ?? null;
            if ($code !== null) {
                $chunks[] = $code;
            }
        }
        if ($chunks === []) {
            return [];
        }
        $prelude = BrowserRuntime::prelude(implode("\n", $chunks));
        return [($prelude === '' ? '' : $prelude . "\n\n") . BrowserRuntime::debugTools(), ...$chunks];
    }

    /**
     * Whether the browser code of a component rendered so far asks what the visitor may do (is_allowed(), permission="").
     * Only then does the page carry the list of permissions: making it takes the database, which other pages don't open.
     */
    public static function asksForPermissions(): bool
    {
        foreach (array_keys(self::$usedComponents) as $name) {
            if (str_contains(self::$compiledScripts[$name] ?? '', 'is_allowed')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Collects compiled JS for all interactive components rendered during the current session
     * (or all registered scripts if $all is true).
     */
    public static function collectScripts(bool $all = false): string
    {
        $chunks = [];
        $names = $all ? array_keys(self::$compiledScripts) : array_keys(self::$usedComponents);
        foreach ($names as $name) {
            if (isset(self::$compiledScripts[$name])) {
                $chunks[] = self::$compiledScripts[$name];
            }
        }

        // What this code uses from the runtime comes first (modules, PHP functions): lyn.js doesn't carry it
        return BrowserRuntime::withComponents(implode("\n\n", $chunks));
    }

    private static function bindArguments(callable $fn, array $props, mixed $children, ComponentContext $context): array
    {
        $ref = new ReflectionFunction(\Closure::fromCallable($fn));
        $params = $ref->getParameters();

        $args = [];
        $remainingProps = $props;

        foreach ($params as $param) {
            $paramName = $param->getName();

            if ($paramName === 'children') {
                $val = $children ?? ($remainingProps['children'] ?? ($param->isDefaultValueAvailable() ? $param->getDefaultValue() : null));
                unset($remainingProps['children']);
                $args[] = $val;
                continue;
            }

            if ($paramName === 'props' && count($params) === 1) {
                $args[] = $props;
                return $args;
            }

            if (array_key_exists($paramName, $remainingProps)) {
                $val = $remainingProps[$paramName];
                unset($remainingProps[$paramName]);
                $args[] = $val;
            } elseif ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
            } elseif ($param->allowsNull()) {
                $args[] = null;
            } else {
                throw new RuntimeException("Missing required prop '{$paramName}' for <{$context->componentName}>.");
            }
        }

        return $args;
    }
}
