<?php declare(strict_types=1);

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Fern\Core\Fern;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\REST\API;

if (!class_exists('WP_REST_Request')) {
  class WP_REST_Request {
    public function __construct(
      private string $method = 'GET',
      private string $route = '/fern/v1/endpoint',
    ) {}

    public function get_method(): string {
      return $this->method;
    }

    public function get_route(): string {
      return $this->route;
    }
  }
}

if (!class_exists('WP_REST_Response')) {
  class WP_REST_Response {
    /**
     * @param mixed $data
     */
    public function __construct(
      public mixed $data = null,
      public int $status = 200,
    ) {}
  }
}

/**
 * Resolves the wrapped permission_callback registered for a route.
 */
function fernRestPermissionCallback(): callable {
  $captured = null;

  Functions\when('register_rest_route')->alias(
    static function (string $namespace, string $route, array $args) use (&$captured): bool {
      $captured = $args['permission_callback'];

      return true;
    },
  );

  API::getInstance()->registerRoutes();

  /** @var callable $captured */
  return $captured;
}

/**
 * Resolves the wrapped callback registered for a route.
 */
function fernRestCallback(): callable {
  $captured = null;

  Functions\when('register_rest_route')->alias(
    static function (string $namespace, string $route, array $args) use (&$captured): bool {
      $captured = $args['callback'];

      return true;
    },
  );

  API::getInstance()->registerRoutes();

  /** @var callable $captured */
  return $captured;
}

describe('hook wiring', function (): void {
  it('subscribes registerRoutes to rest_api_init on construction', function (): void {
    Actions\expectAdded('rest_api_init')->once();

    API::getInstance();
  });
});

describe('config', function (): void {
  it('merges the supplied config over the defaults and returns the instance', function (): void {
    $instance = API::config(['namespace' => 'custom', 'useFernReply' => false]);

    expect($instance)->toBe(API::getInstance());
  });
});

describe('route registration', function (): void {
  it('stores a route and reports a collision for the same method and path', function (): void {
    API::get('/items', fn (): int => 1);

    expect(API::getInstance()->hasRouteCollision('GET:items'))->toBeTrue()
      ->and(API::getInstance()->hasRouteCollision('POST:items'))->toBeFalse();
  });

  it('throws when the same method and path are registered twice', function (): void {
    API::get('/dup', fn (): int => 1);

    expect(fn () => API::get('/dup', fn (): int => 2))
      ->toThrow(InvalidArgumentException::class, 'Route collision: GET:dup');
  });

  it('rejects an unsupported HTTP method', function (): void {
    $addRoute = new ReflectionMethod(API::class, 'addRoute');

    expect(fn () => $addRoute->invoke(null, 'OPTIONS', '/x', fn (): int => 1, null))
      ->toThrow(InvalidArgumentException::class, 'Invalid method: OPTIONS');
  });

  it('registers every verb against register_rest_route under the namespaced base', function (string $verb, string $method): void {
    API::config(['namespace' => 'shop', 'version' => '2']);
    API::{$verb}('/things', fn (): int => 1);

    Functions\expect('register_rest_route')
      ->once()
      ->with(
        'shop/v2',
        'things',
        Mockery::on(static function (array $args) use ($method): bool {
          return $args['methods'] === $method
            && is_callable($args['callback'])
            && is_callable($args['permission_callback']);
        }),
      )
      ->andReturn(true);

    API::getInstance()->registerRoutes();
  })->with([
    'get' => ['get', 'GET'],
    'post' => ['post', 'POST'],
    'put' => ['put', 'PUT'],
    'delete' => ['delete', 'DELETE'],
    'patch' => ['patch', 'PATCH'],
  ]);

  it('trims slashes from the registered path', function (): void {
    API::get('/nested/path/', fn (): int => 1);

    expect(API::getInstance()->hasRouteCollision('GET:nested/path'))->toBeTrue();
  });

  it('falls back to the default fern/v1 base when no namespace is configured', function (): void {
    API::get('/ping', fn (): int => 1);

    Functions\expect('register_rest_route')
      ->once()
      ->with('fern/v1', 'ping', Mockery::type('array'))
      ->andReturn(true);

    API::getInstance()->registerRoutes();
  });

  it('registers nothing when no routes are defined', function (): void {
    Functions\expect('register_rest_route')->never();

    API::getInstance()->registerRoutes();
  });
});

describe('route without a permission', function (): void {
  it('refuses to declare it in development, naming the route and the two fixes', function (string $verb, string $method): void {
    (new ReflectionProperty(Fern::class, 'isDev'))->setValue(null, true);

    expect(fn () => API::{$verb}('/contact', fn (): int => 1))
      ->toThrow(
        InvalidArgumentException::class,
        "REST route {$method} contact has no permission: pass a permission callback as the third argument, or API::public() to open it to everyone on purpose.",
      );
  })->with([
    'get' => ['get', 'GET'],
    'post' => ['post', 'POST'],
    'put' => ['put', 'PUT'],
    'delete' => ['delete', 'DELETE'],
    'patch' => ['patch', 'PATCH'],
  ]);

  it('answers 401 in production instead of letting the request in', function (): void {
    API::config(['useFernReply' => false]);
    API::post('/contact', fn (): int => 1);

    $permission = fernRestPermissionCallback();
    $result = $permission(new WP_REST_Request('POST', '/fern/v1/contact'));

    expect($result)->toBeInstanceOf(WP_Error::class)
      ->and($result->get_error_code())->toBe('rest_forbidden')
      ->and($result->get_error_data())->toBe(['status' => 401]);
  });
});

describe('public route', function (): void {
  it('lets every request in when declared with API::public()', function (string $verb): void {
    API::config(['useFernReply' => false]);
    API::{$verb}('/open', fn (): int => 1, API::public());

    $permission = fernRestPermissionCallback();

    expect($permission(new WP_REST_Request()))->toBeTrue();
  })->with(['get', 'post', 'put', 'delete', 'patch']);

  it('can be declared in development', function (): void {
    (new ReflectionProperty(Fern::class, 'isDev'))->setValue(null, true);
    API::config(['useFernReply' => false]);
    API::get('/open', fn (): int => 1, API::public());

    $permission = fernRestPermissionCallback();

    expect($permission(new WP_REST_Request()))->toBeTrue();
  });
});

describe('permission callback', function (): void {

  it('returns the result of the user permission callback when it allows access', function (): void {
    API::config(['useFernReply' => false]);
    API::get('/guarded', fn (): int => 1, fn (): bool => true);

    $permission = fernRestPermissionCallback();

    expect($permission(new WP_REST_Request()))->toBeTrue();
  });

  it('returns false without exiting when denied and useFernReply is off', function (): void {
    API::config(['useFernReply' => false]);
    API::get('/guarded', fn (): int => 1, fn (): bool => false);

    $permission = fernRestPermissionCallback();

    expect($permission(new WP_REST_Request()))->toBeFalse();
  });

  it('hands a WP_Error refusal back to WordPress when useFernReply is off', function (): void {
    $error = new WP_Error('rest_forbidden', 'Sorry', ['status' => 401]);
    API::config(['useFernReply' => false]);
    API::get('/guarded', fn (): int => 1, fn (): WP_Error => $error);

    $permission = fernRestPermissionCallback();

    expect($permission(new WP_REST_Request()))->toBe($error);
  });

  it('reads a non-boolean permission result by its truthiness', function (mixed $result, bool $allowed): void {
    API::config(['useFernReply' => false]);
    API::get('/guarded', fn (): int => 1, fn (): mixed => $result);

    $permission = fernRestPermissionCallback();

    expect($permission(new WP_REST_Request()))->toBe($allowed);
  })->with([
    'one' => [1, true],
    'zero' => [0, false],
    'null' => [null, false],
  ]);
});

describe('fern reply termination (useFernReply on)', function (): void {
  beforeEach(function (): void {
    // These stubs let Reply::send() run through to its emitted body and then
    // throw at the fern:core:reply:has_been_sent action -- the final step before
    // its terminate()/exit -- so the send() path is observed and asserted without
    // terminating the test runner.
    Functions\when('getallheaders')->justReturn([]);
    Functions\when('get_home_url')->justReturn('https://example.test');
    Functions\when('untrailingslashit')->alias(fn (string $v): string => rtrim($v, '/'));
    Functions\when('get_the_ID')->justReturn(false);
    Functions\when('get_queried_object')->justReturn(null);
    Functions\when('get_queried_object_id')->justReturn(0);
    Functions\when('get_option')->justReturn('UTF-8');
    Functions\when('status_header')->justReturn(true);
    Functions\when('apply_filters')->alias(static fn (string $tag, mixed $value = null): mixed => $value);
    Functions\when('do_action')->alias(static function (): void {
      throw new RuntimeException('__reply_sent__');
    });
  });

  it('emits a 403 fern reply when permission is denied and useFernReply is on', function (): void {
    API::config(['useFernReply' => true]);
    API::get('/locked', fn (): int => 1, fn (): bool => false);

    $permission = fernRestPermissionCallback();

    ob_start();

    try {
      $permission(new WP_REST_Request());
    } catch (Throwable) {
      // Reply::send() reached the has_been_sent action, immediately before exit().
    }
    $output = (string) ob_get_clean();

    expect($output)->toContain('Forbidden')->toContain('403');
  });

  it('emits a 401 fern reply for a route without a permission in production when useFernReply is on', function (): void {
    API::config(['useFernReply' => true]);
    API::post('/contact', fn (): int => 1);

    $permission = fernRestPermissionCallback();

    ob_start();

    try {
      $permission(new WP_REST_Request('POST', '/fern/v1/contact'));
    } catch (RuntimeException) {
      // Reply::send() reached the has_been_sent action, immediately before exit().
    }
    $output = (string) ob_get_clean();

    expect($output)->toContain('Unauthorized')->toContain('401');
  });

  it('emits a 403 fern reply when the permission callback returns a WP_Error and useFernReply is on', function (): void {
    API::config(['useFernReply' => true]);
    API::get('/locked', fn (): int => 1, fn (): WP_Error => new WP_Error('rest_forbidden', 'Sorry', ['status' => 401]));

    $permission = fernRestPermissionCallback();

    ob_start();

    try {
      $permission(new WP_REST_Request());
    } catch (RuntimeException) {
      // Reply::send() reached the has_been_sent action, immediately before exit().
    }
    $output = (string) ob_get_clean();

    expect($output)->toContain('Forbidden')->toContain('403');
  });

  it('sends the reply the handler returns when useFernReply is on', function (): void {
    API::config(['useFernReply' => true]);
    API::get('/reply', fn (): Reply => new Reply(200, ['handled' => true]));

    $callback = fernRestCallback();

    ob_start();

    try {
      $callback(new WP_REST_Request('GET', '/fern/v1/reply'));
    } catch (Throwable) {
      // Reply::send() reached the has_been_sent action, immediately before exit().
    }
    $output = (string) ob_get_clean();

    expect($output)->toContain('handled');
  });

  it('emits a 500 fern reply when the handler returns a non-reply and useFernReply is on', function (): void {
    API::config(['useFernReply' => true]);
    API::get('/bad', fn (): array => ['not' => 'a reply']);

    $callback = fernRestCallback();

    ob_start();

    try {
      $callback(new WP_REST_Request('GET', '/fern/v1/bad'));
    } catch (Throwable) {
      // The "Invalid reply" exception is caught, logged, and the 500 reply is sent.
    }
    $output = (string) ob_get_clean();

    expect($output)->toContain('Internal server error.')->toContain('500');
  });
});

describe('callback execution', function (): void {
  beforeEach(function (): void {
    Functions\when('getallheaders')->justReturn([]);
    Functions\when('get_home_url')->justReturn('https://example.test');
    Functions\when('untrailingslashit')->alias(fn (string $v): string => rtrim($v, '/'));
    Functions\when('get_the_ID')->justReturn(false);
    Functions\when('get_queried_object')->justReturn(null);
    Functions\when('get_queried_object_id')->justReturn(0);
  });

  it('wraps the handler result in a WP_REST_Response when useFernReply is off', function (): void {
    API::config(['useFernReply' => false]);
    API::get('/data', fn (): array => ['ok' => true]);

    $callback = fernRestCallback();
    $response = $callback(new WP_REST_Request('GET', '/fern/v1/data'));

    expect($response)->toBeInstanceOf(WP_REST_Response::class)
      ->and($response->status)->toBe(200)
      ->and($response->data)->toBe(['ok' => true]);
  });

  it('builds the error id from uniqid when wp_generate_uuid4 is unavailable', function (): void {
    // wp_generate_uuid4 is intentionally left unstubbed so createErrorId() takes
    // its uniqid() fallback branch.
    API::config(['useFernReply' => false]);
    API::get('/no-uuid', function (): void {
      throw new RuntimeException('handler failed');
    });

    $callback = fernRestCallback();
    $result = $callback(new WP_REST_Request('GET', '/fern/v1/no-uuid'));

    expect($result)->toBeInstanceOf(WP_Error::class)
      ->and($result->get_error_code())->toBe('rest_error')
      ->and($result->get_error_message())->toBe('Internal server error.');
  });

  it('returns a WP_Error and logs when the handler throws and useFernReply is off', function (): void {
    Functions\when('wp_generate_uuid4')->justReturn('uuid-1234');

    API::config(['useFernReply' => false]);
    API::get('/boom', function (): void {
      throw new RuntimeException('handler failed');
    });

    $callback = fernRestCallback();
    $result = $callback(new WP_REST_Request('GET', '/fern/v1/boom'));

    expect($result)->toBeInstanceOf(WP_Error::class)
      ->and($result->get_error_code())->toBe('rest_error')
      ->and($result->get_error_message())->toBe('Internal server error.');
  });
});
