<?php
/**
 * Decides which analyzer chain an index is built with.
 *
 * The store never configures a chain directly. This file defines profiles and the legacy
 * site-locale resolver; the catalogue-language manifest supplies each partition's locale and
 * selects one of these profiles through its separate preflight path.
 *
 * Two things this file is deliberately not:
 *
 * - It is not `xfacets-search-bar-language.php`. That file resolves suggestion languages;
 *   the catalogue manifest and transport select one language partition per request.
 * - It is not a per-document mechanism. Elasticsearch binds an analyzer to a field in the
 *   mapping. This file defines one chain at a time; the gateway installs it in the matching
 *   physical language partition. A valid unsupported language uses `neutral` in its own
 *   partition, while an invalid forced profile remains an error.
 *
 * The resolved profile is frozen into each index generation at creation. A locale/profile or
 * analyzer-artifact change requires a new generation and full reindex; incremental writes must
 * not silently change the live chain.
 *
 * @package XFacets/Search
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every analyzer profile this build can install.
 *
 * A profile is a complete chain, index-time and search-time — not a language. Locales map
 * many-to-one onto it.
 *
 * `de` requires `de_DR.xml` and `de_words.txt` in `$ES_PATH_CONF/analysis/` on every node, and
 * an index whose analyzer references files that are not there is refused outright. It was held
 * out of this list until the artifacts were provisioned and verified end to end —
 * `xfacets-server/tools/smoke-de-artifacts.sh` passing against the node's own files on
 * 2026-08-10 is what admitted it.
 *
 * @return string[]
 */
function xfacets_get_analyzer_profiles() {
	return array( 'neutral', 'en', 'ro', 'de' );
}

/**
 * The profile used when a locale has none of its own.
 *
 * `neutral` rather than `en`: English stemming and English stopwords applied to Dutch, Romanian
 * or German text is the degradation this whole mechanism exists to remove, and it is what every
 * non-English store gets today. Unknown means "apply no language's morphology", not "apply
 * English".
 *
 * @return string
 */
function xfacets_get_default_analyzer_profile() {
	return 'neutral';
}

/**
 * Map a normalised locale onto a profile.
 *
 * Matching is on the language subtag, so `de_DE`, `de_AT`, `de_CH` and WordPress's
 * `de_DE_formal` all land on the same chain. Regional spelling differences do not warrant
 * separate analysis, and `de_CH`'s missing `ß` is already handled by `german_normalization`,
 * which folds `ß` to `ss` anyway.
 *
 * @param string $locale Normalised locale, e.g. `de_DE_formal`.
 * @return string A profile name, which may not be supported by this build — see
 *                `xfacets_is_supported_analyzer_profile()`.
 */
function xfacets_map_locale_to_analyzer_profile( $locale ) {
	$language = strtolower( (string) $locale );
	$language = explode( '_', $language );
	$language = (string) reset( $language );

	// Only profiles this build can install belong here, and this list gains a profile in the
	// same change as `xfacets_get_analyzer_profiles()`. A map entry pointing at an unshipped
	// chain would fail resolution outright, so a German site would lose its index rather than
	// fall back to something usable.
	$map = array(
		'en' => 'en',
		'ro' => 'ro',
		'de' => 'de',
	);

	/**
	 * Filters the locale-to-analyzer-profile map.
	 *
	 * Read when an analyzer profile is derived from a locale, for the language manifest and for the
	 * legacy site-wide resolver. Adding an entry does not create a profile: it can only route a
	 * locale onto a chain that already ships. Takes effect on the next full sync.
	 *
	 * @since Unknown
	 * @xfacets-stability internal
	 * @xfacets-backend managed
	 * @xfacets-surface sync,admin
	 * @xfacets-source-since 0.1.0 557390c5
	 * @internal Deployment override, not an integration point.
	 *
	 * @param array  $map    Language subtag => profile name.
	 * @param string $locale Full normalized locale.
	 * @return array Language subtag => profile name.
	 */
	$map = (array) apply_filters( 'xfacets_analyzer_profile_map', $map, $locale );

	return isset( $map[ $language ] ) ? (string) $map[ $language ] : xfacets_get_default_analyzer_profile();
}

/**
 * Whether this build can actually install the given profile.
 *
 * @param mixed $profile Candidate profile name.
 * @return bool
 */
function xfacets_is_supported_analyzer_profile( $profile ) {
	return is_string( $profile ) && in_array( $profile, xfacets_get_analyzer_profiles(), true );
}

/**
 * Whether the site serves more than one language through a translation plugin.
 *
 * A single index holds one analyzer chain, so on a genuinely multilingual site whichever
 * language wins does damage to the others. German stopwords in particular eat English query
 * terms — `man`, `war`, `will`, `die`, `so`, `also` are all in the German stop list — and
 * because the filter runs at index time and at search time alike, a single-word search for one
 * of them analyses down to nothing and returns zero results with no trace in any log.
 *
 * This check covers only what is detectable. A catalogue can be multilingual with no translation
 * plugin at all, its language held in a meta key or a custom taxonomy, and nothing in WordPress
 * marks that as a language. Those sites are a deployment decision, made through
 * `xfacets_analyzer_profile`, not something this function can infer.
 *
 * @return bool
 */
function xfacets_site_serves_multiple_languages() {
	$multilingual = false;

	// Polylang.
	if ( function_exists( 'pll_languages_list' ) ) {
		$languages    = pll_languages_list();
		$multilingual = is_array( $languages ) && count( $languages ) > 1;
	}

	// WPML. The filter is the documented public surface; `icl_get_languages()` is deprecated.
	if ( ! $multilingual && defined( 'ICL_SITEPRESS_VERSION' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML public hook API.
		$languages    = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		$multilingual = is_array( $languages ) && count( $languages ) > 1;
	}

	/**
	 * Filters whether the site counts as multilingual for the legacy site-wide analyzer.
	 *
	 * Read only by the legacy site-wide resolver, which forces the neutral profile when true. The
	 * detected value comes from Polylang or WPML. The result is cast to bool. Takes effect on the
	 * next full sync.
	 *
	 * @since Unknown
	 * @xfacets-stability internal
	 * @xfacets-backend managed
	 * @xfacets-surface sync,admin
	 * @xfacets-source-since 0.1.0 557390c5
	 * @internal Deployment override, not an integration point.
	 *
	 * @param bool $multilingual Result of plugin detection.
	 * @return bool Whether the site is multilingual.
	 */
	return (bool) apply_filters( 'xfacets_site_serves_multiple_languages', $multilingual );
}

/**
 * The token filter chains and supporting filter definitions for one profile.
 *
 * Shape:
 *
 *     array(
 *         'filter' => array( <name> => <definition> ),  // declared only if this profile uses it
 *         'index'  => array( <filter names, in order> ),
 *         'search' => array( <filter names, in order> ),
 *     )
 *
 * Two rules govern every chain here, and both are load-bearing rather than stylistic.
 *
 * `ewp_word_delimiter` appears on the index side and never on the search side. Elasticsearch
 * parses synonym rules through every filter preceding the synonym filter and rejects
 * graph-producing ones, so `word_delimiter_graph` in the search chain makes the index
 * uncreatable the moment synonyms are enabled. Dropping it is safe rather than merely expedient:
 * it runs with `preserve_original` on the index side, so the unsplit token is indexed too and a
 * query analysed without it still matches.
 *
 * The synonym filter is not listed. It is spliced into the search chain by the mapping, directly
 * after `lowercase`, only when the cluster supports the Synonyms API — rules have to be parsed
 * through the same lowercasing the indexed tokens went through, and have to reach the stemmer so
 * the typed term and its expansions are reduced identically.
 *
 * Managed indexes are mapped by the gateway, which selects the artifact version per generation and
 * records it in the index `_meta`. This function mirrors that contract; it does not select a version.
 * An empty `$artifacts` means the profile's default (`de-v1` for `de`), so existing callers keep the
 * exact chain they always had.
 *
 * @param string $profile   Supported profile name.
 * @param string $artifacts Artifact version, or '' for the profile default.
 * @return array{filter:array,index:string[],search:string[]}|WP_Error Error for a version this
 *                                                                      build does not mirror.
 */
function xfacets_get_analyzer_profile_chains( $profile, $artifacts = '' ) {
	$artifacts = (string) $artifacts;
	if ( '' !== $artifacts && ! in_array( $artifacts, xfacets_get_analyzer_artifact_versions( $profile ), true ) ) {
		return new WP_Error(
			'xfacets_unknown_analyzer_artifacts',
			sprintf(
				/* translators: 1: artifact version, 2: analyzer profile. */
				__( 'Unknown analyzer artifact version "%1$s" for profile "%2$s".', 'xfacets' ),
				$artifacts,
				is_scalar( $profile ) ? (string) $profile : gettype( $profile )
			)
		);
	}

	if ( 'de' === $profile && 'de-v2' === $artifacts ) {
		return xfacets_get_german_v2_analyzer_chains();
	}

	$chains = array(
		// No language's morphology, because we do not know the language. `asciifolding` is the
		// one thing that is safe without that knowledge and useful in every European catalogue:
		// it lets `Mobel` find `Möbel` and `Dvorak` find `Dvořák`.
		'neutral' => array(
			'filter' => array(),
			'index'  => array( 'ewp_word_delimiter', 'lowercase', 'asciifolding' ),
			'search' => array( 'lowercase', 'asciifolding' ),
		),

		// Catalogue search keeps English morphology but not the default stop list. The stop
		// filter removes ordinary cross-language product terms such as `war`, `die`, `man`,
		// `will`, `so` and `also`.
		'en'      => array(
			'filter' => array(
				'ewp_snowball' => array(
					'type'     => 'snowball',
					'language' => 'english',
				),
			),
			'index'  => array( 'ewp_word_delimiter', 'lowercase', 'ewp_snowball' ),
			'search' => array( 'lowercase', 'ewp_snowball' ),
		),

		// `asciifolding` sits after the stemmer, and it was measured rather than reasoned into
		// place — though the measurement's actual answer was "it does not matter".
		//
		// `tests/live/analyze-fixtures.sh`, run against the es-example canary on 2026-08-10 (index
		// format 8537000), compared this order against `lowercase → asciifolding → ro_stemmer`
		// across thirteen cases. Every single case produced *identical* tokens under both. For
		// Romanian retail vocabulary the two filters commute: the Snowball algorithm reaches the
		// same suffix boundary whether or not the diacritics are still there.
		//
		// So the argument for this order — that Snowball matches suffixes carrying diacritics
		// and distinguishes `ă`, `â`, `î`, `ș`, `ț`, so folding first hands it a word it may not
		// recognise — is not wrong, it is inconsequential here. The order is kept because it
		// matches Elasticsearch's own `romanian` analyzer, which stems straight after
		// `lowercase`, not because the fixture preferred it. If anyone revisits this: the
		// fixture will not help, it has already been run.
		//
		// What folding does earn its place for is real and unaffected by ordering: it unifies
		// `placute` with `plăcuțe`, which is how a large share of Romanian search traffic
		// arrives, and it collapses the two Unicode spellings of `ș`/`ț` — comma-below (U+0219)
		// and the legacy cedilla (U+015F) — which occur together in real WooCommerce catalogues,
		// often within one product.
		//
		// Known gap, also measured: Snowball Romanian does not relate several common neuter
		// plurals to their singulars — `faruri`/`far`, `filtre`/`filtru`,
		// `amortizoare`/`amortizor`. See `tests/live/analyze-fixtures.sh` for why that is
		// covered with synonyms rather than by changing this chain.
		'ro'      => array(
			'filter' => array(
				'ro_stemmer' => array(
					'type'     => 'stemmer',
					'language' => 'romanian',
				),
			),
			'index'  => array( 'ewp_word_delimiter', 'lowercase', 'ro_stemmer', 'asciifolding' ),
			'search' => array( 'lowercase', 'ro_stemmer', 'asciifolding' ),
		),

		// The only profile that reads files off the node. Both paths are relative to
		// $ES_PATH_CONF and are installed by the elasticserver Ansible role; an index whose
		// analyzer names a file that is not there is refused outright, which is why this profile
		// was withheld until provisioning was verified.
		//
		// This chain is exactly the one proved by smoke-de-artifacts.sh against the node's own
		// artifacts on 2026-08-10, filter for filter. It is not a reconstruction of it.
		//
		// Three positions carry the design, and each was measured rather than reasoned:
		//
		// - `german_normalization` before `de_decompound`, because the word list is normalised
		// by the same filter at build time. Reverse them and the decompounder compares a
		// normalised token against an unnormalised entry — silently, and only for words with
		// umlauts, which is roughly a third of German;
		// - `asciifolding` *after* `de_decompound`, not before. Folding first would put tokens
		// into a spelling the word list does not use, recreating the same failure the
		// normalisation step exists to prevent. After the split it still folds `Café` and
		// `Dvořák`, which is all it is there for;
		// - `de_decompound` absent from the search chain. A query for `Winterjacke` must not be
		// split, or it matches every winter product in the catalogue. The asymmetry is the
		// design; smoke-de-artifacts.sh asserts it explicitly so nobody "fixes" it.
		//
		// No stopword filter, for the reason given below the array: on a catalogue holding more
		// than one language, the German stop list eats ordinary English query terms.
		//
		// `ewp_word_delimiter` leads the chain as it does in every other profile, and it is here
		// because it was measured, not because of symmetry. Two multi-position filters in
		// sequence is the shape that produces invalid token graphs, so it was held out until
		// smoke-de-artifacts.sh compared the chain with and without it against the node's own
		// artifacts on 2026-08-10: `Herrenschuhe`, `Winterjacke` and `Fußballschuhe` produced
		// identical tokens either way, and `Schuhe A55` gained `a55`, `a`, `55`. Decompounding
		// is unaffected and SKU splitting works, which is the whole reason to want it.
		'de'      => array(
			'filter' => array(
				'de_stemmer'    => array(
					'type'     => 'stemmer',
					'language' => 'light_german',
				),
				'de_decompound' => array(
					'type'                      => 'hyphenation_decompounder',
					'hyphenation_patterns_path' => 'analysis/de_DR.xml',
					'word_list_path'            => 'analysis/de_words.txt',
					// Without these, `Winterjacke` also yields `in`, `terj`, `acke` — noise that
					// damages relevance more than no decompounding at all.
					'only_longest_match'        => true,
					'min_subword_size'          => 4,
				),
			),
			'index'  => array( 'ewp_word_delimiter', 'lowercase', 'german_normalization', 'de_decompound', 'asciifolding', 'de_stemmer' ),
			'search' => array( 'lowercase', 'german_normalization', 'asciifolding', 'de_stemmer' ),
		),
	);

	// No profile removes stopwords. In a catalogue it saves nothing measurable, while a stop list
	// runs at index time and search time alike: a single-word product query can otherwise analyse
	// down to nothing and return zero results with no trace anywhere.

	return isset( $chains[ $profile ] ) ? $chains[ $profile ] : $chains['neutral'];
}

/**
 * The `de-v2` chains, mirroring the gateway's `ProductsV1MappingFactory`.
 *
 * The `de-v1` atom pass is unchanged, but reads its files from the self-contained, immutable `de-v2`
 * directory. One additive pass follows it, whose word list holds only attested compounds (derived
 * from German Wiktionary titles, CC BY-SA 4.0; see the artifact's LICENSES.md). That pass emits
 * intermediate compounds such as `laufschuhe` inside `damenlaufschuhe`, which an atom list cannot.
 *
 * It uses `only_longest_match: false` because it only adds tokens. Flipping the atom pass instead
 * would split almost every long dictionary word. The search chain is the `de-v1` one: queries are
 * still not decompounded.
 *
 * Protected units (see `xfacets_get_german_protected_stems()`) are captured as one token with their
 * regular inflections, beside outer parts of at least four characters, and the atom pass skips every
 * token containing one. `lederhandschuhe` therefore keeps `leder` and `handschuh` but never yields
 * `schuh`. The compound pass is unchanged.
 *
 * @return array{filter:array,index:string[],search:string[]}
 */
function xfacets_get_german_v2_analyzer_chains() {
	$stems = xfacets_get_german_protected_stems();

	return array(
		'filter' => array(
			'de_stemmer'                => array(
				'type'     => 'stemmer',
				'language' => 'light_german',
			),
			'de_decompound'             => array(
				'type'                      => 'hyphenation_decompounder',
				'hyphenation_patterns_path' => 'analysis/de-v2/de_DR.xml',
				'word_list_path'            => 'analysis/de-v2/de_words.txt',
				'only_longest_match'        => true,
				'min_subword_size'          => 4,
			),
			'de_compounds'              => array(
				'type'                      => 'hyphenation_decompounder',
				'hyphenation_patterns_path' => 'analysis/de-v2/de_DR.xml',
				'word_list_path'            => 'analysis/de-v2/de_compounds.txt',
				'only_longest_match'        => false,
				'min_subword_size'          => 4,
			),
			'de_protected_units'        => array(
				'type'              => 'pattern_capture',
				'preserve_original' => true,
				'patterns'          => array( '^((?:.{4,}?)?)((?:' . implode( '|', $stems ) . ')(?:es|en|e|s)?)((?:.{4,})?)$' ),
			),
			'de_decompound_unprotected' => array(
				'type'   => 'condition',
				'filter' => array( 'de_decompound' ),
				'script' => array(
					'source' => "String t = token.getTerm().toString(); for (String x : ['" . implode( "', '", $stems ) . "']) { if (t.contains(x)) { return false; } } return true;",
				),
			),
		),
		'index'  => array( 'ewp_word_delimiter', 'lowercase', 'german_normalization', 'de_protected_units', 'de_decompound_unprotected', 'de_compounds', 'asciifolding', 'de_stemmer' ),
		'search' => array( 'lowercase', 'german_normalization', 'asciifolding', 'de_stemmer' ),
	);
}

/**
 * `de-v2` lexical units the atom pass must not split, mirroring the gateway's protected stems.
 *
 * Lowercase `german_normalization` output. Only lexicalised compounds whose last part is not a kind
 * of the whole belong here: a Handschuh is not a Schuh. A transparent compound (Laufschuh,
 * Taschenlampe) must never be added, because protecting it removes the head recall shoppers expect.
 * The list is part of the `de-v2` mapping identity; changing it needs a new artifact version.
 *
 * @return string[]
 */
function xfacets_get_german_protected_stems() {
	return array( 'handschuh' );
}

/**
 * Every node-side artifact version this build mirrors for a profile.
 *
 * Profiles built only from bundled filters have exactly one version: none (''). For `de`, the list
 * is the set of chains this file can describe. Which of them a node actually holds, and which one a
 * new generation uses, is decided by the gateway from the node's verified provisioning, never here.
 *
 * @param string $profile Supported profile name.
 * @return string[]
 */
function xfacets_get_analyzer_artifact_versions( $profile ) {
	return 'de' === $profile ? array( 'de-v1', 'de-v2' ) : array( '' );
}

/**
 * Version of the node-side analysis artifacts a profile depends on.
 *
 * Only profiles whose chain reads files from `$ES_PATH_CONF/analysis/` have one; everything
 * built from filters Elasticsearch ships with returns an empty string.
 *
 * This is a declared version, not a proof. The plugin cannot verify what is on the node —
 * Elasticsearch exposes no way to read an analysis file back — so a checksum here would imply a
 * guarantee that does not exist. Ansible writes the same string to `analysis/VERSION`, and the
 * authoritative check stays the provisioning smoke test, which asks the cluster to analyse a
 * known compound word and compares the tokens. That proves what is actually on disk in a way no
 * manifest can.
 *
 * What the string is for is narrower and still worth having: when the German word list is
 * retuned, indexes built with the old one have to be rebuilt, and nothing else in `_meta`
 * changes when a dictionary does.
 *
 * This is the default version: the one every provisioned node holds, and the one a node uses for
 * new generations until provisioning declares a later version available there. `de-v2` exists
 * (see `xfacets_get_analyzer_artifact_versions()`), but nothing in the plugin switches a site to
 * it. The gateway records the version each generation was actually built with.
 *
 * @param string $profile Supported profile name.
 * @return string Artifact version, or an empty string when the profile needs none.
 */
function xfacets_get_analyzer_artifacts_version( $profile ) {
	$versions = array(
		// Matches the VERSION file written into $ES_PATH_CONF/analysis/ by the elasticserver
		// role. Bump both together when the dictionary is rebuilt: the write guard compares this
		// against the index's _meta, so an index built from the previous list refuses
		// incremental writes rather than drifting quietly out of step with the node.
		'de' => 'de-v1',
	);

	return isset( $versions[ $profile ] ) ? (string) $versions[ $profile ] : '';
}

/**
 * Resolve the analyzer profile for a new index.
 *
 * Returns a structured result rather than a bare string because `_meta` records three separate
 * facts: which chain was installed, which site locale produced it, and why. Without the third,
 * a profile that was forced and one that was derived are indistinguishable in the index, and the
 * first question asked about a relevance complaint is exactly "why is it analysing like that".
 *
 * This scalar resolver remains the legacy-site path. Resolution order is derive, then force, then
 * filter; the filter may override the legacy multilingual neutral downgrade. Partition mode uses
 * the catalogue manifest's per-language resolution instead of choosing one site-wide chain.
 *
 * @return array{profile:string,locale:string,resolution:string}|WP_Error
 */
function xfacets_resolve_analyzer() {
	$locale     = xfacets_normalize_search_bar_language( get_locale() );
	$profile    = xfacets_map_locale_to_analyzer_profile( $locale );
	$resolution = 'derived';

	if ( xfacets_site_serves_multiple_languages() ) {
		$profile    = xfacets_get_default_analyzer_profile();
		$resolution = 'multilingual_forced_neutral';
	}

	/**
	 * Filters the analyzer profile chosen by the legacy site-wide resolver.
	 *
	 * Read only when no catalogue-language manifest entry supplies the profile. An unknown profile
	 * fails loudly instead of falling back. A deployment decision with no settings screen; changing
	 * it requires a full reindex.
	 *
	 * @since Unknown
	 * @xfacets-stability internal
	 * @xfacets-backend managed
	 * @xfacets-surface sync,admin
	 * @xfacets-source-since 0.1.0 557390c5
	 * @internal Deployment override, not an integration point.
	 *
	 * @param string $profile Profile resolved from the locale.
	 * @param string $locale  Normalized site locale.
	 * @return string Profile name.
	 */
	$filtered = apply_filters( 'xfacets_analyzer_profile', $profile, $locale );

	if ( $filtered !== $profile ) {
		$profile    = $filtered;
		$resolution = 'filtered';
	}

	// Fail loud. Falling back to the default here would turn a typo in a mu-plugin into a silent
	// change of relevance, discovered months later by a client who only knows that search "got
	// worse". The profile name is also about to be written into the index settings, so an
	// unvalidated value is not merely wrong, it is unsafe.
	if ( ! xfacets_is_supported_analyzer_profile( $profile ) ) {
		return new WP_Error(
			'xfacets_unknown_analyzer_profile',
			sprintf(
				/* translators: 1: profile name, 2: site locale, 3: comma-separated supported profiles. */
				__( 'Unknown analyzer profile "%1$s" for locale "%2$s". Supported profiles: %3$s.', 'xfacets' ),
				is_scalar( $profile ) ? (string) $profile : gettype( $profile ),
				$locale,
				implode( ', ', xfacets_get_analyzer_profiles() )
			)
		);
	}

	return array(
		'profile'    => $profile,
		'locale'     => $locale,
		'resolution' => $resolution,
	);
}
