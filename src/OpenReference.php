<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Node;

/**
 * A reference whose address the expansion of the snippets can change.
 *
 * @internal
 */
final class OpenReference
{
    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Node $probe The node that the resolver reads for it.
     * @param bool $isDefined Whether it stands in a snippet definition.
     * @param bool $isInExtension Whether it stands in an extension, where the parse resolves only one of the views.
     */
    public function __construct(
        public readonly Node $node,
        public readonly Node $probe,
        public readonly bool $isDefined,
        public readonly bool $isInExtension,
    ) {
    }

    public function parsedHref(): ?string
    {
        $href = $this->node->f['href'] ?? null;

        return is_string($href) ? $href : null;
    }
}
