<?php declare(strict_types=1);

use Brain\Monkey\Functions;
use Fern\Core\Config;
use Fern\Core\Errors\ControllerRegistration;
use Fern\Core\Services\Controller\ControllerResolver;
use Tests\Fixtures\FakeWpCacheStorage;

if (!defined('ABSPATH')) {
  define('ABSPATH', '/tmp/fern-test-abspath/');
}

/**
 * Points the framework root at a throwaway directory, with its cache folder inside, and returns it.
 */
function makeResolverRoot(): string {
  $root = sys_get_temp_dir() . '/fern-resolver-' . uniqid('', true);
  mkdir($root . '/App/Controllers', 0777, true);
  mkdir($root . '/cache');
  useResolverRoot($root);

  return $root;
}

/**
 * Configures the framework root and its cache folder, `<root>/cache`.
 */
function useResolverRoot(string $root): void {
  Config::getInstance()->setConfig(['root' => $root, 'core' => ['cache_dir' => $root . '/cache']]);
}

/**
 * Recursively deletes a directory tree.
 */
function removeResolverRoot(string $root): void {
  if (!is_dir($root)) {
    return;
  }

  $iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST,
  );

  foreach ($iterator as $file) {
    /** @var SplFileInfo $file */
    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
  }

  rmdir($root);
}

/**
 * Writes a controller PHP file under App/Controllers and returns its class name.
 *
 * @param array<int, string> $methods Extra public action methods to declare, marked #[Action].
 */
function writeControllerFile(
  string $root,
  string $className,
  string $handle,
  array $methods = [],
  string $extra = '',
): string {
  $methodSource = '';
  foreach ($methods as $method) {
    $methodSource .= "  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  public function {$method}(): int { return 1; }\n";
  }

  $source = <<<PHP
<?php declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;

class {$className} extends Singleton implements Controller {
  public static string \$handle = '{$handle}';
{$extra}
  public function handle(Request \$request): Reply {
    return new Reply(200, '');
  }

{$methodSource}}
PHP;

  $path = $root . '/App/Controllers/' . $className . '.php';
  file_put_contents($path, $source);

  return 'App\\Controllers\\' . $className;
}

/**
 * Builds a fresh resolver instance against the current root (singletons are
 * flushed between tests by WPTestCase).
 */
function makeResolver(): ControllerResolver {
  return ControllerResolver::getInstance();
}

/**
 * Resets the resolver's private static caches so a new instance reloads from
 * scratch within a single test.
 */
function resetResolverStatics(): void {
  foreach (['controllerTypeCache' => [], 'controllerRegistry' => [], 'registryLoaded' => false] as $name => $value) {
    $property = new ReflectionProperty(ControllerResolver::class, $name);
    $property->setValue(null, $value);
  }
}

/**
 * Forces Fern's dev/prod mode for the current test. FlushesSingletons resets
 * Fern::$isDev back to null after every test, so this stays test-local.
 */
function setResolverDev(bool $isDev): void {
  $property = new ReflectionProperty(\Fern\Core\Fern::class, 'isDev');
  $property->setValue(null, $isDev);
}

/**
 * Writes a well-formed routes cache file from raw controller entries.
 *
 * @param array<string, mixed> $controllers Raw controller registry entries.
 */
function writeCacheFile(string $root, array $controllers, ?string $version = null): string {
  $data = [
    'metadata' => [
      'generated_at' => date('Y-m-d H:i:s'),
      'timestamp' => time(),
      'version' => $version ?? \Fern\Core\Fern::VERSION,
      'controller_count' => count($controllers),
    ],
    'controllers' => $controllers,
  ];

  $path = $root . '/cache/routes.php';
  file_put_contents($path, '<?php return ' . var_export($data, true) . ';');

  return $path;
}

/**
 * Writes an arbitrary cache-file body (for malformed / corrupt cache cases).
 */
function writeRawCacheFile(string $root, string $body): string {
  $path = $root . '/cache/routes.php';
  file_put_contents($path, $body);

  return $path;
}

/**
 * Writes and loads an admin controller whose handle() returns a hijacked Reply,
 * so the generated admin-menu callback can be invoked without emitting output.
 */
function writeHijackAdminController(string $root, string $className, string $handle): string {
  $source = <<<PHP
<?php declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\AdminController;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;

class {$className} extends Singleton implements Controller {
  use AdminController;

  public static string \$handle = '{$handle}';

  public function handle(Request \$request): Reply {
    \$GLOBALS['__fern_admin_cb'] = (\$GLOBALS['__fern_admin_cb'] ?? 0) + 1;

    return (new Reply(200, 'ok'))->hijack();
  }

  /**
   * @return array<string, mixed>
   */
  public function configure(): array {
    return ['page_title' => 'Cb Page', 'menu_title' => 'Cb Menu'];
  }
}
PHP;

  $path = $root . '/App/Controllers/' . $className . '.php';
  file_put_contents($path, $source);
  require_once $path;

  return 'App\\Controllers\\' . $className;
}

/**
 * Writes and loads an admin controller whose configure() declares submenu items.
 */
function writeSubmenuConfigAdminController(string $root, string $className, string $handle): string {
  $source = <<<PHP
<?php declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\AdminController;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;

class {$className} extends Singleton implements Controller {
  use AdminController;

  public static string \$handle = '{$handle}';

  public function handle(Request \$request): Reply {
    return (new Reply(200, 'ok'))->hijack();
  }

  /**
   * @return array<string, mixed>
   */
  public function configure(): array {
    return [
      'page_title' => 'Parent Page',
      'menu_title' => 'Parent Menu',
      'submenu' => [
        'not-a-valid-entry',
        ['page_title' => 'Sub Page', 'menu_title' => 'Sub Menu'],
      ],
    ];
  }
}
PHP;

  $path = $root . '/App/Controllers/' . $className . '.php';
  file_put_contents($path, $source);
  require_once $path;

  return 'App\\Controllers\\' . $className;
}

/**
 * Binds a constructor-less Request instance as the current Request singleton so
 * Request::getCurrent() does not touch WordPress globals.
 */
function bindFakeRequest(): void {
  $request = (new ReflectionClass(\Fern\Core\Services\HTTP\Request::class))->newInstanceWithoutConstructor();

  $property = new ReflectionProperty(\Fern\Core\Factory\Singleton::class, '_instances');
  $instances = $property->getValue();
  $instances = is_array($instances) ? $instances : [];
  $instances[\Fern\Core\Services\HTTP\Request::class] = $request;
  $property->setValue(null, $instances);
}

beforeEach(function (): void {
  // In production, a routes cache file that is missing or stale makes the resolver look for its data in the
  // persistent cache.
  FakeWpCacheStorage::install(false);
});

afterEach(function (): void {
  if (isset($this->resolverRoot) && is_string($this->resolverRoot)) {
    removeResolverRoot($this->resolverRoot);
  }
});

describe('boot', function (): void {
  it('scans declared classes and registers controllers in development', function (): void {
    // Runs first (before the invalid fixtures are ever loaded) so boot()'s
    // get_declared_classes() loop only sees valid controllers.
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    Functions\when('add_action')->justReturn(true);

    // Guarantee a valid controller is among the declared classes for the scan loop.
    class_exists(\Tests\Fixtures\Controllers\GoodViewController::class);

    ControllerResolver::boot();

    $resolver = ControllerResolver::getInstance();

    expect($resolver->resolve('view', 'good-view'))
      ->toBe(\Tests\Fixtures\Controllers\GoodViewController::class);
  });

  it('builds the resolver on admin_menu to register the menus of the admin controllers', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    writeHijackAdminController($this->resolverRoot, 'MenuOnUse' . substr(md5(uniqid('', true)), 0, 8), 'menu-on-use');
    $callbacks = [];
    Functions\when('add_action')->alias(function (string $hook, callable $callback) use (&$callbacks): bool {
      $callbacks[$hook] = $callback;

      return true;
    });

    ControllerResolver::boot();

    Functions\expect('add_menu_page')->once()
      ->with('Cb Page', 'Cb Menu', 'manage_options', 'menu-on-use', Mockery::type('callable'), '', null);

    ($callbacks['admin_menu'])();
  });
});

describe('cache file generation', function (): void {
  it('scans controllers and writes the routes cache file', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Gen' . substr(md5(uniqid('', true)), 0, 8);
    writeControllerFile($this->resolverRoot, $unique . 'View', 'product', ['sayHello']);

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    $cacheFile = $this->resolverRoot . '/cache/routes.php';
    expect($cacheFile)->toBeFile();

    $stats = $resolver->getCacheStats();
    expect($stats['cache_file_exists'])->toBeTrue()
      ->and($stats['cache_file_path'])->toBe($cacheFile)
      ->and($stats['registry_size'])->toBe(1)
      ->and($this->resolverRoot . '/App/_routes_cache.fern.php')->not->toBeFile();
  });

  it('ignores and deletes the routes cache Fern 2 wrote in App', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    $class = writeControllerFile($this->resolverRoot, 'Current' . substr(md5(uniqid('', true)), 0, 8), 'current');
    $legacy = $this->resolverRoot . '/App/_routes_cache.fern.php';
    file_put_contents($legacy, '<?php return ' . var_export([
      'metadata' => ['version' => \Fern\Core\Fern::VERSION, 'dependencies' => []],
      'controllers' => [
        'App\\Controllers\\Fern2Phantom' => [
          'type' => 'view', 'handle' => 'phantom', 'traits' => [], 'actions' => [], 'file_path' => $legacy, 'file_mtime' => time(),
        ],
      ],
    ], true) . ';');

    $registry = makeResolver()->getControllerRegistry();

    expect(array_keys($registry))->toBe([$class])
      ->and($legacy)->not->toBeFile();
  });

  it('stores controller metadata (type, handle, actions) in the registry', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Meta' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'kit', ['addToCart', 'removeFromCart']);

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();
    $registry = $resolver->getControllerRegistry();

    expect($registry)->toHaveKey($class)
      ->and($registry[$class]['type'])->toBe('view')
      ->and($registry[$class]['handle'])->toBe('kit')
      ->and($registry[$class]['actions'])->toBe(['addToCart', 'removeFromCart'])
      ->and($registry[$class]['file_mtime'])->toBeGreaterThan(0);
  });

  it('produces a cache file that returns the expected structure', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Struct' . substr(md5(uniqid('', true)), 0, 8);
    writeControllerFile($this->resolverRoot, $unique . 'View', 'page');

    Functions\when('wp_mkdir_p')->justReturn(true);

    makeResolver();

    $cacheFile = $this->resolverRoot . '/cache/routes.php';
    $data = include $cacheFile;

    expect($data)->toBeArray()
      ->and($data)->toHaveKeys(['metadata', 'controllers'])
      ->and($data['metadata']['version'])->toBe(\Fern\Core\Fern::VERSION)
      ->and($data['metadata']['controller_count'])->toBe(1)
      ->and($data['controllers'])->toHaveCount(1);
  });

  it('writes an empty registry when there is no controllers directory', function (): void {
    $root = sys_get_temp_dir() . '/fern-resolver-' . uniqid('', true);
    mkdir($root . '/App', 0777, true);
    mkdir($root . '/cache');
    useResolverRoot($root);
    $this->resolverRoot = $root;

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect($resolver->getControllerRegistry())->toBe([])
      ->and($root . '/cache/routes.php')->toBeFile();
  });
});

describe('a cache folder PHP cannot write', function (): void {
  it('scans the controllers once, then reads them from the persistent cache, and says so once', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('current_time')->justReturn('2026-12-21 10:00:00');
    $class = writeControllerFile($this->resolverRoot, 'Unwritable' . substr(md5(uniqid('', true)), 0, 8), 'unwritable');
    chmod($this->resolverRoot . '/cache', 0555);
    $loaded = [];

    for ($request = 0; $request < 3; $request++) {
      \Fern\Core\Factory\Singleton::flushInstances();
      useResolverRoot($this->resolverRoot);
      resetResolverStatics();
      $loaded[] = ControllerResolver::getInstance()->getCacheStats()['registry_loaded'];
    }

    chmod($this->resolverRoot . '/cache', 0777);
    $log = (string) file_get_contents($this->resolverRoot . '/logs/debug.log');

    expect($loaded)->toBe([false, true, true])
      ->and(ControllerResolver::getInstance()->resolve('view', 'unwritable'))->toBe($class)
      ->and(substr_count($log, 'WARNING'))->toBe(1)
      ->and($log)->toContain('core.cache_dir')
      ->and($this->resolverRoot . '/cache/routes.php')->not->toBeFile();
  });
});

describe('controller type detection', function (): void {
  it('detects the default controller from the _default handle', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Def' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique, '_default');

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect($resolver->getControllerRegistry()[$class]['type'])->toBe('default')
      ->and($resolver->getDefaultController())->toBe($class);
  });

  it('detects the 404 controller from the _404 handle', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'NotFound' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique, '_404');

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect($resolver->getControllerRegistry()[$class]['type'])->toBe('_404')
      ->and($resolver->get404Controller())->toBe($class);
  });

  it('detects an admin controller from the AdminController trait', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Admin' . substr(md5(uniqid('', true)), 0, 8);
    $extra = "  use \\Fern\\Core\\Services\\Controller\\AdminController;\n  public function configure(): array { return []; }\n";
    $class = writeControllerFile($this->resolverRoot, $unique, 'settings', [], $extra);

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect($resolver->getControllerRegistry()[$class]['type'])->toBe('admin');
  });

  it('detects an admin controller that inherits the AdminController trait from its parent', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'InheritedAdmin' . substr(md5(uniqid('', true)), 0, 8);
    mkdir($this->resolverRoot . '/App/Base');
    $base = $this->resolverRoot . '/App/Base/' . $unique . 'Base.php';
    file_put_contents($base, "<?php declare(strict_types=1);\nnamespace App\\Base;\nabstract class {$unique}Base extends \\Fern\\Core\\Factory\\Singleton {\n  use \\Fern\\Core\\Services\\Controller\\AdminController;\n}\n");
    require_once $base;
    $source = "<?php declare(strict_types=1);\nnamespace App\\Controllers;\nuse Fern\\Core\\Services\\Controller\\Controller;\nuse Fern\\Core\\Services\\HTTP\\Reply;\nuse Fern\\Core\\Services\\HTTP\\Request;\nclass {$unique} extends \\App\\Base\\{$unique}Base implements Controller {\n  public static string \$handle = 'product';\n  public function configure(): array { return []; }\n  public function handle(Request \$request): Reply { return new Reply(200, ''); }\n}\n";
    file_put_contents($this->resolverRoot . '/App/Controllers/' . $unique . '.php', $source);

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect($resolver->resolve('admin', 'product'))->toBe('App\\Controllers\\' . $unique)
      ->and($resolver->resolve('view', 'product'))->toBeNull();
  });

  it('treats a plain controller with a normal handle as a view', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Plain' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique, 'blog');

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect($resolver->getControllerRegistry()[$class]['type'])->toBe('view');
  });
});

describe('resolution by handle and type', function (): void {
  it('resolves a registered view controller by handle', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Resolve' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique, 'product');

    Functions\when('wp_mkdir_p')->justReturn(true);
    $resolver = makeResolver();

    expect($resolver->resolve('view', 'product'))->toBe($class);
  });

  it('returns null for an unknown handle', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $resolver = makeResolver();

    expect($resolver->resolve('view', 'does-not-exist'))->toBeNull();
  });

  it('throws when no default controller is registered, naming the folder it scanned', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect(fn (): mixed => $resolver->getDefaultController())
      ->toThrow(ControllerRegistration::class, 'No default controller registered')
      ->and(fn (): mixed => $resolver->getDefaultController())
      ->toThrow(ControllerRegistration::class, "`_default` handle in {$this->resolverRoot}/App/Controllers.");
  });

  it('has no 404 controller to offer when none is registered', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect($resolver->get404Controller())->toBeNull();
  });
});

describe('action lookups', function (): void {
  it('returns the cached actions for a controller via reflection fallback', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Act' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'cart', ['addToCart', 'clearCart']);

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect($resolver->getControllerActions($class))->toBe(['addToCart', 'clearCart'])
      ->and($resolver->hasAction($class, 'addToCart'))->toBeTrue()
      ->and($resolver->hasAction($class, 'missing'))->toBeFalse();
  });

  it('exposes only the public methods marked #[Action], from the controller, its parent and its traits', function (bool $isDev): void {
    setResolverDev($isDev);
    $root = $this->resolverRoot = makeResolverRoot();
    $unique = 'Marked' . substr(md5(uniqid('', true)), 0, 8);
    $mark = '#[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]';
    mkdir($root . '/App/Actions');
    mkdir($root . '/App/Base');
    $trait = $root . '/App/Actions/' . $unique . 'Actions.php';
    file_put_contents($trait, "<?php declare(strict_types=1);\nnamespace App\\Actions;\ntrait {$unique}Actions {\n  {$mark}\n  public function traitAction(): int { return 1; }\n  public function traitHelper(): int { return 1; }\n}\n");
    $parent = $root . '/App/Base/' . $unique . 'Base.php';
    file_put_contents($parent, "<?php declare(strict_types=1);\nnamespace App\\Base;\nabstract class {$unique}Base extends \\Fern\\Core\\Factory\\Singleton {\n  {$mark}\n  public function parentAction(): int { return 1; }\n  {$mark}\n  public function overridden(): int { return 1; }\n  public function parentHelper(): int { return 1; }\n}\n");
    require_once $trait;
    require_once $parent;
    $own = "  use \\App\\Actions\\{$unique}Actions;\n  {$mark}\n  public function ownAction(): int { return 1; }\n  public function ownHelper(): int { return 1; }\n  public function overridden(): int { return 2; }\n  {$mark}\n  protected function hidden(): int { return 1; }\n  {$mark}\n  public static function statical(): int { return 1; }\n";
    file_put_contents($root . '/App/Controllers/' . $unique . '.php', "<?php declare(strict_types=1);\nnamespace App\\Controllers;\nuse Fern\\Core\\Services\\Controller\\Controller;\nuse Fern\\Core\\Services\\HTTP\\Reply;\nuse Fern\\Core\\Services\\HTTP\\Request;\nclass {$unique} extends \\App\\Base\\{$unique}Base implements Controller {\n  public static string \$handle = 'marked';\n{$own}  public function handle(Request \$request): Reply { return new Reply(200, ''); }\n}\n");

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();
    $class = 'App\\Controllers\\' . $unique;

    expect($resolver->getControllerActions($class))->toBe(['ownAction', 'parentAction', 'traitAction'])
      ->and($resolver->getControllerRegistry()[$class]['actions'])->toBe(['ownAction', 'parentAction', 'traitAction'])
      ->and($resolver->hasAction($class, 'ownHelper'))->toBeFalse()
      ->and($resolver->findControllerWithAction('overridden'))->toBeNull();
  })->with(['production' => false, 'development' => true]);

  it('returns an empty action list for an unknown class', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect($resolver->getControllerActions('App\\Controllers\\Nope'))->toBe([]);
  });

  it('finds only a controller of the requested type that owns a given action', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Typed' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'typed', ['saveTyped']);

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect($resolver->findControllerWithAction('saveTyped', 'view'))->toBe($class)
      ->and($resolver->findControllerWithAction('saveTyped', 'admin'))->toBeNull();
  });

  it('finds the controller that owns a given action', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Owner' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'checkout', ['placeOrder']);

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect($resolver->findControllerWithAction('placeOrder'))->toBe($class)
      ->and($resolver->findControllerWithAction('nope'))->toBeNull();
  });
});

describe('processClass validation', function (): void {
  it('ignores a class that does not implement Controller', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();
    $resolver->processClass(\Tests\Fixtures\NotAController::class);

    expect($resolver->getControllerActions(\Tests\Fixtures\NotAController::class))->toBe([]);
  });

  it('registers a valid Controller passed directly to processClass', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $resolver = makeResolver();
    $resolver->processClass(\Tests\Fixtures\Controllers\GoodViewController::class);

    expect($resolver->resolve('view', 'good-view'))
      ->toBe(\Tests\Fixtures\Controllers\GoodViewController::class);
  });

  it('rejects a Controller that lacks a static handle property', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect(fn (): mixed => $resolver->processClass(\Tests\Fixtures\Controllers\NoHandleController::class))
      ->toThrow(ControllerRegistration::class, 'static public `handle` property');
  });

  it('rejects a Controller that does not extend Singleton', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect(fn (): mixed => $resolver->processClass(\Tests\Fixtures\Controllers\NonSingletonController::class))
      ->toThrow(ControllerRegistration::class, 'must extend');
  });

  it('does nothing for a class that does not exist', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();
    $resolver->processClass('App\\Controllers\\DoesNotExist');

    expect($resolver->getControllerRegistry())->toBe([]);
  });
});

describe('cache freshness and loading', function (): void {
  it('loads the registry from a fresh cache file without rescanning', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Fresh' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'reviews', ['listReviews']);

    Functions\when('wp_mkdir_p')->justReturn(true);
    makeResolver();

    \Fern\Core\Factory\Singleton::flushInstances();
    useResolverRoot($this->resolverRoot);

    $reloaded = ControllerResolver::getInstance();

    expect($reloaded->getCacheStats()['registry_loaded'])->toBeTrue()
      ->and($reloaded->getControllerActions($class))->toBe(['listReviews'])
      ->and($reloaded->resolve('view', 'reviews'))->toBe($class);
  });

  it('regenerates the cache when a controller file is newer than the cache', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Stale' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'aboutus');
    $controllerPath = $this->resolverRoot . '/App/Controllers/' . $unique . 'View.php';

    Functions\when('wp_mkdir_p')->justReturn(true);

    makeResolver();

    $cacheFile = $this->resolverRoot . '/cache/routes.php';
    $firstCacheMtime = filemtime($cacheFile);

    touch($controllerPath, time() + 100);

    \Fern\Core\Factory\Singleton::flushInstances();
    useResolverRoot($this->resolverRoot);
    resetResolverStatics();

    touch($cacheFile, time() - 50);

    $reloaded = ControllerResolver::getInstance();

    expect($reloaded->getCacheStats()['registry_loaded'])->toBeFalse()
      ->and($reloaded->getControllerRegistry())->toHaveKey($class)
      ->and(filemtime($cacheFile))->toBeGreaterThanOrEqual($firstCacheMtime);
  });

  it('reports cache stats reflecting a loaded registry', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Stats' . substr(md5(uniqid('', true)), 0, 8);
    writeControllerFile($this->resolverRoot, $unique . 'View', 'gallery');

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();
    $stats = $resolver->getCacheStats();

    expect($stats)->toHaveKeys([
      'registry_loaded',
      'registry_size',
      'cache_file_exists',
      'cache_file_path',
    ])->and($stats['registry_size'])->toBe(1);
  });
});

describe('cache dependencies', function (): void {
  it('regenerates the routes cache in production when a controller file is added', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Added' . substr(md5(uniqid('', true)), 0, 8);
    writeControllerFile($this->resolverRoot, $unique . 'First', 'first-added');

    Functions\when('wp_mkdir_p')->justReturn(true);
    makeResolver();

    $added = writeControllerFile($this->resolverRoot, $unique . 'Second', 'second-added');
    touch($this->resolverRoot . '/App/Controllers', time() + 60);
    clearstatcache();

    \Fern\Core\Factory\Singleton::flushInstances();
    useResolverRoot($this->resolverRoot);
    resetResolverStatics();

    expect(ControllerResolver::getInstance()->resolve('view', 'second-added'))->toBe($added);
  });

  it('regenerates the routes cache when a trait of a controller changes', function (bool $isDev): void {
    setResolverDev($isDev);
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Traited' . substr(md5(uniqid('', true)), 0, 8);
    mkdir($this->resolverRoot . '/App/Actions');
    $trait = $this->resolverRoot . '/App/Actions/' . $unique . 'Actions.php';
    file_put_contents($trait, "<?php declare(strict_types=1);\nnamespace App\\Actions;\ntrait {$unique}Actions {\n  public function sharedAction(): int { return 1; }\n}\n");
    require_once $trait;
    writeControllerFile($this->resolverRoot, $unique . 'View', 'traited', [], "  use \\App\\Actions\\{$unique}Actions;\n");

    Functions\when('wp_mkdir_p')->justReturn(true);
    makeResolver();

    $cacheFile = $this->resolverRoot . '/cache/routes.php';
    $resolverFile = (string) (new ReflectionClass(ControllerResolver::class))->getFileName();
    touch($cacheFile, max(filemtime($resolverFile), time()) + 100);
    touch($trait, time() + 60);
    clearstatcache();

    \Fern\Core\Factory\Singleton::flushInstances();
    useResolverRoot($this->resolverRoot);
    resetResolverStatics();

    expect(ControllerResolver::getInstance()->getCacheStats()['registry_loaded'])->toBeFalse();
  })->with(['production' => false, 'development' => true]);

  it('reads the routes cache it rewrote on the next request when opcache never revalidates', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Opcache' . substr(md5(uniqid('', true)), 0, 8);
    writeControllerFile($this->resolverRoot, $unique . 'View', 'opcache');
    $controller = $this->resolverRoot . '/App/Controllers/' . $unique . 'View.php';

    $process = proc_open(
      [PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=0', '-d', 'opcache.file_update_protection=0', __DIR__ . '/routes-cache-requests.php', $this->resolverRoot, $controller],
      [1 => ['pipe', 'w']],
      $pipes,
    );
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);

    expect($output)->toBe('scan,scan,cache,cache');
  });

  it('checks each file of a fresh routes cache once in production', function (): void {
    setResolverDev(false);
    $root = $this->resolverRoot = makeResolverRoot();
    $unique = 'Once' . substr(md5(uniqid('', true)), 0, 8);
    mkdir($root . '/App/Actions');
    mkdir($root . '/App/Base');
    mkdir($root . '/App/Controllers/Shop');
    $trait = $root . '/App/Actions/' . $unique . 'Actions.php';
    file_put_contents($trait, "<?php declare(strict_types=1);\nnamespace App\\Actions;\ntrait {$unique}Actions {\n  public function shared(): int { return 1; }\n}\n");
    $parent = $root . '/App/Base/' . $unique . 'Base.php';
    file_put_contents($parent, "<?php declare(strict_types=1);\nnamespace App\\Base;\nabstract class {$unique}Base extends \\Fern\\Core\\Factory\\Singleton {\n  public function inherited(): int { return 1; }\n}\n");
    $child = $root . '/App/Controllers/Shop/' . $unique . 'Child.php';
    file_put_contents($child, "<?php declare(strict_types=1);\nnamespace App\\Controllers\\Shop;\nuse Fern\\Core\\Services\\Controller\\Controller;\nuse Fern\\Core\\Services\\HTTP\\Reply;\nuse Fern\\Core\\Services\\HTTP\\Request;\nclass {$unique}Child extends \\App\\Base\\{$unique}Base implements Controller {\n  public static string \$handle = 'child';\n  public function handle(Request \$request): Reply { return new Reply(200, ''); }\n}\n");
    require_once $trait;
    require_once $parent;
    writeControllerFile($root, $unique . 'Traited', 'traited', [], "  use \\App\\Actions\\{$unique}Actions;\n");
    writeControllerFile($root, $unique . 'Plain', 'plain');

    Functions\when('wp_mkdir_p')->justReturn(true);
    makeResolver();

    \Fern\Core\Factory\Singleton::flushInstances();
    useResolverRoot($root);
    resetResolverStatics();

    $resolver = null;
    $accesses = \Tests\Fixtures\CountingFileWrapper::count(function () use (&$resolver): void {
      $resolver = ControllerResolver::getInstance();
    });
    unset($accesses[$root . '/cache/routes.php']);

    expect($resolver?->getCacheStats()['registry_loaded'])->toBeTrue()
      ->and($accesses)->toEqual([
        (string) (new ReflectionClass(\Fern\Core\Factory\Singleton::class))->getFileName() => 1,
        $root . '/App/Controllers' => 1,
        $root . '/App/Controllers/Shop' => 1,
        $child => 1,
        $parent => 1,
        $trait => 1,
        $root . '/App/Controllers/' . $unique . 'Traited.php' => 1,
        $root . '/App/Controllers/' . $unique . 'Plain.php' => 1,
      ]);
  });

  it('watches framework files that exist', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);

    $files = (new ReflectionMethod(ControllerResolver::class, 'frameworkFiles'))->invoke(makeResolver());

    expect($files)->toContain(dirname(__DIR__, 3) . '/src/Fern.php')
      ->and(array_filter($files, 'is_file'))->toBe($files);
  });
});

describe('cache invalidation', function (): void {
  it('removes the cache file and clears the registry', function (): void {
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Inv' . substr(md5(uniqid('', true)), 0, 8);
    writeControllerFile($this->resolverRoot, $unique . 'View', 'faq');

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();
    $cacheFile = $this->resolverRoot . '/cache/routes.php';
    expect($cacheFile)->toBeFile();

    $resolver->invalidateCache();

    expect($cacheFile)->not->toBeFile()
      ->and($resolver->getControllerRegistry())->toBe([]);
  });
});

describe('admin menu registration', function (): void {
  it('registers a top-level admin menu for an admin controller', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $resolver = makeResolver();
    $resolver->processClass(\Tests\Fixtures\Controllers\TopLevelAdminController::class);

    Functions\expect('add_menu_page')->once()
      ->with('Top Page', 'Top Menu', 'manage_options', 'top-admin', Mockery::type('callable'), 'dashicons-admin', null);

    $resolver->registerAdminMenus();
  });

  it('registers a submenu page when parent_slug is provided', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $resolver = makeResolver();
    $resolver->processClass(\Tests\Fixtures\Controllers\SubmenuAdminController::class);

    Functions\expect('add_submenu_page')->once()
      ->with('parent-page', 'Sub Page', 'Sub Menu', 'manage_options', 'sub-admin', Mockery::type('callable'));

    $resolver->registerAdminMenus();
  });

  it('throws when an admin controller configure() lacks required keys', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $resolver = makeResolver();
    $resolver->processClass(\Tests\Fixtures\Controllers\InvalidConfigAdminController::class);

    expect(fn (): mixed => $resolver->registerAdminMenus())
      ->toThrow(ControllerRegistration::class, "must provide 'page_title' and 'menu_title'");
  });

  it('skips admin registration when the controller has no configure method', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $resolver = makeResolver();

    // GoodViewController is a Singleton Controller but exposes no configure().
    $resolver->register('admin', 'noconf', \Tests\Fixtures\Controllers\GoodViewController::class);

    Functions\expect('add_menu_page')->never();

    expect(fn (): null => $resolver->registerAdminMenus() ?? null)
      ->not->toThrow(Throwable::class);
  });

  it('invokes the generated admin menu callback to dispatch the controller', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $unique = 'Cb' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeHijackAdminController($this->resolverRoot, $unique, 'cb-admin');

    $resolver = makeResolver();
    $resolver->processClass($class);

    $captured = null;
    Functions\when('add_menu_page')->alias(function (...$args) use (&$captured): string {
      $captured = $args[4];

      return 'toplevel_page_cb-admin';
    });

    $resolver->registerAdminMenus();

    expect($captured)->toBeCallable();

    // Invoke the generated callback: it must dispatch the controller's handle().
    bindFakeRequest();
    $GLOBALS['__fern_admin_cb'] = 0;
    ($captured)();

    expect($GLOBALS['__fern_admin_cb'])->toBe(1);

    unset($GLOBALS['__fern_admin_cb']);
  });

  it('registers submenu pages declared in configure()', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    Functions\when('add_menu_page')->justReturn('toplevel_page_parent-admin');
    $unique = 'Sub' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeSubmenuConfigAdminController($this->resolverRoot, $unique, 'parent-admin');

    $resolver = makeResolver();
    $resolver->processClass($class);

    // The invalid submenu entry is skipped; the valid one registers a submenu page.
    Functions\expect('add_submenu_page')->once()
      ->with('parent-admin', 'Sub Page', 'Sub Menu', 'manage_options', '', Mockery::type('callable'));

    $resolver->registerAdminMenus();

    expect(true)->toBeTrue();
  });
});

describe('development cache freshness', function (): void {
  it('loads a fresh cache without rescanning in development', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    $unique = 'DevFresh' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'devfresh', ['ping']);
    $controllerPath = $this->resolverRoot . '/App/Controllers/' . $unique . 'View.php';

    Functions\when('wp_mkdir_p')->justReturn(true);
    makeResolver();

    // Make the cache unambiguously newer than the framework and controller files
    // so the development freshness scan returns true.
    $cacheFile = $this->resolverRoot . '/cache/routes.php';
    $resolverFile = (new ReflectionClass(ControllerResolver::class))->getFileName();
    touch($cacheFile, max(filemtime($resolverFile), filemtime($controllerPath), time()) + 100);

    \Fern\Core\Factory\Singleton::flushInstances();
    useResolverRoot($this->resolverRoot);

    $reloaded = ControllerResolver::getInstance();

    expect($reloaded->getCacheStats()['registry_loaded'])->toBeTrue()
      ->and($reloaded->getControllerActions($class))->toBe(['ping'])
      ->and($reloaded->resolve('view', 'devfresh'))->toBe($class);
  });

  it('treats the cache as fresh when there is no controllers directory in development', function (): void {
    setResolverDev(true);
    $root = sys_get_temp_dir() . '/fern-resolver-' . uniqid('', true);
    mkdir($root . '/App', 0777, true);
    mkdir($root . '/cache');
    useResolverRoot($root);
    $this->resolverRoot = $root;

    Functions\when('wp_mkdir_p')->justReturn(true);
    makeResolver();

    \Fern\Core\Factory\Singleton::flushInstances();
    useResolverRoot($root);

    $reloaded = ControllerResolver::getInstance();

    expect($reloaded->getCacheStats()['registry_loaded'])->toBeTrue()
      ->and($reloaded->getControllerRegistry())->toBe([]);
  });

  it('rejects the cache when a framework file is newer in development', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    $unique = 'DevCrit' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'devcrit');

    Functions\when('wp_mkdir_p')->justReturn(true);
    makeResolver();

    // Make the cache older than the real ControllerResolver.php source file.
    $cacheFile = $this->resolverRoot . '/cache/routes.php';
    $resolverFile = (new ReflectionClass(ControllerResolver::class))->getFileName();
    touch($cacheFile, filemtime($resolverFile) - 100);

    \Fern\Core\Factory\Singleton::flushInstances();
    useResolverRoot($this->resolverRoot);
    resetResolverStatics();

    $reloaded = ControllerResolver::getInstance();

    expect($reloaded->getCacheStats()['registry_loaded'])->toBeFalse()
      ->and($reloaded->getControllerRegistry())->toHaveKey($class);
  });

  it('rejects the cache when a controller file is newer in development', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    $unique = 'DevCtrl' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'devctrl');
    $controllerPath = $this->resolverRoot . '/App/Controllers/' . $unique . 'View.php';

    Functions\when('wp_mkdir_p')->justReturn(true);
    makeResolver();

    // Cache newer than framework files, but the controller newer than the cache.
    $cacheFile = $this->resolverRoot . '/cache/routes.php';
    $resolverFile = (new ReflectionClass(ControllerResolver::class))->getFileName();
    $base = max(filemtime($resolverFile), time()) + 100;
    touch($cacheFile, $base);
    touch($controllerPath, $base + 100);

    \Fern\Core\Factory\Singleton::flushInstances();
    useResolverRoot($this->resolverRoot);
    resetResolverStatics();

    $reloaded = ControllerResolver::getInstance();

    expect($reloaded->getCacheStats()['registry_loaded'])->toBeFalse()
      ->and($reloaded->getControllerRegistry())->toHaveKey($class);
  });
});

describe('cache file validation', function (): void {
  it('returns from the cache when the registry is already loaded', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Loaded' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'loaded');

    Functions\when('wp_mkdir_p')->justReturn(true);
    makeResolver(); // scans + generates; registryLoaded stays false

    \Fern\Core\Factory\Singleton::flushInstances();
    useResolverRoot($this->resolverRoot);
    ControllerResolver::getInstance(); // loads from cache; registryLoaded becomes true

    \Fern\Core\Factory\Singleton::flushInstances();
    useResolverRoot($this->resolverRoot);
    $third = ControllerResolver::getInstance(); // short-circuits on the loaded registry

    expect($third->getCacheStats()['registry_loaded'])->toBeTrue()
      ->and($third->getControllerRegistry())->toHaveKey($class);
  });

  it('rejects a cache with a malformed structure', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Malf' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'malf');

    Functions\when('wp_mkdir_p')->justReturn(true);

    writeRawCacheFile($this->resolverRoot, '<?php return ' . var_export([
      'metadata' => ['version' => \Fern\Core\Fern::VERSION, 'timestamp' => time()],
      'controllers' => 'not-an-array',
    ], true) . ';');

    $resolver = ControllerResolver::getInstance();

    expect($resolver->getCacheStats()['registry_loaded'])->toBeFalse()
      ->and($resolver->getControllerRegistry())->toHaveKey($class);
  });

  it('rejects a cache generated by a different framework version', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Ver' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'ver');

    Functions\when('wp_mkdir_p')->justReturn(true);

    writeCacheFile($this->resolverRoot, [
      'App\\Controllers\\PhantomVer' => [
        'type' => 'view', 'handle' => 'phantom', 'traits' => [], 'actions' => [],
        'file_path' => '/nope', 'file_mtime' => 1,
      ],
    ], '0.0.0-stale');

    $resolver = ControllerResolver::getInstance();

    expect($resolver->getCacheStats()['registry_loaded'])->toBeFalse()
      ->and($resolver->getControllerRegistry())->toHaveKey($class)
      ->and($resolver->getControllerRegistry())->not->toHaveKey('App\\Controllers\\PhantomVer');
  });

  it('rejects a cache entry that is missing its file mtime', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Mtime' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'mtime');

    Functions\when('wp_mkdir_p')->justReturn(true);

    writeCacheFile($this->resolverRoot, [
      'App\\Controllers\\PhantomMtime' => [
        'type' => 'view', 'handle' => 'phantom', 'traits' => [], 'actions' => [],
        'file_path' => '/nope',
      ],
    ]);

    $resolver = ControllerResolver::getInstance();

    expect($resolver->getCacheStats()['registry_loaded'])->toBeFalse()
      ->and($resolver->getControllerRegistry())->toHaveKey($class);
  });

  it('resolves a cached controller path by convention when file_path is empty', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Conv' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'conv');
    $controllerPath = $this->resolverRoot . '/App/Controllers/' . $unique . 'View.php';

    Functions\when('wp_mkdir_p')->justReturn(true);

    writeCacheFile($this->resolverRoot, [
      $class => [
        'type' => 'view', 'handle' => 'conv', 'traits' => [], 'actions' => ['ping'],
        'file_path' => '',
        'file_mtime' => filemtime($controllerPath),
      ],
    ]);

    $resolver = ControllerResolver::getInstance();

    expect($resolver->getCacheStats()['registry_loaded'])->toBeTrue()
      ->and($resolver->resolve('view', 'conv'))->toBe($class);
  });

  it('deletes and ignores a corrupt cache that throws on include', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();

    Functions\when('wp_mkdir_p')->justReturn(true);

    $cacheFile = writeRawCacheFile($this->resolverRoot, "<?php throw new \\RuntimeException('corrupt cache');");

    $resolver = ControllerResolver::getInstance();

    expect($resolver->getCacheStats()['registry_loaded'])->toBeFalse()
      ->and($cacheFile)->toBeFile()
      ->and(file_get_contents($cacheFile))->not->toContain('throw new');
  });

  it('ignores an unreadable cache file', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    $unique = 'Unread' . substr(md5(uniqid('', true)), 0, 8);
    $class = writeControllerFile($this->resolverRoot, $unique . 'View', 'unread');

    Functions\when('wp_mkdir_p')->justReturn(true);
    makeResolver();

    $cacheFile = $this->resolverRoot . '/cache/routes.php';
    chmod($cacheFile, 0222); // write-only: is_readable() is false, is_writable() is true

    \Fern\Core\Factory\Singleton::flushInstances();
    useResolverRoot($this->resolverRoot);
    resetResolverStatics();

    $reloaded = ControllerResolver::getInstance();
    chmod($cacheFile, 0644);

    expect($reloaded->getCacheStats()['registry_loaded'])->toBeFalse()
      ->and($reloaded->getControllerRegistry())->toHaveKey($class);
  });

  it('drops a stale cache when a cached class no longer exists in development', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();

    Functions\when('wp_mkdir_p')->justReturn(true);

    $marker = $this->resolverRoot . '/App/Controllers/_ghost_marker.php';
    file_put_contents($marker, '<?php // marker');

    $ghostClass = 'App\\Controllers\\GhostNeverDefined' . substr(md5(uniqid('', true)), 0, 8);
    $cacheFile = writeCacheFile($this->resolverRoot, [
      $ghostClass => [
        'type' => 'view', 'handle' => 'ghost', 'traits' => [], 'actions' => [],
        'file_path' => $marker,
        'file_mtime' => filemtime($marker),
      ],
    ]);

    // Cache newer than every scanned file so the dev freshness scan passes.
    $resolverFile = (new ReflectionClass(ControllerResolver::class))->getFileName();
    touch($cacheFile, max(filemtime($marker), filemtime($resolverFile)) + 100);

    $resolver = ControllerResolver::getInstance();

    expect($cacheFile)->not->toBeFile()
      ->and($resolver->getCacheStats()['registry_loaded'])->toBeFalse();
  });
});

describe('generation edge cases', function (): void {
  it('creates the cache folder when it does not exist', function (): void {
    setResolverDev(false);
    $root = sys_get_temp_dir() . '/fern-resolver-' . uniqid('', true);
    mkdir($root, 0777, true);
    useResolverRoot($root);
    $this->resolverRoot = $root;

    Functions\when('wp_mkdir_p')->alias(fn (string $dir): bool => is_dir($dir) || mkdir($dir, 0777, true));

    makeResolver();

    expect($root . '/cache/routes.php')->toBeFile();
  });

  it('skips a scanned file whose class is not a Controller', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    $className = 'PlainScan' . substr(md5(uniqid('', true)), 0, 8);
    $path = $this->resolverRoot . '/App/Controllers/' . $className . '.php';
    file_put_contents($path, "<?php declare(strict_types=1);\nnamespace App\\Controllers;\nclass {$className} {}\n");

    Functions\when('wp_mkdir_p')->justReturn(true);

    $resolver = makeResolver();

    expect($resolver->getControllerRegistry())->toBe([]);
  });
});

describe('lazy controller loading in development', function (): void {
  it('lazily loads an unregistered controller class on resolve', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $resolver = makeResolver();

    $resolver->register('view', 'lazyview', 'App\\Controllers\\LazyViewGhost');

    expect($resolver->resolve('view', 'lazyview'))->toBe('App\\Controllers\\LazyViewGhost');
  });

  it('lazily loads the default controller class', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $resolver = makeResolver();

    $resolver->register('default', '_default', 'App\\Controllers\\DefaultGhost');

    expect($resolver->getDefaultController())->toBe('App\\Controllers\\DefaultGhost');
  });

  it('lazily loads the 404 controller class', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $resolver = makeResolver();

    $resolver->register('_404', '_404', 'App\\Controllers\\NotFoundGhost');

    expect($resolver->get404Controller())->toBe('App\\Controllers\\NotFoundGhost');
  });
});

describe('reflection and type caches', function (): void {
  it('reuses cached reflection and controller type on repeated processClass in production', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $resolver = makeResolver();

    $resolver->processClass(\Tests\Fixtures\Controllers\GoodViewController::class);
    $resolver->processClass(\Tests\Fixtures\Controllers\GoodViewController::class);

    expect($resolver->resolve('view', 'good-view'))
      ->toBe(\Tests\Fixtures\Controllers\GoodViewController::class);
  });
});

describe('action attributes on the development scan', function (): void {
  /**
   * Writes a controller with one action carrying the given attribute line.
   */
  function writeAttributedController(string $root, string $prefix, string $attribute): string {
    $action = "  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  {$attribute}\n  public function guarded(): int { return 1; }\n";

    return writeControllerFile($root, $prefix . substr(md5(uniqid('', true)), 0, 8), 'attributed', [], $action);
  }

  it('throws in development when an action attribute names a class that does not exist, and suggests the import', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    // No `use` for Nonce in the generated controller: the name resolves to App\Controllers\Nonce.
    writeAttributedController($this->resolverRoot, 'Unimported', "#[Nonce('save')]");

    expect(fn (): ControllerResolver => makeResolver())
      ->toThrow(ControllerRegistration::class, 'App\\Controllers\\Nonce')
      ->and(fn (): ControllerResolver => makeResolver())
      ->toThrow(ControllerRegistration::class, 'use Fern\\Core\\Services\\Actions\\Attributes\\Nonce;');
  });

  it('throws in development when #[Action] names another class, which leaves the method out of the actions', function (string $attribute, string $named): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    writeControllerFile($this->resolverRoot, 'Misnamed' . substr(md5(uniqid('', true)), 0, 8), 'misnamed', [], "  {$attribute}\n  public function save(): int { return 1; }\n");

    expect(fn (): ControllerResolver => makeResolver())
      ->toThrow(ControllerRegistration::class, "::save() names {$named}")
      ->and(fn (): ControllerResolver => makeResolver())
      ->toThrow(ControllerRegistration::class, 'use Fern\\Core\\Services\\Actions\\Attributes\\Action;');
  })->with([
    'no use line' => ['#[Action]', 'App\\Controllers\\Action'],
    'the request class' => ['#[\\Fern\\Core\\Services\\Actions\\Action]', 'Fern\\Core\\Services\\Actions\\Action'],
  ]);

  it('throws in development when #[RequireCapabilities] lists no capability', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    writeAttributedController($this->resolverRoot, 'NoCapability', '#[\\Fern\\Core\\Services\\Actions\\Attributes\\RequireCapabilities([])]');

    expect(fn (): ControllerResolver => makeResolver())
      ->toThrow(ControllerRegistration::class, 'no capability');
  });

  it('accepts in development an existing attribute that has no handler', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $class = writeAttributedController($this->resolverRoot, 'Deprecated', '#[\\Deprecated]');

    expect(makeResolver()->hasAction($class, 'guarded'))->toBeTrue();
  });

  it('does not throw in production, where the request refuses the action instead', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $class = writeAttributedController($this->resolverRoot, 'UnimportedProd', "#[Nonce('save')]");

    expect(makeResolver()->hasAction($class, 'guarded'))->toBeTrue();
  });
});

describe('wiring diagnostics of the controllers folder', function (): void {
  /**
   * What the Logger wrote so far (its folder depends on WP_DEBUG_LOG, which another test file may define).
   */
  function resolverLog(): string {
    $path = \Fern\Core\Logger\Logger::getLogFilePath();

    return is_file($path) ? (string) file_get_contents($path) : '';
  }

  /**
   * Writes a PHP file under App/Controllers with the given body after the namespace line, and returns its path.
   */
  function writeControllersFolderFile(string $root, string $fileName, string $body): string {
    $path = $root . '/App/Controllers/' . $fileName . '.php';
    file_put_contents($path, "<?php declare(strict_types=1);\nnamespace App\\Controllers;\n{$body}\n");

    return $path;
  }

  beforeEach(function (): void {
    Functions\when('wp_mkdir_p')->justReturn(true);
    Functions\when('current_time')->justReturn('2026-12-21 10:00:00');
  });

  it('warns in development about a class of the folder that does not implement Controller, naming it and its file', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    $class = 'NotWired' . substr(md5(uniqid('', true)), 0, 8);
    $path = writeControllersFolderFile($this->resolverRoot, $class, "class {$class} extends \\Fern\\Core\\Factory\\Singleton {\n  public static string \$handle = 'not-wired';\n}");

    makeResolver();

    expect(resolverLog())->toContain("WARNING]: App\\Controllers\\{$class} ({$path}) does not implement");
  });

  it('says nothing about an abstract class or a trait kept next to the controllers', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    $suffix = substr(md5(uniqid('', true)), 0, 8);
    writeControllersFolderFile($this->resolverRoot, 'BaseShared' . $suffix, "abstract class BaseShared{$suffix} extends \\Fern\\Core\\Factory\\Singleton {}");
    writeControllersFolderFile($this->resolverRoot, 'SharedActions' . $suffix, "trait SharedActions{$suffix} {\n  public function shared(): int { return 1; }\n}");

    makeResolver();

    expect(resolverLog())->not->toContain($suffix);
  });

  it('warns in development when two controllers declare the same handle, naming both and their files', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    $suffix = substr(md5(uniqid('', true)), 0, 8);
    $first = writeControllerFile($this->resolverRoot, 'TwinA' . $suffix, 'twin');
    $second = writeControllerFile($this->resolverRoot, 'TwinB' . $suffix, 'twin');
    writeControllerFile($this->resolverRoot, 'Single' . $suffix, 'single');
    $folder = $this->resolverRoot . '/App/Controllers/';

    makeResolver();
    $warnings = array_values(array_filter(explode(PHP_EOL, resolverLog()), fn (string $line): bool => str_contains($line, $suffix)));

    expect($warnings)->toHaveCount(1)
      ->and($warnings[0])->toContain('`twin`')
      ->toContain("{$first} ({$folder}TwinA{$suffix}.php)")
      ->toContain("{$second} ({$folder}TwinB{$suffix}.php)");
  });

  it('warns in development when the class of a file is not named after it, naming the class and the file', function (): void {
    setResolverDev(true);
    $this->resolverRoot = makeResolverRoot();
    $suffix = substr(md5(uniqid('', true)), 0, 8);
    $path = writeControllersFolderFile($this->resolverRoot, 'Home' . $suffix, "class HomePage{$suffix} extends \\Fern\\Core\\Factory\\Singleton implements \\Fern\\Core\\Services\\Controller\\Controller {\n  public static string \$handle = 'home';\n  public function handle(\\Fern\\Core\\Services\\HTTP\\Request \$request): \\Fern\\Core\\Services\\HTTP\\Reply { return new \\Fern\\Core\\Services\\HTTP\\Reply(200, ''); }\n}");
    $empty = writeControllersFolderFile($this->resolverRoot, 'Helpers' . $suffix, 'function helper' . $suffix . '(): void {}');

    makeResolver();

    expect(resolverLog())->toContain("WARNING]: {$path} declares App\\Controllers\\HomePage{$suffix}, not App\\Controllers\\Home{$suffix}")
      ->toContain("WARNING]: {$empty} declares no class, not App\\Controllers\\Helpers{$suffix}");
  });

  it('says nothing in production', function (): void {
    setResolverDev(false);
    $this->resolverRoot = makeResolverRoot();
    $class = 'NotWiredProd' . substr(md5(uniqid('', true)), 0, 8);
    writeControllersFolderFile($this->resolverRoot, $class, "class {$class} {}");

    makeResolver();

    expect(resolverLog())->not->toContain($class);
  });
});

describe('cart actions of WooCartActions', function (): void {
  it('exposes the cart actions of WooCartActions, which carry #[Action]', function (): void {
    $this->resolverRoot = makeResolverRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);
    $class = writeControllerFile($this->resolverRoot, 'Shop' . substr(md5(uniqid('', true)), 0, 8), 'shop', [], "  use \\Fern\\Core\\Services\\Woo\\WooCartActions;\n");

    expect(makeResolver()->getControllerActions($class))->toBe([
      'addToCart', 'applyCoupon', 'batchAddToCart', 'clearCart', 'getCartContents', 'getEcommerceContent',
      'getInitialState', 'removeCoupon', 'removeFromCart', 'updateCartItem', 'updateCartItemQuantity', 'validateCoupon',
    ]);
  });
});
