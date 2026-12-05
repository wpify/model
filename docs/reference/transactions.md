# Transactions

Use a transaction when several custom-table writes must succeed together. All participating tables must use a transactional engine such as InnoDB and the same mysqli-backed `wpdb` connection.

## From a repository

`CustomTableRepository::transaction( callable $operation ): mixed` prepares that repository's schema, runs the callback and returns its result. Migrate other participating custom tables before entry:

```php
$items->migrate();
$events->migrate();

$case = $cases->transaction( function () use ( $cases, $items, $events ) {
	$case = $cases->create( array( 'status' => 'received' ) );
	$cases->save( $case );
	// Save the related items and history using their repositories.
	return $case;
} );
```

The callback runs once. A successful callback commits; a thrown `Throwable` rolls back and is rethrown. A callback returning `false` is still successful: throw an exception to abort. Raw `$wpdb` failures must also be turned into exceptions by their caller; normal custom-table `save()` failures already throw `SqlException`.

## Helper

`Wpify\Model\Transaction` accepts one `wpdb` connection. Repositories can use it directly when they already control schema preparation:

```php
use Wpify\Model\Transaction;

$transaction = new Transaction( $wpdb );
$result = $transaction->run( fn () => $repository->save( $record ) );
```

| Method | Meaning |
| --- | --- |
| `__construct( wpdb $database )` | Use this connection for transaction statements. |
| `run( callable $operation ): mixed` | Run once, return the result or throw. |
| `is_active(): bool` | Probe whether the server has an open transaction using a temporary savepoint. Includes transactions started elsewhere. |
| `static is_running( wpdb $database ): bool` | Whether a library-managed callback is open on this `wpdb`; used by the migration guard. |

When a transaction is already open, `run()` uses a unique savepoint. Success releases the savepoint; failure rolls back only to it. The outer caller retains the choice to commit or roll back. Different helper instances on the same connection can nest. No callback retry, deadlock retry or isolation-level change is performed.

## Schema and side effects

Prepare schema before starting the transaction. A pending lazy migration inside a library-managed callback throws `SqlException` before calling `dbDelta()`. The repository convenience method also refuses a pending automatic migration when joining a transaction owned elsewhere. Automatic migration disabled by the repository constructor stays disabled.

Callbacks must not issue schema changes, manual commit/rollback or transaction-control SQL. MySQL may implicitly commit schema changes. The helper detects a lost transaction or changed connection before reporting success, but cannot undo already committed writes or reconstruct work lost by a reconnect.

Transactions cover database rows only. WordPress hooks, caches, model instances, files, emails and external requests do not roll back. Prefer this helper for custom-table operations without external side effects. Keep external requests outside the callback and persist delivery intents with the business records. Reload models affected by a rollback and invalidate any caches your own hooks changed. Do not promise transactional WordPress/WooCommerce CRUD simply because it ran inside this callback.

## Failures

Failed transaction statements throw `SqlException`. A rollback failure throws `SqlException` with the original callback/commit failure available through `getPrevious()`. Treat connection-loss or commit ambiguity as an operation requiring reconciliation, rather than automatically rerunning the callback.

See [custom tables](../guides/custom-tables.md) for model storage and [persistence](../concepts/persistence.md) for ordinary save behavior.

On multisite, prepare schemas after switching to the participating shop. Shared repository schema caches follow the physical table, so an unmigrated table in another shop still needs preparation outside the transaction.
