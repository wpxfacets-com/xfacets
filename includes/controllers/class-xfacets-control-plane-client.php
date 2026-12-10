<?php
/**
 * Control-plane API client for optional Managed Elasticsearch subscriptions.
 *
 * @package XFacets/Controllers
 */

defined( 'ABSPATH' ) || exit;

/**
 * Authenticates requests to the wpxfacets.com control plane using the site's optional
 * Managed Elasticsearch license key and secret, and caches subscription/quota state.
 *
 * Plugin updates are served by WordPress.org; this class handles only Managed Elasticsearch
 * subscription authentication and quota state.
 *
 * @since 0.2.0
 */
class XFacets_Control_Plane_Client {

	/**
	 * Default production control-plane API base URL.
	 *
	 * @var string
	 */
	private static $api_base = 'https://www.wpxfacets.com/wp-json/xfacets/v1.0';

	/**
	 * Option storing the last authenticated indexed-product quota.
	 *
	 * @var string
	 */
	private const MAX_INDEXED_PRODUCTS_OPTION = '_xfacets_max_indexed_products';

	/**
	 * Transient caching the most recent `/subscriptions` response.
	 *
	 * @var string
	 */
	private const SUBSCRIPTION_CACHE_KEY = '_xfacet_helper_subscription';

	/**
	 * Get the wpxfacets.com API base URL, filterable via `xfs_api_base`.
	 *
	 * @return string
	 */
	public static function get_api_base() {
		// Precedence: `XFACETS_API_BASE` wp-config constant (per-environment override, e.g. pointing
		// a local test site at a local wpxfacets.com) -> `xfs_api_base` filter -> production default.
		$base = defined( 'XFACETS_API_BASE' ) ? XFACETS_API_BASE : self::$api_base;

		/**
		 * Filters the control-plane API origin used for updates, licensing and managed slot calls.
		 *
		 * Read whenever the plugin calls the wpxfacets.com control plane. The `XFACETS_API_BASE`
		 * constant, when defined, replaces the production default before the filter runs. The value is not
		 * validated, and the requests it addresses carry site credentials. The name keeps the
		 * control-plane `xfs_` prefix.
		 *
		 * @since Unknown
		 * @xfacets-stability internal
		 * @xfacets-backend none
		 * @xfacets-surface any
		 * @xfacets-source-since 1.0.0 b3661452
		 * @internal Operator/deployment override; never an integration point.
		 *
		 * @param string $base API base URL.
		 * @return string API base URL.
		 */
		return apply_filters( 'xfs_api_base', $base ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Retained internal control-plane prefix documented in hooks.json.
	}

	/**
	 * Read the cached subscription payload without making any outbound HTTP request.
	 *
	 * @return array|false Cached subscription payload, or false when absent or unconfigured.
	 */
	public static function get_cached_subscription_data() {
		if ( ! self::has_credentials() ) {
			return false;
		}

		$data = get_transient( self::SUBSCRIPTION_CACHE_KEY );
		return is_array( $data ) ? $data : false;
	}

	/**
	 * Validate the configured control-plane API base URL.
	 *
	 * Requires HTTPS for remote hosts; plain HTTP is permitted only for local loopback hosts
	 * during local development or automated testing.
	 *
	 * @param string $api_base Candidate API base URL.
	 * @return bool
	 */
	private static function is_valid_api_base( $api_base ) {
		if ( ! is_string( $api_base ) || '' === trim( $api_base ) ) {
			return false;
		}

		$parts  = wp_parse_url( $api_base );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );

		if ( '' === $host ) {
			return false;
		}

		if ( 'https' === $scheme ) {
			return true;
		}

		return 'http' === $scheme && in_array( $host, array( 'localhost', '127.0.0.1', '::1', '[::1]' ), true );
	}

	/**
	 * Get the site's Managed Elasticsearch subscription data from wpxfacets.com, cached in a
	 * transient (5 minutes on success, 15 minutes on failure).
	 *
	 * Returns false without making any network request when no license credentials are stored.
	 *
	 * @param bool $refresh Bypass and replace the cached subscription response.
	 * @return array|false Decoded subscription payload, or false when unconfigured or unreachable.
	 */
	public static function get_subscription_data( $refresh = false ) {
		if ( ! self::has_credentials() ) {
			return false;
		}

		if ( $refresh ) {
			delete_transient( self::SUBSCRIPTION_CACHE_KEY );
		}

		$data = get_transient( self::SUBSCRIPTION_CACHE_KEY );
		if ( false === $data ) {
			$request = self::api_get_subscriptions();

			if ( 200 !== (int) wp_remote_retrieve_response_code( $request ) ) {
				set_transient( self::SUBSCRIPTION_CACHE_KEY, array(), 15 * MINUTE_IN_SECONDS );
				return false;
			}

			$data = json_decode( wp_remote_retrieve_body( $request ), true );
			if ( empty( $data ) || ! is_array( $data ) ) {
				return false;
			}

			set_transient( self::SUBSCRIPTION_CACHE_KEY, $data, 5 * MINUTE_IN_SECONDS );
		}

		self::store_index_entitlement( $data );

		return $data;
	}

	/**
	 * Return the last authenticated product-index entitlement received from wpxfacets.com.
	 *
	 * The first read primes the value through the subscription endpoint when credentials exist.
	 * Only valid active responses replace the last-known-good value. Zero means no code-enforced
	 * limit is available yet.
	 *
	 * @param bool $refresh Bypass the cached subscriptions response before reading.
	 * @return int
	 */
	public static function get_max_indexed_products( $refresh = false ) {
		$stored_limit = get_option( self::MAX_INDEXED_PRODUCTS_OPTION, false );

		if ( $refresh || false === $stored_limit ) {
			self::get_subscription_data( $refresh );
			$stored_limit = get_option( self::MAX_INDEXED_PRODUCTS_OPTION, false );
		}

		return false === $stored_limit ? 0 : absint( $stored_limit );
	}

	/**
	 * Return the locally stored entitlement without making a subscriptions API request.
	 *
	 * @return int|null Positive limit, 0 for unlimited, or null before the first valid response.
	 */
	public static function get_stored_max_indexed_products() {
		$stored_limit = get_option( self::MAX_INDEXED_PRODUCTS_OPTION, null );

		return null === $stored_limit ? null : absint( $stored_limit );
	}

	/**
	 * Persist only an authenticated, active entitlement as last-known-good state.
	 *
	 * A zero value is meaningful: it disables the pilot code limit for Custom or otherwise
	 * unconfigured plans. Responses from older servers omit the field and leave the saved value.
	 *
	 * @param array $data Decoded subscriptions endpoint response.
	 * @return void
	 */
	private static function store_index_entitlement( $data ) {
		if (
			! is_array( $data )
			|| empty( $data['active'] )
			|| ! array_key_exists( 'max_indexed_products', $data )
		) {
			return;
		}

		update_option(
			self::MAX_INDEXED_PRODUCTS_OPTION,
			absint( $data['max_indexed_products'] ),
			false
		);
	}

	/**
	 * Whether both a license key and license secret are configured locally.
	 *
	 * @return bool
	 */
	private static function has_credentials() {
		$settings = get_option( 'xfacets_settings', array() );
		$auth     = is_array( $settings ) ? ( $settings['auth'] ?? array() ) : array();

		return ! empty( $auth['licence_key'] ) && ! empty( $auth['licence_secret'] );
	}

	/**
	 * Call the wpxfacets.com `/subscriptions` endpoint, authenticated via `authenticate_ws_call()`.
	 *
	 * @return array|\WP_Error
	 */
	private static function api_get_subscriptions() {
		$args = array(
			'method'  => 'GET',
			'timeout' => 30,
		);

		return self::authenticated_api_request( '/subscriptions', $args );
	}

	/**
	 * Send one HMAC-authenticated request to the fixed WPXFacets API origin.
	 *
	 * Callers provide only an absolute API path, never a complete URL, so license credentials
	 * cannot be redirected to another host. The exact encoded body is signed before transport.
	 *
	 * An optional internal `xfacets_expected_authority` argument binds the request to the control
	 * plane authority an earlier action captured (see `api_authority()`). It is checked against the
	 * exact API base this request's URL is built from and the license key it is signed with, is
	 * never sent, and a mismatch sends nothing.
	 *
	 * @param string $path Versioned API path relative to `get_api_base()`.
	 * @param array  $args `wp_remote_request()` arguments.
	 * @return array|\WP_Error
	 */
	public static function authenticated_api_request( $path, array $args = array() ) {
		if ( ! is_string( $path ) || 1 !== preg_match( '#^/[a-z0-9][a-z0-9/_-]*$#', $path ) ) {
			return new WP_Error( 'xfacets_invalid_api_path', __( 'The WPXFacets API path is invalid.', 'xfacets' ) );
		}

		$expected_authority = $args['xfacets_expected_authority'] ?? null;
		unset( $args['xfacets_expected_authority'] );
		$authority_changed = false;

		// One snapshot of the origin: the request goes to, and the binding is checked against, it.
		$api_base = rtrim( (string) self::get_api_base(), '/' );
		if ( ! self::is_valid_api_base( $api_base ) ) {
			return new WP_Error( 'xfacets_invalid_api_base', __( 'The WPXFacets API base URL is invalid.', 'xfacets' ) );
		}
		$url = $api_base . $path;

		if ( ! self::authenticate_ws_call( $url, $args, $expected_authority, $authority_changed, $api_base ) ) {
			return $authority_changed
				? new WP_Error( 'xfacets_api_authority_changed', __( 'The license or control-plane origin changed since this environment action started. Nothing was sent.', 'xfacets' ) )
				: new WP_Error( 'authentication', __( 'Authentication failed.', 'xfacets' ) );
		}

		// Never forward signed Bearer / HMAC headers across HTTP redirects to another origin.
		$args['redirection'] = 0;

		return wp_remote_request( $url, $args );
	}

	/**
	 * Opaque identity of the control plane this site currently talks to: the API origin and the
	 * license key that selects the subscription's registry there. A renewed or refreshed secret
	 * keeps it; another key or origin changes it. Never contains a credential.
	 *
	 * @return string|null Hex digest, or null without a license key.
	 */
	public static function api_authority() {
		$settings = get_option( 'xfacets_settings', array() );
		$key      = is_array( $settings ) ? ( $settings['auth']['licence_key'] ?? '' ) : '';

		return is_string( $key ) && '' !== $key ? self::authority_fingerprint( $key ) : null;
	}

	/**
	 * Compute the SHA-256 fingerprint binding an API base origin and license key.
	 *
	 * @param string      $licence_key License key that selects the registry.
	 * @param string|null $api_base    Exact API base of the request; the configured one when omitted.
	 * @return string
	 */
	private static function authority_fingerprint( $licence_key, $api_base = null ) {
		$base = null === $api_base ? (string) self::get_api_base() : (string) $api_base;

		return hash( 'sha256', rtrim( $base, '/' ) . "\n" . (string) $licence_key );
	}

	/**
	 * Sign a request with the site's license key/secret (HMAC-SHA256 over host/URI/method/body),
	 * adding `Authorization` and `X-Facets-Signature` headers to `$args`.
	 *
	 * @param string      $url                Request URL.
	 * @param array       $args               `wp_remote_request()` args, passed by reference.
	 * @param string|null $expected_authority Optional expected authority digest.
	 * @param bool|null   $authority_changed  Set to true when `$expected_authority` mismatches.
	 * @param string|null $api_base           Exact API base snapshot used to build `$url`.
	 * @return bool False (without mutating anything) when no license key/secret is configured or authority mismatched.
	 */
	private static function authenticate_ws_call( &$url, &$args, $expected_authority = null, &$authority_changed = null, $api_base = null ) {
		$settings = get_option( 'xfacets_settings', array() );
		$auth     = is_array( $settings ) ? ( $settings['auth'] ?? array() ) : array();

		if ( empty( $auth['licence_key'] ) || empty( $auth['licence_secret'] ) ) {
			return false;
		}

		// Bind at signing time: the origin this URL was built from and the key signed below must be
		// the authority the caller captured. The API base is never evaluated a second time here.
		if (
			null !== $expected_authority
			&& (
				! is_string( $expected_authority )
				|| ! is_string( $api_base )
				|| ! hash_equals( $expected_authority, self::authority_fingerprint( $auth['licence_key'], $api_base ) )
			)
		) {
			$authority_changed = true;
			return false;
		}

		$request_uri  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query_string = wp_parse_url( $url, PHP_URL_QUERY );

		if ( is_string( $query_string ) ) {
			$request_uri .= '?' . $query_string;
		}

		$data = array(
			'host'        => wp_parse_url( $url, PHP_URL_HOST ),
			'request_uri' => $request_uri,
			'method'      => ! empty( $args['method'] ) ? $args['method'] : 'GET',
		);

		if ( ! empty( $args['body'] ) ) {
			$data['body'] = $args['body'];
		}

		$signature = hash_hmac( 'sha256', (string) wp_json_encode( $data ), $auth['licence_secret'] );
		if ( empty( $args['headers'] ) ) {
			$args['headers'] = array();
		}

		// Credentials travel only in headers (Authorization + X-Facets-Signature). They are
		// deliberately NOT appended to the URL, where they would leak into server access logs,
		// proxies and Referer headers.
		$headers         = array(
			'Authorization'      => 'Bearer ' . $auth['licence_key'],
			'X-Facets-Signature' => $signature,
		);
		$args['headers'] = wp_parse_args( $headers, $args['headers'] );

		return true;
	}
}
