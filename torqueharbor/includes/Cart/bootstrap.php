<?php
/**
 * Cart module bootstrap candidate; integration owner copies it explicitly.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads actual cart services and registers trusted lifecycle consumers.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual shared application services.
 * @return void
 */
function tqh_cart_bootstrap( TQH_Plugin $plugin ): void {
	static $tqh_loaded = false;
	if ( $tqh_loaded ) {
		return;
	}
	$tqh_loaded = true;
	require_once __DIR__ . '/class-tqh-cart.php';
	require_once __DIR__ . '/class-tqh-compound-visits.php';
	require_once __DIR__ . '/class-tqh-visit-api.php';
	require_once __DIR__ . '/class-tqh-visit-intake.php';
	require_once __DIR__ . '/class-tqh-visit-admin.php';
	require_once dirname( __DIR__ ) . '/Bookings/class-tqh-compound-booking.php';
	add_action(
		'tqh_register_commands',
		static function () use ( $plugin ): void {
			$bus = $plugin->tqh_commands();
			TQH_Cart::tqh_register( $bus );
			TQH_Compound_Visits::tqh_register( $bus );
			TQH_Compound_Booking::tqh_register( $bus );
		}
	);
	add_action( 'rest_api_init', array( 'TQH_Visit_API', 'tqh_routes' ) );
	TQH_Visit_Admin::tqh_bootstrap();
}
