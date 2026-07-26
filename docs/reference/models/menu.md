# Menu models

You'd land here to look up the API of navigation menu models: `Menu`, `MenuItem`, and their repositories. For a task-oriented walkthrough (fetching a menu by theme location, rendering a nav), see the [menus guide](../../guides/menus.md).

`Menu` wraps a `WP_Term` in the `nav_menu` taxonomy and is served by `MenuRepository`. `MenuItem` wraps a `nav_menu_item` post (decorated by WordPress core's `wp_setup_nav_menu_item()`) and is served by the internal `MenuItemRepository`. Both need only WordPress core — no WooCommerce, no multisite.

## Models and repositories

| Model | Repository | WP object | Storage |
|---|---|---|---|
| `Wpify\Model\Menu` | `Wpify\Model\MenuRepository` | `WP_Term` (taxonomy `nav_menu`) | `wp_terms` + `wp_term_taxonomy` |
| `Wpify\Model\MenuItem` | `Wpify\Model\MenuItemRepository` (internal) | decorated `WP_Post` (post type `nav_menu_item`) | `wp_posts` + `wp_postmeta` |

> [!NOTE]
> `MenuItemRepository` is marked `@internal` — don't use it directly, use `MenuRepository` instead. The Manager registers it by default alongside the other built-in repositories, and it must stay registered: resolving `Menu::$children` looks up the repository for `MenuItem::class` and throws `RepositoryNotFoundException` without it.

## Properties

### Menu

`Menu` extends `Term` — it inherits all its properties (`id`, `name`, `slug`, `taxonomy`, `description`, `count`, `permalink`, …); see [Term models](term.md) for the full list. `Menu` adds and overrides:

| Property | Type | Source | Notes |
|---|---|---|---|
| `children` | `MenuItem[]` | `#[MenuItemsRelation( MenuItem::class )]` | The menu's items as a nested tree. Overrides `Term::$children`. Lazy — resolved on first access, then cached on the model instance. |
| `items` | `MenuItem[]` | `#[AliasOf( 'children' )]` | **Deprecated.** Alias that returns `$menu->children` — use `$children` instead. |

Reading `$children` is the main reason to fetch a `Menu` — each element is a top-level `MenuItem` whose own `$children` hold the deeper levels.

```php
$menu = $menu_repo->get( 'primary' );
foreach ( $menu->children as $item ) {
	echo $item->title, ' -> ', $item->url, PHP_EOL;
}
// result: Home -> https://example.com/ (one line per top-level item)
```

At the WordPress layer, the first access to `$children` calls `wp_get_nav_menu_items( $menu->id )` once; every raw item is then wrapped as a `MenuItem` model.

`Menu` also overrides `to_array( array $props = array(), array $recursive = array() ): array` so that `'children'` is always merged into `$recursive` — serializing a menu always produces the item tree as nested plain arrays.

### MenuItem

`MenuItem` extends `Post` — it inherits all its properties (`id`, `slug`, `menu_order`, `post_type`, `permalink`, …); see [Post models](post.md) for the full list. `menu_order` is the item's ordering field within the menu. `MenuItem` adds and overrides:

| Property | Type | Source | Notes |
|---|---|---|---|
| `db_id` | `int` | `#[SourceObject]` | The menu item's own post ID (same value as `id` in practice). |
| `menu_item_parent` | `int` | `#[SourceObject]` | DB ID of the parent menu item; `0` for top-level items. |
| `object_id` | `int` | `#[SourceObject]` | ID of the represented object — a post ID, `term_id`, etc. |
| `object` | `string` | `#[SourceObject]` | Type of the represented object, e.g. `"page"`, `"category"`, `"custom"`. |
| `custom` | `string` | `#[SourceObject]` | The decorated source's `custom` field. |
| `type_label` | `string` | `#[SourceObject]` | Human-readable label of the item type. |
| `title` | `string` | `#[SourceObject]` | The **navigation label**. Overrides `Post::$title`. |
| `url` | `string` | `#[SourceObject]` | The URL the item points to. |
| `target` | `string` | `#[SourceObject]` | Link `target` attribute. |
| `attr_title` | `string` | `#[SourceObject]` | Link `title` attribute. |
| `description` | `string` | `#[SourceObject]` | The menu item's description. |
| `classes` | `array` | `#[SourceObject]` | CSS classes for the item's `<li>` element. |
| `xfn` | `string` | `#[SourceObject]` | Link relationship (XFN). |
| `children` | `MenuItem[]` | `#[ReadOnlyProperty]` | Child items, one level down. Not resolved from the source — populated once when the parent `Menu::$children` tree is built. Overrides `Post::$children`. |
| `item_children` | `MenuItem[]` | `#[ReadOnlyProperty]` | **Deprecated and non-functional** — always resolves to `array()`. Use `$children`. |
| `is_current` | `bool` | `#[ReadOnlyProperty]`, computed by `get_is_current()` | `true` when `object_id` strictly equals `get_the_ID()`. |
| `is_highlighted` | `bool` | `#[ReadOnlyProperty]`, computed by `get_is_highlighted()` | `true` when the item `is_current` or any descendant (via `$children`) is highlighted. |

> [!NOTE]
> On every other `Post` subclass, `$title` maps to `post_title`. On `MenuItem` it is the navigation label from the decorated nav item — which is what you want when rendering a menu, but different from the underlying post's `post_title`.

> [!NOTE]
> `$item_children` is deprecated and always empty: it has no source attribute, no getter, and the tree builder never assigns it. Use `$children`.

`is_highlighted` is the property to use for "active trail" styling — it bubbles up from the current item through its ancestors.

```php
foreach ( $menu->children as $item ) {
	$class = $item->is_highlighted ? 'current' : '';
}
// result: $class === 'current' when the item or any of its descendants points at the queried post
```

At the WordPress layer, `is_current` compares `object_id` against `get_the_ID()`, so it only works inside the loop and only for post-type items (see [Gotchas](#gotchas)).

## Repository methods

The shared repository surface (`create()`, `save()`, `delete()`, `manager()`, property coercion) is documented once on the [Repository reference](../repository.md). `MenuRepository` also inherits every `TermRepository` finder — `find()`, `find_all()`, `find_not_empty()`, `find_children_of()`, `find_child_terms_of()`, `find_terms_of_post()`, `find_by_ids()` — typed to return `Menu[]`; their semantics are documented on [Term models](term.md). Listed below are only the members `MenuRepository` adds or overrides.

`model()` returns `Menu::class` and `taxonomy()` returns `'nav_menu'` — that's the whole wiring of the repository to its model and taxonomy.

#### `get( mixed $source ): ?Menu`

Resolves a `Menu`, trying in order: an existing `Menu` instance (returned as-is), a **theme location key** (a string matched against `get_nav_menu_locations()` and resolved via `wp_get_nav_menu_object()`), then anything `TermRepository::get()` accepts — a `WP_Term`, term ID, slug, or name. Returns `null` when nothing matches. Throws `RepositoryNotInitialized` when the repository was never registered with the Manager.

```php
use Wpify\Model\Manager;
use Wpify\Model\MenuRepository;

$menu_repo = ( new Manager() )->get_repository( MenuRepository::class );
$menu      = $menu_repo->get( 'primary' );   // theme location key wins first
$menu      = $menu_repo->get( 'main-menu' ); // then term slug or name
$menu      = $menu_repo->get( 42 );          // or term ID
// result: Wpify\Model\Menu instance, or null when nothing matches
```

At the WordPress layer, a location lookup calls `get_nav_menu_locations()` (cached per repository instance) and `wp_get_nav_menu_object()`; all other sources go through the normal term lookup.

#### `items( mixed $source, string $return = self::RETURN_OBJECTS ): array`

Convenience shortcut: calls `get( $source )` and returns the menu's `children`. Returns an empty array when the menu is not found, so you can iterate the result without a null check. The `$return` argument takes one of two class constants:

| Constant | Value | Meaning |
|---|---|---|
| `MenuRepository::RETURN_OBJECTS` | `'objects'` | `items()` returns `MenuItem[]` models (default). |
| `MenuRepository::RETURN_ARRAY` | `'array'` | `items()` returns nested plain arrays via `to_array()`. |

```php
$items = $menu_repo->items( 'primary' );
// result: MenuItem[] — top-level items, deeper levels in each item's ->children
```

With `RETURN_ARRAY` you get the whole tree as nested plain arrays — handy for a REST response, but heavier: it runs a full `to_array()` pass that force-resolves every lazy property of the menu and every item.

```php
use Wpify\Model\MenuRepository;

$items = $menu_repo->items( 'footer', MenuRepository::RETURN_ARRAY );
// result: array of nested associative arrays, ready for wp_send_json()
```

### MenuItemRepository

Internal repository binding `MenuItem` to the `nav_menu_item` post type: `model()` returns `MenuItem::class`, `post_types()` returns `array( 'nav_menu_item' )`. It inherits the full `PostRepository` API (see [Post models](post.md)), but you should not call it directly — get items through `Menu::$children` or `MenuRepository::items()`, because items fetched directly lack tree data (see [Gotchas](#gotchas)) and saving them does not round-trip nav fields.

## Behavior notes

- **Children tree resolution**, step by step: first access to `Menu::$children` calls `wp_get_nav_menu_items( $menu->id )`; each raw item is wrapped as a `MenuItem` via `MenuItemRepository::get()`; items are then nested by `menu_item_parent` — top-level items (`menu_item_parent == 0`) get their descendants filled recursively into `$children` — and the result is cached on the model instance.
- The one-time write to the read-only `MenuItem::$children` works because read-only enforcement only blocks writes once a non-empty value is cached; see [property resolution](../../concepts/property-resolution.md).
- **Location cache:** `get_nav_menu_locations()` is cached on the repository instance once it returns a non-empty result. While the lookup comes back empty (no menu assigned to any location yet), every `get()` call re-fetches; after the first non-empty fetch, locations registered later are invisible to that instance.
- **`Menu::to_array()`** always serializes `'children'` recursively, regardless of the `$recursive` argument you pass.
- **Saving:** `MenuRepository::save()` (inherited from `TermRepository`) persists term fields only, via `wp_update_term()` / `wp_insert_term()`. `$children` carries a relation attribute, not `#[SourceObject]` or `#[Meta]`, so menu items are never persisted by saving the menu.
- `is_current` and `is_highlighted` are cached on first read, like every model property — evaluate them in the template context where they should be computed, and use `refresh()` to re-evaluate.
- The `#[MenuItemsRelation]` and `#[AliasOf]` attributes used here are documented on the [attributes reference](../attributes.md).

## Gotchas

> [!WARNING]
> Menus are effectively read-only through this library. Saving a `Menu` never persists its items (see behavior notes), and saving a `MenuItem` does not round-trip nav-specific fields (`url`, `target`, `attr_title`, …): WordPress core stores them in post meta (`_menu_item_url` etc.), but these props are `#[SourceObject]`, so `PostRepository::save()` passes them as top-level `wp_insert_post()` args, which ignores them. Manage menu contents in wp-admin; use the models for reading and rendering.

- **A theme location key wins over a slug or name.** If a menu's slug collides with a registered location key, `get()` returns the menu *assigned to that location*, not the menu with that slug. Fix: fetch by term ID when names collide.
- **A location with no menu assigned falls through** to the normal term lookup with the original string, which usually returns `null`. Fix: always null-check the result of `get()`.
- **The location cache is per repository instance** — once a `get()` has fetched a non-empty locations array, locations registered later are not seen by that instance. Fix: register locations (`register_nav_menus()`) before the first lookup, on `after_setup_theme` as usual.
- **`MenuItem::$children` is only filled through the menu tree.** An item fetched directly via `MenuItemRepository` has an empty `$children`, which also makes `is_highlighted` degrade to `is_current`. Fix: always obtain items via `Menu::$children` or `MenuRepository::items()`.
- **`$item_children` is deprecated and always empty.** Fix: use `$children`.
- **`is_current` only makes sense for post-type items inside the loop.** It compares `object_id` to `get_the_ID()`: for a taxonomy item, `object_id` is a `term_id` that can coincidentally equal a post ID (false positive), and outside the loop `get_the_ID()` returns `false`, so `is_current` is always `false`. Fix: for taxonomy items, compare `object_id` against `get_queried_object_id()` yourself.
- **`items( ..., RETURN_ARRAY )` is noticeably heavier** than the default — it force-resolves every lazy property of every item. Fix: stick with `RETURN_OBJECTS` unless you need serializable output.
