<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\Enum\DocumentStage;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Export\ExportHeadingIds;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Extension\Tabs;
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
     * The heading of each fragment before the expansion, by its place among the originals; null where headings share it.
     *
     * @var array<string, int|null>
     */
    private array $headings = [];

    /**
     * The first heading of each fragment after the expansion, by its place among the originals.
     *
     * @var array<string, int>
     */
    private array $expandedHeadings = [];

    /**
     * The fragment of each heading after the expansion.
     *
     * @var array<int, string>
     */
    private array $fragments = [];

    /**
     * Whether a snippet writes a part of the heading.
     *
     * @var array<int, bool>
     */
    private array $usesSnippet = [];

    /**
     * The originals that stand in a snippet definition, whose copies the engine resolves only after the expansion.
     *
     * @var array<int, true>
     */
    private array $defined = [];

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
        // The view does not resolve a copy that no output shows, so the copies with a target come first.
        foreach ([true, false] as $hasTarget) {
            foreach ($this->references as [$node, $resolved]) {
                if (isset($resolved->f['href']) === $hasTarget) {
                    $this->remember($node, $resolved);
                }
            }
        }
        foreach ($this->references as [$node, $resolved]) {
            $this->apply($node, $resolved);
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
        // Chat shows the panels of tabs, not their fallback, and the engine resolves what a renderer writes.
        foreach (Tabs::bundle()->definitions() as $definition) {
            if ($definition->renderer !== null) {
                $options->rendered[$definition->name . "\0" . $definition->version] = $definition->renderer;
            }
        }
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
    private function tag(Node $original, Node $copy, bool $defined = false): void
    {
        $defined = $defined || $original->type === 'snippet_definition';
        $isHeading = $original->type === 'heading';
        if ($isHeading || self::isReference($original)) {
            $place = count($this->originals);
            $copy->f[self::ORIGIN] = $place;
            $this->originals[] = $original;
            if ($defined) {
                $this->defined[$place] = true;
            }
            $this->hasReference = $this->hasReference || !$isHeading;
            if ($isHeading) {
                // An extension holds its content twice; only a heading that the view resolves gets an id again.
                unset($copy->f['generatedId']);
                $this->usesSnippet[$place] = SnippetExpander::holds($original, false);
            }
        }
        $copies = Walk::allKids($copy);
        foreach (Walk::allKids($original) as $index => $child) {
            $this->tag($child, $copies[$index], $defined);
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
        $place = $this->place($node);
        if ($place !== null && $node->type === 'heading') {
            $id = Resolver::idOf($view);
            if ($id !== null) {
                $this->fragments[$place] = '#' . $id;
                $this->expandedHeadings['#' . $id] ??= $place;
                $before = '#' . Resolver::idOf($this->originals[$place]);
                $this->headings[$before] = array_key_exists($before, $this->headings) ? null : $place;
            }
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

    private function place(Node $copy): ?int
    {
        $origin = $copy->f[self::ORIGIN] ?? null;

        return is_int($origin) ? $origin : null;
    }

    /**
     * All copies of a reference have the same address, so the first copy with an address counts.
     */
    private function remember(Node $node, Node $resolved): void
    {
        $place = $this->place($node);
        if ($place === null) {
            return;
        }
        $original = $this->originals[$place];
        $address = self::fields($resolved);
        $href = $this->href($original->f['href'] ?? null, $resolved, isset($this->defined[$place]));
        if ($href === null) {
            unset($address['href']);
        } else {
            $address['href'] = $href;
        }
        $known = $this->addresses[spl_object_id($original)] ?? [];
        $this->addresses[spl_object_id($original)] = $known + $address;
    }

    private function apply(Node $node, Node $resolved): void
    {
        $place = $this->place($node);
        $address = $place === null ? self::fields($resolved) : $this->addresses[spl_object_id($this->originals[$place])];
        $node->f = $address + array_diff_key($node->f, array_flip(self::ADDRESS));
    }

    /**
     * @return array<string, string>
     */
    private static function fields(Node $resolved): array
    {
        return array_filter(array_intersect_key($resolved->f, array_flip(self::ADDRESS)), is_string(...));
    }

    /**
     * The view does not know every setting of a parse, such as the quotes of an engine tree, so it can find another
     * heading than the parse did. A resolved reference keeps its heading, unless a snippet changes the text of that
     * heading or gives another one the same text. Without another target, a reference outside a snippet also keeps a
     * heading with a new text whose id stays, because that link still works.
     *
     * @param mixed $before The destination before the expansion.
     * @param \MarkupCarve\Carve\Node $resolved
     * @param bool $defined Whether the reference stands in a snippet.
     */
    private function href(mixed $before, Node $resolved, bool $defined): ?string
    {
        $href = $resolved->f['href'] ?? null;
        $href = is_string($href) ? $href : null;
        if (!is_string($before) || $resolved->linkDefinition !== null) {
            return $href;
        }
        $heading = $this->headings[$before] ?? null;
        if ($heading === null) {
            $shared = array_key_exists($before, $this->headings);

            return $href ?? ($defined && $shared ? null : $before);
        }
        $found = $href === null ? null : $this->expandedHeadings[$href] ?? null;
        if ($href === null && $this->usesSnippet[$heading]) {
            return !$defined && $this->fragments[$heading] === $before ? $before : null;
        }
        if ($this->usesSnippet[$heading] || ($found !== null && $this->usesSnippet[$found])) {
            return $href;
        }

        return $this->fragments[$heading];
    }
}
