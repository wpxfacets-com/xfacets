<?php
/**
 * Filter form editor screen.
 *
 * Thin mount point for the Vue app (see `assets/vue/src/apps/admin/filter-forms-admin.js`): the app
 * renders the complete admin screen, including navigation, import/export controls,
 * usage cards, the facets list and the add/edit-facet slide-over.
 * Everything it needs is seeded here as JSON — `data-state` (the form + its facets) and
 * `data-config` (dropdown option lists, the allowed-source map, source enums, UI strings and
 * nonces, built by `XFacets_Admin_Filter_Forms::build_admin_config()`).
 *
 * @var XFacets_Filter_Form $filter_form
 * @var array               $state
 * @var array               $config
 */

defined( 'ABSPATH' ) || exit;

?>
<div id="xfacets-admin-filter-form"
	data-state="<?php echo esc_attr( wp_json_encode( $state ) ); ?>"
	data-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>"
	class="xkit-admin vue-app-not-initialised"></div>
