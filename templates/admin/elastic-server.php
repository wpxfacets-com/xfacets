<?php
/**
 * Vue mount point for the Elastic Server application.
 *
 * @var array $state
 * @var array $config
 */

defined( 'ABSPATH' ) || exit;
?>
<div id="xfacets-admin-elastic-server"
	data-state="<?php echo esc_attr( wp_json_encode( $state ) ); ?>"
	data-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>"
	class="xkit-admin vue-app-not-initialised"></div>
