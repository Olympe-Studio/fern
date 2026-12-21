<?php declare(strict_types=1);

namespace Tests\Fixtures;

use Brain\Monkey\Functions;

/**
 * The WordPress storage behind the persistent Cache, kept in arrays: transients on a site without a
 * persistent object cache, the object cache on a site with one. Each entry keeps the expiration it was
 * written with, so a test can tell a non-autoloaded transient (expiration above 0) from an autoloaded one.
 */
final class FakeWpCacheStorage {
  /** @var array<string, array{value: mixed, expiration: int}> Transients by name */
  public array $transients = [];

  /** @var array<string, array<string, array{value: mixed, expiration: int}>> Object cache entries by group, then key */
  public array $objects = [];

  /**
   * Stubs the transient and object cache functions with this storage.
   *
   * @param bool $objectCache Whether the site has a persistent object cache (wp_using_ext_object_cache())
   * @param bool $flushGroup  Whether that object cache can flush one group (wp_cache_supports('flush_group'))
   */
  public static function install(bool $objectCache, bool $flushGroup = true): self {
    $storage = new self();

    Functions\when('wp_using_ext_object_cache')->justReturn($objectCache);
    Functions\when('wp_cache_supports')->alias(static fn (string $feature): bool => $feature === 'flush_group' && $flushGroup);

    Functions\when('get_transient')->alias(
        static fn (string $name): mixed => $storage->transients[$name]['value'] ?? false,
    );
    Functions\when('set_transient')->alias(static function (string $name, mixed $value, int $expiration = 0) use ($storage): bool {
      $storage->transients[$name] = ['value' => $value, 'expiration' => $expiration];

      return true;
    });
    Functions\when('delete_transient')->alias(static function (string $name) use ($storage): bool {
      $found = isset($storage->transients[$name]);
      unset($storage->transients[$name]);

      return $found;
    });

    Functions\when('wp_cache_get')->alias(
        static fn (int|string $key, string $group = ''): mixed => $storage->objects[$group][(string) $key]['value'] ?? false,
    );
    Functions\when('wp_cache_set')->alias(static function (int|string $key, mixed $value, string $group = '', int $expiration = 0) use ($storage): bool {
      $storage->objects[$group][(string) $key] = ['value' => $value, 'expiration' => $expiration];

      return true;
    });
    Functions\when('wp_cache_delete')->alias(static function (int|string $key, string $group = '') use ($storage): bool {
      $found = isset($storage->objects[$group][(string) $key]);
      unset($storage->objects[$group][(string) $key]);

      return $found;
    });

    return $storage;
  }
}
