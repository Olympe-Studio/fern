<?php declare(strict_types=1);

use Brain\Monkey\Functions;
use Fern\Core\CLI\FernCacheCommand;
use Fern\Core\CLI\FernCLI;
use Fern\Core\CLI\FernControllerCommand;
use Fern\Core\CLI\FernRoutesCommand;
use Fern\Core\Config;
use Tests\Fixtures\FakeWpCacheStorage;

if (!class_exists('WP_CLI')) {
  /**
   * Recording stub for the WP_CLI facade. Unlike the real one, none of these
   * methods exit the process, so the command code under test keeps executing
   * and we can assert on what it tried to report.
   */
  class WP_CLI {
    /** @var array<int, string> */
    public static array $errors = [];

    /** @var array<int, string> */
    public static array $success = [];

    /** @var array<int, string> */
    public static array $lines = [];

    /** @var array<int, string> */
    public static array $warnings = [];

    /** @var array<int, array{0: string, 1: mixed}> */
    public static array $commands = [];

    public static bool $confirmReturn = true;

    public static function reset(): void {
      self::$errors = [];
      self::$success = [];
      self::$lines = [];
      self::$warnings = [];
      self::$commands = [];
      self::$confirmReturn = true;
    }

    public static function error(string $message): void {
      self::$errors[] = $message;
    }

    public static function success(string $message): void {
      self::$success[] = $message;
    }

    public static function line(string $message = ''): void {
      self::$lines[] = $message;
    }

    public static function warning(string $message): void {
      self::$warnings[] = $message;
    }

    public static function confirm(string $question): bool {
      return self::$confirmReturn;
    }

    public static function add_command(string $name, mixed $callable): void {
      self::$commands[] = [$name, $callable];
    }
  }
}

beforeEach(function (): void {
  WP_CLI::reset();
});

describe('boot', function (): void {
  it('throws when the WP_CLI constant is not defined or falsy', function (): void {
    expect(fn (): FernCLI => FernCLI::boot())
      ->toThrow(RuntimeException::class, 'WP CLI is not available.');
  });
});

describe('command registration', function (): void {
  it('registers the fern:controller, fern:cache:warm, fern:cache:clear and fern:routes commands on construction', function (): void {
    new FernCLI();

    expect(array_column(WP_CLI::$commands, 0))->toBe(['fern:controller', 'fern:cache:warm', 'fern:cache:clear', 'fern:routes'])
      ->and(WP_CLI::$commands[0][1])->toBe(FernControllerCommand::class)
      ->and(WP_CLI::$commands[1][1])->toEqual([new FernCacheCommand(), 'warm'])
      ->and(WP_CLI::$commands[2][1])->toEqual([new FernCacheCommand(), 'clear'])
      ->and(WP_CLI::$commands[3][1])->toEqual([new FernRoutesCommand(), 'list']);
  });
});

describe('fern:cache', function (): void {
  beforeEach(function (): void {
    $this->cliRoot = sys_get_temp_dir() . '/fern-cli-cache-' . uniqid('', true);
    mkdir($this->cliRoot . '/App/Controllers', 0777, true);
    mkdir($this->cliRoot . '/cache');
    file_put_contents($this->cliRoot . '/App/_hooks.php', "<?php\n");
    Config::getInstance()->setConfig(['root' => $this->cliRoot, 'core' => ['cache_dir' => $this->cliRoot . '/cache']]);
    (new ReflectionProperty(\Fern\Core\Fern::class, 'isDev'))->setValue(null, false);
    FakeWpCacheStorage::install(false);
    Functions\when('current_time')->justReturn('2026-12-21 10:00:00');
  });

  afterEach(function (): void {
    chmod($this->cliRoot . '/cache', 0777);
    exec('rm -rf ' . escapeshellarg($this->cliRoot));
  });

  it('warm writes the routes cache and includes.php in the cache folder', function (): void {
    (new FernCacheCommand())->warm();

    expect($this->cliRoot . '/cache/routes.php')->toBeFile()
      ->and(file_get_contents($this->cliRoot . '/cache/includes.php'))->toContain($this->cliRoot . '/App/_hooks.php')
      ->and(WP_CLI::$success)->toHaveCount(1)
      ->and(WP_CLI::$errors)->toBe([]);
  });

  it('warm fails when it cannot write the cache folder', function (): void {
    chmod($this->cliRoot . '/cache', 0555);

    (new FernCacheCommand())->warm();

    expect(WP_CLI::$errors)->toHaveCount(1)
      ->and(WP_CLI::$errors[0])->toContain($this->cliRoot . '/cache')
      ->and(WP_CLI::$success)->toBe([]);
  });

  it('clear deletes the generated files', function (): void {
    (new FernCacheCommand())->warm();
    file_put_contents($this->cliRoot . '/cache/blocks-manifest.php', "<?php\n\nreturn [];\n");

    (new FernCacheCommand())->clear();

    expect($this->cliRoot . '/cache/routes.php')->not->toBeFile()
      ->and($this->cliRoot . '/cache/includes.php')->not->toBeFile()
      ->and($this->cliRoot . '/cache/blocks-manifest.php')->not->toBeFile()
      ->and(WP_CLI::$success)->toHaveCount(2)
      ->and(WP_CLI::$success[1])->toContain('3');
  });
});

describe('fern:routes', function (): void {
  /**
   * Writes a controller with the given handle and actions in the controllers folder, and returns its class name.
   *
   * @param array<int, string> $actions
   */
  function writeRoutesController(string $root, string $className, string $handle, array $actions = []): string {
    $methods = implode('', array_map(fn (string $action): string => "  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  public function {$action}(): int { return 1; }\n", $actions));
    file_put_contents($root . "/App/Controllers/{$className}.php", <<<PHP
<?php declare(strict_types=1);
namespace App\\Controllers;
use Fern\\Core\\Services\\HTTP\\Reply;
use Fern\\Core\\Services\\HTTP\\Request;
class {$className} extends \\Fern\\Core\\Factory\\Singleton implements \\Fern\\Core\\Services\\Controller\\Controller {
  public static string \$handle = '{$handle}';
  public function handle(Request \$request): Reply { return new Reply(200, ''); }
{$methods}}
PHP);

    return "App\\Controllers\\{$className}";
  }

  beforeEach(function (): void {
    $this->cliRoot = sys_get_temp_dir() . '/fern-cli-routes-' . uniqid('', true);
    mkdir($this->cliRoot . '/App/Controllers', 0777, true);
    mkdir($this->cliRoot . '/cache');
    Config::getInstance()->setConfig(['root' => $this->cliRoot, 'core' => ['cache_dir' => $this->cliRoot . '/cache']]);
    (new ReflectionProperty(\Fern\Core\Fern::class, 'isDev'))->setValue(null, false);
    FakeWpCacheStorage::install(false);
    Functions\when('current_time')->justReturn('2026-12-21 10:00:00');
    $this->suffix = substr(md5(uniqid('', true)), 0, 8);
  });

  afterEach(function (): void {
    exec('rm -rf ' . escapeshellarg($this->cliRoot));
  });

  it('lists each handle with its controller and the actions it exposes', function (): void {
    $default = writeRoutesController($this->cliRoot, 'RoutesDefault' . $this->suffix, '_default');
    $shop = writeRoutesController($this->cliRoot, 'RoutesShop' . $this->suffix, 'shop', ['clearCart', 'addToCart']);

    (new FernRoutesCommand())->list();
    $rows = array_map(fn (string $line): string => (string) preg_replace('/\s{2,}/', ' | ', trim($line)), WP_CLI::$lines);

    expect($rows)->toContain('Handle | Type | Controller | Actions')
      ->toContain("_default | default | {$default} | -")
      ->toContain("shop | view | {$shop} | addToCart, clearCart")
      ->and(WP_CLI::$warnings)->toBe([]);
  });

  it('prints the wiring mistakes of the controllers folder, in production too', function (): void {
    writeRoutesController($this->cliRoot, 'RoutesTwinA' . $this->suffix, 'twin');
    writeRoutesController($this->cliRoot, 'RoutesTwinB' . $this->suffix, 'twin');
    file_put_contents($this->cliRoot . "/App/Controllers/RoutesPlain{$this->suffix}.php", "<?php declare(strict_types=1);\nnamespace App\\Controllers;\nclass RoutesPlain{$this->suffix} {}\n");

    (new FernRoutesCommand())->list();

    expect(WP_CLI::$warnings)->toHaveCount(3)
      ->and(implode("\n", WP_CLI::$warnings))->toContain("RoutesPlain{$this->suffix}")
      ->toContain("RoutesTwinA{$this->suffix}")
      ->toContain('No default controller registered')
      ->and(WP_CLI::$errors)->toBe([]);
  });

  it('fails with the reason when a controller cannot be registered', function (): void {
    // A dev-only check of the scan: a broken class (no handle) would stay declared and break the next dev boot.
    (new ReflectionProperty(\Fern\Core\Fern::class, 'isDev'))->setValue(null, true);
    file_put_contents($this->cliRoot . "/App/Controllers/RoutesUnimported{$this->suffix}.php", "<?php declare(strict_types=1);\nnamespace App\\Controllers;\nclass RoutesUnimported{$this->suffix} extends \\Fern\\Core\\Factory\\Singleton implements \\Fern\\Core\\Services\\Controller\\Controller {\n  public static string \$handle = 'unimported';\n  public function handle(\\Fern\\Core\\Services\\HTTP\\Request \$request): \\Fern\\Core\\Services\\HTTP\\Reply { return new \\Fern\\Core\\Services\\HTTP\\Reply(200, ''); }\n  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  #[Nonce('save')]\n  public function guarded(): int { return 1; }\n}\n");

    (new FernRoutesCommand())->list();

    expect(WP_CLI::$errors)->toHaveCount(1)
      ->and(WP_CLI::$errors[0])->toContain("RoutesUnimported{$this->suffix}::guarded()")
      ->and(WP_CLI::$lines)->toBe([])
      ->and(WP_CLI::$warnings)->toBe([]);
  });
});
