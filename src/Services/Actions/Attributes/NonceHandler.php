<?php

declare(strict_types=1);

namespace Fern\Core\Services\Actions\Attributes;

use Fern\Core\Services\Controller\AttributesHandler;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Utils\Types;
use ReflectionAttribute;

/**
 * Handler for Nonce attribute
 */
class NonceHandler implements AttributesHandler {
  /**
   * Handle the Nonce attribute
   *
   * @param ReflectionAttribute<object> $attribute  The attribute instance
   * @param object                      $controller The controller instance
   * @param string                      $methodName The method name
   * @param Request                     $request    The current request
   *
   * @return bool|string Returns true if the nonce is valid, or why it is refused
   */
  public function handle(
    ReflectionAttribute $attribute,
    object $controller,
    string $methodName,
    Request $request,
  ): bool|string {
    $instance = $attribute->newInstance();

    if (!$instance instanceof Nonce) {
      return true;
    }

    $actionName = $instance->actionName;
    $nonce = Types::getSafeString($request->getAction()->get('_nonce'));

    if (wp_verify_nonce($nonce, $actionName) !== false) {
      return true;
    }

    $state = $nonce === '' ? 'missing' : 'invalid or expired';

    return "Nonce '{$actionName}' {$state}: send wp_create_nonce('{$actionName}') as args._nonce (the third argument of callAction)";
  }
}
