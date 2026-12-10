<?php
/**
 * Scheduled retention lifecycle for per-client Search Analytics.
 *
 * @package XFacets/SearchAnalytics
 */

defined( 'ABSPATH' ) || exit;

/** Runs query-free daily cleanup metadata and bounded retries through the semantic gateway. */
final class XFacets_Search_Analytics_Lifecycle {

	const DAILY_HOOK         = 'xfacets_search_analytics_cleanup_daily';
	const RETRY_HOOK         = 'xfacets_search_analytics_cleanup_retry';
	const ACTION_GROUP       = 'xfacets-search-analytics';
	const MAX_RETRY_ATTEMPTS = 3;
	const RETRY_DELAYS       = array( 300, 1800, 7200 );

	/** @var callable */
	private $cleanup;

	/** @var callable */
	private $clock;

	/** @var callable|null */
	private $schedule;

	/** @var callable */
	private $setup;

	/** @var callable */
	private $delete;

	/** @var callable|null */
	private $unschedule;

	/** @var callable */
	private $flush_entitlement;

	private XFacets_Search_Analytics_State $state;

	public function __construct( $cleanup = null, $clock = null, $schedule = null, $state = null, $setup = null, $delete = null, $unschedule = null, $flush_entitlement = null ) {
		$this->cleanup           = is_callable( $cleanup ) ? $cleanup : static function ( string $cutoff_day ) {
			return ( new XFacets_Gateway_Search_Analytics_Adapter() )->cleanup( $cutoff_day );
		};
		$this->clock             = is_callable( $clock ) ? $clock : static function () {
			return time();
		};
		$this->schedule          = is_callable( $schedule ) ? $schedule : null;
		$this->setup             = is_callable( $setup ) ? $setup : static function () {
			return ( new XFacets_Gateway_Search_Analytics_Adapter() )->setup();
		};
		$this->delete            = is_callable( $delete ) ? $delete : static function ( bool $recreate ) {
			return ( new XFacets_Gateway_Search_Analytics_Adapter() )->delete( $recreate );
		};
		$this->unschedule        = is_callable( $unschedule ) ? $unschedule : null;
		$this->flush_entitlement = is_callable( $flush_entitlement ) ? $flush_entitlement : static function () {
			( new XFacets_Gateway_Client() )->flush_entitlement();
		};
		$this->state             = $state instanceof XFacets_Search_Analytics_State
			? $state
			: new XFacets_Search_Analytics_State();
	}

	/** Prepare and verify remote storage before exposing collection as enabled locally. */
	public function enable() {
		$result = ( $this->setup )();
		$now    = self::timestamp( ( $this->clock )() );
		if ( is_wp_error( $result ) ) {
			$this->record_failure( $result, $now );
			return $result;
		}

		$state = $this->state->update(
			array(
				'enabled'             => true,
				'enabled_at_gmt'      => $now,
				'notice_version'      => XFacets_Search_Analytics_State::NOTICE_VERSION,
				'last_success_at_gmt' => $now,
				'last_error_code'     => '',
				'last_error_at_gmt'   => '',
			)
		);
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		self::ensure_scheduled();

		return $state;
	}

	/** Stop new collection locally before performing any later remote lifecycle work. */
	public function disable() {
		$now   = self::timestamp( ( $this->clock )() );
		$state = $this->state->update(
			array(
				'enabled'         => false,
				'disabled_at_gmt' => $now,
			)
		);
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		( $this->flush_entitlement )();
		$this->unschedule_all();

		return $state;
	}

	/**
	 * Stop collection before connection or license credentials are removed.
	 *
	 * This is deliberately local and non-destructive. Immediate remote removal remains the
	 * separately confirmed delete-now action while the managed endpoint is still reachable.
	 */
	public function disconnect() {
		$now     = self::timestamp( ( $this->clock )() );
		$current = $this->state->get();
		$changes = array(
			'enabled'                => false,
			'last_disconnect_at_gmt' => $now,
		);
		if ( true === $current['enabled'] ) {
			$changes['disabled_at_gmt'] = $now;
		}

		$state = $this->state->update( $changes );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		( $this->flush_entitlement )();
		$this->unschedule_all();

		return $state;
	}

	/** Delete exact remote analytics data, recreating verified empty storage only when still enabled. */
	public function delete_now() {
		$enabled = $this->state->is_enabled();
		$result  = ( $this->delete )( $enabled );
		$now     = self::timestamp( ( $this->clock )() );
		if ( is_wp_error( $result ) ) {
			$this->record_failure( $result, $now );
			return $result;
		}

		$state = $this->state->update(
			array(
				'last_delete_at_gmt'  => $now,
				'last_success_at_gmt' => $now,
				'last_error_code'     => '',
				'last_error_at_gmt'   => '',
			)
		);
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		if ( $enabled ) {
			self::ensure_scheduled();
		}

		return $state;
	}

	public static function init(): void {
		add_action( 'action_scheduler_init', array( __CLASS__, 'ensure_scheduled' ) );
		add_action( self::DAILY_HOOK, array( __CLASS__, 'run_daily' ) );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'run_retry' ), 10, 2 );
	}

	/** Schedule no work until collection has been explicitly enabled. */
	public static function ensure_scheduled(): void {
		if ( ! ( new XFacets_Search_Analytics_State() )->is_enabled()
			|| ! function_exists( 'as_has_scheduled_action' )
			|| ! function_exists( 'as_schedule_recurring_action' )
			|| as_has_scheduled_action( self::DAILY_HOOK, array(), self::ACTION_GROUP )
		) {
			return;
		}

		as_schedule_recurring_action(
			time() + HOUR_IN_SECONDS,
			DAY_IN_SECONDS,
			self::DAILY_HOOK,
			array(),
			self::ACTION_GROUP,
			true
		);
	}

	public static function run_daily(): void {
		$lifecycle = new self();
		if ( ! $lifecycle->state->is_enabled() ) {
			return;
		}

		$lifecycle->execute( self::cutoff_day( ( $lifecycle->clock )() ), 0 );
	}

	public static function run_retry( $cutoff_day, $attempt ): void {
		$lifecycle = new self();
		if ( ! $lifecycle->state->is_enabled() ) {
			return;
		}

		$lifecycle->execute( is_string( $cutoff_day ) ? $cutoff_day : '', (int) $attempt );
	}

	/** @return array|WP_Error */
	public function execute( string $cutoff_day, int $attempt = 0 ) {
		if ( ! self::valid_day( $cutoff_day ) || 0 > $attempt || self::MAX_RETRY_ATTEMPTS < $attempt ) {
			return new WP_Error(
				'xfacets_search_analytics_invalid_cleanup_job',
				__( 'The Search Analytics cleanup job metadata is invalid.', 'xfacets' )
			);
		}

		$result = ( $this->cleanup )( $cutoff_day );
		$now    = self::timestamp( ( $this->clock )() );
		if ( ! is_wp_error( $result ) ) {
			$this->state->update(
				array(
					'last_cleanup_at_gmt' => $now,
					'last_success_at_gmt' => $now,
					'last_error_code'     => '',
					'last_error_at_gmt'   => '',
				)
			);

			return $result;
		}

		$this->state->update(
			array(
				'last_error_code'   => $result->get_error_code(),
				'last_error_at_gmt' => $now,
			)
		);
		if ( $attempt < self::MAX_RETRY_ATTEMPTS && $this->is_retryable( $result ) ) {
			$this->schedule_retry( $cutoff_day, $attempt + 1 );
		}

		return $result;
	}

	public static function cutoff_day( $timestamp ): string {
		if ( ! is_int( $timestamp ) || 0 > $timestamp ) {
			return '';
		}
		$today = ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( new DateTimeZone( 'UTC' ) );

		return $today->setTime( 0, 0 )
			->modify( '-' . ( XFacets_Search_Analytics_State::RETENTION_DAYS - 1 ) . ' days' )
			->format( 'Y-m-d' );
	}

	private function schedule_retry( string $cutoff_day, int $attempt ): void {
		$delay = self::RETRY_DELAYS[ $attempt - 1 ] ?? null;
		if ( ! is_int( $delay ) ) {
			return;
		}
		$args = array( $cutoff_day, $attempt );
		$at   = ( $this->clock )() + $delay;

		if ( $this->schedule ) {
			( $this->schedule )( $at, self::RETRY_HOOK, $args, self::ACTION_GROUP, true );
		} elseif ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $at, self::RETRY_HOOK, $args, self::ACTION_GROUP, true );
		}
	}

	private function unschedule_all(): void {
		if ( $this->unschedule ) {
			( $this->unschedule )( '', array(), self::ACTION_GROUP );
		} elseif ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::ACTION_GROUP );
		}
	}

	private function record_failure( WP_Error $error, string $now ): void {
		$this->state->update(
			array(
				'last_error_code'   => $error->get_error_code(),
				'last_error_at_gmt' => $now,
			)
		);
	}

	private function is_retryable( WP_Error $error ): bool {
		$code   = $error->get_error_code();
		$data   = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;

		return in_array(
			$code,
			array( 'xfacets_gateway_transport_failed', 'xfacets_gateway_service_unavailable' ),
			true
		) || ( 'xfacets_gateway_request_failed' === $code && ( 429 === $status || 500 <= $status ) );
	}

	private static function valid_day( string $value ): bool {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return false;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new DateTimeZone( 'UTC' ) );

		return false !== $date && $date->format( 'Y-m-d' ) === $value;
	}

	private static function timestamp( $timestamp ): string {
		return is_int( $timestamp ) && 0 <= $timestamp ? gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) : '';
	}
}

XFacets_Search_Analytics_Lifecycle::init();
