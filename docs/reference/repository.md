# Repository

You'd land here to look up the shared contract that every repository — built-in or custom — is built on. `Wpify\Model\Repository` is the abstract base class: it provides the Manager wiring, the model factory (`create()`), the property-resolution pipeline behind every lazy property read, and the save-time prop collector for repository authors. Concrete storage (`get`, `save`, `delete`, `find`…) lives in the subclasses, so this page documents the shared surface once and each family page documents only its deltas.

The one rule to keep in mind: **models hold the data, repositories talk to WordPress, the Manager wires them together.**

## What lives where

The base class implements the plumbing; the storage methods required by `Wpify\Model\Interfaces\RepositoryInterface` are left entirely to subclasses.

| Method | Implemented in base class | Purpose |
|---|---|---|
| `model()` | No — abstract, you implement it | FQCN of the model this repository manages |
| `manager()` | Yes | Gets/sets the Manager |
| `create()` | Yes | Builds an unsaved, in-memory model from an array |
| `resolve_property()` | Yes | The lazy `__get` pipeline |
| `maybe_convert_to_type()` | Yes | Type coercion for reads and writes |
| `collect_persistable_props()` | Yes (protected) | Save-time prop collector for repository authors |
| `get()`, `save()`, `delete()`, `find()`, `find_by_ids()`, `find_all()` | No — subclass must implement | Storage — see [The storage surface](#the-storage-surface) |

> [!NOTE]
> The base class does not re-declare the six storage methods as `abstract`. A repository that extends `Repository` directly and forgets one fails at class-load time with a PHP "must implement interface method" fatal — not with a library exception.

## Base class methods

#### `abstract public function model(): string`

Returns the fully qualified class name of the model this repository manages. The Manager uses it as the registry key that maps a model class to its repository, and `create()` uses it as the class to instantiate.

```php
use Wpify\Model\Manager;
use Wpify\Model\PostRepository;

$manager = new Manager();
$posts   = $manager->get_repository( PostRepository::class );

echo $posts->model(); // result: Wpify\Model\Post
```

#### `public function manager( ?Manager $manager = null ): Manager`

Combined getter/setter for the Manager. `Manager::register_repository()` calls it to inject itself; after that, the repository (and every model it produces) resolves related repositories through it.

```php
use Wpify\Model\Manager;
use Wpify\Model\PostRepository;

$manager = new Manager();
$posts   = $manager->get_repository( PostRepository::class );

var_dump( $posts->manager() === $manager ); // result: bool(true)
```

> [!NOTE]
> Reading `manager()` before the repository was registered with a Manager throws `RepositoryNotInitialized`. A repository constructed by hand (`new BookRepository()`) and never registered fails the first time it needs its Manager — pass it to the Manager constructor or `register_repository()` first. See [the Manager](manager.md).

#### `public function create( array $data = array() ): ModelInterface`

Instantiates `model()` with the Manager, then assigns each `$data` pair through the model's magic `__set` — so type coercion, `set_{prop}()` hooks, and accessor/meta write-through all apply. No WordPress function is called; the model exists only in memory.

```php
use Wpify\Model\Manager;
use Wpify\Model\PostRepository;

$manager = new Manager();
$posts   = $manager->get_repository( PostRepository::class );

$draft = $posts->create( [ 'title' => 'Dune', 'post_status' => 'draft' ] );
echo $draft->id; // result: 0 — nothing in the database yet
```

> [!WARNING]
> `create()` never persists anything. Until you call the repository's `save()`, the model exists only in memory and is lost at the end of the request. See [persistence](../concepts/persistence.md) for what `save()` does per family.

> [!NOTE]
> Keys in `$data` that don't match a declared model property are silently dropped — a typo like `'titel'` produces no error, just a model without that value.

#### `public function resolve_property( array $property, ModelInterface $model ): mixed`

The resolution pipeline behind `Model::__get`: (1) if the model defines `get_{name}()`, call it; (2) otherwise, if the property has a source attribute, call the attribute's `get()`; (3) run the result through `maybe_convert_to_type()`. You'd call it directly only when building tooling on top of `props()` — normal reads go through the model. The full flow is explained in [property resolution](../concepts/property-resolution.md).

```php
use Wpify\Model\Manager;
use Wpify\Model\PostRepository;

$posts = ( new Manager() )->get_repository( PostRepository::class );
$post  = $posts->get( 42 );

echo $posts->resolve_property( $post->props()['title'], $post ); // result: Hello world!
```

At the WordPress layer: for a `#[SourceObject]` property this is a plain property read on the cached `WP_Post` (no query); for a `#[Meta]` property this is where `get_post_meta()` (or the family's meta function) fires; for relation attributes it runs the relation's query.

> [!NOTE]
> A `get_{prop}()` accessor method on the model wins over the source attribute entirely — the attribute's `get()` is never called for that property.

#### `public function maybe_convert_to_type( $property, $value ): mixed`

Coerces a raw value to the property's declared PHP type. It runs at the end of every property resolution *and* on every default write (`Model::__set`), so both reads and writes are type-safe.

| Declared type | Value | Conversion rule |
|---|---|---|
| Any nullable type | `null` or `''` | Short-circuits before everything else: returns the property's **declared default** (which may itself be `null`) |
| `int` / `integer` | any | `intval( $value )` |
| `float` | any | `floatval( $value )` |
| `string` | any | `strval( $value )` |
| `bool` / `boolean` | `'true'` / `'false'` string | `true` / `false` |
| `bool` / `boolean` | anything else | `boolval( $value )` |
| `array` | string | `json_decode( $value, true )` — JSON strings stored in meta decode transparently; malformed JSON yields `null`, not an exception |
| `array` | anything else | `(array)` cast |
| `object` | string | `json_decode( $value )` |
| `object` | anything else | `(object)` cast |
| An existing class name | any | Looks up that model's repository via the Manager and returns `$repository->get( $value )` |
| Anything else | any | Value returned unchanged |

The class-name row is how relation auto-loading works: a property typed with a registered model class turns a raw ID into a loaded model. `Post::$parent` is typed `?Post`, so an integer runs through `PostRepository::get()` — which calls `get_post()` at the WordPress layer.

```php
use Wpify\Model\Manager;
use Wpify\Model\PostRepository;

$posts  = ( new Manager() )->get_repository( PostRepository::class );
$post   = $posts->get( 42 );
$parent = $posts->maybe_convert_to_type( $post->props()['parent'], 7 );

echo get_class( $parent ); // result: Wpify\Model\Post
```

> [!NOTE]
> If no repository is registered for the class, the `RepositoryNotFoundException` from the lookup is silently swallowed and the raw value is returned unchanged — a missing registration shows up as "my typed prop holds an int instead of a model", not as an error.

> [!NOTE]
> Because of the nullable short-circuit, a nullable property never resolves to `''` — empty values collapse to the declared default. Pin the default you actually want in the property declaration.

#### `protected function collect_persistable_props( ModelInterface $model ): array`

The save-time helper for repository authors — protected, so it is only callable inside a repository subclass. It returns `array( 'data' => [...], 'meta' => [...] )` and behaves as follows:

- Iterates `$model->props()`, skipping every `#[ReadOnlyProperty]` prop — readonly props are never persisted.
- If the model defines `persist_{prop}()`, that method is called immediately with the current value — side effect only; the value lands in **neither** bucket.
- Otherwise `#[SourceObject]` values go into `data`, keyed by the attribute's source key (falling back to the property name when the attribute has no key).
- Otherwise `#[Meta]` values go into `meta`, keyed by the attribute's meta key (falling back to the property name when the attribute has no key).
- Reading each collected value forces lazy resolution of every persist-hooked, `#[SourceObject]`, and `#[Meta]` prop, so collection itself can fire meta reads (`get_post_meta()` and friends). Relation and accessor props are skipped without ever being read.

The built-ins map the buckets onto their own storage: `PostRepository` passes `meta` as `meta_input` inside one `wp_insert_post`/`wp_update_post` call, while `TermRepository` writes meta via `update_term_meta()` after `wp_insert_term`/`wp_update_term`. The full per-family table is in [persistence](../concepts/persistence.md).

```php
<?php

use Wpify\Model\Repository;
use Wpify\Model\Interfaces\ModelInterface;

class BookLoanRepository extends Repository {
	public function model(): string {
		return BookLoan::class;
	}

	public function save( ModelInterface $model ): ModelInterface {
		$props = $this->collect_persistable_props( $model );

		// $props['data'] — #[SourceObject] values, keyed by source key (or prop name).
		// $props['meta'] — #[Meta] values, keyed by meta key (or prop name).
		// Write both buckets to your storage here.

		return $model;
	}

	// get(), delete(), find(), find_by_ids(), find_all() are also required
	// by RepositoryInterface — implement them against the same storage.
}
```

> [!WARNING]
> Properties backed by relation attributes, `#[AccessorObject]`, or no attribute at all — and without a `persist_{prop}()` hook — are not collected: in a `save()` built only on `collect_persistable_props()` they are silently never written. (`PostRepository` and its subclasses additionally call each source attribute's own `persist()` method after insert/update — which is how `#[PostTermRelation]`/`#[PostTermsRelation]` props get written — and `#[AccessorObject]` props write through immediately on assignment.) If a prop must survive a `save()` built on this helper alone, give it `#[SourceObject]`, `#[Meta]`, or a `persist_{prop}()` method. Also call `collect_persistable_props()` exactly once per save: every call re-fires the model's `persist_*` hooks.

## The storage surface

`RepositoryInterface` requires six storage methods that every concrete repository implements itself. The base class defines none of them; what follows is the contract plus the convention the built-in repositories share.

| Method | Contract | Convention across built-ins |
|---|---|---|
| `get( mixed $source ): ?ModelInterface` | Load one model | Accepts an ID, a raw WP/WC object, or an existing model; returns `null` when not found. Extra string semantics vary per family (slug or URL for posts, email or login for users, SKU for products, order key for orders) |
| `save( ModelInterface $model ): ModelInterface` | Persist and return the model | Throws `CouldNotSaveModelException` on failure; refreshes the model from the database afterwards (filterable via `wpify_model_refresh_model_after_save`) |
| `delete( ModelInterface $model, bool $force_delete = true ): bool` | Remove the model's storage row | `$force_delete` maps to the WP trash/force flag where the family supports one; several families ignore it |
| `find( array $args = [] ): array` | Query, return an array of models | Thin wrapper over the family's WP query (`WP_Query`, `get_terms`, `WP_User_Query`, …) with changed defaults per family |
| `find_by_ids( array $ids ): array` | Models for a list of IDs | — |
| `find_all( array $args = [] ): array` | Everything the repository manages | — |

> [!NOTE]
> Signatures, argument defaults, and extra finders vary per family — for example, post `find()` defaults to `post_status => 'any'` while term `find()` hides empty terms by default. Always check the family page below (or the [querying guide](../guides/querying.md)) before relying on a default.

Per-family documentation:

| Page | Repositories covered |
|---|---|
| [Post family](models/post.md) | `PostRepository`, `PageRepository`, `AttachmentRepository` |
| [Term family](models/term.md) | `TermRepository`, `CategoryRepository`, `PostTagRepository` |
| [User](models/user.md) | `UserRepository` |
| [Comment](models/comment.md) | `CommentRepository` |
| [Site](models/site.md) | `SiteRepository` (multisite only) |
| [Menu](models/menu.md) | `MenuRepository`, `MenuItemRepository` |
| [Product](models/product.md) | `ProductRepository`, `ProductCatRepository` (WooCommerce only) |
| [Order](models/order.md) | `OrderRepository`, `OrderItemRepository` and item subclasses (WooCommerce only) |
| [Custom table repository](custom-table-repository.md) | `CustomTableRepository` |

## Writing a custom repository

In practice you almost never extend `Repository` directly — extend the built-in closest to your storage and override only its extension points: `PostRepository` for a custom post type (`model()` + `post_types()`), `TermRepository` for a custom taxonomy (`model()` + `taxonomy()`), `CustomTableRepository` for a custom database table (`model()` + `table_name()`). A minimal custom post type repository looks like this — the matching `Book` model is built step by step in the [custom post types guide](../guides/custom-post-types.md).

```php
<?php

use Wpify\Model\PostRepository;

class BookRepository extends PostRepository {
	public function model(): string {
		return Book::class;
	}

	public function post_types(): array {
		return [ 'book' ];
	}
}
```

Extend `Repository` directly only when your storage is none of the above; then you implement `model()` plus all six storage methods yourself, using `create()`, `resolve_property()`, and `collect_persistable_props()` as your building blocks. Whatever the parent class, the repository must be registered with the Manager — a model cannot even be constructed unless a repository whose `model()` returns its exact class name is registered. See [the Manager](manager.md) for registration and [custom tables](../guides/custom-tables.md) for a complete table-backed walkthrough.

## Exceptions

| Exception | Thrown when |
|---|---|
| `RepositoryNotInitialized` | `manager()` is read before the repository was registered with a Manager |
| `CouldNotSaveModelException` | A concrete repository's `save()` fails; `get_wp_error()` carries the underlying `WP_Error` for term and site saves |
| `RepositoryNotFoundException` | The Manager has no repository registered for a model class. Thrown uncaught when a model is constructed (the `Model` constructor calls `Manager::get_model_repository()`) with no matching repository registered. Only the model-class coercion path in `maybe_convert_to_type()` catches and swallows it, where it surfaces as an unconverted raw value instead of an error |

All library exceptions extend `Wpify\Model\Exceptions\ModelException`; the [troubleshooting guide](../guides/troubleshooting.md) maps each message to its cause and fix.

## Related

- [Architecture](../concepts/architecture.md) — the model/repository/Manager mental model
- [Property resolution](../concepts/property-resolution.md) — the full lazy `__get`/`__set` flow
- [Persistence](../concepts/persistence.md) — what `save()`/`delete()` do per family
- [The Manager](manager.md) — registration and repository lookup
- [Model](model.md) — the model side of the contract
- [Attributes](attributes.md) — every source and relation attribute
- [Custom table repository](custom-table-repository.md) — the `$wpdb`-backed repository
- [Querying guide](../guides/querying.md) — `get()`/`find()` semantics across families

`ModelException` also accepts an optional fourth constructor argument, `?Throwable $previous`, without changing the existing third `WP_Error` argument. Transaction rollback errors use it to retain the original failure through `getPrevious()`.
