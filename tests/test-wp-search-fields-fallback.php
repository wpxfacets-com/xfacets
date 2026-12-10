<?php
/**
 * Focused tests for per-input search fields and matching modes in the WordPress SQL fallback.
 *
 * Run with: php tests/test-wp-search-fields-fallback.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	class WP_Error {}

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}

	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}

	function xfacets_mysql_search_by_words( $search_term, $table, $columns ) {
		return 'SEARCH[' . $table . '.' . implode( ',', $columns ) . ':' . $search_term . ']';
	}
}

namespace XFacets\Tests {

	use ReflectionMethod;
	use RuntimeException;
	use Throwable;

	require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-field-registry.php';
	require_once dirname( __DIR__ ) . '/includes/cacheserver/class-xfacets-wp-query.php';

	final class Fake_WPDB {
		public string $postmeta = 'wp_postmeta';
		public string $term_relationships = 'wp_term_relationships';
		public string $term_taxonomy = 'wp_term_taxonomy';
		public string $terms = 'wp_terms';

		public function prepare( $query, ...$args ) {
			foreach ( $args as $arg ) {
				$replacement = "'" . str_replace( "'", "''", (string) $arg ) . "'";
				$query       = preg_replace( '/%s/', $replacement, $query, 1 );
			}

			return $query;
		}

		public function esc_like( $text ) {
			return addcslashes( (string) $text, '_%\\' );
		}
	}

	final class Fake_Config_Repository {
		public array $bar_fields;

		public function __construct( array $bar_fields ) {
			$this->bar_fields = $bar_fields;
		}

		public function get_search_bar_fields(): array {
			return $this->bar_fields;
		}

		public function canonicalize_fields( $fields ) {
			return empty( $fields ) ? new \WP_Error() : $fields;
		}
	}

	/** Maps canonical rows to descriptors like the real registry, tagging their origin. */
	final class Fake_Descriptor_Registry {
		public function to_wp_descriptors( $fields ): array {
			$descriptors = array();
			foreach ( $fields as $field ) {
				$descriptors[] = array( 'type' => 'meta', 'key' => $field['source_value'], 'weight' => (float) $field['weight'], 'match' => $field['match'] );
			}

			return $descriptors;
		}
	}

	final class Fake_Search_Facet {
		private array $fields;

		public function __construct( array $fields ) {
			$this->fields = $fields;
		}

		public function get_search_fields(): array {
			return $this->fields;
		}
	}

	function assert_same( $expected, $actual, string $message ): void {
		if ( $expected !== $actual ) {
			throw new RuntimeException(
				$message . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true )
			);
		}
	}

	function assert_contains( string $needle, string $haystack, string $message ): void {
		if ( ! str_contains( $haystack, $needle ) ) {
			throw new RuntimeException( $message . "\nMissing: {$needle}\nActual: {$haystack}" );
		}
	}

	function assert_not_contains( string $needle, string $haystack, string $message ): void {
		if ( str_contains( $haystack, $needle ) ) {
			throw new RuntimeException( $message . "\nUnexpected: {$needle}\nActual: {$haystack}" );
		}
	}

	function clauses( \XFacets_WP_Query $query, string $term, array $descriptors, array &$from = array() ): array {
		$method = new ReflectionMethod( $query, 'build_search_clauses' );

		return $method->invokeArgs( $query, array( 'book_search', $term, $descriptors, &$from ) );
	}

	function row( string $key, string $match, float $weight = 1.0 ): array {
		return array( 'source' => 'meta_field', 'source_value' => $key, 'weight' => $weight, 'match' => $match );
	}

	function test_text_descriptors_build_post_meta_and_taxonomy_sql(): void {
		global $wpdb;
		$wpdb = new Fake_WPDB();

		$descriptors = array(
			array( 'type' => 'post_field', 'field' => 'post_excerpt', 'weight' => 2.0, 'match' => 'text' ),
			array( 'type' => 'meta', 'key' => 'author', 'weight' => 4.0, 'match' => 'text' ),
			array( 'type' => 'taxonomy', 'taxonomy' => 'product_cat', 'weight' => 3.0, 'match' => 'text' ),
		);
		$query   = new \XFacets_WP_Query( new Fake_Config_Repository( array() ), new Fake_Descriptor_Registry() );
		$from    = array();
		$clauses = clauses( $query, 'odyssey', $descriptors, $from );
		$joins   = implode( "\n", $from );
		$sql     = implode( ' OR ', $clauses );

		assert_same( 3, count( $clauses ), 'Post, meta, and taxonomy fields must each contribute a fallback search clause.' );
		assert_same( 4, count( $from ), 'One meta JOIN and three taxonomy JOINs are required.' );
		assert_contains( 'SEARCH[p.post_excerpt:odyssey]', $sql, 'Configured post_excerpt must participate in fallback search.' );
		assert_contains( '.meta_value:odyssey]', $sql, 'Configured meta values must participate in fallback search.' );
		assert_contains( '.name:odyssey]', $sql, 'Configured taxonomy names must participate in fallback search.' );
		assert_contains( "meta_key = 'author'", $joins, 'Meta JOIN must bind the configured key.' );
		assert_contains( "taxonomy = 'product_cat'", $joins, 'Taxonomy JOIN must bind the configured taxonomy.' );
	}

	function test_exact_and_prefix_compare_whole_values_case_insensitively(): void {
		global $wpdb;
		$wpdb = new Fake_WPDB();

		$query = new \XFacets_WP_Query( new Fake_Config_Repository( array() ), new Fake_Descriptor_Registry() );
		$sql   = implode(
			' OR ',
			clauses(
				$query,
				' 3-IMP-8C ',
				array(
					array( 'type' => 'meta', 'key' => '_sku', 'weight' => 6.0, 'match' => 'exact' ),
					array( 'type' => 'post_field', 'field' => 'post_title', 'weight' => 5.0, 'match' => 'prefix' ),
					array( 'type' => 'taxonomy', 'taxonomy' => 'product_tag', 'weight' => 1.0, 'match' => 'exact' ),
				)
			)
		);

		assert_contains( ".meta_value ) = LOWER( '3-IMP-8C' )", $sql, 'Exact meta compares the whole trimmed value with LOWER() on both sides.' );
		assert_contains( "LOWER( p.post_title ) LIKE LOWER( '3-IMP-8C%' )", $sql, 'Prefix compares the beginning of the whole value.' );
		assert_contains( ".name ) = LOWER( '3-IMP-8C' )", $sql, 'Exact taxonomy compares the whole term name.' );
		assert_not_contains( 'SEARCH[', $sql, 'Strict descriptors never fall back to word search.' );
	}

	function test_prefix_escapes_like_wildcards_and_keeps_punctuation(): void {
		global $wpdb;
		$wpdb = new Fake_WPDB();

		$query = new \XFacets_WP_Query( new Fake_Config_Repository( array() ), new Fake_Descriptor_Registry() );
		$sql   = implode( ' OR ', clauses( $query, '18.30_%', array( array( 'type' => 'meta', 'key' => '_sku', 'weight' => 1.0, 'match' => 'prefix' ) ) ) );

		assert_contains( "LIKE LOWER( '18.30\\_\\%%' )", $sql, 'User-supplied LIKE wildcards are literals; dots are kept.' );
	}

	function test_unknown_or_unusable_descriptors_match_nothing_instead_of_widening(): void {
		global $wpdb;
		$wpdb = new Fake_WPDB();

		$query = new \XFacets_WP_Query( new Fake_Config_Repository( array() ), new Fake_Descriptor_Registry() );
		assert_same( array( '0 = 1' ), clauses( $query, 'fk79', array( array( 'type' => 'meta', 'key' => '_sku', 'weight' => 1.0, 'match' => 'fuzzy' ) ) ), 'An unknown mode is skipped, never treated as Text.' );
		assert_same( array( '0 = 1' ), clauses( $query, '   ', array( array( 'type' => 'meta', 'key' => '_sku', 'weight' => 1.0, 'match' => 'exact' ) ) ), 'A blank strict term matches nothing.' );
		assert_same( array( '0 = 1' ), clauses( $query, 'fk79', array() ), 'An input without descriptors matches nothing.' );
	}

	function test_each_input_resolves_only_its_own_fields(): void {
		$bar   = array( row( 'bar_field', 'text' ) );
		$query = new \XFacets_WP_Query( new Fake_Config_Repository( $bar ), new Fake_Descriptor_Registry() );

		assert_same( array( 'bar_field' ), array_column( $query->get_search_descriptors(), 'key' ), 'The Search Bar resolves its own fields.' );
		assert_same(
			array( 'facet_sku' ),
			array_column( $query->get_search_descriptors( new Fake_Search_Facet( array( row( 'facet_sku', 'exact' ) ) ) ), 'key' ),
			'A Search facet resolves only its own fields.'
		);
		assert_same( array(), $query->get_search_descriptors( new Fake_Search_Facet( array() ) ), 'An unconfigured facet gets no fallback corpus.' );

		$empty_bar = new \XFacets_WP_Query( new Fake_Config_Repository( array() ), new Fake_Descriptor_Registry() );
		assert_same( array(), $empty_bar->get_search_descriptors(), 'An invalid Search Bar list gets no default Title/Excerpt/Content corpus.' );
	}

	$tests = array(
		'test_text_descriptors_build_post_meta_and_taxonomy_sql',
		'test_exact_and_prefix_compare_whole_values_case_insensitively',
		'test_prefix_escapes_like_wildcards_and_keeps_punctuation',
		'test_unknown_or_unusable_descriptors_match_nothing_instead_of_widening',
		'test_each_input_resolves_only_its_own_fields',
	);
	$failures = 0;

	foreach ( $tests as $test ) {
		try {
			call_user_func( __NAMESPACE__ . '\\' . $test );
			echo "PASS {$test}\n";
		} catch ( Throwable $error ) {
			++$failures;
			echo "FAIL {$test}: {$error->getMessage()}\n";
		}
	}

	exit( $failures > 0 ? 1 : 0 );
}
