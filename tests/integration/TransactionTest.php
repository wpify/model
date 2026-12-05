<?php

declare( strict_types=1 );

namespace Wpify\Model\Tests\Integration;

use Error;
use RuntimeException;
use Wpify\Model\Exceptions\SqlException;
use Wpify\Model\Tests\TestCase;
use Wpify\Model\Transaction;
use wpdb;

/** Real MySQL behavior on an isolated connection, outside the suite's transaction. */
class TransactionTest extends TestCase {

	private wpdb $database;
	private Transaction $transactions;

	public function set_up(): void {
		parent::set_up();
		$this->database = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->database->suppress_errors( true );
		$this->database->query( 'CREATE TEMPORARY TABLE wpify_transaction_test (value varchar(40) NOT NULL) ENGINE=InnoDB' );
		$this->assertSame( '', $this->database->last_error );
		$this->transactions = new Transaction( $this->database );
	}

	public function tear_down(): void {
		$this->database->query( 'ROLLBACK' );
		$this->database->query( 'DROP TEMPORARY TABLE IF EXISTS wpify_transaction_test' );
		$this->database->close();
		parent::tear_down();
	}

	private function insert( string $value ): void {
		$this->assertSame( 1, $this->database->insert( 'wpify_transaction_test', array( 'value' => $value ) ) );
	}

	private function values(): array {
		return $this->database->get_col( 'SELECT value FROM wpify_transaction_test ORDER BY value' );
	}

	public function test_root_transaction_commits_and_returns_callback_value(): void {
		$result = $this->transactions->run( function (): int {
			$this->assertTrue( Transaction::is_running( $this->database ) );
			$this->insert( 'committed' );
			return 42;
		} );
		$this->assertSame( 42, $result );
		$this->assertSame( array( 'committed' ), $this->values() );
		$this->assertFalse( $this->transactions->is_active() );
		$this->assertFalse( Transaction::is_running( $this->database ) );
	}

	public function test_throwable_rolls_back_and_rethrows_the_original_object(): void {
		$error = new Error( 'Callback failed' );
		try {
			$this->transactions->run( function () use ( $error ): void {
				$this->insert( 'rolled back' );
				throw $error;
			} );
			$this->fail( 'Expected the callback error.' );
		} catch ( Error $caught ) {
			$this->assertSame( $error, $caught );
		}
		$this->assertSame( array(), $this->values() );
		$this->assertFalse( $this->transactions->is_active() );
		$this->assertFalse( Transaction::is_running( $this->database ) );
	}

	public function test_nested_instances_roll_back_only_the_failed_scope(): void {
		$this->transactions->run( function (): void {
			$this->insert( 'outer' );
			try {
				( new Transaction( $this->database ) )->run( function (): void {
					$this->insert( 'inner failed' );
					throw new RuntimeException( 'Abort inner' );
				} );
			} catch ( RuntimeException $error ) {
				$this->assertSame( 'Abort inner', $error->getMessage() );
			}
			$this->assertTrue( Transaction::is_running( $this->database ) );
			$this->transactions->run( function (): void {
				$this->insert( 'inner success' );
			} );
		} );
		$this->assertSame( array( 'inner success', 'outer' ), $this->values() );
		$this->assertFalse( Transaction::is_running( $this->database ) );
	}

	public function test_outer_failure_undoes_successful_inner_scope(): void {
		try {
			$this->transactions->run( function (): void {
				$this->transactions->run( function (): void {
					$this->insert( 'inner' );
				} );
				throw new RuntimeException( 'Abort outer' );
			} );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'Abort outer', $error->getMessage() );
		}
		$this->assertSame( array(), $this->values() );
	}

	public function test_external_transaction_keeps_ownership_on_success_and_failure(): void {
		$this->database->query( 'START TRANSACTION' );
		$this->insert( 'external' );
		$this->transactions->run( function (): void {
			$this->insert( 'joined' );
		} );
		try {
			$this->transactions->run( function (): void {
				$this->insert( 'failed' );
				throw new RuntimeException( 'Abort joined scope' );
			} );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'Abort joined scope', $error->getMessage() );
		}
		$this->assertTrue( $this->transactions->is_active() );
		$this->assertSame( array( 'external', 'joined' ), $this->values() );
		$this->database->query( 'ROLLBACK' );
		$this->assertSame( array(), $this->values() );
	}

	public function test_failed_start_does_not_invoke_callback(): void {
		$called = false;
		$filter = static fn( string $sql ): string => 'START TRANSACTION' === $sql ? 'INVALID TRANSACTION STATEMENT' : $sql;
		add_filter( 'query', $filter );
		try {
			$this->transactions->run( function () use ( &$called ): void {
				$called = true;
			} );
			$this->fail( 'Expected a failed start.' );
		} catch ( SqlException $error ) {
			$this->assertStringContainsString( 'Transaction statement failed:', $error->getMessage() );
		} finally {
			remove_filter( 'query', $filter );
		}
		$this->assertFalse( $called );
		$this->assertFalse( Transaction::is_running( $this->database ) );
	}

	public function test_failed_commit_rolls_back_instead_of_reporting_success(): void {
		$filter = static fn( string $sql ): string => 'COMMIT' === $sql ? 'INVALID TRANSACTION STATEMENT' : $sql;
		add_filter( 'query', $filter );
		try {
			$this->transactions->run( function (): void {
				$this->insert( 'not committed' );
			} );
			$this->fail( 'Expected a failed commit.' );
		} catch ( SqlException $error ) {
			$this->assertStringContainsString( 'Transaction statement failed:', $error->getMessage() );
		} finally {
			remove_filter( 'query', $filter );
		}
		$this->assertSame( array(), $this->values() );
		$this->assertFalse( $this->transactions->is_active() );
	}

	public function test_failed_rollback_retains_the_original_failure_as_previous(): void {
		$original = new RuntimeException( 'Business failure' );
		$filter   = static fn( string $sql ): string => 'ROLLBACK' === $sql ? 'INVALID TRANSACTION STATEMENT' : $sql;
		add_filter( 'query', $filter );
		try {
			$this->transactions->run( function () use ( $original ): void {
				$this->insert( 'pending' );
				throw $original;
			} );
			$this->fail( 'Expected rollback failure.' );
		} catch ( SqlException $error ) {
			$this->assertStringContainsString( 'Transaction rollback failed:', $error->getMessage() );
			$this->assertSame( $original, $error->getPrevious() );
		} finally {
			remove_filter( 'query', $filter );
		}
		$this->assertFalse( Transaction::is_running( $this->database ) );
	}

	public function test_lost_transaction_cannot_report_success(): void {
		try {
			$this->transactions->run( function (): void {
				$this->insert( 'already committed' );
				$this->database->query( 'COMMIT' );
			} );
			$this->fail( 'Expected detection of the lost transaction.' );
		} catch ( SqlException $error ) {
			$this->assertStringContainsString( 'Transaction was lost', $error->getMessage() );
		}
		// Detection cannot undo writes already committed by unsupported callback SQL.
		$this->assertSame( array( 'already committed' ), $this->values() );
	}
}
