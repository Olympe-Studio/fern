# cli

Registered by Fern::defineConfig() when WP_CLI is defined (`FernCLI::boot()`); commands run after WordPress loads.

## fern:controller create
sig: `wp fern:controller create <name> <handle> [--subdir=<subdir>] [--create-page] [--light]`
desc: Generate a controller from Fern's template

### args
- name:str:req:class name; a trailing `Controller`/`controller`/`CONTROLLER` is removed, then `Controller` appended
- handle:str:req:written as is in `$handle` (page ID|post type|taxonomy|archive_*|_default|_404|admin slug), or `page`
- not exactly two args -> error

### opts
- --subdir:str:opt:subfolder of App/Controllers/ (first letter uppercased), also the namespace segment (`App\Controllers\<Subdir>`)
- --create-page:flag:opt:with handle `page`, create the page without asking
- --light:flag:opt:template with handle() only

### handle `page`
inserts a published page titled `<name>` (wp_insert_post) and writes its ID as the handle; without --create-page asks first (answer no -> WP-CLI exits); insert failure -> error

### examples
```bash
# Post type controller
wp fern:controller create Product product

# Page created and wired
wp fern:controller create Contact page --create-page

# Subdirectory: App/Controllers/Admin/DashboardController.php, namespace App\Controllers\Admin
wp fern:controller create Dashboard dashboard --subdir=Admin

# Minimal template
wp fern:controller create Simple post --light

# Taxonomy
wp fern:controller create ProductCategory product_cat

# Archive
wp fern:controller create ProductArchive archive_product
```

### output
Creates: `<root>/App/Controllers/[Subdir/]<Name>Controller.php` (folders created 0755); file exists -> error, nothing written
note: pass the name in PascalCase: the class is `ucfirst(<name>)Controller` but the file keeps the name as typed, and Fern skips a file whose class is not named after it

### templates
both: `class <Name>Controller extends Singleton implements Controller`, `$handle` = <handle>, handle() returns `new Reply(200, Views::render('<Name>', []))`
full (default): + `#[Action] sayHelloWorld` (JSON `{message:"Hello, <greeting>!"}`, arg `greeting`) and `#[Action] #[RequireCapabilities(['manage_options'])] optionsManagerOnlyAction`
light (--light): handle() only
admin controller: add `use AdminController;` + configure() by hand (controllers.md)

## fern:routes
sig: `wp fern:routes`
desc: Rescans App/Controllers (shows the code even if the routes cache is stale; does not write the cache) and prints `<n> controllers in <dir>:` then one row per controller: Handle, Type (view|admin|default|_404), Controller class, Actions (`-` if none), sorted by type then handle; then `Warning:` lines
warns (prod too): class in the folder not implementing Controller (abstract classes, traits skipped) | file whose class is not named after it (Fern skips the file) | handle declared by 2+ controllers of one type (only one gets requests) | no `_default` controller
notes: dev logs the first three via Logger::warning on each rescan (after a controller file changes); missing public static $handle or not extending Singleton -> error, nothing listed

## fern:cache:warm
sig: `wp fern:cache:warm`
desc: Scans App, writes the routes cache (`routes.php`) and `includes.php` (App/_*.php files) in the cache folder: `core.cache_dir` config, default `WP_CONTENT_DIR/cache/fern/<first 12 hex of md5(root)>/`
notes: prod: includes.php only rebuilt when missing (new App/_*.php not loaded until warm; deleted ones skipped by is_file); run at deploy, once the new code is in place and before PHP-FPM restarts (opcache with validate_timestamps=0 keeps old files until then); error when the folder is not writable (requests then keep the data in the persistent cache for a day and log a warning once a day)

## fern:cache:clear
sig: `wp fern:cache:clear`
desc: Deletes `routes.php`, `includes.php`, `blocks-manifest.php` and their persistent-cache copies; prints how many files were deleted; next request regenerates them
notes: restart PHP-FPM after it when opcache never revalidates; `blocks-manifest.php` = blocks build manifest (filter `fern:gutenberg:manifest_path`) + CSS/JS of each block, rewritten by the first request after the manifest's mtime or size changes
