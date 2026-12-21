<?php

declare(strict_types=1);

namespace Fern\Core\Services\Controller;

use Fern\Core\Errors\AttributeValidationException;
use Fern\Core\Errors\ControllerRegistration;
use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Actions\Action as RequestAction;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\CacheHandler;
use Fern\Core\Services\Actions\Attributes\CacheReply;
use Fern\Core\Services\Actions\Attributes\CapabilitiesHandler;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\Actions\Attributes\NonceHandler;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Wordpress\Filters;
use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;

/**
 * Service to handle method attributes validation and execution
 */
class AttributesManager extends Singleton {
  /** @var array<int, string> PHP attributes added after PHP 8.2 (8.3, 8.4, 8.5) */
  private const ENGINE_ATTRIBUTES = ['Override', 'Deprecated', 'NoDiscard'];

  /** @var array<string, callable> */
  private array $handlers = [];

  /**
   * Bootstrap every attribute handlers. The filter adds handlers for other attributes:
   * the #[Nonce] and #[RequireCapabilities] handlers stay the framework's.
   */
  public static function boot(): void {
    $manager = AttributesManager::getInstance();
    $guards = [
      RequireCapabilities::class => [new CapabilitiesHandler(), 'handle'],
      Nonce::class => [new NonceHandler(), 'handle'],
    ];
    $handlers = Filters::apply('fern:core:controller:attribute_handlers', [
      ...$guards,
      CacheReply::class => [new CacheHandler(), 'handle'],
    ]);
    $handlers = is_array($handlers) ? $handlers : [];

    foreach ([...$handlers, ...$guards] as $attributeClass => $handler) {
      if (!is_string($attributeClass) || !is_callable($handler)) {
        continue;
      }

      $manager->register($attributeClass, $handler);
    }
  }

  /**
   * Register a handler for an attribute
   *
   * @param string   $attributeClass The attribute class to handle
   * @param callable $handler        The handler function
   */
  public function register(string $attributeClass, callable $handler): void {
    if (is_array($handler)) {
      if (!($handler[0] instanceof AttributesHandler)) {
        throw new InvalidArgumentException('Invalid handler provided for attribute. Handler must implement \Fern\Core\Services\Controller\AttributesHandler interface.');
      }
    } else {
      if (!($handler instanceof AttributesHandler)) {
        throw new InvalidArgumentException('Invalid handler provided for attribute. Handler must implement \Fern\Core\Services\Controller\AttributesHandler interface.');
      }
    }

    $this->handlers[self::canonical($attributeClass)] = $handler;
  }

  /**
   * Validate and execute all attributes on a method
   *
   * @param object  $controller The controller instance
   * @param string  $methodName The method name to check
   * @param Request $request    The current request
   */
  public function validateMethod(object $controller, string $methodName, Request $request): bool {
    try {
      $reflection = new ReflectionMethod($controller, $methodName);

      foreach ($reflection->getAttributes() as $attribute) {
        $result = $this->handleAttribute($attribute, $controller, $methodName, $request);

        if ($result !== true) {
          throw new AttributeValidationException(
              sprintf(
                  'Validation failed for method %s::%s - %s',
                  $controller::class,
                  $methodName,
                  $result === false ? "#[{$attribute->getName()}] refused the action" : $result,
              ),
              reason: self::reason($attribute->getName()),
          );
        }
      }

      return true;
    } catch (ReflectionException $e) {
      throw new AttributeValidationException(
          sprintf(
              'Failed to validate method %s::%s - %s',
              $controller::class,
              $methodName,
              $e->getMessage(),
          ),
      );
    }
  }

  /**
   * Handle a single attribute
   *
   * @param ReflectionAttribute<object> $attribute  The attribute instance
   * @param object                      $controller The controller instance
   * @param string                      $methodName The method name
   * @param Request                     $request    The current request
   *
   * @return bool|string Returns true if the attribute is valid, or an error message
   */
  private function handleAttribute(
      ReflectionAttribute $attribute,
      object $controller,
      string $methodName,
      Request $request,
  ): bool|string {
    $attributeClass = $attribute->getName();

    if (!self::exists($attributeClass)) {
      return "Attribute {$attributeClass} names a class that does not exist";
    }

    $attributeClass = self::canonical($attributeClass);

    if (isset($this->handlers[$attributeClass])) {
      $result = ($this->handlers[$attributeClass])(
          $attribute,
          $controller,
          $methodName,
          $request
      );

      if (is_bool($result) || is_string($result)) {
        return $result;
      }
    }

    return true;
  }

  /**
   * Development check of a controller's actions, at the controller scan: throws when an attribute
   * cannot guard its action, which every request would then refuse. Without its `use`, `#[Nonce]`
   * names a class of the controller's namespace, which does not exist.
   *
   * @param ReflectionClass<object> $controller The controller class
   * @param array<int, string>      $actions    Its action names
   *
   * @throws ControllerRegistration When an attribute names a missing class, or a #[RequireCapabilities] lists no capability
   */
  public static function assertActionAttributes(ReflectionClass $controller, array $actions): void {
    foreach ($actions as $action) {
      $where = "{$controller->getName()}::{$action}()";

      foreach ($controller->getMethod($action)->getAttributes() as $attribute) {
        $name = $attribute->getName();

        if (!self::exists($name)) {
          throw new ControllerRegistration("Attribute #[{$name}] on {$where} names a class that does not exist: every request refuses this action. " . self::importHint($name));
        }

        $instance = self::canonical($name) === RequireCapabilities::class ? $attribute->newInstance() : null;

        if ($instance instanceof RequireCapabilities && $instance->capabilities === []) {
          throw new ControllerRegistration("#[RequireCapabilities] on {$where} lists no capability: every request refuses this action. Name at least one, e.g. #[RequireCapabilities(['manage_options'])].");
        }
      }
    }
  }

  /**
   * Development check of a controller's public methods, at the controller scan: throws when an #[Action] names a class
   * that does not exist (its `use` line is missing) or the request's Fern\Core\Services\Actions\Action, which leaves
   * the method out of the actions.
   *
   * @param ReflectionClass<object> $controller The controller class
   *
   * @throws ControllerRegistration When a public method carries such an #[Action]
   */
  public static function assertActionMarks(ReflectionClass $controller): void {
    foreach ($controller->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
      $named = self::misnamedAction($method);

      if ($named !== null) {
        throw new ControllerRegistration("#[Action] on {$controller->getName()}::{$method->getName()}() names {$named}, not Fern's attribute: the method is not an action. Import it: use " . Action::class . '; or, in a file that imports another Action class, write #[\\' . Action::class . '].');
      }
    }
  }

  /**
   * The class an #[Action] of the method names when it is not Fern's attribute and cannot be: a class that does not
   * exist (a missing `use` line) or the request's Fern\Core\Services\Actions\Action. Null otherwise.
   */
  private static function misnamedAction(ReflectionMethod $method): ?string {
    foreach ($method->getAttributes() as $attribute) {
      $name = $attribute->getName();
      $shortName = substr((string) strrchr('\\' . $name, '\\'), 1);

      if (strcasecmp($shortName, 'Action') === 0 && (strcasecmp($name, RequestAction::class) === 0 || !self::exists($name))) {
        return $name;
      }
    }

    return null;
  }

  /**
   * How to fix an attribute name that resolves to no class.
   */
  private static function importHint(string $name): string {
    $shortName = substr((string) strrchr('\\' . $name, '\\'), 1);

    foreach ([Nonce::class, RequireCapabilities::class, CacheReply::class] as $coreAttribute) {
      if (str_ends_with($coreAttribute, '\\' . $shortName)) {
        return "Import it: use {$coreAttribute};";
      }
    }

    return 'Import it with a `use` statement, or write its fully qualified name.';
  }

  /**
   * The refusal reason an attribute gives, for the development reply.
   */
  private static function reason(string $attributeClass): string {
    return match (true) {
      !self::exists($attributeClass) => 'unknown_attribute',
      self::canonical($attributeClass) === Nonce::class => 'invalid_nonce',
      self::canonical($attributeClass) === RequireCapabilities::class => 'missing_capability',
      default => 'attribute_refused',
    };
  }

  /**
   * The name a class is declared with. PHP resolves `#[nonce]` or a `use` line in another case to the same class,
   * so the handlers are registered and looked up by this name. A name that names no class stays as it is.
   */
  private static function canonical(string $attributeClass): string {
    return class_exists($attributeClass) ? (new ReflectionClass($attributeClass))->getName() : $attributeClass;
  }

  /**
   * Whether an attribute names a class that exists. PHP's own attributes newer than PHP 8.2
   * count as existing: they have no class on older versions, and they guard nothing.
   */
  private static function exists(string $attributeClass): bool {
    return class_exists($attributeClass) || in_array($attributeClass, self::ENGINE_ATTRIBUTES, true);
  }
}
