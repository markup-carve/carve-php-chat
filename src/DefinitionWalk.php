<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use Closure;
use MarkupCarve\Carve\Node;

/**
 * Visits the nodes among which definitions stand, in document order and also inside includes and containers.
 *
 * @internal
 */
final class DefinitionWalk
{
    /**
     * The nodes no include stands inside, as carve-php's snippet registry skips them.
     *
     * @var array<string, true>
     */
    private const LEAVES = [
        'paragraph' => true,
        'heading' => true,
        'code_block' => true,
        'comment' => true,
        'raw_block' => true,
        'thematic_break' => true,
        'line_block' => true,
        'snippet_definition' => true,
        'snippet_use' => true,
        'cell_paragraph' => true,
        'link_reference_definition' => true,
        'abbreviation_def' => true,
        'citation_definition' => true,
        'frontmatter' => true,
    ];

    /**
     * @param array<mixed> $list Nodes, or slot arrays of nodes.
     * @param array<int> $scope The include scope chain, innermost first; 0 is the document.
     * @param \Closure(\MarkupCarve\Carve\Node, array<int>): void $visit
     * @param int $depth
     */
    public static function walk(array $list, array $scope, Closure $visit, int $depth = 0): void
    {
        if ($depth >= ChatRenderer::MAX_RENDER_DEPTH) {
            return;
        }
        foreach ($list as $item) {
            if (is_array($item)) {
                self::walk($item, $scope, $visit, $depth + 1);

                continue;
            }
            if (!$item instanceof Node) {
                continue;
            }
            $visit($item, $scope);
            if (!isset(self::LEAVES[$item->type])) {
                $inner = $item->type === 'include' ? [spl_object_id($item), ...$scope] : $scope;
                // C2-A-024: the slots of an extension come before its fallback, as the snippet registry of the engine reads them.
                $fields = isset($item->f['slots']) ? ['slots' => $item->f['slots']] + $item->f : $item->f;
                self::walk([$item->children ?? [], ...array_values($fields)], $inner, $visit, $depth + 1);
            }
        }
    }
}
