# views

## Views
sig: `class Views` (`Fern\Core\Services\Views\Views`)
desc: Template rendering facade over the `rendering_engine` of the config
---
## render
sig: `static render(str $template, arr $data=[], bool $doingBlock=false): str`
desc: Render template with data
params: template:str:req:template name|data:arr:opt:view data|doingBlock:bool:opt:Gutenberg block or shortcode render (no `fern:core:views:ctx`; Remote: block cache)
ret: str:rendered HTML
throws: InvalidArgumentException: no engine (`rendering_engine` must implement RenderingEngine) | `fern:core:views:data` returned a non-array | engine refuses the name | template missing (Vanilla) | answer outside 2xx or request failed (Remote)
order: ctx = Context::get() + `$data['ctx']` (yours wins) -> `fern:core:views:ctx` (pages only) -> `fern:core:views:data` -> engine render -> `fern:core:views:result`
ex: `Views::render('Product',['title'=>get_the_title($id)])`
---
## renderBlockLater
sig: `static renderBlockLater(str $template, arr $data, callable $then): str`
desc: Like `$then(Views::render($template,$data,true))`; inside a content with Remote parallel renders on, returns a placeholder and calls `$then(html)` after the round
---
## isSimpleName
sig: `static isSimpleName(str $name): bool`
desc: `[A-Za-z0-9_-]` segments joined by `/`
---
## boot
sig: `static boot(): void`
desc: called by defineConfig; Remote engine only: hooks `the_content` at prio 8 and 9 (openContent/closeContent) for parallel block renders

# Filters

## fern:core:views:ctx
desc: (arr $ctx): arr; page renders only (not blocks/shortcodes); receives the merged ctx, its result replaces it unless [] or null: return the array with your keys added
ex:
```php
Filters::on('fern:core:views:ctx', fn (array $ctx): array => [...$ctx, 'menu' => wp_get_nav_menu_items('primary')]);
```

## fern:core:views:data
desc: (arr $data): arr; every render, after ctx merge; must return an array (else InvalidArgumentException)
ex:
```php
Filters::on('fern:core:views:data', fn (array $data): array => [...$data, 'time' => time()]);
```

## fern:core:views:result
desc: (str $html): str; HTML of every render (pages and blocks)
ex:
```php
Filters::on('fern:core:views:result', fn (string $html): string => str_replace('{{year}}', date('Y'), $html));
```

# RenderingEngine
sig: `interface RenderingEngine` (`Fern\Core\Services\Views\RenderingEngine`)
desc: Engine contract; your own class works as `rendering_engine`
---
## render
sig: `render(str $template, arr $data=[]): str`
notes: Views::render() calls it for pages, and for blocks/shortcodes with every engine but Remote
---
## renderBlock
sig: `renderBlock(str $block, arr $data=[]): str`
notes: Fern calls it only on Remote (block cache); your code may call it
---
## boot
sig: `boot(): void`
notes: called once, before the first render of the request

# Remote engine
sig: `new Remote(['protocol'=>'http','host'=>'bun','port'=>3000,'sslverify'=>true])` (`Fern\Core\Services\Views\Engines\Remote`)
options: protocol:str:req:http|https; host:str:req; port:int|str:req; sslverify:bool:opt:true (false for a self-signed cert); missing protocol/host/port -> InvalidArgumentException in the constructor
desc: POST JSON of the data (ctx in `ctx`) to `<protocol>://<host>:<port>/<template>`, returns the body; non-2xx or WP_Error -> InvalidArgumentException
filters: `fern:core:views:engines:remote_timeout` (float, 2.5)|`fern:core:views:engines:remote_headers` (arr, `['Content-Type'=>'application/json']`)|`fern:core:views:engines:remote_cache_ttl` (int $ttl=3600 with ext object cache, else 0; str $view, arr $data; <1 = no cache; HTML not kept in process memory)|`fern:core:views:engines:remote_parallel` (bool, false)
const: `Remote::BLOCK_CACHE_TTL` = 3600
notes:
- `http` to a non-local host (local = no dot, localhost, *.localhost, *.internal, loopback/private IP) -> Logger::warning once a day
- Block cache: `Views::render($view,$data,true)` (blocks, shortcodes) kept in the persistent Cache (not in process memory), prod only, on by default only with a persistent object cache; key = view + all data sent (ctx included) + URL + headers; pages, empty answers and errors never cached
- Flush the object cache (or `fern_cache_*` transients) at deploy of a new render build, or put the build id in a header; ttl 0 for blocks whose HTML depends on more than the data sent; a per-request ctx value (timestamp) makes every block miss
- Parallel blocks (opt-in): `Filters::on('fern:core:views:engines:remote_parallel','__return_true')`. Inside `the_content` (prio 8 -> do_blocks at 9), `Blocks::renderBlock()` without override prints `<!--fern:remote:…-->` for each uncached block; right after do_blocks one `Requests::request_multiple()` round renders them, then `fern:core:views:result` + `fern:gutenberg:render_block_html` run on the HTML
- Parallel: failed block -> '' + Logger::error, others render; remote_timeout = one deadline per outermost content from its first round (reset when it closes); pre_http_request/http_api_debug/http_response still run per request; no batch route (ctx sent per block)
- Parallel: `render_block` filters, parent blocks and `the_content` callbacks hooked before Fern boot at prio <= 9 see the placeholder; shortcodes, overrides, blocks outside the content render right away

# Vanilla engine
sig: `new Vanilla(['path'=>__DIR__.'/views','blocks_path'=>__DIR__.'/views/blocks'])` (`Fern\Core\Services\Views\Engines\Vanilla`)
options: path:str:req:views folder, must exist (first render throws InvalidArgumentException otherwise)|blocks_path:str:req by the constructor, read only by `Vanilla::renderBlock()`; Fern renders block and shortcode views with render() from `path` (`blocks/Hero` -> `views/blocks/Hero.php`)
desc: includes the PHP file inside an output buffer; each data key becomes a variable (`$title`, `$ctx`); missing file -> InvalidArgumentException `Template not found…`
ex:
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

# Template Resolution
- `'HomePage'` -> Vanilla `<path>/HomePage.php` | Remote `POST <url>/HomePage`
- `'Admin/Settings'` -> Vanilla `<path>/Admin/Settings.php` | Remote `POST <url>/Admin/Settings`
- Name format: `[A-Za-z0-9_-]` segments joined by `/`; check with `Views::isSimpleName($name)`
- Remote engine: other names -> InvalidArgumentException
- Vanilla engine: trailing `.php` ok; absolute name, `..`, or file resolved outside its folder -> InvalidArgumentException
- Gutenberg block whose view name breaks the format (trailing `.php` aside): not rendered, warning logged
- Remote: what the service does with the path is up to it (an Astro server maps it to `src/pages/<name>.astro`)

# Context
- Views merge Context::get() into $data['ctx']; first render builds it: Context::set() values, then fern:core:ctx merged over; then the render's own `ctx` arg, then fern:core:views:ctx
- Remote/Astro: `Astro.props.ctx`; Vanilla: `$ctx`

# Nonces in Views
```php
Views::render('Page', ['nonces' => ['form' => wp_create_nonce('form')]]);
```
```astro
const { nonces } = Astro.props;
// nonces.form available
```
