<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\Enum\DocumentStage;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Export\ExportHeadingIds;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Extension\TabsRenderer;
use MarkupCarve\Carve\Extension\TabsView;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;

/**
 * The addresses that the references of a document have in the HTML of the engine. The message and the preview take them
 * from here, so both link to the same targets. The engine expands and resolves a copy of the document; the references in
 * its snippet definitions stand for all their copies.
 *
 * @internal
 */
final class ReferenceAddresses
{
    /**
     * The fields that a reference takes from its definition.
     *
     * @var array<string>
     */
    public const FIELDS = ['href', 'src', 'tooltip'];

    /**
     * The field that leads from a copied reference to its original. The snippet pass copies fields, but no layout.
     *
     * @var string
     */
    private const ORIGIN = 'chatOrigin';

    /**
     * The field that makes the snippet pass count the address of a reference. It counts strings, whatever their field.
     *
     * @var string
     */
    public const WEIGHT = 'chatWeight';

    /**
     * The references of the document, each with its place in the copy, a label that equal references of a file share
     * and the extension views it stands in, of which the resolver skips some.
     *
     * @var array<int, array{\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Node, string, string}>
     */
    private array $references = [];

    /**
     * The headings of the document, each with its place in the copy.
     *
     * @var array<array{\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Node}>
     */
    private array $headings = [];

    /**
     * The address fields by the object id of the reference; none for a reference that keeps those of the parse.
     *
     * @var array<int, array<string, string>>
     */
    private array $addresses = [];

    /**
     * Whether every node of an extension has content outside its fallback, which the HTML shows then.
     *
     * @var array<string, bool>
     */
    private array $slotted = [];

    private ?SnippetCopies $snippets = null;

    /**
     * Whether a snippet definition holds a reference.
     */
    private bool $copiesReferences = false;

    /**
     * The copy of the document, with its snippets expanded.
     */
    private Node $tree;

    private function __construct(private readonly Document $document, private readonly Node $original, bool $showsTree)
    {
        $this->build($showsTree);
        // The engine copies a reference without its address, so snippets could repeat a long one without limit.
        if ($this->snippets !== null && $this->copiesReferences && $this->copiedAddressBytes() > SnippetExpander::budgetOf($original)) {
            $this->withoutNodes();
            $this->build($showsTree);
        }
    }

    private function build(bool $showsTree): void
    {
        $original = $this->original;
        $tree = $this->tree = Extensions::copy($original);
        $document = $this->document;
        $weighs = $this->snippets !== null;
        $this->references = $this->headings = $this->slotted = [];

        $usesSnippet = self::usesSnippet($document, $original);
        $this->collect($original, $tree, '', false, '');
        if ($weighs) {
            foreach ($this->references as [$node, $copy]) {
                $copy->f[self::WEIGHT] = $this->address($node) ?? self::fields($node);
            }
            $this->addresses = [];
        }
        if ($usesSnippet) {
            $this->snippets = new SnippetCopies($original, $tree);
        }
        if (($usesSnippet || !self::isResolved($original)) && self::holdsOpen($original)) {
            $this->resolve($tree, $showsTree);
        }
        $this->share();
    }

    /**
     * Null where every reference keeps the address of the parse.
     */
    public static function of(Document $document, Node $original): ?self
    {
        return self::isSettled($document, $original) || !self::holdsOpen($original) ? null : (new self($document, $original, false))->withoutNodes();
    }

    /**
     * The tree of a preview: the document with its snippets expanded and the addresses of its references.
     */
    public static function expandedTree(Document $document, Node $original): Node
    {
        if (self::isSettled($document, $original)) {
            return $original;
        }
        $addresses = new self($document, $original, true);
        $addresses->apply($addresses->tree);

        return $addresses->tree;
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
     * The address fields of a reference of the original tree, or null where it keeps those of the parse. An empty array
     * is a reference without a target.
     *
     * @return array<string, string>|null
     */
    public function address(Node $reference): ?array
    {
        return $this->addresses[spl_object_id($reference)] ?? null;
    }

    /**
     * The snippet copies of a document, or null where no budget refuses a use. They are those of its preview.
     */
    public static function snippets(?self $addresses, ?Document $document, Node $original): ?SnippetCopies
    {
        if ($addresses !== null || SnippetCopies::fits($original)) {
            return $addresses?->snippets;
        }

        return (new self($document ?? self::typed($original), $original, false))->snippets;
    }

    /**
     * The bytes of the addresses that the references in the snippet copies show.
     */
    private function copiedAddressBytes(): int
    {
        $bytes = 0;
        $pending = [$this->tree];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node->kind === NodeType::SnippetDefinition) {
                continue;
            }
            $origin = $node->f[self::ORIGIN] ?? null;
            if (is_int($origin) && $this->references[$origin][1] !== $node) {
                $original = $this->references[$origin][0];
                $bytes += array_sum(array_map(strlen(...), $this->address($original) ?? self::fields($original)));
            }
            array_push($pending, ...Walk::allKids($node));
        }

        return $bytes;
    }

    private function withoutNodes(): self
    {
        $this->references = $this->headings = [];
        $this->tree = $this->original;

        return $this;
    }

    /**
     * Whether the parse resolved every reference that the output shows: no snippet is used, and no extension holds an
     * unresolved reference in the view that the parse left out.
     */
    private static function isSettled(Document $document, Node $original): bool
    {
        return self::isResolved($original) && !self::usesSnippet($document, $original) && !self::lacksAddress($original, false);
    }

    private static function isResolved(Node $original): bool
    {
        $stages = $original->f['stages'] ?? null;

        return is_array($stages) && in_array(DocumentStage::ReferenceResolution->value, $stages, true);
    }

    private static function usesSnippet(Document $document, Node $original): bool
    {
        return TypedSources::origin($document)?->snippets !== false && SnippetExpander::holds($original, false);
    }

    private static function lacksAddress(Node $node, bool $isInExtension): bool
    {
        if ($isInExtension && self::isReference($node) && self::fields($node) === []) {
            return true;
        }
        $isInExtension = $isInExtension || self::isExtension($node);
        foreach (Walk::allKids($node) as $kid) {
            if (self::lacksAddress($kid, $isInExtension)) {
                return true;
            }
        }

        return false;
    }

    private static function holdsOpen(Node $node): bool
    {
        if (self::isReference($node) && self::isOpen($node)) {
            return true;
        }
        foreach (Walk::allKids($node) as $kid) {
            if (self::holdsOpen($kid)) {
                return true;
            }
        }

        return false;
    }

    private static function isExtension(Node $node): bool
    {
        return $node->kind === NodeType::BlockExtension || $node->kind === NodeType::InlineExtension;
    }

    private static function isReference(Node $node): bool
    {
        return ($node->kind === NodeType::Link || $node->kind === NodeType::Image) && isset($node->f['refForm']);
    }

    /**
     * A reference without an address, or to a fragment: the expansion can change the id of any heading.
     */
    private static function isOpen(Node $reference): bool
    {
        $address = $reference->f[$reference->kind === NodeType::Image ? 'src' : 'href'] ?? null;

        return !is_string($address) || ($reference->kind === NodeType::Link && str_starts_with($address, '#'));
    }

    /**
     * The address fields that a reference has.
     *
     * @return array<string, string>
     */
    private static function fields(Node $reference): array
    {
        return array_filter(array_intersect_key($reference->f, array_flip(self::FIELDS)), is_string(...));
    }

    /**
     * Lists the references and headings of the document. Its copy has the same shape until its snippets are expanded.
     */
    private function collect(Node $node, Node $copy, string $file, bool $isDefined, string $view): void
    {
        $isDefined = $isDefined || $node->kind === NodeType::SnippetDefinition;
        $fallback = [];
        $fallbackView = $view;
        if (self::isExtension($node)) {
            // Nodes of one extension are resolved in the same view, except where a caption forces the slots.
            $name = "\2" . Walk::key($node) . (isset($node->f['caption']) ? '^' : '');
            $fallback = array_fill_keys(array_map(spl_object_id(...), $node->fallbackNodes()), true);
            $fallbackView = $view . $name . "\3";
            $view .= $name . "\4";
            $key = Walk::key($node);
            $this->slotted[$key] = ($this->slotted[$key] ?? true) && ($node->children ?? []) + array_filter($node->slots()) !== [];
        }
        if (self::isReference($node)) {
            $copy->f[self::ORIGIN] = count($this->references);
            $label = implode("\0", [$file, $node->type, $node->f['refForm'], $node->f['namespace'] ?? '', $node->f['key'] ?? '']);
            $this->references[] = [$node, $copy, $label, $view];
            $this->copiesReferences = $this->copiesReferences || $isDefined;
        } elseif ($node->kind === NodeType::Heading && !$isDefined) {
            $this->headings[] = [$node, $copy];
        } elseif ($node->kind === NodeType::IncludeNode && $node->children !== null) {
            // The same selection of a file has the same definitions; the views of an extension hold an include twice.
            $file .= "\1" . json_encode(array_intersect_key($node->f, ['file' => true, 'section' => true, 'options' => true]));
        }
        $copies = Walk::allKids($copy);
        foreach (Walk::allKids($node) as $index => $kid) {
            $this->collect($kid, $copies[$index], $file, $isDefined, isset($fallback[spl_object_id($kid)]) ? $fallbackView : $view);
        }
    }

    private function resolve(Node $tree, bool $showsTree): void
    {
        $asked = [];
        foreach ($this->references as [, $copy, $label, $view]) {
            $asked[$view . $label] ??= $copy;
        }
        $asIs = $showsTree ? self::fieldsBelow($tree) : [];
        $this->prepare($tree, array_fill_keys(array_map(spl_object_id(...), $asked), true));
        Resolver::resolve($tree, TypedSources::origin($this->document)?->source, $this->options());
        $moved = $this->movedHeadings();
        foreach ($this->references as [$node, , $label, $view]) {
            if (!self::isOpen($node)) {
                continue;
            }
            $address = self::fields($asked[$view . $label]);
            $kept = $moved[$node->f['href'] ?? ''] ?? null;
            $this->addresses[spl_object_id($node)] = $address === [] && $kept !== null ? ['href' => $kept] : $address;
        }
        // The resolver numbers notes and captions again, but the message shows the numbers of the parse.
        foreach ($asIs as [$node, $fields]) {
            $node->f = $fields;
        }
    }

    /**
     * Leaves one of each distinct reference to the resolver, so an address is not built again for every copy, and takes
     * the results of the parse away, which stay in the extension views that the resolver skips.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param array<int, true> $asked The object ids of the references to resolve.
     */
    private function prepare(Node $node, array $asked): void
    {
        if ($node->kind === NodeType::Heading) {
            unset($node->f['generatedId']);
        } elseif (isset($node->f[self::ORIGIN], $node->f['namespace']) && $node->f['namespace'] === 'link') {
            $node->f = array_diff_key($node->f, array_flip(self::FIELDS));
            if (!isset($asked[spl_object_id($node)])) {
                unset($node->f['namespace']);
            }
        }
        foreach (Walk::allKids($node) as $kid) {
            $this->prepare($kid, $asked);
        }
    }

    /**
     * @return array<array{\MarkupCarve\Carve\Node, array<string, mixed>}>
     */
    private static function fieldsBelow(Node $root): array
    {
        $fields = [];
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            $fields[] = [$node, $node->f];
            array_push($pending, ...Walk::allKids($node));
        }

        return $fields;
    }

    /**
     * The new fragment of each heading fragment of the parse, for a reference that the resolver does not find: a tree
     * can lack a setting of its parse, such as the quotes. A heading whose text a snippet writes has no entry, because
     * its new text decides.
     *
     * @return array<string, string|null>
     */
    private function movedHeadings(): array
    {
        $moved = [];
        foreach ($this->headings as [$node, $copy]) {
            $before = Resolver::idOf($node);
            $after = Resolver::idOf($copy);
            if ($before === null || $after === null) {
                continue;
            }
            $fragment = '#' . $before;
            if (SnippetExpander::holds($node, false)) {
                $moved[$fragment] = null;
            } elseif (!array_key_exists($fragment, $moved)) {
                $moved[$fragment] = '#' . $after;
            }
        }

        return $moved;
    }

    /**
     * The options that resolve as the HTML does, with the heading id mode of the parse. A tree without a parse takes
     * the mode that its ids carry.
     */
    private function options(): EngineOptions
    {
        $origin = TypedSources::origin($this->document);
        $options = new EngineOptions();
        $options->quotes = $origin?->quotes;
        $options->headingIds = $origin->headingIds
            ?? TypedSources::resolvedHeadingIds($this->document)
            ?? ExportHeadingIds::of($this->original, null, $options->quotes)
            ?? $options->headingIds;
        // The resolver only looks up which extensions have a renderer, so any renderer stands for theirs.
        $options->rendered = array_fill_keys(array_keys(array_filter($this->slotted)), new TabsRenderer(TabsView::Static));

        return $options;
    }

    /**
     * An extension holds its content in its slots and in its fallback, and the engine resolves only one of them. A
     * reference in the other takes the address of an equal one in the same file.
     */
    private function share(): void
    {
        $shared = [];
        foreach ($this->references as [$node, , $label]) {
            $shared[$label] = ($shared[$label] ?? []) ?: $this->address($node) ?? self::fields($node);
        }
        foreach ($this->references as [$node, , $label, $view]) {
            if ($view !== '' && ($this->address($node) ?? self::fields($node)) === [] && $shared[$label] !== []) {
                $this->addresses[spl_object_id($node)] = $shared[$label];
            }
        }
    }

    private function apply(Node $node): void
    {
        $origin = $node->f[self::ORIGIN] ?? null;
        if (is_int($origin)) {
            $original = $this->references[$origin][0];
            // The snippet pass drops the address of every reference it copies.
            $address = $this->address($original) ?? self::fields($original);
            $node->f = $address + array_diff_key($node->f, array_flip([...self::FIELDS, self::ORIGIN, self::WEIGHT]));
        }
        foreach (Walk::allKids($node) as $kid) {
            $this->apply($kid);
        }
    }
}
