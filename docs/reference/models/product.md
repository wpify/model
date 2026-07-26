# Product models

You are here because you work with WooCommerce products or product categories through wpify/model. `Product` wraps a `WC_Product` (served by `ProductRepository`); `ProductCat` wraps a `WP_Term` in the `product_cat` taxonomy (served by `ProductCatRepository`).

> [!IMPORTANT]
> Requires WooCommerce. The Manager registers both repositories unconditionally, but the first real call without WooCommerce active dies with a PHP `Error` ("Call to undefined function `wc_get_product()`"), not a catchable library exception. Guard with `class_exists( 'WooCommerce' )` yourself. See the [WooCommerce guide](../../guides/woocommerce.md).

## Models and repositories

| Model | Repository | WP object | Storage |
|---|---|---|---|
| `Wpify\Model\Product` | `Wpify\Model\ProductRepository` | `WC_Product` | `wp_posts` (post type `product`) via the WC data store |
| `Wpify\Model\ProductCat` | `Wpify\Model\ProductCatRepository` | `WP_Term` (`product_cat`) | `wp_terms` / `wp_term_taxonomy` + `wp_termmeta` |

`Product` does **not** extend [`Post`](post.md) — it extends `Wpify\Model\Model` directly, and all its data flows through the `WC_Product` object rather than a `WP_Post`. `ProductCat`, by contrast, extends [`Term`](term.md).

## Properties

### Product

Every `#[AccessorObject]` property resolves lazily from the source `WC_Product` via the getter shown, and writes through to the matching `set_*()` setter **at assignment time** — the in-memory `WC_Product` is mutated before you ever call `save()`. See [attributes reference](../attributes.md) for how `#[AccessorObject]` works.

| Property | Type | Source | Notes |
|---|---|---|---|
| `id` | `int` | `WC_Product::get_id()` | Default `0`. |
| `parent_id` | `int` | `WC_Product::get_parent_id()` | Default `0`. |
| `type` | `string` | `WC_Product::get_type()` | `simple`, `variable`, … |
| `name` | `string` | `WC_Product::get_name()` | |
| `slug` | `string` | `WC_Product::get_slug()` | |
| `sku` | `string` | `WC_Product::get_sku()` | |
| `price` | `float` | `WC_Product::get_price()` | WC returns a string; coerced to float. Empty price resolves to `0.0`. |
| `regular_price` | `float` | `WC_Product::get_regular_price()` | Same coercion as `price`. |
| `sale_price` | `float` | `WC_Product::get_sale_price()` | Same coercion as `price`. |
| `stock_quantity` | `int` | `WC_Product::get_stock_quantity()` | Default `0`. |
| `is_in_stock` | `bool` | `WC_Product::is_in_stock()` | No `get_is_in_stock()` exists in WC; the accessor falls back to the method named exactly like the key. |
| `manage_stock` | `bool` | `WC_Product::get_manage_stock()` | |
| `stock_status` | `string` | `WC_Product::get_stock_status()` | `instock` / `outofstock` / `onbackorder`. |
| `catalog_visibility` | `string` | `WC_Product::get_catalog_visibility()` | |
| `short_description` | `string` | `WC_Product::get_short_description()` | |
| `description` | `string` | `WC_Product::get_description()` | |
| `permalink` | `string` | `WC_Product::get_permalink()` | `#[ReadOnlyProperty]`. |
| `category_ids` | `array` | `WC_Product::get_category_ids()` | Writable — **this is the property that persists category changes** (writes through to `WC_Product::set_category_ids()`). |
| `categories` | `array` (`ProductCat[]`) | `#[PostTermsRelation]` → `ProductCatRepository::find_terms_of_post()` | Read-only in practice — assignments are **not** persisted by `save()` (see gotchas). |
| `image_id` | `int` | `WC_Product::get_image_id()` | The featured image attachment ID. |
| `gallery_image_ids` | `array` | `WC_Product::get_gallery_image_ids()` | |
| `is_featured` | `bool` | `WC_Product::get_featured()` | `#[AccessorObject( key: 'featured' )]`. |
| `featured_image` | `?Attachment` | `#[ManyToOneRelation( 'featured_image_id' )]` | **Always `null`** — known limitation (see gotchas). Use `image_id` instead. |
| `wc_product` | `WC_Product\|null` | `get_wc_product()` → `source()` | `#[ReadOnlyProperty]`. The raw underlying `WC_Product`. |

### Product methods

Besides the inherited `Model` API (`source()`, `props()`, `refresh()`, `to_array()`, …), `Product` defines two helpers.

#### `get_wc_product(): WC_Product|null`

Returns the raw underlying `WC_Product`, for when you need WooCommerce's own API.

```php
$wc = $product->get_wc_product();
echo $wc->get_weight(); // result: '0.4'
```

#### `get_vat_rate( string $country_code ): ?float`

Returns `null` for a non-taxable product; otherwise looks up `\WC_Tax::find_rates()` for the given country and the product's tax class, falling back to deriving the rate from the price incl./excl. tax.

```php
$rate = $product->get_vat_rate( 'CZ' );
// result: 21.0
```

> [!WARNING]
> `get_vat_rate()` calls `is_taxable()` on the source object — a sourceless model (fresh `create()`) fatals. The fallback branch divides by the tax-inclusive price, so a taxable product priced at `0` raises `DivisionByZeroError`.

### ProductCat

`ProductCat` extends `Term` — it inherits all its properties (`id`, `name`, `slug`, `description`, `parent_id`, `parent`, `top_parent`, `children`, `count`, `permalink`, …); see [Term models](term.md) for the full table. It adds one property:

| Property | Type | Source | Notes |
|---|---|---|---|
| `products` | `array` (`Product[]`) | `#[TermPostsRelation( Product::class )]` → `ProductRepository::find_all_by_term()` | Lazy, cached, read-only. Runs a `wc_get_products()` query with a `tax_query` on `product_cat` — WooCommerce's default result limit applies. |

> [!NOTE]
> The inherited `parent` property is declared `?Term`, so it resolves through the generic `TermRepository` and returns a plain `Term`, **not** a `ProductCat`. `top_parent` and `children` resolve through the model's own repository (`ProductCatRepository`) and *do* return typed `ProductCat` models. Re-fetch with `$cats->get( $cat->parent_id )` when you need a typed `ProductCat` parent. Also beware `to_array()` — it resolves every lazy property, including the potentially expensive `products` query.

## Repository methods

Both repositories inherit the shared contract (`create()`, `manager()`, `resolve_property()`, `maybe_convert_to_type()`) documented on the [Repository page](../repository.md). Only the family-specific surface is documented here. All snippets assume you obtained the repositories from the Manager:

```php
use Wpify\Model\Manager;
use Wpify\Model\ProductRepository;
use Wpify\Model\ProductCatRepository;

$manager  = new Manager();
$products = $manager->get_repository( ProductRepository::class );
$cats     = $manager->get_repository( ProductCatRepository::class );
```

### ProductRepository

#### `get( mixed $source ): ?ModelInterface`

Resolves, in order: a `Product` instance (returned as-is), a `WC_Product` instance, a numeric ID via `wc_get_product()`, a **SKU** via `wc_get_products( array( 'sku' => …, 'posts_per_page' => 1 ) )`, and finally a **slug** via `get_page_by_path( …, OBJECT, 'product' )`. Returns `null` when nothing matches.

```php
$product = $products->get( 123 );          // by ID
$product = $products->get( 'MY-SKU-001' ); // by SKU
$product = $products->get( 'blue-shirt' ); // by slug
echo $product->name; // result: 'Blue T-shirt'
```

> [!NOTE]
> SKU lookup runs before slug lookup for *any* still-unresolved source — a numeric string that is not a product ID is tried as a SKU, then as a slug. If your SKUs collide with slugs, the SKU wins.

#### `find( array $args = array() ): array`

Thin wrapper over `wc_get_products()` — the args are standard `WC_Product_Query` args, passed through unchanged — wrapping each result into a `Product`. Unlike plain `wc_get_products()`, a `tax_query` arg works here: the repository temporarily hooks `woocommerce_product_data_store_cpt_get_products_query` to merge it in.

```php
$on_sale = $products->find( array(
	'status'    => 'publish',
	'limit'     => 20,
	'tax_query' => array( array( 'taxonomy' => 'product_cat', 'field' => 'slug', 'terms' => 'sale' ) ),
) );
// result: Product[] (up to 20 models)
```

> [!NOTE]
> `'return' => 'ids'` is passed through and short-circuits model wrapping — you get a raw `int[]`, not `Product[]`.

#### `find_all( array $args = array() ): array`

`find()` with a default of `array( 'limit' => -1 )` — every product, no limit.

```php
$all = $products->find_all();
// result: Product[] — one model per product in the catalog
```

#### `find_by_ids( array $ids, array $args = array() ): array`

`find()` with defaults `array( 'limit' => -1, 'include' => $ids )`.

```php
$picked = $products->find_by_ids( array( 12, 34, 56 ) );
// result: Product[] for the existing IDs among 12, 34, 56
```

#### `find_all_by_term( ModelInterface $model ): array`

Takes any term model whose repository defines a `taxonomy()` method and runs `find()` with a `tax_query` on that taxonomy by `term_id`. Throws `IncorrectRepositoryException` when the term's repository has no `taxonomy()` method.

```php
$cat      = $cats->get( 'accessories' );
$in_cat   = $products->find_all_by_term( $cat );
// result: Product[] assigned to the 'accessories' category
```

#### `save( ModelInterface $model ): ModelInterface`

Runs `persist_{prop}()` hooks for non-readonly properties, then calls `$model->source()->save()` — it is `WC_Product::save()` that writes to the database (`wp_posts` plus WooCommerce lookup tables). The model is then refreshed from a freshly loaded `wc_get_product()`.

```php
$product = $products->get( 123 );
$product->stock_quantity = 5;   // writes through to WC_Product::set_stock_quantity()
$product->sale_price     = 19.99;
$product = $products->save( $product ); // WC_Product::save() + model refresh
// result: Product with updated values persisted
```

> [!WARNING]
> A model built by `create()` has **no source object**, and `save()` calls `$model->source()->save()` — a fatal "call to a member function on null". Attach a WC object first, and only set properties **after** attaching it — values assigned before a source exists are only cached on the model and never persisted:
>
> ```php
> $product = $products->create();
> $product->source( new \WC_Product_Simple() ); // attach the source FIRST
> $product->name  = 'Blue T-shirt';             // now writes through to the WC_Product
> $product = $products->save( $product );
> echo $product->id; // result: 124
> ```

#### `delete( ModelInterface $model, bool $force_delete = true ): bool`

Calls `WC_Product::delete( $force_delete )`.

```php
$products->delete( $product );
// result: true — product permanently deleted
```

> [!WARNING]
> The default is `$force_delete = true` — **permanent deletion, skipping trash** — the opposite of WordPress's usual trash-first behavior. Pass `false` to trash instead.

### ProductCatRepository

`ProductCatRepository` extends `TermRepository` and only overrides `model()` (→ `ProductCat::class`) and `taxonomy()` (→ `'product_cat'`). The full method documentation lives on the [Term models page](term.md); the real inherited names are:

| Method | Behavior |
|---|---|
| `get( mixed $source ): ?ModelInterface` | By instance, `WP_Term`, numeric ID, or string — slug first, then name. |
| `find( array $args = [] ): array` | `get_terms()` with `taxonomy => 'product_cat'` default. |
| `find_all( array $args = array() ): array` | `find()` with `hide_empty => false`. |
| `find_not_empty( array $args = array() ): array` | `find()` with `hide_empty => true`. |
| `find_children_of( int $parent_id = 0, array $args = array() ): array` | `find()` with `child_of`; empty array when `$parent_id <= 0`. |
| `find_child_terms_of( ModelInterface $model ): array` | `find()` with `hierarchical => true, hide_empty => false, child_of => $model->id`. |
| `find_terms_of_post( int $post_id ): array` | `get_the_terms( $post_id, 'product_cat' )` wrapped into models. |
| `find_by_ids( array $ids, array $args = array() ): array` | `find()` with `include => $ids`. |
| `save( ModelInterface $model ): ModelInterface` | `wp_insert_term()` / `wp_update_term()` + `#[Meta]` props via `update_term_meta()`. |
| `delete( ModelInterface $model, bool $force_delete = true ): bool` | `wp_delete_term()`; `$force_delete` is unused (terms have no trash). |

> [!NOTE]
> The class docblock advertises `all()`, `not_empty()`, `children_of()`, and `terms_of_post()` — **these methods do not exist**. The real names are `find_all()`, `find_not_empty()`, `find_children_of()`, and `find_terms_of_post()`.

Unlike products, creating a category needs no source object — `TermRepository::save()` inserts via `wp_insert_term()`.

```php
$cat = $cats->create( array( 'name' => 'Sale', 'slug' => 'sale' ) );
$cat = $cats->save( $cat ); // wp_insert_term( ..., 'product_cat' )
echo $cat->id; // result: 15
```

## Behavior notes

- **Assignment writes through immediately.** Setting any `#[AccessorObject]` property calls the matching `WC_Product::set_*()` on the in-memory source object at assignment time. Nothing hits the database until `save()`.
- **`ProductRepository::save()` step by step:** run `persist_{prop}()` hooks for non-readonly props → call `WC_Product::save()` (the actual DB write) → refresh the model from `wc_get_product( $result )` unless the `wpify_model_refresh_model_after_save` filter returns falsy → fire `wpify_model_repository_save_insert` or `_update` (insert vs. update is decided by `$model->source()->get_id()` *before* saving).
- **`ProductCatRepository::save()`** goes through WP core instead: `wp_insert_term()` / `wp_update_term()`, then `#[Meta]` properties via `update_term_meta()`. Failures throw `CouldNotSaveModelException` wrapping the underlying `WP_Error` (see [persistence concepts](../../concepts/persistence.md)).
- **Caching:** resolved property values are cached per model; `null` results are *not* cached and re-resolve on every access. `$model->refresh()` clears the cache (and `ProductCat::$products` with it).
- **Exceptions:** repository methods throw `RepositoryNotInitialized` when the repository was constructed manually and never registered with the Manager (see [Manager reference](../manager.md)).

## Gotchas

> [!WARNING]
> **`Product::$categories` does not persist on `save()`.** `#[PostTermsRelation]` persists only via `PostRepository::save()` — `ProductRepository::save()` never runs source-attribute persistence. Fix: assign `$product->category_ids` (an array of term IDs) instead — it writes through to `WC_Product::set_category_ids()` and persists.

> [!NOTE]
> **Known limitation: `Product::$featured_image` is always `null`.** Its `#[ManyToOneRelation( 'featured_image_id' )]` reads a `featured_image_id` property that does not exist on `Product` (the real property is `image_id`), so the relation silently resolves to `null` every time. Fix: read `$product->image_id` and load the [Attachment](post.md) yourself.

- **SKU beats slug in `get()`** — any unresolved string (even numeric) is tried as a SKU before a slug. Fix: pass an int for ID lookups and keep SKUs distinct from slugs.
- **`delete()` is permanent by default** (`$force_delete = true`). Fix: pass `false` to trash.
- **`find( array( 'return' => 'ids' ) )` returns `int[]`, not models.** Fix: drop the `return` arg when you want `Product[]`.
- **Empty price resolves to `0.0`**, because `price`/`regular_price`/`sale_price` are non-nullable floats and WC returns `''`. Fix: check `$product->wc_product->get_price() === ''` when "no price set" must differ from "free".
- **`ProductCat::$parent` is a plain `Term` model**, not `ProductCat` (it resolves via the declared `?Term` type through the generic `TermRepository`); `top_parent` resolves through `ProductCatRepository` and *is* a `ProductCat`. Fix: re-fetch with `$cats->get( $cat->parent_id )` when you need the `products` relation on the direct parent.
- **`OrderItemLine::$product` is a raw `WC_Product`**, not a wpify `Product` model — wrap it with `$products->get( $line->product )` when working with [orders](order.md).
