<?php

declare(strict_types=1);

namespace MarkupCarve\Chat\Test\TestCase;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Chat\ChatFlavor;
use MarkupCarve\Chat\ChatPreviewRenderer;
use MarkupCarve\Chat\ChatRenderer;
use MarkupCarve\Chat\FlavorRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BlockLayoutTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function blocks(): array
    {
        return [
            'image caption' => [
                "![photo](https://a.org/plot.png)\n^ Figure #: Sales",
                "photo (https://a.org/plot.png)\n\nFigure 1: Sales\n",
                '<p>photo (https://a.org/plot.png)</p><p>Figure 1: Sales</p>',
            ],
            'table caption' => [
                "| 2 | mg |\n^ Adults only",
                "```\n2  mg\n```\n\nAdults only\n",
                '<pre><code>2  mg</code></pre><p>Adults only</p>',
            ],
            'code caption' => [
                "```\nx\n```\n^ Warning",
                "```\nx\n```\n\nWarning\n",
                '<pre><code>x</code></pre><p>Warning</p>',
            ],
            'quote caption' => [
                "> quote\n^ Someone",
                "> quote\n\nSomeone\n",
                '<blockquote><p>quote</p></blockquote><p>Someone</p>',
            ],
            'blank code lines' => [
                "```\n\na\n\n\nb\n\n```",
                "```\n\na\n\n\nb\n\n```\n",
                "<pre><code>\na\n\n\nb\n</code></pre>",
            ],
            'line block' => [
                "::: |\none\n\n  two\n:::\n\nnext",
                "one\n\n  two\n\nnext\n",
                '<p>one<br><br>  two</p><p>next</p>',
            ],
            'line block with two blank lines' => [
                "::: |\none\n\n\ntwo\n:::",
                "one\n\n\ntwo\n",
                '<p>one<br><br><br>two</p>',
            ],
            'image caption in a list' => [
                "- ![photo](https://a.org/plot.png)\n  ^ Sales",
                "- photo (https://a.org/plot.png)\n\n  Sales\n",
                '<div>- photo (https://a.org/plot.png)<p>Sales</p></div>',
            ],
            'empty code block' => [
                "a\n\n```\n```\n\nb",
                "a\n\n```\n\n```\n\nb\n",
                '<p>a</p><pre><code></code></pre><p>b</p>',
            ],
            'code behind a nested list' => [
                "- a\n  - b\n  ```\n  x\n  ```",
                "- a\n  - b\n  ```\n  x\n  ```\n",
                '<div>- a<div>- b</div><pre><code>x</code></pre></div>',
            ],
            'definition list' => [
                ":: term\n:: other\n: value\n\nnext",
                "term\nother\nvalue\n\nnext\n",
                '<p>term</p><p>other</p><p>value</p><p>next</p>',
            ],
            'nested lists' => [
                "- a\n  - b\n    - c\n- d\n  1. n\n     - deep\n  2. m",
                "- a\n  - b\n    - c\n- d\n  1. n\n     - deep\n  2. m\n",
                '<div>- a<div>- b<div>- c</div></div></div><div>- d<div>1. n<div>- deep</div></div><div>2. m</div></div>',
            ],
            'code in a list' => [
                "- a\n\n  ```\n  x\n\n\n  y\n  ```",
                "- a\n\n  ```\n  x\n\n\n  y\n  ```\n",
                "<div>- a<pre><code>x\n\n\ny</code></pre></div>",
            ],
        ];
    }

    #[DataProvider('blocks')]
    public function testBlockKeepsItsPartsApart(string $source, string $message, string $preview): void
    {
        $flavor = (new FlavorRegistry())->get('slack');
        $document = Carve::parse($source);

        self::assertSame($message, (new ChatRenderer($flavor))->render($document));
        self::assertSame($preview, (new ChatPreviewRenderer($flavor))->render($document));
    }

    public function testCaptionLossNamesItsLine(): void
    {
        $result = (new ChatRenderer((new FlavorRegistry())->get('slack')))->renderResult(Carve::parse("```\nx\n```\n^ Warning"));

        self::assertSame(4, $result->lossesFor('caption')[0]->sourceLine);
    }

    public function testCaptionOfADroppedBlockIsDropped(): void
    {
        $flavor = ChatFlavor::fromArray(
            ['id' => 'no-tables', 'nodes' => ['table' => ['support' => 'none', 'fallback' => 'drop']]],
            (new FlavorRegistry())->get('slack'),
        );

        $document = Carve::parse("a\n\n```\nx\n```\n^ Warning");
        $noCaption = ChatFlavor::fromArray(
            ['id' => 'no-captions', 'nodes' => ['caption' => ['support' => 'none', 'fallback' => 'drop']]],
            (new FlavorRegistry())->get('slack'),
        );

        self::assertSame("a\n", (new ChatRenderer($flavor))->render(Carve::parse("a\n\n| 2 | mg |\n^ Adults only")));
        self::assertSame("a\n\n```\nx\n```\n", (new ChatRenderer($noCaption))->render($document));
        self::assertSame('<p>a</p><pre><code>x</code></pre>', (new ChatPreviewRenderer($noCaption))->render($document));
    }

    public function testEmptyCodeBlockAddsNoBlankLinesToRanges(): void
    {
        $flavor = (new FlavorRegistry())->get('signal');

        self::assertSame("x\n", (new ChatRenderer($flavor))->render(Carve::parse("```\n```\n\nx")));
    }

    public function testCustomTildeFenceKeepsItsLanguage(): void
    {
        $flavor = ChatFlavor::fromArray(
            ['id' => 'tildes', 'nodes' => ['code_block' => ['support' => 'native', 'open' => '~~~', 'close' => '~~~']]],
            (new FlavorRegistry())->get('discord'),
        );

        self::assertSame("~~~php\nx\n~~~\n", (new ChatRenderer($flavor))->render(Carve::parse("```php\nx\n```")));
    }

    public function testRangesKeepBlankCodeLines(): void
    {
        $result = (new ChatRenderer((new FlavorRegistry())->get('telegram-entities')))->renderResult(Carve::parse("```\na\n\n\nb\n```\n\n*c*"));

        self::assertSame("a\n\n\nb\n\nc\n", $result->text);
        self::assertSame(
            [['start' => 0, 'length' => 5, 'style' => 'pre'], ['start' => 7, 'length' => 1, 'style' => 'bold']],
            $result->rangesToArray(),
        );
    }

    public function testDeepNestingAddsOneIndentPerLevel(): void
    {
        $source = '';
        for ($i = 0; $i < 16; $i++) {
            $source .= str_repeat('  ', $i) . "- row\n";
        }

        self::assertSame($source, (new ChatRenderer((new FlavorRegistry())->get('discord')))->render(Carve::parse($source)));
    }
}
