<?php declare(strict_types=1);

use Tests\TestCase;
use Tests\WPTestCase;

/*
|--------------------------------------------------------------------------
| Test Case bindings
|--------------------------------------------------------------------------
|
| Pure-logic suites use the plain TestCase. Everything that touches WordPress
| globals uses WPTestCase, which wires Brain Monkey for function mocking.
|
*/

pest()->extend(TestCase::class)->in(
  'Unit/Utils',
  'Unit/Factory',
  'Unit/Config',
  'Unit/Errors',
  'Arch',
);

pest()->extend(WPTestCase::class)->in(
  'Unit/Context',
  'Unit/Http',
  'Unit/Services',
  'Unit/Wordpress',
  'Unit/Actions',
  'Unit/Models',
  'Unit/Cli',
  'Unit/Testing',
  'Feature',
);

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
*/

expect()->extend('toBeNullOr', function (mixed $expected) {
  return $this->value === null ? $this->toBeNull() : $this->toBe($expected);
});

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Runs $run and returns what it added to Fern's log file.
 *
 * Reads the file the Logger writes to rather than `<root>/logs/debug.log`: LoggerTest defines
 * WP_DEBUG_LOG when Pest loads it, which moves the log for the rest of the run.
 */
function logWrittenBy(callable $run): string {
  $path = Fern\Core\Logger\Logger::getLogFilePath();
  clearstatcache();
  $before = is_file($path) ? (int) filesize($path) : 0;
  $run();
  clearstatcache();

  return is_file($path) ? substr((string) file_get_contents($path), $before) : '';
}
