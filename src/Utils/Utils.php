<?php

declare(strict_types=1);

namespace Fern\Core\Utils;

use Closure;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;

class Utils {
  /**
   * Reflect a callable.
   *
   * @param callable $callable The callable to reflect
   */
  public static function reflectCallable($callable): ReflectionFunctionAbstract {
    if ($callable instanceof Closure) {
      return new ReflectionFunction($callable);
    }

    if (is_string($callable)) {
      $pcs = explode('::', $callable);

      return count($pcs) > 1
        ? new ReflectionMethod($pcs[0], $pcs[1])
        : new ReflectionFunction($callable);
    }

    if (!is_array($callable)) {
      $callable = [$callable, '__invoke'];
    }

    /** @var array{class-string|object, non-falsy-string} $callable */
    return new ReflectionMethod($callable[0], $callable[1]);
  }

  /**
   * Formats a path with trailing slash
   *
   * @param string $path Path to format
   *
   * @return string Path with trailing slash
   */
  public static function addTrailingSlash(string $path): string {
    return rtrim($path, '/\\') . '/';
  }

  /**
   * Writes a file so that a concurrent reader sees its old or its new content, never part of it: the content goes to
   * a temporary file of the same directory, which then replaces the file.
   *
   * @param string $path    The file to write
   * @param string $content Its new content
   *
   * @return bool Whether the file holds the new content
   */
  public static function writeAtomically(string $path, string $content): bool {
    $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';

    if (file_put_contents($temporary, $content) === false || !rename($temporary, $path)) {
      @unlink($temporary);

      return false;
    }

    return true;
  }

  /**
   * Get the number of arguments expected by a callable.
   *
   * @param callable $callable The callable to inspect.
   */
  public static function getCallableExpectedArgumentsNumber($callable): int {
    $reflec = self::reflectCallable($callable);

    return $reflec->getNumberOfParameters();
  }
}
