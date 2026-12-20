<?php

declare(strict_types=1);

namespace Lyn\Compiler\Ast;

final readonly class ComponentDefinition
{
    /**
     * @param string[] $paramNames
     * @param array<string, string> $states varName => initial PHP expression
     * @param array<string, array<string, mixed>> $derived variables computed from state, in one top-level
     *        assignment or in the branches of if/else chains: the browser recomputes them from the expression
     *        ['expr' => code, 'offset' => template offset] or the tree ['cond' => code, 'then' => tree, 'else' => tree]
     * @param array<string, true> $dependents variables that depend on state but can't be recomputed in the browser
     *        (assigned more than once, or inside an if/loop that depends on state)
     * @param array<string, true> $locals every other variable used in the body; the browser receives their
     *        server-side values when markup that updates in the browser reads them
     * @param array<string, string> $contexts state variables declared with context('name', ...): varName => name.
     *        They are also in $states; in the browser their value is shared by every island using the name
     * @param array<string, true> $lives state variables declared with live($channel, ...): varName => true.
     *        They are also in $states; in the browser they subscribe to `/_lyn/live` channel updates
     * @param array<string, int> $stateOffsets template offset of each state's initial value
     * @param array<int, array{from: int, to: int, expr: string, vars: list<string>}> $decisions the conditions of the
     *        ifs above that read no state, by the number the server decides each under (see Captures): where they are
     *        in the body, their code and the variables it reads
     * @param bool $browser rendered by the browser, in markup that re-renders there (see
     *        ComponentAnalyzer::browserDefinition()): its props change too, and every value it assigns is derived
     * @param array<string, true> $computed variables declared with state() that the body assigns: they are plain
     *        variables in $derived, $dependents or $locals, not in $states
     */
    public function __construct(
        public string $name,
        public string $signatureParams,
        public string $returnType,
        public array $paramNames,
        public string $body,
        public int $startOffset,
        public int $endOffset,
        public int $bodyStartOffset,
        public int $bodyEndOffset,
        public array $states = [],
        public array $derived = [],
        public array $dependents = [],
        public array $locals = [],
        public array $contexts = [],
        public array $lives = [],
        public ?array $root = null,
        public array $markup = [],
        public array $stateOffsets = [],
        public int $paramsOffset = 0,
        public bool $browser = false,
        public array $pageEffects = [],
        public array $returns = [],
        public array $calls = [],
        public array $callTriggers = [],
        public array $decisions = [],
        public array $computed = [],
    ) {
    }

    /** @return array<string, true> derived variables that hold markup, which re-render as blocks */
    public function markupNames(): array
    {
        $names = [];
        do {
            $changed = false;
            foreach ($this->derived as $name => $tree) {
                if (isset($names[$name])) {
                    continue;
                }
                foreach (\Lyn\Compiler\ComponentAnalyzer::leaves($tree) as $leaf) {
                    $holds = str_contains($leaf['expr'], '__PE_JSX_');
                    foreach ($names as $other => $_) {
                        $holds = $holds || preg_match('/\$' . preg_quote($other, '/') . '\b/', $leaf['expr']) === 1;
                    }
                    if ($holds) {
                        $names[$name] = true;
                        $changed = true;
                        break;
                    }
                }
            }
        } while ($changed);
        return $names;
    }

    /** @return list<string> state, derived and dependent variable names: markup that reads them updates in the browser */
    public function reactiveNames(): array
    {
        return array_merge(array_keys($this->states), array_keys($this->derived), array_keys($this->dependents));
    }
}
