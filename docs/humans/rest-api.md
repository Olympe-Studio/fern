# REST API

> `Fern\Core\Services\REST\API`: WordPress REST routes declared in one line each

## Overview

`API` declares routes of the WordPress REST API. Each route has an HTTP method, a path under `/wp-json/<namespace>/v<version>/` (`/wp-json/fern/v1/` by default), a callback that receives Fern's `Request` and returns a `Reply`, and a permission: a callback that says who may call the route, or `API::public()` for a route open to everyone on purpose. A route declared without a permission is refused. `API` registers its routes with `register_rest_route()` when WordPress fires `rest_api_init`, and turns an exception in a callback into a logged 500 reply.

## Quick start

```php
<?php
// src/App/_api.php
declare(strict_types=1);

use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\REST\API;

API::config(['namespace' => 'shop']);

// GET /wp-json/shop/v1/products: anyone may read the catalog.
API::get('/products', function (Request $request): Reply {
    $category = $request->getUrlParam('category');

    return new Reply(200, ['category' => $category, 'products' => []]);
}, API::public());

// POST /wp-json/shop/v1/orders/export: shop managers only.
API::post('/orders/export', function (Request $request): Reply {
    $from = $request->getBodyParam('from');

    return new Reply(200, ['from' => $from, 'queued' => true]);
}, fn (WP_REST_Request $request): bool => current_user_can('manage_woocommerce'));
```

```bash
curl https://example.com/wp-json/shop/v1/products?category=tools
```

---

## Where to declare routes

Declare routes in an `App/_*.php` file (Fern includes every `App/_*.php` file at boot) or in `App::boot()`. Both run inside `Fern::defineConfig()`, on every request, before WordPress fires `rest_api_init`.

The first `API::` call creates the `API` singleton, which hooks its `registerRoutes()` on `rest_api_init`. On that hook it calls `register_rest_route()` once per route declared so far. A route declared after `rest_api_init` has fired (in a controller's `handle()`, for example) is never registered. Controllers do not run on a REST request anyway.

---

## Configuration: `API::config()`

#### `API::config(array $config): API`

Merges `$config` into the current configuration and returns the `API` instance.

| Key | Type | Default | Effect |
|---|---|---|---|
| `namespace` | `string` | `'fern'` | First segment of the URL. Slashes at both ends are trimmed. |
| `version` | `string` | `'1'` | Second segment, written `v<version>`: `'2'` gives `/wp-json/<namespace>/v2/`. |
| `useFernReply` | `bool` | `true` | `true`: the callback returns a `Reply` that Fern sends itself, and refusals and errors are Fern replies. `false`: the callback returns data that WordPress serves in a `WP_REST_Response`. See [Callbacks](#callbacks). |

```php
API::config([
    'namespace' => 'shop',
    'version' => '2',
]);
// Routes now answer under /wp-json/shop/v2/
```

- `API` reads its configuration on `rest_api_init`, when it registers the routes. All routes share one configuration: the last `API::config()` call wins for every route, including the ones declared before it. For a second namespace, call `register_rest_route()` yourself.
- Do not put the version in `namespace` (`'shop/v1'` gives `/wp-json/shop/v1/v1/`).
- This configuration is not part of `Fern::defineConfig()`: there is no config key for it.

---

## Declaring routes

#### `API::get(string $path, callable $callback, ?callable $permission = null): API`

One signature for the five methods:

- `API::get(string $path, callable $callback, ?callable $permission = null): API`
- `API::post(string $path, callable $callback, ?callable $permission = null): API`
- `API::put(string $path, callable $callback, ?callable $permission = null): API`
- `API::delete(string $path, callable $callback, ?callable $permission = null): API`
- `API::patch(string $path, callable $callback, ?callable $permission = null): API`

**Parameters:**
| Name | Type | Required | Description |
|---|---|---|---|
| `$path` | `string` | Yes | Path under the namespace, `'/products'`. Slashes at both ends are trimmed, so `'/products'`, `'products'` and `'/products/'` are the same route. |
| `$callback` | `callable(Request): mixed` | Yes | Receives `Request::getCurrent()`. Returns a `Reply` with `useFernReply` (the default), data without. |
| `$permission` | `callable(WP_REST_Request): bool\|WP_Error` | Yes in practice | Who may call the route: `true` lets the request in, `false` or a `WP_Error` refuses it. `API::public()` for everyone. Without it the route is refused (see [Permissions](#permissions)). |

**Returns:** the `API` instance

**Throws:** `InvalidArgumentException`
- `Route collision: GET:products` when the same method and path were declared before, in development and in production;
- in development only, `REST route GET products has no permission: pass a permission callback as the third argument, or API::public() to open it to everyone on purpose.`

**Example:**
```php
use App\Services\Newsletter;

API::post('/newsletter', function (Request $request): Reply {
    $email = $request->getBodyParam('email');

    if (!is_string($email) || !is_email($email)) {
        return new Reply(422, ['message' => 'Invalid email']);
    }

    Newsletter::subscribe($email);

    return new Reply(201, ['subscribed' => true]);
}, API::public());

API::delete('/newsletter', [Newsletter::class, 'unsubscribeCurrentUser'], fn (WP_REST_Request $request): bool => is_user_logged_in());
```

The path follows WordPress's route syntax, so a regex route such as `'/products/(?P<id>\d+)'` matches `/products/42`. The callback does not receive the matched `id`, though: it gets Fern's `Request`, not the `WP_REST_Request`. Pass values in the query string (`getUrlParam()`) or the body (`getBody()`, `getBodyParam()`).

---

#### `API::public(): Closure`

The permission of a route open to everyone on purpose. It returns a closure that always returns `true`.

```php
API::get('/opening-hours', fn (Request $request): Reply => new Reply(200, ['open' => '9:00', 'close' => '18:00']), API::public());
```

A route that writes (POST, PUT, PATCH, DELETE) should use `API::public()` only when it protects itself in another way: a nonce, a captcha, a signed key.

---

#### `hasRouteCollision(string $key): bool` and `registerRoutes(): void`

Two public instance methods that `API` uses itself. `hasRouteCollision('GET:products')` tells whether a route with this key (`<METHOD>:<path without the outer slashes>`) is declared. `registerRoutes()` is the `rest_api_init` callback: do not call it.

```php
$declared = API::config([])->hasRouteCollision('GET:products');
```

---

## Permissions

The third argument says who may call the route:

- **A permission callback.** WordPress calls it with the `WP_REST_Request` before the route's callback. `true` lets the request in. `false` or a `WP_Error` refuses it: with `useFernReply`, Fern answers **403** `{"message": "Forbidden", "code": 403, "success": false}`; without, WordPress answers the refusal (`rest_forbidden`, 401 for a visitor and 403 for a logged-in user, or the status of your `WP_Error`).
- **`API::public()`.** The route is open to everyone.

A route declared without either is never open by mistake:

| Environment | What happens |
|---|---|
| Development (`WP_ENV` = `development`, `Fern::isDev()`) | The declaration throws an `InvalidArgumentException` that names the route. |
| Production | The route is registered but answers **401** to every request: `{"message": "Unauthorized", "code": 401, "success": false}` with `useFernReply`, a `WP_Error` `rest_forbidden` with status 401 without. |

In Fern 2 such a route was open to everyone. To migrate, decide for each route without a third argument who may call it: `API::public()` for a public read, a callback such as `fn (WP_REST_Request $request): bool => current_user_can('edit_posts')` otherwise.

The permission callback runs as WordPress's `permission_callback`, so the user is known only when the request authenticates: a logged-in browser call sends the `X-WP-Nonce` header with `wp_create_nonce('wp_rest')`, a server-to-server call uses an application password.

---

## Callbacks

The callback receives `Request::getCurrent()`: read the query string with `getUrlParam()`, a JSON or form body with `getBody()` and `getBodyParam()`, headers with `getHeader()`. What it returns depends on `useFernReply`.

### With `useFernReply` (the default)

- Return a `Reply`. Fern sends it (status, headers, body; an array body is sent as JSON) and ends the request, as for a page. The `fern:core:reply:*` hooks apply (see [HTTP](./http.md)).
- Anything else is an error: the request answers 500 and the log reads `Invalid reply for endpoint GET : /shop/v1/products. When useFernReply is true, the handler must return a Fern\Core\Services\HTTP\Reply instance.`
- Fern sends the reply and exits while WordPress dispatches the request. WordPress's filters that run after the callback (`rest_post_dispatch`, `rest_pre_serve_request`, through which WordPress sends its CORS `Access-Control-Allow-Origin` header) do not run, and `_fields` or `_envelope` have no effect. Set the headers you need on the `Reply`.

### With `'useFernReply' => false`

- Return data (an array, a scalar). Fern wraps it in `new WP_REST_Response($data, 200)` and WordPress serves it with its usual filters.
- The status is always 200: a returned `WP_Error` or `WP_REST_Response` is wrapped as data, not used as the response. Throw an exception for an error (500).

```php
API::config(['namespace' => 'legacy', 'useFernReply' => false]);

API::get('/ping', fn (Request $request): array => ['pong' => time()], API::public());
```

### Exceptions

An exception thrown by the callback never reaches the visitor. Fern logs it with `Logger::error('REST handler execution failed', [...])` (context: `error_id`, `route`, `method`, `exception`, `message`, `file`, `line`) and answers 500:

```json
{"message": "Internal server error.", "error_id": "rest_0b7e9c3a-…", "code": 500, "success": false}
```

Without `useFernReply` it is a `WP_Error` `rest_error` with the same message, status 500 and `error_id`. Search the log for the `error_id` a client reports.

---

## Hooks

`API` applies no `fern:*` hook of its own. It uses WordPress's `rest_api_init` action to register the routes. With `useFernReply`, the `Reply` it sends goes through `fern:core:reply:headers`, `fern:core:reply:will_be_send`, `fern:core:reply:has_been_sent` and `fern:core:reply:finish_request`, like any page reply.

## Configuration keys

None in `Fern::defineConfig()`. `API::config()` holds the namespace, version and `useFernReply`. `Fern::isDev()` (the `WP_ENV` constant) decides whether a route without a permission throws.

---

## Pitfalls

- **A route without a permission works in production but not in development, or the reverse.** In development the declaration throws; in production the route answers 401. Give every route a third argument.
- **Collisions throw in production too.** Declaring `GET /products` twice (in two `_*.php` files, for example) throws `Route collision: GET:products` on every request. `GET` and `POST` on the same path are two routes.
- **One namespace per site.** `API::config()` applies to all routes, whatever the order of the calls.
- **No path parameters in the callback.** A regex route matches, but the callback cannot read the captured values.
- **`useFernReply` and a non-`Reply` return value give a 500**, logged, not a PHP error on screen.
- **Late declarations are lost.** Declare routes at load time (an `App/_*.php` file or `App::boot()`), not inside a hook that runs after `rest_api_init`.

### Registering a route with WordPress directly

For what `API` does not cover (path parameters, several namespaces, `args` validation), call `register_rest_route()` on `rest_api_init`:

```php
use Fern\Core\Wordpress\Events;

Events::on('rest_api_init', function (): void {
    register_rest_route('shop/v1', '/products/(?P<id>\d+)', [
        'methods' => 'GET',
        'callback' => fn (WP_REST_Request $request): WP_REST_Response => new WP_REST_Response(['id' => (int) $request['id']]),
        'permission_callback' => '__return_true',
    ]);
});
```

---

## See also

- [HTTP Layer](./http.md) - `Request` and `Reply`
- [Logger](./logger.md) - where the 500 errors are logged
- [WordPress Integration](./wordpress.md) - Events and Filters
