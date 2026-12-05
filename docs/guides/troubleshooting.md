# Troubleshooting

Map any wpify/model error message — or "silently wrong" symptom — to its cause and fix.

**Prerequisites:** [Installation](../getting-started/installation.md), [Architecture](../concepts/architecture.md)

All library exceptions live in `Wpify\Model\Exceptions` and extend `ModelException`, so `catch ( ModelException $e )` catches everything the library throws. PHP fatal errors ("Call to undefined function …") are not library exceptions and cannot be caught this way — they mean a WordPress feature the code relies on is missing.

## Error and symptom lookup

| Error or symptom | Likely cause | Details |
| --- | --- | --- |
| ``Repository for model `Book` not found.`` | No repository registered for that exact model class | [`RepositoryNotFoundException`](#repositorynotfoundexception) |
| `Unable to find repository for Book:author` | Relation property has no class type | [`RepositoryNotFoundException`](#repositorynotfoundexception) |
| `Repository not initialized, use Wpify\Model\Manager->register_repository( … )` | Repository was never registered with the Manager | [`RepositoryNotInitialized`](#repositorynotinitialized) |
| `Property isbn in model Book is not defined` | Typo, or the property is not declared on the model | [`PropertyNotDefinedException`](#propertynotdefinedexception) |
| `Cannot set readonly property permalink` | Writing a `#[ReadOnlyProperty]` prop after it was read | [`ReadOnlyPropertyException`](#readonlypropertyexception) |
| `CouldNotSaveModelException` with a WordPress message | The underlying WP write function failed | [`CouldNotSaveModelException`](#couldnotsavemodelexception) |
| `Cannot create an item with no post types.` | Custom repository's `post_types()` does not return exactly one type | [`CouldNotSaveModelException`](#couldnotsavemodelexception) |
| PHP fatal: `Call to undefined function wc_get_product()` | WooCommerce model used without WooCommerce active | [Call to undefined function wc_get_product()](#call-to-undefined-function-wc_get_product) |
| PHP fatal: `Call to undefined function get_site()` | Site model used on a single-site install | [Call to undefined function get_site()](#call-to-undefined-function-get_site) |
| A `#[Meta]` property is always empty or its default | Unsaved model, wrong meta key, or stale cache | [A meta property is always empty](#a-meta-property-is-always-empty) |
| Featured image vanished after saving a new post | Thumbnail persisted before `wp_insert_post()` ran | [The featured image disappeared on first save](#the-featured-image-disappeared-on-first-save) |
| Term `get( 0 )` returned a model, not `null` | `get_term( 0 )` returns a truthy `WP_Error` | [A term lookup returned a model instead of null](#a-term-lookup-returned-a-model-instead-of-null) |
| Custom table save created a second row | `save()` INSERTs any model without a source row attached, regardless of primary key | [A custom table save inserted a duplicate row](#a-custom-table-save-inserted-a-duplicate-row) |

## `RepositoryNotFoundException`

**Message:** ``Repository for model `Book` not found.``

The Manager maps model classes to repositories by exact class name — there is no inheritance walking. Even though `Book extends Post` and `PostRepository` is registered by default, `Book` still needs its own repository whose `model()` returns `Book::class`.

```php
use Wpify\Model\Manager;

$manager = new Manager( new BookRepository() );
// or after construction:
$manager->register_repository( new BookRepository() );
```

A second common cause is mixing up the Manager's two getters: `get_repository()` takes a **repository** class, `get_model_repository()` takes a **model** class.

```php
$books = $manager->get_repository( BookRepository::class );   // repository class
$books = $manager->get_model_repository( Book::class );       // model class
// result: both return the same BookRepository instance
```

> [!NOTE]
> `get_repository()` itself never checks registration — it blindly instantiates whatever class name you pass. Passing a model class by mistake therefore goes one of two ways: with no `BookRepository` registered, `get_repository( Book::class )` throws `RepositoryNotFoundException` anyway, because the `Book` constructor looks up its own repository; with `BookRepository` registered, it hands you a `Book` model instead of a repository and the failure surfaces later, somewhere confusing.

**Message:** `Unable to find repository for Book:author`

This variant comes from `#[ManyToOneRelation]`, which picks the target repository from the property's **declared class type**. An untyped (or scalar-typed) relation property has no class to look up, so reading it throws. Declare the property with the related model class.

```php
use Wpify\Model\Attributes\ManyToOneRelation;
use Wpify\Model\User;

#[ManyToOneRelation( 'author_id' )]
public ?User $author = null;   // the ?User type routes resolution through UserRepository
```

## `RepositoryNotInitialized`

**Message:** `Repository not initialized, use Wpify\Model\Manager->register_repository( BookRepository ) to initialize or add.`

A repository only receives its Manager when it is registered. A repository you constructed with `new` and used directly — without passing it to the Manager constructor or `register_repository()` — throws this the moment it needs the Manager (which is almost every method). Query methods can mask the problem: `find_all()` only needs the Manager while hydrating result rows, so on an install with no matching posts it returns `array()` silently.

```php
$books = new BookRepository();
$books->create();   // result: RepositoryNotInitialized — never registered
```

The fix is always the same: register the repository before use, then fetch it from the Manager.

```php
$manager->register_repository( new BookRepository() );
$books = $manager->get_repository( BookRepository::class );
$books->find_all();   // result: Book[] — runs WP_Query over post_type 'book'
```

> [!NOTE]
> Calling `get_repository()` with a repository class that was **never registered** does not fail immediately: the Manager instantiates and caches the class, but never injects itself into it. The broken instance then throws `RepositoryNotInitialized` on first real use. Registration via constructor arguments or `register_repository()` is the only safe path — see [the Manager reference](../reference/manager.md).

## `PropertyNotDefinedException`

**Message:** `Property isbn in model Book is not defined`

Models expose exactly the properties declared on the class — reading anything else throws. The usual causes are a typo (`$book->isbnn`) or a property you meant to add but never declared as a typed public property.

```php
use Wpify\Model\Attributes\Meta;

// Declare the property on the model to make it readable:
#[Meta( meta_key: 'isbn' )]
public string $isbn = '';
```

> [!NOTE]
> Only the first read of an undeclared, never-written property throws. Writing an undeclared property emits PHP "Undefined array key" warnings but still silently caches the value — subsequent reads return it without an exception, yet it is never persisted. Array-style reads return `null` silently: `$book['isbnn']` is `null`, no exception. See [property resolution](../concepts/property-resolution.md) for the full `__get`/`__set` flow.

## `ReadOnlyPropertyException`

**Message:** `Cannot set readonly property permalink`

You assigned a `#[ReadOnlyProperty]` prop (such as `Post::$permalink`, `$author`, or the date fields) after it already held a resolved, non-empty value. Read-only props are never persisted anyway — write the underlying writable property instead.

```php
$book->slug = 'dune-1965';       // writable source of the permalink
$books->save( $book );           // wp_update_post() writes post_name
echo $book->permalink;           // result: https://example.com/book/dune-1965/
```

> [!NOTE]
> The guard only arms after a non-empty value is cached: an unread (or empty) read-only prop accepts assignment without error, and array-style writes (`$book['permalink'] = …`) bypass the check entirely by writing straight into the cache. Neither path persists anything.

## `CouldNotSaveModelException`

Every repository throws this when the underlying WordPress write function (`wp_insert_post`, `wp_insert_term`, `wp_insert_user`, …) returns a `WP_Error` or `false`. The exception message is WordPress's own error message; for term and site saves the original `WP_Error` object is also attached and available via `get_wp_error()` (it is `null` for post, user, comment, and WooCommerce saves).

```php
use Wpify\Model\Exceptions\CouldNotSaveModelException;

try {
	$genres->save( $genre );
} catch ( CouldNotSaveModelException $e ) {
	error_log( $e->getMessage() );      // e.g. "A term with the name provided already exists…"
	$wp_error = $e->get_wp_error();     // WP_Error for term/site saves, null for other families
}
```

Two special messages come from `PostRepository::create()`, not from saving: `Cannot create an item with no post types.` and `Cannot create an item with multiple post types.` Both mean your custom repository's `post_types()` override does not return an array with exactly one post type — a missing `return` statement is the classic cause. See [Custom post types](./custom-post-types.md).

```php
<?php

use Wpify\Model\PostRepository;

class BookRepository extends PostRepository {
	public function post_types(): array {
		return array( 'book' );   // must RETURN exactly one post type
	}
}
```

What each family's `save()` actually calls at the WordPress layer is covered in [Persistence](../concepts/persistence.md).

## Call to undefined function wc_get_product()

> [!IMPORTANT]
> Requires WooCommerce. `Product`, `ProductCat`, `Order`, and `OrderItem*` models only work with WooCommerce active.

The Manager registers the WooCommerce repositories unconditionally and registration itself is harmless — but the first real call (`get()`, `find()`, `save()`) reaches `wc_get_product()` / `wc_get_orders()` and dies with a PHP fatal `Error`, not a catchable library exception. Guard WooCommerce-dependent code yourself.

```php
use Wpify\Model\ProductRepository;

if ( class_exists( 'WooCommerce' ) ) {
	$product = $manager->get_repository( ProductRepository::class )->get( 123 );
}
```

See the [WooCommerce guide](./woocommerce.md) for the full list of WooCommerce-only classes.

## Call to undefined function get_site()

> [!IMPORTANT]
> Requires multisite. `Site` and `SiteRepository` only work on a multisite network.

WordPress loads `get_site()`, `get_sites()`, `wp_insert_site()`, and the rest of the sites API only when `is_multisite()` is true, so every `SiteRepository` method that touches the database (`get()`, `find*()`, `save()`, `delete()`) is a PHP fatal error on a single-site install. Only `model()`, `create()`, and registration are safe there — guard everything else.

```php
use Wpify\Model\SiteRepository;

if ( is_multisite() ) {
	$site = $manager->get_repository( SiteRepository::class )->get( get_main_site_id() );
}
```

See the [Multisite guide](./multisite.md) for what works where.

## A meta property is always empty

A `#[Meta]` prop that keeps returning `''`, `0`, or its declared default usually has one of three causes. First: **the model has no ID yet.** Meta reads call `get_post_meta( $model->id, … )`, and an unsaved model has `id === 0`, so there is no meta row to find. (A value you assigned on the instance yourself reads back from the model's in-memory cache immediately — but it is not persisted, and no other instance sees it, until `save()`.)

```php
$book = $books->create( array( 'title' => 'Dune' ) );
echo $book->isbn;                // result: '' — get_post_meta( 0, 'isbn' ), no row to find
$book->isbn = '978-0441172719';
$book = $books->save( $book );   // wp_insert_post() writes the meta via meta_input
echo $book->isbn;                // result: 978-0441172719
```

Second: **the meta key does not match.** `#[Meta]` defaults its key to the property name, so renaming the property silently reads from (and writes to) a different key and the stored data appears lost.

> [!WARNING]
> Always pin the key with `meta_key:` on production models — `#[Meta( meta_key: '_book_isbn' )]` keeps reading `_book_isbn` no matter what the property is later renamed to. See [Meta fields](./meta-fields.md).

Third: **the value is cached.** Props resolve once and are memoized; if the meta row changed behind the model's back, drop the cache to re-read it.

```php
unset( $book->isbn );    // clears the cached value only
echo $book->isbn;        // result: re-read via get_post_meta()
```

## The featured image disappeared on first save

> [!WARNING]
> Setting `featured_image_id` on a **new** post-family model is silently lost on the first save. `save()` collects props — which runs `persist_featured_image_id()` → `set_post_thumbnail( 0, … )` — *before* `wp_insert_post()` assigns a real ID, so the thumbnail call targets post `0` and does nothing. Updates of existing posts are unaffected.

The workaround is to save twice: insert first so the model gets an ID, then set the featured image and save again.

```php
$book = $books->create( array( 'title' => 'Dune' ) );
$book = $books->save( $book );        // 1) wp_insert_post() — $book->id is now real
$book->featured_image_id = 42;
$book = $books->save( $book );        // 2) set_post_thumbnail( $book->id, 42 ) now sticks
```

## A term lookup returned a model instead of null

`TermRepository::get( 0 )` (or any empty numeric ID) does not return `null`: WordPress's `get_term( 0 )` returns a `WP_Error`, which is truthy, so the repository wraps it as the model's source and hands you a `Term` whose props all resolve to defaults with `id === 0`. Guard IDs before the lookup, and check `id` after it.

```php
$genre = $genre_id > 0 ? $genres->get( $genre_id ) : null;
if ( $genre && $genre->id > 0 ) {
	echo $genre->name;   // result: a real term
}
```

> [!WARNING]
> Reading `permalink` on such a model is a fatal `TypeError`: `get_term_link()` returns a `WP_Error` for a nonexistent term, which cannot be coerced to the declared `string`. Check `id > 0` before touching `permalink`. More term gotchas: [Term models](../reference/models/term.md).

## A custom table save inserted a duplicate row

`CustomTableRepository::save()` decides between `$wpdb->insert()` and `$wpdb->update()` by whether the model has a **source row attached** — not by its primary key value. A model built by hand always INSERTs: with the primary key left at its default `0`, auto-increment silently assigns a new id and a duplicate row appears. (Setting an existing primary key by hand does not sneak in an update either — the key is merged into the INSERT, which then collides with the existing row and throws `SqlException`, e.g. `Duplicate entry '42' for key 'PRIMARY'`.)

```php
// WRONG: hand-built model, no source row — save() INSERTs a brand-new row.
$loan = $loans->create( array( 'returned_at' => current_time( 'mysql' ) ) );   // meant to update loan 42
$loans->save( $loan );   // INSERT INTO wp_book_loans … — a second row appears
```

To update an existing row, fetch the model through the repository first — `get()` and `find()` attach the source row, so `save()` updates.

```php
$loan = $loans->get( 42 );      // has a source row attached
$loan->returned_at = current_time( 'mysql' );
$loans->save( $loan );          // result: UPDATE wp_book_loans SET … WHERE id = 42
```

The full insert/update semantics and query syntax are in the [Custom tables guide](./custom-tables.md) and the [CustomTableRepository reference](../reference/custom-table-repository.md).

## Related

- [Quickstart](../getting-started/quickstart.md) — the happy path these errors deviate from
- [Property resolution](../concepts/property-resolution.md) — how `__get`/`__set`, caching, and coercion actually work
- [Persistence](../concepts/persistence.md) — what `save()` does per model family
- [Manager reference](../reference/manager.md) — registration and the two repository getters
- [Model reference](../reference/model.md) — the exceptions each model method can throw
- [Repository reference](../reference/repository.md) — the shared repository contract
- [Meta fields](./meta-fields.md) · [Custom post types](./custom-post-types.md) · [Custom tables](./custom-tables.md) · [WooCommerce](./woocommerce.md) · [Multisite](./multisite.md)

## Transaction errors

- **Migrate custom tables before starting a transaction.** A participating table needs schema preparation. Call its `migrate()` before the outer transaction starts.
- **Could not migrate a transaction repository.** Schema preparation failed; inspect the database error before retrying.
- **Transactions require a mysqli-backed wpdb connection.** The helper supports WordPress's mysqli connection, not alternative database adapters.
- **Transaction statement failed: …** Begin, savepoint, commit or rollback failed. Inspect the database message and reconcile uncertain commits before retrying.
- **Transaction was lost or the database connection changed.** The callback changed transaction state, the server aborted it or the connection was replaced. Do not treat the callback as committed.
- **The database connection changed during a transaction statement.** A reconnect interrupted transaction control. Reconcile the outcome before retrying.
- **Transaction rollback failed: …** Rollback could not complete; `getPrevious()` retains the original failure. The connection must be treated as requiring recovery.

See [transactions](../reference/transactions.md) for supported operations and side-effect limits.
