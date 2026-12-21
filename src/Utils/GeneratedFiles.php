<?php

declare(strict_types=1);

namespace Fern\Core\Utils;

use Fern\Core\Config;
use Fern\Core\Fern;
use Fern\Core\Logger\Logger;

/**
 * The files Fern generates, the routes cache, the list of `App/_*.php` files to include and the build manifest of the
 * blocks, kept out of the theme so it can be deployed read-only: in `wp-content/cache/fern/<site>/` by default, or in
 * the `core.cache_dir` folder.
 *
 * When the folder cannot be written, a file's data goes to the persistent cache for a day instead, and one warning
 * is logged a day: requests read that data instead of generating the file again.
 */
final class GeneratedFiles {
  /** @var string The routes cache */
  public const ROUTES = 'routes.php';

  /** @var string The list of `App/_*.php` files to include */
  public const INCLUDES = 'includes.php';

  /** @var string The build manifest of the Gutenberg blocks and the assets of each block */
  public const BLOCKS_MANIFEST = 'blocks-manifest.php';

  /** @var int How long the persistent cache keeps the data of a file that could not be written, and the warning quiet */
  private const FALLBACK_TTL = 86400;

  /**
   * The folder of the generated files: the `core.cache_dir` config, else `wp-content/cache/fern/` followed by a
   * hash of the root, so two sites or two releases that share `wp-content` never read each other's files.
   */
  public static function dir(): string {
    $dir = Config::get('core.cache_dir');

    if (!is_string($dir) || $dir === '') {
      $dir = Types::getSafeString(constant('WP_CONTENT_DIR')) . '/cache/fern/' . substr(md5(Fern::getRoot()), 0, 12);
    }

    return rtrim($dir, '/\\');
  }

  /**
   * The path of a generated file.
   *
   * @param string $name self::ROUTES, self::INCLUDES or self::BLOCKS_MANIFEST
   */
  public static function path(string $name): string {
    return self::dir() . '/' . $name;
  }

  /**
   * Writes a generated file, creating its folder if needed, so a concurrent reader sees its old or its new content.
   * When the folder cannot be written, keeps $fallback in the persistent cache for a day (see fallback()) and logs a
   * warning, once a day.
   *
   * @param string $name     self::ROUTES, self::INCLUDES or self::BLOCKS_MANIFEST
   * @param string $content  The PHP file
   * @param mixed  $fallback The data the file holds, for fallback()
   *
   * @return bool Whether the file was written
   */
  public static function write(string $name, string $content, mixed $fallback): bool {
    $dir = self::dir();
    $path = $dir . '/' . $name;

    if ((is_dir($dir) || wp_mkdir_p($dir)) && is_writable($dir) && Utils::writeAtomically($path, $content)) {
      Autoloader::forgetCompiled($path);

      return true;
    }

    Cache::set(self::fallbackKey($name), $fallback, true, self::FALLBACK_TTL);
    $warned = 'fern:core:generated_files:unwritable:' . md5($dir);

    if (Cache::get($warned) === null) {
      Cache::set($warned, true, true, self::FALLBACK_TTL);
      Logger::warning("Fern cannot write its generated files (routes cache, includes.php, blocks manifest) in {$dir}: it keeps their data in the persistent cache for a day instead. Make this folder writable by PHP, set another one in the `core.cache_dir` config, or run `wp fern:cache:warm` at deploy as a user that can write it.");
    }

    return false;
  }

  /**
   * The data of a generated file its folder could not hold (see write()), null when there is none.
   *
   * @param string $name self::ROUTES, self::INCLUDES or self::BLOCKS_MANIFEST
   */
  public static function fallback(string $name): mixed {
    return Cache::get(self::fallbackKey($name));
  }

  /**
   * Deletes the generated files and their data kept in the persistent cache.
   *
   * @return array<int, string> The deleted files
   */
  public static function clear(): array {
    $dir = self::dir();
    $deleted = [];

    foreach ([self::ROUTES, self::INCLUDES, self::BLOCKS_MANIFEST] as $name) {
      $path = $dir . '/' . $name;

      if (is_file($path) && @unlink($path)) {
        Autoloader::forgetCompiled($path);
        $deleted[] = $path;
      }

      Cache::delete(self::fallbackKey($name));
    }

    Cache::delete('fern:core:generated_files:unwritable:' . md5($dir));

    return $deleted;
  }

  /**
   * The persistent cache key of a generated file's data, one per folder.
   */
  private static function fallbackKey(string $name): string {
    return 'fern:core:generated_files:' . md5(self::dir() . '/' . $name);
  }
}
