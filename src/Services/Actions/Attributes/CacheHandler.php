<?php

declare(strict_types=1);

namespace Fern\Core\Services\Actions\Attributes;

use Fern\Core\Fern;
use Fern\Core\Services\Actions\Action;
use Fern\Core\Services\Controller\AttributesHandler;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Utils\Cache;
use JsonException;
use ReflectionAttribute;
use ReflectionMethod;

/**
 * Handler for Cache attribute
 */
class CacheHandler implements AttributesHandler {
  /**
   * @var string The prefix for all cache keys
   */
  private const CACHE_PREFIX = 'fern:action:cache:';

  /**
   * Handle the Cache attribute.
   *
   * Validates nothing and runs nothing: the router applies the cache in invoke(), once every check has passed.
   *
   * @param ReflectionAttribute<object> $attribute  The attribute instance
   * @param object                      $controller The controller instance
   * @param string                      $methodName The method name
   * @param Request                     $request    The current request
   *
   * @return bool|string Returns true if the attribute is valid, or an error message
   */
  public function handle(
      ReflectionAttribute $attribute,
      object $controller,
      string $methodName,
      Request $request,
  ): bool|string {
    return true;
  }

  /**
   * Invoke an action, replaying its cached reply when it carries a CacheReply attribute.
   *
   * @param ReflectionMethod $method     The action method
   * @param object           $controller The controller instance
   * @param Request          $request    The current request
   * @param Action           $action     The current action
   *
   * @return mixed The action reply
   */
  public function invoke(ReflectionMethod $method, object $controller, Request $request, Action $action): mixed {
    $attribute = $method->getAttributes(CacheReply::class)[0] ?? null;

    if ($attribute === null) {
      return $method->invoke($controller, $request, $action);
    }

    $settings = $attribute->newInstance();
    $cacheKey = $this->generateCacheKey($settings, $controller, $action);

    if ($cacheKey === null) {
      return $method->invoke($controller, $request, $action);
    }

    $cached = Fern::isDev() ? null : Cache::get($cacheKey);
    $cached = is_array($cached) ? $this->storable($cached) : null;

    if ($cached !== null) {
      return Reply::fromArray($cached);
    }

    $reply = $method->invoke($controller, $request, $action);

    $stored = $reply instanceof Reply ? $this->storable($reply->toArray()) : null;

    if ($stored !== null) {
      Cache::set($cacheKey, $stored, true, $settings->ttl);
    }

    return $reply;
  }

  /**
   * The form of a reply the cache may keep and replay: a 2xx reply, without its Set-Cookie header.
   *
   * Applied when replaying too, so an entry written by an earlier version is held to the same rule.
   *
   * @param array<mixed> $reply A reply array, from Reply::toArray() or from the cache
   *
   * @return array<string, mixed>|null The array to keep or replay, or null when the reply must be neither
   */
  private function storable(array $reply): ?array {
    $status = $reply['status'] ?? null;

    if (!is_int($status) || $status < 200 || $status > 299) {
      return null;
    }

    $headers = is_array($reply['headers'] ?? null) ? $reply['headers'] : [];
    $reply['headers'] = array_filter(
        $headers,
        static fn (int|string $name): bool => strcasecmp(trim((string) $name), 'Set-Cookie') !== 0,
        ARRAY_FILTER_USE_KEY,
    );

    /** @var array<string, mixed> $reply */
    return $reply;
  }

  /**
   * Generate a cache key, per logged-in user unless the attribute lists the action args the reply varies by.
   *
   * The varyBy args are keyed by the hash of their JSON, so two different sets of values never share a key.
   * Without varyBy, a guest gets no key unless the attribute shares one reply between guests.
   *
   * @param CacheReply $settings   The cache settings
   * @param object     $controller The controller instance
   * @param Action     $action     The current action
   *
   * @return string|null The key, or null when this call must not be cached (a guest without varyBy nor sharedByGuests, an arg that JSON cannot encode)
   */
  private function generateCacheKey(CacheReply $settings, object $controller, Action $action): ?string {
    $cacheKey = self::CACHE_PREFIX . ($settings->key ?? $controller::class . ':' . $action->getName());

    if ($settings->varyBy === []) {
      $userId = get_current_user_id();

      return $userId === 0 && !$settings->sharedByGuests ? null : $cacheKey . ':user:' . $userId;
    }

    $values = [];

    foreach ($settings->varyBy as $param) {
      $values[$param] = $action->get($param);
    }

    try {
      return $cacheKey . ':' . hash('sha256', json_encode($values, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    } catch (JsonException) {
      return null;
    }
  }
}
