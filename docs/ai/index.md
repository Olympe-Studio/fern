# fern-framework

Fern 3 (`fern/core`, namespace `Fern\Core\` -> `src/`). Notation in these pages: `str`/`arr`/`ret` are shorthand in signature lines, not PHP; PHP code blocks are real PHP.

## Quick Reference

### Core
- `Fern::defineConfig(array $config): void` - boot; `root` required (folder holding `App/`), then `App\App::boot()`
- `Config::get(string $key, mixed $default=null): mixed` - dot notation (`'core.routes.enable'`)
- `Context::set(array $ctx)` / `Context::get(): array` - global view context, built at first read
- `Fern::isDev(): bool` - `WP_ENV === 'development'`

### Controllers
- `class XController extends Singleton implements Controller` (`Fern\Core\Factory\Singleton`, `Fern\Core\Services\Controller\Controller`); not extending `Singleton` -> scan error
- `public static string $handle` = page ID (`'42'`) | post type | taxonomy | `archive_<post type|taxonomy>` | `_default` | `_404`
- `public function handle(Request $request): Reply`
- files in `<root>/App/Controllers/` (subfolders ok), namespace `App\Controllers\...`, one class per file named like the file
- admin page: `use AdminController;` + `configure(): array` (page_title, menu_title required); `$handle` = menu slug

### Actions
- public non-static method marked `#[Action]`: `public function name(Request $request): Reply`; without `#[Action]` -> 404
- args: `$request->getAction()->get('key', $default)`; the browser POSTs to the URL of the page it is on
- `#[Nonce('name')]` - checks `args._nonce` (3rd arg of `callAction()`), refusal 403
- `#[RequireCapabilities(['cap'])]` - every listed capability required, refusal 403
- `#[CacheReply(ttl: 3600, key: null, varyBy: [], sharedByGuests: false)]` - 2xx only; per logged-in user; guests need `varyBy` or `sharedByGuests: true`
- all in `Fern\Core\Services\Actions\Attributes\`; name clash with `Fern\Core\Services\Actions\Action` (the request's action): alias one

### HTTP
- `Request::getCurrent(): Request`
- `$request->getUrlParam(string $key): mixed` - one arg, null when absent: `$request->getUrlParam('page') ?? 1`
- `$request->getCurrentId(): int` - queried post/term ID, -1 when none
- `new Reply(int $status=200, mixed $body='', ?string $contentType=null, array $headers=[])` - array body -> JSON, string -> text/html
- `$reply->getStatus(): int` (no `getCode()`), `->setHeader(k,v)`, `->send()`, `(new Reply(301))->redirect('/new/')`

### Views
- `Views::render(string $template, array $data=[], bool $doingBlock=false): string`; context merged into `$data['ctx']`
- engines: `new Remote(['protocol'=>'http','host'=>'bun','port'=>3000])`, `new Vanilla(['path'=>..., 'blocks_path'=>...])`; config key `rendering_engine`

### Hooks
- `Events::on(string|array $name, callable $cb, int $priority=10, int $acceptedArgs=-1)` - add_action; -1 = count the callback's params
- `Events::trigger(string $name, mixed ...$args)` - do_action
- `Filters::on(...)` same args - add_filter
- `Filters::apply(string $name, mixed $value, mixed ...$args): mixed` - apply_filters

### Services (see services.md)
- `Model::latest(int $limit=10, array $args=[])` / `findByIds()` / `ids()` / `query()` - `PostTypeModel` finders bounded by `DEFAULT_LIMIT` (100), `['prime'=>['thumbnails','terms','authors']]`
- `Tax::getForPosts(array $postIds)` / `Tax::getAncestors(int $termId)` - `TaxonomyModel`
- `API::get|post|put|delete|patch(string $path, callable $cb, ?callable $permission=null)`; `API::public()` for an open route
- `Scheduler::schedule(string $taskName, string $interval, $callback, array $args=[], int $startAt=-1)`
- `Pagination::getCurrentPagination(int $range=2, ?int $postsPerPage=null, ?int $totalPages=null): array`
- `Mail::send($to, string $subject, string $view, array $data=[], array $headers=[], array $attachments=[]): bool`
- `Logger::error|warning|info|debug(string|Stringable $message, mixed ...$context)` - prod writes warning+error unless `core.logger.level`

### Cache
- `Cache::set(string $key, mixed $value, bool $persist=false, int $expiration=14400): void`
- `Cache::get(string $key): mixed` - null when missing
- `Cache::delete(string $key): void` / `Cache::flush(): void`
- `Cache::useMemo(callable $cb, array $deps=[], int $expiration=14400, bool $persist=false): mixed` - returns a `\Closure`: call it

### JSON
- `JSON::encode(mixed $data, ?int $flags=null): string|false` - default flags throw `JsonException`
- `JSON::decode(string $json, bool $associative=false): mixed` - null on invalid
- `JSON::validate(string $json): bool`

### Testing
- `FernTest::callAction(Ctrl::class, TestRequest::action($name, $args, $nonce))` - action through the router, Reply not sent
- `FernTest::render(Ctrl::class, TestRequest::page($url, $id))` - calls handle()
- `FernTest::fakeViews()` - FakeEngine records renders
- `FernTest::reset()` - before each test (keeps Config)

### Frontend (@ferndev/core)
- `callAction(action, args?, nonce?, opts?): Promise<ActionResult>` - never throws; narrow on `result.status`
- `defineAction(action)`, `isOk(r)`, `isErr(r)`

### Frontend (@ferndev/woo)
- needs `use WooCartActions;` in the page's controller
- `initializeCart()`, `addToCart({productId, quantity?})`, `updateQuantity(cartItemKey, quantity)`, `removeFromCart(cartItemKey)`, `applyCoupon(code)`
- stores `$cart`, `$cartIsLoading`, `$cartTotal`...; `formatPrice(price: number)` after `initializeCart()`

### CLI
- `wp fern:controller create <name> <handle> [--subdir=<subdir>] [--create-page] [--light]`
- `wp fern:routes` - handle, type, controller, actions; warns about wiring mistakes
- `wp fern:cache:warm` - write routes cache + includes.php (deploy, before PHP-FPM restart)
- `wp fern:cache:clear` - delete the generated files

## Files
- [core.md](./core.md) - Fern, Config, Context, Singleton
- [controllers.md](./controllers.md) - Controller, AdminController, actions, attributes
- [views.md](./views.md) - Views, RenderingEngine, Remote, Vanilla
- [http.md](./http.md) - Request, Reply, Action, File
- [frontend.md](./frontend.md) - @ferndev/core, @ferndev/woo, action protocol, WooCartActions
- [services.md](./services.md) - Models, REST API, Scheduler, Pagination, Mail, Mailer, Logger
- [theme.md](./theme.md) - Gutenberg config, Blocks, Shortcode, SEO, I18N, Images
- [utilities.md](./utilities.md) - Cache, JSON, Types
- [wordpress.md](./wordpress.md) - Events, Filters, fern:core:* hooks, WordPress config keys
- [cli.md](./cli.md) - WP-CLI commands
- [testing.md](./testing.md) - TestRequest, FernTest, FakeEngine
- [../humans/reference.md](../humans/reference.md) - every config key and every `fern:*` hook
