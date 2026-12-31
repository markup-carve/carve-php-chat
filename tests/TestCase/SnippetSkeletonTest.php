<?php

declare(strict_types=1);

namespace MarkupCarve\Chat\Test\TestCase;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Expander;
use MarkupCarve\Chat\SnippetSkeleton;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SnippetSkeletonTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function documents(): array
    {
        $doubling = static function (string $first, int $levels): string {
            $source = '{$n0}: ' . $first . "\n\n";
            for ($i = 1; $i <= $levels; $i++) {
                $use = '{{ $n' . ($i - 1) . ' }}';
                $source .= '{$n' . $i . '}: ' . $use . ' ' . $use . "\n\n";
            }

            return $source;
        };
        $notes = "\n\n[^a]: = Acme\n\n[^b]: = Acme\n\n" . '    {{ $n0 }}' . "\n\n[^c]: = Acme";

        return [
            'text and notes' => [$doubling('x [^b]', 2) . '{{ $n2 }} [^a]' . "\n\n" . '= H {{ $n1 }}' . $notes],
            'inline note' => ['{$r}: [^c]' . "\n\n" . $doubling('^[x {{ $r }}]', 2) . '{{ $n2 }} [^b] [^a]' . $notes],
            'id in a snippet' => ['{$n}: [x]{#Acme}' . "\n\n" . '= {{ $n }}' . "\n\n= Acme"],
            'cycle' => ['{$a}: x {{ $b }}' . "\n\n" . '{$b}: y {{ $a }}' . "\n\n" . '= {{ $a }}' . "\n\n" . '= {{ $b }}'],
            'text budget' => [$doubling('x', 11) . '{$v}: Acme' . "\n\n" . str_repeat('{{ $n11 }}' . "\n\n" . '= {{ $v }}' . "\n\n", 8)],
            'depth' => [$doubling('x', 0) . implode("\n\n", array_map(static fn (int $i): string => '{$d' . $i . '}: ' . $i . ' {{ $d' . ($i + 1) . ' }}', range(0, 20))) . "\n\n" . '= {{ $d0 }}' . "\n\n" . '= {{ $d9 }}'],
        ];
    }

    #[DataProvider('documents')]
    public function testHeadingIdsAreThoseOfTheWholeExpansion(string $source): void
    {
        $tree = TypedSources::internal(Carve::parse($source));
        $whole = Extensions::copy($tree);
        Expander::expand($whole, false, (new EngineOptions())->semanticKeys);
        $skeleton = Extensions::copy($tree);
        SnippetSkeleton::expand($skeleton);

        self::assertNotSame([], $this->ids($whole));
        self::assertSame($this->ids($whole), $this->ids($skeleton));
    }

    /**
     * @return array<string|null>
     */
    private function ids(Node $tree): array
    {
        Resolver::resolve($tree, null, new EngineOptions());
        $ids = [];
        $pending = [$tree];
        while ($pending !== []) {
            $node = array_shift($pending);
            if ($node->kind === NodeType::Heading) {
                $ids[] = Resolver::idOf($node);
            }
            array_unshift($pending, ...Walk::allKids($node));
        }

        return $ids;
    }
}
