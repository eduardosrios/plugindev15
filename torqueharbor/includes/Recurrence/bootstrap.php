<?php
/**
 * Recurrence module bootstrap candidate; integration owner copies it explicitly.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads actual recurrence services and registers trusted lifecycle consumers.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual shared application services.
 * @return void
 */
function tqh_recurrence_bootstrap( TQH_Plugin $plugin ): void {
	static $tqh_loaded = false;
	if ( $tqh_loaded ) {
		return;
	}
	$tqh_loaded = true;
	require_once __DIR__ . '/class-tqh-recurrence-calendar.php';
	require_once __DIR__ . '/class-tqh-recurrence.php';
	add_action(
		'tqh_register_commands',
		static function () use ( $plugin ): void {
			TQH_Recurrence::tqh_register( $plugin->tqh_commands() );
		}
	);
}
