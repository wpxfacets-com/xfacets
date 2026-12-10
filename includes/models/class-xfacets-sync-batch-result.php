<?php
/**
 * Result of one reindex batch.
 *
 * @package XFacets/Models
 */

namespace XFacets\Models;

defined( 'ABSPATH' ) || exit;

/**
 * What the indexing engine reports back after advancing a reindex by one batch.
 *
 * `XFacets_Indexer_Controller::sync_next_batch_to_cache_server()` used to return the raw
 * Elasticsearch `_bulk` response — or `false`, or a `WP_Error` — and every driver then re-read the
 * session separately to work out what had actually happened. That left the interesting numbers
 * (how many items failed, and why) buried in a vendor-shaped payload that only the wp-admin
 * driver knew how to read, and it is the reason the engine ended up composing translated status
 * strings that a CLI driver has no use for.
 *
 * This carries the same information in a shape both drivers can render for their own audience:
 * wp-admin translates it, the CLI prints it in English, and neither has to understand
 * Elasticsearch's bulk API.
 *
 * @since 1.0.0
 */
final class XFacets_Sync_Batch_Result {

	/**
	 * Items attempted in this batch. Zero means the session had nothing left to do.
	 *
	 * @var int
	 */
	public $processed = 0;

	/**
	 * Items indexed successfully in this batch.
	 *
	 * @var int
	 */
	public $succeeded = 0;

	/**
	 * Items that failed in this batch.
	 *
	 * @var int
	 */
	public $failed = 0;

	/**
	 * Failure descriptions from this batch only — the session's running total lives in the sync
	 * log. Untranslated: these are Elasticsearch's own messages plus the product ID.
	 *
	 * @var string[]
	 */
	public $errors = array();

	/**
	 * Items refused because the plan's indexed-product entitlement is already used up.
	 *
	 * Distinct from `failed` on purpose: nothing went wrong, the site is simply at its limit.
	 * Reporting these as failures would send someone debugging Elasticsearch when the answer is
	 * a subscription. Only incremental syncs can produce this.
	 *
	 * @var int
	 */
	public $blocked = 0;

	/**
	 * Session offset after this batch.
	 *
	 * @var int
	 */
	public $offset = 0;

	/**
	 * Total items the session expects to process.
	 *
	 * @var int
	 */
	public $total = 0;

	/**
	 * Whether the session finished with this batch.
	 *
	 * @var bool
	 */
	public $done = false;

	/**
	 * Wall-clock seconds this batch took. Feeds the adaptive lock TTL and the CLI's progress
	 * estimate.
	 *
	 * @var float
	 */
	public $duration = 0.0;

	/**
	 * @param array $args Any subset of the public properties.
	 */
	public function __construct( array $args = array() ) {
		foreach ( $args as $key => $value ) {
			if ( property_exists( $this, $key ) ) {
				$this->$key = $value;
			}
		}
	}

	/**
	 * Whether anything failed in this batch.
	 *
	 * @return bool
	 */
	public function has_failures() {
		return $this->failed > 0;
	}

	/**
	 * Array form, for JSON responses and `WP_CLI\Utils\format_items()`.
	 *
	 * @return array
	 */
	public function to_array() {
		return array(
			'processed' => (int) $this->processed,
			'succeeded' => (int) $this->succeeded,
			'failed'    => (int) $this->failed,
			'blocked'   => (int) $this->blocked,
			'errors'    => array_values( (array) $this->errors ),
			'offset'    => (int) $this->offset,
			'total'     => (int) $this->total,
			'done'      => (bool) $this->done,
			'duration'  => (float) $this->duration,
		);
	}
}
