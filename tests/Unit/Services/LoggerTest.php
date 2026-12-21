<?php declare(strict_types=1);

use Brain\Monkey\Functions;
use Fern\Core\Config;
use Fern\Core\Fern;
use Fern\Core\Logger\Logger;

if (!defined('WP_DEBUG_LOG')) {
  define('WP_DEBUG_LOG', sys_get_temp_dir() . '/fern-logger-test-' . uniqid() . '/debug.log');
}

function loggerTempDir(): string {
  return dirname((string) constant('WP_DEBUG_LOG'));
}

function readLog(string $fileName = 'debug.log'): string {
  $path = loggerTempDir() . '/' . $fileName;

  return is_file($path) ? (string) file_get_contents($path) : '';
}

function setDev(bool $isDev): void {
  (new ReflectionProperty(Fern::class, 'isDev'))->setValue(null, $isDev);
}

function clearLogs(): void {
  $dir = loggerTempDir();

  if (!is_dir($dir)) {
    return;
  }

  foreach (glob($dir . '/*') ?: [] as $file) {
    @unlink($file);
  }
}

beforeEach(function (): void {
  Functions\when('current_time')->justReturn('2026-06-02 10:00:00');
  setDev(true);
  Logger::useLogger('default');
  clearLogs();
});

afterAll(function (): void {
  clearLogs();
  @rmdir(loggerTempDir());
});

describe('log levels', function (): void {
  it('writes a correctly formatted entry per level', function (string $method, string $level): void {
    Logger::{$method}('a message');

    expect(readLog())->toContain("[2026-06-02 10:00:00 - {$level}]: a message");
  })->with([
    'error' => ['error', 'ERROR'],
    'warning' => ['warning', 'WARNING'],
    'info' => ['info', 'INFO'],
    'debug' => ['debug', 'DEBUG'],
  ]);

  it('skips empty messages', function (): void {
    Logger::info('');

    expect(readLog())->toBe('');
  });
});

describe('minimum level', function (): void {
  it('writes only warnings and errors in production by default', function (): void {
    setDev(false);

    Logger::debug('a debug');
    Logger::info('an info');
    Logger::warning('a warning');
    Logger::error('an error');

    expect(readLog())->toBe("[2026-06-02 10:00:00 - WARNING]: a warning\n[2026-06-02 10:00:00 - ERROR]: an error\n");
  });

  it('writes every level in development by default', function (): void {
    Logger::debug('a debug');

    expect(readLog())->toBe("[2026-06-02 10:00:00 - DEBUG]: a debug\n");
  });

  it('takes the minimum level from the core.logger.level config, whatever its case', function (bool $isDev, string $level, array $written): void {
    setDev($isDev);
    Config::getInstance()->setConfig(['core' => ['logger' => ['level' => $level]]]);

    foreach (['debug', 'info', 'warning', 'error'] as $method) {
      Logger::{$method}("a {$method}");
    }

    preg_match_all('/ - (\w+)\]/', readLog(), $levels);

    expect($levels[1])->toBe($written);
  })->with([
    'debug in production' => [false, 'debug', ['DEBUG', 'INFO', 'WARNING', 'ERROR']],
    'info in production' => [false, 'Info', ['INFO', 'WARNING', 'ERROR']],
    'error in development' => [true, 'ERROR', ['ERROR']],
    'unknown level, production default' => [false, 'verbose', ['WARNING', 'ERROR']],
  ]);
});

describe('context formatting', function (): void {
  it('appends a JSON-encoded context when an array is given', function (): void {
    Logger::info('with ctx', ['user' => 1, 'role' => 'admin']);

    expect(readLog())->toContain('with ctx Context: {"user":1,"role":"admin"}');
  });

  it('combines multiple scalar context arguments into an array', function (): void {
    Logger::info('multi', 'first', 'second');

    expect(readLog())->toContain('multi Context: ["first","second"]');
  });

  it('logs without a context segment when none is provided', function (): void {
    Logger::info('bare');

    $line = trim(readLog());

    expect($line)->toBe('[2026-06-02 10:00:00 - INFO]: bare');
  });

  it('keeps the entry and marks the context when it cannot be encoded', function (): void {
    Logger::info('bad ctx', ['value' => NAN]);

    expect(readLog())->toContain('bad ctx Context: <unencodable: Inf and NaN cannot be JSON encoded>');
  });

  it('keeps the entry when a context string was cut inside a UTF-8 character', function (): void {
    Logger::error('refused a conversion', ['body' => substr('crème', 0, 3)]);

    expect(readLog())->toContain("refused a conversion Context: {\"body\":\"cr\u{FFFD}\"}");
  });
});

describe('getLogFolder / getLogFilePath', function (): void {
  it('strips a trailing debug.log from the WP_DEBUG_LOG path', function (): void {
    expect(Logger::getLogFolder())->toBe(loggerTempDir());
  });

  it('resolves the log file path from the active log file name', function (): void {
    expect(Logger::getLogFilePath())->toBe(loggerTempDir() . '/debug.log');
  });
});

describe('useLogger', function (): void {
  it('switches the active log file', function (): void {
    Logger::useLogger('custom.log');

    expect(Logger::getLogFilePath())->toBe(loggerTempDir() . '/custom.log');

    Logger::error('routed');

    expect(readLog('custom.log'))->toContain('[2026-06-02 10:00:00 - ERROR]: routed')
        ->and(readLog('debug.log'))->toBe('');
  });

  it('falls back to the default log file for null', function (): void {
    Logger::useLogger('custom.log');
    Logger::useLogger(null);

    expect(Logger::getLogFilePath())->toBe(loggerTempDir() . '/debug.log');
  });

  it('falls back to the default log file for the "default" keyword', function (): void {
    Logger::useLogger('custom.log');
    Logger::useLogger('default');

    expect(Logger::getLogFilePath())->toBe(loggerTempDir() . '/debug.log');
  });
});

describe('resolveLogFolder fallbacks', function (): void {
  it('uses the framework logs directory when WP_DEBUG_LOG is not a string', function (): void {
    $root = sys_get_temp_dir() . '/fern-logger-root-' . uniqid('', true);
    Config::getInstance()->setConfig(['root' => $root]);

    $method = new ReflectionMethod(Logger::class, 'resolveLogFolder');
    $resolved = $method->invoke(null, false);

    expect($resolved)->toBe($root . '/logs')
        ->and(is_dir($resolved))->toBeTrue();

    @rmdir($resolved);
    @rmdir($root);
  });

  it('creates the log folder readable by its owner and group only', function (): void {
    $dir = sys_get_temp_dir() . '/fern-logger-mode-' . uniqid('', true);
    $umask = umask(0);

    try {
      (new ReflectionMethod(Logger::class, 'resolveLogFolder'))->invoke(null, $dir . '/logs/debug.log');
    } finally {
      umask($umask);
    }

    expect(fileperms($dir) & 0777)->toBe(0750)
        ->and(fileperms($dir . '/logs') & 0777)->toBe(0750);

    rmdir($dir . '/logs');
    rmdir($dir);
  });

  it('logs next to a custom WP_DEBUG_LOG file instead of turning the file into a folder', function (): void {
    $dir = sys_get_temp_dir() . '/fern-logger-custom-' . uniqid('', true);
    mkdir($dir);

    $method = new ReflectionMethod(Logger::class, 'resolveLogFolder');
    $resolved = $method->invoke(null, $dir . '/wp-errors.log');

    expect($resolved)->toBe($dir)
        ->and(is_dir($dir . '/wp-errors.log'))->toBeFalse();

    @rmdir($dir);
  });
});
