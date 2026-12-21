# Gutenberg blocks and shortcodes

> Block editor settings, ACF blocks rendered by your views, block assets, and shortcodes

## Overview

The `theme.gutenberg` config picks the post types and pages that open in the block editor, and the blocks the editor offers. The `fern:gutenberg:*` filters register your blocks from their `block.json` folders, and Fern renders each block with a view of your rendering engine, through `Views::render($view, $data, true)`. In production, Fern reads your build manifest and gives the page view the CSS and JS files of the blocks it rendered. With the Remote engine, Fern caches block HTML and can render the blocks of a content in parallel. `Shortcode::getInstance()->register()` maps a shortcode tag to a view the same way.

Fern renders ACF blocks only. The `block.json` of each block has an `acf` key, and the site runs ACF PRO.

## Quick start

1. Open the block editor where you want it:

```php
<?php
// fern-config.php
use Fern\Core\Fern;
use Fern\Core\Services\Views\Engines\Remote;

Fern::defineConfig([
    'root' => __DIR__,
    'rendering_engine' => new Remote(['protocol' => 'http', 'host' => 'bun', 'port' => 3000]),
    'theme' => [
        'gutenberg' => [
            // The block editor for posts, and for the pages 42 and 57. Every other screen gets the classic editor.
            'show_on_post_types' => ['post', 42, 57],
            // Hide the verse block, the WooCommerce blocks, and the core blocks of the "embed" category.
            'core_block_exclude' => ['core/verse', 'woocommerce/*', 'embed' => 'core/*'],
        ],
    ],
]);
```

2. Describe the block in `App/Blocks/hero/block.json`:

```json
{
  "$schema": "https://schemas.wp.org/trunk/block.json",
  "apiVersion": 3,
  "name": "acf/hero",
  "title": "Hero",
  "category": "my-theme",
  "icon": "cover-image",
  "acf": {
    "mode": "preview"
  }
}
```

Attach an ACF field group to the block (location rule "Block is equal to Hero").

3. Register it in an `App/_*.php` file, which Fern includes at boot:

```php
<?php

declare(strict_types=1);

use Fern\Core\Wordpress\Filters;

// App/_blocks.php
Filters::on('fern:gutenberg:blocks_register', fn (array $paths): array => [...$paths, 'hero']);

// By default acf/hero renders the view "Hero". The prefix keeps block views in a blocks/ folder.
Filters::on('fern:gutenberg:render_block_view', fn (string $view): string => 'blocks/' . $view);

Filters::on('fern:gutenberg:block_categories', function (array $categories): array {
    $categories[] = ['slug' => 'my-theme', 'title' => 'My theme', 'icon' => 'star-filled'];

    return $categories;
});
```

4. Write the view. It receives the field values under `fields`, and the context under `ctx`:

```astro
---
// resources/src/pages/blocks/Hero.astro
const { fields, ctx } = Astro.props;
---
<section class="hero">
  <h1>{fields.title}</h1>
</section>
```

---

## Editor settings in `theme.gutenberg`

Fern reads `theme.gutenberg` once, when it boots. These settings apply in the admin only (`is_admin()`).

| Key | Type | Default | Effect |
|-----|------|---------|--------|
| `show_on_post_types` | `array<string\|int>` | `[]` | Post types that open in the block editor, and the IDs of the pages that do. Everything else opens in the classic editor, so the default `[]` turns the block editor off everywhere. |
| `core_block_exclude` | `array<int\|string, string>` | `[]` | Blocks hidden from the inserter. Ignored when `core_block_include` is set. |
| `core_block_include` | `array<string>\|null` | `null` | The complete list of blocks the editor offers. When set, Fern ignores `core_block_exclude`. |

A value of another type (a string instead of an array) counts as the default.

### `show_on_post_types`

Fern hooks WordPress's `use_block_editor_for_post_type` filter and replaces its answer:

- a post type other than `page` gets the block editor when its name is in the list (`'post'`, `'product'`);
- a page gets it when its ID is in the list (`42` or `'42'`). The string `'page'` opens no page, so list each page ID.

WordPress asks this filter only for post types that support `editor` and have `show_in_rest`. A filter of yours on `use_block_editor_for_post_type` with a priority above 10 runs after Fern's.

### `core_block_exclude`

Fern hooks WordPress's `allowed_block_types_all` filter (priority 2) and returns the registered blocks, minus the ones an entry matches:

| Entry | Hides |
|-------|-------|
| `'core/verse'` | that block |
| `'woocommerce/*'` | every block whose name starts with `woocommerce` |
| `'embed' => 'core/*'` (string key) | the blocks of the category `embed` that match the pattern |

The patterns apply to every registered block, yours included (`'acf/legacy-banner'`). A category key holds one pattern, as a string.

### `core_block_include`

When set, Fern returns this list as is. The editor offers these blocks and no other, your own blocks included. Write block names in full (`'core/paragraph'`, `'acf/hero'`), since patterns with `*` do not work here. An empty array leaves no block to insert.

```php
'theme' => [
    'gutenberg' => [
        'show_on_post_types' => ['post'],
        'core_block_include' => ['core/paragraph', 'core/heading', 'core/list', 'core/list-item', 'core/image', 'acf/hero'],
    ],
],
```

### Font library

Fern turns off the font library of the editor. It sets `fontLibraryEnabled` to `false` on `block_editor_settings_all`, priority 10, and no config key changes this. To turn the library back on, filter after Fern:

```php
Filters::on('block_editor_settings_all', function (array $settings): array {
    $settings['fontLibraryEnabled'] = true;

    return $settings;
}, 20);
```

---

## Registering blocks

On `init`, Fern registers each folder that the `fern:gutenberg:blocks_register` filter returns:

1. Fern reads a relative path from the base folder, `<root>/App/Blocks` (filter `fern:gutenberg:blocks_base_path`), and uses a path that starts with `/` as is.
2. It skips a folder without a `block.json` file, and logs nothing.
3. It calls `register_block_type($folder, ['render_callback' => [Blocks::class, 'renderBlock']])`. WordPress reads the `block.json` (name, title, category, attributes, `textdomain`…), and ACF reads its `acf` key (`mode`, `postTypes`, `blockVersion`…). Fern adds only the render callback.

```php
Filters::on('fern:gutenberg:blocks_register', fn (array $paths): array => [
    ...$paths,
    'hero',                                  // <root>/App/Blocks/hero/block.json
    'marketing/pricing',                     // <root>/App/Blocks/marketing/pricing/block.json
    WP_CONTENT_DIR . '/shared-blocks/faq',   // an absolute path
]);
```

The render callback replaces a `render` file of the `block.json`. An `acf.renderCallback` or `acf.renderTemplate` key in the `block.json` replaces Fern's render, so leave them out.

### Block categories

`fern:gutenberg:block_categories` receives the categories of the editor (WordPress's `block_categories_all`) and returns the new list. Each category is `['slug' => …, 'title' => …, 'icon' => …]`, and the `category` of a `block.json` names a slug.

---

## Rendering a block

ACF calls `Blocks::renderBlock()` in the editor preview and on the site. It passes its block array: `name` (like `acf/hero`), `data` (the field values stored in the block), `id`, `mode`… Fern then:

1. applies `fern:gutenberg:pre_render_block` (`[]`, the block name, `['blockName' => …, 'attrs' => ['data' => …]]`) and merges the array it returns over the block's `data`;
2. puts that data under a `fields` key, unless it already has one, so `['title' => 'Hi']` becomes `['fields' => ['title' => 'Hi']]`. From here on, `$block['data']` holds this result;
3. takes the default view name from the block name. It is the part after the `/`, first letter uppercased (`acf/hero` → `Hero`, `acf/price-table` → `Price-table`). Fern does not render a name with other characters than letters, digits, `-`, `_` and `/` (a trailing `.php` aside), and logs a warning;
4. applies `fern:gutenberg:render_block_view` (default view, block) to get the view;
5. applies `fern:gutenberg:render_block_override` (`null`, default view, block). When a callback returns a string, that string is the HTML and Fern renders no view;
6. applies `fern:gutenberg:render_block_data` (data, block, view) to get the view data;
7. renders the view with `Views::renderBlockLater($view, $data, $then)`. That is `Views::render($view, $data, true)`, unless the Remote engine renders the blocks of the content in parallel (see [Remote engine](#remote-engine-block-cache-and-parallel-renders));
8. applies `fern:gutenberg:render_block_html` (HTML, block) to the HTML, overridden HTML included, and prints it.

The view receives the data of step 6 and `ctx`, the global context (see [Context](./core.md#context)). For a block, `fern:core:views:data` and `fern:core:views:result` run, and `fern:core:views:ctx` does not.

ACF stores raw values in the block. An image field holds the attachment ID, not its URL. During the render, ACF's `get_fields()` returns the formatted values of the block:

```php
// The formatted ACF values, in place of the raw ones.
Filters::on('fern:gutenberg:pre_render_block', function (array $data, string $blockName): array {
    if (!function_exists('get_fields')) {
        return $data;
    }

    $fields = get_fields();

    return [...$data, 'fields' => is_array($fields) ? $fields : []];
});
```

Since this pre-render data has a `fields` key, step 2 leaves the data as it is. The view gets the raw values at the top level and the formatted ones under `fields`.

Render a block without a view:

```php
// The spacer block needs no render request.
Filters::on('fern:gutenberg:render_block_override', function (?string $html, string $view, array $block): ?string {
    if ($view !== 'Spacer') {
        return $html;
    }

    $height = (int) ($block['data']['fields']['height'] ?? 40);

    return '<div class="spacer" style="height:' . $height . 'px"></div>';
});
```

Add data to every block view:

```php
Filters::on('fern:gutenberg:render_block_data', function (array $data, array $block, string $view): array {
    $data['anchor'] = (string) ($block['anchor'] ?? '');

    return $data;
});
```

With the Vanilla engine, Fern renders a block view with the engine's `render()`, so the file comes from the `path` folder (`blocks/Hero` is `<path>/blocks/Hero.php`). Only `Vanilla::renderBlock()` reads the `blocks_path` folder, and Fern never calls it.

### `fern:gutenberg:render_block:html` on every block

Fern also hooks WordPress's `render_block` filter (priority 10). For every block, core blocks included, it applies `fern:gutenberg:render_block:html` with the HTML and the parsed block (`blockName`, `attrs`, `innerBlocks`…):

```php
Filters::on('fern:gutenberg:render_block:html', function (string $html, array $block): string {
    if (($block['blockName'] ?? '') === 'core/table') {
        return '<div class="table-scroll">' . $html . '</div>';
    }

    return $html;
});
```

Do not mix it up with `fern:gutenberg:render_block_html` (underscore), which runs only for the blocks Fern renders, with ACF's block array.

### Data helpers

#### `Blocks::preRenderBlock(string $name, array $data): array`

Stores data for a block name until the end of the request, merged over what was stored before, and returns the stored data. `Blocks::getInstance()->registerBlockData($name, $data)` does the same without returning it, and `Blocks::getInstance()->getBlockData($name): array` reads it (`[]` when none).

Fern does not add this data to the view. Read it back in a filter:

```php
// In a controller, before the content renders.
Blocks::preRenderBlock('acf/product-list', ['products' => $products]);

// When the block renders.
Filters::on('fern:gutenberg:render_block_data', function (array $data, array $block): array {
    $name = (string) ($block['name'] ?? '');

    return [...$data, ...Blocks::getInstance()->getBlockData($name)];
});
```

#### `Blocks::getBlockName(array $attributes): string`

Returns the view name Fern derives from block attributes. That is `$attributes['view']` when set, else the part after the `/` of `$attributes['name']` with its first letter uppercased, and `''` when neither is set.

```php
Blocks::getBlockName(['name' => 'acf/hero']);  // 'Hero'
Blocks::getBlockName(['view' => 'Cards']);     // 'Cards'
```

---

## Block assets

In production (`Fern::isDev()` false), Fern lists the CSS and JS files of the blocks a page renders. It puts them in the context of the page view under `_assets`, for example `['css' => ['/assets/Hero.3f2a.css'], 'js' => ['/assets/Hero.9c1e.js']]`. In development, there is no `_assets` key.

1. On WordPress's `render_block` (priority 50), Fern queues each block, unless `fern:gutenberg:assets:should_queue` (`true`, block name, parsed block) returns `false`. The queued name is `Blocks::getBlockName()` of the block's attributes (`acf/hero` → `Hero`), passed through `fern:gutenberg:assets:block_name` (name, parsed block). A core block has no name, and `''` skips the block.
2. When the page view renders, on `fern:core:views:ctx` (priority 50), Fern looks up each queued name as the page `/blocks/<name>` of the build manifest, case-insensitively, and adds its files to `_assets`. A name missing from the manifest logs one `info` line per request, which production writes only when `core.logger.level` is `info` or `debug`.

The list holds only the blocks rendered before the page view, so render the content in the controller, before the page's `Views::render()`.

```astro
---
const { ctx } = Astro.props;
const assets = ctx._assets ?? { css: [], js: [] };
---
{assets.css.map((href) => <link rel="stylesheet" href={href} />)}
{assets.js.map((src) => <script type="module" src={src}></script>)}
```

### The build manifest

Fern reads `<root>/public/assets/assets-manifest.json` (filter `fern:gutenberg:manifest_path`). Of each page under `/blocks/`, it keeps the entries of type `external`, the `src` of `styles` and the `value` of `scripts`.

```json
{
  "pages": {
    "/blocks/Hero": {
      "styles": [{ "type": "external", "src": "/assets/Hero.3f2a.css" }],
      "scripts": [{ "type": "external", "value": "/assets/Hero.9c1e.js" }]
    }
  }
}
```

Fern leaves out a file that every block page loads (the shared bundle), which you load once in your layout. It can tell the shared files apart only when two block pages or more have files of that type.

Fern keeps the decoded manifest and the files of each block in `blocks-manifest.php`, in its cache folder (`wp-content/cache/fern/<hash>/`, or `core.cache_dir`), where opcache serves it. Fern writes it again at the first request that reads the manifest after the file changed (date or size), so a new build needs no cache clear. When PHP cannot write the folder, the data goes to the persistent cache for a day. `wp fern:cache:clear` deletes the file (see [CLI](./cli.md)).

### Adding files yourself

`Blocks::getInstance()` gives access to the list:

| Method | Does |
|--------|------|
| `addAssets(string $type, string $url): void` | Adds a URL to `css` or `js`, once. Another type throws an `Exception` |
| `queueBlock(string $name): void` | Queues a block name for the manifest lookup |
| `addBlockAssets(string $blockName): void` | Adds the files of a block from the manifest now |
| `handleQueue(): array` | Looks up the queued names and returns `['css' => […], 'js' => […]]` |
| `getAssets(): array` | The list as it is |
| `getManifest(): array` | The decoded manifest |

To load block files your own way, turn the queue off with `Filters::on('fern:gutenberg:assets:should_queue', '__return_false');`.

---

## Remote engine block cache and parallel renders

With the Remote engine, `Views::render($view, $data, true)` (blocks and shortcodes) is a block render. [Views](./views.md#block-cache) describes both features in full.

- **Block cache.** In production, on a site with a persistent object cache, Fern keeps the HTML of a block in the persistent cache for one hour (off by default without one). The key covers the view, all the data sent (the context included), the service URL and the request headers. Development renders every block.
- **Parallel renders.** Off by default. Inside a content (`the_content`, priorities 8 to 9), each block that Fern renders itself (no `fern:gutenberg:render_block_override`) and that is not in the cache prints a placeholder `<!--fern:remote:…-->`. Right after `do_blocks()`, Fern sends these renders together and puts each HTML in place, after `fern:core:views:result` and `fern:gutenberg:render_block_html`. A block that fails leaves its place empty and logs an error.

| Filter | Receives | Return |
|--------|----------|--------|
| `fern:core:views:engines:remote_cache_ttl` | `int $ttl` (3600 with a persistent object cache, else 0), `string $view`, `array $data` | Lifetime in seconds. Under 1 turns the cache off for that render. Not applied in development |
| `fern:core:views:engines:remote_parallel` | `bool` (`false`) | `true` renders the blocks of a content in parallel |
| `fern:core:views:engines:remote_timeout` | `float` (2.5) | Seconds per request. In parallel mode, one deadline for all the rounds of a content |
| `fern:core:views:engines:remote_headers` | `array` (`['Content-Type' => 'application/json']`) | Request headers, part of the cache key |

```php
Filters::on('fern:core:views:engines:remote_parallel', '__return_true');

// A new build of the rendering service misses the blocks cached by the old one.
Filters::on('fern:core:views:engines:remote_headers', fn (array $headers): array => [...$headers, 'X-Build' => (string) getenv('RENDER_BUILD_ID')]);

// The countdown shows the time, so never cache it.
Filters::on('fern:core:views:engines:remote_cache_ttl', fn (int $ttl, string $view): int => $view === 'blocks/Countdown' ? 0 : $ttl);
```

### `Views::renderBlockLater(string $template, array $data, callable $then): string`

Renders a block and returns `$then($html)`. Inside a content, with parallel renders on, it returns a placeholder and calls `$then` once the HTML arrives. The result of `$then` then replaces the placeholder. Use it in the render callback of a block you register yourself, so the block joins the parallel round:

```php
<?php

declare(strict_types=1);

use Fern\Core\Services\Views\Views;
use Fern\Core\Wordpress\Events;

// A block that is not an ACF block, registered by the theme.
Events::on('init', function (): void {
    register_block_type(__DIR__ . '/Blocks/quote', [
        'render_callback' => fn (array $attributes): string => Views::renderBlockLater(
            'blocks/Quote',
            ['text' => (string) ($attributes['text'] ?? '')],
            fn (string $html): string => '<div class="quote">' . $html . '</div>',
        ),
    ]);
});
```

---

## Shortcodes

### `Shortcode::getInstance()->register(string $tag, array $allowedArgs, string $viewTemplate, ?callable $augment = null): void`

Registers the shortcode `$tag` with WordPress's `add_shortcode()`, and renders it with the view `$viewTemplate`, as a block (`Views::render($viewTemplate, $data, true)`).

| Parameter | Type | Description |
|-----------|------|-------------|
| `$tag` | `string` | Shortcode tag |
| `$allowedArgs` | `array<int, string>` | Attribute names to keep, in lowercase (WordPress lowercases the names it parses). Fern drops the others |
| `$viewTemplate` | `string` | View name |
| `$augment` | `callable(array $attrs, string $content): array` | Optional. Fern merges the array it returns over the attributes, after the whitelist |

The view receives `attrs` (the attributes, as strings), `content` (the text between the opening and closing tags, `''` for a self-closing shortcode) and `ctx`.

```php
<?php

declare(strict_types=1);

use Fern\Core\Services\Shortcode\Shortcode;

// App/_shortcodes.php
// [button href="/contact" variant="primary"]Contact us[/button]
Shortcode::getInstance()->register('button', ['href', 'variant'], 'blocks/Button');

// [latest_posts count="3"]
Shortcode::getInstance()->register('latest_posts', ['count'], 'blocks/LatestPosts', function (array $attrs, string $content): array {
    $count = max(1, min(12, (int) ($attrs['count'] ?? 3)));

    return ['posts' => array_map(fn ($post): array => [
        'title' => get_the_title($post),
        'url' => get_permalink($post),
    ], get_posts(['numberposts' => $count]))];
});
```

For each shortcode it renders, Fern:

1. keeps the allowed attributes, then applies `fern:core:shortcode:attrs` (attributes, tag, content);
2. merges the result of `$augment`;
3. builds `['attrs' => …, 'content' => …]` and applies `fern:core:shortcode:data` (data, tag);
4. triggers the `fern:core:shortcode:render` action (tag, data). When its callbacks print something, that output is the HTML and Fern renders no view. When they print nothing, Fern renders the view;
5. applies `fern:core:shortcode:html` (HTML, tag, data).

```php
// In feeds, a plain link instead of the view.
Events::on('fern:core:shortcode:render', function (string $tag, array $data): void {
    if ($tag !== 'button' || !is_feed()) {
        return;
    }

    $attrs = $data['attrs'];
    echo '<a href="' . esc_url((string) ($attrs['href'] ?? '')) . '">' . esc_html((string) $data['content']) . '</a>';
});
```

---

## Hooks

| Hook | Kind | Arguments | Return value |
|------|------|-----------|--------------|
| `fern:gutenberg:blocks_register` | filter | `array $paths` (`[]`) | Block folders to register, relative to the base folder or absolute |
| `fern:gutenberg:blocks_base_path` | filter | `string $path` (`<root>/App/Blocks/`) | Base folder of relative paths |
| `fern:gutenberg:block_categories` | filter | `array $categories` | The editor's block categories |
| `fern:gutenberg:pre_render_block` | filter | `array $data` (`[]`), `string $blockName`, `array $attributes` | Merged over the block's `data` |
| `fern:gutenberg:render_block_view` | filter | `string $view`, `array $block` | View name |
| `fern:gutenberg:render_block_override` | filter | `?string $html` (`null`), `string $defaultView`, `array $block` | A string replaces the view render |
| `fern:gutenberg:render_block_data` | filter | `array $data`, `array $block`, `string $view` | View data |
| `fern:gutenberg:render_block_html` | filter | `string $html`, `array $block` | Final HTML of a block Fern renders |
| `fern:gutenberg:render_block:html` | filter | `string $html`, `array $block` (parsed block) | HTML of every block, on WordPress's `render_block` |
| `fern:gutenberg:assets:should_queue` | filter | `bool` (`true`), `string $blockName`, `array $block` | `false` skips the block's files (production only) |
| `fern:gutenberg:assets:block_name` | filter | `string $name`, `array $block` | Name looked up as `/blocks/<name>`, `''` skips |
| `fern:gutenberg:manifest_path` | filter | `string $path` | Path of the build manifest |
| `fern:core:shortcode:attrs` | filter | `array $attrs`, `string $tag`, `string $content` | Attributes after the whitelist |
| `fern:core:shortcode:data` | filter | `array $data`, `string $tag` | View data |
| `fern:core:shortcode:render` | action | `string $tag`, `array $data` | Printed output replaces the view render |
| `fern:core:shortcode:html` | filter | `string $html`, `string $tag`, `array $data` | Final HTML |

Fern also hooks `fern:core:views:ctx` (priority 50) to add `_assets`, and the four Remote filters above apply to blocks. `Blocks::boot()`, `registerBlocks()`, `addBlockCategories()`, `disableFontLibrary()`, `filterRenderBlock()`, `collectAssetsOnRender()`, `addAssetsToContext()`, `renderBlock()`, and Gutenberg's `explicitlyShowOnPostTypes()` and `filterAllowedBlocks()` are hook callbacks, public only because WordPress calls them.

---

## Fern 3 changes

- Fern gives `register_block_type()` only the block folder and its render callback. It no longer copies the raw keys of `block.json` onto the block type, nor into the block array ACF passes to the render, so `$blockType->acf`, `$blockType->apiVersion` or a key of yours like `preRenderCallback` are gone. Read the key WordPress or ACF derives from `block.json` instead (`api_version`, `mode`, `post_types`…). WordPress now translates the title, description and keywords of a `block.json` that declares a `textdomain`.
- Fern no longer keeps the manifest in the `_fern_blocks_manifest` transient, and the `fern:gutenberg:manifest_cache_key` filter is gone. Remove your filter, and any `delete_transient('_fern_blocks_manifest')` run after a build. Fern reads a new build at the next request and keeps the data in `blocks-manifest.php`.
- With the Remote engine, Fern caches block HTML for an hour in production on a site with a persistent object cache (`fern:core:views:engines:remote_cache_ttl`), and can render blocks in parallel (`fern:core:views:engines:remote_parallel`).
- Fern does not render a block whose view name is not a simple name (a trailing `.php` is accepted), and logs a warning.

---

## Pitfalls

- **No block editor by default.** Without `show_on_post_types`, every post type opens in the classic editor. `'page'` in the list does nothing, so list page IDs. A new page opens in the classic editor until its ID is in the list.
- **`core_block_include` wins.** Once it is set, Fern ignores `core_block_exclude`, and the list must name your own blocks too.
- **Exclude patterns are prefixes.** `'acf/*'` tests that the name starts with `acf`, so it also hides `acfe/…` blocks. A category key takes one pattern, as a string. An array there breaks the editor with a `TypeError`.
- **ACF blocks only.** For a `block.json` without an `acf` key, WordPress passes the block's attributes instead of ACF's block array. They hold no block name, so Fern logs a warning and prints nothing. Register such blocks yourself with `register_block_type()`.
- **Two hooks, one character apart.** `fern:gutenberg:render_block:html` runs for every block, `fern:gutenberg:render_block_html` only for the blocks Fern renders.
- **Fern reads `fern:gutenberg:manifest_path` early,** while `Fern::defineConfig()` runs. Add that filter in an `App/_*.php` file, not in `App::boot()`.
- **The manifest must exist in production** for a page that queues blocks (ACF blocks). Without it, the page view throws `Manifest file not found. Has Astro been built?`. Build the front end before deploying, or return `false` from `fern:gutenberg:assets:should_queue` when you load block files yourself.
- **WP-CLI does not boot the Gutenberg service.** In a `wp` command, the blocks of `fern:gutenberg:blocks_register` are not registered and `theme.gutenberg` does not apply. Shortcodes, which your `App/_*.php` files register, work.
- **Placeholders in parallel mode.** WordPress's `render_block` filters, `fern:gutenberg:render_block:html` included, and a parent block that reads its inner HTML see `<!--fern:remote:…-->` instead of the HTML of a waiting block.
- **The block cache keys on all the data.** A context value that changes on every request (a timestamp, a nonce) makes every block miss the cache. A block whose HTML depends on anything other than the data sent can stay an hour old.
- **Shortcode content is raw.** Fern does not expand nested shortcodes in `content`. Call `do_shortcode()` in `fern:core:shortcode:data` if you need them.

---

## See also

- [Views](./views.md) - `Views::render()`, engines, block cache, parallel renders
- [Core Classes](./core.md) - Config, Context
- [CLI](./cli.md) - `wp fern:cache:clear`
- [WordPress Integration](./wordpress.md) - Events and Filters
