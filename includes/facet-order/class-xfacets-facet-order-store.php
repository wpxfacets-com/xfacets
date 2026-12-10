<?php
/**
 * Per-category facet order overrides.
 *
 * @package XFacets/FacetOrder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the manual facet order of one (category term, filter form) scope.
 *
 * Storage is term meta `_xfacets_facet_order_v1` on the language-specific `product_cat` term: a
 * map from form ID to `{schema, mode, order, pins, version, updated_at}`. It is deleted with the
 * term, an entry of a deleted form is simply never read, and the shared form's own `_order` is
 * never written. `mode` is `manual` (apply the stored order) or `configured` (the explicit
 * restore marker, which also blocks later automation).
 *
 * Writes are conditional: the caller names the version it read, the write compares the whole
 * stored value (`update_term_meta()` with its previous value), and a lost race is a conflict,
 * never a silent overwrite. Repeating a write that already landed succeeds without a change.
 */
final class XFacets_Facet_Order_Store {

	const META_KEY   = '_xfacets_facet_order_v1';
	const SCHEMA     = 1;
	const MODES      = array( 'manual', 'configured' );
	const MAX_FACETS = 100;

	/** The valid entry of one scope, or null when there is none or it does not validate. */
	public function get( int $term_id, int $form_id ): ?array {
		$map = $this->read( $term_id );

		return self::valid_entry( $map[ (string) $form_id ] ?? null );
	}

	/**
	 * Every valid entry on a term, keyed by form ID. Invalid entries are skipped, not repaired.
	 *
	 * @return array<int, array>
	 */
	public function entries( int $term_id ): array {
		$entries = array();
		foreach ( $this->read( $term_id ) as $form_id => $entry ) {
			$valid = self::valid_entry( $entry );
			if ( null !== $valid && 1 === preg_match( '/^[1-9][0-9]*$/D', (string) $form_id ) ) {
				$entries[ (int) $form_id ] = $valid;
			}
		}
		ksort( $entries );

		return $entries;
	}

	/**
	 * Write one scope's entry if the stored version is still `$expected_version` (0: none).
	 *
	 * @param array $target `mode`, `order` and `pins`; version and timestamp are set here.
	 * @return array|WP_Error The stored entry, or `xfacets_facet_order_conflict`.
	 */
	public function put( int $term_id, int $form_id, array $target, int $expected_version, int $now ) {
		$raw     = get_term_meta( $term_id, self::META_KEY, true );
		$map     = is_array( $raw ) ? $raw : array();
		$current = self::valid_entry( $map[ (string) $form_id ] ?? null );
		$version = null === $current ? 0 : $current['version'];

		if ( null !== $current && self::same_target( $current, $target ) ) {
			return $current;
		}
		if ( $version !== $expected_version ) {
			return self::conflict();
		}

		$entry = self::valid_entry(
			array(
				'schema'     => self::SCHEMA,
				'mode'       => $target['mode'],
				'order'      => array_values( $target['order'] ),
				'pins'       => $target['pins'],
				'version'    => $version + 1,
				'updated_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			)
		);
		if ( null === $entry ) {
			return new WP_Error( 'xfacets_facet_order_invalid', __( 'The facet order is invalid.', 'xfacets' ) );
		}
		$map[ (string) $form_id ] = $entry;

		$written = '' === $raw || false === $raw
			? add_term_meta( $term_id, self::META_KEY, $map, true )
			: update_term_meta( $term_id, self::META_KEY, $map, $raw );
		if ( false === $written || is_wp_error( $written ) ) {
			return self::conflict();
		}
		wp_cache_delete( $term_id, 'term_meta' );
		if ( $this->get( $term_id, $form_id ) !== $entry ) {
			return self::conflict();
		}

		return $entry;
	}

	/**
	 * A stored entry in canonical form, or null. Pins are keyed by facet ID with 1-based
	 * positions; the manual order lists distinct facet IDs.
	 */
	public static function valid_entry( $entry ): ?array {
		if ( ! is_array( $entry )
			|| self::SCHEMA !== ( $entry['schema'] ?? null )
			|| ! in_array( $entry['mode'] ?? null, self::MODES, true )
			|| ! is_array( $entry['order'] ?? null ) || ! array_is_list( $entry['order'] )
			|| self::MAX_FACETS < count( $entry['order'] )
			|| ! is_array( $entry['pins'] ?? null ) || self::MAX_FACETS < count( $entry['pins'] )
			|| ! is_int( $entry['version'] ?? null ) || 1 > $entry['version']
			|| ! is_string( $entry['updated_at'] ?? null ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $entry['updated_at'] )
		) {
			return null;
		}
		foreach ( $entry['order'] as $id ) {
			if ( ! is_int( $id ) || 1 > $id ) {
				return null;
			}
		}
		if ( count( array_unique( $entry['order'] ) ) !== count( $entry['order'] ) ) {
			return null;
		}
		$pins = array();
		foreach ( $entry['pins'] as $id => $position ) {
			if ( 1 !== preg_match( '/^[1-9][0-9]*$/D', (string) $id ) || ! is_int( $position ) || 1 > $position || self::MAX_FACETS < $position ) {
				return null;
			}
			$pins[ (int) $id ] = $position;
		}
		ksort( $pins );
		if ( 'configured' === $entry['mode'] && ( array() !== $entry['order'] || array() !== $pins ) ) {
			return null;
		}

		return array(
			'schema'     => self::SCHEMA,
			'mode'       => $entry['mode'],
			'order'      => $entry['order'],
			'pins'       => $pins,
			'version'    => $entry['version'],
			'updated_at' => $entry['updated_at'],
		);
	}

	private function read( int $term_id ): array {
		$raw = get_term_meta( $term_id, self::META_KEY, true );

		return is_array( $raw ) ? $raw : array();
	}

	private static function same_target( array $entry, array $target ): bool {
		$pins = $target['pins'];
		ksort( $pins );

		return $entry['mode'] === $target['mode'] && $entry['order'] === array_values( $target['order'] ) && $entry['pins'] === $pins;
	}

	private static function conflict(): WP_Error {
		return new WP_Error( 'xfacets_facet_order_conflict', __( 'The facet order was changed elsewhere. Reload and try again.', 'xfacets' ) );
	}
}
