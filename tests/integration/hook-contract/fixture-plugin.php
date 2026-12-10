<?php
/**
 * Plugin Name: XFT-194 hook contract fixture (test runtime only)
 * Description: Registers scenario callbacks on the XFT-194 extension contracts in the disposable integration runtime. Never install on a real site.
 *
 * Linked as a must-use plugin only by tests/integration/hook-contract/run.sh, and inert unless
 * wp-config.php defines XFT_INT_STATE_DIR, the request is served by `php -S` (the runtime's HTTP
 * server, never WP-CLI) and the driver wrote `xft194-scenario.json` to the state directory.
 *
 * Every callback is an ordinary WordPress callback on a real contract: `add_filter()` and
 * `add_action()` from a site plugin, exactly as an integration registers them. The scenario only
 * chooses which callbacks exist for the next request. What the contracts deliver is appended to
 * `xft194-receipts.jsonl` in the state directory, one JSON line per event, tagged with a random
 * per-request ID. Nothing here changes plugin code, and nothing leaves the runtime.
 *
 * Scenarios:
 *
 * - `baseline` no values or request callbacks: the plugin's own behavior.
 * - `probe` a values callback that records its arguments and returns them unchanged.
 * - `rows` a values callback that relabels, reorders, drops selected and excluded rows, tampers
 *   with counts, slugs and swatches, and returns unknown, duplicate and malformed rows.
 * - `wrong-values` a values callback that returns a string.
 * - `recipe` the published facet-label recipe file, required as is.
 * - `legacy-ambient` a legacy `xfacets_after_page_facets_query` listener that switches the ambient
 *   locale and rewrites the result's language metadata, then the recipe and a recording callback.
 * - `request-subclass` an `xfacets_page_request` callback returning a subclass with page size 2.
 * - `request-inplace` an `xfacets_page_request` callback that edits the sort in place and returns null.
 * - `final-error` a catalogue-language candidate no definition matches, so both engines fail.
 * - `rate-limit` a one-request budget for the product refinement route (300-second window).
 * - `slow` refinements selecting gift wrap `yes` take about a second longer (response races).
 *
 * In every scenario the storefront shows four products per page (`loop_shop_per_page`). In every
 * scenario except `rate-limit` the refinement route budget is raised to its maximum and
 * the circuit breaker to its most tolerant policy, through the route's public filters, so the
 * driver's request volume never trips them by accident.
 *
 * @package XFacets/Tests
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'XFT_INT_STATE_DIR' ) || 'cli-server' !== PHP_SAPI || ! is_file( XFT_INT_STATE_DIR . '/xft194-scenario.json' ) ) {
	return;
}

$GLOBALS['xft194_state']   = (array) json_decode( (string) file_get_contents( XFT_INT_STATE_DIR . '/xft194-scenario.json' ), true );
$GLOBALS['xft194_request'] = bin2hex( random_bytes( 6 ) );

/** Append one receipt for this request. */
function xft194_receipt( string $kind, array $data ): void {
	$entry = array(
		'request' => $GLOBALS['xft194_request'],
		'kind'    => $kind,
		'rest'    => defined( 'REST_REQUEST' ) && REST_REQUEST,
	) + $data;
	file_put_contents( XFT_INT_STATE_DIR . '/xft194-receipts.jsonl', wp_json_encode( $entry ) . "\n", FILE_APPEND | LOCK_EX );
}

function xft194_scenario(): string {
	return (string) ( $GLOBALS['xft194_state']['scenario'] ?? 'baseline' );
}

// --- Recorders, in every scenario -----------------------------------------------------------

// How the product query ran, read before any other listener (the plugin's own runs at 10).
add_action(
	'xfacets_after_page_facets_query',
	static function ( $result ): void {
		xft194_receipt(
			'after_query',
			is_object( $result ) ? array(
				'engine'    => (string) ( $result->search_engine ?? '' ),
				'reason'    => (string) ( $result->search_fallback_reason ?? '' ),
				'transport' => (string) ( $result->product_transport ?? '' ),
				'language'  => (string) ( $result->search_language ?? '' ),
				'locale'    => (string) ( $result->search_locale ?? '' ),
			) : array( 'engine' => 'none' )
		);
	},
	1
);

add_action(
	'xfacets_after_product_search',
	static function ( $search ): void {
		xft194_receipt( 'observer', array( 'payload' => $search, 'ambient_locale' => get_locale() ) );
	}
);

// `_doing_it_wrong()` notices are captured, never treated as a silent pass.
add_action(
	'doing_it_wrong_run',
	static function ( $function_name, $message ): void {
		xft194_receipt( 'doing_it_wrong', array( 'function' => (string) $function_name, 'message' => wp_strip_all_tags( (string) $message ) ) );
	},
	10,
	2
);

// Four products per page, so six synthetic products have a second page.
add_filter( 'loop_shop_per_page', static fn() => 4, 20 );

add_filter(
	'xfacets_search_products_rate_limit',
	static function ( $policy ) {
		// A one-request budget in a long window: the caller spends it with a first request, so the
		// next one is refused whatever the clock says.
		return 'rate-limit' === xft194_scenario() ? array( 'limit' => 1, 'window' => 300 ) : array( 'limit' => 600, 'window' => 10 );
	}
);
add_filter(
	'xfacets_search_products_circuit_breaker',
	static function () {
		return array( 'failures' => 10, 'cooldown' => 5, 'slow_seconds' => 10 );
	}
);

// --- Scenario callbacks ---------------------------------------------------------------------

/** A values callback that records what it received and returns the rows unchanged. */
function xft194_record_values( array $values, array $facet, array $context ): array {
	xft194_receipt(
		'values',
		array(
			'facet'          => $facet,
			'context'        => $context,
			'labels'         => array_column( $values, 'label' ),
			'ambient_locale' => get_locale(),
		)
	);

	return $values;
}

switch ( xft194_scenario() ) {
	case 'probe':
		add_filter( 'xfacets_facet_values', 'xft194_record_values', 10, 3 );
		break;

	case 'rows':
		add_filter(
			'xfacets_facet_values',
			static function ( array $values, array $facet ) {
				$by_slug = array_column( $values, null, 'slug' );
				if ( 'xft194-colour' === $facet['slug'] ) {
					$green           = $by_slug['green'];
					$green['label']  = "  <b>Forest</b>\n green  ";
					$green['count']  = 999;
					$green['swatch'] = array( 'type' => 'color', 'value' => '#000000' );
					$green['evil']   = '<script>';
					$blue            = $by_slug['blue'];
					$blue['label']   = 5;

					// Red is selected and black excluded in the request: both are left out here.
					return array( $blue, $green, array( 'slug' => 'purple', 'label' => 'Purple', 'count' => 7 ), array( 'slug' => 'green', 'label' => 'Second green' ), 'not a row', array( 'label' => 'No slug' ), array( 'slug' => 1.5, 'label' => 'Float' ) );
				}
				if ( 'xft194-wrap' === $facet['slug'] ) {
					$yes          = $by_slug['yes'];
					$yes['label'] = str_repeat( 'L', 250 );

					return array( $by_slug['no'], $yes );
				}

				return $values;
			},
			10,
			2
		);
		break;

	case 'wrong-values':
		add_filter( 'xfacets_facet_values', static fn() => 'not an array' );
		break;

	case 'legacy-ambient':
		// A legacy listener, registered the way existing sites use this advanced action: it changes
		// the ambient locale and the result's language metadata after the query ran.
		add_action(
			'xfacets_after_page_facets_query',
			static function ( $result ): void {
				add_filter( 'locale', static fn() => 'ro_RO', PHP_INT_MAX );
				$result->search_language = 'zz';
				$result->search_locale   = 'zz_ZZ';
			},
			5
		);
		add_filter( 'xfacets_facet_values', 'xft194_record_values', 20, 3 );
		// Falls through: the recipe runs in this scenario too.
	case 'recipe':
		require dirname( __DIR__, 2 ) . '/tools/reference/recipes/facet-labels.php';
		break;

	case 'request-subclass':
		add_filter(
			'xfacets_page_request',
			static function ( $req ) {
				$copy = new class() extends \XFacets\Models\CacheServers\XFacets_Cache_Server_Req {};
				foreach ( get_object_vars( $req ) as $name => $value ) {
					$copy->$name = $value;
				}
				$copy->limit = 2;
				xft194_receipt( 'page_request', array( 'returned' => 'subclass' ) );

				return $copy;
			}
		);
		break;

	case 'request-inplace':
		add_filter(
			'xfacets_page_request',
			static function ( $req ) {
				$req->sort = 'price-desc';
				xft194_receipt( 'page_request', array( 'returned' => 'null' ) );

				return null;
			}
		);
		break;

	case 'final-error':
		add_filter( 'xfacets_current_catalog_language', static fn() => 'zz' );
		break;

	case 'slow':
		add_filter(
			'rest_pre_dispatch',
			static function ( $result ) {
				$wrap = $_GET['f_xft194-wrap'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test fixture timing only.
				if ( in_array( 'yes', is_array( $wrap ) ? $wrap : explode( ',', (string) $wrap ), true ) ) {
					usleep( 1100000 );
				}

				return $result;
			}
		);
		break;
}

// --- Browser instrumentation ----------------------------------------------------------------

// On the browser page only: a consent filter installed through `wp.hooks` right after core loads
// it, the published results-counter recipe, and a load-order trace. All inline, from this file.
add_action(
	'wp_enqueue_scripts',
	static function (): void {
		if ( empty( $GLOBALS['xft194_state']['browser'] ) ) {
			return;
		}
		wp_add_inline_script(
			'wp-hooks',
			'window.__xft194Order = [ "wp-hooks" ]; window.__xft194Consent = [];'
			. 'wp.hooks.addFilter( "xfacets_facet_usage_consent", "xft194/consent", function ( allowed ) { window.__xft194Consent.push( allowed ); return allowed; } );'
			. 'window.__xft194Order.push( "consent-filter" );'
		);
		wp_add_inline_script( 'xfacets-search-app-facets', 'window.__xft194Order.push( "facets-before" );', 'before' );
		wp_add_inline_script(
			'xfacets-search-app-facets',
			'window.__xft194Order.push( "facets-after:" + ( wp.hooks.hasFilter( "xfacets_facet_usage_consent", "xft194/consent" ) ? "filter-present" : "filter-missing" ) );'
			. (string) file_get_contents( dirname( __DIR__, 2 ) . '/tools/reference/recipes/results-counter.js' ),
			'after'
		);
	},
	20
);
