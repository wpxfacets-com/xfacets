<?php
/**
 * The Search Bar's single source of truth for languages.
 *
 * Three call sites used to derive a language independently — the admin editor, the config
 * repository and the public REST endpoint — and they did not agree. `determine_locale()` returns
 * the *user's* profile locale inside wp-admin, so an editor whose profile is `de_DE` on an
 * `en_US` site saved Trending entries under `de_DE` while the frontend asked for `en_US`. The
 * entries were stored, validated and then silently never rendered.
 *
 * Everything now resolves through this file, and `get_locale()` — the site's language — is the
 * only origin.
 *
 * @package XFacets/Search
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every language the Search Bar may store and serve.
 *
 * The pilot ships one. The filter is the multilingual seam: a WPML/Polylang site lists its
 * indexed locales and the admin editor, stored entries and the public endpoint all follow.
 *
 * It must stay an allowlist. `lang` is part of the suggest response cache key, so accepting
 * arbitrary values would let a single visitor mint unlimited cache entries and uncached
 * Elasticsearch requests — the rate limiter bounds request volume, not key cardinality.
 *
 * @return string[] Normalized locales; never empty.
 */
function xfacets_get_search_bar_languages() {
	$site = xfacets_normalize_search_bar_language( get_locale() );
	/**
	 * Filters the languages the Search Bar may store and serve.
	 *
	 * Read by the Search Bar admin editor, its stored configuration, the autosuggest endpoint and the
	 * Trending allowlist. Values are normalized and de-duplicated, and the list is never empty. It
	 * must stay an allowlist: the language is part of the suggest response cache key.
	 *
	 * @since Unknown
	 * @xfacets-stability advanced
	 * @xfacets-backend none
	 * @xfacets-surface page,rest,admin
	 * @xfacets-source-since 0.1.0 2dd88d77
	 *
	 * @param string[] $languages Normalized locales. Default: the site locale.
	 * @return string[] Locales.
	 */
	$languages = (array) apply_filters( 'xfacets_search_bar_languages', array( $site ) );
	$allowed   = array();

	foreach ( $languages as $language ) {
		$language = xfacets_normalize_search_bar_language( $language );
		if ( '' !== $language && ! in_array( $language, $allowed, true ) ) {
			$allowed[] = $language;
		}
	}

	return empty( $allowed ) ? array( $site ) : $allowed;
}

/**
 * The language new Trending entries are stored under and unresolvable requests fall back to.
 *
 * On a multilingual site `get_locale()` already follows the language of the page being rendered,
 * so this stays correct once the allowlist filter is populated.
 *
 * @return string
 */
function xfacets_get_default_search_bar_language() {
	return xfacets_resolve_search_bar_language( get_locale() );
}

/**
 * Resolve any submitted or stored language to one the site actually serves.
 *
 * @param mixed $value Requested language.
 * @return string
 */
function xfacets_resolve_search_bar_language( $value ) {
	$value   = xfacets_normalize_search_bar_language( $value );
	$allowed = xfacets_get_search_bar_languages();

	return in_array( $value, $allowed, true ) ? $value : reset( $allowed );
}

/**
 * Reduce a locale to the bounded `xx_XX` shape used as a cache-key component.
 *
 * @param mixed $value Raw locale.
 * @return string
 */
function xfacets_normalize_search_bar_language( $value ) {
	$value = is_scalar( $value ) ? str_replace( '-', '_', (string) $value ) : '';
	$value = preg_replace( '/[^A-Za-z0-9_]/', '', $value );

	return substr( (string) $value, 0, 20 );
}
