# Controllers

> Route handlers that process requests and return responses

## Overview

Controllers are the entry point for handling HTTP requests in Fern. They receive requests, process data, and return responses. Controllers can handle pages, post types, taxonomies, archives, and admin pages.

A controller is a class of `App/Controllers/` (subfolders allowed) under the `root` of the config. Fern scans that folder: each file holds one class named after the file (`ProductController.php` declares `ProductController`), which extends `Singleton`, implements `Controller`, and declares a public static `$handle`.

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

class ProductController extends Singleton implements Controller {
    public static string $handle = 'product'; // Post type slug

    public function handle(Request $request): Reply {
        $id = $request->getCurrentId(); // the ID of the displayed product

        return new Reply(200, Views::render('Product', [
            'title' => get_the_title($id),
            'content' => apply_filters('the_content', get_post_field('post_content', $id)),
            'price' => get_post_meta($id, 'price', true),
        ]));
    }
}
```

---

## Controller Interface

All controllers must implement the `Controller` interface:

```php
// Fern\Core\Services\Controller\Controller
interface Controller {
    public function handle(Request $request): Reply;
    public static function getInstance(array ...$args): static;
}
```

| Method | Description |
|--------|-------------|
| `handle(Request $request): Reply` | Process the request and return a response |
| `getInstance(): static` | Return the singleton instance, inherited from `Fern\Core\Factory\Singleton` |

A controller must extend `Singleton`: Fern refuses one that does not (`wp fern:routes` and the controller scan stop with an error).

---

## Controller Structure

### Basic Structure

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class MyController extends Singleton implements Controller {
    public static string $handle = 'page_id_or_post_type';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('MyPage', [
            'data' => $this->getData(),
        ]));
    }

    /**
     * @return array<string, string>
     */
    private function getData(): array {
        return ['key' => 'value'];
    }
}
```

### A Base Class of Your Own

Controllers often share actions (a cart, a newsletter form) and helpers. Put them in an abstract class of the theme that the controllers extend: the actions of a parent class and of its traits are actions of every controller that extends it. Keep it out of `App/Controllers/` or make it `abstract`: Fern skips abstract classes and traits found there. Fern itself has no base controller class (the `ViewController` of older docs was one a theme wrote).

```php
<?php
declare(strict_types=1);

namespace App\Services\Controllers;

use App\Actions\NewsletterActions;
use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\Views\Views;
use Fern\Core\Services\Woo\WooCartActions;

abstract class BaseController extends Singleton implements Controller {
    use NewsletterActions;
    use WooCartActions;

    public static string $handle = '';

    protected function notFoundReply(): Reply {
        return new Reply(404, Views::render('NotFound'));
    }
}
```

`class ProductController extends BaseController` then answers `addToCart` (from `WooCartActions`) and the newsletter actions on every product page. When two traits declare the same action, pick one with PHP's `insteadof` (`use CartActions, WooCartActions { CartActions::applyCoupon insteadof WooCartActions; }`), and give the method that wins its own `#[Action]`.

### Handle Options

The `$handle` property determines which requests this controller handles:

| Handle Type | Example | Description |
|-------------|---------|-------------|
| Page ID | `'42'` | Specific WordPress page (or post) by ID |
| Post Type | `'product'` | Every post of a post type |
| Post Type | `'post'` | Every blog post |
| Taxonomy | `'product_cat'` | The term pages of a taxonomy |
| Archive | `'archive_product'` | The archive of a post type (`archive_<post type>`) or of a taxonomy (`archive_<taxonomy>`) |
| Default | `'_default'` | Every page no other controller claims |
| 404 | `'_404'` | 404 page, attachment pages, and the routes `core.routes.enable` does not list |

Fern picks the controller after WordPress has run its main query, in this order:

1. The ID of the queried page or post (terms skip this step). The [`fern:core:router:resolve_id`](./wordpress.md#router-filters) filter can map it first, for example a translation to the ID of the page in the default language.
2. On an archive, the page WordPress shows the archive on (the posts page, or the WooCommerce shop, cart, checkout and account pages; filter `fern:core:router:get_archive_page_id`), else `archive_<post type or taxonomy>`.
3. The taxonomy of the term, or the post type.
4. `_default`.

Each handle goes through the `fern:core:controller_resolve` filter (`$handle`, `$type`) before the lookup: return another handle to send these requests to another controller.

Fern passes to WordPress (the theme's `index.php` and template hierarchy) the REST API, admin-ajax, cron, WP-CLI, XML-RPC, sitemaps, and the requests whose main query found no page, post, term or archive, such as the latest-posts home page without a posts page. Give the site a static front page to render its home with a controller.

### Page ID Controller

Handle a specific WordPress page:

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class AboutController extends Singleton implements Controller {
    public static string $handle = '15'; // Page ID

    public function handle(Request $request): Reply {
        $id = $request->getCurrentId();

        return new Reply(200, Views::render('About', [
            'title' => get_the_title($id),
            'content' => apply_filters('the_content', get_post_field('post_content', $id)),
            'team' => get_post_meta($id, 'team_members', true),
        ]));
    }
}
```

### Post Type Controller

Handle all posts of a type:

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class ProductController extends Singleton implements Controller {
    public static string $handle = 'product';

    public function handle(Request $request): Reply {
        $id = $request->getCurrentId();
        $related = get_posts([
            'post_type' => 'product',
            'posts_per_page' => 4,
            'post__not_in' => [$id],
        ]);

        return new Reply(200, Views::render('Product', [
            'title' => get_the_title($id),
            'related' => array_map(fn (\WP_Post $post): array => [
                'title' => get_the_title($post),
                'url' => get_permalink($post),
            ], $related),
        ]));
    }
}
```

### Archive Controller

Handle post type archives:

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Pagination\Pagination;
use Fern\Core\Services\Views\Views;

class ProductArchiveController extends Singleton implements Controller {
    public static string $handle = 'archive_product';

    public function handle(Request $request): Reply {
        $query = new \WP_Query([
            'post_type' => 'product',
            'posts_per_page' => 12,
            'paged' => Pagination::getCurrentPage(),
        ]);

        return new Reply(200, Views::render('ProductArchive', [
            'products' => array_map(fn (\WP_Post $post): array => [
                'title' => get_the_title($post),
                'url' => get_permalink($post),
            ], $query->posts),
            'pagination' => Pagination::getCurrentPagination(totalPages: $query->max_num_pages),
        ]));
    }
}
```

`$query->posts` holds `WP_Post` objects unless the query asks for `fields`. [Pagination](./pagination.md) describes the pagination array.

### Taxonomy Controller

Handle taxonomy term pages:

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class ProductCategoryController extends Singleton implements Controller {
    public static string $handle = 'product_cat';

    public function handle(Request $request): Reply {
        $term = get_queried_object();

        if (!$term instanceof \WP_Term) {
            return new Reply(404, Views::render('NotFound'));
        }

        $products = get_posts([
            'post_type' => 'product',
            'tax_query' => [[
                'taxonomy' => 'product_cat',
                'field' => 'term_id',
                'terms' => $term->term_id,
            ]],
        ]);

        return new Reply(200, Views::render('ProductCategory', [
            'category' => ['name' => $term->name, 'description' => $term->description],
            'products' => array_map(fn (\WP_Post $post): string => get_the_title($post), $products),
        ]));
    }
}
```

### Default Controller

Fallback for unmatched requests:

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class DefaultController extends Singleton implements Controller {
    public static string $handle = '_default';

    public function handle(Request $request): Reply {
        $id = $request->getCurrentId();

        return new Reply(200, Views::render('Default', [
            'title' => get_the_title($id),
            'content' => apply_filters('the_content', get_post_field('post_content', $id)),
        ]));
    }
}
```

Without a `_default` controller, a request that no controller claims throws `No default controller registered`: `wp fern:routes` warns about it.

### 404 Controller

Handle 404 errors:

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class NotFoundController extends Singleton implements Controller {
    public static string $handle = '_404';

    public function handle(Request $request): Reply {
        return new Reply(404, Views::render('NotFound', [
            'home_url' => home_url('/'),
        ]));
    }
}
```

Fern sends the reply of `_404` with the status 404, whatever status it carries. Without a `_404` controller, WordPress renders its own 404 template.

---

## Actions

Actions are controller methods that can be called from the frontend using `callAction()`. Only the public, non-static methods marked `#[Action]` are actions: the attribute says, in the code, which methods the browser may call. Any other public method is not callable, and calling it answers like an unknown action (see [When an Action Does Not Run](#when-an-action-does-not-run)).

### Defining Actions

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
use Fern\Core\Utils\Types;

class ContactController extends Singleton implements Controller {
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
        $email = sanitize_email(Types::getSafeString($action->get('email')));
        $message = sanitize_textarea_field(Types::getSafeString($action->get('message')));

        if (!is_email($email) || !$this->sendEmail($email, $message)) {
            return new Reply(400, ['error' => 'invalid_email']);
        }

        return new Reply(200, ['success' => true]);
    }

    // Private methods are NOT actions
    private function sendEmail(string $from, string $message): bool {
        return wp_mail(get_option('admin_email'), 'Contact Form', $message, ['Reply-To: ' . $from]);
    }

    // Static methods are NOT actions
    /**
     * @return list<string>
     */
    public static function getFormFields(): array {
        return ['email', 'message'];
    }
}
```

The browser calls an action with a POST on the URL of the page it is on: the controller of that page (or a parent class or trait of it) must have the action. `$request->getAction()` gives its name (`getName()`) and its arguments (`get($name, $default)`, `getRawArgs()`, `has()`); see [HTTP Layer](./http.md#action). The router also passes that `Action` object as a second argument, for an action declared `(Request $request, \Fern\Core\Services\Actions\Action $action)`.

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

const result = await callAction<{ success: boolean }>('submitContact', {
    email: 'user@example.com',
    message: 'Hello!'
}, nonce);

if (result.status === 'ok') {
    console.log('Success:', result.data);
} else {
    console.error(result.error.status, result.error.code, result.error.message);
}
```

Without `@ferndev/core`, send the same request yourself: [the action protocol](../../README.md#the-action-protocol) describes the method, the headers, the body and the replies.

### When an Action Does Not Run

| Status | When | `code` (development) |
|--------|------|----------------------|
| `404` | No action of that name on the controller of the page | `unknown_action` |
| `404` | A public method of that name has no `#[Action]`, or its `#[Action]` names another class (missing `use` line) | `missing_action_attribute` |
| `404` | The action belongs to another controller than the one of the page | `wrong_controller` |
| `404` | The `fern:core:action:can_run` filter refused it | `refused_by_filter` |
| `404` | The name is reserved (`handle`, `init`, `configure`, a name starting with `_`): no action can have it | `reserved_name` |
| `403` | `#[Nonce]`: nonce missing, invalid or expired | `invalid_nonce` |
| `403` | `#[RequireCapabilities]`: a capability is missing | `missing_capability` |
| `403` | An attribute names a class that does not exist | `unknown_attribute` |
| `403` | Another attribute handler refused it | `attribute_refused` |
| `400` | The body has no `action` | - |
| `500` | The action threw | - (body `Internal Server Error. Reference: …`, logged with that reference) |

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

`callAction()` puts the status, `code` and `message` in `result.error`. A `wrong_controller` reply also gives the `owner` of the action. Refused attributes are logged as warnings with the same message.

### The Main Query of an Action

An action runs on the page URL, so WordPress still runs the main query of that page. Fern lightens it for a POST carrying `X-Fern-Action`: no row count, no priming of the meta and terms of its posts. `get_post_meta()` and `get_the_terms()` still work (they load on first read), but `found_posts` and `max_num_pages` of the main query are `0`, and `Pagination::getCurrentPagination()` sees a single page. An action that needs them returns `false` from the [`fern:core:action:light_main_query`](./wordpress.md#ferncoreactionlight_main_query) filter, or runs its own `WP_Query`.

The global context (`fern:core:ctx`) is only built if the action reads it or renders a view.

### Action Traits

Share actions across multiple controllers using traits:

```php
<?php
// App/Actions/FormActions.php
declare(strict_types=1);

namespace App\Actions;

use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Utils\Types;

trait FormActions {
    #[Action]
    #[Nonce('newsletter')]
    public function subscribeNewsletter(Request $request): Reply {
        $email = sanitize_email(Types::getSafeString($request->getAction()->get('email')));

        // Subscribe logic...

        return new Reply(200, ['success' => is_email($email) !== false]);
    }
}
```

```php
<?php
// App/Controllers/HomeController.php
declare(strict_types=1);

namespace App\Controllers;

use App\Actions\FormActions;
use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class HomeController extends Singleton implements Controller {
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
```

Every controller that uses `FormActions` (directly, or through a parent class) answers `subscribeNewsletter`. Traits usually live in `App/Actions/`, autoloaded by Composer like the rest of `App\`; Fern skips a trait or an abstract class it finds in `App/Controllers/`.

---

## Admin Controllers

Create WordPress admin pages using the `AdminController` trait. Fern registers a menu page for each admin controller (`admin_menu`), renders it with `handle()`, and routes the actions called from that page.

### Basic Admin Controller

```php
<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;
use Fern\Core\Services\Controller\AdminController;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class SettingsController extends Singleton implements Controller {
    use AdminController;

    public static string $handle = 'my-settings'; // the menu slug: admin.php?page=my-settings

    /**
     * @return array<string, mixed>
     */
    public function configure(): array {
        return [
            'page_title' => 'My Plugin Settings',
            'menu_title' => 'Settings',
            'capability' => 'manage_options',
            'icon' => 'dashicons-admin-settings',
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
        $settings = $request->getAction()->get('settings', []);

        update_option('my_plugin_settings', is_array($settings) ? map_deep($settings, 'sanitize_text_field') : []);

        return new Reply(200, ['success' => true]);
    }
}
```

The `$handle` is the menu slug. An action called from the page (`callAction()` posts to `admin.php?page=my-settings`) runs on `admin_init`, for a logged-in user who holds the page's `capability`; anyone else gets a 404. Without a `page` parameter in the URL, Fern looks for an admin controller that has the action.

### Configure Options

| Option | Type | Required | Description |
|--------|------|----------|-------------|
| `page_title` | `string` | Yes | Browser page title |
| `menu_title` | `string` | Yes | Menu item label |
| `capability` | `string` | No (`manage_options`) | Capability needed to see the page and call its actions |
| `icon` | `string` | No | Dashicon class, image URL or base64 SVG (the icon of `add_menu_page()`) |
| `position` | `int` | No | Menu position |
| `parent_slug` | `string` | No | Parent menu slug (`tools.php`, `options-general.php`, another controller's handle): the page becomes a submenu |
| `submenu` | `array` | No | Extra submenu pages under this top-level page: each `['page_title' => …, 'menu_title' => …, 'menu_slug' => …, 'capability' => …, 'callback' => …]` (`capability` defaults to the parent's, `callback` to the parent's `handle()`) |

Fern throws `ControllerRegistration` when `page_title` or `menu_title` is missing. The menu slug is always the `$handle`: a `menu_slug` key at the top level is ignored.

### Submenu Pages

Create a submenu under an existing menu:

```php
<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\AdminController;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class AdvancedSettingsController extends Singleton implements Controller {
    use AdminController;

    public static string $handle = 'my-advanced-settings';

    /**
     * @return array<string, mixed>
     */
    public function configure(): array {
        return [
            'page_title' => 'Advanced Settings',
            'menu_title' => 'Advanced',
            'capability' => 'manage_options',
            'parent_slug' => 'my-settings', // Parent menu slug
        ];
    }

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('AdminAdvancedSettings'));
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
    return new Reply(200, $this->computeProductStats());
}

// Vary cache by parameters
#[Action]
#[CacheReply(ttl: 3600, varyBy: ['user_id', 'category'])]
public function getUserCategoryData(Request $request): Reply {
    $action = $request->getAction();
    $userId = $action->get('user_id');
    $category = $action->get('category');

    // Each user_id + category combination is cached separately
    return new Reply(200, $this->categoryData($userId, $category));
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

**Cache keys and invalidation:** a reply is stored in Fern's [persistent cache](./utilities.md#cache) under `fern:action:cache:<key>`, where `<key>` is the `key` argument or `<controller class>:<action name>`, followed by `:user:<user ID>` (`:user:0` for the reply shared by guests) or, with `varyBy`, by `:` and the SHA-256 of the JSON of the `varyBy` values. Delete one with `Cache::delete()`, for example `Cache::delete('fern:action:cache:product_stats:user:0')` when the data behind it changes; `Cache::flush()` deletes them all. In development (`WP_ENV` is `development`) the cache is never read: every call runs the action.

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
1. Each attribute's check, in the order the attributes are written (here `#[Nonce]`, then `#[RequireCapabilities]`): the first refusal answers 403
2. The `fern:core:action:can_run` filter
3. The cache lookup (`#[CacheReply]`): a cached reply is sent without running the action
4. The action, then the cache store of a 2xx reply

---

## Controller Organization

### Directory Structure

Under the `root` of the config:

```
App/Controllers/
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
App/Actions/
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
| Handle (post type) | The post type slug | `'product'` |
| Handle (archive) | `archive_` prefix | `'archive_product'` |

---

## Best Practices

### 1. Keep Controllers Focused

One controller per page type: `ProductController` renders a product, `CartController` the cart. Move what several controllers need into a service class, a [model](./models.md), a trait of actions, or a base class of your own.

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\Product;
use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class ProductController extends Singleton implements Controller {
    public static string $handle = 'product';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Product', [
            'product' => $this->getProduct($request),
            'related' => Product::latest(4, ['post__not_in' => [$request->getCurrentId()]]),
        ]));
    }

    /**
     * @return array{title: string, price: mixed}
     */
    private function getProduct(Request $request): array {
        return [
            'title' => get_the_title($request->getCurrentId()),
            'price' => get_post_meta($request->getCurrentId(), 'price', true),
        ];
    }
}
```

### 2. Use Traits for Shared Actions

```php
<?php
declare(strict_types=1);

namespace App\Actions;

use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;

trait WishlistActions {
    #[Action]
    #[Nonce('wishlist')]
    public function addToWishlist(Request $request): Reply {
        return new Reply(200, ['added' => true]);
    }

    #[Action]
    #[Nonce('wishlist')]
    public function removeFromWishlist(Request $request): Reply {
        return new Reply(200, ['removed' => true]);
    }
}
```

For a WooCommerce cart, use the `Fern\Core\Services\Woo\WooCartActions` trait Fern ships (see [Frontend](./frontend.md)).

### 3. Always Validate and Sanitize Input

Action args come from the browser as decoded JSON: any type. Read them through `Types::getSafe*()` (`Fern\Core\Utils\Types`) before sanitizing.

```php
#[Action]
public function processForm(Request $request): Reply {
    $action = $request->getAction();

    // Sanitize all input
    $email = sanitize_email(Types::getSafeString($action->get('email', '')));
    $name = sanitize_text_field(Types::getSafeString($action->get('name', '')));
    $content = wp_kses_post(Types::getSafeString($action->get('content', '')));

    // Validate
    if (!is_email($email)) {
        return new Reply(400, ['error' => 'Invalid email']);
    }

    // Process...

    return new Reply(200, ['name' => $name, 'length' => strlen($content)]);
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

/**
 * @return array{id: int, title: string, price: mixed}
 */
private function getProduct(Request $request): array {
    $id = $request->getCurrentId();

    return [
        'id' => $id,
        'title' => get_the_title($id),
        'price' => get_post_meta($id, 'price', true),
    ];
}

/**
 * @param array{id: int, title: string, price: mixed} $product
 *
 * @return list<string>
 */
private function getRelatedProducts(array $product): array {
    $related = get_posts(['post_type' => 'product', 'posts_per_page' => 4, 'post__not_in' => [$product['id']]]);

    return array_map(fn (\WP_Post $post): string => get_the_title($post), $related);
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
3. Check method name matches action name exactly
4. Verify the controller of the page you call it from has the action (`wp fern:routes` lists the actions of each controller)
5. Check for typos in action name

### Nonce Validation Failing

**Problem:** Always getting 403 Forbidden

**Solutions:**
1. In development, `error.message` names the nonce expected and says whether it was missing or invalid
2. Ensure nonce name matches in both PHP and JS
3. Check nonce is passed to frontend in view data, and sent as `args._nonce` (the third argument of `callAction()`)
4. Verify nonce isn't expired (24-hour default)
5. A nonce is tied to the user and their session: one created for a guest fails once they log in, and a page cache that serves the same HTML to everyone serves one user's nonce to the others

---

## See Also

- [HTTP Layer](./http.md) - Request, Reply, Action classes
- [Views](./views.md) - Template rendering
- [Frontend Integration](./frontend.md) - callAction usage
- [WordPress Integration](./wordpress.md) - Events and Filters
