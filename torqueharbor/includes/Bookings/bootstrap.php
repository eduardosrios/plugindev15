<?php
/**
 * Booking domain module bootstrap.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/Access/class-tqh-access.php';
require_once __DIR__ . '/class-tqh-booking-policy.php';
require_once __DIR__ . '/class-tqh-bookings.php';
require_once __DIR__ . '/class-tqh-booking-lifecycle.php';
require_once __DIR__ . '/class-tqh-booking-calendar.php';
require_once __DIR__ . '/class-tqh-booking-reschedule.php';
require_once __DIR__ . '/class-tqh-booking-admin.php';
require_once __DIR__ . '/class-tqh-booking-action-links.php';

/**
 * Registers the actual booking domain.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Shared actual services.
 * @return void
 */
function tqh_bookings_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Bookings::tqh_bootstrap( $plugin );
	TQH_Booking_Action_Links::tqh_bootstrap( $plugin );
	TQH_Booking_Admin::tqh_bootstrap( $plugin );
}
