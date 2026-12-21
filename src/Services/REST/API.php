<?php

declare(strict_types=1);

namespace Fern\Core\Services\REST;

use Closure;
use Exception;
use Fern\Core\Factory\Singleton;
use Fern\Core\Fern;
use Fern\Core\Logger\Logger;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Wordpress\Events;
use InvalidArgumentException;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * @phpstan-type RouteConfig array{
 *   namespace?: string,
 *   version?: string,
 *   useFernReply?: bool
 * }
 * @phpstan-type Route array{
 *   path: string,
 *   method: string,
 *   callback: callable(Request): mixed,
 *   permission?: callable(WP_REST_Request<array<string,mixed>>): (bool|WP_Error)
 * }
 */
class API extends Singleton {
  /** @var array<string, Route> */
  private array $routes = [];

  /** @var RouteConfig */
  private array $config = [
    'namespace' => 'fern',
    'version' => '1',
    'useFernReply' => true,
  ];

  protected function __construct() {
    parent::__construct();
    Events::on('rest_api_init', [$this, 'registerRoutes']);
  }

  /**
   * @param RouteConfig $config
   */
  public static function config(array $config): self {
    $instance = self::getInstance();
    $instance->config = array_merge($instance->config, $config);

    return $instance;
  }

  /**
   * @param callable(Request): mixed             $callback
   * @param callable(WP_REST_Request<array<string,mixed>>): (bool|WP_Error)|null $permission Who may call the route; API::public() for everyone
   */
  public static function get(string $path, callable $callback, ?callable $permission = null): self {
    return self::addRoute('GET', $path, $callback, $permission);
  }

  /**
   * @param callable(Request): mixed             $callback
   * @param callable(WP_REST_Request<array<string,mixed>>): (bool|WP_Error)|null $permission Who may call the route; API::public() for everyone
   */
  public static function post(string $path, callable $callback, ?callable $permission = null): self {
    return self::addRoute('POST', $path, $callback, $permission);
  }

  /**
   * @param callable(Request): mixed             $callback
   * @param callable(WP_REST_Request<array<string,mixed>>): (bool|WP_Error)|null $permission Who may call the route; API::public() for everyone
   */
  public static function put(string $path, callable $callback, ?callable $permission = null): self {
    return self::addRoute('PUT', $path, $callback, $permission);
  }

  /**
   * @param callable(Request): mixed             $callback
   * @param callable(WP_REST_Request<array<string,mixed>>): (bool|WP_Error)|null $permission Who may call the route; API::public() for everyone
   */
  public static function delete(string $path, callable $callback, ?callable $permission = null): self {
    return self::addRoute('DELETE', $path, $callback, $permission);
  }

  /**
   * @param callable(Request): mixed             $callback
   * @param callable(WP_REST_Request<array<string,mixed>>): (bool|WP_Error)|null $permission Who may call the route; API::public() for everyone
   */
  public static function patch(string $path, callable $callback, ?callable $permission = null): self {
    return self::addRoute('PATCH', $path, $callback, $permission);
  }

  /**
   * The permission of a route open to everyone on purpose: `API::get('/products', $callback, API::public())`.
   * A route declared without a permission is refused (exception in development, 401 in production).
   *
   * @return Closure(): bool
   */
  public static function public(): Closure {
    return static fn (): bool => true;
  }

  /**
   * Check if a route exists
   *
   * @param string $key The route key
   *
   * @return bool True if the route exists, false otherwise
   */
  public function hasRouteCollision(string $key): bool {
    return isset($this->routes[$key]);
  }

  /**
   * Register the routes
   *
   * @return void
   */
  public function registerRoutes(): void {
    $namespace = trim($this->config['namespace'] ?? 'fern', '/');
    $version = $this->config['version'] ?? '1';
    $base = sprintf('%s/v%s', $namespace, $version);

    foreach ($this->routes as $route) {
      register_rest_route(
        $base,
        $route['path'],
        [
          'methods' => $route['method'],
          'callback' => $this->createCallback($route['callback']),
          'permission_callback' => $this->wrapPermissionCallback($route['permission'] ?? null),
        ],
      );
    }
  }

  /**
   * @param callable(Request): mixed             $callback
   * @param callable(WP_REST_Request<array<string,mixed>>): (bool|WP_Error)|null $permission
   */
  private static function addRoute(
    string $method,
    string $path,
    callable $callback,
    ?callable $permission,
  ): self {
    if (!in_array($method, ['GET', 'POST', 'PUT', 'DELETE', 'PATCH'], true)) {
      throw new InvalidArgumentException('Invalid method: ' . $method);
    }

    $instance = self::getInstance();
    $path = trim($path, '/');
    $key = sprintf('%s:%s', $method, $path);

    if ($instance->hasRouteCollision($key)) {
      throw new InvalidArgumentException('Route collision: ' . $key);
    }

    if ($permission === null && Fern::isDev()) {
      throw new InvalidArgumentException(sprintf(
        'REST route %s %s has no permission: pass a permission callback as the third argument, or API::public() to open it to everyone on purpose.',
        $method,
        $path,
      ));
    }

    $route = [
      'path' => $path,
      'method' => $method,
      'callback' => $callback,
    ];

    if ($permission !== null) {
      $route['permission'] = $permission;
    }

    $instance->routes[$key] = $route;

    return $instance;
  }

  /**
   * @param callable(WP_REST_Request<array<string,mixed>>): mixed|null $callback
   *
   * @return callable(WP_REST_Request<array<string,mixed>>): (bool|WP_Error)
   */
  private function wrapPermissionCallback(?callable $callback): callable {
    return function (WP_REST_Request $request) use ($callback): bool|WP_Error {
      // A route declared without a permission (production only: development refuses it) is closed.
      if ($callback === null) {
        if ($this->config['useFernReply'] ?? false) {
          $reply = new Reply(401, [
            'message' => 'Unauthorized',
            'code' => 401,
            'success' => false,
          ]);
          $reply->send();
          // Unreachable: Reply::send() always terminates via terminate()'s exit; it never returns here.
          // @codeCoverageIgnoreStart
          exit;
          // @codeCoverageIgnoreEnd
        }

        return new WP_Error('rest_forbidden', 'Unauthorized', ['status' => 401]);
      }

      $result = $callback($request);
      $isAllowed = !$result instanceof WP_Error && (bool) $result;

      if (!$isAllowed && ($this->config['useFernReply'] ?? false)) {
        $reply = new Reply(403, [
          'message' => 'Forbidden',
          'code' => 403,
          'success' => false,
        ]);
        $reply->send();
        // Unreachable: Reply::send() always terminates via terminate()'s exit; it never returns here.
        // @codeCoverageIgnoreStart
        exit;
        // @codeCoverageIgnoreEnd
      }

      return $result instanceof WP_Error ? $result : $isAllowed;
    };
  }

  /**
   * @param callable(Request): mixed $handler
   *
   * @return callable(WP_REST_Request<array<string,mixed>>): (WP_REST_Response|WP_Error)
   */
  private function createCallback(callable $handler): callable {
    return function (WP_REST_Request $wpRequest) use ($handler): WP_REST_Response|WP_Error {
      try {
        $request = Request::getCurrent();
        $result = $handler($request);

        if ($this->config['useFernReply'] ?? false) {
          if ($result instanceof Reply) {
            $result->send();
            // Unreachable: Reply::send() always terminates via terminate()'s exit; it never returns here.
            // @codeCoverageIgnoreStart
            exit;
            // @codeCoverageIgnoreEnd
          }

          throw new Exception('Invalid reply for endpoint ' . $wpRequest->get_method() . ' : ' . $wpRequest->get_route()
            . '. When useFernReply is true, the handler must return a `Fern\Core\Services\HTTP\Reply` instance.');
        }

        return new WP_REST_Response($result, 200);
      } catch (Throwable $e) {
        $errorId = $this->createErrorId('rest');
        Logger::error('REST handler execution failed', [
          'error_id' => $errorId,
          'route' => $wpRequest->get_route(),
          'method' => $wpRequest->get_method(),
          'exception' => get_class($e),
          'message' => $e->getMessage(),
          'file' => $e->getFile(),
          'line' => $e->getLine(),
        ]);

        if ($this->config['useFernReply'] ?? false) {
          $reply = new Reply(500, [
            'message' => 'Internal server error.',
            'error_id' => $errorId,
            'code' => 500,
            'success' => false,
          ]);
          $reply->send();
          // Unreachable: Reply::send() always terminates via terminate()'s exit; it never returns here.
          // @codeCoverageIgnoreStart
          exit;
          // @codeCoverageIgnoreEnd
        }

        return new WP_Error(
          'rest_error',
          'Internal server error.',
          [
            'status' => 500,
            'error_id' => $errorId,
          ],
        );
      }
    };
  }

  /**
   * Build a correlation ID for client-facing error responses.
   */
  private function createErrorId(string $prefix): string {
    if (function_exists('wp_generate_uuid4')) {
      return $prefix . '_' . wp_generate_uuid4();
    }

    return $prefix . '_' . uniqid('', true);
  }
}
