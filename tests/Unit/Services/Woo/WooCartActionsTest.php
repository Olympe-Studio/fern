<?php declare(strict_types=1);

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Fern\Core\Services\Actions\Action;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Woo\WooCartActions;

/**
 * Concrete host exposing the WooCartActions trait so its protected and private
 * members can be exercised through reflection.
 */
class CartActionsHost {
  use WooCartActions;
}

/**
 * Request double that bypasses the heavy Singleton constructor and returns a
 * caller-controlled Action. Request extends Singleton (final __wakeup) so it
 * cannot be mocked by Mockery; subclassing with a no-op constructor is the
 * reliable way to inject a controlled action.
 */
class WooFakeRequest extends Request {
  public function __construct(private Action $stubAction) {}

  public function getAction(): Action {
    return $this->stubAction;
  }
}

/**
 * Minimal WooCommerce coupon/discount doubles so validateCoupon() can exercise
 * its real branches without a live WooCommerce.
 */
if (!class_exists('WC_Coupon')) {
  class WC_Coupon {
    public function __construct(public string $code = '') {}
  }
}

if (!class_exists('WC_Discounts')) {
  /**
   * WC_Discounts::$nextResult drives is_coupon_valid(): a bool, a WP_Error, or a
   * Throwable (which is rethrown to reach validateCoupon()'s catch path).
   */
  class WC_Discounts {
    /** @var mixed */
    public static $nextResult = true;

    public function __construct(mixed $cart) {}

    public function is_coupon_valid(mixed $coupon): mixed {
      if (self::$nextResult instanceof Throwable) {
        throw self::$nextResult;
      }

      return self::$nextResult;
    }
  }
}

/**
 * In-memory WooCommerce session: a guest has no session until something starts
 * it, as with WC_Session_Handler.
 */
if (!class_exists('WC_Session')) {
  abstract class WC_Session {}
}

if (!class_exists('WC_Session_Handler')) {
  class WC_Session_Handler extends WC_Session {
    /** @var array<string, mixed> */
    public array $data = [];

    public function __construct(public bool $started = true) {}

    public function get(string $key, mixed $default = null): mixed {
      return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void {
      $this->data[$key] = $value;
    }

    public function has_session(): bool {
      return $this->started;
    }

    public function set_customer_session_cookie(bool $set): void {
      $this->started = $set;
    }
  }
}

/**
 * Interface exposing set_session so a Mockery cart can report it through
 * method_exists() (Mockery only defines real methods for declared members).
 */
interface WooCartWithSession {
  public function set_session(): void;
}

function cartHost(): CartActionsHost {
  return new CartActionsHost();
}

/**
 * @param array<string, mixed> $args
 */
function wooMakeRequest(array $args): Request {
  $action = Mockery::mock(Action::class);
  $action->shouldReceive('get')->andReturnUsing(static fn (string $key) => $args[$key] ?? null);

  return new WooFakeRequest($action);
}

/**
 * Stubs the WC() accessor so getCart() resolves the provided cart mock.
 */
function stubWcWithCart(Mockery\MockInterface $cart): Mockery\MockInterface {
  $wc = Mockery::mock('WooCommerce');
  $wc->cart = $cart;
  $wc->session = Mockery::mock();
  Functions\when('WC')->justReturn($wc);
  stubWooNotices();

  return $cart;
}

/**
 * Stubs the WooCommerce notice store with a list the test can grow by
 * reference, the way WC_Cart::add_to_cart() queues an error notice.
 *
 * @param array<int, array{notice: string, data: array<mixed>}> $notices
 */
function stubWooNotices(array &$notices = []): void {
  Functions\when('wc_get_notices')->alias(static function (string $type = '') use (&$notices): array {
    return $type === 'error' ? $notices : ['error' => $notices];
  });
  Functions\when('wc_set_notices')->alias(static function (array $all) use (&$notices): void {
    $notices = $all['error'] ?? [];
  });
  Functions\when('wp_strip_all_tags')->alias(
    static fn (string $text, bool $removeBreaks = false): string => trim((string) preg_replace('/[\r\n\t ]+/', ' ', strip_tags($text))),
  );
}

/**
 * Builds a cart whose get_cart() reflects its live contents, whose add_to_cart()
 * writes the session before returning (as WooCommerce's calculate_totals hook
 * does) and whose set_session() records each persisted snapshot.
 *
 * @param array<string, mixed> $contents
 * @param list<array<string, mixed>> $sessions
 */
function sessionCart(array $contents, array &$sessions): Mockery\MockInterface {
  $cart = Mockery::mock('WC_Cart, ' . WooCartWithSession::class);
  $cart->cart_contents = $contents;
  $cart->shouldReceive('get_cart')->andReturnUsing(static fn (): array => $cart->cart_contents);
  $cart->shouldReceive('set_session')->andReturnUsing(static function () use ($cart, &$sessions): void {
    $sessions[] = $cart->cart_contents;
  });
  $cart->shouldReceive('add_to_cart')->andReturnUsing(static function (int $productId) use ($cart): string {
    $key = 'k' . $productId;
    $cart->cart_contents[$key] = ['product_id' => $productId, 'quantity' => 1];
    $cart->set_session();

    return $key;
  });

  return $cart;
}

function makeCart(): Mockery\MockInterface {
  return Mockery::mock('WC_Cart');
}

/**
 * Invokes a protected/private trait method through reflection.
 */
function invokeHost(CartActionsHost $host, string $method, mixed ...$args): mixed {
  $ref = new ReflectionMethod($host, $method);

  return $ref->invoke($host, ...$args);
}

function priceFuncStubs(): void {
  Functions\when('wc_get_price_decimal_separator')->justReturn('.');
  Functions\when('wc_get_price_thousand_separator')->justReturn(',');
  Functions\when('wc_get_price_decimals')->justReturn(2);
  Functions\when('get_woocommerce_price_format')->justReturn('%1$s%2$s');
  Functions\when('get_woocommerce_currency_symbol')->justReturn('$');
}

/**
 * Builds an empty cart mock wired for calculateCartTotals() and formatCartData()
 * so cart-mutation flows can format their response without a real WooCommerce.
 */
function emptyCalculableCart(): Mockery\MockInterface {
  priceFuncStubs();

  $cart = makeCart();
  $cart->cart_contents = [];
  $cart->shouldReceive('get_cart')->andReturn([]);
  $cart->shouldReceive('calculate_shipping');
  $cart->shouldReceive('calculate_fees');
  $cart->shouldReceive('calculate_totals');
  $cart->shouldReceive('get_subtotal')->andReturn(0.0);
  $cart->shouldReceive('get_total')->andReturn(0.0);
  $cart->shouldReceive('get_cart_contents_count')->andReturn(0);
  $cart->shouldReceive('get_total_tax')->andReturn(0.0);
  $cart->shouldReceive('needs_shipping')->andReturn(false);
  $cart->shouldReceive('get_shipping_total')->andReturn(0.0);

  return $cart;
}

/**
 * Like emptyCalculableCart() but pre-loaded with the given contents so
 * position and reposition bookkeeping has real keys to work with.
 *
 * @param array<string, mixed> $contents
 */
function calculableCartWith(array $contents): Mockery\MockInterface {
  priceFuncStubs();

  $cart = makeCart();
  $cart->cart_contents = $contents;
  $cart->shouldReceive('get_cart')->andReturn($contents);
  $cart->shouldReceive('calculate_shipping');
  $cart->shouldReceive('calculate_fees');
  $cart->shouldReceive('calculate_totals');
  $cart->shouldReceive('get_subtotal')->andReturn(0.0);
  $cart->shouldReceive('get_total')->andReturn(0.0);
  $cart->shouldReceive('get_cart_contents_count')->andReturn(0);
  $cart->shouldReceive('get_total_tax')->andReturn(0.0);
  $cart->shouldReceive('needs_shipping')->andReturn(false);
  $cart->shouldReceive('get_shipping_total')->andReturn(0.0);

  return $cart;
}

/**
 * Hooks on which WC_Cart registers calculate_totals() in its constructor.
 */
const WOO_RECALCULATING_HOOKS = [
  'woocommerce_add_to_cart',
  'woocommerce_applied_coupon',
  'woocommerce_removed_coupon',
  'woocommerce_cart_item_removed',
  'woocommerce_cart_item_restored',
];

/**
 * Builds a cart that recalculates the way WC_Cart does, and records each calculation in $calls:
 * calculate_totals() runs the shipping and the fees of a cart that has lines, a change runs
 * calculate_totals() through the hook WooCommerce registers for it, and set_quantity() runs it
 * unless told not to.
 *
 * @param array<string, mixed> $contents
 * @param list<string> $calls
 */
function recalculatingCart(array $contents, array &$calls): Mockery\MockInterface {
  priceFuncStubs();
  Functions\when('get_woocommerce_currency')->justReturn('USD');

  $product = Mockery::mock('WC_Product')->shouldIgnoreMissing();
  $product->shouldReceive('is_on_sale')->andReturn(false);
  $cart = makeCart();
  $cart->cart_contents = array_map(static fn (array $line): array => $line + ['data' => $product], $contents);
  $recalculate = static function (string $hook) use ($cart): void {
    if (has_action($hook, [$cart, 'calculate_totals']) !== false) {
      $cart->calculate_totals();
    }
  };
  $cart->shouldReceive('calculate_totals')->andReturnUsing(static function () use ($cart, &$calls): void {
    $calls[] = 'calculate_totals';

    if ($cart->cart_contents !== []) {
      $cart->calculate_shipping();
      $cart->calculate_fees();
    }
  });
  $cart->shouldReceive('calculate_shipping')->andReturnUsing(static function () use (&$calls): array {
    $calls[] = 'calculate_shipping';

    return [];
  });
  $cart->shouldReceive('calculate_fees')->andReturnUsing(static function () use (&$calls): void {
    $calls[] = 'calculate_fees';
  });
  $cart->shouldReceive('get_cart')->andReturnUsing(static fn (): array => $cart->cart_contents);
  $cart->shouldReceive('get_cart_item')->andReturnUsing(static fn (string $key): array => $cart->cart_contents[$key] ?? []);
  $cart->shouldReceive('remove_cart_item')->andReturnUsing(static function (string $key) use ($cart, $recalculate): bool {
    unset($cart->cart_contents[$key]);
    $recalculate('woocommerce_cart_item_removed');

    return true;
  });
  $cart->shouldReceive('set_quantity')->andReturnUsing(static function (string $key, int $quantity, bool $refresh = true) use ($cart): bool {
    if ($quantity === 0) {
      return $cart->remove_cart_item($key);
    }

    $cart->cart_contents[$key]['quantity'] = $quantity;

    if ($refresh) {
      $cart->calculate_totals();
    }

    return true;
  });
  $cart->shouldReceive('add_to_cart')->andReturnUsing(static function (int $productId) use ($cart, $product, $recalculate): string {
    $cart->cart_contents['k' . $productId] = ['product_id' => $productId, 'quantity' => 1, 'data' => $product];
    $recalculate('woocommerce_add_to_cart');

    return 'k' . $productId;
  });
  $cart->shouldReceive('get_applied_coupons')->andReturn([]);
  $cart->shouldReceive('apply_coupon')->andReturnUsing(static function () use ($recalculate): bool {
    $recalculate('woocommerce_applied_coupon');

    return true;
  });
  $cart->shouldReceive('remove_coupon')->andReturnUsing(static function () use ($recalculate): bool {
    $recalculate('woocommerce_removed_coupon');

    return true;
  });
  $cart->shouldReceive('get_subtotal')->andReturn(0.0);
  $cart->shouldReceive('get_total')->andReturn(0.0);
  $cart->shouldReceive('get_cart_contents_count')->andReturn(1);
  $cart->shouldReceive('get_total_tax')->andReturn(0.0);
  $cart->shouldReceive('needs_shipping')->andReturn(true);
  $cart->shouldReceive('get_shipping_total')->andReturn(0.0);

  foreach (WOO_RECALCULATING_HOOKS as $hook) {
    add_action($hook, [$cart, 'calculate_totals'], 20, 0);
  }

  return $cart;
}

/**
 * Stubs wc_get_product() with a product that is a variation, as WooCommerce
 * loads the variation_id of a variable product's line.
 */
function stubVariationProduct(): Mockery\MockInterface {
  $variation = Mockery::mock('WC_Product');
  $variation->shouldReceive('is_type')->andReturnUsing(static fn (string $type): bool => $type === 'variation');
  Functions\when('wc_get_product')->justReturn($variation);

  return $variation;
}

afterEach(function (): void {
  (new ReflectionProperty(\Fern\Core\Services\Woo\Woocommerce::class, 'config'))->setValue(null, []);
  WC_Discounts::$nextResult = true;
});

describe('calculateSaleAmount', function (): void {
  it('computes the discount percentage when on sale', function (float $regular, float $sale, int $expected): void {
    expect(invokeHost(cartHost(), 'calculateSaleAmount', $regular, $sale, true))->toBe($expected);
  })->with([
    'half off' => [100.0, 50.0, 50],
    'rounded' => [99.0, 66.0, 33],
    'tiny' => [10.0, 9.5, 5],
  ]);

  it('returns null when not on sale', function (): void {
    expect(invokeHost(cartHost(), 'calculateSaleAmount', 100.0, 50.0, false))->toBeNull();
  });

  it('returns null when the regular price is zero or negative', function (): void {
    expect(invokeHost(cartHost(), 'calculateSaleAmount', 0.0, 0.0, true))->toBeNull();
  });
});

describe('getBatchMessage', function (): void {
  it('reports the right message per success ratio', function (int $success, int $total, string $expected): void {
    expect(invokeHost(cartHost(), 'getBatchMessage', $success, $total))->toBe($expected);
  })->with([
    'none' => [0, 3, 'No items were added to cart'],
    'all' => [3, 3, 'All 3 items added to cart successfully'],
    'partial' => [2, 3, '2 of 3 items added to cart'],
  ]);
});

describe('validateVariationData', function (): void {
  it('coerces every value to a safe string', function (): void {
    $result = invokeHost(cartHost(), 'validateVariationData', [
      'color' => 'red',
      'size' => 42,
      'flag' => true,
    ]);

    expect($result)->toBe(['color' => 'red', 'size' => '42', 'flag' => '1']);
  });

  it('returns an empty array for empty input', function (): void {
    expect(invokeHost(cartHost(), 'validateVariationData', []))->toBe([]);
  });
});

describe('getEmptyCartData', function (): void {
  it('returns a zeroed cart structure, its amounts formatted as zero', function (): void {
    Functions\when('WC')->justReturn(Mockery::mock('WooCommerce'));
    priceFuncStubs();

    $data = invokeHost(cartHost(), 'getEmptyCartData');

    expect($data)
      ->toHaveKeys(['items', 'subtotal', 'total', 'item_count', 'tax_total', 'tax_total_numeric', 'needs_shipping', 'shipping_total', 'shipping_total_numeric'])
      ->and($data['items'])->toBe([])
      ->and($data['item_count'])->toBe(0)
      ->and($data['needs_shipping'])->toBeFalse()
      ->and([$data['subtotal'], $data['total'], $data['tax_total'], $data['shipping_total']])->toBe(['$0.00', '$0.00', '$0.00', '$0.00']);
  });
});

describe('getNextCartPosition', function (): void {
  it('returns 1.0 for an empty cart', function (): void {
    $cart = makeCart();
    $cart->shouldReceive('get_cart')->andReturn([]);

    expect(invokeHost(cartHost(), 'getNextCartPosition', $cart))->toBe(1.0);
  });

  it('returns 1.0 when no item declares a position', function (): void {
    $cart = makeCart();
    $cart->shouldReceive('get_cart')->andReturn(['a' => [], 'b' => []]);

    expect(invokeHost(cartHost(), 'getNextCartPosition', $cart))->toBe(1.0);
  });

  it('returns one past the highest position', function (): void {
    $cart = makeCart();
    $cart->shouldReceive('get_cart')->andReturn([
      'a' => ['position' => 2.0],
      'b' => ['position' => 5.0],
    ]);

    expect(invokeHost(cartHost(), 'getNextCartPosition', $cart))->toBe(6.0);
  });
});

describe('ensureCartPositions', function (): void {
  it('assigns sequential positions to items lacking one', function (): void {
    $cart = makeCart();
    $cart->cart_contents = [];
    $cart->shouldReceive('get_cart')->andReturn(['a' => [], 'b' => []]);

    invokeHost(cartHost(), 'ensureCartPositions', $cart);

    expect($cart->cart_contents['a']['position'])->toBe(1.0)
      ->and($cart->cart_contents['b']['position'])->toBe(2.0);
  });

  it('leaves existing positions untouched', function (): void {
    $cart = makeCart();
    $cart->cart_contents = [];
    $cart->shouldReceive('get_cart')->andReturn([
      'a' => ['position' => 3.0],
      'b' => ['position' => 4.0],
    ]);

    invokeHost(cartHost(), 'ensureCartPositions', $cart);

    expect($cart->cart_contents)->toBe([]);
  });

  it('persists positions through set_session when the cart supports it', function (): void {
    $cart = Mockery::mock('WC_Cart, ' . WooCartWithSession::class);
    $cart->cart_contents = [];
    $cart->shouldReceive('get_cart')->andReturn(['a' => []]);
    $cart->shouldReceive('set_session')->once();

    invokeHost(cartHost(), 'ensureCartPositions', $cart);

    expect($cart->cart_contents['a']['position'])->toBe(1.0);
  });
});

describe('repositionCartItem', function (): void {
  it('moves an item to the target index', function (): void {
    $cart = makeCart();
    $contents = [
      'a' => ['position' => 1.0],
      'b' => ['position' => 2.0],
      'c' => ['position' => 3.0],
    ];
    $cart->cart_contents = $contents;
    $cart->shouldReceive('get_cart')->andReturn($contents);

    invokeHost(cartHost(), 'repositionCartItem', $cart, 'c', 0);

    expect(array_keys($cart->cart_contents))->toBe(['c', 'a', 'b']);
  });

  it('does nothing when the item is missing', function (): void {
    $cart = makeCart();
    $cart->cart_contents = ['a' => []];
    $cart->shouldReceive('get_cart')->andReturn(['a' => []]);

    invokeHost(cartHost(), 'repositionCartItem', $cart, 'missing', 0);

    expect(array_keys($cart->cart_contents))->toBe(['a']);
  });

  it('does nothing when the target index is out of bounds', function (): void {
    $cart = makeCart();
    $contents = ['a' => [], 'b' => []];
    $cart->cart_contents = $contents;
    $cart->shouldReceive('get_cart')->andReturn($contents);

    invokeHost(cartHost(), 'repositionCartItem', $cart, 'a', 5);

    expect(array_keys($cart->cart_contents))->toBe(['a', 'b']);
  });

  it('does nothing when the item is already at the target index', function (): void {
    $cart = makeCart();
    $contents = ['a' => [], 'b' => []];
    $cart->cart_contents = $contents;
    $cart->shouldReceive('get_cart')->andReturn($contents);

    invokeHost(cartHost(), 'repositionCartItem', $cart, 'a', 0);

    expect(array_keys($cart->cart_contents))->toBe(['a', 'b']);
  });
});

describe('getProductImage', function (): void {
  it('returns null when the product has no image id', function (): void {
    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('get_image_id')->andReturn(0);

    expect(invokeHost(cartHost(), 'getProductImage', $product))->toBeNull();
  });

  it('resolves the thumbnail url through wp_get_attachment_image_url', function (): void {
    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('get_image_id')->andReturn(99);
    Functions\when('wp_get_attachment_image_url')->justReturn('https://shop.test/img.jpg');

    expect(invokeHost(cartHost(), 'getProductImage', $product))->toBe('https://shop.test/img.jpg');
  });
});

describe('getCart', function (): void {
  it('returns the cart from the WC() container', function (): void {
    $cart = makeCart();
    stubWcWithCart($cart);

    expect(invokeHost(cartHost(), 'getCart'))->toBe($cart);
  });

  it('throws when the WC() cart is not a WC_Cart instance', function (): void {
    $wc = Mockery::mock('WooCommerce');
    $wc->cart = null;
    Functions\when('WC')->justReturn($wc);

    expect(fn () => invokeHost(cartHost(), 'getCart'))
      ->toThrow(Exception::class, 'Invalid WooCommerce cart instance');
  });
});

describe('getEcommerceContent', function (): void {
  it('replies with the localized texts', function (): void {
    $reply = cartHost()->getEcommerceContent(wooMakeRequest([]));

    $body = $reply->getBody();

    expect($reply)->toBeInstanceOf(Reply::class)
      ->and($body['success'])->toBeTrue()
      ->and($body['texts'])->toHaveKey('cart');
  });
});

describe('getInitialState', function (): void {
  it('replies with cart and config on success', function (): void {
    stubWcWithCart(emptyCalculableCart());
    (new ReflectionProperty(\Fern\Core\Services\Woo\Woocommerce::class, 'config'))
      ->setValue(null, ['currency' => 'USD']);

    $reply = cartHost()->getInitialState(wooMakeRequest([]));
    $body = $reply->getBody();

    expect($body['success'])->toBeTrue()
      ->and($body['cart']['items'])->toBe([])
      ->and($body['cart']['item_count'])->toBe(0)
      ->and($body['config'])->toBe(['currency' => 'USD']);
  });

  it('replies 400 when the cart cannot be resolved', function (): void {
    $wc = Mockery::mock('WooCommerce');
    $wc->cart = null;
    Functions\when('WC')->justReturn($wc);

    $reply = cartHost()->getInitialState(wooMakeRequest([]));

    expect($reply->getBody()['success'])->toBeFalse()
      ->and($reply->getBody()['message'])->toBe('Invalid WooCommerce cart instance');
  });
});

describe('clearCart', function (): void {
  it('empties the cart and returns the formatted result', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('empty_cart')->once();
    stubWcWithCart($cart);

    $reply = cartHost()->clearCart(wooMakeRequest([]));

    expect($reply->getBody()['success'])->toBeTrue()
      ->and($reply->getBody()['message'])->toBe('Cart cleared');
  });

  it('replies 400 when resetting the cart throws', function (): void {
    $wc = Mockery::mock('WooCommerce');
    $wc->cart = null;
    Functions\when('WC')->justReturn($wc);

    $reply = cartHost()->clearCart(wooMakeRequest([]));

    expect($reply->getBody()['success'])->toBeFalse();
  });
});

describe('getCartContents', function (): void {
  it('recalculates and returns the cart data', function (): void {
    stubWcWithCart(emptyCalculableCart());

    $reply = cartHost()->getCartContents(wooMakeRequest([]));

    expect($reply->getBody()['success'])->toBeTrue()
      ->and($reply->getBody()['cart']['item_count'])->toBe(0);
  });
});

describe('totals calculation', function (): void {
  it('calculates the totals, the shipping and the fees once per action', function (string $method, array $args): void {
    $calls = [];
    $cart = recalculatingCart([
      'k1' => ['product_id' => 1, 'quantity' => 1, 'position' => 1.0],
      'k9' => ['product_id' => 9, 'quantity' => 1, 'position' => 2.0],
    ], $calls);
    stubWcWithCart($cart);
    Functions\when('wc_format_coupon_code')->returnArg();
    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->andReturn(false);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->{$method}(wooMakeRequest($args));

    expect($reply->toArray()['status'])->toBe(200)
      ->and($calls)->toBe(['calculate_totals', 'calculate_shipping', 'calculate_fees'])
      ->and(array_map(static fn (string $hook): mixed => has_action($hook, [$cart, 'calculate_totals']), WOO_RECALCULATING_HOOKS))
      ->toBe(array_fill(0, count(WOO_RECALCULATING_HOOKS), 20));
  })->with([
    'getCartContents' => ['getCartContents', []],
    'updateCartItemQuantity' => ['updateCartItemQuantity', ['cart_item_key' => 'k1', 'quantity' => 3]],
    'updateCartItem, quantity only' => ['updateCartItem', ['cart_item_key' => 'k1', 'quantity' => 3]],
    'updateCartItem, new variation' => ['updateCartItem', ['cart_item_key' => 'k1', 'product_id' => 2, 'variation_id' => 7]],
    'removeFromCart' => ['removeFromCart', ['cart_item_key' => 'k1']],
    'addToCart' => ['addToCart', ['product_id' => 2]],
    'batchAddToCart' => ['batchAddToCart', ['items' => [['product_id' => 2], ['product_id' => 3]]]],
    'applyCoupon' => ['applyCoupon', ['coupon' => 'save10']],
    'removeCoupon' => ['removeCoupon', ['coupon' => 'save10']],
  ]);
});

describe('addToCart', function (): void {
  it('adds a new product and assigns a position', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('add_to_cart')->once()->andReturn('newkey');
    stubWcWithCart($cart);

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->andReturn(false);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->addToCart(wooMakeRequest(['product_id' => 42, 'quantity' => 2]));
    $body = $reply->getBody();

    expect($body['success'])->toBeTrue()
      ->and($body['message'])->toBe('Item added to cart')
      ->and($body['cart_item_key'])->toBe('newkey')
      ->and($cart->cart_contents['newkey']['position'])->toBe(1.0);
  });

  it('replies 400 when the product does not exist', function (): void {
    stubWcWithCart(emptyCalculableCart());
    Functions\when('wc_get_product')->justReturn(false);

    $reply = cartHost()->addToCart(wooMakeRequest(['product_id' => 999]));

    expect($reply->getBody()['success'])->toBeFalse()
      ->and($reply->getBody()['message'])->toBe('Product not found');
  });

  it('replies 400 with a variable-product message when add_to_cart fails', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('add_to_cart')->andReturn(false);
    stubWcWithCart($cart);

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->with('variable')->andReturn(true);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->addToCart(wooMakeRequest(['product_id' => 42]));

    expect($reply->getBody()['success'])->toBeFalse()
      ->and($reply->getBody()['message'])->toBe('Failed to add variation to cart')
      ->and($reply->getBody()['code'])->toBe('variation_required');
  });

  it('replies 400 with the notice WooCommerce queued, as plain text, and drops only that notice', function (): void {
    $notices = [['notice' => 'An older notice', 'data' => []]];
    $cart = emptyCalculableCart();
    stubWcWithCart($cart);
    stubWooNotices($notices);
    $cart->shouldReceive('add_to_cart')->andReturnUsing(static function () use (&$notices): bool {
      $notices[] = ['notice' => 'You cannot add &quot;ML-040&quot; to the cart because the product is out of stock.', 'data' => []];

      return false;
    });

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->andReturn(false);
    $product->shouldReceive('is_purchasable')->andReturn(true);
    $product->shouldReceive('is_in_stock')->andReturn(false);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->addToCart(wooMakeRequest(['product_id' => 42]));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody())->toBe([
        'success' => false,
        'message' => 'You cannot add "ML-040" to the cart because the product is out of stock.',
        'code' => 'out_of_stock',
      ])
      ->and($notices)->toBe([['notice' => 'An older notice', 'data' => []]]);
  });

  it('falls back to a generic message when WooCommerce refused the line silently', function (): void {
    $notices = [['notice' => 'An older notice', 'data' => []]];
    $cart = emptyCalculableCart();
    $cart->shouldReceive('add_to_cart')->andReturn(false);
    stubWcWithCart($cart);
    stubWooNotices($notices);

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->andReturn(false);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->addToCart(wooMakeRequest(['product_id' => 42, 'quantity' => 0]));

    expect($reply->getBody()['message'])->toBe('Failed to add product to cart')
      ->and($reply->getBody()['code'])->toBe('invalid_quantity');
  });

  it('replies 400 when the referenced cart item is missing', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('gone')->andReturn(false);
    stubWcWithCart($cart);

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->andReturn(false);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->addToCart(wooMakeRequest([
      'product_id' => 42,
      'cart_item_key' => 'gone',
    ]));

    expect($reply->getBody()['success'])->toBeFalse()
      ->and($reply->getBody()['message'])->toBe('Cart item not found');
  });

  it('modifies an existing line and preserves its position', function (): void {
    $cart = calculableCartWith(['abc' => ['position' => 2.0]]);
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['position' => 2.0]);
    $cart->shouldReceive('remove_cart_item')->with('abc');
    $cart->shouldReceive('add_to_cart')->andReturn('newkey');
    stubWcWithCart($cart);

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->andReturn(false);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->addToCart(wooMakeRequest([
      'product_id' => 42,
      'quantity' => 1,
      'cart_item_key' => 'abc',
    ]));
    $body = $reply->getBody();

    expect($body['success'])->toBeTrue()
      ->and($body['message'])->toBe('Cart item modified')
      ->and($body['cart_item_key'])->toBe('newkey')
      ->and($cart->cart_contents['newkey']['position'])->toBe(2.0);
  });

  it('restores the line it replaced when WooCommerce refuses the new quantity', function (): void {
    $cart = calculableCartWith(['abc' => ['position' => 2.0]]);
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['position' => 2.0]);
    $cart->shouldReceive('remove_cart_item')->with('abc');
    $cart->shouldReceive('add_to_cart')->andReturn(false);
    $cart->shouldReceive('restore_cart_item')->once()->with('abc')->andReturn(true);
    stubWcWithCart($cart);

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->andReturn(false);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->addToCart(wooMakeRequest([
      'product_id' => 42,
      'quantity' => 0,
      'cart_item_key' => 'abc',
    ]));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody()['code'])->toBe('invalid_quantity');
  });

  it('drops the attributes posted with a product that is not a variation', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('add_to_cart')->once()->with(42, 1, 0, [])->andReturn('newkey');
    stubWcWithCart($cart);

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->andReturn(false);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->addToCart(wooMakeRequest([
      'product_id' => 42,
      'quantity' => 1,
      'variation' => ['Remise commerciale' => '-50 %', '_reduced_stock' => '500'],
    ]));

    expect($reply->getBody()['success'])->toBeTrue();
  });

  it('passes the attributes posted with a variation on to WooCommerce', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('add_to_cart')->once()->with(42, 1, 7, ['attribute_pa_color' => 'red'])->andReturn('newkey');
    stubWcWithCart($cart);

    $variation = Mockery::mock('WC_Product');
    $variation->shouldReceive('is_type')->with('variation')->andReturn(true);
    Functions\when('wc_get_product')->justReturn($variation);

    $reply = cartHost()->addToCart(wooMakeRequest([
      'product_id' => 42,
      'quantity' => 1,
      'variation_id' => 7,
      'variation' => ['attribute_pa_color' => 'red'],
    ]));

    expect($reply->getBody()['success'])->toBeTrue();
  });

  it('refuses a line the add-to-cart validation filter rejects, as WooCommerce forms do', function (): void {
    $notices = [];
    $cart = emptyCalculableCart();
    $cart->shouldNotReceive('add_to_cart');
    stubWcWithCart($cart);
    stubWooNotices($notices);
    Filters\expectApplied('woocommerce_add_to_cart_validation')
      ->once()
      ->with(true, 42, 1, 0, [])
      ->andReturnUsing(static function () use (&$notices): bool {
        $notices[] = ['notice' => 'This product is protected and cannot be purchased.', 'data' => []];

        return false;
      });

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->andReturn(false);
    $product->shouldReceive('is_purchasable')->andReturn(true);
    $product->shouldReceive('is_in_stock')->andReturn(true);
    $product->shouldReceive('get_stock_managed_by_id')->andReturn(42);
    $product->shouldReceive('has_enough_stock')->andReturn(true);
    $cart->shouldReceive('get_cart_item_quantities')->andReturn([]);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->addToCart(wooMakeRequest(['product_id' => 42, 'quantity' => 1]));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody()['message'])->toBe('This product is protected and cannot be purchased.')
      ->and($notices)->toBe([]);
  });

  it('refuses a quantity that is not a whole number instead of truncating it', function (mixed $quantity): void {
    $cart = emptyCalculableCart();
    $cart->shouldNotReceive('add_to_cart');
    stubWcWithCart($cart);

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->andReturn(false);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->addToCart(wooMakeRequest(['product_id' => 42, 'quantity' => $quantity]));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody()['code'])->toBe('invalid_quantity');
  })->with([
    'decimal' => [2.9],
    'trailing text' => ['3abc'],
    'beyond an integer' => [1e30],
    'array' => [[3]],
  ]);
});

describe('batchAddToCart', function (): void {
  it('rejects an empty items array', function (): void {
    $reply = cartHost()->batchAddToCart(wooMakeRequest(['items' => []]));

    expect($reply->getBody()['success'])->toBeFalse()
      ->and($reply->getBody()['message'])->toBe('Items array is required and cannot be empty');
  });

  it('processes a mix of valid and invalid items', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('add_to_cart')->andReturn('k1');
    stubWcWithCart($cart);

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->andReturn(false);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->batchAddToCart(wooMakeRequest(['items' => [
      ['product_id' => 1, 'quantity' => 1],
      ['product_id' => 0],
    ]]));
    $body = $reply->getBody();

    expect($body['success'])->toBeTrue()
      ->and($body['results'])->toHaveCount(2)
      ->and($body['results'][0]['success'])->toBeTrue()
      ->and($body['results'][1]['success'])->toBeFalse()
      ->and($body['results'][1]['message'])->toBe('Invalid product ID')
      ->and($body['message'])->toBe('1 of 2 items added to cart');
  });

  it('replies 400 when the cart cannot be resolved', function (): void {
    $wc = Mockery::mock('WooCommerce');
    $wc->cart = null;
    Functions\when('WC')->justReturn($wc);

    $reply = cartHost()->batchAddToCart(wooMakeRequest(['items' => [['product_id' => 1]]]));

    expect($reply->getBody()['success'])->toBeFalse()
      ->and($reply->getBody()['message'])->toBe('Invalid WooCommerce cart instance');
  });

  it('reports product-not-found for a missing product', function (): void {
    stubWcWithCart(emptyCalculableCart());
    Functions\when('wc_get_product')->justReturn(false);

    $reply = cartHost()->batchAddToCart(wooMakeRequest(['items' => [['product_id' => 7]]]));
    $body = $reply->getBody();

    expect($body['success'])->toBeFalse()
      ->and($body['results'][0]['success'])->toBeFalse()
      ->and($body['results'][0]['message'])->toBe('Product not found');
  });

  it('reports an add failure for a variable product', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('add_to_cart')->andReturn(false);
    stubWcWithCart($cart);

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->with('variable')->andReturn(true);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->batchAddToCart(wooMakeRequest(['items' => [['product_id' => 8]]]));
    $body = $reply->getBody();

    expect($body['results'][0]['success'])->toBeFalse()
      ->and($body['results'][0]['message'])->toBe('Failed to add variation to cart')
      ->and($body['results'][0]['code'])->toBe('variation_required');
  });

  it('reports the reason WooCommerce gave for each refused item', function (): void {
    $notices = [];
    $cart = emptyCalculableCart();
    stubWcWithCart($cart);
    stubWooNotices($notices);
    $cart->shouldReceive('get_cart_item_quantities')->andReturn([9 => 2]);
    $cart->shouldReceive('add_to_cart')->andReturnUsing(static function (int $productId) use (&$notices): string|bool {
      if ($productId === 1) {
        return 'k1';
      }

      $notices[] = ['notice' => 'You cannot add that amount to the cart &mdash; we have 2 in stock and you already have 2 in your cart. <a href="/cart/" class="button wc-forward">View cart</a>', 'data' => []];

      return false;
    });

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->andReturn(false);
    $product->shouldReceive('is_purchasable')->andReturn(true);
    $product->shouldReceive('is_in_stock')->andReturn(true);
    $product->shouldReceive('get_stock_managed_by_id')->andReturn(9);
    $product->shouldReceive('has_enough_stock')->with(3)->andReturn(false);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->batchAddToCart(wooMakeRequest(['items' => [
      ['product_id' => 1],
      ['product_id' => 2],
    ]]));
    $body = $reply->getBody();

    expect($body['success'])->toBeTrue()
      ->and($body['results'][0]['success'])->toBeTrue()
      ->and($body['results'][1])->toBe([
        'index' => 1,
        'success' => false,
        'message' => 'You cannot add that amount to the cart — we have 2 in stock and you already have 2 in your cart.',
        'code' => 'insufficient_stock',
        'cart_item_key' => null,
      ])
      ->and($notices)->toBe([]);
  });

  it('persists the position of every added line, the last one included', function (): void {
    $sessions = [];
    $cart = sessionCart(['old' => ['product_id' => 3, 'quantity' => 1]], $sessions);
    stubWcWithCart($cart);

    $product = Mockery::mock('WC_Product');
    Functions\when('wc_get_product')->justReturn($product);

    $results = invokeHost(cartHost(), 'processBatchItems', [
      ['product_id' => 1],
      ['product_id' => 2],
    ]);
    $persisted = end($sessions);

    expect(array_column($results, 'cart_item_key'))->toBe(['k1', 'k2'])
      ->and(array_map(static fn (array $line): mixed => $line['position'] ?? null, $persisted))
      ->toBe(['old' => 1.0, 'k1' => 2.0, 'k2' => 3.0]);
  });

  it('turns a non-array item into an invalid product result', function (): void {
    stubWcWithCart(emptyCalculableCart());

    $reply = cartHost()->batchAddToCart(wooMakeRequest(['items' => ['nope']]));

    expect($reply->getBody()['results'][0]['message'])->toBe('Invalid product ID');
  });

  it('refuses a batch of more than 50 items without touching the cart', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldNotReceive('add_to_cart');
    stubWcWithCart($cart);

    $reply = cartHost()->batchAddToCart(wooMakeRequest(['items' => array_fill(0, 51, ['product_id' => 1, 'quantity' => 1])]));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody())->toBe([
        'success' => false,
        'code' => 'too_many_items',
        'message' => 'At most 50 items can be added at once',
      ]);
  });

  it('recalculates the totals once for the whole batch, after the last line', function (): void {
    priceFuncStubs();
    $hooked = [];
    $calls = [];
    $cart = makeCart();
    $cart->cart_contents = [];
    $cart->shouldReceive('get_cart')->andReturnUsing(static fn (): array => $cart->cart_contents);
    $cart->shouldReceive('add_to_cart')->twice()->andReturnUsing(static function (int $productId) use ($cart, &$hooked): string {
      $hooked[] = has_action('woocommerce_add_to_cart', [$cart, 'calculate_totals']);
      $cart->cart_contents['k' . $productId] = ['product_id' => $productId, 'quantity' => 1];

      return 'k' . $productId;
    });
    foreach (['calculate_totals', 'calculate_shipping', 'calculate_fees'] as $method) {
      $cart->shouldReceive($method)->andReturnUsing(static function () use (&$calls, $method): void {
        $calls[] = $method;
      });
    }
    $cart->shouldReceive('get_subtotal')->andReturn(0.0);
    $cart->shouldReceive('get_total')->andReturn(0.0);
    $cart->shouldReceive('get_cart_contents_count')->andReturn(2);
    $cart->shouldReceive('get_total_tax')->andReturn(0.0);
    $cart->shouldReceive('needs_shipping')->andReturn(false);
    $cart->shouldReceive('get_shipping_total')->andReturn(0.0);
    stubWcWithCart($cart);
    add_action('woocommerce_add_to_cart', [$cart, 'calculate_totals'], 20, 0);

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_type')->andReturn(false);
    Functions\when('wc_get_product')->justReturn($product);

    $reply = cartHost()->batchAddToCart(wooMakeRequest(['items' => [['product_id' => 1], ['product_id' => 2]]]));

    expect($reply->getBody()['message'])->toBe('All 2 items added to cart successfully')
      ->and($hooked)->toBe([false, false])
      ->and($calls)->toBe(['calculate_totals'])
      ->and(has_action('woocommerce_add_to_cart', [$cart, 'calculate_totals']))->toBe(20);
  });
});

describe('removeFromCart', function (): void {
  it('rejects a missing cart item key', function (): void {
    $reply = cartHost()->removeFromCart(wooMakeRequest([]));

    expect($reply->getBody()['success'])->toBeFalse()
      ->and($reply->getBody()['message'])->toBe('Cart item key is required');
  });

  it('removes the item on success', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('remove_cart_item')->with('abc')->andReturn(true);
    stubWcWithCart($cart);

    $reply = cartHost()->removeFromCart(wooMakeRequest(['cart_item_key' => 'abc']));

    expect($reply->getBody()['success'])->toBeTrue()
      ->and($reply->getBody()['message'])->toBe('Item removed from cart');
  });

  it('replies 400 when removal fails', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('remove_cart_item')->andReturn(false);
    stubWcWithCart($cart);

    $reply = cartHost()->removeFromCart(wooMakeRequest(['cart_item_key' => 'abc']));

    expect($reply->getBody()['success'])->toBeFalse()
      ->and($reply->getBody()['message'])->toBe('Failed to remove item from cart');
  });

  it('replies 400 when the cart cannot be resolved', function (): void {
    $wc = Mockery::mock('WooCommerce');
    $wc->cart = null;
    Functions\when('WC')->justReturn($wc);

    $reply = cartHost()->removeFromCart(wooMakeRequest(['cart_item_key' => 'abc']));

    expect($reply->getBody()['success'])->toBeFalse()
      ->and($reply->getBody()['message'])->toBe('Invalid WooCommerce cart instance');
  });
});

describe('updateCartItemQuantity', function (): void {
  it('rejects an invalid key or negative quantity', function (): void {
    $reply = cartHost()->updateCartItemQuantity(wooMakeRequest(['cart_item_key' => '', 'quantity' => -1]));

    expect($reply->getBody()['success'])->toBeFalse()
      ->and($reply->getBody()['message'])->toBe('Invalid cart item key or quantity');
  });

  it('keeps the cart and sends it back when the item key is no longer in it', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('ghost')->andReturn([]);
    $cart->shouldNotReceive('empty_cart');
    stubWcWithCart($cart);

    $reply = cartHost()->updateCartItemQuantity(wooMakeRequest(['cart_item_key' => 'ghost', 'quantity' => 2]));
    $body = $reply->getBody();

    expect($reply->toArray()['status'])->toBe(200)
      ->and($body['success'])->toBeFalse()
      ->and($body['code'])->toBe('item_not_found')
      ->and($body['message'])->toBe('Cart item not found')
      ->and($body['cart']['items'])->toBe([]);
  });

  it('refuses a quantity that is not a whole number instead of removing the line', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['position' => 1.0]);
    $cart->shouldNotReceive('set_quantity');
    stubWcWithCart($cart);

    $reply = cartHost()->updateCartItemQuantity(wooMakeRequest(['cart_item_key' => 'abc', 'quantity' => 'abc']));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody()['message'])->toBe('Invalid cart item key or quantity');
  });

  it('updates the quantity on success', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['position' => 1.0]);
    $cart->shouldReceive('set_quantity')->with('abc', 3, false)->andReturn(true);
    stubWcWithCart($cart);

    $reply = cartHost()->updateCartItemQuantity(wooMakeRequest(['cart_item_key' => 'abc', 'quantity' => 3]));

    expect($reply->getBody()['success'])->toBeTrue()
      ->and($reply->getBody()['message'])->toBe('Cart item quantity updated');
  });

  it('replies 400 when the quantity update fails', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['position' => 1.0]);
    $cart->shouldReceive('set_quantity')->andReturn(false);
    stubWcWithCart($cart);

    $reply = cartHost()->updateCartItemQuantity(wooMakeRequest(['cart_item_key' => 'abc', 'quantity' => 3]));

    expect($reply->getBody()['success'])->toBeFalse()
      ->and($reply->getBody()['message'])->toBe('Failed to update cart item quantity');
  });

  it('refuses more than one of a product sold individually, with the message of WooCommerce', function (): void {
    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_sold_individually')->andReturn(true);
    $product->shouldReceive('get_name')->andReturn('Double blade cutter');
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['data' => $product, 'quantity' => 1, 'position' => 1.0]);
    $cart->shouldNotReceive('set_quantity');
    stubWcWithCart($cart);

    $reply = cartHost()->updateCartItemQuantity(wooMakeRequest(['cart_item_key' => 'abc', 'quantity' => 2]));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody())->toBe([
        'success' => false,
        'message' => 'You can only have 1 Double blade cutter in your cart.',
      ]);
  });

  it('lets the woocommerce_update_cart_validation filter refuse the quantity, with the notice it queued as plain text', function (): void {
    $notices = [];
    $line = ['quantity' => 1, 'position' => 1.0];
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn($line);
    $cart->shouldNotReceive('set_quantity');
    stubWcWithCart($cart);
    stubWooNotices($notices);
    Filters\expectApplied('woocommerce_update_cart_validation')
      ->once()
      ->with(true, 'abc', $line, 5)
      ->andReturnUsing(static function () use (&$notices): bool {
        $notices[] = ['notice' => 'At most <strong>4</strong> per order.', 'data' => []];

        return false;
      });

    $reply = cartHost()->updateCartItemQuantity(wooMakeRequest(['cart_item_key' => 'abc', 'quantity' => 5]));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody())->toBe(['success' => false, 'message' => 'At most 4 per order.'])
      ->and($notices)->toBe([]);
  });

  it('refuses the quantity a validation filter rejects without a notice, with a generic message', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['quantity' => 1]);
    $cart->shouldNotReceive('set_quantity');
    stubWcWithCart($cart);
    Filters\expectApplied('woocommerce_update_cart_validation')->andReturn(false);

    $reply = cartHost()->updateCartItemQuantity(wooMakeRequest(['cart_item_key' => 'abc', 'quantity' => 5]));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody())->toBe(['success' => false, 'message' => 'Failed to update cart item quantity']);
  });

  it('repositions the line when its previous index is known', function (): void {
    $cart = calculableCartWith(['abc' => ['position' => 1.0]]);
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['position' => 1.0]);
    $cart->shouldReceive('set_quantity')->with('abc', 3, false)->andReturn(true);
    stubWcWithCart($cart);

    $reply = cartHost()->updateCartItemQuantity(wooMakeRequest([
      'cart_item_key' => 'abc',
      'quantity' => 3,
    ]));

    expect($reply->getBody()['success'])->toBeTrue()
      ->and($reply->getBody()['message'])->toBe('Cart item quantity updated');
  });

  it('replies 400 when the cart cannot be resolved', function (): void {
    $wc = Mockery::mock('WooCommerce');
    $wc->cart = null;
    Functions\when('WC')->justReturn($wc);

    $reply = cartHost()->updateCartItemQuantity(wooMakeRequest([
      'cart_item_key' => 'abc',
      'quantity' => 3,
    ]));

    expect($reply->getBody()['success'])->toBeFalse()
      ->and($reply->getBody()['message'])->toBe('Invalid WooCommerce cart instance');
  });
});

describe('updateCartItem', function (): void {
  it('keeps the cart and sends it back when the item key is no longer in it', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('ghost')->andReturn([]);
    $cart->shouldNotReceive('empty_cart');
    stubWcWithCart($cart);

    $reply = cartHost()->updateCartItem(wooMakeRequest(['cart_item_key' => 'ghost', 'variation_id' => 7]));
    $body = $reply->getBody();

    expect($reply->toArray()['status'])->toBe(200)
      ->and($body['success'])->toBeFalse()
      ->and($body['code'])->toBe('item_not_found')
      ->and($body['cart']['items'])->toBe([]);
  });

  it('delegates to a quantity-only update when no variation is supplied', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['position' => 1.0]);
    $cart->shouldReceive('set_quantity')->with('abc', 2, false)->andReturn(true);
    stubWcWithCart($cart);

    $reply = cartHost()->updateCartItem(wooMakeRequest([
      'cart_item_key' => 'abc',
      'quantity' => 2,
      'variation_id' => 0,
    ]));

    expect($reply->getBody()['success'])->toBeTrue()
      ->and($reply->getBody()['message'])->toBe('Cart item quantity updated');
  });

  it('refuses more than one of a product sold individually, as a quantity-only update does', function (): void {
    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('is_sold_individually')->andReturn(true);
    $product->shouldReceive('get_name')->andReturn('Double blade cutter');
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['data' => $product, 'product_id' => 42, 'quantity' => 1]);
    $cart->shouldNotReceive('set_quantity');
    stubWcWithCart($cart);

    $reply = cartHost()->updateCartItem(wooMakeRequest(['cart_item_key' => 'abc', 'quantity' => 2]));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody()['message'])->toBe('You can only have 1 Double blade cutter in your cart.');
  });

  it('replies with the refusal of a negative quantity instead of a success', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['position' => 1.0]);
    $cart->shouldNotReceive('set_quantity');
    stubWcWithCart($cart);

    $reply = cartHost()->updateCartItem(wooMakeRequest(['cart_item_key' => 'abc', 'quantity' => -3]));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody()['success'])->toBeFalse();
  });

  it('ignores a variation that is not an array instead of storing it on the line', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['position' => 1.0]);
    $cart->shouldReceive('set_quantity')->once()->with('abc', 2, false)->andReturn(true);
    $cart->shouldNotReceive('add_to_cart');
    stubWcWithCart($cart);

    $reply = cartHost()->updateCartItem(wooMakeRequest([
      'cart_item_key' => 'abc',
      'product_id' => 42,
      'quantity' => 2,
      'variation' => 'x',
    ]));

    expect($reply->getBody()['success'])->toBeTrue();
  });

  it('replaces the line when a variation is supplied', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['position' => 2.0]);
    $cart->shouldReceive('remove_cart_item')->with('abc');
    $cart->shouldReceive('add_to_cart')->once()->with(42, 1, 7, ['attribute_pa_color' => 'red'])->andReturn('newkey');
    stubWcWithCart($cart);
    stubVariationProduct();

    $reply = cartHost()->updateCartItem(wooMakeRequest([
      'cart_item_key' => 'abc',
      'quantity' => 1,
      'variation_id' => 7,
      'product_id' => 42,
      'variation' => ['attribute_pa_color' => 'red'],
    ]));
    $body = $reply->getBody();

    expect($body['success'])->toBeTrue()
      ->and($body['cart_item_key'])->toBe('newkey')
      ->and($cart->cart_contents['newkey']['position'])->toBe(2.0);
  });

  it('gives the new line the next position when the replaced line had none', function (): void {
    $cart = calculableCartWith(['abc' => ['quantity' => 1]]);
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['quantity' => 1]);
    $cart->shouldReceive('remove_cart_item')->with('abc');
    $cart->shouldReceive('add_to_cart')->andReturn('newkey');
    stubWcWithCart($cart);
    stubVariationProduct();

    $reply = cartHost()->updateCartItem(wooMakeRequest([
      'cart_item_key' => 'abc',
      'quantity' => 1,
      'variation_id' => 7,
      'product_id' => 42,
      'variation' => ['attribute_pa_color' => 'red'],
    ]));
    $body = $reply->getBody();

    expect($body['success'])->toBeTrue()
      ->and($body['cart_item_key'])->toBe('newkey')
      ->and($cart->cart_contents['newkey']['position'])->toBe(1.0);
  });

  it('restores the line when WooCommerce refuses the new variation', function (): void {
    $cart = calculableCartWith(['abc' => ['position' => 2.0]]);
    $cart->shouldReceive('get_cart_item')->with('abc')->andReturn(['position' => 2.0]);
    $cart->shouldReceive('remove_cart_item')->with('abc');
    $cart->shouldReceive('add_to_cart')->andReturn(false);
    $cart->shouldReceive('restore_cart_item')->once()->with('abc')->andReturn(true);
    stubWcWithCart($cart);
    stubVariationProduct()->shouldReceive('is_purchasable')->andReturn(false);

    $reply = cartHost()->updateCartItem(wooMakeRequest([
      'cart_item_key' => 'abc',
      'quantity' => 1,
      'variation_id' => 7,
      'product_id' => 42,
      'variation' => ['attribute_pa_color' => 'red'],
    ]));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody()['success'])->toBeFalse()
      ->and($reply->getBody()['code'])->toBe('not_purchasable');
  });
});

describe('applyCoupon', function (): void {
  beforeEach(function (): void {
    Functions\when('apply_filters')->alias(static fn (string $hook, mixed $value = null) => $value);
    Functions\when('wc_format_coupon_code')->alias(static fn (mixed $code): string => strtolower(trim((string) $code)));
  });

  it('applies a new coupon and recalculates totals', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_applied_coupons')->andReturn([]);
    $cart->shouldReceive('apply_coupon')->with('save10')->andReturn(true);
    stubWcWithCart($cart);

    $reply = cartHost()->applyCoupon(wooMakeRequest(['coupon' => 'save10']));

    expect($reply->getBody()['success'])->toBeTrue();
  });

  it('replies with the coupon applied text', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_applied_coupons')->andReturn([]);
    $cart->shouldReceive('apply_coupon')->andReturn(true);
    stubWcWithCart($cart);

    $reply = cartHost()->applyCoupon(wooMakeRequest(['coupon' => 'save10']));

    expect($reply->getBody()['message'])->toBe('Coupon code applied successfully.');
  });

  it('rejects a coupon that is already applied without re-applying it', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_applied_coupons')->andReturn(['save10']);
    stubWcWithCart($cart);

    $reply = cartHost()->applyCoupon(wooMakeRequest(['coupon' => 'save10']));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody()['success'])->toBeFalse();
  });

  it('reports an already applied coupon whatever its case or surrounding spaces', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_applied_coupons')->andReturn(['offre15']);
    $cart->shouldNotReceive('apply_coupon');
    stubWcWithCart($cart);

    $reply = cartHost()->applyCoupon(wooMakeRequest(['coupon' => ' OFFRE15 ']));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody()['message'])->toBe('Coupon code already applied.');
  });

  it('replies 400 when applying the coupon fails', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_applied_coupons')->andReturn([]);
    $cart->shouldReceive('apply_coupon')->andReturn(false);
    stubWcWithCart($cart);

    $reply = cartHost()->applyCoupon(wooMakeRequest(['coupon' => 'save10']));

    expect($reply->getBody()['success'])->toBeFalse();
  });

  it('drops the error notices WooCommerce queued for a refused coupon', function (): void {
    $notices = [['notice' => 'An older notice', 'data' => []]];
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_applied_coupons')->andReturn([]);
    stubWcWithCart($cart);
    stubWooNotices($notices);
    $cart->shouldReceive('apply_coupon')->andReturnUsing(static function () use (&$notices): bool {
      $notices[] = ['notice' => 'Coupon "nope" does not exist!', 'data' => []];

      return false;
    });

    $reply = cartHost()->applyCoupon(wooMakeRequest(['coupon' => 'nope']));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($notices)->toBe([['notice' => 'An older notice', 'data' => []]]);
  });

  it('treats a coupon that is not a string as an empty code instead of failing', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('get_applied_coupons')->andReturn([]);
    $cart->shouldReceive('apply_coupon')->once()->with('')->andReturn(false);
    stubWcWithCart($cart);

    $reply = cartHost()->applyCoupon(wooMakeRequest(['coupon' => ['save10']]));

    expect($reply->toArray()['status'])->toBe(400)
      ->and($reply->getBody()['success'])->toBeFalse();
  });
});

/**
 * Posts each code to applyCoupon() in turn, as one WooCommerce session, and returns the reply statuses.
 *
 * @param list<string> $codes
 *
 * @return list<int>
 */
function postCoupons(CartActionsHost $host, array $codes): array {
  return array_map(static fn (string $code): int => $host->applyCoupon(wooMakeRequest(['coupon' => $code]))->toArray()['status'], $codes);
}

/**
 * Stubs WC() with the session and a cart that refuses every code but 'valid'.
 */
function couponCart(WC_Session_Handler $session): Mockery\MockInterface {
  $cart = emptyCalculableCart();
  $cart->shouldReceive('get_applied_coupons')->andReturn([]);
  $cart->shouldReceive('apply_coupon')->andReturnUsing(static fn (string $code): bool => $code === 'valid');
  stubWcWithCart($cart);
  WC()->session = $session;

  return $cart;
}

describe('applyCoupon attempt limit', function (): void {
  beforeEach(function (): void {
    Functions\when('apply_filters')->alias(static fn (string $hook, mixed $value = null) => $value);
    Functions\when('wc_format_coupon_code')->alias(static fn (mixed $code): string => strtolower(trim((string) $code)));
  });

  it('refuses an 11th wrong code within 10 minutes with 429, without trying it', function (): void {
    $cart = couponCart(new WC_Session_Handler());
    $host = cartHost();

    $statuses = postCoupons($host, array_map(static fn (int $i): string => "nope{$i}", range(1, 10)));
    $reply = $host->applyCoupon(wooMakeRequest(['coupon' => 'valid']));

    expect($statuses)->toBe(array_fill(0, 10, 400))
      ->and($reply->toArray()['status'])->toBe(429)
      ->and($reply->getBody())->toBe(['success' => false, 'message' => 'Too many coupon attempts. Please try again later.']);
    $cart->shouldNotHaveReceived('apply_coupon', ['valid']);
  });

  it('forgets the wrong codes tried more than 10 minutes ago', function (): void {
    $session = new WC_Session_Handler();
    $session->set('fern_coupon_failures', array_fill(0, 10, time() - 601));
    couponCart($session);

    expect(postCoupons(cartHost(), ['valid']))->toBe([200]);
  });

  it('takes its limit and window from filters, a limit of 0 turning it off', function (int $limit, int $window, array $expected): void {
    $filtered = ['fern:woo:coupon_attempt_limit' => $limit, 'fern:woo:coupon_attempt_window' => $window];
    Functions\when('apply_filters')->alias(static fn (string $hook, mixed $value = null) => $filtered[$hook] ?? $value);
    $session = new WC_Session_Handler();
    $session->set('fern_coupon_failures', [time() - 601]);
    couponCart($session);

    expect(postCoupons(cartHost(), ['nope1', 'nope2', 'valid']))->toBe($expected);
  })->with([
    '2 per 10 minutes' => [2, 600, [400, 400, 429]],
    '2 per hour' => [2, 3600, [400, 429, 429]],
    'off' => [0, 600, [400, 400, 200]],
  ]);

  it('counts only the codes WooCommerce refused', function (): void {
    Functions\when('apply_filters')->alias(static fn (string $hook, mixed $value = null) => $hook === 'fern:woo:coupon_attempt_limit' ? 1 : $value);
    couponCart(new WC_Session_Handler());

    expect(postCoupons(cartHost(), ['valid', 'valid', 'valid', 'nope', 'valid']))->toBe([200, 200, 200, 400, 429]);
  });

  it('starts the session of a guest who has none, so the count outlives the request', function (): void {
    $session = new WC_Session_Handler(started: false);
    couponCart($session);

    postCoupons(cartHost(), ['nope']);

    expect($session->has_session())->toBeTrue();
  });
});

describe('removeCoupon', function (): void {
  beforeEach(function (): void {
    Functions\when('apply_filters')->alias(static fn (string $hook, mixed $value = null) => $value);
    Functions\when('wc_format_coupon_code')->alias(static fn (mixed $code): string => strtolower(trim((string) $code)));
  });

  it('removes a coupon on success', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('remove_coupon')->with('save10')->andReturn(true);
    stubWcWithCart($cart);

    $reply = cartHost()->removeCoupon(wooMakeRequest(['coupon' => 'save10']));

    expect($reply->getBody()['success'])->toBeTrue();
  });

  it('removes the coupon whatever the case it is posted in, with the coupon removed text', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('remove_coupon')->once()->with('save10')->andReturn(true);
    stubWcWithCart($cart);

    $reply = cartHost()->removeCoupon(wooMakeRequest(['coupon' => ' SAVE10']));

    expect($reply->getBody()['message'])->toBe('Coupon removed successfully.');
  });

  it('replies 400 when removal fails', function (): void {
    $cart = emptyCalculableCart();
    $cart->shouldReceive('remove_coupon')->andReturn(false);
    stubWcWithCart($cart);

    $reply = cartHost()->removeCoupon(wooMakeRequest(['coupon' => 'save10']));

    expect($reply->getBody()['success'])->toBeFalse();
  });
});

describe('validateCoupon', function (): void {
  beforeEach(function (): void {
    Functions\when('apply_filters')->alias(static fn (string $hook, mixed $value = null) => $value);
  });

  it('is guarded so only editors and above can call it as an action', function (): void {
    $attributes = (new ReflectionMethod(\Fern\Core\Services\Woo\WooCartActions::class, 'validateCoupon'))
      ->getAttributes(\Fern\Core\Services\Actions\Attributes\RequireCapabilities::class);

    expect($attributes)->toHaveCount(1)
      ->and($attributes[0]->getArguments())->toBe([['edit_others_posts']]);
  });

  it('returns invalid for an empty coupon code', function (): void {
    Functions\when('sanitize_text_field')->returnArg();

    $reply = cartHost()->validateCoupon(wooMakeRequest(['coupon' => '']));
    $body = $reply->getBody();

    expect($body['success'])->toBeFalse()
      ->and($body['valid'])->toBeFalse();
  });

  it('returns valid for a coupon that passes discount validation', function (): void {
    Functions\when('sanitize_text_field')->returnArg();
    WC_Discounts::$nextResult = true;
    stubWcWithCart(makeCart());

    $reply = cartHost()->validateCoupon(wooMakeRequest(['coupon' => 'SAVE10']));
    $body = $reply->getBody();

    expect($body['success'])->toBeTrue()
      ->and($body['valid'])->toBeTrue();
  });

  it('returns the WP_Error message when the coupon is invalid', function (): void {
    Functions\when('sanitize_text_field')->returnArg();
    WC_Discounts::$nextResult = new WP_Error('invalid_coupon', 'Coupon expired');
    stubWcWithCart(makeCart());

    $reply = cartHost()->validateCoupon(wooMakeRequest(['coupon' => 'EXPIRED']));
    $body = $reply->getBody();

    expect($body['success'])->toBeFalse()
      ->and($body['valid'])->toBeFalse()
      ->and($body['message'])->toBe('Coupon expired');
  });

  it('returns invalid when discount validation throws', function (): void {
    Functions\when('sanitize_text_field')->returnArg();
    WC_Discounts::$nextResult = new Exception('discount boom');
    stubWcWithCart(makeCart());

    $reply = cartHost()->validateCoupon(wooMakeRequest(['coupon' => 'BOOM']));
    $body = $reply->getBody();

    expect($body['success'])->toBeFalse()
      ->and($body['valid'])->toBeFalse()
      ->and($body['message'])->toBe('discount boom');
  });
});

describe('formatCartData', function (): void {
  it('returns empty cart data when the cart cannot be resolved', function (): void {
    $wc = Mockery::mock('WooCommerce');
    $wc->cart = null;
    Functions\when('WC')->justReturn($wc);
    priceFuncStubs();

    $result = invokeHost(cartHost(), 'formatCartData');

    expect($result['items'])->toBe([])
      ->and($result['item_count'])->toBe(0);
  });

  it('formats numeric totals from the cart', function (): void {
    Functions\when('apply_filters')->alias(static fn (string $hook, mixed $value = null) => $value);
    priceFuncStubs();

    $cart = makeCart();
    $cart->shouldReceive('get_cart')->andReturn([]);
    $cart->shouldReceive('get_subtotal')->andReturn(50.0);
    $cart->shouldReceive('get_total')->andReturn(60.0);
    $cart->shouldReceive('get_cart_contents_count')->andReturn(3);
    $cart->shouldReceive('get_total_tax')->andReturn(5.0);
    $cart->shouldReceive('needs_shipping')->andReturn(true);
    $cart->shouldReceive('get_shipping_total')->andReturn(10.0);
    stubWcWithCart($cart);

    $result = invokeHost(cartHost(), 'formatCartData');

    expect($result['item_count'])->toBe(3)
      ->and($result['tax_total_numeric'])->toBe(5.0)
      ->and($result['needs_shipping'])->toBeTrue()
      ->and($result['shipping_total_numeric'])->toBe(10.0)
      ->and($result['subtotal'])->toBe('$50.00');
  });

  it('formats zero totals as amounts, not null', function (): void {
    Functions\when('apply_filters')->alias(static fn (string $hook, mixed $value = null) => $value);
    stubWcWithCart(emptyCalculableCart());

    $result = invokeHost(cartHost(), 'formatCartData');

    expect([$result['subtotal'], $result['total'], $result['tax_total'], $result['shipping_total']])
      ->toBe(['$0.00', '$0.00', '$0.00', '$0.00']);
  });
});

describe('formatCartItems', function (): void {
  it('returns an empty list for an empty cart', function (): void {
    $cart = makeCart();
    $cart->shouldReceive('get_cart')->andReturn([]);

    expect(invokeHost(cartHost(), 'formatCartItems', $cart))->toBe([]);
  });

  it('skips cart items whose data is invalid', function (): void {
    $cart = makeCart();
    $cart->shouldReceive('get_cart')->andReturn([
      'bad' => ['position' => 1.0],
    ]);

    expect(invokeHost(cartHost(), 'formatCartItems', $cart))->toBe([]);
  });

  it('formats a simple cart line', function (): void {
    Functions\when('apply_filters')->alias(static fn (string $hook, mixed $value = null) => $value);
    Functions\when('get_woocommerce_currency')->justReturn('USD');
    Functions\when('wc_get_product')->justReturn(null);
    priceFuncStubs();

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('get_regular_price')->andReturn(100.0);
    $product->shouldReceive('get_sale_price')->andReturn(80.0);
    $product->shouldReceive('is_on_sale')->andReturn(true);
    $product->shouldReceive('get_id')->andReturn(42);
    $product->shouldReceive('get_title')->andReturn('Widget');
    $product->shouldReceive('get_short_description')->andReturn('A widget');
    $product->shouldReceive('get_sku')->andReturn('SKU1');
    $product->shouldReceive('get_price')->andReturn(80.0);
    $product->shouldReceive('get_image_id')->andReturn(0);

    $cart = makeCart();
    $cart->shouldReceive('get_cart')->andReturn([
      'k1' => [
        'data' => $product,
        'product_id' => 42,
        'variation_id' => 0,
        'quantity' => 2,
        'position' => 1.0,
        'line_subtotal' => 200.0,
        'line_total' => 160.0,
        'line_tax' => 16.0,
        'variation' => [],
      ],
    ]);

    $items = invokeHost(cartHost(), 'formatCartItems', $cart);

    expect($items)->toHaveCount(1)
      ->and($items[0]['name'])->toBe('Widget')
      ->and($items[0]['quantity'])->toBe(2)
      ->and($items[0]['price']['sale_amount'])->toBe(20)
      ->and($items[0]['price']['is_on_sale'])->toBeTrue()
      ->and($items[0]['subtotal'])->toBe('$200.00');
  });

  it('formats zero line totals as amounts and keeps a missing sale price null', function (): void {
    Functions\when('apply_filters')->alias(static fn (string $hook, mixed $value = null) => $value);
    Functions\when('get_woocommerce_currency')->justReturn('USD');
    Functions\when('wc_get_product')->justReturn(null);
    priceFuncStubs();

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('get_regular_price')->andReturn('0');
    $product->shouldReceive('get_sale_price')->andReturn('');
    $product->shouldReceive('is_on_sale')->andReturn(false);
    $product->shouldReceive('get_id')->andReturn(42);
    $product->shouldReceive('get_title')->andReturn('Free sample');
    $product->shouldReceive('get_short_description')->andReturn('');
    $product->shouldReceive('get_sku')->andReturn('FREE');
    $product->shouldReceive('get_price')->andReturn('0');
    $product->shouldReceive('get_image_id')->andReturn(0);

    $cart = makeCart();
    $cart->shouldReceive('get_cart')->andReturn([
      'k1' => [
        'data' => $product,
        'product_id' => 42,
        'quantity' => 1,
        'line_subtotal' => 0.0,
        'line_total' => 0.0,
        'line_tax' => 0.0,
      ],
    ]);

    $item = invokeHost(cartHost(), 'formatCartItems', $cart)[0];

    expect([$item['price']['price'], $item['subtotal'], $item['total'], $item['true_total']])
      ->toBe(['$0.00', '$0.00', '$0.00', '$0.00'])
      ->and($item['price']['sale_price'])->toBeNull()
      ->and($item['price']['sale_amount'])->toBeNull();
  });

  it('returns an empty list when get_cart is not an array', function (): void {
    $cart = makeCart();
    $cart->shouldReceive('get_cart')->andReturn(null);

    expect(invokeHost(cartHost(), 'formatCartItems', $cart))->toBe([]);
  });

  it('includes productData for a variable parent product', function (): void {
    Functions\when('apply_filters')->alias(static fn (string $hook, mixed $value = null) => $value);
    Functions\when('get_woocommerce_currency')->justReturn('USD');
    priceFuncStubs();

    $parent = Mockery::mock('WC_Product_Variable');
    $parent->shouldReceive('is_type')->with('variable')->andReturn(true);
    $parent->shouldReceive('get_available_variations')->andReturn([]);
    $parent->shouldReceive('get_variation_attributes')->andReturn([]);
    Functions\when('wc_get_product')->justReturn($parent);

    $product = Mockery::mock('WC_Product');
    $product->shouldReceive('get_regular_price')->andReturn(100.0);
    $product->shouldReceive('get_sale_price')->andReturn(0.0);
    $product->shouldReceive('is_on_sale')->andReturn(false);
    $product->shouldReceive('get_id')->andReturn(7);
    $product->shouldReceive('get_title')->andReturn('Variant');
    $product->shouldReceive('get_short_description')->andReturn('');
    $product->shouldReceive('get_sku')->andReturn('SKU7');
    $product->shouldReceive('get_price')->andReturn(100.0);
    $product->shouldReceive('get_image_id')->andReturn(0);

    $cart = makeCart();
    $cart->shouldReceive('get_cart')->andReturn([
      'k1' => [
        'data' => $product,
        'product_id' => 42,
        'variation_id' => 7,
        'quantity' => 1,
        'position' => 1.0,
        'line_subtotal' => 100.0,
        'line_total' => 100.0,
        'line_tax' => 0.0,
        'variation' => [],
      ],
    ]);

    $items = invokeHost(cartHost(), 'formatCartItems', $cart);

    expect($items)->toHaveCount(1)
      ->and($items[0])->toHaveKey('productData')
      ->and($items[0]['productData'])->toBe(['variations' => [], 'attributes' => []]);
  });

  it('reads the variations and attributes of a variable product once for all its lines', function (): void {
    Functions\when('get_woocommerce_currency')->justReturn('USD');
    priceFuncStubs();

    $parent = Mockery::mock('WC_Product_Variable');
    $parent->shouldReceive('is_type')->with('variable')->andReturn(true);
    $parent->shouldReceive('get_available_variations')->once()->andReturn([
      ['variation_id' => 7, 'display_regular_price' => 10.0, 'display_price' => 10.0],
      ['variation_id' => 8, 'display_regular_price' => 12.0, 'display_price' => 12.0],
    ]);
    $parent->shouldReceive('get_variation_attributes')->once()->andReturn([]);
    Functions\when('wc_get_product')->justReturn($parent);
    $variation = Mockery::mock('WC_Product')->shouldIgnoreMissing();
    $variation->shouldReceive('is_on_sale')->andReturn(false);

    $cart = makeCart();
    $cart->shouldReceive('get_cart')->andReturn([
      'k7' => ['data' => $variation, 'product_id' => 42, 'variation_id' => 7, 'quantity' => 1, 'position' => 1.0],
      'k8' => ['data' => $variation, 'product_id' => 42, 'variation_id' => 8, 'quantity' => 1, 'position' => 2.0],
    ]);

    $items = invokeHost(cartHost(), 'formatCartItems', $cart);

    expect($items)->toHaveCount(2)
      ->and(array_column($items[0]['productData']['variations'], 'id'))->toBe([7, 8])
      ->and($items[1]['productData'])->toBe($items[0]['productData']);
  });

  it('loads the images of every line in one query before reading their urls', function (): void {
    Functions\when('get_woocommerce_currency')->justReturn('USD');
    Functions\when('wc_get_product')->justReturn(null);
    priceFuncStubs();
    $events = [];
    Functions\when('_prime_post_caches')->alias(static function (array $ids, bool $terms, bool $meta) use (&$events): void {
      $events[] = ['prime', $ids, $terms, $meta];
    });
    Functions\when('wp_get_attachment_image_url')->alias(static function (int $id, string $size) use (&$events): string {
      $events[] = ['url', $id];

      return "https://shop.test/{$id}-{$size}.jpg";
    });
    $lines = [];

    foreach (['a' => 10, 'b' => 20, 'c' => 10, 'd' => 0] as $key => $imageId) {
      $product = Mockery::mock('WC_Product')->shouldIgnoreMissing();
      $product->shouldReceive('is_on_sale')->andReturn(false);
      $product->shouldReceive('get_image_id')->andReturn($imageId);
      $lines[$key] = ['data' => $product, 'product_id' => 1, 'quantity' => 1];
    }

    $cart = makeCart();
    $cart->shouldReceive('get_cart')->andReturn($lines);

    $items = invokeHost(cartHost(), 'formatCartItems', $cart);

    expect(array_column($items, 'image'))->toBe([
      'https://shop.test/10-thumbnail.jpg',
      'https://shop.test/20-thumbnail.jpg',
      'https://shop.test/10-thumbnail.jpg',
      null,
    ])
      ->and($events)->toBe([['prime', [10, 20], false, true], ['url', 10], ['url', 20], ['url', 10]]);
  });
});

describe('formatAttributes', function (): void {
  it('reduces variation attributes into a keyed structure', function (): void {
    Functions\when('WC_attribute_label')->alias(static fn (string $name): string => ucfirst(str_replace('pa_', '', $name)));

    $parent = Mockery::mock('WC_Product_Variable');
    $parent->shouldReceive('get_variation_attributes')->andReturn([
      'pa_color' => ['Red', 'Blue'],
    ]);

    $result = invokeHost(cartHost(), 'formatAttributes', $parent);

    expect($result)->toHaveKey('color')
      ->and($result['color']['name'])->toBe('Color')
      ->and($result['color']['options'])->toBe(['red', 'blue']);
  });

  it('returns an empty array when there are no variation attributes', function (): void {
    $parent = Mockery::mock('WC_Product_Variable');
    $parent->shouldReceive('get_variation_attributes')->andReturn([]);

    expect(invokeHost(cartHost(), 'formatAttributes', $parent))->toBe([]);
  });

  it('skips an attribute whose options are not an array', function (): void {
    Functions\when('WC_attribute_label')->justReturn('Color');

    $parent = Mockery::mock('WC_Product_Variable');
    $parent->shouldReceive('get_variation_attributes')->andReturn([
      'pa_color' => 'not-an-array',
    ]);

    expect(invokeHost(cartHost(), 'formatAttributes', $parent))->toBe([]);
  });

  it('skips an attribute when the label lookup throws', function (): void {
    Functions\when('WC_attribute_label')->alias(static function (): string {
      throw new Exception('label boom');
    });

    $parent = Mockery::mock('WC_Product_Variable');
    $parent->shouldReceive('get_variation_attributes')->andReturn([
      'pa_color' => ['Red', 'Blue'],
    ]);

    expect(invokeHost(cartHost(), 'formatAttributes', $parent))->toBe([]);
  });
});

describe('formatVariations', function (): void {
  it('reads the regular and sale prices of a variation from the display prices WooCommerce returns', function (): void {
    Functions\when('apply_filters')->alias(static fn (string $hook, mixed $value = null) => $value);
    Functions\when('WC')->justReturn(Mockery::mock('WooCommerce'));
    priceFuncStubs();

    $parent = Mockery::mock('WC_Product_Variable');
    $parent->shouldReceive('get_available_variations')->andReturn([
      [
        'variation_id' => 7,
        'attributes' => ['attribute_pa_color' => 'red'],
        'display_regular_price' => 100.0,
        'display_price' => 80.0,
        'min_qty' => 1,
        'max_qty' => 5,
        'sku' => 'V7',
        'is_in_stock' => true,
      ],
    ]);

    $result = invokeHost(cartHost(), 'formatVariations', $parent);

    expect($result)->toHaveCount(1)
      ->and($result[0]['id'])->toBe(7)
      ->and($result[0]['price'])->toMatchArray([
        'regular_price' => '$100.00',
        'sale_price' => '$80.00',
        'price' => '$80.00',
        'sale_amount' => 20,
        'is_on_sale' => true,
      ])
      ->and($result[0]['is_in_stock'])->toBeTrue();
  });

  it('reports a variation at its regular price as not on sale', function (): void {
    Functions\when('apply_filters')->alias(static fn (string $hook, mixed $value = null) => $value);
    Functions\when('WC')->justReturn(Mockery::mock('WooCommerce'));
    priceFuncStubs();

    $parent = Mockery::mock('WC_Product_Variable');
    $parent->shouldReceive('get_available_variations')->andReturn([
      ['variation_id' => 7, 'display_regular_price' => 100.0, 'display_price' => 100.0],
    ]);

    $price = invokeHost(cartHost(), 'formatVariations', $parent)[0]['price'];

    expect($price)->toMatchArray([
      'regular_price' => '$100.00',
      'sale_price' => null,
      'price' => '$100.00',
      'sale_amount' => null,
      'is_on_sale' => false,
    ]);
  });

  it('returns an empty array when no variations are available', function (): void {
    $parent = Mockery::mock('WC_Product_Variable');
    $parent->shouldReceive('get_available_variations')->andReturn(false);

    expect(invokeHost(cartHost(), 'formatVariations', $parent))->toBe([]);
  });

  it('returns null for a variation whose formatting throws', function (): void {
    Functions\when('apply_filters')->alias(static function (string $hook, mixed $value = null) {
      if ($hook === 'fern:woo:cart_item_variation_meta_data') {
        throw new Exception('variation meta boom');
      }

      return $value;
    });
    priceFuncStubs();

    $parent = Mockery::mock('WC_Product_Variable');
    $parent->shouldReceive('get_available_variations')->andReturn([
      ['variation_id' => 7, 'display_regular_price' => 100.0, 'display_price' => 80.0],
    ]);

    expect(invokeHost(cartHost(), 'formatVariations', $parent))->toBe([null]);
  });
});

describe('getVariableProductData', function (): void {
  it('returns empty structures when the parent product throws', function (): void {
    $parent = Mockery::mock('WC_Product_Variable');
    $parent->shouldReceive('get_available_variations')->andThrow(new Exception('boom'));
    $parent->shouldReceive('get_variation_attributes')->andThrow(new Exception('boom'));

    $result = invokeHost(cartHost(), 'getVariableProductData', $parent);

    expect($result)->toBe(['variations' => [], 'attributes' => []]);
  });
});

describe('controlTaxCalculation', function (): void {
  it('toggles the tax filter around the callback when calculation is disabled', function (): void {
    $ran = false;
    invokeHost(cartHost(), 'controlTaxCalculation', false, function () use (&$ran): void {
      $ran = true;
    });

    expect($ran)->toBeTrue();
  });
});
