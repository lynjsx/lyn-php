<?php

declare(strict_types=1);

namespace Lyn\Compiler;

use Lyn\Compiler\Ast\ComponentDefinition;
use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\Client\ClientEnv;
use Lyn\Compiler\Project\CompileSession;
use Lyn\Compiler\Project\SourceUnit;
use Lyn\Compiler\Project\Symbol;

/**
 * Compiles a .lyn file into PHP (server rendering) and JavaScript (browser updates).
 *
 * A file is compiled against the symbols of its project (CompileSession): component tags and function
 * calls resolve to declarations in any file, following PHP's namespace rules. compile() treats a single
 * source as a project of one file.
 */
final class FileCompiler
{
    /** The path of source compiled without a file (its browser code is named after component.lyn) */
    private const NO_FILE = '<source>';

    public function __construct(
        private readonly ComponentAnalyzer $analyzer = new ComponentAnalyzer(),
        private readonly PhpEmitter $phpEmitter = new PhpEmitter(),
        private readonly JsEmitter $jsEmitter = new JsEmitter(),
    ) {
    }

    /**
     * Compiles a file on its own: it can use only what it declares.
     *
     * @throws CompileError with line and column filled in
     */
    public function compile(string $source, ?string $path = null): CompiledFile
    {
        try {
            $unit = SourceUnit::parse($source, $path ?? self::NO_FILE);
            return $this->compileUnit($unit, CompileSession::standalone($unit));
        } catch (CompileError $e) {
            throw $e->withLocation($source, $path);
        }
    }

    /**
     * Compiles one file of a project.
     *
     * @throws CompileError with a source offset in $unit (call withLocation() to add line and column)
     */
    public function compileUnit(SourceUnit $unit, CompileSession $session): CompiledFile
    {
        $analysis = $this->analyzer->analyzeFile($unit->template, $unit->toSource(...));
        $env = $session->envFor($unit);
        $nodes = $unit->nodes;
        $template = $unit->template;

        $components = $analysis['components'];
        $componentNames = array_map(static fn (ComponentDefinition $c): string => $unit->qualify($c->name), $components);

        // Every statement stays on its line of the .lyn file, for error messages and debuggers: what is added goes on a
        // line that is there or to the end of the file, and markup takes up as many lines as in the source
        $lines = self::markupLines($unit);
        $allJsChunks = [];
        $registrations = '';
        $out = '';
        $cursor = 0;

        foreach ($components as $comp) {
            if ($comp->startOffset > $cursor) {
                $out .= $this->replaceStaticJsx(substr($template, $cursor, $comp->startOffset - $cursor), $nodes, $env, $lines);
            }

            [$compPhp, $registerPhp, $compJs] = $this->compileComponent($comp, $nodes, $env, $lines);
            $out .= $compPhp;
            $registrations .= $registerPhp;
            if ($compJs !== '') {
                $allJsChunks[] = $compJs;
            }

            $cursor = $comp->endOffset;
        }

        if ($cursor < strlen($template)) {
            $out .= $this->replaceStaticJsx(substr($template, $cursor), $nodes, $env, $lines);
        }

        $out = self::startSessionWhereUsed(rtrim($out) . "\n" . ltrim($registrations . "\n", "\n"));

        // Functions of other files this file's PHP calls: PHP can't autoload functions, so load their files
        $dependencies = $this->phpDependencies($out, $unit, $session);
        if ($dependencies !== []) {
            $list = implode(', ', array_map(static fn (string $f): string => var_export($f, true), $dependencies));
            $out .= "\n// Functions declared in other .lyn files that this file calls\n"
                . "\\Lyn\\Runtime\\Loader::requireSymbols([{$list}]);\n";
        }

        $serverCalls = $session->serverCalls();
        $ownServerFunctions = [];
        foreach ($serverCalls as $call) {
            if ($call['path'] === $unit->path) {
                $ownServerFunctions[] = $call['fqn'];
            }
        }
        if ($ownServerFunctions !== []) {
            $out .= "\n// Functions called from event handlers, or from markup on the server: reachable from the browser through the RPC endpoint\n";
            foreach ($ownServerFunctions as $fqn) {
                $out .= '\\Lyn\\Runtime\\ServerRegistry::register(' . var_export($fqn, true) . ', \\' . $fqn . "(...));\n";
            }
        }

        return new CompiledFile(
            phpCode: $out,
            jsCode: implode("\n\n", $allJsChunks),
            componentNames: $componentNames,
            serverFunctions: array_values(array_map(static fn (array $c): string => $c['fqn'], $serverCalls)),
            namespace: $unit->namespace,
            serverCalls: $serverCalls,
            lookups: $session->log->entries(),
            dependencies: $dependencies,
        );
    }

    /**
     * $_SESSION is PHP's session only once the session has started, and nothing else in a request starts it: a
     * function that reads or writes $_SESSION starts it first (Lyn\Auth\Session::start(), which does nothing when
     * it already runs), on the line of its opening brace, so line numbers stay as they are.
     *
     * A function that calls session_start() itself is left to do so: with a session already running, PHP ignores the
     * name and the options it gives. Only the flags of the cookie are set before it (Session::protectCookie()).
     */
    private static function startSessionWhereUsed(string $php): string
    {
        if (!str_contains($php, '$_SESSION') && stripos($php, 'session_start') === false) {
            return $php;
        }
        $tokens = token_get_all($php);
        $count = count($tokens);
        $insertAfter = [];
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }
            // The body: the first { after the parameters (and a closure's use (...)), at the same depth
            $j = $i + 1;
            while ($j < $count && $tokens[$j] !== '(' && $tokens[$j] !== '{' && $tokens[$j] !== ';') {
                $j++;
            }
            $depth = 0;
            for (; $j < $count; $j++) {
                $t = $tokens[$j];
                if ($t === '(') {
                    $depth++;
                } elseif ($t === ')') {
                    $depth--;
                } elseif ($depth === 0 && ($t === '{' || $t === ';')) {
                    break;
                }
            }
            if ($j >= $count || $tokens[$j] !== '{') {
                continue; // an abstract method or an interface's: no body
            }
            $open = $j;
            $depth = 0;
            $uses = $starts = false;
            for (; $j < $count; $j++) {
                $t = $tokens[$j];
                if ($t === '{' || (is_array($t) && ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES))) {
                    $depth++;
                } elseif ($t === '}') {
                    if (--$depth === 0) {
                        break;
                    }
                } elseif (is_array($t) && $t[0] === T_VARIABLE && $t[1] === '$_SESSION') {
                    $uses = true;
                } elseif (!$starts && self::callsSessionStart($tokens, $j)) {
                    $starts = true;
                }
            }
            if ($starts) {
                $insertAfter[$open] = 'protectCookie';
                $i = $j; // the closures in it too: the session they use is the one it starts
            } elseif ($uses) {
                $insertAfter[$open] = 'start';
            }
        }
        if ($insertAfter === []) {
            return $php;
        }
        $out = '';
        foreach ($tokens as $k => $t) {
            $out .= is_array($t) ? $t[1] : $t;
            if (isset($insertAfter[$k])) {
                $out .= " \\Lyn\\Auth\\Session::{$insertAfter[$k]}();";
            }
        }
        return $out;
    }

    /**
     * Whether the token at $i is the name in a call of PHP's session_start(), not a method's or a declaration's.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function callsSessionStart(array $tokens, int $i): bool
    {
        $t = $tokens[$i];
        if (!is_array($t) || !in_array(strtolower($t[1]), ['session_start', '\\session_start'], true)
            || !in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
            return false;
        }
        $near = static function (int $k, int $step) use ($tokens): mixed {
            do {
                $k += $step;
            } while (is_array($tokens[$k] ?? null) && in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true));
            return is_array($tokens[$k] ?? null) ? $tokens[$k][0] : ($tokens[$k] ?? null);
        };
        return $near($i, 1) === '('
            && !in_array($near($i, -1), [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true);
    }

    /**
     * How many line breaks each piece of markup of $unit has in the source, by its number.
     *
     * @return array<int, int>
     */
    private static function markupLines(SourceUnit $unit): array
    {
        $lines = [];
        preg_match_all('/\/\*__PE_JSX_(\d+)__\*\//', $unit->template, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as $i => [$text, $at]) {
            $start = $unit->toSource($at);
            $lines[(int) $found[1][$i][0]] = substr_count($unit->source, "\n", $start, max(0, $unit->toSource($at + strlen($text)) - $start));
        }
        return $lines;
    }

    /** $php with line breaks at its end, so that it has $lines of them. */
    private static function onLines(string $php, int $lines): string
    {
        return $php . str_repeat("\n", max(0, $lines - substr_count($php, "\n")));
    }

    /**
     * @param array<int, JsxElementNode> $nodes
     * @param array<int, int> $lines what markupLines() gives
     * @return array{0: string, 1: string, 2: string} the function, the statement that registers it, and its JavaScript
     */
    private function compileComponent(ComponentDefinition $comp, array $nodes, ClientEnv $env, array $lines): array
    {
        $state = new CompileState($comp, $env);
        $body = $comp->body;
        // Offsets from the analyzer refer to the body as it is: mark the code the browser recomputes first
        $body = $this->markReactiveCode($comp, $state, $body);

        // $var = state(...)  →  $var = $__pe->state('var', ...)
        // $var = context('name', ...)  →  $var = $__pe->context('var', 'name', ...)
        // $var = live($channel, ...)  →  $var = $__pe->live('var', $channel, ...[, $rpcFqn, [$rpcArgs]])
        $callVars = [];
        foreach ($comp->calls as $c) {
            foreach (['data', 'status', 'error', 'loading', 'progress', 'errorData', 'code'] as $slot) {
                if ($c['vars'][$slot] !== null) {
                    $callVars[$c['vars'][$slot]] = true;
                }
            }
        }
        foreach ($comp->states as $varName => $initExpr) {
            if (isset($callVars[$varName])) {
                continue;
            }
            if (isset($comp->lives[$varName])) {
                $body = $this->rewriteLiveDeclaration($body, $varName, $initExpr, $comp, $env);
                continue;
            }
            $isContext = isset($comp->contexts[$varName]);
            $pattern = '/(\$' . preg_quote($varName, '/') . '\s*=\s*)' . ($isContext ? 'context' : '(?:state|useState)') . '\s*\(/i';
            $replacement = '$1$__pe->' . ($isContext ? 'context' : 'state') . '(' . var_export($varName, true) . ', ';
            $body = preg_replace($pattern, $replacement, $body, 1) ?? $body;
        }

        $body = preg_replace_callback('/\/\*__PE_JSX(B?)_(\d+)__\*\//', function (array $m) use ($nodes, $state, $lines): string {
            $id = (int) $m[2];
            return self::onLines(isset($nodes[$id]) ? $this->phpEmitter->emitJsxNode($nodes[$id], $state, $m[1] === 'B') : 'null', $lines[$id] ?? 0);
        }, $body) ?? $body;

        $body = $this->rememberServerValues($body, $state, $env);
        $state->usesPagePath = $state->client?->usesPagePath() ?? false;

        $helpers = $env->helperClosure($state->client?->usedHelpers() ?? []);
        $jsCode = $this->jsEmitter->emitComponentScript($state, $helpers);
        $interactiveLine = $state->hasAnyInteractiveBindings() ? ' $__pe->markInteractive();' : '';
        $liveLine = $comp->lives !== [] ? ' \Lyn\Runtime\ComponentRegistry::liveCursor();' : ''; // (before it reads anything)

        $nameExport = var_export($state->componentFqn(), true);
        $prologue = " if (!\\Lyn\\Runtime\\ComponentRegistry::consumeRenderEntry()) { return \\Lyn\\Runtime\\ComponentRegistry::render({$nameExport}, get_defined_vars()); } \$__pe = \\Lyn\\Runtime\\ComponentRegistry::currentContext();{$interactiveLine}{$liveLine}";

        $returnTypePart = $comp->returnType !== '' ? ' ' . $comp->returnType : '';
        $head = "function {$comp->name}({$comp->signatureParams}){$returnTypePart} ";
        $head = self::onLines($head, substr_count($env->unit->template, "\n", $comp->startOffset, max(0, $comp->bodyStartOffset - $comp->startOffset)));
        $fnPhp = "{$head}{{$prologue}{$body}}";

        // What the browser gets, stored with the compiled PHP: minified, and readable with a source map to the
        // .lyn file for debugging (lyn serve; see ComponentRegistry::debug())
        $plainJs = SourceMap::strip($jsCode);
        $browserJs = JsMinifier::minify($plainJs);
        $registerArgs = self::jsLiteral($browserJs);
        if ($browserJs !== '') {
            $session = $env->session;
            // The compiled code is named after its file (lyn:///ui/Page.lyn.Page.js); the map points at the files on
            // disk, where breakpoints set in an editor are
            $url = static fn (string $path): string => 'lyn:///' . ltrim($path === '' || $path === self::NO_FILE ? 'component.lyn' : $session->display($path), '/');
            $debugJs = SourceMap::debugCode($jsCode, $url($env->unit->path) . '.' . $comp->name . '.js', static function (string $path) use ($env, $session, $url): array {
                $unit = $path === $env->unit->path ? $env->unit : $session->unit($path);
                // Only the declarations the code came from go with the map (see SourceMap::debugCode())
                $ranges = array_map(static fn (array $d): array => [$unit->toSource($d['startOffset']), $unit->toSource($d['endOffset'] - 1) + 1], $unit->declarations);
                return [SourceMap::fileUrl($path) ?? $url($path), $unit->source, $ranges];
            });
            $registerArgs .= ', ' . self::jsLiteral($debugJs);
        }

        $noParams = trim($comp->signatureParams) === '';
        if ($noParams) {
            $registerArgs .= ($browserJs === '' ? ', null' : '') . ', true';
        }
        $registerPhp = "\n\\Lyn\\Runtime\\ComponentRegistry::register({$nameExport}, {$comp->name}(...), {$registerArgs});";

        return [$fnPhp, $registerPhp, $plainJs];
    }

    private function rewriteLiveDeclaration(string $body, string $varName, string $initExpr, ComponentDefinition $comp, ClientEnv $env): string
    {
        $pattern = '/(\$' . preg_quote($varName, '/') . '\s*=\s*)live\s*\(/i';
        if (!preg_match($pattern, $body, $m, PREG_OFFSET_CAPTURE)) {
            return $body;
        }
        $openPos = $m[0][1] + strlen($m[0][0]) - 1;
        $depth = 0;
        $closePos = null;
        $len = strlen($body);
        $inStr = null;
        for ($i = $openPos; $i < $len; $i++) {
            $ch = $body[$i];
            if ($inStr !== null) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $inStr) {
                    $inStr = null;
                }
                continue;
            }
            if ($ch === '\'' || $ch === '"') {
                $inStr = $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    $closePos = $i;
                    break;
                }
            }
        }
        if ($closePos === null) {
            return $body;
        }

        $rpcSuffix = '';
        $trimmedInit = trim($initExpr);
        if (preg_match('/^([\\\\A-Za-z_][\\\\A-Za-z0-9_]*)\s*\((.*)\)$/s', $trimmedInit, $cm)) {
            $sym = $env->resolve($cm[1]);
            if ($sym !== null && $sym->kind === \Lyn\Compiler\Project\Symbol::FUNCTION) {
                $env->markServerCall($sym, $comp->stateOffsets[$varName] ?? $comp->bodyStartOffset);
                $argsCode = trim($cm[2]);
                $rpcSuffix = ', ' . var_export($sym->fqn, true) . ', [' . $argsCode . ']';
            }
        }

        $innerArgs = substr($body, $openPos + 1, $closePos - $openPos - 1);
        $hasTopComma = false;
        $d2 = 0;
        $str2 = null;
        $iLen = strlen($innerArgs);
        for ($j = 0; $j < $iLen; $j++) {
            $c = $innerArgs[$j];
            if ($str2 !== null) {
                if ($c === '\\') {
                    $j++;
                } elseif ($c === $str2) {
                    $str2 = null;
                }
                continue;
            }
            if ($c === '\'' || $c === '"') {
                $str2 = $c;
            } elseif ($c === '(' || $c === '[' || $c === '{') {
                $d2++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $d2--;
            } elseif ($c === ',' && $d2 === 0) {
                $hasTopComma = true;
                break;
            }
        }

        if ($hasTopComma) {
            $replacement = $m[1][0] . '$__pe->live(' . var_export($varName, true) . ', ' . $innerArgs . $rpcSuffix . ')';
        } else {
            $replacement = $m[1][0] . '$__pe->liveAuto(' . var_export($varName, true) . ', fn () => (' . $innerArgs . ')' . $rpcSuffix . ')';
        }
        return substr($body, 0, $m[0][1]) . $replacement . substr($body, $closePos + 1);
    }

    /** An array of strings, numbers and true as a PHP literal on one line: ['rows' => ['each' => [...]]]. */
    /** JavaScript as a PHP literal in the compiled file: a nowdoc when it can be one. */
    private static function jsLiteral(string $js): string
    {
        if ($js === '') {
            return 'null';
        }
        return !str_contains($js, '__LYN_JS__') ? "<<<'__LYN_JS__'\n{$js}\n__LYN_JS__" : var_export($js, true);
    }

    /**
     * Marks the markup of code the browser recomputes (derived values, and what the component returns when that
     * depends on state) so the server renders it as the browser does: /*__PE_JSXB_i__* / placeholders. When what
     * the component returns depends on state, each return becomes one reactive block.
     */
    private function markReactiveCode(ComponentDefinition $comp, CompileState $state, string $body): string
    {
        $client = $state->client;
        if ($client === null || ($comp->markup === [] && $comp->root === null && $comp->pageEffects === [] && $comp->calls === [] && $comp->decisions === [])) {
            return $body;
        }
        /** @var list<array{0: int, 1: int, 2: string|null, 3: string, 4?: bool, 5?: bool}> $edits [from, to, prefix/replacement, suffix, markBlock, replaceWhole] */
        $edits = [];
        foreach ($comp->markup as [$from, $to]) {
            $edits[] = [$from, $to, null, ''];
        }
        // if ($admin)  →  if ($__pe->decide(1, ($admin))): the browser gets the answer (see Captures)
        foreach ($comp->decisions as $id => $d) {
            $edits[] = [$d['from'], $d['to'], '$__pe->' . ($d['keep'] ? 'decideValue' : 'decide') . "({$id}, (", '))', false];
        }
        foreach ($comp->calls as $c) {
            $client->beginCapture();
            $entry = [
                'vars' => array_filter(
                    [
                        'data' => $c['vars']['data'],
                        'status' => $c['vars']['status'],
                        'error' => $c['vars']['error'],
                        'loading' => $c['vars']['loading'],
                        'progress' => $c['vars']['progress'],
                        'errorData' => $c['vars']['errorData'],
                        'code' => $c['vars']['code'],
                    ],
                    static fn (?string $v): bool => $v !== null,
                ),
            ];
            if ($c['isCallback']) {
                $entry['fn'] = $client->callCallback($c['target'], $c['targetOffset']);
                $defaultLazy = $c['paramCount'] > 0 ? 'true' : 'false';
            } else {
                $entry['url'] = $client->callExpr($c['target'], $c['targetOffset']);
                foreach (['method', 'headers', 'body', 'credentials'] as $opt) {
                    if (isset($c['options'][$opt])) {
                        $entry[$opt] = $client->callExpr($c['options'][$opt]['expr'], $c['options'][$opt]['offset']);
                    }
                }
                if (!isset($c['options']['method'])) {
                    $defaultLazy = 'false';
                } elseif (preg_match('/^[\'"]([A-Za-z]+)[\'"]$/', $c['options']['method']['expr'], $mm)) {
                    $defaultLazy = in_array(strtoupper($mm[1]), ['GET', 'HEAD'], true) ? 'false' : 'true';
                } else {
                    $defaultLazy = '(s, p) => !["GET","HEAD"].includes(__pe.php.strval(' . $entry['method'] . ').toUpperCase())';
                }
            }
            if (isset($c['options']['lazy'])) {
                $entry['lazy'] = '(s, p) => (' . $client->callExpr($c['options']['lazy']['expr'], $c['options']['lazy']['offset']) . ')';
            } else {
                $entry['lazy'] = $defaultLazy;
            }
            $callCaptures = $client->endCapture();
            $state->calls[] = $entry;

            $varsPhp = var_export($entry['vars'], true);
            $initPhp = $c['options']['initial']['expr'] ?? 'null';
            $capArg = $callCaptures->argument(safe: true, early: true);
            $edits[] = [$c['callStart'], $c['callEnd'], "\$__pe->call({$varsPhp}, ({$initPhp}){$capArg})", '', false, true];
        }
        $pageCaptures = new Captures($comp->decisions);
        foreach ($comp->pageEffects as $effect) {
            if (strcasecmp($state->env->unit->resolveClass($effect['class']), 'Lyn\\Page') !== 0) {
                continue;
            }
            $client->beginCapture();
            $js = $client->following(static fn (): string => $client->mark(($state->env->templateToSource)($comp->bodyStartOffset + $effect['at'])) . $client->renderRoot($effect['tree']));
            $pageCaptures->merge($client->endCapture());
            if ($js === null) {
                continue;
            }
            $state->page[] = ['kind' => $effect['kind'], 'js' => $js];
        }
        $root = $comp->root;
        $fallThrough = '';
        if ($root !== null) {
            $client->beginCapture();
            $js = $client->following(static fn (): string => $client->mark(($state->env->templateToSource)($comp->bodyStartOffset + $root['at'])) . $client->renderRoot($root['tree']));
            $captures = $client->endCapture();
            $root = $js === null ? null : $root;
        }
        if ($root !== null) {
            $id = $state->nextBlockBindingId++;
            $state->blocks[$id] = $js;
            $captures->merge($pageCaptures);
            self::checkLate($captures, $comp, $state);
            $capturesArg = $captures->argument();
            foreach ($root['returns'] as [$from, $to]) {
                $edits[] = [$from, $to, " \$__pe->reactiveBlock({$id}, (", "){$capturesArg})"];
            }
            if ($root['fallsThrough']) {
                $safe = $captures->argument(safe: true);
                $fallThrough = "\n    return \$__pe->reactiveBlock({$id}, null{$safe});\n";
            }
        } elseif (!$pageCaptures->isEmpty()) {
            $safe = $pageCaptures->argument(safe: true);
            foreach ($comp->returns as [$from, $to]) {
                $edits[] = [$from, $to, ' $__pe->pageCaptures((', "){$safe})", false];
            }
        }
        // From the end, so earlier offsets stay valid
        // (one inside another first: the outer one grows with it)
        usort($edits, static fn (array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
        $grown = [];
        foreach ($edits as $edit) {
            [$from, $to, $prefix, $suffix] = $edit;
            $end = $to;
            foreach ($grown as [$at, $by]) {
                $to += $at < $end ? $by : 0;
            }
            $length = strlen($body);
            if ($edit[5] ?? false) {
                $body = substr_replace($body, (string) $prefix, $from, $to - $from);
                $grown[] = [$from, strlen($body) - $length];
                continue;
            }
            $markBlock = $edit[4] ?? true;
            $code = substr($body, $from, $to - $from);
            if ($markBlock) {
                $code = str_replace('/*__PE_JSX_', '/*__PE_JSXB_', $code);
            }
            if ($prefix !== null) {
                $code = $prefix . (trim($code) === '' ? 'null' : $code) . $suffix;
            }
            $body = substr_replace($body, $code, $from, $to - $from);
            $grown[] = [$from, strlen($body) - $length];
        }
        return $body . $fallThrough;
    }

    /**
     * A return the server may stop at while the browser goes on to another one sends what that one reads, so it has to
     * be there by then: an error for a local that gets its value after the return. Not for a return the server decides
     * (if (!$admin) return ...): what comes after it isn't reached on that page.
     */
    private static function checkLate(Captures $captures, ComponentDefinition $comp, CompileState $state): void
    {
        $root = $comp->root;
        foreach ($captures->paths() as $read) {
            $names = $read['names'];
            foreach ($read['decisions'] as $id) {
                $names = array_merge($names, $comp->decisions[$id]['vars']);
            }
            foreach ($root['exits'] as $exit) {
                // (the state can be another one when the browser reads it than when the server stopped here)
                $stops = true;
                foreach ($exit['path'] as [$cond, $way]) {
                    $stops = Decisions::bounded(Decisions::both($stops, Decisions::may($cond, $way)));
                }
                if (Decisions::both($read['path'], Decisions::visible($stops)) === false) {
                    continue;
                }
                foreach ($names as $name) {
                    if (($root['assigned'][$name] ?? -1) > $exit['at']) {
                        throw new CompileError(
                            "\${$name} is computed after this return, but the markup the component returns depends on state and reads it:"
                            . " when the browser switches to that markup, it has no value for \${$name}. Compute \${$name} before the first return",
                            ($state->env->templateToSource)($comp->bodyStartOffset + $exit['at']),
                        );
                    }
                }
            }
        }
    }

    /**
     * Calls of the server functions markup calls in the browser (see Emitter::serverValue) go through
     * ComponentRegistry::remember, so the page carries their results: name(args) becomes
     * \Lyn\Runtime\ComponentRegistry::remember('fqn', name(...), args). So do the calls of the other functions
     * that can't run in the browser, through rememberIfTakenOver: when the component is rendered inside markup
     * the browser re-renders, the browser renders it again, and calls them on the server.
     */
    private function rememberServerValues(string $body, CompileState $state, ClientEnv $env): string
    {
        $wanted = $state->client?->usedServerValues() ?? [];
        $tokens = token_get_all('<?php ' . $body);
        $names = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];
        $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
        $next = static function (int $k) use ($tokens, $skip): int {
            while (isset($tokens[$k]) && is_array($tokens[$k]) && in_array($tokens[$k][0], $skip, true)) {
                $k++;
            }
            return $k;
        };
        $out = '';
        $prev = null;
        for ($k = 1, $count = count($tokens); $k < $count; $k++) {
            $tok = $tokens[$k];
            $text = is_array($tok) ? $tok[1] : $tok;
            $open = $next($k + 1);
            if (is_array($tok) && in_array($tok[0], $names, true) && ($tokens[$open] ?? null) === '('
                && !in_array($prev, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_FN], true)) {
                $symbol = $env->resolve($text);
                $after = $next($open + 1);
                $firstClass = is_array($tokens[$after] ?? null) && $tokens[$after][0] === T_ELLIPSIS && ($tokens[$next($after + 1)] ?? null) === ')';
                $method = $symbol === null || $firstClass ? null : (isset($wanted[$symbol->key()]) ? 'remember' : (self::serverOnly($symbol, $env) ? 'rememberIfTakenOver' : null));
                if ($method !== null) {
                    // name(  →  remember('fqn', name(...),   (a call without arguments keeps a trailing comma)
                    $out .= "\\Lyn\\Runtime\\ComponentRegistry::{$method}(" . var_export($symbol->fqn, true) . ", {$text}(...), ";
                    $k = $open; // past the original '('
                    $prev = '(';
                    continue;
                }
            }
            $out .= $text;
            if (!(is_array($tok) && in_array($tok[0], $skip, true))) {
                $prev = is_array($tok) ? $tok[0] : $tok;
            }
        }
        return $out;
    }

    /** Whether $symbol is a file function the browser can't run (see ClientEnv::compilesToJs()). */
    private static function serverOnly(Symbol $symbol, ClientEnv $env): bool
    {
        if ($symbol->isComponent()) {
            return false;
        }
        try {
            return !$env->compilesToJs($symbol, 0);
        } catch (CompileError) {
            return true; // (a mistake in it is reported where the browser needs it)
        }
    }

    /**
     * @param array<int, JsxElementNode> $nodes
     */
    private function replaceStaticJsx(string $code, array $nodes, ClientEnv $env, array $lines): string
    {
        $staticState = new CompileState(null, $env);
        return preg_replace_callback('/\/\*__PE_JSX_(\d+)__\*\//', function (array $m) use ($nodes, $staticState, $lines): string {
            $id = (int) $m[1];
            return self::onLines(isset($nodes[$id]) ? $this->phpEmitter->emitJsxNode($nodes[$id], $staticState) : 'null', $lines[$id] ?? 0);
        }, $code) ?? $code;
    }

    /**
     * Finds the calls in compiled PHP to functions (and components called as functions) declared in other files.
     *
     * @return list<string> fully qualified names, sorted
     */
    private function phpDependencies(string $php, SourceUnit $unit, CompileSession $session): array
    {
        $tokens = token_get_all($php);
        $significant = [];
        foreach ($tokens as $tok) {
            if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_OPEN_TAG], true)) {
                continue;
            }
            $significant[] = $tok;
        }

        $resolver = $session->resolverFor($unit);
        $skipAfter = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST, T_USE, T_NAMESPACE, T_ATTRIBUTE];
        $deps = [];
        $count = count($significant);
        for ($i = 0; $i < $count; $i++) {
            $tok = $significant[$i];
            if (!is_array($tok) || !in_array($tok[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            if (($significant[$i + 1] ?? null) !== '(') {
                continue;
            }
            $prev = $significant[$i - 1] ?? null;
            if (is_array($prev) && in_array($prev[0], $skipAfter, true)) {
                continue;
            }
            $symbol = $resolver->resolve($tok[1]);
            if ($symbol !== null && $symbol->isComponent() && $tok[0] === T_STRING && $tok[1] !== $symbol->shortName()
                && function_exists($tok[1]) && (new \ReflectionFunction($tok[1]))->isInternal()) {
                throw new CompileError(
                    "{$tok[1]}() here calls the component {$symbol->shortName()}, not PHP's {$tok[1]}(): PHP function names ignore case, "
                    . "and {$symbol->shortName()} is declared in this namespace. Write \\{$tok[1]}(), or rename the component",
                    self::callOffset($unit->source, $tok[1]),
                );
            }
            if ($symbol !== null && $symbol->path !== $unit->path) {
                $deps[$symbol->fqn] = true;
            }
        }
        $deps = array_keys($deps);
        sort($deps);
        return $deps;
    }

    /** Offset of the first plain call $name(...) in $source (0 if there is none). */
    private static function callOffset(string $source, string $name): int
    {
        $re = '/(?<![\\w\\\\>:$])(?<!function )' . preg_quote($name, '/') . '\\s*\\(/';
        return preg_match($re, $source, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : 0;
    }
}
