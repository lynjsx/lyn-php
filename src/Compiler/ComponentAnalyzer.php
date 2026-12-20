<?php

declare(strict_types=1);

namespace Lyn\Compiler;

use Closure;
use Lyn\Compiler\Ast\ComponentDefinition;

/**
 * Finds the top-level functions of a JSX-extracted .lyn template:
 *  - capitalized functions are components, analyzed for state and values derived from it;
 *  - lowercase functions are plain PHP functions. Event handlers that call one make it a server function;
 *    markup that updates in the browser and calls one gets it compiled to JavaScript.
 */
final class ComponentAnalyzer
{
    private const ASSIGN_OPS = [
        '=' => true, T_PLUS_EQUAL => true, T_MINUS_EQUAL => true, T_MUL_EQUAL => true, T_DIV_EQUAL => true,
        T_CONCAT_EQUAL => true, T_MOD_EQUAL => true, T_POW_EQUAL => true, T_COALESCE_EQUAL => true,
        T_AND_EQUAL => true, T_OR_EQUAL => true, T_XOR_EQUAL => true, T_SL_EQUAL => true, T_SR_EQUAL => true,
    ];

    /** @var Closure(int): int */
    private Closure $toSource;

    /**
     * @param Closure(int): int|null $templateToSource maps template offsets to .lyn source offsets for errors
     * @return array{
     *     components: ComponentDefinition[],
     *     functions: array<string, array{name: string, params: string, paramsOffset: int, body: string, bodyOffset: int, offset: int}>,
     *     namespace: string,
     *     functionImports: array<string, string>,
     *     namespaceImports: array<string, string>,
     *     declarations: list<array<string, mixed>>,
     * }
     */
    public function analyzeFile(string $phpTemplate, ?Closure $templateToSource = null): array
    {
        $found = $this->discover($phpTemplate, $templateToSource);

        $components = [];
        $functions = [];
        foreach ($found['declarations'] as $decl) {
            if ($decl['isComponent']) {
                $analysis = $this->analyzeComponentBody($decl['name'], $decl['body'], $decl['bodyStartOffset'], $decl['paramNames'], boolParams: $decl['boolParams']);
                $components[] = new ComponentDefinition(
                    name: $decl['name'],
                    signatureParams: $decl['signatureParams'],
                    returnType: $decl['returnType'],
                    paramNames: $decl['paramNames'],
                    body: $analysis['body'],
                    startOffset: $decl['startOffset'],
                    endOffset: $decl['endOffset'],
                    bodyStartOffset: $decl['bodyStartOffset'],
                    bodyEndOffset: $decl['bodyEndOffset'],
                    states: $analysis['states'],
                    contexts: $analysis['contexts'],
                    lives: $analysis['lives'],
                    derived: $analysis['derived'],
                    dependents: $analysis['dependents'],
                    locals: $analysis['locals'],
                    root: $analysis['root'],
                    markup: $analysis['markup'],
                    pageEffects: $analysis['pageEffects'],
                    decisions: $analysis['decisions'],
                    returns: $analysis['returns'],
                    calls: $analysis['calls'],
                    callTriggers: $analysis['callTriggers'],
                    computed: $analysis['computed'],
                );
            } else {
                $functions[strtolower($decl['name'])] = [
                    'name' => $decl['name'],
                    'params' => $decl['signatureParams'],
                    'paramsOffset' => $decl['paramsOffset'],
                    'body' => $decl['body'],
                    'bodyOffset' => $decl['bodyStartOffset'],
                    'offset' => $decl['startOffset'],
                ];
            }
        }

        return $found + ['components' => $components, 'functions' => $functions];
    }

    /**
     * A component as the browser renders it, in markup that re-renders there: everything it shows is computed
     * from its state and its props, which the parent may change. Every variable the body assigns is computed
     * from them like a derived value, and what it returns is a tree of its returns (ComponentDefinition::$root),
     * even when that doesn't depend on state.
     *
     * @param array<string, mixed> $decl a declaration from discover()
     * @param Closure(int): int $templateToSource
     */
    public function browserDefinition(array $decl, Closure $templateToSource): ComponentDefinition
    {
        $this->toSource = $templateToSource;
        $analysis = $this->analyzeComponentBody($decl['name'], $decl['body'], $decl['bodyStartOffset'], $decl['paramNames'], true, $decl['boolParams']);
        return new ComponentDefinition(
            name: $decl['name'],
            signatureParams: $decl['signatureParams'],
            returnType: $decl['returnType'],
            paramNames: $decl['paramNames'],
            body: $analysis['body'],
            startOffset: $decl['startOffset'],
            endOffset: $decl['endOffset'],
            bodyStartOffset: $decl['bodyStartOffset'],
            bodyEndOffset: $decl['bodyEndOffset'],
            states: $analysis['states'],
            contexts: $analysis['contexts'],
            lives: $analysis['lives'],
            derived: $analysis['derived'],
            dependents: $analysis['dependents'],
            locals: $analysis['locals'],
            root: $analysis['root'],
            markup: $analysis['markup'],
            stateOffsets: $analysis['stateOffsets'],
            paramsOffset: $decl['paramsOffset'],
            browser: true,
            computed: $analysis['computed'],
        );
    }

    /**
     * Finds the namespace, imports and top-level function declarations of a template, without analyzing
     * component bodies. Template offsets throughout; errors carry source offsets.
     *
     * @param Closure(int): int|null $templateToSource
     * @return array{
     *     namespace: string,
     *     functionImports: array<string, string>,
     *     namespaceImports: array<string, string>,
     *     declarations: list<array{
     *         name: string, isComponent: bool, signatureParams: string, returnType: string,
     *         params: list<array{name: string, type: string, optional: bool, nullable: bool, variadic: bool, byRef: bool}>,
     *         paramNames: list<string>, body: string, startOffset: int, endOffset: int, nameOffset: int,
     *         bodyStartOffset: int, bodyEndOffset: int, paramsOffset: int,
     *         guards: list<array{name: string, args: string, offset: int}>,
     *     }>,
     * }
     */
    public function discover(string $phpTemplate, ?Closure $templateToSource = null): array
    {
        $this->toSource = $templateToSource ?? static fn (int $o): int => $o;

        $tokens = token_get_all($phpTemplate);
        $count = count($tokens);
        $offsets = [];
        $pos = 0;
        foreach ($tokens as $idx => $tok) {
            $offsets[$idx] = $pos;
            $pos += strlen(is_array($tok) ? $tok[1] : $tok);
        }

        $namespace = '';
        $namespaceSeen = false;
        $functionImports = [];
        $namespaceImports = [];
        $declarations = [];
        $braceDepth = 0;
        $inClassScopeDepth = null;
        $pendingRoute = null;
        $pendingGuards = [];

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];

            if (!is_array($tok)) {
                if ($tok === '{') {
                    $braceDepth++;
                } elseif ($tok === '}') {
                    $braceDepth--;
                    if ($inClassScopeDepth !== null && $braceDepth < $inClassScopeDepth) {
                        $inClassScopeDepth = null;
                    }
                }
                continue;
            }

            [$id, $text] = $tok;
            if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;
                continue;
            }

            if ($id === T_CLASS || $id === T_INTERFACE || $id === T_TRAIT || $id === T_ENUM) {
                $prev = $this->prevSignificant($tokens, $i);
                if ($prev !== T_DOUBLE_COLON && $prev !== T_NEW) {
                    $inClassScopeDepth = $braceDepth + 1;
                    $pendingRoute = null;
                    $pendingGuards = [];
                }
                continue;
            }

            if ($braceDepth !== 0) {
                continue;
            }

            // #[Route('/path/{param}')] on a component makes it a page at that URL
            if ($id === T_ATTRIBUTE) {
                $end = $this->findAttributeEnd($tokens, $i);
                $text = substr($phpTemplate, $offsets[$i], ($end === null ? strlen($phpTemplate) : $offsets[$end] + 1) - $offsets[$i]);
                $route = $this->parseRouteAttribute($text, ($this->toSource)($offsets[$i]));
                if ($route !== null) {
                    $pendingRoute = $route;
                }
                array_push($pendingGuards, ...$this->guardsIn($tokens, $offsets, $i, $end ?? $count - 1, $namespace, $namespaceImports));
                $i = $end ?? $count;
                continue;
            }

            if ($id === T_NAMESPACE) {
                $where = ($this->toSource)($offsets[$i]);
                $nameIdx = $this->nextSignificantIndex($tokens, $i + 1);
                $name = $nameIdx !== null && is_array($tokens[$nameIdx]) && in_array($tokens[$nameIdx][0], [T_STRING, T_NAME_QUALIFIED], true)
                    ? $tokens[$nameIdx][1]
                    : null;
                $after = $name === null ? $nameIdx : $this->nextSignificantIndex($tokens, $nameIdx + 1);
                if ($after !== null && $tokens[$after] === '{') {
                    throw new CompileError('Use one `namespace Name;` statement per file; the braced form `namespace Name { ... }` is not supported', $where);
                }
                if ($name === null) {
                    throw new CompileError('Expected a namespace name after `namespace`', $where);
                }
                if ($namespaceSeen) {
                    throw new CompileError('A .lyn file can declare only one namespace', $where);
                }
                if ($declarations !== []) {
                    throw new CompileError('The namespace must be declared before any function', $where);
                }
                $namespaceSeen = true;
                $namespace = $name;
                $i = $after ?? $i;
                continue;
            }

            if ($id === T_USE) {
                $next = $this->nextSignificantIndex($tokens, $i + 1);
                if ($next === null || $tokens[$next] === '(') {
                    continue; // closure use (...)
                }
                $end = $i;
                $this->parseUse($tokens, $i, $offsets, $functionImports, $namespaceImports, $end);
                $i = $end;
                continue;
            }

            // `server function name()` was the old way to mark server functions
            if ($id === T_STRING && strtolower($text) === 'server') {
                $next = $this->nextSignificantIndex($tokens, $i + 1);
                if ($next !== null && is_array($tokens[$next]) && $tokens[$next][0] === T_FUNCTION) {
                    throw new CompileError(
                        "The 'server' keyword is no longer needed: a function becomes a server function automatically when an event handler calls it. Remove 'server'",
                        ($this->toSource)($offsets[$i]),
                    );
                }
            }

            if ($id !== T_FUNCTION || $inClassScopeDepth !== null) {
                continue;
            }

            $nameIdx = $this->nextSignificantIndex($tokens, $i + 1);
            // function &name() returns by reference (PHP tokenizes that & as its own token type)
            if ($nameIdx !== null && is_array($tokens[$nameIdx]) && $tokens[$nameIdx][0] === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG) {
                $nameIdx = $this->nextSignificantIndex($tokens, $nameIdx + 1);
            }
            if ($nameIdx !== null && is_array($tokens[$nameIdx]) && $tokens[$nameIdx][0] !== T_STRING
                && preg_match('/^[A-Za-z_]\w*$/', $tokens[$nameIdx][1]) === 1) {
                $word = $tokens[$nameIdx][1];
                $hint = ctype_upper($word[0])
                    ? "; name the component something like {$word}Page and give it the URL with #[Route('/" . strtolower($word) . "')]"
                    : '; choose another name';
                throw new CompileError("'{$word}' is a reserved word in PHP, so it can't name a function{$hint}", ($this->toSource)($offsets[$nameIdx]));
            }
            if ($nameIdx === null || !is_array($tokens[$nameIdx]) || $tokens[$nameIdx][0] !== T_STRING) {
                $pendingGuards = [];
                continue; // closure
            }
            $guards = $pendingGuards;
            $pendingGuards = [];
            $fnName = $tokens[$nameIdx][1];
            $imported = $functionImports[strtolower($fnName)] ?? null;
            if ($imported !== null) {
                $short = substr($imported, (int) strrpos('\\' . $imported, '\\'));
                throw new CompileError(
                    "{$fnName}() can't be declared in this file: it imports {$imported}() with `use function`, and PHP function names ignore case. "
                    . "Import it under another name (`use function {$imported} as {$short}Data;`) or rename one of them",
                    ($this->toSource)($offsets[$nameIdx]),
                );
            }
            $route = $pendingRoute;
            $pendingRoute = null;
            if ($route !== null && ctype_upper($fnName[0]) && $route['method'] !== null && $route['method'] !== 'GET') {
                throw new CompileError("<{$fnName}> is a page, and pages answer GET. A function (lowercase name) with #[Route('{$route['path']}', method: '{$route['method']}')] answers {$route['method']} with JSON", $route['offset']);
            }

            $parenStartIdx = $this->nextSignificantIndex($tokens, $nameIdx + 1);
            if ($parenStartIdx === null || $tokens[$parenStartIdx] !== '(') {
                continue;
            }
            $parenEndIdx = $this->findMatching($tokens, $parenStartIdx, '(', ')');
            if ($parenEndIdx === null) {
                continue;
            }

            $paramsStartOffset = $offsets[$parenStartIdx] + 1;
            $paramsEndOffset = $offsets[$parenEndIdx];
            $signatureParams = substr($phpTemplate, $paramsStartOffset, $paramsEndOffset - $paramsStartOffset);

            $cursor = $this->nextSignificantIndex($tokens, $parenEndIdx + 1);
            $returnType = '';
            $bodyOpenIdx = null;
            while ($cursor !== null) {
                if ($tokens[$cursor] === '{') {
                    $bodyOpenIdx = $cursor;
                    $returnType = trim(substr($phpTemplate, $paramsEndOffset + 1, $offsets[$cursor] - ($paramsEndOffset + 1)));
                    break;
                }
                if ($tokens[$cursor] === ';') {
                    break;
                }
                $cursor = $this->nextSignificantIndex($tokens, $cursor + 1);
            }
            if ($bodyOpenIdx === null) {
                continue;
            }
            $bodyCloseIdx = $this->findMatching($tokens, $bodyOpenIdx, '{', '}');
            if ($bodyCloseIdx === null) {
                continue;
            }

            $bodyStartOffset = $offsets[$bodyOpenIdx] + 1;
            $bodyEndOffset = $offsets[$bodyCloseIdx];
            $params = $this->parseParams($tokens, $parenStartIdx + 1, $parenEndIdx);
            $declarations[] = [
                'name' => $fnName,
                'isComponent' => ctype_upper($fnName[0]),
                'signatureParams' => $signatureParams,
                'returnType' => $returnType,
                'params' => $params,
                'paramNames' => array_column($params, 'name'),
                'boolParams' => array_column(array_filter($params, static fn (array $p): bool => strtolower($p['type']) === 'bool'), 'name'),
                'body' => substr($phpTemplate, $bodyStartOffset, $bodyEndOffset - $bodyStartOffset),
                'startOffset' => $offsets[$i],
                'endOffset' => $offsets[$bodyCloseIdx] + 1,
                'nameOffset' => $offsets[$nameIdx],
                'bodyStartOffset' => $bodyStartOffset,
                'bodyEndOffset' => $bodyEndOffset,
                'paramsOffset' => $paramsStartOffset,
                'route' => $route,
                'guards' => $guards,
            ];
            for ($k = $parenStartIdx + 1; $k < $bodyCloseIdx; $k++) {
                if (is_array($tokens[$k]) && $tokens[$k][0] === T_ATTRIBUTE) {
                    $k = $this->checkInnerAttribute($tokens, $offsets, $k, $k < $parenEndIdx, $namespace, $namespaceImports);
                }
            }
            if ($route !== null) {
                $this->checkRouteParams($route, $fnName, $params);
            }

            $i = $bodyCloseIdx;
        }

        return [
            'namespace' => $namespace,
            'functionImports' => $functionImports,
            'namespaceImports' => $namespaceImports,
            'declarations' => $declarations,
        ];
    }

    /** Index of the `]` closing the attribute group that starts at $start (a T_ATTRIBUTE `#[` token). */
    private function findAttributeEnd(array $tokens, int $start): ?int
    {
        $depth = 0;
        for ($i = $start, $n = count($tokens); $i < $n; $i++) {
            $t = $tokens[$i];
            if (is_array($t) ? $t[0] === T_ATTRIBUTE : $t === '[') {
                $depth++;
            } elseif ($t === ']') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }

    /** Attributes Lyn acts on when a function is called or rendered: leaving one out must never go unnoticed. */
    private const GUARDS = ['auth' => 'Auth', 'permission' => 'Permission', 'ratelimit' => 'RateLimit', 'middleware' => 'Middleware', 'service' => 'Service'];

    /**
     * The guards (#[Auth], #[Permission], #[RateLimit], #[Middleware], #[Service]) in the attribute group at
     * tokens $start to $end, and #[Admin], which lets the Admin Console call a function. PHP ignores an attribute whose class doesn't exist, so a guard that is misspelled or
     * not imported would leave its function open to everyone: that is an error here.
     *
     * @param array<string, string> $imports lowercase alias => fully qualified class or namespace
     * @return list<array{name: string, args: string, offset: int}>
     */
    private function guardsIn(array $tokens, array $offsets, int $start, int $end, string $namespace, array $imports): array
    {
        $guards = [];
        $depth = 0;
        $expectName = true;
        for ($i = $start + 1; $i < $end; $i++) {
            $tok = $tokens[$i];
            if (in_array($tok, ['(', '[', '{'], true) || (is_array($tok) && in_array($tok[0], [T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif (in_array($tok, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($tok === ',' && $depth === 0) {
                $expectName = true;
            } elseif ($expectName && is_array($tok) && in_array($tok[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) {
                $expectName = false;
                $where = ($this->toSource)($offsets[$i]);
                $name = $this->guardName($tok[1], $namespace, $imports, $where);
                if ($name !== null) {
                    $open = $this->nextSignificantIndex($tokens, $i + 1);
                    $close = $open !== null && $tokens[$open] === '(' ? $this->findMatching($tokens, $open, '(', ')') : null;
                    $args = '';
                    for ($k = $open + 1; $close !== null && $k < $close; $k++) {
                        $args .= is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                    }
                    if ($name === 'Middleware' && trim($args) === '') {
                        throw new CompileError('#[Middleware] names no middleware, so it guards nothing. Write the class: #[Middleware(AuditLog::class)]', $where);
                    }
                    $guards[] = ['name' => $name, 'args' => trim($args), 'offset' => $where];
                }
            }
        }
        return $guards;
    }

    /**
     * The guard an attribute name as written in this file stands for, or null when it is another attribute.
     *
     * @param array<string, string> $imports
     */
    private function guardName(string $written, string $namespace, array $imports, int $offset): ?string
    {
        $parts = explode('\\', ltrim($written, '\\'));
        $absolute = $written[0] === '\\';
        $imported = false;
        if ($absolute) {
            $class = implode('\\', $parts);
        } elseif (strtolower($parts[0]) === 'namespace') {
            $class = ltrim($namespace . '\\' . implode('\\', array_slice($parts, 1)), '\\');
        } elseif (isset($imports[strtolower($parts[0])])) {
            $imported = true;
            $class = implode('\\', [$imports[strtolower($parts[0])], ...array_slice($parts, 1)]);
        } else {
            $class = ltrim($namespace . '\\' . $written, '\\');
        }
        $lower = strtolower($class);
        $short = (string) end($parts);
        if ($lower === 'lyn\\admin') {
            return 'Admin';
        }
        if (str_starts_with($lower, 'lyn\\')) {
            $guard = self::GUARDS[substr($lower, 4)] ?? null;
            if ($guard !== null || class_exists($class)) {
                return $guard;
            }
            if ($absolute || $imported) {
                throw new CompileError("#[{$written}] is not an attribute of Lyn, and PHP ignores attributes it doesn't know" . self::guardHint($short), $offset);
            }
        }
        // Older docs showed #[Server] on server functions: Lyn has none, and PHP would ignore it without a word
        if (strtolower($short) === 'server' && !class_exists($class)) {
            throw new CompileError("#[{$written}] is not an attribute of Lyn (PHP would ignore it): a function is a server function when an event handler calls it, or markup the browser re-renders calls one it can't run. Remove #[{$written}]; `lyn list` shows the server functions", $offset);
        }
        $hint = self::guardHint($short);
        if ($absolute || $imported || $hint === '' || class_exists($class)) {
            return null; // (another library's, or the app's own)
        }
        throw new CompileError("#[{$written}] means \\{$class} here, which doesn't exist, so PHP would ignore it and leave the function unguarded{$hint}", $offset);
    }

    /** What to write instead of an attribute named $short, when it looks like one of Lyn's guards. */
    private static function guardHint(string $short): string
    {
        $short = strtolower($short);
        foreach (self::GUARDS as $lower => $name) {
            $swapped = strlen($short) === strlen($lower) && count_chars($short, 3) === count_chars($lower, 3) && levenshtein($short, $lower) <= 2;
            if ($short === $lower || levenshtein($short, $lower) === 1 || $swapped) {
                return ". Add `use Lyn\\{$name};` at the top of the file and write #[{$name}]";
            }
        }
        return '';
    }

    /**
     * A guard on a parameter or on a closure inside a component does nothing: what the closure calls on the
     * server is what needs it. Returns the index of the last token of the attribute group.
     *
     * @param array<string, string> $imports
     */
    private function checkInnerAttribute(array $tokens, array $offsets, int $start, bool $inParams, string $namespace, array $imports): int
    {
        $end = $this->findAttributeEnd($tokens, $start) ?? count($tokens) - 1;
        $next = $this->nextSignificantIndex($tokens, $end + 1);
        if ($next !== null && is_array($tokens[$next]) && $tokens[$next][0] === T_STATIC) {
            $next = $this->nextSignificantIndex($tokens, $next + 1);
        }
        $closure = $next !== null && is_array($tokens[$next]) && ($tokens[$next][0] === T_FN
            || ($tokens[$next][0] === T_FUNCTION && !is_array($tokens[$this->nextSignificantIndex($tokens, $next + 1) ?? $next])));
        if ($inParams || $closure) {
            $guard = $this->guardsIn($tokens, $offsets, $start, $end, $namespace, $imports)[0] ?? null;
            if ($guard !== null && $guard['name'] !== 'Admin') {
                $on = $inParams ? 'a parameter' : 'a closure';
                throw new CompileError("#[{$guard['name']}] on {$on} guards nothing. Put it on the function the browser calls, declared at the top level of a .lyn file", $guard['offset']);
            }
        }
        return $end;
    }

    /**
     * The path of a Route attribute in an attribute group, if the group has one.
     *
     * @return array{path: string, offset: int, method: string|null}|null
     */
    private function parseRouteAttribute(string $group, int $offset): ?array
    {
        if (!preg_match('/(?<![\w\\\\])\\\\?(?:\w+\\\\)*Route\s*\(/', $group, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $args = substr($group, $m[0][1] + strlen($m[0][0]));
        $string = '(?:\'([^\'\\\\]*)\'|"([^"\\\\$]*)")';
        if (!preg_match('/^\s*(?:path\s*:\s*)?' . $string . '\s*(?:,\s*(?:method\s*:\s*)?' . $string . '\s*)?,?\s*\)/', $args, $a)) {
            throw new CompileError("Write the route as plain strings: #[Route('/blog/{slug}')] or #[Route('/api/posts', method: 'POST')]", $offset);
        }
        $path = ($a[2] ?? '') !== '' ? $a[2] : $a[1];
        $method = null;
        if (($a[3] ?? '') !== '' || ($a[4] ?? '') !== '') {
            $method = strtoupper(($a[4] ?? '') !== '' ? $a[4] : $a[3]);
            if (!in_array($method, \Lyn\Route::METHODS, true)) {
                throw new CompileError("A route's method is one of " . implode(', ', \Lyn\Route::METHODS) . ", not '{$method}'", $offset);
            }
        }
        if ($path === '' || $path[0] !== '/') {
            throw new CompileError("A route path starts with '/': #[Route('/{$path}')]", $offset);
        }
        foreach (explode('/', substr($path, 1)) as $segment) {
            if ($segment === '' && $path !== '/') {
                throw new CompileError("Route {$path} has an empty segment (//) or a trailing slash", $offset);
            }
            if ($segment !== '' && !preg_match('/^(?:[A-Za-z0-9._~-]+|\{[A-Za-z_][A-Za-z0-9_]*\})$/', $segment)) {
                throw new CompileError("Route segment '{$segment}' in {$path}: use letters, digits, - _ . ~, or a whole-segment parameter like {slug}", $offset);
            }
        }
        return ['path' => $path, 'offset' => $offset, 'method' => $method];
    }

    /**
     * Every {param} in a route is a parameter of the page component, and every required parameter is in
     * the route (the URL is the only place a page's props come from; optional ones come from the query).
     * A function's route (a JSON endpoint) only needs its {param}s to be parameters: the others come from the
     * query string or the request body.
     *
     * @param array{path: string, offset: int, method: string|null} $route
     * @param list<array{name: string, type: string, optional: bool, variadic: bool}> $params
     */
    private function checkRouteParams(array $route, string $fnName, array $params): void
    {
        preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $route['path'], $m);
        $byName = array_column($params, null, 'name');
        $isPage = ctype_upper($fnName[0]);
        $label = $isPage ? "<{$fnName}>" : "{$fnName}()";
        $seen = [];
        foreach ($m[1] as $name) {
            if (isset($seen[$name])) {
                throw new CompileError("Route {$route['path']} uses {{$name}} twice", $route['offset']);
            }
            $seen[$name] = true;
            if (!isset($byName[$name])) {
                throw new CompileError("Route {$route['path']} has {{$name}}, but {$label} has no parameter \${$name}", $route['offset']);
            }
        }
        if (!$isPage) {
            return;
        }
        foreach ($params as $param) {
            if (!$param['optional'] && !$param['variadic'] && !isset($seen[$param['name']])) {
                throw new CompileError("<{$fnName}> needs \${$param['name']}, so route {$route['path']} must contain {{$param['name']}} (optional parameters come from the query string)", $route['offset']);
            }
        }
    }

    /**
     * Parses a top-level `use` statement starting at token $start, recording imports. $end receives the index of ';'.
     *
     * @param array<string, string> $functionImports lowercase alias => fully qualified name
     * @param array<string, string> $namespaceImports lowercase alias => fully qualified name (classes and namespaces)
     */
    private function parseUse(array $tokens, int $start, array $offsets, array &$functionImports, array &$namespaceImports, int &$end): void
    {
        $sig = [];
        $count = count($tokens);
        for ($j = $start + 1; $j < $count; $j++) {
            $t = $tokens[$j];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($t === ';') {
                break;
            }
            $sig[] = $t;
        }
        $end = $j;

        $kindOf = static fn (mixed $t): ?string => is_array($t)
            ? ($t[0] === T_FUNCTION ? 'function' : ($t[0] === T_CONST ? 'const' : null))
            : null;
        $nameOf = static fn (mixed $t): ?string => is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            ? ltrim($t[1], '\\')
            : null;

        $defaultKind = 'class';
        $k = 0;
        if (isset($sig[0]) && $kindOf($sig[0]) !== null) {
            $defaultKind = $kindOf($sig[0]);
            $k = 1;
        }

        $add = static function (string $kind, string $fqn, ?string $alias) use (&$functionImports, &$namespaceImports): void {
            $alias ??= str_contains($fqn, '\\') ? substr($fqn, strrpos($fqn, '\\') + 1) : $fqn;
            if ($kind === 'function') {
                $functionImports[strtolower($alias)] = $fqn;
            } elseif ($kind === 'class') {
                $namespaceImports[strtolower($alias)] = $fqn;
            }
        };

        // Clauses separated by commas; a clause is `Name [as Alias]` or `Prefix\{ ... }`
        $n = count($sig);
        while ($k < $n) {
            $name = $nameOf($sig[$k] ?? null);
            if ($name === null) {
                return; // unusual syntax: PHP will report it
            }
            $k++;
            if (($sig[$k] ?? null) !== null && is_array($sig[$k]) && $sig[$k][0] === T_NS_SEPARATOR && ($sig[$k + 1] ?? null) === '{') {
                $k += 2;
                while ($k < $n && $sig[$k] !== '}') {
                    $kind = $defaultKind;
                    if ($kindOf($sig[$k]) !== null) {
                        $kind = $kindOf($sig[$k]);
                        $k++;
                    }
                    $inner = $nameOf($sig[$k] ?? null);
                    if ($inner === null) {
                        return;
                    }
                    $k++;
                    $alias = null;
                    if (is_array($sig[$k] ?? null) && $sig[$k][0] === T_AS) {
                        $alias = $nameOf($sig[$k + 1] ?? null);
                        $k += 2;
                    }
                    $add($kind, $name . '\\' . $inner, $alias);
                    if (($sig[$k] ?? null) === ',') {
                        $k++;
                    }
                }
                $k++; // '}'
            } else {
                $alias = null;
                if (is_array($sig[$k] ?? null) && $sig[$k][0] === T_AS) {
                    $alias = $nameOf($sig[$k + 1] ?? null);
                    $k += 2;
                }
                $add($defaultKind, $name, $alias);
            }
            if (($sig[$k] ?? null) === ',') {
                $k++;
            }
        }
    }

    /**
     * @return list<array{name: string, type: string, optional: bool, nullable: bool, variadic: bool, byRef: bool}>
     */
    private function parseParams(array $tokens, int $startIdx, int $endIdx): array
    {
        $params = [];
        $current = ['type' => '', 'name' => null, 'optional' => false, 'variadic' => false, 'byRef' => false];
        $depth = 0;
        $inDefault = false;
        $flush = static function () use (&$params, &$current): void {
            if ($current['name'] !== null) {
                $type = trim($current['type']);
                $lowerType = strtolower($type);
                $nullable = $type === '' || $lowerType === 'mixed' || str_starts_with($type, '?')
                    || in_array('null', array_map('trim', explode('|', $lowerType)), true);
                $params[] = [
                    'name' => $current['name'],
                    'type' => $type,
                    'optional' => $current['optional'] || $current['variadic'],
                    'nullable' => $nullable,
                    'variadic' => $current['variadic'],
                    'byRef' => $current['byRef'],
                ];
            }
            $current = ['type' => '', 'name' => null, 'optional' => false, 'variadic' => false, 'byRef' => false];
        };

        for ($i = $startIdx; $i < $endIdx; $i++) {
            $t = $tokens[$i];
            $id = is_array($t) ? $t[0] : $t;
            $text = is_array($t) ? $t[1] : $t;

            if ($id === T_ATTRIBUTE) {
                $depth++;
                continue;
            }
            if ($id === '(' || $id === '[' || $id === '{') {
                $depth++;
                continue;
            }
            if ($id === ')' || $id === ']' || $id === '}') {
                $depth--;
                continue;
            }
            if ($depth > 0) {
                continue;
            }
            if ($id === ',') {
                $flush();
                $inDefault = false;
                continue;
            }
            if ($inDefault) {
                continue;
            }
            if ($id === '=') {
                $current['optional'] = true;
                $inDefault = true;
            } elseif ($id === T_ELLIPSIS) {
                $current['variadic'] = true;
            } elseif ($id === '&' || $id === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG || $id === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG) {
                $current['byRef'] = true;
            } elseif ($id === T_VARIABLE) {
                $current['name'] = substr($text, 1);
            } elseif (in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY], true)) {
                if ($id === T_WHITESPACE && $current['type'] !== '') {
                    $current['type'] .= '';
                }
            } elseif ($current['name'] === null) {
                $current['type'] .= $text;
            }
        }
        $flush();
        return $params;
    }

    /**
     * Classifies the variables of a component body.
     *
     * @param string[] $paramNames
     * @param string[] $boolParams those of type bool
     * @param bool $browser for browserDefinition(): every assigned variable is computed in the browser
     * @param array<string, true> $computed the state() variables that were made plain ones (see plainDeclarations())
     * @return array{states: array<string, string>, derived: array<string, array{expr: string, offset: int}>, dependents: array<string, true>, locals: array<string, true>, body: string, computed: array<string, true>}
     */
    private function analyzeComponentBody(string $component, string $body, int $bodyOffset, array $paramNames, bool $browser = false, array $boolParams = [], array $computed = []): array
    {
        // Significant tokens with byte positions relative to $body
        $raw = token_get_all('<?php ' . $body);
        $toks = [];
        $pos = -6;
        foreach ($raw as $idx => $tok) {
            $text = is_array($tok) ? $tok[1] : $tok;
            $start = $pos;
            $pos += strlen($text);
            if ($idx === 0 || (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
                continue;
            }
            $toks[] = ['t' => is_array($tok) ? $tok[0] : $tok, 'v' => $text, 'p' => $start];
        }
        $n = count($toks);
        $err = fn (string $msg, int $relPos): CompileError => new CompileError($msg, ($this->toSource)($bodyOffset + $relPos));

        $states = [];
        /** @var array<string, int> $stateOffsets template offset of each state's initial value */
        $stateOffsets = [];
        /** @var array<string, string> $contexts variable => context name, for $x = context('name', ...) */
        $contexts = [];
        /** @var array<string, true> $lives variable => true, for $x = live($channel, ...) */
        $lives = [];
        /** @var list<array<string, mixed>> $calls reactive call() declarations */
        $calls = [];
        /** @var array<string, int> $callTriggers trigger variable name => index in $calls */
        $callTriggers = [];

        $mentioned = [];
        /** @var list<array{var: string, op: string, from: int, to: int, blocks: list<int>, depth: int, p: int}> $assignments */
        $assignments = [];
        /** @var list<array{from: int, to: int, prev: int|null}> $blocks */
        $blocks = [];
        $blockStack = [];
        $stmtStart = 0;
        $lastClosedIfBlock = [];
        /**
         * Variables local to an arrow function or closure in the body: its parameters, and for a closure
         * everything not brought in with use (...). They are not the component's variables.
         * @var list<array{end: int, names: array<string, true>, except: array<string, true>|null}> $scopes
         */
        $scopes = [];
        /** @var array<int, true> $closureLocal indexes of the tokens of such variables */
        $closureLocal = [];
        /** @var array<string, int> $declared variable => index of `state`, for $x = state(...) */
        $declared = [];
        /** @var array<int, true> $returnToks indexes of the component's own return keywords (not a closure's) */
        $returnToks = [];

        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i]['t'];

            while ($scopes !== [] && $scopes[count($scopes) - 1]['end'] < $i) {
                array_pop($scopes);
            }
            if ($t === T_RETURN && $scopes === []) {
                $returnToks[$i] = true;
            }
            if ($t === T_FUNCTION && ($toks[$i + 1]['t'] ?? null) === T_STRING) {
                // A function declared in the body: its variables and returns are its own
                $k = $i;
                while ($k < $n && $toks[$k]['t'] !== '{') {
                    $k++;
                }
                $scopes[] = ['end' => $this->matchIn($toks, $k, '{', '}'), 'names' => [], 'except' => []];
                continue;
            }
            if ($t === T_FN || ($t === T_FUNCTION && in_array($toks[$i + 1]['t'] ?? null, ['(', T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG], true))) {
                $open = $i + 1;
                while ($open < $n && $toks[$open]['t'] !== '(') {
                    $open++;
                }
                $close = $this->matchIn($toks, $open, '(', ')');
                $names = [];
                for ($k = $open + 1; $k < $close; $k++) {
                    if ($toks[$k]['t'] === T_VARIABLE) {
                        $names[substr($toks[$k]['v'], 1)] = true;
                        $closureLocal[$k] = true;
                    }
                }
                if ($t === T_FN) {
                    $arrow = $close + 1;
                    while ($arrow < $n && $toks[$arrow]['t'] !== T_DOUBLE_ARROW) {
                        $arrow++;
                    }
                    $scopes[] = ['end' => $this->statementEnd($toks, $arrow + 1), 'names' => $names, 'except' => null];
                } else {
                    $use = [];
                    $k = $close + 1;
                    if (($toks[$k]['t'] ?? null) === T_USE) {
                        $useClose = $this->matchIn($toks, $k + 1, '(', ')');
                        for ($u = $k + 2; $u < $useClose; $u++) {
                            if ($toks[$u]['t'] === T_VARIABLE) {
                                $use[substr($toks[$u]['v'], 1)] = true;
                            }
                        }
                        $k = $useClose + 1;
                    }
                    while ($k < $n && $toks[$k]['t'] !== '{') {
                        $k++;
                    }
                    $scopes[] = ['end' => $this->matchIn($toks, $k, '{', '}'), 'names' => $names, 'except' => $use];
                }
                $i = $close;
                continue;
            }
            if ($t === T_VARIABLE && $scopes !== []) {
                $name = substr($toks[$i]['v'], 1);
                $own = false;
                foreach ($scopes as $sc) {
                    if (isset($sc['names'][$name]) || ($sc['except'] !== null && !isset($sc['except'][$name]))) {
                        $own = true;
                        break;
                    }
                }
                if ($own) {
                    $closureLocal[$i] = true;
                    continue;
                }
            }

            if ($t === '{' || $t === T_CURLY_OPEN || $t === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth = count($blockStack);
                $headFirst = $toks[$stmtStart]['t'] ?? null;
                $prev = null;
                if (($headFirst === T_ELSE || $headFirst === T_ELSEIF) && isset($lastClosedIfBlock[$depth])) {
                    $prev = $lastClosedIfBlock[$depth];
                }
                $blocks[] = ['from' => $stmtStart, 'to' => $i, 'prev' => $prev, 'if' => in_array($headFirst, [T_IF, T_ELSE, T_ELSEIF], true)];
                $blockStack[] = count($blocks) - 1;
                $stmtStart = $i + 1;
                continue;
            }
            if ($t === '}') {
                $closed = array_pop($blockStack);
                $depth = count($blockStack);
                if ($closed !== null && $blocks[$closed]['if']) {
                    $lastClosedIfBlock[$depth] = $closed;
                } else {
                    unset($lastClosedIfBlock[$depth]);
                }
                $stmtStart = $i + 1;
                continue;
            }
            if ($t === ';') {
                $stmtStart = $i + 1;
                unset($lastClosedIfBlock[count($blockStack)]);
                continue;
            }

            // Destructured reactive call(): [$data, $status, $error, $loading, $run] = call(...);
            if ($t === '[' && $scopes === []) {
                $bracketClose = $this->matchIn($toks, $i, '[', ']');
                if ($bracketClose < $n
                    && ($toks[$bracketClose + 1]['t'] ?? null) === '='
                    && ($toks[$bracketClose + 2]['t'] ?? null) === T_STRING
                    && strtolower($toks[$bracketClose + 2]['v']) === 'call'
                    && ($toks[$bracketClose + 3]['t'] ?? null) === '(') {
                    if ($blockStack !== []) {
                        throw $err(
                            'call() can only be used as [$data, $status, $error, $loading, $run] = call(...) at the top level of a component, not inside conditions or loops',
                            $toks[$bracketClose + 2]['p'],
                        );
                    }
                    [$callSpec, $callClose] = $this->parseCallDecl($body, $bodyOffset, $toks, $i, $bracketClose, $bracketClose + 3, $states, $callTriggers, $err);
                    $idx = count($calls);
                    $callSpec['index'] = $idx;
                    $calls[] = $callSpec;
                    $initExpr = $callSpec['options']['initial']['expr'] ?? 'null';
                    $initOffset = $callSpec['options']['initial']['offset'] ?? ($bodyOffset + $toks[$bracketClose + 2]['p']);
                    if ($callSpec['vars']['data'] !== null) {
                        $states[$callSpec['vars']['data']] = $initExpr;
                        $stateOffsets[$callSpec['vars']['data']] = $initOffset;
                        $mentioned[$callSpec['vars']['data']] = true;
                    }
                    if ($callSpec['vars']['status'] !== null) {
                        $states[$callSpec['vars']['status']] = "'idle'";
                        $stateOffsets[$callSpec['vars']['status']] = $bodyOffset + $toks[$bracketClose + 2]['p'];
                        $mentioned[$callSpec['vars']['status']] = true;
                    }
                    if ($callSpec['vars']['error'] !== null) {
                        $states[$callSpec['vars']['error']] = 'null';
                        $stateOffsets[$callSpec['vars']['error']] = $bodyOffset + $toks[$bracketClose + 2]['p'];
                        $mentioned[$callSpec['vars']['error']] = true;
                    }
                    if ($callSpec['vars']['loading'] !== null) {
                        $states[$callSpec['vars']['loading']] = 'false';
                        $stateOffsets[$callSpec['vars']['loading']] = $bodyOffset + $toks[$bracketClose + 2]['p'];
                        $mentioned[$callSpec['vars']['loading']] = true;
                    }
                    if ($callSpec['vars']['progress'] !== null) {
                        $states[$callSpec['vars']['progress']] = '0';
                        $stateOffsets[$callSpec['vars']['progress']] = $bodyOffset + $toks[$bracketClose + 2]['p'];
                        $mentioned[$callSpec['vars']['progress']] = true;
                    }
                    if ($callSpec['vars']['errorData'] !== null) {
                        $states[$callSpec['vars']['errorData']] = 'null';
                        $stateOffsets[$callSpec['vars']['errorData']] = $bodyOffset + $toks[$bracketClose + 2]['p'];
                        $mentioned[$callSpec['vars']['errorData']] = true;
                    }
                    if ($callSpec['vars']['code'] !== null) {
                        $states[$callSpec['vars']['code']] = '0';
                        $stateOffsets[$callSpec['vars']['code']] = $bodyOffset + $toks[$bracketClose + 2]['p'];
                        $mentioned[$callSpec['vars']['code']] = true;
                    }
                    if ($callSpec['vars']['run'] !== null) {
                        $callTriggers[$callSpec['vars']['run']] = $idx;
                    }
                    $i = $callClose;
                    continue;
                }
            }

            // Declarations ($x = state(...)) are consumed below when their variable is reached, so a state()
            // call seen here is used some other way.
            if ($t === T_STRING && in_array(strtolower($toks[$i]['v']), ['state', 'usestate', 'context', 'call'], true) && ($toks[$i + 1]['t'] ?? null) === '(') {
                $before = $toks[$i - 1]['t'] ?? null;
                if (!in_array($before, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_NS_SEPARATOR], true)) {
                    $low = strtolower($toks[$i]['v']);
                    if ($low === 'call') {
                        throw $err('call() can only be used as [$data, $status, $error, $loading, $run] = call(...) at the top level of a component', $toks[$i]['p']);
                    }
                    $fn = $low === 'context' ? 'context' : 'state';
                    throw $err("{$fn}() can only be used as \$name = {$fn}(...) at the top level of a component, not inside expressions, conditions or loops", $toks[$i]['p']);
                }
            }

            if ($t === T_FOREACH) {
                // foreach (<subject> as [$k =>] $v)
                $open = $i + 1;
                $close = $this->matchIn($toks, $open, '(', ')');
                $asIdx = null;
                for ($k = $open + 1; $k < $close; $k++) {
                    if ($toks[$k]['t'] === T_AS) {
                        $asIdx = $k;
                        break;
                    }
                }
                if ($asIdx !== null) {
                    for ($k = $asIdx + 1; $k < $close; $k++) {
                        if ($toks[$k]['t'] === T_VARIABLE) {
                            $var = substr($toks[$k]['v'], 1);
                            $mentioned[$var] = true;
                            $assignments[] = ['var' => $var, 'op' => 'foreach', 'from' => $open + 1, 'to' => $asIdx, 'blocks' => array_merge($blockStack, [count($blocks)]), 'depth' => 1, 'closure' => $scopes !== [], 'p' => $toks[$k]['p']];
                        }
                    }
                }
                continue;
            }

            if ($t !== T_VARIABLE) {
                continue;
            }
            $var = substr($toks[$i]['v'], 1);
            if ($var === 'this' || ($toks[$i - 1]['t'] ?? null) === T_OBJECT_OPERATOR) {
                continue;
            }
            $mentioned[$var] = true;

            // Pre-increment ++$x
            $before = $toks[$i - 1]['t'] ?? null;
            if ($before === T_INC || $before === T_DEC) {
                $assignments[] = ['var' => $var, 'op' => '++', 'from' => $i, 'to' => $i, 'blocks' => $blockStack, 'depth' => count($blockStack), 'closure' => $scopes !== [], 'p' => $toks[$i]['p']];
                continue;
            }

            // Walk $x[...]->y... to the assignment operator, if any
            $j = $i + 1;
            $mutation = false;
            while ($j < $n) {
                if ($toks[$j]['t'] === '[') {
                    $j = $this->matchIn($toks, $j, '[', ']') + 1;
                    $mutation = true;
                    continue;
                }
                if (in_array($toks[$j]['t'], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true) && ($toks[$j + 1]['t'] ?? null) === T_STRING) {
                    $j += 2;
                    $mutation = true;
                    continue;
                }
                break;
            }
            $opTok = $toks[$j]['t'] ?? null;
            if ($opTok === T_INC || $opTok === T_DEC) {
                $assignments[] = ['var' => $var, 'op' => '++', 'from' => $i, 'to' => $i, 'blocks' => $blockStack, 'depth' => count($blockStack), 'closure' => $scopes !== [], 'p' => $toks[$i]['p']];
                continue;
            }
            if ($opTok === null || !isset(self::ASSIGN_OPS[$opTok])) {
                continue;
            }
            $rhsFrom = $j + 1;
            $rhsTo = $this->statementEnd($toks, $rhsFrom);
            $op = $mutation ? 'mut' : (is_string($opTok) ? $opTok : 'op=');

            // $x = state(...) / context(...) / live(...)
            $first = $toks[$rhsFrom] ?? null;
            if (!$mutation && $opTok === '=' && $first !== null && $first['t'] === T_STRING
                && in_array(strtolower($first['v']), ['state', 'usestate', 'context', 'live'], true) && ($toks[$rhsFrom + 1]['t'] ?? null) === '(') {
                $lower = strtolower($first['v']);
                $isContext = $lower === 'context';
                if (!$isContext && $lower !== 'live') {
                    $declared[$var] = $rhsFrom;
                }
                $isLive = $lower === 'live';
                $fn = $isContext ? 'context' : ($isLive ? 'live' : 'state');
                if ($blockStack !== []) {
                    throw $err("{$fn}() can only be used at the top level of a component, not inside if/loops/closures", $first['p']);
                }
                if (isset($states[$var])) {
                    throw $err("State \${$var} is declared twice in {$component}", $toks[$i]['p']);
                }
                if (in_array($var, $paramNames, true)) {
                    throw $err("State \${$var} has the same name as a parameter of {$component}; rename one of them", $toks[$i]['p']);
                }
                $callClose = $this->matchIn($toks, $rhsFrom + 1, '(', ')');
                $initFrom = $toks[$rhsFrom + 2]['p'] ?? $toks[$callClose]['p'];
                if ($isContext) {
                    // context('key', default): the key is a string literal, so every component naming it shares it
                    $keyTok = $toks[$rhsFrom + 2] ?? null;
                    $afterKey = $toks[$rhsFrom + 3]['t'] ?? null;
                    if ($keyTok === null || $keyTok['t'] !== T_CONSTANT_ENCAPSED_STRING || !in_array($afterKey, [',', ')'], true)) {
                        throw $err("context() takes the context's name as a plain string first: \${$var} = context('cart', [])", $first['p']);
                    }
                    $key = stripcslashes(substr($keyTok['v'], 1, -1));
                    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/', $key)) {
                        throw $err("Context name '{$key}' should be a simple name like 'cart' or 'user.theme'", $keyTok['p']);
                    }
                    $contexts[$var] = $key;
                    $initFrom = $afterKey === ',' ? ($toks[$rhsFrom + 4]['p'] ?? $toks[$callClose]['p']) : $toks[$callClose]['p'];
                } elseif ($isLive) {
                    // live($initial) OR live($channel, $initial): find top-level comma if present
                    $lives[$var] = true;
                    $depth = 0;
                    $commaIdx = null;
                    for ($k = $rhsFrom + 2; $k < $callClose; $k++) {
                        $kt = $toks[$k]['t'];
                        if ($kt === '(' || $kt === '[' || $kt === '{') {
                            $depth++;
                        } elseif ($kt === ')' || $kt === ']' || $kt === '}') {
                            $depth--;
                        } elseif ($kt === ',' && $depth === 0) {
                            $commaIdx = $k;
                            break;
                        }
                    }
                    if ($rhsFrom + 2 >= $callClose) {
                        throw $err("live() requires a query or channel: \${$var} = live(list_orders()) or live('orders', list_orders())", $first['p']);
                    }
                    $initFrom = $commaIdx !== null
                        ? ($toks[$commaIdx + 1]['p'] ?? $toks[$callClose]['p'])
                        : ($toks[$rhsFrom + 2]['p'] ?? $toks[$callClose]['p']);
                }
                $init = substr($body, $initFrom, $toks[$callClose]['p'] - $initFrom);
                $stateOffsets[$var] = $bodyOffset + $initFrom + strlen($init) - strlen(ltrim($init));
                $init = trim($init);
                $states[$var] = $init === '' ? 'null' : $init;
                $i = $callClose;
                continue;
            }

            $assignments[] = ['var' => $var, 'op' => $op, 'from' => $rhsFrom, 'to' => $rhsTo, 'blocks' => $blockStack, 'depth' => count($blockStack), 'closure' => $scopes !== [], 'p' => $toks[$i]['p']];
        }

        // A state() variable the body assigns is computed: a plain variable from here on
        $inBody = [];
        foreach ($assignments as $a) {
            if (isset($declared[$a['var']]) && !$a['closure']) {
                $inBody[$a['var']] = $declared[$a['var']];
            }
        }
        if ($inBody !== []) {
            return $this->analyzeComponentBody($component, $this->plainDeclarations($body, $toks, $inBody), $bodyOffset, $paramNames, $browser, $boolParams, array_fill_keys(array_keys($inBody), true));
        }

        // Other state only changes in event handlers
        foreach ($assignments as $a) {
            if (isset($states[$a['var']])) {
                throw $err(
                    "State \${$a['var']} can only be changed in event handlers (onClick={() => ...}); the component body runs once, on the server",
                    $a['p'],
                );
            }
            if (isset($callTriggers[$a['var']])) {
                throw $err(
                    "\${$a['var']} is a call() trigger and cannot be reassigned",
                    $a['p'],
                );
            }
        }

        // The body's statements: if/else chains are followed so that values computed in their branches, and
        // the markup the component returns from them, can be recomputed in the browser
        $stmts = $this->parseStatements($toks, 0, $n);
        $guards = $this->guards($stmts);

        // Fixpoint: which variables depend on state, directly or through if/loop conditions
        $reactive = $states;
        $hasStates = $states !== [];
        // A closure's own $n is not the state $n: a closure with a local named like a state doesn't depend on it
        $refs = function (int $from, int $to) use ($toks, &$reactive, $closureLocal): bool {
            for ($k = $from; $k < $to; $k++) {
                if ($toks[$k]['t'] === T_VARIABLE && !isset($closureLocal[$k]) && isset($reactive[substr($toks[$k]['v'], 1)])) {
                    return true;
                }
            }
            return false;
        };
        $hasPagePath = function (int $from, int $to) use ($toks, $hasStates): bool {
            if (!$hasStates) {
                return false;
            }
            for ($k = $from; $k + 3 < $to; $k++) {
                if (in_array($toks[$k]['t'], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)
                    && $toks[$k + 1]['t'] === T_DOUBLE_COLON
                    && $toks[$k + 2]['t'] === T_STRING
                    && strtolower($toks[$k + 2]['v']) === 'path'
                    && $toks[$k + 3]['t'] === '(') {
                    return true;
                }
            }
            return false;
        };
        $dependent = [];
        if ($browser) {
            foreach ($assignments as $a) {
                $dependent[$a['var']] = true;
            }
        }
        do {
            $changed = false;
            $tainted = [];
            foreach ($blocks as $b => $block) {
                $tainted[$b] = $refs($block['from'], $block['to']) || $hasPagePath($block['from'], $block['to'])
                    || ($block['prev'] !== null && ($tainted[$block['prev']] ?? false));
            }
            $taintedRanges = [];
            foreach ($guards as $g) {
                foreach ($g['conds'] as [$cf, $ct]) {
                    if ($refs($cf, $ct) || $hasPagePath($cf, $ct)) {
                        $taintedRanges[] = [$g['from'], $g['to']];
                        break;
                    }
                }
            }
            foreach ($assignments as $a) {
                if (isset($dependent[$a['var']])) {
                    continue;
                }
                $dep = $refs($a['from'], $a['to']) || $hasPagePath($a['from'], $a['to']);
                foreach ($a['blocks'] as $b) {
                    if ($tainted[$b] ?? false) {
                        $dep = true;
                    }
                }
                foreach ($taintedRanges as [$rf, $rt]) {
                    if ($a['from'] >= $rf && $a['from'] < $rt) {
                        $dep = true;
                    }
                }
                if ($dep) {
                    $dependent[$a['var']] = true;
                    $reactive[$a['var']] = true;
                    $changed = true;
                }
            }
        } while ($changed);

        $byVar = [];
        foreach ($assignments as $a) {
            $byVar[$a['var']][] = $a;
        }

        // The code between two tokens (exclusive), trimmed, with its template offset: JSX placeholders are
        // comments, so the tokens alone would miss markup
        $span = function (int $after, int $before) use ($toks, $body, $bodyOffset, $n): array {
            $from = $toks[$after]['p'] + strlen($toks[$after]['v']);
            $to = $before < $n ? $toks[$before]['p'] : strlen($body);
            $text = substr($body, $from, max(0, $to - $from));
            $lead = strlen($text) - strlen(ltrim($text));
            $text = trim($text);
            return ['expr' => $text === '' ? 'null' : $text, 'offset' => $bodyOffset + $from + $lead];
        };
        $inGuard = function (int $k) use ($guards): bool {
            foreach ($guards as $g) {
                if ($k >= $g['from'] && $k < $g['to']) {
                    return true;
                }
            }
            return false;
        };

        // Locals with one value, computed from state: `$show = $open && $admin; if ($show)` is seen through
        $single = [];
        foreach (array_keys($dependent) as $var) {
            $a = $byVar[$var][0];
            if (count($byVar[$var]) === 1 && $a['op'] === '=' && $a['depth'] === 0 && !$inGuard($a['from']) && !in_array($var, $paramNames, true)) {
                $single[$var] = [$a['from'], $a['to']];
            }
        }
        // A condition of an if, for a tree: one that reads no state is the server's to decide (see condition()).
        // A value for a tree: `$admin ? $a : $b` is an if too
        $fixed = array_fill_keys($paramNames, true);
        foreach ($byVar as $var => $list) {
            $fixed[$var] = count($list) === 1 && !isset($fixed[$var]) && $list[0]['op'] === '=' && $list[0]['depth'] === 0 && !$inGuard($list[0]['from']);
        }
        // Variables that stay the same while the browser evaluates a condition twice: state too, when only handlers set it
        $asked = array_filter($fixed) + array_fill_keys(array_diff(array_keys($states), array_keys($byVar)), true);
        for ($k = 2; $k + 1 < $n; $k++) {
            // (an argument may be changed by reference: array_pop($rows))
            if ($toks[$k]['t'] === T_VARIABLE && in_array($toks[$k + 1]['t'], [',', ')'], true)
                && ($toks[$k - 1]['t'] === ',' || ($toks[$k - 1]['t'] === '(' && in_array($toks[$k - 2]['t'], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_VARIABLE, ')'], true)))) {
                unset($fixed[substr($toks[$k]['v'], 1)]);
                if (!self::onlyReads($toks, $k)) {
                    unset($asked[substr($toks[$k]['v'], 1)]);
                }
            }
        }
        $decisionIds = ['fixed' => array_filter($fixed), 'asked' => $asked, 'bool' => array_fill_keys(array_filter($boolParams, static fn (string $p): bool => !isset($byVar[$p])), true)];
        $stateful = static fn (int $from, int $to): bool => $refs($from, $to) || $hasPagePath($from, $to);
        $cond = $browser
            ? static fn (int $from, int $to): array => $span($from - 1, $to)
            : function (int $from, int $to) use ($toks, $span, $stateful, $single, $closureLocal, &$decisionIds, &$flag): array {
                return $this->condition($toks, $from, $to, $span, $stateful, $single, $flag, $closureLocal, $decisionIds);
            };
        // `$show = $n > 0; if (!$admin) $show = false;`: when a local with more than one value can be true
        $flags = [];
        $flag = function (string $var) use (&$flags, &$decisionIds, &$flag, $dependent, $byVar, $paramNames, $stmts, $toks, $span, $stateful, $single, $closureLocal, $cond, $bodyOffset): ?array {
            if (!array_key_exists($var, $flags)) {
                $flags[$var] = null;
                if (isset($dependent[$var]) && !in_array($var, $paramNames, true)) {
                    // (not an arrow function: it would number the decisions in a copy)
                    $truth = function (int $from, int $to) use ($toks, $span, $stateful, $single, &$flag, $closureLocal, &$decisionIds): array {
                        return $this->truth($toks, $from, $to, $span, $stateful, $single, $flag, $closureLocal, $decisionIds);
                    };
                    $flags[$var] = $this->branchValue($var, $byVar[$var], $stmts, $toks, $closureLocal, $truth, $cond, $bodyOffset);
                }
            }
            return $flags[$var];
        };
        $value = $browser
            ? static fn (int $from, int $to): array => $span($from - 1, $to)
            : fn (int $from, int $to): array => $this->valueTree($toks, $from, $to, $span, $cond);

        $derived = [];
        $dependents = [];
        foreach (array_keys($dependent) as $var) {
            $list = $byVar[$var];
            $a = $list[0];
            if (in_array($var, $paramNames, true)) {
                $dependents[$var] = true;
            } elseif (isset($single[$var])) {
                $derived[$var] = $value($a['from'], $a['to']);
            } elseif (($tree = $this->branchValue($var, $list, $stmts, $toks, $closureLocal, $value, $cond, $bodyOffset)) !== null) {
                $derived[$var] = $tree;
            } else {
                $dependents[$var] = true;
            }
        }

        $locals = [];
        foreach (array_merge(array_keys($mentioned), $paramNames) as $var) {
            if (!isset($states[$var]) && !isset($derived[$var]) && !isset($dependents[$var]) && !isset($callTriggers[$var])) {
                $locals[$var] = true;
            }
        }

        $root = $this->returnTree($stmts, $toks, $returnToks, $refs, $value, $cond, $bodyOffset, $byVar, $locals, $err, $browser);
        $pageEffects = $browser ? [] : $this->pageEffects($stmts, $toks, $returnToks, $stateful, $value, $cond, $bodyOffset, $err);
        $decisions = [];
        foreach ([...array_values($derived), ...($root !== null ? [$root['tree']] : []), ...array_column($pageEffects, 'tree')] as $tree) {
            $decisions += $this->decisions($tree, $toks, $bodyOffset);
        }
        [$decisions, [$derived, $root, $pageEffects]] = $this->inSourceOrder($decisions, [$derived, $root, $pageEffects]);

        $returns = [];
        foreach (array_keys($returnToks) as $k) {
            $semi = $this->exprEnd($toks, $k + 1, $n);
            $from = $toks[$k]['p'] + strlen($toks[$k]['v']);
            $returns[] = [$from, $semi < $n ? $toks[$semi]['p'] : $from];
        }

        // Markup in the expressions the browser recomputes is rendered there too: the server renders it without
        // the markers of markup that stays put (template offsets of the code, relative to the body)
        $markup = [];
        foreach ($derived as $tree) {
            foreach (self::leaves($tree) as $leaf) {
                $markup[] = [$leaf['offset'] - $bodyOffset, $leaf['offset'] - $bodyOffset + strlen($leaf['expr'])];
            }
        }

        return ['states' => $states, 'contexts' => $contexts, 'lives' => $lives, 'derived' => $derived, 'dependents' => $dependents, 'locals' => $locals, 'root' => $root, 'markup' => $markup, 'stateOffsets' => $stateOffsets, 'pageEffects' => $pageEffects, 'decisions' => $decisions, 'returns' => $returns, 'calls' => $calls, 'callTriggers' => $callTriggers, 'body' => $body, 'computed' => $computed];
    }

    /**
     * The body with `$x = state(value)` written as `$x = value`, at the same offsets, for the variables in $declared
     * (=> the index of their `state`): the body computes them, so they are plain variables.
     *
     * @param list<array{t: int|string, v: string, p: int}> $toks
     * @param array<string, int> $declared
     */
    private function plainDeclarations(string $body, array $toks, array $declared): string
    {
        foreach ($declared as $at) {
            $open = $at + 1;
            $close = $this->matchIn($toks, $open, '(', ')');
            $from = $toks[$open]['p'] + 1;
            $empty = trim(substr($body, $from, $toks[$close]['p'] - $from)) === '';
            $name = strlen($toks[$at]['v']);
            $body = substr_replace($body, str_pad($empty ? 'null' : '', $name), $toks[$at]['p'], $name);
            if ($toks[$close - 1]['t'] === ',') {
                $body[$toks[$close - 1]['p']] = ' ';
            }
            // state($a ?: $b) . 'c' keeps its parentheses
            if ($empty || ($toks[$close + 1]['t'] ?? null) === ';') {
                $body[$toks[$open]['p']] = ' ';
                $body[$toks[$close]['p']] = ' ';
            }
        }
        return $body;
    }

    /**
     * Parses `[$data, $status, $error, $loading, $run] = call($target, initial: ..., method: ..., headers: ..., body: ..., credentials: ..., lazy: ...)`.
     *
     * @param list<array{t: int|string, v: string, p: int}> $toks
     * @param array<string, string> $states
     * @param array<string, int> $callTriggers
     * @param Closure(string, int): CompileError $err
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function parseCallDecl(
        string $body,
        int $bodyOffset,
        array $toks,
        int $bracketOpen,
        int $bracketClose,
        int $callOpen,
        array $states,
        array $callTriggers,
        Closure $err,
    ): array {
        // 1. Parse destructuring slots [0..7]
        $slotNames = ['data', 'status', 'error', 'loading', 'run', 'progress', 'errorData', 'code'];
        $vars = ['data' => null, 'status' => null, 'error' => null, 'loading' => null, 'run' => null, 'progress' => null, 'errorData' => null, 'code' => null];
        $slot = 0;
        $seen = [];
        $cur = [];
        $flushSlot = static function () use (&$cur, &$slot, &$vars, &$seen, $slotNames, $states, $callTriggers, $err, $toks, $bracketOpen): void {
            if ($slot >= count($slotNames)) {
                throw $err('call() returns at most 8 values: [$data, $status, $error, $loading, $run, $progress, $errorData, $code]', $cur[0]['p'] ?? $toks[$bracketOpen]['p']);
            }
            if ($cur !== []) {
                if (count($cur) !== 1 || $cur[0]['t'] !== T_VARIABLE) {
                    throw $err('call() destructuring expects variable names: [$data, $status, $error, $loading, $run]', $cur[0]['p']);
                }
                $name = substr($cur[0]['v'], 1);
                if (isset($seen[$name]) || isset($states[$name]) || isset($callTriggers[$name])) {
                    throw $err("Duplicate variable \${$name} in call() destructuring", $cur[0]['p']);
                }
                $seen[$name] = true;
                $vars[$slotNames[$slot]] = $name;
            }
            $slot++;
            $cur = [];
        };
        for ($k = $bracketOpen + 1; $k < $bracketClose; $k++) {
            if ($toks[$k]['t'] === ',') {
                $flushSlot();
                continue;
            }
            $cur[] = $toks[$k];
        }
        if ($cur !== []) {
            $flushSlot();
        }
        if ($seen === []) {
            throw $err('call() needs at least one destructured variable, e.g. [$data, $status, $error, $loading, $run] = call(...)', $toks[$bracketOpen]['p']);
        }

        // 2. Parse call(...) arguments
        $callClose = $this->matchIn($toks, $callOpen, '(', ')');
        if ($callClose >= count($toks)) {
            throw $err('Unclosed call(...)', $toks[$callOpen]['p']);
        }
        $argRanges = [];
        $depth = 0;
        $start = $callOpen + 1;
        for ($k = $callOpen + 1; $k < $callClose; $k++) {
            $kt = $toks[$k]['t'];
            if ($kt === '(' || $kt === '[' || $kt === '{') {
                $depth++;
            } elseif ($kt === ')' || $kt === ']' || $kt === '}') {
                $depth--;
            } elseif ($kt === ',' && $depth === 0) {
                if ($k > $start) {
                    $argRanges[] = [$start, $k];
                }
                $start = $k + 1;
            }
        }
        if ($callClose > $start) {
            $argRanges[] = [$start, $callClose];
        }
        if ($argRanges === []) {
            throw $err('call() requires a URL or callback as its first argument', $toks[$callOpen]['p']);
        }

        $sliceRange = static function (int $fromIdx, int $toIdx) use ($body, $bodyOffset, $toks): array {
            $bStart = $toks[$fromIdx]['p'];
            $last = $toks[$toIdx - 1];
            $bEnd = $last['p'] + strlen($last['v']);
            $raw = substr($body, $bStart, max(0, $bEnd - $bStart));
            $lead = strlen($raw) - strlen(ltrim($raw));
            return ['expr' => trim($raw), 'offset' => $bodyOffset + $bStart + $lead];
        };

        $allowedOpts = ['initial', 'method', 'headers', 'body', 'credentials', 'lazy'];
        $target = null;
        $targetFrom = 0;
        $targetTo = 0;
        $options = [];
        foreach ($argRanges as $idx => [$af, $at]) {
            $isNamed = $af + 1 < $at && $toks[$af]['t'] === T_STRING && $toks[$af + 1]['t'] === ':';
            if ($idx === 0) {
                if ($isNamed) {
                    throw $err('The first argument to call() must be a positional URL or callback', $toks[$af]['p']);
                }
                $target = $sliceRange($af, $at);
                $targetFrom = $af;
                $targetTo = $at;
                continue;
            }
            if (!$isNamed) {
                throw $err('Additional arguments to call() must be named options (initial:, method:, headers:, body:, credentials:, lazy:)', $toks[$af]['p']);
            }
            $optName = $toks[$af]['v'];
            if (!in_array($optName, $allowedOpts, true)) {
                throw $err("call() has no option '{$optName}'; it takes initial:, method:, headers:, body:, credentials:, or lazy:", $toks[$af]['p']);
            }
            if ($af + 2 >= $at) {
                throw $err("Option '{$optName}:' in call() needs a value", $toks[$af]['p']);
            }
            $options[$optName] = $sliceRange($af + 2, $at);
        }

        // 3. Detect callback target and parameter count
        $firstTok = $toks[$targetFrom];
        if ($firstTok['t'] === T_STRING && strtolower($firstTok['v']) === 'async') {
            throw $err(
                "'async' is not supported in Lyn: server functions run asynchronously automatically, and external browser calls use [\$data, \$status, \$error, \$loading, \$run] = call(...)",
                $firstTok['p'],
            );
        }
        $isCallback = false;
        $paramCount = 0;
        if ($firstTok['t'] === T_FN || $firstTok['t'] === T_FUNCTION) {
            $isCallback = true;
            $pOpen = $targetFrom + 1;
            while ($pOpen < $targetTo && $toks[$pOpen]['t'] !== '(') {
                $pOpen++;
            }
            $paramCount = $pOpen < $targetTo ? $this->countCallbackParams($toks, $pOpen, $targetTo) : 0;
        } elseif ($firstTok['t'] === '(') {
            $pClose = $this->matchIn($toks, $targetFrom, '(', ')');
            if ($pClose < $targetTo) {
                $after = $pClose + 1;
                while ($after < $targetTo && $toks[$after]['t'] !== T_DOUBLE_ARROW && $toks[$after]['t'] !== '{') {
                    $after++;
                }
                if ($after < $targetTo && $toks[$after]['t'] === T_DOUBLE_ARROW) {
                    $isCallback = true;
                    $paramCount = $this->countCallbackParams($toks, $targetFrom, $pClose + 1);
                }
            }
        } elseif (($firstTok['t'] === T_STRING || $firstTok['t'] === T_VARIABLE) && ($toks[$targetFrom + 1]['t'] ?? null) === T_DOUBLE_ARROW) {
            $isCallback = true;
            $paramCount = 1;
        }
        if ($isCallback) {
            foreach (['method', 'headers', 'body', 'credentials'] as $httpOpt) {
                if (isset($options[$httpOpt])) {
                    throw $err("Option '{$httpOpt}:' only applies when call() is given a URL string, not a callback", $options[$httpOpt]['offset'] - $bodyOffset);
                }
            }
        }

        return [[
            'callStart' => $toks[$bracketClose + 2]['p'],
            'callEnd' => $toks[$callClose]['p'] + 1,
            'callOffset' => $toks[$bracketClose + 2]['p'],
            'vars' => $vars,
            'target' => $target['expr'],
            'targetOffset' => $target['offset'],
            'isCallback' => $isCallback,
            'paramCount' => $paramCount,
            'options' => $options,
        ], $callClose];
    }

    /** @param list<array{t: int|string, v: string, p: int}> $toks */
    private function countCallbackParams(array $toks, int $openParen, int $limit): int
    {
        $close = min($this->matchIn($toks, $openParen, '(', ')'), $limit);
        if ($openParen + 1 >= $close) {
            return 0;
        }
        $count = 1;
        $depth = 0;
        for ($k = $openParen + 1; $k < $close; $k++) {
            $kt = $toks[$k]['t'];
            if ($kt === '(' || $kt === '[' || $kt === '{') {
                $depth++;
            } elseif ($kt === ')' || $kt === ']' || $kt === '}') {
                $depth--;
            } elseif ($kt === ',' && $depth === 0 && $k + 1 < $close) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Collects reactive Page::title(), Page::head(), and Page::redirect() statements in the component body, each with
     * what it is given as a tree of the conditions that decide whether the body gets to it: the ifs around it, and the
     * ones before it that return.
     *
     * @param list<array<string, mixed>> $stmts
     * @param list<array{t: int|string, v: string, p: int}> $toks
     * @param array<int, true> $returnToks
     * @param Closure(int, int): bool $stateful
     * @param Closure(int, int): array<string, mixed> $value
     * @param Closure(int, int): array<string, mixed> $cond
     * @param Closure(string, int): CompileError $err
     * @return list<array{kind: string, class: string, tree: array<string, mixed>, at: int}>
     */
    private function pageEffects(array $stmts, array $toks, array $returnToks, Closure $stateful, Closure $value, Closure $cond, int $bodyOffset, Closure $err): array
    {
        $calls = [];
        $find = function (array $list) use (&$find, &$calls, $toks): void {
            foreach ($list as $s) {
                if ($s['k'] === 'block') {
                    $find($s['body']);
                } elseif ($s['k'] === 'if') {
                    foreach ($s['branches'] as $b) {
                        $find($b['body']);
                    }
                } elseif ($s['k'] === 'other' && ($call = $this->matchPageCall($toks, $s['from'], $s['to'])) !== null) {
                    $calls[$s['from']] = $call;
                }
            }
        };
        $find($stmts);

        $returns = static function (array $s) use ($returnToks): bool {
            foreach ($returnToks as $k => $_) {
                if ($k >= $s['from'] && $k < $s['to']) {
                    return true;
                }
            }
            return false;
        };
        $size = 0;
        // What $set gives when the body has run as far as it goes, from $cur: $set has the value of the calls it is about
        $walk = function (array $stmts, array $cur, array $set) use (&$walk, &$size, $returns, $cond): array {
            $size++;
            foreach ($stmts as $idx => $s) {
                if ($size > 500) {
                    return $cur;
                }
                if ($s['k'] === 'return') {
                    return $cur;
                }
                // After an if that returns, the rest runs on the paths that don't
                $rest = $returns($s) ? array_slice($stmts, $idx + 1) : null;
                if ($s['k'] === 'block') {
                    if ($rest !== null) {
                        return $walk(array_merge($s['body'], $rest), $cur, $set);
                    }
                    $cur = $walk($s['body'], $cur, $set);
                } elseif ($s['k'] === 'if') {
                    $values = [];
                    $same = true;
                    foreach ($s['branches'] as $b) {
                        $values[] = $value = $walk(array_merge($b['body'], $rest ?? []), $cur, $set);
                        $same = $same && $value === $values[0];
                    }
                    $else = $s['branches'][count($s['branches']) - 1]['cond'] === null;
                    $fallback = $else || $rest === null ? $cur : $walk($rest, $cur, $set);
                    if ($same && ($else || $fallback === $values[0])) {
                        $cur = $values[0];
                    } else {
                        $cur = $this->chain($s['branches'], $values, $fallback, $cond);
                    }
                    if ($rest !== null) {
                        return $cur;
                    }
                } elseif (isset($set[$s['from']])) {
                    $cur = $set[$s['from']];
                }
            }
            return $cur;
        };

        $depends = static function (array $tree) use (&$depends): bool {
            if (isset($tree['cond'])) {
                return ($tree['reactive'] ?? false) || $depends($tree['cond']) || $depends($tree['then']) || $depends($tree['else']);
            }
            return isset($tree['terms']) || isset($tree['not']) || (!isset($tree['decide']) && ($tree['reactive'] ?? true));
        };
        $effects = [];
        $effect = function (array $of) use (&$effects, &$size, $walk, $depends, $calls, $toks, $value, $stateful, $bodyOffset, $stmts, $err): void {
            $set = [];
            foreach ($of as $from) {
                $call = $calls[$from];
                $set[$from] = $value($call['argFrom'], $call['argTo']) + ['reactive' => $stateful($call['argFrom'], $call['argTo'])];
            }
            $last = $of[count($of) - 1];
            $at = $toks[$last]['p'];
            $size = 0;
            $tree = $walk($stmts, ['expr' => 'null', 'offset' => $bodyOffset + $at, 'reactive' => false], $set);
            if (!$depends($tree)) {
                return;
            }
            if ($size > 500) {
                throw $err("Page::{$calls[$last]['method']}() depends on state, and there are too many ifs that return before it for the browser to follow. Choose its value in one variable first", $at);
            }
            $effects[] = ['kind' => $calls[$last]['method'], 'class' => $calls[$last]['class'], 'tree' => $tree, 'at' => $at];
        };

        // Page::title(): the last one that ran wins. Page::head() and Page::redirect(): each on its own
        $titles = array_keys(array_filter($calls, static fn (array $c): bool => $c['method'] === 'title'));
        if ($titles !== []) {
            $effect($titles);
        }
        foreach ($calls as $from => $call) {
            if ($call['method'] !== 'title') {
                $effect([$from]);
            }
        }
        return $effects;
    }

    /**
     * Matches a standalone `Class::title($x);`, `Class::head($x);`, or `Class::redirect($url[, $status]);` statement.
     *
     * @param list<array{t: int|string, v: string, p: int}> $toks
     * @return array{class: string, method: string, argFrom: int, argTo: int}|null
     */
    private function matchPageCall(array $toks, int $from, int $to): ?array
    {
        if ($from + 4 >= $to) {
            return null;
        }
        if (!in_array($toks[$from]['t'], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) {
            return null;
        }
        if ($toks[$from + 1]['t'] !== T_DOUBLE_COLON || $toks[$from + 2]['t'] !== T_STRING || $toks[$from + 3]['t'] !== '(') {
            return null;
        }
        $method = strtolower($toks[$from + 2]['v']);
        if (!in_array($method, ['title', 'head', 'redirect'], true)) {
            return null;
        }
        $close = $this->matchIn($toks, $from + 3, '(', ')');
        if ($close >= $to || ($close + 1 < $to && $toks[$close + 1]['t'] !== ';')) {
            return null;
        }
        $argFrom = $from + 4;
        if ($argFrom >= $close) {
            return null;
        }
        $argTo = $close;
        $depth = 0;
        for ($k = $argFrom; $k < $close; $k++) {
            $kt = $toks[$k]['t'];
            if ($kt === '(' || $kt === '[' || $kt === '{') {
                $depth++;
            } elseif ($kt === ')' || $kt === ']' || $kt === '}') {
                $depth--;
            } elseif ($kt === ',' && $depth === 0) {
                $argTo = $k;
                break;
            }
        }
        return ['class' => $toks[$from]['v'], 'method' => $method, 'argFrom' => $argFrom, 'argTo' => $argTo];
    }

    /**
     * The value of $var, assigned in the branches of if/else chains (and possibly before them), as a tree of
     * conditions: ['cond' => code, 'then' => tree, 'else' => tree] or code ['expr' => ..., 'offset' => ...].
     * Null when it is assigned any other way (in a loop, with .=, as an array element) or read before its last
     * assignment, where the browser would need the value it had at that point.
     *
     * @param list<array> $list the variable's assignments
     * @return array<string, mixed>|null
     */
    private function branchValue(string $var, array $list, array $stmts, array $toks, array $closureLocal, Closure $value, Closure $cond, int $bodyOffset): ?array
    {
        $last = 0;
        $lhs = [];
        foreach ($list as $a) {
            $last = max($last, $a['to']);
            $lhs[$a['p']] = true;
        }
        for ($k = 0; $k < $last; $k++) {
            if ($toks[$k]['t'] === T_VARIABLE && $toks[$k]['v'] === '$' . $var && !isset($closureLocal[$k]) && !isset($lhs[$toks[$k]['p']])) {
                return null;
            }
        }

        $seen = 0;
        $walk = function (array $stmts, array $cur) use (&$walk, &$seen, $var, $value, $cond): array {
            foreach ($stmts as $s) {
                if ($s['k'] === 'assign' && $s['var'] === $var) {
                    $cur = $value($s['expr'][0], $s['expr'][1]);
                    $seen++;
                } elseif ($s['k'] === 'block') {
                    $cur = $walk($s['body'], $cur);
                } elseif ($s['k'] === 'if') {
                    $values = [];
                    $changed = false;
                    foreach ($s['branches'] as $b) {
                        $values[] = $then = $walk($b['body'], $cur);
                        $changed = $changed || $then !== $cur;
                    }
                    if ($changed) {
                        $cur = $this->chain($s['branches'], $values, $cur, $cond);
                    }
                }
            }
            return $cur;
        };
        $tree = $walk($stmts, ['expr' => 'null', 'offset' => $bodyOffset + $toks[$list[0]['from']]['p'], 'const' => false]);
        return $seen === count($list) ? $tree : null;
    }

    /**
     * Folds the branches of an if/elseif/else chain into a tree of conditions.
     *
     * @param list<array> $branches
     * @param list<array> $values the tree of each branch
     * @param array $fallback the tree when no branch runs (there is no else)
     * @param Closure(int, int): array<string, mixed> $cond a condition for the tree, from its tokens (see condition())
     */
    private function chain(array $branches, array $values, array $fallback, Closure $cond): array
    {
        $tree = $fallback;
        if ($branches[count($branches) - 1]['cond'] === null) {
            $tree = array_pop($values);
        }
        for ($k = count($values) - 1; $k >= 0; $k--) {
            [$cf, $ct] = $branches[$k]['cond'];
            $tree = ['cond' => $cond($cf, $ct), 'then' => $values[$k], 'else' => $tree];
        }
        return $tree;
    }

    /**
     * The condition of an if for a tree: its code, ['expr' => ..., 'offset' => ...], or when it reads no state, also
     * 'decide' => the number the server decides it under, so the browser gets the answer and not what it reads.
     * In one that reads state, the operands of its && and || that don't are the server's too, also through ! and
     * locals computed once: ['op' => '&&' or '||', 'terms' => conditions, 'offset' => ...] or ['not' => condition, ...].
     * Code the browser evaluates as it is may have a 'may': a tree of conditions that is true when the code is, for
     * what can come of it on this page (see Decisions::may()), and 'asks' => its number and whether it goes the same way
     * as the first condition that asks the same.
     *
     * @param Closure(int, int): array{expr: string, offset: int} $span
     * @param Closure(int, int): bool $stateful
     * @param array<string, array{0: int, 1: int}> $single locals with one value, and the tokens of it
     * @param Closure(string): (array<string, mixed>|null) $flag the tree of truth()s of a local with more than one value
     * @param array<int, true> $closureLocal
     * @param array<string, int|array<string, true>> $ids tokens of a condition => its number (and 'next', the next
     *        one; 'fixed', the variables with one value; and what sameDecision() keeps)
     * @return array<string, mixed>
     */
    private function condition(array $toks, int $from, int $to, Closure $span, Closure $stateful, array $single, Closure $flag, array $closureLocal, array &$ids): array
    {
        $code = $span($from - 1, $to);
        if (!$stateful($from, $to)) {
            if (!str_contains($code['expr'], '__PE_JSX_')) {
                $ids['next'] ??= 1;
                $code['decide'] = $ids["{$from}-{$to}"] ??= $ids['next']++;
                $code['toks'] = [$from, $to];
                $code['as'] = $this->sameDecision($toks, $from, $to, $code, $ids);
            }
            return $code;
        }
        $code['bool'] = $this->boolCode($toks, $from, $to, $ids['bool'] ?? []);
        $question = str_contains($code['expr'], '__PE_JSX_') ? null : $this->question($toks, $from, $to, $ids['asked'] ?? [], true);
        if ($question !== null) {
            $ids['states'] ??= Decisions::STATE;
            $code['asks'] = [$ids["state {$question[0]}"] ??= $ids['states']++, $question[1]];
        }
        $followed = static fn (array $c): bool => isset($c['decide']) || isset($c['terms']) || isset($c['not']) || isset($c['may']);
        $part = function (int $f, int $t) use ($toks, $span, $stateful, &$single, $flag, $closureLocal, &$ids): array {
            return $this->condition($toks, $f, $t, $span, $stateful, $single, $flag, $closureLocal, $ids);
        };
        $truth = function (int $f, int $t) use ($toks, $span, $stateful, &$single, $flag, $closureLocal, &$ids): array {
            return $this->truth($toks, $f, $t, $span, $stateful, $single, $flag, $closureLocal, $ids);
        };
        while ($to - $from > 2 && $toks[$from]['t'] === '(' && $this->matchIn($toks, $from, '(', ')') === $to - 1) {
            $from++;
            $to--;
        }
        if ($to - $from === 1 && $toks[$from]['t'] === T_VARIABLE) {
            $name = substr($toks[$from]['v'], 1);
            if (isset($closureLocal[$from])) {
                return $code;
            }
            if (!isset($single[$name])) {
                $may = $flag($name);
                return $may !== null ? $code + ['may' => $may] : $code;
            }
            [$f, $t] = $single[$name];
            unset($single[$name]); // ($a = $b; $b = $a;)
            foreach ($this->operators($toks, $f, $t) as $op => $_) {
                if (in_array($op, [T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR], true)) {
                    return $code; // ($show = $open and $admin is ($show = $open) and $admin)
                }
            }
            $seen = $part($f, $t);
            if (isset($seen['terms']) || isset($seen['not'])) {
                return $seen;
            }
            return isset($seen['may']) ? $code + ['may' => $seen['may']] : ['bool' => self::isBool($seen)] + array_intersect_key($seen, ['asks' => true]) + $code;
        }

        // From the operator that binds least. What binds less than the ones here (=, print, fn): just code
        $ops = $this->operators($toks, $from, $to);
        foreach ([[T_LOGICAL_OR, '||'], [T_LOGICAL_XOR, null], [T_LOGICAL_AND, '&&'], ['=', null], ['?', '?'], [T_COALESCE, null], [T_BOOLEAN_OR, '||'], [T_BOOLEAN_AND, '&&'],
            ['|', null], ['^', null], [T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, null], [T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG, null]] as [$t, $op]) {
            if (!isset($ops[$t])) {
                continue;
            }
            if ($op === null) {
                return $code;
            }
            if ($op === '?') {
                $if = $ops['?'][0];
                $else = $ops[':'][0] ?? null;
                if ($else === null || count($ops['?']) > 1) {
                    return $code; // (PHP has a ?: in a ?: in parentheses)
                }
                return $code + ['may' => $else === $if + 1
                    ? ['op' => '||', 'terms' => [$a = $truth($from, $if), $b = $truth($else + 1, $to)], 'bool' => self::isBool($a) && self::isBool($b)]
                    : ['cond' => $part($from, $if), 'then' => $truth($if + 1, $else), 'else' => $truth($else + 1, $to)]];
            }
            $terms = [];
            $start = $from;
            foreach ([...$ops[$t], $to] as $k) {
                $terms[] = $part($start, $k);
                $start = $k + 1;
            }
            return array_filter($terms, $followed) !== [] ? ['op' => $op, 'terms' => $terms, 'offset' => $code['offset']] : $code;
        }

        // $show === true, false == $show: no more than $show (or !$show) says
        foreach ([T_IS_IDENTICAL => true, T_IS_EQUAL => true, T_IS_NOT_IDENTICAL => false, T_IS_NOT_EQUAL => false] as $t => $same) {
            $k = $ops[$t][0] ?? null;
            if ($k === null || count($ops[$t]) > 1) {
                continue;
            }
            foreach ([[$from, $k, $k + 1, $to], [$k + 1, $to, $from, $k]] as [$lf, $lt, $f, $t2]) {
                $word = $lt - $lf === 1 && $toks[$lf]['t'] === T_STRING ? strtolower($toks[$lf]['v']) : '';
                if ($word === 'true' || $word === 'false') {
                    $of = $truth($f, $t2);
                    $is = $word === 'true' ? $of : ['not' => $of];
                    if (($t === T_IS_IDENTICAL || $t === T_IS_NOT_IDENTICAL) && !self::isBool($of)) {
                        $is = ['op' => '&&', 'terms' => [$is, ['expr' => '']]]; // (1 === true is false)
                    }
                    return $code + ['may' => $same ? $is : ['not' => $is]];
                }
            }
            return $code;
        }
        if ($toks[$from]['t'] === '!' || $toks[$from]['t'] === T_BOOL_CAST) {
            $rest = $from + 1;
            $whole = $to - $rest === 1 || ($toks[$rest]['t'] === '(' && $this->matchIn($toks, $rest, '(', ')') === $to - 1) || in_array($toks[$rest]['t'], ['!', T_BOOL_CAST], true);
            if ($whole) {
                $inner = $part($rest, $to);
                if (!$followed($inner)) {
                    return $code;
                }
                return $toks[$from]['t'] === '!' ? ['not' => $inner, 'offset' => $code['offset']] : $code + ['may' => $inner];
            }
        }
        return $code;
    }

    /**
     * Numbers the server's decisions by where they are in the body, and has those that ask the same refer to the
     * first one there: what asks for them later does it in that order (see Decisions).
     *
     * @param array<int, array<string, mixed>> $decisions
     * @param array<mixed> $trees
     * @return array{0: array<int, array<string, mixed>>, 1: array<mixed>}
     */
    private function inSourceOrder(array $decisions, array $trees): array
    {
        uasort($decisions, static fn (array $a, array $b): int => [$a['from'], $b['to']] <=> [$b['from'], $a['to']]);
        $numbers = [];
        $first = [];
        $as = [];
        foreach ($decisions as $id => $d) {
            $numbers[$id] = count($numbers) + 1;
            [$of, $same] = $d['as'];
            $first[$of] ??= [$numbers[$id], $same];
            $as[$id] = [$first[$of][0], $first[$of][1] === $same];
        }
        $out = [];
        foreach ($decisions as $id => $d) {
            $out[$numbers[$id]] = ['as' => $as[$id]] + $d;
        }
        return [$out, Decisions::renumber($trees, $numbers, $as)];
    }

    /**
     * The first decision that asks the same as this one, and whether it has to go the same way: `if (!$admin) ...`
     * after `if ($admin) ...`. Only for what stays the same: variables with one value, no calls and no objects.
     *
     * @param array<string, mixed> $code the decision
     * @param array<string, mixed> $ids
     * @return array{0: int, 1: bool, 2?: array<string, mixed>} 2: the first decision
     */
    private function sameDecision(array $toks, int $from, int $to, array $code, array &$ids): array
    {
        $id = $code['decide'];
        $question = $this->question($toks, $from, $to, $ids['fixed'], false);
        if ($question === null) {
            return [$id, true];
        }
        [$text, $way] = $question;
        $first = $ids["={$text}"] ??= [$id, $way, $code + ['as' => [$id, true]]];
        return [$first[0], $first[1] === $way, ...($first[0] === $id ? [] : [$first[2]])];
    }

    /** Functions that give the same for the same arguments, and don't change them */
    private const READ_ONLY = ['count', 'sizeof', 'strlen', 'mb_strlen', 'trim', 'strtolower', 'strtoupper', 'mb_strtolower', 'mb_strtoupper', 'in_array',
        'array_key_exists', 'str_contains', 'str_starts_with', 'str_ends_with', 'is_null', 'is_array', 'is_string', 'is_int', 'is_numeric', 'intval', 'abs', 'min', 'max'];

    /** Whether the function a variable is an argument of, on its own, is one of READ_ONLY. */
    private static function onlyReads(array $toks, int $k): bool
    {
        for ($depth = 0, $j = $k - 1; $j > 0; $j--) {
            $t = $toks[$j]['t'];
            if ($t === ')' || $t === ']' || $t === '}') {
                $depth++;
            } elseif (($t === '(' || $t === '[' || $t === '{') && $depth-- === 0) {
                return $t === '(' && $toks[$j - 1]['t'] === T_STRING && in_array(strtolower($toks[$j - 1]['v']), self::READ_ONLY, true)
                    && !in_array($toks[$j - 2]['t'], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW, T_FUNCTION], true);
            }
        }
        return false;
    }

    /**
     * What a condition asks, the same for all that always have the same answer or always the opposite one, and whether
     * this one is true when the answer is yes. null when its answer may change: it calls something, or reads a
     * variable that isn't one of $fixed.
     *
     * @param array<string, true> $fixed
     * @param bool $calls whether it may call the functions of READ_ONLY
     * @return array{0: string, 1: bool}|null
     */
    private function question(array $toks, int $from, int $to, array $fixed, bool $calls): ?array
    {
        $way = true;
        for (;;) {
            if ($to - $from > 2 && $toks[$from]['t'] === '(' && $this->matchIn($toks, $from, '(', ')') === $to - 1) {
                $from++;
                $to--;
            } elseif ($toks[$from]['t'] === '!' && ($to - $from === 2 || ($toks[$from + 1]['t'] === '(' && $this->matchIn($toks, $from + 1, '(', ')') === $to - 1))) {
                $from++;
                $way = !$way;
            } else {
                break;
            }
        }
        // $a !== $b is !($a === $b)
        $not = null;
        $ops = $this->operators($toks, $from, $to);
        if (array_intersect_key($ops, array_flip(['=', '?', T_COALESCE, T_LOGICAL_OR, T_LOGICAL_XOR, T_LOGICAL_AND, T_BOOLEAN_OR, T_BOOLEAN_AND, '|', '^',
            T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG])) === []) {
            $not = $ops[T_IS_NOT_IDENTICAL][0] ?? $ops[T_IS_NOT_EQUAL][0] ?? null;
            $way = $not === null ? $way : !$way;
        }
        $text = '';
        for ($k = $from; $k < $to; $k++) {
            $t = $toks[$k]['t'];
            if ($calls && $t === '(' && $k > $from && $toks[$k - 1]['t'] === T_STRING && in_array(strtolower($toks[$k - 1]['v']), self::READ_ONLY, true)) {
                $t = '';
            }
            if (($t === T_VARIABLE && !isset($fixed[substr($toks[$k]['v'], 1)])) || in_array($t, [T_NEW, T_INC, T_DEC, T_FN, T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, '`'], true)
                || isset(self::ASSIGN_OPS[$t]) || ($t === '(' && $k > $from && in_array($toks[$k - 1]['t'], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_VARIABLE, ')', ']', '}'], true))) {
                return null;
            }
            $text .= ($k === $not ? ($t === T_IS_NOT_IDENTICAL ? '===' : '==') : $toks[$k]['v']) . ' ';
        }
        return [$text, $way];
    }

    /**
     * Whether a condition() or truth() is true or false, and nothing else that counts as one of them.
     *
     * @param array<string, mixed> $tree
     */
    private static function isBool(array $tree): bool
    {
        if (isset($tree['may'])) {
            return self::isBool($tree['may']);
        }
        if (isset($tree['cond'])) {
            return self::isBool($tree['then']) && self::isBool($tree['else']);
        }
        return $tree['bool'] ?? (isset($tree['terms']) || isset($tree['not']));
    }

    /**
     * Whether code can only be true or false, by how it looks: a comparison, &&, !, isset(), true, a bool parameter.
     *
     * @param array<string, true> $bools parameters of type bool
     */
    private function boolCode(array $toks, int $from, int $to, array $bools): bool
    {
        while ($to - $from > 2 && $toks[$from]['t'] === '(' && $this->matchIn($toks, $from, '(', ')') === $to - 1) {
            $from++;
            $to--;
        }
        $first = $toks[$from];
        if ($to - $from === 1) {
            return ($first['t'] === T_STRING && in_array(strtolower($first['v']), ['true', 'false'], true)) || ($first['t'] === T_VARIABLE && isset($bools[substr($first['v'], 1)]));
        }
        $ops = $this->operators($toks, $from, $to);
        foreach (['=', '?', T_COALESCE] as $t) {
            if (isset($ops[$t])) {
                return false;
            }
        }
        foreach ([T_LOGICAL_OR, T_LOGICAL_XOR, T_LOGICAL_AND, T_BOOLEAN_OR, T_BOOLEAN_AND] as $t) {
            if (isset($ops[$t])) {
                return true;
            }
        }
        foreach (['|', '^', T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG, T_SPACESHIP] as $t) {
            if (isset($ops[$t])) {
                return false;
            }
        }
        foreach ([T_IS_EQUAL, T_IS_NOT_EQUAL, T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, '<', '>', T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL, T_INSTANCEOF] as $t) {
            if (isset($ops[$t])) {
                return true;
            }
        }
        $at = $toks[$from + 1]['t'] === '(' ? $this->matchIn($toks, $from + 1, '(', ')') : $from + 1;
        return in_array($first['t'], ['!', T_BOOL_CAST, T_ISSET, T_EMPTY], true) && $at === $to - 1;
    }

    /**
     * The operators of an expression that aren't inside brackets, by the ones condition() and truth() look for.
     *
     * @return array<int|string, list<int>> token type => where they are
     */
    private function operators(array $toks, int $from, int $to): array
    {
        $out = [];
        $depth = 0;
        for ($k = $from; $k < $to; $k++) {
            $t = $toks[$k]['t'];
            if ($t === '(' || $t === '[' || $t === '{' || $t === T_CURLY_OPEN || $t === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($t === ')' || $t === ']' || $t === '}') {
                $depth--;
            } elseif ($depth === 0) {
                if (isset(self::ASSIGN_OPS[$t]) || in_array($t, [T_FN, T_FUNCTION, T_STATIC, T_PRINT, T_THROW, T_INCLUDE, T_REQUIRE, T_YIELD], true)) {
                    $t = '=';
                }
                $out[$t][] = $k;
            }
        }
        return $out;
    }

    /**
     * A value of a local whose truth a condition asks (`$show = $n > 0;`), as a condition(): what reads no state in it
     * is decided where it is assigned, and keeps its value ('keep').
     *
     * @param array<string, array{0: int, 1: int}> $single
     * @param array<int, true> $closureLocal
     * @param array<string, int> $ids
     * @return array<string, mixed>
     */
    private function truth(array $toks, int $from, int $to, Closure $span, Closure $stateful, array $single, Closure $flag, array $closureLocal, array &$ids): array
    {
        while ($to - $from > 2 && $toks[$from]['t'] === '(' && $this->matchIn($toks, $from, '(', ')') === $to - 1) {
            $from++;
            $to--;
        }
        $code = $span($from - 1, $to);
        if ($to - $from === 1) {
            $word = strtolower($toks[$from]['v']);
            if (in_array($toks[$from]['t'], [T_LNUMBER, T_DNUMBER], true)) {
                return $code + ['const' => (float) str_replace('_', '', $word) !== 0.0 || preg_match('/^0[xbo]?0*[1-9a-f]/', $word) === 1];
            }
            if ($toks[$from]['t'] === T_CONSTANT_ENCAPSED_STRING) {
                return $code + ['const' => !in_array(substr($word, 1, -1), ['', '0'], true)];
            }
            if ($toks[$from]['t'] === T_STRING && in_array($word, ['true', 'false', 'null'], true)) {
                return $code + ['const' => $word === 'true', 'bool' => $word !== 'null'];
            }
        }
        foreach ([T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR] as $op) {
            if (isset($this->operators($toks, $from, $to)[$op])) {
                return $code; // ($show = $open and $admin is ($show = $open) and $admin)
            }
        }
        $cond = $this->condition($toks, $from, $to, $span, $stateful, $single, $flag, $closureLocal, $ids);
        return isset($cond['decide']) ? $cond + ['keep' => true, 'bool' => $this->boolCode($toks, $from, $to, $ids['bool'] ?? [])] : $cond;
    }

    /**
     * The tokens of a value as a tree: `$admin ? $a : $b` like the if it stands for, when the server decides some of
     * its condition. Anything else is just code.
     *
     * @param Closure(int, int): array{expr: string, offset: int} $span
     * @param Closure(int, int): array<string, mixed> $cond
     * @return array<string, mixed>
     */
    private function valueTree(array $toks, int $from, int $to, Closure $span, Closure $cond): array
    {
        $code = $span($from - 1, $to);
        while ($to - $from >= 2 && $toks[$from]['t'] === '(' && $this->matchIn($toks, $from, '(', ')') === $to - 1) {
            $from++;
            $to--;
        }
        $depth = 0;
        $if = null;
        $else = null;
        for ($k = $from; $k < $to; $k++) {
            $t = $toks[$k]['t'];
            if ($t === '(' || $t === '[' || $t === '{' || $t === T_CURLY_OPEN || $t === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($t === ')' || $t === ']' || $t === '}') {
                $depth--;
            } elseif ($depth > 0) {
                continue;
            } elseif (isset(self::ASSIGN_OPS[$t]) || in_array($t, [T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR, T_FN, T_FUNCTION, T_STATIC, T_PRINT, T_THROW], true)) {
                return $code;
            } elseif ($t === '?') {
                if ($if !== null) {
                    return $code; // (PHP has a ?: in a ?: in parentheses)
                }
                $if = $k;
            } elseif ($t === ':' && $if !== null && $else === null) {
                $else = $k;
            }
        }
        if ($if === null || $else === null || $span($if, $else)['expr'] === 'null' && $else === $if + 1) {
            return $code; // (no ?:, or $a ?: $b)
        }
        $decided = static function (array $tree) use (&$decided): bool {
            return isset($tree['decide']) || isset($tree['terms']) || isset($tree['not']) || isset($tree['may'])
                || (isset($tree['cond']) && ($decided($tree['cond']) || $decided($tree['then']) || $decided($tree['else'])));
        };
        $tree = [
            'cond' => $cond($from, $if),
            'then' => $this->valueTree($toks, $if + 1, $else, $span, $cond),
            'else' => $this->valueTree($toks, $else + 1, $to, $span, $cond),
        ];
        return $decided($tree) ? $tree : $code;
    }

    /**
     * The conditions in a tree that the server decides: where the if has them in the body, and their code on one
     * line, without comments, for the places that need the decision when the server didn't get to the if.
     *
     * @param array<string, mixed> $tree
     * @return array<int, array{from: int, to: int, expr: string, vars: list<string>, keep: bool, as: array{0: int, 1: bool}}> by number: keep is
     *         for a local's value, which stays what it is
     */
    private function decisions(array $tree, array $toks, int $bodyOffset): array
    {
        if (isset($tree['cond'])) {
            return $this->decisions($tree['cond'], $toks, $bodyOffset) + $this->decisions($tree['then'], $toks, $bodyOffset) + $this->decisions($tree['else'], $toks, $bodyOffset);
        }
        $out = [];
        foreach ($tree['terms'] ?? (isset($tree['not']) ? [$tree['not']] : (isset($tree['may']) ? [$tree['may']] : [])) as $term) {
            $out += $this->decisions($term, $toks, $bodyOffset);
        }
        if (isset($tree['decide'])) {
            [$from, $to] = $tree['toks'];
            $vars = [];
            for ($k = $from; $k < $to; $k++) {
                if ($toks[$k]['t'] === T_VARIABLE) {
                    $vars[substr($toks[$k]['v'], 1)] = true;
                }
            }
            $expr = '';
            foreach (array_slice(token_get_all('<?php ' . $tree['expr']), 1) as $tok) {
                $skip = is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
                $expr .= $skip ? ' ' : (is_array($tok) ? $tok[1] : $tok);
            }
            if (isset($tree['as'][2])) {
                $out += $this->decisions($tree['as'][2], $toks, $bodyOffset);
            }
            // (up to its last token: a comment may follow, and run to the end of the line)
            $out[$tree['decide']] = ['from' => $toks[$from]['p'], 'to' => $toks[$to - 1]['p'] + strlen($toks[$to - 1]['v']), 'expr' => trim($expr), 'vars' => array_map(strval(...), array_keys($vars)), 'keep' => isset($tree['keep']), 'as' => [$tree['as'][0], $tree['as'][1]]];
        }
        return $out;
    }

    /**
     * When the markup the component returns depends on state (an if that reads state returns, or a return
     * like `$open ? <A/> : <B/>`), what it returns as a tree of conditions (see branchValue), the returns to
     * wrap on the server, and the locals that are computed after the first return.
     *
     * @return array{tree: array, returns: list<array{0: int, 1: int}>, fallsThrough: bool, exits: list<array{at: int, path: list<array{0: array<string, mixed>, 1: bool}>}>, assigned: array<string, int>, at: int}|null
     *         exits: where it returns before its end, each with the conditions the server decided on the way there;
     *         assigned: where each local gets its last value
     */
    private function returnTree(array $stmts, array $toks, array $returnToks, Closure $refs, Closure $value, Closure $cond, int $bodyOffset, array $byVar, array $locals, Closure $err, bool $always = false): ?array
    {
        if ($returnToks === []) {
            return $always ? ['tree' => ['expr' => 'null', 'offset' => $bodyOffset], 'returns' => [], 'fallsThrough' => true, 'exits' => [], 'assigned' => [], 'at' => 0] : null;
        }
        $hasReturn = static function (int $from, int $to) use ($returnToks): bool {
            foreach ($returnToks as $k => $_) {
                if ($k >= $from && $k < $to) {
                    return true;
                }
            }
            return false;
        };
        $reactive = false;
        $unfollowed = null;
        $fallsThrough = false;
        $size = 0;
        $end = count($toks);
        $exits = [];
        $build = function (array $stmts, array $path) use (&$build, &$reactive, &$unfollowed, &$fallsThrough, &$size, &$exits, $hasReturn, $refs, $value, $cond, $toks, $bodyOffset): array {
            if (++$size > 500) {
                $unfollowed ??= 0; // too many paths to follow
                return ['expr' => 'null', 'offset' => $bodyOffset];
            }
            foreach ($stmts as $idx => $s) {
                if (!$hasReturn($s['from'], $s['to'])) {
                    continue;
                }
                if ($s['k'] === 'return') {
                    $reactive = $reactive || $refs($s['expr'][0], $s['expr'][1]);
                    $exits[] = ['at' => $toks[$s['from']]['p'], 'path' => $path];
                    return $value($s['expr'][0], $s['expr'][1]);
                }
                $rest = array_slice($stmts, $idx + 1);
                if ($s['k'] === 'block') {
                    return $build(array_merge($s['body'], $rest), $path);
                }
                if ($s['k'] === 'if') {
                    $values = [];
                    foreach ($s['branches'] as $b) {
                        if ($b['cond'] === null) {
                            $values[] = $build(array_merge($b['body'], $rest), $path);
                            continue;
                        }
                        $reactive = $reactive || $refs($b['cond'][0], $b['cond'][1]);
                        $c = $cond($b['cond'][0], $b['cond'][1]);
                        $values[] = $build(array_merge($b['body'], $rest), [...$path, [$c, true]]);
                        $path[] = [$c, false];
                    }
                    $fallback = $s['branches'][count($s['branches']) - 1]['cond'] === null ? [] : $build($rest, $path);
                    return $this->chain($s['branches'], $values, $fallback, $cond);
                }
                // A return in a loop, a switch or a try: an error if what the component returns depends on state,
                // which the rest tells
                $unfollowed ??= $s['from'];
            }
            $fallsThrough = true;
            return ['expr' => 'null', 'offset' => $bodyOffset];
        };
        $tree = $build($stmts, []);
        if (!$reactive && !$always) {
            return null;
        }
        if ($unfollowed !== null) {
            throw $err(
                'The markup this component returns depends on state, so the browser re-renders it, but this return is inside a loop, a switch or a try,'
                . ' which the browser can\'t follow. Choose what to return with if/else, ?: or match',
                $toks[$unfollowed]['p'],
            );
        }

        $returns = [];
        $first = PHP_INT_MAX;
        foreach (array_keys($returnToks) as $k) {
            $semi = $this->exprEnd($toks, $k + 1, $end);
            $from = $toks[$k]['p'] + strlen($toks[$k]['v']);
            $returns[] = [$from, $semi < $end ? $toks[$semi]['p'] : $from];
            $first = min($first, $toks[$k]['p']);
        }
        $assigned = [];
        foreach ($byVar as $var => $list) {
            if (isset($locals[$var])) {
                $assigned[$var] = max(array_column($list, 'p'));
            }
        }
        return ['tree' => $tree, 'returns' => $returns, 'fallsThrough' => $fallsThrough, 'exits' => $exits, 'assigned' => $assigned, 'at' => $first];
    }

    /** @return list<array{expr: string, offset: int}> the code at the ends of a tree of conditions */
    public static function leaves(array $tree): array
    {
        if (isset($tree['cond'])) {
            return array_merge(self::leaves($tree['cond']), self::leaves($tree['then']), self::leaves($tree['else']));
        }
        if (isset($tree['terms'])) {
            return array_merge(...array_map(self::leaves(...), $tree['terms']));
        }
        if (isset($tree['not'])) {
            return self::leaves($tree['not']);
        }
        return isset($tree['decide']) ? [] : [$tree]; // what the server decides, the browser doesn't compute
    }

    /**
     * The guarded parts of if/else chains: each branch's tokens with the conditions that decide whether it runs.
     *
     * @return list<array{conds: list<array{0: int, 1: int}>, from: int, to: int}>
     */
    private function guards(array $stmts): array
    {
        $out = [];
        foreach ($stmts as $s) {
            if ($s['k'] === 'block') {
                $out = array_merge($out, $this->guards($s['body']));
            } elseif ($s['k'] === 'if') {
                $conds = [];
                foreach ($s['branches'] as $b) {
                    if ($b['cond'] !== null) {
                        $conds[] = $b['cond'];
                    }
                    $out[] = ['conds' => $conds, 'from' => $b['from'], 'to' => $b['to']];
                    $out = array_merge($out, $this->guards($b['body']));
                }
            }
        }
        return $out;
    }

    /**
     * The statements from token $i to $end: if/elseif/else chains with their branches ('if'), returns,
     * `$x = ...;` ('assign') and blocks, each with its tokens [from, to). Anything else is 'other'.
     *
     * @return list<array<string, mixed>>
     */
    private function parseStatements(array $toks, int $i, int $end): array
    {
        $out = [];
        while ($i < $end) {
            [$stmt, $i] = $this->parseStatement($toks, $i, $end);
            if ($stmt !== null) {
                $out[] = $stmt;
            }
        }
        return $out;
    }

    /** @return array{0: array<string, mixed>|null, 1: int} the statement at $i and the index after it */
    private function parseStatement(array $toks, int $i, int $end): array
    {
        $t = $toks[$i]['t'];
        if ($t === ';') {
            return [null, $i + 1];
        }
        if ($t === '{') {
            $close = min($this->matchIn($toks, $i, '{', '}'), $end);
            return [['k' => 'block', 'from' => $i, 'to' => $close + 1, 'body' => $this->parseStatements($toks, $i + 1, $close)], $close + 1];
        }
        if ($t === T_IF) {
            $branches = [];
            $k = $i;
            while (($toks[$k + 1]['t'] ?? null) === '(') {
                $close = $this->matchIn($toks, $k + 1, '(', ')');
                if (($toks[$close + 1]['t'] ?? null) === ':') {
                    // if (...): ... elseif (...): ... else: ... endif;
                    [$body, $next] = $this->parseUntil($toks, $close + 2, $end);
                    $branches[] = ['cond' => [$k + 2, $close], 'from' => $close + 2, 'to' => $next, 'body' => $body];
                    if (($toks[$next]['t'] ?? null) === T_ELSEIF) {
                        $k = $next;
                        continue;
                    }
                    if (($toks[$next]['t'] ?? null) === T_ELSE) {
                        [$body, $last] = $this->parseUntil($toks, $next + 2, $end);
                        $branches[] = ['cond' => null, 'from' => $next + 2, 'to' => $last, 'body' => $body];
                        $next = $last;
                    }
                    $next = min($this->exprEnd($toks, $next, $end) + 1, $end); // past endif;
                    return [['k' => 'if', 'from' => $i, 'to' => $next, 'branches' => $branches], $next];
                }
                [$body, $next] = $this->parseBranch($toks, $close + 1, $end);
                $branches[] = ['cond' => [$k + 2, $close], 'from' => $close + 1, 'to' => $next, 'body' => $body];
                $after = $toks[$next]['t'] ?? null;
                if ($after === T_ELSEIF) {
                    $k = $next;
                    continue;
                }
                if ($after === T_ELSE && ($toks[$next + 1]['t'] ?? null) === T_IF) {
                    $k = $next + 1;
                    continue;
                }
                if ($after === T_ELSE && ($toks[$next + 1]['t'] ?? null) !== ':') {
                    [$body, $last] = $this->parseBranch($toks, $next + 1, $end);
                    $branches[] = ['cond' => null, 'from' => $next + 1, 'to' => $last, 'body' => $body];
                    $next = $last;
                }
                return [['k' => 'if', 'from' => $i, 'to' => $next, 'branches' => $branches], $next];
            }
            $next = $this->skipStatement($toks, $i, $end);
            return [['k' => 'other', 'from' => $i, 'to' => $next], $next];
        }
        if ($t === T_RETURN) {
            $semi = $this->exprEnd($toks, $i + 1, $end);
            return [['k' => 'return', 'from' => $i, 'to' => $semi + 1, 'expr' => [$i + 1, $semi]], $semi + 1];
        }
        if ($t === T_VARIABLE && ($toks[$i + 1]['t'] ?? null) === '=') {
            $semi = $this->exprEnd($toks, $i + 2, $end);
            if (($toks[$semi]['t'] ?? null) === ';') {
                return [['k' => 'assign', 'var' => substr($toks[$i]['v'], 1), 'from' => $i, 'to' => $semi + 1, 'expr' => [$i + 2, $semi]], $semi + 1];
            }
        }
        $next = $this->skipStatement($toks, $i, $end);
        return [['k' => 'other', 'from' => $i, 'to' => $next], $next];
    }

    /** @return array{0: list<array<string, mixed>>, 1: int} the statements of a branch at $k ({...} or one statement) and the index after it */
    private function parseBranch(array $toks, int $k, int $end): array
    {
        if (($toks[$k]['t'] ?? null) === '{') {
            $close = min($this->matchIn($toks, $k, '{', '}'), $end);
            return [$this->parseStatements($toks, $k + 1, $close), $close + 1];
        }
        if ($k >= $end) {
            return [[], $k];
        }
        [$stmt, $next] = $this->parseStatement($toks, $k, $end);
        return [$stmt !== null ? [$stmt] : [], $next];
    }

    /** @return array{0: list<array<string, mixed>>, 1: int} the statements from $i up to the elseif, else or endif; of the if they are in, and its index */
    private function parseUntil(array $toks, int $i, int $end): array
    {
        $out = [];
        while ($i < $end && !in_array($toks[$i]['t'], [T_ELSEIF, T_ELSE, T_ENDIF], true)) {
            [$stmt, $i] = $this->parseStatement($toks, $i, $end);
            if ($stmt !== null) {
                $out[] = $stmt;
            }
        }
        return [$out, $i];
    }

    /** Index after the statement at $i that isn't an if, a return or an assignment. */
    private function skipStatement(array $toks, int $i, int $end): int
    {
        $t = $toks[$i]['t'];
        $endOf = [T_IF => T_ENDIF, T_FOREACH => T_ENDFOREACH, T_FOR => T_ENDFOR, T_WHILE => T_ENDWHILE, T_SWITCH => T_ENDSWITCH, T_DECLARE => T_ENDDECLARE];
        if (isset($endOf[$t]) && ($toks[$i + 1]['t'] ?? null) === '(') {
            $k = $this->matchIn($toks, $i + 1, '(', ')') + 1;
            if (($toks[$k]['t'] ?? null) === ':') {
                // Alternative syntax: up to the matching end keyword
                $depth = 0;
                for (; $k < $end; $k++) {
                    if ($toks[$k]['t'] === $t) {
                        $depth++;
                    } elseif ($toks[$k]['t'] === $endOf[$t] && $depth-- === 0) {
                        return min($this->exprEnd($toks, $k, $end) + 1, $end);
                    }
                }
                return $end;
            }
            return $this->skipBody($toks, $k, $end);
        }
        if ($t === T_DO) {
            $k = $this->skipBody($toks, $i + 1, $end);
            return min($this->exprEnd($toks, $k, $end) + 1, $end);
        }
        if ($t === T_TRY) {
            $k = $this->skipBody($toks, $i + 1, $end);
            while (in_array($toks[$k]['t'] ?? null, [T_CATCH, T_FINALLY], true)) {
                if ($toks[$k]['t'] === T_CATCH) {
                    $k = $this->matchIn($toks, $k + 1, '(', ')');
                }
                $k = $this->skipBody($toks, $k + 1, $end);
            }
            return $k;
        }
        if (($t === T_FUNCTION && ($toks[$i + 1]['t'] ?? null) === T_STRING) || in_array($t, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
            $k = $i;
            while ($k < $end && $toks[$k]['t'] !== '{') {
                $k++;
            }
            return min($this->matchIn($toks, $k, '{', '}') + 1, $end);
        }
        return min($this->exprEnd($toks, $i, $end) + 1, $end);
    }

    private function skipBody(array $toks, int $k, int $end): int
    {
        if ($k >= $end) {
            return $end;
        }
        if ($toks[$k]['t'] === '{') {
            return min($this->matchIn($toks, $k, '{', '}') + 1, $end);
        }
        return $this->parseStatement($toks, $k, $end)[1];
    }

    /** Index of the ';' that ends the expression starting at $from (brackets nest), or $end. */
    private function exprEnd(array $toks, int $from, int $end): int
    {
        $depth = 0;
        for ($k = $from; $k < $end; $k++) {
            $t = $toks[$k]['t'];
            if ($t === '(' || $t === '[' || $t === '{' || $t === T_CURLY_OPEN || $t === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($t === ')' || $t === ']' || $t === '}') {
                $depth--;
            } elseif ($t === ';' && $depth <= 0) {
                return $k;
            }
        }
        return $end;
    }

    /** Index of the token that ends the statement starting at $from (';' or a closing bracket of an enclosing group). */
    private function statementEnd(array $toks, int $from): int
    {
        $depth = 0;
        $n = count($toks);
        for ($k = $from; $k < $n; $k++) {
            $t = $toks[$k]['t'];
            if ($t === '(' || $t === '[' || $t === '{' || $t === T_CURLY_OPEN || $t === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($t === ')' || $t === ']' || $t === '}') {
                if ($depth === 0) {
                    return $k;
                }
                $depth--;
            } elseif (($t === ';' || $t === ',') && $depth === 0) {
                return $k;
            }
        }
        return $n;
    }

    private function matchIn(array $toks, int $open, string $openChar, string $closeChar): int
    {
        $depth = 0;
        $n = count($toks);
        for ($k = $open; $k < $n; $k++) {
            $t = $toks[$k]['t'];
            if ($t === $openChar || ($openChar === '{' && ($t === T_CURLY_OPEN || $t === T_DOLLAR_OPEN_CURLY_BRACES))) {
                $depth++;
            } elseif ($t === $closeChar) {
                $depth--;
                if ($depth === 0) {
                    return $k;
                }
            }
        }
        return $n - 1;
    }

    /** The token before $idx, skipping whitespace and comments (token 0, the open tag or inline HTML, ends the search). */
    private function prevSignificant(array $tokens, int $idx): mixed
    {
        $i = $idx - 1;
        while ($i > 0 && is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $i--;
        }
        return is_array($tokens[$i]) ? $tokens[$i][0] : $tokens[$i];
    }

    private function nextSignificantIndex(array $tokens, int $start): ?int
    {
        $count = count($tokens);
        for ($i = $start; $i < $count; $i++) {
            $t = $tokens[$i];
            if (is_array($t) && ($t[0] === T_WHITESPACE || $t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT)) {
                continue;
            }
            return $i;
        }
        return null;
    }

    private function findMatching(array $tokens, int $openIdx, string $openChar, string $closeChar): ?int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $openIdx; $i < $count; $i++) {
            $t = $tokens[$i];
            if (!is_array($t)) {
                if ($t === $openChar) {
                    $depth++;
                } elseif ($t === $closeChar) {
                    $depth--;
                    if ($depth === 0) {
                        return $i;
                    }
                }
            } elseif ($openChar === '{' && ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES)) {
                $depth++;
            }
        }
        return null;
    }
}
