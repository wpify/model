# Querying models

After this page you can fetch any model — one by ID, slug, or URL, many by arbitrary query arguments, or a paginated batch — from every repository family the library ships.

**Prerequisites:** [Installation](../getting-started/installation.md), [Architecture](../concepts/architecture.md). The examples reuse the bookstore domain: `Book`/`BookRepository` from the [custom post types guide](custom-post-types.md) and `Genre`/`GenreRepository` from the [custom taxonomies guide](custom-taxonomies.md). Every call shown works identically on the built-in `PostRepository`, `CategoryRepository`, and friends.

All snippets assume this setup — one shared Manager with the custom repositories registered.

```php
use Wpify\Model\Manager;
use Wpify\Model\UserRepository;

$manager = new Manager( new BookRepository(), new GenreRepository() );
$books   = $manager->get_repository( BookRepository::class );
$genres  = $manager->get_repository( GenreRepository::class );
$users   = $manager->get_repository( UserRepository::class );
```

## Getting one model with `get()`

Every repository has `get( mixed $source ): ?ModelInterface`. It accepts an ID, the native WordPress object, a model instance (returned unchanged — safe to call idempotently), and per family one or more string lookups. It returns `null` when nothing matches — it never throws for a missing record.

```php
$book = $books->get( 42 );                                   // by ID
$book = $books->get( 'dune' );                               // by slug
$book = $books->get( 'https://example.com/book/dune/' );     // by URL
// result: ?Book — null when nothing matches
```

At the WordPress layer, a numeric input runs `get_post()`, a string tries a slug lookup via `get_posts()` first and then `url_to_postid()`.

What `get()` accepts per family:

| Repository | ID / native object | String input semantics |
|---|---|---|
| `PostRepository` (+ `PageRepository`, `AttachmentRepository`, custom CPT repositories) | ID, `WP_Post` | slug (within the repository's post types), then URL |
| `TermRepository` (+ `CategoryRepository`, `PostTagRepository`, custom taxonomy repositories) | ID, `WP_Term` | slug, then term name |
| `UserRepository` | ID, `WP_User` | login, then email, then nicename |
| `CommentRepository` | ID, `WP_Comment` | — (`get_comment()` handles IDs and objects only) |
| `SiteRepository` | ID, `WP_Site` | — |
| `MenuRepository` | ID, `WP_Term` | registered theme location key first, then slug or name — see the [menus guide](menus.md) |
| `ProductRepository` | ID, `WC_Product` | SKU, then product slug |
| `OrderRepository` | ID, `WC_Order` | order key |
| `CustomTableRepository` subclasses | primary key value, raw row object | — see the [custom tables guide](custom-tables.md) |

> [!IMPORTANT]
> `ProductRepository` and `OrderRepository` require WooCommerce to be active, and `SiteRepository` requires multisite — their query methods call `wc_get_product()`/`wc_get_orders()`/`get_sites()`, which are undefined otherwise and fatal. See the [WooCommerce](woocommerce.md) and [multisite](multisite.md) guides.

Numeric input is tried as an ID first; the string lookups (slug, login, SKU, …) run only as a fallback when no record with that ID exists. So `get( '123' )` does find a post slugged `'123'`, a user with login `'123'`, or a product with SKU `'123'` — but an existing record with ID 123 always shadows it. Here is the same call on the user family, which resolves strings differently.

```php
$user = $users->get( 'daniel@example.com' );
// result: ?User — tried as login first, then email, then nicename
```

> [!NOTE]
> `TermRepository::get( 0 )` does not return `null`: `get_term( 0 )` returns a `WP_Error`, which the repository wraps as the model's source, so you get a `Term` model whose properties all resolve to defaults (`id === 0`). Guard IDs before calling `get()` on term repositories.

## Filtering with `find()`

Every repository's `find( array $args = array() )` is a thin wrapper: your arguments are passed through to the underlying WordPress query API unchanged, with only the defaults below merged in. Anything `WP_Query`, `get_terms()`, `get_users()`, `get_comments()`, or `get_sites()` understands works here verbatim.

| Family | Args passed to | Defaults merged by `find()` |
|---|---|---|
| Post family (`PostRepository` + subclasses) | `WP_Query` | `post_type` → the repository's `post_types()`, `post_status => 'any'`, `posts_per_page => -1` |
| Term family (`TermRepository` + subclasses) | `get_terms()` (`WP_Term_Query`) | `taxonomy` → the repository's `taxonomy()` |
| `UserRepository` | `get_users()` (`WP_User_Query`) | none |
| `CommentRepository` | `get_comments()` (`WP_Comment_Query`) | none |
| `SiteRepository` | `get_sites()` (`WP_Site_Query`) | none |
| `ProductRepository` | `wc_get_products()` | none |
| `OrderRepository` | `wc_get_orders()` | none |
| `CustomTableRepository` subclasses | its own SQL builder with an array where-syntax | see the [custom tables guide](custom-tables.md) |

A post-family `find()` runs a real `WP_Query` loop (`have_posts()`/`the_post()`, followed by `wp_reset_postdata()`) and maps each `WP_Post` to a model.

```php
$recent = $books->find( array(
	'posts_per_page' => 10,
	'orderby'        => 'date',
	'order'          => 'DESC',
) );
// result: Book[] — the 10 newest books, drafts included
```

> [!WARNING]
> Post-family `find()` defaults to `post_status => 'any'` and `posts_per_page => -1`. A bare `find()` returns **every** book — drafts, pending, private, and scheduled included — in one unbounded query. For public-facing listings use `find_published()` or pass `post_status => 'publish'` explicitly, and always cap `posts_per_page`.

Term-family `find()` calls `get_terms()`, which keeps WordPress's own `hide_empty => true` default.

```php
$all_genres = $genres->find( array( 'hide_empty' => false ) );
// result: Genre[] — including genres no book is assigned to
```

> [!NOTE]
> Term queries hide empty terms by default: a bare `find()` on a term repository silently omits every term with no assigned posts. Pass `hide_empty => false` (or call `find_all()`, which does it for you) to get them all. The same default hides empty terms in `find_by_ids()`.

The families without changed defaults behave exactly like the WordPress function they wrap. For example, user queries take `WP_User_Query` arguments.

```php
$editors = $users->find( array( 'role' => 'editor' ) );
// result: User[] — via get_users( array( 'role' => 'editor' ) )
```

## Convenience finders

Beyond `find()`, each family ships named finders for the common cases. Only the methods listed below exist — they differ per family.

Post family (`PostRepository`, `PageRepository`, `AttachmentRepository`, and your CPT repositories):

| Method | Behavior |
|---|---|
| `find_all( array $args = array() )` | `find()` with `posts_per_page => -1`, `post_status => 'any'` — **includes drafts** |
| `find_published( array $args = array() )` | `find()` with `post_status => 'publish'`, `posts_per_page => -1` |
| `find_paginated( array $args = array() )` | Paged `WP_Query`; see [Pagination](#pagination) |
| `find_without_pagination( array $args = array() )` | Same defaults as `find()` but via `get_posts()` — does **not** feed `get_pagination()` |
| `find_by_ids( array $ids, array $args = array() )` | `find()` with `post__in => $ids`; results come back in `WP_Query` default order (date), not ID order, unless you pass `orderby => 'post__in'` |
| `find_all_by_term( ModelInterface $model )` | Posts assigned to the given **term model**, via a `tax_query` on `term_id` |
| `find_child_posts_of( ModelInterface $model )` | `find()` with `post_parent` set to the model's ID |

Term family (`TermRepository`, `CategoryRepository`, `PostTagRepository`, `ProductCatRepository`, and your taxonomy repositories):

| Method | Behavior |
|---|---|
| `find_all( array $args = array() )` | `find()` with `hide_empty => false` — includes empty terms |
| `find_not_empty( array $args = array() )` | `find()` with `hide_empty => true` |
| `find_children_of( int $parent_id = 0, array $args = array() )` | `find()` with `child_of => $parent_id` — recursive, so grandchildren are included; returns `array()` without querying when `$parent_id <= 0` |
| `find_terms_of_post( int $post_id )` | `get_the_terms( $post_id, taxonomy )` mapped to models |
| `find_child_terms_of( ModelInterface $model )` | Descendants of the given term model, with `hide_empty => false` |
| `find_by_ids( array $ids, array $args = array() )` | `find()` with `include => $ids` — subject to the `hide_empty` default |

Other families:

| Repository | Finders |
|---|---|
| `UserRepository` | `find_all( $args )` (alias of `find()`), `find_by_ids( array $ids )` — note: no second `$args` parameter |
| `CommentRepository` | `find_all( $args )` (alias), `find_by_post_id( int $post_id )`, `find_by_ids( array $ids, array $args = array() )` |
| `SiteRepository` | `find_all( $args )` (alias), `find_by_ids( array $ids )` — no second `$args` parameter |
| `ProductRepository` | `find_all( $args )` (adds `limit => -1`), `find_by_ids( array $ids, array $args = array() )` (also adds `limit => -1`), `find_all_by_term( $product_cat_model )` |
| `OrderRepository` | `find_all( $args )` (adds `limit => -1`), `find_by_ids( array $ids )` — fetches per ID, so ID order is preserved |
| `CustomTableRepository` | `find_all( $args )` (alias of `find()`), `find_by_ids( array $ids )` — see the [custom tables guide](custom-tables.md) |

> [!NOTE]
> The WooCommerce order-item repositories (`OrderItemRepository` and its line/fee/shipping subclasses) deliberately return empty arrays from all `find*` methods — get items through an `Order` model instead. See the [WooCommerce guide](woocommerce.md).

The public-listing counterpart to the permissive `find_all()` is `find_published()`.

```php
$published = $books->find_published( array( 'posts_per_page' => 20 ) );
// result: Book[] — post_status 'publish' only
```

And the term-side mirror image: `find_all()` is the permissive one there.

```php
$every_genre = $genres->find_all();
// result: Genre[] — empty genres included (get_terms with hide_empty => false)
```

## Pagination

Pagination exists on the post family only. `find_paginated()` runs a paged `WP_Query` (defaulting `paged` to the `paged` query var, or `1`) and returns the items together with the pagination state and rendered links.

```php
$result = $books->find_paginated( array( 'posts_per_page' => 12 ) );

foreach ( $result['items'] as $book ) {
	echo $book->title;
}
echo $result['paginate_link'];
// result: array{ items: Book[], pagination: array, paginate_link: array|string|null }
```

> [!NOTE]
> The links key is the singular **`paginate_link`** — not `paginate_links`. It holds the output of WordPress's `paginate_links()`.

After any `find()` or `find_paginated()` call, the repository keeps the `WP_Query` instance, and `get_pagination()` reads the totals from it.

```php
$books->find( array( 'posts_per_page' => 12, 'paged' => 2 ) );
$pagination = $books->get_pagination();
// result: array( 'found_posts' => 138, 'current_page' => 2, 'total_pages' => 12, 'per_page' => 12 )
```

> [!WARNING]
> Calling `get_pagination()` or `get_paginate_links()` before any `find()`/`find_paginated()` on that repository instance throws a PHP `Error` (typed property … must not be accessed before initialization) — not a library exception — and is fatal unless you catch `\Error`. Call a finder first. `find_without_pagination()` does not count — it uses `get_posts()` and never stores a query.

`get_paginate_links( array $args = array() )` wraps WordPress's `paginate_links()`, defaulting `total` and `current` from `get_pagination()`; pass `type => 'array'` to get individual link strings.

```php
$links = $books->get_paginate_links( array( 'type' => 'array' ) );
// result: array of pagination link HTML strings
```

## Counting

There is no dedicated `count()` method. On the post family, run a cheap limited `find()` and read `found_posts` — `WP_Query` counts all matching rows regardless of the page size.

```php
$books->find( array( 'posts_per_page' => 1 ) );
$total = $books->get_pagination()['found_posts'];
// result: 138 — all matching books, not just the one fetched
```

For every other family, count the result of a finder in PHP.

```php
$genre_count = count( $genres->find_all() );
// result: 12
```

## Related

- [Custom post types](custom-post-types.md) — the `Book` model and repository used above
- [Custom taxonomies](custom-taxonomies.md) — the `Genre` model and repository
- [Custom tables](custom-tables.md) — the array where-syntax for table queries
- [Relations](relations.md) — querying through model relations instead of finders
- [WooCommerce](woocommerce.md), [Menus](menus.md), [Multisite](multisite.md) — family-specific querying details
- [Repository reference](../reference/repository.md) — the shared repository contract
- Family references: [Post](../reference/models/post.md), [Term](../reference/models/term.md), [User](../reference/models/user.md), [Comment](../reference/models/comment.md), [Site](../reference/models/site.md), [Product](../reference/models/product.md), [Order](../reference/models/order.md)
