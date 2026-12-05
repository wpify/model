# Persistence

**`create()` builds a model in memory and never touches the database — only the repository's `save()` writes, and each model family writes through a different WordPress function.**

Models hold the data, repositories talk to WordPress, the Manager wires them together. That means a model never saves itself: there is no `$book->save()`. Persistence is always a repository call — `$repository->save( $model )` to write, `$repository->delete( $model )` to remove. This page explains exactly what those calls do for every built-in model family, what gets persisted, what silently doesn't, and how failures are reported.

Two families bend the "nothing is written before `save()`" rule — [site meta](#site-multisite) writes to the database immediately on assignment, and [WooCommerce models](#woocommerce-product-order-order-items) write through to an in-memory WooCommerce object on assignment. Both are covered below.

## `create()` builds, `save()` writes

`Repository::create( array $data = array() )` instantiates the model and assigns each `$data` key through the model's `__set` (so type coercion and `set_*` hooks apply, and unknown keys are silently dropped). It performs no database query — the model exists only in memory until you pass it to `save()`.

```php
use Wpify\Model\PostRepository;

$posts = $manager->get_repository( PostRepository::class );
$book  = $posts->create( array( 'title' => 'Dune', 'post_status' => 'draft' ) );
echo $book->id;             // result: 0 — nothing in the database yet
$book = $posts->save( $book );
echo $book->id;             // result: 123 — wp_insert_post() ran, row exists in wp_posts
```

> [!NOTE]
> `create()` is the only supported way to hydrate a model from an array. The `$data` parameter of the `Model` constructor is accepted but completely ignored — `new Book( $manager, array( 'title' => 'Dune' ) )` produces an empty model. See the [quickstart](../getting-started/quickstart.md).

## What `save()` does

Most repositories' `save()` follows the same pipeline; only the middle "write" step differs per family. Two families deviate from the ordering — see the note below the diagram.

```text
$repository->save( $model )
 ├─ collect writable props (collect_persistable_props)
 │   ├─ skip every #[ReadOnlyProperty] prop
 │   ├─ persist_{prop}( $value ) model hooks → called (side effect only, value not bucketed)
 │   ├─ #[SourceObject] values → 'data' bucket, keyed by the source key
 │   └─ #[Meta] values         → 'meta' bucket, keyed by the meta key
 ├─ dispatch to the family's WordPress write function (table below)
 ├─ post family only: run relation persist() (PostTermRelation / PostTermsRelation)
 ├─ refresh the model from a freshly loaded source
 │     (skippable via the 'wpify_model_refresh_model_after_save' filter)
 └─ do_action( 'wpify_model_repository_save_insert' | 'wpify_model_repository_save_update' )
```

> [!NOTE]
> Term repositories run the collect step **after** the write, not before: `TermRepository::save()` calls `collect_persistable_props()` only once `wp_insert_term()` / `wp_update_term()` has run, so `persist_*` hooks on term models fire post-write, together with the `meta` bucket. The WooCommerce repositories skip the collect step entirely — they run `persist_*` hooks in a plain loop and never build the `data`/`meta` buckets (see [below](#woocommerce-product-order-order-items)).

Collecting the props reads every writable property, so a `save()` forces resolution of all lazy props that are persistable — including any lazy database lookups backing them. Props with no source attribute and no `persist_*` hook land in neither bucket and are never persisted.

> [!NOTE]
> Props marked `#[ReadOnlyProperty]` are never persisted, by any repository. Assigning one while it is still empty succeeds in memory (see [property resolution](property-resolution.md)) but the value is skipped at save time — it silently vanishes on the next refresh.

### The write step per family

| Family | WP write call | Meta written via | Notes |
|---|---|---|---|
| Post, Page, Attachment | `wp_insert_post()` / `wp_update_post()` | `meta_input` on the same call | Insert when `$model->id` is `0`; relation `persist()` runs after the write |
| Term, Category, PostTag, ProductCat | `wp_insert_term()` / `wp_update_term()` | `update_term_meta()` after the term write | Writes a fixed field list, not the `data` bucket |
| User | `wp_insert_user()` / `wp_update_user()` | `meta_input` | Booleans stored as the strings `'true'` / `'false'` |
| Comment | `wp_insert_comment()` / `wp_update_comment()` | `comment_meta` key in the data array | Booleans cast to `int` before writing |
| Site (multisite) | `wp_insert_site()` / `wp_update_site()` | `update_site_meta()` — already written at assignment | Meta write-through happens before `save()` |
| Product, Order, order items (WooCommerce) | the WC object's own `save()` | WC `update_meta_data()` at assignment, in memory | Props already written through to the WC object |

Custom table models follow their own SQL-based flow — see the [custom tables guide](../guides/custom-tables.md).

## Per-family save semantics

### Posts (Post, Page, Attachment)

- Insert vs. update is decided by the collected `ID`: `0` → `wp_insert_post()`, otherwise `wp_update_post()`.
- `#[Meta]` props are deferred: assignment only caches the value, and everything is written in one call via `meta_input`.
- After the post write, `PostRepository::save()` additionally calls `persist()` on relation source attributes — this is what makes `$post->categories` and `$post->tags` (both `#[PostTermsRelation]`) persist, via `wp_set_post_terms()` with `$append = false`. Because reading the relation lazily loads the current terms, every save re-assigns the post's categories and tags even when you never touched them.
- Model `persist_*` hooks run during prop collection, **before** the post is written. `Post::persist_featured_image_id()` calls `set_post_thumbnail()` at that point.

> [!WARNING]
> Because `persist_featured_image_id()` runs before `wp_insert_post()`, a featured image set on a **new** post is silently lost on the first save (the model's ID is still `0`). Save once, then set `featured_image_id` and save again. Details in the [custom post types guide](../guides/custom-post-types.md).

### Terms (Term, Category, PostTag, ProductCat)

- `save()` does **not** use the `data` bucket. It passes an explicit field list to `wp_insert_term()` / `wp_update_term()`: `name`, `slug`, `term_group` (from `$model->group`), `description`, `parent` (from `$model->parent_id`), and `alias_of`. `taxonomy_id`, `count`, and `filter` are never written.
- The taxonomy is `$model->taxonomy` when set, falling back to the repository's `taxonomy()`.
- `#[Meta]` props (on custom term model subclasses) are written one by one via `update_term_meta()` after the term write.
- On insert, the model's `id` is populated only by the post-save refresh — if the `wpify_model_refresh_model_after_save` filter returns `false`, an inserted term model keeps `id = 0`.
- Save failures wrap the underlying `WP_Error` — see [When saving fails](#when-saving-fails).

### Users

- `#[SourceObject]` keys have their `data.` prefix stripped, so `user_login`, `user_email`, etc. are passed bare to `wp_insert_user()` / `wp_update_user()`.
- `#[Meta]` props go into `meta_input`; boolean values are stored as the strings `'true'` / `'false'` and converted back to `bool` on read.
- `$user->password` is a write-only prop with no source attribute; `save()` reads it explicitly. On insert with an empty password, the repository generates one via `wp_generate_password( 24 )` — `wp_insert_user()` requires it.
- WordPress itself ignores `user_login` changes in `wp_update_user()`, so editing `$user->login` on an existing user silently does nothing.

### Comments

- All `#[SourceObject]` values go into the data array (`comment_ID`, `comment_post_ID`, …); `#[Meta]` props of custom subclasses are attached under the `comment_meta` key.
- Booleans in the data are cast to `int`, so `$comment->approved = true` is written as `comment_approved = 1`.
- The insert path uses the low-level `wp_insert_comment()` — no flood check, no validation, unlike `wp_new_comment()`.
- On insert, `$model->id` is assigned directly from the return value, even when the post-save refresh is filtered off — the only family that does this.
- `save()` throws on a `WP_Error` **or** on a `false` result.

### Site (multisite)

> [!IMPORTANT]
> Requires multisite. Every `SiteRepository` method that touches WordPress — including `save()` and `delete()` — is a PHP fatal error (`Call to undefined function`) on a single-site install. See the [multisite guide](../guides/multisite.md).

- `save()` strips `blog_id` from the data and renames `site_id` to `network_id` (the shape `wp_insert_site()` / `wp_update_site()` expect), then inserts or updates based on `$model->id`.
- `#[Meta]` props are written via `update_site_meta()` after the site write — but they were already written once at assignment time (below).
- Save failures wrap the underlying `WP_Error`.

> [!NOTE]
> Site meta is the one place where assignment writes to the database **immediately**: setting `$site->admin_email` calls `update_site_meta()` on the spot, before any `save()`. Every other WordPress family defers meta writes to `save()`. If site meta is unsupported (no `wp_blogmeta` table), writes are silently dropped.

### WooCommerce (Product, Order, order items)

> [!IMPORTANT]
> Requires WooCommerce. The repositories are registered unconditionally, but the first real call without WooCommerce active is a PHP fatal error (`Call to undefined function wc_get_product()`), not a catchable library exception. See the [WooCommerce guide](../guides/woocommerce.md).

- Assigning an `#[AccessorObject]` or `#[Meta]` prop writes through to the in-memory WC object immediately (`WC_Product::set_name()`, `update_meta_data()`, …). Nothing reaches the database yet.
- `save()` does not use the `data`/`meta` buckets at all: it runs the model's `persist_*` hooks, then calls the source object's own `save()` (`WC_Product::save()`, `WC_Order::save()`), which performs the actual database write.
- Insert vs. update is decided by `$model->source()->get_id()` — by the WC object, not the model.
- `OrderItemRepository::save()` refreshes the model but fires no save actions and skips the refresh filter, unlike the Product and Order repositories.

> [!WARNING]
> `create()` + `save()` alone cannot persist a WooCommerce model. `create()` attaches no WC source object, so prop assignments have nowhere to write through, and `save()` fatals with `Call to a member function get_id() on null` — the insert-vs-update check on `$model->source()` runs before the write. Attach a WC object first, then set props.

```php
use Wpify\Model\ProductRepository;

$products = $manager->get_repository( ProductRepository::class );
$product  = $products->create();
$product->source( new WC_Product_Simple() ); // attach the WC source object FIRST
$product->name = 'Dune — hardcover';         // now writes through to the WC_Product
$product = $products->save( $product );      // WC_Product::save() hits the database
echo $product->id;                           // result: 456
```

## Relations do not persist (with one exception)

Relation props (`ManyToOneRelation`, `ChildPostsRelation`, `TermPostsRelation`, `OrderItemsRelation`, …) are read-only views: assigning them caches a value on the model that no repository ever writes. To change a relation, persist the underlying foreign key (`$book->author_id = 7;`), not the relation prop. The full list is in the [relations guide](../guides/relations.md).

The exception is `PostTermRelation` / `PostTermsRelation`, which carry a `persist()` method — but only `PostRepository::save()` (and its Page/Attachment subclasses) calls it.

> [!WARNING]
> `Product::$categories` uses `#[PostTermsRelation]`, but `ProductRepository::save()` never calls relation `persist()` — assigning `$product->categories` and saving silently discards the change. Set `$product->category_ids` instead, which writes through to `WC_Product::set_category_ids()`.

## Deleting models

Every repository implements `delete( ModelInterface $model, bool $force_delete = true ): bool`, but only some honor the flag — WordPress has no trash for terms, users, or sites.

| Family | Delete call | `$force_delete` honored? | Notes |
|---|---|---|---|
| Post, Page, Attachment | `wp_delete_post()` / `wp_trash_post()` | Yes — `false` trashes | Default `true` deletes permanently |
| Term family | `wp_delete_term()` | No | Always permanent |
| User | `wp_delete_user()` | No | Requires `require_once ABSPATH . 'wp-admin/includes/user.php';` outside admin requests |
| Comment | `wp_delete_comment()` | Yes — `false` trashes | |
| Site | `wp_delete_site()` | No | Always permanent; multisite only |
| Product, Order, order items | the WC object's own `delete( $force_delete )` | Yes | Default `true` skips the trash — the opposite of WooCommerce admin behavior |

Passing `false` where the flag is honored moves the record to the trash instead of deleting it.

```php
$posts->delete( $book, false );  // result: true — wp_trash_post(), recoverable
$posts->delete( $book );         // result: true — wp_delete_post(), permanent
```

## When saving fails

Every `save()` throws `CouldNotSaveModelException` (a subclass of `Wpify\Model\Exceptions\ModelException`) when the underlying WordPress call fails. Term and Site saves attach the original `WP_Error` to the exception; User, Comment, Post, and WooCommerce saves throw with the message only, so `get_wp_error()` returns `null` for them.

```php
use Wpify\Model\CategoryRepository;
use Wpify\Model\Exceptions\CouldNotSaveModelException;

$categories = $manager->get_repository( CategoryRepository::class );
try {
	$categories->save( $categories->create( array( 'name' => 'Fantasy' ) ) );
} catch ( CouldNotSaveModelException $e ) {
	$e->getMessage();   // result: "A term with the name provided already exists…"
	$e->get_wp_error(); // result: WP_Error — attached for Term and Site saves only
}
```

Catch `Wpify\Model\Exceptions\ModelException` to handle every failure the library can throw in one place. The [troubleshooting guide](../guides/troubleshooting.md) maps each error message to its cause.

## Related

- [Architecture](architecture.md) — the model / repository / Manager mental model
- [Property resolution](property-resolution.md) — how lazy props, caching, and readonly enforcement work
- [Meta fields](../guides/meta-fields.md) — everything `#[Meta]`, including per-family write timing
- [Relations](../guides/relations.md) — every relation attribute and which ones persist
- [Custom post types](../guides/custom-post-types.md) — the full `Book` CRUD walkthrough
- [Custom tables](../guides/custom-tables.md) — persistence for custom table models
- [WooCommerce](../guides/woocommerce.md) · [Multisite](../guides/multisite.md)
- [Repository reference](../reference/repository.md) — the shared repository contract

## Custom-table transactions

`CustomTableRepository::transaction()` and the `Transaction` helper group database writes with rollback on exceptions and savepoint-based nesting. They do not roll back WordPress caches, in-memory models or hook side effects. See [transactions](../reference/transactions.md) before grouping writes across repositories.
