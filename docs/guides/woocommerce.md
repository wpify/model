# Working with WooCommerce models

After this page you can read, query, create, update, and delete WooCommerce products, orders, order items, and product categories through the built-in `Product`, `Order`, `OrderItem*`, and `ProductCat` models.

**Prerequisites:** [Installation](../getting-started/installation.md) · [Architecture](../concepts/architecture.md)

> [!IMPORTANT]
> **Requires WooCommerce.** The Manager registers the seven WooCommerce repositories unconditionally — there is no `class_exists( 'WooCommerce' )` guard anywhere in the library. Constructing the Manager without WooCommerce works, but the first real call (anything that reaches `wc_get_product()`, `wc_get_orders()`, …) dies with a PHP `Error` — `Call to undefined function wc_get_product()` — not a catchable library exception. Guard WooCommerce-dependent code yourself.

Wrap any code that touches the WooCommerce repositories in your own guard.

```php
if ( ! class_exists( 'WooCommerce' ) ) {
	return; // WooCommerce inactive — never touch the WC repositories.
}
```

All snippets below assume a shared `$manager` (`Wpify\Model\Manager`) instance, set up as shown in [Installation](../getting-started/installation.md).

## Reading products

Get `ProductRepository` from the Manager and fetch a product by ID.

```php
use Wpify\Model\ProductRepository;

$products = $manager->get_repository( ProductRepository::class );
$product  = $products->get( 123 ); // wc_get_product( 123 )

echo $product->name; // result: Hoodie with Logo
```

`get()` also accepts a `Product` model or `WC_Product` object (returned/wrapped as-is), a SKU, or a slug — it tries, in order: instance → numeric ID via `wc_get_product()` → SKU via `wc_get_products( array( 'sku' => … ) )` → slug via `get_page_by_path()`. It returns `null` when nothing matches.

```php
$product = $products->get( 'MY-SKU-001' );       // by SKU
$product = $products->get( 'hoodie-with-logo' ); // by slug
// result: Wpify\Model\Product, or null if nothing matches
```

> [!NOTE]
> SKU lookup runs before slug lookup, and a numeric string that is not a product ID is still tried as a SKU and then as a slug. Keep that in mind if your SKUs are numeric.

### Product properties

Almost every `Product` property is an `#[AccessorObject]` property: reading it calls the matching getter on the underlying `WC_Product` source object, then coerces the value to the declared PHP type (see [property resolution](../concepts/property-resolution.md)).

| Property | Type | Source | Notes |
|---|---|---|---|
| `id` | `int` | `WC_Product::get_id()` | `0` for unsaved products |
| `parent_id` | `int` | `WC_Product::get_parent_id()` | |
| `type` | `string` | `WC_Product::get_type()` | `simple`, `variable`, … |
| `name` | `string` | `WC_Product::get_name()` | |
| `slug` | `string` | `WC_Product::get_slug()` | |
| `sku` | `string` | `WC_Product::get_sku()` | |
| `price` | `float` | `WC_Product::get_price()` | WC's empty-string price coerces to `0.0` |
| `regular_price` | `float` | `WC_Product::get_regular_price()` | |
| `sale_price` | `float` | `WC_Product::get_sale_price()` | |
| `stock_quantity` | `int` | `WC_Product::get_stock_quantity()` | |
| `manage_stock` | `bool` | `WC_Product::get_manage_stock()` | |
| `stock_status` | `string` | `WC_Product::get_stock_status()` | |
| `is_in_stock` | `bool` | `WC_Product::is_in_stock()` | Method-name fallback — no `get_is_in_stock()` exists on `WC_Product` |
| `catalog_visibility` | `string` | `WC_Product::get_catalog_visibility()` | |
| `short_description` | `string` | `WC_Product::get_short_description()` | |
| `description` | `string` | `WC_Product::get_description()` | |
| `image_id` | `int` | `WC_Product::get_image_id()` | Featured image attachment ID |
| `gallery_image_ids` | `array` | `WC_Product::get_gallery_image_ids()` | |
| `is_featured` | `bool` | `WC_Product::get_featured()` | Declared as `#[AccessorObject( key: 'featured' )]` |
| `category_ids` | `array` | `WC_Product::get_category_ids()` | Writable; persists on save |
| `categories` | `ProductCat[]` | `get_the_terms( $id, 'product_cat' )` | Read-only in practice — see the warning under [Updating a product](#updating-a-product) |
| `permalink` | `string` | `WC_Product::get_permalink()` | `#[ReadOnlyProperty]` |
| `wc_product` | `WC_Product\|null` | `source()` | `#[ReadOnlyProperty]` — the raw source object |
| `featured_image` | `?Attachment` | — | Always `null` — see below |

> [!NOTE]
> Known limitation: `Product::$featured_image` always resolves to `null`. Its `#[ManyToOneRelation( 'featured_image_id' )]` reads a `featured_image_id` property that does not exist on `Product` (the real property is `image_id`), so the relation silently short-circuits. Use `$product->image_id` and load the attachment yourself.

### VAT rate

`Product::get_vat_rate( string $country_code ): ?float` returns the product's tax rate for a country via `WC_Tax::find_rates()`, or `null` when the product is not taxable.

```php
$rate = $product->get_vat_rate( 'CZ' );
// result: 21.0 (float), or null for a non-taxable product
```

## Querying products

`ProductRepository::find()` is a thin wrapper over `wc_get_products()` — pass any `WC_Product_Query` arguments and get `Product[]` back. Unlike plain `wc_get_products()`, a `tax_query` argument works: the repository temporarily registers the `woocommerce_product_data_store_cpt_get_products_query` filter to support it.

```php
$on_sale = $products->find( array(
	'status'    => 'publish',
	'limit'     => 20,
	'tax_query' => array( array( 'taxonomy' => 'product_cat', 'field' => 'slug', 'terms' => 'sale' ) ),
) );
// result: Product[] (up to 20 published products in the "sale" category)
```

| Method | Signature | Notes |
|---|---|---|
| `find` | `find( array $args = array() ): array` | `wc_get_products( $args )`, each result wrapped as a `Product` |
| `find_all` | `find_all( array $args = array() ): array` | `find()` with default `limit => -1` |
| `find_by_ids` | `find_by_ids( array $ids, array $args = array() ): array` | `find()` with defaults `limit => -1`, `include => $ids` |
| `find_all_by_term` | `find_all_by_term( ModelInterface $model ): array` | Products in a term — pass a `ProductCat` (or any term model whose repository has a `taxonomy()` method); builds a `tax_query` by `term_id` |

Use `find_all_by_term()` to list the products in a category without writing the `tax_query` yourself.

```php
use Wpify\Model\ProductCatRepository;

$cat      = $manager->get_repository( ProductCatRepository::class )->get( 'accessories' );
$in_cat   = $products->find_all_by_term( $cat );
// result: Product[] — products in "accessories", capped at WooCommerce's default query limit
```

> [!NOTE]
> Known limitation: despite its name, `find_all_by_term()` does not set `limit => -1` (unlike `find_all()`), so `wc_get_products()` applies its default limit — the `posts_per_page` option, typically 10. A category with more products silently returns a truncated list. When you need the full set, call `find_all()` with an explicit `tax_query` instead.

> [!NOTE]
> `find( array( 'return' => 'ids' ) )` intentionally breaks the "always models" contract and returns a raw `int[]` of product IDs.

## Creating a product

`create()` builds an in-memory model without attaching any WooCommerce source object, and `save()` delegates to the source object's own `save()` method — so the order of operations matters.

> [!WARNING]
> Calling `create( array( 'name' => … ) )` and then `save()` fatals with *"Call to a member function get_id() on null"* — the model has no `WC_Product` source. Worse, properties set before a source is attached are only cached on the model and are **never persisted**. Always attach the source object first, then set properties.

This is the working creation sequence.

```php
use Wpify\Model\ProductRepository;

$products = $manager->get_repository( ProductRepository::class );
$product  = $products->create();
$product->source( new \WC_Product_Simple() ); // attach the source FIRST
$product->name = 'New product';               // now writes through to the WC_Product
$product = $products->save( $product );
echo $product->id; // result: 124 (the new product ID)
```

At the WordPress layer, `save()` runs your model's `persist_{prop}()` hooks (if any), then calls `WC_Product::save()`, which writes `wp_posts`, `wp_postmeta`, and WooCommerce's lookup tables, and finally refreshes the model from a freshly loaded `wc_get_product()`.

## Updating a product

Assigning to an `#[AccessorObject]` property writes through to the in-memory `WC_Product` immediately (`$product->name = 'X'` calls `WC_Product::set_name( 'X' )`); nothing touches the database until you call `save()`, which calls `WC_Product::save()`.

```php
$product = $products->get( 123 );
$product->stock_quantity = 5;    // WC_Product::set_stock_quantity( 5 ), in memory
$product->sale_price     = 19.99;
$products->save( $product );     // WC_Product::save() writes to the database
// result: the saved Product, refreshed from the database
```

> [!WARNING]
> `Product::$categories` does **not** persist on save. Its `#[PostTermsRelation]` only persists through `PostRepository::save()` (and its subclasses) — `ProductRepository::save()` never calls relation `persist()` — so category models assigned to `$product->categories` are silently dropped. Assign term IDs to `$product->category_ids` instead, which writes through to `WC_Product::set_category_ids()` and persists on save.

Set categories the way that actually persists.

```php
$product->category_ids = array( 15, 22 ); // WC_Product::set_category_ids()
$products->save( $product );
// result: product assigned to product_cat terms 15 and 22
```

## Deleting a product

`delete()` calls `WC_Product::delete( $force_delete )` and returns a boolean.

```php
$products->delete( $product );        // permanent delete (default)
$products->delete( $product, false ); // move to trash instead
// result: true
```

> [!WARNING]
> `$force_delete` defaults to `true` — the product is deleted permanently, skipping the trash. That is the opposite of WordPress's usual trash-first behavior; pass `false` to trash.

## Orders

### Getting an order

`OrderRepository::get()` accepts an `Order` model, a `WC_Order` object, a numeric ID, or an **order key** string.

```php
use Wpify\Model\OrderRepository;

$orders = $manager->get_repository( OrderRepository::class );
$order  = $orders->get( 456 );                      // wc_get_order( 456 )
$order  = $orders->get( 'wc_order_h9DpN3qXbXrWm' ); // by order key
// result: Wpify\Model\Order, or null if nothing matches
```

> [!NOTE]
> A string passed to `OrderRepository::get()` means an *order key* (resolved via `wc_get_order_id_by_order_key()`), not a slug — different semantics from `ProductRepository::get()`. Also, a `WC_Order_Refund` object is not accepted; only `WC_Order` instances resolve.

### Querying orders

`find()` passes its arguments straight to `wc_get_orders()`; `find_all()` adds a default `limit => -1`.

```php
$processing = $orders->find( array( 'status' => 'processing', 'limit' => 10 ) );
// result: Order[] — the 10 most recent processing orders
```

> [!NOTE]
> `OrderRepository::find_by_ids( array $ids )` loads each ID with `get()` and keeps unresolvable IDs as `null` entries in the returned array — filter the result before iterating.

### Order properties

| Property | Type | Source | Notes |
|---|---|---|---|
| `id` | `int` | `WC_Order::get_id()` | |
| `parent_id` | `int` | `WC_Order::get_parent_id()` | |
| `total` | `string` | `WC_Order::get_total()` | WC stores totals as strings — cast with `(float) $order->total` for math |
| `order_key` | `string` | `WC_Order::get_order_key()` | |
| `weight` | `string` | `Order::get_weight()` | The model getter wins over the accessor — computed sum of line-item product weights, coerced to string |
| `wc_order` | `?WC_Abstract_Order` | `source()` | `#[ReadOnlyProperty]` — the raw source object |
| `line_items` | `OrderItemLine[]` | `WC_Order::get_items( 'line_item' )` | `#[ReadOnlyProperty]` |
| `shipping_items` | `OrderItemShipping[]` | `WC_Order::get_items( 'shipping' )` | `#[ReadOnlyProperty]` |
| `fee_items` | `OrderItemFee[]` | `WC_Order::get_items( 'fee' )` | `#[ReadOnlyProperty]` |
| `items` | `array` | `Order::get_items()` | `#[ReadOnlyProperty]` — merge of the three collections above |

### Order items

Order items are resolved lazily by the `#[OrderItemsRelation]` source attribute (see [Relations](relations.md)): each `WC_Order_Item` of the requested type is wrapped in a typed model.

| Order property | Model class | WC item type | Own properties beyond `OrderItem` |
|---|---|---|---|
| `$order->line_items` | `OrderItemLine` | `line_item` | `product`, `product_id`, `variation_id` |
| `$order->shipping_items` | `OrderItemShipping` | `shipping` | `method_id`, `instance_id`, `method_title` |
| `$order->fee_items` | `OrderItemFee` | `fee` | — (base properties only) |

All three extend `OrderItem`, which contributes the shared properties.

| Property | Type | Source | Notes |
|---|---|---|---|
| `id` | `int` | `WC_Order_Item::get_id()` | |
| `type` | `string` | `WC_Order_Item::get_type()` | |
| `name` | `string` | `WC_Order_Item::get_name()` | |
| `quantity` | `string` | `WC_Order_Item::get_quantity()` | Coerced from WC's int — cast with `(int) $item->quantity` |
| `tax_total` | `float` | `WC_Order_Item::get_total_tax()` | Property name differs from WC's `total_tax` |
| `tax_class` | `string` | `WC_Order_Item::get_tax_class()` | |
| `unit_price_tax_included` | `float` | `OrderItem::get_unit_price_tax_included()` | `(total + tax) / quantity` |
| `unit_price_tax_excluded` | `float` | `OrderItem::get_unit_price_tax_excluded()` | `total / quantity` |
| `vat_rate` | `float` | `OrderItem::get_vat_rate()` | Rate percent from the order's tax lines |
| `vat_rate_id` | `int` | `OrderItem::get_vat_rate_id()` | |
| `wc_order_item` | `?WC_Order_Item` | `source()` | The raw source object |

Iterate a collection like any array of models.

```php
foreach ( $order->line_items as $item ) {
	printf( "%s × %d = %.2f\n", $item->name, (int) $item->quantity, $item->get_unit_price() );
}
// result: Hoodie with Logo × 2 = 22.50
```

> [!NOTE]
> `OrderItemRepository::find()`, `find_all()`, and `find_by_ids()` always return empty arrays — by design (the repository is marked `@internal` and item queries won't be implemented). The only way to enumerate order items is through an `Order` model's `line_items` / `shipping_items` / `fee_items` / `items` properties.

> [!NOTE]
> `OrderItemLine::$product` returns the raw `WC_Product` from `WC_Order_Item_Product::get_product()`, not a `Wpify\Model\Product`. Pass it (or `$item->product_id`) through `ProductRepository::get()` when you need the model.

Convert a line item's product to a model when you want model semantics.

```php
use Wpify\Model\ProductRepository;

$products = $manager->get_repository( ProductRepository::class );
$model    = $products->get( $order->line_items[0]->product );
// result: Wpify\Model\Product wrapping the same WC_Product
```

### Updating an order item

Order item properties write through to the in-memory `WC_Order_Item` on assignment; save through the matching item repository, which calls `WC_Order_Item::save()` and refreshes the model's caches.

```php
use Wpify\Model\OrderItemLineRepository;

$item_repo  = $manager->get_repository( OrderItemLineRepository::class );
$item       = $order->line_items[0];
$item->name = 'Renamed line';  // writes through to WC_Order_Item_Product::set_name()
$item_repo->save( $item );     // WC_Order_Item::save()
// result: the item row in wp_woocommerce_order_items is updated
```

### Order helpers

`Order::get_weight( string $unit = 'g' ): float` sums the weight of each line item's product, converting between the store weight unit and `$unit` for the `g`↔`kg` pair.

```php
$kg = $order->get_weight( 'kg' );
// result: 2.5 (float)
```

> [!NOTE]
> Known limitation: `get_weight()` ignores item quantities — three line items of a 2 kg product on one row count as 2 kg, not 6 kg. Sum `$item->product->get_weight() * (int) $item->quantity` over `$order->line_items` yourself if you need quantity-aware totals.

`Order::has_shipping_method( $shipping_method_ids ): bool` checks the order's shipping items against `"{method_id}:{instance_id}"` strings — pass one string or an array of them.

```php
if ( $order->has_shipping_method( array( 'flat_rate:3', 'local_pickup:1' ) ) ) {
	// order ships via one of these method instances
}
// result: true when any shipping item matches
```

## Product categories

`ProductCatRepository` is a `TermRepository` bound to WooCommerce's `product_cat` taxonomy; `ProductCat` extends `Term`, so it carries the full term property set (see [Term models](../reference/models/term.md)) plus a lazy `products` reverse relation.

```php
use Wpify\Model\ProductCatRepository;

$cats = $manager->get_repository( ProductCatRepository::class );
$cat  = $cats->get( 'accessories' ); // by slug — also accepts ID, name, or WP_Term
echo $cat->name; // result: Accessories
```

`ProductCat::$products` lazily loads the category's products via a `product_cat` tax query — cached after the first read, cleared by `$cat->refresh()`.

```php
foreach ( $cat->products as $product ) {
	echo $product->name; // Product[], loaded via ProductRepository::find_all_by_term()
}
// result: one name per product, capped at WooCommerce's default query limit
```

> [!NOTE]
> Known limitation: `$cat->products` goes through `ProductRepository::find_all_by_term()`, which does not set `limit => -1` — results are capped at WooCommerce's default query limit (the `posts_per_page` option, typically 10). Call `ProductRepository::find_all()` with an explicit `tax_query` when you need every product in the category.

The repository's finders wrap `get_terms()` on the `product_cat` taxonomy.

| Method | Signature | Behavior |
|---|---|---|
| `find` | `find( array $args = array() ): array` | `get_terms()` with default `taxonomy => 'product_cat'` |
| `find_all` | `find_all( array $args = array() ): array` | `find()` with `hide_empty => false` |
| `find_not_empty` | `find_not_empty( array $args = array() ): array` | `find()` with `hide_empty => true` |
| `find_children_of` | `find_children_of( int $parent_id = 0, array $args = array() ): array` | `find()` with `child_of => $parent_id`; empty array when `$parent_id <= 0` |
| `find_terms_of_post` | `find_terms_of_post( int $post_id ): array` | `get_the_terms( $post_id, 'product_cat' )` wrapped into models |
| `find_child_terms_of` | `find_child_terms_of( ModelInterface $model ): array` | `find()` with `hierarchical => true`, `hide_empty => false`, `child_of => $model->id` |
| `find_by_ids` | `find_by_ids( array $ids, array $args = array() ): array` | `find()` with `include => $ids` |

Creating a category is safe with plain `create()` + `save()` — term repositories persist via `wp_insert_term()` and need no source object, unlike the product and order repositories.

```php
$cat = $cats->create( array( 'name' => 'Sale', 'slug' => 'sale' ) );
$cats->save( $cat ); // wp_insert_term( 'Sale', 'product_cat', … )
echo $cat->id; // result: 87 (the new term ID)
```

## Related

- [Querying models](querying.md) — `get()`/`find()` semantics across all model families
- [Relations](relations.md) — every relation attribute, including `OrderItemsRelation` and `PostTermsRelation`
- [Custom taxonomies](custom-taxonomies.md) — the term-model pattern `ProductCat` is built on
- [Troubleshooting](troubleshooting.md) — error messages and their fixes
- Reference: [Product models](../reference/models/product.md) · [Order models](../reference/models/order.md) · [Term models](../reference/models/term.md) · [Attributes](../reference/attributes.md)
