<?php
/**
 * Fail-closed local consent state; CP authorization remains independent.
 *
 * @package XFacets/Gateway
 */
defined( 'ABSPATH' ) || exit;

final class XFacets_AI_Search_Settings {
	const OPTION = 'xfacets_ai_search_settings';

	public static function enabled(): bool {
		return null !== self::token();
	}

	/** Fresh operation identity also fences an off-to-on change during a search. */
	public static function token(): ?string {
		try {
			if ( ! class_exists( 'XFacets_Index_Slot_Datastore' ) ) {
				return null; }
			$store = XFacets_Index_Slot_Datastore::instance();
			$row   = $store->read( self::OPTION );
			$state = $row['ok'] ? self::decode( $row['value'] ) : null;
			if ( null === $state || ! $state['enabled'] || $state['pending'] || null === $state['context'] ) {
				return null; }
			$barrier = $store->read_barrier( true );
			$id      = $store->read( XFacets_Index_Slot_Datastore::IDENTITY_OPTION );
			if ( ! $barrier['ok'] || null !== $barrier['intent'] || null === $barrier['assignment'] || ! $id['ok'] || ! is_string( $id['value'] ) ) {
				return null; }
			$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::from_raw( $barrier['assignment'] );
			if ( is_wp_error( $assignment ) || ! class_exists( 'XFacets_Control_Plane_Client' ) ) {
				return null; }
			$context = $state['context'];
			return $context['authority'] === XFacets_Control_Plane_Client::api_authority() && $context['site_url'] === home_url( '/' )
				&& $context['identity_hash'] === hash( 'sha256', $id['value'] ) && $context['cache_server_id'] === $assignment->cache_server_id()
				&& $context['slot'] === $assignment->slot() ? $state['operation'] : null;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/** @return array|null Missing means default off; malformed/legacy state never enables. */
	public static function decode( ?string $raw ): ?array {
		if ( null === $raw ) {
			return self::initial(); }
		if ( strlen( $raw ) > 8192 ) {
			return null; }
		$value = @unserialize(
			$raw,
			array(
				'allowed_classes' => false,
				'max_depth'       => 8,
			)
		); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Invalid storage fails closed.
		// The old boolean was an inactive prerequisite, never a confirmed CP decision.
		if ( is_array( $value ) && array( 'enabled' ) === array_keys( $value ) && is_bool( $value['enabled'] ) ) {
			return self::initial(); }
		return self::valid( $value ) ? $value : null;
	}

	public static function initial(): array {
		return array(
			'schema_version' => 1,
			'operation'      => '',
			'enabled'        => false,
			'pending'        => false,
			'attempt'        => 0,
			'context'        => null,
		);
	}

	public static function valid( $value ): bool {
		if ( ! is_array( $value ) ) {
			return false; }
		$keys = array_keys( $value );
		sort( $keys, SORT_STRING );
		if ( array( 'attempt', 'context', 'enabled', 'operation', 'pending', 'schema_version' ) !== $keys || 1 !== $value['schema_version']
			|| ! is_bool( $value['enabled'] ) || ! is_bool( $value['pending'] ) || ( $value['enabled'] && $value['pending'] )
			|| ! is_int( $value['attempt'] ) || $value['attempt'] < 0 || $value['attempt'] > 3 || ! is_string( $value['operation'] )
			|| ( '' !== $value['operation'] && 1 !== preg_match( '/^[a-f0-9-]{36}$/D', $value['operation'] ) ) ) {
			return false; }
		if ( '' === $value['operation'] ) {
			return $value === self::initial(); }
		if ( null === $value['context'] ) {
			return ! $value['enabled']; }
		$c = $value['context'];
		if ( ! is_array( $c ) ) {
			return false; }
		$keys = array_keys( $c );
		sort( $keys, SORT_STRING );
		return array( 'authority', 'cache_server_id', 'identity_hash', 'site_url', 'slot' ) === $keys
			&& is_string( $c['authority'] ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $c['authority'] )
			&& is_string( $c['identity_hash'] ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $c['identity_hash'] )
			&& is_string( $c['site_url'] ) && '' !== $c['site_url'] && strlen( $c['site_url'] ) <= 2048
			&& is_int( $c['cache_server_id'] ) && $c['cache_server_id'] > 0 && is_int( $c['slot'] ) && $c['slot'] >= 1 && $c['slot'] <= 3;
	}
}
