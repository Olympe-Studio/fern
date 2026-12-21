<?php declare(strict_types=1);

namespace Fern\Core\Errors;

use Exception;
use Throwable;

class AttributeValidationException extends Exception {
  /**
   * @param string $reason Why the action is refused: invalid_nonce, missing_capability, unknown_attribute or attribute_refused
   */
  public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null, public readonly string $reason = 'attribute_refused') {
    parent::__construct($message, $code, $previous);
  }
}
