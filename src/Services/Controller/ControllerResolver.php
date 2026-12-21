<?php

declare(strict_types=1);

namespace Fern\Core\Services\Controller;

use Fern\Core\Errors\ControllerRegistration;
use Fern\Core\Factory\Singleton;
use Fern\Core\Logger\Logger;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Utils\GeneratedFiles;
use Fern\Core\Utils\Types;
use Fern\Core\Wordpress\Events;
use Fern\Core\Wordpress\Filters;
use ReflectionClass;
use ReflectionMethod;
use Fern\Core\Fern;

/**
 * @phpstan-type ControllerRegistry array{
 *   view: array<string, class-string<Controller>>,
 *   admin: array<string, class-string<Controller>>,
 *   default: ?class-string<Controller>,
 *   _404: ?class-string<Controller>
 * }
 * @phpstan-type ControllerRegistryEntry array{
 *   type: string,
 *   handle: string,
 *   traits: array<int, string>,
 *   actions: array<int, string>,
 *   file_path: string,
 *   file_mtime: int
 * }
 */
class ControllerResolver extends Singleton {
  /** @var string Prefix for controller handles to avoid problems with numeric values */
  private const PREFIX = 'c_';

  /** @var string Constant for view type controllers */
  private const TYPE_VIEW = 'view';

  /** @var string Constant for admin type controllers */
  private const TYPE_ADMIN = 'admin';

  /** @var string Constant for widget type controllers */
  private const TYPE_WIDGET = 'widget';

  /** @var string Constant for default type controller */
  private const TYPE_DEFAULT = 'default';

  /** @var string Constant for 404 type controller */
  private const TYPE_404 = '_404';

  /** @var ControllerRegistry */
  private array $controllers;

  /**
   * Cache of ReflectionClass instances for discovered controllers.
   *
   * @var array<string, ReflectionClass<object>>
   */
  private array $reflectionCache = [];

  /**
   * @var array<string, string> Controller type cache for production
   */
  private static array $controllerTypeCache = [];

  /** @var string The routes cache of Fern 2, in the theme: ignored, and deleted when a new cache is written */
  private const LEGACY_CACHE_FILE = '/App/_routes_cache.fern.php';

  /** @var string Cache file path */
  private string $cacheFilePath;

  /**
   * @var array<string, ControllerRegistryEntry> Complete controller registry with actions
   */
  private static array $controllerRegistry = [];

  /**
   * @var bool Whether the registry has been loaded from cache file
   */
  private static bool $registryLoaded = false;

  /**
   * @var bool Whether boot() ran: the resolver then also registers, in development, the controllers declared elsewhere
   */
  private static bool $booted = false;

  /**
   * @var array<string, int> Files the scanned controllers are built from (classes, parents, traits) and the controller directories, with their mtimes
   */
  private array $dependencies = [];

  /**
   * @var array<int, string> Wiring mistakes the last scan of the controllers folder found
   */
  private array $diagnostics = [];

  public function __construct() {
    parent::__construct();

    $this->controllers = [
      self::TYPE_VIEW => [],
      self::TYPE_ADMIN => [],
      self::TYPE_WIDGET => [],
      self::TYPE_DEFAULT => null,
      self::TYPE_404 => null,
    ];

    $this->cacheFilePath = GeneratedFiles::path(GeneratedFiles::ROUTES);

    // Auto-load registry in BOTH development and production
    $this->autoLoadRegistry();

    // In development, when the registry was not loaded from the cache, also register the controllers declared elsewhere
    if (self::$booted && Fern::isDev() && (self::$controllerRegistry === [] || !self::$registryLoaded)) {
      foreach (get_declared_classes() as $className) {
        $this->processClass($className);
      }
    }
  }

  /**
   * Loads the registry from the routes cache when it is fresh, else scans the controllers and rewrites the cache.
   */
  private function autoLoadRegistry(): void {
    // In development, a framework or controller file newer than the cache also makes it stale.
    if ((!Fern::isDev() || $this->isCacheFresh()) && $this->loadRegistryFromCacheFile()) {
      return;
    }

    // A cache folder PHP cannot write: the routes are in the persistent cache.
    if (!Fern::isDev() && $this->loadRegistry(GeneratedFiles::fallback(GeneratedFiles::ROUTES))) {
      return;
    }

    $this->scanAndCacheControllers();
    $this->generateCacheFile();
  }

  /**
   * Whether no framework or controller file is newer than the routes cache (development only).
   */
  private function isCacheFresh(): bool {
    if (!file_exists($this->cacheFilePath)) {
      return false;
    }

    $cacheTime = filemtime($this->cacheFilePath);
    if ($cacheTime === false) {
      // @codeCoverageIgnoreStart
      // Defensive: the path's existence is confirmed at line 129, so filemtime
      // only fails on a filesystem-level stat error that cannot be induced in-process.
      return false;
      // @codeCoverageIgnoreEnd
    }

    // Only perform expensive file checking in development
    $controllerDir = self::controllersDir();
    if (!is_dir($controllerDir)) {
      return true; // No controllers directory, cache is valid
    }

    // Use a more efficient approach: check only a few key files first
    foreach ($this->frameworkFiles() as $file) {
      if (file_exists($file) && filemtime($file) > $cacheTime) {
        return false; // Framework files changed
      }
    }

    // Only scan controller directory if critical files are unchanged
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($controllerDir, \RecursiveDirectoryIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
      /** @var \SplFileInfo $file */
      if ($file->isFile() && $file->getExtension() === 'php') {
        if ($file->getMTime() > $cacheTime) {
          return false; // Found newer controller file
        }
      }
    }

    return true;
  }

  /**
   * The folder Fern scans for controllers: `App/Controllers` under the root of the theme.
   */
  public static function controllersDir(): string {
    return Fern::getRoot() . '/App/Controllers';
  }

  /**
   * Framework files whose change invalidates the routes cache in development.
   *
   * @return array<int, string>
   */
  private function frameworkFiles(): array {
    return [__FILE__, dirname(__DIR__, 2) . '/Fern.php'];
  }

  /**
   * Scan and cache all controllers with their actions
   */
  private function scanAndCacheControllers(): void {
    self::$controllerRegistry = [];
    $this->dependencies = [];
    $this->diagnostics = [];

    // Scan controller files directly from filesystem
    $controllerDir = self::controllersDir();
    if (!is_dir($controllerDir)) {
      return; // No controllers directory
    }

    $this->dependencies[$controllerDir] = (int) filemtime($controllerDir);
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($controllerDir, \RecursiveDirectoryIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($iterator as $file) {
      /** @var \SplFileInfo $file */
      if ($file->isDir()) {
        $this->dependencies[$file->getPathname()] = (int) $file->getMTime();
      } elseif ($file->getExtension() === 'php') {
        $this->processControllerFile($file->getPathname());
      }
    }

    $this->findSharedHandles();

    if (Fern::isDev()) {
      foreach ($this->diagnostics as $diagnostic) {
        Logger::warning($diagnostic);
      }
    }
  }

  /**
   * Notes the handles that several scanned controllers of the same type declare: only one of them gets the requests.
   */
  private function findSharedHandles(): void {
    $byRoute = [];

    foreach (self::$controllerRegistry as $className => $info) {
      $byRoute["{$info['type']} {$info['handle']}"][] = "{$className} ({$info['file_path']})";
    }

    foreach ($byRoute as $route => $controllers) {
      if (count($controllers) > 1) {
        $handle = explode(' ', $route, 2)[1];
        $this->diagnostics[] = 'Controllers ' . implode(' and ', $controllers) . " declare the same handle `{$handle}`: Fern routes it to one of them only. Give each controller its own handle.";
      }
    }
  }

  /**
   * Source files a class is built from: its own file, its traits and its parents, recursively.
   *
   * @param ReflectionClass<object> $class
   *
   * @return array<string, int>
   */
  private function sourceFiles(ReflectionClass $class): array {
    $fileName = $class->getFileName();
    $files = $fileName === false ? [] : [$fileName => (int) filemtime($fileName)];

    foreach ($class->getTraits() as $trait) {
      $files += $this->sourceFiles($trait);
    }

    $parent = $class->getParentClass();

    return $parent === false ? $files : $files + $this->sourceFiles($parent);
  }

  /**
   * Process a controller file and extract class information
   */
  private function processControllerFile(string $filePath): void {
    // Load the controller file
    require_once $filePath;

    // Extract class name from file path
    $className = $this->extractClassNameFromFile($filePath);

    // Process the class if it exists
    if (class_exists($className)) {
      $this->processClassWithActions($className);
    } elseif (!trait_exists($className, false) && !interface_exists($className, false)) {
      $declared = $this->classesDeclaredIn($filePath);
      $this->diagnostics[] = "{$filePath} declares " . ($declared === [] ? 'no class' : implode(', ', $declared)) . ", not {$className}: Fern looks for the class named after its file and skips this file. Rename the class or the file.";
    }
  }

  /**
   * The classes a file declares, to name them when none is named after the file.
   *
   * @return array<int, string>
   */
  private function classesDeclaredIn(string $filePath): array {
    $path = (string) realpath($filePath);

    return array_values(array_filter(
      get_declared_classes(),
      static fn (string $className): bool => (new ReflectionClass($className))->getFileName() === $path,
    ));
  }

  /**
   * Extract class name from controller file path
   */
  private function extractClassNameFromFile(string $filePath): string {
    // Convert file path to namespace
    $relativePath = str_replace(self::controllersDir() . '/', '', $filePath);
    $relativePath = str_replace('.php', '', $relativePath);

    // Handle subdirectories (e.g., MyAccount/DashboardController.php)
    $namespaceParts = explode('/', $relativePath);
    $className = 'App\\Controllers\\' . implode('\\', $namespaceParts);

    return $className;
  }

  /**
   * Process class and extract all public actions
   */
  private function processClassWithActions(string $className): void {
    if (!class_exists($className)) {
      // @codeCoverageIgnoreStart
      // Defensive: the only caller, processControllerFile(), already guards this
      // call with its own class_exists() check, so this branch is never taken.
      return;
      // @codeCoverageIgnoreEnd
    }

    $reflection = new ReflectionClass($className);

    // Early return if not a Controller
    if (!$reflection->implementsInterface(Controller::class)) {
      // A base class the controllers share is not a mistake.
      if ($reflection->isAbstract()) {
        return;
      }

      $this->diagnostics[] = "{$className} ({$reflection->getFileName()}) does not implement " . Controller::class . ': Fern does not route it. Implement the interface, or move the class out of ' . self::controllersDir() . '.';

      return;
    }

    $this->validateControllerClass($reflection);

    $type = $this->determineControllerType($reflection);
    $handle = Types::getSafeString($reflection->getProperty('handle')->getValue());

    // Extract all public actions (methods without "_" prefix)
    $actions = $this->extractControllerActions($reflection);

    if (Fern::isDev()) {
      AttributesManager::assertActionAttributes($reflection, $actions);
      $this->noteActionsWithoutAttribute($reflection, $actions);
    }

    // Get file information
    $fileName = $reflection->getFileName();
    $filePath = $fileName === false ? '' : $fileName;
    $mtime = $filePath !== '' ? filemtime($filePath) : false;
    $fileMtime = $mtime === false ? 0 : $mtime;

    $this->dependencies += $this->sourceFiles($reflection);

    // Store complete controller info in registry
    self::$controllerRegistry[$className] = [
      'type' => $type,
      'handle' => $handle,
      'traits' => $reflection->getTraitNames(),
      'actions' => $actions,
      'file_path' => $filePath,
      'file_mtime' => $fileMtime,
    ];

    $this->register($type, $handle, $className);
  }

  /**
   * Notes the actions that do not carry #[Action] (development only): Fern 3 exposes only the methods marked with it.
   * One note per method, where it is written: a trait or parent method that several controllers expose is noted once.
   *
   * @param ReflectionClass<object> $controller The controller class
   * @param array<int, string>      $actions    Its action names
   */
  private function noteActionsWithoutAttribute(ReflectionClass $controller, array $actions): void {
    foreach ($actions as $action) {
      $method = $controller->getMethod($action);

      if ($method->getAttributes(Action::class) !== []) {
        continue;
      }

      $where = "({$method->getFileName()}:{$method->getStartLine()})";

      foreach ($this->diagnostics as $diagnostic) {
        if (str_contains($diagnostic, $where)) {
          continue 2;
        }
      }

      $this->diagnostics[] = "{$controller->getName()}::{$action}() {$where} is an action without #[Action]. Fern 3 will only expose the methods marked #[Action]: add it above the method, with use " . Action::class . ';';
    }
  }

  /**
   * Extract all public action methods from controller
   *
   * @param ReflectionClass<object> $reflection
   *
   * @return array<int, string>
   */
  private function extractControllerActions(ReflectionClass $reflection): array {
    $actions = [];
    $reservedMethods = ['handle', 'init', 'configure', '__construct', 'getInstance'];

    // Core framework classes that should not contribute action methods
    $excludedClasses = [
      'Fern\\Core\\Factory\\Singleton',
      'Fern\\Core\\Services\\Controller\\Controller',
    ];

    // Get ALL public methods from the controller (including inherited and from traits)
    foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
      $methodName = $method->getName();

      // Skip reserved methods, magic methods, and methods starting with "_"
      if (
        in_array($methodName, $reservedMethods, true) ||
        str_starts_with($methodName, '__') ||
        str_starts_with($methodName, '_') ||
        $method->isStatic()
      ) {
        continue;
      }

      $declaringClass = $method->getDeclaringClass()->getName();

      // Exclude methods from core framework classes
      if (in_array($declaringClass, $excludedClasses, true)) {
        // @codeCoverageIgnoreStart
        // Defensive: Singleton exposes no public instance method that survives the
        // reserved/static/underscore filters above, and the Controller interface is
        // never the declaring class of a method body, so this is unreachable today.
        continue;
        // @codeCoverageIgnoreEnd
      }

      // Include all other public methods as potential actions
      // This includes methods from:
      // - The controller itself
      // - Parent classes like ViewController
      // - Traits like WooCartActions
      // - Any other classes in the inheritance chain
      $actions[] = $methodName;
    }

    sort($actions);
    return $actions;
  }

  /**
   * Writes the routes cache in the cache folder of Fern (or its data in the persistent cache when the folder cannot
   * be written), and deletes the routes cache of Fern 2.
   *
   * @return bool Whether the routes cache file was written
   */
  private function generateCacheFile(): bool {
    $written = GeneratedFiles::write(GeneratedFiles::ROUTES, $this->buildCacheFileContent(), [
      'metadata' => ['version' => Fern::getVersion(), 'dependencies' => $this->dependencies],
      'controllers' => self::$controllerRegistry,
    ]);
    $legacy = Fern::getRoot() . self::LEGACY_CACHE_FILE;

    if (is_file($legacy)) {
      @unlink($legacy);
    }

    return $written;
  }

  /**
   * Scans the controllers and writes the routes cache again, for `wp fern:cache:warm`.
   *
   * @return bool Whether the routes cache file was written
   */
  public function rebuildCache(): bool {
    $this->scanAndCacheControllers();

    return $this->generateCacheFile();
  }

  /**
   * Scans the controllers folder again without writing the routes cache, for `wp fern:routes`: the registry then lists
   * the controllers the code declares.
   *
   * @return array<int, string> The wiring mistakes found: a class that does not implement Controller, a file whose
   *                            class is not named after it, a handle several controllers declare
   */
  public function diagnose(): array {
    $this->scanAndCacheControllers();

    return $this->diagnostics;
  }

  /**
   * Build cache file content similar to Autoloader format
   */
  private function buildCacheFileContent(): string {
    $timestamp = date('Y-m-d H:i:s');
    $version = Fern::getVersion();
    $controllerCount = count(self::$controllerRegistry);
    $time = time();
    $dependencies = '';

    foreach ($this->dependencies as $path => $mtime) {
      $dependencies .= "\n            '" . addcslashes($path, "'\\") . "' => {$mtime},";
    }

    // Start building the file content
    $content = <<<PHP
<?php
/**
 * Fern Framework Controller Routes Cache
 *
 * This file is auto-generated. DO NOT MODIFY.
 * Generated using the same pattern as includes.php
 *
 * Generated: {$timestamp}
 * Fern Version: {$version}
 * Controllers: {$controllerCount}
 */

declare(strict_types=1);

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

return [
    'metadata' => [
        'generated_at' => '{$timestamp}',
        'timestamp' => {$time},
        'version' => '{$version}',
        'controller_count' => {$controllerCount},
        'dependencies' => [{$dependencies}
        ],
    ],
    'controllers' => [

PHP;

    // Add each controller with proper formatting
    foreach (self::$controllerRegistry as $className => $info) {
      $actionsExport = $this->formatArrayForExport($info['actions'], 12);
      $traitsExport = $this->formatArrayForExport($info['traits'], 12);

      $content .= <<<PHP
        '{$className}' => [
            'type' => '{$info['type']}',
            'handle' => '{$info['handle']}',
            'traits' => {$traitsExport},
            'actions' => {$actionsExport},
            'file_path' => '{$info['file_path']}',
            'file_mtime' => {$info['file_mtime']},
        ],

PHP;
    }

    $content .= <<<PHP
    ],
];
PHP;

    return $content;
  }

  /**
   * Format array for export with proper indentation
   *
   * @param array<int, string> $array
   */
  private function formatArrayForExport(array $array, int $indent): string {
    if ($array === []) {
      return '[]';
    }

    $indentStr = str_repeat(' ', $indent);
    $items = array_map(fn($item) => "'{$item}'", $array);

    if (count($items) === 1) {
      return "[{$items[0]}]";
    }

    return "[\n{$indentStr}    " . implode(",\n{$indentStr}    ", $items) . ",\n{$indentStr}]";
  }

  /**
   * Load registry from cache file
   */
  private function loadRegistryFromCacheFile(): bool {
    if (self::$registryLoaded) {
      return true;
    }

    if (!is_readable($this->cacheFilePath)) {
      return false;
    }

    try {
      return $this->loadRegistry(include $this->cacheFilePath);
    } catch (\Throwable) {
      // Cache file corrupted, remove it safely
      if (is_writable($this->cacheFilePath)) {
        unlink($this->cacheFilePath);
      }
      return false;
    }
  }

  /**
   * Registers the controllers of a routes cache's data when it was generated by this version of Fern from files that
   * have not changed since.
   */
  private function loadRegistry(mixed $cached): bool {
    if (
      !is_array($cached)
      || !isset($cached['controllers'], $cached['metadata'])
      || !is_array($cached['controllers'])
      || !is_array($cached['metadata'])
    ) {
      return false;
    }

    if (($cached['metadata']['version'] ?? null) !== Fern::getVersion()) {
      return false;
    }

    /** @var array<string, ControllerRegistryEntry> $cachedControllers */
    $cachedControllers = $cached['controllers'];

    if (!$this->trackedFilesAreFresh($cachedControllers, $cached['metadata']['dependencies'] ?? [])) {
      return false;
    }

    self::$controllerRegistry = $cachedControllers;
    self::$registryLoaded = true;

    // Register controllers from cache
    $this->registerControllersFromCache();

    return true;
  }

  /**
   * Checks every file the cache was built from still has the modification time recorded at generation: the
   * dependencies (controllers, their parents and traits, the controller directories) and each controller file.
   * Each file is checked once, with one stat.
   *
   * @param array<string, array<string, mixed>> $controllers
   */
  private function trackedFilesAreFresh(array $controllers, mixed $dependencies): bool {
    if (!is_array($dependencies)) {
      return false;
    }

    foreach ($controllers as $className => $info) {
      if (!isset($info['file_mtime'])) {
        return false;
      }

      $path = isset($info['file_path']) ? Types::getSafeString($info['file_path']) : '';
      $dependencies += [$path !== '' ? $path : $this->controllerPathForClass($className) => $info['file_mtime']];
    }

    foreach ($dependencies as $path => $mtime) {
      // A missing file fails the stat: the cache is stale.
      if (@filemtime((string) $path) !== $mtime) {
        return false;
      }
    }

    return true;
  }

  private function controllerPathForClass(string $className): string {
    $relative = str_replace('App\\Controllers\\', '', $className);
    $relative = str_replace('\\', '/', $relative);

    return self::controllersDir() . '/' . $relative . '.php';
  }

  /**
   * Register controllers from cached data (optimized for production)
   */
  private function registerControllersFromCache(): void {
    // In production, trust the cache and skip class_exists checks
    // This eliminates expensive class loading verification
    if (!Fern::isDev()) {
      foreach (self::$controllerRegistry as $className => $info) {
        $this->register($info['type'], $info['handle'], $className);
      }
      return;
    }

    // In development, verify classes exist for cache integrity
    foreach (self::$controllerRegistry as $className => $info) {
      if (!class_exists($className)) {
        // Class no longer exists, cache is stale - remove cache file safely
        if (file_exists($this->cacheFilePath) && is_writable($this->cacheFilePath)) {
          unlink($this->cacheFilePath);
        }
        self::$registryLoaded = false;
        return;
      }

      $this->register($info['type'], $info['handle'], $className);
    }
  }

  /**
   * Boots the ControllerResolver. It is built, and reads the routes cache, on first use only: by the router when
   * WordPress renders a page or runs an action, on `admin_menu` for an admin page. A REST, AJAX or cron request
   * never builds it.
   */
  public static function boot(): void {
    self::$booted = true;

    Events::on('admin_menu', static function (): void {
      self::getInstance()->registerAdminMenus();
    }, 10, 0);
  }

  /**
   * Get all actions for a controller
   *
   * @return array<int, string>
   */
  public function getControllerActions(string $controllerClass): array {
    if (!Fern::isDev() && isset(self::$controllerRegistry[$controllerClass])) {
      return self::$controllerRegistry[$controllerClass]['actions'];
    }

    // Fallback to reflection in development
    if (!class_exists($controllerClass)) {
      return [];
    }

    $reflection = new ReflectionClass($controllerClass);
    return $this->extractControllerActions($reflection);
  }

  /**
   * Check if controller has a specific action
   */
  public function hasAction(string $controllerClass, string $actionName): bool {
    $actions = $this->getControllerActions($controllerClass);
    return in_array($actionName, $actions, true);
  }

  /**
   * Find controller that has a specific action
   *
   * @param string      $actionName The action to look for
   * @param string|null $type       Only consider controllers of this type (view, admin…), any type when null
   */
  public function findControllerWithAction(string $actionName, ?string $type = null): ?string {
    foreach (self::$controllerRegistry as $controllerClass => $info) {
      if (($type === null || $info['type'] === $type) && in_array($actionName, $info['actions'], true)) {
        return $controllerClass;
      }
    }

    return null;
  }

  /**
   * Get cache statistics for debugging
   *
   * @return array{registry_loaded: bool, registry_size: int, cache_file_exists: bool, cache_file_path: string}
   */
  public function getCacheStats(): array {
    return [
      'registry_loaded' => self::$registryLoaded,
      'registry_size' => count(self::$controllerRegistry),
      'cache_file_exists' => file_exists($this->cacheFilePath),
      'cache_file_path' => $this->cacheFilePath,
      'runtime_cache_size' => count(self::$controllerTypeCache),
      'reflection_cache_size' => count($this->reflectionCache),
    ];
  }

  /**
   * Get the controller registry for external access (e.g., Autoloader)
   * 
   * @return array<string, array{type: string, handle: string, traits: array<string>, actions: array<string>, file_path: string, file_mtime: int}>
   */
  public function getControllerRegistry(): array {
    return self::$controllerRegistry;
  }

  /**
   * Invalidate controller cache by removing the cache file
   */
  public function invalidateCache(): void {
    if (file_exists($this->cacheFilePath) && is_writable($this->cacheFilePath)) {
      unlink($this->cacheFilePath);
    }

    self::$controllerRegistry = [];
    self::$registryLoaded = false;

    // Clear runtime caches as well
    $this->reflectionCache = [];
    self::$controllerTypeCache = [];
  }

  /**
   * Register all admin menus from controllers
   */
  public function registerAdminMenus(): void {
    /** @var array<string, class-string<Controller>> $adminControllers */
    $adminControllers = $this->controllers[self::TYPE_ADMIN];

    foreach ($adminControllers as $controller) {
      $this->registerAdminMenu($controller);
    }
  }

  /**
   * Processes a single class to determine if it's a valid controller and registers it if so.
   *
   * @param class-string $className
   */
  public function processClass(string $className): void {
    if (!class_exists($className)) {
      return;
    }

    // Check if already cached
    if (isset($this->reflectionCache[$className])) {
      $reflection = $this->reflectionCache[$className];
    } else {
      $reflection = new ReflectionClass($className);

      // Early return if not a Controller
      if (!$reflection->implementsInterface(Controller::class)) {
        return;
      }

      $this->reflectionCache[$className] = $reflection;
    }

    $this->validateControllerClass($reflection);

    $type = $this->determineControllerType($reflection);
    $handle = Types::getSafeString($reflection->getProperty('handle')->getValue());

    $this->register($type, $handle, $reflection->getName());
  }

  /**
   * Register a controller.
   *
   * @param string $type       The type of the controller (view, admin, or default)
   * @param string $handle     The handle of the controller
   * @param string $controller The fully-qualified controller class name
   */
  public function register(string $type, string $handle, string $controller): void {
    /** @var class-string<Controller> $controller */
    if ($type === self::TYPE_DEFAULT) {
      $this->controllers[self::TYPE_DEFAULT] = $controller;

      return;
    }

    if ($type === self::TYPE_404) {
      $this->controllers[self::TYPE_404] = $controller;

      return;
    }

    if ($type === self::TYPE_VIEW || $type === self::TYPE_ADMIN) {
      $handle = self::PREFIX . $handle;
      /** @var array<string, class-string<Controller>> $typeControllers */
      $typeControllers = $this->controllers[$type];
      $typeControllers[$handle] = $controller;
      $this->controllers[$type] = $typeControllers;
    }
  }

  /**
   * Resolve a controller by its class name.
   *
   * @param string $type   The type of the controller (view, admin, or default)
   * @param string $handle The handle of the controller
   */
  public function resolve(string $type, string $handle): string|null {

    $handle = Types::getSafeString(Filters::apply('fern:core:controller_resolve', $handle, $type));
    $handle = self::PREFIX . $handle;

    $controllerClass = $this->controllers[$type][$handle] ?? null;

    // Optimize controller loading: only check class existence in development
    if ($controllerClass !== null) {
      if (Fern::isDev() && !class_exists($controllerClass, false)) {
        \Fern\Core\Utils\Autoloader::loadController($controllerClass);
      } elseif (!Fern::isDev()) {
        // In production, trust the autoloader and load if needed
        \Fern\Core\Utils\Autoloader::loadController($controllerClass);
      }
    }

    return $controllerClass;
  }

  /**
   * Get the default controller.
   */
  public function getDefaultController(): string|null {

    $default = $this->controllers[self::TYPE_DEFAULT];

    if ($default === null) {
      throw new ControllerRegistration('No default controller registered: add a controller with the `_default` handle in ' . self::controllersDir() . '.');
    }

    // Optimize controller loading: only check class existence in development
    if (Fern::isDev() && !class_exists($default, false)) {
      \Fern\Core\Utils\Autoloader::loadController($default);
    } elseif (!Fern::isDev()) {
      // In production, trust the autoloader
      \Fern\Core\Utils\Autoloader::loadController($default);
    }

    return $default;
  }

  /**
   * Get the 404 controller.
   */
  public function get404Controller(): string|null {

    $notFound = $this->controllers[self::TYPE_404];

    if ($notFound === null) {
      return null;
    }

    // Optimize controller loading: only check class existence in development
    if (Fern::isDev() && !class_exists($notFound, false)) {
      \Fern\Core\Utils\Autoloader::loadController($notFound);
    } elseif (!Fern::isDev()) {
      // In production, trust the autoloader
      \Fern\Core\Utils\Autoloader::loadController($notFound);
    }

    return $notFound;
  }

  /**
   * Register admin menu for a specific controller
   *
   * @param class-string $controllerClass
   */
  private function registerAdminMenu(string $controllerClass): void {
    $controller = $controllerClass::getInstance();

    if (!is_object($controller) || !method_exists($controller, 'configure')) {
      return;
    }

    $config = $controller->configure();

    // Validate required configuration
    if (!is_array($config) || !isset($config['page_title'], $config['menu_title'])) {
      throw new ControllerRegistration("Admin controller {$controllerClass} must provide 'page_title' and 'menu_title' in configure()");
    }

    // Override the menu slug with the controller's handle
    $reflection = new ReflectionClass($controllerClass);
    $menuSlug = Types::getSafeString($reflection->getProperty('handle')->getValue());

    $pageTitle = Types::getSafeString($config['page_title']);
    $menuTitle = Types::getSafeString($config['menu_title']);
    $capability = Types::getSafeString($config['capability'] ?? 'manage_options');
    $icon = Types::getSafeString($config['icon'] ?? '');
    $parentSlug = Types::getSafeString($config['parent_slug'] ?? '');

    $rawPosition = $config['position'] ?? null;
    $position = (is_int($rawPosition) || is_float($rawPosition)) ? $rawPosition : null;

    // Override the callback with the controller's handle
    $callback = function () use ($controllerClass): void {
      $controller = $controllerClass::getInstance();

      if (!is_object($controller) || !method_exists($controller, 'handle')) {
        // @codeCoverageIgnoreStart
        // Defensive: $controllerClass is a Singleton Controller, so getInstance()
        // always returns an object exposing the interface-mandated handle() method.
        return;
        // @codeCoverageIgnoreEnd
      }

      $reply = $controller->handle(Request::getCurrent());

      if (is_object($reply) && method_exists($reply, 'send')) {
        $reply->send();
      }
    };

    // Register the menu based on whether it's a submenu or top-level menu
    if ($parentSlug !== '') {
      add_submenu_page($parentSlug, $pageTitle, $menuTitle, $capability, $menuSlug, $callback);

      return;
    }

    add_menu_page($pageTitle, $menuTitle, $capability, $menuSlug, $callback, $icon, $position);

    // If there are submenu items defined, register them
    if (!isset($config['submenu']) || !is_array($config['submenu'])) {
      return;
    }

    foreach ($config['submenu'] as $submenu) {
      if (!is_array($submenu) || !isset($submenu['page_title'], $submenu['menu_title'])) {
        continue;
      }

      $subPageTitle = Types::getSafeString($submenu['page_title']);
      $subMenuTitle = Types::getSafeString($submenu['menu_title']);
      $subCapability = Types::getSafeString($submenu['capability'] ?? $capability);
      $subMenuSlug = Types::getSafeString($submenu['menu_slug'] ?? '');
      $subCallback = $submenu['callback'] ?? $callback;
      $subCallback = is_callable($subCallback) ? $subCallback : $callback;

      add_submenu_page($menuSlug, $subPageTitle, $subMenuTitle, $subCapability, $subMenuSlug, $subCallback);
    }
  }

  /**
   * Validates that a controller class has the required 'handle' property.
   *
   * @param ReflectionClass<object> $reflection The reflection class instance
   *
   * @throws ControllerRegistration if the class doesn't meet the requirements
   */
  private function validateControllerClass(ReflectionClass $reflection): void {
    $className = $reflection->getName();

    if (!$reflection->hasProperty('handle') || !$reflection->getProperty('handle')->isPublic() || !$reflection->getProperty('handle')->isStatic()) {
      throw new ControllerRegistration("Controller {$className} must have a static public `handle` property.");
    }

    if (!$reflection->isSubclassOf(Singleton::class)) {
      throw new ControllerRegistration("Controller {$className} must extend \Fern\Core\Factory\Singleton class.");
    }
  }

  /**
   * Determines the type of a controller based on its properties.
   *
   * @param ReflectionClass<object> $reflection The reflection class instance
   *
   * @return string The determined controller type
   */
  private function determineControllerType(ReflectionClass $reflection): string {
    $className = $reflection->getName();

    // Fast path for production with type cache
    if (!Fern::isDev() && isset(self::$controllerTypeCache[$className])) {
      return self::$controllerTypeCache[$className];
    }

    $handleProperty = $reflection->getProperty('handle');
    $handleValue = $handleProperty->getValue();

    if ($handleValue === '_default') {
      $type = self::TYPE_DEFAULT;
    } elseif ($handleValue === '_404') {
      $type = self::TYPE_404;
    } else {
      $type = $reflection->hasMethod('__isAdminController')
        ? self::TYPE_ADMIN
        : self::TYPE_VIEW;
    }

    // Cache result in production
    if (!Fern::isDev()) {
      self::$controllerTypeCache[$className] = $type;
    }

    return $type;
  }
}
