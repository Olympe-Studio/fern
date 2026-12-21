# Configuration and hooks reference

> Every config key Fern reads and every `fern:*` hook it applies or triggers

## Configuration

`Fern::defineConfig([...])` takes one array. Fern reads the keys below; any other key stays in the config for your own code (`Config::get('app.api.key')`). A key path such as `core.routes.enable` means `'core' => ['routes' => ['enable' => …]]`.

### Required and rendering

| Key | Type | Default | Effect |
|-----|------|---------|--------|
| `root` | `string` | required | The theme folder that holds `App/`: controllers in `App/Controllers/`, procedural files `App/_*.php`, blocks in `App/Blocks/`, logs in `logs/`. Without it, `defineConfig()` throws `FernConfigurationExceptions` |
| `rendering_engine` | `RenderingEngine` | none | The engine of `Views::render()`: `new Remote([...])`, `new Vanilla([...])` or your own class. See [Views](./views.md#built-in-engines) |

### `core`

| Key | Type | Default | Effect |
|-----|------|---------|--------|
| `core.routes.enable` | `array<string>` | `[]` | The WordPress routes the site answers, among `search`, `author_archive`, `tag_archive`, `category_archive`, `date_archive`, `feed`. A type not listed answers 404 (through `_404`), and an unlisted `feed` also drops the feed links from `wp_head`. `core.routes.disable` (Fern 2) is no longer read: in development, Fern logs a warning while it is set. See [Controllers](./controllers.md#handle-options) |
| `core.cache_dir` | `string` | `wp-content/cache/fern/<hash of root>` | The folder of the generated files (routes cache, `includes.php`, `blocks-manifest.php`). See [CLI](./cli.md#ferncachewarm) |
| `core.logger.level` | `string` | `debug` in development, `warning` otherwise | The lowest level written: `debug`, `info`, `warning` or `error`. See [Logger](./logger.md) |
| `core.images` | `array` | `[]` | `disabled` (`bool`) and `settings` (`disable_image_sizes`, `disable_other_image_sizes`, `disable_image_editing`, `remove_default_image_sizes`, `disable_responsive_images`, `prevent_image_resizes_on_upload`, `jpeg_quality`, `custom_sizes`). See [Images](./images.md) |
| `core.excerpt.length` | `int` | WordPress' 55 | Returned by `excerpt_length` |
| `core.excerpt.more` | `string` | WordPress' `[&hellip;]` | Returned by `excerpt_more` |
| `core.upload_mimes` | `array<string, string\|false>` | `[]` | Extensions added to the allowed uploads (`'svg' => 'image/svg+xml'`), or removed with `false` (`'exe' => false`), on `upload_mimes` |
| `core.dashboard_widgets.disable` | `array<string, bool\|string>` | `[]` | Dashboard widgets removed, by ID: `true` removes it from the `normal` context, a string from that context (`'side'`), `false` keeps it |
| `core.admin_menu.disable` | `array<string, bool>` | `[]` | Admin menus removed with `true`: `posts`, `pages`, `media`, `comments`, `dashboard`, `tags`. Other names are ignored |
| `core.admin_toolbar.disable` | `array<string, bool>` | `[]` | Admin bar nodes removed with `true`, by node ID (`'wp-logo' => true`, `'comments' => true`) |

### `theme`

| Key | Type | Default | Effect |
|-----|------|---------|--------|
| `theme.support` | `array<string, mixed>` | `[]` | On `after_setup_theme`: `true` calls `add_theme_support($feature)`, `false` skips it, any other value is passed as its argument (`'html5' => ['search-form', 'gallery']`) |
| `theme.menus` | `array<string, string>` | `[]` | Menu locations for `register_nav_menus()` (`'primary' => 'Main menu'`) |
| `theme.gutenberg.show_on_post_types` | `array<string\|int>` | `[]` | Post types, and page IDs, that open in the block editor; everything else opens in the classic editor. See [Blocks](./blocks.md) |
| `theme.gutenberg.core_block_exclude` | `array` | `[]` | Blocks hidden from the inserter (patterns such as `'core/verse'`, `'woocommerce/*'`) |
| `theme.gutenberg.core_block_include` | `array<string>\|null` | `null` | The complete list of blocks offered; when set, `core_block_exclude` is ignored |

Fern always turns off the block editor's font library.

### `mailer`

SMTP for every `wp_mail()`, so for `Mail::send()` too. See [Mail](./mail.md).

| Key | Type | Effect |
|-----|------|--------|
| `mailer.from_name` | `string` | Sender name (required) |
| `mailer.from_address` | `string` | Sender address (required, a valid email) |
| `mailer.host` | `string` | SMTP host (required) |
| `mailer.port` | `int\|string` | SMTP port (required, numeric) |
| `mailer.username` | `string` | SMTP user (required unless `encryption` is `none`) |
| `mailer.password` | `string` | SMTP password (required unless `encryption` is `none`) |
| `mailer.encryption` | `string` | `tls`, `ssl` or `none`; absent, PHPMailer uses STARTTLS when the server offers it |

### `i18n`

See [I18N](./i18n.md). Without the key, Fern loads no translation.

| Key | Type | Default | Effect |
|-----|------|---------|--------|
| `i18n.domain` | `string` | `'fern'` | The text domain |
| `i18n.languages_folder_path` | `string` | `<root>/languages` | The folder of the `.mo` files |

### Constants and environment

| Name | Effect |
|------|--------|
| `WP_ENV` (constant) | `'development'` turns on development mode (`Fern::isDev()`): attribute and controller checks that throw, JSON refusals with their reason, no `#[CacheReply]` replay, no block cache |
| `WP_DEBUG_LOG` | When it names a file or a folder, the logs go to that folder instead of `<root>/logs` |

---

## Hooks

Register them with `Filters::on()` / `Events::on()` (`Fern\Core\Wordpress`), or `add_filter()` / `add_action()`. A filter's arguments are listed with the value it starts from first. "Hook it early" means: before `Fern::defineConfig()` (in `functions.php`), or in an `App/_*.php` file, which Fern includes before it boots its services; `App::boot()` runs after them, too late for these.

### Boot and config

| Hook | Kind | Arguments | Effect |
|------|------|-----------|--------|
| `fern:core:before_boot` | event | none | First thing `Fern::defineConfig()` does. Hook it before that call |
| `fern:core:config` | filter | `array $config` | The config before Fern stores it; must return an array. Hook it before `defineConfig()` |
| `fern:core:config:after_boot` | event | `Config $config` | The config is stored |
| `fern:core:after_boot` | event | none | Services booted, right before `App::boot()` |
| `fern:core:ctx` | filter | `array $ctx` | The global context, once per request at its first read; merged over what `Context::set()` put. See [Core](./core.md) |

### Routing and actions

| Hook | Kind | Arguments | Effect |
|------|------|-----------|--------|
| `fern:core:http:request:queried_object_id` | filter | `int $id` | What `Request::getCurrentId()` returns (not applied when there is none, `-1`) |
| `fern:core:router:resolve_id` | filter | `int $id`, `Request $request` | The ID the router looks a controller up with; `null` skips the ID lookup. See [WordPress](./wordpress.md#ferncorerouterresolve_id) |
| `fern:core:router:get_archive_page_id` | filter | `int $id`, `?string $type` | The page ID of an archive (posts page, WooCommerce pages), `0` for `archive_<type>` |
| `fern:core:controller_resolve` | filter | `string $handle`, `string $type` | Each handle looked up (`$type`: `view` or `admin`) |
| `fern:core:controller:attribute_handlers` | filter | `array<class-string, callable> $handlers` | Handlers of action attributes, by attribute class. A handler is a callable whose object implements `Fern\Core\Services\Controller\AttributesHandler`: `[new MyHandler(), 'handle']` (a bare object is ignored, unless it has `__invoke()`); it returns `true` to let the action run, `false` or a message to refuse it (403). The `Nonce` and `RequireCapabilities` handlers cannot be replaced. Applied at boot on action requests: hook it early |
| `fern:core:action:can_run` | filter | `bool $canRun` (`true`), `Action $action`, `Controller $controller` | After the attributes accepted the request; `false` answers 404 |
| `fern:core:action:light_main_query` | filter | `bool $light` (`true`), `WP_Query $query` | On an action request, `false` keeps the row count of the main query. See [Pagination](./pagination.md) |

### Views

| Hook | Kind | Arguments | Effect |
|------|------|-----------|--------|
| `fern:core:views:ctx` | filter | `array $ctx` | The `ctx` of a page render (not blocks); its result replaces it unless empty |
| `fern:core:views:data` | filter | `array $data` | The data of every render; must return an array |
| `fern:core:views:result` | filter | `string $html` | The HTML of every render |
| `fern:core:views:engines:remote_timeout` | filter | `float $seconds` (`2.5`) | Timeout of a Remote render |
| `fern:core:views:engines:remote_headers` | filter | `array $headers` | Headers of a Remote render request |
| `fern:core:views:engines:remote_cache_ttl` | filter | `int $ttl` (`3600` with a persistent object cache, else `0`), `string $template`, `array $data` | Lifetime of a cached Remote block render; under 1 turns it off. Not applied in development |
| `fern:core:views:engines:remote_parallel` | filter | `bool $parallel` (`false`) | `true` renders the blocks of a content in parallel. See [Views](./views.md#parallel-block-renders) |

### Reply

| Hook | Kind | Arguments | Effect |
|------|------|-----------|--------|
| `fern:core:reply:headers` | filter | `Reply $reply` | Change the reply in place (its return value is ignored, but return the `Reply` for the next callback) |
| `fern:core:reply:will_be_send` | filter | `mixed $body`, `Reply $reply` | The body before it is encoded and sent |
| `fern:core:reply:has_been_sent` | event | `Reply $reply` | After the body is written, before the connection closes |
| `fern:core:reply:finish_request` | filter | `bool $finish` (`false`), `Reply $reply` | `true` hands a page to the client before the `shutdown` hooks run (not an action reply, not a redirection) |

### Files

| Hook | Kind | Arguments | Effect |
|------|------|-----------|--------|
| `fern:core:file:disallowed_upload_extensions` | filter | `array $extensions` | Extensions `File` refuses. See [HTTP](./http.md) |
| `fern:core:file:allowed_mime_types` | filter | `array $mimeTypes` | MIME types `File` accepts |

### Mail

| Hook | Kind | Arguments | Effect |
|------|------|-----------|--------|
| `fern:core:mail:body` | filter | `string $body`, `string $view`, `array $data` | The rendered HTML of a `Mail::send()` |
| `fern:core:mail:headers` | filter | `array $headers` | Its headers, `Content-Type: text/html` added when missing |
| `fern:core:mail:payload` | filter | `array $payload` (`to`, `subject`, `message`, `headers`, `attachments`) | What goes to `wp_mail()` |

### Shortcodes

| Hook | Kind | Arguments | Effect |
|------|------|-----------|--------|
| `fern:core:shortcode:attrs` | filter | `array $attrs`, `string $tag`, `string $content` | The allowed attributes |
| `fern:core:shortcode:data` | filter | `array $data` (`attrs`, `content`), `string $tag` | The view data |
| `fern:core:shortcode:render` | event | `string $tag`, `array $data` | What a listener prints replaces the view render |
| `fern:core:shortcode:html` | filter | `string $html`, `string $tag`, `array $data` | The final HTML |

### Gutenberg

See [Blocks](./blocks.md) for each one.

| Hook | Kind | Arguments | Effect |
|------|------|-----------|--------|
| `fern:gutenberg:blocks_base_path` | filter | `string $path` (`<root>/App/Blocks`) | Base folder of the theme's blocks |
| `fern:gutenberg:blocks_register` | filter | `array $paths` (`[]`) | Block folders to register |
| `fern:gutenberg:block_categories` | filter | `array $categories` | The editor's block categories |
| `fern:gutenberg:pre_render_block` | filter | `array $data` (`[]`), `string $blockName`, `array $attributes` | Data merged into the block's data |
| `fern:gutenberg:render_block_view` | filter | `string $view`, `array $block` | The view of a block |
| `fern:gutenberg:render_block_override` | filter | `?string $html` (`null`), `string $defaultView`, `array $block` | A string replaces the view render |
| `fern:gutenberg:render_block_data` | filter | `array $data`, `array $block`, `string $view` | The view data of a block |
| `fern:gutenberg:render_block_html` | filter | `string $html`, `array $block` | The HTML of a block Fern renders |
| `fern:gutenberg:render_block:html` | filter | `string $html`, `array $block` | The HTML of every block, on WordPress' `render_block` |
| `fern:gutenberg:assets:should_queue` | filter | `bool $queue` (`true`), `string $blockName`, `array $block` | `false` leaves out the block's CSS and JS |
| `fern:gutenberg:assets:block_name` | filter | `string $name`, `array $block` | The name looked up in the build manifest |
| `fern:gutenberg:manifest_path` | filter | `string $path` (`<root>/public/assets/assets-manifest.json`) | The build manifest. Read at boot: hook it early |

### WooCommerce

See [Frontend](./frontend.md#ferndevwoo) for the cart these feed.

| Hook | Kind | Arguments | Effect |
|------|------|-----------|--------|
| `fern:woo:config` | filter | `array $config` | The store settings `Woocommerce::getConfig()` returns (currency, separators, tax and stock options…) |
| `fern:woo:texts` | filter | `array $texts` | The WooCommerce strings `Woocommerce::getTexts()` returns |
| `fern:woo:cart_meta_data` | filter | `array $meta` (`[]`) | `meta_data` of the cart |
| `fern:woo:cart_item_meta_data` | filter | `array $meta` (`[]`), `WC_Product $product`, `array $cartItem` | `meta_data` of a cart item |
| `fern:woo:cart_item_variation_meta_data` | filter | `array $meta` (`[]`), `array $variation` (from `get_available_variations()`) | `meta_data` of a variation |
| `fern:woo:should_calculate_taxes` | filter | `bool $calculate` (`true`) | `false` skips the tax calculation of the cart actions |
| `fern:woo:coupon_attempt_limit` | filter | `int $limit` (`10`) | Wrong coupon codes a WooCommerce session may try in the window; past it, `applyCoupon` answers 429. `0` turns the limit off |
| `fern:woo:coupon_attempt_window` | filter | `int $seconds` (`600`) | Length of that window |
