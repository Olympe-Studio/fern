<?php

declare(strict_types=1);

namespace Fern\Core\Services\QueryMonitor;

use Fern\Core\Services\HTTP\Request;
use Fern\Core\Wordpress\Events;
use Fern\Core\Wordpress\Filters;

class QueryMonitor {
  public static function disable(): void {
    /**
     * Disable Query Monitor output for Fern action requests
     * to prevent JSON corruption.
     */
    Events::on('init', function (): void {
      $request = Request::getCurrent();

      if ($request->isAction()) {
        // Disable Query Monitor output for action requests
        Filters::on('qm/process', '__return_false');
        Filters::on('qm/dispatchers/html', '__return_empty_array');
        Filters::on('qm/dispatchers/ajax', '__return_empty_array');
      }
    }, 5);
  }
}
