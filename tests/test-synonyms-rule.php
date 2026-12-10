<?php
/**
 * Validation and normalisation. No storage, so these are real tests rather than stub theatre.
 *
 * Run with: php tests/test-synonyms-rule.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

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

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}
}

namespace XFacets\Tests\Rule {

	use RuntimeException;
	use WP_Error;
	use XFacets\Models\XFacets_Synonym_Rule;

	require_once dirname( __DIR__ ) . '/includes/models/class-xfacets-synonym-rule.php';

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

	function equivalent( array $terms, array $extra = array() ): array {
		return array_merge( array( 'type' => 'equivalent', 'terms' => $terms, 'target' => array() ), $extra );
	}

	function directional( array $terms, array $target ): array {
		return array( 'type' => 'directional', 'terms' => $terms, 'target' => $target );
	}

	$tests = array();

	$tests['equivalent_requires_two_terms'] = static function (): void {
		assert_error(
			XFacets_Synonym_Rule::canonicalize( equivalent( array( 'sofa' ) ) ),
			'incomplete_equivalent_synonym',
			'A single-term equivalent rule expands nothing.'
		);
	};

	$tests['directional_requires_both_sides'] = static function (): void {
		assert_error(
			XFacets_Synonym_Rule::canonicalize( directional( array( 'iphone' ), array() ) ),
			'incomplete_directional_synonym',
			'A directional rule without a target is incomplete.'
		);
	};

	$tests['directional_rejects_overlapping_sides'] = static function (): void {
		assert_error(
			XFacets_Synonym_Rule::canonicalize( directional( array( 'apple' ), array( 'apple', 'phone' ) ) ),
			'circular_directional_synonym',
			'A term on both sides is a typo, not a rule.'
		);
	};

	$tests['unknown_type_is_rejected'] = static function (): void {
		assert_error(
			XFacets_Synonym_Rule::canonicalize( array( 'type' => 'magic', 'terms' => array( 'a', 'b' ) ) ),
			'invalid_synonym_type',
			'Only equivalent and directional are valid.'
		);
	};

	$tests['solr_syntax_in_a_term_is_rejected'] = static function (): void {
		foreach ( array( 'so=fa', 'so>fa' ) as $bad ) {
			assert_error(
				XFacets_Synonym_Rule::canonicalize( equivalent( array( $bad, 'couch' ) ) ),
				'invalid_synonym_term',
				'A term containing Solr syntax must be rejected: ' . $bad
			);
		}
	};

	$tests['commas_and_newlines_always_split'] = static function (): void {
		$rule = XFacets_Synonym_Rule::canonicalize( equivalent( array( "sofa, couch\nsettee" ) ) );

		assert_same(
			array( 'sofa', 'couch', 'settee' ),
			$rule['terms'],
			'One textarea and one CSV cell mean the same thing: separators, not content.'
		);
	};

	$tests['terms_are_normalized_and_deduplicated'] = static function (): void {
		$rule = XFacets_Synonym_Rule::canonicalize( equivalent( array( '  SOFA  ', "Corner\tSofa", 'sofa' ) ) );

		assert_same(
			array( 'sofa', 'corner sofa' ),
			$rule['terms'],
			'Terms must be trimmed, lowercased, whitespace-collapsed and de-duplicated.'
		);
	};

	$tests['long_term_is_rejected'] = static function (): void {
		assert_error(
			XFacets_Synonym_Rule::canonicalize( equivalent( array( str_repeat( 'a', 65 ), 'couch' ) ) ),
			'synonym_term_too_long',
			'A term past the limit must be rejected.'
		);
	};

	$tests['too_many_terms_is_rejected'] = static function (): void {
		$terms = array();
		for ( $i = 0; $i <= XFacets_Synonym_Rule::MAX_TERMS_PER_RULE; $i++ ) {
			$terms[] = "term{$i}";
		}

		assert_error(
			XFacets_Synonym_Rule::canonicalize( equivalent( $terms ) ),
			'too_many_synonym_terms',
			'A rule past the term ceiling must be rejected.'
		);
	};

	$tests['merge_key_ignores_term_order'] = static function (): void {
		assert_same(
			XFacets_Synonym_Rule::merge_key( 'equivalent', array( 'sofa', 'couch' ) ),
			XFacets_Synonym_Rule::merge_key( 'equivalent', array( 'couch', 'sofa' ) ),
			'Term order is meaningless to Elasticsearch, so it must not change identity.'
		);
	};

	$tests['merge_key_separates_types'] = static function (): void {
		if (
			XFacets_Synonym_Rule::merge_key( 'equivalent', array( 'sofa' ) )
			=== XFacets_Synonym_Rule::merge_key( 'directional', array( 'sofa' ) )
		) {
			fail( 'The same terms in a different rule type must be a different rule.' );
		}
	};

	$tests['solr_rendering'] = static function (): void {
		assert_same(
			'sofa, couch, settee',
			XFacets_Synonym_Rule::to_solr( array( 'type' => 'equivalent', 'terms' => array( 'sofa', 'couch', 'settee' ), 'target' => array() ) ),
			'An equivalent rule renders as a plain comma list.'
		);

		assert_same(
			'iphone => apple, smartphone',
			XFacets_Synonym_Rule::to_solr( array( 'type' => 'directional', 'terms' => array( 'iphone' ), 'target' => array( 'apple', 'smartphone' ) ) ),
			'A directional rule renders with the Solr arrow.'
		);
	};

	$tests['unknown_status_and_origin_fall_back_safely'] = static function (): void {
		$rule = XFacets_Synonym_Rule::canonicalize(
			equivalent( array( 'a', 'b' ), array( 'status' => 'whatever', 'origin' => 'elsewhere' ) )
		);

		assert_same( 'active', $rule['status'], 'An unrecognised status must not smuggle a rule past the filters.' );
		assert_same( 'local', $rule['origin'], 'An unrecognised origin must not claim to be a cloud suggestion.' );
	};

	$tests['cloud_id_is_sanitised'] = static function (): void {
		$rule = XFacets_Synonym_Rule::canonicalize(
			equivalent( array( 'a', 'b' ), array( 'cloud_id' => "SYN/../8f21c'; DROP" ) )
		);

		// Slashes, quotes, semicolons and spaces are all stripped: a cloud id is an opaque
		// handle, so there is no reason to preserve anything but `[a-z0-9_-]`.
		assert_same( 'syn8f21cdrop', $rule['cloud_id'], 'Only safe characters may survive.' );
	};

	$tests['timestamps_are_normalised_or_dropped'] = static function (): void {
		$rule = XFacets_Synonym_Rule::canonicalize(
			equivalent( array( 'a', 'b' ), array( 'suggested_at' => '2026-08-04T09:12:00Z', 'decided_at' => 'not a date' ) )
		);

		assert_same( '2026-08-04 09:12:00', $rule['suggested_at'], 'A valid timestamp becomes MySQL DATETIME.' );
		assert_same( '', $rule['decided_at'], 'An unparseable timestamp is dropped, not stored.' );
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
