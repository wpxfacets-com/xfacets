<?php
/**
 * Versioned storage for global Elasticsearch search configuration.
 *
 * @package XFacets/Search
 */

use XFacets\Enums\XFacets_Enum_Facet_Source;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-xfacets-search-taxonomy-groups.php';

/**
 * Stores the Search Bar configuration and owns the shared search-field validation.
 *
 * The Search Bar and every Search facet own independent field lists in schema 3. Stored snapshots
 * with any other schema fail closed without guessing fields or rewriting the option. An
 * administrator can review and explicitly save a current configuration.
 */
class XFacets_Search_Config_Repository {

	const OPTION_NAME               = 'xfacets_es_config';
	const SCHEMA_VERSION            = 3;
	const MIN_WEIGHT                = 0.1;
	const MAX_WEIGHT                = 100;
	const MAX_FIELDS                = 20;
	const MAX_TRENDING_PER_LANGUAGE = 12;
	const MAX_SEARCH_BAR_TEXT       = 100;

	/** @var XFacets_Search_Field_Registry */
	private $registry;

	/** @param XFacets_Search_Field_Registry|null $registry Injectable registry. */
	public function __construct( $registry = null ) {
		$this->registry = $registry ?: new XFacets_Search_Field_Registry();
	}

	/**
	 * Single source of truth for a new/absent configuration.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		return array(
			'schema_version'     => self::SCHEMA_VERSION,
			'analyzer'           => array(),
			'search_bar'         => self::get_search_bar_defaults(),
			'search_bar_warning' => '',
			'updated_at'         => '',
			'updated_by'         => 0,
		);
	}

	/**
	 * Editable starting fields for a new Search Bar or a new Search facet.
	 *
	 * These are a starting point the administrator saves explicitly, never a runtime fallback for
	 * a missing or invalid field list.
	 *
	 * @return array
	 */
	public static function get_default_fields() {
		return array(
			array(
				'source'       => XFacets_Enum_Facet_Source::POST_CONTENT,
				'source_value' => 'post_title',
				'weight'       => 5.0,
				'match'        => XFacets_Search_Field_Registry::MATCH_TEXT,
			),
			array(
				'source'       => XFacets_Enum_Facet_Source::POST_CONTENT,
				'source_value' => 'post_excerpt',
				'weight'       => 2.0,
				'match'        => XFacets_Search_Field_Registry::MATCH_TEXT,
			),
			array(
				'source'       => XFacets_Enum_Facet_Source::POST_CONTENT,
				'source_value' => 'post_content',
				'weight'       => 2.0,
				'match'        => XFacets_Search_Field_Registry::MATCH_TEXT,
			),
		);
	}

	/**
	 * Persisted Search Bar settings.
	 *
	 * Correction, recent searches and Featured products are intentionally absent: they are always
	 * on and are tuned through `xfacets_search_bar_runtime_config`, not stored here. Keeping
	 * unreachable keys in the snapshot only invites the next reader to hunt for controls that the
	 * admin tab never had.
	 *
	 * @return array
	 */
	public static function get_search_bar_defaults() {
		return array(
			'results_page_id'    => 0,
			'placeholder'        => __( 'Search the store…', 'xfacets' ),
			'minimum_characters' => 3,
			'completion_limit'   => 6,
			'product_limit'      => 5,
			'taxonomy_groups'    => array(),
			'trending'           => array(),
			'fields'             => self::get_default_fields(),
		);
	}

	/** Ensure the option exists without overwriting an existing snapshot. */
	public function initialize_defaults() {
		return add_option( self::OPTION_NAME, self::get_defaults(), '', false );
	}

	/**
	 * Return a usable snapshot.
	 *
	 * A missing option yields the defaults. Search Bar settings that fail validation fall back to
	 * their defaults, but Search Bar fields never do: a stored field list that no longer validates
	 * (for example, a removed taxonomy) becomes an empty list with `search_bar_warning` set, so
	 * the Search Bar matches nothing instead of silently searching a different corpus. A schema
	 * other than schema 3 has no usable fields until an administrator explicitly saves it.
	 *
	 * @return array
	 */
	public function get() {
		$config = get_option( self::OPTION_NAME, null );
		if ( null === $config || false === $config ) {
			$defaults = self::get_defaults();
			$this->initialize_defaults();

			return $defaults;
		}
		if ( ! is_array( $config ) ) {
			return self::get_defaults();
		}

		$schema_version = $config['schema_version'] ?? null;
		$stored_bar     = is_array( $config['search_bar'] ?? null ) ? $config['search_bar'] : array();
		$search_bar     = $this->canonicalize_search_bar_settings( $stored_bar, false );
		if ( is_wp_error( $search_bar ) ) {
			$search_bar = $this->canonicalize_search_bar_settings( self::get_search_bar_defaults(), false );
		}

		$warning = '';
		if ( self::SCHEMA_VERSION === $schema_version ) {
			$fields = $this->canonicalize_fields( $stored_bar['fields'] ?? null );
			if ( is_wp_error( $fields ) ) {
				$warning = $fields->get_error_message();
				$fields  = array();
			}
		} else {
			$warning = __( 'The saved Search configuration is not supported. Review and save the Search Bar settings.', 'xfacets' );
			$fields  = array();
		}
		$search_bar['fields'] = $fields;

		return array(
			'schema_version'     => self::SCHEMA_VERSION,
			'analyzer'           => is_array( $config['analyzer'] ?? null ) ? $config['analyzer'] : array(),
			'search_bar'         => $search_bar,
			'search_bar_warning' => $warning,
			'updated_at'         => (string) ( $config['updated_at'] ?? '' ),
			'updated_by'         => (int) ( $config['updated_by'] ?? 0 ),
		);
	}

	/**
	 * The Search Bar's own canonical fields. Empty when the stored list no longer validates.
	 *
	 * @return array
	 */
	public function get_search_bar_fields() {
		return $this->get()['search_bar']['fields'];
	}

	/**
	 * Validate and atomically replace the Search Bar section.
	 *
	 * @param mixed $search_bar Submitted settings.
	 * @param int   $user_id    User responsible for the update.
	 * @return array|WP_Error
	 */
	public function save_search_bar( $search_bar, $user_id = 0 ) {
		$search_bar = $this->canonicalize_search_bar( $search_bar, true );
		if ( is_wp_error( $search_bar ) ) {
			return $search_bar;
		}

		$current = $this->get();
		$config  = array(
			'schema_version' => self::SCHEMA_VERSION,
			'analyzer'       => $current['analyzer'],
			'search_bar'     => $search_bar,
			'updated_at'     => gmdate( 'c' ),
			'updated_by'     => $user_id > 0 ? (int) $user_id : (int) get_current_user_id(),
		);

		update_option( self::OPTION_NAME, $config, false );

		return $this->get();
	}

	/**
	 * Canonicalize all Search Bar settings, Trending entries and the Search Bar's own fields.
	 *
	 * @param mixed $settings       Submitted settings.
	 * @param bool  $validate_links Validate pages and terms during an explicit save.
	 * @return array|WP_Error
	 */
	public function canonicalize_search_bar( $settings, $validate_links = true ) {
		$canonical = $this->canonicalize_search_bar_settings( $settings, $validate_links );
		if ( is_wp_error( $canonical ) ) {
			return $canonical;
		}

		$fields = $this->canonicalize_fields( $settings['fields'] ?? null );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$canonical['fields'] = $fields;

		return $canonical;
	}

	/**
	 * Canonicalize the Search Bar settings other than its fields.
	 *
	 * @param mixed $settings       Submitted settings.
	 * @param bool  $validate_links Validate pages and terms during an explicit save.
	 * @return array|WP_Error
	 */
	private function canonicalize_search_bar_settings( $settings, $validate_links ) {
		if ( ! is_array( $settings ) ) {
			return new WP_Error( 'invalid_search_bar', __( 'Search Bar settings must be an object.', 'xfacets' ) );
		}

		$defaults        = self::get_search_bar_defaults();
		$results_page_id = $this->bounded_integer( $settings['results_page_id'] ?? 0, 0, PHP_INT_MAX, 'results_page_id' );
		if ( is_wp_error( $results_page_id ) ) {
			return $results_page_id;
		}
		if ( $validate_links && $results_page_id > 0 ) {
			$page_valid = $this->validate_results_page( $results_page_id );
			if ( is_wp_error( $page_valid ) ) {
				return $page_valid;
			}
		}

		$placeholder = sanitize_text_field( (string) ( $settings['placeholder'] ?? $defaults['placeholder'] ) );
		if ( $this->unicode_strlen( $placeholder ) > self::MAX_SEARCH_BAR_TEXT ) {
			return new WP_Error( 'search_bar_text_too_long', __( 'Search Bar text must not exceed 100 characters.', 'xfacets' ), array( 'field' => 'placeholder' ) );
		}

		$minimum_characters = $this->bounded_integer( $settings['minimum_characters'] ?? $defaults['minimum_characters'], 1, 10, 'minimum_characters' );
		$completion_limit   = $this->bounded_integer( $settings['completion_limit'] ?? $defaults['completion_limit'], 1, 12, 'completion_limit' );
		$product_limit      = $this->bounded_integer( $settings['product_limit'] ?? $defaults['product_limit'], 1, 10, 'product_limit' );
		foreach ( array( $minimum_characters, $completion_limit, $product_limit ) as $number ) {
			if ( is_wp_error( $number ) ) {
				return $number;
			}
		}

		$trending = $this->canonicalize_trending( $settings['trending'] ?? array(), $validate_links );
		if ( is_wp_error( $trending ) ) {
			return $trending;
		}

		$groups = XFacets_Search_Taxonomy_Groups::normalize( $settings['taxonomy_groups'] ?? array(), $validate_links );
		if ( is_wp_error( $groups ) ) {
			return $groups;
		}

		return array(
			'results_page_id'    => $results_page_id,
			'placeholder'        => $placeholder,
			'minimum_characters' => $minimum_characters,
			'completion_limit'   => $completion_limit,
			'product_limit'      => $product_limit,
			'taxonomy_groups'    => $groups,
			'trending'           => $trending,
		);
	}

	/**
	 * Resolve stored Trending entries for one public zero-state response.
	 *
	 * @param string $language Requested site language.
	 * @return array
	 */
	public function get_resolved_trending( $language ) {
		$language = $this->canonicalize_language( $language );
		$result   = array();

		foreach ( $this->get()['search_bar']['trending'] as $entry ) {
			if ( $entry['lang'] !== $language ) {
				continue;
			}

			$resolved = $this->resolve_trending_entry( $entry );
			if ( null !== $resolved ) {
				$result[] = array(
					'label' => $resolved['label'],
					'query' => $resolved['query'],
				);
			}
		}

		return array_slice( $result, 0, self::MAX_TRENDING_PER_LANGUAGE );
	}

	/** @return array */
	public function get_search_bar_for_admin() {
		$config     = $this->get();
		$search_bar = $config['search_bar'];
		$entries    = array();

		foreach ( $search_bar['trending'] as $entry ) {
			$resolved  = $this->resolve_trending_entry( $entry );
			$entries[] = array_merge(
				$entry,
				array(
					'valid'          => null !== $resolved,
					'resolved_label' => $resolved['label'] ?? '',
					'resolved_query' => $resolved['query'] ?? '',
					'warning'        => null === $resolved ? __( 'The linked taxonomy term no longer exists or is not public.', 'xfacets' ) : '',
				)
			);
		}

		$search_bar['trending']       = $entries;
		$search_bar['fields_warning'] = $config['search_bar_warning'];

		return $search_bar;
	}

	/**
	 * Resolve the configured destination and the WooCommerce fallback in one stable shape.
	 *
	 * @param bool $current_language Resolve the destination for the current storefront language.
	 * @return array
	 */
	public function get_results_page_status( $current_language = false ) {
		$page_id  = (int) $this->get()['search_bar']['results_page_id'];
		$fallback = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'shop' ) : '';
		$status   = array(
			'configured' => $page_id > 0,
			'valid'      => false,
			'page_id'    => $page_id,
			'page_title' => '',
			'url'        => $fallback,
			'fallback'   => '' !== $fallback,
			'warning'    => '',
		);

		if ( 0 === $page_id ) {
			$status['warning'] = __( 'No Search results page is configured. The WooCommerce Shop page is used as a fallback.', 'xfacets' );

			return $status;
		}

		if ( $current_language && function_exists( 'xfacets_get_current_catalog_page_id' ) ) {
			$translated = xfacets_get_current_catalog_page_id( $page_id );
			if ( is_wp_error( $translated ) ) {
				$status['url']      = '';
				$status['fallback'] = false;
				$status['warning']  = $translated->get_error_message();

				return $status;
			}
			$page_id           = $translated;
			$status['page_id'] = $page_id;
		}

		$valid = $this->validate_results_page( $page_id );
		if ( is_wp_error( $valid ) ) {
			$status['warning'] = $valid->get_error_message();
			if ( $current_language ) {
				$status['url']      = '';
				$status['fallback'] = false;
			}

			return $status;
		}

		$status['valid']      = true;
		$status['fallback']   = false;
		$status['url']        = (string) get_permalink( $page_id );
		$status['page_title'] = (string) get_the_title( $page_id );

		return $status;
	}

	/**
	 * Validate one complete field list and return canonical rows.
	 *
	 * Shared by the Search Bar and every Search facet. Each row must carry exactly `source`,
	 * `source_value`, `weight` and `match`; the source/value pair and the matching mode are checked
	 * against the semantic registry allowlist. Elasticsearch paths are never accepted or stored.
	 *
	 * @param mixed $fields Submitted rows.
	 * @return array|WP_Error
	 */
	public function canonicalize_fields( $fields ) {
		if ( ! is_array( $fields ) || empty( $fields ) || ! array_is_list( $fields ) ) {
			return new WP_Error( 'empty_search_fields', __( 'Add at least one search field.', 'xfacets' ) );
		}

		if ( count( $fields ) > self::MAX_FIELDS ) {
			return new WP_Error(
				'too_many_search_fields',
				/* translators: %d: maximum number of allowed search fields. */
				sprintf( __( 'A maximum of %d search fields is allowed.', 'xfacets' ), self::MAX_FIELDS )
			);
		}

		$canonical = array();
		$seen      = array();
		foreach ( $fields as $index => $field ) {
			if ( ! is_array( $field ) ) {
				return $this->row_error( 'invalid_search_field', __( 'Each search field must be an object.', 'xfacets' ), $index );
			}

			$keys = array_keys( $field );
			sort( $keys );
			if ( array( 'match', 'source', 'source_value', 'weight' ) !== $keys ) {
				return $this->row_error( 'invalid_search_field_keys', __( 'Each search field needs exactly a source, value, weight and matching mode.', 'xfacets' ), $index );
			}
			foreach ( array( 'source', 'source_value', 'match' ) as $key ) {
				if ( ! is_string( $field[ $key ] ) ) {
					return $this->row_error( 'invalid_search_field', __( 'Each search field must be an object.', 'xfacets' ), $index );
				}
			}

			$raw_source = trim( $field['source'] );
			$source     = sanitize_key( $raw_source );
			if ( '' === $source || $source !== $raw_source ) {
				return $this->row_error( 'invalid_search_field_source', __( 'The selected source cannot be used for full-text search.', 'xfacets' ), $index );
			}

			$raw_source_value = trim( $field['source_value'] );
			$source_value     = sanitize_text_field( $raw_source_value );
			if ( '' === $source_value ) {
				return $this->row_error( 'empty_source_value', __( 'Choose a source value.', 'xfacets' ), $index );
			}
			if ( $source_value !== $raw_source_value ) {
				return $this->row_error( 'invalid_search_field_value', __( 'The search field value contains unsupported characters.', 'xfacets' ), $index );
			}

			$raw_match = trim( $field['match'] );
			$match     = sanitize_key( $raw_match );
			if ( $match !== $raw_match ) {
				return $this->row_error( 'invalid_search_field_match', __( 'Choose Text, Exact or Prefix matching.', 'xfacets' ), $index );
			}

			$valid = $this->registry->validate( $source, $source_value );
			if ( ! is_wp_error( $valid ) ) {
				$valid = $this->registry->validate_match( $source, $source_value, $match );
			}
			if ( is_wp_error( $valid ) ) {
				$valid->add_data( array( 'row' => $index ) );

				return $valid;
			}

			$weight = $field['weight'] ?? null;
			if ( ! is_int( $weight ) && ! is_float( $weight ) && ! ( is_string( $weight ) && is_numeric( trim( $weight ) ) ) ) {
				return $this->row_error( 'invalid_search_field_weight', __( 'Weight must be a number.', 'xfacets' ), $index );
			}

			$weight = (float) $weight;
			if ( ! is_finite( $weight ) || $weight < self::MIN_WEIGHT || $weight > self::MAX_WEIGHT ) {
				return $this->row_error(
					'invalid_search_field_weight',
					sprintf(
						/* translators: 1: minimum allowed weight, 2: maximum allowed weight. */
						__( 'Weight must be between %1$s and %2$s.', 'xfacets' ),
						self::MIN_WEIGHT,
						self::MAX_WEIGHT
					),
					$index
				);
			}

			$key = $this->registry->get_field_key( $source, $source_value );
			if ( isset( $seen[ $key ] ) ) {
				return $this->row_error( 'duplicate_search_field', __( 'Each search field can be added only once.', 'xfacets' ), $index );
			}
			$seen[ $key ] = true;

			$canonical[] = array(
				'source'       => $source,
				'source_value' => $source_value,
				'weight'       => $weight,
				'match'        => $match,
			);
		}

		return $canonical;
	}

	/** @return array|WP_Error */
	private function canonicalize_trending( $entries, $validate_links ) {
		if ( ! is_array( $entries ) ) {
			return new WP_Error( 'invalid_trending', __( 'Trending entries must be a list.', 'xfacets' ) );
		}

		$canonical = array();
		$seen      = array();
		$counts    = array();

		foreach ( array_values( $entries ) as $index => $entry ) {
			if ( ! is_array( $entry ) ) {
				return $this->row_error( 'invalid_trending_entry', __( 'Each Trending entry must be an object.', 'xfacets' ), $index );
			}

			$type = sanitize_key( (string) ( $entry['type'] ?? '' ) );
			if ( ! in_array( $type, array( 'term', 'text' ), true ) ) {
				return $this->row_error( 'invalid_trending_type', __( 'Trending type must be term or text.', 'xfacets' ), $index );
			}

			$lang  = $this->canonicalize_language( $entry['lang'] ?? '' );
			$label = sanitize_text_field( (string) ( $entry['label'] ?? '' ) );
			$query = sanitize_text_field( (string) ( $entry['query'] ?? '' ) );
			if ( $this->unicode_strlen( $label ) > self::MAX_SEARCH_BAR_TEXT || $this->unicode_strlen( $query ) > self::MAX_SEARCH_BAR_TEXT ) {
				return $this->row_error( 'trending_text_too_long', __( 'Trending labels and queries must not exceed 100 characters.', 'xfacets' ), $index );
			}

			$taxonomy = '';
			$term_id  = 0;
			if ( 'text' === $type ) {
				if ( '' === $query ) {
					return $this->row_error( 'empty_trending_query', __( 'Enter a query for each text Trending entry.', 'xfacets' ), $index );
				}
				$duplicate_key = 'text:' . $this->normalize_text( $query );
			} else {
				$taxonomy = sanitize_key( (string) ( $entry['taxonomy'] ?? '' ) );
				$term_id  = (int) ( $entry['term_id'] ?? 0 );
				$query    = '';
				if ( '' === $taxonomy || $term_id < 1 ) {
					return $this->row_error( 'invalid_trending_term', __( 'Choose a taxonomy term for each term Trending entry.', 'xfacets' ), $index );
				}
				if ( $validate_links && null === $this->resolve_term( $taxonomy, $term_id ) ) {
					return $this->row_error( 'invalid_trending_term', __( 'The selected taxonomy term does not exist or is not public.', 'xfacets' ), $index );
				}
				$duplicate_key = 'term:' . $taxonomy . ':' . $term_id;
			}

			$seen_key = $lang . ':' . $duplicate_key;
			if ( isset( $seen[ $seen_key ] ) ) {
				return $this->row_error( 'duplicate_trending_entry', __( 'Trending entries cannot be duplicated within one language.', 'xfacets' ), $index );
			}
			$seen[ $seen_key ] = true;
			$counts[ $lang ]   = ( $counts[ $lang ] ?? 0 ) + 1;
			if ( $counts[ $lang ] > self::MAX_TRENDING_PER_LANGUAGE ) {
				return $this->row_error( 'too_many_trending_entries', __( 'A maximum of 12 Trending entries is allowed per language.', 'xfacets' ), $index );
			}

			$canonical[] = array(
				'type'     => $type,
				'taxonomy' => $taxonomy,
				'term_id'  => $term_id,
				'query'    => $query,
				'label'    => $label,
				'position' => count( $canonical ),
				'lang'     => $lang,
			);
		}

		return $canonical;
	}

	/** @return array|null */
	private function resolve_trending_entry( $entry ) {
		if ( 'text' === $entry['type'] ) {
			return array(
				'label' => '' !== $entry['label'] ? $entry['label'] : $entry['query'],
				'query' => $entry['query'],
			);
		}

		$term = $this->resolve_term( $entry['taxonomy'], $entry['term_id'] );
		if ( null === $term ) {
			return null;
		}

		return array(
			'label' => '' !== $entry['label'] ? $entry['label'] : (string) $term->name,
			'query' => (string) $term->name,
		);
	}

	/** @return object|null */
	private function resolve_term( $taxonomy, $term_id ) {
		if ( ! taxonomy_exists( $taxonomy ) || ! is_object_in_taxonomy( 'product', $taxonomy ) ) {
			return null;
		}

		$taxonomy_object = get_taxonomy( $taxonomy );
		if ( ! $taxonomy_object || empty( $taxonomy_object->public ) ) {
			return null;
		}

		$term = get_term( $term_id, $taxonomy );

		return ! $term || is_wp_error( $term ) ? null : $term;
	}

	/** @return true|WP_Error */
	private function validate_results_page( $page_id ) {
		$page = get_post( $page_id );
		if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
			return new WP_Error( 'invalid_search_results_page', __( 'Choose a published Search results page.', 'xfacets' ) );
		}

		$content = (string) $page->post_content;
		if ( ! has_shortcode( $content, 'xfacets_search_results' ) && ! has_block( 'xfacets/search-results', $content ) ) {
			return new WP_Error( 'missing_search_results_block', __( 'The selected page must contain the XFacets Search Results block or shortcode.', 'xfacets' ) );
		}

		return true;
	}

	/** @return int|WP_Error */
	private function bounded_integer( $value, $minimum, $maximum, $field ) {
		if ( ! is_int( $value ) && ! ( is_string( $value ) && preg_match( '/^-?\d+$/', trim( $value ) ) ) ) {
			return new WP_Error( 'invalid_search_bar_number', __( 'Search Bar numeric settings must be whole numbers within their allowed range.', 'xfacets' ), array( 'field' => $field ) );
		}

		$value = (int) $value;
		if ( $value < $minimum || $value > $maximum ) {
			return new WP_Error( 'invalid_search_bar_number', __( 'Search Bar numeric settings must be whole numbers within their allowed range.', 'xfacets' ), array( 'field' => $field ) );
		}

		return $value;
	}

	/**
	 * Resolve a stored or submitted entry language to an allowed one.
	 *
	 * Shares `xfacets_resolve_search_bar_language()` with the public endpoint and the admin
	 * editor. An entry saved under a language the site does not serve would be invisible on the
	 * frontend with no way to notice, so unknown values collapse to the default instead.
	 *
	 * @param mixed $language Requested language.
	 * @return string
	 */
	private function canonicalize_language( $language ) {
		return xfacets_resolve_search_bar_language( $language );
	}

	/** @return string */
	private function normalize_text( $value ) {
		$value = trim( (string) $value );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/** @return int */
	private function unicode_strlen( $value ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $value, 'UTF-8' ) : strlen( (string) $value );
	}

	/** @return WP_Error */
	private function row_error( $code, $message, $row ) {
		return new WP_Error( $code, $message, array( 'row' => (int) $row ) );
	}
}
