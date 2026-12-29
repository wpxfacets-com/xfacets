<?php
/**
 * Frontend shortcodes.
 *
 * @package XFacets
 */

use XFacets\Models\XFacets_Filter_Form;
use XFacets\Models\XFacets_Page_Facets;

defined( 'ABSPATH' ) || exit;

add_shortcode( 'xfacets_filter_form', 'xfacets_filter_form_shortcode' );
add_shortcode( 'xfacets_search_results', 'xfacets_search_results_shortcode' );
add_shortcode( 'xfacets_search_bar', 'xfacets_search_bar_shortcode' );

/**
 * Render the shared progressively enhanced Search Bar markup.
 *
 * The form is intentionally complete before Vue mounts: if JavaScript or Elasticsearch is down,
 * pressing Enter still navigates to the results/shop page with the reserved `xfacets_q` query.
 *
 * @param array $args Optional wrapper class.
 * @return string
 */
function xfacets_render_search_bar( $args = array() ) {
	// Checked before anything is enqueued: a bar that cannot suggest should not cost the visitor
	// the Vue bundle either. See `xfacets_search_bar_is_available()` for why there is no fallback.
	if ( ! xfacets_search_bar_is_available() ) {
		return current_user_can( 'edit_posts' )
			? '<p class="xfacets-search-bar__configuration-message">' . esc_html( xfacets_get_search_bar_unavailable_reason() ) . '</p>'
			: '';
	}

	$runtime        = xfacets_get_search_bar_runtime_config();
	$results_status = xfacets_get_search_bar_results_page_status();
	/**
	 * Filters the URL the Search Bar form submits to.
	 *
	 * Runs when the Search Bar renders (shortcode, block or editor preview). The default is the
	 * current-language Search results page, else the WooCommerce Shop page. The result is cast to a
	 * string and passed through `esc_url_raw()`; an empty URL renders a configuration message for
	 * editors and nothing for visitors.
	 *
	 * @since Unknown
	 * @xfacets-stability public
	 * @xfacets-backend none
	 * @xfacets-surface page
	 * @xfacets-source-since 0.1.0 42f5d5d3
	 *
	 * @param string $url    Results URL.
	 * @param array  $status Results page status (`configured`, `valid`, `page_id`, `url`, `fallback`, `warning`, …).
	 * @return string Results URL.
	 */
	$results_url = (string) apply_filters( 'xfacets_search_bar_results_url', $results_status['url'], $results_status );
	$results_url = esc_url_raw( $results_url );

	if ( '' === $results_url ) {
		return current_user_can( 'edit_posts' )
			? '<p class="xfacets-search-bar__configuration-message">' . esc_html__( 'Configure a published Search results page or a WooCommerce Shop page before displaying the XFacets Search Bar.', 'xfacets' ) . '</p>'
			: '';
	}

	// The bar's styles live in the shared front-end stylesheet; only the Vue bundle is conditional.
	wp_enqueue_script( 'xfacets-search-bar' );
	wp_enqueue_style( 'xfacets-style', xfacets()->plugin_url() . '/assets/css/style.css', array(), XFacets_VERSION );

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront search query URL parameter.
	$query = isset( $_GET['xfacets_q'] ) && is_scalar( $_GET['xfacets_q'] )
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront search query URL parameter.
		? XFacets_REST_Autosuggest_Controller::instance()->sanitize_query_argument( sanitize_text_field( wp_unslash( (string) $_GET['xfacets_q'] ) ) )
		: '';
	// `lang` is the provider key that establishes the REST request language, the same value the
	// facets bootstrap sends. Polylang matches only its original slug: a locale such as `de_DE`
	// fell back to the default language and served the wrong catalogue partition. The endpoint
	// still derives the canonical language itself. `locale` only drives Intl price formatting.
	$language = xfacets_get_current_catalog_rest_language();
	$language = is_wp_error( $language ) ? '' : $language;
	$locale   = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
	$id       = wp_unique_id( 'xfacets-search-bar-' );
	$state    = array(
		'id'                 => $id,
		'endpoint'           => rest_url( 'xfacets/v1/search/suggest' ),
		'results_url'        => $results_url,
		'query'              => $query,
		'lang'               => $language,
		'placeholder'        => $runtime['placeholder'],
		'minimum_characters' => $runtime['minimum_characters'],
		'show_recent'        => $runtime['show_recent'],
		'currency'           => get_woocommerce_currency(),
		'locale'             => str_replace( '_', '-', $locale ),
		'price_decimals'     => wc_get_price_decimals(),
		'labels'             => array(
			'search'          => __( 'Search the product catalog', 'xfacets' ),
			'clear'           => __( 'Clear search', 'xfacets' ),
			'suggestions'     => __( 'Suggestions', 'xfacets' ),
			'products'        => __( 'Products', 'xfacets' ),
			'recent'          => __( 'Recent', 'xfacets' ),
			'clear_recent'    => __( 'Clear', 'xfacets' ),
			'trending'        => __( 'Trending searches', 'xfacets' ),
			'featured'        => __( 'Featured products', 'xfacets' ),
			'no_suggestions'  => __( 'No suggestions', 'xfacets' ),
			/* translators: %s: search query entered by the shopper. */
			'nothing_matched' => __( 'Nothing matched “%s”.', 'xfacets' ),
			/* translators: %s: search query entered by the shopper. */
			'no_exact_match'  => __( 'No exact match for “%s”. Did you mean', 'xfacets' ),
			/* translators: %d: number of fuzzy product matches. */
			'fuzzy_matches'   => __( 'Showing %d fuzzy matches below.', 'xfacets' ),
			/* translators: 1: total number of matching results, 2: search query entered by the shopper. */
			'see_all'         => __( 'See all %1$d results for “%2$s”', 'xfacets' ),
			/* translators: %d: total number of products in the catalogue. */
			'browse_all'      => __( 'Browse all %d products', 'xfacets' ),
			'browse_category' => __( 'Browse category', 'xfacets' ),
			'shop_by_brand'   => __( 'Shop by brand', 'xfacets' ),
			'browse_products' => __( 'Browse products', 'xfacets' ),
			'loading'         => __( 'Loading suggestions…', 'xfacets' ),
			/* translators: %d: number of loaded search suggestions. */
			'loaded'          => __( '%d suggestions loaded.', 'xfacets' ),
			'unavailable'     => __( 'Suggestions are temporarily unavailable. Press Enter to search.', 'xfacets' ),
			'rate_limited'    => __( 'Suggestions are paused briefly. Press Enter to search.', 'xfacets' ),
			'powered_by'      => __( 'Autosuggest by', 'xfacets' ),
			'out_of_stock'    => __( 'Out of stock', 'xfacets' ),
		),
	);
	$classes  = 'xfacets-search-bar-app';
	if ( ! empty( $args['class'] ) ) {
		$classes .= ' ' . implode( ' ', array_map( 'sanitize_html_class', preg_split( '/\s+/', (string) $args['class'] ) ) );
	}

	$action_parts = wp_parse_url( $results_url );
	$action       = isset( $action_parts['scheme'], $action_parts['host'] )
		? $action_parts['scheme'] . '://' . $action_parts['host'] . ( isset( $action_parts['port'] ) ? ':' . $action_parts['port'] : '' ) . ( $action_parts['path'] ?? '/' )
		: $results_url;
	parse_str( $action_parts['query'] ?? '', $static_query );

	ob_start();
	?>
	<div class="<?php echo esc_attr( trim( $classes ) ); ?>" data-state="<?php echo esc_attr( wp_json_encode( $state ) ); ?>">
		<form class="xfacets-search-bar__form" action="<?php echo esc_url( $action ); ?>" method="get" role="search">
			<?php foreach ( $static_query as $name => $value ) : ?>
				<?php if ( is_scalar( $value ) && 'xfacets_q' !== $name ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
				<?php endif; ?>
			<?php endforeach; ?>
			<label class="xfacets-search-bar__screen-reader" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $state['labels']['search'] ); ?></label>
			<span class="xfacets-search-bar__search-icon" aria-hidden="true">
				<svg width="16" height="16" viewBox="0 0 16 16" fill="none"><circle cx="6.5" cy="6.5" r="4.75" stroke="currentColor" stroke-width="1.5"/><path d="m10 10 4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
			</span>
			<input id="<?php echo esc_attr( $id ); ?>" class="xfacets-search-bar__input" name="xfacets_q" type="search" value="<?php echo esc_attr( $query ); ?>" placeholder="<?php echo esc_attr( $runtime['placeholder'] ); ?>" maxlength="100" autocomplete="off">
		</form>
	</div>
	<?php

	return ob_get_clean();
}

/** `[xfacets_search_bar]` — render the global catalog Search Bar. */
function xfacets_search_bar_shortcode( $atts = array() ) {
	$atts = shortcode_atts( array( 'class' => '' ), $atts, 'xfacets_search_bar' );

	return xfacets_render_search_bar( $atts );
}

/**
 * Template-tag helper for calling `[xfacets_filter_form]` directly from PHP (e.g. in a
 * theme template), rather than via the shortcode text.
 *
 * Renders the site's Filters. The argument is optional and kept for templates written when a
 * form ID was required: omitted, `0` or the site's own filter form ID render the Filters, any
 * other value is refused like the shortcode's `form-id` (see
 * `xfacets_resolve_filter_form_reference()`).
 *
 * @param int|string $form_id Optional legacy filter form ID.
 *
 * @return void
 */
function xfacets_filter_form( $form_id = 0 ) {
	$atts = '';
	if ( ! in_array( $form_id, array( null, 0, '0', '' ), true ) ) {
		// Only digits reach the shortcode text; anything else becomes a value the shortcode
		// refuses, so no argument can add or break shortcode attributes.
		$value = is_int( $form_id ) || ( is_string( $form_id ) && 1 === preg_match( '/^\s*[0-9]+\s*$/D', $form_id ) ) ? trim( (string) $form_id ) : 'invalid';
		$atts  = ' form-id="' . $value . '"';
	}
	echo do_shortcode( '[xfacets_filter_form' . $atts . ']' );
}

/**
 * `[xfacets_filter_form]` — renders the Vue facet filter widget's mount point, seeded with the
 * facets of the site's Filters as initial state.
 *
 * Every placement on a page renders the same Filters and drives the same listing. The legacy
 * `form-id` attribute may be omitted or name the site's own filter form; any other value renders
 * nothing for visitors and a short notice for editors, never another form or a silent stand-in
 * (see `xfacets_resolve_filter_form_reference()`).
 *
 * @param array $atts {
 *     Shortcode attributes.
 *
 *     @type int|string $form-id        Optional legacy filter form ID.
 *     @type string     $mobile-display Mobile presentation: `drawer` (default) or `inline`.
 * }
 *
 * @return string
 */
function xfacets_filter_form_shortcode( $atts ) {
	$atts = shortcode_atts(
		array(
			'form-id'        => 0,
			'mobile-display' => 'drawer',
		),
		$atts
	);

	$form_id = xfacets_resolve_filter_form_reference( $atts['form-id'] );
	if ( is_wp_error( $form_id ) && 'xfacets_filter_form_unsupported' === $form_id->get_error_code() ) {
		return current_user_can( 'edit_posts' )
			? '<p class="xfacets-filter-form__configuration-message">' . esc_html( $form_id->get_error_message() ) . '</p>'
			: '';
	}

	$GLOBALS['xfacets_used_search_facets'] = true;

	wp_enqueue_script( 'xfacets-noui-slider' );
	wp_enqueue_style( 'xfacets-noui-slider' );
	wp_enqueue_script( 'jquery-blockui' );

	wp_enqueue_script( 'xfacets-utils' );
	wp_enqueue_script( 'xfacets-search-app-facets' );

	$mobile_display = sanitize_key( (string) $atts['mobile-display'] );
	if ( ! in_array( $mobile_display, array( 'drawer', 'inline' ), true ) ) {
		$mobile_display = 'drawer';
	}

	if ( is_wp_error( $form_id ) ) {
		return esc_html__( 'shortcode filter form not found', 'xfacets' );
	}
	$filter_form = xfacets_get_filter_form( $form_id );

	// Computed once per render. Refinements never reorder: Vue keeps this order for the page's
	// lifetime, so the markup, first paint and every later request agree.
	$facet_order  = XFacets_Facet_Order_Resolver::for_render( $filter_form );
	$state        = array(
		'form_id'            => $filter_form->get_id(),
		'facets'             => xfacets_map_facets_to_app_state( $filter_form->get_facets() ),
		'facet_order'        => $facet_order['order'],
		'facet_order_source' => $facet_order['source'],
	);
	$mount_markup = sprintf(
		'<div class="xfacets-form-app form-id-%1$d" id="form-id-%1$d" data-state="%2$s"></div>',
		(int) $filter_form->get_id(),
		esc_attr( wp_json_encode( $state ) )
	);

	if ( 'inline' === $mobile_display ) {
		return $mount_markup;
	}

	wp_enqueue_script( 'xfacets-filter-drawer' );

	$drawer_id       = wp_unique_id( 'xfacets-filter-drawer-' );
	$drawer_title_id = $drawer_id . '-title';

	ob_start();
	?>
	<div class="xfacets-filter-form xfacets-filter-form--drawer" data-xfacets-filter-drawer>
		<button
			type="button"
			class="xfacets-filter-toggle"
			data-xfacets-filter-toggle
			aria-controls="<?php echo esc_attr( $drawer_id ); ?>"
			aria-expanded="false"
		>
			<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false">
				<path d="M4 6h16M7 12h10M10 18h4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
			</svg>
			<span><?php esc_html_e( 'Filters', 'xfacets' ); ?></span>
		</button>

		<div class="xfacets-filter-drawer__backdrop" data-xfacets-filter-close aria-hidden="true"></div>

		<div
			id="<?php echo esc_attr( $drawer_id ); ?>"
			class="xfacets-filter-drawer__panel"
			data-xfacets-filter-panel
			role="dialog"
			aria-modal="true"
			aria-labelledby="<?php echo esc_attr( $drawer_title_id ); ?>"
			aria-hidden="true"
			tabindex="-1"
		>
			<div class="xfacets-filter-drawer__header">
				<h2 id="<?php echo esc_attr( $drawer_title_id ); ?>"><?php esc_html_e( 'Filters', 'xfacets' ); ?></h2>
				<button
					type="button"
					class="xfacets-filter-drawer__close"
					data-xfacets-filter-close
					aria-label="<?php esc_attr_e( 'Close filters', 'xfacets' ); ?>"
				>
					<span aria-hidden="true">&times;</span>
				</button>
			</div>
			<div class="xfacets-filter-drawer__content">
				<?php echo $mount_markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>
		</div>
	</div>
	<?php

	return ob_get_clean();
}


/**
 * `[xfacets_search_results]` — queries products for the current URL/facet selection and
 * renders the product grid template, firing `xfacets_after_display_results` afterward so
 * `XFacets_Search_Page_Controller` can inject the initial facet counts into `xfacets_search_data`.
 *
 * @return string
 */
function xfacets_search_results_shortcode() {
	// The results template fires WooCommerce's archive header, whose description renders the
	// shop page's content. When that content holds this shortcode (or its block), rendering
	// would start again inside itself and never end, one product query per round. The inner
	// occurrence renders nothing: the results are already being rendered around it.
	static $rendering = false;
	if ( $rendering ) {
		return '';
	}
	$rendering = true;

	try {
		$GLOBALS['xfacets_used_search_facets'] = true;
		wp_enqueue_script( 'xfacets-utils' );
		wp_enqueue_script( 'jquery-blockui' );

		$page_facets = new XFacets_Page_Facets();
		$result      = $page_facets->query();
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && true === ( $data['submitted_listing'] ?? false ) ) {
				status_header( 503 );
				return '<p class="woocommerce-error" role="status">' . esc_html__( 'Search is temporarily unavailable.', 'xfacets' ) . '</p>';
			}
			return '';
		}

		$submitted      = $result instanceof \XFacets\Models\XFacets_Submitted_Listing;
		$scoped         = $submitted || XFacets_Woocommerce::has_submitted_listing();
		$render_context = $scoped ? XFacets_Woocommerce::begin_submitted_render( $submitted ? $result : null ) : null;
		if ( $scoped && ! $submitted ) {
			XFacets_Woocommerce::set_woocommerce_loop_from_page_facets( $result );
		}
		$products_ids = wp_list_pluck( $result->items, 'post_id' );
		if ( ! empty( $products_ids ) && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_map( 'absint', $products_ids ), true, true );
		}
		if ( ! $submitted && class_exists( 'XFacets_Query_Debugger' ) ) {
			XFacets_Query_Debugger::displaying( $result, 'page' );
		}

		ob_start();
		try {
			xfacets()->get_template( 'shortcodes/search-results', array( 'product_ids' => $products_ids ) );

			/**
			 * Fires after the first-paint product grid of a storefront listing has been produced.
			 *
			 * On a results shortcode or block it fires inside the content output buffer, right after the
			 * grid template, so callback output lands in the page content. On the Shop page it fires from
			 * `wp_head` at priority 9999. It never fires on REST refinements. The plugin's page bootstrap
			 * (initial facet counts and the browser hydration trigger) is attached to this action.
			 *
			 * @since Unknown
			 * @xfacets-stability internal
			 * @xfacets-backend managed,wordpress
			 * @xfacets-surface page
			 * @xfacets-source-since 1.0.0 e4726f2f
			 * @internal Bootstrap coordination with inconsistent timing; not an integration point.
			 *
			 * @param \XFacets\Models\CacheServers\XFacets_Cache_Server_Res|\XFacets\Models\XFacets_Submitted_Listing $result Query result; hybrid has a null catalogue total.
			 * @param \XFacets\Models\XFacets_Page_Facets $page_facets Page facets that produced the result.
			 */
			do_action( 'xfacets_after_display_results', $result, $page_facets );
		} finally {
			$html = (string) ob_get_clean();
			if ( null !== $render_context ) {
				XFacets_Woocommerce::restore_submitted_render( $render_context );
			}
		}

		return $html;
	} finally {
		$rendering = false;
	}
}
