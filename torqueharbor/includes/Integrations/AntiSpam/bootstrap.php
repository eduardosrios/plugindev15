<?php
/**
 * Actual configured challenge verification bootstrap.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads explicit owned source; the parent installs this as AntiSpam/bootstrap.php.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual shared services, retained for module convention.
 */
function tqh_antispam_bootstrap( TQH_Plugin $plugin ): void {
	if ( ! $plugin->tqh_commands() instanceof TQH_Command_Bus ) {
		return;
	}
	require_once dirname( __DIR__ ) . '/Marketing/settings.php';
	require_once __DIR__ . '/verification.php';
	tqh_d18_bootstrap_common();
}
