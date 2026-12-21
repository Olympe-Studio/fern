<?php declare(strict_types=1);

namespace Tests\Concerns;

use Fern\Core\Config;
use Fern\Core\Testing\FernTest;

/**
 * Resets framework-wide static state so each test runs in isolation.
 */
trait FlushesSingletons {
  protected function flushSingletons(): void {
    FernTest::reset();
    Config::getInstance()->setConfig([]);
  }
}
