<?php declare(strict_types=1);

use Brain\Monkey\Functions;
use Fern\Core\Services\Actions\Action;
use Fern\Core\Services\Actions\Attributes\CacheHandler;
use Fern\Core\Services\Actions\Attributes\CacheReply;
use Fern\Core\Fern;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Utils\Cache;
use Tests\Fixtures\FakeRequest;

class CacheHandlerController {
  public int $calls = 0;

  #[CacheReply(ttl: 600)]
  public function build(): Reply {
    $this->calls++;

    return (new Reply(200, ['count' => $this->calls]))->hijack();
  }

  #[CacheReply(ttl: 600, varyBy: ['id'])]
  public function varied(): Reply {
    $this->calls++;

    return (new Reply(200, ['count' => $this->calls]))->hijack();
  }

  #[CacheReply(key: 'fixed:key')]
  public function keyed(): Reply {
    $this->calls++;

    return (new Reply(200, ['count' => $this->calls]))->hijack();
  }

  public function uncached(): Reply {
    $this->calls++;

    return (new Reply(200, ['count' => $this->calls]))->hijack();
  }
}

/**
 * @param array<string, mixed> $body
 */
function invokeCached(CacheHandlerController $controller, array $body): mixed {
  $action = new Action(new FakeRequest($body));

  return (new CacheHandler())->invoke(new ReflectionMethod($controller, $body['action']), $controller, new FakeRequest([]), $action);
}

beforeEach(function (): void {
  Functions\when('get_option')->justReturn([]);
  Functions\when('update_option')->justReturn(true);
  Functions\when('delete_option')->justReturn(true);
  Functions\when('get_current_user_id')->justReturn(5);
});

describe('validation', function (): void {
  it('validates a cached action without running it', function (): void {
    $controller = new CacheHandlerController();
    $attribute = (new ReflectionMethod($controller, 'build'))->getAttributes(CacheReply::class)[0];

    $result = (new CacheHandler())->handle($attribute, $controller, 'build', new FakeRequest([]));

    expect($result)->toBeTrue()
      ->and($controller->calls)->toBe(0);
  });
});

describe('cache miss', function (): void {
  it('executes the action and stores the reply array of the current user on a miss', function (): void {
    $controller = new CacheHandlerController();

    $reply = invokeCached($controller, ['action' => 'build']);

    $key = 'fern:action:cache:' . CacheHandlerController::class . ':build:user:5';

    expect($reply)->toBeInstanceOf(Reply::class)
      ->and($controller->calls)->toBe(1)
      ->and(Cache::get($key))->toBeArray()
      ->and(Cache::get($key)['status'])->toBe(200);
  });

  it('varies the cache key by the configured action parameters', function (): void {
    $controller = new CacheHandlerController();

    invokeCached($controller, ['action' => 'varied', 'args' => ['id' => '7']]);

    $key = 'fern:action:cache:' . CacheHandlerController::class . ':varied:7';

    expect(Cache::get($key))->toBeArray();
  });

  it('uses an explicit cache key when one is provided', function (): void {
    $controller = new CacheHandlerController();

    invokeCached($controller, ['action' => 'keyed']);

    expect(Cache::get('fern:action:cache:fixed:key:user:5'))->toBeArray();
  });

  it('runs an action without CacheReply and caches nothing', function (): void {
    $controller = new CacheHandlerController();

    $reply = invokeCached($controller, ['action' => 'uncached']);

    expect($reply)->toBeInstanceOf(Reply::class)
      ->and($controller->calls)->toBe(1)
      ->and(Cache::getInstance()->getCaches()['inmemory'])->toBe([]);
  });
});

describe('cache hit', function (): void {
  it('replays the cached reply without executing the action when not in dev', function (): void {
    $controller = new CacheHandlerController();

    $key = 'fern:action:cache:' . CacheHandlerController::class . ':build:user:5';
    Cache::set($key, (new Reply(201, ['from' => 'cache']))->hijack()->toArray());

    $reply = invokeCached($controller, ['action' => 'build']);

    expect($reply)->toBeInstanceOf(Reply::class)
      ->and($reply->toArray()['status'])->toBe(201)
      ->and($controller->calls)->toBe(0);
  });

  it('never replays the cached reply of another user', function (): void {
    $controller = new CacheHandlerController();

    Functions\when('get_current_user_id')->justReturn(1);
    invokeCached($controller, ['action' => 'build']);
    Functions\when('get_current_user_id')->justReturn(2);
    invokeCached($controller, ['action' => 'build']);

    expect($controller->calls)->toBe(2);
  });

  it('falls back to executing the action when the cached payload is not a stored reply', function (): void {
    $controller = new CacheHandlerController();

    $key = 'fern:action:cache:' . CacheHandlerController::class . ':build:user:5';
    Cache::set($key, ['status' => 'not-an-int', 'body' => fn () => null]);

    $reply = invokeCached($controller, ['action' => 'build']);

    expect($reply)->toBeInstanceOf(Reply::class)
      ->and($controller->calls)->toBe(1);
  });
});

describe('development mode', function (): void {
  it('bypasses the cache hit and re-executes when Fern is in dev mode', function (): void {
    $isDev = new ReflectionProperty(Fern::class, 'isDev');
    $isDev->setValue(null, true);

    $controller = new CacheHandlerController();

    $key = 'fern:action:cache:' . CacheHandlerController::class . ':build:user:5';
    Cache::set($key, (new Reply(201, ['from' => 'cache']))->hijack()->toArray());

    invokeCached($controller, ['action' => 'build']);

    expect($controller->calls)->toBe(1);
  });
});
