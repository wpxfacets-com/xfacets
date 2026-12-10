<?php
/**
 * Shared frontend and toast UI translation strings (`window.xkit_i18n`).
 *
 * @package XFacets/I18n
 */

defined( 'ABSPATH' ) || exit;

return array(
	'toasts'              => array(
		'close'   => __( 'close', 'xfacets' ),
		'confirm' => __( 'confirm', 'xfacets' ),
		'Notice'  => __( 'Notice', 'xfacets' ),
	),
	'facets'              => array(
		'Filters'                                 => __( 'Filters', 'xfacets' ),
		'Filter counts describe keyword matches.' => __( 'Filter counts describe keyword matches.', 'xfacets' ),
		'Active'                                  => __( 'Active', 'xfacets' ),
		'Clear all'                               => __( 'Clear all', 'xfacets' ),
		'Alpha by author (default)'               => __( 'Alpha by author (default)', 'xfacets' ),
		'Price: low-high'                         => __( 'Price: low-high', 'xfacets' ),
		'Price: high-low'                         => __( 'Price: high-low', 'xfacets' ),
		'Sort by latest'                          => __( 'Sort by latest', 'xfacets' ),
		'Date: old-new'                           => __( 'Date: old-new', 'xfacets' ),
		'Date: new-old'                           => __( 'Date: new-old', 'xfacets' ),
		/* translators: {start}, {end}, {count} are placeholders replaced client-side, keep them as-is. */
		'Showing items {start}-{end} of {count}'  => __( 'Showing items {start}-{end} of {count}', 'xfacets' ),
		'See more'                                => __( 'See more', 'xfacets' ),
		'See less'                                => __( 'See less', 'xfacets' ),
		/* translators: {count} is the number of additional values, replaced client-side. */
		'Show more ({count})'                     => __( 'Show more ({count})', 'xfacets' ),
		'Show less'                               => __( 'Show less', 'xfacets' ),
		/* translators: {facet} is the filter title, replaced client-side. */
		'Search within {facet}'                   => __( 'Search within {facet}', 'xfacets' ),
		'Search values…'                          => __( 'Search values…', 'xfacets' ),
		'Clear value search'                      => __( 'Clear value search', 'xfacets' ),
		/* translators: {count} is the number of matching filter values, replaced client-side. */
		'Matching values: {count}'                => __( 'Matching values: {count}', 'xfacets' ),
		'No matching values'                      => __( 'No matching values', 'xfacets' ),
		'No options for the current selection'    => __( 'No options for the current selection', 'xfacets' ),
		'Apply'                                   => __( 'Apply', 'xfacets' ),
		'Reset'                                   => __( 'Reset', 'xfacets' ),
		'Your Prev'                               => __( 'Your Prev', 'xfacets' ),
		'Your Next'                               => __( 'Your Next', 'xfacets' ),
		'Search…'                                 => __( 'Search…', 'xfacets' ),
		'& up'                                    => __( '& up', 'xfacets' ),
		'Shop order'                              => __( 'Shop order', 'xfacets' ),
		/* translators: {facet} is the facet title, replaced client-side; keep it as-is. */
		'Collapse {facet}'                        => __( 'Collapse {facet}', 'xfacets' ),
		/* translators: {facet} is the facet title, replaced client-side; keep it as-is. */
		'Expand {facet}'                          => __( 'Expand {facet}', 'xfacets' ),
		/* translators: {value} is the facet value's label, replaced client-side; keep it as-is. */
		'Exclude {value}'                         => __( 'Exclude {value}', 'xfacets' ),
		/* translators: {value} is the excluded facet value's label, replaced client-side; keep it as-is. */
		'Excluded: {value}'                       => __( 'Excluded: {value}', 'xfacets' ),
		/* translators: {value} is the excluded facet value's label, replaced client-side; keep it as-is. */
		'Remove exclusion of {value}'             => __( 'Remove exclusion of {value}', 'xfacets' ),
	),
	'invalid_form_fields' => __( 'Invalid form fields', 'xfacets' ),
);
