<?php declare(strict_types=1);

use Brain\Monkey\Functions;
use Fern\Core\CLI\FernCacheCommand;
use Fern\Core\CLI\FernCLI;
use Fern\Core\CLI\FernControllerCommand;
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
  it('registers the fern:controller, fern:cache:warm and fern:cache:clear commands on construction', function (): void {
    new FernCLI();

    expect(array_column(WP_CLI::$commands, 0))->toBe(['fern:controller', 'fern:cache:warm', 'fern:cache:clear'])
      ->and(WP_CLI::$commands[0][1])->toBe(FernControllerCommand::class)
      ->and(WP_CLI::$commands[1][1])->toEqual([new FernCacheCommand(), 'warm'])
      ->and(WP_CLI::$commands[2][1])->toEqual([new FernCacheCommand(), 'clear']);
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
