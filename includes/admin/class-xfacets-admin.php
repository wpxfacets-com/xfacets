<?php
/**
 * XFacets Admin
 *
 * @class    XFacets_Admin
 * @author   WPXFacets
 * @category Admin
 * @package  XFacets/Admin
 * @version  1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bootstraps the wp-admin side of the plugin: loads menus/assets/metaboxes, mounts the global
 * sync status bar while a reindex is running, and handles the "get global product specifications"
 * AJAX action used by the product edit metabox.
 */
class XFacets_Admin {

	/**
	 * Set once the admin has dismissed the "we created starter facets" notice.
	 */
	const DEFAULT_FACETS_NOTICE_DISMISSED = 'xfacets_default_facets_notice_dismissed';

	/**
	 * Query arg carrying that dismissal.
	 */
	const DEFAULT_FACETS_DISMISS_ARG = 'xfacets-dismiss-default-facets';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->includes();

		add_action( 'wp_ajax_xfacets_get_global_product_specifications', array( $this, 'ajax_get_global_product_specifications' ), 10 );

		// The indexer used to be booted here so its constructor would register the sync-on-save
		// hooks. Both sync drivers are now wired in `XFacets::includes()` on every request, so
		// there is nothing to boot: the engine is instantiated lazily by whoever calls it.

		add_action( 'in_admin_header', array( $this, 'render_global_sync_status' ) );
		add_action( 'admin_notices', array( $this, 'render_stale_index_notice' ) );

		add_action( 'admin_init', array( $this, 'maybe_dismiss_default_facets_notice' ) );
		add_action( 'admin_notices', array( $this, 'render_default_facets_notice' ) );

		add_action( 'admin_notices', array( $this, 'render_search_bar_unavailable_notice' ) );
	}

	/**
	 * Explain, on the tab that configures it, why the Search Bar is not rendering.
	 *
	 * The Search Bar tab stays reachable and editable in WordPress mode on purpose: a store
	 * configures the bar, then switches filter mode, and losing the settings screen would look
	 * like losing the settings. What it must not do is let someone tune a placeholder and trending
	 * terms for twenty minutes without learning that nothing renders on the front-end.
	 *
	 * Not dismissible: unlike the starter-facets notice, this one describes a live condition
	 * rather than an event, and it disappears by itself the moment the site switches to
	 * Elasticsearch.
	 *
	 * Plain PHP markup rather than a panel inside the Vue app, for the same reason as
	 * `render_stale_index_notice()` — it must not depend on the bundle it is warning about.
	 *
	 * @return void
	 */
	public function render_search_bar_unavailable_notice() {
		if ( ! current_user_can( 'manage_options' ) || xfacets_search_bar_is_available() ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'xfacets_page_xfacets-elastic-server' !== $screen->id ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only wp-admin tab selector for notice display.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'fields';
		if ( 'search-bar' !== $tab ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'XFacets: the Search Bar is not being displayed.', 'xfacets' ); ?></strong>
				<?php echo esc_html( xfacets_get_search_bar_unavailable_reason() ); ?>
			</p>
			<p>
				<?php esc_html_e( 'Suggestions, typo correction and the featured-product panel are all produced by Elasticsearch; WordPress queries return no suggestions at all, so the shortcode and the block render nothing rather than an empty dropdown. Filtering, and search from a filter form\'s search field, keep working.', 'xfacets' ); ?>
			</p>
			<p>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=xfacets-settings' ) ); ?>"><?php esc_html_e( 'Change the filter mode in Settings', 'xfacets' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Persist the dismissal of the starter-facets notice and drop the query args again.
	 *
	 * A plain nonced link rather than WordPress's `is-dismissible` button: that button only
	 * hides the notice for the current page view unless it is backed by an AJAX round trip, so
	 * the notice would come back on the next load and read as broken.
	 *
	 * @return void
	 */
	public function maybe_dismiss_default_facets_notice() {
		if ( empty( $_GET[ self::DEFAULT_FACETS_DISMISS_ARG ] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( self::DEFAULT_FACETS_DISMISS_ARG );

		update_option( self::DEFAULT_FACETS_NOTICE_DISMISSED, true, false );

		wp_safe_redirect( remove_query_arg( array( self::DEFAULT_FACETS_DISMISS_ARG, '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Tell the admin where the facets they never created came from.
	 *
	 * A fresh install opens the Filter forms screen to six facets it did not add. Without this
	 * the honest reading is "the plugin decided something for me and I do not know whether it is
	 * safe to touch" — which is the cost that makes silent seeding a bad trade. Saying it once,
	 * with explicit permission to delete, buys the empty-screen problem back cheaply.
	 *
	 * @return void
	 */
	public function render_default_facets_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! get_option( XFacets_Install::DEFAULT_FACETS_OPTION ) || get_option( self::DEFAULT_FACETS_NOTICE_DISMISSED ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'xfacets_page_xfacets-filter-forms' !== $screen->id ) {
			return;
		}

		$dismiss_url = wp_nonce_url(
			add_query_arg( self::DEFAULT_FACETS_DISMISS_ARG, '1' ),
			self::DEFAULT_FACETS_DISMISS_ARG
		);
		?>
		<div class="notice notice-info">
			<p>
				<strong><?php esc_html_e( 'XFacets added a few starter filters.', 'xfacets' ); ?></strong>
				<?php esc_html_e( 'They only use data every WooCommerce store has — categories, price, rating, stock and sale state. Rename them, reorder them, or delete the ones you do not need. A filter with nothing to show is hidden on the front-end automatically.', 'xfacets' ); ?>
			</p>
			<p>
				<a href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Got it, hide this', 'xfacets' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Tell the operator the index is known to be out of date and a reindex is needed.
	 *
	 * Sync-on-save declines changes that would fan out to more products than one request can
	 * afford — renaming a term used by tens of thousands of products, typically. Declining
	 * silently would leave a stale index that looks perfectly healthy from wp-admin, so the
	 * refusal has to be visible somewhere the person who caused it will see it.
	 *
	 * Plain PHP markup on purpose: this must work without the Sync screen's Vue bundle, since the
	 * whole point is to reach someone who is editing categories and has no reason to visit Sync.
	 *
	 * @return void
	 */
	public function render_stale_index_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! XFacets_Indexer_Hooks::has_managed_sync_target() ) {
			return;
		}

		$state = ( new XFacets_Sync_State() )->get_stale_state();
		if ( empty( $state['stale'] ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( $screen && 'xfacets_page_xfacets-sync' === $screen->id ) {
			return;
		}

		$reasons = array_reverse( (array) $state['reasons'] );
		$latest  = array_slice( wp_list_pluck( $reasons, 'reason' ), 0, 3 );
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'XFacets: the product index is out of date.', 'xfacets' ); ?></strong>
				<?php
				printf(
					esc_html(
						/* translators: %s: number of affected products. */
						_n(
							'A change affected %s product, which is more than can be re-indexed while you wait.',
							'A change affected %s products, which is more than can be re-indexed while you wait.',
							(int) $state['affected'],
							'xfacets'
						)
					),
					esc_html( number_format_i18n( (int) $state['affected'] ) )
				);
				?>
			</p>
			<?php if ( $latest ) : ?>
				<p><?php echo esc_html( implode( ' ', $latest ) ); ?></p>
			<?php endif; ?>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=xfacets-sync' ) ); ?>">
					<?php esc_html_e( 'Run a full re-index', 'xfacets' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Render the mount point for the global sync status bar while indexing is active.
	 *
	 * @return void
	 */
	public function render_global_sync_status() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = get_current_screen();
		$state  = XFacets_Admin_Sync_Page::get_sync_state();
		if ( ! $state['running'] || ( $screen && 'xfacets_page_xfacets-sync' === $screen->id ) ) {
			return;
		}
		?>
		<div id="xkit-global-sync-status"
			data-state="<?php echo esc_attr( wp_json_encode( $state ) ); ?>"
			data-config="<?php echo esc_attr( wp_json_encode( XFacets_Admin_Sync_Page::get_sync_config() ) ); ?>"></div>
		<?php
	}

	/**
	 * Include any classes we need within admin.
	 */
	public function includes() {
		include_once __DIR__ . '/class-xfacets-admin-navigation.php';
		include_once __DIR__ . '/class-xfacets-admin-sync-page.php';
		include_once __DIR__ . '/class-xfacets-admin-search-analytics.php';
		include_once __DIR__ . '/class-xfacets-admin-facet-usage.php';
		include_once __DIR__ . '/class-xfacets-admin-dpa.php';
		include_once __DIR__ . '/class-xfacets-admin-facet-order.php';
		include_once dirname( __DIR__ ) . '/swatches/class-xfacets-swatch-value-provider.php';
		include_once dirname( __DIR__ ) . '/swatches/class-xfacets-swatch-import.php';
		include_once __DIR__ . '/class-xfacets-admin-swatches.php';
		include_once __DIR__ . '/class-xfacets-admin-elastic-server.php';
		include_once __DIR__ . '/class-xfacets-admin-menus.php';
		include_once __DIR__ . '/class-xfacets-admin-assets.php';
		include_once __DIR__ . '/metaboxes/class-xfacets-meta-box-product-specifications.php';
	}

	/**
	 * Ajax call to get all global product specifications.
	 *
	 * @return void
	 */
	public function ajax_get_global_product_specifications() {
		if ( ! current_user_can( 'edit_products' ) || ! isset( $_POST['_xfacets_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets-product-meta' ) ) {
			wp_send_json_success(
				array(
					'error' => 'The request is not valid anymore. Please reload the page and try again.',
				)
			);
		}
		$product_cats = isset( $_POST['product_cats'] )
			? array_map( 'absint', (array) wp_unslash( $_POST['product_cats'] ) )
			: array();

		$parent_product_cats = array();

		foreach ( $product_cats as $product_cat_id ) {
			$product_cat = get_term( $product_cat_id, 'product_cat' );
			if ( is_wp_error( $product_cat ) || $product_cat->parent ) {
				continue;
			}
			$parent_product_cats[] = $product_cat;
		}

		$global_product_specs = array();
		foreach ( $parent_product_cats as $product_cat ) {
			// $spec_slug = get_term_meta( $product_cat->term_id, 'spec_slug', true );
			$spec_product_parent = get_term_by( 'slug', $product_cat->slug, 'product_specifications' );
			if ( $spec_product_parent ) {
				$specs = get_terms(
					array(
						'parent'     => $spec_product_parent->term_id,
						'taxonomy'   => 'product_specifications',
						'hide_empty' => false,
					)
				);

				foreach ( $specs as $spec ) {
					$spec_terms           = get_terms(
						array(
							'parent'     => $spec->term_id,
							'taxonomy'   => 'product_specifications',
							'hide_empty' => false,
						)
					);
					$formatted_spec_terms = array();
					foreach ( $spec_terms as $spec_term ) {
						$formatted_spec_terms[ $spec_term->slug ] = $spec_term;
					}

					$global_product_specs[ $spec->slug ] = array(
						'slug'  => $spec->slug,
						'name'  => $spec->name,
						'terms' => $formatted_spec_terms,
					);
				}
			}
		}

		wp_send_json_success(
			array(
				'specs' => $global_product_specs,
			)
		);
	}
}

return new XFacets_Admin();
