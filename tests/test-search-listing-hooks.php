<?php
/**
 * XFT-194 Batch B: `xfacets_facet_values`, `xfacets_after_product_search` and the
 * `xfacets_page_request` return guard, through the real listing path.
 *
 * Runs the production `XFacets_Page_Facets::query()`, `XFacets_Products_Datastore`, facet models
 * (refinement list, rating, range, search), bucket mappers, request readers in
 * `xfacets-functions.php` and `XFacets_Facet_Values_Filter`, with a real hook registry. Stubbed:
 * the managed query builder and the WordPress SQL engine (each resolves the catalogue-language
 * context once and records it on its result, as the gateway adapter and `XFacets_WP_Query` do —
 * those real capture sites are tested in test-gateway-client.php and
 * test-search-wp-fallback-exclusions.php — then returns a prepared result or `WP_Error`), settings,
 * the catalogue-language resolver (which counts its calls), Search Analytics, diagnostics (which
 * record nothing, as when disabled) and the swatch resolver (which adds one known swatch, so the
 * order "swatches, then the filter" and swatch preservation are observable). REST and page differ
 * only in the flag the REST controller passes; `xfacets_map_facets_to_ui()` is the payload of both
 * the first paint and the REST response.
 *
 * Run with: php tests/test-search-listing-hooks.php
 */

declare(strict_types=1);

namespace {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );

	require_once __DIR__ . '/lib/assertions.php';

	final class WP_Error {
		private $code;
		private $data;

		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code = $code;
			$this->data = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_data() {
			return $this->data;
		}
	}

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}

	// --- A small but real hook registry -------------------------------------------------------

	function xft_reset_hooks(): void {
		$GLOBALS['xft_hooks']   = array();
		$GLOBALS['xft_actions'] = array();
		$GLOBALS['xft_wrong']   = array();
		$GLOBALS['xft_order']   = array();
	}
	xft_reset_hooks();

	function add_filter( $name, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['xft_hooks'][ $name ][ $priority ][] = array( $callback, $accepted_args );

		return true;
	}

	function add_action( $name, $callback, $priority = 10, $accepted_args = 1 ) {
		return add_filter( $name, $callback, $priority, $accepted_args );
	}

	function has_filter( $name ) {
		return ! empty( $GLOBALS['xft_hooks'][ $name ] );
	}

	function apply_filters( $name, $value, ...$args ) {
		if ( empty( $GLOBALS['xft_hooks'][ $name ] ) ) {
			return $value;
		}
		$callbacks = $GLOBALS['xft_hooks'][ $name ];
		ksort( $callbacks );
		foreach ( $callbacks as $list ) {
			foreach ( $list as list( $callback, $accepted ) ) {
				$value = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, $accepted ) );
			}
		}

		return $value;
	}

	function do_action( $name, ...$args ) {
		$GLOBALS['xft_actions'][ $name ][] = $args;
		$GLOBALS['xft_order'][]            = $name;
		if ( empty( $GLOBALS['xft_hooks'][ $name ] ) ) {
			return;
		}
		$callbacks = $GLOBALS['xft_hooks'][ $name ];
		ksort( $callbacks );
		foreach ( $callbacks as $list ) {
			foreach ( $list as list( $callback, $accepted ) ) {
				$callback( ...array_slice( $args, 0, $accepted ) );
			}
		}
	}

	function _doing_it_wrong( $function, $message, $version ) {
		$GLOBALS['xft_wrong'][] = $function;
	}

	// --- WordPress/WooCommerce helpers ----------------------------------------------------------

	function __( $text, $domain = 'default' ) {
		return $text;
	}

	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}

	/** Core's behavior: script and style contents go with their tags. */
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text ) ) );
	}

	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}

	function absint( $value ) {
		return abs( (int) $value );
	}

	function sanitize_text_field( $value ) {
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
	}

	function wp_parse_args( $args, $defaults = array() ) {
		return array_merge( $defaults, (array) $args );
	}

	function get_query_var( $name ) {
		return '';
	}

	function current_user_can( $capability ) {
		return 'manage_woocommerce' === $capability && ! empty( $GLOBALS['xft_admin'] );
	}

	function wc_get_default_products_per_row() {
		return 4;
	}

	function wc_get_default_product_rows_per_page() {
		return 3;
	}

	/** The ambient language: the next queued answer, else `$GLOBALS['xft_language']`. Counted. */
	function xfacets_get_current_catalog_language_context( $adapter = null ) {
		++$GLOBALS['xft_language_calls'];

		return $GLOBALS['xft_language_queue'] ? array_shift( $GLOBALS['xft_language_queue'] ) : $GLOBALS['xft_language'];
	}

	/**
	 * What both real engines do with the language: resolve it once, fail with its error, and on
	 * success record the canonical language and locale on the result they return.
	 */
	function xft_engine_result( string $engine, $result ) {
		$context = xfacets_get_current_catalog_language_context();
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$result = is_callable( $result ) ? $result() : $result;
		if ( $result instanceof \XFacets\Models\CacheServers\XFacets_Cache_Server_Res ) {
			$result                  = clone $result;
			$result->search_language = is_string( $context['language'] ?? null ) ? $context['language'] : '';
			$result->search_locale   = is_string( $context['locale'] ?? null ) ? $context['locale'] : '';
		}

		return $result;
	}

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

	final class XFacets_Admin_Settings {
		public static function get_settings(): array {
			return array( 'general' => array( 'product' => array( 'filter_mode' => $GLOBALS['xft_filter_mode'] ) ) );
		}
	}

	/** Managed engine: returns `$GLOBALS['xft_managed']` and records the request it received. */
	final class XFT_Query_Builder {
		public function map_facets_to_server_req( $request ) {
			return $request;
		}

		public function map_aggs_for_server( $request ) {
			return $request;
		}

		public function query( $request, $diagnostic_id = null ) {
			$GLOBALS['xft_engine_requests'][] = array( 'managed', $request );

			return xft_engine_result( 'managed', $GLOBALS['xft_managed'] );
		}
	}

	function xfacets_factory_create_query_builder( $type ) {
		return new XFT_Query_Builder();
	}

	/** WordPress engine: returns `$GLOBALS['xft_wordpress']` and records the request it received. */
	final class XFacets_WP_Query {
		public function query( $request, $diagnostic_id = null, $fallback_reason = 'none' ) {
			$GLOBALS['xft_engine_requests'][] = array( 'wordpress', $request );

			return xft_engine_result( 'wordpress', $GLOBALS['xft_wordpress'] );
		}
	}

	final class XFacets_Search_Analytics_Runtime {
		private static $instance;

		public static function instance() {
			return self::$instance ??= new self();
		}

		public function candidate_from_request( $query, $page, $offset, $rest = false ) {
			return null;
		}

		public function record_response( $response ) {
			$GLOBALS['xft_order'][] = 'analytics';

			return true;
		}
	}

	/** Adds one known swatch, standing in for the real resolver tested elsewhere. */
	final class XFacets_Swatch_Resolver {
		const SWATCH = array( 'type' => 'color', 'color' => '#222222' );

		public static function decorate( $facets ) {
			$GLOBALS['xft_order'][] = 'swatches';
			foreach ( $facets as $facet ) {
				foreach ( $facet->values as $index => $row ) {
					if ( is_array( $row ) && 'Black' === ( $row['slug'] ?? null ) ) {
						$facet->values[ $index ]['swatch'] = self::SWATCH;
					}
				}
			}
		}
	}
}

namespace XFacets\Debug {
	final class XFacets_Search_Diagnostics {
		private static $instance;

		public static function instance() {
			return self::$instance ??= new self();
		}

		public function new_id(): string {
			return 'diagnostics-disabled';
		}

		public function open( $id, $context = array() ): void {}

		public function close( $id ): void {}
	}
}

namespace {
	$root = dirname( __DIR__ );
	require_once $root . '/includes/debug/class-xfacets-search-diagnostic-event.php';
	require_once $root . '/includes/enums/class-xfacets-abstract-splenum.php';
	require_once $root . '/includes/enums/class-xfacets-enum-facet-type.php';
	require_once $root . '/includes/enums/class-xfacets-enum-facet-display-type.php';
	require_once $root . '/includes/enums/class-xfacets-enum-facet-source.php';
	require_once $root . '/includes/enums/class-xfacets-enum-facet-source-value.php';
	require_once $root . '/includes/datastores/class-xfacets-facet-datastore.php';
	require_once $root . '/includes/models/cacheservers/class-xfacets-cache-server-req.php';
	require_once $root . '/includes/models/cacheservers/class-xfacets-cache-server-res.php';
	require_once $root . '/includes/models/class-xfacets-submitted-listing.php';
	require_once $root . '/includes/models/facets/class-xfacets-facet.php';
	require_once $root . '/includes/models/facets/class-xfacets-refinement-list-facet.php';
	require_once $root . '/includes/models/facets/class-xfacets-rating-facet.php';
	require_once $root . '/includes/models/facets/class-xfacets-range-facet.php';
	require_once $root . '/includes/models/facets/class-xfacets-search-facet.php';
	require_once $root . '/includes/mappings/xfacets-map-functions.php';
	require_once $root . '/includes/xfacets-functions.php';
	require_once $root . '/includes/search/class-xfacets-facet-context.php';
	require_once $root . '/includes/datastores/class-xfacets-products-datastore.php';
	require_once $root . '/includes/models/class-xfacets-facet-values-filter.php';
	require_once $root . '/includes/models/class-xfacets-page-facets.php';

	use XFacets\Models\CacheServers\XFacets_Cache_Server_Req;
	use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;
	use XFacets\Models\Facets\XFacets_Facet;
	use XFacets\Models\Facets\XFacets_Range_Facet;
	use XFacets\Models\Facets\XFacets_Rating_Facet;
	use XFacets\Models\Facets\XFacets_Refinement_List_Facet;
	use XFacets\Models\Facets\XFacets_Search_Facet;
	use XFacets\Models\XFacets_Facet_Values_Filter;
	use XFacets\Models\XFacets_Page_Facets;

	/** A facet of the given class with its stored properties. */
	function xft_facet( string $class, int $id, string $slug, string $type, string $display, string $source, string $field ): XFacets_Facet {
		$facet = new $class();
		$facet->set_id( $id );
		$facet->set_slug( $slug );
		$facet->set_title( ucfirst( $slug ) );
		$facet->set_type( $type );
		$facet->set_display_type( $display );
		$facet->set_source( $source );
		$facet->set_source_value( $field );
		$facet->set_form_id( 7 );

		return $facet;
	}

	/** The page's facets: meta values with numeric slugs, colours, rating, price range, search. */
	function xft_facets(): array {
		return array(
			'size'   => xft_facet( XFacets_Refinement_List_Facet::class, 11, 'size', 'refinement_list', 'checkbox', 'meta_field', 'size_code' ),
			'color'  => xft_facet( XFacets_Refinement_List_Facet::class, 12, 'color', 'refinement_list', 'radio', 'meta_field', 'colour' ),
			'rating' => xft_facet( XFacets_Rating_Facet::class, 13, 'rating', 'refinement_list', 'rating', 'woocommerce', 'rating' ),
			'price'  => xft_facet( XFacets_Range_Facet::class, 14, 'price', 'range', 'slider', 'woocommerce', 'price' ),
			'find'   => xft_facet( XFacets_Search_Facet::class, 15, 'find', 'search', 'search', 'search', 'search' ),
		);
	}

	/** An engine result whose buckets the facets read; WordPress returns counts as strings. */
	function xft_result( string $engine, int $count = 23, string $relation = 'eq' ): XFacets_Cache_Server_Res {
		$buckets = array(
			'size'   => array( '0' => 4, '1' => 3, '2' => 2, '01' => 1, 'XL' => 5 ),
			'color'  => array( 'Black' => 6, 'White' => 2 ),
			'rating' => array( 'rated-5' => 1, 'rated-4' => 2 ),
			'price'  => array( '10' => 1, '90' => 1 ),
			'stock'  => array( 'instock' => 7, 'outofstock' => 1, 'onbackorder' => 1 ),
		);
		$res = new XFacets_Cache_Server_Res();
		foreach ( $buckets as $slug => $rows ) {
			foreach ( $rows as $key => $doc_count ) {
				$res->aggregations['not_filtered'][ $slug ]['buckets'][] = array(
					'key'       => (string) $key,
					'doc_count' => 'wordpress' === $engine ? (string) $doc_count : $doc_count,
				);
			}
		}
		$res->count     = 'wordpress' === $engine ? (string) $count : $count;
		$res->count_rel = $relation;
		$res->items     = array( array( 'post_id' => 101 ), array( 'post_id' => 102 ) );
		if ( 'managed' === $engine ) {
			$res->managed_transport = true;
			$res->product_transport = 'gateway';
		}

		return $res;
	}

	/**
	 * Configure the environment for one listing query.
	 *
	 * @param string $route `managed`, `filter_mode`, `force_wp`, `http_error`, `transport_error`,
	 *                      `payload_error`, `managed_empty` or `both_fail`.
	 */
	function xft_env( string $route = 'managed', array $request = array() ): void {
		$_REQUEST                        = $request;
		$GLOBALS['xft_engine_requests']  = array();
		$GLOBALS['xft_admin']            = 'force_wp' === $route;
		$GLOBALS['xft_filter_mode']      = 'filter_mode' === $route ? 'wp-query' : 'elastic-search';
		$GLOBALS['xft_language']         = xft_language( 'en', 'en_US' );
		$GLOBALS['xft_language_queue']   = array();
		$GLOBALS['xft_language_calls']   = 0;
		$GLOBALS['xft_wordpress']        = xft_result( 'wordpress' );
		$GLOBALS['xft_managed']          = xft_result( 'managed' );
		if ( 'force_wp' === $route ) {
			$_REQUEST['force-wp'] = '1';
		}
		switch ( $route ) {
			case 'http_error':
				$GLOBALS['xft_managed'] = new WP_Error( 'xfacets_gateway_request_failed', '', array( 'status' => 503 ) );
				break;
			case 'transport_error':
				$GLOBALS['xft_managed'] = new WP_Error( 'xfacets_gateway_transport_failed', '' );
				break;
			case 'payload_error':
				$GLOBALS['xft_managed']                = xft_result( 'managed' );
				$GLOBALS['xft_managed']->payload_error = 'no_hits';
				break;
			case 'managed_empty':
				$GLOBALS['xft_managed'] = false;
				break;
			case 'both_fail':
				$GLOBALS['xft_managed']   = new WP_Error( 'xfacets_gateway_transport_failed', '' );
				$GLOBALS['xft_wordpress'] = new WP_Error( 'xfacets_invalid_current_catalog_language', '' );
				break;
		}
	}

	function xft_language( string $language, string $locale ): array {
		return array( 'adapter' => 'site', 'language' => $language, 'provider_language' => $language, 'locale' => $locale );
	}

	/** Run one real listing query; returns the page, its result and the UI payload. */
	function xft_query( string $surface = 'page', array $args = array(), ?array $facets = null ): array {
		$page         = new XFacets_Page_Facets();
		$page->facets = $facets ?? xft_facets();
		if ( 'rest' === $surface ) {
			$args['analytics_rest_request'] = true;
		}
		$result = $page->query( $args );

		return array(
			'page'   => $page,
			'result' => $result,
			'ui'     => is_wp_error( $result ) ? null : json_decode( json_encode( xfacets_map_facets_to_ui( $page->get_facets() ) ), true ),
		);
	}

	/** Reset hooks and the once-per-request warning state, as at the start of a new request. */
	function xft_new_request(): void {
		xft_reset_hooks();
		foreach ( array( XFacets_Page_Facets::class, XFacets_Facet_Values_Filter::class ) as $class ) {
			$property = new ReflectionProperty( $class, 'warned' );
			$property->setValue( null, is_array( $property->getValue() ) ? array() : false );
		}
	}

	function xft_slugs( array $ui, string $facet ): array {
		return array_column( $ui[ $facet ]['values'], 'slug' );
	}

	function xft_payloads(): array {
		return array_map( static fn( array $args ): array => $args[0], $GLOBALS['xft_actions']['xfacets_after_product_search'] ?? array() );
	}

	const XFT_ROUTES = array(
		'managed'         => array( 'managed', 'none' ),
		'filter_mode'     => array( 'wordpress', 'filter_mode' ),
		'force_wp'        => array( 'wordpress', 'force_wp' ),
		'http_error'      => array( 'wordpress', 'http_error' ),
		'transport_error' => array( 'wordpress', 'transport_error' ),
		'payload_error'   => array( 'wordpress', 'payload_error' ),
		'managed_empty'   => array( 'wordpress', 'transport_error' ),
	);

	$tests = array();

	$tests['hybrid_preserves_exact_lexical_facet_presentation_without_count_or_analytics_facts'] = static function (): void {
		xft_new_request(); xft_env();
		$lexical = xft_result( 'managed', 0 ); $lexical->search_language = 'en'; $lexical->search_locale = 'en_US';
		$ranking = array( 'result' => array( 'hits' => array( 'hits' => array( array( '_source' => array( 'post_id' => 101 ) ) ) ) ),
			'search' => array( 'mode' => 'hybrid', 'reason' => null, 'window' => array( 'limit' => 100, 'available' => 1, 'returned' => 1, 'has_more' => false, 'catalogue_total' => null ) ) );
		$GLOBALS['xft_managed'] = new \XFacets\Models\XFacets_Submitted_Listing( $ranking, $lexical, 0, 10 );
		$contexts = array();
		add_filter( 'xfacets_facet_values', static function ( $values, $facet, $context ) use ( &$contexts ) { $contexts[] = $context; return array_reverse( $values ); }, 10, 3 );
		$queried = xft_query( 'rest' );
		xfacets_same( null, $queried['result']->count, 'Hybrid acquired lexical catalogue zero.' );
		xfacets_count( 3, $contexts, 'Existing exact-facet presentation filter did not run.' );
		xfacets_same( 'managed', $contexts[0]['engine'], 'Wrong lexical facet engine.' );
		xfacets_same( 'en', $contexts[0]['language'], 'Wrong lexical facet language.' );
		xfacets_same( array(), xft_payloads(), 'An exact-count observer described hybrid results.' );
		xfacets_same( array( 'swatches' ), array_values( array_filter( $GLOBALS['xft_order'], static fn( $step ) => 'swatches' === $step || 'analytics' === $step || 'xfacets_after_page_facets_query' === $step ) ), 'Hybrid emitted legacy listing/analytics facts.' );
	};


	// --- xfacets_facet_values ------------------------------------------------------------------

	$tests['without_callbacks_and_with_identity_callbacks_the_output_is_unchanged'] = static function (): void {
		foreach ( array( 'managed', 'filter_mode' ) as $route ) {
			$request = array( 'f_size' => '2', 'f_color_excluded' => 'White' );
			xft_new_request();
			xft_env( $route, $request );
			$baseline = xft_query()['ui'];

			foreach ( array(
				'identity'    => static fn( $values ) => $values,
				'rebuilt'     => static fn( $values ) => array_map( static fn( $row ) => $row, array_values( $values ) ),
				'label_echo'  => static fn( $values ) => array_map( static fn( $row ) => array( 'slug' => $row['slug'], 'label' => $row['label'] ) + $row, $values ),
			) as $label => $callback ) {
				xft_new_request();
				xft_env( $route, $request );
				add_filter( 'xfacets_facet_values', $callback );
				xfacets_same( $baseline, xft_query()['ui'], "$route/$label: a callback that changes nothing changed the payload." );
			}
		}
	};

	$tests['labels_order_and_hiding_agree_on_page_and_rest_for_both_engines'] = static function (): void {
		$callback = static function ( array $values, array $facet ) {
			if ( 'size' !== $facet['slug'] ) {
				return $values;
			}
			$labels = array( '0' => 'Zero', '1' => 'One', '2' => 'Two', '01' => 'Oh-one' );
			$rows   = array();
			foreach ( array_reverse( $values ) as $row ) {
				if ( 'XL' === (string) $row['slug'] ) {
					continue;
				}
				$row['label'] = $labels[ (string) $row['slug'] ] ?? $row['label'];
				$rows[]       = $row;
			}

			return $rows;
		};

		$outputs = array();
		foreach ( array( 'managed', 'filter_mode', 'http_error' ) as $route ) {
			foreach ( array( 'page', 'rest' ) as $surface ) {
				xft_new_request();
				xft_env( $route );
				add_filter( 'xfacets_facet_values', $callback, 10, 2 );
				$run  = xft_query( $surface );
				$size = $run['page']->get_facets()['size']->values;

				xfacets_same( array( '01', 2, 1, 0 ), array_column( $size, 'slug' ), "$route/$surface: order or exact slug representation changed." );
				xfacets_same( array( 'Oh-one', 'Two', 'One', 'Zero' ), array_column( $size, 'label' ), "$route/$surface: labels were not applied." );
				$counts = 'managed' === $route ? array( 1, 2, 3, 4 ) : array( '1', '2', '3', '4' );
				xfacets_same( $counts, array_column( $size, 'count' ), "$route/$surface: counts were not kept as the engine returned them." );
				$outputs[ "$route/$surface" ] = array_map( static fn( $r ) => array( $r['slug'], $r['label'] ), $run['ui']['size']['values'] );
			}
		}
		xfacets_count( 1, array_unique( array_map( 'serialize', $outputs ) ), 'Page, REST, managed and WordPress disagree on labels or order.' );
	};

	$tests['callbacks_cannot_change_counts_slugs_swatches_or_add_fields'] = static function (): void {
		xft_new_request();
		xft_env();
		add_filter(
			'xfacets_facet_values',
			static function ( array $values ) {
				foreach ( $values as &$row ) {
					$row['count']    = 999;
					$row['swatch']   = array( 'type' => 'color', 'color' => '#ff0000' );
					$row['onclick']  = 'alert(1)';
					$row['label']    = 'L-' . $row['label'];
				}

				return $values;
			}
		);
		$color = xft_query()['page']->get_facets()['color']->values;

		xfacets_same(
			array(
				array( 'slug' => 'Black', 'label' => 'L-Black', 'count' => 6, 'swatch' => XFacets_Swatch_Resolver::SWATCH ),
				array( 'slug' => 'White', 'label' => 'L-White', 'count' => 2 ),
			),
			$color,
			'Engine-owned fields changed or a new field was added.'
		);
	};

	$tests['malformed_unknown_duplicate_rows_and_invalid_labels'] = static function (): void {
		xft_new_request();
		xft_env();
		add_filter(
			'xfacets_facet_values',
			static function ( array $values, array $facet ) {
				if ( 'size' !== $facet['slug'] ) {
					return $values;
				}

				return array(
					'not a row',
					array( 'label' => 'no slug' ),
					array( 'slug' => 1.0, 'label' => 'float slug' ),
					array( 'slug' => array( 1 ), 'label' => 'array slug' ),
					array( 'slug' => 'ghost', 'label' => 'Unknown value' ),
					array( 'slug' => '1', 'label' => '<b>One</b>  <script>x</script>' ),
					array( 'slug' => 1, 'label' => 'Duplicate' ),
					'XL' => array( 'slug' => 'XL', 'label' => str_repeat( 'é', 250 ) ),
					array( 'slug' => 2, 'label' => "\xff\xfe" ),
					array( 'slug' => 0, 'label' => '   ' ),
					array( 'slug' => '01', 'label' => 42 ),
				);
			},
			10,
			2
		);
		$size = xft_query()['page']->get_facets()['size']->values;

		xfacets_same( array( 1, 'XL', 2, 0, '01' ), array_column( $size, 'slug' ), 'Malformed, unknown or duplicate rows were kept, or valid rows were lost.' );
		xfacets_same( 'One', $size[0]['label'], 'Tags were not stripped, or the duplicate replaced the first label.' );
		xfacets_same( str_repeat( 'é', 200 ), $size[1]['label'], 'The label was not capped at 200 characters.' );
		xfacets_same( array( 2, 0, '01' ), array( $size[2]['label'], $size[3]['label'], $size[4]['label'] ), 'Invalid UTF-8, blank or non-string labels did not keep the original.' );
		xfacets_same( array(), $GLOBALS['xft_wrong'], 'A valid array return raised a warning.' );
	};

	$tests['non_array_return_keeps_rows_and_warns_once_per_request'] = static function (): void {
		xft_new_request();
		xft_env();
		$baseline = xft_query()['ui'];

		xft_new_request();
		xft_env();
		add_filter( 'xfacets_facet_values', static fn( $values ) => null );
		xfacets_same( $baseline, xft_query()['ui'], 'A null return changed the rows.' );
		xft_env();
		xft_query( 'rest' );
		xfacets_same( array( 'xfacets_facet_values' ), $GLOBALS['xft_wrong'], 'The invalid return did not warn exactly once in the request.' );
	};

	$tests['selected_and_excluded_rows_survive_in_original_order'] = static function (): void {
		foreach ( array( 'managed', 'filter_mode' ) as $route ) {
			xft_new_request();
			xft_env( $route, array( 'f_size' => '2,XL', 'f_size_excluded' => '0' ) );
			add_filter( 'xfacets_facet_values', static fn( $values, $facet ) => 'size' === $facet['slug'] ? array() : $values, 10, 2 );
			$run = xft_query();
			// Active rows come from the request, so their slugs are strings in current source.
			xfacets_same( array( '2', 'XL', '0' ), xft_slugs( $run['ui'], 'size' ), "$route: the empty customization lost an active row or kept an inactive one." );
			xfacets_same( array( array( '2', 'XL' ), array( '0' ) ), array( $run['ui']['size']['selected_values'], $run['ui']['size']['selected_values_excluded'] ), "$route: selections changed." );

			xft_new_request();
			xft_env( $route, array( 'f_size' => '2,XL', 'f_size_excluded' => '0' ) );
			add_filter(
				'xfacets_facet_values',
				static fn( $values, $facet ) => 'size' === $facet['slug'] ? array( array( 'slug' => 1, 'label' => 'One' ), array( 'slug' => 'XL', 'label' => 'Extra large' ) ) : $values,
				10,
				2
			);
			$size = xft_query()['page']->get_facets()['size']->values;
			xfacets_same( array( 1, 'XL', '2', '0' ), array_column( $size, 'slug' ), "$route: omitted active rows were not re-appended after the returned ones, in original order." );
			xfacets_same( 'Extra large', $size[1]['label'], "$route: a returned active row lost its label." );
		}
	};

	$tests['only_refinement_lists_run_with_a_scalar_descriptor_and_exact_context'] = static function (): void {
		xft_new_request();
		xft_env( 'managed', array( 'f_price' => '10,90' ) );
		$calls = array();
		add_filter(
			'xfacets_facet_values',
			static function ( $values, $facet, $context ) use ( &$calls ) {
				$calls[] = array( $facet, $context );

				return array();
			},
			10,
			3
		);
		$run = xft_query( 'rest' );

		xfacets_same( array( 'size', 'color', 'rating' ), array_map( static fn( $c ) => $c[0]['slug'], $calls ), 'A range or search facet ran the filter, or a refinement list did not.' );
		xfacets_same(
			array( 'id' => 11, 'form_id' => 7, 'slug' => 'size', 'type' => 'refinement_list', 'display_type' => 'checkbox', 'source' => 'meta_field', 'source_value' => 'size_code' ),
			$calls[0][0],
			'The facet descriptor is not the exact scalar array.'
		);
		xfacets_same(
			array( 'contract' => 1, 'surface' => 'rest', 'engine' => 'managed', 'language' => 'en', 'locale' => 'en_US', 'search_active' => false ),
			$calls[0][1],
			'The context is not the exact documented array.'
		);
		xfacets_same( array( 10, 90 ), $run['page']->get_facets()['price']->values, 'The range facet changed.' );
		xfacets_same( array(), $run['page']->get_facets()['find']->values, 'The search facet changed.' );
		xfacets_same( array(), $run['page']->get_facets()['rating']->values, 'The rating list (a refinement list) did not take the customization.' );
	};

	$tests['filter_runs_after_swatches_and_before_analytics_and_the_observer'] = static function (): void {
		xft_new_request();
		xft_env();
		add_filter(
			'xfacets_facet_values',
			static function ( $values ) {
				$GLOBALS['xft_order'][] = 'facet_values';

				return $values;
			}
		);
		xft_query();

		xfacets_same(
			array( 'xfacets_after_page_facets_query', 'swatches', 'facet_values', 'facet_values', 'facet_values', 'analytics', 'xfacets_after_product_search' ),
			$GLOBALS['xft_order'],
			'The listing steps ran in the wrong order.'
		);
	};

	// --- xfacets_after_product_search ------------------------------------------------------------

	$tests['observer_fires_once_with_the_executed_engine_and_reason'] = static function (): void {
		foreach ( XFT_ROUTES as $route => list( $engine, $reason ) ) {
			foreach ( array( 'page', 'rest' ) as $surface ) {
				xft_new_request();
				xft_env( $route );
				xft_query( $surface );
				$payloads = xft_payloads();

				xfacets_count( 1, $payloads, "$route/$surface: the observer did not fire exactly once." );
				xfacets_same( array( $surface, $engine, $reason ), array( $payloads[0]['surface'], $payloads[0]['engine'], $payloads[0]['fallback_reason'] ), "$route/$surface: wrong surface, engine or fallback reason." );
			}
		}
	};

	$tests['observer_payload_has_exactly_the_documented_scalar_keys'] = static function (): void {
		xft_new_request();
		xft_env( 'managed', array( 'f_page' => '3', 'f_sort' => 'price' ) );
		xft_query( 'rest' );

		xfacets_same(
			array(
				'contract'        => 1,
				'surface'         => 'rest',
				'engine'          => 'managed',
				'fallback_reason' => 'none',
				'count'           => 23,
				'count_relation'  => 'eq',
				'page'            => 3,
				'per_page'        => 12,
				'sort'            => 'price-asc',
				'language'        => 'en',
				'search_active'   => false,
			),
			xft_payloads()[0],
			'The payload differs from the exact documented keys, order, types or values.'
		);
	};

	$tests['zero_matches_count_relation_and_unresolved_language'] = static function (): void {
		xft_new_request();
		xft_env( 'filter_mode' );
		$GLOBALS['xft_wordpress'] = xft_result( 'wordpress', 0 );
		xft_query();
		$payload = xft_payloads()[0];
		xfacets_same( array( 0, 'eq', 'en', 'wordpress' ), array( $payload['count'], $payload['count_relation'], $payload['language'], $payload['engine'] ), 'Zero matches did not fire correctly.' );

		// The engine resolved a context without language/locale fields: report '', never a guess.
		xft_new_request();
		xft_env();
		$GLOBALS['xft_language'] = array( 'adapter' => 'custom' );
		$contexts                = array();
		add_filter(
			'xfacets_facet_values',
			static function ( $values, $facet, $context ) use ( &$contexts ) {
				$contexts[] = $context;

				return $values;
			},
			10,
			3
		);
		xft_query();
		xfacets_same( array( '', '' ), array( xft_payloads()[0]['language'], $contexts[0]['locale'] ), 'An unavailable language or locale was invented.' );

		// A language that does not resolve fails both engines, as in source: nothing fires.
		xft_new_request();
		xft_env();
		$GLOBALS['xft_language'] = new WP_Error( 'xfacets_invalid_current_catalog_language', '' );
		xfacets_true( is_wp_error( xft_query()['result'] ), 'An unresolved language did not fail the listing.' );
		xfacets_same( array(), xft_payloads(), 'The observer fired for a listing that failed on its language.' );

		foreach ( array( 'gte' => 'gte', '' => 'unknown', 'approx' => 'unknown' ) as $relation => $public ) {
			xft_new_request();
			xft_env();
			$GLOBALS['xft_managed'] = xft_result( 'managed', 10000, $relation );
			xft_query();
			xfacets_same( $public, xft_payloads()[0]['count_relation'], "Relation '$relation' was not reported as $public." );
		}
	};

	$tests['observer_does_not_fire_on_a_final_error_or_a_direct_datastore_probe'] = static function (): void {
		xft_new_request();
		xft_env( 'both_fail' );
		$calls = 0;
		add_filter(
			'xfacets_facet_values',
			static function ( $values ) use ( &$calls ) {
				++$calls;

				return $values;
			}
		);
		$run = xft_query( 'rest' );
		xfacets_true( is_wp_error( $run['result'] ), 'The fixture did not produce a final error.' );
		xfacets_same( array(), xft_payloads(), 'The observer fired although both engines failed.' );
		xfacets_same( 0, $calls, 'The values filter ran on a failed listing.' );

		xft_new_request();
		xft_env();
		$request         = new XFacets_Cache_Server_Req();
		$request->facets = xft_facets();
		( new \XFacets\Datastores\XFacets_Products_Datastore() )->get_products( $request );
		xfacets_same( array(), xft_payloads(), 'A direct datastore query (the visibility probe path) fired the observer.' );
	};

	$tests['effective_pagination_sort_and_request_filter_changes'] = static function (): void {
		$cases = array(
			'defaults'            => array( array(), array(), null, array( 1, 12, 'relevance-desc' ) ),
			'search sorts by relevance' => array( array( 'xfacets_q' => 'boots' ), array(), null, array( 1, 12, 'relevance-desc' ) ),
			'explicit sort wins'  => array( array( 'xfacets_q' => 'boots', 'f_sort' => 'latest-asc' ), array(), null, array( 1, 12, 'latest-asc' ) ),
			'page 2'              => array( array( 'f_page' => '2' ), array(), null, array( 2, 12, 'relevance-desc' ) ),
			'all products'        => array( array(), array( 'limit' => -1, 'offset' => 0 ), null, array( 1, -1, 'relevance-desc' ) ),
			'request filter'      => array(
				array( 'f_page' => '2' ),
				array(),
				static function ( $req ) {
					$req->limit  = 5;
					$req->offset = 10;
					$req->sort   = 'price';

					return $req;
				},
				array( 3, 5, 'price-desc' ),
			),
		);

		foreach ( $cases as $label => list( $request, $args, $filter, $expected ) ) {
			xft_new_request();
			xft_env( 'managed', $request );
			if ( $filter ) {
				add_filter( 'xfacets_page_request', $filter );
			}
			xft_query( 'page', $args );
			$payload = xft_payloads()[0];
			xfacets_same( $expected, array( $payload['page'], $payload['per_page'], $payload['sort'] ), "$label: page, per_page or sort is not what was executed." );
			$executed = $GLOBALS['xft_engine_requests'][0][1];
			xfacets_same( array( $executed->limit, $executed->sort ), array( $payload['per_page'], $payload['sort'] ), "$label: the payload disagrees with the request the engine received." );
		}
	};

	$tests['keywords_never_reach_the_payloads_even_through_a_search_facet'] = static function (): void {
		foreach ( array(
			'search bar'   => array( 'xfacets_q' => 'secret phrase' ),
			'search facet' => array( 'f_find' => 'hidden term' ),
		) as $label => $request ) {
			foreach ( array( 'managed', 'filter_mode' ) as $route ) {
				xft_new_request();
				xft_env( $route, $request );
				$contexts = array();
				add_filter(
					'xfacets_facet_values',
					static function ( $values, $facet, $context ) use ( &$contexts ) {
						$contexts[] = $context;

						return $values;
					},
					10,
					3
				);
				xft_query( 'rest' );
				$payload = xft_payloads()[0];
				$json    = json_encode( array( $payload, $contexts ) );

				xfacets_same( true, $payload['search_active'], "$label/$route: search_active is false." );
				xfacets_same( true, $contexts[0]['search_active'], "$label/$route: the values context says no search." );
				xfacets_not_contains( 'secret', $json, "$label/$route: the Search Bar keyword leaked." );
				xfacets_not_contains( 'hidden', $json, "$label/$route: the Search facet keyword leaked." );
				foreach ( $payload as $key => $value ) {
					xfacets_true( is_scalar( $value ), "$label/$route: $key is not scalar." );
				}
			}
		}
	};

	$tests['payload_is_a_copy_and_query_metadata_is_local'] = static function (): void {
		xft_new_request();
		xft_env();
		$seen = array();
		add_action(
			'xfacets_after_product_search',
			static function ( array $search ) {
				$search['count'] = -5;
				$search['engine'] = 'tampered';
			},
			5
		);
		add_action(
			'xfacets_after_product_search',
			static function ( array $search ) use ( &$seen ) {
				$seen[] = $search;
				if ( 1 === count( $seen ) ) {
					// A nested listing query from inside a callback, on another engine and page.
					xft_env( 'http_error', array( 'f_page' => '4' ) );
					$nested = xft_query( 'page' );
					$seen[] = array( 'nested_count' => (int) $nested['result']->count );
				}
			},
			10
		);
		$run = xft_query( 'rest' );

		xfacets_same( 23, (int) $run['result']->count, 'Changing the payload changed the result.' );
		xfacets_same( array( 'rest', 'managed', 'none', 23, 1 ), array( $seen[0]['surface'], $seen[0]['engine'], $seen[0]['fallback_reason'], $seen[0]['count'], $seen[0]['page'] ), 'A first callback\'s changes reached the next one.' );
		xfacets_same( array( 'page', 'wordpress', 'http_error', 4 ), array( $seen[1]['surface'], $seen[1]['engine'], $seen[1]['fallback_reason'], $seen[1]['page'] ), 'The nested query reported the outer query\'s metadata.' );

		xft_new_request();
		xft_env( 'payload_error' );
		$first = xft_query( 'page' );
		xft_env();
		$second = xft_query( 'rest' );
		$payloads = xft_payloads();
		xfacets_same( array( 'wordpress', 'managed' ), array( $payloads[0]['engine'], $payloads[1]['engine'] ), 'Successive queries shared engine metadata.' );
		xfacets_same( array( 'wordpress', 'managed' ), array( $first['result']->search_engine, $second['result']->search_engine ), 'The result metadata is not per query.' );
	};

	$tests['documented_examples_behave_as_described'] = static function (): void {
		xft_new_request();
		xft_env( 'http_error' );
		$facets          = xft_facets();
		$facets['stock'] = xft_facet( XFacets_Refinement_List_Facet::class, 16, 'stock', 'refinement_list', 'checkbox', 'meta_field', '_stock_status' );
		$logged          = array();

		// Example 1: readable labels for raw meta values.
		add_filter(
			'xfacets_facet_values',
			function ( array $values, array $facet ) {
				if ( 'meta_field' !== $facet['source'] || '_stock_status' !== $facet['source_value'] ) {
					return $values;
				}
				$labels = array(
					'instock'    => __( 'In stock', 'my-site' ),
					'outofstock' => __( 'Out of stock', 'my-site' ),
				);
				foreach ( $values as $index => $row ) {
					if ( isset( $labels[ (string) $row['slug'] ] ) ) {
						$values[ $index ]['label'] = $labels[ (string) $row['slug'] ];
					}
				}

				return $values;
			},
			10,
			2
		);

		// Example 2: a fixed size order, and one meaningless value hidden.
		add_filter(
			'xfacets_facet_values',
			function ( array $values, array $facet ) {
				if ( 'size' !== $facet['slug'] ) {
					return $values;
				}
				$rank = array_flip( array( 'XL', '2', '1', '0' ) );
				usort(
					$values,
					static fn( $a, $b ) => ( $rank[ (string) $a['slug'] ] ?? PHP_INT_MAX ) <=> ( $rank[ (string) $b['slug'] ] ?? PHP_INT_MAX )
				);

				return array_filter( $values, static fn( $row ) => '01' !== (string) $row['slug'] );
			},
			10,
			2
		);

		// Example 3: observe fallbacks without touching the listing.
		add_action(
			'xfacets_after_product_search',
			function ( array $search ) use ( &$logged ) {
				if ( 'none' !== $search['fallback_reason'] ) {
					$logged[] = 'XFacets served from WordPress: ' . $search['fallback_reason'];
				}
			}
		);

		$run = xft_query( 'page', array(), $facets );
		xfacets_same( array( 'In stock', 'Out of stock', 'onbackorder' ), array_column( $run['ui']['stock']['values'], 'label' ), 'Example 1 did not relabel.' );
		xfacets_same( array( 'XL', 2, 1, 0 ), xft_slugs( $run['ui'], 'size' ), 'Example 2 did not order and hide.' );
		xfacets_same( array( 'XFacets served from WordPress: http_error' ), $logged, 'Example 3 did not observe the fallback.' );
	};

	// --- Executed language and locale --------------------------------------------------------------

	$tests['reports_keep_the_executed_language_when_listeners_change_ambient_state_or_the_result'] = static function (): void {
		foreach ( array( 'managed', 'filter_mode' ) as $route ) {
			xft_new_request();
			xft_env( $route );
			$contexts = array();
			// An existing-hook listener switches the ambient language and tampers with the result.
			add_action(
				'xfacets_after_page_facets_query',
				static function ( $result ) {
					$GLOBALS['xft_language']            = xft_language( 'ro', 'ro_RO' );
					$result->search_language            = 'xx';
					$result->search_locale              = 'xx_XX';
					$result->search_engine              = 'tampered';
					$result->search_fallback_reason     = 'es_payload_error';
				}
			);
			add_filter(
				'xfacets_facet_values',
				static function ( $values, $facet, $context ) use ( &$contexts ) {
					$contexts[] = $context;

					return $values;
				},
				10,
				3
			);
			xft_query();
			$payload = xft_payloads()[0];
			$engine  = 'managed' === $route ? array( 'managed', 'none' ) : array( 'wordpress', 'filter_mode' );

			xfacets_same( array_merge( array( 'en' ), $engine ), array( $payload['language'], $payload['engine'], $payload['fallback_reason'] ), "$route: the observer reported ambient or tampered state instead of what executed." );
			xfacets_same( array( 'en', 'en_US', $engine[0] ), array( $contexts[0]['language'], $contexts[0]['locale'], $contexts[0]['engine'] ), "$route: the values context reported ambient or tampered state." );
		}
	};

	$tests['a_successful_fallback_reports_its_own_language_not_the_failed_attempt'] = static function (): void {
		foreach ( array( 'transport_error', 'http_error', 'payload_error' ) as $route ) {
			xft_new_request();
			xft_env( $route );
			// First resolution (the managed attempt) and second (the fallback) differ.
			$GLOBALS['xft_language_queue'] = array( xft_language( 'en', 'en_US' ), xft_language( 'de', 'de_DE' ) );
			xft_query( 'rest' );
			$payload = xft_payloads()[0];

			xfacets_same( array( 'wordpress', 'de' ), array( $payload['engine'], $payload['language'] ), "$route: the fallback reported the failed managed attempt's language." );
		}
	};

	$tests['the_extension_layer_adds_no_language_resolution'] = static function (): void {
		foreach ( array(
			'managed'         => 1,
			'filter_mode'     => 1,
			'transport_error' => 2,
			'payload_error'   => 2,
		) as $route => $engine_resolutions ) {
			foreach ( array( false, true ) as $with_callbacks ) {
				xft_new_request();
				xft_env( $route );
				if ( $with_callbacks ) {
					add_filter( 'xfacets_facet_values', static fn( $values ) => array_reverse( $values ) );
					add_action( 'xfacets_after_product_search', static function () {} );
				}
				xft_query();
				xfacets_same( $engine_resolutions, $GLOBALS['xft_language_calls'], "$route: the listing resolved the language more often than the engines did." );
				xfacets_count( 1, xft_payloads(), "$route: the lifecycle action did not fire (callbacks: " . var_export( $with_callbacks, true ) . ').' );
			}
		}
	};

	$tests['successive_and_nested_listings_keep_their_own_language'] = static function (): void {
		xft_new_request();
		xft_env();
		$seen = array();
		add_action(
			'xfacets_after_product_search',
			static function ( array $search ) use ( &$seen ) {
				$seen[] = $search['language'];
				if ( 1 === count( $seen ) ) {
					xft_env( 'filter_mode' );
					$GLOBALS['xft_language'] = xft_language( 'fr', 'fr_FR' );
					xft_query();
				}
			}
		);
		xft_query();
		xft_env();
		$GLOBALS['xft_language'] = xft_language( 'pt-br', 'pt_BR' );
		xft_query( 'rest' );

		xfacets_same( array( 'en', 'fr', 'pt-br' ), $seen, 'A nested or later listing reported another listing\'s language.' );
	};

	// --- xfacets_page_request return guard --------------------------------------------------------

	$tests['request_filter_wrong_returns_keep_the_original_request_and_warn_once'] = static function (): void {
		xft_new_request();
		foreach ( array( 'null' => null, 'string' => 'request', 'int' => 42, 'array' => array(), 'object' => new stdClass() ) as $label => $wrong ) {
			xft_env( 'managed', array( 'f_page' => '2' ) );
			$GLOBALS['xft_hooks']['xfacets_page_request'] = array();
			add_filter(
				'xfacets_page_request',
				static function ( $req ) use ( $wrong ) {
					$req->limit = 7;

					return $wrong;
				}
			);
			$run = xft_query();
			xfacets_true( $run['result'] instanceof XFacets_Cache_Server_Res, "$label: the listing failed." );
			$executed = $GLOBALS['xft_engine_requests'][0][1];
			xfacets_true( $executed instanceof XFacets_Cache_Server_Req, "$label: the engine did not receive the request object." );
			xfacets_same( 7, $executed->limit, "$label: the in-place change was undone." );
			xfacets_same( 12, $executed->offset, "$label: the original request was not the one executed." );
		}
		xfacets_same( array( 'xfacets_page_request' ), $GLOBALS['xft_wrong'], 'Wrong returns did not warn exactly once per request.' );
	};

	$tests['request_filter_valid_replacement_and_subclass_are_used'] = static function (): void {
		xft_new_request();
		xft_env();
		$replacement        = new class() extends XFacets_Cache_Server_Req {};
		$replacement->limit = 3;
		$replacement->facets = xft_facets();
		add_filter( 'xfacets_page_request', static fn( $req ) => $replacement );
		xft_query();
		xfacets_true( $GLOBALS['xft_engine_requests'][0][1] === $replacement, 'A valid replacement (a subclass) was not executed.' );
		xfacets_same( 3, xft_payloads()[0]['per_page'], 'The observer did not report the replacement request.' );
		xfacets_same( array(), $GLOBALS['xft_wrong'], 'A valid return warned.' );
	};

	xfacets_run( $tests, 'listing hook contract tests' );
}
