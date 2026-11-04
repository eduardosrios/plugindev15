<?php
/**
 * Explicit verified Facebook account access bootstrap.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads explicit owned source; the parent installs this as Identity/bootstrap.php.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual shared services.
 */
function tqh_identity_bootstrap( TQH_Plugin $plugin ): void {
	require_once dirname( __DIR__ ) . '/Marketing/settings.php';
	foreach ( array( 'class-tqh-facebook.php', 'protocol.php', 'controls.php' ) as $file ) {
		require_once __DIR__ . '/' . $file;
	}
	tqh_d18_bootstrap_common();
	TQH_Facebook::tqh_bootstrap( $plugin );
}
