<?php
/**
 * Cached semantic projection of the managed gateway status.
 *
 * @package XFacets/SiteReaders
 */

defined( 'ABSPATH' ) || exit;

use XFacets\Indexables\XFacets_Index_Slot_Assignment;

/**
 * What the gateway says about this site's index — readiness, mapping compatibility, per-language
 * state and document counts — without the gateway URL, token, index names or error messages.
 *
 * One status request per minute per assignment at most: the projection, including a failure, is
 * kept in a transient bound to the assignment's slot and revision, so an agent polling in a loop
 * cannot turn into a stream of gateway requests.
 */
final class XFacets_Gateway_Status_Projection {

	const TRANSIENT = 'xfacets_mcp_status_v1';

	const TTL = 60;

	const MAX_LANGUAGES = 16;

	/**
	 * @param XFacets_Gateway_Client|null $client Gateway client; the plugin's own by default.
	 * @param callable|null               $clock  Returns the current Unix time.
	 * @param callable|null               $admit  Called only before a real gateway request;
	 *                                            returns true or a `WP_Error` refusal.
	 * @return array `{source, unavailable_reason?, retry_after_s?, observed_at, cache_age_s,
	 *               status?, mapping_compatible?, write_reconciliation_required?, products_state?,
	 *               document_count?, languages?, languages_truncated?}`.
	 */
	public static function get( ?XFacets_Gateway_Client $client = null, ?callable $clock = null, ?callable $admit = null ): array {
		$now        = null === $clock ? time() : (int) $clock();
		$assignment = XFacets_Index_Slot_Assignment::current();
		if ( null === $assignment ) {
			return array(
				'source'             => 'unavailable',
				'unavailable_reason' => 'missing_assignment',
				'observed_at'        => self::iso( $now ),
				'cache_age_s'        => 0,
			);
		}

		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached )
			&& ( $cached['slot'] ?? null ) === $assignment->slot()
			&& ( $cached['revision'] ?? null ) === $assignment->revision()
			&& is_int( $cached['at'] ?? null ) && $cached['at'] <= $now && $now - $cached['at'] < self::TTL
			&& is_array( $cached['projection'] ?? null )
		) {
			return array( 'cache_age_s' => $now - $cached['at'] ) + $cached['projection'];
		}

		if ( null !== $admit ) {
			$admitted = $admit();
			if ( is_wp_error( $admitted ) ) {
				return array(
					'source'             => 'unavailable',
					'unavailable_reason' => 'rate_limited',
					'retry_after_s'      => XFacets_MCP_Rate_Limiter::retry_after( $admitted ),
					'observed_at'        => self::iso( $now ),
					'cache_age_s'        => 0,
				);
			}
		}

		$client     = $client ?? xfacets()->gateway_client;
		$projection = self::project( $client->status(), $now );
		set_transient(
			self::TRANSIENT,
			array(
				'slot'       => $assignment->slot(),
				'revision'   => $assignment->revision(),
				'at'         => $now,
				'projection' => $projection,
			),
			self::TTL
		);

		return array( 'cache_age_s' => 0 ) + $projection;
	}

	/**
	 * Fixed reason code of a gateway client error.
	 */
	public static function reason( WP_Error $error ): string {
		$code = $error->get_error_code();
		foreach ( array(
			'_transport_failed'        => 'gateway_unreachable',
			'_request_failed'          => 'gateway_rejected',
			'_invalid_response'        => 'gateway_invalid_response',
			'_invalid_base_url'        => 'gateway_invalid_response',
			'_missing_assignment'      => 'missing_assignment',
			'_query_dsl_unavailable'   => 'query_dsl_unavailable',
			'_partition_sync_required' => 'partition_sync_required',
		) as $suffix => $reason ) {
			if ( str_ends_with( (string) $code, $suffix ) ) {
				return $reason;
			}
		}

		return 'gateway_error';
	}

	/** @param array|WP_Error $status Result of `XFacets_Gateway_Client::status()`. */
	private static function project( $status, int $now ): array {
		if ( is_wp_error( $status ) ) {
			return array(
				'source'             => 'unavailable',
				'unavailable_reason' => self::reason( $status ),
				'observed_at'        => self::iso( $now ),
			);
		}

		$products  = (array) ( $status['products'] ?? array() );
		$languages = array();
		foreach ( (array) ( $products['languages'] ?? array() ) as $row ) {
			if ( is_array( $row ) ) {
				$languages[] = array(
					'language'       => (string) ( $row['language'] ?? '' ),
					'state'          => (string) ( $row['state'] ?? '' ),
					'document_count' => isset( $row['document_count'] ) ? (int) $row['document_count'] : null,
				);
			}
		}

		return array(
			'source'                        => 'gateway',
			'observed_at'                   => self::iso( $now ),
			'status'                        => (string) ( $status['status'] ?? '' ),
			'mapping_compatible'            => true === ( $products['compatible'] ?? null ),
			'write_reconciliation_required' => true === ( $products['write_reconciliation_required'] ?? null ),
			'products_state'                => (string) ( $products['state'] ?? '' ),
			'document_count'                => (int) ( $products['document_count'] ?? 0 ),
			'languages'                     => array_slice( $languages, 0, self::MAX_LANGUAGES ),
			'languages_truncated'           => self::MAX_LANGUAGES < count( $languages ),
		);
	}

	private static function iso( int $time ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}
}
