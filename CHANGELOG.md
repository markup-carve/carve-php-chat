# Changelog

All notable changes to this project are documented in this file.

## Unreleased

## 0.2.2 - 2026-12-30

### Fixes

- Previews of documents with snippets or includes work with Carve PHP 0.2.4, where they threw an `ArgumentCountError`. Their links and caption numbers equal those of the message, also beside an unresolved reference (#66).
- Footnote markers point at the right note. Notes are numbered by first use, inline notes get their own marker, equal keys in two included files stay apart, and a definition that nothing references is left out (#56).
- Autolinks, math, abbreviations and ruby text no longer vanish from messages. Table cells keep mentions, tags, symbols and image descriptions, and `#topic` is sent as a tag instead of `@topic` (#57).
- An include that was not expanded stays in the message as its directive and is reported as an `include` loss (#57).
- Captions of images, tables, code blocks and quotes appear below their block, and `Figure #` gets its number (#58).
- Code blocks and line blocks keep their blank lines, definition lists keep their lines, and nested lists are indented once per level. Telegram HTML no longer shows the language name as the first word of the code (#58).
- An unsupported inline extension is reported as a loss and follows its fallback, `support: none` works on links, and a child flavor takes the entries of a replaced parent (#59).
- A single block renders in every flavor instead of throwing a `CarveTreeError`, and the `carve` fallback writes underline and strike as `{_text_}` and `{~text~}` (#59).
- Previews show the titles of admonitions and divs, tab labels and panels, and footnote numbers, as the message does. They follow the `drop` and `appendix` fallbacks of a flavor (#63).
- The message length is counted in UTF-16 code units, or in the unit that the flavor names in `offsets`, instead of bytes. Text with letters outside ASCII is no longer reported as too long when it fits (#63).
- `discord-bot` link labels no longer show extra backslashes, neither in names such as `snake_case` (#63) nor before brackets inside inline code (#64).
- Links to headings use the heading ids of the HTML in messages and previews, also when a snippet writes the text of the heading, and references inside `details` keep their link (#68, #72). A reference has to name the whole heading text: for `= Acme {{ $v }}`, `[t][Acme]` no longer links, as in Carve JS and Carve RS (#73).
- Inline code that starts or ends with a backtick is set apart from its fence, so Discord no longer reads it as a code block or as plain text (#69).
- Text that starts a line with `#` or `>` and a space keeps a backslash in Discord messages, so it no longer becomes a heading or a quote. A flavor lists such markers in `escape.line_start` (#70).
- Glossary terms, color swatches and other claimed inline extensions no longer lose their text in messages and previews (#74).

### Improvements

- Require Carve PHP 0.2.4 (#67).
- Messages and previews with many style ranges, for Signal and Telegram entities, take linear instead of quadratic time (#63).
- Table columns are padded by display width, so accented and wide characters stay aligned (#57).

## 0.2.1 - 2026-12-12

### Fixes

- Preserve smart punctuation glyphs, including arrows, in chat messages and previews with Carve PHP 0.2.1 (#51).
- Keep resolved heading cross-reference text and unresolved source text in chat messages and previews (#52).
- Expand snippet uses in chat previews without displaying their definitions (#54).

### Improvements

- Support the published Carve PHP 0.2.1 typed AST and writer interface, including include source paths (#50).

## 0.2.0 - 2026-12-04

### Breaking

- Port chat rendering and previews to Carve 0.2's public `Node` tree and output writer registry. Parse with `Carve::parse()` and register `ChatRenderer` through `Carve::writers()` for `Carve::writeTo()` (#31).
- Update bundled flavors for the 0.2 AST vocabulary, migrate source fixtures, and retain safe URL handling and loss reports (#31).
- Remove `ChatFlavor::toProfile()`. Flavor definitions configure the chat writer directly; pick one through `FlavorRegistry` (#31).

### Improvements

- Chat and preview tables expand merged cells through the engine's `Carve::tableGrid()`, so every occupied row and column slot appears in the output (#36).
- Named snippets print their value and the leaf extension line prints its label as a block of its own. A snippet use past the engine's expansion limits stays literal (#42).
- Task items print their state as a ballot box, which a flavor can rename with `task_checked` and `task_open` (#44).

## 0.1.5 - 2026-11-12
### Added

- `Loss` gains `file`, naming the included file a lost node came from, and
  `sourceLine` falls back to the tracked position when the document was parsed
  with position tracking (#25).
- `Loss` gains `includedBy`, the include directives that reached the loss's
  file, outermost first (#26).

### Changed

- Require carve-php `^0.1.17`, up from `^0.1.14`. Braced table alignment such
  as `|={>}` aligns the column instead of showing the braces as cell text, and
  an erased comment line joins the paragraph around it (#26, #29).

## 0.1.4 - 2026-10-23
### Changed

- Require carve-php `^0.1.14`, up from `^0.1.12`. Through carve-php 0.1.13,
  `[text]()` and `![alt]()` are a link and an image with an empty destination
  rather than literal text, and every flavor writes only the label or alt text.
  A `{table}` CSV or TSV fence is a table and degrades like a pipe table (#22).

## 0.1.3 - 2026-10-14
### Fixed

- A table row continued on a `+` line renders its join as one space in every
  flavor and in the preview, instead of gluing the words together. carve-php
  0.1.12 keeps the join as a `cell_wrap` node (#21).

### Changed

- Require carve-php `^0.1.12`, up from `^0.1.10`, and declare `cell_wrap`
  native in the bundled flavors (#21).

## 0.1.2 - 2026-10-08
### Fixed

- A link whose destination resolves to nothing keeps only its label. An
  unresolved reference such as `[text][missing]` was written out as a link
  anyway, so a client received `<|text>` on Slack, `<a href="">text</a>` on
  Telegram HTML and `[text]()` on Discord, and `text ()` on WhatsApp, Discord
  and Signal. Six of the seven bundled flavors were affected.
- A collapsed reference image with no source keeps only its alt text, instead
  of the alt text followed by an empty pair of parentheses. carve-php 0.1.11
  stopped resolving such an image against a heading id, which is how an empty
  source reaches a flavor in ordinary input.
- A closed fence no longer gains a blank line before its closing delimiter.
  carve-php 0.1.10 made `code_block.content` literal payload text, so a fence
  holding `a` carries `"a\n"`; the renderer writes its own terminator and now
  drops the payload's.
- `a\ b` keeps its escaped space on every flavor. The renderer had no arm for
  the `non_breaking_space` node carve-php 0.1.10 introduced and fell through to
  rendering the node's children, of which it has none, so the space vanished
  with nothing reported.

### Changed

- Require carve-php `^0.1.10`, up from `^0.1.9`, for the `NonBreakingSpace`
  node the fix above reads.
- Declare the five node types carve-php 0.1.10 added. `directive`,
  `non_breaking_space`, `ruby` and `small_caps` are declared per flavor;
  `block_extension` unwraps to the fallback block the engine carries as its
  single child, and `ruby` and `small_caps` unwrap to their content with the
  loss reported.

## 0.1.1 - 2026-09-20

### Changed

- Require carve-php `^0.1.9`, up from `^0.1.2`, for the `SubstitutionHalf` node
  the substitution fix below reads (#7)

### Fixed

- A substitution renders both halves as inline content rather than flattened
  text. `{~/old/~>*new*~}` lost its emphasis and its strong on every flavor,
  where the same inlines outside a substitution keep them (#7)

## 0.1.0 - 2026-09-09

### Added

- Initial release: `ChatRenderer`, `ChatFlavor`, `FlavorRegistry`, `ChatResult`, `Loss`, `Escaper`.
- Bundled flavors: `whatsapp`, `slack`, `telegram-html`, `discord`, `discord-bot`, `signal`, `telegram-entities`.
- `ChatPreviewRenderer`, rendering what a client shows on screen rather than the markup sent to it.
- Range-based output: `output: markup | ranges` and `offsets: utf16 | utf8 | codepoints` in the flavor schema, with `ChatResult::$ranges` carrying `StyleRange` spans, including block ranges (`blockquote`, `pre`) and payloads (`text_link` url, `pre` language).
- Data-driven flavor definitions in `resources/flavors/*.json`, keyed by Carve `NodeType`.
- `carve` fallback, keeping Carve's own delimiters where a target can express nothing.
- Extension-qualified node keys (`inline_extension:spoiler`), mapping Carve's spoiler extension to each target's own spoiler.
- Labels for self-naming divs (admonition kinds, `details`/`spoiler` titles, tab `label`), which chat cannot convey as a box.
- Custom and derived flavors via `extends` and `FlavorRegistry::fromJsonFile()`.

### Fixed

- **The bundled flavors cover `citation` and `citation_definition`.** A newer
  carve-php core added these node types, which the flavors did not name, so the
  completeness gate failed against the tracked dev-main core. Both are carried
  now (support `none`, fallback `unwrap`, the same reading `citation_group`
  has).
- **The bundled flavors cover `figure_group`, and a flavor loads on a core
  that predates one of its entries.** carve-php's composite figures added a
  node type the flavors did not name, which failed the completeness test on
  dev-main - while naming it failed validation on the released core, which
  rejects unknown node types. Every flavor carries the entry now
  (`unwrap`, like `figure`), and validation skips a snake_case node type the
  installed core does not know: that is a newer core's type, not a typo -
  the completeness test still fails the moment an entry is genuinely
  missing, and a malformed name still throws.
- **The unwrap fallback keeps block boundaries** (carve-php-chat#1). A
  figure's image, its caption and the next block's text were concatenated
  bare - "HamletLogo (...)The logoRoses are red" - so the words survived but
  the boundaries did not. An unwrapped block node's children are joined with
  blank lines now and the node ends one.
- **A substitution renders as struck old text plus its replacement**
  (carve-php-chat#1). `{~old~>new~}` was concatenated to "oldnew" with no
  separator and no styling. It renders `~old~ new` through the flavor's own
  strike path, so a target without native strike falls back the way an
  authored `~old~` would.
