<?php
/**
 * Subscription-level Data Processing Agreement status for the Elastic Server → DPA tab.
 *
 * @package XFacets/Admin
 */

use XFacets\Indexables\XFacets_Index_Slot_Assignment;

defined( 'ABSPATH' ) || exit;

/**
 * One DPA status and acceptance path for the managed analytics features (XFT-154).
 *
 * The status is always the control plane's server-derived {status, version, accept_url} object
 * mirrored by XFacets_Search_Analytics_Dpa_Cache. It says whether the current version is
 * accepted, not which features that version covers; only the agreement text states coverage. Acceptance happens only on wpxfacets.com; this
 * site never records, infers or forwards it, and accepting never enables Search Analytics.
 * Popular Facets is local to the site and has nothing to do with this agreement.
 */
final class XFacets_Admin_Dpa {

	const ACTION_REFRESH = 'xfacets_dpa_refresh';

	public static function init(): void {
		add_action( 'wp_ajax_' . self::ACTION_REFRESH, array( __CLASS__, 'ajax_refresh' ) );
	}

	/**
	 * Query-free bootstrap state: reads only the local mirror and the stored assignment.
	 *
	 * `dpa` is null until the control plane has been read once. `environment` is `main`,
	 * `secondary` or `none`; it only explains where collection can run and never changes the
	 * subscription-wide DPA status.
	 */
	public static function get_bootstrap_state(): array {
		$cache      = new XFacets_Search_Analytics_Dpa_Cache();
		$fetched    = $cache->fetched_at();
		$assignment = XFacets_Index_Slot_Assignment::current();

		if ( null === $assignment ) {
			$environment = 'none';
		} else {
			$environment = XFacets_Index_Slot_Assignment::MAIN_SLOT === $assignment->slot() ? 'main' : 'secondary';
		}

		return array(
			'dpa'            => $cache->get(),
			'checked_at_gmt' => null === $fetched ? null : gmdate( 'Y-m-d\TH:i:s\Z', $fetched ),
			'environment'    => $environment,
		);
	}

	/**
	 * Re-read the authoritative DPA state, e.g. after the merchant returns from wpxfacets.com.
	 *
	 * The browser contributes no status, version, token, subscription or return URL: the existing
	 * authenticated control-plane client resolves the installation and overwrites the local mirror
	 * only after validating the complete slot/DPA response contract. A failed read keeps the last
	 * validated status. The response carries the dependent tab states so every tab shows the same
	 * status.
	 */
	public static function ajax_refresh(): void {
		if ( ! self::authorized_request() ) {
			wp_send_json_error(
				array( 'message' => __( 'The request is not valid anymore. Please reload the page and try again.', 'xfacets' ) ),
				403
			);
		}

		$result = ( new XFacets_Index_Slot_API_Client() )->list_slots();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => 'xfacets_dpa_refresh_failed',
					'message' => __( 'The Data Processing Agreement status could not be checked. Try again shortly.', 'xfacets' ),
					'state'   => self::get_bootstrap_state(),
				),
				502
			);
		}

		wp_send_json_success(
			array(
				'state'     => self::get_bootstrap_state(),
				'analytics' => XFacets_Admin_Search_Analytics::get_bootstrap_state(),
			)
		);
	}

	/** Strings rendered by the DPA tab and the DPA notices of the analytics tabs. */
	public static function get_i18n(): array {
		return require dirname( __DIR__ ) . '/i18n/admin-dpa.php';
	}

	private static function authorized_request(): bool {
		return current_user_can( 'manage_options' )
			&& isset( $_POST['_xfacets_nonce'] ) && is_string( $_POST['_xfacets_nonce'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_xfacets_nonce'] ) ), 'xfacets' );
	}
}

XFacets_Admin_Dpa::init();
