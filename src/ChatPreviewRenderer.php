<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\TableGrid;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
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

    private int $depth = 0;

    private XrefLabels $xrefLabels;

    private ?Document $fragmentDocument = null;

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

            return trim($this->children($document));
        }

        $typed = $document instanceof Document ? $document : TypedTree::fromInternal($document, null);
        $this->xrefLabels = $this->xrefCache[$typed] ?? new XrefLabels($typed);
        $this->xrefCache[$typed] = $this->xrefLabels;
        $origin = TypedSources::origin($typed);
        $internal = $origin?->snippets === false
            ? TypedSources::internal($typed)
            : $this->expanded($typed);

        return trim($this->children($internal));
    }

    private function expanded(Document $typed): Node
    {
        if (isset($this->previewCache[$typed])) {
            return $this->previewCache[$typed];
        }
        $internal = Extensions::copy(TypedSources::internal($typed));
        SnippetExpander::expand($internal, false);
        if ($this->hasUnresolvedReference($internal)) {
            $internal = Engine::renderView(TypedSources::input($typed));
        }

        return $this->previewCache[$typed] = $internal;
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

        $opens = [];
        $closes = [];
        foreach ($result->ranges as $range) {
            $tags = $this->tagsForRange($range);
            if ($tags === null) {
                continue;
            }
            $opens[$this->byteOffset($text, $range->start)][] = $tags[0];
            $closes[$this->byteOffset($text, $range->start + $range->length)][] = $tags[1];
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

    /**
     * Converts an offset in the flavor's unit to a byte offset into the body.
     */
    private function byteOffset(string $text, int $offset): int
    {
        return match ($this->flavor->offsetUnit()) {
            OffsetUnit::Utf8 => $offset,
            OffsetUnit::Codepoints => strlen((string)mb_substr($text, 0, $offset, 'UTF-8')),
            OffsetUnit::Utf16 => strlen((string)mb_convert_encoding(
                substr((string)mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'), 0, $offset * 2),
                'UTF-8',
                'UTF-16LE',
            )),
        };
    }

    private function children(Node $node): string
    {
        $out = '';
        $children = $node->children ?? [];
        foreach ($children as $index => $child) {
            if ($child->type === 'soft_break' && ($children[$index + 1]->type ?? '') === 'comment') {
                continue;
            }
            $out .= $this->node($child);
        }

        return $out;
    }

    private function node(Node $node): string
    {
        if ($this->depth >= self::MAX_RENDER_DEPTH) {
            return '';
        }
        $this->depth++;
        try {
            return $this->nodeInner($node) . $this->caption($node);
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
        if (isset(self::MARK_TAGS[$type])) {
            $inner = $this->children($node);
            if (!$this->flavor->supports($type)) {
                return $inner;
            }
            $tag = self::MARK_TAGS[$type];

            return '<' . $tag . '>' . $inner . '</' . $tag . '>';
        }

        return match ($type) {
            'text', 'escaped_text', 'literal_inline' => $this->escape((string)($node->f['value'] ?? '')),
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
            default => $this->leaf($node),
        };
    }

    private function includeNode(Node $node): string
    {
        $directive = LeafText::unexpandedInclude($node);

        return $directive === null ? $this->children($node) : '<p>' . $this->escape($directive) . '</p>';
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
            $out .= '<div>&gt; ' . $this->children($child) . '</div>';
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
            $out .= $child->type === 'paragraph' ? $this->children($child) . $this->caption($child) : $this->node($child);
        }

        return $out;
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
        if (in_array($node->type, ['text', 'code', 'escaped_text'], true)) {
            return (string)($node->f['value'] ?? '');
        }
        if ($node->type === 'smart_punctuation') {
            return (string)($node->f['glyph'] ?? '');
        }
        if ($node->type === 'xref') {
            return $this->xrefLabels->text($node);
        }
        if ($node->type === 'snippet_use') {
            return '{{ $' . (string)($node->f['name'] ?? '') . ' }}';
        }
        if (in_array($node->type, ['cell_wrap', 'soft_break', 'hard_break'], true)) {
            return ' ';
        }
        if ($node->type === 'ruby') {
            return LeafText::ruby($node, $this->plainNodes(...));
        }
        $leaf = LeafText::of($node);
        if ($leaf !== null) {
            return $leaf;
        }

        return $this->plainNodes($node->children ?? []);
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
