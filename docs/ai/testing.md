# testing

ns: `Fern\Core\Testing` (in the package autoload, prod too; nothing in Fern loads it; no test framework required: Pest, PHPUnit…)
needs: `apply_filters()` always (WP or Brain Monkey); `wp_verify_nonce()` for #[Nonce]; `current_user_can()` for #[RequireCapabilities]; `get_current_user_id()` for #[CacheReply] w/o varyBy; `wp_using_ext_object_cache()` + `get_transient()` + `set_transient()` for any #[CacheReply] (true -> `wp_cache_get/set/supports()`), else 500; + what the controller calls (request predicates isPage()/is404()/getPostType() ask WP too)
setup (no WP): bootstrap `require vendor/autoload.php` + `Fern\Core\Config::getInstance()->setConfig(['root'=>dirname(__DIR__),'core'=>['logger'=>['level'=>'error']]])` (reset() keeps it; level quiets refusal warnings); Pest: `pest()->beforeEach(fn()=>Brain\Monkey\setUp())->afterEach(fn()=>Brain\Monkey\tearDown())->in(__DIR__)`
setup (WP loaded): set `$_SERVER['HTTP_HOST'|'REQUEST_URI'|'REQUEST_METHOD']`, require `wp-load.php`; real nonces/caps/db (use a db copy: actions write)

# TestRequest
sig: `class TestRequest extends Request`
desc: Request from given values, no superglobals/getallheaders/WP in constructor. Rest = real Request (getAction() parses its own body, isAction() looks for the header)
---
## __construct
sig: `__construct(str $method='GET', str $url='/', arr $headers=[], arr|str $body=[], str $contentType='application/json', arr $cookies=[], int $id=-1)`
notes: url query string -> URL params; body = decoded (getBody()); multipart/form-data -> body fields become action args; id -> getId()/getCurrentId() (-1 none)
---
## action
sig: `static action(str $name, arr $args=[], str $nonce='', str $url='/', arr $headers=[]): self`
desc: What @ferndev/core callAction() sends: POST, `X-Fern-Action` header, JSON `{action, args}`, nonce in `args._nonce` (omitted when '')
---
## page
sig: `static page(str $url='/', int $id=-1, arr $headers=[]): self`
desc: GET of a page
---

# FernTest
sig: `final class FernTest`
---
## callAction
sig: `static callAction(class-string<Controller> $controller, TestRequest $request): ?Reply`
desc: Make req current, run the router's action dispatch on $controller (the page's controller), return the Reply without send()
notes: same checks as prod: no #[Action]/unknown -> 404, reserved name (handle, init, configure, _*) -> 404, #[Nonce]/#[RequireCapabilities] refused -> 403, can_run false -> 404, #[CacheReply] applies (never replays in dev), exception -> 500 `Internal Server Error. Reference: …` (logged). Prod body `Forbidden`/`Not Found`, dev (WP_ENV=development) JSON {code,message,...}. No headers sent, no exit, no fern:core:reply:* filters. null if the action returns no Reply. Actions found by reflection unless a routes cache was loaded
ex: `FernTest::callAction(CartController::class, TestRequest::action('applyCoupon', ['coupon'=>'X'], $nonce))`
---
## render
sig: `static render(class-string<Controller> $controller, ?TestRequest $request=null): Reply`
desc: Make req (default TestRequest::page()) current, call controller handle()
---
## fakeViews
sig: `static fakeViews(str $html=''): FakeEngine`
desc: Replace the views engine until reset(); each render returns $html
---
## reset
sig: `static reset(): void`
desc: Before each test: forget every singleton but Config (request, context, router…, in-memory Cache), routes registry, views engine, isDev (read again from WP_ENV)
notes: persistent cache untouched: with WP loaded a #[CacheReply] reply replays in the next test (outside dev): also call `Cache::flush()`
---
## setCurrentRequest
sig: `static setCurrentRequest(Request $request): void`
desc: Request::getCurrent() returns it, Action::getCurrent() its action (code reading the current request outside a controller)
---

# FakeEngine
sig: `final class FakeEngine implements RenderingEngine`
desc: Records renders, returns the same html
notes: `$renders` = list of `['template'=>str, 'data'=>arr (with ctx, after fern:core:views:* filters), 'block'=>bool]`; Views::render() records `block`=>false (blocks/shortcodes too: they go through render()); true only for a direct renderBlock() call
---

ex (Pest + Brain Monkey; Fern runs it in tests/Feature/TestingYourThemeTest.php):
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
        ->and($reply?->getBody())->toBe(['subscribed' => 'ada@example.com']);
});

it('refuses a call without the nonce', function (): void {
    $reply = FernTest::callAction(NewsletterController::class, TestRequest::action('subscribe', ['email' => 'ada@example.com']));

    expect($reply?->getStatus())->toBe(403);
});

it('renders the page with the Newsletter view', function (): void {
    $views = FernTest::fakeViews();

    $reply = FernTest::render(NewsletterController::class, TestRequest::page('/newsletter/'));

    expect($reply->getStatus())->toBe(200)
        ->and($views->renders[0]['template'])->toBe('Newsletter');
});
```
