<?php
/**
 * Direct payment adapters and authenticated callback entry point.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers translated account fields after WordPress initializes translations.
 *
 * @since 1.0.0
 */
function tqh_payments_schedule_settings(): void {
	if ( did_action( 'init' ) ) {
		tqh_payments_register_settings();
		return;
	}
	add_action( 'init', 'tqh_payments_register_settings', 5 );
}

/**
 * Loads the selected payment transports without initiating network requests.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Existing plugin service container.
 */
function tqh_payments_bootstrap( TQH_Plugin $plugin ): void {
	static $tqh_loaded = false;
	if ( $tqh_loaded ) {
		return;
	}
	$tqh_loaded = true;
	foreach ( array( 'common', 'settings', 'stripe', 'paypal', 'authorize-net', 'square', 'webhooks' ) as $tqh_file ) {
		require_once __DIR__ . '/' . $tqh_file . '.php';
	}
	add_action(
		'tqh_admin_ready',
		static function ( TQH_Plugin $ready_plugin ) use ( $plugin ): void {
			if ( $ready_plugin === $plugin ) {
				tqh_payments_schedule_settings();
			}
		}
	);
	if ( did_action( 'tqh_admin_ready' ) ) {
		tqh_payments_schedule_settings();
	}
	add_action( 'rest_api_init', 'tqh_payments_register_routes' );
}
