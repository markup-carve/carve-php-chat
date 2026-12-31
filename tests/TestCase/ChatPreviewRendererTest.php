<?php

declare(strict_types=1);

namespace MarkupCarve\Chat\Test\TestCase;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Chat\ChatFlavor;
use MarkupCarve\Chat\ChatPreviewRenderer;
use MarkupCarve\Chat\ChatRenderer;
use MarkupCarve\Chat\FlavorRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WeakReference;

final class ChatPreviewRendererTest extends TestCase
{
    public function testUnknownSnippetUseStaysLiteralInPreview(): void
    {
        $document = Carve::parse("Use {{ \$missing }}.\n");
        $flavor = (new FlavorRegistry())->get('whatsapp');

        self::assertSame('<p>Use {{ $missing }}.</p>', (new ChatPreviewRenderer($flavor))->render($document));
    }

    public function testInternalFragmentStillRendersItsChildren(): void
    {
        $text = new Node('text');
        $text->f['value'] = 'hi';
        $paragraph = new Node('paragraph', [$text]);
        $flavor = (new FlavorRegistry())->get('whatsapp');

        self::assertSame('hi', (new ChatPreviewRenderer($flavor))->render($paragraph));
    }

    public function testSnippetUseInTableCellExpandsWithoutDefinitionLeak(): void
    {
        $document = Carve::parse('{$x}: Hello' . "\n\n|= Value |\n| {{ \$x }} |\n");
        $flavor = (new FlavorRegistry())->get('whatsapp');

        self::assertSame("<pre><code>Value\nHello</code></pre>", (new ChatPreviewRenderer($flavor))->render($document));
    }

    public function testPreviewResolvesSnippetLinksWithoutChangingLaterMessage(): void
    {
        $document = Carve::parse('{$x}: [label][ref]' . "\n\nUse {{ \$x }}.\n\n[ref]: https://example.com\n");
        $flavor = (new FlavorRegistry())->get('slack');
        $message = new ChatRenderer($flavor);
        $preview = new ChatPreviewRenderer($flavor);

        self::assertSame("Use <https://example.com|label>.\n", $message->render($document));
        self::assertSame('<p>Use <a href="https://example.com" rel="nofollow noopener" target="_blank">label</a>.</p>', $preview->render($document));
        self::assertSame("Use <https://example.com|label>.\n", $message->render($document));
        self::assertSame('<p>Use <a href="https://example.com" rel="nofollow noopener" target="_blank">label</a>.</p>', $preview->render($document));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function fieldContent(): array
    {
        return [
            'kind of an admonition' => ["::: warning\nStop\n:::", '<p>Warning:</p><p>Stop</p>'],
            'title of an admonition' => ["::: note \"T /em/ <\"\nx\n:::", '<p>T em &lt;:</p><p>x</p>'],
            'title of a div' => ["{title=\"T\"}\n:::\nx\n:::", '<p>T:</p><p>x</p>'],
            'div without a title' => [":::\nx\n:::", '<p>x</p>'],
            'admonition in a quote' => ["> ::: tip\n> x\n> :::", '<blockquote><p>Tip:</p><p>x</p></blockquote>'],
            'footnote' => ["Note[^x].\n\n[^x]: Hi", '<p>Note[1].</p><p>[1] Hi</p>'],
            'footnote of two paragraphs' => ["Note[^x].\n\n[^x]: Hi\n\n    there", '<p>Note[1].</p><p>[1] Hi</p><p>there</p>'],
            'footnote that starts with a quote' => ["Note[^x].\n\n[^x]: > a", '<p>Note[1].</p><p>[1]</p><blockquote><p>a</p></blockquote>'],
            'definitions out of order' => ["A[^x] B[^y] C[^x].\n\n[^y]: two\n\n[^x]: one", '<p>A[1] B[2] C[1].</p><p>[1] one</p><p>[2] two</p>'],
            'inline note' => ['A ^[*one*]', '<p>A [1]</p><p>[1] <strong>one</strong></p>'],
            'comment in an inline note' => ["A ^[one\n%% hidden\ntwo] end", '<p>A [1] end</p><p>[1] one<br>two</p>'],
            'note inside a note' => ["A[^x].\n\n[^x]: one[^y]\n\n[^y]: two", '<p>A[1].</p><p>[1] one[2]</p><p>[2] two</p>'],
            'captioned image in a note' => ["A[^x]\n\n[^x]: ![alt](https://a.org)\n    ^ Cap", '<p>A[1]</p><p>[1] alt (https://a.org)</p><p>Cap</p>'],
            'unused definition' => ["a\n\n[^unused]: Secret", '<p>a</p>'],
            'missing definition' => ['Note[^<].', '<p>Note[^&lt;].</p>'],
            'table cell' => ["| a[^x] | b ^[two] |\n\n[^x]: one", '<pre><code>a[1]  b [2]</code></pre><p>[1] one</p><p>[2] two</p>'],
            'title before body' => ["::: note \"T[^a]\"\nB[^b]\n:::\n\n[^b]: two\n\n[^a]: one", '<p>T[1]:</p><p>B[2]</p><p>[1] one</p><p>[2] two</p>'],
            'snippet copy' => ['{$s}: S[^y]' . "\n\n" . 'A[^x] {{ $s }}.' . "\n\n[^x]: one\n\n[^y]: two", '<p>A[1] S[2].</p><p>[1] one</p><p>[2] two</p>'],
        ];
    }

    #[DataProvider('fieldContent')]
    public function testPreviewShowsLabelsAndNotesOfTheMessage(string $source, string $expected): void
    {
        $registry = new FlavorRegistry();

        foreach (['whatsapp', 'slack'] as $id) {
            self::assertSame($expected, (new ChatPreviewRenderer($registry->get($id)))->render(Carve::parse($source)), $id);
        }
    }

    public function testPreviewShowsThePanelsOfExtensions(): void
    {
        $tabs = ":::: tabs\n::: tab \"First\"\n{=red=}\n:::\n::: tab \"Second\"\nnext[^n]\n:::\n::::\n\n[^n]: Hi\n";
        $details = "::: details \"More\"\nx\n:::\n";
        $document = Carve::parse($tabs . "\n" . $details, new Options(extensions: [Tabs::bundle(), Details::bundle()]));

        self::assertSame(
            '<p>First:</p><p>red</p><p>Second:</p><p>next[1]</p><p><strong>More</strong></p><p>x</p><p>[1] Hi</p>',
            (new ChatPreviewRenderer((new FlavorRegistry())->get('slack')))->render($document),
        );
    }

    public function testNotesOfIncludedFilesKeepTheirOwnScope(): void
    {
        $files = [
            'a.crv' => "A[^n]\n\n" . '{$s}: S[^n]' . "\n\n[^n]: apples",
            'b.crv' => "B[^n]\n\n" . '{{ $s }}' . "\n\n" . '- {{ $s }}' . "\n\n| {{ \$s }} |\n\n[^n]: bananas",
        ];
        $document = Carve::parse("{{ a.crv }}\n\n{{ b.crv }}\n\nMain[^n].", new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: $files[$request->path], id: $request->path),
        )));
        $flavor = (new FlavorRegistry())->get('slack');

        self::assertSame("A[1]\n\nB[2]\n\nS[1]\n\n- S[1]\n\n```\nS[1]\n```\n\nMain[^n].\n\n[1] apples\n[2] bananas\n", (new ChatRenderer($flavor))->render($document));
        self::assertSame(
            '<p>A[1]</p><p>B[2]</p><p>S[1]</p><div>- S[1]</div><pre><code>S[1]</code></pre><p>Main[^n].</p><p>[1] apples</p><p>[2] bananas</p>',
            (new ChatPreviewRenderer($flavor))->render($document),
        );
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function customEntries(): array
    {
        $drop = ['support' => 'none', 'fallback' => 'drop'];
        $note = "A[^x] ^[in]\n\n[^x]: one";

        return [
            'dropped markers' => [['footnote_ref' => $drop, 'inline_footnote' => $drop], $note, '<p>A </p>'],
            'marker in a template' => [['footnote_ref' => ['support' => 'none', 'fallback' => 'inline', 'template' => '(see {content})']], $note, '<p>A(see [1]) [2]</p><p>[1] one</p><p>[2] in</p>'],
            'native definition' => [['footnote' => ['support' => 'native']], $note, '<p>A[x] [1]</p><p>[x]: one</p><p>[1] in</p>'],
            'inline note in place' => [['inline_footnote' => ['support' => 'native']], $note, '<p>A[1] in</p><p>[1] one</p>'],
            'no label under another fallback' => [['admonition' => ['support' => 'none', 'fallback' => 'carve']], "::: tip\nx\n:::", '<p>x</p>'],
            'dropped block with a note' => [['admonition' => $drop], "::: tip\nfoo[^a]\n:::\n\nbar[^b]\n\n[^a]: one\n\n[^b]: two", '<p>bar[1]</p><p>[1] two</p>'],
            'mark in the appendix' => [['strong' => ['support' => 'none', 'fallback' => 'appendix']], "*A* B[^x].\n\n[^x]: note", '<p> B[2].</p><p>[1] A</p><p>[2] note</p>'],
            'items of a list' => [['list' => ['support' => 'native'], 'list_item' => $drop], "1. one\n2. two", '<ol><li>one</li><li>two</li></ol>'],
            'deletion with an insertion' => [['delete' => $drop, 'insert' => $drop], 'x {-old-}{+new+} y {-gone-}', '<p>x oldnew y </p>'],
            'block in the appendix' => [['block_quote' => ['support' => 'none', 'fallback' => 'appendix']], "> - a\n\nB", '<p>B</p><p>[1]</p><div>- a</div>'],
            'label in a quote without markup' => [['block_quote' => ['support' => 'none', 'fallback' => 'unwrap']], "> a\n>\n> ::: tip\n> x\n> :::", '<div>&gt; a</div><div>&gt; <p>Tip:</p><p>x</p></div>'],
        ];
    }

    /**
     * @param array<string, mixed> $nodes
     * @param string $source
     * @param string $expected
     */
    #[DataProvider('customEntries')]
    public function testPreviewFollowsTheFlavorEntryOfNotesAndLabels(array $nodes, string $source, string $expected): void
    {
        $flavor = ChatFlavor::fromArray(['id' => 'custom', 'nodes' => $nodes], (new FlavorRegistry())->get('slack'));

        self::assertSame($expected, (new ChatPreviewRenderer($flavor))->render(Carve::parse($source)));
    }

    public function testPreviewReleasesTheTree(): void
    {
        $renderer = new ChatPreviewRenderer((new FlavorRegistry())->get('slack'));
        $text = new Node('text');
        $text->f['value'] = 'hi';
        $paragraph = new Node('paragraph', [$text]);
        $tree = WeakReference::create($paragraph);

        self::assertSame('hi', $renderer->render($paragraph));
        unset($paragraph);
        gc_collect_cycles();

        self::assertNull($tree->get());
    }

    public function testInternalAdmonitionFragmentKeepsItsLabel(): void
    {
        $text = new Node('text');
        $text->f['value'] = 'hi';
        $admonition = new Node('admonition', [new Node('paragraph', [$text])]);
        $admonition->f['kind'] = 'note';

        self::assertSame('<p>Note:</p><p>hi</p>', (new ChatPreviewRenderer((new FlavorRegistry())->get('slack')))->render($admonition));
    }

    /**
     * The same mark is styled where the target supports it and bare where it
     * does not - which is the whole point of showing a preview per flavor.
     */
    public function testMarksAreStyledOnlyWhereTheFlavorSupportsThem(): void
    {
        // U-065: underline needs braces in 0.2.
        $document = Carve::parse('Shipped {_under_} and *bold*.');
        $registry = new FlavorRegistry();

        // Discord has underline; WhatsApp has no underline at all.
        self::assertSame(
            '<p>Shipped <u>under</u> and <strong>bold</strong>.</p>',
            (new ChatPreviewRenderer($registry->get('discord')))->render($document),
        );
        self::assertSame(
            '<p>Shipped under and <strong>bold</strong>.</p>',
            (new ChatPreviewRenderer($registry->get('whatsapp')))->render($document),
        );
    }

    public function testContinuationRowJoinsTheCellWithASpace(): void
    {
        // U-055: native header cells replace the 0.1 separator row.
        $document = Carve::parse("|= A |= B |\n| 1 | 2 |\n+ x | y |\n");

        self::assertSame(
            "<pre><code>A    B\n1 x  2 y</code></pre>",
            (new ChatPreviewRenderer((new FlavorRegistry())->get('slack')))->render($document),
        );
    }

    /**
     * A range-based target still shows the styling on screen - it just sends it
     * as offsets rather than delimiters - so its preview is styled too.
     */
    public function testRangeBasedFlavorPreviewIsStyled(): void
    {
        $document = Carve::parse('Shipped *bold*.');

        $rendered = (new ChatPreviewRenderer((new FlavorRegistry())->get('signal')))->render($document);

        self::assertStringContainsString('Shipped <strong>bold</strong>.', $rendered);
    }

    /**
     * A range-based preview is built from what was actually sent, so it cannot
     * invent structure the platform has no syntax for. Signal renders no quote
     * block and no bullet list - those are literally these characters.
     */
    public function testRangeBasedPreviewInventsNoBlockStructure(): void
    {
        $document = Carve::parse("> quoted\n\n- one\n- two\n");

        $rendered = (new ChatPreviewRenderer((new FlavorRegistry())->get('signal')))->render($document);

        self::assertStringNotContainsString('<blockquote', $rendered);
        self::assertStringNotContainsString('<ul', $rendered);
        self::assertStringContainsString('&gt; quoted', $rendered);
        self::assertStringContainsString('- one', $rendered);
    }

    /**
     * Slack has no list syntax, so a bullet list would be a feature the
     * platform does not have.
     */
    public function testMarkupFlavorWithoutListSyntaxShowsLiteralPrefixes(): void
    {
        $document = Carve::parse("- one\n- two\n");
        $registry = new FlavorRegistry();

        $slack = (new ChatPreviewRenderer($registry->get('slack')))->render($document);
        $discord = (new ChatPreviewRenderer($registry->get('discord')))->render($document);

        self::assertStringNotContainsString('<ul', $slack);
        self::assertStringContainsString('- one', $slack);
        self::assertStringContainsString('<ul', $discord);
    }

    /**
     * A payload-carrying range renders as the thing it represents: a real
     * anchor, a quote block, a code block.
     */
    public function testPayloadRangesRenderAsTheirElements(): void
    {
        $source = "[docs](https://e.com/a)\n\n> quoted\n\n``` php\necho 1;\n```\n";
        $document = Carve::parse($source);

        $rendered = (new ChatPreviewRenderer((new FlavorRegistry())->get('telegram-entities')))->render($document);

        self::assertStringContainsString('<a href="https://e.com/a"', $rendered);
        self::assertStringContainsString('>docs</a>', $rendered);
        self::assertStringContainsString('<blockquote>quoted</blockquote>', $rendered);
        self::assertStringContainsString('<pre><code>echo 1;</code></pre>', $rendered);
    }

    /**
     * Nested spans must stay balanced, so the outer one opens first and the
     * inner one closes first.
     */
    public function testNestedRangesNestWellFormed(): void
    {
        $document = Carve::parse('*/nested/ tail*');

        $rendered = (new ChatPreviewRenderer((new FlavorRegistry())->get('signal')))->render($document);

        self::assertStringContainsString('<strong><em>nested</em> tail</strong>', $rendered);
    }

    /**
     * A URL we refuse to link must not become an anchor even when it arrives
     * through a range payload.
     */
    public function testUnsafeUrlInARangePayloadIsNotLinked(): void
    {
        $document = Carve::parse('[click](javascript:alert(1))');

        $rendered = (new ChatPreviewRenderer((new FlavorRegistry())->get('telegram-entities')))->render($document);

        self::assertStringNotContainsString('<a ', $rendered);
        self::assertStringNotContainsString('javascript:', $rendered);
    }

    /**
     * A target with no link syntax shows the inlined URL, which chat clients
     * autolink; one with link syntax shows only the label.
     */
    public function testLinkPreviewFollowsTheFlavorLinkStyle(): void
    {
        $document = Carve::parse('See [docs](https://example.com).');
        $registry = new FlavorRegistry();

        self::assertStringContainsString(
            'docs (<a href="https://example.com"',
            (new ChatPreviewRenderer($registry->get('whatsapp')))->render($document),
        );
        self::assertStringContainsString(
            '>docs</a>',
            (new ChatPreviewRenderer($registry->get('discord-bot')))->render($document),
        );
    }

    /**
     * The preview is embedded in a page, so nothing from the document may reach
     * it as live markup.
     */
    public function testPreviewEscapesDocumentContent(): void
    {
        $document = Carve::parse('A <script>alert(1)</script> B');

        $rendered = (new ChatPreviewRenderer((new FlavorRegistry())->get('signal')))->render($document);

        self::assertStringNotContainsString('<script>', $rendered);
        self::assertStringContainsString('&lt;script&gt;', $rendered);
    }

    /**
     * A scheme we refuse to link must not produce an anchor at all - an empty
     * href would still read as clickable.
     */
    public function testUnsafeUrlIsNotLinked(): void
    {
        $document = Carve::parse('[click](javascript:alert(1))');

        $rendered = (new ChatPreviewRenderer((new FlavorRegistry())->get('discord-bot')))->render($document);

        self::assertStringNotContainsString('<a ', $rendered);
        self::assertStringNotContainsString('javascript:', $rendered);
    }

    /**
     * Rendering a preview must not reparent nodes out of the caller's document.
     */
    public function testPreviewDoesNotMutateTheDocument(): void
    {
        $document = Carve::parse("| A | B |\n|---|---|\n| 1 | 2 |\n");
        $before = count($document->children ?? []);

        (new ChatPreviewRenderer((new FlavorRegistry())->get('slack')))->render($document);

        self::assertSame($before, count($document->children ?? []));
        self::assertNotSame('', (new ChatPreviewRenderer((new FlavorRegistry())->get('slack')))->render($document));
    }

    public function testPreviewOfSnippetsAndIncludesLeavesTheDocumentAlone(): void
    {
        $source = "{{ a.crv }}\n\n" . '- {{ $v }} [l][r]' . "\n\n" . '{{ $none }}' . "\n\n[r]: https://b.example";
        $included = '{$v}: *1* [l][r]' . "\n\n[r]: https://a.example";
        $document = Carve::parse($source, new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: $included, id: $request->path),
        )));
        $message = new ChatRenderer((new FlavorRegistry())->get('slack'));
        $before = $message->render($document);
        $preview = new ChatPreviewRenderer((new FlavorRegistry())->get('slack'));
        $link = static fn (string $host): string => '<a href="https://' . $host . '.example" rel="nofollow noopener" target="_blank">l</a>';
        $expected = '<div>- <strong>1</strong> ' . $link('a') . ' ' . $link('b') . '</div><p>{{ $none }}</p>';

        foreach (['first', 'cached'] as $render) {
            self::assertSame($expected, $preview->render($document), $render);
        }
        self::assertSame($before, $message->render($document));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function snippetDocuments(): array
    {
        $captions = '{$n}: A' . "\n\n![a](/a)\n" . '^ Figure {{ $n }} #: one' . "\n\n![b](/b)\n^ Figure #: two";

        return [
            'address beside a snippet' => ["= Hello\n\nSee [this][Hello].\n\n" . '{{ $none }}', '<#hello|this>', '<a href="#hello"'],
            'address beside an unresolved reference' => ["= Hello\n\n[t][Hello] [x][nope]\n\n" . '{{ $none }}', '<#hello|t>', '<a href="#hello"'],
            'heading reference in a snippet' => ["= Hello\n\n" . '{$a}: [l][Hello]' . "\n\n" . '{{ $a }}', '<#hello|l>', '<a href="#hello"'],
            'own id of a heading' => ["{#Own}\n= Hello\n\n" . '{$a}: [l][Hello]' . "\n\n" . '{{ $a }}', '<#Own|l>', '<a href="#Own"'],
            'link reference in a snippet' => ['{$a}: [l][r]' . "\n\n" . '{{ $a }}' . "\n\n[r]: /r", '</r|l>', '<a href="/r"'],
            'definition of a fragment' => ["= Hello\n\n" . '{$a}: [l][r]' . "\n\n" . '{{ $a }}' . "\n\n[r]: #Hello", '<#Hello|l>', '<a href="#Hello"'],
            'definition of another fragment' => ["{#x}\n= Hello\n\n= X\n\n" . '{$a}: [l][r]' . "\n\n" . '{{ $a }}' . "\n\n[r]: #X", '<#X|l>', '<a href="#X"'],
            'image reference in a snippet' => ['{$a}: ![l][r]' . "\n\n" . '{{ $a }}' . "\n\n[r]: /r", 'l (/r)', 'l (/r)'],
            'caption number' => [$captions, 'Figure 2: two', 'Figure 2: two'],
            'caption number beside an unresolved reference' => [$captions . "\n\n[x][nope]", 'Figure 2: two', 'Figure 2: two'],
        ];
    }

    #[DataProvider('snippetDocuments')]
    public function testPreviewOfSnippetsShowsTheAddressesAndNumbersOfTheMessage(string $source, string $message, string $preview): void
    {
        $document = Carve::parse($source, new Options(headingIds: HeadingIds::Lower));
        $flavor = (new FlavorRegistry())->get('slack');

        self::assertStringContainsString($message, (new ChatRenderer($flavor))->render($document));
        self::assertStringContainsString($preview, (new ChatPreviewRenderer($flavor))->render($document));
    }

    public function testPreviewHasNoLinkToAHeadingWithoutAnId(): void
    {
        $document = Carve::parse("= Hello\n\n" . '{$a}: [l][Hello]' . "\n\n" . '{{ $a }}', new Options(headingIds: HeadingIds::Off));
        $flavor = (new FlavorRegistry())->get('slack');

        self::assertSame("*Hello*\n\nl\n", (new ChatRenderer($flavor))->render($document));
        self::assertSame('<p><strong>Hello</strong></p><p>l</p>', (new ChatPreviewRenderer($flavor))->render($document));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function snippetHeadings(): array
    {
        $snippets = '{$product}: Acme' . "\n\n" . '{$v}: 1.2' . "\n\n";
        $use = static fn (string $key): string => '{$note}: [t][' . $key . ']' . "\n\n" . '{{ $note }}' . "\n\n";

        return [
            'snippet' => [$snippets . $use('Acme') . '= {{ $product }}', 'Acme', 'acme'],
            'snippet and text' => [$snippets . $use('Version 1.2') . '= Version {{ $v }}', 'Version-1-2', 'version-1-2'],
            'text before the same text' => [$snippets . $use('Acme') . '= Acme' . "\n\n" . '= {{ $product }}', 'Acme', 'acme'],
            'text after the same text' => [$snippets . $use('Acme') . '= {{ $product }}' . "\n\n" . '= Acme', 'Acme', 'acme'],
            'text beside a snippet' => [$snippets . $use('Version') . '= Version {{ $v }}' . "\n\n" . '= Version', 'Version', 'version'],
            'own id' => [$snippets . $use('Acme') . "{#Own}\n" . '= {{ $product }}', 'Own', 'Own'],
        ];
    }

    #[DataProvider('snippetHeadings')]
    public function testPreviewLinksToAHeadingWithASnippetAsTheHtmlDoes(string $source, string $kept, string $lower): void
    {
        foreach ([[HeadingIds::KeepCase, $kept], [HeadingIds::Lower, $lower]] as [$mode, $id]) {
            $options = new Options(headingIds: $mode);
            $document = Carve::parse($source, $options);
            $html = Carve::render($document, $options);

            self::assertStringContainsString('<a href="#' . $id . '">t</a>', $html, $mode->value);
            self::assertStringContainsString('id="' . $id . '"', $html, $mode->value);
            self::assertSame(['#' . $id], $this->sameTargets($document), $mode->value);
        }
    }

    public function testPreviewLinksAReferenceOutsideASnippetToAHeadingWithASnippet(): void
    {
        $document = Carve::parse('{$v}: 1.2' . "\n\n" . '[t][Version 1.2]' . "\n\n" . '= Version {{ $v }}');

        self::assertStringContainsString('<a href="#Version-1-2" ', $this->slackPreview($document));
    }

    public function testPreviewLinksFollowAHeadingWhoseIdTheExpansionChanges(): void
    {
        $source = '{$v}: Acme' . "\n\n" . '{$n}: [t][Acme]' . "\n\n" . '{{ $n }} [t][Acme] [t][r]' . "\n\n"
            . '= {{ $v }}!' . "\n\n= Acme\n\n[r]: #Acme";
        $outside = str_replace('{{ $n }} ', '', $source);
        $targets = fn (string $source): array => $this->sameTargets(Carve::parse($source));

        self::assertStringContainsString('<section id="Acme-2">', Carve::render(Carve::parse($source)));
        self::assertSame(['#Acme-2', '#Acme-2', '#Acme'], $targets($source));
        self::assertSame(['#Acme-2', '#Acme'], $targets($outside));
    }

    public function testPreviewHasNoLinkWhereTheExpansionTakesTheHeadingAway(): void
    {
        $source = '{$w}: B' . "\n\n" . '{$n}: [t][A]' . "\n\n" . '{{ $n }} [u][A]' . "\n\n" . '= A{{ $w }}';

        self::assertSame('<p>t u</p><p><strong>AB</strong></p>', $this->slackPreview(Carve::parse($source)));
        self::assertSame([], $this->sameTargets(Carve::parse($source)));
    }

    public function testSnippetsKeepLinksThatTheParseResolvedWithOtherQuotes(): void
    {
        $options = ['extensions' => [SmartQuotes::bundle('de')]];
        $source = '= "Hallo"' . "\n\n" . '[t][„Hallo“]';
        $used = '{$v}: x' . "\n\n" . '{$n}: [t][„Hallo“]' . "\n\n" . '{{ $v }} {{ $n }}' . "\n\n" . $source;
        $moved = $used . "\n\n" . '= {{ $v }}' . "\n\n= x\n\n[t][x]";

        self::assertSame(['#Hallo'], $this->sameTargets(Engine::parse($source, $options)));
        self::assertSame(['#Hallo', '#Hallo'], $this->sameTargets(Engine::parse($used, $options)));
        self::assertSame(['#Hallo', '#Hallo', '#x'], $this->sameTargets(Engine::parse($moved, $options)));
    }

    public function testReferencesInATabLinkToAHeadingWithASnippet(): void
    {
        $source = '{$v}: Acme' . "\n\n" . '{$n}: [t][Acme]' . "\n\n" . '= {{ $v }}' . "\n\n:::: tabs\n::: tab \"One\"\n" . '{{ $n }} [o][Acme]' . "\n:::\n::::";

        self::assertSame(['#Acme', '#Acme'], $this->sameTargets(Engine::parse($source, ['extensions' => [Tabs::bundle()]])));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function headingsInExtensions(): array
    {
        $snippets = '{$v}: Acme' . "\n\n" . '{$n}: [t][Acme]' . "\n\n";
        $tab = static fn (string $body): string => "\n\n:::: tabs\n::: tab \"One\"\n" . $body . "\n:::\n::::\n\n";
        $details = static fn (string $body): string => "\n\n::: details \"S\"\n" . $body . "\n:::\n\n";

        return [
            'moved heading in a tab' => [$snippets . '= {{ $v }}!' . $tab("= Acme\n\n[t][Acme]") . '[t][Acme]'],
            'moved heading in details' => [$snippets . '= {{ $v }}!' . $details("= Acme\n\n[t][Acme]" . ' {{ $n }}') . '[t][Acme]'],
            'heading with a snippet in a tab' => [$snippets . $tab('= {{ $v }}' . "\n\n[t][Acme]") . '{{ $n }}'],
            'note order changed by a snippet' => ['{$n}: [^b]' . "\n\n" . '{{ $n }} [^a] [t][Acme]' . "\n\n[^a]: = Acme\n\n[^b]: = Acme"],
            'note order changed by a nested note in a snippet' => ['{$n}: [^b]' . "\n\n" . '{$m}: ^[x {{ $n }}]' . "\n\n" . '{$a}: [^a]' . "\n\n" . '{{ $m }} ^[y {{ $a }}] [t][Acme]' . "\n\n[^a]: = Acme\n\n[^b]: = Acme"],
            'shared id where a snippet gives one heading the text' => ['{$w}: Acme' . "\n\n" . '{$n}: [t][Acme]' . "\n\n{#x}\n= A\n\n{#x}\n" . '= {{ $w }}' . "\n\n= Acme\n\n" . '{{ $n }}'],
            'snippet in a tab before its definition' => ['= {{ $v }}' . $tab('= Acme' . "\n\n" . 'x {{ $n }}') . $snippets . '{{ $n }}'],
        ];
    }

    #[DataProvider('headingsInExtensions')]
    public function testLinksToHeadingsInExtensionsAreThoseOfTheHtml(string $source): void
    {
        $options = new Options(extensions: [Tabs::bundle(), Details::bundle()]);
        $document = Carve::parse($source, $options);
        preg_match_all('/<a href="([^"]*)">t/', Carve::render($document, $options), $html);

        self::assertNotSame([], $html[1]);
        self::assertSame($html[1], $this->sameTargets($document));
    }

    public function testASnippetInDetailsTakesTheHeadingAwayFromAReference(): void
    {
        $source = '{$w}: B' . "\n\n" . '{$n}: [t][A]' . "\n\n::: details \"S\"\n" . '= A{{ $w }}' . "\n:::\n\n" . '{{ $n }}';
        $options = new Options(extensions: [Details::bundle()]);
        $document = Carve::parse($source, $options);

        self::assertStringNotContainsString('<a ', Carve::render($document, $options));
        self::assertSame([], $this->sameTargets($document));
    }

    public function testASnippetLinkInAnIncludeResolvesInItsFile(): void
    {
        $part = '{$n}: [t][r] [t][Acme]' . "\n\n[r]: /part";
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: $part, id: $request->path));
        $source = '{{ part.crv }}' . "\n\n" . '{$v}: Acme' . "\n\n" . '{{ $n }} [t][r]' . "\n\n" . '= {{ $v }}' . "\n\n[r]: /main";

        self::assertSame(['/part', '#Acme', '/main'], $this->sameTargets(Carve::parse($source, new Options(includes: $includes))));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function includesInExtensions(): array
    {
        return [
            'details' => ["::: details \"S\"\n" . '{{ part.crv }}' . "\n:::"],
            'tabs' => [":::: tabs\n::: tab \"One\"\n" . '{{ part.crv }}' . "\n:::\n::::"],
        ];
    }

    #[DataProvider('includesInExtensions')]
    public function testASnippetFromAnIncludeInAnExtensionLinksAsTheHtmlDoes(string $container): void
    {
        $part = '{$n}: [t][Acme] [t][r] [t][s]' . "\n\n[r]: /part\n\n[s]: #part";
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: $part, id: $request->path));
        $options = new Options(extensions: [Details::bundle(), Tabs::bundle()], includes: $includes);
        $document = Carve::parse($container . "\n\n" . '{$v}: Acme' . "\n\n" . '{{ $n }}' . "\n\n" . '= {{ $v }}' . "\n\n[r]: /main\n\n[s]: #main", $options);
        preg_match_all('/<a href="([^"]*)">t/', Carve::render($document, $options), $html);

        self::assertSame(['#Acme', '/part', '#part'], $html[1]);
        self::assertSame($html[1], $this->sameTargets($document));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function headingsWithoutSnippets(): array
    {
        $content = "= Acme\n\n[t][Acme]\n\n== B\n\n[t][B]";
        $details = ":::: details \"S\"\n" . $content . "\n::::";

        return [
            'details' => [$details],
            'details in a tab' => ["::::: tabs\n:::: tab \"One\"\n:" . str_replace("\n::::", "\n:::::", $details) . "\n::::\n:::::"],
            'details in details' => ["::::: details \"T\"\n" . $details . "\n:::::"],
            'tab' => [":::: tabs\n::: tab \"One\"\n" . $content . "\n:::\n::::"],
            'include in details' => ["::: details \"S\"\n" . '{{ part.crv }}' . "\n:::"],
        ];
    }

    #[DataProvider('headingsWithoutSnippets')]
    public function testLinksInExtensionsWithoutSnippetsAreThoseOfTheHtml(string $container): void
    {
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: "= Acme\n\n[t][Acme]", id: $request->path));
        $options = new Options(headingIds: HeadingIds::Lower, extensions: [Details::bundle(), Tabs::bundle()], includes: $includes);
        $document = Carve::parse($container . "\n\n= Acme\n\n[t][Acme]", $options);
        preg_match_all('/<a href="([^"]*)">t/', Carve::render($document, $options), $html);

        self::assertContains('#acme', $html[1]);
        self::assertSame($html[1], $this->sameTargets($document));
        self::assertSame($html[1], $this->sameTargets(Carve::decodeTree(Carve::encodeTree($document))));
    }

    #[DataProvider('includesInExtensions')]
    public function testASnippetFromANestedIncludeResolvesInTheIncludingFile(string $container): void
    {
        $files = ['part.crv' => '{{ inner.crv }}' . "\n\n[r]: #part", 'inner.crv' => '{$n}: [t][r]'];
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: $files[$request->path], id: $request->path));
        $options = new Options(extensions: [Details::bundle(), Tabs::bundle()], includes: $includes);
        $document = Carve::parse($container . "\n\n" . '{{ $n }}' . "\n\n[r]: #main", $options);

        self::assertStringContainsString('<a href="#part">t</a>', Carve::render($document, $options));
        self::assertSame(['#part'], $this->sameTargets($document));
    }

    public function testAnEngineTreeWithSnippetsLinksAsItsHtmlDoes(): void
    {
        $options = ['extensions' => [SmartQuotes::bundle('de')]];
        $sources = [
            '{$v}: x' . "\n\n" . '= {{ $v }}' . "\n\n= \"Hallo\"\n\n[t][“Hallo”]",
            '= "Hallo"' . "\n\n= „Hallo“\n\n[t][„Hallo“]\n\n" . '{$v}: x' . "\n\n" . '{{ $v }}',
        ];
        foreach ($sources as $source) {
            $tree = Engine::parse($source, $options);
            preg_match_all('/<a href="([^"]*)">t/', Engine::renderWithDiagnostics($tree)->html, $html);

            self::assertCount(1, $html[1]);
            self::assertSame($html[1], $this->sameTargets($tree));
        }
        self::assertSame(['#x-2'], $this->sameTargets(Engine::parse('{$v}: "x"' . "\n\n" . '= {{ $v }}' . "\n\n= \"x\"\n\n[t][„x“]", $options)));
    }

    public function testAnUnresolvedReferenceInDetailsLeavesTheOtherReferencesAlone(): void
    {
        $source = '= "Hallo"' . "\n\n[t][“Hallo”] [t][„Hallo“]\n\n::: details \"S\"\n[t][r] [t][none]\n:::\n\n[r]: /hello";
        $tree = Engine::parse($source, ['extensions' => [SmartQuotes::bundle('de'), Details::bundle()]]);

        self::assertSame(['#Hallo', '/hello'], $this->sameTargets($tree));
    }

    public function testAReferenceInTheCaptionOfAnIncludeLinksAsTheHtmlDoes(): void
    {
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: '> q', id: $request->path));
        $options = new Options(includes: $includes);
        $document = Carve::parse('{$v}: Acme' . "\n\n" . '{{ part.crv @code:php }}' . "\n^ [t][Acme]\n\n[t][Acme]\n\n" . '= {{ $v }}', $options);

        self::assertInstanceOf(Node::class, TypedSources::internal($document)->children[1]->f['caption'] ?? null);
        self::assertSame(['#Acme', '#Acme'], $this->sameTargets($document));
    }

    public function testSelectionsOfOneFileKeepTheirOwnDefinitions(): void
    {
        $part = "[t][r]\n\n[r]: #one\n\n[t][r]\n\n[r]: #two";
        $includes = new Includes(static function (IncludeRequest $request) use ($part): IncludeResponse {
            return new IncludeResponse(text: $part, id: $request->path);
        });
        $options = new Options(extensions: [Details::bundle()], includes: $includes);
        $uses = '{{ part.crv @lines:1-3 }}' . "\n\n" . '{{ part.crv @lines:5-7 }}';
        foreach ([$uses, "::: details \"S\"\n" . $uses . "\n:::"] as $source) {
            $document = Carve::parse($source . "\n\n" . '{$v}: x' . "\n\n" . '{{ $v }}', $options);

            self::assertSame(['#one', '#two'], $this->sameTargets($document));
        }
    }

    public function testANoteOfAnIncludeInDetailsOrdersTheHeadingsAsInTheHtml(): void
    {
        $part = '{$n}: [^a]' . "\n\n[^a]: = Acme";
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: $part, id: $request->path));
        $options = new Options(extensions: [Details::bundle()], includes: $includes);
        $document = Carve::parse("::: details \"S\"\n" . '{{ part.crv }}' . "\n:::\n\n" . '{{ $n }} [t][Acme] [b][Other]' . "\n\n[^a]: = Other", $options);
        preg_match_all('/<a href="([^"]*)">[tb]</', Carve::render($document, $options), $html);

        self::assertSame(['#Acme'], $html[1]);
        self::assertSame($html[1], $this->sameTargets($document));
    }

    public function testAHeadingThatTheSnippetBudgetRefusesIsNoTarget(): void
    {
        $source = '{$n}: ' . str_repeat('[t][u] ', 100) . "\n\n" . '{$h}: AcmeLongHeadingThatWillNotFit' . "\n\n" . '[b][AcmeLongHeadingThatWillNotFit]' . "\n\n"
            . str_repeat('{{ $n }}' . "\n\n", 84) . '= {{ $h }}' . "\n\n[u]: /url";
        $document = Carve::parse($source);
        $preview = $this->slackPreview($document);

        self::assertStringContainsString('{{ $h }}', $preview);
        self::assertStringNotContainsString('href="#', Carve::render($document));
        self::assertStringNotContainsString('href="#', $preview);
    }

    public function testReferencesInDetailsHaveTheirAddressesWithoutASnippet(): void
    {
        $details = "::: details \"S\"\n[t][r] [t][Acme]\n:::";
        $rest = "\n\n= Acme\n\n[r]: /hello";

        foreach ([$details, ":::: tabs\n::: tab \"One\"\n:" . str_replace("\n:::", "\n::::", $details) . "\n:::\n::::"] as $source) {
            $options = new Options(headingIds: HeadingIds::Lower, extensions: [Details::bundle(), Tabs::bundle()]);
            self::assertSame(['/hello', '#acme'], $this->sameTargets(Carve::parse($source . $rest, $options)));
        }
        self::assertSame(['/hello', '#Acme'], $this->sameTargets(Engine::parse($details . $rest, ['extensions' => [Details::bundle()]])));
    }

    /**
     * @return array<string, array{string, array<string>}>
     */
    public static function headingsWithASnippetAndAnId(): array
    {
        $heading = "{#x}\n" . '= Acme {{ $v }}' . "\n\n";

        return [
            'unknown snippet' => [$heading . '[t][Acme]', []],
            'recursive snippet' => ['{$v}: a {{ $v }}' . "\n\n" . $heading . '[t][Acme]', []],
            'known snippet' => ['{$v}: Inc' . "\n\n" . $heading . '[t][Acme]', []],
            'another heading with the text' => ['{$v}: Inc' . "\n\n" . '{$n}: [t][Acme]' . "\n\n" . $heading . "= Acme\n\n[t][Acme] " . '{{ $n }}', ['#Acme', '#Acme']],
        ];
    }

    /**
     * @param string $source
     * @param array<string> $targets
     */
    #[DataProvider('headingsWithASnippetAndAnId')]
    public function testAReferenceToAPartOfAHeadingWithASnippetLinksAsTheHtmlDoes(string $source, array $targets): void
    {
        preg_match_all('/<a href="([^"]*)">t/', Engine::renderWithDiagnostics($source)->html, $html);

        self::assertSame($targets, $html[1]);
        self::assertSame($targets, $this->sameTargets(Carve::parse($source)));
    }

    public function testAReferenceFollowsTheTextWhereHeadingsShareAnId(): void
    {
        $source = '{$v}: Inc' . "\n\n" . '{$n}: [t][Acme]' . "\n\n{#x}\n= A\n\n{#x}\n" . '= Acme {{ $v }}';

        self::assertSame(['#y', '#y'], $this->sameTargets(Carve::parse($source . "\n\n{#y}\n= Acme\n\n[t][Acme] " . '{{ $n }}')));
        self::assertSame([], $this->sameTargets(Carve::parse($source . "\n\n" . '{{ $n }}')));
    }

    public function testManyReferencesToALongHeadingWithASnippetAreLinear(): void
    {
        $time = static function (int $count): float {
            $document = Carve::parse('{$v}: B' . "\n\n" . '= A{{ $v }}' . str_repeat('[^a]', $count) . "\n\n" . str_repeat('[u][A] ', $count) . "\n\n[^a]: note");
            $preview = new ChatPreviewRenderer((new FlavorRegistry())->get('slack'));
            $before = getrusage();
            $preview->render($document);
            $after = getrusage();
            if ($before === false || $after === false) {
                self::fail('The CPU time is not available.');
            }

            return ($after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec']) + ($after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec']) / 1e6;
        };

        self::assertLessThan(9.0, min($time(3000), $time(3000)) / max(0.001, min($time(750), $time(750))));
    }

    public function testATreeWithoutResolvedReferencesHasTheSameLinksInPreviewAndMessage(): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse("= Hello\n\n[t][Hello]")), true);
        unset($tree['stages'], $tree['children'][1]['children'][0]['href']);

        self::assertSame(['#Hello'], $this->sameTargets(Carve::decodeTree((string)json_encode($tree))));
    }

    public function testPreviewOfAnEngineTreeKeepsItsHeadingIdMode(): void
    {
        $source = '{$product}: Acme' . "\n\n" . '{$note}: [t][Acme]' . "\n\n" . '{{ $note }}' . "\n\n" . '= {{ $product }}';
        $tree = Engine::parse($source, ['headingIds' => 'lower']);
        $preview = new ChatPreviewRenderer((new FlavorRegistry())->get('slack'));

        self::assertStringContainsString('<a href="#acme" ', $preview->render($tree));
    }

    public function testPreviewOfATreeWithoutAParseTakesTheHeadingIdsOfTheTree(): void
    {
        $source = '{$v}: 1.2' . "\n\n" . '{$note}: [t][Version 1.2]' . "\n\n" . '{{ $note }}' . "\n\n" . '= Version {{ $v }}';
        $document = Carve::parse($source, new Options(headingIds: HeadingIds::Lower));
        $decoded = Carve::decodeTree(Carve::encodeTree($document));

        self::assertStringContainsString('<a href="#version-1-2" ', $this->slackPreview($decoded));
    }

    public function testPreviewHasNoLinkToAHeadingWithASnippetWithoutAnId(): void
    {
        $source = '{$product}: Acme' . "\n\n" . '{$note}: [t][Acme]' . "\n\n" . '{{ $note }}' . "\n\n" . '= {{ $product }}';
        $document = Carve::parse($source, new Options(headingIds: HeadingIds::Off));

        self::assertSame('<p>t</p><p><strong>Acme</strong></p>', $this->slackPreview($document));
    }

    /**
     * The link targets of the preview, which the message must share.
     *
     * @return array<string>
     */
    private function sameTargets(Document|Node $document): array
    {
        $flavor = (new FlavorRegistry())->get('slack');
        preg_match_all('/<([^|<>\s]+)\|/', (new ChatRenderer($flavor))->render($document), $message);
        preg_match_all('/<a href="([^"]*)"/', (new ChatPreviewRenderer($flavor))->render($document), $preview);
        self::assertSame($message[1], $preview[1]);

        return $preview[1];
    }

    private function slackPreview(Document $document): string
    {
        return (new ChatPreviewRenderer((new FlavorRegistry())->get('slack')))->render($document);
    }
}
