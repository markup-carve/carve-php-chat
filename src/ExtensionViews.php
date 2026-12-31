<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Walk;

/**
 * An extension holds its content twice, in its slots and in its fallback, and the parse resolves only one of them.
 *
 * @internal
 */
final class ExtensionViews
{
    public static function isExtension(Node $node): bool
    {
        return $node->kind === NodeType::BlockExtension || $node->kind === NodeType::InlineExtension;
    }

    /**
     * Gives the headings of both views of each extension the ids that the parse gave to one.
     */
    public static function shareIds(Node $node): void
    {
        if (self::isExtension($node)) {
            $slots = self::byText(self::headings(self::slotNodes($node)));
            foreach (self::byText(self::headings($node->fallbackNodes())) as $text => $headings) {
                foreach ($headings as $index => $heading) {
                    if (isset($slots[$text][$index])) {
                        self::shareId($slots[$text][$index], $heading);
                    }
                }
            }
        }
        foreach (Walk::allKids($node) as $kid) {
            self::shareIds($kid);
        }
    }

    /**
     * An extension can order its views differently or leave a heading out, so only headings with the same text match.
     *
     * @param array<\MarkupCarve\Carve\Node> $headings
     *
     * @return array<string, array<int, \MarkupCarve\Carve\Node>>
     */
    private static function byText(array $headings): array
    {
        $byText = [];
        foreach ($headings as $heading) {
            $byText['=' . PlainText::of($heading->children ?? [])][] = $heading;
        }

        return $byText;
    }

    private static function shareId(Node $one, Node $other): void
    {
        $id = Resolver::idOf($one) ?? Resolver::idOf($other);
        if ($id === null) {
            return;
        }
        foreach ([$one, $other] as $heading) {
            if (Resolver::idOf($heading) === null) {
                $heading->f['generatedId'] = $id;
            }
        }
    }

    /**
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function slotNodes(Node $extension): array
    {
        $fallback = [];
        foreach ($extension->fallbackNodes() as $node) {
            $fallback[spl_object_id($node)] = true;
        }

        return array_filter(Walk::allKids($extension), static fn (Node $kid): bool => !isset($fallback[spl_object_id($kid)]));
    }

    /**
     * The headings below the nodes, once each: of an extension only those in its slots.
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     *
     * @return array<int, \MarkupCarve\Carve\Node>
     */
    private static function headings(array $nodes): array
    {
        $headings = [];
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::Heading) {
                $headings[] = $node;
            }
            array_push($headings, ...self::headings(self::isExtension($node) && $node->fallbackNodes() !== [] ? self::slotNodes($node) : Walk::allKids($node)));
        }

        return $headings;
    }
}
