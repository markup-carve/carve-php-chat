<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Html\Typed\TypedXrefs;
use MarkupCarve\Carve\Node;

/**
 * The engine's resolved target text for childless cross-reference leaves.
 */
final class XrefLabels
{
    private ?TypedXrefs $targets = null;

    /**
     * @var list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    private array $blocks = [];

    public function __construct(private readonly Document $document)
    {
    }

    public function text(Node $xref): string
    {
        $key = (string)($xref->f['key'] ?? '');
        if (!is_string($xref->f['href'] ?? null)) {
            return '</#' . $key . '>';
        }

        $this->targets ??= $this->build();

        return $this->targets->plain($key) ?? $key;
    }

    private function build(): TypedXrefs
    {
        $view = Carve::renderView($this->document)->tree();
        $this->collect($view);
        $targets = $view->withChildren($this->blocks);

        return new TypedXrefs($targets, new EngineOptions(), new TypedPlainText(false, null));
    }

    private function collect(AstNode $node, int $depth = 0): void
    {
        if ($depth >= ChatRenderer::MAX_RENDER_DEPTH) {
            return;
        }
        if ($node instanceof Heading || $node instanceof FigureGroup) {
            $this->blocks[] = $node;

            return;
        }
        if (
            ($node instanceof Table || $node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote)
            && $node->caption !== null
        ) {
            $this->blocks[] = $node;
        }
        foreach (get_object_vars($node) as $value) {
            if (is_a($value, AstNode::class)) {
                $this->collect($value, $depth + 1);
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    if (is_a($item, AstNode::class)) {
                        $this->collect($item, $depth + 1);
                    }
                }
            }
        }
    }
}
