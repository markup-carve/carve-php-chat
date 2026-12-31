<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Resolver;

/**
 * What one run of the resolver gave the headings and probes of a tree. It keeps no node of the tree.
 *
 * @internal
 */
final class ResolvedAddresses
{
    /**
     * The fragment of each heading with an id, by its place.
     *
     * @var array<int, string>
     */
    public readonly array $fragments;

    /**
     * The address fields of each probe, by its object id.
     *
     * @var array<int, array<string, string>>
     */
    private readonly array $addresses;

    /**
     * The object ids of the probes that a link definition resolved.
     *
     * @var array<int, true>
     */
    private readonly array $defined;

    /**
     * @param array<int, \MarkupCarve\Carve\Node> $headings By their place.
     * @param array<\MarkupCarve\Carve\Node> $probes
     */
    public function __construct(array $headings, array $probes)
    {
        $fragments = $addresses = $defined = [];
        foreach ($headings as $place => $heading) {
            $id = Resolver::idOf($heading);
            if ($id !== null) {
                $fragments[$place] = '#' . $id;
            }
        }
        foreach ($probes as $probe) {
            $addresses[spl_object_id($probe)] = ReferenceAddresses::fields($probe);
            if ($probe->linkDefinition instanceof Node) {
                $defined[spl_object_id($probe)] = true;
            }
        }
        $this->fragments = $fragments;
        $this->addresses = $addresses;
        $this->defined = $defined;
    }

    /**
     * @return array<string, string>
     */
    public function address(OpenReference $reference): array
    {
        return $this->addresses[spl_object_id($reference->probe)] ?? [];
    }

    public function href(OpenReference $reference): ?string
    {
        return $this->address($reference)['href'] ?? null;
    }

    public function isDefined(OpenReference $reference): bool
    {
        return isset($this->defined[spl_object_id($reference->probe)]);
    }
}
