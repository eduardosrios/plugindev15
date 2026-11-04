<?php
/**
 * Registers the owned leads module.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-leads.php';

/**
 * Registers domain commands and purpose-specific boundaries.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Active shared services.
 */
function tqh_leads_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Leads::tqh_bootstrap( $plugin );
}
