<?php
/**
 * Vehicle domain bootstrap.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-tqh-vehicles.php';

/**
 * Loads the actual individual-vehicle module.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Initialized shared services.
 */
function tqh_vehicles_bootstrap( TQH_Plugin $plugin ) {
	TQH_Vehicles::tqh_bootstrap( $plugin );
}
