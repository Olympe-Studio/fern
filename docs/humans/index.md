# Fern Framework Documentation

> A PHP framework for WordPress themes: controllers, actions and views

## Overview

Fern (`fern/core`, PHP 8.2+) routes WordPress front-end requests to controllers of your theme:
- **Controllers** - one class per page, post type, taxonomy or archive, that returns a `Reply`
- **Actions** - controller methods marked `#[Action]` that the browser calls with `callAction()` of `@ferndev/core`, guarded by `#[Nonce]`, `#[RequireCapabilities]` and cached by `#[CacheReply]`
- **Views** - rendered by a remote server (`Remote` engine: Astro, SolidJS…) or by PHP files (`Vanilla` engine)
- **Services** - models with bounded queries, REST routes, scheduled tasks, mail, logs, Gutenberg blocks, images, translations

New to Fern? The [README](../../README.md) takes a blank theme from `composer install` to a page and an action, with its test.

## Quick Start

```php
<?php
// fern-config.php
use Fern\Core\Fern;
use Fern\Core\Services\Views\Engines\Vanilla;

Fern::defineConfig([
    'root' => __DIR__,
    'rendering_engine' => new Vanilla([
        'path' => __DIR__ . '/views',
        'blocks_path' => __DIR__ . '/views/blocks',
    ]),
]);
```

```php
<?php
// App/Controllers/HomeController.php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class HomeController extends Singleton implements Controller {
    public static string $handle = '2'; // the ID of the page

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Home', [
            'title' => get_the_title($request->getCurrentId()),
        ]));
    }
}
```

## Documentation

### Core Framework

| Document | Description |
|----------|-------------|
| [Core Classes](./core.md) | Fern, Config, Context, Singleton, boot sequence |
| [HTTP Layer](./http.md) | Request, Reply, Action, File |
| [Controllers](./controllers.md) | Route handling, actions, attributes, admin pages |
| [Views](./views.md) | Rendering engines (Remote, Vanilla), view filters |
| [Configuration and hooks reference](./reference.md) | Every config key and every `fern:*` hook |

### Services

| Document | Description |
|----------|-------------|
| [Models](./models.md) | `PostTypeModel`, `TaxonomyModel`: bounded queries, preloading |
| [Pagination](./pagination.md) | Page numbers and pagination data |
| [REST API](./rest-api.md) | Routes under `/wp-json/` with a permission each |
| [Scheduler](./scheduler.md) | Recurring and one-off tasks on WP-Cron |
| [Mail](./mail.md) | Mails rendered from a view, SMTP config |
| [Logger](./logger.md) | Log files and levels |
| [Blocks](./blocks.md) | Gutenberg blocks and shortcodes rendered by your views |
| [SEO](./seo.md) | The head tags of SEO plugins for a remote renderer |
| [Images](./images.md) | Image sizes, quality, editing |
| [I18N](./i18n.md) | The theme's text domain |

### Integration

| Document | Description |
|----------|-------------|
| [WordPress](./wordpress.md) | Events, Filters, Fern hooks, hook order |
| [Frontend](./frontend.md) | @ferndev/core, @ferndev/woo |
| [Utilities](./utilities.md) | Cache, JSON, Types |

### Tools

| Document | Description |
|----------|-------------|
| [CLI Commands](./cli.md) | WP-CLI commands: routes, cache, scaffolding |
| [Testing your theme](./testing.md) | Call actions and render pages in tests |

## Architecture

```
Request Flow:
┌──────────────┐    ┌──────────────┐    ┌──────────────┐
│   Request    │ -> │   Router     │ -> │  Controller  │
└──────────────┘    └──────────────┘    └──────────────┘
                                               │
                                               v
┌──────────────┐    ┌──────────────┐    ┌──────────────┐
│    Reply     │ <- │    Views     │ <- │    Data      │
└──────────────┘    └──────────────┘    └──────────────┘
```

## Key Concepts

### Controllers
Handle requests and return a `Reply`. Matched by page or post ID, archive, taxonomy, post type, then `_default`; `_404` answers what has no route.

### Actions
Public controller methods marked `#[Action]`, called from the browser with `callAction()`: a POST to the URL of the page, with the `X-Fern-Action` header.

### Views
Templates rendered with the data of the controller, plus the context in `ctx`.

### Events & Filters
WordPress hooks with `Events::on()`, `Events::trigger()`, `Filters::on()` and `Filters::apply()`.

## File Structure

The theme folder (`root` in the config):

```
my-theme/
├── App/
│   ├── App.php           # App::boot(), called once Fern has booted
│   ├── _*.php            # Procedural files Fern includes at boot (post types, hooks)
│   ├── Controllers/      # Route handlers
│   ├── Actions/          # Shared action traits
│   ├── Models/           # PostTypeModel and TaxonomyModel subclasses
│   └── Blocks/           # Gutenberg blocks (block.json)
├── views/                # PHP views (Vanilla engine)
├── vendor/
├── composer.json
├── fern-config.php       # Fern::defineConfig()
├── functions.php         # requires vendor/autoload.php and fern-config.php
├── index.php
└── style.css
```

With the `Remote` engine, the views live in the project of the rendering server (Astro, SolidJS…) instead of `views/`.

## Examples

See the [examples directory](../examples/) for complete working examples:
- [Basic Controller](../examples/example-basic-controller.md)
- [Archive Controller](../examples/example-archive-controller.md)
- [Action with Nonce](../examples/example-action-with-nonce.md)
- [Client Action Call](../examples/example-client-action-call.md)
- [Capability Check](../examples/example-capability-check.md)
- [Cached Action](../examples/example-cached-action.md)
- [Admin Controller](../examples/example-admin-controller.md)
- [Model Transformer](../examples/example-model-transformer.md)
