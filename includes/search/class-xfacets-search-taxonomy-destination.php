<?php
/**
 * Taxonomy browse destinations.
 *
 * @package XFacets/Search
 */
defined( 'ABSPATH' ) || exit;

/** Resolves fresh URLs without inheriting the current request's selections. */
class XFacets_Search_Taxonomy_Destination {
	/**
	 *
	 * @param array   $group Group.
	 *
	 * @param WP_Term $term Term.
	 *
	 * @param string  $language Language.
	 *
	 * @return string
	 */
	public function resolve( $group, $term, $language ) {
		if ( 'archive' === $group['destination'] ) {
			$url = get_term_link( $term );
			$url = is_wp_error( $url ) ? '' : $url;
		} else {
			$facet  = XFacets_Search_Taxonomy_Groups::facet( $group['facet_id'], $term->taxonomy );
			$status = ( new XFacets_Search_Config_Repository() )->get_results_page_status( true );
			$url    = $facet && $status['url'] ? add_query_arg( xfacets_get_facet_prefix() . $facet->get_slug(), $term->slug, $status['url'] ) : '';
		}
		/**
		 * Filters one fresh taxonomy browse URL. Return an empty string to suppress the destination.
		 *
		 * Site integrations may return translated custom routes (for example /cat/{slug}/).
		 * The route must implement the group's taxonomy and descendant policy, and start without
		 * a text query, previous selections or pagination. Do not derive it from the request URL.
		 *
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-backend none
		 * @xfacets-surface rest
		 *
		 * @param string  $url      Fresh archive or filtered results URL.
		 *
		 * @param WP_Term $term     Destination term in the current catalogue language.
		 *
		 * @param array   $group    Normalized group settings.
		 *
		 * @param string  $language Canonical catalogue language.
		 *
		 * @return string Browse URL, or empty to hide the term.
		 */
		return esc_url_raw( (string) apply_filters( 'xfacets_search_bar_taxonomy_destination_url', $url, $term, $group, $language ), array( 'http', 'https' ) );
	}
}
