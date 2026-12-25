<?php

declare(strict_types=1);

namespace Lyn\Compiler;

use Lyn\Compiler\Ast\JsxAttributeNode;
use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\Ast\JsxExprNode;
use Lyn\Compiler\Ast\JsxTextNode;
use Lyn\Compiler\Client\ClientEnv;
use Lyn\Compiler\Client\Scope;
use Lyn\Compiler\Project\Symbol;
use Lyn\Runtime\Html;

/**
 * Emits the PHP that renders JSX on the server, and registers the browser bindings (events, reactive text,
 * attributes and blocks) of interactive components in the CompileState.
 */
final class PhpEmitter
{
    private const RAW_HTML = '\\Lyn\\Runtime\\RawHtml';

    private const HTML = '\\Lyn\\Runtime\\Html';

    /** Kinds of markup parts (see markupParts()) */
    private const STATIC = true;

    private const DYNAMIC = false;

    /** The PHP of an expression that renders $node: a RawHtml. */
    public function emitJsxNode(JsxElementNode $node, CompileState $state, bool $insideReactiveBlock = false): string
    {
        if ($node->isComponent) {
            return $this->emitComponentCall($node, $state, $insideReactiveBlock);
        }
        return 'new ' . self::RAW_HTML . '(' . self::concat($this->markupParts($node, $state, $insideReactiveBlock)) . ')';
    }

    /**
     * The HTML of $node in parts, in the order they are written: static HTML, rendered here once
     * ([self::STATIC, html]), and PHP expressions that give the rest as strings ([self::DYNAMIC, php]). Nested
     * elements add their parts to their parent's, so a tree of markup renders as one string concatenation.
     *
     * @return list<array{0: bool, 1: string}>
     */
    private function markupParts(JsxElementNode $node, CompileState $state, bool $insideReactiveBlock): array
    {
        if ($node->isFragment) {
            return $this->childParts($node->children, $state, $insideReactiveBlock);
        }
        if ($node->isComponent) {
            return [[self::DYNAMIC, $this->emitComponentCall($node, $state, $insideReactiveBlock) . '->html']];
        }
        $permCond = $this->permissionConditionPhp($node, $state, $insideReactiveBlock);
        $parts = $this->elementParts($node, $state, $insideReactiveBlock);
        if ($permCond !== null) {
            return [[self::DYNAMIC, "({$permCond} ? (" . self::concat($parts) . ") : '')"]];
        }
        return $parts;
    }

    private function permissionConditionPhp(JsxElementNode $node, CompileState $state, bool $insideReactiveBlock): ?string
    {
        foreach ($node->attributes as $attr) {
            if ($attr->name !== 'permission') {
                continue;
            }
            if ($attr->kind === JsxAttributeNode::KIND_STRING) {
                return '\\Lyn\\Permissions::allowed(' . var_export($attr->value, true) . ')';
            }
            if ($attr->expr !== null) {
                $valPhp = $this->emitExprNodePhp($attr->expr, $state, $insideReactiveBlock);
                return '\\Lyn\\Permissions::allowed((string) (' . $valPhp . '))';
            }
        }
        return null;
    }

    private static function symbolHasPermissionParam(Symbol $symbol): bool
    {
        foreach ($symbol->params as $param) {
            if ($param['name'] === 'permission') {
                return true;
            }
        }
        return false;
    }

    /**
     * PHP that joins $parts into one string: adjacent static parts are one literal.
     *
     * @param list<array{0: bool, 1: string}> $parts
     */
    private static function concat(array $parts): string
    {
        $out = [];
        $text = '';
        foreach ($parts as [$static, $part]) {
            if ($static) {
                $text .= $part;
                continue;
            }
            if ($text !== '') {
                $out[] = var_export($text, true);
                $text = '';
            }
            $out[] = $part;
        }
        if ($text !== '') {
            $out[] = var_export($text, true);
        }
        return $out === [] ? "''" : implode(' . ', $out);
    }

    private function emitComponentCall(JsxElementNode $node, CompileState $state, bool $insideReactiveBlock): string
    {
        $symbol = $this->resolveComponent($node, $state->env);
        $name = $symbol->fqn;
        $guardPerm = !self::symbolHasPermissionParam($symbol)
            ? $this->permissionConditionPhp($node, $state, $insideReactiveBlock)
            : null;

        $propsPairs = [];
        foreach ($node->attributes as $attr) {
            $key = var_export($attr->name, true);
            if ($attr->name === 'key') {
                continue; // identifies list rows in the browser; not a prop
            }
            if ($attr->name === 'permission' && $guardPerm !== null) {
                continue; // framework permission guard; not a prop
            }
            if ($attr->isEventHandler() && $insideReactiveBlock) {
                // The browser renders this component and gives it the handler itself
                $propsPairs[] = "{$key} => new \\Lyn\\Runtime\\Handler('', -1)";
                continue;
            }
            if ($attr->isEventHandler() && $attr->expr !== null && !self::isForwardedHandlerVar($attr->expr, $state)) {
                $propsPairs[] = "{$key} => " . $this->handlerProp($node, $attr, $state, $insideReactiveBlock);
                continue;
            }
            if ($attr->kind === JsxAttributeNode::KIND_BOOL) {
                $propsPairs[] = "{$key} => true";
            } elseif ($attr->kind === JsxAttributeNode::KIND_STRING) {
                $propsPairs[] = "{$key} => " . var_export($attr->value, true);
            } elseif ($attr->expr !== null) {
                $valPhp = $this->emitExprNodePhp($attr->expr, $state, $insideReactiveBlock);
                $propsPairs[] = "{$key} => ({$valPhp})";
            }
        }

        $propsPhp = '[' . implode(', ', $propsPairs) . ']';
        $childrenArg = 'null';
        $only = count($node->children) === 1 ? $node->children[0] : null;
        if ($only instanceof JsxExprNode) {
            $childrenArg = $this->childExpr($only, $state, $insideReactiveBlock)[1]; // the value, as it is
        } elseif ($only instanceof JsxTextNode) {
            $childrenArg = var_export($only->text, true); // a string
        } elseif ($only instanceof JsxElementNode) {
            $childrenArg = $this->elementChild($only, $state, $insideReactiveBlock);
        } elseif ($node->children !== []) {
            $childrenArg = 'new ' . self::RAW_HTML . '(' . self::concat($this->childParts($node->children, $state, $insideReactiveBlock)) . ')';
        }

        $namePhp = var_export($name, true);
        // Inside markup the browser re-renders, the browser takes the component over (see ComponentContext::$plain)
        $inBlock = $insideReactiveBlock ? ', true' : '';
        $call = "\\Lyn\\Runtime\\ComponentRegistry::render({$namePhp}, {$propsPhp}, {$childrenArg}{$inBlock})";
        if ($guardPerm !== null) {
            return "({$guardPerm} ? {$call} : new " . self::RAW_HTML . "(''))";
        }
        return $call;
    }

    /**
     * An event handler given to a component: compiled into this component's script, and passed down as a
     * Handler that the child attaches to one of its elements with onClick={$onClick}.
     */
    private function handlerProp(JsxElementNode $node, JsxAttributeNode $attr, CompileState $state, bool $insideReactiveBlock): string
    {
        $client = $state->client;
        if ($client === null) {
            throw new CompileError(
                "Event handlers only work inside components (functions whose name starts with a capital letter); {$attr->name} on <{$node->tag}> is outside one",
                $attr->offset,
            );
        }
        $client->beginCapture();
        $js = $client->handler($attr->expr, new Scope(), $attr->name);
        $captures = $client->endCapture();
        $id = $state->nextHandlerId++;
        $state->handlers[$id] = $js;
        return "\$__pe->handler({$id}" . $captures->argument() . ')';
    }

    private static function isForwardedHandlerVar(JsxExprNode $expr, CompileState $state): bool
    {
        if (!preg_match('/^\s*\$([A-Za-z_][A-Za-z0-9_]*)\s*$/', $expr->rawExpr, $m)) {
            return false;
        }
        return !isset($state->component?->callTriggers[$m[1]]);
    }

    /** Finds the component a tag refers to and checks the props given to it against its parameters. */
    private function resolveComponent(JsxElementNode $node, ClientEnv $env): Symbol
    {
        $tag = $node->tag;
        $symbol = $env->resolve($tag);
        if ($symbol === null) {
            $hint = $env->unknownHint($tag, Symbol::COMPONENT);
            throw new CompileError("Unknown component <{$tag}>." . ($hint !== '' ? $hint : ' Declare it with `function ' . $tag . '(...)` in a .lyn file of the project.'), $node->offset);
        }
        if (!$symbol->isComponent()) {
            throw new CompileError("<{$tag}> refers to the function {$symbol->fqn}(), which is not a component: component names start with a capital letter", $node->offset);
        }

        $guard = $symbol->requestGuard();
        if ($guard !== null) {
            throw new CompileError("<{$tag}> has #[{$guard}], which runs for a page, a layout, an endpoint or a server function, not for a component inside a page. Put it on the page, or on the functions the component calls", $node->offset);
        }

        $params = $symbol->params;
        if (count($params) === 1 && $params[0]['name'] === 'props') {
            return $symbol; // receives every prop as one array
        }
        $byName = [];
        $variadic = false;
        foreach ($params as $param) {
            $byName[$param['name']] = $param;
            $variadic = $variadic || $param['variadic'];
        }

        $given = [];
        foreach ($node->attributes as $attr) {
            $given[$attr->name] = true;
            if (isset($byName[$attr->name]) || $variadic || $attr->name === 'key' || $attr->name === 'permission') {
                continue;
            }
            $props = array_values(array_filter(array_keys($byName), static fn (string $n): bool => $n !== 'children'));
            $message = "<{$tag}> has no prop '{$attr->name}'.";
            $close = array_values(array_filter($props, static fn (string $p): bool => levenshtein(strtolower($p), strtolower($attr->name)) <= 2));
            if ($close !== []) {
                $message .= " Did you mean '{$close[0]}'?";
            }
            $message .= $props === [] ? " {$symbol->fqn}() takes no props." : ' Its props are: ' . implode(', ', $props) . '.';
            throw new CompileError($message, $attr->offset);
        }

        $hasChildren = $node->children !== [];
        if ($hasChildren && !isset($byName['children']) && !$variadic) {
            throw new CompileError(
                "<{$tag}> doesn't take children. Add a `mixed \$children = null` parameter to {$symbol->fqn}() to render them, or remove the content between <{$tag}> and </{$tag}>",
                $node->offset,
            );
        }

        foreach ($params as $param) {
            if ($param['optional'] || isset($given[$param['name']])) {
                continue;
            }
            if ($param['name'] === 'children') {
                if (!$hasChildren) {
                    throw new CompileError("<{$tag}> needs children: put content between <{$tag}> and </{$tag}>", $node->offset);
                }
                continue;
            }
            throw new CompileError("<{$tag}> is missing the required prop '{$param['name']}'", $node->offset);
        }

        return $symbol;
    }

    /**
     * Tags whose rendering depends on their attribute values at runtime, which Html::element() handles: they're
     * rendered by it rather than folded.
     */
    private static function needsElementCall(JsxElementNode $node): bool
    {
        $tag = strtolower($node->tag);
        if ($tag === 'style' || ($node->children !== [] && Html::isVoidTag($tag))) {
            return true;
        }
        foreach ($node->attributes as $attr) {
            if ($attr->name === 'html' || ($attr->name === 'value' && ($tag === 'textarea' || $tag === 'select'))) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array{0: bool, 1: string}> */
    private function elementParts(JsxElementNode $node, CompileState $state, bool $insideReactiveBlock): array
    {
        $elementId = null;
        $attrParts = []; // [its parts, its pair in Html::element()'s array] for each attribute
        $client = $state->client;
        $captures = new Captures($state->component->decisions ?? []);

        $ensureElementId = static function () use (&$elementId, $state): int {
            if ($elementId === null) {
                $elementId = $state->nextElementId++;
            }
            return $elementId;
        };

        $forwarded = [];
        foreach ($node->attributes as $i => $attr) {
            if ($attr->name === 'permission') {
                continue; // handled as a permission visibility guard; never rendered to HTML
            }
            if ($attr->isEventHandler() && $attr->expr !== null && self::isForwardedHandlerVar($attr->expr, $state)) {
                // A handler received as a prop: the component that wrote it attaches it in the browser. Never
                // inside markup that re-renders in the browser: the browser compiler rejects it there first.
                $forwarded[] = '[' . trim($attr->expr->templateExpr) . ', ' . var_export($attr->eventName(), true) . ', ' . var_export($attr->name, true) . ']';
                continue;
            }
            if ($attr->isEventHandler()) {
                if ($insideReactiveBlock) {
                    continue; // the browser renders this element and attaches the handler itself
                }
                if ($client === null) {
                    throw new CompileError(
                        "Event handlers only work inside components (functions whose name starts with a capital letter); {$attr->name} is outside one",
                        $attr->offset,
                    );
                }
                if ($attr->expr === null) {
                    throw new CompileError("{$attr->name} needs a function, for example {$attr->name}={() => ...}", $attr->offset);
                }
                $client->beginCapture();
                $js = $client->handler($attr->expr, new Scope(), $attr->name);
                $captures->merge($client->endCapture());
                $state->events[] = ['el' => $ensureElementId(), 'event' => $attr->eventName(), 'js' => $js];
                continue; // never rendered as an HTML attribute
            }

            $key = var_export($attr->name, true);
            if ($attr->kind === JsxAttributeNode::KIND_BOOL) {
                $attrParts[$i] = [[[self::STATIC, Html::attribute($attr->name, true)]], "{$key} => true"];
            } elseif ($attr->kind === JsxAttributeNode::KIND_STRING) {
                $attrParts[$i] = [[[self::STATIC, Html::attribute($attr->name, $attr->value)]], "{$key} => " . var_export($attr->value, true)];
            } elseif ($attr->expr !== null) {
                $valPhp = $this->emitExprNodePhp($attr->expr, $state, $insideReactiveBlock);
                $attrParts[$i] = [[[self::DYNAMIC, self::HTML . "::attribute({$key}, ({$valPhp}))"]], "{$key} => ({$valPhp})"];

                if (!$insideReactiveBlock && $client !== null && $state->isReactiveExpression($attr->expr)) {
                    $client->beginCapture();
                    $expr = $attr->expr;
                    $js = $client->following(static fn (): string => $client->mark($expr->offset) . $client->renderExpr($expr, new Scope()));
                    $captures->merge($client->endCapture());
                    if ($js !== null) {
                        $state->attrs[] = ['el' => $ensureElementId(), 'attr' => $attr->name, 'js' => $js];
                    }
                }
            }
            if ($attr->name === 'key' && isset($attrParts[$i])) {
                $attrParts[$i][0] = []; // identifies list rows in the browser; not an attribute
            }
        }

        if ($elementId !== null) {
            $args = $elementId . $captures->argument();
            $attrParts['e'] = [[[self::DYNAMIC, "\$__pe->elementAttribute({$args})"]], "'data-pe-e' => \$__pe->elementId({$args})"];
        }
        if ($forwarded !== []) {
            $call = '\\Lyn\\Runtime\\Handler::attribute([' . implode(', ', $forwarded) . '])';
            $attrParts['h'] = [[[self::DYNAMIC, self::HTML . "::attribute('data-pe-h', {$call})"]], "'data-pe-h' => {$call}"];
        }

        $tagPhp = var_export($node->tag, true);
        if (self::needsElementCall($node)) {
            $attrsPhp = '[' . implode(', ', array_column($attrParts, 1)) . ']';
            $args = [$tagPhp, $attrsPhp];
            foreach ($node->children as $child) { // as Html::element() takes them: values as they are
                if ($child instanceof JsxTextNode) {
                    $args[] = var_export($child->text, true);
                } elseif ($child instanceof JsxElementNode) {
                    $args[] = $this->elementChild($child, $state, $insideReactiveBlock);
                } elseif ($child instanceof JsxExprNode) {
                    $args[] = $this->childExpr($child, $state, $insideReactiveBlock)[1];
                }
            }
            return [[self::DYNAMIC, self::HTML . '::element(' . implode(', ', $args) . ')->html']];
        }

        $parts = [[self::STATIC, '<' . $node->tag]];
        foreach ($attrParts as [$attrPart]) {
            array_push($parts, ...$attrPart);
        }
        $parts[] = [self::STATIC, '>'];
        if (Html::isVoidTag($node->tag)) {
            return $parts;
        }
        array_push($parts, ...$this->childParts($node->children, $state, $insideReactiveBlock));
        $parts[] = [self::STATIC, '</' . $node->tag . '>'];
        return $parts;
    }

    /**
     * @param array $children
     * @return list<array{0: bool, 1: string}>
     */
    private function childParts(array $children, CompileState $state, bool $insideReactiveBlock): array
    {
        $parts = [];
        foreach ($children as $child) {
            if ($child instanceof JsxTextNode) {
                $parts[] = [self::STATIC, Html::text($child->text)];
            } elseif ($child instanceof JsxElementNode) {
                $block = $this->componentBlock($child, $state, $insideReactiveBlock);
                if ($block !== null) {
                    $parts[] = [self::DYNAMIC, "{$block}->html"];
                } else {
                    array_push($parts, ...$this->markupParts($child, $state, $insideReactiveBlock));
                }
            } elseif ($child instanceof JsxExprNode) {
                [$isHtml, $php] = $this->childExpr($child, $state, $insideReactiveBlock);
                $parts[] = [self::DYNAMIC, $isHtml ? "{$php}->html" : self::HTML . "::child({$php})"];
            }
        }
        return $parts;
    }

    /** The PHP of an element between tags, as a RawHtml. */
    private function elementChild(JsxElementNode $node, CompileState $state, bool $insideReactiveBlock): string
    {
        return $this->componentBlock($node, $state, $insideReactiveBlock) ?? $this->emitJsxNode($node, $state, $insideReactiveBlock);
    }

    /**
     * A component between tags whose props read state (<Pill text={"{$open} open"} />) re-renders in the browser
     * when they change, as {<Pill ... />} would: the PHP of that block, or null for any other element.
     */
    private function componentBlock(JsxElementNode $node, CompileState $state, bool $insideReactiveBlock): ?string
    {
        if (!$node->isComponent || $insideReactiveBlock || $state->client === null) {
            return null;
        }
        $reads = [];
        foreach ($node->attributes as $attr) {
            if ($attr->expr !== null && !$attr->isEventHandler() && $state->isReactiveExpression($attr->expr)) {
                $reads[] = $attr->expr->rawExpr;
            }
        }
        if ($reads === []) {
            return null;
        }
        $placeholder = '/*__PE_JSX_0__*/';
        $expr = new JsxExprNode($placeholder, implode(' ', $reads), [$node], $node->offset, [[0, $node->offset, strlen($placeholder), $node->offset]]);
        return $this->childExpr($expr, $state, false)[1];
    }

    /**
     * The PHP of an expression between tags, and whether it gives a RawHtml (a value that updates in the browser,
     * with its markers) rather than the expression's own value.
     *
     * @return array{0: bool, 1: string}
     */
    private function childExpr(JsxExprNode $child, CompileState $state, bool $insideReactiveBlock): array
    {
        $client = $state->client;
        $hasEvents = CompileState::containsEventHandlers($child);

        if ($insideReactiveBlock || $client === null || (!$hasEvents && !$state->isReactiveExpression($child))) {
            if ($hasEvents && $client === null && !$insideReactiveBlock) {
                foreach ($child->nestedJsx as $node) {
                    $this->emitJsxNode($node, $state); // reports the handler outside a component
                }
            }
            return [false, '(' . $this->emitExprNodePhp($child, $state, $insideReactiveBlock) . ')'];
        }

        $client->beginCapture();
        $js = $client->following(static fn (): string => $client->mark($child->offset) . $client->renderExpr($child, new Scope()));
        $captures = $client->endCapture()->argument();
        if ($js === null) {
            $outer = $state->pathIsServers;
            $state->pathIsServers = true;
            try {
                return [false, '(' . $this->emitExprNodePhp($child, $state) . ')'];
            } catch (CompileError $e) {
                throw new CompileError("The server decides what is here: Page::path() chooses a value that only the server has, and the page of another address doesn't get it. In such markup: {$e->reason}. Put what changes in the browser in a component of its own", $e->offset ?? $child->offset);
            } finally {
                $state->pathIsServers = $outer;
            }
        }

        // Expressions with markup (lists, conditionals) re-render as a block; plain values as text
        if ($child->nestedJsx !== [] || $state->readsMarkup($child)) {
            $bindingId = $state->nextBlockBindingId++;
            $state->blocks[$bindingId] = $js;
            $phpExpr = $this->emitExprNodePhp($child, $state, true);
            return [true, "\$__pe->reactiveBlock({$bindingId}, ({$phpExpr}){$captures})"];
        }

        $bindingId = $state->nextTextBindingId++;
        $state->texts[$bindingId] = $js;
        $phpExpr = $this->emitExprNodePhp($child, $state, false);
        return [true, "\$__pe->reactiveText({$bindingId}, ({$phpExpr}){$captures})"];
    }

    public function emitExprNodePhp(JsxExprNode $expr, CompileState $state, bool $insideReactiveBlock = false): string
    {
        $php = $expr->templateExpr;
        foreach ($expr->nestedJsx as $id => $jsxNode) {
            $placeholder = "/*__PE_JSX_{$id}__*/";
            $emitted = $this->emitJsxNode($jsxNode, $state, $insideReactiveBlock);
            $php = str_replace($placeholder, $emitted, $php);
        }

        return $php;
    }
}
