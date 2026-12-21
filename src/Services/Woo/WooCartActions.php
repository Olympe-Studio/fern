<?php

declare(strict_types=1);

namespace Fern\Core\Services\Woo;

use \WC_Cart;
use Exception;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Utils\Types;
use Fern\Core\Wordpress\Filters;
use WC_Coupon;
use WC_Discounts;
use WC_Product;
use WC_Product_Variable;

/**
 * Helper actions for Woo cart manipulation.
 *
 * @phpstan-type CartLine array{product_id: int, quantity: int, variation_id: int, variation: array<mixed>}
 *
 * @phpstan-ignore-next-line trait.unused This trait may be consumed dynamically in application code.
 */
trait WooCartActions {
  /**
   * Most items one batchAddToCart() call adds
   */
  private const MAX_BATCH_ITEMS = 50;

  /**
   * Wrong coupon codes a WooCommerce session may try
   */
  private const COUPON_ATTEMPT_LIMIT = 10;

  /**
   * Seconds over which the wrong coupon codes of a session add up
   */
  private const COUPON_ATTEMPT_WINDOW = 600;

  /**
   * Session key holding the times of the session's wrong coupon codes
   */
  private const COUPON_FAILURES_KEY = 'fern_coupon_failures';

  /**
   * Hooks on which WooCommerce recalculates the cart totals after a change
   */
  private const RECALCULATING_HOOKS = [
    'woocommerce_add_to_cart',
    'woocommerce_applied_coupon',
    'woocommerce_removed_coupon',
    'woocommerce_cart_item_removed',
    'woocommerce_cart_item_restored',
  ];

  /**
   * Get the ecommerce content
   */
  #[Action]
  public function getEcommerceContent(Request $_): Reply {
    return new Reply(200, [
      'success' => true,
      'texts' => Woocommerce::getTexts(),
    ]);
  }

  /**
   * Get initial cart and shop states
   */
  #[Action]
  public function getInitialState(Request $_): Reply {
    try {
      $this->calculateCartTotals();

      return new Reply(200, [
        'success' => true,
        'cart' => $this->formatCartData(),
        'config' => Woocommerce::getConfig(),
      ]);
    } catch (Exception $e) {
      return new Reply(400, [
        'success' => false,
        'message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Clear the entire cart
   */
  #[Action]
  public function clearCart(Request $_): Reply {
    try {
      $this->resetCart();

      return new Reply(200, [
        'success' => true,
        'message' => 'Cart cleared',
        'cart' => $this->formatCartData(),
      ]);
    } catch (Exception $e) {
      return new Reply(400, [
        'success' => false,
        'message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Add a product to cart, or replace the line `cart_item_key` points to.
   *
   * When WooCommerce refuses the product, replies 400 with its reason as plain text in
   * `message` and a stable `code`: invalid_quantity, variation_required, not_purchasable,
   * out_of_stock, insufficient_stock or add_failed.
   */
  #[Action]
  public function addToCart(Request $request): Reply {
    $action = $request->getAction();
    $line = $this->cartLineArgs([
      'product_id' => $action->get('product_id'),
      'quantity' => $action->get('quantity'),
      'variation_id' => $action->get('variation_id'),
      'variation' => $action->get('variation'),
    ]);

    try {
      return $this->addOrReplaceCartLine($line, Types::getSafeString($action->get('cart_item_key')));
    } catch (Exception $e) {
      return new Reply(400, [
        'success' => false,
        'message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Add multiple products to cart in batch
   *
   * Each refused item gets WooCommerce's reason in its result `message` and a stable
   * `code`, as addToCart() replies them. Replies 400 `too_many_items` beyond MAX_BATCH_ITEMS items.
   * Totals are calculated once, after the last item.
   *
   * @param Request $request Contains array of items with product_id, quantity, variation_id, variation
   * @return Reply Response with success status and batch operation results
   */
  #[Action]
  public function batchAddToCart(Request $request): Reply {
    $action = $request->getAction();
    $items = $action->get('items') ?? [];

    if (!is_array($items) || empty($items)) {
      return new Reply(400, [
        'success' => false,
        'message' => 'Items array is required and cannot be empty',
      ]);
    }

    if (count($items) > self::MAX_BATCH_ITEMS) {
      return new Reply(400, [
        'success' => false,
        'code' => 'too_many_items',
        'message' => 'At most ' . self::MAX_BATCH_ITEMS . ' items can be added at once',
      ]);
    }

    try {
      $results = $this->processBatchItems($items);
      $this->calculateCartTotals();
      $successCount = count(array_filter($results, fn($item) => $item['success']));
      $totalCount = count($results);

      return new Reply(200, [
        'success' => $successCount > 0,
        'message' => $this->getBatchMessage($successCount, $totalCount),
        'results' => $results,
        'cart' => $this->formatCartData(),
      ]);
    } catch (Exception $e) {
      return new Reply(400, [
        'success' => false,
        'message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Apply a coupon to the cart.
   *
   * A WooCommerce session may try 10 wrong codes per 10 minutes (filters `fern:woo:coupon_attempt_limit`, 0 turning
   * the limit off, and `fern:woo:coupon_attempt_window` in seconds); past that, it gets a 429 and the code is not tried.
   */
  #[Action]
  public function applyCoupon(Request $request): Reply {
    $coupon = wc_format_coupon_code(Types::getSafeString($request->getAction()->get('coupon')));
    $cart = $this->getCart();
    $failures = $this->couponFailures();
    $limit = Types::getSafeInt(Filters::apply('fern:woo:coupon_attempt_limit', self::COUPON_ATTEMPT_LIMIT));

    if ($limit > 0 && count($failures) >= $limit) {
      return new Reply(429, [
        'success' => false,
        'message' => Woocommerce::getText('errors.too_many_coupon_attempts'),
      ]);
    }

    $appliedCoupons = $cart->get_applied_coupons();

    if (is_array($appliedCoupons) && in_array($coupon, $appliedCoupons, true)) {
      return new Reply(400, [
        'success' => false,
        'message' => Woocommerce::getText('errors.already_applied'),
      ]);
    }

    $noticeCount = count($this->errorNotices());
    $success = $this->withoutRecalculation($cart, fn() => $cart->apply_coupon($coupon));
    $this->dropErrorNoticesSince($noticeCount);
    $this->calculateCartTotals();

    if (!$success) {
      $this->countCouponFailure($failures);

      return new Reply(400, [
        'success' => false,
        'message' => Woocommerce::getText('errors.invalid_coupon'),
      ]);
    }

    return new Reply(200, [
      'success' => true,
      'message' => Woocommerce::getText('cart.coupon_applied'),
      'cart' => $this->formatCartData(),
    ]);
  }

  /**
   * Validate a coupon code without applying it.
   *
   * Only available to editor+ users (used for share-cart links).
   */
  #[Action]
  #[RequireCapabilities(['edit_others_posts'])]
  public function validateCoupon(Request $request): Reply {
    $action = $request->getAction();
    $couponCode = sanitize_text_field((string) ($action->get('coupon') ?? ''));

    if ($couponCode === '') {
      return new Reply(200, [
        'success' => false,
        'valid' => false,
        'message' => Woocommerce::getText('errors.invalid_coupon'),
      ]);
    }

    try {
      $cart = $this->getCart();
      $coupon = new WC_Coupon($couponCode);
      $discounts = new WC_Discounts($cart);

      $valid = $discounts->is_coupon_valid($coupon);

      if ($valid instanceof \WP_Error) {
        return new Reply(200, [
          'success' => false,
          'valid' => false,
          'message' => $valid->get_error_message(),
        ]);
      }

      return new Reply(200, [
        'success' => true,
        'valid' => true,
      ]);
    } catch (Exception $e) {
      return new Reply(200, [
        'success' => false,
        'valid' => false,
        'message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Remove a coupon from the cart
   */
  #[Action]
  public function removeCoupon(Request $request): Reply {
    $coupon = wc_format_coupon_code(Types::getSafeString($request->getAction()->get('coupon')));
    $cart = $this->getCart();
    $removed = $this->withoutRecalculation($cart, fn() => $cart->remove_coupon($coupon));
    $this->calculateCartTotals();

    if (!$removed) {
      return new Reply(400, [
        'success' => false,
        'message' => Woocommerce::getText('errors.removing_coupon'),
      ]);
    }

    return new Reply(200, [
      'success' => true,
      'message' => Woocommerce::getText('cart.coupon_removed'),
      'cart' => $this->formatCartData(),
    ]);
  }

  /**
   * Remove an item from cart
   */
  #[Action]
  public function removeFromCart(Request $request): Reply {
    $action = $request->getAction();
    $cartItemKey = $action->get('cart_item_key');

    if (!$cartItemKey) {
      return new Reply(400, [
        'success' => false,
        'message' => 'Cart item key is required',
      ]);
    }

    try {
      $cart = $this->getCart();
      $removed = $this->withoutRecalculation($cart, fn() => $cart->remove_cart_item($cartItemKey));
      $this->calculateCartTotals();

      if (!$removed) {
        return new Reply(400, [
          'success' => false,
          'message' => 'Failed to remove item from cart',
        ]);
      }

      return new Reply(200, [
        'success' => true,
        'message' => 'Item removed from cart',
        'cart' => $this->formatCartData(),
      ]);
    } catch (Exception $e) {
      return new Reply(400, [
        'success' => false,
        'message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Update cart item quantity and/or variation
   *
   * A new variation replaces the line in place, and WooCommerce refusing it keeps the old line.
   * A key no longer in the cart replies `item_not_found` with the cart as it is.
   */
  #[Action]
  public function updateCartItem(Request $request): Reply {
    $action = $request->getAction();
    $cartItemKey = Types::getSafeString($action->get('cart_item_key'));

    try {
      $existing = Types::getSafeWpValue($this->getCart()->get_cart_item($cartItemKey));

      if (!is_array($existing)) {
        return $this->missingCartItemReply();
      }

      $line = $this->cartLineArgs([
        'product_id' => $action->get('product_id') ?? $existing['product_id'] ?? 0,
        'quantity' => $action->get('quantity') ?? $existing['quantity'] ?? 1,
        'variation_id' => $action->get('variation_id'),
        'variation' => $action->get('variation'),
      ]);

      if ($line['variation_id'] === 0 && $line['variation'] === []) {
        return $this->updateCartItemQuantity($request);
      }

      return $this->addOrReplaceCartLine($line, $cartItemKey);
    } catch (Exception $e) {
      return new Reply(400, [
        'success' => false,
        'message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Update cart item quantity
   *
   * Applies the rules of the WooCommerce cart form: the `woocommerce_update_cart_validation` filter
   * and at most one of a product sold individually. A refused quantity replies 400 with the reason
   * in `message` and leaves the line as it was.
   */
  #[Action]
  public function updateCartItemQuantity(Request $request): Reply {
    $action = $request->getAction();
    $cartItemKey = Types::getSafeString($action->get('cart_item_key'));
    $quantity = $this->quantityArg($action->get('quantity') ?? 0);

    if ($cartItemKey === '' || $quantity === null || $quantity < 0) {
      return new Reply(400, [
        'success' => false,
        'message' => 'Invalid cart item key or quantity',
      ]);
    }

    try {
      // Ensure the cart item exists before attempting any WooCommerce mutation to avoid PHP warnings
      $cart = $this->getCart();
      $existingCartItem = Types::getSafeWpValue($cart->get_cart_item($cartItemKey));

      if ($existingCartItem === null) {
        return $this->missingCartItemReply();
      }

      $refusal = $this->quantityRefusal($cartItemKey, $existingCartItem, $quantity);

      if ($refusal !== null) {
        return new Reply(400, [
          'success' => false,
          'message' => $refusal,
        ]);
      }

      // Preserve original order by memorising the index before the update
      $oldIndex = array_search($cartItemKey, array_keys($cart->get_cart()), true);

      $updated = $this->withoutRecalculation($cart, fn() => $cart->set_quantity($cartItemKey, $quantity, false));

      // If WooCommerce internally moved the line we restore it at its previous position
      if ($updated && $oldIndex !== false) {
        $this->repositionCartItem($cart, $cartItemKey, $oldIndex);
      }

      $this->calculateCartTotals();

      if (!$updated) {
        return new Reply(400, [
          'success' => false,
          'message' => 'Failed to update cart item quantity',
        ]);
      }

      return new Reply(200, [
        'success' => true,
        'message' => 'Cart item quantity updated',
        'cart' => $this->formatCartData(),
      ]);
    } catch (Exception $e) {
      return new Reply(400, [
        'success' => false,
        'message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Why the cart rules of WooCommerce refuse a new quantity for a line, null when they accept it
   *
   * Applies the checks of the WooCommerce cart form: the `woocommerce_update_cart_validation`
   * filter, then at most one of a product sold individually. A refusal by the filter reads the
   * error notice it queued, as plain text; the error notices queued meanwhile are then removed.
   *
   * @param array<mixed> $cartItem The line as WooCommerce holds it
   */
  private function quantityRefusal(string $cartItemKey, array $cartItem, int $quantity): ?string {
    $noticeCount = count($this->errorNotices());
    $passed = (bool) apply_filters('woocommerce_update_cart_validation', true, $cartItemKey, $cartItem, $quantity);
    $notices = array_slice($this->errorNotices(), $noticeCount);
    $product = $cartItem['data'] ?? null;
    $refusal = match (true) {
      $product instanceof WC_Product && $quantity > 1 && $product->is_sold_individually() => sprintf(__('You can only have 1 %s in your cart.', 'woocommerce'), $product->get_name()),
      !$passed => $this->noticeText(end($notices)),
      default => null,
    };

    if ($refusal === null) {
      return null;
    }

    $this->dropErrorNoticesSince($noticeCount);

    return $refusal !== '' ? $refusal : 'Failed to update cart item quantity';
  }

  /**
   * Reinsert a cart item at a specific index
   *
   * @param WC_Cart $cart       The WooCommerce cart instance
   * @param string  $itemKey    The cart item key to move
   * @param int     $targetIndex The position where the item must be placed
   */
  private function repositionCartItem(WC_Cart $cart, string $itemKey, int $targetIndex): void {
    $contents = $cart->get_cart();

    if (!isset($contents[$itemKey])) {
      return;
    }

    $keys = array_keys($contents);
    $count = count($keys);

    // If target index is out of current bounds, no reposition needed (item already at the end)
    if ($targetIndex >= $count) {
      return;
    }

    // If already in the right spot, nothing to do.
    if ($keys[$targetIndex] === $itemKey) {
      return;
    }

    $item = $contents[$itemKey];
    unset($contents[$itemKey]);

    $prefix = array_slice($contents, 0, $targetIndex, true);
    $suffix = array_slice($contents, $targetIndex, null, true);

    $cart->cart_contents = $prefix + [$itemKey => $item] + $suffix;
  }

  /**
   * Get current cart contents
   */
  #[Action]
  public function getCartContents(Request $request): Reply {
    $this->calculateCartTotals();

    return new Reply(200, [
      'success' => true,
      'cart' => $this->formatCartData(),
    ]);
  }

  /**
   * Format cart data for the frontend with validation
   *
   * @return array<string, mixed>
   */
  protected function formatCartData(): array {
    try {
      $cart = $this->getCart();

      if (!$cart instanceof WC_Cart) {
        // @codeCoverageIgnoreStart
        // Defensive: getCart() is typed `: WC_Cart` and throws otherwise, so a
        // non-cart value here is unreachable through the public API.
        return $this->getEmptyCartData();
        // @codeCoverageIgnoreEnd
      }

      // Items will be sorted later in formatCartItems

      return [
        'items' => $this->formatCartItems($cart),
        'subtotal' => Utils::formatAmount(Types::getSafeFloat($cart->get_subtotal())),
        'total' => Utils::formatAmount(Types::getSafeFloat($cart->get_total(''))),
        'item_count' => Types::getSafeInt($cart->get_cart_contents_count()),
        'tax_total' => Utils::formatAmount(Types::getSafeFloat($cart->get_total_tax())),
        'tax_total_numeric' => Types::getSafeFloat($cart->get_total_tax()),
        'needs_shipping' => (bool) $cart->needs_shipping(),
        'shipping_total' => Utils::formatAmount(Types::getSafeFloat($cart->get_shipping_total())),
        'shipping_total_numeric' => Types::getSafeFloat($cart->get_shipping_total()),
        'meta_data' => Filters::apply('fern:woo:cart_meta_data', []),
      ];
    } catch (Exception $e) {
      error_log('Error formatting cart data: ' . $e->getMessage());

      return $this->getEmptyCartData();
    }
  }

  /**
   * Format cart items with validation
   */
  protected function formatCartItems(WC_Cart $cart): array {
    $cartItems = $cart->get_cart();
    $formattedItems = [];
    $variableProductData = [];

    if (!is_array($cartItems)) {
      return [];
    }

    // Sort by position so smaller values (older items) come first.
    uasort($cartItems, static fn(array $a, array $b): int => ($a['position'] ?? 0) <=> ($b['position'] ?? 0));
    $this->primeLineImages($cartItems);

    foreach ($cartItems as $cart_item_key => $cart_item) {
      try {
        if (!isset($cart_item['data']) || !is_object($cart_item['data'])) {
          throw new Exception('Invalid cart item data');
        }

        $product = $cart_item['data'];
        $productId = Types::getSafeInt($cart_item['product_id'] ?? 0);
        $variationId = Types::getSafeInt($cart_item['variation_id'] ?? 0);
        $parent_product = $productId ? Types::getSafeWpValue(wc_get_product($productId)) : null;

        $regular_price = Types::getSafeFloat($product->get_regular_price());
        $sale_price = Types::getSafeFloat($product->get_sale_price());
        $sale_amount = $this->calculateSaleAmount($regular_price, $sale_price, $product->is_on_sale());

        $item = [
          'key' => (string) $cart_item_key,
          'product_id' => $productId,
          'variation_id' => $variationId,
          'id' => Types::getSafeInt($product->get_id()),
          'name' => Types::getSafeString($product->get_title()),
          'variation' => $this->validateVariationData($cart_item['variation'] ?? []),
          'short_description' => Types::getSafeString($product->get_short_description('edit')),
          'quantity' => Types::getSafeInt($cart_item['quantity'] ?? 1),
          'sku' => Types::getSafeString($product->get_sku() ?: ''),
          'position' => $cart_item['position'] ?? null,
          'price' => [
            'regular_price' => Utils::formatPrice(Types::getSafeFloat($regular_price)),
            'sale_price' => $product->get_sale_price() ? Utils::formatPrice($sale_price) : null,
            'price' => Utils::formatAmount(Types::getSafeFloat($product->get_price())),
            'sale_amount' => $sale_amount,
            'is_on_sale' => (bool) $product->is_on_sale(),
            'currency' => Types::getSafeString(get_woocommerce_currency()),
          ],
          'subtotal' => Utils::formatAmount(Types::getSafeFloat($cart_item['line_subtotal'] ?? 0)),
          'total' => Utils::formatAmount(Types::getSafeFloat($cart_item['line_total'] ?? 0)),
          'true_total' => Utils::formatAmount(Types::getSafeFloat($cart_item['line_total'] ?? 0) + Types::getSafeFloat($cart_item['line_tax'] ?? 0)),
          'image' => $this->getProductImage($product),
          'meta_data' => Filters::apply('fern:woo:cart_item_meta_data', [], $product, $cart_item),
        ];

        if ($parent_product !== null && $parent_product?->is_type('variable')) {
          // Lines of one variable product share its variations, read once
          $item['productData'] = $variableProductData[$productId] ??= $this->getVariableProductData($parent_product);
        }

        $formattedItems[] = $item;
      } catch (Exception $e) {
        error_log('Error formatting cart item: ' . $e->getMessage());
        continue;
      }
    }

    return $formattedItems;
  }

  /**
   * Load the images of every cart line in one query, before each line reads its url
   *
   * @param array<mixed> $cartItems
   */
  private function primeLineImages(array $cartItems): void {
    $imageIds = [];

    foreach ($cartItems as $cartItem) {
      $product = is_array($cartItem) ? ($cartItem['data'] ?? null) : null;

      if ($product instanceof WC_Product) {
        $imageIds[] = Types::getSafeInt($product->get_image_id());
      }
    }

    $imageIds = array_values(array_unique(array_filter($imageIds)));

    if ($imageIds !== []) {
      _prime_post_caches($imageIds, false, true);
    }
  }

  /**
   * Get variable product data with validation
   */
  protected function getVariableProductData(WC_Product_Variable $parent_product): array {
    try {
      return [
        'variations' => $this->formatVariations($parent_product),
        'attributes' => $this->formatAttributes($parent_product),
      ];
    } catch (Exception $e) {
      error_log('Error getting variable product data: ' . $e->getMessage());

      return ['variations' => [], 'attributes' => []];
    }
  }

  /**
   * Format variations with validation
   */
  protected function formatVariations(WC_Product_Variable $parent_product): array {
    $variations = $parent_product->get_available_variations();

    if (!is_array($variations)) {
      return [];
    }

    return array_map(function ($variation) {
      try {
        $regular_price = Types::getSafeFloat($variation['display_regular_price'] ?? 0);
        $price = Types::getSafeFloat($variation['display_price'] ?? 0);
        $isOnSale = $price < $regular_price;

        return [
          'id' => Types::getSafeInt($variation['variation_id'] ?? 0),
          'attributes' => $this->validateVariationData($variation['attributes'] ?? []),
          'price' => [
            'regular_price' => Utils::formatPrice($regular_price),
            'sale_price' => $isOnSale ? Utils::formatPrice($price) : null,
            'price' => Utils::formatPrice($price),
            'sale_amount' => $this->calculateSaleAmount($regular_price, $price, $isOnSale),
            'is_on_sale' => $isOnSale,
          ],
          'min_quantity' => Types::getSafeInt($variation['min_qty'] ?? 1),
          'max_quantity' => Types::getSafeInt($variation['max_qty'] ?? -1),
          'sku' => Types::getSafeString($variation['sku'] ?? ''),
          'is_in_stock' => (bool) ($variation['is_in_stock'] ?? false),
          'meta_data' => Filters::apply('fern:woo:cart_item_variation_meta_data', [], $variation),
        ];
      } catch (Exception $e) {
        error_log('Error formatting variation: ' . $e->getMessage());

        return null;
      }
    }, $variations);
  }

  /**
   * Format attributes with validation
   */
  protected function formatAttributes(WC_Product_Variable $parent_product): array {
    $variation_attributes = Types::getSafeWpValue($parent_product->get_variation_attributes());

    if (!is_array($variation_attributes)) {
      return [];
    }

    return array_reduce(
      array_keys($variation_attributes),
      function ($acc, $attribute_name) use ($variation_attributes) {
        try {
          $taxonomy = Types::getSafeString(str_replace('pa_', '', $attribute_name));
          $options = $variation_attributes[$attribute_name] ?? [];

          if (!is_array($options)) {
            return $acc;
          }

          $acc[$taxonomy] = [
            'name' => Types::getSafeString(WC_attribute_label($attribute_name)),
            'options' => array_map(
              fn($option) => Types::getSafeString(strtolower($option)),
              $options,
            ),
          ];

          return $acc;
        } catch (Exception $e) {
          error_log('Error formatting attribute: ' . $e->getMessage());

          return $acc;
        }
      },
      [],
    );
  }

  /**
   * Get empty cart data structure
   */
  protected function getEmptyCartData(): array {
    return [
      'items' => [],
      'subtotal' => Utils::formatAmount(0),
      'total' => Utils::formatAmount(0),
      'item_count' => 0,
      'tax_total' => Utils::formatAmount(0),
      'tax_total_numeric' => 0,
      'needs_shipping' => false,
      'shipping_total' => Utils::formatAmount(0),
      'shipping_total_numeric' => 0,
    ];
  }

  /**
   * Validate and sanitize variation data
   */
  protected function validateVariationData(array $variation): array {
    return array_map(fn($value) => Types::getSafeString($value), $variation);
  }

  /**
   * Calculate sale amount with validation
   */
  protected function calculateSaleAmount(float $regular_price, float $sale_price, bool $is_on_sale = true): ?int {
    if ($is_on_sale && $regular_price > 0) {
      return (int) round((($regular_price - $sale_price) / $regular_price) * 100);
    }

    return null;
  }

  /**
   * Get product image with fallback
   */
  protected function getProductImage(WC_Product $product): ?string {
    $image_id = $product->get_image_id();

    if (!$image_id) {
      return null;
    }

    return Types::getSafeUrl(wp_get_attachment_image_url($image_id, 'thumbnail'));
  }

  /**
   * Reply to a change of a line no longer in the cart, with the cart as it is
   *
   * A 200 so the client still applies the cart it carries.
   */
  private function missingCartItemReply(): Reply {
    $this->calculateCartTotals();

    return new Reply(200, [
      'success' => false,
      'code' => 'item_not_found',
      'message' => 'Cart item not found',
      'cart' => $this->formatCartData(),
    ]);
  }

  /**
   * Calculate cart totals
   *
   * WC_Cart::calculate_totals() runs the shipping and the fees itself, once the line totals they read are known.
   */
  private function calculateCartTotals(): void {
    $cart = $this->getCart();

    // Ensure all cart lines have a valid position before totals are calculated or data formatted.
    $this->ensureCartPositions($cart);

    // Hook to determine if taxes should be calculated
    $shouldCalculateTaxes = Filters::apply('fern:woo:should_calculate_taxes', true);

    $this->controlTaxCalculation($shouldCalculateTaxes, function () use ($cart) {
      $cart->calculate_totals();
    });
  }

  /**
   * Change the cart with the recalculation WooCommerce runs after each change unhooked
   *
   * The action then calculates the totals once, with calculateCartTotals().
   *
   * @template T
   *
   * @param callable(): T $change
   *
   * @return T
   */
  private function withoutRecalculation(WC_Cart $cart, callable $change): mixed {
    $unhooked = array_filter(
      self::RECALCULATING_HOOKS,
      static fn(string $hook): bool => remove_action($hook, [$cart, 'calculate_totals'], 20),
    );

    try {
      return $change();
    } finally {
      foreach ($unhooked as $hook) {
        add_action($hook, [$cart, 'calculate_totals'], 20, 0);
      }
    }
  }

  /**
   * Control tax calculation based on shouldCalculate parameter
   *
   * @param bool $shouldCalculate Whether taxes should be calculated
   * @param callable $callback Function to execute with tax calculation setting
   */
  private function controlTaxCalculation(bool $shouldCalculate, callable $callback): void {
    if (!$shouldCalculate) {
      add_filter('woocommerce_calc_taxes', '__return_false', 100);
    }

    $callback();

    if (!$shouldCalculate) {
      // Remove our temporary filter after calculation is done
      remove_filter('woocommerce_calc_taxes', '__return_false', 100);
    }
  }

  /**
   * Get the WooCommerce cart instance
   *
   * @throws Exception When WooCommerce is not installed
   */
  private function getCart(): WC_Cart {
    // @codeCoverageIgnoreStart
    // Defensive "WooCommerce inactive" guards: unreachable in the test suite —
    // Mockery permanently defines \WC_Cart and Brain Monkey permanently defines
    // WC() once any test stubs them, and PHP cannot undefine either.
    if (!class_exists('\WC_Cart')) {
      throw new Exception('WooCommerce is not installed');
    }

    if (!function_exists('WC')) {
      throw new Exception('WooCommerce function WC() not found');
    }
    // @codeCoverageIgnoreEnd

    $wc = WC();

    if (!$wc || !$wc->cart instanceof WC_Cart) {
      throw new Exception('Invalid WooCommerce cart instance');
    }

    return $wc->cart;
  }

  /**
   * The times of the wrong coupon codes the WooCommerce session tried within the attempt window
   *
   * @return list<int>
   */
  private function couponFailures(): array {
    $stored = $this->wooSession()?->get(self::COUPON_FAILURES_KEY, []);
    $since = time() - Types::getSafeInt(Filters::apply('fern:woo:coupon_attempt_window', self::COUPON_ATTEMPT_WINDOW));

    return array_values(array_filter(is_array($stored) ? $stored : [], static fn (mixed $at): bool => is_int($at) && $at > $since));
  }

  /**
   * Records a wrong coupon code in the WooCommerce session, starting the session of a guest who has none so the
   * count outlives the request
   *
   * @param list<int> $failures The times of the session's earlier wrong codes within the attempt window
   */
  private function countCouponFailure(array $failures): void {
    $session = $this->wooSession();

    if ($session instanceof \WC_Session_Handler && !$session->has_session()) {
      $session->set_customer_session_cookie(true);
    }

    $session?->set(self::COUPON_FAILURES_KEY, [...$failures, time()]);
  }

  /**
   * The WooCommerce session, null when WooCommerce did not start one
   */
  private function wooSession(): ?\WC_Session {
    $session = WC()->session;

    return $session instanceof \WC_Session ? $session : null;
  }

  /**
   * Process batch items for cart addition
   *
   * Positions are persisted once every line is in: WooCommerce writes the cart to the
   * session while adding a line, before the line gets its position. WooCommerce's own
   * recalculation after each added line is unhooked for the batch: the caller calculates once.
   *
   * @param array<mixed> $items Array of items to add to cart
   *
   * @return list<array<string, mixed>> Results of batch processing
   */
  private function processBatchItems(array $items): array {
    $cart = $this->getCart();
    $this->ensureCartPositions($cart);
    $results = $this->withoutRecalculation($cart, function () use ($items, $cart): array {
      $results = [];

      foreach ($items as $index => $item) {
        $results[] = ['index' => $index] + $this->tryBatchItem(is_array($item) ? $item : [], $cart);
      }

      return $results;
    });

    $this->ensureCartPositions($cart);

    return $results;
  }

  /**
   * Process a single batch item, turning an exception into a failed result
   *
   * @param array<mixed> $item Item data with product_id, quantity, etc.
   *
   * @return array<string, mixed>
   */
  private function tryBatchItem(array $item, WC_Cart $cart): array {
    try {
      return $this->processSingleBatchItem($item, $cart);
    } catch (Exception $e) {
      return [
        'success' => false,
        'message' => $e->getMessage(),
        'cart_item_key' => null,
      ];
    }
  }

  /**
   * Process a single item in batch operation
   *
   * @param array<mixed> $item Item data with product_id, quantity, etc.
   * @param WC_Cart      $cart WooCommerce cart instance
   *
   * @return array<string, mixed> Processing result for the item, with `code` when WooCommerce refused it
   *
   * @throws Exception When the product ID is invalid or the product does not exist
   */
  private function processSingleBatchItem(array $item, WC_Cart $cart): array {
    $line = $this->cartLineArgs($item);

    if ($line['product_id'] <= 0) {
      throw new Exception('Invalid product ID');
    }

    $product = $this->findProduct($line['product_id']);
    $noticeCount = count($this->errorNotices());
    $newKey = $this->addCartLine($cart, $line);

    if ($newKey === null) {
      return ['success' => false] + $this->addFailure($cart, $product, $line, $noticeCount) + ['cart_item_key' => null];
    }

    $this->setLinePosition($cart, $newKey, $this->getNextCartPosition($cart));

    return [
      'success' => true,
      'message' => 'Item added to cart',
      'cart_item_key' => $newKey,
    ];
  }

  /**
   * Normalize the arguments of a cart line
   *
   * @param array<mixed> $args Raw product_id, quantity, variation_id and variation
   *
   * @return CartLine
   */
  private function cartLineArgs(array $args): array {
    $variation = $args['variation'] ?? [];

    return [
      'product_id' => Types::getSafeInt($args['product_id'] ?? 0),
      'quantity' => $this->quantityArg($args['quantity'] ?? 1) ?? 0,
      'variation_id' => Types::getSafeInt($args['variation_id'] ?? 0),
      'variation' => is_array($variation) ? $variation : [],
    ];
  }

  /**
   * A posted quantity as a whole number, null when it is not one
   */
  private function quantityArg(mixed $value): ?int {
    return is_int($value) ? $value : filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
  }

  /**
   * Get a product or fail
   *
   * @throws Exception When the product does not exist
   */
  private function findProduct(int $productId): WC_Product {
    $product = Types::getSafeWpValue(wc_get_product($productId));

    if (!$product instanceof WC_Product) {
      throw new Exception('Product not found');
    }

    return $product;
  }

  /**
   * Add a line or replace the one `cart_item_key` points to, keeping its place
   *
   * @param CartLine $line
   *
   * @throws Exception When the product or the replaced line does not exist
   */
  private function addOrReplaceCartLine(array $line, string $cartItemKey): Reply {
    $product = $this->findProduct($line['product_id']);
    $cart = $this->getCart();
    $noticeCount = count($this->errorNotices());
    [$previous, $newKey] = $this->withoutRecalculation($cart, function () use ($cart, $cartItemKey, $line): array {
      $previous = $cartItemKey !== '' ? $this->takeCartLine($cart, $cartItemKey) : null;
      $this->ensureCartPositions($cart);

      return [$previous, $this->addCartLine($cart, $line)];
    });

    if ($newKey === null) {
      if ($previous !== null) {
        // WooCommerce recalculates and saves the cart with the line back
        $cart->restore_cart_item($cartItemKey);
      }

      return new Reply(400, ['success' => false] + $this->addFailure($cart, $product, $line, $noticeCount));
    }

    $this->placeCartLine($cart, $newKey, $previous);
    $this->calculateCartTotals();

    return new Reply(200, [
      'success' => true,
      'message' => $previous !== null ? 'Cart item modified' : 'Item added to cart',
      'cart_item_key' => $newKey,
      'cart' => $this->formatCartData(),
    ]);
  }

  /**
   * Remove the line being replaced and remember where it stood
   *
   * @return array{index: int|false, position: mixed}
   *
   * @throws Exception When the cart has no such line
   */
  private function takeCartLine(WC_Cart $cart, string $cartItemKey): array {
    $cartItem = Types::getSafeWpValue($cart->get_cart_item($cartItemKey));

    if ($cartItem === null) {
      throw new Exception('Cart item not found');
    }

    $index = array_search($cartItemKey, array_keys($cart->get_cart()), true);
    $cart->remove_cart_item($cartItemKey);

    return ['index' => $index, 'position' => $cartItem['position'] ?? null];
  }

  /**
   * Give a new line its position, back where the replaced line stood, and persist it
   *
   * @param array{index: int|false, position: mixed}|null $previous The replaced line, if any
   */
  private function placeCartLine(WC_Cart $cart, string $newKey, ?array $previous): void {
    $this->setLinePosition($cart, $newKey, $previous['position'] ?? $this->getNextCartPosition($cart));

    if ($previous !== null && $previous['index'] !== false) {
      $this->repositionCartItem($cart, $newKey, $previous['index']);
    }

    $this->ensureCartPositions($cart);
  }

  /**
   * Store the position of a cart line
   */
  private function setLinePosition(WC_Cart $cart, string $key, mixed $position): void {
    $line = $cart->cart_contents[$key] ?? [];
    $cart->cart_contents[$key] = array_merge(is_array($line) ? $line : [], ['position' => $position]);
  }

  /**
   * Add a line through WooCommerce
   *
   * Runs the add-to-cart validation of WooCommerce forms first. Posted attributes only go
   * with a variation: WooCommerce stores those of any other product as they come.
   *
   * @param CartLine $line
   *
   * @return string|null The cart item key, null when WooCommerce refused the line
   */
  private function addCartLine(WC_Cart $cart, array $line): ?string {
    if ($line['quantity'] <= 0) {
      return null;
    }

    $variation = $this->lineVariation($line);

    if (!(bool) apply_filters('woocommerce_add_to_cart_validation', true, $line['product_id'], $line['quantity'], $line['variation_id'], $variation)) {
      return null;
    }

    $key = $cart->add_to_cart($line['product_id'], $line['quantity'], $line['variation_id'], $variation);

    return is_string($key) && $key !== '' ? $key : null;
  }

  /**
   * The posted attributes of a line, kept only when the line is a variation
   *
   * @param CartLine $line
   *
   * @return array<mixed>
   */
  private function lineVariation(array $line): array {
    if ($line['variation'] === []) {
      return [];
    }

    $product = Types::getSafeWpValue(wc_get_product($line['variation_id'] > 0 ? $line['variation_id'] : $line['product_id']));

    return $product instanceof WC_Product && $product->is_type('variation') ? $line['variation'] : [];
  }

  /**
   * Why WooCommerce refused a line: the error notice it queued, as plain text, and a stable code
   *
   * The error notices this line queued are removed afterwards so they do not pile up in the session;
   * notices queued before it are kept.
   *
   * @param CartLine $line
   * @param int      $noticeCount Number of error notices queued before the line was added
   *
   * @return array{message: string, code: string}
   */
  private function addFailure(WC_Cart $cart, WC_Product $product, array $line, int $noticeCount): array {
    $notices = array_slice($this->errorNotices(), $noticeCount);
    $message = $this->noticeText(end($notices));
    $failure = [
      'message' => $message !== '' ? $message : $this->addFallbackMessage($product),
      'code' => $this->addFailureCode($cart, $line),
    ];

    $this->dropErrorNoticesSince($noticeCount);

    return $failure;
  }

  /**
   * Remove the error notices queued after the first $noticeCount, keeping every earlier notice of any type
   */
  private function dropErrorNoticesSince(int $noticeCount): void {
    if (!function_exists('wc_get_notices') || !function_exists('wc_set_notices')) {
      return;
    }

    $notices = Types::getSafeArray(wc_get_notices());
    $notices['error'] = array_slice(Types::getSafeArray($notices['error'] ?? []), 0, $noticeCount);
    wc_set_notices($notices);
  }

  /**
   * Machine-readable reason of a refused line, following the checks of WC_Cart::add_to_cart()
   *
   * One of invalid_quantity, variation_required, not_purchasable, out_of_stock,
   * insufficient_stock or add_failed.
   *
   * @param CartLine $line
   */
  private function addFailureCode(WC_Cart $cart, array $line): string {
    $product = Types::getSafeWpValue(wc_get_product($line['variation_id'] > 0 ? $line['variation_id'] : $line['product_id']));

    return match (true) {
      $line['quantity'] <= 0 => 'invalid_quantity',
      !$product instanceof WC_Product => 'add_failed',
      $product->is_type('variable') => 'variation_required',
      !$product->is_purchasable() => 'not_purchasable',
      !$product->is_in_stock() => 'out_of_stock',
      !$product->has_enough_stock($line['quantity'] + $this->quantityInCart($cart, $product)) => 'insufficient_stock',
      default => 'add_failed',
    };
  }

  /**
   * Quantity of a product's stock already in the cart
   */
  private function quantityInCart(WC_Cart $cart, WC_Product $product): int {
    $quantities = Types::getSafeArray($cart->get_cart_item_quantities());

    return Types::getSafeInt($quantities[$product->get_stock_managed_by_id()] ?? 0);
  }

  /**
   * Message used when WooCommerce refused a line without a notice
   */
  private function addFallbackMessage(WC_Product $product): string {
    return $product->is_type('variable') ? 'Failed to add variation to cart' : 'Failed to add product to cart';
  }

  /**
   * Error notices WooCommerce has queued in the session
   *
   * @return array<int|string, mixed>
   */
  private function errorNotices(): array {
    return function_exists('wc_get_notices') ? Types::getSafeArray(wc_get_notices('error')) : [];
  }

  /**
   * A WooCommerce notice as plain text, without its "View cart" button
   */
  private function noticeText(mixed $notice): string {
    $html = Types::getSafeString(is_array($notice) ? ($notice['notice'] ?? '') : $notice);
    $html = (string) preg_replace('#<a\b[^>]*\bwc-forward\b[^>]*>.*?</a>#is', '', $html);

    return trim(html_entity_decode(wp_strip_all_tags($html, true), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
  }

  /**
   * Generate batch operation message
   *
   * @param int $successCount Number of successful additions
   * @param int $totalCount Total number of items processed
   * @return string Batch operation message
   */
  private function getBatchMessage(int $successCount, int $totalCount): string {
    if ($successCount === 0) {
      return 'No items were added to cart';
    }

    if ($successCount === $totalCount) {
      return "All {$totalCount} items added to cart successfully";
    }

    return "{$successCount} of {$totalCount} items added to cart";
  }

  /**
   * Empty the cart and recalculate totals
   */
  private function resetCart(): void {
    $cart = $this->getCart();

    $cart->empty_cart();
    $this->calculateCartTotals();
  }

  /**
   * Get the next position value for a new cart item
   * Ensures new items always appear at the end of the cart
   *
   * @param WC_Cart $cart The WooCommerce cart instance
   * @return float The position value for the new item
   */
  private function getNextCartPosition(WC_Cart $cart): float {
    $cartItems = $cart->get_cart();

    if (empty($cartItems)) {
      return 1.0;
    }

    $maxPosition = 0.0;

    foreach ($cartItems as $item) {
      if (isset($item['position'])) {
        $maxPosition = max($maxPosition, (float) $item['position']);
      }
    }

    // If no items have positions yet, start from 1
    if ($maxPosition === 0.0) {
      return 1.0;
    }

    // Add 1 to ensure the new item comes after the highest positioned item
    return $maxPosition + 1.0;
  }

  private function ensureCartPositions(WC_Cart $cart): void {
    // Guarantee every cart item owns a numeric position so the front-end can sort reliably.
    $next = $this->getNextCartPosition($cart);
    foreach ($cart->get_cart() as $key => $item) {
      if (!isset($item['position'])) {
        $cart->cart_contents[$key]['position'] = $next;
        $next += 1.0;
      }
    }

    // Persist modifications so next requests keep the value.
    if (method_exists($cart, 'set_session')) {
      $cart->set_session();
    }
  }
}
