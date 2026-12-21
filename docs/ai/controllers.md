# controllers

## Controller
sig: `interface Controller` (`Fern\Core\Services\Controller\Controller`)
desc: Controller contract
---
## handle
sig: `handle(Request $request): Reply`
desc: Render the page: return the Reply the router sends
---
## getInstance
sig: `static getInstance(arr ...$args): static`
desc: Provided by `Fern\Core\Factory\Singleton`: a controller must extend Singleton (scan throws ControllerRegistration otherwise)
---

# Writing a controller
rules: `class XController extends Singleton implements Controller`; `public static string $handle`; file `<root>/App/Controllers/[Sub/]XController.php`, namespace `App\Controllers[\Sub]`, one class per file named like the file (else skipped, `wp fern:routes` warns); abstract classes and traits in the folder skipped
base class: a theme may share actions/helpers through its own `abstract class ... extends Singleton implements Controller` (kept out of App/Controllers/ or abstract); Fern ships none

## $handle types
- Page ID: `'42'` - one page/post by ID (string)
- Post type: `'product'` - every post of the type
- Taxonomy: `'product_cat'` - term pages
- Archive: `'archive_product'` - archive of a post type (`archive_<post type>`) or taxonomy (`archive_<taxonomy>`)
- Default: `'_default'` - every page no other controller claims (none: ControllerRegistration when a request falls back to it; `wp fern:routes` warns)
- 404: `'_404'` - 404, attachment pages, routes not in `core.routes.enable`; reply sent with status 404 whatever it carries; none -> WordPress 404 template
- Admin: menu slug, with `use AdminController;` (below)

## Resolution (after WP main query)
1. queried post/page ID (terms skip), through filter `fern:core:router:resolve_id` (int $id, Request): int|null (null -> skip to type)
2. archive: page showing it (posts page, Woo shop/cart/checkout/account; filter `fern:core:router:get_archive_page_id` (int $id, ?str $type)), else `archive_<type>`
3. taxonomy of the term, or post type
4. `_default`
every handle goes through `fern:core:controller_resolve` (str $handle, str $type) before lookup
passed to WordPress (theme index.php + template hierarchy): REST, admin-ajax (non-action), cron, WP-CLI, XML-RPC, autosave, sitemaps, main query that found nothing (latest-posts home without posts page); `Fern::passed()` true when the router passed on template_include

ex:
```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class ProductController extends Singleton implements Controller {
    public static string $handle = 'product';

    public function handle(Request $request): Reply {
        $id = $request->getCurrentId();

        return new Reply(200, Views::render('Product', [
            'title' => get_the_title($id),
            'price' => get_post_meta($id, 'price', true),
            'image' => get_the_post_thumbnail_url($id, 'large') ?: '',
        ]));
    }
}
```

# AdminController
sig: `trait AdminController` (`Fern\Core\Services\Controller\AdminController`)
desc: WP admin page: Fern calls add_menu_page()/add_submenu_page() on `admin_menu`; the page renders handle()'s Reply (send())
---
## configure
sig: `abstract public function configure(): array`
keys:
- `page_title`:str:req
- `menu_title`:str:req (missing either -> ControllerRegistration)
- `capability`:str:opt:'manage_options' - to see the page and call its actions
- `icon`:str:opt:'' - dashicon class, image URL or base64 SVG
- `position`:int|float:opt:null
- `parent_slug`:str:opt - set: page registered as a submenu of it (`options-general.php`, another controller's handle); `submenu` then ignored
- `submenu`:arr:opt - extra pages under this top-level page: each `['page_title'=>…,'menu_title'=>…,'menu_slug'=>…,'capability'=>…,'callback'=>…]` (entry without both titles skipped; capability default = parent's, callback default = parent's handle())
notes: menu slug = `$handle` (`admin.php?page=<handle>`); a top-level `menu_slug` key is ignored. Actions called from the page run on `admin_init`, for a logged-in user holding the page's capability, else 404; without `page` in the URL Fern picks the admin controller that owns the action
ex:
```php
<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;
use Fern\Core\Services\Controller\AdminController;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class SettingsController extends Singleton implements Controller {
    use AdminController;

    public static string $handle = 'my-settings';

    /**
     * @return array<string, mixed>
     */
    public function configure(): array {
        return [
            'page_title' => 'Settings',
            'menu_title' => 'Settings',
            'capability' => 'manage_options',
            'icon' => 'dashicons-admin-generic',
            'position' => 80,
        ];
    }

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Admin/Settings', [
            'options' => get_option('my_settings', []),
            'nonces' => ['save_settings' => wp_create_nonce('save_settings')],
        ]));
    }

    #[Action]
    #[Nonce('save_settings')]
    #[RequireCapabilities(['manage_options'])]
    public function saveSettings(Request $request): Reply {
        $settings = $request->getAction()->get('settings', []);
        update_option('my_settings', is_array($settings) ? map_deep($settings, 'sanitize_text_field') : []);

        return new Reply(200, ['success' => true]);
    }
}
```

# Actions
desc: Public non-static methods marked `#[Action]` (own, parent class or trait) are callable via callAction()
sig: `#[Action] public function name(Request $request): Reply` (router also passes the `Fern\Core\Services\Actions\Action` as 2nd arg)
args: `$request->getAction()->get('key', $default)`, `getRawArgs()`, `has()`; values are decoded JSON (any type): read through `Types::getSafe*()` before sanitizing
notes: public without `#[Action]`, private/protected/static not exposed (404); `handle`, `init`, `configure`, names starting with `_` never actions (calling one -> 500). Browser POSTs to the URL of the page it is on: that page's controller must own the action. Two traits with the same action: `insteadof`, and the winning method carries `#[Action]`
main query: POST + X-Fern-Action -> no_found_rows, update_post_meta_cache=false, update_post_term_cache=false (main query only). found_posts/max_num_pages = 0, Pagination sees 1 page; meta/terms load on first read. Opt out: `fern:core:action:light_main_query` (bool $light, WP_Query) -> false
ctx: fern:core:ctx runs only if the action reads the ctx or renders a view
order: each attribute check in written order (first refusal 403) -> `fern:core:action:can_run` (bool, Action, controller) -> #[CacheReply] lookup -> action -> cache store of a 2xx

# Action errors
404: unknown_action (no such action on the page's controller) | missing_action_attribute (public method without `#[Action]`, or `#[Action]` naming another class: missing `use`, or the request class `Fern\Core\Services\Actions\Action`) | wrong_controller (owned by another controller, `owner` given) | refused_by_filter (`fern:core:action:can_run`) | reserved_name (handle, init, configure, _*)
403: invalid_nonce (missing, invalid or expired) | missing_capability | unknown_attribute (attribute class not found) | attribute_refused (other handler)
400: body without `action`
500: action threw; body `Internal Server Error. Reference: <id>` (text/plain), logged with that id
prod body: `Not Found` / `Forbidden` (text/plain), no detail
dev body: JSON `{code, message, action, controller, actions[], owner?}`; callAction exposes `error.code`, `error.message`
log: attribute refusals logged as warning with the same message (nonce message names the nonce and `args._nonce`)

# Attributes
ns: `Fern\Core\Services\Actions\Attributes\` (Action, Nonce, RequireCapabilities, CacheReply)
notes: import each attribute (`use Fern\Core\Services\Actions\Attributes\Nonce;`…). Attribute class not found -> action refused on every request; dev controller scan throws, naming the class and the `use` to add. Existing attributes without handler (`#[\Override]`, app markers) accepted. Attributes are not inherited: an override carries `#[Action]` and the others again

## Action
sig: `#[Action]`
desc: Marks a public method as an action. No handler, no cost per request
notes: Name clash with the request class `Fern\Core\Services\Actions\Action`: in a file importing both, alias one (`use Fern\Core\Services\Actions\Attributes\Action as ActionAttr;`) or write `#[\Fern\Core\Services\Actions\Attributes\Action]`. Dev scan throws when `#[Action]` names a missing class (no `use`) or the request class. WooCartActions methods carry it

## Nonce
sig: `#[Nonce(str $actionName)]`
desc: wp_verify_nonce(args._nonce, $actionName) before the action
ex: `#[Nonce('contact_form')]`; view data `'nonces'=>['contact_form'=>wp_create_nonce('contact_form')]`; client `callAction('submit',args,nonce)`
notes: 403 if missing, invalid or expired. A nonce is tied to the user and session: a guest's nonce fails after login; a page cache serving one HTML to all serves one user's nonce

## RequireCapabilities
sig: `#[RequireCapabilities(arr $capabilities)]`
desc: current_user_can() for EVERY listed capability
ex: `#[RequireCapabilities(['edit_posts','publish_posts'])]`
notes: 403 on the first missing one; empty list -> action refused, dev scan throws

## CacheReply
sig: `#[CacheReply(int $ttl=3600, ?str $key=null, arr $varyBy=[], bool $sharedByGuests=false)]`
desc: Cache the action's reply in Cache (persistent)
params: ttl:int:opt:seconds|key:str:opt:replaces `<controller class>:<action>`|varyBy:arr:opt:action args to vary by (empty: one reply per logged-in user, guests not cached; set: one per value combination, shared by every visitor)|sharedByGuests:bool:opt:without varyBy, one reply shared by all guests (logged-in users keep one each); only for a reply identical for every guest
key: `fern:action:cache:<key or Class:action>` + `:user:<id>` (`:user:0` guests) or `:` + sha256 of the varyBy values' JSON; `Cache::delete('fern:action:cache:product_stats:user:0')`, `Cache::flush()` clears all
notes: Only 2xx replies cached. Set-Cookie never stored nor replayed. varyBy values compared by JSON ("7" and 7 differ); an arg JSON cannot encode runs uncached. Never replays in development (WP_ENV=development)
ex: `#[CacheReply(ttl:1800,varyBy:['category'])]`, `#[CacheReply(ttl:600,sharedByGuests:true)]`

## Custom attribute handlers
filter: `fern:core:controller:attribute_handlers` (array<class-string, callable>): add a handler for your own attribute class; the Nonce and RequireCapabilities handlers cannot be replaced
handler: `[new MyHandler(), 'handle']` where `MyHandler implements Fern\Core\Services\Controller\AttributesHandler`: `handle(ReflectionAttribute $attribute, object $controller, string $methodName, Request $request): bool|string` (true = run; false or a message = 403 attribute_refused)

# Combining
```php
#[Action]
#[Nonce('save')]
#[RequireCapabilities(['edit_posts'])]
#[CacheReply(ttl: 600)]
public function saveData(Request $request): Reply {
    return new Reply(200, ['saved' => true]);
}
```
