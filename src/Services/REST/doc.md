# REST API Service

Service to handle WordPress REST API endpoints with typed responses.

## Usage

```php
// ./App/API/_api.php

use Fern\Core\Services\REST\API;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\HTTP\Reply;

// Use in a bare file, no hooks required.
API::config([
  'namespace' => 'my-namespace',
  'useFernReply' => true
]);

// A route open to everyone, on purpose: API::public().
API::get('/endpoint', function(Request $request): Reply {
  return new Reply(200, [
    'success' => true,
    'data' => ['items' => []]
  ]);
}, API::public());

// A route for some users only: a permission callback that receives the WP_REST_Request.
API::post('/orders/export', function(Request $request): Reply {
  return new Reply(200, ['success' => true]);
}, fn (WP_REST_Request $request): bool => current_user_can('manage_woocommerce'));

// The above registers https://example.com/wp-json/my-namespace/v1/endpoint (GET, anyone)
// and https://example.com/wp-json/my-namespace/v1/orders/export (POST, shop managers).
// You can test the first with `curl -X GET https://example.com/wp-json/my-namespace/v1/endpoint`
```

## Permissions

Every route states who may call it, in the third argument:

- a permission callback: it receives the `WP_REST_Request` and returns `true` to let the request in, `false` or a
  `WP_Error` to refuse it (with `useFernReply`, a 403 `Forbidden` reply; without, WordPress answers the refusal);
- `API::public()`: the route is open to everyone, on purpose.

A route declared without either is never open by mistake. In development (`WP_ENV` = `development`) its declaration
throws an `InvalidArgumentException` that names the route; in production the route answers **401 `Unauthorized`** to
every request. Since Fern 3.0 (before, such a route was open to everyone).

## API Methods

- `get(string $path, callable $callback, ?callable $permission)`
- `post(string $path, callable $callback, ?callable $permission)`
- `put(string $path, callable $callback, ?callable $permission)`
- `delete(string $path, callable $callback, ?callable $permission)`
- `patch(string $path, callable $callback, ?callable $permission)`
- `public(): Closure` - the permission of a route open to everyone

## Configuration

```php
array{
  namespace?: string,    // API namespace (default: 'fern')
  version?: string,      // API version (default: '1')
  useFernReply?: bool   // Use Fern Reply format (default: true)
}
```

## Response Format

When `useFernReply` is `true` (which is the default), responses are formatted as follows:
```json
{
  "success": true,
  "code": 200,
  "data": {}
}
```

And an error response:
```json
{
  "success": false,
  "code": 500,
  "message": "Error message"
}
```

When `useFernReply` is `false`, the response is a standard WordPress REST API response.