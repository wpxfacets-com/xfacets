<?php
/**
 * Swatch library export and additive import.
 *
 * @package XFacets/Swatches
 */

defined( 'ABSPATH' ) || exit;

/**
 * Moves the shared swatch library through the filter form export file.
 *
 * Export writes portable identities only: a term by taxonomy and slug (its ID is informational),
 * an image by its full-size URL (its ID is informational), a meta value as its exact string. An
 * image swatch whose attachment is gone, or that never had a local image, is exported as
 * `{ missing: true }`: the swatch and its mappings travel, no URL is invented.
 *
 * Import is additive and scoped. It never deletes or replaces existing swatches or mappings:
 *
 * - every file value is validated before anything is written, and a malformed file changes
 *   nothing;
 * - terms are resolved on this site by taxonomy and exact slug; several candidates are refused
 *   unless the file's language picks exactly one; a missing term is reported;
 * - an image is used only when its URL is under this site's uploads URL and names exactly one
 *   local image attachment whose own URL and file match. The resolved local ID is stored; the
 *   exported ID is never used. Anything else is kept as a swatch awaiting an image, with the URL
 *   as admin-only reference text. Nothing is downloaded;
 * - a mapping that already exists with the same visual is left alone, and one that exists with a
 *   different visual refuses the whole import. An image counts as "missing" both in the file and
 *   here when its attachment no longer exists, so replaying an export on the same site never
 *   clashes with the swatch it came from;
 * - library entries are kept even without values: an entry the file maps to nothing, or whose
 *   values could not be resolved here, is added once and recognised again by its name and visual,
 *   so a repeated import adds nothing. New values for such an entry join it. Unresolved values are
 *   reported, never pretended restored.
 */
final class XFacets_Swatch_Import {

	const SCHEMA = 1;

	/**
	 * The portable library for an export file.
	 *
	 * @param array $library Stored library.
	 * @return array
	 */
	public static function export_library( array $library ) {
		$term_ids = array();
		foreach ( $library['swatches'] as $swatch ) {
			foreach ( $swatch['mappings'] as $mapping ) {
				if ( XFacets_Swatch_Library::SOURCE_ATTRIBUTE === $mapping['source'] ) {
					$term_ids[] = $mapping['term_id'];
				}
			}
		}
		$terms = self::terms_by_id( $term_ids );

		$swatches = array();
		foreach ( $library['swatches'] as $swatch ) {
			$item = array(
				'name' => $swatch['name'],
				'type' => $swatch['type'],
			);
			if ( XFacets_Swatch_Library::TYPE_COLOR === $swatch['type'] ) {
				$item['color'] = $swatch['color'];
			} else {
				$item['image'] = self::export_image( $swatch );
			}
			$item['mappings'] = array();
			foreach ( $swatch['mappings'] as $mapping ) {
				if ( XFacets_Swatch_Library::SOURCE_META === $mapping['source'] ) {
					$item['mappings'][] = $mapping;
					continue;
				}
				$term = $terms[ $mapping['term_id'] ] ?? null;
				if ( ! $term instanceof WP_Term || $term->taxonomy !== $mapping['field'] ) {
					// A deleted term has no portable identity left.
					continue;
				}
				$item['mappings'][] = array(
					'source'  => XFacets_Swatch_Library::SOURCE_ATTRIBUTE,
					'field'   => $mapping['field'],
					'slug'    => $term->slug,
					'lang'    => function_exists( 'pll_get_term_language' ) ? (string) pll_get_term_language( $term->term_id ) : '',
					'term_id' => (int) $term->term_id,
				);
			}
			$swatches[] = $item;
		}

		return array(
			'schema'   => self::SCHEMA,
			'swatches' => $swatches,
		);
	}

	/**
	 * Validate the shape of an imported library. No WordPress lookup and no write happen here, so
	 * a malformed file is refused before the import touches anything.
	 *
	 * @param mixed $data `swatch_library` from the file.
	 * @return array|WP_Error Parsed swatches.
	 */
	public static function parse( $data ) {
		$invalid = new WP_Error( 'xfacets_swatches_import_invalid', __( 'The swatch library in that file is not valid. Nothing was changed.', 'xfacets' ) );
		if ( ! is_array( $data ) || self::SCHEMA !== ( $data['schema'] ?? null ) || ! is_array( $data['swatches'] ?? null ) || ! array_is_list( $data['swatches'] ) ) {
			return $invalid;
		}
		if ( count( $data['swatches'] ) > XFacets_Swatch_Library::MAX_SWATCHES ) {
			return $invalid;
		}

		$parsed = array();
		foreach ( $data['swatches'] as $swatch ) {
			if ( ! is_array( $swatch ) || ! is_string( $swatch['name'] ?? null ) || ! is_array( $swatch['mappings'] ?? null )
				|| ! array_is_list( $swatch['mappings'] ) || count( $swatch['mappings'] ) > XFacets_Swatch_Library::MAX_MAPPINGS_PER_SWATCH ) {
				return $invalid;
			}
			$name = sanitize_text_field( $swatch['name'] );
			if ( '' === $name || mb_strlen( $name, 'UTF-8' ) > XFacets_Swatch_Library::MAX_NAME_CHARS || strlen( $name ) > XFacets_Swatch_Library::MAX_NAME_BYTES ) {
				return $invalid;
			}
			$item = array(
				'name' => $name,
				'type' => $swatch['type'] ?? null,
			);
			if ( XFacets_Swatch_Library::TYPE_COLOR === $item['type'] ) {
				$color = is_string( $swatch['color'] ?? null ) ? strtolower( $swatch['color'] ) : '';
				if ( ! XFacets_Swatch_Library::is_hex_color( $color ) ) {
					return $invalid;
				}
				$item['color'] = $color;
			} elseif ( XFacets_Swatch_Library::TYPE_IMAGE === $item['type'] ) {
				$image = $swatch['image'] ?? null;
				if ( ! is_array( $image ) ) {
					return $invalid;
				}
				if ( true === ( $image['missing'] ?? null ) ) {
					// The exporting site had no image for it: only the state travels.
					if ( array_key_exists( 'url', $image ) ) {
						return $invalid;
					}
					$item['url'] = '';
				} else {
					$url = self::normalize_url( $image['url'] ?? null );
					if ( null === $url ) {
						return $invalid;
					}
					$item['url'] = $url;
				}
				$item['mime']     = is_string( $image['mime'] ?? null ) ? $image['mime'] : '';
				$item['filesize'] = is_int( $image['filesize'] ?? null ) && $image['filesize'] > 0 ? $image['filesize'] : 0;
			} else {
				return $invalid;
			}

			$item['mappings'] = array();
			foreach ( $swatch['mappings'] as $mapping ) {
				$parsed_mapping = self::parse_mapping( $mapping );
				if ( null === $parsed_mapping ) {
					return $invalid;
				}
				$item['mappings'][] = $parsed_mapping;
			}
			$parsed[] = $item;
		}

		return $parsed;
	}

	/**
	 * Resolve parsed swatches against this site: term identities, meta key eligibility and images.
	 * Read-only; the result feeds `merge()`.
	 *
	 * @param array $parsed Result of `parse()`.
	 * @param array $report Counts, updated in place.
	 * @return array Swatches in the stored shape (without `id`).
	 */
	public static function resolve( array $parsed, array &$report ) {
		$report   = array_merge( self::empty_report(), $report );
		$images   = array();
		$resolved = array();
		foreach ( $parsed as $item ) {
			$swatch = array(
				'name' => $item['name'],
				'type' => $item['type'],
			);
			if ( XFacets_Swatch_Library::TYPE_COLOR === $item['type'] ) {
				$swatch['color'] = $item['color'];
			} elseif ( '' === $item['url'] ) {
					// Missing on the exporting site: awaiting an image here too.
					$swatch['attachment_id'] = 0;
					$swatch['pending_url']   = '';
			} else {
				if ( ! array_key_exists( $item['url'], $images ) ) {
					$images[ $item['url'] ] = self::resolve_image( $item['url'], $item['mime'], $item['filesize'] );
				}
				$swatch['attachment_id'] = $images[ $item['url'] ];
				if ( 0 === $swatch['attachment_id'] ) {
					$swatch['pending_url'] = $item['url'];
				}
			}

			$swatch['mappings'] = array();
			foreach ( $item['mappings'] as $mapping ) {
				if ( XFacets_Swatch_Library::SOURCE_META === $mapping['source'] ) {
					if ( ! XFacets_Swatch_Library::is_indexable_meta_key( $mapping['field'] ) ) {
						++$report['meta_keys_not_indexed'];
						continue;
					}
					$swatch['mappings'][] = $mapping;
					continue;
				}
				$term_id = self::resolve_term( $mapping['field'], $mapping['slug'], $mapping['lang'] );
				if ( is_wp_error( $term_id ) ) {
					++$report[ 'xfacets_swatches_ambiguous_term' === $term_id->get_error_code() ? 'ambiguous_terms' : 'unresolved_terms' ];
					continue;
				}
				$swatch['mappings'][] = array(
					'source'  => XFacets_Swatch_Library::SOURCE_ATTRIBUTE,
					'field'   => $mapping['field'],
					'term_id' => $term_id,
				);
			}
			// How many values the file gave this entry, to tell an intentionally empty entry from one
			// whose values could not be resolved here. Removed before anything is stored.
			$swatch['file_mappings'] = count( $item['mappings'] );
			$resolved[]              = $swatch;
		}

		return $resolved;
	}

	/**
	 * Add resolved swatches to the current library without touching what is already there.
	 * Pure: called inside `XFacets_Swatch_Repository::compare_and_write()`.
	 *
	 * @param array $library  Current library.
	 * @param array $resolved Result of `resolve()`.
	 * @param array $report   Counts, updated in place.
	 * @return array|WP_Error The next library, or a conflict listing every clash.
	 */
	public static function merge( array $library, array $resolved, array &$report ) {
		$report    = array_merge( self::empty_report(), $report );
		$images    = array();
		$owners    = array();
		$entries   = array();
		$conflicts = array();
		foreach ( $library['swatches'] as $index => $existing ) {
			$visual = self::effective_visual( $existing, $images );
			foreach ( $existing['mappings'] as $mapping ) {
				$owners[ XFacets_Swatch_Library::stored_mapping_identity( $mapping ) ] = array( $existing['name'], $visual );
			}
			$key = $existing['name'] . "\0" . $visual;
			if ( ! isset( $entries[ $key ] ) ) {
				$entries[ $key ] = array( 'existing', $index );
			}
		}

		// Planned changes: values for existing entries, and new entries in file order.
		$extend    = array();
		$additions = array();
		foreach ( $resolved as $swatch ) {
			$visual  = self::effective_visual( $swatch, $images );
			$new     = array();
			$present = 0;
			foreach ( $swatch['mappings'] as $mapping ) {
				$identity = XFacets_Swatch_Library::stored_mapping_identity( $mapping );
				$owner    = $owners[ $identity ] ?? null;
				if ( null === $owner ) {
					$new[]               = $mapping;
					$owners[ $identity ] = array( $swatch['name'], $visual );
					continue;
				}
				if ( $owner[1] === $visual ) {
					// Already there with this visual, or repeated in the file: nothing to add.
					++$present;
					++$report['already_present'];
					continue;
				}
				$conflicts[] = sprintf(
					/* translators: 1: a mapped value, 2: existing swatch name, 3: imported swatch name. */
					__( '%1$s uses “%2$s” here but “%3$s” in the file.', 'xfacets' ),
					XFacets_Swatch_Library::describe_mapping( $mapping ),
					$owner[0],
					$swatch['name']
				);
			}

			$key    = $swatch['name'] . "\0" . $visual;
			$target = $entries[ $key ] ?? null;
			if ( null === $target && ! $new && $present ) {
				// Every value of this entry already uses an equal swatch: it is represented.
				++$report['swatches_unchanged'];
				continue;
			}
			if ( null === $target ) {
				$entry = $swatch;
				unset( $entry['file_mappings'] );
				$entry['mappings'] = array();
				$additions[]       = $entry;
				$target            = array( 'added', count( $additions ) - 1 );
				$entries[ $key ]   = $target;
				if ( ! $new ) {
					++$report[ 0 === $swatch['file_mappings'] ? 'unmapped_entries' : 'entries_without_resolved_values' ];
				}
			} elseif ( ! $new ) {
				++$report['swatches_unchanged'];
				continue;
			}
			if ( 'existing' === $target[0] ) {
				$extend[ $target[1] ] = array_merge( $extend[ $target[1] ] ?? array(), $new );
			} else {
				$additions[ $target[1] ]['mappings'] = array_merge( $additions[ $target[1] ]['mappings'], $new );
			}
		}

		if ( $conflicts ) {
			return new WP_Error(
				'xfacets_swatches_import_conflict',
				__( 'The file maps values that already use a different swatch. Nothing was changed.', 'xfacets' ) . ' ' . implode( ' ', $conflicts )
			);
		}

		foreach ( $extend as $index => $mappings ) {
			$library['swatches'][ $index ]['mappings'] = array_merge( $library['swatches'][ $index ]['mappings'], $mappings );
			if ( count( $library['swatches'][ $index ]['mappings'] ) > XFacets_Swatch_Library::MAX_MAPPINGS_PER_SWATCH ) {
				/* translators: %d: maximum number of mapped values. */
				return new WP_Error( 'xfacets_swatches_limit', sprintf( __( 'A swatch can map at most %d values. Nothing was changed.', 'xfacets' ), XFacets_Swatch_Library::MAX_MAPPINGS_PER_SWATCH ) );
			}
			++$report['swatches_extended'];
			$report['mappings_added'] += count( $mappings );
		}
		foreach ( $additions as $swatch ) {
			if ( count( $swatch['mappings'] ) > XFacets_Swatch_Library::MAX_MAPPINGS_PER_SWATCH ) {
				/* translators: %d: maximum number of mapped values. */
				return new WP_Error( 'xfacets_swatches_limit', sprintf( __( 'A swatch can map at most %d values. Nothing was changed.', 'xfacets' ), XFacets_Swatch_Library::MAX_MAPPINGS_PER_SWATCH ) );
			}
			$library['swatches'][] = array( 'id' => $library['next_id'] ) + $swatch;
			++$library['next_id'];
			++$report['swatches_added'];
			$report['mappings_added'] += count( $swatch['mappings'] );
			if ( XFacets_Swatch_Library::TYPE_IMAGE === $swatch['type'] && 0 === $swatch['attachment_id'] ) {
				++$report[ '' === $swatch['pending_url'] ? 'images_missing' : 'images_pending' ];
			}
		}

		$bounds = XFacets_Swatch_Library::check_bounds( $library );

		return is_wp_error( $bounds ) ? $bounds : $library;
	}

	/**
	 * What a swatch looks like on this site, for comparing an imported entry with an existing one:
	 * its color, its usable local image, the exact URL it awaits, or "missing" when it has no image
	 * here (an attachment deleted since, or none). Attachment checks are cached per call.
	 *
	 * @param array $swatch Stored or resolved swatch.
	 * @param array $cache  Attachment ID => usable, shared across one merge.
	 * @return string
	 */
	private static function effective_visual( array $swatch, array &$cache ) {
		if ( XFacets_Swatch_Library::TYPE_COLOR === $swatch['type'] ) {
			return 'color:' . $swatch['color'];
		}
		$id = $swatch['attachment_id'];
		if ( $id > 0 ) {
			if ( ! array_key_exists( $id, $cache ) ) {
				$cache[ $id ] = XFacets_Swatch_Library::is_allowed_image( $id );
			}

			return $cache[ $id ] ? 'image:' . $id : 'image-missing';
		}

		return '' === ( $swatch['pending_url'] ?? '' ) ? 'image-missing' : 'image-pending:' . $swatch['pending_url'];
	}

	/**
	 * Zeroed import counts.
	 *
	 * @return array<string, int>
	 */
	public static function empty_report() {
		return array(
			'swatches_added'                  => 0,
			'swatches_extended'               => 0,
			'mappings_added'                  => 0,
			'already_present'                 => 0,
			'swatches_unchanged'              => 0,
			'unmapped_entries'                => 0,
			'entries_without_resolved_values' => 0,
			'unresolved_terms'                => 0,
			'ambiguous_terms'                 => 0,
			'meta_keys_not_indexed'           => 0,
			'images_pending'                  => 0,
			'images_missing'                  => 0,
		);
	}

	/**
	 * The local attachment an exported image URL names, or 0.
	 *
	 * The URL must be under this site's uploads URL (host, port and path; `http` and `https` are
	 * interchangeable), name exactly one attachment by its stored file path, and that attachment
	 * must be an allowed image whose own URL and file are the same. The exported attachment ID plays
	 * no part. Nothing is fetched.
	 *
	 * @param string $url      Normalized exported URL.
	 * @param string $mime     Exported MIME type, '' when absent.
	 * @param int    $filesize Exported file size, 0 when absent.
	 * @return int
	 */
	public static function resolve_image( $url, $mime = '', $filesize = 0 ) {
		global $wpdb;

		$uploads = wp_get_upload_dir();
		$base    = self::normalize_url( (string) ( $uploads['baseurl'] ?? '' ) );
		if ( null === $base ) {
			return 0;
		}
		$relative = self::relative_upload_path( $url, $base );
		if ( null === $relative ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact byte lookup of _wp_attached_file during one-off admin import.
		$rows    = $wpdb->get_results(
			$wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s", $relative ),
			ARRAY_A
		);
		$matches = array();
		foreach ( (array) $rows as $row ) {
			if ( $relative === (string) $row['meta_value'] ) {
				$matches[ (int) $row['post_id'] ] = true;
			}
		}
		if ( 1 !== count( $matches ) ) {
			return 0;
		}
		$attachment_id = (int) array_key_first( $matches );

		if ( ! XFacets_Swatch_Library::is_allowed_image( $attachment_id )
			|| ( '' !== $mime && get_post_mime_type( $attachment_id ) !== $mime )
			|| get_post_meta( $attachment_id, '_wp_attached_file', true ) !== $relative ) {
			return 0;
		}
		$local_url = self::normalize_url( (string) wp_get_attachment_url( $attachment_id ) );
		if ( null === $local_url || ! self::same_location( $local_url, $url ) ) {
			return 0;
		}
		if ( $filesize ) {
			$metadata = wp_get_attachment_metadata( $attachment_id );
			if ( is_array( $metadata ) && isset( $metadata['filesize'] ) && (int) $metadata['filesize'] !== $filesize ) {
				return 0;
			}
		}

		return $attachment_id;
	}

	/**
	 * The term of a global attribute named by an exact slug, or an error.
	 *
	 * @param string $taxonomy Attribute taxonomy.
	 * @param string $slug     Exact slug.
	 * @param string $lang     Language from the file, '' when unknown.
	 * @return int|WP_Error
	 */
	public static function resolve_term( $taxonomy, $slug, $lang ) {
		if ( ! XFacets_Swatch_Library::is_attribute_taxonomy( $taxonomy ) ) {
			return new WP_Error( 'xfacets_swatches_unresolved_term', 'unresolved' );
		}
		$terms      = get_terms(
			array(
				'taxonomy'               => $taxonomy,
				'slug'                   => $slug,
				'hide_empty'             => false,
				'update_term_meta_cache' => false,
				'lang'                   => '',
			)
		);
		$candidates = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof WP_Term && $term->taxonomy === $taxonomy && $term->slug === $slug ) {
				$candidates[] = $term;
			}
		}
		if ( 1 < count( $candidates ) && '' !== $lang && function_exists( 'pll_get_term_language' ) ) {
			$candidates = array_values( array_filter( $candidates, static fn( $term ) => pll_get_term_language( $term->term_id ) === $lang ) );
			if ( 1 !== count( $candidates ) ) {
				return new WP_Error( 'xfacets_swatches_ambiguous_term', 'ambiguous' );
			}
		}
		if ( 1 < count( $candidates ) ) {
			return new WP_Error( 'xfacets_swatches_ambiguous_term', 'ambiguous' );
		}
		if ( ! $candidates ) {
			return new WP_Error( 'xfacets_swatches_unresolved_term', 'unresolved' );
		}

		return (int) $candidates[0]->term_id;
	}

	/**
	 * Normalize an absolute http(s) URL, or null when it is not one this import accepts: at most
	 * 2,048 bytes, no credentials, query or fragment, and no empty, dot or traversal path segment.
	 * Scheme and host are lower-cased; the path is kept as written.
	 *
	 * @param mixed $url URL.
	 * @return string|null
	 */
	public static function normalize_url( $url ) {
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > XFacets_Swatch_Library::MAX_PENDING_URL_BYTES || ! mb_check_encoding( $url, 'UTF-8' ) || 1 === preg_match( '/[\s\\\\]/', $url ) ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) || empty( $parts['host'] )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || str_contains( $url, '?' ) || str_contains( $url, '#' ) ) {
			return null;
		}
		$path = $parts['path'] ?? '';
		if ( '' !== $path ) {
			foreach ( explode( '/', ltrim( $path, '/' ) ) as $segment ) {
				$decoded = rawurldecode( $segment );
				if ( '' === $decoded || '.' === $decoded || '..' === $decoded || str_contains( $decoded, '/' ) || str_contains( $decoded, "\0" ) || str_contains( $decoded, '\\' ) ) {
					return null;
				}
			}
		}

		return strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . $path;
	}

	/**
	 * The decoded path of `$url` below the uploads base URL, or null when it is not under it.
	 *
	 * @param string $url  Normalized URL.
	 * @param string $base Normalized uploads base URL.
	 * @return string|null
	 */
	private static function relative_upload_path( $url, $base ) {
		$url_parts  = wp_parse_url( $url );
		$base_parts = wp_parse_url( $base );
		if ( ! self::same_origin( $url_parts, $base_parts ) ) {
			return null;
		}
		$base_path = rtrim( $base_parts['path'] ?? '', '/' ) . '/';
		$path      = $url_parts['path'] ?? '';
		if ( ! str_starts_with( $path, $base_path ) || strlen( $path ) === strlen( $base_path ) ) {
			return null;
		}

		return rawurldecode( substr( $path, strlen( $base_path ) ) );
	}

	/**
	 * Whether two normalized URLs name the same location, ignoring only http/https.
	 *
	 * @param string $left  Normalized URL.
	 * @param string $right Normalized URL.
	 * @return bool
	 */
	private static function same_location( $left, $right ) {
		$left_parts  = wp_parse_url( $left );
		$right_parts = wp_parse_url( $right );

		return self::same_origin( $left_parts, $right_parts ) && ( $left_parts['path'] ?? '' ) === ( $right_parts['path'] ?? '' );
	}

	/**
	 * Same host and port; the scheme may differ between http and https. An explicit port must be
	 * stated the same way on both sides.
	 *
	 * @param array|false $left  Parsed URL.
	 * @param array|false $right Parsed URL.
	 * @return bool
	 */
	private static function same_origin( $left, $right ) {
		return is_array( $left ) && is_array( $right ) && isset( $left['host'], $right['host'] )
			&& strtolower( $left['host'] ) === strtolower( $right['host'] )
			&& ( $left['port'] ?? null ) === ( $right['port'] ?? null );
	}

	/**
	 * Parse one exported mapping, or null when malformed.
	 *
	 * @param mixed $mapping Exported mapping.
	 * @return array|null
	 */
	private static function parse_mapping( $mapping ) {
		if ( ! is_array( $mapping ) || ! is_string( $mapping['field'] ?? null ) || '' === $mapping['field'] || strlen( $mapping['field'] ) > XFacets_Swatch_Library::MAX_META_KEY_BYTES
			|| mb_strlen( $mapping['field'], 'UTF-8' ) > XFacets_Swatch_Library::MAX_META_KEY_CHARS || ! mb_check_encoding( $mapping['field'], 'UTF-8' ) ) {
			return null;
		}
		if ( XFacets_Swatch_Library::SOURCE_META === ( $mapping['source'] ?? null ) ) {
			return XFacets_Swatch_Library::is_mappable_meta_value( $mapping['value'] ?? null )
				? array(
					'source' => XFacets_Swatch_Library::SOURCE_META,
					'field'  => $mapping['field'],
					'value'  => $mapping['value'],
				)
				: null;
		}
		if ( XFacets_Swatch_Library::SOURCE_ATTRIBUTE === ( $mapping['source'] ?? null ) ) {
			$slug = $mapping['slug'] ?? null;
			$lang = $mapping['lang'] ?? '';
			if ( ! is_string( $slug ) || '' === $slug || strlen( $slug ) > 200 || ! is_string( $lang ) || strlen( $lang ) > 20 ) {
				return null;
			}

			return array(
				'source' => XFacets_Swatch_Library::SOURCE_ATTRIBUTE,
				'field'  => $mapping['field'],
				'slug'   => $slug,
				'lang'   => $lang,
			);
		}

		return null;
	}

	/**
	 * The export description of an image swatch.
	 *
	 * @param array $swatch Stored image swatch.
	 * @return array
	 */
	private static function export_image( array $swatch ) {
		$id = $swatch['attachment_id'];
		if ( $id < 1 ) {
			return '' === $swatch['pending_url'] ? array( 'missing' => true ) : array( 'url' => $swatch['pending_url'] );
		}
		$url = XFacets_Swatch_Library::is_allowed_image( $id ) ? (string) wp_get_attachment_url( $id ) : '';
		if ( '' === $url ) {
			// Deleted or no longer an allowed image: keep the swatch, invent nothing.
			return array( 'missing' => true );
		}
		$metadata = wp_get_attachment_metadata( $id );

		return array(
			'url'           => $url,
			'mime'          => (string) get_post_mime_type( $id ),
			'filesize'      => is_array( $metadata ) && isset( $metadata['filesize'] ) ? (int) $metadata['filesize'] : 0,
			// Informational only: an import never resolves an image by this ID.
			'attachment_id' => (int) $id,
		);
	}

	/**
	 * Terms keyed by ID, one query for all.
	 *
	 * @param int[] $term_ids Term IDs.
	 * @return array<int, WP_Term>
	 */
	public static function terms_by_id( array $term_ids ) {
		$term_ids = array_values( array_unique( array_filter( array_map( 'intval', $term_ids ) ) ) );
		if ( ! $term_ids ) {
			return array();
		}
		$terms = get_terms(
			array(
				'include'                => $term_ids,
				'hide_empty'             => false,
				'update_term_meta_cache' => false,
				'lang'                   => '',
			)
		);
		$by_id = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof WP_Term ) {
				$by_id[ (int) $term->term_id ] = $term;
			}
		}

		return $by_id;
	}
}
