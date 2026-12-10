<?php
/**
 * Synonym rule value object and validator.
 *
 * @package XFacets/Models
 */

namespace XFacets\Models;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Everything about a synonym rule that does not touch storage.
 *
 * Kept separate from the datastore on purpose: this is where the fiddly rules live (term
 * normalisation, Solr syntax, duplicate identity), and keeping it storage-free means it can be
 * tested for real rather than against a database stub.
 */
class XFacets_Synonym_Rule {

	/** `equivalent` is bidirectional, `directional` expands one way only. */
	const TYPE_EQUIVALENT  = 'equivalent';
	const TYPE_DIRECTIONAL = 'directional';

	/** Approval states. Only `active` rules are ever sent to Elasticsearch. */
	const STATUS_ACTIVE   = 'active';
	const STATUS_PENDING  = 'pending';
	const STATUS_REJECTED = 'rejected';

	/** Where a rule came from. `cloud` is reserved for suggestion sync. */
	const ORIGIN_LOCAL = 'local';
	const ORIGIN_CLOUD = 'cloud';

	const MAX_TERMS_PER_RULE = 50;
	const MAX_TERM_LENGTH    = 64;

	/** @return array */
	public static function get_types() {
		return array( self::TYPE_EQUIVALENT, self::TYPE_DIRECTIONAL );
	}

	/** @return array */
	public static function get_statuses() {
		return array( self::STATUS_ACTIVE, self::STATUS_PENDING, self::STATUS_REJECTED );
	}

	/** @return array */
	public static function get_origins() {
		return array( self::ORIGIN_LOCAL, self::ORIGIN_CLOUD );
	}

	/**
	 * Validate and normalise one submitted rule.
	 *
	 * @param mixed $raw Submitted rule.
	 * @return array|WP_Error Canonical rule without an id.
	 */
	public static function canonicalize( $raw ) {
		if ( ! is_array( $raw ) ) {
			return new WP_Error( 'invalid_synonym', __( 'Each synonym rule must be an object.', 'xfacets' ) );
		}

		$language_candidate = $raw['language'] ?? null;
		if ( null === $language_candidate && function_exists( 'xfacets_get_default_catalog_language' ) ) {
			$language_candidate = xfacets_get_default_catalog_language();
		}
		if ( null === $language_candidate ) {
			$language_candidate = 'en'; // Standalone value-object tests run before WordPress bootstrap.
		}
		if ( is_wp_error( $language_candidate ) ) {
			return $language_candidate;
		}
		$language = function_exists( 'xfacets_normalize_catalog_language' )
			? xfacets_normalize_catalog_language( $language_candidate )
			: strtolower( trim( (string) $language_candidate ) );
		if ( '' === $language ) {
			return new WP_Error( 'invalid_synonym_language', __( 'A canonical catalogue language is required.', 'xfacets' ) );
		}
		if ( function_exists( 'xfacets_is_active_catalog_language' ) && ! xfacets_is_active_catalog_language( $language ) ) {
			return new WP_Error( 'invalid_synonym_language', __( 'The synonym language must be active.', 'xfacets' ) );
		}

		$type = isset( $raw['type'] ) ? trim( (string) $raw['type'] ) : '';
		if ( ! in_array( $type, self::get_types(), true ) ) {
			return new WP_Error( 'invalid_synonym_type', __( 'Rule type must be equivalent or directional.', 'xfacets' ) );
		}

		$terms = self::normalize_terms( $raw['terms'] ?? array() );
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}

		$target = self::normalize_terms( $raw['target'] ?? array() );
		if ( is_wp_error( $target ) ) {
			return $target;
		}

		if ( self::TYPE_DIRECTIONAL === $type ) {
			if ( empty( $terms ) || empty( $target ) ) {
				return new WP_Error(
					'incomplete_directional_synonym',
					__( 'A directional rule needs at least one term on each side.', 'xfacets' )
				);
			}

			// `a => a` survives validation and then confuses whoever reads the list later. An
			// overlap between the two sides is almost always a typo.
			if ( array_intersect( $terms, $target ) ) {
				return new WP_Error(
					'circular_directional_synonym',
					__( 'A term cannot appear on both sides of a directional rule.', 'xfacets' )
				);
			}
		} else {
			if ( count( $terms ) < 2 ) {
				return new WP_Error(
					'incomplete_equivalent_synonym',
					__( 'An equivalent rule needs at least two terms.', 'xfacets' )
				);
			}

			$target = array();
		}

		$status = isset( $raw['status'] ) ? trim( (string) $raw['status'] ) : self::STATUS_ACTIVE;
		if ( ! in_array( $status, self::get_statuses(), true ) ) {
			$status = self::STATUS_ACTIVE;
		}

		$origin = isset( $raw['origin'] ) ? trim( (string) $raw['origin'] ) : self::ORIGIN_LOCAL;
		if ( ! in_array( $origin, self::get_origins(), true ) ) {
			$origin = self::ORIGIN_LOCAL;
		}

		return array(
			'id'           => isset( $raw['id'] ) ? max( 0, (int) $raw['id'] ) : 0,
			'language'     => $language,
			'type'         => $type,
			'terms'        => $terms,
			'target'       => $target,
			'enabled'      => ! isset( $raw['enabled'] ) || (bool) $raw['enabled'],

			// Provenance. Local values today; reserved so cloud-suggested rules can be added
			// later without migrating the meaning of existing rows.
			'origin'       => $origin,
			'cloud_id'     => isset( $raw['cloud_id'] ) ? substr( preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $raw['cloud_id'] ) ), 0, 64 ) : '',
			'status'       => $status,
			'suggested_at' => self::normalize_timestamp( $raw['suggested_at'] ?? '' ),
			'decided_at'   => self::normalize_timestamp( $raw['decided_at'] ?? '' ),
			'updated_at'   => self::normalize_timestamp( $raw['updated_at'] ?? '' ),
		);
	}

	/**
	 * Split, trim, lowercase and validate one side of a rule.
	 *
	 * @param mixed $terms Submitted terms, as an array or a comma-separated string.
	 * @return array|WP_Error
	 */
	public static function normalize_terms( $terms ) {
		if ( is_string( $terms ) ) {
			$terms = array( $terms );
		}

		if ( ! is_array( $terms ) ) {
			return new WP_Error( 'invalid_synonym_terms', __( 'Terms must be a list.', 'xfacets' ) );
		}

		// Commas and newlines are always separators, never content — the editor sends one
		// textarea, the CSV importer sends one quoted cell, and both mean the same thing. A
		// comma surviving into a stored term would silently redefine the Solr line.
		$flat = array();
		foreach ( $terms as $term ) {
			if ( ! is_scalar( $term ) ) {
				return new WP_Error( 'invalid_synonym_terms', __( 'Terms must be text.', 'xfacets' ) );
			}

			foreach ( preg_split( '/[,\r\n]+/', (string) $term ) as $piece ) {
				$flat[] = $piece;
			}
		}

		$normalized = array();
		foreach ( $flat as $term ) {
			$term = self::normalize_term( $term );
			if ( '' === $term ) {
				continue;
			}

			// Solr synonym syntax. Unlike the comma there is no sensible split, so an arrow in
			// a term is a mistake worth reporting rather than silently reshaping.
			if ( preg_match( '/[=>]/', $term ) ) {
				return new WP_Error(
					'invalid_synonym_term',
					__( 'A term cannot contain an equals sign or a greater-than sign.', 'xfacets' )
				);
			}

			if ( self::strlen( $term ) > self::MAX_TERM_LENGTH ) {
				return new WP_Error(
					'synonym_term_too_long',
					sprintf(
						/* translators: %d: maximum term length in characters. */
						__( 'A term cannot be longer than %d characters.', 'xfacets' ),
						self::MAX_TERM_LENGTH
					)
				);
			}

			$normalized[] = $term;
		}

		$normalized = array_values( array_unique( $normalized ) );

		if ( count( $normalized ) > self::MAX_TERMS_PER_RULE ) {
			return new WP_Error(
				'too_many_synonym_terms',
				sprintf(
					/* translators: %d: maximum number of terms in one rule. */
					__( 'A rule cannot contain more than %d terms.', 'xfacets' ),
					self::MAX_TERMS_PER_RULE
				)
			);
		}

		return $normalized;
	}

	/**
	 * Lowercase, trim and collapse internal whitespace.
	 *
	 * Matching happens on analyzed tokens, so case and spacing carry no meaning — normalising
	 * here is what makes duplicate detection reliable.
	 *
	 * @param string $term Raw term.
	 * @return string
	 */
	public static function normalize_term( $term ) {
		$term = preg_replace( '/\s+/u', ' ', trim( (string) $term ) );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $term, 'UTF-8' ) : strtolower( $term );
	}

	/**
	 * Stable identity of a rule, used as the unique key in storage.
	 *
	 * Hashed rather than stored as text because 50 terms of 64 characters exceed any sane index
	 * length. Deliberately covers the left-hand side only: "same type, same terms" is one rule
	 * whose target or enabled flag may have changed, which is what someone editing a
	 * spreadsheet expects from a re-import.
	 *
	 * @param string $type  Rule type.
	 * @param array  $terms Canonical terms.
	 * @return string 64-character hex digest.
	 */
	public static function merge_key( $type, array $terms ) {
		sort( $terms );

		return hash( 'sha256', $type . '|' . implode( ',', $terms ) );
	}

	/**
	 * Render one rule in Solr synonym format.
	 *
	 * @param array $rule Canonical rule.
	 * @return string
	 */
	public static function to_solr( array $rule ) {
		$terms = implode( ', ', $rule['terms'] );

		if ( self::TYPE_DIRECTIONAL === $rule['type'] ) {
			return $terms . ' => ' . implode( ', ', $rule['target'] );
		}

		return $terms;
	}

	/**
	 * Character length, falling back to bytes when mbstring is unavailable.
	 *
	 * The fallback only over-counts multibyte terms, which fails safe: a German or Romanian
	 * term is rejected slightly early rather than stored past the limit.
	 *
	 * @param string $value Term.
	 * @return int
	 */
	private static function strlen( $value ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	/**
	 * Keep only well-formed timestamps, normalised to MySQL DATETIME.
	 *
	 * @param mixed $value Submitted timestamp.
	 * @return string Empty string when absent or unparseable.
	 */
	public static function normalize_timestamp( $value ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $value ) {
			return '';
		}

		$time = strtotime( $value );

		return false === $time ? '' : gmdate( 'Y-m-d H:i:s', $time );
	}
}
