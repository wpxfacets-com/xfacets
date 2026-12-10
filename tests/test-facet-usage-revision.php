<?php
/** V00–V11: the form revision and available facet set against the shared XFT-140 fixtures. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }

require_once dirname( __DIR__ ) . '/includes/facet-usage/class-xfacets-facet-usage-revision.php';
require_once __DIR__ . '/lib/assertions.php';

const XFACETS_USAGE_FIXTURES_SHA256 = '238992a459f09260fd61067ea4f2c847319b1a6366b697b7c63d3713a7842966';

function xfacets_usage_fixtures(): array {
	$raw = (string) file_get_contents( __DIR__ . '/fixtures/facet-usage-v1.json' );
	if ( XFACETS_USAGE_FIXTURES_SHA256 !== hash( 'sha256', $raw ) ) {
		throw new RuntimeException( 'The facet-usage fixtures differ from the XFT-140 source of truth.' );
	}

	return json_decode( $raw, true, 64, JSON_THROW_ON_ERROR );
}

function xfacets_usage_form( int $id = 84 ): array {
	return xfacets_usage_fixtures()['site']['forms'][ (string) $id ]['facets'];
}

/** PHP equivalents of the fixture's JavaScript mutations, keyed by case number. */
function xfacets_usage_mutations(): array {
	$set = static fn( int $id, array $changes ) => static fn( array $f ) => array_map( static fn( $x ) => $id === $x['id'] ? array_replace( $x, $changes ) : $x, $f );

	return array(
		'V01' => static fn( array $f ) => array_map( static fn( $x, $i ) => array_replace( $x, array( 'order' => 1000 - $i ) ), $f, array_keys( $f ) ),
		'V02' => static fn( array $f ) => $set( 171, array( 'order' => 3 ) )( $set( 111, array( 'order' => 6 ) )( $f ) ),
		'V03' => static fn( array $f ) => array_reverse( $f ),
		'V04' => $set( 111, array( 'slug' => 'marke', 'title' => 'Marke' ) ),
		'V05' => $set( 111, array( 'show_when' => 'hidden' ) ),
		'V06' => $set( 111, array( 'display_type' => 'radio' ) ),
		'V07' => $set( 171, array( 'source_value' => 'pa_colour' ) ),
		'V08' => $set( 168, array( 'show_when' => 'search_only' ) ),
		'V09' => static fn( array $f ) => array_merge( $f, array( array( 'id' => 195, 'slug' => 'material', 'type' => 'refinement_list', 'display_type' => 'checkbox', 'source' => 'product_attribute', 'source_value' => 'pa_material', 'show_when' => 'always', 'order' => 10 ) ) ),
		'V10' => static fn( array $f ) => array_values( array_filter( $f, static fn( $x ) => 194 !== $x['id'] ) ),
		'V11' => $set( 181, array( 'show_when' => 'hidden' ) ),
	);
}

$tests = array();

$tests['v00_golden_revision_of_form_84'] = static function (): void {
	$golden = xfacets_usage_fixtures()['revision']['golden_84'];

	xfacets_same( '8fb9d8f3f7ec4dc8', $golden, 'The pinned golden revision moved.' );
	xfacets_same( $golden, XFacets_Facet_Usage_Revision::revision( xfacets_usage_form() ), 'PHP diverges from the reference revision.' );
};

$tests['v01_v11_every_fixture_case_matches'] = static function (): void {
	$cases     = xfacets_usage_fixtures()['revision']['cases'];
	$mutations = xfacets_usage_mutations();
	$golden    = XFacets_Facet_Usage_Revision::revision( xfacets_usage_form() );

	xfacets_same( array_keys( $mutations ), array_map( static fn( $case ) => substr( $case['id'], 0, 3 ), $cases ), 'Every fixture case needs exactly one PHP mutation.' );
	foreach ( $cases as $case ) {
		$revision = XFacets_Facet_Usage_Revision::revision( $mutations[ substr( $case['id'], 0, 3 ) ]( xfacets_usage_form() ) );
		xfacets_true( 1 === preg_match( '/^[a-f0-9]{16}$/D', $revision ), $case['id'] . ': the revision is not 16 hex characters.' );
		if ( 'same' === $case['expect'] ) {
			xfacets_same( $golden, $revision, $case['id'] );
		} else {
			xfacets_not_same( $golden, $revision, $case['id'] );
		}
	}
};

$tests['available_facets_exclude_category_search_and_non_always'] = static function (): void {
	xfacets_same( array( 111, 167, 169, 170, 171, 172, 193, 194 ), XFacets_Facet_Usage_Revision::available_facet_ids( xfacets_usage_form() ), 'Wrong available set for form 84.' );
	xfacets_same(
		XFacets_Facet_Usage_Revision::available_facet_ids( xfacets_usage_form() ),
		XFacets_Facet_Usage_Revision::available_facet_ids( array_reverse( xfacets_usage_form() ) ),
		'The available set must be ascending whatever the input order.'
	);
	xfacets_false( in_array( 111, XFacets_Facet_Usage_Revision::available_facet_ids( xfacets_usage_mutations()['V05']( xfacets_usage_form() ) ), true ), 'A hidden facet is still available.' );
		$category_always = array_map( static fn( $x ) => 181 === $x['id'] ? array_replace( $x, array( 'show_when' => 'always' ) ) : $x, xfacets_usage_form() );
	$search_always   = xfacets_usage_form();
	xfacets_false( in_array( 168, XFacets_Facet_Usage_Revision::available_facet_ids( $search_always ), true ), 'A Search facet became available.' );
	xfacets_false( in_array( 181, XFacets_Facet_Usage_Revision::available_facet_ids( $category_always ), true ), 'An always-visible category facet must still be excluded.' );
};

$tests['rows_from_form_normalizes_saved_facets'] = static function (): void {
	$facet = new class() {
		public function get_id() { return '111'; }
		public function get_type() { return 'refinement_list'; }
		public function get_display_type() { return 'checkbox'; }
		public function get_source() { return 'taxonomy'; }
		public function get_source_value() { return 'product_brand'; }
		public function get_show_when() { return 'always'; }
		public function get_order() { return '3'; }
		public function get_context_source_facet() { return 0; }
	};
	$form = new class( $facet ) {
		public function __construct( private $facet ) {}
		public function get_facets() { return array( $this->facet ); }
	};

	xfacets_same(
		array( array( 'id' => 111, 'type' => 'refinement_list', 'display_type' => 'checkbox', 'source' => 'taxonomy', 'source_value' => 'product_brand', 'show_when' => 'always', 'order' => 3, 'context_source_facet' => 0 ) ),
		XFacets_Facet_Usage_Revision::rows_from_form( $form ),
		'Saved facets are not normalized.'
	);
};

/** XFT-213 AC11: contextual-children facets in measurement and the revision. */
$tests['xft213_golden_revisions_of_legacy_forms_are_unchanged'] = static function (): void {
	// Literal revisions computed from tests/fixtures/facet-usage-v1.json before XFT-213 phase D.
	$golden = array( '84' => '8fb9d8f3f7ec4dc8', '85' => '4a6bbfe1a998ab2e', '86' => 'bd66961d2db8037a' );
	foreach ( $golden as $form => $revision ) {
		$rows = xfacets_usage_fixtures()['site']['forms'][ $form ]['facets'];
		xfacets_same( $revision, XFacets_Facet_Usage_Revision::revision( $rows ), "Form {$form}: a legacy revision moved." );
		// A saved legacy form reads context_source_facet = 0 for every facet: still byte-identical.
		$saved = array_map( static fn( array $x ) => $x + array( 'context_source_facet' => 0 ), $rows );
		xfacets_same( $revision, XFacets_Facet_Usage_Revision::revision( $saved ), "Form {$form}: an unlinked saved form changed its revision." );
	}
};

$tests['xft213_contextual_facet_on_a_custom_taxonomy_is_not_measured_and_moves_the_revision'] = static function (): void {
	$custom = array( 'id' => 230, 'slug' => 'range-children', 'type' => 'refinement_list', 'display_type' => 'checkbox', 'source' => 'taxonomy', 'source_value' => 'product_range', 'show_when' => 'always', 'order' => 11, 'context_source_facet' => 0 );
	$pin    = array_replace( $custom, array( 'id' => 229, 'slug' => 'range', 'show_when' => 'hidden', 'order' => 12 ) );
	$plain  = array_merge( xfacets_usage_form(), array( $pin, $custom ) );
	$linked = array_merge( xfacets_usage_form(), array( $pin, array_replace( $custom, array( 'context_source_facet' => 229 ) ) ) );

	xfacets_true( in_array( 230, XFacets_Facet_Usage_Revision::available_facet_ids( $plain ), true ), 'An unlinked custom-taxonomy facet must stay measurable.' );
	xfacets_false( in_array( 230, XFacets_Facet_Usage_Revision::available_facet_ids( $linked ), true ), 'A contextual custom-taxonomy facet is still measured.' );
	xfacets_same( array( 111, 167, 169, 170, 171, 172, 193, 194 ), XFacets_Facet_Usage_Revision::available_facet_ids( $linked ), 'Linking changed the rest of the available set.' );
	xfacets_not_same( XFacets_Facet_Usage_Revision::revision( $plain ), XFacets_Facet_Usage_Revision::revision( $linked ), 'Linking did not change the revision.' );
	// Unlinking restores the original revision exactly; relinking to another source is the same role.
	$unlinked = array_map( static fn( array $x ) => 230 === $x['id'] ? array_replace( $x, array( 'context_source_facet' => 0 ) ) : $x, $linked );
	xfacets_same( XFacets_Facet_Usage_Revision::revision( $plain ), XFacets_Facet_Usage_Revision::revision( $unlinked ), 'Unlinking did not restore the revision.' );
	$relinked = array_map( static fn( array $x ) => 230 === $x['id'] ? array_replace( $x, array( 'context_source_facet' => 181 ) ) : $x, $linked );
	xfacets_same( XFacets_Facet_Usage_Revision::revision( $linked ), XFacets_Facet_Usage_Revision::revision( $relinked ), 'The revision depends on the link target, not on eligibility.' );
};

$tests['xft213_contextual_product_cat_facet_is_not_measured'] = static function (): void {
	$child = array( 'id' => 231, 'slug' => 'subcat', 'type' => 'refinement_list', 'display_type' => 'checkbox', 'source' => 'taxonomy', 'source_value' => 'product_cat', 'show_when' => 'always', 'order' => 1, 'context_source_facet' => 181 );
	$form  = array_merge( xfacets_usage_form(), array( $child ) );

	xfacets_false( in_array( 231, XFacets_Facet_Usage_Revision::available_facet_ids( $form ), true ), 'A contextual category facet is measured.' );
	$unlinked = array_merge( xfacets_usage_form(), array( array_replace( $child, array( 'context_source_facet' => 0 ) ) ) );
	xfacets_not_same( XFacets_Facet_Usage_Revision::revision( $unlinked ), XFacets_Facet_Usage_Revision::revision( $form ), 'Linking a category facet did not change the revision.' );
};

xfacets_run( $tests, 'Facet usage revision tests' );
