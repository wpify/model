# Architecture

**Models hold the data, repositories talk to WordPress, the Manager wires them together.**

That one sentence is the whole design of wpify/model. Every class you will write or use falls into one of three roles, and each role has exactly one job. If you keep the sentence in mind, you always know where a piece of code belongs: data shape goes in a model, WordPress calls go in a repository, and the mapping between the two lives in the Manager.

## The three roles

| Role | Base class | Responsibility |
|---|---|---|
| Model | `Wpify\Model\Model` | Typed data class for one entity; resolves its properties lazily |
| Repository | `Wpify\Model\Repository` | All reads and writes between models and WordPress |
| The Manager | `Wpify\Model\Manager` | Registry mapping each model class to its repository |

### Models hold the data

A model is a plain PHP class with typed public properties. Each property is decorated with a source attribute — `#[SourceObject]`, `#[Meta]`, a relation attribute — that declares where its value comes from; the model itself never queries the database. Here is a complete custom model for a bookstore plugin:

```php
<?php

use Wpify\Model\Attributes\Meta;
use Wpify\Model\Post;

class Book extends Post {
	/**
	 * ISBN, stored in post meta under the key 'isbn'.
	 */
	#[Meta( 'isbn' )]
	public string $isbn = '';
}
```

`Book` inherits every property of the built-in `Post` model — `id`, `title`, `content`, `excerpt`, `post_status`, and more — and adds one meta-backed property of its own. The properties look ordinary, but the `Model` constructor unsets them all at construction time, so every later read goes through lazy resolution (see [How a property read flows](#how-a-property-read-flows)).

### Repositories talk to WordPress

A repository is the only place that calls WordPress functions. It knows how to load a model (`get()`, `find()`), persist it (`create()` + `save()`), and remove it (`delete()`). A custom repository for `Book` overrides two methods:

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

At the WordPress layer, `BookRepository::get()` calls `get_post()` (or `get_posts()` for a slug), and `save()` calls `wp_insert_post()`/`wp_update_post()` with the meta values passed as `meta_input` — all inherited from `PostRepository`.

### The Manager wires them together

The Manager is a registry: it maps each model class name to the one repository responsible for it. You create it once (for example in your plugin's container or main class), pass custom repositories to its constructor, and fetch repositories from it everywhere else:

```php
use Wpify\Model\Manager;

$manager = new Manager( new BookRepository() );

$books = $manager->get_repository( BookRepository::class );
$book  = $books->get( 123 );

echo $book->title; // result: Dune
```

Constructing the Manager eagerly instantiates all built-in repositories, which is cheap — they hold no state until used. Any constructor argument that is not a `RepositoryInterface` is silently ignored, which makes the Manager friendly to DI containers.

## Why repositories, not active record

An active-record design (`$book->save()`) mixes data and storage in one class. wpify/model deliberately splits them, for two reasons.

First, **every WordPress call lives in exactly one place**. When you need to know what a save actually does — which WP function fires, which hooks run, what lands in `wp_posts` versus `wp_postmeta` — you read one repository class, not attribute magic scattered across models. Changing storage behavior for a whole family of models means overriding one repository.

Second, **testability**. Models are plain data holders that never touch the database, so code that consumes models can be tested by handing it models hydrated from fixtures. All I/O is concentrated behind the repository's interface, so a test can register a fake repository with the Manager and the models are none the wiser.

The practical consequence: `save()`, `delete()`, and all finders are methods on the *repository*, not the model. `$book->save()` does not exist; `$book_repository->save( $book )` does.

## How a property read flows

Reading `$book->isbn` is not a plain property access — the property was unset at construction, so PHP routes the read through `Model::__get`, which asks the repository to resolve the value:

```text
$book->isbn
 ├─ cached value on the model?            → yes: return it immediately
 ├─ does Book define get_isbn()?          → yes: call it (computed prop wins)
 ├─ otherwise ask the source attribute:
 │    #[Meta( 'isbn' )]                   → get_post_meta( $book->id, 'isbn', true )
 ├─ coerce to the declared type           → (string) '978-0441172719'
 ├─ still null after coercion?            → fall back to the declared default
 └─ cache the value on the model          → subsequent reads skip all of the above
```

So the first read of a meta property costs one `get_post_meta()` call and later reads are free. Coercion runs before the default kicks in, and it has one shortcut: when the raw value is `null` or `''` *and* the property's type is nullable, coercion skips the cast and returns the declared default directly. A non-nullable property never takes that shortcut — for `string $isbn = ''` with no stored meta, the `''` you get back comes from `strval()` coercing the empty meta value, not from the default.

Type coercion also covers model classes: when the declared type is a registered model class, the coercion step feeds the raw value (an ID) to that model's repository and returns the loaded model. The type alone fetches nothing, though — a property needs a source attribute to produce that ID in the first place; `Post::$author`, for example, is resolved by its `#[ManyToOneRelation( 'author_id' )]` source attribute, not by being typed `?User`. The full pipeline, including setters and cache invalidation, is documented in [Property resolution](property-resolution.md).

## The built-in repositories

The Manager's constructor registers 18 built-in repositories, so the common WordPress objects work with zero configuration:

| Repository | Model | WP object |
|---|---|---|
| `PostRepository` | `Post` | `WP_Post` (post type `post`) |
| `PageRepository` | `Page` | `WP_Post` (post type `page`) |
| `AttachmentRepository` | `Attachment` | `WP_Post` (post type `attachment`) |
| `TermRepository` | `Term` | `WP_Term` |
| `CategoryRepository` | `Category` | `WP_Term` (taxonomy `category`) |
| `PostTagRepository` | `PostTag` | `WP_Term` (taxonomy `post_tag`) |
| `UserRepository` | `User` | `WP_User` |
| `CommentRepository` | `Comment` | `WP_Comment` |
| `MenuRepository` | `Menu` | nav menu (`WP_Term`) |
| `MenuItemRepository` | `MenuItem` | nav menu item (`WP_Post`) |
| `SiteRepository` | `Site` | `WP_Site` |
| `ProductRepository` | `Product` | `WC_Product` |
| `ProductCatRepository` | `ProductCat` | `WP_Term` (taxonomy `product_cat`) |
| `OrderRepository` | `Order` | `WC_Order` |
| `OrderItemRepository` | `OrderItem` | `WC_Order_Item` |
| `OrderItemLineRepository` | `OrderItemLine` | `WC_Order_Item_Product` |
| `OrderItemFeeRepository` | `OrderItemFee` | `WC_Order_Item_Fee` |
| `OrderItemShippingRepository` | `OrderItemShipping` | `WC_Order_Item_Shipping` |

> [!IMPORTANT]
> Requires WooCommerce: the `Product*` and `Order*` repositories. Requires multisite: `SiteRepository`. All 18 are registered unconditionally — registration itself is harmless, but calling methods on these repositories without WooCommerce active (or outside multisite) is a PHP fatal error, not a catchable library exception. See the [WooCommerce](../guides/woocommerce.md) and [multisite](../guides/multisite.md) guides.

`CustomTableRepository` — the base for [custom table models](../guides/custom-tables.md) — is *not* auto-registered; you pass your subclass to the Manager yourself.

## How models map to repositories

Every repository declares which model it manages by returning the model's class name from `model()` — that return value is the registry key. The Manager then offers two lookups, one keyed by repository class and one keyed by model class:

```php
use Wpify\Model\Post;
use Wpify\Model\PostRepository;

$posts = $manager->get_repository( PostRepository::class );  // by repository class
$posts = $manager->get_model_repository( Post::class );      // by model class
// result: both return the same PostRepository instance
```

The model-class lookup is an exact string match with no inheritance walking. That is why every model subclass needs its own registered repository: constructing a `Book` when no repository returns `Book::class` from `model()` throws `RepositoryNotFoundException`, even though `Book` extends `Post`. Registration order also matters — custom repositories register after the built-ins, so a repository whose `model()` returns a built-in class (say, `Wpify\Model\Post`) overrides the default mapping for that model.

> [!NOTE]
> `get_repository()` with a class that was never registered lazily instantiates it *without* wiring in the Manager — the instance throws `RepositoryNotInitialized` as soon as it needs its manager, and models cannot find it. Always register custom repositories via the Manager's constructor or `register_repository()`; treat `get_repository()` as a lookup for repositories that are already registered. Details in the [Manager reference](../reference/manager.md).

## Extending the library

The extension story is always the same three steps, no matter the model family: subclass a model (add typed properties with source attributes, or `get_*` accessor methods for computed values), subclass the matching repository (override `model()` plus the family-specific config such as `post_types()` or `taxonomy()`), and register the repository with the Manager. That trio — model, repository, registration — is all the wiring there is; the [custom post types guide](../guides/custom-post-types.md) walks through it end to end, and the same pattern covers [taxonomies](../guides/custom-taxonomies.md) and [custom tables](../guides/custom-tables.md).

## Models are array-like

Besides magic properties, `Model` implements `IteratorAggregate` and `ArrayAccess`, and offers `to_array()` for serialization — handy when passing models to templates or REST responses:

```php
$book = $books->get( 123 );

echo $book['isbn'];  // ArrayAccess read, same lazy resolution as $book->isbn
$data = $book->to_array( [ 'id', 'title', 'isbn' ] );
// result: [ 'id' => 123, 'title' => 'Dune', 'isbn' => '978-0441172719' ]
```

> [!NOTE]
> `to_array()` with no argument — and `foreach ( $book as … )`, which iterates over it — resolves *every* declared property, including relations, and can fire many queries. Pass the allow-list of properties you actually need for cheap serialization.

## Related

- [Quickstart](../getting-started/quickstart.md) — the whole CRUD loop in five minutes
- [Property resolution](property-resolution.md) — the lazy `__get`/`__set` pipeline in full
- [Persistence](persistence.md) — what `create()`, `save()`, and `delete()` actually do per family
- [Manager reference](../reference/manager.md) — constructor, registration, and lookup methods
- [Model reference](../reference/model.md) — the abstract model API
- [Repository reference](../reference/repository.md) — the shared repository contract
- [Custom post types guide](../guides/custom-post-types.md) — the extension story, step by step
