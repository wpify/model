# Storing data in custom tables

After this page you can persist plugin data in your own database table — schema, migrations, and CRUD included — without writing `CREATE TABLE` statements or `$wpdb` boilerplate by hand.

**Prerequisites:** [Installation](../getting-started/installation.md) · [Architecture](../concepts/architecture.md)

Throughout this guide we build a `BookLoan` custom table model backed by a `book_loans` table, tracking which reader borrowed which `Book` (the custom post type from the [custom post types guide](custom-post-types.md)).

## Defining the model

A custom table model is a plain model whose public properties carry the `#[Column]` source attribute — the attributes define both the table schema and how row values hydrate into typed properties. Save this as a complete file in your plugin:

```php
<?php

use Wpify\Model\Attributes\Column;
use Wpify\Model\Model;

class BookLoan extends Model {
	#[Column( type: Column::INT, unsigned: true, auto_increment: true, primary_key: true )]
	public int $id = 0;

	#[Column(
		type: Column::BIGINT,
		unsigned: true,
		foreign_key: array(
			Column::FOREIGN_TABLE    => 'posts',
			Column::FOREIGN_COLUMN   => 'ID',
			Column::FOREIGN_SETTINGS => 'ON DELETE CASCADE',
		),
	)]
	public int $book_id = 0;

	#[Column( type: Column::VARCHAR, params: 100 )]
	public string $borrower_email = '';

	#[Column( type: Column::DATETIME )]
	public string $loaned_at = '';

	#[Column( type: Column::DATETIME, nullable: true )]
	public ?string $returned_at = null;
}
```

Exactly one column must have `primary_key: true`, otherwise every repository operation throws `PrimaryKeyException`. The `foreign_key` table name is given *without* the WordPress prefix — the library always prepends `$wpdb->prefix`, so `'posts'` references `wp_posts`.

> [!NOTE]
> Keep the primary-key property name and its column name identical (don't set a custom `name:` on the primary key). After an `INSERT`, the repository assigns the new `AUTO_INCREMENT` id to the model using the *column* name — if it differs from the property name, the id lands on the wrong key.

Every `#[Column]` parameter and type constant is listed in [Column reference](#column-reference) below.

## Defining the repository

The repository extends `CustomTableRepository` and answers two questions: which model class defines the schema (`model()`) and what the table is called without the WordPress prefix (`table_name()`). Save this as a complete file:

```php
<?php

use Wpify\Model\CustomTableRepository;

class BookLoanRepository extends CustomTableRepository {
	public function model(): string {
		return BookLoan::class;
	}

	public function table_name(): string {
		return 'book_loans';
	}
}
```

With the default WordPress prefix, `prefixed_table_name()` resolves to `wp_book_loans`.

## Registering with the Manager

Models hold the data, repositories talk to WordPress, the Manager wires them together — pass the repository to the Manager's constructor (or call `register_repository()`) and fetch it back by its class name.

```php
use Wpify\Model\Manager;

$manager = new Manager( new BookLoanRepository() );
$loans   = $manager->get_repository( BookLoanRepository::class );
// result: $loans is ready to use — the table itself is created lazily on first use
```

## Migrations

### Automatic migration

You don't run migrations yourself by default: before the first `save()`, `delete()`, or `find()` of a request, the repository compares the current schema against what's installed and runs WordPress's `dbDelta()` when they differ. The "version" is the `md5()` hash of the generated `CREATE TABLE` SQL, stored in the option `custom_table_book_loans_version` (note: the *unprefixed* table name in the option key) — so any change to a `#[Column]` attribute changes the hash and triggers a migration on next use. For `BookLoan`, the generated SQL is:

```sql
CREATE TABLE wp_book_loans (
	id int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
	book_id bigint(21) UNSIGNED NOT NULL,
	borrower_email varchar(100) NOT NULL,
	loaned_at datetime NOT NULL,
	returned_at datetime NULL,
	CONSTRAINT `wp_book_loans_ibfk_1` FOREIGN KEY (`book_id`) REFERENCES `wp_posts` (`ID`) ON DELETE CASCADE,
	PRIMARY KEY  (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;
```

(The charset/collation clause comes from `$wpdb->get_charset_collate()`.) If `dbDelta()` leaves an error in `$wpdb->last_error`, no exception is thrown — the version is simply not stored, so the migration retries on the next request.

> [!NOTE]
> All the usual `dbDelta()` quirks apply: it never drops columns or keys you remove from the model, and foreign-key clauses are historically fragile in `dbDelta()`. Verify schema changes on a staging site, and treat removed columns as leftovers you clean up manually.

Unique column indexes are named after the column so later `dbDelta()` migrations recognize them. A successful upgrade refreshes the version immediately; further operations on that repository in the same request use the upgraded schema.

### Manual migration

For production plugins, prefer migrating on the activation hook instead of during a front-end request: construct the repository with `auto_migrate: false` and call `migrate()` yourself.

```php
use Wpify\Model\Manager;

$loan_repo = new BookLoanRepository( auto_migrate: false );
$manager   = new Manager( $loan_repo );

register_activation_hook( __FILE__, fn () => $loan_repo->migrate() );
// result: the table is created on plugin activation instead of on the first query
```

### Table prefix

The second constructor argument, `use_prefix` (default `true`), controls whether `$wpdb->prefix` is prepended to `table_name()` — disable it for a table shared across a whole installation.

```php
$loan_repo = new BookLoanRepository( use_prefix: false );
// result: the repository reads and writes the unprefixed table `book_loans`
```

> [!NOTE]
> On multisite with the default `use_prefix: true`, `$wpdb->prefix` is per-site — every site gets its own `book_loans` table and its own `custom_table_book_loans_version` option.

### Dropping the table on uninstall

`drop_table()` removes the table, but it does *not* delete the stored version option — delete it yourself, otherwise after a reinstall the version hash still matches, the migration is skipped, and every query fails against the missing table.

```php
function book_plugin_uninstall(): void {
	( new BookLoanRepository() )->drop_table();
	delete_option( 'custom_table_book_loans_version' );
}
register_uninstall_hook( __FILE__, 'book_plugin_uninstall' );
// result: DROP TABLE IF EXISTS `wp_book_loans`, and the stored schema version is removed
```

## CRUD

All examples below assume `$loans` obtained from the Manager as shown in [Registering with the Manager](#registering-with-the-manager).

### Retrieving many loans

`find()` takes a structured argument array and returns hydrated models; the most important key is `where` (full syntax in [the next section](#the-where-array-syntax)).

```php
$active = $loans->find( array( 'where' => array( 'returned_at' => null ) ) );
// result: BookLoan[] of every loan not returned yet
```

At the WordPress layer this runs `SELECT … FROM wp_book_loans WHERE returned_at IS NULL` through `$wpdb->get_results()` and hydrates each row into a `BookLoan`. `find_all( $args )` is an alias for `find( $args )`.

### Retrieving one loan

`get()` accepts a primary-key value, a raw row object, or an existing model (returned unchanged).

```php
$loan = $loans->get( 7 );
// result: the BookLoan with id 7, or null when no such row exists
```

This runs ``SELECT … FROM wp_book_loans WHERE `id` = '7' LIMIT 1``; the row becomes the model's lazy source.

### Creating a loan

`create()` only builds an in-memory model from the given data — nothing touches the database until you pass it to `save()`.

```php
$loan = $loans->create( array(
	'book_id'        => 42,
	'borrower_email' => 'reader@example.com',
	'loaned_at'      => current_time( 'mysql' ),
) );
$loan = $loans->save( $loan );
// result: $loan->id > 0 — assigned from AUTO_INCREMENT, model refreshed from the database
```

`save()` runs `$wpdb->insert( 'wp_book_loans', … )`, then re-reads the row so DB-generated values appear on the model (return the filter `wpify_model_refresh_model_after_save` as `false` to skip the re-read).

### Updating a loan

Load the model through the repository, change its properties, and save it back.

```php
$loan = $loans->get( 7 );
$loan->returned_at = current_time( 'mysql' );
$loans->save( $loan );
// result: row 7 updated; the model is refreshed from the database
```

This runs `$wpdb->update( 'wp_book_loans', …, array( 'id' => 7 ) )`.

> [!WARNING]
> `save()` decides between `INSERT` and `UPDATE` by checking `$model->source()`, **not** the primary key. Models from `get()`/`find()` carry a source and are updated; models from `create()` carry none and are always inserted — even if you set an existing id on one by hand, which inserts a **duplicate row** (the id is merged into the insert data). Always fetch the model through the repository before updating it.

### Deleting a loan

`delete()` removes the row matching the model's primary key.

```php
$deleted = $loans->delete( $loan );
// result: true — the row was deleted via $wpdb->delete()
```

> [!NOTE]
> `delete()` returns `false` (no exception) when the model's primary key is empty — for example an unsaved model from `create()`. The `$force_delete` parameter exists for interface compatibility and is unused here.

## The where array syntax

The `where` key of `find()` accepts a structured array that the repository compiles into SQL, escaping scalar values with `esc_sql()` along the way. Each pattern below stands alone; combine them freely.

### Equality

A plain `'column' => value` pair compiles to an equality check; multiple pairs are joined with `AND` by default.

```php
$loans->find( array( 'where' => array(
	'book_id'        => 42,
	'borrower_email' => 'reader@example.com',
) ) );
// result: WHERE book_id = 42 AND borrower_email = 'reader@example.com'
```

### Comparison operators

Put the operator in the key after the column name — it's split on the first whitespace and upper-cased.

```php
$old = $loans->find( array( 'where' => array( 'loaned_at <' => '2026-01-01 00:00:00' ) ) );
// result: WHERE loaned_at < '2026-01-01 00:00:00'
```

### IN and NOT IN

An array value defaults to `IN`; spell out `NOT IN` in the key for the inverse.

```php
$loans->find( array( 'where' => array( 'book_id' => array( 42, 43, 44 ) ) ) );
// result: WHERE book_id IN (42,43,44)
```

```php
$loans->find( array( 'where' => array( 'book_id NOT IN' => array( 42, 43 ) ) ) );
// result: WHERE book_id NOT IN (42,43)
```

### LIKE

With the `LIKE` operator, `%` wildcards are preserved and the text between them is escaped with `esc_sql()`.

```php
$loans->find( array( 'where' => array( 'borrower_email LIKE' => '%@example.com' ) ) );
// result: WHERE borrower_email LIKE '%@example.com'
```

### BETWEEN

`BETWEEN` and `NOT BETWEEN` require an array of exactly two values — any other shape throws `SqlException`.

```php
$h1 = $loans->find( array( 'where' => array(
	'loaned_at BETWEEN' => array( '2026-01-01 00:00:00', '2026-06-30 23:59:59' ),
) ) );
// result: WHERE loaned_at BETWEEN '2026-01-01 00:00:00' AND '2026-06-30 23:59:59'
```

### NULL

A `null` value compiles to `IS NULL` (the operator auto-switches to `IS`); use the `IS NOT` operator in the key for the inverse.

```php
$open = $loans->find( array( 'where' => array( 'returned_at' => null ) ) );
// result: WHERE returned_at IS NULL
```

### AND/OR glue

A bare `'AND'`/`'OR'` string entry changes the glue used before the *next* clause; placed first, it becomes the default glue for the whole group.

```php
$loans->find( array( 'where' => array(
	'OR',
	array( 'borrower_email' => 'anna@example.com' ),
	array( 'borrower_email' => 'ben@example.com' ),
) ) );
// result: WHERE (borrower_email = 'anna@example.com') OR (borrower_email = 'ben@example.com')
```

### Nested groups

An array at an integer key is compiled recursively and wrapped in parentheses — that's how you mix `AND` and `OR`.

```php
$loans->find( array( 'where' => array(
	'book_id' => 42,
	array( 'OR', array( 'returned_at' => null ), array( 'loaned_at >' => '2026-07-01 00:00:00' ) ),
) ) );
// result: WHERE book_id = 42 AND ((returned_at IS NULL) OR (loaned_at > '2026-07-01 00:00:00'))
```

### Subqueries and EXISTS

A string value starting with `SELECT` is treated as a subquery and wrapped in parentheses; with `EXISTS`/`NOT EXISTS` as the "column", the operator is dropped entirely.

```php
global $wpdb;

$book_loans = $loans->find( array( 'where' => array(
	'book_id IN' => "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'book'",
) ) );
// result: WHERE book_id IN (SELECT ID FROM wp_posts WHERE post_type = 'book')
```

```php
global $wpdb;

$live = $loans->find( array( 'where' => array(
	'EXISTS' => "SELECT 1 FROM {$wpdb->posts} WHERE ID = book_id AND post_status = 'publish'",
) ) );
// result: WHERE EXISTS (SELECT 1 FROM wp_posts WHERE ID = book_id AND post_status = 'publish')
```

### Raw SQL strings

A plain string instead of an array is used verbatim as the `WHERE` clause — an escape hatch for SQL the array syntax cannot express.

```php
$loans->find( array( 'where' => 'book_id = 42 AND returned_at IS NULL' ) );
// result: the string becomes the WHERE clause exactly as written
```

> [!WARNING]
> String values for `where`, `having`, `order_by`, `group_by`, `join`, and `select`, subquery strings, and the ids passed to `find_by_ids()` are inserted into the query **verbatim — nothing is escaped**. Only scalar values in the *array* where-syntax pass through `esc_sql()`. Never interpolate untrusted input into any raw-string argument; prefer the array syntax, and run anything raw through `esc_sql()` yourself.

## Ordering, limits and pagination

### Ordering

`order_by` takes a raw `ORDER BY` expression as a string, or an array of them joined with commas (the raw-SQL warning above applies).

```php
$latest = $loans->find( array( 'order_by' => array( 'loaned_at DESC', 'id ASC' ) ) );
// result: ORDER BY loaned_at DESC, id ASC
```

### Limit and offset

`limit` and `offset` are plain integers; combine them for pagination.

```php
$per_page = 20;
$page     = 3;

$rows = $loans->find( array(
	'order_by' => 'loaned_at DESC',
	'limit'    => $per_page,
	'offset'   => ( $page - 1 ) * $per_page,
) );
// result: rows 41–60, newest first
```

### Fetching by ids

`find_by_ids()` compiles to an `IN` clause on the primary key — the ids are joined unescaped, so pass trusted integers only.

```php
$some = $loans->find_by_ids( array( 3, 5, 8 ) );
// result: WHERE (id IN (3,5,8))
```

### Counting rows

> [!WARNING]
> Known limitation: the `count` flag of `find()` only splices `COUNT(*)` after the `SELECT` keyword, leaving the column list in place — with the default query that is invalid SQL, so `find( array( 'count' => true ) )` throws `SqlException`. Even with a custom `select` that stays valid after the rewrite, the result rows are still hydrated into models — you never get an int back.

For a real count, add a method to your repository subclass using the protected `db()` helper — here is the full `BookLoanRepository` with it:

```php
<?php

use Wpify\Model\CustomTableRepository;

class BookLoanRepository extends CustomTableRepository {
	public function model(): string {
		return BookLoan::class;
	}

	public function table_name(): string {
		return 'book_loans';
	}

	public function count_active(): int {
		return (int) $this->db()->get_var(
			"SELECT COUNT(*) FROM {$this->prefixed_table_name()} WHERE returned_at IS NULL"
		);
	}
}
```

Call it like any other repository method:

```php
$open_count = $loans->count_active();
// result: the number of open loans as an int, e.g. 3
```

### Grouping

> [!WARNING]
> Known limitation: `group_by` and `having` are appended to the generated SQL *after* `ORDER BY`/`LIMIT`/`OFFSET`, so combining them with ordering or pagination produces invalid MySQL and throws `SqlException`. Use `group_by`/`having` on their own, or write the whole query yourself via the `select` argument.

## Column reference

### `#[Column]` parameters

All parameters are optional named arguments of the attribute constructor.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `name` | `string` | `''` | Column name. Defaults to the property name. |
| `type` | `string` | `''` | One of the `Column::*` type constants below. When empty, inferred from the PHP property type: `bool` → `BOOLEAN`, `int` → `INT`, `float` → `DECIMAL`, `string` → `VARCHAR`, `array`/`object` → `TEXT`. |
| `params` | `mixed` | `null` | Length or precision, e.g. `100` for `VARCHAR` or `array( 10, 2 )` for `DECIMAL`. |
| `unsigned` | `bool` | `false` | Adds `UNSIGNED`. |
| `nullable` | `bool` | `false` | Emits `NULL` instead of `NOT NULL`. Only applies when no `default` is given. |
| `default` | `string` | `''` | Emits `DEFAULT …` (quoted for `VARCHAR`/`TEXT`). When set, neither `NULL` nor `NOT NULL` is emitted. |
| `on_update` | `string` | `''` | Emits `ON UPDATE …` (e.g. `CURRENT_TIMESTAMP`). Columns with `on_update` are **excluded from `save()` writes** — meant for DB-managed timestamps. |
| `auto_increment` | `bool` | `false` | Adds `AUTO_INCREMENT`. |
| `primary_key` | `bool` | `false` | Marks the primary key. Exactly one column must have it; composite keys are not supported. |
| `unique` | `bool` | `false` | Emits a `UNIQUE KEY` for the column. |
| `foreign_key` | `array` | empty | `array( Column::FOREIGN_TABLE => …, Column::FOREIGN_COLUMN => …, Column::FOREIGN_SETTINGS => … )`. Emits a named `CONSTRAINT … FOREIGN KEY` clause; the referenced table is always prefixed with `$wpdb->prefix`. |

### Column types

| Constant | SQL type | Default `params` |
|---|---|---|
| `Column::TINYINT` | `tinyint` | `4` |
| `Column::INT` | `int` | `11` |
| `Column::BIGINT` | `bigint` | `21` |
| `Column::BOOLEAN` | `boolean` | — |
| `Column::DECIMAL` | `decimal` | `(65,10)` |
| `Column::DATE` | `date` | — |
| `Column::DATETIME` | `datetime` | — |
| `Column::TIMESTAMP` | `timestamp` | — |
| `Column::TIME` | `time` | — |
| `Column::CHAR` | `char` | `1` |
| `Column::VARCHAR` | `varchar` | `255` |
| `Column::BLOB` | `blob` | — |
| `Column::TEXT` | `text` | — |
| `Column::ENUM` | `enum` | — |
| `Column::SET` | `set` | — |
| `Column::JSON` | `json` | — |

> [!NOTE]
> Array and object values are stored serialized via `maybe_serialize()` — except columns typed `Column::JSON`, which are written with `wp_json_encode()` and read back with `json_decode( …, true )` (associative arrays), giving clean JSON round-trips.

## Related

- [CustomTableRepository reference](../reference/custom-table-repository.md) — full method signatures, the formal `find()` argument grammar, and exceptions
- [Attributes reference](../reference/attributes.md) — `#[Column]` alongside every other attribute
- [Persistence](../concepts/persistence.md) — what `create()`/`save()`/`delete()` do across all model families
- [Querying models](querying.md) — retrieving built-in WordPress models
- [Custom post types](custom-post-types.md) — the `Book` model this guide's `book_id` points at
- [Troubleshooting](troubleshooting.md) — error message → cause → fix

## Atomic writes

Use `$repository->transaction( $callback )` to save related custom-table rows together. Prepare other participating tables before entry, and keep HTTP, emails and other external effects outside the callback. Existing transactions use savepoints. See [transactions](../reference/transactions.md) for examples and rollback limitations.

When reusing a repository across `switch_to_blog()` calls, schema SQL, version and migration caches reset when its physical table changes. Each shop therefore checks/migrates its own prefixed table. Prepare the participating shop’s tables before entering a transaction.
