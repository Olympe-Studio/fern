<?php declare(strict_types=1);

use Fern\Core\Config;
use Fern\Core\Fern;
use Fern\Core\Utils\Autoloader;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$root = $argv[1];
Config::getInstance()->setConfig(['root' => $root, 'core' => ['cache_dir' => $root . '/cache']]);
(new ReflectionProperty(Fern::class, 'isDev'))->setValue(null, true);
$cache = new ReflectionProperty(Autoloader::class, 'filePathCache');
$create = new ReflectionMethod(Autoloader::class, 'createIncludesFile');

for ($i = 0; $i < 400; $i++) {
  $files = array_map(static fn (int $n): string => "{$root}/App/_file{$n}.php", range(0, 200 + $i % 2));
  $files[] = "{$root}/App/_last.php";
  $create->invoke(null, $files);
  $cache->setValue(null, []);
}
