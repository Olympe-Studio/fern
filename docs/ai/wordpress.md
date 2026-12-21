# wordpress

## Events
sig: `class Events extends Hooks`
desc: WP actions wrapper
---
## on
sig: `static on(str|arr $event, callable $cb, int $pri=10, int $args=-1): void`
desc: Register event handler
params: event:str|arr:req:event name(s)|cb:callable:req|pri:int:opt:10|args:int:opt:auto
ex: `Events::on('init',fn()=>register_post_type('product',[]))`
---
## trigger
sig: `static trigger(str $name, mixed ...$args): void`
desc: Fire event
ex: `Events::trigger('my_plugin:order_created',$orderId)`
---
## renderToString
sig: `static renderToString(str $name, arr $args=[]): str`
desc: Trigger and capture output
ret: str:captured output
---
## removeHandlers
sig: `static removeHandlers(str|arr $event): void`
desc: Remove all handlers
---

## Filters
sig: `class Filters extends Hooks`
desc: WP filters wrapper
---
## on
sig: `static on(str|arr $filter, callable $cb, int $pri=10, int $args=-1): void`
desc: Register filter
ex: `Filters::on('the_content',fn($c)=>$c.'<p>Thanks!</p>')`
---
## apply
sig: `static apply(str $filter, mixed $val, mixed ...$args): mixed`
desc: Apply filter
ex: `$price=Filters::apply('format_price',$rawPrice,$currency)`
---
## removeHandlers
sig: `static removeHandlers(str|arr $filter): void`
---

# Fern Hooks

## Events
- `fern:core:before_boot` - before init
- `fern:core:after_boot` - after init
- `fern:core:config:after_boot` - after config
- `fern:core:reply:has_been_sent` - after response written, before the connection closes

## Filters
- `fern:core:config` - modify config
- `fern:core:ctx` - modify context; once, at first read (get/render), receives set() values, result merged over
- `fern:core:views:ctx` - view context
- `fern:core:views:data` - view data
- `fern:core:views:result` - rendered HTML
- `fern:core:router:resolve_id` - modify page ID
- `fern:core:controller_resolve` - modify handle
- `fern:core:action:can_run` - gate actions
- `fern:core:action:light_main_query` - (bool $light, WP_Query $query) return false to keep found rows + meta/term priming of the main query on action requests
- `fern:core:reply:headers` - modify headers
- `fern:core:reply:will_be_send` - modify body
- `fern:core:reply:finish_request` - (bool $finish, Reply $reply) default true: send()/redirect() close the connection before the shutdown hooks (fastcgi/litespeed_finish_request); return false to keep it open for a hook that prints on shutdown (Query Monitor panel)
- `fern:core:file:disallowed_upload_extensions` - block exts
- `fern:core:file:allowed_mime_types` - allow mimes

# Models

## PostTypeModel
sig: `abstract class PostTypeModel` + `static getPostType(): str`
desc: post type helpers. Finders bounded: `DEFAULT_LIMIT`=100 (redeclare const to change; `['posts_per_page'=>-1]` for all), no_found_rows, ignore_sticky_posts, no term priming unless `prime`; last arg = WP_Query args overriding the finder's
- `latest(int $limit=10, arr $args=[])`
- `findByIds(arr $ids, arr $args=[]): WP_Post[]` - limit count($ids), order of ids
- `findByAuthor(int $authorId, ?int $limit=null, arr $args=[])`
- `findByDateRange(str $after, str $before, arr $args=[])`
- `search(str $s, arr $extraArgs=[])`
- `findByStatus(str $status, arr $args=[])`
- `ids(arr $args=[]): int[]`
- `query(arr $args=[]): WP_Query` - WP defaults (option posts_per_page, found_posts) for paginated lists
prime: `['prime'=>['thumbnails','terms','authors']]` in any finder or query(): batch-load for all posts (fixed query count); unknown name throws InvalidArgumentException
ex: `Article::latest(12,['prime'=>['thumbnails','terms','authors']])`
---
## TaxonomyModel
sig: `abstract class TaxonomyModel` + `static getTaxonomy(): str`
- `query(arr $args=[]): WP_Term_Query` - at most DEFAULT_LIMIT (100) terms, `['number'=>0]` for all
- `getForPost(int $postId)` - get_the_terms
- `getForPosts(arr $postIds): array<int, WP_Term[]>` - terms of many posts at once (fixed query count), [] when none
- `getAncestors(int $termId): WP_Term[]` - parent to root, ≤2 queries whatever the depth
---

# Common Patterns

## Post Types
```php
Events::on('init',fn()=>register_post_type('product',['public'=>true,'has_archive'=>true]));
```

## Scripts
```php
Events::on('wp_enqueue_scripts',fn()=>wp_enqueue_style('main',get_template_directory_uri().'/style.css'));
```

## REST
`use Fern\Core\Services\REST\API;` get|post|put|delete|patch(str $path, callable $cb(Request):Reply, callable $permission). Permission required: callback(WP_REST_Request):bool|WP_Error, or `API::public()` for an open route. Missing: dev throws InvalidArgumentException at declaration, prod answers 401.
```php
API::get('/products',fn(Request $r)=>new Reply(200,ProductAPI::list()),API::public());
API::put('/products/price',[ProductAPI::class,'setPrice'],fn(WP_REST_Request $r)=>current_user_can('manage_woocommerce'));
```

## Admin
```php
Events::on('admin_menu',fn()=>add_menu_page('Settings','Settings','manage_options','settings',[Page::class,'render']));
```
