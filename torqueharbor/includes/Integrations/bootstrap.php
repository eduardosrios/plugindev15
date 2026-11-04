<?php
/**
 * Loads the installation-owned selected integrations.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/Payments/bootstrap.php';
require_once __DIR__ . '/Mail/bootstrap.php';
require_once __DIR__ . '/Marketing/bootstrap.php';
require_once __DIR__ . '/Identity/bootstrap.php';
require_once __DIR__ . '/AntiSpam/bootstrap.php';
require_once __DIR__ . '/Builders/bootstrap.php';
require_once __DIR__ . '/WooCommerce/bootstrap.php';
require_once __DIR__ . '/MCP/bootstrap.php';
require_once __DIR__ . '/Maps/bootstrap.php';
require_once __DIR__ . '/Messaging/bootstrap.php';

/**
 * Registers selected providers without making registration-time requests.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Active shared services.
 */
function tqh_integrations_bootstrap( TQH_Plugin $plugin ): void {
	tqh_payments_bootstrap( $plugin );
	tqh_mail_bootstrap( $plugin );
	tqh_marketing_bootstrap( $plugin );
	tqh_identity_bootstrap( $plugin );
	tqh_antispam_bootstrap( $plugin );
	tqh_builders_bootstrap( $plugin );
	tqh_woocommerce_bootstrap( $plugin );
	tqh_mcp_bootstrap( $plugin );
	tqh_maps_bootstrap( $plugin );
	tqh_messaging_bootstrap( $plugin );
}
