<?php
/**
 * Privileged actions for the site preference and advisory catalogue coverage.
 *
 * @package XFacets/Admin
 */
defined( 'ABSPATH' ) || exit;

final class XFacets_AI_Search_Admin {
	const ACTION        = 'xfacets_semantic_search_consent';
	const STATUS_ACTION = 'xfacets_semantic_search_status';
	const NONCE         = 'xfacets-semantic-search-consent';

	public static function init(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_' . self::STATUS_ACTION, array( __CLASS__, 'status' ) );
	}

	/** Normalize only named fields after administrator and scoped CSRF checks. */
	public static function handle(): void {
		if ( ! self::authorized() ) {
			wp_send_json_error( array( 'code' => 'forbidden' ), 403 );
		} else {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in self::authorized() above.
			$action  = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? sanitize_text_field( wp_unslash( $_POST['action'] ) ) : null;
			$enabled = isset( $_POST['enabled'] ) && is_string( $_POST['enabled'] ) ? sanitize_text_field( wp_unslash( $_POST['enabled'] ) ) : null;
			// phpcs:enable

			if ( self::ACTION !== $action || ! in_array( $enabled, array( '0', '1' ), true ) ) {
				wp_send_json_error( array( 'code' => 'invalid_preference' ), 400 );
			} else {
				$result = ( new XFacets_AI_Search_Lifecycle() )->request( '1' === $enabled );
				if ( is_wp_error( $result ) ) {
					wp_send_json_error(
						array(
							'code'  => $result->get_error_code(),
							'state' => ( new XFacets_AI_Search_Lifecycle() )->projection(),
						),
						409
					);
				} else {
					wp_send_json_success( $result );
				}
			}
		}
	}

	/** Only the administrator can read eligibility and per-language coverage. */
	public static function status(): void {
		if ( ! self::authorized() ) {
			wp_send_json_error( array( 'code' => 'forbidden' ), 403 );
		} else {
			$lifecycle = new XFacets_AI_Search_Lifecycle();
			$before    = $lifecycle->projection();
			$available = null;
			$coverage  = null;
			if ( $before['enabled'] ) {
				$coverage = xfacets()->gateway_client->semantic_search_status();
			} elseif ( ! $before['withdrawal_pending'] ) {
				$available = $lifecycle->availability();
			}
			$state = $lifecycle->projection();
			wp_send_json_success(
				$state + array(
					'available_to_enable' => $state === $before ? $available : null,
					'coverage'            => $state === $before ? $coverage : null,
				)
			);
		}
	}

	private static function authorized(): bool {
		return current_user_can( 'manage_options' ) && isset( $_POST['_xfacets_nonce'] ) && is_string( $_POST['_xfacets_nonce'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), self::NONCE );
	}
}
