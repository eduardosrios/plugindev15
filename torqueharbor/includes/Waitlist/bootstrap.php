<?php
/**
 * Waitlist module bootstrap candidate; integration owner copies it explicitly.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads actual waitlist services and registers trusted lifecycle consumers.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual shared application services.
 * @return void
 */
function tqh_waitlist_bootstrap( TQH_Plugin $plugin ): void {
	static $tqh_loaded = false;
	if ( $tqh_loaded ) {
		return;
	}
	$tqh_loaded = true;
	require_once __DIR__ . '/class-tqh-waitlist.php';
	add_action(
		'tqh_register_commands',
		static function ( TQH_Command_Bus $bus ): void {
			TQH_Waitlist::tqh_register( $bus );
			TQH_Bookings::tqh_register_state_consumer( array( 'TQH_Waitlist', 'tqh_booking_changed_in_unit' ) );
		}
	);
	add_action(
		'tqh_notifications_ready',
		static function (): void {
			TQH_Notifications::tqh_register_event( 'waitlist.offer', array( 'TQH_Waitlist', 'tqh_resolve_offer' ) );
			TQH_Notifications::tqh_register_event( 'waitlist.vacancy', array( 'TQH_Waitlist', 'tqh_resolve_vacancy' ) );
		}
	);
	add_action(
		'init',
		static function (): void {
			if ( ! wp_next_scheduled( 'tqh_waitlist_expire' ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'tqh_waitlist_expire' );
			}
		},
		12
	);
	add_action(
		'tqh_waitlist_expire',
		static function () use ( $plugin ): void {
			$plugin->tqh_commands()->tqh_execute( 'waitlist.expire', array(), TQH_Actor::tqh_system( 'waitlist.expire' ), 'waitlist.expire.' . gmdate( 'YmdH' ) );
		}
	);
}
