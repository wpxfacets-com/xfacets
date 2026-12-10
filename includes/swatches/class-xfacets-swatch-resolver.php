<?php
/**
 * Storefront swatch decoration.
 *
 * @package XFacets/Swatches
 */

use XFacets\Models\Facets\XFacets_Facet;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a `swatch` to the value rows of opted-in facets whose exact value is mapped.
 *
 * Runs once per facet query, after every facet built its rows from the response
 * (`XFacets_Page_Facets::set_facets_data_from_server_query()`). That one place feeds the first
 * paint and every REST refinement, on Elasticsearch and on the WordPress fallback alike, so
 * swatches need no index field, gateway change or reindex.
 *
 * Matching is exact. A product-attribute row matches by the term ID that produced its label
 * (`XFacets_Facet::$value_term_ids`), never by slug or name; a meta row matches its exact value.
 * The facet's own source and field are part of the identity, so a mapping never applies to a
 * similar value of another attribute or meta key.
 *
 * A row only ever gains `swatch` — `{type: 'color', color}` or `{type: 'image', src, width,
 * height}`. Labels, counts, order and selections are untouched. Anything that cannot be resolved
 * (no mapping, a deleted or invalid image, an image still awaiting selection after an import)
 * leaves the row as it was.
 *
 * Work per request: one option read, no term query, and one cache prime for the images used.
 */
final class XFacets_Swatch_Resolver {

	/** @var array<int, array|false> Image payloads per attachment ID for this request. */
	private static $images = array();

	/** @var array{0: int, 1: array<string, array>}|null Mapping lookup and the revision it was built for. */
	private static $lookup = null;

	/**
	 * Decorate the value rows of every opted-in facet.
	 *
	 * @param XFacets_Facet[] $facets Facets after `set_facet_items()`.
	 * @return void
	 */
	public static function decorate( $facets ) {
		try {
			$matches = self::matches( $facets );
			if ( ! $matches ) {
				return;
			}

			$attachment_ids = array();
			foreach ( $matches as $match ) {
				$swatch = $match[2];
				if ( XFacets_Swatch_Library::TYPE_IMAGE === $swatch['type'] && $swatch['attachment_id'] > 0 && ! array_key_exists( $swatch['attachment_id'], self::$images ) ) {
					$attachment_ids[ $swatch['attachment_id'] ] = $swatch['attachment_id'];
				}
			}
			if ( $attachment_ids ) {
				_prime_post_caches( array_values( $attachment_ids ), false, true );
			}

			$payloads = array();
			foreach ( $matches as $key => $match ) {
				$payloads[ $key ] = self::payload( $match[2] );
			}
		} catch ( \Throwable $error ) {
			// A presentation helper must never break the product listing.
			return;
		}

		foreach ( $matches as $key => $match ) {
			if ( $payloads[ $key ] ) {
				$match[0]->values[ $match[1] ]['swatch'] = $payloads[ $key ];
			}
		}
	}

	/**
	 * Forget per-request state, for tests.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$images = array();
		self::$lookup = null;
	}

	/**
	 * Every (facet, row index, swatch) whose row identity has a mapping.
	 *
	 * @param XFacets_Facet[] $facets Facets.
	 * @return array<int, array{0: XFacets_Facet, 1: int|string, 2: array}>
	 */
	private static function matches( $facets ) {
		$enabled = array();
		foreach ( (array) $facets as $facet ) {
			if ( $facet instanceof XFacets_Facet && $facet->is_swatches_enabled() && ! empty( $facet->values ) ) {
				$enabled[] = $facet;
			}
		}
		if ( ! $enabled ) {
			return array();
		}

		$lookup = self::lookup();
		if ( ! $lookup ) {
			return array();
		}

		$matches = array();
		foreach ( $enabled as $facet ) {
			$source = $facet->get_source();
			$field  = $facet->get_source_value();
			if ( ! is_string( $field ) || '' === $field ) {
				continue;
			}
			foreach ( $facet->values as $index => $row ) {
				if ( ! is_array( $row ) || ! isset( $row['slug'] ) ) {
					continue;
				}
				if ( XFacets_Swatch_Library::SOURCE_ATTRIBUTE === $source ) {
					$term_id = $facet->value_term_ids[ (string) $row['slug'] ] ?? 0;
					if ( ! $term_id ) {
						continue;
					}
					$identity = XFacets_Swatch_Library::identity( XFacets_Swatch_Library::SOURCE_ATTRIBUTE, $field, (string) $term_id );
				} else {
					// Bucket keys that look like integers arrive as PHP ints; the cast restores
					// the exact string, so the literal `0` matches a `0` mapping.
					$identity = XFacets_Swatch_Library::identity( XFacets_Swatch_Library::SOURCE_META, $field, (string) $row['slug'] );
				}
				if ( isset( $lookup[ $identity ] ) ) {
					$matches[] = array( $facet, $index, $lookup[ $identity ] );
				}
			}
		}

		return $matches;
	}

	/**
	 * Mapping identity => swatch for the current library, built once per revision.
	 *
	 * @return array<string, array>
	 */
	private static function lookup() {
		$library = XFacets_Swatch_Repository::get();
		if ( null === self::$lookup || self::$lookup[0] !== $library['revision'] ) {
			self::$lookup = array( $library['revision'], XFacets_Swatch_Library::mapping_owners( $library ) );
		}

		return self::$lookup[1];
	}

	/**
	 * The storefront payload of a swatch, or false when it has nothing valid to show.
	 *
	 * @param array $swatch Stored swatch.
	 * @return array|false
	 */
	private static function payload( array $swatch ) {
		if ( XFacets_Swatch_Library::TYPE_COLOR === $swatch['type'] ) {
			return XFacets_Swatch_Library::is_hex_color( $swatch['color'] ) ? array(
				'type'  => 'color',
				'color' => $swatch['color'],
			) : false;
		}

		$attachment_id = $swatch['attachment_id'];
		if ( $attachment_id < 1 ) {
			// Awaiting a local image after an import: the pending URL stays in the admin.
			return false;
		}
		if ( ! array_key_exists( $attachment_id, self::$images ) ) {
			self::$images[ $attachment_id ] = self::image_payload( $attachment_id );
		}

		return self::$images[ $attachment_id ];
	}

	/**
	 * @param int $attachment_id Attachment ID.
	 * @return array|false
	 */
	private static function image_payload( $attachment_id ) {
		if ( ! XFacets_Swatch_Library::is_allowed_image( $attachment_id ) ) {
			return false;
		}
		$image = wp_get_attachment_image_src( $attachment_id, 'thumbnail' );
		if ( ! is_array( $image ) || empty( $image[0] ) ) {
			return false;
		}
		$src = esc_url_raw( $image[0], array( 'http', 'https' ) );
		if ( '' === $src ) {
			return false;
		}

		return array(
			'type'   => 'image',
			'src'    => $src,
			'width'  => (int) ( $image[1] ?? 0 ),
			'height' => (int) ( $image[2] ?? 0 ),
		);
	}
}
