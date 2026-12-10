<?php
/**
 * Filter form model.
 *
 * @package XFacets/Models
 */

namespace XFacets\Models;

use XFacets\Datastores\XFacets_Filter_Form_Datastore;

defined( 'ABSPATH' ) || exit;

/**
 * A saved group of facets, rendered together by the `[xfacets_filter_form]` shortcode.
 * Stored as a WordPress CPT via `XFacets_Filter_Form_Datastore`; a site typically has one,
 * but multiple filter forms are supported (e.g. different facet sets per category).
 *
 * WooCommerce `WC_Data` emits hooks named after `$object_type` for every filter form. They are
 * compatibility notes, not XFacets-declared contracts, and their behavior is unchanged:
 *
 * @xfacets-inherited filter woocommerce_xfacets_filter_form_get_{prop} `( mixed $value, XFacets_Filter_Form $form )` on `get_name()` reads in the default `view` context and on every `get_settings()` read, which has no context parameter. The form data store saves `post_title` from a view-context `get_name()`, so a callback's value can be persisted.
 * @xfacets-inherited action woocommerce_before_xfacets_filter_form_object_save `( XFacets_Filter_Form $form, $data_store )` before every filter form save: admin editing, installation seeding and imports.
 * @xfacets-inherited action woocommerce_after_xfacets_filter_form_object_save `( XFacets_Filter_Form $form, $data_store )` after every filter form save.
 * @xfacets-inherited filter woocommerce_pre_delete_xfacets_filter_form Never emitted: `delete()` is overridden and does not call the inherited implementation.
 *
 * @since 1.0.0
 */
class XFacets_Filter_Form extends \WC_Data implements \JsonSerializable {

	protected $object_type = 'xfacets_filter_form';
	protected $post_type   = 'xfacets_filter_form';

	/**
	 * Facets belonging to this form, lazy-loaded by `get_facets()`.
	 *
	 * @var \XFacets\Models\Facets\XFacets_Facet[]
	 */
	public $facets = array();

	/**
	 * Core filter form data, persisted via `WC_Data`.
	 *
	 * @var array
	 */
	protected $data = array(
		'name'     => '',
		'settings' => array(
			'display_filter_collapse' => true,
		),
	);

	/**
	 * Load an existing filter form by ID, or set up a new, empty one.
	 *
	 * @param int|self|\WP_Post $id Filter form ID, another `XFacets_Filter_Form` instance to copy
	 *                              the ID from, a post object with an `ID` property, or `0` for new.
	 *
	 * @since 1.0.0
	 */
	public function __construct( $id = 0 ) {
		parent::__construct( $id );
		if ( is_numeric( $id ) && $id > 0 ) {
			$this->set_id( $id );
		} elseif ( $id instanceof self ) {
			$this->set_id( absint( $id->get_id() ) );
		} elseif ( ! empty( $id->ID ) ) {
			$this->set_id( absint( $id->ID ) );
		} else {
			$this->set_object_read( true );
		}

		$this->data_store = new XFacets_Filter_Form_Datastore();
		if ( $this->get_id() > 0 ) {
			$this->data_store->read( $this );
		}
	}

	/**
	 * Get the filter form's admin-facing name.
	 *
	 * @param string $context What the value is for. Valid values are 'view' and 'edit'.
	 *
	 * @return string
	 */
	public function get_name( $context = 'view' ) {
		return $this->get_prop( 'name', $context );
	}

	/**
	 * @param string $value
	 */
	public function set_name( $value ) {
		$this->set_prop( 'name', $value );
	}

	/**
	 * Get the form's display settings (e.g. whether facets are collapsed by default).
	 *
	 * @return array
	 */
	public function get_settings() {
		return $this->get_prop( 'settings' );
	}

	/**
	 * @param array $value
	 */
	public function set_settings( $value ) {
		$this->set_prop( 'settings', $value );
	}

	/**
	 * Get the facets belonging to this form, lazy-loading them from the datastore on first call.
	 *
	 * @return \XFacets\Models\Facets\XFacets_Facet[]
	 */
	public function get_facets() {
		if ( empty( $this->facets ) ) {
			$this->facets = $this->data_store->get_facets( $this );
		}
		return $this->facets;
	}

	/**
	 * Delete this filter form and all of its facets, set the ID to 0, and return result.
	 *
	 * @param  bool $force_delete Should the date be deleted permanently.
	 * @return bool result
	 */
	public function delete( $force_delete = false ) {
		foreach ( $this->get_facets() as $facet ) {
			$facet->delete( true );
		}

		if ( $this->data_store ) {
			$this->data_store->delete( $this, array( 'force_delete' => $force_delete ) );
			$this->set_id( 0 );
			return true;
		}
		return false;
	}

	/**
	 * Serialize this filter form to the array shape consumed by the admin UI.
	 *
	 * @return array
	 */
	public function jsonSerialize(): array {
		return array(
			'id'   => $this->get_id(),
			'name' => $this->get_name(),
		);
	}
}
