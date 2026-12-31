<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;

/**
 * The tree of a preview: a copy of the document with its snippets expanded and the addresses of its references.
 *
 * @internal
 */
final class ExpandedTree
{
    /**
     * The field that leads from a copied reference to its original. The snippet pass copies fields, but no layout.
     *
     * @var string
     */
    private const ORIGIN = 'chatOrigin';

    /**
     * @var array<int, \MarkupCarve\Carve\Node>
     */
    private array $originals = [];

    private function __construct(private readonly ReferenceAddresses $addresses)
    {
    }

    /**
     * The document itself where the parse resolved it and it uses no snippet.
     */
    public static function of(Document $document, Node $original): Node
    {
        $addresses = ReferenceAddresses::of($document, $original);
        if ($addresses === null) {
            return $original;
        }
        $tree = Extensions::copy($original);
        $expanded = new self($addresses);
        $expanded->tag($original, $tree);
        if (ReferenceAddresses::usesSnippet($document, $original)) {
            SnippetExpander::expand($tree, false, (new EngineOptions())->semanticKeys);
        }
        $expanded->apply($tree);

        return $tree;
    }

    /**
     * The readonly form of an engine tree, which keeps the heading id mode of the tree.
     */
    public static function typed(Node $document): Document
    {
        $typed = TypedTree::fromInternal($document, null);
        $headingIds = $document->resolvedHeadingIds();
        if ($headingIds !== null) {
            TypedSources::rememberResolvedHeadingIds($typed, $headingIds);
        }

        return $typed;
    }

    /**
     * Both trees have the same shape here.
     */
    private function tag(Node $original, Node $copy): void
    {
        if (ReferenceAddresses::isReference($original)) {
            $copy->f[self::ORIGIN] = count($this->originals);
            $this->originals[] = $original;
        }
        $copies = Walk::allKids($copy);
        foreach (Walk::allKids($original) as $index => $child) {
            $this->tag($child, $copies[$index]);
        }
    }

    private function apply(Node $node): void
    {
        $origin = $node->f[self::ORIGIN] ?? null;
        if (is_int($origin)) {
            $original = $this->originals[$origin];
            // The snippet pass drops the address of every reference it copies.
            $address = $this->addresses->address($original) ?? ReferenceAddresses::fields($original);
            $node->f = $address + array_diff_key($node->f, array_flip([...ReferenceAddresses::FIELDS, self::ORIGIN]));
        }
        foreach (Walk::allKids($node) as $child) {
            $this->apply($child);
        }
    }
}
