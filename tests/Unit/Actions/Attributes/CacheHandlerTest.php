<?php declare(strict_types=1);

use Brain\Monkey\Functions;
use Fern\Core\Services\Actions\Action;
use Fern\Core\Services\Actions\Attributes\CacheHandler;
use Fern\Core\Services\Actions\Attributes\CacheReply;
use Fern\Core\Factory\Singleton;
use Fern\Core\Fern;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Utils\Cache;
use Fern\Core\Utils\Types;
use Fern\Core\Testing\TestRequest;
use Tests\Fixtures\FakeWpCacheStorage;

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

  #[CacheReply(ttl: 600, sharedByGuests: true)]
  public function sharedByGuests(): Reply {
    $this->calls++;

    return (new Reply(200, ['count' => $this->calls]))->hijack();
  }

  #[CacheReply(ttl: 600, varyBy: ['a', 'b'])]
  public function pair(): Reply {
    $this->calls++;

    return (new Reply(200, ['count' => $this->calls]))->hijack();
  }

  #[CacheReply(ttl: 600, varyBy: ['id'])]
  public function status(Request $request, Action $action): Reply {
    $this->calls++;

    return (new Reply(Types::getSafeInt($action->get('status')), ['count' => $this->calls]))->hijack();
  }

  #[CacheReply(ttl: 600, varyBy: ['id'])]
  public function cookie(Request $request, Action $action): Reply {
    $this->calls++;
    $headers = [Types::getSafeString($action->get('header')) => 'sid=' . $this->calls . '; HttpOnly', 'X-Kept' => 'yes'];

    return (new Reply(200, ['count' => $this->calls], null, $headers))->hijack();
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
  $action = new Action(new TestRequest(body: $body));

  return (new CacheHandler())->invoke(new ReflectionMethod($controller, $body['action']), $controller, new TestRequest(), $action);
}

beforeEach(function (): void {
  $this->storage = FakeWpCacheStorage::install(objectCache: false);
  Functions\when('get_current_user_id')->justReturn(5);
});

describe('validation', function (): void {
  it('validates a cached action without running it', function (): void {
    $controller = new CacheHandlerController();
    $attribute = (new ReflectionMethod($controller, 'build'))->getAttributes(CacheReply::class)[0];

    $result = (new CacheHandler())->handle($attribute, $controller, 'build', new TestRequest());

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

  it('varies the cached reply by the configured action parameters', function (): void {
    $controller = new CacheHandlerController();

    invokeCached($controller, ['action' => 'varied', 'args' => ['id' => '7']]);
    invokeCached($controller, ['action' => 'varied', 'args' => ['id' => '7']]);
    $other = invokeCached($controller, ['action' => 'varied', 'args' => ['id' => '8']]);

    expect($controller->calls)->toBe(2)
      ->and($other->getBody())->toBe(['count' => 2]);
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
      ->and($this->storage->transients)->toBe([]);
  });
});

describe('guests', function (): void {
  it('never caches a reply for a guest when the action has no varyBy', function (): void {
    Functions\when('get_current_user_id')->justReturn(0);
    $controller = new CacheHandlerController();

    invokeCached($controller, ['action' => 'build']);
    $second = invokeCached($controller, ['action' => 'build']);

    expect($controller->calls)->toBe(2)
      ->and($second->getBody())->toBe(['count' => 2])
      ->and($this->storage->transients)->toBe([]);
  });

  it('shares one reply between guests when the action opts in', function (): void {
    Functions\when('get_current_user_id')->justReturn(0);
    $controller = new CacheHandlerController();

    invokeCached($controller, ['action' => 'sharedByGuests']);
    $second = invokeCached($controller, ['action' => 'sharedByGuests']);

    expect($controller->calls)->toBe(1)
      ->and($second->getBody())->toBe(['count' => 1]);
  });

  it('keeps the reply shared by guests away from logged-in users', function (): void {
    $controller = new CacheHandlerController();

    Functions\when('get_current_user_id')->justReturn(0);
    invokeCached($controller, ['action' => 'sharedByGuests']);
    Functions\when('get_current_user_id')->justReturn(5);
    $member = invokeCached($controller, ['action' => 'sharedByGuests']);

    expect($controller->calls)->toBe(2)
      ->and($member->getBody())->toBe(['count' => 2]);
  });

  it('still caches a reply for guests by its varyBy args', function (): void {
    Functions\when('get_current_user_id')->justReturn(0);
    $controller = new CacheHandlerController();

    invokeCached($controller, ['action' => 'varied', 'args' => ['id' => '7']]);
    invokeCached($controller, ['action' => 'varied', 'args' => ['id' => '7']]);

    expect($controller->calls)->toBe(1);
  });
});

describe('cache key', function (): void {
  it('keeps an array arg and an empty string apart', function (): void {
    $controller = new CacheHandlerController();

    invokeCached($controller, ['action' => 'varied', 'args' => ['id' => [1]]]);
    invokeCached($controller, ['action' => 'varied', 'args' => ['id' => '']]);

    expect($controller->calls)->toBe(2);
  });

  it('keeps args apart when a separator moves from one to the next', function (): void {
    $controller = new CacheHandlerController();

    invokeCached($controller, ['action' => 'pair', 'args' => ['a' => 'a:b', 'b' => 'c']]);
    invokeCached($controller, ['action' => 'pair', 'args' => ['a' => 'a', 'b' => 'b:c']]);

    expect($controller->calls)->toBe(2);
  });

  it('runs the action uncached when an arg cannot be written as JSON', function (): void {
    $controller = new CacheHandlerController();

    invokeCached($controller, ['action' => 'varied', 'args' => ['id' => "\xB1\x31"]]);
    $reply = invokeCached($controller, ['action' => 'varied', 'args' => ['id' => "\xB1\x31"]]);

    expect($reply->getBody())->toBe(['count' => 2])
      ->and($this->storage->transients)->toBe([]);
  });
});

describe('what is stored', function (): void {
  it('does not keep a reply that is not a 2xx', function (int $status): void {
    $controller = new CacheHandlerController();

    invokeCached($controller, ['action' => 'status', 'args' => ['id' => 1, 'status' => $status]]);
    $reply = invokeCached($controller, ['action' => 'status', 'args' => ['id' => 1, 'status' => 200]]);

    expect($reply->toArray()['status'])->toBe(200)
      ->and($controller->calls)->toBe(2);
  })->with([301, 400, 404, 500, 503]);

  it('keeps a 2xx reply', function (int $status): void {
    $controller = new CacheHandlerController();

    invokeCached($controller, ['action' => 'status', 'args' => ['id' => 1, 'status' => $status]]);
    $reply = invokeCached($controller, ['action' => 'status', 'args' => ['id' => 1, 'status' => 500]]);

    expect($reply->toArray()['status'])->toBe($status)
      ->and($controller->calls)->toBe(1);
  })->with([200, 201, 204]);
});

describe('cookies', function (): void {
  it('sends Set-Cookie to the visitor the action ran for, never to the one it is replayed to', function (string $header): void {
    $controller = new CacheHandlerController();

    $live = invokeCached($controller, ['action' => 'cookie', 'args' => ['id' => 1, 'header' => $header]]);
    $replayed = invokeCached($controller, ['action' => 'cookie', 'args' => ['id' => 1, 'header' => $header]]);

    expect($live->getHeaders())->toBe([$header => 'sid=1; HttpOnly', 'X-Kept' => 'yes'])
      ->and($controller->calls)->toBe(1)
      ->and($replayed->getHeaders())->toBe(['X-Kept' => 'yes']);
  })->with(['Set-Cookie', 'set-cookie', 'SET-COOKIE']);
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

  it('replays a reply cached by an earlier request', function (bool $objectCache): void {
    $storage = FakeWpCacheStorage::install($objectCache);
    $controller = new CacheHandlerController();

    invokeCached($controller, ['action' => 'build']);
    Singleton::flushInstances();
    $reply = invokeCached($controller, ['action' => 'build']);

    expect($reply->getBody())->toBe(['count' => 1])
      ->and($controller->calls)->toBe(1)
      ->and($objectCache ? $storage->transients : $storage->objects)->toBe([]);
  })->with(['transients' => false, 'object cache' => true]);

  it('never replays the cached reply of another user', function (): void {
    $controller = new CacheHandlerController();

    Functions\when('get_current_user_id')->justReturn(1);
    invokeCached($controller, ['action' => 'build']);
    Functions\when('get_current_user_id')->justReturn(2);
    invokeCached($controller, ['action' => 'build']);

    expect($controller->calls)->toBe(2);
  });

  it('runs the action rather than replay a stored reply that is not a 2xx', function (): void {
    $controller = new CacheHandlerController();

    $key = 'fern:action:cache:' . CacheHandlerController::class . ':build:user:5';
    Cache::set($key, (new Reply(404, ['from' => 'cache']))->hijack()->toArray());

    $reply = invokeCached($controller, ['action' => 'build']);

    expect($reply->toArray()['status'])->toBe(200)
      ->and($controller->calls)->toBe(1);
  });

  it('drops Set-Cookie from a stored reply before replaying it', function (): void {
    $controller = new CacheHandlerController();

    $key = 'fern:action:cache:' . CacheHandlerController::class . ':build:user:5';
    Cache::set($key, (new Reply(200, ['from' => 'cache'], null, ['Set-Cookie' => 'sid=1', 'X-Kept' => 'yes']))->hijack()->toArray());

    $reply = invokeCached($controller, ['action' => 'build']);

    expect($reply->getBody())->toBe(['from' => 'cache'])
      ->and($reply->getHeaders())->toBe(['X-Kept' => 'yes']);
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
