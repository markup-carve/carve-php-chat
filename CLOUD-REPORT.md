# Cloud report: snippet budget in message and preview

Base: `main` at 10f60df. Engine: carve-php 0.2.4. Spec: f797b51.

## Point 1: preview cuts nested snippets earlier than the message

Reproduced on the base as described, then fixed in one commit.

- `ChatRenderer` no longer counts a budget of its own. The new internal class `SnippetCopies` runs the snippet pass of the engine and keeps which uses its budgets refused (C2-N-091, C2-N-093, C2-N-094, C2-H-201). The message writes those uses as source text.
- The message reports each budget that refuses a use once, as a `snippet_use` loss with the `Carve` fallback, like an include that was not expanded. Line and file are those of the use that the HTML report names.
  - `The snippet was not expanded: the derived text budget is used up.`
  - `The snippet was not expanded: the snippet node limit is reached.`
- Tables in the message now read the document's own cells through the grid the preview already uses. The table was encoded and decoded before, which lost the identity of the uses in it.
- A document whose snippets fit the budgets takes a short check over its definitions and uses, and no copy of the document.

Changelog line:

- Messages write the same copies of deeply nested snippets as previews and HTML, and report a snippet use that the budget refuses.

## Repro

Run in the repository root:

```sh
php -r 'require "vendor/autoload.php"; use MarkupCarve\Carve\Carve; use MarkupCarve\Chat\{ChatPreviewRenderer,ChatRenderer,FlavorRegistry};
foreach ([12, 13] as $n) { $s = "{\$a0}: x\n\n"; for ($i = 1; $i <= $n; $i++) { $u = "{{ \$a" . ($i - 1) . " }}"; $s .= "{\$a$i}: $u$u\n\n"; }
$d = Carve::parse($s . "{{ \$a$n }}"); $f = (new FlavorRegistry())->get("slack"); $m = (new ChatRenderer($f))->renderResult($d);
foreach (["html" => Carve::render($d), "message" => $m->text, "preview" => (new ChatPreviewRenderer($f))->render($d)] as $k => $t) echo "$n $k: ", substr_count($t, "x"), " copies, ", substr_count($t, "{{"), " uses\n";
foreach ($m->losses as $l) echo "$n loss: $l->nodeType line ", $l->sourceLine ?? "-", ": $l->reason\n"; }'
```

Output with the fix:

```text
12 html: 4096 copies, 0 uses
12 message: 4096 copies, 0 uses
12 preview: 4096 copies, 0 uses
12 loss: document line -: Rendered message length 4097 exceeds limit 3000.
13 html: 7188 copies, 8 uses
13 message: 7188 copies, 8 uses
13 preview: 7188 copies, 8 uses
13 loss: snippet_use line 5: The snippet was not expanded: the derived text budget is used up.
13 loss: document line -: Rendered message length 7261 exceeds limit 3000.
```

On the base the message line of 13 levels is `8192 copies, 0 uses`, and there is no `snippet_use` loss.

## Tests

- New `tests/TestCase/SnippetBudgetTest.php`: 17 tests. On the base 16 of them fail; the 12-level case passes, as the ticket says it should.
- Cases: 12 and 13 levels of two uses, one level with many uses, list, quote, table cell, link text, two chains, definition with attributes, references, note defined before its use, a small snippet after a refused one, include, caption of an include, long addresses, node limit, fragment. The first twelve compare the order of copies and refused uses with the HTML for all seven flavors.
- `vendor/bin/phpunit`: 438 tests, 1,939 assertions, all pass. No existing test or expectation changed.
- `vendor/bin/phpstan analyse`: no errors. `vendor/bin/phpcs`: no violations.
- About 600 random documents with nested snippets in lists, quotes, tables, details, headings and notes, some decoded from JSON, for `slack` and `discord-bot`: message and preview equal and one loss per budget in every one; the budget cut about 125 of them.
- Run on PHP 8.3 only. PHP 8.2 and 8.4, which CI also runs, were not available.

## Output of the spec files

All 1,322 `.crv` and `.md` files of the spec repository, seven flavors, text, losses, ranges and preview: no difference. Includes were not resolved in this comparison. HTML, formatted source and engine reports come from the engine, which did not change, so they were not compared.

## Time

`slack`, best of three runs in milliseconds, before and after. Repeated runs differ by about 10 percent.

| Document | Message before | Message after | Preview before | Preview after |
| --- | --- | --- | --- | --- |
| Ordinary, 128 KB, no snippet | 749 | 537 | 51 | 50 |
| Ordinary, 128 KB, snippets | 755 | 665 | 419 | 439 |
| Ordinary, 128 KB, snippets, no table | 458 | 430 | 240 | 242 |
| Ticket input | 41 | 476 | 205 | 236 |
| Ticket input repeated to 128 KB | 339 | 766 | 299 | 353 |

The message of a document that exceeds a budget is slower. It runs the engine pass twice, once for the check and once for the result; the HTML alone takes 223 and 312 ms for the last two rows. The budget bounds this cost. The new test class adds about 26 seconds to the suite.

## What did not match the task

- The ticket says the preview has 7,188 copies. That did not hold for `signal` and `telegram-entities`: their preview is made from the message, so it had 8,192 as well. Both now have 7,188.
- Long addresses of references are an exception to "equal to the HTML". The engine does not count them: 12 levels around a reference with a 4,000-byte address give 16 MB of HTML and, before, 16 MB of preview. Existing tests hold the message below 1.1 MB. So where the repeated addresses alone exceed the budget, they now count, in the message and in the preview. Both cut at the same use and the message reports it, but the HTML has more copies there.
- The change is larger than the guide of about 150 lines: about 160 added and 51 removed lines of code in `src`, without comments, blank lines and lone braces.

## Open

- A preview has no channel for reports, so only the message reports the loss.
- A use that is unknown, recursive or past the depth of 16 is still written as source text without a loss. The ticket names only the budget.
- The preview of a single node that is not a document writes snippet uses as source text, while the message expands them. This was so before.

DONE
