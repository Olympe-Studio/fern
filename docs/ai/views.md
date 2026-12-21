# views

## Views
sig: `class Views`
desc: Template rendering facade
---
## render
sig: `static render(str $template, arr $data=[], bool $doingBlock=false): str`
desc: Render template with data
params: template:str:req:template name|data:arr:opt:view data|doingBlock:bool:opt:block context
ret: str:rendered HTML
throws: InvalidArgumentException:if data not arr or engine refuses the name
ex: `Views::render('Product',['title'=>$post->title()])`
notes: Auto-merges Context, applies filters

# Filters

## fern:core:views:ctx
desc: Inject global context
ex:
```php
Filters::on('fern:core:views:ctx',fn($ctx)=>[...$ctx,'menu'=>wp_get_nav_menu_items('primary')]);
```

## fern:core:views:data
desc: Modify view data
ex:
```php
Filters::on('fern:core:views:data',fn($data)=>[...$data,'time'=>time()]);
```

## fern:core:views:result
desc: Modify rendered HTML
ex:
```php
Filters::on('fern:core:views:result',fn($html)=>minify($html));
```

# RenderingEngine
sig: `interface RenderingEngine`
desc: Engine contract
---
## render
sig: `render(str $template, arr $data=[]): str`
---
## renderBlock
sig: `renderBlock(str $block, arr $data=[]): str`
---
## boot
sig: `boot(): void`

# Remote engine
sig: `new Remote(['protocol'=>'http','host'=>'bun','port'=>3000,'sslverify'=>true])`
desc: POST JSON data to `<protocol>://<host>:<port>/<template>`, returns the HTML; non-2xx -> InvalidArgumentException
filters: `fern:core:views:engines:remote_timeout` (float, 2.5)|`fern:core:views:engines:remote_headers` (arr)|`fern:core:views:engines:remote_cache_ttl` (int $ttl=3600, str $view, arr $data; 0 = no cache)|`fern:core:views:engines:remote_parallel` (bool, false)
notes:
- `sslverify` default true (https cert checked; false for self-signed). `http` to a non-local host (local = no dot, localhost, *.localhost, *.internal, loopback/private IP) -> Logger::warning once a day
- Block cache: `Views::render($view,$data,true)` (blocks, shortcodes) kept in the persistent Cache, prod only; key = view + all data sent (ctx included) + URL + headers; pages, empty answers and errors never cached
- Flush the object cache at deploy of a new render build, or put the build id in a header; ttl 0 for blocks whose HTML depends on more than the data sent; a per-request ctx value (timestamp) makes every block miss
- Parallel blocks (opt-in): `Filters::on('fern:core:views:engines:remote_parallel','__return_true')`. Inside `the_content` (prio 8 -> do_blocks at 9), `Blocks::renderBlock()` without override prints `<!--fern:remote:…-->` for each uncached block; right after do_blocks one `Requests::request_multiple()` round renders them, then `fern:core:views:result` + `fern:gutenberg:render_block_html` run on the HTML
- Parallel: failed block -> '' + Logger::error, others render; remote_timeout = one deadline per outermost content from its first round (reset when it closes); pre_http_request/http_api_debug/http_response still run per request; no batch route (ctx sent per block)
- Parallel: `render_block` filters, parent blocks and `the_content` callbacks hooked before Fern boot at prio <= 9 see the placeholder; shortcodes, overrides, blocks outside the content render right away
- `Views::renderBlockLater(str $view, arr $data, callable $then): str` -> placeholder or `$then(html)`; `Views::boot()` hooks the_content (Remote engine only)

# Template Resolution
- `'HomePage'` -> `resources/src/pages/HomePage.astro`
- `'Admin/Settings'` -> `resources/src/pages/Admin/Settings.astro`
- Name format: `[A-Za-z0-9_-]` segments joined by `/`; check with `Views::isSimpleName($name)`
- Remote engine: other names -> InvalidArgumentException
- Vanilla engine: trailing `.php` ok; absolute name, `..`, or file resolved outside its folder -> InvalidArgumentException
- Gutenberg block whose view name breaks the format: not rendered, warning logged

# Context
- Views auto-merge Context::get() into $data['ctx']; first render builds it: Context::set() values, then fern:core:ctx merged over; then render ctx arg, then fern:core:views:ctx
- Access via `Astro.props.ctx`

# Nonces in Views
```php
Views::render('Page',['nonces'=>['form'=>wp_create_nonce('form')]]);
```
```astro
const { nonces } = Astro.props;
// nonces.form available
```
