<?php
/**
 * Activation, retention and deletion for Popular Facets (category facet usage).
 *
 * @package XFacets/FacetUsage
 */

defined( 'ABSPATH' ) || exit;

/**
 * Local and available on every plan: it depends on no managed environment, agreement or gateway.
 *
 * Off by default. The merchant turns collection on with an explicit disclosure confirmation and
 * off again at any time; turning it off keeps the stored data. The switch starts collection:
 * no consent tool is required, and the merchant owns the site's cookie notice. A consent
 * integration that refuses a visitor still stops collection for that visitor.
 *
 * Retention does not depend on the switch. The daily cleanup keeps running after collection was
 * turned off, and the admin report runs it when the scheduled job is late.
 */
final class XFacets_Facet_Usage_Lifecycle {

	const CLEANUP_HOOK = 'xfacets_facet_usage_cleanup_daily';
	const ACTION_GROUP = 'xfacets-facet-usage';
	// Scheduled by the retired managed implementation; removed by the schema 4 migration.
	const LEGACY_HOOKS = array( 'xfacets_facet_usage_maintain_daily', 'xfacets_facet_usage_maintain_retry' );
	const LATE_AFTER   = 129600; // 36 hours.

	private XFacets_Facet_Usage_Store $store;

	private XFacets_Facet_Usage_State $state;

	/** @var callable(): int */
	private $clock;

	public function __construct( ?XFacets_Facet_Usage_Store $store = null, ?XFacets_Facet_Usage_State $state = null, ?callable $clock = null ) {
		$this->store = $store ?: new XFacets_Facet_Usage_Store();
		$this->state = $state ?: new XFacets_Facet_Usage_State();
		$this->clock = $clock ?: 'time';
	}

	/**
	 * Turn collection on for this site address. Never a side effect of another action.
	 *
	 * @return array|WP_Error The stored state.
	 */
	public function enable( string $confirmation ) {
		if ( XFacets_Facet_Usage_State::DISCLOSURE_CONFIRMATION !== $confirmation ) {
			return new WP_Error( 'xfacets_facet_usage_disclosure_required', __( 'Review and confirm the Popular Facets notice before enabling collection.', 'xfacets' ) );
		}
		if ( ! XFacets_Facet_Usage_Store::ready() ) {
			$installed = XFacets_Facet_Usage_Store::install();
			if ( is_wp_error( $installed ) ) {
				return $installed;
			}
		}
		$origin = XFacets_Facet_Usage_State::current_origin();
		if ( '' === $origin ) {
			return new WP_Error( 'xfacets_facet_usage_unknown_origin', __( 'The site address could not be determined.', 'xfacets' ) );
		}

		$now   = (int) ( $this->clock )();
		$state = $this->state->update(
			array(
				'enabled'         => true,
				'notice_version'  => XFacets_Facet_Usage_State::NOTICE_VERSION,
				'origin'          => $origin,
				'enabled_at_gmt'  => self::timestamp( $now ),
				'disabled_at_gmt' => '',
			)
		);
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		// Collection starts mid-day: the day is active, and only partly covered.
		$this->store->mark_active_day( $now );
		$this->store->flag_partial( $now );
		self::ensure_scheduled();

		return $state;
	}

	/** Stop collection at once; stored data stays until retention or deletion. @return array|WP_Error */
	public function disable() {
		$now     = (int) ( $this->clock )();
		$enabled = $this->state->is_enabled();
		$state   = $this->state->update(
			array(
				'enabled'         => false,
				'disabled_at_gmt' => self::timestamp( $now ),
			)
		);
		if ( ! is_wp_error( $state ) && $enabled && XFacets_Facet_Usage_Store::ready() ) {
			$this->store->flag_partial( $now );
		}

		return $state;
	}

	/** Delete every stored mark, aggregate and revision. @return array|WP_Error */
	public function delete_now() {
		$now = (int) ( $this->clock )();
		if ( XFacets_Facet_Usage_Store::ready() ) {
			$deleted = $this->store->delete_all();
			if ( is_wp_error( $deleted ) ) {
				return $deleted;
			}
			if ( $this->state->is_enabled() ) {
				$this->store->mark_active_day( $now );
				$this->store->flag_partial( $now );
			}
		}

		return $this->state->update( array( 'last_delete_at_gmt' => self::timestamp( $now ) ) );
	}

	/**
	 * Apply retention. Idempotent and bounded; an incomplete pass is finished by the next run.
	 *
	 * @return array|WP_Error
	 */
	public function cleanup() {
		if ( ! XFacets_Facet_Usage_Store::ready() ) {
			return new WP_Error( 'xfacets_facet_usage_not_installed', __( 'The Popular Facets tables do not exist.', 'xfacets' ) );
		}
		$now    = (int) ( $this->clock )();
		$result = $this->store->cleanup( $now );
		if ( $this->state->is_enabled() ) {
			$this->store->mark_active_day( $now );
		}
		$this->state->update( array( 'last_cleanup_at_gmt' => self::timestamp( $now ) ) );

		return $result;
	}

	/** Run the cleanup from an admin request when the scheduled job is more than 36 hours late. */
	public function cleanup_if_late(): void {
		$state = $this->state->get();
		if ( '' === $state['enabled_at_gmt'] ) {
			return;
		}
		$last = '' === $state['last_cleanup_at_gmt'] ? 0 : (int) strtotime( $state['last_cleanup_at_gmt'] );
		if ( (int) ( $this->clock )() - $last > self::LATE_AFTER ) {
			$this->cleanup();
		}
	}

	public static function init(): void {
		add_action( 'action_scheduler_init', array( __CLASS__, 'ensure_scheduled' ) );
		add_action( self::CLEANUP_HOOK, array( __CLASS__, 'run_daily' ) );
	}

	/** Schedule the daily cleanup once collection has ever been enabled here. */
	public static function ensure_scheduled(): void {
		if ( '' === ( new XFacets_Facet_Usage_State() )->get()['enabled_at_gmt']
			|| ! function_exists( 'as_has_scheduled_action' )
			|| ! function_exists( 'as_schedule_recurring_action' )
			|| as_has_scheduled_action( self::CLEANUP_HOOK, array(), self::ACTION_GROUP )
		) {
			return;
		}

		as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::CLEANUP_HOOK, array(), self::ACTION_GROUP, true );
	}

	public static function run_daily(): void {
		( new self() )->cleanup();
	}

	/** Remove the retired managed implementation's scheduled actions. */
	public static function unschedule_legacy(): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		foreach ( self::LEGACY_HOOKS as $hook ) {
			as_unschedule_all_actions( $hook, array(), self::ACTION_GROUP );
		}
	}

	private static function timestamp( int $timestamp ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}
}
