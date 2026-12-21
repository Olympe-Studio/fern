# theme

# Gutenberg config
sig: `'theme'=>['gutenberg'=>['show_on_post_types'=>[...],'core_block_exclude'=>[...],'core_block_include'=>[...]]]`
desc: read once at boot; admin only (is_admin()); non-array value = default
- `show_on_post_types` arr, default `[]` = classic editor everywhere. Post type names (`'post'`); pages only by ID (`42`|`'42'`), the string `'page'` opens no page. Replaces WP's answer on `use_block_editor_for_post_type` (prio 10)
- `core_block_exclude` arr, default `[]`; `allowed_block_types_all` prio 2 -> list of registered blocks minus matches. Int key: `'core/verse'` exact | `'ns/*'` = name starts with `ns` (no slash check). String key: `'embed'=>'core/*'` = category + pattern, one string pattern per category (array -> TypeError). Applies to theme blocks too
- `core_block_include` arr|null, default null; when an array: returned as is (exact names, no `*`, theme blocks must be listed, `[]` = none) and exclude ignored
- Font library always off (`block_editor_settings_all` prio 10 sets `fontLibraryEnabled` false); re-enable with a later filter. No config key

# Blocks
sig: `final class Blocks extends Singleton` (`Fern\Core\Services\Gutenberg\Blocks`)
desc: registers ACF blocks from block.json folders, renders them through Views, collects their assets (prod)
---
## register
desc: on `init`, each path of `fern:gutenberg:blocks_register` (default `[]`): relative -> `<base>/<path>` with base = `fern:gutenberg:blocks_base_path` (`<root>/App/Blocks/`), `/abs` as is; folder without block.json skipped silently; `register_block_type($dir,['render_callback'=>[Blocks::class,'renderBlock']])`
ex:
```php
Filters::on('fern:gutenberg:blocks_register',fn(array $p):array=>[...$p,'hero','marketing/pricing']);
Filters::on('fern:gutenberg:render_block_view',fn(string $v):string=>'blocks/'.$v);
Filters::on('fern:gutenberg:block_categories',fn(array $c):array=>[...$c,['slug'=>'my-theme','title'=>'My theme','icon'=>'star-filled']]);
```
notes: ACF blocks only (block.json `acf` key); non-ACF block -> no name -> warning, nothing printed (register it yourself). Fern's render_callback overrides block.json `render`; `acf.renderCallback`/`acf.renderTemplate` override Fern's. Fern 3: raw block.json keys no longer copied on WP_Block_Type nor ACF's block array (`$blockType->acf`, `->apiVersion`, custom `preRenderCallback` gone; read `api_version`, `mode`, `post_types`); block.json `textdomain` now translated by WP. WP-CLI: Gutenberg not booted, blocks not registered
---
## renderBlock pipeline
sig: `static renderBlock($blockData=null): void` (ACF render_callback, echoes; non-array -> nothing)
1. `fern:gutenberg:pre_render_block` ([], str $blockName, ['blockName'=>..,'attrs'=>['data'=>..]]) -> arr merged over `$block['data']` (ACF raw values)
2. no `fields` key -> data wrapped `['fields'=>data]` (also written back to `$block['data']`)
3. default view = part after `/`, ucfirst (`acf/hero`->`Hero`); not a simple name (trailing `.php` ok) -> Logger::warning, nothing rendered
4. `fern:gutenberg:render_block_view` (str $view, arr $block) -> str
5. `fern:gutenberg:render_block_override` (null, str $defaultView, arr $block) -> str = HTML, no view render
6. `fern:gutenberg:render_block_data` (arr $data, arr $block, str $view) -> arr view data
7. `Views::renderBlockLater($view,$data,$then)` (= `Views::render($view,$data,true)` unless Remote parallel)
8. `fern:gutenberg:render_block_html` (str $html, arr $block) -> str (override HTML too)
notes: view gets data + `ctx`; for blocks `fern:core:views:data`/`result` run, `fern:core:views:ctx` does not. ACF raw values: call `get_fields()` in pre_render (ACF set up block meta) and return `['fields'=>...]`. Vanilla: block view read from `path` via render(), `blocks_path`/`Vanilla::renderBlock()` unused by Fern
ex:
```php
Filters::on('fern:gutenberg:render_block_override',fn(?string $h,string $v,array $b):?string=>$v==='Spacer'?'<div style="height:'.(int)($b['data']['fields']['height']??40).'px"></div>':$h);
```
---
## fern:gutenberg:render_block:html
desc: on WP `render_block` prio 10, EVERY block (core too): (str $html, arr $parsedBlock{blockName,attrs,innerBlocks..}) -> str. Not the same as `render_block_html`
---
## data store
- `static preRenderBlock(str $name, arr $data): arr` - store (merged) for the request, returns stored
- `registerBlockData(str $name, arr $data): void` / `getBlockData(str $name): arr` (instance)
- not passed to views by Fern: read back in `fern:gutenberg:render_block_data`
---
## getBlockName
sig: `static getBlockName(arr $attributes): str`
ret: `view` attr if set, else ucfirst(part after `/` of `name`), '' if none
---
## assets (prod only, `Fern::isDev()` false)
- WP `render_block` prio 50: queue unless `fern:gutenberg:assets:should_queue` (true, str $blockName, arr $block) false; name = getBlockName(attrs) -> `fern:gutenberg:assets:block_name` (str $name, arr $block), '' skips
- `fern:core:views:ctx` prio 50 (page views only): `$ctx['_assets']=['css'=>[url..],'js'=>[url..]]`; only blocks rendered before the page render
- manifest: `<root>/public/assets/assets-manifest.json` (`fern:gutenberg:manifest_path`, applied in constructor during defineConfig -> hook it in `App/_*.php`, not App::boot); `pages['/blocks/<Name>']` (case-insensitive) `styles[]{type:'external',src}` + `scripts[]{type:'external',value}`; URLs shared by all block pages (>=2 pages) left out
- missing manifest + queued block -> Exception 'Manifest file not found. Has Astro been built?'; block not in manifest -> Logger::info once per request
- cached in `blocks-manifest.php` (cache dir `wp-content/cache/fern/<hash>/` or `core.cache_dir`, opcache), rebuilt when manifest mtime/size change; unwritable dir -> persistent cache 1 day; `wp fern:cache:clear` deletes it. Fern 3: transient `_fern_blocks_manifest` and filter `fern:gutenberg:manifest_cache_key` removed
- instance API: `addAssets(str $type 'css'|'js', str $url)` (other type -> Exception), `queueBlock(str)`, `addBlockAssets(str)`, `handleQueue(): arr`, `getAssets(): arr`, `getManifest(): arr`
- own assets: `Filters::on('fern:gutenberg:assets:should_queue','__return_false')`

# Remote block render
- `Views::render($v,$d,true)` (blocks + shortcodes) cached 1 h in prod (key: view + all data incl ctx + URL + headers); dev never caches
- `fern:core:views:engines:remote_cache_ttl` (int 3600 with ext object cache else 0, str $view, arr $data) -> int, <1 = no cache
- `fern:core:views:engines:remote_parallel` (bool false) -> true: inside `the_content` (prio 8..9) uncached Fern-rendered blocks print `<!--fern:remote:…-->`, rendered together after do_blocks, then result + render_block_html filters; failed block -> '' + Logger::error
- `fern:core:views:engines:remote_timeout` (float 2.5) per request; parallel: one deadline per content
- `fern:core:views:engines:remote_headers` (arr ['Content-Type'=>'application/json']) -> part of cache key (send a build id)
- `Views::renderBlockLater(str $template, arr $data, callable(str):str $then): str` - placeholder or `$then(html)`; use in your own block render_callback
- WP `render_block` filters (incl `fern:gutenberg:render_block:html`) and parent blocks see the placeholder
- full details: views.md

# Shortcode
sig: `Shortcode::getInstance()->register(str $tag, arr $allowedArgs, str $viewTemplate, ?callable $augment=null): void`
desc: add_shortcode -> `Views::render($viewTemplate,['attrs'=>..,'content'=>..],true)`
params: tag:str:req|allowedArgs:str[]:req:kept attribute names, lowercase (WP lowercases)|viewTemplate:str:req|augment:callable(arr $attrs,str $content):arr:opt:merged over attrs
ex:
```php
Shortcode::getInstance()->register('button',['href','variant'],'blocks/Button');
Shortcode::getInstance()->register('latest_posts',['count'],'blocks/LatestPosts',fn(array $a,string $c):array=>['posts'=>get_posts(['numberposts'=>(int)($a['count']??3)])]);
```
pipeline: whitelist -> `fern:core:shortcode:attrs` (arr $attrs, str $tag, str $content) -> augment -> `fern:core:shortcode:data` (arr $data, str $tag) -> action `fern:core:shortcode:render` (str $tag, arr $data), printed output replaces the view -> `fern:core:shortcode:html` (str $html, str $tag, arr $data)
notes: attrs are strings; content raw ('' self-closing), nested shortcodes not expanded; Remote block cache applies; never parallel

# SEO
## Helmet::getCurrent
sig: `static getCurrent(): ?str` (`Fern\Core\Services\SEO\Helmet`)
ret: null = no supported plugin | '' = plugin without the PHP entry point Fern needs | HTML comment = unsupported plugin | head tags
detect (first wins): Yoast `WPSEO_VERSION` -> if fn `wpseo_head()` exists, buffer `do_action('wpseo_head')` then remove_all_actions | Rank Math `RANK_MATH_VERSION` -> if fn `rank_math_head()`, buffer `rank_math/head` then remove_all_actions | AIOSEO `AIOSEO_VERSION` -> class `AIOSEO\Plugin\Common\Main\Head`: `(new Head())->output()` | TSF `THE_SEO_FRAMEWORK_VERSION` -> `<title>`+`tsf()->print_seo_meta_tags()` | SEOPress `SEOPRESS_VERSION`, Squirrly `SQUIRRLY_SEO_VERSION`, Jetpack (class + `seo-tools` module) -> `<!-- X is not supported ... -->`
ex:
```php
use Fern\Core\Services\SEO\Helmet;
use Fern\Core\Services\Wordpress\Wordpress;
Filters::on('fern:core:views:ctx',function(array $ctx):array{if(is_admin()){return $ctx;}$ctx['seo']=Helmet::getCurrent()??'';$ctx['wp_head']=Wordpress::getHeadAsString();$ctx['wp_footer']=Wordpress::getFooterAsString();return $ctx;});
```
notes: no fern:* hook. Yoast 28.7 / Rank Math 1.0.280 define neither `wpseo_head()` nor `rank_math_head()` -> ''. Call once per request (Yoast/Rank Math callbacks removed: 2nd call ''). Call before getHeadAsString() or Yoast/Rank Math tags print twice; TSF and AIOSEO tags stay in wp_head (AIOSEO remove_action targets a new instance) -> print helmet or full head, not both. Needs the main query: call at render, not App::boot/init
---
## Wordpress::getHeadAsString / getFooterAsString
sig: `static getHeadAsString(): str` / `static getFooterAsString(): str` (`Fern\Core\Services\Wordpress\Wordpress`)
desc: buffer `wp_head()` / `wp_footer()` (enqueued assets, title-tag, plugin output, admin bar in footer)
notes: enqueue on `wp_enqueue_scripts` (fired by wp_head) before calling

# I18N
sig: `'i18n'=>['domain'=>'my-theme','languages_folder_path'=>__DIR__.'/languages']` (`Fern\Core\Services\I18N\I18N`)
desc: loads `<domain>-<locale>.mo` of one domain; no fern:* hook
- no `i18n` key or `[]` -> nothing. `domain` default `'fern'`; `languages_folder_path` default `<root>/languages`, trailing `/` stripped, created (wp_mkdir_p) when missing
- `after_setup_theme` prio 0: `WP_Textdomain_Registry::set_custom_path(domain, folder)` -> WP just-in-time loading (admin, REST, AJAX, cron, CLI, early `__()`, after switch_to_locale)
- once per request, first of `pll_language_defined` prio 0 (Polylang) | `wp` prio 20 (front only): `loadTextDomain(folder, domain)`
- lookup (fr_FR): `domain-fr_FR.mo` -> `domain-fr.mo` -> first glob `domain-fr_*.mo`; `.mo` must exist, WP 6.5+ loads sibling `.l10n.php` instead
- `static loadTextDomain(str $path, str $domain): void` - load another domain for `determine_locale()`
ex: `I18N::loadTextDomain(Fern::getRoot().'/languages/emails','my-theme-emails')`
notes: folder inside the active theme dir: WP JIT looks for `<locale>.mo` (`fr_FR.mo`), not `<domain>-<locale>.mo` -> keep it outside the theme dir. One configured domain

# Images
sig: `'core'=>['images'=>['disabled'=>bool,'settings'=>[...]]]` (`Fern\Core\Services\Wordpress\Images`)
desc: switches on WP image filters; validated at boot (InvalidArgumentException from defineConfig, site down); not booted under WP-CLI; no fern:* hook
- `disabled` bool false: true = every disable/prevent on AND whole `settings` ignored (jpeg_quality, custom_sizes too); non-bool -> "The 'disabled' option must be a boolean."
- `disable_image_sizes` bool: `intermediate_image_sizes_advanced` -> [] (custom sizes not generated either) + `big_image_size_threshold` false
- `disable_other_image_sizes` bool: remove `1536x1536`, `2048x2048` on init
- `disable_image_editing` bool: `wp_image_editors` -> [] (no editor = no size generated, no crop/rotate)
- `remove_default_image_sizes` bool: drop thumbnail, medium, medium_large, large from generation (names stay in editor list)
- `disable_responsive_images` bool: `max_srcset_image_width` -> 1 (no srcset)
- `prevent_image_resizes_on_upload` bool: empties metadata `sizes` after WP wrote the files (orphan files on disk)
- `jpeg_quality` int 0-100: `jpeg_quality` filter prio 10 (always hooked); unset -> WP's (82 or its filters). Fern 3: no longer forced to 100; `'jpeg_quality'=>100` keeps Fern 2 output. WebP/AVIF: `wp_editor_set_quality`
- `custom_sizes` `name=>['width'=>int,'height'=>int,'crop'=>bool=false,'label'=>str]`: add_image_size on after_setup_theme + `image_size_names_choose` (label default ucfirst(name, `_`->space)); width+height required (0 = no limit); crop bool only (positions array refused)
- errors: "The '<setting>' option must be a boolean." | "JPEG quality must be an integer between 0 and 100." | "Invalid custom size configuration for '<name>', both width and height must be set." | "The 'crop' option for '<name>' must be a boolean."
- new settings apply to new uploads; `wp media regenerate` runs without Fern's images config
