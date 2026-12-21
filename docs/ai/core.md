# core

## Fern
sig: `class Fern extends Singleton` (`Fern\Core\Fern`)
desc: Framework entry point, boots the app
---
## defineConfig
sig: `static defineConfig(arr $config): void`
desc: Boot order: event `fern:core:before_boot` -> filter `fern:core:config` (arr) -> config stored -> event `fern:core:config:after_boot` (Config) -> services (I18N, Views, App/_*.php files, Cache; under WP-CLI the fern:* commands, else Mailer, WordPress, Images, Gutenberg, Router on template_include) -> theme support + menus hooked on after_setup_theme -> event `fern:core:after_boot` -> `\App\App::boot()`
params: config:arr:req:keys below
throws: FernConfigurationExceptions:no `root` | `fern:core:config` returned a non-array | class `App\App` with static `boot()` not found
ex: `Fern::defineConfig(['root'=>__DIR__,'rendering_engine'=>new Remote(['protocol'=>'http','host'=>'bun','port'=>3000])])`
config keys:
- `root` (req): folder holding `App/` (App/App.php, App/Controllers/, App/_*.php)
- `rendering_engine`: `Remote` | `Vanilla` | own `RenderingEngine` (views.md)
- `core.routes.enable`: list of route types the site answers among `search`, `author_archive`, `tag_archive`, `category_archive`, `date_archive`, `feed`; default `[]` (all off); a type not listed answers 404 (`_404` controller) before the main query (no SQL on posts); a feed off also loses its `wp_head` links (`feed_links`, `feed_links_extra`); admin lists and actions never off; attachment pages always 404; unknown entry -> dev warning. Fern 2's `core.routes.disable` is not read (dev warning gives the `enable` list that replaces it)
- `core.cache_dir`: folder of generated files (routes.php, includes.php, blocks-manifest.php); default `WP_CONTENT_DIR/cache/fern/<first 12 hex of md5(root)>/`, created when missing
- `core.logger.level`: debug|info|warning|error (services.md#logger)
- `core.images`: `settings.jpeg_quality` int 0-100 (unset -> WordPress's 82 or its filters'), `settings.custom_sizes` (theme.md#images)
- `core.excerpt`, `core.upload_mimes`, `core.dashboard_widgets`, `core.admin_menu`, `core.admin_toolbar` (wordpress.md#wordpress-config)
- `theme.support` (feature => true | args, false skipped), `theme.menus` (location => label), `theme.gutenberg` (theme.md)
- `mailer`: SMTP (services.md#mailer); `i18n` (theme.md#i18n)
- own keys allowed: `Config::get('app.api.key')`
notes: hook `fern:core:config` before calling defineConfig (functions.php or a plugin), not in App::boot()
---
## getVersion
sig: `static getVersion(): str`
ret: str:`Fern::VERSION`
---
## isDev
sig: `static isDev(): bool`
ret: bool:true if `WP_ENV === 'development'`
notes: result cached for the request
---
## isNotDev
sig: `static isNotDev(): bool`
ret: bool:`!isDev()`
---
## getRoot
sig: `static getRoot(): str`
ret: str:`root` from config
---
## passed
sig: `static passed(): bool`
ret: bool:true once the router, on template_include, left the request to WordPress (main query found nothing); false before it ran (REST, admin-ajax and cron never reach it)
---
## context
sig: `static context(): arr`
ret: arr:same as Context::get()
---

# Config
sig: `class Config extends Singleton` (`Fern\Core\Config`)
desc: Config with dot notation, lookups cached
---
## get
sig: `static get(str $key, mixed $default=null): mixed`
params: key:str:req:dot notation|default:mixed:opt
ret: mixed:value, or $default if any segment is missing
ex: `Config::get('core.routes.enable',[])`
---
## has
sig: `static has(str $key): bool`
ex: `if(Config::has('mailer')) { ... }`
---
## all / toArray
sig: `static all(): arr` `static toArray(): arr`
ret: arr:whole config (toArray = all)
---
## toJson
sig: `static toJson(): str`
ret: str:JSON of the config, '' if encoding fails
---
## setConfig
sig: `setConfig(arr $config): void` (instance)
desc: replace the config, clear lookup cache; tests: `Config::getInstance()->setConfig([...])`
---
## boot
sig: `static boot(arr $config): void`
desc: called by defineConfig; throws FernConfigurationExceptions without `root`
---

# Context
sig: `class Context extends Singleton` (`Fern\Core\Context`)
desc: Global context, merged into every view's `ctx`
---
## set
sig: `static set(arr $ctx): void`
desc: Replace the context. Before first read (App::boot): base the `fern:core:ctx` result is merged over. After: replaces the built ctx, filter not rerun
ex: `Context::set(['site_name'=>get_bloginfo('name')])`
notes: keep values JSON-serializable (Remote engine sends ctx with each render)
---
## get
sig: `static get(): arr`
desc: First call of the request builds the ctx (boot()), later calls return it
---
## boot
sig: `static boot(): void`
desc: Once per request: set() values, then filter `fern:core:ctx` (receives them), result merged over (array_replace; non-array result ignored). Called by first get()/Fern::context()/Views::render(); an action rendering no view never runs the filter
notes: read ctx in controllers/views, not in App::boot or on init (main query not run yet)
---

# Singleton
sig: `abstract class Singleton` (`Fern\Core\Factory\Singleton`)
desc: One instance per class; base of controllers and services
---
## getInstance
sig: `static getInstance(arr ...$args): static`
desc: Get/create the instance of the called class
params: args:arr:opt:constructor args, each one an array, used on first call only
ex: `$cache = Cache::getInstance()`
---
## flushInstances
sig: `static flushInstances(): void`
desc: Forget every instance of every class (tests; FernTest::reset() keeps Config)
notes: constructor protected (no `new`), `__clone()` private, `__wakeup()` final and empty
