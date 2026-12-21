<?php

declare(strict_types=1);

namespace Fern\Core\Testing;

use Fern\Core\Config;
use Fern\Core\Factory\Singleton;
use Fern\Core\Fern;
use Fern\Core\Services\Controller\AttributesManager;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\Controller\ControllerResolver;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Router\Router;
use Fern\Core\Services\Views\Views;
use ReflectionClass;
use ReflectionProperty;

/**
 * Helpers to test the controllers and actions of a theme, with any test framework. They call WordPress functions
 * only through the code under test: `apply_filters()` always (WordPress or Brain Monkey), and what the action or
 * the page calls (`wp_verify_nonce()` for a `#[Nonce]`, `current_user_can()` for a `#[RequireCapabilities]`…).
 */
final class FernTest {
  /**
   * The static state of Fern a request leaves behind, reset between two tests.
   *
   * @var array<class-string, array<string, mixed>>
   */
  private const STATIC_STATE = [
    Fern::class => ['isDev' => null],
    ControllerResolver::class => [
      'controllerTypeCache' => [],
      'controllerRegistry' => [],
      'registryLoaded' => false,
      'booted' => false,
    ],
    Views::class => ['engine' => null, 'contentDepth' => 0],
  ];

  /**
   * Resets Fern between two tests: forgets every singleton but the config (the request, the context, the router…),
   * the routes read, the rendering engine of the views and the development mode (read again from `WP_ENV`).
   * The persistent cache is left as it is: with WordPress loaded, call `Cache::flush()` too, or a `#[CacheReply]`
   * reply stored by a test is replayed in the next one.
   */
  public static function reset(): void {
    $config = self::instances()[Config::class] ?? null;
    Singleton::flushInstances();

    if ($config instanceof Config) {
      self::setInstance(Config::class, $config);
    }

    foreach (self::STATIC_STATE as $class => $properties) {
      foreach ($properties as $name => $value) {
        (new ReflectionProperty($class, $name))->setValue(null, $value);
      }
    }
  }

  /**
   * Makes a request the current one: `Request::getCurrent()` returns it, `Action::getCurrent()` returns its action.
   */
  public static function setCurrentRequest(Request $request): void {
    self::setInstance(Request::class, $request);
  }

  /**
   * Calls an action like the browser does, on a page of the controller, and returns its reply without sending it.
   * The router checks the action as for a real request: `#[Action]`, its attributes (`#[Nonce]`,
   * `#[RequireCapabilities]`…), the `fern:core:action:can_run` filter, then runs it (`#[CacheReply]` included).
   * A refused action returns the refusal (403, 404), an exception the 500 reply, both in production or development
   * form (`WP_ENV`).
   *
   * Without a routes cache read before, the actions of the controller are found from its class, as in development.
   *
   * @param class-string<Controller> $controller The controller of the page the action is called from
   * @param TestRequest              $request    The request, from TestRequest::action()
   *
   * @return Reply|null The reply, as the action returned it (before `send()` and its filters), or null when the action returns no Reply
   */
  public static function callAction(string $controller, TestRequest $request): ?Reply {
    self::setCurrentRequest($request);

    if (!isset(self::instances()[ControllerResolver::class])) {
      self::setInstance(ControllerResolver::class, (new ReflectionClass(ControllerResolver::class))->newInstanceWithoutConstructor());
    }

    AttributesManager::boot();
    $router = new Router();
    self::setInstance(Router::class, $router);

    return $router->runAction($controller);
  }

  /**
   * Renders a page: calls the `handle()` of a controller with the request, made the current one.
   *
   * @param class-string<Controller> $controller The controller of the page
   * @param TestRequest|null         $request    The request, TestRequest::page() by default
   */
  public static function render(string $controller, ?TestRequest $request = null): Reply {
    $request ??= TestRequest::page();
    self::setCurrentRequest($request);

    return $controller::getInstance()->handle($request);
  }

  /**
   * Replaces the rendering engine of the views with a FakeEngine, until reset().
   *
   * @param string $html What each render returns
   */
  public static function fakeViews(string $html = ''): FakeEngine {
    $engine = new FakeEngine($html);
    (new ReflectionProperty(Views::class, 'engine'))->setValue(null, $engine);

    return $engine;
  }

  /**
   * The registry of the singletons.
   *
   * @return array<string, Singleton>
   */
  private static function instances(): array {
    /** @var array<string, Singleton> $instances */
    $instances = (new ReflectionProperty(Singleton::class, '_instances'))->getValue();

    return $instances;
  }

  /**
   * Puts an instance in the registry of the singletons, under a class.
   *
   * @param class-string<Singleton> $class
   */
  private static function setInstance(string $class, Singleton $instance): void {
    $instances = self::instances();
    $instances[$class] = $instance;
    (new ReflectionProperty(Singleton::class, '_instances'))->setValue(null, $instances);
  }
}
