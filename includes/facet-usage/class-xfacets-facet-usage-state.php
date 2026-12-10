<?php
/**
 * Local activation state for Popular Facets (category facet usage).
 *
 * @package XFacets/FacetUsage
 */

defined( 'ABSPATH' ) || exit;

/**
 * The merchant's activation checkbox and sanitized lifecycle timestamps. Stores no visitor data,
 * session value or category.
 *
 * Collection is on only when the merchant enabled it under the current notice version **and**
 * the site still answers on the origin it was enabled for. A database copied to another address
 * (staging, a clone) therefore keeps the stored data but does not collect until someone enables
 * it there. Schema 1 was the retired managed feature; it never enables local collection.
 *
 * Separate from Search Analytics on purpose: its own option and disclosure. Enabling or
 * disabling one never changes the other.
 */
final class XFacets_Facet_Usage_State {

	const OPTION_NAME    = 'xfacets_facet_usage_state';
	const SCHEMA_VERSION = 2;
	// v2: collection starts with the merchant's switch and no longer waits for a consent signal;
	// an activation given under the v1 notice (consent required) is not carried over.
	const NOTICE_VERSION          = 'popular-facets-local-v2-2026-10-01';
	const DISCLOSURE_CONFIRMATION = 'enable_popular_facets_local_v2';

	const TIMESTAMP_FIELDS = array(
		'enabled_at_gmt',
		'disabled_at_gmt',
		'last_cleanup_at_gmt',
		'last_delete_at_gmt',
	);

	public static function defaults(): array {
		return array(
			'enabled'             => false,
			'schema_version'      => self::SCHEMA_VERSION,
			'notice_version'      => '',
			'origin'              => '',
			'enabled_at_gmt'      => '',
			'disabled_at_gmt'     => '',
			'last_cleanup_at_gmt' => '',
			'last_delete_at_gmt'  => '',
		);
	}

	/** A safe state without creating the option on ordinary reads. */
	public function get(): array {
		$stored = get_option( self::OPTION_NAME, null );
		if ( ! is_array( $stored ) || self::SCHEMA_VERSION !== (int) ( $stored['schema_version'] ?? 0 ) ) {
			return self::defaults();
		}

		return $this->canonicalize( array_merge( self::defaults(), $stored ) );
	}

	/** Enabled under the current notice, on the origin it was enabled for. Anything else is off. */
	public function is_enabled(): bool {
		$state = $this->get();

		return true === $state['enabled']
			&& self::NOTICE_VERSION === $state['notice_version']
			&& '' !== $state['origin']
			&& self::current_origin() === $state['origin'];
	}

	/** Enabled in the stored state, but for another site address: a copied database. */
	public function is_foreign_origin(): bool {
		$state = $this->get();

		return true === $state['enabled'] && '' !== $state['origin'] && self::current_origin() !== $state['origin'];
	}

	/**
	 * Scheme-less host and path of this site's home address, lower case. Read from the stored
	 * option, not `home_url()`: a multilingual plugin rewrites that per language (`/de/`), and
	 * every language of one site is the same site.
	 */
	public static function current_origin(): string {
		$parts = wp_parse_url( (string) get_option( 'home', '' ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';

		return strtolower( $parts['host'] . $port . rtrim( (string) ( $parts['path'] ?? '' ), '/' ) );
	}

	/** @return array|WP_Error */
	public function update( array $changes ) {
		if ( array() !== array_diff( array_keys( $changes ), array_keys( self::defaults() ) ) ) {
			return new WP_Error(
				'xfacets_facet_usage_unknown_state_field',
				__( 'The Popular Facets state contains an unsupported field.', 'xfacets' )
			);
		}

		$state = $this->canonicalize( array_merge( $this->get(), $changes ) );
		update_option( self::OPTION_NAME, $state, false );
		if ( $state !== $this->get() ) {
			return new WP_Error(
				'xfacets_facet_usage_state_not_persisted',
				__( 'The Popular Facets state could not be saved.', 'xfacets' )
			);
		}

		return $state;
	}

	private function canonicalize( array $state ): array {
		$origin = is_string( $state['origin'] ?? null ) ? strtolower( $state['origin'] ) : '';
		$result = array(
			'enabled'        => true === ( $state['enabled'] ?? false ),
			'schema_version' => self::SCHEMA_VERSION,
			'notice_version' => self::NOTICE_VERSION === ( $state['notice_version'] ?? '' ) ? self::NOTICE_VERSION : '',
			'origin'         => 1 === preg_match( '#^[a-z0-9.\-]+(:[0-9]{1,5})?(/[a-z0-9._~/\-]*)?$#D', $origin ) && 253 >= strlen( $origin ) ? $origin : '',
		);
		foreach ( self::TIMESTAMP_FIELDS as $field ) {
			$result[ $field ] = $this->timestamp( $state[ $field ] ?? '' );
		}

		return array_replace( self::defaults(), $result );
	}

	private function timestamp( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value ) {
			return '';
		}
		$date = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i:s\Z', $value, new DateTimeZone( 'UTC' ) );

		return false !== $date && $date->format( 'Y-m-d\TH:i:s\Z' ) === $value ? $value : '';
	}
}
