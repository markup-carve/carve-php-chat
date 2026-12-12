<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Html\Typed\TypedXrefs;
use MarkupCarve\Carve\Node;

/**
 * The engine's resolved target text for childless cross-reference leaves.
 */
final class XrefLabels
{
    private TypedXrefs $targets;

    public function __construct(Document $document)
    {
        $this->targets = new TypedXrefs($document, new EngineOptions(), new TypedPlainText(false, null));
    }

    public function text(Node $xref): string
    {
        $key = (string)($xref->f['key'] ?? '');
        if (!is_string($xref->f['href'] ?? null)) {
            return '</#' . $key . '>';
        }

        return $this->targets->plain($key) ?? $key;
    }
}
