<?php
/** Export public fixtures from the disposable XFT-277 runtime only. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! str_contains( home_url(), '127.0.0.1:18277' ) || ! getenv( 'XFT277_SCRATCH' ) ) {
	throw new RuntimeException( 'Owned XFT-277 runtime and XFT277_SCRATCH required.' );
}
add_filter( 'xfacets_search_bar_is_available', '__return_true', PHP_INT_MAX );
xfacets()->product_transport = new class {
 public function supports_suggestions() { return true; }
 public function suggest( $query, $runtime ) { return array( 'completions' => array( 'Alpha search' ), 'products' => array(), 'total' => 4, 'catalog_total' => 4 ); }
};
$request = new WP_REST_Request( 'GET', '/xfacets/v1/search/suggest' );
$request->set_param( 'q', 'Alpha' );
$response = XFacets_REST_Autosuggest_Controller::instance()->get_suggestions( $request );
if ( 200 !== $response->get_status() || empty( $response->get_data()['taxonomy_groups'] ) ) { throw new Exception( wp_json_encode( $response->get_data() ) ); }
file_put_contents( getenv( 'XFT277_SCRATCH' ) . '/payload.json', wp_json_encode( $response->get_data() ) );
file_put_contents( getenv( 'XFT277_SCRATCH' ) . '/bars.html', xfacets_render_search_bar() . xfacets_render_search_bar() );
WP_CLI::success( 'Real endpoint composition and two shortcode bootstraps exported.' );

require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-dpa.php';

require_once XFacets_ABSPATH . 'includes/admin/class-xfacets-admin-elastic-server.php';
$method = new ReflectionMethod( XFacets_Admin_Elastic_Server::class, 'get_admin_config' );
$config = $method->invoke( null );
$config['nonce'] = ''; $config['settings_nonce'] = ''; $config['synonyms']['export_url'] = '';
$repository = new XFacets_Search_Config_Repository();
$state = array( 'active_tab' => 'search-bar', 'connection' => array( 'state' => 'missing' ), 'es' => array(), 'updated_at' => '', 'search_bar' => array( 'available' => true, 'settings' => $repository->get_search_bar_for_admin(), 'results_status' => $repository->get_results_page_status() ), 'synonyms' => array( 'supported' => false, 'languages' => array(), 'items' => array(), 'total' => 0 ), 'analytics' => array(), 'dpa' => array() );
file_put_contents( getenv( 'XFT277_SCRATCH' ) . '/admin.json', wp_json_encode( array( 'state' => $state, 'config' => $config ) ) );
WP_CLI::success( 'Sanitized admin fixture exported, without nonces.' );
