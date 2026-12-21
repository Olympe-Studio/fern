# cli

## fern:controller create
sig: `wp fern:controller create <name> <handle> [--subdir=<subdir>] [--create-page] [--light]`
desc: Generate controller boilerplate

### args
- name:str:req:controller class name (without 'Controller' suffix)
- handle:str:req:page ID|post type|taxonomy|archive_*|page

### opts
- --subdir:str:opt:subdirectory in App/Controllers/
- --create-page:flag:opt:create WP page when handle=page
- --light:flag:opt:minimal template without example actions

### examples
```bash
# Post type controller
wp fern:controller create Product product

# Page with auto-create
wp fern:controller create Contact page --create-page

# Subdirectory
wp fern:controller create Dashboard settings --subdir=Admin

# Minimal template
wp fern:controller create Simple post --light

# Taxonomy
wp fern:controller create ProductCategory product_cat

# Archive
wp fern:controller create ProductArchive archive_product
```

### output
Creates: `src/App/Controllers/[Subdir/]<Name>Controller.php`

### handle types
- `42` - page ID
- `product` - post type
- `product_cat` - taxonomy
- `archive_product` - post type archive
- `page` - creates new WP page (with --create-page)
- `_default` - fallback
- `_404` - not found

### templates
Full (default): includes example actions + RequireCapabilities; sayHelloWorld replies JSON `{message:"Hello, <greeting>!"}`
Light (--light): minimal handle() only

### notes
- Auto-removes 'Controller' suffix from name
- Creates subdirs if needed
- Errors if controller exists

## fern:routes
sig: `wp fern:routes`
desc: Rescans App/Controllers (shows the code even if the routes cache is stale) and prints one line per controller: handle, type (view|admin|default|_404), class, actions (`-` if none); then `Warning:` lines
warns (prod too): class in the folder not implementing Controller (abstract classes, traits skipped) | file whose class is not named after it (Fern skips the file) | handle declared by 2+ controllers of one type (only one gets requests) | no `_default` controller
notes: dev logs the first three via Logger::warning on each rescan (after a controller file changes); in dev (command and logs) also one line per action without `#[Action]` (file:line), to mark before 3.0; missing static $handle or not extending Singleton -> error, nothing listed

## fern:cache:warm
sig: `wp fern:cache:warm`
desc: Scans App, writes the routes cache (`routes.php`) and `includes.php` (App/_*.php files) in the cache folder: `core.cache_dir` config, default `WP_CONTENT_DIR/cache/fern/<12 hex of md5(root)>/`
notes: run at deploy, before PHP-FPM restarts (opcache with validate_timestamps=0 keeps old files until then); errors when the folder is not writable

## fern:cache:clear
sig: `wp fern:cache:clear`
desc: Deletes `routes.php`, `includes.php`, `blocks-manifest.php` and their persistent-cache copies; next request regenerates them
notes: restart PHP-FPM after it when opcache never revalidates; `blocks-manifest.php` = blocks build manifest (filter `fern:gutenberg:manifest_path`) + CSS/JS of each block, rewritten by the first request after the manifest's mtime or size changes
