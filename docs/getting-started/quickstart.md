# Quickstart

In about five minutes you will run the whole CRUD loop — fetch, read, create, update, delete — on the built-in `Post` model, then get a first taste of a custom model. The library follows one rule throughout: **models hold the data, repositories talk to WordPress, the Manager wires them together.**

**Prerequisites:** [Installation](installation.md) — Composer package installed and autoloader loaded in your plugin.

## 1. Get a repository from the Manager

Every operation starts with a repository, and repositories come from the Manager — construct it once (see [Installation](installation.md)) and pull repositories from it by class name.

```php
use Wpify\Model\Manager;
use Wpify\Model\PostRepository;

$manager = new Manager();
$posts   = $manager->get_repository( PostRepository::class );
// result: PostRepository instance, already wired to the Manager
```

## 2. Fetch a post

`get()` is polymorphic: pass an ID, a slug, a full URL, or an existing `WP_Post` object, and you get a `Post` model back — or `null` when nothing matches.

```php
$post = $posts->get( 1 );             // by ID
$post = $posts->get( 'hello-world' ); // by slug (tries slug first, then URL)
// result: Wpify\Model\Post instance, or null when not found
```

At the WordPress layer this calls `get_post()` for IDs and `get_posts()` (then `url_to_postid()`) for strings; the found `WP_Post` becomes the model's source object.

## 3. Read properties

Model properties are lazy: nothing is resolved until you read it, and each value is cached on the model after the first read.

```php
echo $post->title;      // result: 'Hello world!'
echo $post->permalink;  // result: 'https://example.com/hello-world/'
$author = $post->author;
// result: Wpify\Model\User model, or null when the author no longer exists
```

`title` comes straight from `WP_Post->post_title` (the raw database value, no filters applied), `permalink` calls `get_permalink()`, and reading `author` loads a `User` model through `UserRepository` on first access. See [Post models](../reference/models/post.md) for the full property list.

> [!NOTE]
> Reading a property that the model does not declare throws `PropertyNotDefinedException` — a typo like `$post->tittle` fails loudly instead of returning `null`.

## 4. Create and save a post

`create()` hydrates a new model from an array of property values — but the model exists only in memory: nothing is written to the database yet, and `$post->id` is still `0`.

```php
$post = $posts->create( [
	'title'       => 'Summer reading sale',
	'content'     => 'Every paperback 20% off this week.',
	'post_status' => 'draft',
] );
// result: unsaved Post model, $post->id === 0
```

> [!WARNING]
> Do not instantiate models directly with data: `new Post( $manager, [ 'title' => '…' ] )` silently ignores the array — the constructor accepts `$data` but never uses it. Always hydrate through the repository's `create()`.

Persisting is the repository's job — call `save()` on the repository, passing the model.

```php
$post = $posts->save( $post );
// result: $post->id is now a real post ID, e.g. 123
```

At the WordPress layer, `save()` collects the model's writable properties and calls `wp_insert_post()` (or `wp_update_post()` for existing posts), sending meta properties along as `meta_input`.

> [!NOTE]
> `save()` lives on the repository, not the model — there is no `$post->save()`. Models hold the data; repositories talk to WordPress.

## 5. Update and save

Assigning a property only updates the model's in-memory cache; the change reaches the database when you `save()` again.

```php
$post->title       = 'Summer reading sale — extended';
$post->post_status = 'publish';
$posts->save( $post );
// result: post 123 updated via wp_update_post()
```

## 6. Delete

`delete()` removes the post permanently by default.

```php
$deleted = $posts->delete( $post );
// result: true — wp_delete_post() removed the post and its meta
```

Pass `false` as the second argument (`$posts->delete( $post, false )`) to move the post to trash instead, via `wp_trash_post()`.

## 7. A taste of a custom model

The same machinery powers your own content: subclass a built-in model and declare typed public properties with source attributes. Here is a `Book` with an ISBN stored in post meta.

```php
<?php

use Wpify\Model\Post;
use Wpify\Model\Attributes\Meta;

class Book extends Post {
	#[Meta( meta_key: 'isbn' )]
	public string $isbn = '';
}
```

A model alone is not enough — the Manager must know which repository serves it, so `Book` needs a `BookRepository` declaring its post type, registered with the Manager (otherwise constructing a `Book` throws `RepositoryNotFoundException`). The [custom post types guide](../guides/custom-post-types.md) builds the complete `Book` model, repository, and registration step by step.

## Next steps

- [Architecture](../concepts/architecture.md) — the mental model behind models, repositories, and the Manager.
- [Custom post types](../guides/custom-post-types.md) — build the full `Book` model and repository.
- [Querying](../guides/querying.md) — `find()`, convenience finders, and pagination.
- [Repository reference](../reference/repository.md) — the shared repository contract.
- [Post models reference](../reference/models/post.md) — every `Post` property and repository method.
