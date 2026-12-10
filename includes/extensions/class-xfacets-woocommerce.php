<?php
/**
 * WooCommerce shop integration.
 *
 * @package XFacets/Extensions
 */

use XFacets\Models\XFacets_Page_Facets;

defined( 'ABSPATH' ) || exit;

/**
 * Wires XFacets into the WooCommerce shop archive: whitelists WC taxonomies/meta for
 * indexing, redirects the main shop query through `XFacets_Page_Facets` (`posts_pre_query`),
 * wraps the shop loop with the facet search results container, fixes pagination to use the
 * facet URL prefix, and keeps products in sync on WC product/comment (review) changes.
 */
class XFacets_Woocommerce {

	/**
	 * How many `.xfacets-search-results` wrappers are currently open.
	 *
	 * The opening and closing hooks fire from different places — `woocommerce_before_main_content`
	 * on the Shop archive, and the same action from inside the search-results template on a page.
	 * Deciding ownership independently in each would eventually produce an unbalanced div, which
	 * breaks the page rather than the feature. The close mirrors what the open actually did.
	 *
	 * @var int
	 */
	private static $wrapper_depth = 0;

	/** Active only while rendering the separate unknown-total ranking. */
	private static ?\XFacets\Models\XFacets_Submitted_Listing $submitted_listing = null;
	private static array $submitted_callbacks                                    = array();
	private static ?array $submitted_archive_context                             = null;

	/**
	 * Register all WooCommerce integration hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_before_shop_loop', array( __CLASS__, 'submitted_result_count' ), 20 );
		add_action( 'woocommerce_before_shop_loop', array( __CLASS__, 'submitted_ordering' ), 30 );
		add_action( 'woocommerce_after_shop_loop', array( __CLASS__, 'submitted_pagination' ), 10 );
		add_action( 'woocommerce_no_products_found', array( __CLASS__, 'submitted_empty_window' ), 10 );
		add_filter( 'template_include', array( __CLASS__, 'submitted_archive_template' ), 99 );
		add_filter( 'xfacets_sync_taxonomies', array( __CLASS__, 'whitelist_taxonomies' ), 10, 2 );
		add_filter( 'xfacets_allowed_meta_keys', array( __CLASS__, 'whitelist_meta_keys' ), 10, 2 );

		add_action( 'woocommerce_before_shop_loop', array( __CLASS__, 'woocommerce_before_shop_loop__add_sort_facet_to_orderby' ), 1 );

		add_action( 'woocommerce_before_main_content', array( __CLASS__, 'woocommerce_before_shop_loop__wrapper' ), 1 );
		add_action( 'woocommerce_after_main_content', array( __CLASS__, 'woocommerce_after_shop_loop__wrapper' ), 999 );
		add_action( 'woocommerce_before_shop_loop', array( __CLASS__, 'woocommerce_before_shop_loop__active_filters' ), 99 );

		// `woocommerce_before_shop_loop` only runs inside `if ( woocommerce_product_loop() )` in
		// archive-product.php, so a filter combination with zero results never printed the mount
		// point — leaving the shopper on a dead end with no way to see or clear what they had
		// selected. The two hooks are mutually exclusive, so this cannot render twice.
		add_action( 'woocommerce_no_products_found', array( __CLASS__, 'woocommerce_before_shop_loop__active_filters' ), 1 );

		// add_action( 'woocommerce_product_query', array( __CLASS__, 'wc_query' ), 999, 2 );
		add_filter( 'posts_pre_query', array( __CLASS__, 'posts_pre_query' ), 999, 2 );
		add_action( 'xfacets_after_page_facets_query', array( __CLASS__, 'set_woocommerce_loop_from_page_facets' ), 10, 1 );
		add_filter( 'woocommerce_pagination_args', array( __CLASS__, 'woocommerce_pagination_args' ), 10, 1 );

		add_action( 'woocommerce_update_product', array( __CLASS__, 'update_product__sync' ), 10, 2 );
		add_action( 'wp_insert_comment', array( __CLASS__, 'update_comment__sync' ), 10 );
		add_action( 'edit_comment', array( __CLASS__, 'update_comment__sync' ), 10 );
		add_action( 'transition_comment_status', array( __CLASS__, 'update_status_comment__sync' ), 10, 3 );

		add_action( 'trashed_comment', array( __CLASS__, 'update_comment__sync' ), 10 );
		add_action( 'deleted_comment', array( __CLASS__, 'update_comment__sync' ), 10 );

		add_action( 'added_comment_meta', array( __CLASS__, 'update_comment_meta__sync' ), 10, 2 );
		add_action( 'deleted_comment_meta', array( __CLASS__, 'update_comment_meta__sync' ), 10, 2 );
		add_action( 'updated_comment_meta', array( __CLASS__, 'update_comment_meta__sync' ), 10, 2 );
	}

	/**
	 * Index Woocommerce taxonomies
	 *
	 * @param   array $taxonomies Index taxonomies array.
	 * @param   array $post Post properties array.
	 * @since   1.0
	 * @return  array
	 */
	public static function whitelist_taxonomies( $taxonomies, $post ) {
		$woo_taxonomies = array();

		$product_type = get_taxonomy( 'product_type' );
		if ( false !== $product_type ) {
			$woo_taxonomies[] = $product_type;
		}

		$product_visibility = get_taxonomy( 'product_visibility' );
		if ( false !== $product_visibility ) {
			$woo_taxonomies[] = $product_visibility;
		}

		/**
		 * Note product_shipping_class, product_cat, and product_tag are already public. Make
		 * sure to index non-attribute taxonomies.
		 */
		$attribute_taxonomies = wc_get_attribute_taxonomies();

		if ( ! empty( $attribute_taxonomies ) ) {
			foreach ( $attribute_taxonomies as $tax ) {
				$name = wc_attribute_taxonomy_name( $tax->attribute_name );

				if ( ! empty( $name ) ) {
					if ( empty( $tax->attribute_ ) ) {
						$woo_taxonomies[] = get_taxonomy( $name );
					}
				}
			}
		}

		return array_merge( $taxonomies, $woo_taxonomies );
	}

	/**
	 * Index Woocommerce meta
	 *
	 * @param array                                        $metas      Existing allowed meta keys.
	 * @param XFacets\Indexables\XFacets_Product_Indexable $indexable
	 * @since   1.0
	 * @return  array
	 */
	public static function whitelist_meta_keys( $metas, $indexable ) {
		return array_unique(
			array_merge(
				$metas,
				array(
					'_product_attributes',
					'total_sales',
					'_downloadable',
					'_virtual',
					'_regular_price',
					'_sale_price',
					'_tax_status',
					'_tax_class',
					'_purchase_note',
					'_featured',
					'_weight',
					'_length',
					'_width',
					'_height',
					'_visibility',
					'_sku',
					'_sale_price_dates_from',
					'_sale_price_dates_to',
					'_price',
					'_sold_individually',
					'_manage_stock',
					'_backorders',
					'_stock',
					'_upsell_ids',
					'_crosssell_ids',
					'_stock_status',
					'_product_version',
					'_product_tabs',
					'_min_price',
					'_wc_average_rating',
					'_product_image_gallery',
					'_min_variation_price',
					'_max_variation_price',
					'_min_price_variation_id',
					'_max_price_variation_id',
					'_min_variation_regular_price',
					'_max_variation_regular_price',
					'_min_regular_price_variation_id',
					'_max_regular_price_variation_id',
					'_min_variation_sale_price',
					'_max_variation_sale_price',
					'_min_sale_price_variation_id',
					'_max_sale_price_variation_id',
					'_default_attributes',
					// Order/customer/billing/shipping keys are intentionally NOT indexed: they are
					// customer PII and have no place on a product search index that leaves the shop.
					'_variations_skus',
				)
			)
		);
	}

	/**
	 * Map the facet `sort` URL param onto WooCommerce's own `orderby` query var, so core's
	 * shop loop sorting dropdown reflects/drives the same sort xfacets uses.
	 *
	 * @return void
	 */
	public static function woocommerce_before_shop_loop__add_sort_facet_to_orderby() {
		if ( ! xfacets_owns_catalog_query() ) {
			return;
		}

		$prefix = xfacets_get_facet_prefix();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront catalog sort URL parameter.
		if ( isset( $_REQUEST[ $prefix . 'sort' ] ) && is_scalar( $_REQUEST[ $prefix . 'sort' ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront catalog sort URL parameter.
			$_GET['orderby'] = sanitize_text_field( wp_unslash( (string) $_REQUEST[ $prefix . 'sort' ] ) );
		}
	}

	/**
	 * Open the `.xfacets-search-results` wrapper div around the shop loop, so the whole
	 * product grid can be replaced wholesale by AJAX search responses.
	 *
	 * @return void
	 */
	public static function woocommerce_before_shop_loop__wrapper() {
		if ( ! xfacets_owns_catalog_query() ) {
			return;
		}

		++self::$wrapper_depth;
		echo '<div class="xfacets-search-results"><!-- xfacets-search-results-wrapper -->';
	}

	/**
	 * Close the wrapper opened by `woocommerce_before_shop_loop__wrapper()`.
	 *
	 * @return void
	 */
	public static function woocommerce_after_shop_loop__wrapper() {
		if ( self::$wrapper_depth < 1 ) {
			return;
		}

		--self::$wrapper_depth;
		echo '</div><!-- /xfacets-search-results-wrapper -->';
	}

	/**
	 * Print the "applied filters" Vue app mount point above the shop loop.
	 *
	 * @return void
	 */
	public static function woocommerce_before_shop_loop__active_filters() {
		if ( ! xfacets_owns_catalog_query() ) {
			return;
		}

		$filter_form = xfacets_get_filter_form( xfacets_get_default_filter_form_id() );

		$state = array(
			'form_id' => $filter_form->get_id(),
		);

		?>
		<div class="xfacets-applied-filters-app form-id-<?php echo esc_attr( (string) $filter_form->get_id() ); ?>" id="form-id-<?php echo esc_attr( (string) $filter_form->get_id() ); ?>" data-state="<?php echo esc_attr( (string) wp_json_encode( $state ) ); ?>"></div>
		<?php
	}



	/**
	 * Override the main shop wp_query and use the xfacets datastore.
	 *
	 * @param $posts
	 * @param $wp_query
	 *
	 * @return array|mixed
	 */
	public static function posts_pre_query( $posts, $wp_query ) {
		// The Shop archive only. `is_product_category()` used to be here and was wrong: this hook
		// short-circuits WP_Query entirely, so WooCommerce's `tax_query` for the queried term never
		// ran and the category archive returned the whole catalog. See `xfacets_owns_catalog_query()`.
		if ( ! $wp_query->is_main_query() || empty( $wp_query->query_vars['wc_query'] ) || ! xfacets_owns_catalog_query() ) {
			return $posts;
		}

		$page_facets = new XFacets_Page_Facets();
		$result      = $page_facets->query();
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && true === ( $data['submitted_listing'] ?? false ) ) {
				wp_die( esc_html__( 'Search is temporarily unavailable.', 'xfacets' ), esc_html__( 'Search unavailable', 'xfacets' ), array( 'response' => 503 ) );
			}
			return array();
		}

		if ( $result instanceof \XFacets\Models\XFacets_Submitted_Listing ) {
			self::$submitted_archive_context = self::begin_submitted_render( $result );
		}
		$products_ids = wp_list_pluck( $result->items, 'post_id' );
		if ( ! $result instanceof \XFacets\Models\XFacets_Submitted_Listing && class_exists( 'XFacets_Query_Debugger' ) ) {
			\XFacets_Query_Debugger::displaying( $result, 'page' );
		}

		add_action(
			'wp_head',
			function () use ( $result, $page_facets ) {
				/** This action is documented in includes/xfacets-shortcode-functions.php */
				do_action( 'xfacets_after_display_results', $result, $page_facets );
			},
			9999
		);

		return $products_ids;
	}

	/**
	 * $GLOBALS['woocommerce_loop'] is used by woocommerce for pagination and layout
	 *
	 * @param $result
	 *
	 * @return void
	 */
	public static function set_woocommerce_loop_from_page_facets( $result ) {
		if ( null !== self::$submitted_listing ) {
			return;
		}
		if ( is_wp_error( $result ) ) {
			return;
		}

		$page     = xfacets_get_requested_page();
		$per_page = xfacets_get_products_per_page();

		// if ( ! is_wp_error( $page_facets ) ) {
		// $products_ids = wp_list_pluck( $result->items, 'post_id' );
		// if ( ! empty( $products_ids ) ) {

		global $wp_query;
		$wp_query->found_posts    = $result->count;
		$wp_query->max_num_pages  = ceil( $result->count / $per_page );
		$wp_query->posts_per_page = $per_page;
		$wp_query->page           = $page;

		// Set up the loop.
		wc_setup_loop(
			array(
				'columns'                               => wc_get_default_products_per_row(), // get_option( 'woocommerce_catalog_columns' ) ?? 3,
				'name'                                  => 'products',
				'is_shortcode'                          => false,
				'is_search'                             => true,
				'is_paginated'                          => true,
				/** this loads woocommerce-pagination format @see woocommerce_pagination()*/
												'total' => $result->count,
				'total_pages'                           => ceil( $result->count / $per_page ),
				'per_page'                              => $per_page,
				'current_page'                          => $page,
			)
		);
	}

	/** Capture only the rendering state this mode changes, including nested callers. */
	public static function begin_submitted_render( ?\XFacets\Models\XFacets_Submitted_Listing $listing ): array {
		global $wp_query;
		$context = array(
			'listing'      => self::$submitted_listing,
			'callbacks'    => self::$submitted_callbacks,
			'loop_exists'  => array_key_exists( 'woocommerce_loop', $GLOBALS ),
			'post_exists'  => array_key_exists( 'post', $GLOBALS ),
			'post'         => $GLOBALS['post'] ?? null,
			'loop'         => $GLOBALS['woocommerce_loop'] ?? null,
			'query'        => $wp_query,
			'query_fields' => array(),
		);
		if ( is_object( $wp_query ) ) {
			$properties = get_object_vars( $wp_query );
			foreach ( array( 'found_posts', 'max_num_pages', 'posts_per_page', 'page' ) as $field ) {
				$context['query_fields'][ $field ] = array( array_key_exists( $field, $properties ), $properties[ $field ] ?? null );
			}
		}
		self::set_submitted_listing( $listing );
		return $context;
	}

	/** Restore the exact prior loop/query/mode and only the callbacks this mode changed. */
	public static function restore_submitted_render( array $context ): void {
		self::set_submitted_listing( $context['listing'] );
		self::$submitted_callbacks = $context['callbacks'];
		if ( $context['loop_exists'] ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restoring WooCommerce's core $woocommerce_loop global.
			$GLOBALS['woocommerce_loop'] = $context['loop'];
		} else {
			unset( $GLOBALS['woocommerce_loop'] );
		}
		if ( is_object( $context['query'] ) ) {
			foreach ( $context['query_fields'] as $field => $saved ) {
				if ( $saved[0] ) {
					$context['query']->{$field} = $saved[1];
				} else {
					unset( $context['query']->{$field} );
				}
			}
		}
		if ( $context['post_exists'] ) {
			$GLOBALS['post'] = $context['post']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		} else {
			unset( $GLOBALS['post'] );
		}
		$GLOBALS['wp_query'] = $context['query']; // Restore the caller's exact query reference after nested rendering.
	}

	/**
	 * Scope ordinary WooCommerce count callbacks away from an unknown catalogue total.
	 * Restore only callbacks that were present, including their original priority.
	 *
	 * @return \XFacets\Models\XFacets_Submitted_Listing|null Previous rendering context.
	 */
	private static function set_submitted_listing( ?\XFacets\Models\XFacets_Submitted_Listing $listing ) {
		$previous = self::$submitted_listing;
		if ( null === $previous && null !== $listing ) {
			foreach ( array(
				'woocommerce_result_count'     => 'woocommerce_before_shop_loop',
				'woocommerce_catalog_ordering' => 'woocommerce_before_shop_loop',
				'woocommerce_pagination'       => 'woocommerce_after_shop_loop',
				'wc_no_products_found'         => 'woocommerce_no_products_found',
			) as $callback => $hook ) {
				$priority = has_action( $hook, $callback );
				if ( false !== $priority ) {
					self::$submitted_callbacks[] = array( $hook, $callback, $priority );
					remove_action( $hook, $callback, $priority );
				}
			}
		} elseif ( null !== $previous && null === $listing ) {
			foreach ( self::$submitted_callbacks as $callback ) {
				add_action( $callback[0], $callback[1], $callback[2] );
			}
			self::$submitted_callbacks = array();
		}
		self::$submitted_listing = $listing;
		if ( null !== $listing ) {
			global $wp_query;
			if ( is_object( $wp_query ) ) {
				$wp_query->found_posts   = null;
				$wp_query->max_num_pages = 0;
			}
			wc_setup_loop(
				array(
					'name'         => 'products',
					'columns'      => wc_get_default_products_per_row(),
					'is_shortcode' => false,
					'is_search'    => true,
					'is_paginated' => true,
					'total'        => null,
					'total_pages'  => 0,
					'per_page'     => $listing->per_page,
					'current_page' => (int) ( $listing->submitted_search_offset / $listing->per_page ) + 1,
				)
			);
		}
		return $previous;
	}

	/** Select the existing plugin grid only for the explicitly composed Shop hybrid branch. */
	public static function submitted_archive_template( string $template ): string {
		return null !== self::$submitted_archive_context && null !== self::$submitted_listing
			? XFacets_ABSPATH . 'templates/woocommerce/archive-product-submitted.php' : $template;
	}

	/** Prepared public IDs for the archive wrapper; no template query or request access. */
	public static function submitted_archive_product_ids(): array {
		return null === self::$submitted_listing ? array() : wp_list_pluck( self::$submitted_listing->items, 'post_id' );
	}

	/** Close the top-level archive rendering context before returning to the theme footer. */
	public static function restore_submitted_archive(): void {
		if ( null !== self::$submitted_archive_context ) {
			self::restore_submitted_render( self::$submitted_archive_context );
			self::$submitted_archive_context = null;
		}
	}

	/** Whether the current template renders a window rather than a catalogue result. */
	public static function has_submitted_listing(): bool {
		return null !== self::$submitted_listing;
	}

	/** A candidate window is never presented as a catalogue match count. */
	public static function submitted_result_count(): void {
		if ( null === self::$submitted_listing ) {
			return;
		}
		echo '<p class="woocommerce-result-count xfacets-submitted-count">' . esc_html__( 'Search results. Catalogue total is unavailable.', 'xfacets' ) . '</p>';
	}

	/** Reuse WooCommerce's ordering template without requiring a fabricated positive total. */
	public static function submitted_ordering(): void {
		if ( null === self::$submitted_listing || ! array_filter( self::$submitted_callbacks, static fn( $row ) => 'woocommerce_catalog_ordering' === $row[1] ) ) {
			return;
		}
		$options = apply_filters(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce hook.
			'woocommerce_catalog_orderby',
			array(
				'menu_order' => __( 'Default sorting', 'xfacets' ),
				'popularity' => __( 'Sort by popularity', 'xfacets' ),
				'rating'     => __( 'Sort by average rating', 'xfacets' ),
				'date'       => __( 'Sort by latest', 'xfacets' ),
				'price'      => __( 'Sort by price: low to high', 'xfacets' ),
				'price-desc' => __( 'Sort by price: high to low', 'xfacets' ),
			)
		);
		$options = array_merge( array( 'relevance-desc' => __( 'Search relevance', 'xfacets' ) ), $options );
		unset( $options['menu_order'] );
		if ( ! wc_review_ratings_enabled() ) {
			unset( $options['rating'] );
		}
		// Core's template reads query fields from $_GET and names its select `orderby`.
		// This listing uses the existing prefixed sort/page parser, including without Vue.
		$prefix = xfacets_get_facet_prefix();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserving $_GET snapshot around WooCommerce orderby template render.
		$previous_get = $_GET;
		$fields       = array(
			'xfacets_q'      => self::$submitted_listing->expression,
			$prefix . 'page' => 1,
		);
		if ( '' !== self::$submitted_listing->lexical_facets->search_language ) {
			$fields['lang'] = self::$submitted_listing->lexical_facets->search_language;
		}
		$buffer_level = ob_get_level();
		ob_start();
		try {
			$_GET = wp_slash( $fields ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wc_get_template(
				'loop/orderby.php',
				array(
					'catalog_orderby_options' => $options,
					'orderby'                 => 'relevance-desc',
					'show_default_orderby'    => false,
					'use_label'               => false,
				)
			);
			$html = ob_get_clean();
		} finally {
			$_GET = $previous_get; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}
		}
		$select_pattern = '/(<select\b[^>]*\sname\s*=\s*)([\"\'])orderby\2(?=\s|>)/i';
		if ( 1 !== preg_match_all( $select_pattern, $html ) ) {
			wp_die( esc_html__( 'Search is temporarily unavailable.', 'xfacets' ), esc_html__( 'Search unavailable', 'xfacets' ), array( 'response' => 503 ) );
		}
		$rendered_select = preg_replace_callback(
			$select_pattern,
			static fn( $match ) => $match[1] . $match[2] . esc_attr( $prefix . 'sort' ) . $match[2],
			$html,
			1
		);
		echo $rendered_select; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Existing WooCommerce loop/orderby.php template output with escaped field name.
	}

	/** An empty retained window makes no claim about all relevant catalogue products. */
	public static function submitted_empty_window(): void {
		if ( null !== self::$submitted_listing ) {
			self::submitted_ordering();
			echo '<p class="woocommerce-info xfacets-submitted-empty">' . esc_html__( 'No products in this search window. Catalogue total is unavailable.', 'xfacets' ) . '</p>';
		}
	}

	/** Only links to slices retained in this bounded window; never native exact pagination. */
	public static function submitted_pagination(): void {
		$listing = self::$submitted_listing;
		if ( null === $listing ) {
			return;
		}
		$available = $listing->submitted_search['window']['available'];
		$pages     = (int) ceil( $available / $listing->per_page );
		if ( $pages < 2 ) {
			return;
		}
		$prefix      = xfacets_get_facet_prefix();
		$destination = xfacets_get_search_bar_results_page_status();
		$args        = array( 'xfacets_q' => $listing->expression );
		if ( '' !== $listing->lexical_facets->search_language ) {
			$args['lang'] = $listing->lexical_facets->search_language;
		}
		$sort = xfacets_get_requested_sort();
		if ( in_array( $sort, array( 'relevance', 'relevance-desc' ), true ) ) {
			$args[ $prefix . 'sort' ] = $sort;
		}
		$base = add_query_arg( $args, remove_query_arg( array( $prefix . 'page', $prefix . 'paged', 'rest_route', 'add-to-cart', '_wpnonce' ), $destination['url'] ) );
		// Core merges get_pagenum_link() query vars after the supplied base. Scope it too, so
		// stale f_page cannot override the target and REST links remain public page links.
		$public_base = static fn( $link ) => $base;
		add_filter( 'get_pagenum_link', $public_base, PHP_INT_MAX );
		try {
			$links = paginate_links(
				array(
					'base'      => add_query_arg( $prefix . 'paged', '%#%', $base ),
					'format'    => '',
					'current'   => (int) ( $listing->submitted_search_offset / $listing->per_page ) + 1,
					'total'     => $pages,
					'type'      => 'list',
					'prev_text' => __( 'Previous', 'xfacets' ),
					'next_text' => __( 'Next', 'xfacets' ),
				)
			);
		} finally {
			remove_filter( 'get_pagenum_link', $public_base, PHP_INT_MAX );
		}
		if ( is_string( $links ) ) {
			echo '<nav class="woocommerce-pagination xfacets-submitted-pagination" aria-label="' . esc_attr__( 'Search window pages', 'xfacets' ) . '">' . wp_kses_post( $links ) . '</nav>';
		}
	}

	/**
	 * Replace woocommerce pagination with our facet slug like [f_]page
	 *
	 * @param $args
	 *
	 * @return mixed
	 */
	public static function woocommerce_pagination_args( $args ) {
		// Rewriting the base on a listing this plugin does not serve breaks that listing's own
		// pagination: WordPress ignores the prefixed parameter and every page link resolves to
		// page one.
		if ( ! xfacets_owns_catalog_query() ) {
			return $args;
		}

		$prefix       = xfacets_get_facet_prefix();
		$args['base'] = esc_url_raw( add_query_arg( $prefix . 'paged', '%#%', false ) );
		// esc_url_raw( str_replace( 999999999, '%#%', remove_query_arg( 'add-to-cart', get_pagenum_link( 999999999, false ) ) ) );

		return $args;
	}

	/**
	 * Queue a product for resync when WooCommerce updates it.
	 *
	 * @param int         $product_id
	 * @param \WC_Product $product
	 *
	 * @return void
	 */
	public static function update_product__sync( $product_id, $product ) {
		xfacets()->indexer_hooks->update_post__sync( $product_id );
	}

	/**
	 * Queue a comment's parent product for resync — reviews affect the product's average
	 * rating, which is indexed (and used by the rating facet).
	 *
	 * @param int $comment_id
	 *
	 * @return void
	 */
	public static function update_comment__sync( $comment_id ) {
		$comment = get_comment( $comment_id );
		xfacets()->indexer_hooks->update_post__sync( (int) $comment->comment_post_ID );
	}

	/**
	 * Queue a resync when a comment's status changes (e.g. approved/unapproved).
	 *
	 * @param string      $new_status
	 * @param string      $old_status
	 * @param \WP_Comment $comment
	 *
	 * @return void
	 */
	public static function update_status_comment__sync( $new_status, $old_status, $comment ) {
		self::update_comment__sync( (int) $comment->comment_ID );
	}

	/**
	 * Queue a resync when a comment's meta changes.
	 *
	 * @param int $meta_id
	 * @param int $comment_id
	 *
	 * @return void
	 */
	public static function update_comment_meta__sync( $meta_id, $comment_id ) {
		self::update_comment__sync( $comment_id );
	}
}

XFacets_Woocommerce::init();
