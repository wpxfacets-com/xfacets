<?php
/**
 * Request-scoped storefront query capture for the Query Debugger.
 *
 * @package XFacets/Debug
 */

defined( 'ABSPATH' ) || exit;

/**
 * Records what one storefront listing actually did, for an authorized administrator only.
 *
 * Each product search started by `XFacets_Products_Datastore` while the debugger is enabled gets
 * its own capture: the normalized selection, the generated body frozen before
 * `xfacets_search_query_dsl` runs, the exact body the gateway client encoded at the HTTP seam,
 * the transmission outcome, the engine that served the listing and the products the WooCommerce
 * loop actually rendered. Nested and repeated searches keep separate captures; only the listing
 * that was displayed is exported.
 *
 * Nothing is written to storage. A capture reaches the browser only as a signed receipt bound to
 * the administrator, their session, the site's Filters and the managed assignment, valid for
 * five minutes, which the protected Run and Check product actions verify before using it.
 *
 * Bodies are carried as JSON text, so `{}` and `[]` keep their meaning, and are never truncated:
 * a capture too large to carry is reported as unavailable instead.
 */
final class XFacets_Query_Debugger {

	/** Explicit enablement query parameter. */
	const FLAG = 'xfacets_debug';

	/** Capability of every debugger surface. */
	const CAPABILITY = 'manage_options';

	/** Receipt lifetime in seconds. */
	const TTL = 300;

	/** Captures kept per PHP request; later searches are not captured. */
	const MAX_CAPTURES = 20;

	/** Product IDs kept per capture for page-membership and rendering evidence. */
	const MAX_RESULT_IDS = 500;

	/** Largest receipt payload carried to and from the browser. */
	const MAX_RECEIPT_BYTES = 1572864;

	/** Receipt format. */
	const RECEIPT_VERSION = 1;

	/** Age limit of a capture and every experiment run from it, in seconds. */
	const LINEAGE_TTL = 900;

	/** Flags of the gateway client's own body encoding. */
	const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

	/** @var callable|null Decides whether the current request is an enabled debugger request. */
	private static $gate = null;

	/** @var array<string, array> Captures of this request, by ID. */
	private static array $captures = array();

	/** @var string Capture of the listing being displayed. */
	private static string $displayed = '';

	/** @var string Most recently finished capture. */
	private static string $last = '';

	/** @var bool Whether the displayed listing's product loop is still running. */
	private static bool $looping = false;

	/**
	 * Install the enablement decision (the controller owns request input and authorization).
	 *
	 * @param callable|null $gate Returns true for an enabled, authorized request.
	 * @return void
	 */
	public static function set_gate( ?callable $gate ): void {
		self::$gate = $gate;
	}

	/** Whether this request is an explicitly enabled debugger request of an authorized user. */
	public static function enabled(): bool {
		return null !== self::$gate && true === ( self::$gate )();
	}

	/** Forget every capture of this request. */
	public static function reset(): void {
		self::$captures  = array();
		self::$displayed = '';
		self::$last      = '';
		self::$looping   = false;
	}

	/**
	 * Start a capture for a normalized product-search request.
	 *
	 * @param object $request XFacets_Cache_Server_Req.
	 * @return void
	 */
	public static function begin( $request ): void {
		if ( ! is_object( $request ) || ! self::enabled() || self::MAX_CAPTURES <= count( self::$captures ) ) {
			return;
		}

		$id                   = wp_generate_uuid4();
		$request->debugger_id = $id;

		$facets = array();
		foreach ( (array) $request->facets as $facet ) {
			if ( ! is_object( $facet ) || ! method_exists( $facet, 'get_slug' ) ) {
				continue;
			}
			$include = self::scalars( $facet->selected_values ?? array() );
			$exclude = self::scalars( $facet->selected_values_excluded ?? array() );
			if ( array() === $include && array() === $exclude ) {
				continue;
			}
			$facets[ (string) $facet->get_slug() ] = array(
				'title'   => method_exists( $facet, 'get_title' ) ? (string) $facet->get_title() : '',
				'include' => $include,
				'exclude' => $exclude,
			);
		}

		$limit  = (int) $request->limit;
		$offset = max( 0, (int) $request->offset );

		self::$captures[ $id ] = self::context() + array(
			'kind'        => 'capture',
			'id'          => $id,
			'surface'     => '',
			'language'    => '',
			'selection'   => array(
				'facets'  => $facets,
				'keyword' => is_scalar( $request->search ) ? (string) $request->search : '',
				'sort'    => (string) $request->sort,
				'offset'  => $offset,
				'limit'   => $limit,
				'page'    => $limit > 0 ? intdiv( $offset, $limit ) + 1 : 1,
			),
			'generated'   => null,
			'final'       => null,
			'filtered'    => null,
			'customized'  => null,
			'provenance'  => array(),
			'execution'   => array(
				'path'            => 'unavailable',
				'served_by'       => 'none',
				'fallback_reason' => 'none',
				'sent'            => false,
				'accepted'        => false,
				'request_id'      => null,
				'http_status'     => null,
				'gateway_ms'      => null,
				'took_ms'         => null,
				'error'           => null,
			),
			'result'      => array(
				'count'        => null,
				'relation'     => null,
				'ids'          => array(),
				'ids_complete' => true,
			),
			'render'      => array(
				'observed'     => false,
				'loop_ids'     => array(),
				'rendered_ids' => array(),
			),
			'duration_ms' => null,
			'_started'    => microtime( true ),
			'_sent_at'    => null,
		);
	}

	/**
	 * Freeze the generated body and its standard clause provenance, before any filter runs.
	 *
	 * @param object $request XFacets_Cache_Server_Req.
	 * @param array  $body    Generated Query DSL body.
	 * @return void
	 */
	public static function generated( $request, array $body ): void {
		$id = self::id_of( $request );
		if ( '' === $id || null !== self::$captures[ $id ]['generated'] ) {
			return;
		}

		$json                                = self::encode( $body );
		self::$captures[ $id ]['generated']  = $json;
		self::$captures[ $id ]['provenance'] = null === $json ? array() : self::provenance( $request );
	}

	/**
	 * Whether a generated body was already frozen for this request.
	 *
	 * @param object $request XFacets_Cache_Server_Req.
	 * @return bool
	 */
	public static function has_generated( $request ): bool {
		$id = self::id_of( $request );

		return '' !== $id && null !== self::$captures[ $id ]['generated'];
	}

	/**
	 * The gateway-client observer for this request's single search, or null when not captured.
	 *
	 * @param object $request XFacets_Cache_Server_Req.
	 * @return callable|null
	 */
	public static function observer( $request ): ?callable {
		$id = self::id_of( $request );
		if ( '' === $id ) {
			return null;
		}

		return static function ( string $event, array $data ) use ( $id ): void {
			self::transmission( $id, $event, $data );
		};
	}

	/**
	 * Record what the listing ended with: engine, path, result window and errors.
	 *
	 * @param object        $request         XFacets_Cache_Server_Req.
	 * @param mixed         $result          XFacets_Cache_Server_Res, WP_Error or false.
	 * @param string        $fallback_reason An `XFacets_Search_Diagnostic_Event::FALLBACK_*` value.
	 * @param WP_Error|null $managed_error   Error of the managed attempt, if any.
	 * @return void
	 */
	public static function finish( $request, $result, string $fallback_reason, $managed_error = null ): void {
		$id = self::id_of( $request );
		if ( '' === $id ) {
			return;
		}

		$reasons         = array(
			'filter_mode_wordpress' => 'filter_mode',
			'force_wp'              => 'force_wp',
			'es_http_error'         => 'http_error',
			'es_transport_error'    => 'transport_error',
			'es_payload_error'      => 'payload_error',
			'query_budget'          => 'query_budget',
		);
		$fallback_reason = $reasons[ $fallback_reason ] ?? 'none';

		$capture                      = &self::$captures[ $id ];
		$capture['duration_ms']       = round( ( microtime( true ) - $capture['_started'] ) * 1000, 1 );
		$execution                    = &$capture['execution'];
		$execution['fallback_reason'] = $fallback_reason;
		if ( $managed_error instanceof WP_Error ) {
			$execution['error'] = self::error_summary( $managed_error, $execution['sent'] );
		} elseif ( 'payload_error' === $fallback_reason ) {
			$execution['error'] = array(
				'code'       => 'payload_error',
				'status'     => null,
				'request_id' => $execution['request_id'],
			);
		}
		if ( ! $execution['sent'] && is_array( $request->query_dsl_body ?? null ) && array() !== $request->query_dsl_body ) {
			// The final filter ran, but the attempt stopped before transmission.
			$capture['filtered'] = self::encode( $request->query_dsl_body );
		}
		$compared              = $execution['sent'] ? $capture['final'] : $capture['filtered'];
		$capture['customized'] = null !== $compared && null !== $capture['generated'] ? $capture['generated'] !== $compared : null;

		if ( ! is_object( $result ) || ! property_exists( $result, 'search_engine' ) ) {
			$execution['path'] = 'failed';
			if ( $result instanceof WP_Error && null === $execution['error'] ) {
				$execution['error'] = self::error_summary( $result, false );
			}
			self::$last = $id;
			return;
		}

		$result->debugger_id = $id;
		$capture['language'] = (string) $result->search_language;
		if ( 'managed' === $result->search_engine ) {
			$execution['served_by'] = 'managed';
			// Managed results without an observed transmission are not claimed as gateway execution.
			$execution['path'] = $execution['accepted'] ? 'gateway' : 'managed_unobserved';
		} else {
			$execution['served_by'] = 'wordpress';
			if ( 'filter_mode' === $fallback_reason ) {
				$execution['path'] = 'wordpress_configured';
			} elseif ( 'force_wp' === $fallback_reason ) {
				$execution['path'] = 'wordpress_forced';
			} elseif ( 'query_budget' === $fallback_reason ) {
				// Refused before transport by the client-side replica of the gateway's bounds.
				$execution['path'] = 'wordpress_query_budget';
			} else {
				$execution['path'] = $execution['sent'] ? 'gateway_failed_fallback' : 'not_sent_fallback';
			}
		}

		$ids = array();
		foreach ( (array) $result->items as $item ) {
			$ids[] = (int) ( is_array( $item ) ? ( $item['post_id'] ?? 0 ) : 0 );
		}
		$capture['result'] = array(
			'count'        => (int) $result->count,
			'relation'     => in_array( $result->count_rel, array( 'eq', 'gte' ), true ) ? $result->count_rel : null,
			'ids'          => array_slice( $ids, 0, self::MAX_RESULT_IDS ),
			'ids_complete' => count( $ids ) <= self::MAX_RESULT_IDS,
		);
		self::$last        = $id;
	}

	/**
	 * Bind rendering evidence to the listing a surface is about to display.
	 *
	 * @param mixed  $result  The listing's result.
	 * @param string $surface `page` or `rest`.
	 * @return void
	 */
	public static function displaying( $result, string $surface ): void {
		$id              = is_object( $result ) && property_exists( $result, 'debugger_id' ) ? (string) $result->debugger_id : '';
		self::$displayed = isset( self::$captures[ $id ] ) ? $id : '';
		self::$looping   = '' !== self::$displayed;
		if ( '' !== self::$displayed ) {
			self::$captures[ $id ]['surface'] = $surface;
		}
	}

	/** `woocommerce_shop_loop`: the loop reached a product of the displayed listing. */
	public static function observe_loop_item(): void {
		self::observe( 'loop_ids', function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0 );
	}

	/** `woocommerce_after_shop_loop`: later loops on the page (widgets, upsells) are not evidence. */
	public static function observe_loop_end(): void {
		self::$looping = false;
	}

	/** `woocommerce_before_shop_loop_item`: the product template rendered a product. */
	public static function observe_rendered_item(): void {
		global $product;
		if ( self::$looping && '' !== self::$displayed && is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			self::$captures[ self::$displayed ]['render']['observed'] = true;
			self::observe( 'rendered_ids', (int) $product->get_id() );
		}
	}

	/**
	 * Receipt of the displayed listing, or of the last capture when nothing was displayed.
	 *
	 * @return array|null
	 */
	public static function export_displayed(): ?array {
		return self::export( '' !== self::$displayed ? self::$displayed : self::$last );
	}

	/**
	 * Receipt of the capture a listing result belongs to.
	 *
	 * @param mixed $result XFacets_Cache_Server_Res.
	 * @return array|null
	 */
	public static function export_result( $result ): ?array {
		return self::export( is_object( $result ) && property_exists( $result, 'debugger_id' ) ? (string) $result->debugger_id : '' );
	}

	/** Receipt of the last capture, for a listing that failed on both engines. */
	public static function export_last(): ?array {
		return self::export( self::$last );
	}

	/**
	 * Sign a capture or executed-experiment record for the browser.
	 *
	 * @param array $record Capture without internal fields.
	 * @return array{capture:array,payload:string|null,proof:string|null}
	 */
	public static function seal( array $record ): array {
		$payload = wp_json_encode( $record, self::JSON_FLAGS );
		if ( ! is_string( $payload ) || self::MAX_RECEIPT_BYTES < strlen( $payload ) ) {
			// Never shortened: a partial body would be presented as the one that ran.
			return array(
				'capture' => array(
					'kind'        => $record['kind'] ?? 'capture',
					'id'          => $record['id'] ?? '',
					'unavailable' => 'too_large',
					'execution'   => $record['execution'] ?? null,
				),
				'payload' => null,
				'proof'   => null,
			);
		}

		return array(
			'capture' => $record,
			'payload' => $payload,
			'proof'   => self::proof( $payload ),
		);
	}

	/**
	 * Verify a receipt the browser returned and restore its record.
	 *
	 * @param mixed $payload Signed JSON text.
	 * @param mixed $proof   Signature.
	 * @return array|WP_Error
	 */
	public static function verify( $payload, $proof ) {
		if ( ! is_string( $payload ) || self::MAX_RECEIPT_BYTES < strlen( $payload ) || ! is_string( $proof ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $proof )
			|| ! hash_equals( self::proof( $payload ), $proof ) ) {
			return new WP_Error( 'xfacets_debug_receipt_invalid', __( 'This capture could not be verified. Reload the page to capture the listing again.', 'xfacets' ), array( 'status' => 400 ) );
		}
		$record = json_decode( $payload, true );
		if ( ! is_array( $record ) || self::RECEIPT_VERSION !== ( $record['version'] ?? null ) || ! in_array( $record['kind'] ?? null, array( 'capture', 'experiment' ), true ) ) {
			return new WP_Error( 'xfacets_debug_receipt_invalid', __( 'This capture could not be verified. Reload the page to capture the listing again.', 'xfacets' ), array( 'status' => 400 ) );
		}

		$context = self::context();
		if ( $context['owner'] !== ( $record['owner'] ?? null ) || $context['session'] !== ( $record['session'] ?? null ) ) {
			return new WP_Error( 'xfacets_debug_receipt_foreign', __( 'This capture belongs to another login session. Reload the page.', 'xfacets' ), array( 'status' => 403 ) );
		}
		$created = $record['created'] ?? null;
		$origin  = $record['origin_created'] ?? $created;
		if ( ! is_int( $created ) || ! is_int( $origin ) || $created > $context['created'] + 60 || $created + self::TTL < $context['created'] || $origin + self::LINEAGE_TTL < $context['created'] ) {
			return new WP_Error( 'xfacets_debug_receipt_expired', __( 'This capture is older than five minutes. Reload the page or repeat the refinement to capture it again.', 'xfacets' ), array( 'status' => 409 ) );
		}
		if ( $context['form'] !== ( $record['form'] ?? null ) || $context['binding'] !== ( $record['binding'] ?? null ) ) {
			return new WP_Error( 'xfacets_debug_context_changed', __( 'The Filters or the managed environment changed after this capture. Reload the page.', 'xfacets' ), array( 'status' => 409 ) );
		}

		return $record;
	}

	/**
	 * A WP_Error as stable, secret-free fields. The request ID is kept only when that request
	 * was actually transmitted: the client may still carry the ID of an earlier request.
	 *
	 * @param WP_Error $error Error.
	 * @param bool     $sent  Whether this attempt reached the HTTP transport.
	 * @return array{code:string,status:int|null,request_id:string|null}
	 */
	public static function error_summary( WP_Error $error, bool $sent ): array {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && is_int( $data['status'] ?? null ) && 0 < $data['status'] ? $data['status'] : null;
		$id     = $sent && is_array( $data ) && is_string( $data['request_id'] ?? null ) ? $data['request_id'] : null;

		return array(
			'code'       => (string) $error->get_error_code(),
			'status'     => $status,
			'request_id' => $id,
		);
	}

	/**
	 * Encode a body exactly as the gateway client does.
	 *
	 * @param mixed $value Body.
	 * @return string|null
	 */
	public static function encode( $value ): ?string {
		$json = wp_json_encode( $value, self::JSON_FLAGS );

		return is_string( $json ) ? $json : null;
	}

	/**
	 * Identity a receipt is bound to. `slot_label` is the assignment's display label, shown in the
	 * debugger only; it is not part of the binding.
	 *
	 * @return array{version:int,owner:int,session:string,form:int,binding:string,slot:int|null,slot_label:string,created:int}
	 */
	public static function context(): array {
		$assignment = class_exists( '\XFacets\Indexables\XFacets_Index_Slot_Assignment' )
			? \XFacets\Indexables\XFacets_Index_Slot_Assignment::current()
			: null;
		$binding    = $assignment
			? implode( '|', array( $assignment->cache_server_id(), $assignment->slot(), $assignment->revision(), $assignment->index_mode(), (string) $assignment->committed_manifest_revision() ) )
			: 'wordpress';
		$session    = function_exists( 'wp_get_session_token' ) ? (string) wp_get_session_token() : '';

		return array(
			'version'    => self::RECEIPT_VERSION,
			'owner'      => (int) get_current_user_id(),
			'session'    => '' === $session ? '' : hash( 'sha256', $session ),
			'form'       => (int) xfacets_get_site_filter_form_id(),
			'binding'    => hash( 'sha256', $binding ),
			'slot'       => $assignment ? (int) $assignment->slot() : null,
			'slot_label' => $assignment ? $assignment->label() : '',
			'created'    => time(),
		);
	}

	/**
	 * Standard clauses with the facet or base rule that created them, each kept whole.
	 *
	 * @param object $request XFacets_Cache_Server_Req after the builder mapped it.
	 * @return array<int, array{label:string,role:string,facet:string,location:string,clause:string}>
	 */
	private static function provenance( $request ): array {
		$rows   = array();
		$titles = array();
		foreach ( (array) $request->facets as $facet ) {
			if ( is_object( $facet ) && method_exists( $facet, 'get_slug' ) ) {
				$titles[ (string) $facet->get_slug() ] = method_exists( $facet, 'get_title' ) ? (string) $facet->get_title() : '';
			}
		}

		$filter = is_array( $request->filter ) ? $request->filter : array();
		foreach ( array(
			'must'     => 'include',
			'must_not' => 'exclude',
		) as $polarity => $role ) {
			foreach ( (array) ( $filter['bool'][ $polarity ] ?? array() ) as $key => $clause ) {
				$key  = (string) $key;
				$base = in_array( $key, array( '__catalog_status', '__catalog_visibility' ), true );
				$json = self::encode( $clause );
				if ( null === $json ) {
					continue;
				}
				$rows[] = array(
					'label'    => $base ? $key : ( '' !== ( $titles[ $key ] ?? '' ) ? $titles[ $key ] : $key ),
					'role'     => $base ? 'base_rule' : $role,
					'facet'    => $base ? '' : $key,
					'location' => 'post_filter.' . $polarity,
					'clause'   => $json,
				);
			}
		}

		$query = is_array( $request->query ) ? $request->query : array();
		if ( array() === $query ) {
			return $rows;
		}
		$inputs = array();
		if ( is_scalar( $request->search ) && '' !== (string) $request->search ) {
			$inputs[] = array(
				'label' => 'keyword',
				'facet' => '',
			);
		}
		foreach ( (array) $request->facets as $facet ) {
			if ( is_object( $facet ) && method_exists( $facet, 'get_type' ) && 'search' === $facet->get_type() && ! empty( $facet->selected_values ) ) {
				$slug     = (string) $facet->get_slug();
				$inputs[] = array(
					'label' => '' !== ( $titles[ $slug ] ?? '' ) ? $titles[ $slug ] : $slug,
					'facet' => $slug,
				);
			}
		}
		$parts = 1 < count( $inputs ) && isset( $query['bool']['must'] ) && is_array( $query['bool']['must'] ) && count( $query['bool']['must'] ) === count( $inputs ) && 1 === count( $query['bool'] )
			? array_values( $query['bool']['must'] )
			: array( $query );
		foreach ( $parts as $index => $clause ) {
			$json = self::encode( $clause );
			if ( null === $json ) {
				continue;
			}
			$input  = 1 === count( $parts ) && 1 === count( $inputs ) ? $inputs[0] : ( 1 < count( $parts ) ? $inputs[ $index ] : array(
				'label' => 'search',
				'facet' => '',
			) );
			$rows[] = array(
				'label'    => $input['label'],
				'role'     => 'search_input',
				'facet'    => $input['facet'],
				'location' => 'query',
				'clause'   => $json,
			);
		}

		return $rows;
	}

	/**
	 * Record one gateway-client transmission event for a capture.
	 *
	 * @param string $id    Capture ID.
	 * @param string $event `sent`, `received` or `accepted`.
	 * @param array  $data  Event fields.
	 * @return void
	 */
	private static function transmission( string $id, string $event, array $data ): void {
		if ( ! isset( self::$captures[ $id ] ) ) {
			return;
		}
		$capture   = &self::$captures[ $id ];
		$execution = &$capture['execution'];
		if ( 'sent' === $event ) {
			$capture['final']        = is_string( $data['body'] ?? null ) ? $data['body'] : null;
			$capture['language']     = is_string( $data['language'] ?? null ) ? $data['language'] : '';
			$execution['sent']       = true;
			$execution['request_id'] = is_string( $data['request_id'] ?? null ) ? $data['request_id'] : null;
			$capture['_sent_at']     = microtime( true );
		} elseif ( 'received' === $event && $execution['sent'] ) {
			$execution['http_status'] = (int) ( $data['status'] ?? 0 );
			$execution['request_id']  = is_string( $data['request_id'] ?? null ) ? $data['request_id'] : $execution['request_id'];
			$execution['gateway_ms']  = round( ( microtime( true ) - (float) $capture['_sent_at'] ) * 1000, 1 );
		} elseif ( 'accepted' === $event && $execution['sent'] && 200 === $execution['http_status'] ) {
			$execution['accepted'] = true;
			$execution['took_ms']  = is_int( $data['took'] ?? null ) ? $data['took'] : null;
		}
	}

	/**
	 * Add a product of the displayed listing to one rendering-evidence list.
	 *
	 * @param string $list Evidence list.
	 * @param int    $id   Product ID.
	 * @return void
	 */
	private static function observe( string $list, int $id ): void {
		if ( ! self::$looping || '' === self::$displayed || 0 >= $id ) {
			return;
		}
		$capture = &self::$captures[ self::$displayed ];
		if ( in_array( $id, $capture['result']['ids'], true ) && ! in_array( $id, $capture['render'][ $list ], true ) ) {
			$capture['render'][ $list ][] = $id;
		}
	}

	/**
	 * @param string $id Capture ID.
	 * @return array|null
	 */
	private static function export( string $id ): ?array {
		if ( ! self::enabled() || ! isset( self::$captures[ $id ] ) ) {
			return null;
		}
		$record = self::$captures[ $id ];
		unset( $record['_started'], $record['_sent_at'] );

		return self::seal( $record );
	}

	/**
	 * @param object $request Request.
	 * @return string Known capture ID or ''.
	 */
	private static function id_of( $request ): string {
		$id = is_object( $request ) && property_exists( $request, 'debugger_id' ) ? (string) $request->debugger_id : '';

		return isset( self::$captures[ $id ] ) ? $id : '';
	}

	/**
	 * @param mixed $values Selected values.
	 * @return array<int, string|int|float|bool>
	 */
	private static function scalars( $values ): array {
		return array_values( array_filter( (array) $values, 'is_scalar' ) );
	}

	/**
	 * @param string $payload Receipt payload.
	 * @return string
	 */
	private static function proof( string $payload ): string {
		return hash_hmac( 'sha256', 'xfacets-query-debugger|' . $payload, wp_salt( 'auth' ) );
	}
}
