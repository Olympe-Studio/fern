<?php

declare(strict_types=1);

namespace Fern\Core\CLI;

use Fern\Core\Services\Controller\ControllerResolver;
use Fern\Core\Utils\Autoloader;
use Fern\Core\Utils\GeneratedFiles;
use WP_CLI;

/**
 * `wp fern:cache:warm` and `wp fern:cache:clear`: the files Fern generates, the routes cache and includes.php.
 */
final class FernCacheCommand {
  /**
   * Writes the routes cache and includes.php in the cache folder of Fern.
   *
   * Run it at deploy, once the new code is in place and before PHP-FPM restarts: an opcache that never revalidates
   * timestamps keeps serving the files it compiled until then.
   *
   * ## EXAMPLES
   *
   *     wp fern:cache:warm
   *
   * @when after_wp_load
   */
  public function warm(): void {
    $dir = GeneratedFiles::dir();
    $includes = Autoloader::generate();
    $routes = ControllerResolver::getInstance()->rebuildCache();

    if (!$includes || !$routes) {
      WP_CLI::error("Fern cannot write its generated files in {$dir}: make this folder writable by this user, or set another one in the `core.cache_dir` config.");

      return;
    }

    WP_CLI::success("Fern wrote its generated files in {$dir}.");
  }

  /**
   * Deletes the routes cache and includes.php: the next request writes them again.
   *
   * Restart PHP-FPM afterwards when its opcache never revalidates timestamps.
   *
   * ## EXAMPLES
   *
   *     wp fern:cache:clear
   *
   * @when after_wp_load
   */
  public function clear(): void {
    $deleted = GeneratedFiles::clear();

    WP_CLI::success(sprintf('Fern deleted %d generated files from %s.', count($deleted), GeneratedFiles::dir()));
  }
}
