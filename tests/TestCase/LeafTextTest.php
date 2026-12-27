<?php

declare(strict_types=1);

namespace MarkupCarve\Chat\Test\TestCase;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Chat\ChatPreviewRenderer;
use MarkupCarve\Chat\ChatRenderer;
use MarkupCarve\Chat\FlavorRegistry;
use MarkupCarve\Chat\OutputMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LeafTextTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function leaves(): array
    {
        return [
            'autolink' => ['A <https://e.org/x>.', 'A https://e.org/x.'],
            'email autolink' => ['A <a@b.org>.', 'A a@b.org.'],
            'math' => ['A $`x`.', 'A x.'],
            'abbreviation' => ["An API.\n\n*[API]: Application interface", 'An API.'],
            'tag' => ['#topic', '#topic'],
            'mention, symbol and no-break space' => ['@joe :smile: a\\ b', "@joe :smile: a\u{00A0}b"],
        ];
    }

    #[DataProvider('leaves')]
    public function testLeafKeepsItsTextInEveryFlavor(string $source, string $expected): void
    {
        $registry = new FlavorRegistry();
        $document = Carve::parse($source);

        foreach ($registry->ids() as $id) {
            $flavor = $registry->get($id);
            self::assertSame($expected . "\n", (new ChatRenderer($flavor))->render($document), $id);
            if ($flavor->output() === OutputMode::Markup) {
                self::assertSame('<p>' . $expected . '</p>', (new ChatPreviewRenderer($flavor))->render($document), $id);
            }
        }
    }

    public function testAutolinkAddressIsNotDelimiterEscaped(): void
    {
        $document = Carve::parse('<https://e.org/a_b_c>');

        self::assertSame("https://e.org/a_b_c\n", (new ChatRenderer((new FlavorRegistry())->get('discord')))->render($document));
    }

    public function testRubyKeepsBaseAndAnnotation(): void
    {
        $document = Carve::importDocument('<p>Learn <ruby>漢<rt>kan</rt></ruby> today.</p>')->tree;
        $flavor = (new FlavorRegistry())->get('slack');

        self::assertSame("Learn 漢(kan) today.\n", (new ChatRenderer($flavor))->render($document));
        self::assertSame('<p>Learn 漢(kan) today.</p>', (new ChatPreviewRenderer($flavor))->render($document));
    }

    public function testTableCellsKeepLeavesAndStayAligned(): void
    {
        $document = Carve::parse("|= L |= R |\n| @amy | #fruit |\n| 2\\ kg | $`x` |\n| ![alt](https://a.org/i.png) | <a@b.org> |\n| é | 漢 |\n");
        $flavor = (new FlavorRegistry())->get('slack');
        $table = "L     R\n@amy  #fruit\n2\u{00A0}kg  x\nalt   a@b.org\né     漢";

        self::assertSame("```\n" . $table . "\n```\n", (new ChatRenderer($flavor))->render($document));
        self::assertSame('<pre><code>' . $table . '</code></pre>', (new ChatPreviewRenderer($flavor))->render($document));
    }

    public function testUnexpandedIncludeStaysAsItsDirective(): void
    {
        $failing = new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(failure: IncludeFailure::NotFound),
        ));
        $flavor = (new FlavorRegistry())->get('slack');

        foreach ([null, $failing] as $options) {
            $document = Carve::parse("before\n\n{{ missing.crv @shift:1 }}\n\nafter", $options);
            $result = (new ChatRenderer($flavor))->renderResult($document);

            self::assertSame("before\n\n{{ missing.crv @shift:1 }}\n\nafter\n", $result->text);
            self::assertSame(3, $result->lossesFor('include')[0]->sourceLine);
            self::assertSame(
                '<p>before</p><p>{{ missing.crv @shift:1 }}</p><p>after</p>',
                (new ChatPreviewRenderer($flavor))->render($document),
            );
        }
    }

    public function testDirectiveIsKeptWhateverStandsAroundIt(): void
    {
        $flavor = (new FlavorRegistry())->get('slack');
        $sources = [
            '{{ "$note" }}' => '{{ $note }}',
            "{#example}\n{{ missing.crv }}" => '{{ missing.crv }}',
            "{{ x.crv @code }}\n^ cap" => '{{ x.crv @code }}',
        ];

        foreach ($sources as $source => $directive) {
            $document = Carve::parse($source);

            self::assertStringStartsWith($directive . "\n", (new ChatRenderer($flavor))->render($document));
            self::assertStringContainsString($directive, (new ChatPreviewRenderer($flavor))->render($document));
        }
    }

    public function testEmptyExpandedIncludeWritesNothing(): void
    {
        $document = Carve::parse("a\n\n{{ e.crv }}\n\nb", new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: '', id: $request->path),
        )));

        $result = (new ChatRenderer((new FlavorRegistry())->get('slack')))->renderResult($document);

        self::assertSame("a\n\nb\n", $result->text);
        self::assertSame([], $result->losses);
    }
}
