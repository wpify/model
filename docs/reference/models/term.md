# Term models

You are here because you work with taxonomy terms — categories, tags, or terms of a custom taxonomy — as models. These models wrap a `WP_Term` source object and are served by `TermRepository` and its taxonomy-bound subclasses.

> [!NOTE]
> `Term` implements `Wpify\Model\Interfaces\TermModelInterface`, an empty marker interface extending `ModelInterface`. Use it to type-hint "any term model" (built-in or custom) without committing to a concrete class.

## Models and repositories

| Model | Repository | WP object | Storage |
|---|---|---|---|
| `Wpify\Model\Term` | `Wpify\Model\TermRepository` (taxonomy: `''` — all taxonomies) | `WP_Term` | `wp_terms` + `wp_term_taxonomy` |
| `Wpify\Model\Category` | `Wpify\Model\CategoryRepository` (taxonomy: `category`) | `WP_Term` | `wp_terms` + `wp_term_taxonomy` |
| `Wpify\Model\PostTag` | `Wpify\Model\PostTagRepository` (taxonomy: `post_tag`) | `WP_Term` | `wp_terms` + `wp_term_taxonomy` |

Term meta declared via `#[Meta]` on model subclasses is stored in `wp_termmeta`. The base `Term` model declares no `#[Meta]` properties.

For custom taxonomies, subclass `Term` and `TermRepository` and override `taxonomy()` — see the [custom taxonomies guide](../../guides/custom-taxonomies.md). WooCommerce product categories follow the same pattern with `ProductCat`/`ProductCatRepository` — see [Product models](product.md).

## Properties

### Term

| Property | Type | Source | Notes |
|---|---|---|---|
| `id` | `int` | `#[SourceObject( 'term_id' )]` | Default `0`; decides insert vs update on save |
| `name` | `string` | `#[SourceObject( 'name' )]` | Persisted |
| `slug` | `string` | `#[SourceObject( 'slug' )]` | Persisted |
| `group` | `int` | `#[SourceObject( 'term_group' )]` | Persisted as `term_group` |
| `taxonomy_id` | `int` | `#[SourceObject( 'term_taxonomy_id' )]` | Never persisted |
| `taxonomy` | `string` | `#[SourceObject( 'taxonomy' )]` | Picks the taxonomy on save/delete; falls back to the repository's `taxonomy()` when empty |
| `description` | `string` | `#[SourceObject( 'description' )]` | Persisted |
| `parent_id` | `int` | `#[SourceObject( 'parent' )]` | Persisted as `parent` |
| `parent` | `?Term` | `#[ManyToOneRelation( 'parent_id' )]` | Lazy; `null` when `parent_id` is `0`; not persisted |
| `top_parent` | `?Term` | `#[TopLevelTermParentRelation]` | Lazy; `null` when the term has no ancestors |
| `children` | `array` (`Term[]`) | `#[ChildTermsRelation]` | Lazy; all descendants, not just direct children |
| `count` | `int` | `#[SourceObject( 'count' )]` | WordPress's cached object count; never persisted |
| `filter` | `string` | `#[SourceObject( 'filter' )]` | Sanitization level, not a database field; never persisted |
| `permalink` | `string` | getter `get_permalink()` + `#[ReadOnlyProperty]` | `get_term_link( $id, $taxonomy )` |
| `alias_of` | `string` | *(none — write-only)* | Only consumed by `save()` as the `alias_of` argument to `wp_insert_term()`/`wp_update_term()` |

All properties resolve lazily on first read and are cached per model instance — see [property resolution](../../concepts/property-resolution.md). To load a related model, set `parent_id`; assigning `parent` directly is never persisted.

`top_parent` resolves through `get_ancestors( $id, $repository->taxonomy(), 'taxonomy' )` — it uses the **repository's** taxonomy, not the model's `taxonomy` property, so it only returns useful results through a taxonomy-bound repository subclass such as `CategoryRepository`.

> [!WARNING]
> Reading `permalink` on an unsaved or nonexistent term is a fatal error, not an empty string: `get_term_link()` returns a `WP_Error`, and coercing it to the declared `string` type throws. Read `permalink` only after the term exists in the database.

### Category and PostTag

`Category extends Term` and `PostTag extends Term` — each inherits all `Term` properties and adds exactly one:

| Property | Type | Source | Notes |
|---|---|---|---|
| `posts` | `array` (`Post[]`) | `#[TermPostsRelation( Post::class )]` | Lazy read-only view; not persisted |

The `posts` relation runs a `WP_Query` (`tax_query` on `term_id`) through `PostRepository`, so it returns only `post_type = post` items — with `post_status => 'any'` and no pagination. It can be a big query; count posts another way on large sites.

```php
use Wpify\Model\CategoryRepository;

$news = $manager->get_repository( CategoryRepository::class )->get( 'news' );
echo count( $news->posts ); // result: 42 (all statuses, unpaginated)
```

> [!NOTE]
> Tags are non-hierarchical in WordPress, so `PostTag` inherits `parent`, `top_parent`, and `children` but they are meaningless for real tags — `parent_id` is always `0`.

## Repository methods

This section lists only what `TermRepository` adds or changes versus the shared contract; `create()`, `manager()`, and property resolution helpers are documented once on the [Repository reference](../repository.md). `create( array $data = array() )` builds an **unsaved** `Term` in memory — nothing hits the database until `save()`. `model()` returns `Term::class` and is overridden together with `taxonomy()` in subclasses. Cross-family querying patterns live in the [querying guide](../../guides/querying.md).

#### `taxonomy(): string`

Returns the taxonomy the repository is bound to — `''` in the base class (all taxonomies), `'category'`/`'post_tag'` in the built-in subclasses. Override it to bind a repository to a custom taxonomy. `get()` passes it unconditionally to the underlying `get_term()`/`get_term_by()` lookups, `find()` uses it as the default `taxonomy` query argument, and `save()`/`delete()` fall back to it only when the model's own `taxonomy` property is empty.

```php
<?php

use Wpify\Model\TermRepository;

class GenreRepository extends TermRepository {
	public function taxonomy(): string {
		return 'genre';
	}
}
```

Register the subclass with [the Manager](../manager.md); the full walkthrough (custom model class, term meta, CRUD) is in the [custom taxonomies guide](../../guides/custom-taxonomies.md).

#### `get( mixed $source ): ?Term`

Accepts a `Term` model (returned as-is), a `WP_Term` object, a numeric ID (via `get_term()`), or a string — looked up as a slug first via `get_term_by( 'slug', $source, $this->taxonomy() )`, then as a name. Returns `null` when nothing matches.

```php
use Wpify\Model\CategoryRepository;

$categories = $manager->get_repository( CategoryRepository::class );
$news       = $categories->get( 'news' ); // get_term_by( 'slug', 'news', 'category' )
echo $news->name; // result: News
```

> [!NOTE]
> Slug and name lookups require a taxonomy-bound repository. On the base `TermRepository`, `taxonomy()` is `''`, and `get_term_by()` rejects an empty taxonomy — so string lookups through the base repository always return `null`. Look up by ID or `WP_Term` there instead.

> [!NOTE]
> `get( 0 )` (or any empty numeric value) does **not** return `null`. `get_term( 0 )` returns a `WP_Error`, which is truthy, so it becomes the model's source and you get a `Term` whose properties all resolve to defaults (`id === 0`). Guard IDs before calling, or check `$term->id > 0` afterwards.

Numeric strings such as `'123'` are tried as IDs first, but when no term with that ID exists, `get_term()` returns `null` and the lookup falls through to slug and then name — so `get( '2024' )` can match a term with slug `2024` when no term ID 2024 exists. Only empty values like `get( 0 )` short-circuit, because `get_term( 0 )` returns a truthy `WP_Error`. A string lookup tries slug before name, so a term whose name equals another term's slug is shadowed by the slug match.

#### `find( array $args = [] ): array`

Runs `get_terms( $args )` with `taxonomy` defaulting to `$this->taxonomy()` (an empty taxonomy is dropped, querying all taxonomies), and wraps each result via `get()`. All other `get_terms()` arguments pass through unchanged.

```php
use Wpify\Model\CategoryRepository;

$categories = $manager->get_repository( CategoryRepository::class );
$found      = $categories->find( array( 'search' => 'news' ) );
// result: Category[] — only categories that have posts (hide_empty default)
```

> [!NOTE]
> `find()` inherits `get_terms()`'s default `hide_empty => true` — terms assigned to no posts are silently omitted. Use `find_all()` or pass `hide_empty => false` to include them. This is the mirror image of the post side, where bare `find()` is the permissive variant.

#### `find_all( array $args = array() ): array`

`find()` with a default of `hide_empty => false` (your `$args` can override it) — returns all terms including empty ones.

```php
$all = $categories->find_all();
// result: every category, including ones with no posts
```

#### `find_not_empty( array $args = array() ): array`

`find()` with an explicit default of `hide_empty => true` — only terms that have at least one object assigned.

```php
$used = $categories->find_not_empty();
// result: only categories with at least one post
```

#### `find_children_of( int $parent_id = 0, array $args = array() ): array`

`find()` with `child_of => $parent_id`, which returns **all descendants** recursively, not just direct children. When `$parent_id` is `0` or negative it returns an empty array without querying.

```php
$subtree = $categories->find_children_of( 5 );
// result: Category[] — children, grandchildren, and deeper
```

#### `find_terms_of_post( int $post_id ): array`

Wraps `get_the_terms( $post_id, $this->taxonomy() )` — the terms of the repository's taxonomy assigned to a post. Returns an empty array when the post has none. This method backs the `#[PostTermsRelation]` attribute (e.g. `Post::$categories`).

```php
$of_post = $categories->find_terms_of_post( 42 );
// result: Category[] assigned to post 42
```

#### `find_child_terms_of( ModelInterface $model ): array`

`find()` with the model's `taxonomy` used as-is, `hierarchical => true`, `hide_empty => false`, and `child_of => $model->id`. When the model's `taxonomy` is empty, `find()` drops the taxonomy argument and queries all taxonomies (the `?? $this->taxonomy()` fallback in the source is effectively dead code, because the property resolves to `''`, never `null`). This is what resolves `Term::$children` — like `find_children_of()`, it includes grandchildren.

```php
$children = $categories->find_child_terms_of( $news );
// result: same as reading $news->children
```

#### `find_by_ids( array $ids, array $args = array() ): array`

`find()` with `include => $ids` merged over `$args` (the `include` key wins).

```php
$picked = $categories->find_by_ids( array( 3, 7 ), array( 'hide_empty' => false ) );
// result: Category[] for IDs 3 and 7, even if empty
```

> [!NOTE]
> `find_by_ids()` also inherits `hide_empty => true` — empty terms are silently missing from the result unless you pass `hide_empty => false` in `$args`, as above.

#### `save( ModelInterface $model ): Term`

Persists the model: `wp_update_term()` when `$model->id > 0`, otherwise `wp_insert_term()`, using the taxonomy from `$model->taxonomy ?: $this->taxonomy()`. Core term fields come from a fixed mapping (`name`, `slug`, `term_group` ← `group`, `description`, `parent` ← `parent_id`, `alias_of`); each `#[Meta]` property of a subclassed model is then written via `update_term_meta()`.

```php
$category = $categories->create( array( 'name' => 'Releases', 'slug' => 'releases' ) );
$category = $categories->save( $category );
echo $category->id; // result: 17 (assigned by wp_insert_term(), read back via refresh)
```

On failure the underlying `WP_Error` is attached to the exception — retrieve it with `get_wp_error()`.

```php
use Wpify\Model\Exceptions\CouldNotSaveModelException;

try {
	$categories->save( $categories->create( array( 'name' => '' ) ) );
} catch ( CouldNotSaveModelException $e ) {
	echo $e->get_wp_error()->get_error_code(); // result: empty_term_name
}
```

#### `delete( ModelInterface $model, bool $force_delete = true ): bool`

Calls `wp_delete_term( $model->id, $model->taxonomy ?: $this->taxonomy() )` and returns `false` on `WP_Error`. The `$force_delete` parameter is unused — terms have no trash, so deletion is always permanent.

```php
$categories->delete( $category ); // wp_delete_term( 17, 'category' )
// result: true
```

## Behavior notes

- `save()` step by step: (1) picks the taxonomy from `$model->taxonomy ?: $this->taxonomy()`; (2) `id > 0` → `wp_update_term()`, else `wp_insert_term()` with the fixed field mapping above; (3) a `WP_Error` result throws `CouldNotSaveModelException` wrapping the `WP_Error`; (4) writes every `#[Meta]` property via `update_term_meta()`; (5) unless the `wpify_model_refresh_model_after_save` filter returns `false`, refreshes the model from `get_term()` so database state wins; (6) fires `wpify_model_repository_save_insert` or `wpify_model_repository_save_update` with `( $model, $repository )`.
- Core term fields are persisted **only** through the fixed mapping — the collected `#[SourceObject]` data bucket is discarded, and only the `#[Meta]` bucket is written after the core call. `persist_*` hooks defined on a model subclass still run during collection (and can persist data as a side effect); a prop with a persist hook is excluded from the meta bucket. `taxonomy_id`, `count`, and `filter` are never written back.
- Collecting values for save reads only writable `#[SourceObject]`- and `#[Meta]`-attributed properties (plus invoking any `persist_*` hooks); relation properties such as `children` are skipped entirely, so `save()` never resolves them and runs no extra `get_terms()` query. See [persistence](../../concepts/persistence.md) for how this compares across families.
- `#[Meta]` writes are deferred until `save()` — assigning a meta-backed property on a term model only caches the value in memory (unlike Site models, where meta writes immediately).
- Every property is resolved once and cached on the model; `unset( $term->prop )` re-resolves a single property, `$term->refresh()` clears them all.

## Gotchas

- **`permalink` fatals on an unsaved term** (`get_term_link()` returns `WP_Error`, string coercion throws) — read it only after `save()`.
- **`get( 0 )` returns a model, not `null`** — the `WP_Error` from `get_term( 0 )` is wrapped as a source; check `$term->id > 0` after `get()`.
- **`find()` and `find_by_ids()` hide empty terms by default** — pass `hide_empty => false` or use `find_all()`.
- **String `get()` matches slug before name** — a name colliding with another term's slug resolves to the slug match; look up by ID when ambiguous.
- **`top_parent` uses the repository's `taxonomy()`, not the model's `taxonomy`** — use a taxonomy-bound repository subclass or it resolves to `null`.
- **`children` includes all descendants** (`child_of` is recursive) — filter by `parent_id` yourself if you need direct children only.
- **After insert, `id` stays `0` if the `wpify_model_refresh_model_after_save` filter returns `false`** — the inserted ID reaches the model only through the post-save refresh.
- **`alias_of` is write-only** and `taxonomy_id`/`count`/`filter` are read-only in practice — none of them round-trips through save as a term field.
- **`delete()` ignores `$force_delete`** — term deletion is always permanent.
