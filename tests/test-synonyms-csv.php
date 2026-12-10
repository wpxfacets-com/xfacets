<?php
/**
 * CSV import/export against the datastore, running real SQL through SQLite.
 *
 * Run with: php tests/test-synonyms-csv.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );

	$GLOBALS['xfacets_test_options'] = array();

	class WP_Error {
		private string $code;
		private string $message;
		private $data;

		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
			$this->data    = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message() {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}

		public function add_data( $data ) {
			$this->data = $data;
		}
	}

	function __( $text, $domain = null ) {
		return $text;
	}

	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}

	function wp_parse_args( $args, $defaults ) {
		return array_merge( $defaults, is_array( $args ) ? $args : array() );
	}

	function size_format( $bytes, $decimals = 0 ) {
		return round( $bytes / 1048576, $decimals ) . ' MB';
	}

	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['xfacets_test_options'] )
			? $GLOBALS['xfacets_test_options'][ $name ]
			: $default;
	}

	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['xfacets_test_options'][ $name ] = $value;

		return true;
	}

	require_once __DIR__ . '/lib/class-wpdb-sqlite-stub.php';

	class XFacets_Install {
		public static function get_synonyms_table_name() {
			global $wpdb;

			return $wpdb->prefix . 'xfacets_synonyms';
		}

		public static function get_synonym_terms_table_name() {
			global $wpdb;

			return $wpdb->prefix . 'xfacets_synonym_terms';
		}
	}
}

namespace XFacets\Tests\Csv {

	use RuntimeException;
	use WP_Error;
	use WPDB_SQLite_Stub;
	use XFacets\Datastores\XFacets_Synonym_Datastore;
	use XFacets_Synonym_CSV;

	require_once dirname( __DIR__ ) . '/includes/models/class-xfacets-synonym-rule.php';
	require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-synonym-datastore.php';
	require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-synonym-csv.php';

	function fail( string $message ): void {
		throw new RuntimeException( $message );
	}

	function assert_same( $expected, $actual, string $message ): void {
		if ( $expected !== $actual ) {
			fail( $message . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) );
		}
	}

	function assert_error( $actual, string $code, string $message ): void {
		if ( ! $actual instanceof WP_Error || $code !== $actual->get_error_code() ) {
			fail( $message . "\nExpected WP_Error: " . $code . "\nActual: " . var_export( $actual, true ) );
		}
	}

	function fresh(): array {
		$GLOBALS['xfacets_test_options'] = array();
		$GLOBALS['wpdb']                 = new WPDB_SQLite_Stub();
		$GLOBALS['wpdb']->install_schema();

		$store = new XFacets_Synonym_Datastore();

		return array( $store, new XFacets_Synonym_CSV( $store ) );
	}

	$tests = array();

	$tests['export_then_import_is_lossless'] = static function (): void {
		list( $store, $csv ) = fresh();

		$store->insert( array( 'type' => 'equivalent', 'terms' => array( 'sofa', 'couch', 'settee' ), 'target' => array() ) );
		$store->insert( array( 'type' => 'directional', 'terms' => array( 'iphone' ), 'target' => array( 'apple', 'smartphone' ) ) );
		$store->insert( array( 'type' => 'equivalent', 'terms' => array( '4k', 'uhd' ), 'target' => array(), 'enabled' => false ) );

		$shape = static function ( array $rules ): array {
			return array_map(
				static fn( $r ) => array( $r['type'], $r['terms'], $r['target'], $r['enabled'] ),
				$rules
			);
		};

		$before   = $shape( $store->get_all() );
		$exported = $csv->export();

		$result = $csv->import( $exported, 'replace' );
		if ( $result instanceof WP_Error ) {
			fail( 'Round-trip import failed: ' . $result->get_error_message() );
		}

		assert_same( $before, $shape( $store->get_all() ), 'Export followed by import must reproduce the rules.' );
	};

	$tests['multi_term_cells_survive_quoting'] = static function (): void {
		list( $store, $csv ) = fresh();

		$csv->import( "type,terms,target,enabled\nequivalent,\"sofa, couch, settee\",,1\n", 'replace' );

		assert_same(
			array( 'sofa', 'couch', 'settee' ),
			$store->get_all()[0]['terms'],
			'A quoted multi-term cell must not be shredded by the comma delimiter.'
		);
	};

	$tests['bom_does_not_break_the_header'] = static function (): void {
		list( $store, $csv ) = fresh();

		$result = $csv->import( "\xEF\xBB\xBFtype,terms,target,enabled\nequivalent,\"sofa, couch\",,1\n", 'replace' );

		if ( $result instanceof WP_Error ) {
			fail( 'A UTF-8 BOM must not break header detection: ' . $result->get_error_message() );
		}

		assert_same( 1, $store->count(), 'The row after a BOM header must import.' );
	};

	$tests['missing_columns_are_rejected'] = static function (): void {
		list( , $csv ) = fresh();

		assert_error(
			$csv->import( "foo,bar\n1,2\n", 'replace' ),
			'missing_csv_columns',
			'A file without the required columns must be rejected outright.'
		);
	};

	$tests['bad_rows_are_reported_with_line_numbers'] = static function (): void {
		list( $store, $csv ) = fresh();

		$summary = $csv->import(
			"type,terms,target,enabled\n" .
			"equivalent,\"sofa, couch\",,1\n" .       // line 2, valid
			"equivalent,\"lonely\",,1\n" .             // line 3, one term
			"magic,\"a, b\",,1\n" .                    // line 4, bad type
			"directional,\"iphone\",\"apple\",1\n",    // line 5, valid
			'replace'
		);

		assert_same( 2, $store->count(), 'Only the valid rows must be imported.' );
		assert_same( 2, count( $summary['rejected'] ), 'Both bad rows must be reported.' );
		assert_same( 3, $summary['rejected'][0]['line'], 'Line numbers must point at the offending row.' );
		assert_same( 4, $summary['rejected'][1]['line'], 'Line numbers must account for the header.' );
	};

	$tests['blank_lines_are_ignored'] = static function (): void {
		list( $store, $csv ) = fresh();

		$summary = $csv->import( "type,terms,target,enabled\nequivalent,\"sofa, couch\",,1\n\n\n", 'replace' );

		assert_same( 0, count( $summary['rejected'] ), 'Trailing blank lines are not errors.' );
		assert_same( 1, $store->count(), 'Blank lines must not produce rules.' );
	};

	$tests['merge_updates_matching_rules_and_keeps_the_rest'] = static function (): void {
		list( $store, $csv ) = fresh();

		$store->insert( array( 'type' => 'directional', 'terms' => array( 'iphone' ), 'target' => array( 'apple' ) ) );
		$store->insert( array( 'type' => 'equivalent', 'terms' => array( 'tv', 'telly' ), 'target' => array() ) );

		$summary = $csv->import(
			"type,terms,target,enabled\ndirectional,\"iphone\",\"apple, smartphone\",1\nequivalent,\"fridge, refrigerator\",,1\n",
			'merge'
		);

		assert_same( 1, $summary['updated'], 'The matching directional rule must be updated.' );
		assert_same( 1, $summary['added'], 'The new rule must be added.' );
		assert_same( 3, $store->count(), 'Merge must keep rules the file does not mention.' );
	};

	$tests['merge_preserves_ids'] = static function (): void {
		list( $store, $csv ) = fresh();

		$rule = $store->insert( array( 'type' => 'directional', 'terms' => array( 'iphone' ), 'target' => array( 'apple' ) ) );

		$csv->import( "type,terms,target,enabled\ndirectional,\"iphone\",\"apple, smartphone\",1\n", 'merge' );

		assert_same(
			array( 'apple', 'smartphone' ),
			$store->get( $rule['id'] )['target'],
			'An updated rule must keep its id, or provenance links break.'
		);
	};

	$tests['merge_reports_unchanged_rows_as_skipped'] = static function (): void {
		list( $store, $csv ) = fresh();

		$store->insert( array( 'type' => 'equivalent', 'terms' => array( 'sofa', 'couch' ), 'target' => array() ) );

		$summary = $csv->import( "type,terms,target,enabled\nequivalent,\"sofa, couch\",,1\n", 'merge' );

		assert_same( 0, $summary['updated'], 'An identical row is not an update.' );
		assert_same( 1, $summary['skipped'], 'An identical row must be reported as skipped.' );
	};

	$tests['replace_discards_existing_rules'] = static function (): void {
		list( $store, $csv ) = fresh();

		$store->insert( array( 'type' => 'equivalent', 'terms' => array( 'tv', 'telly' ), 'target' => array() ) );

		$csv->import( "type,terms,target,enabled\nequivalent,\"sofa, couch\",,1\n", 'replace' );

		assert_same( 1, $store->count(), 'Replace must drop everything that was there before.' );
		assert_same( array( 'sofa', 'couch' ), $store->get_all()[0]['terms'], 'Only the imported rule must remain.' );
	};

	$tests['duplicate_rows_in_one_file_are_collapsed'] = static function (): void {
		list( $store, $csv ) = fresh();

		$csv->import(
			"type,terms,target,enabled\nequivalent,\"sofa, couch\",,1\nequivalent,\"couch, sofa\",,0\n",
			'replace'
		);

		assert_same( 1, $store->count(), 'A duplicated row must not create two rules.' );
		assert_same( true, $store->get_all()[0]['enabled'], 'First occurrence wins, so row order cannot change the result.' );
	};

	$tests['boolean_cells_are_read_conservatively'] = static function (): void {
		list( $store, $csv ) = fresh();

		$csv->import(
			"type,terms,target,enabled\n" .
			"equivalent,\"a1, b1\",,0\n" .
			"equivalent,\"a2, b2\",,false\n" .
			"equivalent,\"a3, b3\",,no\n" .
			"equivalent,\"a4, b4\",,\n" .
			"equivalent,\"a5, b5\",,yes\n",
			'replace'
		);

		assert_same(
			array( false, false, false, true, true ),
			array_column( $store->get_all(), 'enabled' ),
			'Only recognised falsy values disable a rule; anything unfamiliar stays enabled.'
		);
	};

	$tests['export_of_an_empty_set_is_just_the_header'] = static function (): void {
		list( , $csv ) = fresh();

		assert_same( "language,type,terms,target,enabled\n", $csv->export(), 'An empty set exports as a usable template.' );
	};

	$tests['empty_file_is_rejected'] = static function (): void {
		list( , $csv ) = fresh();

		assert_error( $csv->import( "   \n", 'replace' ), 'empty_csv', 'An empty upload must be reported, not silently wipe the set.' );
	};

	$tests['multilingual_import_preflights_all_states_before_first_replacement_or_merge'] = static function (): void {
		list( $en, $csv ) = fresh();
		$en->insert( array( 'type' => 'equivalent', 'terms' => array( 'original', 'retained' ) ) );
		$stored = $GLOBALS['xfacets_test_options'][ XFacets_Synonym_Datastore::STATE_OPTION ];
		$stored['languages']['de'] = 'malformed';
		$GLOBALS['xfacets_test_options'][ XFacets_Synonym_Datastore::STATE_OPTION ] = $stored;
		$pdo = ( new \ReflectionProperty( $GLOBALS['wpdb'], 'pdo' ) )->getValue( $GLOBALS['wpdb'] );
		$changes = $pdo->query( 'SELECT total_changes()' )->fetchColumn();
		$before = serialize( $GLOBALS['xfacets_test_options'] );
		$input = "language,type,terms,target,enabled\nen,equivalent,\"changed, updated\",,1\nde,equivalent,\"neu, frisch\",,1\n";
		foreach ( array( 'replace', 'merge' ) as $mode ) {
			assert_error( $csv->import( $input, $mode ), 'xfacets_synonyms_invalid_state', 'Import silently accepted a malformed second language.' );
			assert_same( $changes, $pdo->query( 'SELECT total_changes()' )->fetchColumn(), 'Import mutated the first language before refusing the second.' );
			assert_same( $before, serialize( $GLOBALS['xfacets_test_options'] ), 'Import rewrote stored state.' );
		}
	};

	$tests['multilingual_roundtrip_and_legacy_default_mapping_are_isolated'] = static function (): void {
		$GLOBALS['xfacets_test_options'] = array();
		$GLOBALS['wpdb'] = new WPDB_SQLite_Stub();
		$GLOBALS['wpdb']->install_schema();
		$en = new XFacets_Synonym_Datastore( 'en' );
		$de = new XFacets_Synonym_Datastore( 'de' );
		$en->insert( array( 'type' => 'equivalent', 'terms' => array( 'shoe', 'footwear' ), 'target' => array() ) );
		$de->insert( array( 'type' => 'equivalent', 'terms' => array( 'schuh', 'schuhe' ), 'target' => array() ) );
		$csv = new XFacets_Synonym_CSV( $en );
		$exported = $csv->export();
		assert_same( true, false !== strpos( $exported, 'de,equivalent' ), 'Export omitted German rules.' );
		assert_same( true, false !== strpos( $exported, 'en,equivalent' ), 'Export omitted English rules.' );

		$csv->import( "type,terms,target,enabled\nequivalent,\"trainer, sneaker\",,1\n", 'replace' );
		assert_same( array( 'trainer', 'sneaker' ), $en->get_all()[0]['terms'], 'Legacy CSV did not map to the selected default language.' );
		assert_same( array( 'schuh', 'schuhe' ), $de->get_all()[0]['terms'], 'Legacy CSV replaced another language.' );
	};

	$failures = 0;
	foreach ( $tests as $name => $test ) {
		try {
			$test();
			echo "PASS {$name}\n";
		} catch ( \Throwable $error ) {
			$failures++;
			echo "FAIL {$name}: {$error->getMessage()}\n";
		}
	}

	exit( $failures > 0 ? 1 : 0 );
}
