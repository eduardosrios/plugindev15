<?php
/**
 * Selected email transports using WordPress-provided HTTP and PHPMailer APIs.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads mail adapters and schedules translated settings registration.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Shared service container.
 */
function tqh_mail_bootstrap( TQH_Plugin $plugin ): void {
	static $tqh_loaded = false;
	if ( $tqh_loaded ) {
		return;
	}
	$tqh_loaded = true;
	foreach ( array( 'settings', 'transport' ) as $tqh_file ) {
		require_once __DIR__ . '/' . $tqh_file . '.php';
	}
	add_action(
		'init',
		static function () use ( $plugin ): void {
			if ( tqh_plugin() === $plugin ) {
				tqh_mail_register_settings();
			}
		},
		5
	);
	if ( did_action( 'init' ) ) {
		tqh_mail_register_settings();
	}
}
