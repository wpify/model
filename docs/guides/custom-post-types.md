# Modeling a custom post type

After this page you can wrap any custom post type in a typed model with meta fields, computed properties, taxonomy relations, and your own finder methods — using a bookstore's `book` post type as the running example.

**Prerequisites:** [Installation](../getting-started/installation.md) · [Architecture](../concepts/architecture.md) · [Quickstart](../getting-started/quickstart.md)

Remember the rule: **models hold the data, repositories talk to WordPress, the Manager wires them together.** For a custom post type that means three small pieces: a model class extending `Post`, a repository class extending `PostRepository`, and one registration call.

## Register the post type first

The library does not register the post type for you — registering `book` with WordPress is your job, exactly as without this library.

```php
add_action( 'init', function () {
	register_post_type( 'book', array(
		'label'  => 'Books',
		'public' => true,
	) );
} );
```

## Define the model

A model is a plain class extending `Wpify\Model\Post`: every public property you declare becomes a lazily resolved, cached, typed property, and a source attribute on it tells the repository where its value lives. `#[Meta]` maps a property to post meta — by default under a meta key equal to the property name, or under an explicit key via `meta_key:`.

```php
<?php

use Wpify\Model\Attributes\Meta;
use Wpify\Model\Post;

class Book extends Post {
	/**
	 * ISBN, stored as post meta under the key `isbn` (defaults to the property name).
	 */
	#[Meta]
	public string $isbn = '';

	/**
	 * Price, stored as post meta under the hidden key `_price`.
	 */
	#[Meta( meta_key: '_price' )]
	public float $price = 0.0;
}
```

`Book` inherits every property of the built-in `Post` model (`$id`, `$title`, `$content`, `$slug`, `$post_status`, `$permalink`, `$author`, …) — see the [Post family reference](../reference/models/post.md) for the full list. The properties this page adds step by step:

| Property | Type | Source | Notes |
|---|---|---|---|
| `$isbn` | `string` | `#[Meta]` — post meta `isbn` | Read via `get_post_meta()`, written on `save()` |
| `$price` | `float` | `#[Meta( meta_key: '_price' )]` — post meta `_price` | Meta value is coerced to `float` on read |
| `$formatted_price` | `string` | `get_formatted_price()` accessor | Computed, never persisted (added [below](#add-a-computed-property)) |
| `$genres` | `Genre[]` | `#[PostTermsRelation]` | Custom taxonomy terms, persisted on `save()` (added [below](#relate-books-to-a-custom-taxonomy)) |

> [!NOTE]
> The default meta key is the property name, so renaming `$isbn` to `$ean` would silently start reading a different meta key and your data would appear lost. For production models, pin the key explicitly with `meta_key:` — see the [meta fields guide](meta-fields.md).

## Define the repository

The repository binds the model class to the post type. Extending `PostRepository` you override exactly two methods: `model()` names the model class, `post_types()` names the post type(s) queried.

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

> [!WARNING]
> `post_types()` must **return** the array. An older README example was missing the `return` keyword — copying it makes every call that touches `post_types()` — all `find*()` methods, `create()`, and `get()` by slug — fatal with a `TypeError`. Also note that `create()` requires `post_types()` to return exactly one post type; with zero or several it throws `CouldNotSaveModelException`.

## Register with the Manager

Pass your repository to the `Manager` constructor (alongside the 18 built-in repositories it registers itself), then retrieve it by its class name. Create the Manager once per request and share the instance — see [installation](../getting-started/installation.md).

```php
use Wpify\Model\Manager;

$manager = new Manager( new BookRepository() );
$books   = $manager->get_repository( BookRepository::class );
// result: the registered BookRepository instance
```

An already-created Manager accepts late registrations too — useful when repositories come from a plugin container.

```php
$manager->register_repository( new BookRepository() );
// result: BookRepository is registered and wired to Book
```

## Retrieve many books

`find()` and its variants are thin wrappers over `WP_Query`, pre-filtered to `post_type => 'book'`; every WP_Query argument works. `find_published()` is the everyday listing call.

```php
$published = $books->find_published();
foreach ( $published as $book ) {
	echo $book->title;   // result: titles of all published 'book' posts
}
```

At the WordPress layer this runs `new WP_Query( array( 'post_type' => array( 'book' ), 'post_status' => 'publish', 'posts_per_page' => -1 ) )`.

> [!NOTE]
> Plain `find()` (and `find_all()`) defaults to `post_status => 'any'` — drafts, pending, and private books are included. Use `find_published()` for anything user-facing, or pass `post_status` yourself. More query options in the [querying guide](querying.md).

## Retrieve one book

`get()` accepts an ID, a slug, a full permalink URL, or a `WP_Post` object, and returns `null` when nothing matches — it never throws for a missing post.

```php
$book = $books->get( 42 );        // by ID
$book = $books->get( 'dune' );    // by slug, restricted to post_type 'book'
echo $book->isbn;                 // result: '978-0-441-17271-9'
```

The ID lookup calls `get_post()`; the slug lookup calls `get_posts()`. Reading `$book->isbn` lazily calls `get_post_meta( $book->id, 'isbn', true )` on first access and caches the value on the model.

## Create a book

`create()` builds an in-memory model with `id === 0` and `post_type` already set to `book` — it writes nothing to the database. Only `save()` persists, and `save()` lives on the repository, not the model.

```php
$book = $books->create( array(
	'title' => 'Dune',
	'isbn'  => '978-0-441-17271-9',
	'price' => 19.99,
) );
$book = $books->save( $book );
echo $book->id;   // result: 123 (the new post ID)
```

`save()` collects the writable properties and calls `wp_insert_post()` once: source-object properties (`title`, `slug`, `post_status`, …) become the post row in `wp_posts` (with `post_type = 'book'`), and `#[Meta]` properties are passed as `meta_input`, producing `isbn` and `_price` rows in `wp_postmeta`. On failure it throws `CouldNotSaveModelException`.

> [!WARNING]
> A featured image set on a **new** model is silently lost on the first save: the persist step runs before `wp_insert_post()`, while the model's ID is still `0`, so `set_post_thumbnail()` targets a nonexistent post. Workaround — save first, then set the image and save again:
>
> ```php
> $book = $books->save( $book );            // insert first, so $book->id exists
> $book->featured_image_id = $attachment_id;
> $books->save( $book );                    // now set_post_thumbnail() sticks
> ```

## Update a book

Assigning a property only updates the model's in-memory cache; the database changes when you `save()`.

```php
$book->price = 24.99;
$books->save( $book );   // result: same Book, refreshed from the database
```

This calls `wp_update_post()` for the post row and updates the `_price` row in `wp_postmeta` via `meta_input`. After a successful save the model is refreshed from `get_post()`, so its cached values reflect the database.

## Delete a book

`delete()` hard-deletes by default; pass `false` to move the book to trash instead.

```php
$books->delete( $book );          // wp_delete_post( $book->id, true )
$books->delete( $book, false );   // wp_trash_post( $book->id )
// result: true on success
```

## Add a computed property

Declare a property with a `get_{prop}` method and the method becomes its source: the repository calls it on first read, caches the result, and never persists it. Use this for derived values that should behave like regular model properties.

```php
// inside class Book
public string $formatted_price = '';

public function get_formatted_price(): string {
	return number_format( $this->price, 2 ) . ' €';
}
```

Reading it looks exactly like a stored property.

```php
echo $book->formatted_price;   // result: '24.99 €'
```

An accessor method wins over any source attribute on the same property, and the value is cached after the first read — `unset( $book->formatted_price )` forces recomputation. More accessor patterns (setters, `persist_*` hooks) in the [model properties guide](model-properties.md).

## Relate books to a custom taxonomy

With a `Genre` term model for a custom `genre` taxonomy (built in the [custom taxonomies guide](custom-taxonomies.md)), one `#[PostTermsRelation]` property gives you the book's genres as models — readable and writable.

```php
// add to the imports at the top of the Book file:
// use Wpify\Model\Attributes\PostTermsRelation;

// inside class Book
/** @var Genre[] */
#[PostTermsRelation( Genre::class )]
public array $genres = array();
```

Reading calls the genre repository's `find_terms_of_post()` (a `get_the_terms()` wrapper); assigning term models and saving persists the assignment.

```php
$genres = $manager->get_repository( GenreRepository::class );

$book->genres = array( $genres->get( 'sci-fi' ) );
$books->save( $book );   // result: wp_set_post_terms( $book->id, [ <term id> ], 'genre' )
```

> [!NOTE]
> `PostTermsRelation` replaces the taxonomy's whole term set on every save (`append = false`) — merge with the existing `$book->genres` array if you mean to add. All relation attributes, including single-term and inverse variants, are covered in the [relations guide](relations.md).

## Add a custom finder

Repositories are the natural home for reusable queries. A finder is just a method delegating to `find()` with the right `WP_Query` arguments — here, a meta query on the `isbn` key.

```php
// inside class BookRepository
public function find_by_isbn( string $isbn ): ?Book {
	$found = $this->find( array(
		'meta_key'       => 'isbn',
		'meta_value'     => $isbn,
		'posts_per_page' => 1,
	) );

	return $found[0] ?? null;
}
```

Callers get a typed result with no query details leaking out.

```php
$book = $books->find_by_isbn( '978-0-441-17271-9' );
// result: Book, or null when no book has that ISBN
```

Because it goes through `find()`, the `post_status => 'any'` default applies — add `'post_status' => 'publish'` to the arguments if drafts should not match.

## Related

- [Custom taxonomies](custom-taxonomies.md) — build the `Genre` model used above
- [Meta fields](meta-fields.md) — everything `#[Meta]` can do
- [Model properties](model-properties.md) — accessors, read-only properties, aliases
- [Relations](relations.md) — every relation attribute
- [Querying](querying.md) — `find()` arguments, pagination, per-family `get()` semantics
- [Post family reference](../reference/models/post.md) — all inherited properties and repository methods
- [Attributes reference](../reference/attributes.md)
- [Repository reference](../reference/repository.md)
- [Manager reference](../reference/manager.md)
