<?php
/**
 * Estimate module bootstrap.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers exact revision approval without sending notifications during bootstrap.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual installation services.
 */
function tqh_estimates_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Data::tqh_require( $plugin instanceof TQH_Plugin );
	require_once __DIR__ . '/class-tqh-estimates.php';
	require_once __DIR__ . '/class-tqh-estimate-api.php';
	require_once __DIR__ . '/functions.php';
	add_action( 'tqh_register_commands', array( 'TQH_Estimates', 'tqh_register' ) );
	add_action( 'rest_api_init', array( 'TQH_Estimate_API', 'tqh_routes' ) );
}
