<?php

declare(strict_types=1);

namespace Fern\Core\Services\Gutenberg;

use Exception;
use Fern\Core\Factory\Singleton;
use Fern\Core\Fern;
use Fern\Core\Logger\Logger;
use Fern\Core\Services\Views\Views;
use Fern\Core\Utils\GeneratedFiles;
use Fern\Core\Utils\JSON;
use Fern\Core\Utils\Types;
use Fern\Core\Wordpress\Events;
use Fern\Core\Wordpress\Filters;
use Throwable;

/**
 * Gutenberg Blocks helper service.
 *
 * This service centralises registration, data handling and asset
 * management for Gutenberg blocks defined in the theme.
 * All the Astro-related rendering logic has been purposefully left out
 * to keep this class single-responsibility and framework-agnostic.
 */
final class Blocks extends Singleton {
  /**
   * Default relative path to the build manifest. Can be overridden via the
   * `fern:gutenberg:manifest_path` filter.
   */
  private const DEFAULT_MANIFEST_PATH = '/public/assets/assets-manifest.json';

  /**
   * Registered per-block custom data store.
   *
   * @var array<string, array<string,mixed>>
   */
  protected array $dataStore = [];

  /**
   * Track blocks that already had their assets processed.
   * The key is the block path, the value is just a boolean flag.
   *
   * @var array<string,bool>
   */
  protected array $processedBlocks = [];

  /**
   * Queue of blocks that need asset processing.
   *
   * @var array<string>
   */
  protected array $queuedBlocks = [];

  /**
   * Final list of CSS / JS urls to enqueue on the front-end.
   *
   * @var array<string, array<string>> {css:[], js:[]}
   */
  protected array $assets = [
    'css' => [],
    'js' => [],
  ];

  /**
   * Absolute path to the manifest file.
   */
  protected string $manifestPath;

  /**
   * Cached manifest content.
   *
   * @var array<string,mixed>|null
   */
  protected ?array $manifest = null;

  /**
   * The external CSS / JS urls of each block page of the manifest, without the shared ones, keyed by lower-case path.
   *
   * @var array<string, array{css: array<string>, js: array<string>}>
   */
  private array $blockAssets = [];

  public function __construct() {
    parent::__construct();

    // Allow consumers to override where the build manifest is located.
    $defaultPath = untrailingslashit(Fern::getRoot()) . self::DEFAULT_MANIFEST_PATH;
    $this->manifestPath = Types::getSafeString(Filters::apply('fern:gutenberg:manifest_path', $defaultPath));
  }

  /* --------------------------------------------------------------------- */
  /* Bootstrapping                                                         */
  /* --------------------------------------------------------------------- */

  /**
   * Register WP hooks to bootstrap the blocks logic.
   */
  public static function boot(): void {
    $self = self::getInstance();

    // Block categories.
    Filters::on('block_categories_all', [$self, 'addBlockCategories'], 10, 1);

    // Disable font library in editor.
    Filters::on('block_editor_settings_all', [$self, 'disableFontLibrary'], 10, 1);

    // Register blocks on init.
    Events::on('init', [$self, 'registerBlocks'], 10, 0);

    // Misc. filters.
    Filters::on('render_block', [$self, 'filterRenderBlock'], 10, 2);

    // Collect assets for active blocks & inject them into Timber context.
    Filters::on('render_block', [$self, 'collectAssetsOnRender'], 50, 3);
    Filters::on('fern:core:views:ctx', [$self, 'addAssetsToContext'], 50, 1);
  }

  /* --------------------------------------------------------------------- */
  /* Editor utilities                                                      */
  /* --------------------------------------------------------------------- */

  /**
   * Disable the Gutenberg font library.
   *
   * @param array<string,mixed> $settings Block editor settings.
   *
   * @return array<string,mixed>
   */
  public function disableFontLibrary(array $settings): array {
    $settings['fontLibraryEnabled'] = false;

    return $settings;
  }

  /**
   * Add the custom block categories used by the theme.
   *
   * @param array<int, array<string,string>> $categories Existing categories.
   *
   * @return array<int, array<string,string>>
   */
  public function addBlockCategories(array $categories): array {
    /**
     * Filter: fern:gutenberg:block_categories
     *
     * Allows themes/apps to inject additional Gutenberg block categories.
     *
     * @param array<int, array<string,string>> $categories Current list.
     */
    $result = Filters::apply('fern:gutenberg:block_categories', $categories);
    $result = is_array($result) ? $result : $categories;

    /** @var array<int, array<string, string>> $result */
    return $result;
  }

  /* --------------------------------------------------------------------- */
  /* Block registration                                                    */
  /* --------------------------------------------------------------------- */

  /**
   * Register all theme blocks.
   */
  public function registerBlocks(): void {
    // Base directory can be altered via filter.
    $basePath = untrailingslashit(
        Types::getSafeString(
            Filters::apply(
                'fern:gutenberg:blocks_base_path',
                trailingslashit(Fern::getRoot()) . 'App/Blocks',
            ),
        ),
    );

    /**
     * Filter: fern:gutenberg:blocks_register
     *
     * Return an array of block directories to register. Each entry can be
     *  – A path relative to the base directory defined above.
     *  – An absolute path to the block folder.
     *
     * @param array<int,string> $paths
     */
    $paths = Filters::apply('fern:gutenberg:blocks_register', []);
    $paths = is_array($paths) ? $paths : [];

    foreach ($paths as $dir) {
      $dir = Types::getSafeString($dir);
      $dir = str_starts_with($dir, '/') ? $dir : trailingslashit($basePath) . ltrim($dir, '/');
      $this->registerBlockPath($dir);
    }
  }

  /* --------------------------------------------------------------------- */
  /* Render helpers                                                        */
  /* --------------------------------------------------------------------- */

  /**
   * Inject custom CSS class to core/group blocks when rendered.
   *
   * @param string              $html  Rendered HTML.
   * @param array<string,mixed> $block Block data.
   */
  public function filterRenderBlock(string $html, array $block): string {
    /**
     * Filter: fern:gutenberg:render_block:html
     *
     * Gives the application a chance to alter the rendered HTML before it is
     * returned to WordPress.
     */
    return Types::getSafeString(Filters::apply('fern:gutenberg:render_block:html', $html, $block));
  }

  /* --------------------------------------------------------------------- */
  /* Public API – data helpers                                             */
  /* --------------------------------------------------------------------- */

  /**
   * Register custom data to pass to a block during render.
   *
   * @param array<string,mixed> $data
   */
  public function registerBlockData(string $name, array $data): void {
    $current = $this->dataStore[$name] ?? [];
    $this->dataStore[$name] = [
      ...$current,
      ...$data,
    ];
  }

  /**
   * Retrieve the data registered for a given block.
   *
   * @return array<string,mixed>
   */
  public function getBlockData(string $name): array {
    return $this->dataStore[$name] ?? [];
  }

  /**
   * Static helper apps call to register contextual data for a block before it renders.
   *
   * @param array<string,mixed> $data
   *
   * @return array<string,mixed>
   */
  public static function preRenderBlock(string $name, array $data): array {
    self::getInstance()->registerBlockData($name, $data);

    return self::getInstance()->getBlockData($name);
  }

  /* --------------------------------------------------------------------- */
  /* Asset handling                                                        */
  /* --------------------------------------------------------------------- */

  /**
   * Queue a block so that its assets can later be collected via handleQueue().
   */
  public function queueBlock(string $name): void {
    $name = strtolower($name);

    if (!in_array($name, $this->queuedBlocks, true)) {
      $this->queuedBlocks[] = $name;
    }
  }

  /**
   * Process the queued blocks and return the consolidated asset list.
   *
   * @return array<string, array<string>>
   */
  public function handleQueue(): array {
    foreach ($this->queuedBlocks as $name) {
      $this->addBlockAssets($name);
    }

    return $this->assets;
  }

  /**
   * Add an asset URL to the collection.
   */
  public function addAssets(string $type, string $url): void {
    if (!in_array($type, ['css', 'js'], true)) {
      throw new Exception('Invalid asset type. Must be css or js.');
    }

    if (!in_array($url, $this->assets[$type], true)) {
      $this->assets[$type][] = $url;
    }
  }

  /**
   * Retrieve the collected assets list.
   *
   * @return array<string, array<string>>
   */
  public function getAssets(): array {
    return $this->assets;
  }

  /**
   * Return the manifest, loading it if needed.
   *
   * @return array<string,mixed>
   */
  public function getManifest(): array {
    if (is_null($this->manifest)) {
      $this->loadManifest();
    }

    return $this->manifest ?? [];
  }

  /**
   * Add CSS / JS assets for a given block based on the manifest.
   */
  public function addBlockAssets(string $blockName): void {
    $path = '/blocks/' . strtolower($blockName);

    // Skip if already processed.
    if (isset($this->processedBlocks[$path])) {
      return;
    }

    $this->getManifest();
    // Processed even when absent from the manifest, so it is logged once.
    $this->processedBlocks[$path] = true;

    if (!isset($this->blockAssets[$path])) {
      Logger::info('Block not found in manifest: ' . $path);

      return;
    }

    foreach ($this->blockAssets[$path]['css'] as $url) {
      $this->addAssets('css', $url);
    }

    foreach ($this->blockAssets[$path]['js'] as $url) {
      $this->addAssets('js', $url);
    }
  }

  /* --------------------------------------------------------------------- */
  /* Misc helpers                                                          */
  /* --------------------------------------------------------------------- */

  /**
   * Retrieve the block name from Gutenberg attributes.
   *
   * @param array<string,mixed> $attributes
   */
  public static function getBlockName(array $attributes): string {
    if (!isset($attributes['view'])) {
      if (!isset($attributes['name'])) {
        return '';
      }

      $namespaced = Types::getSafeString($attributes['name']);
      $parts = array_map('ucfirst', explode('/', $namespaced));

      return count($parts) === 1 ? $parts[0] : $parts[1];
    }

    return Types::getSafeString($attributes['view']);
  }

  /**
   * Hooked on `render_block` to queue assets for blocks actually present on the page.
   *
   * @param string              $html  Original HTML.
   * @param array<string,mixed> $block Block array.
   *
   * @return string Unchanged HTML.
   */
  public function collectAssetsOnRender(string $html, array $block): string {
    if (Fern::isDev()) {
      return $html;
    }

    $blockName = $block['blockName'] ?? '';

    // Give apps a chance to skip / transform the collection logic.
    $shouldQueue = Types::getSafeBool(Filters::apply('fern:gutenberg:assets:should_queue', true, $blockName, $block));

    if (!$shouldQueue) {
      return $html;
    }

    $attrs = $block['attrs'] ?? [];
    $attrs = is_array($attrs) ? $attrs : [];
    /** @var array<string, mixed> $attrs */
    $name = self::getBlockName($attrs);

    /** @var string $name */
    $name = Filters::apply('fern:gutenberg:assets:block_name', $name, $block);

    if ($name !== '') {
      $this->queueBlock($name);
    }

    return $html;
  }

  /**
   * Inject collected CSS/JS URLs into the Timber context so views can enqueue them.
   *
   * @param array<string,mixed> $ctx Existing context.
   *
   * @return array<string,mixed>
   */
  public function addAssetsToContext(array $ctx): array {
    if (Fern::isDev()) {
      return $ctx;
    }

    $ctx['_assets'] = $this->handleQueue();

    return $ctx;
  }

  /* --------------------------------------------------------------------- */
  /* Rendering for ACF blocks                                             */
  /* --------------------------------------------------------------------- */

  /**
   * Default ACF render_callback referenced by block.json files. Outputs HTML, or a placeholder replaced with it right
   * after `do_blocks()` when the Remote engine renders the blocks of a content in parallel.
   * Applications can completely override the rendering by hooking
   * `fern:gutenberg:render_block_override` and returning a non-null string.
   *
   * @param array<string,mixed>|null $blockData Data provided by ACF.
   */
  public static function renderBlock($blockData = null): void {
    if (!is_array($blockData)) {
      return;
    }

    $blockName = $blockData['name'] ?? '';
    // Run pre-render hook on-the-fly so consumers can inject extra data.
    $hookAttributes = [
      'blockName' => $blockName,
      'attrs' => [
        'data' => $blockData['data'] ?? [],
      ],
    ];

    $preData = Filters::apply('fern:gutenberg:pre_render_block', [], $blockName, $hookAttributes);

    if (is_array($preData) && $preData !== []) {
      $existingData = $blockData['data'] ?? [];
      $existingData = is_array($existingData) ? $existingData : [];
      $blockData['data'] = [
        ...$existingData,
        ...$preData,
      ];
    }

    $attrs = $blockData['data'] ?? [];
    $attrs = is_array($attrs) ? $attrs : [];

    // Always expose ACF field values under a `fields` key for consistency.
    if (!array_key_exists('fields', $attrs)) {
      $blockData['data'] = ['fields' => $attrs];
      $attrs = $blockData['data'];
    }

    // Derive view name using helper, but let apps override completely.
    $nameAttrs = ['name' => $blockName] + $attrs;
    /** @var array<string, mixed> $nameAttrs */
    $defaultView = ucfirst(self::getBlockName($nameAttrs));

    // Only a simple name may pick the view of a block, with the `.php` extension the Vanilla engine takes off.
    if (!Views::isSimpleName(str_ends_with($defaultView, '.php') ? substr($defaultView, 0, -4) : $defaultView)) {
      Logger::warning('Block not rendered: its view name is not a simple name', ['block' => $blockName, 'view' => $defaultView]);

      return;
    }

    $view = Types::getSafeString(Filters::apply('fern:gutenberg:render_block_view', $defaultView, $blockData));

    /** @var string|null $html */
    $html = Filters::apply('fern:gutenberg:render_block_override', null, $defaultView, $blockData);

    $data = Filters::apply('fern:gutenberg:render_block_data', $attrs, $blockData, $view);
    $data = is_array($data) ? $data : [];
    /** @var array<string, mixed> $data */

    // Allow last-minute modification of produced HTML.
    $finish = static fn (string $html): string => Types::getSafeString(Filters::apply('fern:gutenberg:render_block_html', $html, $blockData));

    // A block of a content may wait for one parallel round with the others: it prints a placeholder until then.
    echo is_string($html) ? $finish($html) : Views::renderBlockLater($view, $data, $finish);
  }

  /**
   * Helper to register a block from its metadata folder: WordPress reads its block.json, Fern only provides the render.
   */
  protected function registerBlockPath(string $dir): void {
    if (file_exists(trailingslashit($dir) . 'block.json')) {
      register_block_type($dir, ['render_callback' => [self::class, 'renderBlock']]);
    }
  }

  /**
   * Load the manifest and the assets of each block: from a generated PHP file, kept by opcache, while the manifest file
   * has not changed, else from the manifest file, then written to that PHP file for the next requests.
   */
  protected function loadManifest(): void {
    if (!is_file($this->manifestPath)) {
      throw new Exception('Manifest file not found. Has Astro been built?');
    }

    // The build of the manifest, from a single stat: PHP keeps it for filesize().
    $build = [$this->manifestPath, filemtime($this->manifestPath), filesize($this->manifestPath)];
    $file = GeneratedFiles::path(GeneratedFiles::BLOCKS_MANIFEST);

    try {
      $cached = is_readable($file) ? include $file : null;
    } catch (Throwable) {
      $cached = null;
    }

    // A cache folder PHP cannot write: the data is in the persistent cache.
    if (!is_array($cached) || ($cached['build'] ?? null) !== $build) {
      $cached = GeneratedFiles::fallback(GeneratedFiles::BLOCKS_MANIFEST);
    }

    if (!is_array($cached) || ($cached['build'] ?? null) !== $build) {
      $manifest = $this->readManifest();
      $pages = $manifest['pages'] ?? [];
      $cached = ['build' => $build, 'manifest' => $manifest, 'blocks' => $this->indexBlockAssets(is_array($pages) ? $pages : [])];
      GeneratedFiles::write(GeneratedFiles::BLOCKS_MANIFEST, "<?php\n\n// Generated by Fern from the build manifest of the blocks. DO NOT MODIFY.\n\nreturn " . self::export($cached) . ";\n", $cached);
    }

    /** @var array{manifest: array<string, mixed>, blocks: array<string, array{css: array<string>, js: array<string>}>} $cached */
    $this->manifest = $cached['manifest'];
    $this->blockAssets = $cached['blocks'];
  }

  /**
   * Read and decode the manifest file.
   *
   * @return array<string, mixed>
   */
  private function readManifest(): array {
    $manifestContent = file_get_contents($this->manifestPath);

    if ($manifestContent === false) {
      throw new Exception('Unable to read manifest file.');
    }

    $decoded = JSON::decode($manifestContent, true);
    /** @var array<string, mixed> $manifest */
    $manifest = is_array($decoded) ? $decoded : [];

    return $manifest;
  }

  /**
   * The PHP code of a value decoded from JSON (an array, a string, a number, a boolean or null).
   */
  private static function export(mixed $value): string {
    if (is_array($value)) {
      $items = [];

      foreach ($value as $key => $item) {
        $items[] = self::export($key) . ' => ' . self::export($item);
      }

      return '[' . implode(', ', $items) . ']';
    }

    return is_string($value) ? "'" . addcslashes($value, "'\\") . "'" : (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
  }

  /**
   * The external assets of each block page of the manifest, keyed by lower-case path, leaving out the shared ones.
   *
   * @param array<mixed> $pages The pages of the manifest
   *
   * @return array<string, array{css: array<string>, js: array<string>}>
   */
  private function indexBlockAssets(array $pages): array {
    $sharedCss = $this->sharedAssets($pages, 'css');
    $sharedJs = $this->sharedAssets($pages, 'js');
    $blocks = [];

    foreach (array_change_key_case($pages, CASE_LOWER) as $path => $page) {
      if (!is_array($page) || !str_starts_with((string) $path, '/blocks/')) {
        continue;
      }

      $styles = $page['styles'] ?? [];
      $scripts = $page['scripts'] ?? [];
      $blocks[(string) $path] = [
        'css' => array_values(array_diff($this->externalAssets(is_array($styles) ? $styles : [], 'css'), $sharedCss)),
        'js' => array_values(array_diff($this->externalAssets(is_array($scripts) ? $scripts : [], 'js'), $sharedJs)),
      ];
    }

    return $blocks;
  }

  /**
   * The external asset URLs of the given type in a list of manifest entries.
   *
   * @param array<mixed> $items
   *
   * @return array<string>
   */
  private function externalAssets(array $items, string $type): array {
    $key = $type === 'css' ? 'src' : 'value';
    $urls = [];

    foreach ($items as $item) {
      if (is_array($item) && ($item['type'] ?? '') === 'external' && isset($item[$key]) && is_string($item[$key])) {
        $urls[] = $item[$key];
      }
    }

    return $urls;
  }

  /**
   * The external assets of the given type that every block page of the manifest loads (the shared bundle). None
   * while fewer than two block pages load such assets, since nothing tells them apart then.
   *
   * @param array<mixed> $pages The pages of the manifest
   *
   * @return array<string>
   */
  private function sharedAssets(array $pages, string $type): array {
    $lists = [];

    foreach ($pages as $path => $page) {
      if (!is_array($page) || !str_starts_with((string) $path, '/blocks/')) {
        continue;
      }

      $entries = $page[$type === 'css' ? 'styles' : 'scripts'] ?? [];
      $urls = $this->externalAssets(is_array($entries) ? $entries : [], $type);

      if ($urls !== []) {
        $lists[] = $urls;
      }
    }

    return count($lists) > 1 ? array_values(array_intersect(...$lists)) : [];
  }
}
