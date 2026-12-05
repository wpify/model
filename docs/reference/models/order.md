# Order models

You'll land here when you work with WooCommerce orders and their line, fee, and shipping items as wpify models. `Order` wraps a `WC_Order` and is served by `OrderRepository`; each order item wraps a `WC_Order_Item` subclass and is served by its own repository.

> [!IMPORTANT]
> Requires WooCommerce. The Manager registers these repositories even when WooCommerce is not active, and the first real call then dies with a PHP `Error` (`Call to undefined function wc_get_order()`) — not a catchable library exception. Guard with `class_exists( 'WooCommerce' )` yourself. See the [WooCommerce guide](../../guides/woocommerce.md).

## Models and repositories

| Model | Repository | WP object | Storage |
|---|---|---|---|
| `Order` | `OrderRepository` | `WC_Order` (source typed `WC_Abstract_Order`) | HPOS order tables (`wp_wc_orders`) or legacy `wp_posts`, whichever the store uses |
| `OrderItem` | `OrderItemRepository` (internal) | `WC_Order_Item` | `wp_woocommerce_order_items` + `wp_woocommerce_order_itemmeta` |
| `OrderItemLine` | `OrderItemLineRepository` | `WC_Order_Item_Product` | same as `OrderItem` |
| `OrderItemFee` | `OrderItemFeeRepository` | `WC_Order_Item_Fee` | same as `OrderItem` |
| `OrderItemShipping` | `OrderItemShippingRepository` | `WC_Order_Item_Shipping` | same as `OrderItem` |

The repositories only use WooCommerce CRUD functions (`wc_get_order()`, `wc_get_orders()`, `WC_Order::save()`), so they work identically with HPOS and legacy post storage.

> [!NOTE]
> `OrderItemRepository` is marked `@internal`. The public entry points for order items are the three subclass repositories and — for reading — the `Order` model's relation properties below.

## Properties

### Order

All `#[AccessorObject]` properties resolve from the source `WC_Order`, and assigning them writes through to the matching in-memory `WC_Order` setter immediately when one exists (nothing touches the database until `save()`). `WC_Order` has no `set_weight()`, so assigning `weight` only caches a value on the model and is never persisted.

| Property | Type | Source | Notes |
|---|---|---|---|
| `id` | `int` | `#[AccessorObject]` → `WC_Order::get_id()` | `0` for an unsaved order. |
| `parent_id` | `int` | `#[AccessorObject]` → `WC_Order::get_parent_id()` | |
| `weight` | `string` | getter `get_weight()` (wins over its `#[AccessorObject]`) | Computed sum of line-item product weights coerced to string — **not** stored order meta. See gotchas. |
| `total` | `string` | `#[AccessorObject]` → `WC_Order::get_total()` | WooCommerce stores totals as strings; cast with `(float) $order->total` for math. |
| `order_key` | `string` | `#[AccessorObject]` → `WC_Order::get_order_key()` | E.g. `wc_order_h9DpN3qXbXrWm`. |
| `wc_order` | `?WC_Abstract_Order` | getter `get_wc_order()` → `source()` | Read-only. The raw underlying WooCommerce object. |
| `line_items` | `OrderItemLine[]` | `#[OrderItemsRelation]` | Read-only, cached after first read. |
| `shipping_items` | `OrderItemShipping[]` | `#[OrderItemsRelation( 'shipping' )]` | Read-only, cached. |
| `fee_items` | `OrderItemFee[]` | `#[OrderItemsRelation( 'fee' )]` | Read-only, cached. |
| `items` | `array` | getter `get_items()` | Read-only merge of the three collections above. |

The item collections resolve lazily through `WC_Order::get_items( $type )`, wrapping each raw item via the matching item repository.

```php
use Wpify\Model\OrderRepository;

$orders = $manager->get_repository( OrderRepository::class );
$order  = $orders->get( 456 );

foreach ( $order->line_items as $item ) {
	echo $item->name . ' × ' . (int) $item->quantity . PHP_EOL;
}
// result: Blue T-shirt × 2
```

#### `get_weight( string $unit = 'g' ): float`

Sums `WC_Product::get_weight()` across the order's line items, converting between the store unit (`get_option( 'woocommerce_weight_unit' )`) and `$unit` for the `g`↔`kg` pair only.

```php
$kg = $order->get_weight( 'kg' );
// result: 2.5
```

> [!WARNING]
> Known limitation: `get_weight()` ignores item quantities — three units of a 2 kg product count as 2 kg, not 6 kg. Sum `$item->product->get_weight() * (int) $item->quantity` yourself if you need quantity-aware totals.

#### `has_shipping_method( $shipping_method_ids ): bool`

Checks the order's shipping items against one `"{method_id}:{instance_id}"` string or an array of them.

```php
if ( $order->has_shipping_method( array( 'flat_rate:3', 'local_pickup:1' ) ) ) {
	// offer pickup instructions
}
// result: true when any shipping item matches
```

#### `get_items(): array`

Returns `array_merge( $order->line_items, $order->shipping_items, $order->fee_items )` — the same value the lazy `items` property caches.

```php
$count = count( $order->get_items() );
// result: 4 (2 line items + 1 shipping + 1 fee)
```

### OrderItem

Base class for all item types. `#[AccessorObject]` properties resolve from the source `WC_Order_Item`.

| Property | Type | Source | Notes |
|---|---|---|---|
| `id` | `int` | `#[AccessorObject]` → `WC_Order_Item::get_id()` | `0` for an unsaved item. |
| `type` | `string` | `#[AccessorObject]` → `WC_Order_Item::get_type()` | `line_item`, `shipping`, or `fee`. |
| `name` | `string` | `#[AccessorObject]` → `WC_Order_Item::get_name()` | |
| `quantity` | `string` | `#[AccessorObject]` → `WC_Order_Item::get_quantity()` | WooCommerce returns an int; the declared type coerces it to string — cast with `(int) $item->quantity`. |
| `tax_total` | `float` | `#[AccessorObject( 'total_tax' )]` → `WC_Order_Item::get_total_tax()` | Property name differs from the WooCommerce key. |
| `tax_class` | `string` | `#[AccessorObject]` → `WC_Order_Item::get_tax_class()` | |
| `unit_price_tax_included` | `float` | getter `get_unit_price_tax_included()` | See the `TypeError` gotcha for zero-quantity items. |
| `unit_price_tax_excluded` | `float` | getter `get_unit_price_tax_excluded()` | Same gotcha. |
| `vat_rate` | `float` | getter `get_vat_rate()` | Resolved from the order's tax lines, with arithmetic fallbacks. |
| `vat_rate_id` | `int` | getter `get_vat_rate_id()` | First non-zero tax rate id on the item, else `0`. |
| `wc_order_item` | `?WC_Order_Item` | getter `get_wc_order_item()` → `source()` | Not marked `#[ReadOnlyProperty]`, but assigning it only caches a value and never swaps `source()` — treat it as read-only. |

#### `get_unit_price( bool $inc_tax = true ): ?float`

Computes `(total [+ tax]) / quantity` from the source item; returns `null` when the item has no `get_total()` or its quantity is `0`. Prefer this over the two typed properties when a zero-quantity item is possible.

```php
$item  = $order->line_items[0];
$price = $item->get_unit_price( false );
// result: 12.5 (or null for a zero-quantity item)
```

### OrderItemLine

Extends `OrderItem` — inherits all its properties. Represents `line_item` rows (products).

| Property | Type | Source | Notes |
|---|---|---|---|
| `product` | `?WC_Product` | `#[AccessorObject]` → `WC_Order_Item_Product::get_product()` | Raw WooCommerce object — see the note below. |
| `product_id` | `int` | `#[AccessorObject]` → `WC_Order_Item_Product::get_product_id()` | |
| `variation_id` | `int` | `#[AccessorObject]` → `WC_Order_Item_Product::get_variation_id()` | `0` for non-variable products. |

> [!NOTE]
> `$line->product` is a raw `WC_Product`, not a wpify [`Product`](product.md) model — no repository is registered for the `WC_Product` class, so type coercion returns the WooCommerce object as-is. Wrap it yourself when you need the model API.

```php
use Wpify\Model\ProductRepository;

$products = $manager->get_repository( ProductRepository::class );
$product  = $products->get( $order->line_items[0]->product );
// result: Wpify\Model\Product wrapping the same WC_Product
```

### OrderItemFee

Extends `OrderItem` — inherits all its properties and adds nothing of its own. It exists so fee rows get their own type via `Order::$fee_items`. On a fee, `quantity` resolves to `'1'` (WooCommerce's fixed fee quantity).

### OrderItemShipping

Extends `OrderItem` — inherits all its properties. Represents `shipping` rows.

| Property | Type | Source | Notes |
|---|---|---|---|
| `method_id` | `string` | `#[AccessorObject]` → `WC_Order_Item_Shipping::get_method_id()` | E.g. `flat_rate`. |
| `instance_id` | `string` | `#[AccessorObject]` → `WC_Order_Item_Shipping::get_instance_id()` | Numeric string. |
| `method_title` | `string` | `#[AccessorObject]` → `WC_Order_Item_Shipping::get_method_title()` | Customer-facing label. |

`Order::has_shipping_method()` matches against `"{method_id}:{instance_id}"` built from these two properties.

## Repository methods

Only the methods that differ from the shared contract are listed; `create()`, `manager()`, and property resolution are documented once on the [Repository reference](../repository.md).

### OrderRepository

#### `get( mixed $source ): ?Order`

Resolves, in order: an `Order` model (returned as-is), a `WC_Order` instance, a numeric ID via `wc_get_order()`, and finally a string treated as an **order key** via `wc_get_order_id_by_order_key()`. Returns `null` when nothing matches.

```php
$order = $orders->get( 456 );                      // wc_get_order( 456 )
$order = $orders->get( 'wc_order_h9DpN3qXbXrWm' ); // by order key
// result: Wpify\Model\Order, or null if not found
```

> [!NOTE]
> A string means order key here — not a slug or URL, unlike `PostRepository::get()` or `ProductRepository::get()`. Also, the instance check is against `WC_Order` specifically, so passing a `WC_Order_Refund` object returns `null`.

#### `find( array $args = array() ): Order[]`

Passes `$args` straight to `wc_get_orders()` (see WooCommerce's order-query docs for the argument list) and wraps each result via `get()`.

```php
$processing = $orders->find( array( 'status' => 'processing', 'limit' => 10 ) );
// result: array of up to 10 Wpify\Model\Order
```

#### `find_all( array $args = array() ): Order[]`

Calls `find()` with a default of `array( 'limit' => -1 )` — every order in the store.

```php
$all = $orders->find_all();
// result: Wpify\Model\Order[] — unbounded; avoid on large stores
```

#### `find_by_ids( array $ids ): array`

Calls `get()` once per ID. Unlike `ProductRepository::find_by_ids()`, it takes no `$args` parameter, and IDs that don't resolve produce `null` entries in the result.

```php
$some = array_filter( $orders->find_by_ids( array( 456, 999999 ) ) );
// result: [ Order ] — the unknown ID yielded null, removed by array_filter
```

#### `save( ModelInterface $model ): Order`

Runs `persist_{prop}()` hooks for non-readonly properties, then calls `$model->source()->save()` — `WC_Order::save()` writes the order to the database. The model is refreshed from a freshly loaded `wc_get_order()` unless the `wpify_model_refresh_model_after_save` filter returns falsy, then `wpify_model_repository_save_insert` or `_update` fires.

```php
$order        = $orders->get( 456 );
$order->total = '99.00';       // writes through to WC_Order::set_total() in memory
$orders->save( $order );       // WC_Order::save() persists it
// result: Wpify\Model\Order refreshed from the database
```

Throws `CouldNotSaveModelException` when the save result is a `WP_Error` (rare — `WC_Order::save()` normally returns an int).

#### `delete( ModelInterface $model, bool $force_delete = true ): bool`

Calls `$model->source()->delete( $force_delete )` on the `WC_Order`.

> [!WARNING]
> The default is `$force_delete = true` — the order is deleted permanently, skipping trash. Pass `false` to trash instead.

```php
$orders->delete( $order, false ); // moves the order to trash
// result: true
```

### Order item repositories

`OrderItemLineRepository`, `OrderItemFeeRepository`, and `OrderItemShippingRepository` each extend the internal `OrderItemRepository` and override only `model()`. All four share these methods:

#### `get( mixed $source ): ?OrderItem`

Accepts a model instance, a `WC_Order_Item`, or a numeric item ID resolved via `WC_Order_Factory::get_order_item()`. There is no string lookup.

```php
use Wpify\Model\OrderItemLineRepository;

$items = $manager->get_repository( OrderItemLineRepository::class );
$item  = $items->get( 789 ); // WC_Order_Factory::get_order_item( 789 )
// result: Wpify\Model\OrderItemLine, or null
```

#### `save( ModelInterface $model ): OrderItem`

Runs `persist_{prop}()` hooks, then `$model->source()->save()` — `WC_Order_Item::save()` writes to `wp_woocommerce_order_items` — and calls `$model->refresh()` to clear cached values. Unlike the order and product repositories, it fires no save actions and skips the refresh filter.

```php
$item       = $order->line_items[0];
$item->name = 'Renamed line';  // writes through to WC_Order_Item_Product::set_name()
$items->save( $item );         // WC_Order_Item::save()
// result: Wpify\Model\OrderItemLine with caches cleared
```

#### `delete( ModelInterface $model, bool $force_delete = true ): bool`

Calls `$model->source()->delete( $force_delete )` on the `WC_Order_Item`, removing the row from the order-items tables.

```php
$items->delete( $item );
// result: true
```

#### `find()`, `find_all()`, `find_by_ids()`

> [!NOTE]
> All three always return an empty array — by design, marked `@internal` and "won't be implemented". They are not broken queries to debug. To enumerate items, read them through an `Order` model's `line_items`, `shipping_items`, `fee_items`, or `items` properties.

```php
$items->find_all();
// result: array() — always; use $order->line_items instead
```

## Behavior notes

- Assigning an `#[AccessorObject]` property calls the matching WooCommerce setter on the in-memory source object immediately, when one exists — `WC_Order` has no `set_weight()`, so assigning `weight` is a silent no-op at the source level. The database is only touched by `save()`. See [persistence](../../concepts/persistence.md).
- `save()` decides between the `wpify_model_repository_save_insert` and `_update` actions by checking `$model->source()->get_id()` before saving.
- `create()` builds a model **without** a WooCommerce source object — see the warning in the gotchas below before saving one.
- The item collections (`line_items`, `shipping_items`, `fee_items`, `items`) are cached after first read; call `$order->refresh()` after mutating the underlying `WC_Order` to re-resolve them.
- Readonly properties (`wc_order`, the item collections) are never persisted by any save loop.
- Property reads follow the standard lazy flow — cache, `get_*` getter, source attribute, type coercion — described in [property resolution](../../concepts/property-resolution.md).

## Gotchas

> [!WARNING]
> `create()` + `save()` fatals. `OrderRepository::create()` returns a model with no source object, and `save()` then dereferences the missing source — a PHP fatal (`Call to a member function get_id() on null`, from the insert/update check that runs before `WC_Order::save()`). Attach a source first (`$order->source( new WC_Order() );`) and set properties *after* attaching, or the values never reach WooCommerce. Details in the [WooCommerce guide](../../guides/woocommerce.md).

- **`get_weight()` ignores quantities** (known limitation) — multiply by `(int) $item->quantity` yourself. The lazy `weight` property is this same computed sum coerced to string, not WooCommerce order meta.
- **`delete()` is permanent by default** on both orders and items — pass `false` as `$force_delete` to trash an order instead.
- **`$line->product` is a raw `WC_Product`** — wrap it via `ProductRepository::get()` to get a [`Product`](product.md) model.
- **`unit_price_tax_included` / `unit_price_tax_excluded` throw `TypeError` on zero-quantity items** — their getters declare `: float` but delegate to `?float`; call `get_unit_price()` directly and handle `null`.
- **`get_vat_rate()` can throw `DivisionByZeroError`** when the item's total is `0` and a fallback branch runs — guard totals before reading `vat_rate` on free items.
- **`total` and `quantity` are strings** — cast with `(float)` / `(int)` before doing math.
- **`find_by_ids()` returns `null` entries** for unresolvable IDs — wrap it in `array_filter()`.
- **`wc_order_item` looks writable but isn't effectively** — assigning it caches a value without swapping `source()`; treat it as read-only.
