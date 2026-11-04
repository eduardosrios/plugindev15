<?php
/**
 * Maintenance module bootstrap candidate, copied by the integration owner only.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads owned maintenance services without inventing domain producers.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual installation services.
 */
function tqh_maintenance_bootstrap( TQH_Plugin $plugin ): void {
	static $tqh_loaded = false;
	if ( $tqh_loaded ) {
		return;
	}
	$tqh_loaded = true;
	$tqh_path   = __DIR__ . '/';
	require_once $tqh_path . 'class-tqh-maintenance-values.php';
	require_once $tqh_path . 'class-tqh-maintenance.php';
	require_once $tqh_path . 'class-tqh-maintenance-completion.php';
	require_once $tqh_path . 'class-tqh-maintenance-reminders.php';
	require_once $tqh_path . 'class-tqh-maintenance-admin.php';
	TQH_Maintenance::tqh_bootstrap( $plugin );
	TQH_Maintenance_Admin::tqh_bootstrap( $plugin );
}
