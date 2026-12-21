# wordpress

## Events
sig: `class Events extends Hooks` (`Fern\Core\Wordpress\Events`)
desc: WP actions wrapper
---
## on
sig: `static on(str|arr $eventName, callable $callback, int $priority=10, int $acceptedArgs=-1): void`
desc: add_action for each name; alias `addHandlers()`
params: eventName:str|arr:req:one name or a list|callback:callable:req|priority:int:opt:10|acceptedArgs:int:opt:-1 = number of the callback's parameters (reflection)
ex: `Events::on('init',fn()=>register_post_type('product',['public'=>true]))`
---
## trigger
sig: `static trigger(str $name, mixed ...$args): void`
desc: do_action
ex: `Events::trigger('shop:order_created',$orderId)`
---
## renderToString
sig: `static renderToString(str $name, arr $args=[]): str`
desc: trigger() inside an output buffer
ret: str:what the callbacks printed
---
## removeHandlers
sig: `static removeHandlers(str|arr $eventName): void`
desc: remove_all_actions for each name
---

## Filters
sig: `class Filters extends Hooks` (`Fern\Core\Wordpress\Filters`)
desc: WP filters wrapper
---
## on
sig: `static on(str|arr $eventName, callable $callback, int $priority=10, int $acceptedArgs=-1): void`
desc: add_filter for each name; alias `add()`; acceptedArgs -1 as Events::on
ex: `Filters::on('the_content',fn(string $c):string=>$c.'<p>Thanks!</p>')`
---
## apply
sig: `static apply(str $filter, mixed $startingValue, mixed ...$args): mixed`
desc: apply_filters
ex: `$price=Filters::apply('shop:format_price',$rawPrice,$currency)`
---
## removeHandlers
sig: `static removeHandlers(str|arr $filterName): void`
desc: remove_all_filters for each name
---

# Fern Hooks (fern:core:*)
full list of every `fern:*` hook and config key: [../humans/reference.md](../humans/reference.md). Gutenberg (`fern:gutenberg:*`) and shortcode (`fern:core:shortcode:*`) hooks: theme.md; WooCommerce (`fern:woo:*`): frontend.md; mail (`fern:core:mail:*`): services.md

## Events
- `fern:core:before_boot` - () first thing in defineConfig, config not loaded yet
- `fern:core:config:after_boot` - (Config $config) config stored, services not booted
- `fern:core:after_boot` - () services booted, before App::boot()
- `fern:core:reply:has_been_sent` - (Reply $reply) Reply::send(), after the body, before the connection closes (what a listener prints still reaches the client)

## Filters
- `fern:core:config` - (arr $config): arr; inside defineConfig: hook it before (functions.php, plugin); non-array -> FernConfigurationExceptions
- `fern:core:ctx` - (arr $ctx): arr; once, at first read (Context::get/Fern::context/Views::render), receives set() values, result merged over
- `fern:core:views:ctx` / `fern:core:views:data` / `fern:core:views:result` - views.md
- `fern:core:views:engines:remote_timeout`, `fern:core:views:engines:remote_headers`, `fern:core:views:engines:remote_cache_ttl`, `fern:core:views:engines:remote_parallel` - views.md (Remote engine)
- `fern:core:router:resolve_id` - (int $id, Request $request): int|null; queried ID before the ID lookup (translations -> default-language ID); null -> resolve by post type/taxonomy; negative or non-numeric -> RouterException
- `fern:core:router:get_archive_page_id` - (int $id, ?str $type): int; page an archive is shown on (posts page, Woo shop/cart/checkout/account; -1 none)
- `fern:core:controller_resolve` - (str $handle, str $type): str; every handle before lookup ($type `view` or `admin`)
- `fern:core:action:can_run` - (bool $canRun, Action $action, object $controller): bool; false -> 404 refused_by_filter
- `fern:core:action:light_main_query` - (bool $light, WP_Query $query): bool; false keeps found rows + meta/term priming of the main query on action requests
- `fern:core:controller:attribute_handlers` - (arr $handlers): arr; attribute class => handler (controllers.md)
- `fern:core:http:request:queried_object_id` - (int $id): int; Request::getCurrentId()/getId() when an ID was found
- `fern:core:reply:headers` - (Reply $reply): Reply; Reply::send() only, before headers go out. Change the reply in place AND return it: the next callback receives what yours returns (a `: void` callback hands null on); final value ignored
- `fern:core:reply:will_be_send` - (mixed $body, Reply $reply): mixed; JSON reply: array, encoded after; else cast to string
- `fern:core:reply:finish_request` - (bool $finish=false, Reply $reply): bool; true: send() of a page closes the connection before the shutdown hooks (fastcgi/litespeed_finish_request), their output, cookies and headers are lost (WooCommerce sets cart cookies and saves its session on shutdown). Never for an action reply or redirect()
- `fern:core:file:disallowed_upload_extensions` - (arr $extensions): arr
- `fern:core:file:allowed_mime_types` - (arr $types): arr; File::upload()

ex:
```php
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Wordpress\Filters;

Filters::on('fern:core:reply:headers', function (Reply $reply): Reply {
    $reply->setHeader('X-Frame-Options', 'SAMEORIGIN');

    return $reply;
});
```

# WordPress config
read by `Wordpress::boot()` in defineConfig (not under WP-CLI):
- `core.excerpt` - `['length'=>int,'more'=>str]` -> excerpt_length / excerpt_more filters
- `core.upload_mimes` - `['ext'=>'mime/type', 'ext2'=>false]`: add or (false) remove on upload_mimes
- `core.dashboard_widgets.disable` - `['widget_id'=>true|'side'|false]`: remove_meta_box on wp_dashboard_setup (true = context normal)
- `core.admin_menu.disable` - `['tags'|'comments'|'pages'|'posts'|'dashboard'|'media' => true]`: remove_menu_page on admin_init (prio 20); other keys ignored
- `core.admin_toolbar.disable` - `['node_id'=>true]`: remove_node on admin_bar_menu (prio 999)
notes: the last three only on GET requests that are not AJAX or cron
ex: `'core'=>['excerpt'=>['length'=>30,'more'=>'…'],'admin_menu'=>['disable'=>['comments'=>true]]]`

# Models, REST
PostTypeModel, TaxonomyModel, API (REST routes): see [services.md](./services.md)

# Common Patterns

## Post Types
```php
Events::on('init', fn () => register_post_type('product', ['public' => true, 'has_archive' => true]));
```

## Scripts
```php
Events::on('wp_enqueue_scripts', fn () => wp_enqueue_style('main', get_theme_file_uri('style.css')));
```

## Admin pages
Use a controller with `use AdminController;` (controllers.md), not add_menu_page() by hand

## Where to hook
App/_*.php files (included before App::boot()) or App::boot(): runs on every request, before `init`
