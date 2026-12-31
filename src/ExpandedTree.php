<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\Enum\DocumentStage;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Export\ExportHeadingIds;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;

/**
 * A copy of a document with its snippets expanded, and the addresses its references have there. The preview shows the
 * copy and the message takes the addresses, so both link to the same targets.
 *
 * @internal
 */
final class ExpandedTree
{
    /**
     * The fields that a reference takes from its definition.
     *
     * @var array<string>
     */
    private const ADDRESS = ['href', 'src', 'title', 'tooltip'];

    /**
     * The field that leads from a copied node to its original. The snippet pass copies fields, but no layout.
     *
     * @var string
     */
    private const ORIGIN = 'chatOrigin';

    public readonly Node $tree;

    /**
     * The original of each copied heading and reference.
     *
     * @var array<int, \MarkupCarve\Carve\Node>
     */
    private array $originals = [];

    /**
     * The first heading of each fragment before the expansion.
     *
     * @var array<string, \MarkupCarve\Carve\Node>
     */
    private array $headings = [];

    /**
     * The fragment of each heading after the expansion, by the object id of the original.
     *
     * @var array<int, string|null>
     */
    private array $fragments = [];

    /**
     * Each open reference of the copy with its counterpart in the resolved view.
     *
     * @var array<array{\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Node}>
     */
    private array $references = [];

    /**
     * The address fields of each open reference, by the object id of the original.
     *
     * @var array<int, array<string, string>>
     */
    private array $addresses = [];

    private bool $hasReference = false;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $document
     * @param \MarkupCarve\Carve\Node $original The engine tree of the document.
     */
    private function __construct(Document $document, Node $original)
    {
        $this->tree = Extensions::copy($original);
        $this->tag($original, $this->tree);
        SnippetExpander::expand($this->tree, false, (new EngineOptions())->semanticKeys);
        if (!$this->hasReference) {
            return;
        }
        // The view numbers captions again, so only addresses come from it.
        $this->pair($this->tree, self::view($document, $original, $this->tree));
        foreach ($this->references as [$node, $resolved]) {
            $this->resolve($node, $resolved);
        }
    }

    /**
     * Null where the references stay as the parse resolved them: in a resolved document that uses no snippet.
     */
    public static function of(Document $document, Node $original): ?self
    {
        $stages = $original->f['stages'] ?? null;
        $resolved = is_array($stages) && in_array(DocumentStage::ReferenceResolution->value, $stages, true);
        $usesSnippet = TypedSources::origin($document)?->snippets !== false && SnippetExpander::holds($original, false);

        return $usesSnippet || !$resolved ? new self($document, $original) : null;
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
     * The address fields after the expansion of a reference of the original tree, or null where the expansion cannot
     * change them. An empty array is a reference without a target.
     *
     * @return array<string, string>|null
     */
    public function address(Node $reference): ?array
    {
        return $this->addresses[spl_object_id($reference)] ?? null;
    }

    /**
     * The expanded tree as the engine resolves it for HTML, with the heading id mode of the parse. A tree without a
     * parse takes the mode that its ids carry.
     */
    private static function view(Document $document, Node $original, Node $tree): Node
    {
        $origin = TypedSources::origin($document);
        $options = new EngineOptions();
        $options->quotes = $origin?->quotes;
        $options->headingIds = $origin->headingIds
            ?? TypedSources::resolvedHeadingIds($document)
            ?? ExportHeadingIds::of($original, null, $options->quotes)
            ?? $options->headingIds;
        $view = Extensions::copy($tree);
        Resolver::resolve($view, $origin?->source, $options);

        return $view;
    }

    /**
     * Both trees have the same shape here.
     */
    private function tag(Node $original, Node $copy): void
    {
        $isHeading = $original->type === 'heading';
        if ($isHeading || self::isReference($original)) {
            $copy->f[self::ORIGIN] = count($this->originals);
            $this->originals[] = $original;
            $this->hasReference = $this->hasReference || !$isHeading;
        }
        if ($isHeading) {
            $this->headings['#' . Resolver::idOf($original)] ??= $original;
        }
        $copies = Walk::allKids($copy);
        foreach (Walk::allKids($original) as $index => $child) {
            $this->tag($child, $copies[$index]);
        }
    }

    private static function isReference(Node $node): bool
    {
        return ($node->type === 'link' || $node->type === 'image') && isset($node->f['refForm']);
    }

    /**
     * A reference without an address, or to a fragment: the expansion can change the id of any heading.
     */
    private static function isOpen(Node $node): bool
    {
        if (!self::isReference($node)) {
            return false;
        }
        $address = $node->f[$node->type === 'image' ? 'src' : 'href'] ?? null;

        return !is_string($address) || ($node->type === 'link' && str_starts_with($address, '#'));
    }

    /**
     * The view is a copy of the tree, so their nodes stand in the same places.
     */
    private function pair(Node $node, Node $view): void
    {
        if ($node->type !== $view->type) {
            return;
        }
        $original = $this->original($node);
        if ($original?->type === 'heading') {
            $id = Resolver::idOf($view);
            $this->fragments[spl_object_id($original)] = $id === null ? null : '#' . $id;
        } elseif (self::isOpen($node)) {
            $this->references[] = [$node, $view];
        }
        $viewKids = Walk::allKids($view);
        foreach (Walk::allKids($node) as $index => $child) {
            if (isset($viewKids[$index])) {
                $this->pair($child, $viewKids[$index]);
            }
        }
    }

    private function original(Node $copy): ?Node
    {
        $origin = $copy->f[self::ORIGIN] ?? null;

        return is_int($origin) ? $this->originals[$origin] : null;
    }

    private function resolve(Node $node, Node $resolved): void
    {
        $original = $this->original($node);
        $address = array_filter(
            array_intersect_key($resolved->f, array_flip(self::ADDRESS)),
            is_string(...),
        );
        $before = $original?->f['href'] ?? null;
        if (is_string($before) && !isset($address['href'])) {
            $kept = $this->keptFragment($before);
            $address += $kept === null ? [] : ['href' => $kept];
        }
        foreach (self::ADDRESS as $field) {
            unset($node->f[$field]);
        }
        $node->f = $address + $node->f;
        if ($original !== null) {
            $this->addresses[spl_object_id($original)] ??= $address;
        }
    }

    /**
     * The view does not know every setting of a parse, such as the quotes of an engine tree, so it can miss a target
     * that the parse found. Such a reference follows its heading, unless a snippet changes the text of that heading.
     */
    private function keptFragment(string $fragment): ?string
    {
        $heading = $this->headings[$fragment] ?? null;
        if ($heading === null) {
            return $fragment;
        }

        return SnippetExpander::holds($heading, false) ? null : $this->fragments[spl_object_id($heading)] ?? null;
    }
}
