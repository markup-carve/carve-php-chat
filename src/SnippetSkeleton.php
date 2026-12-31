<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use MarkupCarve\Carve\Snippet\Syntax;

/**
 * Expands the snippets of a tree only as far as they affect the heading ids: in full inside headings, and elsewhere to
 * their footnote references, which order the notes. So its size does not grow with the number of copies. The budgets
 * are those of the engine, so the same uses stay literal.
 *
 * @internal
 */
final class SnippetSkeleton
{
    /**
     * Each definition with the include that holds it.
     *
     * @var array<string, array{\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Node|null}>
     */
    private readonly array $registry;

    /**
     * The definitions being expanded, by object id.
     *
     * @var array<int, true>
     */
    private array $active = [];

    /**
     * The nodes and the budget cost of one copy, by definition and mode.
     *
     * @var array<string, array{int, int}>
     */
    private array $costs = [];

    private int $nodes = 0;

    private int $left;

    private function __construct(private readonly Node $tree)
    {
        $this->registry = SnippetExpander::registry($tree);
        $this->left = SnippetExpander::budgetOf($tree);
    }

    /**
     * Changes the tree in place. Its headings and references stay the same objects.
     */
    public static function expand(Node $tree): void
    {
        (new self($tree))->walk($tree, false);
    }

    private function walk(Node $node, bool $inHeading): void
    {
        $inHeading = $inHeading || $node->kind === NodeType::Heading;
        $isExpandedInclude = $node->kind === NodeType::IncludeNode && $node->children !== null;
        SnippetExpander::eachList($node, function (array &$nodes) use ($inHeading): void {
            $nodes = $this->expandList($nodes, $inHeading);
        }, skipCaption: $isExpandedInclude);
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param bool $inHeading
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private function expandList(array $nodes, bool $inHeading): array
    {
        $out = [];
        $seen = [];
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::SnippetUse) {
                array_push($out, ...$this->expandUse($node, $inHeading, $seen));

                continue;
            }
            if ($node->kind !== NodeType::SnippetDefinition) {
                $this->walk($node, $inHeading);
            }
            $out[] = $node;
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Node $use
     * @param bool $inHeading
     * @param array<string, true> $seen The notes that the list of the use already refers to.
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private function expandUse(Node $use, bool $inHeading, array &$seen): array
    {
        $name = (string)($use->f['name'] ?? '');
        [$definition, $include] = $this->registry[$name] ?? [null, null];
        if ($definition === null || !$this->admits($definition, ($use->f['mode'] ?? null) === 'block')) {
            return $inHeading ? [Node::text(Syntax::spelling($name), -1, -1)] : [];
        }
        $id = spl_object_id($definition);
        $scope = $include === null ? 0 : spl_object_id($include);
        $this->active[$id] = true;
        $content = $definition->children ?? [];
        $copy = $inHeading
            ? $this->expandList(array_map(self::copy(...), $content), true)
            : $this->notes($content, $scope, $seen);
        unset($this->active[$id]);
        foreach ($copy as $node) {
            // A copy resolves in the file of its definition.
            $node->layout['snippetOriginScope'] ??= $scope;
        }

        return $copy;
    }

    private function admits(Node $definition, bool $isBlock): bool
    {
        if (isset($this->active[spl_object_id($definition)]) || count($this->active) >= SnippetExpander::DEPTH) {
            return false;
        }
        [$nodes, $cost] = $this->costs[spl_object_id($definition) . ':' . (int)$isBlock] ??= $this->cost($definition, $isBlock);
        if ($this->nodes + $nodes > SnippetExpander::NODES || $cost > $this->left) {
            return false;
        }
        $this->nodes += $nodes;
        $this->left -= $cost;

        return true;
    }

    /**
     * The nodes and the cost of one copy, as the engine charges them for a document with this use only.
     *
     * @return array{int, int}
     */
    private function cost(Node $definition, bool $isBlock): array
    {
        $use = Node::of(NodeType::SnippetUse);
        $use->f = ['name' => $definition->f['name'] ?? '', 'mode' => $isBlock ? 'block' : 'inline'];
        $holder = Node::of(NodeType::Div, [$use]);
        $document = Node::of(NodeType::Document, [$definition, $holder]);
        $document->f = array_intersect_key($this->tree->f, ['srcByteLength' => true]);
        $document->layout = array_intersect_key($this->tree->layout, ['jsonByteLength' => true]);
        SnippetExpander::expand($document, false, (new EngineOptions())->semanticKeys);
        [$budget, $left] = SnippetExpander::budgetLeft($document) ?? [0, 0];

        return $left === $budget ? [0, PHP_INT_MAX] : [self::count($holder) - 1, $budget - $left];
    }

    private static function count(Node $node): int
    {
        return array_reduce(SnippetExpander::kids($node), static fn (int $sum, Node $kid): int => $sum + self::count($kid), 1);
    }

    /**
     * The footnotes and footnote references of a copy, each once.
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param int $scope
     * @param array<string, true> $seen
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private function notes(array $nodes, int $scope, array &$seen): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::SnippetUse) {
                array_push($out, ...$this->expandUse($node, false, $seen));

                continue;
            }
            $isInlineNote = $node->kind === NodeType::InlineFootnote;
            if (!$isInlineNote && $node->kind !== NodeType::FootnoteRef) {
                array_push($out, ...$this->notes(SnippetExpander::kids($node), $scope, $seen));

                continue;
            }
            $inner = [];
            $note = Node::of($isInlineNote ? NodeType::InlineFootnote : NodeType::FootnoteRef, $isInlineNote ? $this->notes($node->children ?? [], $scope, $inner) : null);
            $note->f = array_intersect_key($node->f, ['key' => true]);
            $key = $isInlineNote ? count($this->active) . ':' . spl_object_id($node) : $scope . '^' . ($node->f['key'] ?? '');
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $note;
            }
        }

        return $out;
    }

    /**
     * A copy without what the copies of the engine lack: ids, and here also the destinations of its references.
     */
    private static function copy(Node $node): Node
    {
        $copy = Extensions::copy($node);
        $pending = [$copy];
        while ($pending !== []) {
            $next = array_pop($pending);
            unset($next->f['namespace']);
            $attrs = $next->f['attrs'] ?? null;
            if ($attrs instanceof Attrs) {
                $attrs->id = null;
            }
            array_push($pending, ...Walk::allKids($next));
        }

        return $copy;
    }
}
