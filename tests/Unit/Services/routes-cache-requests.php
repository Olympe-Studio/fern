<?php declare(strict_types=1);

use Fern\Core\Config;
use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\ControllerResolver;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

define('ABSPATH', sys_get_temp_dir() . '/');

$root = $argv[1];
$controller = $argv[2];
$requests = [];

for ($request = 0; $request < 4; $request++) {
  Singleton::flushInstances();

  foreach (['controllerRegistry' => [], 'registryLoaded' => false, 'controllerTypeCache' => []] as $name => $value) {
    (new ReflectionProperty(ControllerResolver::class, $name))->setValue(null, $value);
  }

  Config::getInstance()->setConfig(['root' => $root]);
  $requests[] = ControllerResolver::getInstance()->getCacheStats()['registry_loaded'] ? 'cache' : 'scan';

  if ($request === 0) {
    touch($controller, time() + 60);
    clearstatcache();
  }
}

echo implode(',', $requests);
