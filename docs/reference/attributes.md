# Attributes

You'd land here to look up any of the 17 PHP attributes in `Wpify\Model\Attributes` — the annotations that tell a repository where a model property's value comes from and where it goes on save.

All of them are declared `#[Attribute( Attribute::TARGET_PROPERTY )]`: they go on **public model properties only**. Most implement `SourceAttributeInterface` (a `get()` the repository calls during lazy [property resolution](../concepts/property-resolution.md)); `Meta` and `AccessorObject` additionally have a `set()` invoked on assignment; `PostTermRelation` and `PostTermsRelation` have a `persist()` invoked on save; `ReadOnlyProperty` is a bare marker with no interface.

> [!NOTE]
> A property stores only the **last** source attribute declared on it — stacking two source attributes silently ignores the first. Stacking `#[ReadOnlyProperty]` on top of a source attribute is fine, because it is a marker, not a source.

## At a glance

| Attribute | Reads from | Write path | Built-in users |
|---|---|---|---|
| [`SourceObject`](#sourceobject) | property (dot-path) on the source object | `data` bucket on repository `save()` | Comment, MenuItem, Post, Term, Site, User |
| [`Meta`](#meta) | `get_post_meta` / `get_user_meta` / `get_term_meta` / `get_comment_meta` / `get_site_meta` / WC `get_meta` | varies by family (see table below) | Attachment, Post, Site, User |
| [`AccessorObject`](#accessorobject) | getter method on the source object | setter method, immediately on assignment (in memory) | Order, OrderItem, OrderItemLine, OrderItemShipping, Product |
| [`AliasOf`](#aliasof) | another property of the same model | none (read-through alias) | Menu |
| [`ManyToOneRelation`](#manytoonerelation) | target repository `get()` by foreign-key property | none | Post, Term, Site, Product |
| [`IdsRelation`](#idsrelation) | target repository `find_by_ids()` | none | custom models only |
| [`PostTermRelation`](#posttermrelation) | first term from `find_terms_of_post()` | `wp_set_post_terms()` via `PostRepository::save()` only | custom models only |
| [`PostTermsRelation`](#posttermsrelation) | `find_terms_of_post()` | `wp_set_post_terms()` via `PostRepository::save()` only | Post, Product |
| [`TermPostsRelation`](#termpostsrelation) | target repository `find_all_by_term()` | none | Category, PostTag, ProductCat |
| [`ChildPostsRelation`](#childpostsrelation) | own repository `find_child_posts_of()` | none | Post |
| [`ChildTermsRelation`](#childtermsrelation) | own repository `find_child_terms_of()` | none | Term |
| [`TopLevelPostParentRelation`](#toplevelpostparentrelation) | `get_ancestors()` by post type | none | Post |
| [`TopLevelTermParentRelation`](#topleveltermparentrelation) | `get_ancestors()` by taxonomy | none | Term |
| [`MenuItemsRelation`](#menuitemsrelation) | `wp_get_nav_menu_items()` | none | Menu |
| [`OrderItemsRelation`](#orderitemsrelation) | `WC_Abstract_Order::get_items()` | none | Order |
| [`ReadOnlyProperty`](#readonlyproperty) | — (marker) | blocks overwrite of a non-empty cached value; excluded from save | MenuItem, Order, Term, Post, Site, Product, User |
| [`Column`](#column) | column of a custom table row | `CustomTableRepository::save()` | custom models only |

## Source attributes

### SourceObject

Maps a property to a (possibly dotted) property path on the model's raw source object — the `WP_Post`, `WP_Term`, `WP_User`, `WP_Comment`, or `WP_Site` the model wraps.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `key` | `?string` | `null` | Property name or dot-path (`'nested.value'`) on the source object. The model property's own name is used when `null`. |

This is how the built-in `Post` model renames raw `WP_Post` fields to friendlier property names:

```php
use Wpify\Model\Attributes\SourceObject;

#[SourceObject( 'ID' )]
public int $id = 0;

#[SourceObject( 'post_title' )]
public string $title = '';

#[SourceObject] // key defaults to the property name: 'ping_status'
public string $ping_status = 'open';
```

**Used by built-in models:** Comment, MenuItem, Post, Term, Site, User.

`SourceObject` has no `set()` — assigning to the property only caches the value on the model. On repository `save()`, `collect_persistable_props()` puts the value into the `data` bucket under `key ?? property name`, which is how `$post->title` becomes `post_title` in `wp_update_post()`. See [persistence](../concepts/persistence.md) for the per-family write calls.

> [!NOTE]
> A dotted `key` (`'nested.value'`) works for reading, but on save it becomes a literal `'nested.value'` data key — effectively read-only for the Post, Term, Comment, and Site families. The exception is User: its `data.*` keys do persist, because `UserRepository::save()` strips the `data.` prefix from every collected data key before calling `wp_insert_user()` / `wp_update_user()`.

### Meta

Maps a property to WordPress or WooCommerce metadata, dispatching on the model's base class (`Post` → `get_post_meta()`, `User` → `get_user_meta()`, `Term` → `get_term_meta()`, `Comment` → `get_comment_meta()`, `Site` → `get_site_meta()`, WooCommerce models → the WC object's `get_meta()`).

| Parameter | Type | Default | Description |
|---|---|---|---|
| `meta_key` | `?string` | `null` | Meta key to read/write. The property name is used when `null`. |
| `single` | `bool` | `true` | Passed to the `get_*_meta()` call; `false` returns all values of the key as an array. |

A typical custom-model property — here on a `Book` model extending `Post`:

```php
use Wpify\Model\Attributes\Meta;

#[Meta( meta_key: '_price' )]
public float $price = 0.0;

#[Meta] // meta key defaults to the property name: 'isbn'
public string $isbn = '';
```

Reading resolves the meta lazily and caches it; writing is deferred to the repository for most families:

```php
use Wpify\Model\User;

$users = $manager->get_model_repository( User::class );
$user  = $users->get( 1 );
$user->nickname = 'danny';   // cached on the model only
$users->save( $user );       // result: meta persisted via wp_update_user() with meta_input
```

**Used by built-in models:** Attachment, Post, Site, User — and the dispatch also covers Term, Comment, Product, Order, and OrderItem subclasses.

> [!IMPORTANT]
> The Site branch requires multisite with the blogmeta table (`is_site_meta_supported()`) — on single-site, site meta reads return `null`. The WooCommerce branch requires WooCommerce.

**When the meta is actually written** differs by model family:

| Model family | When meta is written | Via |
|---|---|---|
| Post / Page / Attachment | on repository `save()` | `meta_input` of `wp_insert_post()` / `wp_update_post()` |
| Comment | on repository `save()` | `comment_meta` of `wp_insert_comment()` / `wp_update_comment()` |
| Term | on repository `save()` | `update_term_meta()` |
| User | on repository `save()` | `meta_input` of `wp_insert_user()` / `wp_update_user()` |
| Site | **immediately on assignment** | `update_site_meta()` (and again on `save()`) |
| Product / Order / OrderItem | on assignment, in memory only | WC `update_meta_data()`; hits the DB when `save()` calls the WC object's `save()` |

> [!NOTE]
> `UserRepository` stores boolean meta values as the strings `'true'` / `'false'`; type coercion converts them back to `bool` on read. Models outside the dispatch (for example custom table models) silently read and write `null` — use [`Column`](#column) there instead.

Renaming a property with a defaulted meta key changes the key it reads, so existing data appears lost — pin `meta_key:` explicitly for production models. The full story lives in the [meta fields guide](../guides/meta-fields.md).

### AccessorObject

Maps a property to getter/setter method calls on the model's source object — in practice the WooCommerce CRUD objects (`WC_Product`, `WC_Abstract_Order`, `WC_Order_Item*`), which is why every shipped use lives in the WooCommerce models.

> [!IMPORTANT]
> Requires WooCommerce in practice: no WordPress core object exposes the `get_*()` / `set_*()` CRUD convention this attribute calls.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `key` | `?string` | `null` | Overrides the property name used to build the method names (`get_{key}` / `set_{key}`). |
| `getter` | `string` | `''` | Exact getter method name; overrides the convention entirely. |
| `setter` | `string` | `''` | Exact setter method name; overrides the convention entirely. |

From the built-in `Product` model, including the `key:` override:

```php
use Wpify\Model\Attributes\AccessorObject;

#[AccessorObject]
public string $name = '';          // WC_Product::get_name() / set_name()

#[AccessorObject( key: 'featured' )]
public bool $is_featured = false;  // WC_Product::get_featured() / set_featured()
```

Assignment calls the setter immediately, mutating the in-memory WC object; nothing touches the database until the repository saves:

```php
use Wpify\Model\Product;

$products = $manager->get_model_repository( Product::class );
$product  = $products->get( 123 );
$product->name = 'New name';  // WC_Product::set_name() runs now, in memory
$products->save( $product );  // result: persisted via WC_Product::save()
```

**Used by built-in models:** Order, OrderItem, OrderItemLine, OrderItemShipping, Product.

> [!NOTE]
> If the source object is missing or the resolved method does not exist, `get()`/`set()` return `null` silently — no exception is thrown.

### AliasOf

Makes a property a read-through alias of another property on the same model.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `source_key` | `string` | — (required) | Name of the aliased property. |

The only shipped use is `Menu::$items`, kept as a deprecated alias of `$children`:

```php
use Wpify\Model\Attributes\AliasOf;
use Wpify\Model\Attributes\MenuItemsRelation;
use Wpify\Model\MenuItem;

#[MenuItemsRelation( MenuItem::class )]
public array $children = array();

/** @deprecated Use $children instead. */
#[AliasOf( 'children' )]
public array $items = array();
```

**Used by built-in models:** Menu.

> [!NOTE]
> Aliasing is read-only: writing to the alias only writes the alias's own cached value and never touches the original property. The alias also caches its own copy on first read, so later changes to the original are not reflected until `refresh()`.

## Relation attributes

Relations resolve other models lazily and cache the result on first read — they are re-queried only after `refresh()` or `unset( $model->prop )`. **Only `PostTermRelation` and `PostTermsRelation` persist on save, and only through `PostRepository::save()`** (and its Page/Attachment subclasses); every other relation is a read-only view. Realistic end-to-end examples for each live in the [relations guide](../guides/relations.md).

### ManyToOneRelation

Resolves a single related model from a foreign-key property, inferring the target model class from the annotated property's declared PHP type.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `source_key` | `string` | — (required) | Property on the same model holding the related model's id. |

From the built-in `Post` model — the `?User` type declaration decides which repository loads it:

```php
use Wpify\Model\Attributes\ManyToOneRelation;
use Wpify\Model\Attributes\ReadOnlyProperty;
use Wpify\Model\Attributes\SourceObject;
use Wpify\Model\User;

#[SourceObject( 'post_author' )]
public int $author_id = 0;

#[ReadOnlyProperty]
#[ManyToOneRelation( 'author_id' )]
public ?User $author = null;
```

Reading the property triggers one `get()` on the target repository:

```php
use Wpify\Model\Post;

$post = $manager->get_model_repository( Post::class )->get( 42 );
echo $post->author->display_name; // result: "Jane Doe" — loaded once via UserRepository::get()
```

**Used by built-in models:** Post (`$author`, `$parent`, `$featured_image`), Term (`$parent`), Site (`$admin_user`), Product (`$featured_image`).

> [!WARNING]
> The property's type declaration is load-bearing. An untyped property (or a type that is not a class) throws `RepositoryNotFoundException` on first read, and a union type causes a PHP fatal. A foreign-key value of `0` or `''` short-circuits to `null` without querying.

### IdsRelation

Resolves a list of models from an array of ids stored in another property, via the target repository's `find_by_ids()`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `source_key` | `string` | — (required) | Property on the same model holding the id array. |
| `target_entity` | `string` (class-string) | — (required) | Model class to load. |
| `args` | `array` | `array()` | Extra query args merged into the lookup. |

A `Book` model exposing hand-picked related books:

```php
use Wpify\Model\Attributes\IdsRelation;
use Wpify\Model\Attributes\Meta;

#[Meta( meta_key: '_related_book_ids' )]
public array $related_book_ids = array();

/** @var Book[] */
#[IdsRelation( 'related_book_ids', Book::class )]
public array $related_books = array();
```

**Used by custom models only.**

> [!NOTE]
> `args` only has an effect for repositories whose `find_by_ids( array $ids, array $args = array() )` accepts it — Post, Term, Comment, and Product. The User, Site, Order, OrderItem, and custom table repositories take only `$ids` and silently ignore `args`.

### PostTermRelation

Resolves a **single** term (the first one) of a taxonomy assigned to a post, and persists it back on save. Read: first result of the term repository's `find_terms_of_post()` (wrapping `get_the_terms()`); persist: `wp_set_post_terms()`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `target_entity` | `string` (class-string) | — (required) | Term-side model class (for example a custom `Genre extends Term`). |

A `Book` model with a primary genre (`Genre` being a custom term model from the [custom taxonomies guide](../guides/custom-taxonomies.md)):

```php
use Wpify\Model\Attributes\PostTermRelation;

#[PostTermRelation( Genre::class )]
public ?Genre $primary_genre = null;
```

Assign a term model and save through the post's repository to persist it:

```php
$book = $book_repository->get( 42 );
$book->primary_genre = $genre_repository->get( 7 );
$book_repository->save( $book ); // result: wp_set_post_terms() replaces the book's genre set
```

**Used by custom models only.**

> [!WARNING]
> `persist()` runs only from `PostRepository::save()` (and its Page/Attachment subclasses), and it **replaces all terms** of that taxonomy with the single assigned one (`wp_set_post_terms()` with `$append = false`). "First term" means whatever `get_the_terms()` returns first — there is no ordering guarantee.

### PostTermsRelation

Resolves **all** terms of a taxonomy assigned to a post, and persists the set back on save.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `target_entity` | `string` (class-string) | — (required) | Term-side model class. |

A `Book` model listing its genres:

```php
use Wpify\Model\Attributes\PostTermsRelation;

/** @var Genre[] */
#[PostTermsRelation( Genre::class )]
public array $genres = array();
```

Assign an array of term models and save through the post's repository:

```php
$book = $book_repository->get( 42 );
$book->genres = array( $genre_repository->get( 7 ) );
$book_repository->save( $book ); // result: wp_set_post_terms() replaces the book's genres
```

**Used by built-in models:** Post (`$categories` → `Category`, `$tags` → `PostTag`), Product (`$categories` → `ProductCat`).

> [!WARNING]
> `persist()` fires only in `PostRepository::save()`. `ProductRepository::save()` never calls attribute `persist()`, so assigning to `Product::$categories` and saving the product does **not** persist the categories — see the [WooCommerce guide](../guides/woocommerce.md) for the workaround.

> [!NOTE]
> The resolved term list is cached on the model; call `refresh()` or `unset( $model->prop )` to see term changes made outside the model.

### TermPostsRelation

From a term model, resolves all posts of the target model's post type assigned to that term, via the target repository's `find_all_by_term()` (a tax-query `WP_Query` for posts, the WC product query for products).

| Parameter | Type | Default | Description |
|---|---|---|---|
| `target_entity` | `string` (class-string) | — (required) | Post-side model class (for example `Post::class`, `Product::class`, or a custom `Book`). |

The inverse side of the book–genre pairing, on the `Genre` term model:

```php
use Wpify\Model\Attributes\TermPostsRelation;

/** @var Book[] */
#[TermPostsRelation( Book::class )]
public array $books = array();
```

**Used by built-in models:** Category and PostTag (`$posts` → `Post`), ProductCat (`$products` → `Product`).

Read-only — assigning to the property never persists anything. `PostRepository::find_all_by_term()` throws `IncorrectRepositoryException` if the term model's repository has no `taxonomy()` method.

### ChildPostsRelation

Resolves all posts whose `post_parent` is this model's id, by calling `find_child_posts_of()` on the model's **own** repository (a `WP_Query` under the hood). No parameters.

From the built-in `Post` model:

```php
use Wpify\Model\Attributes\ChildPostsRelation;

/** @var Post[] */
#[ChildPostsRelation]
public array $children = array();
```

**Used by built-in models:** Post (inherited by Page and Attachment).

Read-only. The repository is looked up by the model's own class, so a custom model needs its repository to implement `find_child_posts_of( ModelInterface $model ): array` — `PostRepository` subclasses inherit it; anything else throws `RepositoryMethodNotImplementedException` on first read.

### ChildTermsRelation

Resolves all child terms of this term, by calling `find_child_terms_of()` on the model's own repository (wrapping `get_terms()` with `child_of` and `hide_empty => false`). No parameters.

From the built-in `Term` model:

```php
use Wpify\Model\Attributes\ChildTermsRelation;

/** @var Term[] */
#[ChildTermsRelation]
public array $children = array();
```

**Used by built-in models:** Term (inherited by Category, PostTag, ProductCat, Menu).

Read-only. Like `ChildPostsRelation`, it throws `RepositoryMethodNotImplementedException` if the model's repository lacks `find_child_terms_of()`.

### TopLevelPostParentRelation

Resolves the top-most ancestor of a hierarchical post via `get_ancestors()`. No parameters.

From the built-in `Post` model:

```php
use Wpify\Model\Attributes\TopLevelPostParentRelation;

#[TopLevelPostParentRelation]
public ?Post $top_parent = null;
```

**Used by built-in models:** Post.

> [!NOTE]
> It returns `null` unless the model's repository handles **exactly one** post type — a custom repository spanning several CPTs silently yields `null`. A top-level post (no ancestors) also yields `null`, not itself.

### TopLevelTermParentRelation

Resolves the top-most ancestor of a hierarchical term via `get_ancestors()`, using the repository's `taxonomy()`. No parameters.

From the built-in `Term` model:

```php
use Wpify\Model\Attributes\TopLevelTermParentRelation;

#[TopLevelTermParentRelation]
public ?Term $top_parent = null;
```

**Used by built-in models:** Term (inherited by Category, PostTag, ProductCat, Menu).

Read-only. A top-level term yields `null`, not itself; unlike the post variant there is no multi-taxonomy guard — the repository's single `taxonomy()` is used as-is.

### MenuItemsRelation

Resolves a nav menu's items as a **nested tree** of `MenuItem` models: `wp_get_nav_menu_items()` fetches the flat list, each item is wrapped via the target repository, and items are nested into each parent's `children` property.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `target_entity` | `string` (class-string) | `MenuItem::class` | Model class for each menu item. |

From the built-in `Menu` model:

```php
use Wpify\Model\Attributes\MenuItemsRelation;
use Wpify\Model\MenuItem;

/** @var MenuItem[] */
#[MenuItemsRelation( MenuItem::class )]
public array $children = array();
```

Walk the tree level by level:

```php
use Wpify\Model\Menu;

$menu = $manager->get_model_repository( Menu::class )->get( 'main-menu' );
foreach ( $menu->children as $item ) {
	echo $item->title; // result: top-level item titles; nested items in $item->children
}
```

**Used by built-in models:** Menu.

> [!WARNING]
> If the menu does not exist, `wp_get_nav_menu_items()` returns `false`, `get()` raises a PHP warning iterating over it, and the property resolves to an empty array — no exception is thrown. Only access `$menu->children` on menus fetched through `MenuRepository`. See the [menus guide](../guides/menus.md).

### OrderItemsRelation

Resolves a WooCommerce order's items of one type as an array of `OrderItemLine`, `OrderItemShipping`, or `OrderItemFee` models, reading `$model->wc_order->get_items()`. Requires WooCommerce (flagged [above](#accessorobject)).

| Parameter | Type | Default | Description |
|---|---|---|---|
| `order_item_type` | `string` | `'line_item'` | One of `'line_item'`, `'shipping'`, `'fee'` — mapped to `OrderItemLine`, `OrderItemShipping`, `OrderItemFee`. |

From the built-in `Order` model — all three shipped uses:

```php
use Wpify\Model\Attributes\OrderItemsRelation;
use Wpify\Model\Attributes\ReadOnlyProperty;

#[ReadOnlyProperty]
#[OrderItemsRelation]
public array $line_items = array();

#[ReadOnlyProperty]
#[OrderItemsRelation( 'shipping' )]
public array $shipping_items = array();

#[ReadOnlyProperty]
#[OrderItemsRelation( 'fee' )]
public array $fee_items = array();
```

Iterate an order's line items:

```php
use Wpify\Model\Order;

$order = $manager->get_model_repository( Order::class )->get( 456 );
foreach ( $order->line_items as $item ) {
	echo $item->name; // result: product names of the order's line items (OrderItemLine[])
}
```

**Used by built-in models:** Order. See the [Order reference](models/order.md).

> [!NOTE]
> Any `order_item_type` other than the three accepted values throws `\UnhandledMatchError` on first read — the internal `match` has no default arm.

## Behavior attributes

### ReadOnlyProperty

Marker attribute that flags a property as read-only and excludes it from persistence. It has no parameters and no methods — the behavior lives in `Model::__set` and the repositories' save loops.

From the built-in `Post` model, stacked with a source attribute:

```php
use Wpify\Model\Attributes\ReadOnlyProperty;
use Wpify\Model\Attributes\SourceObject;

#[SourceObject]
#[ReadOnlyProperty]
public int $comment_count = 0;
```

**Used by built-in models:** MenuItem, Order, Term, Post, Site, Product, User.

> [!WARNING]
> The guard is "can't overwrite a resolved non-empty value", not "can never set": `Model::__set` throws `ReadOnlyPropertyException` only when the property already has a **non-empty cached value** — assignment succeeds while the value is unset or empty (`0`, `''`, `null`, `[]`). ArrayAccess writes (`$model['prop'] = …`) bypass the readonly check entirely. Either way, `collect_persistable_props()` and the family save loops skip readonly properties, so the value is never persisted.

## Custom table attributes

### Column

Maps a property to a database column of a custom table, carrying both the value resolution (reading the field off the fetched row, with `maybe_unserialize()`) and the DDL definition `CustomTableRepository` uses for auto-migration. This section covers the parameters; the walkthrough is in the [custom tables guide](../guides/custom-tables.md) and the repository half in the [CustomTableRepository reference](custom-table-repository.md).

| Parameter | Type | Default | Description |
|---|---|---|---|
| `name` | `string` | `''` | Column name; the property name is used when empty. |
| `type` | `string` | `''` | One of the type constants below; inferred from the PHP type when empty (`bool` → BOOLEAN, `int` → INT, `float` → DECIMAL, `string` → VARCHAR, `array`/`object` → TEXT). |
| `params` | mixed | `null` | Length/precision — scalar (`params: 100`) or array (`params: array( 10, 2 )`). |
| `unsigned` | `bool` | `false` | Adds `UNSIGNED`. |
| `nullable` | `bool` | `false` | Emits `NULL` instead of `NOT NULL` (only when `default` is empty). |
| `default` | `string` | `''` | `DEFAULT` clause; double-quoted for VARCHAR/TEXT, raw otherwise — so `default: 'CURRENT_TIMESTAMP'` works for timestamps. |
| `on_update` | `string` | `''` | Adds `ON UPDATE <value>`; such columns are skipped by `save()` (the database maintains them). |
| `auto_increment` | `bool` | `false` | Adds `AUTO_INCREMENT`. |
| `primary_key` | `bool` | `false` | Marks the primary key — used in the `WHERE` for updates and populated with `$wpdb->insert_id` after insert. |
| `unique` | `bool` | `false` | Creates a unique index during migration. |
| `foreign_key` | `array` | empty definition | Foreign key as `array( Column::FOREIGN_TABLE => …, Column::FOREIGN_COLUMN => …, Column::FOREIGN_SETTINGS => … )`; the table name gets `$wpdb->prefix` prepended by the repository. |

Column type constants, with the length applied when `params` is omitted:

| Constant | SQL type | Default params |
|---|---|---|
| `Column::TINYINT` | `tinyint` | 4 |
| `Column::INT` | `int` | 11 |
| `Column::BIGINT` | `bigint` | 21 |
| `Column::BOOLEAN` | `boolean` | — |
| `Column::DECIMAL` | `decimal` | (65, 10) |
| `Column::DATE` | `date` | — |
| `Column::DATETIME` | `datetime` | — |
| `Column::TIMESTAMP` | `timestamp` | — |
| `Column::TIME` | `time` | — |
| `Column::CHAR` | `char` | 1 |
| `Column::VARCHAR` | `varchar` | 255 |
| `Column::BLOB` | `blob` | — |
| `Column::TEXT` | `text` | — |
| `Column::ENUM` | `enum` | — |
| `Column::SET` | `set` | — |
| `Column::JSON` | `json` | — |

Properties of a `BookLoan` custom table model, including a primary key, a foreign key into `wp_posts`, and a database-maintained timestamp:

```php
use Wpify\Model\Attributes\Column;

#[Column( type: Column::INT, unsigned: true, auto_increment: true, primary_key: true )]
public int $id = 0;

#[Column( type: Column::BIGINT, unsigned: true, foreign_key: array(
	Column::FOREIGN_TABLE  => 'posts',
	Column::FOREIGN_COLUMN => 'ID',
) )]
public int $book_id = 0;

#[Column( type: Column::DATETIME )]
public string $loaned_at = '';

#[Column( type: Column::TIMESTAMP, default: 'CURRENT_TIMESTAMP', on_update: 'CURRENT_TIMESTAMP' )]
public string $updated_at = '';
```

**Used by custom models only** — no shipped model uses it; it is consumed by `CustomTableRepository` for schema generation, reads, and writes.

> [!WARNING]
> `get()` looks the value up on the row object by the **property name**, while `save()` writes using `name`. If `name:` differs from the property name, reads resolve the wrong (or missing) field — keep them identical, or alias the column in SQL.

> [!NOTE]
> JSON columns (`type: Column::JSON`) are `wp_json_encode()`d on save and decoded to associative arrays on read; every other column value goes through `maybe_serialize()` / `maybe_unserialize()`. Columns with `on_update` set are never written by `save()`. After an insert, the model's primary-key property is set to `$wpdb->insert_id`.

## Related

- [Property resolution](../concepts/property-resolution.md) — where attribute `get()` sits in the lazy `__get` flow
- [Persistence](../concepts/persistence.md) — what `save()` does with each attribute's values, per model family
- [Relations guide](../guides/relations.md) — tutorial-style examples for every relation attribute
- [Meta fields guide](../guides/meta-fields.md) — everything `#[Meta]`
- [Model properties guide](../guides/model-properties.md) — accessor methods, aliases, readonly, defaults
- [Custom tables guide](../guides/custom-tables.md) and [CustomTableRepository](custom-table-repository.md) — the `#[Column]` ecosystem
- [Repository](repository.md) — `resolve_property()`, `maybe_convert_to_type()`, `collect_persistable_props()`
