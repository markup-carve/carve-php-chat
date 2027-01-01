<?php

declare(strict_types=1);

namespace MarkupCarve\Chat\Test\TestCase;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Chat\ChatPreviewRenderer;
use MarkupCarve\Chat\ChatRenderer;
use MarkupCarve\Chat\ChatResult;
use MarkupCarve\Chat\Fallback;
use MarkupCarve\Chat\FlavorRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-094, C2-H-201: the message, the preview and the HTML write the same snippet copies, also past the budget.
 */
final class SnippetBudgetTest extends TestCase
{
    /**
     * @var string
     */
    private const TEXT_LOSS = 'The snippet was not expanded: the derived text budget is used up.';

    /**
     * @var string
     */
    private const NODE_LOSS = 'The snippet was not expanded: the snippet node limit is reached.';

    private static function chain(int $levels, string $name = 'a', string $text = 'Q', string $between = ''): string
    {
        $source = '{$' . $name . '0}: ' . $text . "\n\n";
        for ($i = 1; $i <= $levels; $i++) {
            $use = '{{ $' . $name . ($i - 1) . ' }}';
            $source .= '{$' . $name . $i . '}: ' . $use . $between . $use . "\n\n";
        }

        return $source;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function documents(): array
    {
        $chain = self::chain(13);
        // 64 copies of 20,000 bytes reach the budget as well, in less time.
        $long = self::chain(6, 'a', 'Q' . str_repeat('x', 20000));

        return [
            '12 levels' => [self::chain(12) . '{{ $a12 }}'],
            '13 levels' => [$chain . '{{ $a13 }}'],
            'many uses on one level' => ['{$a0}: Q' . "\n\n" . '{$a1}: ' . str_repeat('{{ $a0 }}', 5000) . "\n\n" . str_repeat('{{ $a1 }} ', 5)],
            'list' => [$long . '- {{ $a6 }}'],
            'quote' => [$long . '> {{ $a6 }}'],
            'table cell' => [$long . '| {{ $a6 }} | b |'],
            'link text' => [$long . '[{{ $a6 }}](/u)'],
            'two chains' => [$chain . self::chain(13, 'b', 'Z') . '{{ $a13 }} {{ $b13 }}'],
            'definition with attributes' => [$long . "{.c}\n" . '{$w}: {{ $a6 }}' . "\n\n" . 'u {{ $w }}'],
            'references' => [self::chain(6, 'a', '[Q][r]' . str_repeat('x', 20000)) . '{{ $a6 }}' . "\n\n[r]: /u"],
            'note defined before its use' => [$long . '[^n]: {{ $a6 }}' . "\n\n" . 't[^n] {{ $a6 }}'],
            'small snippet after a refused one' => [$long . '{$z}: Z' . "\n\n" . '{{ $a6 }} {{ $z }}'],
        ];
    }

    #[DataProvider('documents')]
    public function testEveryTargetWritesTheCopiesOfTheHtml(string $source): void
    {
        $document = Carve::parse($source);
        $html = Carve::renderWithDiagnostics($document);
        $copies = self::copies($html->html);
        // The HTML reports the budget once, at the first use it refuses.
        $expected = [];
        foreach ($html->diagnostics as $diagnostic) {
            $line = substr_count($source, "\n", 0, (int)$diagnostic->range?->startOffset) + 1;
            $expected[] = [$line, Fallback::Carve, self::TEXT_LOSS];
        }

        self::assertSame(str_contains($copies, '{{'), $expected !== []);
        foreach ((new FlavorRegistry())->ids() as $id) {
            $flavor = (new FlavorRegistry())->get($id);
            $message = (new ChatRenderer($flavor))->renderResult($document);

            self::assertSame($copies, self::copies($message->text), $id);
            self::assertSame($copies, self::copies((new ChatPreviewRenderer($flavor))->render($document)), $id);
            self::assertSame($expected, self::losses($message), $id);
        }
    }

    public function testALossInAnIncludeNamesItsFile(): void
    {
        $part = "Text\n\n" . self::chain(13);
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: $part, id: $request->path));
        $document = Carve::parse('{{ part.crv }}' . "\n\n" . '{{ $a13 }}', new Options(includes: $includes));
        $losses = $this->message($document)->lossesFor('snippet_use');

        self::assertCount(1, $losses);
        self::assertSame(['part.crv', 7], [$losses[0]->file, $losses[0]->sourceLine]);
    }

    public function testACaptionOfAnIncludeWritesItsSnippet(): void
    {
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: '| b | c |', id: $request->path));
        $source = self::chain(13) . '{$c}: {{ $a13 }}' . "\n\n" . '{{ part.crv }}' . "\n" . '^ T {{ $c }}' . "\n";
        $document = Carve::parse($source, new Options(includes: $includes));
        $copies = self::copies(Carve::render($document));

        self::assertStringContainsString('{{ $a1 }}', $copies);
        self::assertSame($copies, self::copies($this->message($document)->text));
    }

    public function testLongAddressesCutTheMessageAndThePreviewAtTheSameUse(): void
    {
        foreach (['[Q][r]' . "\n\n" . '[r]: /' . str_repeat('p', 4000), '[Q][H]' . "\n\n{#" . str_repeat('x', 4000) . "}\n= H"] as $definition) {
            [$text, $target] = explode("\n\n", $definition, 2);
            $document = Carve::parse(self::chain(12, 'a', $text) . '{{ $a12 }}' . "\n\n" . $target);
            $message = $this->message($document);

            self::assertLessThan(1_100_000, strlen($message->text));
            self::assertStringContainsString('{{ $a0 }}', self::copies($message->text));
            self::assertSame(self::copies($message->text), self::copies((new ChatPreviewRenderer((new FlavorRegistry())->get('slack')))->render($document)));
            self::assertSame([[3, Fallback::Carve, self::TEXT_LOSS]], self::losses($message));
        }
    }

    public function testTheNodeLimitIsReportedOnce(): void
    {
        $source = '{$a}: ' . str_repeat('/Q/ ', 10000) . "\n\n" . str_repeat('{{ $a }}' . "\n\n", 5) . str_repeat('word ', 90000);
        $document = Carve::parse($source);
        $message = $this->message($document);

        self::assertSame(['snippet-node-budget'], array_values(array_unique(Carve::renderWithDiagnostics($document)->codes())));
        self::assertSame(self::copies(Carve::render($document)), self::copies($message->text));
        self::assertSame([[9, Fallback::Carve, self::NODE_LOSS]], self::losses($message));
    }

    public function testAFragmentKeepsTheBudget(): void
    {
        $source = self::chain(13) . '{{ $a13 }}';
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: $source, id: $request->path));
        $fragment = TypedSources::internal(Carve::parse('{{ part.crv }}', new Options(includes: $includes)))->children[0] ?? null;
        self::assertInstanceOf(Node::class, $fragment);
        $message = (new ChatRenderer((new FlavorRegistry())->get('slack')))->renderResult($fragment);

        self::assertSame(self::copies(Carve::render($source)), self::copies($message->text));
        self::assertCount(1, $message->lossesFor('snippet_use'));
    }

    private function message(Document $document): ChatResult
    {
        return (new ChatRenderer((new FlavorRegistry())->get('slack')))->renderResult($document);
    }

    /**
     * The copied letters and the refused uses in their order.
     */
    private static function copies(string $output): string
    {
        preg_match_all('/Q|Z|\{\{ \$\w+ \}\}/', $output, $matches);

        return implode(' ', $matches[0]);
    }

    /**
     * @return array<array{int|null, \MarkupCarve\Chat\Fallback, string}>
     */
    private static function losses(ChatResult $result): array
    {
        return array_map(static fn ($loss): array => [$loss->sourceLine, $loss->fallback, $loss->reason], $result->lossesFor('snippet_use'));
    }
}
