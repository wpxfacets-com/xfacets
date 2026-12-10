<?php
/**
 * Durable local-off and scoped CP withdrawal; no background enablement.
 *
 * @package XFacets/Gateway
 */
defined( 'ABSPATH' ) || exit;

final class XFacets_AI_Search_Lifecycle {
	const RETRY_HOOK = 'xfacets_ai_search_withdrawal_retry';
	const GROUP      = 'xfacets-ai-search';
	const DELAYS     = array( 60, 300, 1800 );
	private $store;
	private $api;
	private $coordinator;
	private $uuid;
	private $schedule;
	private $flush_entitlement;

	/** Explicit ports keep the same production lock, signer and scope guard callable in tests. */
	public function __construct( array $dependencies = array() ) {
		$this->store             = $dependencies['store'] ?? XFacets_Index_Slot_Datastore::instance();
		$this->api               = $dependencies['api'] ?? new XFacets_Index_Slot_API_Client();
		$this->coordinator       = $dependencies['coordinator'] ?? new XFacets_Index_Slot_Coordinator(
			array(
				'store' => $this->store,
				'api'   => $this->api,
			)
		);
		$this->uuid              = $dependencies['uuid'] ?? static fn(): string => wp_generate_uuid4();
		$this->schedule          = $dependencies['schedule'] ?? null;
		$this->flush_entitlement = isset( $dependencies['flush_entitlement'] ) && is_callable( $dependencies['flush_entitlement'] )
			? $dependencies['flush_entitlement']
			: static function (): void {
				if ( class_exists( 'XFacets_Gateway_Client' ) ) {
					( new XFacets_Gateway_Client() )->flush_entitlement();
				} elseif ( function_exists( 'delete_transient' ) ) {
					delete_transient( 'xfacets_gateway_entitlement_v1' );
					delete_transient( 'xfacets_gateway_capabilities_v1' );
				}
			};
	}

	/** Explicit administrator decision. The durable compensating withdrawal precedes all CP I/O. */
	public function request( bool $enabled ) {
		return $this->decision( $enabled, true );
	}

	/** Stop before credentials/identity are removed. Remote withdrawal remains explicitly pending. */
	public function stop_locally( bool $already_locked = false ) {
		return $this->decision( false, false, $already_locked );
	}

	private function decision( bool $enabled, bool $send, bool $already_locked = false ) {
		$action = function () use ( $enabled, $send ) {
			$old = $this->load();
			if ( is_wp_error( $old ) ) {
				return $old; }
			if ( ! $send && ! $old['state']['enabled'] && ! $old['state']['pending'] ) {
				return $this->projection(); }
			if ( $enabled && $old['state']['pending'] ) {
				return $this->error( 'withdrawal_pending' ); }
			$local   = $this->coordinator->consent_context( false );
			$context = is_wp_error( $local ) ? null : $local['context'];
			if ( is_wp_error( $local ) && ! $old['state']['enabled'] && ! $old['state']['pending'] ) {
				return $enabled ? $local : $this->projection(); }
			if ( ( $old['state']['enabled'] || $old['state']['pending'] ) && null !== $old['state']['context'] ) {
				$context = $old['state']['context']; }
			$state = array(
				'schema_version' => 1,
				'operation'      => ( $this->uuid )(),
				'enabled'        => false,
				'pending'        => true,
				'attempt'        => 0,
				'context'        => $context,
			);
			$saved = $this->save( $old, $state );
			if ( is_wp_error( $saved ) ) {
				return $saved; }
			( $this->flush_entitlement )();
			$scheduled = $this->schedule_pending( $state );
			if ( $enabled && ! $scheduled ) {
				if ( ! $old['state']['enabled'] && ! $old['state']['pending'] ) {
					$state['pending'] = false;
					$this->save( $saved, $state ); }
				return $this->error( 'scheduler_unavailable' );
			}
			if ( ! $send ) {
				return $this->projection(); }
			if ( is_wp_error( $local ) ) {
				return $local; }
			$enable_sent = false;
			$result      = $this->execute( $saved, $enabled, $enable_sent );
			if ( $enabled && is_wp_error( $result ) && ! $enable_sent && ! $old['state']['enabled'] && ! $old['state']['pending'] ) {
				$state['pending'] = false;
				$this->save( $saved, $state );
			}
			return $result;
		};
		return $already_locked ? ( $this->store->owns_lock() ? $action() : $this->error( 'busy' ) ) : $this->locked( $action );
	}

	/** Called only after the environment coordinator positively verifies a different source URL. */
	public function detach_copy() {
		if ( ! $this->store->owns_lock() ) {
			return $this->error( 'busy' ); }
		$old = $this->load();
		if ( is_wp_error( $old ) ) {
			return $old; }
		$done = $this->save( $old, XFacets_AI_Search_Settings::initial() );
		if ( ! is_wp_error( $done ) ) {
			( $this->flush_entitlement )(); }
		return $done;
	}

	/** A validated CP release/switch removed this exact old assignment and cleared its consent. */
	public function settle_removed( array $context ) {
		if ( ! $this->store->owns_lock() ) {
			return $this->error( 'busy' ); }
		$old = $this->load();
		if ( is_wp_error( $old ) ) {
			return $old; }
		$s = $old['state'];
		if ( $s['context'] !== $context || $s['enabled'] || ! $s['pending'] ) {
			return true; }
		$s['pending'] = false;
		$done         = $this->save( $old, $s );
		if ( ! is_wp_error( $done ) ) {
			( $this->flush_entitlement )(); }
		return $done;
	}

	/** Scheduler callbacks carry only a disposable operation ID; state is always reread. */
	public function retry( string $operation, ?int $expected_attempt = null ) {
		return $this->locked(
			function () use ( $operation, $expected_attempt ) {
				$old = $this->load();
				if ( is_wp_error( $old ) ) {
					return $old; }
				$s = $old['state'];
				if ( ! $s['pending'] || $s['operation'] !== $operation || $s['attempt'] >= count( self::DELAYS ) || ( null !== $expected_attempt && $s['attempt'] !== $expected_attempt ) ) {
					return $this->projection(); }
				++$s['attempt'];
				$saved = $this->save( $old, $s );
				if ( is_wp_error( $saved ) ) {
					return $saved; }
				$this->schedule_pending( $s );
				return $this->execute( $saved, false );
			}
		);
	}

	/** Browser-safe local state; no readiness or remote completion is inferred. */
	public function projection(): array {
		$old = $this->load();
		return is_wp_error( $old ) ? array(
			'enabled'            => false,
			'withdrawal_pending' => true,
			'retry_exhausted'    => true,
		)
			: array(
				'enabled'            => XFacets_AI_Search_Settings::enabled(),
				'withdrawal_pending' => $old['state']['pending'],
				'retry_exhausted'    => $old['state']['pending'] && $old['state']['attempt'] >= 3,
			);
	}

	/** Read the signed private eligibility without opening the local consent gate. */
	public function availability(): ?bool {
		$result = $this->locked(
			function () {
				$before = $this->coordinator->consent_context();
				if ( is_wp_error( $before ) ) {
						return null;
				}
				$api    = $this->api->with_expected_authority( $before['context']['authority'] );
				$remote = $api->semantic_search_availability( $before['assignment'] );
				if ( is_wp_error( $remote ) || ! $this->store->owns_lock() ) {
					return null;
				}
				$after = $this->coordinator->consent_context( false );
				if ( is_wp_error( $after ) || $before['context'] !== $after['context']
				|| $after['assignment']->with_revision( $before['assignment']->revision() )->serialized() !== $before['assignment']->serialized() ) {
						return null;
				}
				return $remote['available_to_enable'];
			}
		);
		return is_bool( $result ) ? $result : null;
	}

	private function execute( array $saved, bool $enable, ?bool &$enable_sent = null ) {
		$s     = $saved['state'];
		$guard = $this->guard( $s, true );
		if ( is_wp_error( $guard ) ) {
			return $guard; }
		$api      = $this->api->with_expected_authority( $s['context']['authority'] );
		$dispatch = $guard['assignment'];
		$remote   = $api->semantic_search_consent( $dispatch );
		if ( is_wp_error( $remote ) ) {
			return $remote; }
		$guard = $this->guard( $s, false );
		if ( is_wp_error( $guard ) ) {
			return $guard; }
		// Even an already-off read needs a revisioned withdrawal to fence a delayed enable.
		// The terminal revision is permanently disabled; its read already fences every enable.
		if ( $enable || 2147483647 !== $remote['consent_revision'] ) {
			$enable_sent = $enable;
			$remote      = $api->set_semantic_search_consent( $dispatch, $enable, $remote['consent_revision'] );
			if ( is_wp_error( $remote ) ) {
				return $remote; }
		}
		$guard = $this->guard( $s, false );
		if ( is_wp_error( $guard ) ) {
			return $guard; }
		$s['enabled'] = $enable;
		$s['pending'] = false;
		$done         = $this->save( $saved, $s );
		if ( ! is_wp_error( $done ) ) {
			( $this->flush_entitlement )(); }
		return is_wp_error( $done ) ? $done : $this->projection();
	}

	private function guard( array $state, bool $origin ) {
		$current = $this->load();
		if ( is_wp_error( $current ) || $current['state'] !== $state || null === $state['context'] || ! $this->store->owns_lock() ) {
			return $this->error( 'context_changed' ); }
		$scope = $this->coordinator->consent_context( $origin );
		return ! is_wp_error( $scope ) && $scope['context'] === $state['context'] ? $scope : $this->error( 'context_changed' );
	}

	private function load() {
		$row   = $this->store->read( XFacets_AI_Search_Settings::OPTION );
		$state = $row['ok'] ? XFacets_AI_Search_Settings::decode( $row['value'] ) : null;
		// A pre-lifecycle boolean option was only an inactive prerequisite, never confirmed consent.
		if ( null === $state && $row['ok'] && is_string( $row['value'] ) ) {
			$legacy = @unserialize( $row['value'], array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Legacy gate is kept off.
			if ( is_array( $legacy ) && array( 'enabled' ) === array_keys( $legacy ) && is_bool( $legacy['enabled'] ) ) {
				$state = XFacets_AI_Search_Settings::initial(); }
		}
		return null === $state ? $this->error( 'storage_error' ) : array(
			'state' => $state,
			'raw'   => $row['value'],
		);
	}

	private function save( array $old, array $state ) {
		if ( ! XFacets_AI_Search_Settings::valid( $state ) ) {
			return $this->error( 'storage_error' ); }
		$raw    = serialize( $state );
		$result = null === $old['raw'] ? $this->store->create( XFacets_AI_Search_Settings::OPTION, $raw ) : $this->store->replace_fenced( XFacets_AI_Search_Settings::OPTION, $old['raw'], $raw );
		return in_array( $result, array( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, XFacets_Index_Slot_Datastore::RESULT_ALREADY ), true )
			? array(
				'state' => $state,
				'raw'   => $raw,
			) : $this->error( 'storage_error' );
	}

	private function locked( callable $action ) {
		if ( ! $this->store->acquire_lock() ) {
			return $this->error( 'busy' ); }
		try {
			return $action();
		} finally {
			$this->store->release_lock(); }
	}

	private function error( string $code ): WP_Error {
		return new WP_Error( 'xfacets_ai_consent_' . $code, __( 'Semantic Search remains off until this consent action can be verified. Retry with the original site connection.', 'xfacets' ), array( 'status' => 409 ) );
	}

	private function schedule_pending( array $state ): bool {
		if ( ! $state['pending'] || $state['attempt'] >= count( self::DELAYS ) ) {
			return false; }
		$args = array( $state['operation'], $state['attempt'] );
		try {
			if ( $this->schedule ) {
				return (bool) ( $this->schedule )( self::RETRY_HOOK, $args, self::DELAYS[ $state['attempt'] ] ); }
			if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::RETRY_HOOK, $args, self::GROUP ) ) {
				return true; }
			return function_exists( 'as_schedule_single_action' ) && 0 < as_schedule_single_action( time() + self::DELAYS[ $state['attempt'] ], self::RETRY_HOOK, $args, self::GROUP, true );
		} catch ( Throwable $error ) {
			return false; }
	}

	public static function resume(): void {
		$self = new self();
		$old  = $self->load();
		if ( ! is_wp_error( $old ) ) {
			$self->schedule_pending( $old['state'] ); }
	}
	public static function run_retry( $operation, $attempt ): void {
		if ( is_string( $operation ) && is_int( $attempt ) ) {
			( new self() )->retry( $operation, $attempt ); }
	}
	/** Attempt bounded withdrawal on deactivation; failed remote work stays off and pending. */
	public static function deactivate(): void {
		if ( ! class_exists( 'XFacets_Index_Slot_API_Client' ) || ! class_exists( 'XFacets_Index_Slot_Coordinator' ) ) {
			// WooCommerce may have been removed first. Preserve compensation without its clients.
			$store = XFacets_Index_Slot_Datastore::instance();
			if ( ! $store->acquire_lock() ) {
				wp_die( esc_html__( 'Semantic Search state is busy. Retry deactivation.', 'xfacets' ) ); }
			try {
				$row   = $store->read( XFacets_AI_Search_Settings::OPTION );
				$state = $row['ok'] ? XFacets_AI_Search_Settings::decode( $row['value'] ) : null;
				if ( ! $row['ok'] ) {
					wp_die( esc_html__( 'Semantic Search state could not be verified. Retry deactivation.', 'xfacets' ) ); }
				if ( null === $state ) {
					// Preserve a malformed recovery record without locking the administrator out of deactivation.
					return; }
				if ( $state['enabled'] ) {
					$state['enabled']   = false;
					$state['pending']   = true;
					$state['attempt']   = 0;
					$state['operation'] = wp_generate_uuid4();
					$result             = $store->replace_fenced( XFacets_AI_Search_Settings::OPTION, $row['value'], serialize( $state ) );
					if ( ! in_array( $result, array( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, XFacets_Index_Slot_Datastore::RESULT_ALREADY ), true ) ) {
						wp_die( esc_html__( 'Semantic Search could not be stopped. Retry deactivation.', 'xfacets' ) ); }
				}
			} finally {
				$store->release_lock(); }
			return;
		}
		$self = new self();
		$self->request( false );
		$local = $self->load();
		if ( is_wp_error( $local ) ) {
			if ( 'xfacets_ai_consent_storage_error' === $local->get_error_code() ) {
				// Preserve a malformed recovery record without locking the administrator out of deactivation.
				return;
			}
			wp_die( esc_html__( 'Semantic Search could not be stopped safely. Retry deactivation.', 'xfacets' ) );
		}
		if ( $local['state']['enabled'] ) {
			wp_die( esc_html__( 'Semantic Search could not be stopped safely. Retry deactivation.', 'xfacets' ) ); }
		// Failed remote withdrawal remains durably pending; no remote-off claim is made.
	}

	public static function init(): void {
		add_action( 'action_scheduler_init', array( __CLASS__, 'resume' ) );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'run_retry' ), 10, 2 );
	}
}
