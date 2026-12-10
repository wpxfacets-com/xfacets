<?php
/**
 * Semantic Search Analytics adapter for the managed gateway.
 *
 * @package XFacets/Gateway
 */

defined( 'ABSPATH' ) || exit;

/** Sends only the normalized v1 delta; never an index name, ES path, DSL, mapping, or script. */
final class XFacets_Gateway_Search_Analytics_Adapter {

	private XFacets_Gateway_Client $client;

	public function __construct( ?XFacets_Gateway_Client $client = null ) {
		$this->client = $client ?: new XFacets_Gateway_Client();
	}

	/** @return array|WP_Error */
	public function setup() {
		return $this->client->setup_search_analytics();
	}

	/** @return array|WP_Error */
	public function report( array $filters ) {
		return $this->client->search_analytics_report( $filters );
	}

	/** @return array|WP_Error */
	public function cleanup( string $cutoff_day ) {
		return $this->client->cleanup_search_analytics( $cutoff_day );
	}

	/** @return array|WP_Error */
	public function delete( bool $recreate ) {
		return $this->client->delete_search_analytics( $recreate );
	}

	/** @return array|WP_Error */
	public function commit( XFacets_Search_Analytics_Delta $delta ) {
		return $this->client->commit_search_analytics( $delta->document_id(), $delta->document() );
	}
}
