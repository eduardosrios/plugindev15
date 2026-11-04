<?php
/**
 * Current-domain notification bootstrap candidate for explicit integration.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads owned current-domain consumers without delivering during bootstrap.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual shared services.
 */
function tqh_notification_domain_bootstrap( TQH_Plugin $plugin ): void {
	static $tqh_loaded = false;
	if ( $tqh_loaded ) {
		return;
	}
	$tqh_loaded = true;
	$directory  = TQH_PATH . 'includes/Notifications/Domain/';
	foreach ( array( 'values', 'policy', 'model', 'intents', 'settings' ) as $part ) {
		require_once $directory . 'class-tqh-domain-notification-' . $part . '.php';
	}
	require_once $directory . 'class-tqh-domain-notifications.php';
	$manager = static fn( array $payload, TQH_Actor $actor ): bool => $actor->tqh_can( 'tqh_manage_settings' );
	$plugin->tqh_commands()->tqh_register( 'notifications.service.save', array( 'TQH_Domain_Notification_Policy', 'tqh_save' ), $manager );
	$plugin->tqh_commands()->tqh_register( 'notifications.domain.scan', array( 'TQH_Domain_Notification_Intents', 'tqh_scan' ), array( 'TQH_Domain_Notification_Intents', 'tqh_authorize_scan' ) );
	add_action( 'init', array( 'TQH_Domain_Notification_Settings', 'tqh_register' ), 6 );
	add_action( 'init', array( 'TQH_Domain_Notifications', 'tqh_routes' ), 9 );
	add_action( 'tqh_notifications_ready', array( 'TQH_Domain_Notifications', 'tqh_register_events' ), 20 );
	add_action( 'init', array( 'TQH_Domain_Notifications', 'tqh_schedule' ), 21 );
	add_action( 'tqh_domain_notifications_scan', array( 'TQH_Domain_Notifications', 'tqh_run' ) );
	add_action( 'tqh_domain_notifications_continue', array( 'TQH_Domain_Notifications', 'tqh_run' ) );
	register_deactivation_hook( TQH_FILE, array( 'TQH_Domain_Notifications', 'tqh_deactivate' ) );
}
