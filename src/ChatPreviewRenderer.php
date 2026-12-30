<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use Closure;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\TableGrid;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use ReflectionMethod;
use WeakMap;

final class ChatPreviewRenderer
{
    /**
     * @var int
     */
    public const MAX_RENDER_DEPTH = 512;

    /**
     * @var array
     */
    /**
     * @var array<string, string>
     */
    private const MARK_TAGS = [
        'strong' => 'strong',
        'emphasis' => 'em',
        'strike' => 's',
        'underline' => 'u',
        'highlight' => 'mark',
        'insert' => 'ins',
        'delete' => 'del',
    ];

    /**
     * @var string
     */
    private const SPOILER_KEY = 'inline_extension:spoiler';

    /**
     * The blocks that hold a label or their content in fields.
     *
     * @var array<string>
     */
    private const LABELED = ['div', 'admonition', 'directive', 'block_extension'];

    /**
     * The nodes that the message does not send to the drop or the appendix fallback, or that handle both themselves.
     *
     * @var array<string>
     */
    private const OWN_FALLBACK = ['include', 'snippet_definition', 'snippet_use', 'footnote', 'footnote_ref', 'inline_footnote', 'inline_extension', 'link', 'list_item'];

    /**
     * @var string
     */
    private const BLOCK_TAG = '~<(?:p|div|ul|ol|li|blockquote|pre|h[1-6])\b~';

    private int $depth = 0;

    private XrefLabels $xrefLabels;

    private ?Document $fragmentDocument = null;

    private Footnotes $footnotes;

    /**
     * The include scope chain of the content being rendered, innermost first; 0 is the document.
     *
     * @var array<int>
     */
    private array $scope = [0];

    /**
     * The scope chain inside each include by its object id.
     *
     * @var array<int, array<int>>
     */
    private array $includeScopes = [];

    /**
     * The tree whose definitions are not indexed yet; only a reference or a snippet copy needs them.
     */
    private ?Node $unindexed = null;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Document, \MarkupCarve\Chat\XrefLabels>
     */
    private WeakMap $xrefCache;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Document, \MarkupCarve\Carve\Node>
     */
    private WeakMap $previewCache;

    public function __construct(private readonly ChatFlavor $flavor)
    {
        $this->xrefCache = new WeakMap();
        $this->previewCache = new WeakMap();
    }

    public function render(Document|Node $document): string
    {
        $this->depth = 0;
        $this->fragmentDocument = null;
        if ($this->flavor->output() === OutputMode::Ranges) {
            return $this->renderFromRanges((new ChatRenderer($this->flavor))->renderResult($document));
        }
        if ($document instanceof Node && $document->type !== 'document') {
            $this->fragmentDocument = Carve::parse('');
            $this->xrefLabels = new XrefLabels($this->fragmentDocument);

            return $this->renderTree($document);
        }

        $typed = $document instanceof Document ? $document : TypedTree::fromInternal($document, null);
        $this->xrefLabels = $this->xrefCache[$typed] ?? new XrefLabels($typed);
        $this->xrefCache[$typed] = $this->xrefLabels;
        $origin = TypedSources::origin($typed);
        $internal = $origin?->snippets === false
            ? TypedSources::internal($typed)
            : $this->expanded($typed);

        return $this->renderTree($internal);
    }

    private function renderTree(Node $root): string
    {
        $this->footnotes = new Footnotes($this->flavor);
        $this->includeScopes = [[0]];
        $this->unindexed = $root;
        $this->scope = [0];
        try {
            $out = in_array($root->type, self::LABELED, true) ? $this->node($root) : $this->children($root);
            foreach ($this->footnotes->notes() as $number => [$note, $scope]) {
                $this->scope = $scope;
                $out .= $this->note($note, '[' . $number . '] ');
            }

            return trim($out);
        } finally {
            // Both hold nodes, which would keep the tree alive as long as this renderer.
            $this->unindexed = null;
            $this->footnotes = new Footnotes($this->flavor);
        }
    }

    private function indexDefinitions(): void
    {
        $root = $this->unindexed;
        if ($root === null) {
            return;
        }
        $this->unindexed = null;
        DefinitionWalk::walk($root->children ?? [], [0], function (Node $node, array $scope): void {
            if ($node->type === 'footnote') {
                $this->footnotes->define($node, $scope);
            } elseif ($node->type === 'include') {
                $this->includeScopes[spl_object_id($node)] = [spl_object_id($node), ...$scope];
            }
        });
    }

    private function note(Node $note, string $marker): string
    {
        $blocks = $note->children ?? [];
        $first = $blocks[0] ?? null;
        if ($first !== null && $first->type === 'paragraph') {
            return '<p>' . $this->escape($marker) . $this->paragraphContent($first) . '</p>' . $this->caption($first) . $this->nodes(array_slice($blocks, 1));
        }
        $content = $this->children($note);
        if ($note->type === 'footnote' || preg_match(self::BLOCK_TAG, $content) === 1) {
            return '<p>' . $this->escape(rtrim($marker)) . '</p>' . $content;
        }

        return '<p>' . $this->escape($marker) . $content . '</p>';
    }

    /**
     * Renders a snippet copy in the scope of the file that defines the snippet.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \Closure(\MarkupCarve\Carve\Node): string $render
     */
    private function scoped(Node $node, Closure $render): string
    {
        $this->indexDefinitions();
        $origin = $node->layout['snippetOriginScope'] ?? 0;
        $outerScope = $this->scope;
        $this->scope = $this->includeScopes[$origin] ?? $outerScope;
        try {
            return $render($node);
        } finally {
            $this->scope = $outerScope;
        }
    }

    private function expanded(Document $typed): Node
    {
        if (isset($this->previewCache[$typed])) {
            return $this->previewCache[$typed];
        }
        $internal = Extensions::copy(TypedSources::internal($typed));
        $this->expandSnippets($internal);
        if ($this->hasUnresolvedReference($internal)) {
            $internal = Engine::renderView(TypedSources::input($typed));
        }

        return $this->previewCache[$typed] = $internal;
    }

    /**
     * From Carve PHP 0.2.4 the snippet pass requires the semantic span keys of the render.
     */
    private function expandSnippets(Node $tree): void
    {
        $arguments = [$tree, false];
        if ((new ReflectionMethod(SnippetExpander::class, 'expand'))->getNumberOfRequiredParameters() > 2) {
            $arguments[] = (new EngineOptions())->semanticKeys;
        }
        SnippetExpander::expand(...$arguments);
    }

    private function hasUnresolvedReference(Node $node): bool
    {
        if (
            ($node->type === 'link' || $node->type === 'image')
            && isset($node->f['refForm'])
            && !isset($node->f[$node->type === 'image' ? 'src' : 'href'])
        ) {
            return true;
        }
        foreach (Walk::allKids($node) as $child) {
            if ($this->hasUnresolvedReference($child)) {
                return true;
            }
        }

        return false;
    }

    private function renderFromRanges(ChatResult $result): string
    {
        $text = $result->text;

        $borders = [];
        foreach ($result->ranges as $range) {
            $borders[] = $range->start;
            $borders[] = $range->start + $range->length;
        }
        $bytes = OffsetMap::toBytes($text, $borders, $this->flavor->offsetUnit());

        $opens = [];
        $closes = [];
        foreach ($result->ranges as $range) {
            $tags = $this->tagsForRange($range);
            if ($tags === null) {
                continue;
            }
            $opens[$bytes[$range->start]][] = $tags[0];
            $closes[$bytes[$range->start + $range->length]][] = $tags[1];
        }

        $out = '';
        $length = strlen($text);
        $cuts = array_unique([0, ...array_keys($opens), ...array_keys($closes), $length]);
        sort($cuts);
        $from = 0;
        foreach ($cuts as $i) {
            // Escape whole runs between tag positions: a lone byte of a multibyte character is not valid UTF-8.
            $out .= $this->escape(substr($text, $from, $i - $from));
            $from = $i;
            // Close what ends here before opening what starts here, innermost
            // span first, so the tags stay balanced when spans nest.
            foreach (array_reverse($closes[$i] ?? []) as $tag) {
                $out .= $tag;
            }
            foreach ($opens[$i] ?? [] as $tag) {
                $out .= $tag;
            }
        }

        return '<div class="chat-plain">' . $out . '</div>';
    }

    /**
     * The open and close tags a styled span renders as, or null when the style
     * maps to nothing showable.
     *
     * @return array{0: string, 1: string}|null
     */
    private function tagsForRange(StyleRange $range): ?array
    {
        $nodeType = $this->nodeTypeForStyle($range->style);

        if (isset(self::MARK_TAGS[$nodeType])) {
            $tag = self::MARK_TAGS[$nodeType];

            return ['<' . $tag . '>', '</' . $tag . '>'];
        }

        return match ($nodeType) {
            self::SPOILER_KEY => ['<span class="spoiler">', '</span>'],
            'code' => ['<code>', '</code>'],
            'code_block' => ['<pre><code>', '</code></pre>'],
            'block_quote' => ['<blockquote>', '</blockquote>'],
            'link' => $this->linkOpenTag($range),
            default => null,
        };
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function linkOpenTag(StyleRange $range): ?array
    {
        $url = $this->sanitizeUrl($range->data['url'] ?? '');
        if ($url === '') {
            return null;
        }

        return ['<a href="' . $this->escape($url) . '" rel="nofollow noopener" target="_blank">', '</a>'];
    }

    /**
     * Maps a flavor's style name back to the node it came from, so the preview
     * can pick a tag for it.
     */
    private function nodeTypeForStyle(string $style): string
    {
        $candidates = array_merge(
            array_keys(self::MARK_TAGS),
            ['code', 'code_block', 'block_quote', 'link', self::SPOILER_KEY],
        );

        foreach ($candidates as $nodeType) {
            if ($this->flavor->styleFor($nodeType) === $style) {
                return $nodeType;
            }
        }

        return '';
    }

    private function children(Node $node): string
    {
        $out = '';
        $children = $node->children ?? [];
        foreach ($children as $index => $child) {
            if ($child->type === 'soft_break' && ($children[$index + 1]->type ?? '') === 'comment') {
                continue;
            }
            // The message writes such a pair by itself, without the fallbacks of the two.
            $pair = ($child->type === 'delete' && ($children[$index + 1]->type ?? '') === 'insert')
                || ($child->type === 'insert' && ($children[$index - 1]->type ?? '') === 'delete');
            $out .= $pair && !$this->flavor->supports($child->type) ? $this->children($child) : $this->node($child);
        }

        return $out;
    }

    private function node(Node $node): string
    {
        if ($this->depth >= self::MAX_RENDER_DEPTH) {
            return '';
        }
        if ($node->type === 'text') {
            return $this->escape((string)($node->f['value'] ?? ''));
        }
        $this->depth++;
        try {
            return isset($node->layout['snippetOriginScope'])
                ? $this->scoped($node, fn (Node $copy): string => $this->nodeInner($copy) . $this->caption($copy))
                : $this->nodeInner($node) . $this->caption($node);
        } finally {
            $this->depth--;
        }
    }

    private function caption(Node $node): string
    {
        $caption = $node->f['caption'] ?? null;
        $expanded = $node->type === 'include' && $node->children !== null;
        if (!$caption instanceof Node || $expanded || $this->isDropped($node) || $this->isDropped($caption)) {
            return '';
        }

        return $this->node($caption);
    }

    private function isDropped(Node $node): bool
    {
        return !$this->flavor->supports($node->type) && $this->flavor->fallbackEnum($node->type) === Fallback::Drop;
    }

    private function nodeInner(Node $node): string
    {
        $type = $node->type;
        if (!in_array($type, self::OWN_FALLBACK, true)) {
            if ($this->isDropped($node)) {
                return '';
            }
            if ($this->footnotes->goesToAppendix($node)) {
                $this->footnotes->add($node, $this->scope);

                return '';
            }
        }
        if (isset(self::MARK_TAGS[$type])) {
            $inner = $this->children($node);
            if (!$this->flavor->supports($type)) {
                return $inner;
            }
            $tag = self::MARK_TAGS[$type];

            return '<' . $tag . '>' . $inner . '</' . $tag . '>';
        }

        return match ($type) {
            'escaped_text', 'literal_inline' => $this->escape((string)($node->f['value'] ?? '')),
            'smart_punctuation' => $this->escape((string)($node->f['glyph'] ?? '')),
            'xref' => $this->escape($this->xrefLabels->text($node)),
            'snippet_definition' => '',
            'snippet_use' => $this->snippetUse($node),
            'paragraph', 'definition_term' => '<p>' . $this->children($node) . '</p>',
            'line_block' => '<p>' . implode('<br>', array_map($this->children(...), $node->children ?? [])) . '</p>',
            'caption_number' => (string)($node->f['n'] ?? '#'),
            'heading' => $this->heading($node),
            'block_quote' => $this->quote($node),
            'list' => $this->list($node),
            'list_item' => '<li>' . $this->itemContent($node) . '</li>',
            'code_block' => '<pre><code>' . $this->escape((string)preg_replace('/\n\z/', '', (string)($node->f['value'] ?? ''))) . '</code></pre>',
            'inline_extension' => $this->inlineExtension($node),
            'code' => $this->flavor->supports('code') ? '<code>' . $this->escape((string)($node->f['value'] ?? '')) . '</code>' : $this->escape((string)($node->f['value'] ?? '')),
            'table' => $this->table($node),
            'link' => $this->link($node),
            'image' => $this->image($node),
            'soft_break', 'hard_break' => '<br>',
            'cell_wrap' => ' ',
            'raw_inline', 'raw_text' => $this->escape((string)($node->f['value'] ?? '')),
            'include' => $this->includeNode($node),
            'ruby' => LeafText::ruby($node, $this->nodes(...)),
            'div', 'admonition', 'directive' => $this->labeled($node),
            'block_extension' => $this->extension($node),
            'footnote' => $this->footnote($node),
            'footnote_ref', 'inline_footnote' => $this->noteReference($node),
            default => $this->leaf($node),
        };
    }

    private function includeNode(Node $node): string
    {
        $directive = LeafText::unexpandedInclude($node);

        if ($directive !== null) {
            return '<p>' . $this->escape($directive) . '</p>';
        }
        $outerScope = $this->scope;
        $this->scope = [spl_object_id($node), ...$outerScope];
        $content = $this->children($node);
        $this->scope = $outerScope;

        return $content;
    }

    /**
     * Whether the message writes the label and the panels of a block, which only an unwrapped or a native one has.
     */
    private function showsFields(Node $node): bool
    {
        return $this->flavor->supports($node->type) || $this->flavor->fallbackEnum($node->type) === Fallback::Unwrap;
    }

    private function labeled(Node $node): string
    {
        $label = $this->showsFields($node) ? LeafText::label($node, $this->plainNodes(...)) : '';

        return ($label === '' ? '' : '<p>' . $this->escape($label) . ':</p>') . $this->children($node);
    }

    private function extension(Node $node): string
    {
        if (!$this->showsFields($node)) {
            return $this->children($node);
        }
        $tabs = LeafText::tabs($node);
        if ($tabs === null) {
            return $this->nodes($node->f['fallback'] ?? []);
        }
        $out = '';
        foreach ($tabs as $tab) {
            $out .= '<p>' . $this->escape($this->plainNodes($tab['title'])) . ':</p>' . $this->nodes($tab['body']);
        }

        return $out;
    }

    private function footnote(Node $node): string
    {
        if ($this->footnotes->goesToAppendix($node) || $this->isDropped($node)) {
            return '';
        }

        return $this->flavor->supports('footnote') ? $this->note($node, '[' . ($node->f['key'] ?? '') . ']: ') : $this->children($node);
    }

    private function noteReference(Node $node): string
    {
        $marker = $this->noteMarker($node);
        if ($marker === null) {
            return $this->children($node);
        }
        $type = $node->type;
        if ($type === 'footnote_ref' && $marker !== '' && !$this->flavor->supports($type) && $this->flavor->fallbackEnum($type) === Fallback::Inline) {
            $marker = str_replace('{content}', $marker, (string)($this->flavor->emission($type)['template'] ?? '{content}'));
        }

        return $this->escape($marker);
    }

    /**
     * The unescaped marker of a reference or an inline note, or null for an inline note whose content stays in place.
     */
    private function noteMarker(Node $node): ?string
    {
        if ($this->isDropped($node)) {
            return '';
        }
        if ($node->type === 'footnote_ref') {
            $this->indexDefinitions();

            return $this->footnotes->marker($node, $this->scope);
        }

        return $this->footnotes->goesToAppendix($node) ? '[' . $this->footnotes->add($node, $this->scope) . ']' : null;
    }

    /**
     * @param array<mixed> $nodes
     */
    private function nodes(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if ($node instanceof Node) {
                $out .= $this->node($node);
            }
        }

        return $out;
    }

    private function leaf(Node $node): string
    {
        $text = LeafText::of($node);

        return $text === null ? $this->children($node) : $this->escape($text);
    }

    private function snippetUse(Node $node): string
    {
        return $this->escape('{{ $' . (string)($node->f['name'] ?? '') . ' }}');
    }

    private function heading(Node $node): string
    {
        $inner = $this->children($node);
        if (!$this->flavor->supports('heading')) {
            $template = (string)($this->flavor->emission('heading')['template'] ?? '');

            return '<p>' . (str_contains($template, '*') || str_contains($template, '<b>') ? '<strong>' . $inner . '</strong>' : $inner) . '</p>';
        }
        $level = min(max((int)($node->f['level'] ?? 1), 1), 6);

        return '<h' . $level . '>' . $inner . '</h' . $level . '>';
    }

    private function quote(Node $node): string
    {
        if ($this->flavor->supports('block_quote')) {
            return '<blockquote>' . $this->children($node) . '</blockquote>';
        }
        $out = '';
        foreach ($node->children ?? [] as $child) {
            $out .= '<div>&gt; ' . $this->bare($child) . '</div>';
        }

        return $out;
    }

    private function list(Node $node): string
    {
        $ordered = ($node->f['marker']['kind'] ?? 'bullet') !== 'bullet';
        if (!$this->flavor->supports('list')) {
            $lines = '';
            $number = (int)($node->f['marker']['start'] ?? 1);
            foreach ($node->children ?? [] as $item) {
                $prefix = $ordered ? $number++ . '. ' : '- ';
                $lines .= '<div>' . $this->escape($prefix) . $this->itemContent($item) . '</div>';
            }

            return $lines;
        }
        $tag = $ordered ? 'ol' : 'ul';
        $start = (int)($node->f['marker']['start'] ?? 1);

        return '<' . $tag . ($ordered && $start !== 1 ? ' start="' . $start . '"' : '') . '>' . $this->children($node) . '</' . $tag . '>';
    }

    private function itemContent(Node $item): string
    {
        $out = $this->taskBox($item);
        foreach ($item->children ?? [] as $child) {
            $out .= $this->bare($child);
        }

        return $out;
    }

    /**
     * A block of an item or a quoted line, where a paragraph stands without its element.
     */
    private function bare(Node $block): string
    {
        if ($block->type !== 'paragraph') {
            return $this->node($block);
        }

        return $this->paragraphContent($block) . $this->caption($block);
    }

    private function paragraphContent(Node $paragraph): string
    {
        return isset($paragraph->layout['snippetOriginScope']) ? $this->scoped($paragraph, $this->children(...)) : $this->children($paragraph);
    }

    private function taskBox(Node $item): string
    {
        $task = $item->f['task'] ?? null;
        if (!is_array($task)) {
            return '';
        }
        $checked = ($task['mark'] ?? ' ') === 'x';
        $box = (string)(($this->flavor->emission('list_item') ?? [])[$checked ? 'task_checked' : 'task_open'] ?? ($checked ? "\u{2611}" : "\u{2610}"));

        return $box === '' ? '' : $this->escape($box) . ' ';
    }

    private function inlineExtension(Node $node): string
    {
        $key = 'inline_extension:' . ($node->f['name'] ?? '');
        if ($this->flavor->emission($key) === null) {
            $key = 'inline_extension';
        }
        if (!$this->flavor->supports($key) && $this->flavor->fallbackEnum($key) === Fallback::Drop) {
            return '';
        }
        $content = $this->children($node);

        return ($node->f['name'] ?? '') === 'spoiler' && $this->flavor->supports($key)
            ? '<span class="spoiler">' . $content . '</span>' : $content;
    }

    private function table(Node $node): string
    {
        $rows = [];
        foreach (TableGrid::expand($node) as $row) {
            $cells = [];
            foreach ($row['cells'] as $cell) {
                $cells[] = $cell === null ? '' : trim($this->plain($cell));
            }
            $rows[] = $cells;
        }
        $widths = [];
        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $widths[$i] = max($widths[$i] ?? 0, mb_strwidth($cell));
            }
        }
        $lines = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach ($row as $i => $cell) {
                $cells[] = $cell . str_repeat(' ', ($widths[$i] ?? 0) - mb_strwidth($cell));
            }
            $lines[] = rtrim(implode('  ', $cells));
        }

        return '<pre><code>' . $this->escape(implode("\n", $lines)) . '</code></pre>';
    }

    private function plain(Node $node): string
    {
        return isset($node->layout['snippetOriginScope']) ? $this->scoped($node, $this->plainInner(...)) : $this->plainInner($node);
    }

    private function plainInner(Node $node): string
    {
        return match ($node->type) {
            'text', 'code', 'escaped_text' => (string)($node->f['value'] ?? ''),
            'smart_punctuation' => (string)($node->f['glyph'] ?? ''),
            'xref' => $this->xrefLabels->text($node),
            'snippet_use' => '{{ $' . (string)($node->f['name'] ?? '') . ' }}',
            'cell_wrap', 'soft_break', 'hard_break' => ' ',
            'ruby' => LeafText::ruby($node, $this->plainNodes(...)),
            'footnote_ref', 'inline_footnote' => $this->noteMarker($node) ?? $this->plainNodes($node->children ?? []),
            default => LeafText::of($node) ?? $this->plainNodes($node->children ?? []),
        };
    }

    /**
     * @param array<mixed> $nodes
     */
    private function plainNodes(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if ($node instanceof Node) {
                $out .= $this->plain($node);
            }
        }

        return $out;
    }

    private function link(Node $node): string
    {
        $native = $this->flavor->supports('link');
        $fallback = $this->flavor->fallbackEnum('link');
        if (!$native && $fallback === Fallback::Drop) {
            return '';
        }
        $inner = $this->children($node);
        $url = (string)($node->f['href'] ?? '');
        $safe = $this->sanitizeUrl($url);
        if ($safe === '') {
            return $inner;
        }
        $anchor = '<a href="' . $this->escape($safe) . '" rel="nofollow noopener" target="_blank">';
        if ($native && $this->flavor->linkStyle() !== LinkStyle::None) {
            return $anchor . $inner . '</a>';
        }
        $template = (string)(($this->flavor->emission('link') ?? [])['template'] ?? '');
        $templated = $native || in_array($fallback, [Fallback::Inline, Fallback::Unwrap], true);

        return $templated && str_contains($template, '{url}') ? $inner . ' (' . $anchor . $this->escape($url) . '</a>)' : $inner;
    }

    private function image(Node $node): string
    {
        return $this->escape((string)($node->f['alt'] ?? '')) . ' (' . $this->escape((string)($node->f['src'] ?? '')) . ')';
    }

    private function sanitizeUrl(string $url): string
    {
        $trimmed = trim($url);

        return preg_match('#^(https?://|mailto:|/|\#)#i', $trimmed) === 1 ? $trimmed : '';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
