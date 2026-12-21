# testing

ns: `Fern\Core\Testing` (in the package autoload, prod too; loaded only by tests; no test framework required)
needs: `apply_filters()` always (WP or Brain Monkey); `wp_verify_nonce()` for #[Nonce]; `current_user_can()` for #[RequireCapabilities]; `get_current_user_id()` for #[CacheReply] w/o varyBy; + what the controller calls

# TestRequest
sig: `class TestRequest extends Request`
desc: Request from given values, no superglobals/getallheaders/WP in constructor. Rest = real Request (getAction() parses its own body)
---
## __construct
sig: `__construct(str $method='GET', str $url='/', arr $headers=[], arr|str $body=[], str $contentType='application/json', arr $cookies=[], int $id=-1)`
notes: url query string -> URL params; body = decoded (getBody()); multipart/form-data -> body fields become action args; id -> getId()/getCurrentId()
---
## action
sig: `static action(str $name, arr $args=[], str $nonce='', str $url='/', arr $headers=[]): self`
desc: What @ferndev/core callAction() sends: POST, `X-Fern-Action` header, JSON `{action, args}`, nonce in `args._nonce`
---
## page
sig: `static page(str $url='/', int $id=-1, arr $headers=[]): self`
desc: GET of a page
---

# FernTest
sig: `final class FernTest`
---
## callAction
sig: `static callAction(class-string<Controller> $controller, TestRequest $req): ?Reply`
desc: Make req current, run the router's action dispatch on $controller (the page's controller), return the Reply without send()
notes: same checks as prod: no #[Action]/unknown -> 404, reserved name -> 500, #[Nonce]/#[RequireCapabilities] refused -> 403, can_run false -> 404, #[CacheReply] applies, exception -> 500 (logged). Prod body `Forbidden`/`Not Found`, dev JSON {code,message,...}. No headers sent, no exit, no fern:core:reply:* filters. null if the action returns no Reply. Actions found by reflection unless a routes cache was loaded
ex: `FernTest::callAction(CartController::class, TestRequest::action('applyCoupon', ['coupon'=>'X'], $nonce))`
---
## render
sig: `static render(class-string<Controller> $controller, ?TestRequest $req=null): Reply`
desc: Make req (default TestRequest::page()) current, call controller handle()
---
## fakeViews
sig: `static fakeViews(str $html=''): FakeEngine`
desc: Replace the views engine until reset()
---
## reset
sig: `static reset(): void`
desc: Between tests: forget every singleton but Config, routes registry, views engine, isDev
---
## setCurrentRequest
sig: `static setCurrentRequest(Request $req): void`
desc: Request::getCurrent() returns req, Action::getCurrent() its action
---

# FakeEngine
sig: `final class FakeEngine implements RenderingEngine`
desc: Records renders, returns the same html
notes: `$renders` = list of `['template'=>str, 'data'=>arr (with ctx, after fern:core:views:* filters), 'block'=>bool]`
---

ex:
```php
beforeEach(fn () => FernTest::reset());

it('refuses a call without the nonce', function () {
    Functions\when('wp_verify_nonce')->justReturn(false);
    $reply = FernTest::callAction(NewsletterController::class, TestRequest::action('subscribe', ['email' => 'a@b.c']));
    expect($reply?->getStatus())->toBe(403);
});
```
