<?php declare(strict_types=1);

use Brain\Monkey\Functions;
use Fern\Core\Factory\Singleton;
use Fern\Core\Utils\Cache;
use Tests\Fixtures\FakeWpCacheStorage;

final class MemoAdder {
  public int $calls = 0;

  public function twice(int $n): int {
    $this->calls++;

    return $n * 2;
  }

  public static function triple(int $n): int {
    return $n * 3;
  }
}

final class MemoInvokable {
  public function __invoke(int $n): int {
    return $n;
  }
}

/**
 * One closure, in one file at one line, run by each class that uses the trait.
 */
trait MemoNamesItsClass {
  public function memoName(): string {
    return Cache::useMemo(fn (): string => static::class, ['same'])();
  }
}

final class MemoFirstUser {
  use MemoNamesItsClass;
}

final class MemoSecondUser {
  use MemoNamesItsClass;
}

/**
 * Writes a PHP file that returns the closure in $code, with the given modification time, and loads it.
 */
function loadClosureFile(string $file, string $code, int $mtime): Closure {
  file_put_contents($file, "<?php return {$code};");
  touch($file, $mtime);
  clearstatcache();

  return require $file;
}

/**
 * Ends the current request: the next Cache call starts with an empty in-memory cache.
 */
function startNextRequest(): void {
  Singleton::flushInstances();
}

beforeEach(function (): void {
  $this->storage = FakeWpCacheStorage::install(objectCache: false);
});

describe('the option of Fern 2.x', function (): void {
  it('is deleted at boot when it is still there', function (): void {
    Functions\when('wp_load_alloptions')->justReturn(['siteurl' => 'https://example.test', 'fern:core:persistent_cache' => ['k' => []]]);
    Functions\expect('delete_option')->once()->with('fern:core:persistent_cache')->andReturn(true);

    Cache::boot();
  });

  it('costs no query at boot once it is gone', function (): void {
    Functions\when('wp_load_alloptions')->justReturn(['siteurl' => 'https://example.test']);
    Functions\expect('delete_option')->never();

    Cache::boot();
  });
});

describe('persistence without a persistent object cache', function (): void {
  it('reads a value back in a later request from a transient of its own, not autoloaded', function (): void {
    Functions\expect('update_option')->never();
    Functions\expect('add_option')->never();

    Cache::set('api:rates', ['eur' => 1.08], true, 600);
    startNextRequest();

    expect(Cache::get('api:rates'))->toBe(['eur' => 1.08])
      ->and(array_keys($this->storage->transients))->toBe(['fern_cache_6623cad649188b57b091e2b180533387'])
      ->and($this->storage->transients['fern_cache_6623cad649188b57b091e2b180533387']['expiration'])->toBe(600);
  });

  it('keeps a value without expiration in memory only, never in an autoloaded transient', function (int $expiration): void {
    Cache::set('api:rates', 'v', true, $expiration);

    expect(Cache::get('api:rates'))->toBe('v')
      ->and($this->storage->transients)->toBe([]);
  })->with([0, -60]);

  it('reads back a stored false as false, not as a miss', function (): void {
    Cache::set('flag', false, true, 600);
    startNextRequest();

    expect(Cache::get('flag'))->toBeFalse();
  });
});

describe('persistence with a persistent object cache', function (): void {
  it('reads a value back in a later request from the fern-cache group, without writing to the database', function (): void {
    $storage = FakeWpCacheStorage::install(objectCache: true);
    Functions\expect('update_option')->never();
    Functions\expect('add_option')->never();

    Cache::set('api:rates', ['eur' => 1.08], true, 600);
    startNextRequest();

    expect(Cache::get('api:rates'))->toBe(['eur' => 1.08])
      ->and(array_keys($storage->objects['fern-cache']))->toBe(['api:rates'])
      ->and($storage->objects['fern-cache']['api:rates']['expiration'])->toBe(600)
      ->and($storage->transients)->toBe([]);
  });
});

describe('delete', function (): void {
  it('deletes an entry from memory and from the persistent storage', function (bool $objectCache): void {
    FakeWpCacheStorage::install($objectCache);
    Cache::set('api:rates', ['eur' => 1.08], true, 600);
    Cache::set('api:other', 'kept', true, 600);

    Cache::delete('api:rates');

    expect(Cache::get('api:rates'))->toBeNull();
    startNextRequest();

    expect(Cache::get('api:rates'))->toBeNull()
      ->and(Cache::get('api:other'))->toBe('kept');
  })->with(['transients' => false, 'object cache' => true]);
});

describe('get / set in memory', function (): void {
  it('stores and reads a value in the in-memory cache', function (): void {
    Cache::set('greeting', 'hello');

    expect(Cache::get('greeting'))->toBe('hello');
  });

  it('returns null for a missing key', function (): void {
    expect(Cache::get('missing'))->toBeNull();
  });
});

describe('useMemo', function (): void {
  it('computes the value once and caches it by dependency', function (): void {
    $calls = 0;
    $compute = function () use (&$calls): string {
      $calls++;

      return "result-{$calls}";
    };

    $memo = Cache::useMemo($compute, ['v1']);

    expect($memo())->toBe('result-1')
      ->and($memo())->toBe('result-1')
      ->and($calls)->toBe(1);
  });

  it('recomputes when the dependencies change', function (): void {
    $calls = 0;
    $compute = function () use (&$calls): int {
      $calls++;

      return $calls;
    };

    $first = Cache::useMemo($compute, ['v1']);
    $second = Cache::useMemo($compute, ['v2']);

    expect($first())->toBe(1)
      ->and($second())->toBe(2)
      ->and($calls)->toBe(2);
  });

  it('runs a persisted callback that returns null once for the life of its entry', function (bool $objectCache): void {
    FakeWpCacheStorage::install($objectCache);
    $calls = 0;
    $compute = function () use (&$calls): ?string {
      $calls++;

      return null;
    };

    expect(Cache::useMemo($compute, ['v1'], 600, true)())->toBeNull()
      ->and(Cache::useMemo($compute, ['v1'], 600, true)())->toBeNull();
    startNextRequest();

    expect(Cache::useMemo($compute, ['v1'], 600, true)())->toBeNull()
      ->and($calls)->toBe(1);
  })->with(['transients' => false, 'object cache' => true]);

  it('keeps a callback that is not persisted away from the persistent storage', function (): void {
    $reads = 0;
    Functions\when('get_transient')->alias(function () use (&$reads): bool {
      $reads++;

      return false;
    });

    $memo = Cache::useMemo(fn (): string => 'value', ['v1']);

    expect($memo())->toBe('value')
      ->and($memo())->toBe('value')
      ->and($reads)->toBe(0)
      ->and($this->storage->transients)->toBe([]);
  });

  it('wraps a callback failure in a RuntimeException', function (): void {
    $compute = function (): void {
      throw new LogicException('boom');
    };

    $memo = Cache::useMemo($compute, ['fail']);

    expect($memo)->toThrow(RuntimeException::class, 'Failed to execute memoized callback: boom');
  });
});

describe('useMemo callback key generation', function (): void {
  it('memoizes a string function callback', function (): void {
    $memo = Cache::useMemo('strlen', ['k']);

    expect($memo('hello'))->toBe(5);
  });

  it('memoizes an internal (fromCallable) closure with no source file', function (): void {
    $memo = Cache::useMemo(Closure::fromCallable('strlen'), ['k']);

    expect($memo('abcd'))->toBe(4);
  });

  it('memoizes an object-method array callback and caches the result', function (): void {
    $adder = new MemoAdder();
    $memo = Cache::useMemo([$adder, 'twice'], ['k']);

    expect($memo(5))->toBe(10)
      ->and($memo(5))->toBe(10)
      ->and($adder->calls)->toBe(1);
  });

  it('memoizes a static-method array callback', function (): void {
    $memo = Cache::useMemo([MemoAdder::class, 'triple'], ['k']);

    expect($memo(3))->toBe(9);
  });

  it('throws for an unsupported (invokable object) callback type', function (): void {
    expect(fn() => Cache::useMemo(new MemoInvokable(), ['k']))
      ->toThrow(InvalidArgumentException::class, 'Failed to generate memo key: Unsupported callback type');
  });

  it('throws when dependencies are not serializable', function (): void {
    expect(fn() => Cache::useMemo('strlen', [fn() => 1]))
      ->toThrow(InvalidArgumentException::class, 'Failed to generate memo key: Dependencies must be serializable');
  });

  it('builds the key of a closure without reading its source file', function (): void {
    $file = sys_get_temp_dir() . '/fern-memo-' . uniqid() . '.php';
    $closure = loadClosureFile($file, 'static fn (): int => 42', 1_700_000_000);
    unlink($file);

    expect(Cache::useMemo($closure, ['k'])())->toBe(42);
  });

  it('gives two closures of the same file their own entry', function (): void {
    $first = Cache::useMemo(fn (): string => 'first', ['same']);
    $second = Cache::useMemo(fn (): string => 'second', ['same']);

    expect($first())->toBe('first')
      ->and($second())->toBe('second');
  });

  it('gives one closure run by two classes (a trait or a parent method) an entry per class', function (): void {
    expect((new MemoFirstUser())->memoName())->toBe(MemoFirstUser::class)
      ->and((new MemoSecondUser())->memoName())->toBe(MemoSecondUser::class);
  });

  it('recomputes a persisted memo once the file of its closure changed', function (bool $objectCache): void {
    FakeWpCacheStorage::install($objectCache);
    $file = sys_get_temp_dir() . '/fern-memo-' . uniqid() . '.php';

    try {
      $before = loadClosureFile($file, 'static fn (): string => "v1"', 1_700_000_000);
      $first = Cache::useMemo($before, ['k'], 600, true)();
      startNextRequest();
      $after = loadClosureFile($file, 'static fn (): string => "v2"', 1_700_000_100);
      $second = Cache::useMemo($after, ['k'], 600, true)();
    } finally {
      unlink($file);
    }

    expect($first)->toBe('v1')
      ->and($second)->toBe('v2');
  })->with(['transients' => false, 'object cache' => true]);
});

describe('flush', function (): void {
  afterEach(function (): void {
    unset($GLOBALS['wpdb']);
  });

  it('empties the memory and the fern-cache group of a persistent object cache', function (): void {
    FakeWpCacheStorage::install(objectCache: true);
    Functions\when('wp_cache_supports')->alias(static fn (string $feature): bool => $feature === 'flush_group');
    Functions\expect('wp_cache_flush_group')->once()->with('fern-cache')->andReturn(true);
    Functions\expect('wp_cache_flush')->never();
    Cache::set('mem', 'x');

    Cache::flush();

    expect(Cache::get('mem'))->toBeNull();
  });

  it('leaves the rest of an object cache that cannot flush one group, and never reads the entries written before', function (): void {
    $storage = FakeWpCacheStorage::install(objectCache: true, flushGroup: false);
    Functions\expect('wp_cache_flush_group')->never();
    Functions\expect('wp_cache_flush')->never();
    $storage->objects['posts']['42'] = ['value' => 'a post', 'expiration' => 0];
    Cache::set('api:rates', 'old', true, 600);
    startNextRequest();

    expect(Cache::get('api:rates'))->toBe('old');

    Cache::flush();

    expect(Cache::get('api:rates'))->toBeNull();

    startNextRequest();

    expect(Cache::get('api:rates'))->toBeNull()
      ->and($storage->objects['posts']['42']['value'])->toBe('a post');

    Cache::set('api:rates', 'new', true, 600);
    startNextRequest();

    expect(Cache::get('api:rates'))->toBe('new');
  });

  it('flushes the entries other requests still see, on an object cache that cannot flush one group', function (): void {
    FakeWpCacheStorage::install(objectCache: true, flushGroup: false);
    Cache::set('api:rates', 'old', true, 600);
    startNextRequest();
    Cache::flush();

    // Another PHP process, started before the flush, then reading after it.
    startNextRequest();

    expect(Cache::get('api:rates'))->toBeNull();
  });

  it('reads where the entries are once per request, on an object cache that cannot flush one group', function (): void {
    $storage = FakeWpCacheStorage::install(objectCache: true, flushGroup: false);
    Cache::set('a', 1, true, 600);
    Cache::set('b', 2, true, 600);
    Cache::set('c', 3, true, 600);
    startNextRequest();
    $reads = 0;
    Functions\when('wp_cache_get')->alias(static function (int|string $key, string $group = '') use ($storage, &$reads): mixed {
      $reads++;

      return $storage->objects[$group][(string) $key]['value'] ?? false;
    });

    expect([Cache::get('a'), Cache::get('b'), Cache::get('c')])->toBe([1, 2, 3])
      ->and($reads)->toBe(4);
  });

  it('deletes every Fern cache transient in one query without a persistent object cache', function (): void {
    $wpdb = Mockery::mock('wpdb');
    $wpdb->options = 'wp_options';
    $wpdb->shouldReceive('esc_like')->andReturnUsing(static fn (string $text): string => addcslashes($text, '_%\\'));
    $wpdb->shouldReceive('prepare')
      ->once()
      ->with(
          'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
          'wp_options',
          '\_transient\_fern\_cache\_%',
          '\_transient\_timeout\_fern\_cache\_%',
      )
      ->andReturn('prepared delete');
    $wpdb->shouldReceive('query')->once()->with('prepared delete')->andReturn(4);
    $GLOBALS['wpdb'] = $wpdb;
    Functions\expect('wp_cache_flush_runtime')->once()->andReturn(true);
    Cache::set('mem', 'x');

    Cache::flush();

    expect(Cache::get('mem'))->toBeNull();
  });
});
