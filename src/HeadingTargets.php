<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;

/**
 * Where the headings that the parse linked to are after the snippets are expanded.
 *
 * @internal
 */
final class HeadingTargets
{
    /**
     * The place of the heading of each fragment in the parse; null where headings share it.
     *
     * @var array<string, int|null>
     */
    private array $parsed = [];

    /**
     * The place of the first heading of each fragment after the expansion.
     *
     * @var array<string, int>
     */
    private array $expanded = [];

    /**
     * The fragments that a heading has before and after the expansion.
     *
     * @var array<string, true>
     */
    private array $unchanged = [];

    /**
     * Whether a snippet writes a part of the heading, by its place.
     *
     * @var array<int, bool>
     */
    private array $usesSnippet = [];

    /**
     * @param array<int, \MarkupCarve\Carve\Node> $headings The headings of the document by their place.
     * @param array<int, string> $before The fragment of each heading without the expansion.
     * @param array<int, string> $after The fragment of each heading after it.
     */
    public function __construct(array $headings, array $before, private readonly array $after)
    {
        foreach ($after as $place => $fragment) {
            $this->expanded[$fragment] ??= $place;
            $this->usesSnippet[$place] = SnippetExpander::holds($headings[$place], false);
            $id = Resolver::idOf($headings[$place]);
            // In details the parse gives the id to the slot, but chat shows the fallback.
            $parsed = $id === null ? $before[$place] ?? null : '#' . $id;
            if ($parsed === null) {
                continue;
            }
            $this->parsed[$parsed] = array_key_exists($parsed, $this->parsed) ? null : $place;
            if ($parsed === $fragment) {
                $this->unchanged[$fragment] = true;
            }
        }
    }

    /**
     * The fragment, where a heading still has it: a link to it works, also when the text of the heading changed.
     */
    public function unchanged(string $fragment): ?string
    {
        return isset($this->unchanged[$fragment]) ? $fragment : null;
    }

    /**
     * Whether a snippet gives a reference another heading, or its heading the text.
     *
     * @param string $before The destination that the resolver finds before the expansion.
     * @param string|null $after The destination that it finds after the expansion.
     */
    public function isChanged(string $before, ?string $after): bool
    {
        $heading = $this->parsed[$before] ?? null;
        $found = $after === null ? null : $this->expanded[$after] ?? null;

        return $heading === null || $found !== $heading || $this->usesSnippet[$heading];
    }

    /**
     * The destination of a reference that the resolver does not find as the parse did, because the tree lacks a setting
     * of the parse, such as the quotes of an engine tree. The reference keeps its heading, unless a snippet changes the
     * text of that heading or gives another one the same text.
     *
     * @param string $fragment The destination in the parse.
     * @param string|null $resolved The destination that the resolver finds after the expansion.
     * @param bool $isDefined Whether the reference stands in a snippet.
     */
    public function follow(string $fragment, ?string $resolved, bool $isDefined): ?string
    {
        $heading = $this->parsed[$fragment] ?? null;
        if ($heading === null) {
            $isShared = array_key_exists($fragment, $this->parsed);

            return $resolved ?? ($isDefined && $isShared ? null : $fragment);
        }
        if ($resolved === null && $this->usesSnippet[$heading]) {
            return $isDefined ? null : $this->unchanged($fragment);
        }
        $found = $resolved === null ? null : $this->expanded[$resolved] ?? null;
        if ($this->usesSnippet[$heading] || ($found !== null && $this->usesSnippet[$found])) {
            return $resolved;
        }

        return $this->after[$heading];
    }
}
