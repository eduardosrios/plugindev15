<?php
/**
 * Scoped practical settings and CSV portability bootstrap.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads real native producers and registers fixed commands outside all units.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Current actual service container.
 */
function tqh_portability_bootstrap( TQH_Plugin $plugin ): void {
	foreach ( array( 'class-tqh-portability-values.php', 'class-tqh-portability-csv.php', 'class-tqh-portability-rows.php', 'class-tqh-portable-settings.php', 'class-tqh-portability-rollback.php', 'class-tqh-portability.php', 'class-tqh-portability-export.php', 'class-tqh-portability-admin.php' ) as $file ) {
		require_once __DIR__ . '/' . $file;
	}
	$commands = $plugin->tqh_commands();
	add_action(
		'tqh_register_commands',
		static function () use ( $commands ): void {
			TQH_Portability::tqh_register( $commands );
		}
	);
	TQH_Portability_Admin::tqh_bootstrap();
}
