# HTTP Layer

> Request handling, response building, action processing, and file uploads

## Overview

Four classes carry a request through Fern. `Request` reads what the client sent, `Reply` builds and sends the response, `Action` holds the name and arguments of a `callAction()` call, and `File` validates and stores uploaded files. The router passes the `Request` to your controller's `handle()` method and to each action, and sends the `Reply` they return.

## Quick Start

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class ProductsController extends Singleton implements Controller {
    public static string $handle = '42';

    public function handle(Request $request): Reply {
        // URL parameter, null when absent
        $page = max(1, (int) ($request->getUrlParam('page') ?? 1));

        // Body field of a POST form, null when absent
        $email = $request->isPost() ? $request->getBodyParam('email') : null;

        return new Reply(200, Views::render('Products', [
            'page' => $page,
            'email' => $email,
        ]));
    }
}
```

---

## Request

`Fern\Core\Services\HTTP\Request` wraps the incoming HTTP request and the WordPress query. It gives the headers, body, files, URL parameters and cookies, and the WordPress conditionals.

Fern removes the slashes WordPress adds to `$_GET`, `$_POST` and `$_COOKIE` (`wp_magic_quotes()`): URL parameters, form fields and cookies come back as the client sent them. They are not sanitized: sanitize them before use.

### Getting the Request

The router passes the request to `handle(Request $request)` and to each `#[Action]` method. Anywhere else (a service, a hook callback):

```php
use Fern\Core\Services\HTTP\Request;

$request = Request::getCurrent();
// Request extends Singleton: the same object
$request = Request::getInstance();
```

Do not write `new Request()`: it reads the superglobals into a second object that Fern does not use. In tests, `Fern\Core\Testing\TestRequest` builds a request from a method, a URL, headers and a body (see [Testing your theme](./testing.md)).

### HTTP Method Checks

| Method | Description |
|--------|-------------|
| `isGet(): bool` | The method is `GET` |
| `isPost(): bool` | The method is `POST` |
| `isPut(): bool` | The method is `PUT` |
| `isDelete(): bool` | The method is `DELETE` |

There is no `isPatch()`, `isHead()` or `isOptions()`: compare `getMethod()`, which is always upper case.

**Example:**
```php
public function handle(Request $request): Reply {
    if ($request->isDelete() || $request->getMethod() === 'PATCH') {
        return new Reply(405, ['error' => 'Method not allowed']);
    }

    if ($request->isPost()) {
        // Handle the form submission
        $data = $request->getBody();
    }

    return new Reply(200, Views::render('Page'));
}
```

### Special Request Types

| Method | Description |
|--------|-------------|
| `isAction(): bool` | The request carries an `X-Fern-Action` header, whatever its case. On the front end, the router runs an action only for a POST with this header |
| `isAjax(): bool` | `wp_doing_ajax()`: a request to `admin-ajax.php`, not any XHR or `fetch()` call |
| `isREST(): bool` | The `REST_REQUEST` constant is set (WordPress REST API) |
| `isCRON(): bool` | `wp_doing_cron()` |
| `isCLI(): bool` | The `WP_CLI` constant is set |
| `isXMLRPC(): bool` | The `XMLRPC_REQUEST` constant is set |
| `isAutoSave(): bool` | The `DOING_AUTOSAVE` constant is set |
| `isSitemap(): bool` | The file name of the URL path contains `sitemap` and ends with `.xml`. The query string is never read |
| `isSideRequest(): bool` | `isAjax()`, `isREST()`, `isCRON()` or `isCLI()` |

**Example:**
```php
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Wordpress\Events;

Events::on('init', function (): void {
    $request = Request::getCurrent();

    // Count page views only: skip admin-ajax, REST, cron, WP-CLI and Fern actions
    if ($request->isSideRequest() || $request->isAction()) {
        return;
    }

    // Record the view of $request->getUri()
});
```

### URL Parameters

URL parameters come from `$_GET`. A parameter written `tags[]=a&tags[]=b` comes back as an array.

#### `getUrlParam(string $key): mixed`

Gets a URL parameter, `null` when it is absent. There is no default argument: use `??`.

```php
// URL: /products?page=2&sort=price
$page = (int) ($request->getUrlParam('page') ?? 1);  // 2
$sort = $request->getUrlParam('sort');               // "price"
$filter = $request->getUrlParam('filter') ?? 'all';  // "all" (absent)
```

#### `getUrlParams(): ?array`

Gets all URL parameters. It never returns `null` in practice: an empty array when there are none.

```php
$params = $request->getUrlParams();
// ['page' => '2', 'sort' => 'price']
```

#### `getQueryString(): ?array`

Same array as `getUrlParams()`, parsed, not the raw query string.

#### `hasUrlParam(string $name): bool`

Checks if a URL parameter is set (`isset()`): `?search=` counts as set, a parameter set to `null` by `addUrlParam()` does not.

```php
if ($request->hasUrlParam('search')) {
    $query = $request->getUrlParam('search');
}
```

#### `hasNotUrlParam(string $name): bool`

The opposite of `hasUrlParam()`.

```php
if ($request->hasNotUrlParam('page')) {
    $page = 1; // Default to first page
}
```

#### `addUrlParam(string $name, mixed $value): Request`

Adds or replaces a URL parameter in the request object. Later `getUrlParam()` calls see it; `$_GET` and WordPress do not.

```php
$request->addUrlParam('processed', true);
```

#### `removeUrlParam(string $name): Request`

Removes a URL parameter from the request object, not from `$_GET`.

```php
$request->removeUrlParam('temp');
```

### Request Body

Fern reads and decodes the body once, on the first call to `getBody()`, `getBodyParam()`, `getFiles()` or `getAction()` (or `toArray()`). A request whose body Fern never reads (a REST or admin request) does not pay for it.

| Content type of the request | What `getBody()` returns |
|-----------------------------|--------------------------|
| `application/json` | The decoded JSON as an array; `[]` when the JSON is invalid or is not an object or an array |
| `application/x-www-form-urlencoded` | The fields, parsed with `parse_str()` |
| `multipart/form-data`, POST | `$_POST`, without WordPress' slashes; the files go to `getFiles()` |
| `multipart/form-data`, other methods | The fields parsed by `request_parse_body()` (PHP 8.4 and later); `[]` on older PHP or a malformed body |
| No content type, an empty body, any other type | `[]` |

#### `getBody(): mixed`

Gets the parsed body: always an array, following the table above.

```php
// JSON request: {"email": "user@example.com", "name": "John"}
$body = $request->getBody();
// ['email' => 'user@example.com', 'name' => 'John']
```

#### `getBodyParam(string $key): mixed`

Gets one field of the body, `null` when it is absent. There is no default argument: use `??`.

```php
$email = $request->getBodyParam('email');
$name = $request->getBodyParam('name') ?? 'Anonymous';
```

#### `getFiles(): ?array`

Gets the uploaded files of a multipart body, in the shape of `$_FILES` (`name`, `type`, `tmp_name`, `error`, `size` per field). `null` when the body is not `multipart/form-data`. For a multipart POST it is `$_FILES`; for a multipart PUT or PATCH it is the files `request_parse_body()` returns, which `$_FILES` does not hold. To get `File` objects, see [`File::getAllFromCurrentRequest()`](#filegetallfromcurrentrequest-array).

```php
$files = $request->getFiles();
$avatar = $files['avatar'] ?? null;
```

#### The raw body

There is no `getRawBody()`. Read `php://input` (empty for a multipart POST):

```php
$rawBody = (string) file_get_contents('php://input');
$signature = hash_hmac('sha256', $rawBody, (string) getenv('WEBHOOK_SECRET'));
```

### Headers

#### `getHeader(string $header): mixed`

Gets a request header, whatever the case of its name: a string, or `null` when absent.

```php
$contentType = $request->getHeader('Content-Type');
$authorization = $request->getHeader('authorization');
$customHeader = $request->getHeader('X-Custom-Header');
```

#### `getHeaders(): array`

Gets all request headers, from `getallheaders()`, with their names as the server gives them. Fern leaves the `Cookie` header out: read cookies with `getCookie()`.

```php
$headers = $request->getHeaders();
foreach ($headers as $name => $value) {
    error_log("$name: $value");
}
```

#### `hasHeader(string $header): bool`

Checks if a header is present, whatever the case of its name. A header sent with an empty value is present.

```php
if ($request->hasHeader('Authorization')) {
    $token = $request->getHeader('Authorization');
}
```

#### `getUserAgent(): string`

Gets the User-Agent (`$_SERVER['HTTP_USER_AGENT']`), `''` when none.

```php
$ua = $request->getUserAgent();
if (str_contains($ua, 'Mobile')) {
    // Mobile user
}
```

### Cookies

#### `getCookie(string $cookie): string|null`

Gets a cookie, `null` when it is absent or is an array (`name[]=…`).

```php
$sessionId = $request->getCookie('session_id');
$preferences = $request->getCookie('user_prefs');
```

#### `getCookies(): array`

Gets all cookies.

```php
$cookies = $request->getCookies();
```

#### `hasCookie(string $cookie): bool`

Checks if a cookie is set.

```php
if ($request->hasCookie('remember_me')) {
    // Auto-login user
}
```

### WordPress Context

These methods ask WordPress, so they answer once WordPress has run its main query (in a controller, an action, a view). On `init` they do not know the page yet.

#### `getId(): int`

Same as `getCurrentId()`: the ID of the post or page shown, of the term on a term archive, and on the blog page or another list of posts (post type, author or date archive, search) the ID of the first post listed. `-1` when there is none.

```php
$postId = $request->getId();
$post = get_post($postId);
```

#### `getCurrentId(): int`

On a term archive (category, tag, custom taxonomy), the term ID (`get_queried_object_id()`). Elsewhere, `get_the_ID()`, the ID of WordPress' global `$post`, or else the `ID` of the queried object. `-1` when there is none.

On a single post or page, that is the queried post. On a post archive or the blog page, the global `$post` is the first post listed, so `getCurrentId()` gives that post's ID: there, read `get_queried_object_id()` yourself.

The filter [`fern:core:http:request:queried_object_id`](#hooks) receives the ID found (never `-1`).

```php
$id = $request->getCurrentId();
```

#### `getPostType(): string|null`

Gets the current post type: on a single post or page, its post type; on a post type archive, the archived post type. `null` elsewhere (a term archive, the blog page, a search). Fern keeps the first answer for the rest of the request.

```php
$postType = $request->getPostType();
// 'post', 'page', 'product', null
```

#### `getTaxonomy(): string|null`

Gets the taxonomy of the queried term on a term archive, `null` elsewhere.

```php
$taxonomy = $request->getTaxonomy();
// 'category', 'post_tag', 'product_cat', null
```

### WordPress Conditionals

| Method | Description |
|--------|-------------|
| `isHome(): bool` | `is_home() \|\| is_front_page()`: the blog page or the front page |
| `isBlog(): bool` | `is_home()`: the blog page |
| `isPage(): bool` | `is_page()`: a WordPress page |
| `isArchive(): bool` | A category, tag, author, date, custom taxonomy or post type archive, or the blog page. Not a search |
| `isTerm(): bool` | The queried object is a term (category, tag, custom taxonomy) |
| `isCategory(): bool` | `is_category()` |
| `isTag(): bool` | `is_tag()` |
| `isTax(): bool` | `is_tax()`: a custom taxonomy archive, not a category or tag |
| `isAuthor(): bool` | `is_author()` |
| `isDate(): bool` | `is_date()` |
| `isPostTypeArchive(): bool` | `is_post_type_archive()` |
| `isSearch(): bool` | `is_search()` |
| `is404(): bool` | `is_404()` |
| `isAttachment(): bool` | `is_attachment()` |
| `isFeed(): bool` | `is_feed()` |
| `isAdmin(): bool` | `is_admin()`: an admin screen, and also `admin-ajax.php` |
| `isPagination(): bool` | `is_paged()`: page 2 and later of a list |

There is no `isFrontPage()` or `isSingle()`: call WordPress' `is_front_page()` and `is_single()`.

**Example:**
```php
public function handle(Request $request): Reply {
    if ($request->isPostTypeArchive()) {
        $query = new \WP_Query([
            'post_type' => $request->getPostType(),
            'paged' => max(1, (int) get_query_var('paged')),
        ]);

        return new Reply(200, Views::render('Archive', ['posts' => $query->posts]));
    }

    return new Reply(200, Views::render('Page', ['id' => $request->getId()]));
}
```

### Action Methods

#### `getAction(): Action`

Gets the [`Action`](#action) of this request, built from its body on the first call.

```php
$action = $request->getAction();
$name = $action->getName();
$email = $action->get('email');
```

### Other Methods

#### `getUrl(): string`

Gets the full URL: the home URL without its trailing slash, followed by the request URI.

```php
$url = $request->getUrl();
// "https://example.com/products?page=2"
```

#### `getUri(): string`

Gets the request URI (`$_SERVER['REQUEST_URI']`), query string included.

```php
$uri = $request->getUri();
// "/products?page=2"
```

#### `getMethod(): string`

Gets the HTTP method, upper case.

```php
$method = $request->getMethod();
// "GET", "POST", etc.
```

#### `getContentType(): string`

Gets the content type of the request (`$_SERVER['CONTENT_TYPE']`) with its parameters, `''` when none.

```php
$contentType = $request->getContentType();
// "application/json", "multipart/form-data; boundary=…", etc.
```

#### `get(string $key): mixed`

Gets a `$_SERVER` value, `null` when it is not set.

```php
$ip = $request->get('REMOTE_ADDR');
$https = $request->get('HTTPS');
```

#### `getCode(): int`

Gets the status WordPress expects for this request: `404` when `is_404()`, else `200`. This is not the status of a `Reply` (read that with `Reply::getStatus()`).

```php
$code = $request->getCode();
// 200 or 404
```

#### `getCountryFrom(): string|null`

Reads the region of the first language of the `Accept-Language` header: `fr-FR,fr;q=0.9` gives `"FR"`. `null` when the first language has no region in upper case (`fr`, `en-us`). This is the browser's language setting, not a location.

```php
$country = $request->getCountryFrom();
// "US", "FR", etc.
```

#### `set404(): never`

Turns the request into a 404 and answers it in place, without a redirect: Fern empties the main query, marks it as a 404, sends a 404 status and no-cache headers, renders the `_404` controller (its reply goes out with status 404), then exits. Without a `_404` controller, the response is a 404 with an empty body.

```php
if (get_post_status($request->getId()) !== 'publish') {
    $request->set404();
}
```

#### `toArray(): array`

Converts the request to an array, for debugging: `id`, `body`, `contentType`, `headers`, `code`, `method`, `requestedUri`, `userAgent`, `cookies`, `query`, the `is…` conditionals, `taxonomy` and `postType`. It reads the body.

```php
error_log(print_r($request->toArray(), true));
```

---

## Reply

`Fern\Core\Services\HTTP\Reply` is the response. Its setters return the reply, so calls chain.

### Constructor

#### `new Reply(int $status = 200, mixed $body = '', ?string $contentType = null, array $headers = [])`

| Name | Type | Default | Description |
|------|------|---------|-------------|
| `$status` | `int` | `200` | HTTP status code |
| `$body` | `mixed` | `''` | Response body |
| `$contentType` | `string\|null` | `null` | Content type. When `null`: `application/json` for an array body, `text/html` for anything else |
| `$headers` | `array<string, mixed>` | `[]` | Headers, name => value |

`send()` adds `; charset=` and the site charset (`blog_charset`) to the `Content-Type` header unless the type already has a charset.

**Example:**
```php
// HTML response
$reply = new Reply(200, '<h1>Hello</h1>');

// JSON response (array body)
$reply = new Reply(200, ['success' => true, 'items' => [1, 2, 3]]);

// Custom content type
$reply = new Reply(200, '<?xml version="1.0"?><feed/>', 'application/xml');
$reply = new Reply(404, 'Not Found', 'text/plain');

// With headers
$reply = new Reply(200, ['items' => []], null, [
    'Cache-Control' => 'max-age=3600',
]);
```

A JSON reply (`application/json`, or a `+json` type such as `application/ld+json`) needs an array body: `send()` throws `Fern\Core\Errors\ReplyParsingError` for any other body, except `''`, which it sends as `[]`.

### Sending Responses

#### `send(mixed $data = null): void`

Sends the reply and exits. It returns only for a [hijacked](#hijacking) reply, without sending anything.

The router sends the reply that `handle()` or an action returns: call `send()` yourself only in code the router does not wrap, such as a hook callback that answers and stops.

```php
$reply = new Reply(200, ['saved' => true]);
$reply->send(); // Outputs and exits

// Replace the body at send time
$reply->send(['updated' => true]);
```

What `send()` does, in order:

1. A non-null `$data` replaces the body.
2. On an action request (the current request has `X-Fern-Action`), adds the header `X-FERN-ACTION-REPLY: 1`.
3. Applies the filter `fern:core:reply:headers`, then sends the headers, the `Content-Type` and the status.
4. Applies the filter `fern:core:reply:will_be_send` to the body, then encodes it as JSON or casts it to a string.
5. On an action request, drops what earlier code printed into the output buffers (notices, stray `echo`), so the response holds only the body.
6. Writes the body, in 4 KB chunks with the trailers after it when the reply has `Transfer-Encoding: chunked` (see [Trailers](#trailers)).
7. Triggers the event `fern:core:reply:has_been_sent`.
8. For a page, when the filter [`fern:core:reply:finish_request`](./wordpress.md#ferncorereplyfinish_request) returns `true` (it is off by default), hands the page to the client and closes the connection (`fastcgi_finish_request()` under PHP-FPM, `litespeed_finish_request()` under LiteSpeed, with `ignore_user_abort(true)`): the visitor gets the page without waiting for the `shutdown` hooks, which still run after, but what they print is dropped and a header or cookie they set never leaves. An action reply always waits for the `shutdown` hooks.
9. Exits.

The arguments of each hook are in [Hooks](#hooks).

### Status Code

#### `code(int $code): Reply`

Sets the HTTP status code.

```php
$reply->code(201); // Created
$reply->code(404); // Not Found
```

#### `status(int $code): Reply` / `statusCode(int $code): Reply`

Aliases for `code()`.

```php
$reply->status(201);
$reply->statusCode(201);
```

#### `getStatus(): int`

Gets the status code. `Reply` has no `getCode` method.

```php
$status = $reply->getStatus();
```

### Content Type

#### `contentType(string $type): Reply`

Sets the content type.

```php
$reply->contentType('application/json');
$reply->contentType('text/plain');
$reply->contentType('application/xml');
```

#### `type(string $type): Reply`

Alias for `contentType()`.

#### `getContentType(): string`

Gets the current content type.

```php
$type = $reply->getContentType();
```

### Body

#### `getBody(): mixed`

Gets the response body.

```php
$body = $reply->getBody();
```

#### `setBody(mixed $body): Reply`

Sets the response body. It does not change the content type: an array body on a `text/html` reply goes out as an empty string.

```php
$reply->setBody(['updated' => true])->contentType('application/json');
$reply->setBody('<h1>New Content</h1>');
```

### Headers

Reply header names are plain array keys: `Cache-Control` and `cache-control` are two entries. `send()` casts each value to a string (`true` becomes `1`).

#### `setHeader(string $key, mixed $value): Reply`

Sets a response header.

```php
$reply->setHeader('X-Custom-Header', 'value');
$reply->setHeader('Cache-Control', 'no-cache');
$reply->setHeader('X-Request-Id', uniqid());
```

#### `getHeader(string $key): mixed`

Gets a header value, `null` when it is not set.

```php
$cacheControl = $reply->getHeader('Cache-Control');
```

#### `getHeaders(): array`

Gets all headers of the reply. Headers sent elsewhere with PHP's `header()` are not in it.

```php
$headers = $reply->getHeaders();
```

#### `hasHeader(string $key): bool`

Checks if a header is set (`isset()`: a header set to `null` counts as absent).

```php
if ($reply->hasHeader('Cache-Control')) {
    // Already set
}
```

#### `removeHeader(string $key): Reply`

Removes a header from the reply.

```php
$reply->removeHeader('Cache-Control');
```

#### `resetHeader(): Reply`

Removes all headers.

```php
$reply->resetHeader();
```

### Trailers

A trailer is a header sent after the body, in a chunked response. When a reply has trailers, `send()` adds `Transfer-Encoding: chunked` and a `Trailer` header, writes the body in 4 KB chunks, then the trailers after the last chunk. Fern writes the chunk framing itself: check that your web server passes such a response through unchanged.

#### `addTrailer(string $headerName, mixed $value): Reply`

Adds a trailer.

```php
$reply->addTrailer('X-Checksum', hash('sha256', (string) $reply->getBody()));
```

#### `getTrailers(): array`

Gets all trailers.

```php
$trailers = $reply->getTrailers();
```

#### `hasTrailer(string $name): bool`

Checks if a trailer exists.

```php
if ($reply->hasTrailer('X-Checksum')) {
    // Trailer is set
}
```

#### `removeTrailer(string $headerName): Reply`

Removes a trailer.

```php
$reply->removeTrailer('X-Checksum');
```

#### `resetTrailers(): Reply`

Removes all trailers.

```php
$reply->resetTrailers();
```

### Redirects

#### `redirect(string $to)`

Redirects to a URL and exits. The status is the reply's status when it is a 3xx, else `302`: to send a 301, create the reply with that status. `redirect()` sends the reply's headers, then calls `wp_safe_redirect()`, which sends a URL on a host WordPress does not allow (filter `allowed_redirect_hosts`) to `admin_url()` instead. The `shutdown` hooks run before the client gets the redirection, so the cookies they set leave with it (`fern:core:reply:finish_request` does not apply). It skips the `fern:core:reply:headers` filter and the `fern:core:reply:has_been_sent` event. On a hijacked reply it returns without doing anything.

```php
public function handle(Request $request): Reply {
    // 302 to the login page, back here after
    if (!is_user_logged_in()) {
        (new Reply())->redirect(wp_login_url($request->getUrl()));
    }

    // Permanent redirect: the reply status is used
    if ($request->getId() === 12) {
        (new Reply(301))->redirect(home_url('/new-page/'));
    }

    // Another host: allow it first
    if ($request->hasUrlParam('pay')) {
        Filters::on('allowed_redirect_hosts', fn (array $hosts): array => [...$hosts, 'pay.example.com']);
        (new Reply(303))->redirect('https://pay.example.com/checkout');
    }

    return new Reply(200, Views::render('Account'));
}
```

### Hijacking

#### `hijack(): Reply`

Marks the reply as hijacked: `send()` and `redirect()` then return at once, without sending anything, closing the connection or running a hook. Use it when your code writes the response itself (a stream, a file download).

The router expects a reply it can send. In a controller, write the response and end the request with `exit` in the same method: if `handle()` returns a hijacked reply, the router throws a `RouterException`.

```php
public function handle(Request $request): Reply {
    $reply = (new Reply())->hijack();

    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');

    foreach (['started', 'halfway', 'done'] as $step) {
        echo 'data: ' . wp_json_encode(['step' => $step]) . "\n\n";
        flush();
        sleep(1);
    }

    exit;
}
```

#### `resetHijack(): Reply`

Removes the hijack mark: `send()` and `redirect()` work again.

```php
$reply->resetHijack();
$reply->send();
```

### Serialization

`#[CacheReply]` stores replies with `toArray()` and replays them with `fromArray()`.

#### `toArray(): array`

Converts the reply to an array: `content_type`, `body`, `headers`, `trailers`, `status`, `hijacked`, `__class`, `__timestamp`. A JSON reply keeps its array body (`[]` when the body is not an array); any other body becomes a string (a stream is read, an object with `__toString()` is cast).

```php
$data = $reply->toArray();
set_transient('cached_reply', $data, HOUR_IN_SECONDS);
```

#### `Reply::fromArray(array $data): Reply`

Creates a reply from an array made by `toArray()`, trailers and hijack mark included.

```php
$data = get_transient('cached_reply');
if (is_array($data)) {
    Reply::fromArray($data)->send();
}
```

#### `jsonSerialize(): array`

Returns `toArray()`. `Reply` does not implement `JsonSerializable`, so `json_encode($reply)` does not call it: encode `$reply->toArray()`.

### Fluent Interface

Chain methods for concise response building:

```php
public function handle(Request $request): Reply {
    return (new Reply(200, ['id' => $request->getId()]))
        ->code(201)
        ->setHeader('X-Custom', 'value')
        ->setHeader('Cache-Control', 'max-age=3600')
        ->contentType('application/json');
}
```

---

## Action

`Fern\Core\Services\Actions\Action` holds the name and arguments of an action call, the request `callAction()` of `@ferndev/core` sends: a POST to the URL of the current page, with the `X-Fern-Action` header and the body `{action, args}`.

Fern builds it from the request body: the name is the body's `action` field when it is a string, the arguments its `args` field when it is an array. For a `multipart/form-data` body (`callAction()` with a `FormData`), the arguments are `args` plus every other field of the body except `action` and `args`. The nonce of `#[Nonce]` travels in the arguments, as `_nonce`.

### Getting the Action

`Fern\Core\Services\Actions\Action` and the attribute `Fern\Core\Services\Actions\Attributes\Action` share their short name: a file that uses both imports one under another name.

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Actions\Action;
use Fern\Core\Services\Actions\Attributes\Action as ActionAttr;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;

class ContactController extends Singleton implements Controller {
    public static string $handle = 'contact';

    public function handle(Request $request): Reply {
        return new Reply(200, '<h1>Contact</h1>');
    }

    #[ActionAttr]
    public function submitForm(Request $request): Reply {
        // The action of this request
        $action = $request->getAction();

        // Or the action of the current request, from anywhere
        $same = Action::getCurrent();

        return new Reply(200, ['name' => $action->getName(), 'args' => $same->getRawArgs()]);
    }
}
```

`Action::getCurrent()` returns `Request::getCurrent()->getAction()`. `new Action(Request $req)` builds the action of another request; you rarely need it.

### Methods

#### `getName(): string|null`

Gets the action name, `null` when the body has no string `action` field.

```php
$name = $action->getName();
// "submitForm", "addToCart", etc.
```

#### `isBadRequest(): bool`

`true` when the body has no string `action` field. The router answers such a request with `400 Bad Request` before any action runs, so inside an action it is always `false`. It helps in code that reads the action outside the router.

```php
if ($action->isBadRequest()) {
    return;
}
```

#### `get(string $argument, mixed $default = null): mixed`

Gets an argument, `$default` when it is absent or `null`.

```php
$email = $action->get('email');
$count = $action->get('count', 1);
$options = $action->get('options', []);
```

#### `getRawArgs(): array`

Gets all arguments, `_nonce` included.

```php
$args = $action->getRawArgs();
// ['email' => 'user@example.com', 'name' => 'John', '_nonce' => '…']
```

#### `has(string $key): bool`

Checks if an argument is set (`isset()`: an argument sent as `null` counts as absent).

```php
if ($action->has('email')) {
    $email = sanitize_email($action->get('email'));
}
```

#### `hasNot(string $key): bool`

The opposite of `has()`.

```php
if ($action->hasNot('optional_field')) {
    // Use default value
}
```

#### `add(string $argumentName, mixed $argumentValue): Action`

Sets an argument.

```php
$action->add('timestamp', time());
$action->add('user_id', get_current_user_id());
```

#### `update(string $argumentName, mixed $argumentValue): Action`

Sets an argument: the same as `add()`.

```php
$action->update('email', strtolower((string) $action->get('email')));
```

#### `remove(string $argumentName): Action`

Removes an argument.

```php
$action->remove('sensitive_data');
```

#### `merge(array $data): Action`

Merges arguments: a key of `$data` replaces the argument of the same name.

```php
$action->merge([
    'processed_at' => time(),
    'ip_address' => $_SERVER['REMOTE_ADDR'] ?? '',
]);
```

#### `setName(string $name): Action`

Sets the action name. The router reads the name before it runs the action, so this does not change which method runs.

```php
$action->setName('newActionName');
```

The router applies two filters to actions, `fern:core:action:can_run` and `fern:core:action:light_main_query`: see [Action Filters](./wordpress.md#action-filters).

---

## File

`Fern\Core\Services\HTTP\File` is one uploaded file. `upload()` validates it and moves it into the WordPress uploads folder.

### Getting Files

#### `File::getAllFromCurrentRequest(): array`

Gets the uploaded files of the current request as a list of `File`, from `$_FILES`. A field `avatar` gives one file of ID `avatar`; a field `photos[]` gives one file per upload, of IDs `photos_0`, `photos_1`… A field left empty is in the list too, with the error `UPLOAD_ERR_NO_FILE`.

PHP fills `$_FILES` for a POST only. For a multipart PUT or PATCH, build the files from [`$request->getFiles()`](#getfiles-array) with the constructor.

```php
use Fern\Core\Services\HTTP\File;

$files = File::getAllFromCurrentRequest();
foreach ($files as $file) {
    if ($file->getError() === UPLOAD_ERR_OK && $file->isFileExtensionAllowed()) {
        $file->upload();
        $url = $file->getUrl();
    }
}
```

#### `new File(string $id, string $name, string $fullPath, string $type, string $tmp_name, int $error, int $size)`

Builds a file from the values of one `$_FILES` entry. `upload()` accepts it only when `$tmp_name` is a file PHP received in an HTTP upload.

```php
use Fern\Core\Services\HTTP\File;

foreach ($request->getFiles() ?? [] as $id => $data) {
    if (is_string($data['name'] ?? null)) {
        $file = new File((string) $id, $data['name'], '', $data['type'], $data['tmp_name'], $data['error'], $data['size']);
        $file->upload('documents');
    }
}
```

### File Properties (Readonly)

| Property | Type | Description |
|----------|------|-------------|
| `$id` | `string` | Field name in the form (`photos_0` for the first file of `photos[]`) |
| `$name` | `string` | Original file name, as the client sent it |
| `$fileName` | `string` | File name without extension |
| `$fileExtension` | `string` | File extension, `''` when none |
| `$type` | `string` | MIME type the client declared (not checked: `upload()` checks the real type) |
| `$tmp_name` | `string` | Temporary file path |
| `$error` | `int` | PHP upload error code (`UPLOAD_ERR_OK` is `0`) |
| `$size` | `int` | Size in bytes |

### Getters

```php
$file->getId();            // "avatar"
$file->getName();          // "photo.jpg"
$file->getFileName();      // "photo"
$file->getFileExtension(); // "jpg"
$file->getType();          // "image/jpeg", as declared by the client
$file->getTmpName();       // "/tmp/phpXXXXXX"
$file->getFullPath();      // Path of the stored file after upload(), '' before
$file->getUrl();           // URL of the stored file after upload(), null before
$file->getError();         // UPLOAD_ERR_OK (0)
$file->getSize();          // 102400
```

`setFullPath(string $fullPath): void` and `setUrl(string $url): void` set the last two; `upload()` calls them.

### Upload Methods

#### `upload(?string $path = null): void`

Moves the file into the WordPress uploads folder: `$path` is a subfolder of it, or the default year/month folder when `null`. It throws `Fern\Core\Errors\FileHandlingError` when a check fails:

1. The extension, in any case, is not in `getNotAllowedFileExtensions()`.
2. The upload error code is `UPLOAD_ERR_OK`; else the message names the PHP error.
3. The file came through an HTTP upload (`is_uploaded_file()`): a `File` built by hand around a file already on the server is refused (`File was not uploaded through HTTP.`). Multipart bodies sent with POST, PUT or PATCH pass. To copy a server file into the media folder, use WordPress' `wp_upload_bits()` or `media_handle_sideload()`.
4. The real MIME type of the file (read with `finfo`, not the one the client declared) is in `FileConstants::ALLOWED_MIME_TYPES`, filtered by `fern:core:file:allowed_mime_types`.
5. `$path` stays inside the uploads folder: Fern strips its leading `/`, and refuses `..` and any path that resolves outside.

Then `wp_handle_upload()` stores the file, with its own type check (WordPress' `upload_mimes`, which the `core.upload_mimes` config extends) and a unique file name (`wp_unique_filename()`). After it, `getFullPath()` and `getUrl()` give the stored file. Fern deletes the temporary file whether the upload succeeds or fails. The file is not added to the Media Library: call `wp_insert_attachment()` for that.

On the front end, where `wp_handle_upload()` is not loaded, Fern requires `wp-admin/includes/file.php`, `image.php` and `media.php` from `<root>/public/wp/`, and throws `FileHandlingError` when they are not there.

```php
// Default upload directory
$file->upload();

// Custom subdirectory, created when missing
$file->upload('avatars/2024');
$file->upload('documents');
```

#### `isFileExtensionAllowed(): bool`

Checks the extension against `getNotAllowedFileExtensions()`, in any case. `upload()` runs this check too.

```php
public function handle(Request $request): Reply {
    foreach (File::getAllFromCurrentRequest() as $file) {
        if (!$file->isFileExtensionAllowed()) {
            return new Reply(400, ['error' => 'File type not allowed']);
        }
    }

    return new Reply(200, ['ok' => true]);
}
```

#### `delete(): void`

Deletes the stored file (`getFullPath()`) and the temporary file, when they exist.

```php
$file->delete();
```

#### `validateUploadDir(array $uploads): array` and `makeFilenameUnique(string $dir, string $name): string`

Public because WordPress calls them during `upload()` (an `upload_dir` filter and the `unique_filename_callback`). Do not call them yourself.

### Static Methods

#### `File::getNotAllowedFileExtensions(): array`

Gets the blocked file extensions: `FileConstants::DISALLOWED_FILE_EXTENSIONS`, filtered by `fern:core:file:disallowed_upload_extensions`.

```php
$blocked = File::getNotAllowedFileExtensions();
// ['exe', 'bat', 'cmd', ..., 'php', ..., 'html', 'svg', 'svgz']
```

### FileConstants

`Fern\Core\Services\HTTP\FileConstants` holds the two default lists:

- `ALLOWED_MIME_TYPES`: images (JPEG, PNG, GIF, WebP, BMP, TIFF, AVIF), documents (PDF, Word, Excel, PowerPoint, plain text, CSV, RTF), archives (ZIP, RAR, 7z, tar, gzip), audio (MP3, WAV, MIDI, Ogg, M4A, AAC), video (MP4, MPEG, QuickTime, WebM, AVI, WMV, 3GP) and fonts (TTF, OTF, WOFF, WOFF2). No SVG.
- `DISALLOWED_FILE_EXTENSIONS`: executables and scripts (`exe`, `bat`, `sh`, `js`, `py`, `jar`…), every PHP extension (`php`, `phtml`, `phar`, `php3` to `php8`…), server files (`htaccess`, `htpasswd`, `ini`), `sql`, HTML (`html`, `htm`, `xhtml`, `shtml`) and SVG (`svg`, `svgz`).

### Serialization

#### `toArray(): array`

Converts the file to an array.

```php
$data = $file->toArray();
// ['id' => 'avatar', 'name' => 'photo.jpg', 'type' => 'image/jpeg', 'size' => 102400, 'url' => null]
```

### Complete Upload Example

```php
use Fern\Core\Errors\FileHandlingError;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\HTTP\File;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;

#[Action]
#[Nonce('upload_avatar')]
public function uploadAvatar(Request $request): Reply {
    $files = File::getAllFromCurrentRequest();

    if ($files === [] || $files[0]->getError() === UPLOAD_ERR_NO_FILE) {
        return new Reply(400, ['error' => 'No file uploaded']);
    }

    $file = $files[0];

    if (!in_array(strtolower($file->getFileExtension()), ['jpg', 'jpeg', 'png', 'webp'], true)) {
        return new Reply(400, ['error' => 'Only images allowed']);
    }

    if ($file->getSize() > 2 * MB_IN_BYTES) {
        return new Reply(400, ['error' => 'File too large']);
    }

    try {
        // upload() checks the real MIME type and the extension again
        $file->upload('avatars/' . get_current_user_id());

        return new Reply(200, [
            'success' => true,
            'url' => $file->getUrl(),
        ]);
    } catch (FileHandlingError $e) {
        return new Reply(400, [
            'error' => $e->getMessage(),
        ]);
    }
}
```

---

## Hooks

The filters and the event these classes apply. `Filters::on()` and `Events::on()` count the parameters of your callback, so a callback that needs the `Reply` declares it. Examples are on the [WordPress Integration](./wordpress.md#fern-specific-hooks) page.

| Hook | Type | Arguments | Return | Applied by |
|------|------|-----------|--------|------------|
| `fern:core:http:request:queried_object_id` | filter | `int $id` | `int` | `Request::getCurrentId()` and `getId()`, when they found an ID (never for `-1`) |
| `fern:core:reply:headers` | filter | `Reply $reply` | `Reply`: the next callback receives what yours returns, so return `$reply`. Fern ignores the final value: change the reply in place | `Reply::send()`, before the headers go out. Not `redirect()` |
| `fern:core:reply:will_be_send` | filter | `mixed $body`, `Reply $reply` | The body: an array for a JSON reply (encoded after), else a value cast to a string | `Reply::send()` |
| `fern:core:reply:has_been_sent` | event | `Reply $reply` | none | `Reply::send()`, after the body is written, before the connection closes |
| `fern:core:reply:finish_request` | filter | `bool $finish` (default `false`), `Reply $reply` | `bool`: `true` closes the connection of a page before the `shutdown` hooks | `Reply::send()` of a page (not an action, not `redirect()`) |
| `fern:core:file:disallowed_upload_extensions` | filter | `array $extensions` | `array` | `File::getNotAllowedFileExtensions()`, so `isFileExtensionAllowed()` and `upload()` |
| `fern:core:file:allowed_mime_types` | filter | `array $types` | `array` | `File::upload()` |

```php
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Wordpress\Filters;

Filters::on('fern:core:reply:headers', function (Reply $reply): Reply {
    $reply->setHeader('X-Frame-Options', 'SAMEORIGIN');

    return $reply;
});

Filters::on('fern:core:file:allowed_mime_types', function (array $types): array {
    $types[] = 'application/json';

    return $types;
});
```

---

## Common Patterns

### Form Submission with Validation

```php
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;

#[Action]
#[Nonce('contact_form')]
public function submitContact(Request $request): Reply {
    $action = $request->getAction();

    // Validate required fields
    $name = sanitize_text_field((string) $action->get('name', ''));
    $email = sanitize_email((string) $action->get('email', ''));
    $message = sanitize_textarea_field((string) $action->get('message', ''));

    if ($name === '' || $email === '' || $message === '') {
        return new Reply(400, [
            'success' => false,
            'error' => 'All fields are required',
        ]);
    }

    if (!is_email($email)) {
        return new Reply(400, [
            'success' => false,
            'error' => 'Invalid email address',
        ]);
    }

    // Process form...

    return new Reply(200, [
        'success' => true,
        'message' => 'Thank you for your message!',
    ]);
}
```

### Conditional Response Types

```php
public function handle(Request $request): Reply {
    $data = ['title' => get_the_title($request->getId())];

    // JSON for a client that asks for it
    if (str_contains((string) $request->getHeader('Accept'), 'application/json')) {
        return new Reply(200, $data);
    }

    // HTML for a browser
    return new Reply(200, Views::render('Page', $data));
}
```

### File Upload with Multiple Files

```php
use Fern\Core\Errors\FileHandlingError;

#[Action]
public function uploadImages(Request $request): Reply {
    $files = File::getAllFromCurrentRequest();
    $uploaded = [];
    $errors = [];

    foreach ($files as $file) {
        try {
            $file->upload('gallery');
            $uploaded[] = [
                'name' => $file->getName(),
                'url' => $file->getUrl(),
            ];
        } catch (FileHandlingError $e) {
            $errors[] = $file->getName() . ': ' . $e->getMessage();
        }
    }

    return new Reply(200, [
        'uploaded' => $uploaded,
        'errors' => $errors,
    ]);
}
```

---

## See Also

- [Core Classes](./core.md) - Fern, Config, Context, Singleton
- [Controllers](./controllers.md) - Controller implementation, actions
- [Security Attributes](./controllers.md#security-attributes) - Nonce, RequireCapabilities, CacheReply
- [Frontend Integration](./frontend.md#callaction) - callAction usage
- [WordPress Integration](./wordpress.md#fern-specific-hooks) - Fern hooks
- [Testing your theme](./testing.md) - TestRequest, FernTest
