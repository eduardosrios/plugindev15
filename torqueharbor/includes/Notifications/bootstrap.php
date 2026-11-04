<?php
/**
 * Durable notifications and current-state domain event integration.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads trusted notification services and registers their actual lifecycle hooks.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Initialized shared service container.
 */
function tqh_notifications_bootstrap( TQH_Plugin $plugin ): void {
	static $tqh_loaded = false;
	if ( $tqh_loaded ) {
		return;
	}
	$tqh_loaded = true;
	foreach ( array( 'functions', 'class-tqh-notifications', 'settings', 'class-tqh-notification-verification' ) as $tqh_file ) {
		require_once __DIR__ . '/' . $tqh_file . '.php';
	}
	TQH_Notifications::tqh_bootstrap( $plugin );
	TQH_Notification_Verification::tqh_bootstrap();
	require_once __DIR__ . '/Domain/bootstrap.php';
	tqh_notification_domain_bootstrap( $plugin );
	add_action( 'init', 'tqh_notifications_register_settings', 6 );
	add_action(
		'init',
		static function () use ( $plugin ): void {
			do_action( 'tqh_notifications_ready', $plugin );
		},
		10
	);
}
