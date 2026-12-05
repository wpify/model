# Model

Reference for the abstract `Wpify\Model\Model` class — the base class every model extends. Models hold the data, repositories talk to WordPress, the Manager wires them together: a model never queries the database itself; it resolves its properties lazily through its [repository](repository.md).

This page is a lookup reference. For the full explanation of how lazy properties resolve, see [Property resolution](../concepts/property-resolution.md); for shaping properties with accessors and attributes, see [Model properties](../guides/model-properties.md).

## Class overview

`Wpify\Model\Model` is abstract — you always work with a subclass (built-in models like `Post` and `Term`, or your own). It implements three interfaces:

| Interface | What it provides |
|---|---|
| `Wpify\Model\Interfaces\ModelInterface` | The model contract: `manager()`, `source()`, `reflection()`, `props()`, `refresh()`, `to_array()` |
| `IteratorAggregate` | `foreach ( $model as $prop => $value )` iteration |
| `ArrayAccess` | `$model['title']` style access |

The class declares no public properties of its own. Subclasses declare typed public properties decorated with [source attributes](attributes.md); the constructor reads every declared property via reflection — with no visibility filter — and unsets each one, so every later read and write goes through the magic `__get`/`__set` accessors.

## Constructor

#### `__construct( Manager $repository_manager, array $data = array() )`

Builds the per-property metadata registry from the subclass's declared properties and looks up the model's repository from [the Manager](manager.md). The reflection loop applies no visibility filter, so protected and private properties are registered too — model properties are public by convention, not because the constructor skips anything else. Throws `RepositoryNotFoundException` when the exact model class is not registered — a model cannot exist without a registered repository.

> [!WARNING]
> The `$data` parameter is accepted but **completely ignored** — `new Book( $manager, array( 'title' => 'Dune' ) )` produces an empty model and silently discards the array. Always hydrate through the repository's `create()` instead.

You rarely construct models directly; let the repository do it.

```php
use Wpify\Model\Manager;
use Wpify\Model\PostRepository;

$manager    = new Manager();
$repository = $manager->get_repository( PostRepository::class );
$post       = $repository->create( array( 'title' => 'Hello' ) );
// result: unsaved Post model, $post->title === 'Hello'
```

`create()` builds the model in memory only — nothing is written to WordPress until you call the repository's `save()` (see [Persistence](../concepts/persistence.md)).

## Methods

### `source( mixed $source = null ): mixed`

Combined getter/setter for the source object — the raw WordPress object the model wraps (`WP_Post`, `WP_Term`, `WC_Product`, a custom-table row…). Passing a non-null value replaces the source; the current source is always returned.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$source` | `mixed` | `null` | New source object to set; `null` leaves the current one in place |

Use it when you need the underlying WP object for an API the model does not expose.

```php
$post    = $repository->get( 123 ); // PostRepository::get() loads the post via get_post()
$wp_post = $post->source();
// result: the WP_Post object for post 123
```

> [!NOTE]
> You cannot reset the source back to `null` through this method — `source( null )` is a read, not a write.

### `props(): array`

Returns the model's internal property registry: one metadata array per declared property, including any cached value. Repository authors consume this shape in `resolve_property()` and `collect_persistable_props()` (see [Repository](repository.md)).

| Key | Meaning |
|---|---|
| `name` | Property name |
| `type` | Declared PHP type name; `'string'` when the property is untyped |
| `readonly` | `true` when the property carries `#[ReadOnlyProperty]` |
| `default` | The property's declared default value (or `null`) |
| `allows_null` | Whether the declared type is nullable; `false` for untyped properties |
| `source` | The property's source attribute instance (`#[SourceObject]`, `#[Meta]`, a relation…); absent when it has none. Only the last source attribute on a property wins |
| `value` | The resolved, cached value; absent until first read, cleared by `refresh()`/`unset()` |

```php
$props = $post->props();
echo $props['title']['type'];
// result: 'string'
```

### `manager(): Manager`

Returns [the Manager](manager.md) the model was constructed with. Handy inside `get_*` accessor methods that need another repository.

```php
use Wpify\Model\UserRepository;

$users = $post->manager()->get_repository( UserRepository::class );
// result: the registered UserRepository instance
```

### `reflection( ?ReflectionObject $reflection = null ): ReflectionObject`

Combined getter/setter for the `ReflectionObject` the constructor uses to discover properties. Subclasses can override it to supply a different reflection (for example to expose a parent class's private properties); most code never touches it.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$reflection` | `?ReflectionObject` | `null` | Reflection to set; `null` returns the current one |

### `refresh( mixed $source = null ): void`

Clears every cached property value, forcing lazy re-resolution on next access — the documented way to re-read a model after something changed it outside the library.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$source` | `mixed` | `null` | Optional replacement source object; a falsy value keeps the current source |

```php
update_post_meta( $post->id, 'isbn', '978-0441172719' );
$post->refresh();
// result: caches dropped; next property read re-resolves from WordPress
```

Pass a fresh source object to swap the underlying WP object at the same time.

```php
$post->refresh( get_post( $post->id ) );
// result: caches dropped and the source WP_Post replaced with a fresh copy
```

### `to_array( array $props = array(), array $recursive = array() ): array`

Converts the model to a plain `[ prop => value ]` array.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `$props` | `array` | `array()` | Property names to include; empty means **all** declared properties |
| `$recursive` | `array` | `array()` | Properties whose model values (or arrays of models) are themselves converted via `to_array()` |

```php
$data = $post->to_array( array( 'id', 'title' ) );
// result: [ 'id' => 123, 'title' => 'Hello world' ]
```

Listing a relation property in `$recursive` converts the related model too, instead of returning a model object.

```php
$data = $post->to_array( array( 'id', 'title', 'author' ), array( 'author' ) );
// result: [ 'id' => 123, 'title' => 'Hello world', 'author' => [ 'id' => 1, ... ] ]
```

> [!NOTE]
> Calling `to_array()` with no `$props` resolves **every** declared property, including relations — each unresolved property can trigger WordPress queries (`get_post_meta`, term lookups, related-model loads). Pass an explicit `$props` allow-list for cheap serialization.

## Magic property access

### `__get( string $name )`

Reading a property returns the cached value if present; otherwise it asks the repository to resolve it (accessor method → source attribute → type coercion), falls back to the declared default when resolution yields `null`, and caches the result. The full pipeline is documented in [Property resolution](../concepts/property-resolution.md).

```php
echo $post->title;
// result: 'Hello world' — resolved from WP_Post->post_title on first read, cached after
```

Reading a property that is not declared on the model throws `PropertyNotDefinedException`.

> [!NOTE]
> A resolved value of `null` is not treated as cached (the cache check uses `isset()`), so a property whose value and default are both `null` re-resolves on every read.

### `__set( string $name, mixed $value )`

Writing a property checks the `#[ReadOnlyProperty]` guard, calls a `set_{$name}()` method if the model defines one, otherwise coerces the value to the declared type and caches it. `#[AccessorObject]` properties additionally write through to the source object immediately on assignment. `#[Meta]` write-through depends on the model family: WooCommerce models (`Product`, `Order`, `OrderItem`) stage the value into the WC source object via `update_meta_data()` and `Site` writes to the database immediately via `update_site_meta()`, while for post, user, term, and comment models the assignment only updates the cache — their meta is persisted when the repository's `save()` runs.

```php
$post->title = 'New title';
// result: cached on the model; written to wp_posts only after $repository->save( $post )
```

> [!NOTE]
> The readonly guard throws `ReadOnlyPropertyException` only when the property already holds a non-empty cached value — an unresolved (or empty) readonly property accepts writes. Details in [Property resolution](../concepts/property-resolution.md).

### `__isset( $prop )` and `__unset( $prop )`

`isset()` reports whether the property is **declared** on the model — not whether it currently holds a value. `unset()` clears only the cached value; the property stays declared and re-resolves on the next read.

```php
isset( $post->title );  // result: true — 'title' is a declared property
unset( $post->title );  // result: cache cleared; next read re-resolves from the source
```

## ArrayAccess and iteration

Models can be read and written with array syntax and iterated with `foreach`.

| Operation | Behavior |
|---|---|
| `$model['title']` | Same lazy resolution as `$model->title`; unknown keys return `null` instead of throwing |
| `$model['title'] = $v` | Writes the raw value straight into the cache — **bypasses** readonly checks, `set_*` setters, type coercion, and meta/accessor write-through |
| `isset( $model['title'] )` | `true` when the property is declared, regardless of value |
| `unset( $model['title'] )` | Clears the cached value only |
| `foreach ( $model as $k => $v )` | Iterates over `to_array()` — fully resolves the model first |

```php
echo $post['title'];
// result: 'Hello world' — same value as $post->title
```

> [!WARNING]
> `$model['prop'] = $value` skips every guard the object syntax enforces: no readonly check, no type coercion, no `set_*` hook, no write-through. Prefer `$model->prop = $value` unless you deliberately need a raw cache write.

> [!NOTE]
> Iterating a model (`foreach`, `iterator_to_array()`) calls `to_array()` with no allow-list, resolving every property and relation — potentially many queries per model.

## Exceptions

All library exceptions extend `Wpify\Model\Exceptions\ModelException`, so `catch ( ModelException $e )` catches everything. `Model` itself throws:

| Exception | Thrown by | When |
|---|---|---|
| `RepositoryNotFoundException` | `__construct` | The model class has no registered repository in the Manager |
| `PropertyNotDefinedException` | `__get` | Reading a property that is not declared on the model |
| `ReadOnlyPropertyException` | `__set` | Writing a `#[ReadOnlyProperty]` property that already holds a non-empty cached value |

> [!NOTE]
> Known limitation: writing to an *undeclared* property does not throw `PropertyNotDefinedException` — only reads do. The write emits "Undefined array key" PHP warnings but silently succeeds, creating a phantom cache entry for the misspelled name; later reads of that name return the stored value instead of throwing, so the typo is masked rather than reported. Only reading an undeclared property that was never written throws.

See [Troubleshooting](../guides/troubleshooting.md) for the error-message-to-fix map.

## Related

- [Property resolution](../concepts/property-resolution.md) — the full `__get`/`__set` pipeline
- [Persistence](../concepts/persistence.md) — what `save()`/`delete()` do per model family
- [Architecture](../concepts/architecture.md) — how models, repositories, and the Manager fit together
- [Repository](repository.md) — the shared repository contract (`create()`, `resolve_property()`, coercion)
- [Manager](manager.md) — registering and looking up repositories
- [Attributes](attributes.md) — every source and relation attribute
- [Model properties](../guides/model-properties.md) — accessors, readonly, defaults, `to_array()` patterns

`ModelException` also accepts an optional fourth constructor argument, `?Throwable $previous`, without changing the existing third `WP_Error` argument. Transaction rollback errors use it to retain the original failure through `getPrevious()`.
