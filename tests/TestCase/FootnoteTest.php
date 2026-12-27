<?php

declare(strict_types=1);

namespace MarkupCarve\Chat\Test\TestCase;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Chat\ChatFlavor;
use MarkupCarve\Chat\ChatRenderer;
use MarkupCarve\Chat\ChatResult;
use MarkupCarve\Chat\FlavorRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FootnoteTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function footnotes(): array
    {
        return [
            'definitions out of order' => ["A[^x] B[^y].\n\n[^y]: two\n\n[^x]: one", "A[1] B[2].\n\n[1] one\n[2] two\n"],
            'inline notes' => ['A ^[one] B ^[two].', "A [1] B [2].\n\n[1] one\n[2] two\n"],
            'reference and inline note' => ["A ^[one] B[^x] C[^x].\n\n[^x]: two", "A [1] B[2] C[2].\n\n[1] one\n[2] two\n"],
            'note inside a note' => ["A[^x] B[^y].\n\n[^x]: one[^z]\n\n[^y]: two\n\n[^z]: three", "A[1] B[2].\n\n[1] one[3]\n[2] two\n[3] three\n"],
            'note that cites itself' => ["A[^x].\n\n[^x]: one[^x]", "A[1].\n\n[1] one[1]\n"],
            'unused definition' => ["a\n\n[^unused]: Secret", "a\n"],
            'missing definition' => ['Note[^x].', "Note[^x].\n"],
            'missing beside a defined one' => ["A[^x] B[^y].\n\n[^y]: two", "A[^x] B[1].\n\n[1] two\n"],
            'table cell' => ["| a[^x] | b ^[two] |\n\n[^x]: one", "```\na[1]  b [2]\n```\n\n[1] one\n[2] two\n"],
            'title before body' => ["::: details \"T[^a]\"\nB[^b]\n:::\n\n[^b]: two\n\n[^a]: one", "T[1]:\nB[2]\n\n[1] one\n[2] two\n"],
            'caption of a code block' => ["```\nx\n```\n^ Cap[^x]\n\nA[^y]\n\n[^y]: two\n\n[^x]: one", "```\nx\n```\n\nCap[1]\n\nA[2]\n\n[1] one\n[2] two\n"],
            'snippet copy' => ['{$s}: S[^y]' . "\n\n" . 'A[^x] {{ $s }}.' . "\n\n[^x]: one\n\n[^y]: two", "A[1] S[2].\n\n[1] one\n[2] two\n"],
            'snippet that uses itself in a note' => ['{$s}: S^[in {{ $s }}]' . "\n\n" . 'A {{ $s }}', "A S[1]\n\n" . '[1] in {{ $s }}' . "\n"],
        ];
    }

    #[DataProvider('footnotes')]
    public function testMarkersPointAtTheirNotes(string $source, string $expected): void
    {
        $registry = new FlavorRegistry();

        self::assertSame($expected, (new ChatRenderer($registry->get('slack')))->render(Carve::parse($source)));
    }

    public function testEqualKeysInTwoIncludedFilesStayTwoNotes(): void
    {
        $result = $this->renderIncludes("{{ a.crv }}\n\n{{ b.crv }}", [
            'a.crv' => "A[^n]\n\n[^n]: apples",
            'b.crv' => "B[^n]\n\n[^n]: bananas",
        ]);

        self::assertSame("A[1]\n\nB[2]\n\n[1] apples\n[2] bananas\n", $result->text);
        self::assertCount(2, $result->lossesFor('footnote'));
    }

    public function testIncludedFileReachesTheNoteOfTheIncludingFile(): void
    {
        $result = $this->renderIncludes("{{ a.crv }}\n\nMain[^m].\n\n[^n]: outer\n\n[^m]: main", ['a.crv' => 'A[^n]']);

        self::assertSame("A[1]\n\nMain[2].\n\n[1] outer\n[2] main\n", $result->text);
    }

    public function testIncludingFileDoesNotReachTheNoteOfAnIncludedFile(): void
    {
        $result = $this->renderIncludes("{{ a.crv }}\n\nMain[^n].", ['a.crv' => "A[^n]\n\n[^n]: inner"]);

        self::assertSame("A[1]\n\nMain[^n].\n\n[1] inner\n", $result->text);
    }

    public function testNotesAppearWhenTheFlavorListsNoReferenceEntry(): void
    {
        $flavor = ChatFlavor::fromArray([
            'id' => 'plain',
            'label' => 'Plain',
            'nodes' => [
                'paragraph' => ['support' => 'native'],
                'text' => ['support' => 'native'],
                'footnote' => ['support' => 'none', 'fallback' => 'appendix'],
            ],
        ]);

        self::assertSame("A[1]\n\n[1] one\n", (new ChatRenderer($flavor))->render(Carve::parse("A[^x]\n\n[^x]: one")));
    }

    public function testAReferenceKeepsItsNoteUnderEveryFallback(): void
    {
        foreach (['appendix', 'inline', 'unwrap', 'carve', 'codeblock'] as $fallback) {
            $flavor = ChatFlavor::fromArray(
                ['id' => 'custom', 'nodes' => ['footnote_ref' => ['support' => 'none', 'fallback' => $fallback]]],
                (new FlavorRegistry())->get('slack'),
            );

            self::assertSame("A[1] B[1].\n\n[1] first\n", (new ChatRenderer($flavor))->render(Carve::parse("A[^x] B[^x].\n\n[^x]: first")), $fallback);
        }
    }

    public function testAnInlineFallbackPutsTheMarkerInItsTemplate(): void
    {
        $flavor = ChatFlavor::fromArray(
            ['id' => 'custom', 'nodes' => ['footnote_ref' => ['support' => 'none', 'fallback' => 'inline', 'template' => '(see {content})']]],
            (new FlavorRegistry())->get('slack'),
        );

        self::assertSame("A(see [1])\n\n[1] first\n", (new ChatRenderer($flavor))->render(Carve::parse("A[^x]\n\n[^x]: first")));
    }

    public function testAReferenceUsesTheKeyOfANativeDefinition(): void
    {
        $flavor = ChatFlavor::fromArray(
            ['id' => 'custom', 'nodes' => ['footnote' => ['support' => 'native']]],
            (new FlavorRegistry())->get('slack'),
        );

        self::assertSame("A[a] B[1]\n\n[a]: first\n\n[1] second\n", (new ChatRenderer($flavor))->render(Carve::parse("A[^a] B^[second]\n\n[^a]: first")));
    }

    public function testDroppedReferencesAreDroppedInTableCellsToo(): void
    {
        $drop = ['support' => 'none', 'fallback' => 'drop'];
        $flavor = ChatFlavor::fromArray(
            ['id' => 'no-notes', 'nodes' => ['footnote_ref' => $drop, 'inline_footnote' => $drop]],
            (new FlavorRegistry())->get('slack'),
        );

        $result = (new ChatRenderer($flavor))->renderResult(Carve::parse("| a[^x] | b^[two] |\n\n[^x]: one"));

        self::assertSame("```\na  b\n```\n", $result->text);
        self::assertCount(1, $result->lossesFor('footnote_ref'));
        self::assertCount(1, $result->lossesFor('inline_footnote'));
    }

    /**
     * @param string $source
     * @param array<string, string> $files
     */
    private function renderIncludes(string $source, array $files): ChatResult
    {
        $document = Carve::parse($source, new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: $files[$request->path], id: $request->path),
        )));

        return (new ChatRenderer((new FlavorRegistry())->get('slack')))->renderResult($document);
    }
}
