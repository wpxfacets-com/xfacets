<?php
/** Pure ranking and strict group input regression coverage. */
require_once __DIR__ . '/lib/assertions.php';
define( 'ABSPATH', __DIR__ );
function remove_accents( $text ) { return strtr( $text, array( 'é' => 'e' ) ); }
function __( $text, $domain = '' ) { return $text; }
class WP_Error {}
require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-taxonomy-provider.php';
require_once dirname( __DIR__ ) . '/includes/search/class-xfacets-search-taxonomy-groups.php';
$tests = array();
$tests['ranking_uses_exact_prefix_contains_then_name_identity_without_counts'] = static function () {
	$rows = array(
		array( 'term_id' => 9, 'label' => 'Other Alpha', 'count' => 500 ),
		array( 'term_id' => 3, 'label' => 'Alpha Zoo', 'count' => 10 ),
		array( 'term_id' => 2, 'label' => 'Alpha Beta', 'count' => 10 ),
		array( 'term_id' => 1, 'label' => 'ALPHA', 'count' => 1 ),
		array( 'term_id' => 4, 'label' => 'Alpha Beta', 'count' => 10 ),
		array( 'term_id' => 5, 'label' => 'Alpha More' ),
	);
	xfacets_same( array( 1, 2, 4, 5, 3, 9 ), array_column( XFacets_Search_Taxonomy_Provider::match_rows( $rows, 'alpha', 6 ), 'term_id' ), 'Deterministic ranking.' );
	xfacets_same( array( 1, 2 ), array_column( XFacets_Search_Taxonomy_Provider::match_rows( $rows, '', 2 ), 'term_id' ), 'Empty query orders by name and respects limit, ignoring any old count.' );
	xfacets_same( array( 'term_id', 'label' ), array_keys( XFacets_Search_Taxonomy_Provider::match_rows( $rows, 'alpha', 1 )[0] ), 'No count survives the ranked output.' );
	xfacets_same( array(), XFacets_Search_Taxonomy_Provider::match_rows( $rows, 'absent', 6 ), 'No unmatched rows.' );
	xfacets_same( 'cafe', XFacets_Search_Taxonomy_Provider::normalize_text( 'Café' ), 'Case/accent normalization.' );
};
$tests['invalid_groups_never_reach_wordpress_resolution'] = static function () {
	foreach ( array( null, 'groups', array_fill( 0, 7, array() ), array( 'key' => array() ), array( array( 'enabled' => 'true' ) ) ) as $groups ) {
		xfacets_true( XFacets_Search_Taxonomy_Groups::normalize( $groups ) instanceof WP_Error, 'Reject invalid type, cardinality and row shape.' );
	}
	xfacets_same( array(), XFacets_Search_Taxonomy_Groups::normalize( array() ), 'Existing configurations need no groups.' );
};
exit( xfacets_run( $tests, 'taxonomy groups' ) );
