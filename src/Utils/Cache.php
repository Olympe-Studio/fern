<?php

declare(strict_types=1);

namespace Fern\Core\Utils;

use Closure;
use Exception;
use Fern\Core\Factory\Singleton;
use InvalidArgumentException;
use ReflectionFunction;
use RuntimeException;
use Throwable;

/**
 * Cache class for managing in-memory and persistent caches with expiration.
 *
 * This class implements a caching mechanism with two levels:
 * 1. In-memory cache for quick access, for the current request
 * 2. Persistent cache, one entry per key, that survives across requests until it expires:
 *    a transient (not autoloaded) of its own, or an entry of the object cache when the site has a persistent one
 */
class Cache extends Singleton {
  /** @var string The option of Fern 2.x, which held every persistent entry; boot() deletes it */
  const PERSISTENT_CACHE_OPTION = 'fern:core:persistent_cache';

  /** @var string The object cache group of the persistent entries, on a site with a persistent object cache */
  const GROUP = 'fern-cache';

  /** @var string The prefix of the transient name of a persistent entry, followed by the MD5 of its key */
  const TRANSIENT_PREFIX = 'fern_cache_';

  /** @var string The key, in the group of the persistent entries, of their generation on an object cache that cannot flush one group */
  const GENERATION_KEY = 'fern:generation';

  /** @var int Default expiration time in seconds (4 hours) */
  const DEFAULT_EXPIRATION = 14400; // 4 * 60 * 60

  /** @var array<string, mixed> In-memory cache storage */
  protected array $cache;

  /** @var string|null What starts the key of a persistent entry in the object cache, once read in this request */
  private ?string $prefix = null;

  /**
   * Constructor for the Cache class.
   */
  public function __construct() {
    parent::__construct();

    $this->cache = [];
  }

  /**
   * Deletes the option of Fern 2.x, which held every persistent entry and was loaded on every request.
   *
   * It was autoloaded, so WordPress has already read it with the other autoloaded options: checking costs no query.
   */
  public static function boot(): void {
    if (array_key_exists(self::PERSISTENT_CACHE_OPTION, wp_load_alloptions())) {
      delete_option(self::PERSISTENT_CACHE_OPTION);
    }
  }

  /**
   * Static method to retrieve a value from the cache.
   *
   * @param string $key The key to retrieve.
   *
   * @return mixed The cached value or null if not found or expired.
   */
  public static function get(string $key): mixed {
    return self::getInstance()->_get($key);
  }

  /**
   * Static method to set a value in the cache.
   *
   * @param string $key        The key to set.
   * @param mixed  $value      The value to cache.
   * @param bool   $persist    Whether to store in persistent cache.
   * @param int    $expiration Expiration time in seconds (default 4 hours); under 1, the value stays in memory only.
   */
  public static function set(string $key, mixed $value, bool $persist = false, int $expiration = self::DEFAULT_EXPIRATION): void {
    self::getInstance()->_set($key, $value, $persist, $expiration);
  }

  /**
   * Reads an entry of the persistent storage only, without keeping it in memory for the rest of the process: for a
   * large value a long process (WP-CLI, a worker) would otherwise pile up, like the HTML of a block.
   *
   * @internal
   *
   * @param string $key The key to retrieve.
   *
   * @return mixed The stored value, or null if not found or expired.
   */
  public static function getPersistentOnly(string $key): mixed {
    return self::getInstance()->readStored($key)['value'] ?? null;
  }

  /**
   * Writes an entry to the persistent storage only, without keeping it in memory. See getPersistentOnly().
   *
   * @internal
   *
   * @param string $key        The key to set.
   * @param mixed  $value      The value to store.
   * @param int    $expiration Expiration time in seconds; under 1, nothing is stored.
   */
  public static function setPersistentOnly(string $key, mixed $value, int $expiration): void {
    self::getInstance()->writeStored($key, $value, $expiration);
  }

  /**
   * Static method to delete a value from the in-memory and persistent caches.
   *
   * @param string $key The key to delete.
   */
  public static function delete(string $key): void {
    self::getInstance()->_delete($key);
  }

  /**
   * Retrieves a value from the cache.
   *
   * @param string $key The key to retrieve.
   *
   * @return mixed The cached value or null if not found or expired.
   */
  public function _get(string $key): mixed {
    return $this->find($key)['value'] ?? null;
  }

  /**
   * Sets a value in the cache.
   *
   * @param string $key        The key to set.
   * @param mixed  $value      The value to cache.
   * @param bool   $persist    Whether to store in persistent cache.
   * @param int    $expiration Expiration time in seconds (default 4 hours); under 1, the value stays in memory only.
   */
  public function _set(string $key, mixed $value, bool $persist = false, int $expiration = self::DEFAULT_EXPIRATION): void {
    $this->cache[$key] = $value;

    if ($persist) {
      $this->writeStored($key, $value, $expiration);
    }
  }

  /**
   * Deletes a value from the in-memory and persistent caches.
   *
   * @param string $key The key to delete.
   */
  public function _delete(string $key): void {
    unset($this->cache[$key]);

    if (wp_using_ext_object_cache()) {
      wp_cache_delete($this->objectKey($key), self::GROUP);
    } else {
      delete_transient(self::transientName($key));
    }
  }

  /**
   * Memoizes a callback's result based on its dependencies.
   * Returns a function to call: the first call runs the callback and stores its result, keyed by where the
   * callback is written and by the dependencies; later calls with the same key return the stored result.
   *
   * @param callable     $callback     The callback function to memoize
   * @param array<mixed> $dependencies Array of values that determine if cache should be invalidated
   * @param int          $expiration   Cache expiration time in seconds
   * @param bool         $persist      Whether to persist the cache across requests
   *
   * @return mixed A \Closure that returns the memoized result
   *
   * @throws InvalidArgumentException If dependencies are not serializable
   * @throws RuntimeException         If callback execution fails (when the returned closure is called)
   */
  public static function useMemo(
      callable $callback,
      array $dependencies = [],
      int $expiration = self::DEFAULT_EXPIRATION,
      bool $persist = false,
  ): mixed {
    $instance = self::getInstance();

    return $instance->_useMemo($callback, $dependencies, $expiration, $persist);
  }

  /**
   * Flushes the in-memory cache and every persistent entry.
   *
   * With a persistent object cache, empties the cache group, or starts a new generation of entries when the backend
   * cannot flush one group: the entries of the previous one are never read again, and expire. Without, deletes every
   * Fern cache transient in one query.
   */
  public function _flush(): void {
    $this->cache = [];

    if (wp_using_ext_object_cache()) {
      if (wp_cache_supports('flush_group')) {
        wp_cache_flush_group(self::GROUP);
      } else {
        $generation = uniqid('', true);
        wp_cache_set(self::GENERATION_KEY, $generation, self::GROUP);
        $this->prefix = $generation . ':';
      }

      return;
    }

    /** @var \wpdb $wpdb */
    global $wpdb;

    $wpdb->query((string) $wpdb->prepare(
        'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
        $wpdb->options,
        $wpdb->esc_like('_transient_' . self::TRANSIENT_PREFIX) . '%',
        $wpdb->esc_like('_transient_timeout_' . self::TRANSIENT_PREFIX) . '%',
    ));

    // The transients read during this request are still in the runtime cache of the options.
    wp_cache_flush_runtime();
  }

  /**
   * Static method to flush the in-memory cache and every persistent entry.
   */
  public static function flush(): void {
    self::getInstance()->_flush();
  }

  /**
   * Finds an entry in memory, then in the persistent storage, and keeps it in memory for the rest of the request.
   *
   * @param string $key        The key to find.
   * @param bool   $persistent Whether to look in the persistent storage after memory.
   *
   * @return array{value: mixed}|null The entry, or null on a miss (a stored null is an entry)
   */
  protected function find(string $key, bool $persistent = true): ?array {
    if (array_key_exists($key, $this->cache)) {
      return ['value' => $this->cache[$key]];
    }

    if (!$persistent) {
      return null;
    }

    $entry = $this->readStored($key);

    if ($entry !== null) {
      $this->cache[$key] = $entry['value'];
    }

    return $entry;
  }

  /**
   * Reads an entry of the persistent storage.
   *
   * @param string $key The key to find.
   *
   * @return array{value: mixed}|null The entry, or null on a miss (a stored null is an entry)
   */
  private function readStored(string $key): ?array {
    $entry = wp_using_ext_object_cache()
      ? wp_cache_get($this->objectKey($key), self::GROUP)
      : get_transient(self::transientName($key));

    return is_array($entry) && array_key_exists('value', $entry) ? ['value' => $entry['value']] : null;
  }

  /**
   * Writes an entry to the persistent storage.
   *
   * @param string $key        The key to set.
   * @param mixed  $value      The value to store.
   * @param int    $expiration Expiration time in seconds; under 1, nothing is stored.
   */
  private function writeStored(string $key, mixed $value, int $expiration): void {
    // A transient without expiration would be autoloaded on every request.
    if ($expiration < 1) {
      return;
    }

    if (wp_using_ext_object_cache()) {
      wp_cache_set($this->objectKey($key), ['value' => $value], self::GROUP, $expiration);
    } else {
      set_transient(self::transientName($key), ['value' => $value], $expiration);
    }
  }

  /**
   * The key of an entry in the object cache. On a backend that cannot flush one group, it starts with the generation
   * of the entries, read once per request, which flush() replaces.
   *
   * @param string $key The key of the entry.
   */
  private function objectKey(string $key): string {
    if ($this->prefix === null) {
      $generation = wp_cache_supports('flush_group') ? '' : wp_cache_get(self::GENERATION_KEY, self::GROUP);

      if ($generation === false || $generation === null) {
        $generation = uniqid('', true);
        wp_cache_set(self::GENERATION_KEY, $generation, self::GROUP);
      }

      $this->prefix = $generation === '' ? '' : Types::getSafeString($generation) . ':';
    }

    return $this->prefix . $key;
  }

  /**
   * The name of the transient of a persistent entry: the MD5 keeps it under the 172 characters of a transient name.
   *
   * @param string $key The key of the entry.
   */
  private static function transientName(string $key): string {
    return self::TRANSIENT_PREFIX . md5($key);
  }

  /**
   * Internal implementation of useMemo
   *
   * @param callable     $callback     The callback function to memoize
   * @param array<mixed> $dependencies Array of values that determine if cache should be invalidated
   * @param int          $expiration   Cache expiration time in seconds
   * @param bool         $persist      Whether to persist the cache across requests
   */
  protected function _useMemo(
      callable $callback,
      array $dependencies,
      int $expiration,
      bool $persist,
  ): mixed {
    $key = $this->generateMemoKey($callback, $dependencies, $persist);

    return function (...$args) use ($key, $callback, $persist, $expiration) {
      $cached = $this->find($key, $persist);

      if ($cached !== null) {
        return $cached['value'];
      }

      try {
        $result = $callback(...$args);
        $this->_set($key, $result, $persist, $expiration);

        return $result;
      } catch (Throwable $e) {
        throw new RuntimeException(
            'Failed to execute memoized callback: ' . $e->getMessage(),
            0,
            $e,
        );
      }
    };
  }

  /**
   * Generates a unique cache key for the callback and its dependencies
   *
   * @param callable     $callback     The callback function to memoize
   * @param array<mixed> $dependencies Array of values that determine if cache should be invalidated
   * @param bool         $persist      Whether the entry outlives the request
   *
   * @return string The generated cache key
   *
   * @throws InvalidArgumentException
   */
  protected function generateMemoKey(callable $callback, array $dependencies, bool $persist = false): string {
    try {
      if ($callback instanceof Closure) {
        $reflection = new ReflectionFunction($callback);
        $fileName = $reflection->getFileName();

        if ($fileName === false) {
          $callbackKey = spl_object_hash($callback);
        } else {
          // Where the closure is written and the class it runs for (a trait or a parent method runs for several),
          // without reading its file. A persisted entry also keys on the file's modification time, so a closure
          // edited since an earlier request does not read the value of the old one.
          $callbackKey = $fileName . ':' . $reflection->getStartLine() . '-' . $reflection->getEndLine()
            . ':' . ($reflection->getClosureCalledClass()?->getName() ?? '');

          if ($persist) {
            $callbackKey .= ':' . (is_file($fileName) ? (string) filemtime($fileName) : '');
          }
        }
      } elseif (is_array($callback)) {
        // Handle array callbacks (e.g., [$object, 'method'])
        $target = $callback[0];
        $method = Types::getSafeString($callback[1]);

        if (is_object($target)) {
          $callbackKey = spl_object_hash($target) . '::' . $method;
        } else {
          $callbackKey = Types::getSafeString($target) . '::' . $method;
        }
      } elseif (is_string($callback)) {
        // Handle string callbacks (e.g., 'functionName')
        $callbackKey = $callback;
      } else {
        throw new InvalidArgumentException('Unsupported callback type');
      }

      // Use xxh32 if available, fallback to crc32 for dependencies
      try {
        if (function_exists('hash')) {
          $depsKey = hash('xxh32', serialize($dependencies));
        } else {
          $depsKey = (string) crc32(serialize($dependencies));
        }
      } catch (Exception $e) {
        throw new InvalidArgumentException(
            'Dependencies must be serializable: ' . $e->getMessage(),
        );
      }

      if (function_exists('hash')) {
        return 'memo_' . hash('xxh32', $callbackKey . '_' . $depsKey);
      }

      // @codeCoverageIgnoreStart
      // Unreachable: ext-hash is compiled into PHP core and cannot be disabled, so
      // function_exists('hash') is always true; this crc32 fallback never executes.
      return 'memo_' . (string) crc32($callbackKey . '_' . $depsKey);
      // @codeCoverageIgnoreEnd
    } catch (Exception $e) {
      throw new InvalidArgumentException(
          'Failed to generate memo key: ' . $e->getMessage(),
      );
    }
  }
}
