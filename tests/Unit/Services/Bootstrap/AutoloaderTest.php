<?php declare(strict_types=1);

use Brain\Monkey\Functions;
use Fern\Core\Config;
use Fern\Core\Factory\Singleton;
use Fern\Core\Utils\Autoloader;
use Tests\Fixtures\FakeWpCacheStorage;

if (!defined('ABSPATH')) {
  define('ABSPATH', '/tmp/fern-test-abspath/');
}

/**
 * Creates a throwaway framework root with an App directory and points the
 * config at it, with its cache folder inside: `<root>/cache`.
 */
function makeAutoloaderRoot(): string {
  $root = sys_get_temp_dir() . '/fern-autoloader-' . uniqid('', true);
  mkdir($root . '/App', 0777, true);
  mkdir($root . '/cache');
  Config::getInstance()->setConfig(['root' => $root, 'core' => ['cache_dir' => $root . '/cache']]);

  return $root;
}

/**
 * Recursively deletes a directory tree.
 */
function removeAutoloaderRoot(string $root): void {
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
 * Writes a file under the given root, creating intermediate directories.
 */
function writeFile(string $root, string $relativePath, string $contents): string {
  $path = $root . '/' . ltrim($relativePath, '/');
  $dir = dirname($path);

  if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
  }

  file_put_contents($path, $contents);

  return $path;
}

/**
 * Clears the Autoloader's process-wide directory scan cache.
 */
function resetAutoloaderCache(): void {
  $property = new ReflectionProperty(Autoloader::class, 'filePathCache');
  $property->setValue(null, []);
}

beforeEach(function (): void {
  resetAutoloaderCache();
  // In production, a missing generated file makes Fern look for its data in the persistent cache.
  FakeWpCacheStorage::install(false);
});

afterEach(function (): void {
  resetAutoloaderCache();

  if (isset($this->autoloaderRoot) && is_string($this->autoloaderRoot)) {
    removeAutoloaderRoot($this->autoloaderRoot);
  }
});

describe('includes path resolution', function (): void {
  it('puts includes.php in the cache folder of the config', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();

    expect(Autoloader::getIncludesPath())->toBe($this->autoloaderRoot . '/cache/includes.php');
  });

  it('normalises a trailing slash on the cache folder', function (): void {
    $root = makeAutoloaderRoot();
    Config::getInstance()->setConfig(['root' => $root, 'core' => ['cache_dir' => $root . '/cache/']]);
    $this->autoloaderRoot = $root;

    expect(Autoloader::getIncludesPath())->toBe($root . '/cache/includes.php');
  });

  it('puts includes.php in a folder of wp-content/cache/fern of its own for each theme by default', function (): void {
    if (!defined('WP_CONTENT_DIR')) {
      define('WP_CONTENT_DIR', '/srv/site/wp-content');
    }

    $this->autoloaderRoot = makeAutoloaderRoot();
    Config::getInstance()->setConfig(['root' => $this->autoloaderRoot]);
    $first = Autoloader::getIncludesPath();
    Singleton::flushInstances();
    Config::getInstance()->setConfig(['root' => $this->autoloaderRoot . '-other']);

    expect($first)->toMatch('#^' . preg_quote(WP_CONTENT_DIR, '#') . '/cache/fern/[0-9a-f]{12}/includes\.php$#')
      ->and(Autoloader::getIncludesPath())->not->toBe($first);
  });
});

describe('load in development', function (): void {
  it('generates includes.php from underscore files and requires it', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    $devProp = new ReflectionProperty(\Fern\Core\Fern::class, 'isDev');
    $devProp->setValue(null, true);

    $marker = 'FERN_AUTOLOAD_' . strtoupper(substr(md5(uniqid('', true)), 0, 8));
    writeFile($this->autoloaderRoot, 'App/_bootstrap.php', "<?php define('{$marker}', true);\n");
    writeFile($this->autoloaderRoot, 'App/Controllers/HomeController.php', "<?php\n");

    Autoloader::load();

    $includes = $this->autoloaderRoot . '/cache/includes.php';
    expect($includes)->toBeFile()
      ->and(defined($marker))->toBeTrue();

    $generated = file_get_contents($includes);
    expect($generated)->toContain("require_once '{$this->autoloaderRoot}/App/_bootstrap.php';")
      ->and($generated)->toContain('Environment: development')
      ->and($generated)->not->toContain('HomeController.php');
  });

  it('regenerates includes.php even when one already exists', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    $devProp = new ReflectionProperty(\Fern\Core\Fern::class, 'isDev');
    $devProp->setValue(null, true);

    $includes = $this->autoloaderRoot . '/cache/includes.php';
    file_put_contents($includes, "<?php // stale\n");

    writeFile($this->autoloaderRoot, 'App/_init.php', "<?php\n");

    Autoloader::load();

    $generated = file_get_contents($includes);
    expect($generated)->not->toContain('// stale')
      ->and($generated)->toContain("require_once '{$this->autoloaderRoot}/App/_init.php';");
  });
});

describe('load in production', function (): void {
  it('requires an existing includes.php without regenerating it', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    $devProp = new ReflectionProperty(\Fern\Core\Fern::class, 'isDev');
    $devProp->setValue(null, false);

    $marker = 'FERN_PROD_' . strtoupper(substr(md5(uniqid('', true)), 0, 8));
    $includes = $this->autoloaderRoot . '/cache/includes.php';
    file_put_contents($includes, "<?php define('{$marker}', true);\n");

    writeFile($this->autoloaderRoot, 'App/_should_not_be_scanned.php', "<?php\n");

    Autoloader::load();

    expect(defined($marker))->toBeTrue();

    $contents = file_get_contents($includes);
    expect($contents)->toBe("<?php define('{$marker}', true);\n")
      ->and($contents)->not->toContain('_should_not_be_scanned');
  });

  it('generates includes.php when none exists in production', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    $devProp = new ReflectionProperty(\Fern\Core\Fern::class, 'isDev');
    $devProp->setValue(null, false);

    writeFile($this->autoloaderRoot, 'App/_prodgen.php', "<?php\n");

    Autoloader::load();

    $includes = $this->autoloaderRoot . '/cache/includes.php';
    expect($includes)->toBeFile();

    $generated = file_get_contents($includes);
    expect($generated)->toContain('Environment: production')
      ->and($generated)->toContain("require_once '{$this->autoloaderRoot}/App/_prodgen.php';");
  });
});

describe('a deploy that deletes an underscore file', function (): void {
  it('loads the others from an includes.php written before the deploy', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    (new ReflectionProperty(\Fern\Core\Fern::class, 'isDev'))->setValue(null, false);

    $marker = 'FERN_KEPT_' . strtoupper(substr(md5(uniqid('', true)), 0, 8));
    writeFile($this->autoloaderRoot, 'App/_gone.php', "<?php\n");
    writeFile($this->autoloaderRoot, 'App/_kept.php', "<?php define('{$marker}', true);\n");
    Autoloader::generate();
    unlink($this->autoloaderRoot . '/App/_gone.php');

    Autoloader::load();

    expect(defined($marker))->toBeTrue();
  });
});

describe('underscore file discovery', function (): void {
  it('collects only underscore-prefixed php files recursively', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    $devProp = new ReflectionProperty(\Fern\Core\Fern::class, 'isDev');
    $devProp->setValue(null, true);

    writeFile($this->autoloaderRoot, 'App/_top.php', "<?php\n");
    writeFile($this->autoloaderRoot, 'App/Hooks/_nested.php', "<?php\n");
    writeFile($this->autoloaderRoot, 'App/Hooks/Regular.php', "<?php\n");
    writeFile($this->autoloaderRoot, 'App/notes/_ignore.txt', "text\n");

    Autoloader::load();

    $generated = file_get_contents($this->autoloaderRoot . '/cache/includes.php');

    expect($generated)->toContain("require_once '{$this->autoloaderRoot}/App/_top.php';")
      ->and($generated)->toContain("require_once '{$this->autoloaderRoot}/App/Hooks/_nested.php';")
      ->and($generated)->not->toContain('Regular.php')
      ->and($generated)->not->toContain('_ignore.txt');
  });

  it('reports zero files when there are no underscore files', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    $devProp = new ReflectionProperty(\Fern\Core\Fern::class, 'isDev');
    $devProp->setValue(null, true);

    writeFile($this->autoloaderRoot, 'App/Plain.php', "<?php\n");

    Autoloader::load();

    $generated = file_get_contents($this->autoloaderRoot . '/cache/includes.php');

    expect($generated)->toContain('Files: 0 (underscore files only)');
  });
});

describe('files Fern 2 generated in the theme', function (): void {
  it('leaves the routes cache of App out of includes.php', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    (new ReflectionProperty(\Fern\Core\Fern::class, 'isDev'))->setValue(null, true);
    writeFile($this->autoloaderRoot, 'App/_routes_cache.fern.php', "<?php return [];\n");
    writeFile($this->autoloaderRoot, 'App/_kept.php', "<?php\n");

    Autoloader::load();

    expect(file_get_contents($this->autoloaderRoot . '/cache/includes.php'))->toContain('_kept.php')
      ->not->toContain('_routes_cache.fern.php');
  });

  it('deletes the includes.php Fern generated at the root, and no other', function (bool $generated): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    (new ReflectionProperty(\Fern\Core\Fern::class, 'isDev'))->setValue(null, false);
    $legacy = writeFile(
        $this->autoloaderRoot,
        'includes.php',
        $generated ? "<?php\n/**\n * Fern Framework Auto-Generated Includes\n */\n" : "<?php // the theme's own\n",
    );

    Autoloader::load();

    expect(is_file($legacy))->toBe(!$generated);
  })->with(['generated by Fern' => true, 'of the theme' => false]);
});

describe('a cache folder PHP cannot write', function (): void {
  it('includes the underscore files without scanning App on every request, and says so once', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    (new ReflectionProperty(\Fern\Core\Fern::class, 'isDev'))->setValue(null, false);
    FakeWpCacheStorage::install(false);
    Functions\when('current_time')->justReturn('2026-12-21 10:00:00');
    $marker = 'FERN_UNWRITABLE_' . strtoupper(substr(md5(uniqid('', true)), 0, 8));
    writeFile($this->autoloaderRoot, 'App/_first.php', "<?php define('{$marker}_FIRST', true);\n");
    chmod($this->autoloaderRoot . '/cache', 0555);

    $log = logWrittenBy(function () use ($marker): void {
      Autoloader::load();
      writeFile($this->autoloaderRoot, 'App/_added.php', "<?php define('{$marker}_ADDED', true);\n");
      // A deploy deleted a file of the list.
      unlink($this->autoloaderRoot . '/App/_first.php');
      resetAutoloaderCache();
      Singleton::flushInstances();
      Config::getInstance()->setConfig(['root' => $this->autoloaderRoot, 'core' => ['cache_dir' => $this->autoloaderRoot . '/cache']]);
      Autoloader::load();
    });
    chmod($this->autoloaderRoot . '/cache', 0777);

    expect(defined($marker . '_FIRST'))->toBeTrue()
      ->and(defined($marker . '_ADDED'))->toBeFalse()
      ->and($this->autoloaderRoot . '/cache/includes.php')->not->toBeFile()
      ->and(substr_count($log, 'WARNING'))->toBe(1)
      ->and($log)->toContain($this->autoloaderRoot . '/cache');
  });
});

describe('getFilesRecursively caching and guards', function (): void {
  it('returns an empty list for a missing directory', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();

    $method = new ReflectionMethod(Autoloader::class, 'getFilesRecursively');

    expect($method->invoke(null, $this->autoloaderRoot . '/does-not-exist'))->toBe([]);
  });

  it('caches the scan result for a directory and filter pair', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    writeFile($this->autoloaderRoot, 'App/_one.php', "<?php\n");

    $method = new ReflectionMethod(Autoloader::class, 'getFilesRecursively');
    $appDir = $this->autoloaderRoot . '/App';

    $first = $method->invoke(null, $appDir);
    expect($first)->toContain($this->autoloaderRoot . '/App/_one.php');

    writeFile($this->autoloaderRoot, 'App/_two.php', "<?php\n");

    $second = $method->invoke(null, $appDir);
    expect($second)->toBe($first)
      ->and($second)->not->toContain($this->autoloaderRoot . '/App/_two.php');
  });
});

describe('loadController', function (): void {
  it('returns true immediately when the class is already loaded', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    Functions\when('wp_mkdir_p')->justReturn(true);

    expect(Autoloader::loadController(Singleton::class))->toBeTrue();
  });

  it('loads a controller from the registry when its file path exists', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    $devProp = new ReflectionProperty(\Fern\Core\Fern::class, 'isDev');
    $devProp->setValue(null, false);
    Functions\when('wp_mkdir_p')->justReturn(true);

    // Build the resolver first so its constructor cannot wipe the registry we inject.
    \Fern\Core\Services\Controller\ControllerResolver::getInstance();

    $suffix = substr(md5(uniqid('', true)), 0, 8);
    $shortClass = 'RegistryLoaded' . $suffix;
    $fqcn = 'App\\Controllers\\' . $shortClass;
    $filePath = writeFile(
      $this->autoloaderRoot,
      'App/Controllers/' . $shortClass . '.php',
      "<?php\nnamespace App\\Controllers;\nclass {$shortClass} {}\n",
    );

    $registryProp = new ReflectionProperty(
      \Fern\Core\Services\Controller\ControllerResolver::class,
      'controllerRegistry',
    );
    $registryProp->setValue(null, [
      $fqcn => [
        'type' => 'view',
        'handle' => 'reg',
        'traits' => [],
        'actions' => [],
        'file_path' => $filePath,
        'file_mtime' => 0,
      ],
    ]);

    expect(Autoloader::loadController($fqcn))->toBeTrue()
      ->and(class_exists($fqcn, false))->toBeTrue();
  });

  it('loads a controller by convention when not in the registry', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    $devProp = new ReflectionProperty(\Fern\Core\Fern::class, 'isDev');
    $devProp->setValue(null, false);
    Functions\when('wp_mkdir_p')->justReturn(true);

    $class = 'ConventionLoaded' . substr(md5(uniqid('', true)), 0, 8);
    $fqcn = 'App\\Controllers\\' . $class;
    writeFile(
      $this->autoloaderRoot,
      'App/Controllers/' . $class . '.php',
      "<?php\nnamespace App\\Controllers;\nclass {$class} {}\n",
    );

    expect(Autoloader::loadController($fqcn))->toBeTrue()
      ->and(class_exists($fqcn, false))->toBeTrue();
  });

  it('returns false when neither the registry nor convention resolves the class', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    $devProp = new ReflectionProperty(\Fern\Core\Fern::class, 'isDev');
    $devProp->setValue(null, false);
    Functions\when('wp_mkdir_p')->justReturn(true);

    expect(Autoloader::loadController('App\\Controllers\\TotallyMissing'))->toBeFalse();
  });

  it('returns false when a convention file exists but defines the wrong class', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    $devProp = new ReflectionProperty(\Fern\Core\Fern::class, 'isDev');
    $devProp->setValue(null, false);
    Functions\when('wp_mkdir_p')->justReturn(true);

    $class = 'WrongName' . substr(md5(uniqid('', true)), 0, 8);
    $fqcn = 'App\\Controllers\\' . $class;
    writeFile(
      $this->autoloaderRoot,
      'App/Controllers/' . $class . '.php',
      "<?php\n",
    );

    expect(Autoloader::loadController($fqcn))->toBeFalse();
  });
});

describe('concurrent requests in development', function (): void {
  it('leaves includes.php as it is when no underscore file changed', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    $devProp = new ReflectionProperty(\Fern\Core\Fern::class, 'isDev');
    $devProp->setValue(null, true);
    writeFile($this->autoloaderRoot, 'App/_same.php', "<?php\n");

    Autoloader::load();
    $includes = $this->autoloaderRoot . '/cache/includes.php';
    touch($includes, time() - 100);
    clearstatcache();
    $before = [filemtime($includes), file_get_contents($includes)];
    resetAutoloaderCache();
    Autoloader::load();
    clearstatcache();

    expect([filemtime($includes), file_get_contents($includes)])->toBe($before);
  });

  it('reads the includes.php it rewrote when opcache never revalidates', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();

    $process = proc_open(
      [PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=0', '-d', 'opcache.file_update_protection=0', __DIR__ . '/includes-opcache.php', $this->autoloaderRoot],
      [1 => ['pipe', 'w']],
      $pipes,
    );
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);

    expect($output)->toBe('fresh');
  });

  it('never lets a request read a partly written includes.php', function (): void {
    $this->autoloaderRoot = makeAutoloaderRoot();
    $includes = $this->autoloaderRoot . '/cache/includes.php';
    $writer = proc_open([PHP_BINARY, __DIR__ . '/regenerate-includes.php', $this->autoloaderRoot], [], $pipes);
    $partial = 0;

    while (proc_get_status($writer)['running']) {
      $contents = is_file($includes) ? file_get_contents($includes) : false;
      $partial += $contents !== false && !str_ends_with($contents, "_last.php'; }" . PHP_EOL) ? 1 : 0;
    }

    proc_close($writer);

    expect($partial)->toBe(0);
  });
});
