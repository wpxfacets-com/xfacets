<?php
/**
 * Vue mount point for the Settings app. The outer form intentionally stays in PHP so
 * WordPress remains responsible for the nonce and the existing native POST save flow.
 *
 * @var array $state
 * @var array $config
 */

defined( 'ABSPATH' ) || exit;
?>
<form id="xfacets-settings-form" method="post" action="">
	<div id="xfacets-admin-settings"
		data-state="<?php echo esc_attr( wp_json_encode( $state ) ); ?>"
		data-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>"
		class="xkit-admin vue-app-not-initialised"></div>
	<input type="hidden" name="action" value="xfacets-save-settings" />
	<?php wp_nonce_field( 'xfacets-save-settings', '_xfacets_nonce' ); ?>
</form>
