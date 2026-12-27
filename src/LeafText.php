<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use Closure;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;

/**
 * The visible text of nodes that hold it in fields instead of children, unescaped.
 *
 * @internal
 */
final class LeafText
{
    /**
     * C2-H-143, with a symbol and a citation as typed. Null for a node that is not such a leaf.
     */
    public static function of(Node $node): ?string
    {
        $text = match ($node->type) {
            'autolink' => $node->f['text'] ?? $node->f['href'] ?? '',
            'math', 'literal_inline' => $node->f['value'] ?? '',
            'abbreviation' => $node->f['key'] ?? '',
            'image' => $node->f['alt'] ?? '',
            'mention' => '@' . ($node->f['target'] ?? ''),
            'tag' => '#' . ($node->f['name'] ?? ''),
            'symbol' => ':' . ($node->f['name'] ?? '') . ':',
            'citation_group' => $node->f['raw'] ?? '',
            'non_breaking_space' => "\u{00A0}",
            default => null,
        };

        return is_string($text) ? $text : null;
    }

    /**
     * Each base with its annotation in parentheses, both written by `$render`.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \Closure(array<mixed>): string $render
     */
    public static function ruby(Node $node, Closure $render): string
    {
        $out = '';
        foreach ($node->f['pairs'] ?? [] as $pair) {
            if ($pair instanceof Node) {
                $out .= $render($pair->f['base'] ?? []) . '(' . $render($pair->f['annotation'] ?? []) . ')';
            }
        }

        return $out;
    }

    /**
     * C2-N-070: the directive of an include that was not expanded, or null for an expanded one.
     */
    public static function unexpandedInclude(Node $node): ?string
    {
        if ($node->type !== 'include' || $node->children !== null) {
            return null;
        }
        $include = TypedTree::fromEncoded((new TreeEncoder())->encode($node, null));
        if (!$include instanceof IncludeNode) {
            return null;
        }

        // A caption stands on the lines below the directive.
        return explode("\n", Carve::write(new Document([$include])), 2)[0];
    }
}
