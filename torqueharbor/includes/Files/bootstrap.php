<?php
/**
 * Registers the owned files module.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-private-files.php';

/**
 * Registers domain commands and purpose-specific boundaries.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Active shared services.
 */
function tqh_files_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Private_Files::tqh_bootstrap( $plugin );
}
