<?php
/**
 * Automatic taxonomy suggestions.
 *
 * @package XFacets/Search
 */
defined( 'ABSPATH' ) || exit;

/** Suggests public taxonomy destinations for term names and clear product matches. */
class XFacets_Search_Taxonomy_Provider {
	/**
	 * @param string $value Text.
	 * @return string
	 */
	public static function normalize_text( $value ) {
		$value = remove_accents( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value ) : strtolower( $value );
	}

	/**
	 * @param array  $rows Term identities and labels; product totals are deliberately absent.
	 * @param string $query Query.
	 * @param int    $limit Limit.
	 * @return array
	 */
	public static function match_rows( $rows, $query, $limit ) {
		$query  = self::normalize_text( trim( $query ) );
		$result = array();
		foreach ( $rows as $row ) {
			$name = self::normalize_text( $row['label'] );
			$rank = '' === $query || $name === $query ? 0 : ( str_starts_with( $name, $query ) ? 1 : ( str_contains( $name, $query ) ? 2 : 99 ) );
			if ( $rank < 99 ) {
				$result[] = array(
					'term_id' => $row['term_id'],
					'label'   => $row['label'],
					'_rank'   => $rank,
					'_name'   => $name,
				);
			}
		}
		usort(
			$result,
			static function ( $a, $b ) {
				return ( $a['_rank'] <=> $b['_rank'] ) ?: strcmp( $a['_name'], $b['_name'] ) ?: ( $a['term_id'] <=> $b['term_id'] );
			}
		);
		return array_map(
			static function ( $row ) {
				unset( $row['_rank'], $row['_name'] );
				return $row;
			},
			array_slice( $result, 0, $limit )
		);
	}

	/**
	 * @param string $query Query.
	 * @param string $language Canonical language.
	 * @param array  $runtime Runtime.
	 * @param array  $products Published product suggestions in gateway order.
	 * @return array
	 */
	public function suggest( $query, $language, $runtime, $products = array() ) {
		$groups     = $runtime['taxonomy_groups'] ?? array();
		$show_match = '' !== $query && ! empty( $products ) && function_exists( 'wc_get_product_id_by_sku' );
		if ( ( empty( $groups ) && ! $show_match ) || ( '' !== $query && ( function_exists( 'mb_strlen' ) ? mb_strlen( $query ) : strlen( $query ) ) < $runtime['minimum_characters'] ) ) {
			return array();
		}
		$adapter = xfacets_get_catalog_language_adapter();
		if ( is_wp_error( $adapter ) ) {
			return array();
		}
		$result   = array();
		$resolver = new XFacets_Search_Taxonomy_Destination();
		foreach ( $groups as $index => $group ) {
			if ( ! $group['enabled'] || ( '' === $query && ! $group['show_on_focus'] ) ) {
				continue;
			}
			$facet       = 'filtered' === $group['destination'] ? XFacets_Search_Taxonomy_Groups::facet( $group['facet_id'], $group['taxonomy'] ) : null;
			$descendants = is_taxonomy_hierarchical( $group['taxonomy'] ) && ( 'archive' === $group['destination'] || ( $facet && $facet->get_include_descendants() ) );
			$rows        = $this->snapshot( $group['taxonomy'], $language, $adapter );
			$items       = array();
			foreach ( self::match_rows( $rows, $query, count( $rows ) ) as $row ) {
				$term = get_term( $row['term_id'], $group['taxonomy'] );
				if ( ! $term || is_wp_error( $term ) ) {
					continue;
				}
				$url = $resolver->resolve( $group, $term, $language );
				if ( '' !== $url && $this->has_product( $term, $language, $adapter, $descendants ) ) {
					$items[] = array_merge(
						$row,
						array(
							'kind'     => 'taxonomy',
							'taxonomy' => $group['taxonomy'],
							'url'      => $url,
						)
					);
				}
				if ( count( $items ) >= $group['limit'] ) {
					break;
				}
			}
			if ( $items ) {
				$result[] = array(
					'id'    => 'taxonomy-' . $index,
					'title' => $group['title'],
					'items' => $items,
				);
			}
		}
		if ( $show_match ) {
			$matched_term = $this->matched_product_category( $query, $language, $adapter, $products );
			if ( $matched_term ) {
				$match_group = $this->matched_category_group( $matched_term, $language, $groups, $result, $resolver );
				if ( $match_group ) {
					array_unshift( $result, $match_group );
				}
			}
		}
		return $result;
	}

	/**
	 * Require a suggested product with an exact WooCommerce SKU or a complete model-like phrase in its title.
	 *
	 * @param string $query Search input.
	 * @param string $language Canonical catalog language.
	 * @param string $adapter Catalog language adapter.
	 * @param array  $products Published product suggestion rows.
	 * @return WP_Term|null
	 */
	private function matched_product_category( $query, $language, $adapter, $products ) {
		$sku_id    = (int) wc_get_product_id_by_sku( $query );
		$phrase    = preg_match( '/\p{L}/u', $query ) && preg_match( '/\p{N}/u', $query )
			? '/(?<![\p{L}\p{N}])' . preg_quote( $query, '/' ) . '(?![\p{L}\p{N}]|[-.\/][\p{L}\p{N}])/iu'
			: null;
		$selected  = null;
		$ambiguous = false;

		foreach ( $products as $row ) {
			$id = (int) $row['id'];
			if ( $id !== $sku_id && ( ! $phrase || ! $this->title_contains_model( $row['title'], $phrase ) ) ) {
				continue;
			}
			$product = wc_get_product( $id );
			if ( ! $product || $product->get_parent_id() || 'publish' !== $product->get_status()
				|| 'visible' !== $product->get_catalog_visibility() || '' !== get_post_field( 'post_password', $id, 'raw' )
				|| ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) && ! $product->is_in_stock() ) ) {
				continue;
			}
			$languages = xfacets_get_catalog_product_languages( $id, $adapter );
			if ( is_wp_error( $languages ) || array( $language ) !== array_values( array_unique( array_map( 'xfacets_normalize_catalog_language', (array) $languages ) ) ) ) {
				continue;
			}

			// WooCommerce's lookup can match via database collation. Verify the SKU before using it.
			if ( $sku_id === $id && 0 === strcasecmp( $query, trim( $product->get_sku() ) ) ) {
				return $this->most_specific_category( $id, $language, $adapter );
			}
			if ( ! $phrase || ! $this->title_contains_model( $product->get_name(), $phrase ) ) {
				continue;
			}

			$term = $this->most_specific_category( $id, $language, $adapter );
			if ( ! $term || ( $selected && $selected->term_id !== $term->term_id ) ) {
				$ambiguous = true;
			}
			$selected = $term;
		}

		return $ambiguous ? null : $selected;
	}

	/**
	 * @param string $title Product title.
	 * @param string $phrase Complete model phrase pattern.
	 * @return bool
	 */
	private function title_contains_model( $title, $phrase ) {
		$title = preg_replace( '/\s+/u', ' ', html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) );
		return is_string( $title ) && 1 === preg_match( $phrase, $title );
	}

	/**
	 * Prefer the unique deepest assigned category on the product.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $language Canonical catalog language.
	 * @param string $adapter Catalog language adapter.
	 * @return WP_Term|null
	 */
	private function most_specific_category( $product_id, $language, $adapter ) {
		$terms = get_the_terms( $product_id, 'product_cat' );
		if ( ! is_array( $terms ) ) {
			return null;
		}

		$default_id = (int) get_option( 'default_product_cat' );
		$deepest    = array();
		$max_depth  = -1;
		foreach ( $terms as $term ) {
			if ( $default_id === $term->term_id || ! $this->category_in_language( $term, $language, $adapter ) ) {
				continue;
			}
			$depth = count( get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) );
			if ( $depth > $max_depth ) {
				$deepest   = array();
				$max_depth = $depth;
			}
			if ( $depth === $max_depth ) {
				$deepest[] = $term;
			}
		}
		return 1 === count( $deepest ) ? $deepest[0] : null;
	}

	/**
	 * Honor translated taxonomy assignments while allowing taxonomies shared across languages.
	 *
	 * @param WP_Term $term Category.
	 * @param string  $language Canonical catalog language.
	 * @param string  $adapter Catalog language adapter.
	 * @return bool
	 */
	private function category_in_language( $term, $language, $adapter ) {
		if ( 'polylang' === $adapter && function_exists( 'pll_get_term_language' )
			&& function_exists( 'pll_is_translated_taxonomy' ) && pll_is_translated_taxonomy( 'product_cat' ) ) {
			$term_language = pll_get_term_language( $term->term_id, 'slug' );
			return is_string( $term_language ) && $language === xfacets_normalize_catalog_language( $term_language );
		}
		if ( 'wpml' === $adapter ) {
			$context = xfacets_get_current_catalog_language_context( $adapter );
			return ! is_wp_error( $context ) && $term->term_id === (int) apply_filters(
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
				'wpml_object_id',
				$term->term_id,
				'product_cat',
				false,
				$context['provider_language']
			);
		}
		return true;
	}

	/**
	 * @param WP_Term                             $term Matched category.
	 * @param string                              $language Canonical catalog language.
	 * @param array                               $groups Configured groups.
	 * @param array                               $suggestions Resolved taxonomy suggestions.
	 * @param XFacets_Search_Taxonomy_Destination $resolver Destination resolver.
	 * @return array|null
	 */
	private function matched_category_group( $term, $language, $groups, $suggestions, $resolver ) {
		foreach ( $suggestions as $group ) {
			if ( in_array( $term->term_id, array_column( $group['items'], 'term_id' ), true ) ) {
				return null;
			}
		}

		$title       = $this->matched_category_title();
		$destination = array(
			'title'         => $title,
			'taxonomy'      => 'product_cat',
			'enabled'       => true,
			'limit'         => 1,
			'destination'   => 'archive',
			'facet_id'      => 0,
			'show_on_focus' => false,
		);
		foreach ( $groups as $group ) {
			if ( $group['enabled'] && 'product_cat' === $group['taxonomy'] ) {
				$destination = $group;
				break;
			}
		}

		$url = $resolver->resolve( $destination, $term, $language );
		if ( '' === $url ) {
			return null;
		}

		return array(
			'id'    => 'matched-product-category',
			'title' => $title,
			'items' => array(
				array(
					'term_id'  => $term->term_id,
					'label'    => $term->name,
					'kind'     => 'taxonomy',
					'taxonomy' => 'product_cat',
					'url'      => $url,
				),
			),
		);
	}

	/**
	 * Resolve the heading in the storefront language even when REST boots in the site locale.
	 *
	 * @return string
	 */
	private function matched_category_title() {
		$locale   = function_exists( 'xfacets_get_current_catalog_locale' ) ? xfacets_get_current_catalog_locale() : '';
		$switched = is_string( $locale ) && '' !== $locale && determine_locale() !== $locale && switch_to_locale( $locale );
		try {
			return __( 'Category for this match', 'xfacets' );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Cache term names only, never a product catalogue scan or computed totals.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $language Language.
	 * @param string $adapter Adapter.
	 * @return array
	 */
	private function snapshot( $taxonomy, $language, $adapter ) {
		$key      = 'xfacets_taxonomy_' . md5( wp_json_encode( array( $taxonomy, $language, $adapter ) ) );
		$revision = XFacets_Search_Taxonomy_Cache::revision();
		$cached   = get_transient( $key );
		if ( is_array( $cached ) && $revision === $cached['revision'] ) {
			return $cached['rows'];
		}
		$args = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
		);
		if ( 'polylang' === $adapter ) {
			$args['lang'] = $language;
		}
		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		$rows = array_map(
			static function ( $term ) {
				return array(
					'term_id' => (int) $term->term_id,
					'label'   => $term->name,
				);
			},
			$terms
		);
		if ( $revision !== XFacets_Search_Taxonomy_Cache::revision() ) {
			return array();
		}
		set_transient(
			$key,
			array(
				'revision' => $revision,
				'rows'     => $rows,
			),
			300
		);
		return $rows;
	}

	/**
	 * Cache one boolean per candidate/language/policy, with no query text or growing revisions
	 * in the key. Stop at the first eligible root product; never request a total or hydrate
	 * every product. Native language queries normally need just one ID. If a custom attribution
	 * vetoes it, continue within this term only until a valid product or the end is reached.
	 *
	 * @param WP_Term $term Candidate.
	 * @param string  $language Language.
	 * @param string  $adapter Adapter.
	 * @param bool    $descendants Include child terms.
	 * @return bool
	 */
	private function has_product( $term, $language, $adapter, $descendants ) {
		$key      = 'xfacets_term_eligible_' . md5( wp_json_encode( array( $term->taxonomy, $term->term_id, $language, $adapter, $descendants ) ) );
		$revision = XFacets_Search_Taxonomy_Cache::revision();
		$cached   = get_transient( $key );
		if ( is_array( $cached ) && $revision === $cached['revision'] ) {
			return true === $cached['eligible'];
		}
		$args = array(
			'status'           => 'publish',
			'visibility'       => 'visible',
			'has_password'     => false,
			'limit'            => 1,
			'return'           => 'ids',
			'orderby'          => 'ID',
			'order'            => 'ASC',
			'paginate'         => false,
			'suppress_filters' => 'site' === $adapter,
			'tax_query'        => array(
				array(
					'taxonomy'         => $term->taxonomy,
					'field'            => 'term_id',
					'terms'            => array( $term->term_id ),
					'include_children' => $descendants,
				),
			),
		);
		if ( 'polylang' === $adapter ) {
			$args['lang'] = $language;
		}
		if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
			$args['tax_query'][] = array(
				'taxonomy' => 'product_visibility',
				'field'    => 'slug',
				'terms'    => array( 'outofstock' ),
				'operator' => 'NOT IN',
			);
		}
		$eligible = false;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
		$previous_language = 'wpml' === $adapter ? apply_filters( 'wpml_current_language', null ) : null;
		try {
			if ( 'wpml' === $adapter ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
				do_action( 'wpml_switch_language', $language );
			}
			$page = 1;
			do {
				$ids = wc_get_products( array_merge( $args, array( 'page' => $page++ ) ) );
				foreach ( $ids as $id ) {
					$languages = xfacets_get_catalog_product_languages( (int) $id, $adapter );
					if ( is_wp_error( $languages ) ) {
						continue;
					}
					$languages = array_values( array_unique( array_map( 'xfacets_normalize_catalog_language', (array) $languages ) ) );
					if ( array( $language ) === $languages ) {
						$eligible = true;
						break;
					}
				}
			} while ( ! $eligible && ! empty( $ids ) );
		} finally {
			if ( 'wpml' === $adapter ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
				do_action( 'wpml_switch_language', $previous_language );
			}
		}
		if ( $revision !== XFacets_Search_Taxonomy_Cache::revision() ) {
			return false;
		}
		set_transient(
			$key,
			array(
				'revision' => $revision,
				'eligible' => $eligible,
			),
			300
		);
		return $eligible;
	}
}
