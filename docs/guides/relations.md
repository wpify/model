# Working with relations

After this page you can link models together — book to genres, genre to books, parent to children, order to items — using relation attributes, and you'll know exactly which of those links persist when you save.

**Prerequisites:** [Installation](../getting-started/installation.md), [Custom post types](custom-post-types.md), [Custom taxonomies](custom-taxonomies.md), [Property resolution](../concepts/property-resolution.md)

## How relations work

A relation is a source attribute placed on a model property: when you first read the property, the attribute runs a query through the related model's repository, and the result is cached on the model instance. Models hold the data, repositories talk to WordPress, the Manager wires them together — relation attributes are just properties whose source happens to be another repository.

| Attribute | Resolves to | Backed by | Persists on save? |
|---|---|---|---|
| `ManyToOneRelation` | one model, loaded from an id property | target repository `get()` | No |
| `IdsRelation` | array of models, loaded from an id-array property | target repository `find_by_ids()` | No |
| `PostTermsRelation` | all terms of one taxonomy assigned to a post | `get_the_terms()` | **Yes** — via `PostRepository::save()` only |
| `TermPostsRelation` | all posts assigned to a term | `WP_Query` with `tax_query` | No |
| `PostTermRelation` | the first term of one taxonomy assigned to a post | `get_the_terms()` | **Yes** — via `PostRepository::save()` only |
| `ChildPostsRelation` | direct child posts | `WP_Query` on `post_parent` | No |
| `TopLevelPostParentRelation` | the top-most ancestor post | `get_ancestors()` | No |
| `ChildTermsRelation` | descendant terms | `get_terms()` with `child_of` | No |
| `TopLevelTermParentRelation` | the top-most ancestor term | `get_ancestors()` | No |
| `MenuItemsRelation` | nested tree of nav menu items | `wp_get_nav_menu_items()` | No |
| `OrderItemsRelation` | WooCommerce order items of one type | `WC_Abstract_Order::get_items()` | No |

> [!WARNING]
> Only `PostTermRelation` and `PostTermsRelation` write anything back, and only when the post is saved through `PostRepository::save()` (or a subclass like your custom post repository). Every other relation is a read-only view — assigning to it changes the cached value in memory and nothing else, and relations additionally marked `#[ReadOnlyProperty]` (`Post::$author`, `Post::$featured_image`, the `Order` item relations) throw `ReadOnlyPropertyException` once a non-empty value has been resolved. To change what a read-only relation resolves to, set the underlying id property (`$book->sequel_id`, not `$book->sequel`) and save.

> [!NOTE]
> Relation results are cached per model instance: the query runs once, on first read. If terms, children, or related posts change in the database afterwards, the model keeps returning the old value until you call `$model->refresh()` or `unset( $model->prop )`. See [Property resolution](../concepts/property-resolution.md).

## The bookstore models

The examples on this page use a bookstore plugin: a `Book` custom post type and a `Genre` custom taxonomy. Here is the complete `Book` model with every book-side relation used below, plus its repository.

```php
<?php

declare( strict_types=1 );

use Wpify\Model\Attributes\IdsRelation;
use Wpify\Model\Attributes\ManyToOneRelation;
use Wpify\Model\Attributes\Meta;
use Wpify\Model\Attributes\PostTermsRelation;
use Wpify\Model\Post;
use Wpify\Model\PostRepository;

class Book extends Post {
	#[Meta( meta_key: 'isbn' )]
	public string $isbn = '';

	#[Meta( meta_key: '_sequel_id' )]
	public int $sequel_id = 0;

	#[ManyToOneRelation( 'sequel_id' )]
	public ?Book $sequel = null;

	#[Meta( meta_key: '_related_ids' )]
	public array $related_ids = array();

	/** @var Book[] */
	#[IdsRelation( 'related_ids', Book::class )]
	public array $related_books = array();

	/** @var Genre[] */
	#[PostTermsRelation( Genre::class )]
	public array $genres = array();
}

class BookRepository extends PostRepository {
	public function model(): string {
		return Book::class;
	}

	public function post_types(): array {
		return array( 'book' );
	}
}
```

`Genre` carries the inverse relation — from a genre back to its books.

```php
<?php

declare( strict_types=1 );

use Wpify\Model\Attributes\TermPostsRelation;
use Wpify\Model\Term;
use Wpify\Model\TermRepository;

class Genre extends Term {
	/** @var Book[] */
	#[TermPostsRelation( Book::class )]
	public array $books = array();
}

class GenreRepository extends TermRepository {
	public function model(): string {
		return Genre::class;
	}

	public function taxonomy(): string {
		return 'genre';
	}
}
```

Register both repositories with the Manager so the relations can find each other's repositories.

```php
use Wpify\Model\Manager;

$manager = new Manager( new BookRepository(), new GenreRepository() );
```

Registering the `book` post type and the `genre` taxonomy in WordPress remains your job — call `register_post_type( 'book', array( 'hierarchical' => true, /* … */ ) )` and `register_taxonomy( 'genre', 'book', array( 'hierarchical' => true, /* … */ ) )` as usual (hierarchical, so the parent/child examples below work).

## ManyToOneRelation

`ManyToOneRelation` resolves a single related model from a foreign-key property on the same model — the classic "belongs to" link. The attribute takes the name of the id property; the **declared PHP type of the annotated property** decides which repository loads the model.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$source_key` | `string` | — | Name of the property on the same model that holds the related model's id. |

`Book::$sequel` (declared above) resolves the book stored in the `_sequel_id` meta field.

```php
$books = $manager->get_repository( BookRepository::class );
$book  = $books->get( 42 );

echo $book->sequel?->title;
// result: "The Two Towers"
```

Reading `$book->sequel` calls `BookRepository::get( $book->sequel_id )`, which fetches the post via `get_post()`. An empty id (`0` or `''`) short-circuits to `null` with no query.

The built-in models use this attribute heavily — your `Book` inherits `$author` (`?User`), `$parent` (`?Post`), and `$featured_image` (`?Attachment`) from `Post`, and `Genre` inherits `$parent` (`?Term`) from `Term`.

> [!NOTE]
> The property's type declaration is load-bearing. It must be a single, registered model class (`?Book`, `?User`, …) — an untyped property throws `RepositoryNotFoundException` on first read, and a union type causes a fatal error. This is the same mechanism as the zero-config baseline: type coercion resolves *any* property typed with a registered model class through that class's repository, so `ManyToOneRelation` is simply the explicit "id property → model" form of it.

To change the relation, set the id property and save — the relation itself is a read-only view.

```php
$book->sequel_id = 77;
$books->save( $book );
// result: _sequel_id meta is 77; $book->sequel now resolves book 77
```

## IdsRelation

`IdsRelation` is the many-model sibling of `ManyToOneRelation`: it loads an array of models from a property that holds an array of ids. Unlike `ManyToOneRelation`, the target model class is passed explicitly.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$source_key` | `string` | — | Property on the same model holding the array of ids. |
| `$target_entity` | `string` (class-string) | — | Model class to load the ids as. |
| `$args` | `array` | `array()` | Extra query args merged into the `find_by_ids()` lookup. |

`Book::$related_books` (declared above) resolves the ids stored in the `_related_ids` meta field.

```php
$book->related_ids = array( 7, 9 );
$books->save( $book );

$fresh = $books->get( $book->id );
echo count( $fresh->related_books );
// result: 2
```

Reading `$fresh->related_books` calls `BookRepository::find_by_ids()`, which runs a `WP_Query` with `post__in`.

> [!NOTE]
> Results come back in `WP_Query`'s default order (date), not the order of your ids — pass `args: array( 'orderby' => 'post__in' )` to preserve it. The `$args` parameter only reaches repositories whose `find_by_ids( array $ids, array $args = array() )` accepts it (Post, Term, Comment, and Product families); the User, Site, Order, and custom-table repositories take only `$ids` and silently ignore it.

## PostTermsRelation

`PostTermsRelation` links a post to **all** its terms in one taxonomy — and it is one of the two relations that persist. Reading resolves the current term set; assigning an array of term models and saving the post writes the set back.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$target_entity` | `string` (class-string) | — | Term-side model class (`Genre::class`, `Category::class`, …). |

Reading `Book::$genres` (declared above) fetches the assigned genre terms.

```php
$book = $books->get( 42 );

foreach ( $book->genres as $genre ) {
	echo $genre->name;
}
// result: "Fantasy", "Adventure"
```

Under the hood this calls `GenreRepository::find_terms_of_post( $book->id )`, a wrapper around `get_the_terms()`.

To change the assignment, set the full array of term models and save the book.

```php
$genres = $manager->get_repository( GenreRepository::class );

$book->genres = array( $genres->get( 'fantasy' ), $genres->get( 'adventure' ) );
$books->save( $book );
// result: the book now has exactly these two genre terms
```

On save, `PostRepository::save()` calls the relation's `persist()`, which runs `wp_set_post_terms()` with `$append = false` — the assigned set **replaces** the taxonomy's terms. To add a genre without dropping the others, merge with the current set first: `$book->genres = array_merge( $book->genres, array( $new_genre ) )`.

The built-in `Post::$categories` and `Post::$tags` (inherited by `Book`) work exactly the same way.

> [!NOTE]
> The relation re-persists on *every* save, even if you never touched it. If the property was never read, the save loop resolves the current terms at save time and writes the same set back — harmless. But once the property has been resolved, saving re-assigns the cached set, so term changes made in the database after that first read get overwritten.

> [!WARNING]
> Persistence only runs in `PostRepository::save()` and its subclasses. In particular, assigning to `Product::$categories` (a `PostTermsRelation` on the WooCommerce product model) and saving through `ProductRepository` silently does **not** persist the categories — see the [WooCommerce guide](woocommerce.md).

## TermPostsRelation

`TermPostsRelation` is the inverse of `PostTermsRelation`: from a term model, it resolves every post assigned to that term. It is a read-only view.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$target_entity` | `string` (class-string) | — | Post-side model class (`Book::class`, `Post::class`, `Product::class`, …). |

Reading `Genre::$books` (declared above) fetches all books in the genre.

```php
$fantasy = $manager->get_repository( GenreRepository::class )->get( 'fantasy' );

foreach ( $fantasy->books as $book ) {
	echo $book->title;
}
// result: "The Hobbit", "A Wizard of Earthsea"
```

Under the hood this calls `BookRepository::find_all_by_term( $fantasy )`, a `WP_Query` with a `tax_query` on the term id.

The built-in `Category::$posts`, `PostTag::$posts`, and `ProductCat::$products` use this attribute.

> [!NOTE]
> The query runs with `post_status => 'any'` and no pagination — on a large site a popular genre resolves *every* book, drafts included, in one query. For paginated or filtered listings, call `find()` on the post repository yourself instead (see [Querying models](querying.md)).

To attach a book to a genre, work from the post side: assign `$book->genres` and save the book — saving a term never touches its posts.

## PostTermRelation

`PostTermRelation` is the single-term variant of `PostTermsRelation`: use it when each post should have exactly one term of a taxonomy — a primary genre, for example. Like its plural sibling, it persists via `PostRepository::save()`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$target_entity` | `string` (class-string) | — | Term-side model class. |

If each book had exactly one genre, you would declare `Book` with this property *instead of* the `$genres` property.

```php
use Wpify\Model\Attributes\PostTermRelation;

// In Book, replacing the $genres property:
#[PostTermRelation( Genre::class )]
public ?Genre $genre = null;
```

Assign a term model and save the post to persist it.

```php
$fantasy = $manager->get_repository( GenreRepository::class )->get( 'fantasy' );

$book->genre = $fantasy;
$books->save( $book );

echo $books->get( $book->id )->genre?->name;
// result: "Fantasy"
```

On save this calls `wp_set_post_terms()` with `$append = false`, so the single assigned term replaces the taxonomy's entire term set for that post. No shipped model uses this attribute — it is for custom models like `Book`.

> [!WARNING]
> If the post has more than one term of the taxonomy, reading the property silently returns whichever term `get_the_terms()` lists first — there is no ordering guarantee and no error. The other terms stay invisible, and the next save replaces them all with the one visible term.

> [!WARNING]
> Never declare a `PostTermRelation` and a `PostTermsRelation` for the same taxonomy on one model. Both persist on every save with `$append = false`, so whichever property is declared last wins and overwrites the other's assignment.

## ChildPostsRelation

`ChildPostsRelation` resolves the direct children of a hierarchical post — every post whose `post_parent` is this model's id. It takes no parameters. Your `Book` model already inherits it from `Post`:

```php
// From Wpify\Model\Post — inherited by Book
/** @var Post[] */
#[ChildPostsRelation]
public array $children = array();
```

With the `book` post type registered as hierarchical, a boxed set resolves its volumes.

```php
$boxed_set = $books->get( 'lord-of-the-rings' );

foreach ( $boxed_set->children as $volume ) {
	echo $volume->title;
}
// result: "The Fellowship of the Ring", "The Two Towers", "The Return of the King"
```

Under the hood this calls `BookRepository::find_child_posts_of( $boxed_set )` — a `WP_Query` with `post_parent => $boxed_set->id`.

> [!NOTE]
> The repository is looked up by the model's **own** class, and it must implement `find_child_posts_of()`. `BookRepository` inherits it from `PostRepository`, but a fully custom repository without that method throws `RepositoryMethodNotImplementedException` on first read. Only direct children are returned (grandchildren are not) — the term-side sibling below behaves differently.

## TopLevelPostParentRelation

`TopLevelPostParentRelation` walks up the post hierarchy and resolves the top-most ancestor. It takes no parameters, and `Book` inherits it from `Post` as `$top_parent`:

```php
// From Wpify\Model\Post — inherited by Book
#[TopLevelPostParentRelation]
public ?Post $top_parent = null;
```

From any volume deep in a series, jump straight to the root.

```php
$volume = $books->get( 'the-two-towers' );

echo $volume->top_parent?->title;
// result: "The Lord of the Rings"
```

Under the hood this calls `get_ancestors( $volume->id, 'book', 'post_type' )` and loads the last ancestor through the repository.

> [!NOTE]
> A top-level post resolves to `null`, not to itself. The relation also returns `null` whenever the model's repository handles anything other than exactly one post type — a custom repository spanning several post types silently yields `null` here.

## ChildTermsRelation

`ChildTermsRelation` is the term-side child relation: it resolves the children of a hierarchical term. It takes no parameters, and `Genre` inherits it from `Term` as `$children`:

```php
// From Wpify\Model\Term — inherited by Genre
/** @var Term[] */
#[ChildTermsRelation]
public array $children = array();
```

A parent genre resolves its sub-genres.

```php
$genres  = $manager->get_repository( GenreRepository::class );
$fiction = $genres->get( 'fiction' );

foreach ( $fiction->children as $sub_genre ) {
	echo $sub_genre->name;
}
// result: "Fantasy", "Science fiction", "Sword and sorcery"
```

Under the hood this calls `GenreRepository::find_child_terms_of( $fiction )` — `get_terms()` with `child_of => $fiction->id`, `hierarchical => true`, and `hide_empty => false`.

> [!NOTE]
> Because it queries with `child_of`, the term-side `$children` contains **all descendants** — children, grandchildren, and deeper (`"Sword and sorcery"` above is a child of `"Fantasy"`). The post-side `ChildPostsRelation` returns direct children only. Empty terms are included (`hide_empty => false`), unlike a bare term `find()`.

## TopLevelTermParentRelation

`TopLevelTermParentRelation` mirrors `TopLevelPostParentRelation` for terms: it resolves the top-most ancestor term. No parameters; `Genre` inherits it from `Term` as `$top_parent`:

```php
// From Wpify\Model\Term — inherited by Genre
#[TopLevelTermParentRelation]
public ?Term $top_parent = null;
```

From a deeply nested sub-genre, jump to the root genre.

```php
$sword = $genres->get( 'sword-and-sorcery' );

echo $sword->top_parent?->name;
// result: "Fiction"
```

Under the hood this calls `get_ancestors( $sword->id, 'genre', 'taxonomy' )` and loads the last ancestor through the repository. As on the post side, a top-level term resolves to `null`, not itself.

## MenuItemsRelation

`MenuItemsRelation` resolves a nav menu's items as a nested tree of `MenuItem` models — each item's own `children` property holds its sub-items. The built-in `Menu::$children` uses it; you rarely declare it yourself.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$target_entity` | `string` (class-string) | `MenuItem::class` | Model class each menu item is wrapped in. |

Fetch a menu and walk the tree.

```php
use Wpify\Model\MenuRepository;

$menu = $manager->get_repository( MenuRepository::class )->get( 'primary' );

foreach ( $menu->children as $item ) {
	echo $item->title;
}
// result: "Home", "Books", "About"
```

Under the hood this calls `wp_get_nav_menu_items( $menu->id )` and sorts the flat item list into a tree by `menu_item_parent`. The relation is read-only.

> [!NOTE]
> Only read `$menu->children` on menus fetched through `MenuRepository` — for a nonexistent menu id, `wp_get_nav_menu_items()` returns `false`, which the relation iterates without a check: PHP emits a warning and the relation returns an empty array. `MenuRepository::get()` returns `null` for missing menus, so a null-check after `get()` keeps you safe. See the [Menus guide](menus.md) for rendering patterns.

## OrderItemsRelation

> [!IMPORTANT]
> Requires WooCommerce. The `Order` and `OrderItem*` models fatal without it — see the [WooCommerce guide](woocommerce.md).

`OrderItemsRelation` resolves a WooCommerce order's items of one type as models. The built-in `Order` model declares all three variants — `$line_items`, `$shipping_items` (`#[OrderItemsRelation( 'shipping' )]`), and `$fee_items` (`#[OrderItemsRelation( 'fee' )]`), each also marked `#[ReadOnlyProperty]`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$order_item_type` | `string` | `'line_item'` | One of `'line_item'` (→ `OrderItemLine`), `'shipping'` (→ `OrderItemShipping`), `'fee'` (→ `OrderItemFee`). Any other value throws an `UnhandledMatchError`. |

Read a bookstore order's line items.

```php
use Wpify\Model\OrderRepository;

$order = $manager->get_repository( OrderRepository::class )->get( 456 );

foreach ( $order->line_items as $item ) {
	echo $item->name;
}
// result: "The Hobbit (hardcover)", "A Wizard of Earthsea (paperback)"
```

Under the hood this calls `WC_Abstract_Order::get_items( 'line_item' )` on the order's source object and wraps each item via the matching repository. The relation is read-only — add or change items through the WooCommerce order object itself (`$order->get_wc_order()`).

> [!NOTE]
> This relation is the only way to list an order's items: the `OrderItem*` repositories' `find()`/`find_all()` methods return empty arrays by design.

## Related

- [Custom post types](custom-post-types.md) — the full `Book` model walkthrough
- [Custom taxonomies](custom-taxonomies.md) — the full `Genre` model walkthrough
- [Meta fields](meta-fields.md) — the `#[Meta]` properties backing the id-based relations
- [Querying models](querying.md) — paginated and filtered alternatives to relation reads
- [Model properties](model-properties.md) — accessors, read-only props, `to_array()`
- [Persistence](../concepts/persistence.md) — what `save()` does per model family
- [Attributes reference](../reference/attributes.md) — every attribute's formal parameter list
- [Repository reference](../reference/repository.md) — the shared repository contract
