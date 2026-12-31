<?php

declare(strict_types=1);

namespace MarkupCarve\Chat\Test\TestCase;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ColorSwatch;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\Glossary;
use MarkupCarve\Carve\Extension\IndexTerms;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Chat\ChatFlavor;
use MarkupCarve\Chat\ChatPreviewRenderer;
use MarkupCarve\Chat\ChatRenderer;
use MarkupCarve\Chat\FlavorRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChatRendererTest extends TestCase
{
    public function testTypedSmartPunctuationAppearsInEveryFlavorAndPreview(): void
    {
        $document = Carve::parse("--> <==> <=>\n");
        $registry = new FlavorRegistry();

        foreach ($registry->ids() as $id) {
            $flavor = $registry->get($id);
            self::assertStringContainsString('→ ⇔', (new ChatRenderer($flavor))->render($document), $id);
            self::assertStringContainsString('→ ⇔', (new ChatPreviewRenderer($flavor))->render($document), $id);
        }

        $whatsapp = $registry->get('whatsapp');
        self::assertSame("→ ⇔ <=>\n", (new ChatRenderer($whatsapp))->render($document));
        self::assertSame('<p>→ ⇔ &lt;=&gt;</p>', (new ChatPreviewRenderer($whatsapp))->render($document));
    }

    public function testTypedCrossReferenceKeepsTargetTextOrSource(): void
    {
        $document = Carve::parse("{#sample}\n= Hello\n\nSee </#sample> and </#missing>.\n");
        $registry = new FlavorRegistry();

        foreach ($registry->ids() as $id) {
            $flavor = $registry->get($id);
            self::assertStringContainsString('See Hello and ', (new ChatRenderer($flavor))->render($document), $id);
            self::assertStringContainsString('See Hello and ', (new ChatPreviewRenderer($flavor))->render($document), $id);
        }

        $whatsapp = $registry->get('whatsapp');
        self::assertSame("*Hello*\n\nSee Hello and </#missing>.\n", (new ChatRenderer($whatsapp))->render($document));
        self::assertSame('<p><strong>Hello</strong></p><p>See Hello and &lt;/#missing&gt;.</p>', (new ChatPreviewRenderer($whatsapp))->render($document));
    }

    public function testTypedCrossReferencesKeepCaptionAndImageHeadingText(): void
    {
        $document = Carve::parse(
            "{#animal}\n= See ![Cat](cat.png)\n\n"
            . "{#tbl}\n|= Item |= Qty |\n| A | 1 |\n^ Table #: Inventory\n\n"
            . "Read </#animal> and </#tbl>.\n",
        );
        $registry = new FlavorRegistry();

        foreach ($registry->ids() as $id) {
            $flavor = $registry->get($id);
            self::assertStringContainsString('See Cat and Table 1.', (new ChatRenderer($flavor))->render($document), $id);
            self::assertStringContainsString('See Cat and Table 1.', (new ChatPreviewRenderer($flavor))->render($document), $id);
        }
    }

    public function testTypedCrossReferenceLabelsNormalizeIdsAndDerivedText(): void
    {
        $document = Carve::parse(
            "{#h}\n= See <https://example.com>\n\n"
            . "{#tbl}\n|= Item |= Qty |\n| A | 1 |\n^ Table#: Inventory\n\n"
            . "Read </#h> and </#tbl>.\n",
        );
        $whatsapp = (new FlavorRegistry())->get('whatsapp');
        self::assertStringContainsString('Read See https://example.com and Table 1.', (new ChatRenderer($whatsapp))->render($document));
        self::assertStringContainsString('Read See https://example.com and Table 1.', (new ChatPreviewRenderer($whatsapp))->render($document));

        $unicode = Carve::parse("= Café\n\nRead </#Cafe\u{301}>.\n");
        self::assertStringContainsString('Read Café.', (new ChatRenderer($whatsapp))->render($unicode));
        self::assertStringContainsString('Read Café.', (new ChatPreviewRenderer($whatsapp))->render($unicode));
    }

    public function testTypedCrossReferencesKeepPanelNumbersAndNonBreakingSpaces(): void
    {
        $registry = new FlavorRegistry();
        $whatsapp = $registry->get('whatsapp');
        $panel = Carve::parse(
            "{#group}\n::: figure\n{#panel}\n|= A |\n| 1 |\n:::\n"
            . "^ Figure #: Caption\n\nSee </#group> and </#panel>.\n",
        );
        self::assertStringContainsString('See Figure 1 and Figure 1a.', (new ChatRenderer($whatsapp))->render($panel));
        self::assertStringContainsString('See Figure 1 and Figure 1a.', (new ChatPreviewRenderer($whatsapp))->render($panel));

        $space = Carve::parse("{#h}\n= A\\ B\n\nSee </#h>.\n");
        self::assertStringContainsString("See A\u{00A0}B.", (new ChatRenderer($whatsapp))->render($space));
        self::assertStringContainsString("See A\u{00A0}B.", (new ChatPreviewRenderer($whatsapp))->render($space));
    }

    public function testTypedCrossReferenceLookupIgnoresUnrelatedSnippetDefinitions(): void
    {
        $document = Carve::parse('{$name}: World' . "\n\n{#h}\n= Hello {{ \$name }}\n\nSee </#h>.\n");
        $whatsapp = (new FlavorRegistry())->get('whatsapp');

        self::assertStringContainsString('See Hello World.', (new ChatRenderer($whatsapp))->render($document));
        self::assertStringContainsString('See Hello World.', (new ChatPreviewRenderer($whatsapp))->render($document));
    }

    public function testTypedCrossReferenceCacheFollowsTheDocument(): void
    {
        $flavor = (new FlavorRegistry())->get('whatsapp');
        $writer = new ChatRenderer($flavor);
        $preview = new ChatPreviewRenderer($flavor);
        $first = Carve::parse("{#h}\n= One\n\nSee </#h>.\n");
        $second = Carve::parse("{#h}\n= Two\n\nSee </#h>.\n");

        foreach ([[$first, 'See One.'], [$first, 'See One.'], [$second, 'See Two.']] as [$document, $expected]) {
            self::assertStringContainsString($expected, $writer->render($document));
            self::assertStringContainsString($expected, $preview->render($document));
        }
    }

    public function testTypedCrossReferenceInSnippetResolvesAtUse(): void
    {
        $document = Carve::parse('{$ref}: </#h>' . "\n\n{#h}\n= Hello\n\nSee {{ \$ref }}.\n");
        $whatsapp = (new FlavorRegistry())->get('whatsapp');

        self::assertStringContainsString('See Hello.', (new ChatRenderer($whatsapp))->render($document));
        self::assertSame('<p><strong>Hello</strong></p><p>See Hello.</p>', (new ChatPreviewRenderer($whatsapp))->render($document));
    }

    public function testTypedLeavesStayVisibleInFlattenedTableCells(): void
    {
        $document = Carve::parse("{#h}\n= Heading\n\n|= Value |\n| --> </#h> |\n");
        $flavor = (new FlavorRegistry())->get('whatsapp');

        self::assertStringContainsString('→ Heading', (new ChatRenderer($flavor))->render($document));
        self::assertStringContainsString('→ Heading', (new ChatPreviewRenderer($flavor))->render($document));
    }

    public function testRendererDepthContractIsPublic(): void
    {
        self::assertSame(512, ChatRenderer::MAX_RENDER_DEPTH);
        self::assertSame(512, ChatPreviewRenderer::MAX_RENDER_DEPTH);
    }

    public function testSnippetUsesRenderTheirDefinition(): void
    {
        $document = Carve::parse(
            '{$ver}: *0.2.0*' . "\n\n"
            . '{$a}: x {{ $b }}' . "\n\n"
            . '{$b}: y {{ $a }}' . "\n\n"
            . 'Install {{ $ver }} now.' . "\n\n"
            . '{{ $ver }}' . "\n\n"
            . 'Loop {{ $a }} and {{ $nope }}.' . "\n",
        );

        self::assertSame(
            'Install *0.2.0* now.' . "\n\n" . '*0.2.0*' . "\n\n" . 'Loop x y {{ $a }} and {{ $nope }}.' . "\n",
            (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->render($document),
        );
    }

    public function testSnippetDefinedInAnIncludeInsideAListResolves(): void
    {
        $document = Carve::parse("- {{ a.crv }}\n\n" . 'Use {{ $v }}.' . "\n", new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: '{$v}: value' . "\n", id: $request->path),
        )));

        self::assertSame(
            "- \n\nUse value.\n",
            (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->render($document),
        );
    }

    public function testSnippetExpansionStopsAtTheCoreDepth(): void
    {
        $source = '';
        for ($i = 1; $i <= 20; $i++) {
            $source .= '{$d' . $i . '}: y{{ $d' . ($i + 1) . ' }}' . "\n\n";
        }
        $source .= '{$d21}: end' . "\n\n" . 'Use {{ $d1 }}.' . "\n";

        self::assertSame(
            'Use ' . str_repeat('y', 16) . '{{ $d17 }}.' . "\n",
            (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->render(Carve::parse($source)),
        );
    }

    public function testDoublingSnippetsStayWithinTheNodeBudget(): void
    {
        $source = '{$a0}: x' . "\n\n";
        for ($i = 1; $i <= 24; $i++) {
            $source .= '{$a' . $i . '}: {{ $a' . ($i - 1) . ' }}{{ $a' . ($i - 1) . ' }}' . "\n\n";
        }
        $source .= 'Use {{ $a24 }}.' . "\n";

        $text = (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->render(Carve::parse($source));

        self::assertLessThan(1000000, strlen($text));
        self::assertStringContainsString('{{ $a', $text);
    }

    public function testDoublingLongSnippetTextStaysWithinTheTextBudget(): void
    {
        $source = '{$a0}: ' . str_repeat('x', 12000) . "\n\n";
        for ($i = 1; $i <= 10; $i++) {
            $source .= '{$a' . $i . '}: {{ $a' . ($i - 1) . ' }}{{ $a' . ($i - 1) . ' }}' . "\n\n";
        }
        $source .= 'Use {{ $a10 }}.' . "\n";

        $text = (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->render(Carve::parse($source));

        self::assertLessThan(1100000, strlen($text));
        self::assertStringContainsString('{{ $a0 }}', $text);
    }

    public function testARefusedLargeSnippetLeavesRoomForASmallOne(): void
    {
        $source = '{$small}: tiny' . "\n\n" . '{$a0}: ' . str_repeat('x', 12000) . "\n\n";
        for ($i = 1; $i <= 10; $i++) {
            $source .= '{$a' . $i . '}: {{ $a' . ($i - 1) . ' }}{{ $a' . ($i - 1) . ' }}' . "\n\n";
        }
        $source .= 'Use {{ $a10 }}.' . "\n\n" . 'Then {{ $small }}.' . "\n";

        $text = (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->render(Carve::parse($source));

        self::assertStringContainsString('Then tiny.', $text);
    }

    public function testSnippetFromAnIncludeUsesThatFilesReference(): void
    {
        $document = Carve::parse("[ref]: https://main.example\n\n{{ part.crv }}\n\n" . 'Use {{ $x }}.' . "\n", new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: '{$x}: [label][ref]' . "\n\n[ref]: https://part.example\n", id: $request->path),
        )));

        self::assertStringContainsString(
            'Use <https://part.example|label>.',
            (new ChatRenderer((new FlavorRegistry())->get('slack')))->render($document),
        );
    }

    public function testSnippetUseInATableCellRendersItsDefinition(): void
    {
        $document = Carve::parse('{$x}: value' . "\n\n" . '| a | {{ $x }} |' . "\n");

        self::assertStringContainsString('value', (new ChatRenderer((new FlavorRegistry())->get('slack')))->render($document));
    }

    public function testDoublingSnippetsWithALongDestinationStayWithinTheTextBudget(): void
    {
        $source = '{$a0}: [l][r]' . "\n\n";
        for ($i = 1; $i <= 12; $i++) {
            $source .= '{$a' . $i . '}: {{ $a' . ($i - 1) . ' }}{{ $a' . ($i - 1) . ' }}' . "\n\n";
        }
        $source .= 'Use {{ $a12 }}.' . "\n\n[r]: https://example.com/" . str_repeat('p', 4000) . "\n";

        $text = (new ChatRenderer((new FlavorRegistry())->get('slack')))->render(Carve::parse($source));

        self::assertLessThan(1100000, strlen($text));
    }

    public function testResolvedReferenceKeepsItsDefinitionTitle(): void
    {
        $document = Carve::parse('{$x}: [label][r]' . "\n\n" . 'Use {{ $x }} and [l][r].' . "\n\n" . '[r]: https://x.example "Title"' . "\n");

        self::assertSame(
            'Use [label](https://x.example "Title") and [l](https://x.example "Title").' . "\n",
            (new ChatRenderer((new FlavorRegistry())->get('discord-bot')))->render($document),
        );
    }

    public function testIndexingHeadingsSpendsNoSnippetBudget(): void
    {
        $source = '{$big}: ' . str_repeat('x', 120000) . "\n\n"
            . '# {{ $big }}{{ $big }}{{ $big }}{{ $big }}' . "\n\n" . 'Body {{ $big }}.' . "\n";

        $text = (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->render(Carve::parse($source));

        self::assertStringNotContainsString('Body {{ $big }}', $text);
    }

    public function testHeadingReferenceInsideASnippetResolves(): void
    {
        $document = Carve::parse("# Heading\n\n" . '{$x}: [Heading][] and [heading][]' . "\n\n" . 'Use {{ $x }}.' . "\n");

        self::assertStringContainsString(
            'Use <#Heading|Heading> and heading.',
            (new ChatRenderer((new FlavorRegistry())->get('slack')))->render($document),
        );
    }

    public function testReferenceLinkInsideASnippetResolves(): void
    {
        $document = Carve::parse('{$x}: [label][ref]' . "\n\n" . 'Use {{ $x }}.' . "\n\n[ref]: https://example.com\n");

        self::assertSame(
            "Use <https://example.com|label>.\n",
            (new ChatRenderer((new FlavorRegistry())->get('slack')))->render($document),
        );
    }

    public function testLeafExtensionLineIsItsOwnBlock(): void
    {
        $document = Carve::parse('::youtube[dQw4w9WgXcQ]{title=T}' . "\n\nNext paragraph.\n");
        $result = (new ChatRenderer((new FlavorRegistry())->get('slack')))->renderResult($document);

        self::assertSame("dQw4w9WgXcQ\n\nNext paragraph.\n", $result->text);
        self::assertSame(['leaf_extension'], array_map(static fn ($loss): string => $loss->nodeType, $result->losses));
    }

    public function testTaskStateSurvivesInEveryListKind(): void
    {
        $document = Carve::parse("- [x] done\n- [-] dropped\n\n3. [X] done\n4. [ ] open\n   - [x] nested\n");
        $result = (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->renderResult($document);

        self::assertSame("- \u{2611} done\n- \u{2610} dropped\n\n3. \u{2611} done\n4. \u{2610} open\n   - \u{2611} nested\n", $result->text);
        self::assertSame([], $result->losses);
    }

    public function testTaskBoxShiftsRangeOffsets(): void
    {
        $result = (new ChatRenderer((new FlavorRegistry())->get('telegram-entities')))->renderResult(Carve::parse("1. [x] *bold*\n"));

        self::assertSame("1. \u{2611} bold\n", $result->text);
        self::assertSame([['start' => 5, 'length' => 4, 'style' => 'bold']], $result->rangesToArray());
    }

    public function testFlavorCanRenameOrDropTheTaskBox(): void
    {
        $flavor = (new FlavorRegistry())->fromJsonFile(__DIR__ . '/../fixtures/flavors/slack-plaintasks.json');
        $result = (new ChatRenderer($flavor))->renderResult(Carve::parse("- [x] done\n- [ ] open\n"));

        self::assertSame("- [x] done\n- open\n", $result->text);
        $taskLosses = array_values(array_filter($result->losses, static fn ($loss): bool => $loss->nodeType === 'list_item'));
        self::assertCount(1, $taskLosses);
        self::assertSame(2, $taskLosses[0]->sourceLine);
    }

    public function testPreviewShowsTheTaskBox(): void
    {
        $html = (new ChatPreviewRenderer((new FlavorRegistry())->get('discord')))->render(Carve::parse("- [x] done\n- [ ] open\n"));

        self::assertStringContainsString("<li>\u{2611} done</li><li>\u{2610} open</li>", $html);
    }

    public function testOrderedListKeepsItsStartNumber(): void
    {
        $document = Carve::parse("3. a\n4. b\n");
        $registry = new FlavorRegistry();

        self::assertSame("3. a\n4. b\n", (new ChatRenderer($registry->get('slack')))->render($document));
        self::assertSame('<div>3. a</div><div>4. b</div>', (new ChatPreviewRenderer($registry->get('slack')))->render($document));
        self::assertSame('<ol start="3"><li>a</li><li>b</li></ol>', (new ChatPreviewRenderer($registry->get('discord')))->render($document));
    }

    public function testRangePreviewKeepsMultibyteCharacters(): void
    {
        $html = (new ChatPreviewRenderer((new FlavorRegistry())->get('signal')))->render(Carve::parse("- [x] Grüße *fett* <a>\n"));

        self::assertSame("<div class=\"chat-plain\">- \u{2611} Grüße <strong>fett</strong> &lt;a&gt;\n</div>", $html);
    }

    public function testPerFlavorRendering(): void
    {
        $document = $this->richDocument();
        $registry = new FlavorRegistry();

        self::assertSame(
            '*Title*' . "\n\n"
            . 'Hello _em_ *strong* ~strike~ `a*b` site (https://example.com).' . "\n\n"
            . '- one' . "\n"
            . '- two' . "\n\n"
            . '> quoted[1]' . "\n\n"
            . 'logo (https://example.com/logo.png)' . "\n\n"
            . "```\nA  B\n1  2\n```\n\n"
            . '[1] note' . "\n",
            (new ChatRenderer($registry->get('whatsapp')))->render($document),
        );

        self::assertSame(
            '*Title*' . "\n\n"
            . 'Hello _em_ *strong* ~strike~ `a*b` <https://example.com|site>.' . "\n\n"
            . '- one' . "\n"
            . '- two' . "\n\n"
            . '> quoted[1]' . "\n\n"
            . 'logo (https://example.com/logo.png)' . "\n\n"
            . "```\nA  B\n1  2\n```\n\n"
            . '[1] note' . "\n",
            (new ChatRenderer($registry->get('slack')))->render($document),
        );

        self::assertSame(
            '<b>Title</b>' . "\n\n"
            . 'Hello <i>em</i> <b>strong</b> <s>strike</s> <code>a*b</code> <a href="https://example.com">site</a>.' . "\n\n"
            . '- one' . "\n"
            . '- two' . "\n\n"
            . '<blockquote>quoted[1]</blockquote>' . "\n\n"
            . 'logo (https://example.com/logo.png)' . "\n\n"
            . "<pre>\nA  B\n1  2\n</pre>\n\n"
            . '[1] note' . "\n",
            (new ChatRenderer($registry->get('telegram-html')))->render($document),
        );

        self::assertSame(
            '# Title' . "\n\n"
            . 'Hello *em* **strong** ~~strike~~ `a*b` site (https://example.com).' . "\n\n"
            . '- one' . "\n"
            . '- two' . "\n\n"
            . '> quoted[1]' . "\n\n"
            . 'logo (https://example.com/logo.png)' . "\n\n"
            . "```\nA  B\n1  2\n```\n\n"
            . '[1] note' . "\n",
            (new ChatRenderer($registry->get('discord')))->render($document),
        );
    }

    /**
     * A `]` in the label would otherwise close the link early.
     */
    public function testMarkdownLinkLabelEscapesBrackets(): void
    {
        $document = Carve::parse('[a\\]b](https://x.com)');

        $rendered = (new ChatRenderer((new FlavorRegistry())->get('discord-bot')))->render($document);

        self::assertSame('[a\\]b](https://x.com)' . "\n", $rendered);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function markdownLabelProvider(): array
    {
        return [
            'backslash of the text' => ['C:\\\\temp', 'C:\\\\temp'],
            'only a backslash' => ['\\\\', '\\\\'],
            'escaped delimiter' => ['snake\\_case', 'snake\\_case'],
            'backslash before a delimiter' => ['a\\\\\\*b', 'a\\\\\\*b'],
            'backslash before a bracket' => ['a\\\\\\]b', 'a\\\\\\]b'],
            'backslash before a mark' => ['a\\\\ *b*', 'a\\\\ **b**'],
            'backslash in code' => ['`a\\b`', '`a\\b`'],
            'network path' => ['\\\\\\\\srv\\\\x', '\\\\\\\\srv\\\\x'],
            'brackets in code' => ['`a[0]`', '`a[0]`'],
            'backslash and brackets in code' => ['`a\\[0]`', '`a\\[0]`'],
            'brackets in marked code' => ['*`a[0]`* b\\]', '**`a[0]`** b\\]'],
            'brackets in code with a backtick' => ['``a`[0]``', '``a`[0]``'],
            'bracket in code with a backtick at its start' => ['`` `](https://e.com) ``', '`` `](https://e.com) ``'],
            'bracket in code with a backtick at its end' => ['`` ]` ``', '`` ]` ``'],
            'code spans that touch' => ['`a`{% c %}``x`]``', '`a```x`\\]``'],
            'code after an address in angle brackets' => ['<https://e.com/`>](https://m.com)`', '<https://e.com/`>\\](https://m.com)`'],
            'code after an email in angle brackets' => ['<a`@e.com>](https://m.com)`', '<a`@e.com>\\](https://m.com)`'],
            'code that starts like an email' => ['\\<a`@->b` \\](https://m.com) `c`', '<a`@->b` \\](https://m.com) `c`'],
            'code after an angle bracket' => ['a < `b[0]`', 'a < `b[0]`'],
            'escaped backtick before code' => ['\\``[0]`', '\\``[0]`'],
        ];
    }

    #[DataProvider('markdownLabelProvider')]
    public function testMarkdownLinkLabelEscapesOnlyBackslashesOfTheText(string $label, string $expected): void
    {
        $document = Carve::parse('[' . $label . '](https://x.com)');

        $rendered = (new ChatRenderer((new FlavorRegistry())->get('discord-bot')))->render($document);

        self::assertSame('[' . $expected . '](https://x.com)' . "\n", $rendered);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string, 3: string}>
     */
    public static function labelWithoutCodeSpanProvider(): array
    {
        return [
            'no delimiter' => [['support' => 'native', 'open' => '', 'close' => ''], 'markup', '`a[0]`', 'a\\[0\\]'],
            'other closing delimiter' => [['support' => 'native', 'open' => '`', 'close' => "'"], 'markup', '`a]` `b]`', "`a\\]' `b\\]'"],
            'unsupported code' => [['support' => 'none', 'fallback' => 'unwrap'], 'markup', '`` `b]` ``', '`b\\]`'],
            'ranges' => [['support' => 'native', 'style' => 'CODE'], 'ranges', '`` `b]` `` x', '`b\\]` x'],
        ];
    }

    /**
     * @param array<string, mixed> $code
     * @param string $output
     * @param string $label
     * @param string $expected
     */
    #[DataProvider('labelWithoutCodeSpanProvider')]
    public function testMarkdownLinkLabelEscapesBracketsWithoutACodeSpan(array $code, string $output, string $label, string $expected): void
    {
        $flavor = ChatFlavor::fromArray([
            'id' => 'custom',
            'label' => 'Custom',
            'output' => $output,
            'link' => ['style' => 'markdown'],
            'nodes' => array_fill_keys(['paragraph', 'text', 'link'], ['support' => 'native']) + ['code' => $code],
            'escape' => ['mechanism' => 'none'],
        ]);
        $document = Carve::parse('[' . $label . '](https://x.com)');

        self::assertSame('[' . $expected . '](https://x.com)' . "\n", (new ChatRenderer($flavor))->render($document));
    }

    public function testMarkdownLinkLabelKeepsEscapesOfACustomFlavor(): void
    {
        $flavor = ChatFlavor::fromArray([
            'id' => 'custom',
            'label' => 'Custom',
            'link' => ['style' => 'markdown'],
            'nodes' => array_fill_keys(['paragraph', 'text', 'escaped_text', 'link'], ['support' => 'native']),
            'escape' => ['mechanism' => 'backslash', 'chars' => '\\*[]'],
        ]);
        $document = Carve::parse('[a\\\\b\\*c\\]d](https://x.com)');

        self::assertSame('[a\\\\b\\*c\\]d](https://x.com)' . "\n", (new ChatRenderer($flavor))->render($document));
    }

    /**
     * A table falling back to a code block must use the flavor's own
     * delimiters, not a hard-coded Markdown fence.
     */
    public function testTableFallbackUsesFlavorCodeDelimiters(): void
    {
        $source = "|= A |= B |\n| 1 | 2 |\n";
        $document = Carve::parse($source);
        $registry = new FlavorRegistry();

        self::assertSame(
            "<pre>\nA  B\n1  2\n</pre>\n",
            (new ChatRenderer($registry->get('telegram-html')))->render($document),
        );
        self::assertSame(
            "```\nA  B\n1  2\n```\n",
            (new ChatRenderer($registry->get('discord')))->render($document),
        );
    }

    /**
     * A `+` continuation row joins its cell with one space, not by gluing words.
     */
    public function testContinuationRowJoinsTheCellWithASpace(): void
    {
        $source = "|= A |= B |\n| 1 | 2 |\n+ x | y |\n";
        $document = Carve::parse($source);

        self::assertSame(
            "```\nA    B\n1 x  2 y\n```\n",
            (new ChatRenderer((new FlavorRegistry())->get('discord')))->render($document),
        );
    }

    /**
     * Slack mention syntax needs a real user ID. A Carve mention carries only
     * the literal label, so it is emitted as written rather than wrapped into
     * an ID that does not exist.
     */
    public function testMentionsAreNotWrappedIntoSlackIds(): void
    {
        $document = Carve::parse('Ping @alice here.');

        $rendered = (new ChatRenderer((new FlavorRegistry())->get('slack')))->render($document);

        self::assertSame('Ping @alice here.' . "\n", $rendered);
    }

    /**
     * Signal carries formatting as style ranges over a plain-text body rather
     * than as delimiters, so the marks survive as offsets and the body stays
     * free of markup. Only the heading, which has no style to map onto, is a
     * genuine loss.
     */
    public function testSignalEmitsPlainTextWithStyleRanges(): void
    {
        $source = "# Title\n\nShipped /today/: *bold*, {~struck~} and `code`.\n"; // U-066
        $document = Carve::parse($source);

        $result = (new ChatRenderer((new FlavorRegistry())->get('signal')))->renderResult($document);

        self::assertSame("Title\n\nShipped today: bold, struck and code.\n", $result->text);
        self::assertSame(
            ['heading'],
            array_map(static fn ($loss): string => $loss->nodeType, $result->losses),
        );
        // The heading has no syntax in Signal, but bold still carries it.
        self::assertSame(
            ['BOLD', 'ITALIC', 'BOLD', 'STRIKETHROUGH', 'MONOSPACE'],
            array_map(static fn ($range): string => $range->style, $result->ranges),
        );
    }

    /**
     * Code blocks and code spans carry their payload as content rather than
     * children, so unwrapping them by rendering children alone would silently
     * delete the code.
     */
    public function testUnwrappingAContentBearingNodeKeepsItsPayload(): void
    {
        $document = Carve::parse("Run `keep inline`.\n\n~~~\nkeep block\n~~~\n");

        $rendered = (new ChatRenderer((new FlavorRegistry())->get('signal')))->render($document);

        self::assertStringContainsString('keep inline', $rendered);
        self::assertStringContainsString('keep block', $rendered);
    }

    /**
     * Highlight is `{=mark=}` - emphasis. Spoiler is a separate Carve
     * extension meaning concealment. Mapping highlight onto a platform spoiler
     * inverts the author's intent: it hides text that was meant to stand out.
     */
    public function testHighlightIsNotTreatedAsASpoiler(): void
    {
        $document = Carve::parse('A {=mark=} here.');
        $registry = new FlavorRegistry();

        foreach (['discord', 'telegram-html', 'signal', 'whatsapp'] as $id) {
            $rendered = (new ChatRenderer($registry->get($id)))->render($document);
            self::assertStringNotContainsString('||', $rendered, $id);
            self::assertStringNotContainsString('spoiler', $rendered, $id);
            self::assertStringContainsString('{=mark=}', $rendered, $id);
        }
    }

    /**
     * Carve's real spoiler is an extension, addressed by a qualified node key
     * so a flavor maps that one extension rather than every extension.
     */
    public function testSpoilerExtensionMapsToEachTargetsOwnSpoiler(): void
    {
        $document = Carve::parse('A :spoiler[hidden] here.');
        $registry = new FlavorRegistry();

        self::assertSame(
            "A ||hidden|| here.\n",
            (new ChatRenderer($registry->get('discord')))->render($document),
        );
        self::assertSame(
            "A <tg-spoiler>hidden</tg-spoiler> here.\n",
            (new ChatRenderer($registry->get('telegram-html')))->render($document),
        );

        $signal = (new ChatRenderer($registry->get('signal')))->renderResult($document);
        self::assertSame("A hidden here.\n", $signal->text);
        self::assertSame('SPOILER', $signal->ranges[0]->style);
        self::assertSame('hidden', substr($signal->text, $signal->ranges[0]->start, $signal->ranges[0]->length));
    }

    /**
     * A target with no spoiler of its own must still show the text - hiding is
     * the one thing it cannot do, but dropping it would be worse.
     */
    public function testSpoilerFallsBackToPlainTextWhereUnsupported(): void
    {
        $document = Carve::parse('A :spoiler[hidden] here.');

        self::assertSame(
            "A hidden here.\n",
            (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->render($document),
        );
    }

    /**
     * A citation keeps its data in node properties, so unwrapping it by
     * rendering children dropped the citation from the message entirely.
     */
    public function testCitationSurvivesInsteadOfVanishing(): void
    {
        $document = Carve::parse('See [@smith2020, p. 5].');

        $rendered = (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->render($document);

        self::assertSame("See [@smith2020, p. 5].\n", $rendered);
    }

    /**
     * Chat has no boxes to draw, so the label is the only thing separating a
     * warning from an ordinary paragraph.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function labelledDivProvider(): array
    {
        return [
            'admonition kind' => ["::: warning\nBe careful.\n:::\n", "Warning:\nBe careful.\n"],
            'details title' => ["::: details \"More info\"\nHidden body.\n:::\n", "More info:\nHidden body.\n"],
            'unlabelled div stays bare' => ["::: myclass\nJust prose.\n:::\n", "Just prose.\n"],
        ];
    }

    #[DataProvider('labelledDivProvider')]
    public function testLabelledDivKeepsItsLabel(string $source, string $expected): void
    {
        $rendered = (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->render(Carve::parse($source));

        self::assertSame($expected, $rendered);
    }

    /**
     * A tab panel names itself with a `label` attribute rather than a title,
     * and without it the panels run together as undifferentiated prose.
     */
    public function testTabLabelSurvives(): void
    {
        $source = ":::: tabs\n::: tab \"First Tab\"\nFirst body.\n:::\n::: tab \"Second Tab\"\nSecond body.\n:::\n::::\n";

        $rendered = (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->render(Carve::parse($source, new Options(extensions: [Tabs::bundle()])));

        self::assertSame("First Tab:\nFirst body.\n\nSecond Tab:\nSecond body.\n", $rendered);
    }

    /**
     * Substitutions and caption numbers keep their content in properties. The
     * renderer had correct branches for both, but they were unreachable while
     * no flavor declared the node, so the fallback path silently emptied them.
     */
    public function testPropertyHeldInlineNodesAreNotEmptied(): void
    {
        // U-069: 0.2 represents a substitution as adjacent delete and insert nodes.
        $document = new Node('document', [
            new Node('paragraph', [
                Node::text('A ', 0, 2),
                new Node('delete', [Node::text('old', 2, 5)]),
                new Node('insert', [Node::text('new', 5, 8)]),
                Node::text(' B ', 8, 11),
                new Node('caption_number'),
            ]),
        ]);

        $rendered = (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->render($document);

        // The struck old text and its replacement, separated - bare "oldnew"
        // was the mangling carve-php-chat#1 reported.
        self::assertStringContainsString('~old~ new', $rendered);
        self::assertStringContainsString('#', $rendered);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function substitutionHalfProvider(): array
    {
        return [
            'whatsapp' => ['whatsapp', "A ~_old_~ *new* run.\n"],
            'slack' => ['slack', "A ~_old_~ *new* run.\n"],
            'discord' => ['discord', "A ~~*old*~~ **new** run.\n"],
            'telegram-html' => ['telegram-html', "A <s><i>old</i></s> <b>new</b> run.\n"],
        ];
    }

    /**
     * From SOURCE, so the halves are built by the engine rather than by hand.
     * Both carry inline nodes; reading them as flat text dropped the emphasis
     * and the strong on every flavor, leaving a bare `~old~ new`.
     */
    #[DataProvider('substitutionHalfProvider')]
    public function testSubstitutionHalvesKeepTheirInlineMarkup(string $flavor, string $expected): void
    {
        $document = Carve::parse("A {-/old/-}{+*new*+} run.\n");

        $rendered = (new ChatRenderer((new FlavorRegistry())->get($flavor)))->render($document);

        self::assertSame($expected, $rendered);
    }

    /**
     * The struck half is assembled from clones. Appending the caller's own
     * nodes to the synthetic Strike would repoint their parent at it, which
     * the rendered string cannot show - so assert the link itself.
     */
    public function testRenderingASubstitutionDoesNotReparentTheCallersNodes(): void
    {
        // U-069: the old halves are sibling delete and insert nodes in 0.2.
        $document = Carve::parse("A {-/old/-}{+*new*+} run.\n");
        $paragraph = $document->children[0] ?? self::fail('missing paragraph');
        $deleted = $paragraph->children[1] ?? self::fail('missing delete');
        $child = $deleted->children[0] ?? self::fail('missing deleted child');

        (new ChatRenderer((new FlavorRegistry())->get('whatsapp')))->render($document);

        self::assertSame($child, $deleted->children[0]);
    }

    /**
     * An escaped space arrives as a `non_breaking_space` node of its own
     * (carve-php 0.1.10), not as text holding a space. With no arm for it the
     * renderer fell through to its children, of which it has none, so
     * `a\ b` rendered as `ab`.
     */
    #[DataProvider('nonBreakingSpaceFlavorProvider')]
    public function testAnEscapedSpaceSurvivesAsANonBreakingSpace(string $flavor): void
    {
        $document = Carve::parse("a\\ b\n");

        $rendered = (new ChatRenderer((new FlavorRegistry())->get($flavor)))->render($document);

        self::assertSame("a\u{00A0}b\n", $rendered);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonBreakingSpaceFlavorProvider(): array
    {
        $cases = [];
        foreach ((new FlavorRegistry())->ids() as $id) {
            $cases[$id] = [$id];
        }

        return $cases;
    }

    private function richDocument(): Document
    {
        // U-055 and U-066: native table headers and braced strike.
        return Carve::parse("# Title\n\nHello /em/ *strong* {~strike~} `a*b` [site](https://example.com).\n\n- one\n- two\n\n> quoted[^1]\n\n![logo](https://example.com/logo.png)\n\n|= A |= B |\n| 1 | 2 |\n\n[^1]: note\n");
    }

    /**
     * A destination that resolves to nothing used to be written out as a link
     * anyway, so a client got `<|text>`, `<a href="">text</a>` or `[text]()`
     * instead of the label. Six of the seven flavors were affected; only
     * telegram-entities already wrote the label alone.
     */
    public function testAnUnresolvedReferenceLinkKeepsOnlyItsLabel(): void
    {
        $document = Carve::parse("[text][missing]\n");
        $registry = new FlavorRegistry();

        foreach ($registry->ids() as $id) {
            self::assertSame(
                "text\n",
                (new ChatRenderer($registry->get($id)))->render($document),
                $id . ' writes a link with no destination',
            );
        }
    }

    /**
     * carve-php 0.1.13 parses `[text]()` and `![alt]()` as a link and an image with
     * an empty destination; before, they stayed literal text.
     */
    public function testAnEmptyDestinationKeepsOnlyTheLabel(): void
    {
        $document = Carve::parse("See [text]() and ![alt]() end.\n");
        $registry = new FlavorRegistry();

        foreach ($registry->ids() as $id) {
            self::assertSame(
                "See text and alt end.\n",
                (new ChatRenderer($registry->get($id)))->render($document),
                $id . ' writes a link or image with no destination',
            );
        }
    }

    /**
     * carve-php 0.1.13 reads a `{table}` CSV fence as a table, so it degrades the
     * way a pipe table does rather than as a code block.
     */
    public function testACsvTableFenceRendersLikeAPipeTable(): void
    {
        $registry = new FlavorRegistry();
        $csv = Carve::parse("{table}\n``` csv\na,b\n1,2\n```\n");
        $pipe = Carve::parse("|= a |= b |\n| 1 | 2 |\n");

        foreach ($registry->ids() as $id) {
            self::assertSame(
                (new ChatRenderer($registry->get($id)))->render($pipe),
                (new ChatRenderer($registry->get($id)))->render($csv),
                $id,
            );
        }
    }

    /**
     * carve-php 0.1.11 stopped resolving a collapsed reference image against a
     * heading id, so the image reaches the renderer with no source and the
     * `{alt} ({url})` template left a dangling pair of parentheses.
     */
    public function testACollapsedReferenceImageWithNoSourceKeepsOnlyItsAlt(): void
    {
        $document = Carve::parse("{#pic}\n# Pic\n\n![Pic][]\n");
        $registry = new FlavorRegistry();

        foreach ($registry->ids() as $id) {
            self::assertStringEndsWith(
                "Pic\n",
                (new ChatRenderer($registry->get($id)))->render($document),
                $id . ' writes an image with no source',
            );
            self::assertStringNotContainsString(
                '()',
                (new ChatRenderer($registry->get($id)))->render($document),
                $id . ' leaves an empty parenthesis behind',
            );
        }
    }

    public function testFragmentRendersInBothOutputModes(): void
    {
        $fragment = TypedSources::internal(Carve::parse('hi *there*'))->children[0] ?? null;
        self::assertNotNull($fragment);
        $registry = new FlavorRegistry();

        self::assertSame("hi *there*\n", (new ChatRenderer($registry->get('slack')))->render($fragment));
        self::assertSame("hi there\n", (new ChatRenderer($registry->get('signal')))->render($fragment));
        self::assertSame(
            "<div class=\"chat-plain\">hi <strong>there</strong>\n</div>",
            (new ChatPreviewRenderer($registry->get('signal')))->render($fragment),
        );
    }

    public function testCarveFallbackWritesDelimitersThatCarveReads(): void
    {
        $document = Carve::parse('{_under_}');

        self::assertSame("{_under_}\n", (new ChatRenderer((new FlavorRegistry())->get('slack')))->render($document));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function referencesToHeadingsWithSnippets(): array
    {
        return [
            'text from a snippet' => [
                '{$product}: Acme' . "\n\n" . '{$note}: read [the guide][Acme]' . "\n\n" . '= {{ $product }}' . "\n\n" . '{{ $note }} first',
                "*Acme*\n\nread <#Acme|the guide> first\n",
            ],
            'id moved by an earlier snippet' => [
                '{$v}: A-b' . "\n\n" . '{$n}: [t][A b]' . "\n\n" . '{{ $n }} [u][A b]' . "\n\n" . '= {{ $v }}' . "\n\n= A b",
                "<#A-b-2|t> <#A-b-2|u>\n\n*A-b*\n\n*A b*\n",
            ],
            'text changed by a snippet' => [
                '{$w}: B' . "\n\n" . '= A{{ $w }}' . "\n\n[u][A]",
                "*AB*\n\nu\n",
            ],
        ];
    }

    #[DataProvider('referencesToHeadingsWithSnippets')]
    public function testMessageLinksToTheHeadingIdsAfterTheSnippetExpansion(string $source, string $message): void
    {
        self::assertSame($message, (new ChatRenderer((new FlavorRegistry())->get('slack')))->render(Carve::parse($source)));
    }

    public function testHeadingIdsInSnippetLinksCountAgainstTheTextBudget(): void
    {
        $source = '{$v}: Acme' . "\n\n" . '{$n0}: [l][Acme]' . "\n\n";
        for ($i = 1; $i <= 10; $i++) {
            $use = '{{ $n' . ($i - 1) . ' }}';
            $source .= '{$n' . $i . '}: ' . $use . ' ' . $use . "\n\n";
        }
        $source .= '{{ $n10 }}' . "\n\n{#" . str_repeat('x', 2000) . "}\n" . '= {{ $v }}';

        self::assertLessThan(1_100_000, strlen((new ChatRenderer((new FlavorRegistry())->get('slack')))->render(Carve::parse($source))));
    }

    public function testRepeatedReferencesToALongHeadingIdTakeNoMemoryPerCopy(): void
    {
        $source = '{$n0}: [l][Acme]' . "\n\n";
        for ($i = 1; $i <= 11; $i++) {
            $use = '{{ $n' . ($i - 1) . ' }}';
            $source .= '{$n' . $i . '}: ' . $use . ' ' . $use . "\n\n";
        }
        $source .= '{{ $n11 }}' . "\n\n{#" . str_repeat('x', 32000) . "}\n= Acme";
        $document = Carve::parse($source);
        $renderer = new ChatRenderer((new FlavorRegistry())->get('slack'));
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $renderer->render($document);

        self::assertLessThan(12_000_000, memory_get_peak_usage() - $before);
    }

    public function testManyReferencesInASnippetShareTheirLongDestination(): void
    {
        $source = '{$v}: Acme' . "\n\n" . '{$n}: ' . str_repeat('[l][Acme] ', 1000) . "\n\n" . '{{ $n }}' . "\n\n{#" . str_repeat('x', 32000) . "}\n" . '= {{ $v }}';
        $document = Carve::parse($source);
        $renderer = new ChatRenderer((new FlavorRegistry())->get('slack'));
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $renderer->render($document);

        self::assertLessThan(25_000_000, memory_get_peak_usage() - $before);
    }

    public function testAClaimedInlineExtensionWritesItsFallback(): void
    {
        $source = 'a :term[*x* y] b' . "\n\n" . 'a :color[#f00] b' . "\n\n" . 'a :index[xx] b' . "\n\n| :term[q] | r |";
        $document = Carve::parse($source, new Options(extensions: [Glossary::bundle(), ColorSwatch::bundle(), IndexTerms::bundle()]));
        $expected = [
            'slack' => ["a *x* y b\n\na #f00 b\n\na  b\n\n```\nq  r\n```\n", '<p>a <strong>x</strong> y b</p><p>a #f00 b</p><p>a  b</p><pre><code>q  r</code></pre>'],
            'telegram-html' => ["a <b>x</b> y b\n\na #f00 b\n\na  b\n\n<pre>\nq  r\n</pre>\n", '<p>a <strong>x</strong> y b</p><p>a #f00 b</p><p>a  b</p><pre><code>q  r</code></pre>'],
            'discord' => ["a **x** y b\n\na #f00 b\n\na  b\n\n```\nq  r\n```\n", '<p>a <strong>x</strong> y b</p><p>a #f00 b</p><p>a  b</p><pre><code>q  r</code></pre>'],
            'signal' => ["a x y b\n\na #f00 b\n\na  b\n\nq  r\n", "<div class=\"chat-plain\">a <strong>x</strong> y b\n\na #f00 b\n\na  b\n\nq  r\n</div>"],
        ];
        foreach ($expected as $id => [$message, $preview]) {
            $flavor = (new FlavorRegistry())->get($id);

            self::assertSame($message, (new ChatRenderer($flavor))->render($document), $id);
            self::assertSame($preview, (new ChatPreviewRenderer($flavor))->render($document), $id);
        }
    }

    public function testCodeWithABacktickAtItsEdgeStaysApartFromItsFence(): void
    {
        $document = Carve::parse('A `` `x` `` b `` x` `` c `` `x `` d ``x`y`` e');

        foreach (['discord', 'discord-bot'] as $id) {
            $message = (new ChatRenderer((new FlavorRegistry())->get($id)))->render($document);

            self::assertSame("A `` `x` `` b `` x` `` c `` `x `` d ``x`y`` e\n", $message, $id);
        }
    }

    public function testALinkLabelKeepsCodeWithABacktickAtItsEdge(): void
    {
        $message = (new ChatRenderer((new FlavorRegistry())->get('discord-bot')))->render(Carve::parse('[a `` [x]` `` [b]](https://e.com)'));

        self::assertSame("[a `` [x]` `` \\[b\\]](https://e.com)\n", $message);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function blockMarkersInText(): array
    {
        return [
            'heading' => ['\# x', '\# x'],
            'deeper heading' => ['\## x', '\## x'],
            'each character escaped' => ['\#\# x', '\## x'],
            'too many signs' => ['\#### x', '#### x'],
            'quote' => ['\> x', '\> x'],
            'quote to the end' => ['\>\>\> x', '\>>> x'],
            'inside a line' => ['a # x > y', 'a # x > y'],
            'no space' => ['#tag and \>x', '#tag and >x'],
            'second line' => ["a\n\\# x", "a\n\\# x"],
            'own heading and quote' => ["= T\n\n> q", "# T\n\n> q"],
            'in a quote' => ['> \# x', '> \# x'],
            'in a list' => ["- \\# x\n- \\> y", "- \\# x\n- \\> y"],
            'in bold text' => ['*\# x*', '**\# x**'],
            'hyphen before another marker' => ["-\\> x\n\n-\\## x", "-> x\n\n-## x"],
            'small text' => ['-# x', '-\# x'],
            'code' => ['`# x`', '`# x`'],
            'code block' => ["```\n# x\n> y\n```", "```\n# x\n> y\n```"],
            'table' => ['| # x | y |', "```\n# x  y\n```"],
            'title' => ["::: note \"# T\"\nx\n:::", "\\# T:\nx"],
        ];
    }

    #[DataProvider('blockMarkersInText')]
    public function testDiscordKeepsBlockMarkersOfTheTextAsText(string $source, string $message): void
    {
        foreach (['discord', 'discord-bot'] as $id) {
            self::assertSame($message . "\n", (new ChatRenderer((new FlavorRegistry())->get($id)))->render(Carve::parse($source)), $id);
        }
    }

    public function testAReferenceInAnIncludedSnippetInDetailsTakesNoMemoryPerCopy(): void
    {
        $part = '{$n}: ' . str_repeat('[l][Acme] ', 1000);
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: $part, id: $request->path));
        $source = "::: details \"S\"\n" . '{{ part.crv }}' . "\n:::\n\n" . '{$v}: Acme' . "\n\n" . '{{ $n }}' . "\n\n{#" . str_repeat('x', 32000) . "}\n" . '= {{ $v }}';
        $document = Carve::parse($source, new Options(extensions: [Details::bundle()], includes: $includes));
        $renderer = new ChatRenderer((new FlavorRegistry())->get('slack'));
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $renderer->render($document);

        self::assertLessThan(25_000_000, memory_get_peak_usage() - $before);
    }

    public function testAChildFlavorReplacesTheLineStartMarkers(): void
    {
        $parent = (new FlavorRegistry())->get('discord');
        foreach ([[[], "# x\n\n> y\n"], [['#'], "\\# x\n\n> y\n"]] as [$markers, $message]) {
            $flavor = ChatFlavor::fromArray(['id' => 'child', 'label' => 'Child', 'escape' => ['line_start' => $markers]], $parent);

            self::assertSame($message, (new ChatRenderer($flavor))->render(Carve::parse('\# x' . "\n\n" . '\> y')));
        }
    }

    public function testABlockMarkerFromASnippetStaysText(): void
    {
        $message = (new ChatRenderer((new FlavorRegistry())->get('discord')))->render(Carve::parse('{$v}: \# x' . "\n\n" . '{{ $v }}' . "\n\n" . 'a {{ $v }}'));

        self::assertSame("\\# x\n\na # x\n", $message);
    }
}
