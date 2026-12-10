<?php
/**
 * Shared navigation data for the XFacets admin applications.
 *
 * @package XFacets/Admin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps navigation URLs, moved-tab redirects and connection verification consistent across apps.
 */
class XFacets_Admin_Navigation {

	const VERIFIED_CONNECTION_OPTION = 'xfacets_es_verified_connection';

	/**
	 * URLs shared by every XFacets admin application, in navigation order.
	 *
	 * `connection`, `license` and `popular_facets` open a tab of their page directly, so a link
	 * between screens never has to know a tab slug.
	 *
	 * @return array
	 */
	public static function get_urls() {
		return array(
			'filter_forms'   => admin_url( 'admin.php?page=xfacets-filter-forms' ),
			'elastic_server' => admin_url( 'admin.php?page=xfacets-elastic-server' ),
			'sync'           => admin_url( 'admin.php?page=xfacets-sync' ),
			'settings'       => admin_url( 'admin.php?page=xfacets-settings' ),
			'connection'     => admin_url( 'admin.php?page=xfacets-elastic-server&tab=connection' ),
			'license'        => admin_url( 'admin.php?page=xfacets-settings&tab=license' ),
			'popular_facets' => admin_url( 'admin.php?page=xfacets-filter-forms&tab=popular-facets' ),
			'pricing'        => 'https://www.wpxfacets.com/managed-elasticsearch/',
		);
	}

	/**
	 * Shared translation strings for the Free-plan badge, discreet banner, and plan links.
	 *
	 * @return array
	 */
	public static function get_free_plan_i18n() {
		return require dirname( __DIR__ ) . '/i18n/admin-free-plan.php';
	}

	/**
	 * Navigation state shared by the admin applications.
	 *
	 * Elastic Server is always part of the navigation: it hosts the connection settings, so it
	 * must be reachable before a connection exists and while the service is down.
	 *
	 * @return array
	 */
	public static function get_state() {
		$verification = get_option( self::VERIFIED_CONNECTION_OPTION, array() );
		$verified_at  = is_array( $verification ) ? (string) ( $verification['verified_at'] ?? '' ) : '';
		$settings     = class_exists( 'XFacets_Admin_Settings' ) ? XFacets_Admin_Settings::get_settings() : array();
		$auth         = is_array( $settings['auth'] ?? null ) ? $settings['auth'] : array();
		$has_license  = ! empty( $auth['licence_key'] ) && ! empty( $auth['licence_secret'] );
		$is_pro       = false;

		if ( $has_license ) {
			$cached_subscription = class_exists( 'XFacets_Control_Plane_Client' )
				? XFacets_Control_Plane_Client::get_cached_subscription_data()
				: false;
			if ( is_array( $cached_subscription ) ) {
				$is_pro = ! empty( $cached_subscription['active'] );
			} elseif ( is_array( $verification ) ) {
				$stored_auth  = (string) ( $verification['auth_fingerprint'] ?? '' );
				$current_auth = self::get_auth_fingerprint( $auth );
				$verified_ts  = '' !== $verified_at ? strtotime( $verified_at ) : false;
				$is_fresh     = false !== $verified_ts && ( time() - $verified_ts ) <= 86400;
				$is_pro       = '' !== $current_auth
					&& '' !== $stored_auth
					&& hash_equals( $stored_auth, $current_auth )
					&& $is_fresh;
			}
		}

		return array(
			'verified_at' => $verified_at,
			'plan'        => $is_pro ? 'pro' : 'free',
		);
	}

	/**
	 * Where a bookmarked Settings tab that moved to another screen now lives.
	 *
	 * Only the Settings page and the tabs that left it are mapped: `tab=server` (and its numeric
	 * predecessor `1`) opens Elastic Server's Connection tab, and `tab=popular-facets` opens the
	 * Popular Facets tab of Filter forms with the report view the link named. Only the plugin's
	 * own view keys are carried, and only in their expected shape; the report validates them again
	 * when it renders. Everything else returns an empty string: no redirect.
	 *
	 * @param array $query Unslashed GET parameters of the request.
	 * @return string Absolute admin URL, or '' when the request is not a moved bookmark.
	 */
	public static function legacy_redirect_url( array $query ) {
		if ( 'xfacets-settings' !== ( $query['page'] ?? null ) || ! is_string( $query['tab'] ?? null ) || isset( $query['action'] ) ) {
			return '';
		}

		$urls = self::get_urls();
		if ( in_array( $query['tab'], array( 'server', '1' ), true ) ) {
			return $urls['connection'];
		}
		if ( 'popular-facets' !== $query['tab'] ) {
			return '';
		}

		$formats = array(
			'xfacets_pf_category' => '/^[0-9]{1,15}$/D',
			'xfacets_pf_lang'     => '/^[A-Za-z0-9_-]{1,32}$/D',
			'xfacets_pf_range'    => '/^[0-9]{1,3}$/D',
		);
		$view    = array();
		foreach ( $formats as $key => $format ) {
			if ( is_string( $query[ $key ] ?? null ) && 1 === preg_match( $format, $query[ $key ] ) ) {
				$view[ $key ] = $query[ $key ];
			}
		}

		return $view ? add_query_arg( $view, $urls['popular_facets'] ) : $urls['popular_facets'];
	}

	/**
	 * Send a moved Settings bookmark to its new screen before anything is printed.
	 *
	 * Runs on `admin_init`, after the `init` handlers have processed (and redirected) any form
	 * submission, and only for a read: a POST is never redirected. Only administrators who could
	 * open the destination are redirected; anyone else keeps WordPress' own access check.
	 *
	 * @return void
	 */
	public static function redirect_legacy_urls() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$url = self::legacy_redirect_url( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		if ( '' === $url ) {
			return;
		}

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Remember that the current slot assignment successfully authenticated through the gateway.
	 *
	 * @param array $es_settings Retained for call-site compatibility; no credentials are read.
	 * @return void
	 */
	public static function mark_elastic_server_verified( $es_settings ) {
		$fingerprint = self::get_credentials_fingerprint( $es_settings );
		if ( '' === $fingerprint ) {
			return;
		}

		$settings = class_exists( 'XFacets_Admin_Settings' ) ? XFacets_Admin_Settings::get_settings() : array();
		$auth     = is_array( $settings['auth'] ?? null ) ? $settings['auth'] : array();

		update_option(
			self::VERIFIED_CONNECTION_OPTION,
			array(
				'fingerprint'      => $fingerprint,
				'auth_fingerprint' => self::get_auth_fingerprint( $auth ),
				'verified_at'      => gmdate( 'c' ),
			),
			false
		);
	}

	/**
	 * Whether the stored verification belongs to the current managed slot assignment.
	 *
	 * @param array|null $es_settings Optional current settings, mainly useful after a check.
	 * @return bool
	 */
	public static function is_elastic_server_verified( $es_settings = null ) {
		if ( null === $es_settings ) {
			$settings    = XFacets_Admin_Settings::get_settings();
			$es_settings = $settings['es'] ?? array();
		}

		$current_fingerprint = self::get_credentials_fingerprint( $es_settings );
		$verification        = get_option( self::VERIFIED_CONNECTION_OPTION, array() );
		$stored_fingerprint  = is_array( $verification ) ? (string) ( $verification['fingerprint'] ?? '' ) : '';

		$is_verified = '' !== $current_fingerprint
			&& '' !== $stored_fingerprint
			&& hash_equals( $stored_fingerprint, $current_fingerprint );

		if ( $is_verified ) {
			return true;
		}

		// Adopt an existing successful cached check when this option is introduced on an
		// already-connected installation. Settings changes flush this transient, so the
		// cached verdict cannot belong to a previous assignment.
		$app       = function_exists( 'xfacets' ) ? xfacets() : null;
		$services  = is_object( $app ) ? get_object_vars( $app ) : array();
		$transport = $services['product_transport'] ?? null;
		if ( '' !== $current_fingerprint && is_object( $transport ) && method_exists( $transport, 'cached_connection_status' ) ) {
			$cached_status = $transport->cached_connection_status();
			if ( is_array( $cached_status ) && ! empty( $cached_status['ok'] ) ) {
				self::mark_elastic_server_verified( $es_settings );
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove the remembered verification after an explicit disconnect.
	 *
	 * @return void
	 */
	public static function forget_elastic_server_verification() {
		delete_option( self::VERIFIED_CONNECTION_OPTION );
	}

	/**
	 * Build a non-reversible fingerprint for the current managed slot assignment.
	 *
	 * @param array $es_settings Retained for call-site compatibility; no credentials are read.
	 * @return string
	 */
	private static function get_credentials_fingerprint( $es_settings ) {
		$assignment = class_exists( '\\XFacets\\Indexables\\XFacets_Index_Slot_Assignment' )
			? \XFacets\Indexables\XFacets_Index_Slot_Assignment::current()
			: null;
		if ( ! $assignment ) {
			return '';
		}

		return hash_hmac(
			'sha256',
			implode( "\n", array( 'gateway', $assignment->cache_server_id(), $assignment->slot(), $assignment->revision() ) ),
			wp_salt( 'auth' )
		);
	}

	/**
	 * Build a non-reversible fingerprint binding stored license credentials for badge freshness checks.
	 *
	 * @param array $auth Auth settings (`licence_key`, `licence_secret`).
	 * @return string
	 */
	private static function get_auth_fingerprint( array $auth ) {
		$key    = (string) ( $auth['licence_key'] ?? '' );
		$secret = (string) ( $auth['licence_secret'] ?? '' );
		if ( '' === $key || '' === $secret ) {
			return '';
		}

		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'xfacets-auth';
		return hash_hmac( 'sha256', $key . "\n" . $secret, $salt );
	}
}
