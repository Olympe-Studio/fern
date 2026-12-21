# frontend

Versions: @ferndev/core 2.1, @ferndev/woo 2.1 (with Fern 3). An action runs on the page the browser shows: callAction POSTs to `window.location.href`; the controller of that URL (or a parent/trait) must own the `#[Action]` method.

## @ferndev/core
exports: `callAction`, `defineAction`, `isOk`, `isErr`; types `ActionArgs`, `ActionError`, `ActionResult`, `CallActionOptions`

### Types
```ts
type ActionResult<TData=unknown> = {status:'ok',data:TData} | {status:'error',error:ActionError}
interface ActionError {message:string,status?:number,code?:string}
interface CallActionOptions {timeout?:number} // ms, default 30000
```
rule: narrow on `status` (or isOk/isErr) before reading data/error; `const {data,error}=await callAction(...)` does not type-check

### callAction
sig: `callAction<TData=unknown,TArgs extends object|FormData=Record<string,unknown>>(action:str,args?:TArgs,nonce?:str,opts?:CallActionOptions):Promise<ActionResult<TData>>`
never throws
params: action:str:req:#[Action] method name|args:obj|FormData:opt:read in PHP `$request->getAction()->get('k')`|nonce:str:opt:sent as `args._nonce` for `#[Nonce]`|opts.timeout:num:opt:30000ms
ok: 2xx → data = parsed JSON if response Content-Type has application/json, else body text
err: non-2xx → `error.status`=HTTP status, message+code from the JSON body, message defaults to `HTTP error <status>`; timeout → 408 `Request timeout after <n>ms`; fetch failure → 500 with the browser's message; no `window` (SSR) → 400 `you can only call actions from the browser`
typing: with TData given and TArgs not, args is `Record<string,unknown>`: interface-typed value or FormData fails → `callAction<Res,Args>(...)`, `callAction<Res,FormData>(...)`
FormData: callAction appends `action`,`_nonce`,`args[_nonce]` to it (new FormData per call); text fields → action args, files → `$request->getFiles()`
ex:
```ts
const result=await callAction<{sent:boolean}>('submitForm',{email:'a@b.com'},nonce)
if(result.status==='error'){console.error(result.error.status,result.error.code,result.error.message)}
else console.log(result.data.sent)
```

### defineAction
sig: `defineAction<TArgs extends object|FormData=Record<string,unknown>,TData=unknown>(action:str):(args?:TArgs,nonce?:str,opts?:CallActionOptions)=>Promise<ActionResult<TData>>`
note: type args order is TArgs,TData (callAction: TData,TArgs)
ex:
```ts
const search=defineAction<{query:string},{total:number}>('searchProducts')
const r=await search({query:'x'}); if(isOk(r)) r.data.total
```

### isOk / isErr
sig: `isOk(r):r is {status:'ok',data:T}` · `isErr(r):r is {status:'error',error:ActionError}`

### error.status
- reply status of the action (400,422,429...): message/code from its JSON body
- 403: `#[Nonce]` missing/invalid/expired, `#[RequireCapabilities]`, unknown attribute class (stale nonce → 403, not 404)
- 404: no `#[Action]` of that name on this page's controller (unknown, unmarked, other controller), `fern:core:action:can_run` refused
- 500: action threw
- 408: client timeout
- prod: 403/404/500 bodies are text → message `HTTP error <n>`, no code. dev: 403/404 JSON `{code,message,action,controller,actions}` (+`owner` for wrong_controller); codes invalid_nonce|missing_capability|unknown_attribute|attribute_refused|unknown_action|missing_action_attribute|wrong_controller|refused_by_filter|reserved_name

## Action protocol (raw, without @ferndev/core)
req:
- method POST (GET with the header renders the page)
- URL: a page whose controller owns the action (callAction: `window.location.href`)
- header `X-Fern-Action` required, value ignored (callAction sends it empty)
- cookies of the page (same-origin fetch default); nonce valid for its user/session only
- JSON body, `Content-Type: application/json`: `{"action":"name","args":{...,"_nonce":"..."},"_nonce":"..."}`; Fern reads `action`+`args`; nonce = `args._nonce`; top-level `_nonce` (callAction always sends it, '' without nonce) not read
- multipart/form-data (no manual Content-Type): fields `action`, `args[k]`, `args[_nonce]`; other top-level fields also become args (`args[k]` wins); files → `$request->getFiles()`
- x-www-form-urlencoded: only `action`+`args[...]` read
- no `action` string in body → 400 `Bad Request`
- names `handle`,`init`,`configure`,`_*` are never actions
res:
- status = the Reply's status
- `Content-Type: application/json; charset=<blog_charset>` for an array body, `text/html; charset=...` for a string, or the Reply's type
- `X-FERN-ACTION-REPLY: 1` on every reply to an action request (refusals and 500 included); absent → not a Fern action reply
- output left in PHP output buffers is dropped before the body
status:
- action's own status
- 400 `Bad Request` text/plain: no action name
- 403 `Forbidden` text/plain (prod) / JSON (dev): attribute refusal
- 404 `Not Found` text/plain (prod) / JSON (dev): unknown/unmarked/other controller/can_run filter
- 500 `Internal Server Error. Reference: router_action_<uuid>` text/plain: action threw; log `Router action execution failed` has `error_id` = reference
ex:
```ts
const res=await fetch(window.location.href,{method:'POST',headers:{'Content-Type':'application/json','X-Fern-Action':'1'},
  body:JSON.stringify({action:'submitForm',args:{email:'a@b.com',_nonce:nonce}})})
const body=res.headers.get('Content-Type')?.includes('application/json')?await res.json():await res.text()
```
```bash
curl -i https://example.com/product/widget/ -H 'X-Fern-Action: 1' -H 'Content-Type: application/json' --data '{"action":"getCartContents","args":{}}'
```
PHP tests: `TestRequest::action($name,$args,$nonce)` + `FernTest::callAction($controller,$request)` (see testing.md)

## @ferndev/woo
install: `@ferndev/woo` + peers `@ferndev/core ^2.0.0`, `nanostores ^0.11.4||^1.0.0`
requires: the page's controller `use Fern\Core\Services\Woo\WooCartActions;`
no nonce sent; WooCartActions actions have no `#[Nonce]`

### Stores
- `$cart: PreinitializedMapStore<Cart>` - cart; empty (`items:[]`, amounts "0") until a cart call succeeds
- `$cartIsLoading: PreinitializedWritableAtom<boolean>` - true while any cart call runs
- `$cartItemsCount: ReadableAtom<number>` - item_count
- `$cartTotal|$cartSubtotal|$cartTaxTotal|$cartShippingTotal: ReadableAtom<string>` - total|subtotal|tax_total|shipping_total
- `$shopConfig: PreinitializedMapStore<Partial<WooCommerceConfig>>` - empty until initializeCart ok

### Cart type
```ts
interface Cart {
  items:CartItem[]
  subtotal:string,total:string,tax_total:string,shipping_total:string // formatted by WooCommerce: "$1,234.56"
  tax_total_numeric?:number,shipping_total_numeric?:number
  item_count:number,needs_shipping:boolean
  meta_data:Record<string,unknown> // filter fern:woo:cart_meta_data
}
interface CartItem {
  key:string,id:number,product_id:number,variation_id?:number,name:string,short_description:string,quantity:number,sku:string,position:number
  price:{regular_price:string,sale_price:string|null,price:string,sale_amount:number|null,is_on_sale:boolean,currency:string}
  subtotal:string,total:string,true_total:string // formatted; true_total = total + line tax
  variation:Record<string,string> // {attribute_pa_size:'large'}, {} for simple
  image:string|null
  productData?:CartItemData|VariableProductData // variable product: {variations,attributes}
  meta_data:Record<string,unknown> // filter fern:woo:cart_item_meta_data
}
```
note: amounts are display strings, do not pass them to formatPrice; WooCommerceConfig booleans like enable_guest_checkout/review_ratings_enabled/notify_low_stock arrive as 'yes'|'no' strings (only tax_enabled is bool), despite the package types

### Results
```ts
type CartResult = {status:'ok',cart:Cart} | {status:'error',error:WooError}
interface WooError {message:string,code?:string,httpStatus?:number} // httpStatus, not status
```
never throws; on ok, `$cart` already updated

### Function → action
- `initializeCart():Promise<InitialStateResult>` → getInitialState; `{status:'ok',cart,config}|{status:'error',error}`; sets $cart+$shopConfig
- `getCart():Promise<CartResult>` → getCartContents
- `addToCart({productId,quantity?=1,variationId?,variation?={},cartItemKey?}):Promise<CartResult>` → addToCart{product_id,quantity,variation_id,variation,cart_item_key}
- `batchAddToCart({items:{productId,quantity?,variationId?,variation?}[]}):Promise<BatchCartResult>` → batchAddToCart{items:[{product_id,quantity,variation_id,variation}]}
- `updateCartItem({cartItemKey,quantity?,variationId?,variation?}):Promise<CartResult>` → quantity only: as updateQuantity; else reads line in $cart (missing → error code item_not_found, no request) → updateCartItem{cart_item_key,product_id,quantity,variation_id,variation}
- `updateQuantity(cartItemKey,quantity):Promise<CartResult>` → updateCartItemQuantity{cart_item_key,quantity}; 0 → removeFromCart; <0 → error code invalid_quantity, no request
- `removeFromCart(cartItemKey):Promise<CartResult>` → removeFromCart{cart_item_key}
- `clearCart():Promise<CartResult>` → clearCart
- `applyCoupon(couponCode):Promise<CartResult>` → applyCoupon{coupon}
- `removeCoupon(couponCode):Promise<CartResult>` → removeCoupon{coupon}
- `formatPrice(price:number):string` - shop currency/position/separators/decimals; throws Error if $shopConfig not loaded (call initializeCart first); for numbers (shipping_total_numeric, computed prices); render as text

### addToCart
ex: `await addToCart({productId:123,variationId:456,variation:{attribute_pa_size:'large'},quantity:1})`
variation keys: WooCommerce form keys `attribute_pa_<slug>` (global) / `attribute_<name>` (custom); needed for "Any" attributes; kept only for a variation
cartItemKey: replaces that line in place
err: refused by Woo (after `woocommerce_add_to_cart_validation`) → 400, message=Woo notice as plain text, code∈out_of_stock|insufficient_stock|invalid_quantity|variation_required|not_purchasable|add_failed; unknown product → 400 `Product not found` no code; cartItemKey not in cart → 400 `Cart item not found`

### batchAddToCart
```ts
type BatchCartResult={status:'ok',cart:Cart,results:BatchItemResult[]}|{status:'error',error:WooError,results?:BatchItemResult[]}
interface BatchItemResult{index:number,success:boolean,message:string,code?:string,cart_item_key:string|null}
```
none added → status 'error' with the first refused item's reason (+results); some added → status 'ok', check results; >50 items → 400 code too_many_items; empty → 400; totals calculated once

### updateQuantity / updateCartItem
err: WooCommerce cart rules refuse (sold individually and qty>1, `woocommerce_update_cart_validation` → false) → 400, message=Woo notice as plain text, line unchanged; same for updateCartItem without variation
stale key: server replies 200 `{success:false,code:'item_not_found',message,cart}` → result status 'ok', $cart refreshed without the line
new variation refused → old line kept, error like addToCart

### applyCoupon
err: refused → 400 `errors.invalid_coupon` text (Woo's reason dropped); already applied → 400 `errors.already_applied`; 10 wrong codes per WC session per 10 min, then 429 `errors.too_many_coupon_attempts` without trying; filters `fern:woo:coupon_attempt_limit` (int, 0=off), `fern:woo:coupon_attempt_window` (seconds); only refused codes count; count in WC session (limit per IP at proxy too)

### removeCoupon
err: not applied → 400 `errors.removing_coupon`

## PHP: WooCartActions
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

class ProductController extends Singleton implements Controller {
    use WooCartActions;

    public static string $handle = 'product';

    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Product', ['id' => $request->getId()]));
    }
}
```
rule: every controller whose pages run cart code uses the trait (product, cart, shop archive, header mini-cart); a site may put it in its own abstract base class
actions (all `#[Action]`, JSON with `success`): getInitialState{}→{cart,config} · getCartContents{}→{cart} · getEcommerceContent{}→{texts} · addToCart · batchAddToCart · updateCartItem · updateCartItemQuantity · removeFromCart · clearCart · applyCoupon · removeCoupon · validateCoupon{coupon}→{success,valid,message?} (`#[RequireCapabilities(['edit_others_posts'])]`, does not apply)
not called by @ferndev/woo: getEcommerceContent, validateCoupon (use callAction)
totals: calculated once per action, shipping and fees included
filters: `fern:woo:config`, `fern:woo:texts`, `fern:woo:cart_meta_data`, `fern:woo:cart_item_meta_data`, `fern:woo:cart_item_variation_meta_data`, `fern:woo:should_calculate_taxes`, `fern:woo:coupon_attempt_limit`, `fern:woo:coupon_attempt_window`
override: same-name method in the controller (or another trait + `insteadof`), with `#[Action]` (attributes not inherited)

# Usage Pattern
```tsx
import {useStore} from '@nanostores/solid'
import {$cartIsLoading,$cartTotal,addToCart} from '@ferndev/woo'

export function AddButton(props:{productId:number}){
  const total=useStore($cartTotal)
  const loading=useStore($cartIsLoading)
  const add=async()=>{const r=await addToCart({productId:props.productId}); if(r.status==='error') alert(r.error.message)}
  return <button onClick={add} disabled={loading()}>Add (cart: {total()})</button>
}
```
