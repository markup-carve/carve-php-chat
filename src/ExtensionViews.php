<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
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
            $slots = self::headings(self::slotNodes($node));
            $fallback = self::headings($node->fallbackNodes());
            if (count($slots) === count($fallback)) {
                foreach ($slots as $index => $heading) {
                    self::shareId($heading, $fallback[$index]);
                }
            }
        }
        foreach (Walk::allKids($node) as $kid) {
            self::shareIds($kid);
        }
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
            array_push($headings, ...self::headings(self::isExtension($node) && $node->slots() !== [] ? self::slotNodes($node) : Walk::allKids($node)));
        }

        return $headings;
    }
}
