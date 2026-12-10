<?php
/**
 * Explicit environment actions for the managed index slot: claim, switch, reconnect a copy,
 * disconnect, and the recovery of each.
 *
 * @package XFacets/Controllers
 */

defined( 'ABSPATH' ) || exit;

use XFacets\Indexables\XFacets_Index_Slot_Assignment as Slot_Assignment;
use XFacets\Indexables\XFacets_Index_Slot_Intent as Slot_Intent;

/**
 * Orders every transition of the assignment, its disconnect intent and the installation identity.
 *
 * Each action runs under the datastore's named lock. Every write is fenced and byte-exact, and the
 * lock is verified again before any request leaves the site, so a stale or reconnected actor
 * stops instead of acting for a newer operation. Before any request that may change control-plane
 * ownership, an irreversible "may have sent" record is stored. Only a definitive answer settles
 * it: a release by a 200 `released`/`not_assigned`; a sent claim by its accepted assignment, by
 * `slot_occupied` against the slot that was unassigned at the confirmed revision, or by an
 * ownership probe answering `not_assigned` above that revision. A generic conflict, a refusal, a
 * transport failure or a malformed answer settles nothing.
 *
 * Every pending action is bound to the control-plane authority (API origin and license key) it
 * started with. Requests are signed only for that authority, and any later answer or local commit
 * is refused while the configured authority differs; the recovery context then stays intact.
 *
 * Methods take normalized values and return a browser-safe projection or a WP_Error. They never
 * read request data, retry on their own, reset or delete product data, or revoke issued bearers.
 */
final class XFacets_Index_Slot_Coordinator {

	const PENDING_RECONNECT_OPTION = 'xfacets_index_slot_copy_reconnect_pending';
	const SLOT_OCCUPIED_CODE       = 'xfacets_index_slot_control_plane_xfs_index_slot_slot_occupied';
	const STALE_SESSION_CODE       = 'xfacets_gateway_stale_sync_session';

	/** @var XFacets_Index_Slot_API_Client */
	private $api;

	/** @var XFacets_Index_Slot_Datastore */
	private $store;

	/** @var callable(): string */
	private $clock;

	/** @var callable(): string */
	private $uuid;

	/** @var callable(): string */
	private $site_url;

	/** @var callable(): mixed */
	private $stop_analytics;

	/** @var callable(): void */
	private $flush_bearer;

	/** @var callable(): mixed */
	private $sync_log;

	/** @var callable(string): mixed */
	private $cancel_session;

	/** @var callable(): ?string */
	private $authority;

	/** @var bool Whether the current action began by completing an interrupted commit. */
	private $recovered = false;

	/**
	 * @param array $dependencies Optional collaborators: api, store, clock, uuid, site_url,
	 *                            stop_analytics, flush_bearer, sync_log, cancel_session, authority.
	 */
	public function __construct( array $dependencies = array() ) {
		$this->api            = $dependencies['api'] ?? new XFacets_Index_Slot_API_Client();
		$this->store          = $dependencies['store'] ?? XFacets_Index_Slot_Datastore::instance();
		$this->clock          = $dependencies['clock'] ?? static fn(): string => gmdate( 'Y-m-d H:i:s' );
		$this->uuid           = $dependencies['uuid'] ?? static fn(): string => wp_generate_uuid4();
		$this->site_url       = $dependencies['site_url'] ?? static fn(): string => home_url( '/' );
		$this->stop_analytics = $dependencies['stop_analytics'] ?? array( __CLASS__, 'stop_search_analytics' );
		$this->flush_bearer   = $dependencies['flush_bearer'] ?? array( __CLASS__, 'flush_gateway_entitlement' );
		$this->sync_log       = $dependencies['sync_log'] ?? static fn() => XFacets_Indexer_Controller::instance()->get_sync_log( true );
		$this->cancel_session = $dependencies['cancel_session'] ?? array( __CLASS__, 'cancel_gateway_session' );
		$this->authority      = $dependencies['authority'] ?? array( 'XFacets_Control_Plane_Client', 'api_authority' );
	}

	/** Browser-safe environment state. Read-only and lock-free. */
	public function projection(): array {
		$barrier = $this->store->read_barrier( true );
		if ( ! $barrier['ok'] ) {
			return array( 'state' => 'unavailable' );
		}
		if ( null === $barrier['intent'] ) {
			$assignment = null === $barrier['assignment'] ? null : Slot_Assignment::from_raw( $barrier['assignment'] );

			return $assignment instanceof Slot_Assignment
				? array(
					'state' => 'assigned',
					'slot'  => $assignment->slot(),
				)
				: array( 'state' => 'unassigned' );
		}
		$intent = Slot_Intent::from_raw( $barrier['intent'] );
		if ( is_wp_error( $intent ) ) {
			return array( 'state' => 'needs_support' );
		}

		return $this->project( $intent );
	}

	/**
	 * Current origin-checked context for local consent actions, under the existing slot lock.
	 *
	 * The local-only phase permits durable withdrawal before remote I/O. The verified phase
	 * checks the same CP registry/copy URL rule as environment mutations, then rereads all local
	 * identity and authority bytes. No identity is created or assignment refreshed here.
	 *
	 * @return array|WP_Error Private server-side context; never expose it to the browser.
	 */
	public function consent_context( bool $verify_origin = true ) {
		if ( ! $this->store->owns_lock() ) {
			return $this->error( 'fence_lost', __( 'The environment lock is unavailable.', 'xfacets' ), 503 );
		}
		$barrier = $this->store->read_barrier( true );
		if ( ! $barrier['ok'] || null !== $barrier['intent'] || null === $barrier['assignment'] ) {
			return $this->error( 'action_pending', __( 'A current environment without a pending action is required.', 'xfacets' ) );
		}
		$current  = Slot_Assignment::from_raw( $barrier['assignment'] );
		$identity = $this->read_identity();
		if ( is_wp_error( $current ) || is_wp_error( $identity ) ) {
			return $this->error( 'missing_assignment', __( 'The protected environment identity is unavailable.', 'xfacets' ) );
		}
		$authority = $this->current_authority( $current->cache_server_id() );
		if ( is_wp_error( $authority ) ) {
			return $authority;
		}
		$context = array(
			'authority'       => $authority['fingerprint'],
			'site_url'        => ( $this->site_url )(),
			'identity_hash'   => hash( 'sha256', $identity ),
			'cache_server_id' => $current->cache_server_id(),
			'slot'            => $current->slot(),
		);
		if ( $verify_origin ) {
			$registry = $this->list_for( $authority );
			if ( is_wp_error( $registry ) ) {
				return $registry; }
			$row = $registry['slots'][ $current->slot() - 1 ] ?? null;
			if ( ! is_array( $row ) || '' === $row['site_url'] || $this->copied_row( $registry, $current->slot() )
				|| ! is_int( $registry['revision'] ) || $registry['revision'] < $current->revision() || $registry['revision'] > 2147483647
				|| ! in_array( $row['connection_state'], array( 'connected', 'sync_required' ), true ) ) {
				return $this->error( 'copied_site', __( 'Refresh the current site environment before changing Semantic Search.', 'xfacets' ) );
			}
			$fresh = $this->consent_context( false );
			if ( is_wp_error( $fresh ) || $fresh['context'] !== $context || $fresh['assignment']->serialized() !== $current->serialized() ) {
				return $this->error( 'context_changed', __( 'The Semantic Search connection changed.', 'xfacets' ) );
			}
			// Consent uses the fresh authenticated registry revision without refreshing local storage.
			$current = $current->with_revision( $registry['revision'] );
		}
		return array(
			'context'    => $context,
			'assignment' => $current,
		);
	}

	/** Confirmed disconnect of this installation's own slot at the revision the merchant saw. */
	public function disconnect( int $slot, int $revision ) {
		return $this->fenced( fn() => $this->disconnect_locked( $slot, $revision ) );
	}

	/** Resend the persisted release, claim or reconnection with exactly its captured context, or finish a commit. */
	public function retry() {
		return $this->fenced( fn() => $this->retry_locked() );
	}

	/**
	 * A new explicit release confirmation at a freshly observed revision. The caller must have shown
	 * the ambiguity warning: it may release a same-identity claim made meanwhile by a copy.
	 */
	public function reconfirm( int $revision ) {
		return $this->fenced( fn() => $this->reconfirm_locked( $revision ) );
	}

	/** Abandon a disconnect that never sent a request. */
	public function keep() {
		return $this->fenced( fn() => $this->keep_locked() );
	}

	/** Claim slot `$slot` from the list whose revision is `$revision` and that showed it unassigned. */
	public function claim( int $slot, int $revision ) {
		return $this->fenced( fn() => $this->claim_locked( $slot, $revision ) );
	}

	/** Non-mutating ownership probe for a sent claim whose outcome is unknown. */
	public function check_claim_ownership() {
		return $this->fenced( fn() => $this->check_claim_ownership_locked() );
	}

	/** Leave a claim or copy reconnection that was never sent. */
	public function cancel_claim() {
		return $this->fenced( fn() => $this->cancel_claim_locked() );
	}

	/** Move this installation's assignment to a free slot. */
	public function switch_slot( int $slot, int $revision ) {
		return $this->fenced( fn() => $this->switch_locked( $slot, $revision ) );
	}

	/** Give a database copy its own identity and slot without touching the source's slot. */
	public function reconnect_copy( int $slot, int $revision ) {
		return $this->fenced( fn() => $this->reconnect_copy_locked( $slot, $revision ) );
	}

	private function fenced( callable $action ) {
		if ( ! $this->store->acquire_lock() ) {
			return $this->error( 'action_in_progress', __( 'Another environment action is in progress, or environment locks are unavailable. Try again shortly.', 'xfacets' ) );
		}
		try {
			XFacets_Index_Slot_Datastore::reset_memo();
			$recovered = $this->recover();
			if ( is_wp_error( $recovered ) ) {
				return $recovered;
			}
			$this->recovered = true === $recovered;

			return $action();
		} finally {
			$this->store->release_lock();
			XFacets_Index_Slot_Datastore::reset_memo();
		}
	}

	/** Finish an accepted claim or reconnection interrupted by a crash, before anything else. */
	private function recover() {
		$intent = $this->read_intent();
		if ( is_wp_error( $intent ) || null === $intent ) {
			return $intent;
		}
		$claim = $intent->claim();
		if ( null !== $claim && Slot_Intent::PHASE_SENDING !== $claim['phase'] ) {
			return $this->commit_claim( $intent );
		}

		return null;
	}

	private function disconnect_locked( int $slot, int $revision ) {
		$intent = $this->read_intent();
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}
		if ( null !== $intent ) {
			return $this->error( 'action_pending', __( 'An environment action is already pending. Finish it first.', 'xfacets' ) );
		}
		$row = $this->store->read( XFacets_Index_Slot_Datastore::ASSIGNMENT_OPTION );
		if ( ! $row['ok'] ) {
			return $this->storage_error();
		}
		$assignment = null === $row['value'] ? null : Slot_Assignment::from_raw( $row['value'] );
		if ( ! $assignment instanceof Slot_Assignment || $assignment->slot() !== $slot ) {
			return $this->error( 'missing_assignment', __( 'This installation does not hold the selected environment.', 'xfacets' ) );
		}
		$authority = $this->current_authority( $assignment->cache_server_id() );
		if ( is_wp_error( $authority ) ) {
			return $authority;
		}
		$sync = ( $this->sync_log )();
		if ( is_array( $sync ) && ! empty( $sync['running'] ) ) {
			return $this->error( 'sync_running', __( 'Wait for the current product sync to finish, or cancel it, before disconnecting.', 'xfacets' ) );
		}
		$fence = $this->ensure_fence();
		if ( is_wp_error( $fence ) ) {
			return $fence;
		}
		$session = $this->settle_gateway_session( $sync );
		if ( is_wp_error( $session ) ) {
			return $session;
		}
		$registry = $this->list_for( $authority );
		if ( is_wp_error( $registry ) ) {
			return $registry;
		}
		if ( $registry['revision'] !== $revision ) {
			return $this->error( 'revision_conflict', __( 'The environments changed. Refresh the list and confirm again.', 'xfacets' ) );
		}
		if ( $this->copied_row( $registry, $slot ) ) {
			return $this->error( 'copied_site', __( 'This database copy uses an environment registered for another site. It cannot disconnect that site.', 'xfacets' ) );
		}
		$identity = $this->read_identity();
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		$ai_stopped = $this->stop_ai_search();
		if ( is_wp_error( $ai_stopped ) ) {
			return $ai_stopped; }
		$stopped = ( $this->stop_analytics )();
		if ( is_wp_error( $stopped ) ) {
			return $this->error( 'analytics_stop_failed', __( 'Search Analytics could not be stopped safely, so nothing was changed.', 'xfacets' ), 500 );
		}
		$pending = Slot_Intent::pending_release(
			array(
				'cache_server_id'        => $assignment->cache_server_id(),
				'slot'                   => $slot,
				'expected_revision'      => $revision,
				'site_url'               => ( $this->site_url )(),
				'installation_id_sha256' => hash( 'sha256', $identity ),
			),
			$row['value'],
			$authority,
			( $this->uuid )(),
			( $this->clock )()
		);
		$stored  = is_wp_error( $pending ) ? $pending : $this->write_intent( null, $pending );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		( $this->flush_bearer )();

		return $this->send_release( $stored );
	}

	private function retry_locked() {
		$intent = $this->read_intent();
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}
		if ( null !== $intent && Slot_Intent::STATE_PENDING === $intent->state() ) {
			return $this->send_release( $intent );
		}
		if ( null !== $intent && in_array( $intent->state(), array( Slot_Intent::STATE_CLAIMING, Slot_Intent::STATE_RECONNECTING ), true ) ) {
			return $this->send_claim( $intent );
		}
		if ( $this->recovered ) {
			// The interrupted action was the one being retried, and it has just been completed.
			return $this->projection();
		}

		return $this->error( 'nothing_to_retry', __( 'There is no environment action to retry.', 'xfacets' ) );
	}

	private function reconfirm_locked( int $revision ) {
		$intent = $this->read_intent();
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}
		if ( null === $intent || Slot_Intent::STATE_PENDING !== $intent->state() ) {
			return $this->error( 'nothing_to_reconfirm', __( 'There is no pending disconnect to confirm again.', 'xfacets' ) );
		}
		$guard = $this->authority_guard( $intent );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$registry = $this->list_for( $intent->authority() );
		if ( is_wp_error( $registry ) ) {
			return $registry;
		}
		if ( $registry['revision'] !== $revision ) {
			return $this->error( 'revision_conflict', __( 'The environments changed. Refresh the list and confirm again.', 'xfacets' ) );
		}
		$next   = $intent->reconfirmed( $revision, ( $this->uuid )(), ( $this->clock )() );
		$stored = is_wp_error( $next ) ? $next : $this->write_intent( $intent, $next );

		return is_wp_error( $stored ) ? $stored : $this->send_release( $stored );
	}

	private function keep_locked() {
		$intent = $this->read_intent();
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}
		if ( null === $intent || ! $intent->can_keep() ) {
			return $this->error( 'keep_unavailable', __( 'A disconnect request may already have been sent. Retry it instead of keeping the environment.', 'xfacets' ) );
		}
		$deleted = $this->delete_intent( $intent );

		return is_wp_error( $deleted ) ? $deleted : $this->projection();
	}

	private function send_release( Slot_Intent $intent ) {
		$release  = $intent->release();
		$identity = $this->read_identity();
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		// A database copy carries this context too; it must never send it under another URL.
		if ( ( $this->site_url )() !== $release['site_url'] || hash( 'sha256', $identity ) !== $release['installation_id_sha256'] ) {
			return $this->error( 'copy_context', __( 'This disconnect was started by another site or identity and cannot be sent from here.', 'xfacets' ) );
		}
		$guard = $this->authority_guard( $intent );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$ahead  = $intent->with_release_sent( ( $this->clock )() );
		$intent = is_wp_error( $ahead ) ? $ahead : $this->write_intent( $intent, $ahead );
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}
		$fence = $this->ensure_fence();
		if ( is_wp_error( $fence ) ) {
			return $fence;
		}

		$result = $this->bound_api( $intent )->release_slot( $release['slot'], $release['expected_revision'], $release['site_url'], $identity );
		if ( ! is_array( $result ) ) {
			$this->record_answer( $intent, $result, false );

			return $result;
		}

		$settled = $this->settle_ai_search(
			array(
				'authority'       => $intent->authority()['fingerprint'],
				'site_url'        => $release['site_url'],
				'identity_hash'   => $release['installation_id_sha256'],
				'cache_server_id' => $release['cache_server_id'],
				'slot'            => $release['slot'],
			)
		);
		if ( is_wp_error( $settled ) ) {
			return $settled; }
		$deleted = $this->store->delete_by_name_fenced( XFacets_Index_Slot_Datastore::ASSIGNMENT_OPTION );
		if ( ! $this->succeeded( $deleted ) ) {
			return $this->write_error( $deleted );
		}
		$disconnected = $intent->disconnected( $result['outcome'], ( $this->clock )() );
		$stored       = is_wp_error( $disconnected ) ? $disconnected : $this->write_intent( $intent, $disconnected );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		( $this->flush_bearer )();

		return $this->projection();
	}

	private function claim_locked( int $slot, int $revision ) {
		$intent = $this->read_intent();
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}
		if ( null !== $intent && Slot_Intent::STATE_DISCONNECTED !== $intent->state() ) {
			return $this->error( 'action_pending', __( 'An environment action is already pending. Finish it first.', 'xfacets' ) );
		}
		$row = $this->store->read( XFacets_Index_Slot_Datastore::ASSIGNMENT_OPTION );
		if ( ! $row['ok'] ) {
			return $this->storage_error();
		}
		if ( null !== $row['value'] ) {
			return $this->error( 'already_assigned', __( 'This installation already has an environment. Use the separate switch action.', 'xfacets' ) );
		}
		// A claim is a new explicit action under the authority configured now. After a disconnect
		// under the same authority, the released assignment's cache server stays bound.
		$chain     = null === $intent ? null : $intent->authority();
		$authority = $this->current_authority( null );
		if ( is_wp_error( $authority ) ) {
			return $authority;
		}
		if ( null !== $chain && $chain['fingerprint'] === $authority['fingerprint'] ) {
			$authority['cache_server_id'] = $chain['cache_server_id'];
		}
		$fence = $this->ensure_fence();
		if ( is_wp_error( $fence ) ) {
			return $fence;
		}
		$registry = $this->list_for( $authority );
		if ( is_wp_error( $registry ) ) {
			return $registry;
		}
		$target = $registry['slots'][ $slot - 1 ] ?? null;
		if ( $registry['revision'] !== $revision || ! is_array( $target ) || 'unassigned' !== $target['connection_state'] ) {
			return $this->error( 'target_unavailable', __( 'The environments changed or that slot is no longer available. Refresh the list and choose again.', 'xfacets' ) );
		}
		$identity_row = $this->store->read( XFacets_Index_Slot_Datastore::IDENTITY_OPTION );
		if ( ! $identity_row['ok'] ) {
			return $this->storage_error();
		}
		// After a disconnect a new identity is generated once, so older database copies that still
		// carry the previous one regain no authority. It is used only after the claim is accepted.
		$rotated  = null !== $intent;
		$identity = ! $rotated && $this->valid_identity( $identity_row['value'] ) ? $identity_row['value'] : ( $this->uuid )();
		$context  = array(
			'target_slot'                            => $slot,
			'expected_revision'                      => $revision,
			'target_unassigned_at_expected_revision' => true,
			'site_url'                               => ( $this->site_url )(),
			'installation_id'                        => $identity,
			'rotated'                                => $rotated,
		);
		$now      = ( $this->clock )();
		$claimed  = null === $intent
			? Slot_Intent::new_claim( $context, $identity_row['value'], $authority, ( $this->uuid )(), $now )
			: $intent->claiming( $context, $identity_row['value'], $authority, ( $this->uuid )(), $now );
		$stored   = is_wp_error( $claimed ) ? $claimed : $this->write_intent( $intent, $claimed );

		return is_wp_error( $stored ) ? $stored : $this->send_claim( $stored );
	}

	/** Send (or resend) the frozen claim or copy reconnection, then commit an accepted result. */
	private function send_claim( Slot_Intent $intent ) {
		$claim = $intent->claim();
		if ( Slot_Intent::PHASE_SENDING !== $claim['phase'] ) {
			$committed = $this->commit_claim( $intent );

			return is_wp_error( $committed ) ? $committed : $this->projection();
		}
		if ( ( $this->site_url )() !== $claim['site_url'] ) {
			return $this->error( 'copy_context', __( 'This claim was started by another site and cannot be sent from here.', 'xfacets' ) );
		}
		$guard = $this->authority_guard( $intent );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$ahead  = $intent->with_claim_sent( ( $this->clock )() );
		$intent = is_wp_error( $ahead ) ? $ahead : $this->write_intent( $intent, $ahead );
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}
		$fence = $this->ensure_fence();
		if ( is_wp_error( $fence ) ) {
			return $fence;
		}

		$reconnect = Slot_Intent::STATE_RECONNECTING === $intent->state();
		$result    = $reconnect
			? $this->bound_api( $intent )->reconnect_copy( $claim['source_slot'], $claim['target_slot'], $claim['expected_revision'], $claim['source_installation_id'], $claim['installation_id'] )
			: $this->bound_api( $intent )->claim( $claim['target_slot'], $claim['expected_revision'], $claim['installation_id'] );
		if ( $result instanceof Slot_Assignment && $this->belongs_to( $result, $intent ) ) {
			$accepted = $intent->with_claim_accepted( $result->serialized(), ( $this->clock )() );
			$intent   = is_wp_error( $accepted ) ? $accepted : $this->write_intent( $intent, $accepted );
			if ( is_wp_error( $intent ) ) {
				return $intent;
			}
			$committed = $this->commit_claim( $intent );

			return is_wp_error( $committed ) ? $committed : $this->projection();
		}
		if ( ! $reconnect && is_wp_error( $result ) && self::SLOT_OCCUPIED_CODE === $result->get_error_code() && true === $claim['target_unassigned_at_expected_revision'] ) {
			// The slot was free at the confirmed revision and another identity holds it now, so the
			// revision moved past it and no request with this context can ever succeed.
			$disposed = $this->dispose_claim( $intent, 'refused', $result->get_error_code(), 409 );

			return is_wp_error( $disposed ) ? $disposed : $result;
		}
		$this->record_answer( $intent, $result, true );

		return is_wp_error( $result ) ? $result : $this->error( 'invalid_claim_response', __( 'The response did not match the requested environment or control plane.', 'xfacets' ), 502 );
	}

	private function check_claim_ownership_locked() {
		$intent = $this->read_intent();
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}
		$claim = null === $intent || Slot_Intent::STATE_CLAIMING !== $intent->state() ? null : $intent->claim();
		if ( null === $claim || Slot_Intent::PHASE_SENDING !== $claim['phase'] || ! $intent->may_have_sent_claim() ) {
			return $this->error( 'nothing_to_check', __( 'There is no sent claim whose outcome is unknown.', 'xfacets' ) );
		}
		$guard = $this->authority_guard( $intent );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$fence = $this->ensure_fence();
		if ( is_wp_error( $fence ) ) {
			return $fence;
		}

		// Expected revision 0 can never match a registry that holds any claim, so this request is
		// refused before any write whenever the identity owns a slot.
		$result = $this->bound_api( $intent )->release_slot( $claim['target_slot'], 0, $claim['site_url'], $claim['installation_id'] );
		if ( is_array( $result ) && 'not_assigned' === $result['outcome'] && $result['assignment_revision'] > $claim['expected_revision'] ) {
			$disposed = $this->dispose_claim( $intent, 'not_assigned', '', 200 );

			return is_wp_error( $disposed ) ? $disposed : $this->projection();
		}
		if ( is_array( $result ) ) {
			$outcome  = 'not_assigned' === $result['outcome'] ? 'not_assigned' : 'uncertain';
			$code     = 'not_assigned' === $result['outcome'] ? '' : 'probe_released_unexpectedly';
			$revision = $result['assignment_revision'];
		} else {
			$outcome  = $this->answer_status( $result ) > 0 ? 'refused' : 'uncertain';
			$code     = $this->answer_code( $result );
			$revision = null;
		}
		$probed = $intent->with_probe( $outcome, $revision, $code, ( $this->clock )() );
		$stored = is_wp_error( $probed ) ? $probed : $this->write_intent( $intent, $probed );

		return is_wp_error( $stored ) ? $stored : $this->projection();
	}

	private function cancel_claim_locked() {
		$intent = $this->read_intent();
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}
		if ( null === $intent || ! in_array( $intent->state(), array( Slot_Intent::STATE_CLAIMING, Slot_Intent::STATE_RECONNECTING ), true ) || $intent->may_have_sent_claim() ) {
			return $this->error( 'cancel_unavailable', __( 'A request that may have been sent cannot be cancelled. Retry it or check ownership.', 'xfacets' ) );
		}
		if ( Slot_Intent::STATE_RECONNECTING === $intent->state() ) {
			// Nothing was sent: the copy keeps its previous local state.
			$deleted = $this->delete_intent( $intent );

			return is_wp_error( $deleted ) ? $deleted : $this->projection();
		}
		$cancelled = $intent->claim_cancelled( ( $this->clock )() );
		if ( is_wp_error( $cancelled ) ) {
			return $cancelled;
		}
		$settled = $cancelled->is_disposable_to_unassigned() ? $this->delete_intent( $intent ) : $this->write_intent( $intent, $cancelled );

		return is_wp_error( $settled ) ? $settled : $this->projection();
	}

	private function dispose_claim( Slot_Intent $intent, string $result, string $code, int $status ) {
		$disposed = $intent->claim_disposed( $result, $code, $status, ( $this->clock )() );
		if ( is_wp_error( $disposed ) ) {
			return $disposed;
		}

		return $disposed->is_disposable_to_unassigned() ? $this->delete_intent( $intent ) : $this->write_intent( $intent, $disposed );
	}

	/**
	 * Commit an accepted claim or reconnection: identity, then assignment, then remove the intent as
	 * the barrier's final release. Each phase is idempotent and compares against the bytes frozen
	 * when the action started, never a newer reread; unexpected bytes stop it without overwriting.
	 * A changed control-plane authority stops it before any local write.
	 */
	private function commit_claim( Slot_Intent $intent ) {
		$guard = $this->authority_guard( $intent );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$claim    = $intent->claim();
		$expected = $intent->expected();
		// A database copy taken mid-commit must not adopt an assignment accepted for another URL.
		if ( ( $this->site_url )() !== $claim['site_url'] ) {
			return $this->error( 'copy_context', __( 'This environment action was started by another site and cannot be completed here.', 'xfacets' ) );
		}

		if ( Slot_Intent::KIND_RECONNECT === $claim['kind'] && class_exists( 'XFacets_AI_Search_Lifecycle' ) ) {
			$detached = ( new XFacets_AI_Search_Lifecycle(
				array(
					'store'       => $this->store,
					'api'         => $this->api,
					'coordinator' => $this,
				)
			) )->detach_copy();
			if ( is_wp_error( $detached ) ) {
				return $detached; }
		}

		if ( Slot_Intent::PHASE_ACCEPTED === $claim['phase'] ) {
			$identity = $this->store->read( XFacets_Index_Slot_Datastore::IDENTITY_OPTION );
			if ( ! $identity['ok'] ) {
				return $this->storage_error();
			}
			if ( $identity['value'] !== $claim['installation_id'] ) {
				if ( $identity['value'] !== $expected['identity_raw'] ) {
					return $this->error( 'needs_support', __( 'The installation identity changed during this environment action. Contact support.', 'xfacets' ) );
				}
				$written = null === $identity['value']
					? $this->store->create( XFacets_Index_Slot_Datastore::IDENTITY_OPTION, $claim['installation_id'] )
					: $this->store->replace_fenced( XFacets_Index_Slot_Datastore::IDENTITY_OPTION, $identity['value'], $claim['installation_id'] );
				if ( ! $this->succeeded( $written ) ) {
					return $this->write_error( $written );
				}
			}
			$next   = $intent->with_claim_phase( Slot_Intent::PHASE_IDENTITY, ( $this->clock )() );
			$intent = is_wp_error( $next ) ? $next : $this->write_intent( $intent, $next );
			if ( is_wp_error( $intent ) ) {
				return $intent;
			}
			$claim = $intent->claim();
		}

		if ( Slot_Intent::PHASE_IDENTITY === $claim['phase'] ) {
			$row = $this->store->read( XFacets_Index_Slot_Datastore::ASSIGNMENT_OPTION );
			if ( ! $row['ok'] ) {
				return $this->storage_error();
			}
			if ( $row['value'] !== $claim['accepted']['assignment_raw'] ) {
				if ( $row['value'] !== $expected['assignment_raw'] ) {
					return $this->error( 'needs_support', __( 'An unexpected environment assignment is stored. Contact support.', 'xfacets' ) );
				}
				$written = null === $row['value']
					? $this->store->create( XFacets_Index_Slot_Datastore::ASSIGNMENT_OPTION, $claim['accepted']['assignment_raw'] )
					: $this->store->replace_fenced( XFacets_Index_Slot_Datastore::ASSIGNMENT_OPTION, $row['value'], $claim['accepted']['assignment_raw'] );
				if ( ! $this->succeeded( $written ) ) {
					return $this->write_error( $written );
				}
			}
			$next   = $intent->with_claim_phase( Slot_Intent::PHASE_ASSIGNMENT, ( $this->clock )() );
			$intent = is_wp_error( $next ) ? $next : $this->write_intent( $intent, $next );
			if ( is_wp_error( $intent ) ) {
				return $intent;
			}
		}

		$deleted = $this->delete_intent( $intent );
		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}
		( $this->flush_bearer )();

		return true;
	}

	private function switch_locked( int $slot, int $revision ) {
		$intent = $this->read_intent();
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}
		if ( null !== $intent ) {
			return $this->error( 'action_pending', __( 'An environment action is already pending. Finish it first.', 'xfacets' ) );
		}
		$current = $this->read_assignment();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( $current->slot() === $slot ) {
			return $this->error( 'same_slot', __( 'Choose a different environment.', 'xfacets' ), 422 );
		}
		$fence = $this->ensure_fence();
		if ( is_wp_error( $fence ) ) {
			return $fence;
		}
		$registry = $this->api->list_slots();
		if ( is_wp_error( $registry ) ) {
			return $registry;
		}
		if ( $this->copied_row( $registry, $current->slot() ) ) {
			return $this->error( 'copied_site', __( 'This database copy is using an environment assigned to another URL. Reconnect the copy to its own slot instead of switching the source site.', 'xfacets' ) );
		}
		$fence = $this->ensure_fence();
		if ( is_wp_error( $fence ) ) {
			return $fence;
		}
		$ai_context = $this->consent_context( false );
		$ai_stopped = $this->stop_ai_search();
		if ( is_wp_error( $ai_stopped ) ) {
			return $ai_stopped; }
		$switched = $this->api->switch_slot( $current, $slot, $revision );
		if ( is_wp_error( $switched ) ) {
			return $switched;
		}
		if ( ! is_wp_error( $ai_context ) && $switched->slot() === $slot && $switched->cache_server_id() === $current->cache_server_id() && $switched->revision() > $revision ) {
			$settled = $this->settle_ai_search( $ai_context['context'] );
			if ( is_wp_error( $settled ) ) {
				return $settled; }
		}
		$written = $this->store->replace_fenced( XFacets_Index_Slot_Datastore::ASSIGNMENT_OPTION, $current->raw(), $switched->serialized() );
		if ( ! $this->succeeded( $written ) ) {
			return $this->write_error( $written );
		}
		( $this->flush_bearer )();

		return array( 'assignment' => $switched->to_browser_array() );
	}

	/**
	 * Reconnect a database copy. The source and target context, the copy's previous assignment bytes
	 * and the new identity are frozen in an intent before anything is sent, so a lost reply or a
	 * crash at any local commit step is resumed with exactly the same request and expectations,
	 * and the copy never exposes a new identity with the source's assignment.
	 */
	private function reconnect_copy_locked( int $slot, int $revision ) {
		$intent = $this->read_intent();
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}
		if ( null !== $intent ) {
			if ( Slot_Intent::STATE_RECONNECTING === $intent->state() && $intent->claim()['target_slot'] === $slot ) {
				return $this->send_claim( $intent );
			}

			return $this->error( 'action_pending', __( 'An environment action is already pending. Finish it first.', 'xfacets' ) );
		}
		$current = $this->read_assignment();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( $this->recovered && $current->slot() === $slot ) {
			// Repeating the interrupted reconnection: it has just been completed.
			return $this->projection();
		}
		$authority = $this->current_authority( $current->cache_server_id() );
		if ( is_wp_error( $authority ) ) {
			return $authority;
		}

		$identity = $this->read_identity();
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		$legacy = $this->store->read( self::PENDING_RECONNECT_OPTION );
		if ( ! $legacy['ok'] ) {
			return $this->storage_error();
		}
		if ( null !== $legacy['value'] ) {
			// Keep unexpected historical bytes for manual disposition; never adopt old identities.
			return $this->error( 'invalid_pending', __( 'The pending reconnection is invalid and needs manual review.', 'xfacets' ) );
		}
		$fence = $this->ensure_fence();
		if ( is_wp_error( $fence ) ) {
			return $fence;
		}
		$registry = $this->list_for( $authority );
		if ( is_wp_error( $registry ) ) {
			return $registry;
		}
		if ( ! $this->copied_row( $registry, $current->slot() ) || $current->slot() === $slot ) {
			return $this->error( 'not_a_copy', __( 'This installation is not a copy that can be reconnected to the selected slot.', 'xfacets' ) );
		}
		if ( $registry['revision'] !== $revision ) {
			return $this->error( 'revision_conflict', __( 'The environments changed. Refresh the list and try again.', 'xfacets' ) );
		}
		$target = $registry['slots'][ $slot - 1 ] ?? null;
		if ( ! is_array( $target ) || ! in_array( $target['connection_state'], array( 'unassigned', 'connected', 'sync_required' ), true )
			|| ( 'unassigned' !== $target['connection_state'] && ! $this->same_site_url( $target['site_url'], ( $this->site_url )() ) )
		) {
			return $this->error( 'target_unavailable', __( 'Choose a free slot or the slot already registered for this copy URL.', 'xfacets' ) );
		}

		$source_identity = $identity;
		$reconnect       = Slot_Intent::new_reconnect(
			array(
				'source_slot'                            => $current->slot(),
				'source_installation_id'                 => $source_identity,
				'target_slot'                            => $slot,
				'expected_revision'                      => $revision,
				'target_unassigned_at_expected_revision' => 'unassigned' === $target['connection_state'],
				'site_url'                               => ( $this->site_url )(),
				'installation_id'                        => ( $this->uuid )(),
				'rotated'                                => true,
			),
			$source_identity,
			(string) $current->raw(),
			$authority,
			( $this->uuid )(),
			( $this->clock )()
		);
		$stored          = is_wp_error( $reconnect ) ? $reconnect : $this->write_intent( null, $reconnect );

		return is_wp_error( $stored ) ? $stored : $this->send_claim( $stored );
	}

	/**
	 * Before a disconnect, a partition sync session that did not finish cleanly must be gone. Only
	 * a definitive `cancelled` or "that session is no longer current" answer counts; anything else
	 * keeps the disconnect blocked. The local start time is never evidence of gateway expiry.
	 */
	private function settle_gateway_session( $sync ) {
		if ( ! is_array( $sync ) || 'language_partitions_v1' !== ( $sync['index_mode'] ?? '' ) || empty( $sync['gateway_session_id'] ) ) {
			return true;
		}
		if ( ! empty( $sync['done'] ) && empty( $sync['totals']['errors'] ) ) {
			return true;
		}
		$result = ( $this->cancel_session )( (string) $sync['gateway_session_id'] );
		if ( is_array( $result ) && 'cancelled' === ( $result['state'] ?? null ) ) {
			return true;
		}
		if ( is_wp_error( $result ) && self::STALE_SESSION_CODE === $result->get_error_code() ) {
			return true;
		}

		return $this->error( 'sync_session_unresolved', __( 'An unfinished product sync session could not be closed on the managed service. Disconnect stays blocked until it is.', 'xfacets' ) );
	}

	/** @return array{fingerprint:string,cache_server_id:?int}|WP_Error */
	private function current_authority( ?int $cache_server_id ) {
		$fingerprint = ( $this->authority )();
		if ( ! is_string( $fingerprint ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $fingerprint ) ) {
			return $this->error( 'missing_license', __( 'Activate the license before changing environments.', 'xfacets' ) );
		}

		return array(
			'fingerprint'     => $fingerprint,
			'cache_server_id' => $cache_server_id,
		);
	}

	/** The configured control plane must still be the one the pending action belongs to. */
	private function authority_guard( Slot_Intent $intent ) {
		$current = ( $this->authority )();

		return is_string( $current ) && hash_equals( $intent->authority()['fingerprint'], $current )
			? true
			: $this->error( 'authority_changed', __( 'The license or control-plane origin changed since this environment action started. It stays pending until the original license is restored.', 'xfacets' ) );
	}

	private function bound_api( Slot_Intent $intent ): XFacets_Index_Slot_API_Client {
		return $this->api->with_expected_authority( $intent->authority()['fingerprint'] );
	}

	/** @return array|WP_Error */
	private function list_for( array $authority ) {
		return $this->api->with_expected_authority( $authority['fingerprint'] )->list_slots();
	}

	/** An accepted assignment must be for the target slot and, when known, the bound cache server. */
	private function belongs_to( Slot_Assignment $assignment, Slot_Intent $intent ): bool {
		$bound = $intent->authority()['cache_server_id'];

		return $assignment->slot() === $intent->claim()['target_slot']
			&& ( null === $bound || $assignment->cache_server_id() === $bound );
	}

	/** Verify, immediately before a request leaves the site, that this actor still holds the lock. */
	private function ensure_fence() {
		return $this->store->owns_lock()
			? true
			: $this->error( 'fence_lost', __( 'The environment action lost its database lock and stopped. Reload; it will resume from where it stopped.', 'xfacets' ), 503 );
	}

	private function record_answer( Slot_Intent $intent, $result, bool $claim ): void {
		$kind   = $this->answer_kind( $result );
		$code   = $this->answer_code( $result );
		$status = $this->answer_status( $result );
		$answer = $claim
			? $intent->with_claim_answer( $kind, $code, $status, ( $this->clock )() )
			: $intent->with_release_answer( $kind, $code, $status, ( $this->clock )() );
		if ( ! is_wp_error( $answer ) ) {
			$this->write_intent( $intent, $answer );
		}
	}

	/** @return Slot_Intent|null|WP_Error */
	private function read_intent() {
		$row = $this->store->read( Slot_Intent::OPTION_NAME );
		if ( ! $row['ok'] ) {
			return $this->storage_error();
		}
		if ( null === $row['value'] ) {
			return null;
		}
		$intent = Slot_Intent::from_raw( $row['value'] );

		return is_wp_error( $intent ) ? $this->error( 'needs_support', __( 'The stored environment action is unreadable. Contact support.', 'xfacets' ), 500 ) : $intent;
	}

	/** @return Slot_Assignment|WP_Error */
	private function read_assignment() {
		$row = $this->store->read( XFacets_Index_Slot_Datastore::ASSIGNMENT_OPTION );
		if ( ! $row['ok'] ) {
			return $this->storage_error();
		}
		$assignment = null === $row['value'] ? null : Slot_Assignment::from_raw( $row['value'] );

		return $assignment instanceof Slot_Assignment ? $assignment : $this->error( 'missing_assignment', __( 'No current environment is assigned.', 'xfacets' ) );
	}

	/** @return string|WP_Error */
	private function read_identity() {
		$row = $this->store->read( XFacets_Index_Slot_Datastore::IDENTITY_OPTION );
		if ( ! $row['ok'] ) {
			return $this->storage_error();
		}

		return $this->valid_identity( $row['value'] ) ? $row['value'] : $this->error( 'missing_identity', __( 'The installation identity is missing.', 'xfacets' ) );
	}

	/** @return Slot_Intent|WP_Error The stored value with its stored bytes. */
	private function write_intent( ?Slot_Intent $old, Slot_Intent $next ) {
		$serialized = $next->serialized();
		$result     = null === $old
			? $this->store->create( Slot_Intent::OPTION_NAME, $serialized )
			: $this->store->replace_fenced( Slot_Intent::OPTION_NAME, (string) $old->raw(), $serialized );

		return $this->succeeded( $result ) ? Slot_Intent::from_raw( $serialized ) : $this->write_error( $result );
	}

	private function delete_intent( Slot_Intent $intent ) {
		$result = $this->store->delete_fenced( Slot_Intent::OPTION_NAME, (string) $intent->raw() );

		return $this->succeeded( $result ) ? true : $this->write_error( $result );
	}

	private function succeeded( string $result ): bool {
		return in_array( $result, array( XFacets_Index_Slot_Datastore::RESULT_COMMITTED, XFacets_Index_Slot_Datastore::RESULT_ALREADY ), true );
	}

	private function write_error( string $result ): WP_Error {
		if ( XFacets_Index_Slot_Datastore::RESULT_LOST_FENCE === $result ) {
			return $this->error( 'fence_lost', __( 'The environment action lost its database lock and stopped. Reload; it will resume from where it stopped.', 'xfacets' ), 503 );
		}
		if ( XFacets_Index_Slot_Datastore::RESULT_CONFLICT === $result ) {
			return $this->error( 'state_changed', __( 'The environment state changed during this action. Reload and try again.', 'xfacets' ) );
		}

		return $this->storage_error();
	}

	private function storage_error(): WP_Error {
		return $this->error( 'storage_unavailable', __( 'The environment state could not be read or written safely. Nothing further was changed.', 'xfacets' ), 503 );
	}

	private function project( Slot_Intent $intent ): array {
		$authority_changed = ! hash_equals( $intent->authority()['fingerprint'], (string) ( $this->authority )() );
		if ( Slot_Intent::STATE_PENDING === $intent->state() ) {
			$release = $intent->release();

			return array(
				'state'             => 'pending',
				'slot'              => $release['slot'],
				'ambiguous'         => $intent->may_have_sent_release(),
				'may_keep'          => $intent->can_keep(),
				'may_retry'         => true,
				'may_reconfirm'     => $intent->may_have_sent_release(),
				'warned'            => $release['warned'],
				'copy_context'      => ( $this->site_url )() !== $release['site_url'],
				'authority_changed' => $authority_changed,
				'last_result'       => $release['last_result'],
				'last_code'         => $release['last_code'],
				'last_status'       => $release['last_status'],
			);
		}
		if ( Slot_Intent::STATE_DISCONNECTED === $intent->state() ) {
			return array( 'state' => 'disconnected' );
		}
		$claim     = $intent->claim();
		$reconnect = Slot_Intent::STATE_RECONNECTING === $intent->state();

		return array(
			'state'               => $reconnect ? 'reconnecting' : 'claiming',
			'target_slot'         => $claim['target_slot'],
			'phase'               => $claim['phase'],
			'ambiguous'           => $intent->may_have_sent_claim(),
			'may_retry'           => true,
			'may_check_ownership' => ! $reconnect && $intent->may_have_sent_claim() && Slot_Intent::PHASE_SENDING === $claim['phase'],
			'may_cancel'          => ! $intent->may_have_sent_claim(),
			'copy_context'        => ( $this->site_url )() !== $claim['site_url'],
			'authority_changed'   => $authority_changed,
			'last_result'         => $claim['last_result'],
			'last_code'           => $claim['last_code'],
			'last_status'         => $claim['last_status'],
			'probe_outcome'       => null === $claim['probe'] ? '' : $claim['probe']['outcome'],
		);
	}

	private function answer_kind( $result ): string {
		return $this->answer_status( $result ) > 0 ? 'refused' : 'uncertain';
	}

	private function answer_code( $result ): string {
		$code = is_wp_error( $result ) ? strtolower( (string) $result->get_error_code() ) : 'invalid_response';

		return 1 === preg_match( '/^[a-z0-9_]{1,128}$/', $code ) ? $code : 'unknown_error';
	}

	private function answer_status( $result ): int {
		$data = is_wp_error( $result ) ? $result->get_error_data() : null;

		return is_array( $data ) && is_int( $data['status'] ?? null ) ? $data['status'] : 0;
	}

	private function copied_row( array $registry, int $slot ): bool {
		$row = $registry['slots'][ $slot - 1 ] ?? null;

		return is_array( $row ) && '' !== $row['site_url'] && ! $this->same_site_url( $row['site_url'], ( $this->site_url )() );
	}

	private function same_site_url( $left, $right ): bool {
		return untrailingslashit( strtolower( (string) $left ) ) === untrailingslashit( strtolower( (string) $right ) );
	}

	private function valid_identity( $value ): bool {
		return is_string( $value ) && trim( $value ) === $value && 8 <= strlen( $value ) && 200 >= strlen( $value ) && 0 === preg_match( '/[\x00-\x1F\x7F]/', $value );
	}

	private function error( string $suffix, string $message, int $status = 409 ): WP_Error {
		return new WP_Error( 'xfacets_index_slot_' . $suffix, $message, array( 'status' => $status ) );
	}

	/** AI consent is a separate lifecycle from Search Analytics collection. */
	private function stop_ai_search() {
		return class_exists( 'XFacets_AI_Search_Lifecycle' )
			? ( new XFacets_AI_Search_Lifecycle(
				array(
					'store'       => $this->store,
					'api'         => $this->api,
					'coordinator' => $this,
				)
			) )->stop_locally( true ) : true;
	}

	private function settle_ai_search( array $context ) {
		return class_exists( 'XFacets_AI_Search_Lifecycle' )
			? ( new XFacets_AI_Search_Lifecycle(
				array(
					'store'       => $this->store,
					'api'         => $this->api,
					'coordinator' => $this,
				)
			) )->settle_removed( $context ) : true;
	}

	/** Durable, local, non-destructive stop of Search Analytics collection. */
	public static function stop_search_analytics() {
		return class_exists( 'XFacets_Search_Analytics_Lifecycle' )
			? ( new XFacets_Search_Analytics_Lifecycle() )->disconnect()
			: new WP_Error( 'xfacets_search_analytics_lifecycle_unavailable', __( 'Search Analytics could not be stopped.', 'xfacets' ) );
	}

	/** Forget this site's cached short-lived gateway bearer. It does not revoke an issued one. */
	public static function flush_gateway_entitlement(): void {
		$app      = function_exists( 'xfacets' ) ? xfacets() : null;
		$services = is_object( $app ) ? get_object_vars( $app ) : array();
		$client   = $services['gateway_client'] ?? null;
		if ( $client instanceof XFacets_Gateway_Client ) {
			$client->flush_entitlement();
		}
	}

	/** Cancel this site's own gateway staging session while it still holds the slot. */
	public static function cancel_gateway_session( string $session_id ) {
		$app      = function_exists( 'xfacets' ) ? xfacets() : null;
		$services = is_object( $app ) ? get_object_vars( $app ) : array();
		$client   = $services['gateway_client'] ?? null;

		return $client instanceof XFacets_Gateway_Client
			? $client->language_sync_cancel( $session_id )
			: new WP_Error( 'xfacets_gateway_unavailable', __( 'The managed gateway client is unavailable.', 'xfacets' ) );
	}
}
