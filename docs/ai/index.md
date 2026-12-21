# fern-framework

## Quick Reference

### Core
- `Fern::defineConfig(arr)` - boot framework
- `Config::get(str,def)` - get config with dot notation
- `Context::set(arr)` / `Context::get()` - global state

### HTTP
- `Request::getCurrent()` - get current req
- `$req->getAction()` - get Action obj
- `$req->getUrlParam(key,def)` - query params
- `new Reply(status,body)` - create response
- `$reply->send()` - send and exit

### Controllers
- Extend `ViewController implements Controller`
- Static `$handle` = page ID | post type | taxonomy | `archive_*` | `_default` | `_404`
- `handle(Request):Reply` - main handler
- Public methods marked `#[Action]` = actions

### Attributes
- `#[Action]` - marks a public method as an action
- `#[Nonce('name')]` - validate nonce
- `#[RequireCapabilities(['cap'])]` - check caps
- `#[CacheReply(ttl:3600)]` - cache response (per logged-in user; guests need `varyBy` or `sharedByGuests:true`)

### Testing
- `FernTest::callAction(Ctrl::class, TestRequest::action(name,args,nonce))` - run an action like the browser, get its Reply (not sent)
- `FernTest::render(Ctrl::class, TestRequest::page(url,id))` - call handle()
- `FernTest::fakeViews()` - FakeEngine records renders
- `FernTest::reset()` - between tests (keeps Config)

### Views
- `Views::render('Template',arr)` - render with data
- Context auto-merged into `$data['ctx']`

### Hooks
- `Events::on(name,cb)` - add action
- `Events::trigger(name,...args)` - fire action
- `Filters::on(name,cb)` - add filter
- `Filters::apply(name,val,...args)` - apply filter

### Models
- `Model::latest(n,args)` / `findByIds(ids,args)` / `ids(args)` - bounded finders (DEFAULT_LIMIT 100), args = WP_Query
- `['prime'=>['thumbnails','terms','authors']]` - batch-load for a list
- `Tax::getForPosts(ids)` / `Tax::getAncestors(id)` - terms of many posts / a term's ancestors at once

### Cache
- `Cache::set(key,val,persist,ttl)` - store
- `Cache::get(key)` - retrieve
- `Cache::delete(key)` - remove one entry
- `Cache::useMemo(fn,deps,ttl)` - memoize

### JSON
- `JSON::encode(data)` - to JSON
- `JSON::decode(str,assoc)` - from JSON
- `JSON::validate(str)` - check valid

### Frontend (@ferndev/core)
- `callAction(action,args,nonce)` - call PHP action

### Frontend (@ferndev/woo)
- `initializeCart()` - init on load
- `addToCart({productId,quantity})` - add item
- `updateQuantity(key,qty)` - update qty
- `removeFromCart(key)` - remove item
- `$cart` - reactive cart store
- `formatPrice(num)` - format with config

### CLI
- `wp fern:controller create <name> <handle>` - generate controller
  - `--subdir=X` - subdirectory
  - `--create-page` - create WP page
  - `--light` - minimal template
- `wp fern:routes` - list handle -> controller -> actions, warn about wiring mistakes
- `wp fern:cache:warm` - write routes cache + includes.php (run at deploy, before PHP-FPM restart)
- `wp fern:cache:clear` - delete them

## Files
- [core.md](./core.md) - Fern,Config,Context,Singleton
- [http.md](./http.md) - Request,Reply,Action,File
- [controllers.md](./controllers.md) - Controller,Attributes
- [views.md](./views.md) - Views,RenderingEngine
- [wordpress.md](./wordpress.md) - Events,Filters,Hooks,Models,REST
- [utilities.md](./utilities.md) - Cache,JSON
- [frontend.md](./frontend.md) - @ferndev/core,@ferndev/woo
- [cli.md](./cli.md) - WP-CLI commands
- [testing.md](./testing.md) - TestRequest,FernTest,FakeEngine
