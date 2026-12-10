<?php
/**
 * Stateless request/response contract validators for the managed gateway client.
 *
 * @package XFacets/Gateway
 */

defined( 'ABSPATH' ) || exit;

use XFacets\Indexables\XFacets_Index_Slot_Assignment;

/**
 * Validates gateway request payloads, response envelopes, status projections,
 * analytics filters/deltas, and approved HTTPS gateway base URLs.
 */
final class XFacets_Gateway_Payload_Validator {

	/**
	 * Validate and normalize a managed gateway HTTPS base URL.
	 *
	 * @param mixed $managed_url Candidate gateway URL.
	 * @return array{ok:true,url:string}|array{ok:false,message:string}
	 */
	public static function validate_base_url( $managed_url ): array {
		$url   = is_string( $managed_url ) ? rtrim( trim( $managed_url ), '/' ) : '';
		$parts = '' !== $url ? wp_parse_url( $url ) : false;
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] )
			|| ( isset( $parts['path'] ) && '' !== $parts['path'] && '/' !== $parts['path'] )
			|| 1 !== preg_match( '/^[A-Za-z0-9.-]+$/', $parts['host'] )
			|| isset( $parts['port'] )
		) {
			return array(
				'ok'      => false,
				'message' => 'The managed gateway base URL is invalid.',
			);
		}

		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		if ( 'https' !== $scheme || ! str_ends_with( $host, '.wpxfacets.com' ) ) {
			return array(
				'ok'      => false,
				'message' => 'The managed gateway base URL is not an approved HTTPS endpoint.',
			);
		}

		return array(
			'ok'  => true,
			'url' => $scheme . '://' . $host,
		);
	}

	/**
	 * Accept only the public semantic status projection for this catalogue.
	 * Keep private transport fields off the admin page.
	 *
	 * @param mixed                         $status     Decoded `semantic_search` status block.
	 * @param XFacets_Index_Slot_Assignment $assignment Current index slot assignment.
	 * @return array|null
	 */
	public static function semantic_status_projection( $status, XFacets_Index_Slot_Assignment $assignment ): ?array {
		if ( ! is_array( $status ) ) {
			return null;
		}
		$keys = array_keys( $status );
		sort( $keys, SORT_STRING );
		if ( array( 'available_to_enable', 'committed_manifest_revision', 'coverage_observation', 'enabled', 'languages', 'schema_version', 'state' ) !== $keys
			|| 1 !== $status['schema_version'] || null !== $status['available_to_enable']
			|| $assignment->committed_manifest_revision() !== $status['committed_manifest_revision']
			|| 'advisory' !== $status['coverage_observation']
			|| ! in_array( $status['state'], array( 'unavailable', 'blocked', 'empty', 'preparing', 'catalogue_ready' ), true )
			|| ( in_array( $status['state'], array( 'unavailable', 'blocked' ), true ) ? null !== $status['enabled'] : true !== $status['enabled'] )
			|| ! is_array( $status['languages'] ) || ! array_is_list( $status['languages'] ) || count( $status['languages'] ) > 100 ) {
			return null;
		}
		$languages = array();
		$progress  = array();
		$complete  = 0;
		$pending   = 0;
		foreach ( $status['languages'] as $row ) {
			if ( ! is_array( $row ) || ! self::valid_language( $row['language'] ?? null )
				|| ! is_int( $row['eligible_products'] ?? null ) || $row['eligible_products'] < 0
				|| ! in_array( $row['coverage'] ?? null, array( 'not_checked', 'empty', 'not_proven', 'complete' ), true )
				|| isset( $languages[ $row['language'] ] ) ) {
				return null;
			}
			$row_keys = array_keys( $row );
			sort( $row_keys, SORT_STRING );
			$has_progress = array( 'coverage', 'covered_products', 'eligible_products', 'language', 'total_products' ) === $row_keys;
			if ( ! $has_progress && array( 'coverage', 'eligible_products', 'language' ) !== $row_keys ) {
				return null;
			}
			if ( $has_progress ) {
				if ( ! is_int( $row['covered_products'] ) || ! is_int( $row['total_products'] )
					|| $row['covered_products'] < 0 || $row['total_products'] < 0
					|| $row['covered_products'] > $row['total_products'] ) {
					return null;
				}
				$progress[ $row['language'] ] = array(
					'covered' => $row['covered_products'],
					'total'   => $row['total_products'],
				);
			}
			$observed = true === $status['enabled'];
			if ( ( $observed && ( 0 === $row['eligible_products'] ? 'empty' !== $row['coverage'] : ! in_array( $row['coverage'], array( 'not_proven', 'complete' ), true ) ) )
				|| ( ! $observed && 'not_checked' !== $row['coverage'] ) ) {
				return null;
			}
			$complete                     += (int) ( 'complete' === $row['coverage'] );
			$pending                      += (int) ( 'not_proven' === $row['coverage'] );
			$languages[ $row['language'] ] = $row['coverage'];
		}
		if ( true === $status['enabled'] && $status['state'] !== ( $pending > 0 ? 'preparing' : ( $complete > 0 ? 'catalogue_ready' : 'empty' ) ) ) {
			return null;
		}
		$result = array(
			'state'     => $status['state'],
			'languages' => $languages,
		);
		if ( ! empty( $progress ) ) {
			$result['progress'] = $progress;
		}
		return $result;
	}

	/** Validate one language entry configuration in `/api/v1/sync/start`. */
	public static function valid_sync_configuration( array $configuration ): bool {
		if ( array( 'analyzer', 'metadata', 'synonym_rules' ) !== array_keys( $configuration )
			|| ! is_array( $configuration['analyzer'] ?? null )
			|| array( 'locale', 'profile', 'resolution' ) !== array_keys( $configuration['analyzer'] )
			|| ! self::valid_sync_metadata( $configuration['metadata'] ?? null )
			|| ! is_array( $configuration['synonym_rules'] ?? null )
			|| ! array_is_list( $configuration['synonym_rules'] )
			|| 10000 < count( $configuration['synonym_rules'] )
		) {
			return false;
		}

		$analyzer = $configuration['analyzer'];
		if ( ! is_string( $analyzer['profile'] ?? null )
			|| ! in_array( $analyzer['profile'], array( 'de', 'en', 'neutral', 'ro' ), true )
			|| ! is_string( $analyzer['locale'] ?? null )
			|| 1 !== preg_match( '/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,12}){0,2}$/', $analyzer['locale'] )
			|| ! is_string( $analyzer['resolution'] ?? null )
			|| ! in_array( $analyzer['resolution'], array( 'derived', 'filtered', 'multilingual_forced_neutral' ), true )
		) {
			return false;
		}

		$seen = array();
		foreach ( $configuration['synonym_rules'] as $rule ) {
			if ( ! is_array( $rule ) || array( 'id', 'expression' ) !== array_keys( $rule )
				|| ! is_string( $rule['id'] ?? null ) || 128 < strlen( $rule['id'] )
				|| 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $rule['id'] )
				|| isset( $seen[ $rule['id'] ] )
				|| ! is_string( $rule['expression'] ?? null ) || '' === trim( $rule['expression'] )
				|| 4096 < strlen( $rule['expression'] )
				|| 1 === preg_match( '/[\x00-\x1F\x7F]/u', $rule['expression'] )
			) {
				return false;
			}
			$seen[ $rule['id'] ] = true;
		}

		return true;
	}

	/** Validate synonym rules sent to `/api/v1/synonyms/deploy`. */
	public static function valid_synonym_rules( array $rules ): bool {
		if ( ! array_is_list( $rules ) || 10000 < count( $rules ) ) {
			return false;
		}
		$seen = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || ! self::has_exact_keys( $rule, array( 'id', 'expression' ) )
				|| ! is_string( $rule['id'] ?? null ) || '' === $rule['id'] || 128 < strlen( $rule['id'] )
				|| 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $rule['id'] ) || isset( $seen[ $rule['id'] ] )
				|| ! is_string( $rule['expression'] ?? null ) || '' === trim( $rule['expression'] ) || 4096 < strlen( $rule['expression'] )
				|| 1 === preg_match( '/[\x00-\x1F\x7F]/u', $rule['expression'] )
			) {
				return false;
			}
			$seen[ $rule['id'] ] = true;
		}

		return true;
	}

	/** @param mixed $language Candidate canonical language code. */
	public static function valid_language( $language ): bool {
		return is_string( $language ) && 1 === preg_match( '/^[a-z]{2,3}(?:-[a-z0-9]{2,8}){0,2}$/', $language );
	}

	/** @param mixed $session_id Candidate sync session ID. */
	public static function valid_session_id( $session_id ): bool {
		return is_string( $session_id ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $session_id );
	}

	/** Validate common base fields of a language-sync gateway response. */
	public static function valid_language_sync_base( array $response, XFacets_Index_Slot_Assignment $assignment, string $state ): bool {
		return XFacets_Gateway_Client::API_VERSION === ( $response['api_version'] ?? null )
			&& XFacets_Gateway_Client::LANGUAGE_SYNC_CONTRACT_VERSION === ( $response['sync_contract_version'] ?? null )
			&& $assignment->slot() === ( $response['slot'] ?? null )
			&& $state === ( $response['state'] ?? null );
	}

	/** @param mixed $metadata Language sync metadata block. */
	public static function valid_sync_metadata( $metadata ): bool {
		if ( ! is_array( $metadata ) || array(
			'metadata_schema_version',
			'plugin_version',
			'facet_revision',
			'facet_published_at',
			'facet_definitions',
			'synonym_revision',
			'synonym_published_at',
			'synonym_rule_count',
		) !== array_keys( $metadata )
			|| 1 !== ( $metadata['metadata_schema_version'] ?? null )
			|| ! is_string( $metadata['plugin_version'] ?? null )
			|| 32 < strlen( $metadata['plugin_version'] )
			|| 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._+-]*$/', $metadata['plugin_version'] )
			|| ! is_string( $metadata['facet_revision'] ?? null )
			|| 1 !== preg_match( '/^[a-f0-9]{64}$/', $metadata['facet_revision'] )
			|| ! self::valid_sync_timestamp( $metadata['facet_published_at'] ?? null )
			|| ! is_array( $metadata['facet_definitions'] ?? null )
			|| ! array_is_list( $metadata['facet_definitions'] )
			|| 128 < count( $metadata['facet_definitions'] )
			|| ! is_string( $metadata['synonym_revision'] ?? null )
			|| 1 !== preg_match( '/^(?:0|[1-9][0-9]{0,18})$/', $metadata['synonym_revision'] )
			|| ! self::valid_sync_timestamp( $metadata['synonym_published_at'] ?? null )
			|| ! is_int( $metadata['synonym_rule_count'] ?? null )
			|| 0 > $metadata['synonym_rule_count']
			|| 10000 < $metadata['synonym_rule_count']
		) {
			return false;
		}

		foreach ( $metadata['facet_definitions'] as $definition ) {
			if ( ! is_array( $definition )
				|| array( 'source_type', 'source_key', 'facet_type', 'label' ) !== array_keys( $definition )
				|| ! in_array( $definition['source_type'] ?? null, array( 'taxonomy', 'product_attribute', 'meta_field', 'product_specification', 'woocommerce' ), true )
				|| ! is_string( $definition['source_key'] ?? null )
				|| 1 !== preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $definition['source_key'] )
				|| ! in_array( $definition['facet_type'] ?? null, array( 'refinement_list', 'range' ), true )
				|| ! is_string( $definition['label'] ?? null )
				|| 1 !== preg_match( '//u', $definition['label'] )
				|| '' === trim( $definition['label'] )
				|| 100 < self::utf8_character_length( $definition['label'] )
				|| 1 === preg_match( '/[\x00-\x1F\x7F]/u', $definition['label'] )
			) {
				return false;
			}
		}

		$encoded = wp_json_encode( $metadata['facet_definitions'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $encoded ) && hash_equals( hash( 'sha256', $encoded ), $metadata['facet_revision'] );
	}

	/** Validate a batch of `{id, document}` rows for indexing. */
	public static function valid_documents( array $documents ): bool {
		if ( ! array_is_list( $documents ) || empty( $documents ) || 50 < count( $documents ) ) {
			return false;
		}
		$seen = array();
		foreach ( $documents as $item ) {
			if ( ! is_array( $item ) || array( 'id', 'document' ) !== array_keys( $item )
				|| ! is_int( $item['id'] ?? null ) || 1 > $item['id'] || isset( $seen[ $item['id'] ] )
				|| ! is_array( $item['document'] ?? null ) || array_is_list( $item['document'] )
			) {
				return false;
			}
			foreach ( array( 'ID', 'post_id', 'post_parent' ) as $identity ) {
				if ( ! isset( $item['document'][ $identity ] ) || ! is_int( $item['document'][ $identity ] ) || $item['id'] !== $item['document'][ $identity ] ) {
					return false;
				}
			}
			$seen[ $item['id'] ] = true;
		}

		return true;
	}

	/** Validate the `/api/v1/index` response shape. */
	public static function valid_index_response( array $response, array $documents, XFacets_Index_Slot_Assignment $assignment, $language ): bool {
		$keys   = array( 'api_version', 'errors', 'items', 'mapping_version', 'product_limit', 'slot', 'used_total', 'language' );
		$actual = array_keys( $response );
		sort( $keys );
		sort( $actual );
		if ( $keys !== $actual
			|| XFacets_Gateway_Client::API_VERSION !== ( $response['api_version'] ?? null )
			|| XFacets_Gateway_Client::MAPPING_VERSION !== ( $response['mapping_version'] ?? null )
			|| $assignment->slot() !== ( $response['slot'] ?? null )
			|| $language !== ( $response['language'] ?? null )
			|| ! is_bool( $response['errors'] ?? null )
			|| ! is_int( $response['product_limit'] ?? null ) || 0 > $response['product_limit']
			|| ( null !== $response['used_total'] && ( ! is_int( $response['used_total'] ) || 0 > $response['used_total'] ) )
			|| ( 0 === $response['product_limit'] ) !== ( null === $response['used_total'] )
			|| ! is_array( $response['items'] ?? null ) || ! array_is_list( $response['items'] )
			|| count( $documents ) !== count( $response['items'] )
		) {
			return false;
		}

		$has_errors = false;
		foreach ( $response['items'] as $offset => $item ) {
			$expected_id = $documents[ $offset ]['id'];
			if ( ! is_array( $item ) || $expected_id !== ( $item['id'] ?? null ) || ! is_int( $item['status'] ?? null ) ) {
				return false;
			}
			if ( isset( $item['error'] ) ) {
				if ( array( 'error', 'id', 'status' ) !== array_keys( $item )
					|| ! is_array( $item['error'] )
					|| array( 'code', 'message' ) !== array_keys( $item['error'] )
					|| ! in_array( $item['error']['code'] ?? null, array( 'document_rejected', 'index_unavailable', 'product_limit_reached' ), true )
					|| 'The product document could not be indexed.' !== ( $item['error']['message'] ?? null )
					|| 400 > $item['status'] || 599 < $item['status']
				) {
					return false;
				}
				$has_errors = true;
				continue;
			}
			if ( array( 'id', 'result', 'status' ) !== array_keys( $item )
				|| ! in_array( $item['result'] ?? null, array( 'created', 'updated' ), true )
				|| ! in_array( $item['status'], array( 200, 201 ), true )
				|| ( 'created' === $item['result'] && 201 !== $item['status'] )
				|| ( 'updated' === $item['result'] && 200 !== $item['status'] )
			) {
				return false;
			}
		}

		return $has_errors === $response['errors'];
	}

	/** Validate a batch of root-product IDs for deletion. */
	public static function valid_delete_ids( array $ids ): bool {
		if ( ! array_is_list( $ids ) || empty( $ids ) || 50 < count( $ids ) ) {
			return false;
		}
		$seen = array();
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || 1 > $id || isset( $seen[ $id ] ) ) {
				return false;
			}
			$seen[ $id ] = true;
		}

		return true;
	}

	/** Validate the `/api/v1/delete` response shape. */
	public static function valid_delete_response( array $response, array $ids, XFacets_Index_Slot_Assignment $assignment, $language ): bool {
		$keys = array( 'api_version', 'errors', 'items', 'mapping_version', 'slot', 'language' );
		if ( ! self::has_exact_keys( $response, $keys )
			|| XFacets_Gateway_Client::API_VERSION !== ( $response['api_version'] ?? null )
			|| XFacets_Gateway_Client::MAPPING_VERSION !== ( $response['mapping_version'] ?? null )
			|| $assignment->slot() !== ( $response['slot'] ?? null )
			|| $language !== ( $response['language'] ?? null )
			|| ! is_bool( $response['errors'] ?? null )
			|| ! is_array( $response['items'] ?? null ) || ! array_is_list( $response['items'] )
			|| count( $ids ) !== count( $response['items'] )
		) {
			return false;
		}

		$has_errors = false;
		foreach ( $response['items'] as $offset => $item ) {
			if ( ! is_array( $item ) || $ids[ $offset ] !== ( $item['id'] ?? null ) || ! is_int( $item['status'] ?? null ) ) {
				return false;
			}
			if ( isset( $item['error'] ) ) {
				if ( ! self::has_exact_keys( $item, array( 'error', 'id', 'status' ) )
					|| ! is_array( $item['error'] )
					|| ! self::has_exact_keys( $item['error'], array( 'code', 'message' ) )
					|| ! in_array( $item['error']['code'] ?? null, array( 'delete_rejected', 'index_unavailable' ), true )
					|| 'The product document could not be deleted.' !== ( $item['error']['message'] ?? null )
					|| 400 > $item['status'] || 599 < $item['status']
				) {
					return false;
				}
				$has_errors = true;
				continue;
			}
			if ( ! self::has_exact_keys( $item, array( 'id', 'result', 'status' ) )
				|| ! in_array( $item['result'] ?? null, array( 'deleted', 'not_found' ), true )
				|| ( 'deleted' === $item['result'] && 200 !== $item['status'] )
				|| ( 'not_found' === $item['result'] && 404 !== $item['status'] )
			) {
				return false;
			}
		}

		return $has_errors === $response['errors'];
	}

	/** Validate a Query DSL product search request body. */
	public static function valid_search_request( array $request ): bool {
		$allowed = array( '_source', 'aggs', 'aggregations', 'from', 'min_score', 'post_filter', 'query', 'size', 'sort', 'track_scores', 'track_total_hits' );
		if ( array_diff( array_keys( $request ), $allowed ) || ( isset( $request['aggs'] ) && isset( $request['aggregations'] ) ) ) {
			return false;
		}
		$from = $request['from'] ?? 0;
		$size = $request['size'] ?? 10;
		if ( ! is_int( $from ) || 0 > $from || ! is_int( $size ) || 0 > $size || 10000 < $size || 10000 < $from + $size ) {
			return false;
		}
		$encoded = wp_json_encode( $request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return is_string( $encoded )
			&& XFacets_Gateway_Client::MAX_QUERY_REQUEST_BYTES >= strlen( $encoded )
			&& self::valid_query_dsl_value( $request, 0 );
	}

	/**
	 * Validate a nested Query DSL request or response value recursively.
	 *
	 * @param mixed $value         Value to inspect.
	 * @param int   $depth         Current recursion depth.
	 * @param bool  $forbid_values Refuse the string values `_index`, `_id` and `_routing`, as the
	 *                             gateway does in a request. A response keeps them: there they
	 *                             can only be data, for example a term slug in a bucket `key`.
	 */
	public static function valid_query_dsl_value( $value, int $depth, bool $forbid_values = true ): bool {
		if ( 32 < $depth ) {
			return false;
		}
		if ( is_string( $value ) ) {
			return 65536 >= strlen( $value ) && ( ! $forbid_values || ! in_array( $value, array( '_index', '_id', '_routing' ), true ) );
		}
		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
			return true;
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		$forbidden = array( '_index', '_id', '_routing', 'collapse', 'docvalue_fields', 'explain', 'highlight', 'index', 'indices', 'indices_boost', 'knn', 'pit', 'profile', 'rank', 'rescore', 'runtime_mappings', 'script', 'script_fields', 'search_after', 'seq_no_primary_term', 'stats', 'stored_fields', 'version' );
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && in_array( strtolower( $key ), $forbidden, true ) ) {
				return false;
			}
			if ( ! self::valid_query_dsl_value( $item, $depth + 1, $forbid_values ) ) {
				return false;
			}
		}

		return true;
	}

	/** Validate a `/api/v1/search/suggest` request payload. */
	public static function valid_suggestion_request( array $request ): bool {
		if ( ! self::has_exact_keys( $request, array( 'query', 'fields', 'limits', 'catalog' ) )
			|| ( null !== ( $request['query'] ?? null ) && ! is_string( $request['query'] ) )
			|| ! is_array( $request['fields'] ?? null ) || ! array_is_list( $request['fields'] )
			|| 1 > count( $request['fields'] ) || 20 < count( $request['fields'] )
			|| ! is_array( $request['limits'] ?? null ) || array_is_list( $request['limits'] )
			|| ! self::has_exact_keys( $request['limits'], array( 'products', 'completions', 'featured' ) )
			|| ! is_int( $request['limits']['products'] ?? null ) || 1 > $request['limits']['products'] || 10 < $request['limits']['products']
			|| ! is_int( $request['limits']['completions'] ?? null ) || 1 > $request['limits']['completions'] || 12 < $request['limits']['completions']
			|| ! is_int( $request['limits']['featured'] ?? null ) || 0 > $request['limits']['featured'] || 8 < $request['limits']['featured']
			|| ! is_array( $request['catalog'] ?? null ) || array_is_list( $request['catalog'] )
			|| ! self::has_exact_keys( $request['catalog'], array( 'hide_out_of_stock' ) )
			|| ! is_bool( $request['catalog']['hide_out_of_stock'] ?? null )
		) {
			return false;
		}

		$query = $request['query'];
		if ( null !== $query && ( '' === trim( $query ) || 100 < self::string_length( trim( $query ) ) ) ) {
			return false;
		}
		$field_keys = array();
		$with_match = is_array( $request['fields'][0] ) && array_key_exists( 'match', $request['fields'][0] );
		foreach ( $request['fields'] as $field ) {
			if ( ! self::valid_search_field( $field, $with_match ) ) {
				return false;
			}
			$key = $field['source'] . ':' . $field['source_value'];
			if ( isset( $field_keys[ $key ] ) ) {
				return false;
			}
			$field_keys[ $key ] = true;
		}

		return true;
	}

	/** Validate a `/api/v1/search/suggest` response payload. */
	public static function valid_suggestion_response( array $response, array $request, XFacets_Index_Slot_Assignment $assignment, $language ): bool {
		$keys = array( 'api_version', 'catalog_total', 'completions', 'correction_candidates', 'featured_products', 'mapping_version', 'products', 'query', 'slot', 'total', 'language' );
		if ( ! self::has_exact_keys( $response, $keys )
			|| XFacets_Gateway_Client::API_VERSION !== ( $response['api_version'] ?? null )
			|| XFacets_Gateway_Client::MAPPING_VERSION !== ( $response['mapping_version'] ?? null )
			|| $assignment->slot() !== ( $response['slot'] ?? null )
			|| $language !== ( $response['language'] ?? null )
			|| $request['query'] !== ( $response['query'] ?? null )
			|| ! is_int( $response['total'] ?? null ) || 0 > $response['total']
			|| ! is_int( $response['catalog_total'] ?? null ) || $response['total'] > $response['catalog_total']
			|| ! is_array( $response['products'] ?? null ) || ! array_is_list( $response['products'] )
			|| ! is_array( $response['featured_products'] ?? null ) || ! array_is_list( $response['featured_products'] )
			|| ! self::valid_suggestion_strings( $response['completions'] ?? null, $request['limits']['completions'] )
			|| ! self::valid_suggestion_strings( $response['correction_candidates'] ?? null, $request['limits']['completions'] )
		) {
			return false;
		}

		if ( null === $request['query'] ) {
			if ( 0 !== $response['total'] || ! empty( $response['products'] ) || ! empty( $response['completions'] ) || ! empty( $response['correction_candidates'] )
				|| count( $response['featured_products'] ) > $request['limits']['featured']
			) {
				return false;
			}
		} elseif ( ! empty( $response['featured_products'] ) || count( $response['products'] ) > $request['limits']['products'] ) {
			return false;
		}

		$seen_ids = array();
		foreach ( array_merge( $response['products'], $response['featured_products'] ) as $product ) {
			if ( ! self::valid_suggestion_product( $product ) || isset( $seen_ids[ $product['id'] ] ) ) {
				return false;
			}
			$seen_ids[ $product['id'] ] = true;
		}

		return count( $response['products'] ) <= $response['total'];
	}

	/** Validate Search Analytics report request filters. */
	public static function valid_analytics_report_filters( array $filters ): bool {
		if ( ! self::has_exact_keys( $filters, array( 'language', 'page', 'per_page', 'range_days', 'sort', 'view' ) )
			|| ! in_array( $filters['range_days'] ?? null, array( 7, 30, 90 ), true )
			|| ! in_array( $filters['view'] ?? null, array( 'zero', 'filtered-zero' ), true )
			|| ! is_string( $filters['language'] ?? null )
			|| ( 'all' !== $filters['language'] && 1 !== preg_match( '/^[A-Za-z0-9_]{1,20}$/', $filters['language'] ) )
			|| ! in_array( $filters['sort'] ?? null, array( 'searches_desc', 'recent_desc', 'query_asc' ), true )
			|| ! is_int( $filters['page'] ?? null ) || 1 > $filters['page'] || 100 < $filters['page']
			|| ! in_array( $filters['per_page'] ?? null, array( 10, 25, 50 ), true )
		) {
			return false;
		}

		return ( $filters['page'] - 1 ) * $filters['per_page'] < 1000;
	}

	/** Validate Search Analytics report response payload. */
	public static function valid_analytics_report_response( array $response, array $filters ): bool {
		if ( ! self::has_exact_keys( $response, array( 'api_version', 'filters', 'pagination', 'range', 'rows', 'schema_version', 'slot', 'summary' ) )
			|| XFacets_Gateway_Client::API_VERSION !== ( $response['api_version'] ?? null )
			|| 1 !== ( $response['schema_version'] ?? null )
			|| XFacets_Index_Slot_Assignment::MAIN_SLOT !== ( $response['slot'] ?? null )
			|| ! is_array( $response['range'] ?? null ) || array_is_list( $response['range'] )
			|| ! self::has_exact_keys( $response['range'], array( 'days', 'from', 'to' ) )
			|| $filters['range_days'] !== ( $response['range']['days'] ?? null )
			|| ! self::valid_iso_day( $response['range']['from'] ?? null )
			|| ! self::valid_iso_day( $response['range']['to'] ?? null )
			|| ! self::valid_day_range( $response['range']['from'], $response['range']['to'], $filters['range_days'] )
			|| ! is_array( $response['filters'] ?? null ) || array_is_list( $response['filters'] )
			|| ! self::has_exact_keys( $response['filters'], array( 'language', 'sort', 'view' ) )
			|| $filters['language'] !== ( $response['filters']['language'] ?? null )
			|| $filters['sort'] !== ( $response['filters']['sort'] ?? null )
			|| $filters['view'] !== ( $response['filters']['view'] ?? null )
			|| ! is_array( $response['summary'] ?? null ) || array_is_list( $response['summary'] )
			|| ! self::has_exact_keys( $response['summary'], array( 'distinct_zero_queries', 'filtered_zero_result_searches', 'searches', 'zero_result_rate_bps', 'zero_result_searches' ) )
			|| ! is_array( $response['rows'] ?? null ) || ! array_is_list( $response['rows'] )
			|| count( $response['rows'] ) > $filters['per_page']
			|| ! is_array( $response['pagination'] ?? null ) || array_is_list( $response['pagination'] )
			|| ! self::has_exact_keys( $response['pagination'], array( 'available_items', 'page', 'per_page', 'total_items', 'total_pages', 'truncated' ) )
		) {
			return false;
		}

		$summary = $response['summary'];
		foreach ( array( 'searches', 'zero_result_searches', 'filtered_zero_result_searches', 'distinct_zero_queries', 'zero_result_rate_bps' ) as $field ) {
			if ( ! is_int( $summary[ $field ] ?? null ) || 0 > $summary[ $field ] ) {
				return false;
			}
		}
		$expected_rate = 0 === $summary['searches']
			? 0
			: (int) round( $summary['zero_result_searches'] * 10000 / $summary['searches'] );
		if ( $summary['zero_result_searches'] > $summary['searches']
			|| $summary['filtered_zero_result_searches'] > $summary['searches']
			|| 10000 < $summary['zero_result_rate_bps']
			|| $expected_rate !== $summary['zero_result_rate_bps']
		) {
			return false;
		}

		$row_searches = 0;
		foreach ( $response['rows'] as $row ) {
			if ( ! is_array( $row ) || array_is_list( $row )
				|| ! self::has_exact_keys( $row, array( 'days_seen', 'language', 'last_seen', 'query', 'searches' ) )
				|| ! is_string( $row['query'] ?? null )
				|| 2 > self::string_length( $row['query'] ) || 100 < self::string_length( $row['query'] )
				|| ! is_string( $row['language'] ?? null ) || 1 !== preg_match( '/^[A-Za-z0-9_]{1,20}$/', $row['language'] )
				|| ( 'all' !== $filters['language'] && $filters['language'] !== $row['language'] )
				|| ! is_int( $row['searches'] ?? null ) || 1 > $row['searches']
				|| ! is_int( $row['days_seen'] ?? null ) || 1 > $row['days_seen'] || $filters['range_days'] < $row['days_seen']
				|| ! self::valid_iso_day( $row['last_seen'] ?? null )
				|| $row['last_seen'] < $response['range']['from'] || $row['last_seen'] > $response['range']['to']
			) {
				return false;
			}
			$row_searches += $row['searches'];
		}
		$view_total = 'zero' === $filters['view'] ? $summary['zero_result_searches'] : $summary['filtered_zero_result_searches'];
		if ( $row_searches > $view_total ) {
			return false;
		}

		$pagination = $response['pagination'];
		foreach ( array( 'page', 'per_page', 'total_items', 'available_items', 'total_pages' ) as $field ) {
			if ( ! is_int( $pagination[ $field ] ?? null ) || 0 > $pagination[ $field ] ) {
				return false;
			}
		}
		if ( $filters['page'] !== $pagination['page'] || $filters['per_page'] !== $pagination['per_page'] ) {
			return false;
		}
		$available = min( $pagination['total_items'], 1000 );
		$pages     = 0 === $available ? 0 : (int) ceil( $available / $pagination['per_page'] );

		return 1 <= $pagination['per_page']
			&& $available === $pagination['available_items']
			&& $pages === $pagination['total_pages']
			&& is_bool( $pagination['truncated'] )
			&& ( 1000 < $pagination['total_items'] ) === $pagination['truncated']
			&& count( $response['rows'] ) <= $pagination['available_items'];
	}

	/** @param mixed $value Candidate `YYYY-MM-DD` date string. */
	public static function valid_iso_day( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return false;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value );

		return false !== $date && $date->format( 'Y-m-d' ) === $value;
	}

	/** Validate a normalized Search Analytics v1 commit delta. */
	public static function valid_analytics_delta( string $document_id, array $delta ): bool {
		$fields = array(
			'day',
			'lang',
			'query_hash',
			'query_text',
			'query_norm',
			'search_count',
			'zero_result_count',
			'filtered_zero_result_count',
			'result_count_sum',
			'result_count_min',
			'result_count_max',
			'schema_version',
		);
		if ( ! self::has_exact_keys( $delta, $fields )
			|| ! is_string( $delta['day'] )
			|| ! is_string( $delta['lang'] )
			|| ! is_string( $delta['query_hash'] )
			|| ! is_string( $delta['query_text'] )
			|| ! is_string( $delta['query_norm'] )
			|| 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $delta['day'] )
			|| 1 !== preg_match( '/^[A-Za-z0-9_]{1,20}$/', $delta['lang'] )
			|| ! hash_equals( hash( 'sha256', $delta['query_norm'] ), $delta['query_hash'] )
			|| ! hash_equals( hash( 'sha256', $delta['day'] . "\n" . $delta['lang'] . "\n" . $delta['query_norm'] ), $document_id )
			|| self::string_length( $delta['query_text'] ) < 2
			|| self::string_length( $delta['query_text'] ) > 100
			|| self::string_length( $delta['query_norm'] ) < 2
			|| self::string_length( $delta['query_norm'] ) > 100
		) {
			return false;
		}
		foreach ( array( 'search_count', 'zero_result_count', 'filtered_zero_result_count', 'result_count_sum', 'result_count_min', 'result_count_max', 'schema_version' ) as $field ) {
			if ( ! is_int( $delta[ $field ] ) || 0 > $delta[ $field ] ) {
				return false;
			}
		}
		$zero_total = $delta['zero_result_count'] + $delta['filtered_zero_result_count'];

		return 1 === $delta['schema_version']
			&& 1 === $delta['search_count']
			&& $zero_total <= 1
			&& $delta['result_count_sum'] === $delta['result_count_min']
			&& $delta['result_count_sum'] === $delta['result_count_max']
			&& ( 0 === $delta['result_count_sum'] ? 1 === $zero_total : 0 === $zero_total );
	}

	/** Validate a `/api/v1/search` response envelope (v1 or submitted-search v2). */
	public static function valid_search_response( array $response, array $request, XFacets_Index_Slot_Assignment $assignment, $language, int $version = 1, ?string $expression = null, int $semantic_version = 1, ?XFacets_Submitted_Search_Adapter $submitted_search = null ): bool {
		$hybrid = false;
		if ( 2 === $version ) {
			if ( null === $expression || null === $submitted_search || 2 !== ( $response['query_contract_version'] ?? null ) || ! $submitted_search->valid_response( $response, $request, $expression, $semantic_version ) ) {
				return false;
			}
			$hybrid = 'hybrid' === $response['search']['mode'];
			unset( $response['search'] );
			$response['query_contract_version'] = 1;
		}
		$keys = array( 'api_version', 'mapping_version', 'query_contract_version', 'result', 'slot', 'language' );
		if ( ! self::has_exact_keys( $response, $keys )
			|| XFacets_Gateway_Client::API_VERSION !== ( $response['api_version'] ?? null )
			|| XFacets_Gateway_Client::QUERY_CONTRACT_VERSION !== ( $response['query_contract_version'] ?? null )
			|| XFacets_Gateway_Client::MAPPING_VERSION !== ( $response['mapping_version'] ?? null )
			|| $assignment->slot() !== ( $response['slot'] ?? null )
			|| $language !== ( $response['language'] ?? null )
			|| ! is_array( $response['result'] ?? null ) || array_is_list( $response['result'] )
			|| ! self::has_exact_keys( $response['result'], array( 'aggregations', 'hits', 'timed_out', 'took' ) )
			|| ! is_int( $response['result']['took'] ?? null ) || 0 > $response['result']['took']
			|| false !== ( $response['result']['timed_out'] ?? null )
			|| ! is_array( $response['result']['hits'] ?? null ) || array_is_list( $response['result']['hits'] )
			|| ! self::has_exact_keys( $response['result']['hits'], array( 'hits', 'total' ) )
			|| ! is_array( $response['result']['hits']['hits'] ?? null ) || ! array_is_list( $response['result']['hits']['hits'] )
			|| count( $response['result']['hits']['hits'] ) > ( $request['size'] ?? 10 )
			|| ! is_array( $response['result']['hits']['total'] ?? null ) || array_is_list( $response['result']['hits']['total'] )
			|| ! self::has_exact_keys( $response['result']['hits']['total'], array( 'relation', 'value' ) )
			|| ! is_int( $response['result']['hits']['total']['value'] ?? null ) || 0 > $response['result']['hits']['total']['value']
			|| ! in_array( $response['result']['hits']['total']['relation'] ?? null, array( 'eq', 'gte' ), true )
			|| ( 1 === $version && ! $hybrid && true === ( $request['track_total_hits'] ?? false ) && 'eq' !== $response['result']['hits']['total']['relation'] )
			|| ! is_array( $response['result']['aggregations'] ?? null )
			// Forbidden keys stay refused; a term slug such as `_id` is data in a bucket `key`.
			|| ! self::valid_query_dsl_value( $response['result'], 0, false )
		) {
			return false;
		}

		$seen_ids = array();
		foreach ( $response['result']['hits']['hits'] as $hit ) {
			$id = is_array( $hit ) && is_array( $hit['_source'] ?? null ) ? ( $hit['_source']['post_id'] ?? null ) : null;
			if ( ! is_int( $id ) || 1 > $id || isset( $seen_ids[ $id ] ) ) {
				return false;
			}
			$seen_ids[ $id ] = true;
		}

		return count( $seen_ids ) <= $response['result']['hits']['total']['value'];
	}

	/** Validate the `/api/v1/status` contract response. */
	public static function valid_status( array $status, XFacets_Index_Slot_Assignment $assignment, bool $allow_submitted_capabilities = false ): bool {
		$encoded_status = wp_json_encode( $status );
		if ( ! is_string( $encoded_status ) || false !== strpos( $encoded_status, 'xfs-' ) ) {
			return false;
		}

		$keys        = array(
			'api_version',
			'capabilities',
			'committed_manifest_revision',
			'contract_version',
			'index_mode',
			'limits',
			'products',
			'product_limit',
			'revision',
			'slot',
			'status',
			'transport_ready',
		);
		$actual_keys = array_keys( $status );
		sort( $keys );
		sort( $actual_keys );
		// The client only ever presents an index-binding (contract 3) entitlement, so only that exact
		// projection is valid. Any other version, including a numeric string, fails closed.
		if ( $keys !== $actual_keys
			|| XFacets_Gateway_Client::API_VERSION !== ( $status['api_version'] ?? null )
			|| XFacets_Gateway_Client::INDEX_BINDING_ENTITLEMENT_CONTRACT_VERSION !== ( $status['contract_version'] ?? null )
			|| $assignment->slot() !== ( $status['slot'] ?? null )
			|| $assignment->revision() !== ( $status['revision'] ?? null )
			|| $assignment->index_mode() !== ( $status['index_mode'] ?? null )
			|| $assignment->committed_manifest_revision() !== ( $status['committed_manifest_revision'] ?? null )
			|| ! is_int( $status['product_limit'] ?? null ) || 0 > $status['product_limit']
			|| ! is_bool( $status['transport_ready'] ?? null )
			|| ! in_array( $status['status'] ?? null, array( 'ready', 'degraded' ), true )
		) {
			return false;
		}

		$capabilities = $status['capabilities'] ?? null;
		// Only the explicitly injected consumer understands this optional readiness value.
		// Unknown/non-boolean values never enable v2; the established v1 projection stays valid.
		if ( $allow_submitted_capabilities && is_array( $capabilities ) ) {
			unset( $capabilities[ XFacets_Submitted_Search_Adapter::CAPABILITY ], $capabilities[ XFacets_Submitted_Search_Adapter::WINDOW_CAPABILITY ] );
		}
		// The opt-in capability requested through STATUS_FEATURES_HEADER may be present or, from a
		// gateway that predates it, absent. When present it must be a boolean and cannot claim
		// suggestion matching modes without suggestions.
		if ( is_array( $capabilities ) && array_key_exists( XFacets_Gateway_Client::SUGGESTION_MATCHES_CAPABILITY, $capabilities ) ) {
			if ( ! is_bool( $capabilities[ XFacets_Gateway_Client::SUGGESTION_MATCHES_CAPABILITY ] )
				|| ( $capabilities[ XFacets_Gateway_Client::SUGGESTION_MATCHES_CAPABILITY ] && true !== ( $capabilities['suggestions'] ?? null ) ) ) {
				return false;
			}
			unset( $capabilities[ XFacets_Gateway_Client::SUGGESTION_MATCHES_CAPABILITY ] );
		}
		// Every gateway that verifies contract 3 projects these six capabilities in this order;
		// suggestions and Query DSL stay booleans so a `false` value keeps the WordPress fallback.
		// No contract carries a Facet Usage capability any more: Popular Facets is local and never
		// calls the gateway, so a `facet_usage` key is an unknown field and fails the exact shape.
		$capability_keys = array( 'analytics', 'analytics_read_main', 'products', 'query_dsl_v1', 'suggestions', 'language_partitions_v1' );
		// analytics_eligible() is structural only (Main slot vs. secondary) — the control plane also
		// gates capabilities.analytics on subscription-level DPA acceptance, so a Main slot without a
		// current acceptance now legitimately reports analytics === false while analytics_eligible()
		// stays true. Only forbid the escalation direction: analytics === true on a slot that isn't
		// structurally eligible at all. Requiring exact equality here would fail every Main-slot
		// status check until the DPA is accepted, which would incorrectly report the whole managed
		// connection as broken and stop product sync over an unrelated analytics gate.
		if ( ! is_array( $capabilities )
			|| $capability_keys !== array_keys( $capabilities )
			|| ! is_bool( $capabilities['analytics'] )
			|| ( $capabilities['analytics'] && ! $assignment->analytics_eligible() )
			|| true !== $capabilities['analytics_read_main']
			|| true !== $capabilities['products']
			|| ! is_bool( $capabilities['query_dsl_v1'] )
			|| ! is_bool( $capabilities['suggestions'] )
			|| true !== $capabilities['language_partitions_v1']
		) {
			return false;
		}

		$limits = $status['limits'] ?? null;
		if ( ! is_array( $limits )
			|| array( 'delete_batch_documents', 'index_batch_documents' ) !== array_keys( $limits )
			|| ! self::bounded_batch_limit( $limits['delete_batch_documents'] ?? null )
			|| ! self::bounded_batch_limit( $limits['index_batch_documents'] ?? null )
		) {
			return false;
		}

		$products     = $status['products'] ?? null;
		$product_keys = array(
			'compatible',
			'document_count',
			'exists',
			'mapping_version',
			'supported_mapping_version',
			'write_reconciliation_required',
			'state',
			'committed_manifest_searchable',
			'languages',
		);
		sort( $product_keys );
		$product_actual_keys = is_array( $products ) ? array_keys( $products ) : array();
		sort( $product_actual_keys );
		if ( ! is_array( $products ) || $product_keys !== $product_actual_keys
			|| ! is_bool( $products['compatible'] ?? null )
			|| ! is_int( $products['document_count'] ?? null ) || 0 > $products['document_count']
			|| ! is_bool( $products['exists'] ?? null )
			|| XFacets_Gateway_Client::MAPPING_VERSION !== ( $products['supported_mapping_version'] ?? null )
			|| ! is_bool( $products['write_reconciliation_required'] ?? null )
			|| ( null !== $products['mapping_version'] && ! is_string( $products['mapping_version'] ) )
			|| ( is_string( $products['mapping_version'] ) && 1 !== preg_match( '/^[a-z0-9][a-z0-9._-]{0,63}$/', $products['mapping_version'] ) )
		) {
			return false;
		}
		if ( ! in_array( $products['state'] ?? null, array( 'connected', 'syncing', 'sync_required', 'error' ), true )
			|| ! is_bool( $products['committed_manifest_searchable'] ?? null )
			|| ! is_array( $products['languages'] ?? null ) || ! array_is_list( $products['languages'] ) || 100 < count( $products['languages'] ) ) {
			return false;
		}
		foreach ( $products['languages'] as $row ) {
			// `empty` is a committed language with no eligible products; it can hold no documents.
			if ( ! is_array( $row ) || ! self::has_exact_keys( $row, array( 'language', 'analyzer_profile', 'state', 'document_count' ) ) || ! self::valid_language( $row['language'] ?? null ) || ! in_array( $row['analyzer_profile'] ?? null, array( 'de', 'en', 'neutral', 'ro' ), true ) || ! in_array( $row['state'] ?? null, array( 'connected', 'empty', 'syncing', 'sync_required', 'error' ), true ) || ( null !== $row['document_count'] && ( ! is_int( $row['document_count'] ) || 0 > $row['document_count'] ) ) || ( 'empty' === $row['state'] && 0 !== $row['document_count'] ) ) {
				return false;
			}
		}

		// A committed manifest whose languages are all empty has no product index to inspect: it is
		// connected and searchable with nothing to find. Only that exact projection is accepted.
		if ( array() !== $products['languages']
			&& array() === array_filter( $products['languages'], static fn( $row ) => 'empty' !== $row['state'] )
		) {
			return $status['transport_ready']
				&& 'connected' === $products['state']
				&& true === $products['committed_manifest_searchable']
				&& ! $products['exists']
				&& 0 === $products['document_count']
				&& null === $products['mapping_version']
				&& $products['compatible']
				&& ( 'ready' === $status['status'] ) === ! $products['write_reconciliation_required'];
		}

		$ready = $status['transport_ready']
			&& $products['exists']
			&& $products['compatible']
			&& XFacets_Gateway_Client::MAPPING_VERSION === $products['mapping_version']
			&& ! $products['write_reconciliation_required'];
		if ( $ready !== ( 'ready' === $status['status'] ) ) {
			return false;
		}
		if ( ! $products['exists'] && ( 0 !== $products['document_count'] || null !== $products['mapping_version'] || $products['compatible'] ) ) {
			return false;
		}
		if ( ! $status['transport_ready'] && ( $products['exists'] || 0 !== $products['document_count'] || null !== $products['mapping_version'] || $products['compatible'] ) ) {
			return false;
		}

		return true;
	}

	/** Check whether an associative array has the exact expected key set. */
	public static function has_exact_keys( array $value, array $expected ): bool {
		$actual = array_keys( $value );
		sort( $actual );
		sort( $expected );

		return $actual === $expected;
	}

	private static function valid_sync_timestamp( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value ) ) {
			return false;
		}

		$date = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $value, new DateTimeZone( 'UTC' ) );
		return false !== $date && $date->format( 'Y-m-d\TH:i:s\Z' ) === $value;
	}

	private static function utf8_character_length( string $value ): int {
		$result = preg_match_all( '/./us', $value, $matches );
		return false === $result ? PHP_INT_MAX : $result;
	}

	private static function valid_search_field( $field, bool $with_match ): bool {
		$keys = $with_match ? array( 'source', 'source_value', 'weight', 'match' ) : array( 'source', 'source_value', 'weight' );

		return is_array( $field )
			&& ! array_is_list( $field )
			&& self::has_exact_keys( $field, $keys )
			&& ( ! $with_match || in_array( $field['match'] ?? null, array( 'text', 'exact', 'prefix' ), true ) )
			&& ( ! $with_match || 'text' === $field['match'] || 'post_content' !== $field['source'] || 'post_title' === $field['source_value'] )
			&& in_array( $field['source'] ?? null, array( 'post_content', 'meta_field', 'taxonomy', 'product_attribute' ), true )
			&& is_string( $field['source_value'] ?? null )
			&& 1 === preg_match( '/^[A-Za-z0-9_][A-Za-z0-9_-]{0,63}$/', $field['source_value'] )
			&& ( 'post_content' !== $field['source'] || in_array( $field['source_value'], array( 'post_title', 'post_excerpt', 'post_content' ), true ) )
			&& ( is_int( $field['weight'] ?? null ) || is_float( $field['weight'] ?? null ) )
			&& is_finite( (float) $field['weight'] )
			&& 0.1 <= $field['weight']
			&& 100 >= $field['weight'];
	}

	private static function valid_suggestion_strings( $values, int $limit ): bool {
		if ( ! is_array( $values ) || ! array_is_list( $values ) || $limit < count( $values ) ) {
			return false;
		}
		$seen = array();
		foreach ( $values as $value ) {
			$key = is_string( $value ) ? self::normalized_string_key( trim( $value ) ) : '';
			if ( '' === $key || 100 < self::string_length( trim( $value ) ) || isset( $seen[ $key ] ) ) {
				return false;
			}
			$seen[ $key ] = true;
		}

		return true;
	}

	private static function valid_suggestion_product( $product ): bool {
		if ( ! is_array( $product ) || array_is_list( $product )
			|| ! self::has_exact_keys( $product, array( 'id', 'title', 'url', 'image', 'price', 'stock', 'matched_fragments' ) )
			|| ! is_int( $product['id'] ?? null ) || 1 > $product['id']
			|| ! is_string( $product['title'] ?? null ) || '' === trim( $product['title'] ) || 500 < self::string_length( $product['title'] )
			|| ! self::valid_public_url( $product['url'] ?? null, false )
			|| ! is_array( $product['image'] ?? null ) || array_is_list( $product['image'] )
			|| ! self::has_exact_keys( $product['image'], array( 'src', 'alt', 'width', 'height' ) )
			|| ! self::valid_public_url( $product['image']['src'] ?? null, true )
			|| ! is_string( $product['image']['alt'] ?? null ) || 500 < self::string_length( $product['image']['alt'] )
			|| ! is_int( $product['image']['width'] ?? null ) || 0 > $product['image']['width']
			|| ! is_int( $product['image']['height'] ?? null ) || 0 > $product['image']['height']
			|| ! is_array( $product['price'] ?? null ) || array_is_list( $product['price'] )
			|| ! self::has_exact_keys( $product['price'], array( 'current', 'regular', 'sale', 'on_sale' ) )
			|| ! is_bool( $product['price']['on_sale'] ?? null )
			|| ! is_array( $product['stock'] ?? null ) || array_is_list( $product['stock'] )
			|| ! self::has_exact_keys( $product['stock'], array( 'status', 'in_stock' ) )
			|| ! in_array( $product['stock']['status'] ?? null, array( 'instock', 'outofstock', 'onbackorder' ), true )
			|| ! is_bool( $product['stock']['in_stock'] ?? null )
			|| ! self::valid_suggestion_strings( $product['matched_fragments'] ?? null, 3 )
		) {
			return false;
		}
		foreach ( array( 'current', 'regular', 'sale' ) as $price ) {
			$value = $product['price'][ $price ];
			if ( null !== $value && ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( (float) $value ) ) ) {
				return false;
			}
		}

		return true;
	}

	private static function valid_public_url( $value, bool $allow_empty ): bool {
		if ( ! is_string( $value ) || 2048 < strlen( $value ) ) {
			return false;
		}
		if ( '' === $value ) {
			return $allow_empty;
		}
		$parts = wp_parse_url( $value );
		return is_array( $parts )
			&& in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true )
			&& '' !== (string) ( $parts['host'] ?? '' )
			&& ! isset( $parts['user'] )
			&& ! isset( $parts['pass'] );
	}

	private static function normalized_string_key( string $value ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	private static function valid_day_range( string $from, string $to, int $days ): bool {
		$from_date = DateTimeImmutable::createFromFormat( '!Y-m-d', $from );
		$to_date   = DateTimeImmutable::createFromFormat( '!Y-m-d', $to );

		return false !== $from_date
			&& false !== $to_date
			&& $from_date <= $to_date
			&& $days === (int) $from_date->diff( $to_date )->days + 1;
	}

	private static function string_length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	private static function bounded_batch_limit( $value ): bool {
		return is_int( $value ) && 1 <= $value && 50 >= $value;
	}
}
