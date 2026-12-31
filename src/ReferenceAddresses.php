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
    public const FIELDS = ['href', 'src', 'tooltip'];

    /**
     * @var array<\MarkupCarve\Chat\OpenReference>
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

    private function __construct(
        private readonly Document $document,
        private readonly Node $original,
        private readonly bool $isResolved,
        private readonly bool $usesSnippet,
    ) {
        $probes = new ProbeScope();
        $place = 0;
        $this->collect($original, $probes, false, false, $place);
        if ($this->references !== []) {
            $this->settle($probes);
        }
        $this->references = $this->headings = [];
    }

    /**
     * Null where the references stay as the parse resolved them: in a resolved document that uses no snippet and shows
     * no extension view that the parse left out.
     */
    public static function of(Document $document, Node $original): ?self
    {
        $stages = $original->f['stages'] ?? null;
        $isResolved = is_array($stages) && in_array(DocumentStage::ReferenceResolution->value, $stages, true);
        $usesSnippet = self::usesSnippet($document, $original);

        return $usesSnippet || !$isResolved || self::lacksAddress($original, false)
            ? new self($document, $original, $isResolved, $usesSnippet)
            : null;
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

    private static function isExtension(Node $node): bool
    {
        return $node->kind === NodeType::BlockExtension || $node->kind === NodeType::InlineExtension;
    }

    /**
     * Whether an extension holds a reference without an address.
     */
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

    /**
     * A reference without an address, or to a fragment: the expansion can change the id of any heading.
     */
    private static function isOpen(Node $node): bool
    {
        if (!self::isReference($node)) {
            return false;
        }
        $address = $node->f[$node->kind === NodeType::Image ? 'src' : 'href'] ?? null;

        return !is_string($address) || ($node->kind === NodeType::Link && str_starts_with($address, '#'));
    }

    private function collect(Node $node, ProbeScope $probes, bool $isDefined, bool $isInExtension, int &$place): void
    {
        $isDefined = $isDefined || $node->kind === NodeType::SnippetDefinition;
        $isInExtension = $isInExtension || self::isExtension($node);
        if ($node->kind === NodeType::Heading) {
            $this->headings[$place] = $node;
        } elseif (self::isOpen($node)) {
            $this->references[] = new OpenReference($node, $probes->probe($node), $isDefined, $isInExtension);
        } elseif ($node->kind === NodeType::IncludeNode && $node->children !== null) {
            $probes = $probes->include($node);
        }
        $place++;
        foreach (Walk::allKids($node) as $kid) {
            $this->collect($kid, $probes, $isDefined, $isInExtension, $place);
        }
    }

    private function settle(ProbeScope $probes): void
    {
        $options = $this->options();
        $before = $this->usesSnippet ? $this->resolve($options, $probes, false) : null;
        $after = $this->resolve($options, $probes, $this->usesSnippet);
        $targets = new HeadingTargets($this->headings, $before->fragments ?? [], $after->fragments);
        foreach ($this->references as $reference) {
            $address = $after->address($reference);
            $href = $address['href'] ?? null;
            if ($after->isDefined($reference)) {
                $this->addresses[spl_object_id($reference->node)] = $address;

                continue;
            }
            $href = $before === null
                ? $reference->parsedHref() ?? $href
                : $this->href($reference, $before->href($reference), $href, $targets);
            unset($address['href']);
            $this->addresses[spl_object_id($reference->node)] = $address + ($href === null ? [] : ['href' => $href]);
        }
    }

    /**
     * The destination of a reference to a heading. Where the resolver finds before the expansion what the parse found,
     * it knows every setting of the parse, and its answer after the expansion counts.
     *
     * @param \MarkupCarve\Chat\OpenReference $reference
     * @param string|null $before What the resolver finds before the expansion.
     * @param string|null $after What the resolver finds after it.
     * @param \MarkupCarve\Chat\HeadingTargets $targets
     */
    private function href(OpenReference $reference, ?string $before, ?string $after, HeadingTargets $targets): ?string
    {
        $parsed = $reference->parsedHref();
        if ($parsed === null) {
            // The parse saw the reference and found nothing, so only a snippet can give it a target.
            $isUnknown = $before !== null && $this->isResolved && !$reference->isInExtension;

            return $isUnknown && !$targets->isChanged($before, $after) ? null : $after;
        }
        if ($before !== $parsed) {
            return $targets->follow($parsed, $after, $reference->isDefined);
        }

        return $after ?? ($reference->isDefined ? null : $targets->unchanged($parsed));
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
        // Without a snippet the ids of the parse stay.
        $options->parseIds = $this->isResolved && !$this->usesSnippet;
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

    private function resolve(EngineOptions $options, ProbeScope $probes, bool $expands): ResolvedAddresses
    {
        $view = Extensions::copy($this->original);
        $headings = [];
        $place = 0;
        $this->prepare($view, $options->parseIds, $headings, $place);
        if ($expands) {
            SnippetSkeleton::expand($view);
        }
        $view->children = [...$view->children ?? [], ...$probes->nodes()];
        Resolver::resolve($view, TypedSources::origin($this->document)?->source, $options);

        return new ResolvedAddresses($headings, $probes->probes());
    }

    /**
     * Lists the headings of the view by their place. The resolver skips a heading in an extension view that no output
     * shows, and such a heading must not keep the old id. It reads the probes in place of the references.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param bool $keepsIds
     * @param array<int, \MarkupCarve\Carve\Node> $headings
     * @param int $place
     */
    private function prepare(Node $node, bool $keepsIds, array &$headings, int &$place): void
    {
        if (isset($this->headings[$place])) {
            $headings[$place] = $node;
            if (!$keepsIds) {
                unset($node->f['generatedId']);
            }
        } elseif (self::isReference($node)) {
            unset($node->f['namespace']);
        }
        $place++;
        foreach (Walk::allKids($node) as $kid) {
            $this->prepare($kid, $keepsIds, $headings, $place);
        }
    }
}
