<?php
/**
 * Canonical catalogue-language discovery and product attribution.
 *
 * This layer deliberately knows nothing about Elasticsearch targets. It produces the bounded
 * semantic manifest that a later transport layer can attach to a full-sync request.
 *
 * @package XFacets/Search
 */

defined( 'ABSPATH' ) || exit;

/** Maximum number of active catalogue languages accepted from any provider. */
const XFACETS_MAX_CATALOG_LANGUAGES = 100;

/**
 * Normalize a provider language identifier into the canonical manifest-key shape.
 *
 * @param mixed $value Provider language identifier.
 * @return string Empty when invalid.
 */
function xfacets_normalize_catalog_language( $value ) {
	if ( ! is_scalar( $value ) ) {
		return '';
	}

	$value = strtolower( str_replace( '_', '-', trim( (string) $value ) ) );

	if ( '' === $value || strlen( $value ) > 20 || ! preg_match( '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/', $value ) ) {
		return '';
	}

	return $value;
}

/**
 * Normalize and validate a WordPress locale without silently truncating it.
 *
 * @param mixed $value Provider locale.
 * @return string Empty when invalid.
 */
function xfacets_normalize_catalog_locale( $value ) {
	if ( ! is_scalar( $value ) ) {
		return '';
	}

	$value = str_replace( '-', '_', trim( (string) $value ) );

	if ( '' === $value || strlen( $value ) > 20 || ! preg_match( '/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,8}){0,2}$/', $value ) ) {
		return '';
	}

	return $value;
}

/**
 * Resolve the analyzer frozen into one language partition.
 *
 * Neutral is a valid automatic result for a language whose morphology is not shipped. An explicit
 * profile, however, is always validated and never falls back: a misspelling must fail preflight.
 *
 * @param string      $language         Canonical language key.
 * @param string      $locale           Normalized source locale.
 * @param string|null $explicit_profile Optional provider override.
 * @param string      $adapter          Attribution adapter name.
 * @return array{profile:string,resolution:string}|WP_Error
 */
function xfacets_resolve_catalog_language_analyzer( $language, $locale, $explicit_profile = null, $adapter = 'custom' ) {
	/**
	 * Filters the analyzer profile of one catalogue language while the language manifest is built.
	 *
	 * Return null to derive the profile from the locale. Any other value is explicit and is validated
	 * without fallback: an unknown profile fails the manifest build. Takes effect on the next full sync.
	 *
	 * @since Unknown
	 * @xfacets-stability advanced
	 * @xfacets-backend managed
	 * @xfacets-surface sync,admin
	 * @xfacets-source-since 0.1.3 7019cdef
	 *
	 * @param string|null $explicit_profile Explicit profile from the language definition, or null.
	 * @param string      $language         Canonical language key.
	 * @param string      $locale           Normalized source locale.
	 * @param string      $adapter          Catalogue-language adapter.
	 * @return string|null Explicit profile, or null to derive it.
	 */
	$explicit_profile = apply_filters(
		'xfacets_catalog_language_analyzer_profile',
		$explicit_profile,
		$language,
		$locale,
		$adapter
	);

	if ( null !== $explicit_profile ) {
		if ( ! xfacets_is_supported_analyzer_profile( $explicit_profile ) ) {
			return new WP_Error(
				'xfacets_unknown_analyzer_profile',
				sprintf(
					/* translators: 1: profile name, 2: language key, 3: source locale. */
					__( 'Unknown analyzer profile "%1$s" for catalogue language "%2$s" (%3$s).', 'xfacets' ),
					is_scalar( $explicit_profile ) ? (string) $explicit_profile : gettype( $explicit_profile ),
					$language,
					$locale
				)
			);
		}

		return array(
			'profile'    => $explicit_profile,
			'resolution' => 'explicit',
		);
	}

	$profile = xfacets_map_locale_to_analyzer_profile( $locale );

	return array(
		'profile'    => $profile,
		'resolution' => xfacets_get_default_analyzer_profile() === $profile
			? 'unsupported_language_neutral'
			: 'locale',
	);
}

/**
 * Select the installed catalogue-language adapter.
 *
 * Running Polylang and WPML together is ambiguous and fails rather than guessing. A code-owned
 * custom provider can select `custom` through the filter and supply definitions/attribution via
 * the two provider filters below.
 *
 * @return string|WP_Error
 */
function xfacets_get_catalog_language_adapter() {
	$has_polylang = function_exists( 'pll_languages_list' ) && function_exists( 'pll_get_post_language' );
	$has_wpml     = defined( 'ICL_SITEPRESS_VERSION' );
	$adapter      = 'site';

	if ( $has_polylang && $has_wpml ) {
		$adapter = 'ambiguous';
	} elseif ( $has_polylang ) {
		$adapter = 'polylang';
	} elseif ( $has_wpml ) {
		$adapter = 'wpml';
	}

	/**
	 * Filters the catalogue-language adapter.
	 *
	 * Runs on every catalogue-language resolution: storefront and REST queries, sync and admin. The
	 * detected value is `site`, `polylang`, `wpml` or `ambiguous` (both plugins active). After the
	 * filter, `ambiguous` and any value other than `site`, `polylang`, `wpml` or `custom` return an
	 * error instead of a language.
	 *
	 * @since Unknown
	 * @xfacets-stability advanced
	 * @xfacets-backend managed,wordpress
	 * @xfacets-surface any
	 * @xfacets-source-since 0.1.3 7019cdef
	 *
	 * @param string $adapter Detected adapter.
	 * @return string Adapter name.
	 */
	$adapter = apply_filters( 'xfacets_catalog_language_adapter', $adapter );

	if ( 'ambiguous' === $adapter ) {
		return new WP_Error(
			'xfacets_ambiguous_catalog_language_adapter',
			__( 'Both Polylang and WPML are active. Select one catalogue-language adapter explicitly.', 'xfacets' )
		);
	}

	if ( ! is_string( $adapter ) || ! in_array( $adapter, array( 'site', 'polylang', 'wpml', 'custom' ), true ) ) {
		return new WP_Error(
			'xfacets_invalid_catalog_language_adapter',
			__( 'The configured catalogue-language adapter is invalid.', 'xfacets' )
		);
	}

	return $adapter;
}

/**
 * Enumerate active language definitions for one adapter.
 *
 * @param string $adapter Valid adapter name.
 * @return array|WP_Error
 */
function xfacets_get_catalog_language_definitions( $adapter ) {
	$definitions = array();

	if ( 'site' === $adapter ) {
		$locale      = xfacets_normalize_catalog_locale( get_locale() );
		$definitions = array(
			array(
				'language' => strtok( strtolower( $locale ), '_' ),
				'locale'   => $locale,
			),
		);
	} elseif ( 'polylang' === $adapter ) {
		$slugs   = array_values( (array) pll_languages_list( array( 'fields' => 'slug' ) ) );
		$locales = array_values( (array) pll_languages_list( array( 'fields' => 'locale' ) ) );

		if ( count( $slugs ) !== count( $locales ) ) {
			return new WP_Error(
				'xfacets_invalid_polylang_language_list',
				__( 'Polylang returned language and locale lists with different lengths.', 'xfacets' )
			);
		}

		foreach ( $slugs as $position => $slug ) {
			$definitions[] = array(
				'language' => $slug,
				'locale'   => $locales[ $position ],
			);
		}
	} elseif ( 'wpml' === $adapter ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
		$languages = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );

		if ( ! is_array( $languages ) ) {
			return new WP_Error(
				'xfacets_invalid_wpml_language_list',
				__( 'WPML did not return an active-language list.', 'xfacets' )
			);
		}

		foreach ( $languages as $key => $details ) {
			if ( ! is_array( $details ) ) {
				$definitions[] = $details;
				continue;
			}

			$definitions[] = array(
				'language' => $details['language_code'] ?? $key,
				'locale'   => $details['default_locale'] ?? '',
			);
		}
	}

	/**
	 * Filters the active catalogue-language definitions.
	 *
	 * Read wherever languages are resolved or listed: storefront and REST queries, sync and admin.
	 * Each entry may contain only `language`, `locale` and optionally `analyzer_profile`; the manifest
	 * builder keeps a strict projection and drops provider metadata.
	 *
	 * @since Unknown
	 * @xfacets-stability advanced
	 * @xfacets-backend managed,wordpress
	 * @xfacets-surface any
	 * @xfacets-source-since 0.1.3 7019cdef
	 *
	 * @param array  $definitions Provider definitions.
	 * @param string $adapter     Adapter name.
	 * @return array Definitions.
	 */
	return apply_filters( 'xfacets_catalog_language_definitions', $definitions, $adapter );
}

/**
 * Resolve the active catalogue-language context for the current request.
 *
 * Provider-specific discovery stays behind this boundary so consumers can use the canonical
 * language, provider language key, or WordPress locale without branching on the adapter.
 *
 * @param string|null $adapter Optional already-resolved adapter.
 * @return array{adapter:string,language:string,provider_language:string,locale:string}|WP_Error
 */
function xfacets_get_current_catalog_language_context( $adapter = null ) {
	if ( null === $adapter ) {
		$adapter = xfacets_get_catalog_language_adapter();
	}
	if ( is_wp_error( $adapter ) ) {
		return $adapter;
	}

	$candidate = '';
	if ( 'site' === $adapter ) {
		$locale    = xfacets_normalize_catalog_locale( get_locale() );
		$candidate = strtok( strtolower( $locale ), '_' );
	} elseif ( 'polylang' === $adapter && function_exists( 'pll_current_language' ) ) {
		$candidate = pll_current_language( 'slug' );
	} elseif ( 'wpml' === $adapter ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
		$candidate = apply_filters( 'wpml_current_language', null );
	}

	/**
	 * Filters the current catalogue-language candidate.
	 *
	 * Runs on every storefront and REST query and wherever the current language is resolved. The
	 * result is normalized and must match an active definition, otherwise resolution fails. The
	 * plugin's facet-order visibility probe and the site MCP facet-count reader
	 * (`XFacets_Facet_Count_Reader`) also add a callback at `PHP_INT_MAX` while they run.
	 *
	 * @since Unknown
	 * @xfacets-stability advanced
	 * @xfacets-backend managed,wordpress
	 * @xfacets-surface any
	 * @xfacets-source-since 0.1.3 a9931c6d
	 *
	 * @param string $candidate Provider language candidate.
	 * @param string $adapter   Adapter name.
	 * @return string Language candidate.
	 */
	$candidate   = apply_filters( 'xfacets_current_catalog_language', $candidate, $adapter );
	$language    = xfacets_normalize_catalog_language( $candidate );
	$definitions = xfacets_get_catalog_language_definitions( $adapter );
	if ( is_wp_error( $definitions ) ) {
		return $definitions;
	}

	foreach ( $definitions as $definition ) {
		if ( is_array( $definition ) ) {
			$key = xfacets_normalize_catalog_language( $definition['language'] ?? '' );
			if ( '' !== $language && $language === $key ) {
				return array(
					'adapter'           => $adapter,
					'language'          => $language,
					'provider_language' => (string) ( $definition['language'] ?? '' ),
					'locale'            => xfacets_normalize_catalog_locale( $definition['locale'] ?? '' ),
				);
			}
		}
	}

	return new WP_Error(
		'xfacets_invalid_current_catalog_language',
		__( 'The current request does not resolve to one active catalogue language.', 'xfacets' )
	);
}

/**
 * Resolve the canonical language for the current request without trusting a browser parameter.
 *
 * @param string|null $adapter Optional already-resolved adapter.
 * @return string|WP_Error
 */
function xfacets_get_current_catalog_language( $adapter = null ) {
	$context = xfacets_get_current_catalog_language_context( $adapter );
	if ( is_wp_error( $context ) ) {
		return $context;
	}

	return $context['language'];
}

/**
 * Resolve a configured page to the current catalogue-language translation.
 *
 * Provider translation stays here with language discovery. Missing translations fail closed
 * so a Search Bar cannot submit a German query to an English results page.
 *
 * @param int $page_id Configured WordPress page ID.
 * @return int|WP_Error Current-language page ID, or an unavailable translation.
 */
function xfacets_get_current_catalog_page_id( $page_id ) {
	$context = xfacets_get_current_catalog_language_context();
	if ( is_wp_error( $context ) ) {
		return $context;
	}

	$translated = 'site' === $context['adapter'] ? $page_id : null;
	if ( 'polylang' === $context['adapter'] && function_exists( 'pll_get_post' ) ) {
		$translated = pll_get_post( $page_id, $context['provider_language'] );
	} elseif ( 'wpml' === $context['adapter'] ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
		$translated = apply_filters( 'wpml_object_id', $page_id, 'page', false, $context['provider_language'] );
	}

	/**
	 * Filters the current-language translation of a configured page, such as the Search results page.
	 *
	 * Runs when the Search Bar renders and resolves its results URL. The result must be an integer
	 * of at least 1; anything else fails closed as an unavailable translation.
	 *
	 * @since Unknown
	 * @xfacets-stability advanced
	 * @xfacets-backend none
	 * @xfacets-surface page
	 * @xfacets-source-since 0.1.14 d23d1985
	 *
	 * @param int|null $translated Provider translation ID, or null.
	 * @param int      $page_id    Configured page ID.
	 * @param array    $context    Validated catalogue-language context.
	 * @return int|null Translated page ID.
	 */
	$translated = apply_filters( 'xfacets_catalog_language_page_id', $translated, $page_id, $context );
	if ( ! is_int( $translated ) || $translated < 1 ) {
		return new WP_Error(
			'xfacets_results_page_translation_unavailable',
			__( 'The Search results page has no valid translation in the current catalogue language.', 'xfacets' )
		);
	}

	return $translated;
}

/**
 * Resolve the WordPress locale for the current catalogue language.
 *
 * @param string|null $adapter Optional already-resolved adapter.
 * @return string|WP_Error
 */
function xfacets_get_current_catalog_locale( $adapter = null ) {
	$context = xfacets_get_current_catalog_language_context( $adapter );
	if ( is_wp_error( $context ) ) {
		return $context;
	}
	if ( '' === $context['locale'] ) {
		return new WP_Error(
			'xfacets_invalid_current_catalog_locale',
			__( 'The current catalogue language does not resolve to a valid locale.', 'xfacets' )
		);
	}

	return $context['locale'];
}

/**
 * Resolve the provider language key that must accompany storefront REST requests.
 *
 * Polylang needs its original, non-canonicalized slug in the `lang` query parameter. Other
 * built-in adapters establish their current language without a browser-supplied REST parameter.
 *
 * @param string|null $adapter Optional already-resolved adapter.
 * @return string|WP_Error Empty when the adapter needs no REST language parameter.
 */
function xfacets_get_current_catalog_rest_language( $adapter = null ) {
	$context = xfacets_get_current_catalog_language_context( $adapter );
	if ( is_wp_error( $context ) ) {
		return $context;
	}

	return 'polylang' === $context['adapter'] ? $context['provider_language'] : '';
}

/**
 * Resolve the one active catalogue language that owns legacy, previously unscoped data.
 *
 * This is deliberately separate from the current-request language. Database upgrades and legacy
 * CSV imports must never depend on whichever frontend language happened to be active.
 *
 * @param string|null $adapter Optional already-resolved adapter.
 * @return string|WP_Error
 */
function xfacets_get_default_catalog_language( $adapter = null ) {
	if ( null === $adapter ) {
		$adapter = xfacets_get_catalog_language_adapter();
	}
	if ( is_wp_error( $adapter ) ) {
		return $adapter;
	}

	$candidate = '';
	if ( 'site' === $adapter ) {
		$locale    = xfacets_normalize_catalog_locale( get_locale() );
		$candidate = strtok( strtolower( $locale ), '_' );
	} elseif ( 'polylang' === $adapter && function_exists( 'pll_default_language' ) ) {
		$candidate = pll_default_language( 'slug' );
	} elseif ( 'wpml' === $adapter ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
		$candidate = apply_filters( 'wpml_default_language', null );
	}

	/**
	 * Filters the default catalogue-language candidate.
	 *
	 * Read wherever the default language is resolved: storefront, sync, synonyms and admin. The result
	 * is normalized and must match an active definition, otherwise resolution fails.
	 *
	 * @since Unknown
	 * @xfacets-stability advanced
	 * @xfacets-backend managed,wordpress
	 * @xfacets-surface any
	 * @xfacets-source-since 0.1.3 125360e0
	 *
	 * @param string $candidate Provider default-language candidate.
	 * @param string $adapter   Adapter name.
	 * @return string Language candidate.
	 */
	$candidate   = apply_filters( 'xfacets_default_catalog_language', $candidate, $adapter );
	$language    = xfacets_normalize_catalog_language( $candidate );
	$definitions = xfacets_get_catalog_language_definitions( $adapter );
	if ( is_wp_error( $definitions ) ) {
		return $definitions;
	}

	$active = array();
	foreach ( $definitions as $definition ) {
		if ( is_array( $definition ) ) {
			$key = xfacets_normalize_catalog_language( $definition['language'] ?? '' );
			if ( '' !== $key ) {
				$active[ $key ] = true;
			}
		}
	}
	if ( '' === $language || ! isset( $active[ $language ] ) ) {
		return new WP_Error(
			'xfacets_invalid_default_catalog_language',
			__( 'The site does not resolve to one active default catalogue language.', 'xfacets' )
		);
	}

	return $language;
}

/** Whether a canonical language is present in the active provider definitions. */
function xfacets_is_active_catalog_language( $language, $adapter = null ) {
	$language = xfacets_normalize_catalog_language( $language );
	if ( '' === $language ) {
		return false;
	}
	if ( null === $adapter ) {
		$adapter = xfacets_get_catalog_language_adapter();
	}
	if ( is_wp_error( $adapter ) ) {
		return false;
	}
	$definitions = xfacets_get_catalog_language_definitions( $adapter );
	if ( is_wp_error( $definitions ) ) {
		return false;
	}
	foreach ( $definitions as $definition ) {
		if ( is_array( $definition ) && $language === xfacets_normalize_catalog_language( $definition['language'] ?? '' ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Return the provider language candidate(s) for one eligible product.
 *
 * @param int    $post_id Product post ID.
 * @param string $adapter Adapter name.
 * @return mixed Scalar, array, or WP_Error; validated by the manifest builder.
 */
function xfacets_get_catalog_product_languages( $post_id, $adapter ) {
	$candidates = array();

	if ( 'site' === $adapter ) {
		$locale     = xfacets_normalize_catalog_locale( get_locale() );
		$candidates = strtok( strtolower( $locale ), '_' );
	} elseif ( 'polylang' === $adapter ) {
		$candidates = pll_get_post_language( $post_id, 'slug' );
	} elseif ( 'wpml' === $adapter ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
		$details    = apply_filters( 'wpml_post_language_details', null, $post_id );
		$candidates = is_array( $details ) ? ( $details['language_code'] ?? '' ) : '';
	}

	/**
	 * Filters the catalogue-language attribution of one product.
	 *
	 * Runs for full-sync language attribution and for incremental writes. A scalar is the normal case;
	 * an array is accepted only so that an ambiguous custom attribution is detected and rejected
	 * instead of being collapsed. The manifest builder validates the result.
	 *
	 * @since Unknown
	 * @xfacets-stability advanced
	 * @xfacets-backend managed
	 * @xfacets-surface sync
	 * @xfacets-source-since 0.1.3 7019cdef
	 *
	 * @param mixed  $candidates Provider language candidate or candidates.
	 * @param int    $post_id    Product post ID.
	 * @param string $adapter    Adapter name.
	 * @return mixed Language candidate or candidates.
	 */
	return apply_filters( 'xfacets_catalog_product_languages', $candidates, $post_id, $adapter );
}

/**
 * Read the same root-product population the current full sync considers eligible.
 *
 * @return int[]|WP_Error
 */
function xfacets_get_catalog_language_eligible_product_ids() {
	if ( ! class_exists( 'WP_Query' ) ) {
		return new WP_Error(
			'xfacets_catalog_language_query_unavailable',
			__( 'WordPress product querying is unavailable.', 'xfacets' )
		);
	}

	/** This filter is documented in includes/indexables/class-xfacets-product-indexable.php */
	$post_types = (array) apply_filters( 'xfacets_indexable_product_types', array( 'product' ) );
	$args       = array(
		'posts_per_page'   => -1,
		'post_type'        => $post_types,
		'post_status'      => 'publish',
		'orderby'          => 'ID',
		'order'            => 'ASC',
		'fields'           => 'ids',
		'no_found_rows'    => true,
		'has_password'     => false,
		// Polylang and WPML must not let an ambient frontend/admin/CLI language hide products.
		'lang'             => '',
		'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Intentional: full-sync manifest must count every eligible product regardless of ambient language.
	);

	/**
	 * Filters the `WP_Query` arguments of the full-sync eligible product population.
	 *
	 * Read during the full-sync language preflight. The resulting product count is what the language
	 * manifest expects the sync to deliver. The result is only cast to an array.
	 *
	 * @since Unknown
	 * @xfacets-stability advanced
	 * @xfacets-backend managed
	 * @xfacets-surface sync
	 * @xfacets-source-since 0.1.3 7019cdef
	 *
	 * @param array $args Full-catalogue preflight query arguments.
	 * @return array Query arguments.
	 */
	$args  = (array) apply_filters( 'xfacets_catalog_language_eligible_query_args', $args );
	$query = new WP_Query( $args );

	return is_array( $query->posts ) ? $query->posts : array();
}

/**
 * Resolve the explicit full-sync corpus for one canonical manifest language.
 *
 * Polylang receives an explicit `lang` query. WPML is switched only around the bounded query and
 * is restored even when query construction throws. Custom adapters own the final query args.
 *
 * @param string $language Canonical active language.
 * @param string $adapter  Adapter name.
 * @return int[]|WP_Error
 */
function xfacets_get_catalog_language_product_ids( $language, $adapter ) {
	$language = xfacets_normalize_catalog_language( $language );
	if ( '' === $language || ! class_exists( 'WP_Query' ) ) {
		return new WP_Error(
			'xfacets_catalog_language_query_unavailable',
			__( 'A valid language-scoped WordPress product query is unavailable.', 'xfacets' )
		);
	}

	$args = array(
		'posts_per_page'   => -1,
		/** This filter is documented in includes/indexables/class-xfacets-product-indexable.php */
		'post_type'        => (array) apply_filters( 'xfacets_indexable_product_types', array( 'product' ) ),
		'post_status'      => 'publish',
		'orderby'          => 'ID',
		'order'            => 'ASC',
		'fields'           => 'ids',
		'no_found_rows'    => true,
		'has_password'     => false,
		'suppress_filters' => 'site' === $adapter,
	);
	if ( 'polylang' === $adapter ) {
		$args['lang'] = $language;
	}
	/**
	 * Filters the `WP_Query` arguments of one catalogue language's product corpus.
	 *
	 * Used by the full sync and by the WordPress fallback. Registering any callback (`has_filter()`)
	 * switches the fallback's language restriction from an `EXISTS` clause to an explicit product ID
	 * list built from this query. The result is only cast to an array.
	 *
	 * @since Unknown
	 * @xfacets-stability advanced
	 * @xfacets-backend managed,wordpress
	 * @xfacets-surface sync,page,rest
	 * @xfacets-source-since 0.1.3 a9931c6d
	 *
	 * @param array  $args     Corpus query arguments.
	 * @param string $language Canonical language key.
	 * @param string $adapter  Adapter name.
	 * @return array Query arguments.
	 */
	$args = (array) apply_filters( 'xfacets_catalog_language_product_query_args', $args, $language, $adapter );

	try {
		if ( 'wpml' === $adapter ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
			do_action( 'wpml_switch_language', $language );
		}
		$query = new WP_Query( $args );
	} finally {
		if ( 'wpml' === $adapter ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
			do_action( 'wpml_switch_language', null );
		}
	}

	return is_array( $query->posts ) ? array_values( array_map( 'intval', $query->posts ) ) : array();
}

/**
 * Validate definitions and attribute every eligible product exactly once.
 *
 * @param array    $definitions Raw provider definitions.
 * @param int[]    $eligible_product_ids Complete eligible root-product population.
 * @param callable $attributor Callback receiving a product ID and returning candidate language(s).
 * @param string   $adapter Provider name used for diagnostics and analyzer overrides.
 * @return array|WP_Error Canonical manifest.
 */
function xfacets_build_catalog_language_manifest( $definitions, $eligible_product_ids, $attributor, $adapter = 'custom' ) {
	if ( ! is_array( $definitions ) || empty( $definitions ) || count( $definitions ) > XFACETS_MAX_CATALOG_LANGUAGES ) {
		return new WP_Error(
			'xfacets_invalid_catalog_language_manifest_size',
			__( 'The catalogue-language manifest must contain between 1 and 100 active languages.', 'xfacets' )
		);
	}

	if ( ! is_array( $eligible_product_ids ) || ! is_callable( $attributor ) ) {
		return new WP_Error(
			'xfacets_invalid_catalog_language_preflight',
			__( 'Catalogue-language preflight input is invalid.', 'xfacets' )
		);
	}

	$manifest = array();

	foreach ( $definitions as $definition ) {
		if ( ! is_array( $definition ) ) {
			return new WP_Error(
				'xfacets_invalid_catalog_language',
				__( 'A catalogue-language definition is invalid.', 'xfacets' )
			);
		}

		$language = xfacets_normalize_catalog_language( $definition['language'] ?? '' );
		$locale   = xfacets_normalize_catalog_locale( $definition['locale'] ?? '' );

		if ( '' === $language || '' === $locale ) {
			return new WP_Error(
				'xfacets_invalid_catalog_language',
				__( 'A catalogue-language key or locale is invalid.', 'xfacets' )
			);
		}

		if ( isset( $manifest[ $language ] ) ) {
			return new WP_Error(
				'xfacets_duplicate_catalog_language',
				/* translators: %s: normalized catalogue language code. */
				sprintf( __( 'Catalogue language "%s" is duplicated.', 'xfacets' ), $language )
			);
		}

		$explicit = array_key_exists( 'analyzer_profile', $definition ) ? $definition['analyzer_profile'] : null;
		$analyzer = xfacets_resolve_catalog_language_analyzer( $language, $locale, $explicit, $adapter );

		if ( is_wp_error( $analyzer ) ) {
			return $analyzer;
		}

		$manifest[ $language ] = array(
			'language'            => $language,
			'locale'              => $locale,
			'eligible_products'   => 0,
			'analyzer_profile'    => $analyzer['profile'],
			'analyzer_resolution' => $analyzer['resolution'],
		);
	}

	$seen = array();

	foreach ( $eligible_product_ids as $post_id ) {
		if ( ! is_int( $post_id ) && ! ctype_digit( (string) $post_id ) ) {
				return new WP_Error(
					'xfacets_invalid_eligible_product',
					__( 'An eligible product ID is invalid.', 'xfacets' )
				);
		}

		$post_id = (int) $post_id;
		if ( $post_id < 1 || isset( $seen[ $post_id ] ) ) {
			return new WP_Error(
				'xfacets_invalid_eligible_product',
				/* translators: %d: WooCommerce product ID. */
				sprintf( __( 'Eligible product ID %d is invalid or duplicated.', 'xfacets' ), $post_id )
			);
		}
		$seen[ $post_id ] = true;

		$candidates = call_user_func( $attributor, $post_id );
		if ( is_wp_error( $candidates ) ) {
			return $candidates;
		}

		$candidates = is_array( $candidates ) ? $candidates : array( $candidates );
		$normalized = array();

		foreach ( $candidates as $candidate ) {
			$candidate = xfacets_normalize_catalog_language( $candidate );
			if ( '' !== $candidate && ! in_array( $candidate, $normalized, true ) ) {
				$normalized[] = $candidate;
			}
		}

		if ( empty( $normalized ) ) {
			return new WP_Error(
				'xfacets_missing_product_language',
				/* translators: %d: WooCommerce product ID. */
				sprintf( __( 'Eligible product %d has no catalogue language.', 'xfacets' ), $post_id )
			);
		}

		if ( 1 !== count( $normalized ) ) {
			return new WP_Error(
				'xfacets_ambiguous_product_language',
				/* translators: %d: WooCommerce product ID. */
				sprintf( __( 'Eligible product %d has more than one catalogue language.', 'xfacets' ), $post_id )
			);
		}

		$language = reset( $normalized );
		if ( ! isset( $manifest[ $language ] ) ) {
			return new WP_Error(
				'xfacets_product_language_outside_manifest',
				sprintf(
					/* translators: 1: WooCommerce product ID, 2: catalogue language code. */
					__( 'Eligible product %1$d uses inactive catalogue language "%2$s".', 'xfacets' ),
					$post_id,
					$language
				)
			);
		}

		++$manifest[ $language ]['eligible_products'];
	}

	ksort( $manifest, SORT_STRING );

	return array_values( $manifest );
}

/**
 * Produce the complete canonical manifest for full-sync preflight.
 *
 * @param int[]|null $eligible_product_ids Optional already-resolved eligible population.
 * @return array|WP_Error
 */
function xfacets_get_catalog_language_manifest( $eligible_product_ids = null ) {
	$adapter = xfacets_get_catalog_language_adapter();
	if ( is_wp_error( $adapter ) ) {
		return $adapter;
	}

	$definitions = xfacets_get_catalog_language_definitions( $adapter );
	if ( is_wp_error( $definitions ) ) {
		return $definitions;
	}

	if ( null === $eligible_product_ids ) {
		$eligible_product_ids = xfacets_get_catalog_language_eligible_product_ids();
		if ( is_wp_error( $eligible_product_ids ) ) {
			return $eligible_product_ids;
		}
	}

	return xfacets_build_catalog_language_manifest(
		$definitions,
		$eligible_product_ids,
		static function ( $post_id ) use ( $adapter ) {
			return xfacets_get_catalog_product_languages( $post_id, $adapter );
		},
		$adapter
	);
}
