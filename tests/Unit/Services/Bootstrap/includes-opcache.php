<?php declare(strict_types=1);

use Fern\Core\Config;
use Fern\Core\Fern;
use Fern\Core\Utils\Autoloader;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$root = $argv[1];
$includes = $root . '/includes.php';
Config::getInstance()->setConfig(['root' => $root]);
(new ReflectionProperty(Fern::class, 'isDev'))->setValue(null, false);

file_put_contents($includes, "<?php\n");
opcache_compile_file($includes);
unlink($includes);
file_put_contents($root . '/App/_fresh.php', "<?php define('FERN_FRESH_INCLUDES', true);\n");

Autoloader::load();

echo defined('FERN_FRESH_INCLUDES') ? 'fresh' : 'stale';
