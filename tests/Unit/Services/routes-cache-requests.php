<?php declare(strict_types=1);

use Fern\Core\Config;
use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\ControllerResolver;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

define('ABSPATH', sys_get_temp_dir() . '/');

// A site without persistent cache: a missing or stale routes cache file is never in it.
function wp_using_ext_object_cache(): bool {
  return false;
}

function get_transient(string $name): bool {
  return false;
}

$root = $argv[1];
$controller = $argv[2];
$requests = [];
is_dir($root . '/cache') || mkdir($root . '/cache');

for ($request = 0; $request < 4; $request++) {
  Singleton::flushInstances();

  foreach (['controllerRegistry' => [], 'registryLoaded' => false, 'controllerTypeCache' => []] as $name => $value) {
    (new ReflectionProperty(ControllerResolver::class, $name))->setValue(null, $value);
  }

  Config::getInstance()->setConfig(['root' => $root, 'core' => ['cache_dir' => $root . '/cache']]);
  $requests[] = ControllerResolver::getInstance()->getCacheStats()['registry_loaded'] ? 'cache' : 'scan';

  if ($request === 0) {
    touch($controller, time() + 60);
    clearstatcache();
  }
}

echo implode(',', $requests);
