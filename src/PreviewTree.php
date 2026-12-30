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
     * The unresolved references of the copy, each with its counterpart in the engine view.
     *
     * @var array<array{\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Node}>
     */
    private array $references = [];

    public static function of(Document $document): Node
    {
        $tree = Extensions::copy(TypedSources::internal($document));
        SnippetExpander::expand($tree, false, (new EngineOptions())->semanticKeys);
        if (self::hasUnresolvedReference($tree)) {
            // The view numbers captions and headings again, so only the missing addresses come from it.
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
        $ids = $origin->headingIds ?? ExportHeadingIds::of(TypedSources::internal($document), null, $origin?->quotes);
        $options = new EngineOptions();
        $options->parseIds = $ids === null;
        $options->headingIds = $ids ?? $options->headingIds;
        $view = Extensions::copy($tree);
        Resolver::resolve($view, $origin?->source, $options);

        return $view;
    }

    private static function hasUnresolvedReference(Node $node): bool
    {
        if (self::isUnresolved($node)) {
            return true;
        }
        foreach (Walk::allKids($node) as $child) {
            if (self::hasUnresolvedReference($child)) {
                return true;
            }
        }

        return false;
    }

    private static function isUnresolved(Node $node): bool
    {
        return ($node->type === 'link' || $node->type === 'image')
            && isset($node->f['refForm'])
            && !isset($node->f[$node->type === 'image' ? 'src' : 'href']);
    }

    private function resolve(Node $tree, Node $view): void
    {
        $this->pair($tree, $view);
        foreach ($this->references as [$node, $resolved]) {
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
        if (self::isUnresolved($node)) {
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
