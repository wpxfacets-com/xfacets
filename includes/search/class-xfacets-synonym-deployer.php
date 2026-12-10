<?php
/**
 * Pushes the stored synonym set to Elasticsearch.
 *
 * @package XFacets/Search
 */

use XFacets\Datastores\XFacets_Synonym_Datastore;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the active synonym rules to the Elasticsearch Synonyms API.
 *
 * Deploy is a separate step from save on purpose. Saving writes to WordPress; deploying talks
 * to Elasticsearch. Coupling them would make a 500-row CSV import fire 500 pushes, and would
 * leave the admin unable to fix a broken rule set while the server is unreachable.
 */
class XFacets_Synonym_Deployer {
	const MIN_GATEWAY_ES_VERSION = '8.10.0';

	/** @var XFacets_Synonym_Datastore */
	private $store;

	/** @param XFacets_Synonym_Datastore|null $store Injectable datastore. */
	public function __construct( $store = null ) {
		$this->store = $store ?: new XFacets_Synonym_Datastore();
	}

	/**
	 * Push the current active rule set and record the outcome.
	 *
	 * The revision is captured before the request so a save that lands mid-flight is not
	 * wrongly marked as deployed — the next deploy picks it up.
	 *
	 * @return array|WP_Error Deploy state on success, error on failure.
	 */
	public function deploy() {
		$state = $this->store->get_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$revision  = $state['revision'];
		$set       = $this->store->to_synonyms_set();
		$rules     = array_map(
			static function ( $entry ) {
				return array(
					'id'         => $entry['id'],
					'expression' => $entry['synonyms'],
				);
			},
			$set['synonyms_set'] ?? array()
		);
		$app       = function_exists( 'xfacets' ) ? xfacets() : null;
		$services  = is_object( $app ) ? get_object_vars( $app ) : array();
		$transport = $services['product_transport'] ?? null;
		$result    = is_object( $transport ) && method_exists( $transport, 'deploy_language_synonyms' )
			? $transport->deploy_language_synonyms( $this->store->language(), $revision, $rules )
			: new WP_Error( 'xfacets_gateway_transport_missing', __( 'The managed gateway transport is unavailable.', 'xfacets' ) );

		if ( is_wp_error( $result ) ) {
			$this->store->mark_deploy_failed( $result->get_error_message() );

			return $result;
		}

		$state = $this->store->mark_deployed( $revision );

		return is_wp_error( $state ) ? $state : $this->store->get_deploy_state( $state );
	}
}
