<?php
/**
 * First-run Quick Start card state and AJAX actions for the Filters admin page.
 *
 * Replaces the generic WordPress `notice-info` banner above the app bar with an
 * in-app, dismissible two-step card that lets an admin create a private Draft page
 * pre-populated with the `xfacets/filter-form` and `xfacets/search-results` blocks.
 *
 * @package XFacets/Admin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Coordinates the dismissible Quick Start onboarding card on `XFacets → Filters`.
 */
final class XFacets_Admin_Quick_Start {

	/** Option written once when starter facets are seeded. */
	const OPTION_SEEDED = 'xfacets_default_facets_seeded';

	/** Option persisted when the admin dismisses the onboarding card. */
	const OPTION_DISMISSED = 'xfacets_default_facets_notice_dismissed';

	/** Nonce action shared by the Quick Start dismiss and draft-page endpoints. */
	const NONCE_ACTION = 'xfacets-quick-start';

	/** Clean documentation URL (no UTM or tracking parameters). */
	const DOCS_URL = 'https://www.wpxfacets.com/docs/';

	/**
	 * Register the Quick Start AJAX handlers.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_ajax_xfacets_dismiss_quick_start', array( __CLASS__, 'ajax_dismiss' ) );
		add_action( 'wp_ajax_xfacets_create_draft_filter_page', array( __CLASS__, 'ajax_create_draft_page' ) );
	}

	/**
	 * Build the bootstrap payload embedded into the Filters editor configuration.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_state() {
		$visible = (bool) get_option( self::OPTION_SEEDED ) && ! (bool) get_option( self::OPTION_DISMISSED );

		$shop_edit_url = '';
		if ( function_exists( 'wc_get_page_id' ) ) {
			$shop_id = (int) wc_get_page_id( 'shop' );
			if ( $shop_id > 0 && 'trash' !== get_post_status( $shop_id ) && current_user_can( 'edit_post', $shop_id ) ) {
				$shop_edit_url = (string) get_edit_post_link( $shop_id, 'raw' );
			}
		}

		return array(
			'visible'          => $visible,
			'can_create_draft' => current_user_can( 'manage_options' ) && current_user_can( 'edit_pages' ),
			'shop_edit_url'    => $shop_edit_url,
			'docs_url'         => self::DOCS_URL,
			'nonce'            => wp_create_nonce( self::NONCE_ACTION ),
		);
	}

	/**
	 * Core WordPress block markup for the two-column starter Draft page.
	 *
	 * Uses only core `columns` plus the two XFacets blocks so it works cleanly
	 * across every WordPress and WooCommerce theme without third-party builders.
	 *
	 * @return string
	 */
	public static function get_draft_page_content() {
		return implode(
			"\n",
			array(
				'<!-- wp:columns {"align":"wide"} -->',
				'<div class="wp-block-columns alignwide"><!-- wp:column {"width":"30%"} -->',
				'<div class="wp-block-column" style="flex-basis:30%"><!-- wp:xfacets/filter-form /--></div>',
				'<!-- /wp:column -->',
				'',
				'<!-- wp:column {"width":"70%"} -->',
				'<div class="wp-block-column" style="flex-basis:70%"><!-- wp:xfacets/search-results /--></div>',
				'<!-- /wp:column --></div>',
				'<!-- /wp:columns -->',
			)
		);
	}

	/**
	 * Persist dismissal of the Quick Start card.
	 *
	 * @return void
	 */
	public static function ajax_dismiss() {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Security check failed. Reload the page and try again.', 'xfacets' ) ),
				403
			);
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You are not allowed to perform this action.', 'xfacets' ) ),
				403
			);
		}

		update_option( self::OPTION_DISMISSED, true, false );

		wp_send_json_success( array( 'dismissed' => true ) );
	}

	/**
	 * Create a private Draft page pre-populated with both XFacets Gutenberg blocks.
	 *
	 * @return void
	 */
	public static function ajax_create_draft_page() {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Security check failed. Reload the page and try again.', 'xfacets' ) ),
				403
			);
		}

		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_pages' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You are not allowed to create pages.', 'xfacets' ) ),
				403
			);
		}

		$page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => __( 'Product Filters', 'xfacets' ),
				'post_content' => self::get_draft_page_content(),
			),
			true
		);

		if ( is_wp_error( $page_id ) || ! is_int( $page_id ) || $page_id <= 0 ) {
			wp_send_json_error(
				array( 'message' => __( 'Could not create the draft page.', 'xfacets' ) ),
				500
			);
		}

		$edit_url = (string) get_edit_post_link( $page_id, 'raw' );
		if ( '' === $edit_url ) {
			wp_send_json_error(
				array( 'message' => __( 'The draft page was created, but its editor link could not be resolved.', 'xfacets' ) ),
				500
			);
		}

		wp_send_json_success(
			array(
				'post_id'  => $page_id,
				'edit_url' => $edit_url,
			)
		);
	}
}

XFacets_Admin_Quick_Start::init();
