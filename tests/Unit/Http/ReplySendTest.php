<?php declare(strict_types=1);

namespace Fern\Core\Services\HTTP {
  /*
   * Records the header lines Reply emits, which headers_list() cannot report on
   * the CLI, then hands them to the real header() unchanged.
   */
  if (!function_exists('Fern\\Core\\Services\\HTTP\\header')) {
    function header(string $header, bool $replace = true, int $responseCode = 0): void {
      $GLOBALS['__fern_sent_headers'][] = $header;
      \header($header, $replace, $responseCode);
    }
  }
}

namespace {

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Fern\Core\Errors\ReplyParsingError;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Testing\FernTest;
use Fern\Core\Testing\TestRequest;

/**
 * Reply subclass whose terminate() seam throws instead of exiting, and whose finishRequest() seam records the call
 * instead of closing the connection, so send() and redirect() can be exercised in-process.
 */
final class TerminatingReply extends Reply {
  public bool $finished = false;

  protected function terminate(): never {
    throw new RuntimeException('terminated');
  }

  protected function finishRequest(): void {
    $this->finished = true;
  }

  protected function outputBufferFloor(): int {
    return ob_get_level();
  }
}

/**
 * TerminatingReply that keeps the output buffers below a given level, as the test runner owns them.
 */
final class FlooredReply extends Reply {
  public function __construct(mixed $body, private int $floor) {
    parent::__construct(200, $body);
  }

  protected function outputBufferFloor(): int {
    return $this->floor;
  }

  protected function terminate(): never {
    throw new RuntimeException('terminated');
  }

  protected function finishRequest(): void {}
}

/**
 * Makes the current request an action request or a page request.
 */
function bindRequest(bool $isAction): void {
  FernTest::setCurrentRequest($isAction ? TestRequest::action('save') : TestRequest::page());
}

/**
 * @return array{output: string, terminated: bool}
 */
function captureSend(Reply $reply): array {
  $terminated = false;
  $baseLevel = ob_get_level();
  ob_start();

  try {
    $reply->send();
  } catch (RuntimeException $e) {
    $terminated = $e->getMessage() === 'terminated';
  }

  $output = ob_get_level() > $baseLevel ? ob_get_clean() : '';

  while (ob_get_level() < $baseLevel) {
    ob_start();
  }

  return ['output' => $output === false ? '' : $output, 'terminated' => $terminated];
}

beforeEach(function (): void {
  Functions\when('get_option')->justReturn('UTF-8');
  Functions\when('status_header')->justReturn();
});

describe('send', function (): void {
  it('sets the status through status_header so the status line WordPress already set is replaced', function (): void {
    bindRequest(false);
    $sent = null;
    Functions\when('status_header')->alias(static function (int $code) use (&$sent): void {
      $sent = $code;
    });

    captureSend(new TerminatingReply(404, '<p>Not found</p>', 'text/html'));

    expect($sent)->toBe(404);
  });

  it('echoes the JSON-encoded content for an array body', function (): void {
    bindRequest(false);
    $reply = new TerminatingReply(200, ['ok' => true]);

    $result = captureSend($reply);

    expect($result['output'])->toBe('{"ok":true}')
      ->and($result['terminated'])->toBeTrue();
  });

  it('throws ReplyParsingError when an application/json reply has a non-array body', function (): void {
    bindRequest(false);
    $reply = new TerminatingReply(200, 'not-an-array', 'application/json');

    ob_start();
    $threw = false;

    try {
      $reply->send();
    } catch (ReplyParsingError) {
      $threw = true;
    }

    ob_get_clean();

    expect($threw)->toBeTrue();
  });

  it('JSON-encodes an array body whose JSON content type carries parameters or a suffix', function (string $type): void {
    bindRequest(false);

    $result = captureSend(new TerminatingReply(200, ['ok' => true], $type));

    expect($result['output'])->toBe('{"ok":true}');
  })->with(['application/json; charset=utf-8', 'application/problem+json', 'application/vnd.api+json']);

  it('does not repeat the charset the content type already carries', function (): void {
    bindRequest(false);
    $GLOBALS['__fern_sent_headers'] = [];

    captureSend(new TerminatingReply(200, ['ok' => true], 'application/json; charset=utf-8'));

    expect($GLOBALS['__fern_sent_headers'])->toContain('Content-Type: application/json; charset=utf-8')
      ->and($GLOBALS['__fern_sent_headers'])->not->toContain('Content-Type: application/json; charset=utf-8; charset=UTF-8');
  });

  it('echoes the string body for a text/html reply', function (): void {
    bindRequest(false);
    $reply = new TerminatingReply(200, '<p>hi</p>', 'text/html');

    $result = captureSend($reply);

    expect($result['output'])->toBe('<p>hi</p>')
      ->and($result['terminated'])->toBeTrue();
  });

  it('sets the X-FERN-ACTION-REPLY header when the request is an action', function (): void {
    bindRequest(true);
    $reply = new TerminatingReply(200, ['ok' => true]);

    $result = captureSend($reply);

    expect($reply->getHeader('X-FERN-ACTION-REPLY'))->toBeTrue()
      ->and($result['terminated'])->toBeTrue();
  });

  it('sends an action reply body, dropping only the output buffered before it', function (): void {
    bindRequest(true);
    $baseLevel = ob_get_level();
    ob_start();
    $reply = new FlooredReply(['ok' => true], $baseLevel + 1);
    ob_start();
    echo 'stray notice';

    try {
      $reply->send();
    } catch (RuntimeException) {
    }

    $output = ob_get_level() > $baseLevel ? (string) ob_get_clean() : '';

    expect($output)->toBe('{"ok":true}');
  });

  it('does not set the action header for a regular request', function (): void {
    bindRequest(false);
    $reply = new TerminatingReply(200, ['ok' => true]);

    captureSend($reply);

    expect($reply->hasHeader('X-FERN-ACTION-REPLY'))->toBeFalse();
  });

  it('emits chunk sizes on the chunked transfer path', function (): void {
    bindRequest(false);
    $reply = new TerminatingReply(200, 'hello', 'text/html');
    $reply->setHeader('Transfer-Encoding', 'chunked');

    $result = captureSend($reply);

    expect($result['output'])->toBe("5\r\nhello\r\n")
      ->and($result['terminated'])->toBeTrue();
  });

  it('emits the chunked body, closing chunk and trailers when trailers are present', function (): void {
    bindRequest(false);
    $reply = new TerminatingReply(200, 'hi', 'text/html');
    $reply->addTrailer('X-Sum', 'abc');

    $result = captureSend($reply);

    expect($result['output'])->toBe("2\r\nhi\r\n0\r\nX-Sum: abc\r\n\r\n")
      ->and($result['terminated'])->toBeTrue();
  });

  it('is a no-op when the reply is hijacked', function (): void {
    bindRequest(false);
    $reply = new TerminatingReply(200, ['ok' => true]);
    $reply->hijack();

    $result = captureSend($reply);

    expect($result['output'])->toBe('')
      ->and($reply->finished)->toBeFalse()
      ->and($result['terminated'])->toBeFalse();
  });

  it('keeps the connection of a page open through the shutdown hooks by default', function (): void {
    bindRequest(false);
    $reply = new TerminatingReply(200, '<p>hi</p>', 'text/html');
    Filters\expectApplied('fern:core:reply:finish_request')->once()->with(false, $reply);

    $result = captureSend($reply);

    expect($reply->finished)->toBeFalse()
      ->and($result['terminated'])->toBeTrue();
  });

  it('keeps the connection of an action reply open through the shutdown hooks, even when the site opts in', function (): void {
    bindRequest(true);
    $reply = new TerminatingReply(200, ['ok' => true]);
    Filters\expectApplied('fern:core:reply:finish_request')->zeroOrMoreTimes()->andReturn(true);

    $result = captureSend($reply);

    expect($reply->finished)->toBeFalse()
      ->and($result['terminated'])->toBeTrue();
  });

  it('overrides the body with the data passed to send()', function (): void {
    bindRequest(false);
    $reply = new TerminatingReply(200, '<p>old</p>', 'text/html');

    $terminated = false;
    ob_start();

    try {
      $reply->send('<p>new</p>');
    } catch (RuntimeException $e) {
      $terminated = $e->getMessage() === 'terminated';
    }

    $output = ob_get_clean();

    expect($output)->toBe('<p>new</p>')
      ->and($terminated)->toBeTrue()
      ->and($reply->getBody())->toBe('<p>new</p>');
  });

  it('coerces an empty-string json body to an empty array before sending', function (): void {
    bindRequest(false);
    $reply = new TerminatingReply(200, '', 'application/json');

    $result = captureSend($reply);

    expect($result['output'])->toBe('[]')
      ->and($result['terminated'])->toBeTrue()
      ->and($reply->getBody())->toBe([]);
  });

  it('hands a page to the client after has_been_sent, before the shutdown hooks, when the site opts in', function (): void {
    bindRequest(false);
    $reply = new TerminatingReply(200, '<p>hi</p>');
    Filters\expectApplied('fern:core:reply:finish_request')->once()->with(false, $reply)->andReturn(true);
    $finishedWhenSent = null;
    Actions\expectDone('fern:core:reply:has_been_sent')->once()->whenHappen(static function () use ($reply, &$finishedWhenSent): void {
      $finishedWhenSent = $reply->finished;
    });

    $result = captureSend($reply);

    expect($finishedWhenSent)->toBeFalse()
      ->and($reply->finished)->toBeTrue()
      ->and($result['terminated'])->toBeTrue();
  });
});

describe('applyTrailers', function (): void {
  it('rejects trailers when the transfer encoding is not chunked', function (): void {
    $reply = new Reply(200, 'body', 'text/html');
    $reply->addTrailer('X-Sum', 'abc');
    $reply->setHeader('Transfer-Encoding', 'identity');

    $method = new ReflectionMethod(Reply::class, 'applyTrailers');

    expect(static function () use ($method, $reply): void {
      $method->invoke($reply);
    })->toThrow(RuntimeException::class, 'Trailers can only be sent with chunked Transfer-Encoding');
  });
});

describe('redirect', function (): void {
  it('calls wp_safe_redirect then terminates, after the shutdown hooks even when the site opts in to finish early', function (): void {
    bindRequest(false);
    $reply = new TerminatingReply(302, '', 'text/html');
    Filters\expectApplied('fern:core:reply:finish_request')->zeroOrMoreTimes()->andReturn(true);
    Functions\expect('wp_safe_redirect')->once()->with('/target', 302)->andReturn(true);

    $terminated = false;

    try {
      $reply->redirect('/target');
    } catch (RuntimeException $e) {
      $terminated = $e->getMessage() === 'terminated';
    }

    expect($reply->finished)->toBeFalse()
      ->and($terminated)->toBeTrue();
  });

  it('redirects with a 302 when the reply keeps its default 200 status', function (): void {
    bindRequest(false);
    Functions\expect('wp_safe_redirect')->once()->with('/target', 302)->andReturn(true);

    try {
      (new TerminatingReply())->redirect('/target');
    } catch (RuntimeException) {
    }
  });

  it('keeps an explicit redirection status', function (): void {
    bindRequest(false);
    Functions\expect('wp_safe_redirect')->once()->with('/moved', 301)->andReturn(true);

    try {
      (new TerminatingReply(301))->redirect('/moved');
    } catch (RuntimeException) {
    }
  });

  it('is a no-op when the reply is hijacked', function (): void {
    bindRequest(false);
    Functions\when('wp_safe_redirect')->justReturn(true);

    $reply = new TerminatingReply(302, '', 'text/html');
    $reply->hijack();
    $terminated = false;

    try {
      $reply->redirect('/target');
    } catch (RuntimeException $e) {
      $terminated = $e->getMessage() === 'terminated';
    }

    expect($terminated)->toBeFalse()
      ->and($reply->finished)->toBeFalse();
  });
});

}
