# CLI Commands

> WP-CLI commands for Fern framework scaffolding

## Overview

Fern provides WP-CLI commands for generating boilerplate code, for listing the routes, and for the files Fern generates (routes cache, `includes.php`). These commands are available when running WP-CLI in your WordPress installation.

## Prerequisites

- WP-CLI installed and configured
- Fern framework installed
- Access to WordPress installation via CLI

## Commands

### fern:controller create

Creates a new controller file with boilerplate code.

```bash
wp fern:controller create <name> <handle> [--subdir=<subdir>] [--create-page] [--light]
```

**Arguments:**

| Argument | Required | Description |
|----------|----------|-------------|
| `<name>` | Yes | Controller class name in PascalCase (e.g., `Product`, `Home`, `Contact`); a trailing `Controller` is dropped. The file is named as you typed it and the class with its first letter uppercased: a lowercase name gives a file Fern skips |
| `<handle>` | Yes | Controller handle - page ID, post type, taxonomy, `archive_<post type or taxonomy>`, `_default`, `_404`, or `page` to create a page and use its ID |

**Options:**

| Option | Description |
|--------|-------------|
| `--subdir=<subdir>` | Place controller in a subdirectory of `App/Controllers/` |
| `--create-page` | When handle is `page`, create the WordPress page without asking |
| `--light` | Use minimal template without example actions |

The controller renders a view named after it (`Views::render('Product', [])`): create that view (with the Vanilla engine, `views/Product.php`) before you open the page, or it answers 500.

### fern:routes

Lists each handle with its type (`view`, `admin`, `default`, `_404`), the controller that answers it and the actions the controller exposes, then warns about the wiring mistakes of the controllers folder.

```bash
wp fern:routes
```

```
3 controllers in /var/www/theme/App/Controllers:
Handle    Type     Controller                          Actions
_404      _404     App\Controllers\NotFoundController  -
_default  default  App\Controllers\DefaultController   -
product   view     App\Controllers\ProductController   addToCart, getReviews
Warning: App\Controllers\Helpers (/var/www/theme/App/Controllers/Helpers.php) does not implement Fern\Core\Services\Controller\Controller: Fern does not route it. Implement the interface, or move the class out of /var/www/theme/App/Controllers.
```

The command rescans `App/Controllers`, so it shows the code as it is, even when the routes cache is out of date. It warns, in production too, when:

- a class of the folder does not implement `Controller` (abstract classes and traits kept next to the controllers are fine);
- a file's class is not named after the file (`HomeController.php` must declare `App\Controllers\HomeController`): Fern skips that file;
- two controllers of the same type declare the same handle: only one of them gets the requests;
- no controller has the `_default` handle.

In development, Fern also logs the first three as warnings each time it rescans the controllers (after a controller file changes). A controller without a public static `$handle`, or one that does not extend `Singleton`, stops the command with an error.

### fern:cache:warm

Scans `App/` and writes the files Fern generates: the routes cache (`routes.php`) and the list of `App/_*.php` files to include (`includes.php`).

```bash
wp fern:cache:warm
```

They live outside the theme, in `wp-content/cache/fern/<hash of the theme root>/`, or in the folder set by the `core.cache_dir` config. Fern writes them on its own when they are missing (in production, `includes.php` is only written when missing: a new `App/_*.php` file is not loaded until this command runs, a deleted one is skipped), but run this command at deploy, once the new code is in place and **before PHP-FPM restarts**: an opcache that never revalidates timestamps (`opcache.validate_timestamps=0`) keeps serving the files it compiled until then. Run it as a user that can write the folder; the command fails when it cannot.

### fern:cache:clear

Deletes the routes cache, `includes.php` and `blocks-manifest.php` (and their copy in the persistent cache, see below). The next request writes them again.

`blocks-manifest.php` holds the build manifest of the Gutenberg blocks (`public/assets/assets-manifest.json`, or the file of the `fern:gutenberg:manifest_path` filter) and the CSS / JS of each block. Fern writes it at the first request that collects block assets after each build: a new manifest is read at the next request, nothing to clear.

```bash
wp fern:cache:clear
```

Restart PHP-FPM afterwards when its opcache never revalidates timestamps.

When PHP cannot write the cache folder, Fern keeps the data of these files in the persistent cache (object cache or transients) for a day and logs one warning a day, instead of scanning the controllers on every request: make the folder writable, set `core.cache_dir`, or run `wp fern:cache:warm` at deploy.

---

## Examples

### Create a Post Type Controller

```bash
wp fern:controller create Product product
```

Creates: `App/Controllers/ProductController.php`

```php
<?php declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;
use Fern\Core\Utils\Types;

class ProductController extends Singleton implements Controller {
    public static string $handle = 'product';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Product', []));
    }

    #[Action]
    public function sayHelloWorld(Request $request): Reply {
        $action = $request->getAction();
        $greeting = Types::getSafeString($action->get('greeting'));
        return new Reply(200, ['message' => "Hello, {$greeting}!"]);
    }

    #[Action]
    #[RequireCapabilities(['manage_options'])]
    public function optionsManagerOnlyAction(Request $request): Reply {
        return new Reply(200, 'Hello, Options Manager!');
    }
}
```

### Create a Page Controller with New Page

```bash
wp fern:controller create Contact page --create-page
```

This will:
1. Create a new WordPress page titled "Contact"
2. Get the new page ID (e.g., `42`)
3. Create `App/Controllers/ContactController.php` with `$handle = '42'`

Output:
```
Success: Page 'Contact' created with ID: 42
Success: You can edit the page at : 
Success: Controller Contact created successfully in /path/to/App/Controllers/ContactController.php
```

The edit link is empty unless WP-CLI runs as a user who can edit the page (`--user=<admin login>`).

### Create a Page Controller (Interactive)

```bash
wp fern:controller create About page
```

If `--create-page` is not specified, you'll be prompted:
```
Would you like to create a new page and assign its ID to the controller? [y/n]
```

Answering `n` stops the command without creating anything.

### Create Controller in Subdirectory

```bash
wp fern:controller create Invoice invoice --subdir=Shop
```

Creates: `App/Controllers/Shop/InvoiceController.php`, in the namespace `App\Controllers\Shop` (the first letter of `--subdir` is uppercased).

The command writes front-end controllers only. For an admin page, add the `AdminController` trait and a `configure()` method to the generated class (see [Admin Controllers](./controllers.md#admin-controllers)).

### Create a Light Controller

```bash
wp fern:controller create Simple post --light
```

Creates a minimal controller without example actions:

```php
<?php declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class SimpleController extends Singleton implements Controller {
    public static string $handle = 'post';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Simple', []));
    }
}
```

### Create a Taxonomy Controller

```bash
wp fern:controller create ProductCategory product_cat
```

Creates controller for product category term pages.

### Create Archive Controller

```bash
wp fern:controller create ProductArchive archive_product
```

Creates the controller of the product archive (`/products/` with `'has_archive' => true`). The WooCommerce shop is a page: its controller has the shop page's ID as handle.

---

## Handle Types Reference

| Handle Value | Type | Description |
|--------------|------|-------------|
| `42` | Page ID | Specific WordPress page |
| `product` | Post Type | All posts of `product` type |
| `post` | Post Type | All blog posts |
| `page` | Post Type | All pages (or creates new page) |
| `product_cat` | Taxonomy | Product category terms |
| `category` | Taxonomy | Post category terms |
| `archive_product` | Archive | Product post type archive |
| `archive_product_cat` | Archive | An archive of the taxonomy, when no controller has the taxonomy's handle |
| `_default` | Special | Fallback controller |
| `_404` | Special | 404 error handler |

---

## Generated File Structure

### Full Template (Default)

```php
<?php declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;
use Fern\Core\Utils\Types;

class NameController extends Singleton implements Controller {
    public static string $handle = 'handle';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Name', []));
    }

    // Example action: answers JSON, never puts the visitor's input into HTML
    #[Action]
    public function sayHelloWorld(Request $request): Reply {
        $action = $request->getAction();
        $greeting = Types::getSafeString($action->get('greeting'));
        return new Reply(200, ['message' => "Hello, {$greeting}!"]);
    }

    // Example protected action
    #[Action]
    #[RequireCapabilities(['manage_options'])]
    public function optionsManagerOnlyAction(Request $request): Reply {
        return new Reply(200, 'Hello, Options Manager!');
    }
}
```

### Light Template (`--light`)

```php
<?php declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class NameController extends Singleton implements Controller {
    public static string $handle = 'handle';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Name', []));
    }
}
```

---

## Common Workflows

### Creating a New Feature

```bash
# 1. Create the page and controller
wp fern:controller create ContactForm page --create-page

# 2. Create the view ContactForm
# Vanilla engine: views/ContactForm.php; Remote engine: the page of your rendering server

# 3. Add actions to the controller
# App/Controllers/ContactFormController.php
```

### Setting Up Admin Pages

```bash
# Scaffold in a subdirectory, then add the AdminController trait and configure()
wp fern:controller create Settings my-settings --subdir=Admin --light
```

### Quick Prototyping

```bash
# Use light template for minimal boilerplate
wp fern:controller create Test product --light
```

### Checking the Routes

```bash
# Which controller answers which handle, with its actions, and the wiring mistakes
wp fern:routes
```

### Deploying

```bash
# After the code is in place (git pull, composer install), before restarting PHP-FPM
wp fern:cache:warm
```

---

## Troubleshooting

### Command Not Found

**Problem:** `Error: 'fern:controller' is not a registered wp command.`

**Solution:** Ensure Fern is properly loaded:
1. Check that the theme is active (`wp theme list`)
2. Check that its `functions.php` requires `vendor/autoload.php` and `fern-config.php`
3. Verify WP-CLI runs on the right WordPress (`--path=<WordPress folder>`)

### Controller Already Exists

**Problem:** `Error: A controller named X already exists.`

**Solution:** Either:
- Choose a different name
- Delete existing controller first
- Use a subdirectory: `--subdir=NewDir`

### Template Not Found

**Problem:** `Error: Template file not found at ...`

**Solution:** Verify Fern framework installation:
```bash
ls vendor/fern/core/src/CLI/templates/
# Should show: Controller.php, LightController.php
```

### Page Creation Failed

**Problem:** `Error: Failed to create the page: ...`

**Solution:** Check:
1. WordPress database connectivity
2. A plugin that refuses the page on `wp_insert_post_data` or `wp_insert_post_empty_content`

---

## See Also

- [Controllers](./controllers.md) - Controller patterns and configuration
- [Views](./views.md) - Rendering engines and views
- [Attributes](./controllers.md#security-attributes) - Nonce and capability attributes
