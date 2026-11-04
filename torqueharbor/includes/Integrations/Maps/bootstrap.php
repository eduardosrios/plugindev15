<?php
/**
 * Explicit Google Maps module loader; parent integrates after acceptance.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads only owned contracts and defers actual settings until init.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual initialized shared services.
 */
function tqh_maps_bootstrap( TQH_Plugin $plugin ): void {
	foreach ( array( 'class-tqh-maps-values.php', 'settings.php', 'transport.php', 'class-tqh-maps.php', 'class-tqh-maps-consumers.php' ) as $file ) {
		require_once TQH_PATH . 'includes/Integrations/Maps/' . $file;
	}
	TQH_Maps::tqh_bootstrap( $plugin );
}
