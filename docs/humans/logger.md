# Logger

> `Fern\Core\Logger\Logger`: one line per message in a log file, filtered by level

## Overview

`Logger` appends one line per message to `debug.log` in a log folder: the folder of `WP_DEBUG_LOG` when that constant names a path, else `<root>/logs`. It has four levels, from `debug` to `error`. In production it writes only `warning` and `error`; in development it writes everything. The `core.logger.level` config key sets another minimum. A message can carry context data, written as JSON on the same line. `Logger::useLogger()` sends the next messages to another file of the same folder. Fern logs its own errors through it too (a failed REST callback, a failed remote render). `WP_DEBUG` has no effect on it.

## Quick start

```php
use Fern\Core\Logger\Logger;

Logger::error('Payment refused', ['order' => 1042, 'reason' => 'card_declined']);
Logger::warning('Stock low', ['sku' => 'PF-200', 'left' => 3]);
Logger::info('Feed imported');            // not written in production by default
Logger::debug('Raw response', $body);     // not written in production by default
```

```text
[2026-12-21 14:03:11 - ERROR]: Payment refused Context: {"order":1042,"reason":"card_declined"}
[2026-12-21 14:03:11 - WARNING]: Stock low Context: {"sku":"PF-200","left":3}
```

---

## Levels

| Level | Method | Severity | Written by default in production |
|---|---|---|---|
| `DEBUG` | `Logger::debug()` | 0 | No |
| `INFO` | `Logger::info()` | 1 | No |
| `WARNING` | `Logger::warning()` | 2 | Yes |
| `ERROR` | `Logger::error()` | 3 | Yes |

A message under the minimum level is not written. The minimum level is:

1. `core.logger.level` when it is `debug`, `info`, `warning` or `error` (in any case);
2. otherwise `DEBUG` in development (`Fern::isDev()`, `WP_ENV` = `development`) and `WARNING` everywhere else.

```php
Fern::defineConfig([
    'root' => __DIR__,
    'core' => [
        'logger' => ['level' => 'info'], // keep Logger::info() in production, still drop Logger::debug()
    ],
]);
```

Fern 2 wrote every level in production. To keep your `Logger::info()` and `Logger::debug()` lines after the update, set `'level' => 'debug'` (or `'info'`). A value Fern does not know (`'notice'`) falls back to the default.

---

## Where the file is

The folder:

| `WP_DEBUG_LOG` | Log folder |
|---|---|
| A path ending in `.log` (any case): `'/var/log/site/wp-errors.log'` | Its folder: `/var/log/site` |
| Another path: `'/var/log/site/'` | That path, without the trailing slash: `/var/log/site` |
| `true`, `false`, or not defined | `<root>/logs`, `<root>` being the `root` of `Fern::defineConfig()` |

The file is `debug.log` in that folder, or the name given to `useLogger()`. Only the folder comes from `WP_DEBUG_LOG`: with `WP_DEBUG_LOG = '/var/log/site/wp-errors.log'`, WordPress writes to `wp-errors.log` and Fern to `/var/log/site/debug.log`. With `WP_DEBUG_LOG = true`, WordPress writes `wp-content/debug.log` and Fern `<root>/logs/debug.log`.

Fern creates the folder, with its parents, when it is missing, with mode `0750` (minus the umask): readable by the PHP user and its group only. A folder that exists keeps its mode. Fern 2 created it `0777`.

---

## Methods

#### `Logger::error(string|Stringable $message, mixed ...$context): void`

One signature for the four levels:

- `Logger::error(string|Stringable $message, mixed ...$context): void`
- `Logger::warning(string|Stringable $message, mixed ...$context): void`
- `Logger::info(string|Stringable $message, mixed ...$context): void`
- `Logger::debug(string|Stringable $message, mixed ...$context): void`

**Parameters:**
| Name | Type | Description |
|---|---|---|
| `$message` | `string\|Stringable` | The message. An empty message writes nothing. |
| `...$context` | `mixed` | Any number of values, written as JSON after `Context:` |

The line is `[<time> - <LEVEL>]: <message> Context: <json>`, the time from `current_time('mysql')` (the site's timezone). How the context is written:

| Call | Written |
|---|---|
| `Logger::error('Failed')` | `… Failed` (no `Context:`) |
| `Logger::error('Failed', ['order' => 1042])` | `… Failed Context: {"order":1042}` (one array: the array itself) |
| `Logger::error('Failed', 1042, 'card')` | `… Failed Context: [1042,"card"]` (several values: a list) |
| `Logger::error('Failed', 'card')` | `… Failed Context: ["card"]` |

The JSON keeps slashes and Unicode as they are, and replaces invalid UTF-8. An object is written with its public properties (or its `jsonSerialize()`). A value that cannot be encoded (a resource, `NAN`, a structure deeper than 512 levels) gives `Context: <unencodable: …>` with the reason.

The line is appended with `error_log()`; a failed write (a folder PHP cannot write) is silent.

**Example:**
```php
use Fern\Core\Logger\Logger;

$response = wp_remote_get('https://api.example.com/stock', ['timeout' => 5]);

if (is_wp_error($response)) {
    Logger::error('Stock API unreachable', ['error' => $response->get_error_message()]);
} elseif (wp_remote_retrieve_response_code($response) !== 200) {
    Logger::warning('Stock API refused the request', [
        'status' => wp_remote_retrieve_response_code($response),
        'body' => substr(wp_remote_retrieve_body($response), 0, 500),
    ]);
}
```

---

#### `Logger::useLogger(?string $logFileName = null): void`

Sends the next messages of this request to `$logFileName`, in the same log folder. `null`, `'default'` or `''` go back to `debug.log`.

```php
Logger::useLogger('payments.log');

try {
    Logger::info('Refund started', ['order' => 1042]);
    // ...
} finally {
    Logger::useLogger(); // back to debug.log
}
```

`Logger` is a singleton: the file stays switched for all the code that logs after the call, Fern's own messages included, until the next `useLogger()`. Switch back in a `finally`.

---

#### `Logger::getLogFolder(): string` and `Logger::getLogFilePath(): string`

`getLogFolder()` returns the log folder (and creates it when missing). `getLogFilePath()` returns the path of the current file, `debug.log` or the `useLogger()` one.

**Throws:** `RuntimeException` (`Directory "…" was not created`) when the folder is missing and PHP cannot create it. The logging methods never throw: they catch it and write nothing.

```php
$path = Logger::getLogFilePath(); // /var/www/html/wp-content/themes/my-theme/src/logs/debug.log
```

---

## Hooks and configuration

`Logger` applies no `fern:*` hook. It reads:

- `core.logger.level` (`debug`, `info`, `warning`, `error`), the minimum level;
- the `WP_DEBUG_LOG` constant, for the folder;
- `root`, for `<root>/logs`;
- `WP_ENV` through `Fern::isDev()`, for the default level.

---

## Pitfalls

- **`<root>/logs` may be public.** When `root` is inside the theme, the web server can serve `logs/debug.log` to anyone who guesses the URL. Deny that folder in the web server, or set `WP_DEBUG_LOG` to a path outside the web root.
- **`info` and `debug` vanish in production** unless `core.logger.level` asks for them.
- **No rotation.** Fern only appends. Rotate the file with logrotate or your host's tool.
- **The context is written in clear.** Do not log passwords, tokens or full card numbers.
- **`useLogger()` is not scoped.** Messages of other code land in your file until you switch back.
- **Two files.** Fern's `debug.log` is not WordPress's: with `WP_DEBUG_LOG = true` look in `<root>/logs/` for Fern's messages and in `wp-content/` for PHP's.

---

## See also

- [Core Classes](./core.md) - `Fern::defineConfig()` and `Fern::isDev()`
- [REST API](./rest-api.md) - REST errors are logged with an `error_id`
- [Utilities](./utilities.md) - Cache, JSON
