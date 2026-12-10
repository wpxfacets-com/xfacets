<?php
/**
 * Hand-written prose of the Hooks and filters reference: introduction, availability notice,
 * recipes and section introductions. Every hook entry is generated from hooks.json instead.
 *
 * Inline syntax (see xfacets_hook_reference_prose()): `code`, **bold**, and [[name]] for a link to
 * the reference entry of an XFacets hook or browser event; the renderer fails on a name the
 * manifest does not list in a supported section. Recipe code comes from the files in recipes/,
 * which tests/test-hook-contract-reference.php executes.
 *
 * @package XFacets/Tests
 */

return array(
	'title'        => 'Hooks and filters',
	'lead'         => 'Customize WPXFacets from your own code: change facet values, adjust indexing and search, and react to search results in the browser.',
	'meta'         => 'For developers. Every entry is generated from the plugin source.',
	'notice'       => array(
		'title' => 'Candidate reference — release availability not verified',
		'text'  => 'This page is generated from a snapshot of the current plugin source. It does not verify which released downloads contain an entry, and an introduction version shown as unknown has not been established. Check the plugin version you have installed before relying on an entry.',
	),
	'introduction' => array(
		array( 'p', 'WPXFacets offers three kinds of extension points:' ),
		array(
			'list',
			array(
				'**Filters** change a value WPXFacets is about to use and return it, such as the labels of facet values.',
				'**Actions** tell your code that something happened. The listing action [[xfacets_after_product_search]] is observational: changing its argument changes nothing.',
				'**Browser events** let theme and plugin scripts react to searches in the page, such as [[xfacets:results-updated]].',
			),
		),
		array( 'p', 'Put PHP in a small site plugin or a must-use plugin (`wp-content/mu-plugins`), not in a theme you may replace. Hooks that change indexed data take effect when products are next synced.' ),
		array( 'p', 'Each entry lists which search engine it applies to. **Managed search** is the WPXFacets search service; the **WordPress fallback** serves listings from the WordPress database when managed search is off, unavailable or fails. A hook marked for one engine does not run on the other.' ),
		array( 'p', 'Product cards in WPXFacets results come from WooCommerce\'s own `content-product` template, on page load and after each refinement, so WooCommerce\'s product-loop hooks keep working on them. Those are WooCommerce hooks, not WPXFacets contracts.' ),
	),
	'recipes'      => array(
		array(
			'id'    => 'recipe-facet-labels',
			'title' => 'Rename facet values',
			'intro' => 'Raw meta values such as `yes` and `no` make poor labels. [[xfacets_facet_values]] lets you replace the label of a value; counts, selections and swatches stay as the search engine returned them, and a value the shopper selected always stays visible.',
			'file'  => 'recipes/facet-labels.php',
			'lang'  => 'php',
			'after' => 'This example supplies fixed English labels. To translate labels, use the `language` or `locale` of the third argument, `$context`: in a REST refinement the values are built before WordPress switches to the catalogue locale, so the current locale can be the wrong one. The same filter can reorder values or remove unselected ones, on page load and after every refinement, on both search engines.',
		),
		array(
			'id'    => 'recipe-exclude-meta-key',
			'title' => 'Keep a meta key out of the managed index',
			'intro' => 'Public product meta is indexed for managed search. [[xfacets_excluded_meta_keys]] removes an exact key, in addition to the built-in denylist for sensitive names.',
			'file'  => 'recipes/excluded-meta-key.php',
			'lang'  => 'php',
			'after' => 'Products keep the old value in the index until they are synced again: run a full sync after adding the filter. The WordPress fallback reads the database and is not affected.',
		),
		array(
			'id'    => 'recipe-search-bar',
			'title' => 'Adjust the Search Bar',
			'intro' => '[[xfacets_search_bar_runtime_config]] changes Search Bar options in code, including ones without a setting such as recent searches. WPXFacets clamps every value afterwards, so out-of-range numbers are corrected.',
			'file'  => 'recipes/search-bar-config.php',
			'lang'  => 'php',
			'after' => '',
		),
		array(
			'id'    => 'recipe-results-counter',
			'title' => 'Update a custom product counter',
			'intro' => 'Listen for [[xfacets:results-updated]] on `document`. It fires once per results container, so deduplicate on `detail.requestId` when the effect belongs to the whole listing. Zero matches are a normal update with `detail.count` 0.',
			'file'  => 'recipes/results-counter.js',
			'lang'  => 'js',
			'after' => 'Failed searches send [[xfacets:search-failed]] instead and leave the previous results in place.',
		),
	),
	'sections'     => array(
		'php'         => 'Supported PHP hooks for integrations, in alphabetical order.',
		'browser'     => 'Native events from WPXFacets are `CustomEvent` objects dispatched on each `.xfacets-search-results` element. They bubble to `document`, cannot be cancelled, and carry a frozen `detail` object of plain values: `detail.contract`, `detail.requestId`, `detail.source`, then `detail.count`, `detail.page`, `detail.perPage` and `detail.sort` for an update, or `detail.code` and `detail.retryAfter` for a failure. An update fires after the product grid was replaced and the filters re-rendered, and once on page load with `requestId` 0. A response that a newer search replaced fires nothing. These values are what the browser requested; use [[xfacets_after_product_search]] for what the server executed. The older jQuery events still fire as before. Some entries are things your code provides — a `wp.hooks` filter or an event you dispatch — rather than notifications from WPXFacets; their kind says which.',
		'advanced'    => 'These hooks work, but expose engine-specific structures, mutable internal objects or operator settings. Read each caveat; some change only one search engine, and some can break listings or indexing when misused. They are specialist extension points, without a promise that their signatures stay stable.',
		'unsupported' => 'The names below exist in the plugin but are not integration points. Do not build on them: they can change or disappear without notice. An inactive entry is not deprecated in any released version; it is simply not reached by current code.',
	),
);
