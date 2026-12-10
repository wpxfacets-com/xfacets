<?php
/**
 * Persistent disconnect/claim intent for the managed index slot.
 *
 * @package XFacets/Indexables
 */

namespace XFacets\Indexables;

defined( 'ABSPATH' ) || exit;

/**
 * An immutable, exactly validated intent. While one exists the installation uses no managed slot.
 *
 * It records, for one chain of explicit merchant actions, the frozen context of the release or
 * claim it may have sent, and whether any request of that chain may have left this site. Those
 * "may have sent" flags are irreversible: only a definitive answer settles them. Every method
 * here is pure; storage and the lock belong to XFacets_Index_Slot_Datastore, and the order of
 * transitions to XFacets_Index_Slot_Coordinator.
 */
final class XFacets_Index_Slot_Intent {

	const OPTION_NAME    = 'xfacets_index_slot_intent';
	const SCHEMA_VERSION = 1;
	const HISTORY_LIMIT  = 20;

	const STATE_PENDING      = 'pending';
	const STATE_DISCONNECTED = 'disconnected';
	const STATE_CLAIMING     = 'claiming';
	const STATE_RECONNECTING = 'reconnecting';

	const KIND_CLAIM     = 'claim';
	const KIND_RECONNECT = 'reconnect_copy';

	const ORIGIN_ASSIGNED   = 'assigned';
	const ORIGIN_UNASSIGNED = 'unassigned';

	const PHASE_SENDING    = 'sending';
	const PHASE_ACCEPTED   = 'accepted';
	const PHASE_IDENTITY   = 'identity_written';
	const PHASE_ASSIGNMENT = 'assignment_written';

	const RESULTS = array( '', 'released', 'not_assigned', 'accepted', 'refused', 'uncertain' );

	private array $data;

	/** @var string|null Exact stored bytes this intent was read from; null for a new value. */
	private ?string $raw;

	private function __construct( array $data, ?string $raw ) {
		$this->data = $data;
		$this->raw  = $raw;
	}

	/** @return self|\WP_Error */
	public static function from_raw( string $raw ) {
		$value = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Corrupt bytes are a validation result.
		if ( ! is_array( $value ) ) {
			return self::error( __( 'The stored environment intent is unreadable.', 'xfacets' ) );
		}
		$intent = self::from_array( $value );

		return is_wp_error( $intent ) ? $intent : new self( $intent->data, $raw );
	}

	/** @return self|\WP_Error */
	public static function from_array( array $data ) {
		return self::valid( $data ) ? new self( $data, null ) : self::error( __( 'The environment intent is invalid.', 'xfacets' ) );
	}

	/**
	 * Start a release chain for the installation's own assignment.
	 *
	 * @param array{cache_server_id:int,slot:int,expected_revision:int,site_url:string,installation_id_sha256:string} $release
	 * @return self|\WP_Error
	 */
	public static function pending_release( array $release, string $assignment_raw, array $authority, string $operation_id, string $now ) {
		return self::from_array(
			array(
				'schema_version' => self::SCHEMA_VERSION,
				'authority'      => $authority,
				'operation_id'   => $operation_id,
				'generation'     => 1,
				'state'          => self::STATE_PENDING,
				'chain'          => array(
					'origin'                => self::ORIGIN_ASSIGNED,
					'may_have_sent_release' => false,
					'may_have_sent_claim'   => false,
					'history'               => array(),
					'history_dropped'       => 0,
				),
				'release'        => $release + array(
					'sent'        => 0,
					'warned'      => false,
					'last_result' => '',
					'last_code'   => '',
					'last_status' => 0,
				),
				'claim'          => null,
				'expected'       => array(
					'assignment_raw' => $assignment_raw,
					'identity_raw'   => null,
				),
				'created_gmt'    => $now,
				'updated_gmt'    => $now,
			)
		);
	}

	/**
	 * Start a claim from an installation without a slot (no previous chain).
	 *
	 * @return self|\WP_Error
	 */
	public static function new_claim( array $claim, ?string $identity_raw, array $authority, string $operation_id, string $now ) {
		return self::from_array(
			array(
				'schema_version' => self::SCHEMA_VERSION,
				'authority'      => $authority,
				'operation_id'   => $operation_id,
				'generation'     => 1,
				'state'          => self::STATE_CLAIMING,
				'chain'          => array(
					'origin'                => self::ORIGIN_UNASSIGNED,
					'may_have_sent_release' => false,
					'may_have_sent_claim'   => false,
					'history'               => array(),
					'history_dropped'       => 0,
				),
				'release'        => null,
				'claim'          => self::claim_context( $claim + array( 'kind' => self::KIND_CLAIM ) ),
				'expected'       => array(
					'assignment_raw' => null,
					'identity_raw'   => $identity_raw,
				),
				'created_gmt'    => $now,
				'updated_gmt'    => $now,
			)
		);
	}

	/**
	 * Start reconnecting a database copy to its own slot under a new identity. The source
	 * identity, source assignment bytes, target and new identity are frozen for every retry and
	 * for crash recovery; while the intent exists the copy uses no managed slot.
	 *
	 * @return self|\WP_Error
	 */
	public static function new_reconnect( array $context, string $source_identity_raw, string $source_assignment_raw, array $authority, string $operation_id, string $now ) {
		return self::from_array(
			array(
				'schema_version' => self::SCHEMA_VERSION,
				'authority'      => $authority,
				'operation_id'   => $operation_id,
				'generation'     => 1,
				'state'          => self::STATE_RECONNECTING,
				'chain'          => array(
					'origin'                => self::ORIGIN_ASSIGNED,
					'may_have_sent_release' => false,
					'may_have_sent_claim'   => false,
					'history'               => array(),
					'history_dropped'       => 0,
				),
				'release'        => null,
				'claim'          => self::claim_context( $context + array( 'kind' => self::KIND_RECONNECT ) ),
				'expected'       => array(
					'assignment_raw' => $source_assignment_raw,
					'identity_raw'   => $source_identity_raw,
				),
				'created_gmt'    => $now,
				'updated_gmt'    => $now,
			)
		);
	}

	/** Write-ahead before a release request may leave the site. @return self|\WP_Error */
	public function with_release_sent( string $now ) {
		$data = $this->require_state( self::STATE_PENDING );
		if ( null === $data ) {
			return self::invalid_transition();
		}
		++$data['release']['sent'];
		$data['chain']['may_have_sent_release'] = true;

		return $this->next( $data, $now );
	}

	/** Record a non-definitive release answer; the context and flags stay. @return self|\WP_Error */
	public function with_release_answer( string $result, string $code, int $status, string $now ) {
		$data = $this->require_state( self::STATE_PENDING );
		if ( null === $data ) {
			return self::invalid_transition();
		}
		$data['release']['last_result'] = $result;
		$data['release']['last_code']   = $code;
		$data['release']['last_status'] = $status;

		return $this->next( $data, $now );
	}

	/** A definitive 200 released/not_assigned: the installation owns no slot. @return self|\WP_Error */
	public function disconnected( string $result, string $now ) {
		$data = $this->require_state( self::STATE_PENDING );
		if ( null === $data ) {
			return self::invalid_transition();
		}
		$data                               = $this->archive( $data, 'release', $data['release']['expected_revision'], $result, '', 200, $now );
		$data['state']                      = self::STATE_DISCONNECTED;
		$data['release']                    = null;
		$data['expected']['assignment_raw'] = null;

		return $this->next( $data, $now );
	}

	/**
	 * A new explicit merchant confirmation at a freshly observed revision, shown with the ambiguity
	 * warning. The previous operation stays in the chain history; nothing is silently advanced.
	 *
	 * @return self|\WP_Error
	 */
	public function reconfirmed( int $revision, string $operation_id, string $now ) {
		$data = $this->require_state( self::STATE_PENDING );
		if ( null === $data ) {
			return self::invalid_transition();
		}
		$data                                 = $this->archive( $data, 'release', $data['release']['expected_revision'], $data['release']['last_result'], $data['release']['last_code'], $data['release']['last_status'], $now );
		$data['operation_id']                 = $operation_id;
		$data['release']['expected_revision'] = $revision;
		$data['release']['sent']              = 0;
		$data['release']['warned']            = true;
		$data['release']['last_result']       = '';
		$data['release']['last_code']         = '';
		$data['release']['last_status']       = 0;

		return $this->next( $data, $now );
	}

	/**
	 * Claim from a disconnected chain, which keeps its release history. A claim is a new explicit
	 * action, so it is bound to the authority current at its confirmation.
	 *
	 * @return self|\WP_Error
	 */
	public function claiming( array $claim, ?string $identity_raw, array $authority, string $operation_id, string $now ) {
		$data = $this->require_state( self::STATE_DISCONNECTED );
		if ( null === $data ) {
			return self::invalid_transition();
		}
		$data['operation_id']             = $operation_id;
		$data['state']                    = self::STATE_CLAIMING;
		$data['authority']                = $authority;
		$data['claim']                    = self::claim_context( $claim + array( 'kind' => self::KIND_CLAIM ) );
		$data['expected']['identity_raw'] = $identity_raw;

		return $this->next( $data, $now );
	}

	/** Write-ahead before a claim request may leave the site. @return self|\WP_Error */
	public function with_claim_sent( string $now ) {
		$data = $this->require_claim_phase( self::PHASE_SENDING );
		if ( null === $data ) {
			return self::invalid_transition();
		}
		++$data['claim']['sent'];
		$data['chain']['may_have_sent_claim'] = true;

		return $this->next( $data, $now );
	}

	/** Record a claim answer that settles nothing; the frozen context stays. @return self|\WP_Error */
	public function with_claim_answer( string $result, string $code, int $status, string $now ) {
		$data = $this->require_claim_phase( self::PHASE_SENDING );
		if ( null === $data ) {
			return self::invalid_transition();
		}
		$data['claim']['last_result'] = $result;
		$data['claim']['last_code']   = $code;
		$data['claim']['last_status'] = $status;

		return $this->next( $data, $now );
	}

	/** Record an ownership probe answer that settles nothing. @return self|\WP_Error */
	public function with_probe( string $outcome, ?int $revision, string $code, string $now ) {
		$data = $this->require_claim_phase( self::PHASE_SENDING );
		if ( null === $data ) {
			return self::invalid_transition();
		}
		$data['claim']['probe'] = array(
			'outcome'             => $outcome,
			'assignment_revision' => $revision,
			'code'                => $code,
		);

		return $this->next( $data, $now );
	}

	/** Persist the exact accepted assignment before any local commit step. @return self|\WP_Error */
	public function with_claim_accepted( string $assignment_raw, string $now ) {
		$data = $this->require_claim_phase( self::PHASE_SENDING );
		if ( null === $data ) {
			return self::invalid_transition();
		}
		$data['claim']['accepted']    = array( 'assignment_raw' => $assignment_raw );
		$data['claim']['phase']       = self::PHASE_ACCEPTED;
		$data['claim']['last_result'] = 'accepted';

		return $this->next( $data, $now );
	}

	/** Advance a committed claim phase. @return self|\WP_Error */
	public function with_claim_phase( string $phase, string $now ) {
		$order = array(
			self::PHASE_ACCEPTED => self::PHASE_IDENTITY,
			self::PHASE_IDENTITY => self::PHASE_ASSIGNMENT,
		);
		$data  = $this->data;
		if ( null === $data['claim'] || ( $order[ $data['claim']['phase'] ] ?? null ) !== $phase ) {
			return self::error( __( 'The claim cannot advance to that phase.', 'xfacets' ) );
		}
		$data['claim']['phase'] = $phase;

		return $this->next( $data, $now );
	}

	/**
	 * A definitive answer that the sent claim owns nothing and can never land: the context is
	 * archived and the chain returns to disconnected.
	 *
	 * @return self|\WP_Error
	 */
	public function claim_disposed( string $result, string $code, int $status, string $now ) {
		$data = self::STATE_CLAIMING === $this->data['state'] ? $this->require_claim_phase( self::PHASE_SENDING ) : null;
		if ( null === $data ) {
			return self::invalid_transition();
		}
		$data                                 = $this->archive( $data, 'claim', $data['claim']['expected_revision'], $result, $code, $status, $now );
		$data['state']                        = self::STATE_DISCONNECTED;
		$data['claim']                        = null;
		$data['chain']['may_have_sent_claim'] = false;
		$data['expected']['identity_raw']     = null;

		return $this->next( $data, $now );
	}

	/** Leave a claim that was never sent. @return self|\WP_Error */
	public function claim_cancelled( string $now ) {
		$data = self::STATE_CLAIMING === $this->data['state'] ? $this->require_claim_phase( self::PHASE_SENDING ) : null;
		if ( null === $data ) {
			return self::invalid_transition();
		}
		if ( $data['chain']['may_have_sent_claim'] ) {
			return self::error( __( 'A claim that may have been sent cannot be cancelled.', 'xfacets' ) );
		}
		$data['state']                    = self::STATE_DISCONNECTED;
		$data['claim']                    = null;
		$data['expected']['identity_raw'] = null;

		return $this->next( $data, $now );
	}

	public function state(): string {
		return $this->data['state'];
	}

	/** @return array{fingerprint:string,cache_server_id:?int} The control plane this intent belongs to. */
	public function authority(): array {
		return $this->data['authority'];
	}

	public function origin(): string {
		return $this->data['chain']['origin'];
	}

	public function operation_id(): string {
		return $this->data['operation_id'];
	}

	public function generation(): int {
		return $this->data['generation'];
	}

	public function release(): ?array {
		return $this->data['release'];
	}

	public function claim(): ?array {
		return $this->data['claim'];
	}

	public function expected(): array {
		return $this->data['expected'];
	}

	public function may_have_sent_release(): bool {
		return $this->data['chain']['may_have_sent_release'];
	}

	public function may_have_sent_claim(): bool {
		return $this->data['chain']['may_have_sent_claim'];
	}

	/** Keep the environment only while no release request of this chain could have left the site. */
	public function can_keep(): bool {
		return self::STATE_PENDING === $this->data['state'] && ! $this->data['chain']['may_have_sent_release'];
	}

	/** A disposed or never-sent claim leaves no reason to keep an intent for a chain that never released. */
	public function is_disposable_to_unassigned(): bool {
		return self::STATE_DISCONNECTED === $this->data['state']
			&& self::ORIGIN_UNASSIGNED === $this->data['chain']['origin']
			&& ! $this->data['chain']['may_have_sent_release'];
	}

	public function history(): array {
		return $this->data['chain']['history'];
	}

	public function to_array(): array {
		return $this->data;
	}

	/** Exact bytes it was read from, or null for a value not yet stored. */
	public function raw(): ?string {
		return $this->raw;
	}

	/** Bytes to store for this value. */
	public function serialized(): string {
		return serialize( $this->data );
	}

	/** @return self|\WP_Error */
	private function next( array $data, string $now ) {
		++$data['generation'];
		$data['updated_gmt'] = $now;

		return self::from_array( $data );
	}

	private function require_state( string $state ): ?array {
		return $state === $this->data['state'] ? $this->data : null;
	}

	private function require_claim_phase( string $phase ): ?array {
		return in_array( $this->data['state'], array( self::STATE_CLAIMING, self::STATE_RECONNECTING ), true ) && $phase === $this->data['claim']['phase'] ? $this->data : null;
	}

	private static function invalid_transition(): \WP_Error {
		return self::error( __( 'The environment action is not allowed in the current state.', 'xfacets' ) );
	}

	private function archive( array $data, string $kind, int $revision, string $result, string $code, int $status, string $now ): array {
		$data['chain']['history'][] = array(
			'operation_id' => $data['operation_id'],
			'kind'         => $kind,
			'revision'     => $revision,
			'result'       => $result,
			'code'         => $code,
			'status'       => $status,
			'at'           => $now,
		);
		while ( self::HISTORY_LIMIT < count( $data['chain']['history'] ) ) {
			array_shift( $data['chain']['history'] );
			++$data['chain']['history_dropped'];
		}

		return $data;
	}

	private static function claim_context( array $claim ): array {
		return array(
			'kind'                                   => $claim['kind'] ?? null,
			'source_slot'                            => $claim['source_slot'] ?? null,
			'source_installation_id'                 => $claim['source_installation_id'] ?? null,
			'target_slot'                            => $claim['target_slot'] ?? null,
			'expected_revision'                      => $claim['expected_revision'] ?? null,
			'target_unassigned_at_expected_revision' => $claim['target_unassigned_at_expected_revision'] ?? null,
			'site_url'                               => $claim['site_url'] ?? null,
			'installation_id'                        => $claim['installation_id'] ?? null,
			'rotated'                                => $claim['rotated'] ?? null,
			'sent'                                   => 0,
			'last_result'                            => '',
			'last_code'                              => '',
			'last_status'                            => 0,
			'probe'                                  => null,
			'accepted'                               => null,
			'phase'                                  => self::PHASE_SENDING,
		);
	}

	private static function valid( array $data ): bool {
		if ( ! self::exact( $data, array( 'schema_version', 'authority', 'operation_id', 'generation', 'state', 'chain', 'release', 'claim', 'expected', 'created_gmt', 'updated_gmt' ) )
			|| self::SCHEMA_VERSION !== $data['schema_version']
			|| ! is_array( $data['authority'] ) || ! self::exact( $data['authority'], array( 'fingerprint', 'cache_server_id' ) )
			|| ! is_string( $data['authority']['fingerprint'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $data['authority']['fingerprint'] )
			|| ( null !== $data['authority']['cache_server_id'] && ( ! is_int( $data['authority']['cache_server_id'] ) || 1 > $data['authority']['cache_server_id'] ) )
			|| ! self::uuid( $data['operation_id'] )
			|| ! is_int( $data['generation'] ) || 1 > $data['generation']
			|| ! in_array( $data['state'], array( self::STATE_PENDING, self::STATE_DISCONNECTED, self::STATE_CLAIMING, self::STATE_RECONNECTING ), true )
			|| ! self::timestamp( $data['created_gmt'] ) || ! self::timestamp( $data['updated_gmt'] )
			|| ! self::valid_chain( $data['chain'] )
			|| ! is_array( $data['expected'] ) || ! self::exact( $data['expected'], array( 'assignment_raw', 'identity_raw' ) )
			|| ! self::nullable_string( $data['expected']['assignment_raw'] ) || ! self::nullable_string( $data['expected']['identity_raw'] )
		) {
			return false;
		}

		$release = $data['release'];
		$claim   = $data['claim'];
		switch ( $data['state'] ) {
			case self::STATE_PENDING:
				return null !== $release && null === $claim && self::valid_release( $release ) && is_string( $data['expected']['assignment_raw'] );
			case self::STATE_DISCONNECTED:
				return null === $release && null === $claim && ! $data['chain']['may_have_sent_claim'];
			case self::STATE_RECONNECTING:
				return null === $release && null !== $claim && self::valid_claim( $claim ) && self::KIND_RECONNECT === $claim['kind']
					&& is_string( $data['expected']['assignment_raw'] ) && is_string( $data['expected']['identity_raw'] )
					&& ( $data['chain']['may_have_sent_claim'] || 0 === $claim['sent'] );
			default:
				return null === $release && null !== $claim && self::valid_claim( $claim ) && self::KIND_CLAIM === $claim['kind']
					&& ( $data['chain']['may_have_sent_claim'] || 0 === $claim['sent'] );
		}
	}

	private static function valid_chain( $chain ): bool {
		if ( ! is_array( $chain ) || ! self::exact( $chain, array( 'origin', 'may_have_sent_release', 'may_have_sent_claim', 'history', 'history_dropped' ) )
			|| ! in_array( $chain['origin'], array( self::ORIGIN_ASSIGNED, self::ORIGIN_UNASSIGNED ), true )
			|| ! is_bool( $chain['may_have_sent_release'] ) || ! is_bool( $chain['may_have_sent_claim'] )
			|| ! is_array( $chain['history'] ) || ! array_is_list( $chain['history'] ) || self::HISTORY_LIMIT < count( $chain['history'] )
			|| ! is_int( $chain['history_dropped'] ) || 0 > $chain['history_dropped']
		) {
			return false;
		}
		foreach ( $chain['history'] as $entry ) {
			if ( ! is_array( $entry ) || ! self::exact( $entry, array( 'operation_id', 'kind', 'revision', 'result', 'code', 'status', 'at' ) )
				|| ! self::uuid( $entry['operation_id'] ) || ! in_array( $entry['kind'], array( 'release', 'claim' ), true )
				|| ! is_int( $entry['revision'] ) || 0 > $entry['revision'] || ! in_array( $entry['result'], self::RESULTS, true )
				|| ! self::code( $entry['code'] ) || ! is_int( $entry['status'] ) || 0 > $entry['status'] || ! self::timestamp( $entry['at'] )
			) {
				return false;
			}
		}

		return true;
	}

	private static function valid_release( $release ): bool {
		return is_array( $release )
			&& self::exact( $release, array( 'cache_server_id', 'slot', 'expected_revision', 'site_url', 'installation_id_sha256', 'sent', 'warned', 'last_result', 'last_code', 'last_status' ) )
			&& is_int( $release['cache_server_id'] ) && 0 < $release['cache_server_id']
			&& self::slot( $release['slot'] ) && is_int( $release['expected_revision'] ) && 0 <= $release['expected_revision']
			&& self::url( $release['site_url'] )
			&& is_string( $release['installation_id_sha256'] ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $release['installation_id_sha256'] )
			&& is_int( $release['sent'] ) && 0 <= $release['sent'] && is_bool( $release['warned'] )
			&& in_array( $release['last_result'], self::RESULTS, true ) && self::code( $release['last_code'] )
			&& is_int( $release['last_status'] ) && 0 <= $release['last_status'];
	}

	private static function valid_claim( $claim ): bool {
		if ( ! is_array( $claim )
			|| ! self::exact( $claim, array( 'kind', 'source_slot', 'source_installation_id', 'target_slot', 'expected_revision', 'target_unassigned_at_expected_revision', 'site_url', 'installation_id', 'rotated', 'sent', 'last_result', 'last_code', 'last_status', 'probe', 'accepted', 'phase' ) )
			|| ! self::slot( $claim['target_slot'] ) || ! is_int( $claim['expected_revision'] ) || 0 > $claim['expected_revision']
			|| ! is_bool( $claim['target_unassigned_at_expected_revision'] )
			|| ( self::KIND_CLAIM === $claim['kind'] && ( true !== $claim['target_unassigned_at_expected_revision'] || null !== $claim['source_slot'] || null !== $claim['source_installation_id'] ) )
			|| ( self::KIND_RECONNECT === $claim['kind'] && ( ! self::slot( $claim['source_slot'] ) || $claim['source_slot'] === $claim['target_slot'] || ! self::identity( $claim['source_installation_id'] ) || $claim['source_installation_id'] === $claim['installation_id'] ) )
			|| ! in_array( $claim['kind'], array( self::KIND_CLAIM, self::KIND_RECONNECT ), true )
			|| ! self::url( $claim['site_url'] ) || ! self::identity( $claim['installation_id'] ) || ! is_bool( $claim['rotated'] )
			|| ! is_int( $claim['sent'] ) || 0 > $claim['sent']
			|| ! in_array( $claim['last_result'], self::RESULTS, true ) || ! self::code( $claim['last_code'] )
			|| ! is_int( $claim['last_status'] ) || 0 > $claim['last_status']
			|| ! in_array( $claim['phase'], array( self::PHASE_SENDING, self::PHASE_ACCEPTED, self::PHASE_IDENTITY, self::PHASE_ASSIGNMENT ), true )
		) {
			return false;
		}
		if ( null !== $claim['probe'] && ( ! is_array( $claim['probe'] ) || ! self::exact( $claim['probe'], array( 'outcome', 'assignment_revision', 'code' ) )
			|| ! in_array( $claim['probe']['outcome'], array( 'not_assigned', 'refused', 'uncertain' ), true )
			|| ( null !== $claim['probe']['assignment_revision'] && ( ! is_int( $claim['probe']['assignment_revision'] ) || 0 > $claim['probe']['assignment_revision'] ) )
			|| ! self::code( $claim['probe']['code'] ) )
		) {
			return false;
		}
		$accepted_valid = is_array( $claim['accepted'] ) && self::exact( $claim['accepted'], array( 'assignment_raw' ) ) && is_string( $claim['accepted']['assignment_raw'] ) && '' !== $claim['accepted']['assignment_raw'];

		return self::PHASE_SENDING === $claim['phase'] ? null === $claim['accepted'] : $accepted_valid;
	}

	private static function exact( array $value, array $keys ): bool {
		$actual = array_keys( $value );
		sort( $actual );
		sort( $keys );

		return $actual === $keys;
	}

	private static function uuid( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $value );
	}

	private static function slot( $value ): bool {
		return is_int( $value ) && 1 <= $value && XFacets_Index_Slot_Assignment::MAX_SLOTS >= $value;
	}

	private static function url( $value ): bool {
		return is_string( $value ) && '' !== $value && 2048 >= strlen( $value ) && false !== filter_var( $value, FILTER_VALIDATE_URL );
	}

	private static function identity( $value ): bool {
		return is_string( $value ) && trim( $value ) === $value && 8 <= strlen( $value ) && 200 >= strlen( $value ) && 0 === preg_match( '/[\x00-\x1F\x7F]/', $value );
	}

	private static function code( $value ): bool {
		return is_string( $value ) && 128 >= strlen( $value ) && 0 === preg_match( '/[^a-z0-9_]/', $value );
	}

	private static function timestamp( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value );
	}

	private static function nullable_string( $value ): bool {
		return null === $value || is_string( $value );
	}

	private static function error( string $message ): \WP_Error {
		return new \WP_Error( 'xfacets_index_slot_invalid_intent', $message );
	}
}
