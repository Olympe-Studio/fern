<?php declare(strict_types=1);

namespace Tests\Fixtures;

/**
 * Stands in for the `file://` stream wrapper while a callback runs, counts each filesystem access PHP makes for a
 * path (stat, open, directory listing, write), and hands it to the wrapper it replaced: PHP's own, or Patchwork's,
 * which Brain Monkey installs and which reports the modification time of PHP files one second later. Opening a file
 * or a directory goes to PHP's own wrapper: PHP refuses to let a user wrapper open the path another one is opening.
 */
final class CountingFileWrapper {
  /** @var array<string, int> Accesses by path */
  private static array $accesses = [];

  /** @var class-string|null The wrapper it replaced, null for PHP's own */
  private static ?string $replaced = null;

  /** @var resource|null Set by PHP */
  public $context;

  /** @var resource|null The real file or directory handle */
  private $handle = null;

  /**
   * Runs the callback with every plain filesystem access counted.
   *
   * @return array<string, int> Accesses by path
   */
  public static function count(callable $callback): array {
    self::$accesses = [];
    self::$replaced = self::currentWrapper();
    clearstatcache();
    self::install(self::class);

    try {
      $callback();
    } finally {
      self::install(self::$replaced);
    }

    return self::$accesses;
  }

  /**
   * The class of the user wrapper that serves `file://`, null when it is PHP's own.
   *
   * @return class-string|null
   */
  private static function currentWrapper(): ?string {
    $handle = fopen(__FILE__, 'r');
    $wrapper = is_resource($handle) ? (stream_get_meta_data($handle)['wrapper_data'] ?? null) : null;

    if (is_resource($handle)) {
      fclose($handle);
    }

    return is_object($wrapper) ? $wrapper::class : null;
  }

  /**
   * Makes `file://` served by the class, or by PHP's own wrapper when null.
   *
   * @param class-string|null $class
   */
  private static function install(?string $class): void {
    stream_wrapper_unregister('file');

    if ($class === null) {
      stream_wrapper_restore('file');
    } else {
      stream_wrapper_register('file', $class);
    }
  }

  /**
   * Counts an access to the path and runs it with the replaced wrapper, or with PHP's own when $native.
   */
  private static function access(string $path, callable $operation, bool $native = false): mixed {
    self::$accesses[$path] = (self::$accesses[$path] ?? 0) + 1;
    self::install($native ? null : self::$replaced);

    try {
      return $operation();
    } finally {
      self::install(self::class);
    }
  }

  /**
   * @return array<int|string, int>|false
   */
  public function url_stat(string $path, int $flags): array|false {
    return self::access($path, static function () use ($path, $flags): array|false {
      $link = ($flags & STREAM_URL_STAT_LINK) !== 0;

      return $link ? @lstat($path) : @stat($path);
    });
  }

  public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
    $handle = self::access($path, static fn (): mixed => @fopen($path, $mode), true);

    if (!is_resource($handle)) {
      return false;
    }

    $this->handle = $handle;
    $openedPath = $path;

    return true;
  }

  public function stream_read(int $count): string|false {
    return is_resource($this->handle) ? fread($this->handle, max(1, $count)) : false;
  }

  public function stream_write(string $data): int|false {
    return is_resource($this->handle) ? fwrite($this->handle, $data) : false;
  }

  public function stream_eof(): bool {
    return !is_resource($this->handle) || feof($this->handle);
  }

  public function stream_tell(): int|false {
    return is_resource($this->handle) ? ftell($this->handle) : false;
  }

  public function stream_seek(int $offset, int $whence): bool {
    return is_resource($this->handle) && fseek($this->handle, $offset, $whence) === 0;
  }

  public function stream_flush(): bool {
    return is_resource($this->handle) && fflush($this->handle);
  }

  public function stream_lock(int $operation): bool {
    return is_resource($this->handle) && flock($this->handle, $operation);
  }

  /**
   * @return array<int|string, int>|false
   */
  public function stream_stat(): array|false {
    return is_resource($this->handle) ? fstat($this->handle) : false;
  }

  public function stream_set_option(int $option, int $arg1, ?int $arg2): bool {
    return false;
  }

  public function stream_close(): void {
    if (is_resource($this->handle)) {
      fclose($this->handle);
    }
  }

  public function stream_metadata(string $path, int $option, mixed $value): bool {
    return self::access($path, static fn (): bool => match ($option) {
      STREAM_META_TOUCH => is_array($value) ? touch($path, ...$value) : touch($path),
      STREAM_META_ACCESS => is_int($value) && chmod($path, $value),
      default => false,
    });
  }

  public function unlink(string $path): bool {
    return self::access($path, static fn (): bool => @unlink($path));
  }

  public function rename(string $from, string $to): bool {
    return self::access($from, static fn (): bool => @rename($from, $to));
  }

  public function mkdir(string $path, int $mode, int $options): bool {
    return self::access($path, static fn (): bool => @mkdir($path, $mode, ($options & STREAM_MKDIR_RECURSIVE) !== 0));
  }

  public function rmdir(string $path, int $options): bool {
    return self::access($path, static fn (): bool => @rmdir($path));
  }

  public function dir_opendir(string $path, int $options): bool {
    $handle = self::access($path, static fn (): mixed => @opendir($path), true);

    if (!is_resource($handle)) {
      return false;
    }

    $this->handle = $handle;

    return true;
  }

  public function dir_readdir(): string|false {
    return is_resource($this->handle) ? readdir($this->handle) : false;
  }

  public function dir_rewinddir(): bool {
    if (is_resource($this->handle)) {
      rewinddir($this->handle);
    }

    return true;
  }

  public function dir_closedir(): bool {
    if (is_resource($this->handle)) {
      closedir($this->handle);
    }

    return true;
  }
}
