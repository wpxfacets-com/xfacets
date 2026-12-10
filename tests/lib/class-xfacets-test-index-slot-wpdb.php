<?php
/**
 * A wpdb stand-in for XFacets_Index_Slot_Datastore, with MySQL's semantics for exactly the
 * statements that class issues.
 *
 * XFacets_Test_Mysql_Server holds the option rows and the named locks; each
 * XFacets_Test_Index_Slot_Wpdb is one connection to it, so two of them model two PHP processes.
 * Named locks belong to a connection and vanish when it is killed. Like wpdb::query() (WordPress
 * 7.1 wp-includes/class-wpdb.php, 2269–2285), a query on a dead connection reconnects with a new
 * connection id and replays the same SQL. Row comparisons are byte-exact, as the datastore's
 * CAST(... AS BINARY) demands, and an UPDATE to identical bytes affects 0 rows, as MySQL reports.
 *
 * In bridge mode the rows are the calling test file's own get_option()/update_option() store, so
 * tests unrelated to the barrier keep seeding the assignment the way they always have.
 *
 * Never used by production code.
 */

declare(strict_types=1);

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

final class XFacets_Test_Mysql_Server {

	/** @var array<string,string> Option name => exact stored bytes (memory mode). */
	public array $rows = array();

	/** @var array<string,int> Lock name => holding connection id. */
	public array $locks = array();

	/** @var array<int,bool> Live connection ids. */
	public array $alive = array();

	public int $next_connection = 100;

	public bool $bridge = false;

	/** @var callable|null Called as ( template, arguments, connection ) before every mutating statement. */
	public $before_write = null;

	/** @var callable|null Called as ( template, arguments, connection ) after a mutating statement ran. */
	public $after_write = null;

	/** @var int Remaining statements that fail with a server error. */
	public int $fail_statements = 0;

	/** @var bool Fail every read. */
	public bool $fail_reads = false;

	/** @var list<array{0:string,1:array}> Executed statements: template and arguments. */
	public array $log = array();

	public function __construct( bool $bridge = false ) {
		$this->bridge = $bridge;
	}

	public function connect(): int {
		$id                 = ++$this->next_connection;
		$this->alive[ $id ] = true;

		return $id;
	}

	/** The connection dies; its named locks are released by the server. */
	public function kill( int $connection ): void {
		unset( $this->alive[ $connection ] );
		foreach ( $this->locks as $name => $holder ) {
			if ( $holder === $connection ) {
				unset( $this->locks[ $name ] );
			}
		}
	}

	public function get( string $name ): ?string {
		if ( ! $this->bridge ) {
			return $this->rows[ $name ] ?? null;
		}
		$value = get_option( $name, null );
		if ( null === $value || false === $value ) {
			return null;
		}

		return is_string( $value ) ? $value : serialize( $value );
	}

	public function set( string $name, ?string $raw ): void {
		if ( ! $this->bridge ) {
			if ( null === $raw ) {
				unset( $this->rows[ $name ] );
			} else {
				$this->rows[ $name ] = $raw;
			}
			return;
		}
		if ( null === $raw ) {
			delete_option( $name );
			return;
		}
		$value = @unserialize( $raw, array( 'allowed_classes' => false ) );
		update_option( $name, false === $value && 'b:0;' !== $raw ? $raw : $value, false );
	}
}

final class XFacets_Test_Index_Slot_Wpdb {

	public string $options = 'wp_options';

	public string $prefix = 'wp_';

	public string $last_error = '';

	public int $connection;

	public int $replays = 0;

	public XFacets_Test_Mysql_Server $server;

	public function __construct( ?XFacets_Test_Mysql_Server $server = null, bool $bridge = false ) {
		$this->server     = $server ?? new XFacets_Test_Mysql_Server( $bridge );
		$this->connection = $this->server->connect();
	}

	/** Statements stay structured so each one is interpreted exactly. */
	public function prepare( string $query, ...$args ): string {
		return (string) json_encode( array( 'q' => str_replace( $this->options, '{options}', $query ), 'a' => $args ) );
	}

	public function get_results( string $sql, $output = null ) {
		$result = $this->run( $sql );

		return is_array( $result ) ? $result : null;
	}

	public function get_var( string $sql ) {
		$result = $this->run( $sql );

		return is_array( $result ) ? null : $result;
	}

	public function query( string $sql ) {
		$result = $this->run( $sql );

		return is_int( $result ) ? $result : false;
	}

	/** The one raw, unprepared read XFacets_Sync_State::get_sync_log( true ) issues. */
	public function get_col( string $sql ): array {
		if ( ! isset( $this->server->alive[ $this->connection ] ) ) {
			$this->connection = $this->server->connect();
			++$this->replays;
		}
		if ( 1 !== preg_match( "/^SELECT option_value FROM \\S+ WHERE option_name = '([a-z0-9_]+)'$/", $sql, $match ) ) {
			$this->last_error = 'Unknown statement.';
			return array();
		}
		$value = $this->server->get( $match[1] );

		return null === $value ? array() : array( $value );
	}

	/** @return array|int|string|null|false */
	private function run( string $sql ) {
		$result = $this->execute( $sql );
		$q      = json_decode( $sql, true )['q'] ?? '';
		if ( is_int( $result ) && is_callable( $this->server->after_write ) ) {
			( $this->server->after_write )( $q, json_decode( $sql, true )['a'] ?? array(), $this->connection );
		}

		return $result;
	}

	/** @return array|int|string|null|false */
	private function execute( string $sql ) {
		$this->last_error = '';
		if ( ! isset( $this->server->alive[ $this->connection ] ) ) {
			// wpdb: "Database server has gone away, try to reconnect" — then the same SQL again.
			$this->connection = $this->server->connect();
			++$this->replays;
		}
		$statement = json_decode( $sql, true );
		if ( ! is_array( $statement ) ) {
			$this->last_error = 'Unprepared statement.';
			return false;
		}
		list( $q, $a ) = array( $statement['q'], $statement['a'] );
		$s = $this->server;
		$s->log[] = array( $q, $a );
		$reads = array( XFacets_Index_Slot_Datastore::SQL_READ_ONE, XFacets_Index_Slot_Datastore::SQL_READ_BARRIER );
		if ( in_array( $q, $reads, true ) && $s->fail_reads ) {
			$this->last_error = 'Read failed.';
			return false;
		}
		$writes = array( XFacets_Index_Slot_Datastore::SQL_CREATE, XFacets_Index_Slot_Datastore::SQL_REPLACE_FENCED, XFacets_Index_Slot_Datastore::SQL_REPLACE, XFacets_Index_Slot_Datastore::SQL_DELETE_FENCED, XFacets_Index_Slot_Datastore::SQL_DELETE_BY_NAME );
		if ( in_array( $q, $writes, true ) ) {
			if ( is_callable( $s->before_write ) ) {
				( $s->before_write )( $q, $a, $this->connection );
			}
			if ( ! isset( $s->alive[ $this->connection ] ) ) {
				$this->connection = $s->connect();
				++$this->replays;
			}
			if ( 0 < $s->fail_statements ) {
				--$s->fail_statements;
				$this->last_error = 'Server error.';
				return false;
			}
		}
		$owns = fn( string $lock ): bool => ( $s->locks[ $lock ] ?? null ) === $this->connection;

		switch ( $q ) {
			case XFacets_Index_Slot_Datastore::SQL_READ_ONE:
				$value = $s->get( $a[0] );
				return null === $value ? array() : array( array( 'option_value' => $value ) );
			case XFacets_Index_Slot_Datastore::SQL_READ_BARRIER:
				$rows = array();
				foreach ( array( $a[0], $a[1] ) as $name ) {
					$value = $s->get( $name );
					if ( null !== $value ) {
						$rows[] = array( 'option_name' => $name, 'option_value' => $value );
					}
				}
				return $rows;
			case XFacets_Index_Slot_Datastore::SQL_LOCK:
				if ( isset( $s->locks[ $a[0] ] ) && $s->locks[ $a[0] ] !== $this->connection ) {
					return '0';
				}
				$s->locks[ $a[0] ] = $this->connection;
				return '1';
			case XFacets_Index_Slot_Datastore::SQL_UNLOCK:
				if ( ! $owns( $a[0] ) ) {
					return '0';
				}
				unset( $s->locks[ $a[0] ] );
				return '1';
			case XFacets_Index_Slot_Datastore::SQL_OWNS_LOCK:
				return $owns( $a[0] ) ? '1' : '0';
			case XFacets_Index_Slot_Datastore::SQL_CREATE:
				if ( ! $owns( $a[2] ) || null !== $s->get( $a[0] ) ) {
					return 0;
				}
				$s->set( $a[0], $a[1] );
				return 1;
			case XFacets_Index_Slot_Datastore::SQL_REPLACE_FENCED:
			case XFacets_Index_Slot_Datastore::SQL_REPLACE:
				if ( ( XFacets_Index_Slot_Datastore::SQL_REPLACE_FENCED === $q && ! $owns( $a[3] ) ) || $s->get( $a[1] ) !== $a[2] || $a[0] === $a[2] ) {
					return 0;
				}
				$s->set( $a[1], $a[0] );
				return 1;
			case XFacets_Index_Slot_Datastore::SQL_DELETE_FENCED:
				if ( ! $owns( $a[2] ) || $s->get( $a[0] ) !== $a[1] ) {
					return 0;
				}
				$s->set( $a[0], null );
				return 1;
			case XFacets_Index_Slot_Datastore::SQL_DELETE_BY_NAME:
				if ( ! $owns( $a[1] ) || null === $s->get( $a[0] ) ) {
					return 0;
				}
				$s->set( $a[0], null );
				return 1;
		}
		$this->last_error = 'Unknown statement.';

		return false;
	}
}
