# Carve Chat Exporters

Render [Carve](https://github.com/markup-carve/carve) documents to chat-platform markup.

WhatsApp, Slack, Telegram and Discord each accept a small, mutually incompatible
subset of Markdown-like markup, with different link syntax, different escaping
rules and different length caps. This package renders a Carve document into any
of them, and tells you what could not survive the trip.

Every platform is a JSON file, not a class. Adding one costs no PHP.

## Install

```bash
composer require markup-carve/carve-php-chat
```

## Usage

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Chat\ChatRenderer;
use MarkupCarve\Chat\FlavorRegistry;

$document = Carve::parse($carveSource);
$flavor = (new FlavorRegistry())->get('slack');

echo (new ChatRenderer($flavor))->render($document);
```

`ChatRenderer` implements the 0.2 `OutputWriter` contract. Register it beside the built-in writers:

```php
$writer = new ChatRenderer($flavor);
$writers = Carve::writers()->register($writer);
echo Carve::writeTo($writer->target(), $document, null, $writers);
```

### Knowing what was lost

Chat formats cannot express most of Carve. `renderResult()` returns the text plus
a record of every degradation, so a UI can warn rather than silently mangle:

```php
$result = (new ChatRenderer($flavor))->renderResult($document);

echo $result->text;

foreach ($result->losses as $loss) {
    printf("%s:%s: %s\n", $loss->file ?? 'input', $loss->sourceLine ?? '?', $loss->reason);
}
```

`sourceLine` comes from the 0.2 tree position. `file` names the included file a node came from. For `includedBy` site names, pass the top-level file ID to `renderResult($document, "main.crv")`; each entry then gives `file`, `line`, and `column` in outermost-first order. The resolver implements `IncludeResolver` and returns a `text` and stable `id`:

```php
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;

$document = Carve::parse($source, new Options(includes: new Includes($resolver, file: 'main.crv')));
```

An include that was not expanded stays in the message as its directive and is reported as an `include` loss.

Chat and preview table writers expand merged cells with the engine's public `Carve::tableGrid()` API, so each occupied row and column slot appears in the output.

## Bundled flavors

| id | notes |
|----|-------|
| `whatsapp` | `*bold*`, `_italic_`, `~strike~`. No link markup at all, so links degrade to `text (url)`. |
| `slack` | mrkdwn. Links are `<url\|text>`. No heading syntax and no list syntax. |
| `telegram-html` | HTML parse mode: `<b> <i> <u> <s> <code> <pre> <a> <blockquote> <tg-spoiler>`. |
| `discord` | Headings and lists are native. Masked links are **not**, in user-typed messages. |
| `discord-bot` | `extends: discord`, with masked links enabled. |
| `signal` | Range-based: plain text plus style offsets. See below. |
| `telegram-entities` | Range-based variant of Telegram, for the Bot API `entities` field. |

### Why Discord has two flavors

`[text](url)` does not render in a message a human types into Discord. It renders
in bot API messages, webhook content, embeds, and DMs from a bot. Discord made
that trade-off deliberately, to stop malicious URLs hiding behind innocent text.

So pick `discord` when the output is pasted by a person, and `discord-bot` when
your bot posts it. The two files differ by one key.

## Two families of target

Chat platforms carry formatting in one of two ways, and a flavor declares which
with `output`:

- **`markup`** (the default) - formatting lives in the message string as
  delimiters. WhatsApp, Slack, Telegram `parse_mode`, Discord.
- **`ranges`** - the body is plain text and the formatting travels beside it as
  offsets. Signal, Telegram's `entities` field, Slack Block Kit.

Signal is the clearest case: its documentation states that Markdown "is not
supported at this time and is not planned". Formatting is applied by selecting
text in the UI, so a typed `*bold*` stays literally `*bold*` - but the message
still *displays* as bold, because the style rides along separately.

A range-based flavor names a `style` per node instead of delimiters:

```json
"strong": { "support": "native", "style": "BOLD" }
```

A node the target cannot represent natively may still declare a `style`, so it
degrades *and* carries the styling. Signal has no heading syntax, but a heading
should not flatten to unremarkable text:

```json
"heading": { "support": "none", "fallback": "inline", "template": "{content}", "style": "BOLD" }
```

`ChatResult` then carries the spans:

```php
$result = (new ChatRenderer($registry->get('signal')))->renderResult($document);

$result->text;             // "Shipped bold and em." - no delimiters
$result->rangesToArray();  // [['start' => 8, 'length' => 4, 'style' => 'BOLD'], ...]
```

### Offsets are counted in a declared unit

`offsets` is `utf16` (default), `utf8` or `codepoints`. This is not a detail to
guess at - Telegram documents its entity offsets in UTF-16 code units, so a
character outside the BMP counts as two:

| unit | `start` of the bold span in `👍 *bold*` |
|------|------|
| `utf16` | 3 |
| `utf8` | 5 |
| `codepoints` | 2 |

Measuring in the wrong unit shifts every range after the first such character.

### Styles that carry more than a name

Once the delimiters are gone, the body has no room for a URL or a language, so
the range carries them:

```php
$result->rangesToArray();
// [
//   ['start' => 0,  'length' => 4, 'style' => 'text_link', 'url' => 'https://e.com/a'],
//   ['start' => 6,  'length' => 6, 'style' => 'blockquote'],
//   ['start' => 14, 'length' => 7, 'style' => 'pre', 'language' => 'php'],
// ]
```

Ranges are not limited to inline marks: `blockquote` and `pre` cover whole
blocks, so a range-based body needs no `> ` prefix and no fence.

Style names are the target's own, so `rangesToArray()` is close to what its API
wants. Telegram calls the fields `type`, `offset` and `length`, so a caller
renames three keys rather than deriving anything.

## Custom flavors

A flavor is data. To add Matrix, Zulip, Google Chat or an internal tool, write a
JSON file - no PHP:

```json
{
  "id": "zulip",
  "label": "Zulip",
  "verified": "2026-07-21",
  "limits": { "message": 10000 },
  "link": { "style": "markdown" },
  "escape": { "mechanism": "backslash", "chars": "*_`" },
  "nodes": {
    "paragraph": { "support": "native" },
    "text":      { "support": "native" },
    "strong":    { "support": "native", "open": "**", "close": "**" },
    "emphasis":  { "support": "native", "open": "*",  "close": "*" },
    "code":      { "support": "native", "open": "`",  "close": "`" },
    "link":      { "support": "native" }
  }
}
```

```php
$flavor = (new FlavorRegistry())->fromJsonFile('/path/to/zulip.json');
```

Node types not listed are treated as unsupported and degrade via their fallback.

### Extensions

An extension is addressed by a qualified key, so a flavor maps that one
extension rather than claiming every extension at once. Carve's spoiler is an
extension, and several targets have a real spoiler of their own:

```json
"inline_extension:spoiler": { "support": "native", "open": "||", "close": "||" }
```

An extension without an entry of its own follows the plain `inline_extension` entry.
One that a registered extension claims, such as a glossary term, writes the text of
its fallback.

A div that names itself keeps that name as a leading label, because chat has no
box to draw around it: `::: warning` becomes a `Warning:` line, and a titled
`::: details "More info"` becomes `More info:`. Without it a warning arrives as
unlabelled prose.

Note that `highlight` (`{=mark=}`) is **not** a spoiler. Highlight emphasizes,
a spoiler conceals; mapping one onto the other inverts what the author meant.
No target has a highlight, so it keeps its Carve markup.

### Deriving from an existing flavor

`extends` merges a parent, with the child's keys winning, so a tweak is a few
lines rather than a full restatement. A node entry you declare **replaces** the
inherited one outright, so state it fully - otherwise a key you did not restate
(a parent's `template`, say) would stay in charge:

```json
{
  "id": "slack-internal",
  "label": "Slack (internal)",
  "extends": "slack",
  "nodes": {
    "heading": { "support": "none", "fallback": "inline", "template": "*{content}*" }
  }
}
```

## Schema

Keyed by Carve 0.2 AST type strings. Node fields live in `MarkupCarve\Carve\Node::$f`; flavor support remains an output policy and does not alter parsing.

| field | values |
|-------|--------|
| `support` | `native`, `none` |
| `fallback` | `unwrap`, `carve`, `inline`, `codeblock`, `appendix`, `drop` |
| `link.style` | `none`, `markdown`, `slackPipe`, `html` |
| `escape.mechanism` | `backslash`, `entities`, `none` |
| `escape.chars` | with `backslash`: the characters that get a backslash in all text |
| `escape.line_start` | with `backslash`: markers such as `#` or `>` that get a backslash only where text starts a line with one and a space |
| `output` | `markup` (default), `ranges` |
| `offsets` | `utf16` (default), `utf8`, `codepoints` - the unit of range offsets and of the message length |
| `style` | style name per node, range-based only (e.g. `BOLD`) |
| `task_checked`, `task_open` | on `list_item`: the box written before a task item (default `☑` and `☐`); an empty string drops it and reports a `list_item` loss |

Template placeholders: `{content}`, `{url}`, `{alt}`, `{title}`, `{hashes}`.

Fallback meanings:

- `unwrap` - emit the children, drop the markup
- `carve` - keep Carve's own delimiters, so an inexpressible mark stays visible
  (`{=highlighted=}`, `{^sup^}`) instead of flattening into ordinary text
- `inline` - emit via `template`, e.g. `{alt} ({url})`
- `codeblock` - flatten to a column-aligned monospace block (tables)
- `appendix` - leave a `[1]` marker and emit the content at the end, numbered by
  first use (footnotes). A definition nothing references is left out, and a
  reference without a definition stays `[^key]`
- `drop` - omit entirely

Each flavor carries a `verified` date, and individual nodes may carry `since`,
because platform syntax changes. Discord added headings and lists in 2023;
Telegram added expandable blockquote in Bot API 7.3.

## Message length

Flavors declare `limits.message`, counted in the unit that `offsets` names: UTF-16
code units unless the flavor says otherwise. Exceeding it records a loss; the text is
returned whole and is **not** split. Splitting formatted text correctly (never
inside a fence, never orphaning a `**`) is a separate problem.
