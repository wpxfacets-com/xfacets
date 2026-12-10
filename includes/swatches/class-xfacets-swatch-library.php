<?php
/**
 * Shared swatch library: schema, validation, exact mapping identity and bounds.
 *
 * @package XFacets/Swatches
 */

defined( 'ABSPATH' ) || exit;

/**
 * The site's color and image swatches and the facet values each one is mapped to.
 *
 * A library is a plain array, stored as one option by `XFacets_Swatch_Repository`:
 *
 *     { schema: 1, revision: int, next_id: int, swatches: [
 *         { id, name, type: 'color', color: '#rrggbb', mappings: [...] },
 *         { id, name, type: 'image', attachment_id: int, pending_url?: string, mappings: [...] } ] }
 *
 * A mapping names one concrete facet value: `{ source: 'product_attribute', field: <taxonomy>,
 * term_id: int }` or `{ source: 'meta_field', field: <meta key>, value: <exact string> }`. One
 * mapping identity belongs to at most one swatch. Mappings live inside their swatch, so deleting a
 * swatch deletes its mappings and nothing else: never a term, meta value, attachment or product.
 *
 * Identity is exact. Meta keys and values are compared byte for byte (`Red` and `red`, NFC and NFD
 * stay different values; the literal `0` is a value) and attribute values by term ID, never by
 * slug or name. The identity key is length-prefixed, so a delimiter inside a key or value can never
 * make two different mappings collide.
 *
 * An image swatch holds `attachment_id: 0` only when an import could not resolve its image on
 * this site. `pending_url` then keeps the exported URL as admin-only reference text and as the
 * unresolved image's merge identity; it is never fetched or sent to the storefront. An empty
 * `pending_url` means the exporting site had no image either: the image is missing.
 */
final class XFacets_Swatch_Library {

	const SCHEMA = 1;

	const SOURCE_ATTRIBUTE = 'product_attribute';
	const SOURCE_META      = 'meta_field';

	const TYPE_COLOR = 'color';
	const TYPE_IMAGE = 'image';

	const MAX_SWATCHES            = 200;
	const MAX_MAPPINGS_PER_SWATCH = 25;
	const MAX_MAPPINGS            = 1000;
	const MAX_NAME_CHARS          = 60;
	const MAX_NAME_BYTES          = 240;
	const MAX_META_KEY_CHARS      = 255;
	const MAX_META_KEY_BYTES      = 1020;
	const MAX_VALUE_BYTES         = 200;
	const MAX_PENDING_URL_BYTES   = 2048;
	const MAX_SWATCH_BYTES        = 40960;
	const MAX_LIBRARY_BYTES       = 262144;

	/** Image types a swatch may use. SVG is excluded: it is not a safe upload by default. */
	const IMAGE_MIME_TYPES = array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' );

	/**
	 * An empty library: what a site without the option has.
	 *
	 * @return array
	 */
	public static function empty_library() {
		return array(
			'schema'   => self::SCHEMA,
			'revision' => 0,
			'next_id'  => 1,
			'swatches' => array(),
		);
	}

	/**
	 * Validate a stored library. A corrupt option is an error, never silently repaired.
	 *
	 * @param mixed $stored Decoded option value.
	 * @return array|WP_Error
	 */
	public static function from_stored( $stored ) {
		if ( ! is_array( $stored ) || self::SCHEMA !== ( $stored['schema'] ?? null )
			|| ! is_int( $stored['revision'] ?? null ) || $stored['revision'] < 0
			|| ! is_int( $stored['next_id'] ?? null ) || $stored['next_id'] < 1
			|| ! is_array( $stored['swatches'] ?? null ) || ! array_is_list( $stored['swatches'] ) ) {
			return self::error( 'corrupt', __( 'The stored swatch library is not readable. Nothing was changed.', 'xfacets' ) );
		}

		$seen_ids = array();
		foreach ( $stored['swatches'] as $swatch ) {
			if ( ! self::is_stored_swatch( $swatch ) || isset( $seen_ids[ $swatch['id'] ] ) || $swatch['id'] >= $stored['next_id'] ) {
				return self::error( 'corrupt', __( 'The stored swatch library is not readable. Nothing was changed.', 'xfacets' ) );
			}
			$seen_ids[ $swatch['id'] ] = true;
		}

		return $stored;
	}

	/**
	 * Whether a stored swatch has the exact shape this class writes.
	 *
	 * @param mixed $swatch Stored swatch.
	 * @return bool
	 */
	private static function is_stored_swatch( $swatch ) {
		if ( ! is_array( $swatch ) || ! is_int( $swatch['id'] ?? null ) || $swatch['id'] < 1
			|| ! is_string( $swatch['name'] ?? null ) || ! is_array( $swatch['mappings'] ?? null ) ) {
			return false;
		}
		if ( self::TYPE_COLOR === ( $swatch['type'] ?? null ) ) {
			if ( ! is_string( $swatch['color'] ?? null ) || ! self::is_hex_color( $swatch['color'] ) ) {
				return false;
			}
		} elseif ( self::TYPE_IMAGE === ( $swatch['type'] ?? null ) ) {
			if ( ! is_int( $swatch['attachment_id'] ?? null ) || $swatch['attachment_id'] < 0 ) {
				return false;
			}
			if ( 0 === $swatch['attachment_id'] && ! is_string( $swatch['pending_url'] ?? null ) ) {
				return false;
			}
		} else {
			return false;
		}
		foreach ( $swatch['mappings'] as $mapping ) {
			if ( null === self::stored_mapping_identity( $mapping ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Collision-free identity of a mapping: length-prefixed so `(a|b, c)` and `(a, b|c)` differ.
	 *
	 * @param string $source Mapping source.
	 * @param string $field  Taxonomy or meta key.
	 * @param string $value  Term ID as a decimal string, or the exact meta value.
	 * @return string
	 */
	public static function identity( $source, $field, $value ) {
		return sprintf( '%s:%d:%s:%d:%s', $source, strlen( $field ), $field, strlen( $value ), $value );
	}

	/**
	 * Identity of a stored mapping, or null when its shape is not one this class writes.
	 *
	 * @param mixed $mapping Stored mapping.
	 * @return string|null
	 */
	public static function stored_mapping_identity( $mapping ) {
		if ( ! is_array( $mapping ) || ! is_string( $mapping['field'] ?? null ) || '' === $mapping['field'] ) {
			return null;
		}
		if ( self::SOURCE_ATTRIBUTE === ( $mapping['source'] ?? null ) && is_int( $mapping['term_id'] ?? null ) && $mapping['term_id'] > 0 ) {
			return self::identity( self::SOURCE_ATTRIBUTE, $mapping['field'], (string) $mapping['term_id'] );
		}
		if ( self::SOURCE_META === ( $mapping['source'] ?? null ) && is_string( $mapping['value'] ?? null ) && '' !== $mapping['value'] ) {
			return self::identity( self::SOURCE_META, $mapping['field'], $mapping['value'] );
		}

		return null;
	}

	/**
	 * What two swatches must share to be "the same visual" when an import meets an existing
	 * mapping. An unresolved image is identified by its exact pending URL, never by ID 0.
	 *
	 * @param array $swatch Normalized swatch.
	 * @return string
	 */
	public static function visual_identity( array $swatch ) {
		if ( self::TYPE_COLOR === $swatch['type'] ) {
			return 'color:' . $swatch['color'];
		}
		if ( 0 === $swatch['attachment_id'] ) {
			return '' === $swatch['pending_url'] ? 'image-missing' : 'image-pending:' . $swatch['pending_url'];
		}

		return 'image:' . $swatch['attachment_id'];
	}

	/**
	 * Validate and normalize one swatch posted by the editor. WordPress lookups confirm that a
	 * term belongs to a global attribute taxonomy, that a meta key is one the indexer would index,
	 * and that an attachment is an allowed image.
	 *
	 * @param mixed $input Decoded editor payload: name, type, color|attachment_id, mappings.
	 * @return array|WP_Error Normalized swatch without `id`.
	 */
	public static function normalize_swatch( $input ) {
		if ( ! is_array( $input ) ) {
			return self::error( 'invalid', __( 'The swatch could not be read.', 'xfacets' ) );
		}

		$name = self::normalize_name( $input['name'] ?? null );
		if ( is_wp_error( $name ) ) {
			return $name;
		}

		$type   = $input['type'] ?? null;
		$swatch = array(
			'name' => $name,
			'type' => $type,
		);
		if ( self::TYPE_COLOR === $type ) {
			$color = is_string( $input['color'] ?? null ) ? strtolower( $input['color'] ) : '';
			if ( ! self::is_hex_color( $color ) ) {
				return self::error( 'invalid_color', __( 'Enter a color as # followed by six hexadecimal digits, for example #222222.', 'xfacets' ) );
			}
			$swatch['color'] = $color;
		} elseif ( self::TYPE_IMAGE === $type ) {
			$attachment_id = self::positive_int( $input['attachment_id'] ?? null );
			if ( ! $attachment_id || ! self::is_allowed_image( $attachment_id ) ) {
				return self::error( 'invalid_image', __( 'Choose a JPEG, PNG, WebP or GIF image from the Media Library.', 'xfacets' ) );
			}
			$swatch['attachment_id'] = $attachment_id;
		} else {
			return self::error( 'invalid_type', __( 'A swatch is either a color or an image.', 'xfacets' ) );
		}

		$mappings = $input['mappings'] ?? array();
		if ( ! is_array( $mappings ) || ! array_is_list( $mappings ) ) {
			return self::error( 'invalid_mapping', __( 'The mapped values could not be read.', 'xfacets' ) );
		}
		if ( count( $mappings ) > self::MAX_MAPPINGS_PER_SWATCH ) {
			/* translators: %d: maximum number of mapped values. */
			return self::error( 'limit', sprintf( __( 'A swatch can map at most %d values.', 'xfacets' ), self::MAX_MAPPINGS_PER_SWATCH ) );
		}

		$swatch['mappings'] = array();
		$seen               = array();
		foreach ( $mappings as $mapping ) {
			$normalized = self::normalize_mapping( $mapping );
			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}
			$identity = self::stored_mapping_identity( $normalized );
			if ( isset( $seen[ $identity ] ) ) {
				return self::error(
					'duplicate',
					sprintf(
					/* translators: %s: a mapped value, such as "Product attribute · pa_color → 42". */
						__( 'The value %s is mapped twice in this swatch. Remove the duplicate mapping.', 'xfacets' ),
						self::describe_mapping( $normalized )
					)
				);
			}
			$seen[ $identity ]    = true;
			$swatch['mappings'][] = $normalized;
		}

		if ( strlen( serialize( $swatch ) ) > self::MAX_SWATCH_BYTES ) {
			/* translators: %d: maximum size in bytes. */
			return self::error( 'limit', sprintf( __( 'This swatch is larger than %d bytes. Map fewer or shorter values.', 'xfacets' ), self::MAX_SWATCH_BYTES ) );
		}

		return $swatch;
	}

	/**
	 * Validate one posted mapping.
	 *
	 * @param mixed $mapping Posted mapping.
	 * @return array|WP_Error
	 */
	public static function normalize_mapping( $mapping ) {
		if ( ! is_array( $mapping ) ) {
			return self::error( 'invalid_mapping', __( 'A mapped value could not be read.', 'xfacets' ) );
		}
		$source = $mapping['source'] ?? null;
		$field  = $mapping['field'] ?? null;

		if ( self::SOURCE_ATTRIBUTE === $source ) {
			if ( ! is_string( $field ) || ! self::is_attribute_taxonomy( $field ) ) {
				return self::error( 'invalid_attribute', __( 'Choose a global product attribute.', 'xfacets' ) );
			}
			$term_id = self::positive_int( $mapping['term_id'] ?? null );
			$term    = $term_id ? get_term( $term_id, $field ) : null;
			if ( ! $term instanceof WP_Term || $term->taxonomy !== $field ) {
				return self::error( 'invalid_term', __( 'Choose an existing value of that attribute.', 'xfacets' ) );
			}

			return array(
				'source'  => self::SOURCE_ATTRIBUTE,
				'field'   => $field,
				'term_id' => (int) $term->term_id,
			);
		}

		if ( self::SOURCE_META === $source ) {
			if ( ! is_string( $field ) || '' === $field || mb_strlen( $field, 'UTF-8' ) > self::MAX_META_KEY_CHARS
				|| strlen( $field ) > self::MAX_META_KEY_BYTES || ! mb_check_encoding( $field, 'UTF-8' ) ) {
				return self::error( 'invalid_meta_key', __( 'Enter the exact meta key.', 'xfacets' ) );
			}
			if ( ! self::is_indexable_meta_key( $field ) ) {
				return self::error( 'protected_meta_key', __( 'That meta key is protected or excluded from indexing, so it cannot be filtered or mapped.', 'xfacets' ) );
			}
			$value = $mapping['value'] ?? null;
			if ( ! self::is_mappable_meta_value( $value ) ) {
				/* translators: %d: maximum value size in bytes. */
				return self::error( 'invalid_meta_value', sprintf( __( 'Enter the exact stored value: plain text of 1 to %d bytes.', 'xfacets' ), self::MAX_VALUE_BYTES ) );
			}

			return array(
				'source' => self::SOURCE_META,
				'field'  => $field,
				'value'  => $value,
			);
		}

		return self::error( 'invalid_source', __( 'Map a product attribute or a meta field.', 'xfacets' ) );
	}

	/**
	 * Whether a value can be a meta mapping: an exact, non-empty, valid UTF-8 string of at most
	 * 200 bytes that is not a serialized array or object. Never trimmed or case-folded.
	 *
	 * @param mixed $value Candidate value.
	 * @return bool
	 */
	public static function is_mappable_meta_value( $value ) {
		return is_string( $value ) && '' !== $value && strlen( $value ) <= self::MAX_VALUE_BYTES
			&& mb_check_encoding( $value, 'UTF-8' ) && ! is_serialized( $value );
	}

	/**
	 * Add a new swatch (`$id` 0) or replace an existing one, then check conflicts and bounds.
	 * The library passed in is the freshly read stored one; IDs are allocated from it.
	 *
	 * @param array $library Current library.
	 * @param array $swatch  Normalized swatch without `id`.
	 * @param int   $id      Existing swatch ID, or 0 to create.
	 * @return array|WP_Error The next library.
	 */
	public static function with_swatch( array $library, array $swatch, $id = 0 ) {
		$index = null;
		if ( $id ) {
			$index = self::index_of( $library, $id );
			if ( null === $index ) {
				return self::error( 'not_found', __( 'That swatch no longer exists. The latest list is shown.', 'xfacets' ) );
			}
		}

		$conflict = self::find_conflict( $library, $swatch['mappings'], $id );
		if ( is_wp_error( $conflict ) ) {
			return $conflict;
		}

		if ( null === $index ) {
			$swatch                = array( 'id' => $library['next_id'] ) + $swatch;
			$library['swatches'][] = $swatch;
			++$library['next_id'];
		} else {
			$library['swatches'][ $index ] = array( 'id' => (int) $id ) + $swatch;
		}

		$bounds = self::check_bounds( $library );

		return is_wp_error( $bounds ) ? $bounds : $library;
	}

	/**
	 * Remove a swatch and, with it, its mappings.
	 *
	 * @param array $library Current library.
	 * @param int   $id      Swatch ID.
	 * @return array|WP_Error
	 */
	public static function without_swatch( array $library, $id ) {
		$index = self::index_of( $library, $id );
		if ( null === $index ) {
			return self::error( 'not_found', __( 'That swatch no longer exists. The latest list is shown.', 'xfacets' ) );
		}
		array_splice( $library['swatches'], $index, 1 );

		return $library;
	}

	/**
	 * The first mapping already owned by another swatch, as an error naming both.
	 *
	 * @param array $library  Current library.
	 * @param array $mappings Normalized mappings of the swatch being saved.
	 * @param int   $id       ID of that swatch, whose own mappings do not conflict.
	 * @return true|WP_Error
	 */
	public static function find_conflict( array $library, array $mappings, $id = 0 ) {
		$owners = self::mapping_owners( $library, $id );
		foreach ( $mappings as $mapping ) {
			$identity = self::stored_mapping_identity( $mapping );
			if ( isset( $owners[ $identity ] ) ) {
				return self::error(
					'conflict',
					sprintf(
					/* translators: 1: a mapped value, 2: swatch name. */
						__( '%1$s already uses the swatch “%2$s”. A value can use only one swatch.', 'xfacets' ),
						self::describe_mapping( $mapping ),
						$owners[ $identity ]['name']
					)
				);
			}
		}

		return true;
	}

	/**
	 * Mapping identity => owning swatch, optionally ignoring one swatch.
	 *
	 * @param array $library Library.
	 * @param int   $except  Swatch ID to ignore.
	 * @return array<string, array>
	 */
	public static function mapping_owners( array $library, $except = 0 ) {
		$owners = array();
		foreach ( $library['swatches'] as $swatch ) {
			if ( $except && $swatch['id'] === (int) $except ) {
				continue;
			}
			foreach ( $swatch['mappings'] as $mapping ) {
				$owners[ self::stored_mapping_identity( $mapping ) ] = $swatch;
			}
		}

		return $owners;
	}

	/**
	 * Enforce the entry counts and the serialized byte budget on a whole library.
	 *
	 * @param array $library Candidate library.
	 * @return true|WP_Error
	 */
	public static function check_bounds( array $library ) {
		if ( count( $library['swatches'] ) > self::MAX_SWATCHES ) {
			/* translators: %d: maximum number of swatches. */
			return self::error( 'limit', sprintf( __( 'The library can hold at most %d swatches.', 'xfacets' ), self::MAX_SWATCHES ) );
		}
		$mappings = 0;
		foreach ( $library['swatches'] as $swatch ) {
			$mappings += count( $swatch['mappings'] );
		}
		if ( $mappings > self::MAX_MAPPINGS ) {
			/* translators: %d: maximum number of mapped values. */
			return self::error( 'limit', sprintf( __( 'The library can map at most %d values.', 'xfacets' ), self::MAX_MAPPINGS ) );
		}
		$bytes = self::serialized_bytes( $library );
		if ( $bytes > self::MAX_LIBRARY_BYTES ) {
			return self::error(
				'limit',
				sprintf(
				/* translators: 1: library size in bytes, 2: maximum size in bytes. */
					__( 'The swatch library would use %1$d bytes; the limit is %2$d. Nothing was saved.', 'xfacets' ),
					$bytes,
					self::MAX_LIBRARY_BYTES
				)
			);
		}

		return true;
	}

	/**
	 * Bytes the library takes in the options table, measured on the exact stored encoding.
	 *
	 * @param array $library Library.
	 * @return int
	 */
	public static function serialized_bytes( array $library ) {
		return strlen( maybe_serialize( $library ) );
	}

	/**
	 * Human-readable mapping for messages: "Product attribute · pa_color → 42".
	 *
	 * @param array $mapping Normalized mapping.
	 * @return string
	 */
	public static function describe_mapping( array $mapping ) {
		if ( self::SOURCE_ATTRIBUTE === $mapping['source'] ) {
			$term  = get_term( $mapping['term_id'], $mapping['field'] );
			$value = $term instanceof WP_Term ? $term->name . ' (' . $term->slug . ')' : '#' . $mapping['term_id'];

			return sprintf( '%s · %s → %s', __( 'Product attribute', 'xfacets' ), $mapping['field'], $value );
		}

		return sprintf( '%s · %s → %s', __( 'Meta field', 'xfacets' ), $mapping['field'], $mapping['value'] );
	}

	/**
	 * Whether a string is `#` plus six lower-case hexadecimal digits.
	 *
	 * @param string $color Color.
	 * @return bool
	 */
	public static function is_hex_color( $color ) {
		return is_string( $color ) && 1 === preg_match( '/^#[0-9a-f]{6}$/D', $color );
	}

	/**
	 * Whether an attachment exists and is an image of an allowed type.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function is_allowed_image( $attachment_id ) {
		$post = get_post( $attachment_id );

		return $post instanceof WP_Post && 'attachment' === $post->post_type && wp_attachment_is_image( $attachment_id )
			&& in_array( get_post_mime_type( $attachment_id ), self::IMAGE_MIME_TYPES, true );
	}

	/**
	 * Whether a taxonomy is a registered global WooCommerce product attribute.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	public static function is_attribute_taxonomy( $taxonomy ) {
		if ( ! function_exists( 'wc_get_attribute_taxonomies' ) || ! taxonomy_exists( $taxonomy ) ) {
			return false;
		}
		foreach ( wc_get_attribute_taxonomies() as $attribute ) {
			if ( wc_attribute_taxonomy_name( $attribute->attribute_name ) === $taxonomy ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the indexer indexes a meta key, through the indexer's own rule.
	 *
	 * @param string $meta_key Meta key.
	 * @return bool
	 */
	public static function is_indexable_meta_key( $meta_key ) {
		return ( new \XFacets\Indexables\XFacets_Product_Indexable() )->is_indexable_meta_key( $meta_key );
	}

	/**
	 * Position of a swatch in the library.
	 *
	 * @param array $library Library.
	 * @param int   $id      Swatch ID.
	 * @return int|null
	 */
	public static function index_of( array $library, $id ) {
		foreach ( $library['swatches'] as $index => $swatch ) {
			if ( $swatch['id'] === (int) $id ) {
				return $index;
			}
		}

		return null;
	}

	/**
	 * Normalize a swatch name: plain text of 1–60 characters and at most 240 bytes.
	 *
	 * @param mixed $name Posted name.
	 * @return string|WP_Error
	 */
	private static function normalize_name( $name ) {
		$name = is_string( $name ) ? sanitize_text_field( $name ) : '';
		if ( '' === $name || mb_strlen( $name, 'UTF-8' ) > self::MAX_NAME_CHARS || strlen( $name ) > self::MAX_NAME_BYTES ) {
			/* translators: %d: maximum number of characters. */
			return self::error( 'invalid_name', sprintf( __( 'Enter a swatch name of 1 to %d characters.', 'xfacets' ), self::MAX_NAME_CHARS ) );
		}

		return $name;
	}

	/**
	 * A positive integer from an int or a canonical decimal string, else 0.
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	public static function positive_int( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', $value ) ) {
			return (int) $value;
		}

		return 0;
	}

	/**
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @return WP_Error
	 */
	private static function error( $code, $message ) {
		return new WP_Error( 'xfacets_swatches_' . $code, $message );
	}
}
