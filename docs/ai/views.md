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
sig: `new Remote(['protocol'=>'http','host'=>'bun','port'=>3000,'sslverify'=>false])`
desc: POST JSON data to `<protocol>://<host>:<port>/<template>`, returns the HTML; non-2xx -> InvalidArgumentException
filters: `fern:core:views:engines:remote_timeout` (float, 2.5)|`fern:core:views:engines:remote_headers` (arr)|`fern:core:views:engines:remote_cache_ttl` (int $ttl=3600, str $view, arr $data; 0 = no cache)
notes:
- Block cache: `Views::render($view,$data,true)` (blocks, shortcodes) kept in the persistent Cache, prod only; key = view + all data sent (ctx included) + URL + headers; pages, empty answers and errors never cached
- Flush the object cache at deploy of a new render build, or put the build id in a header; ttl 0 for blocks whose HTML depends on more than the data sent; a per-request ctx value (timestamp) makes every block miss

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
