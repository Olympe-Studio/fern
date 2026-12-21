# Views & Rendering

> Template rendering and frontend integration

## Overview

The Views system provides template rendering through pluggable rendering engines. It handles data preparation, context merging, and template execution, bridging PHP controllers with templates: PHP files with the `Vanilla` engine, or an HTTP rendering service (such as an Astro server) with the `Remote` engine. The `rendering_engine` key of the config sets the engine.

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
    public static string $handle = 'product';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Product', [
            'title' => 'My Product',
            'price' => 99.99,
            'description' => 'Product description',
        ]));
    }
}
```

---

## Views Class

The `Views` class is the primary interface for rendering templates.

### `Views::render(string $template, array $data = [], bool $doingBlock = false): string`

Renders a template with the provided data.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `$template` | `string` | Yes | Template name (without extension) |
| `$data` | `array<string, mixed>` | No | Data to pass to template |
| `$doingBlock` | `bool` | No | Whether rendering a Gutenberg block or a shortcode: the `fern:core:views:ctx` filter does not run, and the Remote engine uses its block cache |

**Returns:** `string` - The rendered HTML

**Throws:** `InvalidArgumentException` if no engine is configured (`rendering_engine` must implement `RenderingEngine`), if the `fern:core:views:data` filter returns something else than an array, if the engine refuses the template name (see Template Resolution), cannot find the template (Vanilla) or gets an answer outside 2xx (Remote)

**Example:**
```php
// Basic rendering
$html = Views::render('HomePage', [
    'title' => 'Welcome',
    'posts' => $posts,
]);

// With nested data
$html = Views::render('Product', [
    'product' => [
        'title' => 'Widget',
        'price' => 29.99,
        'stock' => 100,
    ],
    'related' => $relatedProducts,
]);

// In a controller
global $wp_query;

return new Reply(200, Views::render('Archive', [
    'posts' => array_map(fn (\WP_Post $post): array => [
        'title' => get_the_title($post),
        'url' => get_permalink($post),
    ], $wp_query->posts),
    'pagination' => Pagination::getCurrentPagination(),
]));
```

### `Views::renderBlockLater(string $template, array $data, callable $then): string`

Renders a block like `Views::render($template, $data, true)` and returns `$then($html)`. Inside a content, when the Remote engine renders blocks in parallel (see [Parallel block renders](#parallel-block-renders)), it returns a placeholder instead and calls `$then` once the HTML arrives; the result of `$then` replaces the placeholder. `Blocks::renderBlock()` uses it with the `fern:gutenberg:render_block_html` filter as `$then`.

### Template Resolution

Each engine turns the template name into what it renders:

| Template Name | Vanilla (`'path' => __DIR__ . '/views'`) | Remote (`http://bun:3000`) |
|---------------|-------------------------------------------|----------------------------|
| `'HomePage'` | `views/HomePage.php` | `POST http://bun:3000/HomePage` |
| `'Product'` | `views/Product.php` | `POST http://bun:3000/Product` |
| `'Admin/Settings'` | `views/Admin/Settings.php` | `POST http://bun:3000/Admin/Settings` |

What the rendering service does with the path is up to it (an Astro server maps it to a page of `src/pages/`, for example).

A template name is made of letters, digits, `-` and `_`, in segments joined by `/` (`'blocks/Hero'`). The engines refuse any other name with an `InvalidArgumentException`:

- the Remote engine accepts only this format;
- the Vanilla engine also accepts a trailing `.php`, but refuses an absolute name, a name containing `..`, and a file that resolves outside its templates folder (its blocks folder for `renderBlock()`).

A Gutenberg block whose view name is not in this format (a trailing `.php` aside, for the Vanilla engine) is not rendered, and a warning is logged.

### Context Merging

Views automatically merges the global application context into every render. The first render of the request builds it: what `Context::set()` put in `App::boot()`, then the `fern:core:ctx` filter merged over it (see [Context](./core.md#context)). The `ctx` passed to `render()` is merged last, then `fern:core:views:ctx` runs.

```php
// Global context (set in App::boot())
Context::set([
    'site_name' => 'My Site',
    'current_user' => wp_get_current_user()->display_name,
]);

// In controller
Views::render('Page', [
    'title' => 'My Page',
    // ctx is automatically merged
]);

// In template, 'ctx' contains:
// {
//   site_name: 'My Site',
//   current_user: 'Ada',
// }
```

---

## RenderingEngine Interface

Create custom rendering engines by implementing this interface:

```php
// Fern\Core\Services\Views\RenderingEngine
interface RenderingEngine {
    public function render(string $template, array $data = []): string;
    public function renderBlock(string $block, array $data = []): string;
    public function boot(): void;
}
```

### Methods

| Method | Description |
|--------|-------------|
| `render(string $template, array $data): string` | Render a template. `Views::render()` calls it for pages, and for blocks and shortcodes too (`$doingBlock = true`) with every engine but `Remote` |
| `renderBlock(string $block, array $data): string` | Render a block. Fern calls it only on the `Remote` engine (for its block cache); your own code may call it |
| `boot(): void` | Initialize the engine. `Views` calls it once, before the first render of the request |

### Example: Custom Engine

```php
<?php
namespace App\Services\Rendering;

use Fern\Core\Services\Views\RenderingEngine;

class MyEngine implements RenderingEngine {
    private string $templateDir;

    /**
     * @param array{template_dir?: string} $options
     */
    public function __construct(array $options = []) {
        $this->templateDir = $options['template_dir'] ?? '/templates';
    }

    public function boot(): void {
        // Initialize template engine
        // Load helpers, configure caching, etc.
    }

    public function render(string $template, array $data = []): string {
        $path = $this->templateDir . '/' . $template . '.php';

        if (!file_exists($path)) {
            throw new \RuntimeException("Template not found: $template");
        }

        extract($data);
        ob_start();
        include $path;

        return (string) ob_get_clean();
    }

    public function renderBlock(string $block, array $data = []): string {
        return $this->render('blocks/' . $block, $data);
    }
}
```

### Registering a Custom Engine

```php
// In fern-config.php
use Fern\Core\Fern;

Fern::defineConfig([
    'root' => __DIR__,
    'rendering_engine' => new \App\Services\Rendering\MyEngine([
        'template_dir' => __DIR__ . '/templates',
    ]),
]);
```

---

## Built-in Engines

### Remote

Sends each render to an external rendering service (like an Astro server) as a JSON `POST` to `<protocol>://<host>:<port>/<template>`, and returns the HTML it answers.

```php
use Fern\Core\Services\Views\Engines\Remote;

// In Fern::defineConfig([...])
'rendering_engine' => new Remote([
    'protocol' => 'http',
    'host' => 'bun',
    'port' => 3000,
]),
```

**Options:**
| Option | Type | Default | Description |
|--------|------|---------|-------------|
| `protocol` | `string` | Required | `http` or `https` |
| `host` | `string` | Required | Host of the rendering service |
| `port` | `int\|string` | Required | Port of the rendering service |
| `sslverify` | `bool` | `true` | Verify the TLS certificate of the service (`https`); `false` for a self-signed certificate |

Plain `http` suits a service on the same machine or private network: a name without a dot (a Docker service like `bun`), `localhost`, a `*.localhost` or `*.internal` name, a loopback or private IP. To any other host, Fern logs a warning once a day: the renders, and the data sent with them, travel in clear; use `https`.

The body of the `POST` is the JSON of the data (the context in `ctx`). The request timeout (2.5 s) and headers (`Content-Type: application/json`) come from the `fern:core:views:engines:remote_timeout` and `fern:core:views:engines:remote_headers` filters; add a shared secret or a build id there. An answer outside 2xx throws an `InvalidArgumentException`.

#### Block cache

In production, on a site with a persistent object cache (Redis, Memcached), the HTML of each block (a `Views::render()` with `$doingBlock = true`: Gutenberg blocks and shortcodes) is kept in the persistent cache (`Cache`, see [Utilities](./utilities.md#cache)) for one hour. Without a persistent object cache the block cache is off by default: each entry would be a row of `wp_options`, and a context that changes on every request would write rows nobody reads; return a lifetime from the filter below to turn it on. The HTML is not kept in the memory of the PHP process, which a long process (WP-CLI) would fill. The key covers the view, all the data sent (the context included), the service URL and the request headers: a page seen again makes no request for its unchanged blocks, and changing a block's data or the context renders it again. Pages are never cached, nor an empty answer or an error. Development (`Fern::isDev()`) renders every block.

```php
use Fern\Core\Wordpress\Filters;

// Keep blocks for a day, and never cache the Calendly block.
Filters::on('fern:core:views:engines:remote_cache_ttl', function (int $ttl, string $view, array $data): int {
    return $view === 'blocks/Calendly' ? 0 : DAY_IN_SECONDS;
}, 10, 3);
```

The filter receives `3600` with a persistent object cache and `0` without. Return `0` to turn the cache off. Fern cannot tell when the rendering service changes: flush the object cache (or the `fern_cache_*` transients) when you deploy a new build of it, or send the build id in a header through `fern:core:views:engines:remote_headers`, which makes it part of the key. Turn the cache off for a block whose HTML depends on anything else than the data sent: the time, data the service fetches on its own, or response headers your code reads in the `http_response` filter (a cached block makes no request). A context value that changes on every request, like a timestamp, makes every block miss the cache.

#### Parallel block renders

By default each block makes its own blocking request, one after the other. Opt in to render the blocks of a content together:

```php
use Fern\Core\Wordpress\Filters;

Filters::on('fern:core:views:engines:remote_parallel', '__return_true');
```

While WordPress renders the blocks of a content (`the_content`, from priority 8 to `do_blocks()` at priority 9), each Gutenberg block that Fern renders itself (`Blocks::renderBlock()`, without a `fern:gutenberg:render_block_override`) and that is not in the block cache prints a placeholder (`<!--fern:remote:…-->`). Right after `do_blocks()`, Fern sends all of them at once, in parallel (`WpOrg\Requests\Requests::request_multiple()`), then puts each HTML in place of its placeholder, after the `fern:core:views:result` and `fern:gutenberg:render_block_html` filters. The other `the_content` filters (`wptexturize`, shortcodes, `wp_filter_content_tags`…) and your theme's priority 9 callbacks see the final HTML, as before.

- The page waits about as long as its slowest block, not the sum of its blocks.
- A block that fails (no answer, error, answer outside 2xx) leaves its place empty and logs an error; the other blocks render.
- The remote timeout (`fern:core:views:engines:remote_timeout`) is one deadline for all the rounds of a content (nested contents included), counted from its first round, not a delay per block. The next content gets the whole timeout again, so a long WP-CLI process keeps rendering.
- `pre_http_request`, `http_api_debug` and `http_response` still see each request, as with `wp_remote_post()` (`http_request_args` and the `requests-*` actions do not run).
- Each block is still its own request with its own context: a rendering service that offers a batch route could take the context once, Fern does not use one.

What sees the placeholder instead of the HTML: WordPress's `render_block` filters for that block, a parent block that reads its inner HTML, and a `the_content` callback of priority 9 or less hooked before Fern boots (a plugin). Blocks rendered outside a content (a shortcode, `render_block()` in a controller, the editor preview) and blocks rendered by a `fern:gutenberg:render_block_override` keep rendering right away.

### Vanilla

Renders PHP files: each key of the data becomes a variable of the template (`$title`, `$ctx`…), and what the file prints is the HTML.

```php
use Fern\Core\Services\Views\Engines\Vanilla;

// In Fern::defineConfig([...])
'rendering_engine' => new Vanilla([
    'path' => __DIR__ . '/views',
    'blocks_path' => __DIR__ . '/views/blocks',
]),
```

**Options:**
| Option | Type | Description |
|--------|------|-------------|
| `path` | `string` | Required. The folder of the views. It must exist: the first render throws an `InvalidArgumentException` otherwise |
| `blocks_path` | `string` | Required by the constructor. Only `Vanilla::renderBlock()` reads it: Fern renders block and shortcode views with `Views::render()`, from `path` (a view named `blocks/Hero` is `views/blocks/Hero.php`) |

```php
<?php
// views/Product.php
/**
 * @var string $title
 * @var array<string, mixed> $ctx
 */
?>
<h1><?= esc_html($title) ?></h1>
```

A missing file throws `InvalidArgumentException: Template not found. Check that you have set the correct path in your config.` The template runs inside an output buffer, so `wp_head()` and `wp_footer()` print into the page.

---

## View Filters

Customize view rendering using these filters:

### `fern:core:views:ctx`

Change the context of a page render (not of blocks and shortcodes). It receives the merged context (`Context::get()` plus the `ctx` passed to `render()`), and what it returns replaces it, unless it returns an empty array or null. Return the array you received, with your keys added.

```php
use Fern\Core\Wordpress\Filters;

Filters::on('fern:core:views:ctx', function(array $ctx): array {
    // Add navigation
    $ctx['main_menu'] = wp_get_nav_menu_items('primary');

    // Add global settings
    $ctx['settings'] = [
        'analytics_id' => get_option('analytics_id'),
        'theme' => get_option('site_theme', 'light'),
    ];

    // Add translations
    $ctx['translations'] = [
        'add_to_cart' => __('Add to Cart', 'theme'),
        'checkout' => __('Checkout', 'theme'),
    ];

    return $ctx;
});
```

### `fern:core:views:data`

Modify view data before rendering, pages and blocks alike, after the context is merged. It must return an array.

```php
use Fern\Core\Fern;
use Fern\Core\Wordpress\Filters;

Filters::on('fern:core:views:data', function(array $data): array {
    // Add timestamp to all views
    $data['rendered_at'] = time();

    // Add debug info in development
    if (Fern::isDev()) {
        $data['debug'] = [
            'memory' => memory_get_usage(true),
            'queries' => get_num_queries(),
        ];
    }

    return $data;
});
```

### `fern:core:views:result`

Modify the HTML of each render (pages and blocks) before it is returned.

```php
use Fern\Core\Fern;
use Fern\Core\Wordpress\Filters;

Filters::on('fern:core:views:result', function(string $html): string {
    // Minify in production
    if (Fern::isNotDev()) {
        $html = preg_replace('/\s+/', ' ', $html);
    }

    // Add cache headers
    // Note: Better to use Reply headers for this

    return $html;
});
```

---

## Frontend Templates (Astro)

### Template Structure

```astro
---
// resources/src/pages/Product.astro
import Layout from '../layouts/Layout.astro';
import ProductGallery from '../components/ProductGallery.astro';
import AddToCart from '../components/AddToCart';

interface Props {
    title: string;
    price: number;
    description: string;
    images: string[];
    ctx: {
        site_name: string;
        current_user: {
            ID: number;
            display_name: string;
        };
    };
    nonces: {
        add_to_cart: string;
    };
}

const { title, price, description, images, ctx, nonces } = Astro.props;
---

<Layout title={title}>
    <main>
        <h1>{title}</h1>

        <ProductGallery images={images} />

        <div class="product-info">
            <p class="price">${price}</p>
            <div set:html={description} />

            <AddToCart
                client:load
                nonce={nonces.add_to_cart}
            />
        </div>
    </main>
</Layout>
```

### Accessing Context

```astro
---
const { ctx } = Astro.props;
---

<header>
    <h1>{ctx.site_name}</h1>
    {ctx.current_user && (
        <span>Welcome, {ctx.current_user.display_name}!</span>
    )}
</header>
```

### Using Nonces

```astro
---
const { nonces } = Astro.props;
---

<form id="contact" data-nonce={nonces.form_action}>
    <!-- fields -->
</form>

<script>
    import { callAction } from '@ferndev/core';

    const form = document.getElementById('contact') as HTMLFormElement;

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const result = await callAction('submitForm', Object.fromEntries(new FormData(form)), form.dataset.nonce);

        if (result.status === 'error') {
            console.error(result.error.message);
        }
    });
</script>
```

### Client-Side Components (SolidJS)

```tsx
// resources/src/components/AddToCart.tsx
import { createSignal } from 'solid-js';
import { callAction } from '@ferndev/core';

interface Props {
    productId: number;
    nonce: string;
}

export default function AddToCart(props: Props) {
    const [loading, setLoading] = createSignal(false);
    const [quantity, setQuantity] = createSignal(1);

    const handleAdd = async () => {
        setLoading(true);
        const result = await callAction('addToCart', {
            product_id: props.productId,
            quantity: quantity(),
        }, props.nonce);
        setLoading(false);

        if (result.status === 'error') {
            alert(result.error.message);
        }
    };

    return (
        <div class="add-to-cart">
            <input
                type="number"
                value={quantity()}
                onInput={(e) => setQuantity(parseInt(e.currentTarget.value))}
                min="1"
            />
            <button onClick={handleAdd} disabled={loading()}>
                {loading() ? 'Adding...' : 'Add to Cart'}
            </button>
        </div>
    );
}
```

---

## Common Patterns

### Passing Nonces

```php
// In a controller
public function handle(Request $request): Reply {
    return new Reply(200, Views::render('ContactPage', [
        'title' => 'Contact Us',
        'nonces' => [
            'contact_form' => wp_create_nonce('contact_form'),
            'newsletter' => wp_create_nonce('newsletter'),
        ],
    ]));
}
```

### Passing User Data

```php
public function handle(Request $request): Reply {
    $user = wp_get_current_user();

    return new Reply(200, Views::render('Dashboard', [
        'user' => [
            'id' => $user->ID,
            'name' => $user->display_name,
            'email' => $user->user_email,
            'roles' => $user->roles,
        ],
        'is_admin' => current_user_can('manage_options'),
    ]));
}
```

### Passing Posts

```php
public function handle(Request $request): Reply {
    $query = new \WP_Query([
        'post_type' => 'post',
        'posts_per_page' => 10,
        'paged' => Pagination::getCurrentPage(),
    ]);
    update_post_thumbnail_cache($query);

    // Transform for frontend
    $formattedPosts = array_map(fn (\WP_Post $post): array => [
        'id' => $post->ID,
        'title' => get_the_title($post),
        'excerpt' => wp_trim_words(get_the_excerpt($post), 20),
        'url' => get_permalink($post),
        'thumbnail' => get_the_post_thumbnail_url($post, 'medium') ?: '',
        'date' => get_the_date('F j, Y', $post),
    ], $query->posts);

    return new Reply(200, Views::render('Blog', [
        'posts' => $formattedPosts,
        'pagination' => Pagination::getCurrentPagination(totalPages: $query->max_num_pages),
    ]));
}
```

A [model](./models.md) (`PostTypeModel`) runs the same query with `Post::query(['posts_per_page' => 10, 'prime' => ['thumbnails']])`.

### Conditional Content

```php
public function handle(Request $request): Reply {
    $user = wp_get_current_user();

    $data = [
        'title' => 'My Account',
        'is_logged_in' => is_user_logged_in(),
    ];

    if (is_user_logged_in()) {
        $data['user'] = [
            'name' => $user->display_name,
            'orders' => $this->getUserOrders($user->ID),
        ];
        $data['nonces'] = [
            'update_profile' => wp_create_nonce('update_profile'),
        ];
    }

    return new Reply(200, Views::render('MyAccount', $data));
}
```

---

## Best Practices

### 1. Keep Data Serializable

Only pass data that can be JSON-encoded:

```php
// Good
Views::render('Page', [
    'user_name' => $user->display_name,
    'user_id' => $user->ID,
]);

// Avoid
Views::render('Page', [
    'user' => $user, // WP_User object may have non-serializable properties
]);
```

### 2. Transform Data in Controllers

```php
// Good: Transform in controller
$product = [
    'title' => get_the_title($post),
    'price' => (float) get_post_meta($post->ID, 'price', true),
    'image' => get_the_post_thumbnail_url($post->ID, 'large'),
];

Views::render('Product', ['product' => $product]);

// Avoid: Passing raw WordPress objects
Views::render('Product', ['post' => $post]);
```

### 3. Use Context for Global Data

```php
// In App::boot() or an App/_*.php file
Filters::on('fern:core:views:ctx', function(array $ctx): array {
    $ctx['site_logo'] = get_theme_mod('site_logo');
    $ctx['social_links'] = get_option('social_links', []);
    return $ctx;
});

// Then in any template
// ctx.site_logo is available
```

### 4. Create Reusable View Helpers

```php
<?php
// App/Services/ViewHelpers.php
declare(strict_types=1);

namespace App\Services;

class ViewHelpers {
    public static function formatPrice(float $price): string {
        return number_format($price, 2, '.', ',');
    }

    /**
     * @return list<array{title: string, url: string, target: string}>
     */
    public static function getMenuItems(string $location): array {
        $locations = get_nav_menu_locations();
        if (!isset($locations[$location])) {
            return [];
        }

        $items = wp_get_nav_menu_items($locations[$location]);

        return array_map(fn (\WP_Post $item): array => [
            'title' => $item->title,
            'url' => $item->url,
            'target' => $item->target,
        ], $items ?: []);
    }
}
```

---

## Troubleshooting

### Template Not Found

**Problem:** `InvalidArgumentException: Template not found` (Vanilla), or `Invalid template name`

**Solutions:**
1. Check template name matches file name (case-sensitive)
2. Verify file exists in the `path` folder of the Vanilla engine (block views too)
3. Ensure rendering engine is properly configured
4. Use letters, digits, `-`, `_` and `/` only in the name
5. With the Remote engine, an error answer of the rendering service throws an `InvalidArgumentException` with its status: check the logs of the service

### Context Not Available

**Problem:** `ctx` is undefined in template

**Solutions:**
1. Check Context is set in App::boot(), or by the `fern:core:ctx` filter
2. Verify `fern:core:views:ctx` returns the array it received, with your keys: an empty array leaves the context as it was
3. Ensure Views::render() is called (not direct engine render)

### Data Not Rendering

**Problem:** Passed data not appearing in template

**Solutions:**
1. Check prop types match in Astro interface
2. Verify data is JSON-serializable
3. Check for typos in property names

---

## See Also

- [Controllers](./controllers.md) - How controllers use Views
- [Frontend Integration](./frontend.md) - @ferndev/core library
- [Core Classes](./core.md) - Context management
- [Blocks](./blocks.md) - Gutenberg blocks and shortcodes rendered with your views
