# Frontend Integration

> TypeScript libraries for frontend-backend communication

## Overview

Fern provides two frontend packages for communicating with PHP controllers:

- **@ferndev/core** - `callAction()`, which runs an action of the page's controller, and its typed helpers
- **@ferndev/woo** - WooCommerce cart functions and Nanostores stores, built on `@ferndev/core`

This page describes `@ferndev/core` 2.1 and `@ferndev/woo` 2.1, the versions that go with Fern 3. Both run in the browser and work with any framework; the examples use SolidJS and `@nanostores/solid`.

An action always runs on the page the browser shows: `callAction()` posts to `window.location.href`, and the controller of that URL (or one of its parent classes or traits) must own the action, marked `#[Action]`. See [Actions](./controllers.md#actions) for the PHP side and [The Action Protocol](#the-action-protocol) for the HTTP request, to call actions without the package.

---

## @ferndev/core

The core package provides `callAction()`, which sends an action request to the controller of the current page and returns a typed result.

### Installation

```bash
bun add @ferndev/core
```

### callAction

Sends an action request to the controller of the current page.

```typescript
import { callAction } from '@ferndev/core';

const result = await callAction<ResponseType>(action, args, nonce, options);
```

**Type Definition:**
```typescript
function callAction<TData = unknown, TArgs extends object | FormData = Record<string, unknown>>(
    action: string,
    args?: TArgs,
    nonce?: string,
    options?: CallActionOptions
): Promise<ActionResult<TData>>;

interface CallActionOptions {
    timeout?: number; // milliseconds, default 30000
}

type ActionResult<TData = unknown> =
    | { status: 'ok'; data: TData }
    | { status: 'error'; error: ActionError };

interface ActionError {
    message: string;
    status?: number;
    code?: string;
}

type ActionArgs = Record<string, unknown> | FormData;
```

The package exports `callAction`, `defineAction`, `isOk`, `isErr` and the types `ActionArgs`, `ActionError`, `ActionResult` and `CallActionOptions`.

**Parameters:**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `action` | `string` | Yes | Name of the `#[Action]` method on the page's controller |
| `args` | `object \| FormData` | No | Arguments of the action, read in PHP with `$request->getAction()->get('name')` |
| `nonce` | `string` | No | Nonce for `#[Nonce]`, sent as `args._nonce` |
| `options` | `CallActionOptions` | No | Configuration options |

**Options:**
| Option | Type | Default | Description |
|--------|------|---------|-------------|
| `timeout` | `number` | `30000` | Request timeout in milliseconds |

**Returns:** an `ActionResult`, a union on `status`. Check `status` (or use `isOk()` / `isErr()`) before reading `data` or `error`: `data` exists only when `status` is `'ok'`, `error` only when it is `'error'`. `callAction()` never throws.

| Outcome | Result |
|---------|--------|
| 2xx response with a JSON `Content-Type` | `{ status: 'ok', data }`, `data` being the parsed JSON |
| 2xx response of another type (`text/html`...) | `{ status: 'ok', data }`, `data` being the body as a string |
| Non-2xx response | `{ status: 'error', error: { message, status, code? } }`: `message` and `code` come from the JSON body when it has them; otherwise `message` is `HTTP error <status>` |
| No response within `timeout` | `error.status` `408`, `message` `Request timeout after <timeout>ms` |
| The request failed (network down, blocked) | `error.status` `500`, `message` from the browser (`Failed to fetch`...) |
| Called outside a browser (server-side rendering) | `error.status` `400`, `message` `you can only call actions from the browser` |

`TData` is not checked at run time: it types what your PHP action returns.

### Basic Usage

```typescript
import { callAction } from '@ferndev/core';

interface Product {
    id: number;
    name: string;
}

const result = await callAction<Product[]>('getProducts');

if (result.status === 'error') {
    console.error(result.error.message);
} else {
    console.log(result.data); // Product[]
}
```

### With Arguments

```typescript
const result = await callAction<Product[]>('searchProducts', {
    query: 'widget',
    category: 'tools',
    page: 1
});
```

The PHP action reads them with `$request->getAction()->get('query')`, `get('page', 1)`, and so on.

### With Nonce (Secure Actions)

An action marked `#[Nonce('name')]` runs only when the request carries `wp_create_nonce('name')`. The controller passes the nonce to the view, and the view passes it as the third argument of `callAction()`:

```php
<?php

declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class ContactController extends Singleton implements Controller {
    public static string $handle = '12'; // ID of the contact page

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Contact', [
            'nonces' => [
                'submit_form' => wp_create_nonce('submit_form'),
            ],
        ]));
    }

    #[Action]
    #[Nonce('submit_form')]
    public function submitForm(Request $request): Reply {
        $email = sanitize_email((string) $request->getAction()->get('email', ''));

        if (!is_email($email)) {
            return new Reply(422, ['code' => 'invalid_email', 'message' => 'Enter a valid email address.']);
        }

        // Store or send the message here

        return new Reply(200, ['sent' => true]);
    }
}
```

```typescript
// props.nonces comes from the data the controller passed to Views::render
const result = await callAction<{ sent: boolean }>('submitForm', {
    name: 'John Doe',
    email: 'john@example.com',
    message: 'Hello!'
}, props.nonces.submit_form);

if (result.status === 'error' && result.error.code === 'invalid_email') {
    showFieldError('email', result.error.message);
}
```

A missing, invalid or expired nonce answers `403`.

### With Type Safety

```typescript
interface LoginResponse {
    success: boolean;
    user: {
        id: number;
        name: string;
        email: string;
    };
    redirect_url: string;
}

const result = await callAction<LoginResponse>('login', {
    email: 'user@example.com',
    password: 'secret'
}, nonce);

if (result.status === 'ok' && result.data.success) {
    window.location.href = result.data.redirect_url;
}
```

When you give `TData` and not `TArgs`, `args` is typed `Record<string, unknown>`: an object literal fits, but a value typed by an `interface` or a `FormData` does not. Give both type arguments then: `callAction<LoginResponse, LoginArgs>(...)`, `callAction<UploadResponse, FormData>(...)`.

### defineAction, isOk and isErr

`defineAction()` binds an action name to its argument and response types once, and returns a typed function with the other three parameters of `callAction()`. Its type arguments come in the other order: `defineAction<TArgs, TData>`.

```typescript
import { defineAction, isOk } from '@ferndev/core';

interface SearchArgs {
    query: string;
    page: number;
}

interface SearchResponse {
    items: { id: number; title: string }[];
    total: number;
}

const searchProducts = defineAction<SearchArgs, SearchResponse>('searchProducts');

const result = await searchProducts({ query: 'widget', page: 1 });

if (isOk(result)) {
    console.log(result.data.total); // typed, no optional chaining
}
```

`isOk(result)` narrows to `{ status: 'ok'; data }`, `isErr(result)` to `{ status: 'error'; error }`.

### File Uploads (FormData)

```typescript
interface UploadResponse {
    url: string;
}

const formData = new FormData();
formData.append('file', fileInput.files[0]);
formData.append('title', 'My Document');

const result = await callAction<UploadResponse, FormData>('uploadFile', formData, nonce);

if (result.status === 'ok') {
    console.log('Uploaded:', result.data.url);
}
```

`callAction()` appends `action`, `_nonce` and `args[_nonce]` to the `FormData` it receives: build a new `FormData` for each call. In PHP, the text fields are arguments of the action (`$request->getAction()->get('title')`) and the files are in `$request->getFiles()` (see [HTTP Layer](./http.md)).

### Custom Timeout

```typescript
// Long-running operation
const result = await callAction<{ url: string }>(
    'generateReport',
    { type: 'annual' },
    nonce,
    { timeout: 120000 } // 2 minutes
);
```

The timeout aborts the request in the browser; the PHP action keeps running.

### Error Handling

| `error.status` | When | `error.code` |
|----------------|------|--------------|
| Status of the action's reply (`400`, `422`, `429`...) | The action returned a non-2xx `Reply`; `message` and `code` come from its JSON body | The body's `code` |
| `403` | `#[Nonce]` (nonce missing, invalid or expired) or `#[RequireCapabilities]` refused the action | In development: `invalid_nonce`, `missing_capability`, `unknown_attribute`, `attribute_refused` |
| `404` | No `#[Action]` of that name on the controller of this page, a reserved name (`handle`, `init`, `configure`, `_*`), or the `fern:core:action:can_run` filter refused it | In development: `unknown_action`, `missing_action_attribute`, `wrong_controller`, `refused_by_filter`, `reserved_name` |
| `500` | The action threw an exception | None |
| `408` | No answer within `timeout` | None |

In production, the body of a `403`, `404` or `500` is plain text, so `message` is `HTTP error 403` (or `404`, `500`) and `code` is undefined. In development, a `403` or `404` is JSON and `message` says why (see [When an Action Does Not Run](./controllers.md#when-an-action-does-not-run)). The text of a `500` carries a reference that the server log repeats (see [Status Codes](#status-codes)).

```typescript
const result = await callAction<{ orderId: number }>('processOrder', {
    items: cartItems,
    shipping: shippingMethod
}, nonce);

if (result.status === 'error') {
    switch (result.error.status) {
        case 400:
        case 422:
            showValidationError(result.error.message);
            break;
        case 403: // refused by #[Nonce] (a stale nonce: reload the page) or #[RequireCapabilities]
            showAccessDenied();
            break;
        case 408:
            showTimeoutError();
            break;
        default:
            showGenericError(result.error.message);
    }
} else {
    showConfirmation(result.data.orderId);
}
```

### Complete SolidJS Example

```tsx
import { createSignal } from 'solid-js';
import { callAction } from '@ferndev/core';

interface Props {
    nonce: string;
}

interface SubscribeResponse {
    subscribed: boolean;
    message: string;
}

export default function NewsletterForm(props: Props) {
    const [email, setEmail] = createSignal('');
    const [loading, setLoading] = createSignal(false);
    const [message, setMessage] = createSignal('');
    const [error, setError] = createSignal('');

    const handleSubmit = async (e: Event) => {
        e.preventDefault();
        setLoading(true);
        setMessage('');
        setError('');

        const result = await callAction<SubscribeResponse>(
            'subscribeNewsletter',
            { email: email() },
            props.nonce
        );

        setLoading(false);

        if (result.status === 'error') {
            setError(result.error.status === 403 ? 'Please reload the page and try again.' : result.error.message);
            return;
        }

        setMessage(result.data.message);
        setEmail('');
    };

    return (
        <form onSubmit={handleSubmit}>
            {message() && <div class="success">{message()}</div>}
            {error() && <div class="error">{error()}</div>}

            <input
                type="email"
                value={email()}
                onInput={(e) => setEmail(e.currentTarget.value)}
                placeholder="Enter your email"
                required
                disabled={loading()}
            />

            <button type="submit" disabled={loading()}>
                {loading() ? 'Subscribing...' : 'Subscribe'}
            </button>
        </form>
    );
}
```

---

## The Action Protocol

What `callAction()` sends and what Fern answers, for a client that does not use `@ferndev/core` (another bundle, a test, curl).

### Request

| Part | Value |
|------|-------|
| Method | `POST`. A `GET` with the header renders the page instead. |
| URL | The URL of a page whose controller owns the action. `callAction()` uses `window.location.href`, query string included. |
| `X-Fern-Action` header | Required. Fern checks only that it is present; `callAction()` sends it with an empty value. |
| Cookies | Those of the page (fetch sends them to the same origin by default): the WordPress login and the WooCommerce session. A nonce is valid only for the user and session it was created for. |
| Body | JSON or `multipart/form-data`, below. |

**JSON body** (`Content-Type: application/json`):

```json
{
    "action": "submitForm",
    "args": { "email": "john@example.com", "_nonce": "a1b2c3d4e5" },
    "_nonce": "a1b2c3d4e5"
}
```

Fern reads `action` and `args`. The nonce `#[Nonce]` checks is `args._nonce`. `callAction()` also sends a top-level `_nonce` (an empty string when there is no nonce), which Fern does not read in a JSON body.

**FormData body** (`multipart/form-data`, with the boundary the browser sets: do not set `Content-Type` yourself):

| Field | Content |
|-------|---------|
| `action` | The action name |
| `args[_nonce]` | The nonce. `callAction()` also appends a top-level `_nonce`. |
| `args[name]` or `name` | An argument. The fields other than `action` and `args` become arguments too; on the same name, `args[name]` wins. |
| A file field | In `$request->getFiles()`, not in the arguments |

A body with `Content-Type: application/x-www-form-urlencoded` is read too, but only its `action` and `args[...]` fields. A body without an `action` string (no `Content-Type`, invalid JSON) answers `400`. The names `handle`, `init`, `configure` and names starting with `_` are never actions.

### Response

| Part | Value |
|------|-------|
| Status | The status of the action's `Reply`, or a refusal below |
| `Content-Type` | `application/json; charset=UTF-8` when the action returns an array (sent as JSON), `text/html; charset=UTF-8` for a string, or the type given to `new Reply()`. The charset is WordPress's `blog_charset`. |
| `X-FERN-ACTION-REPLY` | `1` on every reply to an action request, refusals and errors included. A response without it did not come from a Fern action (an error page of a proxy, for example). |
| Body | The body of the `Reply`. Output still held in PHP's output buffers (a PHP notice, a stray `echo`) is dropped first. |

### Status Codes

| Status | Body in production | When |
|--------|--------------------|------|
| What the action sets | The action's body | The action ran and returned its `Reply` |
| `400` | `Bad Request` (`text/plain`) | The body has no `action` string |
| `403` | `Forbidden` (`text/plain`) | An attribute refused the action: `#[Nonce]`, `#[RequireCapabilities]`, an attribute whose class does not exist |
| `404` | `Not Found` (`text/plain`) | The controller of the page has no `#[Action]` method of that name (unknown, not marked, or owned by another controller), or `fern:core:action:can_run` refused it |
| `500` | `Internal Server Error. Reference: router_action_<uuid>` (`text/plain`) | The action threw. The log entry `Router action execution failed` has the same reference as `error_id`. |

In development, a `403` or `404` answers JSON instead: `{code, message, action, controller, actions}`, plus `owner` for `wrong_controller`. The codes are listed in [When an Action Does Not Run](./controllers.md#when-an-action-does-not-run).

### Raw fetch Example

```typescript
const response = await fetch(window.location.href, {
    method: 'POST',
    headers: {
        'Content-Type': 'application/json',
        'X-Fern-Action': '1',
    },
    body: JSON.stringify({
        action: 'submitForm',
        args: { email: 'john@example.com', message: 'Hello!', _nonce: nonce },
    }),
});

const isJson = response.headers.get('Content-Type')?.includes('application/json') ?? false;
const body = isJson ? await response.json() : await response.text();

if (!response.ok) {
    // body: the action's JSON ({ code, message } when it sends them), the development
    // refusal JSON, or 'Forbidden' / 'Not Found' / 'Internal Server Error. Reference: ...' as text
    console.error(response.status, body);
}
```

The same call with a file:

```typescript
const form = new FormData();
form.append('action', 'uploadFile');
form.append('args[_nonce]', nonce);
form.append('args[title]', 'My Document');
form.append('file', fileInput.files[0]);

const response = await fetch(window.location.href, {
    method: 'POST',
    headers: { 'X-Fern-Action': '1' },
    body: form,
});
```

From a shell, on a page whose controller uses `WooCartActions`:

```bash
curl -i https://example.com/product/widget/ \
  -H 'X-Fern-Action: 1' \
  -H 'Content-Type: application/json' \
  --data '{"action":"getCartContents","args":{}}'
```

```http
HTTP/1.1 200 OK
Content-Type: application/json; charset=UTF-8
X-FERN-ACTION-REPLY: 1

{"success":true,"cart":{"items":[],"subtotal":"$0.00","total":"$0.00","item_count":0,...}}
```

To test an action from PHP without a browser, see `TestRequest::action()` and `FernTest::callAction()` in [Testing](./testing.md).

---

## @ferndev/woo

WooCommerce cart functions and reactive cart state (Nanostores), built on `callAction()`. They call the actions of the `WooCartActions` trait, which the controller of the page must use (see [PHP Controller for WooCommerce](#php-controller-for-woocommerce)).

### Installation

```bash
bun add @ferndev/woo @ferndev/core nanostores
```

`@ferndev/core` (`^2.0.0`) and `nanostores` (`^0.11.4` or `^1.0.0`) are peer dependencies. The examples also use `@nanostores/solid`.

### Stores

```typescript
import {
    $cart,
    $cartIsLoading,
    $cartItemsCount,
    $cartTotal,
    $cartSubtotal,
    $cartTaxTotal,
    $cartShippingTotal,
    $shopConfig
} from '@ferndev/woo';
```

| Store | Type | Description |
|-------|------|-------------|
| `$cart` | `PreinitializedMapStore<Cart>` | The cart. Empty (`items: []`, amounts `"0"`) until `initializeCart()` or another cart function succeeds. |
| `$cartIsLoading` | `PreinitializedWritableAtom<boolean>` | `true` while at least one cart function is running |
| `$cartItemsCount` | `ReadableAtom<number>` | `$cart`'s `item_count` |
| `$cartTotal` | `ReadableAtom<string>` | `$cart`'s `total` |
| `$cartSubtotal` | `ReadableAtom<string>` | `$cart`'s `subtotal` |
| `$cartTaxTotal` | `ReadableAtom<string>` | `$cart`'s `tax_total` |
| `$cartShippingTotal` | `ReadableAtom<string>` | `$cart`'s `shipping_total` |
| `$shopConfig` | `PreinitializedMapStore<Partial<WooCommerceConfig>>` | Shop settings (currency, separators, page URLs...). Empty until `initializeCart()` succeeds. |

### Cart Type

```typescript
interface Cart {
    items: CartItem[];
    subtotal: string;               // formatted amounts: "$1,234.56"
    total: string;
    item_count: number;
    tax_total: string;
    tax_total_numeric?: number;
    needs_shipping: boolean;
    shipping_total: string;
    shipping_total_numeric?: number;
    meta_data: Record<string, unknown>; // filter fern:woo:cart_meta_data
}

interface CartItem {
    key: string;                    // cart item key
    id: number;                     // product or variation ID
    product_id: number;
    variation_id?: number;          // 0 for a simple product
    name: string;
    short_description: string;
    quantity: number;
    sku: string;
    position: number;
    price: Price;
    subtotal: string;               // formatted line amounts
    total: string;
    true_total: string;             // line total with its tax
    variation: CartItemVariation;   // { attribute_pa_size: 'large' }, {} for a simple product
    image: string | null;           // thumbnail URL
    productData?: CartItemData | VariableProductData; // variations of a variable product
    meta_data: Record<string, unknown>; // filter fern:woo:cart_item_meta_data
}

interface Price {
    regular_price: string;
    sale_price: string | null;
    price: string;
    sale_amount: number | null;     // percent off when on sale
    is_on_sale: boolean;
    currency: string;               // currency code, e.g. 'USD'
}

type CartItemVariation = Record<string, string>;
```

The amounts are strings WooCommerce already formatted with the shop's currency and separators: display them as they are. `tax_total_numeric` and `shipping_total_numeric` are numbers, for [`formatPrice()`](#formatprice) or a sum.

`WooCommerceConfig` holds `currency`, `currency_symbol`, `currency_position`, `thousand_separator`, `decimal_separator`, `price_decimals`, the tax settings, `cart_page_url`, `checkout_page_url`, `account_page_url`, `shop_page_url`, `terms_page_url`, the store address, units and image sizes (filter `fern:woo:config`). The package types several fields `boolean` (`enable_guest_checkout`, `review_ratings_enabled`, `notify_low_stock`...), but PHP sends the WooCommerce options as stored, `'yes'` or `'no'`: compare them with `'yes'`. Only `tax_enabled` is a boolean.

### Results

Every cart function resolves to a result with `status`; none throws. On success it has already put the new cart in `$cart`.

```typescript
type CartResult =
    | { status: 'ok'; cart: Cart }
    | { status: 'error'; error: WooError };

interface WooError {
    message: string;     // the reason, as plain text
    code?: string;       // machine-readable reason, when the server or the package gives one
    httpStatus?: number; // the HTTP status of a request that failed as a whole
}
```

Note the name: `httpStatus`, where `callAction()`'s `ActionError` has `status`.

| Function | Result | Action called | Arguments sent |
|----------|--------|---------------|----------------|
| `initializeCart()` | `InitialStateResult` | `getInitialState` | none |
| `getCart()` | `CartResult` | `getCartContents` | none |
| `addToCart({ productId, quantity, variationId, variation, cartItemKey })` | `CartResult` | `addToCart` | `product_id`, `quantity` (default 1), `variation_id`, `variation` (default `{}`), `cart_item_key` |
| `batchAddToCart({ items })` | `BatchCartResult` | `batchAddToCart` | `items`: `[{ product_id, quantity, variation_id, variation }]` |
| `updateCartItem({ cartItemKey, quantity, variationId, variation })` | `CartResult` | `updateCartItemQuantity` or `updateCartItem` | see [updateCartItem](#updatecartitem) |
| `updateQuantity(cartItemKey, quantity)` | `CartResult` | `updateCartItemQuantity` (`removeFromCart` for 0) | `cart_item_key`, `quantity` |
| `removeFromCart(cartItemKey)` | `CartResult` | `removeFromCart` | `cart_item_key` |
| `clearCart()` | `CartResult` | `clearCart` | none |
| `applyCoupon(couponCode)` | `CartResult` | `applyCoupon` | `coupon` |
| `removeCoupon(couponCode)` | `CartResult` | `removeCoupon` | `coupon` |

None of them sends a nonce: the actions of `WooCartActions` have no `#[Nonce]`.

### initializeCart

Loads the cart and the shop configuration into `$cart` and `$shopConfig`. Call it once when the page loads.

```typescript
import { initializeCart } from '@ferndev/woo';

const result = await initializeCart();

if (result.status === 'error') {
    console.error(result.error.message);
}
```

**Returns:** `Promise<InitialStateResult>`

```typescript
type InitialStateResult =
    | { status: 'ok'; cart: Cart; config: WooCommerceConfig }
    | { status: 'error'; error: WooError };
```

**Usage in Astro:**
```astro
---
import CartIcon from '../components/CartIcon';
---

<CartIcon client:load />

<script>
import { initializeCart } from '@ferndev/woo';
initializeCart();
</script>
```

### addToCart

Add a product to the cart.

```typescript
import { addToCart } from '@ferndev/woo';

// Simple product
await addToCart({ productId: 123, quantity: 2 });

// Variable product
await addToCart({
    productId: 123,
    variationId: 456,
    variation: { attribute_pa_size: 'large', attribute_pa_color: 'blue' },
    quantity: 1
});
```

**Parameters (`AddToCartArgs`):**
| Name | Type | Required | Description |
|------|------|----------|-------------|
| `productId` | `number` | Yes | Product ID (the parent product for a variation) |
| `quantity` | `number` | No | Quantity (default: 1) |
| `variationId` | `number` | No | Variation ID for variable products |
| `variation` | `Record<string, string>` | No | Variation attributes, keyed as WooCommerce posts them: `attribute_pa_<slug>` for a global attribute, `attribute_<name>` for a custom one. Needed for the attributes the variation leaves to "Any". Sent only with a variation. |
| `cartItemKey` | `string` | No | Replace this cart line with the new one, at the same place in the cart |

The server runs the `woocommerce_add_to_cart_validation` filter first, as the WooCommerce add-to-cart form does. When WooCommerce refuses the product, the result carries its reason:

```typescript
const result = await addToCart({ productId: 123 });

if (result.status === 'error') {
    // result.error.message: 'You cannot add "ML-040" to the cart because the product is out of stock.'
    // result.error.code: 'out_of_stock'
    // result.error.httpStatus: 400
}
```

The `addToCart` action replies `400 { success: false, message, code }`. `message` is the
WooCommerce error notice as plain text (the notices are then cleared). `code` is one of
`out_of_stock`, `insufficient_stock`, `invalid_quantity`, `variation_required`,
`not_purchasable` or `add_failed`. An unknown product, or a `cartItemKey` no longer in the cart,
replies `400` without `code` (`Product not found`, `Cart item not found`).

### batchAddToCart

Add multiple products in one request, up to 50 items.

```typescript
import { batchAddToCart } from '@ferndev/woo';

const result = await batchAddToCart({
    items: [
        { productId: 123, quantity: 2 },
        { productId: 456, quantity: 1 },
        {
            productId: 789,
            variationId: 101,
            variation: { attribute_pa_size: 'medium' }
        }
    ]
});

const refused = (result.results ?? []).filter((item) => !item.success);
```

**Returns:** `Promise<BatchCartResult>`

```typescript
type BatchCartResult =
    | { status: 'ok'; cart: Cart; results: BatchItemResult[] }
    | { status: 'error'; error: WooError; results?: BatchItemResult[] };

interface BatchItemResult {
    index: number;              // position of the item in `items`
    success: boolean;
    message: string;
    code?: string;
    cart_item_key: string | null;
}
```

Each entry of `results` reports one item. A refused item carries WooCommerce's reason in `message` and the same `code` as `addToCart`; an unknown product has `message` `Product not found` and no `code`.
When no item was added, the result is `status: 'error'` with the first refused item's reason, and `results`.
When only some items were refused, it stays `status: 'ok'`: check `results`.
More than 50 items reply `400` with `code` `too_many_items`, and an empty list `400`, without adding anything.
WooCommerce calculates the totals once, after the last item.

### updateCartItem

Update an existing cart item.

```typescript
import { updateCartItem } from '@ferndev/woo';

// Update quantity
await updateCartItem({
    cartItemKey: 'abc123',
    quantity: 5
});

// Change variation
await updateCartItem({
    cartItemKey: 'abc123',
    quantity: 2,
    variationId: 789,
    variation: { attribute_pa_size: 'medium', attribute_pa_color: 'red' }
});
```

With a `quantity` and neither `variationId` nor `variation`, it does what `updateQuantity()` does. Otherwise it reads the line in `$cart` (an error with `code` `item_not_found` when it is not there, without a request) and calls the `updateCartItem` action with `cart_item_key`, `product_id` (of that line), `quantity` (the line's when not given), `variation_id` and `variation`. The new variation replaces the line in place; when WooCommerce refuses it, the old line stays and the result is an error with the same `code` as `addToCart`.

### updateQuantity

Update item quantity (convenience method).

```typescript
import { updateQuantity } from '@ferndev/woo';

await updateQuantity('cart_item_key', 3);
```

A quantity of `0` removes the line with `removeFromCart()`. A negative quantity returns an error with `code` `invalid_quantity`, without a request.

A new quantity follows the rules of the WooCommerce cart form: a product sold individually
cannot go above 1, and a `woocommerce_update_cart_validation` filter that returns `false`
refuses the change. The action then replies `400 { success: false, message }` and the line
keeps its quantity; `message` is the WooCommerce notice as plain text (for example
`You can only have 1 Double blade cutter in your cart.`). `updateCartItem` without a new
variation applies the same rules.

When the line is no longer in the cart (removed from another tab), the action replies `200`
with `success: false`, `code: 'item_not_found'` and the current cart: the result is
`status: 'ok'` and `$cart` shows the cart without the line.

### removeFromCart

Remove an item from the cart.

```typescript
import { removeFromCart } from '@ferndev/woo';

await removeFromCart('cart_item_key');
```

A key that is not in the cart replies `400` (`Failed to remove item from cart`).

### clearCart

Remove all items from the cart.

```typescript
import { clearCart } from '@ferndev/woo';

await clearCart();
```

### getCart

Refresh cart state from server.

```typescript
import { getCart } from '@ferndev/woo';

await getCart();
```

### applyCoupon

Apply a coupon code.

```typescript
import { applyCoupon } from '@ferndev/woo';

const result = await applyCoupon('SAVE20');

if (result.status === 'error') {
    showError(result.error.message);
}
```

A code WooCommerce refuses replies `400` with the text `errors.invalid_coupon` of `fern:woo:texts`
("Invalid coupon."), whatever WooCommerce's reason; a code already applied replies `400` with
`errors.already_applied`.

A WooCommerce session may try 10 wrong codes per 10 minutes. Past that, `applyCoupon` answers
429 with the message "Too many coupon attempts. Please try again later." (key
`errors.too_many_coupon_attempts` of `fern:woo:texts`) without trying the code. Only codes
WooCommerce refused count. Set the limit with the `fern:woo:coupon_attempt_limit` filter
(`0` turns it off) and the window in seconds with `fern:woo:coupon_attempt_window`:

```php
add_filter('fern:woo:coupon_attempt_limit', fn () => 5);
add_filter('fern:woo:coupon_attempt_window', fn () => HOUR_IN_SECONDS);
```

The count lives in the WooCommerce session (a guest's session starts at the first wrong code), so
a client that drops its cookies starts over: limit per IP address at the proxy or firewall too.

### removeCoupon

Remove an applied coupon.

```typescript
import { removeCoupon } from '@ferndev/woo';

await removeCoupon('SAVE20');
```

A code that is not applied replies `400` with the text `errors.removing_coupon`.

### formatPrice

Format a number with the shop's currency symbol, position, separators and decimals.

```typescript
import { formatPrice } from '@ferndev/woo';

formatPrice(1234.56);  // "$1,234.56" in a shop in US dollars
formatPrice(-10.00);   // "-$10.00"
```

**Signature:** `formatPrice(price: number): string`

It throws an `Error` when `$shopConfig` is not loaded yet: call `initializeCart()` first. The amounts of `Cart` are already formatted strings; `formatPrice()` is for numbers, such as `shipping_total_numeric` or a price the page computes. Render the result as text (`textContent`), not as HTML.

### Complete Cart Component Example

```tsx
import { useStore } from '@nanostores/solid';
import { createSignal, For, Show } from 'solid-js';
import {
    $cart,
    $cartIsLoading,
    $shopConfig,
    updateQuantity,
    removeFromCart
} from '@ferndev/woo';

export default function Cart() {
    const cart = useStore($cart);
    const config = useStore($shopConfig);
    const isLoading = useStore($cartIsLoading);
    const [error, setError] = createSignal('');

    const handleQuantityChange = async (key: string, newQty: number) => {
        const result = await updateQuantity(key, newQty);
        setError(result.status === 'error' ? result.error.message : '');
    };

    const handleRemove = async (key: string) => {
        const result = await removeFromCart(key);
        setError(result.status === 'error' ? result.error.message : '');
    };

    return (
        <div class="cart" classList={{ loading: isLoading() }}>
            <Show when={error()}>
                <p class="error" role="alert">{error()}</p>
            </Show>

            <Show when={cart().items.length > 0} fallback={<p>Your cart is empty</p>}>
                <ul class="cart-items">
                    <For each={cart().items}>
                        {(item) => (
                            <li class="cart-item">
                                <Show when={item.image}>
                                    {(src) => <img src={src()} alt={item.name} />}
                                </Show>
                                <div class="item-details">
                                    <h3>{item.name}</h3>
                                    <Show when={Object.keys(item.variation).length > 0}>
                                        <p class="variation">
                                            {Object.values(item.variation).join(', ')}
                                        </p>
                                    </Show>
                                    <p class="price">{item.price.price}</p>
                                </div>
                                <div class="quantity">
                                    <button
                                        onClick={() => handleQuantityChange(item.key, item.quantity - 1)}
                                        disabled={isLoading() || item.quantity <= 1}
                                    >
                                        -
                                    </button>
                                    <span>{item.quantity}</span>
                                    <button
                                        onClick={() => handleQuantityChange(item.key, item.quantity + 1)}
                                        disabled={isLoading()}
                                    >
                                        +
                                    </button>
                                </div>
                                <p class="item-total">{item.total}</p>
                                <button
                                    class="remove"
                                    onClick={() => handleRemove(item.key)}
                                    disabled={isLoading()}
                                >
                                    Remove
                                </button>
                            </li>
                        )}
                    </For>
                </ul>

                <div class="cart-totals">
                    <div class="subtotal">
                        <span>Subtotal:</span>
                        <span>{cart().subtotal}</span>
                    </div>
                    <Show when={cart().needs_shipping}>
                        <div class="shipping">
                            <span>Shipping:</span>
                            <span>{cart().shipping_total}</span>
                        </div>
                    </Show>
                    <div class="total">
                        <span>Total:</span>
                        <span>{cart().total}</span>
                    </div>
                </div>

                <a href={config().checkout_page_url ?? '/checkout/'} class="checkout-button">
                    Proceed to Checkout
                </a>
            </Show>
        </div>
    );
}
```

### Cart Icon with Count

```tsx
import { useStore } from '@nanostores/solid';
import { $cartItemsCount } from '@ferndev/woo';

export default function CartIcon() {
    const itemCount = useStore($cartItemsCount);

    return (
        <a href="/cart" class="cart-icon">
            <svg>/* cart icon */</svg>
            {itemCount() > 0 && (
                <span class="badge">{itemCount()}</span>
            )}
        </a>
    );
}
```

---

## PHP Controller for WooCommerce

Fern ships the actions `@ferndev/woo` calls as a trait, `Fern\Core\Services\Woo\WooCartActions`. As `callAction()` posts to the URL of the current page, every controller whose pages run cart code uses the trait: the product controller, the cart page, the shop archive, and any page with a mini-cart in its header. A site that shows the cart on every page often puts the trait in an abstract base class of its own, which its controllers extend.

```php
<?php

declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;
use Fern\Core\Services\Woo\WooCartActions;
use WC_Product;

class ProductController extends Singleton implements Controller {
    use WooCartActions;

    public static string $handle = 'product';

    public function handle(Request $request): Reply {
        $product = wc_get_product($request->getId());

        if (!$product instanceof WC_Product) {
            return new Reply(404, Views::render('NotFound'));
        }

        return new Reply(200, Views::render('Product', [
            'product' => [
                'id' => $product->get_id(),
                'name' => $product->get_name(),
                'type' => $product->get_type(),
                'price' => $product->get_price(),
            ],
        ]));
    }
}
```

The `WooCartActions` trait provides these actions, each marked `#[Action]`. Every reply is JSON with `success`; the ones that change the cart also return the new `cart`.

| Action | Arguments | Reply |
|--------|-----------|-------|
| `getInitialState` | none | `{ success, cart, config }` |
| `getCartContents` | none | `{ success, cart }` |
| `getEcommerceContent` | none | `{ success, texts }`: the strings of `fern:woo:texts` |
| `addToCart` | `product_id`, `quantity`, `variation_id`, `variation`, `cart_item_key` | `{ success, message, cart_item_key, cart }`; refused: `400 { success: false, message, code }` |
| `batchAddToCart` | `items` (at most 50) | `{ success, message, results, cart }`, `success` being true when at least one item was added |
| `updateCartItem` | `cart_item_key`, `product_id`, `quantity`, `variation_id`, `variation` | Like `addToCart` with a new variation, like `updateCartItemQuantity` without one |
| `updateCartItemQuantity` | `cart_item_key`, `quantity` | `{ success, message, cart }`; refused: `400 { success: false, message }` |
| `removeFromCart` | `cart_item_key` | `{ success, message, cart }` |
| `clearCart` | none | `{ success, message, cart }` |
| `applyCoupon` | `coupon` | `{ success, message, cart }`; refused: `400`, too many wrong codes: `429` |
| `removeCoupon` | `coupon` | `{ success, message, cart }` |
| `validateCoupon` | `coupon` | `{ success, valid, message? }`, without applying the code. `#[RequireCapabilities(['edit_others_posts'])]`: `403` for other users. |

`@ferndev/woo` calls all of them but `getEcommerceContent` and `validateCoupon`, which a page calls with `callAction()`.
A `cart_item_key` no longer in the cart makes `updateCartItem` and `updateCartItemQuantity` reply `200 { success: false, code: 'item_not_found', message, cart }`, so the client still gets the current cart.

`addToCart` and `batchAddToCart` report a product WooCommerce refused with its reason as
`message` and a stable `code` (see [addToCart](#addtocart)). `updateCartItemQuantity` refuses
a quantity the WooCommerce cart rules refuse (see [updateQuantity](#updatequantity)).

Each action calculates the cart totals once, shipping and fees included: WooCommerce's own
recalculation after a change is unhooked while the action changes the cart.

The replies can be changed with filters: `fern:woo:config` (the shop configuration), `fern:woo:texts` (the strings, coupon messages included), `fern:woo:cart_meta_data` (`cart.meta_data`), `fern:woo:cart_item_meta_data` (a line's `meta_data`, receives the product and the cart line), `fern:woo:cart_item_variation_meta_data` (the `meta_data` of each variation in `productData`), and `fern:woo:should_calculate_taxes` (`false` calculates the totals without taxes).

To replace one action, write a method of the same name in the controller, or in another trait with `insteadof`, and mark it `#[Action]`: attributes are not inherited.

---

## Best Practices

### 1. Initialize on Mount

```typescript
// In main layout or app entry
import { initializeCart } from '@ferndev/woo';

// Call once on app load
initializeCart();
```

### 2. Handle Loading States

```tsx
import { useStore } from '@nanostores/solid';
import { $cartIsLoading } from '@ferndev/woo';

export function AddToCartLabel() {
    const isLoading = useStore($cartIsLoading);

    return (
        <button disabled={isLoading()}>
            {isLoading() ? 'Loading...' : 'Add to Cart'}
        </button>
    );
}
```

### 3. Handle Errors Gracefully

```typescript
const result = await addToCart({ productId: 123 });

if (result.status === 'error') {
    showError(result.error.message);
} else {
    showSuccess('Added to cart!');
}
```

### 4. Use Type Safety

```typescript
interface ProductResponse {
    id: number;
    name: string;
    price: number;
}

const getProduct = defineAction<{ id: number }, ProductResponse>('getProduct');

const result = await getProduct({ id: 123 });

if (result.status === 'ok') {
    console.log(result.data.name); // result.data is a ProductResponse
}
```

### 5. Secure Sensitive Actions

```typescript
// An action marked #[Nonce('delete_account')] needs the nonce
await callAction('deleteAccount', { confirm: true }, nonce);

// An action without #[Nonce] needs none
await callAction('getProducts');
```

---

## See Also

- [Controllers](./controllers.md) - PHP action methods and refusals
- [Views](./views.md) - Passing nonces to frontend
- [HTTP Layer](./http.md) - Request, Reply and Action classes
- [Testing](./testing.md) - Calling actions from PHP tests
