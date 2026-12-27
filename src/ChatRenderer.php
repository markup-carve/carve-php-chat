<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

use Closure;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Output\OutputWriter;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use Normalizer;
use WeakMap;

final class ChatRenderer implements OutputWriter
{
    /**
     * @var int
     */
    public const MAX_RENDER_DEPTH = 512;

    /**
     * Stands on a blank line of code or of a line block until the blank lines between blocks are normalized. Document text cannot hold it.
     *
     * @var string
     */
    private const BLANK_LINE = "\x05";

    /**
     * @var array<\MarkupCarve\Chat\Loss>
     */
    private array $losses = [];

    /**
     * Each note by its number, with the include scope chain and the active snippets its body renders under.
     *
     * @var array<int, array{\MarkupCarve\Carve\Node, array<int>, array<string, true>}>
     */
    private array $appendix = [];

    /**
     * The number of each referenced footnote definition by its object id.
     *
     * @var array<int, int>
     */
    private array $footnoteNumbers = [];

    /**
     * Each footnote definition with its include scope chain, by include scope and key.
     *
     * @var array<int, array<string, array{\MarkupCarve\Carve\Node, array<int>}>>
     */
    private array $footnotes = [];

    /**
     * @var array<int, string>
     */
    private array $styleNames = [];

    /**
     * @var array<int, array<string, string>>
     */
    private array $styleData = [];

    private int $markerId = 0;

    private int $depth = 0;

    private bool $rangeMode = false;

    private bool $verbatim = false;

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $positions = [];

    /**
     * @var array<int, array<array{file: string, line: int, column: int}>>
     */
    private array $includeSites = [];

    /**
     * Each definition with its include scope chain, innermost first.
     *
     * @var array<string, array{\MarkupCarve\Carve\Node, array<int>}>
     */
    private array $snippets = [];

    /**
     * @var array<string, true>
     */
    private array $activeSnippets = [];

    /**
     * The include scope chain of the content being rendered, innermost first; in a snippet, of its definition.
     *
     * @var array<int>
     */
    private array $scope = [];

    private int $snippetNodes = 0;

    /**
     * Set while headings are indexed, so their text is read without spending the snippet budgets.
     */
    private bool $indexing = false;

    private int $snippetBytes = 0;

    private int $snippetByteBudget = 0;

    /**
     * Link reference definitions by include scope and key, for references a snippet copies unresolved.
     *
     * @var array<int, array<string, \MarkupCarve\Carve\Node>>
     */
    private array $references = [];

    /**
     * Heading fragments by their folded text, for a reference a snippet copies that no definition names.
     *
     * @var array<string, string>
     */
    private array $headings = [];

    private XrefLabels $xrefLabels;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Document, \MarkupCarve\Chat\XrefLabels>
     */
    private WeakMap $xrefCache;

    /**
     * @var array
     */
    /**
     * @var array<string, array{string, string}>
     */
    private const CARVE_DELIMITERS = [
        'emphasis' => ['/', '/'],
        'strong' => ['*', '*'],
        'underline' => ['{_', '_}'],
        'strike' => ['{~', '~}'],
        'superscript' => ['{^', '^}'],
        'subscript' => ['{,', ',}'],
        'highlight' => ['{=', '=}'],
        'insert' => ['{+', '+}'],
        'delete' => ['{-', '-}'],
    ];

    public function __construct(private readonly ChatFlavor $flavor)
    {
        $this->xrefCache = new WeakMap();
    }

    public function target(): string
    {
        return 'chat-' . $this->flavor->id();
    }

    public function write(Document $tree, ?Options $options = null): string
    {
        return $this->render($tree, $options?->includes?->file);
    }

    public function render(Document|Node $document, ?string $sourceFile = null): string
    {
        return $this->renderResult($document, $sourceFile)->text;
    }

    public function renderResult(Document|Node $document, ?string $sourceFile = null): ChatResult
    {
        $fragment = $document instanceof Node && $document->type !== 'document';
        $typedDocument = match (true) {
            $document instanceof Document => $document,
            $fragment => Carve::parse(''),
            default => TypedTree::fromInternal($document, null),
        };
        $document = $document instanceof Document ? TypedSources::internal($document) : $document;
        $this->xrefLabels = $this->xrefCache[$typedDocument] ?? new XrefLabels($typedDocument);
        $this->xrefCache[$typedDocument] = $this->xrefLabels;
        $this->losses = $this->appendix = $this->footnoteNumbers = $this->footnotes = [];
        $this->styleNames = $this->styleData = [];
        $this->markerId = $this->depth = 0;
        $this->rangeMode = $this->flavor->output() === OutputMode::Ranges;
        $this->positions = [];
        $this->includeSites = [];
        $this->snippets = $this->activeSnippets = $this->references = $this->headings = [];
        $this->scope = [0];
        $this->snippetNodes = $this->snippetBytes = 0;
        $sourceBytes = $document->f['srcByteLength'] ?? 0;
        $this->snippetByteBudget = max(self::SNIPPET_TEXT_BYTES, (is_int($sourceBytes) ? $sourceBytes : 0) * 8);
        $this->collectSnippets($document->children ?? [], [0]);
        $this->indexPositions($document, $fragment ? null : json_decode(Carve::encodeTree($typedDocument), true), $sourceFile);
        $text = $this->renderNode($document);
        if ($this->appendix !== []) {
            $lines = [];
            // A note body can add further notes while this runs.
            for ($number = 1; isset($this->appendix[$number]); $number++) {
                [$note, $this->scope, $this->activeSnippets] = $this->appendix[$number];
                if ($note->type === 'footnote') {
                    $this->recordLoss($note, Fallback::Appendix);
                }
                $lines[] = '[' . $number . '] ' . trim($this->children($note));
            }
            $text = rtrim($text) . "\n\n" . implode("\n", $lines);
        }
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
        $text = str_replace(self::BLANK_LINE, '', trim($text)) . "\n";
        $ranges = [];
        if ($this->rangeMode) {
            [$text, $ranges] = $this->extractRanges($text);
        }
        $limit = $this->flavor->messageLimit();
        if ($limit !== null && strlen($text) > $limit) {
            $this->losses[] = new Loss('document', null, Fallback::Unwrap, sprintf('Rendered message length %d exceeds limit %d.', strlen($text), $limit));
        }

        return new ChatResult($text, $this->losses, $ranges);
    }

    private function renderNode(Node $node): string
    {
        if ($this->depth >= self::MAX_RENDER_DEPTH) {
            return '';
        }
        $this->depth++;
        try {
            return $this->renderNodeInner($node) . $this->caption($node);
        } finally {
            $this->depth--;
        }
    }

    /**
     * C2-B-147: the caption of a block, which stands in a field of its host.
     */
    private function caption(Node $node): string
    {
        $caption = $node->f['caption'] ?? null;
        if (!$caption instanceof Node) {
            return '';
        }
        // C2-N-074: an expansion gives the caption of the include to the block it becomes.
        $expanded = $node->type === 'include' && $node->children !== null;
        $dropped = !$this->flavor->supports($node->type) && $this->flavor->fallbackEnum($node->type) === Fallback::Drop;

        return $expanded || $dropped ? '' : $this->renderNode($caption);
    }

    private function renderNodeInner(Node $node): string
    {
        $type = $node->type;
        $directive = LeafText::unexpandedInclude($node);
        if ($directive !== null) {
            $this->recordLoss($node, Fallback::Carve, 'The include was not expanded.');

            return $this->escapeText($directive) . "\n\n";
        }
        if ($type === 'document') {
            return $this->children($node);
        }
        if ($type === 'include') {
            $outerScope = $this->scope;
            $this->scope = [spl_object_id($node), ...$outerScope];
            $content = $this->children($node);
            $this->scope = $outerScope;

            return $content;
        }
        if ($type === 'footnote' && $this->goesToAppendix($node)) {
            return '';
        }
        if ($type === 'snippet_definition') {
            return '';
        }
        if ($type === 'snippet_use') {
            return $this->snippetUse($node);
        }
        if ($type === 'inline_extension') {
            $key = $this->entryKey($node);
            if (!$this->flavor->supports($key)) {
                return $this->fallback($node);
            }
            $content = $this->children($node);
            if ($this->rangeMode) {
                return $this->markStyled($key, $content);
            }
            $config = $this->flavor->emission($key) ?? [];

            return ($config['open'] ?? '') . $content . ($config['close'] ?? '');
        }
        if (!$this->flavor->supports($type)) {
            return $this->fallback($node);
        }
        $value = $this->value($node);

        return match ($type) {
            'paragraph' => $this->children($node) . "\n\n",
            'cell_paragraph', 'table_cell', 'table_row', 'table_head', 'table_body', 'table_foot', 'list_item', 'section', 'figure', 'figure_group' => $this->children($node),
            'heading' => $this->heading($node),
            'code_block' => $this->codeBlock($node),
            'raw_block' => $this->stripControls($value) . "\n\n",
            'comment' => '',
            'block_quote' => $this->quote($node),
            'list' => $this->list($node),
            'definition_list' => $this->children($node) . "\n",
            'definition_term' => $this->children($node) . "\n",
            'definition_description' => '  ' . trim($this->children($node)) . "\n",
            'thematic_break' => "---\n\n",
            'div', 'admonition', 'directive' => $this->div($node),
            'block_extension' => $this->extension($node),
            'leaf_extension' => $this->children($node) . "\n\n",
            'table' => $this->table($node),
            'line_block' => $this->lineBlock($node),
            'footnote' => '[' . $this->escapeText((string)($node->f['key'] ?? '')) . ']: ' . trim($this->children($node)) . "\n",
            'caption' => trim($this->children($node)) . "\n\n",
            'text', 'escaped_text', 'smart_punctuation', 'critic_comment', 'literal_inline' => $this->escapeText($value),
            'code', 'math' => $this->code($node),
            'image' => $this->image($node),
            'mention' => $this->mention($node),
            'tag' => $this->escapeText((string)LeafText::of($node)),
            'link' => $this->link($node),
            'non_breaking_space' => "\u{00A0}",
            'hard_break', 'soft_break' => "\n",
            'cell_wrap' => ' ',
            'strong', 'emphasis', 'underline', 'strike', 'highlight', 'insert', 'delete', 'superscript', 'subscript', 'span', 'inline_footnote' => $this->delimited($node),
            'symbol' => ':' . $this->escapeText((string)($node->f['name'] ?? '')) . ':',
            'footnote_ref' => $this->escapeText($this->footnoteRef($node)),
            'heading_ref' => '</#' . $this->escapeText((string)($node->f['target'] ?? '')) . '>',
            'caption_number' => (string)($node->f['n'] ?? '#'),
            'raw_inline', 'raw_text' => $this->flavor->escaper()->escape($this->stripControls($value)),
            'substitution' => $this->substitution($node),
            default => $this->content($node),
        };
    }

    /**
     * The flavor entry of a node: for an inline extension its own, else that of every inline extension.
     */
    private function entryKey(Node $node): string
    {
        $key = $node->type . ':' . ($node->f['name'] ?? '');

        return $node->type === 'inline_extension' && $this->flavor->emission($key) !== null ? $key : $node->type;
    }

    private function fallback(Node $node): string
    {
        $type = $this->entryKey($node);
        $fallback = $this->flavor->fallbackEnum($type);
        $this->recordLoss($node, $fallback);
        $content = match (true) {
            $fallback === Fallback::Drop => '',
            $type === 'footnote_ref' && $fallback === Fallback::Inline => $this->template($node, $this->escapeText($this->footnoteRef($node))),
            $type === 'footnote_ref' => $this->escapeText($this->footnoteRef($node)),
            $fallback === Fallback::CodeBlock => $type === 'table' ? $this->table($node) : $this->fence(trim($this->children($node))),
            // An extension or a link gets no marker, so its content stays in place.
            $fallback === Fallback::Appendix => in_array($node->type, ['inline_extension', 'link'], true) ? $this->children($node) : $this->appendix($node),
            $fallback === Fallback::Carve => $this->carve($node),
            $fallback === Fallback::Inline => $this->inlineFallback($node),
            $fallback === Fallback::Unwrap => $this->unwrap($node),
        };
        if ($this->rangeMode && $content !== '') {
            $trimmed = rtrim($content, "\n");

            return $this->markStyled($type, $trimmed) . substr($content, strlen($trimmed));
        }

        return $content;
    }

    private function recordLoss(Node $node, Fallback $fallback, ?string $reason = null): void
    {
        $position = $this->positions[spl_object_id($node)] ?? [];
        $this->losses[] = new Loss($node->type, $position['startLine'] ?? null, $fallback, $reason ?? sprintf('Node "%s" is not native in %s.', $this->entryKey($node), $this->flavor->id()), $node->file, $this->includeSites[spl_object_id($node)] ?? null);
    }

    private function unwrap(Node $node): string
    {
        return match ($node->type) {
            'list' => $this->list($node),
            'div', 'admonition', 'directive' => $this->div($node),
            'link', 'image' => $this->inlineFallback($node),
            'line_block' => $this->lineBlock($node),
            'definition_list' => $this->children($node) . "\n",
            'definition_term', 'definition_description' => trim($this->children($node)) . "\n",
            'mention' => $this->mention($node),
            'tag' => '#' . $this->escapeText((string)($node->f['name'] ?? '')),
            'comment', 'raw_block' => '',
            'code_block', 'code', 'math', 'raw_inline', 'raw_text', 'citation_group' => $this->escapeText($this->value($node)),
            'table_head', 'table_body', 'table_foot', 'cell_paragraph', 'table_cell', 'table_row', 'list_item' => $this->children($node),
            'block_extension' => $this->extension($node),
            'leaf_extension' => $this->children($node) . "\n\n",
            'xref' => $this->escapeText($this->xrefLabels->text($node)),
            default => $this->content($node),
        };
    }

    /**
     * C2-H-201: the floor of the derived-text budget, as `Expander::budgetOf()` sets it.
     *
     * @var int
     */
    private const SNIPPET_TEXT_BYTES = 1000000;

    /**
     * The node fields a copy writes into the message, which the text budget counts.
     *
     * @var array<string>
     */
    private const WRITTEN_FIELDS = ['value', 'href', 'src', 'title', 'tooltip', 'alt', 'text', 'key', 'raw'];

    /**
     * The nodes no include stands inside, as carve-php's snippet registry skips them.
     *
     * @var array<string, true>
     */
    private const HOLDS_NO_SNIPPET = [
        'paragraph' => true,
        'heading' => true,
        'code_block' => true,
        'comment' => true,
        'raw_block' => true,
        'thematic_break' => true,
        'line_block' => true,
        'snippet_use' => true,
        'cell_paragraph' => true,
        'link_reference_definition' => true,
        'abbreviation_def' => true,
        'citation_definition' => true,
        'frontmatter' => true,
    ];

    /**
     * C2-N-090: the first definition of a name in document order wins, also from an include inside a container.
     *
     * @param array<mixed> $list Nodes, or slot arrays of nodes.
     * @param array<int> $scope The include scope chain, innermost first; 0 is the document.
     * @param int $depth
     */
    private function collectSnippets(array $list, array $scope, int $depth = 0): void
    {
        if ($depth >= self::MAX_RENDER_DEPTH) {
            return;
        }
        foreach ($list as $item) {
            if (is_array($item)) {
                $this->collectSnippets($item, $scope, $depth + 1);

                continue;
            }
            if (!$item instanceof Node) {
                continue;
            }
            if ($item->type === 'footnote') {
                $this->footnotes[$scope[0]][(string)($item->f['key'] ?? '')] ??= [$item, $scope];
            }
            if ($item->type === 'snippet_definition') {
                $this->snippets[(string)($item->f['name'] ?? '')] ??= [$item, $scope];
            } elseif ($item->type === 'link_reference_definition') {
                $this->references[$scope[0]][(string)($item->f['key'] ?? '')] ??= $item;
            } elseif ($item->type === 'heading') {
                $attrs = $item->f['attrs'] ?? null;
                $id = $attrs instanceof Attrs ? $attrs->get('id') : null;
                $id ??= $item->f['generatedId'] ?? null;
                if (is_string($id) && $id !== '') {
                    $this->indexing = true;
                    try {
                        $text = $this->plainNodes($item->children ?? []);
                    } finally {
                        $this->indexing = false;
                    }
                    $this->headings[self::labelKey($text)] ??= '#' . $id;
                }
            } elseif (!isset(self::HOLDS_NO_SNIPPET[$item->type])) {
                $inner = $item->type === 'include' ? [spl_object_id($item), ...$scope] : $scope;
                $this->collectSnippets([$item->children ?? [], ...array_values($item->f)], $inner, $depth + 1);
            }
        }
    }

    /**
     * An unknown or recursive use stays the literal directive, as the HTML render keeps it, and so does a use past
     * the core expansion limits (C2-N-093, C2-H-201): the nesting depth, the copied nodes and the copied text.
     */
    private function snippetUse(Node $node): string
    {
        $content = $this->expandSnippet($node, fn (Node $definition): string => $this->children($definition))
            ?? $this->escapeText($this->snippetLiteral($node));

        return ($node->f['mode'] ?? 'inline') === 'block' ? $content . "\n\n" : $content;
    }

    private function snippetLiteral(Node $node): string
    {
        return '{{ $' . (string)($node->f['name'] ?? '') . ' }}';
    }

    /**
     * Renders the definition of a use with `$render`, or gives null where the use stays literal.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \Closure(\MarkupCarve\Carve\Node): string $render
     */
    private function expandSnippet(Node $node, Closure $render): ?string
    {
        $name = (string)($node->f['name'] ?? '');
        [$definition, $scope] = $this->snippets[$name] ?? [null, []];
        if ($definition === null || isset($this->activeSnippets[$name]) || count($this->activeSnippets) >= SnippetExpander::DEPTH) {
            return null;
        }
        [$nodes, $bytes] = $this->measure($definition->children ?? [], $scope);
        if ($this->snippetNodes + $nodes > SnippetExpander::NODES || $this->snippetBytes + $bytes > $this->snippetByteBudget) {
            return null;
        }
        $this->snippetNodes += $nodes;
        $this->snippetBytes += $bytes;
        $this->activeSnippets[$name] = true;
        $outerScope = $this->scope;
        $this->scope = $scope;
        try {
            return $render($definition);
        } finally {
            unset($this->activeSnippets[$name]);
            $this->scope = $outerScope;
        }
    }

    /**
     * The node count and the UTF-8 bytes of the written fields below `$nodes`, with the destinations and titles that
     * their unresolved references take from `$scope`.
     *
     * @param array<mixed> $nodes
     * @param array<int> $scope
     *
     * @return array{int, int}
     */
    private function measure(array $nodes, array $scope): array
    {
        $count = $bytes = 0;
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            $inner = $node->children ?? [];
            foreach (['pairs', 'base', 'annotation'] as $slot) {
                $inner = [...$inner, ...(is_array($node->f[$slot] ?? null) ? $node->f[$slot] : [])];
            }
            [$innerCount, $innerBytes] = $this->measure($inner, $scope);
            $count += 1 + $innerCount;
            $bytes += $innerBytes;
            $reference = $this->reference($node, $scope);
            foreach (self::WRITTEN_FIELDS as $field) {
                $own = $node->f[$field] ?? null;
                $taken = $reference?->f[$field] ?? null;
                $bytes += (is_string($own) ? strlen($own) : 0) + (is_string($taken) ? strlen($taken) : 0);
            }
        }

        return [$count, $bytes];
    }

    /**
     * The link reference definition an unresolved reference reaches from `$scope`.
     *
     * C2-N-054: a reference reaches the definitions of its own file, else of the nearest including file.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param array<int> $scope
     */
    private function reference(Node $node, array $scope): ?Node
    {
        if (isset($node->f['href']) || isset($node->f['src']) || ($node->f['namespace'] ?? '') !== 'link') {
            return null;
        }
        $key = (string)($node->f['key'] ?? '');
        foreach ($scope as $id) {
            if (isset($this->references[$id][$key])) {
                return $this->references[$id][$key];
            }
        }

        return null;
    }

    /**
     * A field of a link or image; inside a snippet copy, which the parse left unresolved, from its definition.
     */
    private function linkField(Node $node, string $field): string
    {
        // A resolved reference carries the title of its definition as `tooltip`.
        $value = $node->f[$field] ?? ($field === 'title' ? $node->f['tooltip'] ?? null : null);
        if ($value === null && $this->activeSnippets !== []) {
            $reference = $this->reference($node, $this->scope);
            $value = $reference?->f[match ($field) {
                'src' => 'href',
                'title' => 'tooltip',
                default => $field,
            }] ?? null;
            // C2-I-081, C2-I-084: a full or collapsed reference that no definition names reaches a heading of that text.
            if ($reference === null && $field === 'href' && $node->type === 'link' && ($node->f['refForm'] ?? '') !== 'shortcut') {
                $value = $this->headings[self::labelKey((string)($node->f['key'] ?? ''))] ?? null;
            }
        }

        return is_string($value) ? $value : '';
    }

    /**
     * C2-I-079 folds the white space of a label and keeps its case; C2-I-084 compares it with a heading in NFC.
     */
    private static function labelKey(string $label): string
    {
        $folded = trim((string)preg_replace('/\s+/u', ' ', $label));

        return (string)(Normalizer::normalize($folded) ?: $folded);
    }

    /**
     * The content of a node, also where its fields hold it.
     */
    private function content(Node $node): string
    {
        return match ($node->type) {
            // An address: a delimiter escape inside it would change it.
            'autolink' => $this->flavor->escaper()->escapeVerbatim($this->stripControls((string)LeafText::of($node))),
            'abbreviation', 'math' => $this->escapeText((string)LeafText::of($node)),
            'ruby' => LeafText::ruby($node, $this->renderNodes(...)),
            default => $this->children($node),
        };
    }

    private function inlineFallback(Node $node): string
    {
        $content = trim($this->content($node));
        if ($node->type === 'heading') {
            return $this->template($node, $content, str_repeat('#', min(3, (int)($node->f['level'] ?? 1)))) . "\n\n";
        }

        return $this->template($node, $content);
    }

    private function carve(Node $node): string
    {
        $content = $this->content($node);
        $pair = self::CARVE_DELIMITERS[$node->type] ?? null;

        return $pair === null || $content === '' ? $content : $pair[0] . $content . $pair[1];
    }

    private function delimited(Node $node): string
    {
        $content = $this->children($node);
        $config = $this->flavor->emission($node->type) ?? [];
        if (is_string($config['template'] ?? null)) {
            return $this->template($node, $content);
        }
        if ($this->rangeMode) {
            return $this->markStyled($node->type, $content);
        }

        return ($config['open'] ?? '') . $content . ($config['close'] ?? '');
    }

    private function heading(Node $node): string
    {
        $content = trim((string)preg_replace('/\s*\n\s*/', ' ', $this->children($node)));

        return $this->template($node, $content, str_repeat('#', min(3, (int)($node->f['level'] ?? 1)))) . "\n\n";
    }

    /**
     * @param array<string> $lines
     */
    private function verbatimLines(array $lines): string
    {
        return implode("\n", array_map(static fn (string $line): string => $line === '' ? self::BLANK_LINE : $line, $lines));
    }

    private function codeBlock(Node $node): string
    {
        // C2-B-222: the value ends with the line feed that the closing fence stands behind.
        $value = $this->stripControls((string)preg_replace('/\n\z/', '', $this->value($node)));
        $content = $value === '' ? '' : $this->verbatimLines(explode("\n", $this->flavor->escaper()->escapeVerbatim($value)));
        if ($this->rangeMode) {
            $data = [];
            if (is_string($node->f['syntax'] ?? null)) {
                $data['language'] = $node->f['syntax'];
            }

            return $this->markStyled('code_block', $content, $data) . "\n\n";
        }

        return $this->fence($content, (string)($node->f['syntax'] ?? ''));
    }

    private function code(Node $node): string
    {
        $content = $this->flavor->escaper()->escapeVerbatim($this->stripControls($this->value($node)));
        if ($this->rangeMode) {
            return $this->markStyled($node->type, $content);
        }
        $config = $this->flavor->emission($node->type) ?? [];
        $open = (string)($config['open'] ?? '`');
        $close = (string)($config['close'] ?? $open);
        if ($open !== '' && str_contains($content, $open)) {
            $open = $close = str_repeat($open[0], max(strlen($open), $this->longestRun($content, $open[0]) + 1));
        }

        return $open . $content . $close;
    }

    private function fence(string $content, string $language = ''): string
    {
        if ($this->rangeMode && $this->flavor->styleFor('code_block') !== null) {
            return $this->markStyled('code_block', $content, $language === '' ? [] : ['language' => $language]) . "\n\n";
        }
        $config = $this->flavor->emission('code_block') ?? [];
        $open = (string)($config['open'] ?? '```');
        $close = (string)($config['close'] ?? $open);
        if (str_starts_with($open, '`') && $open === str_repeat('`', strlen($open))) {
            $open = $close = str_repeat('`', max(strlen($open), $this->longestRun($content, '`') + 1));
        }

        // Behind an HTML tag the language would be part of the code.
        $info = $open === '' || $open[0] === '<' ? '' : $language;

        return $open . $info . "\n" . $content . "\n" . $close . "\n\n";
    }

    private function longestRun(string $text, string $char): int
    {
        preg_match_all('/' . preg_quote($char, '/') . '+/', $text, $matches);

        return max(array_map('strlen', $matches[0] ?: ['']));
    }

    private function quote(Node $node): string
    {
        $content = trim($this->children($node));
        $config = $this->flavor->emission('block_quote') ?? [];
        if ($this->rangeMode && $this->flavor->styleFor('block_quote') !== null) {
            return $this->markStyled('block_quote', $content) . "\n\n";
        }
        if (is_string($config['template'] ?? null)) {
            return $this->template($node, $content) . "\n\n";
        }
        if (isset($config['open'], $config['close'])) {
            return $config['open'] . $content . $config['close'] . "\n\n";
        }
        $prefix = (string)($config['prefix'] ?? '> ');

        return implode("\n", array_map(static fn (string $line): string => $prefix . $line, explode("\n", $content))) . "\n\n";
    }

    private function list(Node $node): string
    {
        $config = $this->flavor->emission('list') ?? [];
        $ordered = ($node->f['marker']['kind'] ?? '') !== 'bullet';
        $number = (int)($node->f['marker']['start'] ?? 1);
        $out = '';
        foreach ($node->children ?? [] as $item) {
            if ($item->type !== 'list_item') {
                continue;
            }
            $prefix = $ordered ? str_replace('{number}', (string)$number++, (string)($config['ordered'] ?? '{number}. ')) : (string)($config['bullet'] ?? '- ');
            $content = $this->taskBox($item) . trim($this->itemContent($node, $item));
            $lines = explode("\n", $content);
            $first = array_shift($lines);
            $out .= $prefix . $first . "\n";
            foreach ($lines as $line) {
                $out .= ($line === '' || $line === self::BLANK_LINE ? '' : str_repeat(' ', mb_strwidth($prefix))) . $line . "\n";
            }
        }

        return $out . "\n";
    }

    /**
     * A sublist of a tight list stands without blank lines in its item.
     */
    private function itemContent(Node $list, Node $item): string
    {
        $out = '';
        $tight = ($list->f['spacing'] ?? '') === 'tight';
        $afterList = false;
        foreach ($item->children ?? [] as $child) {
            $isList = $child->type === 'list';
            if ($tight && ($isList || $afterList) && $out !== '') {
                $out = rtrim($out, "\n") . "\n";
            }
            $out .= $this->renderNode($child);
            $afterList = $isList;
        }

        return $out;
    }

    /**
     * C2-H-032: only the `x` mark is checked; every other task mark writes the open box.
     */
    private function taskBox(Node $item): string
    {
        $task = $item->f['task'] ?? null;
        if (!is_array($task)) {
            return '';
        }
        $checked = ($task['mark'] ?? ' ') === 'x';
        $config = $this->flavor->emission('list_item') ?? [];
        $box = (string)($config[$checked ? 'task_checked' : 'task_open'] ?? ($checked ? "\u{2611}" : "\u{2610}"));
        if ($box === '') {
            $position = $this->positions[spl_object_id($item)] ?? [];
            $this->losses[] = new Loss('list_item', $position['startLine'] ?? null, Fallback::Drop, sprintf('Task state of "list_item" is not written in %s.', $this->flavor->id()), $item->file, $this->includeSites[spl_object_id($item)] ?? null);

            return '';
        }

        return $this->escapeText($box) . ' ';
    }

    private function div(Node $node): string
    {
        $title = $node->f['title'] ?? null;
        $label = is_array($title) ? $this->plainNodes($title) : (string)($node->f['label'] ?? $node->f['kind'] ?? '');
        $attrs = $node->f['attrs'] ?? null;
        if ($label === '' && $attrs instanceof Attrs) {
            $label = (string)($attrs->get('title') ?? $attrs->get('label') ?? '');
        }
        if ($label === '' && is_array($attrs)) {
            $label = (string)($attrs['title'] ?? $attrs['label'] ?? '');
        }

        // The title stands above the body, so its notes are numbered first.
        $heading = $label === '' ? '' : $this->escapeText(ucfirst($label)) . ":\n";

        return $heading . $this->children($node);
    }

    private function extension(Node $node): string
    {
        if (($node->f['name'] ?? '') === 'carve.tabs') {
            $out = '';
            foreach ($node->f['slots']['tabs'] ?? [] as $tab) {
                if (!$tab instanceof Node) {
                    continue;
                }
                $title = $this->plainNodes($tab->f['slots']['title'] ?? []);
                $body = $this->renderNodes($tab->f['slots']['body'] ?? []);
                $out .= $this->escapeText($title) . ":\n" . $body;
            }

            return $out;
        }

        return $this->renderNodes($node->f['fallback'] ?? []);
    }

    /**
     * @param array<mixed> $nodes
     */
    private function renderNodes(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if ($node instanceof Node) {
                $out .= $this->renderNode($node);
            }
        }

        return $out;
    }

    private function lineBlock(Node $node): string
    {
        $lines = [];
        foreach ($node->children ?? [] as $child) {
            $lines[] = trim($this->renderNode($child), "\n");
        }

        return $this->verbatimLines($lines) . "\n\n";
    }

    private function link(Node $node): string
    {
        $content = $this->children($node);
        $url = $this->stripControls($this->linkField($node, 'href'));
        if ($url === '' || !$this->safeUrl($url)) {
            return $content;
        }
        if ($this->rangeMode && $this->flavor->styleFor('link') !== null) {
            return $this->markStyled('link', $content, ['url' => $url]);
        }

        return match ($this->flavor->linkStyle()) {
            LinkStyle::Markdown => '[' . str_replace(['\\', '[', ']'], ['\\\\', '\[', '\]'], $content) . '](' . $this->escapeMarkdownDestination($url, $this->linkField($node, 'title') === '' ? null : $this->linkField($node, 'title')) . ')',
            LinkStyle::SlackPipe => '<' . $this->escapeSlackUrl($url) . '|' . $content . '>',
            LinkStyle::Html => '<a href="' . $this->escapeHtmlAttribute($url) . '">' . $content . '</a>',
            LinkStyle::None => $this->template($node, $content),
        };
    }

    private function image(Node $node): string
    {
        return $this->template($node, '');
    }

    private function mention(Node $node): string
    {
        $target = (string)($node->f['target'] ?? $node->f['name'] ?? '');

        return $target === '' ? $this->children($node) : '@' . $this->escapeText($target);
    }

    private function substitution(Node $node): string
    {
        return $this->children($node);
    }

    /**
     * Collects a node as the next note and gives the marker of an inline note.
     */
    private function appendix(Node $node): string
    {
        $number = $this->addNote($node, $this->scope, $this->activeSnippets);

        return $node->type === 'inline_footnote' ? '[' . $number . ']' : '';
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<int> $scope
     * @param array<string, true> $activeSnippets
     */
    private function addNote(Node $node, array $scope, array $activeSnippets): int
    {
        $number = count($this->appendix) + 1;
        $this->appendix[$number] = [$node, $scope, $activeSnippets];

        return $number;
    }

    private function goesToAppendix(Node $node): bool
    {
        return !$this->flavor->supports($node->type) && $this->flavor->fallbackEnum($node->type) === Fallback::Appendix;
    }

    /**
     * C2-N-055: a reference reaches the note of its own file, else of the nearest including file. C2-I-088: without
     * one it stays as typed.
     *
     * Notes are numbered by first use in the message, so a snippet copy, which the parse left unnumbered, takes part.
     */
    private function footnoteRef(Node $node): string
    {
        $key = (string)($node->f['key'] ?? '');
        foreach ($this->scope as $id) {
            if (!isset($this->footnotes[$id][$key])) {
                continue;
            }
            [$definition, $scope] = $this->footnotes[$id][$key];
            if (!$this->goesToAppendix($definition)) {
                return '[' . $key . ']';
            }

            return '[' . ($this->footnoteNumbers[spl_object_id($definition)] ??= $this->addNote($definition, $scope, [])) . ']';
        }

        return '[^' . $key . ']';
    }

    private function table(Node $node): string
    {
        $table = TypedTree::fromEncoded((new TreeEncoder())->encode($node, null));
        if (!$table instanceof Table) {
            return '';
        }
        $rows = [];
        foreach (Carve::tableGrid($table) as $row) {
            $cells = [];
            foreach ($row->cells as $cell) {
                $cells[] = $cell === null ? '' : trim($this->plain(TypedTree::toInternal($cell)));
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

        return $this->fence($this->flavor->escaper()->escapeVerbatim($this->verbatimLines($lines)));
    }

    private function plain(Node $node): string
    {
        if ($node->type === 'snippet_use' && $this->indexing) {
            return $this->snippetLiteral($node);
        }
        if ($node->type === 'snippet_use') {
            return $this->expandSnippet($node, fn (Node $definition): string => $this->plainNodes($definition->children ?? []))
                ?? $this->snippetLiteral($node);
        }
        if (in_array($node->type, ['footnote_ref', 'inline_footnote'], true)) {
            if ($this->indexing) {
                return '';
            }
            if (!$this->flavor->supports($node->type) && $this->flavor->fallbackEnum($node->type) === Fallback::Drop) {
                $this->recordLoss($node, Fallback::Drop);

                return '';
            }
        }
        if ($node->type === 'footnote_ref') {
            return $this->footnoteRef($node);
        }
        if ($node->type === 'inline_footnote' && $this->goesToAppendix($node)) {
            $this->recordLoss($node, Fallback::Appendix);

            return $this->appendix($node);
        }
        if (in_array($node->type, ['text', 'escaped_text', 'code', 'raw_text'], true)) {
            return $this->value($node);
        }
        if ($node->type === 'smart_punctuation') {
            return $this->value($node);
        }
        if ($node->type === 'xref') {
            return $this->xrefLabels->text($node);
        }
        if (in_array($node->type, ['cell_wrap', 'soft_break', 'hard_break'], true)) {
            return ' ';
        }
        if ($this->indexing && in_array($node->type, ['symbol', 'citation_group'], true)) {
            return '';
        }
        if ($node->type === 'ruby') {
            return LeafText::ruby($node, $this->plainNodes(...));
        }
        $leaf = LeafText::of($node);
        if ($leaf !== null) {
            return $leaf;
        }
        $out = '';
        foreach ($node->children ?? [] as $child) {
            $out .= $this->plain($child);
        }

        return $out;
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

    private function children(Node $node): string
    {
        $out = '';
        $children = $node->children ?? [];
        foreach ($children as $index => $child) {
            if ($child->type === 'soft_break' && ($children[$index + 1]->type ?? '') === 'comment') {
                continue;
            }
            if ($child->type === 'delete' && ($children[$index + 1]->type ?? '') === 'insert') {
                $content = $this->children($child);
                $strike = $this->flavor->emission('strike') ?? [];
                $out .= $this->rangeMode
                    ? $this->markStyled('strike', $content)
                    : ($strike['open'] ?? '{~') . $content . ($strike['close'] ?? '~}');
                $out .= ' ' . $this->children($children[$index + 1]);

                continue;
            }
            if ($child->type === 'insert' && ($children[$index - 1]->type ?? '') === 'delete') {
                continue;
            }
            $out .= $this->renderNode($child);
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string, mixed>|null $encoded
     * @param string|null $sourceFile
     * @param array<array{file: string, line: int, column: int}> $sites
     */
    private function indexPositions(Node $node, ?array $encoded, ?string $sourceFile = null, array $sites = []): void
    {
        $this->positions[spl_object_id($node)] = $encoded['pos'] ?? [];
        if ($sites !== []) {
            $this->includeSites[spl_object_id($node)] = $sites;
        }
        if ($node->type === 'include' && is_string($node->f['file'] ?? null)) {
            $sites[] = [
                'file' => $sourceFile ?? '',
                'line' => (int)($encoded['pos']['startLine'] ?? 1),
                'column' => (int)($encoded['pos']['startColumn'] ?? 1),
            ];
            $sourceFile = $node->f['file'];
        }
        foreach ($node->children ?? [] as $index => $child) {
            $this->indexPositions($child, $encoded['children'][$index] ?? null, $sourceFile, $sites);
        }
        if (($node->f['caption'] ?? null) instanceof Node) {
            $this->indexPositions($node->f['caption'], $encoded['caption'] ?? null, $sourceFile, $sites);
        }
    }

    private function value(Node $node): string
    {
        if ($node->type === 'smart_punctuation') {
            return (string)($node->f['glyph'] ?? '');
        }

        return (string)($node->f['value'] ?? $node->f['raw'] ?? '');
    }

    private function template(Node $node, string $content, string $hashes = ''): string
    {
        $config = $this->flavor->emission($this->entryKey($node)) ?? [];
        $template = (string)($config['template'] ?? '{content}');
        $url = $this->linkField($node, 'href') ?: $this->linkField($node, 'src');
        $alt = (string)($node->f['alt'] ?? '');
        if ($url === '' || !$this->safeUrl($url)) {
            $template = str_replace([' ({url})', '({url})'], '', $template);
            $url = '';
        }

        return strtr($template, [
            '{content}' => $content,
            '{url}' => $this->flavor->escaper()->escapeVerbatim($this->stripControls($url)),
            '{alt}' => $this->escapeText($alt),
            '{title}' => $this->escapeText($this->linkField($node, 'title')),
            '{hashes}' => $hashes,
        ]);
    }

    private function safeUrl(string $url): bool
    {
        return preg_match('#^(https?://|mailto:|/|\#)#i', trim($url)) === 1;
    }

    private function escapeText(string $content): string
    {
        $content = $this->stripControls($content);

        return $this->verbatim ? $this->flavor->escaper()->escapeVerbatim($content) : $this->flavor->escaper()->escape($content);
    }

    /**
     * @return array{string, array<\MarkupCarve\Chat\StyleRange>}
     */
    private function extractRanges(string $text): array
    {
        $clean = '';
        $open = [];
        $spans = [];
        $offset = 0;
        $length = strlen($text);

        while ($offset < $length) {
            $plain = strcspn($text, "\x01\x03", $offset);
            if ($plain > 0) {
                $clean .= substr($text, $offset, $plain);
                $offset += $plain;

                continue;
            }

            $isOpen = $text[$offset] === "\x01";
            $end = strpos($text, $isOpen ? "\x02" : "\x04", $offset);
            if ($end === false) {
                $clean .= $text[$offset];
                $offset++;

                continue;
            }

            $id = (int)substr($text, $offset + 1, $end - $offset - 1);
            $offset = $end + 1;

            if ($isOpen) {
                $open[$id] = strlen($clean);

                continue;
            }

            if (!isset($open[$id], $this->styleNames[$id])) {
                continue;
            }

            $start = $open[$id];
            unset($open[$id]);
            if (strlen($clean) > $start) {
                $spans[] = [$start, strlen($clean) - $start, $this->styleNames[$id], $this->styleData[$id] ?? []];
            }
        }

        // Same start: the longer span is the outer one and must open first, or
        // the preview would nest them inside out.
        usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $b[1] <=> $a[1]);

        $ranges = [];
        foreach ($spans as [$start, $len, $style, $data]) {
            $ranges[] = new StyleRange(
                start: $this->countUnits(substr($clean, 0, $start)),
                length: $this->countUnits(substr($clean, $start, $len)),
                style: $style,
                data: $data,
            );
        }

        return [$clean, $ranges];
    }

    /**
     * Measures a string in the flavor's offset unit.
     *
     * Telegram documents its entity offsets in UTF-16 code units, so a
     * character outside the BMP counts as two. Measuring in the wrong unit
     * shifts every range that follows such a character.
     */
    private function countUnits(string $text): int
    {
        return match ($this->flavor->offsetUnit()) {
            OffsetUnit::Utf8 => strlen($text),
            OffsetUnit::Codepoints => mb_strlen($text, 'UTF-8'),
            OffsetUnit::Utf16 => (int)(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) / 2),
        };
    }

    /**
     * Wraps content in marker sentinels so its offsets can be recovered once
     * the whole message is assembled.
     *
     * The renderer concatenates return values, so a node cannot know its
     * absolute position while it renders. Control characters other than tab
     * and newline are stripped from all document text, so these markers can
     * never collide with content.
     */

    /**
     * @param string $nodeType
     * @param string $content
     * @param array<string, string> $data
     */
    private function markStyled(string $nodeType, string $content, array $data = []): string
    {
        $style = $this->flavor->styleFor($nodeType);
        if ($style === null || $content === '') {
            return $content;
        }

        $id = $this->markerId++;
        $this->styleNames[$id] = $style;
        $this->styleData[$id] = $data;

        return "\x01" . $id . "\x02" . $content . "\x03" . $id . "\x04";
    }

    private function escapeMarkdownDestination(string $url, ?string $title): string
    {
        $destination = strtr($url, [
            ' ' => '%20',
            '(' => '%28',
            ')' => '%29',
            '<' => '%3C',
            '>' => '%3E',
        ]);
        if ($title === null) {
            return $destination;
        }

        return $destination . ' "' . str_replace(['\\', '"'], ['\\\\', '\\"'], $this->stripControls($title)) . '"';
    }

    private function escapeSlackUrl(string $url): string
    {
        return str_replace(['&', '<', '>', '|'], ['&amp;', '&lt;', '&gt;', '%7C'], $url);
    }

    private function escapeHtmlAttribute(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function stripControls(string $text): string
    {
        return (string)preg_replace('/(?!\x{0009}|\x{000A})\p{Cc}/u', '', $text);
    }
}
