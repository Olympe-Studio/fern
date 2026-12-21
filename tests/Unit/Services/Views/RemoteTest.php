<?php declare(strict_types=1);

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Fern\Core\Services\Views\Engines\Remote;

/*
 * The encode-failure branch of Remote::render is reached by forcing
 * JSON::encode to return false. The Fern\Core\Utils\json_encode pass-through
 * shim (tests/fern-utils-shims.php) honours the toggle set below.
 */
beforeEach(function (): void {
  Functions\when('wp_remote_retrieve_response_code')->justReturn(200);
});

afterEach(function (): void {
  unset($GLOBALS['__fern_force_json_encode_false']);
});

function makeRemote(array $overrides = []): Remote {
  return new Remote([
    'protocol' => 'https',
    'host' => 'render.example.com',
    'port' => 3000,
    ...$overrides,
  ]);
}

describe('construction / validation', function (): void {
  it('throws when the protocol is missing', function (): void {
    expect(fn (): Remote => new Remote(['host' => 'h', 'port' => 1]))
        ->toThrow(InvalidArgumentException::class, 'Invalid configuration for remote rendering engine');
  });

  it('throws when the host is missing', function (): void {
    expect(fn (): Remote => new Remote(['protocol' => 'http', 'port' => 1]))
        ->toThrow(InvalidArgumentException::class, 'Invalid configuration for remote rendering engine');
  });

  it('throws when the port is missing', function (): void {
    expect(fn (): Remote => new Remote(['protocol' => 'http', 'host' => 'h']))
        ->toThrow(InvalidArgumentException::class, 'Invalid configuration for remote rendering engine');
  });

  it('boot is a no-op', function (): void {
    $engine = makeRemote();

    $engine->boot();

    expect(true)->toBeTrue();
  });
});

describe('render success', function (): void {
  it('posts to the composed url and returns the response body', function (): void {
    Functions\expect('wp_remote_post')
        ->once()
        ->with('https://render.example.com:3000/home', Mockery::on(static fn (array $args): bool => $args['body'] === '{"ctx":{"a":1}}'
            && $args['timeout'] === 2.5
            && $args['headers'] === ['Content-Type' => 'application/json']
            && $args['sslverify'] === false))
        ->andReturn(['body' => '<html>ok</html>']);

    Functions\expect('wp_remote_retrieve_body')
        ->once()
        ->with(['body' => '<html>ok</html>'])
        ->andReturn('<html>ok</html>');

    $engine = makeRemote();

    expect($engine->render('home', ['ctx' => ['a' => 1]]))->toBe('<html>ok</html>');
  });

  it('honours the sslverify config flag', function (): void {
    Functions\expect('wp_remote_post')
        ->once()
        ->with(Mockery::any(), Mockery::on(static fn (array $args): bool => $args['sslverify'] === true))
        ->andReturn(['k' => 'v']);

    Functions\when('wp_remote_retrieve_body')->justReturn('body');

    $engine = makeRemote(['sslverify' => true]);

    expect($engine->render('page', []))->toBe('body');
  });

  it('applies the timeout and headers filters', function (): void {
    Filters\expectApplied('fern:core:views:engines:remote_timeout')
        ->once()
        ->andReturn(7.0);

    Filters\expectApplied('fern:core:views:engines:remote_headers')
        ->once()
        ->andReturn(['X-Custom' => 'yes']);

    Functions\expect('wp_remote_post')
        ->once()
        ->with(Mockery::any(), Mockery::on(static fn (array $args): bool => $args['timeout'] === 7.0 && $args['headers'] === ['X-Custom' => 'yes']))
        ->andReturn(['ok' => true]);

    Functions\when('wp_remote_retrieve_body')->justReturn('out');

    $engine = makeRemote();

    expect($engine->render('home', []))->toBe('out');
  });

  it('falls back to empty headers when the headers filter returns a non-array', function (): void {
    Filters\expectApplied('fern:core:views:engines:remote_headers')
        ->once()
        ->andReturn('not-an-array');

    Functions\expect('wp_remote_post')
        ->once()
        ->with(Mockery::any(), Mockery::on(static fn (array $args): bool => $args['headers'] === []))
        ->andReturn([]);

    Functions\when('wp_remote_retrieve_body')->justReturn('ok');

    $engine = makeRemote();

    expect($engine->render('home', []))->toBe('ok');
  });

  it('delegates renderBlock to render', function (): void {
    Functions\expect('wp_remote_post')
        ->once()
        ->with('https://render.example.com:3000/my-block', Mockery::any())
        ->andReturn(['x' => 1]);

    Functions\when('wp_remote_retrieve_body')->justReturn('block-out');

    $engine = makeRemote();

    expect($engine->renderBlock('my-block', ['d' => 1]))->toBe('block-out');
  });

  it('accepts nested names made of letters, digits, dashes and underscores', function (): void {
    Functions\expect('wp_remote_post')->once()->with('https://render.example.com:3000/blocks/Hero-v2_b', Mockery::any())->andReturn([]);
    Functions\when('wp_remote_retrieve_body')->justReturn('ok');

    expect(makeRemote()->render('blocks/Hero-v2_b', []))->toBe('ok');
  });
});

describe('render failure', function (): void {
  it('refuses a template name that is not a simple name, without calling the server', function (string $template): void {
    Functions\expect('wp_remote_post')->never();

    $engine = makeRemote();

    expect(fn (): string => $engine->render($template, []))
        ->toThrow(InvalidArgumentException::class, 'Invalid template name')
        ->and(fn (): string => $engine->renderBlock($template, []))
        ->toThrow(InvalidArgumentException::class, 'Invalid template name');
  })->with([
    'parent folder' => 'blocks/../admin/Settings',
    'leading slash' => '/home',
    'query string' => 'home?preview=1',
    'fragment' => 'home#top',
    'full url' => 'http://other.example.com/home',
    'encoded dot' => 'blocks/%2e%2e/home',
    'trailing newline' => "home\n",
    'empty' => '',
  ]);

  it('throws when the payload cannot be JSON encoded', function (): void {
    $GLOBALS['__fern_force_json_encode_false'] = true;

    Functions\expect('wp_remote_post')->never();
    Functions\expect('wp_remote_retrieve_body')->never();

    $engine = makeRemote();

    expect(fn (): string => $engine->render('home', ['x' => 1]))
        ->toThrow(InvalidArgumentException::class, 'Failed to encode data to JSON');
  });

  it('throws when wp_remote_post returns a WP_Error', function (): void {
    Functions\expect('wp_remote_post')
        ->once()
        ->andReturn(new WP_Error('http_request_failed', 'connection refused'));

    Functions\expect('wp_remote_retrieve_body')->never();

    $engine = makeRemote();

    expect(fn (): string => $engine->render('home', []))
        ->toThrow(InvalidArgumentException::class, 'Failed to fetch template from remote server. Check that the URL is correct. WP Error: connection refused');
  });

  it('throws instead of returning the body when the backend answers outside 2xx', function (int $status, string $body): void {
    Functions\when('wp_remote_post')->justReturn(['response' => ['code' => $status], 'body' => $body]);
    Functions\when('wp_remote_retrieve_response_code')->justReturn($status);
    Functions\when('wp_remote_retrieve_body')->justReturn($body);

    $engine = makeRemote();

    expect(fn (): string => $engine->render('home', []))
        ->toThrow(InvalidArgumentException::class, sprintf('Remote render of "home" failed with HTTP %d', $status));
  })->with([
    'refusal' => [403, 'fern:render-refused'],
    'missing template' => [404, 'Not found'],
    'server error' => [500, 'Internal server error'],
    'bad gateway with an empty body' => [502, ''],
  ]);

  it('throws an InvalidArgumentException when the data cannot be represented in JSON', function (): void {
    Functions\expect('wp_remote_post')->never();

    $engine = makeRemote();

    expect(fn (): string => $engine->render('home', ['price' => NAN]))
        ->toThrow(InvalidArgumentException::class, 'Failed to encode data to JSON');
  });
});

describe('render payload', function (): void {
  it('substitutes a byte-cut UTF-8 string instead of failing the render', function (): void {
    $sent = null;
    Functions\when('wp_remote_post')->alias(function (string $url, array $args) use (&$sent): array {
      $sent = $args['body'];

      return ['response' => ['code' => 200], 'body' => 'ok'];
    });
    Functions\when('wp_remote_retrieve_body')->justReturn('ok');

    $engine = makeRemote();

    expect($engine->render('home', ['excerpt' => substr('crème', 0, 3)]))->toBe('ok')
        ->and($sent)->toBe("{\"excerpt\":\"cr\u{FFFD}\"}");
  });
});
