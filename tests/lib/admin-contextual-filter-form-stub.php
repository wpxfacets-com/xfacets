<?php
/**
 * XFT-213 admin fixture: the filter form as the admin class uses it, reading its facets from the
 * in-memory store of `admin-contextual-facet-store.php`.
 *
 * @package XFacets/Tests
 */

namespace XFacets\Models;

/** The filter form as the admin class uses it; its facets are read from the in-memory store. */
class XFacets_Filter_Form {
	private $id;

	public function __construct( $id = 0 ) {
		$this->id = (int) $id;
	}

	public function get_id() {
		return $this->id;
	}

	public function get_name() {
		return $GLOBALS['xft213a_form']['name'];
	}

	public function set_name( $name ) {
		$GLOBALS['xft213a_form']['name'] = $name;
	}

	public function save() {}

	/** The stored facets of this form, keyed by ID, read through the production factory. */
	public function get_facets() {
		$facets = array();
		foreach ( array_keys( $GLOBALS['xft213a_posts'] ) as $id ) {
			if ( (int) get_post_meta( $id, '_form_id' ) === $this->id ) {
				$facets[ $id ] = xfacets_factory_create_facet( $id );
			}
		}

		return $facets;
	}
}
