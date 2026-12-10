<?php
/**
 * Guards how an index decides which analyzer chain it is built with.
 *
 * Nothing here is configurable by the store, so the resolver is the only thing standing between
 * `get_locale()` and a chain that gets frozen into the index for its whole life. Three properties
 * matter enough to pin:
 *
 * - unknown locales resolve to `neutral`, never to `en`. English stemming applied to Romanian or
 *   German text is the degradation this mechanism exists to remove, and it is what every
 *   non-English store gets today;
 * - an unsupported profile is an error, not a fallback. A silent downgrade turns a typo in a
 *   mu-plugin into a relevance change nobody can trace, and the profile name is written into the
 *   index settings, so an unvalidated value is unsafe as well as wrong;
 * - the resolution reason travels with the profile, because a forced profile and a derived one
 *   are indistinguishable in the index otherwise.
 *
 * Run with: php tests/test-analyzer-language.php
 */

namespace {

	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

	/* ------------------------------------------------------------- WP stand-ins */

	$GLOBALS['xfacets_test_locale']  = 'en_US';
	$GLOBALS['xfacets_test_filters'] = array();

	function get_locale() {
		return $GLOBALS['xfacets_test_locale'];
	}

	function __( $text, $domain = null ) { return $text; }

	function apply_filters( $hook, $value, ...$args ) {
		if ( ! isset( $GLOBALS['xfacets_test_filters'][ $hook ] ) ) {
			return $value;
		}

		return call_user_func_array( $GLOBALS['xfacets_test_filters'][ $hook ], array_merge( array( $value ), $args ) );
	}

	class WP_Error {
		public $code;
		public $message;

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}

		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
	}

	function is_wp_error( $thing ) { return $thing instanceof WP_Error; }

	require_once dirname( __DIR__ ) . '/includes/search/xfacets-search-bar-language.php';
	require_once dirname( __DIR__ ) . '/includes/search/xfacets-analyzer-language.php';

	/* ---------------------------------------------------------------- assertions */

	$failures = 0;

	$check = static function ( $condition, $message ) use ( &$failures ) {
		if ( $condition ) {
			echo "PASS {$message}\n";

			return;
		}

		++$failures;
		echo "FAIL {$message}\n";
	};

	$with = static function ( $locale, $filters = array() ) {
		$GLOBALS['xfacets_test_locale']  = $locale;
		$GLOBALS['xfacets_test_filters'] = $filters;

		return xfacets_resolve_analyzer();
	};

	/* ----------------------------------------------------- 1. locales map to profiles */

	$result = $with( 'en_US' );
	$check(
		! is_wp_error( $result ) && 'en' === $result['profile'] && 'derived' === $result['resolution'],
		'en_US resolves to the en profile'
	);
	$check( 'en_US' === $result['locale'], 'the resolved locale travels with the profile' );

	$result = $with( 'en_GB' );
	$check( 'en' === $result['profile'], 'regional English variants share one chain' );

	$result = $with( 'ro_RO' );
	$check( 'ro' === $result['profile'], 'ro_RO resolves to the ro profile' );

	/* ------------------------------------ 2. unknown locales get neutral, never English */

	foreach ( array( 'nl_NL', 'sv_SE', 'pt_BR', '' ) as $locale ) {
		$result = $with( $locale );
		$check(
			'neutral' === $result['profile'],
			sprintf( 'an unmapped locale (%s) falls back to neutral, not en', $locale ?: 'empty' )
		);
	}

	/* ----------------------------------- 3. de, admitted once its artifacts were verified */

	$check(
		in_array( 'de', xfacets_get_analyzer_profiles(), true ),
		'de is installable now that its node artifacts are provisioned'
	);

	foreach ( array( 'de_DE', 'de_AT', 'de_CH', 'de_DE_formal' ) as $locale ) {
		$result = $with( $locale );
		$check(
			! is_wp_error( $result ) && 'de' === $result['profile'],
			sprintf( '%s resolves to the de profile', $locale )
		);
	}

	// The profile list and the locale map have to gain a profile together. A map entry pointing
	// at a profile the build cannot install fails resolution outright, and a German site would
	// lose its index rather than fall back to something usable.
	foreach ( array( 'en_US', 'ro_RO', 'de_DE', 'nl_NL' ) as $locale ) {
		$GLOBALS['xfacets_test_locale'] = $locale;
		$mapped = xfacets_map_locale_to_analyzer_profile(
			xfacets_normalize_search_bar_language( $locale )
		);

		$check(
			xfacets_is_supported_analyzer_profile( $mapped ),
			sprintf( 'the locale map never points %s at an uninstallable profile', $locale )
		);
	}

	// Only profiles that read files off the node carry an artifacts version, and it is what the
	// write guard compares to decide whether an index predates a dictionary rebuild.
	$check(
		'de-v1' === xfacets_get_analyzer_artifacts_version( 'de' ),
		'the de profile declares the artifact version deployed to the nodes'
	);
	$check(
		'' === xfacets_get_analyzer_artifacts_version( 'ro' )
			&& '' === xfacets_get_analyzer_artifacts_version( 'neutral' ),
		'profiles built only from bundled filters declare no artifact version'
	);

	/* ------------------------------- 3b. versioned German chains mirror the gateway (XFT-238) */

	$v1_default = xfacets_get_analyzer_profile_chains( 'de' );
	$v1_named   = xfacets_get_analyzer_profile_chains( 'de', 'de-v1' );
	$check(
		$v1_default === $v1_named,
		'the default de chain is exactly the de-v1 chain'
	);
	$check(
		'analysis/de_words.txt' === $v1_default['filter']['de_decompound']['word_list_path']
			&& 'analysis/de_DR.xml' === $v1_default['filter']['de_decompound']['hyphenation_patterns_path']
			&& true === $v1_default['filter']['de_decompound']['only_longest_match']
			&& ! isset( $v1_default['filter']['de_compounds'] )
			&& array( 'ewp_word_delimiter', 'lowercase', 'german_normalization', 'de_decompound', 'asciifolding', 'de_stemmer' ) === $v1_default['index'],
		'de-v1 keeps its top-level paths and its single decompounder, byte for byte'
	);

	$v2 = xfacets_get_analyzer_profile_chains( 'de', 'de-v2' );
	$check(
		! is_wp_error( $v2 )
			&& array( 'ewp_word_delimiter', 'lowercase', 'german_normalization', 'de_protected_units', 'de_decompound_unprotected', 'de_compounds', 'asciifolding', 'de_stemmer' ) === $v2['index'],
		'de-v2 captures protected units, runs the atom pass only on unprotected tokens, then adds the compound pass'
	);
	$check(
		! is_wp_error( $v2 )
			&& array(
				'type'              => 'pattern_capture',
				'preserve_original' => true,
				'patterns'          => array( '^((?:.{4,}?)?)((?:handschuh)(?:es|en|e|s)?)((?:.{4,})?)$' ),
			) === $v2['filter']['de_protected_units']
			&& array(
				'type'   => 'condition',
				'filter' => array( 'de_decompound' ),
				'script' => array(
					'source' => "String t = token.getTerm().toString(); for (String x : ['handschuh']) { if (t.contains(x)) { return false; } } return true;",
				),
			) === $v2['filter']['de_decompound_unprotected'],
		'de-v2 protects exactly the Handschuh family, byte for byte as the gateway maps it'
	);
	$stems = xfacets_get_german_protected_stems();
	$check(
		array( 'handschuh' ) === $stems
			&& ! is_wp_error( $v2 )
			&& array( '^((?:.{4,}?)?)((?:' . implode( '|', $stems ) . ')(?:es|en|e|s)?)((?:.{4,})?)$' ) === $v2['filter']['de_protected_units']['patterns']
			&& false !== strpos( $v2['filter']['de_decompound_unprotected']['script']['source'], "['" . implode( "', '", $stems ) . "']" ),
		'the capture pattern and the atom-pass predicate come from the one protected-stem list'
	);
	$check(
		! is_wp_error( $v2 )
			&& 'analysis/de-v2/de_words.txt' === $v2['filter']['de_decompound']['word_list_path']
			&& 'analysis/de-v2/de_DR.xml' === $v2['filter']['de_decompound']['hyphenation_patterns_path']
			&& true === $v2['filter']['de_decompound']['only_longest_match']
			&& 'analysis/de-v2/de_compounds.txt' === $v2['filter']['de_compounds']['word_list_path']
			&& false === $v2['filter']['de_compounds']['only_longest_match']
			&& 4 === $v2['filter']['de_compounds']['min_subword_size'],
		'de-v2 reads only its own immutable directory and only the compound pass drops longest-match'
	);
	$check(
		! is_wp_error( $v2 ) && $v1_default['search'] === $v2['search'],
		'de-v2 leaves the search chain alone: queries are still not decompounded'
	);

	foreach ( array( array( 'de', 'de-v3' ), array( 'de', 'de-V2' ), array( 'en', 'de-v2' ), array( 'neutral', 'de-v1' ) ) as $case ) {
		$result = xfacets_get_analyzer_profile_chains( $case[0], $case[1] );
		$check(
			is_wp_error( $result ) && 'xfacets_unknown_analyzer_artifacts' === $result->get_error_code(),
			sprintf( 'an unmirrored version (%s for %s) is an error, not a fallback chain', $case[1], $case[0] )
		);
	}

	$check(
		array( 'de-v1', 'de-v2' ) === xfacets_get_analyzer_artifact_versions( 'de' )
			&& array( '' ) === xfacets_get_analyzer_artifact_versions( 'en' ),
		'the mirrored version list names both German versions and nothing for bundled-filter profiles'
	);
	// Nothing in the plugin switches an existing site to de-v2: the default stays the version every
	// provisioned node holds, and the gateway records what each generation was built with.
	$check(
		'de-v1' === xfacets_get_analyzer_artifacts_version( 'de' ),
		'the plugin default remains de-v1'
	);

	/* --------------------------------------- 4. the filter overrides, and is validated */

	$result = $with( 'en_US', array(
		'xfacets_analyzer_profile' => static function ( $profile, $locale ) { return 'ro'; },
	) );
	$check(
		'ro' === $result['profile'] && 'filtered' === $result['resolution'],
		'the filter overrides the derived profile and says so'
	);

	$result = $with( 'en_US', array(
		'xfacets_analyzer_profile' => static function ( $profile, $locale ) { return 'en'; },
	) );
	$check(
		'derived' === $result['resolution'],
		'a filter that returns the same profile is not reported as an override'
	);

	$result = $with( 'en_US', array(
		'xfacets_analyzer_profile' => static function ( $profile, $locale ) { return 'klingon'; },
	) );
	$check( is_wp_error( $result ), 'an unsupported profile from the filter is an error' );
	$check(
		'xfacets_unknown_analyzer_profile' === $result->get_error_code(),
		'the error carries a code the caller can branch on'
	);
	$check(
		false !== strpos( $result->get_error_message(), 'klingon' )
			&& false !== strpos( $result->get_error_message(), 'en_US' ),
		'the message names both the rejected profile and the locale'
	);

	$result = $with( 'en_US', array(
		'xfacets_analyzer_profile' => static function ( $profile, $locale ) { return array( 'de' ); },
	) );
	$check( is_wp_error( $result ), 'a non-string from the filter is an error, not a cast' );

	/* ------------------------------------------ 5. multilingual sites are forced neutral */

	$multilingual = array(
		'xfacets_site_serves_multiple_languages' => static function ( $value ) { return true; },
	);

	$result = $with( 'ro_RO', $multilingual );
	$check(
		'neutral' === $result['profile'] && 'multilingual_forced_neutral' === $result['resolution'],
		'a multilingual site is downgraded to neutral with the reason recorded'
	);
	$check(
		'ro_RO' === $result['locale'],
		'the forced profile still records the locale it came from'
	);

	// The filter runs after the downgrade precisely so a bilingual shop with a dominant language
	// can opt back in (for example, German catalogue metadata paired with English listings).
	$result = $with( 'ro_RO', array_merge( $multilingual, array(
		'xfacets_analyzer_profile' => static function ( $profile, $locale ) { return 'ro'; },
	) ) );
	$check(
		'ro' === $result['profile'] && 'filtered' === $result['resolution'],
		'the filter can override the multilingual downgrade'
	);

	/* ------------------------------------------------------- 6. supporting predicates */

	$check( xfacets_is_supported_analyzer_profile( 'neutral' ), 'neutral is supported' );
	$check( xfacets_is_supported_analyzer_profile( 'de' ), 'de is supported' );
	$check( ! xfacets_is_supported_analyzer_profile( 'nl' ), 'an unshipped language is not' );
	$check( ! xfacets_is_supported_analyzer_profile( null ), 'null is not a profile' );
	$check(
		'neutral' === xfacets_get_default_analyzer_profile(),
		'the default profile is neutral'
	);

	/* ---------------------------------------------------------------------- summary */

	echo "\n";
	if ( $failures > 0 ) {
		echo "{$failures} check(s) failed\n";
		exit( 1 );
	}

	echo "All checks passed\n";
}
