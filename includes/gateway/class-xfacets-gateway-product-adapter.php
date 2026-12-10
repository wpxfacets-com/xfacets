<?php
/**
 * Product-specific bridge from existing plugin models to the managed Query DSL contract.
 *
 * @package XFacets/Gateway
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../models/class-xfacets-submitted-listing.php';

use XFacets\Datastores\XFacets_Synonym_Datastore;

/** Keeps product preparation out of the content-neutral HTTP client. */
final class XFacets_Gateway_Product_Adapter {
	const MANIFEST_OPTION          = 'xfacets_catalog_language_manifest_v1';
	const MANIFEST_REVISION_OPTION = 'xfacets_catalog_language_manifest_revision';

	/** @var XFacets_Gateway_Client */
	private $client;

	/** @var object|null */
	private $synonyms;

	/** @var object|null */
	private $search_config_repository;

	/** @var object|null */
	private $search_field_registry;

	/** @var object|null */
	private $query_builder;

	/** @var object */
	private $sync_metadata;

	/** @var bool Site preference; actual v2 dispatch additionally requires gateway readiness. */
	private $submitted_listings;

	public function __construct( $client = null, $synonyms = null, $search_config_repository = null, $search_field_registry = null, $query_builder = null, $sync_metadata = null, bool $submitted_listings = false ) {
		$this->submitted_listings = $submitted_listings;
		$this->client             = $client instanceof XFacets_Gateway_Client ? $client : new XFacets_Gateway_Client();
		// Polylang exposes its functions before it has necessarily loaded or configured its languages.
		// Do not resolve that request-dependent state while the plugin composition root runs on
		// `plugins_loaded`; create a language's store only when an operation names that language.
		$this->synonyms                 = is_object( $synonyms ) ? $synonyms : null;
		$this->search_config_repository = is_object( $search_config_repository ) ? $search_config_repository : null;
		$this->search_field_registry    = is_object( $search_field_registry ) ? $search_field_registry : null;
		$this->query_builder            = is_object( $query_builder ) && method_exists( $query_builder, 'prepare_query_dsl_body' )
			? $query_builder
			: null;
		$this->sync_metadata            = is_object( $sync_metadata ) && method_exists( $sync_metadata, 'build' )
			? $sync_metadata
			: new XFacets_Gateway_Sync_Metadata();
	}

	/**
	 * Prepare the gateway-owned language-partition targets without sending plugin mapping DSL.
	 *
	 * A full sync always negotiates language partitions; the catalogue-language functions are part
	 * of the plugin bootstrap, so there is no unpartitioned full-sync path.
	 *
	 * @return array|WP_Error Language sync context.
	 */
	public function start_sync() {
		$context  = (array) get_option( 'xfacets_sync', array() );
		$manifest = $context['language_manifest'] ?? null;

		return $this->start_language_sync( $manifest );
	}

	/** Prepare every active language as one staged full-sync session. */
	private function start_language_sync( $manifest = null ) {
		$manifest = is_array( $manifest ) ? $manifest : xfacets_get_catalog_language_manifest();
		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}
		$languages = array();
		foreach ( $manifest as $entry ) {
			$configuration = $this->search_configuration( $entry );
			if ( is_wp_error( $configuration ) ) {
				return $configuration;
			}
			$languages[] = array(
				'language'          => $entry['language'],
				'eligible_products' => $entry['eligible_products'],
				'configuration'     => $configuration,
			);
		}
		// Mode activation is one-way, so every local manifest/analyzer/synonym validation above
		// must succeed before asking the control plane to leave the legacy contract.
		$assignment = $this->client->enable_language_partitions();
		if ( is_wp_error( $assignment ) ) {
			return $assignment;
		}
		$retired = $this->retired_languages( $assignment, array_column( $manifest, 'eligible_products', 'language' ) );
		if ( is_wp_error( $retired ) ) {
			return $retired;
		}
		$revision = max( (int) get_option( self::MANIFEST_REVISION_OPTION, 0 ), (int) $assignment->committed_manifest_revision() ) + 1;
		update_option( self::MANIFEST_REVISION_OPTION, $revision, false );
		$result = $this->client->language_sync_start( $languages, $revision, $retired );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'index_mode'         => 'language_partitions_v1',
			'manifest_revision'  => $revision,
			'language_manifest'  => $manifest,
			'gateway_session_id' => $result['session_id'],
		);
	}

	/**
	 * Name the committed languages this rebuild retires, from the manifest the gateway serves.
	 *
	 * The local record of the last manifest belongs to this database, which may be a copy or a new
	 * claimant of a slot another installation filled. The bound committed manifest is the only
	 * authority for what the replacement supersedes; without one there is nothing to retire. A
	 * served language with products is retired when the replacement has none for it, whether it
	 * left the catalogue or stays in it as an empty language.
	 *
	 * @param array<string, int> $replacement Eligible products per language in the replacement.
	 * @return string[]|WP_Error
	 */
	private function retired_languages( $assignment, array $replacement ) {
		if ( null === $assignment->committed_manifest_revision() ) {
			return array();
		}
		$status = $this->client->status();
		if ( is_wp_error( $status ) ) {
			return $status;
		}
		$retired = array();
		foreach ( $status['products']['languages'] ?? array() as $row ) {
			// Session-only rows are `syncing`/`error`; `empty` rows hold no generation to retire.
			if ( in_array( $row['state'], array( 'connected', 'sync_required' ), true ) && 0 === (int) ( $replacement[ $row['language'] ] ?? 0 ) ) {
				$retired[] = $row['language'];
			}
		}
		sort( $retired, SORT_STRING );

		return $retired;
	}

	/**
	 * Deploy one language's synonym set to the current slot's committed manifest.
	 *
	 * Never resets or rebuilds the product index. Only a language-partition assignment can deploy
	 * synonyms; anything else is refused locally, before any configuration, control-plane or
	 * gateway work, and the stored assignment is left as it is.
	 */
	public function deploy_synonyms( $language = null, $revision = null, $rules = null ) {
		$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return new WP_Error( 'xfacets_gateway_missing_assignment', __( 'A managed Environment / Index slot is required.', 'xfacets' ) );
		}
		if ( ! $assignment->uses_language_partitions() ) {
			// A full sync moves this slot to language partitions, after which synonyms deploy per language.
			return new WP_Error( 'xfacets_gateway_partition_sync_required', __( 'Run a full sync before deploying synonyms.', 'xfacets' ) );
		}
		$language = xfacets_normalize_catalog_language( $language );
		if ( '' === $language || ! is_int( $revision ) || ! is_array( $rules ) ) {
			return new WP_Error( 'xfacets_gateway_invalid_synonyms', __( 'The language synonym deployment is invalid.', 'xfacets' ) );
		}
		$manifest_revision = $assignment->committed_manifest_revision();
		if ( ! is_int( $manifest_revision ) || 1 > $manifest_revision ) {
			return new WP_Error( 'xfacets_gateway_sync_required', __( 'A committed language manifest is required before deploying synonyms.', 'xfacets' ) );
		}

		return $this->client->deploy_language_synonyms( $language, $manifest_revision, $revision, $rules );
	}

	/** Return one manifest language's bounded semantic analyzer and synonym configuration. */
	private function search_configuration( $language_entry ) {
		if ( ! is_array( $language_entry ) ) {
			return new WP_Error( 'xfacets_gateway_invalid_language_manifest', __( 'The language sync manifest is invalid.', 'xfacets' ) );
		}
		$synonyms = $this->synonym_store( $language_entry['language'] ?? '' );
		if ( is_wp_error( $synonyms ) ) {
			return $synonyms;
		}
		$analyzer = array(
			'locale'     => $language_entry['locale'] ?? '',
			'profile'    => $language_entry['analyzer_profile'] ?? '',
			'resolution' => 'explicit' === ( $language_entry['analyzer_resolution'] ?? '' ) ? 'filtered' : 'derived',
		);
		$set      = $synonyms->to_synonyms_set();
		if ( ! is_array( $set ) || array( 'synonyms_set' ) !== array_keys( $set ) || ! is_array( $set['synonyms_set'] ) ) {
			return new WP_Error( 'xfacets_gateway_invalid_synonyms', __( 'The gateway synonym configuration is invalid.', 'xfacets' ) );
		}
		$rules = array();
		foreach ( $set['synonyms_set'] as $entry ) {
			if ( ! is_array( $entry ) || array( 'id', 'synonyms' ) !== array_keys( $entry ) ) {
				return new WP_Error( 'xfacets_gateway_invalid_synonyms', __( 'The gateway synonym configuration is invalid.', 'xfacets' ) );
			}
			$rules[] = array(
				'id'         => $entry['id'],
				'expression' => $entry['synonyms'],
			);
		}
		$metadata = $this->sync_metadata->build( $synonyms, count( $rules ) );
		if ( is_wp_error( $metadata ) ) {
			return $metadata;
		}

		return array(
			'analyzer'      => array(
				'locale'     => $analyzer['locale'],
				'profile'    => $analyzer['profile'],
				'resolution' => $analyzer['resolution'],
			),
			'metadata'      => $metadata,
			'synonym_rules' => $rules,
		);
	}

	/**
	 * Return the named language's datastore, resolved lazily, without changing injected test doubles.
	 *
	 * Provider setup gaps (an inactive or unconfigured language) become a domain error.
	 */
	private function synonym_store( $language ) {
		$language = xfacets_normalize_catalog_language( $language );
		if ( is_object( $this->synonyms ) && method_exists( $this->synonyms, 'language' ) && $language === $this->synonyms->language() ) {
			return $this->synonyms;
		}
		if ( null === $this->synonyms || $this->synonyms instanceof XFacets_Synonym_Datastore ) {
			try {
				return new XFacets_Synonym_Datastore( $language );
			} catch ( \InvalidArgumentException $exception ) {
				return new WP_Error(
					'xfacets_gateway_synonym_language_unavailable',
					$exception->getMessage()
				);
			}
		}

		return $this->synonyms;
	}

	/**
	 * Send semantic documents and retain the strict gateway result shape.
	 *
	 * @param array $documents List of `{id, document}` rows.
	 * @return array|WP_Error
	 */
	public function index_documents( array $documents, $language = null ) {
		return $this->client->index_documents( $documents, $language );
	}

	/**
	 * Temporary drop-in write boundary for the current indexer contract.
	 *
	 * @param object $indexable Product indexable exposing `prepare_gateway_documents()`.
	 * @param int[]  $item_ids  Product or variation IDs.
	 * @return array|false|WP_Error
	 */
	public function index_items( $indexable, array $item_ids ) {
		if ( ! is_object( $indexable ) || ! method_exists( $indexable, 'prepare_gateway_documents' ) ) {
			return new WP_Error( 'xfacets_gateway_invalid_indexable', __( 'The gateway product indexable is invalid.', 'xfacets' ) );
		}
		$documents = $indexable->prepare_gateway_documents( $item_ids );
		if ( ! is_array( $documents ) ) {
			return new WP_Error( 'xfacets_gateway_invalid_documents', __( 'The gateway product documents are invalid.', 'xfacets' ) );
		}
		if ( empty( $documents ) ) {
			return false;
		}
		$context = (array) get_option( 'xfacets_sync', array() );
		if ( empty( $context['running'] ) || 'language_partitions_v1' !== ( $context['index_mode'] ?? '' ) ) {
			$context = array();
		}

		if ( ! empty( $context['gateway_session_id'] ) && ! empty( $context['current_language'] ) ) {
			$result = $this->client->language_sync_index( $context['gateway_session_id'], $context['current_language'], $documents );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return array(
				'errors' => false,
				'items'  => array_map(
					static fn( $document ) => array(
						'id'     => $document['id'],
						'result' => 'updated',
						'status' => 200,
					),
					$documents
				),
			);
		}

		return $this->index_incremental_documents( $documents );
	}

	/** Route incremental writes by canonical language and reconcile language moves atomically. */
	private function index_incremental_documents( array $documents ) {
		$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return new WP_Error( 'xfacets_gateway_missing_assignment', __( 'A managed Environment / Index slot is required.', 'xfacets' ) );
		}
		$manifest = get_option( self::MANIFEST_OPTION, array() );
		$active   = is_array( $manifest ) ? array_fill_keys( array_column( $manifest, 'language' ), true ) : array();
		$result   = array(
			'errors' => false,
			'items'  => array(),
		);
		$groups   = array();
		foreach ( $documents as $document ) {
			$id      = $document['id'];
			$adapter = xfacets_get_catalog_language_adapter();
			if ( is_wp_error( $adapter ) ) {
				return $adapter;
			}
			$language = xfacets_get_catalog_product_languages( $id, $adapter );
			$language = xfacets_normalize_catalog_language( $language );
			if ( '' === $language || ! isset( $active[ $language ] ) ) {
				return new WP_Error( 'xfacets_gateway_sync_required', __( 'This product language requires a complete language sync before incremental indexing.', 'xfacets' ) );
			}
			$status   = (array) get_post_meta( $id, '_xfacets_sync_status', true );
			$previous = xfacets_normalize_catalog_language( $status['indexed_language'] ?? '' );
			if ( '' !== $previous && $previous !== $language ) {
				$reconciled = $this->client->reconcile_product_language( $language, $document );
				if ( is_wp_error( $reconciled ) ) {
					return $reconciled;
				}
				$result['items'][] = array(
					'id'     => $id,
					'result' => 'updated',
					'status' => 200,
				);
				continue;
			}
			$groups[ $language ][] = $document;
		}
		foreach ( $groups as $language => $group ) {
			$indexed = $this->index_documents( $group, $language );
			if ( is_wp_error( $indexed ) ) {
				return $indexed;
			}
			$result['errors'] = $result['errors'] || ! empty( $indexed['errors'] );
			$result['items']  = array_merge( $result['items'], $indexed['items'] ?? array() );
		}

		return $result;
	}

	/**
	 * Delete exact root-product IDs without exposing delete-by-query or a target.
	 *
	 * @param int[] $item_ids Root-product IDs.
	 * @return bool|WP_Error True when every item is deleted or already absent.
	 */
	public function delete_items( array $item_ids ) {
		$ids = array();
		foreach ( $item_ids as $item_id ) {
			if ( ! is_int( $item_id ) && ! ( is_string( $item_id ) && ctype_digit( $item_id ) ) ) {
				return new WP_Error( 'xfacets_gateway_invalid_delete_ids', __( 'The gateway product-delete batch is invalid.', 'xfacets' ) );
			}
			$item_id = (int) $item_id;
			if ( 1 > $item_id ) {
				return new WP_Error( 'xfacets_gateway_invalid_delete_ids', __( 'The gateway product-delete batch is invalid.', 'xfacets' ) );
			}
			$ids[ $item_id ] = $item_id;
		}
		$ids = array_values( $ids );
		if ( empty( $ids ) ) {
			return true;
		}

		$assignment = \XFacets\Indexables\XFacets_Index_Slot_Assignment::current();
		if ( ! $assignment ) {
			return new WP_Error( 'xfacets_gateway_missing_assignment', __( 'A managed Environment / Index slot is required.', 'xfacets' ) );
		}
		$groups = array();
		foreach ( $ids as $id ) {
			$status   = (array) get_post_meta( $id, '_xfacets_sync_status', true );
			$captured = \XFacets\Indexables\XFacets_Product_Indexable::captured_indexed_language( $id );
			$language = xfacets_normalize_catalog_language( $captured ?: ( $status['indexed_language'] ?? '' ) );
			if ( '' === $language ) {
				return new WP_Error( 'xfacets_gateway_delete_language_missing', __( 'The indexed language is required before deleting a partitioned product.', 'xfacets' ) );
			}
			$groups[ $language ][] = $id;
		}
		foreach ( $groups as $language => $group ) {
			$result = $this->client->delete_documents( $group, $language );
			if ( is_wp_error( $result ) || ! empty( $result['errors'] ) ) {
				return is_wp_error( $result ) ? $result : false;
			}
		}
		return true;
	}

	/** @return bool|WP_Error */
	public function delete_item( $item_id ) {
		return $this->delete_items( array( $item_id ) );
	}

	/**
	 * Produce the exact final Elasticsearch `_search` body used by the managed gateway.
	 *
	 * @param object $request XFacets_Cache_Server_Req-compatible object.
	 * @return array|WP_Error
	 */
	public function prepare_search_request( $request ) {
		if ( ! is_object( $request ) ) {
			return new WP_Error( 'xfacets_gateway_invalid_search_request', __( 'The gateway product-search request is invalid.', 'xfacets' ) );
		}
		if ( ! empty( $request->query_dsl_body ) && is_array( $request->query_dsl_body ) ) {
			return $request->query_dsl_body;
		}

		$builder = $this->query_builder;
		if ( ! $builder && function_exists( 'xfacets_factory_create_query_builder' ) ) {
			$builder = xfacets_factory_create_query_builder( 'product' );
		}
		if ( ! is_object( $builder ) || ! method_exists( $builder, 'prepare_query_dsl_body' ) ) {
			return new WP_Error( 'xfacets_gateway_query_builder_unavailable', __( 'The managed Query DSL builder is unavailable.', 'xfacets' ) );
		}

		return $builder->prepare_query_dsl_body( $request );
	}

	/**
	 * Execute the Query DSL product search and restore the plugin's internal response DTO.
	 *
	 * @param object $request XFacets_Cache_Server_Req-compatible object.
	 * @return \XFacets\Models\CacheServers\XFacets_Cache_Server_Res|\XFacets\Models\XFacets_Submitted_Listing|WP_Error
	 */
	public function search( $request ) {
		// A reused request must not carry a previous attempt into a local preparation error.
		if ( is_object( $request ) ) {
			$request->submitted_search_attempted = false;
		}
		$payload = $this->prepare_search_request( $request );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		// The context `xfacets_get_current_catalog_language()` reads, resolved once so the result can
		// record the language and locale this search actually ran with.
		$context = function_exists( 'xfacets_get_current_catalog_language_context' ) ? xfacets_get_current_catalog_language_context() : null;
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$language = is_array( $context ) ? $context['language'] : null;
		// Both optional tools observe the same transmission; QM retains only scalar summaries.
		$debugger_observer   = class_exists( 'XFacets_Query_Debugger' ) ? XFacets_Query_Debugger::observer( $request ) : null;
		$previous            = $this->client->observe_search( null );
		$diagnostic_observer = $previous;
		$submitted_candidate = $this->submitted_listings
			&& is_string( $request->submitted_search ?? null )
			&& '' !== $request->submitted_search
			&& $request->submitted_search === ( $request->search ?? null )
			&& empty( $request->query_dsl_ranking_customized )
			&& empty( $request->debugger_id )
			&& ! array_filter( (array) ( $request->facets ?? array() ), static fn( $facet ) => ! empty( $facet->selected_values ) || ! empty( $facet->selected_values_excluded ) );
		$observer            = null;
		if ( $submitted_candidate || null !== $debugger_observer || null !== $diagnostic_observer ) {
			$observer = static function ( string $event, array $data ) use ( $request, $debugger_observer, $diagnostic_observer ): void {
				// Preference alone must not suppress ordinary native fallback. After actual v2
				// dispatch, a refusal or uncertain outcome must never trigger another search.
				if ( 'sent' === $event && 2 === ( $data['query_contract_version'] ?? null ) ) {
					$request->submitted_search_attempted = true;
				}
				if ( null !== $debugger_observer ) {
					$debugger_observer( $event, $data );
				}
				if ( null !== $diagnostic_observer ) {
					$diagnostic_observer( $event, $data );
				}
			};
		}
		$this->client->observe_search( $observer );

		$hybrid          = null;
		$listing_context = array();
		try {
			if ( $submitted_candidate ) {
				$listing = $this->client->search_submitted_listing( $payload, (string) $language, $request->submitted_search );
				$result  = is_wp_error( $listing ) ? $listing : $listing['ranking'];
				if ( ! is_wp_error( $result ) && 'hybrid' === ( $result['search']['mode'] ?? null ) ) {
					$hybrid          = $result;
					$listing_context = $listing['context'];
					$result          = $listing['facets'];
				}
			} else {
				$result = $this->client->search_products( $payload, $language );
			}
			if ( null !== $hybrid ) {
				$products_available = $this->submitted_products_available( $hybrid );
				if ( ! $this->client->semantic_search_allowed() ) {
					$result = $this->client->continue_lexical_listing( $payload, (string) $language, $listing_context );
					$hybrid = null;
				} elseif ( ! $products_available ) {
					return new WP_Error( 'xfacets_submitted_products_unavailable', __( 'The search products are temporarily unavailable.', 'xfacets' ) );
				}
			}
		} finally {
			if ( null !== $observer ) {
				$this->client->observe_search( $previous );
			}
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// Only lexical metadata belongs to the legacy facet/count DTO. The candidate window
		// remains in its separate listing value object.
		$submitted = $result['search'] ?? null;
		if ( null !== $submitted && 'lexical' !== ( $submitted['mode'] ?? null ) ) {
			return new WP_Error( 'xfacets_submitted_listing_unsupported', __( 'This search result cannot be displayed by the current listing.', 'xfacets' ) );
		}
		if ( null === $hybrid && null !== $observer ) {
			$observer(
				'accepted',
				array(
					'took'              => $result['result']['took'],
					'timed_out'         => $result['result']['timed_out'],
					'hits_total'        => $result['result']['hits']['total']['value'],
					'hits_relation'     => $result['result']['hits']['total']['relation'],
					'aggregation_count' => count( $result['result']['aggregations'] ),
				)
			);
		}

		$search_result                     = $result['result'];
		$hits                              = $search_result['hits'];
		$response                          = new \XFacets\Models\CacheServers\XFacets_Cache_Server_Res();
		$response->submitted_search        = $submitted;
		$response->submitted_search_offset = null === $submitted ? null : ( $payload['from'] ?? 0 );
		$response->count                   = $hits['total']['value'];
		$response->count_rel               = $hits['total']['relation'];
		$response->items                   = array_map(
			static fn( $hit ) => array( 'post_id' => $hit['_source']['post_id'] ),
			$hits['hits']
		);
		$response->aggregations            = $search_result['aggregations'];
		$scope                             = $response->aggregations[ \XFacets\Models\CacheServers\XFacets_Cache_Server_Res::ANALYTICS_KEYWORD_SCOPE_AGG ] ?? null;
		if ( is_array( $scope ) && is_int( $scope['doc_count'] ?? null ) ) {
			$response->analytics_keyword_scope_count = $scope['doc_count'];
			unset( $response->aggregations[ \XFacets\Models\CacheServers\XFacets_Cache_Server_Res::ANALYTICS_KEYWORD_SCOPE_AGG ] );
		} elseif ( ! empty( $request->track_total_hits ) && ! empty( $request->query ) ) {
			$response->analytics_keyword_scope_count = $response->count;
		}
		$response->managed_transport     = true;
		$response->product_transport     = 'gateway';
		$response->analytics_exact_total = ! empty( $request->track_total_hits ) && 'eq' === $response->count_rel;
		$response->search_language       = is_array( $context ) && is_string( $context['language'] ?? null ) ? $context['language'] : '';
		$response->search_locale         = is_array( $context ) && is_string( $context['locale'] ?? null ) ? $context['locale'] : '';

		return null === $hybrid ? $response : new \XFacets\Models\XFacets_Submitted_Listing( $hybrid, $response, $payload['from'] ?? 0, $payload['size'] ?? 10, $request->submitted_search );
	}

	/** Every retained ID must still render in the same local public catalogue context. */
	private function submitted_products_available( array $ranking ): bool {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return false;
		}
		foreach ( $ranking['result']['hits']['hits'] as $hit ) {
			$product = wc_get_product( $hit['_source']['post_id'] );
			if ( ! $product || 'publish' !== $product->get_status() || 'visible' !== $product->get_catalog_visibility()
				|| ! $product->is_visible()
				|| ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) && ! $product->is_in_stock() ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Controlled submitted-global bridge, deliberately separate from the facet/count DTO.
	 *
	 * Local callers supply the server-selected expression and catalogue language explicitly.
	 * This method does not render or register a WordPress route. A hybrid window has no catalogue
	 * count and cannot populate the legacy facet/analytics DTO. The final lexical body is preserved.
	 *
	 * @param object $request    Existing query-builder request.
	 * @param string $language   Canonical catalogue language.
	 * @param string $expression Submitted Global Search Bar expression.
	 * @return array|WP_Error Public hit IDs and separate ranking metadata.
	 */
	public function search_submitted( $request, string $language, string $expression ) {
		$payload = $this->prepare_search_request( $request );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		$response = $this->client->search_submitted_products( $payload, $language, $expression );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$search = $response['search'] ?? null;
		$hybrid = is_array( $search ) && 'hybrid' === $search['mode'];
		$result = array(
			'items'        => array_map( static fn( $hit ) => array( 'post_id' => $hit['_source']['post_id'] ), $response['result']['hits']['hits'] ),
			'count'        => $hybrid ? null : $response['result']['hits']['total']['value'],
			'count_rel'    => $response['result']['hits']['total']['relation'],
			'offset'       => $payload['from'] ?? 0,
			'aggregations' => $response['result']['aggregations'],
		);
		if ( null !== $search ) {
			$result['search'] = $search;
		}
		return $result;
	}

	/**
	 * Convert Search Bar runtime policy to the dedicated bounded gateway operation.
	 *
	 * Product suggestions use the Search Bar's own fields, weights and matching modes. Fields
	 * carry `match` only when the gateway advertises `suggestion_matches_v1`. Without it, an
	 * all-Text list keeps the original wire shape, and a list with an Exact or Prefix field is
	 * refused rather than sent as Text, so an older gateway can never widen a strict field.
	 *
	 * @param string $query   Already-sanitized public query.
	 * @param array  $runtime Bounded Search Bar runtime configuration.
	 * @return array|WP_Error
	 */
	public function prepare_suggestion_request( $query, array $runtime ) {
		if ( ! is_string( $query ) ) {
			return new WP_Error( 'xfacets_gateway_invalid_suggestion_request', __( 'The gateway product-suggestion request is invalid.', 'xfacets' ) );
		}
		$query  = trim( $query );
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $query, 'UTF-8' ) : strlen( $query );
		if ( 100 < $length ) {
			return new WP_Error( 'xfacets_gateway_invalid_suggestion_request', __( 'The gateway product-suggestion request is invalid.', 'xfacets' ) );
		}
		$fields = $this->semantic_search_fields();
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$strict = false;
		foreach ( $fields as $field ) {
			$strict = $strict || XFacets_Search_Field_Registry::MATCH_TEXT !== $field['match'];
		}
		$matches_available = method_exists( $this->client, 'suggestion_matches_available' ) && $this->client->suggestion_matches_available();
		if ( $strict && ! $matches_available ) {
			return new WP_Error(
				'xfacets_gateway_suggestion_matches_unsupported',
				__( 'The managed gateway cannot apply the Search Bar matching modes to product suggestions.', 'xfacets' )
			);
		}
		if ( ! $matches_available ) {
			$fields = array_map(
				static function ( $field ) {
					unset( $field['match'] );
					return $field;
				},
				$fields
			);
		}

		$minimum = max( 1, min( 10, (int) ( $runtime['minimum_characters'] ?? 3 ) ) );
		return array(
			'query'   => $length >= $minimum ? $query : null,
			'fields'  => $fields,
			'limits'  => array(
				'products'    => max( 1, min( 10, (int) ( $runtime['product_limit'] ?? 5 ) ) ),
				'completions' => max( 1, min( 12, (int) ( $runtime['completion_limit'] ?? 6 ) ) ),
				'featured'    => max( 0, min( 8, (int) ( $runtime['featured_limit'] ?? 4 ) ) ),
			),
			'catalog' => array(
				'hide_out_of_stock' => 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ),
			),
		);
	}

	/** @return array|WP_Error */
	public function suggest( $query, array $runtime ) {
		$payload  = $this->prepare_suggestion_request( $query, $runtime );
		$language = function_exists( 'xfacets_get_current_catalog_language' ) ? xfacets_get_current_catalog_language() : null;
		return is_wp_error( $payload ) ? $payload : ( is_wp_error( $language ) ? $language : $this->client->suggest_products( $payload, $language ) );
	}

	/** Commit and persist the manifest only after every language batch succeeds. */
	public function complete_language_sync( array $context ) {
		$result = $this->client->language_sync_commit( $context['gateway_session_id'] ?? '', (int) ( $context['manifest_revision'] ?? 0 ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$ack = $this->client->acknowledge_language_manifest( (int) $context['manifest_revision'] );
		if ( is_wp_error( $ack ) ) {
			return $ack;
		}
		update_option( self::MANIFEST_OPTION, $context['language_manifest'], false );

		return true;
	}

	public function cancel_language_sync( $session_id ) {
		return $this->client->language_sync_cancel( $session_id );
	}

	/**
	 * The Search Bar's own fields as semantic suggestion descriptors. No default corpus: an
	 * empty or invalid list is an error, never the Title/Excerpt/Content defaults.
	 *
	 * @return array|WP_Error
	 */
	private function semantic_search_fields() {
		if ( null === $this->search_config_repository ) {
			$this->search_config_repository = new XFacets_Search_Config_Repository();
		}
		if ( null === $this->search_field_registry ) {
			$this->search_field_registry = new XFacets_Search_Field_Registry();
		}
		$config = $this->search_config_repository->get();
		$fields = is_array( $config ) ? ( $config['search_bar']['fields'] ?? array() ) : array();
		$mapped = $this->map_search_fields( $fields );
		if ( ! is_wp_error( $mapped ) && ! empty( $mapped ) && function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the Search Bar fields sent with a managed autosuggest request.
			 *
			 * Runs for each autosuggest request served by the managed gateway. Every returned field is
			 * validated again through the field registry; a non-array or empty result, or any invalid
			 * field, makes the request fail with `xfacets_search_bar_fields_unavailable`.
			 *
			 * @since Unknown
			 * @xfacets-stability advanced
			 * @xfacets-backend managed
			 * @xfacets-surface rest
			 * @xfacets-source-since 0.1.0 89a4a498
			 *
			 * @param array $mapped Semantic field descriptors.
			 * @param array $config Stored search configuration.
			 * @return array Semantic field descriptors.
			 */
			$mapped = apply_filters( 'xfacets_gateway_search_fields', $mapped, $config );
			$mapped = is_array( $mapped ) ? $this->map_search_fields( $mapped ) : $mapped;
		}

		return is_array( $mapped ) && ! empty( $mapped )
			? array_values( $mapped )
			: new WP_Error( 'xfacets_search_bar_fields_unavailable', __( 'The Search Bar has no valid search fields.', 'xfacets' ) );
	}

	/** @return array|WP_Error */
	private function map_search_fields( $fields ) {
		$mapped = array();
		foreach ( (array) $fields as $field ) {
			$source = is_array( $field ) ? ( $field['source'] ?? '' ) : '';
			$value  = is_array( $field ) ? ( $field['source_value'] ?? '' ) : '';
			$match  = is_array( $field ) ? ( $field['match'] ?? null ) : null;
			$valid  = $this->search_field_registry->validate( $source, $value );
			if ( ! is_wp_error( $valid ) ) {
				$valid = $this->search_field_registry->validate_match( $source, $value, $match );
			}
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$mapped[] = array(
				'source'       => (string) $source,
				'source_value' => (string) $value,
				'weight'       => (float) ( $field['weight'] ?? 1 ),
				'match'        => (string) $match,
			);
		}

		return $mapped;
	}
}
