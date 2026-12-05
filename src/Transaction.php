<?php

declare( strict_types=1 );

namespace Wpify\Model;

use mysqli;
use Throwable;
use WeakMap;
use Wpify\Model\Exceptions\SqlException;
use wpdb;

/**
 * Database transactions shared by repositories using the same wpdb connection.
 *
 * Only transactional database writes participate. HTTP, mail, filesystem writes,
 * WordPress caches and already-mutated model instances cannot be rolled back.
 */
final class Transaction {

	/** @var WeakMap<wpdb, int>|null Active library-managed scopes per connection. */
	private static ?WeakMap $scopes = null;

	/**
	 * @param wpdb $database Connection used by every participating repository.
	 */
	public function __construct( private wpdb $database ) {
	}

	/**
	 * Whether a library-managed scope is currently open on this wpdb object.
	 *
	 * Used to prevent lazy migrations from implicitly committing a transaction.
	 */
	public static function is_running( wpdb $database ): bool {
		return ( self::$scopes[ $database ] ?? 0 ) > 0;
	}

	/**
	 * Detect an existing transaction without committing or starting one.
	 *
	 * SAVEPOINT outside a transaction succeeds but has no effect; releasing it
	 * then returns MySQL error 1305. Inside a transaction both statements succeed.
	 * This avoids MariaDB-only variables and performance_schema permissions.
	 *
	 * @throws SqlException When the probe fails for any other reason.
	 */
	public function is_active(): bool {
		$name = 'wpify_probe_' . bin2hex( random_bytes( 12 ) );
		$this->execute( 'SAVEPOINT ' . $name );
		$connection = $this->connection();
		$suppressed = $this->database->suppress_errors( true );
		try {
			$result = $this->database->query( 'RELEASE SAVEPOINT ' . $name );
			if ( $this->connection() !== $connection ) {
				throw new SqlException( 'The database connection changed during a transaction statement.' );
			}
			if ( false !== $result ) {
				return true;
			}
			if ( 1305 !== $connection->errno ) {
				throw new SqlException( 'Transaction statement failed: ' . $this->database->last_error );
			}
			// Clear the expected missing-savepoint error before repository operations.
			$this->execute( 'SELECT 1', $connection );
			return false;
		} finally {
			$this->database->suppress_errors( $suppressed );
		}
	}

	/**
	 * Run an operation atomically, returning its value and rethrowing its failure.
	 *
	 * An existing transaction is joined with a uniquely named savepoint. Success
	 * releases that savepoint; failure rolls back only this scope. Never commits
	 * a transaction owned by the caller. There are no automatic callback retries.
	 *
	 * @template T
	 * @param callable(): T $operation Database-only operation.
	 * @return T
	 * @throws Throwable The callback's error, or SqlException on transaction failure.
	 */
	public function run( callable $operation ): mixed {
		$nested     = $this->is_active();
		$connection = $this->connection();
		$savepoint  = 'wpify_model_' . bin2hex( random_bytes( 12 ) );
		$this->execute( $nested ? 'SAVEPOINT ' . $savepoint : 'START TRANSACTION', $connection );
		self::$scopes ??= new WeakMap();
		self::$scopes[ $this->database ] = ( self::$scopes[ $this->database ] ?? 0 ) + 1;

		try {
			$this->assert_active( $connection );
			$result = $operation();
			$this->assert_active( $connection );
			$this->execute( $nested ? 'RELEASE SAVEPOINT ' . $savepoint : 'COMMIT', $connection );
			return $result;
		} catch ( Throwable $error ) {
			try {
				// Do not issue rollback on a replacement connection or after a lost
				// transaction. That could affect unrelated work after a reconnect.
				if ( $this->connection() === $connection && $this->is_active() && $this->connection() === $connection ) {
					$this->execute( $nested ? 'ROLLBACK TO SAVEPOINT ' . $savepoint : 'ROLLBACK', $connection );
					if ( $nested ) {
						$this->execute( 'RELEASE SAVEPOINT ' . $savepoint, $connection );
					}
				}
			} catch ( Throwable $rollback_error ) {
				throw new SqlException( 'Transaction rollback failed: ' . $rollback_error->getMessage(), 0, null, $error );
			}
			throw $error;
		} finally {
			self::$scopes[ $this->database ] = self::$scopes[ $this->database ] - 1;
			if ( 0 === self::$scopes[ $this->database ] ) {
				unset( self::$scopes[ $this->database ] );
			}
		}
	}

	/** @throws SqlException When the transaction disappeared or the connection changed. */
	private function assert_active( mysqli $connection ): void {
		if ( ! $this->is_active() || $this->connection() !== $connection ) {
			throw new SqlException( 'Transaction was lost or the database connection changed.' );
		}
	}

	/** @throws SqlException When wpdb does not expose a supported connection. */
	private function connection(): mysqli {
		$connection = $this->database->dbh;
		if ( ! $connection instanceof mysqli ) {
			throw new SqlException( 'Transactions require a mysqli-backed wpdb connection.' );
		}
		return $connection;
	}

	/** @throws SqlException When a transaction statement fails or reconnects. */
	private function execute( string $sql, ?mysqli $connection = null ): void {
		if ( false === $this->database->query( $sql ) ) {
			throw new SqlException( 'Transaction statement failed: ' . $this->database->last_error );
		}
		if ( $connection && $this->connection() !== $connection ) {
			throw new SqlException( 'The database connection changed during a transaction statement.' );
		}
	}
}
