# utilities

## Cache
sig: `class Cache extends Singleton` (`Fern\Core\Utils\Cache`)
desc: Two-level cache: in-memory + persistent, one entry per key (ext object cache: group `fern-cache`, no db write; else transient `fern_cache_<md5 key>` with expiration, not autoloaded). Read/write touch only that entry; nothing loaded at boot
const: DEFAULT_EXPIRATION=14400 (4hr)|GROUP='fern-cache'|TRANSIENT_PREFIX='fern_cache_'|PERSISTENT_CACHE_OPTION='fern:core:persistent_cache' (Fern 2.x option, deleted at boot)
---
## get
sig: `static get(str $key): mixed`
ret: mixed|null:cached val, null if missing or expired (a stored null reads as null)
notes: miss in memory -> reads the persistent entry (1 object cache get or 1 transient), then keeps it in memory
---
## set
sig: `static set(str $key, mixed $value, bool $persist=false, int $expiration=14400): void`
params: key:str:req|value:mixed:req|persist:bool:opt:write its persistent entry now|expiration:int:opt:ttl secs, <1 = memory only
ex: `Cache::set('data',$val,true,3600)`
---
## delete
sig: `static delete(str $key): void`
desc: Remove one entry from memory and persistent storage
ex: `add_action('save_post_product',fn()=>Cache::delete('products:all'))`
---
## useMemo
sig: `static useMemo(callable $callback, arr $dependencies=[], int $expiration=14400, bool $persist=false): mixed`
desc: Returns a `\Closure` to call (declared `mixed`): first call runs $callback with the call's args and stores the result; later calls with the same key return it
params: callback:callable:req|dependencies:arr:opt:part of the key|expiration:int:opt|persist:bool:opt:also keep across requests
ret: \Closure:memoized fn
throws: InvalidArgumentException:deps not serializable or unsupported callback; calling the closure: RuntimeException wrapping what the callback threw
notes: key = closure file + start/end lines + class it runs for (trait/parent: one entry per class) + deps, no file read; 2 closures on one line share a key (vary deps); persisted key also has the file mtime (edit -> recompute); `[$obj,'m']` keyed by spl_object_hash (per object, not stable across requests), `[Class::class,'m']`/'fn' by name. Persisted memo found again only if deps are identical next request; never use `wp_cache_get_last_changed()` as dep (changes every request without ext object cache). A null result is memoized too. Call args are not part of the key
ex:
```php
$getStats = Cache::useMemo(fn () => $this->calcStats(), [$userId, $range], 1800);
$stats = $getStats();
```
---
## flush
sig: `static flush(): void`
desc: Clear memory + every persistent entry: ext object cache -> `wp_cache_flush_group('fern-cache')` (group flush unsupported: keys are prefixed by a generation stored under `fern:generation` in `fern-cache`, read once per request; flush() sets a new one, old entries expire unread; rest of the object cache untouched); else DELETE of `fern_cache_*` transients (1 query). Includes #[CacheReply] entries and Remote block renders
---

## JSON
sig: `final class JSON` (`Fern\Core\Utils\JSON`)
desc: JSON helpers
---
## encode
sig: `static encode(mixed $data, ?int $flags=null): str|false`
notes: default flags JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR -> throws JsonException on failure; false only with your own flags without THROW_ON_ERROR
ex: `JSON::encode(['key'=>'val'])`
---
## decode
sig: `static decode(str $json, bool $associative=false, int $depth=512, int $flags=0): mixed`
ret: mixed|null:null for '' or invalid JSON; with JSON_THROW_ON_ERROR in $flags: '' -> InvalidArgumentException, invalid -> JsonException
ex: `JSON::decode($json,true)`
---
## decodeToArray
sig: `static decodeToArray(str $json, int $depth=512, int $flags=0): arr`
throws: JsonException:empty, invalid, or a JSON scalar (objects decode to arrays)
---
## validate
sig: `static validate(str $json, int $depth=512, int $flags=0): bool`
notes: '' -> false; json_validate() (PHP 8.3+), else json_decode; only JSON_INVALID_UTF8_IGNORE of $flags kept
ex: `if(JSON::validate($input)) { ... }`
---
## pretty
sig: `static pretty(mixed $data): str|false`
desc: encode() default flags + JSON_PRETTY_PRINT
---

## Types
sig: `class Types` (`Fern\Core\Utils\Types`)
desc: Narrow mixed values (action args, options, meta) without warnings
- `getSafeString(mixed $v): str` - string as is, scalar cast, Stringable, else ''
- `getSafeInt(mixed $v): int` - int, finite float, string/bool/null cast (`(int)`), else 0
- `getSafeFloat(mixed $v): float` - float, int/string/bool/null cast, else 0.0
- `getSafeBool(mixed $v): bool` - strings 'true'|'1'|'yes'|'on' (any case) true, other strings false; else (bool)
- `getSafeArray(mixed $v): arr` - null -> [], array as is, else [$v]
- `getSafeEmail(mixed $v): str` / `getSafeUrl(mixed $v): str` - filter_var valid, else ''
- `getSafeSlug(mixed $v): str` - remove_accents, [a-z0-9-] lowercase
- `getSafeWpValue(mixed $v): mixed` - null for WP_Error, false, '', [], 'null'|'false'|'undefined'
ex: `$email=sanitize_email(Types::getSafeString($request->getAction()->get('email')))`
---

## Logger
`Fern\Core\Logger\Logger`: `Logger::error|warning|info|debug(str|Stringable $message, mixed ...$context): void`, level `core.logger.level`, folder from WP_DEBUG_LOG: see [services.md#logger](./services.md#logger)
