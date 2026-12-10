<?php
/**
 * Storefront Query Debugger: enablement, toolbar entry, dialog bootstrap and protected actions.
 *
 * @package XFacets/Controllers
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adapts the Query Debugger to WordPress.
 *
 * Enablement requires `manage_options` and the explicit `xfacets_debug=1` query parameter on the
 * storefront page, its REST refinements and the action route. The action route additionally
 * verifies the REST nonce, a signed receipt and a per-user rate limit. Run and Check product use
 * the plugin's existing gateway client; this is a WordPress browser handler, not a gateway or MCP
 * surface. Optional Query Monitor diagnostics are unaffected and not required.
 *
 * Nothing is persisted except the per-user action counter (a short transient).
 */
final class XFacets_Query_Debugger_Controller {

	/** Action route under `xfacets/v1`. */
	const ROUTE = '/debug/query';

	/**
	 * Largest action request: a receipt, whose JSON text is escaped once more inside the request,
	 * plus one edited body. Twice the receipt limit plus the edited-text limit.
	 */
	const MAX_INPUT_BYTES = 4194304;

	/** Run and Check product actions per user and minute. */
	const ACTIONS_PER_MINUTE = 6;

	/** Seconds a Run may spend, transport included. */
	const RUN_SECONDS = 20.0;

	/** Largest experiment result returned whole to the browser. */
	const MAX_RESULT_BYTES = 1048576;

	/** Hit IDs listed when an experiment result is too large to return whole. */
	const MAX_SUMMARY_IDS = 1000;

	/** @var XFacets_Gateway_Client|null Injected client, for tests. */
	private $client;

	/** @var callable Seconds as float. */
	private $clock;

	/** @var bool Whether the toolbar entry was added before the page content rendered. */
	private bool $toolbar_added = false;

	/**
	 * @param XFacets_Gateway_Client|null $client Gateway client; the plugin's own by default.
	 * @param callable|null               $clock  Seconds as float, for tests.
	 */
	public function __construct( $client = null, ?callable $clock = null ) {
		$this->client = $client;
		$this->clock  = $clock ?? static fn() => microtime( true );
	}

	/** Register hooks. */
	public function register(): void {
		XFacets_Query_Debugger::set_gate( array( __CLASS__, 'active' ) );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_action( 'template_redirect', array( $this, 'private_page' ) );
		add_action( 'admin_bar_menu', array( $this, 'toolbar' ), 110 );
		add_action( 'wp_footer', array( $this, 'toolbar_footer' ), 14 );
		add_action( 'wp_footer', array( $this, 'footer' ), 15 );
		add_action( 'woocommerce_shop_loop', array( 'XFacets_Query_Debugger', 'observe_loop_item' ), 1 );
		add_action( 'woocommerce_before_shop_loop_item', array( 'XFacets_Query_Debugger', 'observe_rendered_item' ), 1 );
		add_action( 'woocommerce_after_shop_loop', array( 'XFacets_Query_Debugger', 'observe_loop_end' ), 1 );
	}

	/**
	 * Whether the current request is an explicitly enabled request of an authorized user.
	 *
	 * Read on demand: on REST requests the cookie user is known only after nonce verification.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- enablement flag only; every action verifies a nonce.
		$flag = isset( $_GET[ XFacets_Query_Debugger::FLAG ] ) && is_string( $_GET[ XFacets_Query_Debugger::FLAG ] ) ? sanitize_key( wp_unslash( $_GET[ XFacets_Query_Debugger::FLAG ] ) ) : '';

		return '1' === $flag && is_user_logged_in() && current_user_can( XFacets_Query_Debugger::CAPABILITY );
	}

	/** Register the protected action route. */
	public function routes(): void {
		register_rest_route(
			'xfacets/v1',
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
	}

	/**
	 * Capability, explicit enablement and a valid REST nonce.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function permission( $request ) {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( self::active() && is_string( $nonce ) && false !== wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return true;
		}

		return new WP_Error( 'xfacets_debug_forbidden', __( 'Query Debugger is available only to administrators who enabled it on the storefront.', 'xfacets' ), array( 'status' => 403 ) );
	}

	/** Keep enabled pages out of page caches: they carry private query data. */
	public function private_page(): void {
		if ( ! self::active() ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard WordPress page-cache exclusion constant.
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
	}

	/**
	 * Toolbar entry under the WPXFacets menu on product listings.
	 *
	 * @param WP_Admin_Bar $bar Toolbar.
	 * @return void
	 */
	public function toolbar( $bar ): void {
		if ( is_admin() || ! current_user_can( XFacets_Query_Debugger::CAPABILITY ) || ( ! xfacets_owns_catalog_query() && empty( $GLOBALS['xfacets_used_search_facets'] ) ) ) {
			return;
		}
		$bar->add_node( $this->toolbar_node() );
		$this->toolbar_added = true;
	}

	/**
	 * Add the shortcut when a theme renders the listing after `wp_body_open`'s toolbar.
	 *
	 * Blocks, template helpers and theme hook elements can establish catalog ownership only
	 * while rendering the content. Core has already emitted the toolbar in that case, so adding
	 * another PHP node cannot update it. The late shortcut uses the same authorized node data,
	 * without loading the debugger or exposing a capture until it is explicitly enabled.
	 *
	 * @return void
	 */
	public function toolbar_footer(): void {
		if ( $this->toolbar_added || is_admin() || ! current_user_can( XFacets_Query_Debugger::CAPABILITY ) || ! is_admin_bar_showing() || ! did_action( 'wp_after_admin_bar_render' ) || ! xfacets_owns_catalog_query() ) {
			return;
		}

		$node = $this->toolbar_node();
		// The native renderer needs HTML-escaped labels; textContent needs plain translated text.
		$node['title'] = self::active() ? __( 'Open Query Debugger', 'xfacets' ) : __( 'Enable Query Debugger', 'xfacets' );
		wp_enqueue_script( 'xfacets-utils' );
		wp_add_inline_script(
			'xfacets-utils',
			'(function(node) {
				var id = "wp-admin-bar-" + node.id;
				var menu = document.querySelector("#wp-admin-bar-xfacets > .ab-sub-wrapper > .ab-submenu");
				if (!menu || document.getElementById(id)) { return; }
				var item = document.createElement("li");
				var link = document.createElement("a");
				item.id = id;
				item.setAttribute("role", "group");
				link.className = "ab-item";
				link.setAttribute("role", "menuitem");
				link.href = node.href;
				link.textContent = node.title;
				item.appendChild(link);
				menu.appendChild(item);
			})(' . wp_json_encode( $node, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ');'
		);
	}

	/** Shared shortcut data for early and late toolbar rendering. */
	private function toolbar_node(): array {
		return array(
			'id'     => 'xfacets-query-debugger',
			'parent' => XFacets_Admin_Bar::NODE_ID,
			'title'  => self::active() ? esc_html__( 'Open Query Debugger', 'xfacets' ) : esc_html__( 'Enable Query Debugger', 'xfacets' ),
			// Core escapes href when rendering; the late DOM shortcut needs an unescaped URL.
			'href'   => self::active() ? '#xfacets-query-debugger' : esc_url_raw( add_query_arg( XFacets_Query_Debugger::FLAG, '1' ) . '#xfacets-query-debugger' ),
		);
	}

	/** Mount point, receipt of the displayed listing and the panel bundle. */
	public function footer(): void {
		if ( ! self::active() || ( ! xfacets_owns_catalog_query() && empty( $GLOBALS['xfacets_used_search_facets'] ) ) ) {
			return;
		}
		$path = xfacets()->plugin_path() . '/assets/vue/dist/query-debugger.min.js';
		if ( ! file_exists( $path ) ) {
			return;
		}
		$language = xfacets_get_current_catalog_rest_language();
		$args     = array( XFacets_Query_Debugger::FLAG => '1' );
		if ( ! is_wp_error( $language ) && '' !== $language ) {
			$args['lang'] = $language;
		}
		$config = array(
			'receipt'     => XFacets_Query_Debugger::export_displayed(),
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'url'         => add_query_arg( $args, rest_url( 'xfacets/v1' . self::ROUTE ) ),
			'disable_url' => remove_query_arg( XFacets_Query_Debugger::FLAG ),
			'labels'      => self::labels(),
			'limits'      => array(
				'actions_per_minute' => self::ACTIONS_PER_MINUTE,
				'run_seconds'        => self::RUN_SECONDS,
				'probes'             => XFacets_Product_Diagnostics::MAX_PROBES,
				'probe_seconds'      => XFacets_Product_Diagnostics::MAX_SECONDS,
				'ttl'                => XFacets_Query_Debugger::TTL,
			),
		);
		wp_enqueue_style( 'xfacets-query-debugger', xfacets()->plugin_url() . '/assets/css/query-debugger.css', array(), XFacets_VERSION );
		wp_enqueue_script( 'xfacets-query-debugger', xfacets()->plugin_url() . '/assets/vue/dist/query-debugger.min.js', array(), XFacets_VERSION, true );
		wp_add_inline_script(
			'xfacets-query-debugger',
			'window.xfacets_debugger = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';',
			'before'
		);
		echo '<div id="xfacets-query-debugger"></div>';
	}

	/**
	 * Run a temporary body or check a product against a verified receipt.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle( $request ) {
		$permission = $this->permission( $request );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		$raw = (string) $request->get_body();
		if ( self::MAX_INPUT_BYTES < strlen( $raw ) ) {
			return new WP_Error( 'xfacets_debug_input', __( 'The request is too large.', 'xfacets' ), array( 'status' => 413 ) );
		}
		$data    = json_decode( $raw, true );
		$action  = is_array( $data ) ? ( $data['action'] ?? null ) : null;
		$receipt = is_array( $data ) ? ( $data['receipt'] ?? null ) : null;
		if ( ! in_array( $action, array( 'run', 'check' ), true ) || ! is_array( $receipt ) ) {
			return new WP_Error( 'xfacets_debug_input', __( 'The Query Debugger request is invalid. Reload the page.', 'xfacets' ), array( 'status' => 400 ) );
		}

		$record = XFacets_Query_Debugger::verify( $receipt['payload'] ?? null, $receipt['proof'] ?? null );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		$language = function_exists( 'xfacets_get_current_catalog_language' ) ? xfacets_get_current_catalog_language() : '';
		if ( '' === (string) ( $record['language'] ?? '' ) || is_wp_error( $language ) || $language !== $record['language'] ) {
			return new WP_Error( 'xfacets_debug_language', __( 'This capture has no catalogue language matching the current page. Reload the page in the language you are debugging.', 'xfacets' ), array( 'status' => 409 ) );
		}

		if ( 'run' === $action ) {
			$body = XFacets_Query_Debugger_Body::parse( $data['body'] ?? null );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			$rate = $this->consume_rate();
			return is_wp_error( $rate ) ? $rate : $this->respond( $this->run( $record, $body ) );
		}

		$kind  = $data['kind'] ?? null;
		$value = $data['value'] ?? null;
		if ( ! is_string( $kind ) || ! is_string( $value ) ) {
			return new WP_Error( 'xfacets_debug_identity', __( 'Choose ID or SKU and enter an exact value.', 'xfacets' ), array( 'status' => 400 ) );
		}
		$value = trim( $value );
		$rate  = $this->consume_rate();
		if ( is_wp_error( $rate ) ) {
			return $rate;
		}
		$identity = XFacets_Product_Diagnostics::resolve( $kind, $value );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}

		return $this->respond( ( new XFacets_Product_Diagnostics( $this->client() ) )->check( $record, $identity ) );
	}

	/**
	 * Submit the parsed body once through the scoped client, without any filter.
	 *
	 * @param array $record Verified receipt record the experiment belongs to.
	 * @param array $body   Parsed body.
	 * @return array
	 */
	private function run( array $record, array $body ): array {
		$client   = $this->client();
		$events   = array();
		$observer = static function ( string $event, array $data ) use ( &$events ): void {
			$events[ $event ] = $data + array( 'at' => microtime( true ) );
		};
		$started  = ( $this->clock )();
		$previous = $client->observe_search( $observer );
		try {
			$response = $client->debug_search( $body, $record['language'], self::RUN_SECONDS );
		} finally {
			$client->observe_search( $previous );
		}
		if ( ! is_wp_error( $response ) && ( $this->clock )() - $started > self::RUN_SECONDS ) {
			// Never mint an executed-experiment receipt from a reply outside the Run budget.
			$response = new WP_Error( 'xfacets_debug_budget', __( 'The diagnostic time budget is exhausted.', 'xfacets' ) );
		}

		$sent = isset( $events['sent'] );
		$out  = array(
			'action'           => 'run',
			'receipt_id'       => (string) $record['id'],
			'outcome'          => 'not_sent',
			'request_id'       => $events['received']['request_id'] ?? ( $events['sent']['request_id'] ?? null ),
			'http_status'      => isset( $events['received'] ) ? (int) $events['received']['status'] : null,
			'gateway_ms'       => $sent && isset( $events['received'] ) ? round( ( $events['received']['at'] - $events['sent']['at'] ) * 1000, 1 ) : null,
			'duration_ms'      => round( ( ( $this->clock )() - $started ) * 1000, 1 ),
			'took_ms'          => null,
			'executed_body'    => $sent ? $events['sent']['body'] : null,
			'error'            => null,
			'result'           => null,
			'result_truncated' => false,
			'receipt'          => null,
		);

		if ( is_wp_error( $response ) ) {
			$out['error']   = XFacets_Query_Debugger::error_summary( $response, $sent ) + array( 'message' => $response->get_error_message() );
			$status         = $out['error']['status'];
			$out['outcome'] = ! $sent ? 'not_sent' : ( is_int( $status ) && 400 <= $status && 500 > $status ? 'rejected' : 'failed' );
			return $out;
		}
		if ( ! $sent || ! is_string( $out['executed_body'] ) ) {
			// A response without an observed transmission is never presented as an executed body.
			$out['outcome'] = 'failed';
			$out['error']   = array(
				'code'       => 'xfacets_debug_unobserved',
				'status'     => null,
				'request_id' => null,
				'message'    => __( 'The transmitted body could not be observed.', 'xfacets' ),
			);
			return $out;
		}

		$result         = $response['result'];
		$hits           = $result['hits'];
		$ids            = array_map( static fn( $hit ) => (int) $hit['_source']['post_id'], $hits['hits'] );
		$out['outcome'] = 'executed';
		$out['took_ms'] = $result['took'];
		$encoded        = wp_json_encode( $result );
		if ( is_string( $encoded ) && self::MAX_RESULT_BYTES >= strlen( $encoded ) ) {
			$out['result'] = $result;
		} else {
			$out['result_truncated'] = true;
			$out['result']           = array(
				'took'      => $result['took'],
				'timed_out' => false,
				'hits'      => array(
					'total' => $hits['total'],
					'ids'   => array_slice( $ids, 0, self::MAX_SUMMARY_IDS ),
				),
			);
		}

		$context                           = XFacets_Query_Debugger::context();
		$from                              = is_int( $body['from'] ?? null ) ? $body['from'] : 0;
		$size                              = is_int( $body['size'] ?? null ) ? $body['size'] : 10;
		$experiment                        = array_merge(
			$record,
			$context,
			array(
				'kind'           => 'experiment',
				'id'             => wp_generate_uuid4(),
				// Chained experiments cannot keep a capture's context alive beyond its lineage limit.
				'origin_created' => (int) ( $record['origin_created'] ?? $record['created'] ),
				'parent'         => (string) ( $record['parent'] ?? $record['id'] ),
				'final'          => $out['executed_body'],
				'customized'     => null,
				'execution'      => array(
					'path'            => 'experiment',
					'served_by'       => 'managed',
					'fallback_reason' => 'none',
					'sent'            => true,
					'accepted'        => true,
					'request_id'      => $out['request_id'],
					'http_status'     => $out['http_status'],
					'gateway_ms'      => $out['gateway_ms'],
					'took_ms'         => $out['took_ms'],
					'error'           => null,
				),
				'result'         => array(
					'count'        => $hits['total']['value'],
					'relation'     => $hits['total']['relation'],
					'ids'          => array_slice( $ids, 0, XFacets_Query_Debugger::MAX_RESULT_IDS ),
					'ids_complete' => count( $ids ) <= XFacets_Query_Debugger::MAX_RESULT_IDS,
				),
				'render'         => array(
					'observed'     => false,
					'loop_ids'     => array(),
					'rendered_ids' => array(),
				),
			)
		);
		$experiment['selection']['offset'] = $from;
		$experiment['selection']['limit']  = $size;
		$experiment['selection']['page']   = $size > 0 ? intdiv( $from, $size ) + 1 : 1;
		$out['receipt']                    = XFacets_Query_Debugger::seal( $experiment );

		return $out;
	}

	/**
	 * Count one action against the per-user budget: at most six in any 60 seconds.
	 *
	 * The counter update is serialized per user with a database advisory lock. A database that
	 * cannot take advisory locks at all (NULL, for example a SQLite drop-in) still counts, without
	 * serialization; a lock held by a concurrent action is reported as busy.
	 *
	 * @return true|WP_Error
	 */
	private function consume_rate() {
		global $wpdb;
		$key  = 'xfacets_debug_rate_' . get_current_blog_id() . '_' . get_current_user_id();
		$lock = 'xfacets_debug_' . md5( $wpdb->prefix . $key );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL named lock for per-user rate counter serialization.
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $lock ) );
		if ( null !== $locked && '1' !== (string) $locked ) {
			return new WP_Error(
				'xfacets_debug_busy',
				__( 'Another Query Debugger action is being counted. Try again in a moment.', 'xfacets' ),
				array(
					'status'      => 429,
					'retry_after' => 1,
				)
			);
		}
		try {
			$now    = time();
			$stored = get_transient( $key );
			$recent = array_values( array_filter( is_array( $stored ) ? $stored : array(), static fn( $at ) => is_int( $at ) && $at > $now - MINUTE_IN_SECONDS && $at <= $now ) );
			if ( self::ACTIONS_PER_MINUTE <= count( $recent ) ) {
				$retry = max( 1, min( $recent ) + MINUTE_IN_SECONDS - $now );
				return new WP_Error(
					'xfacets_debug_rate_limited',
					/* translators: 1: actions per minute, 2: seconds to wait. */
					sprintf( __( 'Query Debugger allows %1$d actions per minute. Try again in %2$d seconds.', 'xfacets' ), self::ACTIONS_PER_MINUTE, $retry ),
					array(
						'status'      => 429,
						'retry_after' => $retry,
					)
				);
			}
			$recent[] = $now;
			set_transient( $key, $recent, MINUTE_IN_SECONDS + 1 );

			return true;
		} finally {
			if ( '1' === (string) $locked ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release MySQL named lock acquired above.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}

	/**
	 * @param array $data Response data.
	 * @return WP_REST_Response
	 */
	private function respond( array $data ): WP_REST_Response {
		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'private, no-store' );

		return $response;
	}

	/** @return XFacets_Gateway_Client */
	private function client() {
		if ( null === $this->client ) {
			$this->client = function_exists( 'xfacets' ) && xfacets()->gateway_client instanceof XFacets_Gateway_Client
				? xfacets()->gateway_client
				: new XFacets_Gateway_Client();
		}

		return $this->client;
	}

	/**
	 * Translated dialog strings, keyed by their English text as the Vue apps expect.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'Initial page'                                => __( 'Initial page', 'xfacets' ),
			/* translators: storefront search sequence number. */
			'Refinement #%d'                              => __( 'Refinement #%d', 'xfacets' ),
			'No capture'                                  => __( 'No capture', 'xfacets' ),
			'No managed slot'                             => __( 'No managed slot', 'xfacets' ),
			/* translators: managed index slot number. */
			'Slot %d'                                     => __( 'Slot %d', 'xfacets' ),
			'Prepared after xfacets_search_query_dsl, but not sent: the managed search stopped before transmission.' => __( 'Prepared after xfacets_search_query_dsl, but not sent: the managed search stopped before transmission.', 'xfacets' ),
			'The connection to the gateway failed; the gateway may not have received this body.' => __( 'The connection to the gateway failed; the gateway may not have received this body.', 'xfacets' ),
			'Sent, but the gateway did not return a usable result.' => __( 'Sent, but the gateway did not return a usable result.', 'xfacets' ),
			'Exact body sent to the gateway after xfacets_search_query_dsl. It differs from the generated body.' => __( 'Exact body sent to the gateway after xfacets_search_query_dsl. It differs from the generated body.', 'xfacets' ),
			'Exact body sent to the gateway. xfacets_search_query_dsl did not change it.' => __( 'Exact body sent to the gateway. xfacets_search_query_dsl did not change it.', 'xfacets' ),
			'Nothing was sent to the gateway for this listing, so there is no final body. The generated body was never executed.' => __( 'Nothing was sent to the gateway for this listing, so there is no final body. The generated body was never executed.', 'xfacets' ),
			'Built by the plugin before xfacets_search_query_dsl ran. The hook changed it before sending.' => __( 'Built by the plugin before xfacets_search_query_dsl ran. The hook changed it before sending.', 'xfacets' ),
			'Built by the plugin before xfacets_search_query_dsl ran. Identical to the final body.' => __( 'Built by the plugin before xfacets_search_query_dsl ran. Identical to the final body.', 'xfacets' ),
			'Captured text, values not re-encoded'        => __( 'Captured text, values not re-encoded', 'xfacets' ),
			'Same as the last run'                        => __( 'Same as the last run', 'xfacets' ),
			'Same as the last attempt, which was not executed' => __( 'Same as the last attempt, which was not executed', 'xfacets' ),
			'Edited, not run yet'                         => __( 'Edited, not run yet', 'xfacets' ),
			'Wait for the current action to finish'       => __( 'Wait for the current action to finish', 'xfacets' ),
			'Wait for the storefront search to finish'    => __( 'Wait for the storefront search to finish', 'xfacets' ),
			'Run and Check product need a capture of the listing on screen' => __( 'Run and Check product need a capture of the listing on screen', 'xfacets' ),
			'This capture can no longer be used. Reload the page.' => __( 'This capture can no longer be used. Reload the page.', 'xfacets' ),
			'This capture is older than five minutes. Reload the page or repeat the refinement.' => __( 'This capture is older than five minutes. Reload the page or repeat the refinement.', 'xfacets' ),
			'Copied to the clipboard.'                    => __( 'Copied to the clipboard.', 'xfacets' ),
			'Copy failed. Select the text and copy it manually.' => __( 'Copy failed. Select the text and copy it manually.', 'xfacets' ),
			'Experiment finished.'                        => __( 'Experiment finished.', 'xfacets' ),
			'Product check finished.'                     => __( 'Product check finished.', 'xfacets' ),
			'The body is not valid JSON.'                 => __( 'The body is not valid JSON.', 'xfacets' ),
			'Keyword'                                     => __( 'Keyword', 'xfacets' ),
			'Custom clause'                               => __( 'Custom clause', 'xfacets' ),
			'The evidence is not sufficient for a conclusion.' => __( 'The evidence is not sufficient for a conclusion.', 'xfacets' ),
			/* translators: capture name. */
			'New capture: %s.'                            => __( 'New capture: %s.', 'xfacets' ),
			'Query Debugger'                              => __( 'Query Debugger', 'xfacets' ),
			'Searching'                                   => __( 'Searching', 'xfacets' ),
			'Resize Query Debugger'                       => __( 'Resize Query Debugger', 'xfacets' ),
			/* translators: panel height in percent. */
			'%d%% of the window height'                   => __( '%d%% of the window height', 'xfacets' ),
			'Query Debugger views'                        => __( 'Query Debugger views', 'xfacets' ),
			'Request'                                     => __( 'Request', 'xfacets' ),
			'Playground'                                  => __( 'Playground', 'xfacets' ),
			'Check product'                               => __( 'Check product', 'xfacets' ),
			'edited, not run'                             => __( 'edited, not run', 'xfacets' ),
			'Restore panel height'                        => __( 'Restore panel height', 'xfacets' ),
			'Expand panel'                                => __( 'Expand panel', 'xfacets' ),
			'Restore panel'                               => __( 'Restore panel', 'xfacets' ),
			'Minimize panel'                              => __( 'Minimize panel', 'xfacets' ),
			'Close Query Debugger'                        => __( 'Close Query Debugger', 'xfacets' ),
			'Close (Esc)'                                 => __( 'Close (Esc)', 'xfacets' ),
			/* translators: storefront search sequence number. */
			'Searching · #%d'                             => __( 'Searching · #%d', 'xfacets' ),
			'The final body differs from the generated body: xfacets_search_query_dsl changed it.' => __( 'The final body differs from the generated body: xfacets_search_query_dsl changed it.', 'xfacets' ),
			'Customized by hook'                          => __( 'Customized by hook', 'xfacets' ),
			'Receipt expired'                             => __( 'Receipt expired', 'xfacets' ),
			/* translators: gateway request ID. */
			'Copy request ID %s'                          => __( 'Copy request ID %s', 'xfacets' ),
			'Copy request ID'                             => __( 'Copy request ID', 'xfacets' ),
			'Not sent to the gateway'                     => __( 'Not sent to the gateway', 'xfacets' ),
			'total'                                       => __( 'total', 'xfacets' ),
			'products'                                    => __( 'products', 'xfacets' ),
			'Changes and saves nothing'                   => __( 'Changes and saves nothing', 'xfacets' ),
			'Turn off'                                    => __( 'Turn off', 'xfacets' ),
			'Fewer details'                               => __( 'Fewer details', 'xfacets' ),
			'Details'                                     => __( 'Details', 'xfacets' ),
			'Searching… the capture will update when the newest results are displayed.' => __( 'Searching… the capture will update when the newest results are displayed.', 'xfacets' ),
			'The newest refinement failed. The products on screen, and this capture, still belong to the previous selection.' => __( 'The newest refinement failed. The products on screen, and this capture, still belong to the previous selection.', 'xfacets' ),
			'The newest refinement was refused before any search ran (rate limit or temporary protection).' => __( 'The newest refinement was refused before any search ran (rate limit or temporary protection).', 'xfacets' ),
			'This capture is too large to carry to the browser without shortening it, so it is not shown.' => __( 'This capture is too large to carry to the browser without shortening it, so it is not shown.', 'xfacets' ),
			'No capture is available for the products on screen. Reload the page with the Query Debugger enabled.' => __( 'No capture is available for the products on screen. Reload the page with the Query Debugger enabled.', 'xfacets' ),
			'This capture is older than five minutes. Run and Check product are disabled until the listing is captured again.' => __( 'This capture is older than five minutes. Run and Check product are disabled until the listing is captured again.', 'xfacets' ),
			'Reload page'                                 => __( 'Reload page', 'xfacets' ),
			'This result belongs to an older selection and was discarded.' => __( 'This result belongs to an older selection and was discarded.', 'xfacets' ),
			'Selection'                                   => __( 'Selection', 'xfacets' ),
			'Includes'                                    => __( 'Includes', 'xfacets' ),
			'Excludes'                                    => __( 'Excludes', 'xfacets' ),
			'No facet is selected.'                       => __( 'No facet is selected.', 'xfacets' ),
			'Sort'                                        => __( 'Sort', 'xfacets' ),
			'Page'                                        => __( 'Page', 'xfacets' ),
			'per page'                                    => __( 'per page', 'xfacets' ),
			'Execution'                                   => __( 'Execution', 'xfacets' ),
			'Served by'                                   => __( 'Served by', 'xfacets' ),
			'Request ID'                                  => __( 'Request ID', 'xfacets' ),
			'Slot and language'                           => __( 'Slot and language', 'xfacets' ),
			'Timing'                                      => __( 'Timing', 'xfacets' ),
			'gateway'                                     => __( 'gateway', 'xfacets' ),
			'Elasticsearch'                               => __( 'Elasticsearch', 'xfacets' ),
			'Products'                                    => __( 'Products', 'xfacets' ),
			'at least'                                    => __( 'at least', 'xfacets' ),
			'Customized by xfacets_search_query_dsl'      => __( 'Customized by xfacets_search_query_dsl', 'xfacets' ),
			'Not applicable: nothing was sent'            => __( 'Not applicable: nothing was sent', 'xfacets' ),
			'Warnings and errors'                         => __( 'Warnings and errors', 'xfacets' ),
			'Technical code'                              => __( 'Technical code', 'xfacets' ),
			'Body to show'                                => __( 'Body to show', 'xfacets' ),
			'Nothing was sent, so there is no final body' => __( 'Nothing was sent, so there is no final body', 'xfacets' ),
			'Final body · sent'                           => __( 'Final body · sent', 'xfacets' ),
			'Generated · before hook'                     => __( 'Generated · before hook', 'xfacets' ),
			/* translators: 1: number of lines, 2: size in KiB. */
			'%1$d lines · %2$s KiB'                       => __( '%1$d lines · %2$s KiB', 'xfacets' ),
			'Copied'                                      => __( 'Copied', 'xfacets' ),
			'Copy'                                        => __( 'Copy', 'xfacets' ),
			'Edit in Playground'                          => __( 'Edit in Playground', 'xfacets' ),
			'Final body sent to the gateway (after xfacets_search_query_dsl)' => __( 'Final body sent to the gateway (after xfacets_search_query_dsl)', 'xfacets' ),
			'Generated body (before xfacets_search_query_dsl)' => __( 'Generated body (before xfacets_search_query_dsl)', 'xfacets' ),
			'Display shortened. The full text is used by Run and Copy.' => __( 'Display shortened. The full text is used by Run and Copy.', 'xfacets' ),
			/* translators: 1: capture the draft was based on, 2: current capture. */
			'Only your draft text was kept. It was based on %1$s; the experiment and product check of earlier captures were cleared. Run uses %2$s.' => __( 'Only your draft text was kept. It was based on %1$s; the experiment and product check of earlier captures were cleared. Run uses %2$s.', 'xfacets' ),
			'Load current capture'                        => __( 'Load current capture', 'xfacets' ),
			'Experiment body (JSON)'                      => __( 'Experiment body (JSON)', 'xfacets' ),
			/* translators: capture name. */
			'Runs once against %s, without xfacets_search_query_dsl; the listing never changes.' => __( 'Runs once against %s, without xfacets_search_query_dsl; the listing never changes.', 'xfacets' ),
			'Run (Ctrl+Enter)'                            => __( 'Run (Ctrl+Enter)', 'xfacets' ),
			'Running…'                                    => __( 'Running…', 'xfacets' ),
			'Run experiment'                              => __( 'Run experiment', 'xfacets' ),
			'Reset to captured body'                      => __( 'Reset to captured body', 'xfacets' ),
			'runs'                                        => __( 'runs', 'xfacets' ),
			'Experiment result'                           => __( 'Experiment result', 'xfacets' ),
			'Waiting for the gateway…'                    => __( 'Waiting for the gateway…', 'xfacets' ),
			'No experiment yet'                           => __( 'No experiment yet', 'xfacets' ),
			'Edit the body, then run it once through the managed gateway.' => __( 'Edit the body, then run it once through the managed gateway.', 'xfacets' ),
			'The result appears here and stays separate from the storefront listing.' => __( 'The result appears here and stays separate from the storefront listing.', 'xfacets' ),
			'Not the storefront listing'                  => __( 'Not the storefront listing', 'xfacets' ),
			'Based on capture'                            => __( 'Based on capture', 'xfacets' ),
			'Hits'                                        => __( 'Hits', 'xfacets' ),
			/* translators: 1: total hits, 2: hits returned. */
			'%1$s total · %2$s returned'                  => __( '%1$s total · %2$s returned', 'xfacets' ),
			'The result was larger than 1 MiB, so only the totals and hit IDs are shown.' => __( 'The result was larger than 1 MiB, so only the totals and hit IDs are shown.', 'xfacets' ),
			'Experiment hits'                             => __( 'Experiment hits', 'xfacets' ),
			'The experiment returned no hits.'            => __( 'The experiment returned no hits.', 'xfacets' ),
			'Hits show only the sanitized _source fields the body requested; product names are not looked up.' => __( 'Hits show only the sanitized _source fields the body requested; product names are not looked up.', 'xfacets' ),
			'The gateway answered with a refusal, so nothing was executed.' => __( 'The gateway answered with a refusal, so nothing was executed.', 'xfacets' ),
			'No result was returned. This is not a result and cannot be checked against.' => __( 'No result was returned. This is not a result and cannot be checked against.', 'xfacets' ),
			'Nothing reached the gateway.'                => __( 'Nothing reached the gateway.', 'xfacets' ),
			'Aggregations'                                => __( 'Aggregations', 'xfacets' ),
			'no buckets'                                  => __( 'no buckets', 'xfacets' ),
			'Sanitized response JSON'                     => __( 'Sanitized response JSON', 'xfacets' ),
			'Body submitted'                              => __( 'Body submitted', 'xfacets' ),
			'Body (not executed)'                         => __( 'Body (not executed)', 'xfacets' ),
			'Identify the product by'                     => __( 'Identify the product by', 'xfacets' ),
			'Identifier type'                             => __( 'Identifier type', 'xfacets' ),
			'Product ID'                                  => __( 'Product ID', 'xfacets' ),
			'SKU'                                         => __( 'SKU', 'xfacets' ),
			'Check against'                               => __( 'Check against', 'xfacets' ),
			'Captured storefront request'                 => __( 'Captured storefront request', 'xfacets' ),
			'Last executed experiment'                    => __( 'Last executed experiment', 'xfacets' ),
			'Available after an experiment is executed'   => __( 'Available after an experiment is executed', 'xfacets' ),
			'Checking…'                                   => __( 'Checking…', 'xfacets' ),
			'Exact ID or SKU. At most 6 bounded probes or 20 seconds, in the same slot and language. Probes are fresh searches sent now, not the original execution.' => __( 'Exact ID or SKU. At most 6 bounded probes or 20 seconds, in the same slot and language. Probes are fresh searches sent now, not the original execution.', 'xfacets' ),
			'Product check result'                        => __( 'Product check result', 'xfacets' ),
			'Running bounded probes…'                     => __( 'Running bounded probes…', 'xfacets' ),
			'Why is a product in, or missing from, this listing?' => __( 'Why is a product in, or missing from, this listing?', 'xfacets' ),
			'Enter an exact product ID or SKU. Variations are checked through their parent.' => __( 'Enter an exact product ID or SKU. Variations are checked through their parent.', 'xfacets' ),
			'The verdict comes first, then every condition that fails, with the facet or base rule that created it.' => __( 'The verdict comes first, then every condition that fails, with the facet or base rule that created it.', 'xfacets' ),
			'Timeouts and exhausted budgets stay unknown; they are never shown as proof.' => __( 'Timeouts and exhausted budgets stay unknown; they are never shown as proof.', 'xfacets' ),
			'against'                                     => __( 'against', 'xfacets' ),
			'Complete'                                    => __( 'Complete', 'xfacets' ),
			'Partial: some evidence is unknown'           => __( 'Partial: some evidence is unknown', 'xfacets' ),
			'Fresh managed probe: the listing was served by WordPress' => __( 'Fresh managed probe: the listing was served by WordPress', 'xfacets' ),
			'Products with this SKU'                      => __( 'Products with this SKU', 'xfacets' ),
			/* translators: product ID. */
			'Product ID %d'                               => __( 'Product ID %d', 'xfacets' ),
			/* translators: product ID. */
			'Check #%d'                                   => __( 'Check #%d', 'xfacets' ),
			'Storefront lists the parent product. Standard filters evaluate the parent document, so a matching parent does not prove that this variation matched.' => __( 'Storefront lists the parent product. Standard filters evaluate the parent document, so a matching parent does not prove that this variation matched.', 'xfacets' ),
			/* translators: number of conditions. */
			'Failing conditions (%d)'                     => __( 'Failing conditions (%d)', 'xfacets' ),
			'fails'                                       => __( 'fails', 'xfacets' ),
			/* translators: number of conditions. */
			'Not established (%d)'                        => __( 'Not established (%d)', 'xfacets' ),
			'unknown'                                     => __( 'unknown', 'xfacets' ),
			'Why the result is partial'                   => __( 'Why the result is partial', 'xfacets' ),
			'Original request'                            => __( 'Original request', 'xfacets' ),
			'In the returned products'                    => __( 'In the returned products', 'xfacets' ),
			'position'                                    => __( 'position', 'xfacets' ),
			'Rendered by WooCommerce'                     => __( 'Rendered by WooCommerce', 'xfacets' ),
			'Fresh probes sent now'                       => __( 'Fresh probes sent now', 'xfacets' ),
			'In the index'                                => __( 'In the index', 'xfacets' ),
			'Variation in the index'                      => __( 'Variation in the index', 'xfacets' ),
			'Whole query'                                 => __( 'Whole query', 'xfacets' ),
			'Fresh position'                              => __( 'Fresh position', 'xfacets' ),
			'Budget used'                                 => __( 'Budget used', 'xfacets' ),
			'probes'                                      => __( 'probes', 'xfacets' ),
			'seconds'                                     => __( 'seconds', 'xfacets' ),
			'Passing conditions'                          => __( 'Passing conditions', 'xfacets' ),
			'passes'                                      => __( 'passes', 'xfacets' ),
			'Identity resolution'                         => __( 'Identity resolution', 'xfacets' ),
			'Probe evidence'                              => __( 'Probe evidence', 'xfacets' ),
			'The Elasticsearch facts come from fresh probes sent now, not from the original request.' => __( 'The Elasticsearch facts come from fresh probes sent now, not from the original request.', 'xfacets' ),
			'Developer tool. Nothing you do here changes the storefront, its settings or Analytics, and nothing is saved.' => __( 'Developer tool. Nothing you do here changes the storefront, its settings or Analytics, and nothing is saved.', 'xfacets' ),
			'Turn off Query Debugger'                     => __( 'Turn off Query Debugger', 'xfacets' ),
			'Yes'                                         => __( 'Yes', 'xfacets' ),
			'No'                                          => __( 'No', 'xfacets' ),
			'Gateway'                                     => __( 'Gateway', 'xfacets' ),
			'Managed search (gateway)'                    => __( 'Managed search (gateway)', 'xfacets' ),
			'WordPress fallback'                          => __( 'WordPress fallback', 'xfacets' ),
			'WordPress fallback after the managed search failed' => __( 'WordPress fallback after the managed search failed', 'xfacets' ),
			'Not sent · WordPress'                        => __( 'Not sent · WordPress', 'xfacets' ),
			'WordPress fallback; the managed search was not sent' => __( 'WordPress fallback; the managed search was not sent', 'xfacets' ),
			'WordPress'                                   => __( 'WordPress', 'xfacets' ),
			'WordPress (managed search is not enabled for the storefront)' => __( 'WordPress (managed search is not enabled for the storefront)', 'xfacets' ),
			'WordPress (forced)'                          => __( 'WordPress (forced)', 'xfacets' ),
			'WordPress (forced with force-wp)'            => __( 'WordPress (forced with force-wp)', 'xfacets' ),
			'WordPress (query limits)'                    => __( 'WordPress (query limits)', 'xfacets' ),
			'WordPress: the query exceeds the managed search limits, so it was not sent' => __( 'WordPress: the query exceeds the managed search limits, so it was not sent', 'xfacets' ),
			'Unobserved'                                  => __( 'Unobserved', 'xfacets' ),
			'Managed result without an observed gateway transmission' => __( 'Managed result without an observed gateway transmission', 'xfacets' ),
			'Failed'                                      => __( 'Failed', 'xfacets' ),
			'Failed: no engine could serve this listing'  => __( 'Failed: no engine could serve this listing', 'xfacets' ),
			'Unavailable'                                 => __( 'Unavailable', 'xfacets' ),
			'Executed once by the managed gateway'        => __( 'Executed once by the managed gateway', 'xfacets' ),
			'Rejected by the gateway'                     => __( 'Rejected by the gateway', 'xfacets' ),
			'Failed before a result was returned'         => __( 'Failed before a result was returned', 'xfacets' ),
			'Not sent'                                    => __( 'Not sent', 'xfacets' ),
			'No WordPress product has this ID or SKU.'    => __( 'No WordPress product has this ID or SKU.', 'xfacets' ),
			'Several products have this SKU. Check one of them by ID.' => __( 'Several products have this SKU. Check one of them by ID.', 'xfacets' ),
			'The SKU could not be resolved exactly within the lookup limit. Check the product by ID.' => __( 'The SKU could not be resolved exactly within the lookup limit. Check the product by ID.', 'xfacets' ),
			'This variation has no parent product.'       => __( 'This variation has no parent product.', 'xfacets' ),
			'The product is not in the index for this slot and language. Synchronise it, and check that it is published and in this language.' => __( 'The product is not in the index for this slot and language. Synchronise it, and check that it is published and in this language.', 'xfacets' ),
			'The product is indexed, but this query excludes it.' => __( 'The product is indexed, but this query excludes it.', 'xfacets' ),
			'The product matches this query and is on the requested page.' => __( 'The product matches this query and is on the requested page.', 'xfacets' ),
			'The product matches this query, but it is on another page because of the sort order and page size.' => __( 'The product matches this query, but it is on another page because of the sort order and page size.', 'xfacets' ),
			'The product matches this query, but it is beyond the searched result window.' => __( 'The product matches this query, but it is beyond the searched result window.', 'xfacets' ),
			'The product matches this query; its position could not be determined.' => __( 'The product matches this query; its position could not be determined.', 'xfacets' ),
			'The search returned the product, but WordPress or WooCommerce did not render it.' => __( 'The search returned the product, but WordPress or WooCommerce did not render it.', 'xfacets' ),
			'Some probes did not run because the probe or time budget was used up.' => __( 'Some probes did not run because the probe or time budget was used up.', 'xfacets' ),
			'Whether the product is indexed is unknown, so a non-match is not proof of exclusion.' => __( 'Whether the product is indexed is unknown, so a non-match is not proof of exclusion.', 'xfacets' ),
			'Eligibility could not be determined.'        => __( 'Eligibility could not be determined.', 'xfacets' ),
			'At least one condition could not be evaluated.' => __( 'At least one condition could not be evaluated.', 'xfacets' ),
			'The exclusion could not be attributed to a single top-level condition (for example an OR or a custom clause).' => __( 'The exclusion could not be attributed to a single top-level condition (for example an OR or a custom clause).', 'xfacets' ),
			'The condition results disagree with the whole-query result; treat the attribution as unreliable.' => __( 'The condition results disagree with the whole-query result; treat the attribution as unreliable.', 'xfacets' ),
			'The body uses min_score, which depends on scoring; conditions alone cannot explain it.' => __( 'The body uses min_score, which depends on scoring; conditions alone cannot explain it.', 'xfacets' ),
			'The position could not be determined.'       => __( 'The position could not be determined.', 'xfacets' ),
			'A nested condition over variations matched the parent; which variation matched is unknown.' => __( 'A nested condition over variations matched the parent; which variation matched is unknown.', 'xfacets' ),
			'WordPress served this listing, so xfacets_search_query_dsl was never applied to this generated body.' => __( 'WordPress served this listing, so xfacets_search_query_dsl was never applied to this generated body.', 'xfacets' ),
			'WordPress served the original listing; the probes ask the managed index, which may differ.' => __( 'WordPress served the original listing; the probes ask the managed index, which may differ.', 'xfacets' ),
			'The fresh result differs from the captured one: the catalogue or index changed since the capture.' => __( 'The fresh result differs from the captured one: the catalogue or index changed since the capture.', 'xfacets' ),
			'No body is available for this capture.'      => __( 'No body is available for this capture.', 'xfacets' ),
			'The catalogue language of this capture is unknown.' => __( 'The catalogue language of this capture is unknown.', 'xfacets' ),
			'Rendered'                                    => __( 'Rendered', 'xfacets' ),
			'Skipped by the product template (for example not visible)' => __( 'Skipped by the product template (for example not visible)', 'xfacets' ),
			'Not reached by the product loop'             => __( 'Not reached by the product loop', 'xfacets' ),
			'Not observed (the theme does not fire the WooCommerce loop hooks)' => __( 'Not observed (the theme does not fire the WooCommerce loop hooks)', 'xfacets' ),
			'Not applicable'                              => __( 'Not applicable', 'xfacets' ),
			'Experiments are never rendered'              => __( 'Experiments are never rendered', 'xfacets' ),
			'Your login session or the page expired. Reload the page.' => __( 'Your login session or the page expired. Reload the page.', 'xfacets' ),
			'The network request failed. Check your connection and try again.' => __( 'The network request failed. Check your connection and try again.', 'xfacets' ),
			'The gateway capability or entitlement this page negotiated has expired. Reload the storefront page and try again.' => __( 'The gateway capability or entitlement this page negotiated has expired. Reload the storefront page and try again.', 'xfacets' ),
			'The diagnostic time budget was used up before the gateway answered.' => __( 'The diagnostic time budget was used up before the gateway answered.', 'xfacets' ),
			'The answer arrived after the time budget, so it is not used as a result.' => __( 'The answer arrived after the time budget, so it is not used as a result.', 'xfacets' ),
			'The managed gateway could not be reached.'   => __( 'The managed gateway could not be reached.', 'xfacets' ),
			'The managed gateway refused this body. Check the keys and values against the managed search contract.' => __( 'The managed gateway refused this body. Check the keys and values against the managed search contract.', 'xfacets' ),
			'Managed search is not available for this site.' => __( 'Managed search is not available for this site.', 'xfacets' ),
			'The plugin refused this body before sending it: it is outside the managed search contract.' => __( 'The plugin refused this body before sending it: it is outside the managed search contract.', 'xfacets' ),
			'The query exceeds the managed search limits (nodes, bytes, aggregations or depth), so it was not sent.' => __( 'The query exceeds the managed search limits (nodes, bytes, aggregations or depth), so it was not sent.', 'xfacets' ),
			'The gateway returned a response that does not match the contract.' => __( 'The gateway returned a response that does not match the contract.', 'xfacets' ),
			'Base rule: published products'               => __( 'Base rule: published products', 'xfacets' ),
			'Base rule: catalogue visibility and stock'   => __( 'Base rule: catalogue visibility and stock', 'xfacets' ),
			'Not checked'                                 => __( 'Not checked', 'xfacets' ),
			'Matches the query'                           => __( 'Matches the query', 'xfacets' ),
			'Excluded by the query'                       => __( 'Excluded by the query', 'xfacets' ),
			'Final body · not sent'                       => __( 'Final body · not sent', 'xfacets' ),
			/* translators: capture name. */
			'Replace your draft with the generated body of %s?' => __( 'Replace your draft with the generated body of %s?', 'xfacets' ),
			/* translators: capture name. */
			'Replace your draft with the final body of %s?' => __( 'Replace your draft with the final body of %s?', 'xfacets' ),
			'Your edited text will be discarded, and the experiment and product check will be cleared.' => __( 'Your edited text will be discarded, and the experiment and product check will be cleared.', 'xfacets' ),
			'Replace draft'                               => __( 'Replace draft', 'xfacets' ),
			'Keep draft'                                  => __( 'Keep draft', 'xfacets' ),
			/* translators: name of the captured body. */
			'Started from %s'                             => __( 'Started from %s', 'xfacets' ),
			'Choose whether to replace your draft first'  => __( 'Choose whether to replace your draft first', 'xfacets' ),
		);
	}
}

( new XFacets_Query_Debugger_Controller() )->register();
