# Working with meta fields

After this page you can map WordPress metadata onto typed model properties with the `#[Meta]` source attribute — and you'll know exactly when each model family writes that meta to the database.

**Prerequisites:** [Installation](../getting-started/installation.md), [Custom post types](custom-post-types.md), [Property resolution](../concepts/property-resolution.md)

## Declaring a meta property

`#[Meta]` is a source attribute: put it on a public model property and the repository resolves the value from the model's meta storage on first access. With no arguments, the meta key defaults to the property name.

```php
<?php

use Wpify\Model\Attributes\Meta;
use Wpify\Model\Post;

class Book extends Post {
	/**
	 * Read from and written to post meta under the key 'isbn'
	 * (the property name).
	 */
	#[Meta]
	public string $isbn = '';
}
```

The model needs a repository that maps to it — the same `BookRepository` built step by step in the [custom post types guide](custom-post-types.md).

```php
<?php

use Wpify\Model\PostRepository;

class BookRepository extends PostRepository {
	public function model(): string {
		return Book::class;
	}

	public function post_types(): array {
		return array( 'book' );
	}
}
```

Register the repository with the Manager and read the property like any other.

```php
use Wpify\Model\Manager;

$manager = new Manager( new BookRepository() );
$books   = $manager->get_model_repository( Book::class );

$book = $books->get( 42 );
echo $book->isbn; // result: '978-80-257-2478-8'
```

On first access the repository calls `get_post_meta( 42, 'isbn', true )` and caches the result on the model; later reads never hit the database until you call `refresh()` or `unset( $book->isbn )`.

Assigning a new value only caches it on the model — for post models nothing is written until the repository saves.

```php
$book->isbn = '978-80-257-0000-0'; // cached in memory only
$books->save( $book );             // result: meta row updated in wp_postmeta
```

`save()` collects all `#[Meta]` values into the `meta_input` argument of `wp_update_post()` (or `wp_insert_post()` for a new model), so the post fields and its meta are written in one call.

## Choosing the meta key

Pass the meta key as the first constructor argument — positionally or as the named argument `meta_key:` — whenever the stored key differs from the property name, for example the WordPress convention of prefixing hidden meta with `_`.

```php
use Wpify\Model\Attributes\Meta;

#[Meta( '_price' )]           // positional
public float $price = 0.0;

#[Meta( meta_key: '_stock' )] // named argument
public int $stock = 0;
```

> [!WARNING]
> With no explicit key, **renaming the property changes the meta key**: a refactor from `$isbn` to `$isbn_13` makes the model read and write `isbn_13` meta, and every value stored under `isbn` appears lost. Always pin `meta_key:` on production models so property names can change without touching stored data.

### Parameters

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$meta_key` | `?string` | `null` | Meta key to read and write. When `null`, the property name is used. |
| `$single` | `bool` | `true` | Passed to the underlying `get_*_meta()` call. `false` returns every stored value for the key as an array. |

## Typed properties and coercion

Meta always comes out of the database loosely typed — numeric strings, `'true'`/`'false'`, serialized arrays. Every resolved value passes through the repository's `maybe_convert_to_type()`, so the property's declared PHP type decides what you get; the full flow is on the [property resolution](../concepts/property-resolution.md) page.

| Declared type | Stored meta value | Property value |
|---|---|---|
| `int` | `'42'` | `42` |
| `float` | `'249.90'` | `249.9` |
| `bool` | `'true'` / `'false'` | `true` / `false` |
| `array` | serialized array (WP meta rules) | the array — WordPress unserializes before the model sees it |
| `array` | JSON string | decoded array |
| `array` | any non-JSON string | `null`, so the property falls back to its declared default |
| `object` | JSON string | decoded `stdClass` |

Array and object values are serialized by WordPress itself: `meta_input` and the `update_*_meta()` functions run them through `maybe_serialize()` on write and unserialize on read, so arrays round-trip with no work on your side. The JSON branch only applies when the value reaches the model as a plain string — for example JSON stored by another plugin.

```php
// On the Book model:
#[Meta( meta_key: '_book_formats' )]
public array $formats = array();
```

Assign a PHP array and save — WordPress serializes it into a single meta row:

```php
$book->formats = array( 'hardcover', 'ebook' );
$books->save( $book );      // one serialized meta row in wp_postmeta
print_r( $book->formats );  // result: Array ( [0] => hardcover [1] => ebook )
```

> [!NOTE]
> A non-JSON string in an `array`-typed property decodes to `null` and silently falls back to the property default. If a meta prop that "definitely has a value" reads as an empty array, check what is actually stored under that key.

> [!NOTE]
> `UserRepository::save()` stores boolean user meta as the strings `'true'` / `'false'`; the coercion table above converts them back to `bool` on read, so boolean user meta props round-trip transparently.

## Single vs multiple values

By default `single: true` returns one value. Set `single: false` to read **all** rows stored under the key as an array — and type the property `array`.

```php
use Wpify\Model\Attributes\Meta;
use Wpify\Model\Attributes\ReadOnlyProperty;

#[ReadOnlyProperty]
#[Meta( meta_key: 'edition_year', single: false )]
public array $edition_years = array();

// result: [ '1998', '2004', '2011' ] — one entry per meta row
```

> [!WARNING]
> Treat `single: false` properties as read-only. On save, the repository collects **one value per meta key** and writes it through a single update call — and WordPress's `update_metadata()` overwrites **every** existing row for that key with the same value, so each row ends up holding the whole serialized array and the per-row values are gone. Stack `#[ReadOnlyProperty]` on the property (as above) to exclude it from persistence, or write the rows yourself with a `persist_*` method (see [below](#custom-storage-with-persist_-methods)).

## When meta is written

`#[Meta]` dispatches on the model's base class, and each family both reads through a different WordPress function and persists at a different moment.

> [!IMPORTANT]
> The Product/Order/OrderItem rows require WooCommerce, and the Site row requires multisite with site-meta support (`is_site_meta_supported()`). See the [WooCommerce](woocommerce.md) and [multisite](multisite.md) guides.

| Model family | Read via | Write happens | WP write call |
|---|---|---|---|
| `Post`, `Page`, `Attachment` (and subclasses) | `get_post_meta()` | Deferred until repository `save()` | `meta_input` on `wp_insert_post()` / `wp_update_post()` |
| `Term`, `Category`, `PostTag` (and subclasses) | `get_term_meta()` | Deferred until repository `save()` | `update_term_meta()` after `wp_insert_term()` / `wp_update_term()` |
| `User` | `get_user_meta()` | Deferred until repository `save()` | `meta_input` on `wp_insert_user()` / `wp_update_user()` |
| `Comment` | `get_comment_meta()` | Deferred until repository `save()` | `comment_meta` on `wp_insert_comment()` / `wp_update_comment()` |
| `Site` | `get_site_meta()` | **Immediately on assignment** (and again on `save()`) | `update_site_meta()` |
| `Product`, `Order`, `OrderItem` | `$model->source()->get_meta()` | On assignment, in memory only | The WC object's own `save()`, called by the repository's `save()` |
| Any other model (custom table models included) | — (resolves `null` → property default) | Never | — |

> [!NOTE]
> `Site` is the odd one out: assigning to a site meta prop calls `update_site_meta()` right away, before any `save()`. Every other WordPress family defers to the repository, so an abandoned model changes nothing.

> [!NOTE]
> Models outside the dispatch — custom table models, for example — silently read the property default, and their `#[Meta]` values are never written. Use [`#[Column]`](../reference/attributes.md) for custom table storage instead.

> [!WARNING]
> On a WooCommerce model with no source object attached (a fresh `create()` result), reading or assigning a `#[Meta]` prop is a PHP fatal — reading fails with `Call to a member function get_meta() on null`, assigning with `Call to a member function update_meta_data() on null`. Attach the source first, e.g. `$product->source( new \WC_Product_Simple() )`; the [WooCommerce guide](woocommerce.md) shows the full creation flow.

## Meta before the model has an ID

A model returned by `create()` has `id === 0`, and `get_post_meta( 0, … )` returns nothing — so unsaved models read meta props as their declared defaults. Values you assign before the first save are cached on the model and written together with the insert.

```php
$book = $books->create( array( 'title' => 'Vieweghova čítanka' ) );
echo $book->isbn;                   // result: '' (no ID yet — the declared default)

$book->isbn = '978-80-257-2478-8';  // cached on the model
$book = $books->save( $book );      // result: post inserted, meta written via meta_input
```

The insert path is safe because the meta travels inside the `wp_insert_post()` call itself — no ID is needed at assignment time.

## Custom storage with `persist_*` methods

When neither `SourceObject` nor `Meta` semantics fit, define a `persist_{prop}( $value )` method on the model: during `save()` the repository calls it instead of collecting the property into the data or meta buckets, so you control the storage completely. The WordPress-family repositories (Post, Term, User, Comment, Site) and the WooCommerce repositories honor `persist_*`; `CustomTableRepository` does not — it saves `#[Column]` properties only, so a `persist_*` method on a custom table model is never called. Pair it with a `get_{prop}()` accessor for reads — see [model properties](model-properties.md).

This resolves the multi-value limitation from above: persist each array entry as its own meta row.

```php
<?php

use Wpify\Model\Attributes\Meta;
use Wpify\Model\Post;

class Book extends Post {
	#[Meta( meta_key: 'edition_year', single: false )]
	public array $edition_years = array();

	public function persist_edition_years( array $years ): void {
		delete_post_meta( $this->id, 'edition_year' );

		foreach ( $years as $year ) {
			add_post_meta( $this->id, 'edition_year', $year );
		}
	}
}
```

On save, the repository calls `persist_edition_years()` instead of adding the property to `meta_input`:

```php
$book->edition_years = array( 1998, 2004, 2011 );
$books->save( $book ); // result: three separate edition_year rows in wp_postmeta
```

> [!WARNING]
> `persist_*` methods run **before** `wp_insert_post()`, so on a brand-new model `$this->id` is still `0` and any write keyed by the ID is silently lost — the same ordering trap as the featured image on first save (see [custom post types](custom-post-types.md)). Workaround: save the model once to get an ID, then set the property and save again.

## Related

- [Custom post types](custom-post-types.md) — the `Book` model and `BookRepository` used on this page
- [Custom taxonomies](custom-taxonomies.md) — term meta in context
- [Model properties](model-properties.md) — `get_*` / `set_*` / `persist_*` accessors, `#[ReadOnlyProperty]`, defaults
- [Persistence](../concepts/persistence.md) — what `save()` does step by step, per family
- [Property resolution](../concepts/property-resolution.md) — the full lazy `__get` flow and coercion rules
- [Attributes reference](../reference/attributes.md) — every attribute, including the full `#[Meta]` entry
- [Troubleshooting](troubleshooting.md) — "my meta prop is always empty" and friends
