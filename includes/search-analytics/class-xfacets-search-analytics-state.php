<?php
/**
 * Query-free local operational state for search analytics.
 *
 * @package XFacets/SearchAnalytics
 */

defined( 'ABSPATH' ) || exit;

/** Stores enablement and sanitized lifecycle status, never search terms or event identifiers. */
final class XFacets_Search_Analytics_State {

	const OPTION_NAME    = 'xfacets_search_analytics_state';
	const SCHEMA_VERSION = 1;
	const RETENTION_DAYS = 90;
	const NOTICE_VERSION = 'search-analytics-v1-2026-08-20';

	const FIELDS = array(
		'enabled',
		'schema_version',
		'enabled_at_gmt',
		'notice_version',
		'disabled_at_gmt',
		'retention_days',
		'last_cleanup_at_gmt',
		'last_success_at_gmt',
		'last_delete_at_gmt',
		'last_disconnect_at_gmt',
		'last_error_code',
		'last_error_at_gmt',
	);

	public static function defaults(): array {
		return array(
			'enabled'                => false,
			'schema_version'         => self::SCHEMA_VERSION,
			'enabled_at_gmt'         => '',
			'notice_version'         => '',
			'disabled_at_gmt'        => '',
			'retention_days'         => self::RETENTION_DAYS,
			'last_cleanup_at_gmt'    => '',
			'last_success_at_gmt'    => '',
			'last_delete_at_gmt'     => '',
			'last_disconnect_at_gmt' => '',
			'last_error_code'        => '',
			'last_error_at_gmt'      => '',
		);
	}

	/** Return a safe state without creating the option on ordinary reads. */
	public function get(): array {
		$stored = get_option( self::OPTION_NAME, null );
		if ( ! is_array( $stored ) || self::SCHEMA_VERSION !== (int) ( $stored['schema_version'] ?? 0 ) ) {
			return self::defaults();
		}

		return $this->canonicalize( array_merge( self::defaults(), $stored ) );
	}

	public function is_enabled(): bool {
		$state = $this->get();
		return true === $state['enabled'] && self::NOTICE_VERSION === $state['notice_version'];
	}

	/**
	 * Update allowlisted operational fields only.
	 *
	 * The lifecycle orchestrator verifies remote storage before calling this for enablement.
	 *
	 * @return array|WP_Error
	 */
	public function update( array $changes ) {
		$unknown = array_diff( array_keys( $changes ), self::FIELDS );
		if ( ! empty( $unknown ) ) {
			return new WP_Error(
				'xfacets_search_analytics_unknown_state_field',
				__( 'The search analytics state contains an unsupported field.', 'xfacets' )
			);
		}

		$state                   = array_merge( $this->get(), $changes );
		$state['schema_version'] = self::SCHEMA_VERSION;
		$state                   = $this->canonicalize( $state );

		update_option( self::OPTION_NAME, $state, false );
		if ( $state !== $this->get() ) {
			return new WP_Error(
				'xfacets_search_analytics_state_not_persisted',
				__( 'The Search Analytics state could not be saved.', 'xfacets' )
			);
		}

		return $state;
	}

	private function canonicalize( array $state ): array {
		$defaults = self::defaults();
		$result   = array(
			'enabled'                => true === ( $state['enabled'] ?? false ),
			'schema_version'         => self::SCHEMA_VERSION,
			'enabled_at_gmt'         => $this->timestamp( $state['enabled_at_gmt'] ?? '' ),
			'notice_version'         => $this->notice_version( $state['notice_version'] ?? '' ),
			'disabled_at_gmt'        => $this->timestamp( $state['disabled_at_gmt'] ?? '' ),
			'retention_days'         => self::RETENTION_DAYS,
			'last_cleanup_at_gmt'    => $this->timestamp( $state['last_cleanup_at_gmt'] ?? '' ),
			'last_success_at_gmt'    => $this->timestamp( $state['last_success_at_gmt'] ?? '' ),
			'last_delete_at_gmt'     => $this->timestamp( $state['last_delete_at_gmt'] ?? '' ),
			'last_disconnect_at_gmt' => $this->timestamp( $state['last_disconnect_at_gmt'] ?? '' ),
			'last_error_code'        => $this->error_code( $state['last_error_code'] ?? '' ),
			'last_error_at_gmt'      => $this->timestamp( $state['last_error_at_gmt'] ?? '' ),
		);

		return array_replace( $defaults, $result );
	}

	private function timestamp( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value ) {
			return '';
		}

		$date = \DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i:s\Z', $value, new \DateTimeZone( 'UTC' ) );

		return false !== $date && $date->format( 'Y-m-d\TH:i:s\Z' ) === $value ? $value : '';
	}

	private function notice_version( $value ): string {
		return self::NOTICE_VERSION === $value ? self::NOTICE_VERSION : '';
	}

	private function error_code( $value ): string {
		$value = is_string( $value ) ? strtolower( $value ) : '';
		$value = preg_replace( '/[^a-z0-9_\-]/', '', $value );

		return substr( (string) $value, 0, 64 );
	}
}
