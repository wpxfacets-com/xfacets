<?php
/**
 * ES index naming.
 *
 * @package XFacets/Indexables
 */

namespace XFacets\Indexables;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the managed slot index when assigned and fails closed otherwise.
 * Shared by both `XFacets_Product_Indexable` (writes) and `XFacets_Product_Query_Builder`
 * (reads), so they always agree on which index they're pointing at.
 *
 * @since 1.0.0
 */
trait XFacets_Has_Index_Name {

	/**
	 * Managed assignments are authoritative and never pass through `xfacets_index_name`. Without a
	 * valid assignment, return an empty identity. The Elasticsearch client rejects that value before
	 * transport, so neither a site URL nor an extension filter can choose a physical index.
	 *
	 * Public rather than private so diagnostics can report it — `wp xfacets server status` in
	 * particular. Which managed slot a site is actually pointing at is the first question worth
	 * asking when staging and production share a cluster.
	 *
	 * @return string
	 */
	public function get_index_name() {
		$assignment = XFacets_Index_Slot_Assignment::current();

		return $assignment ? $assignment->product_index() : '';
	}
}
