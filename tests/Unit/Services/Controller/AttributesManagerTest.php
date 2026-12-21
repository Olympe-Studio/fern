<?php declare(strict_types=1);

use Brain\Monkey\Functions;
use Fern\Core\Errors\AttributeValidationException;
use Fern\Core\Services\Actions\Attributes\CacheReply;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;
use Fern\Core\Services\Controller\AttributesHandler;
use Fern\Core\Services\Controller\AttributesManager;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Testing\TestRequest;

#[Attribute(Attribute::TARGET_METHOD)]
class AttributesManagerMarker {}

class AttributesManagerParent {
  public function overridden(): void {}
}

class AttributesManagerSubject extends AttributesManagerParent {
  public function bare(): void {}

  #[\Override]
  #[AttributesManagerMarker]
  public function overridden(): void {}

  #[Nonce('save_settings')]
  public function nonceGuarded(): void {}

  #[RequireCapabilities(['manage_options'])]
  public function capabilityGuarded(): void {}

  #[Nonce('save_settings')]
  #[RequireCapabilities(['manage_options'])]
  public function doubleGuarded(): void {}

  // What `#[Nonce('save_settings')]` becomes in a controller of App\Controllers that lacks its `use`.
  #[\App\Controllers\Nonce('save_settings')]
  public function unimportedNonce(): void {}

  // PHP resolves class names whatever their case: these name Fern's attributes.
  #[\Fern\Core\Services\Actions\Attributes\nonce('save_settings')]
  public function miscasedNonce(): void {}

  #[\fern\core\services\actions\attributes\REQUIRECAPABILITIES(['manage_options'])]
  public function miscasedCapabilities(): void {}
}

class NotAHandler {
  public function method(): bool {
    return true;
  }
}

class AlwaysFailingHandler implements AttributesHandler {
  public function handle(
    ReflectionAttribute $attribute,
    object $controller,
    string $methodName,
    Request $request,
  ): bool|string {
    return 'nope';
  }
}

class FalseHandler implements AttributesHandler {
  public function handle(
    ReflectionAttribute $attribute,
    object $controller,
    string $methodName,
    Request $request,
  ): bool|string {
    return false;
  }
}

class NonBoolHandler implements AttributesHandler {
  public function handle(
    ReflectionAttribute $attribute,
    object $controller,
    string $methodName,
    Request $request,
  ): bool|string {
    return true;
  }

  /**
   * @param ReflectionAttribute<object> $attribute
   *
   * @return array<int, int>
   */
  public function asArray(
    ReflectionAttribute $attribute,
    object $controller,
    string $methodName,
    Request $request,
  ): array {
    return [1];
  }
}

function bootManagerWithDefaults(): AttributesManager {
  Functions\when('apply_filters')->alias(fn (string $hook, mixed $value): mixed => $value);
  AttributesManager::boot();

  return AttributesManager::getInstance();
}

describe('boot and handler registration', function (): void {
  it('registers the built-in handlers for the core attributes', function (): void {
    $manager = bootManagerWithDefaults();

    $handlers = (new ReflectionProperty(AttributesManager::class, 'handlers'))->getValue($manager);

    expect($handlers)->toHaveKeys([
      RequireCapabilities::class,
      CacheReply::class,
      Nonce::class,
    ]);
  });

  it('ignores filtered handler entries that are not callable or string-keyed', function (): void {
    Functions\when('apply_filters')->justReturn([
      'Some\\Attribute' => 'not-callable',
      42 => [new AlwaysFailingHandler(), 'handle'],
    ]);

    AttributesManager::boot();
    $manager = AttributesManager::getInstance();
    $handlers = (new ReflectionProperty(AttributesManager::class, 'handlers'))->getValue($manager);

    expect(array_keys($handlers))->toEqualCanonicalizing([RequireCapabilities::class, Nonce::class]);
  });

  it('falls back to the nonce and capability handlers alone when the filter returns a non-array', function (): void {
    Functions\when('apply_filters')->justReturn('broken');

    AttributesManager::boot();
    $manager = AttributesManager::getInstance();
    $handlers = (new ReflectionProperty(AttributesManager::class, 'handlers'))->getValue($manager);

    expect(array_keys($handlers))->toEqualCanonicalizing([RequireCapabilities::class, Nonce::class]);
  });
});

describe('core guards', function (): void {
  it('keeps checking the nonce and the capabilities when the filter removes their handlers', function (string $method): void {
    $request = new TestRequest(body: ['action' => 'x', 'args' => []]);
    Functions\when('apply_filters')->justReturn([]);
    Functions\when('wp_verify_nonce')->justReturn(false);
    Functions\when('current_user_can')->justReturn(false);
    AttributesManager::boot();
    $manager = AttributesManager::getInstance();

    expect(fn (): bool => $manager->validateMethod(new AttributesManagerSubject(), $method, $request))
      ->toThrow(AttributeValidationException::class);
  })->with(['nonceGuarded', 'capabilityGuarded']);
});

describe('attribute names in another case', function (): void {
  it('checks an attribute whose name is written in another case, as PHP resolves it', function (string $method, string $reason): void {
    $request = new TestRequest(body: ['action' => 'x', 'args' => []]);
    Functions\when('wp_verify_nonce')->justReturn(false);
    Functions\when('current_user_can')->justReturn(false);
    $manager = bootManagerWithDefaults();

    try {
      $manager->validateMethod(new AttributesManagerSubject(), $method, $request);
      $caught = null;
    } catch (AttributeValidationException $e) {
      $caught = $e->reason;
    }

    expect($caught)->toBe($reason);
  })->with([
    ['miscasedNonce', 'invalid_nonce'],
    ['miscasedCapabilities', 'missing_capability'],
  ]);

  it('keeps the core guards when the filter names them in another case', function (): void {
    $request = new TestRequest(body: ['action' => 'x', 'args' => []]);
    Functions\when('apply_filters')->justReturn([
      strtolower(Nonce::class) => [new NonBoolHandler(), 'handle'],
    ]);
    Functions\when('wp_verify_nonce')->justReturn(false);
    AttributesManager::boot();
    $manager = AttributesManager::getInstance();

    expect(fn (): bool => $manager->validateMethod(new AttributesManagerSubject(), 'nonceGuarded', $request))
      ->toThrow(AttributeValidationException::class);
  });

  it('runs a handler the filter registers in another case than the attribute', function (): void {
    $request = new TestRequest(body: ['action' => 'x', 'args' => []]);
    Functions\when('apply_filters')->justReturn([
      strtoupper(AttributesManagerMarker::class) => [new AlwaysFailingHandler(), 'handle'],
    ]);
    AttributesManager::boot();
    $manager = AttributesManager::getInstance();

    expect(fn (): bool => $manager->validateMethod(new AttributesManagerSubject(), 'overridden', $request))
      ->toThrow(AttributeValidationException::class, 'nope');
  });
});

describe('register validation', function (): void {
  it('accepts an array-style callable whose target implements AttributesHandler', function (): void {
    $manager = AttributesManager::getInstance();

    $manager->register('X', [new AlwaysFailingHandler(), 'handle']);

    expect((new ReflectionProperty(AttributesManager::class, 'handlers'))->getValue($manager))
      ->toHaveKey('X');
  });

  it('rejects an array-style callable whose target is not an AttributesHandler', function (): void {
    $manager = AttributesManager::getInstance();

    expect(fn (): never => $manager->register('X', [new NotAHandler(), 'method']))
      ->toThrow(InvalidArgumentException::class, 'must implement');
  });

  it('rejects a string callable that is not an AttributesHandler', function (): void {
    $manager = AttributesManager::getInstance();

    expect(fn (): never => $manager->register('X', 'strlen'))
      ->toThrow(InvalidArgumentException::class, 'must implement');
  });
});

describe('validateMethod success branches', function (): void {
  it('returns true for a method that carries no attributes', function (): void {
    $manager = bootManagerWithDefaults();

    expect($manager->validateMethod(new AttributesManagerSubject(), 'bare', new TestRequest()))
      ->toBeTrue();
  });

  it('passes a valid nonce and granted capability', function (): void {
    $request = new TestRequest(body: ['action' => 'x', 'args' => ['_nonce' => 'ok']]);
    Functions\when('wp_verify_nonce')->justReturn(1);
    Functions\when('current_user_can')->justReturn(true);

    $manager = bootManagerWithDefaults();

    expect($manager->validateMethod(new AttributesManagerSubject(), 'doubleGuarded', $request))
      ->toBeTrue();
  });

  it('accepts existing attributes that have no handler, like #[\\Override] or a marker of the app', function (): void {
    $request = new TestRequest(body: ['action' => 'x', 'args' => []]);
    $manager = bootManagerWithDefaults();

    expect($manager->validateMethod(new AttributesManagerSubject(), 'overridden', $request))
      ->toBeTrue();
  });
});

describe('validateMethod failure branches', function (): void {
  it('throws when the nonce handler reports failure', function (): void {
    $request = new TestRequest(body: ['action' => 'x', 'args' => ['_nonce' => 'bad']]);
    Functions\when('wp_verify_nonce')->justReturn(false);
    Functions\when('current_user_can')->justReturn(true);

    $manager = bootManagerWithDefaults();

    expect(fn (): bool => $manager->validateMethod(new AttributesManagerSubject(), 'nonceGuarded', $request))
      ->toThrow(AttributeValidationException::class, 'Validation failed for method');
  });

  it('aggregates the capability error message into the exception', function (): void {
    $request = new TestRequest(body: ['action' => 'x', 'args' => ['_nonce' => 'ok']]);
    Functions\when('wp_verify_nonce')->justReturn(1);
    Functions\when('current_user_can')->justReturn(false);

    $manager = bootManagerWithDefaults();

    expect(fn (): bool => $manager->validateMethod(new AttributesManagerSubject(), 'capabilityGuarded', $request))
      ->toThrow(AttributeValidationException::class, 'Missing required capability: manage_options');
  });

  it('stops at the first failed attribute', function (): void {
    $request = new TestRequest(body: ['action' => 'x', 'args' => ['_nonce' => 'bad']]);
    Functions\when('wp_verify_nonce')->justReturn(false);
    Functions\expect('current_user_can')->never();

    $manager = bootManagerWithDefaults();

    expect(fn (): bool => $manager->validateMethod(new AttributesManagerSubject(), 'doubleGuarded', $request))
      ->toThrow(AttributeValidationException::class, 'Validation failed for method');
  });

  it('refuses an action whose attribute names a class that does not exist', function (): void {
    $request = new TestRequest(body: ['action' => 'x', 'args' => []]);
    $manager = bootManagerWithDefaults();

    expect(fn (): bool => $manager->validateMethod(new AttributesManagerSubject(), 'unimportedNonce', $request))
      ->toThrow(AttributeValidationException::class, 'App\\Controllers\\Nonce');
  });

  it('throws when the reflected method does not exist', function (): void {
    $manager = bootManagerWithDefaults();

    expect(fn (): bool => $manager->validateMethod(new AttributesManagerSubject(), 'missingMethod', new TestRequest()))
      ->toThrow(AttributeValidationException::class, 'Failed to validate method');
  });
});

describe('refusal reasons', function (): void {
  it('gives the reason of the refusing attribute', function (string $method, string $reason): void {
    $request = new TestRequest(body: ['action' => 'x', 'args' => []]);
    Functions\when('wp_verify_nonce')->justReturn(false);
    Functions\when('current_user_can')->justReturn(false);
    $manager = bootManagerWithDefaults();

    try {
      $manager->validateMethod(new AttributesManagerSubject(), $method, $request);
      $caught = null;
    } catch (AttributeValidationException $e) {
      $caught = $e->reason;
    }

    expect($caught)->toBe($reason);
  })->with([
    ['nonceGuarded', 'invalid_nonce'],
    ['capabilityGuarded', 'missing_capability'],
    ['unimportedNonce', 'unknown_attribute'],
  ]);

  it('names the attribute whose handler refused the action without a message', function (): void {
    $request = new TestRequest(body: ['action' => 'x', 'args' => []]);
    $manager = AttributesManager::getInstance();
    $manager->register(AttributesManagerMarker::class, [new FalseHandler(), 'handle']);

    expect(fn (): bool => $manager->validateMethod(new AttributesManagerSubject(), 'overridden', $request))
      ->toThrow(AttributeValidationException::class, '#[AttributesManagerMarker] refused the action');
  });
});

describe('handleAttribute non-bool/string results', function (): void {
  it('treats a handler that returns a non-bool, non-string result as valid', function (): void {
    $request = new TestRequest(body: ['action' => 'x', 'args' => []]);
    $manager = AttributesManager::getInstance();
    $manager->register(Nonce::class, [new NonBoolHandler(), 'asArray']);

    expect($manager->validateMethod(new AttributesManagerSubject(), 'nonceGuarded', $request))
      ->toBeTrue();
  });
});
