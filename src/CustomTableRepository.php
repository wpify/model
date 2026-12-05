<?php

declare( strict_types=1 );

namespace Wpify\Model;

use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use Wpify\Model\Attributes\Column;
use Wpify\Model\Exceptions\KeyNotFoundException;
use Wpify\Model\Exceptions\PrimaryKeyException;
use Wpify\Model\Exceptions\RepositoryNotInitialized;
use Wpify\Model\Exceptions\SqlException;
use Wpify\Model\Interfaces\ModelInterface;
use wpdb;

/**
 * Base class for custom table repositories.
 * Extend this class to create a custom repository for your model from database table.
 */
abstract class CustomTableRepository extends Repository {
	private $reflection;
	private $columns = [];

	private string $sql = '';

	private array $primary_keys = [];

	private string $version         = '';
	private string $current_version = '';

	private bool $migrated = false;
	private string $migration_table = '';

	/** Reset schema caches when a shared repository switches physical tables. */
	private function prepare_table_context(): void {
		$table = $this->prefixed_table_name();
		if ( $table !== $this->migration_table ) {
			$this->migration_table = $table;
			$this->sql = '';
			$this->version = '';
			$this->current_version = '';
			$this->migrated = false;
		}
	}

	/**
	 * Repository constructor.
	 *
	 * @param bool $auto_migrate Whether to automatically migrate the table when the repository is used. Default is true.
	 * @param bool $use_prefix   Whether to use the WordPress table prefix for the table name. Default is true.
	 */
	public function __construct(
		private bool $auto_migrate = true,
		private bool $use_prefix = true,
	) {
	}

	/**
	 * Gets the model class reflection.
	 * @return ReflectionClass
	 * @throws ReflectionException
	 */
	private function reflection(): ReflectionClass {
		if ( empty( $this->reflection ) ) {
			$this->reflection = new ReflectionClass( $this->model() );
		}

		return $this->reflection;
	}

	/**
	 * Generates the SQL for the table creation.
	 * @return string
	 * @throws PrimaryKeyException
	 * @throws ReflectionException
	 */
	private function create_table_sql(): string {
		$this->prepare_table_context();
		if ( empty( $this->sql ) ) {
			$columns      = array();
			$unique_keys  = array();
			$foreign_keys = array();

			foreach ( $this->columns() as $column ) {
				$columns[] = $column['attribute']->create_column_sql( $column['name'], $column['type'] );

				if ( $column['attribute']->unique ) {
					$unique_keys[] = $column['name'];
				}
				if ( is_array( $column['attribute']->foreign_key ) && ! empty( $column['attribute']->foreign_key ) ) {
					$foreign_key = $column['attribute']->foreign_key;
					if ( '' !== $foreign_key[ Column::FOREIGN_TABLE ] && '' !== $foreign_key[ Column::FOREIGN_COLUMN ] ) {
						$foreign_keys[ $column['name'] ] = $foreign_key;
					}
				}
			}

			if ( count( $unique_keys ) > 0 ) {
				foreach ( $unique_keys as $unique_key ) {
					$columns[] = sprintf( "UNIQUE KEY %s (%s)", $unique_key, $unique_key );
				}
			}
			if ( count( $foreign_keys ) > 0 ) {
				$foreign_keys_counter = 1;
				foreach ( $foreign_keys as $column_name => $settings ) {
					$columns[] = sprintf(
						"CONSTRAINT `%s_ibfk_%d` FOREIGN KEY (`%s`) REFERENCES `%s` (`%s`) %s",
						$this->prefixed_table_name(),
						$foreign_keys_counter,
						$column_name,
						$this->db()->prefix . $settings[ Column::FOREIGN_TABLE ],
						$settings[ Column::FOREIGN_COLUMN ],
						$settings[ Column::FOREIGN_SETTINGS ] ?? '',
					);
					$foreign_keys_counter++;
				}
			}

			$columns[] = sprintf( "PRIMARY KEY  (%s)", $this->primary_key() );

			$sql       = sprintf(
				"CREATE TABLE %s (\n\t%s\n) %s;",
				$this->prefixed_table_name(),
				implode( ",\n\t", $columns ),
				$this->db()->get_charset_collate(),
			);
			$this->sql = $sql;
		}


		return $this->sql;
	}

	/**
	 * Returns the primary key for the table. If the model is passed in, it will return the value of the primary key.
	 *
	 * @param ModelInterface|null $model The model to get the primary key value from.
	 *
	 * @return string
	 * @throws PrimaryKeyException
	 * @throws ReflectionException
	 */
	public function primary_key( ?ModelInterface $model = null ): mixed {
		if ( empty( $this->primary_keys ) ) {
			$primary_keys = array();

			foreach ( $this->columns() as $column ) {
				if ( $column['attribute']->primary_key ) {
					$primary_keys[ $column['property'] ] = $column['name'];
				}
			}
			$this->primary_keys = $primary_keys;
		}

		if ( count( $this->primary_keys ) !== 1 ) {
			throw new PrimaryKeyException( 'The model ' . $this->model() . ' must contain at exactly one primary key column.' );
		}

		foreach ( $this->primary_keys as $property => $column ) {
			if ( $model ) {
				return $model->$property;
			} else {
				return $column;
			}
		}

		return '';
	}

	/**
	 * Returns the version of the table.
	 * @return string
	 * @throws PrimaryKeyException
	 * @throws ReflectionException
	 */
	private function version(): string {
		$this->prepare_table_context();

		if ( empty( $this->version ) ) {
			$this->version = md5( $this->create_table_sql() );
		}

		return $this->version;
	}

	/**
	 * Returns or sets the installed version of the table.
	 *
	 * @param string $new_version If a new version is passed in, it will be saved.
	 *
	 * @return string
	 */
	private function current_version( string $new_version = '' ): string {
		$this->prepare_table_context();
		if ( $this->current_version && '' === $new_version ) {
			return $this->current_version;
		}

		$option_name = 'custom_table_' . $this->table_name() . '_version';

		if ( ! empty( $new_version ) ) {
			update_option( $option_name, $new_version );

			$current_version = $new_version;
		}

		if ( empty( $current_version ) ) {
			$current_version = get_option( $option_name );
		}

		if ( ! is_string( $current_version ) ) {
			$current_version = '';
		}

		$this->current_version = $current_version;

		return $this->current_version;
	}

	/**
	 * Returns the table name without WordPress table prefix.
	 * @return string
	 */
	abstract public function table_name(): string;

	/**
	 * Returns prefixed table name. If the prefix is disabled, it will return the table name without prefix.
	 * @return string
	 */
	public function prefixed_table_name(): string {
		if ( $this->use_prefix ) {
			return $this->db()->prefix . $this->table_name();
		}

		return $this->table_name();
	}

	/**
	 * Migrates the table to the latest version if it is not already.
	 * @return void
	 * @throws PrimaryKeyException
	 * @throws ReflectionException
	 */
	public function migrate(): void {
		$this->prepare_table_context();
		global $wpdb;

		if ( $this->migrated ) {
			return;
		}

		if ( $this->version() === $this->current_version() ) {
			return;
		}

		if ( Transaction::is_running( $this->db() ) ) {
			throw new SqlException( 'Migrate custom tables before starting a transaction.' );
		}

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta( $this->create_table_sql() );

		if ( '' !== $wpdb->last_error ) {
			return;
		}

		$this->current_version( $this->version() );

		$this->migrated = true;
	}

	/**
	 * Migrates the table if auto migration is enabled.
	 * @return void
	 * @throws PrimaryKeyException
	 * @throws ReflectionException
	 */
	protected function auto_migrate(): void {
		if ( $this->auto_migrate ) {
			$this->migrate();
		}
	}

	/**
	 * Returns the database object.
	 * @return wpdb
	 */
	protected function db(): wpdb {
		global $wpdb;

		return $wpdb;
	}

	/**
	 * Run database writes atomically, preparing this repository before entry.
	 *
	 * Migrate any other participating custom tables before calling this method.
	 *
	 * @template T
	 * @param callable(): T $operation Database-only operation.
	 * @return T
	 * @throws SqlException When migration or transaction control fails.
	 */
	public function transaction( callable $operation ): mixed {
		$transaction = new Transaction( $this->db() );
		if ( $transaction->is_active() && $this->auto_migrate && ! $this->migrated && $this->version() !== $this->current_version() ) {
			throw new SqlException( 'Migrate custom tables before starting a transaction.' );
		}
		$this->auto_migrate();
		if ( $this->auto_migrate && $this->version() !== $this->current_version() ) {
			throw new SqlException( 'Could not migrate a transaction repository.' );
		}
		return $transaction->run( $operation );
	}

	/**
	 * Returns the columns for the table.
	 * @return array{ property:string, name:string, type:string, attribute:Column }[]
	 * @throws ReflectionException
	 */
	public function columns(): array {
		if ( empty( $this->columns ) ) {
			$columns = array();

			foreach ( $this->reflection()->getProperties() as $property ) {
				foreach ( $property->getAttributes( Column::class, ReflectionAttribute::IS_INSTANCEOF ) as $attribute ) {
					/** @var Column $column */
					$column = $attribute->newInstance();

					$columns[ $property->getName() ] = array(
						'property'  => $property->getName(),
						'name'      => empty( $column->name ) ? $property->getName() : $column->name,
						'type'      => $property->getType()->getName(),
						'attribute' => $column,
					);
				}
			}
			$this->columns = $columns;
		}

		return $this->columns;
	}

	/**
	 * Returns a single result from the database by its primary key(s).
	 *
	 * @param mixed $source
	 *
	 * @return object|null
	 * @throws KeyNotFoundException
	 * @throws PrimaryKeyException
	 * @throws ReflectionException
	 * @throws RepositoryNotInitialized
	 * @throws SqlException
	 */
	public function query_single( mixed $source ): ?object {
		if ( empty( $source ) ) {
			return null;
		}

		$items = $this->find(
			array(
				'where' => sprintf( '`%s` = \'%s\'', $this->primary_key(), esc_sql( $source ) ),
				'limit' => 1,
			),
		);

		foreach ( $items as $item ) {
			return $item;
		}

		return null;
	}

	/**
	 * Returns a model instance from the source by its primary key.
	 *
	 * @param mixed $source
	 *
	 * @return ModelInterface|null
	 * @throws KeyNotFoundException
	 * @throws PrimaryKeyException
	 * @throws ReflectionException
	 * @throws RepositoryNotInitialized
	 * @throws SqlException
	 */
	public function get( mixed $source ): ?ModelInterface {
		if ( empty( $source ) ) {
			return null;
		}

		$model = $this->model();

		if ( $source instanceof $model ) {
			return $source;
		}

		if ( is_object( $source ) ) {
			$db_item     = $source;
			$primary_key = $this->primary_key();

			if ( ! isset( $source->$primary_key ) ) {
				throw new PrimaryKeyException( 'The source must contain a primary key ' . $primary_key );
			}
		} else {
			$db_item = $this->query_single( $source );
		}

		if ( empty( $db_item ) ) {
			return null;
		}

		$model_class = $this->model();
		$item        = new $model_class( $this->manager() );

		$item->source( $db_item );

		return $item;
	}

	/**
	 * Drops the table from the database.
	 * @return bool
	 */
	public function drop_table(): bool {
		return $this->db()->query( sprintf( 'DROP TABLE IF EXISTS `%s`', $this->prefixed_table_name() ) );
	}

	/**
	 * Updates or inserts a model into the database.
	 * If the model has a source, it will be updated, otherwise it will be inserted. If the model has a primary key, it will be used to find the row to update.
	 *
	 * @param ModelInterface $model
	 *
	 * @return ModelInterface
	 * @throws KeyNotFoundException
	 * @throws PrimaryKeyException
	 * @throws ReflectionException
	 * @throws RepositoryNotInitialized
	 * @throws SqlException
	 */
	public function save( ModelInterface $model ): ModelInterface {
		$this->auto_migrate();

		$data  = array();
		$where = array();

		foreach ( $this->columns() as $column ) {
			/** @var Column $attribute */
			$attribute = $column['attribute'];

			if ( ! empty( $attribute->on_update ) ) {
				continue;
			}

			if ( $attribute->primary_key ) {
				$where[ $column['name'] ] = maybe_serialize( $model->{$column['property']} ?? null );
			} elseif ( $column['attribute']->type === Column::JSON ) {
				$data[ $column['name'] ] = wp_json_encode( $model->{$column['property']} ?? null );
			} else {
				$data[ $column['name'] ] = maybe_serialize( $model->{$column['property']} ?? null );
			}
		}

		if ( $model->source() ) {
			$result = $this->db()->update( $this->prefixed_table_name(), $data, $where );
			$action = 'update';
		} else {
			$result = $this->db()->insert( $this->prefixed_table_name(), array_merge( $where, $data ) );

			if ( $this->db()->insert_id && count( $where ) === 1 ) {
				foreach ( $where as $key => $value ) {
					$where[ $key ] = $this->db()->insert_id;
				}
			}

			$model->{$this->primary_key()} = $this->db()->insert_id;
			$action                        = 'insert';
		}

		if ( false === $result ) {
			throw new SqlException( $this->db()->last_error );
		}

		if ( apply_filters( 'wpify_model_refresh_model_after_save', true, $model, $this ) ) {
			$model->refresh( $this->query_single( $this->primary_key( $model ) ) );
		}

		do_action( 'wpify_model_repository_save_' . $action, $model, $this );

		return $model;
	}

	/**
	 * Deletes a model from the database. The model must have a primary key.
	 *
	 * @param ModelInterface $model
	 * @param bool           $force_delete Unused.
	 *
	 * @return bool
	 * @throws PrimaryKeyException
	 * @throws ReflectionException
	 * @throws SqlException
	 */
	public function delete( ModelInterface $model, bool $force_delete = true ): bool {
		$this->auto_migrate();

		if ( empty( $this->primary_key( $model ) ) ) {
			return false;
		}

		$result = $this->db()->delete( $this->prefixed_table_name(), array( $this->primary_key() => $this->primary_key( $model ) ) );

		if ( false === $result ) {
			throw new SqlException( $this->db()->last_error );
		}

		return $result > 0;
	}

	/**
	 * Returns a list of models from the database based on the given arguments.
	 * Arguments:
	 * - where: string|array
	 * - order_by: string|array
	 * - limit: int
	 * - offset: int
	 * - group_by: string|array
	 * - having: string|array
	 * - distinct: bool
	 * - count: bool
	 *
	 * @param array $args
	 *
	 * @return ModelInterface[]
	 * @throws KeyNotFoundException
	 * @throws PrimaryKeyException
	 * @throws ReflectionException
	 * @throws RepositoryNotInitialized
	 * @throws SqlException
	 */
	public function find( array $args = array() ): array {
		$this->auto_migrate();

		$columns = implode( ',', array_map( fn( $column ) => $this->prefixed_table_name() . '.' . $column['name'], $this->columns() ) );

		if ( ! empty( $args['select'] ) ) {
			$query = $args['select'];
		} else {
			$query = "SELECT {$columns} FROM {$this->prefixed_table_name()}";
		}

		if ( ! empty( $args['count'] ) ) {
			$query = str_replace( 'SELECT', 'SELECT COUNT(*)', $query );
		}

		if ( ! empty( $args['distinct'] ) ) {
			$query = str_replace( 'SELECT', 'SELECT DISTINCT', $query );
		}

		if ( ! empty( $args['join'] ) ) {
			$query = $query . ' ' . $args['join'];
		}

		if ( ! empty( $args['where'] ) ) {
			$query .= ' WHERE ' . $this->transform_where( $args['where'] );
		}

		if ( ! empty( $args['order_by'] ) ) {
			if ( is_array( $args['order_by'] ) ) {
				$args['order_by'] = join( ', ', $args['order_by'] );
			}

			$query .= ' ORDER BY ' . $args['order_by'];
		}

		if ( ! empty( $args['limit'] ) ) {
			$query .= ' LIMIT ' . $args['limit'];
		}

		if ( ! empty( $args['offset'] ) ) {
			$query .= ' OFFSET ' . $args['offset'];
		}

		if ( ! empty( $args['group_by'] ) ) {
			if ( is_array( $args['group_by'] ) ) {
				$args['group_by'] = join( ', ', $args['group_by'] );
			}

			$query .= ' GROUP BY ' . $args['group_by'];
		}

		if ( ! empty( $args['having'] ) ) {
			$query .= ' HAVING ' . $this->transform_where( $args['having'] );
		}

		$data = $this->db()->get_results( $query );

		if ( $this->db()->last_error ) {
			throw new SqlException( $this->db()->last_error );
		}

		$items = array();

		foreach ( $data as $item ) {
			$items[] = $this->get( $item );
		}

		return $items;
	}

	private function transform_where( string|array $conditions, string $glue = 'AND' ): string {
		if ( is_string( $conditions ) ) {
			return $conditions;
		}

		$clauses   = array();
		$next_glue = $glue;
		$is_first  = true;

		foreach ( $conditions as $key => $condition ) {
			$regex_select = "/^SELECT\s+/i";

			if ( is_int( $key ) && is_string( $condition ) && in_array( strtoupper( $condition ), array( 'AND', 'OR' ) ) ) {
				// the condition is a glue, so we need to change the next used glue
				$next_glue = strtoupper( $condition );

				// if the glue is at the beginning, we use it as a default glue
				if ( $is_first ) {
					$glue = $next_glue;
				}

				continue;
			}

			// the condition is not the first one, so we need to add the glue
			if ( ! $is_first ) {
				$clauses[] = $next_glue;
				$next_glue = $glue;
			}

			if ( is_int( $key ) && is_string( $condition ) ) {
				// the condition is a SQL snippet, so we don't need to do anything
				$clauses[] = '(' . $condition . ')';
			} elseif ( is_int( $key ) && is_array( $condition ) ) {
				// the condition is an array with other conditions, so we need to process it recursively
				$clauses[] = '(' . $this->transform_where( $condition ) . ')';
			} elseif ( is_string( $key ) ) {
				// the condition is for a particular columns
				$parts    = preg_split( '/\s+/', trim( $key ), 2 );
				$column   = $parts[0] ?? null;
				$operator = $parts[1] ?? null;

				if ( is_string( $condition ) ) {
					$condition = trim( $condition );
				}

				if ( empty( $operator ) ) {
					if ( is_array( $condition ) ) {
						$operator = 'IN';
					} else {
						$operator = '=';
					}
				} else {
					$operator = strtoupper( $operator );
				}


				if ( is_string( $condition ) && $operator === 'LIKE' ) {
					$condition = "'" . join( '%', array_map( function ( $part ) {
							return esc_sql( $part );
						}, explode( '%', $condition ) ) ) . "'";
				} elseif ( is_string( $condition ) && preg_match( $regex_select, $condition ) ) {
					$condition = '(' . $condition . ')';

					// we need to remove operator, because column name itself is an operator
					if ( in_array( strtoupper( $column ), array( 'EXISTS', 'NOT EXISTS' ) ) ) {
						$operator = '';
					}
				} elseif ( in_array( $operator, array( 'BETWEEN', 'NOT BETWEEN' ) ) ) {
					if ( is_array( $condition ) && count( $condition ) === 2 ) {
						$condition = $this->convert_value_for_sql( $condition[0] ) . ' AND ' . $this->convert_value_for_sql( $condition[1] );
					} else {
						throw new SqlException( 'The condition for the column ' . $column . ' must be an array with two values.' );
					}
				} else {
					$condition = $this->convert_value_for_sql( $condition );
				}

				if ( $condition === 'NULL' && ! in_array( $operator, array( 'IS', 'IS NOT' ) ) ) {
					$operator = 'IS';
				}

				$clauses[] = join( ' ', array_filter( array( $column, $operator, $condition ) ) );
			}

			$is_first = false;
		}

		return join( ' ', $clauses );
	}

	private function convert_value_for_sql( $value ) {
		if ( is_bool( $value ) ) {
			$value = $value ? 'TRUE' : 'FALSE';
		} elseif ( is_string( $value ) ) {
			$value = "'" . esc_sql( $value ) . "'";
		} elseif ( is_array( $value ) ) {
			$value = '(' . join( ',',
			                     array_map( function ( $part ) {
				                     return $this->convert_value_for_sql( $part );
			                     }, $value ),
				) . ')';
		} elseif ( is_null( $value ) ) {
			$value = 'NULL';
		} elseif ( is_numeric( $value ) ) {
			// keep the value as it is
		} elseif ( is_null( $value ) ) {
			$value = 'NULL';
		} else {
			$value = "''";
		}

		return $value;
	}

	/**
	 * Returns a list of models by their primary keys.
	 * If the model has a composite primary key, the ids must be an array of arrays.
	 *
	 * @param array $ids
	 *
	 * @return ModelInterface[]
	 * @throws KeyNotFoundException
	 * @throws PrimaryKeyException
	 * @throws ReflectionException
	 * @throws RepositoryNotInitialized
	 * @throws SqlException
	 */
	public function find_by_ids( array $ids ): array {
		$primary_key = $this->primary_key();

		return $this->find( array(
			                    'where' => array(
				                    "{$primary_key} IN (" . join( ',', $ids ) . ')',
			                    ),
		                    ) );
	}

	/**
	 * Returns all items from the database.
	 *
	 * @param array $args
	 *
	 * @return ModelInterface[]
	 * @throws KeyNotFoundException
	 * @throws PrimaryKeyException
	 * @throws ReflectionException
	 * @throws RepositoryNotInitialized
	 * @throws SqlException
	 */
	public function find_all( array $args = array() ): array {
		return $this->find( $args );
	}
}
