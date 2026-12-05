# CustomTableRepository reference

You land here when you need the exact API of `Wpify\Model\CustomTableRepository` — the abstract base repository that maps a model with `#[Column]`-attributed properties to its own `$wpdb` database table. It handles schema generation, dbDelta-based migration, CRUD, and a structured query builder. For the step-by-step tutorial, see the [custom tables guide](../guides/custom-tables.md); for the `#[Column]` attribute parameters, see the [attributes reference](attributes.md).

All examples on this page use this bookstore setup — a `BookLoan` model stored in the `wp_book_loans` table:

```php
<?php

use Wpify\Model\Attributes\Column;
use Wpify\Model\CustomTableRepository;
use Wpify\Model\Manager;
use Wpify\Model\Model;

class BookLoan extends Model {
	#[Column( type: Column::INT, unsigned: true, auto_increment: true, primary_key: true )]
	public int $id = 0;

	#[Column( type: Column::BIGINT, unsigned: true, foreign_key: array(
		Column::FOREIGN_TABLE    => 'posts',
		Column::FOREIGN_COLUMN   => 'ID',
		Column::FOREIGN_SETTINGS => 'ON DELETE CASCADE',
	) )]
	public int $book_id = 0;

	#[Column( type: Column::VARCHAR, params: 100 )]
	public string $borrower_email = '';

	#[Column( type: Column::DATETIME )]
	public string $loaned_at = '';

	#[Column( type: Column::DATETIME, nullable: true )]
	public ?string $returned_at = null;
}

class BookLoanRepository extends CustomTableRepository {
	public function model(): string {
		return BookLoan::class;
	}

	public function table_name(): string {
		return 'book_loans';
	}
}

$manager = new Manager( new BookLoanRepository() );
$repo    = $manager->get_repository( BookLoanRepository::class );
```

## Constructor

```php
public function __construct(
	private bool $auto_migrate = true,
	private bool $use_prefix = true,
)
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `auto_migrate` | `bool` | `true` | Run `migrate()` lazily before every `save()`, `delete()`, and `find()` call (and therefore before `get()`/`query_single()`, which go through `find()`). Pass `false` to control migration yourself. |
| `use_prefix` | `bool` | `true` | Prepend `$wpdb->prefix` to `table_name()` when building SQL. On multisite `$wpdb->prefix` is per-site, so each site gets its own table and its own version option. |

Disable auto-migration when you want to run the schema migration once, on plugin activation, instead of checking on every request.

```php
$repo = new BookLoanRepository( auto_migrate: false );
$manager->register_repository( $repo );
register_activation_hook( __FILE__, fn () => $repo->migrate() );
// result: table is created/updated only during activation
```

## Abstract methods

A subclass must implement exactly two methods.

| Signature | Meaning |
|---|---|
| `table_name(): string` | Table name **without** the WordPress prefix (`'book_loans'`, not `'wp_book_loans'`). |
| `model(): string` | Inherited abstract from [`Repository`](repository.md) — the FQCN of the model class whose `#[Column]` properties define the schema. |

## Schema and migration

### `prefixed_table_name(): string`

Returns `$wpdb->prefix . table_name()` when the repository was constructed with `use_prefix: true` (the default), otherwise the bare `table_name()`.

```php
echo $repo->prefixed_table_name();
// result: wp_book_loans
```

### `columns(): array`

Returns (and caches per instance) the column map built by reflecting `#[Column]` attributes (including `Column` subclasses) on the model's properties (all visibilities, not just public): `array<property, array{ property: string, name: string, type: string, attribute: Column }>`, where `name` falls back to the property name when the attribute's `name` parameter is empty and `type` is the declared PHP type.

```php
$columns = $repo->columns();
echo $columns['borrower_email']['name'];
// result: borrower_email
```

### `primary_key( ?ModelInterface $model = null ): mixed`

Without an argument, returns the primary key **column name**; with a model, returns the primary key **value** read from the model's property. Exactly one column must be marked `primary_key: true`, otherwise `PrimaryKeyException` is thrown — composite primary keys are not supported.

```php
echo $repo->primary_key();
// result: id
```

Unique indexes use the column name as their explicit SQL index name (`UNIQUE KEY code (code)`). This lets `dbDelta()` recognize existing indexes during later schema migrations, including indexes originally created without an explicit name.

### `migrate(): void`

Generates a dbDelta-compatible `CREATE TABLE` statement from the `#[Column]` attributes and runs `dbDelta()` when the schema has changed. The version is not a number — it is the `md5()` hash of the generated SQL, stored in the option `custom_table_{table_name}_version` (note: the **unprefixed** table name in the option key). Any change to a `Column` attribute changes the hash and triggers `dbDelta()` on next use.

```php
$repo->migrate();
// result: dbDelta() runs CREATE TABLE wp_book_loans (...) if the schema hash changed
```

Behavior in detail:

- Skips silently when the table was already migrated during this request, or when the stored hash matches the current one.
- Loads `wp-admin/includes/upgrade.php` on demand if `dbDelta()` is not defined yet (safe to call on the front end).
- After a successful upgrade, both the stored version and the repository’s cached version reflect the new schema in the same request.
- If `$wpdb->last_error` is non-empty after `dbDelta()`, the new version is **not** stored and **no exception is thrown** — the migration silently retries on the next request.
- All dbDelta quirks apply: removed columns and keys are never dropped, and foreign keys through dbDelta are historically fragile.

### `transaction( callable $operation ): mixed`

Prepares this repository's schema, then commits the callback's database writes or rolls them back on a thrown `Throwable`. Existing transactions are joined using a savepoint. Prepare other participating tables before entry. Pending migrations inside a library-managed transaction are refused with `SqlException`.

See [transactions](transactions.md) for nesting, errors, migration requirements and cache/side-effect limits.

### `drop_table(): bool`

Runs `DROP TABLE IF EXISTS` on the prefixed table — typically wired into your plugin's uninstall routine.

```php
$repo->drop_table();
// result: true — wp_book_loans is gone
```

> [!NOTE]
> `drop_table()` does **not** delete the `custom_table_{table_name}_version` option. If the plugin is reinstalled, the stored hash still matches and `migrate()` skips recreating the table. Delete the option alongside the table: `delete_option( 'custom_table_book_loans_version' )`.

## CRUD methods

`create( array $data = array() ): ModelInterface` and `manager( ?Manager $manager = null ): Manager` are inherited unchanged from the base [`Repository`](repository.md) — `create()` builds an in-memory model and never touches the database.

### `get( mixed $source ): ?ModelInterface`

Resolves one model. An empty `$source` returns `null`; an instance of the model class is returned as-is; any scalar is treated as a primary-key value and looked up via `query_single()`; an object is trusted as a raw database row and used directly as the model's source — it must expose the primary-key column or `PrimaryKeyException` is thrown.

```php
$loan = $repo->get( 42 );
// result: BookLoan with id 42, or null — SQL: SELECT ... FROM wp_book_loans WHERE `id` = '42' LIMIT 1
```

> [!NOTE]
> `get()` never queries the database when given an object — a `stdClass` row is trusted as the source after only a primary-key presence check. A wrong-shaped object yields a model whose properties resolve to null-ish defaults.

### `query_single( mixed $source ): ?object`

Fetches the single row whose primary key equals `$source` (`esc_sql()`-escaped, `LIMIT 1`), or `null` when `$source` is empty or no row matches.

```php
$loan = $repo->query_single( 42 );
// result: the first find() result for `id` = '42', or null
```

> [!NOTE]
> Known limitation: despite the `?object` return type, `query_single()` returns the first element of `find()` — a hydrated **model instance**, not a raw row, because `find()` maps every row through `get()`.

### `save( ModelInterface $model ): ModelInterface`

Persists the model as one row: `$wpdb->update()` when the model has a source object (it came from `get()`/`find()`), `$wpdb->insert()` otherwise. Throws `SqlException` with `$wpdb->last_error` when the write fails.

```php
$loan = $repo->create( array( 'book_id' => 7, 'borrower_email' => 'jane@example.com', 'loaned_at' => '2026-07-26 10:00:00' ) );
$loan = $repo->save( $loan );
echo $loan->id;
// result: 1 — SQL: INSERT INTO wp_book_loans (id, book_id, borrower_email, loaned_at, returned_at) VALUES (...)
```

Step by step:

1. Runs `auto_migrate()` first (no-op when constructed with `auto_migrate: false`).
2. Collects column values from the model's properties: the primary-key value goes into the `WHERE` data; `Column::JSON` columns are `wp_json_encode()`d; every other value is `maybe_serialize()`d. Columns with a non-empty `on_update` parameter are **skipped entirely** (intended for database-managed timestamps).
3. `$model->source()` set → `$wpdb->update( $table, $data, $where )`; no source → `$wpdb->insert( $table, array_merge( $where, $data ) )`, and the model's primary-key property is set to `$wpdb->insert_id`.
4. A `false` result throws `SqlException( $wpdb->last_error )`.
5. Unless the `wpify_model_refresh_model_after_save` filter returns `false`, the model is refreshed from a fresh `query_single()` of its primary key — so database-generated values (e.g. `DEFAULT CURRENT_TIMESTAMP`) appear on the returned model.
6. Fires `do_action( 'wpify_model_repository_save_insert' | 'wpify_model_repository_save_update', $model, $repository )`.

> [!WARNING]
> Insert-vs-update is decided by `$model->source()`, **not** by the primary-key value. A model built by hand (via `create()` or `new`) with an existing primary key still INSERTs — the key is merged into the insert data, producing a duplicate-key error or a duplicate row. Always fetch existing rows through `get()`/`find()` before updating them.

> [!NOTE]
> After an insert, the new ID is assigned via the primary-key **column** name: `$model->{$repo->primary_key()} = $wpdb->insert_id`. If your primary-key `Column` has a `name` different from the property name, the value lands under the wrong key — keep the primary-key property name and column name identical.

### `delete( ModelInterface $model, bool $force_delete = true ): bool`

Deletes the model's row by primary key via `$wpdb->delete()`. Returns `false` — without an exception — when the model's primary-key value is empty (e.g. an unsaved model); returns `true` when at least one row was deleted; throws `SqlException` on a SQL error. The `$force_delete` parameter is **unused**.

```php
$repo->delete( $loan );
// result: true — SQL: DELETE FROM wp_book_loans WHERE id = 1
```

## Query methods

### `find( array $args = array() ): array`

Builds one `SELECT`, runs it through `$wpdb->get_results()`, and hydrates every returned row into a model via `get()` (the row object becomes the model's lazy source). A non-empty `$wpdb->last_error` raises `SqlException`.

```php
$loans = $repo->find( array(
	'where'    => array( 'returned_at' => null ),
	'order_by' => 'loaned_at DESC',
	'limit'    => 10,
) );
// result: BookLoan[] — SQL: SELECT ... FROM wp_book_loans WHERE returned_at IS NULL ORDER BY loaned_at DESC LIMIT 10
```

Recognized argument keys, in the order the SQL is assembled:

| Key | Type | Effect |
|---|---|---|
| `select` | `string` | Replaces the default `SELECT <all columns> FROM <table>` with a custom SELECT (useful together with `join`). Raw SQL. |
| `count` | truthy | Literal `str_replace()` of `SELECT` with `SELECT COUNT(*)` — the generated column list stays in place, so `COUNT(*)` is prepended to it. See the known limitation below. |
| `distinct` | truthy | Rewrites `SELECT` → `SELECT DISTINCT`. |
| `join` | `string` | Raw SQL appended after the SELECT, e.g. `'LEFT JOIN wp_posts ON ...'`. |
| `where` | `string\|array` | Filter conditions — see [the `where` grammar](#the-where-array-grammar). Strings are used verbatim. |
| `order_by` | `string\|array` | `ORDER BY` clause; arrays are joined with `', '` (e.g. `array( 'loaned_at DESC', 'id ASC' )`). Raw SQL. |
| `limit` | `int` | `LIMIT n`. |
| `offset` | `int` | `OFFSET n` — combine with `limit` for pagination. |
| `group_by` | `string\|array` | `GROUP BY`; arrays joined with `', '`. Raw SQL. See the known limitation below. |
| `having` | `string\|array` | `HAVING`, same grammar as `where`. |

Pagination is plain `limit` + `offset` — there is no `find_paginated()` on custom table repositories.

```php
$page_2 = $repo->find( array( 'order_by' => 'id ASC', 'limit' => 25, 'offset' => 25 ) );
// result: rows 26-50 as BookLoan[]
```

> [!WARNING]
> The string forms of `where` and `having`, plus `select`, `join`, `order_by`, and `group_by`, are raw SQL — **nothing is escaped**. Only array-form `where`/`having` values go through `esc_sql()`. Never interpolate untrusted input into the raw-string arguments; prefer the array `where` grammar, and `esc_sql()` anything you must pass raw.

> [!NOTE]
> Known limitation: `group_by` and `having` are appended **after** `ORDER BY`/`LIMIT`/`OFFSET` in the generated SQL, so combining them with ordering or pagination produces invalid MySQL. Use `group_by`/`having` alone, or fall back to a raw `select`.

> [!NOTE]
> Known limitation: the `count` flag string-replaces `SELECT` with `SELECT COUNT(*)` while keeping the generated column list, producing `SELECT COUNT(*) wp_book_loans.id,... FROM ...` — invalid MySQL. With the built-in select, `find( array( 'count' => true ) )` therefore always throws `SqlException`. Even with a custom `select` whose rewrite happens to stay valid, the rows are still mapped through `get()` — you never receive an integer. For a real count, run raw SQL in a repository subclass via the protected `db()` helper (returns the global `wpdb`).

### `find_all( array $args = array() ): array`

Alias for `find( $args )` — identical behavior and arguments.

```php
$all = $repo->find_all();
// result: every row in wp_book_loans as BookLoan[]
```

### `find_by_ids( array $ids ): array`

Runs `find()` with `where` set to `"<primary_key> IN (id1,id2,...)"`.

```php
$loans = $repo->find_by_ids( array( 1, 2, 3 ) );
// result: BookLoan[] — SQL: ... WHERE (id IN (1,2,3))
```

> [!WARNING]
> The IDs are joined into the SQL **unescaped** — pass trusted integers only, never request input. (The docblock mentions composite keys, but `primary_key()` enforces exactly one primary-key column, so composite keys are not actually supported.)

## The `where` array grammar

The `where` (and `having`) argument is transformed into SQL by these rules. Clauses are joined with `AND` by default.

| Entry shape | Interpreted as | Emitted SQL |
|---|---|---|
| whole value is a `string` | raw SQL | used verbatim, unescaped |
| int key ⇒ `'AND'` / `'OR'` | glue token | switches the glue for the *next* clause; when it is the first entry, it becomes the default glue for the whole group |
| int key ⇒ other `string` | raw SQL fragment | wrapped in `( ... )` |
| int key ⇒ `array` | nested condition group | transformed recursively, wrapped in `( ... )` |
| string key ⇒ value | column condition | key is split on the first whitespace into `column` and `operator` (upper-cased); no operator defaults to `=`, or `IN` when the value is an array |

Values in column conditions are converted as follows:

| Value | Conversion |
|---|---|
| `bool` | `TRUE` / `FALSE` |
| `string` | quoted and `esc_sql()`-escaped |
| string starting with `SELECT` | treated as a subquery, wrapped in `( ... )`; when the "column" is `EXISTS`/`NOT EXISTS`, the operator is dropped |
| string with `LIKE` operator | `%` wildcards preserved; the segments between them are `esc_sql()`-escaped |
| `array` | `(v1,v2,...)`, each element converted recursively — enables `IN` / `NOT IN` |
| 2-element `array` with `BETWEEN` / `NOT BETWEEN` | `v1 AND v2`; any other value shape throws `SqlException` |
| `null` | `NULL`, and the operator is switched to `IS` unless it is already `IS` / `IS NOT` |
| numeric | passed through as-is |
| anything else | `''` |

One expression covering most of the grammar:

```php
$loans = $repo->find( array(
	'where' => array(
		'borrower_email LIKE'  => '%@example.com',
		'book_id'              => array( 7, 8, 9 ),
		'returned_at'          => null,
		'loaned_at BETWEEN'  => array( '2026-01-01', '2026-06-30' ),
		array( 'OR', 'id >' => 100, 'book_id' => 7 ),
	),
) );
// result: ... WHERE borrower_email LIKE '%@example.com' AND book_id IN (7,8,9)
//         AND returned_at IS NULL AND loaned_at BETWEEN '2026-01-01' AND '2026-06-30'
//         AND (id > 100 OR book_id = 7)
```

## Hooks

| Hook | Type | Signature |
|---|---|---|
| `wpify_model_refresh_model_after_save` | filter | `( bool $refresh = true, ModelInterface $model, CustomTableRepository $repo )` — return `false` to skip the post-save re-query. |
| `wpify_model_repository_save_insert` | action | `( ModelInterface $model, CustomTableRepository $repo )` — after a successful insert. |
| `wpify_model_repository_save_update` | action | `( ModelInterface $model, CustomTableRepository $repo )` — after a successful update. |

## Exceptions

All library exceptions live in the `Wpify\Model\Exceptions` namespace.

| Exception | Thrown when |
|---|---|
| `SqlException` | `$wpdb` reports an error during `find()`, `save()`, or `delete()`; also for a malformed `BETWEEN` value (not a 2-element array). Carries `$wpdb->last_error` as the message for database errors; the malformed-`BETWEEN` case carries its own descriptive message. |
| `PrimaryKeyException` | The model does not have exactly one `#[Column( primary_key: true )]` property, or an object passed to `get()` lacks the primary-key column. |
| `RepositoryNotInitialized` | `manager()` is called (directly or during model hydration) on a repository that was never registered with [the Manager](manager.md). |
| `KeyNotFoundException` | Declared in the `@throws` docblocks of `get()`, `find()`, and `save()`, but no current code path raises it. |
| `ReflectionException` | PHP core exception — the model class cannot be reflected (e.g. `model()` returns a nonexistent class). |

## Related

- [Custom tables guide](../guides/custom-tables.md) — the full `BookLoan` walkthrough, including the `#[Column]` type constants
- [Attributes reference](attributes.md) — the `#[Column]` parameter table
- [Repository reference](repository.md) — the shared `create()` / `manager()` / coercion contract
- [Manager reference](manager.md) — registering the repository
- [Model reference](model.md) — the model API the hydrated instances expose
- [Persistence concepts](../concepts/persistence.md) — how `save()` works across all model families
- [Troubleshooting](../guides/troubleshooting.md) — including "insert created a duplicate row"

When reusing a repository across `switch_to_blog()` calls, schema SQL, version and migration caches reset when its physical table changes. Each shop therefore checks/migrates its own prefixed table. Prepare the participating shop’s tables before entering a transaction.
