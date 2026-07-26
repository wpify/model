# Property resolution

**Reading a model property runs a fixed pipeline — cached value → `get_*` accessor method → source attribute → type coercion → declared default — and the result stays cached until you invalidate it.**

Models declare ordinary typed public properties, but you never actually read those properties: the `Model` constructor unsets every one of them, so all access goes through `__get`/`__set`. In line with the library's core rule — models hold the data, repositories talk to WordPress, the Manager wires them together — `Model::__get` does not resolve values itself; it delegates to the repository's `resolve_property()`. This page walks the entire flow in order: what the constructor records, what happens on read, how type coercion works, what happens on write, and how to invalidate the cache. Consult it whenever a property reads or writes something you did not expect.

## The running example

All snippets on this page use this bookstore model. It is a complete pasteable file: a `Book` custom post type model with meta-backed, computed, relation-typed, and read-only properties, plus its repository and the Manager registration.

```php
<?php

use Wpify\Model\Attachment;
use Wpify\Model\Attributes\Meta;
use Wpify\Model\Attributes\ReadOnlyProperty;
use Wpify\Model\Manager;
use Wpify\Model\Post;
use Wpify\Model\PostRepository;

class Book extends Post {
	#[Meta( meta_key: 'isbn' )]
	public string $isbn = '';

	#[Meta( meta_key: '_page_count' )]
	public ?int $page_count = null;

	// Typed with a model class: the raw meta value (an attachment ID)
	// is auto-loaded through AttachmentRepository during type coercion.
	#[Meta( meta_key: '_cover_id' )]
	public ?Attachment $cover = null;

	#[ReadOnlyProperty]
	#[Meta( meta_key: '_catalog_code' )]
	public string $catalog_code = '';

	// Computed property: no attribute needed, the get_* method wins.
	public string $citation = '';

	public function get_citation(): string {
		return $this->title . ' (ISBN ' . $this->isbn . ')';
	}
}

class BookRepository extends PostRepository {
	public function model(): string {
		return Book::class;
	}

	public function post_types(): array {
		return array( 'book' );
	}
}

$manager = new Manager( new BookRepository() );
```

## What the constructor records

When a model is constructed (`Repository::create()`, `get()`, and `find()` all do this for you), it reflects over every declared property, stores its metadata in an internal registry, and then `unset()`s the property itself. The reflection does not filter by visibility — a protected or private property is swept into the same machinery — so declare only public data properties on models. From that moment on the declared properties exist only for IDEs and static analysis — every runtime read and write is routed through the magic accessors and this registry.

Per property, the registry records:

| Key | Meaning |
| --- | --- |
| `name` | The property name. |
| `type` | The declared PHP type name; `'string'` when the property is untyped. |
| `readonly` | `true` when the property carries `#[ReadOnlyProperty]`. |
| `default` | The property's initialized default value, or `null` if it has none. |
| `allows_null` | Whether the declared type is nullable; `false` for untyped properties. |
| `source` | The property's source attribute instance (`#[SourceObject]`, `#[Meta]`, a relation…), if any. |
| `value` | The cached resolved value; absent until the first read. |

Two details matter in practice. If several source attributes are stacked on one property, only the **last** one is kept — `#[ReadOnlyProperty]` is not a source attribute, so stacking it on top is fine. And an untyped property is treated as a non-nullable `string`, so give every property a real type. The whole registry, including cached values, is available via `$model->props()` — useful when debugging resolution (see the [Model reference](../reference/model.md)).

## Reading a property

A read like `$book->isbn` walks this pipeline. Steps 2–4 live in `Repository::resolve_property()`; the rest is `Model::__get`.

```text
$book->isbn
   │
1. cached value in the registry? ── yes ──▶ return it
   │ no
2. Book defines get_isbn()?      ── yes ──▶ use its return value ──┐
   │ no                                                            │
3. source attribute get():                                         │
   #[Meta( meta_key: 'isbn' )]                                    │
   → get_post_meta( $book->id, 'isbn', true )                     │
   │                                                               │
4. maybe_convert_to_type() ◀───────────────────────────────────────┘
   → coerce the value to the declared type (string)
   │
5. result is null? ──▶ fall back to the declared default ( '' )
   │
6. cache the value in the registry, return it
```

Reading a property that was never declared skips this pipeline and throws `PropertyNotDefinedException` — the most common cause is a plain typo (see [Troubleshooting](../guides/troubleshooting.md)).

### Accessor methods win over attributes

If the model defines a `get_{prop}()` method, it is called and any source attribute on the property is ignored — this is how you add computed properties, and how you override where a built-in property comes from. The return value still goes through type coercion.

```php
$books = $manager->get_repository( BookRepository::class );
$book  = $books->get( 42 );
echo $book->citation;
// result: 'Dune (ISBN 9780441172719)' — built by get_citation(), no attribute involved
```

### Source attributes do the WordPress work

Without an accessor method, the property's source attribute resolves the value: `#[SourceObject]` reads a field off the raw source object (for `Book`, the `WP_Post`), `#[Meta]` calls the meta API (`get_post_meta()` here), and relation attributes run queries through other repositories. The [attributes reference](../reference/attributes.md) documents every source attribute. A property with neither an accessor method nor a source attribute resolves as `null` pushed through type coercion: a nullable property short-circuits to its declared default, but a non-nullable property gets the coerced `null` — `''`, `0`, `false`, or `[]` — and any non-empty declared default is silently ignored (`public string $binding = 'paperback';` reads as `''`).

```php
$book = $manager->get_repository( BookRepository::class )->get( 42 );
echo $book->isbn;
// result: '9780441172719' — from get_post_meta( 42, 'isbn', true ), now cached
```

### Type coercion

Every resolved value — whether it came from an accessor method or a source attribute — passes through `Repository::maybe_convert_to_type()`, which coerces it to the property's declared type. The rules, in the order they are checked:

| Declared type | Conversion rule |
| --- | --- |
| any nullable type, when the value is `null` or `''` | Short-circuit: the declared default is returned, no coercion runs. |
| `int` / `integer` | `intval()` |
| `float` | `floatval()` |
| `string` | `strval()` |
| `bool` / `boolean` | The literal strings `'true'` / `'false'` become booleans; anything else goes through `boolval()`. |
| `array` | A string value is `json_decode`d associatively; anything else is `(array)` cast. |
| `object` | A string value is `json_decode`d; anything else is `(object)` cast. |
| any existing class name | The value is passed to that model class's repository: `$repository->get( $value )` — this is how model-typed properties auto-load related models. |
| anything else | Returned unchanged. |

Two edge cases: a malformed JSON string on an `array`/`object` property decodes to `null` (no exception), and if the class-typed branch finds no registered repository for the class, the `RepositoryNotFoundException` is swallowed and the raw value is returned unchanged.

The class-name rule is the most powerful one — a property typed with a registered model class turns a stored ID into a loaded model with zero configuration:

```php
$book = $manager->get_repository( BookRepository::class )->get( 42 );
echo $book->cover->id;
// result: 15 — meta '_cover_id' held '15'; coercion loaded it via AttachmentRepository::get()
```

At the WordPress layer that read runs `get_post_meta( 42, '_cover_id', true )` and then `get_post( 15 )` inside `AttachmentRepository::get()`.

> [!NOTE]
> Nullable properties short-circuit coercion: when the raw value is `null` or `''`, the declared default is returned and no conversion runs. `?int $page_count = null` therefore reads as `null` when the meta row is missing — not `0`, as a non-nullable `int` would. If a property keeps returning its default, check whether it is nullable and its raw value empty.

### Caching

The final value is cached in the property registry, so the pipeline — including any meta lookups and relation queries — runs once per property. Later reads return the cached value until you invalidate it (see below); this also means a model does not notice changes made to the database behind its back.

> [!NOTE]
> A resolved value of `null` is never cached — the cache check uses `isset()`. A nullable property whose value is genuinely `null` therefore re-runs the whole pipeline on every read. That is safe, but for a relation property it can mean a repeated query on every access.

## Writing a property

An assignment like `$book->isbn = '9780441172719'` runs through `Model::__set` in this order:

1. **Read-only check** — throws `ReadOnlyPropertyException`, but only when the property is marked `#[ReadOnlyProperty]` *and* already holds a non-empty cached value.
2. **`set_{prop}()` hook** — if the model defines one, it is called *instead of* the default assignment and becomes fully responsible for storing the value.
3. **Coercion + cache** — otherwise the value goes through `maybe_convert_to_type()` (same table as above) and is cached. This is why assigning a raw ID to a model-typed property stores a loaded model: `$book->cover = 15` caches an `Attachment`.
4. **Write-through** — if the property's source attribute is an `#[AccessorObject]` or `#[Meta]`, its `set()` method is invoked immediately with the value you assigned.

Note that assigning does **not** persist anything for most model families — for a `Book`, both `$book->title` and `$book->isbn` only update the in-memory cache until you call `$books->save( $book )`. What `save()` does with the cached values is covered in [Persistence](./persistence.md).

### `set_*` hooks normalize on write

Define `set_{prop}( $value )` on the model to normalize values as they are assigned. Because the hook replaces the default assignment, it must cache the value itself — use the ArrayAccess form `$this['prop']`, which writes straight to the registry.

```php
// Inside the Book class: strip dashes from any assigned ISBN.
public function set_isbn( string $isbn ): void {
	$this['isbn'] = str_replace( '-', '', $isbn );
}
```

> [!WARNING]
> Never write `$this->isbn = $value` inside `set_isbn()` — that re-enters `__set`, which calls `set_isbn()` again, and the infinite recursion crashes PHP. Always use `$this['prop'] = $value` inside a `set_*` hook. Also note that a `set_*` hook bypasses type coercion — whatever it caches is what later reads return.

### Write-through on assignment

Step 4 means some source attributes react to assignment immediately, and the behavior differs by attribute and model family:

| Source attribute | What happens on assignment |
| --- | --- |
| `#[AccessorObject]` | Calls the source object's setter immediately (e.g. `WC_Product::set_name()`) — in memory only. |
| `#[Meta]` on Product / Order / OrderItem models | Calls `update_meta_data()` on the WooCommerce object — in memory until `save()`. |
| `#[Meta]` on Site models | Calls `update_site_meta()` — an **immediate database write**, before any `save()`. |
| `#[Meta]` on Post / Term / User / Comment models | No-op — the value is only cached; meta is written by the repository's `save()`. |
| `#[SourceObject]`, relations, `#[Column]`, no attribute | No write-through — cache only until `save()`. |

The write-through receives the exact value you assigned — not the coerced value from step 3, and not what a `set_*` hook cached.

### Read-only properties

`#[ReadOnlyProperty]` excludes a property from persistence and blocks overwriting it — but the guard is narrower than the name suggests.

> [!WARNING]
> `#[ReadOnlyProperty]` throws only once a **non-empty** value is already cached. An unread property, or one whose cached value is empty (`''`, `0`, `false`, `null`, `[]`), can be freely assigned — any non-empty cached value arms the guard, whether it got there from a read or from an earlier assignment. And ArrayAccess writes bypass the check entirely: `$model['prop'] = $value` skips the readonly guard, `set_*` hooks, type coercion, *and* write-through, so a value set this way on an `#[AccessorObject]` or `#[Meta]`-on-WooCommerce property never reaches the underlying object and is silently lost on save. Treat `$model['prop'] = …` as an internal escape hatch, not a normal assignment.

```php
$book = $manager->get_repository( BookRepository::class )->get( 42 );
echo $book->catalog_code;          // resolves and caches 'BK-0042' — the guard is now armed
$book->catalog_code = 'BK-9999';
// result: ReadOnlyPropertyException: Cannot set readonly property catalog_code
```

## Invalidating the cache

Because resolved values stay cached, a model does not see changes made outside it — by another process, a direct `update_post_meta()` call, or a WP admin edit. There are three ways to force re-resolution.

To re-resolve a single property, `unset()` it — the property stays declared, only the cached value is dropped, and the next read runs the pipeline again (its ArrayAccess twin `unset( $book['isbn'] )` does exactly the same):

```php
update_post_meta( $book->id, 'isbn', '9780593099322' );  // changed outside the model
echo $book->isbn;      // result: '9780441172719' — still the cached value
unset( $book->isbn );
echo $book->isbn;      // result: '9780593099322' — re-resolved via get_post_meta()
```

To drop every cached value at once, call `refresh()` — optionally passing a new source object so `#[SourceObject]` properties re-read fresh data too. Repositories call `refresh()` for you after `save()`:

```php
$book->refresh();                          // clear all cached values, keep the current WP_Post
$book->refresh( get_post( $book->id ) );   // also swap in a freshly fetched source object
echo $book->title;
// result: the current title from the new WP_Post — nothing is served from cache anymore
```

A falsy argument (`null`, `false`, `0`) leaves the old source object in place, so `refresh()` alone is enough for meta and relation properties but keeps `#[SourceObject]` properties reading the same `WP_Post` snapshot.

## Related

- [Architecture](./architecture.md) — the model / repository / Manager mental model this page builds on.
- [Persistence](./persistence.md) — what `save()`, `create()`, and `delete()` do with the cached values.
- [Model properties guide](../guides/model-properties.md) — practical recipes: accessors, aliases, read-only props, serialization.
- [Meta fields guide](../guides/meta-fields.md) — everything about `#[Meta]`.
- [Relations guide](../guides/relations.md) — every relation attribute with examples.
- [Model reference](../reference/model.md) — the full `Model` API, including ArrayAccess and iteration.
- [Repository reference](../reference/repository.md) — `resolve_property()`, `maybe_convert_to_type()`, and the repository contract.
- [Attributes reference](../reference/attributes.md) — parameter tables for all 17 attributes.
- [Troubleshooting](../guides/troubleshooting.md) — exception messages mapped to causes and fixes.
