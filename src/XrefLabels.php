<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Node;

/**
 * Text labels for typed cross-references, whose nodes have no children.
 */
final class XrefLabels
{
    /**
     * @var array<string, string>
     */
    private array $headings = [];

    public function __construct(Node $document)
    {
        $this->scan($document);
    }

    public function text(Node $xref): string
    {
        $key = (string)($xref->f['key'] ?? '');
        if (!is_string($xref->f['href'] ?? null)) {
            return '</#' . $key . '>';
        }

        return $this->headings[$key] ?? $key;
    }

    private function scan(Node $node, int $depth = 0): void
    {
        if ($depth >= ChatRenderer::MAX_RENDER_DEPTH) {
            return;
        }
        if ($node->type === 'heading') {
            $attrs = $node->f['attrs'] ?? null;
            $id = $attrs instanceof Attrs ? $attrs->id : null;
            $id ??= $node->f['generatedId'] ?? null;
            if (is_string($id) && $id !== '') {
                $this->headings[$id] ??= trim($this->plain($node, $depth));
            }
        }
        foreach ($node->children ?? [] as $child) {
            $this->scan($child, $depth + 1);
        }
    }

    private function plain(Node $node, int $depth): string
    {
        if ($depth >= ChatRenderer::MAX_RENDER_DEPTH) {
            return '';
        }
        if ($node->type === 'smart_punctuation') {
            return (string)($node->f['glyph'] ?? '');
        }
        if ($node->type === 'soft_break' || $node->type === 'hard_break') {
            return ' ';
        }
        $text = (string)($node->f['value'] ?? '');
        foreach ($node->children ?? [] as $child) {
            $text .= $this->plain($child, $depth + 1);
        }

        return $text;
    }
}
