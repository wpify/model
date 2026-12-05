# Post models

You are on this page because you work with posts, pages, or media library items through wpify/model. These models wrap a `WP_Post` source object and are served by `PostRepository` (backed by `WP_Query` and the core post functions), with one repository subclass per post type.

Looking for `Category` or `PostTag`? Those are term models — see [Term models](term.md).

## Models and repositories

| Model | Repository | WP object | Storage |
|---|---|---|---|
| `Wpify\Model\Post` | `Wpify\Model\PostRepository` | `WP_Post` (`post_type = post`) | `wp_posts` + `wp_postmeta` |
| `Wpify\Model\Page` | `Wpify\Model\PageRepository` | `WP_Post` (`post_type = page`) | `wp_posts` + `wp_postmeta` |
| `Wpify\Model\Attachment` | `Wpify\Model\AttachmentRepository` | `WP_Post` (`post_type = attachment`) | `wp_posts` + `wp_postmeta` (files on disk are not managed) |

All three repositories are registered by the Manager's constructor — see [Manager](../manager.md). `PageRepository` and `AttachmentRepository` extend `PostRepository` and override only `model()` and `post_types()`; every method documented below behaves identically on all three. The `@method` docblocks on the subclasses are IDE typing hints only — no `__call` magic is involved. To model your own custom post type the same way, see the [custom post types guide](../../guides/custom-post-types.md).

## Properties

All properties resolve lazily through the flow described in [property resolution](../../concepts/property-resolution.md): cached value → `get_*` method → source attribute → type coercion. The source attributes themselves are documented on the [attributes reference](../attributes.md).

### Post

| Property | Type | Source | Notes |
|---|---|---|---|
| `$id` | `int` | `#[SourceObject( 'ID' )]` | `0` while unsaved; decides insert vs. update on save |
| `$author_id` | `int` | `#[SourceObject( 'post_author' )]` | Persisted as `post_author` |
| `$author` | `?User` | `#[ManyToOneRelation( 'author_id' )]` | Read-only; loaded via `UserRepository` |
| `$post_date` | `string` | `#[SourceObject]` | Read-only; not persisted |
| `$post_date_gmt` | `string` | `#[SourceObject]` | Read-only; not persisted |
| `$content` | `string` | `#[SourceObject( 'post_content' )]` | Raw DB value — `the_content` filters not applied |
| `$title` | `string` | `#[SourceObject( 'post_title' )]` | Raw DB value — `the_title` filters not applied |
| `$excerpt` | `string` | `#[SourceObject( 'post_excerpt' )]` | Raw stored excerpt |
| `$rendered_excerpt` | `string` | `get_rendered_excerpt()` | Filtered/generated excerpt via `get_the_excerpt()`; not persisted |
| `$post_status` | `string` | `#[SourceObject]` | Default `'publish'` |
| `$comment_status` | `string` | `#[SourceObject]` | Default `'open'` |
| `$ping_status` | `string` | `#[SourceObject]` | Default `'open'` |
| `$password` | `string` | `#[SourceObject( 'post_password' )]` | Persisted as `post_password` |
| `$slug` | `string` | `#[SourceObject( 'post_name' )]` | Persisted as `post_name` |
| `$to_ping` | `string` | `#[SourceObject]` | URLs queued to be pinged |
| `$pinged` | `string` | `#[SourceObject]` | URLs already pinged |
| `$post_modified` | `string` | `#[SourceObject]` | Read-only; not persisted |
| `$post_modified_gmt` | `string` | `#[SourceObject]` | Read-only; not persisted |
| `$content_filtered` | `string` | `#[SourceObject( 'post_content_filtered' )]` | Read-only; not persisted |
| `$parent_id` | *(untyped)* | `#[SourceObject( 'post_parent' )]` | No declared PHP type, so the resolver falls back to `string` — comes back as a numeric string, not an `int` |
| `$parent` | `?Post` | `#[ManyToOneRelation( 'parent_id' )]` | Settable but never persisted — set `$parent_id` instead |
| `$top_parent` | `?Post` | `#[TopLevelPostParentRelation]` | Last ancestor via `get_ancestors()`; not persisted |
| `$children` | `array` (`Post[]`) | `#[ChildPostsRelation]` | `find_child_posts_of()` query on first read; not persisted |
| `$guid` | `string` | `#[SourceObject]` | Feed GUID, not necessarily a URL |
| `$menu_order` | `int` | `#[SourceObject]` | Ordering field |
| `$post_type` | `string` | `#[SourceObject]` | Set automatically by `create()` from the repository |
| `$mime_type` | `string` | `#[SourceObject( 'post_mime_type' )]` | Meaningful for attachments |
| `$comment_count` | `int` | `#[SourceObject]` | Read-only; not persisted |
| `$filter` | `string` | `#[SourceObject]` | Read-only; sanitization level, not a DB field |
| `$permalink` | `string` | `get_permalink()` | Read-only; `get_permalink( $id )` |
| `$featured_image_id` | `int` | `get_featured_image_id()` | Reads `get_post_thumbnail_id()`; persisted via `persist_featured_image_id()` → `set_post_thumbnail()` |
| `$featured_image` | `?Attachment` | `#[ManyToOneRelation( 'featured_image_id' )]` | Read-only; loaded via `AttachmentRepository` |
| `$page_template` | `string` | `#[Meta( '_wp_page_template' )]` | Post meta; written via `meta_input` on save |
| `$categories` | `array` (`Category[]`) | `#[PostTermsRelation( target_entity: Category::class )]` | Persisted on save via `wp_set_post_terms()` |
| `$tags` | `array` (`PostTag[]`) | `#[PostTermsRelation( target_entity: PostTag::class )]` | Persisted on save via `wp_set_post_terms()` |

Beyond the inherited [Model](../model.md) API, `Post` declares four public methods backing lazy properties: `get_permalink(): string`, `get_featured_image_id(): int`, `get_rendered_excerpt()`, and `persist_featured_image_id( int $featured_image_id ): void` (called automatically during save).

> [!NOTE]
> All four date properties (`post_date`, `post_date_gmt`, `post_modified`, `post_modified_gmt`) are `#[ReadOnlyProperty]` and skipped on save — you cannot schedule or backdate a post through this model.

### Page

`Page extends Post` — inherits all its properties and methods and adds nothing; it exists as a distinct class so the Manager maps it to `PageRepository` (`post_type = page`). Since pages are hierarchical, `$parent`, `$top_parent`, and `$children` are genuinely useful here, and `$page_template` holds the page's template file.

> [!NOTE]
> `$categories` and `$tags` exist on `Page` (inherited) even though core pages are not registered for those taxonomies. Reading them runs the term query anyway and returns an empty array; assigning non-empty values still triggers `wp_set_post_terms()` on save.

### Attachment

`Attachment extends Post` — inherits all its properties and adds:

| Property | Type | Source | Notes |
|---|---|---|---|
| `$file` | `string` | `#[Meta( '_wp_attached_file' )]` | Relative path under the uploads directory |
| `$metadata` | `?array` | `#[Meta( '_wp_attachment_metadata' )]` | WP's unserialized size/dimension array |
| `$alt` | `?string` | `#[Meta( '_wp_attachment_image_alt' )]` | Image alt text |
| `$url` | `string` | `get_url()` | `wp_get_attachment_url( $id )`; settable but never persisted |

`Attachment` declares one method, `get_url()`, backing the `$url` property. The inherited `$mime_type` property carries the attachment's MIME type.

> [!NOTE]
> `$file`, `$metadata`, and `$alt` are declared without default values, so their recorded default is `null`. Missing meta resolves to `''` for the non-nullable `$file` and to `null` for the nullable `$metadata` and `$alt`.

## Repository methods

`PostRepository` extends the abstract `Repository`; the shared contract — `create()` hydration, `resolve_property()`, type coercion, `collect_persistable_props()` — is documented once on the [Repository reference](../repository.md). Everything below is what `PostRepository` adds or specializes.

All snippets assume a repository obtained from the Manager:

```php
use Wpify\Model\Manager;
use Wpify\Model\PostRepository;

$manager = new Manager();
$posts   = $manager->get_repository( PostRepository::class );
```

#### `get( mixed $source ): ?Post`

Loads one post. Resolution order: a `Post` instance is returned as-is → `WP_Post` object → any numeric value (`int` or numeric string, per `is_numeric()`) as an ID via `get_post()` → string as slug via `get_posts( array( 'name' => ... ) )` restricted to the repository's post types → string as URL via `url_to_postid()`. The ID check runs before the slug lookup, so a numeric string like `'2024'` is treated as an ID and a post with a purely numeric slug can never be fetched by slug. Returns `null` when nothing matches — it never throws for a missing post.

```php
$post = $posts->get( 42 );
$post = $posts->get( 'hello-world' );
$post = $posts->get( 'https://example.com/hello-world/' );
// result: ?Post — null when no post matches
```

#### `post_types(): array`

Returns the post types this repository queries — `array( 'post' )` here, `array( 'page' )` on `PageRepository`, `array( 'attachment' )` on `AttachmentRepository`. This is the override point for [custom post type repositories](../../guides/custom-post-types.md); an override must `return` the array.

```php
$types = $posts->post_types();
// result: array( 'post' )
```

#### `create( array $data = array() ): Post`

Builds an in-memory model, assigns each `$data` key through `__set`, and sets `$post_type` from the repository's single post type. Nothing is written to the database until you call `save()`. Throws `CouldNotSaveModelException` when `post_types()` returns anything other than exactly one type.

```php
$draft = $posts->create( array(
	'title'       => 'Hello',
	'post_status' => 'draft',
) );
// result: unsaved Post — $draft->id === 0, $draft->post_type === 'post'
```

#### `save( ModelInterface $model ): Post`

Persists the model: calls `wp_insert_post()` when `$model->id` is `0`, otherwise `wp_update_post()`, passing all writable `#[SourceObject]` props as post fields and all `#[Meta]` props as `meta_input`. See [Behavior notes](#behavior-notes) for the full step list. Throws `CouldNotSaveModelException` when WordPress returns a `WP_Error`.

```php
$draft->content = 'Body text.';
$saved = $posts->save( $draft );
// result: wp_insert_post() ran — $saved->id > 0, model refreshed from DB
```

#### `delete( ModelInterface $model, bool $force_delete = true ): bool`

Deletes the post — `wp_delete_post( $id, true )` by default, or `wp_trash_post( $id )` when `$force_delete` is `false`. Returns boolean success.

```php
$posts->delete( $post, false );  // wp_trash_post() — recoverable
$posts->delete( $post );         // result: true — wp_delete_post(), bypasses trash
```

#### `find( array $args = array() ): array`

Runs `new WP_Query( $args )` — every [`WP_Query` argument](https://developer.wordpress.org/reference/classes/wp_query/) passes through — with the defaults `post_type => $this->post_types()`, `post_status => 'any'`, and `posts_per_page => -1`, then maps each result to a model. The query object is stored on the repository instance for `get_pagination()`.

```php
$drafts = $posts->find( array( 'post_status' => 'draft' ) );
// result: Post[] — every draft, unpaginated
```

#### `find_without_pagination( array $args = array() ): array`

Same defaults as `find()` but backed by `get_posts()` instead of a stored `WP_Query` — it does not feed `get_pagination()`. Useful when you want to avoid touching the main loop state.

```php
$all = $posts->find_without_pagination( array( 'author' => 1 ) );
// result: Post[]; get_pagination() is NOT usable after this call
```

#### `find_paginated( array $args = array() ): array`

Like `find()` but adds the default `paged => get_query_var( 'paged' ) ?: 1` and returns an array with keys `items` (the models), `pagination` (see `get_pagination()`), and `paginate_link` — singular — holding the rendered `paginate_links()` output.

```php
$result = $posts->find_paginated( array( 'posts_per_page' => 10 ) );
$page_of_posts = $result['items'];
$total_pages   = $result['pagination']['total_pages'];
echo $result['paginate_link'];
// result: 10 Post models + pagination metadata + rendered page links
```

#### `find_all( array $args = array() ): array`

`find()` with `posts_per_page => -1` and `post_status => 'any'` — every post of the repository's type, in any status.

```php
$everything = $posts->find_all();
// result: Post[] incl. drafts, pending, private, future
```

#### `find_published( array $args = array() ): array`

`find()` with `post_status => 'publish'` and `posts_per_page => -1` — the variant to use for front-end listings.

```php
$published = $posts->find_published();
// result: Post[] — published posts only
```

#### `find_all_by_term( ModelInterface $model ): array`

Takes a term model, resolves its repository through the Manager, and runs `find()` with a `tax_query` on `term_id`. Throws `IncorrectRepositoryException` when the term model's repository has no `taxonomy()` method. This is the query behind `#[TermPostsRelation]` props such as `Category::$posts`.

```php
use Wpify\Model\CategoryRepository;

$news = $manager->get_repository( CategoryRepository::class )->get( 'news' );
$news_posts = $posts->find_all_by_term( $news );
// result: Post[] assigned to the 'news' category (post_status 'any')
```

#### `find_child_posts_of( ModelInterface $model ): array`

`find( array( 'post_parent' => $model->id ) )` — the query behind the `#[ChildPostsRelation]` `$children` property.

```php
$children = $posts->find_child_posts_of( $post );
// result: Post[] whose post_parent is $post->id
```

#### `find_by_ids( array $ids, array $args = array() ): array`

`find()` with `post__in => $ids` merged over `$args` (the `post__in` always wins). Results follow `WP_Query`'s default date ordering, not the order of the given IDs — pass `'orderby' => 'post__in'` to preserve it.

```php
$picked = $posts->find_by_ids( array( 12, 7, 42 ), array( 'orderby' => 'post__in' ) );
// result: Post[] in the order 12, 7, 42
```

#### `get_pagination(): array`

Reads the `WP_Query` stored by the last `find()`/`find_paginated()` on this repository instance and returns `found_posts`, `current_page`, `total_pages`, and `per_page`. Calling it before any such query is a fatal error — see [Gotchas](#gotchas).

```php
$posts->find( array( 'posts_per_page' => 10, 'paged' => 2 ) );
$pagination = $posts->get_pagination();
// result: array( 'found_posts' => 57, 'current_page' => 2, 'total_pages' => 6, 'per_page' => 10 )
```

#### `get_paginate_links( array $args = array() ): array|string|null`

Runs WordPress's `paginate_links()` with `total` and `current` prefilled from `get_pagination()` — same precondition: a `find()`/`find_paginated()` must have run first.

```php
$posts->find( array( 'posts_per_page' => 10 ) );
echo $posts->get_paginate_links();
// result: the paginate_links() HTML for the last query
```

#### `assign_post_to_term( ModelInterface $model, array $terms, bool $append = false ): void`

Groups the given term models by their `taxonomy` property and calls `wp_set_post_terms()` once per taxonomy. With `$append = false` (the default) the post's existing terms in each affected taxonomy are replaced. This is also what `#[PostTermsRelation]` calls during `save()` for `$categories` and `$tags`.

```php
use Wpify\Model\PostTagRepository;

$tag = $manager->get_repository( PostTagRepository::class )->get( 'featured' );
$posts->assign_post_to_term( $post, array( $tag ) );
// result: wp_set_post_terms( $post->id, array( $tag->id ), 'post_tag', false )
```

## Behavior notes

- `save()` runs these steps in order:
  1. `collect_persistable_props()` walks every non-readonly prop: props with a `persist_*` method on the model are called immediately as a side effect (for `Post` that is `persist_featured_image_id()` → `set_post_thumbnail()`); `#[SourceObject]` values are collected into the post data array; `#[Meta]` values into `meta_input`. Reading each collected value triggers lazy resolution, so a save round-trips every `#[SourceObject]`, `#[Meta]`, `persist_*`-backed, and (in step 3) `#[PostTermsRelation]` prop; other relation props (`$children`, `$parent`, `$top_parent`) and plain method-backed props (`$rendered_excerpt`, `Attachment::$url`) are never read during save — values set on them are silently ignored.
  2. `$data['ID'] > 0` → `wp_update_post( $data, true )`; otherwise `wp_insert_post( $data, true )`. A `WP_Error` result becomes a `CouldNotSaveModelException`.
  3. Every writable prop whose source attribute has a `persist()` method is persisted — in practice `#[PostTermsRelation]` for `$categories` and `$tags`, which calls `assign_post_to_term()` → `wp_set_post_terms()`.
  4. Unless the filter `wpify_model_refresh_model_after_save` returns `false`, the model is refreshed from `get_post()` — all cached prop values are dropped and DB state wins.
  5. The action `wpify_model_repository_save_insert` or `wpify_model_repository_save_update` fires with `( $model, $repository )`.
- Property values are resolved lazily and cached per model instance; relation props (`$children`, `$categories`, `$author`, ...) run live DB queries on first read. `unset( $post->prop )` or `$post->refresh()` invalidates the cache. See [persistence](../../concepts/persistence.md) for how this compares across model families.
- `$content` and `$title` are raw DB values; only `$rendered_excerpt` runs through WordPress filters. Apply `the_content`/`the_title` filters yourself when rendering.
- Hooks fired by this family: filter `wpify_model_refresh_model_after_save( bool $refresh, ModelInterface $model, Repository $repository )`; actions `wpify_model_repository_save_insert` / `wpify_model_repository_save_update` `( ModelInterface $model, Repository $repository )`.

## Gotchas

> [!WARNING]
> **A featured image set on a new post is silently lost on first save.** `collect_persistable_props()` calls `persist_featured_image_id()` → `set_post_thumbnail( $id, ... )` *before* `wp_insert_post()` runs, while `$model->id` is still `0`. Fix: save once to obtain an ID, then set `$post->featured_image_id` and save again. Updates to existing posts are unaffected.

> [!WARNING]
> **Categories and tags are re-assigned on every save.** The save loop calls `PostTermsRelation::persist()` for `$categories` and `$tags` even when you never touched them — the lazy read loads the current terms and re-writes them with `wp_set_post_terms( ..., $append = false )`. Any term changes made by other code between load and save are overwritten. (When a relation prop resolves to an empty array, no `wp_set_post_terms()` call is made for it.)

> [!WARNING]
> **`get_pagination()` and `get_paginate_links()` fatal before any query.** The stored `WP_Query` property is uninitialized until `find()` or `find_paginated()` runs on that repository instance, so calling either getter first raises a PHP `Error` ("typed property ... must not be accessed before initialization"). `find_without_pagination()` does not count. Fix: always query first on the same instance.

> [!NOTE]
> Every `find*` variant defaults to `post_status => 'any'` — drafts, pending, private, and future posts come back by default. Use `find_published()` (or pass `post_status` yourself) for front-end output. See the [querying guide](../../guides/querying.md) for per-family defaults.

> [!NOTE]
> `find_paginated()` returns the rendered links under the singular key `paginate_link`, not `paginate_links`.

> [!WARNING]
> **`AttachmentRepository::save()` does not create real attachments.** It goes through `wp_insert_post()`/`wp_update_post()`, never `wp_insert_attachment()` or `wp_generate_attachment_metadata()` — no file sideloading, no thumbnail generation. Use it to read and update existing attachments (alt text, metadata, parent); create new media through WordPress's own upload APIs.

> [!NOTE]
> Attachment `find*` calls likely return nothing with the default `post_status => 'any'`, because attachments use the internal `inherit` status, which `WP_Query`'s `'any'` excludes. Pass `array( 'post_status' => 'inherit' )` to `find()`/`find_all()` on `AttachmentRepository`. `get()` by ID is unaffected.

- `$parent` is settable but setting it does not persist — set `$parent_id` instead. `$parent_id` has no declared PHP type, so the resolver falls back to the `string` type and coerces the value with `strval()` — it comes back as a numeric string (`'5'`, not `5`), so strict comparisons like `$post->parent_id === 0` silently fail; use `==` or cast to `int` first.
- `#[ReadOnlyProperty]` throws only once a non-empty value is already cached, and array-style writes (`$post['permalink'] = ...`) bypass the check entirely — see [property resolution](../../concepts/property-resolution.md).
- `find_by_ids()` does not preserve the given ID order — pass `'orderby' => 'post__in'`.
- `get()` never throws for a missing post; it returns `null`. Numeric strings resolve as IDs; other strings try slug first, then URL.
- `create()` throws `CouldNotSaveModelException` on a repository subclass whose `post_types()` returns zero or multiple types.
