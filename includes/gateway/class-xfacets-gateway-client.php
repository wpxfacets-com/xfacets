<?php
/**
 * Customer-plugin client for the managed per-VPS gateway.
 *
 * @package XFacets/Gateway
 */

defined( 'ABSPATH' ) || exit;

use XFacets\Indexables\XFacets_Index_Slot_Assignment;

require_once __DIR__ . '/class-xfacets-query-dsl-budget.php';
require_once __DIR__ . '/class-xfacets-submitted-search-adapter.php';
require_once __DIR__ . '/class-xfacets-gateway-payload-validator.php';
require_once __DIR__ . '/class-xfacets-gateway-entitlement-cache.php';

/**
 * Owns the gateway HTTP boundary without exposing Elasticsearch targets or credentials.
 *
 * Protected status, scoped Query DSL product search, and the minimized analytics commit are
 * implemented. The atomic product selector consumes product operations together; analytics uses
 * the same successful-search entitlement and stays disabled by the separate analytics state.
 */
final class XFacets_Gateway_Client {

	const API_VERSION                                = 1;
	const INDEX_BINDING_ENTITLEMENT_CONTRACT_VERSION = 3;
	const MAPPING_VERSION                            = 'products-v1';
	const QUERY_CONTRACT_VERSION                     = 1;

	/** JSON flags of every transmitted request body. */
	const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

	/** Error code of a product search refused before transport for exceeding the gateway's Query DSL bounds. */
	const QUERY_BUDGET_ERROR              = XFacets_Query_DSL_Budget::ERROR_CODE;
	const LANGUAGE_SYNC_CONTRACT_VERSION  = 1;
	const SYNONYM_DEPLOY_CONTRACT_VERSION = 1;
	const ENTITLEMENT_TRANSIENT           = 'xfacets_gateway_entitlement_v1';
	const CAPABILITIES_TRANSIENT          = 'xfacets_gateway_capabilities_v1';
	const ANALYTICS_CAPABILITY_TRANSIENT  = 'xfacets_gateway_analytics_capability_v1';

	/**
	 * Request header listing optional status capabilities this client understands.
	 *
	 * A gateway adds an opt-in capability key to `capabilities` only when the status request
	 * names it, so clients that validate the exact capability set keep working unchanged.
	 */
	const STATUS_FEATURES_HEADER    = 'X-XFacets-Status-Features';
	const SEMANTIC_STATUS_FEATURE   = 'semantic_search_status_v1';
	const SEMANTIC_PROGRESS_FEATURE = 'semantic_search_progress_v1';

	/** Opt-in capability: suggestion fields may carry a Text/Exact/Prefix `match` mode. */
	const SUGGESTION_MATCHES_CAPABILITY = 'suggestion_matches_v1';
	const ENTITLEMENT_REFRESH_LEAD      = 60;
	const ENTITLEMENT_MAX_TTL           = 330;
	const CAPABILITIES_TTL              = 300;
	const STATUS_TIMEOUT                = 10;
	const MAX_REQUEST_BYTES             = 1048576;
	const MAX_RESPONSE_BYTES            = 1048576;
	const MAX_SEARCH_RESPONSE_BYTES     = 8388608;
	const MAX_QUERY_REQUEST_BYTES       = 262144;
	const MAX_QUERY_RESPONSE_BYTES      = 4194304;
	const ANALYTICS_TIMEOUT             = 1.0;

	/** The identifier shape the managed gateway accepts on `X-XFacets-Request-Id`. */
	const REQUEST_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{7,63}$/';

	/** Correlation identifier for the request in flight, or null outside one. */
	private $request_id = null;

	/** Deadline of an explicitly bounded Query Debugger read, or null for every other request. */
	private ?float $debug_deadline = null;

	/** Separate cooperative listing budget; debugger mode must never enable this composition. */
	private ?float $listing_deadline = null;

	/** @var string|null Frozen assignment for a known-success lexical continuation. */
	private ?string $lexical_continuation_assignment = null;
	private $monotonic_clock;

	/**
	 * Observer of the exact product-search transmission, set only around an authorized Query
	 * Debugger capture or tool action. It receives the encoded body, language and correlation,
	 * never the origin, credential or HTTP arguments.
	 *
	 * @var callable|null
	 */
	private $search_observer          = null;
	const ANALYTICS_REPORT_TIMEOUT    = 15;
	const ANALYTICS_LIFECYCLE_TIMEOUT = 35;

	/** @var XFacets_Submitted_Search_Adapter|null Explicit inactive local composition. */
	private $submitted_search;

	/** @var callable|null Fresh consent fence; absent only for explicit injected policies. */
	private $semantic_gate;

	/** @var callable|null */
	private $transport;

	/** @var object */
	private $control_plane;

	/** @var callable */
	private $clock;

	/** @var bool */
	private $enabled;

	/**
	 * @param callable|null                         $transport        Test seam with signature `(string $url, array $args)`.
	 * @param object|null                           $control_plane    Object exposing entitlement and reset operations.
	 * @param callable|null                         $clock            Returns a Unix timestamp.
	 * @param bool|null                             $enabled          Explicit test/rollout override.
	 * @param XFacets_Submitted_Search_Adapter|null $submitted_search Optional site policy.
	 * @param callable|null                         $monotonic_clock Monotonic listing clock.
	 * @param callable|null                         $semantic_gate   Fresh consent fence returning strictly true.
	 */
	public function __construct( $transport = null, $control_plane = null, $clock = null, $enabled = null, ?XFacets_Submitted_Search_Adapter $submitted_search = null, ?callable $monotonic_clock = null, ?callable $semantic_gate = null ) {
		$this->monotonic_clock  = $monotonic_clock ?? static fn(): float => hrtime( true ) / 1e9;
		$this->submitted_search = $submitted_search;
		$this->semantic_gate    = $semantic_gate;
		$this->transport        = is_callable( $transport ) ? $transport : null;
		$this->control_plane    = is_object( $control_plane ) ? $control_plane : new XFacets_Index_Slot_API_Client();
		$this->clock            = is_callable( $clock ) ? $clock : static function () {
			return time();
		};
		$this->enabled          = is_bool( $enabled ) ? $enabled : self::configured_enabled();
	}

	/**
	 * Revalidate the captured consent operation without holding a lock across network I/O.
	 *
	 * The gate reads current persisted consent and can change between calls.
	 *
	 * @phpstan-impure
	 */
	public function semantic_search_allowed(): bool {
		if ( null === $this->submitted_search ) {
			return false;
		}
		try {
			return null === $this->semantic_gate || true === ( $this->semantic_gate )();
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * The customer plugin has one managed Elasticsearch transport: the gateway.
	 *
	 * Explicit constructor overrides remain a test seam only; production configuration cannot
	 * switch back to direct Elasticsearch access.
	 */
	public static function configured_enabled(): bool {
		return true;
	}

	public function is_enabled(): bool {
		return $this->enabled;
	}

	/**
	 * Ask the authoritative control plane to mark and execute one exact logical product reset.
	 *
	 * @return true|WP_Error
	 */
	public function reset_product_index() {
		if ( ! $this->enabled ) {
			return $this->error( 'disabled', 'The managed gateway transport is not enabled.' );
		}
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return $this->error( 'missing_assignment', 'A managed Environment / Index slot is required.' );
		}
		if ( ! method_exists( $this->control_plane, 'reset_product_index' ) ) {
			return $this->error( 'reset_unavailable', 'The managed product reset operation is unavailable.' );
		}

		$updated = $this->control_plane->reset_product_index( $assignment );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		if ( ! $updated instanceof XFacets_Index_Slot_Assignment ) {
			return $this->error( 'invalid_reset_assignment', 'The managed product reset returned an invalid assignment.' );
		}

		$stored = XFacets_Index_Slot_Assignment::replace( $assignment, $updated );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$this->flush_entitlement();

		return true;
	}

	/**
	 * Negotiate and persist the one-way language-partition assignment mode.
	 *
	 * An assignment still waiting for its full sync is re-read through the same idempotent
	 * operation, so the control plane can bind the manifest the node actually retains for a
	 * reused slot. A connected binding changes only through its own acknowledgement.
	 */
	public function enable_language_partitions() {
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return $this->error( 'missing_assignment', 'A managed Environment / Index slot is required.' );
		}
		if ( $assignment->uses_language_partitions() && ! $assignment->requires_full_sync() ) {
			return $assignment;
		}
		if ( ! method_exists( $this->control_plane, 'negotiate_language_partitions' ) ) {
			return $this->error( 'partition_mode_unavailable', 'Language-partition mode negotiation is unavailable.' );
		}

		$updated = $this->control_plane->negotiate_language_partitions( $assignment );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		if ( ! $updated instanceof XFacets_Index_Slot_Assignment || ! $updated->uses_language_partitions() ) {
			return $this->error( 'invalid_partition_assignment', 'The control plane returned an invalid language-partition assignment.' );
		}
		$stored = XFacets_Index_Slot_Assignment::replace( $assignment, $updated );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$this->flush_entitlement();

		return $stored;
	}

	/** Bind a successfully committed manifest revision back to the control-plane assignment. */
	public function acknowledge_language_manifest( $manifest_revision ) {
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment || ! $assignment->uses_language_partitions() || ! is_int( $manifest_revision ) || 1 > $manifest_revision ) {
			return $this->error( 'invalid_manifest_acknowledgement', 'The committed language manifest acknowledgement is invalid.' );
		}
		if ( ! method_exists( $this->control_plane, 'mark_connected' ) ) {
			return $this->error( 'manifest_acknowledgement_unavailable', 'The committed language manifest cannot be acknowledged.' );
		}
		$updated = $this->control_plane->mark_connected( $assignment, $manifest_revision );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		if ( ! $updated instanceof XFacets_Index_Slot_Assignment || $manifest_revision !== $updated->committed_manifest_revision() ) {
			return $this->error( 'invalid_manifest_acknowledgement', 'The control plane returned an invalid manifest acknowledgement.' );
		}
		$stored = XFacets_Index_Slot_Assignment::replace( $assignment, $updated );
		if ( ! is_wp_error( $stored ) ) {
			$this->flush_entitlement();
		}

		return $stored;
	}

	/**
	 * Read the assigned node's protected semantic status.
	 *
	 * @return array|WP_Error Validated status with no origin, credentials or physical target.
	 */
	public function status() {
		return $this->read_status();
	}

	/** Read only the optional bounded coverage observation for the administrator. */
	public function semantic_search_status(): ?array {
		if ( ! $this->semantic_search_allowed() ) {
			return null;
		}
		$result = $this->read_status( true );
		return ! is_wp_error( $result ) && $this->semantic_search_allowed() ? ( $result['semantic_search'] ?? null ) : null;
	}

	/** @return array|WP_Error */
	private function read_status( bool $observe_semantic = false, bool $retried = false ) {
		if ( ! $this->enabled ) {
			return $this->error( 'disabled', 'The managed gateway transport is not enabled.' );
		}

		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return $this->error( 'missing_assignment', 'A managed Environment / Index slot is required.' );
		}

		$entitlement = $this->entitlement( $assignment );
		if ( is_wp_error( $entitlement ) ) {
			return $entitlement;
		}
		$base_url = $this->base_url( $entitlement['gateway_url'] );
		if ( is_wp_error( $base_url ) ) {
			return $base_url;
		}

		$timeout = min( self::STATUS_TIMEOUT, $this->remaining_listing_time() );
		if ( $timeout <= 0 ) {
			return $this->error( 'listing_budget', 'The listing time budget is exhausted.' );
		}
		$args     = array(
			'method'             => 'GET',
			'timeout'            => $timeout,
			'redirection'        => 0,
			'reject_unsafe_urls' => true,
			'headers'            => array(
				'Accept'                     => 'application/json',
				'Authorization'              => 'Bearer ' . $entitlement['token'],
				self::STATUS_FEATURES_HEADER => self::SUGGESTION_MATCHES_CAPABILITY
					. ( $this->semantic_search_allowed() ? ',' . XFacets_Submitted_Search_Adapter::CAPABILITY . ',' . XFacets_Submitted_Search_Adapter::WINDOW_CAPABILITY : '' )
					. ( $observe_semantic ? ',' . self::SEMANTIC_STATUS_FEATURE . ',' . self::SEMANTIC_PROGRESS_FEATURE : '' ),
			),
		);
		$response = $this->transport
			? call_user_func( $this->transport, $base_url . '/api/v1/status', $args )
			: wp_remote_request( $base_url . '/api/v1/status', $args );
		if ( is_wp_error( $response ) ) {
			return $this->error( 'transport_failed', 'The managed gateway could not be reached.' );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = wp_remote_retrieve_body( $response );
		if ( 200 !== $status ) {
			$decoded_error = is_string( $body ) && 65536 >= strlen( $body ) ? json_decode( $body, true ) : null;
			$remote_code   = $this->remote_error_code_from_decoded( $decoded_error );
			if ( $this->is_cutover_error( $status, $remote_code ) ) {
				$reconciled = $this->handle_cutover_error( $assignment );
				if ( ! $observe_semantic && ! $retried && $reconciled ) {
					return $this->read_status( false, true );
				}
			}
			return $this->error( 'request_failed', 'The managed gateway rejected the status request.', $status );
		}
		if ( ! is_string( $body ) || 65536 < strlen( $body ) ) {
			return $this->error( 'invalid_response', 'The managed gateway returned an unreadable status response.' );
		}

		$decoded  = json_decode( $body, true );
		$semantic = is_array( $decoded ) && array_key_exists( 'semantic_search', $decoded ) ? $decoded['semantic_search'] : null;
		if ( $observe_semantic && is_array( $decoded ) ) {
			unset( $decoded['semantic_search'] );
		}
		// When a cutover reset the slot after the local entitlement cache already expired, the new
		// dedicated gateway can return 200 with committed_manifest_revision=null while this site
		// still holds the pre-cutover committed manifest. Reconcile strictly via the control plane.
		if (
			! $observe_semantic
			&& ! $retried
			&& is_array( $decoded )
			&& self::API_VERSION === ( $decoded['api_version'] ?? null )
			&& $assignment->slot() === ( $decoded['slot'] ?? null )
			&& null !== $assignment->committed_manifest_revision()
			&& array_key_exists( 'committed_manifest_revision', $decoded )
			&& null === $decoded['committed_manifest_revision']
			&& null === $this->debug_deadline
			&& $this->remaining_listing_time() > 0
			&& $this->reconcile_assignment_from_control_plane( $assignment )
		) {
			return $this->read_status( false, true );
		}
		if ( ! is_array( $decoded ) || ! XFacets_Gateway_Payload_Validator::valid_status( $decoded, $assignment, null !== $this->submitted_search ) ) {
			return $this->error( 'invalid_response', 'The managed gateway status does not match the expected contract.' );
		}
		if ( $observe_semantic ) {
			// An older gateway may omit the opt-in observation. No ordinary status cache is changed.
			$barrier                    = XFacets_Index_Slot_Datastore::instance()->read_barrier( true );
			$decoded['semantic_search'] = $barrier['ok'] && null === $barrier['intent'] && $assignment->raw() === $barrier['assignment']
				? XFacets_Gateway_Payload_Validator::semantic_status_projection( $semantic, $assignment ) : null;
			return $decoded;
		}

		$now = ( $this->clock )();
		XFacets_Gateway_Entitlement_Cache::cache_search_capabilities(
			$assignment,
			$now,
			(bool) ( $decoded['capabilities']['suggestions'] ?? false ),
			(bool) ( $decoded['capabilities']['query_dsl_v1'] ?? false ),
			true === ( $decoded['capabilities'][ self::SUGGESTION_MATCHES_CAPABILITY ] ?? null )
		);
		XFacets_Gateway_Entitlement_Cache::cache_analytics_capability(
			$assignment,
			$now,
			true === ( $decoded['capabilities']['analytics'] ?? false )
		);

		return $decoded;
	}

	/**
	 * Resolve the optional suggestions capability without breaking product transport on an older
	 * gateway. The cached verdict is bound to the exact assignment revision and expires quickly so
	 * a gateway release becomes visible without a plugin/configuration change.
	 */
	public function suggestions_available(): bool {
		if ( ! $this->enabled ) {
			return false;
		}
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return false;
		}
		$cached = XFacets_Gateway_Entitlement_Cache::read_search_capabilities( $assignment, ( $this->clock )() );
		if ( null !== $cached ) {
			return $cached['suggestions'];
		}

		$status = $this->status();
		return ! is_wp_error( $status ) && true === ( $status['capabilities']['suggestions'] ?? false );
	}

	/**
	 * Whether suggestion fields may carry a `match` mode. A gateway that does not advertise the
	 * opt-in capability treats every suggestion field as Text, so Exact/Prefix fields must not
	 * be sent to it as Text fields.
	 */
	public function suggestion_matches_available(): bool {
		if ( ! $this->enabled ) {
			return false;
		}
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return false;
		}
		$cached = XFacets_Gateway_Entitlement_Cache::read_search_capabilities( $assignment, ( $this->clock )() );
		if ( null !== $cached ) {
			return $cached['suggestions'] && $cached['suggestion_matches'];
		}

		$status = $this->status();
		return ! is_wp_error( $status )
			&& true === ( $status['capabilities']['suggestions'] ?? false )
			&& true === ( $status['capabilities'][ self::SUGGESTION_MATCHES_CAPABILITY ] ?? false );
	}

	/** Managed product search is available only through the explicit Query DSL capability. */
	public function query_dsl_available(): bool {
		if ( ! $this->enabled ) {
			return false;
		}
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return false;
		}
		$cached = XFacets_Gateway_Entitlement_Cache::read_search_capabilities( $assignment, ( $this->clock )() );
		if ( null !== $cached ) {
			return $cached['query_dsl_v1'];
		}

		$status = $this->status();
		return ! is_wp_error( $status ) && true === ( $status['capabilities']['query_dsl_v1'] ?? false );
	}

	/**
	 * Read the cached gateway Search Analytics capability without network I/O.
	 *
	 * Returns null when uncached or disabled so admin bootstrap paths stay non-blocking.
	 */
	public function cached_analytics_capability(): ?bool {
		if ( ! $this->enabled ) {
			return null;
		}
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return null;
		}

		return XFacets_Gateway_Entitlement_Cache::read_analytics_capability( $assignment, ( $this->clock )() );
	}

	/** Whether the assigned managed gateway advertises Search Analytics support. */
	public function analytics_available(): bool {
		if ( ! $this->enabled ) {
			return false;
		}
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return false;
		}
		$cached = XFacets_Gateway_Entitlement_Cache::read_analytics_capability( $assignment, ( $this->clock )() );
		if ( null !== $cached ) {
			return $cached;
		}

		$status = $this->status();
		return ! is_wp_error( $status ) && true === ( $status['capabilities']['analytics'] ?? false );
	}

	/** Start one atomic full sync across the complete language manifest. */
	public function language_sync_start( array $languages, $manifest_revision, array $retired_languages = array() ) {
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment || ! $assignment->uses_language_partitions() || ! is_int( $manifest_revision ) || 1 > $manifest_revision || empty( $languages ) || ! array_is_list( $languages ) ) {
			return $this->error( 'invalid_language_manifest', 'The language sync manifest is invalid.' );
		}
		$reserved = 0;
		$seen     = array();
		$eligible = array();
		foreach ( $languages as $entry ) {
			if ( ! is_array( $entry ) || ! XFacets_Gateway_Payload_Validator::has_exact_keys( $entry, array( 'language', 'eligible_products', 'configuration' ) ) || ! XFacets_Gateway_Payload_Validator::valid_language( $entry['language'] ?? null ) || isset( $seen[ $entry['language'] ] ) || ! is_int( $entry['eligible_products'] ?? null ) || 0 > $entry['eligible_products'] || ! is_array( $entry['configuration'] ?? null ) || ! XFacets_Gateway_Payload_Validator::valid_sync_configuration( $entry['configuration'] ) ) {
				return $this->error( 'invalid_language_manifest', 'The language sync manifest is invalid.' );
			}
			$seen[ $entry['language'] ]     = true;
			$eligible[ $entry['language'] ] = $entry['eligible_products'];
			$reserved                      += $entry['eligible_products'];
		}
		foreach ( $retired_languages as $language ) {
			// A language kept in the manifest may be retired only when it becomes empty there.
			if ( ! XFacets_Gateway_Payload_Validator::valid_language( $language ) || 0 < ( $eligible[ $language ] ?? 0 ) ) {
				return $this->error( 'invalid_language_manifest', 'The retired language list is invalid.' );
			}
		}
		$response = $this->gateway_request(
			'/api/v1/sync/start',
			array(
				'assignment_revision'     => $assignment->revision(),
				'languages'               => $languages,
				'manifest_revision'       => $manifest_revision,
				'mapping_version'         => self::MAPPING_VERSION,
				'quota_reservation'       => array( 'reserved_products' => $reserved ),
				'retired_languages'       => array_values( $retired_languages ),
				'retirement_confirmation' => empty( $retired_languages ) ? null : 'retire_languages_v1',
				'sync_contract_version'   => self::LANGUAGE_SYNC_CONTRACT_VERSION,
			),
			array( 201 ),
			$assignment
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! XFacets_Gateway_Payload_Validator::has_exact_keys( $response, array( 'api_version', 'sync_contract_version', 'slot', 'state', 'session_id', 'manifest_revision', 'reserved_products', 'languages' ) ) || ! XFacets_Gateway_Payload_Validator::valid_language_sync_base( $response, $assignment, 'started' ) || ! XFacets_Gateway_Payload_Validator::valid_session_id( $response['session_id'] ?? null ) || $manifest_revision !== ( $response['manifest_revision'] ?? null ) || $reserved !== ( $response['reserved_products'] ?? null ) || ! is_array( $response['languages'] ?? null ) || array_is_list( $response['languages'] ) ) {
			return $this->error( 'invalid_response', 'The language sync start response is invalid.' );
		}
		foreach ( $languages as $entry ) {
			if ( $entry['eligible_products'] !== ( $response['languages'][ $entry['language'] ] ?? null ) ) {
				return $this->error( 'invalid_response', 'The language sync start response changed the manifest.' );
			}
		}

		return $response;
	}

	/** Write one homogeneous language batch to its staging generation. */
	public function language_sync_index( $session_id, $language, array $documents ) {
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment || ! $assignment->uses_language_partitions() || ! XFacets_Gateway_Payload_Validator::valid_session_id( $session_id ) || ! XFacets_Gateway_Payload_Validator::valid_language( $language ) || ! XFacets_Gateway_Payload_Validator::valid_documents( $documents ) ) {
			return $this->error( 'invalid_language_sync_batch', 'The language sync batch is invalid.' );
		}
		$response = $this->gateway_request(
			'/api/v1/sync/index',
			array(
				'documents'             => $documents,
				'language'              => $language,
				'mapping_version'       => self::MAPPING_VERSION,
				'session_id'            => $session_id,
				'sync_contract_version' => self::LANGUAGE_SYNC_CONTRACT_VERSION,
			),
			array( 200 ),
			$assignment
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return XFacets_Gateway_Payload_Validator::has_exact_keys( $response, array( 'api_version', 'sync_contract_version', 'slot', 'state', 'accepted_documents' ) ) && XFacets_Gateway_Payload_Validator::valid_language_sync_base( $response, $assignment, 'accepted' ) && count( $documents ) === ( $response['accepted_documents'] ?? null )
			? $response : $this->error( 'invalid_response', 'The language sync batch response is invalid.' );
	}

	/** Commit every staged language generation as one manifest revision. */
	public function language_sync_commit( $session_id, $manifest_revision ) {
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment || ! $assignment->uses_language_partitions() || ! XFacets_Gateway_Payload_Validator::valid_session_id( $session_id ) || ! is_int( $manifest_revision ) || 1 > $manifest_revision ) {
			return $this->error( 'invalid_language_sync_commit', 'The language sync commit is invalid.' );
		}
		$response = $this->gateway_request(
			'/api/v1/sync/commit',
			array(
				'assignment_revision'   => $assignment->revision(),
				'manifest_revision'     => $manifest_revision,
				'session_id'            => $session_id,
				'sync_contract_version' => self::LANGUAGE_SYNC_CONTRACT_VERSION,
			),
			array( 200 ),
			$assignment
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return XFacets_Gateway_Payload_Validator::has_exact_keys( $response, array( 'api_version', 'sync_contract_version', 'slot', 'state', 'manifest_revision', 'document_count', 'cleanup_pending' ) ) && XFacets_Gateway_Payload_Validator::valid_language_sync_base( $response, $assignment, 'committed' ) && $manifest_revision === ( $response['manifest_revision'] ?? null ) && is_int( $response['document_count'] ?? null ) && 0 <= $response['document_count'] && is_int( $response['cleanup_pending'] ?? null ) && 0 <= $response['cleanup_pending']
			? $response : $this->error( 'invalid_response', 'The language sync commit response is invalid.' );
	}

	/** Deploy one language's rules against the exact committed manifest revision. */
	public function deploy_language_synonyms( $language, $manifest_revision, $synonym_revision, array $rules ) {
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment || ! $assignment->uses_language_partitions()
			|| ! XFacets_Gateway_Payload_Validator::valid_language( $language )
			|| ! is_int( $manifest_revision ) || 1 > $manifest_revision
			|| ! is_int( $synonym_revision ) || 0 > $synonym_revision
			|| ! XFacets_Gateway_Payload_Validator::valid_synonym_rules( $rules )
		) {
			return $this->error( 'invalid_synonym_deploy', 'The language synonym deployment is invalid.' );
		}
		$response = $this->gateway_request(
			'/api/v1/synonyms/deploy',
			array(
				'assignment_revision'      => $assignment->revision(),
				'language'                 => $language,
				'manifest_revision'        => $manifest_revision,
				'synonym_contract_version' => self::SYNONYM_DEPLOY_CONTRACT_VERSION,
				'synonym_revision'         => (string) $synonym_revision,
				'synonym_rules'            => $rules,
			),
			array( 200 ),
			$assignment
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return XFacets_Gateway_Payload_Validator::has_exact_keys( $response, array( 'api_version', 'synonym_contract_version', 'slot', 'state', 'language', 'manifest_revision', 'synonym_revision', 'rule_count' ) )
			&& self::API_VERSION === ( $response['api_version'] ?? null )
			&& self::SYNONYM_DEPLOY_CONTRACT_VERSION === ( $response['synonym_contract_version'] ?? null )
			&& $assignment->slot() === ( $response['slot'] ?? null )
			&& 'deployed' === ( $response['state'] ?? null )
			&& $language === ( $response['language'] ?? null )
			&& $manifest_revision === ( $response['manifest_revision'] ?? null )
			&& (string) $synonym_revision === ( $response['synonym_revision'] ?? null )
			&& count( $rules ) === ( $response['rule_count'] ?? null )
			? $response
			: $this->error( 'invalid_response', 'The language synonym deploy response is invalid.' );
	}

	/** Best-effort cancellation of one live staging session. */
	public function language_sync_cancel( $session_id ) {
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment || ! $assignment->uses_language_partitions() || ! XFacets_Gateway_Payload_Validator::valid_session_id( $session_id ) ) {
			return $this->error( 'invalid_language_sync_cancel', 'The language sync cancellation is invalid.' );
		}
		$response = $this->gateway_request(
			'/api/v1/sync/cancel',
			array(
				'session_id'            => $session_id,
				'sync_contract_version' => self::LANGUAGE_SYNC_CONTRACT_VERSION,
			),
			array( 200 ),
			$assignment
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return XFacets_Gateway_Payload_Validator::has_exact_keys( $response, array( 'api_version', 'sync_contract_version', 'slot', 'state' ) ) && XFacets_Gateway_Payload_Validator::valid_language_sync_base( $response, $assignment, 'cancelled' )
			? $response : $this->error( 'invalid_response', 'The language sync cancellation response is invalid.' );
	}

	/** Atomically upsert a product into a new language and remove stale language copies. */
	public function reconcile_product_language( $language, array $document ) {
		$assignment = XFacets_Index_Slot_Assignment::current();
		$documents  = array( $document );
		if ( ! $assignment || ! $assignment->uses_language_partitions() || ! XFacets_Gateway_Payload_Validator::valid_language( $language ) || ! XFacets_Gateway_Payload_Validator::valid_documents( $documents ) ) {
			return $this->error( 'invalid_language_reconcile', 'The product language reconciliation is invalid.' );
		}
		$response = $this->gateway_request(
			'/api/v1/index/reconcile-language',
			array(
				'document'              => $document,
				'language'              => $language,
				'mapping_version'       => self::MAPPING_VERSION,
				'sync_contract_version' => self::LANGUAGE_SYNC_CONTRACT_VERSION,
			),
			array( 200 ),
			$assignment
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return XFacets_Gateway_Payload_Validator::has_exact_keys( $response, array( 'api_version', 'sync_contract_version', 'slot', 'state', 'id', 'language' ) ) && XFacets_Gateway_Payload_Validator::valid_language_sync_base( $response, $assignment, 'reconciled' ) && $document['id'] === ( $response['id'] ?? null ) && $language === ( $response['language'] ?? null )
			? $response : $this->error( 'invalid_response', 'The product language reconcile response is invalid.' );
	}

	/**
	 * Index one bounded semantic product-document batch.
	 *
	 * @param array $documents List of `{id, document}` rows; never bulk actions or targets.
	 * @return array|WP_Error
	 */
	public function index_documents( array $documents, $language = null ) {
		if ( ! $this->enabled ) {
			return $this->error( 'disabled', 'The managed gateway transport is not enabled.' );
		}
		if ( ! XFacets_Gateway_Payload_Validator::valid_documents( $documents ) ) {
			return $this->error( 'invalid_documents', 'The managed gateway product-document batch is invalid.' );
		}

		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return $this->error( 'missing_assignment', 'A managed Environment / Index slot is required.' );
		}
		if ( ! $assignment->uses_language_partitions() ) {
			return $this->partition_sync_required();
		}

		if ( ! XFacets_Gateway_Payload_Validator::valid_language( $language ) ) {
			return $this->error( 'invalid_language', 'A canonical catalogue language is required for partition indexing.' );
		}
		$payload  = array(
			'mapping_version' => self::MAPPING_VERSION,
			'documents'       => $documents,
			'language'        => $language,
		);
		$response = $this->gateway_request(
			'/api/v1/index',
			$payload,
			array( 200 ),
			$assignment
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! XFacets_Gateway_Payload_Validator::valid_index_response( $response, $documents, $assignment, $language ) ) {
			return $this->error( 'invalid_response', 'The managed gateway index response does not match the expected contract.' );
		}

		return $response;
	}

	/**
	 * Delete one bounded batch of root-product IDs.
	 *
	 * @param int[] $ids Unique positive root-product IDs.
	 * @return array|WP_Error
	 */
	public function delete_documents( array $ids, $language = null ) {
		if ( ! $this->enabled ) {
			return $this->error( 'disabled', 'The managed gateway transport is not enabled.' );
		}
		if ( ! XFacets_Gateway_Payload_Validator::valid_delete_ids( $ids ) ) {
			return $this->error( 'invalid_delete_ids', 'The managed gateway product-delete batch is invalid.' );
		}

		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return $this->error( 'missing_assignment', 'A managed Environment / Index slot is required.' );
		}
		if ( ! $assignment->uses_language_partitions() ) {
			return $this->partition_sync_required();
		}

		if ( ! XFacets_Gateway_Payload_Validator::valid_language( $language ) ) {
			return $this->error( 'invalid_language', 'A canonical catalogue language is required for partition deletion.' );
		}
		$payload  = array(
			'mapping_version' => self::MAPPING_VERSION,
			'ids'             => $ids,
			'language'        => $language,
		);
		$response = $this->gateway_request(
			'/api/v1/delete',
			$payload,
			array( 200 ),
			$assignment
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! XFacets_Gateway_Payload_Validator::valid_delete_response( $response, $ids, $assignment, $language ) ) {
			return $this->error( 'invalid_response', 'The managed gateway delete response does not match the expected contract.' );
		}

		return $response;
	}

	/**
	 * Run one Query Debugger search through the unchanged product-search contract.
	 *
	 * Uses only the negotiated capability and entitlement this site already holds: no status or
	 * control-plane request is made, so the tool's time budget cannot be spent on negotiation.
	 * Expired evidence is reported as `debug_evidence_expired`; a normal storefront request
	 * renews it. The HTTP timeout is capped by the remaining budget.
	 *
	 * @param array       $request  Exact Elasticsearch `_search` body; no filter is applied to it.
	 * @param string|null $language Canonical catalogue language of the captured listing.
	 * @param float       $seconds  Remaining tool budget, at most 30 seconds.
	 * @return array|WP_Error
	 */
	public function debug_search( array $request, $language, float $seconds ) {
		if ( $seconds <= 0 || $seconds > 30 ) {
			return $this->error( 'debug_budget', 'The diagnostic time budget is exhausted.' );
		}
		$previous             = $this->debug_deadline;
		$deadline             = microtime( true ) + $seconds;
		$this->debug_deadline = $deadline;
		try {
			$response = $this->search_products( $request, $language );
		} finally {
			$this->debug_deadline = $previous;
		}
		// A reply that arrives after the budget is not returned as a result.
		return ! is_wp_error( $response ) && microtime( true ) > $deadline
			? $this->error( 'debug_budget', 'The diagnostic time budget is exhausted.' )
			: $response;
	}

	/**
	 * Install the product-search transmission observer and return the previous one, so nested
	 * searches can restore it.
	 *
	 * @param callable|null $observer Receives `( string $event, array $data )`.
	 * @return callable|null
	 */
	public function observe_search( ?callable $observer ): ?callable {
		$previous              = $this->search_observer;
		$this->search_observer = $observer;

		return $previous;
	}

	/**
	 * The `/api/v1/search` envelope around a final Query DSL body, exactly as it is transmitted.
	 *
	 * @param array       $request  Final Elasticsearch `_search` body.
	 * @param string|null $language Catalogue language.
	 * @return array
	 */
	public function build_search_envelope( array $request, $language ): array {
		return array(
			'query_contract_version' => self::QUERY_CONTRACT_VERSION,
			'mapping_version'        => self::MAPPING_VERSION,
			'body'                   => $request,
			'language'               => $language,
		);
	}

	/**
	 * The envelope encoded with the transmission flags: the bytes measured are the bytes sent.
	 *
	 * @param array       $request  Final Elasticsearch `_search` body.
	 * @param string|null $language Catalogue language.
	 * @return string '' when it cannot be encoded.
	 */
	public function encode_search_envelope( array $request, $language ): string {
		$encoded = wp_json_encode( $this->build_search_envelope( $request, $language ), self::JSON_FLAGS );

		return is_string( $encoded ) ? $encoded : '';
	}

	/**
	 * Run one bounded Query DSL product search.
	 *
	 * @param array $request Exact Elasticsearch `_search` body after the public final filter.
	 * @return array|WP_Error
	 */
	public function search_products( array $request, $language = null ) {
		return $this->execute_product_search( $request, $language, null );
	}

	/**
	 * Explicit local submitted-global operation; never inferred from URL or generic DSL.
	 *
	 * @param array  $request    Complete final lexical body, including hook customizations.
	 * @param string $language   Canonical catalogue language.
	 * @param string $expression Server-selected submitted expression.
	 * @return array|WP_Error
	 */
	public function search_submitted_products( array $request, string $language, string $expression ) {
		if ( 65536 < strlen( $expression ) || 1 !== preg_match( '//u', $expression ) ) {
			return $this->error( 'invalid_search_request', 'The submitted expression is invalid.' );
		}
		return $this->execute_product_search( $request, $language, $expression );
	}

	/**
	 * One submitted ranking and, only after hybrid success, one distinct exact lexical facet read.
	 * A consent change after validated success permits one original-body lexical continuation.
	 * All operations share forty seconds, current assignment and language.
	 *
	 * @return array|WP_Error Ranking and optional exact lexical facet envelope.
	 */
	public function search_submitted_listing( array $request, string $language, string $expression ) {
		$previous               = $this->listing_deadline;
		$this->listing_deadline = min( $previous ?? INF, ( $this->monotonic_clock )() + XFacets_Submitted_Search_Adapter::TRANSPORT_TIMEOUT );
		try {
			$result = $this->execute_submitted_listing( $request, $language, $expression );
			return ! is_wp_error( $result ) && $this->remaining_listing_time() <= 0 ? $this->error( 'listing_budget', 'The listing time budget is exhausted.' ) : $result;
		} finally {
			$this->listing_deadline = $previous;
		}
	}

	/** @return array|WP_Error */
	private function execute_submitted_listing( array $request, string $language, string $expression ) {
		$assignment = $this->fresh_listing_assignment();
		if ( null === $assignment ) {
			return $this->error( 'assignment_changed', 'The managed assignment is unavailable.' );
		}
		$ranking = $this->search_submitted_products( $request, $language, $expression );
		if ( is_wp_error( $ranking ) ) {
			return $ranking;
		}
		$facets = null;
		if ( 'hybrid' === ( $ranking['search']['mode'] ?? null ) ) {
			if ( ! $this->semantic_search_allowed() ) {
				$ranking = $this->continue_lexical_listing(
					$request,
					$language,
					array(
						'assignment' => $assignment,
						'deadline'   => $this->listing_deadline,
					)
				);
				return is_wp_error( $ranking ) ? $ranking : array(
					'ranking' => $ranking,
					'facets'  => null,
				);
			}
			if ( null === $this->submitted_search || ! $this->submitted_search->recognizes_storefront( $request, $expression, 2 ) ) {
				return $this->error( 'submitted_listing_unsupported', 'The ranking is not supported by this listing.' );
			}
			if ( $assignment !== $this->fresh_listing_assignment() || $this->remaining_listing_time() <= 0 ) {
				return $this->error( 'assignment_changed', 'The listing context changed or expired.' );
			}
			$facet_body                     = $request;
			$facet_body['from']             = 0;
			$facet_body['size']             = 0;
			$facet_body['track_total_hits'] = true;
			$facets                         = $this->search_products( $facet_body, $language );
			if ( is_wp_error( $facets ) ) {
				return $facets;
			}
			if ( array() !== $facets['result']['hits']['hits'] || 'eq' !== $facets['result']['hits']['total']['relation'] ) {
				return $this->error( 'invalid_response', 'The exact lexical facet response is invalid.' );
			}
		}
		if ( $assignment !== $this->fresh_listing_assignment() ) {
			return $this->error( 'assignment_changed', 'The managed assignment changed during the listing.' );
		}
		if ( null !== $facets && ! $this->semantic_search_allowed() ) {
			$ranking = $this->continue_lexical_listing(
				$request,
				$language,
				array(
					'assignment' => $assignment,
					'deadline'   => $this->listing_deadline,
				)
			);
			if ( is_wp_error( $ranking ) ) {
				return $ranking;
			}
			$facets = null;
		}
		return array(
			'ranking' => $ranking,
			'facets'  => $facets,
			'context' => array(
				'assignment' => $assignment,
				'deadline'   => $this->listing_deadline,
			),
		);
	}

	/**
	 * Preserve lexical search only after a validated hybrid success was suppressed by local OFF.
	 * The frozen context is internal listing metadata, never part of a public response.
	 *
	 * @return array|WP_Error
	 */
	public function continue_lexical_listing( array $request, string $language, array $context ) {
		if ( ! ( is_float( $context['deadline'] ?? null ) || is_int( $context['deadline'] ?? null ) ) || ! is_finite( (float) $context['deadline'] ) ) {
			return $this->error( 'listing_budget', 'The listing time budget is unavailable.' );
		}
		if ( ! is_string( $context['assignment'] ?? null ) || $context['assignment'] !== $this->fresh_listing_assignment() ) {
			return $this->error( 'assignment_changed', 'The managed assignment changed during the listing.' );
		}
		$previous                              = $this->listing_deadline;
		$previous_assignment                   = $this->lexical_continuation_assignment;
		$this->listing_deadline                = min( $previous ?? INF, $context['deadline'] );
		$this->lexical_continuation_assignment = $context['assignment'];
		try {
			if ( $this->remaining_listing_time() <= 0 ) {
				return $this->error( 'listing_budget', 'The listing time budget is exhausted.' );
			}
			$result = $this->search_products( $request, $language );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( $context['assignment'] !== $this->fresh_listing_assignment() ) {
				return $this->error( 'assignment_changed', 'The managed assignment changed during the listing.' );
			}
			return $this->remaining_listing_time() <= 0 ? $this->error( 'listing_budget', 'The listing time budget is exhausted.' ) : $result;
		} finally {
			$this->listing_deadline                = $previous;
			$this->lexical_continuation_assignment = $previous_assignment;
		}
	}

	/** A fresh SQL barrier, not the ordinary web-request memo. No identity crosses the browser. */
	private function fresh_listing_assignment(): ?string {
		$barrier = XFacets_Index_Slot_Datastore::instance()->read_barrier( true );
		if ( ! $barrier['ok'] || null !== $barrier['intent'] || null === $barrier['assignment'] ) {
			return null;
		}
		$assignment = XFacets_Index_Slot_Assignment::from_raw( $barrier['assignment'] );
		return is_wp_error( $assignment ) ? null : $assignment->serialized();
	}

	/** @phpstan-impure */
	private function remaining_listing_time(): float {
		return null === $this->listing_deadline ? INF : $this->listing_deadline - ( $this->monotonic_clock )();
	}

	/**
	 * Execute the existing transport once; protocol errors never trigger a downgrade retry.
	 *
	 * @param array       $request    Original lexical body.
	 * @param string|null $language   Catalogue language.
	 * @param string|null $expression Explicit submitted expression, or null for lexical callers.
	 * @return array|WP_Error
	 */
	private function execute_product_search( array $request, $language, ?string $expression ) {
		$semantic_deadline = null === $expression ? null : ( $this->listing_deadline ?? ( $this->monotonic_clock )() + XFacets_Submitted_Search_Adapter::TRANSPORT_TIMEOUT );
		if ( ! $this->enabled ) {
			return $this->error( 'disabled', 'The managed gateway transport is not enabled.' );
		}
		// The gateway's Query DSL bounds, checked on the exact bytes that would be sent. Nothing is
		// sent or truncated when they are exceeded.
		$budget = XFacets_Query_DSL_Budget::check( $this->encode_search_envelope( $request, $language ) );
		if ( 'budget' === $budget['kind'] ) {
			return new WP_Error(
				self::QUERY_BUDGET_ERROR,
				__( 'The search request exceeds the managed gateway query bounds; it was not sent.', 'xfacets' ),
				array(
					'violation' => $budget['violation'],
					'metrics'   => $budget['metrics'],
					'limits'    => $budget['limits'],
				)
			);
		}
		if ( 'policy' === $budget['kind'] || ! XFacets_Gateway_Payload_Validator::valid_search_request( $request ) ) {
			return $this->error( 'invalid_search_request', 'The managed gateway product-search request is invalid.' );
		}
		// A stored legacy assignment is refused before capability resolution can reach the control
		// plane or the gateway.
		$stored = XFacets_Index_Slot_Assignment::current();
		if ( $stored && ! $stored->uses_language_partitions() ) {
			return $this->partition_sync_required();
		}
		if ( null !== $this->debug_deadline && $stored ) {
			// A debugger read never renegotiates: only the capability this site already holds counts.
			$cached = XFacets_Gateway_Entitlement_Cache::read_search_capabilities( $stored, ( $this->clock )() );
			if ( null === $cached ) {
				return $this->error( 'debug_evidence_expired', 'The negotiated gateway capability has expired. Reload the storefront page.' );
			}
			if ( true !== $cached['query_dsl_v1'] ) {
				return $this->error( 'query_dsl_unavailable', 'The managed gateway does not provide the Query DSL search contract.' );
			}
		} elseif ( ! $this->query_dsl_available() ) {
			return $this->error( 'query_dsl_unavailable', 'The managed gateway does not provide the Query DSL search contract.' );
		}

		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return $this->error( 'missing_assignment', 'A managed Environment / Index slot is required.' );
		}
		if ( ! $assignment->uses_language_partitions() ) {
			return $this->partition_sync_required();
		}

		if ( ! XFacets_Gateway_Payload_Validator::valid_language( $language ) ) {
			return $this->error( 'invalid_language', 'A canonical current catalogue language is required for partition search.' );
		}
		$payload = $this->build_search_envelope( $request, $language );
		if ( null !== $expression && $this->semantic_search_allowed() && null === $this->debug_deadline ) {
			$status = $this->status();
			if ( ! is_wp_error( $status ) ) {
				$payload = $this->submitted_search->envelope( $payload, $status, $expression );
			}
		}
		$dispatched_payload = null;
		$response           = $this->gateway_request( '/api/v1/search', $payload, array( 200 ), $assignment, 2 === $payload['query_contract_version'] ? XFacets_Submitted_Search_Adapter::TRANSPORT_TIMEOUT : 30, true, $dispatched_payload );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$payload = $dispatched_payload ?? $payload;
		if ( ! XFacets_Gateway_Payload_Validator::valid_search_response( $response, $request, $assignment, $language, $payload['query_contract_version'], $expression, $payload['semantic']['contract_version'] ?? 1, $this->submitted_search ) ) {
			return $this->error( 'invalid_response', 'The managed gateway search response does not match the expected contract.' );
		}
		if ( 2 === $payload['query_contract_version'] && 'hybrid' === ( $response['search']['mode'] ?? null ) && ! $this->semantic_search_allowed() ) {
			// Only a fully validated success permits lexical continuation; never an ambiguous fault.
			return $this->continue_lexical_listing(
				$request,
				$language,
				array(
					'assignment' => $assignment->serialized(),
					'deadline'   => $semantic_deadline,
				)
			);
		}

		return $response;
	}

	/**
	 * Run the bounded semantic Search Bar operation. This is intentionally separate from the
	 * IDs-only product-search contract.
	 *
	 * @param array $request Exact suggestion request without mapping version.
	 * @return array|WP_Error
	 */
	public function suggest_products( array $request, $language = null ) {
		if ( ! $this->enabled ) {
			return $this->error( 'disabled', 'The managed gateway transport is not enabled.' );
		}
		if ( ! XFacets_Gateway_Payload_Validator::valid_suggestion_request( $request ) ) {
			return $this->error( 'invalid_suggestion_request', 'The managed gateway product-suggestion request is invalid.' );
		}
		// A stored legacy assignment is refused before capability resolution can reach the control
		// plane or the gateway.
		$stored = XFacets_Index_Slot_Assignment::current();
		if ( $stored && ! $stored->uses_language_partitions() ) {
			return $this->partition_sync_required();
		}
		if ( ! $this->suggestions_available() ) {
			return $this->error( 'suggestions_unavailable', 'The managed gateway does not provide product suggestions.' );
		}
		if ( array_key_exists( 'match', $request['fields'][0] ) && ! $this->suggestion_matches_available() ) {
			return $this->error( 'suggestion_matches_unsupported', 'The managed gateway does not support suggestion matching modes.' );
		}

		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return $this->error( 'missing_assignment', 'A managed Environment / Index slot is required.' );
		}
		if ( ! $assignment->uses_language_partitions() ) {
			return $this->partition_sync_required();
		}
		if ( ! XFacets_Gateway_Payload_Validator::valid_language( $language ) ) {
			return $this->error( 'invalid_language', 'A canonical current catalogue language is required for partition suggestions.' );
		}
		$payload             = array_merge( array( 'mapping_version' => self::MAPPING_VERSION ), $request );
		$payload['language'] = $language;
		$response            = $this->gateway_request( '/api/v1/search/suggest', $payload, array( 200 ), $assignment );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! XFacets_Gateway_Payload_Validator::valid_suggestion_response( $response, $request, $assignment, $language ) ) {
			return $this->error( 'invalid_response', 'The managed gateway suggestion response does not match the expected contract.' );
		}

		return $response;
	}

	/**
	 * Explicitly prepare the fixed Search Analytics v1 target for the connected Main slot.
	 *
	 * This administrative operation may refresh its entitlement. It never accepts or returns a
	 * physical index name, mapping, path, or Elasticsearch primitive.
	 *
	 * @return array|WP_Error
	 */
	public function setup_search_analytics() {
		if ( ! $this->enabled ) {
			return $this->error( 'disabled', 'The managed gateway transport is not enabled.' );
		}

		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment || XFacets_Index_Slot_Assignment::MAIN_SLOT !== $assignment->slot() || ! $assignment->analytics_eligible() ) {
			return $this->error( 'analytics_not_allowed', 'Search Analytics is available only for the connected Main slot.' );
		}

		$response = $this->gateway_request(
			'/api/v1/analytics/setup',
			array( 'schema_version' => 1 ),
			array( 200, 201 ),
			$assignment
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! XFacets_Gateway_Payload_Validator::has_exact_keys( $response, array( 'api_version', 'schema_version', 'slot', 'state' ) )
			|| self::API_VERSION !== $response['api_version']
			|| 1 !== $response['schema_version']
			|| $assignment->slot() !== $response['slot']
			|| ! in_array( $response['state'], array( 'created', 'already_prepared' ), true )
		) {
			return $this->error( 'invalid_response', 'The managed gateway Search Analytics setup response does not match the expected contract.' );
		}

		return $response;
	}

	/**
	 * Read one bounded Search Analytics report projection from Main.
	 *
	 * Main owns collection and lifecycle. A secondary assignment may use only the separately
	 * signed `analytics_read_main` capability; the gateway resolves slot 1 internally.
	 *
	 * @param array $filters Exact range/view/language/sort/page/per_page selection.
	 * @return array|WP_Error
	 */
	public function search_analytics_report( array $filters ) {
		if ( ! $this->enabled ) {
			return $this->error( 'disabled', 'The managed gateway transport is not enabled.' );
		}
		if ( ! XFacets_Gateway_Payload_Validator::valid_analytics_report_filters( $filters ) ) {
			return $this->error( 'invalid_analytics_report', 'The managed gateway Search Analytics report request is invalid.' );
		}

		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return $this->error( 'analytics_read_not_allowed', 'A managed assignment is required to read the Main Search Analytics report.' );
		}

		$response = $this->gateway_request(
			'/api/v1/analytics/report',
			array_merge( array( 'schema_version' => 1 ), $filters ),
			array( 200 ),
			$assignment,
			self::ANALYTICS_REPORT_TIMEOUT
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! XFacets_Gateway_Payload_Validator::valid_analytics_report_response( $response, $filters ) ) {
			return $this->error( 'invalid_response', 'The managed gateway Search Analytics report response does not match the expected contract.' );
		}

		return $response;
	}

	/**
	 * Delete only daily aggregates strictly older than the supplied safe retention cutoff.
	 *
	 * The gateway revalidates the cutoff against its own UTC clock and derives the Main analytics
	 * target internally. No physical identity or Elasticsearch primitive crosses this boundary.
	 *
	 * @return array|WP_Error
	 */
	public function cleanup_search_analytics( string $cutoff_day ) {
		if ( ! $this->enabled ) {
			return $this->error( 'disabled', 'The managed gateway transport is not enabled.' );
		}
		if ( ! XFacets_Gateway_Payload_Validator::valid_iso_day( $cutoff_day ) ) {
			return $this->error( 'invalid_analytics_cutoff', 'The Search Analytics retention cutoff is invalid.' );
		}

		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment || XFacets_Index_Slot_Assignment::MAIN_SLOT !== $assignment->slot() || ! $assignment->analytics_eligible() ) {
			return $this->error( 'analytics_not_allowed', 'Search Analytics is available only for the connected Main slot.' );
		}

		$response = $this->gateway_request(
			'/api/v1/analytics/cleanup',
			array(
				'schema_version' => 1,
				'cutoff_day'     => $cutoff_day,
			),
			array( 200 ),
			$assignment,
			self::ANALYTICS_LIFECYCLE_TIMEOUT
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! XFacets_Gateway_Payload_Validator::has_exact_keys( $response, array( 'api_version', 'schema_version', 'slot', 'cutoff_day', 'result', 'deleted_documents' ) )
			|| self::API_VERSION !== $response['api_version']
			|| 1 !== $response['schema_version']
			|| $assignment->slot() !== $response['slot']
			|| $cutoff_day !== $response['cutoff_day']
			|| ! in_array( $response['result'], array( 'complete', 'not_prepared' ), true )
			|| ! is_int( $response['deleted_documents'] )
			|| 0 > $response['deleted_documents']
			|| ( 'not_prepared' === $response['result'] && 0 !== $response['deleted_documents'] )
		) {
			return $this->error( 'invalid_response', 'The managed gateway Search Analytics cleanup response does not match the expected contract.' );
		}

		return $response;
	}

	/**
	 * Delete only the internally derived Main analytics target and optionally recreate it empty.
	 *
	 * @return array|WP_Error
	 */
	public function delete_search_analytics( bool $recreate ) {
		if ( ! $this->enabled ) {
			return $this->error( 'disabled', 'The managed gateway transport is not enabled.' );
		}

		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment || XFacets_Index_Slot_Assignment::MAIN_SLOT !== $assignment->slot() || ! $assignment->analytics_eligible() ) {
			return $this->error( 'analytics_not_allowed', 'Search Analytics is available only for the connected Main slot.' );
		}

		$response = $this->gateway_request(
			'/api/v1/analytics/delete',
			array(
				'schema_version' => 1,
				'recreate'       => $recreate,
			),
			array( 200 ),
			$assignment,
			self::ANALYTICS_LIFECYCLE_TIMEOUT
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$allowed_results = $recreate ? array( 'recreated' ) : array( 'deleted', 'not_prepared' );
		if ( ! XFacets_Gateway_Payload_Validator::has_exact_keys( $response, array( 'api_version', 'schema_version', 'slot', 'recreate', 'result' ) )
			|| self::API_VERSION !== $response['api_version']
			|| 1 !== $response['schema_version']
			|| $assignment->slot() !== $response['slot']
			|| $recreate !== $response['recreate']
			|| ! in_array( $response['result'], $allowed_results, true )
		) {
			return $this->error( 'invalid_response', 'The managed gateway Search Analytics delete response does not match the expected contract.' );
		}

		return $response;
	}

	/**
	 * Commit one already-normalized Search Analytics delta. Physical identity and ES scripting stay
	 * behind the gateway; this operation is deliberately short and best-effort.
	 *
	 * @param string $document_id Deterministic daily aggregation identifier.
	 * @param array  $delta       Exact Search Analytics v1 delta.
	 * @return array|WP_Error
	 */
	public function commit_search_analytics( string $document_id, array $delta ) {
		if ( ! $this->enabled ) {
			return $this->error( 'disabled', 'The managed gateway transport is not enabled.' );
		}
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $document_id ) || ! XFacets_Gateway_Payload_Validator::valid_analytics_delta( $document_id, $delta ) ) {
			return $this->error( 'invalid_analytics_delta', 'The managed gateway Search Analytics delta is invalid.' );
		}

		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment || XFacets_Index_Slot_Assignment::MAIN_SLOT !== $assignment->slot() || ! $assignment->analytics_eligible() ) {
			return $this->error( 'analytics_not_allowed', 'Search Analytics is available only for the connected Main slot.' );
		}

		$response = $this->gateway_request(
			'/api/v1/analytics/commit',
			array(
				'document_id' => $document_id,
				'delta'       => $delta,
			),
			array( 200 ),
			$assignment,
			self::ANALYTICS_TIMEOUT,
			false
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! XFacets_Gateway_Payload_Validator::has_exact_keys( $response, array( 'api_version', 'result', 'schema_version', 'slot' ) )
			|| self::API_VERSION !== $response['api_version']
			|| 1 !== $response['schema_version']
			|| $assignment->slot() !== $response['slot']
			|| ! in_array( $response['result'], array( 'created', 'updated' ), true )
		) {
			return $this->error( 'invalid_response', 'The managed gateway Search Analytics response does not match the expected contract.' );
		}

		return $response;
	}

	/** Drop the short-lived token after assignment/configuration changes. */
	public function flush_entitlement(): void {
		XFacets_Gateway_Entitlement_Cache::flush();
	}

	/** @return array{token:string,gateway_url:string}|WP_Error */
	private function entitlement( XFacets_Index_Slot_Assignment $assignment, bool $allow_refresh = true ) {
		$allow_refresh = $allow_refresh && null === $this->debug_deadline;
		$now           = ( $this->clock )();
		if ( ! is_int( $now ) || 0 > $now ) {
			return $this->error( 'invalid_clock', 'The managed gateway entitlement clock is unavailable.' );
		}

		$cached = XFacets_Gateway_Entitlement_Cache::read_entitlement( $assignment, $now );
		if ( null !== $cached && ( ! $allow_refresh || $cached['expires_at'] > $now + self::ENTITLEMENT_REFRESH_LEAD ) ) {
			return array(
				'token'       => $cached['token'],
				'gateway_url' => $cached['gateway_url'],
			);
		}
		if ( ! $allow_refresh ) {
			return null !== $this->debug_deadline
				? $this->error( 'debug_evidence_expired', 'The gateway entitlement has expired. Reload the storefront page.' )
				: $this->error( 'analytics_entitlement_unavailable', 'A live gateway search entitlement is required for Search Analytics delivery.' );
		}

		if ( $this->remaining_listing_time() <= 0 ) {
			return $this->error( 'listing_budget', 'The listing time budget is exhausted.' );
		}
		$issued = null === $this->listing_deadline
			? $this->control_plane->issue_gateway_entitlement( $assignment )
			: $this->control_plane->issue_gateway_entitlement( $assignment, $this->remaining_listing_time() );
		if ( is_wp_error( $issued ) ) {
			// A refresh failure may use only the token's remaining signed lifetime.
			return null !== $cached
				? array(
					'token'       => $cached['token'],
					'gateway_url' => $cached['gateway_url'],
				)
				: $issued;
		}

		$minimum_expiry = $now + 240;
		$maximum_expiry = $now + self::ENTITLEMENT_MAX_TTL;
		$gateway_url    = $this->base_url( is_array( $issued ) ? ( $issued['gateway_url'] ?? null ) : null );
		if ( is_wp_error( $gateway_url ) ) {
			return $gateway_url;
		}
		if (
			! is_array( $issued )
			|| ! is_int( $issued['expires_at'] ?? null )
			|| $minimum_expiry > $issued['expires_at']
			|| $maximum_expiry < $issued['expires_at']
		) {
			return $this->error( 'invalid_entitlement', 'The gateway entitlement lifetime is invalid.' );
		}

		return XFacets_Gateway_Entitlement_Cache::store_entitlement( $assignment, $issued, $gateway_url, $now );
	}

	/** @return array|WP_Error */
	/**
	 * One opaque identifier per gateway request, in the shape the gateway accepts, so a client
	 * failure and the gateway's own evidence describe the same request.
	 */
	private function correlation_id(): string {
		$candidate = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : '';
		if ( ! is_string( $candidate ) || 1 !== preg_match( self::REQUEST_ID_PATTERN, $candidate ) ) {
			$candidate = bin2hex( random_bytes( 16 ) );
		}

		return $candidate;
	}

	private function gateway_request( $path, array $payload, array $success_codes, XFacets_Index_Slot_Assignment $assignment, $timeout = 30, bool $allow_entitlement_refresh = true, ?array &$dispatched_payload = null ) {
		if ( ! in_array( $path, array( '/api/v1/sync/start', '/api/v1/sync/index', '/api/v1/sync/commit', '/api/v1/sync/cancel', '/api/v1/synonyms/deploy', '/api/v1/index/reconcile-language', '/api/v1/index', '/api/v1/delete', '/api/v1/search', '/api/v1/search/suggest', '/api/v1/analytics/setup', '/api/v1/analytics/report', '/api/v1/analytics/cleanup', '/api/v1/analytics/delete', '/api/v1/analytics/commit' ), true ) ) {
			return $this->error( 'invalid_operation', 'The managed gateway operation is not allowed.' );
		}

		$entitlement = $this->entitlement( $assignment, $allow_entitlement_refresh );
		if ( is_wp_error( $entitlement ) ) {
			return $entitlement;
		}
		$base_url = $this->base_url( $entitlement['gateway_url'] );
		if ( is_wp_error( $base_url ) ) {
			return $base_url;
		}

		if ( null !== $this->debug_deadline ) {
			$timeout = min( $timeout, $this->debug_deadline - microtime( true ) );
			if ( $timeout <= 0 ) {
				return $this->error( 'debug_budget', 'The diagnostic time budget is exhausted.' );
			}
		}
		$timeout = min( $timeout, $this->remaining_listing_time() );
		if ( $timeout <= 0 ) {
			return $this->error( 'listing_budget', 'The listing time budget is exhausted.' );
		}
		if ( '/api/v1/search' === $path && null !== $this->lexical_continuation_assignment && $this->lexical_continuation_assignment !== $this->fresh_listing_assignment() ) {
			return $this->error( 'assignment_changed', 'The managed assignment changed during the listing.' );
		}
		if ( '/api/v1/search' === $path && 2 === ( $payload['query_contract_version'] ?? null ) && ! $this->semantic_search_allowed() ) {
			// Consent may change during capability or entitlement I/O. Nothing has been sent yet.
			$payload = $this->build_search_envelope( $payload['body'], $payload['language'] );
			$timeout = min( $timeout, 30 );
		}
		$dispatched_payload = $payload;
		$this->request_id   = $this->correlation_id();
		$body               = wp_json_encode( $payload, self::JSON_FLAGS );
		$request_limit      = '/api/v1/search' === $path ? self::MAX_QUERY_REQUEST_BYTES : self::MAX_REQUEST_BYTES;
		if ( ! is_string( $body ) || $request_limit < strlen( $body ) ) {
			return $this->error( 'encode_failed', 'The managed gateway request could not be encoded safely.' );
		}
		$args     = array(
			'method'             => 'POST',
			'timeout'            => $timeout,
			'redirection'        => 0,
			'reject_unsafe_urls' => true,
			'headers'            => array(
				'Accept'               => 'application/json',
				'Authorization'        => 'Bearer ' . $entitlement['token'],
				'Content-Type'         => 'application/json',
				'X-XFacets-Request-Id' => $this->request_id,
			),
			'body'               => $body,
		);
		$observer = '/api/v1/search' === $path ? $this->search_observer : null;
		if ( null !== $observer ) {
			// The body exactly as it is encoded inside the transmitted envelope above.
			$observer(
				'sent',
				array(
					'body'                   => wp_json_encode( $payload['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
					'language'               => $payload['language'] ?? null,
					'request_id'             => $this->request_id,
					'query_contract_version' => $payload['query_contract_version'] ?? null,
				)
			);
		}
		$response = $this->transport
			? call_user_func( $this->transport, $base_url . $path, $args )
			: wp_remote_request( $base_url . $path, $args );
		if ( is_wp_error( $response ) ) {
			if ( null !== $observer ) {
				$observer(
					'received',
					array(
						'status'     => 0,
						'request_id' => $this->request_id,
					)
				);
			}
			return $this->error( 'transport_failed', 'The managed gateway request outcome is unavailable.' );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$echoed = wp_remote_retrieve_header( $response, 'x-xfacets-request-id' );
		if ( is_string( $echoed ) && 1 === preg_match( self::REQUEST_ID_PATTERN, $echoed ) ) {
			// The gateway decides the identifier it recorded: it may have rejected ours.
			$this->request_id = $echoed;
		}
		if ( null !== $observer ) {
			$observer(
				'received',
				array(
					'status'         => $status,
					'request_id'     => $this->request_id,
					'response_bytes' => is_string( $raw ) ? strlen( $raw ) : 0,
				)
			);
		}
		$response_limit = '/api/v1/search' === $path
			? self::MAX_QUERY_RESPONSE_BYTES
			: ( '/api/v1/search/suggest' === $path ? self::MAX_SEARCH_RESPONSE_BYTES : self::MAX_RESPONSE_BYTES );
		if ( ! is_string( $raw ) || $response_limit < strlen( $raw ) ) {
			return $this->error( 'invalid_response', 'The managed gateway returned an unreadable response.' );
		}
		$decoded = json_decode( $raw, true );
		if ( '/api/v1/search' === $path && 2 === ( $payload['query_contract_version'] ?? null ) && 200 === $status ) {
			$objects = json_decode( $raw );
			if ( ! is_object( $objects ) || ! ( ( $objects->result->aggregations ?? null ) instanceof stdClass ) ) {
				return $this->error( 'invalid_response', 'The managed gateway result object is invalid.' );
			}
		}
		if ( ! in_array( $status, $success_codes, true ) ) {
			$remote_code = $this->remote_error_code_from_decoded( $decoded );
			if ( $this->is_cutover_error( $status, $remote_code ) ) {
				$this->handle_cutover_error( $assignment );
			}
			return $this->error( $remote_code, 'The managed gateway rejected the request.', $status );
		}
		if ( ! is_array( $decoded ) || array_is_list( $decoded ) ) {
			return $this->error( 'invalid_response', 'The managed gateway returned an unreadable response.' );
		}

		return $decoded;
	}

	/** Extract a safe gateway error code from a decoded error envelope. */
	private function remote_error_code_from_decoded( $decoded ): string {
		return is_array( $decoded ) && is_string( $decoded['error']['code'] ?? null )
			&& 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $decoded['error']['code'] )
			? $decoded['error']['code']
			: 'request_failed';
	}

	/** Whether a gateway refusal indicates a server cutover or manifest reset. */
	private function is_cutover_error( int $status, string $remote_code ): bool {
		return ( 403 === $status && 'tenant_fenced' === $remote_code )
			|| ( 409 === $status && 'stale_manifest_revision' === $remote_code );
	}

	/**
	 * Flush cached entitlement/capabilities and reconcile the local slot assignment via the
	 * authoritative control plane when not constrained by Query Debugger or an exhausted budget.
	 */
	private function handle_cutover_error( XFacets_Index_Slot_Assignment $assignment ): bool {
		$this->flush_entitlement();
		if ( null !== $this->debug_deadline || $this->remaining_listing_time() <= 0 ) {
			return false;
		}

		return $this->reconcile_assignment_from_control_plane( $assignment );
	}

	/**
	 * Reconcile a stale local slot assignment against `list_slots()` after a server cutover
	 * (`sync_required` + `committed_manifest_revision = null`) or newer committed manifest.
	 */
	private function reconcile_assignment_from_control_plane( XFacets_Index_Slot_Assignment $assignment ): bool {
		if ( ! method_exists( $this->control_plane, 'list_slots' ) ) {
			return false;
		}

		$state = $this->control_plane->list_slots();
		if ( is_wp_error( $state ) || ! is_array( $state ) ) {
			return false;
		}

		$revision = $state['revision'] ?? null;
		$slots    = $state['slots'] ?? null;
		if ( ! is_int( $revision ) || $revision <= $assignment->revision() || ! is_array( $slots ) ) {
			return false;
		}

		$row = null;
		foreach ( $slots as $candidate ) {
			if ( is_array( $candidate ) && ( $candidate['slot'] ?? null ) === $assignment->slot() ) {
				$row = $candidate;
				break;
			}
		}
		if ( null === $row ) {
			return false;
		}

		$connection_state = $row['connection_state'] ?? null;
		$manifest         = $row['committed_manifest_revision'] ?? null;
		if ( 'sync_required' !== $connection_state && 'connected' !== $connection_state ) {
			return false;
		}
		if ( 'sync_required' === $connection_state && null !== $manifest ) {
			return false;
		}
		if ( 'connected' === $connection_state && ( ! is_int( $manifest ) || 1 > $manifest ) ) {
			return false;
		}

		$next_data                                = $assignment->to_array();
		$next_data['assignment_revision']         = $revision;
		$next_data['label']                       = is_string( $row['label'] ?? null ) && '' !== trim( $row['label'] ) ? trim( $row['label'] ) : $assignment->label();
		$next_data['requires_full_sync']          = 'sync_required' === $connection_state;
		$next_data['committed_manifest_revision'] = $manifest;
		if ( is_string( $row['index_mode'] ?? null ) && '' !== $row['index_mode'] ) {
			$next_data['index_mode'] = $row['index_mode'];
		}

		$updated = XFacets_Index_Slot_Assignment::from_array( $next_data );
		if ( is_wp_error( $updated ) ) {
			return false;
		}

		$stored = XFacets_Index_Slot_Assignment::replace( $assignment, $updated );
		XFacets_Index_Slot_Datastore::reset_memo();
		if ( is_wp_error( $stored ) ) {
			$current = XFacets_Index_Slot_Assignment::current();
			if ( $current instanceof XFacets_Index_Slot_Assignment && $current->revision() > $assignment->revision() ) {
				$this->flush_entitlement();
				return true;
			}
			return false;
		}

		$this->flush_entitlement();
		return true;
	}

	/** @return string|WP_Error */
	private function base_url( $managed_url ) {
		$validated = XFacets_Gateway_Payload_Validator::validate_base_url( $managed_url );
		if ( true !== $validated['ok'] ) {
			return $this->error( 'invalid_base_url', $validated['message'] );
		}

		return $validated['url'];
	}

	/**
	 * Refuse a managed product operation for a stored `legacy_v1` assignment.
	 *
	 * Only language partitions carry managed indexing, search and suggestions. A full sync moves the
	 * slot there one way; status stays available so that remedy remains reachable.
	 */
	private function partition_sync_required(): WP_Error {
		return $this->error( 'partition_sync_required', 'Run a full sync before using managed indexing, search, or suggestions.' );
	}

	private function error( $suffix, $message, $status = 0 ): WP_Error {
		$data = 0 < (int) $status ? array( 'status' => (int) $status ) : array();
		if ( is_string( $this->request_id ) && '' !== $this->request_id ) {
			// The same opaque identifier the gateway echoes, so a failure here and the gateway's
			// own record of it can be matched without exposing anything about either side.
			$data['request_id'] = $this->request_id;
		}

		return new WP_Error( 'xfacets_gateway_' . $suffix, $message, array() === $data ? null : $data );
	}
}
