<?php

declare(strict_types=1);

namespace Lyn\Runtime;

/**
 * Render-time state of one component instance: its state() values, the server-side values its browser code
 * reads, and the bindings rendered so far.
 */
final class ComponentContext
{
    /** @var array<string, mixed> */
    private array $state = [];

    /** @var array<string, mixed> server-side values the browser code of this instance reads (sent as "props") */
    private array $captured = [];

    /** @var array<string, array<string, mixed>|true> what the browser code on the page reads of each of them (see Reads) */
    private array $reads = [];

    /**
     * @var array<int, bool> what the server decided for the conditions of the component's ifs that read no state, by
     *      their number (see decide()). Compiled code reads it, and asks decide() for one that isn't there yet
     */
    public array $decisions = [];

    /** Whether decideLater() is asking */
    private bool $deciding = false;

    /** @var array<string, array{0: mixed, 1: array<int|string, mixed>}> what the functions that run on the server gave (see askOnce()) */
    private array $answers = [];

    /** @var array<string, mixed> results of server functions markup that updates in the browser calls, by callKey() */
    private array $calls = [];

    /** @var array<string, array{channel?: string, channels?: list<string>, cursor: int, rpc?: string, args?: list<mixed>}> live() bindings */
    private array $live = [];

    /** @var array<string, true> binding keys already rendered by this instance */
    private array $renderedBindings = [];

    /**
     * @param bool $plain rendered inside markup the browser re-renders (or inside a component rendered there): the
     *        browser renders it again and takes it over, so its HTML is plain, without the markers and element ids
     *        of an island, and it sends only its state (see wrapOutput())
     */
    public function __construct(
        public readonly string $componentName,
        public readonly string $instanceId,
        private bool $interactive = false,
        public readonly bool $plain = false,
    ) {
    }

    public function state(string $name, mixed $initial): mixed
    {
        $this->interactive = true;
        $this->assertBrowserSafe($initial, "the initial value of state \${$name}");
        $this->state[$name] = $initial;
        return $initial;
    }

    /**
     * $var = context('cart', []): state shared by every component that names the context. On the server it
     * holds the value the app set (Context::set) or the first default; in the browser, one value per page.
     * Access policies (serverOnly, allow, guard, strict) are enforced for $this->componentName.
     */
    public function context(string $name, string $key, mixed $default = null): mixed
    {
        return $this->state($name, \Lyn\Context::use($key, $default, $this->componentName));
    }

    /**
     * $var = live($channel, $initial): reactive state backed by a live subscription channel.
     * On the server it renders $initial and records the channel + starting cursor (plus optional RPC
     * refresh function & args); in the browser, `runtime/live.js` subscribes to `/_lyn/live`.
     *
     * @param list<mixed> $rpcArgs
     */
    public function live(string $name, string $channel, mixed $initial = null, ?string $rpc = null, array $rpcArgs = []): mixed
    {
        $value = $this->state($name, $initial);
        $entry = [
            'channel' => $channel,
            'cursor' => ComponentRegistry::liveCursor(),
        ];
        if ($rpc !== null && $rpc !== '') {
            $this->assertBrowserSafe($rpcArgs, "arguments of live() refresh function {$rpc}()");
            $entry['rpc'] = $rpc;
            $entry['args'] = array_values($rpcArgs);
        }
        $this->live[$name] = $entry;
        return $value;
    }

    /**
     * $var = live(list_orders()): 1-argument form that automatically discovers the DB table(s) and row IDs
     * queried by $loader during SSR via `Live::trackReads()`, with zero manual channel names.
     *
     * @param \Closure(): mixed $loader
     * @param list<mixed> $rpcArgs
     */
    public function liveAuto(string $name, \Closure $loader, ?string $rpc = null, array $rpcArgs = []): mixed
    {
        $cursor = ComponentRegistry::liveCursor();
        [$initial, $channels] = \Lyn\Live\Live::trackReads($loader);
        $value = $this->state($name, $initial);
        if ($channels !== []) {
            $entry = [
                'channels' => $channels,
                'cursor' => $cursor,
            ];
            if ($rpc !== null && $rpc !== '') {
                $this->assertBrowserSafe($rpcArgs, "arguments of live() refresh function {$rpc}()");
                $entry['rpc'] = $rpc;
                $entry['args'] = array_values($rpcArgs);
            }
            $this->live[$name] = $entry;
        }
        return $value;
    }

    /**
     * Records the result of a server function that markup updating in the browser calls, so the browser has it
     * without asking (it asks the server again when the arguments change).
     *
     * @param array<int|string, mixed> $args
     */
    public function recordCall(string $fqn, array $args, mixed $result): void
    {
        try {
            $this->assertBrowserSafe($result, "the result of {$fqn}()");
        } catch (\RuntimeException) {
            return; // the browser asks for it, and gets the error its call makes
        }
        $this->calls[self::callKey($fqn, $args)] = $result;
    }

    /** What identifies a call in the browser too: the function and its arguments as JSON. */
    public static function callKey(string $fqn, array $args): string
    {
        return $fqn . ':' . json_encode(Json::finite($args), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Records server-side variables that browser code (handlers, reactive markup) reads, for the page to carry.
     *
     * @param array<string, mixed> $values
     * @param array<string, array<string, mixed>> $reads what it reads of the values it doesn't read whole ($row['id']
     *        from each row of $rows): the page gets only that, not every column of every row (see Reads)
     * @param list<array{0: array<string, mixed>, 1?: array<string, array<string, mixed>>}|null> $branches the same for
     *        values read only behind a condition the server decides, null where it decided the other way
     */
    public function capture(array $values = [], array $reads = [], array $branches = []): void
    {
        if ($this->plain) {
            return; // the browser computes them from the props
        }
        foreach ($values as $name => $value) {
            $what = $reads[$name] ?? true;
            if (isset($this->reads[$name]) && $this->reads[$name] !== $what) {
                $what = Reads::spread(Reads::merge($this->reads[$name], $what)); // read in another place too
            }
            $this->reads[$name] = $what;
            if ($what !== true) {
                $value = Reads::project($value, $what);
            }
            $this->assertBrowserSafe($value, "\${$name}");
            $this->captured[$name] = $value;
        }
        foreach ($branches as $branch) {
            if ($branch !== null) {
                $this->capture(...$branch);
            }
        }
    }

    /**
     * Records which way an if goes whose condition reads no state: the server decides it once, when it renders, and the
     * browser is told (it doesn't get what the condition reads, nor what only the other branch does).
     */
    public function decide(int $id, mixed $condition): bool
    {
        return $this->decisions[$id] = (bool) $condition;
    }

    /**
     * decide() for the part of a condition in markup or a handler that the server knows: `$may` in
     * `{$n < 5 && $may ? $code : ''}`. It is asked when the page is made, also where the markup didn't get to it yet, so
     * what the rest of the condition would have kept out may be missing: then the answer is no.
     *
     * @param \Closure(): mixed $condition
     */
    public function decideLater(int $id, \Closure $condition): bool
    {
        $before = $this->deciding;
        $this->deciding = true;
        try {
            return $this->decisions[$id] = (bool) @$condition();
        } catch (\Throwable) {
            return $this->decisions[$id] = false;
        } finally {
            $this->deciding = $before;
        }
    }

    /**
     * Calls a function that only runs on the server. When decideLater() asks what the markup asked already, it gets the
     * same answer: `{mayEdit($id) && $n < 5 ? $code : ''}` calls mayEdit() once.
     *
     * @param array<int|string, mixed> $args
     */
    public function askOnce(string $fqn, callable $fn, array $args): mixed
    {
        $key = $fqn;
        foreach ($args as $name => $arg) {
            if (is_object($arg)) {
                $key .= "\0{$name}:#" . spl_object_id($arg);
            } elseif (is_array($arg)) {
                $key = null; // (as long as it may be)
                break;
            } else {
                $key .= "\0{$name}:" . get_debug_type($arg) . ':' . (is_resource($arg) ? get_resource_id($arg) : (string) $arg);
            }
        }
        if ($key !== null && $this->deciding && isset($this->answers[$key])) {
            return $this->answers[$key][0];
        }
        $result = $fn(...$args);
        if ($key !== null) {
            $this->answers[$key] = [$result, $args]; // (the arguments: an object's number is only its own while it lives)
        }
        return $result;
    }

    /** Whether $condition holds for one of the rows, given as array_map() gives them. */
    public static function anyRow(\Closure $condition, mixed ...$lists): bool
    {
        $lists = array_map(static fn (mixed $list): array => is_array($list) ? array_values($list) : [], $lists);
        for ($i = 0, $n = max(array_map(count(...), $lists)); $i < $n; $i++) {
            if ($condition(...array_map(static fn (array $list): mixed => $list[$i] ?? null, $lists))) {
                return true;
            }
        }
        return false;
    }

    /** decide() for what a local is assigned (`$show = $isEditor;`, then `if ($show && $open)`): it keeps its value. */
    public function decideValue(int $id, mixed $value): mixed
    {
        $this->decisions[$id] = (bool) $value;
        return $value;
    }

    /** Captures server locals read by reactive Page::* effects and returns the rendered markup unchanged. */
    public function pageCaptures(mixed $result, array ...$captures): mixed
    {
        $this->capture(...$captures);
        return $result;
    }

    /**
     * Initializes reactive state slots for `[$data, $status, $error, $loading, $run, $progress, $errorData, $code] = call(...)`.
     * External calls never execute during SSR; the browser runtime (`runtime/call.js`) runs them on mount or trigger.
     *
     * @param array{data?: string, status?: string, error?: string, loading?: string, progress?: string, errorData?: string, code?: string} $vars
     * @param array<mixed> ...$captures what capture() takes
     * @return array{0: mixed, 1: string, 2: null, 3: bool, 4: \Closure, 5: int, 6: null, 7: int}
     */
    public function call(array $vars, mixed $initial = null, array ...$captures): array
    {
        $this->interactive = true;
        $this->capture(...$captures);
        $data = isset($vars['data']) ? $this->state($vars['data'], $initial) : $initial;
        $status = isset($vars['status']) ? $this->state($vars['status'], 'idle') : 'idle';
        $error = isset($vars['error']) ? $this->state($vars['error'], null) : null;
        $loading = isset($vars['loading']) ? $this->state($vars['loading'], false) : false;
        $progress = isset($vars['progress']) ? $this->state($vars['progress'], 0) : 0;
        $errorData = isset($vars['errorData']) ? $this->state($vars['errorData'], null) : null;
        $code = isset($vars['code']) ? $this->state($vars['code'], 0) : 0;
        return [$data, $status, $error, $loading, static fn (mixed ...$args): mixed => null, $progress, $errorData, $code];
    }

    /** Marks an element that has event handlers or reactive attributes; returns its data-pe-e value. */
    public function element(int $id, array ...$captures): string
    {
        $this->interactive = true;
        $this->claimBinding('e' . $id, 'An element with event handlers or attributes that depend on state');
        $this->capture(...$captures);
        return (string) $id;
    }

    /** ' data-pe-e="id"' for an element with event handlers or attributes that depend on state (see element()). */
    public function elementAttribute(int $id, array ...$captures): string
    {
        return $this->plain ? '' : ' data-pe-e="' . $this->element($id, ...$captures) . '"';
    }

    /** element(), or null for a component the browser takes over: Html::element() leaves the attribute out. */
    public function elementId(int $id, array ...$captures): ?string
    {
        return $this->plain ? null : $this->element($id, ...$captures);
    }

    /** A handler this component passes to a child component as a prop. */
    public function handler(int $id, array ...$captures): Handler
    {
        if ($this->plain) {
            return new Handler('', $id); // the browser gives the child its handler
        }
        $this->interactive = true;
        $this->claimBinding('h' . $id, 'An event handler passed to a component');
        $this->capture(...$captures);
        return new Handler($this->instanceId, $id);
    }

    public function markInteractive(): void
    {
        $this->interactive = true;
    }

    public function isInteractive(): bool
    {
        return $this->interactive;
    }

    public function reactiveText(int $bindingId, mixed $value, array ...$captures): RawHtml
    {
        $this->interactive = true;
        $this->claimBinding('t' . $bindingId, 'A value that depends on state');
        $this->capture(...$captures);
        $escaped = Html::text($value);
        if ($this->plain) {
            return new RawHtml($escaped);
        }
        return new RawHtml("<!--pe:t:{$bindingId}-->{$escaped}<!--/pe:t:{$bindingId}-->");
    }

    public function reactiveBlock(int $bindingId, mixed $value, array ...$captures): RawHtml
    {
        $this->interactive = true;
        $this->claimBinding('b' . $bindingId, 'Markup that depends on state');
        $this->capture(...$captures);
        $rendered = Html::renderChildren(is_array($value) ? $value : [$value]);
        if ($this->plain) {
            return new RawHtml($rendered);
        }
        return new RawHtml("<!--pe:b:{$bindingId}-->{$rendered}<!--/pe:b:{$bindingId}-->");
    }

    /** @return array<string, mixed> results of server functions its markup called (see recordCall()) */
    public function calls(): array
    {
        return $this->calls;
    }

    /** Takes the server function results of a component rendered inside this one's markup (see ComponentRegistry::render()). */
    public function mergeCalls(array $calls): void
    {
        $this->calls += $calls;
    }

    public function wrapOutput(RawHtml $output): RawHtml
    {
        if ($this->plain) {
            return $this->wrapPlain($output);
        }
        if (!$this->interactive) {
            return $output;
        }

        $html = trim($output->html);
        $idAttr = 'data-pe-id="' . Html::escape($this->instanceId) . '" data-pe-comp="' . Html::escape($this->componentName) . '"';

        $injected = $this->injectRootAttributes($html, $idAttr);
        if ($injected === null) {
            $injected = "<div {$idAttr} style=\"display:contents\">{$html}</div>";
        }

        $payload = [
            'component' => $this->componentName,
            'state' => (object) $this->state,
            'props' => (object) $this->captured,
        ];
        if ($this->calls !== []) {
            $payload['calls'] = (object) $this->calls;
        }
        if ($this->live !== []) {
            $payload['live'] = (object) $this->live;
        }

        // Bad UTF-8 (a ?q=%FF, or a substr() that cut a character in half) becomes U+FFFD, as Html::escape() does with
        // ENT_SUBSTITUTE, instead of failing the whole page for every visitor
        try {
            $json = Json::encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\JsonException $e) {
            throw new \RuntimeException("<{$this->componentName}>: its state or the values its browser code reads can't be encoded as JSON: {$e->getMessage()}", 0, $e);
        }
        $script = '<script type="application/json" data-pe-state="' . Html::escape($this->instanceId) . '">' . $json . '</script>';

        return new RawHtml($injected . $script);
    }

    /**
     * A component the browser takes over: one with state gets it on its root element, data-pe-s='{"count":1}' (in a
     * wrapper when it has no single root element, as the browser makes one). One without state is plain HTML: the
     * browser renders it as part of its parent's markup.
     */
    private function wrapPlain(RawHtml $output): RawHtml
    {
        if ($this->state === []) {
            return $output;
        }
        try {
            $json = Json::encode((object) $this->state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\JsonException $e) {
            throw new \RuntimeException("<{$this->componentName}>: its state can't be encoded as JSON: {$e->getMessage()}", 0, $e);
        }
        $attr = 'data-pe-s="' . Html::escape($json) . '"';
        $html = trim($output->html);
        // A root that is a component's of its own (a child with state) gets a wrapper too
        $injected = preg_match('/^<[a-zA-Z][a-zA-Z0-9-]*\b[^>]*\sdata-pe-s="/', $html) ? null : $this->injectRootAttributes($html, $attr);
        return new RawHtml($injected ?? "<div {$attr} style=\"display:contents\">{$html}</div>");
    }

    private function claimBinding(string $key, string $what): void
    {
        if ($this->plain) {
            return;
        }
        if (isset($this->renderedBindings[$key])) {
            throw new \RuntimeException(
                "<{$this->componentName}>: {$what} was rendered more than once, for example in a loop in the component body."
                . ' Put repeated markup inside a JSX expression such as {array_map(fn($x) => <li>...</li>, $items)} so the browser can re-render it.'
            );
        }
        $this->renderedBindings[$key] = true;
    }

    /** Values sent to the browser must survive JSON: scalars, arrays of them, stdClass and JsonSerializable. */
    private function assertBrowserSafe(mixed $value, string $label, int $depth = 0): void
    {
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return;
        }
        if (is_float($value)) {
            return; // (INF and NAN reach the browser as null, as JSON.stringify writes them)
        }
        if ($value instanceof RawHtml) {
            throw new \RuntimeException(
                "<{$this->componentName}>: {$label} contains rendered markup, which can't be sent to the browser."
                . ' Markup that depends on state is re-rendered in the browser, so it can only use data (strings, numbers, arrays).'
            );
        }
        if ($value instanceof \Closure) {
            throw new \RuntimeException("<{$this->componentName}>: {$label} is a function, which can't be sent to the browser");
        }
        if ($value instanceof Handler) {
            throw new \RuntimeException(
                "<{$this->componentName}>: {$label} is an event handler passed in as a prop. It can only be attached to an element"
                . " (onClick={{$label}}), not called from another handler or used in markup that re-renders in the browser."
            );
        }
        if ($depth > 64) {
            throw new \RuntimeException("<{$this->componentName}>: {$label} is nested too deeply to send to the browser");
        }
        if (is_array($value) || $value instanceof \stdClass) {
            foreach ((array) $value as $k => $item) {
                $this->assertBrowserSafe($item, "{$label}[{$k}]", $depth + 1);
            }
            return;
        }
        if ($value instanceof \JsonSerializable || $value instanceof \UnitEnum) {
            return;
        }
        $type = get_debug_type($value);
        throw new \RuntimeException("<{$this->componentName}>: {$label} is a {$type} object, which can't be sent to the browser; pass an array or implement JsonSerializable");
    }

    /**
     * Injects hydration attributes into a single root HTML element when possible,
     * avoiding extra wrapper DOM nodes.
     */
    private function injectRootAttributes(string $html, string $idAttr): ?string
    {
        // Output that doesn't start with an element (text, or a comment such as a block marker) gets a wrapper
        if (!preg_match('/^<([a-zA-Z][a-zA-Z0-9-]*)\b([^>]*)>/', $html, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $tag = strtolower($m[1][0]);
        $fullOpenLen = strlen($m[0][0]);

        // Verify there is only one root element by checking if a matching close tag ends at strlen($html)
        if (Html::isVoidTag($tag)) {
            if ($fullOpenLen !== strlen($html)) {
                return null;
            }
            return substr($html, 0, 1 + strlen($m[1][0])) . ' ' . $idAttr . substr($html, 1 + strlen($m[1][0]));
        }

        // Quick balanced-tag scan for the root tag
        $depth = 1;
        $pos = $fullOpenLen;
        $len = strlen($html);
        $openPattern = '/<\/?' . preg_quote($tag, '/') . '\b[^>]*>/i';

        while ($pos < $len && preg_match($openPattern, $html, $tm, PREG_OFFSET_CAPTURE, $pos)) {
            $matchStr = $tm[0][0];
            $matchPos = $tm[0][1];
            $pos = $matchPos + strlen($matchStr);

            if (str_starts_with($matchStr, '</')) {
                $depth--;
                if ($depth === 0) {
                    if (trim(substr($html, $pos)) !== '') {
                        return null; // Multiple root elements
                    }
                    $insertAt = 1 + strlen($m[1][0]);
                    return substr($html, 0, $insertAt) . ' ' . $idAttr . substr($html, $insertAt);
                }
            } elseif (!str_ends_with(rtrim($matchStr), '/>')) {
                $depth++;
            }
        }

        return null;
    }
}
