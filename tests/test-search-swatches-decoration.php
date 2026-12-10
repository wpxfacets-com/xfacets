<?php
/**
 * XFT-188: storefront swatch decoration on both engines, first paint and REST.
 *
 * Runs the production facet model, refinement-list facet, bucket mappers, the
 * `XFacets_Page_Facets` hook and `XFacets_Swatch_Resolver` against Elasticsearch-shaped and
 * WordPress-fallback-shaped aggregation responses. `xfacets_map_facets_to_ui()` is the payload of
 * both the printed first paint (`initial_facets`) and the REST response, so asserting it covers
 * both; `xfacets_map_facets_to_app_state()` is the form's `data-state`.
 *
 * Proves: rows match by the exact term that labels them (shared Polylang slugs included) or the
 * exact meta value (literal 0 through PHP's int keys), never across fields or sources; labels,
 * counts, order and selections are byte-identical with the feature on or off except the added
 * `swatch`; unsupported or opted-out facets get nothing; pending/deleted/invalid images fall back;
 * no term query is added and attachments are primed once.
 *
 * Run with: php tests/test-search-swatches-decoration.php
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/swatches-wp.php';

// --- WooCommerce base classes and helpers the facet model needs ----------------------------------

class WC_Data {
	protected $id           = 0;
	protected $data         = array();
	protected $changes      = array();
	protected $object_read  = false;
	protected $default_data = array();
	protected $data_store;

	public function __construct( $read = 0 ) {
		$this->default_data = $this->data;
	}

	public function get_id() {
		return $this->id;
	}

	public function set_id( $id ) {
		$this->id = (int) $id;
	}

	public function set_object_read( $read = true ) {
		$this->object_read = (bool) $read;
	}

	protected function set_prop( $prop, $value ) {
		if ( array_key_exists( $prop, $this->data ) ) {
			$this->data[ $prop ] = $value;
		}
	}

	protected function get_prop( $prop, $context = 'view' ) {
		return $this->data[ $prop ] ?? null;
	}
}

class WC_Data_Store_WP {}

interface WC_Object_Data_Store_Interface {}

function xfacets_get_facet_prefix() {
	return 'f_';
}

function xfacets_sanitize_show_when( $value ) {
	return $value;
}

function get_query_var( $name ) {
	return '';
}

$root = dirname( __DIR__ );
require_once $root . '/includes/enums/class-xfacets-abstract-splenum.php';
require_once $root . '/includes/enums/class-xfacets-enum-facet-type.php';
require_once $root . '/includes/enums/class-xfacets-enum-facet-display-type.php';
require_once $root . '/includes/enums/class-xfacets-enum-facet-source.php';
require_once $root . '/includes/enums/class-xfacets-enum-facet-source-value.php';
require_once $root . '/includes/datastores/class-xfacets-facet-datastore.php';
require_once $root . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';
require_once $root . '/includes/models/facets/class-xfacets-facet.php';
require_once $root . '/includes/models/facets/class-xfacets-refinement-list-facet.php';
require_once $root . '/includes/mappings/xfacets-map-functions.php';
require_once $root . '/includes/models/class-xfacets-page-facets.php';

use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;
use XFacets\Models\Facets\XFacets_Refinement_List_Facet;
use XFacets\Models\XFacets_Page_Facets;

// --- Fixture ---------------------------------------------------------------------------------

function xfs_facet( $slug, $source, $field, array $extra = array() ) {
	$facet = new XFacets_Refinement_List_Facet();
	$facet->set_slug( $slug );
	$facet->set_title( ucfirst( $slug ) );
	$facet->set_type( 'refinement_list' );
	$facet->set_display_type( $extra['display_type'] ?? 'checkbox' );
	$facet->set_source( $source );
	$facet->set_source_value( $field );
	$facet->set_form_id( 7 );
	$facet->set_use_swatches( $extra['use_swatches'] ?? true );
	$facet->selected_values          = $extra['selected'] ?? array();
	$facet->selected_values_excluded = $extra['excluded'] ?? array();

	return $facet;
}

/** An aggregation response: `$engine` 'es' adds the per-facet aggregation of selected facets. */
function xfs_response( array $buckets, $engine, array $facets ) {
	$res = new XFacets_Cache_Server_Res();
	foreach ( $buckets as $slug => $rows ) {
		$list = array();
		foreach ( $rows as $key => $count ) {
			$list[] = 'es' === $engine
				? array( 'key' => (string) $key, 'doc_count' => $count )
				// The fallback reads keys and counts from $wpdb as strings.
				: array( 'key' => (string) $key, 'doc_count' => (string) $count );
		}
		$res->aggregations['not_filtered'][ $slug ]['buckets'] = $list;
		if ( 'es' === $engine && ( $facets[ $slug ]->selected_values || $facets[ $slug ]->selected_values_excluded ) ) {
			$res->aggregations[ $slug ][ $slug ] = array( 'doc_count_error_upper_bound' => 0, 'buckets' => $list );
		}
	}

	return $res;
}

/** Run the page hook exactly as a query does, then return the UI payload and data-state. */
function xfs_run( array $facets, array $buckets, $engine = 'es' ) {
	XFacets_Swatch_Repository::reset();
	XFacets_Swatch_Resolver::reset();
	$page         = ( new ReflectionClass( XFacets_Page_Facets::class ) )->newInstanceWithoutConstructor();
	$page->facets = $facets;
	$method       = new ReflectionMethod( XFacets_Page_Facets::class, 'set_facets_data_from_server_query' );
	$method->invoke( $page, xfs_response( $buckets, $engine, $facets ) );

	return array(
		'ui'    => json_decode( json_encode( xfacets_map_facets_to_ui( $facets ) ), true ),
		'state' => json_decode( json_encode( xfacets_map_facets_to_app_state( $facets ) ), true ),
	);
}

/** The library: Black ↔ pa_color/black (EN) and meta product_color "Black" and "0"; Cotton image. */
function xfs_seed() {
	xfs_reset();
	$ids = array(
		'black'   => xfs_term( 'pa_color', 'black', 'Black', 'en' ),
		'white'   => xfs_term( 'pa_color', 'white', 'White', 'en' ),
		'schwarz' => xfs_term( 'pa_color', 'black', 'Schwarz', 'de' ),
		'shade'   => xfs_term( 'pa_material', 'black', 'Black shade', 'en' ),
	);
	$GLOBALS['xfs']['current_lang'] = 'en';
	xfs_attachment( 7, '2026/10/cotton.jpg' );
	xfs_attachment( 8, '2026/10/sheet.pdf', 'application/pdf' );
	$library             = XFacets_Swatch_Library::empty_library();
	$library['revision'] = 5;
	$library['next_id']  = 6;
	$library['swatches'] = array(
		array( 'id' => 1, 'name' => 'Black', 'type' => 'color', 'color' => '#222222', 'mappings' => array(
			array( 'source' => 'product_attribute', 'field' => 'pa_color', 'term_id' => $ids['black'] ),
			array( 'source' => 'meta_field', 'field' => 'product_color', 'value' => 'Black' ),
		) ),
		array( 'id' => 2, 'name' => 'Zero', 'type' => 'color', 'color' => '#00ff00', 'mappings' => array(
			array( 'source' => 'meta_field', 'field' => 'product_color', 'value' => '0' ),
		) ),
		array( 'id' => 3, 'name' => 'Cotton', 'type' => 'image', 'attachment_id' => 7, 'mappings' => array(
			array( 'source' => 'meta_field', 'field' => 'material', 'value' => 'Cotton' ),
		) ),
		array( 'id' => 4, 'name' => 'Broken', 'type' => 'image', 'attachment_id' => 8, 'mappings' => array(
			array( 'source' => 'meta_field', 'field' => 'material', 'value' => 'Paper' ),
		) ),
		array( 'id' => 5, 'name' => 'Pending', 'type' => 'image', 'attachment_id' => 0, 'pending_url' => 'https://other.test/linen.jpg', 'mappings' => array(
			array( 'source' => 'meta_field', 'field' => 'material', 'value' => 'Linen' ),
		) ),
	);
	xfs_store_library( $library );

	return $ids;
}

function xfs_row( array $result, $slug, $value ) {
	foreach ( $result['ui'][ $slug ]['values'] as $row ) {
		if ( (string) $row['slug'] === (string) $value ) {
			return $row;
		}
	}
	xfacets_fail( "No row $value in $slug." );
}

/** The payload with every `swatch` key removed. */
function xfs_without_swatches( array $ui ) {
	foreach ( $ui as &$facet ) {
		foreach ( $facet['values'] as &$row ) {
			unset( $row['swatch'] );
		}
	}

	return $ui;
}

$BLACK = array( 'type' => 'color', 'color' => '#222222' );

$tests = array(
	'attribute rows match by the exact labelled term on both engines' => function () use ( $BLACK ) {
		foreach ( array( 'es', 'wp' ) as $engine ) {
			$ids    = xfs_seed();
			$color  = xfs_facet( 'color', 'product_attribute', 'pa_color' );
			$result = xfs_run( array( 'color' => $color ), array( 'color' => array( 'black' => 4, 'white' => 2 ) ), $engine );
			// Counts keep the type each engine delivers (the fallback's are strings from $wpdb).
			$count = static fn( $n ) => 'es' === $engine ? $n : (string) $n;
			xfacets_same( array( 'slug' => 'black', 'label' => 'Black', 'count' => $count( 4 ), 'swatch' => $BLACK ), xfs_row( $result, 'color', 'black' ), "$engine: the mapped term carries its swatch, label and count unchanged." );
			xfacets_same( array( 'slug' => 'white', 'label' => 'White', 'count' => $count( 2 ) ), xfs_row( $result, 'color', 'white' ), "$engine: an unmapped value stays plain." );
			xfacets_same( array( 'black' => $ids['black'], 'white' => $ids['white'] ), $color->value_term_ids, "$engine: the resolved term IDs are kept server-side." );
			xfacets_false( str_contains( json_encode( $result ), 'term_id' ), "$engine: no term ID reaches the payload." );
		}
	},
	'a shared slug in another language does not borrow the swatch' => function () {
		$ids = xfs_seed();
		$GLOBALS['xfs']['current_lang'] = 'de';
		$result = xfs_run( array( 'color' => xfs_facet( 'color', 'product_attribute', 'pa_color' ) ), array( 'color' => array( 'black' => 4 ) ) );
		xfacets_same( array( 'slug' => 'black', 'label' => 'Schwarz', 'count' => 4 ), xfs_row( $result, 'color', 'black' ), 'The DE term "black" is Schwarz; only the EN term was mapped.' );
	},
	'mappings never cross fields or sources' => function () {
		xfs_seed();
		$result = xfs_run(
			array(
				'material' => xfs_facet( 'material', 'product_attribute', 'pa_material' ),
				'meta'     => xfs_facet( 'meta', 'meta_field', 'other_color' ),
			),
			array( 'material' => array( 'black' => 3 ), 'meta' => array( 'Black' => 2 ) )
		);
		xfacets_false( isset( xfs_row( $result, 'material', 'black' )['swatch'] ), 'pa_material/black is not pa_color/black.' );
		xfacets_false( isset( xfs_row( $result, 'meta', 'Black' )['swatch'] ), 'other_color "Black" is not product_color "Black".' );
	},
	'meta rows match exact values, including the literal 0 PHP turned into an int' => function () {
		foreach ( array( 'es', 'wp' ) as $engine ) {
			xfs_seed();
			$result = xfs_run( array( 'pc' => xfs_facet( 'pc', 'meta_field', 'product_color' ) ), array( 'pc' => array( 'Black' => 3, 'black' => 2, '0' => 1, '00' => 1 ) ), $engine );
			xfacets_same( '#222222', xfs_row( $result, 'pc', 'Black' )['swatch']['color'], "$engine: exact case matches." );
			xfacets_false( isset( xfs_row( $result, 'pc', 'black' )['swatch'] ), "$engine: another case does not." );
			xfacets_same( array( 'slug' => 0, 'label' => 0, 'count' => 'es' === $engine ? 1 : '1', 'swatch' => array( 'type' => 'color', 'color' => '#00ff00' ) ), xfs_row( $result, 'pc', '0' ), "$engine: literal 0 matches its mapping and keeps its shape." );
			xfacets_false( isset( xfs_row( $result, 'pc', '00' )['swatch'] ), "$engine: \"00\" is not \"0\"." );
		}
	},
	'images resolve once; deleted, invalid and pending images fall back' => function () {
		xfs_seed();
		$result = xfs_run( array( 'material' => xfs_facet( 'material', 'meta_field', 'material' ) ), array( 'material' => array( 'Cotton' => 5, 'Paper' => 1, 'Linen' => 1 ) ) );
		xfacets_same( array( 'type' => 'image', 'src' => 'https://shop.test/wp-content/uploads/2026/10/cotton-150x150.jpg', 'width' => 150, 'height' => 150 ), xfs_row( $result, 'material', 'Cotton' )['swatch'], 'A valid image becomes a thumbnail swatch.' );
		xfacets_false( isset( xfs_row( $result, 'material', 'Paper' )['swatch'] ), 'A non-image attachment falls back.' );
		xfacets_false( isset( xfs_row( $result, 'material', 'Linen' )['swatch'] ), 'An image awaiting selection renders nothing.' );
		xfacets_false( str_contains( json_encode( $result ), 'other.test' ), 'The pending URL never reaches the storefront.' );
		xfacets_same( array( array( 7, 8 ) ), $GLOBALS['xfs']['primes'], 'One cache prime for the attachments used.' );
		unset( $GLOBALS['xfs']['posts'][7] );
		$deleted = xfs_run( array( 'material' => xfs_facet( 'material', 'meta_field', 'material' ) ), array( 'material' => array( 'Cotton' => 5 ) ) );
		xfacets_same( array( 'slug' => 'Cotton', 'label' => 'Cotton', 'count' => 5 ), xfs_row( $deleted, 'material', 'Cotton' ), 'A deleted attachment falls back to the plain value.' );
	},
	'opted-out and unsupported facets are not decorated, and data-state carries the effective flag' => function () {
		xfs_seed();
		$cases = array(
			'opted out' => xfs_facet( 'a', 'product_attribute', 'pa_color', array( 'use_swatches' => false ) ),
			'taxonomy'  => xfs_facet( 'b', 'taxonomy', 'pa_color' ),
			'rating'    => xfs_facet( 'c', 'product_attribute', 'pa_color', array( 'display_type' => 'rating' ) ),
			'radio'     => xfs_facet( 'd', 'product_attribute', 'pa_color', array( 'display_type' => 'radio' ) ),
		);
		$buckets = array();
		foreach ( $cases as $facet ) {
			$buckets[ $facet->get_slug() ] = array( 'black' => 1 );
		}
		$result = xfs_run( array_combine( array_map( static fn( $f ) => $f->get_slug(), $cases ), array_values( $cases ) ), $buckets );
		xfacets_false( isset( xfs_row( $result, 'a', 'black' )['swatch'] ), 'Opted out.' );
		xfacets_false( isset( xfs_row( $result, 'b', 'black' )['swatch'] ), 'A Taxonomy-source facet cannot match an attribute mapping.' );
		xfacets_false( isset( xfs_row( $result, 'c', 'black' )['swatch'] ), 'Rating is not eligible.' );
		xfacets_true( isset( xfs_row( $result, 'd', 'black' )['swatch'] ), 'Radio lists are eligible.' );
		xfacets_same( array( false, false, false, true ), array( $result['state']['a']['use_swatches'], $result['state']['b']['use_swatches'], $result['state']['c']['use_swatches'], $result['state']['d']['use_swatches'] ), 'data-state carries the effective flag.' );
	},
	'labels, counts, order and selections are identical with the feature on and off' => function () {
		foreach ( array( 'es', 'wp' ) as $engine ) {
			$make = static fn( $on ) => array(
				'color' => xfs_facet( 'color', 'product_attribute', 'pa_color', array( 'use_swatches' => $on, 'selected' => array( 'white' ), 'excluded' => array( 'black' ) ) ),
				'pc'    => xfs_facet( 'pc', 'meta_field', 'product_color', array( 'use_swatches' => $on, 'selected' => array( 'Gone' ) ) ),
			);
			$buckets = array( 'color' => array( 'white' => 2, 'black' => 4 ), 'pc' => array( 'Black' => 3, '0' => 1 ) );
			xfs_seed();
			$on = xfs_run( $make( true ), $buckets, $engine );
			xfs_seed();
			$off = xfs_run( $make( false ), $buckets, $engine );
			xfacets_same( $off['ui'], xfs_without_swatches( $on['ui'] ), "$engine: removing swatch keys gives the feature-off payload exactly." );
			xfacets_same( array( 'white', 'black' ), array_column( $on['ui']['color']['values'], 'slug' ), "$engine: selected and excluded rows keep their order." );
			xfacets_same( '#222222', xfs_row( $on, 'color', 'black' )['swatch']['color'], "$engine: an excluded value keeps its swatch." );
			xfacets_same( array( 'slug' => 'Gone', 'label' => 'Gone', 'count' => 0 ), xfs_row( $on, 'pc', 'Gone' ), "$engine: a selected value absent from the buckets stays a zero-count row." );
			xfacets_same( array( array( 'white' ), array( 'black' ) ), array( $on['ui']['color']['selected_values'], $on['ui']['color']['selected_values_excluded'] ), "$engine: selections are untouched." );
		}
	},
	'a selected value absent from the buckets is decorated too' => function () use ( $BLACK ) {
		xfs_seed();
		$result = xfs_run( array( 'color' => xfs_facet( 'color', 'product_attribute', 'pa_color', array( 'excluded' => array( 'black' ) ) ) ), array( 'color' => array( 'white' => 2 ) ) );
		xfacets_same( array( 'slug' => 'black', 'label' => 'Black', 'count' => 0, 'swatch' => $BLACK ), xfs_row( $result, 'color', 'black' ), 'A zero-count excluded value still shows its swatch.' );
	},
	'decoration adds no term query and reads the library once per request' => function () {
		xfs_seed();
		$facets = array( 'color' => xfs_facet( 'color', 'product_attribute', 'pa_color' ) );
		$GLOBALS['xfs']['term_queries'] = 0;
		XFacets_Swatch_Resolver::reset();
		$facets['color']->set_facet_items( xfs_response( array( 'color' => array( 'black' => 1, 'white' => 1 ) ), 'es', $facets ) );
		$mapping_queries = $GLOBALS['xfs']['term_queries'];
		XFacets_Swatch_Repository::reset();
		$GLOBALS['xfs']['option_reads'] = 0;
		XFacets_Swatch_Resolver::decorate( $facets );
		xfacets_same( $mapping_queries, $GLOBALS['xfs']['term_queries'], 'The resolver itself runs no term query.' );
		xfacets_same( 1, $GLOBALS['xfs']['option_reads'], 'One option read.' );
		XFacets_Swatch_Resolver::decorate( $facets );
		xfacets_same( 1, $GLOBALS['xfs']['option_reads'], 'A second facet batch in the same request reads nothing again.' );
		xfacets_same( 0, count( $GLOBALS['wpdb']->queries ), 'The storefront never queries the options table directly.' );
	},
	'a corrupt library or a failing resolver never breaks the listing' => function () {
		xfs_seed();
		$GLOBALS['xfs']['options']['xfacets_swatches']['value'] = 'not serialized';
		$result = xfs_run( array( 'color' => xfs_facet( 'color', 'product_attribute', 'pa_color' ) ), array( 'color' => array( 'black' => 4 ) ) );
		xfacets_same( array( 'slug' => 'black', 'label' => 'Black', 'count' => 4 ), xfs_row( $result, 'color', 'black' ), 'Plain values.' );
	},
);

xfacets_run( $tests, 'swatch decoration' );
