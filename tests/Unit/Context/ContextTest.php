<?php declare(strict_types=1);

use Brain\Monkey\Filters;
use Fern\Core\Context;

it('starts empty', function (): void {
  expect(Context::get())->toBe([]);
});

it('stores and retrieves the whole context', function (): void {
  Context::set(['user' => 1, 'locale' => 'fr']);

  expect(Context::get())->toBe(['user' => 1, 'locale' => 'fr']);
});

it('replaces the context on set', function (): void {
  Context::set(['a' => 1]);
  Context::set(['b' => 2]);

  expect(Context::get())->toBe(['b' => 2]);
});

it('exposes the context through the public property', function (): void {
  Context::set(['k' => 'v']);

  expect(Context::getInstance()->context)->toBe(['k' => 'v']);
});

it('is isolated between tests', function (): void {
  expect(Context::get())->toBe([]);
});

it('builds the context from the fern:core:ctx filter on the first get, once per request', function (): void {
  Filters\expectApplied('fern:core:ctx')->once()->andReturn(['locale' => 'fr']);

  expect(Context::get())->toBe(['locale' => 'fr'])
    ->and(Context::get())->toBe(['locale' => 'fr']);
});

it('keeps what Context::set() put before the first get and merges the filter result over it', function (): void {
  Context::set(['site' => 'fern', 'locale' => 'en']);

  Filters\expectApplied('fern:core:ctx')
    ->once()
    ->with(['site' => 'fern', 'locale' => 'en'])
    ->andReturn(['locale' => 'fr', 'menu' => []]);

  expect(Context::get())->toBe(['site' => 'fern', 'locale' => 'fr', 'menu' => []]);
});

it('leaves a context set after the first get as set', function (): void {
  Filters\expectApplied('fern:core:ctx')->once()->andReturn(['locale' => 'fr']);

  Context::get();
  Context::set(['block' => true]);

  expect(Context::get())->toBe(['block' => true]);
});
