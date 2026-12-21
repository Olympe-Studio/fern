<?php declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| The example of docs/humans/testing.md, as a theme would write it
|--------------------------------------------------------------------------
|
| A controller of the theme (App/Controllers/NewsletterController.php) and its
| test (tests/NewsletterControllerTest.php), run with Pest and Brain Monkey.
| Keep both in step with the documentation page.
|
*/

namespace App\Controllers {
  use Fern\Core\Factory\Singleton;
  use Fern\Core\Services\Actions\Attributes\Action;
  use Fern\Core\Services\Actions\Attributes\Nonce;
  use Fern\Core\Services\Controller\Controller;
  use Fern\Core\Services\HTTP\Reply;
  use Fern\Core\Services\HTTP\Request;
  use Fern\Core\Services\Views\Views;

  class NewsletterController extends Singleton implements Controller {
    public static string $handle = 'newsletter';

    public function handle(Request $request): Reply {
      return new Reply(200, Views::render('Newsletter', ['title' => 'Our newsletter']));
    }

    #[Action]
    #[Nonce('newsletter')]
    public function subscribe(Request $request): Reply {
      $email = $request->getAction()->get('email');

      if (!is_string($email) || !is_email($email)) {
        return new Reply(422, ['error' => 'invalid_email']);
      }

      return new Reply(200, ['subscribed' => $email]);
    }
  }
}

namespace {
  use App\Controllers\NewsletterController;
  use Brain\Monkey\Functions;
  use Fern\Core\Testing\FernTest;
  use Fern\Core\Testing\TestRequest;

  beforeEach(function (): void {
    FernTest::reset();
    Functions\when('wp_verify_nonce')->alias(fn (string $nonce, string $action): int|false => $nonce === 'valid-nonce' && $action === 'newsletter' ? 1 : false);
    Functions\when('is_email')->alias(fn (string $email): string|false => str_contains($email, '@') ? $email : false);
  });

  it('subscribes an email', function (): void {
    $reply = FernTest::callAction(NewsletterController::class, TestRequest::action('subscribe', ['email' => 'ada@example.com'], 'valid-nonce'));

    expect($reply?->getStatus())->toBe(200)
      ->and($reply?->getContentType())->toBe('application/json')
      ->and($reply?->getBody())->toBe(['subscribed' => 'ada@example.com']);
  });

  it('answers 422 to an invalid email', function (): void {
    $reply = FernTest::callAction(NewsletterController::class, TestRequest::action('subscribe', ['email' => 'ada'], 'valid-nonce'));

    expect($reply?->getStatus())->toBe(422)
      ->and($reply?->getBody())->toBe(['error' => 'invalid_email']);
  });

  it('refuses a call without the nonce', function (): void {
    $reply = FernTest::callAction(NewsletterController::class, TestRequest::action('subscribe', ['email' => 'ada@example.com']));

    expect($reply?->getStatus())->toBe(403);
  });

  it('renders the page with the Newsletter view', function (): void {
    $views = FernTest::fakeViews();

    $reply = FernTest::render(NewsletterController::class, TestRequest::page('/newsletter/'));

    expect($reply->getStatus())->toBe(200)
      ->and($views->renders[0]['template'])->toBe('Newsletter')
      ->and($views->renders[0]['data']['title'])->toBe('Our newsletter');
  });
}
