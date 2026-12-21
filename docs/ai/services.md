# services

# Models

## PostTypeModel
sig: `abstract class PostTypeModel` (Fern\Core\Models) + `static getPostType(): str`
desc: static helpers for one post type; no instances; model class loaded by the theme's Composer autoloader (Fern loads only controllers + App/_*.php); register the post type yourself
const: DEFAULT_LIMIT=100 (redeclare in the model to change)
finders: args = Fern defaults (posts_per_page=DEFAULT_LIMIT, no_found_rows, ignore_sticky_posts, update_post_term_cache=false) < finder args < caller $args (any WP_Query arg + `prime`); post_type always the model's; one WP_Query; return `->posts`, never a count
- `latest(int $limit=10, arr $args=[]): array<int|WP_Post>` - date DESC
- `findByIds(arr $ids, arr $args=[]): WP_Post[]` - order of $ids, ≤1 per id, [] for [] (no query); other types / hidden statuses dropped
- `findByAuthor(int $authorId, ?int $limit=null, arr $args=[])` - null=DEFAULT_LIMIT, -1 all (Fern 2 default was -1)
- `findByDateRange(str $after, str $before, arr $args=[])` - Y-m-d, both days included
- `search(str $search, arr $extraArgs=[])` - WP `s`
- `findByStatus(str $status, arr $args=[])`
- `ids(arr $args=[]): int[]` - fields=ids, ≤DEFAULT_LIMIT unless posts_per_page
- `query(arr $args=[]): WP_Query` - WP defaults (option posts_per_page, found_posts/max_num_pages) for paginated lists; takes prime
- `getById(int $id, str $output=OBJECT, str $filter='raw'): WP_Post|arr|null` - get_post, any post type
- `exists(int $id): bool` - any post type
- `create(arr $data): int|WP_Error` - wp_insert_post + model post_type
- `update(int $id, arr $data): int|WP_Error` - wp_update_post, writes model post_type on the post (converts another type)
- `delete(int $id, bool $force=false): WP_Post|false|null` - wp_delete_post: WP trashes only post/page, a CPT is deleted for good whatever $force; use wp_trash_post()
- `getStatusCounts(str $status='any'): arr<str,int>|int` - wp_count_posts
prime: `['prime'=>['thumbnails','terms','authors']]` (or one string) in any finder or query(): update_post_thumbnail_cache / update_post_term_cache / update_post_author_caches for the whole list; unknown name → InvalidArgumentException; no-op on ids
ex:
```php
use App\Models\Article;
$articles=Article::latest(12,['prime'=>['thumbnails','terms']]);
$q=Article::query(['paged'=>Pagination::getCurrentPage(),'posts_per_page'=>12]); // $q->posts, $q->max_num_pages
```
---
## TaxonomyModel
sig: `abstract class TaxonomyModel` + `static getTaxonomy(): str`
const: DEFAULT_LIMIT=100 (query() only)
- `query(arr $args=[]): WP_Term_Query` - number=DEFAULT_LIMIT unless set (0=all); WP default hide_empty=true; read `->terms` (`get_terms()` reruns)
- `getById(int $id, str $output=OBJECT, str $filter='raw'): mixed` - get_term; null if not in taxonomy
- `findBySlug(str $slug, str $output=OBJECT, str $filter='raw'): mixed` - false if none
- `getForPost(int $postId): mixed` - get_the_terms: WP_Term[]|false|WP_Error
- `getForPosts(arr $postIds): array<int, WP_Term[]>` - primes posts + terms of all at once (fixed query count), [] per post without terms
- `getAncestors(int $termId): WP_Term[]` - parent→root, chain past the parent loaded in one query from _get_term_hierarchy; throws InvalidArgumentException('Term not found')
- `create(str $name, arr $args=[]): mixed` - wp_insert_term: arr{term_id,term_taxonomy_id}|WP_Error
- `update(int $id, arr $args): mixed` - wp_update_term
- `delete(int $id): mixed` - wp_delete_term
- `attachToPost(int $postId, arr $termIds, bool $append=false): mixed` - wp_set_object_terms; pass int IDs (strings = slug/name, created if missing)
- `detachFromPost(int $postId): mixed`
- `exists(str $termName): bool` - term_exists (name or slug)
- `getCounts(): arr{total:int,with_posts:int}`
hooks: none fern:*; WP query hooks apply (pre_get_posts: is_main_query() false)
---

# REST

## API
sig: `class API extends Singleton` (Fern\Core\Services\REST)
desc: routes under `/wp-json/<namespace>/v<version>/<path>`, registered on `rest_api_init` (first API:: call hooks it). Declare in App/_*.php or App::boot(); after rest_api_init = never registered
---
## config
sig: `static config(arr $config): API`
params: namespace:str:'fern' (slashes trimmed)|version:str:'1' (→ v1)|useFernReply:bool:true
notes: merged; read at rest_api_init → last call wins for ALL routes, one namespace per site. Not a Fern::defineConfig key
---
## get|post|put|delete|patch
sig: `static get(str $path, callable $cb, ?callable $permission=null): API`
params: path:str:outer slashes trimmed|cb:callable(Request):mixed, gets Request::getCurrent()|permission:callable(WP_REST_Request):bool|WP_Error, or API::public()
throws: InvalidArgumentException: `Route collision: GET:products` (same method+trimmed path, dev+prod); no permission in dev (`REST route GET products has no permission…`)
notes: no permission in prod → 401 every call. Regex path `(?P<id>\d+)` matches but cb never gets the captured value (no WP_REST_Request) → use query/body
ex:
```php
API::get('/products',fn(Request $r):Reply=>new Reply(200,['items'=>[]]),API::public());
API::post('/orders/export',[\App\Api\OrderAPI::class,'export'],fn(WP_REST_Request $r):bool=>current_user_can('manage_woocommerce'));
```
---
## public
sig: `static public(): Closure` - fn():bool=>true, route open on purpose; write routes only if self-protected (nonce, captcha, key)
---
## replies
useFernReply=true: cb must return Reply → sent + exit inside dispatch (fern:core:reply:* apply; rest_post_dispatch, rest_pre_serve_request/CORS, _fields, _envelope do NOT). Non-Reply → 500. Permission false/WP_Error → 403 `{message:'Forbidden',code:403,success:false}`; missing permission (prod) → 401 `{message:'Unauthorized',…}`
useFernReply=false: return data → `new WP_REST_Response($data,200)` (status always 200; returned WP_Error/WP_REST_Response wrapped as data); refusal → WP rest_forbidden (401 guest/403 user) or your WP_Error
exception in cb: Logger::error('REST handler execution failed',[error_id,route,method,exception,message,file,line]) + 500 `{message:'Internal server error.',error_id:'rest_<uuid>',code:500,success:false}` (WP_Error rest_error without useFernReply)
also: `hasRouteCollision(str $key): bool` (key `METHOD:path`), `registerRoutes(): void` (rest_api_init cb, do not call)
---

# Scheduler

## Scheduler
sig: `class Scheduler extends Singleton` (Fern\Core\Services\Scheduler)
desc: WP-Cron wrapper. Call schedule() on EVERY request (App/_*.php or App::boot()): attaches the cb + registers the interval; in a controller the cb is missing when wp-cron.php fires
intervals: hourly|twicedaily|daily|weekly (WP) or `every_<N>_<seconds|minutes|hours|days>` (N≥1, plural unit; cron_schedules filter prio 25, key = the string, display 'Every N unit'); anything else (incl. other plugins' schedules) → SchedulerParsingError
---
## schedule
sig: `static schedule(str $taskName, str $interval, $callback, arr $args=[], int $startAt=-1): Task`
params: taskName:str:req:WP hook name, prefix it|interval:str:req|callback:callable:req:gets ...$args|args:arr:opt:part of the event identity|startAt:int:opt:-1=time(), used only when (re)scheduling
throws: SchedulerParsingError (bad/too large interval, checked first); InvalidArgumentException('Task name cannot be empty')
notes: existing event with other interval → wp_clear_scheduled_hook + reschedule; same interval → no write; Events::on($taskName,$cb,10,max(1,count($args))). Callback is not checked: non-callable fails at cron time
ex: `Scheduler::schedule('shop_sync_stock','every_15_minutes',fn()=>Stock::sync())`
---
## unschedule
sig: `static unschedule(str $taskName, int $when=-1): bool`
desc: wp_unschedule_event of the next run (-1 → wp_next_scheduled), args from this request's Task else []; success → remove_all_actions($taskName) + drop from registry
ret: bool:false if not scheduled
throws: InvalidArgumentException on ''
notes: run once after removing the schedule() call (still in code → rescheduled next request). Task with args not scheduled this request → wp_clear_scheduled_hook($name,$args)
---
## other
- `static getTask(str $name): ?Task` / `static getTasks(): array<str,Task>` - registry of tasks scheduled in THIS request only
- `static getSchedules(): array` - wp_get_schedules()
- `static createSchedule(str $str): void` - register an every_* interval only; built-in names no-op
---
## Task
sig: `class Task` (constructor public; a Task you build is not scheduled)
- `static getByName(str $name): ?Task` = Scheduler::getTask
- `getName(): str` | `getInterval(): str` | `getCallback(): mixed` | `getArgs(): arr`
- `getStartAt(): int` - $startAt passed (or time of the schedule() call), not WP's stored time
- `runNow(bool $unschedule=false): void` - calls cb with args now (not a cron context; non-callable skipped silently), then unschedule() if asked
- `isScheduled(): bool` / `getNextRun(): int|false` - wp_next_scheduled(name,args)
errors: `Fern\Core\Errors\SchedulerParsingError extends Exception`
---

# Pagination

## Pagination
sig: `class Pagination extends Singleton` (Fern\Core\Services\Pagination)
desc: reads the MAIN query (global $wp_query, kept from first use) + current page
const: DEFAULT_PAGE_RANGE=2|PAGE_QUERY_VAR='paged'
---
## getCurrentPage
sig: `static getCurrentPage(): int`
desc: get_query_var('paged')>0, else global $paged, else global $page (static front page), else 1
---
## getCurrentPagination
sig: `static getCurrentPagination(int $range=2, ?int $postsPerPage=null, ?int $totalPages=null): array`
ret: `{current:int, total:int, found:int (main query found_posts), links:{current:str, previous:?str, next:?str, first:str, last:str, pages:list<{number:int,url:str,current:bool}|{type:'ellipsis'}>}, range:list<int|'...'>, has_previous:bool, has_next:bool}`
notes: total = $totalPages (≥1) | 1 if per page ≤0 | ceil(found/perPage) (perPage = $postsPerPage | query posts_per_page | option). current → 1 if found≤0, clamped to total. Custom query (page controller listing posts): pass `(int)$q->max_num_pages` as $totalPages; `found` stays the main query's
ex: `Pagination::getCurrentPagination(2,12,(int)$q->max_num_pages)`
---
## instance (`Pagination::get()`)
- `getPaginationData(int $range=2, ?int $postsPerPage=null, ?int $totalPages=null): array` - same as getCurrentPagination
- `getPageRange(int $current, int $total, int $range=2): array<int|str>` - (6,10) → [1,'...',4,5,6,7,8,'...',10]
- `getPaginationLinks(int $current, int $total, int $range=2): array` - the `links` part
- `getPageUrl(int $page, str $base=''): str` - base default get_pagenum_link(1,false); page≤1 → base; pretty: `<base>/page/N/?query`; else `?paged=N`; RuntimeException if $wp_rewrite unset
- `hasPagination(?int $totalPages=null): bool` / `hasPreviousPage(?int $current=null): bool` / `hasNextPage(?int $current=null, ?int $totalPages=null): bool` - default main query max_num_pages
- `getOffset(int $perPage, ?int $current=null): int` - (current-1)*perPage
- `getSummary(?int $postsPerPage=null): str` - 'Showing 13-24 of 115 results', English, not translatable
hooks: none applied. `fern:core:action:light_main_query` (router): on action requests found_posts/max_num_pages=0 → one page, current 1; return false for the action, or run own query + $totalPages
---

# Mail

## Mail
sig: `final class Mail extends Singleton` (Fern\Core\Services\Mail)
---
## send
sig: `static send(str|arr $to, str $subject, str $view, arr $data=[], arr $headers=[], arr $attachments=[]): bool`
desc: Views::render($view,$data) (ctx merged, views filters) → `fern:core:mail:body` → add `Content-Type: text/html; charset=UTF-8` unless a header starts with Content-Type: → `fern:core:mail:headers` → `fern:core:mail:payload` → wp_mail()
ret: bool:wp_mail result (wp_mail_failed fires on failure)
throws: InvalidArgumentException from the engine (bad view name, remote down) → nothing sent
ex: `Mail::send('a@b.c','Order #1042','emails/order-confirmation',['orderNumber'=>1042],['Reply-To: sales@example.com'])`
hooks:
- `fern:core:mail:body` - (str $body, str $view, arr $data): str
- `fern:core:mail:headers` - (arr $headers): arr; non-array ignored
- `fern:core:mail:payload` - (arr{to,subject,message,headers,attachments}): arr; missing key keeps prior value
---
## Mailer
sig: `class Mailer extends Singleton` (Fern\Core\Services\Mailer)
desc: boot() in Fern::defineConfig() (not under WP-CLI). No/empty `mailer` config → nothing. Else validateConfig() then phpmailer_init: isSMTP, Host, Port, Username, Password, SMTPSecure, SMTPAutoTLS, SMTPAuth (username AND password set), SMTPDebug=DEBUG_SERVER to error_log in dev (off in prod); wp_mail_from/wp_mail_from_name filters (prio 10) return config → a `From:` header is overridden
config: `mailer`: from_name:req|from_address:req,valid email|host:req|port:req,numeric|username,password:req unless encryption none|encryption:opt
encryption: absent (or '') → STARTTLS if offered (SMTPAutoTLS) | 'tls' → STARTTLS forced (587) | 'ssl' → implicit TLS (465) | 'none' → clear, no AutoTLS, credentials optional (Mailpit/MailHog). Other values not checked
methods: `static boot(): void` | `getConfig(): arr` | `validateConfig(): bool`
throws: `Fern\Core\Errors\FernMailerException` (extends Exception): "Mailer configuration is invalid: missing or empty '<key>'" (null/''/0) | "'from_address' is not a valid email" | "'port' is not numeric"; uncaught at boot → every request fails
---

# Logger

## Logger
sig: `class Logger extends Singleton` (Fern\Core\Logger)
desc: appends `[<current_time('mysql')> - LEVEL]: msg Context: <json>` via error_log(…,3,…) (silent on failure); WP_DEBUG ignored
levels: DEBUG 0 < INFO 1 < WARNING 2 < ERROR 3; below minimum not written
config: `core.logger.level` debug|info|warning|error (any case); absent/unknown → DEBUG if Fern::isDev() else WARNING (Fern 2 wrote all in prod)
folder: WP_DEBUG_LOG string ending .log → its dirname; other string → that path; true/false/undefined → `<root>/logs`. mkdir recursive 0750 if missing (existing keeps mode); fail → RuntimeException (caught by log methods). File = debug.log (not WP_DEBUG_LOG's file name) or useLogger() name
---
## error|warning|info|debug
sig: `static error(str|Stringable $msg, mixed ...$context): void`
notes: '' msg → nothing. context: none → no 'Context:'; one array → that array as JSON; else list of all args. JSON_UNESCAPED_SLASHES|UNICODE|INVALID_UTF8_SUBSTITUTE; failure → `Context: <unencodable: reason>`
ex: `Logger::error('Payment refused',['order'=>1042])`
---
## useLogger
sig: `static useLogger(?str $file=null): void`
desc: next messages of this request (Fern's too) → <folder>/$file; null|'default'|'' → debug.log. Not scoped: reset in finally
---
## getLogFolder / getLogFilePath
sig: `static getLogFolder(): str` (creates it; RuntimeException) | `static getLogFilePath(): str`
notes: `<root>/logs` inside the theme may be web-served: deny it or point WP_DEBUG_LOG outside the web root. No rotation
