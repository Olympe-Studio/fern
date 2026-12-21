<?php

declare(strict_types=1);

namespace Fern\Core;

use Fern\Core\Factory\Singleton;
use Fern\Core\Wordpress\Filters;

class Context extends Singleton {
  /**
   * Application context data.
   *
   * @var array<string,mixed>
   */
  public array $context;

  /**
   * Whether the `fern:core:ctx` filter already ran in this request.
   */
  private bool $booted = false;

  public function __construct() {
    parent::__construct();

    $this->context = [];
  }

  /**
   * Build the context, once per request: the `fern:core:ctx` filter receives what `set()` put so far,
   * and its result is merged over it. `get()` calls it on first use.
   */
  public static function boot(): void {
    $instance = self::getInstance();

    if ($instance->booted) {
      return;
    }

    $instance->booted = true;
    $ctx = Filters::apply('fern:core:ctx', $instance->context);

    if (is_array($ctx)) {
      /** @var array<string, mixed> $ctx */
      $instance->context = array_replace($instance->context, $ctx);
    }
  }

  /**
   * Override the whole application context. Set before the first `get()`, as in `App::boot()`,
   * it is the base the `fern:core:ctx` filter result is merged over.
   *
   * @param array<string,mixed> $ctx
   */
  public static function set(array $ctx): void {
    self::getInstance()->context = $ctx;
  }

  /**
   * Retrieve the application context, built on the first call of the request (see `boot()`).
   *
   * @return array<string,mixed>
   */
  public static function get(): array {
    self::boot();

    return self::getInstance()->context;
  }
}
