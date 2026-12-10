<?php
/** XFT-197 disconnect/claim intent: exact schema, invariants and the irreversible chain flags. */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private $data = null ) {
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function __( $text, $domain = null ) { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-assignment.php';
require_once dirname( __DIR__ ) . '/includes/indexables/class-xfacets-index-slot-intent.php';
require_once __DIR__ . '/lib/assertions.php';

use XFacets\Indexables\XFacets_Index_Slot_Intent as Intent;

const XFACETS_INTENT_NOW = '2026-10-10 12:00:00';

function xfacets_intent_uuid( int $n ): string {
	return sprintf( '%08d-0000-4000-8000-000000000000', $n );
}

function xfacets_intent_authority( string $key = 'synthetic-license' ): array {
	return array( 'fingerprint' => hash( 'sha256', 'https://cp.example' . "\n" . $key ), 'cache_server_id' => 516 );
}

function xfacets_intent_pending(): Intent {
	return Intent::pending_release(
		array( 'cache_server_id' => 516, 'slot' => 2, 'expected_revision' => 5, 'site_url' => 'https://shop.example/', 'installation_id_sha256' => hash( 'sha256', 'synthetic-installation-0001' ) ),
		'a:1:{s:1:"x";i:1;}',
		xfacets_intent_authority(),
		xfacets_intent_uuid( 1 ),
		XFACETS_INTENT_NOW
	);
}

function xfacets_intent_claim_context( int $revision = 6 ): array {
	return array( 'target_slot' => 2, 'expected_revision' => $revision, 'target_unassigned_at_expected_revision' => true, 'site_url' => 'https://dev.example/', 'installation_id' => 'rotated-identity-0002', 'rotated' => true );
}

$tests = array();

$tests['a_pending_release_round_trips_exactly_and_keeps_its_stored_bytes'] = static function (): void {
	$intent = xfacets_intent_pending();
	xfacets_true( $intent instanceof Intent, 'A valid pending release was refused.' );
	$raw    = $intent->serialized();
	$read   = Intent::from_raw( $raw );
	xfacets_same( $intent->to_array(), $read->to_array(), 'The stored intent did not round-trip.' );
	xfacets_same( $raw, $read->raw(), 'The stored bytes were not kept for a byte-exact replacement.' );
	xfacets_same( null, $intent->raw(), 'A value never stored claimed stored bytes.' );
};

$tests['unknown_missing_or_mistyped_fields_and_corrupt_bytes_fail_closed'] = static function (): void {
	$valid = xfacets_intent_pending()->to_array();
	$cases = array(
		'unknown field'          => $valid + array( 'extra' => true ),
		'missing chain'          => array_diff_key( $valid, array( 'chain' => true ) ),
		'string generation'      => array_merge( $valid, array( 'generation' => '2' ) ),
		'unknown state'          => array_merge( $valid, array( 'state' => 'released' ) ),
		'pending without release' => array_merge( $valid, array( 'release' => null ) ),
		'pending with a claim'   => array_merge( $valid, array( 'claim' => xfacets_intent_claim_context() ) ),
		'non-boolean flag'       => array_replace_recursive( $valid, array( 'chain' => array( 'may_have_sent_release' => 1 ) ) ),
		'bad identity hash'      => array_replace_recursive( $valid, array( 'release' => array( 'installation_id_sha256' => 'abc' ) ) ),
		'fourth slot'            => array_replace_recursive( $valid, array( 'release' => array( 'slot' => 4 ) ) ),
		'uppercase code'         => array_replace_recursive( $valid, array( 'release' => array( 'last_code' => 'Bad Code' ) ) ),
		'missing authority'      => array_diff_key( $valid, array( 'authority' => true ) ),
		'short fingerprint'      => array_replace_recursive( $valid, array( 'authority' => array( 'fingerprint' => 'abc' ) ) ),
		'string cache server'    => array_replace_recursive( $valid, array( 'authority' => array( 'cache_server_id' => '516' ) ) ),
		'extra authority key'    => array_replace_recursive( $valid, array( 'authority' => array( 'licence_key' => 'x' ) ) ),
	);
	foreach ( $cases as $label => $data ) {
		xfacets_error( Intent::from_array( $data ), 'xfacets_index_slot_invalid_intent', 'An intent with ' . $label . ' was accepted.' );
	}
	foreach ( array( 'not serialized', 'O:8:"stdClass":0:{}', serialize( 'a string' ) ) as $raw ) {
		xfacets_error( Intent::from_raw( $raw ), 'xfacets_index_slot_invalid_intent', 'Corrupt intent bytes were accepted.' );
	}
};

$tests['the_release_flag_is_irreversible_and_keep_requires_that_nothing_was_ever_sent'] = static function (): void {
	$pending = xfacets_intent_pending();
	xfacets_true( $pending->can_keep(), 'Keep was refused before anything was sent.' );
	$sent = $pending->with_release_sent( XFACETS_INTENT_NOW );
	xfacets_true( $sent->may_have_sent_release() && ! $sent->can_keep(), 'Keep survived a write-ahead send.' );
	$answered = $sent->with_release_answer( 'refused', 'xfacets_index_slot_control_plane_xfs_index_slot_invalid_signature', 401, XFACETS_INTENT_NOW );
	xfacets_false( $answered->can_keep(), 'A refusal re-enabled Keep.' );
	$reconfirmed = $answered->reconfirmed( 9, xfacets_intent_uuid( 2 ), XFACETS_INTENT_NOW );
	xfacets_same( 0, $reconfirmed->release()['sent'], 'The new operation did not start its own send counter.' );
	xfacets_true( $reconfirmed->may_have_sent_release(), 'Re-confirmation reset the chain-level sent flag.' );
	xfacets_false( $reconfirmed->can_keep(), 'Re-confirmation restored the right to Keep.' );
	xfacets_same( array( 9, true ), array( $reconfirmed->release()['expected_revision'], $reconfirmed->release()['warned'] ), 'Re-confirmation did not record the new warned revision.' );
	xfacets_same( array( xfacets_intent_uuid( 1 ), 5, 'refused', 401 ), array( $reconfirmed->history()[0]['operation_id'], $reconfirmed->history()[0]['revision'], $reconfirmed->history()[0]['result'], $reconfirmed->history()[0]['status'] ), 'The previous operation was not kept in the chain history.' );
	xfacets_same( 4, $reconfirmed->generation(), 'Generations did not advance once per transition.' );
};

$tests['a_sent_claim_keeps_its_frozen_context_until_a_disposition'] = static function (): void {
	$disconnected = xfacets_intent_pending()->with_release_sent( XFACETS_INTENT_NOW )->disconnected( 'released', XFACETS_INTENT_NOW );
	$claiming     = $disconnected->claiming( xfacets_intent_claim_context(), 'previous-identity-0001', xfacets_intent_authority(), xfacets_intent_uuid( 3 ), XFACETS_INTENT_NOW );
	xfacets_true( $claiming instanceof Intent, 'A claim from a disconnected chain was refused.' );
	xfacets_true( $claiming->claim_cancelled( XFACETS_INTENT_NOW ) instanceof Intent, 'A never-sent claim could not be cancelled.' );
	$sent = $claiming->with_claim_sent( XFACETS_INTENT_NOW );
	xfacets_error( $sent->claim_cancelled( XFACETS_INTENT_NOW ), 'xfacets_index_slot_invalid_intent', 'A claim that may have been sent was cancelled.' );
	$answered = $sent->with_claim_answer( 'refused', 'xfacets_index_slot_control_plane_xfs_index_slot_revision_conflict', 409, XFACETS_INTENT_NOW )
		->with_probe( 'not_assigned', 6, '', XFACETS_INTENT_NOW );
	xfacets_same( array( 2, 6, 'rotated-identity-0002', 'https://dev.example/' ), array( $answered->claim()['target_slot'], $answered->claim()['expected_revision'], $answered->claim()['installation_id'], $answered->claim()['site_url'] ), 'A refusal or probe changed the frozen claim context.' );
	xfacets_true( $answered->may_have_sent_claim(), 'A non-definitive answer cleared the sent flag.' );
	$disposed = $answered->claim_disposed( 'not_assigned', '', 200, XFACETS_INTENT_NOW );
	xfacets_same( array( 'disconnected', false, null ), array( $disposed->state(), $disposed->may_have_sent_claim(), $disposed->claim() ), 'A disposition did not settle the claim.' );
	xfacets_true( $disposed->may_have_sent_release(), 'A claim disposition erased the release history.' );
	xfacets_same( 'claim', $disposed->history()[1]['kind'], 'The disposed claim was not archived.' );
};

$tests['claim_phases_advance_only_in_order_and_require_an_accepted_result'] = static function (): void {
	$claim = Intent::new_claim( array_merge( xfacets_intent_claim_context(), array( 'rotated' => false ) ), null, xfacets_intent_authority(), xfacets_intent_uuid( 4 ), XFACETS_INTENT_NOW )->with_claim_sent( XFACETS_INTENT_NOW );
	xfacets_error( $claim->with_claim_phase( Intent::PHASE_IDENTITY, XFACETS_INTENT_NOW ), 'xfacets_index_slot_invalid_intent', 'A phase advanced without an accepted result.' );
	$accepted = $claim->with_claim_accepted( 'a:1:{s:4:"slot";i:2;}', XFACETS_INTENT_NOW );
	xfacets_error( $accepted->with_claim_phase( Intent::PHASE_ASSIGNMENT, XFACETS_INTENT_NOW ), 'xfacets_index_slot_invalid_intent', 'A phase was skipped.' );
	$identity = $accepted->with_claim_phase( Intent::PHASE_IDENTITY, XFACETS_INTENT_NOW );
	xfacets_same( Intent::PHASE_ASSIGNMENT, $identity->with_claim_phase( Intent::PHASE_ASSIGNMENT, XFACETS_INTENT_NOW )->claim()['phase'], 'The ordered phases did not advance.' );
	xfacets_error( $identity->with_claim_answer( 'refused', 'x', 409, XFACETS_INTENT_NOW ), 'xfacets_index_slot_invalid_intent', 'An accepted claim was reopened by a later answer.' );
	$data = $accepted->to_array();
	$data['claim']['target_unassigned_at_expected_revision'] = false;
	xfacets_error( Intent::from_array( $data ), 'xfacets_index_slot_invalid_intent', 'A claim without the confirmed unassigned target was accepted.' );
};

$tests['illegal_transitions_are_refused_without_touching_missing_keys'] = static function (): void {
	$pending = xfacets_intent_pending();
	foreach ( array(
		'claim sent while pending' => static fn() => $pending->with_claim_sent( XFACETS_INTENT_NOW ),
		'claim from pending'       => static fn() => $pending->claiming( xfacets_intent_claim_context(), null, xfacets_intent_authority(), xfacets_intent_uuid( 5 ), XFACETS_INTENT_NOW ),
		'probe while pending'      => static fn() => $pending->with_probe( 'refused', null, '', XFACETS_INTENT_NOW ),
	) as $label => $transition ) {
		xfacets_error( $transition(), 'xfacets_index_slot_invalid_intent', 'An illegal transition was accepted: ' . $label . '.' );
	}
	$disconnected = $pending->with_release_sent( XFACETS_INTENT_NOW )->disconnected( 'not_assigned', XFACETS_INTENT_NOW );
	xfacets_error( $disconnected->with_release_sent( XFACETS_INTENT_NOW ), 'xfacets_index_slot_invalid_intent', 'A disconnected chain sent a release.' );
	xfacets_error( $disconnected->reconfirmed( 7, xfacets_intent_uuid( 6 ), XFACETS_INTENT_NOW ), 'xfacets_index_slot_invalid_intent', 'A disconnected chain was re-confirmed.' );
};

$tests['history_is_bounded_and_dropped_entries_are_counted_never_forgotten'] = static function (): void {
	$intent = xfacets_intent_pending()->with_release_sent( XFACETS_INTENT_NOW );
	for ( $i = 0; $i < 25; ++$i ) {
		$intent = $intent->reconfirmed( 10 + $i, xfacets_intent_uuid( 100 + $i ), XFACETS_INTENT_NOW );
	}
	xfacets_same( Intent::HISTORY_LIMIT, count( $intent->history() ), 'The history was not bounded.' );
	xfacets_same( 5, $intent->to_array()['chain']['history_dropped'], 'Dropped history entries were not counted.' );
	xfacets_true( $intent->may_have_sent_release(), 'Bounding the history cleared the sent flag.' );
};

$tests['a_copy_reconnection_freezes_source_target_and_expected_bytes'] = static function (): void {
	$context   = array( 'source_slot' => 1, 'source_installation_id' => 'source-identity-0001', 'target_slot' => 3, 'expected_revision' => 7, 'target_unassigned_at_expected_revision' => true, 'site_url' => 'https://dev.example/', 'installation_id' => 'copy-identity-0003', 'rotated' => true );
	$reconnect = Intent::new_reconnect( $context, 'source-identity-0001', 'a:1:{s:4:"slot";i:1;}', xfacets_intent_authority(), xfacets_intent_uuid( 7 ), XFACETS_INTENT_NOW );
	xfacets_true( $reconnect instanceof Intent, 'A valid copy reconnection was refused.' );
	xfacets_same( array( Intent::STATE_RECONNECTING, Intent::KIND_RECONNECT, 'a:1:{s:4:"slot";i:1;}', 'source-identity-0001' ), array( $reconnect->state(), $reconnect->claim()['kind'], $reconnect->expected()['assignment_raw'], $reconnect->expected()['identity_raw'] ), 'The reconnection did not freeze its expected bytes.' );
	$sent = $reconnect->with_claim_sent( XFACETS_INTENT_NOW )->with_claim_answer( 'uncertain', 'http_request_failed', 0, XFACETS_INTENT_NOW );
	xfacets_same( array( 1, 3, 'source-identity-0001', 'copy-identity-0003' ), array( $sent->claim()['source_slot'], $sent->claim()['target_slot'], $sent->claim()['source_installation_id'], $sent->claim()['installation_id'] ), 'An answer changed the frozen reconnection context.' );
	xfacets_error( $sent->claim_disposed( 'refused', 'x', 409, XFACETS_INTENT_NOW ), 'xfacets_index_slot_invalid_intent', 'A sent reconnection was disposed.' );
	xfacets_error( $reconnect->claim_cancelled( XFACETS_INTENT_NOW ), 'xfacets_index_slot_invalid_intent', 'A reconnection took the claim cancellation path.' );
	$identity = $sent->with_claim_accepted( 'a:1:{s:4:"slot";i:3;}', XFACETS_INTENT_NOW )->with_claim_phase( Intent::PHASE_IDENTITY, XFACETS_INTENT_NOW );
	xfacets_same( Intent::PHASE_IDENTITY, $identity->claim()['phase'], 'An accepted reconnection could not advance its commit phase.' );
	foreach ( array(
		'same source and target'   => array( 'target_slot' => 1 ),
		'same source and new id'   => array( 'installation_id' => 'source-identity-0001' ),
		'missing source identity'  => array( 'source_installation_id' => null ),
	) as $label => $change ) {
		xfacets_error( Intent::new_reconnect( array_merge( $context, $change ), 'source-identity-0001', 'a:1:{s:4:"slot";i:1;}', xfacets_intent_authority(), xfacets_intent_uuid( 8 ), XFACETS_INTENT_NOW ), 'xfacets_index_slot_invalid_intent', 'A reconnection with ' . $label . ' was accepted.' );
	}
	$data = $reconnect->to_array();
	$data['claim']['kind'] = Intent::KIND_CLAIM;
	xfacets_error( Intent::from_array( $data ), 'xfacets_index_slot_invalid_intent', 'A reconnecting state with a claim context was accepted.' );
};

$tests['a_claim_binds_the_authority_current_at_its_confirmation'] = static function (): void {
	$disconnected = xfacets_intent_pending()->with_release_sent( XFACETS_INTENT_NOW )->disconnected( 'released', XFACETS_INTENT_NOW );
	$renewed      = array( 'fingerprint' => xfacets_intent_authority( 'other-license' )['fingerprint'], 'cache_server_id' => null );
	$claiming     = $disconnected->claiming( xfacets_intent_claim_context(), null, $renewed, xfacets_intent_uuid( 9 ), XFACETS_INTENT_NOW );
	xfacets_same( $renewed, $claiming->authority(), 'The claim did not bind the authority of its own confirmation.' );
	xfacets_same( xfacets_intent_authority(), $disconnected->authority(), 'The release chain lost its own authority.' );
};

xfacets_run( $tests, 'XFT-197 index-slot intent tests' );
