<?php
/**
 * Product indexable (write side).
 *
 * @package XFacets/Indexables
 */

namespace XFacets\Indexables;

defined( 'ABSPATH' ) || exit;

/**
 * Handles indexing WooCommerce products into Elasticsearch: preparing documents, bulk
 * indexing/deleting, and managing the index/mapping. The write-side counterpart to
 * `XFacets_Product_Query_Builder` (which handles search/filter reads); both share the same
 * ES index name via `XFacets_Has_Index_Name`. Instantiated via `xfacets_factory_create_indexable()`.
 *
 * @since 1.0.0
 */
class XFacets_Product_Indexable implements XFacets_Abstract_Indexable {
	/** @var array<int,string> Language captured before WordPress removes post meta. */
	private static array $captured_delete_languages = array();

	use XFacets_Has_Index_Name;

	public $slug = 'product';

	/** @var \XFacets_Search_Config_Repository */
	private $search_config_repository;

	/** @var array<int, array<string, mixed>>|null Batch-scoped Search Bar fields cache during bulk document preparation. */
	private $batch_search_bar_fields = null;

	/** @param object|null $search_config_repository Injectable repository for focused tests. */
	public function __construct( $search_config_repository = null ) {
		$this->search_config_repository = $search_config_repository;
	}

	/**
	 * Query products that need to be synced.
	 *
	 * @param array $args {
	 *     @type int  $offset
	 *     @type int  $limit          -1 for no limit.
	 *     @type bool $only_remaining Currently has no effect — see `refactoring.md`.
	 * }
	 *
	 * @return array {
	 *     @type int[] $items Post IDs.
	 *     @type int   $total Total matching product count.
	 * }
	 */
	public function get_items_to_sync( $args = null ) {
		$args = shortcode_atts(
			array(
				'offset'         => 0,
				'limit'          => - 1,
				'only_remaining' => false,
			),
			$args
		);

		$query_args = array(
			'posts_per_page'         => $args['limit'],
			// 'page'           => ! $args['offset'] ? 0 : min( $args['offset'] , $args['limit'] ),
							'offset' => $args['offset'], // ? 0 : $args['offset'],
			'post_type'              => array( 'product' ),
			'post_status'            => 'publish', // @todo filter args for which products get indexed
			'orderby'                => 'ID',
			'order'                  => 'desc',
			'fields'                 => 'ids',
			'no_found_rows'          => false,
			'has_password'           => false,
			// Sync totals describe the whole catalogue, regardless of the admin language.
			'lang'                   => '',
			'suppress_filters'       => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Intentional: full-catalogue sync totals must ignore ambient language filters.
		// 'post__in' => array(44),
		);

		/*
		if ( $args['only_remaining'] ) {
			$query_args['meta_query']['only_remaining'] = array(
				'key'     => '_xfacets_sync_status',
				'value'   => '%"synced";b:0;%',
				'compare' => 'LIKE',
			);
		}*/

		$query = new \WP_Query( $query_args );

		return array(
			'items' => $query->posts,
			'total' => $query->found_posts,
		);
	}

	/**
	 * Get the total number of products that should be indexed (not the number already indexed).
	 *
	 * @return int
	 */
	public function get_items_count_total() {
		$items_to_sync = $this->get_items_to_sync( array( 'limit' => 1 ) );

		return (int) $items_to_sync['total'];
	}

	/**
	 * Get the number of product documents the managed gateway reports for this site's slot.
	 *
	 * @return int|false The gateway document count, or false when its status is unavailable.
	 */
	public function get_items_count_indexed() {
		$items_count_indexed = xfacets()->product_transport->indexed_count();
		return $items_count_indexed;
	}

	/**
	 * Create the ES documents and send them via API.
	 * Log data for each product.
	 *
	 * Also updates each item's `_xfacets_sync_status` post meta (`synced`, `error`,
	 * `synced_date`) so both the sync admin screen and the product edit page metabox can
	 * report per-product sync status.
	 *
	 * @param int[] $items_ids
	 *
	 * @return array|false|\WP_Error Semantic gateway result, false when no root product
	 *                                remains after normalization, or `WP_Error` if the whole
	 *                                request failed. Individual item failures are reported in the
	 *                                strict per-item semantic projection.
	 */
	public function index_items( $items_ids ) {
		$items_ids = $this->normalize_item_ids( $items_ids );
		if ( empty( $items_ids ) ) {
			return false;
		}

		$now_time = date_create( 'now', wp_timezone() );
		$return   = xfacets()->product_transport->index_items( $this, $items_ids );
		$context  = (array) get_option( 'xfacets_sync', array() );
		if ( empty( $context['running'] ) || 'language_partitions_v1' !== ( $context['index_mode'] ?? '' ) ) {
			$context = array();
		}

		if ( is_wp_error( $return ) ) {
			foreach ( $items_ids as $item_id ) {
				$sync_status = get_post_meta( $item_id, '_xfacets_sync_status', true );
				if ( empty( $sync_status ) ) {
					$sync_status = array();
				}

				$sync_status['synced'] = false;
				$sync_status['error']  = __( 'error sending request to cache server api', 'xfacets' );
				update_post_meta( $item_id, '_xfacets_sync_status', $sync_status );
			}
			return $return;
		}

		$failed_objects = xfacets()->product_transport->extract_index_errors( $return );

		$failed_by_id = array();
		foreach ( $failed_objects as $object ) {
			$failed_by_id[ (string) $object['id'] ] = $object;
		}

		foreach ( $items_ids as $item_id ) {

			$sync_status = get_post_meta( $item_id, '_xfacets_sync_status', true );
			if ( empty( $sync_status ) ) {
				$sync_status = array();
			}

			if ( isset( $failed_by_id[ (string) $item_id ] ) ) {
				$sync_status['synced'] = false;
				$sync_status['error']  = $failed_by_id[ (string) $item_id ]['reason'];

			} else {
				$sync_status['synced']      = true;
				$sync_status['error']       = '';
				$sync_status['synced_date'] = $now_time->format( DATE_ATOM ); // DATE_W3C
				$language                   = $context['current_language'] ?? null;
				if ( ! is_string( $language ) && function_exists( 'xfacets_get_catalog_language_adapter' ) ) {
					$adapter  = xfacets_get_catalog_language_adapter();
					$language = is_wp_error( $adapter ) ? '' : xfacets_get_catalog_product_languages( $item_id, $adapter );
				}
				$language = function_exists( 'xfacets_normalize_catalog_language' ) ? xfacets_normalize_catalog_language( $language ) : '';
				if ( '' !== $language ) {
					$sync_status['indexed_language'] = $language;
				}
			}
			update_post_meta( $item_id, '_xfacets_sync_status', $sync_status );
		}
		return $return;
	}

	/**
	 * Build the semantic gateway rows from the same canonical product document as direct ES.
	 *
	 * This method performs no transport and includes no target or bulk action. It is intentionally
	 * separate from `index_items()` until delete/search are ready for one atomic transport switch.
	 *
	 * @param int[] $items_ids Product or variation IDs.
	 * @return array<int,array{id:int,document:array}>
	 */
	public function prepare_gateway_documents( $items_ids ) {
		$items_ids = $this->normalize_item_ids( $items_ids );
		if ( empty( $items_ids ) ) {
			return array();
		}

		$this->prime_batch_caches( $items_ids );
		if ( null === $this->search_config_repository && class_exists( '\XFacets_Search_Config_Repository' ) ) {
			$this->search_config_repository = new \XFacets_Search_Config_Repository();
		}
		if ( null !== $this->search_config_repository && method_exists( $this->search_config_repository, 'get_search_bar_fields' ) ) {
			$this->batch_search_bar_fields = $this->search_config_repository->get_search_bar_fields();
		}

		$documents = array();
		try {
			foreach ( $items_ids as $item_id ) {
				$documents[] = array(
					'id'       => (int) $item_id,
					'document' => $this->prepare_document( $item_id ),
				);
			}
		} finally {
			$this->batch_search_bar_fields = null;
		}

		return $documents;
	}

	/**
	 * Prime WordPress post, meta, term, variation, thumbnail and term-order caches for one indexing chunk.
	 *
	 * Replaces hundreds of per-product and per-variation SQL lookups with a small fixed number of
	 * batch queries while preserving the exact WordPress/WooCommerce getters used during preparation.
	 *
	 * @param int[] $items_ids Normalized root product IDs.
	 * @return void
	 */
	private function prime_batch_caches( array $items_ids ): void {
		global $wpdb;

		$items_ids = array_values( array_unique( array_filter( array_map( 'absint', $items_ids ) ) ) );
		if ( count( $items_ids ) < 2 ) {
			return;
		}

		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $items_ids, true, true );
		}

		$placeholders = implode( ', ', array_fill( 0, count( $items_ids ), '%d' ) );

		if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->posts ) && method_exists( $wpdb, 'get_col' ) && method_exists( $wpdb, 'prepare' ) && function_exists( '_prime_post_caches' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batch cache priming for published variations in the current indexing chunk.
			$variation_ids = $wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders match $items_ids.
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_status = 'publish' AND post_parent IN ( {$placeholders} )",
					$items_ids
				)
			);
			if ( is_array( $variation_ids ) && ! empty( $variation_ids ) ) {
				_prime_post_caches( array_map( 'absint', $variation_ids ), false, true );
			}
		}

		if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->term_relationships ) && method_exists( $wpdb, 'get_results' ) && method_exists( $wpdb, 'prepare' ) && function_exists( 'wp_cache_set' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batch cache priming populated directly into wp_cache_set() below.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders match $items_ids.
					"SELECT object_id, term_taxonomy_id, term_order FROM {$wpdb->term_relationships} WHERE object_id IN ( {$placeholders} )",
					$items_ids
				),
				ARRAY_A
			);
			$by_object = array_fill_keys( $items_ids, array() );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$obj_id                                           = (int) $row['object_id'];
				$by_object[ $obj_id ][ $row['term_taxonomy_id'] ] = $row['term_order'];
			}
			foreach ( $by_object as $obj_id => $term_orders ) {
				wp_cache_set( "xfacets_term_order_{$obj_id}", $term_orders, 'xfacets' );
			}
		}

		if ( function_exists( 'get_post_thumbnail_id' ) && function_exists( '_prime_post_caches' ) ) {
			$thumb_ids = array();
			foreach ( $items_ids as $item_id ) {
				$thumb_id = absint( get_post_thumbnail_id( $item_id ) );
				if ( $thumb_id > 0 ) {
					$thumb_ids[ $thumb_id ] = $thumb_id;
				}
			}
			if ( ! empty( $thumb_ids ) ) {
				_prime_post_caches( array_values( $thumb_ids ), false, true );
			}
		}
	}

	/**
	 * Build the ES document body for a single product: core post fields, author, terms,
	 * whitelisted meta, date facets, thumbnail, and variation children. Filterable via
	 * `xfacets_es_prepare_document`.
	 *
	 * @param int $item_id
	 *
	 * @return array|false False when the post no longer exists.
	 */
	private function prepare_document( $item_id ) {
		$post = get_post( $item_id );

		if ( empty( $post ) ) {
			return false;
		}

		$known_passwordless = $post instanceof \WP_Post && '' === ( get_object_vars( $post )['post_password'] ?? null );

		$product  = function_exists( 'wc_get_product' ) ? wc_get_product( $item_id ) : false;
		$children = $this->prepare_children( $item_id, $product );
		$post_tax = $this->prepare_terms( $post );
		$user     = get_userdata( (int) $post->post_author );

		// Author login/username is PII and is not indexed. Only a display name and numeric id are
		// kept, and nothing in XFacets queries them today.
		if ( $user instanceof \WP_User ) {
			$user_data = array(
				'display_name' => $user->display_name,
				'id'           => $user->ID,
			);
		} else {
			$user_data = array(
				'display_name' => '',
				'id'           => '',
			);
		}

		$post_args = array(
			'post_id'                => $item_id,
			'ID'                     => $item_id,
			'post_parent'            => $post->post_parent ?: $item_id,
			'post_author'            => $user_data,
			'post_date'              => $post->post_date,
			'post_date_gmt'          => $post->post_date_gmt,
			'post_title'             => $post->post_title,
			'post_excerpt'           => $post->post_excerpt,
			// `post_content_filtered` (the_content) removed: expensive to build at index time and
			// can be far larger than the source; search uses `post_content`.
			'post_content'           => $post->post_content,
			'post_status'            => $post->post_status,
			'post_name'              => $post->post_name,
			'post_modified'          => $post->post_modified,
			'post_modified_gmt'      => $post->post_modified_gmt,
			'post_type'              => $post->post_type,
			'post_mime_type'         => $post->post_mime_type,
			'permalink'              => get_permalink( $item_id ),
			'post_tax'               => $post_tax,
			'meta'                   => $this->prepare_meta( get_post_meta( $post->ID ) ),
			'date_terms'             => $this->prepare_date_terms( $post->post_date ),
			'comment_count'          => absint( $post->comment_count ),
			'comment_status'         => $post->comment_status,
			'menu_order'             => absint( $post->menu_order ),
			'guid'                   => $post->guid,
			'thumbnail'              => $this->prepare_thumbnail( $post ),
			'on_sale'                => $product ? (bool) $product->is_on_sale() : false,
			'price'                  => array(
				'current' => $product ? $this->prepare_decimal( $product->get_price() ) : null,
				'regular' => $product ? $this->prepare_decimal( $product->get_regular_price() ) : null,
				'sale'    => $product ? $this->prepare_decimal( $product->get_sale_price() ) : null,
				'on_sale' => $product ? (bool) $product->is_on_sale() : false,
			),
			'stock'                  => array(
				'status'   => $product ? (string) $product->get_stock_status() : '',
				'in_stock' => $product ? (bool) $product->is_in_stock() : false,
			),
			'catalog_visibility'     => $product ? (string) $product->get_catalog_visibility() : '',
			'search_suggest_context' => $product
				? (string) $product->get_catalog_visibility() . '-' . (string) $product->get_stock_status()
				: '',
			'search_suggest'         => $this->prepare_search_suggest( $post, $product, $post_tax ),
			'children_count'         => count( $children ),
			'children'               => $children,
		);

		/**
		 * Filters the complete managed-index document of one product before it is sent to the gateway.
		 *
		 * Final extension point for full and incremental sync, after the meta denylist and the children
		 * filters. After this hook, an array document's root `post_password` is removed and replaced only
		 * with a literal empty sentinel when the original WP_Post had an explicitly empty password.
		 * That fact is captured before filters run; this hook cannot spoof it, and the actual password
		 * is never copied. The call site does not otherwise validate the return value: the gateway client
		 * rejects the whole write request unless every document is a non-list array whose integer `ID`,
		 * `post_id` and `post_parent` equal the product ID. Data added here bypasses the meta denylist and
		 * is stored in the managed index; the WordPress fallback never reads it. Takes effect on the
		 * product's next sync. The plugin's WooCommerce Product Bundles integration consumes this filter.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend managed
		 * @xfacets-surface sync
		 * @xfacets-source-since 1.0.0 fd73c189
		 *
		 * @param array    $post_args Prepared document.
		 * @param \WP_Post $post      Product post.
		 * @param \XFacets\Indexables\XFacets_Product_Indexable $indexable Current indexable.
		 * @return array Document to index.
		 */
		$post_args = apply_filters( 'xfacets_es_prepare_document', $post_args, $post, $this );
		if ( is_array( $post_args ) ) {
			unset( $post_args['post_password'] );
			if ( $known_passwordless ) {
				$post_args['post_password'] = '';
			}
		}

		return $post_args;
	}

	/**
	 * Build bounded, public-safe completion inputs from the Search Bar's own fields.
	 *
	 * Full content, excerpts, arbitrary meta and numeric values are deliberately excluded. Taxonomy
	 * values are admitted only when that public taxonomy/attribute is a Search Bar field; SKU is
	 * admitted only when `_sku` is a Search Bar field, whatever its matching mode. Completions are
	 * query proposals, not product eligibility; Search facet fields never feed them.
	 *
	 * @param \WP_Post          $post     Product post.
	 * @param \WC_Product|false $product  WooCommerce product.
	 * @param array             $post_tax Prepared public taxonomy terms.
	 * @return array<int, array{input:string,weight:int}>
	 */
	private function prepare_search_suggest( $post, $product, $post_tax ) {
		if ( null !== $this->batch_search_bar_fields ) {
			$fields = $this->batch_search_bar_fields;
		} else {
			if ( null === $this->search_config_repository ) {
				$this->search_config_repository = new \XFacets_Search_Config_Repository();
			}
			$fields = $this->search_config_repository->get_search_bar_fields();
		}
		$inputs         = array();
		$taxonomy_names = array();
		$sku_enabled    = false;

		foreach ( (array) $fields as $field ) {
			$source       = (string) ( $field['source'] ?? '' );
			$source_value = (string) ( $field['source_value'] ?? '' );

			if (
				in_array(
					$source,
					array(
						\XFacets\Enums\XFacets_Enum_Facet_Source::TAXONOMY,
						\XFacets\Enums\XFacets_Enum_Facet_Source::PRODUCT_ATTRIBUTE,
					),
					true
				)
			) {
				$taxonomy_names[] = $source_value;
			}

			if (
				\XFacets\Enums\XFacets_Enum_Facet_Source::META_FIELD === $source
				&& '_sku' === $source_value
			) {
				$sku_enabled = true;
			}
		}

		$this->add_search_suggest_input( $inputs, $post->post_title, 100 );

		if ( $sku_enabled && $product ) {
			$this->add_search_suggest_input( $inputs, $product->get_sku(), 90 );
		}

		/**
		 * Filters which Search Bar taxonomies also produce "term + product title" completion inputs.
		 *
		 * Runs per product during document preparation. The default is every Search Bar taxonomy or
		 * attribute field whose name contains "brand". The result is only cast to an array, and names
		 * that are not Search Bar taxonomy fields have no effect. Takes effect on the next sync.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend managed
		 * @xfacets-surface sync
		 * @xfacets-source-since 0.1.0 42f5d5d3
		 *
		 * @param string[]          $taxonomies Taxonomy names that get composite inputs.
		 * @param \WP_Post          $post       Product post.
		 * @param \WC_Product|false $product    WooCommerce product, or false.
		 * @return string[] Taxonomy names.
		 */
		$composite_taxonomies = array_values(
			(array) apply_filters(
				'xfacets_search_suggest_composite_taxonomies',
				array_values(
					array_filter(
						$taxonomy_names,
						static function ( $taxonomy ) {
							return false !== stripos( (string) $taxonomy, 'brand' );
						}
					)
				),
				$post,
				$product
			)
		);

		foreach ( array_unique( $taxonomy_names ) as $taxonomy_name ) {
			foreach ( (array) ( $post_tax[ $taxonomy_name ] ?? array() ) as $term ) {
				if ( isset( $term['checked'] ) && ! $term['checked'] ) {
					continue;
				}

				$term_name = (string) ( $term['name'] ?? '' );
				$this->add_search_suggest_input( $inputs, $term_name, 80 );

				if ( in_array( $taxonomy_name, $composite_taxonomies, true ) ) {
					$this->add_search_suggest_input( $inputs, $term_name . ' ' . $post->post_title, 70 );
				}
			}
		}

		/**
		 * Filters the maximum number of completion inputs stored for one product.
		 *
		 * Runs per product during document preparation. The result is clamped to 1–50. Takes effect on
		 * the next sync.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend managed
		 * @xfacets-surface sync
		 * @xfacets-source-since 0.1.0 42f5d5d3
		 *
		 * @param int               $limit   Maximum inputs. Default 20.
		 * @param \WP_Post          $post    Product post.
		 * @param \WC_Product|false $product WooCommerce product, or false.
		 * @return int Maximum inputs.
		 */
		$limit = max( 1, min( 50, (int) apply_filters( 'xfacets_search_suggest_input_limit', 20, $post, $product ) ) );

		return array_slice( array_values( $inputs ), 0, $limit );
	}

	/**
	 * Normalize and de-duplicate one completion input.
	 *
	 * @param array  $inputs Completion inputs, keyed by normalized text.
	 * @param string $value  Candidate input.
	 * @param int    $weight Completion weight.
	 * @return void
	 */
	private function add_search_suggest_input( &$inputs, $value, $weight ) {
		$value = html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' );
		$value = preg_replace( '/\s+/u', ' ', trim( $value ) );
		$value = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 100 ) : substr( $value, 0, 100 );

		if ( '' === $value ) {
			return;
		}

		$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $value ) : strtolower( $value );
		if ( isset( $inputs[ $key ] ) && $inputs[ $key ]['weight'] >= $weight ) {
			return;
		}

		$inputs[ $key ] = array(
			'input'  => $value,
			'weight' => (int) $weight,
		);
	}

	/**
	 * Prepare published WooCommerce variations as nested children of their parent product.
	 *
	 * Child fields are deliberately explicit and use WooCommerce getters so inherited values
	 * (for example weight, dimensions, stock, SKU, and shipping class) resolve exactly as they do
	 * on the storefront. Arbitrary attribute names live in one `flattened` mapping field instead
	 * of creating a new Elasticsearch field for every attribute.
	 *
	 * @param int               $product_id Parent product ID.
	 * @param \WC_Product|false|null $product Optional already-loaded parent product instance.
	 *
	 * @return array
	 */
	private function prepare_children( $product_id, $product = null ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return array();
		}

		if ( null === $product ) {
			$product = wc_get_product( $product_id );
		}
		if ( ! $product || ! $product->is_type( 'variable' ) ) {
			return array();
		}

		$children = array();
		foreach ( $product->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if (
				! $variation instanceof \WC_Product_Variation
				|| ! $variation->is_type( 'variation' )
				|| 'publish' !== $variation->get_status()
			) {
				continue;
			}

			$attributes      = array();
			$attribute_pairs = array();
			foreach ( $variation->get_variation_attributes( false ) as $attribute_name => $attribute_value ) {
				$attribute_name  = sanitize_key( $attribute_name );
				$attribute_value = wc_clean( (string) $attribute_value );

				if ( '' === $attribute_name ) {
					continue;
				}

				// An empty WooCommerce variation attribute means "Any value".
				$attributes[ $attribute_name ] = '' === $attribute_value ? '*' : $attribute_value;
				$attribute_pairs[]             = $attribute_name . '=' . $attributes[ $attribute_name ];
			}

			$date_on_sale_from = $variation->get_date_on_sale_from();
			$date_on_sale_to   = $variation->get_date_on_sale_to();
			$manage_stock      = $variation->get_manage_stock();

			if ( true === $manage_stock ) {
				$manage_stock = 'yes';
			} elseif ( false === $manage_stock ) {
				$manage_stock = 'no';
			} else {
				$manage_stock = (string) $manage_stock;
			}

			$child = array(
				'id'                => $variation->get_id(),
				'parent_id'         => $product_id,
				'type'              => $variation->get_type(),
				'status'            => $variation->get_status(),
				'sku'               => (string) $variation->get_sku(),
				'menu_order'        => (int) $variation->get_menu_order(),
				'visible'           => (bool) $variation->variation_is_visible(),
				'purchasable'       => (bool) $variation->is_purchasable(),
				'virtual'           => (bool) $variation->is_virtual(),
				'downloadable'      => (bool) $variation->is_downloadable(),
				'sold_individually' => (bool) $variation->is_sold_individually(),
				'image_id'          => (int) $variation->get_image_id(),
				'tax_class'         => (string) $variation->get_tax_class(),
				'attributes'        => $attributes,
				'attribute_pairs'   => $attribute_pairs,
				'price'             => array(
					'current'   => $this->prepare_decimal( $variation->get_price() ),
					'regular'   => $this->prepare_decimal( $variation->get_regular_price() ),
					'sale'      => $this->prepare_decimal( $variation->get_sale_price() ),
					'on_sale'   => (bool) $variation->is_on_sale(),
					'sale_from' => $date_on_sale_from ? $date_on_sale_from->format( DATE_ATOM ) : null,
					'sale_to'   => $date_on_sale_to ? $date_on_sale_to->format( DATE_ATOM ) : null,
				),
				'stock'             => array(
					'status'             => (string) $variation->get_stock_status(),
					'quantity'           => $this->prepare_decimal( $variation->get_stock_quantity() ),
					'manage'             => $manage_stock,
					'in_stock'           => (bool) $variation->is_in_stock(),
					'backorders'         => (string) $variation->get_backorders(),
					'backorders_allowed' => (bool) $variation->backorders_allowed(),
				),
				'shipping'          => array(
					'weight'     => $this->prepare_decimal( $variation->get_weight() ),
					'class_id'   => (int) $variation->get_shipping_class_id(),
					'class_slug' => (string) $variation->get_shipping_class(),
					'dimensions' => array(
						'length' => $this->prepare_decimal( $variation->get_length() ),
						'width'  => $this->prepare_decimal( $variation->get_width() ),
						'height' => $this->prepare_decimal( $variation->get_height() ),
					),
				),
			);

			/**
			 * Filters the nested document of one published variation.
			 *
			 * Runs once per published variation of a variable product during document preparation. The
			 * return value is not validated; it is appended to the children list as returned.
			 *
			 * @since Unknown
			 * @xfacets-stability advanced
			 * @xfacets-backend managed
			 * @xfacets-surface sync
			 * @xfacets-source-since 0.1.0 68d233d4
			 *
			 * @param array                 $child     Prepared variation document.
			 * @param \WC_Product_Variation $variation Variation.
			 * @param \WC_Product           $product   Parent variable product.
			 * @param \XFacets\Indexables\XFacets_Product_Indexable $indexable Current indexable.
			 * @return array Variation document.
			 */
			$children[] = apply_filters( 'xfacets_es_prepare_child', $child, $variation, $product, $this );
		}

		/**
		 * Filters the nested variation documents of one variable product.
		 *
		 * Runs after every variation has passed `xfacets_es_prepare_child`. The result is only cast to an
		 * array. `children_count` in the product document is computed from this filtered list, before
		 * `xfacets_es_prepare_document` runs. Products that are not variable never reach this filter.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend managed
		 * @xfacets-surface sync
		 * @xfacets-source-since 0.1.0 68d233d4
		 *
		 * @param array[]     $children Variation documents.
		 * @param \WC_Product $product  Parent variable product.
		 * @param \XFacets\Indexables\XFacets_Product_Indexable $indexable Current indexable.
		 * @return array[] Variation documents.
		 */
		return (array) apply_filters( 'xfacets_es_prepare_children', $children, $product, $this );
	}

	/**
	 * Normalize a WooCommerce decimal for an explicitly mapped Elasticsearch double field.
	 *
	 * @param mixed $value WooCommerce decimal value.
	 *
	 * @return float|null
	 */
	private function prepare_decimal( $value ) {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}

		$value = (float) $value;

		return is_finite( $value ) ? $value : null;
	}

	/**
	 * Sensitive-key denylist applied before indexing, on top of the protected/whitelist rules.
	 * Auto-indexing of public meta is convenient but must never ship secrets or customer PII to
	 * the cloud index, so any key whose name matches a sensitive pattern (or the
	 * `xfacets_excluded_meta_keys` filter) is dropped regardless of visibility.
	 *
	 * @param string $meta_key
	 *
	 * @return bool
	 */
	private function is_denied_meta( $meta_key ) {
		$key = strtolower( (string) $meta_key );

		$denied = array(
			'password',
			'passwd',
			'secret',
			'token',
			'api_key',
			'apikey',
			'oauth',
			'_nonce',
			'session',
			'private_key',
			'credential',
			'signature',
			'_customer_user',
			'_order_key',
			'_billing_',
			'_shipping_',
		);
		foreach ( $denied as $needle ) {
			if ( false !== strpos( $key, $needle ) ) {
				return true;
			}
		}

		/**
		 * Filters the exact meta keys that are never indexed.
		 *
		 * Checked for every meta key after the built-in sensitive substring denylist (password, token,
		 * `_billing_` and similar), which always applies. The same check decides whether a meta key may
		 * back a swatch mapping. Changes take effect on each product's next sync.
		 *
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-backend managed
		 * @xfacets-surface sync,admin
		 * @xfacets-source-since 0.1.0 b33a064a
		 *
		 * @param string[] $keys Exact meta keys to exclude. Default empty.
		 * @return string[] Exact meta keys to exclude.
		 */
		$excluded = (array) apply_filters( 'xfacets_excluded_meta_keys', array() );

		return in_array( $meta_key, $excluded, true );
	}
	/**
	 * Whether a product meta key is indexed: not denied, and not protected unless allowlisted.
	 *
	 * The one rule shared by indexing and by everything that must not reach past it, such as a
	 * swatch mapping: a meta key this rejects is never sent to the index, so it is never a facet
	 * value either.
	 *
	 * @param string $meta_key Meta key.
	 *
	 * @return bool
	 */
	public function is_indexable_meta_key( $meta_key ) {
		if ( $this->is_denied_meta( $meta_key ) ) {
			return false;
		}

		return ! ( is_protected_meta( $meta_key ) && ! $this->is_whitelist_meta( $meta_key ) );
	}

	/**
	 * Prepare meta type values to send to ES
	 *
	 * @param array $meta Array of meta.
	 * @since 1.0.0
	 * @return array
	 */
	public function prepare_meta( $meta ) {

		$prepared_meta = array();

		foreach ( $meta as $meta_key => $meta_values ) {
			if ( ! $this->is_indexable_meta_key( $meta_key ) ) {
				continue;
			}
			if ( ! is_array( $meta_values ) ) {
				$meta_values = array( $meta_values );
			}

			$prepared_meta[ $meta_key ] = array_map( array( $this, 'prepare_meta_value_types' ), $meta_values );
		}

		return $prepared_meta;
	}

	/**
	 * Is indexable - checks product types, and post status
	 *
	 * @param $post
	 *
	 * @return bool
	 */
	public function is_indexable( $post ) {
		if ( is_numeric( $post ) ) {
			$post = get_post( $post );
		}

		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		// Variations are nested in their parent document and must never become root ES hits.
		if ( 'product_variation' === $post->post_type ) {
			return false;
		}

		$indexable_product_types = array( 'product' );
		/**
		 * Filters the post types whose published posts are indexable products.
		 *
		 * Despite the name, the value is a list of post types, not WooCommerce product types. It is read
		 * by `is_indexable()`, the full-sync eligible population, the per-language sync corpus and the
		 * WordPress fallback's catalogue-language clause. Root documents are only built for the `product`
		 * post type, so adding a post type has no effect; removing `product` empties indexing and the
		 * fallback's catalogue-language corpus. The result is only cast to an array.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend managed,wordpress
		 * @xfacets-surface sync,page,rest
		 * @xfacets-source-since 1.0.0 0baaf6bd
		 *
		 * @param string[] $post_types Post types. Default `array( 'product' )`.
		 * @return string[] Post types.
		 */
		$indexable_product_types = (array) apply_filters( 'xfacets_indexable_product_types', $indexable_product_types );

		// Password-protected products (or posts without a proven empty password) must never be indexed,
		// regardless of `xfacets_is_indexable` filter callbacks.
		if ( '' !== ( get_object_vars( $post )['post_password'] ?? null ) ) {
			return false;
		}

		$is_indexable = in_array( $post->post_status, array( 'publish' ), true )
			&& in_array( $post->post_type, $indexable_product_types, true );

		/**
		 * Filters whether one product post is indexable.
		 *
		 * Runs in `is_indexable()`, which every index write path (full-sync batches, incremental sync,
		 * `wp xfacets index item`) applies after resolving variations to their parent. The default is true
		 * for a published post of an indexable post type. The return value is not cast to bool. The
		 * full-sync eligible population and per-language counts do not apply this filter, so returning
		 * false for a product they count can fail the full sync's count check instead of excluding the
		 * product. The WordPress fallback never applies it.
		 *
		 * @since Unknown
		 * @xfacets-stability advanced
		 * @xfacets-backend managed
		 * @xfacets-surface sync
		 * @xfacets-source-since 1.0.0 0baaf6bd
		 *
		 * @param bool     $is_indexable Whether the product is indexable.
		 * @param \WP_Post $post         Product post.
		 * @return bool Whether the product is indexable.
		 */
		return apply_filters( 'xfacets_is_indexable', $is_indexable, $post );
	}

	/**
	 * Resolve a post or variation to the root product document ID used in Elasticsearch.
	 *
	 * The parent status is intentionally not checked here: callers also use this method when an
	 * unpublished/deleted variation needs to trigger a refresh of its still-published parent.
	 *
	 * @param int|\WP_Post $post Post ID or object.
	 *
	 * @return int Zero when the post is not a product or variation with a valid product parent.
	 */
	public function get_root_product_id( $post ) {
		if ( is_numeric( $post ) ) {
			$post = get_post( $post );
		}

		if ( ! $post instanceof \WP_Post ) {
			return 0;
		}

		if ( 'product' === $post->post_type ) {
			return (int) $post->ID;
		}

		if ( 'product_variation' !== $post->post_type || ! $post->post_parent ) {
			return 0;
		}

		$parent = get_post( $post->post_parent );

		return $parent instanceof \WP_Post && 'product' === $parent->post_type
			? (int) $parent->ID
			: 0;
	}

	/**
	 * Convert arbitrary product/variation IDs into unique, published root product IDs.
	 *
	 * @param int[] $items_ids Product or variation IDs.
	 *
	 * @return int[]
	 */
	public function normalize_item_ids( $items_ids ) {
		$raw_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $items_ids ) ) ) );
		if ( count( $raw_ids ) > 1 && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $raw_ids, false, false );
		}

		$normalized_ids = array();

		foreach ( $raw_ids as $item_id ) {
			$root_id = $this->get_root_product_id( $item_id );
			if ( $root_id && $this->is_indexable( $root_id ) ) {
				$normalized_ids[ $root_id ] = $root_id;
			}
		}

		return array_values( $normalized_ids );
	}

	/**
	 * Whether a normally-protected meta key (one starting with `_`) should still be indexed.
	 * Non-protected meta keys are always indexed and don't go through this check.
	 *
	 * @param string $meta_key
	 *
	 * @return bool
	 */
	public function is_whitelist_meta( $meta_key ) {
		$allowed_meta_keys = array(
			'_thumbnail_id',
		);

		/**
		 * Filters the protected (underscore-prefixed) meta keys that may be indexed.
		 *
		 * Protected meta is skipped unless its exact key is listed here; the sensitive-key denylist and
		 * `xfacets_excluded_meta_keys` still win. The same list decides whether a change to a protected
		 * key queues the product for incremental sync and whether the key may back a swatch mapping. The
		 * plugin's WooCommerce integration adds its own keys through this filter. Changes take effect on
		 * each product's next sync.
		 *
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-backend managed
		 * @xfacets-surface sync,admin
		 * @xfacets-source-since 1.0.0 04e1592f
		 *
		 * @param string[] $allowed_meta_keys Allowed protected keys. Default `array( '_thumbnail_id' )`.
		 * @param \XFacets\Indexables\XFacets_Product_Indexable $indexable Current indexable.
		 * @return string[] Allowed protected keys.
		 */
		$allowed_meta_keys = apply_filters( 'xfacets_allowed_meta_keys', $allowed_meta_keys, $this );

		if ( in_array( $meta_key, $allowed_meta_keys ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Prepare meta types for meta value
	 *
	 * @param mixed $meta_value Meta value to prepare.
	 * @since 1.0.0
	 * @return array
	 */
	public function prepare_meta_value_types( $meta_value ) {

		$max_java_int_value = PHP_INT_MAX;

		$meta_types = array();

		if ( is_array( $meta_value ) || is_object( $meta_value ) ) {
			$meta_value = serialize( $meta_value );
		}

		$meta_types['value'] = $meta_value;
		$meta_types['raw']   = $meta_value;

		if ( is_numeric( $meta_value ) ) {
			$long = intval( $meta_value );

			if ( $max_java_int_value < $long ) {
				$long = $max_java_int_value;
			}

			$double = floatval( $meta_value );

			if ( ! is_finite( $double ) ) {
				$double = 0;
			}

			$meta_types['long']   = $long;
			$meta_types['double'] = $double;
		}

		// No `boolean` field: it was emitted for every value (nothing queries it) and only added
		// noise / mapping fields. Boolean-style values are still filterable through `.raw`.

		$meta_types = $this->prepare_date_meta_values( $meta_types, $meta_value );

		return $meta_types;
	}

	/**
	 * Checks if a meta_value is a valid date and prepare extra meta-data.
	 *
	 * @param array  $meta_types Array of currently prepared data
	 * @param string $meta_value Meta value to prepare.
	 *
	 * @return array
	 */
	public function prepare_date_meta_values( $meta_types, $meta_value ) {

		// Only emit date fields when the value is genuinely a calendar-date string. Numeric values
		// (quantities, prices, unix timestamps) are handled by `.long`/`.double`, not here.
		if ( empty( $meta_value ) || ! is_string( $meta_value ) || is_numeric( $meta_value ) ) {
			return $meta_types;
		}

		// No 1970 fallback: previously every non-empty string got fake `1970-01-01` date fields,
		// which was pure noise. Date fields are added only for a real, in-range parsed date.
		$new_date = date_create( $meta_value, \wp_timezone() );
		if ( $new_date ) {
			$year = (int) $new_date->format( 'Y' );
			if ( $year > 1970 && $year <= 2099 ) {
				$meta_types['date']     = $new_date->format( 'Y-m-d' );
				$meta_types['datetime'] = $new_date->format( 'Y-m-d H:i:s' );
				$meta_types['time']     = $new_date->format( 'H:i:s' );
			}
		}

		return $meta_types;
	}

	/**
	 * Prepare thumbnail to send to ES.
	 *
	 * @param \WP_Post $post Post object.
	 * @return array|null Thumbnail data.
	 */
	public function prepare_thumbnail( $post ) {
		$attachment_id = get_post_thumbnail_id( $post );

		if ( ! $attachment_id ) {
			return null;
		}

		$image_src = wp_get_attachment_image_src( $attachment_id, 'woocommerce_thumbnail' );
		$image_alt = trim( wp_strip_all_tags( get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) ) );

		if ( ! $image_src ) {
			return null;
		}

		return array(
			'ID'     => $attachment_id,
			'src'    => $image_src[0],
			'width'  => $image_src[1],
			'height' => $image_src[2],
			'alt'    => $image_alt,
		);
	}

	/**
	 * Prepare date terms to send to ES.
	 *
	 * @param string $date_to_prepare Post date
	 * @since 1.0.0
	 * @return array
	 */
	public function prepare_date_terms( $date_to_prepare ) {
		$terms_to_prepare = array(
			'year'          => 'Y',
			'month'         => 'm',
			'week'          => 'W',
			'dayofyear'     => 'z',
			'day'           => 'd',
			'dayofweek'     => 'w',
			'dayofweek_iso' => 'N',
			'hour'          => 'H',
			'minute'        => 'i',
			'second'        => 's',
			'm'             => 'Ym', // yearmonth
		);

		// Combine all the date term formats and perform one single call to date_i18n() for performance.
		$date_format    = implode( '||', array_values( $terms_to_prepare ) );
		$combined_dates = explode( '||', date_i18n( $date_format, strtotime( $date_to_prepare ) ) );

		// Then split up the results for individual indexing.
		$date_terms = array();
		foreach ( $terms_to_prepare as $term_name => $date_format ) {
			$index_in_combined_format = array_search( $term_name, array_keys( $terms_to_prepare ), true );
			$date_terms[ $term_name ] = (int) $combined_dates[ $index_in_combined_format ];
		}

		return $date_terms;
	}


	/**
	 * Get an array of taxonomies that are indexable for the given post
	 *
	 * @since 1.0.0
	 * @param int|string|\WP_Post $post Post object or ID.
	 *
	 * @return array Array of WP_Taxonomy objects that should be indexed
	 */
	public function get_indexable_post_taxonomies( $post ) {
		if ( is_numeric( $post ) ) {
			$post = get_post( $post );
		}
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}

		/*
		'product_cat',
			'product_tag',
			'product_type',
			'product_visibility',
			'product_shipping_class',*/
		$taxonomies          = get_object_taxonomies( $post->post_type, 'objects' );
		$selected_taxonomies = array();

		foreach ( $taxonomies as $taxonomy ) {
			if ( $taxonomy->public || $taxonomy->publicly_queryable ) {
				$selected_taxonomies[] = $taxonomy;
			}
		}

		/**
		 * Filters the taxonomies whose terms are indexed with one product.
		 *
		 * Runs per product during document preparation. The default is every public or publicly queryable
		 * taxonomy of the post type. After the filter, names are converted to taxonomy objects and unknown
		 * taxonomies are dropped. The plugin's WooCommerce integration consumes this filter. Takes effect
		 * on the product's next sync.
		 *
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-backend managed
		 * @xfacets-surface sync
		 * @xfacets-source-since 1.0.0 04e1592f
		 *
		 * @param array<\WP_Taxonomy|string> $selected_taxonomies Taxonomy objects or names.
		 * @param \WP_Post                   $post                Product post.
		 * @return array<\WP_Taxonomy|string> Taxonomy objects or names.
		 */
		$selected_taxonomies = (array) apply_filters( 'xfacets_sync_taxonomies', $selected_taxonomies, $post );

		// Important we validate here to ensure there are no invalid taxonomy values, as just one would cause wp_get_object_terms() to fail.
		$validated_taxonomies = array();
		foreach ( $selected_taxonomies as $selected_taxonomy ) {
			// If we get a taxonomy name, we need to convert it to taxonomy object
			if ( ! is_object( $selected_taxonomy ) && taxonomy_exists( (string) $selected_taxonomy ) ) {
				$selected_taxonomy = get_taxonomy( $selected_taxonomy );
			}

			// We check if the $taxonomy object has a valid name property. Backward compatibility since WP_Taxonomy introduced in WP 4.7
			if ( ! is_a( $selected_taxonomy, '\WP_Taxonomy' ) || ! taxonomy_exists( $selected_taxonomy->name ) ) {
				continue;
			}

			$validated_taxonomies[] = $selected_taxonomy;
		}

		return $validated_taxonomies;
	}

	/**
	 * Prepare terms to send to ES.
	 *
	 * @param \WP_Post $post Post object
	 * @since 1.0.0
	 * @return array
	 */
	public function prepare_terms( $post ) {
		$selected_taxonomies = $this->get_indexable_post_taxonomies( $post );

		if ( empty( $selected_taxonomies ) ) {
			return array();
		}

		$terms = array();

		foreach ( $selected_taxonomies as $taxonomy ) {
			$object_terms = get_the_terms( $post->ID, $taxonomy->name );

			if ( ! $object_terms || is_wp_error( $object_terms ) ) {
				continue;
			}

			$terms_dic = array();

			foreach ( $object_terms as $term ) {
				if ( ! isset( $terms_dic[ $term->term_id ] ) ) {

					// @info we currently only index checked tax terms
					// if we want to index unchecked (eg parents) terms, we must change the 'slug' property to contact the 'checked-' prefix
					// eg 'slug'             => 'checked-' . $term->slug,

					/*
					 * Or use nested types instead of object
					 *  "nested": {
								"path" : "post_tax.product_cat",
								"query": {
									"bool": {
										"must" :[
											{ "term":{ "post_tax.product_cat.slug" : "mirrorless-cameras"  } },
											{ "term":{ "post_tax.product_cat.checked" : true  } }
										]
									}
								}
							}
						}
					 */

					$terms_dic[ $term->term_id ] = array(
						'term_id'          => $term->term_id,
						'slug'             => /*'checked-' .*/ $term->slug,
						'name'             => $term->name,
						'parent'           => $term->parent,
						'term_taxonomy_id' => $term->term_taxonomy_id,
						'term_order'       => (int) $this->get_term_order( $term->term_taxonomy_id, $post->ID ),
						'checked'          => true,
					);

					$terms_dic[ $term->term_id ]['facet'] = wp_json_encode( $terms_dic[ $term->term_id ] );

					$terms_dic = $this->get_parent_terms( $terms_dic, $term, $taxonomy->name, $post->ID, wp_list_pluck( $object_terms, 'term_id' ) );

				}
			}
			$terms[ $taxonomy->name ] = array_values( $terms_dic );
		}

		return $terms;
	}

	/**
	 * Recursively get all the ancestor terms of the given term
	 *
	 * @param array    $terms     Terms array
	 * @param \WP_Term $term      Current term
	 * @param string   $tax_name  Taxonomy
	 * @param int      $object_id Post ID
	 *
	 * @return array
	 */
	private function get_parent_terms( $terms, $term, $tax_name, $object_id, $object_term_ids ) {
		$parent_term = get_term( $term->parent, $tax_name );
		if ( ! $parent_term || is_wp_error( $parent_term ) ) {
			return $terms;
		}
		if ( ! isset( $terms[ $parent_term->term_id ] ) ) {
			$checked = in_array( $parent_term->term_id, $object_term_ids );
			if ( $checked ) {
				$terms[ $parent_term->term_id ] = array(
					'term_id'          => $parent_term->term_id,
					'slug'             => /*( $checked ? 'checked-' : '' ) .*/ $parent_term->slug,
					'name'             => $parent_term->name,
					'parent'           => $parent_term->parent,
					'term_taxonomy_id' => $parent_term->term_taxonomy_id,
					'term_order'       => $this->get_term_order( $parent_term->term_taxonomy_id, $object_id ),
					'checked'          => $checked,
				);
			}

			// $terms[ $parent_term->term_id ]['facet'] = wp_json_encode( $terms[ $parent_term->term_id ] );

		}
		return $this->get_parent_terms( $terms, $parent_term, $tax_name, $object_id, $object_term_ids );
	}

	/**
	 * Retrieves term order for the object/term_taxonomy_id combination
	 *
	 * @param int $term_taxonomy_id Term Taxonomy ID
	 * @param int $object_id        Post ID
	 *
	 * @return int Term Order
	 */
	protected function get_term_order( $term_taxonomy_id, $object_id ) {
		global $wpdb;

		$cache_key   = "xfacets_term_order_{$object_id}";
		$term_orders = wp_cache_get( $cache_key, 'xfacets' );

		if ( false === $term_orders ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Cached immediately below via wp_cache_set().
			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT term_taxonomy_id, term_order from $wpdb->term_relationships where object_id=%d;",
					$object_id
				),
				ARRAY_A
			);

			$term_orders = array();

			foreach ( $results as $result ) {
				$term_orders[ $result['term_taxonomy_id'] ] = $result['term_order'];
			}

			wp_cache_set( $cache_key, $term_orders, 'xfacets' );
		}

		return isset( $term_orders[ $term_taxonomy_id ] ) ? (int) $term_orders[ $term_taxonomy_id ] : 0;
	}

	/**
	 * Delete a single product document from the index.
	 *
	 * @param int $item_id
	 *
	 * @return bool
	 */
	public function delete( $item_id ) {
		return xfacets()->product_transport->delete_items( array( $item_id ) );
	}

	/**
	 * Delete multiple product documents from the index.
	 *
	 * @param int[] $items
	 *
	 * @return bool
	 */
	public function delete_items( $items ) {
		return xfacets()->product_transport->delete_items( (array) $items );
	}

	public static function capture_indexed_language( $item_id, $language ): void {
		if ( is_numeric( $item_id ) && is_string( $language ) && '' !== $language ) {
			self::$captured_delete_languages[ (int) $item_id ] = $language;
		}
	}

	public static function captured_indexed_language( $item_id ): string {
		return self::$captured_delete_languages[ (int) $item_id ] ?? '';
	}
}
