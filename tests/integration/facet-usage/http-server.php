<?php
/**
 * Plugin Name: XFT-142 integration HTTP server shim (test runtime only)
 * Description: Lets PHP's built-in server stand in for PHP-FPM in the facet-usage runtime. Never install on a real site.
 *
 * Loaded as a must-use plugin only by `runtime.sh serve`, and inert unless wp-config.php defines
 * XFT_INT_STATE_DIR and the request is served by `php -S`.
 *
 * `fastcgi_finish_request()` exists only under PHP-FPM, the production SAPI. Without it the
 * post-response dispatchers deliberately drop their events. This stand-in flushes the response
 * body and reports success, so delivery runs after the body as under FPM; unlike FPM, the
 * connection itself stays open until the request ends.
 *
 * @package XFacets/Tests
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'XFT_INT_STATE_DIR' ) || 'cli-server' !== PHP_SAPI ) {
	return;
}

if ( ! function_exists( 'fastcgi_finish_request' ) ) {
	function fastcgi_finish_request(): bool {
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
		flush();

		return true;
	}
}
