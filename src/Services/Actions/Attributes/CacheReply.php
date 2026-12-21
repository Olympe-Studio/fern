<?php declare(strict_types=1);

namespace Fern\Core\Services\Actions\Attributes;

use Attribute;

/**
 * Attribute for defining cache settings for action responses
 */
#[Attribute(Attribute::TARGET_METHOD)]
class CacheReply {
  /**
   * @param int           $ttl            Time to live in seconds
   * @param string|null   $key            Custom cache key. If null, one will be generated automatically
   * @param array<string> $varyBy         Action args the reply varies by. Empty: one cached reply per logged-in user, none for guests. Set: one reply per combination of those args, shared by every visitor
   * @param bool          $sharedByGuests Without varyBy, cache one reply shared by every guest (logged-in users keep one each). Only for a reply that is the same for every guest
   */
  public function __construct(
      public readonly int $ttl = 3600,
      public readonly ?string $key = null,
      public readonly array $varyBy = [],
      public readonly bool $sharedByGuests = false,
  ) {
  }
}
