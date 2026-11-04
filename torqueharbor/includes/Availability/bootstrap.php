<?php
/**
 * Authoritative availability module bootstrap.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-availability-calendar.php';
require_once __DIR__ . '/class-tqh-availability-capacity.php';
require_once __DIR__ . '/class-tqh-availability-planner.php';
require_once __DIR__ . '/class-tqh-reservations.php';
require_once __DIR__ . '/class-tqh-availability.php';
require_once __DIR__ . '/class-tqh-available-slots.php';
require_once __DIR__ . '/settings.php';

/**
 * Connects actual quote checks and guarded reservation expiration.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Initialized plugin services.
 * @return void
 */
function tqh_availability_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Availability::tqh_bootstrap( $plugin );
	add_action( 'init', 'tqh_availability_register_tools' );
	add_action( 'tqh_admin_render_tools', 'tqh_availability_render_expiry' );
}
