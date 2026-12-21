# WordPress Integration

> Actions, filters, and WordPress hooks in Fern

## Overview

Fern provides clean wrappers around WordPress's hook system through the `Events` (actions) and `Filters` classes. These provide a modern, type-safe interface while maintaining full compatibility with WordPress core.

## Quick Start

```php
use Fern\Core\Wordpress\Events;
use Fern\Core\Wordpress\Filters;

// Register an action
Events::on('init', function(): void {
    register_post_type('product', [
        'public' => true,
        'label' => 'Products',
    ]);
});

// Register a filter
Filters::on('the_content', function(string $content): string {
    return $content . '<p>Thank you for reading!</p>';
});

// Trigger a custom event
Events::trigger('my_plugin:product_created', $productId);

// Apply a custom filter
$price = Filters::apply('my_plugin:format_price', $rawPrice, $currency);
```

---

## Events (Actions)

The `Events` class wraps WordPress actions with a cleaner API.

### `Events::on(string|array $eventName, callable $callback, int $priority = 10, int $acceptedArgs = -1): void`

Register an event handler.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$eventName` | `string\|array<string>` | Yes | Event name(s) to listen to |
| `$callback` | `callable` | Yes | Handler function |
| `$priority` | `int` | No | Execution priority (default: 10) |
| `$acceptedArgs` | `int` | No | Number of arguments. `-1` (the default) counts the parameters of `$callback` |

**Alias:** `Events::addHandlers()`

**Example:**
```php
// Single event
Events::on('init', function(): void {
    // Runs on WordPress init
});

// Multiple events with same handler
Events::on(['wp_enqueue_scripts', 'admin_enqueue_scripts'], function(): void {
    wp_enqueue_style('my-style', get_template_directory_uri() . '/style.css');
});

// With priority (higher = later)
Events::on('wp_head', function(): void {
    echo '<meta name="author" content="My Site">';
}, 20);

// With explicit argument count
Events::on('save_post', function(int $postId, \WP_Post $post): void {
    if ($post->post_type === 'product') {
        // Update product cache
    }
}, 10, 2);

// Using class methods
Events::on('init', [\App\PostTypes::class, 'register']);
Events::on('init', [$this, 'initialize']);
```

### `Events::trigger(string $name, mixed ...$args): void`

Trigger an event with arguments.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$name` | `string` | Yes | Event name to trigger |
| `$args` | `mixed` | No | Arguments to pass to handlers |

**Example:**
```php
// Simple trigger
Events::trigger('my_plugin:initialized');

// With arguments
Events::trigger('my_plugin:order_placed', $orderId, $customerId);

// Custom events for extensibility
Events::trigger('my_plugin:before_render', $template, $data);
$result = $this->render($template, $data);
Events::trigger('my_plugin:after_render', $template, $result);
```

### `Events::renderToString(string $name, array $args = []): string`

Trigger an event and capture output as a string.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$name` | `string` | Yes | Event name to trigger |
| `$args` | `array<mixed>` | No | Arguments to pass |

**Returns:** `string` - Captured output

**Example:**
```php
// Capture wp_head output
$headContent = Events::renderToString('wp_head');

// Capture custom hook output
$widgetHtml = Events::renderToString('my_plugin:render_widget', [$widgetId]);
```

### `Events::removeHandlers(string|array $eventName): void`

Remove all handlers from event(s).

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$eventName` | `string\|array<string>` | Yes | Event name(s) |

**Example:**
```php
// Remove all handlers from single event
Events::removeHandlers('wp_head');

// Remove from multiple events
Events::removeHandlers(['wp_head', 'wp_footer']);
```

---

## Filters

The `Filters` class wraps WordPress filters.

### `Filters::on(string|array $filters, callable $callback, int $priority = 10, int $acceptedArgs = -1): void`

Register a filter handler.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$filters` | `string\|array<string>` | Yes | Filter name(s) |
| `$callback` | `callable` | Yes | Handler function |
| `$priority` | `int` | No | Execution priority (default: 10) |
| `$acceptedArgs` | `int` | No | Number of arguments. `-1` (the default) counts the parameters of `$callback` |

**Alias:** `Filters::add()`

**Example:**
```php
// Modify content
Filters::on('the_content', function(string $content): string {
    if (is_single()) {
        $content .= '<div class="share-buttons">...</div>';
    }
    return $content;
});

// Multiple filters with same handler
Filters::on(['the_title', 'the_excerpt'], function(string $text): string {
    return strip_tags($text);
});

// With additional arguments
Filters::on('the_title', function(string $title, int $postId): string {
    $prefix = get_post_meta($postId, 'title_prefix', true);
    return $prefix ? "$prefix: $title" : $title;
}, 10, 2);

// Using class methods
Filters::on('body_class', [\App\ThemeHelper::class, 'addBodyClasses']);
```

### `Filters::apply(string $filter, mixed $startingValue, mixed ...$args): mixed`

Apply a filter to a value.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$filter` | `string` | Yes | Filter name |
| `$startingValue` | `mixed` | Yes | Initial value |
| `$args` | `mixed` | No | Additional arguments |

**Returns:** `mixed` - Filtered value

**Example:**
```php
// Apply WordPress filter
$content = Filters::apply('the_content', $rawContent);

// Custom filter with arguments
$price = Filters::apply('my_plugin:format_price', $rawPrice, $currency, $locale);

// Allow extension points
$data = [
    'title' => 'My Product',
    'price' => 99.99,
];
$data = Filters::apply('my_plugin:product_data', $data, $productId);
```

### `Filters::removeHandlers(string|array $filterName): void`

Remove all handlers from filter(s).

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$filterName` | `string\|array<string>` | Yes | Filter name(s) |

**Example:**
```php
// Remove all handlers
Filters::removeHandlers('the_content');

// Remove from multiple filters
Filters::removeHandlers(['the_title', 'the_excerpt']);
```

---

## Fern-Specific Hooks

This section shows the hooks a theme uses most. The [configuration and hooks reference](./reference.md#hooks) lists all of them, with their arguments; the Gutenberg, shortcode and Remote engine hooks are on [Blocks](./blocks.md), the mail hooks on [Mail](./mail.md), the WooCommerce ones on [Frontend](./frontend.md).

### Core Lifecycle Events

#### `fern:core:before_boot`

Triggered by `Fern::defineConfig()` before anything else: hook it before that call (in `functions.php` or a plugin).

```php
Events::on('fern:core:before_boot', function(): void {
    // Very early initialization
    // Config not yet available
});
```

#### `fern:core:after_boot`

Triggered after Fern initializes, right before `App::boot()`.

```php
Events::on('fern:core:after_boot', function(): void {
    // Services are ready
    // Config is available
});
```

#### `fern:core:config:after_boot`

Triggered after configuration is loaded, with the `Fern\Core\Config` instance.

```php
use Fern\Core\Config;
use Fern\Core\Wordpress\Events;

Events::on('fern:core:config:after_boot', function(Config $config): void {
    // React to configuration
}, 10, 1);
```

#### `fern:core:reply:has_been_sent`

Triggered after the reply is written, before Fern closes the connection and exits: what a listener prints still reaches the client.

```php
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Wordpress\Events;

Events::on('fern:core:reply:has_been_sent', function(Reply $reply): void {
    // Logging, cleanup, analytics
    error_log('Response sent with status: ' . $reply->getStatus());
}, 10, 1);
```

### Core Filters

#### `fern:core:config`

Modify configuration before boot. It runs inside `Fern::defineConfig()`: hook it before that call. It must return an array (else `FernConfigurationExceptions`).

```php
Filters::on('fern:core:config', function(array $config): array {
    // Environment-specific overrides
    if (getenv('USE_STAGING_API')) {
        $config['api']['url'] = 'https://staging-api.example.com';
    }
    return $config;
});
```

#### `fern:core:ctx`

Modify global application context. It runs once, the first time the request reads the context (`Context::get()`, `Fern::context()` or `Views::render()`), so not for an action that renders no view. It receives what `Context::set()` put in `App::boot()`, and its result is merged over it.

```php
Filters::on('fern:core:ctx', function(array $ctx): array {
    $ctx['site_name'] = get_bloginfo('name');
    $ctx['current_year'] = date('Y');
    $ctx['is_logged_in'] = is_user_logged_in();
    return $ctx;
});
```

### Views Filters

#### `fern:core:views:ctx`

Runs for each page render (not for blocks and shortcodes), with the `ctx` of the view. Its result replaces that `ctx` (an empty array or `null` keeps it): add to the array you receive and return it.

```php
Filters::on('fern:core:views:ctx', function(array $ctx): array {
    $ctx['main_menu'] = wp_get_nav_menu_items('primary');
    return $ctx;
});
```

#### `fern:core:views:data`

Modify view data before rendering (pages, blocks and shortcodes). It must return an array, else the render throws `InvalidArgumentException`.

```php
Filters::on('fern:core:views:data', function(array $data): array {
    $data['rendered_at'] = time();
    return $data;
});
```

#### `fern:core:views:result`

Modify the HTML of each render (pages, blocks and shortcodes).

```php
Filters::on('fern:core:views:result', function(string $html): string {
    // Minification, caching headers, etc.
    return $html;
});
```

### Router Filters

#### `fern:core:router:resolve_id`

Change the post or page ID the router looks a controller up with (`$handle` = the ID as a string). Return another ID, or `null` to skip the ID and resolve by taxonomy or post type. A negative or non-numeric value throws `RouterException`.

```php
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Wordpress\Filters;

// Polylang: a translated page uses the controller of the page in the default language
Filters::on('fern:core:router:resolve_id', function(int $id, Request $req): ?int {
    if (function_exists('pll_get_post') && function_exists('pll_default_language')) {
        return pll_get_post($id, pll_default_language()) ?: $id;
    }
    return $id;
}, 10, 2);
```

#### `fern:core:router:get_archive_page_id`

Change the page ID of an archive (`$type`: the post type or taxonomy). Fern sets it for the posts page (`page_for_posts`) and the WooCommerce shop, cart, checkout and account pages, else `0`. A positive ID resolves the controller of that page; `0` resolves `archive_<type>`.

```php
use Fern\Core\Wordpress\Filters;

// Polylang: the posts page of every language uses the controller of the default one
Filters::on('fern:core:router:get_archive_page_id', function(int $id, ?string $type): int {
    if ($id > 0 && function_exists('pll_get_post') && function_exists('pll_default_language')) {
        return (int) (pll_get_post($id, pll_default_language()) ?: $id);
    }
    return $id;
}, 10, 2);
```

#### `fern:core:controller_resolve`

Change each handle the resolver looks up (`$type`: `view` or `admin`). The router tries several handles in turn (see [Controllers](./controllers.md#handle-options)): the filter runs for each one.

```php
use Fern\Core\Wordpress\Filters;

// Every product of the "catalog" category uses the controller of the `catalog` handle
Filters::on('fern:core:controller_resolve', function(string $handle, string $type): string {
    if ($type === 'view' && $handle === 'product' && has_term('catalog', 'product_cat')) {
        return 'catalog';
    }
    return $handle;
}, 10, 2);
```

### Action Filters

#### `fern:core:action:can_run`

Control whether an action can execute. It runs after the attributes of the action accepted the request, with the request's action and the controller instance. `false` answers 404 (`refused_by_filter` in development).

```php
use Fern\Core\Services\Actions\Action;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Wordpress\Filters;

// At most 20 calls of an action per minute per user
Filters::on('fern:core:action:can_run', function(bool $canRun, Action $action, Controller $controller): bool {
    $key = 'rate_' . md5($action->getName() . ':' . get_current_user_id());
    $count = (int) get_transient($key);

    if ($count >= 20) {
        return false;
    }

    set_transient($key, $count + 1, MINUTE_IN_SECONDS);

    return $canRun;
}, 10, 3);
```

#### `fern:core:action:light_main_query`

On an action request (POST with `X-Fern-Action`), WordPress's main query skips its row count and the priming of its posts' meta and terms: `found_posts` and `max_num_pages` stay `0`, and meta and terms load when first read. Return `false` to keep the full main query, for an action that reads its pagination.

```php
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Wordpress\Filters;

Filters::on('fern:core:action:light_main_query', function(bool $light, \WP_Query $query): bool {
    // loadMorePosts reads $wp_query->max_num_pages
    return Request::getCurrent()->getAction()->getName() === 'loadMorePosts' ? false : $light;
}, 10, 2);
```

### Reply Filters

#### `fern:core:reply:finish_request`

Off by default (`false`). Return `true` and, after `fern:core:reply:has_been_sent`, `Reply::send()` closes the connection of a page (`fastcgi_finish_request()` or `litespeed_finish_request()`), then exits: the `shutdown` hooks run after the visitor got the page. What they print is dropped (the Query Monitor panel), a cookie or a header they set never leaves, and a session they save may not be written yet when the next request reads it. WooCommerce does both on `shutdown`: it sets its cart cookies (`woocommerce_items_in_cart`, `woocommerce_cart_hash`) and saves its session there. Turn it on only on a site whose `shutdown` hooks do none of that for pages. An action reply, a redirection and a hijacked reply never close the connection early, whatever the filter returns.

```php
// Hand pages to the visitor before the shutdown hooks, except to the users who see the Query Monitor panel
Filters::on('fern:core:reply:finish_request', function(bool $finish): bool {
    return !current_user_can('view_query_monitor');
});
```

#### `fern:core:reply:headers`

Set headers on the reply before they are sent. Fern ignores what the filter returns and sends the `Reply` it passed: change it in place. Return it all the same, since each callback receives what the previous one returned (a `: void` callback passes `null` to the next one).

```php
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Wordpress\Filters;

Filters::on('fern:core:reply:headers', function(Reply $reply): Reply {
    $reply->setHeader('X-Frame-Options', 'SAMEORIGIN');
    return $reply;
});
```

#### `fern:core:reply:will_be_send`

Modify the body before sending (an array body is filtered before its JSON encoding).

```php
Filters::on('fern:core:reply:will_be_send', function($body, Reply $reply) {
    // Log response
    if (Fern::isDev()) {
        error_log('Sending: ' . substr(print_r($body, true), 0, 500));
    }
    return $body;
}, 10, 2);
```

### File Filters

#### `fern:core:file:disallowed_upload_extensions`

Modify blocked file extensions.

```php
Filters::on('fern:core:file:disallowed_upload_extensions', function(array $extensions): array {
    $extensions[] = 'svg'; // Block SVG uploads
    return $extensions;
});
```

#### `fern:core:file:allowed_mime_types`

Modify allowed MIME types.

```php
Filters::on('fern:core:file:allowed_mime_types', function(array $types): array {
    $types[] = 'image/webp';
    $types[] = 'image/avif';
    return $types;
});
```

### HTTP Request Filters

#### `fern:core:http:request:queried_object_id`

Change the ID `Request::getCurrentId()` returns (the queried post or term, `-1` when none; not filtered when `-1`). The router reads it to find the controller of a page.

```php
Filters::on('fern:core:http:request:queried_object_id', function(int $id): int {
    // Custom ID resolution
    return $id;
});
```

---

## Models

`PostTypeModel` and `TaxonomyModel` (`Fern\Core\Models`) have their own page: [Models](./models.md).

---

## Common Patterns

### Registering Post Types

```php
// src/App/_postTypes.php
use Fern\Core\Wordpress\Events;

Events::on('init', function(): void {
    register_post_type('product', [
        'labels' => [
            'name' => 'Products',
            'singular_name' => 'Product',
        ],
        'public' => true,
        'has_archive' => true,
        'supports' => ['title', 'editor', 'thumbnail'],
        'rewrite' => ['slug' => 'products'],
    ]);

    register_post_type('testimonial', [
        'labels' => [
            'name' => 'Testimonials',
            'singular_name' => 'Testimonial',
        ],
        'public' => true,
        'supports' => ['title', 'editor'],
    ]);
});
```

### Registering Taxonomies

```php
// src/App/_taxonomies.php
use Fern\Core\Wordpress\Events;

Events::on('init', function(): void {
    register_taxonomy('product_category', 'product', [
        'labels' => [
            'name' => 'Product Categories',
            'singular_name' => 'Category',
        ],
        'hierarchical' => true,
        'rewrite' => ['slug' => 'product-category'],
    ]);
});
```

### Enqueueing Scripts and Styles

```php
use Fern\Core\Wordpress\Events;

Events::on('wp_enqueue_scripts', function(): void {
    // Styles
    wp_enqueue_style(
        'theme-style',
        get_template_directory_uri() . '/dist/css/main.css',
        [],
        filemtime(get_template_directory() . '/dist/css/main.css')
    );

    // Scripts
    wp_enqueue_script(
        'theme-script',
        get_template_directory_uri() . '/dist/js/main.js',
        [],
        filemtime(get_template_directory() . '/dist/js/main.js'),
        true
    );
});
```

### Admin Customizations

```php
use Fern\Core\Wordpress\Events;
use Fern\Core\Wordpress\Filters;

// Add admin menu item (an admin controller does this for you: see Controllers)
Events::on('admin_menu', function(): void {
    add_menu_page(
        'My Settings',
        'My Settings',
        'manage_options',
        'my-settings',
        [\App\Admin\SettingsPage::class, 'render'],
        'dashicons-admin-settings',
        99
    );
});

// Add meta boxes
Events::on('add_meta_boxes', function(): void {
    add_meta_box(
        'product_details',
        'Product Details',
        [\App\Admin\ProductMetaBox::class, 'render'],
        'product',
        'normal',
        'high'
    );
});

// Modify admin columns
Filters::on('manage_product_posts_columns', function(array $columns): array {
    $columns['price'] = 'Price';
    $columns['stock'] = 'Stock';
    return $columns;
});
```

### REST API Integration

Fern's `API` helper (`Fern\Core\Services\REST\API`) registers routes under `/wp-json/<namespace>/v<version>/`; each route states who may call it. See [REST API](./rest-api.md).

### WooCommerce Integration

```php
use Fern\Core\Wordpress\Events;
use Fern\Core\Wordpress\Filters;

// Modify cart
Filters::on('woocommerce_add_cart_item_data', function(array $cartData, int $productId): array {
    $cartData['custom_data'] = 'value';
    return $cartData;
}, 10, 2);

// After order placed
Events::on('woocommerce_thankyou', function(int $orderId): void {
    // Send notification, update CRM, etc.
}, 10, 1);

// Modify checkout fields
Filters::on('woocommerce_checkout_fields', function(array $fields): array {
    unset($fields['billing']['billing_company']);
    return $fields;
});
```

---

## Hook Execution Order

Understanding when hooks fire on a front-end page:

```
1. mu-plugins, plugins loaded
2. theme functions.php requires fern-config.php: Fern::defineConfig()
3. fern:core:before_boot event
4. fern:core:config filter
5. fern:core:config:after_boot event
6. Services boot (App/_*.php included)
7. fern:core:after_boot event
8. App::boot()
9. after_setup_theme (theme support, menus), init, wp_loaded
10. main query: pre_get_posts (fern:core:action:light_main_query on an action request),
    posts_pre_query (a route core.routes.enable does not list answers 404)
11. template_redirect
12. template_include: the router resolves the controller
    - fern:core:http:request:queried_object_id filter (Request::getCurrentId())
    - fern:core:router:resolve_id filter
    - fern:core:router:get_archive_page_id filter (archives)
    - fern:core:controller_resolve filter (each handle tried)
13. an action: its attributes, then fern:core:action:can_run, then the action method
    a page: Controller->handle()
14. fern:core:ctx filter (first read of the context)
15. fern:core:views:ctx filter (pages), fern:core:views:data filter
16. Template rendered, fern:core:views:result filter
17. fern:core:reply:headers filter
18. fern:core:reply:will_be_send filter
19. Response sent
20. fern:core:reply:has_been_sent event
21. fern:core:reply:finish_request filter (pages, off by default: true closes the connection), exit
22. shutdown hooks (after the client got the response only when the filter closed it)
```

An action of an admin controller is resolved on `admin_init` (priority 99) instead of `template_include`.

---

## Best Practices

### 1. Use Descriptive Hook Names

```php
// Good: Namespaced and descriptive
Events::trigger('my_plugin:order:created', $order);
Events::trigger('my_plugin:user:registered', $user);

// Avoid: Generic names
Events::trigger('order_created', $order);
```

### 2. Always Return Values in Filters

```php
// Good: Always return
Filters::on('the_content', function(string $content): string {
    if (!is_single()) {
        return $content; // Return unmodified
    }
    return $content . '<div>...</div>';
});

// Bad: Missing return
Filters::on('the_content', function(string $content): string {
    if (is_single()) {
        return $content . '<div>...</div>';
    }
    // Missing return for non-single pages!
});
```

### 3. Use Appropriate Priorities

```php
// Early execution (low priority number)
Events::on('init', function(): void {
    // Register post types first
}, 5);

// Late execution (high priority number)
Events::on('init', function(): void {
    // Modify registered post types
}, 20);

// Default is 10
Events::on('init', function(): void {
    // Normal priority
});
```

### 4. Keep Callbacks Small

```php
use Fern\Core\Utils\Cache;
use Fern\Core\Wordpress\Events;

// Good: Delegate to methods
Events::on('save_post', [ProductHandler::class, 'onSave']);

class ProductHandler {
    public static function onSave(int $postId, \WP_Post $post): void {
        if ($post->post_type !== 'product') {
            return;
        }

        Cache::delete("product:{$postId}");
    }
}

// Avoid: Large inline callbacks
Events::on('save_post', function(int $postId, \WP_Post $post): void {
    // 100 lines of code...
});
```

---

## See Also

- [Core Classes](./core.md) - Fern, Config, Context
- [Controllers](./controllers.md) - Route handling
- [Views](./views.md) - Template rendering
- [Configuration and hooks reference](./reference.md) - Every config key and `fern:*` hook
