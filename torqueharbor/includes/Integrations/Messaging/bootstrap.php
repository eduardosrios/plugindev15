<?php
/**
 * Explicit selected direct messaging module bootstrap; parent integrates after acceptance.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads owned messaging contracts and registers lifecycle callbacks outside transactions.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Initialized shared services.
 */
function tqh_messaging_bootstrap( TQH_Plugin $plugin ): void {
	$directory = TQH_PATH . 'includes/Integrations/Messaging/';
	foreach ( array( 'settings.php', 'transport.php', 'class-tqh-messaging.php', 'api.php', 'callbacks.php', 'history.php' ) as $file ) {
		require_once $directory . $file; }
	TQH_Messaging::tqh_bootstrap( $plugin );
	add_action( 'rest_api_init', 'tqh_messaging_register_routes' );
	add_filter( 'rest_pre_serve_request', 'tqh_messaging_serve_challenge', 10, 4 );
}
