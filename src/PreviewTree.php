<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use ReflectionMethod;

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
     * The fragment of each heading in the engine view with its fragment in the document, or null without an id there.
     *
     * @var array<string, string|null>
     */
    private array $fragments = [];

    /**
     * The addresses of the link definitions, by their key.
     *
     * @var array<string, array<string, true>>
     */
    private array $definitions = [];

    /**
     * The unresolved references of the copy, each with its counterpart in the engine view.
     *
     * @var array<array{\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Node}>
     */
    private array $references = [];

    public static function of(Document $document): Node
    {
        $tree = Extensions::copy(TypedSources::internal($document));
        self::expandSnippets($tree);
        if (self::hasUnresolvedReference($tree)) {
            // The view numbers captions and headings again, so only the missing addresses come from it.
            (new self())->resolve($tree, Engine::renderView(TypedSources::input($document)));
        }

        return $tree;
    }

    /**
     * From Carve PHP 0.2.4 the snippet pass requires the semantic span keys of the render.
     */
    private static function expandSnippets(Node $tree): void
    {
        $expand = new ReflectionMethod(SnippetExpander::class, 'expand');
        $arguments = [$tree, false];
        if ($expand->getNumberOfRequiredParameters() > 2) {
            $arguments[] = (new EngineOptions())->semanticKeys;
        }
        $expand->invokeArgs(null, $arguments);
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
                if ($field === 'href' && is_string($value)) {
                    $value = $this->address($node, $value);
                }
                if (is_string($value)) {
                    $node->f[$field] ??= $value;
                }
            }
        }
    }

    /**
     * Only a reference to a heading takes its fragment from the document; an address from a definition stays.
     */
    private function address(Node $reference, string $href): ?string
    {
        $defined = isset($this->definitions[(string)($reference->f['key'] ?? '')][$href]);

        return $defined || !array_key_exists($href, $this->fragments) ? $href : $this->fragments[$href];
    }

    /**
     * Both trees come from the same document and the same snippet pass, so their nodes stand in the same places.
     */
    private function pair(Node $node, Node $view): void
    {
        if ($node->type !== $view->type) {
            return;
        }
        if ($node->type === 'heading') {
            $id = self::id($node);
            $this->fragments['#' . self::id($view)] = $id === '' ? null : '#' . $id;
        }
        if ($node->type === 'link_reference_definition' && is_string($node->f['href'] ?? null)) {
            $this->definitions[(string)($node->f['key'] ?? '')][$node->f['href']] = true;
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

    private static function id(Node $heading): string
    {
        $attrs = $heading->f['attrs'] ?? null;
        $id = ($attrs instanceof Attrs ? $attrs->get('id') : null) ?? $heading->f['generatedId'] ?? '';

        return is_string($id) ? $id : '';
    }
}
