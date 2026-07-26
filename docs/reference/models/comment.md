# Comment models

You land here when you read, create, or moderate WordPress comments through wpify/model. The `Comment` model wraps a `WP_Comment` object (a row in `wp_comments`) and is served by `CommentRepository`.

## Models and repositories

| Model | Repository | WP object | Storage |
|---|---|---|---|
| `Wpify\Model\Comment` | `Wpify\Model\CommentRepository` | `WP_Comment` | `wp_comments` (+ `wp_commentmeta` for subclasses with `#[Meta]` props) |

## Properties

`Comment` flattens and renames the `WP_Comment` fields (`comment_author` becomes `author_name`, and so on). All properties resolve lazily from the source object — see [property resolution](../../concepts/property-resolution.md).

| Property | Type | Source | Notes |
|---|---|---|---|
| `id` | `int` | `comment_ID` | No declared default; coerces to `0` on an unsaved model. |
| `post_id` | `int = 0` | `comment_post_ID` | ID of the post the comment belongs to. |
| `author_name` | `string = ''` | `comment_author` | |
| `author_email` | `string = ''` | `comment_author_email` | |
| `author_url` | `string = ''` | `comment_author_url` | |
| `author_ip` | `string = ''` | `comment_author_IP` | |
| `date` | `string = '0000-00-00 00:00:00'` | `comment_date` | `YYYY-MM-DD HH:MM:SS`. Reads `''` on an unsaved model — see [Gotchas](#gotchas). |
| `date_gmt` | `string = '0000-00-00 00:00:00'` | `comment_date_gmt` | Reads `''` on an unsaved model. |
| `content` | `string` | `comment_content` | No declared default; coerces to `''` on an unsaved model. |
| `karma` | `int = 0` | `comment_karma` | |
| `approved` | `bool = false` | `comment_approved` | Lossy — see the note below. |
| `http_agent` | `string = ''` | `comment_agent` | Author's HTTP user agent. |
| `type` | `string = 'comment'` | `comment_type` | E.g. `comment`, `pingback`, `trackback`. |
| `comment_parent_id` | `int = 0` | `comment_parent` | Parent comment ID for threaded comments. |
| `author_user_id` | `int = 0` | `user_id` | ID of the registered user who wrote the comment; `0` for guests. |
| `children` | `array = []` (protected) | `children` | Effectively dead — see [Gotchas](#gotchas). |

> [!NOTE]
> **`$approved` conflates spam and trash with `true`.** WordPress stores `comment_approved` as `'0'`, `'1'`, `'spam'`, or `'trash'`; the `bool` coercion maps both `'spam'` and `'trash'` to `true` (any non-empty string except `'false'` is truthy). Do not use `$approved` to distinguish approved comments from spammed or trashed ones — read `$comment->source()->comment_approved` for the raw status.

To store comment meta, subclass `Comment` and add `#[Meta]` properties; they are read via `get_comment_meta()` and written at save time. See the [meta fields guide](../../guides/meta-fields.md).

## Repository methods

Only comment-specific behavior is documented here; `create()`, `model()`, and the shared contract live on the [Repository reference](../repository.md). Get the repository from [the Manager](../manager.md), which registers `CommentRepository` by default.

```php
use Wpify\Model\CommentRepository;
use Wpify\Model\Manager;

$manager  = new Manager();
$comments = $manager->get_repository( CommentRepository::class );
// result: CommentRepository instance wired to the Manager
```

#### `find( array $args = array() ): array`

Passes `$args` straight through to `get_comments()` — every argument WordPress supports works here, with no changed defaults — and wraps each result in a `Comment` model. See the [querying guide](../../guides/querying.md) for cross-family patterns.

```php
$pending = $comments->find( array( 'status' => 'hold' ) );

echo count( $pending ); // result: 3
```

> [!WARNING]
> Do not pass `count => true` or `fields => 'ids'` in `$args`. `get_comments()` then returns an integer or a list of IDs instead of `WP_Comment` objects: a count makes the wrapping loop emit a warning and `find()` silently return an empty array, and an ID list triggers one extra `get_comment()` query per result. Use `find()` only for full model results.

#### `find_all( array $args = array() ): array`

Alias for `find()` with no extra defaults; call it with no arguments to fetch every approved and pending comment — `get_comments()` defaults to status `'all'`, which includes `comment_approved` `'0'` and `'1'` and excludes spam and trash.

```php
$all = $comments->find_all();

echo count( $all ); // result: 27
```

#### `find_by_post_id( int $post_id ): array`

Shorthand for `find( array( 'post_id' => $post_id ) )` — all comments on one post.

```php
foreach ( $comments->find_by_post_id( 42 ) as $comment ) {
	echo $comment->author_name . ': ' . $comment->content;
}
// result: Jane: Nice post!
```

#### `find_by_ids( array $ids, array $args = array() ): array`

Runs `find()` with `comment__in => $ids` merged over `$args`, so the ID list always wins.

```php
$picked = $comments->find_by_ids( array( 3, 7, 15 ) );

echo count( $picked ); // result: 3
```

#### `get( mixed $source ): ?ModelInterface`

Returns one `Comment`. Accepts an existing `Comment` model (returned as-is), a `WP_Comment` object, or anything `get_comment()` accepts — an ID or numeric string. Returns `null` when nothing matches.

```php
$comment = $comments->get( 15 );

echo $comment->author_name; // result: Jane
```

#### `save( ModelInterface $model ): ModelInterface`

Persists the model: `wp_update_comment()` when the model has an ID, `wp_insert_comment()` otherwise. Meta properties of subclasses ride along in the `comment_meta` key of the insert/update array. Throws `CouldNotSaveModelException` on failure.

```php
$comment = $comments->create( array(
	'post_id'     => 42,
	'author_name' => 'Jane',
	'content'     => 'Nice post!',
	'approved'    => true,
) );
$comments->save( $comment );

echo $comment->id; // result: 16
```

> [!WARNING]
> `wp_insert_comment()` is WordPress's low-level API — unlike `wp_new_comment()` it performs **no validation, sanitization, flood check, or moderation**. Whatever you put in the model lands in the database as-is. Sanitize untrusted input yourself before saving.

#### `delete( ModelInterface $model, bool $force_delete = true ): bool`

Calls `wp_delete_comment( $model->id, $force_delete )`. Unlike `TermRepository`, `UserRepository`, and `SiteRepository` — which accept `$force_delete` but ignore it — this repository passes it through: `true` (the default) deletes permanently, `false` moves the comment to trash.

```php
$comments->delete( $comment, false ); // result: true (comment moved to trash)
```

## Behavior notes

What `save()` does, step by step:

- Collects writable properties: `#[SourceObject]` values into the insert/update array keyed by their WordPress field names (`comment_ID`, `comment_post_ID`, …), `#[Meta]` values (subclasses only) into `$data['comment_meta']`. See [persistence](../../concepts/persistence.md) for the shared collection flow.
- Casts every boolean in the array to `int` — `wpdb` stringifies `false` to `''` instead of `'0'`, which breaks comment status queries. `approved => true` is therefore saved as `comment_approved = 1`.
- Dispatches: collected `comment_ID > 0` → `wp_update_comment( $data, true )` (second argument makes it return `WP_Error` on failure); otherwise `wp_insert_comment( $data )`.
- Throws `CouldNotSaveModelException` on a `WP_Error` or a `false` result. The exception carries the message only — `get_wp_error()` returns `null` (unlike Term and Site saves).
- On insert, assigns `$model->id` directly from the return value — the new ID is on the model even when the post-save refresh is disabled.
- Refreshes the model from a fresh `get_comment( $model->id )` unless the `wpify_model_refresh_model_after_save` filter returns `false`.
- Fires `do_action( 'wpify_model_repository_save_insert' )` or `…_save_update` with the model and repository.

Property reads are cached per model after first resolution; `unset( $comment->prop )` clears one cached value, `$comment->refresh()` clears them all. See the [Model reference](../model.md).

## Gotchas

- **`$approved` is a lossy bool** — spam and trash read as `true` (see the note under [Properties](#properties)). Fix: read the raw status from `$comment->source()->comment_approved`.
- **`$children` always resolves to `array()`.** The property is declared `protected` (still readable via magic `__get`), but `WP_Comment` keeps its own `children` protected and its `__isset()` only answers for post fields, so the source lookup always misses. It is still a writable `#[SourceObject]` prop, so `save()` includes a `children` key in the data array — WordPress ignores it harmlessly. Fix: query replies yourself with `find( array( 'parent' => $comment->id ) )`.
- **`get( null )` may not return `null`.** `get_comment( null )` falls back to the global `$comment` when one is set, so in template contexts `get( null )` can return the "current" comment. Fix: guard your input before calling `get()`.
- **`save()` on a new comment persists an empty date.** An unsaved model reads `date`/`date_gmt` as `''` (not the declared default — non-nullable string props coerce a missing source value to `''`), and `wp_insert_comment()` only fills `current_time( 'mysql' )` when `comment_date` is absent from the data array. The repository always sends it, so the row ends up with the zero date `'0000-00-00 00:00:00'`. Fix: set `date` and `date_gmt` explicitly (e.g. `current_time( 'mysql' )` / `current_time( 'mysql', true )`) before saving a new comment.
- **No `WP_Error` on save failure** — `CouldNotSaveModelException::get_wp_error()` returns `null` for comments. Fix: rely on `getMessage()`.
- **Unvalidated inserts** — `save()` uses `wp_insert_comment()`, which skips all of `wp_new_comment()`'s checks. Fix: sanitize and validate untrusted data before assigning it to the model.
