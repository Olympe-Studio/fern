# controllers

## Controller
sig: `interface Controller`
desc: Controller contract
---
## handle
sig: `handle(Request $req): Reply`
desc: Process req, ret response
---
## getInstance
sig: `static getInstance(): static`
---

# ViewController
desc: Base controller extending Singleton
notes: Controllers need static $handle prop

## $handle types
- Page ID: `'42'` - specific page
- Post type: `'product'` - all posts of type
- Taxonomy: `'product_cat'` - term pages
- Archive: `'archive_product'` - post type archive
- Default: `'_default'` - fallback
- 404: `'_404'` - not found

ex:
```php
class ProductController extends ViewController implements Controller {
    public static string $handle = 'product';
    public function handle(Request $req): Reply {
        return new Reply(200, Views::render('Product', ['post'=>Timber::get_post()]));
    }
}
```

# AdminController
sig: `trait AdminController`
desc: WP admin page controller
---
## configure
sig: `abstract configure(): arr`
desc: Admin menu config
ret: arr:page_title,menu_title,capability,menu_slug,icon_url,position
ex:
```php
public function configure(): arr {
    return ['page_title'=>'Settings','menu_title'=>'Settings','capability'=>'manage_options','menu_slug'=>'my-settings'];
}
```

# Actions
desc: Public non-static methods marked `#[Action]` are callable via callAction()
notes: Public without `#[Action]`, private/protected/static not exposed (calling one = unknown action, 404)
main query: POST + X-Fern-Action -> no_found_rows, update_post_meta_cache=false, update_post_term_cache=false (main query only). found_posts/max_num_pages = 0, Pagination sees 1 page; meta/terms load on first read. Opt out: `fern:core:action:light_main_query` -> false
ctx: fern:core:ctx runs only if the action reads the ctx or renders a view

# Action errors
404: unknown_action (no such action on the page's controller) | missing_action_attribute (public method without `#[Action]`, or `#[Action]` naming another class: missing `use`, or the request class `Fern\Core\Services\Actions\Action`) | wrong_controller (owned by another controller, `owner` given) | refused_by_filter (`fern:core:action:can_run`)
403: invalid_nonce (missing, invalid or expired) | missing_capability | unknown_attribute (attribute class not found) | attribute_refused (other handler)
prod body: `Not Found` / `Forbidden` (text/plain), no detail
dev body: JSON `{code, message, action, controller, actions[], owner?}`; callAction exposes `error.code`, `error.message`
log: attribute refusals logged as warning with the same message (nonce message names the nonce and `args._nonce`)

# Attributes
## Action
sig: `#[Action]` (`use Fern\Core\Services\Actions\Attributes\Action;`)
desc: Marks a public method (of the controller, a parent or a trait) as an action callable from the browser. No handler, no cost per request
notes: Name clash with the request class `Fern\Core\Services\Actions\Action`: in a file importing both, alias one or write `#[\Fern\Core\Services\Actions\Attributes\Action]`. Dev controller scan throws when `#[Action]` names a missing class (no `use`) or the request class. An override must carry `#[Action]` again (attributes are not inherited). WooCartActions methods carry it
ex: `#[Action] public function submitContact(Request $req): Reply`

notes: import each attribute (`use Fern\Core\Services\Actions\Attributes\Nonce;`…). Attribute class not found → action refused on every request; dev controller scan throws, naming the class and the `use` to add. Existing attributes without handler (`#[\Override]`, app markers) accepted. Nonce and RequireCapabilities handlers cannot be removed by the `fern:core:controller:attribute_handlers` filter

## Nonce
sig: `#[Nonce(str $actionName)]`
desc: Validate WP nonce before exec
ex: `#[Nonce('contact_form')]`
notes: Returns 403 if missing, invalid or expired; nonce read from args._nonce (callAction 3rd arg)

## RequireCapabilities
sig: `#[RequireCapabilities(arr $caps)]`
desc: Check user capabilities
params: caps:arr:req:capability names, at least one (empty list → action refused; dev scan throws)
ex: `#[RequireCapabilities(['manage_options'])]`
notes: Returns 403 if missing caps

## CacheReply
sig: `#[CacheReply(int $ttl=3600, ?str $key=null, arr $varyBy=[], bool $sharedByGuests=false)]`
desc: Cache action response
params: ttl:int:opt:seconds|key:str:opt:cache key|varyBy:arr:opt:action args to vary by (empty: one reply per logged-in user, guests not cached; set: shared by every visitor)|sharedByGuests:bool:opt:without varyBy, one reply shared by all guests (logged-in users keep one each); only for a reply identical for every guest. Runs after nonce, capability and can_run checks
notes: Only 2xx replies are cached. Set-Cookie is never stored nor replayed. varyBy values keyed by sha256 of their JSON ("7" and 7 differ); an arg JSON cannot encode runs uncached
ex: `#[CacheReply(ttl:1800,varyBy:['user_id'])]`, `#[CacheReply(ttl:600,sharedByGuests:true)]`

# Combining
```php
#[Action]
#[Nonce('save')]
#[RequireCapabilities(['edit_posts'])]
#[CacheReply(ttl:600)]
public function saveData(Request $req): Reply { }
```
