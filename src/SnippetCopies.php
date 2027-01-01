<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Expander;

/**
 * C2-N-091: the one snippet pass of the engine over a copy of the document, and which uses its budgets refused there. A
 * message renders the definition at each use, in an order of its own, so it takes the decisions from here.
 *
 * @internal
 */
final class SnippetCopies
{
    /**
     * @var array<string, string>
     */
    private const REASONS = [
        'derived-text-budget' => 'The snippet was not expanded: the derived text budget is used up.',
        'snippet-node-budget' => 'The snippet was not expanded: the snippet node limit is reached.',
    ];

    /**
     * Each budget that refused a use, as its reason and the first use it refused, null where the tree has no positions.
     *
     * @var array<string, \MarkupCarve\Carve\Node|null>
     */
    private array $refusals = [];

    /**
     * The id of each use of the document in the paths.
     *
     * @var array<int, int>
     */
    private array $ids = [];

    /**
     * The uses that were expanded, each with those inside its copy; empty where no budget refused a use.
     *
     * @var array<int, array<mixed>>
     */
    private array $copied = [];

    /**
     * Expands the snippets of `$tree`, a copy of `$original`.
     */
    public function __construct(Node $original, Node $tree)
    {
        $uses = self::uses($tree);
        self::expand($tree);
        $refused = [];
        foreach (Expander::losses($tree) as [$code, $use]) {
            if (isset(self::REASONS[$code])) {
                $refused[self::REASONS[$code]] ??= spl_object_id($use);
            }
        }
        if ($refused === []) {
            return;
        }
        $originals = [];
        foreach (self::uses($original) as $index => $use) {
            // The caption of an include stands for the same caption of the block it becomes.
            $authored = $uses[$index]->layout['snippetAuthoredUse'] ?? $uses[$index];
            $this->ids[spl_object_id($use)] = spl_object_id($authored);
            $originals[spl_object_id($authored)] ??= $use;
        }
        $this->refusals = array_map(static fn (int $id): ?Node => $originals[$id] ?? null, $refused);
        $pending = [$tree];
        while ($pending !== []) {
            $node = array_pop($pending);
            if (isset($node->layout['renderOrigin'])) {
                $this->add($node->layout['renderOrigin']);
            }
            array_push($pending, ...Walk::allKids($node));
        }
    }

    /**
     * Whether the copies of all uses fit the budgets, with the addresses of their references. A copy costs the same
     * wherever it stands, except in a fallback, so a tree of only the definitions and uses tells it without a copy of
     * the document.
     */
    public static function fits(Node $original): bool
    {
        $definitions = [];
        foreach (Expander::registry($original) as [$definition]) {
            $definitions[] = $definition = Extensions::copy($definition);
            self::weigh($definition);
        }
        if ($definitions === []) {
            return true;
        }
        $tree = new Node($original->type);
        $tree->f = array_intersect_key($original->f, ['srcByteLength' => true]);
        $tree->layout = array_intersect_key($original->layout, ['jsonByteLength' => true]);
        $tree->children = $definitions;
        $pending = [$original];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node->type === 'snippet_definition') {
                continue;
            }
            if ($node->type === 'snippet_use') {
                $tree->children[] = $node;
            } elseif (isset($node->f['fallback']) && Expander::holds($node, false)) {
                return false;
            }
            array_push($pending, ...Walk::allKids($node));
        }
        self::expand($tree);

        return array_intersect_key(self::REASONS, array_flip(array_column(Expander::losses($tree), 0))) === [];
    }

    /**
     * Makes the snippet pass count the addresses below `$node`, which it drops from a copied reference. It counts
     * strings, whatever their field.
     */
    private static function weigh(Node $node): void
    {
        $node->f[ReferenceAddresses::WEIGHT] = array_intersect_key($node->f, array_flip(ReferenceAddresses::FIELDS));
        foreach (Walk::allKids($node) as $kid) {
            self::weigh($kid);
        }
    }

    private static function expand(Node $tree): void
    {
        Expander::expand($tree, false, (new EngineOptions())->semanticKeys, origins: true);
    }

    /**
     * Whether a budget refused the last use of `$path`, a use and those inside its copies, outermost first.
     *
     * @param array<int> $path The object ids in the original document.
     */
    public function refuses(array $path): bool
    {
        if ($this->refusals === []) {
            return false;
        }
        $copied = $this->copied;
        foreach ($path as $use) {
            $copied = $copied[$this->ids[$use] ?? $use] ?? null;
            if (!is_array($copied)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Node|null>
     */
    public function refusals(): array
    {
        return $this->refusals;
    }

    /**
     * @param array<string, mixed> $origin
     *
     * @return array<mixed> The uses inside the copy.
     */
    private function &add(array $origin): array
    {
        if (is_array($origin['parent'] ?? null)) {
            $copied = &$this->add($origin['parent']);
        } else {
            $copied = &$this->copied;
        }
        $inner = &$copied[spl_object_id($origin['use'])];
        $inner ??= [];

        return $inner;
    }

    /**
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function uses(Node $root): array
    {
        $uses = [];
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node->type === 'snippet_use') {
                $uses[] = $node;
            }
            array_push($pending, ...Walk::allKids($node));
        }

        return $uses;
    }
}
