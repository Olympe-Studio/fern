<?php declare(strict_types=1);

use Fern\Core\Testing\TestRequest;

describe('action requests', function (): void {
  it('builds the POST the browser sends for callAction(), with the nonce in the args', function (): void {
    $request = TestRequest::action('subscribe', ['email' => 'a@b.test'], 'n0nce');

    expect($request->getMethod())->toBe('POST')
      ->and($request->isAction())->toBeTrue()
      ->and($request->getContentType())->toBe('application/json')
      ->and($request->getBody())->toBe(['action' => 'subscribe', 'args' => ['email' => 'a@b.test', '_nonce' => 'n0nce']])
      ->and($request->getAction()->getName())->toBe('subscribe')
      ->and($request->getAction()->get('_nonce'))->toBe('n0nce');
  });
});
