<?php
declare(strict_types=1);
namespace Fern\Core\Errors;

use Exception;
use Throwable;

class ActionNotFoundException extends Exception {
  /**
   * @param string $reason Why the action cannot run here: unknown_action, reserved_name or refused_by_filter
   */
  public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null, public readonly string $reason = 'unknown_action') {
    parent::__construct($message, $code, $previous);
  }
}
