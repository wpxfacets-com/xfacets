<?php
/**
 * Query Debugger product diagnostics: exact identity resolution, indexed presence, whole-query
 * eligibility, every independently failing condition, pagination, WordPress rendering evidence,
 * variations, and unknown states for failures and exhausted budgets.
 *
 * The gateway client is replaced by a deterministic evaluator over synthetic documents that
 * implements the boolean, nested and aggregation semantics these probes rely on. The real gateway
 * and Elasticsearch are exercised by the disposable runtime verification, not here.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
		$this->data    = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

$GLOBALS['xf_filters'] = array();

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_strip_all_tags( $text ) { return strip_tags( (string) $text ); }
function has_filter( $hook ) { return ! empty( $GLOBALS['xf_filters'][ $hook ] ); }
function get_post_stati() { return array( 'publish' => 1, 'draft' => 1, 'private' => 1, 'trash' => 1 ); }
function wc_get_product_types() { return array( 'simple' => 'Simple', 'variable' => 'Variable' ); }
function wc_get_product( $id ) { return $GLOBALS['xf_products'][ (int) $id ] ?? false; }
function wc_get_products( $args ) {
	$GLOBALS['xf_sku_queries'][] = $args;
	$rows = array();
	foreach ( $GLOBALS['xf_products'] as $product ) {
		// WooCommerce's `sku` argument is a LIKE match: candidates include partial matches.
		if ( false !== stripos( $product->get_sku( 'edit' ), $args['sku'] ) ) {
			$rows[] = $product;
		}
	}
	return array_slice( array_merge( $rows, $GLOBALS['xf_extra_candidates'] ?? array() ), 0, $args['limit'] );
}

require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-query-debugger.php';
require_once dirname( __DIR__ ) . '/includes/debug/class-xfacets-product-diagnostics.php';
require_once __DIR__ . '/lib/assertions.php';

/** WooCommerce product double. */
final class XF_Product {
	public array $data;
	public function __construct( array $data ) { $this->data = $data + array( 'parent' => 0, 'type' => 'simple', 'status' => 'publish', 'visibility' => 'visible', 'stock' => 'instock', 'visible' => true, 'sku' => '' ); }
	public function get_id() { return $this->data['id']; }
	public function get_sku( $context = 'view' ) { return $this->data['sku']; }
	public function get_name( $context = 'view' ) { return 'Synthetic ' . $this->data['id']; }
	public function get_type() { return $this->data['type']; }
	public function is_type( $type ) { return $type === $this->data['type']; }
	public function get_parent_id() { return $this->data['parent']; }
	public function get_status( $context = 'view' ) { return $this->data['status']; }
	public function get_catalog_visibility( $context = 'view' ) { return $this->data['visibility']; }
	public function get_stock_status( $context = 'view' ) { return $this->data['stock']; }
	public function is_visible() { return $this->data['visible']; }
	public function variation_is_visible() { return $this->data['visible']; }
}

/**
 * Gateway-client double: evaluates the Query DSL subset the probes use against synthetic
 * documents, emits the same observer events as the real client and can inject failures.
 */
final class XF_Fake_Gateway {
	public array $docs;
	public array $bodies = array();
	public array $failures = array();
	public $observer = null;
	public $on_probe = null;

	public function __construct( array $docs ) { $this->docs = $docs; }

	public function observe_search( ?callable $observer ): ?callable {
		$previous       = $this->observer;
		$this->observer = $observer;
		return $previous;
	}

	public function debug_search( array $body, $language, float $seconds ) {
		$this->bodies[] = $body;
		$index          = count( $this->bodies );
		if ( $this->on_probe ) {
			( $this->on_probe )( $index );
		}
		$encoded = json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( 'en' !== $language ) {
			return new WP_Error( 'xfacets_gateway_invalid_language', 'language' );
		}
		$failure = $this->failures[ $index ] ?? null;
		if ( $failure instanceof WP_Error && 'xfacets_gateway_debug_evidence_expired' === $failure->get_error_code() ) {
			return $failure;
		}
		$this->observer && ( $this->observer )( 'sent', array( 'body' => $encoded, 'language' => $language, 'request_id' => 'probe-' . $index . '-xxxx' ) );
		if ( $failure instanceof WP_Error ) {
			$this->observer && ( $this->observer )( 'received', array( 'status' => 0, 'request_id' => 'probe-' . $index . '-xxxx' ) );
			return $failure;
		}
		$this->observer && ( $this->observer )( 'received', array( 'status' => 200, 'request_id' => 'probe-' . $index . '-xxxx' ) );

		$body    = json_decode( $encoded );
		$matched = array();
		foreach ( $this->docs as $doc ) {
			if ( ( ! isset( $body->query ) || $this->match( $body->query, $doc ) ) && ( ! isset( $body->post_filter ) || $this->match( $body->post_filter, $doc ) ) ) {
				$matched[] = $doc;
			}
		}
		$aggregations = array();
		foreach ( (array) ( $body->aggs ?? array() ) as $name => $agg ) {
			$aggregations[ $name ] = $this->aggregate( $agg, $matched );
		}
		usort( $matched, static fn( $a, $b ) => ( $a['price'] <=> $b['price'] ) ?: ( $a['post_id'] <=> $b['post_id'] ) );
		$from = $body->from ?? 0;
		$size = $body->size ?? 10;

		return array(
			'result' => array(
				'took'         => 2,
				'timed_out'    => false,
				'hits'         => array(
					'total' => array( 'value' => count( $matched ), 'relation' => 'eq' ),
					'hits'  => array_map( static fn( $doc ) => array( '_source' => array( 'post_id' => $doc['post_id'] ) ), array_slice( $matched, $from, $size ) ),
				),
				'aggregations' => $aggregations,
			),
		);
	}

	private function aggregate( $agg, array $docs ): array {
		if ( isset( $agg->filter ) ) {
			$docs = array_values( array_filter( $docs, fn( $doc ) => $this->match( $agg->filter, $doc ) ) );
		}
		if ( isset( $agg->nested ) ) {
			$path = $agg->nested->path;
			$docs = array_merge( ...array_map( static fn( $doc ) => $doc[ $path ] ?? array(), $docs ?: array( array() ) ) );
			$docs = array_map( static fn( $child ) => array( $path => $child ), $docs );
		}
		$out = array( 'doc_count' => count( $docs ) );
		foreach ( (array) ( $agg->aggs ?? array() ) as $name => $sub ) {
			$out[ $name ] = $this->aggregate( $sub, $docs );
		}
		return $out;
	}

	public function match( $query, array $doc ): bool {
		foreach ( get_object_vars( $query ) as $type => $spec ) {
			switch ( $type ) {
				case 'match_all':
					return true;
				case 'term':
					foreach ( get_object_vars( $spec ) as $field => $value ) {
						$value = is_object( $value ) ? $value->value : $value;
						return in_array( $value, $this->values( $doc, $field ), true );
					}
					return false;
				case 'terms':
					foreach ( get_object_vars( $spec ) as $field => $values ) {
						return array() !== array_intersect( (array) $values, $this->values( $doc, $field ) );
					}
					return false;
				case 'multi_match':
					return false !== stripos( (string) $doc['post_title'], (string) $spec->query );
				case 'nested':
					foreach ( $doc[ $spec->path ] ?? array() as $child ) {
						if ( $this->match( $spec->query, array( $spec->path => $child ) ) ) {
							return true;
						}
					}
					return false;
				case 'bool':
					foreach ( array( 'must', 'filter' ) as $occur ) {
						foreach ( $this->items( $spec->$occur ?? array() ) as $item ) {
							if ( ! $this->match( $item, $doc ) ) {
								return false;
							}
						}
					}
					foreach ( $this->items( $spec->must_not ?? array() ) as $item ) {
						if ( $this->match( $item, $doc ) ) {
							return false;
						}
					}
					$should = $this->items( $spec->should ?? array() );
					if ( array() !== $should ) {
						$minimum = $spec->minimum_should_match ?? ( isset( $spec->must ) || isset( $spec->filter ) ? 0 : 1 );
						$hits    = count( array_filter( $should, fn( $item ) => $this->match( $item, $doc ) ) );
						return $hits >= $minimum;
					}
					return true;
			}
		}
		throw new RuntimeException( 'Unsupported query in the test evaluator.' );
	}

	private function items( $value ): array { return is_array( $value ) ? $value : array( $value ); }

	private function values( array $doc, string $field ): array {
		$value = $doc;
		foreach ( explode( '.', $field ) as $part ) {
			if ( ! is_array( $value ) || ! array_key_exists( $part, $value ) ) {
				return array();
			}
			$value = $value[ $part ];
		}
		return is_array( $value ) ? array_values( $value ) : array( $value );
	}
}

function xf_doc( int $id, array $colors, array $brands, float $price, array $extra = array() ): array {
	return $extra + array(
		'post_id'     => $id,
		'post_title'  => 'Synthetic shirt ' . $id,
		'post_status' => 'publish',
		'price'       => $price,
		'post_tax'    => array(
			'pa_color'           => array( 'slug' => $colors ),
			'pa_brand'           => array( 'slug' => $brands ),
			'product_visibility' => array( 'slug' => array() ),
		),
	);
}

/** Catalogue: 20 eligible blue/zeta products priced 1–20, plus the products under test. */
function xf_catalogue(): array {
	$docs = array();
	for ( $i = 1; $i <= 20; $i++ ) {
		$docs[] = xf_doc( 100 + $i, array( 'blue' ), array( 'zeta' ), (float) $i );
	}
	$docs[] = xf_doc( 41, array( 'blue' ), array( 'acme' ), 5.5 );
	$docs[] = xf_doc( 42, array( 'red' ), array( 'acme' ), 5.6 );
	$docs[] = xf_doc( 43, array( 'blue' ), array( 'zeta' ), 15.5 );
	$hidden = xf_doc( 45, array( 'blue' ), array( 'zeta' ), 2.5 );
	$hidden['post_status'] = 'draft';
	$hidden['post_tax']['product_visibility']['slug'] = array( 'exclude-from-catalog' );
	$docs[] = $hidden;
	$docs[] = xf_doc( 50, array( 'blue', 'red' ), array( 'zeta' ), 3.5, array( 'children' => array( array( 'id' => 501, 'sku' => 'V-RED', 'color' => 'red' ), array( 'id' => 502, 'sku' => 'V-BLUE', 'color' => 'blue' ) ) ) );
	return $docs;
}

function xf_products(): void {
	$GLOBALS['xf_products'] = array(
		41  => new XF_Product( array( 'id' => 41, 'sku' => 'S-41' ) ),
		42  => new XF_Product( array( 'id' => 42, 'sku' => 'S-42' ) ),
		43  => new XF_Product( array( 'id' => 43, 'sku' => 'S-43' ) ),
		44  => new XF_Product( array( 'id' => 44, 'sku' => 'S-44' ) ),
		45  => new XF_Product( array( 'id' => 45, 'sku' => 'S-45', 'status' => 'draft', 'visible' => false ) ),
		50  => new XF_Product( array( 'id' => 50, 'sku' => 'V', 'type' => 'variable' ) ),
		501 => new XF_Product( array( 'id' => 501, 'sku' => 'V-RED', 'type' => 'variation', 'parent' => 50 ) ),
		502 => new XF_Product( array( 'id' => 502, 'sku' => 'V-BLUE', 'type' => 'variation', 'parent' => 50 ) ),
		60  => new XF_Product( array( 'id' => 60, 'sku' => 'DUP' ) ),
		61  => new XF_Product( array( 'id' => 61, 'sku' => 'DUP' ) ),
		70  => new XF_Product( array( 'id' => 70, 'sku' => 'ORPHAN', 'type' => 'variation', 'parent' => 999 ) ),
	);
	$GLOBALS['xf_extra_candidates'] = array();
}

/** Standard storefront clauses and their provenance, as the capture records them. */
function xf_standard(): array {
	return array(
		'status'     => array( 'term' => array( 'post_status' => 'publish' ) ),
		'color'      => array( 'terms' => array( 'post_tax.pa_color.slug' => array( 'blue' ) ) ),
		'visibility' => array( 'terms' => array( 'post_tax.product_visibility.slug' => array( 'exclude-from-catalog' ) ) ),
		'brand'      => array( 'terms' => array( 'post_tax.pa_brand.slug' => array( 'acme' ) ) ),
	);
}

function xf_body( array $overrides = array() ): array {
	$c = xf_standard();
	return array_merge(
		array(
			'size'        => 12,
			'from'        => 0,
			'sort'        => array( array( 'price.current' => array( 'order' => 'asc' ) ) ),
			'_source'     => array( 'includes' => array( 'post_id' ) ),
			'post_filter' => array( 'bool' => array( 'must' => array( $c['status'], $c['color'] ), 'must_not' => array( $c['visibility'], $c['brand'] ) ) ),
			'aggs'        => array( 'not_filtered' => array( 'filter' => array( 'match_all' => new stdClass() ) ) ),
		),
		$overrides
	);
}

function xf_record( array $body, array $overrides = array() ): array {
	$c    = xf_standard();
	$json = static fn( $v ) => XFacets_Query_Debugger::encode( $v );
	return array_replace_recursive(
		array(
			'version'    => 1,
			'kind'       => 'capture',
			'id'         => 'cap-1',
			'language'   => 'en',
			'slot'       => 1,
			'selection'  => array( 'offset' => 0, 'limit' => 12, 'page' => 1 ),
			'generated'  => $json( $body ),
			'final'      => $json( $body ),
			'provenance' => array(
				array( 'label' => '__catalog_status', 'role' => 'base_rule', 'facet' => '', 'location' => 'post_filter.must', 'clause' => $json( $c['status'] ) ),
				array( 'label' => 'Colour', 'role' => 'include', 'facet' => 'color', 'location' => 'post_filter.must', 'clause' => $json( $c['color'] ) ),
				array( 'label' => '__catalog_visibility', 'role' => 'base_rule', 'facet' => '', 'location' => 'post_filter.must_not', 'clause' => $json( $c['visibility'] ) ),
				array( 'label' => 'Brand', 'role' => 'exclude', 'facet' => 'brand', 'location' => 'post_filter.must_not', 'clause' => $json( $c['brand'] ) ),
			),
			'execution'  => array( 'path' => 'gateway', 'served_by' => 'managed', 'sent' => true ),
			'result'     => array( 'count' => 21, 'relation' => 'eq', 'ids' => array( 101, 102, 103, 104, 50, 105, 106, 107, 108, 109, 110, 111 ), 'ids_complete' => true ),
			'render'     => array( 'observed' => true, 'loop_ids' => array( 101, 102, 103, 104, 50, 105, 106, 107, 108, 109, 110, 111 ), 'rendered_ids' => array( 101, 102, 103, 104, 50, 105, 106, 107, 108, 109, 110, 111 ) ),
		),
		$overrides
	);
}

function xf_check( array $record, string $kind, string $value, ?XF_Fake_Gateway $client = null, ?callable $clock = null ): array {
	$client   = $client ?? new XF_Fake_Gateway( xf_catalogue() );
	$identity = XFacets_Product_Diagnostics::resolve( $kind, $value );
	return ( new XFacets_Product_Diagnostics( $client, $clock ) )->check( $record, $identity );
}

$tests = array();

$tests['identity_resolution_is_exact_and_explicit'] = static function (): void {
	xf_products();
	xfacets_error( XFacets_Product_Diagnostics::resolve( 'id', '12a' ), 'xfacets_debug_identity', 'A malformed ID was accepted.' );
	xfacets_error( XFacets_Product_Diagnostics::resolve( 'name', 'x' ), 'xfacets_debug_identity', 'An unknown identity kind was accepted.' );
	xfacets_same( 'not_found', XFacets_Product_Diagnostics::resolve( 'id', '999' )['state'], 'A missing ID was not reported as missing.' );
	xfacets_same( 'not_found', XFacets_Product_Diagnostics::resolve( 'sku', 'S-4' )['state'], 'A partial SKU match resolved a product.' );
	$ambiguous = XFacets_Product_Diagnostics::resolve( 'sku', 'DUP' );
	xfacets_same( 'ambiguous', $ambiguous['state'], 'A duplicated SKU was not ambiguous.' );
	xfacets_same( array( 60, 61 ), $ambiguous['candidate_ids'], 'Ambiguous candidates were wrong.' );
	$variation = XFacets_Product_Diagnostics::resolve( 'sku', 'V-RED' );
	xfacets_same( array( 'resolved', 501, 50, true ), array( $variation['state'], $variation['id'], $variation['root_id'], $variation['variation'] ), 'A variation SKU did not resolve to its parent document.' );
	xfacets_same( 'parent_missing', XFacets_Product_Diagnostics::resolve( 'sku', 'ORPHAN' )['state'], 'An orphan variation was not explicit.' );
	$GLOBALS['xf_extra_candidates'] = array_fill( 0, 100, new XF_Product( array( 'id' => 1, 'sku' => 'S-41x' ) ) );
	xfacets_same( 'identity_unknown', XFacets_Product_Diagnostics::resolve( 'sku', 'S-41' )['state'], 'A saturated SKU lookup claimed an exact identity.' );
};

$tests['an_unindexed_product_is_proven_absent'] = static function (): void {
	xf_products();
	$out = xf_check( xf_record( xf_body() ), 'id', '44' );
	xfacets_same( 'index_absent', $out['verdict'], 'An unindexed product was not proven absent.' );
	xfacets_true( $out['complete'], 'A proven absence was partial.' );
	xfacets_same( 1, $out['budget']['probes'], 'Absence needed more than one probe.' );
};

$tests['simultaneous_failures_are_all_reported_with_their_facets'] = static function (): void {
	xf_products();
	$out = xf_check( xf_record( xf_body() ), 'id', '42' );
	xfacets_same( 'query_excluded', $out['verdict'], 'An excluded product was not reported as excluded.' );
	xfacets_same( array( 'Colour', 'Brand' ), $out['failures'], 'Not every independently failing condition was reported.' );
	xfacets_true( $out['complete'], 'A fully attributed exclusion was partial.' );
	$roles = array_column( $out['fresh']['conditions'], 'role', 'label' );
	xfacets_same( 'exclude', $roles['Brand'], 'The exclusion lost its facet provenance.' );
};

$tests['an_excluded_value_alone_is_attributed_to_the_exclude_clause'] = static function (): void {
	xf_products();
	$out = xf_check( xf_record( xf_body() ), 'sku', 'S-41' );
	xfacets_same( array( 'Brand' ), $out['failures'], 'The exclude clause was not the only failure.' );
};

$tests['base_publication_and_visibility_rules_fail_independently'] = static function (): void {
	xf_products();
	$out = xf_check( xf_record( xf_body() ), 'id', '45' );
	xfacets_same( array( '__catalog_status', '__catalog_visibility' ), $out['failures'], 'Both base rules were not reported.' );
	xfacets_false( $out['identity']['visible_now'], 'Current WordPress visibility was not reported.' );
};

$tests['an_eligible_product_on_a_later_page_is_pagination_not_exclusion'] = static function (): void {
	xf_products();
	$out = xf_check( xf_record( xf_body() ), 'id', '43' );
	xfacets_same( 'eligible_other_page', $out['verdict'], 'Pagination was not identified.' );
	xfacets_same( array( 17, 2, 1 ), array( $out['fresh']['position']['rank'], $out['fresh']['position']['page'], $out['fresh']['position']['requested_page'] ), 'The fresh position was wrong.' );
	xfacets_same( false, $out['original']['in_results'], 'The original evidence was not used.' );
	xfacets_same( array(), $out['failures'], 'An eligible product had failures.' );
	xfacets_true( $out['complete'], 'A complete pagination diagnosis was partial.' );
};

$tests['returned_but_not_rendered_is_a_wordpress_exclusion_from_original_evidence'] = static function (): void {
	xf_products();
	$record = xf_record( xf_body(), array( 'result' => array( 'ids' => array( 101, 102, 43 ) ), 'render' => array( 'loop_ids' => array( 101, 102, 43 ), 'rendered_ids' => array( 101, 102 ) ) ) );
	$record['result']['ids']         = array( 101, 102, 43 );
	$record['render']['loop_ids']    = array( 101, 102, 43 );
	$record['render']['rendered_ids'] = array( 101, 102 );
	$out = xf_check( $record, 'id', '43' );
	xfacets_same( 'wordpress_excluded', $out['verdict'], 'A template-skipped product was not a WordPress exclusion.' );
	xfacets_same( 'excluded_by_template', $out['original']['rendering'], 'The rendering evidence was wrong.' );
	xfacets_same( 3, $out['original']['position'], 'The original position was wrong.' );
	xfacets_true( in_array( 'changed_since_capture', $out['partial_reasons'], true ), 'A fresh/original disagreement was not reported.' );
};

$tests['unobserved_rendering_is_unknown_not_excluded'] = static function (): void {
	xf_products();
	$record = xf_record( xf_body() );
	$record['result']['ids']   = array( 43 );
	$record['render']          = array( 'observed' => false, 'loop_ids' => array(), 'rendered_ids' => array() );
	$out = xf_check( $record, 'id', '43' );
	xfacets_same( 'unobserved', $out['original']['rendering'], 'Missing loop evidence was not unknown.' );
	xfacets_false( 'wordpress_excluded' === $out['verdict'], 'Missing evidence was turned into an exclusion.' );
};

$tests['a_variation_checks_its_parent_and_never_claims_the_child_matched'] = static function (): void {
	xf_products();
	$out = xf_check( xf_record( xf_body() ), 'sku', 'V-RED' );
	xfacets_same( 'present', $out['fresh']['variation_presence'], 'The indexed variation was not found inside its parent.' );
	xfacets_same( 'eligible_in_page', $out['verdict'], 'The parent listing was not identified.' );
	xfacets_true( $out['identity']['variation'], 'The variation identity was lost.' );

	$nested = xf_body( array( 'post_filter' => array( 'nested' => array( 'path' => 'children', 'query' => array( 'term' => array( 'children.color' => 'blue' ) ) ) ) ) );
	$custom = xf_check( xf_record( $nested ), 'sku', 'V-RED' );
	xfacets_same( 'eligible_in_page', $custom['verdict'], 'The nested predicate did not keep its semantics.' );
	xfacets_true( in_array( 'variation_child_unknown', $custom['partial_reasons'], true ), 'A parent hit through a nested predicate claimed the red variation matched.' );
	xfacets_false( $custom['complete'], 'A nested variation diagnosis was complete.' );
	xfacets_same( 'custom', $custom['fresh']['conditions'][0]['role'], 'The custom nested clause was attributed to a facet.' );
};

$tests['a_custom_or_is_evaluated_whole_and_labeled_custom'] = static function (): void {
	xf_products();
	$c    = xf_standard();
	$body = xf_body( array( 'post_filter' => array( 'bool' => array( 'should' => array( $c['color'], array( 'term' => array( 'post_id' => 41 ) ) ), 'minimum_should_match' => 1 ) ) ) );
	$out  = xf_check( xf_record( $body ), 'id', '42' );
	xfacets_same( 'query_excluded', $out['verdict'], 'The OR clause lost its semantics.' );
	xfacets_count( 1, $out['fresh']['conditions'], 'An OR was split into independent conditions.' );
	xfacets_same( array( 'custom', 'post_filter' ), array( $out['fresh']['conditions'][0]['role'], $out['fresh']['conditions'][0]['location'] ), 'The OR was not a whole custom condition.' );
	$in = xf_check( xf_record( $body ), 'id', '41' );
	xfacets_same( array(), $in['failures'], 'A product satisfying one OR branch failed the clause.' );
};

$tests['min_score_makes_the_attribution_partial'] = static function (): void {
	xf_products();
	$out = xf_check( xf_record( xf_body( array( 'min_score' => 0.5 ) ) ), 'id', '42' );
	xfacets_true( in_array( 'score_threshold', $out['partial_reasons'], true ), 'min_score was not declared partial.' );
	xfacets_false( $out['complete'], 'A score-dependent diagnosis was complete.' );
};

$tests['a_failed_eligibility_probe_is_unknown_not_exclusion'] = static function (): void {
	xf_products();
	$client           = new XF_Fake_Gateway( xf_catalogue() );
	$client->failures = array( 2 => new WP_Error( 'xfacets_gateway_request_failed', 'x', array( 'status' => 400, 'request_id' => 'probe-2-xxxx' ) ) );
	$out = xf_check( xf_record( xf_body() ), 'id', '42', $client );
	xfacets_same( 'unknown', $out['fresh']['eligibility'], 'A failed probe was given an eligibility.' );
	xfacets_same( 'unknown', $out['verdict'], 'A failed probe produced a conclusion.' );
	xfacets_same( 'failed', $out['probes'][1]['outcome'], 'The failed probe was not recorded.' );
	xfacets_same( 'probe-2-xxxx', $out['probes'][1]['request_id'], 'The failed probe lost its request ID.' );
	xfacets_same( array( 'Colour', 'Brand' ), $out['failures'], 'Independent conditions were not still evaluated.' );
	xfacets_false( $out['complete'], 'A diagnosis with an unknown step was complete.' );
};

$tests['an_unknown_presence_never_turns_a_non_match_into_exclusion'] = static function (): void {
	xf_products();
	$client           = new XF_Fake_Gateway( xf_catalogue() );
	$client->failures = array( 1 => new WP_Error( 'xfacets_gateway_request_failed', 'x', array( 'status' => 400 ) ) );
	$out = xf_check( xf_record( xf_body() ), 'id', '44', $client );
	xfacets_same( 'unknown', $out['verdict'], 'Unknown presence plus no match became a conclusion.' );
	xfacets_true( in_array( 'presence_unknown', $out['partial_reasons'], true ), 'The unknown presence was not explained.' );
};

$tests['transport_failure_and_expired_evidence_stop_further_probes'] = static function (): void {
	xf_products();
	foreach ( array( 'xfacets_gateway_transport_failed', 'xfacets_gateway_debug_evidence_expired' ) as $code ) {
		$client           = new XF_Fake_Gateway( xf_catalogue() );
		$client->failures = array( 1 => new WP_Error( $code, 'x' ) );
		$out = xf_check( xf_record( xf_body() ), 'id', '42', $client );
		xfacets_count( 1, $client->bodies, $code . ' did not stop the probes.' );
		xfacets_same( 'unknown', $out['verdict'], $code . ' produced a conclusion.' );
		xfacets_same( 'stopped', $out['probes'][1]['reason'], $code . ' did not mark later probes as stopped.' );
	}
};

$tests['the_time_budget_is_total_and_exhaustion_is_partial'] = static function (): void {
	xf_products();
	$now              = 1000.0;
	$client           = new XF_Fake_Gateway( xf_catalogue() );
	$client->on_probe = static function () use ( &$now ) { $now += 12.0; };
	$out = xf_check( xf_record( xf_body() ), 'id', '42', $client, static function () use ( &$now ) { return $now; } );
	xfacets_count( 2, $client->bodies, 'Probes ran past the 20-second total budget.' );
	xfacets_true( in_array( 'budget_exhausted', $out['partial_reasons'], true ), 'Budget exhaustion was not reported.' );
	xfacets_false( $out['complete'], 'An exhausted diagnosis was complete.' );
	xfacets_same( array(), $out['failures'], 'Unprobed conditions were reported as failures.' );
};

$tests['the_probe_count_is_bounded_even_for_many_conditions'] = static function (): void {
	xf_products();
	$must = array();
	for ( $i = 0; $i < 400; $i++ ) {
		$must[] = array( 'terms' => array( 'post_tax.pa_color.slug' => array( 'blue', 'c' . $i ) ) );
	}
	$client = new XF_Fake_Gateway( xf_catalogue() );
	$out    = xf_check( xf_record( xf_body( array( 'post_filter' => array( 'bool' => array( 'must' => $must ) ) ) ) ), 'id', '43', $client );
	xfacets_true( count( $client->bodies ) <= XFacets_Product_Diagnostics::MAX_PROBES, 'More probes than the budget were sent.' );
	xfacets_true( in_array( 'budget_exhausted', $out['partial_reasons'], true ), 'Unevaluated conditions were not reported as a budget limit.' );
	foreach ( $client->bodies as $body ) {
		xfacets_true( count( (array) ( $body['aggs'] ?? array() ) ) <= XFacets_Product_Diagnostics::CONDITIONS_PER_PROBE, 'A probe exceeded the aggregation limit.' );
	}
};

$tests['probes_keep_the_capture_language_and_never_add_explain_or_profile'] = static function (): void {
	xf_products();
	$client = new XF_Fake_Gateway( xf_catalogue() );
	xf_check( xf_record( xf_body() ), 'id', '42', $client );
	foreach ( $client->bodies as $body ) {
		$json = json_encode( $body );
		xfacets_false( false !== strpos( $json, '"explain"' ) || false !== strpos( $json, '"profile"' ), 'A probe asked for explain or profile.' );
	}
	$other = xf_check( xf_record( xf_body(), array( 'language' => 'de' ) ), 'id', '42' );
	xfacets_same( 'unknown', $other['verdict'], 'A probe crossed into another catalogue language.' );
};

$tests['experiments_and_wordpress_listings_are_labeled_honestly'] = static function (): void {
	xf_products();
	$experiment = xf_check( xf_record( xf_body(), array( 'kind' => 'experiment', 'execution' => array( 'path' => 'experiment' ) ) ), 'id', '43' );
	xfacets_same( array( 'experiment', 'not_rendered_experiment', 'executed_experiment' ), array( $experiment['context'], $experiment['original']['rendering'], $experiment['body_source'] ), 'An experiment was presented as a rendered listing.' );

	$GLOBALS['xf_filters']['xfacets_search_query_dsl'] = array( 'callback' );
	$record = xf_record( xf_body(), array( 'execution' => array( 'path' => 'wordpress_configured', 'served_by' => 'wordpress', 'sent' => false ) ) );
	$record['final'] = null;
	$wordpress = xf_check( $record, 'id', '42' );
	$GLOBALS['xf_filters'] = array();
	xfacets_same( 'generated_only', $wordpress['body_source'], 'A WordPress listing was not diagnosed from its generated body.' );
	xfacets_true( in_array( 'hook_not_applied', $wordpress['partial_reasons'], true ), 'An unapplied final filter was not disclosed.' );
	xfacets_true( in_array( 'engine_differs', $wordpress['partial_reasons'], true ), 'The engine difference was not disclosed.' );
};

$tests['a_returned_but_unrendered_product_needs_no_probe'] = static function (): void {
	xf_products();
	$record = xf_record( xf_body(), array( 'execution' => array( 'path' => 'wordpress_configured', 'served_by' => 'wordpress', 'sent' => false ) ) );
	$record['final']                  = null;
	$record['result']['ids']          = array( 43 );
	$record['render']['loop_ids']     = array( 43, 101 );
	$record['render']['rendered_ids'] = array( 101 );
	$client           = new XF_Fake_Gateway( xf_catalogue() );
	$client->failures = array( 1 => new WP_Error( 'xfacets_gateway_disabled', 'x' ) );
	$out = xf_check( $record, 'id', '43', $client );
	xfacets_same( 'wordpress_excluded', $out['verdict'], 'Original rendering evidence was ignored when probes could not run.' );
	xfacets_false( $out['complete'], 'A diagnosis without managed evidence was complete.' );
};

$tests['absence_keeps_partial_reasons_and_contradicting_original_evidence'] = static function (): void {
	xf_products();
	$record = xf_record( xf_body() );
	$record['result']['ids']          = array( 44 );
	$record['render']['loop_ids']     = array( 44 );
	$record['render']['rendered_ids'] = array( 44 );
	$out = xf_check( $record, 'id', '44' );
	xfacets_same( 'index_absent', $out['verdict'], 'Absence was not concluded.' );
	xfacets_true( in_array( 'changed_since_capture', $out['partial_reasons'], true ), 'A product returned by the capture but absent now was not flagged.' );

	$wordpress = xf_record( xf_body(), array( 'execution' => array( 'path' => 'gateway_failed_fallback', 'served_by' => 'wordpress', 'sent' => true ) ) );
	$served    = xf_check( $wordpress, 'id', '44' );
	xfacets_same( 'index_absent', $served['verdict'], 'Absence was not concluded on a WordPress-served capture.' );
	xfacets_false( $served['complete'], 'Absence from the managed index was complete for a WordPress-served listing.' );
};

$tests['an_unsent_attempt_is_diagnosed_on_its_filtered_body'] = static function (): void {
	xf_products();
	$GLOBALS['xf_filters']['xfacets_search_query_dsl'] = array( 'callback' );
	$filtered = xf_body( array( 'post_filter' => array( 'term' => array( 'post_id' => 42 ) ) ) );
	$record   = xf_record( xf_body(), array( 'execution' => array( 'path' => 'not_sent_fallback', 'served_by' => 'wordpress', 'sent' => false ) ) );
	$record['final']    = null;
	$record['filtered'] = XFacets_Query_Debugger::encode( $filtered );
	$out = xf_check( $record, 'id', '42' );
	$GLOBALS['xf_filters'] = array();
	xfacets_same( 'filtered_unsent', $out['body_source'], 'The filtered body was not used.' );
	xfacets_false( in_array( 'hook_not_applied', $out['partial_reasons'], true ), 'An applied filter was reported as not applied.' );
	xfacets_same( array( 'present', 'eligible' ), array( $out['fresh']['presence'], $out['fresh']['eligibility'] ), 'The filtered body was not probed.' );
};

$tests['an_authentication_refusal_stops_the_probes'] = static function (): void {
	xf_products();
	$client           = new XF_Fake_Gateway( xf_catalogue() );
	$client->failures = array( 1 => new WP_Error( 'xfacets_gateway_unauthorized', 'x', array( 'status' => 401 ) ) );
	$out = xf_check( xf_record( xf_body() ), 'id', '42', $client );
	xfacets_count( 1, $client->bodies, 'Probes continued after a 401.' );
	xfacets_same( 'unknown', $out['verdict'], 'A 401 produced a conclusion.' );
};

$tests['a_reply_after_the_total_deadline_is_never_evidence'] = static function (): void {
	xf_products();
	foreach ( array( 1 => 'presence', 2 => 'eligibility', 3 => 'conditions' ) as $late => $step ) {
		$now              = 1000.0;
		$client           = new XF_Fake_Gateway( xf_catalogue() );
		$client->on_probe = static function ( int $index ) use ( &$now, $late ) {
			// The reply to this probe arrives 21 seconds into a 20-second budget.
			$now += $index === $late ? 21.0 : 0.01;
		};
		$out = xf_check( xf_record( xf_body() ), 'id', 1 === $late ? '44' : '42', $client, static function () use ( &$now ) { return $now; } );
		if ( 3 === $late ) {
			// The in-budget whole-query exclusion stands; only the late attribution is unknown.
			xfacets_same( array( 'query_excluded', array() ), array( $out['verdict'], $out['failures'] ), 'A late condition reply was used for attribution.' );
			xfacets_same( array( null, null, null, null ), array_column( $out['fresh']['conditions'], 'passes' ), 'Late condition results were used.' );
		} else {
			xfacets_same( 'unknown', $out['verdict'], 'A late ' . $step . ' reply produced a conclusion.' );
		}
		xfacets_false( $out['complete'], 'A late ' . $step . ' reply was complete.' );
		xfacets_true( in_array( 'budget_exhausted', $out['partial_reasons'], true ), 'A late ' . $step . ' reply was not reported as a budget limit.' );
		xfacets_same( 'late', $out['probes'][ $late - 1 ]['outcome'], 'The late ' . $step . ' probe was not marked late.' );
		xfacets_same( 'probe-' . $late . '-xxxx', $out['probes'][ $late - 1 ]['request_id'], 'The late ' . $step . ' probe lost its request ID.' );
		xfacets_count( $late, $client->bodies, 'Probes continued after the deadline (' . $step . ').' );
	}
	xfacets_same( array(), xf_check( xf_record( xf_body() ), 'id', '42' )['partial_reasons'], 'A within-budget diagnosis became partial.' );
};

xfacets_run( $tests, 'Query Debugger product diagnostics' );
