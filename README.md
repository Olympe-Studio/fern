# Fern

Fern (`fern/core`) is a PHP framework for WordPress themes. You write controllers, actions and views; Fern routes each WordPress request to the controller of what is displayed (a page, a post type, a taxonomy), renders its view, and lets the browser call the controller's actions.

- **Controllers** answer pages: one class per page ID, post type, taxonomy or archive, plus a default and a 404 controller.
- **Actions** are controller methods marked `#[Action]`, called from the browser with a POST on the page URL. Attributes check a nonce (`#[Nonce]`), a capability (`#[RequireCapabilities]`) or cache the reply (`#[CacheReply]`).
- **Views** render through an engine: `Vanilla` (PHP templates) or `Remote` (an HTTP rendering server, such as Astro).
- **Services** for the rest of a theme: models, REST routes, scheduled tasks, mails, Gutenberg blocks, a cache, a logger.

This README describes Fern 3 (next release: 3.0.0). [CHANGELOG.md](./CHANGELOG.md) lists what changed since 2.x and how to migrate.

## Requirements

- PHP 8.2 or later
- WordPress, with Composer to install Fern
- WP-CLI for the `wp fern:*` commands (optional)

## Getting started

These steps build a theme that renders a page with Fern and calls an action from it. Every file below goes in a new theme folder, `wp-content/themes/my-theme/`:

```
my-theme/
├── style.css            the header WordPress reads to list the theme
├── index.php            what WordPress renders for the requests Fern passes to it
├── functions.php        loads Composer and the config
├── composer.json
├── fern-config.php      the config of Fern
├── App/
│   ├── App.php          your boot code
│   └── Controllers/
│       └── DefaultController.php
└── views/
    ├── Home.php         a view of the Vanilla engine
    └── blocks/
```

### 1. Install Fern

`composer.json`:

```json
{
    "require": {
        "php": ">=8.2",
        "fern/core": "^3.0"
    },
    "autoload": {
        "psr-4": { "App\\": "App/" }
    }
}
```

```bash
composer install
```

Until 3.0.0 is published on Packagist, `^3.0` does not resolve: require `"fern/core": "dev-master"` instead.

The `App\` namespace maps to the `App/` folder: Fern looks for your `App\App` class and your controllers there.

`style.css` (WordPress needs its header to list the theme):

```css
/*
Theme Name: My Theme
Requires PHP: 8.2
*/
```

`index.php`, which only runs for the requests Fern passes to WordPress (see [When Fern answers](#when-fern-answers)):

```php
<?php
// Fern renders the pages.
```

`functions.php`:

```php
<?php
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/fern-config.php';
```

### 2. Configure Fern

`fern-config.php` boots Fern. `root` is the folder that holds `App/`; `rendering_engine` renders the views. The `Vanilla` engine renders PHP files: `path` is the folder of the views. Its constructor also requires `blocks_path`, which only a direct call of `Vanilla::renderBlock()` reads: Fern renders block and shortcode views from `path` too.

```php
<?php
declare(strict_types=1);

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

Every other key is optional; the [configuration reference](./docs/humans/reference.md) lists them. Two of them change what a fresh site answers:

- `core.routes.enable`: search, author, tag, category and date archives and feeds answer 404 unless you list them (`'core' => ['routes' => ['enable' => ['search', 'feed']]]`).
- `core.cache_dir`: Fern writes its routes cache in `wp-content/cache/fern/<hash>/`, which PHP must be able to write.

In development, define `WP_ENV` in `wp-config.php`: Fern then rescans the controllers on each change, logs wiring mistakes, and explains a refused action in its reply.

```php
define('WP_ENV', 'development');
```

### 3. The `App` class

Fern calls `App\App::boot()` once it has booted: register your post types, menus and hooks there. Fern throws `App class not found` without it.

`App/App.php`:

```php
<?php
declare(strict_types=1);

namespace App;

class App {
    public static function boot(): void {
        // register_post_type(), Filters::on(), Events::on()...
    }
}
```

Fern also includes, on every request, the files of `App/` whose name starts with an underscore (`App/_hooks.php`): the place for procedural code.

### 4. The default controller

A controller is a class of `App/Controllers/` that extends `Singleton`, implements `Controller` and declares a `$handle`. The `_default` handle answers every page that no other controller claims; `handle()` returns the `Reply` to send.

`App/Controllers/DefaultController.php`:

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class DefaultController extends Singleton implements Controller {
    public static string $handle = '_default';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Home', [
            'title' => get_the_title($request->getCurrentId()),
            'nonce' => wp_create_nonce('hello'),
        ]));
    }
}
```

Other handles: a page ID (`'42'`), a post type (`'product'`), a taxonomy (`'product_cat'`), `archive_<post type>`, and `_404` for the not-found page. The class must be named after its file. `wp fern:controller create` writes one for you ([CLI](./docs/humans/cli.md)).

### 5. The first view

With the Vanilla engine, a view is a PHP file of `views/`: each key of the data becomes a variable. Fern adds the global context as `$ctx` ([Views](./docs/humans/views.md)).

`views/Home.php`:

```php
<?php
/**
 * @var string $title
 * @var string $nonce
 */
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <?php wp_head(); ?>
</head>
<body>
    <h1><?= esc_html($title) ?></h1>
    <?php wp_footer(); ?>
</body>
</html>
```

Activate the theme (`wp theme activate my-theme`) and open a page of the site, such as the Sample Page of a fresh install (`/sample-page/`, or `/?page_id=2` with plain permalinks): Fern renders it with `DefaultController` and `views/Home.php`. `wp fern:routes` lists the controllers Fern found, with their handles and actions.

The home page of a fresh install lists the latest posts: WordPress resolves it to no page or term, so Fern passes it to WordPress, which renders your empty `index.php`. Give the site a static front page to render it with Fern ([When Fern answers](#when-fern-answers)).

### 6. The first action

An action is a public method of the controller marked `#[Action]`. The browser calls it on the URL of a page this controller answers. `#[Nonce('hello')]` makes Fern refuse a call without a valid `wp_create_nonce('hello')`.

Add it to `DefaultController` (with the three `use` lines):

```php
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Utils\Types;

// ...

    #[Action]
    #[Nonce('hello')]
    public function sayHello(Request $request): Reply {
        $name = Types::getSafeString($request->getAction()->get('name', 'world'));

        return new Reply(200, ['message' => "Hello, {$name}!"]);
    }
```

An array body is sent as JSON. A public method without `#[Action]` cannot be called from the browser.

Call it from the view, before `wp_footer()`:

```php
<button id="hello">Say hello</button>
<output id="answer"></output>
<script>
document.getElementById('hello').addEventListener('click', async () => {
    const response = await fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Fern-Action': '1' },
        body: JSON.stringify({ action: 'sayHello', args: { name: 'Ada', _nonce: <?= wp_json_encode($nonce) ?> } }),
    });
    const data = await response.json();
    document.getElementById('answer').textContent = response.ok ? data.message : `Error ${response.status}`;
});
</script>
```

With a bundler, the [`@ferndev/core`](https://www.npmjs.com/package/@ferndev/core) client sends the same request:

```ts
import { callAction } from '@ferndev/core';

const result = await callAction<{ message: string }>('sayHello', { name: 'Ada' }, nonce);

if (result.status === 'ok') {
    console.log(result.data.message);
} else {
    console.error(result.error.status, result.error.message);
}
```

### 7. Test the action

`Fern\Core\Testing` runs an action through Fern's router in a test, without WordPress or a browser. With Pest and Brain Monkey:

```bash
composer config allow-plugins.pestphp/pest-plugin true
composer require --dev pestphp/pest brain/monkey
```

`tests/Pest.php`:

```php
<?php
pest()->beforeEach(fn () => Brain\Monkey\setUp())
    ->afterEach(fn () => Brain\Monkey\tearDown())
    ->in(__DIR__);
```

`tests/DefaultControllerTest.php`:

```php
<?php
declare(strict_types=1);

use App\Controllers\DefaultController;
use Brain\Monkey\Functions;
use Fern\Core\Config;
use Fern\Core\Testing\FernTest;
use Fern\Core\Testing\TestRequest;

beforeEach(function (): void {
    Config::getInstance()->setConfig(['root' => dirname(__DIR__)]);
    FernTest::reset();
    Functions\when('wp_verify_nonce')->alias(fn (string $nonce, string $action): int|false => $nonce === 'good' && $action === 'hello' ? 1 : false);
});

it('says hello', function (): void {
    $reply = FernTest::callAction(DefaultController::class, TestRequest::action('sayHello', ['name' => 'Ada'], 'good'));

    expect($reply?->getStatus())->toBe(200)
        ->and($reply?->getBody())->toBe(['message' => 'Hello, Ada!']);
});

it('refuses a call without the nonce', function (): void {
    $reply = FernTest::callAction(DefaultController::class, TestRequest::action('sayHello', ['name' => 'Ada']));

    expect($reply?->getStatus())->toBe(403);
});
```

```bash
vendor/bin/pest
```

[Testing your theme](./docs/humans/testing.md) covers page renders and tests with WordPress loaded.

## When Fern answers

Fern routes a request from WordPress' `template_include` filter, once WordPress has run its main query:

- a page, a post, a term or a post type archive: the controller of its ID (a page or a post), of its archive (`archive_<post type or taxonomy>`, or the ID of the page WordPress shows the archive on, like the posts page or the WooCommerce shop), of its post type or taxonomy, then `_default`;
- a 404, an attachment page, or a route `core.routes.enable` does not list: the `_404` controller (WordPress' own 404 template without one);
- an action (a POST with the `X-Fern-Action` header): the action of the controller of that URL.

Fern passes to WordPress (your `index.php` and the template hierarchy) the REST API, admin-ajax, cron, WP-CLI, XML-RPC, sitemaps, and the requests WordPress resolves to nothing, such as the latest-posts home of a fresh install. To render the home page with Fern, give the site a static front page or a posts page (Settings > Reading, or `wp option update show_on_front page` and `wp option update page_on_front <page ID>`): the controller of that page's ID answers it, or `_default`.

## The action protocol

`@ferndev/core` is optional: any HTTP client can call an action.

| | |
|---|---|
| Method and URL | `POST` to the URL of a page whose controller (or one of its parent classes or traits) has the action |
| Header | `X-Fern-Action`, any value (the JS client sends it empty) |
| JSON body | `Content-Type: application/json`, `{"action": "sayHello", "args": {"name": "Ada", "_nonce": "…"}}` |
| Form body | `multipart/form-data` (a `FormData`, needed for files) or `application/x-www-form-urlencoded`: an `action` field and `args[...]` fields; with `multipart/form-data`, the other fields become arguments too |
| Nonce | `args._nonce` (`args[_nonce]` in a form), checked by `#[Nonce('name')]` with `wp_verify_nonce()` |
| Reply | The `Reply` of the action: JSON (`application/json`) for an array body, `text/html` for a string; the header `X-FERN-ACTION-REPLY: 1` |

Status codes Fern answers before or instead of the action:

| Status | When |
|--------|------|
| 400 | The body has no `action` |
| 403 | An attribute refuses the call: `#[Nonce]` missing, invalid or expired, a capability of `#[RequireCapabilities]` missing |
| 404 | The controller of the URL has no such action, the method has no `#[Action]`, the name is reserved (`handle`, `init`, `configure`, or a name that starts with `_`), or the `fern:core:action:can_run` filter refuses it |
| 500 | The action threw: the body is `Internal Server Error. Reference: …`, and the error is logged with that reference |

In production a 403 or a 404 has the bare `text/plain` body `Forbidden` or `Not Found`. In development (`WP_ENV` is `development`), it is a JSON object `{code, message, action, controller, actions}` that says why. [Controllers](./docs/humans/controllers.md#when-an-action-does-not-run) lists the codes.

A raw `fetch()` from another script:

```js
const response = await fetch('https://example.com/contact/', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-Fern-Action': '1' },
    body: JSON.stringify({ action: 'subscribe', args: { email: 'ada@example.com', _nonce: nonce } }),
});

if (response.headers.get('X-FERN-ACTION-REPLY') === null) {
    // Fern did not answer: the URL is not a page Fern renders (REST, a redirect, a cache in front of PHP).
}

const body = response.headers.get('Content-Type')?.includes('application/json') ? await response.json() : await response.text();
```

A logged-in user's nonce is tied to their session cookie: send the cookies (`credentials: 'same-origin'`) and create the nonce on a page that user sees.

## Logs and generated files

- Fern logs to `<root>/logs/debug.log`, or to the folder of `WP_DEBUG_LOG` when it is a path. In production only warnings and errors are written (`core.logger.level` changes it). Keep that folder out of reach of the web server.
- The routes cache, `includes.php` and `blocks-manifest.php` live in `wp-content/cache/fern/<hash of the root>/` (or `core.cache_dir`). Fern writes them when they are missing or out of date, except `includes.php` in production, which is only written when missing: a new `App/_*.php` file is not loaded until `wp fern:cache:warm` rewrites it (a deleted one is skipped). At deploy, run `wp fern:cache:warm` before PHP-FPM restarts. Keep them out of git.

## Documentation

- [Documentation index](./docs/humans/index.md): core, HTTP, controllers, views, WordPress hooks, frontend, CLI, testing, and one page per service (models, REST API, scheduler, pagination, mail, logger, blocks, SEO, I18N, images)
- [Configuration and hooks reference](./docs/humans/reference.md): every config key and every `fern:*` hook
- [Examples](./docs/examples/): complete controllers and actions
- [Condensed docs for AI agents](./docs/ai/index.md)

## License

MIT
