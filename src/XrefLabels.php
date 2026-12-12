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
    private array $labels = [];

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

        return $this->labels[$key] ?? $key;
    }

    private function scan(Node $node, int $depth = 0): void
    {
        if ($depth >= ChatRenderer::MAX_RENDER_DEPTH) {
            return;
        }
        $attrs = $node->f['attrs'] ?? null;
        $id = $attrs instanceof Attrs ? $attrs->id : null;
        if ($node->type === 'heading') {
            $id ??= $node->f['generatedId'] ?? null;
            if (is_string($id) && $id !== '') {
                $this->labels[$id] ??= trim($this->plain($node, $depth));
            }
        } elseif (is_string($id) && $id !== '') {
            $caption = $node->f['caption'] ?? null;
            if ($caption instanceof Node) {
                $label = $this->captionLabel($caption, $depth);
                if ($label !== null) {
                    $this->labels[$id] ??= $label;
                }
            }
        }
        foreach ($node->children ?? [] as $child) {
            $this->scan($child, $depth + 1);
        }
    }

    private function captionLabel(Node $caption, int $depth): ?string
    {
        foreach ($caption->children ?? [] as $block) {
            $prefix = '';
            foreach ($block->children ?? [] as $inline) {
                if ($inline->type === 'caption_number') {
                    return trim($prefix . (string)($inline->f['n'] ?? ''));
                }
                $prefix .= $this->plain($inline, $depth + 1);
            }
        }

        return null;
    }

    private function plain(Node $node, int $depth): string
    {
        if ($depth >= ChatRenderer::MAX_RENDER_DEPTH) {
            return '';
        }
        if ($node->type === 'smart_punctuation') {
            return (string)($node->f['glyph'] ?? '');
        }
        if ($node->type === 'image') {
            return (string)($node->f['alt'] ?? '');
        }
        if ($node->type === 'mention') {
            return '@' . (string)($node->f['target'] ?? $node->f['name'] ?? '');
        }
        if ($node->type === 'tag') {
            return '#' . (string)($node->f['name'] ?? '');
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
