<?php
/**
 * Local synonym state for the site MCP tools.
 *
 * @package XFacets/SiteReaders
 */

defined( 'ABSPATH' ) || exit;

use XFacets\Datastores\XFacets_Synonym_Datastore;

/**
 * Rule counts, revisions and the deploy state code per language, as this site recorded them.
 * Nothing is asked of Elasticsearch, so `verified_in_elasticsearch` is always false. Terms,
 * payload hashes and deploy error text are not returned.
 */
final class XFacets_Synonym_State_Reader {

	const MAX_LANGUAGES = 16;

	/**
	 * @param string|null $language Validated canonical language, or null for every language with
	 *                              stored rules.
	 */
	public static function read( ?string $language ): array {
		$languages = null === $language ? XFacets_Synonym_Datastore::get_languages() : array( $language );
		$rows      = array();
		foreach ( array_slice( $languages, 0, self::MAX_LANGUAGES ) as $code ) {
			try {
				$store = new XFacets_Synonym_Datastore( $code );
			} catch ( InvalidArgumentException $error ) {
				// Rules stored for a language the catalogue no longer has.
				continue;
			}
			$counts = $store->get_counts();
			$deploy = $store->get_deploy_state();
			$rows[] = array(
				'language'                  => $store->language(),
				'counts'                    => array(
					'all'      => (int) ( $counts['all'] ?? 0 ),
					'active'   => (int) ( $counts['active'] ?? 0 ),
					'pending'  => (int) ( $counts['pending'] ?? 0 ),
					'rejected' => (int) ( $counts['rejected'] ?? 0 ),
					'disabled' => (int) ( $counts['disabled'] ?? 0 ),
				),
				'revision'                  => (int) ( $deploy['revision'] ?? 0 ),
				'deployed_revision'         => (int) ( $deploy['deployed_revision'] ?? 0 ),
				'deployed_at'               => (string) ( $deploy['deployed_at'] ?? '' ),
				'deploy_state'              => self::state_code( $deploy ),
				'verified_in_elasticsearch' => false,
			);
		}

		return array(
			'languages' => $rows,
			'truncated' => self::MAX_LANGUAGES < count( $languages ),
		);
	}

	/** live, pending, failed or never. */
	private static function state_code( array $deploy ): string {
		if ( 'error' === ( $deploy['state'] ?? '' ) ) {
			return 'failed';
		}
		if ( 0 === (int) ( $deploy['revision'] ?? 0 ) && 0 === (int) ( $deploy['deployed_revision'] ?? 0 ) ) {
			return 'never';
		}

		return 'pending' === ( $deploy['state'] ?? '' ) ? 'pending' : 'live';
	}
}
