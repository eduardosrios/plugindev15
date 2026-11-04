<?php
/**
 * Explicit functional demonstration bootstrap without activation effects.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads fixed training workflows without creating records or sending messages.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Current actual service container.
 */
function tqh_demo_bootstrap( TQH_Plugin $plugin ): void {
	foreach ( array( 'class-tqh-demo-definitions.php', 'class-tqh-demo-work.php', 'class-tqh-demo.php', 'class-tqh-demo-admin.php' ) as $file ) {
		require_once __DIR__ . '/' . $file;
	}
	$commands = $plugin->tqh_commands();
	add_action(
		'tqh_register_commands',
		static function () use ( $commands ): void {
			TQH_Demo::tqh_register( $commands );
		}
	);
	TQH_Demo_Admin::tqh_bootstrap();
}
