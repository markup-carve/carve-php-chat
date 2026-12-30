<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Export\ExportHeadingIds;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;

/**
 * The tree of a preview: a copy of the document with its snippets expanded.
 *
 * @internal
 */
final class PreviewTree
{
    /**
     * The fields that a reference takes from its definition.
     *
     * @var array<string>
     */
    private const ADDRESS = ['href', 'src', 'title', 'tooltip'];

    /**
     * The references of the copy to resolve, each with its counterpart in the engine view.
     *
     * @var array<array{\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Node}>
     */
    private array $references = [];

    public static function of(Document $document): Node
    {
        $tree = Extensions::copy(TypedSources::internal($document));
        SnippetExpander::expand($tree, false, (new EngineOptions())->semanticKeys);
        if (self::hasOpenReference($tree)) {
            // The view numbers captions again, so only addresses come from it.
            (new self())->resolve($tree, self::view($document, $tree));
        }

        return $tree;
    }

    /**
     * The expanded tree as the engine resolves it for HTML, with the heading id mode of the parse. A tree without a
     * parse takes the mode that its ids carry.
     */
    private static function view(Document $document, Node $tree): Node
    {
        $origin = TypedSources::origin($document);
        $ids = $origin->headingIds
            ?? TypedSources::resolvedHeadingIds($document)
            ?? ExportHeadingIds::of(TypedSources::internal($document), null, $origin?->quotes);
        $options = new EngineOptions();
        $options->parseIds = $ids === null;
        $options->headingIds = $ids ?? $options->headingIds;
        $view = Extensions::copy($tree);
        Resolver::resolve($view, $origin?->source, $options);

        return $view;
    }

    private static function hasOpenReference(Node $node): bool
    {
        if (self::isOpen($node)) {
            return true;
        }
        foreach (Walk::allKids($node) as $child) {
            if (self::hasOpenReference($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A reference without an address, or to a fragment: the expansion can change the id of any heading.
     */
    private static function isOpen(Node $node): bool
    {
        return ($node->type === 'link' || $node->type === 'image')
            && isset($node->f['refForm'])
            && (!isset($node->f[$node->type === 'image' ? 'src' : 'href']) || self::hasFragment($node));
    }

    private static function hasFragment(Node $node): bool
    {
        return $node->type === 'link' && is_string($node->f['href'] ?? null) && str_starts_with($node->f['href'], '#');
    }

    private function resolve(Node $tree, Node $view): void
    {
        $this->pair($tree, $view);
        foreach ($this->references as [$node, $resolved]) {
            if (self::hasFragment($node)) {
                // The expansion can also take the heading away from a reference.
                unset($node->f['href']);
            }
            foreach (self::ADDRESS as $field) {
                $value = $resolved->f[$field] ?? null;
                if (is_string($value)) {
                    $node->f[$field] ??= $value;
                }
            }
        }
    }

    /**
     * The view is a copy of the tree, so their nodes stand in the same places.
     */
    private function pair(Node $node, Node $view): void
    {
        if ($node->type !== $view->type) {
            return;
        }
        if (self::isOpen($node)) {
            $this->references[] = [$node, $view];
        }
        $viewKids = Walk::allKids($view);
        foreach (Walk::allKids($node) as $index => $child) {
            if (isset($viewKids[$index])) {
                $this->pair($child, $viewKids[$index]);
            }
        }
    }
}
