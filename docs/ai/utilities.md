# utilities

## Cache
sig: `class Cache extends Singleton`
desc: Two-level cache: in-memory + persistent, one entry per key (ext object cache: group `fern-cache`, no db write; else transient `fern_cache_<md5 key>` with expiration, not autoloaded). Read/write touch only that entry; nothing loaded at boot
const: DEFAULT_EXPIRATION=14400 (4hr)|GROUP='fern-cache'|TRANSIENT_PREFIX='fern_cache_'|PERSISTENT_CACHE_OPTION='fern:core:persistent_cache' (Fern 2.x option, deleted at boot)
---
## get
sig: `static get(str $key): mixed`
ret: mixed|null:cached val or null if expired
notes: miss in memory → reads the persistent entry (1 object cache get or 1 transient), then keeps it in memory
---
## set
sig: `static set(str $key, mixed $val, bool $persist=false, int $exp=14400): void`
params: key:str:req|val:mixed:req|persist:bool:opt:write its persistent entry now|exp:int:opt:ttl secs, <1 = memory only
ex: `Cache::set('data',$val,true,3600)`
---
## delete
sig: `static delete(str $key): void`
desc: Remove one entry from memory and persistent storage
ex: `add_action('save_post_product',fn()=>Cache::delete('products:all'))`
---
## useMemo
sig: `static useMemo(callable $cb, arr $deps=[], int $exp=14400, bool $persist=false): callable`
desc: Memoize fn based on deps
params: cb:callable:req|deps:arr:opt:invalidation deps|exp:int:opt|persist:bool:opt
ret: callable:memoized fn
throws: InvalidArgumentException:if deps not serializable
notes: key = closure file + start/end lines + class it runs for (trait/parent: one entry per class) + deps, no file read; 2 closures on one line share a key (vary deps); persisted key also has the file mtime (edit -> recompute). persisted memo found again only if deps are identical next request; never use `wp_cache_get_last_changed()` as dep (changes every request without ext object cache). A null result is memoized too
ex:
```php
$getStats=Cache::useMemo(fn()=>$this->calcStats(),[$userId,$range],1800);
$stats=$getStats();
```
---
## flush
sig: `static flush(): void`
desc: Clear memory + every persistent entry: ext object cache → `wp_cache_flush_group('fern-cache')` (whole `wp_cache_flush()` if group flush unsupported); else DELETE of `fern_cache_*` transients (1 query). Includes #[CacheReply] entries
---

## JSON
sig: `final class JSON`
desc: Safe JSON utils
---
## encode
sig: `static encode(mixed $data, ?int $flags=null): str|false`
ret: str:JSON string
notes: def flags: UNESCAPED_UNICODE|UNESCAPED_SLASHES|THROW_ON_ERROR
ex: `JSON::encode(['key'=>'val'])`
---
## decode
sig: `static decode(str $json, bool $assoc=false, int $depth=512, int $flags=0): mixed`
params: json:str:req|assoc:bool:opt:ret arr|depth:int:opt|flags:int:opt
ret: mixed|null
ex: `JSON::decode($json,true)`
---
## decodeToArray
sig: `static decodeToArray(str $json, int $depth=512, int $flags=0): arr`
ret: arr
throws: JsonException:if empty/invalid/not arr
---
## validate
sig: `static validate(str $json, int $depth=512, int $flags=0): bool`
desc: Check valid JSON
ret: bool
ex: `if(JSON::validate($input)) { decode() }`
notes: Uses native json_validate() in PHP 8.3+
---
## pretty
sig: `static pretty(mixed $data): str|false`
desc: Encode with formatting
ret: str:formatted JSON
---
## Logger
sig: `class Logger extends Singleton` (Fern\Core\Logger)
methods: `static error|warning|info|debug(str|Stringable $msg, mixed ...$context): void`, `static useLogger(?str $file=null): void`
desc: Appends `[time - LEVEL]: msg Context: {json}` to debug.log in dirname(WP_DEBUG_LOG) or <root>/logs (folder created 0750)
config: `core.logger.level` debug|info|warning|error; default WARNING in prod, DEBUG when Fern::isDev(); lower levels not written
ex: `Logger::warning('Stock low',['sku'=>$sku])`
