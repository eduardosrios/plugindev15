<?php
/**
 * Loads actual shop and manual mobile location definitions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-locations.php';

/**
 * Registers the fixed guarded location command after all modules are loaded.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Initialized shared services.
 * @return void
 */
function tqh_locations_bootstrap( TQH_Plugin $plugin ): void {
	add_action(
		'tqh_register_commands',
		static function () use ( $plugin ): void {
			TQH_Locations::tqh_register_commands( $plugin->tqh_commands() );
		}
	);
}
