<?php
/**
 * Collection eligibility and the signed context token for category facet usage.
 *
 * @package XFacets/FacetUsage
 */

use XFacets\Models\XFacets_Page_Facets;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether a request may produce facet-usage events and under which context, and signs
 * that context for the browser.
 *
 * Collection context = category scope + form revision. The gates and their order are part of
 * the XFT-140 contract (fixtures X01–X16): collection enabled, not a shop manager, not
 * identifiable automation, a category scope, and the configured default form. Since XFT-146 the
 * page and every refinement resolve only the site's Filters (the default form), so the last gate
 * is an invariant guard: a scope or token naming any other form is still refused with
 * `refinement_form_unresolved`. Popular Facets is local and available on every
 * plan: the pure resolver keeps the contract's first gate (`managed_main`) so the frozen
 * fixtures replay, and this site's wiring always passes it.
 *
 * The token is `v1|lang|form|term|revision|issued_day|hmac`. It names no visitor, so every
 * visitor of a URL gets the same token on the same UTC day and full-page caching stays valid.
 * The browser returns it with each event; the server re-validates signature, age, the current
 * revision and the facet set, so no browser-supplied identity is trusted.
 */
final class XFacets_Facet_Usage_Context {

	const TOKEN_VERSION           = 'v1';
	const TOKEN_TTL_DAYS          = 7;
	const MAX_TOKEN_BYTES         = 200;
	const SYNTHETIC_MARKER        = 'xfacets_synthetic';
	const REST_ROUTE              = 'xfacets/v1/facet-usage/events';
	const SYNTHETIC_AGENT_PATTERN = '/bot|crawl|spider|slurp|headless|lighthouse|pingdom|uptime/i';

	/**
	 * Pure collection resolution.
	 *
	 * @param array    $gates    Booleans `managed_main`, `enabled`, `manager`, `synthetic`.
	 * @param callable $scope    fn(): array The request's `XFacets_Facet_Scope` result; called only
	 *                           once every visitor gate has passed.
	 * @param int      $default_form_id
	 * @param callable $revision fn( int $form_id ): string The form's current revision.
	 * @return array `{ context: { lang, form_id, category_id, revision } }` or `{ ineligible: reason }`.
	 */
	public static function resolve( array $gates, callable $scope, int $default_form_id, callable $revision ): array {
		if ( true !== ( $gates['managed_main'] ?? false ) ) {
			return array( 'ineligible' => 'not_managed_main' );
		}
		if ( true !== ( $gates['enabled'] ?? false ) ) {
			return array( 'ineligible' => 'disabled' );
		}
		if ( false !== ( $gates['manager'] ?? true ) ) {
			return array( 'ineligible' => 'excluded_manager' );
		}
		if ( false !== ( $gates['synthetic'] ?? true ) ) {
			return array( 'ineligible' => 'excluded_synthetic' );
		}

		$resolved = $scope();
		if ( ! isset( $resolved['scope'] ) ) {
			return array( 'ineligible' => (string) ( $resolved['unscoped'] ?? 'no_scope' ) );
		}
		// Only the site's Filters (the default form) is ever resolved, on page render and on
		// refinement alike (XFT-146). Kept as a guard so no other form's context can be issued.
		if ( $resolved['scope']['form_id'] !== $default_form_id ) {
			return array( 'ineligible' => 'refinement_form_unresolved' );
		}

		return array( 'context' => $resolved['scope'] + array( 'revision' => (string) $revision( $resolved['scope']['form_id'] ) ) );
	}

	/** Identifiable automation: a crawler, monitor or headless user agent, or the explicit marker. */
	public static function is_synthetic( string $user_agent, bool $marker ): bool {
		return $marker || 1 === preg_match( self::SYNTHETIC_AGENT_PATTERN, $user_agent );
	}

	/** `lang|form|term|revision`: the identity the browser compares page and refinement by. */
	public static function key( array $context ): string {
		return implode( '|', array( $context['lang'], $context['form_id'], $context['category_id'], $context['revision'] ) );
	}

	/** Sign a context for the UTC day of `$now`. */
	public static function issue( array $context, int $now, string $secret ): string {
		$payload = self::TOKEN_VERSION . '|' . self::key( $context ) . '|' . gmdate( 'Y-m-d', $now );

		return $payload . '|' . hash_hmac( 'sha256', $payload, $secret );
	}

	/**
	 * Verify a token's shape, signature and age (issued today or on one of the 6 previous UTC days).
	 *
	 * @return array|WP_Error The signed `{ lang, form_id, category_id, revision }`.
	 */
	public static function verify( $token, int $now, string $secret ) {
		if ( ! is_string( $token ) || strlen( $token ) > self::MAX_TOKEN_BYTES ) {
			return self::error( 'invalid_token' );
		}
		$parts = explode( '|', $token );
		if ( 7 !== count( $parts )
			|| self::TOKEN_VERSION !== $parts[0]
			|| 1 !== preg_match( '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D', $parts[1] ) || 20 < strlen( $parts[1] )
			|| 1 !== preg_match( '/^[1-9][0-9]{0,15}$/D', $parts[2] )
			// 0 is the reserved "No cat" context; only this site's signature can vouch for it.
			|| 1 !== preg_match( '/^(?:0|[1-9][0-9]{0,15})$/D', $parts[3] )
			|| 1 !== preg_match( '/^[a-f0-9]{16}$/D', $parts[4] )
			|| 1 !== preg_match( '/^[a-f0-9]{64}$/D', $parts[6] )
		) {
			return self::error( 'invalid_token' );
		}
		$issued = DateTimeImmutable::createFromFormat( '!Y-m-d', $parts[5], new DateTimeZone( 'UTC' ) );
		if ( false === $issued || $issued->format( 'Y-m-d' ) !== $parts[5] ) {
			return self::error( 'invalid_token' );
		}
		$payload = implode( '|', array_slice( $parts, 0, 6 ) );
		if ( ! hash_equals( hash_hmac( 'sha256', $payload, $secret ), $parts[6] ) ) {
			return self::error( 'invalid_token' );
		}
		$today = strtotime( gmdate( 'Y-m-d', $now ) . ' 00:00:00 UTC' );
		$age   = (int) floor( ( $today - $issued->getTimestamp() ) / DAY_IN_SECONDS );
		if ( $age < 0 || $age >= self::TOKEN_TTL_DAYS ) {
			return self::error( 'expired_token' );
		}

		return array(
			'lang'        => $parts[1],
			'form_id'     => (int) $parts[2],
			'category_id' => (int) $parts[3],
			'revision'    => $parts[4],
		);
	}

	/**
	 * Collection context of the current request, or null. Never throws: facet usage must not
	 * impair the page or the product search it annotates.
	 */
	public static function for_page_facets( XFacets_Page_Facets $page_facets ): ?array {
		try {
			$resolved = self::resolve(
				self::request_gates(),
				static function () use ( $page_facets ): array {
					// A valid page without a fixed category is counted under the reserved
					// "No cat" context of its language and form.
					return XFacets_Facet_Scope::for_page_facets( $page_facets, true );
				},
				absint( xfacets_get_default_filter_form_id() ),
				array( __CLASS__, 'current_revision' )
			);
		} catch ( Throwable $error ) {
			return null;
		}

		return $resolved['context'] ?? null;
	}

	/**
	 * What an eligible page hands the browser: the context key, its signed token, the facets that
	 * may count as use, the event endpoint, and whether the WP Consent API is active on this site.
	 * That flag is a site fact, not a visitor's: the browser must then take consent from that API
	 * alone, even before its script has loaded. Null when the request is not eligible.
	 */
	public static function bootstrap( XFacets_Page_Facets $page_facets ): ?array {
		$context = self::for_page_facets( $page_facets );
		if ( null === $context ) {
			return null;
		}
		try {
			return array(
				'context'     => self::key( $context ),
				'token'       => self::issue( $context, time(), self::secret() ),
				'facet_ids'   => XFacets_Facet_Usage_Revision::available_facet_ids( XFacets_Facet_Usage_Revision::rows_from_form( xfacets_get_filter_form( $context['form_id'] ) ) ),
				'endpoint'    => rest_url( self::REST_ROUTE ),
				'consent_api' => function_exists( 'wp_has_consent' ),
			);
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Re-validate a verified token against today's configuration before an event is accepted.
	 *
	 * @return int[]|WP_Error The context's currently available facet IDs.
	 */
	public static function available_facets_for( array $context ) {
		if ( $context['form_id'] !== absint( xfacets_get_default_filter_form_id() ) ) {
			return self::error( 'refinement_form_unresolved' );
		}
		$form = xfacets_get_filter_form( $context['form_id'] );
		if ( ! $form->get_id() ) {
			return self::error( 'unknown_form' );
		}
		$rows = XFacets_Facet_Usage_Revision::rows_from_form( $form );
		if ( XFacets_Facet_Usage_Revision::revision( $rows ) !== $context['revision'] ) {
			return self::error( 'stale_revision' );
		}

		return XFacets_Facet_Usage_Revision::available_facet_ids( $rows );
	}

	/** The merchant enabled collection for this site address and its tables exist. */
	public static function collection_open(): bool {
		return ( new XFacets_Facet_Usage_State() )->is_enabled() && XFacets_Facet_Usage_Store::ready();
	}

	/**
	 * Whether a consent integration on this site refuses the current request's visitor.
	 *
	 * Enabling collection is the merchant's decision and needs no consent tool; the merchant owns
	 * the site's cookie notice. An integration can stop it. With the WP Consent API active its own
	 * statistics policy decides, exactly as `wp_has_consent( 'statistics' )` answers it. A site
	 * with another tool refuses a visitor by returning false from the
	 * `xfacets_facet_usage_server_consent` filter. Both are vetoes: either one refuses, and the
	 * filter cannot turn a refusal of the API into permission. With neither, nothing refuses.
	 */
	public static function server_consent(): bool {
		$api     = function_exists( 'wp_has_consent' );
		$consent = self::integration_allows( $api, $api ? wp_has_consent( 'statistics' ) : null );

		/**
		 * Filters whether this request's visitor may be counted by category facet usage.
		 *
		 * Read by the public facet usage events endpoint for each submitted batch. Return false to
		 * refuse a visitor your consent tool has not cleared; the browser then ends its session. Only a
		 * refusal is effective: the filter does not run when the WP Consent API already refused, and
		 * any value other than false keeps the incoming answer.
		 *
		 * @since Unknown
		 * @xfacets-stability public
		 * @xfacets-backend none
		 * @xfacets-surface rest
		 * @xfacets-source-since 0.1.10 b6ab5f1d
		 *
		 * @param bool $consent The WP Consent API's statistics answer, or true when it is absent.
		 * @return bool False to refuse.
		 */
		return $consent && false !== apply_filters( 'xfacets_facet_usage_server_consent', $consent );
	}

	/**
	 * The rule itself, free of WordPress: without the WP Consent API nothing refuses; with it,
	 * its own answer for statistics is the answer.
	 *
	 * @param mixed $native `wp_has_consent( 'statistics' )` when the API is active.
	 */
	public static function integration_allows( bool $api_present, $native ): bool {
		return ! $api_present || true === $native;
	}

	/** Whether the current request is identifiable automation. */
	public static function request_is_synthetic(): bool {
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public storefront read-only synthetic traffic marker check.
		$marker = isset( $_REQUEST[ self::SYNTHETIC_MARKER ] ) || isset( $_COOKIE[ self::SYNTHETIC_MARKER ] );

		return self::is_synthetic( $agent, $marker );
	}

	/** HMAC key for context tokens, derived from the site's salts and never sent anywhere. */
	public static function secret(): string {
		return hash_hmac( 'sha256', 'xfacets-facet-usage-context-v1', wp_salt( 'auth' ) );
	}

	public static function current_revision( int $form_id ): string {
		return XFacets_Facet_Usage_Revision::revision( XFacets_Facet_Usage_Revision::rows_from_form( xfacets_get_filter_form( $form_id ) ) );
	}

	/** Visitor gates are evaluated lazily and in contract order; the first failure short-circuits. */
	private static function request_gates(): array {
		// Local on every plan: the contract's first gate is always passed here.
		$gates            = array( 'managed_main' => true );
		$gates['enabled'] = self::collection_open();
		if ( ! $gates['enabled'] ) {
			return $gates;
		}
		$gates['manager']   = function_exists( 'current_user_can' ) && current_user_can( 'manage_woocommerce' );
		$gates['synthetic'] = self::request_is_synthetic();

		return $gates;
	}

	private static function error( string $suffix ): WP_Error {
		return new WP_Error( 'xfacets_facet_usage_' . $suffix, __( 'The facet usage context is not valid.', 'xfacets' ) );
	}
}
