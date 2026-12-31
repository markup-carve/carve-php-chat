<?php

declare(strict_types=1);

namespace MarkupCarve\Chat;

final readonly class Escaper
{
    /**
     * Stands before a character of the text that can start a block marker until the lines of the message are known.
     * Document text cannot hold it.
     *
     * @var string
     */
    private const MARK = "\x06";

    /**
     * What the renderer writes before the text of a line: quote and list prefixes and inline delimiters. A
     * hyphen before `# ` makes small text.
     *
     * @var string
     */
    private const LINE_PREFIX = '(?: *+(?:>|[-*]|\d++\.) )*+ *+[*_~|]*+(?:-(?=\x06\# ))?';

    /**
     * @param \MarkupCarve\Chat\EscapeMechanism $mechanism
     * @param string $chars
     * @param array<string> $lineStart The markers that start a block at the start of a line when a space follows them.
     */
    public function __construct(
        private EscapeMechanism $mechanism,
        private string $chars = '',
        private array $lineStart = [],
    ) {
    }

    public function escape(string $text): string
    {
        return match ($this->mechanism) {
            EscapeMechanism::Backslash => $this->escapeBackslash($text),
            EscapeMechanism::Entities => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text),
            EscapeMechanism::None => $text,
        };
    }

    /**
     * Marks where a block marker can start in escaped text, for `finishLines()`.
     */
    public function markLineStarts(string $text): string
    {
        $chars = implode('', array_map(static fn (string $marker): string => $marker[0], $this->lineStart));

        return $this->mechanism !== EscapeMechanism::Backslash || $chars === '' || strpbrk($text, $chars) === false
            ? $text
            : (string)preg_replace('/[' . preg_quote($chars, '/') . ']/', self::MARK . '$0', $text);
    }

    /**
     * Escapes the marked block markers that start a line of the finished message.
     */
    public function finishLines(string $text): string
    {
        if (!str_contains($text, self::MARK)) {
            return $text;
        }
        // Each character of a marker has its own mark, since the nodes of the text can split it.
        $markers = array_map(
            static fn (string $marker): string => implode(self::MARK . '?', array_map(static fn (string $char): string => preg_quote($char, '/'), str_split($marker))),
            $this->lineStart,
        );
        $text = preg_replace('/^(' . self::LINE_PREFIX . ')' . self::MARK . '(?=(?:' . implode('|', $markers) . ') )/m', '$1\\\\', $text) ?? $text;

        return $this->dropLineMarks($text);
    }

    public function dropLineMarks(string $text): string
    {
        return str_replace(self::MARK, '', $text);
    }

    /**
     * Escapes content that must survive verbatim: code spans, code blocks, and
     * URLs emitted as plain text.
     *
     * Delimiter escaping must not apply - a backslash before `*` inside code
     * shows up literally, and one inside a URL changes the address. Entity
     * escaping still must, because an HTML-mode target puts this payload inside
     * real tags, where an unescaped `<` or `&` makes the message invalid.
     */
    public function escapeVerbatim(string $text): string
    {
        return match ($this->mechanism) {
            EscapeMechanism::Entities => $this->escape($text),
            EscapeMechanism::Backslash, EscapeMechanism::None => $text,
        };
    }

    private function escapeBackslash(string $text): string
    {
        if ($this->chars === '') {
            return $text;
        }

        $chars = preg_quote($this->chars, '/');

        return preg_replace('/([' . $chars . '])/', '\\\\$1', $text) ?? $text;
    }
}
