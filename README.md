# Carve Chat Exporters

[![CI](https://img.shields.io/github/actions/workflow/status/markup-carve/carve-php-chat/ci.yml?branch=main&label=CI)](https://github.com/markup-carve/carve-php-chat/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/markup-carve/carve-php-chat)](https://packagist.org/packages/markup-carve/carve-php-chat)
[![License](https://img.shields.io/github/license/markup-carve/carve-php-chat)](LICENSE)

Render Carve 0.2 documents as WhatsApp, Slack, Telegram, Discord, or Signal messages. See the [Carve documentation](https://markup-carve.github.io/carve/).

## Install

Install it with Composer:

```sh
composer require markup-carve/carve-php-chat:^0.2
```

## Usage

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Chat\ChatRenderer;
use MarkupCarve\Chat\FlavorRegistry;

$tree = Carve::parse("= Hello\n");
$writer = new ChatRenderer((new FlavorRegistry())->get('slack'));
echo $writer->render($tree);

$writers = Carve::writers()->register($writer);
echo Carve::writeTo($writer->target(), $tree, [], $writers);
```

For a loss report, call `$writer->renderResult($tree)`. Its result includes the message, losses, and style ranges. The [guide](docs/guide.md) covers flavor choices, includes, and secure previews.

The 0.1 `ChatFlavor::toProfile()` method was removed in 0.2. Flavor definitions now configure the chat writer directly; choose a flavor through `FlavorRegistry` as above.
