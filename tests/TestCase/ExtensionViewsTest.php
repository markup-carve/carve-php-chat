<?php

declare(strict_types=1);

namespace MarkupCarve\Chat\Test\TestCase;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use MarkupCarve\Chat\ExtensionViews;
use PHPUnit\Framework\TestCase;

final class ExtensionViewsTest extends TestCase
{
    public function testViewsInAnotherOrderShareTheIdsOfTheSameTexts(): void
    {
        $fallback = [$this->heading('Note'), $this->heading('Main'), $this->heading('Main'), $this->heading('More')];
        $extension = Node::of(NodeType::BlockExtension);
        $extension->f = [
            'slots' => ['main' => [$this->heading('Main', 'a'), $this->heading('Main', 'b')], 'aside' => [$this->heading('Note', 'c')]],
            'fallback' => $fallback,
        ];
        ExtensionViews::shareIds(Node::of(NodeType::Document, [$extension]));

        self::assertSame(['c', 'a', 'b', null], array_map(static fn (Node $heading): mixed => $heading->f['generatedId'] ?? null, $fallback));
    }

    public function testANestedExtensionWithoutSlotsCountsItsHeadingsOnce(): void
    {
        $box = Node::of(NodeType::BlockExtension, [$this->heading('A', 'a')]);
        $box->f = ['fallback' => [$this->heading('A', 'a')]];
        $lowered = [Node::of(NodeType::Div, [$this->heading('A')]), $this->heading('A')];
        $extension = Node::of(NodeType::BlockExtension);
        $extension->f = ['slots' => ['body' => [$box, $this->heading('A', 'a-2')]], 'fallback' => $lowered];
        ExtensionViews::shareIds($extension);

        self::assertSame('a', $lowered[0]->children[0]->f['generatedId'] ?? null);
        self::assertSame('a-2', $lowered[1]->f['generatedId'] ?? null);
    }

    private function heading(string $text, ?string $id = null): Node
    {
        $heading = Node::of(NodeType::Heading, [Node::text($text, -1, -1)]);
        $heading->f = ['level' => 1] + ($id === null ? [] : ['generatedId' => $id]);

        return $heading;
    }
}
