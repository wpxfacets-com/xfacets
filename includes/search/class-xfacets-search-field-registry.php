<?php
/**
 * Search field catalog and deterministic path resolver.
 *
 * @package XFacets/Search
 */

use XFacets\Enums\XFacets_Enum_Facet_Source;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the allowlist of fields that may participate in full-text product search.
 *
 * The browser submits semantic source/value pairs. Elasticsearch paths are always resolved
 * here so arbitrary mapping paths can never enter the stored configuration.
 */
class XFacets_Search_Field_Registry {

	/** Analyzed full-text matching with the documented typo tolerance. */
	const MATCH_TEXT = 'text';

	/** Whole-value equality on the normalized keyword subfield. */
	const MATCH_EXACT = 'exact';

	/** Whole-value prefix on the normalized keyword subfield. */
	const MATCH_PREFIX = 'prefix';

	/** @var object|null Product indexable used to validate meta keys. */
	private $product_indexable;

	/**
	 * @param object|null $product_indexable Optional injectable indexable for focused tests.
	 */
	public function __construct( $product_indexable = null ) {
		$this->product_indexable = $product_indexable;
	}

	/**
	 * Sources exposed to the Fields editor.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_sources() {
		$sources = array(
			array(
				'value'      => XFacets_Enum_Facet_Source::POST_CONTENT,
				'label'      => __( 'WordPress field', 'xfacets' ),
				'value_mode' => 'select',
				'matches'    => array( self::MATCH_TEXT ),
			),
			array(
				'value'      => XFacets_Enum_Facet_Source::META_FIELD,
				'label'      => __( 'Meta field', 'xfacets' ),
				'value_mode' => 'input',
				'matches'    => self::get_match_ids(),
			),
			array(
				'value'      => XFacets_Enum_Facet_Source::TAXONOMY,
				'label'      => __( 'Taxonomy', 'xfacets' ),
				'value_mode' => 'select',
				'matches'    => self::get_match_ids(),
			),
			array(
				'value'      => XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE,
				'label'      => __( 'Product attribute', 'xfacets' ),
				'value_mode' => 'select',
				'matches'    => self::get_match_ids(),
			),
		);

		/**
		 * Filters the semantic search-field sources offered by the Fields editors.
		 *
		 * Read when the Search Bar and Search facet editors load in wp-admin. The result is cast to a
		 * list. A source added here also needs `xfacets_validate_search_field`,
		 * `xfacets_resolve_search_field_es_path` and `xfacets_resolve_search_field_wp_descriptor`
		 * callbacks, otherwise it is rejected on save and cannot resolve at query time.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend none
		 * @xfacets-surface admin
		 * @xfacets-source-since 0.1.0 39038d81
		 *
		 * @param array                          $sources  Source definitions (`value`, `label`, `value_mode`, `matches`).
		 * @param \XFacets_Search_Field_Registry $registry Registry.
		 * @return array Source definitions.
		 */
		return array_values( (array) apply_filters( 'xfacets_search_field_sources', $sources, $this ) );
	}

	/**
	 * Values allowed for a source. Meta values are entered directly by the administrator.
	 *
	 * @param string $source Semantic source identifier.
	 * @return array<int, array<string, string>>
	 */
	public function get_values( $source ) {
		switch ( $source ) {
			case XFacets_Enum_Facet_Source::POST_CONTENT:
				$values = array(
					$this->value_item( 'post_title', __( 'Title', 'xfacets' ), 'post_title', self::get_match_ids() ),
					$this->value_item( 'post_excerpt', __( 'Excerpt', 'xfacets' ), 'post_excerpt', array( self::MATCH_TEXT ) ),
					$this->value_item( 'post_content', __( 'Content', 'xfacets' ), 'post_content', array( self::MATCH_TEXT ) ),
				);
				break;

			case XFacets_Enum_Facet_Source::TAXONOMY:
				$values = $this->get_taxonomy_values();
				break;

			case XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE:
				$values = $this->get_attribute_values();
				break;

			case XFacets_Enum_Facet_Source::META_FIELD:
			default:
				$values = array();
				break;
		}

		/**
		 * Filters the selectable values of one search-field source in the Fields editors.
		 *
		 * Read in wp-admin when the editors build their value catalogue. Meta fields have no list: their
		 * key is typed by the administrator. The result is cast to a list.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend none
		 * @xfacets-surface admin
		 * @xfacets-source-since 0.1.0 39038d81
		 *
		 * @param array                          $values   Value definitions.
		 * @param string                         $source   Semantic source identifier.
		 * @param \XFacets_Search_Field_Registry $registry Registry.
		 * @return array Value definitions.
		 */
		return array_values( (array) apply_filters( 'xfacets_search_field_source_values', $values, $source, $this ) );
	}

	/**
	 * Complete source/value catalog for the Vue bootstrap.
	 *
	 * @return array<string, array<int, array<string, string>>>
	 */
	public function get_values_catalog() {
		$catalog = array();
		foreach ( $this->get_sources() as $source ) {
			if ( empty( $source['value'] ) ) {
				continue;
			}
			$catalog[ $source['value'] ] = $this->get_values( $source['value'] );
		}

		return $catalog;
	}

	/**
	 * Matching modes in display order.
	 *
	 * @return string[]
	 */
	public static function get_match_ids() {
		return array( self::MATCH_TEXT, self::MATCH_EXACT, self::MATCH_PREFIX );
	}

	/**
	 * Matching modes with their editor labels.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function get_matches() {
		return array(
			array(
				'value'       => self::MATCH_TEXT,
				'label'       => __( 'Text', 'xfacets' ),
				'description' => __( 'Full-text match with typo tolerance.', 'xfacets' ),
			),
			array(
				'value'       => self::MATCH_EXACT,
				'label'       => __( 'Exact', 'xfacets' ),
				'description' => __( 'The whole value must equal the query, ignoring letter case.', 'xfacets' ),
			),
			array(
				'value'       => self::MATCH_PREFIX,
				'label'       => __( 'Prefix', 'xfacets' ),
				'description' => __( 'The whole value must start with the query, ignoring letter case.', 'xfacets' ),
			),
		);
	}

	/**
	 * Matching modes the product index supports for one field.
	 *
	 * Exact and Prefix need the normalized keyword subfield the managed mapping creates for the
	 * title, meta values and term names. Excerpt and content are analyzed text only, and an
	 * extension source has no keyword contract, so they support Text alone.
	 *
	 * @param string $source       Semantic source.
	 * @param string $source_value Semantic value.
	 * @return string[]
	 */
	public function get_supported_matches( $source, $source_value ) {
		switch ( (string) $source ) {
			case XFacets_Enum_Facet_Source::POST_CONTENT:
				return 'post_title' === $source_value ? self::get_match_ids() : array( self::MATCH_TEXT );
			case XFacets_Enum_Facet_Source::META_FIELD:
			case XFacets_Enum_Facet_Source::TAXONOMY:
			case XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE:
				return self::get_match_ids();
		}

		return array( self::MATCH_TEXT );
	}

	/**
	 * Validate a matching mode for one field. Unsupported combinations are rejected, never
	 * reinterpreted as Text.
	 *
	 * @param string $source       Semantic source.
	 * @param string $source_value Semantic value.
	 * @param mixed  $match        Requested matching mode.
	 * @return true|WP_Error
	 */
	public function validate_match( $source, $source_value, $match ) {
		if ( ! is_string( $match ) || ! in_array( $match, self::get_match_ids(), true ) ) {
			return new WP_Error( 'invalid_search_field_match', __( 'Choose Text, Exact or Prefix matching.', 'xfacets' ) );
		}
		if ( ! in_array( $match, $this->get_supported_matches( $source, $source_value ), true ) ) {
			return new WP_Error( 'unsupported_search_field_match', __( 'This field supports Text matching only.', 'xfacets' ) );
		}

		return true;
	}

	/**
	 * Trim and lowercase a query for an Exact or Prefix comparison. Hyphens, dots and other
	 * punctuation are kept. Elasticsearch additionally applies the keyword subfield's own
	 * lowercase + ASCII-folding normalizer to `term` and `prefix` values, so accents fold the
	 * same way as at index time.
	 *
	 * @param string $value Query text.
	 * @return string
	 */
	public static function normalize_strict_value( $value ) {
		$value = trim( (string) $value );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/**
	 * Validate one semantic source/value pair.
	 *
	 * @param string $source       Semantic source.
	 * @param string $source_value Semantic value.
	 * @return true|WP_Error
	 */
	public function validate( $source, $source_value ) {
		$source       = (string) $source;
		$source_value = (string) $source_value;

		if ( '' === $source_value ) {
			return new WP_Error( 'empty_source_value', __( 'Choose a source value.', 'xfacets' ) );
		}

		switch ( $source ) {
			case XFacets_Enum_Facet_Source::POST_CONTENT:
				return in_array( $source_value, array( 'post_title', 'post_excerpt', 'post_content' ), true )
					? true
					: new WP_Error( 'invalid_post_field', __( 'The WordPress field is not searchable.', 'xfacets' ) );

			case XFacets_Enum_Facet_Source::META_FIELD:
				return $this->validate_meta_key( $source_value );

			case XFacets_Enum_Facet_Source::TAXONOMY:
				return $this->contains_value( $this->get_taxonomy_values(), $source_value )
					? true
					: new WP_Error( 'invalid_taxonomy', __( 'The taxonomy is not available for indexed products.', 'xfacets' ) );

			case XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE:
				return $this->contains_value( $this->get_attribute_values(), $source_value )
					? true
					: new WP_Error( 'invalid_product_attribute', __( 'The product attribute is not available for indexed products.', 'xfacets' ) );
		}

		$sanitized_source = sanitize_key( $source );
		$sanitized_value  = sanitize_text_field( $source_value );
		if ( '' === $sanitized_source || $sanitized_source !== $source || '' === $sanitized_value || $sanitized_value !== $source_value ) {
			return new WP_Error( 'invalid_search_field_source', __( 'The selected source cannot be used for full-text search.', 'xfacets' ) );
		}

		/**
		 * Filters the validation result of a search field whose source is not built in.
		 *
		 * Reached only for sources the registry does not know, whenever a field is validated: on save in
		 * wp-admin and while fields are resolved for queries and suggestions. Only `true` or a `WP_Error`
		 * is accepted; any other return rejects the field.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend none
		 * @xfacets-surface admin,page,rest
		 * @xfacets-source-since 0.1.0 39038d81
		 *
		 * @param null                           $result       Always null.
		 * @param string                         $source       Semantic source identifier.
		 * @param string                         $source_value Source value.
		 * @param \XFacets_Search_Field_Registry $registry     Registry.
		 * @return true|\WP_Error|null True to accept, a WP_Error to reject with a message.
		 */
		$extension_result = apply_filters( 'xfacets_validate_search_field', null, $source, $source_value, $this );
		if ( true === $extension_result || is_wp_error( $extension_result ) ) {
			return $extension_result;
		}

		return new WP_Error( 'invalid_search_field_source', __( 'The selected source cannot be used for full-text search.', 'xfacets' ) );
	}

	/**
	 * Resolve a validated source/value pair to its deterministic Elasticsearch path.
	 *
	 * Text resolves to the analyzed field. Exact and Prefix resolve to its `sortable` keyword
	 * subfield, which the managed `products-v1` mapping indexes with a lowercase + ASCII-folding
	 * normalizer and without tokenization, so punctuation such as `-` and `.` is preserved.
	 *
	 * @param string $source       Semantic source.
	 * @param string $source_value Semantic value.
	 * @param string $match        Matching mode.
	 * @return string|WP_Error
	 */
	public function resolve_es_path( $source, $source_value, $match = self::MATCH_TEXT ) {
		$valid = $this->validate( $source, $source_value );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$valid = $this->validate_match( $source, $source_value, $match );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		if ( self::MATCH_TEXT !== $match ) {
			switch ( $source ) {
				case XFacets_Enum_Facet_Source::POST_CONTENT:
					return $source_value . '.sortable';
				case XFacets_Enum_Facet_Source::META_FIELD:
					return 'meta.' . $source_value . '.value.sortable';
				case XFacets_Enum_Facet_Source::TAXONOMY:
				case XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE:
					return 'post_tax.' . $source_value . '.name.sortable';
			}
		}

		switch ( $source ) {
			case XFacets_Enum_Facet_Source::POST_CONTENT:
				return $source_value;
			case XFacets_Enum_Facet_Source::META_FIELD:
				return 'meta.' . $source_value . '.value';
			case XFacets_Enum_Facet_Source::TAXONOMY:
			case XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE:
				return 'post_tax.' . $source_value . '.name';
		}

		/**
		 * Filters the managed-index field path of a search field whose source is not built in.
		 *
		 * Reached only for extension sources that passed validation, when managed queries and
		 * suggestions resolve their fields. Any non-empty string is accepted as the path; there is no path
		 * allowlist, and the gateway's Query DSL policy is the only bound. An empty or non-string result
		 * leaves the field unresolved.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend managed
		 * @xfacets-surface page,rest
		 * @xfacets-source-since 0.1.0 39038d81
		 *
		 * @param string                         $path         Field path. Default empty.
		 * @param string                         $source       Semantic source identifier.
		 * @param string                         $source_value Source value.
		 * @param \XFacets_Search_Field_Registry $registry     Registry.
		 * @return string Field path.
		 */
		$path = apply_filters( 'xfacets_resolve_search_field_es_path', '', $source, $source_value, $this );

		return is_string( $path ) && '' !== $path
			? $path
			: new WP_Error( 'unresolved_search_field', __( 'The search field has no Elasticsearch mapping contract.', 'xfacets' ) );
	}

	/**
	 * Describe the equivalent WordPress corpus for the later fallback integration.
	 *
	 * @param string $source       Semantic source.
	 * @param string $source_value Semantic value.
	 * @return array|WP_Error
	 */
	public function resolve_wp_descriptor( $source, $source_value ) {
		$valid = $this->validate( $source, $source_value );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		switch ( $source ) {
			case XFacets_Enum_Facet_Source::POST_CONTENT:
				return array(
					'type'  => 'post_field',
					'field' => $source_value,
				);
			case XFacets_Enum_Facet_Source::META_FIELD:
				return array(
					'type' => 'meta',
					'key'  => $source_value,
				);
			case XFacets_Enum_Facet_Source::TAXONOMY:
			case XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE:
				return array(
					'type'     => 'taxonomy',
					'taxonomy' => $source_value,
				);
		}

		/**
		 * Filters the WordPress fallback descriptor of a search field whose source is not built in.
		 *
		 * Reached only for extension sources that passed validation, when the WordPress fallback resolves
		 * its keyword fields. A non-array result leaves the field unresolved; descriptor types and modes
		 * are validated again when the SQL is built, and unknown types are skipped.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend wordpress
		 * @xfacets-surface page,rest
		 * @xfacets-source-since 0.1.0 39038d81
		 *
		 * @param null                           $descriptor   Always null.
		 * @param string                         $source       Semantic source identifier.
		 * @param string                         $source_value Source value.
		 * @param \XFacets_Search_Field_Registry $registry     Registry.
		 * @return array|null Descriptor.
		 */
		$descriptor = apply_filters( 'xfacets_resolve_search_field_wp_descriptor', null, $source, $source_value, $this );

		return is_array( $descriptor )
			? $descriptor
			: new WP_Error( 'unresolved_wp_search_field', __( 'The search field has no WordPress fallback contract.', 'xfacets' ) );
	}

	/**
	 * Stable derived key used for duplicate detection.
	 *
	 * @param string $source       Semantic source.
	 * @param string $source_value Semantic value.
	 * @return string
	 */
	public function get_field_key( $source, $source_value ) {
		return (string) $source . ':' . (string) $source_value;
	}

	/**
	 * Convert canonical Text field rows to Elasticsearch `path^weight` expressions.
	 *
	 * Exact and Prefix rows are rejected: they never join a full-text `multi_match`.
	 *
	 * @param array $fields Canonical field rows; every row must use Text matching.
	 * @return array|WP_Error
	 */
	public function to_es_fields( $fields ) {
		$result = array();
		foreach ( (array) $fields as $field ) {
			$match = $field['match'] ?? self::MATCH_TEXT;
			$path  = self::MATCH_TEXT === $match
				? $this->resolve_es_path( $field['source'] ?? '', $field['source_value'] ?? '' )
				: new WP_Error( 'strict_search_field', __( 'Only Text fields can be combined into a full-text query.', 'xfacets' ) );
			if ( is_wp_error( $path ) ) {
				return $path;
			}
			$result[] = $path . '^' . $this->format_weight( $field['weight'] ?? 1 );
		}

		return $result;
	}

	/**
	 * Convert canonical rows to descriptors consumed by the WordPress SQL fallback.
	 *
	 * Weights are preserved for diagnostics, but the fallback deliberately does not attempt
	 * to reproduce Elasticsearch relevance scoring. The matching mode is carried so the fallback
	 * keeps Exact and Prefix strict instead of widening them to word search.
	 *
	 * @param array $fields Canonical field rows.
	 * @return array|WP_Error
	 */
	public function to_wp_descriptors( $fields ) {
		$result = array();
		foreach ( (array) $fields as $field ) {
			$descriptor = $this->resolve_wp_descriptor( $field['source'] ?? '', $field['source_value'] ?? '' );
			if ( is_wp_error( $descriptor ) ) {
				return $descriptor;
			}

			$match = $field['match'] ?? self::MATCH_TEXT;
			$valid = $this->validate_match( $field['source'] ?? '', $field['source_value'] ?? '', $match );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}

			$descriptor['weight'] = (float) ( $field['weight'] ?? 1 );
			$descriptor['match']  = $match;
			$result[]             = $descriptor;
		}

		return $result;
	}

	/** Validate a meta key through the exact write-side indexer contract. */
	private function validate_meta_key( $meta_key ) {
		if ( ! preg_match( '/^[A-Za-z0-9_-]+$/', $meta_key ) ) {
			return new WP_Error( 'invalid_meta_key_format', __( 'The meta key contains characters that cannot be mapped safely.', 'xfacets' ) );
		}

		$indexable = $this->get_product_indexable();
		if ( ! is_object( $indexable ) || ! method_exists( $indexable, 'prepare_meta' ) ) {
			return new WP_Error( 'missing_meta_contract', __( 'The product meta indexing contract is unavailable.', 'xfacets' ) );
		}

		$prepared = $indexable->prepare_meta( array( $meta_key => array( 'xfacets-probe' ) ) );
		if ( ! array_key_exists( $meta_key, $prepared ) ) {
			return new WP_Error( 'meta_key_not_indexable', __( 'The meta key is protected, denied, or not indexed.', 'xfacets' ) );
		}

		return true;
	}

	/** @return object|null */
	private function get_product_indexable() {
		if ( null === $this->product_indexable && function_exists( 'xfacets_factory_create_indexable' ) ) {
			$this->product_indexable = xfacets_factory_create_indexable( 'Product' );
		}

		return $this->product_indexable;
	}

	/** @return array<int, array<string, string>> */
	private function get_taxonomy_values() {
		$values     = array();
		$taxonomies = function_exists( 'get_object_taxonomies' ) ? get_object_taxonomies( 'product', 'objects' ) : array();
		$excluded   = array( 'product_type', 'product_visibility', 'product_specifications' );

		foreach ( (array) $taxonomies as $taxonomy => $object ) {
			$name = is_object( $object ) && ! empty( $object->name ) ? $object->name : (string) $taxonomy;
			if ( '' === $name || str_starts_with( $name, 'pa_' ) || in_array( $name, $excluded, true ) ) {
				continue;
			}
			$label    = is_object( $object ) && ! empty( $object->labels->singular_name ) ? $object->labels->singular_name : $name;
			$values[] = $this->value_item( $name, $label, 'post_tax.' . $name . '.name' );
		}

		return $this->sort_values( $values );
	}

	/** @return array<int, array<string, string>> */
	private function get_attribute_values() {
		$values     = array();
		$attributes = function_exists( 'wc_get_attribute_taxonomies' ) ? wc_get_attribute_taxonomies() : array();

		foreach ( (array) $attributes as $attribute ) {
			$name = is_object( $attribute ) ? (string) ( $attribute->attribute_name ?? '' ) : (string) ( $attribute['attribute_name'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			$taxonomy = function_exists( 'wc_attribute_taxonomy_name' ) ? wc_attribute_taxonomy_name( $name ) : 'pa_' . $name;
			$label    = is_object( $attribute ) ? (string) ( $attribute->attribute_label ?? $name ) : (string) ( $attribute['attribute_label'] ?? $name );
			$values[] = $this->value_item( $taxonomy, $label, 'post_tax.' . $taxonomy . '.name' );
		}

		return $this->sort_values( $values );
	}

	/** @return array<string, mixed> */
	private function value_item( $value, $label, $es_path, $matches = null ) {
		$item = array(
			'value'   => (string) $value,
			'label'   => (string) $label,
			'es_path' => (string) $es_path,
		);
		if ( null !== $matches ) {
			$item['matches'] = $matches;
		}

		return $item;
	}

	/** @return bool */
	private function contains_value( $items, $value ) {
		foreach ( $items as $item ) {
			if ( isset( $item['value'] ) && $value === $item['value'] ) {
				return true;
			}
		}

		return false;
	}

	/** @return array */
	private function sort_values( $values ) {
		usort(
			$values,
			static function ( $left, $right ) {
				return strcasecmp( $left['label'], $right['label'] );
			}
		);

		return $values;
	}

	/** @return string */
	private function format_weight( $weight ) {
		$formatted = rtrim( rtrim( number_format( (float) $weight, 4, '.', '' ), '0' ), '.' );

		return '' === $formatted ? '0' : $formatted;
	}
}
