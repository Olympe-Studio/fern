<?php declare(strict_types=1);

use Brain\Monkey\Functions;
use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Actions\Action as RequestAction;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Testing\FernTest;
use Fern\Core\Testing\TestRequest;

final class FernTestNewsletterController extends Singleton implements Controller {
  public static string $handle = 'newsletter';

  /** @var list<string> The actions that ran */
  public array $ran = [];

  public function handle(Request $request): Reply {
    return new Reply(200, 'newsletter');
  }

  #[Action]
  public function count(Request $request): Reply {
    $this->ran[] = 'count';
    $emails = $request->getAction()->get('emails', []);

    return new Reply(200, ['count' => is_array($emails) ? count($emails) : 0], null, ['Cache-Control' => 'no-store']);
  }

  #[Action]
  #[Nonce('subscribe')]
  public function subscribe(Request $request): Reply {
    $this->ran[] = 'subscribe';

    return new Reply(201, ['subscribed' => $request->getAction()->get('email')]);
  }

  #[Action]
  #[RequireCapabilities(['manage_options'])]
  public function purge(Request $request): Reply {
    $this->ran[] = 'purge';

    return new Reply(200, ['purged' => true]);
  }

  public function helper(Request $request): Reply {
    $this->ran[] = 'helper';

    return new Reply(200, 'helper');
  }
}

describe('current request', function (): void {
  it('makes a test request the current one, and its action the current action', function (): void {
    $request = TestRequest::action('current');

    FernTest::setCurrentRequest($request);

    expect(Request::getCurrent())->toBe($request)
      ->and(RequestAction::getCurrent())->toBe($request->getAction());
  });

  it('reads the action of the request it is asked, not of the current request', function (): void {
    FernTest::setCurrentRequest(TestRequest::action('current'));

    expect(TestRequest::action('tested')->getAction()->getName())->toBe('tested');
  });
});

describe('callAction', function (): void {
  it('runs an action and returns its reply, without sending it', function (): void {
    $reply = FernTest::callAction(FernTestNewsletterController::class, TestRequest::action('count', ['emails' => ['a@b.test', 'c@d.test']]));

    expect($reply?->getStatus())->toBe(200)
      ->and($reply?->getBody())->toBe(['count' => 2])
      ->and($reply?->getHeader('Cache-Control'))->toBe('no-store');
  });
});

describe('callAction refusals', function (): void {
  beforeEach(function (): void {
    Functions\when('wp_verify_nonce')->alias(fn (string $nonce, string $action): int|false => $nonce === 'valid' && $action === 'subscribe' ? 1 : false);
  });

  it('refuses an action whose nonce is missing, without running it', function (): void {
    $reply = FernTest::callAction(FernTestNewsletterController::class, TestRequest::action('subscribe', ['email' => 'a@b.test']));

    expect($reply?->getStatus())->toBe(403)
      ->and($reply?->getBody())->toBe('Forbidden')
      ->and(FernTestNewsletterController::getInstance()->ran)->toBe([]);
  });

  it('runs an action whose nonce is valid', function (): void {
    $reply = FernTest::callAction(FernTestNewsletterController::class, TestRequest::action('subscribe', ['email' => 'a@b.test'], 'valid'));

    expect($reply?->getStatus())->toBe(201)
      ->and($reply?->getBody())->toBe(['subscribed' => 'a@b.test']);
  });

  it('refuses an action to a user without the capability', function (): void {
    Functions\when('current_user_can')->justReturn(false);

    $reply = FernTest::callAction(FernTestNewsletterController::class, TestRequest::action('purge'));

    expect($reply?->getStatus())->toBe(403)
      ->and(FernTestNewsletterController::getInstance()->ran)->toBe([]);
  });

  it('answers 404 to a public method without #[Action], without running it', function (): void {
    $reply = FernTest::callAction(FernTestNewsletterController::class, TestRequest::action('helper'));

    expect($reply?->getStatus())->toBe(404)
      ->and($reply?->getBody())->toBe('Not Found')
      ->and(FernTestNewsletterController::getInstance()->ran)->toBe([]);
  });

  it('answers 400 to a request that names no action', function (): void {
    $reply = FernTest::callAction(FernTestNewsletterController::class, new TestRequest('POST', '/', ['X-Fern-Action' => '']));

    expect($reply?->getStatus())->toBe(400);
  });
});

describe('render', function (): void {
  it('calls the handle() of a page controller with the request, made the current one', function (): void {
    $request = TestRequest::page('/newsletter/?page=2', 12);

    $reply = FernTest::render(FernTestNewsletterController::class, $request);

    expect($reply->getStatus())->toBe(200)
      ->and($reply->getBody())->toBe('newsletter')
      ->and(Request::getCurrent())->toBe($request)
      ->and($request->getUrlParam('page'))->toBe('2')
      ->and($request->getCurrentId())->toBe(12);
  });
});

describe('fakeViews', function (): void {
  it('records each render, with the context merged in, and returns the same HTML', function (): void {
    \Fern\Core\Context::set(['site' => 'Fern']);
    $views = FernTest::fakeViews('<main></main>');

    $html = \Fern\Core\Services\Views\Views::render('Newsletter', ['title' => 'News']);

    expect($html)->toBe('<main></main>')
      ->and($views->renders)->toBe([
        ['template' => 'Newsletter', 'data' => ['title' => 'News', 'ctx' => ['site' => 'Fern']], 'block' => false],
      ]);
  });
});

describe('reset', function (): void {
  it('forgets the current request and the fake views, and keeps the config', function (): void {
    \Fern\Core\Config::getInstance()->setConfig(['root' => '/theme']);
    $request = TestRequest::page();
    FernTest::setCurrentRequest($request);
    FernTest::fakeViews();

    FernTest::reset();

    expect((new ReflectionProperty(Singleton::class, '_instances'))->getValue())->not->toHaveKey(Request::class)
      ->and((new ReflectionProperty(\Fern\Core\Services\Views\Views::class, 'engine'))->getValue())->toBeNull()
      ->and(\Fern\Core\Config::get('root'))->toBe('/theme');
  });
});
