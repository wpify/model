# User models

You're here because you need to read, query, create, update, or delete WordPress users through wpify/model. The `User` model wraps a `WP_User` object — core user fields plus the standard profile user meta — and is served by `UserRepository`.

## Models and repositories

| Model | Repository | WP object | Storage |
|---|---|---|---|
| `Wpify\Model\User` | `Wpify\Model\UserRepository` | `WP_User` | `wp_users` + `wp_usermeta` |

## Properties

All properties are lazy: the value is resolved from the source attribute on first read, coerced to the declared type, and cached on the model (see [property resolution](../../concepts/property-resolution.md)). Read-only means the property carries `#[ReadOnlyProperty]`: it is never persisted by `save()`, and assigning it throws `ReadOnlyPropertyException` once a non-empty value is already resolved.

| Property | Type | Source | Notes |
|---|---|---|---|
| `id` | `int = 0` | `#[SourceObject( 'ID' )]` | |
| `password` | `string = ''` | *(none)* | Write-only; never read from the source, consumed only by `save()` |
| `first_name` | `string = ''` | `#[Meta( 'first_name' )]` | |
| `last_name` | `string = ''` | `#[Meta( 'last_name' )]` | |
| `nickname` | `string = ''` | `#[Meta( 'nickname' )]` | |
| `description` | `string = ''` | `#[Meta( 'description' )]` | |
| `rich_editing` | `bool = true` | `#[Meta( 'rich_editing' )]` | Read-only |
| `syntax_highlighting` | `bool = true` | `#[Meta( 'syntax_highlighting' )]` | Read-only |
| `comment_shortcuts` | `bool = false` | `#[Meta( 'comment_shortcuts' )]` | Read-only |
| `admin_color` | `string = ''` | `#[Meta( 'admin_color' )]` | Read-only |
| `use_ssl` | `bool = false` | `#[Meta( 'use_ssl' )]` | Read-only |
| `show_admin_bar_front` | `bool = true` | `#[Meta( 'show_admin_bar_front' )]` | Read-only |
| `locale` | `string = ''` | `#[Meta( 'locale' )]` | |
| `capabilities` | `array = []` | `#[Meta( 'wp_capabilities' )]` | Read-only |
| `user_level` | `int = 0` | `#[Meta( 'wp_user_level' )]` | Read-only |
| `dismissed_wp_pointers` | `string = ''` | `#[Meta( 'dismissed_wp_pointers' )]` | Read-only |
| `show_welcome_panel` | `bool = true` | `#[Meta( 'show_welcome_panel' )]` | |
| `dashboard_quick_press_last_post_id` | `int = 0` | `#[Meta( 'wp_dashboard_quick_press_last_post_id' )]` | Read-only |
| `login` | `string = ''` | `#[SourceObject( 'data.user_login' )]` | WordPress ignores changes on update — see Gotchas |
| `nicename` | `string = ''` | `#[SourceObject( 'data.user_nicename' )]` | The user's slug |
| `email` | `string = ''` | `#[SourceObject( 'data.user_email' )]` | |
| `url` | `string = ''` | `#[SourceObject( 'data.user_url' )]` | |
| `registered` | `string = ''` | `#[SourceObject( 'data.user_registered' )]` | |
| `display_name` | `string = ''` | `#[SourceObject( 'data.display_name' )]` | |
| `activation_key` | `string = ''` | `#[SourceObject( 'data.user_activation_key' )]` | |
| `status` | `int = 0` | `#[SourceObject( 'data.user_status' )]` | |
| `spam` | `?string = ''` | `#[SourceObject( 'data.spam' )]` | Read-only; multisite only — resolves to `''` on single site |
| `deleted` | `?string = ''` | `#[SourceObject( 'data.deleted' )]` | Read-only; multisite only — resolves to `''` on single site |
| `caps` | `array = []` | `#[SourceObject]` | Read-only; capabilities granted outside the role |
| `cap_key` | `string = ''` | `#[SourceObject]` | Read-only |
| `roles` | `array = []` | `#[SourceObject]` | Read-only |
| `allcaps` | `array = []` | `#[SourceObject]` | Read-only |
| `filter` | `?string = null` | `#[SourceObject]` | Read-only |

The `data.*` source keys are dot paths into `WP_User->data`, where WordPress nests the core user row; `save()` strips the prefix before passing them to the user functions. `#[Meta]` properties read via `get_user_meta()` and are written only at save time — see [meta fields](../../guides/meta-fields.md).

The model defines no custom getter or setter methods beyond the shared [`Model`](../model.md) API.

## Repository methods

Only the methods `UserRepository` adds or specializes are documented here. `create()`, `manager()`, and the rest of the shared contract are documented once on the [Repository reference](../repository.md) — note that `create()` builds an unsaved in-memory model and never touches the database.

Get the repository from [the Manager](../manager.md) once and reuse it; the snippets below assume `$users` exists.

```php
use Wpify\Model\Manager;
use Wpify\Model\UserRepository;

$manager = new Manager();
$users   = $manager->get_repository( UserRepository::class );
```

#### `get( mixed $source ): ?ModelInterface`

Fetches one user — the docblock narrows the return to `?User`. Resolution order: an existing `User` model is returned as-is; a `WP_User` object is wrapped; anything else is tried through `get_user_by()` as `'id'`, then `'login'`, then `'email'`, then `'slug'`. Returns `null` when nothing matches.

```php
$user = $users->get( 'jane@example.com' );
echo $user->display_name; // result: Jane Doe
```

At the WP layer this calls `get_user_by()` for each lookup type in turn until one returns a `WP_User`.

#### `get_current(): ?User`

Wraps `wp_get_current_user()` and returns the logged-in user as a model.

```php
$me = $users->get_current();
if ( $me && $me->id > 0 ) {
	echo $me->login; // result: jane
}
```

> [!NOTE]
> `get_current()` never returns `null` in a normal request. For a logged-out visitor, `wp_get_current_user()` returns `WP_User( 0 )`, which is truthy — so you get a `User` model with `id === 0`, not `null`. Always check `$me->id > 0`, not just for `null`.

#### `find( array $args = array() ): array`

Returns `User[]` matching the query args. This is a thin wrapper over `get_users()` — all [`get_users()` / `WP_User_Query` arguments](https://developer.wordpress.org/reference/functions/get_users/) pass through unchanged, with no defaults added. See the [querying guide](../../guides/querying.md) for cross-family query patterns.

```php
$editors = $users->find( array( 'role' => 'editor' ) );
echo count( $editors ); // result: 3
```

#### `find_all( array $args = array() ): array`

Alias for `find()` with no extra defaults; without args, `get_users()` returns all users of the current site.

```php
$everyone = $users->find_all();
echo count( $everyone ); // result: 27
```

#### `find_by_ids( array $ids ): array`

Shorthand for `find( array( 'include' => $ids ) )`.

```php
$authors = $users->find_by_ids( array( 1, 5, 8 ) );
echo $authors[0]->display_name; // result: Jane Doe
```

> [!NOTE]
> Unlike `TermRepository::find_by_ids()` and `CommentRepository::find_by_ids()`, this method takes no second `$args` parameter — pass extra args through `find()` yourself if you need them.

#### `save( ModelInterface $model ): ModelInterface`

Persists the model: `wp_insert_user()` when the collected `ID` is empty, `wp_update_user()` otherwise. Writable `#[Meta]` properties are passed as `meta_input` in the same call. Throws `CouldNotSaveModelException` on failure.

```php
$user = $users->create( array(
	'login'      => 'jdoe',
	'email'      => 'jdoe@example.com',
	'first_name' => 'John',
) );
$user->password = 'S3cret!';
$user = $users->save( $user ); // wp_insert_user() + meta_input
echo $user->id; // result: 7
```

At the WP layer this writes one row to `wp_users` and the `meta_input` keys to `wp_usermeta`. If `password` is empty on insert, the repository generates one via `wp_generate_password( 24 )`, because `wp_insert_user()` requires a password.

#### `delete( ModelInterface $model, bool $force_delete = true ): bool`

Deletes the user via `wp_delete_user( $model->id )`. The `$force_delete` parameter exists for interface compatibility but is unused — user deletion is always permanent.

```php
require_once ABSPATH . 'wp-admin/includes/user.php';

$deleted = $users->delete( $user );
// result: true — row removed from wp_users, their usermeta deleted
```

> [!WARNING]
> `wp_delete_user()` lives in `wp-admin/includes/user.php`, which WordPress loads only for admin requests. Calling `delete()` on the front end (or in cron/CLI) is a PHP fatal error unless you `require_once ABSPATH . 'wp-admin/includes/user.php';` first. On multisite, `wp_delete_user()` only removes the user from the current site.

## Behavior notes

- `save()` step by step: collects persistable props (skipping every read-only prop) via `collect_persistable_props()`; strips the `data.` prefix from `#[SourceObject]` keys so `wp_insert_user()` / `wp_update_user()` receive them bare (`user_login`, `user_email`, …); moves `#[Meta]` props into `meta_input`, converting booleans to the strings `'true'`/`'false'` (WordPress's own storage convention for boolean user meta); adds `user_pass` from `$model->password` when non-empty, or generates a 24-character password on insert; dispatches to `wp_update_user()` when the collected `ID > 0`, else `wp_insert_user()`. Full cross-family semantics are on the [persistence concept page](../../concepts/persistence.md).
- Because collection reads every writable prop, calling `save()` forces resolution of all lazy writable properties.
- After a successful save, the model is refreshed from `get_user_by( 'id', $result )` — controllable via the `wpify_model_refresh_model_after_save` filter (default `true`; receives `$model`, `$repository`). If the filter returns `false`, an inserted model keeps `id = 0`.
- After the refresh step, `save()` fires `do_action( 'wpify_model_repository_save_insert' )` or `wpify_model_repository_save_update` with `$model` and `$repository`.
- On failure, `save()` throws `CouldNotSaveModelException` with the error message only — `get_wp_error()` returns `null` (unlike Term and Site saves, which attach the underlying `WP_Error`). See [troubleshooting](../../guides/troubleshooting.md).
- Meta properties are only written at save time via `meta_input`; assigning them changes the model in memory but writes nothing to `wp_usermeta` until `save()` (unlike the [Site model](site.md), whose meta writes through immediately).

## Gotchas

- **`get_current()` returns an `id === 0` model for logged-out visitors**, never `null` in a normal request — check `$user->id > 0`.
- **`password` is write-only.** It has no source attribute, is never populated from the database, and is excluded from prop collection; `save()` reads it explicitly. It holds only whatever you assigned in memory.
- **Roles are not modeled.** `roles`, `capabilities`, `caps`, `allcaps`, and `user_level` are all read-only and never persisted; there is no `role` prop, so new users get WordPress's default role. Change roles through `WP_User::set_role()` or `wp_update_user()` directly.
- **A numeric string is treated as an ID first.** `get()` tries `'id'` before `'login'`/`'email'`/`'slug'`, so `get( '123' )` resolves to user ID 123 whenever that user exists; a login named "123" is only found if no user has that ID.
- **Editing `login` on an existing user silently does nothing.** WordPress itself ignores `user_login` in `wp_update_user()` — this is WP behavior, not library code. Create a new user if you need a different login.
- **Boolean meta round-trips through strings.** `save()` writes boolean meta as `'true'`/`'false'` strings and the shared bool coercion parses them back — query `wp_usermeta` accordingly if you bypass the model.
- **`delete()` fatals outside wp-admin** without `require_once ABSPATH . 'wp-admin/includes/user.php';` — see the WARNING above.
- **Assigning a read-only prop doesn't always throw.** `ReadOnlyPropertyException` is thrown only once a non-empty value is already resolved and cached; assigning before the first read silently succeeds in memory — but the value is still never persisted.
- **`spam` and `deleted` are multisite fields.** On single site they simply resolve to their default `''`; nothing fatals, but don't expect real values outside a [multisite](../../guides/multisite.md) network.
