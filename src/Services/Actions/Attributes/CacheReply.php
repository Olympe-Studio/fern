<?php declare(strict_types=1);

namespace Fern\Core\Services\Actions\Attributes;

use Attribute;

/**
 * Attribute for defining cache settings for action responses
 */
#[Attribute(Attribute::TARGET_METHOD)]
class CacheReply {
  /**
   * @param int           $ttl    Time to live in seconds
   * @param string|null   $key    Custom cache key. If null, one will be generated automatically
   * @param array<string> $varyBy Action args the reply varies by. Empty: one cached reply per user. Set: one reply per combination of those args, shared by every user
   */
  public function __construct(
      public readonly int $ttl = 3600,
      public readonly ?string $key = null,
      public readonly array $varyBy = [],
  ) {
  }
}
