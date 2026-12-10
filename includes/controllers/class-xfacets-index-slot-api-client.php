<?php
/**
 * Signed customer-plugin client for the managed index-slot control plane.
 *
 * @package XFacets/Controllers
 */

defined( 'ABSPATH' ) || exit;

use XFacets\Indexables\XFacets_Index_Slot_Assignment;

/** Keeps protected assignments in PHP and exposes only browser-safe slot metadata. */
final class XFacets_Index_Slot_API_Client {

	const INSTALLATION_ID_OPTION                     = 'xfacets_installation_id';
	const SCHEMA_VERSION                             = 1;
	const INDEX_BINDING_ENTITLEMENT_CONTRACT_VERSION = 3;
	const RELEASE_CONFIRMATION                       = 'release_slot_v1';
	const RELEASE_OUTCOME_RELEASED                   = 'released';
	const RELEASE_OUTCOME_NOT_ASSIGNED               = 'not_assigned';

	/** @var callable|null */
	private $transport;

	/** @var string|null Control-plane authority every request of this client must be signed for. */
	private $expected_authority = null;

	public function __construct( $transport = null ) {
		$this->transport = is_callable( $transport ) ? $transport : null;
	}

	/**
	 * A client whose every request is refused before transport unless it is signed for exactly
	 * this control-plane authority (XFacets_Control_Plane_Client::api_authority()). Recovery of an
	 * environment action uses it so a changed license or origin can never answer for it.
	 */
	public function with_expected_authority( string $authority ): self {
		$bound                     = clone $this;
		$bound->expected_authority = $authority;

		return $bound;
	}

	/** @return array|WP_Error Browser-safe list. */
	public function list_slots() {
		$result = $this->request( '/index-slots', 'GET' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$state = $this->validate_browser_state( $result );
		if ( ! is_wp_error( $state ) ) {
			// Mirror the validated current status so the Analytics tab can render it without a
			// network call on every page load — see XFacets_Search_Analytics_Dpa_Cache. A refused
			// list never reaches the cache, and browser input is never cached here.
			( new XFacets_Search_Analytics_Dpa_Cache() )->store( $state['search_analytics_dpa'] );
		}

		return $state;
	}

	/**
	 * Claim a slot. The coordinator passes the identity it captured for this claim (a rotated one
	 * after a disconnect) so every retry sends the same identity; it is never generated here then.
	 *
	 * @return XFacets_Index_Slot_Assignment|WP_Error
	 */
	public function claim( $slot, $expected_revision, $installation_id = null ) {
		if ( null !== $installation_id && ( ! is_string( $installation_id ) || trim( $installation_id ) !== $installation_id
			|| 8 > strlen( $installation_id ) || 200 < strlen( $installation_id ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $installation_id ) )
		) {
			return $this->error( 'invalid_claim_identity', 'The captured installation identity is invalid.' );
		}

		return $this->assignment_request(
			'/index-slots/claim',
			array(
				'schema_version'    => self::SCHEMA_VERSION,
				'slot'              => $slot,
				'installation_id'   => null === $installation_id ? $this->installation_id() : $installation_id,
				'site_url'          => home_url( '/' ),
				'expected_revision' => $expected_revision,
			)
		);
	}

	/** @return XFacets_Index_Slot_Assignment|WP_Error */
	public function switch_slot( XFacets_Index_Slot_Assignment $current, $slot, $expected_revision ) {
		return $this->assignment_request(
			'/index-slots/switch',
			array(
				'schema_version'    => self::SCHEMA_VERSION,
				'from_slot'         => $current->slot(),
				'slot'              => $slot,
				'installation_id'   => $this->installation_id(),
				'site_url'          => home_url( '/' ),
				'expected_revision' => $expected_revision,
			)
		);
	}

	/** Reconnect a database copy under a fresh installation ID; the source slot stays assigned. */
	public function reconnect_copy( $source_slot, $slot, $expected_revision, $source_installation_id, $new_installation_id ) {
		return $this->assignment_request(
			'/index-slots/reconnect-copy',
			array(
				'schema_version'         => self::SCHEMA_VERSION,
				'source_slot'            => $source_slot,
				'slot'                   => $slot,
				'source_installation_id' => $source_installation_id,
				'new_installation_id'    => $new_installation_id,
				'site_url'               => home_url( '/' ),
				'expected_revision'      => $expected_revision,
			)
		);
	}

	/** @return XFacets_Index_Slot_Assignment|WP_Error */
	public function mark_connected( XFacets_Index_Slot_Assignment $current, $committed_manifest_revision = null ) {
		$payload                                = array(
			'schema_version'    => self::SCHEMA_VERSION,
			'slot'              => $current->slot(),
			'installation_id'   => $this->installation_id(),
			'expected_revision' => $current->revision(),
		);
		$payload['committed_manifest_revision'] = $committed_manifest_revision;

		return $this->assignment_request(
			'/index-slots/connected',
			$payload
		);
	}

	/** Negotiate the irreversible language-partition mode before the first partition sync. */
	public function negotiate_language_partitions( XFacets_Index_Slot_Assignment $current ) {
		return $this->assignment_request(
			'/index-slots/mode',
			array(
				'schema_version'    => self::SCHEMA_VERSION,
				'slot'              => $current->slot(),
				'installation_id'   => $this->installation_id(),
				'expected_revision' => $current->revision(),
				'index_mode'        => XFacets_Index_Slot_Assignment::INDEX_MODE_LANGUAGE_PARTITIONS,
			)
		);
	}

	/** @return XFacets_Index_Slot_Assignment|WP_Error */
	public function reset_product_index( XFacets_Index_Slot_Assignment $current ) {
		return $this->assignment_request(
			'/index-slots/reset-product',
			array(
				'schema_version'    => self::SCHEMA_VERSION,
				'slot'              => $current->slot(),
				'installation_id'   => $this->installation_id(),
				'expected_revision' => $current->revision(),
				'confirmation'      => 'reset_product_index_v1',
			)
		);
	}

	/**
	 * Read the CP preference for a current protected assignment, without local writes.
	 *
	 * Callers must use the existing scoped connection and copy/origin guard, never browser-supplied
	 * assignment data. This assignment model exposes no installation hash; the CP verifies the
	 * saved installation identity against its exact binding. No missing identity is generated.
	 *
	 * @return array|WP_Error Validated preference, not coverage or background readiness.
	 */
	public function semantic_search_consent( XFacets_Index_Slot_Assignment $current ) {
		return $this->semantic_search_consent_request( $current );
	}

	/** Ask CP for the eligibility of the same signed owner before opt-in. */
	public function semantic_search_availability( XFacets_Index_Slot_Assignment $current ) {
		return $this->semantic_search_consent_request( $current, array( 'include_availability' => true ) );
	}

	/**
	 * Update the CP preference using the consent revision previously read for this assignment.
	 *
	 * A refusal or uncertain acknowledgement is returned once; callers must reconcile with a read
	 * before deciding whether another mutation is appropriate. No local preference is persisted.
	 *
	 * @param XFacets_Index_Slot_Assignment $current Current protected, origin-checked assignment.
	 * @param bool                          $enabled Requested preference; strict boolean only.
	 * @param int                           $expected_consent_revision Last observed consent revision.
	 * @return array|WP_Error
	 */
	public function set_semantic_search_consent( XFacets_Index_Slot_Assignment $current, $enabled, $expected_consent_revision ) {
		if ( ! is_bool( $enabled ) || ! is_int( $expected_consent_revision )
			|| 0 > $expected_consent_revision || 2147483647 < $expected_consent_revision ) {
			return $this->error( 'invalid_semantic_search_consent', 'The Semantic Search preference is invalid.' );
		}
		return $this->semantic_search_consent_request(
			$current,
			array(
				'enabled'                   => $enabled,
				'expected_consent_revision' => $expected_consent_revision,
			)
		);
	}

	/** @return array|WP_Error */
	private function semantic_search_consent_request( XFacets_Index_Slot_Assignment $current, array $extra = array() ) {
		$row      = class_exists( 'XFacets_Index_Slot_Datastore' )
			? XFacets_Index_Slot_Datastore::instance()->read( self::INSTALLATION_ID_OPTION )
			: array(
				'ok'    => true,
				'value' => get_option( self::INSTALLATION_ID_OPTION, '' ),
			);
		$identity = $row['ok'] ? $row['value'] : null;
		if ( ! is_string( $identity ) || trim( $identity ) !== $identity
			|| 8 > strlen( $identity ) || 200 < strlen( $identity ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $identity )
			|| 2147483647 < $current->revision() ) {
			return $this->error( 'invalid_semantic_search_consent_context', 'The saved Semantic Search assignment context is unavailable.' );
		}
		$result = $this->request(
			'/index-slots/semantic-search-consent',
			'POST',
			array_merge(
				array(
					'action'            => 'semantic_search_consent',
					'schema_version'    => self::SCHEMA_VERSION,
					'slot'              => $current->slot(),
					'installation_id'   => $identity,
					'expected_revision' => $current->revision(),
				),
				$extra
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$keys = array_keys( $result );
		sort( $keys, SORT_STRING );
		$availability  = isset( $extra['include_availability'] );
		$expected_keys = $availability
			? array( 'assignment_revision', 'available_to_enable', 'consent_revision', 'enabled', 'schema_version' )
			: array( 'assignment_revision', 'consent_revision', 'enabled', 'schema_version' );
		if ( $expected_keys !== $keys
			|| self::SCHEMA_VERSION !== $result['schema_version']
			|| $current->revision() !== $result['assignment_revision']
			|| ! is_bool( $result['enabled'] ) || ! is_int( $result['consent_revision'] )
			|| 0 > $result['consent_revision'] || 2147483647 < $result['consent_revision']
			|| ( $result['enabled'] && in_array( $result['consent_revision'], array( 0, 2147483647 ), true ) )
			|| ( $availability && ! is_bool( $result['available_to_enable'] ) )
			|| ( isset( $extra['enabled'] ) && ( $extra['enabled'] !== $result['enabled'] || $extra['expected_consent_revision'] + 1 !== $result['consent_revision'] ) ) ) {
			return $this->error( 'invalid_semantic_search_consent_response', 'The Semantic Search response does not match the protected request.' );
		}
		return $result;
	}

	/**
	 * Send one confirmed release of this installation's own slot to the control plane.
	 *
	 * Every argument is the context captured when the merchant confirmed the disconnect; a retry
	 * resends exactly that context. Nothing here reads, generates, rotates or stores an installation
	 * identity, advances the revision, lists, migrates, resets, or touches quota, entitlement, the
	 * stored assignment or any other option. The caller must bind the context to the current site
	 * URL and stored identity before calling: a URL stored in a database copy is not proof of
	 * where the request comes from.
	 *
	 * `released` means this request released the slot. `not_assigned` only observes that the
	 * installation owns no slot at the control plane's current revision; it never attributes that
	 * state to this or an earlier request. Transport failures and every non-200 answer keep the
	 * typed errors of request().
	 *
	 * @param int    $slot              Slot owned at confirmation (1-3).
	 * @param int    $expected_revision Registry revision observed at confirmation.
	 * @param string $site_url          Site URL the slot was claimed with, as home_url( '/' ) sent it.
	 * @param string $installation_id   Installation identity that owned the slot at confirmation.
	 * @return array{schema_version:int,outcome:string,slot:int,assignment_revision:int}|WP_Error
	 */
	public function release_slot( $slot, $expected_revision, $site_url, $installation_id ) {
		if ( ! is_int( $slot ) || 1 > $slot || XFacets_Index_Slot_Assignment::MAX_SLOTS < $slot
			|| ! is_int( $expected_revision ) || 0 > $expected_revision || PHP_INT_MAX === $expected_revision
			|| ! is_string( $site_url ) || '' === $site_url || ! $this->valid_site_url( $site_url )
			|| false === filter_var( $site_url, FILTER_VALIDATE_URL )
			|| ! is_string( $installation_id ) || trim( $installation_id ) !== $installation_id
			|| 8 > strlen( $installation_id ) || 200 < strlen( $installation_id )
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $installation_id )
		) {
			return $this->error( 'invalid_release_context', 'The confirmed environment disconnect context is invalid.' );
		}

		$result = $this->request(
			'/index-slots/release',
			'POST',
			array(
				'schema_version'    => self::SCHEMA_VERSION,
				'slot'              => $slot,
				'installation_id'   => $installation_id,
				'site_url'          => $site_url,
				'expected_revision' => $expected_revision,
				'confirmation'      => self::RELEASE_CONFIRMATION,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$keys        = array( 'assignment_revision', 'outcome', 'schema_version', 'slot' );
		$actual_keys = array_keys( $result );
		sort( $actual_keys );
		$outcome  = $result['outcome'] ?? null;
		$revision = $result['assignment_revision'] ?? null;
		if ( $keys !== $actual_keys
			|| self::SCHEMA_VERSION !== ( $result['schema_version'] ?? null )
			|| $slot !== ( $result['slot'] ?? null )
			|| ! is_int( $revision )
			|| ( self::RELEASE_OUTCOME_RELEASED === $outcome && $expected_revision + 1 !== $revision )
			|| ( self::RELEASE_OUTCOME_NOT_ASSIGNED === $outcome && $expected_revision > $revision )
			|| ! in_array( $outcome, array( self::RELEASE_OUTCOME_RELEASED, self::RELEASE_OUTCOME_NOT_ASSIGNED ), true )
		) {
			return $this->error( 'invalid_release_response', 'The environment disconnect response does not match the confirmed request.' );
		}

		return $result;
	}

	/**
	 * Reserve product capacity for this installation against all three subscription slots.
	 *
	 * The client sends no index name and no observed Elasticsearch count. Both remain under the
	 * control plane's authority; the response is accepted only when it matches the protected
	 * assignment and the exact quota schema.
	 *
	 * @return array|WP_Error
	 */
	public function reserve_quota( XFacets_Index_Slot_Assignment $current, $operation, $desired_products ) {
		$payload = array(
			'schema_version'    => self::SCHEMA_VERSION,
			'slot'              => $current->slot(),
			'installation_id'   => $this->installation_id(),
			'expected_revision' => $current->revision(),
			'operation'         => $operation,
			'desired_products'  => $desired_products,
		);
		$result  = $this->request( '/index-slots/quota', 'POST', $payload );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$quota = $this->validate_quota( $result, $current, $operation );
		if ( is_wp_error( $quota ) ) {
			return $quota;
		}

		if ( $quota['assignment_revision'] > $current->revision() ) {
			$refreshed = $current->with_revision( $quota['assignment_revision'] );
			if ( is_wp_error( $refreshed ) ) {
				return $refreshed;
			}
			// Only the exact bytes this caller read are refreshed; a release or newer claim wins.
			$stored = XFacets_Index_Slot_Assignment::replace( $current, $refreshed );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}
		}

		return $quota;
	}

	/**
	 * Issue the short-lived bearer token accepted by the assigned managed-node gateway.
	 *
	 * The request contains only protected logical assignment context. The compact token remains
	 * opaque here; the gateway verifies and binds its signed claims to the provisioned node.
	 *
	 * @return array|WP_Error Exact public entitlement envelope.
	 */
	public function issue_gateway_entitlement( XFacets_Index_Slot_Assignment $current, ?float $timeout = null ) {
		$result = $this->request(
			'/index-slots/entitlement',
			'POST',
			array(
				'schema_version'               => self::SCHEMA_VERSION,
				'slot'                         => $current->slot(),
				'installation_id'              => $this->installation_id(),
				'expected_revision'            => $current->revision(),
				// Popular Facets is local; product search needs only the deployed v3 contract.
				'entitlement_contract_version' => self::INDEX_BINDING_ENTITLEMENT_CONTRACT_VERSION,
			),
			$timeout
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$keys        = array( 'contract_version', 'token_type', 'expires_in', 'expires_at', 'gateway_url', 'token' );
		$actual_keys = is_array( $result ) ? array_keys( $result ) : array();
		sort( $keys );
		sort( $actual_keys );
		if (
			$keys !== $actual_keys
			// The client requests only the index-binding contract; any other answer fails closed.
			|| self::INDEX_BINDING_ENTITLEMENT_CONTRACT_VERSION !== ( $result['contract_version'] ?? null )
			|| 'Bearer' !== ( $result['token_type'] ?? null )
			|| 300 !== ( $result['expires_in'] ?? null )
			|| ! is_int( $result['expires_at'] ?? null )
			|| 0 >= $result['expires_at']
			|| ! is_string( $result['token'] ?? null )
			|| 4096 < strlen( $result['token'] )
			|| 1 !== preg_match( '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $result['token'] )
			|| ! $this->valid_gateway_url( $result['gateway_url'] ?? null )
		) {
			return $this->error( 'invalid_gateway_entitlement', 'The gateway entitlement response does not match the expected contract.' );
		}

		return $result;
	}

	/** The authenticated control plane may select a managed HTTPS node, never an ES origin. */
	private function valid_gateway_url( $value ): bool {
		if ( ! is_string( $value ) || '' === $value || 2048 < strlen( $value ) ) {
			return false;
		}
		$parts = wp_parse_url( $value );
		$host  = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';

		return is_array( $parts )
			&& 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			&& 1 === preg_match( '/^[a-z0-9.-]+$/', $host )
			&& str_ends_with( $host, '.wpxfacets.com' )
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! isset( $parts['port'] )
			&& ! isset( $parts['query'] ) && ! isset( $parts['fragment'] )
			&& ( ! isset( $parts['path'] ) || '' === $parts['path'] || '/' === $parts['path'] );
	}

	/** @return XFacets_Index_Slot_Assignment|WP_Error */
	private function assignment_request( $path, array $payload ) {
		$result = $this->request( $path, 'POST', $payload );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return XFacets_Index_Slot_Assignment::from_array( $result );
	}

	/** @return array|WP_Error */
	private function request( $path, $method, array $payload = array(), ?float $timeout = null ) {
		$args = array(
			'method'  => $method,
			'timeout' => null === $timeout ? 15 : min( 15, max( 0.001, $timeout ) ),
		);
		if ( 'POST' === $method ) {
			$body = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES );
			if ( false === $body ) {
				return $this->error( 'encode_failed', 'The index-slot request could not be encoded.' );
			}
			$args['headers'] = array( 'Content-Type' => 'application/json' );
			$args['body']    = $body;
		}
		if ( null !== $this->expected_authority ) {
			// Enforced by the signer against the very settings it signs with; never transmitted.
			$args['xfacets_expected_authority'] = $this->expected_authority;
		}

		$response = $this->transport
			? call_user_func( $this->transport, $path, $args )
			: XFacets_Control_Plane_Client::authenticated_api_request( $path, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $status ) {
			$remote_code = is_array( $body ) && is_string( $body['code'] ?? null )
				? preg_replace( '/[^a-z0-9_]/', '', strtolower( $body['code'] ) )
				: 'request_failed';
			$message     = is_array( $body ) && is_string( $body['message'] ?? null ) && '' !== trim( $body['message'] )
				? trim( $body['message'] )
				: __( 'The index-slot control plane rejected the request.', 'xfacets' );

			return new WP_Error(
				'xfacets_index_slot_control_plane_' . $remote_code,
				$message,
				array( 'status' => $status )
			);
		}
		if ( ! is_array( $body ) ) {
			return $this->error( 'invalid_response', 'The index-slot control plane returned an unreadable response.' );
		}

		return $body;
	}

	/** @return array|WP_Error */
	private function validate_browser_state( $state ) {
		// The current control plane always returns the DPA status and the per-row partition state.
		$keys        = array( 'schema_version', 'max_slots', 'revision', 'slots', 'search_analytics_dpa' );
		$actual_keys = is_array( $state ) ? array_keys( $state ) : array();
		sort( $keys );
		sort( $actual_keys );
		if ( $keys !== $actual_keys
			|| self::SCHEMA_VERSION !== ( $state['schema_version'] ?? null )
			|| XFacets_Index_Slot_Assignment::MAX_SLOTS !== ( $state['max_slots'] ?? null )
			|| ! is_int( $state['revision'] ?? null )
			|| 0 > $state['revision']
			|| ! is_array( $state['slots'] ?? null )
			|| XFacets_Index_Slot_Assignment::MAX_SLOTS !== count( $state['slots'] )
			|| ! $this->valid_dpa_status( $state['search_analytics_dpa'] ?? null )
		) {
			return $this->error( 'invalid_list', 'The index-slot list does not match the expected contract.' );
		}

		$row_keys = array( 'slot', 'role', 'label', 'site_url', 'connection_state', 'analytics_eligible', 'index_mode', 'committed_manifest_revision' );
		sort( $row_keys );
		$states = array( 'unassigned', 'connected', 'switching', 'sync_required', 'error' );
		foreach ( array_values( $state['slots'] ) as $index => $row ) {
			$actual_row_keys = is_array( $row ) ? array_keys( $row ) : array();
			sort( $actual_row_keys );
			$slot    = $index + 1;
			$is_main = 1 === $slot;
			if ( $row_keys !== $actual_row_keys
				|| $slot !== ( $row['slot'] ?? null )
				|| ( $is_main ? 'main' : 'secondary' ) !== ( $row['role'] ?? null )
				|| $is_main !== ( $row['analytics_eligible'] ?? null )
				|| ! is_string( $row['label'] ?? null )
				|| '' === trim( $row['label'] )
				|| 80 < ( function_exists( 'mb_strlen' ) ? mb_strlen( $row['label'], 'UTF-8' ) : strlen( $row['label'] ) )
				|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $row['label'] )
				|| ! is_string( $row['site_url'] ?? null )
				|| ! $this->valid_site_url( $row['site_url'] )
				|| ! in_array( $row['connection_state'] ?? null, $states, true )
			) {
				return $this->error( 'invalid_list', 'The index-slot list contains an invalid environment.' );
			}
			// Every current row uses language partitions; an unassigned or fresh row may have no manifest.
			$mode              = $row['index_mode'];
			$manifest_revision = $row['committed_manifest_revision'];
			if ( XFacets_Index_Slot_Assignment::INDEX_MODE_LANGUAGE_PARTITIONS !== $mode
				|| ( null !== $manifest_revision && ( ! is_int( $manifest_revision ) || 1 > $manifest_revision ) )
			) {
				return $this->error( 'invalid_list', 'The index-slot list contains an invalid partition state.' );
			}
		}

		return $state;
	}

	/** @return array|WP_Error */
	/**
	 * The subscription-level DPA status object frozen in
	 * work/search-analytics-dpa-onboarding.md's "Read state" API contract --
	 * exactly {status, version, accept_url}. The retired managed Facet Usage purpose's former
	 * fourth field is rejected like any other unknown field, and nothing is cached.
	 */
	private function valid_dpa_status( $dpa ): bool {
		if ( ! is_array( $dpa ) ) {
			return false;
		}
		$keys        = array( 'accept_url', 'status', 'version' );
		$actual_keys = array_keys( $dpa );
		sort( $actual_keys );
		if ( $keys !== $actual_keys ) {
			return false;
		}

		$statuses = array( 'dpa_required', 'accepted_current', 'accepted_outdated', 'unavailable' );
		if ( ! in_array( $dpa['status'] ?? null, $statuses, true ) ) {
			return false;
		}
		if ( null !== $dpa['version'] && ( ! is_string( $dpa['version'] ) || '' === $dpa['version'] || 80 < strlen( $dpa['version'] ) ) ) {
			return false;
		}
		return $this->valid_accept_url( $dpa['accept_url'] ?? null );
	}

	/**
	 * The DPA acceptance link must be an approved wpxfacets.com HTTPS page, never a token-bearing
	 * URL. A configured local control plane may return its own same-site HTTP URL so the complete
	 * DPA flow remains testable on localhost; that exception is pinned to the exact configured API
	 * origin and WordPress path prefix rather than allowing arbitrary localhost links.
	 */
	private function valid_accept_url( $value ): bool {
		if ( ! is_string( $value ) || '' === $value || 2048 < strlen( $value ) ) {
			return false;
		}
		$parts = wp_parse_url( $value );
		$host  = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
		if (
			! is_array( $parts )
			|| 1 !== preg_match( '/^[a-z0-9.-]+$/', $host )
			|| isset( $parts['user'] ) || isset( $parts['pass'] )
			|| isset( $parts['query'] ) || isset( $parts['fragment'] )
		) {
			return false;
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( 'https' === $scheme && str_ends_with( $host, '.wpxfacets.com' ) ) {
			return true;
		}

		$api_parts = wp_parse_url( XFacets_Control_Plane_Client::get_api_base() );
		if ( ! is_array( $api_parts ) ) {
			return false;
		}

		$api_scheme = strtolower( (string) ( $api_parts['scheme'] ?? '' ) );
		$api_host   = strtolower( (string) ( $api_parts['host'] ?? '' ) );
		$api_port   = isset( $api_parts['port'] ) ? (int) $api_parts['port'] : ( 'https' === $api_scheme ? 443 : 80 );
		$value_port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );

		if ( $scheme !== $api_scheme || $host !== $api_host || $value_port !== $api_port ) {
			return false;
		}

		$api_path    = (string) ( $api_parts['path'] ?? '' );
		$wp_json_at  = strpos( $api_path, '/wp-json/' );
		$site_prefix = false === $wp_json_at ? '' : rtrim( substr( $api_path, 0, $wp_json_at ), '/' );
		$accept_path = (string) ( $parts['path'] ?? '/' );

		return '' === $site_prefix
			|| $accept_path === $site_prefix
			|| str_starts_with( $accept_path, $site_prefix . '/' );
	}

	private function validate_quota( $quota, XFacets_Index_Slot_Assignment $assignment, $operation ) {
		$keys        = array(
			'schema_version',
			'quota_revision',
			'assignment_revision',
			'slot',
			'operation',
			'limited',
			'total_limit',
			'used_total',
			'slot_used',
			'other_slots_committed',
			'slot_capacity',
			'available_additions',
			'over_limit',
			'lease_expires_gmt',
		);
		$actual_keys = is_array( $quota ) ? array_keys( $quota ) : array();
		sort( $keys );
		sort( $actual_keys );
		if (
			$keys !== $actual_keys
			|| self::SCHEMA_VERSION !== ( $quota['schema_version'] ?? null )
			|| ! is_int( $quota['assignment_revision'] ?? null )
			|| $assignment->revision() > $quota['assignment_revision']
			|| $assignment->slot() !== ( $quota['slot'] ?? null )
			|| ! in_array( $operation, array( 'full_sync', 'incremental' ), true )
			|| $operation !== ( $quota['operation'] ?? null )
			|| ! is_bool( $quota['limited'] ?? null )
			|| ! is_bool( $quota['over_limit'] ?? null )
		) {
			return $this->error( 'invalid_quota', 'The index-slot quota response does not match the protected assignment.' );
		}

		if ( false === $quota['limited'] ) {
			if (
				0 !== $quota['quota_revision']
				|| 0 !== $quota['total_limit']
				|| null !== $quota['used_total']
				|| null !== $quota['slot_used']
				|| null !== $quota['other_slots_committed']
				|| 0 !== $quota['slot_capacity']
				|| null !== $quota['available_additions']
				|| false !== $quota['over_limit']
				|| '' !== $quota['lease_expires_gmt']
			) {
				return $this->error( 'invalid_quota', 'The unlimited index-slot quota response is invalid.' );
			}

			return $quota;
		}

		$integer_fields = array(
			'quota_revision',
			'total_limit',
			'used_total',
			'slot_used',
			'other_slots_committed',
			'slot_capacity',
			'available_additions',
		);
		foreach ( $integer_fields as $field ) {
			if ( ! is_int( $quota[ $field ] ) || 0 > $quota[ $field ] ) {
				return $this->error( 'invalid_quota', 'The limited index-slot quota response contains an invalid count.' );
			}
		}
		if (
			0 === $quota['quota_revision']
			|| 0 === $quota['total_limit']
			|| $quota['used_total'] < $quota['slot_used']
			|| max( 0, $quota['slot_capacity'] - $quota['slot_used'] ) !== $quota['available_additions']
			|| ! is_string( $quota['lease_expires_gmt'] )
			|| 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $quota['lease_expires_gmt'] )
			|| ( 'full_sync' === $operation && true === $quota['over_limit'] )
			|| ( false === $quota['over_limit'] && $quota['other_slots_committed'] + $quota['slot_capacity'] > $quota['total_limit'] )
		) {
			return $this->error( 'invalid_quota', 'The limited index-slot quota response is internally inconsistent.' );
		}

		return $quota;
	}

	private function valid_site_url( $url ): bool {
		if ( '' === $url ) {
			return true;
		}
		if ( 2048 < strlen( $url ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		return is_array( $parts )
			&& in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true )
			&& ! empty( $parts['host'] )
			&& ! isset( $parts['user'] )
			&& ! isset( $parts['pass'] )
			&& ! isset( $parts['fragment'] );
	}

	private function installation_id(): string {
		// The identity rotates on a claim after a disconnect, so a stale object-cache copy must not
		// keep sending the previous one. Fall back to the option API only where SQL is unavailable.
		$row    = class_exists( 'XFacets_Index_Slot_Datastore' ) ? XFacets_Index_Slot_Datastore::instance()->read( self::INSTALLATION_ID_OPTION ) : array( 'ok' => false );
		$stored = $row['ok'] ? (string) $row['value'] : get_option( self::INSTALLATION_ID_OPTION, '' );
		if ( is_string( $stored ) && 8 <= strlen( $stored ) && 200 >= strlen( $stored ) ) {
			return $stored;
		}

		$created = wp_generate_uuid4();
		update_option( self::INSTALLATION_ID_OPTION, $created, false );
		return $created;
	}

	private function error( $suffix, $message ): WP_Error {
		return new WP_Error( 'xfacets_index_slot_' . $suffix, $message );
	}
}
