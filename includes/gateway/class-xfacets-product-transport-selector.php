<?php
/**
 * Gateway-only boundary for every product-index transport operation.
 *
 * @package XFacets/Gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps every managed Elasticsearch operation behind the scoped gateway contract.
 *
 * Product search may provide bounded Query DSL, while every write and suggestion operation keeps
 * its dedicated typed contract. No URL, credential, physical target, or arbitrary Elasticsearch
 * operation can cross this boundary.
 */
final class XFacets_Product_Transport_Selector {

	const GATEWAY            = 'gateway';
	const GATEWAY_BATCH_SIZE = 50;

	/** @var XFacets_Gateway_Client */
	private $gateway_client;

	/** @var XFacets_Gateway_Product_Adapter */
	private $gateway_adapter;

	/** @var array|WP_Error|null */
	private $gateway_status;

	/** @var bool */
	private $gateway_status_loaded = false;

	public function __construct( $gateway_client, $gateway_adapter ) {
		$this->gateway_client  = $gateway_client;
		$this->gateway_adapter = $gateway_adapter;
	}

	public function mode(): string {
		return self::GATEWAY;
	}

	public function uses_gateway(): bool {
		return true;
	}

	/** Whether the selected transport can satisfy the Search Bar presentation contract. */
	public function supports_suggestions(): bool {
		return method_exists( $this->gateway_client, 'suggestions_available' )
			&& $this->gateway_client->suggestions_available();
	}

	/** @return array|WP_Error */
	public function suggest( $query, array $runtime ) {
		if ( ! $this->supports_suggestions() ) {
			return new WP_Error(
				'xfacets_gateway_suggestions_unavailable',
				__( 'Product suggestions are not available through the managed gateway.', 'xfacets' )
			);
		}

		return $this->gateway_adapter->suggest( $query, $runtime );
	}

	/** @return mixed */
	public function prepare_full_sync( $indexable ) {
		return $this->gateway_adapter->start_sync();
	}

	/** @return mixed */
	public function index_items( $indexable, array $item_ids ) {
		$result     = array(
			'errors' => false,
			'items'  => array(),
		);
		$has_chunks = false;
		foreach ( array_chunk( $item_ids, self::GATEWAY_BATCH_SIZE ) as $chunk ) {
			$has_chunks   = true;
			$chunk_result = $this->gateway_adapter->index_items( $indexable, $chunk );
			if ( is_wp_error( $chunk_result ) || false === $chunk_result ) {
				$result = $chunk_result;
				break;
			}
			$result['errors'] = ! empty( $result['errors'] ) || ! empty( $chunk_result['errors'] );
			$result['items']  = array_merge( $result['items'], $chunk_result['items'] ?? array() );
		}
		$this->forget_status();

		return $has_chunks ? $result : false;
	}

	/** Finalize one staged language manifest after every batch has succeeded. */
	public function complete_full_sync( array $context ) {
		$result = $this->gateway_adapter->complete_language_sync( $context );
		$this->forget_status();

		return $result;
	}

	public function cancel_full_sync( $session_id ) {
		return $this->gateway_adapter->cancel_language_sync( $session_id );
	}

	/** @return mixed */
	public function delete_items( array $item_ids ) {
		$result = true;
		foreach ( array_chunk( $item_ids, self::GATEWAY_BATCH_SIZE ) as $chunk ) {
			$result = $this->gateway_adapter->delete_items( $chunk );
			if ( is_wp_error( $result ) || ! $result ) {
				break;
			}
		}
		$this->forget_status();

		return $result;
	}

	/** @return mixed */
	public function search( $request ) {
		// The Search Bar uses `suggest()` because this generic operation intentionally returns IDs.
		if ( 'ids' !== (string) ( $request->fields ?? '' ) ) {
			return new WP_Error(
				'xfacets_gateway_search_operation_unsupported',
				__( 'This product search operation is not available through the managed gateway.', 'xfacets' )
			);
		}

		return $this->gateway_adapter->search( $request );
	}

	/** Deploy one typed language payload without exposing a direct transport seam. */
	public function deploy_language_synonyms( $language, $revision, array $rules ) {
		return $this->gateway_adapter->deploy_synonyms( $language, $revision, $rules );
	}

	/**
	 * Return the active product transport's connection state in the existing admin shape.
	 *
	 * @return array
	 */
	public function check_connection( $force = false ) {
		if ( $force ) {
			$this->gateway_client->flush_entitlement();
			$this->forget_status();
		}
		$status = $this->gateway_status();
		if ( is_wp_error( $status ) ) {
			return array(
				'ok'      => false,
				'code'    => $status->get_error_code(),
				'message' => $status->get_error_message(),
			);
		}

		return array(
			'ok'      => true,
			'code'    => '',
			'message' => '',
		);
	}

	/** @return array|null */
	public function cached_connection_status() {
		if ( ! $this->gateway_status_loaded ) {
			return null;
		}

		return is_wp_error( $this->gateway_status )
			? array(
				'ok'      => false,
				'code'    => $this->gateway_status->get_error_code(),
				'message' => $this->gateway_status->get_error_message(),
			)
			: array(
				'ok'      => true,
				'code'    => '',
				'message' => '',
			);
	}

	/** @return int|false */
	public function indexed_count() {
		$status = $this->gateway_status();

		return is_wp_error( $status ) ? false : (int) $status['products']['document_count'];
	}

	public function forget_status(): void {
		$this->gateway_status        = null;
		$this->gateway_status_loaded = false;
	}

	/** Convert the strict semantic index result to the sync engine's failure summary. */
	public function extract_index_errors( $response ): array {
		if ( ! is_array( $response ) || empty( $response['errors'] ) || ! is_array( $response['items'] ?? null ) ) {
			return array();
		}

		$failed = array();
		foreach ( $response['items'] as $item ) {
			if ( ! is_array( $item ) || ! is_array( $item['error'] ?? null ) ) {
				continue;
			}
			$failed[] = array(
				'id'     => $item['id'],
				'type'   => $item['error']['code'],
				'reason' => $item['error']['message'],
			);
		}

		return $failed;
	}

	/** Clear managed entitlement and status caches. */
	public function flush_connection_cache(): void {
		$this->gateway_client->flush_entitlement();
		$this->forget_status();
	}

	/** @return array|WP_Error */
	private function gateway_status() {
		if ( ! $this->gateway_status_loaded ) {
			$this->gateway_status        = $this->gateway_client->status();
			$this->gateway_status_loaded = true;
		}

		return $this->gateway_status;
	}
}
