# Testing your theme

> Call your actions and render your pages in a test, without a browser or a web server

## Overview

`fern/core` ships `Fern\Core\Testing`, a few classes to test the controllers of a theme:

| Class | What it does |
|-------|--------------|
| `TestRequest` | A request built from the values you give it (method, URL, headers, body, action and args), without superglobals |
| `FernTest` | Calls an action through Fern's router and returns its `Reply`, renders a page, resets Fern between two tests |
| `FakeEngine` | A rendering engine that records each render (template and data) instead of rendering |

They are in the package's autoload (`Fern\Core\` → `src/`), production included, and need no test framework: use Pest, PHPUnit or anything else. Nothing in Fern loads them, so a page or an action never compiles them.

`Reply::getStatus()`, `getBody()`, `getContentType()` and `getHeader()` read what you assert on.

## Example

The controller of the theme:

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class NewsletterController extends Singleton implements Controller {
    public static string $handle = 'newsletter';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Newsletter', ['title' => 'Our newsletter']));
    }

    #[Action]
    #[Nonce('newsletter')]
    public function subscribe(Request $request): Reply {
        $email = $request->getAction()->get('email');

        if (!is_string($email) || !is_email($email)) {
            return new Reply(422, ['error' => 'invalid_email']);
        }

        return new Reply(200, ['subscribed' => $email]);
    }
}
```

Its test, with Pest and Brain Monkey (no WordPress loaded):

```php
<?php
declare(strict_types=1);

use App\Controllers\NewsletterController;
use Brain\Monkey\Functions;
use Fern\Core\Testing\FernTest;
use Fern\Core\Testing\TestRequest;

beforeEach(function (): void {
    FernTest::reset();
    Functions\when('wp_verify_nonce')->alias(fn (string $nonce, string $action): int|false => $nonce === 'valid-nonce' && $action === 'newsletter' ? 1 : false);
    Functions\when('is_email')->alias(fn (string $email): string|false => str_contains($email, '@') ? $email : false);
});

it('subscribes an email', function (): void {
    $reply = FernTest::callAction(NewsletterController::class, TestRequest::action('subscribe', ['email' => 'ada@example.com'], 'valid-nonce'));

    expect($reply?->getStatus())->toBe(200)
        ->and($reply?->getContentType())->toBe('application/json')
        ->and($reply?->getBody())->toBe(['subscribed' => 'ada@example.com']);
});

it('answers 422 to an invalid email', function (): void {
    $reply = FernTest::callAction(NewsletterController::class, TestRequest::action('subscribe', ['email' => 'ada'], 'valid-nonce'));

    expect($reply?->getStatus())->toBe(422)
        ->and($reply?->getBody())->toBe(['error' => 'invalid_email']);
});

it('refuses a call without the nonce', function (): void {
    $reply = FernTest::callAction(NewsletterController::class, TestRequest::action('subscribe', ['email' => 'ada@example.com']));

    expect($reply?->getStatus())->toBe(403);
});

it('renders the page with the Newsletter view', function (): void {
    $views = FernTest::fakeViews();

    $reply = FernTest::render(NewsletterController::class, TestRequest::page('/newsletter/'));

    expect($reply->getStatus())->toBe(200)
        ->and($views->renders[0]['template'])->toBe('Newsletter')
        ->and($views->renders[0]['data']['title'])->toBe('Our newsletter');
});
```

Fern's own test suite runs this example (`tests/Feature/TestingYourThemeTest.php`).

## Setup

Fern does not install a test framework for you. In the theme's folder:

```bash
composer config allow-plugins.pestphp/pest-plugin true
composer require --dev pestphp/pest brain/monkey
```

Load a bootstrap file before the tests: `require` it at the top of `tests/Pest.php`, or name it in the `bootstrap` attribute of `phpunit.xml`. There are two ways to run the tests.

### Without WordPress (Brain Monkey)

Fast, and the test says which WordPress functions the code calls. `tests/bootstrap.php`:

```php
<?php
require __DIR__ . '/../vendor/autoload.php';

// The theme's config, as fern-config.php sets it. FernTest::reset() keeps it.
// A refused action is logged as a warning, as in production: the level keeps the logs quiet.
\Fern\Core\Config::getInstance()->setConfig([
    'root' => dirname(__DIR__),
    'core' => ['logger' => ['level' => 'error']],
]);
```

and `tests/Pest.php`:

```php
<?php
pest()->beforeEach(fn () => Brain\Monkey\setUp())
    ->afterEach(fn () => Brain\Monkey\tearDown())
    ->in(__DIR__);
```

The helpers call these WordPress functions, which Brain Monkey or your test must provide:

| Function | When |
|----------|------|
| `apply_filters()` | Always: Fern applies its filters (`fern:core:action:can_run`…). Brain Monkey defines it, returning the value |
| `wp_verify_nonce()` | The action has a `#[Nonce]` |
| `current_user_can()` | The action has a `#[RequireCapabilities]` |
| `get_current_user_id()` | The action has a `#[CacheReply]` without `varyBy` |
| `wp_using_ext_object_cache()`, `get_transient()`, `set_transient()` | The action has a `#[CacheReply]`: Fern reads and stores its reply in the persistent cache. When `wp_using_ext_object_cache()` returns `true`, it calls `wp_cache_get()`, `wp_cache_set()` and `wp_cache_supports()` instead. Without them the router answers 500 |

For a `#[CacheReply]` action, with nothing in the cache (the action runs each time):

```php
Functions\when('wp_using_ext_object_cache')->justReturn(false);
Functions\when('get_transient')->justReturn(false);
Functions\when('set_transient')->justReturn(true);
```

Add whatever your controller calls itself (`is_email()` above, WooCommerce…). The request's predicates that ask WordPress (`isPage()`, `is404()`, `getPostType()`…) call it too.

### With WordPress loaded

Closer to production: real nonces, capabilities, database and plugins. The bootstrap loads WordPress, which boots the theme and Fern:

```php
<?php
$_SERVER['HTTP_HOST'] = 'example.test';   // the host of WP_HOME
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';

require __DIR__ . '/../public/wp/wp-load.php';
```

Then nothing needs stubbing: log a user in with `wp_set_current_user()`, make a nonce with `wp_create_nonce()`. Run these tests against a copy of the database: an action writes for real.

## Calling an action

```php
use App\Controllers\CartController;

$reply = FernTest::callAction(CartController::class, TestRequest::action('applyCoupon', ['coupon' => 'SPRING'], $nonce));
```

`TestRequest::action($name, $args, $nonce, $url)` builds the request `callAction()` of `@ferndev/core` sends: a POST with the `X-Fern-Action` header and the JSON body `{action, args}`, the nonce in `args._nonce`. `FernTest::callAction()` makes it the current request (`Request::getCurrent()`), then runs Fern's router for it, on the controller you name, the controller of the page the browser would call it from. The router checks it as for a browser:

- a method without `#[Action]`, or that the controller does not have: 404;
- a reserved name (`handle`, `init`, `configure`, `_*`): 404;
- `#[Nonce]` or `#[RequireCapabilities]` refused: 403;
- `fern:core:action:can_run` returns false: 404;
- then `#[CacheReply]` (it never replays in development), and the action runs;
- an exception in the action: 500, with `Internal Server Error. Reference: …`, and it is logged.

A refusal has the body of production (`Forbidden`, `Not Found`), or the JSON that says why when `WP_ENV` is `development`.

You get the `Reply` the action returned (or the refusal), before `send()`: no header is sent, nothing exits, and the `fern:core:reply:*` filters have not run. `callAction()` returns `null` when the action returns no `Reply`.

Without a routes cache loaded before, the router finds the actions of the controller from its class, as in development.

## Rendering a page

```php
use App\Controllers\ProductController;

$views = FernTest::fakeViews();

$reply = FernTest::render(ProductController::class, TestRequest::page('/products/fluid/', id: 42));

expect($views->renders[0]['template'])->toBe('Product');
```

`FernTest::render()` makes the request the current one and calls the controller's `handle()`. `FernTest::fakeViews()` replaces the rendering engine until the next `reset()`: each `Views::render()` adds `['template' => …, 'data' => …, 'block' => false]` to `$views->renders` and returns the HTML you give `fakeViews()` (empty by default). The data is what the engine would receive: the context in `ctx`, after the `fern:core:views:*` filters.

## Between two tests

`FernTest::reset()` forgets what a request leaves behind: every singleton but the config (the request, the context, the router…), the in-memory `Cache`, the routes read, the fake views, the development mode (read again from `WP_ENV`). Call it before each test.

It does not touch the persistent cache. With WordPress loaded, a reply a `#[CacheReply]` action stored in one test is replayed in the next one (outside development): call `Cache::flush()` (`Fern\Core\Utils\Cache`) before each test too. With Brain Monkey, the stubs above decide what the cache holds.

## TestRequest

```php
new TestRequest(
    method: 'POST',
    url: '/contact/?ref=footer',      // its query string gives the URL params
    headers: ['X-Fern-Action' => ''],
    body: ['action' => 'send', 'args' => ['name' => 'Ada']],   // decoded, as getBody() returns it
    contentType: 'application/json',  // multipart/form-data: the body fields become action args, like a FormData
    cookies: ['lang' => 'fr'],
    id: 12,                           // the ID of the queried post or term (getId(), getCurrentId()), -1 for none
);

TestRequest::action(string $name, array $args = [], string $nonce = '', string $url = '/', array $headers = []);
TestRequest::page(string $url = '/', int $id = -1, array $headers = []);
```

Everything else is the real `Request`: `getAction()` reads the action of this request, `isAction()` looks for the header. `FernTest::setCurrentRequest($request)` makes any request the current one, for code that reads `Request::getCurrent()` outside a controller.
