<?php declare(strict_types=1);

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Fern\Core\Config;
use Fern\Core\Factory\Singleton;
use Fern\Core\Fern;
use Fern\Core\Logger\Logger;
use Fern\Core\Services\Views\Engines\Remote;
use Fern\Core\Utils\Cache;
use Tests\Fixtures\FakeWpCacheStorage;
use WpOrg\Requests\Exception as RequestsException;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;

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

  it('warns once a day when it renders in clear HTTP to a host that is not local', function (): void {
    FakeWpCacheStorage::install(true);
    Functions\when('current_time')->justReturn('now');
    $root = sys_get_temp_dir() . '/fern-remote-' . uniqid('', true);
    Config::getInstance()->setConfig(['root' => $root]);

    makeRemote(['protocol' => 'http']);
    makeRemote(['protocol' => 'http']);
    $log = (string) file_get_contents(Logger::getLogFilePath());

    expect(substr_count($log, 'WARNING'))->toBe(1)
      ->and($log)->toContain('http://render.example.com:3000');

    exec('rm -rf ' . escapeshellarg($root));
  });

  it('does not warn about clear HTTP to a local host, nor about HTTPS', function (array $config): void {
    FakeWpCacheStorage::install(true);
    Functions\when('current_time')->justReturn('now');
    $root = sys_get_temp_dir() . '/fern-remote-' . uniqid('', true);
    Config::getInstance()->setConfig(['root' => $root]);

    makeRemote($config);

    expect(Logger::getLogFilePath())->not->toBeFile();

    exec('rm -rf ' . escapeshellarg($root));
  })->with([
    'a Docker service' => [['protocol' => 'http', 'host' => 'bun']],
    'localhost' => [['protocol' => 'http', 'host' => 'localhost']],
    'a .localhost name' => [['protocol' => 'http', 'host' => 'astro.localhost']],
    'a .internal name' => [['protocol' => 'http', 'host' => 'render.internal']],
    'the loopback' => [['protocol' => 'http', 'host' => '127.0.0.1']],
    'a private IPv4' => [['protocol' => 'http', 'host' => '10.0.0.5']],
    'the IPv6 loopback' => [['protocol' => 'http', 'host' => '[::1]']],
    'HTTPS to a public host' => [['protocol' => 'https', 'host' => 'render.example.com']],
  ]);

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
            && $args['sslverify'] === true))
        ->andReturn(['body' => '<html>ok</html>']);

    Functions\expect('wp_remote_retrieve_body')
        ->once()
        ->with(['body' => '<html>ok</html>'])
        ->andReturn('<html>ok</html>');

    $engine = makeRemote();

    expect($engine->render('home', ['ctx' => ['a' => 1]]))->toBe('<html>ok</html>');
  });

  it('skips the certificate check when sslverify is false', function (): void {
    Functions\expect('wp_remote_post')
        ->once()
        ->with(Mockery::any(), Mockery::on(static fn (array $args): bool => $args['sslverify'] === false))
        ->andReturn(['k' => 'v']);

    Functions\when('wp_remote_retrieve_body')->justReturn('body');

    $engine = makeRemote(['sslverify' => false]);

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

  it('renders a block from the same route as a page', function (): void {
    FakeWpCacheStorage::install(true);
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

describe('block cache', function (): void {
  beforeEach(function (): void {
    $this->storage = FakeWpCacheStorage::install(true);
    Functions\when('wp_remote_retrieve_body')->alias(static fn (array $response): string => $response['body']);
  });

  it('renders a block again in a later request without calling the server', function (): void {
    Functions\expect('wp_remote_post')->once()->andReturn(['body' => '<p>block</p>']);
    $data = ['fields' => ['title' => 'Hi'], 'ctx' => ['locale' => 'en']];

    expect(makeRemote()->renderBlock('blocks/Hero', $data))->toBe('<p>block</p>');

    // A later request: only the persistent cache remains.
    Singleton::flushInstances();

    expect(makeRemote()->renderBlock('blocks/Hero', $data))->toBe('<p>block</p>');
  });

  it('asks the server again when the view, the block data, the context or the engine settings change', function (string $template, array $data, array $config, array $headers): void {
    Functions\expect('wp_remote_post')->twice()->andReturn(['body' => '<p>first</p>'], ['body' => '<p>second</p>']);

    expect(makeRemote()->renderBlock('blocks/Hero', ['fields' => ['title' => 'Hi'], 'ctx' => ['locale' => 'en']]))->toBe('<p>first</p>');

    Singleton::flushInstances();

    if ($headers !== []) {
      Filters\expectApplied('fern:core:views:engines:remote_headers')->andReturn($headers);
    }

    expect(makeRemote($config)->renderBlock($template, $data))->toBe('<p>second</p>');
  })->with([
    'view' => ['blocks/Banner', ['fields' => ['title' => 'Hi'], 'ctx' => ['locale' => 'en']], [], []],
    'block data' => ['blocks/Hero', ['fields' => ['title' => 'Bye'], 'ctx' => ['locale' => 'en']], [], []],
    'context' => ['blocks/Hero', ['fields' => ['title' => 'Hi'], 'ctx' => ['locale' => 'fr']], [], []],
    'server' => ['blocks/Hero', ['fields' => ['title' => 'Hi'], 'ctx' => ['locale' => 'en']], ['host' => 'other.example.com'], []],
    'headers' => ['blocks/Hero', ['fields' => ['title' => 'Hi'], 'ctx' => ['locale' => 'en']], [], ['Content-Type' => 'application/json', 'Accept-Language' => 'fr']],
  ]);

  it('keeps a block render for an hour, or for the lifetime the filter returns for its view and data', function (): void {
    Functions\when('wp_remote_post')->justReturn(['body' => '<p>block</p>']);
    $data = ['fields' => ['title' => 'Hi'], 'ctx' => []];

    makeRemote()->renderBlock('blocks/Hero', $data);

    expect(array_column($this->storage->objects['fern-cache'], 'expiration'))->toBe([3600]);

    Filters\expectApplied('fern:core:views:engines:remote_cache_ttl')->once()->with(3600, 'blocks/Banner', $data)->andReturn(120);
    makeRemote()->renderBlock('blocks/Banner', $data);

    expect(array_column($this->storage->objects['fern-cache'], 'expiration'))->toBe([3600, 120]);
  });

  it('keeps no block render on a site without a persistent object cache, unless the lifetime filter asks for it', function (): void {
    $storage = FakeWpCacheStorage::install(false);
    Functions\expect('wp_remote_post')->times(3)->andReturn(['body' => '<p>block</p>']);
    $data = ['ctx' => []];

    makeRemote()->renderBlock('blocks/Hero', $data);
    makeRemote()->renderBlock('blocks/Hero', $data);

    expect($storage->transients)->toBe([]);

    Filters\expectApplied('fern:core:views:engines:remote_cache_ttl')->twice()->with(0, 'blocks/Hero', $data)->andReturn(600);
    makeRemote()->renderBlock('blocks/Hero', $data);
    makeRemote()->renderBlock('blocks/Hero', $data);

    expect(array_column($storage->transients, 'expiration'))->toBe([600]);
  });

  it('does not keep the HTML of the blocks in the memory of the process', function (): void {
    Functions\when('wp_remote_post')->alias(static fn (string $url): array => ['body' => '<p>' . basename($url) . '</p>']);
    $memory = new ReflectionProperty(Cache::class, 'cache');
    $engine = makeRemote();
    $engine->renderBlock('blocks/Warmup', ['ctx' => []]);
    $before = $memory->getValue(Cache::getInstance());

    foreach (['Hero', 'Faq', 'Banner'] as $block) {
      $engine->renderBlock("blocks/{$block}", ['ctx' => []]);
      $engine->renderBlock("blocks/{$block}", ['ctx' => []]);
    }

    expect($memory->getValue(Cache::getInstance()))->toBe($before)
      ->and($this->storage->objects['fern-cache'])->toHaveCount(4);
  });

  it('renders every block when the lifetime filter returns 0', function (): void {
    Filters\expectApplied('fern:core:views:engines:remote_cache_ttl')->twice()->andReturn(0);
    Functions\expect('wp_remote_post')->twice()->andReturn(['body' => '<p>block</p>']);

    makeRemote()->renderBlock('blocks/Hero', ['ctx' => []]);
    makeRemote()->renderBlock('blocks/Hero', ['ctx' => []]);

    expect($this->storage->objects)->toBe([]);
  });

  it('renders every block in development', function (): void {
    (new ReflectionProperty(Fern::class, 'isDev'))->setValue(null, true);
    Functions\expect('wp_remote_post')->twice()->andReturn(['body' => '<p>block</p>']);

    makeRemote()->renderBlock('blocks/Hero', ['ctx' => []]);
    makeRemote()->renderBlock('blocks/Hero', ['ctx' => []]);

    expect($this->storage->objects)->toBe([]);
  });

  it('never keeps a page render', function (): void {
    Functions\expect('wp_remote_post')->twice()->andReturn(['body' => '<html>page</html>']);

    makeRemote()->render('Home', ['ctx' => []]);
    makeRemote()->render('Home', ['ctx' => []]);

    expect($this->storage->objects)->toBe([]);
  });

  it('does not keep an empty block render', function (): void {
    Functions\expect('wp_remote_post')->twice()->andReturn(['body' => " \n"], ['body' => '<p>block</p>']);

    expect(makeRemote()->renderBlock('blocks/Hero', ['ctx' => []]))->toBe(" \n")
      ->and(makeRemote()->renderBlock('blocks/Hero', ['ctx' => []]))->toBe('<p>block</p>');
  });

  it('does not keep a failed block render', function (): void {
    Functions\when('wp_remote_retrieve_response_code')->alias(static fn (array $response): int => $response['response']['code']);
    Functions\expect('wp_remote_post')->twice()->andReturn(
        ['response' => ['code' => 500], 'body' => 'Internal server error'],
        ['response' => ['code' => 200], 'body' => '<p>block</p>'],
    );

    expect(fn (): string => makeRemote()->renderBlock('blocks/Hero', ['ctx' => []]))->toThrow(InvalidArgumentException::class)
      ->and(makeRemote()->renderBlock('blocks/Hero', ['ctx' => []]))->toBe('<p>block</p>');
  });
});

describe('blocks rendered in parallel', function (): void {
  beforeEach(function (): void {
    $this->storage = FakeWpCacheStorage::install(true);
    Requests::$rounds = [];
    Requests::$answer = static fn (array $request): Response => new Response('<p>' . basename($request['url']) . '</p>');
    Functions\when('wp_remote_retrieve_response_code')->alias(static fn (array $response): int => $response['response']['code']);
    Functions\when('wp_remote_retrieve_body')->alias(static fn (array $response): string => $response['body']);
    $this->then = static fn (string $html): string => "[{$html}]";
  });

  it('renders each block right away while parallel renders are off', function (): void {
    Functions\expect('wp_remote_post')->once()->andReturn(['response' => ['code' => 200], 'body' => '<p>Hero</p>']);

    expect(makeRemote()->renderBlockLater('blocks/Hero', ['ctx' => []], $this->then))->toBe('[<p>Hero</p>]')
      ->and(Requests::$rounds)->toBe([]);
  });

  it('sends the waiting blocks in one round and puts their HTML in place of their placeholders', function (): void {
    Filters\expectApplied('fern:core:views:engines:remote_parallel')->andReturn(true);
    Functions\expect('wp_remote_post')->never();
    $engine = makeRemote();

    $content = '<main>' . $engine->renderBlockLater('blocks/Hero', ['ctx' => ['a' => 1]], $this->then)
      . $engine->renderBlockLater('blocks/Faq', ['ctx' => ['a' => 1]], $this->then) . '</main>';

    expect(Requests::$rounds)->toBe([])
      ->and($engine->resolve($content))->toBe('<main>[<p>Hero</p>][<p>Faq</p>]</main>')
      ->and(Requests::$rounds)->toHaveCount(1)
      ->and(array_values(Requests::$rounds[0]['requests']))->toBe([
        ['url' => 'https://render.example.com:3000/blocks/Hero', 'headers' => ['Content-Type' => 'application/json'], 'data' => '{"ctx":{"a":1}}', 'type' => 'POST'],
        ['url' => 'https://render.example.com:3000/blocks/Faq', 'headers' => ['Content-Type' => 'application/json'], 'data' => '{"ctx":{"a":1}}', 'type' => 'POST'],
      ])
      ->and(Requests::$rounds[0]['options']['verify'])->toBeTrue();
  });

  it('does not keep the HTML of the blocks it renders in parallel in the memory of the process', function (): void {
    Filters\expectApplied('fern:core:views:engines:remote_parallel')->andReturn(true);
    $memory = new ReflectionProperty(Cache::class, 'cache');
    $before = $memory->getValue(Cache::getInstance());
    $engine = makeRemote();

    $engine->resolve($engine->renderBlockLater('blocks/Hero', ['ctx' => []], $this->then) . $engine->renderBlockLater('blocks/Faq', ['ctx' => []], $this->then), true);
    $engine->resolve($engine->renderBlockLater('blocks/Hero', ['ctx' => []], $this->then), true);

    expect($memory->getValue(Cache::getInstance()))->toBe($before)
      ->and(Requests::$rounds)->toHaveCount(1);
  });

  it('gives a cached block right away, and keeps the blocks it renders in parallel', function (): void {
    Filters\expectApplied('fern:core:views:engines:remote_parallel')->andReturn(true);
    $engine = makeRemote();
    $engine->resolve($engine->renderBlockLater('blocks/Hero', ['ctx' => []], $this->then));

    // A later request: only the persistent cache remains.
    Singleton::flushInstances();

    expect(makeRemote()->renderBlockLater('blocks/Hero', ['ctx' => []], $this->then))->toBe('[<p>Hero</p>]')
      ->and(Requests::$rounds)->toHaveCount(1);
  });

  it('renders the other blocks when one fails, leaves the failed one empty and logs why', function (): void {
    Functions\when('current_time')->justReturn('now');
    $root = sys_get_temp_dir() . '/fern-remote-' . uniqid('', true);
    Config::getInstance()->setConfig(['root' => $root]);
    Filters\expectApplied('fern:core:views:engines:remote_parallel')->andReturn(true);
    Requests::$answer = static fn (array $request): Response|RequestsException => match (basename($request['url'])) {
      'Down' => new RequestsException('cURL error 7: Failed to connect'),
      'Broken' => new Response('Internal server error', 500),
      default => new Response('<p>' . basename($request['url']) . '</p>'),
    };
    $engine = makeRemote();
    $content = implode('|', array_map(
        fn (string $view): string => $engine->renderBlockLater("blocks/{$view}", ['ctx' => []], $this->then),
        ['Hero', 'Down', 'Broken', 'Faq'],
    ));

    expect($engine->resolve($content))->toBe('[<p>Hero</p>]|||[<p>Faq</p>]')
      ->and((string) file_get_contents(Logger::getLogFilePath()))->toContain('ERROR')->toContain('blocks/Down')
      ->toContain('Failed to connect')->toContain('blocks/Broken')->toContain('HTTP 500');

    exec('rm -rf ' . escapeshellarg($root));
  });

  it('gives all the rounds of a page one deadline, the remote timeout counted from the first round', function (): void {
    Functions\when('current_time')->justReturn('now');
    $root = sys_get_temp_dir() . '/fern-remote-' . uniqid('', true);
    Config::getInstance()->setConfig(['root' => $root]);
    Filters\expectApplied('fern:core:views:engines:remote_parallel')->andReturn(true);
    Filters\expectApplied('fern:core:views:engines:remote_timeout')->andReturn(0.4);
    Requests::$answer = static function (array $request): Response {
      usleep(100_000);

      return new Response('<p>' . basename($request['url']) . '</p>');
    };
    $engine = makeRemote();

    $engine->resolve($engine->renderBlockLater('blocks/Hero', ['ctx' => []], $this->then));
    $engine->resolve($engine->renderBlockLater('blocks/Faq', ['ctx' => []], $this->then));
    usleep(300_000);
    $late = $engine->renderBlockLater('blocks/Late', ['ctx' => []], $this->then);

    expect($engine->resolve($late))->toBe('')
      ->and(Requests::$rounds)->toHaveCount(2)
      ->and(Requests::$rounds[0]['options']['timeout'])->toBeGreaterThan(0.39)->toBeLessThan(0.401)
      ->and(Requests::$rounds[0]['options']['connect_timeout'])->toBe(Requests::$rounds[0]['options']['timeout'])
      ->and(Requests::$rounds[1]['options']['timeout'])->toBeGreaterThan(0.0)->toBeLessThan(0.31)
      ->and((string) file_get_contents(Logger::getLogFilePath()))->toContain('blocks/Late');

    exec('rm -rf ' . escapeshellarg($root));
  });

  it('lets the WordPress HTTP hooks answer for a request and see each answer, as wp_remote_post() does', function (): void {
    Filters\expectApplied('fern:core:views:engines:remote_parallel')->andReturn(true);
    Filters\expectApplied('pre_http_request')->twice()->andReturnUsing(
        static fn (mixed $pre, array $args, string $url): mixed => str_ends_with($url, '/Cached')
          ? ['response' => ['code' => 200], 'body' => '<p>from a plugin</p>']
          : $pre,
    );
    Actions\expectDone('http_api_debug')->once()->with(
        Mockery::type('array'),
        'response',
        Requests::class,
        Mockery::on(static fn (array $args): bool => $args['method'] === 'POST' && $args['body'] === '{"ctx":[]}' && $args['headers'] === ['Content-Type' => 'application/json']),
        'https://render.example.com:3000/blocks/Hero',
    );
    Filters\expectApplied('http_response')->once()->andReturnUsing(
        static fn (array $response): array => [...$response, 'body' => $response['body'] . '<!-- seen -->'],
    );
    $engine = makeRemote();

    $content = $engine->renderBlockLater('blocks/Hero', ['ctx' => []], $this->then) . $engine->renderBlockLater('blocks/Cached', ['ctx' => []], $this->then);

    expect($engine->resolve($content))->toBe('[<p>Hero</p><!-- seen -->][<p>from a plugin</p>]')
      ->and(Requests::$rounds[0]['requests'])->toHaveCount(1);
  });

  it('sends the HTML of a waiting block, not its placeholder, inside the data of another block', function (): void {
    Filters\expectApplied('fern:core:views:engines:remote_parallel')->andReturn(true);
    $engine = makeRemote();
    $inner = $engine->renderBlockLater('blocks/Hero', ['ctx' => []], $this->then);

    $outer = $engine->renderBlockLater('blocks/Section', ['inner' => "<div>{$inner}</div>", 'ctx' => []], $this->then);

    expect($engine->resolve($outer))->toBe('[<p>Section</p>]')
      ->and(Requests::$rounds)->toHaveCount(2)
      ->and(array_column(Requests::$rounds[1]['requests'], 'data'))->toBe(['{"inner":"<div>[<p>Hero</p>]</div>","ctx":[]}']);
  });
});
