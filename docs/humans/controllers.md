# Controllers

> Route handlers that process requests and return responses

## Overview

Controllers are the entry point for handling HTTP requests in Fern. They receive requests, process data, and return responses. Controllers can handle pages, post types, taxonomies, archives, and admin pages.

## Quick Start

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\Controllers\ViewController;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;
use Timber\Timber;

class ProductController extends ViewController implements Controller {
    public static string $handle = 'product'; // Post type slug

    public function handle(Request $request): Reply {
        $post = Timber::get_post();

        return new Reply(200, Views::render('Product', [
            'title' => $post->title(),
            'content' => $post->content(),
            'price' => get_field('price'),
        ]));
    }
}
```

---

## Controller Interface

All controllers must implement the `Controller` interface:

```php
interface Controller {
    public function handle(Request $request): Reply;
    public static function getInstance(array ...$args): static;
}
```

| Method | Description |
|--------|-------------|
| `handle(Request $request): Reply` | Process the request and return a response |
| `getInstance(): static` | Return the singleton instance (inherited from ViewController) |

---

## ViewController Pattern

Most controllers extend `ViewController`, which provides singleton functionality and integrates with the Fern router.

### Basic Structure

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\Controllers\ViewController;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class MyController extends ViewController implements Controller {
    public static string $handle = 'page_id_or_post_type';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('MyPage', [
            'data' => $this->getData(),
        ]));
    }

    private function getData(): array {
        return ['key' => 'value'];
    }
}
```

### Handle Options

The `$handle` property determines which requests this controller handles:

| Handle Type | Example | Description |
|-------------|---------|-------------|
| Page ID | `'42'` | Specific WordPress page by ID |
| Post Type | `'product'` | All posts of a custom post type |
| Post Type | `'post'` | All blog posts |
| Taxonomy | `'product_cat'` | Taxonomy term pages |
| Archive | `'archive_product'` | Post type archive page |
| Default | `'_default'` | Fallback for unmatched requests |
| 404 | `'_404'` | 404 error page handler |

### Page ID Controller

Handle a specific WordPress page:

```php
class AboutController extends ViewController implements Controller {
    public static string $handle = '15'; // Page ID

    public function handle(Request $request): Reply {
        $post = Timber::get_post();
        $team = get_field('team_members');

        return new Reply(200, Views::render('About', [
            'title' => $post->title(),
            'content' => $post->content(),
            'team' => $team,
        ]));
    }
}
```

### Post Type Controller

Handle all posts of a type:

```php
class ProductController extends ViewController implements Controller {
    public static string $handle = 'product';

    public function handle(Request $request): Reply {
        $product = Timber::get_post();
        $related = Timber::get_posts([
            'post_type' => 'product',
            'posts_per_page' => 4,
            'post__not_in' => [$product->ID],
        ]);

        return new Reply(200, Views::render('Product', [
            'product' => $product,
            'related' => $related,
        ]));
    }
}
```

### Archive Controller

Handle post type archives:

```php
class ProductArchiveController extends ViewController implements Controller {
    public static string $handle = 'archive_product';

    public function handle(Request $request): Reply {
        $paged = $request->getUrlParam('paged', 1);

        $products = Timber::get_posts([
            'post_type' => 'product',
            'posts_per_page' => 12,
            'paged' => $paged,
        ]);

        return new Reply(200, Views::render('ProductArchive', [
            'products' => $products,
            'pagination' => Timber::get_pagination(),
        ]));
    }
}
```

### Taxonomy Controller

Handle taxonomy term pages:

```php
class ProductCategoryController extends ViewController implements Controller {
    public static string $handle = 'product_cat';

    public function handle(Request $request): Reply {
        $term = Timber::get_term();
        $products = Timber::get_posts([
            'post_type' => 'product',
            'tax_query' => [[
                'taxonomy' => 'product_cat',
                'field' => 'id',
                'terms' => $term->ID,
            ]],
        ]);

        return new Reply(200, Views::render('ProductCategory', [
            'category' => $term,
            'products' => $products,
        ]));
    }
}
```

### Default Controller

Fallback for unmatched requests:

```php
class DefaultController extends ViewController implements Controller {
    public static string $handle = '_default';

    public function handle(Request $request): Reply {
        $post = Timber::get_post();

        return new Reply(200, Views::render('Default', [
            'post' => $post,
        ]));
    }
}
```

### 404 Controller

Handle 404 errors:

```php
class NotFoundController extends ViewController implements Controller {
    public static string $handle = '_404';

    public function handle(Request $request): Reply {
        return new Reply(404, Views::render('NotFound', [
            'search_url' => home_url('/search'),
        ]));
    }
}
```

---

## Actions

Actions are controller methods that can be called from the frontend using `callAction()`. Only the public, non-static methods marked `#[Action]` are actions: the attribute says, in the code, which methods the browser may call. Any other public method is not callable, and calling it answers like an unknown action (see [When an Action Does Not Run](#when-an-action-does-not-run)).

### Defining Actions

```php
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;

class ContactController extends ViewController implements Controller {
    public static string $handle = '12';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Contact', [
            'nonces' => [
                'contact_form' => wp_create_nonce('contact_form'),
            ],
        ]));
    }

    // This is an action - callable from frontend
    #[Action]
    #[Nonce('contact_form')]
    public function submitContact(Request $request): Reply {
        $action = $request->getAction();
        $email = sanitize_email($action->get('email'));
        $message = sanitize_textarea_field($action->get('message'));

        // Process form...

        return new Reply(200, ['success' => true]);
    }

    // Private methods are NOT actions
    private function sendEmail(string $to, string $message): bool {
        return wp_mail($to, 'Contact Form', $message);
    }

    // Static methods are NOT actions
    public static function getFormFields(): array {
        return ['email', 'message'];
    }
}
```

### Action Visibility Rules

| Visibility | Is Action? | Description |
|------------|------------|-------------|
| `public` with `#[Action]` | Yes | Callable from frontend |
| `public` without `#[Action]` | No | Not exposed |
| `protected` | No | Not exposed |
| `private` | No | Not exposed |
| `public static` | No | Static methods not exposed |

`handle()`, `init()`, `configure()` and methods starting with `_` are never actions.

The attribute lives in `Fern\Core\Services\Actions\Attributes`, like `#[Nonce]`. The request's action object is `Fern\Core\Services\Actions\Action`, the same short name: in a file that imports both, import one under another name, or write `#[\Fern\Core\Services\Actions\Attributes\Action]`. In development, an `#[Action]` without its `use` line, or one that names the request's class, makes the controller scan throw an error that names the method and the `use` line to add. Attributes are not inherited: a method that overrides an action carries `#[Action]` again. Methods of a trait or a parent class carry it where they are written, as the cart actions of `WooCartActions` do.

### Calling Actions from Frontend

```typescript
import { callAction } from '@ferndev/core';

const { data, error } = await callAction('submitContact', {
    email: 'user@example.com',
    message: 'Hello!'
}, nonce);

if (error) {
    console.error(error.message);
} else {
    console.log('Success:', data);
}
```

### When an Action Does Not Run

| Status | When | `code` (development) |
|--------|------|----------------------|
| `404` | No action of that name on the controller of the page | `unknown_action` |
| `404` | A public method of that name has no `#[Action]`, or its `#[Action]` names another class (missing `use` line) | `missing_action_attribute` |
| `404` | The action belongs to another controller than the one of the page | `wrong_controller` |
| `404` | The `fern:core:action:can_run` filter refused it | `refused_by_filter` |
| `403` | `#[Nonce]`: nonce missing, invalid or expired | `invalid_nonce` |
| `403` | `#[RequireCapabilities]`: a capability is missing | `missing_capability` |
| `403` | An attribute names a class that does not exist | `unknown_attribute` |
| `403` | Another attribute handler refused it | `attribute_refused` |

In production the body is only `Not Found` or `Forbidden`. In development it is JSON that says why:

```json
{
    "code": "invalid_nonce",
    "message": "Validation failed for method App\\Controllers\\ContactController::submitContact - Nonce 'contact_form' missing: send wp_create_nonce('contact_form') as args._nonce (the third argument of callAction)",
    "action": "submitContact",
    "controller": "App\\Controllers\\ContactController",
    "actions": ["submitContact"]
}
```

`callAction()` puts `code` and `message` in `error`. A `wrong_controller` reply also gives the `owner` of the action. Refused attributes are logged as warnings with the same message.

### The Main Query of an Action

An action runs on the page URL, so WordPress still runs the main query of that page. Fern lightens it for a POST carrying `X-Fern-Action`: no row count, no priming of the meta and terms of its posts. `get_post_meta()` and `get_the_terms()` still work (they load on first read), but `found_posts` and `max_num_pages` of the main query are `0`, and `Pagination::getCurrentPagination()` sees a single page. An action that needs them returns `false` from the [`fern:core:action:light_main_query`](./wordpress.md#ferncoreactionlight_main_query) filter, or runs its own `WP_Query`.

The global context (`fern:core:ctx`) is only built if the action reads it or renders a view.

### Action Traits

Share actions across multiple controllers using traits:

```php
// src/App/Actions/FormActions.php
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;

trait FormActions {
    #[Action]
    #[Nonce('newsletter')]
    public function subscribeNewsletter(Request $request): Reply {
        $action = $request->getAction();
        $email = sanitize_email($action->get('email'));

        // Subscribe logic...

        return new Reply(200, ['success' => true]);
    }
}

// Use in controllers
class HomeController extends ViewController implements Controller {
    use FormActions;

    public static string $handle = '2';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Home', [
            'nonces' => [
                'newsletter' => wp_create_nonce('newsletter'),
            ],
        ]));
    }
}

class BlogController extends ViewController implements Controller {
    use FormActions;

    public static string $handle = 'post';
    // ...
}
```

---

## Admin Controllers

Create WordPress admin pages using the `AdminController` trait.

### Basic Admin Controller

```php
<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Services\Controllers\ViewController;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;
use Fern\Core\Services\Controller\AdminController;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class SettingsController extends ViewController implements Controller {
    use AdminController;

    public static string $handle = 'my-settings';

    public function configure(): array {
        return [
            'page_title' => 'My Plugin Settings',
            'menu_title' => 'Settings',
            'capability' => 'manage_options',
            'menu_slug' => 'my-settings',
            'icon_url' => 'dashicons-admin-settings',
            'position' => 99,
        ];
    }

    public function handle(Request $request): Reply {
        $options = get_option('my_plugin_settings', []);

        return new Reply(200, Views::render('AdminSettings', [
            'options' => $options,
            'nonces' => [
                'save_settings' => wp_create_nonce('save_settings'),
            ],
        ]));
    }

    #[Action]
    #[Nonce('save_settings')]
    #[RequireCapabilities(['manage_options'])]
    public function saveSettings(Request $request): Reply {
        $action = $request->getAction();
        $settings = $action->get('settings', []);

        update_option('my_plugin_settings', $settings);

        return new Reply(200, ['success' => true]);
    }
}
```

### Configure Options

| Option | Type | Required | Description |
|--------|------|----------|-------------|
| `page_title` | `string` | Yes | Browser page title |
| `menu_title` | `string` | Yes | Menu item label |
| `capability` | `string` | Yes | Required WordPress capability |
| `menu_slug` | `string` | Yes | URL slug (must match `$handle`) |
| `icon_url` | `string` | No | Dashicon class or image URL |
| `position` | `int` | No | Menu position (higher = lower) |
| `parent_slug` | `string` | No | Parent menu slug for submenu |

### Submenu Pages

Create a submenu under an existing menu:

```php
class AdvancedSettingsController extends ViewController implements Controller {
    use AdminController;

    public static string $handle = 'my-advanced-settings';

    public function configure(): array {
        return [
            'page_title' => 'Advanced Settings',
            'menu_title' => 'Advanced',
            'capability' => 'manage_options',
            'menu_slug' => 'my-advanced-settings',
            'parent_slug' => 'my-settings', // Parent menu slug
        ];
    }

    public function handle(Request $request): Reply {
        // ...
    }
}
```

---

## Security Attributes

Fern uses PHP 8+ attributes for declarative security on actions.

Import each attribute with its `use` line. An action carrying an attribute whose class does not exist is refused on every request, and in development the controller scan throws an error that names the class and the `use` line to add. Existing attributes without a handler, such as PHP's `#[\Override]` or your own marker attributes, are accepted.

### #[Nonce]

Validates WordPress nonces automatically.

```php
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;

#[Action]
#[Nonce('form_action')]
public function submitForm(Request $request): Reply {
    // Nonce validated before this executes
    // Returns 403 if nonce is invalid
}
```

**Generate nonce in controller:**
```php
'nonces' => [
    'form_action' => wp_create_nonce('form_action'),
]
```

**Send nonce from frontend:**
```typescript
await callAction('submitForm', args, nonce);
```

### #[RequireCapabilities]

Ensures users have required WordPress capabilities.

```php
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;

// Single capability
#[Action]
#[RequireCapabilities(['manage_options'])]
public function adminAction(Request $request): Reply {
    // Only users with 'manage_options' can access
}

// Multiple capabilities (ALL required)
#[Action]
#[RequireCapabilities(['edit_posts', 'publish_posts'])]
public function publishAction(Request $request): Reply {
    // Requires BOTH capabilities
}
```

List at least one capability: `#[RequireCapabilities([])]` refuses the action, and throws at the controller scan in development.

**Common WordPress Capabilities:**
| Capability | Description |
|------------|-------------|
| `read` | Basic read access |
| `edit_posts` | Edit own posts |
| `publish_posts` | Publish posts |
| `edit_others_posts` | Edit others' posts |
| `delete_posts` | Delete own posts |
| `manage_options` | Admin settings access |
| `upload_files` | Media uploads |
| `edit_users` | Edit user profiles |
| `manage_categories` | Manage taxonomies |

### #[CacheReply]

Caches action responses for improved performance.

```php
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\CacheReply;

// Cache for 1 hour, one reply per logged-in user (guests: not cached)
#[Action]
#[CacheReply(ttl: 3600)]
public function getStats(Request $request): Reply {
    // Expensive operation cached
    return new Reply(200, $this->calculateStats());
}

// The same reply for every guest: one cached reply shared by all guests
#[Action]
#[CacheReply(ttl: 3600, sharedByGuests: true)]
public function getOpeningHours(Request $request): Reply {
    return new Reply(200, $this->openingHours());
}

// Custom cache key
#[Action]
#[CacheReply(ttl: 1800, key: 'product_stats')]
public function getProductStats(Request $request): Reply {
    return new Reply(200, $this->getStats());
}

// Vary cache by parameters
#[Action]
#[CacheReply(ttl: 3600, varyBy: ['user_id', 'category'])]
public function getUserCategoryData(Request $request): Reply {
    $action = $request->getAction();
    $userId = $action->get('user_id');
    $category = $action->get('category');

    // Each user_id + category combination is cached separately
    return new Reply(200, $this->getData($userId, $category));
}
```

**Parameters:**
| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `ttl` | `int` | `3600` | Time to live in seconds |
| `key` | `string\|null` | `null` | Custom cache key (auto-generated if null) |
| `varyBy` | `array<string>` | `[]` | Action args to vary the cache by. Empty: one cached reply per logged-in user, none for guests (see `sharedByGuests`). Set: one reply per combination of those args, shared by every visitor, guests included |
| `sharedByGuests` | `bool` | `false` | Without `varyBy`: cache one reply shared by every guest. Logged-in users still get one reply each. Ignored when `varyBy` is set |

**Guests:** WordPress gives every visitor who is not logged in the same user ID, 0, so a per-user reply cannot tell two guests apart. Without `varyBy`, a guest's call therefore runs the action every time. Set `sharedByGuests: true` only when the reply is the same for every guest: nothing from a session, a cookie, a cart, a currency or a language picked by the visitor.

**What is cached:**
- Only a 2xx reply is kept. A 3xx, 4xx or 5xx reply (a missing or invalid arg, an error) is sent but never cached, so the next call runs the action again.
- The `Set-Cookie` header is never stored: the visitor the action ran for gets the cookie, a reply replayed from the cache never carries one.
- The `varyBy` values are compared by their JSON: `"7"` and `7`, `[1]` and `""` are different entries. An arg that cannot be written as JSON (invalid UTF-8 in a form field) runs the action without the cache.

### Combining Attributes

Stack multiple attributes for comprehensive security:

```php
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\CacheReply;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;

#[Action]
#[Nonce('save_settings')]
#[RequireCapabilities(['manage_options'])]
#[CacheReply(ttl: 600)]
public function saveAndGetSettings(Request $request): Reply {
    // 1. Nonce validated
    // 2. Capabilities checked
    // 3. Response cached for 10 minutes
}
```

**Execution Order:**
1. Nonce validation
2. Capability check
3. Cache lookup/store

---

## Controller Organization

### Directory Structure

```
src/App/Controllers/
├── HomeController.php
├── ProductController.php
├── ProductArchiveController.php
├── NotFoundController.php
├── DefaultController.php
├── MyAccount/
│   ├── DashboardController.php
│   ├── OrdersController.php
│   └── SettingsController.php
└── Admin/
    ├── SettingsController.php
    └── ReportsController.php
```

### Actions Directory

```
src/App/Actions/
├── FormActions.php
├── CartActions.php
└── AuthenticationActions.php
```

### Naming Conventions

| Type | Convention | Example |
|------|------------|---------|
| Controller | PascalCase + "Controller" | `ProductController` |
| Action trait | PascalCase + "Actions" | `FormActions` |
| Handle (page) | Numeric string | `'42'` |
| Handle (post type) | Snake_case | `'product'` |
| Handle (archive) | `archive_` prefix | `'archive_product'` |

---

## Best Practices

### 1. Keep Controllers Focused

```php
// Good: Single responsibility
class ProductController extends ViewController implements Controller {
    public static string $handle = 'product';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Product', [
            'product' => $this->getProduct($request),
        ]));
    }

    private function getProduct(Request $request): array {
        // Product-specific logic
    }
}

// Bad: Too many responsibilities
class EverythingController extends ViewController implements Controller {
    public function handle(Request $request): Reply {
        // Handles products, users, orders, etc.
    }
}
```

### 2. Use Traits for Shared Actions

```php
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;

trait CartActions {
    #[Action]
    #[Nonce('cart')]
    public function addToCart(Request $request): Reply { }

    #[Action]
    #[Nonce('cart')]
    public function removeFromCart(Request $request): Reply { }

    #[Action]
    #[Nonce('cart')]
    public function updateQuantity(Request $request): Reply { }
}
```

### 3. Always Validate and Sanitize Input

```php
#[Action]
public function processForm(Request $request): Reply {
    $action = $request->getAction();

    // Sanitize all input
    $email = sanitize_email($action->get('email', ''));
    $name = sanitize_text_field($action->get('name', ''));
    $content = wp_kses_post($action->get('content', ''));

    // Validate
    if (!is_email($email)) {
        return new Reply(400, ['error' => 'Invalid email']);
    }

    // Process...
}
```

### 4. Use Appropriate HTTP Status Codes

```php
// 200 - Success
return new Reply(200, ['data' => $data]);

// 201 - Created
return new Reply(201, ['id' => $newId]);

// 400 - Bad Request (validation error)
return new Reply(400, ['error' => 'Invalid input']);

// 403 - Forbidden (authorization)
return new Reply(403, ['error' => 'Access denied']);

// 404 - Not Found
return new Reply(404, ['error' => 'Resource not found']);

// 500 - Server Error
return new Reply(500, ['error' => 'Something went wrong']);
```

### 5. Keep Methods Under 25 Lines

```php
// Good: Small, focused methods
public function handle(Request $request): Reply {
    $product = $this->getProduct($request);
    $related = $this->getRelatedProducts($product);

    return new Reply(200, Views::render('Product', [
        'product' => $product,
        'related' => $related,
    ]));
}

private function getProduct(Request $request): array {
    $post = Timber::get_post();
    return [
        'title' => $post->title(),
        'price' => get_field('price'),
    ];
}

private function getRelatedProducts(array $product): array {
    return Timber::get_posts([/* ... */]);
}
```

---

## Troubleshooting

### Controller Not Matching

**Problem:** Controller isn't handling expected requests

**Solutions:**
1. Run `wp fern:routes`: it lists each handle with its controller, and warns about a class that does not implement `Controller`, a file whose class is not named after it, and a handle two controllers declare. In development, Fern logs the same warnings when it rescans the controllers.
2. Check `$handle` matches exactly (case-sensitive)
3. Verify the page/post exists
4. In production, run `wp fern:cache:warm` after deploying controllers, before PHP-FPM restarts

### Action Not Found

**Problem:** `callAction()` returns 404

**Solutions:**
1. In development, read `error.code` and `error.message`: they say whether the action is unknown, lacks `#[Action]`, belongs to another controller, or was refused by the `can_run` filter
2. Ensure method is `public`, non-static and marked `#[Action]` (with its `use` line)
2. Check method name matches action name exactly
3. Verify controller is registered and handles current page
4. Check for typos in action name

### Nonce Validation Failing

**Problem:** Always getting 403 Forbidden

**Solutions:**
1. In development, `error.message` names the nonce expected and says whether it was missing or invalid
2. Ensure nonce name matches in both PHP and JS
2. Check nonce is passed to frontend in view data
3. Verify nonce isn't expired (24-hour default)
4. Ensure user is logged in if required

---

## See Also

- [HTTP Layer](./http.md) - Request, Reply, Action classes
- [Views](./views.md) - Template rendering
- [Frontend Integration](./frontend.md) - callAction usage
- [WordPress Integration](./wordpress.md) - Events and Filters
