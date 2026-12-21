<?php

declare(strict_types=1);

namespace Fern\Core\Utils;

use Fern\Core\Factory\Singleton;
use Fern\Core\Fern;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Autoloader class
 */
class Autoloader extends Singleton {
  /** @var string The path to the includes.php file */
  public string $includesPath;

  /** @var string The comment that marks the includes.php Fern 2 generated at the root of the theme */
  private const GENERATED_MARK = 'Fern Framework Auto-Generated Includes';

  /** @var string The routes cache Fern 2 wrote in App, never to include */
  private const LEGACY_ROUTES_CACHE = '_routes_cache.fern.php';

  /** 
   * @var array<string, array<string>> Caches file paths to avoid repeated directory scans
   */
  private static array $filePathCache = [];

  /**
   * Formats a path with trailing slash
   *
   * @param string $path Path to format
   *
   * @return string Path with trailing slash
   */
  private static function addTrailingSlash(string $path): string {
    return rtrim($path, '/\\') . '/';
  }

  public function __construct() {
    parent::__construct();

    $this->includesPath = GeneratedFiles::path(GeneratedFiles::INCLUDES);
  }

  /**
   * Get the includes path
   */
  public static function getIncludesPath(): string {
    $instance = self::getInstance();

    return $instance->includesPath;
  }

  /**
   * Load a specific controller on-demand
   * 
   * @param string $controllerClass The fully qualified controller class name
   * 
   * @return bool True if controller was loaded successfully
   */
  public static function loadController(string $controllerClass): bool {

    if (class_exists($controllerClass, false)) {
      return true; // Already loaded
    }

    // Try to get controller info from ControllerResolver registry
    $resolver = \Fern\Core\Services\Controller\ControllerResolver::getInstance();
    $registry = $resolver->getControllerRegistry();

    if (isset($registry[$controllerClass])) {
      $filePath = $registry[$controllerClass]['file_path'];
      if (file_exists($filePath)) {
        require_once $filePath;

        $loaded = class_exists($controllerClass, false);
        return $loaded;
      }
    }

    // Fallback: Try to find controller file by convention
    $root = Fern::getRoot();
    $className = basename(str_replace('\\', '/', $controllerClass));
    $controllerPath = self::addTrailingSlash($root) . 'App/Controllers/' . $className . '.php';

    if (file_exists($controllerPath)) {
      require_once $controllerPath;

      $loaded = class_exists($controllerClass, false);
      return $loaded;
    }

    return false;
  }

  /**
   * Boot the application
   */
  public static function load(): void {
    $path = self::getIncludesPath();

    // Always load includes.php (contains only underscore files in both dev and prod)
    if (!Fern::isDev() && file_exists($path)) {
      require_once $path;
      return;
    }

    // A cache folder PHP cannot write: the list of files is in the persistent cache.
    $files = Fern::isDev() ? null : GeneratedFiles::fallback(GeneratedFiles::INCLUDES);

    if (!is_array($files)) {
      // Get only underscore files (no controllers in any environment)
      $files = self::getUnderscoreFiles();

      if (self::createIncludesFile($files)) {
        require_once $path;
        return;
      }
    }

    // The list may predate a deploy that deleted one of them.
    foreach ($files as $file) {
      if (is_string($file) && is_file($file)) {
        require_once $file;
      }
    }
  }

  /**
   * Scans App for its underscore files and writes includes.php again, for `wp fern:cache:warm`.
   *
   * @return bool Whether includes.php was written
   */
  public static function generate(): bool {
    self::$filePathCache = [];

    return self::createIncludesFile(self::getUnderscoreFiles());
  }

  /**
   * Drops a rewritten PHP file from opcache, so the next include compiles its new content
   * even when opcache never revalidates timestamps (production).
   *
   * @param string $path The rewritten file
   */
  public static function forgetCompiled(string $path): void {
    if (function_exists('opcache_invalidate')) {
      opcache_invalidate($path, true);
    }
  }

  /**
   * Get files recursively
   *
   * @param string        $dir    The directory to search in
   * @param callable|null $filter The filter to apply to the files
   *
   * @return array<string>
   */
  private static function getFilesRecursively(string $dir, ?callable $filter = null): array {
    // Return cached results if available
    $cacheKey = $dir . '_' . ($filter !== null ? md5(is_object($filter) ? spl_object_hash($filter) : serialize($filter)) : 'no_filter');
    if (isset(self::$filePathCache[$cacheKey])) {
      return self::$filePathCache[$cacheKey];
    }

    $result = [];

    if (!is_dir($dir) || !is_readable($dir)) {
      return $result;
    }

    $iterator = new RecursiveIteratorIterator(
      new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
      RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($iterator as $fileInfo) {
      /** @var \SplFileInfo $fileInfo */
      // Skip directories, only process files
      if ($fileInfo->isDir()) {
        continue;
      }

      if ($filter === null || $filter($fileInfo)) {
        $result[] = $fileInfo->getPathname();
      }
    }

    sort($result);

    // Cache the results
    self::$filePathCache[$cacheKey] = $result;

    return $result;
  }

  /**
   * Create includes.php file, in the cache folder of Fern, and deletes the one Fern 2 generated at the root
   *
   * @param array<string> $files The files to include
   *
   * @return bool Whether includes.php lists these files
   */
  private static function createIncludesFile(array $files): bool {
    $env = Fern::isDev() ? 'development' : 'production';
    $fileCount = count($files);
    $mark = self::GENERATED_MARK;

    $content = <<<PHP
<?php
/**
 * {$mark}
 *
 * This file is auto-generated. DO NOT MODIFY.
 *
 * Environment: {$env}
 * Files: {$fileCount} (underscore files only)
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

PHP;
    $content .= PHP_EOL;
    // In production this file is only rebuilt when missing: a deploy may have deleted a file it lists.
    foreach ($files as $file) {
      $quoted = "'" . addcslashes($file, "'\\") . "'";
      $content .= "if (is_file({$quoted})) { require_once {$quoted}; }" . PHP_EOL;
    }
    $path = self::getIncludesPath();

    if ((!is_file($path) || file_get_contents($path) !== $content)
      && !GeneratedFiles::write(GeneratedFiles::INCLUDES, $content, $files)) {
      return false;
    }

    $legacy = self::addTrailingSlash(Fern::getRoot()) . 'includes.php';

    if (is_file($legacy) && str_contains((string) file_get_contents($legacy), self::GENERATED_MARK)) {
      @unlink($legacy);
    }

    return true;
  }

  /**
   * Get files starting with an underscore
   *
   * In Fern, files starting with an underscore are considered procedural files
   * and are autoloaded.
   *
   * @return array<string>
   */
  private static function getUnderscoreFiles(): array {
    $root = Fern::getRoot();
    $appPath = self::addTrailingSlash($root) . 'App';

    return self::getFilesRecursively($appPath, fn(\SplFileInfo $fileInfo) => $fileInfo->isFile()
      && $fileInfo->getExtension() === 'php'
      && str_starts_with($fileInfo->getFilename(), '_')
      && $fileInfo->getFilename() !== self::LEGACY_ROUTES_CACHE);
  }
}
