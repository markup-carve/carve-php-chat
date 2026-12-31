<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\Enum\DocumentStage;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Export\ExportHeadingIds;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;

/**
 * The addresses that the references of a document have after its snippets are expanded. The message and the preview take
 * them from here, so both link to the same targets. All copies of a reference in a snippet share one address.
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
    public const FIELDS = ['href', 'src', 'title', 'tooltip'];

    /**
     * The open references by their place in the walk, and whether each stands in a snippet definition.
     *
     * @var array<int, array{\MarkupCarve\Carve\Node, bool}>
     */
    private array $references = [];

    /**
     * The headings by their place in the walk.
     *
     * @var array<int, \MarkupCarve\Carve\Node>
     */
    private array $headings = [];

    /**
     * The address fields of each open reference, by its object id.
     *
     * @var array<int, array<string, string>>
     */
    private array $addresses = [];

    private function __construct(private readonly Document $document, private readonly Node $original, private readonly bool $usesSnippet)
    {
        $place = 0;
        $this->collect($original, false, $place);
        if ($this->references === []) {
            return;
        }
        $options = $this->options();
        // Null where no reference has a destination that the expansion could change.
        $before = $this->hasFragment() ? $this->resolve($options, false) : null;
        $after = $before === null || $usesSnippet ? $this->resolve($options, $usesSnippet) : $before;
        $targets = new HeadingTargets($this->headings, $before->fragments ?? [], $after->fragments);
        foreach ($this->references as $place => [$reference, $isDefined]) {
            $address = $after->addresses[$place];
            $href = $address['href'] ?? null;
            $parsed = $reference->f['href'] ?? null;
            if (is_string($parsed) && !isset($after->defined[$place])) {
                // Where the resolver finds what the parse found, it knows every setting, and its new answer counts.
                $isKnown = ($before->addresses[$place]['href'] ?? null) === $parsed;
                $href = $isKnown
                    ? $href ?? ($isDefined ? null : $targets->unchanged($parsed))
                    : $targets->follow($parsed, $href, $isDefined);
            }
            unset($address['href']);
            $address += $href === null ? [] : ['href' => $href];
            $this->addresses[spl_object_id($reference)] = $address;
        }
        $this->references = $this->headings = [];
    }

    /**
     * Null where the references stay as the parse resolved them: in a resolved document that uses no snippet.
     */
    public static function of(Document $document, Node $original): ?self
    {
        $stages = $original->f['stages'] ?? null;
        $isResolved = is_array($stages) && in_array(DocumentStage::ReferenceResolution->value, $stages, true);
        $usesSnippet = self::usesSnippet($document, $original);

        return $usesSnippet || !$isResolved ? new self($document, $original, $usesSnippet) : null;
    }

    public static function usesSnippet(Document $document, Node $original): bool
    {
        return TypedSources::origin($document)?->snippets !== false && SnippetExpander::holds($original, false);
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

    public static function isReference(Node $node): bool
    {
        return ($node->kind === NodeType::Link || $node->kind === NodeType::Image) && isset($node->f['refForm']);
    }

    /**
     * The address fields that a reference has.
     *
     * @return array<string, string>
     */
    public static function fields(Node $reference): array
    {
        return array_filter(array_intersect_key($reference->f, array_flip(self::FIELDS)), is_string(...));
    }

    /**
     * A reference without an address, or to a heading: the expansion can change the id of any heading.
     */
    private static function isOpen(Node $node): bool
    {
        if (!self::isReference($node) || $node->linkDefinition !== null) {
            return false;
        }
        $address = $node->f[$node->kind === NodeType::Image ? 'src' : 'href'] ?? null;

        return !is_string($address) || ($node->kind === NodeType::Link && str_starts_with($address, '#'));
    }

    private function hasFragment(): bool
    {
        foreach ($this->references as [$reference]) {
            if (isset($reference->f['href'])) {
                return true;
            }
        }

        return false;
    }

    private function collect(Node $node, bool $isDefined, int &$place): void
    {
        $isDefined = $isDefined || $node->kind === NodeType::SnippetDefinition;
        if ($node->kind === NodeType::Heading) {
            $this->headings[$place] = $node;
        } elseif (self::isOpen($node)) {
            $this->references[$place] = [$node, $isDefined];
        }
        $place++;
        foreach (Walk::allKids($node) as $kid) {
            $this->collect($kid, $isDefined, $place);
        }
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
        // Chat shows the panels of tabs, not their fallback, and the engine resolves what a renderer writes.
        foreach (Tabs::bundle()->definitions() as $definition) {
            if ($definition->renderer !== null) {
                $options->rendered[$definition->name . "\0" . $definition->version] = $definition->renderer;
            }
        }
        $options->headingIds = $origin->headingIds
            ?? TypedSources::resolvedHeadingIds($this->document)
            ?? ExportHeadingIds::of($this->original, null, $options->quotes)
            ?? $options->headingIds;

        return $options;
    }

    private function resolve(EngineOptions $options, bool $expands): ResolvedAddresses
    {
        $view = Extensions::copy($this->original);
        $places = [];
        $place = 0;
        $this->prepare($view, $places, $place);
        if ($expands) {
            $holders = self::definitionHolders($view);
            SnippetSkeleton::expand($view);
            // First, so a definition that the resolver also visits in its own place keeps the scope it has there.
            $view->children = [...$holders, ...$view->children ?? []];
        }
        Resolver::resolve($view, TypedSources::origin($this->document)?->source, $options);

        return ResolvedAddresses::of($places);
    }

    /**
     * The includes that hold a snippet definition, each with its definitions only. The resolver skips an include in
     * an extension view that it does not show, but copies of its snippets can stand elsewhere.
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function definitionHolders(Node $view): array
    {
        $holders = [];
        foreach (SnippetExpander::registry($view) as [, $include]) {
            if ($include === null || isset($holders[spl_object_id($include)])) {
                continue;
            }
            $holder = Node::of(NodeType::IncludeNode, array_values(array_filter(
                $include->children ?? [],
                static fn (Node $child): bool => $child->kind === NodeType::SnippetDefinition || $child->kind === NodeType::LinkReferenceDefinition,
            )));
            $holder->f = array_intersect_key($include->f, ['file' => true]);
            $holders[spl_object_id($include)] = $holder;
        }

        return array_values($holders);
    }

    /**
     * Lists the headings and open references of the view by their place, and clears what the parse gave them. The
     * resolver skips a node in an extension view that no output shows, and such a node must not keep the old result.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param array<int, \MarkupCarve\Carve\Node> $places
     * @param int $place
     */
    private function prepare(Node $node, array &$places, int &$place): void
    {
        if (isset($this->headings[$place])) {
            unset($node->f['generatedId']);
            $places[$place] = $node;
        } elseif (isset($this->references[$place])) {
            unset($node->f['href'], $node->f['src'], $node->f['tooltip']);
            $node->linkDefinition = null;
            $places[$place] = $node;
        }
        $place++;
        foreach (Walk::allKids($node) as $kid) {
            $this->prepare($kid, $places, $place);
        }
    }
}
