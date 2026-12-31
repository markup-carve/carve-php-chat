<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Resolver;

/**
 * What one run of the resolver gave the headings and references of a tree. It keeps no node of the tree.
 *
 * @internal
 */
final class ResolvedAddresses
{
    /**
     * @param array<int, string> $fragments The fragment of each heading with an id, by its place.
     * @param array<int, array<string, string>> $addresses The address fields of each reference, by its place.
     * @param array<int, true> $defined The places of the references that a link definition resolved.
     */
    private function __construct(
        public readonly array $fragments,
        public readonly array $addresses,
        public readonly array $defined,
    ) {
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Node> $nodes The headings and references by their place.
     */
    public static function of(array $nodes): self
    {
        $fragments = $addresses = $defined = [];
        foreach ($nodes as $place => $node) {
            if ($node->kind === NodeType::Heading) {
                $id = Resolver::idOf($node);
                if ($id !== null) {
                    $fragments[$place] = '#' . $id;
                }

                continue;
            }
            $addresses[$place] = ReferenceAddresses::fields($node);
            if ($node->linkDefinition instanceof Node) {
                $defined[$place] = true;
            }
        }

        return new self($fragments, $addresses, $defined);
    }
}
