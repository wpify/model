# Working with navigation menus

After this page you can load a WordPress navigation menu as a typed model, walk its nested item tree, and render a nav — including current-page highlighting — without touching `wp_nav_menu()`.

**Prerequisites:** [Installation](../getting-started/installation.md) · [Architecture](../concepts/architecture.md)

Two built-in models cover menus: `Menu` extends `Term` (a menu is a term in the `nav_menu` taxonomy) and `MenuItem` extends `Post` (each item is a `nav_menu_item` post decorated by WordPress). The Manager registers `MenuRepository` and `MenuItemRepository` by default, so no extra registration is needed.

> [!NOTE]
> `MenuItemRepository` is marked `@internal` — you should not call it directly; go through `MenuRepository` instead. It still must be registered (the Manager does this by default), because resolving `Menu::$children` looks up the repository for `MenuItem::class` and fails with `RepositoryNotFoundException` without it.

## Getting a menu by theme location

`MenuRepository::get()` accepts a theme location key — the string you passed to `register_nav_menus()` — and returns the menu currently assigned to that location, or `null` when nothing matches.

```php
use Wpify\Model\Manager;
use Wpify\Model\MenuRepository;

$manager   = new Manager();
$menu_repo = $manager->get_repository( MenuRepository::class );

$menu = $menu_repo->get( 'primary' ); // theme location key
echo $menu->name; // result: Main navigation
```

At the WordPress layer, `get()` calls `get_nav_menu_locations()` once and resolves the assigned menu via `wp_get_nav_menu_object()`; non-location sources fall through to a normal term lookup (`get_term()` / `get_term_by()`).

> [!NOTE]
> **Location wins over slug and name.** If the string matches a registered location key, you get the menu assigned to that location — even if another menu has that exact slug or name. Also, the locations array is cached per repository instance on the first `get()` call that finds any assigned locations (caching is skipped while the array is empty), so locations assigned later are invisible to an instance that has already cached a non-empty set. A location key with no menu assigned falls through to the plain term lookup, which usually returns `null`.

## Getting a menu by ID, slug, or name

Anything `TermRepository::get()` accepts also works: a term ID, a slug, a name, or a `WP_Term` object. Always check the return value — `get()` returns `null` for menus it cannot find.

```php
$menu = $menu_repo->get( 42 );          // term ID
$menu = $menu_repo->get( 'main-menu' ); // slug (falls back to name)
echo $menu ? $menu->name : 'not found'; // result: Main navigation
```

## Listing menus

`find_all()` returns every menu on the site, including menus with no items.

```php
$menus = $menu_repo->find_all();
echo implode( ', ', array_map( fn( $m ) => $m->name, $menus ) );
// result: Main navigation, Footer, Social links
```

This runs a `WP_Term_Query` over the `nav_menu` taxonomy. Plain `find( $args )` passes your args through to `WP_Term_Query`, whose default `hide_empty` hides menus that have no items — use `find_all()` or pass `'hide_empty' => false` when you want all of them.

## Reading the item tree

`Menu::$children` is the nested item tree: an array of top-level `MenuItem` models, each with its own `$children`. It is lazy — resolved on first access, then cached on the model instance.

```php
$menu = $menu_repo->get( 'primary' );

foreach ( $menu->children as $item ) {
	echo $item->title, ' -> ', $item->url, PHP_EOL;
}
// result: Home -> https://example.com/
//         Books -> https://example.com/books/
```

First access triggers exactly one `wp_get_nav_menu_items()` call; each returned item is wrapped as a `MenuItem` model and nested under its parent using `menu_item_parent`.

> [!NOTE]
> Two deprecated aliases exist: `Menu::$items` is an `#[AliasOf( 'children' )]` for `Menu::$children` and still works, while `MenuItem::$item_children` is **non-functional and always resolves to an empty array**. Use `$children` on both models.

### MenuItem properties

The nav-specific properties declared on `MenuItem`:

| Property | Type | Source | Notes |
|---|---|---|---|
| `db_id` | `int` | `#[SourceObject]` | The menu item's own post ID. |
| `menu_item_parent` | `int` | `#[SourceObject]` | Parent item's DB ID; `0` for top-level items. |
| `object_id` | `int` | `#[SourceObject]` | ID of the linked object (post ID, `term_id`, …). |
| `object` | `string` | `#[SourceObject]` | Linked object type: `"page"`, `"category"`, `"custom"`, … |
| `custom` | `string` | `#[SourceObject]` | Custom field of the decorated nav item. |
| `type_label` | `string` | `#[SourceObject]` | Human-readable label of the item type. |
| `title` | `string` | `#[SourceObject]` | The navigation label. |
| `url` | `string` | `#[SourceObject]` | Link target URL. |
| `target` | `string` | `#[SourceObject]` | Link `target` attribute (e.g. `_blank`). |
| `attr_title` | `string` | `#[SourceObject]` | Link `title` attribute. |
| `description` | `string` | `#[SourceObject]` | Item description. |
| `classes` | `array` | `#[SourceObject]` | CSS classes for the item's `<li>`. |
| `xfn` | `string` | `#[SourceObject]` | Link relationship (XFN). |
| `children` | `MenuItem[]` | tree builder | Filled when the parent `Menu` tree is built; read-only. |
| `item_children` | `MenuItem[]` | — | Deprecated, always empty — use `children`. |
| `is_current` | `bool` | computed | `get_is_current()`: `object_id === get_the_ID()`. |
| `is_highlighted` | `bool` | computed | `get_is_highlighted()`: current, or any descendant is. |

`MenuItem` extends `Post`, so it also inherits every `Post` property (`id`, `menu_order`, `post_type`, …) — see the [Menu model reference](../reference/models/menu.md) for the full list. Note that `title` here is the navigation label, not `post_title` as on every other `Post` subclass.

> [!NOTE]
> `$children` is only populated when items come from `Menu::$children` or `MenuRepository::items()` — a `MenuItem` fetched any other way has an empty `$children`, which also makes `is_highlighted` collapse to `is_current`.

## Getting items without the menu model

`items( $source, $return )` is a shortcut that resolves the menu and returns its `children` directly; `$source` accepts everything `get()` does. With the default `MenuRepository::RETURN_OBJECTS` you get `MenuItem[]`, and an empty array when the menu is not found.

```php
$items = $menu_repo->items( 'primary' );
echo $items[0]->title; // result: Home
```

Pass `MenuRepository::RETURN_ARRAY` to get nested plain arrays instead — handy for a REST response, since `Menu::to_array()` always serializes `children` recursively.

```php
use Wpify\Model\MenuRepository;

$items = $menu_repo->items( 'footer', MenuRepository::RETURN_ARRAY );
// result: [ [ 'title' => 'About us', 'url' => 'https://example.com/about/', 'children' => [], ... ], ... ]
```

> [!NOTE]
> `RETURN_ARRAY` runs a full `to_array()` pass, resolving every lazy property of the menu and every item — noticeably heavier than `RETURN_OBJECTS`. Prefer objects unless you actually need arrays.

## Highlighting the current page

`is_current` tells you whether an item points at the post currently being viewed; `is_highlighted` also returns `true` when any descendant item is current — ideal for keeping a top-level item active while on a subpage.

```php
foreach ( $menu_repo->items( 'primary' ) as $item ) {
	echo $item->title, $item->is_highlighted ? ' (active)' : '', PHP_EOL;
}
// result: Home
//         Books (active)
```

> [!NOTE]
> `is_current` compares `object_id` against `get_the_ID()`, which reads the global post: on a singular page that is the queried post even in the header, on an archive it is the current post of the main query, and it is `false` only when no post global is set (e.g. REST or cron context). For a taxonomy item `object_id` is a `term_id` that can coincidentally equal a post ID. Both flags are cached on first read — read them in the template context where they should be evaluated.

## Rendering a nav from the tree

Because every item carries its own `$children`, a short recursive function replaces `wp_nav_menu()` and gives you full markup control.

```php
<?php

use Wpify\Model\Manager;
use Wpify\Model\MenuRepository;

function render_menu_items( array $items ): void {
	echo '<ul>';

	foreach ( $items as $item ) {
		printf(
			'<li class="%s"><a href="%s"%s>%s</a>',
			esc_attr( implode( ' ', $item->classes ) . ( $item->is_highlighted ? ' active' : '' ) ),
			esc_url( $item->url ),
			$item->target ? ' target="' . esc_attr( $item->target ) . '"' : '',
			esc_html( $item->title )
		);

		if ( $item->children ) {
			render_menu_items( $item->children );
		}

		echo '</li>';
	}

	echo '</ul>';
}

$manager   = new Manager();
$menu_repo = $manager->get_repository( MenuRepository::class );

render_menu_items( $menu_repo->items( 'primary' ) );
```

## What saving supports

Menus are read-mostly in this library. `MenuRepository` inherits full CRUD from `TermRepository`, so `save()` persists the term fields — `name`, `slug`, `description`, `group`, `parent_id`, `alias_of` — via `wp_update_term()` (or `wp_insert_term()` for a new menu), plus any `#[Meta]` properties via `update_term_meta()`.

```php
$menu = $menu_repo->get( 'primary' );
$menu->name = 'Primary navigation';
$menu_repo->save( $menu ); // calls wp_update_term() on the nav_menu term
// result: menu renamed; its items are untouched
```

> [!WARNING]
> **Menu items cannot be saved through this library.** `Menu::$children` is a relation property, so saving the menu never touches its items. Saving a `MenuItem` directly is worse: nav-specific properties (`url`, `target`, `attr_title`, …) are `#[SourceObject]` props, so the repository passes them as top-level `wp_insert_post()` arguments — which WordPress ignores, because it stores them in `_menu_item_*` post meta. The nav fields are silently dropped. Treat menu items as read-only and manage menu structure in the WordPress admin (or via `wp_update_nav_menu_item()`).

## Related

- [Menu model reference](../reference/models/menu.md) — full property tables and repository method signatures
- [Term model reference](../reference/models/term.md) — the inherited term surface (`Menu extends Term`)
- [Post model reference](../reference/models/post.md) — the inherited post surface (`MenuItem extends Post`)
- [Relations guide](relations.md) — `MenuItemsRelation` and the other relation attributes
- [Querying guide](querying.md) — `get()`/`find()` semantics across model families
- [Attributes reference](../reference/attributes.md)
- [Troubleshooting](troubleshooting.md)
