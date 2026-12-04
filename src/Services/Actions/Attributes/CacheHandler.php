<?php

declare(strict_types=1);

namespace Fern\Core\Services\Actions\Attributes;

use Fern\Core\Fern;
use Fern\Core\Services\Actions\Action;
use Fern\Core\Services\Controller\AttributesHandler;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Utils\Cache;
use Fern\Core\Utils\Types;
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
    $cached = Fern::isDev() ? null : Cache::get($cacheKey);

    if (is_array($cached) && is_int($cached['status'] ?? null)) {
      /** @var array<string, mixed> $cached */
      return Reply::fromArray($cached);
    }

    $reply = $method->invoke($controller, $request, $action);

    if ($reply instanceof Reply) {
      Cache::set($cacheKey, $reply->toArray(), true, $settings->ttl);
    }

    return $reply;
  }

  /**
   * Generate a cache key, per user unless the attribute lists the action args the reply varies by.
   *
   * @param CacheReply $settings   The cache settings
   * @param object     $controller The controller instance
   * @param Action     $action     The current action
   */
  private function generateCacheKey(CacheReply $settings, object $controller, Action $action): string {
    $cacheKey = self::CACHE_PREFIX . ($settings->key ?? $controller::class . ':' . $action->getName());

    foreach ($settings->varyBy as $param) {
      $cacheKey .= ':' . Types::getSafeString($action->get($param));
    }

    return $settings->varyBy === [] ? $cacheKey . ':user:' . get_current_user_id() : $cacheKey;
  }
}
