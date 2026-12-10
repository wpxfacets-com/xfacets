<?php
/**
 * Query Monitor integration for XFacets search diagnostics.
 *
 * @package XFacets/Controllers
 */

namespace XFacets\Controllers;

use XFacets\Debug\XFacets_Search_Diagnostic_Event;
use XFacets\Debug\XFacets_Search_Diagnostics;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\QM_Collectors' ) ) {
	return;
}

/**
 * Owns the diagnostic data Query Monitor renders.
 *
 * The previous collector held nothing and the outputter read a global on every render. Putting
 * the data here means it is captured once, at Query Monitor's own `process()` point, and the
 * outputters — HTML and headers — see exactly the same snapshot.
 *
 * @since 1.0.0
 */
class QueryMonitorCollector extends \QM_Collector {

	/**
	 * Collector ID. Query Monitor derives the panel id, the container element id and the
	 * `X-QM-xfacets-*` header prefix from this.
	 *
	 * @var string
	 */
	public $id = 'xfacets';

	/**
	 * @return string
	 */
	public function name() {
		return esc_html__( 'XFacets Search', 'xfacets' );
	}

	/**
	 * Copy the request's diagnostics out of the service.
	 *
	 * @return void
	 */
	public function process() {
		$diagnostics = XFacets_Search_Diagnostics::instance();

		$this->data->events  = $diagnostics->events();
		$this->data->summary = $diagnostics->summary();
		$this->data->report  = $diagnostics->report( self::versions() );
	}

	/**
	 * @return array[]
	 */
	public function get_events() {
		return isset( $this->data->events ) ? (array) $this->data->events : array();
	}

	/**
	 * @return array
	 */
	public function get_summary() {
		return isset( $this->data->summary ) ? (array) $this->data->summary : array();
	}

	/**
	 * @return array
	 */
	public function get_report() {
		return isset( $this->data->report ) ? (array) $this->data->report : array();
	}

	/**
	 * Environment versions, so a pasted report says which stack produced it.
	 *
	 * @return array<string, string>
	 */
	private static function versions() {
		$versions = array(
			'php'       => PHP_VERSION,
			'wordpress' => function_exists( 'get_bloginfo' ) ? get_bloginfo( 'version' ) : '',
		);

		if ( defined( 'XFacets_VERSION' ) ) {
			$versions['xfacets'] = XFacets_VERSION;
		}

		if ( defined( 'WC_VERSION' ) ) {
			$versions['woocommerce'] = WC_VERSION;
		}

		if ( defined( 'QM_VERSION' ) ) {
			$versions['query_monitor'] = QM_VERSION;
		}

		return $versions;
	}
}

/**
 * Renders the "XFacets Search" panel.
 *
 * Markup rules, both forced by Query Monitor 4 moving PHP panels into a shadow DOM:
 *
 * 1. No stylesheet of ours can reach this markup, so expand/collapse uses native
 *    `details`/`summary` rather than a class we would have to style from outside. That also
 *    makes it keyboard-accessible for free and independent of Query Monitor's own toggle
 *    helper, which 4.0.7 documents as "No longer used".
 * 2. The panel always emits markup. An empty string means Query Monitor never creates the
 *    `#qm-xfacets-container` element and the React panel shows "Panel not found: xfacets".
 *
 * @since 1.0.0
 * @extends \QM_Output_Html<QueryMonitorCollector>
 */
class QueryMonitorOutput extends \QM_Output_Html {

	/**
	 * @param QueryMonitorCollector $collector
	 */
	public function __construct( QueryMonitorCollector $collector ) {
		parent::__construct( $collector );

		add_filter( 'qm/output/menus', array( $this, 'admin_menu' ) );
	}

	/**
	 * @return string
	 */
	public function name(): string {
		return esc_html__( 'XFacets Search', 'xfacets' );
	}

	/**
	 * Add the panel to Query Monitor's menu, flagged when something went wrong.
	 *
	 * @param array $menu
	 *
	 * @return array
	 */
	public function admin_menu( array $menu ) {
		$summary = $this->collector->get_summary();
		$total   = (int) ( $summary['total'] ?? 0 );

		$args = array(
			'title' => esc_html(
				sprintf(
					/* translators: %d: number of XFacets search operations in this request. */
					_n( 'XFacets Search (%d)', 'XFacets Search (%d)', $total, 'xfacets' ),
					$total
				)
			),
		);

		// Only genuine failures colour the menu. A site deliberately running in WordPress
		// filter mode falls back on every request, and painting that red would teach everyone
		// to ignore the colour on the requests that actually matter.
		if ( ! empty( $summary['has_incident'] ) ) {
			$args['meta']['classname'] = 'qm-error';
		}

		$menu[ $this->collector->id() ] = $this->menu( $args );

		return $menu;
	}

	/**
	 * @return void
	 */
	public function output() {
		$events  = $this->collector->get_events();
		$summary = $this->collector->get_summary();

		echo '<div class="qm qm-non-tabular" id="' . esc_attr( $this->collector->id() ) . '">';

		echo '<h2>' . esc_html__( 'XFacets Search Diagnostics', 'xfacets' ) . '</h2>';
		echo '<p>' . esc_html__(
			'Elasticsearch product searches and the WordPress SQL fallback for this request. Generic HTTP calls and SQL queries stay in Query Monitor\'s own panels.',
			'xfacets'
		) . '</p>';
		echo '<p>' . esc_html__(
			'Full Query DSL inspection, Edit/Run/Reset and product diagnostics are in the XFacets Query Debugger on storefront listings.',
			'xfacets'
		) . '</p>';

		if ( ! $events ) {
			// Deliberately not an early return: see the class docblock.
			echo '<p><em>' . esc_html__( 'No XFacets search requests during this request.', 'xfacets' ) . '</em></p>';
			echo '</div>';

			return;
		}

		$this->render_summary( $summary );
		$this->render_events( $events );
		$this->render_report_button();

		echo '</div>';
	}

	/**
	 * @param array $summary
	 *
	 * @return void
	 */
	protected function render_summary( array $summary ) {
		$engine = ( (int) ( $summary['elasticsearch'] ?? 0 ) > 0 )
			? __( 'Elasticsearch', 'xfacets' )
			: __( 'WordPress', 'xfacets' );

		$rows = array(
			__( 'Search engine', 'xfacets' )       => $engine,
			__( 'Requests', 'xfacets' )            => sprintf(
				/* translators: 1: Elasticsearch request count, 2: WordPress fallback count. */
				__( '%1$d Elasticsearch · %2$d WordPress fallback', 'xfacets' ),
				(int) ( $summary['elasticsearch'] ?? 0 ),
				(int) ( $summary['wordpress_fallback'] ?? 0 )
			),
			__( 'Total blocking time', 'xfacets' ) => self::ms( $summary['total_duration_ms'] ?? 0 ),
		);

		if ( (int) ( $summary['elasticsearch'] ?? 0 ) > 0 ) {
			$rows[ __( 'Elasticsearch processing', 'xfacets' ) ]   = self::ms( $summary['elasticsearch_took_ms'] ?? 0 );
			$rows[ __( 'Approx. transport overhead', 'xfacets' ) ] = self::ms( $summary['transport_overhead_ms'] ?? 0 );
		}

		echo '<table><tbody>';

		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}

		echo '</tbody></table>';

		if ( (int) ( $summary['elasticsearch'] ?? 0 ) > 0 ) {
			echo '<p><small>' . esc_html__(
				'Transport overhead is blocking time minus Elasticsearch\'s own "took". It covers serialization, DNS, TLS, proxying, transfer and WordPress processing — it is not network latency on its own.',
				'xfacets'
			) . '</small></p>';
		}

		if ( ! empty( $summary['dropped'] ) ) {
			echo '<p><strong>' . esc_html(
				sprintf(
					/* translators: %d: number of diagnostic events dropped. */
					__( '%d earlier event(s) dropped: this request exceeded the diagnostics buffer.', 'xfacets' ),
					(int) $summary['dropped']
				)
			) . '</strong></p>';
		}
	}

	/**
	 * @param array[] $events
	 *
	 * @return void
	 */
	protected function render_events( array $events ) {
		echo '<ol>';

		foreach ( $events as $event ) {
			echo '<li>';
			$this->render_event( $event );
			echo '</li>';
		}

		echo '</ol>';
	}

	/**
	 * @param array $event
	 *
	 * @return void
	 */
	protected function render_event( array $event ) {
		$engine = XFacets_Search_Diagnostic_Event::ENGINE_ELASTICSEARCH === ( $event['engine'] ?? '' )
			? __( 'Elasticsearch', 'xfacets' )
			: __( 'WordPress fallback', 'xfacets' );

		$headline = sprintf(
			/* translators: 1: engine name, 2: status, 3: duration. */
			__( '%1$s — %2$s — %3$s', 'xfacets' ),
			$engine,
			strtoupper( (string) ( $event['status'] ?? '' ) ),
			self::ms( $event['duration_ms'] ?? 0 )
		);

		echo '<details>';
		echo '<summary>' . esc_html( $headline ) . '</summary>';

		$facts = array();

		if ( ! empty( $event['endpoint'] ) ) {
			$facts[ __( 'Endpoint', 'xfacets' ) ] = $event['method'] . ' ' . $event['host'] . $event['endpoint'];
		}

		if ( ! empty( $event['http_status'] ) ) {
			$facts[ __( 'HTTP status', 'xfacets' ) ] = (string) $event['http_status'];
		}

		if ( null !== ( $event['elasticsearch_took_ms'] ?? null ) ) {
			$facts[ __( 'Elasticsearch took', 'xfacets' ) ] = self::ms( $event['elasticsearch_took_ms'] );
			$facts[ __( 'Transport overhead', 'xfacets' ) ] = self::ms( $event['transport_overhead_ms'] );
		}

		$facts[ __( 'Results', 'xfacets' ) ] = sprintf(
			'%s%d',
			'gte' === ( $event['hits_relation'] ?? 'eq' ) ? '≥ ' : '',
			(int) ( $event['hits_total'] ?? 0 )
		);

		if ( ! empty( $event['timed_out'] ) ) {
			$facts[ __( 'Timed out', 'xfacets' ) ] = __( 'yes — Elasticsearch returned a partial result', 'xfacets' );
		}

		if ( XFacets_Search_Diagnostic_Event::FALLBACK_NONE !== ( $event['fallback_reason'] ?? 'none' ) ) {
			$facts[ __( 'Fallback reason', 'xfacets' ) ] = self::fallback_label( $event['fallback_reason'] );
		}

		$facts[ __( 'Channel', 'xfacets' ) ]        = (string) ( $event['channel'] ?? '' );
		$facts[ __( 'Correlation id', 'xfacets' ) ] = (string) ( $event['id'] ?? '' );

		echo '<table><tbody>';
		foreach ( $facts as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';

		$this->render_map( __( 'Request', 'xfacets' ), $event['request_summary'] ?? array() );
		$this->render_map( __( 'Response', 'xfacets' ), $event['response_summary'] ?? array() );

		if ( ! empty( $event['error'] ) ) {
			$this->render_map( __( 'Error', 'xfacets' ), $event['error'] );
		}

		// Only the WordPress fallback carries a statement: Query DSL inspection belongs to the
		// standalone Query Debugger, and a second copy here would drift from it.
		if ( XFacets_Search_Diagnostic_Event::ENGINE_WORDPRESS === ( $event['engine'] ?? '' ) && ! empty( $event['request_body']['sql'] ) ) {
			echo '<details><summary>' . esc_html__( 'Fallback SQL', 'xfacets' ) . '</summary>';

			if ( ! empty( $event['truncated'] ) ) {
				echo '<p><em>' . esc_html__( 'Truncated: the statement exceeded the diagnostics size limit.', 'xfacets' ) . '</em></p>';
			}

			echo '<pre style="white-space:pre-wrap;word-break:break-word;">'
				. esc_html( (string) $event['request_body']['sql'] )
				. '</pre></details>';
		}

		echo '</details>';
	}

	/**
	 * @param string $title
	 * @param array  $map
	 *
	 * @return void
	 */
	protected function render_map( $title, array $map ) {
		if ( ! $map ) {
			return;
		}

		echo '<h4>' . esc_html( $title ) . '</h4><table><tbody>';

		foreach ( $map as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = (string) wp_json_encode( $value );
			} elseif ( is_bool( $value ) ) {
				$value = $value ? 'true' : 'false';
			}

			echo '<tr><th scope="row">' . esc_html( (string) $key ) . '</th><td>'
				. esc_html( (string) $value ) . '</td></tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * The copy button and the payload it copies.
	 *
	 * The report travels as an inert `application/json` script tag rather than a JS string
	 * literal, and the handler is attached to the panel container itself. Query Monitor 4
	 * relocates that container node into its shadow DOM with `appendChild`, which moves the
	 * element rather than re-serializing it, so a listener bound here survives the move.
	 *
	 * @return void
	 */
	protected function render_report_button() {
		$report = $this->collector->get_report();
		$json   = (string) wp_json_encode(
			$report,
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);

		$container_id = 'qm-' . $this->collector->id . '-container';

		echo '<p><button type="button" class="xfacets-copy-report">'
			. esc_html__( 'Copy sanitized report', 'xfacets' )
			. '</button> <span class="xfacets-copy-result" role="status"></span></p>';

		echo '<p><small>' . esc_html__(
			'The report excludes credentials, headers, cookies, nonces, raw responses and the query body, and replaces search terms, facet values and internal hostnames.',
			'xfacets'
		) . '</small></p>';

		echo '<script type="application/json" id="xfacets-qm-report">' . $json . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode() with JSON_HEX_* flags.

		printf(
			'<script>%s</script>',
			sprintf(
				'(function(){var c=document.getElementById(%s);if(!c||c.dataset.xfacetsBound)return;'
				. 'c.dataset.xfacetsBound="1";c.addEventListener("click",function(e){'
				. 'var b=e.target.closest(".xfacets-copy-report");if(!b)return;'
				. 'var d=c.querySelector("#xfacets-qm-report"),o=c.querySelector(".xfacets-copy-result");'
				. 'if(!d)return;var t=d.textContent;'
				. 'var done=function(ok){if(o)o.textContent=ok?%s:%s;};'
				. 'if(navigator.clipboard&&navigator.clipboard.writeText){'
				. 'navigator.clipboard.writeText(t).then(function(){done(true);},function(){done(false);});'
				. '}else{done(false);}});})();',
				wp_json_encode( $container_id ),
				wp_json_encode( __( 'Copied.', 'xfacets' ) ),
				wp_json_encode( __( 'Copy failed — select the report manually.', 'xfacets' ) )
			)
		);
	}

	/**
	 * Human-readable fallback reason.
	 *
	 * @param string $reason
	 *
	 * @return string
	 */
	public static function fallback_label( $reason ) {
		$labels = array(
			XFacets_Search_Diagnostic_Event::FALLBACK_FILTER_MODE     => __( 'Filter mode is set to WordPress — deliberate, not a failure.', 'xfacets' ),
			XFacets_Search_Diagnostic_Event::FALLBACK_FORCE_WP        => __( 'The request explicitly asked for the WordPress engine.', 'xfacets' ),
			XFacets_Search_Diagnostic_Event::FALLBACK_TRANSPORT_ERROR => __( 'Elasticsearch was unreachable (DNS, connection, TLS or timeout).', 'xfacets' ),
			XFacets_Search_Diagnostic_Event::FALLBACK_HTTP_ERROR      => __( 'Elasticsearch or a proxy answered with a non-2xx status.', 'xfacets' ),
			XFacets_Search_Diagnostic_Event::FALLBACK_PAYLOAD_ERROR   => __( 'Elasticsearch answered 2xx with a body that is not a search result.', 'xfacets' ),
			XFacets_Search_Diagnostic_Event::FALLBACK_QUERY_BUDGET    => __( 'The query exceeds the managed search limits, so WordPress served it — deliberate, not a failure.', 'xfacets' ),
		);

		return $labels[ $reason ] ?? (string) $reason;
	}

	/**
	 * @param mixed $value
	 *
	 * @return string
	 */
	private static function ms( $value ) {
		$value = (float) $value;

		return ( $value < 100 ? number_format_i18n( $value, 2 ) : number_format_i18n( $value, 1 ) ) . ' ms';
	}
}

/**
 * Emits a compact `X-QM-xfacets-*` summary on AJAX and REST search responses.
 *
 * The HTML panel cannot show a facet interaction, because that response is JSON and never
 * renders a Query Monitor panel. These headers are how the same question gets answered from
 * the browser's Network tab — and they are all an IT department needs to tell "slow
 * Elasticsearch" from "silently falling back to SQL".
 *
 * Query Monitor only runs this outputter for a user who passes its own authorization check,
 * and the values below carry no hostname, query body, search term or raw error.
 *
 * @since 1.0.0
 * @extends \QM_Output_Headers<QueryMonitorCollector>
 */
class QueryMonitorHeadersOutput extends \QM_Output_Headers {

	/**
	 * @return array<string, scalar>
	 */
	public function get_output() {
		return XFacets_Search_Diagnostics::instance()->headers_summary();
	}
}

/**
 * Registers the XFacets panel and headers with Query Monitor, when it is active.
 *
 * Every registration is guarded: a Query Monitor version whose API differs must degrade to "no
 * diagnostics", never to a fatal error on a storefront.
 *
 * @since 1.0.0
 */
class XFacets_Debug_Controller {

	/**
	 * @return void
	 */
	public static function init() {
		if ( ! class_exists( '\QM_Collectors' ) ) {
			return;
		}

		\QM_Collectors::add( new QueryMonitorCollector() );

		add_filter( 'qm/outputter/html', array( __CLASS__, 'register_qm_output' ), 10, 2 );
		add_filter( 'qm/outputter/headers', array( __CLASS__, 'register_qm_headers' ), 10, 2 );
	}

	/**
	 * @param \QM_Output[]   $output
	 * @param \QM_Collectors $collectors
	 *
	 * @return \QM_Output[]
	 */
	public static function register_qm_output( $output, \QM_Collectors $collectors ) {
		$collector = \QM_Collectors::get( 'xfacets' );

		if ( $collector instanceof QueryMonitorCollector && class_exists( '\QM_Output_Html' ) ) {
			$output['xfacets'] = new QueryMonitorOutput( $collector );
		}

		return $output;
	}

	/**
	 * @param \QM_Output[]   $output
	 * @param \QM_Collectors $collectors
	 *
	 * @return \QM_Output[]
	 */
	public static function register_qm_headers( $output, \QM_Collectors $collectors ) {
		$collector = \QM_Collectors::get( 'xfacets' );

		if ( $collector instanceof QueryMonitorCollector && class_exists( '\QM_Output_Headers' ) ) {
			$output['xfacets'] = new QueryMonitorHeadersOutput( $collector );
		}

		return $output;
	}
}

XFacets_Debug_Controller::init();
