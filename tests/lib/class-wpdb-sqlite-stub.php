<?php
/**
 * Minimal `$wpdb` backed by SQLite, for exercising datastore SQL without a MySQL server.
 *
 * This runs the queries rather than asserting on their text, so column typos, broken WHERE
 * clauses and malformed subqueries surface as real errors.
 *
 * It is not MySQL. DDL, collation behaviour and `SHOW TABLES` differ, so schema creation
 * (`dbDelta`) is still only verified on a real install — the test schema below mirrors
 * `XFacets_Install::create_tables()` by hand and has to be kept in step with it.
 *
 * @package XFacets/Tests
 */

class WPDB_SQLite_Stub {

	public $prefix = 'wp_';
	public $insert_id = 0;
	public $last_error = '';
	public $last_query = '';

	/** @var PDO */
	private $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'PRAGMA foreign_keys = ON' );
	}

	/** Create the schema mirroring XFacets_Install::create_tables(). */
	public function install_schema() {
		$this->pdo->exec(
			"CREATE TABLE {$this->prefix}xfacets_synonyms (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				language TEXT NOT NULL,
				type TEXT NOT NULL,
				terms TEXT NOT NULL,
				target TEXT NOT NULL,
				merge_key TEXT NOT NULL,
				enabled INTEGER NOT NULL DEFAULT 1,
				status TEXT NOT NULL DEFAULT 'active',
				origin TEXT NOT NULL DEFAULT 'local',
				cloud_id TEXT NOT NULL DEFAULT '',
				suggested_at TEXT DEFAULT NULL,
				decided_at TEXT DEFAULT NULL,
				created_at TEXT NOT NULL,
				updated_at TEXT NOT NULL,
				UNIQUE ( language, merge_key )
			)"
		);

		$this->pdo->exec(
			"CREATE TABLE {$this->prefix}xfacets_synonym_terms (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				rule_id INTEGER NOT NULL,
				side TEXT NOT NULL,
				term TEXT NOT NULL,
				UNIQUE ( rule_id, side, term )
			)"
		);
	}

	public function get_charset_collate() {
		return '';
	}

	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	/**
	 * Substitute placeholders left to right.
	 *
	 * Walks the format string rather than running a global replace, so a `%` inside a
	 * substituted value (a LIKE pattern, for instance) is never treated as a placeholder.
	 */
	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}

		$out    = '';
		$index  = 0;
		$length = strlen( $sql );

		for ( $i = 0; $i < $length; $i++ ) {
			if ( '%' !== $sql[ $i ] || $i + 1 >= $length ) {
				$out .= $sql[ $i ];
				continue;
			}

			$token = $sql[ $i + 1 ];

			if ( '%' === $token ) {
				$out .= '%';
				$i++;
				continue;
			}

			if ( 'd' === $token || 's' === $token || 'f' === $token ) {
				$value = $args[ $index ] ?? null;
				$index++;
				$i++;

				if ( 'd' === $token ) {
					$out .= (int) $value;
				} elseif ( 'f' === $token ) {
					$out .= (float) $value;
				} else {
					$out .= $this->pdo->quote( (string) $value );
				}

				continue;
			}

			$out .= $sql[ $i ];
		}

		return $out;
	}

	public function query( $sql ) {
		$this->last_query = $sql;

		try {
			return $this->pdo->exec( $sql );
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();

			throw new RuntimeException( "SQL failed: {$e->getMessage()}\nQuery: {$sql}" );
		}
	}

	public function get_results( $sql, $output = null ) {
		return $this->select( $sql );
	}

	public function get_row( $sql, $output = null ) {
		$rows = $this->select( $sql );

		return $rows ? $rows[0] : null;
	}

	public function get_var( $sql ) {
		$row = $this->get_row( $sql );

		return null === $row ? null : reset( $row );
	}

	public function get_col( $sql ) {
		return array_map(
			static function ( $row ) {
				return reset( $row );
			},
			$this->select( $sql )
		);
	}

	public function insert( $table, $data, $format = null ) {
		$columns      = array_keys( $data );
		$placeholders = implode( ',', array_fill( 0, count( $columns ), '?' ) );
		$sql          = "INSERT INTO {$table} (" . implode( ',', $columns ) . ") VALUES ({$placeholders})";

		try {
			$statement = $this->pdo->prepare( $sql );
			$statement->execute( array_values( $data ) );
			$this->insert_id = (int) $this->pdo->lastInsertId();

			return 1;
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();

			return false;
		}
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$set    = implode( ', ', array_map( static fn( $c ) => "{$c} = ?", array_keys( $data ) ) );
		$clause = implode( ' AND ', array_map( static fn( $c ) => "{$c} = ?", array_keys( $where ) ) );
		$sql    = "UPDATE {$table} SET {$set} WHERE {$clause}";

		try {
			$statement = $this->pdo->prepare( $sql );
			$statement->execute( array_merge( array_values( $data ), array_values( $where ) ) );

			return $statement->rowCount();
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();

			return false;
		}
	}

	private function select( $sql ) {
		$this->last_query = $sql;

		try {
			$statement = $this->pdo->query( $sql );

			return $statement->fetchAll( PDO::FETCH_ASSOC );
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();

			throw new RuntimeException( "SQL failed: {$e->getMessage()}\nQuery: {$sql}" );
		}
	}
}
