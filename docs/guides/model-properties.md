# Shaping model properties

After this page you can give a model computed properties, normalized writes, custom save logic, aliases, and read-only guards — everything a property can do beyond plain source fields and meta.

**Prerequisites:** [Installation](../getting-started/installation.md), [Property resolution](../concepts/property-resolution.md), [Custom post types](custom-post-types.md)

## Setup for the examples

Every example below is a variation of the bookstore `Book` model (custom post type `book`) served by this repository, registered once with the Manager.

```php
<?php

use Wpify\Model\Manager;
use Wpify\Model\PostRepository;

class BookRepository extends PostRepository {
	public function model(): string {
		return Book::class;
	}

	public function post_types(): array {
		return array( 'book' );
	}
}

$manager = new Manager( new BookRepository() );
```

Each section defines its own complete `Book` class; drop the one you need next to this repository. Usage snippets fetch the repository with `$books = $manager->get_repository( BookRepository::class );`.

## Defaults and nullability

The model constructor records each declared public property's type, default value, and nullability. When [property resolution](../concepts/property-resolution.md) comes back with `null`, the property's declared default is returned instead — and on a nullable property, an empty string from the source also collapses to the default before any type coercion runs.

```php
<?php

use Wpify\Model\Attributes\Meta;
use Wpify\Model\Post;

class Book extends Post {
	#[Meta( meta_key: 'isbn' )]
	public string $isbn = '';

	#[Meta( meta_key: '_subtitle' )]
	public ?string $subtitle = null;
}
```

Reading a book whose meta rows do not exist shows the difference — the nullable property yields its `null` default, the non-nullable one coerces to an empty string.

```php
$book = $books->get( 42 );
var_dump( $book->subtitle ); // result: NULL
var_dump( $book->isbn );     // result: string(0) ""
```

At the WordPress layer, `get( 42 )` wraps `get_post( 42 )`, and each meta property reads via `get_post_meta()` on first access.

> [!NOTE]
> A resolved value of `null` is not treated as cached — the cache check is `isset()`-based. A nullable property that genuinely resolves to `null` re-runs its lookup on every read. Untyped properties are treated as `string` and are not nullable.

## Computed properties with `get_{prop}()`

Declare a public property and add a `get_{prop}()` method to compute its value; the repository checks for this method first, so it overrides any source attribute on the same property. The result still passes through type coercion and is cached after the first read — `unset( $book->citation )` or `$book->refresh()` forces a recompute.

```php
<?php

use Wpify\Model\Attributes\Meta;
use Wpify\Model\Post;

class Book extends Post {
	#[Meta( meta_key: 'isbn' )]
	public string $isbn = '';

	public string $citation = '';

	public function get_citation(): string {
		return sprintf( '%s (ISBN %s)', $this->title, $this->isbn );
	}
}
```

Reading the property looks exactly like reading a stored one.

```php
$book = $books->get( 42 );
echo $book->citation; // result: Dune (ISBN 9780441172719)
```

The built-in `Post` model uses this pattern for `$permalink` (`get_permalink()`), `$featured_image_id` (`get_featured_image_id()`), and `$rendered_excerpt`.

> [!NOTE]
> A computed property with no source attribute and no `persist_{prop}()` hook is never written by `save()` — it exists only in memory.

## Normalizing writes with `set_{prop}( $value )`

Define `set_{prop}( $value )` to normalize a value on assignment; `__set` calls your method *instead of* the default assignment, so the method must store the value itself. Store it through array access — `$this['isbn'] = ...` — which writes directly into the property cache.

```php
<?php

use Wpify\Model\Attributes\Meta;
use Wpify\Model\Post;

class Book extends Post {
	#[Meta( meta_key: 'isbn' )]
	public string $isbn = '';

	public function set_isbn( mixed $value ): void {
		$this['isbn'] = preg_replace( '/[^0-9X]/', '', strtoupper( (string) $value ) );
	}
}
```

The hook runs on every assignment — including the ones `Repository::create()` makes while hydrating `$data`.

```php
$book = $books->create( array( 'title' => 'Dune' ) );
$book->isbn = '978-0-441-17271-9';
echo $book->isbn; // result: 9780441172719
```

Nothing touches the database here; the ISBN is written as `isbn` meta when `$books->save( $book )` runs `wp_insert_post()` with `meta_input`.

> [!WARNING]
> Never assign `$this->isbn = ...` inside `set_isbn()` — that re-enters `__set`, which calls `set_isbn()` again, and the infinite recursion crashes PHP. Always store via `$this['isbn'] = ...`.

> [!NOTE]
> A `set_{prop}()` hook bypasses automatic type coercion, so store an already-correct type. On model families where meta writes through immediately on assignment (Site, WooCommerce), the write-through receives the original raw value, not what your hook stored.

## Custom persistence with `persist_{prop}( $value )`

Define `persist_{prop}( $value )` to take full responsibility for writing a property during `save()`: the repository calls your hook with the current value and does *not* put the value into the post data or meta buckets — even when the property carries a `#[Meta]` or `#[SourceObject]` attribute. For term assignments the [relation attributes](relations.md) are usually the better tool; `persist_*` hooks shine for storage the library has no attribute for.

```php
<?php

use Wpify\Model\Post;

class Book extends Post {
	public array $genre_slugs = array();

	public function get_genre_slugs(): array {
		return wp_get_object_terms( $this->id, 'genre', array( 'fields' => 'slugs' ) );
	}

	public function persist_genre_slugs( array $genre_slugs ): void {
		wp_set_object_terms( $this->id, $genre_slugs, 'genre' );
	}
}
```

Saving an existing book fires the hook as part of collecting the writable properties.

```php
$book = $books->get( 42 );
$book->genre_slugs = array( 'sci-fi', 'classics' );
$books->save( $book ); // result: Book model — genres assigned, post row updated
```

At the WordPress layer, `save()` first collects the writable properties (your hook runs `wp_set_object_terms()` here), then calls `wp_update_post()` with the remaining data and meta. The built-in `Post` model uses this pattern for `$featured_image_id` (`persist_featured_image_id()` → `set_post_thumbnail()`).

> [!WARNING]
> On a brand-new model, `persist_*` hooks fire *before* `wp_insert_post()` — `$this->id` is still `0`, so hooks that need the post row (like the one above, or the built-in featured-image hook) silently do nothing. Workaround: save once to get an ID, set the property, save again. See [Custom post types](custom-post-types.md).

> [!NOTE]
> Properties marked `#[ReadOnlyProperty]` are skipped before the hook check, so a `persist_*` hook on a read-only property never runs.

## Aliasing a property with `#[AliasOf]`

`#[AliasOf]` makes a property a read-through alias of another property on the same model — useful for renaming a property while keeping the old name working.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$source_key` | `string` | — | Name of the property the alias reads from. |

```php
<?php

use Wpify\Model\Attributes\AliasOf;
use Wpify\Model\Post;

class Book extends Post {
	#[AliasOf( 'title' )]
	public string $name = '';
}
```

Reading the alias resolves the original property.

```php
$book = $books->get( 42 );
echo $book->name; // result: Dune
```

The built-in `Menu` model uses this for its deprecated `$items` alias of `$children`.

> [!NOTE]
> Aliasing is read-through only. Writing to the alias sets only the alias's own cached value — the original property is untouched — and the alias caches its own copy on the first read, so later changes to the original are invisible until `refresh()` or `unset()`. Aliases are never persisted by `save()`.

## Read-only properties with `#[ReadOnlyProperty]`

`#[ReadOnlyProperty]` is a marker attribute with no parameters and two effects: assigning to the property throws `ReadOnlyPropertyException`, and `save()` skips the property entirely. Stack it above a source attribute to expose a value without letting callers change it.

```php
<?php

use Wpify\Model\Attributes\Meta;
use Wpify\Model\Attributes\ReadOnlyProperty;
use Wpify\Model\Post;

class Book extends Post {
	#[ReadOnlyProperty]
	#[Meta( meta_key: '_legacy_sku' )]
	public string $legacy_sku = '';
}
```

Assigning after a read throws.

```php
$book = $books->get( 42 );
echo $book->legacy_sku;        // result: BK-0042
$book->legacy_sku = 'BK-9999'; // result: throws ReadOnlyPropertyException
```

The built-in models mark props like `Post::$comment_count`, `Post::$author`, and `Order::$line_items` this way.

> [!NOTE]
> Any **non-empty** cached value arms the guard — whether it got there from a read or from a prior successful assignment. While the cache is empty (`''`, `0`, `false`, `null`, `[]`), assignment succeeds; once a read or a first write caches a non-empty value, the next assignment throws. Array access (`$book['legacy_sku'] = ...`) bypasses the check entirely; see the warning below. Read-only properties are safe from accidental persistence either way: `save()` never writes them.

## WooCommerce getter/setter properties with `#[AccessorObject]`

> [!IMPORTANT]
> Requires WooCommerce in practice. `#[AccessorObject]` calls getter/setter methods on the model's [source object](../concepts/architecture.md), so it needs a source with WC-style `get_*()`/`set_*()` methods — every shipped use targets WooCommerce CRUD objects (`WC_Product`, `WC_Abstract_Order`, `WC_Order_Item*`). On a plain `WP_Post` or `WP_Term` source it silently resolves to `null`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$key` | `?string` | `null` | Overrides the property name when building method names (`get_{key}` / `set_{key}`). |
| `$getter` | `string` | `''` | Exact getter method name; overrides the naming convention. |
| `$setter` | `string` | `''` | Exact setter method name; overrides the naming convention. |

Reads call `$getter` if given, else `get_{key}()`, else a method named exactly `{key}()`; writes fire **immediately on assignment**, mutating the in-memory WC object — missing methods fail silently with `null`. The built-in `Product` model (source object: `WC_Product`) maps its properties this way — bare `#[AccessorObject]` follows the naming convention, `key:` overrides it:

| Property | Attribute | WC methods |
|---|---|---|
| `Product::$name` | `#[AccessorObject]` | `WC_Product::get_name()` / `set_name()` |
| `Product::$is_featured` | `#[AccessorObject( key: 'featured' )]` | `WC_Product::get_featured()` / `set_featured()` |

Nothing reaches the database until the repository's `save()` calls the WC object's own `save()`.

```php
use Wpify\Model\Product;

$products = $manager->get_model_repository( Product::class );
$product  = $products->get( 123 );
$product->name = 'Signed edition'; // WC_Product::set_name(), in memory only
$products->save( $product );       // result: Product model — WC_Product::save() wrote the change
```

See the [WooCommerce guide](woocommerce.md) for the full Product and Order workflow, including the create-then-save trap.

## Serializing with `to_array()`

`to_array()` converts a model to a plain `[ prop => value ]` array — pass an allow-list to control cost, and a `$recursive` list to convert related models too.

| Argument | Type | Default | Description |
|---|---|---|---|
| `$props` | `array` | `array()` | Property names to include. Empty means **every** declared property. |
| `$recursive` | `array` | `array()` | Properties whose model values (or arrays of models) are converted to arrays as well. |

An allow-list resolves only what you ask for.

```php
$book = $books->get( 42 );
$data = $book->to_array( array( 'id', 'title', 'isbn' ) );
// result: [ 'id' => 42, 'title' => 'Dune', 'isbn' => '9780441172719' ]
```

Model-valued properties stay model objects unless listed in `$recursive`, which converts them with their own `to_array()`.

```php
$data = $book->to_array( array( 'title', 'author' ), array( 'author' ) );
// result: [ 'title' => 'Dune', 'author' => [ 'id' => 1, 'display_name' => 'admin', ... ] ]
```

> [!NOTE]
> Calling `to_array()` with no `$props` resolves **every** declared property, including relations — on a `Post` subclass that means author, parent, children, categories, and tags queries in one call. Use the allow-list for cheap serialization.

## Array access and iteration

Every model implements `ArrayAccess` and `IteratorAggregate`, so bracket syntax and `foreach` work — but each operation has different semantics than the arrow syntax.

| Operation | Behavior |
|---|---|
| `$book['title']` | Lazy read like `$book->title`, but unknown keys return `null` instead of throwing `PropertyNotDefinedException`. |
| `$book['title'] = $value` | Writes the raw value straight into the property cache — see the warning below. |
| `isset( $book['title'] )` / `isset( $book->title )` | `true` when the property is declared — not whether it currently holds a value. |
| `unset( $book['title'] )` / `unset( $book->title )` | Clears the cached value only; the next read re-resolves from the source. |
| `foreach ( $book as $prop => $value )` | Iterates `to_array()` — fully resolves every property first. |

Unsetting is the per-property version of `refresh()` — handy after something outside the model changed the data.

```php
update_post_meta( $book->id, 'isbn', '9780593099322' );
unset( $book->isbn );
echo $book->isbn; // result: 9780593099322 — re-read via get_post_meta()
```

> [!WARNING]
> `$book['title'] = $value` bypasses everything: the read-only check, `set_{prop}()` hooks, type coercion, and the immediate meta/accessor write-through on Site and WooCommerce models. It is the intended escape hatch *inside* `set_{prop}()` hooks — avoid it everywhere else, or you can cache a wrongly-typed value or silently skip a write the model family expects.

## Related

- [Meta fields](meta-fields.md) — everything about `#[Meta]` storage and keys
- [Custom post types](custom-post-types.md) — the full `Book` model and repository walkthrough
- [Relations](relations.md) — relation attributes for linked models
- [WooCommerce](woocommerce.md) — Product and Order models in depth
- [Property resolution](../concepts/property-resolution.md) — the exact `__get`/`__set` pipeline
- [Persistence](../concepts/persistence.md) — what `save()` does per model family
- [Model reference](../reference/model.md) — the full `Model` API
- [Attributes reference](../reference/attributes.md) — all 17 attributes at a glance
