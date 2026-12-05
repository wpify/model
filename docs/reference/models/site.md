# Site models

You'd land here when working with the sites of a WordPress multisite network — reading site records, site meta, or creating and updating sites programmatically. The `Site` model wraps a `WP_Site` object (a row in `wp_blogs`, plus site meta from `wp_blogmeta`) and is served by `SiteRepository`.

> [!IMPORTANT]
> Requires multisite. Every `SiteRepository` method that touches WordPress (`get()`, `find()`, `find_all()`, `find_by_ids()`, `save()`, `delete()`) calls a function that WordPress only loads when `is_multisite()` is true, so on a single-site install each of them is a PHP fatal error (`Call to undefined function get_site()` and friends) — there is no graceful `null`/`false` path. Only `model()`, `create()`, and registration (the repository is registered by default by [the Manager](../manager.md)) are safe on single site; guard shared code with `is_multisite()` yourself. See the [multisite guide](../../guides/multisite.md) for a task-oriented walkthrough.

## Models and repositories

| Model | Repository | WP object | Storage |
|---|---|---|---|
| `Wpify\Model\Site` | `Wpify\Model\SiteRepository` | `WP_Site` | `wp_blogs` table + site meta in `wp_blogmeta` |

## Properties

`Site` extends `Wpify\Model\Model` and declares the following properties. RO marks `#[ReadOnlyProperty]` (never persisted; assignment throws once a non-empty value is cached).

| Property | Type | Source | Notes |
|---|---|---|---|
| `id` | `int` | `#[SourceObject( 'blog_id' )]` | The site's own ID. "Blog" naming is legacy. Effective default `0`. |
| `domain` | `string = ''` | `#[SourceObject( 'domain' )]` | |
| `path` | `string = ''` | `#[SourceObject( 'path' )]` | |
| `site_id` | `int = 0` | `#[SourceObject( 'site_id' )]` | The parent **network** ID, not the site's ID — see the note below. |
| `registered` | `string = '0000-00-00 00:00:00'` | `#[SourceObject( 'registered' )]` | Creation date/time. |
| `last_updated` | `string = '0000-00-00 00:00:00'` | `#[SourceObject( 'last_updated' )]` | |
| `public` | `bool = true` | `#[SourceObject( 'public' )]` | |
| `archived` | `bool = false` | `#[SourceObject( 'archived' )]` | |
| `mature` | `bool = false` | `#[SourceObject( 'mature' )]` | No core handling; exists for custom implementations. |
| `spam` | `bool = false` | `#[SourceObject( 'spam' )]` | |
| `deleted` | `bool = false` | `#[SourceObject( 'deleted' )]` | |
| `lang_id` | `int = 0` | `#[SourceObject( 'lang_id' )]` | Language pack ID. |
| `site_name` | `string = ''` | `#[Meta( 'site_name' )]` | Site meta; not maintained by core — see the note below. |
| `admin_email` | `string = ''` | `#[Meta( 'admin_email' )]` | Site meta. |
| `admin_user_id` | `int = 0` | `#[Meta( 'admin_user_id' )]` | Site meta. |
| `admin_user` | `?User` | `#[ManyToOneRelation( 'admin_user_id' )]`, RO | Lazily loads `UserRepository::get( $site->admin_user_id )`; `null` when `admin_user_id` is empty. See [User models](user.md). |
| `site_url` | `string = ''` | `#[Meta( 'siteurl' )]` | Meta key `siteurl` differs from the property name. |
| `site_admins` | `array = []` | `#[Meta( 'site_admins' )]` | Site meta. |
| `is_main_site` | `bool = false` | `#[Meta( 'main_site' )]` | Site meta; not maintained by core. |
| `blog_count` | `int = 0` | `#[Meta( 'blog_count' )]` | Site meta; not maintained by core. |
| `user_count` | `int = 0` | `#[Meta( 'user_count' )]` | Site meta; not maintained by core. |

> [!NOTE]
> `site_id` is the ID of the site's parent **network** (`WP_Site->site_id`, legacy naming). The site's own ID lives in `id`. On save, the repository renames it to the `network_id` argument that `wp_insert_site()`/`wp_update_site()` expect.

> [!NOTE]
> The `#[Meta]` properties come from the `wp_blogmeta` table, which exists on WordPress >= 5.1 networks (checked via `is_site_meta_supported()`). Where site meta is unsupported, every `#[Meta]` property reads as its declared default and writes are silently dropped. Core does not maintain the `site_name`, `is_main_site`, `blog_count`, or `user_count` metas per site — they are conventions this model exposes, populated only if something writes them.

> [!NOTE]
> Unlike every other model family, `#[Meta]` properties on `Site` write through **immediately on assignment**: setting `$site->admin_email = 'a@example.test'` calls `update_site_meta()` right away (when site meta is supported), before you ever call `save()`. `save()` then writes the same values again. See [persistence](../../concepts/persistence.md) for the family-by-family comparison.

## Repository methods

Only site-specific methods are documented here; `create()`, property resolution, and the shared contract live on the [Repository reference](../repository.md). All snippets below assume a multisite install and this setup:

```php
use Wpify\Model\Manager;
use Wpify\Model\SiteRepository;

$manager = new Manager();
$sites   = $manager->get_repository( SiteRepository::class );
```

#### `get( mixed $source ): ?ModelInterface`

Returns a `Site` model, resolving in order: an existing `Site` instance is returned as-is; a `WP_Site` instance is wrapped; anything else is passed to `get_site()` (which accepts a site ID). Returns `null` when the site is not found.

```php
$site = $sites->get( get_main_site_id() );
echo $site->domain . $site->path; // result: example.test/
```

At the WP layer this calls `get_site( $source )`; property reads then resolve lazily from the returned `WP_Site` object.

#### `save( ModelInterface $model ): ModelInterface`

Persists the model: `wp_update_site( $model->id, $data )` when `id > 0`, otherwise `wp_insert_site( $data )`, then writes each `#[Meta]` property via `update_site_meta()`. Throws `CouldNotSaveModelException` on failure, with the underlying `WP_Error` attached (retrievable via `get_wp_error()`).

```php
$site = $sites->create( array( 'domain' => 'shop.example.test', 'path' => '/' ) );
$site = $sites->save( $site );
echo $site->id; // result: 7
```

At the WP layer this runs `wp_insert_site()` (or `wp_update_site()`), an `update_site_meta()` call per meta property, and a `get_site()` re-fetch to refresh the model.

#### `delete( ModelInterface $model, bool $force_delete = true ): bool`

Deletes the site via `wp_delete_site( $model->id )`; returns `false` when WordPress returns a `WP_Error`. The `$force_delete` parameter is unused — site deletion is always permanent (table drops and uploads cleanup are left to core's deletion hooks).

```php
$deleted = $sites->delete( $site );
var_dump( $deleted ); // result: bool(true)
```

#### `find( array $args = array() ): array`

Thin wrapper over `get_sites( $args )` — every `WP_Site_Query` argument passes through unchanged (see the `get_sites()` entry in the WordPress developer reference); each result is wrapped via `get()`. Returns `Site[]`.

```php
$public = $sites->find( array( 'public' => 1, 'archived' => 0 ) );
echo count( $public ); // result: 3
```

#### `find_all( array $args = array() ): array`

Alias for `find( $args )` with no extra defaults.

```php
$all = $sites->find_all();
echo count( $all ); // result: 5
```

#### `find_by_ids( array $ids ): array`

Calls `find( array( 'site__in' => $ids ) )`. Unlike the Term and Comment equivalents, it takes no second `$args` parameter.

```php
$pair = $sites->find_by_ids( array( 1, 2 ) );
echo $pair[0]->domain; // result: example.test
```

#### `create( array $data = array() ): ModelInterface`

Inherited from the base [Repository](../repository.md): builds a new **unsaved** `Site` and assigns each `$data` key that matches a declared property. It never touches the database, so it is the one data method that is also safe on single site.

```php
$site = $sites->create( array( 'domain' => 'blog.example.test', 'path' => '/' ) );
echo $site->id; // result: 0 (not persisted until save())
```

## Behavior notes

- `save()` collects writable (non-readonly) properties, removes `blog_id` from the data array, and renames `site_id` to `network_id` — the shape `wp_insert_site()`/`wp_update_site()` expect (the site ID is passed as a separate argument to `wp_update_site()`).
- Insert vs update is decided by `$model->id > 0`.
- After the core write, `#[Meta]` properties are written in a loop via `update_site_meta( $site_id, $key, $value )` — but only when `is_site_meta_supported()` returns true.
- The model is then refreshed from a fresh `get_site( $site_id )`, controllable via the `wpify_model_refresh_model_after_save` filter (default `true`), and `wpify_model_repository_save_insert` or `wpify_model_repository_save_update` fires with `( $model, $repository )`.
- If the refresh filter returns `false`, an inserted `Site` model keeps `id = 0` — the new ID is only propagated through the refresh.
- Save failures throw `CouldNotSaveModelException` with the `WP_Error` from WordPress attached; call `get_wp_error()` on the exception to inspect it (only the Term and Site families attach it).
- Because saving collects every writable (non-readonly) property, `save()` forces resolution of each of them; readonly relations like `admin_user` are skipped and stay unresolved.
- On single site, the `Site` class itself is loadable and `create()` works; reading a `#[Meta]` property returns its declared default and assignments stay in memory only.

## Gotchas

- **Single-site fatals.** Every DB-touching repository method fatals on single site (see the callout at the top). Fix: guard with `is_multisite()` before using `SiteRepository`.
- **Immediate meta write-through.** Assigning a `#[Meta]` property on a fetched site writes `wp_blogmeta` instantly — you cannot stage site meta changes and discard them before `save()`. Fix: only assign meta values you intend to persist.
- **`site_id` is the network ID**, not the site's ID. Fix: use `id` for the site itself.
- **Site meta silently no-ops without `wp_blogmeta`.** On networks where `is_site_meta_supported()` is false, meta properties read as defaults and writes are dropped without error. Fix: check `is_site_meta_supported()` if your code depends on site meta.
- **`admin_user` needs an existing user.** The relation loads through `UserRepository::get( $site->admin_user_id )`, so the user must exist in the network (users are network-global; site membership is not checked); it returns `null` when `admin_user_id` is empty. It is read-only and never persisted.
- **`find_by_ids()` accepts no `$args`.** Pass `site__in` to `find()` directly if you need to combine an ID list with other query arguments.
- **`$force_delete` on `delete()` is ignored** — there is no trash for sites; deletion is permanent.
