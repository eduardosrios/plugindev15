<?php
/**
 * Access module bootstrap candidate; parent installs after source acceptance.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads only owned access services and fixed command/native interfaces.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual initialized shared services.
 */
function tqh_access_bootstrap( TQH_Plugin $plugin ): void {
	foreach ( array( 'access', 'account-links', 'access-permissions', 'access-admin' ) as $name ) {
		require_once TQH_PATH . 'includes/Access/class-tqh-' . $name . '.php';
	}
	add_action( 'tqh_register_commands', array( 'TQH_Access', 'tqh_register' ) );
	TQH_Account_Links::tqh_bootstrap( $plugin );
	TQH_Access_Permissions::tqh_bootstrap( $plugin );
	TQH_Access_Admin::tqh_bootstrap();
}
