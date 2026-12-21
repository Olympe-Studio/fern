# core

## Fern
sig: `class Fern extends Singleton`
desc: Main framework entry point, boots app
---
## defineConfig
sig: `static defineConfig(arr $config): void`
desc: Boot framework with config, triggers events
params: config:arr:req:root key req, rendering_engine, core, theme, mailer
throws: FernConfigurationExceptions:if App class missing
ex: `Fern::defineConfig(['root'=>__DIR__,'rendering_engine'=>new Astro()])`
notes: triggers fern:core:before_boot, fern:core:after_boot, calls App::boot(); `core.routes.enable`: list of route types the site answers, among search, author_archive, tag_archive, category_archive, date_archive, feed (default `[]`: all off); a type not listed answers 404 (`_404` controller) before the main query runs (no SQL); a feed off answers the 404 page and loses its `wp_head` links (`feed_links`, `feed_links_extra`); admin lists and actions are never off; Fern 2's `core.routes.disable` is not read (dev warning with the equivalent `enable`), unknown `enable` entries -> dev warning; `core.cache_dir`: folder of generated files (routes.php, includes.php, blocks-manifest.php), default `WP_CONTENT_DIR/cache/fern/<12 hex of md5(root)>/`; `core.images.settings.jpeg_quality`: int 0-100, forces the JPEG quality of generated sizes; unset -> WordPress's (82, or its filters'); `mailer`: from_name, from_address, host, port, username, password (req unless encryption=none), encryption: unset -> STARTTLS when the server offers it | `tls` | `ssl` | `none` (clear, local SMTP like Mailpit)
---
## getVersion
sig: `static getVersion(): str`
ret: str:version string
ex: `Fern::getVersion() // "0.1.0"`
---
## isDev
sig: `static isDev(): bool`
ret: bool:true if WP_ENV=development
ex: `if(Fern::isDev()) { debug() }`
notes: result cached
---
## isNotDev
sig: `static isNotDev(): bool`
ret: bool:true if not development
---
## getRoot
sig: `static getRoot(): str`
ret: str:project root path from config
---
## passed
sig: `static passed(): bool`
ret: bool:true if router didn't handle req
---
## context
sig: `static context(): arr`
ret: arr:global app context
---

# Config
sig: `class Config extends Singleton`
desc: Config mgmt with dot notation, cached
---
## get
sig: `static get(str $key, mixed $def=null): mixed`
desc: Get config val with dot notation
params: key:str:req:dot notation key|def:mixed:opt:default val
ret: mixed:config val or def
ex: `Config::get('core.routes.enable',[])`
notes: results cached
---
## has
sig: `static has(str $key): bool`
desc: Check if config key exists
params: key:str:req:dot notation key
ret: bool
ex: `if(Config::has('mailer')) { send() }`
---
## all
sig: `static all(): arr`
ret: arr:full config
---
## toArray
sig: `static toArray(): arr`
ret: arr:alias for all()
---
## toJson
sig: `static toJson(): str`
ret: str:JSON config
---

# Context
sig: `class Context extends Singleton`
desc: Global app context for views
---
## set
sig: `static set(arr $ctx): void`
desc: Override app context. Before first get (App::boot): base the fern:core:ctx result is merged over. After: replaces built ctx, filter not rerun
params: ctx:arr:req:context data
ex: `Context::set(['site_name'=>get_bloginfo('name')])`
---
## get
sig: `static get(): arr`
desc: First call of the request builds the ctx (boot), later calls return it
ret: arr:current context
---
## boot
sig: `static boot(): void`
desc: Builds ctx once per request: set() values, then fern:core:ctx filter (receives them) merged over (array_replace). Called by first get()/Fern::context()/Views::render(); action rendering no view never runs the filter
notes: Filter runs at first read: read ctx in controllers/views, not in App::boot or init (main query not run yet)
---

# Singleton
sig: `abstract class Singleton`
desc: Base singleton pattern
---
## getInstance
sig: `static getInstance(arr ...$args): static`
desc: Get/create singleton instance
params: args:arr:opt:constructor args on first call
ret: static:singleton instance
ex: `$cache = Cache::getInstance()`
notes: protected ctor, no clone, no unserialize
