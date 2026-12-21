# http

## Request
sig: `class Request extends Singleton` (`Fern\Core\Services\HTTP\Request`)
desc: HTTP req wrapper with WP context. $_GET/$_POST/$_COOKIE values unslashed (wp_magic_quotes undone), not sanitized
notes: router passes it to handle()/#[Action] methods; elsewhere Request::getCurrent(). No `new Request()`. Tests: Fern\Core\Testing\TestRequest
---
## getCurrent
sig: `static getCurrent(): Request`
ret: Request:current req instance (= getInstance())
---
## getId
sig: `getId(): int`
ret: int:= getCurrentId() (blog page/archives: first listed post, not the queried object)
---
## getCurrentId
sig: `getCurrentId(): int`
ret: int:term archive -> term ID; else get_the_ID() (global $post), else queried object ID; -1 for none
notes: on post archive/blog page global $post = first listed post -> its ID; use get_queried_object_id() there. Found ID goes through filter `fern:core:http:request:queried_object_id` (int $id), never -1. Only after WP main query (not on init)
---
## getBody
sig: `getBody(): mixed`
ret: arr:parsed body. json -> decoded arr ([] if invalid/scalar); x-www-form-urlencoded -> parse_str; multipart POST -> $_POST unslashed; multipart other methods -> request_parse_body() (PHP 8.4+, else []); other/none/empty -> []
notes: read + decoded once, on first getBody/getBodyParam/getFiles/getAction/toArray; never if unread. No getRawBody(): file_get_contents('php://input')
---
## getBodyParam
sig: `getBodyParam(str $key): mixed`
params: key:str:req:field name
ret: mixed|null:null if absent. No default param: `?? $def`
---
## getFiles
sig: `getFiles(): ?arr`
ret: arr|null:$_FILES-shaped arr of a multipart body (POST: $_FILES; PUT/PATCH: from request_parse_body); null if not multipart
---
## getUrlParam
sig: `getUrlParam(str $key): mixed`
params: key:str:req:param name
ret: mixed|null:null if absent (one arg only)
ex: `$page=(int)($req->getUrlParam('page')??1)`
---
## getUrlParams
sig: `getUrlParams(): ?arr`
ret: arr:all query params ([] if none, never null)
---
## getQueryString
sig: `getQueryString(): ?arr`
ret: arr:= getUrlParams() (parsed arr, not a string)
---
## hasUrlParam
sig: `hasUrlParam(str $name): bool`
notes: isset(): `?x=` is set, null value is not
---
## hasNotUrlParam
sig: `hasNotUrlParam(str $name): bool`
---
## addUrlParam
sig: `addUrlParam(str $name, mixed $val): Request`
notes: changes the Request copy only, not $_GET
---
## removeUrlParam
sig: `removeUrlParam(str $name): Request`
---
## getHeader
sig: `getHeader(str $header): mixed`
ret: str|null
notes: case-insensitive name
---
## getHeaders
sig: `getHeaders(): arr`
notes: getallheaders(), Cookie header removed
---
## hasHeader
sig: `hasHeader(str $header): bool`
notes: case-insensitive; empty value counts as present
---
## getUserAgent
sig: `getUserAgent(): str`
---
## getCookie
sig: `getCookie(str $cookie): str|null`
ret: str|null:null if absent or array cookie
---
## getCookies
sig: `getCookies(): arr`
---
## hasCookie
sig: `hasCookie(str $cookie): bool`
---
## getAction
sig: `getAction(): Action`
ret: Action:the action of this request, built from its body on first call
---
## getMethod
sig: `getMethod(): str`
ret: str:upper case (GET|POST|PUT|DELETE|PATCH...)
---
## isGet / isPost / isPut / isDelete
sig: `isGet(): bool` `isPost(): bool` `isPut(): bool` `isDelete(): bool`
notes: no isPatch/isHead/isOptions: compare getMethod()
---
## isAction
sig: `isAction(): bool`
desc: X-Fern-Action header present (any case). Front-end router runs an action only for POST + this header
---
## isAjax / isREST / isCRON / isCLI / isXMLRPC / isAutoSave
sig: `isAjax(): bool` `isREST(): bool` `isCRON(): bool` `isCLI(): bool` `isXMLRPC(): bool` `isAutoSave(): bool`
desc: wp_doing_ajax() (admin-ajax only) | REST_REQUEST | wp_doing_cron() | WP_CLI | XMLRPC_REQUEST | DOING_AUTOSAVE
---
## isSideRequest
sig: `isSideRequest(): bool`
desc: isAjax||isREST||isCRON||isCLI
---
## isSitemap
sig: `isSitemap(): bool`
desc: URL path file name contains `sitemap` and ends `.xml`; query string ignored
---
## WP conditionals
sig: `isHome(): bool` `isBlog(): bool` `isPage(): bool` `isArchive(): bool` `isTerm(): bool` `isCategory(): bool` `isTag(): bool` `isTax(): bool` `isAuthor(): bool` `isDate(): bool` `isPostTypeArchive(): bool` `isSearch(): bool` `is404(): bool` `isAttachment(): bool` `isFeed(): bool` `isAdmin(): bool` `isPagination(): bool`
notes: isHome = is_home()||is_front_page(); isBlog = is_home(); isArchive = category|tag|author|date|tax|post type archive|blog page (not search); isTerm = queried obj has term_id; isTax = is_tax() (custom tax only); isPagination = is_paged(). No isFrontPage/isSingle: use is_front_page()/is_single()
---
## getPostType
sig: `getPostType(): str|null`
ret: str|null:singular -> its post type; post type archive -> archived type; else null. Cached for the request
---
## getTaxonomy
sig: `getTaxonomy(): str|null`
ret: str|null:taxonomy of queried term, else null
---
## getUrl
sig: `getUrl(): str`
ret: str:untrailingslashit(home URL) . REQUEST_URI
---
## getUri
sig: `getUri(): str`
ret: str:REQUEST_URI, query string included
---
## getContentType
sig: `getContentType(): str`
ret: str:CONTENT_TYPE with params, '' if none
---
## get
sig: `get(str $key): mixed`
ret: mixed|null:$_SERVER[$key]
---
## getCode
sig: `getCode(): int`
ret: int:404 if is_404() else 200 (not a Reply status)
---
## getCountryFrom
sig: `getCountryFrom(): str|null`
ret: str|null:region of first Accept-Language tag (`fr-FR` -> FR); null if none/lower case
---
## set404
sig: `set404(): never`
desc: Empty main query, set_404, status 404 + nocache, render `_404` controller (reply sent with 404), exit. No redirect. No `_404` controller -> empty 404 body
---
## toArray
sig: `toArray(): arr`
desc: Debug dump (id, body, headers, method, query, is* flags, taxonomy, postType...). Reads the body
---

# Reply
sig: `class Reply` (`Fern\Core\Services\HTTP\Reply`)
desc: HTTP response builder; setters return Reply (chainable)
---
## __construct
sig: `__construct(int $status=200, mixed $body='', ?str $contentType=null, arr $headers=[])`
params: status:int:opt:200|body:mixed:opt:''|contentType:str|null:opt:null -> arr body application/json, else text/html|headers:arr<str,mixed>:opt
ex: `new Reply(200,['success'=>true])`
notes: Content-Type gets `; charset=<blog_charset>` unless it has one. JSON type (application/json or +json) needs arr body: send() throws Fern\Core\Errors\ReplyParsingError, '' sent as []
---
## send
sig: `send(mixed $data=null): void`
desc: Send and exit; returns only if hijacked (nothing sent)
ex: `$reply->send()`
notes: router sends what handle()/actions return; call it only outside the router. Order: $data replaces body -> action request (current req isAction): header `X-FERN-ACTION-REPLY: 1` -> filter `fern:core:reply:headers` (Reply) -> headers, Content-Type, status -> filter `fern:core:reply:will_be_send` (body, Reply) -> JSON encode or string cast -> action request: drop buffered output -> write body (chunked if Transfer-Encoding: chunked, then trailers) -> event `fern:core:reply:has_been_sent` (Reply) -> page only: filter `fern:core:reply:finish_request` (bool false, Reply): true -> ignore_user_abort + fastcgi/litespeed_finish_request (shutdown hooks run after client got reply, their output/headers/cookies dropped) -> exit
---
## code / status / statusCode
sig: `code(int $code): Reply` `status(int $code): Reply` `statusCode(int $code): Reply`
desc: Set status code (aliases)
---
## getStatus
sig: `getStatus(): int`
notes: no Reply getCode method
---
## setBody / getBody
sig: `setBody(mixed $body): Reply` `getBody(): mixed`
notes: setBody does not change the content type
---
## contentType / type / getContentType
sig: `contentType(str $type): Reply` `type(str $type): Reply` `getContentType(): str`
---
## headers
sig: `setHeader(str $key, mixed $val): Reply` `getHeader(str $key): mixed` `getHeaders(): arr` `hasHeader(str $key): bool` `removeHeader(str $key): Reply` `resetHeader(): Reply`
notes: names are case-sensitive keys; values cast to string on send (true -> 1); hasHeader = isset
---
## trailers
sig: `addTrailer(str $headerName, mixed $val): Reply` `removeTrailer(str $headerName): Reply` `getTrailers(): arr` `hasTrailer(str $name): bool` `resetTrailers(): Reply`
notes: any trailer -> send() adds Transfer-Encoding: chunked + Trailer header, writes 4 KB chunks itself, trailers after last chunk
---
## redirect
sig: `redirect(str $to)` (no status param)
desc: status = reply status if 3xx else 302; sends reply headers, wp_safe_redirect() (host not in `allowed_redirect_hosts` -> admin_url()), exit (shutdown hooks run before the client follows; no `fern:core:reply:finish_request`). No `fern:core:reply:headers`, no has_been_sent. Hijacked: returns, does nothing
ex: `(new Reply(301))->redirect('/new/')`
---
## hijack / resetHijack
sig: `hijack(): Reply` `resetHijack(): Reply`
desc: hijacked -> send()/redirect() return at once (nothing sent, no hook, connection kept). Write the response yourself and `exit` in the same method: handle() returning a hijacked reply -> RouterException
---
## toArray
sig: `toArray(): arr`
desc: content_type, body (JSON -> arr or []; else string), headers, trailers, status, hijacked, __class, __timestamp. Used by #[CacheReply]
---
## fromArray
sig: `static fromArray(arr $data): Reply`
desc: Rebuild from toArray() (trailers, hijack included)
---
## jsonSerialize
sig: `jsonSerialize(): arr`
desc: = toArray(). Reply does not implement JsonSerializable: json_encode($reply) does not call it
---

# Action
sig: `class Action` (`Fern\Core\Services\Actions\Action`)
desc: Name + args of a callAction() request (POST, X-Fern-Action, body `{action, args}`)
notes: name = body `action` if string else null; args = body `args` if arr else []; multipart body: args + all other fields except action/args. Nonce in args `_nonce`. Same short name as attribute `Fern\Core\Services\Actions\Attributes\Action`: alias one (`use ...\Attributes\Action as ActionAttr;`)
---
## getCurrent
sig: `static getCurrent(): Action`
ret: Action:Request::getCurrent()->getAction()
---
## __construct
sig: `__construct(Request $req)`
desc: Build from a request body (rarely needed)
---
## getName
sig: `getName(): str|null`
ret: str|null:action method name
---
## isBadRequest
sig: `isBadRequest(): bool`
desc: true if body has no string `action`; router answers 400 before any action, so always false inside an action
---
## get
sig: `get(str $argument, mixed $default=null): mixed`
desc: Get arg; $default if absent or null
ex: `$action->get('email')`
---
## getRawArgs
sig: `getRawArgs(): arr`
---
## has / hasNot
sig: `has(str $key): bool` `hasNot(str $key): bool`
notes: isset(): null arg counts as absent
---
## add / update
sig: `add(str $argumentName, mixed $argumentValue): Action` `update(str $argumentName, mixed $argumentValue): Action`
desc: Both set the arg
---
## remove
sig: `remove(str $argumentName): Action`
---
## merge
sig: `merge(arr $data): Action`
desc: $data keys replace existing args
---
## setName
sig: `setName(str $name): Action`
notes: router reads the name before running: does not change which method runs
---
related filters (Router): `fern:core:action:can_run` (bool, Action, controller), `fern:core:action:light_main_query` (bool, WP_Query): see wordpress.md
---

# File
sig: `class File` (`Fern\Core\Services\HTTP\File`)
desc: One uploaded file; upload() validates and stores it in WP uploads
props: readonly id:str (field name; `photos[]` -> photos_0, photos_1)|name:str|fileName:str (no ext)|fileExtension:str|type:str (client-declared MIME, unchecked)|tmp_name:str|error:int|size:int
---
## __construct
sig: `__construct(str $id, str $name, str $fullPath, str $type, str $tmp_name, int $error, int $size)`
desc: From one $_FILES entry (e.g. for PUT/PATCH multipart, from Request::getFiles())
---
## getAllFromCurrentRequest
sig: `static getAllFromCurrentRequest(): arr<int, File>`
ret: arr:list of File from $_FILES (POST only; PUT/PATCH multipart -> use getFiles()). Empty inputs included (error UPLOAD_ERR_NO_FILE)
ex: `$files=File::getAllFromCurrentRequest()`
---
## upload
sig: `upload(?str $path=null): void`
desc: Store in WP uploads (subfolder $path, or year/month folder)
params: path:str:opt:subfolder of uploads; leading / stripped; `..` or outside uploads refused
throws: Fern\Core\Errors\FileHandlingError:ext blocked (getNotAllowedFileExtensions, any case) | upload error code != UPLOAD_ERR_OK | not an HTTP upload (is_uploaded_file; POST, PUT, PATCH multipart pass; server files: wp_upload_bits()/media_handle_sideload()) | real MIME (finfo) not in FileConstants::ALLOWED_MIME_TYPES via `fern:core:file:allowed_mime_types` | invalid path | wp_handle_upload error (WP upload_mimes check, core.upload_mimes) | wp-admin/includes files missing under <root>/public/wp/ when wp_handle_upload not loaded
notes: unique name (wp_unique_filename); sets getFullPath()/getUrl(); temp file deleted in all cases; no Media Library attachment (wp_insert_attachment())
ex: `$file->upload('avatars/2024')`
---
## isFileExtensionAllowed
sig: `isFileExtensionAllowed(): bool`
---
## delete
sig: `delete(): void`
desc: Delete stored file and temp file if they exist
---
## getters
sig: `getId(): str` `getName(): str` `getFileName(): str` `getFileExtension(): str` `getType(): str` `getTmpName(): str` `getError(): int` `getSize(): int` `getFullPath(): str` `getUrl(): str|null`
notes: getFullPath '' and getUrl null before upload()
---
## setFullPath / setUrl
sig: `setFullPath(str $fullPath): void` `setUrl(str $url): void`
desc: Set by upload()
---
## validateUploadDir / makeFilenameUnique
sig: `validateUploadDir(arr $uploads): arr` `makeFilenameUnique(str $dir, str $name): str`
desc: WP callbacks of upload(); do not call
---
## getNotAllowedFileExtensions
sig: `static getNotAllowedFileExtensions(): arr<str>`
ret: FileConstants::DISALLOWED_FILE_EXTENSIONS via filter `fern:core:file:disallowed_upload_extensions`
---
## toArray
sig: `toArray(): arr`
ret: arr:id, name, type, size, url
---

# FileConstants
sig: `class FileConstants` (`Fern\Core\Services\HTTP\FileConstants`)
desc: `ALLOWED_MIME_TYPES` (images incl. webp/avif, no svg; pdf/office/txt/csv/rtf; zip/rar/7z/tar/gz; audio; video; fonts) | `DISALLOWED_FILE_EXTENSIONS` (exe, scripts, every php ext, htaccess/htpasswd/ini, sql, html/htm/xhtml/shtml, svg/svgz)
---

# hooks
- `fern:core:http:request:queried_object_id` - filter (int $id): int; getCurrentId()/getId(), found ID only
- `fern:core:reply:headers` - filter (Reply $reply); send() only; final value ignored but next callback gets previous return: return $reply
- `fern:core:reply:will_be_send` - filter (mixed $body, Reply $reply): body; JSON -> arr encoded after, else cast to string
- `fern:core:reply:has_been_sent` - event (Reply $reply); send(), after body, before connection closes
- `fern:core:reply:finish_request` - filter (bool $finish=false, Reply $reply): bool; send() of a page only; true closes the connection before the shutdown hooks
- `fern:core:file:disallowed_upload_extensions` - filter (arr $extensions): arr
- `fern:core:file:allowed_mime_types` - filter (arr $types): arr; upload()
