# Installation

Get wpify/model installed and bootstrapped inside a WordPress plugin in three steps: install the package, create the Manager, and verify it works by fetching a post.

## Requirements

| Requirement | Version | Needed for |
|---|---|---|
| PHP | 8.0 or newer | Everything — the library is built on PHP attributes |
| WordPress | Any currently supported release | Everything |
| Composer | Any 2.x | Installation and autoloading |
| WooCommerce | Active WooCommerce plugin | [Product and order models](../guides/woocommerce.md) only |
| WordPress multisite | Multisite install | [Site models](../guides/multisite.md) only |

WooCommerce and multisite are **not** required to install or bootstrap the library. Their repositories are registered by default but only fail if you actually call them without WooCommerce active or outside a multisite install.

## Step 1: install the package

Install the library into your plugin (or theme) with Composer.

```bash
composer require wpify/model
```

## Step 2: bootstrap the Manager

The library has three moving parts: **models** hold the data, **repositories** talk to WordPress, and **the Manager** wires them together. To bootstrap, load Composer's autoloader in your plugin main file and create one `Manager` instance — its constructor registers all 18 built-in repositories (posts, pages, terms, users, comments, menus, and more; see the [Manager reference](../reference/manager.md) for the full list).

```php
<?php
/**
 * Plugin Name: Bookstore
 */

use Wpify\Model\Manager;

require_once __DIR__ . '/vendor/autoload.php';

function bookstore_manager(): Manager {
	static $manager = null;

	if ( null === $manager ) {
		$manager = new Manager();
	}

	return $manager;
}
```

Create the Manager **once** and pass that single instance around — a plugin container, a singleton, or a memoized function like the one above all work. Every model resolves its repository through the Manager it was created with, so multiple Manager instances mean duplicated repository registries.

### Registering custom repositories

When you write your own models (a `Book` post type, a custom table), each one needs its own repository registered with the Manager. The simplest way is to pass repository instances to the constructor — any argument implementing `RepositoryInterface` is registered after the built-in ones.

```php
use Wpify\Model\Manager;

$manager = new Manager( new BookRepository() ); // result: BookRepository is registered alongside the built-in repositories
```

Alternatively, register a repository after construction with `register_repository()` — useful when a DI container builds your repositories.

```php
$manager->register_repository( new BookRepository() ); // result: void — BookRepository is wired to the Manager and Book models can now resolve it
```

Both paths inject the Manager into the repository, so its models can resolve it later. You will write your first custom repository in the [custom post types guide](../guides/custom-post-types.md).

> [!WARNING]
> Do not rely on `get_repository()` to *create* a custom repository. If you ask for a repository class that was never registered, the Manager instantiates it lazily **without** wiring it up: the Manager is not injected and the repository is not indexed under its model class. The instance throws `RepositoryNotInitialized` as soon as it needs the Manager, and its models cannot be resolved. Always register custom repositories via constructor arguments or `register_repository()` first; treat `get_repository()` purely as a lookup for already-registered repositories.

> [!NOTE]
> The two Manager getters take different arguments: `get_repository()` takes a **repository** class (`get_repository( PostRepository::class )`), while `get_model_repository()` takes a **model** class (`get_model_repository( Post::class )`). Mixing them up throws `RepositoryNotFoundException` or triggers the unwired lazy instantiation described above.

## Step 3: verify it works

Fetch any existing post through the built-in `PostRepository` — if this prints a title, the library is bootstrapped correctly.

```php
use Wpify\Model\PostRepository;

$posts = bookstore_manager()->get_repository( PostRepository::class );
$post  = $posts->get( 1 );

echo $post->title; // result: Hello world!
```

At the WordPress layer, `get( 1 )` calls `get_post( 1 )` and wraps the returned `WP_Post` in a `Post` model; `$post->title` is then read lazily from `WP_Post->post_title`. If no post with that ID exists, `get()` returns `null`.

## Next steps

- [Quickstart](quickstart.md) — the full create/read/update/delete loop on posts in five minutes.
- [Architecture](../concepts/architecture.md) — how models, repositories, and the Manager fit together.
