<?php

use XFacets\Indexables\XFacets_Product_Indexable;

defined( 'ABSPATH' ) || exit;

/**
 * Sync-on-save driver.
 *
 * Wires the WordPress hooks that decide when a post needs to be (re)synced to ES, and queues
 * affected post IDs to be flushed on shutdown into `XFacets_Indexer_Controller`.
 *
 * Constructed once per request in `XFacets::includes()` and reachable as
 * `xfacets()->indexer_hooks`, so callers outside these hooks — `XFacets_Woocommerce`, for one —
 * can queue a post explicitly.
 */
class XFacets_Indexer_Hooks {

	/**
	 * Above this many products affected by a single term edit, the fan-out is declined rather
	 * than enumerated.
	 *
	 * `update_term__sync_posts()` used to walk every product in an edited term and run three or
	 * four queries per product to decide whether it was indexable. Renaming a category used by
	 * 40,000 products therefore cost six figures of queries inside one wp-admin request, and the
	 * request died long before the queue was ever flushed. Counting first and refusing above the
	 * cap turns that into a single `COUNT(*)`, and hands the work to a full reindex, which is the
	 * right tool for it and has progress and resume.
	 *
	 * Filterable via `xfacets_term_fanout_limit`.
	 *
	 * @var int
	 */
	const TERM_FANOUT_LIMIT = 5000;

	/**
	 * Save objects for indexing later
	 *
	 * @var    array
	 */
	public $sync_queue = array();

	/**
	 * Save objects for indexing later
	 *
	 * @var    array
	 */
	public $delete_sync_queue = array();

	/** @var XFacets_Product_Indexable  */
	private $product_indexable;

	/**
	 * Register the WordPress hooks that queue posts for sync/delete, plus the `shutdown`
	 * (and redirect-safe) flush of the queue.
	 *
	 * @param XFacets_Product_Indexable $product_indexable
	 */
	public function __construct( XFacets_Product_Indexable $product_indexable ) {
		$this->product_indexable = $product_indexable;

		add_action( 'wp_insert_post', array( $this, 'update_post__sync' ), 999, 1 );
		add_action( 'wp_update_post', array( $this, 'update_post__sync' ), 999, 1 );
		add_action( 'add_attachment', array( $this, 'update_post__sync' ), 999, 1 );
		add_action( 'edit_attachment', array( $this, 'update_post__sync' ), 999, 1 );
		add_action( 'delete_post', array( $this, 'delete_post__sync' ), 10, 2 );

		add_action( 'updated_post_meta', array( $this, 'update_meta__sync' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'update_meta__sync' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'update_meta__sync' ), 10, 4 );

		add_action( 'set_object_terms', array( $this, 'update_item_terms__sync' ), 10, 6 );
		add_action( 'deleted_term_relationships', array( $this, 'delete_item_terms__sync' ), 10, 3 );
		add_action( 'edited_term', array( $this, 'update_term__sync_posts' ), 10, 3 );

		add_action( 'shutdown', array( $this, 'sync_queue' ) );
		add_filter( 'wp_redirect', array( $this, 'wp_redirect__sync_queue' ), 10, 1 );
	}

	/**
	 * Sync the post to the Cache Server.
	 *
	 * Variations do not have their own ES document; changing one refreshes the parent product.
	 *
	 * @param int $post_id Post ID.
	 */
	public function update_post__sync( $post_id ) {

		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || self::should_skip_sync() ) {
			return;
		}

		$post            = get_post( $post_id );
		$root_product_id = $this->product_indexable->get_root_product_id( $post );

		if ( ! $root_product_id ) {
			return;
		}

		if ( ! $this->product_indexable->is_indexable( $root_product_id ) ) {
			$this->delete_post__sync( $root_product_id, get_post( $root_product_id ) );
			return;
		}

		$this->add_to_sync_queue( $root_product_id );
	}

	/**
	 * Queue a post for removal from the index (e.g. no longer indexable, or actually deleted).
	 *
	 * Deleting a variation refreshes its parent document; deleting a product removes the root
	 * document itself.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object supplied by WordPress.
	 *
	 * @return void
	 */
	public function delete_post__sync( $post_id, $post = null ) {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || self::should_skip_sync() ) {
			return;
		}

		if ( ! $post instanceof \WP_Post ) {
			$post = get_post( $post_id );
		}

		if ( $post instanceof \WP_Post && 'product_variation' === $post->post_type ) {
			$root_product_id = $this->product_indexable->get_root_product_id( $post );
			if ( $root_product_id && $this->product_indexable->is_indexable( $root_product_id ) ) {
				$this->add_to_sync_queue( $root_product_id );
			}
			return;
		}

		if ( ! $post instanceof \WP_Post || 'product' !== $post->post_type ) {
			return;
		}

		if ( isset( $this->sync_queue[ $post_id ] ) ) {
			unset( $this->sync_queue[ $post_id ] );
		}

		if ( isset( $this->delete_sync_queue[ $post_id ] ) ) {
			return;
		}

		$status = (array) get_post_meta( $post_id, '_xfacets_sync_status', true );
		XFacets_Product_Indexable::capture_indexed_language( $post_id, $status['indexed_language'] ?? '' );
		$this->add_to_delete_sync_queue( $post_id );
	}

	/**
	 * Queue a post for sync when one of its whitelisted meta keys changes
	 * (see `XFacets_Product_Indexable::is_whitelist_meta()`).
	 *
	 * @param int    $meta_id
	 * @param int    $object_id
	 * @param string $meta_key
	 * @param mixed  $meta_value
	 *
	 * @return void
	 */
	public function update_meta__sync( $meta_id, $object_id, $meta_key, $meta_value ) {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || self::should_skip_sync() ) {
			return;
		}

		$post                   = get_post( $object_id );
		$is_variation_attribute = $post instanceof \WP_Post
			&& 'product_variation' === $post->post_type
			&& 0 === strpos( $meta_key, 'attribute_' );

		if ( ! $is_variation_attribute && ! $this->product_indexable->is_whitelist_meta( $meta_key ) ) {
			return;
		}

		$root_product_id = $this->product_indexable->get_root_product_id( $post );
		if ( ! $root_product_id || ! $this->product_indexable->is_indexable( $root_product_id ) ) {
			return;
		}

		$this->add_to_sync_queue( $root_product_id );
	}

	/**
	 * Queue a post for sync when one of its term relationships is deleted.
	 *
	 * @param int    $post_id
	 * @param array  $tt_ids
	 * @param string $taxonomy
	 *
	 * @return void
	 */
	public function delete_item_terms__sync( $post_id, $tt_ids, $taxonomy ) {
		$this->update_post__sync( $post_id );
	}

	/**
	 * Queue a post for sync when its terms change for one of its indexable taxonomies
	 * (see `XFacets_Product_Indexable::get_indexable_post_taxonomies()`).
	 *
	 * @param int    $post_id
	 * @param array  $terms
	 * @param array  $tt_ids
	 * @param string $taxonomy
	 * @param bool   $append
	 * @param array  $old_tt_ids
	 *
	 * @return void
	 */
	public function update_item_terms__sync( $post_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || self::should_skip_sync() ) {
			return;
		}

		$root_product_id = $this->product_indexable->get_root_product_id( $post_id );
		if ( ! $root_product_id || ! $this->product_indexable->is_indexable( $root_product_id ) ) {
			return;
		}

		$indexable_taxonomies     = $this->product_indexable->get_indexable_post_taxonomies( $root_product_id );
		$indexable_taxonomy_names = wp_list_pluck( $indexable_taxonomies, 'name' );
		if ( ! in_array( $taxonomy, $indexable_taxonomy_names, true ) ) {
			return;
		}

		$this->add_to_sync_queue( $root_product_id );
	}

	/**
	 * When a term itself is edited (e.g. renamed), queue every post using it for sync,
	 * so their indexed term data (labels, slugs) stays in sync.
	 *
	 * @param int    $term_id
	 * @param int    $tt_id
	 * @param string $taxonomy
	 *
	 * @return void
	 */
	public function update_term__sync_posts( $term_id, $tt_id, $taxonomy ) {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || self::should_skip_sync() ) {
			return;
		}

		global $wpdb;

		// Count before enumerating. This is the difference between one query and one per product
		// in the term — see TERM_FANOUT_LIMIT.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact term fanout count before incremental reindex.
		$affected = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->term_relationships WHERE term_taxonomy_id = %d", $tt_id ) );

		if ( ! $affected ) {
			return;
		}

		/**
		 * Filters how many products a single term edit may queue for incremental sync.
		 *
		 * Read when a term is edited, after counting its products. Above the limit the inline work is
		 * declined and the index is marked stale for a full reindex. The result is cast to int; zero or
		 * less disables the cap.
		 *
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-backend managed
		 * @xfacets-surface sync,admin
		 * @xfacets-source-since 0.1.0 10f30eb4
		 *
		 * @param int    $limit    Maximum affected products processed inline. Default 5000.
		 * @param string $taxonomy Taxonomy of the edited term.
		 * @return int Maximum affected products.
		 */
		$limit = (int) apply_filters( 'xfacets_term_fanout_limit', self::TERM_FANOUT_LIMIT, $taxonomy );

		if ( $limit > 0 && $affected > $limit ) {
			$term = get_term( $term_id, $taxonomy );
			$name = ( $term && ! is_wp_error( $term ) ) ? $term->name : (string) $term_id;

			( new XFacets_Sync_State() )->mark_index_stale(
				sprintf(
					/* translators: 1: term name, 2: taxonomy name. */
					__( 'The term "%1$s" (%2$s) was edited.', 'xfacets' ),
					$name,
					$taxonomy
				),
				$affected
			);

			return;
		}

		// Query all posts that have this taxonomy
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact object IDs for incremental term reindex.
		$object_ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM $wpdb->term_relationships WHERE term_taxonomy_id = %d", $tt_id ) );

		if ( ! count( $object_ids ) ) {
			return;
		}

		foreach ( $object_ids as $post_id ) {

			$root_product_id = $this->product_indexable->get_root_product_id( $post_id );
			if ( ! $root_product_id || isset( $this->sync_queue[ $root_product_id ] ) ) {
				continue;
			}

			if ( ! $this->product_indexable->is_indexable( $root_product_id ) ) {
				continue;
			}

			$indexable_taxonomies     = $this->product_indexable->get_indexable_post_taxonomies( $root_product_id );
			$indexable_taxonomy_names = wp_list_pluck( $indexable_taxonomies, 'name' );
			if ( ! in_array( $taxonomy, $indexable_taxonomy_names, true ) ) {
				continue;
			}

			$this->add_to_sync_queue( $root_product_id );
		}
	}


	/**
	 * Add an object to the sync queue.
	 *
	 * @param  int $object_id object ID to sync
	 *
	 * @return boolean
	 */
	public function add_to_sync_queue( $object_id ) {
		if ( ! is_numeric( $object_id ) || self::should_skip_sync() ) {
			return false;
		}
		$this->sync_queue[ $object_id ] = true;

		return true;
	}

	/**
	 * Whether this installation has a managed Elasticsearch target that requires sync-on-save.
	 *
	 * Free installations running exclusively in WordPress query mode have no assigned slot and
	 * must not spend save-time queries, queue products for shutdown flushes, or mark a
	 * non-existent Elasticsearch index stale.
	 *
	 * @return bool
	 */
	public static function has_managed_sync_target() {
		$assignment = get_option( 'xfacets_index_slot_assignment', null );
		if ( ! empty( $assignment ) ) {
			return true;
		}

		$settings = get_option( 'xfacets_settings', array() );

		return is_array( $settings )
			&& 'elastic-search' === ( $settings['general']['product']['filter_mode'] ?? '' );
	}

	/**
	 * Whether sync-on-save work should be skipped for the current request.
	 *
	 * @return bool
	 */
	public static function should_skip_sync() {
		return self::is_sync_deferred() || ! self::has_managed_sync_target();
	}

	/**
	 * Whether sync-on-save is currently switched off.
	 *
	 * Bulk work — a migration script, a seeding run, a large import — should not pay for
	 * sync-on-save at all. Every queued save costs a `get_post()` plus indexability checks
	 * before anything reaches Elasticsearch, and the flush at the end is wasted effort when the
	 * whole catalogue is going to be reindexed anyway. The intended workflow is: switch this on,
	 * do the bulk work, then run a full reindex.
	 *
	 * Two ways to set it, because they solve different problems:
	 *
	 * - `XFACETS_DISABLE_SYNC` in `wp-config.php` — covers a whole environment, and applies before
	 *   the plugin loads, so it also works for code that runs earlier than any filter could.
	 * - the `xfacets_defer_sync_on_save` filter — toggleable at runtime, for a script that wants
	 *   to suspend syncing for one section of its work.
	 *
	 * The check lives at the queueing entry points rather than at hook registration, so a script
	 * can turn it on and off partway through a request.
	 *
	 * @return bool
	 */
	public static function is_sync_deferred() {
		if ( defined( 'XFACETS_DISABLE_SYNC' ) && XFACETS_DISABLE_SYNC ) {
			return true;
		}

		/**
		 * Filters whether sync-on-save is suspended for the current request.
		 *
		 * Read at every queueing and flush entry point, so a script can toggle it partway through a
		 * request. The `XFACETS_DISABLE_SYNC` constant, when true, wins before the filter runs. The result
		 * is cast to bool.
		 *
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-backend managed
		 * @xfacets-surface sync
		 * @xfacets-source-since 0.1.0 10f30eb4
		 *
		 * @param bool $deferred Whether to skip queueing and flushing. Default false.
		 * @return bool Whether sync-on-save is suspended.
		 */
		return (bool) apply_filters( 'xfacets_defer_sync_on_save', false );
	}
	/**
	 * Add an object to the delete sync queue.
	 *
	 * @param  int $object_id object ID to sync
	 *
	 * @return boolean
	 */
	public function add_to_delete_sync_queue( $object_id ) {
		if ( ! is_numeric( $object_id ) || self::should_skip_sync() ) {
			return false;
		}
		$this->delete_sync_queue[ $object_id ] = true;

		return true;
	}
	/**
	 * Flush the in-memory sync/delete queues to Elasticsearch. Hooked on `shutdown` (and
	 * on `wp_redirect`, since `shutdown` doesn't fire before a redirect response is sent).
	 *
	 * The queues are sent in batches. They used to go out as a single call, which meant
	 * `index_items()` concatenated every document into one `_bulk` body: a few thousand products
	 * queued in one request produced a body large enough to exhaust PHP's memory limit, and if it
	 * survived that, Elasticsearch rejected it for exceeding `http.max_content_length` (100mb by
	 * default). Batching keeps each body a few megabytes and lets the previous one be freed.
	 *
	 * @return void
	 */
	public function sync_queue() {
		if ( empty( $this->sync_queue ) && empty( $this->delete_sync_queue ) ) {
			return;
		}

		if ( self::should_skip_sync() ) {
			$this->sync_queue        = array();
			$this->delete_sync_queue = array();
			return;
		}

		// Take a local copy and clear the queues first. The flush can be re-entered — `shutdown`
		// still fires after a `wp_redirect` flush — and a partially-sent queue must not be sent
		// twice.
		$to_sync   = array_keys( $this->sync_queue );
		$to_delete = array_keys( $this->delete_sync_queue );

		$this->sync_queue        = array();
		$this->delete_sync_queue = array();

		$batch_size = max( 1, (int) XFacets_Indexer_Controller::DEFAULT_BATCH_SIZE );

		foreach ( array_chunk( $to_sync, $batch_size ) as $batch ) {
			XFacets_Indexer_Controller::instance()->sync_incremental_items( $batch );
		}

		foreach ( array_chunk( $to_delete, $batch_size ) as $batch ) {
			$this->product_indexable->delete_items( $batch );
		}
	}
	/**
	 * Shutdown doesn't fire on redirects
	 *
	 * @param  string $location Redirect location.
	 *
	 * @return string
	 */
	public function wp_redirect__sync_queue( $location ) {
		$this->sync_queue();

		return $location;
	}
}
