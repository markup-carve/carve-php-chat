<?php

declare(strict_types=1);

namespace MarkupCarve\Chat\Test\TestCase;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Chat\ChatFlavor;
use MarkupCarve\Chat\ChatPreviewRenderer;
use MarkupCarve\Chat\ChatRenderer;
use MarkupCarve\Chat\FlavorRegistry;
use MarkupCarve\Chat\LinkStyle;
use PHPUnit\Framework\TestCase;

final class CustomFlavorTest extends TestCase
{
    public function testCustomZulipFlavorRendersFromJsonOnly(): void
    {
        $registry = new FlavorRegistry();
        $flavor = $registry->fromJsonFile(__DIR__ . '/../fixtures/flavors/zulip.json');

        $document = Carve::parse(' *Zulip* [site](https://zulip.com)');

        $result = (new ChatRenderer($flavor))->renderResult($document);

        self::assertSame('**Zulip** [site](https://zulip.com)' . "\n", $result->text);
        self::assertSame(false, $result->hasLosses());
    }

    /**
     * A custom flavor must inherit through `extends` exactly like a bundled one,
     * so a partial definition only has to state its deltas.
     */
    public function testCustomFlavorInheritsFromBundledParent(): void
    {
        $flavor = (new FlavorRegistry())->fromJsonFile(__DIR__ . '/../fixtures/flavors/slack-internal.json');

        $document = Carve::parse("# Title\n\n*bold*\n");

        $result = (new ChatRenderer($flavor))->renderResult($document);

        self::assertSame(LinkStyle::SlackPipe, $flavor->linkStyle());
        self::assertSame("*Title*\n\n*bold*\n", $result->text);
    }

    /**
     * A declared node entry replaces the inherited one outright. Merging meant
     * a child could not dislodge a key it did not restate: redeclaring the
     * quote prefix left the parent's `template` in charge, and the parent's
     * markup leaked into the output.
     */
    public function testDeclaredNodeReplacesTheInheritedEntry(): void
    {
        $flavor = (new FlavorRegistry())->fromJsonFile(__DIR__ . '/../fixtures/flavors/quote-override.json');

        $document = Carve::parse("> quoted\n");

        self::assertSame("| quoted\n", (new ChatRenderer($flavor))->render($document));
    }

    public function testUnsupportedExtensionReportsALossAndHonorsDrop(): void
    {
        $slack = (new FlavorRegistry())->get('slack');
        $document = Carve::parse('a :spoiler[hidden] b');
        $drop = ChatFlavor::fromArray(
            ['id' => 'test', 'nodes' => ['inline_extension:spoiler' => ['support' => 'none', 'fallback' => 'drop']]],
            $slack,
        );

        $kept = (new ChatRenderer($slack))->renderResult($document);
        self::assertSame("a hidden b\n", $kept->text);
        self::assertCount(1, $kept->lossesFor('inline_extension'));

        $dropped = (new ChatRenderer($drop))->renderResult($document);
        self::assertSame("a  b\n", $dropped->text);
        self::assertCount(1, $dropped->lossesFor('inline_extension'));
        self::assertSame('<p>a  b</p>', (new ChatPreviewRenderer($drop))->render($document));
    }

    public function testDeclaredLinkSupportWinsOverTheInheritedStyle(): void
    {
        $registry = new FlavorRegistry();
        $child = ChatFlavor::fromArray(
            ['id' => 'no-links', 'nodes' => ['link' => ['support' => 'none', 'fallback' => 'drop']]],
            $registry->get('slack'),
        );
        $grandchild = ChatFlavor::fromArray(['id' => 'no-links-either'], $child);
        $document = Carve::parse('a [site](https://a.org)');

        self::assertSame("a\n", (new ChatRenderer($child))->render($document));
        self::assertSame("a\n", (new ChatRenderer($grandchild))->render($document));
        self::assertSame('<p>a </p>', (new ChatPreviewRenderer($child))->render($document));
        self::assertTrue($registry->get('discord-bot')->supports('link'));
    }

    public function testReplacedParentReachesAChildThatWasReadBefore(): void
    {
        $registry = new FlavorRegistry();
        $document = Carve::parse('*Hi*');
        self::assertSame("**Hi**\n", (new ChatRenderer($registry->get('discord-bot')))->render($document));

        $registry->register(ChatFlavor::fromArray(
            ['id' => 'discord', 'nodes' => ['strong' => ['support' => 'native', 'open' => 'B(', 'close' => ')']]],
            $registry->get('discord'),
        ));

        self::assertSame("B(Hi)\n", (new ChatRenderer($registry->get('discord-bot')))->render($document));
    }

    public function testAppendixLeavesExtensionsInPlace(): void
    {
        $flavor = ChatFlavor::fromArray(
            ['id' => 'notes', 'nodes' => ['inline_extension' => ['support' => 'none', 'fallback' => 'appendix']]],
            (new FlavorRegistry())->get('slack'),
        );

        $document = Carve::parse("a :spoiler[first] :spoiler[second] b[^x]\n\n[^x]: note");

        self::assertSame("a first second b[1]\n\n[1] note\n", (new ChatRenderer($flavor))->render($document));
    }

    public function testPlainExtensionEntryAppliesToTheSpoilerPreview(): void
    {
        $flavor = ChatFlavor::fromArray(
            ['id' => 'bars', 'nodes' => ['inline_extension' => ['support' => 'native', 'open' => '||', 'close' => '||']]],
            (new FlavorRegistry())->get('slack'),
        );
        $document = Carve::parse(':spoiler[x]');

        self::assertSame("||x||\n", (new ChatRenderer($flavor))->render($document));
        self::assertSame('<p><span class="spoiler">x</span></p>', (new ChatPreviewRenderer($flavor))->render($document));
    }

    public function testUnsupportedLinkFollowsItsFallbackInMessageAndPreview(): void
    {
        $document = Carve::parse('[first](https://a.org) [second](https://b.org)');
        $anchor = static fn (string $url): string => '<a href="' . $url . '" rel="nofollow noopener" target="_blank">' . $url . '</a>';
        $cases = [
            'unwrap' => ['{content}', "first second\n", '<p>first second</p>'],
            'appendix' => ['{content} ({url})', "first second\n", '<p>first second</p>'],
            'inline' => [
                '{content} ({url})',
                "first (https://a.org) second (https://b.org)\n",
                '<p>first (' . $anchor('https://a.org') . ') second (' . $anchor('https://b.org') . ')</p>',
            ],
        ];

        foreach ($cases as $fallback => [$template, $message, $preview]) {
            $flavor = ChatFlavor::fromArray(
                ['id' => $fallback, 'nodes' => ['link' => ['support' => 'none', 'fallback' => $fallback, 'template' => $template]]],
                (new FlavorRegistry())->get('slack'),
            );

            self::assertSame($message, (new ChatRenderer($flavor))->render($document), $fallback);
            self::assertSame($preview, (new ChatPreviewRenderer($flavor))->render($document), $fallback);
        }
    }
}
