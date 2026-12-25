<?php

declare(strict_types=1);

namespace Lyn\Compiler;

use Lyn\Compiler\Ast\ComponentDefinition;
use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\Ast\JsxExprNode;
use Lyn\Compiler\Client\ClientEnv;
use Lyn\Compiler\Client\Emitter;

/**
 * Per-component compile state: the browser bindings collected while emitting the component's PHP.
 */
final class CompileState
{
    public int $nextElementId = 0;
    public int $nextTextBindingId = 0;
    public int $nextBlockBindingId = 0;

    /** @var array<int, array{el: int, event: string, js: string}> */
    public array $events = [];

    /** @var array<int, string> */
    public array $texts = [];

    /** @var array<int, array{el: int, attr: string, js: string}> */
    public array $attrs = [];

    /** @var array<int, string> */
    public array $blocks = [];

    public int $nextHandlerId = 0;

    /** @var array<int, string> handlers passed to child components as props, by id */
    public array $handlers = [];

    /** @var list<array{kind: string, js: string}> reactive Page::title / Page::head / Page::redirect effects */
    public array $page = [];

    /** @var list<array<string, mixed>> compiled call() declarations for runtime/call.js */
    public array $calls = [];

    /** Whether the server decides on the markup being written, by the address (see Emitter::following()). */
    public bool $pathIsServers = false;

    /** Whether this component reads Page::path() in browser code (re-renders on lyn:navigated). */
    public bool $usesPagePath = false;

    public readonly ?Emitter $client;

    /**
     * @param ComponentDefinition|null $component null for markup outside components
     * @param ClientEnv $env the file's names and session
     */
    public function __construct(
        public readonly ?ComponentDefinition $component,
        public readonly ClientEnv $env,
    ) {
        $this->client = $component !== null ? new Emitter($env, $component) : null;
    }

    /** The component's fully qualified name, as registered and as used in the browser ('' outside components). */
    public function componentFqn(): string
    {
        return $this->component !== null ? $this->env->unit->qualify($this->component->name) : '';
    }

    /** Whether the expression reads state, or values computed from state, and so must update in the browser. */
    public function isReactiveExpression(JsxExprNode|string $expr): bool
    {
        $reactive = array_flip(array_merge($this->component?->reactiveNames() ?? [], array_keys($this->component?->callTriggers ?? [])));
        $hasStates = $this->component !== null && $this->component->states !== [] && !$this->pathIsServers;
        if ($reactive === [] && !$hasStates) {
            return false;
        }
        $code = $expr instanceof JsxExprNode ? $expr->rawExpr : $expr;
        $tokens = @token_get_all('<?php ' . $code);
        $sig = [];
        foreach ($tokens as $tok) {
            if (is_array($tok) && $tok[0] === T_VARIABLE && isset($reactive[substr($tok[1], 1)])) {
                return true;
            }
            if (!is_array($tok) || !in_array($tok[0], [T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $sig[] = $tok;
            }
        }
        if ($hasStates) {
            $n = count($sig);
            for ($i = 0; $i + 3 < $n; $i++) {
                if (is_array($sig[$i])
                    && in_array($sig[$i][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)
                    && is_array($sig[$i + 1]) && $sig[$i + 1][0] === T_DOUBLE_COLON
                    && is_array($sig[$i + 2]) && $sig[$i + 2][0] === T_STRING && strtolower($sig[$i + 2][1]) === 'path'
                    && $sig[$i + 3] === '('
                    && strcasecmp($this->env->unit->resolveClass($sig[$i][1]), 'Lyn\\Page') === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Whether the expression reads a value computed from state that holds markup, so it re-renders as a block. */
    public function readsMarkup(JsxExprNode $expr): bool
    {
        $names = $this->component?->markupNames() ?? [];
        if ($names === []) {
            return false;
        }
        foreach (@token_get_all('<?php ' . $expr->rawExpr) as $tok) {
            if (is_array($tok) && $tok[0] === T_VARIABLE && isset($names[substr($tok[1], 1)])) {
                return true;
            }
        }
        return false;
    }

    /** Whether JSX inside the expression has event handlers, which only the browser can attach. */
    public static function containsEventHandlers(JsxExprNode $expr): bool
    {
        foreach ($expr->nestedJsx as $node) {
            if (self::elementHasEvents($node)) {
                return true;
            }
        }
        return false;
    }

    private static function elementHasEvents(JsxElementNode $node): bool
    {
        foreach ($node->attributes as $attr) {
            if ($attr->isEventHandler()) {
                return true;
            }
            if ($attr->expr !== null && self::containsEventHandlers($attr->expr)) {
                return true;
            }
        }
        foreach ($node->children as $child) {
            if ($child instanceof JsxElementNode && self::elementHasEvents($child)) {
                return true;
            }
            if ($child instanceof JsxExprNode && self::containsEventHandlers($child)) {
                return true;
            }
        }
        return false;
    }

    public function hasAnyInteractiveBindings(): bool
    {
        if ($this->component !== null && $this->component->states !== []) {
            return true;
        }

        return $this->events !== []
            || $this->texts !== []
            || $this->attrs !== []
            || $this->blocks !== []
            || $this->handlers !== []
            || $this->page !== []
            || $this->calls !== []
            || $this->usesPagePath;
    }
}
