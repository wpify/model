# Working with sites in a multisite network

After this page you can query, read, create, update, and delete the sites of a WordPress multisite network as `Site` models through the `SiteRepository`.

> [!IMPORTANT]
> Requires WordPress multisite. On a single-site install, every `SiteRepository` method that touches the database — `get()`, `find()`, `find_all()`, `find_by_ids()`, `save()`, `delete()` — causes a PHP fatal error (`Call to undefined function get_site()` and friends), because WordPress only loads the site API when `is_multisite()` is true. There is no graceful `null`/`false` path. Only `model()`, `create()`, and repository registration are safe without multisite; guard everything else with `is_multisite()` yourself (see [Running on single site](#running-on-single-site)).

**Prerequisites:** [Installation](../getting-started/installation.md), [Architecture](../concepts/architecture.md)

## Getting the repository

The Manager registers `SiteRepository` by default, so you only need to ask for it — no custom classes required to work with the built-in `Site` model.

```php
use Wpify\Model\Manager;
use Wpify\Model\SiteRepository;

$manager = new Manager();
$sites   = $manager->get_repository( SiteRepository::class );
// result: a SiteRepository instance wired to the Manager
```

## Finding sites

`find()` is a thin pass-through to `get_sites()` — every argument [`get_sites()`](https://developer.wordpress.org/reference/functions/get_sites/) accepts works unchanged, and each returned `WP_Site` is wrapped in a `Site` model.

```php
$visible = $sites->find( array( 'public' => 1, 'archived' => 0 ) );

foreach ( $visible as $site ) {
	echo $site->domain . $site->path . PHP_EOL;
}
// result: example.test/
//         shop.example.test/
```

At the WordPress layer this runs one `get_sites( $args )` query against the `wp_blogs` table.

| Method | Behavior |
| --- | --- |
| `find( array $args = array() )` | `get_sites( $args )` pass-through, each result wrapped in a `Site` model |
| `find_all( array $args = array() )` | Alias for `find()` — no extra defaults |
| `find_by_ids( array $ids )` | `find( array( 'site__in' => $ids ) )`; note there is no second `$args` parameter |

## Getting one site

`get()` accepts a `Site` model (returned as-is), a `WP_Site` object, or anything `get_site()` understands — typically a site ID. It returns `null` when no site matches.

```php
$current = $sites->get( get_current_blog_id() );

echo $current->domain . $current->path;
// result: shop.example.test/
```

At the WordPress layer this calls `get_site( $source )` and wraps the resulting `WP_Site`.

## Reading site properties

These properties resolve lazily from the wrapped `WP_Site` object. The full list, including everything below, is in the [Site model reference](../reference/models/site.md).

| Property | Type | Source | Notes |
| --- | --- | --- | --- |
| `id` | `int` | `WP_Site->blog_id` | The site's own ID ("blog" is legacy naming) |
| `domain` | `string` | `WP_Site->domain` | |
| `path` | `string` | `WP_Site->path` | |
| `site_id` | `int` | `WP_Site->site_id` | The parent **network** ID, not this site's ID |
| `registered` | `string` | `WP_Site->registered` | `'0000-00-00 00:00:00'` until inserted |
| `last_updated` | `string` | `WP_Site->last_updated` | |
| `public` | `bool` | `WP_Site->public` | |
| `archived` | `bool` | `WP_Site->archived` | |
| `mature` | `bool` | `WP_Site->mature` | No core handling; kept for custom implementations |
| `spam` | `bool` | `WP_Site->spam` | |
| `deleted` | `bool` | `WP_Site->deleted` | |
| `lang_id` | `int` | `WP_Site->lang_id` | |

> [!NOTE]
> `$site->site_id` is **not** the site's ID — it is the ID of the network the site belongs to, mirroring the legacy `WP_Site->site_id` naming. The site's own ID is `$site->id`.

## Site meta

The `Site` model also declares `#[Meta]` properties that read from site meta (the `wp_blogmeta` table) via `get_site_meta()`. Core does not maintain these keys for individual sites — they are conventions the model exposes, populated only if your code (or a plugin) writes them.

| Property | Type | Source | Notes |
| --- | --- | --- | --- |
| `site_name` | `string` | site meta `site_name` | |
| `admin_email` | `string` | site meta `admin_email` | |
| `admin_user_id` | `int` | site meta `admin_user_id` | |
| `admin_user` | `?User` | relation via `admin_user_id` | Read-only `#[ManyToOneRelation]`, loads through `UserRepository` |
| `site_url` | `string` | site meta `siteurl` | |
| `site_admins` | `array` | site meta `site_admins` | |
| `is_main_site` | `bool` | site meta `main_site` | |
| `blog_count` | `int` | site meta `blog_count` | |
| `user_count` | `int` | site meta `user_count` | |

> [!NOTE]
> Site meta writes through **immediately**. Unlike every other model family (post, term, user, comment meta all wait for `save()`), assigning a `#[Meta]` property on a `Site` calls `update_site_meta()` right away — `$site->admin_email = 'admin@example.test';` hits the database before you ever call `save()`. `save()` then writes the same values again. On an unsaved site (`id === 0`) the immediate write is a no-op at the database level; the values are persisted after the insert instead.

> [!NOTE]
> Site meta requires multisite **and** the `wp_blogmeta` table (WordPress >= 5.1 installs, or upgraded networks — checked via `is_site_meta_supported()`). Where unsupported, every non-nullable `#[Meta]` property reads as its type's empty value (`''`, `0`, `false`, `array()`) — which for every built-in `Site` property happens to equal its declared default, but a custom property such as `public string $branch_city = 'Downtown';` reads as `''`, not `'Downtown'`. Only nullable properties fall back to their declared default. Assignments are kept in memory only.

### Reading the site admin

`admin_user` is a read-only relation that loads a full `User` model from the `admin_user_id` site meta through `UserRepository` — handy when your network provisioning writes that key.

```php
$admin = $current->admin_user;

echo $admin ? $admin->display_name : 'unknown';
// result: Jane Admin (or "unknown" when admin_user_id meta is empty)
```

### Custom site meta

To store your own per-site settings, subclass `Site` and add `#[Meta]` properties — always pin the meta key with `meta_key:` so a later property rename cannot orphan your data. Here a bookstore chain tracks which city each branch site serves.

```php
<?php

use Wpify\Model\Attributes\Meta;
use Wpify\Model\Site;

class BranchSite extends Site {
	/**
	 * City where this branch operates.
	 */
	#[Meta( meta_key: 'branch_city' )]
	public string $branch_city = '';
}
```

Pair the model with a repository subclass that returns it from `model()`.

```php
<?php

use Wpify\Model\SiteRepository;

class BranchSiteRepository extends SiteRepository {
	public function model(): string {
		return BranchSite::class;
	}
}
```

Register the repository with the Manager and use it like the built-in one — remember that meta assignment writes through immediately on an existing site.

```php
use Wpify\Model\Manager;

$manager  = new Manager( new BranchSiteRepository() );
$branches = $manager->get_repository( BranchSiteRepository::class );

$branch              = $branches->get( 2 );
$branch->branch_city = 'Prague';
// result: update_site_meta( 2, 'branch_city', 'Prague' ) has already run
```

## Creating a site

`create()` builds an in-memory model and never touches the database; persist it with `save()`. How the persistable properties are collected is covered in [Persistence](../concepts/persistence.md).

```php
$site = $sites->create( array(
	'domain' => 'shop.example.test',
	'path'   => '/',
) );

$sites->save( $site );
echo $site->id;
// result: 3 (populated by the post-save refresh from get_site())
```

At the WordPress layer, `save()` on a new site collects the writable properties, drops `blog_id`, renames `site_id` to `network_id` (the shape `wp_insert_site()` expects), calls `wp_insert_site( $data )`, writes each `#[Meta]` property via `update_site_meta()` (when site meta is supported), and refreshes the model from `get_site()`.

## Updating a site

Assign properties and call `save()` — a model with `id > 0` is updated in place.

```php
$site->public   = false;
$site->archived = true;

$sites->save( $site );
// result: wp_update_site( $site->id, array( ... ) ) ran; model refreshed
```

At the WordPress layer this calls `wp_update_site( $site->id, $data )` followed by the same `update_site_meta()` loop as on insert.

## Deleting a site

`delete()` calls `wp_delete_site( $model->id )` and returns `false` when WordPress reports a `WP_Error`.

```php
$deleted = $sites->delete( $site );
// result: true (wp_delete_site() succeeded)
```

> [!WARNING]
> Site deletion is always permanent — there is no trash for sites, and the `$force_delete` parameter on `SiteRepository::delete()` is unused. Cleanup of the site's tables and uploads is performed by WordPress core's own hooks on `wp_delete_site()`.

## Handling save failures

When `wp_insert_site()` / `wp_update_site()` fails, `save()` throws `CouldNotSaveModelException` with the underlying `WP_Error` attached — retrieve it via `get_wp_error()` (only the Term and Site families attach it).

```php
use Wpify\Model\Exceptions\CouldNotSaveModelException;

try {
	$sites->save( $sites->create( array( 'domain' => '' ) ) );
} catch ( CouldNotSaveModelException $e ) {
	echo $e->get_wp_error()->get_error_code();
	// result: site_empty_domain
}
```

## Running on single site

If your plugin can run on both single-site and multisite installs, gate all site operations behind `is_multisite()` — the repository does not guard for you, and the fatal errors described in the callout at the top of this page are not catchable as library exceptions.

```php
if ( is_multisite() ) {
	$current = $sites->get( get_current_blog_id() );
}
// result: on single site the block is skipped instead of fataling
```

Safe without multisite: `new Manager()` (which registers `SiteRepository` unconditionally), `model()`, and `create()`. A `Site` model built with `create()` on single site is harmless — its `#[Meta]` properties read as their type's empty value (which for the built-in properties equals the declared default; see the callout in [Site meta](#site-meta)) and assignments stay in memory only.

## Related

- [Site model reference](../reference/models/site.md) — full property and method tables
- [User model reference](../reference/models/user.md) — the model behind `$site->admin_user`
- [Meta fields](meta-fields.md) — everything about `#[Meta]`, per-family write timing
- [Persistence](../concepts/persistence.md) — what `create()`, `save()`, and `delete()` do per family
- [Repository reference](../reference/repository.md) — the shared repository contract
- [Troubleshooting](troubleshooting.md) — error messages and fixes, including the single-site fatals
