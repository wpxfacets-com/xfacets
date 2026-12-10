<?php
/**
 * WP_Query facet filter DTO.
 *
 * @package XFacets/Indexables/Builders
 */

namespace XFacets\Indexables\Builders;

defined( 'ABSPATH' ) || exit;

/**
 * Value object holding SQL fragments for one facet's WP Query filter.
 *
 * @since 1.0.0
 */
class XFacets_WP_Facet_Query {
	/** Associative array of JOIN clauses, keyed so duplicates are safely overwritten. */
	public array $from = array();

	/** Associative array of AND WHERE clauses, keyed by facet slug. */
	public array $where = array();

	/** Associative array of taxonomy WHERE conditions (OR'd together). */
	public array $where_tax = array();
}
