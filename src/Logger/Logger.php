<?php

declare(strict_types=1);

namespace Fern\Core\Logger;

use Fern\Core\Config;
use Fern\Core\Factory\Singleton;
use Fern\Core\Fern;
use Fern\Core\Utils\Types;
use JsonException;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * Simple WordPress File Logger
 *
 * Logs messages to WordPress debug.log or custom log files. Messages under the `core.logger.level` config (WARNING in
 * production, DEBUG in development by default) are not written.
 */
class Logger extends Singleton {
  /**
   * Default log file name
   */
  private const DEFAULT_LOG_FILE = 'debug.log';

  /**
   * Severity of each level, from the least to the most severe
   */
  private const LEVELS = ['DEBUG' => 0, 'INFO' => 1, 'WARNING' => 2, 'ERROR' => 3];

  /**
   * Log file path
   */
  private string $logFilePath;

  /**
   * Log file name
   */
  private string $logFileName;

  /**
   * Constructor
   *
   * @param string $logFileName The name of the log file. Defaults to 'debug.log'.
   *
   * @throws RuntimeException If unable tocreate log directory
   */
  public function __construct(string $logFileName = self::DEFAULT_LOG_FILE) {
    parent::__construct();

    $this->setLogFileName($logFileName);
  }

  /**
   * Get the log folder
   *
   * @throws RuntimeException If unable to create log directory
   */
  public static function getLogFolder(): string {
    $wpDebugLog = defined('WP_DEBUG_LOG') ? constant('WP_DEBUG_LOG') : false;

    return self::resolveLogFolder($wpDebugLog);
  }

  public static function getLogFilePath(): string {
    $instance = self::getInstance();

    return $instance->logFilePath;
  }

  /**
   * Log an error message
   *
   * @param string|Stringable $message    Message to log
   * @param mixed             ...$context Additional context data
   */
  public static function error(string|Stringable $message, mixed ...$context): void {
    self::log('ERROR', (string) $message, ...$context);
  }

  /**
   * Log a warning message
   *
   * @param string|Stringable $message    Message to log
   * @param mixed             ...$context Additional context data
   */
  public static function warning(string|Stringable $message, mixed ...$context): void {
    self::log('WARNING', (string) $message, ...$context);
  }

  /**
   * Log an info message
   *
   * @param string|Stringable $message    Message to log
   * @param mixed             ...$context Additional context data
   */
  public static function info(string|Stringable $message, mixed ...$context): void {
    self::log('INFO', (string) $message, ...$context);
  }

  /**
   * Log a debug message
   *
   * @param string|Stringable $message    Message to log
   * @param mixed             ...$context Additional context data
   */
  public static function debug(string|Stringable $message, mixed ...$context): void {
    self::log('DEBUG', (string) $message, ...$context);
  }

  /**
   * Use a specific log file for subsequent logging calls.
   *
   * @param string|null $logFileName The name of the log file to use.  If null or 'default', uses the default log file.
   */
  public static function useLogger(?string $logFileName = null): void {
    if (is_null($logFileName) || $logFileName === 'default') {
      $logFileName = self::DEFAULT_LOG_FILE;
    }

    $logger = self::getInstance();
    $logger->setLogFileName($logFileName);
  }

  /**
   * Resolves and ensures the log directory for a given WP_DEBUG_LOG value.
   *
   * Isolated from the constant read so the path logic is testable.
   *
   * @throws RuntimeException If unable to create log directory
   */
  protected static function resolveLogFolder(mixed $wpDebugLog): string {
    // WP_DEBUG_LOG can be a string path at runtime; the WordPress stubs model it as bool only.
    $path = is_string($wpDebugLog)
      ? $wpDebugLog
      : Fern::getRoot() . '/logs';

    $path = str_ends_with(strtolower($path), '.log')
      ? dirname($path)
      : rtrim($path, '/');

    if (!is_dir($path) && !mkdir($path, 0750, true) && !is_dir($path)) {
      // @codeCoverageIgnoreStart
      // Defensive: only reached on a genuine mkdir failure (permissions/race).
      throw new RuntimeException(
          sprintf('Directory "%s" was not created', $path),
      );
      // @codeCoverageIgnoreEnd
    }

    return $path;
  }

  /**
   * Set the log file name
   *
   * @param string $logFileName The name of the log file.
   */
  private function setLogFileName(string $logFileName = self::DEFAULT_LOG_FILE): void {
    $logFileName = $logFileName === '' ? self::DEFAULT_LOG_FILE : $logFileName;

    $this->logFileName = $logFileName;
    $this->logFilePath = self::getLogFolder() . '/' . $this->logFileName;
  }

  /**
   * Format context data for logging
   *
   * @param mixed ...$context Context data to format
   */
  private static function formatContext(mixed ...$context): string {
    if ($context === []) {
      return '';
    }

    // If first context argument is an array, use it directly
    if (count($context) === 1 && is_array($context[0])) {
      $contextData = $context[0];
    } else {
      // Otherwise combine all arguments
      $contextData = $context;
    }

    try {
      return ' Context: ' . json_encode($contextData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
      return ' Context: <unencodable: ' . $e->getMessage() . '>';
    }
  }

  /**
   * The severity under which messages are not written: the `core.logger.level` config (debug, info, warning or
   * error), else DEBUG in development and WARNING otherwise.
   */
  private static function minimumSeverity(): int {
    $level = strtoupper(Types::getSafeString(Config::get('core.logger.level')));

    return self::LEVELS[$level] ?? (Fern::isDev() ? self::LEVELS['DEBUG'] : self::LEVELS['WARNING']);
  }

  /**
   * Main logging function
   *
   * @param 'DEBUG'|'INFO'|'WARNING'|'ERROR' $level      Log level
   * @param string                           $message    Message to log
   * @param mixed                            ...$context Additional context data
   */
  private static function log(string $level, string $message, mixed ...$context): void {
    if ($message === '' || self::LEVELS[$level] < self::minimumSeverity()) {
      return;
    }

    try {
      $timestamp = current_time('mysql');
      $contextStr = self::formatContext(...$context);
      $logEntry = sprintf('[%s - %s]: %s%s%s', $timestamp, $level, $message, $contextStr, PHP_EOL);
      @error_log($logEntry, 3, self::getLogFilePath());
    } catch (Throwable $e) {
      // Silently continue if logging fails
      return;
    }
  }
}
