<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;

/**
 * One node per distinct reference of a file, which the resolver reads in place of the references of the document. They
 * stand in snippet definitions, which render nothing and which the resolver always reads, and in the same include
 * scopes as the references. So equal references share one destination, also those that no extension view shows.
 *
 * @internal
 */
final class ProbeScope
{
    /**
     * @var array<string, \MarkupCarve\Carve\Node>
     */
    private array $probes = [];

    /**
     * @var array<\MarkupCarve\Chat\ProbeScope>
     */
    private array $included = [];

    /**
     * @param \MarkupCarve\Carve\Node|null $include The expanded include of the file, or null for the document.
     */
    public function __construct(private readonly ?Node $include = null)
    {
    }

    public function include(Node $include): self
    {
        return $this->included[] = new self($include);
    }

    public function probe(Node $reference): Node
    {
        $fields = array_intersect_key($reference->f, ['key' => true, 'namespace' => true, 'refForm' => true]);
        ksort($fields);
        $label = $reference->type . "\0" . implode("\0", array_map(strval(...), array_filter($fields, is_scalar(...))));
        if (!isset($this->probes[$label])) {
            $probe = new Node($reference->type);
            $probe->f = $fields;
            $this->probes[$label] = $probe;
        }

        return $this->probes[$label];
    }

    /**
     * The nodes to add to a document, whose own link definitions apply to the outermost scope.
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public function nodes(): array
    {
        $nodes = $this->definitions();
        $nodes[] = Node::of(NodeType::SnippetDefinition, array_values($this->probes));
        foreach ($this->included as $scope) {
            array_push($nodes, ...$scope->nodes());
        }
        if ($this->include === null) {
            return $nodes;
        }
        $include = Node::of(NodeType::IncludeNode, $nodes);
        $include->f = array_intersect_key($this->include->f, ['file' => true]);

        return [$include];
    }

    /**
     * The probes of this scope and of every included one.
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public function probes(): array
    {
        $probes = array_values($this->probes);
        foreach ($this->included as $scope) {
            array_push($probes, ...$scope->probes());
        }

        return $probes;
    }

    /**
     * The link definitions of the include, without attributes, so they take no id twice.
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private function definitions(): array
    {
        $definitions = [];
        foreach ($this->include->children ?? [] as $child) {
            if ($child->kind === NodeType::LinkReferenceDefinition) {
                $definition = Node::of(NodeType::LinkReferenceDefinition);
                $definition->f = array_diff_key($child->f, ['attrs' => true]);
                $definitions[] = $definition;
            }
        }

        return $definitions;
    }
}
