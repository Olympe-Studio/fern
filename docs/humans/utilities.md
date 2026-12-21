# Utilities

> Helper classes for caching, JSON and type conversion

## Overview

Fern provides three utility classes in `Fern\Core\Utils`: `Cache` for in-memory and persistent caching with expiration, `JSON` for JSON encoding and decoding, and `Types` to turn untyped values (action args, URL parameters, WordPress return values) into typed ones. The logger has its own page: [Logger](./logger.md).

---

## Cache

A two-level caching system with:
1. **In-memory cache** - Fast, request-scoped storage
2. **Persistent cache** - Survives across requests, one entry per key:
   - with a persistent object cache (Redis, Memcached: `wp_using_ext_object_cache()`), an entry of the `fern-cache` group of the object cache, never written to the database;
   - without one, a transient of its own, `fern_cache_` followed by the MD5 of the key, with an expiration, so WordPress does not autoload it.

A read costs only the entry it reads, a write writes only its entry, immediately. Nothing is loaded at boot.

### Quick Start

```php
use Fern\Core\Utils\Cache;

// Simple in-memory cache
Cache::set('user_prefs', $preferences);
$prefs = Cache::get('user_prefs');

// Persistent cache with expiration
Cache::set('api_data', $data, persist: true, expiration: 3600);

// Memoize expensive computations
$getStats = Cache::useMemo(
    fn() => $this->calculateExpensiveStats(),
    [$userId, $dateRange],
    expiration: 1800
);
$stats = $getStats();
```

### Constants

| Constant | Value | Description |
|----------|-------|-------------|
| `DEFAULT_EXPIRATION` | `14400` | Default TTL: 4 hours (in seconds) |
| `GROUP` | `'fern-cache'` | Object cache group of the persistent entries |
| `TRANSIENT_PREFIX` | `'fern_cache_'` | Prefix of the transient name of a persistent entry, followed by the MD5 of its key |
| `PERSISTENT_CACHE_OPTION` | `'fern:core:persistent_cache'` | The option where Fern 2.x kept every persistent entry, loaded on every request. Fern deletes it at boot |

### Methods

#### `Cache::get(string $key): mixed`

Retrieves a value from cache.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$key` | `string` | Yes | Cache key |

**Returns:** `mixed` - Cached value or `null` if not found/expired

A key missing from memory is read from the persistent storage (one object cache read, or the transient's row without a persistent object cache), then kept in memory for the rest of the request.

**Example:**
```php
$userData = Cache::get('user_123');
if ($userData === null) {
    $userData = $this->fetchUserData(123);
    Cache::set('user_123', $userData);
}
```

#### `Cache::set(string $key, mixed $value, bool $persist = false, int $expiration = 14400): void`

Stores a value in cache.

**Parameters:**
| Name | Type | Required | Default | Description |
|------|------|----------|---------|-------------|
| `$key` | `string` | Yes | - | Cache key |
| `$value` | `mixed` | Yes | - | Value to cache |
| `$persist` | `bool` | No | `false` | Save to persistent cache |
| `$expiration` | `int` | No | `14400` | TTL in seconds. Under 1, the value stays in memory only (a transient without expiration would be autoloaded) |

**Example:**
```php
// In-memory only (request-scoped)
Cache::set('temp_data', $data);

// Persistent cache (4 hours default)
Cache::set('api_result', $result, persist: true);

// Persistent with custom expiration (1 hour)
Cache::set('short_lived', $data, persist: true, expiration: 3600);

// Persistent with long expiration (24 hours)
Cache::set('long_lived', $data, persist: true, expiration: 86400);
```

#### `Cache::useMemo(callable $callback, array $dependencies = [], int $expiration = 14400, bool $persist = false): mixed`

Memoizes a callback based on dependencies (similar to React's `useMemo`). The declared return type is `mixed`; the value is a `\Closure`: call it to get the result.

**Parameters:**
| Name | Type | Required | Default | Description |
|------|------|----------|---------|-------------|
| `$callback` | `callable` | Yes | - | Function to memoize |
| `$dependencies` | `array<mixed>` | No | `[]` | Values that trigger recalculation when changed |
| `$expiration` | `int` | No | `14400` | TTL in seconds |
| `$persist` | `bool` | No | `false` | Save to persistent cache |

**Returns:** a `\Closure`. Its first call runs `$callback` with the arguments it receives and stores the result; later calls with the same key return the stored result without running `$callback` (whatever arguments they pass: put the values that change the result in `$dependencies`)

**Throws:** `InvalidArgumentException` if dependencies are not serializable. Calling the closure throws `RuntimeException` (with the original exception as previous) when `$callback` throws

**Example:**
```php
// Memoize based on user ID
$getProfile = Cache::useMemo(
    fn(int $userId) => $this->fetchUserProfile($userId),
    [$userId] // Recalculate when userId changes
);
$profile = $getProfile($userId);

// Memoize with multiple dependencies
$getReport = Cache::useMemo(
    fn() => $this->generateReport($startDate, $endDate, $category),
    [$startDate, $endDate, $category],
    expiration: 1800, // 30 minutes
    persist: true
);
$report = $getReport();

// Memoize database query, kept for one hour
$getProducts = Cache::useMemo(
    function() use ($category) {
        return get_posts([
            'post_type' => 'product',
            'posts_per_page' => 100,
            'product_cat' => $category,
        ]);
    },
    ['products', $category], // Same values on every request
    expiration: 3600,
    persist: true
);
$products = $getProducts();
```

The key of a memoized closure is the file and lines where it is written, the class it runs for (a closure in a trait or a parent method gets one entry per class) and its dependencies; Fern does not read the file. Two closures written on the same line share their key: give them different dependencies. A persisted memo also keys on the modification time of the closure's file: editing that file computes the value again.

A persisted memo is only found again when its dependencies are the same on the next request. Do not use `wp_cache_get_last_changed('posts')` as a dependency: without a persistent object cache, it changes on every request, so every request computes the value again and stores one more entry. To refresh a value when the content changes, use a key of your own and `Cache::delete()` (see [Invalidating on update](#invalidating-on-update)).

A callback that returns `null` is memoized like any other value: it runs once for the life of its entry.

#### `Cache::delete(string $key): void`

Deletes one entry from memory and from the persistent storage.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$key` | `string` | Yes | Cache key |

**Example:**
```php
Cache::delete('api_result');

// A #[CacheReply] entry, by its key
Cache::delete('fern:action:cache:my_custom_key:user:7');
```

#### `Cache::flush(): void`

Clears the in-memory cache and every persistent entry Fern stored:
- with a persistent object cache, the `fern-cache` group (`wp_cache_flush_group()`). On a backend that cannot flush one group, Fern starts a new generation of entries instead: the key of each entry starts with a generation stored in the object cache (read once per request), `flush()` replaces it, and the entries of the old generation are never read again and expire. The rest of the object cache is left alone;
- without one, every `fern_cache_*` transient, in one SQL query.

Entries of `#[CacheReply]` go too. To drop one entry, prefer `Cache::delete()`.

**Example:**
```php
// Clear all cached data
Cache::flush();
```

### Cache Behavior

```
Request 1:
├─ Cache::set('key', $value)           → In-memory only
└─ Cache::set('key', $value, true)     → In-memory + its own persistent entry, written now

Request 2:
├─ Cache::get('key')                   → Checks in-memory, then reads this one entry
├─ Expired entries                     → Gone (the object cache or WordPress expires them)
└─ Cache::delete('key')                → Removed from memory and from the persistent storage
```

### Common Patterns

#### Caching API Responses

```php
$apiData = Cache::get('external_api_data');

if ($apiData === null) {
    $apiData = $this->fetchFromExternalAPI();
    Cache::set('external_api_data', $apiData, persist: true, expiration: 3600);
}

return $apiData;
```

#### Caching Computed Values

```php
// Cache key includes all parameters
$cacheKey = "product_stats_{$productId}_{$dateRange}";
$stats = Cache::get($cacheKey);

if ($stats === null) {
    $stats = $this->calculateProductStats($productId, $dateRange);
    Cache::set($cacheKey, $stats, persist: true, expiration: 1800);
}

return $stats;
```

#### Invalidating on update

```php
$products = Cache::get('products:all');

if ($products === null) {
    $products = get_posts(['post_type' => 'product', 'posts_per_page' => 100]);
    Cache::set('products:all', $products, persist: true, expiration: 3600);
}

// Elsewhere, at boot
add_action('save_post_product', fn() => Cache::delete('products:all'));
```

#### Request-Scoped Cache

```php
// Avoid re-fetching within same request
$currentUser = Cache::get('current_user');

if ($currentUser === null) {
    $currentUser = wp_get_current_user();
    Cache::set('current_user', $currentUser); // In-memory only
}

return $currentUser;
```

---

## JSON

Type-safe JSON utilities with error handling.

### Quick Start

```php
use Fern\Core\Utils\JSON;

// Encode
$json = JSON::encode(['name' => 'Product', 'price' => 99.99]);
// '{"name":"Product","price":99.99}'

// Decode
$data = JSON::decode('{"name":"Product"}', associative: true);
// ['name' => 'Product']

// Validate
if (JSON::validate($input)) {
    $data = JSON::decode($input);
}

// Pretty print
$formatted = JSON::pretty(['key' => 'value']);
// {
//     "key": "value"
// }
```

### Methods

#### `JSON::encode(mixed $data, ?int $flags = null): string|false`

Encodes data to JSON string.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$data` | `mixed` | Yes | Data to encode |
| `$flags` | `int\|null` | No | JSON flags (defaults to unicode-safe settings) |

**Returns:** `string|false` - JSON string. With the default flags, a value that cannot be encoded throws `JsonException`; with flags of your own that leave out `JSON_THROW_ON_ERROR`, it returns `false`

**Default Flags:** `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`. Flags you pass replace them, they are not added to them

**Example:**
```php
// Basic encoding
$json = JSON::encode(['hello' => 'world']);
// '{"hello":"world"}'

// With special characters (preserved)
$json = JSON::encode(['text' => 'Héllo Wörld']);
// '{"text":"Héllo Wörld"}'

// Arrays
$json = JSON::encode([1, 2, 3]);
// '[1,2,3]'

// Custom flags (they replace the default ones)
$json = JSON::encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
```

#### `JSON::decode(string $json, bool $associative = false, int $depth = 512, int $flags = 0): mixed`

Decodes JSON string to PHP data.

**Parameters:**
| Name | Type | Required | Default | Description |
|------|------|----------|---------|-------------|
| `$json` | `string` | Yes | - | JSON string |
| `$associative` | `bool` | No | `false` | Return arrays instead of objects |
| `$depth` | `int` | No | `512` | Max nesting depth |
| `$flags` | `int` | No | `0` | JSON flags |

**Returns:** `mixed` - Decoded value, or `null` for an empty string or invalid JSON. With `JSON_THROW_ON_ERROR` in `$flags`, invalid JSON throws `JsonException` and an empty string `InvalidArgumentException`

**Example:**
```php
// Decode to object
$obj = JSON::decode('{"name":"John"}');
echo $obj->name; // "John"

// Decode to array
$arr = JSON::decode('{"name":"John"}', associative: true);
echo $arr['name']; // "John"

// Handle errors
$data = JSON::decode($input);
if ($data === null && $input !== 'null') {
    // Invalid JSON
}
```

#### `JSON::decodeToArray(string $json, int $depth = 512, int $flags = 0): array`

Decodes JSON to array, throws on non-array result.

**Parameters:**
| Name | Type | Required | Default | Description |
|------|------|----------|---------|-------------|
| `$json` | `string` | Yes | - | JSON string |
| `$depth` | `int` | No | `512` | Max nesting depth |
| `$flags` | `int` | No | `0` | JSON flags |

**Returns:** `array<mixed>` - Decoded array

**Throws:** `JsonException` if empty, invalid, or not an array

**Example:**
```php
try {
    $items = JSON::decodeToArray('[1, 2, 3]');
    // [1, 2, 3]
} catch (JsonException $e) {
    // Handle error
}

// Guaranteed to be array
$config = JSON::decodeToArray(file_get_contents('config.json'));
```

#### `JSON::validate(string $json, int $depth = 512, int $flags = 0): bool`

Validates JSON string without decoding.

**Parameters:**
| Name | Type | Required | Default | Description |
|------|------|----------|---------|-------------|
| `$json` | `string` | Yes | - | JSON string to validate |
| `$depth` | `int` | No | `512` | Max nesting depth |
| `$flags` | `int` | No | `0` | Only `JSON_INVALID_UTF8_IGNORE` is valid |

**Returns:** `bool` - `true` if valid JSON

**Example:**
```php
// Validate before decoding
if (!JSON::validate($userInput)) {
    return new Reply(400, ['error' => 'Invalid JSON']);
}

$data = JSON::decode($userInput);

// Quick validation
$isValid = JSON::validate('{"key": "value"}'); // true
$isValid = JSON::validate('{invalid}');         // false
$isValid = JSON::validate('');                  // false
```

**Note:** Uses native `json_validate()` in PHP 8.3+, falls back to `json_decode()` otherwise.

#### `JSON::pretty(mixed $data): string|false`

Encodes data with pretty printing.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$data` | `mixed` | Yes | Data to encode |

**Returns:** `string|false` - Formatted JSON string (default flags plus `JSON_PRETTY_PRINT`: a value that cannot be encoded throws `JsonException`)

**Example:**
```php
$formatted = JSON::pretty([
    'name' => 'Product',
    'price' => 99.99,
    'tags' => ['sale', 'featured'],
]);

// {
//     "name": "Product",
//     "price": 99.99,
//     "tags": [
//         "sale",
//         "featured"
//     ]
// }
```

### Common Patterns

#### Safe API Response Handling

```php
$response = wp_remote_get('https://api.example.com/data');
$body = wp_remote_retrieve_body($response);

if (!JSON::validate($body)) {
    throw new \RuntimeException('Invalid API response');
}

$data = JSON::decode($body, associative: true);
```

#### Writing JSON Files

```php
$config = [
    'version' => '1.0',
    'settings' => $settings,
];

$json = JSON::pretty($config);
file_put_contents($path, $json);
```

#### Reading JSON Files

```php
$content = file_get_contents($path);

if ($content === false) {
    throw new \RuntimeException('Cannot read file');
}

try {
    $config = JSON::decodeToArray($content);
} catch (JsonException $e) {
    throw new \RuntimeException('Invalid config file: ' . $e->getMessage());
}
```

---

## Types

`Fern\Core\Utils\Types` converts a value of any type to the type you need, without warnings and without throwing (except `getSafeSlug()`). Action args are decoded JSON and URL parameters are strings or arrays: read them through `Types` before you sanitize or use them. `Types` checks types; it does not escape or sanitize: still use `sanitize_text_field()`, `sanitize_email()`, `esc_html()` and the like.

```php
use Fern\Core\Utils\Types;

$name = sanitize_text_field(Types::getSafeString($action->get('name')));
$quantity = max(1, Types::getSafeInt($action->get('quantity', 1)));
$page = max(1, Types::getSafeInt($request->getUrlParam('pg') ?? 1));
$newsletter = Types::getSafeBool($action->get('newsletter'));
```

| Method | Returns |
|--------|---------|
| `getSafeString(mixed $value): string` | The string; a scalar cast to string; an object with `__toString()` as string; `''` for `null`, an array or another object |
| `getSafeInt(mixed $value): int` | The int; a float, string, bool cast to int (a float out of range or not finite gives `0`); `0` otherwise |
| `getSafeFloat(mixed $value): float` | The float; an int, string, bool cast to float; `0.0` otherwise |
| `getSafeBool(mixed $value): bool` | For a string, `true` only for `'true'`, `'1'`, `'yes'`, `'on'` (any case); else the value cast to bool |
| `getSafeArray(mixed $value): array` | The array; `[]` for `null`; any other value wrapped in a one-element array |
| `getSafeEmail(mixed $value): string` | The string when it is a valid email (`FILTER_VALIDATE_EMAIL`), else `''` |
| `getSafeUrl(mixed $value): string` | The string when it is a valid URL (`FILTER_VALIDATE_URL`), else `''` |
| `getSafeSlug(mixed $value): string` | A lowercase slug: accents removed, characters other than letters, digits, spaces and `-` dropped, spaces and dashes collapsed to one `-`. Throws `RuntimeException` if a regular expression fails |
| `getSafeWpValue(mixed $value): mixed` | `null` for a `WP_Error`, `false`, `''`, `[]`, `null` and the strings `'null'`, `'false'`, `'undefined'` (any case); else the value. For WordPress functions that return `false` or a `WP_Error` on failure |

---

## Logger

`Fern\Core\Logger\Logger` (`Logger::error()`, `warning()`, `info()`, `debug()`, `useLogger()`) has its own page: [Logger](./logger.md).

---

## Best Practices

### Cache Keys

```php
// Good: Descriptive and unique
Cache::set("user_profile_{$userId}", $profile);
Cache::set("product_list_{$category}_{$page}", $products);
Cache::set("api_response_" . md5($apiEndpoint), $response);

// Avoid: Generic keys
Cache::set('data', $data);
Cache::set('result', $result);
```

### Expiration Times

```php
// Short-lived (frequent updates)
Cache::set('live_data', $data, true, 60);        // 1 minute

// Medium (API responses)
Cache::set('api_data', $data, true, 3600);       // 1 hour

// Long-lived (static data)
Cache::set('static_data', $data, true, 86400);   // 24 hours

// Default (4 hours)
Cache::set('standard_data', $data, true);
```

### Error Handling

```php
// Always validate external JSON
$input = $_POST['json_data'] ?? '';

if (!JSON::validate($input)) {
    return new Reply(400, ['error' => 'Invalid JSON data']);
}

try {
    $data = JSON::decodeToArray($input);
} catch (JsonException $e) {
    error_log('JSON decode error: ' . $e->getMessage());
    return new Reply(400, ['error' => 'Malformed data']);
}
```

---

## See Also

- [Core Classes](./core.md) - Singleton pattern used by Cache
- [Logger](./logger.md) - Log files and levels
- [HTTP Layer](./http.md) - Reply uses JSON encoding
- [WordPress Integration](./wordpress.md) - Cache uses WordPress transients or the object cache
