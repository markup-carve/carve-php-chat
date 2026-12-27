<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use Generator;
use MarkupCarve\Carve\Node;

/**
 * The notes of one message, numbered by first use, so a snippet copy, which the parse left unnumbered, takes part.
 *
 * @internal
 */
final class Footnotes
{
    /**
     * Each definition with its include scope chain, by include scope and key.
     *
     * @var array<int, array<string, array{\MarkupCarve\Carve\Node, array<int>}>>
     */
    private array $definitions = [];

    /**
     * The number of each referenced definition by its object id.
     *
     * @var array<int, int>
     */
    private array $numbers = [];

    /**
     * Each note by its number, with the include scope chain and the active snippets its body renders under.
     *
     * @var array<int, array{\MarkupCarve\Carve\Node, array<int>, array<string, true>}>
     */
    private array $notes = [];

    public function __construct(private readonly ChatFlavor $flavor)
    {
    }

    public function goesToAppendix(Node $node): bool
    {
        return !$this->flavor->supports($node->type) && $this->flavor->fallbackEnum($node->type) === Fallback::Appendix;
    }

    /**
     * @param \MarkupCarve\Carve\Node $definition
     * @param array<int> $scope
     */
    public function define(Node $definition, array $scope): void
    {
        $this->definitions[$scope[0]][(string)($definition->f['key'] ?? '')] ??= [$definition, $scope];
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<int> $scope
     * @param array<string, true> $activeSnippets
     */
    public function add(Node $node, array $scope, array $activeSnippets = []): int
    {
        $number = count($this->notes) + 1;
        $this->notes[$number] = [$node, $scope, $activeSnippets];

        return $number;
    }

    /**
     * Each note by its number, also the ones that a note body adds while this runs.
     *
     * @return \Generator<int, array{\MarkupCarve\Carve\Node, array<int>, array<string, true>}>
     */
    public function notes(): Generator
    {
        for ($number = 1; isset($this->notes[$number]); $number++) {
            yield $number => $this->notes[$number];
        }
    }

    /**
     * C2-N-055: a reference reaches the note of its own file, else of the nearest including file. C2-I-088: without
     * one it stays as typed.
     *
     * @param \MarkupCarve\Carve\Node $reference
     * @param array<int> $scope
     */
    public function marker(Node $reference, array $scope): string
    {
        $key = (string)($reference->f['key'] ?? '');
        foreach ($scope as $id) {
            if (!isset($this->definitions[$id][$key])) {
                continue;
            }
            [$definition, $definitionScope] = $this->definitions[$id][$key];
            if (!$this->goesToAppendix($definition)) {
                return '[' . $key . ']';
            }

            return '[' . ($this->numbers[spl_object_id($definition)] ??= $this->add($definition, $definitionScope)) . ']';
        }

        return '[^' . $key . ']';
    }
}
