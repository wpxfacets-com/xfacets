<?php
/**
 * Quick Start onboarding state and AJAX handlers (`XFacets_Admin_Quick_Start`):
 * visibility rules, clean docs URL without UTM, security gates (403 on bad nonce or
 * missing capability), dismissal persistence, and two-column Draft page creation.
 *
 * WordPress is stubbed; nothing touches a database or external network.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
	public string $code;
	public string $message;

	public function __construct( string $code, string $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
}

function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}

function xf_qs_reset(): void {
	$GLOBALS['xf_qs_options']      = array();
	$GLOBALS['xf_qs_caps']         = array( 'manage_options' => true, 'edit_pages' => true, 'edit_post' => true );
	$GLOBALS['xf_qs_nonce_valid']  = true;
	$GLOBALS['xf_qs_shop_id']      = 42;
	$GLOBALS['xf_qs_post_status']  = array( 42 => 'publish' );
	$GLOBALS['xf_qs_inserted']     = array();
	$GLOBALS['xf_qs_insert_error'] = false;
	$GLOBALS['xf_qs_json']         = null;
	$GLOBALS['xf_qs_actions']      = array();
}
xf_qs_reset();

function add_action( $hook, $callback, $priority = 10, $args = 1 ): void {
	$GLOBALS['xf_qs_actions'][] = array( $hook, $callback );
}
function get_option( $name, $default = false ) {
	return $GLOBALS['xf_qs_options'][ $name ] ?? $default;
}
function update_option( $name, $value, $autoload = null ): bool {
	$GLOBALS['xf_qs_options'][ $name ] = $value;
	return true;
}
function current_user_can( $capability, ...$args ): bool {
	return ! empty( $GLOBALS['xf_qs_caps'][ $capability ] );
}
function wc_get_page_id( $page ): int {
	return 'shop' === $page ? (int) $GLOBALS['xf_qs_shop_id'] : -1;
}
function get_post_status( $post_id ) {
	return $GLOBALS['xf_qs_post_status'][ (int) $post_id ] ?? false;
}
function get_edit_post_link( $post_id, $context = 'display' ): string {
	return 'https://shop.test/wp-admin/post.php?post=' . (int) $post_id . '&action=edit';
}
function wp_create_nonce( $action = -1 ): string {
	return 'nonce-' . $action;
}
function check_ajax_referer( $action = -1, $query_arg = false, $die = true ): bool {
	return (bool) $GLOBALS['xf_qs_nonce_valid'] && 'xfacets-quick-start' === $action && 'nonce' === $query_arg && false === $die;
}
function __( $text, $domain = 'default' ): string {
	return (string) $text;
}
function wp_insert_post( array $postarr, bool $wp_error = false ) {
	if ( $GLOBALS['xf_qs_insert_error'] ) {
		return new WP_Error( 'insert_failed', 'Insert failed' );
	}
	$id                               = 500 + count( $GLOBALS['xf_qs_inserted'] );
	$GLOBALS['xf_qs_inserted'][ $id ] = $postarr;
	return $id;
}
final class XFacets_Test_Json_Exit extends RuntimeException {}

function wp_send_json_success( $data = null, $status_code = 200 ): void {
	$GLOBALS['xf_qs_json'] = array(
		'success' => true,
		'status'  => $status_code,
		'data'    => $data,
	);
	throw new XFacets_Test_Json_Exit( 'json_success' );
}
function wp_send_json_error( $data = null, $status_code = 400 ): void {
	$GLOBALS['xf_qs_json'] = array(
		'success' => false,
		'status'  => $status_code,
		'data'    => $data,
	);
	throw new XFacets_Test_Json_Exit( 'json_error' );
}

function xf_qs_call( callable $fn ): array {
	$GLOBALS['xf_qs_json'] = null;
	try {
		$fn();
	} catch ( XFacets_Test_Json_Exit $exit ) {
		// Expected termination mirrors WordPress wp_die().
	}
	return (array) $GLOBALS['xf_qs_json'];
}

require_once __DIR__ . '/lib/assertions.php';
require_once dirname( __DIR__ ) . '/includes/admin/class-xfacets-admin-quick-start.php';

xfacets_run(
	array(
		'quick_start_visibility_lifecycle_and_clean_docs_url' => function () {
			xf_qs_reset();
			$before = XFacets_Admin_Quick_Start::get_state();
			xfacets_same( false, $before['visible'], 'Not visible before seeding' );

			$GLOBALS['xf_qs_options'][ XFacets_Admin_Quick_Start::OPTION_SEEDED ] = '0.2.1';
			$seeded = XFacets_Admin_Quick_Start::get_state();
			xfacets_same( true, $seeded['visible'], 'Visible after starter facets are seeded' );
			xfacets_same( true, $seeded['can_create_draft'], 'Admin who can edit pages may create a draft' );
			xfacets_same( 'https://shop.test/wp-admin/post.php?post=42&action=edit', $seeded['shop_edit_url'], 'Shop edit URL resolved' );
			xfacets_same( 'https://www.wpxfacets.com/docs/', $seeded['docs_url'], 'Clean docs URL with no UTM' );
			xfacets_not_contains( 'utm_', $seeded['docs_url'], 'Docs URL carries no UTM tracking' );

			$GLOBALS['xf_qs_options'][ XFacets_Admin_Quick_Start::OPTION_DISMISSED ] = true;
			$after = XFacets_Admin_Quick_Start::get_state();
			xfacets_same( false, $after['visible'], 'Hidden after dismissal' );
		},

		'trashed_or_missing_shop_page_omits_shop_edit_link' => function () {
			xf_qs_reset();
			$GLOBALS['xf_qs_post_status'][42] = 'trash';
			xfacets_same( '', XFacets_Admin_Quick_Start::get_state()['shop_edit_url'], 'Trashed shop page omitted' );

			$GLOBALS['xf_qs_shop_id'] = -1;
			xfacets_same( '', XFacets_Admin_Quick_Start::get_state()['shop_edit_url'], 'Missing shop page omitted' );
		},

		'dismiss_endpoint_enforces_security_and_persists_option' => function () {
			xf_qs_reset();
			$GLOBALS['xf_qs_nonce_valid'] = false;
			$res                          = xf_qs_call( array( XFacets_Admin_Quick_Start::class, 'ajax_dismiss' ) );
			xfacets_same( false, $res['success'], 'Bad nonce rejected' );
			xfacets_same( 403, $res['status'], 'Bad nonce returns 403' );
			xfacets_same( false, get_option( XFacets_Admin_Quick_Start::OPTION_DISMISSED ), 'Option unchanged on bad nonce' );

			xf_qs_reset();
			$GLOBALS['xf_qs_caps']['manage_options'] = false;
			$res                                     = xf_qs_call( array( XFacets_Admin_Quick_Start::class, 'ajax_dismiss' ) );
			xfacets_same( false, $res['success'], 'Missing capability rejected' );
			xfacets_same( 403, $res['status'], 'Missing capability returns 403' );

			xf_qs_reset();
			$res = xf_qs_call( array( XFacets_Admin_Quick_Start::class, 'ajax_dismiss' ) );
			xfacets_same( true, $res['success'], 'Valid dismiss succeeds' );
			xfacets_same( true, get_option( XFacets_Admin_Quick_Start::OPTION_DISMISSED ), 'Dismissal persisted' );
		},

		'create_draft_page_enforces_security_and_creates_two_column_draft' => function () {
			xf_qs_reset();
			$GLOBALS['xf_qs_nonce_valid'] = false;
			$res                          = xf_qs_call( array( XFacets_Admin_Quick_Start::class, 'ajax_create_draft_page' ) );
			xfacets_same( 403, $res['status'], 'Bad nonce returns 403' );
			xfacets_count( 0, $GLOBALS['xf_qs_inserted'], 'No page created on bad nonce' );

			xf_qs_reset();
			$GLOBALS['xf_qs_caps']['edit_pages'] = false;
			$res                                 = xf_qs_call( array( XFacets_Admin_Quick_Start::class, 'ajax_create_draft_page' ) );
			xfacets_same( 403, $res['status'], 'Missing edit_pages returns 403' );
			xfacets_count( 0, $GLOBALS['xf_qs_inserted'], 'No page created without edit_pages' );

			xf_qs_reset();
			$res = xf_qs_call( array( XFacets_Admin_Quick_Start::class, 'ajax_create_draft_page' ) );
			xfacets_same( true, $res['success'], 'Valid draft creation succeeds' );
			xfacets_same( 500, $res['data']['post_id'], 'Returned new page ID' );
			xfacets_same( 'https://shop.test/wp-admin/post.php?post=500&action=edit', $res['data']['edit_url'], 'Returned raw edit URL' );

			$post = $GLOBALS['xf_qs_inserted'][500];
			xfacets_same( 'page', $post['post_type'], 'Creates a page' );
			xfacets_same( 'draft', $post['post_status'], 'Creates a private draft, never published' );
			xfacets_contains( '<!-- wp:columns', $post['post_content'], 'Uses core columns layout' );
			xfacets_contains( '<!-- wp:xfacets/filter-form /-->', $post['post_content'], 'Includes Filter Form block' );
			xfacets_contains( '<!-- wp:xfacets/search-results /-->', $post['post_content'], 'Includes Search Results block' );
		},

		'create_draft_page_returns_500_when_wp_insert_post_fails' => function () {
			xf_qs_reset();
			$GLOBALS['xf_qs_insert_error'] = true;
			$res                           = xf_qs_call( array( XFacets_Admin_Quick_Start::class, 'ajax_create_draft_page' ) );
			xfacets_same( false, $res['success'], 'Insert failure returns error' );
			xfacets_same( 500, $res['status'], 'Insert failure returns 500' );
		},
	),
	'admin quick start tests'
);
