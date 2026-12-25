<?php

declare(strict_types=1);

namespace Lyn\Compiler\Client;

use Lyn\Compiler\Ast\ComponentDefinition;
use Lyn\Compiler\Ast\JsxAttributeNode;
use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\Ast\JsxExprNode;
use Lyn\Compiler\Ast\JsxTextNode;
use Lyn\Compiler\Captures;
use Lyn\Compiler\CompileError;
use Lyn\Compiler\Decisions;
use Lyn\Compiler\SourceMap;
use Lyn\Compiler\Project\Symbol;
use stdClass;

/**
 * Turns parsed browser code into JavaScript.
 *
 * Three modes, which decide what code may do:
 *  - render:  markup that re-renders in the browser. Runs in PHP too, so it may only use what exists in both:
 *             state, server-rendered values, supported PHP functions, and file functions (compiled to JS).
 *  - handler: event handlers. May change state, call file functions (they run on the server), and use browser APIs.
 *  - helper:  the body of a file function compiled to JS for markup. Same rules as render, plus statements.
 *
 * Every emitted expression is either atomic (identifier, member chain, call, literal) or wrapped in
 * parentheses, so PHP and JS operator precedence never interact.
 */
final class Emitter
{
    use ServerParts;

    private const SUPERGLOBALS = ['GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV'];

    /**
     * @var list<stdClass> frames: mode, allowAssign, async (and waits: the first call that made it async, as
     * [what, position]), lets (array<string,string>), letScope, and live: for each
     * statement being emitted, the variables that may still be read after it (by later statements, a loop's next
     * pass, or a closure), so a local array nothing reads afterwards is handed over without a copy
     */
    private array $frames = [];

    /** Whether a function written now is given to a PHP function (array_map(), usort()...), which calls it at once */
    private bool $calledAtOnce = false;

    /** @var list<array<int, JsxElementNode>> */
    private array $jsxStack = [];

    /** @var list<Captures> */
    private array $captureStack = [];

    /** @var array<string, true> lowercase file functions compiled to JS that this code calls */
    private array $usedHelpers = [];

    /** @var array<string, array<string, mixed>> */
    private array $derivedAst = [];

    /** @var array<string, true> */
    private array $derivedActive = [];

    /**
     * The keyed lists whose rows are being compiled, innermost last: what a row reads from outside itself (the
     * JavaScript of each value), and whether it can show something else for the same values (a random number,
     * the time, markup, a function from a .lyn file), in which case the browser patches every row each time.
     *
     * The paths it reads from its item ($row['a']['b'], literal keys) let the browser compare just those when the
     * item is a new object (a copy); `whole` is set when the row uses its item any other way.
     *
     * @var list<array{scope: Scope, param: string, deps: array<string, true>, pure: bool, paths: array<string, list<string>>, whole: bool}>
     */
    private array $rowReads = [];

    /** Set while compiling the item of a path rowItemPath() recorded. */
    private bool $inRowPath = false;

    /** The keys every JavaScript object has (Object.prototype's), which a PHP array has only if it says so */
    private const OBJECT_KEYS = ['__proto__', 'constructor', 'prototype', 'toString', 'toLocaleString', 'valueOf',
        'hasOwnProperty', 'isPrototypeOf', 'propertyIsEnumerable', '__defineGetter__', '__defineSetter__',
        '__lookupGetter__', '__lookupSetter__', 'length'];

    private int $tmpCounter = 0;

    /** @var array<string, string> server functions markup calls: lowercase FQN => FQN */
    private array $serverValues = [];

    /** Whether compiled browser expressions called Page::path() (island subscribes to lyn:navigated). */
    private bool $usesPagePath = false;

    /**
     * What the code being compiled reads, innermost last: the server's values that the page needs for some address
     * (`some`) and for every one (`all`), whether it reads the address and state, and whether it is markup.
     *
     * @var list<array{some: array<string, true>, all: array<string, true>, path: bool, state: bool, drawn: bool}>
     */
    private array $asked = [self::NOTHING_ASKED];

    private const NOTHING_ASKED = ['some' => [], 'all' => [], 'path' => false, 'state' => false, 'drawn' => false];

    /** Whether the most recently compiled lambda became async (calls server functions). */
    private bool $lastLambdaAsync = false;

    /**
     * The conditions the server decides that the code being compiled sits behind, and which way they go (see
     * Captures): in `if ($admin) { $label = $secret; }`, $secret is read only where $admin is true.
     *
     * @var bool|array<int, mixed>
     */
    private bool|array $path = true;

    /**
     * Set while compiling the variable at the bottom of $v['a'][$i]->b (or a variable looped over): the keys read
     * from it, null for any key, and whether all of what is under them is read. The next variable read takes it.
     *
     * @var array{steps: list<int|string|null>, whole: bool, tag: int|null}|null
     */
    private ?array $readPath = null;

    /** @var array<int, array{0: string, 1: list<int|string|null>}> what the variable read with a tagged $readPath was part of */
    private array $readTags = [];

    private int $readTagCounter = 0;

    /**
     * Variables that hold a part of a server-side value: the parameter of fn($row) => ... given to array_map(), a
     * foreach variable, a keyed list's row. What is read from them is read from that value, under each key.
     *
     * @var \WeakMap<Scope, array<string, array{0: string, 1: list<int|string|null>}>>
     */
    private \WeakMap $aliases;

    /** @var array{0: string, 1: list<int|string|null>}|null what the first parameter of the next function compiled holds */
    private ?array $pendingAlias = null;

    public function __construct(
        private readonly ClientEnv $env,
        private readonly ?ComponentDefinition $component,
    ) {
        $this->aliases = new \WeakMap();
        $this->parts = new \ArrayObject();
    }

    public function usesPagePath(): bool
    {
        return $this->usesPagePath;
    }

    // ---------------------------------------------------------------------------------------------
    // What only another address shows

    /**
     * Compiles code of the markup with $compile, or gives null when a value of the server's in it is shown at some
     * addresses only (`Page::path() === '/staff' ? $phone : ''`): then the server decides, and the page of another
     * address doesn't have the value. What depends on state is the browser's all the same.
     *
     * @param \Closure(): string $compile
     */
    public function following(\Closure $compile): ?string
    {
        [$uses, $values, $helpers, $captures] = [$this->usesPagePath, $this->serverValues, $this->usedHelpers, $this->captureStack];
        $this->captureStack = array_map(static fn (Captures $c): Captures => clone $c, $captures);
        [$js, $asked] = $this->asking($compile);
        if ($asked['path'] && !$asked['state'] && array_diff_key($asked['some'], $asked['all']) !== []) {
            [$this->usesPagePath, $this->serverValues, $this->usedHelpers, $this->captureStack] = [$uses, $values, $helpers, $captures];
            return null;
        }
        return $js;
    }

    /**
     * @template T
     * @param \Closure(): T $compile
     * @return array{0: T, 1: array{some: array<string, true>, all: array<string, true>, path: bool, state: bool, drawn: bool}}
     */
    private function asking(\Closure $compile): array
    {
        $this->asked[] = self::NOTHING_ASKED;
        try {
            $js = $compile();
        } finally {
            $asked = array_pop($this->asked);
        }
        return [$js, $asked];
    }

    /** @param array{some: array<string, true>, all: array<string, true>, path: bool, state: bool, drawn: bool} $asked */
    private function ask(array $asked): void
    {
        $top = &$this->asked[count($this->asked) - 1];
        $top['some'] += $asked['some'];
        $top['all'] += $asked['all'];
        $top['path'] = $top['path'] || $asked['path'];
        $top['state'] = $top['state'] || $asked['state'];
        $top['drawn'] = $top['drawn'] || $asked['drawn'];
    }

    /**
     * Compiles what is computed from values: strlen($note) and $note !== '' are other values than the note itself, so
     * a page that needs one of them doesn't need the note. What reads the address is told by its parts.
     *
     * @param \Closure(): array{0: string, 1: string} $compile
     * @return array{0: string, 1: string}
     */
    private function made(\Closure $compile): array
    {
        [$js, $asked] = $this->asking($compile);
        if (!$asked['path'] && !$asked['drawn'] && $asked['some'] !== [] && count($asked['some']) === count($asked['all'])) {
            $asked['some'] = $asked['all'] = ['= ' . $js[0] => true];
        }
        $this->ask($asked);
        return $js;
    }

    /**
     * Compiles a condition and what it chooses from. When it reads the address, only what every choice reads is
     * read at every address; what it compares with the address is.
     *
     * @template T
     * @param \Closure(): T $cond
     * @param list<\Closure(): mixed> $choices
     * @return array{0: T, 1: list<mixed>}
     */
    private function choosing(\Closure $cond, array $choices): array
    {
        [$c, $by] = $this->asking($cond);
        $by['all'] = $by['some'];
        $out = [];
        $all = null;
        $of = self::NOTHING_ASKED;
        foreach ($choices as $choice) {
            [$out[], $a] = $this->asking($choice);
            $all = $all === null ? $a['all'] : array_intersect_key($all, $a['all']);
            $of = ['some' => $of['some'] + $a['some'], 'all' => $of['all'] + $a['all'], 'path' => $of['path'] || $a['path'], 'state' => $of['state'] || $a['state'], 'drawn' => $of['drawn'] || $a['drawn']];
        }
        if ($by['path']) {
            $of['all'] = $all ?? [];
        }
        $this->ask($by);
        $this->ask($of);
        return [$c, $out];
    }

    // ---------------------------------------------------------------------------------------------
    // Entry points

    /** Compiles a markup expression that re-renders in the browser. */
    public function renderExpr(JsxExprNode $expr, Scope $scope): string
    {
        $ast = $this->parse($expr)->parseExpressionOnly();
        $this->jsxStack[] = $expr->nestedJsx;
        $this->pushFrame('render', false);
        try {
            return $this->expr($ast, $scope)[0];
        } finally {
            array_pop($this->frames);
            array_pop($this->jsxStack);
        }
    }

    /**
     * Compiles what a component returns when that depends on state: the tree of its if/else returns (see
     * ComponentDefinition::$root), re-rendered as one block.
     *
     * @param array<string, mixed> $tree
     */
    public function renderRoot(array $tree): string
    {
        $ast = $this->treeAst($tree);
        $this->jsxStack[] = $this->env->topNodes;
        $this->pushFrame('render', false);
        try {
            return $this->expr($ast, new Scope())[0];
        } finally {
            array_pop($this->frames);
            array_pop($this->jsxStack);
        }
    }

    /** Compiles an event handler attribute into "(s, p, e) => { ... }" (with row param when inside a keyed list). */
    public function handler(JsxExprNode $expr, Scope $scope, string $attrName, ?string $rowParamJs = null, ?string $rowParamName = null): string
    {
        $ast = $this->parse($expr)->parseExpressionOnly();
        if ($ast['k'] === 'var' && $this->component !== null && isset($this->component->callTriggers[$ast['name']])) {
            $idx = $this->component->callTriggers[$ast['name']];
            return '(s, p, e) => { s.__call(' . $idx . '); }';
        }
        if ($ast['k'] === 'var' && $this->component !== null && $this->component->browser && in_array($ast['name'], $this->component->paramNames, true)) {
            return 'p.' . $ast['name']; // a handler prop, passed on (__pe.c() makes it call its owner's handler)
        }
        if ($ast['k'] === 'var') {
            throw new CompileError(
                "{$attrName}={\${$ast['name']}} passes on a handler received as a prop, which can't be done inside markup that re-renders in the browser",
                $ast['p'],
            );
        }
        if ($ast['k'] !== 'lambda') {
            throw new CompileError(
                "{$attrName} must be an arrow function, for example {$attrName}={() => \$count++}",
                $ast['p'],
            );
        }
        if (count($ast['params']) > 1) {
            throw new CompileError("{$attrName} handlers receive one argument (the event), but this one declares " . count($ast['params']), $ast['p']);
        }

        $this->jsxStack[] = $expr->nestedJsx;
        $frame = $this->pushFrame('handler', true);
        $frame->async = $ast['async'];
        $path = $this->path;
        $this->path = Decisions::visible($path); // (it runs later, and can change the state)
        try {
            $inner = $scope->child();
            $frame->letScope = $inner;
            $eventJs = 'e';
            if ($ast['params'] !== []) {
                $param = $ast['params'][0];
                if ($param['default'] !== null || $param['variadic']) {
                    throw new CompileError('The event parameter cannot have a default value or be variadic', $param['p']);
                }
                $eventJs = $param['php'] ? Scope::phpVar($param['name']) : $param['name'];
                $inner->declare($param['name'], 'js', $eventJs);
            }
            $lines = $ast['stmts'] !== null
                ? $this->statements($ast['stmts'], $inner, 1)
                : $this->exprStatement($ast['expr'], $inner, 1);
            if ($ast['stmts'] === null && $lines !== []) {
                $lines[0] = (string) preg_replace('/^\s*/', '$0' . $this->mark($ast['expr']['p']), $lines[0], 1);
            }
            $extraParam = '';
            if ($rowParamJs !== null && $eventJs !== $rowParamJs) {
                $extraParam = ", {$rowParamJs}";
                if ($rowParamName !== null && isset(self::mutatedVars($ast['stmts'] ?? $ast['expr'])[$rowParamName])) {
                    array_unshift($lines, "  {$rowParamJs} = __pe.php.copy({$rowParamJs});");
                }
            }
            $body = $this->withLets($frame, $lines, 1);
            return ($frame->async ? 'async ' : '') . "(s, p, {$eventJs}{$extraParam}) => {\n" . implode("\n", $body) . "\n}";
        } finally {
            $this->path = $path;
            array_pop($this->frames);
            array_pop($this->jsxStack);
        }
    }

    /**
     * Compiles the callback of `[$data, $status, $error, $loading, $run] = call(($a, $b) => ...)` into
     * `[async] (s, p, ...params) => { ... }`.
     */
    public function callCallback(string $code, int $templateOffset): string
    {
        $map = $this->env->templateToSource;
        $ast = (new Parser($code, static fn (int $pos): int => $map($templateOffset + $pos)))->parseExpressionOnly();
        if ($ast['k'] !== 'lambda') {
            throw new CompileError('Expected a callback function in call()', $ast['p']);
        }
        $this->jsxStack[] = $this->env->topNodes;
        $frame = $this->pushFrame('handler', true);
        try {
            $inner = new Scope();
            $frame->letScope = $inner;
            $paramList = ['s', 'p'];
            foreach ($ast['params'] as $param) {
                $jsName = Scope::phpVar($param['name']);
                $inner->declare($param['name'], 'php', $jsName);
                $paramStr = ($param['variadic'] ? '...' : '') . $jsName;
                if ($param['default'] !== null) {
                    [$defJs] = $this->expr($param['default'], $inner);
                    $paramStr .= ' = ' . $defJs;
                }
                $paramList[] = $paramStr;
            }
            if ($ast['stmts'] !== null) {
                $lines = $this->statements($ast['stmts'], $inner, 1);
            } else {
                [$valJs] = $this->expr($ast['expr'], $inner);
                $lines = ['  ' . $this->mark($ast['expr']['p']) . 'return ' . $valJs . ';'];
            }
            $body = $this->withLets($frame, $lines, 1);
            return ($frame->async ? 'async ' : '') . '(' . implode(', ', $paramList) . ") => {\n" . implode("\n", $body) . "\n}";
        } finally {
            array_pop($this->frames);
            array_pop($this->jsxStack);
        }
    }

    /** Compiles a URL or option expression inside call(...) into a JS expression using s and p. */
    public function callExpr(string $code, int $templateOffset): string
    {
        $map = $this->env->templateToSource;
        $ast = (new Parser($code, static fn (int $pos): int => $map($templateOffset + $pos)))->parseExpressionOnly();
        $this->jsxStack[] = $this->env->topNodes;
        $this->pushFrame('render', false);
        try {
            return $this->expr($ast, new Scope())[0];
        } finally {
            array_pop($this->frames);
            array_pop($this->jsxStack);
        }
    }

    public function beginCapture(): void
    {
        if ($this->captureStack === []) {
            $this->partIds = []; // (a name can be another variable elsewhere)
        }
        $this->captureStack[] = $this->newCaptures();
    }

    /** The server-side values the code compiled since beginCapture() reads: the page is sent those. */
    public function endCapture(): Captures
    {
        return array_pop($this->captureStack);
    }

    /** Notes that browser code reads $steps of the server-side value $name: all of what is there, or just its keys. */
    private function noteRead(string $name, array $steps, bool $whole): void
    {
        $top = count($this->captureStack) - 1;
        if ($top >= 0 && $this->path !== false) {
            $this->captureStack[$top]->read($this->path, $name, $steps, $whole);
        }
    }

    /**
     * The variable at the bottom of $v['a'][$i]->b and the keys read from it on the way (null for a key known only
     * when the code runs); null for anything else, such as a call's result.
     *
     * @param array<string, mixed> $n
     * @return array{0: array<string, mixed>, 1: list<int|string|null>}|null
     */
    private static function readChain(array $n): ?array
    {
        $steps = [];
        while (true) {
            if ($n['k'] === 'idx' && $n['index'] !== null) {
                $index = $n['index'];
                $key = null;
                if ($index['k'] === 'str') {
                    $key = preg_match('/^(0|-?[1-9][0-9]*)$/', $index['v']) === 1 && (string) (int) $index['v'] === $index['v'] ? (int) $index['v'] : $index['v'];
                } elseif ($index['k'] === 'num' && preg_match('/^(0|[1-9][0-9]*)$/', (string) $index['v']) === 1) {
                    $key = (int) $index['v'];
                }
                array_unshift($steps, $key);
                $n = $n['obj'];
            } elseif ($n['k'] === 'prop' && is_string($n['name'] ?? null) && is_array($n['obj'] ?? null)) {
                array_unshift($steps, $n['name']);
                $n = $n['obj'];
            } elseif ($n['k'] === 'var') {
                return [$n, $steps];
            } else {
                return null;
            }
        }
    }

    /**
     * Compiles $n, a value whose $suffix is read (null for every key): what is read of the server-side value it
     * may be part of is noted, and with $tag, what that value is ($readTags[$tag]).
     *
     * @param array<string, mixed> $n
     * @param list<int|string|null> $suffix
     * @return array{0: string, 1: string}
     */
    private function exprReading(array $n, Scope $scope, array $suffix, bool $whole, ?int $tag = null): array
    {
        $chain = self::readChain($n);
        if ($chain === null) {
            return $this->expr($n, $scope);
        }
        $this->readPath = ['steps' => [...$chain[1], ...$suffix], 'whole' => $whole, 'tag' => $tag];
        try {
            return $this->expr($n, $scope);
        } finally {
            $this->readPath = null;
        }
    }

    /**
     * Notes a read of $steps of the server-side value $name (see Reads), and for a tagged read, what was read.
     *
     * @param list<int|string|null> $steps
     * @param array{steps: list<int|string|null>, whole: bool, tag: int|null}|null $path
     */
    private function readServerValue(string $name, array $steps, ?array $path): void
    {
        $what = $name . json_encode($steps);
        $this->ask(['some' => [$what => true], 'all' => [$what => true]] + self::NOTHING_ASKED);
        $this->noteRead($name, $steps, $path['whole'] ?? true);
        if (($path['tag'] ?? null) !== null) {
            $this->readTags[$path['tag']] = [$name, $steps];
        }
    }

    /** @return array{0: string, 1: list<int|string|null>}|null the server-side value $name holds a part of here (see $aliases) */
    private function aliasOf(Scope $scope, string $name): ?array
    {
        $owner = $scope->owner($name);
        return $owner !== null ? ($this->aliases[$owner][$name] ?? null) : null;
    }

    /** Makes $name in $scope hold a part of a server-side value (see $aliases). */
    private function alias(Scope $scope, string $name, array $of): void
    {
        $names = $this->aliases[$scope] ?? [];
        $names[$name] = $of;
        $this->aliases[$scope] = $names;
    }

    /** @return array<string, string> lowercase FQN => FQN of the server functions markup calls (see serverValue()) */
    public function usedServerValues(): array
    {
        return $this->serverValues;
    }

    /** The mark of a position in this code's .lyn file (see SourceMap). */
    public function mark(int $sourceOffset): string
    {
        return SourceMap::mark($sourceOffset, $this->env->unit->path);
    }

    /** @return list<string> lowercase names of file functions compiled to JS that this code calls */
    public function usedHelpers(): array
    {
        return array_keys($this->usedHelpers);
    }

    /**
     * @param array{name: string, params: string, paramsOffset: int, body: string, bodyOffset: int, offset: int} $fn
     * @return array{0: string, 1: list<string>} JS function expression and the file functions it calls
     */
    public function compileHelper(array $fn): array
    {
        $prefix = 'function (';
        $middle = ') {';
        $code = $prefix . $fn['params'] . $middle . $fn['body'] . '}';
        $pLen = strlen($fn['params']);
        $map = $this->env->templateToSource;
        $toSource = static function (int $pos) use ($fn, $pLen, $map): int {
            $prefixLen = 10;
            if ($pos < $prefixLen) {
                return $map($fn['offset']);
            }
            if ($pos < $prefixLen + $pLen) {
                return $map($fn['paramsOffset'] + $pos - $prefixLen);
            }
            if ($pos < $prefixLen + $pLen + 3) {
                return $map($fn['paramsOffset'] + $pLen);
            }
            return $map($fn['bodyOffset'] + $pos - ($prefixLen + $pLen + 3));
        };
        $ast = (new Parser($code, $toSource))->parseExpressionOnly();

        $this->jsxStack[] = $this->env->topNodes;
        $frame = $this->pushFrame('helper', true);
        try {
            $scope = new Scope();
            $frame->letScope = $scope;
            $params = $this->params($ast['params'], $scope);
            $lines = array_merge($this->paramCopies($ast['params'], $ast['stmts'], '  '), $this->statements($ast['stmts'], $scope, 1));
            $body = $this->withLets($frame, $lines, 1);
            $js = 'function (' . $params . ") {\n" . implode("\n", $body) . "\n}";
            return [$js, $this->usedHelpers()];
        } finally {
            array_pop($this->frames);
            array_pop($this->jsxStack);
        }
    }

    /**
     * A component as the browser renders it (see ComponentAnalyzer::browserDefinition()), for __pe.c():
     *
     *     { name: "App\\Ui\\Card", d: () => ({ size: 1 }), init: (p) => { ... }, context: {...}, render: (s, p) => ... }
     *
     * d gives the defaults of its props, init its state from its props (only a component with state has it: one
     * without is rendered in place, as part of its parent's markup), render its markup.
     */
    public function compileComponent(): string
    {
        $c = $this->component;
        $map = $this->env->templateToSource;
        $this->jsxStack[] = $this->env->topNodes;
        $this->pushFrame('render', false);
        try {
            $entries = ['name: ' . self::json($this->env->unit->qualify($c->name))];

            if ($c->paramNames === ['props']) {
                $entries[] = 'all: 1'; // receives every prop as one array
            } else {
                $offset = $c->paramsOffset;
                $ast = (new Parser('function (' . $c->signatureParams . ') {}', static fn (int $pos): int => $map($offset + max(0, $pos - 10))))->parseExpressionOnly();
                $defaults = [];
                foreach ($ast['params'] as $param) {
                    if ($param['default'] !== null) {
                        $defaults[] = self::json($param['name']) . ': ' . $this->expr($param['default'], new Scope())[0];
                    }
                }
                if ($defaults !== []) {
                    $entries[] = 'd: () => ({ ' . implode(', ', $defaults) . ' })';
                }
            }

            if ($c->states !== []) {
                $lines = [];
                foreach ($c->states as $var => $init) {
                    $at = $c->stateOffsets[$var] ?? $c->bodyStartOffset;
                    $ast = (new Parser($init, static fn (int $pos): int => $map($at + $pos)))->parseExpressionOnly();
                    $lines[] = '  s[' . self::json($var) . '] = ' . $this->mark($map($at)) . $this->expr($ast, new Scope())[0] . ';';
                }
                $entries[] = "init: (p) => {\n  const s = {};\n" . implode("\n", $lines) . "\n  return s;\n}";
            }
            if ($c->contexts !== []) {
                $entries[] = 'context: ' . self::json($c->contexts);
            }

            $root = $c->root ?? ['tree' => ['expr' => 'null', 'offset' => $c->bodyStartOffset], 'at' => 0];
            $render = $this->expr($this->treeAst($root['tree']), new Scope())[0];
            $entries[] = 'render: (s, p) => ' . $this->mark($map($c->bodyStartOffset + $root['at'])) . $render;
            return "{\n  " . str_replace("\n", "\n  ", implode(",\n", $entries)) . "\n}";
        } finally {
            array_pop($this->frames);
            array_pop($this->jsxStack);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Frames, scopes, errors

    private function parse(JsxExprNode $expr): Parser
    {
        return new Parser($expr->templateExpr, static fn (int $pos): int => $expr->sourceOffset($pos));
    }

    private function pushFrame(string $mode, bool $allowAssign): stdClass
    {
        $frame = new stdClass();
        $frame->mode = $mode;
        $frame->allowAssign = $allowAssign;
        $frame->async = false;
        $frame->waits = null;
        $frame->lets = [];
        $frame->letScope = null;
        $frame->live = [];
        $this->frames[] = $frame;
        return $frame;
    }

    private function frame(): stdClass
    {
        return $this->frames[count($this->frames) - 1];
    }

    private function mode(): string
    {
        return $this->frame()->mode;
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function withLets(stdClass $frame, array $lines, int $indent): array
    {
        if ($frame->lets === []) {
            return $lines;
        }
        return array_merge([str_repeat('  ', $indent) . 'let ' . implode(', ', array_values($frame->lets)) . ';'], $lines);
    }

    private function componentLabel(): string
    {
        return $this->component !== null ? "<{$this->component->name}>" : 'this function';
    }

    // ---------------------------------------------------------------------------------------------
    // Statements

    /**
     * @param list<array<string, mixed>> $stmts
     * @return list<string>
     */
    private function statements(array $stmts, Scope $scope, int $indent): array
    {
        $stmts = array_values($stmts);
        $frame = $this->frame();
        // Outermost statements of a function: what its closures read counts as read later
        $after = $frame->live === [] ? self::varNames($stmts, true) : $frame->live[count($frame->live) - 1];
        $liveAfter = [];
        for ($i = count($stmts) - 1; $i >= 0; $i--) {
            $liveAfter[$i] = $after;
            $after += self::varNames($stmts[$i]);
        }
        $lines = [];
        $path = $this->path;
        foreach ($stmts as $i => $stmt) {
            // A loop runs its body again, a switch falls through, a catch follows any statement of its try
            $repeats = in_array($stmt['k'], ['foreach', 'for', 'while', 'dowhile', 'switch', 'try'], true);
            $frame->live[] = $repeats ? $liveAfter[$i] + self::varNames($stmt) : $liveAfter[$i];
            try {
                $first = count($lines);
                foreach ($this->statement($stmt, $scope, $indent) as $line) {
                    $lines[] = $line;
                }
                // Where the statement is in the .lyn file, for the source map (see SourceMap)
                if (isset($lines[$first], $stmt['p'])) {
                    $lines[$first] = (string) preg_replace('/^\s*/', '$0' . $this->mark($stmt['p']), $lines[$first], 1);
                }
            } finally {
                array_pop($frame->live);
            }
            if ($stmt['k'] === 'if' && $this->serverKnows()) {
                $this->path = $this->pathAfterIf($stmt, $scope); // if (!$may) return;
            }
        }
        $this->path = $path;
        return $lines;
    }

    /**
     * The variable names a piece of code reads or writes; with $closures, only those inside closures.
     *
     * @return array<string, true>
     */
    private static function varNames(array $node, bool $closures = false, bool $inClosure = false, array &$out = []): array
    {
        $inClosure = $inClosure || ($node['k'] ?? null) === 'lambda';
        if (($node['k'] ?? null) === 'var' && is_string($node['name'] ?? null) && (!$closures || $inClosure)) {
            $out[$node['name']] = true;
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                self::varNames($child, $closures, $inClosure, $out);
            }
        }
        return $out;
    }

    /**
     * Whether $value = <node> can hand the array over as it is: node is a local variable of this function (which
     * owns its array, since assignments copy) that nothing reads after this statement.
     *
     * @param array<string, mixed> $node
     */
    private function lastUse(array $node, Scope $scope): bool
    {
        $frame = $this->frame();
        if ($node['k'] !== 'var' || $frame->live === [] || !isset($frame->lets[$node['name']])) {
            return false;
        }
        return ($scope->lookup($node['name'])['kind'] ?? null) === 'php' && !isset($frame->live[count($frame->live) - 1][$node['name']]);
    }

    /**
     * @param array<string, mixed> $expr
     * @return list<string>
     */
    private function exprStatement(array $expr, Scope $scope, int $indent): array
    {
        return [str_repeat('  ', $indent) . $this->expr($expr, $scope, stmt: true)[0] . ';'];
    }

    /**
     * @param array<string, mixed> $s
     * @return list<string>
     */
    private function statement(array $s, Scope $scope, int $indent): array
    {
        $pad = str_repeat('  ', $indent);
        switch ($s['k']) {
            case 'expr':
                if ($s['x']['k'] === 'ident' && $s['x']['name'] === 'debugger') {
                    return [$pad . SourceMap::debugger()]; // pauses while debugging; left out of the page's code
                }
                return $this->exprStatement($s['x'], $scope, $indent);
            case 'block':
                return array_merge([$pad . '{'], $this->statements($s['body'], $scope->child(), $indent + 1), [$pad . '}']);
            case 'if':
                $lines = [];
                $outer = $this->path;
                try {
                    foreach ([[$s['c'], $s['then']], ...$s['elifs']] as $i => [$c, $body]) {
                        $cond = $this->known($c, $scope);
                        $lines[] = $pad . ($i === 0 ? 'if (' : '} else if (') . $this->ifCond($cond, $scope) . ') {';
                        $lines = array_merge($lines, $this->where($cond, true, fn (): array => $this->statements($body, $scope, $indent + 1)));
                        $this->path = $this->after($cond, false);
                    }
                    if ($s['else'] !== null) {
                        $lines[] = $pad . '} else {';
                        $lines = array_merge($lines, $this->statements($s['else'], $scope, $indent + 1));
                    }
                } finally {
                    $this->path = $outer;
                }
                $lines[] = $pad . '}';
                return $lines;
            case 'foreach':
                // Looping over a server-side value reads its keys; its items are what the loop reads of $val
                $tag = ++$this->readTagCounter;
                [$subject] = $this->exprReading($s['subject'], $scope, [null], false, $tag);
                $inner = $scope->child();
                $val = Scope::phpVar($s['val']);
                $this->checkLoopVar($s['val'], $scope, $s['p']);
                $inner->declare($s['val'], 'php', $val);
                if (isset($this->readTags[$tag])) {
                    $this->alias($inner, $s['val'], $this->readTags[$tag]);
                }
                if ($s['key'] !== null) {
                    $this->checkLoopVar($s['key'], $scope, $s['p']);
                    $key = Scope::phpVar($s['key']);
                    $inner->declare($s['key'], 'php', $key);
                    $head = "for (let [{$key}, {$val}] of __pe.php.entries({$subject})) {";
                } else {
                    $head = "for (let {$val} of __pe.php.values({$subject})) {";
                }
                // The loop variable is a copy in PHP: changing it in place leaves the array alone, and changing the
                // array leaves it alone
                $mutated = self::mutatedVars($s['body']);
                $root = $s['subject'];
                while (in_array($root['k'], ['idx', 'prop'], true) && is_array($root['obj'] ?? null)) {
                    $root = $root['obj'];
                }
                $copied = isset($mutated[$s['val']]) || ($root['k'] === 'var' && isset($mutated[$root['name']]));
                $copy = $copied ? [$pad . "  {$val} = __pe.php.copy({$val});"] : [];
                return array_merge([$pad . $head], $copy, $this->statements($s['body'], $inner, $indent + 1), [$pad . '}']);
            case 'for':
                $init = implode(', ', array_map(fn (array $e): string => $this->expr($e, $scope, stmt: true)[0], $s['init']));
                $conds = array_map(fn (array $e): string => $this->expr($e, $scope)[0], array_slice($s['cond'], 0, -1));
                $last = $s['cond'] === [] ? '' : $this->cond($s['cond'][count($s['cond']) - 1], $scope);
                $cond = implode(', ', array_merge($conds, $last === '' ? [] : [$last]));
                $step = implode(', ', array_map(fn (array $e): string => $this->expr($e, $scope, stmt: true)[0], $s['step']));
                return array_merge(
                    [$pad . "for ({$init}; {$cond}; {$step}) {"],
                    $this->statements($s['body'], $scope, $indent + 1),
                    [$pad . '}'],
                );
            case 'while':
                return array_merge(
                    [$pad . 'while (' . $this->cond($s['c'], $scope) . ') {'],
                    $this->statements($s['body'], $scope, $indent + 1),
                    [$pad . '}'],
                );
            case 'dowhile':
                return array_merge(
                    [$pad . 'do {'],
                    $this->statements($s['body'], $scope, $indent + 1),
                    [$pad . '} while (' . $this->cond($s['c'], $scope) . ');'],
                );
            case 'switch':
                $tmp = '__sw' . ($this->tmpCounter++);
                [$subject] = $this->expr($s['subject'], $scope);
                $lines = [$pad . "{ const {$tmp} = {$subject};", $pad . 'switch (true) {'];
                $outer = $this->path;
                $paths = $this->casePaths($s, $scope);
                foreach ($s['cases'] as $i => $case) {
                    if ($case['test'] === null) {
                        $lines[] = $pad . '  default:';
                    } else {
                        [$test] = $this->expr($case['test'], $scope);
                        $lines[] = $pad . "  case __pe.php.eq({$tmp}, {$test}):";
                    }
                    $this->path = $paths[$i];
                    $lines = array_merge($lines, $this->statements($case['body'], $scope, $indent + 2));
                    $this->path = $outer;
                }
                $lines[] = $pad . '} }';
                return $lines;
            case 'return':
                if ($s['x'] === null) {
                    return [$pad . 'return;'];
                }
                return [$pad . 'return ' . $this->expr($s['x'], $scope)[0] . ';'];
            case 'break':
                return [$pad . 'break;'];
            case 'continue':
                return [$pad . 'continue;'];
            case 'throw':
                return [$pad . 'throw ' . $this->throwValue($s['x'], $scope) . ';'];
            case 'try':
                $lines = array_merge([$pad . 'try {'], $this->statements($s['body'], $scope->child(), $indent + 1));
                if ($s['catch'] !== null) {
                    $inner = $scope->child();
                    if ($s['catchVar'] !== null) {
                        $js = Scope::phpVar($s['catchVar']);
                        $inner->declare($s['catchVar'], 'error', $js);
                        $lines[] = $pad . "} catch ({$js}) {";
                    } else {
                        $lines[] = $pad . '} catch {';
                    }
                    $lines = array_merge($lines, $this->statements($s['catch'], $inner, $indent + 1));
                }
                if ($s['finally'] !== null) {
                    $lines[] = $pad . '} finally {';
                    $lines = array_merge($lines, $this->statements($s['finally'], $scope->child(), $indent + 1));
                }
                $lines[] = $pad . '}';
                return $lines;
        }
        // unset(...), the one kind of statement left
        $lines = [];
        foreach ($s['xs'] as $target) {
            if ($target['k'] === 'idx' && $target['index'] !== null) {
                $obj = $this->target($target['obj'], $scope, 'unset an element of');
                [$key] = $this->expr($target['index'], $scope);
                $lines[] = $pad . "{$obj} = __pe.php.unset({$obj}, {$key});";
            } elseif ($target['k'] === 'prop') {
                $obj = $this->target($target['obj'], $scope, 'unset a property of');
                $lines[] = $pad . "delete {$obj}." . $target['name'] . ';';
            } elseif ($target['k'] === 'var') {
                $js = $this->target($target, $scope, 'unset');
                $lines[] = $pad . "{$js} = null;";
            } else {
                throw new CompileError('unset() needs a variable, array element or property', $target['p']);
            }
        }
        return $lines;
    }

    /**
     * The path to each case of a switch: its own test, or from the case above when that goes on.
     *
     * @param array<string, mixed> $s
     * @return list<bool|array<int, mixed>>
     */
    private function casePaths(array $s, Scope $scope): array
    {
        $is = fn (array $case): array => $this->known(['k' => 'bin', 'op' => '==', 'l' => $s['subject'], 'r' => $case['test'], 'p' => $case['test']['p']], $scope);
        $other = ['op' => '||', 'terms' => [['const' => false]], 'p' => $s['p']];
        foreach ($s['cases'] as $case) {
            if ($case['test'] !== null) {
                $other['terms'][] = $is($case);
            }
        }
        $paths = [];
        $before = false;
        foreach ($s['cases'] as $case) {
            $at = $case['test'] === null ? $this->after($other, false) : $this->after($is($case), true);
            $paths[] = $at = Decisions::either($before, $at);
            $before = self::leaves($case['body']) ? false : $at;
        }
        return $paths;
    }

    private function checkLoopVar(string $name, Scope $scope, int $pos): void
    {
        if ($scope->lookup($name) === null && $this->component !== null && isset($this->component->states[$name])) {
            throw new CompileError("foreach cannot use the state variable \${$name} as its loop variable", $pos);
        }
    }

    /** @param array<string, mixed> $x */
    private function throwValue(array $x, Scope $scope): string
    {
        if ($x['k'] === 'newerror') {
            return $this->newError($x, $scope);
        }
        return $this->expr($x, $scope)[0];
    }

    /**
     * new SomeException($message, $code): an Error, with the code where getCode() reads it (status, which a failed
     * server call sets too).
     *
     * @param array<string, mixed> $n
     */
    private function newError(array $n, Scope $scope): string
    {
        $msg = '""';
        $code = null;
        foreach ($n['args'] as $i => $arg) {
            $param = $arg['name'] ?? ['message', 'code'][$i] ?? null;
            if ($param === 'message') {
                [$js, $type] = $this->expr($arg['x'], $scope);
                $msg = $this->toStr($js, $type);
            } elseif ($param === 'code') {
                [$code] = $this->expr($arg['x'], $scope);
            }
        }
        return $code === null ? "new Error({$msg})" : "Object.assign(new Error({$msg}), { status: {$code} })";
    }

    // ---------------------------------------------------------------------------------------------
    // Expressions

    /** @param array<string, mixed> $n */
    private function cond(array $n, Scope $scope): string
    {
        [$js, $type] = $this->made(fn (): array => $this->expr($n, $scope)); // (a condition shows nothing of what it reads)
        return $this->toBool($js, $type);
    }

    private function toBool(string $js, string $type): string
    {
        return $type === 'bool' ? $js : "__pe.php.bool({$js})";
    }

    private function toStr(string $js, string $type): string
    {
        return $type === 'str' ? $js : "__pe.php.strval({$js})";
    }

    /** @param array<string, mixed> $n */
    private static function isScalarLiteral(array $n): bool
    {
        return in_array($n['k'], ['num', 'str', 'bool', 'null', 'tpl'], true)
            || ($n['k'] === 'unary' && $n['op'] === '-' && $n['x']['k'] === 'num');
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $n
     * @param bool $opt emit member access null-safely (inside isset, empty and the left side of ??)
     * @param bool $stmt the expression is a statement, so assignments need no parentheses
     * @param bool $awaited the parent is an explicit await
     * @return array{0: string, 1: string} JS and its type (num, str, bool, arr, null, any)
     */
    private function expr(array $n, Scope $scope, bool $opt = false, bool $stmt = false, bool $awaited = false): array
    {
        switch ($n['k']) {
            case 'num':
                return [$n['v'], 'num'];
            case 'str':
                return [self::json($n['v']), 'str'];
            case 'bool':
                return [$n['v'] ? 'true' : 'false', 'bool'];
            case 'null':
                return ['null', 'null'];
            case 'tpl':
                $parts = [];
                foreach ($n['parts'] as $part) {
                    [$js, $type] = $this->expr($part, $scope);
                    $parts[] = $this->toStr($js, $type);
                }
                return $parts === [] ? ['""', 'str'] : ['(' . implode(' + ', $parts) . ')', 'str'];
            case 'arr':
                return [$this->arrayLiteral($n, $scope), 'arr'];
            case 'var':
                return $this->readVar($n['name'], $n['p'], $scope);
            case 'ident':
                return [$this->readIdent($n, $scope), 'any'];
            case 'idx':
                if ($n['index'] === null) {
                    throw new CompileError('[] can only be used to append, as in $items[] = $value', $n['p']);
                }
                $path = $this->rowItemPath($n, $scope);
                $this->inRowPath = $this->inRowPath || $path !== null;
                // The outermost [...] of $v['a'][$i] says what is read of $v (the inner ones are part of it)
                $chain = $this->readPath === null ? self::readChain($n) : null;
                if ($chain !== null) {
                    $this->readPath = ['steps' => $chain[1], 'whole' => true, 'tag' => null];
                }
                try {
                    [[$obj], $of] = $this->asking(fn (): array => $this->expr($n['obj'], $scope, $opt));
                } finally {
                    if ($path !== null) {
                        $this->inRowPath = false;
                    }
                    if ($chain !== null) {
                        $this->readPath = null;
                    }
                }
                [[$key], $by] = $this->asking(fn (): array => $this->expr($n['index'], $scope));
                $of['all'] = $by['path'] ? [] : $of['all']; // $tips[Page::path()]
                $this->ask($of);
                $this->ask($by);
                return [$this->readKey($obj, $key, $n['index'], $opt), 'any'];
            case 'prop':
                $chain = $this->readPath === null ? self::readChain($n) : null;
                if ($chain !== null) {
                    $this->readPath = ['steps' => $chain[1], 'whole' => true, 'tag' => null];
                }
                try {
                    [$obj] = $this->expr($n['obj'], $scope, $opt);
                } finally {
                    if ($chain !== null) {
                        $this->readPath = null;
                    }
                }
                return [$obj . ($opt || $n['nullsafe'] ? '?.' : '.') . $n['name'], 'any'];
            case 'call':
                $name = strtolower(ltrim($n['name'], '\\'));
                $call = fn (): array => $this->call($n, $scope);
                [$js, $asked] = $this->asking($name === 'array_merge' ? $call : fn (): array => $this->made($call));
                if ($asked['path'] && ($this->env->resolve($n['name']) !== null || (str_starts_with($name, 'array_') && !in_array($name, ['array_map', 'array_merge'], true)))) {
                    $asked['all'] = []; // array_filter($rows, fn($row) => $row['path'] === Page::path()): the address chooses
                }
                $this->ask($asked);
                return $js;
            case 'scall':
                return $this->made(fn (): array => $this->staticCall($n, $scope));
            case 'mcall':
                $this->rowImpure();
                return $this->made(fn (): array => $this->methodCall($n, $scope, $opt));
            case 'ccall':
                $this->rowImpure();
                if ($n['callee']['k'] === 'var' && $this->component !== null && isset($this->component->callTriggers[$n['callee']['name']])) {
                    if ($this->mode() !== 'handler') {
                        throw new CompileError("\${$n['callee']['name']}() can only be called in event handlers", $n['p']);
                    }
                    $idx = $this->component->callTriggers[$n['callee']['name']];
                    $args = $this->plainArgs($n['args'], $scope, "\${$n['callee']['name']}()");
                    return ['s.__call(' . $idx . ($args !== '' ? ', ' . $args : '') . ')', 'any'];
                }
                [$callee] = $this->expr($n['callee'], $scope);
                if ($n['callee']['k'] === 'lambda') {
                    $callee = '(' . $callee . ')';
                }
                $callJs = $callee . '(' . $this->plainArgs($n['args'], $scope, 'this call') . ')';
                if ($n['callee']['k'] === 'var' && $scope->isAsync($n['callee']['name'])) {
                    $this->frame()->async = true;
                    $this->frame()->waits ??= ['$' . $n['callee']['name'] . '() runs on the server, and', $n['p']];
                    return ["(await {$callJs})", 'any'];
                }
                return [$callJs, 'any'];
            case 'not':
                [$js, $type] = $this->made(fn (): array => $this->expr($n['x'], $scope));
                return ['(!' . $this->toBool($js, $type) . ')', 'bool'];
            case 'unary':
                [$js, $type] = $this->made(fn (): array => $this->expr($n['x'], $scope));
                return ['(' . $n['op'] . $js . ')', 'num'];
            case 'cast':
                [$js] = $this->expr($n['x'], $scope);
                return match ($n['type']) {
                    'int' => ["__pe.php.intval({$js})", 'num'],
                    'float' => ["__pe.php.floatval({$js})", 'num'],
                    'string' => ["__pe.php.strval({$js})", 'str'],
                    'bool' => ["__pe.php.boolval({$js})", 'bool'],
                    'array' => ["__pe.php.toArray({$js})", 'arr'],
                };
            case 'incdec':
                $this->rowImpure();
                $target = $this->target($n['x'], $scope, $n['op'] === '++' ? 'increment' : 'decrement');
                // As PHP counts: null++ is 1, 'a9'++ is 'b0' (JS gives NaN). The target is read again to write it, so
                // one with a call or another increment inside ($a[f()]++) keeps JS's operator, which reads it once
                if (preg_match('/\(|\+\+|--|=/', $target)) {
                    $js = $n['prefix'] ? $n['op'] . $target : $target . $n['op'];
                    return [$stmt ? $js : '(' . $js . ')', 'num'];
                }
                // $items['k']++ as a statement: an assignment, so a key the array doesn't have yet is added as PHP adds it
                if ($stmt && $n['x']['k'] === 'idx' && $n['x']['index'] !== null) {
                    $one = ['k' => 'num', 'v' => '1', 'p' => $n['p']];
                    return $this->assign(['k' => 'assign', 'op' => $n['op'], 'target' => $n['x'], 'value' => $one, 'p' => $n['p']], $scope, true);
                }
                $step = '__pe.php.' . ($n['op'] === '++' ? 'inc' : 'dec') . "({$target})";
                if ($stmt || $n['prefix']) {
                    return [$stmt ? "{$target} = {$step}" : "({$target} = {$step})", 'any'];
                }
                return ["__pe.php.post({$target}, {$target} = {$step})", 'any'];
            case 'bin':
                return in_array($n['op'], ['.', '??', '&&', 'and', '||', 'or'], true)
                    ? $this->binary($n, $scope)
                    : $this->made(fn (): array => $this->binary($n, $scope));
            case 'assign':
                $this->rowImpure();
                return $this->assign($n, $scope, $stmt);
            case 'destructure':
                // [$a, $b] = $value: the value once (so [$a, $b] = [$b, $a] swaps), then each target's assignment
                $this->rowImpure();
                [$value] = $this->expr($n['value'], $scope);
                $lines = array_map(fn (array $a): string => $this->expr($a, $scope, stmt: true)[0] . ';', $n['assigns']);
                return ["(({$n['tmp']}) => { " . implode(' ', $lines) . " return {$n['tmp']}; })({$value})", 'any'];
            case 'pick':
                // An item destructuring reads: null when the array doesn't have it, as in PHP (which warns)
                [$key] = $this->expr($n['key'], $scope);
                return ["(__pe.php.at({$n['tmp']}, {$key}) ?? null)", 'any'];
            case 'skip':
                throw new CompileError('Empty array elements are not supported', $n['p']);
            case 'if':
                return $this->ifExpr($n, $scope);
            case 'tern':
                return $this->ifExpr(['c' => $this->known($n['c'], $scope)] + $n, $scope);
            case 'elvis':
                $known = $this->known($n['x'], $scope);
                [[$x], [[$f]]] = $this->choosing(
                    fn (): array => $this->expr($n['x'], $scope),
                    [fn (): array => $this->where($known, false, fn (): array => $this->expr($n['f'], $scope)), static fn (): null => null],
                );
                return ["__pe.php.elvis({$x}, () => ({$f}))", 'any'];
            case 'isset':
                $checks = [];
                foreach ($n['xs'] as $x) {
                    [$js] = $this->made(fn (): array => $this->expr($x, $scope, opt: true));
                    $checks[] = "{$js} != null";
                }
                return ['(' . implode(' && ', $checks) . ')', 'bool'];
            case 'empty':
                [$js] = $this->made(fn (): array => $this->expr($n['x'], $scope, opt: true));
                return ["(!__pe.php.bool({$js}))", 'bool'];
            case 'lambda':
                return [$this->lambda($n, $scope), 'any'];
            case 'match':
                return $this->match($n, $scope);
            case 'jsx':
                if ($this->mode() === 'handler') {
                    throw new CompileError('JSX cannot be used inside an event handler; render markup from state instead', $n['p']);
                }
                $map = $this->jsxStack[count($this->jsxStack) - 1] ?? [];
                if (!isset($map[$n['id']])) {
                    throw new CompileError('Internal error: unknown JSX placeholder', $n['p']);
                }
                $this->rowImpure(); // markup in a row: its elements and components are patched every time
                [$js, $asked] = $this->asking(fn (): string => $this->jsxElement($map[$n['id']], $scope));
                $this->ask(['state' => false, 'drawn' => true] + $asked); // (state in markup updates that markup, whoever decides on it)
                return [$js, 'any'];
            case 'throwexpr':
                return ['__pe.php.raise(' . $this->throwValue($n['x'], $scope) . ')', 'any'];
        }
        // new SomeException(...), the one kind of expression left
        return [$this->newError($n, $scope), 'any'];
    }

    /** @param array<string, mixed> $n */
    private function arrayLiteral(array $n, Scope $scope): string
    {
        // A spread item is an array with keys too: [...$filtered] renumbers a list with gaps, and a JS spread of
        // a PHP array that isn't a list (an object here) would throw
        $isMap = false;
        foreach ($n['items'] as $item) {
            if ($item['key'] !== null || $item['spread']) {
                $isMap = true;
                break;
            }
        }
        $parts = [];
        if (!$isMap) {
            foreach ($n['items'] as $item) {
                [$js] = $this->expr($item['x'], $scope);
                $parts[] = ($item['spread'] ? '...' : '') . $js;
            }
            return '[' . implode(', ', $parts) . ']';
        }
        // A JS object literal lists integer keys first, in ascending order: it is used when the keys are known and
        // already in that order (as ['id' => 1, 'name' => 'x']). Any other literal (keys out of that order, computed
        // keys, ...$spread) is built in its order by php.lit(), with PHP's key casts and renumbering.
        $pairs = [];
        $static = [];
        $natural = true;
        $nextIndex = 0;
        $lastInt = -1;
        $seenInts = [];
        $seenString = false;
        foreach ($n['items'] as $item) {
            [$value] = $this->expr($item['x'], $scope);
            if ($item['spread']) {
                $pairs[] = '...__pe.php.spread(' . $value . ')';
                $natural = false;
                continue;
            }
            $key = $item['key'];
            $int = null;
            $string = null;
            if ($key === null) {
                $int = $nextIndex;
            } elseif (($key['k'] === 'str' || $key['k'] === 'num') && preg_match('/^(0|[1-9]\d{0,17})$/', (string) $key['v'])) {
                $int = (int) $key['v'];
            } elseif ($key['k'] === 'str') {
                $string = $key['v'];
            }
            if ($int !== null) {
                $nextIndex = max($nextIndex, $int + 1);
                if (!isset($seenInts[$int]) && ($seenString || $int <= $lastInt)) {
                    $natural = false; // (a key given again keeps its first place, in JS too)
                }
                $seenInts[$int] = true;
                $lastInt = max($lastInt, $int);
                $static[] = self::json((string) $int) . ': ' . $value;
                $pairs[] = '[' . ($key === null ? 'null' : $int) . ', ' . $value . ']';
            } elseif ($string !== null) {
                // a string key such as '-5' or '1.5' JS keeps in its place, as PHP does
                $seenString = true;
                if ($string === '__proto__') {
                    $natural = false; // in a JS object literal it would set the prototype
                }
                $static[] = self::json($string) . ': ' . $value;
                $pairs[] = '[' . self::json($string) . ', ' . $value . ']';
            } else {
                [$keyJs] = $this->expr($key, $scope);
                $natural = false;
                $pairs[] = '[' . $keyJs . ', ' . $value . ']';
            }
        }
        if (!$natural) {
            return '__pe.php.lit([' . implode(', ', $pairs) . '])';
        }
        return '{' . implode(', ', $static) . '}';
    }

    /** @return array{0: string, 1: string} */
    private function readVar(string $name, int $pos, Scope $scope): array
    {
        if ($name === 'this') {
            throw new CompileError('$this is not available in the browser', $pos);
        }
        if (in_array($name, self::SUPERGLOBALS, true)) {
            throw new CompileError("\${$name} is not available in the browser; read it on the server and pass the value down", $pos);
        }
        // What is read of it: the keys around it ($v['a']), or all of it
        $path = $this->readPath;
        $this->readPath = null;
        $hit = $scope->lookup($name);
        if ($hit !== null) {
            $alias = $this->aliasOf($scope, $name);
            if ($alias !== null) {
                $this->readServerValue($alias[0], [...$alias[1], ...($path['steps'] ?? [])], $path);
            }
            if ($this->rowReads !== []) {
                $top = count($this->rowReads) - 1;
                $row = $this->rowReads[$top];
                if ($row['scope']->declaredAbove($name)) {
                    $this->rowRead($hit['js']);
                } elseif (!$this->inRowPath && $name === $row['param'] && $scope->owner($name) === $row['scope'] && $this->mode() !== 'handler') {
                    $this->rowReads[$top]['whole'] = true; // the item itself: count($row), implode(',', $row), $row[$key]
                }
            }
            return [$hit['js'], 'any'];
        }
        $c = $this->component;
        if ($c === null) {
            throw new CompileError("Undefined variable \${$name}", $pos);
        }
        if (isset($c->states[$name])) {
            $this->ask(['state' => true] + self::NOTHING_ASKED);
            $this->rowRead('s.' . $name);
            return ['s.' . $name, 'any'];
        }
        if (isset($c->callTriggers[$name])) {
            throw new CompileError(
                "\${$name} is a call() trigger and can only be called in event handlers, as in onClick={() => \${$name}()}",
                $pos,
            );
        }
        if (isset($c->derived[$name])) {
            return $this->inlineDerived($name, $pos);
        }
        if (isset($c->dependents[$name]) && $c->browser) {
            throw new CompileError(
                "\${$name} is changed in a loop, with an operator like .= or ++, or read between two of its assignments, so the browser can't compute it."
                . " Compute it with = in one assignment or in the branches of an if/else at the top of {$this->componentLabel()}, or inline the expression here",
                $pos,
            );
        }
        if (isset($c->dependents[$name])) {
            throw new CompileError(
                "\${$name} depends on state, but it is changed in a loop, with an operator like .= or ++, or read between two of its assignments,"
                . " so it can't be recomputed in the browser. Compute it with = in one assignment or in the branches of an if/else"
                . " at the top of {$this->componentLabel()}, or inline the expression here",
                $pos,
            );
        }
        if (in_array($name, $c->paramNames, true)
            && preg_match('/(?<![\w\\\\])\\\\?(?:\w+\\\\)*Handler\b[^,$]*\$' . preg_quote($name, '/') . '\b/', $c->signatureParams)) {
            throw new CompileError(
                "\${$name} is an event handler passed in as a prop. It can only be attached to an element as it is"
                . " (onClick={\${$name}}), not called or read in code that runs in the browser",
                $pos,
            );
        }
        if ($c->browser) {
            if (!in_array($name, $c->paramNames, true)) {
                throw new CompileError("\${$name} isn't assigned at the top of {$this->componentLabel()}, so the browser has no value for it", $pos);
            }
            $this->rowRead('p.' . $name);
            return ['p.' . $name, 'any'];
        }
        if (isset($c->locals[$name]) || in_array($name, $c->paramNames, true)) {
            $this->readServerValue($name, $path['steps'] ?? [], $path);
            $this->rowRead('p.' . $name);
            return ['p.' . $name, 'any'];
        }
        throw new CompileError("Undefined variable \${$name} in {$this->componentLabel()}", $pos);
    }

    /**
     * For $row['a']['b'] (literal keys) read by the row being compiled, from its own item: records the path and
     * returns it, as the JavaScript of each key. Null for anything else.
     *
     * @param array<string, mixed> $n
     * @return list<string>|null
     */
    private function rowItemPath(array $n, Scope $scope): ?array
    {
        if ($this->rowReads === [] || $this->inRowPath || $this->mode() === 'handler') {
            return null;
        }
        $top = count($this->rowReads) - 1;
        $keys = [];
        for ($x = $n; $x['k'] === 'idx'; $x = $x['obj']) {
            $index = $x['index'];
            if ($index === null || ($index['k'] !== 'str' && $index['k'] !== 'num')) {
                return null;
            }
            array_unshift($keys, $index['k'] === 'str' ? self::json($index['v']) : (string) $index['v']);
        }
        if ($x['k'] !== 'var' || $x['name'] !== $this->rowReads[$top]['param'] || $scope->owner($x['name']) !== $this->rowReads[$top]['scope']) {
            return null;
        }
        $this->rowReads[$top]['paths'][implode(',', $keys)] = $keys;
        return $keys;
    }

    /** Notes that the row being compiled reads $js, a value from outside it (see $rowReads). */
    private function rowRead(string $js): void
    {
        if ($this->rowReads !== [] && $this->mode() !== 'handler') {
            $this->rowReads[count($this->rowReads) - 1]['deps'][$js] = true;
        }
    }

    /** Notes that the rows being compiled can show something else for the same values (see $rowReads). */
    private function rowImpure(): void
    {
        if ($this->mode() === 'handler') {
            return;
        }
        foreach (array_keys($this->rowReads) as $i) {
            $this->rowReads[$i]['pure'] = false;
        }
    }

    /** @return array{0: string, 1: string} */
    private function inlineDerived(string $name, int $pos): array
    {
        if (isset($this->derivedActive[$name])) {
            throw new CompileError("\${$name} is defined in terms of itself", $pos);
        }
        if (!isset($this->derivedAst[$name])) {
            $this->derivedAst[$name] = $this->treeAst($this->component->derived[$name]);
        }
        $this->derivedActive[$name] = true;
        $this->jsxStack[] = $this->env->topNodes;
        $this->pushFrame('render', false);
        try {
            return $this->expr($this->derivedAst[$name], new Scope());
        } finally {
            array_pop($this->frames);
            array_pop($this->jsxStack);
            unset($this->derivedActive[$name]);
        }
    }

    /**
     * The AST of code the analyzer found in the body: ['expr' => code, 'offset' => template offset], or a tree
     * of if/else conditions ['cond' => code, 'then' => tree, 'else' => tree], which becomes nested ?: ('if').
     * The server decides a condition that reads no state ('decide' => its number), so its code isn't compiled.
     *
     * @param array<string, mixed> $tree
     * @return array<string, mixed>
     */
    private function treeAst(array $tree): array
    {
        $map = $this->env->templateToSource;
        $base = $tree['offset'] ?? 0;
        if (isset($tree['cond'])) {
            $cond = $this->treeAst($tree['cond']);
            return ['k' => 'if', 'c' => $cond, 't' => $this->treeAst($tree['then']), 'f' => $this->treeAst($tree['else']), 'p' => $cond['p']];
        }
        if (isset($tree['decide'])) {
            return ['k' => 'decided', 'decide' => $tree['decide'], 'as' => $tree['as'], 'p' => $map($base)];
        }
        if (isset($tree['not'])) {
            $inner = $this->treeAst($tree['not']);
            return ['k' => 'none', 'not' => $inner, 'p' => $inner['p']];
        }
        if (isset($tree['terms'])) {
            return ['k' => 'all', 'op' => $tree['op'], 'terms' => array_map($this->treeAst(...), $tree['terms']), 'p' => $map($base)];
        }
        $ast = (new Parser($tree['expr'], static fn (int $p): int => $map($base + $p)))->parseExpressionOnly();
        if (isset($tree['asks']) && $this->serverKnows()) {
            // The same question in the markup has the same answer
            $x = $ast;
            $same = $tree['asks'][1];
            while ($x['k'] === 'not') {
                $x = $x['x'];
                $same = !$same;
            }
            if ($x['k'] === 'bin' && in_array($x['op'], ['!==', '!='], true)) {
                $x['op'] = $x['op'] === '!==' ? '===' : '==';
                $same = !$same;
            }
            $code = $this->serverCode($x, new Scope(), true)['code'] ?? null;
            if ($code !== null) {
                $this->questions[$code] ??= [$tree['asks'][0], $same];
            }
        }
        return $ast + array_intersect_key($tree, ['may' => true, 'asks' => true]);
    }

    /**
     * An if of the component's body, as ?:. Each side is compiled on the path its condition puts it on (see $path).
     *
     * @param array<string, mixed> $n
     * @return array{0: string, 1: string}
     */
    private function ifExpr(array $n, Scope $scope): array
    {
        $cond = $n['c'];
        $outer = $this->path;
        $then = $this->after($cond, true);
        $else = $this->after($cond, false);
        try {
            if ($then === false || $else === false) {
                // This was asked further out (if ($admin) { ... if ($admin) ... }): only one side can come
                $this->path = $then === false ? $else : $then;
                return $this->expr($then === false ? $n['f'] : $n['t'], $scope);
            }
            [$c, [[$t, $tt], [$f, $ft]]] = $this->choosing(fn (): string => $this->ifCond($cond, $scope), [
                function () use ($n, $scope, $then): array {
                    $this->path = $then;
                    return $this->expr($n['t'], $scope);
                },
                function () use ($n, $scope, $else): array {
                    $this->path = $else;
                    return $this->expr($n['f'], $scope);
                },
            ]);
        } finally {
            $this->path = $outer;
        }
        return ["({$c} ? {$t} : {$f})", $tt === $ft ? $tt : 'any'];
    }

    /**
     * When the browser can get past $cond with $value, from where it is now (see $path and Decisions).
     *
     * @param array<string, mixed> $cond
     * @return bool|array<int, mixed>
     */
    private function after(array $cond, bool $value): bool|array
    {
        $path = Decisions::bounded(Decisions::both($this->path, Decisions::may($cond, $value)));
        if (Decisions::size(Decisions::visible($path)) > 60) {
            throw new CompileError('Too many conditions decide this one for the compiler to tell what the browser needs. Compute it in fewer steps', $cond['p']);
        }
        return $path;
    }

    /** @param array<string, mixed> $cond */
    private function ifCond(array $cond, Scope $scope): string
    {
        if ($cond['k'] === 'decided') {
            $top = count($this->captureStack) - 1;
            if ($top >= 0) {
                $this->captureStack[$top]->decision($this->path, $cond['decide']);
            }
            $js = 'p[' . self::json(Captures::decisionProp($cond['decide'])) . ']';
            $this->rowRead($js);
            return $js;
        }
        if ($cond['k'] === 'none') {
            return '!' . $this->ifCond($cond['not'], $scope);
        }
        if ($cond['k'] !== 'all') {
            return $this->cond($cond, $scope);
        }
        // $admin && $code === $secret: what comes after $admin is read only when it is true
        $outer = $this->path;
        $js = '';
        $from = function (array $terms) use (&$from, &$js, $cond, $scope): void {
            $this->choosing(function () use ($terms, &$js, $cond, $scope): void {
                $js .= ($js === '' ? '' : " {$cond['op']} ") . $this->ifCond($terms[0], $scope);
                if (count($terms) > 1) {
                    $this->path = $this->after($terms[0], $cond['op'] === '&&');
                }
            }, count($terms) === 1 ? [] : [static fn () => $from(array_slice($terms, 1)), static fn (): null => null]);
        };
        try {
            $from($cond['terms']);
        } finally {
            $this->path = $outer;
        }
        return "({$js})";
    }

    /** @param array<string, mixed> $n */
    private function readIdent(array $n, Scope $scope): string
    {
        $name = $n['name'];
        $hit = $scope->lookup($name);
        if ($hit !== null && $hit['kind'] !== 'php') {
            return $hit['js'];
        }
        if (isset(Builtins::CONSTANTS[$name])) {
            return Builtins::CONSTANTS[$name];
        }
        if (in_array($name, Builtins::JS_GLOBALS, true)) {
            if ($this->mode() === 'handler') {
                return $name;
            }
            throw new CompileError("'{$name}' is a browser API and can only be used in event handlers", $n['p']);
        }
        if (preg_match('/^[A-Z][A-Z0-9_]*$/', $name)) {
            throw new CompileError("Constant {$name} is not available in the browser; assign it to a variable in the component and use the variable", $n['p']);
        }
        throw new CompileError("Unknown name '{$name}'" . ($this->mode() === 'handler' ? ' (did you mean $' . $name . '?)' : ''), $n['p']);
    }

    /**
     * Resolves an assignment target and checks it may be written here.
     *
     * @param array<string, mixed> $n
     */
    /**
     * @param bool $base the array an outer [] or -> goes into ($a[$k1] in $a[$k1][$k2] = ...): read, not assigned
     */
    private function target(array $n, Scope $scope, string $verb, bool $base = false): string
    {
        if ($n['k'] === 'idx') {
            $obj = $this->target($n['obj'], $scope, $verb, true);
            if ($n['index'] === null) {
                throw new CompileError("Cannot {$verb} an append ([]) target", $n['p']);
            }
            [$key] = $this->expr($n['index'], $scope);
            return $base ? $this->readKey($obj, $key, $n['index'], false) : "{$obj}[{$key}]";
        }
        if ($n['k'] === 'prop') {
            // A property of a browser value: document.getElementById('x').innerHTML = ..., el.value = ...
            if ($this->mode() === 'handler' && in_array($n['obj']['k'], ['mcall', 'call', 'ident'], true)) {
                $root = $n['obj'];
                while (in_array($root['k'], ['prop', 'idx', 'mcall'], true)) {
                    $root = $root['obj'];
                }
                if ($root['k'] === 'ident' && (in_array($root['name'], Builtins::JS_GLOBALS, true) || ($scope->lookup($root['name'])['kind'] ?? null) === 'js')) {
                    [$obj] = $this->expr($n['obj'], $scope);
                    return $obj . '.' . $n['name'];
                }
            }
            $obj = $this->target($n['obj'], $scope, $verb, true);
            return $obj . '.' . $n['name'];
        }
        if ($n['k'] !== 'var') {
            throw new CompileError("Cannot {$verb} this expression", $n['p']);
        }

        $name = $n['name'];
        $hit = $scope->lookup($name);
        if ($hit !== null) {
            if ($hit['kind'] === 'js' || $hit['kind'] === 'error') {
                return $hit['js'];
            }
            // Changing a row in place ($row['tags'][] = ...) needs what it holds: the page gets all of it
            $alias = $this->aliasOf($scope, $name);
            if ($alias !== null) {
                $this->noteRead($alias[0], $alias[1], true);
            }
            if (!$this->frame()->allowAssign) {
                throw new CompileError('Assignments are not allowed in markup that updates in the browser', $n['p']);
            }
            return $hit['js'];
        }

        $c = $this->component;
        if ($c !== null && isset($c->states[$name])) {
            if ($this->mode() !== 'handler') {
                throw new CompileError("State \${$name} can only change in event handlers, not in markup that updates in the browser", $n['p']);
            }
            return 's.' . $name;
        }
        if ($c !== null && (isset($c->derived[$name]) || isset($c->dependents[$name]))) {
            throw new CompileError("\${$name} is computed from state, so it can't be changed directly; change the state it depends on", $n['p']);
        }
        if ($c !== null && (isset($c->locals[$name]) || in_array($name, $c->paramNames, true))) {
            throw new CompileError(
                "\${$name} was computed on the server when the page rendered and can't change in the browser. Use \${$name} = state(...) for values that change",
                $n['p'],
            );
        }
        if (in_array($name, self::SUPERGLOBALS, true) || $name === 'this') {
            throw new CompileError("\${$name} is not available in the browser", $n['p']);
        }

        // A new local variable of the current function
        $frame = $this->frame();
        if (!$frame->allowAssign) {
            throw new CompileError('Assignments are not allowed in markup that updates in the browser', $n['p']);
        }
        $js = Scope::phpVar($name);
        $frame->lets[$name] = $js;
        ($frame->letScope ?? $scope)->declare($name, 'php', $js);
        return $js;
    }

    /**
     * $obj[$key] read in JavaScript. A key known at compile time that no JS object has (a number, 'name') is read
     * directly; any other goes through php.at(), which reads only the array's own keys: a JS object also answers
     * __proto__, constructor and toString, and writing into what those return changes every object on the page.
     *
     * @param array<string, mixed> $index the key's node
     */
    private function readKey(string $obj, string $key, array $index, bool $opt): string
    {
        // (a float literal is cast to its integer part, as PHP casts the key: through php.at)
        $literal = ($index['k'] === 'num' && preg_match('/^\d+$/', (string) $index['v']))
            || ($index['k'] === 'str' && !in_array($index['v'], self::OBJECT_KEYS, true));
        if ($literal) {
            return $obj . ($opt ? '?.' : '') . '[' . $key . ']';
        }
        return "__pe.php.at({$obj}, {$key}" . ($opt ? ', true' : '') . ')';
    }

    /**
     * @param array<string, mixed> $n
     * @return array{0: string, 1: string}
     */
    private function assign(array $n, Scope $scope, bool $stmt): array
    {
        $op = $n['op'];
        $targetNode = $n['target'];

        // $items[] = $value  →  items = append(items, value), so the change is a plain assignment
        if ($targetNode['k'] === 'idx' && $targetNode['index'] === null) {
            if ($op !== '=') {
                throw new CompileError("'{$op}' cannot be used with [] (append)", $n['p']);
            }
            $base = $this->target($targetNode['obj'], $scope, 'append to');
            [$value, $vType] = $this->expr($n['value'], $scope);
            // A local variable owns its array (assignments copy), so it can grow in place: a loop of appends
            // stays linear. State and props get a new array, which is how they notice the change.
            $local = $targetNode['obj']['k'] === 'var' && ($scope->lookup($targetNode['obj']['name'])['kind'] ?? null) === 'php';
            $fn = $local ? 'push' : 'append';
            $item = $stmt && $this->lastUse($n['value'], $scope) ? $value : $this->copied($value, $vType, $n['value'], $scope);
            $js = "{$base} = __pe.php.{$fn}({$base}, {$item})";
            return [$stmt ? $js : '(' . $js . ')', 'arr'];
        }

        [$value, $vType] = $this->expr($n['value'], $scope);

        // $local['key'] = ... on a function's own array: through php.put, which turns a list given a key a list
        // can't hold (a string, or past its end) into a map, as PHP does. State does this in its proxy.
        if ($stmt && $targetNode['k'] === 'idx' && in_array($op, ['=', '??=', '.=', '+=', '++', '--'], true)) {
            $keys = [];
            $root = $targetNode;
            while ($root['k'] === 'idx' && $root['index'] !== null) {
                array_unshift($keys, $root['index']);
                $root = $root['obj'];
            }
            $simple = array_filter($keys, static fn (array $k): bool => !in_array($k['k'], ['var', 'num', 'str'], true)) === [];
            if ($root['k'] === 'var' && ($op === '=' || $op === '??=' || $simple)) {
                $base = $this->target($root, $scope, 'assign to');
                if (($scope->lookup($root['name'])['kind'] ?? null) === 'php') {
                    $keysJs = '[' . implode(', ', array_map(fn (array $k): string => $this->expr($k, $scope)[0], $keys)) . ']';
                    $target = $this->target($targetNode, $scope, 'assign to');
        if ($op === '=' && $targetNode['k'] === 'var' && $n['value']['k'] === 'lambda' && $this->lastLambdaAsync) {
            $scope->owner($targetNode['name'])?->markAsync($targetNode['name']);
        }
                    $item = match ($op) {
                        '=' => $this->lastUse($n['value'], $scope) ? $value : $this->copied($value, $vType, $n['value'], $scope),
                        '??=' => $this->copied($value, $vType, $n['value'], $scope),
                        '.=' => "(__pe.php.strval({$target}) + " . $this->toStr($value, $vType) . ')',
                        '+=' => "__pe.php.add({$target}, {$value})",
                        '++' => "__pe.php.inc({$target})",
                        '--' => "__pe.php.dec({$target})",
                    };
                    $js = "{$base} = __pe.php.put({$base}, {$keysJs}, {$item}" . ($op === '??=' ? ', true' : '') . ')';
                    return [$js, $op === '=' ? $vType : ($op === '.=' ? 'str' : 'any')];
                }
            }
        }

        $target = $this->target($targetNode, $scope, 'assign to');
        if ($op === '=' && $targetNode['k'] === 'var' && $n['value']['k'] === 'lambda' && $this->lastLambdaAsync) {
            $scope->owner($targetNode['name'])?->markAsync($targetNode['name']);
        }

        $js = match ($op) {
            '=' => "{$target} = " . ($stmt && $this->lastUse($n['value'], $scope) ? $value : $this->copied($value, $vType, $n['value'], $scope)),
            '.=' => "{$target} = (__pe.php.strval({$target}) + " . $this->toStr($value, $vType) . ')',
            '+=' => "{$target} = __pe.php.add({$target}, {$value})",
            '%=' => "{$target} = __pe.php.mod({$target}, {$value})",
            '++' => "{$target} = __pe.php.inc({$target})",
            '--' => "{$target} = __pe.php.dec({$target})",
            '??=' => "{$target} ??= {$value}",
            default => "{$target} {$op} {$value}",
        };
        $type = match ($op) {
            '=' => $vType,
            '.=' => 'str',
            '??=' => 'any',
            default => 'num',
        };
        return [$stmt ? $js : '(' . $js . ')', $type];
    }

    /**
     * @param array<string, mixed> $n
     * @return array{0: string, 1: string}
     */
    private function binary(array $n, Scope $scope): array
    {
        $op = $n['op'];

        if ($op === '.') {
            $parts = [];
            // The sides, not $n: a parenthesized ($a . $b) is not flattened into its parent, so flattening $n
            // itself would hand the same node back here forever
            $prev = null;
            foreach (array_merge($this->flattenConcat($n['l']), $this->flattenConcat($n['r'])) as $part) {
                try {
                    [$js, $type] = $this->expr($part, $scope);
                } catch (CompileError $e) {
                    // $el.value reads as $el . value in PHP: say how to read a property
                    $root = $part;
                    while (in_array($root['k'], ['prop', 'idx', 'mcall'], true)) {
                        $root = $root['obj'];
                    }
                    if (($prev['k'] ?? null) === 'var' && $root['k'] === 'ident' && str_starts_with($e->reason, 'Unknown name')) {
                        throw new CompileError(
                            "In PHP, \${$prev['name']}.{$root['name']} joins strings; to use a property or method of a browser value write \${$prev['name']}->{$root['name']}",
                            $root['p'],
                        );
                    }
                    throw $e;
                }
                $parts[] = $this->toStr($js, $type);
                $prev = $part;
            }
            return ['(' . implode(' + ', $parts) . ')', 'str'];
        }

        if ($op === '??') {
            [$l] = $this->expr($n['l'], $scope, opt: true);
            $there = $this->known(['k' => 'isset', 'xs' => [$n['l']], 'p' => $n['p']], $scope);
            [$r] = $this->where($there, false, fn (): array => $this->expr($n['r'], $scope));
            return ["({$l} ?? {$r})", 'any'];
        }

        if (in_array($op, ['&&', 'and', '||', 'or'], true)) {
            $known = $this->known($n, $scope);
            if (in_array($known['k'], ['decided', 'all'], true)) {
                return [$this->ifCond($known, $scope), 'bool'];
            }
            [[$l, $lt], [[$r, $rt]]] = $this->choosing(
                fn (): array => $this->made(fn (): array => $this->expr($n['l'], $scope)),
                [fn (): array => $this->made(fn (): array => $this->expr($n['r'], $scope)), static fn (): null => null],
            );
        } else {
            [$l, $lt] = $this->expr($n['l'], $scope);
            [$r, $rt] = $this->expr($n['r'], $scope);
        }

        switch ($op) {
            case '&&':
            case 'and':
                return ['(' . $this->toBool($l, $lt) . ' && ' . $this->toBool($r, $rt) . ')', 'bool'];
            case '||':
            case 'or':
                return ['(' . $this->toBool($l, $lt) . ' || ' . $this->toBool($r, $rt) . ')', 'bool'];
            case 'xor':
                return ['(' . $this->toBool($l, $lt) . ' !== ' . $this->toBool($r, $rt) . ')', 'bool'];
            case '+':
                if ($lt === 'num' && $rt === 'num') {
                    return ["({$l} + {$r})", 'num'];
                }
                return ["__pe.php.add({$l}, {$r})", $lt === 'arr' || $rt === 'arr' ? 'arr' : 'num'];
            case '%':
                return ["__pe.php.mod({$l}, {$r})", 'num'];
            case '-':
            case '*':
            case '/':
            case '**':
            case '&':
            case '|':
            case '^':
            case '<<':
            case '>>':
                return ["({$l} {$op} {$r})", 'num'];
            case '==':
                return ["__pe.php.eq({$l}, {$r})", 'bool'];
            case '!=':
                return ["(!__pe.php.eq({$l}, {$r}))", 'bool'];
            case '===':
            case '!==':
                if (self::isScalarLiteral($n['l']) || self::isScalarLiteral($n['r'])) {
                    return ["({$l} {$op} {$r})", 'bool'];
                }
                $same = "__pe.php.same({$l}, {$r})";
                return [$op === '===' ? $same : "(!{$same})", 'bool'];
            case '<':
            case '>':
            case '<=':
            case '>=':
                // JS's own < only when both sides are numbers: PHP compares null, bools, arrays and non-numeric
                // strings with a number its own way (null < -1, 'a' > 1)
                if (($lt === 'num' || $n['l']['k'] === 'num') && ($rt === 'num' || $n['r']['k'] === 'num')) {
                    return ["({$l} {$op} {$r})", 'bool'];
                }
                return ["(__pe.php.cmp({$l}, {$r}) {$op} 0)", 'bool'];
        }
        // <=>, the one operator left (the parser refuses instanceof)
        return ["__pe.php.cmp({$l}, {$r})", 'num'];
    }

    /**
     * @param array<string, mixed> $n
     * @return list<array<string, mixed>>
     */
    private function flattenConcat(array $n): array
    {
        if ($n['k'] === 'bin' && $n['op'] === '.' && empty($n['paren'])) {
            return array_merge($this->flattenConcat($n['l']), $this->flattenConcat($n['r']));
        }
        return [$n];
    }

    /**
     * @param array<string, mixed> $n
     * @return array{0: string, 1: string}
     */
    private function match(array $n, Scope $scope): array
    {
        $tmp = '__m' . ($this->tmpCounter++);
        // (each test of every arm first: which arm it is may read the address too)
        [[$subject, $tests], $values] = $this->choosing(
            fn (): array => [$this->made(fn (): array => $this->expr($n['subject'], $scope))[0], array_map(fn (array $arm): array => array_map(function (array $cond) use ($scope, $tmp): string {
                [$c] = $this->expr($cond, $scope);
                return self::isScalarLiteral($cond) ? "{$tmp} === {$c}" : "__pe.php.same({$tmp}, {$c})";
            }, $arm['conds'] ?? []), $n['arms'])],
            $this->armValues($n, $scope),
        );
        $default = null;
        $chain = '';
        $closers = 0;
        foreach ($n['arms'] as $i => $arm) {
            if ($arm['conds'] === null) {
                $default = $values[$i];
                continue;
            }
            $chain .= '(' . implode(' || ', $tests[$i]) . ") ? {$values[$i]} : ";
            $closers++;
        }
        $chain .= $default ?? "__pe.php.unhandledMatch({$tmp})";
        return ["(({$tmp}) => ({$chain}))({$subject})", 'any'];
    }

    /**
     * What compiles the value of each arm of a match, on the path that leads there.
     *
     * @param array<string, mixed> $n
     * @return list<\Closure(): string>
     */
    private function armValues(array $n, Scope $scope): array
    {
        $value = fn (array $arm): string => $this->expr($arm['x'], $scope)[0];
        if (!$this->serverKnows()) {
            return array_map(static fn (array $arm): \Closure => static fn (): string => $value($arm), $n['arms']);
        }
        $paths = [];
        $outer = $this->path;
        // Arms of plain values exclude each other: only the default has to know the others
        $plain = array_filter($n['arms'], static fn (array $arm): bool => array_filter($arm['conds'] ?? [], static fn (array $c): bool => !self::isScalarLiteral($c)) !== []) === [] && $n['subject']['k'] !== 'bool';
        $none = null;
        if ($plain) {
            $all = array_merge(...array_map(static fn (array $arm): array => $arm['conds'] ?? [], $n['arms']));
            $items = array_map(static fn (array $c): array => ['key' => null, 'x' => $c, 'spread' => false], $all);
            $args = [$n['subject'], ['k' => 'arr', 'items' => $items, 'p' => $n['p']], ['k' => 'bool', 'v' => true, 'p' => $n['p']]];
            $none = $this->known(['k' => 'call', 'name' => '\\in_array', 'args' => array_map(static fn (array $x): array => ['name' => null, 'x' => $x, 'spread' => false], $args), 'p' => $n['p']], $scope);
        }
        try {
            foreach ($this->arms($n, $scope) as [$cond, $arm]) {
                $cond = $cond === null ? null : $cond + ['p' => $n['p']];
                $paths[] = [$arm, match (true) {
                    $cond !== null => $this->after($cond, true),
                    $none !== null => $this->after($none, false),
                    default => $this->path,
                }];
                if (!$plain && $cond !== null) {
                    $this->path = $this->after($cond, false);
                }
            }
        } finally {
            $this->path = $outer;
        }
        $out = [];
        foreach ($n['arms'] as $arm) {
            foreach ($paths as [$of, $path]) {
                if ($of === $arm) {
                    $out[] = function () use ($value, $arm, $path): string {
                        $outer = $this->path;
                        $this->path = $path;
                        try {
                            return $value($arm);
                        } finally {
                            $this->path = $outer;
                        }
                    };
                    break;
                }
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $n */
    private function lambda(array $n, Scope $scope): string
    {
        $parent = $this->frame();
        if ($n['style'] === 'js' && $parent->mode !== 'handler') {
            throw new CompileError('Use fn($x) => ... for arrow functions here; (x) => ... is only allowed in event handlers', $n['p']);
        }
        $frame = $this->pushFrame($parent->mode, true);
        $frame->async = $n['async'];
        $calledAtOnce = $this->calledAtOnce;
        $this->calledAtOnce = false;
        $path = $this->path;
        if (!$calledAtOnce) {
            $this->path = Decisions::visible($path); // (the state may be another one when it runs)
        }
        $alias = $this->pendingAlias;
        $this->pendingAlias = null;
        $rows = $this->pendingRows;
        $this->pendingRows = null;
        try {
            $inner = $scope->child();
            $frame->letScope = $inner;
            $this->checkUses($n, $scope);
            $params = $this->params($n['params'], $inner);
            if ($alias !== null) {
                $this->alias($inner, $n['params'][0]['name'], $alias);
            }
            $body = $n['expr'] ?? $n['stmts'];
            [$captured, $resets] = $n['style'] === 'php' ? $this->captures($n, $body, $scope, $inner, $frame) : [[], []];
            $copies = array_merge($resets, $this->paramCopies($n['params'], $body, ''));
            if ($n['expr'] !== null) {
                [$expr] = $this->inRow($rows, $inner, fn (): array => $this->expr($n['expr'], $inner));
                if ($frame->lets !== [] || $copies !== []) {
                    $lets = $frame->lets !== [] ? 'let ' . implode(', ', array_values($frame->lets)) . '; ' : '';
                    $js = "({$params}) => { {$lets}" . implode(' ', $copies) . ($copies !== [] ? ' ' : '') . "return {$expr}; }";
                } else {
                    $js = "({$params}) => ({$expr})";
                }
            } else {
                $lines = array_merge(array_map(static fn (string $c): string => '  ' . $c, $copies), $this->inRow($rows, $inner, fn (): array => $this->statements($n['stmts'], $inner, 1)));
                $js = "({$params}) => {\n" . implode("\n", $this->withLets($frame, $lines, 1)) . "\n}";
            }
            if ($frame->async && !$n['async'] && $calledAtOnce) {
                // It would return a promise: array_map(), usort() and the like don't wait for it (setTimeout()
                // doesn't need to)
                [$what, $at] = $frame->waits;
                throw new CompileError("{$what} a handler waits for it, but a function given to a PHP function (array_map(), usort()...) is called at once and can't wait: call it before, outside that function, and use its result", $at);
            }
            $this->lastLambdaAsync = $frame->async;
            $js = ($frame->async ? 'async ' : '') . $js;
            if ($captured === []) {
                return $js;
            }
            return '((' . implode(', ', array_keys($captured)) . ') => ' . $js . ')(' . implode(', ', $captured) . ')';
        } finally {
            array_pop($this->frames);
            $this->calledAtOnce = $calledAtOnce;
            $this->path = $path;
        }
    }

    /**
     * Checks the names in function () use (...): what the function reads of them is sent where it reads it.
     *
     * @param array<string, mixed> $n
     */
    private function checkUses(array $n, Scope $scope): void
    {
        $this->captureStack[] = $this->newCaptures();
        try {
            foreach ($n['uses'] ?? [] as $use) {
                $this->asking(fn (): array => $this->readVar($use['name'], $use['p'], $scope));
            }
        } finally {
            array_pop($this->captureStack);
        }
    }

    /**
     * The variables around a PHP closure that it sees: those fn() => ... reads, those function () use (...) names
     * (by value, unless &). PHP gives the closure their values as they are when it is made, and what the closure
     * does to them stays inside it. So they come in as arguments of a function around the closure (copied, as
     * arrays are values), and one the closure changes starts each call from that argument again. A variable that
     * function () assigns without naming it in use (...) is its own, even if one outside has its name.
     *
     * @param array<string, mixed> $n
     * @param array<mixed> $body
     * @return array{0: array<string, string>, 1: list<string>} JS parameter => the value it is made with, and the
     *   statements that start the closure's body
     */
    private function captures(array $n, array $body, Scope $outer, Scope $inner, stdClass $frame): array
    {
        $own = array_column($n['params'], 'name');
        $byRef = [];
        if ($n['uses'] === null) {
            $names = array_keys(self::varNames($body));
        } else {
            $names = [];
            foreach ($n['uses'] as $use) {
                if ($use['byRef']) {
                    $byRef[] = $use['name'];
                } else {
                    $names[] = $use['name'];
                }
            }
        }
        $written = self::writtenVars($body);
        $mutated = self::mutatedVars($body);
        $captured = [];
        $resets = [];
        foreach ($names as $name) {
            if (in_array($name, $own, true) || ($outer->lookup($name)['kind'] ?? null) !== 'php') {
                continue;
            }
            $js = Scope::phpVar($name);
            if (!isset($written[$name])) {
                $captured[$js] = "__pe.php.copy({$js})";
                continue;
            }
            $alias = $this->aliasOf($outer, $name);
            if ($alias !== null) {
                $this->noteRead($alias[0], $alias[1], true); // its copy is a new variable, read in ways not followed
            }
            $captured[$js . '$'] = "__pe.php.copy({$js})";
            $inner->declare($name, 'php', $js);
            $resets[] = "let {$js} = " . (isset($mutated[$name]) ? "__pe.php.copy({$js}\$)" : "{$js}\$") . ';';
        }
        if ($n['uses'] !== null) {
            foreach (array_keys($written) as $name) {
                if (!in_array($name, [...$own, ...$names, ...$byRef], true) && ($outer->lookup($name)['kind'] ?? null) === 'php') {
                    $js = Scope::phpVar($name);
                    $frame->lets[$name] = $js;
                    $inner->declare($name, 'php', $js);
                }
            }
        }
        return [$captured, $resets];
    }

    /**
     * The variables a piece of code assigns, changes or unsets: $a = ..., $a++, $a['x'] = ..., unset($a), sort($a).
     *
     * @param array<mixed> $node
     * @return array<string, true>
     */
    private static function writtenVars(array $node, array &$out = []): array
    {
        $targets = match ($node['k'] ?? null) {
            'assign' => [$node['target']],
            'incdec' => [$node['x']],
            'unset' => $node['xs'],
            default => [],
        };
        foreach ($targets as $t) {
            while (in_array($t['k'], ['idx', 'prop'], true)) {
                $t = $t['obj'];
            }
            if ($t['k'] === 'var') {
                $out[$t['name']] = true;
            }
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                self::writtenVars($child, $out);
            }
        }
        return $out + self::mutatedVars($node);
    }

    /**
     * Statements that copy the parameters the body changes in place: PHP passes arrays by value.
     *
     * @param list<array{name: string, php: bool, default: array<string, mixed>|null, variadic: bool, p: int}> $params
     * @return list<string>
     */
    private function paramCopies(array $params, array $body, string $pad): array
    {
        $mutated = self::mutatedVars($body);
        $out = [];
        foreach ($params as $param) {
            if ($param['php'] && !$param['variadic'] && isset($mutated[$param['name']])) {
                $js = Scope::phpVar($param['name']);
                $out[] = "{$pad}{$js} = __pe.php.copy({$js});";
            }
        }
        return $out;
    }

    /**
     * The value of an assignment, copied when it may be an array another variable also holds ($b = $a, then
     * $b['x'] = 1 must leave $a alone). Scalars and new array literals need no copy.
     *
     * @param array<string, mixed> $node
     */
    private function copied(string $js, string $type, array $node, Scope $scope): string
    {
        if (in_array($type, ['num', 'str', 'bool'], true) || in_array($node['k'], ['arr', 'num', 'str', 'bool', 'null', 'tpl', 'lambda'], true)) {
            return $js;
        }
        // Values from JavaScript (the event: e.target.value) are never PHP arrays
        $root = $node;
        while (in_array($root['k'], ['prop', 'idx', 'mcall'], true) && is_array($root['obj'] ?? null)) {
            $root = $root['obj'];
        }
        if ($root['k'] === 'ident' || ($root['k'] === 'var' && ($scope->lookup($root['name'])['kind'] ?? null) === 'js')) {
            return $js;
        }
        // What a server function returns is new JSON
        if (preg_match('/^\(*(?:await )?window\.__lyn\.callServer\(/', $js)) {
            return $js;
        }
        // A prop declared int, float, string or bool
        $c = $this->component;
        if ($node['k'] === 'var' && $scope->lookup($node['name']) === null && $c !== null && in_array($node['name'], $c->paramNames, true)
            && preg_match('/(?:^|[(,])\s*\??(int|float|string|bool)\s+\$' . preg_quote($node['name'], '/') . '\b/i', $c->signatureParams)) {
            return $js;
        }
        return "__pe.php.copy({$js})";
    }

    /**
     * The variables whose arrays a piece of code changes in place: $a['x'] = ..., $a['x'][] = ..., $a['n']++,
     * unset($a['x']), sort($a) and the other builtins that change their first argument.
     *
     * @return array<string, true>
     */
    private static function mutatedVars(array $node, array &$out = []): array
    {
        $root = static function (array $t, bool $direct) use (&$out): void {
            if (!$direct && !in_array($t['k'] ?? '', ['idx', 'prop'], true)) {
                return;
            }
            while (in_array($t['k'] ?? '', ['idx', 'prop'], true) && is_array($t['obj'] ?? null)) {
                $t = $t['obj'];
            }
            if (($t['k'] ?? '') === 'var') {
                $out[$t['name']] = true;
            }
        };
        switch ($node['k'] ?? null) {
            case 'assign':
                $t = $node['target'];
                // $a[] = ... grows a function's own array in place (php.push), so it changes $a itself
                $t['k'] === 'idx' && $t['index'] === null ? $root($t['obj'], true) : $root($t, false);
                break;
            case 'incdec':
                $root($node['x'], false);
                break;
            case 'unset':
                foreach ($node['xs'] as $x) {
                    $root($x, false);
                }
                break;
            case 'call':
                $spec = is_string($node['name'] ?? null) ? Builtins::get(strtolower(ltrim($node['name'], '\\'))) : null;
                if ($spec !== null && $spec[4] && isset($node['args'][0]['x'])) {
                    $root($node['args'][0]['x'], true);
                }
                break;
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                self::mutatedVars($child, $out);
            }
        }
        return $out;
    }

    /** @param list<array{name: string, php: bool, default: array<string, mixed>|null, variadic: bool, p: int}> $params */
    private function params(array $params, Scope $scope): string
    {
        $out = [];
        foreach ($params as $param) {
            $js = $param['php'] ? Scope::phpVar($param['name']) : $param['name'];
            $scope->declare($param['name'], $param['php'] ? 'php' : 'js', $js);
            $piece = ($param['variadic'] ? '...' : '') . $js;
            if ($param['default'] !== null) {
                [$default] = $this->expr($param['default'], $scope);
                $piece .= ' = ' . $default;
            }
            $out[] = $piece;
        }
        return implode(', ', $out);
    }

    // ---------------------------------------------------------------------------------------------
    // Calls

    /**
     * @param list<array{name: string|null, x: array<string, mixed>, spread: bool}> $args
     */
    /**
     * navigate($url, reload: true, replace: true, shallow: true, title: '...'): the URL, then the options as a JS object.
     *
     * @param array<string, mixed> $n
     */
    private function navigateArgs(array $n, Scope $scope): string
    {
        $url = null;
        $options = [];
        foreach ($n['args'] as $arg) {
            if ($arg['spread']) {
                throw new CompileError('navigate() takes a URL, then reload:, replace:, shallow: or title:', $arg['x']['p']);
            }
            if ($arg['name'] === null) {
                if ($url !== null || $options !== []) {
                    throw new CompileError('navigate() takes one URL; name the options: navigate($url, reload: true)', $arg['x']['p']);
                }
                [$url] = $this->expr($arg['x'], $scope);
                continue;
            }
            if (!in_array($arg['name'], ['reload', 'replace', 'shallow', 'title'], true)) {
                throw new CompileError("navigate() has no option '{$arg['name']}'; it takes reload:, replace:, shallow: or title:", $arg['x']['p']);
            }
            [$js] = $this->expr($arg['x'], $scope);
            $options[] = $arg['name'] . ': ' . $js;
        }
        if ($url === null) {
            throw new CompileError('navigate() needs the URL to go to', $n['p']);
        }
        return $options === [] ? $url : $url . ', {' . implode(', ', $options) . '}';
    }

    /**
     * Compiles static method calls supported in the browser: Lyn\Page::path(), ::title(), ::head(), ::redirect().
     *
     * @param array<string, mixed> $n
     * @return array{0: string, 1: string}
     */
    private function staticCall(array $n, Scope $scope): array
    {
        $resolved = $this->env->unit->resolveClass($n['class']);
        if (strcasecmp($resolved, 'Lyn\\Page') !== 0) {
            throw new CompileError('Static access (' . ltrim($n['class'], '\\') . '::...) is not available in the browser', $n['p']);
        }
        $method = strtolower($n['method']);
        $args = $n['args'];
        if ($method === 'path') {
            if ($args !== []) {
                throw new CompileError('Page::path() takes no arguments', $n['p']);
            }
            $this->rowImpure();
            $this->usesPagePath = true;
            $this->ask(['path' => true] + self::NOTHING_ASKED);
            return ['location.pathname', 'str'];
        }
        if ($method === 'title') {
            if ($this->mode() !== 'handler') {
                throw new CompileError('Page::title() changes the document title, so call it in the component body or an event handler', $n['p']);
            }
            if (count($args) !== 1 || $args[0]['spread'] || $args[0]['name'] !== null) {
                throw new CompileError('Page::title() takes one argument (the title)', $n['p']);
            }
            [$val] = $this->expr($args[0]['x'], $scope);
            return ['(document.title = __pe.php.strval(' . $val . '))', 'str'];
        }
        if ($method === 'head') {
            if ($this->mode() !== 'handler') {
                throw new CompileError('Page::head() changes the document <head>, so call it in the component body or an event handler', $n['p']);
            }
            if (count($args) !== 1 || $args[0]['spread'] || $args[0]['name'] !== null) {
                throw new CompileError('Page::head() takes one argument (the HTML tag)', $n['p']);
            }
            [$val] = $this->expr($args[0]['x'], $scope);
            return ['window.__lyn.head(' . $val . ')', 'any'];
        }
        if ($method === 'redirect') {
            if ($this->mode() !== 'handler') {
                throw new CompileError('Page::redirect() changes the page, so call it in the component body or an event handler', $n['p']);
            }
            if (count($args) < 1 || count($args) > 3 || $args[0]['spread'] || $args[0]['name'] !== null) {
                throw new CompileError('Page::redirect() takes a URL (and an optional status code and external:)', $n['p']);
            }
            [$url] = $this->expr($args[0]['x'], $scope);
            // As on the server: only this site, unless external: true (the third argument) says otherwise
            $external = null;
            foreach (array_slice($args, 1) as $i => $arg) {
                if ($arg['spread'] || ($arg['name'] !== null && !in_array($arg['name'], ['status', 'external'], true))) {
                    throw new CompileError('Page::redirect() takes a URL (and an optional status code and external:)', $n['p']);
                }
                if ($arg['name'] === 'external' || ($arg['name'] === null && $i === 1)) {
                    [$external] = $this->expr($arg['x'], $scope);
                }
            }
            $sameOrigin = $external === null ? 'true' : '!(' . $external . ')';
            return ['window.__lyn.navigate(' . $url . ', {replace: true, sameOrigin: ' . $sameOrigin . '})', 'any'];
        }
        throw new CompileError("Page::{$n['method']}() runs on the server and is not available in the browser", $n['p']);
    }

    private function plainArgs(array $args, Scope $scope, string $what): string
    {
        $out = [];
        foreach ($args as $arg) {
            if ($arg['name'] !== null) {
                throw new CompileError("Named arguments are not supported for {$what} in browser code", $arg['x']['p']);
            }
            [$js] = $this->expr($arg['x'], $scope);
            $out[] = ($arg['spread'] ? '...' : '') . $js;
        }
        return implode(', ', $out);
    }

    /**
     * @param array<string, mixed> $n
     * @return array{0: string, 1: string}
     */
    private function call(array $n, Scope $scope): array
    {
        $written = $n['name'];
        $name = ltrim($written, '\\');
        $lower = strtolower($name);

        // Functions declared in .lyn files: in handlers they run on the server, in markup they are compiled to JS
        $symbol = $this->env->resolve($written);
        if ($symbol !== null) {
            if ($symbol->isComponent()) {
                throw new CompileError("{$symbol->shortName()} is a component; render it with <{$symbol->shortName()} /> in markup instead of calling it", $n['p']);
            }
            if ($this->mode() === 'handler') {
                return $this->serverCall($n, $symbol, $scope);
            }
            // In markup, a function that can't run in the browser runs on the server (a helper being compiled
            // to JS can't wait for it: then that helper runs on the server too)
            if ($this->mode() === 'render' && !$this->env->compilesToJs($symbol, $n['p'])) {
                return $this->serverValue($n, $symbol, $scope);
            }
            $this->env->requireHelper($symbol, $n['p']);
            $this->usedHelpers[$symbol->key()] = true;
            $this->rowImpure(); // (it may read the time or a random number)
            return [ClientEnv::fnRef($symbol->fqn) . '(' . $this->plainArgs($n['args'], $scope, "{$symbol->shortName()}()") . ')', 'any'];
        }

        $qualified = str_contains($name, '\\');
        if (!$qualified && in_array($name, Builtins::JS_FUNCTIONS, true)) {
            if ($this->mode() !== 'handler') {
                throw new CompileError("{$name}() is a browser API and can only be used in event handlers", $n['p']);
            }
            $calledAtOnce = $this->calledAtOnce;
            $this->calledAtOnce = false;
            try {
                return [$name . '(' . $this->plainArgs($n['args'], $scope, "{$name}()") . ')', 'any'];
            } finally {
                $this->calledAtOnce = $calledAtOnce;
            }
        }

        // navigate('/path'): go to another page (in place when the app navigates in the browser)
        if (!$qualified && $lower === 'navigate') {
            if ($this->mode() !== 'handler') {
                throw new CompileError('navigate() changes the page, so it can only be used in event handlers', $n['p']);
            }
            return ['window.__lyn.navigate(' . $this->navigateArgs($n, $scope) . ')', 'any'];
        }

        $builtin = $qualified ? null : Builtins::get($lower);
        if ($builtin !== null) {
            if ($builtin[4] || in_array($lower, Builtins::IMPURE, true)) {
                $this->rowImpure();
            }
            if ($lower === 'array_map' && $this->mode() === 'render') {
                $listJs = $this->tryKeyedList($n, $scope);
                if ($listJs !== null) {
                    return [$listJs, 'arr'];
                }
            }
            $calledAtOnce = $this->calledAtOnce;
            $this->calledAtOnce = true;
            try {
                return $this->builtinCall($n, $lower, $builtin, $scope);
            } finally {
                $this->calledAtOnce = $calledAtOnce;
            }
        }

        if ($lower === 'state' || $lower === 'usestate' || $lower === 'context') {
            $fn = $lower === 'context' ? 'context' : 'state';
            throw new CompileError("{$fn}() can only be used as \$name = {$fn}(...) at the top level of a component", $n['p']);
        }
        if ($lower === 'call') {
            throw new CompileError('call() can only be used as [$data, $status, $error, $loading, $run] = call(...) at the top level of a component', $n['p']);
        }

        $hint = match ($this->mode()) {
            'handler' => 'Event handlers can call functions declared in .lyn files (they run on the server), the PHP functions Lyn supports in the browser, and browser APIs.',
            'helper' => 'Call the function as fn($x) => name($x) instead of passing its name, and the browser calls it on the server.',
            default => 'Markup that updates in the browser can call functions declared in .lyn files and the PHP functions Lyn supports in the browser.',
        };
        if (!$qualified && function_exists($lower)) {
            if ($this->mode() === 'render') {
                $hint = 'Call it from a function of a .lyn file: markup calls that function on the server.';
            }
            throw new CompileError("PHP's {$name}() is not available in the browser. {$hint}", $n['p']);
        }
        $projectHint = $this->env->unknownHint($written, Symbol::FUNCTION);
        if ($projectHint !== '') {
            throw new CompileError("Function {$written}() is not defined.{$projectHint}", $n['p']);
        }
        throw new CompileError("Function {$written}() is not defined. {$hint}", $n['p']);
    }

    /**
     * @param array<string, mixed> $n
     * @param array{0: int, 1: int, 2: string, 3: list<int>, 4: bool} $spec
     * @return array{0: string, 1: string}
     */
    private function builtinCall(array $n, string $lower, array $spec, Scope $scope): array
    {
        [$min, $max, $returns, $callables, $mutates] = $spec;
        $args = $n['args'];
        $hasSpread = false;
        foreach ($args as $arg) {
            if ($arg['name'] !== null) {
                throw new CompileError("Named arguments are not supported for {$n['name']}() in browser code", $arg['x']['p']);
            }
            $hasSpread = $hasSpread || $arg['spread'];
        }
        $count = count($args);
        if (!$hasSpread && ($count < $min || ($max >= 0 && $count > $max))) {
            $expected = $max === $min ? (string) $min : ($max < 0 ? "at least {$min}" : "{$min} to {$max}");
            throw new CompileError("{$n['name']}() takes {$expected} argument" . (in_array($expected, ['1', 'at least 1'], true) ? '' : 's') . ", {$count} given", $n['p']);
        }

        // What is read of a server-side value: count($rows) reads only its keys, and array_map(fn($row) => ...,
        // $rows) its keys and what the function reads of $row (see Reads)
        $early = [];
        $suffix = null;
        if (!$hasSpread && ($lower === 'count' || $lower === 'sizeof') && $count === 1) {
            $suffix = [null];
        }
        if (!$hasSpread && $lower === 'array_map' && $count === 2 && $args[0]['x']['k'] === 'lambda') {
            $first = $args[0]['x']['params'][0] ?? null;
            if ($first !== null && $first['php'] && !$first['variadic']) {
                $tag = ++$this->readTagCounter;
                $early[1] = $this->exprReading($args[1]['x'], $scope, [null], false, $tag)[0];
                $this->pendingAlias = $this->readTags[$tag] ?? null;
            }
        }
        $rows = null;
        $callback = $args[['array_map' => 0, 'array_filter' => 1][$lower] ?? -1]['x'] ?? null;
        if (!$hasSpread && ($callback['k'] ?? null) === 'lambda') {
            $rows = $this->rowsOf($callback, $lower === 'array_map' ? array_column(array_slice($args, 1), 'x') : [$args[0]['x']], $scope);
        }
        $out = [];
        foreach ($args as $i => $arg) {
            $this->pendingRows = $arg['x'] === $callback ? $rows : null;
            if (isset($early[$i])) {
                $out[] = $early[$i];
                continue;
            }
            if ($suffix !== null) {
                $out[] = $this->exprReading($arg['x'], $scope, $suffix, false)[0];
                continue;
            }
            if ($i === 0 && $this->pendingAlias !== null) {
                try {
                    $out[] = $this->expr($arg['x'], $scope)[0];
                } finally {
                    $this->pendingAlias = null;
                }
                continue;
            }
            if ($i === 0 && $mutates) {
                $out[] = $this->target($arg['x'], $scope, "pass by reference to {$n['name']}()");
                continue;
            }
            if (in_array($i, $callables, true) && $arg['x']['k'] === 'str') {
                $out[] = $this->callableString($arg['x']);
                continue;
            }
            [$js] = $this->expr($arg['x'], $scope);
            $out[] = ($arg['spread'] ? '...' : '') . $js;
        }

        return ['__pe.php.' . Builtins::jsName($lower) . '(' . implode(', ', $out) . ')', $returns];
    }

    /** A callable given as a string, as in array_map('trim', $items). */
    private function callableString(array $node): string
    {
        $name = $node['v'];
        $lower = strtolower($name);
        if (Builtins::get($lower) !== null) {
            return '((...a) => __pe.php.' . Builtins::jsName($lower) . '(...a))';
        }
        // String callables are always fully qualified in PHP
        $symbol = $this->env->resolve('\\' . ltrim($name, '\\'));
        if ($symbol !== null && !$symbol->isComponent() && $this->mode() !== 'handler') {
            $this->env->requireHelper($symbol, $node['p']);
            $this->usedHelpers[$symbol->key()] = true;
            return '((...a) => ' . ClientEnv::fnRef($symbol->fqn) . '(...a))';
        }
        throw new CompileError("'{$name}' cannot be used as a callback in browser code; pass fn(\$x) => ... instead", $node['p']);
    }

    /**
     * @param array<string, mixed> $n
     * @return array{0: string, 1: string}
     */
    private function serverCall(array $n, Symbol $fn, Scope $scope): array
    {
        $this->env->markServerCall($fn, $n['p']);
        $this->frame()->async = true;
        $this->frame()->waits ??= [$fn->shortName() . '() runs on the server, and', $n['p']];
        $call = 'window.__lyn.callServer(' . self::json($fn->fqn) . ', ' . $this->serverArgs($n, $fn, $scope) . ')';
        return ["(await {$call})", 'any'];
    }

    /**
     * A server function called from markup that updates in the browser: its value comes from the server, for
     * the first render with the page, then each time its arguments change (the markup updates when it arrives).
     *
     * @param array<string, mixed> $n
     * @return array{0: string, 1: string}
     */
    private function serverValue(array $n, Symbol $fn, Scope $scope): array
    {
        $this->env->markServerCall($fn, $n['p']);
        $this->serverValues[$fn->key()] = $fn->fqn;
        $this->rowImpure(); // (its value arrives later, for the same arguments)
        // Until a new value arrives, a call that isn't repeated (in a list or a function) shows its last one
        $site = $scope->parent === null && $this->rowReads === [] ? self::json($fn->fqn . '#' . $this->tmpCounter++) : 'null';
        return ['window.__lyn.serverValue(' . self::json($fn->fqn) . ', ' . $this->serverArgs($n, $fn, $scope) . ", {$site})", 'any'];
    }

    /**
     * The arguments of a server function call as JSON-ready JS: a list, or an object of named arguments.
     *
     * @param array<string, mixed> $n
     */
    private function serverArgs(array $n, Symbol $fn, Scope $scope): string
    {
        $canonical = $fn->fqn;
        $positional = [];
        $named = [];
        foreach ($n['args'] as $arg) {
            [$js] = $this->expr($arg['x'], $scope);
            if ($arg['name'] !== null) {
                $named[] = self::json($arg['name']) . ': ' . $js;
            } elseif ($named !== []) {
                throw new CompileError('Positional arguments cannot follow named arguments', $arg['x']['p']);
            } else {
                $positional[] = ($arg['spread'] ? '...' : '') . $js;
            }
        }
        if ($named !== [] && $positional !== []) {
            throw new CompileError("Mixing positional and named arguments is not supported when calling {$canonical}() from the browser", $n['p']);
        }
        return $named !== [] ? '{' . implode(', ', $named) . '}' : '[' . implode(', ', $positional) . ']';
    }

    /**
     * @param array<string, mixed> $n
     * @return array{0: string, 1: string}
     */
    private function methodCall(array $n, Scope $scope, bool $opt): array
    {
        $root = $n['obj'];
        while (in_array($root['k'], ['prop', 'idx', 'mcall'], true)) {
            $root = $root['obj'];
        }
        $kind = null;
        if ($root['k'] === 'var' || $root['k'] === 'ident') {
            $hit = $scope->lookup($root['name']);
            $kind = $hit['kind'] ?? null;
            if ($kind === null && $root['k'] === 'ident' && in_array($root['name'], Builtins::JS_GLOBALS, true)) {
                $kind = 'js';
            }
        }

        [$obj] = $this->expr($n['obj'], $scope, $opt);
        $dot = $opt || $n['nullsafe'] ? '?.' : '.';

        if ($kind === 'error' && $n['obj']['k'] === 'var') {
            $method = strtolower($n['name']);
            if ($method === 'getmessage') {
                return ["{$obj}.message", 'str'];
            }
            if ($method === 'getcode') {
                return ["({$obj}.status ?? 0)", 'num'];
            }
            throw new CompileError("Only getMessage() and getCode() can be called on a caught error in the browser", $n['p']);
        }
        // A handler's own variable may hold a browser value: $el = document.getElementById('x'); $el->focus();
        if ($kind === 'php' && $root['k'] === 'var' && $this->mode() === 'handler') {
            $kind = 'js';
        }
        if ($kind !== 'js') {
            throw new CompileError(
                "Method calls on PHP values (->{$n['name']}()) are not available in the browser; only browser values have methods there (the event, document..., or a handler variable holding one)",
                $n['p'],
            );
        }
        if ($this->mode() !== 'handler') {
            throw new CompileError("Method calls can only be used in event handlers", $n['p']);
        }
        return [$obj . $dot . $n['name'] . '(' . $this->plainArgs($n['args'], $scope, "{$n['name']}()") . ')', 'any'];
    }

    // ---------------------------------------------------------------------------------------------
    // JSX rendered in the browser

    private function jsxElement(JsxElementNode $node, Scope $scope): string
    {
        if ($node->isComponent) {
            return $this->componentCall($node, $scope);
        }

        $template = $node->isFragment ? null : $this->jsxTemplate($node, $scope);
        if ($template !== null) {
            return $template;
        }

        return $node->isFragment ? $this->plainElement($node, $scope) : $this->wherePermitted($node, [], true, $scope, fn (): string => $this->plainElement($node, $scope));
    }

    private function plainElement(JsxElementNode $node, Scope $scope): string
    {
        $children = [];
        foreach ($node->children as $child) {
            if ($child instanceof JsxTextNode) {
                $children[] = self::json($child->text);
            } elseif ($child instanceof JsxExprNode) {
                $children[] = $this->renderExpr($child, $scope);
            } elseif ($child instanceof JsxElementNode) {
                $children[] = $this->jsxElement($child, $scope);
            }
        }

        if ($node->isFragment) {
            return '__pe.frag(' . implode(', ', $children) . ')';
        }

        $attrs = [];
        $permJs = null;
        foreach ($node->attributes as $attr) {
            if ($attr->name === 'permission') {
                if ($attr->kind === JsxAttributeNode::KIND_STRING) {
                    $permJs = self::json($attr->value);
                } elseif ($attr->expr !== null) {
                    $permJs = $this->renderExpr($attr->expr, $scope);
                }
                continue;
            }
            $key = self::json($attr->name);
            if ($attr->kind === JsxAttributeNode::KIND_BOOL) {
                $attrs[] = "{$key}: true";
            } elseif ($attr->kind === JsxAttributeNode::KIND_STRING) {
                $attrs[] = "{$key}: " . self::json($attr->value);
            } elseif ($attr->isEventHandler()) {
                $attrs[] = "{$key}: " . $this->handler($attr->expr, $scope, $attr->name);
            } else {
                $attrs[] = "{$key}: " . $this->renderExpr($attr->expr, $scope);
            }
        }
        $attrsJs = $attrs === [] ? 'null' : '{ ' . implode(', ', $attrs) . ' }';

        $h = '__pe.h(' . implode(', ', array_merge([self::json($node->tag), $attrsJs], $children)) . ')';
        return $permJs !== null ? "(__pe.php.is_allowed({$permJs}) ? {$h} : null)" : $h;
    }

    /**
     * A component in markup the browser re-renders: __pe.c(component, props, children, key). The component is
     * compiled for the browser (see ClientEnv::requireComponent()) and comes with this code.
     */
    private function componentCall(JsxElementNode $node, Scope $scope): string
    {
        $symbol = $this->env->resolve($node->tag);
        if ($symbol === null || !$symbol->isComponent()) {
            $hint = $symbol === null ? $this->env->unknownHint($node->tag, Symbol::COMPONENT) : '';
            throw new CompileError("Unknown component <{$node->tag}>." . ($hint !== '' ? $hint : " Declare it with `function {$node->tag}(...)` in a .lyn file of the project."), $node->offset);
        }
        $permissions = $this->env->componentPermissions($symbol, $node->offset);
        $this->env->requireComponent($symbol, $node->offset);
        $this->usedHelpers[$symbol->key()] = true;
        $this->rowImpure(); // (it may have state of its own)

        $hasPermParam = false;
        foreach ($symbol->params as $param) {
            if ($param['name'] === 'permission') {
                $hasPermParam = true;
                break;
            }
        }
        return $this->wherePermitted($node, $permissions, !$hasPermParam, $scope, fn (): string => $this->componentCode($node, $symbol, $permissions, $hasPermParam, $scope));
    }

    /** @param list<string> $permissions */
    private function componentCode(JsxElementNode $node, Symbol $symbol, array $permissions, bool $hasPermParam, Scope $scope): string
    {

        $props = [];
        $key = 'undefined';
        $permJs = null;
        foreach ($node->attributes as $attr) {
            if ($attr->name === 'permission' && !$hasPermParam) {
                if ($attr->kind === JsxAttributeNode::KIND_STRING) {
                    $permJs = self::json($attr->value);
                } elseif ($attr->expr !== null) {
                    $permJs = $this->renderExpr($attr->expr, $scope);
                }
                continue;
            }
            $name = self::json($attr->name);
            if ($attr->name === 'key') {
                $key = $attr->kind === JsxAttributeNode::KIND_STRING ? self::json($attr->value) : $this->renderExpr($attr->expr, $scope);
            } elseif ($attr->kind === JsxAttributeNode::KIND_BOOL) {
                $props[] = "{$name}: true";
            } elseif ($attr->kind === JsxAttributeNode::KIND_STRING) {
                $props[] = "{$name}: " . self::json($attr->value);
            } elseif ($attr->isEventHandler()) {
                $props[] = "{$name}: " . $this->handler($attr->expr, $scope, $attr->name);
            } else {
                $props[] = "{$name}: " . $this->renderExpr($attr->expr, $scope);
            }
        }

        // As the server passes them: a lone text as a string, a lone value as it is, anything else as markup
        $children = 'undefined';
        $only = count($node->children) === 1 ? $node->children[0] : null;
        if ($only instanceof JsxTextNode) {
            $children = self::json($only->text);
        } elseif ($only instanceof JsxExprNode) {
            $children = $this->renderExpr($only, $scope);
        } elseif ($node->children !== []) {
            $parts = [];
            foreach ($node->children as $child) {
                if ($child instanceof JsxTextNode) {
                    $parts[] = self::json($child->text);
                } elseif ($child instanceof JsxExprNode) {
                    $parts[] = $this->renderExpr($child, $scope);
                } elseif ($child instanceof JsxElementNode) {
                    $parts[] = $this->jsxElement($child, $scope);
                }
            }
            $children = '__pe.frag(' . implode(', ', $parts) . ')';
        }

        $args = [ClientEnv::fnRef($symbol->fqn), $props === [] ? '{}' : '{ ' . implode(', ', $props) . ' }'];
        if ($children !== 'undefined' || $key !== 'undefined') {
            $args[] = $children;
        }
        if ($key !== 'undefined') {
            $args[] = $key;
        }
        $call = '__pe.c(' . implode(', ', $args) . ')';
        if ($permJs !== null) {
            $permissions[] = $permJs;
        }
        $allowed = implode(' && ', array_map(static fn (string $p): string => "__pe.php.is_allowed({$p})", $permissions));
        return $allowed !== '' ? "({$allowed} ? {$call} : null)" : $call;
    }

    /** Attributes a template can't hold: they are set after the children, compared with the DOM, or run once. */
    private const NOT_IN_TEMPLATES = ['html', 'value', 'checked', 'selected', 'onMount', 'contenteditable', 'permission'];

    /**
     * Elements templates leave out: what the user types, picks or plays is kept by updating the element the server
     * made, while a template's first render replaces it with its own copy.
     */
    private const NOT_TEMPLATE_TAGS = ['input', 'textarea', 'select', 'option', 'iframe', 'video', 'audio', 'details', 'dialog', 'canvas', 'object', 'embed'];

    /**
     * An element whose shape never changes (plain elements, text and {...} holes) as a template: the browser
     * builds it once and clones it, and a re-render compares only its values (__pe.t(template, key, values)).
     * Null when the element doesn't qualify, or is too small to gain from it.
     */
    private function jsxTemplate(JsxElementNode $node, Scope $scope): ?string
    {
        $elements = 0;
        if (!self::templatable($node, true, $elements) || $elements < 2) {
            return null;
        }
        $parts = [];
        $values = [];
        $key = 'null';
        $tree = $this->templateTree($node, [], $parts, $values, $key, $scope);
        $src = json_encode(['tree' => $tree, 'parts' => $parts], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return '__pe.t(' . self::json($src) . ", {$key}, [" . implode(', ', $values) . '])';
    }

    private static function templatable(JsxElementNode $node, bool $root, int &$elements): bool
    {
        if ($node->isComponent || $node->isFragment || in_array(strtolower($node->tag), self::NOT_TEMPLATE_TAGS, true)) {
            return false;
        }
        $elements++;
        foreach ($node->attributes as $attr) {
            if (in_array($attr->name, self::NOT_IN_TEMPLATES, true) || ($attr->name === 'key' && !$root)) {
                return false;
            }
        }
        foreach ($node->children as $child) {
            if ($child instanceof JsxElementNode && !self::templatable($child, false, $elements)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Compiles `array_map(fn($row) => <tag key={...}>...</tag>, $items)` over a templatable element into
     * `__pe.l(...)` so the browser clones the row template directly without per-row VNodes or closures.
     *
     * @param array<string, mixed> $n
     */
    private function tryKeyedList(array $n, Scope $scope): ?string
    {
        $args = $n['args'];
        if (count($args) !== 2 || $args[0]['spread'] || $args[1]['spread'] || $args[0]['name'] !== null || $args[1]['name'] !== null) {
            return null;
        }
        $cb = $args[0]['x'];
        if ($cb['k'] !== 'lambda' || $cb['async'] || count($cb['params']) !== 1) {
            return null;
        }
        $param = $cb['params'][0];
        if ($param['default'] !== null || $param['variadic']) {
            return null;
        }
        $ret = $cb['expr'];
        if ($ret === null) {
            if ($cb['stmts'] === null || count($cb['stmts']) !== 1 || $cb['stmts'][0]['k'] !== 'return' || $cb['stmts'][0]['x'] === null) {
                return null;
            }
            $ret = $cb['stmts'][0]['x'];
        }
        if ($ret['k'] !== 'jsx') {
            return null;
        }
        $jsxMap = $this->jsxStack[count($this->jsxStack) - 1] ?? [];
        $node = $jsxMap[$ret['id']] ?? null;
        if (!$node instanceof JsxElementNode) {
            return null;
        }
        $elements = 0;
        if (!self::templatable($node, true, $elements)) {
            return null;
        }
        $keyAttr = null;
        foreach ($node->attributes as $attr) {
            if ($attr->name === 'key') {
                $keyAttr = $attr;
                break;
            }
        }
        if ($keyAttr === null) {
            return null;
        }
        $this->checkUses($cb, $scope);

        // The list reads the keys of a server-side value; its rows, what they read of their item (see Reads)
        $tag = ++$this->readTagCounter;
        [$arrJs] = $param['php'] ? $this->exprReading($args[1]['x'], $scope, [null], false, $tag) : $this->expr($args[1]['x'], $scope);
        $rowScope = $scope->child();
        $paramJs = $param['php'] ? Scope::phpVar($param['name']) : $param['name'];
        $rowScope->declare($param['name'], $param['php'] ? 'php' : 'js', $paramJs);
        if (isset($this->readTags[$tag])) {
            $this->alias($rowScope, $param['name'], $this->readTags[$tag]);
        }

        $keyJs = match ($keyAttr->kind) {
            JsxAttributeNode::KIND_BOOL => 'true',
            JsxAttributeNode::KIND_STRING => self::json($keyAttr->value),
            default => $this->renderExpr($keyAttr->expr, $rowScope),
        };

        $parts = [];
        $values = [];
        $events = [];
        $handlers = [];
        $dummyKey = 'null';
        $this->rowImpure(); // a list inside a row: the outer rows are patched every time
        $this->rowReads[] = ['scope' => $rowScope, 'param' => $param['name'], 'deps' => [], 'pure' => true, 'paths' => [], 'whole' => !$param['php']];
        try {
            $tree = $this->inRow($this->rowsOf($cb, [$args[1]['x']], $scope), $rowScope, function () use ($node, &$parts, &$values, &$dummyKey, $rowScope, &$events, &$handlers, $paramJs, $param): array {
                return $this->buildTemplateTree(
                    $node,
                    [],
                    $parts,
                    $values,
                    $dummyKey,
                    $rowScope,
                    $events,
                    $handlers,
                    $paramJs,
                    $param['php'] ? $param['name'] : null,
                );
            });
        } finally {
            $reads = array_pop($this->rowReads);
        }

        $tplData = ['tree' => $tree, 'parts' => $parts];
        if ($events !== []) {
            $tplData['events'] = $events;
        }
        $src = json_encode($tplData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        if ($values === []) {
            $fillJs = 'null';
        } else {
            $assigns = [];
            foreach ($values as $idx => $valJs) {
                $slotRef = $idx === 0 ? '__lo' : '__lo+' . $idx;
                $assigns[] = "__lv[{$slotRef}]={$valJs}";
            }
            $fillJs = "({$paramJs},__lv,__lo)=>{" . implode(';', $assigns) . '}';
        }
        $handlersJs = $handlers === [] ? 'null' : '[' . implode(',', $handlers) . ']';
        // What the rows read from outside: a row whose item and these values are unchanged keeps its nodes
        $depsJs = $reads['pure'] && $values !== [] ? ',()=>[' . implode(',', array_keys($reads['deps'])) . ']' : '';
        // And what they read from their item: a copy of it with the same values there keeps the row too
        if ($depsJs !== '' && !$reads['whole']) {
            $same = [];
            foreach ($reads['paths'] as $keys) {
                $a = 'a[' . implode(']?.[', $keys) . ']';
                $b = 'b[' . implode(']?.[', $keys) . ']';
                $same[] = "({$a}==={$b}||__pe.eq({$a},{$b}))";
            }
            $depsJs .= ',(a,b)=>' . ($same === [] ? 'true' : implode('&&', $same));
        }

        return '__pe.l(' . self::json($src) . ",{$arrJs},({$paramJs})=>({$keyJs}),{$fillJs},{$handlersJs}{$depsJs})";
    }

    /**
     * The template's element: [tag, {static attributes}, ...children], a child being a text, an element, or 0 for
     * a hole (an empty text node: a value's text, or the place its markup goes before). Each part is
     * [path, kind, name], kind 0 an attribute, 1 an event handler, 2 a hole; values gets its JavaScript.
     *
     * @param list<int> $path
     * @param list<array{0: list<int>, 1: int, 2: string}> $parts
     * @param list<string> $values
     * @return list<mixed>
     */
    private function templateTree(JsxElementNode $node, array $path, array &$parts, array &$values, string &$key, Scope $scope): array
    {
        $events = null;
        $handlers = null;
        return $this->buildTemplateTree($node, $path, $parts, $values, $key, $scope, $events, $handlers, null, null);
    }

    /**
     * @param list<int> $path
     * @param list<array{0: list<int>, 1: int, 2: string}> $parts
     * @param list<string> $values
     * @param list<array{0: list<int>, 1: string}>|null $events
     * @param list<string>|null $handlers
     * @return list<mixed>
     */
    private function buildTemplateTree(
        JsxElementNode $node,
        array $path,
        array &$parts,
        array &$values,
        string &$key,
        Scope $scope,
        ?array &$events,
        ?array &$handlers,
        ?string $rowParamJs,
        ?string $rowParamName,
    ): array {
        $static = [];
        foreach ($node->attributes as $attr) {
            if ($attr->name === 'key') {
                if ($events === null) {
                    $key = $attr->kind === JsxAttributeNode::KIND_STRING ? self::json($attr->value) : $this->renderExpr($attr->expr, $scope);
                }
            } elseif ($attr->kind === JsxAttributeNode::KIND_BOOL) {
                $static[$attr->name] = true;
            } elseif ($attr->kind === JsxAttributeNode::KIND_STRING) {
                $static[$attr->name] = $attr->value;
            } elseif ($attr->isEventHandler()) {
                if ($events !== null) {
                    $events[] = [$path, $attr->eventName()];
                    $handlers[] = $this->handler($attr->expr, $scope, $attr->name, $rowParamJs, $rowParamName);
                } else {
                    $parts[] = [$path, 1, $attr->name];
                    $values[] = $this->handler($attr->expr, $scope, $attr->name);
                }
            } else {
                $parts[] = [$path, 0, $attr->name];
                $values[] = $this->renderExpr($attr->expr, $scope);
            }
        }
        $out = [$node->tag, (object) $static];
        $i = 0;
        foreach ($node->children as $child) {
            if ($child instanceof JsxTextNode) {
                $out[] = $child->text;
            } elseif ($child instanceof JsxExprNode) {
                $parts[] = [[...$path, $i], 2, ''];
                $values[] = $this->renderExpr($child, $scope);
                $out[] = 0;
            } else {
                $out[] = $this->buildTemplateTree($child, [...$path, $i], $parts, $values, $key, $scope, $events, $handlers, $rowParamJs, $rowParamName);
            }
            $i++;
        }
        return $out;
    }
}
