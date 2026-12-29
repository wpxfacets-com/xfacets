<?php
/**
 * Refinement list (checkbox) facet.
 *
 * @package XFacets/Models/Facets
 */

namespace XFacets\Models\Facets;

use XFacets\Enums\XFacets_Enum_Facet_Source;
use XFacets\Enums\XFacets_Enum_Facet_Source_Value;
use XFacets\Models\CacheServers\XFacets_Cache_Server_Res;

defined( 'ABSPATH' ) || exit;

/**
 * A multi-select checkbox facet (taxonomy terms, product attributes, meta values, …).
 * `On Sale`/`Favorites`/`Stock` sources are special-cased to a single "Yes" option
 * instead of listing individual term values: each is one boolean state, and the
 * aggregation for them comes back as a `0`/`1` bucket that has no WordPress term to
 * resolve against.
 *
 * @since 1.0.0
 */
class XFacets_Refinement_List_Facet extends XFacets_Facet {
	public $type = 'refinement-list';

	/**
	 * Build the list of selectable term values (with counts) from the Elasticsearch
	 * aggregation buckets. Already-selected values are added first (so they stay
	 * visible even at zero count), then the rest of the available terms.
	 *
	 * @param XFacets_Cache_Server_Res $server_result
	 *
	 * @return void
	 */
	public function set_facet_items( $server_result ) {

		$aggs = xfacets_map_cache_server_aggs_to_facet_counts( $this->get_slug(), $server_result->aggregations );

		$this->values         = array();
		$this->value_term_ids = array();

		if ( in_array( $this->get_source_value(), array( XFacets_Enum_Facet_Source_Value::ON_SALE, XFacets_Enum_Facet_Source_Value::FAVORITES, XFacets_Enum_Facet_Source_Value::STOCK ), true ) ) {
			if ( XFacets_Enum_Facet_Source_Value::FAVORITES === $this->get_source_value() ) {
				$count = $aggs['featured'] ?? 0;
			} else {
				// On-sale and stock both aggregate a boolean: Elasticsearch keys the bucket
				// `1`, the WP_Query fallback keys it `1` too, and `true` covers a response
				// read through `key_as_string`.
				$count = $aggs[1] ?? $aggs['true'] ?? 0;
			}

			$this->values[] = array(
				'slug'  => 'yes',
				'label' => __( 'Yes', 'xfacets' ),
				'count' => $count,
			);
		} else {
			$prefetched_terms = null;
			if ( function_exists( 'xfacets_resolve_facet_taxonomy' ) && function_exists( 'xfacets_load_tax_terms_by_slug' ) ) {
				$taxonomy = xfacets_resolve_facet_taxonomy( $this );
				if ( null !== $taxonomy ) {
					$slugs            = array_merge( $this->selected_values, $this->selected_values_excluded, array_keys( $aggs ) );
					$prefetched_terms = xfacets_load_tax_terms_by_slug( $taxonomy, $slugs );
				}
			}

			// First add the selected values.
			$this->set_facets_selected_values_counts( $aggs, $prefetched_terms );

			// Add rest of terms.
			// After we query the Server, we parse the server aggs slugs to wp slugs.
			// Keyed by slug like the selected values above, never appended: PHP turns numeric
			// slugs into integer keys, so an appended row could take the index of a later numeric
			// slug and hide it (with `1` selected, a `2` bucket vanished). Insertion order is kept.
			foreach ( $aggs as $key => $count ) {
				$term = xfacets_map_server_term_to_wp( $this, $key, $count, $prefetched_terms );
				if ( $term && ! isset( $this->values[ $term['slug'] ] ) ) {
					$this->values[ $term['slug'] ] = $this->take_term_identity( $term );
				}
			}

			// remove keys so it is an array.
			$this->values = array_values( $this->values );

			// WordPress term names can contain HTML entities, for example T&amp;S. Search the
			// readable label the shopper types, while leaving meta values and slugs literal.
			if ( $this->supports_value_search() && XFacets_Enum_Facet_Source::META_FIELD !== $this->get_source() ) {
				foreach ( $this->values as $index => $value ) {
					$this->values[ $index ]['label'] = html_entity_decode( (string) $value['label'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
			}
		}
	}
}
