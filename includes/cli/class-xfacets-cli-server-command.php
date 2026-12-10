<?php
/**
 * WP-CLI diagnostics for the Elasticsearch connection.
 *
 * @package XFacets/CLI
 */

defined( 'ABSPATH' ) || exit;

/**
 * Inspect the Elasticsearch server this site is using.
 *
 * Strictly speaking this sits outside the "index/sync only" scope of the first CLI release. It
 * ships anyway because diagnosing a failed `wp xfacets index` without it means telling the customer
 * to open wp-admin, which is the exact situation the CLI driver exists to avoid.
 *
 * Output is not translated, for the same reasons as the index command.
 *
 * @since 1.0.0
 */
class XFacets_CLI_Server_Command {

	/**
	 * Show connection state, index name and document counts.
	 *
	 * ## OPTIONS
	 *
	 * [--force]
	 * : Re-probe the server instead of using the cached verdict.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp xfacets server status
	 *     $ wp xfacets server status --force --format=json
	 *
	 * @subcommand status
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function status( $args, $assoc_args ) {
		$status = xfacets()->product_transport->check_connection(
			WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false )
		);

		$connected = ! empty( $status['ok'] );
		$indexable = xfacets_factory_create_indexable( 'product' );

		// The physical Elasticsearch endpoint, Basic credentials, and index name are deliberately
		// absent. The customer installation knows only the managed semantic transport and assignment.
		$rows = array(
			array(
				'field' => 'connected',
				'value' => $connected ? 'yes' : 'no',
			),
			array(
				'field' => 'transport',
				'value' => xfacets()->product_transport->mode(),
			),
			array(
				'field' => 'host',
				'value' => '(managed gateway)',
			),
			array(
				'field' => 'credentials',
				'value' => '(managed entitlement)',
			),
			array(
				'field' => 'index',
				'value' => '(managed assigned slot)',
			),
			array(
				'field' => 'products_in_wordpress',
				'value' => (int) $indexable->get_items_count_total(),
			),
		);

		if ( ! $connected ) {
			$rows[] = array(
				'field' => 'error',
				'value' => (string) ( $status['message'] ?? 'unknown' ),
			);
			$rows[] = array(
				'field' => 'error_code',
				'value' => (string) ( $status['code'] ?? '' ),
			);
		} else {
			$indexed = $indexable->get_items_count_indexed();

			// `false` is "the count request failed", which is not the same as an empty index.
			// Saying "0" here would send someone re-indexing a perfectly healthy site.
			$rows[] = array(
				'field' => 'documents_in_index',
				'value' => false === $indexed ? 'unknown (count failed)' : (int) $indexed,
			);
		}

		$rows[] = array(
			'field' => 'plan_limit',
			'value' => $this->describe_limit( XFacets_Control_Plane_Client::get_stored_max_indexed_products() ),
		);

		WP_CLI\Utils\format_items(
			WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' ),
			$rows,
			array( 'field', 'value' )
		);

		if ( ! $connected ) {
			// Non-zero so this is usable as a health check in a deploy script.
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * Render the indexed-product entitlement.
	 *
	 * Reads the stored value rather than refreshing it: a diagnostic command should not hang on
	 * the subscriptions API when the thing being diagnosed is usually connectivity.
	 *
	 * @param int $limit Stored entitlement; zero or less means no cap.
	 *
	 * @return string
	 */
	private function describe_limit( $limit ) {
		return 0 < (int) $limit ? (string) (int) $limit : 'unlimited';
	}
}
