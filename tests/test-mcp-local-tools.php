<?php
/**
 * Site MCP server, WordPress-local tools (XFT-229): ability arguments and meta flags, input and
 * output schemas, fixed error codes, truncation, the leak scan over every output, no writes
 * outside the allowlist, the cached gateway status projection and the per-user budget.
 *
 * Synthetic data only. Readers run for real over stubbed WordPress functions; the Popular Facets
 * report reader, the facet order services and the synonym store are doubles (they have their own
 * suites), and the gateway client is a counting double.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'XFacets_VERSION', '0.1.23' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

final class WP_Term {
	public function __construct( public int $term_id, public string $slug, public string $name ) {}
}

$GLOBALS['xf_options']    = array();
$GLOBALS['xf_transients'] = array();
$GLOBALS['xf_writes']     = array();
$GLOBALS['xf_actions']    = array();
$GLOBALS['xf_caps']       = array( 'xfacets_read_site_config' => true );
$GLOBALS['xf_terms']      = array( 21 => array( 'phones', 'Phones &amp; tablets', 'en' ), 31 => array( 'telefone', 'Telefone', 'de' ) );

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function apply_filters( $hook, $value, ...$args ) { return 'xfacets_mcp_rate_limit' === $hook && isset( $GLOBALS['xf_rate_limit'] ) ? array( 'limit' => $GLOBALS['xf_rate_limit'] ) : $value; }
function do_action( $hook, ...$args ) { $GLOBALS['xf_actions'][] = $hook; }
function wp_strip_all_tags( $text ) { return trim( strip_tags( (string) $text ) ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_specialchars_decode( $value, $quotes = 0 ): string { return html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function current_user_can( $cap ): bool { return ! empty( $GLOBALS['xf_caps'][ $cap ] ); }
function get_current_user_id(): int { return 7; }
function wp_salt( $scheme = '' ) { return 'salt'; }
function wp_using_ext_object_cache() { return false; }
function get_option( $name, $default = false ) { return $GLOBALS['xf_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['xf_writes'][] = 'option:' . $name; $GLOBALS['xf_options'][ $name ] = $value; return true; }
function add_option( $name, $value = '', $deprecated = '', $autoload = null ) { $GLOBALS['xf_writes'][] = 'option:' . $name; return true; }
function delete_option( $name ) { $GLOBALS['xf_writes'][] = 'delete:' . $name; return true; }
function get_transient( $key ) { return $GLOBALS['xf_transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['xf_writes'][] = 'transient:' . $key; $GLOBALS['xf_transients'][ $key ] = $value; return true; }
function get_term( $id, $taxonomy ) {
	$term = $GLOBALS['xf_terms'][ $id ] ?? null;
	return 'product_cat' === $taxonomy && $term ? new WP_Term( (int) $id, $term[0], $term[1] ) : null;
}
// A Polylang catalogue with English (default) and German.
function pll_languages_list( $args = array() ) { return 'locale' === ( $args['fields'] ?? '' ) ? array( 'en_US', 'de_DE' ) : array( 'en', 'de' ); }
function pll_get_post_language( $id, $field = 'slug' ) { return 'en'; }
function pll_get_term_language( $term_id, $field = 'slug' ) { return $GLOBALS['xf_terms'][ $term_id ][2] ?? false; }
function pll_default_language( $field = 'slug' ) { return 'en'; }
function pll_translate_string( $string, $language ) { return 'de' === $language ? $string . ' (de)' : $string; }
function xfacets_get_default_filter_form_id() { return 84; }
function xfacets_get_filter_form( $id ) { return 84 === (int) $id ? $GLOBALS['xf_form'] : new XF_Form( 0, array() ); }
function xfacets_map_facet_source_value_to_key( $facet ) { return $facet->get_source_value(); }
function xfacets() { return $GLOBALS['xf_app']; }

final class XF_Facet {
	public function __construct( private array $row ) {}
	public function __call( $name, $args ) { return $this->row[ substr( $name, 4 ) ] ?? null; }
	public function get_title( $context = 'view' ) { return 'edit' === $context ? $this->row['title'] : 'ambient:' . $this->row['title']; }
	public function is_value_exclusion_enabled() { return $this->row['exclude'] ?? false; }
	public function is_swatches_enabled() { return $this->row['swatches'] ?? false; }
	public function get_effective_value_layout() { return $this->row['value_layout'] ?? 'list'; }
}

final class XF_Form {
	public function __construct( private int $id, private array $facets ) {}
	public function get_id() { return $this->id; }
	public function get_facets() { return $this->facets; }
}

function xf_facet( int $id, string $slug, array $extra = array() ): XF_Facet {
	return new XF_Facet(
		$extra + array(
			'id' => $id, 'slug' => $slug, 'title' => ucfirst( $slug ), 'type' => 'checkbox', 'display_type' => 'checkbox', 'source' => 'taxonomy',
			'source_value' => 'pa_' . $slug, 'show_when' => 'always', 'order' => $id, 'limit_visible_terms' => '', 'show_see_more' => false,
			'include_descendants' => false, 'context_source_facet' => 0,
		)
	);
}

final class XFacets_Facet_Usage_Report { const RANGES = array( 7, 30, 90 ); }

final class XFacets_Admin_Settings {
	public static function get_settings() { return array( 'general' => array( 'product' => array( 'filter_mode' => 'elastic-search' ) ) ); }
}

final class XFacets_Sync_State {
	public static array $stale = array( 'stale' => true, 'since' => 1790000000, 'affected' => 6000, 'reasons' => array( array( 'reason' => 'The term "Secret Supplier Term" (pa_brand) was edited.', 'affected' => 6000, 'at' => 1790000000 ) ) );
	public function get_sync_log() { return array( 'end_time_gmt' => 1790000000, 'running' => false, 'only_remaining' => false ); }
	public function get_stale_state() { return self::$stale; }
}

/** The managed assignment with every identifier the overview must not reveal. */
final class XFacets_Index_Slot_Assignment {
	public static ?self $current = null;
	public int $revision         = 5;
	public static function current(): ?self { return self::$current; }
	public function slot(): int { return 2; }
	public function role(): string { return 'secondary'; }
	public function index_mode(): string { return 'partitioned'; }
	public function requires_full_sync(): bool { return true; }
	public function revision(): int { return $this->revision; }
	public function product_index(): string { return 'xfs-12-slot-2-products'; }
	public function cache_server_id(): int { return 12; }
}
// The real class lives in this namespace; the readers import it from there.
class_alias( 'XFacets_Index_Slot_Assignment', 'XFacets\\Indexables\\XFacets_Index_Slot_Assignment' );

/** Counting double of the gateway client's status call. */
class XFacets_Gateway_Client {
	public int $calls = 0;
	/** @var array|WP_Error */
	public $result;
	public function status() { ++$this->calls; return $this->result; }
}

final class XFacets_Facet_Order_Manager {
	/** @var array|WP_Error */
	public static $scope = array();
	public static function scope_rows( array $context ) { return self::$scope; }
	public function state( array $rows, array $context ): array {
		return array( 'mode' => 'manual', 'version' => 4, 'updated_at' => '2026-10-01', 'source' => 'manual', 'order' => array( 2, 1, 3 ), 'pins' => array( 2 => 1, 99 => 3 ) );
	}
}

final class XFacets_Facet_Order_Visibility {
	/** @var int[]|WP_Error */
	public static $hidden = array( 3 );
	public static function hidden( array $context, array $rows ) { return self::$hidden; }
}

final class XFacets_Facet_Usage_Report_Reader {
	/** @var array|WP_Error */
	public static $result = array( 'state' => 'disabled' );
	public static array $calls = array();
	public static function read( string $language, int $category_id, int $range, ?int $form_id = null ) {
		self::$calls[] = array( $language, $category_id, $range );
		return self::$result;
	}
}

eval(
	'namespace XFacets\Datastores;
	final class XFacets_Synonym_Datastore {
		public function __construct( private $language = null ) {
			if ( ! \xfacets_is_active_catalog_language( (string) $language ) ) { throw new \InvalidArgumentException( "inactive" ); }
		}
		public function language() { return $this->language; }
		public static function get_languages() { return array( "en", "fr" ); }
		public function get_counts() { return "en" === $this->language ? array( "all" => 3, "active" => 1, "pending" => 1, "rejected" => 0, "disabled" => 1 ) : array( "all" => 0, "active" => 0, "pending" => 0, "rejected" => 0, "disabled" => 0 ); }
		public function get_deploy_state() {
			return "en" === $this->language
				? array( "state" => "error", "revision" => 5, "deployed_revision" => 4, "deployed_at" => "2026-10-01T00:00:00Z", "error" => "Deploy to https://es.internal:9200 with Bearer abc failed" )
				: array( "state" => "live", "revision" => 0, "deployed_revision" => 0, "deployed_at" => "", "error" => "" );
		}
	}'
);

require_once dirname( __DIR__ ) . '/includes/search/xfacets-catalog-language.php';
require_once dirname( __DIR__ ) . '/includes/facet-order/class-xfacets-facet-scope.php';
require_once dirname( __DIR__ ) . '/includes/controllers/class-xfacets-rest-traffic-guard.php';
foreach ( array( 'site-input', 'site-overview-reader', 'gateway-status-projection', 'filter-config-reader', 'category-order-reader', 'synonym-state-reader' ) as $file ) {
	require_once dirname( __DIR__ ) . '/includes/site-readers/class-xfacets-' . $file . '.php';
}
foreach ( array( 'settings', 'gate', 'access', 'envelope', 'rate-limiter', 'local-tools', 'server' ) as $file ) {
	require_once dirname( __DIR__ ) . '/includes/mcp/class-xfacets-mcp-' . $file . '.php';
}
require_once __DIR__ . '/lib/assertions.php';

const XF_TOOLS = array( 'xfacets/get-site-overview', 'xfacets/list-filters', 'xfacets/get-category-filter-order', 'xfacets/get-synonym-state', 'xfacets/get-popular-facets' );

function xf_reset(): void {
	$GLOBALS['xf_options']    = array();
	$GLOBALS['xf_transients'] = array();
	$GLOBALS['xf_writes']     = array();
	$GLOBALS['xf_actions']    = array();
	$GLOBALS['xf_caps']       = array( 'xfacets_read_site_config' => true );
	$GLOBALS['xf_now']        = 1793000000;
	unset( $GLOBALS['xf_rate_limit'] );
	$_SERVER['REMOTE_ADDR']   = '203.0.113.9';
	XFacets_Index_Slot_Assignment::$current = new XFacets_Index_Slot_Assignment();
	XFacets_Facet_Order_Manager::$scope     = array( array( 'id' => 1 ), array( 'id' => 2 ), array( 'id' => 3 ) );
	XFacets_Facet_Order_Visibility::$hidden = array( 3 );
	XFacets_Facet_Usage_Report_Reader::$result = array( 'state' => 'disabled' );
	XFacets_Facet_Usage_Report_Reader::$calls  = array();
	$GLOBALS['xf_form'] = new XF_Form(
		84,
		array(
			xf_facet( 1, 'color', array( 'title' => '<b>Colour</b> &amp; tone', 'swatches' => true, 'limit_visible_terms' => '5', 'show_see_more' => true ) ),
			xf_facet( 2, 'brand', array( 'exclude' => true ) ),
			xf_facet( 3, 'size', array( 'value_layout' => 'buttons' ) ),
			xf_facet( 4, 'category', array( 'source_value' => 'product_cat', 'show_when' => 'hidden', 'include_descendants' => true ) ),
		)
	);
	$client         = new XFacets_Gateway_Client();
	$client->result = xf_status();
	$GLOBALS['xf_app'] = (object) array( 'gateway_client' => $client );
}

function xf_status(): array {
	return array(
		'status' => 'ready', 'slot' => 2, 'revision' => 5, 'transport_ready' => true,
		'products' => array(
			'compatible' => true, 'document_count' => 40, 'exists' => true, 'write_reconciliation_required' => false, 'state' => 'connected',
			'languages' => array( array( 'language' => 'en', 'analyzer_profile' => 'en', 'state' => 'connected', 'document_count' => 30 ), array( 'language' => 'de', 'analyzer_profile' => 'de', 'state' => 'connected', 'document_count' => 10 ) ),
		),
	);
}

function xf_ready_report(): array {
	return array(
		'state'   => 'ready',
		'context' => array( 'range' => 30, 'lang' => 'en', 'form_id' => 84, 'category_id' => 21, 'form' => 'Filters', 'category' => 'Phones & tablets', 'no_category' => false ),
		'report'  => array(
			'state' => 'ok', 'range' => 30, 'window' => array( 'start' => '2026-09-26', 'end' => '2026-10-25' ), 'through' => '2026-10-25', 'missing_days' => 0,
			'stale' => false, 'status' => 'ok', 'revisions' => 1, 'revision' => 'abc', 'eligible_sessions' => 400, 'suggest' => true, 'min_sessions' => 100,
			'rows' => array(
				array( 'facet_id' => 2, 'title' => 'Brand', 'used_sessions' => 240, 'eligible_sessions' => 400, 'rate_bp' => 6000, 'status' => 'measured', 'partial' => false, 'hidden' => false, 'current_position' => 2, 'suggested_position' => 1 ),
				array( 'facet_id' => 1, 'title' => 'Colour', 'used_sessions' => 40, 'eligible_sessions' => 400, 'rate_bp' => 1000, 'status' => 'measured', 'partial' => false, 'hidden' => false, 'current_position' => 1, 'suggested_position' => 2 ),
				array( 'facet_id' => 3, 'title' => 'Size', 'used_sessions' => 0, 'eligible_sessions' => 0, 'rate_bp' => null, 'status' => 'not_measured', 'partial' => false, 'hidden' => true, 'current_position' => null, 'suggested_position' => null ),
			),
			'facets' => array(), 'current_order' => array( 1, 2, 3 ), 'suggested_order' => array( 2, 1, 3 ), 'hidden' => array( 3 ),
			'coverage' => array( 'complete_days' => 29, 'partial_days' => 0, 'provisional_today' => true, 'missing_days' => 0 ),
		),
		'order'   => array(),
	);
}

/** Execute one ability the way WordPress would after validating the input against its schema. */
function xf_call( string $name, array $input ) {
	$definition = XFacets_MCP_Local_Tools::definitions()[ $name ];
	$errors     = xf_schema_errors( $input, $definition['input_schema'] );
	if ( array() !== $errors ) {
		return new WP_Error( 'ability_invalid_input', implode( '; ', $errors ) );
	}
	xfacets_true( call_user_func( $definition['permission_callback'], $input ), 'The permission callback refused a capable user.' );
	$output = call_user_func( $definition['execute_callback'], $input );
	if ( ! is_wp_error( $output ) ) {
		xfacets_same( array(), xf_schema_errors( $output, $definition['output_schema'] ), $name . ' output does not match its output_schema.' );
	}

	return $output;
}

/**
 * The JSON-schema subset the abilities declare: type (incl. lists), enum, required, properties,
 * additionalProperties, items, maxItems, maxLength, pattern, minimum, maximum, maxProperties.
 *
 * @return string[] One line per violation.
 */
function xf_schema_errors( $value, array $schema, string $path = '$' ): array {
	$types = (array) ( $schema['type'] ?? array() );
	$match = array() === $types;
	foreach ( $types as $type ) {
		$match = $match || match ( $type ) {
			'object'  => is_array( $value ) && ( array() === $value || ! array_is_list( $value ) ),
			'array'   => is_array( $value ) && array_is_list( $value ),
			'string'  => is_string( $value ),
			'integer' => is_int( $value ),
			'number'  => is_int( $value ) || is_float( $value ),
			'boolean' => is_bool( $value ),
			'null'    => null === $value,
		};
	}
	if ( ! $match ) {
		return array( $path . ' is not ' . implode( '|', $types ) );
	}
	$errors = array();
	if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
		$errors[] = $path . ' is not in enum';
	}
	if ( is_string( $value ) ) {
		if ( isset( $schema['maxLength'] ) && mb_strlen( $value ) > $schema['maxLength'] ) {
			$errors[] = $path . ' is longer than ' . $schema['maxLength'];
		}
		if ( isset( $schema['pattern'] ) && 1 !== preg_match( '/' . $schema['pattern'] . '/', $value ) ) {
			$errors[] = $path . ' does not match ' . $schema['pattern'];
		}
	}
	if ( is_int( $value ) ) {
		if ( isset( $schema['minimum'] ) && $value < $schema['minimum'] ) {
			$errors[] = $path . ' is below ' . $schema['minimum'];
		}
		if ( isset( $schema['maximum'] ) && $value > $schema['maximum'] ) {
			$errors[] = $path . ' is above ' . $schema['maximum'];
		}
	}
	if ( is_array( $value ) && array_is_list( $value ) && in_array( 'array', $types, true ) ) {
		if ( ! isset( $schema['maxItems'] ) ) {
			$errors[] = $path . ' has no maxItems';
		} elseif ( count( $value ) > $schema['maxItems'] ) {
			$errors[] = $path . ' has more than ' . $schema['maxItems'] . ' items';
		}
		foreach ( $value as $index => $item ) {
			$errors = array_merge( $errors, xf_schema_errors( $item, (array) ( $schema['items'] ?? array() ), $path . '[' . $index . ']' ) );
		}
	} elseif ( is_array( $value ) && in_array( 'object', $types, true ) ) {
		if ( isset( $schema['maxProperties'] ) && count( $value ) > $schema['maxProperties'] ) {
			$errors[] = $path . ' has too many properties';
		}
		foreach ( (array) ( $schema['required'] ?? array() ) as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				$errors[] = $path . '.' . $key . ' is required';
			}
		}
		foreach ( $value as $key => $item ) {
			if ( isset( $schema['properties'][ $key ] ) ) {
				$errors = array_merge( $errors, xf_schema_errors( $item, $schema['properties'][ $key ], $path . '.' . $key ) );
			} elseif ( false === ( $schema['additionalProperties'] ?? true ) ) {
				$errors[] = $path . '.' . $key . ' is not allowed';
			}
		}
	}

	return $errors;
}

/**
 * AC6: keys and strings that must never reach an agent.
 *
 * @return string[] Findings.
 */
function xf_leaks( $value, string $path = '$' ): array {
	$keys     = array( '_source', '_index', '_id', 'token', 'bearer', 'gateway_url', 'url', 'nonce', 'licence_key', 'licence_secret', 'password' );
	$patterns = array( '/xfs-\d+-slot-\d/', '/https?:\/\//', '/Bearer /', '/Secret Supplier Term/', '/gateway\.example/', '/es\.internal/', '/raw gateway failure/' );
	$found    = array();
	if ( is_array( $value ) ) {
		foreach ( $value as $key => $item ) {
			if ( in_array( strtolower( (string) $key ), $keys, true ) ) {
				$found[] = $path . '.' . $key;
			}
			$found = array_merge( $found, xf_leaks( $item, $path . '.' . $key ) );
		}
	} elseif ( is_string( $value ) ) {
		foreach ( $patterns as $pattern ) {
			if ( 1 === preg_match( $pattern, $value ) ) {
				$found[] = $path . ' matches ' . $pattern;
			}
		}
	}

	return $found;
}

/** One successful call of every tool, for the leak scan and the write audit. */
function xf_run_all(): array {
	XFacets_Facet_Usage_Report_Reader::$result = xf_ready_report();
	$GLOBALS['xf_app']->gateway_client->result = new WP_Error( 'xfacets_gateway_request_failed', 'raw gateway failure at https://gateway.example with Bearer abc', array( 'status' => 403 ) );

	return array(
		'overview'  => xf_call( 'xfacets/get-site-overview', array() ),
		'filters'   => xf_call( 'xfacets/list-filters', array( 'language' => 'de' ) ),
		'order'     => xf_call( 'xfacets/get-category-filter-order', array( 'language' => 'en', 'category_id' => 21 ) ),
		'synonyms'  => xf_call( 'xfacets/get-synonym-state', array() ),
		'popular'   => xf_call( 'xfacets/get-popular-facets', array( 'language' => 'en', 'category_id' => 21, 'period_days' => 7 ) ),
	);
}

$tests = array();

$tests['ability_args_are_private_read_only_and_capability_gated'] = static function (): void {
	xf_reset();
	$definitions = XFacets_MCP_Local_Tools::definitions();
	xfacets_same( XF_TOOLS, array_keys( $definitions ), 'The local tool set changed.' );
	foreach ( $definitions as $name => $args ) {
		xfacets_same( 'xfacets', $args['category'], $name . ' is outside the xfacets category.' );
		xfacets_same(
			array( 'show_in_rest' => false, 'mcp' => array( 'public' => false ), 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
			$args['meta'],
			$name . ' meta flags changed.'
		);
		xfacets_false( array_key_exists( 'public', $args['meta'] ), $name . ' sets meta.public, which WordPress maps to REST.' );
		xfacets_same( array( 'XFacets_MCP_Access', 'ability_permission' ), $args['permission_callback'], $name . ' has another permission callback.' );
		xfacets_same( array( 'object', false ), array( $args['input_schema']['type'], $args['input_schema']['additionalProperties'] ), $name . ' accepts unknown input properties.' );
		xfacets_same( array( 'object', false ), array( $args['output_schema']['type'], $args['output_schema']['additionalProperties'] ), $name . ' output is not a closed envelope.' );
		xfacets_true( is_callable( $args['execute_callback'] ), $name . ' has no callable execute callback.' );
	}
	$GLOBALS['xf_caps'] = array( 'read' => true );
	xfacets_false( XFacets_MCP_Access::ability_permission(), 'A user without the capability passed the ability permission.' );
};

$tests['invalid_input_is_rejected_by_schema_or_fixed_codes'] = static function (): void {
	xf_reset();
	$schema_cases = array(
		array( 'xfacets/list-filters', array( 'language' => 'en', 'url' => 'x' ) ),
		array( 'xfacets/list-filters', array() ),
		array( 'xfacets/list-filters', array( 'language' => str_repeat( 'e', 13 ) ) ),
		array( 'xfacets/list-filters', array( 'language' => 'EN' ) ),
		array( 'xfacets/get-category-filter-order', array( 'language' => 'en', 'category_id' => 0 ) ),
		array( 'xfacets/get-category-filter-order', array( 'language' => 'en', 'category_id' => 2147483648 ) ),
		array( 'xfacets/get-popular-facets', array( 'language' => 'en', 'period_days' => 14 ) ),
		array( 'xfacets/get-popular-facets', array( 'language' => 'en', 'category_id' => -1 ) ),
		array( 'xfacets/get-site-overview', array( 'include_gateway' => 'yes' ) ),
		array( 'xfacets/get-synonym-state', array( 'language' => 'en', 'all' => true ) ),
	);
	foreach ( $schema_cases as $case ) {
		xfacets_error( xf_call( $case[0], $case[1] ), 'ability_invalid_input', $case[0] . ' accepted ' . json_encode( $case[1] ) . '.' );
	}

	$domain_cases = array(
		array( 'xfacets/list-filters', array( 'language' => 'fr' ), 'xfacets_site_unknown_language' ),
		array( 'xfacets/get-synonym-state', array( 'language' => 'it' ), 'xfacets_site_unknown_language' ),
		array( 'xfacets/get-category-filter-order', array( 'language' => 'en', 'category_id' => 999 ), 'xfacets_site_unknown_category' ),
		// A German category is not a category of the English catalogue.
		array( 'xfacets/get-category-filter-order', array( 'language' => 'en', 'category_id' => 31 ), 'xfacets_site_unknown_category' ),
		array( 'xfacets/get-popular-facets', array( 'language' => 'de', 'category_id' => 21 ), 'xfacets_site_unknown_category' ),
	);
	foreach ( $domain_cases as $case ) {
		$error = xf_call( $case[0], $case[1] );
		xfacets_error( $error, $case[2], $case[0] . ' did not refuse ' . json_encode( $case[1] ) . '.' );
		xfacets_not_contains( (string) ( $case[1]['language'] ?? '' ) . '"', $error->get_error_message(), 'An error message echoes the input.' );
	}
	xfacets_error( XFacets_Site_Input::period( 14 ), 'xfacets_site_invalid_period', 'An unsupported period passed.' );
	XFacets_Facet_Usage_Report_Reader::$result = new WP_Error( 'xfacets_facet_usage_read_failed', 'SELECT failed on wp_xfacets_facet_usage_daily' );
	xfacets_error( xf_call( 'xfacets/get-popular-facets', array( 'language' => 'en' ) ), 'xfacets_site_read_failed', 'A failed read was not a fixed error.' );
};

$tests['selection_validation_is_bounded_and_excludes_the_scope_category'] = static function (): void {
	xf_reset();
	$facets = array();
	foreach ( $GLOBALS['xf_form']->get_facets() as $facet ) {
		$facets[ $facet->get_slug() ] = $facet;
	}
	xfacets_same( array( 'color' => array( 'red', 'blue' ) ), XFacets_Site_Input::selection( array( 'color' => array( 'red', 'blue' ) ), $facets ), 'A valid selection changed.' );
	$bad = array(
		array( 'category' => array( 'phones' ) ),
		array( 'unknown' => array( 'x' ) ),
		array( 'color' => array( str_repeat( 'r', 101 ) ) ),
		array( 'color' => array_fill( 0, 21, 'red' ) ),
		array( 'color' => array( array( 'red' ) ) ),
		array( 'color' => 'red' ),
		array( 'Color' => array( 'red' ) ),
		array_fill_keys( array( 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k' ), array( 'x' ) ),
	);
	foreach ( $bad as $selection ) {
		xfacets_error( XFacets_Site_Input::selection( $selection, $facets ), 'xfacets_site_invalid_selection', 'Selection ' . json_encode( $selection ) . ' passed.' );
	}
};

$tests['overview_reports_semantics_and_caches_the_gateway_status'] = static function (): void {
	xf_reset();
	$client = $GLOBALS['xf_app']->gateway_client;
	$first  = xf_call( 'xfacets/get-site-overview', array() );
	xfacets_same( array( 'gateway', 'managed', array( 'en', 'de' ), 'en', 'polylang' ), array( $first['source'], $first['data']['engine_mode'], $first['data']['languages']['active'], $first['data']['languages']['default'], $first['data']['languages']['adapter'] ), 'The overview is wrong.' );
	xfacets_same( array( 'slot' => 2, 'role' => 'secondary', 'index_mode' => 'partitioned', 'full_sync_required' => true ), $first['data']['assignment'], 'The assignment projection changed.' );
	xfacets_same( array( 'full_sync_required', 'index_stale' ), $first['warnings'], 'Sync warnings are missing.' );
	xfacets_same( array( 'term_edited' ), $first['data']['sync']['stale_reasons'], 'Stale reasons are not codes.' );
	xfacets_same( array( 'ready', 40, 2 ), array( $first['data']['gateway']['status'], $first['data']['gateway']['document_count'], count( $first['data']['gateway']['languages'] ) ), 'The status projection is wrong.' );

	// Within the TTL the status is not fetched again; the envelope says how old it is.
	$GLOBALS['xf_transients'][ XFacets_Gateway_Status_Projection::TRANSIENT ]['at'] -= 20;
	$second = xf_call( 'xfacets/get-site-overview', array() );
	xfacets_same( array( 1, true, true ), array( $client->calls, in_array( $second['freshness']['cache_age_s'], array( 20, 21 ), true ), in_array( 'status_cached', $second['warnings'], true ) ), 'The cached status was not reused.' );

	// Another assignment revision or an expired entry is fetched again; failures are cached too.
	XFacets_Index_Slot_Assignment::$current->revision = 6;
	$client->result = new WP_Error( 'xfacets_gateway_transport_failed', 'The managed gateway could not be reached.' );
	$third = xf_call( 'xfacets/get-site-overview', array() );
	xfacets_same( array( 2, 'unavailable', 'gateway_unreachable', null ), array( $client->calls, $third['source'], $third['unavailable_reason'], $third['data']['gateway'] ), 'A gateway failure was not reported as unavailable.' );
	xfacets_same( 'managed', $third['data']['engine_mode'], 'The WordPress part was dropped with the gateway part.' );
	xf_call( 'xfacets/get-site-overview', array() );
	xfacets_same( 2, $client->calls, 'A failure was retried inside the TTL.' );

	$four = xf_call( 'xfacets/get-site-overview', array( 'include_gateway' => false ) );
	xfacets_same( array( 'wordpress', null, 2 ), array( $four['source'], $four['data']['gateway'], $client->calls ), 'include_gateway=false still read the gateway.' );

	foreach ( array( 'xfacets_gateway_request_failed' => 'gateway_rejected', 'xfacets_gateway_invalid_response' => 'gateway_invalid_response', 'xfacets_gateway_invalid_base_url' => 'gateway_invalid_response', 'xfacets_gateway_missing_assignment' => 'missing_assignment', 'xfacets_license_expired' => 'gateway_error' ) as $code => $reason ) {
		xfacets_same( $reason, XFacets_Gateway_Status_Projection::reason( new WP_Error( $code ) ), $code . ' maps to the wrong reason.' );
	}

	// Without an assignment nothing is fetched.
	XFacets_Index_Slot_Assignment::$current = null;
	$free = XFacets_Gateway_Status_Projection::get( $client );
	xfacets_same( array( 'unavailable', 'missing_assignment', 2 ), array( $free['source'], $free['unavailable_reason'], $client->calls ), 'A site without assignment asked the gateway.' );
};

$tests['the_status_fetch_spends_the_per_user_budget_only_on_a_cache_miss'] = static function (): void {
	xf_reset();
	add_filter_limit( 2 );
	$client = $GLOBALS['xf_app']->gateway_client;
	$clock  = static fn() => $GLOBALS['xf_now'];
	$admit  = array( 'XFacets_MCP_Rate_Limiter', 'consume' );
	foreach ( array( 0, 61, 122 ) as $step => $offset ) {
		$GLOBALS['xf_now'] = 1793000000 + $offset;
		$result            = XFacets_Gateway_Status_Projection::get( $client, $clock, $admit );
		XFacets_Gateway_Status_Projection::get( $client, $clock, $admit ); // A cache hit spends nothing.
		if ( 2 === $step ) {
			xfacets_same( array( 'unavailable', 'rate_limited', 2 ), array( $result['source'], $result['unavailable_reason'], $client->calls ), 'Call N+1 inside the window was not refused before the gateway.' );
			xfacets_true( 1 <= $result['retry_after_s'], 'A refusal has no retry_after_s.' );
		}
	}
};

/** Lower the MCP budget through the guard's policy filter for one test. */
function add_filter_limit( int $limit ): void {
	$GLOBALS['xf_rate_limit'] = $limit;
}

$tests['the_traffic_guard_keeps_the_ip_key_and_counts_a_subject_separately'] = static function (): void {
	xf_reset();
	$guard = new XFacets_REST_Traffic_Guard( 'xfacets_search_products', 'xfacets_search_products_circuit', 'xfacets_search_products_rate_limit', 'xfacets_search_products_circuit_breaker', array( 'limit' => 90 ) );
	$guard->consume_request_budget( null );
	$now    = time();
	$bucket = (int) floor( $now / 60 );
	$legacy = 'xfacets_rl_' . hash_hmac( 'sha256', 'xfacets_search_products|203.0.113.9|' . $bucket, 'salt' . gmdate( 'Y-m-d-H', $now ) );
	xfacets_same( array( $legacy ), array_keys( $GLOBALS['xf_transients'] ), 'A null subject changed the per-IP counter key.' );

	XFacets_MCP_Rate_Limiter::consume();
	$user = 'xfacets_rl_' . hash_hmac( 'sha256', 'xfacets_mcp|user:7|' . $bucket, 'salt' . gmdate( 'Y-m-d-H', $now ) );
	xfacets_true( isset( $GLOBALS['xf_transients'][ $user ] ), 'The MCP budget is not counted per user.' );
	xfacets_same( 2, count( $GLOBALS['xf_transients'] ), 'The per-user counter shares the per-IP one.' );
};

$tests['list_filters_translates_labels_and_reports_configuration_only'] = static function (): void {
	xf_reset();
	$en = xf_call( 'xfacets/list-filters', array( 'language' => 'en' ) );
	$de = xf_call( 'xfacets/list-filters', array( 'language' => 'de' ) );
	xfacets_same( array( 'color', 'brand', 'size', 'category' ), array_column( $en['data']['facets'], 'slug' ), 'Facets are not in configured order.' );
	xfacets_same( array( 'Colour & tone', 'Colour & tone (de)' ), array( $en['data']['facets'][0]['label'], $de['data']['facets'][0]['label'] ), 'Labels are not plain text in the requested language.' );
	xfacets_same( array( 'swatches' => true, 'see_more' => true, 'limit' => 5, 'key' => 'pa_color' ), array( 'swatches' => $en['data']['facets'][0]['flags']['swatches'], 'see_more' => $en['data']['facets'][0]['flags']['see_more'], 'limit' => $en['data']['facets'][0]['visible_term_limit'], 'key' => $en['data']['facets'][0]['source_key'] ), 'Facet configuration is wrong.' );
	xfacets_same( array( 'list', 'list', 'buttons', 'list' ), array_column( $en['data']['facets'], 'value_layout' ), 'The effective value layout is wrong.' );
	xfacets_same( array( 'wordpress', 'de', false ), array( $de['source'], $de['language'], $de['truncated'] ), 'The envelope is wrong.' );

	$many = array();
	for ( $i = 1; $i <= 130; $i++ ) {
		$many[] = xf_facet( $i, 'f' . $i, array( 'title' => str_repeat( 'x', 130 ) ) );
	}
	$GLOBALS['xf_form'] = new XF_Form( 84, $many );
	$cut = xf_call( 'xfacets/list-filters', array( 'language' => 'en' ) );
	xfacets_same( array( 128, true, true, 120 ), array( count( $cut['data']['facets'] ), $cut['truncated'], in_array( 'labels_truncated', $cut['warnings'], true ), mb_strlen( $cut['data']['facets'][0]['label'] ) ), 'A long list was not cut and flagged.' );
};

$tests['category_order_maps_ids_to_slugs_and_reports_why_a_scope_is_closed'] = static function (): void {
	xf_reset();
	$order = xf_call( 'xfacets/get-category-filter-order', array( 'language' => 'en', 'category_id' => 21 ) );
	xfacets_same(
		array( true, array( 'brand', 'color', 'size' ), 'manual', array( array( 'facet' => 'brand', 'position' => 1 ) ), array( 'size' ), true, array( 'id' => 21, 'name' => 'Phones & tablets' ), 4 ),
		array( $order['data']['scoped'], $order['data']['order'], $order['data']['source'], $order['data']['pins'], $order['data']['hidden'], $order['data']['hidden_known'], $order['data']['category'], $order['freshness']['local_revision'] ),
		'The category order is wrong.'
	);
	XFacets_Facet_Order_Visibility::$hidden = new WP_Error( 'xfacets_facet_order_visibility_unknown' );
	$unknown = xf_call( 'xfacets/get-category-filter-order', array( 'language' => 'en', 'category_id' => 21 ) );
	xfacets_same( array( array(), false ), array( $unknown['data']['hidden'], $unknown['data']['hidden_known'] ), 'An unknown visibility claimed hidden facets.' );
	foreach ( array( 'xfacets_facet_order_unscopable_form' => 'unscopable_form', 'xfacets_facet_order_unknown_form' => 'unknown_form', 'xfacets_facet_order_unknown_category' => 'unknown_category' ) as $code => $reason ) {
		XFacets_Facet_Order_Manager::$scope = new WP_Error( $code );
		$closed = xf_call( 'xfacets/get-category-filter-order', array( 'language' => 'en', 'category_id' => 21 ) );
		xfacets_same( array( false, $reason, array() ), array( $closed['data']['scoped'], $closed['data']['reason'], $closed['data']['order'] ), $code . ' is not reported as ' . $reason . '.' );
	}
};

$tests['synonym_state_is_local_codes_only'] = static function (): void {
	xf_reset();
	$all = xf_call( 'xfacets/get-synonym-state', array() );
	xfacets_same( array( 'en' ), array_column( $all['data']['languages'], 'language' ), 'A language without an active catalogue was listed.' );
	xfacets_same( array( 'failed', 3, false ), array( $all['data']['languages'][0]['deploy_state'], $all['data']['languages'][0]['counts']['all'], $all['data']['languages'][0]['verified_in_elasticsearch'] ), 'Synonym state is wrong.' );
	xfacets_same( array( 'local_record_only' ), $all['warnings'], 'Synonym state does not say it is a local record.' );
	$de = xf_call( 'xfacets/get-synonym-state', array( 'language' => 'de' ) );
	xfacets_same( array( 'de', 'never', 0 ), array( $de['data']['languages'][0]['language'], $de['data']['languages'][0]['deploy_state'], $de['data']['languages'][0]['counts']['all'] ), 'An active language without rules is not "never".' );
};

$tests['popular_facets_projects_aggregates_and_reports_disabled'] = static function (): void {
	xf_reset();
	$disabled = xf_call( 'xfacets/get-popular-facets', array( 'language' => 'en' ) );
	xfacets_same( array( array( 'state' => 'disabled', 'period_days' => 30, 'truncated' => false ), array( 'popular_facets_disabled' ), array( array( 'en', 0, 30 ) ) ), array( $disabled['data'], $disabled['warnings'], XFacets_Facet_Usage_Report_Reader::$calls ), 'Disabled Popular Facets or the No cat default is wrong.' );

	XFacets_Facet_Usage_Report_Reader::$result = xf_ready_report();
	$ready = xf_call( 'xfacets/get-popular-facets', array( 'language' => 'en', 'category_id' => 21, 'period_days' => 90 ) );
	xfacets_same( array( 'en', 21, 90 ), XFacets_Facet_Usage_Report_Reader::$calls[1], 'The report was read for another selection.' );
	xfacets_same(
		array( 'ready', 'ok', array( 'brand', 'color', 'size' ), array( 'brand', 'color', 'size' ), 6000, null, true ),
		array( $ready['data']['state'], $ready['data']['report_state'], array_column( $ready['data']['facets'], 'facet' ), $ready['data']['suggested_order'], $ready['data']['facets'][0]['rate_bp'], $ready['data']['facets'][2]['rate_bp'], $ready['data']['facets'][2]['hidden'] ),
		'The report projection is wrong.'
	);
	xfacets_false( isset( $ready['data']['facets'][0]['facet_id'] ) || isset( $ready['data']['order'] ) || isset( $ready['data']['revision'] ), 'Internal IDs or the order state leaked into the projection.' );
	XFacets_Facet_Usage_Report_Reader::$result = array( 'state' => 'no_facets', 'context' => array( 'category' => 'Phones & tablets' ) );
	xfacets_same( array( 'state' => 'no_facets', 'period_days' => 30, 'truncated' => false, 'category' => array( 'id' => 21, 'name' => 'Phones & tablets' ) ), xf_call( 'xfacets/get-popular-facets', array( 'language' => 'en', 'category_id' => 21 ) )['data'], 'A form without measurable facets is wrong.' );
};

$tests['no_output_leaks_infrastructure_or_free_text'] = static function (): void {
	xf_reset();
	foreach ( xf_run_all() as $tool => $output ) {
		xfacets_same( array(), xf_leaks( $output ), $tool . ' leaks.' );
	}
	// The scan itself catches what it is meant to catch.
	xfacets_count( 4, xf_leaks( array( 'url' => 'x', 'a' => 'xfs-12-slot-2-products', 'b' => 'see https://gateway.example' ) ), 'The leak scan misses a planted leak (the URL matches two patterns).' );
};

$tests['tools_write_nothing_outside_the_allowlist_and_fire_no_storefront_actions'] = static function (): void {
	xf_reset();
	xf_run_all();
	$writes = array_values( array_filter( $GLOBALS['xf_writes'], static fn( $write ) => 'transient:' . XFacets_Gateway_Status_Projection::TRANSIENT !== $write && ! str_starts_with( $write, 'transient:xfacets_rl_' ) ) );
	xfacets_same( array(), $writes, 'A tool wrote outside the allowlist.' );
	xfacets_same( array(), $GLOBALS['xf_actions'], 'A tool fired an action.' );
};

$tests['the_envelope_keeps_only_allowlisted_codes'] = static function (): void {
	$envelope = XFacets_MCP_Envelope::wrap( 'xfacets/x', 1, array(), array( 'source' => 'unavailable', 'unavailable_reason' => 'Connection refused by 10.0.0.1', 'warnings' => array( 'index_stale', 'free text', 'index_stale' ), 'engine' => 'direct' ) );
	xfacets_same( array( 'unavailable', 'gateway_error', array( 'index_stale' ), false ), array( $envelope['source'], $envelope['unavailable_reason'], $envelope['warnings'], isset( $envelope['engine'] ) ), 'The envelope passed free text or an unknown engine.' );
	xfacets_same( array(), xf_schema_errors( $envelope, XFacets_MCP_Envelope::schema( array( 'type' => 'object', 'maxProperties' => 0 ) ) ), 'The envelope does not match its own schema.' );
	xfacets_same( 'a < b & "c"', XFacets_MCP_Envelope::text( '<p>a &lt; b &amp; &quot;c&quot;</p>', 50 ), 'Text is not plain data.' );
	xfacets_same( 'abc', XFacets_MCP_Envelope::text( 'abcdef', 3 ), 'Text is not capped.' );
};

xfacets_run( $tests, 'site MCP local tools' );
