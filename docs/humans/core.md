# Core Classes

> Foundation classes that power the Fern framework

## Overview

The core module provides the fundamental building blocks of Fern: configuration management, application context, the singleton pattern, and the main framework entry point. These classes work together to initialize and configure your WordPress application.

## Quick Start

```php
<?php
use Fern\Core\Fern;
use Fern\Core\Services\Views\Engines\Remote;

// Bootstrap Fern in your fern-config.php
Fern::defineConfig([
    'root' => __DIR__,
    'rendering_engine' => new Remote(['protocol' => 'http', 'host' => 'bun', 'port' => 3000]),
    'core' => [
        'routes' => [
            'enable' => ['category_archive'],
        ],
    ],
    'theme' => [
        'support' => ['post-thumbnails' => true],
        'menus' => ['primary' => 'Primary Menu'],
    ],
]);
```

---

## Fern

Main framework class providing static utility methods and application bootstrapping.

### Methods

#### `Fern::defineConfig(array $config): void`

Defines Fern configuration and boots the application. This is your primary entry point.

**Signature:** `public static function defineConfig(array $config): void`

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$config` | `array<string, mixed>` | Yes | Configuration array with root, rendering_engine, core, theme, and other settings |

**Throws:** `FernConfigurationExceptions` if `root` is missing, if the `fern:core:config` filter returns something else than an array, or if the `App\App` class (with a static `boot()`) is not found

**Example:**
```php
use Fern\Core\Fern;
use Fern\Core\Services\Views\Engines\Remote;

Fern::defineConfig([
    'root' => __DIR__,
    'rendering_engine' => new Remote(['protocol' => 'http', 'host' => 'bun', 'port' => 3000]),
    'core' => [
        'routes' => [
            // The other route types (search, author_archive, tag_archive, date_archive) answer 404.
            'enable' => ['category_archive', 'feed'],
        ],
    ],
    'theme' => [
        'support' => [
            'post-thumbnails' => true,
            'title-tag' => true,
            'html5' => ['search-form', 'comment-form', 'gallery'],
        ],
        'menus' => [
            'primary' => 'Primary Menu',
            'footer' => 'Footer Menu',
        ],
    ],
    'mailer' => [
        'from_name' => 'My Site',
        'from_address' => 'noreply@example.com',
        'host' => 'smtp.example.com',
        'port' => 587,
        'username' => 'user',
        'password' => 'pass',
        'encryption' => 'tls',
    ],
]);
```

**Notes:**
- This method triggers `fern:core:before_boot` and `fern:core:after_boot` events
- After configuration, it calls `\App\App::boot()` automatically
- The `root` key is required: the folder that holds `App/` (controllers in `App/Controllers/`, procedural files `App/_*.php`); all other keys are optional. The [configuration reference](./reference.md#configuration) lists every key Fern reads
- `rendering_engine` is the engine of `Views::render()`: `Remote` or `Vanilla` (see [Views](./views.md#built-in-engines)), or your own `RenderingEngine`
- `mailer.encryption`: without it, PHPMailer switches to TLS (STARTTLS) when the SMTP server offers it; `tls` or `ssl` force encryption; `none` sends in clear and makes `username` and `password` optional, for a local SMTP like Mailpit or MailHog (`'mailer' => ['from_name' => 'My Site', 'from_address' => 'noreply@example.com', 'host' => 'mailpit', 'port' => 1025, 'encryption' => 'none']`). A server that offers STARTTLS with a self-signed certificate needs `none` or a valid certificate
- `core.routes.enable` lists the WordPress routes the site answers; see [Routes](#routes)
- `core.cache_dir` sets the folder of the files Fern generates (routes cache, `includes.php`, `blocks-manifest.php`); by default `wp-content/cache/fern/<hash of the root>/`, created when missing. See [CLI](./cli.md#ferncachewarm) for `wp fern:cache:warm`
- `core.images.settings.jpeg_quality` (an integer from 0 to 100) sets the quality of the JPEG files WordPress generates (thumbnails and other sizes): `'core' => ['images' => ['settings' => ['jpeg_quality' => 90]]]`. Without it, WordPress decides: 82 by default, or what a `wp_editor_set_quality` or `jpeg_quality` filter returns. Fern 2.x forced 100: set `100` to keep that quality. See [Images](./images.md) for the other image settings

---

#### `Fern::getVersion(): string`

Gets the current Fern framework version.

**Signature:** `public static function getVersion(): string`

**Returns:** `string` - The version of the installed `fern/core` (`Fern::VERSION`)

**Example:**
```php
if (version_compare(Fern::getVersion(), '3.0.0', '<')) {
    // Fern 2: core.routes.disable instead of core.routes.enable
}
```

---

#### `Fern::isDev(): bool`

Checks if the current environment is development.

**Signature:** `public static function isDev(): bool`

**Returns:** `bool` - `true` if `WP_ENV === 'development'`, `false` otherwise

**Example:**
```php
if (Fern::isDev()) {
    error_log('Running in development mode');
    // Enable debug features
}
```

**Notes:**
- Result is cached after first call for performance
- Checks the `WP_ENV` constant defined in your environment

---

#### `Fern::isNotDev(): bool`

Checks if the current environment is NOT development.

**Signature:** `public static function isNotDev(): bool`

**Returns:** `bool` - `true` if not in development, `false` otherwise

**Example:**
```php
if (Fern::isNotDev()) {
    // Production-only: load the analytics script
    wp_enqueue_script('analytics', get_theme_file_uri('assets/analytics.js'), [], null, true);
}
```

---

#### `Fern::getRoot(): string`

Gets the project root path as defined in configuration.

**Signature:** `public static function getRoot(): string`

**Returns:** `string` - The absolute path to the project root

**Example:**
```php
$root = Fern::getRoot(); // "/var/www/html"
$configPath = $root . '/config/app.php';
```

---

#### `Fern::passed(): bool`

Checks if the router has passed control back to WordPress.

**Signature:** `public static function passed(): bool`

**Returns:** `bool` - `true` if the router, on `template_include`, left this request to WordPress and its template (a request whose main query found nothing, a sitemap, XML-RPC…). `false` before the router ran, and for requests that never reach `template_include` (REST, admin-ajax)

**Example:**
```php
if (Fern::passed()) {
    // Router didn't find a matching controller
    // WordPress will handle this request normally
}
```

---

#### `Fern::context(): array`

Retrieves the global application context.

**Signature:** `public static function context(): array<string, mixed>`

**Returns:** `array<string, mixed>` - The application context data

**Example:**
```php
$context = Fern::context();
echo esc_html($context['site_name'] ?? '');
```

Same as `Context::get()`: the first call of the request builds the context (see [Context::boot()](#contextboot-void)).

---

## Config

Configuration management with dot notation support and caching.

### Methods

#### `Config::get(string $key, mixed $default = null): mixed`

Gets a configuration value using dot notation.

**Signature:** `public static function get(string $key, mixed $default = null): mixed`

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$key` | `string` | Yes | Dot notation key (e.g., 'core.routes.enable') |
| `$default` | `mixed` | No | Default value if key doesn't exist |

**Returns:** `mixed` - The configuration value or default

**Example:**
```php
use Fern\Core\Config;

// Get top-level value
$engine = Config::get('rendering_engine');

// Get nested value with dot notation
$enabledRoutes = Config::get('core.routes.enable', []);

// Get with default
$timeout = Config::get('api.timeout', 30);

// Access theme menus
$menus = Config::get('theme.menus', []);
```

**Notes:**
- Results are cached for subsequent lookups
- Returns `$default` if any part of the path doesn't exist
- The config also holds your own keys (`'app' => [...]`): `Config::get('app.api.key')` reads them the same way

---

#### `Config::has(string $key): bool`

Checks if a configuration key exists.

**Signature:** `public static function has(string $key): bool`

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$key` | `string` | Yes | Dot notation key to check |

**Returns:** `bool` - `true` if key exists, `false` otherwise

**Example:**
```php
use Fern\Core\Services\Mail\Mail;

if (Config::has('mailer')) {
    // SMTP is configured
    Mail::send('ada@example.com', 'Welcome', 'emails/Welcome', ['name' => 'Ada']);
}

if (Config::has('app.features.dark_mode')) {
    // Feature is configured
}
```

---

#### `Config::all(): array`

Gets all configuration values.

**Signature:** `public static function all(): array<string, mixed>`

**Returns:** `array<string, mixed>` - Complete configuration array

**Example:**
```php
$allConfig = Config::all();
print_r($allConfig);
```

---

#### `Config::toArray(): array`

Alias for `Config::all()`.

**Signature:** `public static function toArray(): array<string, mixed>`

**Returns:** `array<string, mixed>` - Complete configuration array

---

#### `Config::toJson(): string`

Exports configuration as JSON string.

**Signature:** `public static function toJson(): string`

**Returns:** `string` - JSON-encoded configuration

**Example:**
```php
$json = Config::toJson();
file_put_contents('/tmp/config-debug.json', $json);
```

---

### Configuration Filters

You can modify configuration before it's applied using the `fern:core:config` filter. It runs inside `Fern::defineConfig()`: hook it before that call (in `functions.php`, or a plugin), not in `App::boot()`. The `fern:core:config:after_boot` event then receives the `Config` instance.

```php
use Fern\Core\Wordpress\Filters;

Filters::on('fern:core:config', function(array $config): array {
    // Add environment-specific settings
    if (defined('WP_ENV') && WP_ENV === 'staging') {
        $config['app']['debug'] = true;
    }

    return $config;
});
```

---

### Routes

`core.routes.enable` lists the WordPress routes the site answers. A route type it does not list answers 404 (your `_404` controller), before WordPress queries its posts: no SQL on the posts.

| Type | Requests | Default |
|------|----------|---------|
| `search` | Search results (`?s=`, `/search/…/`) | Off (404) |
| `author_archive` | Author archives (`/author/…/`) | Off (404) |
| `tag_archive` | Tag archives (`/tag/…/`) | Off (404) |
| `category_archive` | Category archives (`/category/…/`) | Off (404) |
| `date_archive` | Year, month and day archives (`/2024/`, `/2024/05/`) | Off (404) |
| `feed` | Every feed: RSS, Atom, comments, per archive (`/feed/`, `/category/…/feed/`) | Off (404) |

```php
'core' => [
    'routes' => [
        'enable' => ['category_archive', 'feed'],
    ],
],
```

- A feed that is off answers the 404 page instead of a feed, and WordPress prints no feed link (`feed_links`, `feed_links_extra`) in `wp_head`. Remove the links your own templates print to it.
- Admin lists (searching the posts in the admin) and actions are not routes: they are never turned off.
- Attachment pages always answer 404, whatever the config.
- Fern 2's `core.routes.disable` is no longer read. While it is in the config, each page logs a warning in development with the `enable` list that replaces it. An entry of `enable` that is not one of the types above turns nothing on, and logs a warning in development too.

---

## Context

Global application context management for sharing data across views.

### Methods

#### `Context::set(array $ctx): void`

Overrides the entire application context.

**Signature:** `public static function set(array $ctx): void`

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$ctx` | `array<string, mixed>` | Yes | Context data to set |

**Example:**
```php
use Fern\Core\Context;

// Usually set in App::boot() or via filter
Context::set([
    'site_name' => get_bloginfo('name'),
    'site_url' => home_url(),
    'current_user' => wp_get_current_user(),
    'is_logged_in' => is_user_logged_in(),
    'locale' => get_locale(),
]);
```

**Notes:**
- Replaces the whole context (keep its values JSON-serializable: the Remote engine sends them with each render)
- Called in `App::boot()`, before the context is first read, it sets the base: the `fern:core:ctx` filter receives it and its result is merged over it
- Called after the first read, it replaces the built context for the rest of the request (the filter does not run again)

---

#### `Context::get(): array`

Retrieves the application context. The first call of the request builds it (see `Context::boot()`); later calls return the same context.

**Signature:** `public static function get(): array<string, mixed>`

**Returns:** `array<string, mixed>` - The current context data

**Example:**
```php
$context = Context::get();

// Use in view data
return new Reply(200, Views::render('Page', [
    'title' => 'My Page',
    // Context is automatically merged
]));
```

---

#### `Context::boot(): void`

Builds the context, once per request, in this order:

1. what `Context::set()` put (usually in `App::boot()`);
2. the `fern:core:ctx` filter, which receives that context; its result is merged over it, key by key.

**Signature:** `public static function boot(): void`

You do not need to call it: the first `Context::get()`, `Fern::context()` or `Views::render()` of the request does. An action that renders no view never reads the context, so the `fern:core:ctx` callbacks do not run for it. A second call does nothing.

The filter runs at that first read, wherever it happens: in a page, the first `Views::render()` of the controller; in an admin page or a block rendered through the REST API, the first view they render. Read the context from controllers and views, not in `App::boot()` or on `init`: the main query has not run yet, so `is_singular()`, `get_post_type()` and the like are not ready.

**Example:**
```php
use Fern\Core\Context;
use Fern\Core\Wordpress\Filters;

// In App::boot()
Context::set(['site_name' => get_bloginfo('name')]);

Filters::on('fern:core:ctx', function(array $ctx): array {
    // $ctx['site_name'] is already there
    $ctx['navigation'] = wp_get_nav_menu_items('primary');
    return $ctx;
});

// In a view: ctx = ['site_name' => ..., 'navigation' => ...]
```

---

## Singleton

Abstract base class implementing the singleton pattern for services.

### Usage

Extend `Singleton` to create services with a single instance throughout the request lifecycle:

```php
use Fern\Core\Factory\Singleton;

class MyService extends Singleton {
    private array $data = [];

    protected function __construct() {
        // Initialize your service
        $this->data = $this->loadData();
    }

    public function getData(): array {
        return $this->data;
    }

    private function loadData(): array {
        return ['key' => 'value'];
    }
}

// Usage
$service = MyService::getInstance();
$data = $service->getData();
```

### Methods

#### `getInstance(array ...$args): static`

Gets or creates the singleton instance.

**Signature:** `public static function getInstance(array ...$args): static`

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$args` | `array` | No | Constructor arguments, each one an array (only used on first call) |

**Returns:** `static` - The singleton instance

**Example:**
```php
use Fern\Core\Utils\Cache;

// First call creates the instance
$cache = Cache::getInstance();

// Subsequent calls return the same instance
$sameCache = Cache::getInstance();

assert($cache === $sameCache); // true
```

### Key Points

1. **Constructor is protected** - Cannot instantiate with `new`
2. **No cloning** - `__clone()` is private
3. **No unserialization** - `__wakeup()` is final and empty
4. **One instance per class** - Stored in static `$_instances` array
5. **Lazy initialization** - Instance created on first `getInstance()` call
6. **`Singleton::flushInstances()`** forgets every instance (all classes): for tests. `Fern\Core\Testing\FernTest::reset()` does it while keeping the config

---

## Common Patterns

### Bootstrap Sequence

```
1. theme functions.php requires fern-config.php, which calls Fern::defineConfig()
2. fern:core:before_boot event
3. Configuration filtered (fern:core:config) and stored
4. fern:core:config:after_boot event
5. Services boot: I18N, Views, the App/_*.php files (Autoloader), Cache;
   then under WP-CLI the fern:* commands, otherwise Mailer, WordPress (excerpt, upload mimes, admin cleanup),
   Images, Gutenberg and the Router (hooked on template_include)
6. Theme support and menus hooked on after_setup_theme
7. fern:core:after_boot event
8. App::boot() called
```

The `App/_*.php` files are included at step 5, before `App::boot()`: they can hook filters, but `Config` is the only Fern state they can read.

### Typical App::boot() Implementation

```php
<?php
namespace App;

use Fern\Core\Context;
use Fern\Core\Wordpress\Events;

class App {
    public static function boot(): void {
        // Set application context
        self::setupContext();

        // Register services
        self::registerServices();

        // Register hooks
        self::registerHooks();
    }

    private static function setupContext(): void {
        Context::set([
            'site_name' => get_bloginfo('name'),
            'current_user' => wp_get_current_user(),
            'is_logged_in' => is_user_logged_in(),
        ]);
    }

    private static function registerServices(): void {
        // Initialize custom services
    }

    private static function registerHooks(): void {
        Events::on('init', [self::class, 'registerPostTypes']);
    }

    public static function registerPostTypes(): void {
        register_post_type('product', [/* ... */]);
    }
}
```

---

## Troubleshooting

### "App class not found" Error

**Problem:** `FernConfigurationExceptions: App class not found`

**Solution:** Ensure you have an `App.php` file in the App namespace with a static `boot()` method, and that Composer autoloads it (`"autoload": {"psr-4": {"App\\": "App/"}}`, then `composer dump-autoload`):

```php
<?php
// App/App.php
namespace App;

class App {
    public static function boot(): void {
        // Your bootstrap code
    }
}
```

### Configuration Not Loading

**Problem:** `Config::get()` returns null for expected values

**Causes:**
1. Called before `Fern::defineConfig()`
2. Typo in key path
3. Filter modifying config incorrectly

**Debug:**
```php
// Check all config
error_log(print_r(Config::all(), true));

// Check if key exists
if (!Config::has('mykey')) {
    error_log('Key not found in config');
}
```

---

## See Also

- [HTTP Layer](./http.md) - Request, Reply, Action, File classes
- [Controllers](./controllers.md) - Controller implementation guide
- [WordPress Integration](./wordpress.md) - Events and Filters
- [Configuration and hooks reference](./reference.md) - Every config key and `fern:*` hook
