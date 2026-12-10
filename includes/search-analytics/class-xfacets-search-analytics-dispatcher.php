<?php
/**
 * Request-local post-response delivery for search analytics.
 *
 * @package XFacets/SearchAnalytics
 */

defined( 'ABSPATH' ) || exit;

/** Defers one accepted delta in memory and writes only after a supported response flush. */
final class XFacets_Search_Analytics_Dispatcher {

	private XFacets_Search_Analytics_Budget $budget;
	private ?object $gateway_adapter;
	private $response_finisher;
	private $status_provider;
	private ?array $pending  = null;
	private bool $registered = false;

	public function __construct(
		?callable $response_finisher = null,
		?callable $status_provider = null,
		?XFacets_Search_Analytics_Budget $budget = null,
		?object $gateway_adapter = null
	) {
		$this->budget            = $budget ?: new XFacets_Search_Analytics_Budget();
		$this->gateway_adapter   = is_object( $gateway_adapter ) && method_exists( $gateway_adapter, 'commit' )
			? $gateway_adapter
			: null;
		$this->response_finisher = $response_finisher ?: static function (): bool {
			if ( ! function_exists( 'fastcgi_finish_request' ) ) {
				return false;
			}

			if ( function_exists( 'session_status' ) && PHP_SESSION_ACTIVE === session_status() ) {
				session_write_close();
			}
			ignore_user_abort( true );

			return true === fastcgi_finish_request();
		};
		$this->status_provider   = $status_provider ?: static function (): int {
			$status = http_response_code();

			return false === $status ? 200 : (int) $status;
		};
	}

	/** Defer one semantic gateway commit without carrying any physical index identity. */
	public function defer_gateway( XFacets_Search_Analytics_Delta $delta ) {
		if ( null === $this->gateway_adapter ) {
			return $this->error( 'gateway_unavailable', 'The Search Analytics gateway adapter is unavailable.' );
		}

		return $this->defer_pending( array( 'delta' => $delta ) );
	}

	private function defer_pending( array $pending ) {
		if ( null !== $this->pending ) {
			return $this->error( 'dispatcher_full', 'The request already contains a search analytics event.' );
		}

		$budget = $this->budget->consume_request();
		if ( is_wp_error( $budget ) ) {
			return $budget;
		}

		$this->pending = $pending;
		if ( ! $this->registered ) {
			register_shutdown_function( array( $this, 'flush' ) );
			$this->registered = true;
		}

		return true;
	}

	/**
	 * Flush after the functional response. Unsupported SAPI and 5xx responses drop the event.
	 *
	 * Public for the registered shutdown callback and focused tests only.
	 *
	 * @return array|true|WP_Error
	 */
	public function flush() {
		if ( null === $this->pending ) {
			return true;
		}

		$pending       = $this->pending;
		$this->pending = null;

		$status = (int) call_user_func( $this->status_provider );
		if ( $status >= 500 ) {
			return $this->error( 'response_failed', 'The functional response failed before analytics delivery.' );
		}

		if ( true !== call_user_func( $this->response_finisher ) ) {
			return $this->error( 'unsupported_sapi', 'The current SAPI cannot deliver analytics after the response.' );
		}

		return $this->gateway_adapter->commit( $pending['delta'] );
	}

	private function error( string $suffix, string $message ): WP_Error {
		return new WP_Error( 'xfacets_search_analytics_' . $suffix, $message );
	}
}
