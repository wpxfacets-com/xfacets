<?php
/**
 * Authenticated managed-index-slot assignment for the customer plugin.
 *
 * @package XFacets/Indexables
 */

namespace XFacets\Indexables;

defined( 'ABSPATH' ) || exit;

/** Validates the exact protected assignment shape and preserves its stored bytes for CAS. */
final class XFacets_Index_Slot_Assignment {

	const OPTION_NAME                    = 'xfacets_index_slot_assignment';
	const SCHEMA_VERSION                 = 1;
	const MAX_SLOTS                      = 3;
	const MAIN_SLOT                      = 1;
	const INDEX_MODE_LEGACY              = 'legacy_v1';
	const INDEX_MODE_LANGUAGE_PARTITIONS = 'language_partitions_v1';

	private int $cache_server_id;
	private int $slot;
	private int $revision;
	private string $role;
	private string $label;
	private string $product_index;
	private ?string $analytics_index;
	private bool $analytics_eligible;
	private bool $requires_full_sync;
	private string $index_mode;
	private ?int $committed_manifest_revision;

	/** @var string|null Exact stored option bytes this assignment was read from. */
	private ?string $raw = null;

	private function __construct( array $data ) {
		$this->cache_server_id             = $data['cache_server_id'];
		$this->slot                        = $data['slot'];
		$this->revision                    = $data['assignment_revision'];
		$this->role                        = $data['role'];
		$this->label                       = $data['label'];
		$this->product_index               = $data['product_index'];
		$this->analytics_index             = $data['analytics_index'];
		$this->analytics_eligible          = $data['analytics_eligible'];
		$this->requires_full_sync          = $data['requires_full_sync'];
		$this->index_mode                  = $data['index_mode'];
		$this->committed_manifest_revision = $data['committed_manifest_revision'];
	}

	/**
	 * Return the valid managed assignment, or null.
	 *
	 * Reads the stored disconnect intent and assignment together from the database, never through
	 * get_option() or the object cache, so no cached value can reopen managed use after a
	 * disconnect. Any intent row (even a corrupt one), a failed read, or an invalid assignment is
	 * null. Only an ordinary web request reuses its first read.
	 */
	public static function current(): ?self {
		$barrier = \XFacets_Index_Slot_Datastore::instance()->read_barrier();
		if ( ! $barrier['ok'] || null !== $barrier['intent'] || null === $barrier['assignment'] ) {
			return null;
		}

		$assignment = self::from_raw( $barrier['assignment'] );

		return is_wp_error( $assignment ) ? null : $assignment;
	}

	/**
	 * Validate exact stored option bytes, keeping them for a later byte-exact replacement.
	 *
	 * @return self|\WP_Error
	 */
	public static function from_raw( string $raw ) {
		$value = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Corrupt bytes are a validation result.
		if ( ! is_array( $value ) ) {
			return self::error( 'invalid_schema', 'The managed index-slot assignment schema is invalid.' );
		}
		$assignment = self::from_array( $value );
		if ( ! is_wp_error( $assignment ) ) {
			$assignment->raw = $raw;
		}

		return $assignment;
	}

	/**
	 * Replace the assignment this writer read with a refreshed one from the control plane.
	 *
	 * Only the exact stored bytes `$read` came from are replaced. After a release, a newer claim or
	 * any other change, nothing is written and the refresh is reported as stale. This can never
	 * create an assignment: only an explicit coordinated environment action does that.
	 *
	 * @return self|\WP_Error The stored assignment.
	 */
	public static function replace( self $read, self $next ) {
		if ( null === $read->raw ) {
			return self::error( 'assignment_changed', 'The managed index-slot assignment changed. Reload and try again.' );
		}
		$serialized = $next->serialized();
		$result     = \XFacets_Index_Slot_Datastore::instance()->replace( self::OPTION_NAME, $read->raw, $serialized );
		if ( ! in_array( $result, array( \XFacets_Index_Slot_Datastore::RESULT_COMMITTED, \XFacets_Index_Slot_Datastore::RESULT_ALREADY ), true ) ) {
			return self::error( 'assignment_changed', 'The managed index-slot assignment changed. Reload and try again.' );
		}

		return self::from_raw( $serialized );
	}

	/** Exact stored bytes this value was read from, or null. */
	public function raw(): ?string {
		return $this->raw;
	}

	/** Bytes that store this value. */
	public function serialized(): string {
		return serialize( $this->to_array() );
	}

	/** @return self|\WP_Error */
	public static function from_array( $payload ) {
		$keys        = array(
			'schema_version',
			'assignment_revision',
			'cache_server_id',
			'slot',
			'role',
			'label',
			'product_index',
			'analytics_index',
			'analytics_eligible',
			'requires_full_sync',
			'index_mode',
			'committed_manifest_revision',
		);
		$actual_keys = is_array( $payload ) ? array_keys( $payload ) : array();
		sort( $keys );
		sort( $actual_keys );
		if ( $keys !== $actual_keys || self::SCHEMA_VERSION !== (int) ( $payload['schema_version'] ?? 0 ) ) {
			return self::error( 'invalid_schema', 'The managed index-slot assignment schema is invalid.' );
		}

		$id       = self::positive_integer( $payload['cache_server_id'] ?? null );
		$slot     = self::slot_number( $payload['slot'] ?? null );
		$revision = self::positive_integer( $payload['assignment_revision'] ?? null );
		if ( null === $id || null === $slot || null === $revision ) {
			return self::error( 'invalid_identity', 'The managed index-slot assignment identity is invalid.' );
		}

		$is_main            = self::MAIN_SLOT === $slot;
		$expected_role      = $is_main ? 'main' : 'secondary';
		$expected_product   = self::product_index_name( $id, $slot );
		$expected_analytics = $is_main ? $expected_product . '-search-analytics-v1' : null;
		$role               = $payload['role'] ?? null;
		$product            = $payload['product_index'] ?? null;
		$analytics          = $payload['analytics_index'] ?? null;
		$eligible           = $payload['analytics_eligible'] ?? null;

		if (
			$expected_role !== $role
			|| $expected_product !== $product
			|| $expected_analytics !== $analytics
			|| $is_main !== $eligible
		) {
			return self::error( 'assignment_mismatch', 'The managed index-slot assignment does not match its server identity.' );
		}

		$label        = isset( $payload['label'] ) && is_string( $payload['label'] )
			? trim( $payload['label'] )
			: '';
		$label_length = function_exists( 'mb_strlen' ) ? mb_strlen( $label, 'UTF-8' ) : strlen( $label );
		if ( '' === $label || 80 < $label_length || 1 === preg_match( '/[\x00-\x1F\x7F]/', $label ) ) {
			return self::error( 'invalid_label', 'The managed index-slot label is invalid.' );
		}
		if ( ! is_bool( $payload['requires_full_sync'] ?? null ) ) {
			return self::error( 'invalid_sync_state', 'The managed index-slot sync state is invalid.' );
		}

		$index_mode        = ( $payload['index_mode'] ?? null );
		$manifest_revision = ( $payload['committed_manifest_revision'] ?? null );
		if ( self::INDEX_MODE_LANGUAGE_PARTITIONS !== $index_mode ) {
			return self::error( 'invalid_index_mode', 'The managed index-slot mode is invalid.' );
		}
		if ( null !== $manifest_revision ) {
			$manifest_revision = self::positive_integer( $manifest_revision );
			if ( null === $manifest_revision ) {
				return self::error( 'invalid_manifest_revision', 'The committed language manifest revision is invalid.' );
			}
		}

		return new self(
			array(
				'cache_server_id'             => $id,
				'slot'                        => $slot,
				'assignment_revision'         => $revision,
				'role'                        => $expected_role,
				'label'                       => $label,
				'product_index'               => $expected_product,
				'analytics_index'             => $expected_analytics,
				'analytics_eligible'          => $is_main,
				'requires_full_sync'          => $payload['requires_full_sync'],
				'index_mode'                  => $index_mode,
				'committed_manifest_revision' => $manifest_revision,
			)
		);
	}

	public static function product_index_name( int $cache_server_id, int $slot ): string {
		return sprintf( 'xfs-%d-slot-%d-products', $cache_server_id, $slot );
	}

	/** @return array{cache_server_id:int,slot:int}|null */
	public static function parse_managed_product_index( $name ): ?array {
		if ( ! is_string( $name ) || 1 !== preg_match( '/^xfs-([1-9][0-9]*)-slot-([123])-products$/', $name, $matches ) ) {
			return null;
		}

		return array(
			'cache_server_id' => (int) $matches[1],
			'slot'            => (int) $matches[2],
		);
	}

	public function product_index(): string {
		return $this->product_index;
	}

	public function cache_server_id(): int {
		return $this->cache_server_id;
	}

	public function revision(): int {
		return $this->revision;
	}

	public function analytics_index(): ?string {
		return $this->analytics_index;
	}

	public function slot(): int {
		return $this->slot;
	}

	public function role(): string {
		return $this->role;
	}

	public function label(): string {
		return $this->label;
	}

	public function analytics_eligible(): bool {
		return $this->analytics_eligible;
	}

	public function requires_full_sync(): bool {
		return $this->requires_full_sync;
	}

	public function index_mode(): string {
		return $this->index_mode;
	}

	public function committed_manifest_revision(): ?int {
		return $this->committed_manifest_revision;
	}

	public function uses_language_partitions(): bool {
		return self::INDEX_MODE_LANGUAGE_PARTITIONS === $this->index_mode;
	}

	/** Return the same protected assignment at a newer shared registry revision. */
	public function with_revision( int $revision ) {
		$data                        = $this->to_array();
		$data['assignment_revision'] = $revision;

		return self::from_array( $data );
	}

	/** Protected persistence representation; never pass this array to browser code. */
	public function to_array(): array {
		return array(
			'schema_version'              => self::SCHEMA_VERSION,
			'assignment_revision'         => $this->revision,
			'cache_server_id'             => $this->cache_server_id,
			'slot'                        => $this->slot,
			'role'                        => $this->role,
			'label'                       => $this->label,
			'product_index'               => $this->product_index,
			'analytics_index'             => $this->analytics_index,
			'analytics_eligible'          => $this->analytics_eligible,
			'requires_full_sync'          => $this->requires_full_sync,
			'index_mode'                  => $this->index_mode,
			'committed_manifest_revision' => $this->committed_manifest_revision,
		);
	}

	/** Browser-safe summary. Physical names and cache-server identity stay in PHP. */
	public function to_browser_array(): array {
		return array(
			'slot'                        => $this->slot,
			'role'                        => $this->role,
			'label'                       => $this->label,
			'analytics_eligible'          => $this->analytics_eligible,
			'requires_full_sync'          => $this->requires_full_sync,
			'index_mode'                  => $this->index_mode,
			'committed_manifest_revision' => $this->committed_manifest_revision,
		);
	}

	private static function positive_integer( $value ): ?int {
		if ( is_int( $value ) ) {
			return 0 < $value ? $value : null;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]*$/', $value ) ) {
			return null;
		}

		$value = (int) $value;

		return 0 < $value ? $value : null;
	}

	private static function slot_number( $value ): ?int {
		if ( is_string( $value ) && 1 === preg_match( '/^[1-3]$/', $value ) ) {
			$value = (int) $value;
		}

		return is_int( $value ) && 1 <= $value && self::MAX_SLOTS >= $value ? $value : null;
	}

	private static function error( string $suffix, string $message ): \WP_Error {
		return new \WP_Error( 'xfacets_index_slot_' . $suffix, $message );
	}
}
