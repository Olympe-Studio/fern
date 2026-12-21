<?php declare(strict_types=1);

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Fern\Core\Config;
use Fern\Core\Context;
use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Views\Engines\Remote;
use Fern\Core\Services\Views\Views;
use Tests\Fixtures\FakeRenderingEngine;
use Tests\Fixtures\FakeWpCacheStorage;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;

function resetViewsEngine(): void {
  $property = new ReflectionProperty(Views::class, 'engine');
  $property->setValue(null, null);
  (new ReflectionProperty(Views::class, 'contentDepth'))->setValue(null, 0);
}

beforeEach(function (): void {
  resetViewsEngine();
});

afterEach(function (): void {
  resetViewsEngine();
});

describe('getEngine via Config', function (): void {
  it('resolves the engine from config, boots it and caches it', function (): void {
    $engine = new FakeRenderingEngine('out');
    Config::getInstance()->setConfig(['rendering_engine' => $engine]);

    expect(Views::render('home'))->toBe('out')
      ->and($engine->booted)->toBeTrue()
      ->and($engine->bootCount)->toBe(1);

    Views::render('about');

    expect($engine->bootCount)->toBe(1)
      ->and($engine->lastTemplate)->toBe('about');
  });

  it('throws when no rendering engine is configured', function (): void {
    Config::getInstance()->setConfig([]);

    expect(fn (): string => Views::render('home'))
      ->toThrow(InvalidArgumentException::class, 'Invalid rendering engine. Must implement RenderingEngine interface.');
  });

  it('throws when the configured engine does not implement the interface', function (): void {
    Config::getInstance()->setConfig(['rendering_engine' => new stdClass()]);

    expect(fn (): string => Views::render('home'))
      ->toThrow(InvalidArgumentException::class, 'Invalid rendering engine.');
  });

  it('reuses an already-set engine without touching config', function (): void {
    $engine = new FakeRenderingEngine('cached');
    $property = new ReflectionProperty(Views::class, 'engine');
    $property->setValue(null, $engine);
    Config::getInstance()->setConfig([]);

    expect(Views::render('page'))->toBe('cached')
      ->and($engine->bootCount)->toBe(0);
  });
});

describe('render delegation', function (): void {
  beforeEach(function (): void {
    $this->engine = new FakeRenderingEngine('engine-output');
    Config::getInstance()->setConfig(['rendering_engine' => $this->engine]);
  });

  it('delegates the template name to the engine and returns its output', function (): void {
    $result = Views::render('templates/home', ['title' => 'Hi']);

    expect($result)->toBe('engine-output')
      ->and($this->engine->lastTemplate)->toBe('templates/home');
  });

  it('merges the base context into the data passed to the engine', function (): void {
    Context::set(['locale' => 'fr', 'user' => 'a']);

    Views::render('home', ['ctx' => ['user' => 'override'], 'foo' => 'bar']);

    expect($this->engine->lastData['ctx'])->toBe(['locale' => 'fr', 'user' => 'override'])
      ->and($this->engine->lastData['foo'])->toBe('bar');
  });

  it('shows the views what App::boot set, with the fern:core:ctx values merged over it', function (): void {
    Context::set(['site' => 'fern', 'locale' => 'en']);

    Filters\expectApplied('fern:core:ctx')
      ->once()
      ->andReturnUsing(static fn (array $ctx): array => [...$ctx, 'locale' => 'fr', 'menu' => ['home']]);

    Views::render('home');
    Views::render('about');

    expect($this->engine->lastData['ctx'])->toBe(['site' => 'fern', 'locale' => 'fr', 'menu' => ['home']]);
  });

  it('seeds an empty ctx when none is provided in data', function (): void {
    Views::render('home', ['foo' => 'bar']);

    expect($this->engine->lastData)->toHaveKey('ctx')
      ->and($this->engine->lastData['ctx'])->toBe([]);
  });
});

describe('filter hooks', function (): void {
  beforeEach(function (): void {
    $this->engine = new FakeRenderingEngine('raw');
    Config::getInstance()->setConfig(['rendering_engine' => $this->engine]);
  });

  it('applies the ctx filter and uses the returned context', function (): void {
    Filters\expectApplied('fern:core:views:ctx')
      ->once()
      ->andReturn(['injected' => true]);

    Views::render('home');

    expect($this->engine->lastData['ctx'])->toBe(['injected' => true]);
  });

  it('keeps the merged ctx when the ctx filter returns an empty array', function (): void {
    Context::set(['base' => 1]);

    Filters\expectApplied('fern:core:views:ctx')
      ->once()
      ->andReturn([]);

    Views::render('home');

    expect($this->engine->lastData['ctx'])->toBe(['base' => 1]);
  });

  it('keeps the merged ctx when the ctx filter returns null', function (): void {
    Context::set(['base' => 1]);

    Filters\expectApplied('fern:core:views:ctx')
      ->once()
      ->andReturn(null);

    Views::render('home');

    expect($this->engine->lastData['ctx'])->toBe(['base' => 1]);
  });

  it('does not apply the ctx filter when rendering a block', function (): void {
    Filters\expectApplied('fern:core:views:ctx')->never();

    Views::render('home', [], true);

    expect($this->engine->lastTemplate)->toBe('home')
      ->and($this->engine->lastBlock)->toBeNull();
  });

  it('applies the data filter and passes the filtered data to the engine', function (): void {
    Filters\expectApplied('fern:core:views:data')
      ->once()
      ->andReturnUsing(static function (array $data): array {
        $data['injectedData'] = 'yes';

        return $data;
      });

    Views::render('home');

    expect($this->engine->lastData['injectedData'])->toBe('yes');
  });

  it('throws when the data filter returns a non-array', function (): void {
    Filters\expectApplied('fern:core:views:data')
      ->once()
      ->andReturn('not-an-array');

    expect(fn (): string => Views::render('home'))
      ->toThrow(InvalidArgumentException::class, 'Invalid data. Views data must be an array, received: string.');
  });

  it('applies the result filter to the engine output', function (): void {
    Filters\expectApplied('fern:core:views:result')
      ->once()
      ->andReturn('filtered-result');

    expect(Views::render('home'))->toBe('filtered-result');
  });

  it('coerces a non-string result filter return to a safe string', function (): void {
    Filters\expectApplied('fern:core:views:result')
      ->once()
      ->andReturn(123);

    expect(Views::render('home'))->toBe('123');
  });
});

describe('blocks with the Remote engine', function (): void {
  beforeEach(function (): void {
    FakeWpCacheStorage::install(true);
    Functions\when('wp_remote_retrieve_response_code')->justReturn(200);
    Functions\when('wp_remote_retrieve_body')->alias(static fn (array $response): string => $response['body']);
    Config::getInstance()->setConfig(['rendering_engine' => new Remote(['protocol' => 'http', 'host' => 'bun', 'port' => 3000])]);
  });

  it('renders a block from the cache in a later request, with the same data and context', function (): void {
    Functions\expect('wp_remote_post')->once()->andReturn(['body' => '<p>block</p>']);
    Context::set(['locale' => 'en']);

    expect(Views::render('blocks/Hero', ['fields' => ['title' => 'Hi']], true))->toBe('<p>block</p>');

    $engine = (new ReflectionProperty(Views::class, 'engine'))->getValue();
    Singleton::flushInstances();
    Config::getInstance()->setConfig(['rendering_engine' => $engine]);
    Context::set(['locale' => 'en']);

    expect(Views::render('blocks/Hero', ['fields' => ['title' => 'Hi']], true))->toBe('<p>block</p>');
  });

  it('asks the server again for a page', function (): void {
    Functions\expect('wp_remote_post')->twice()->andReturn(['body' => '<html>page</html>']);

    Views::render('Home');
    Views::render('Home');
  });
});

describe('blocks of a content rendered in parallel', function (): void {
  beforeEach(function (): void {
    FakeWpCacheStorage::install(true);
    Requests::$rounds = [];
    Requests::$answer = static fn (array $request): Response => new Response('<p>' . basename($request['url']) . '</p>');
    Functions\when('wp_remote_retrieve_response_code')->alias(static fn (array $response): int => $response['response']['code']);
    Functions\when('wp_remote_retrieve_body')->alias(static fn (array $response): string => $response['body']);
    Filters\expectApplied('fern:core:views:engines:remote_parallel')->andReturn(true);
    Config::getInstance()->setConfig(['rendering_engine' => new Remote(['protocol' => 'http', 'host' => 'bun', 'port' => 3000])]);
    $this->then = static fn (string $html): string => "[{$html}]";
  });

  it('hooks the content of WordPress, around do_blocks, only for the Remote engine', function (): void {
    Filters\expectAdded('the_content')->once()->with([Views::class, 'openContent'], 8, 1);
    Filters\expectAdded('the_content')->once()->with([Views::class, 'closeContent'], 9, 1);

    Views::boot();

    Config::getInstance()->setConfig(['rendering_engine' => new FakeRenderingEngine()]);
    Views::boot();
  });

  it('renders the blocks of a content in one round once WordPress has rendered them, then applies the result filter', function (): void {
    Context::set(['locale' => 'en']);
    Filters\expectApplied('fern:core:views:result')->twice()->andReturnUsing(static fn (string $html): string => strtoupper($html));
    Functions\expect('wp_remote_post')->never();

    Views::openContent('<!-- wp:acf/hero /--><!-- wp:acf/faq /-->');
    $content = Views::renderBlockLater('blocks/Hero', ['fields' => []], $this->then) . Views::renderBlockLater('blocks/Faq', ['fields' => []], $this->then);

    expect(Requests::$rounds)->toBe([])
      ->and(Views::closeContent($content))->toBe('[<P>HERO</P>][<P>FAQ</P>]')
      ->and(Requests::$rounds)->toHaveCount(1)
      ->and(array_column(Requests::$rounds[0]['requests'], 'data'))->toBe(['{"fields":[],"ctx":{"locale":"en"}}', '{"fields":[],"ctx":{"locale":"en"}}']);
  });

  it('renders a block right away outside the content', function (): void {
    Functions\expect('wp_remote_post')->once()->andReturn(['response' => ['code' => 200], 'body' => '<p>Hero</p>']);

    expect(Views::renderBlockLater('blocks/Hero', [], $this->then))->toBe('[<p>Hero</p>]')
      ->and(Requests::$rounds)->toBe([]);
  });

  it('renders the blocks of a content found inside another one when the inner content is done', function (): void {
    Functions\expect('wp_remote_post')->once()->andReturn(['response' => ['code' => 200], 'body' => '<p>Footer</p>']);
    Views::openContent('outer');
    $outer = Views::renderBlockLater('blocks/Hero', [], $this->then);
    Views::openContent('inner');
    $inner = Views::closeContent(Views::renderBlockLater('blocks/Faq', [], $this->then));
    $after = Views::renderBlockLater('blocks/Cta', [], $this->then);

    expect($inner)->toBe('[<p>Faq</p>]')
      ->and(Views::closeContent($outer . $after))->toBe('[<p>Hero</p>][<p>Cta</p>]')
      ->and(Requests::$rounds)->toHaveCount(2)
      ->and(Views::renderBlockLater('blocks/Footer', [], $this->then))->toBe('[<p>Footer</p>]');
  });

  it('gives each content its own deadline, so a long process keeps rendering contents', function (): void {
    Filters\expectApplied('fern:core:views:engines:remote_timeout')->andReturn(0.2);

    Views::openContent('');
    $first = Views::closeContent(Views::renderBlockLater('blocks/Hero', [], $this->then));
    usleep(250_000);
    Views::openContent('');
    $second = Views::closeContent(Views::renderBlockLater('blocks/Faq', [], $this->then));

    expect([$first, $second])->toBe(['[<p>Hero</p>]', '[<p>Faq</p>]'])
      ->and(Requests::$rounds)->toHaveCount(2);
  });

  it('renders a block right away with another engine', function (): void {
    $engine = new FakeRenderingEngine('<p>Hero</p>');
    Config::getInstance()->setConfig(['rendering_engine' => $engine]);

    Views::openContent('');

    expect(Views::renderBlockLater('blocks/Hero', [], $this->then))->toBe('[<p>Hero</p>]')
      ->and($engine->lastTemplate)->toBe('blocks/Hero')
      ->and(Views::closeContent('x'))->toBe('x');
  });
});
