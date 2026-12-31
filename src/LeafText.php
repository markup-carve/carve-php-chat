<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use Closure;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Html\Typed\TypedIncludeText;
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
     * The children of a node; an inline extension without any shows its fallback.
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public static function children(Node $node): array
    {
        $children = $node->children ?? [];

        return $children === [] && $node->type === 'inline_extension' ? $node->fallbackNodes() : $children;
    }

    /**
     * Each base with its annotation in parentheses, both given by `$text`.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \Closure(array<mixed>): string $text
     */
    public static function ruby(Node $node, Closure $text): string
    {
        $out = '';
        foreach ($node->f['pairs'] ?? [] as $pair) {
            if ($pair instanceof Node) {
                $out .= $text($pair->f['base'] ?? []) . '(' . $text($pair->f['annotation'] ?? []) . ')';
            }
        }

        return $out;
    }

    /**
     * The label above the body of a div, an admonition or a directive, or '' without one; `$text` gives a title.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \Closure(array<mixed>): string $text
     */
    public static function label(Node $node, Closure $text): string
    {
        $title = $node->f['title'] ?? null;
        $label = is_array($title) ? $text($title) : (string)($node->f['label'] ?? $node->f['kind'] ?? '');
        $attrs = $node->f['attrs'] ?? null;
        if ($label === '' && $attrs instanceof Attrs) {
            $label = (string)($attrs->get('title') ?? $attrs->get('label') ?? '');
        }
        if ($label === '' && is_array($attrs)) {
            $label = (string)($attrs['title'] ?? $attrs['label'] ?? '');
        }

        return ucfirst($label);
    }

    /**
     * The title and the body of each panel of a tabs extension, or null for another extension.
     *
     * @return array<array{title: array<mixed>, body: array<mixed>}>|null
     */
    public static function tabs(Node $node): ?array
    {
        if (($node->f['name'] ?? '') !== 'carve.tabs') {
            return null;
        }
        $tabs = [];
        foreach ($node->f['slots']['tabs'] ?? [] as $tab) {
            if ($tab instanceof Node) {
                $tabs[] = ['title' => $tab->f['slots']['title'] ?? [], 'body' => $tab->f['slots']['body'] ?? []];
            }
        }

        return $tabs;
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

        return (new TypedIncludeText())->text($include);
    }
}
