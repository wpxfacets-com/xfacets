<?php
/**
 * Datastore tests. The SQL is executed against SQLite, not asserted as text.
 *
 * Run with: php tests/test-synonyms-datastore.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	// WordPress output-format constants used by $wpdb.
	define( 'ARRAY_A', 'ARRAY_A' );
	define( 'ARRAY_N', 'ARRAY_N' );
	define( 'OBJECT', 'OBJECT' );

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

	// Only the frozen `xfacets_synonyms_set_name` hook is observed; every other hook passes its value through.
	$GLOBALS['xfacets_test_set_name_filter'] = null;
	$GLOBALS['xfacets_test_set_name_calls']  = array();

	function apply_filters( $hook, $value, ...$args ) {
		if ( 'xfacets_synonyms_set_name' !== $hook ) {
			return $value;
		}
		$GLOBALS['xfacets_test_set_name_calls'][] = array( $value, $args );
		$filter = $GLOBALS['xfacets_test_set_name_filter'];

		return null === $filter ? $value : $filter( $value, ...$args );
	}

	function xfacets() { ++$GLOBALS['xfacets_test_transport_resolution']; return null; }

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}

	function wp_parse_args( $args, $defaults ) {
		return array_merge( $defaults, is_array( $args ) ? $args : array() );
	}

	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['xfacets_test_options'] )
			? $GLOBALS['xfacets_test_options'][ $name ]
			: $default;
	}

	function update_option( $name, $value, $autoload = null ) {
		if ( ! empty( $GLOBALS['xfacets_test_state_write_failure'] ) ) { return false; }
		$GLOBALS['xfacets_test_options'][ $name ] = $value;

		return true;
	}

	require_once __DIR__ . '/lib/class-wpdb-sqlite-stub.php';

	/** Stand-in for the install class: only the table names are needed here. */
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

namespace XFacets\Tests\Datastore {

	use RuntimeException;
	use WP_Error;
	use WPDB_SQLite_Stub;
	use XFacets\Datastores\XFacets_Synonym_Datastore;

	require_once dirname( __DIR__ ) . '/includes/models/class-xfacets-synonym-rule.php';
	require_once dirname( __DIR__ ) . '/includes/datastores/class-xfacets-synonym-datastore.php';
	require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-synonym-deployer.php';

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

	function store(): XFacets_Synonym_Datastore {
		$GLOBALS['xfacets_test_options'] = array();
		$GLOBALS['wpdb']                 = new WPDB_SQLite_Stub();
		$GLOBALS['wpdb']->install_schema();

		return new XFacets_Synonym_Datastore();
	}

	function equivalent( array $terms, array $extra = array() ): array {
		return array_merge( array( 'type' => 'equivalent', 'terms' => $terms, 'target' => array() ), $extra );
	}

	function directional( array $terms, array $target, array $extra = array() ): array {
		return array_merge( array( 'type' => 'directional', 'terms' => $terms, 'target' => $target ), $extra );
	}

	$tests = array();

	/* ------------------------------------------------------------------- basic CRUD */

	$tests['insert_and_read_back'] = static function (): void {
		$store = store();
		$rule  = $store->insert( equivalent( array( 'sofa', 'couch', 'settee' ) ) );

		if ( $rule instanceof WP_Error ) {
			fail( 'Insert failed: ' . $rule->get_error_message() );
		}

		assert_same( array( 'sofa', 'couch', 'settee' ), $rule['terms'], 'Terms must survive the round trip.' );
		assert_same( true, $rule['enabled'], 'A new rule is enabled by default.' );
		assert_same( 'active', $rule['status'], 'A new rule is active by default.' );
		assert_same( 1, $store->count(), 'The rule must be counted.' );
	};

	$tests['duplicate_insert_is_rejected_by_the_unique_key'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'sofa', 'couch' ) ) );

		assert_error(
			$store->insert( equivalent( array( 'couch', 'sofa' ) ) ),
			'duplicate_synonym',
			'Term order must not create a second rule.'
		);
	};

	$tests['update_changes_terms_and_merge_key'] = static function (): void {
		$store = store();
		$rule  = $store->insert( equivalent( array( 'sofa', 'couch' ) ) );

		$updated = $store->update( $rule['id'], equivalent( array( 'sofa', 'couch', 'settee' ) ) );

		assert_same( array( 'sofa', 'couch', 'settee' ), $updated['terms'], 'The update must persist.' );
		assert_same( $rule['id'], $updated['id'], 'The id must not change.' );
	};

	$tests['update_onto_another_rules_terms_is_rejected'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'sofa', 'couch' ) ) );
		$second = $store->insert( equivalent( array( 'tv', 'telly' ) ) );

		assert_error(
			$store->update( $second['id'], equivalent( array( 'couch', 'sofa' ) ) ),
			'duplicate_synonym',
			'An update must not collide with an existing rule.'
		);
	};

	$tests['update_of_a_missing_rule_is_reported'] = static function (): void {
		assert_error(
			store()->update( 4242, equivalent( array( 'a', 'b' ) ) ),
			'unknown_synonym',
			'Editing something that was deleted in another tab must not create it.'
		);
	};

	$tests['delete_removes_rule_and_its_terms'] = static function (): void {
		global $wpdb;

		$store = store();
		$rule  = $store->insert( equivalent( array( 'sofa', 'couch' ) ) );

		assert_same( 1, $store->delete( array( $rule['id'] ) ), 'One rule must be removed.' );
		assert_same( 0, $store->count(), 'The rule must be gone.' );

		$orphans = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}xfacets_synonym_terms" );
		assert_same( 0, $orphans, 'Deleting a rule must not leave orphaned term rows.' );
	};

	$tests['bulk_disable'] = static function (): void {
		$store = store();
		$a     = $store->insert( equivalent( array( 'sofa', 'couch' ) ) );
		$b     = $store->insert( equivalent( array( 'tv', 'telly' ) ) );

		assert_same( 2, $store->set_enabled( array( $a['id'], $b['id'] ), false ), 'Both rules must be updated.' );
		assert_same( 0, count( $store->get_active() ), 'Disabled rules are not deployable.' );
	};

	/* ------------------------------------------------------------------- pagination */

	$tests['pagination_slices_without_loading_everything'] = static function (): void {
		$store = store();
		for ( $i = 0; $i < 30; $i++ ) {
			$store->insert( equivalent( array( "term{$i}", "alt{$i}" ) ) );
		}

		$first = $store->get_page( array( 'per_page' => 10, 'page' => 1 ) );
		$third = $store->get_page( array( 'per_page' => 10, 'page' => 3 ) );

		assert_same( 30, $first['total'], 'The total must count every rule, not just the page.' );
		assert_same( 3, $first['pages'], 'Page count must be derived from the total.' );
		assert_same( 10, count( $first['rules'] ), 'A page must hold per_page rules.' );
		assert_same( 10, count( $third['rules'] ), 'The last page must be full here.' );

		$ids = array_merge( array_column( $first['rules'], 'id' ), array_column( $third['rules'], 'id' ) );
		assert_same( 20, count( array_unique( $ids ) ), 'Pages must not overlap.' );
	};

	$tests['per_page_is_capped'] = static function (): void {
		$page = store()->get_page( array( 'per_page' => 99999 ) );

		assert_same(
			XFacets_Synonym_Datastore::MAX_PER_PAGE,
			$page['per_page'],
			'A client asking for everything must not be able to bypass paging.'
		);
	};

	/* ------------------------------------------------------------------- filtering */

	$tests['search_matches_through_the_term_index'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'sofa', 'couch' ) ) );
		$store->insert( equivalent( array( 'television', 'telly' ) ) );
		$store->insert( directional( array( 'iphone' ), array( 'apple', 'smartphone' ) ) );

		assert_same( 1, $store->get_page( array( 'search' => 'sofa' ) )['total'], 'An exact term must match.' );
		assert_same( 1, $store->get_page( array( 'search' => 'tele' ) )['total'], 'A prefix must match.' );
		assert_same( 1, $store->get_page( array( 'search' => 'APPLE' ) )['total'], 'Search must be case-insensitive and cover targets.' );
		assert_same( 0, $store->get_page( array( 'search' => 'nothing' ) )['total'], 'An unknown term matches nothing.' );
	};

	$tests['search_does_not_match_mid_word'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'television', 'telly' ) ) );

		assert_same(
			0,
			$store->get_page( array( 'search' => 'vision' ) )['total'],
			'A prefix index must not behave like a substring scan.'
		);
	};

	$tests['filters_by_type_and_status'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'sofa', 'couch' ) ) );
		$store->insert( directional( array( 'iphone' ), array( 'apple' ) ) );
		$disabled = $store->insert( equivalent( array( 'tv', 'telly' ) ) );
		$store->set_enabled( array( $disabled['id'] ), false );

		assert_same( 1, $store->get_page( array( 'type' => 'directional' ) )['total'], 'Type filter must work.' );
		assert_same( 1, $store->get_page( array( 'status' => 'disabled' ) )['total'], 'Disabled is a status in the UI sense.' );
		assert_same( 2, $store->get_page( array( 'status' => 'active' ) )['total'], 'A disabled rule is not active.' );
	};

	$tests['counts_summarise_the_whole_set'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'sofa', 'couch' ) ) );
		$store->insert( equivalent( array( 'a', 'b' ), array( 'status' => 'pending' ) ) );
		$disabled = $store->insert( equivalent( array( 'c', 'd' ) ) );
		$store->set_enabled( array( $disabled['id'] ), false );

		$counts = $store->get_counts();

		assert_same( 3, $counts['all'], 'All must include every rule.' );
		assert_same( 1, $counts['active'], 'Only enabled active rules count as active.' );
		assert_same( 1, $counts['pending'], 'Pending rules are counted separately.' );
		assert_same( 1, $counts['disabled'], 'Disabled wins over status for counting.' );
	};

	/* ------------------------------------------------------------------- overlaps */

	$tests['overlaps_are_found_through_the_term_index'] = static function (): void {
		$store = store();
		$a = $store->insert( equivalent( array( 'sofa', 'couch' ) ) );
		$b = $store->insert( equivalent( array( 'sofa', 'sectional' ) ) );
		$store->insert( equivalent( array( 'tv', 'telly' ) ) );

		$overlaps = $store->find_overlaps();

		assert_same( 2, count( $overlaps ), 'Exactly the two rules sharing "sofa" must be reported.' );
		assert_same( array( $b['id'] ), $overlaps[ $a['id'] ], 'Each rule must point at its counterpart.' );
	};

	$tests['disabled_rules_do_not_create_overlaps'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'sofa', 'couch' ) ) );
		$b = $store->insert( equivalent( array( 'sofa', 'sectional' ) ) );
		$store->set_enabled( array( $b['id'] ), false );

		assert_same( array(), $store->find_overlaps(), 'A rule that is not deployed cannot collide.' );
	};

	$tests['target_side_does_not_create_overlaps'] = static function (): void {
		$store = store();
		$store->insert( directional( array( 'iphone' ), array( 'apple' ) ) );
		$store->insert( directional( array( 'macbook' ), array( 'apple' ) ) );

		assert_same(
			array(),
			$store->find_overlaps(),
			'Two brands expanding into the same category is normal modelling, not a conflict.'
		);
	};

	/* ------------------------------------------------------------------- revisions */

	$tests['revision_tracks_the_deployable_payload'] = static function (): void {
		$store = store();

		$rule = $store->insert( equivalent( array( 'sofa', 'couch' ) ) );
		assert_same( 1, $store->get_state()['revision'], 'The first deployable rule bumps the revision.' );

		$store->update( $rule['id'], equivalent( array( 'couch', 'sofa' ) ) );
		assert_same( 1, $store->get_state()['revision'], 'Reordering terms is not a payload change.' );

		$store->update( $rule['id'], equivalent( array( 'sofa', 'couch', 'settee' ) ) );
		assert_same( 2, $store->get_state()['revision'], 'Adding a term is a payload change.' );
	};

	$tests['changing_a_target_bumps_the_revision'] = static function (): void {
		$store = store();
		$rule  = $store->insert( directional( array( 'iphone' ), array( 'apple' ) ) );
		$before = $store->get_state()['revision'];

		$store->update( $rule['id'], directional( array( 'iphone' ), array( 'apple', 'smartphone' ) ) );

		assert_same(
			$before + 1,
			$store->get_state()['revision'],
			'The target is not part of merge_key, so it has to be fingerprinted separately.'
		);
	};

	$tests['editing_a_rejected_rule_does_not_bump_the_revision'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'sofa', 'couch' ) ) );
		$rejected = $store->insert( equivalent( array( 'kettle', 'boiler' ), array( 'status' => 'rejected' ) ) );
		$before   = $store->get_state()['revision'];

		$store->update( $rejected['id'], equivalent( array( 'kettle', 'water boiler' ), array( 'status' => 'rejected' ) ) );

		assert_same( $before, $store->get_state()['revision'], 'A rule Elasticsearch never sees is not a payload change.' );
	};

	$tests['deploy_state_transitions'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'sofa', 'couch' ) ) );

		assert_same( 'pending', $store->get_deploy_state()['state'], 'An undeployed change is pending.' );

		$store->mark_deployed( $store->get_state()['revision'] );
		assert_same( 'live', $store->get_deploy_state()['state'], 'After deploy the set is live.' );

		$store->mark_deploy_failed( 'Elasticsearch said no' );
		assert_same( 'error', $store->get_deploy_state()['state'], 'A failure surfaces as an error.' );
	};

	$tests['mark_deployed_cannot_run_ahead'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'sofa', 'couch' ) ) );

		$state = $store->mark_deployed( 99 );

		assert_same( $state['revision'], $state['deployed_revision'], 'A stale in-flight revision must not mark the set newer than it is.' );
	};

	/* ------------------------------------------------------------------- deploy body */

	$tests['synonyms_set_contains_only_active_rules'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'sofa', 'couch' ) ) );
		$store->insert( equivalent( array( 'a', 'b' ), array( 'status' => 'pending' ) ) );
		$disabled = $store->insert( equivalent( array( 'c', 'd' ) ) );
		$store->set_enabled( array( $disabled['id'] ), false );

		$body = $store->to_synonyms_set();

		assert_same( 1, count( $body['synonyms_set'] ), 'Pending and disabled rules must never reach Elasticsearch.' );
		assert_same( 'sofa, couch', $body['synonyms_set'][0]['synonyms'], 'The Solr line must render from the active rule.' );
	};

	$tests['directional_rules_render_with_the_arrow'] = static function (): void {
		$store = store();
		$store->insert( directional( array( 'iphone' ), array( 'apple', 'smartphone' ) ) );

		assert_same(
			'iphone => apple, smartphone',
			$store->to_synonyms_set()['synonyms_set'][0]['synonyms'],
			'Directional rules must use Solr arrow syntax.'
		);
	};

	/* ------------------------------------------------------------------- provenance */

	$tests['editing_a_cloud_rule_makes_it_local'] = static function (): void {
		$store = store();
		$rule  = $store->insert(
			equivalent( array( 'sofa', 'couch' ), array( 'origin' => 'cloud', 'cloud_id' => 'syn_8f21c' ) )
		);

		assert_same( 'cloud', $rule['origin'], 'The suggestion must keep its origin until touched.' );

		$edited = $store->update( $rule['id'], equivalent( array( 'sofa', 'couch', 'settee' ) ) );

		assert_same( 'local', $edited['origin'], 'A locally edited suggestion must not be overwritten by the next sync.' );
	};

	$tests['toggling_a_cloud_rule_keeps_its_origin'] = static function (): void {
		$store = store();
		$rule  = $store->insert(
			equivalent( array( 'sofa', 'couch' ), array( 'origin' => 'cloud', 'cloud_id' => 'syn_8f21c' ) )
		);

		$store->set_enabled( array( $rule['id'] ), false );

		assert_same( 'cloud', $store->get( $rule['id'] )['origin'], 'Disabling is not editing.' );
	};

	/* ------------------------------------------------------------------- bulk import */

	$tests['replace_all_clears_the_previous_set'] = static function (): void {
		global $wpdb;

		$store = store();
		$store->insert( equivalent( array( 'tv', 'telly' ) ) );

		$written = $store->replace_all( array( equivalent( array( 'sofa', 'couch' ) ) ) );

		assert_same( 1, $written, 'One rule must be written.' );
		assert_same( 1, $store->count(), 'Only the imported rule may remain.' );

		$terms = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}xfacets_synonym_terms" );
		assert_same( 2, $terms, 'The term index must be rebuilt, not appended to.' );
	};

	$tests['insert_many_skips_duplicates_without_aborting'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'sofa', 'couch' ) ) );

		$written = $store->insert_many(
			array(
				equivalent( array( 'couch', 'sofa' ) ),
				equivalent( array( 'tv', 'telly' ) ),
			)
		);

		assert_same( 1, $written, 'The duplicate must be skipped and the new rule written.' );
		assert_same( 2, $store->count(), 'A duplicate row in a file must not abort the import.' );
	};

	$tests['languages_isolate_identity_crud_overlap_and_revision'] = static function (): void {
		$GLOBALS['xfacets_test_options'] = array();
		$GLOBALS['wpdb'] = new WPDB_SQLite_Stub();
		$GLOBALS['wpdb']->install_schema();
		$en = new XFacets_Synonym_Datastore( 'en' );
		$de = new XFacets_Synonym_Datastore( 'de' );
		$enRule = $en->insert( equivalent( array( 'war', 'conflict' ) ) );
		$deRule = $de->insert( equivalent( array( 'war', 'gewesen' ) ) );

		assert_same( 1, $en->count(), 'English reads leaked another language.' );
		assert_same( 1, $de->count(), 'German reads leaked another language.' );
		assert_same( array(), $en->find_overlaps(), 'A cross-language shared term became an overlap.' );
		assert_same( 0, $en->delete( array( $deRule['id'] ) ), 'English deletion reached a German rule.' );
		assert_same( 1, $de->count(), 'German rule was removed by another language.' );
		assert_same( 1, $en->get_state()['revision'], 'English revision was not isolated.' );
		assert_same( 1, $de->get_state()['revision'], 'German revision was not isolated.' );
		assert_same( 'en', $enRule['language'], 'Hydrated English rule lost its language.' );
	};

	$tests['retired_or_malformed_state_refuses_every_mutation_without_SQL_or_rewrite'] = static function (): void {
		$store = store();
		$row = $store->insert( equivalent( array( 'sofa', 'couch' ) ) );
		$pdo = ( new \ReflectionProperty( $GLOBALS['wpdb'], 'pdo' ) )->getValue( $GLOBALS['wpdb'] );
		$changes = $pdo->query( 'SELECT total_changes()' )->fetchColumn();
		foreach ( array(
			array( 'revision' => 9, 'deployed_revision' => 8, 'opaque' => 'keep' ),
			'not an array',
			array( 'schema_version' => 1, 'languages' => array( 'en' => array( 'revision' => 9 ) ) ),
			array( 'schema_version' => 2, 'languages' => array( 'en' => 'corrupt' ) ),
			array( 'schema_version' => 2, 'languages' => array( 'en' => array( 'revision' => 'invalid', 'deployed_revision' => 0 ) ) ),
			array( 'schema_version' => 2, 'languages' => array( 'en' => array( 'revision' => 1, 'deployed_revision' => 2 ) ) ),
		) as $stored ) {
			$GLOBALS['xfacets_test_options'][ XFacets_Synonym_Datastore::STATE_OPTION ] = $stored;
			$before = serialize( $GLOBALS['xfacets_test_options'] );
			assert_error( $store->get_state(), 'xfacets_synonyms_invalid_state', 'Invalid state became a current revision.' );
			$projection = $store->get_deploy_state();
			assert_same( 'error', $projection['state'], 'Invalid state appeared live.' );
			assert_same( null, $projection['revision'], 'Invalid state invented a revision.' );
			foreach ( array(
				static fn() => $store->insert( equivalent( array( 'new', 'fresh' ) ) ),
				static fn() => $store->update( $row['id'], equivalent( array( 'changed', 'rule' ) ) ),
				static fn() => $store->delete( array( $row['id'] ) ),
				static fn() => $store->set_enabled( array( $row['id'] ), false ),
				static fn() => $store->replace_all( array() ),
				static fn() => $store->insert_many( array() ),
				static fn() => $store->touch_revision(),
				static fn() => $store->mark_deployed( 9 ),
				static fn() => $store->mark_deploy_failed( 'test failure' ),
			) as $operation ) {
				assert_error( $operation(), 'xfacets_synonyms_invalid_state', 'A mutation silently accepted invalid state.' );
				assert_same( $before, serialize( $GLOBALS['xfacets_test_options'] ), 'Refusal rewrote the state.' );
				assert_same( $changes, $pdo->query( 'SELECT total_changes()' )->fetchColumn(), 'Refusal changed SQL rows.' );
			}
		}
	};

	$tests['empty_or_missing_language_is_current_zero_without_inheriting_sibling_revisions'] = static function (): void {
		$store = store();
		assert_same( 0, $store->get_state()['revision'], 'A clean language is not empty.' );
		$GLOBALS['xfacets_test_options'][ XFacets_Synonym_Datastore::STATE_OPTION ] = array( 'schema_version' => 2, 'languages' => array( 'en' => array() ) );
		$empty = serialize( $GLOBALS['xfacets_test_options'] );
		assert_same( 0, $store->get_state()['revision'], 'The legitimate retained Max empty language was refused.' );
		assert_same( $empty, serialize( $GLOBALS['xfacets_test_options'] ), 'Reading the empty language rewrote it.' );
		$sibling = array( 'revision' => 9, 'deployed_revision' => 8, 'deploy_error' => 'keep', 'opaque' => array( true, 3 ) );
		$GLOBALS['xfacets_test_options'][ XFacets_Synonym_Datastore::STATE_OPTION ] = array( 'schema_version' => 2, 'languages' => array( 'de' => $sibling ) );
		$before = serialize( $GLOBALS['xfacets_test_options'] );
		assert_same( 0, $store->get_state()['revision'], 'English inherited German state.' );
		assert_same( $before, serialize( $GLOBALS['xfacets_test_options'] ), 'Read created missing language state.' );
		$store->mark_deploy_failed( 'English error' );
		assert_same( $sibling, $GLOBALS['xfacets_test_options'][ XFacets_Synonym_Datastore::STATE_OPTION ]['languages']['de'], 'A sibling was rewritten.' );
	};

	$tests['retired_state_deploy_refuses_before_transport_resolution_and_keeps_raw_state'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'sofa', 'couch' ) ) );
		$GLOBALS['xfacets_test_options'][ XFacets_Synonym_Datastore::STATE_OPTION ] = array( 'revision' => 9, 'deployed_revision' => 8 );
		$before = serialize( $GLOBALS['xfacets_test_options'] );
		$GLOBALS['xfacets_test_transport_resolution'] = 0;
		assert_error( ( new \XFacets_Synonym_Deployer( $store ) )->deploy(), 'xfacets_synonyms_invalid_state', 'Retired state was deployed.' );
		assert_same( 0, $GLOBALS['xfacets_test_transport_resolution'], 'Refusal resolved a transport.' );
		assert_same( $before, serialize( $GLOBALS['xfacets_test_options'] ), 'Refusal marked or rewrote retired state.' );
	};

	$tests['state_save_failure_is_typed_and_does_not_claim_deployment'] = static function (): void {
		$store = store();
		$store->insert( equivalent( array( 'sofa', 'couch' ) ) );
		$before = serialize( $GLOBALS['xfacets_test_options'] );
		$GLOBALS['xfacets_test_state_write_failure'] = true;
		try {
			assert_error( $store->mark_deployed( 1 ), 'xfacets_synonyms_state_save_failed', 'Failed write claimed deployment.' );
			assert_same( $before, serialize( $GLOBALS['xfacets_test_options'] ), 'Failed write changed the stored revision.' );
		} finally { $GLOBALS['xfacets_test_state_write_failure'] = false; }
	};

	/* ----------------------------------------------- frozen legacy set-name hook */

	function reset_set_name_filter( ?callable $filter = null ): void {
		$GLOBALS['xfacets_test_set_name_filter'] = $filter;
		$GLOBALS['xfacets_test_set_name_calls']  = array();
	}

	$tests['set_name_defaults_to_the_global_set_through_its_hook'] = static function (): void {
		reset_set_name_filter();

		assert_same( 'xfacets-global', XFacets_Synonym_Datastore::get_set_name(), 'The unfiltered set name must stay xfacets-global.' );
		assert_same(
			array( array( 'xfacets-global', array() ) ),
			$GLOBALS['xfacets_test_set_name_calls'],
			'The default must pass once through xfacets_synonyms_set_name, with no further arguments.'
		);
	};

	$tests['set_name_hook_overrides_and_is_cast_to_string'] = static function (): void {
		reset_set_name_filter( static fn( $name ) => 'site-a-synonyms' );
		assert_same( 'site-a-synonyms', XFacets_Synonym_Datastore::get_set_name(), 'A filtered set name must be returned.' );

		reset_set_name_filter( static fn( $name ) => 42 );
		assert_same( '42', XFacets_Synonym_Datastore::get_set_name(), 'A non-string filter result must be cast to a string.' );

		reset_set_name_filter();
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

	echo "\n" . ( $failures > 0 ? "{$failures} failing\n" : "all datastore tests passed\n" );

	exit( $failures > 0 ? 1 : 0 );
}
