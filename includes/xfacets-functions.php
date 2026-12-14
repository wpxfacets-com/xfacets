<?php
/**
 * General-purpose helper functions.
 *
 * @package XFacets
 */

defined( 'ABSPATH' ) || exit;

/**
 * Truncate a string to (roughly) `$length` characters without cutting a word in half,
 * appending an ellipsis if it was shortened.
 *
 * @param string $content
 * @param int    $length      Target length. The actual cut point is the first space at or after this.
 * @param bool   $remove_html Strip HTML tags before truncating.
 *
 * @return string
 */
function xfacets_shorten_respect_word( $content, $length = 70, $remove_html = false ) {

	if ( $remove_html ) {
		$content = wp_strip_all_tags( $content );
	}
	// Limit to 70 characters, respect full word
	if ( $length >= strlen( $content ) ) {
		return $content;
	}

	// Put this into a conditional as $length might be inside the last word
	if ( $pos = strpos( $content, ' ', $length ) ) {

		$content = trim( substr( $content, 0, $pos ) );

		// if( ! ctype_alnum( substr($content, -1, 1 ) ) ) {
		// $content = substr($content, 0, strlen($content)-1);
		// };
		$content .= ' …';
	}

	return $content;
}

/**
 * Whether the current request is being served from localhost (`127.0.0.1`/`::1`). Used to
 * decide whether to allow self-signed SSL certs when talking to Elasticsearch.
 *
 * @return bool
 */
function xfacets_is_on_localhost() {
	return isset( $_SERVER['SERVER_ADDR'] ) && in_array( $_SERVER['SERVER_ADDR'], array( '127.0.0.1', '::1' ) );
}

/**
 * The URL query var prefix used for all facet-related params (page, sort, and each facet's
 * own slug), e.g. `f_` in `?f_brand=Apple&f_page=2`. Filterable via `xfacets_url_facet_prefix`.
 *
 * @return string
 */
function xfacets_get_facet_prefix() {
	/**
	 * Filters the URL query-variable prefix of facet, page and sort parameters.
	 *
	 * Read on every request that builds or reads facet URLs, in PHP and, through
	 * `xfacets_search_data.facets_prefix`, in the browser. Facet objects read it once, when they are
	 * constructed. The value is not validated: an empty prefix makes facet slugs collide with
	 * WordPress query variables such as `page`, `paged` and `s`.
	 *
	 * @since Unknown
	 * @xfacets-stability public
	 * @xfacets-backend managed,wordpress
	 * @xfacets-surface any
	 * @xfacets-source-since 1.0.0 c9b6c4b7
	 *
	 * @param string $prefix Prefix. Default `f_`.
	 * @return string Prefix.
	 */
	return apply_filters( 'xfacets_url_facet_prefix', 'f_' );
}

/**
 * Read a supported public catalog sort value from the current request.
 *
 * WooCommerce's classic ordering choices are retained even when the product datastore maps
 * one of them to relevance. The remaining values are the datastore's own sort choices.
 *
 * @return string A supported sort or an empty string for absent/invalid input.
 */
function xfacets_get_requested_sort() {
	$key = xfacets_get_facet_prefix() . 'sort';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront sort URL parameter checked against strict allowlist.
	if ( ! isset( $_REQUEST[ $key ] ) || ! is_string( $_REQUEST[ $key ] ) ) {
		return '';
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront sort URL parameter checked against strict allowlist.
	$sort    = sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) );
	$allowed = array(
		'relevance',
		'relevance-asc',
		'relevance-desc',
		'price',
		'price-asc',
		'price-desc',
		'published',
		'published-asc',
		'published-desc',
		'latest',
		'latest-asc',
		'latest-desc',
		'menu_order',
		'popularity',
		'rating',
		'date',
	);

	return in_array( $sort, $allowed, true ) ? $sort : '';
}

/**
 * Whether XFacets serves the catalog listing on the current request.
 *
 * Two contexts, and deliberately only two:
 *
 * - the WooCommerce Shop page, which *is* the whole catalog and therefore has no scope of its own
 *   to lose when its loop is replaced;
 * - a page rendering `[xfacets_search_results]` / `[xfacets_filter_form]`, or their blocks.
 *
 * Taxonomy archives — `product_cat`, `product_tag`, `pa_*` — are excluded on purpose. Their scope
 * comes from the queried term, and nothing here reads it: `posts_pre_query()` short-circuits the
 * main query, so WooCommerce's own `tax_query` never runs and the archive silently widens to the
 * entire catalog. The markup wrapper and the pagination rewrite are just as damaging on their own,
 * because they make the native listing behave as if XFacets were driving it when it is not.
 *
 * Until a scope contract exists — a request-level constraint derived from the queried object,
 * applied to the filter and to every aggregation — taxonomy archives belong to WooCommerce and this
 * plugin keeps its hands off them entirely.
 *
 * @return bool
 */
function xfacets_owns_catalog_query() {
	$owns = ( function_exists( 'is_shop' ) && is_shop() )
		|| ! empty( $GLOBALS['xfacets_used_search_facets'] );

	/**
	 * Filters whether XFacets serves the catalog listing on this request.
	 *
	 * Read by the Shop query takeover (`posts_pre_query`), the listing wrappers and the pagination
	 * rewrite. The default is true on the Shop page and on pages rendering XFacets results. The seam
	 * for a site that scopes an archive itself, for example by pinning a facet value through a
	 * rewrite rule: returning true on an archive whose term is not pinned shows the full catalog. The
	 * result is cast to bool.
	 *
	 * @since Unknown
	 * @xfacets-stability advanced
	 * @xfacets-backend managed,wordpress
	 * @xfacets-surface page
	 * @xfacets-source-since 0.1.0 b7e094c3
	 *
	 * @param bool $owns Result of the built-in detection.
	 * @return bool Whether XFacets serves the listing.
	 */
	return (bool) apply_filters( 'xfacets_owns_catalog_query', $owns );
}

/**
 * The page number requested for the catalog listing.
 *
 * Two parameters mean the same thing and both are legitimate entry points. WooCommerce pagination
 * links are rewritten to carry `{prefix}paged`; the Vue app rewrites the address bar to
 * `{prefix}page` after a client-side page change. Reading only one of them means a crawler, a
 * shared link, or a visitor without JavaScript following a rendered page-2 link silently gets
 * page 1.
 *
 * Canonicalizing on a single parameter would also mean rebuilding the front-end bundle, whose
 * pagination handler matches `paged=`. Reading both here is the change that does not need one.
 *
 * @return int Always 1 or greater.
 */
function xfacets_get_requested_page() {
	$prefix = xfacets_get_facet_prefix();

	foreach ( array( $prefix . 'page', $prefix . 'paged' ) as $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront pagination URL parameter.
		if ( ! isset( $_REQUEST[ $key ] ) || '' === $_REQUEST[ $key ] || is_array( $_REQUEST[ $key ] ) ) {
			continue;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront pagination URL parameter.
		$page = absint( wp_unslash( $_REQUEST[ $key ] ) );

		if ( $page > 0 ) {
			return $page;
		}
	}

	return 1;
}

/**
 * @param $terms
 *
 * @return WP_Term[]|int[]|string[]|string|WP_Error Array of terms, a count thereof as a numeric string,
 *                                                  or WP_Error if any of the taxonomies do not exist.
 *                                                  See the function description for more information.
 */
function xfacets_get_product_specifications_values( $terms ) {
	// Get an array of their IDs
	$term_ids = wp_list_pluck( $terms, 'term_id' );

	// Get array of parents - 0 is not a parent
	$parents = array_filter( wp_list_pluck( $terms, 'parent' ) );

	// Get array of IDs of terms which are not parents.
	$term_ids_not_parents = array_diff( $term_ids, $parents );

	// Get corresponding term objects
	$terms_not_parents = $terms;
	if ( is_array( $terms ) ) {
		$terms_not_parents = array_intersect_key( $terms, $term_ids_not_parents );
	}

	return $terms_not_parents;
}

/**
 * @param WP_Term[] $terms
 *
 * @return WP_Term[] Parent product specification terms.
 */
function xfacets_get_product_specifications_parents( $terms ) {
	$parents = array();

	$children     = xfacets_get_product_specifications_values( $terms );
	$children_ids = wp_list_pluck( $children, 'term_id' );
	foreach ( $terms as $term ) {
		if ( $term->parent && ! in_array( $term->term_id, $children_ids ) ) {
			$parents[] = $term;
		}
	}

	return $parents;
}

/**
 * Get the ID of the site's default filter form (set up by `XFacets_Install::setup_default_filter_form()`).
 *
 * @return int
 */
function xfacets_get_default_filter_form_id() {
	return get_option( 'xfacets_default_filter_form_id', 0 );
}

/**
 * The ID of the site's Filters: the one saved filter form that every storefront listing, the
 * shortcode, the block, the PHP helper, REST refinements and the admin editor use.
 *
 * This single shared Filters architecture applies identically to all installations (both Free and
 * Managed Elasticsearch); there is no license or paid tier that enables multiple filter forms.
 * It is the configured default filter form, and only while that form exists. Other saved forms
 * are historical records from pre-0.1.21 releases: they are kept intact in storage, but no
 * storefront or admin path selects them.
 *
 * @return int The configured default form's ID, or 0 when none is configured or it was deleted.
 */
function xfacets_get_site_filter_form_id() {
	$default = absint( xfacets_get_default_filter_form_id() );

	return $default > 0 && xfacets_get_filter_form( $default )->get_id() ? $default : 0;
}

/**
 * Resolve a legacy `form-id` (shortcode attribute or `xfacets_filter_form()` argument) to the
 * site's Filters.
 *
 * All installations use a single shared Filters configuration (no plan or license unlocks
 * multiple filter forms). Omitted, empty or `0`, and the configured default form's own ID, name
 * the site's Filters. Anything else — a legacy pre-0.1.21 form ID, a missing or deleted ID, or a
 * malformed value — is refused so it never silently stands in for the site's Filters.
 *
 * @param mixed $requested Requested form ID.
 * @return int|WP_Error The site's Filters ID; `xfacets_filter_form_unsupported` for a reference to
 *                      anything else, `xfacets_filter_form_missing` when the site has no Filters.
 */
function xfacets_resolve_filter_form_reference( $requested ) {
	$requested = is_int( $requested ) ? (string) $requested : $requested;
	$requested = is_string( $requested ) ? trim( $requested ) : $requested;
	if ( ! in_array( $requested, array( null, '', '0' ), true ) ) {
		if ( ! is_string( $requested ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', $requested ) || absint( xfacets_get_default_filter_form_id() ) !== (int) $requested ) {
			return new WP_Error( 'xfacets_filter_form_unsupported', __( 'This site has one set of Filters. The filter shortcode names another filter form, so it shows nothing. Remove its form-id attribute.', 'xfacets' ) );
		}
	}

	$form_id = xfacets_get_site_filter_form_id();
	if ( 0 === $form_id ) {
		return new WP_Error( 'xfacets_filter_form_missing', __( 'shortcode filter form not found', 'xfacets' ) );
	}

	return $form_id;
}

/**
 * Whether `postmeta` supports transactions. The conditional order write needs it; without it
 * a group of rows cannot be written all or nothing.
 */
function xfacets_postmeta_is_transactional() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking InnoDB engine support for atomic order writes.
	return 'innodb' === strtolower( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->postmeta ) ) );
}

/**
 * Whether the last database query failed; a lock that timed out is one such failure.
 *
 * @phpstan-impure
 */
function xfacets_last_query_failed() {
	global $wpdb;

	return '' !== (string) $wpdb->last_error;
}

/**
 * Persist the shared (default) facet order of a filter form: each facet's `_order` becomes its
 * position in the list. The one write path of the configured order, used by the editor's drag
 * and drop and by Popular Facets' "Apply to default order".
 *
 * The list must name exactly the facets of the form, each once, as positive integers; anything
 * else (a malformed or repeated value, a post that is not a facet of this form, a missing
 * facet) is refused and nothing is written. No row is created: only existing `_order` values
 * change.
 *
 * On InnoDB (the WordPress default) the write is all or nothing: the form's facet rows are
 * locked and written in one database transaction, so either every facet has its new position or
 * none changed, and two writers never interleave. Caches are cleared only after the commit.
 *
 * With `$unchanged`, the write is conditional: the callback runs under that lock, after the
 * caches of the form's facets were cleared, and must return true for the write to go ahead. It
 * reads the form as stored at that moment, so a form edited since the caller looked is refused.
 * A conditional write is refused on a `postmeta` table without transactions (MyISAM), where it
 * could not be made all or nothing; the unconditional editor write still runs there, row by row
 * as before, without that guarantee.
 *
 * @param mixed         $facet_ids Every facet of the form, in the new order.
 * @param int           $form_id   The form.
 * @param callable|null $unchanged Returns whether the form is still what the caller read.
 * @return true|WP_Error `xfacets_facet_order_invalid` for a list that is not the form's facets,
 *                       `xfacets_facet_order_conflict` when `$unchanged` says the form changed,
 *                       `xfacets_facet_order_failed` when the write did not commit.
 */
function xfacets_save_facets_order( $facet_ids, $form_id, $unchanged = null ) {
	global $wpdb;

	$invalid = new WP_Error( 'xfacets_facet_order_invalid', __( 'The order does not name the facets of this filter form.', 'xfacets' ) );
	if ( ! is_array( $facet_ids ) || array() === $facet_ids || ! is_int( $form_id ) || 1 > $form_id ) {
		return $invalid;
	}
	$ids = array();
	foreach ( $facet_ids as $facet_id ) {
		if ( is_int( $facet_id ) ? 1 > $facet_id : ! ( is_string( $facet_id ) && 1 === preg_match( '/^[1-9][0-9]{0,14}$/D', $facet_id ) ) ) {
			return $invalid;
		}
		$ids[] = (int) $facet_id;
	}
	if ( count( array_unique( $ids ) ) !== count( $ids ) ) {
		return $invalid;
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic transactional facet-order update with row locks; caches cleaned via clean_post_cache() after COMMIT.
	$failed        = static function () use ( $wpdb ) {
		$wpdb->query( 'ROLLBACK' );

		return new WP_Error( 'xfacets_facet_order_failed', __( 'The facet order could not be saved.', 'xfacets' ) );
	};
	$transactional = xfacets_postmeta_is_transactional();
	if ( null !== $unchanged && ! $transactional ) {
		return new WP_Error( 'xfacets_facet_order_failed', __( 'The facet order cannot be applied safely: the WordPress postmeta table does not support transactions (InnoDB is required).', 'xfacets' ) );
	}
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
		return $failed();
	}

	// The form's facets as stored now, locked until the commit.
	$members = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT f.post_id FROM {$wpdb->postmeta} f
			JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_type = 'xfacets_facet' AND p.post_status NOT IN ( 'trash', 'auto-draft' )
			WHERE f.meta_key = '_form_id' AND f.meta_value = %s FOR UPDATE",
			(string) $form_id
		)
	);
	if ( xfacets_last_query_failed() ) {
		return $failed();
	}
	$members = array_map( 'intval', $members );
	$sorted  = $ids;
	sort( $members );
	sort( $sorted );
	if ( $members !== $sorted ) {
		$wpdb->query( 'ROLLBACK' );

		return null === $unchanged ? $invalid : new WP_Error( 'xfacets_facet_order_conflict', __( 'The filter form was changed elsewhere. Review it and try again.', 'xfacets' ) );
	}
	// Every setting of those facets is locked too: what `$unchanged` reads cannot change before
	// the commit.
	$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %d per ID.
	$stored = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE post_id IN ( $placeholders ) AND meta_key = '_order' FOR UPDATE", $ids ) );
	if ( xfacets_last_query_failed() ) {
		return $failed();
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %d per ID.
	$wpdb->get_col( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id IN ( $placeholders ) FOR UPDATE", $ids ) );
	if ( xfacets_last_query_failed() ) {
		return $failed();
	}
	$stored = array_map( 'intval', $stored );
	sort( $stored );
	if ( $stored !== $sorted ) {
		// A facet without exactly one stored position: nothing is invented for it.
		return $failed();
	}

	if ( null !== $unchanged ) {
		foreach ( $ids as $facet_id ) {
			clean_post_cache( $facet_id );
		}
		if ( true !== $unchanged() ) {
			$wpdb->query( 'ROLLBACK' );

			return new WP_Error( 'xfacets_facet_order_conflict', __( 'The filter form was changed elsewhere. Review it and try again.', 'xfacets' ) );
		}
	}

	foreach ( $ids as $position => $facet_id ) {
		// phpcs:ignore WordPress.DB.SlowDBQuery -- one indexed row per facet.
		if ( false === $wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => (string) $position ),
			array(
				'post_id'  => $facet_id,
				'meta_key' => '_order',
			)
		) ) {
			return $failed();
		}
	}
	if ( false === $wpdb->query( 'COMMIT' ) ) {
		return $failed();
	}
	// phpcs:enable

	// Only now: a reader must never cache an order that was rolled back.
	foreach ( $ids as $facet_id ) {
		clean_post_cache( $facet_id );
	}

	return true;
}

/**
 * Number of products per page, used to paginate and to compute offsets for facet search results.
 *
 * @return int
 */
function xfacets_get_products_per_page() {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce hook.
	return apply_filters( 'loop_shop_per_page', wc_get_default_products_per_row() * wc_get_default_product_rows_per_page() );
}


/**
 * @see \WP_Query::parse_search()
 *
 * @param $s
 * @param $table
 * @param $columns
 *
 * @return string
 */
function xfacets_mysql_search_by_words( $s, $table, $columns ) {
	global $wpdb;
	$sql = array();

	if ( preg_match_all( '/".*?("|$)|((?<=[\t ",+])|^)[^\t ",+]+/', $s, $matches ) ) {
		$words = xfacets_parse_search_terms( $matches[0] );
		// If the search string has only short terms or stopwords, or is 10+ terms long, match it as sentence.
		if ( empty( $words ) || count( $words ) > 9 ) {
			$words = array( $s );
		}
	} else {
		$words = array( $s );
	}

	foreach ( $words as $word ) {
		// Terms prefixed with '-' should be excluded.
		$include = '-' !== substr( $word, 0, 1 );

		if ( $include ) {
			$like_op  = 'LIKE';
			$andor_op = 'OR';
		} else {
			$like_op  = 'NOT LIKE';
			$andor_op = 'AND';
			$word     = substr( $word, 1 );
		}

		$like = '%' . $wpdb->esc_like( $word ) . '%';

		$sql_term = array();
		foreach ( $columns as $col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table alias, column name, and LIKE/NOT LIKE operator are code-owned allowlisted tokens; search term is prepared.
			$sql_term[] = $wpdb->prepare( "($table.$col $like_op %s)", $like );
		}
		$sql[] = implode( " $andor_op ", $sql_term );
	}

	return '(' . implode( ') AND (', $sql ) . ')';
}


/**
 * @see \WP_Query::parse_search_terms()
 *
 * @param $terms
 *
 * @return array
 */
function xfacets_parse_search_terms( $terms ) {
	$strtolower = function_exists( 'mb_strtolower' ) ? 'mb_strtolower' : 'strtolower';
	$checked    = array();

	$stopwords = xfacets_get_search_stopwords();

	foreach ( $terms as $term ) {
		// Keep before/after spaces when term is for exact match.
		if ( preg_match( '/^".+"$/', $term ) ) {
			$term = trim( $term, "\"'" );
		} else {
			$term = trim( $term, "\"' " );
		}

		// Avoid single A-Z and single dashes.
		if ( ! $term || ( 1 === strlen( $term ) && preg_match( '/^[a-z\-]$/i', $term ) ) ) {
			continue;
		}

		if ( in_array( call_user_func( $strtolower, $term ), $stopwords, true ) ) {
			continue;
		}

		$checked[] = $term;
	}

	return $checked;
}

/**
 * @see \WP_Query::get_search_stopwords()
 * @return mixed|void
 */
function xfacets_get_search_stopwords() {
	// Translators: This is a comma-separated list of very common words that should be excluded from a search, like a, an, and the. These are usually called "stopwords". You should not simply translate these individual words into your language. Instead, look for and provide commonly accepted stopwords in your language.
	$stopwords = array_map(
		'wc_strtolower',
		array_map(
			'trim',
			explode(
				',',
				_x(
					'about,an,are,as,at,be,by,com,for,from,how,in,is,it,of,on,or,that,the,this,to,was,what,when,where,who,will,with,www',
					'Comma-separated list of search stopwords in your language',
					'xfacets'
				)
			)
		)
	);

	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress hook.
	return apply_filters( 'wp_search_stopwords', $stopwords );
}

/**
 * Runtime Search Bar configuration shared by the REST endpoint and frontend renderer.
 *
 * Correction, recent searches and Featured products are always on. They are deliberately not
 * stored settings: the mockup has no controls for them, and a persisted key nobody can reach
 * from wp-admin only pretends to be configurable. Sites that need them off use the filter below.
 *
 * @return array
 */
function xfacets_get_search_bar_runtime_config() {
	$stored = ( new XFacets_Search_Config_Repository() )->get()['search_bar'];
	/**
	 * Filters the runtime Search Bar configuration.
	 *
	 * Read when the Search Bar renders and by the autosuggest endpoint. Every key is sanitized and
	 * clamped after the filter: `minimum_characters` 1–10, `completion_limit` 1–12, `product_limit`
	 * 1–10, `featured_limit` 0–8, `query_ttl` 5–300 and `zero_ttl` 30–3600 seconds. The plugin's
	 * Polylang integration consumes this filter.
	 *
	 * @since Unknown
	 * @xfacets-stability public
	 * @xfacets-backend none
	 * @xfacets-surface page,rest
	 * @xfacets-source-since 0.1.0 42f5d5d3
	 *
	 * @param array $config Configuration: stored settings plus `featured_limit` 4, `show_correction` and `show_recent` true, `query_ttl` 30 and `zero_ttl` 300.
	 * @return array Configuration.
	 */
	$config = (array) apply_filters(
		'xfacets_search_bar_runtime_config',
		array(
			'taxonomy_groups'    => $stored['taxonomy_groups'] ?? array(),
			'results_page_id'    => $stored['results_page_id'],
			'placeholder'        => $stored['placeholder'],
			'minimum_characters' => $stored['minimum_characters'],
			'completion_limit'   => $stored['completion_limit'],
			'product_limit'      => $stored['product_limit'],
			'featured_limit'     => 4,
			'show_correction'    => true,
			'show_recent'        => true,
			'query_ttl'          => 30,
			'zero_ttl'           => 300,
		)
	);

	$groups      = XFacets_Search_Taxonomy_Groups::normalize( $config['taxonomy_groups'] ?? array(), false );
	$placeholder = sanitize_text_field( (string) ( $config['placeholder'] ?? '' ) );
	$placeholder = function_exists( 'mb_substr' ) ? mb_substr( $placeholder, 0, 100 ) : substr( $placeholder, 0, 100 );

	return array(
		'taxonomy_groups'    => is_wp_error( $groups ) ? array() : $groups,
		'results_page_id'    => max( 0, (int) ( $config['results_page_id'] ?? 0 ) ),
		'placeholder'        => $placeholder,
		'minimum_characters' => max( 1, min( 10, (int) ( $config['minimum_characters'] ?? 3 ) ) ),
		'completion_limit'   => max( 1, min( 12, (int) ( $config['completion_limit'] ?? 6 ) ) ),
		'product_limit'      => max( 1, min( 10, (int) ( $config['product_limit'] ?? 5 ) ) ),
		'featured_limit'     => max( 0, min( 8, (int) ( $config['featured_limit'] ?? 4 ) ) ),
		'show_correction'    => ! empty( $config['show_correction'] ),
		'show_recent'        => ! empty( $config['show_recent'] ),
		'query_ttl'          => max( 5, min( 300, (int) ( $config['query_ttl'] ?? 30 ) ) ),
		'zero_ttl'           => max( 30, min( 3600, (int) ( $config['zero_ttl'] ?? 300 ) ) ),
	);
}

/**
 * The facet display conditions, in the order the admin editor offers them.
 *
 * @return array<string, string> Value => label.
 */
function xfacets_get_show_when_options() {
	return array(
		'always'      => __( 'Always', 'xfacets' ),
		'hidden'      => __( 'Never', 'xfacets' ),
		'search_only' => __( 'Search results only', 'xfacets' ),
	);
}

/**
 * Reduce any stored or submitted display condition to a known one.
 *
 * Anything unrecognised — including the empty string a facet saved before this replaced the old
 * boolean `hide` returns — becomes `always`, the visible default. Failing open is deliberate: a
 * facet that quietly stops rendering is much harder to notice than one that renders when it
 * should not.
 *
 * @param mixed $value Raw value.
 * @return string
 */
function xfacets_sanitize_show_when( $value ) {
	$value = is_scalar( $value ) ? (string) $value : '';

	return array_key_exists( $value, xfacets_get_show_when_options() ) ? $value : 'always';
}

/**
 * Whether a facet should be rendered on the current page.
 *
 * Rendering only — the caller still applies the facet to the query regardless of the answer.
 *
 * @param string $show_when      One of `always`, `hidden`, `search_only`.
 * @param bool   $is_search_mode Whether the page is showing results for a global query.
 * @return bool
 */
function xfacets_should_render_facet( $show_when, $is_search_mode ) {
	switch ( xfacets_sanitize_show_when( $show_when ) ) {
		case 'hidden':
			return false;
		case 'search_only':
			return (bool) $is_search_mode;
		default:
			return true;
	}
}

/**
 * Whether the current request is showing results for a global catalog query.
 *
 * Read from the reserved parameter rather than inferred from page markup, so the Vue bootstrap and
 * PHP agree on one definition of "search mode".
 *
 * @return bool
 */
function xfacets_is_search_mode() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public storefront search query URL parameter.
	return isset( $_REQUEST['xfacets_q'] )
		&& is_scalar( $_REQUEST['xfacets_q'] )
		&& '' !== trim( sanitize_text_field( wp_unslash( (string) $_REQUEST['xfacets_q'] ) ) );
	// phpcs:enable
}

/** @return array */
function xfacets_get_search_bar_results_page_status() {
	return ( new XFacets_Search_Config_Repository() )->get_results_page_status( true );
}

/**
 * Whether the Search Bar can do its job on this install.
 *
 * One function decides it, and every Search Bar surface is gated on it: the shortcode, the block,
 * the block's editor preview, the admin tab, and the public autosuggest endpoint.
 *
 * The bar is an Elasticsearch feature end to end, and the WordPress fallback is not a degraded
 * version of it — it is nothing. `XFacets_WP_Query` ignores `$req->suggest` and `$req->aggs`, so it
 * cannot produce completion or correction options, featured products, or the catalog total the
 * Search Bar contract requires. The endpoint would answer 200 with an empty dropdown, which reads
 * as "this store sells nothing", not as "this feature needs Elasticsearch".
 *
 * Rendering nothing is the honest failure. Someone who can edit the page gets an explanation in
 * its place; a visitor gets no control that cannot work.
 *
 * The filter is the seam for a site that has taken responsibility for suggestions itself — a
 * headless front-end serving its own, typically. Turning it on does not add a fallback; it only
 * stops the gating.
 *
 * @return bool
 */
function xfacets_search_bar_is_available() {
	$settings  = XFacets_Admin_Settings::get_settings()['general'];
	$available = 'elastic-search' === ( $settings['product']['filter_mode'] ?? 'wp-query' );
	$app       = function_exists( 'xfacets' ) ? xfacets() : null;
	$services  = is_object( $app ) ? get_object_vars( $app ) : array();
	$transport = $services['product_transport'] ?? null;
	$available = $available
		&& is_object( $transport )
		&& method_exists( $transport, 'supports_suggestions' )
		&& $transport->supports_suggestions();

	/**
	 * Filters whether the Search Bar is available.
	 *
	 * Gates the shortcode, the block, the editor preview, the admin tab and the autosuggest endpoint.
	 * The default is true only when managed Elasticsearch serves products and the transport supports
	 * suggestions. Returning true does not add a fallback; it only stops the gating. The result is
	 * cast to bool.
	 *
	 * @since Unknown
	 * @xfacets-stability advanced
	 * @xfacets-backend managed
	 * @xfacets-surface page,rest,admin
	 * @xfacets-source-since 0.1.0 89a4a498
	 *
	 * @param bool $available Result of the built-in availability check.
	 * @return bool Whether the Search Bar is available.
	 */
	return (bool) apply_filters( 'xfacets_search_bar_is_available', $available );
}

/**
 * Why the Search Bar is not rendering, phrased for someone who can act on it.
 *
 * Kept next to the gate so every surface says the same thing, and so the wording is translated
 * once rather than in each of the four places that needs it.
 *
 * @return string Empty when the bar is available.
 */
function xfacets_get_search_bar_unavailable_reason() {
	if ( xfacets_search_bar_is_available() ) {
		return '';
	}

	return __( 'The XFacets Search Bar needs the managed Elasticsearch suggestions capability. It is not available for the active search transport, so the bar is not displayed.', 'xfacets' );
}
