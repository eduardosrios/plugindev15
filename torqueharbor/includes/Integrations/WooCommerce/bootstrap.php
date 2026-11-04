<?php
/**
 * WooCommerce module bootstrap candidate; parent copies after source acceptance.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads only bridge sources and registers optional host hooks without host effects.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual shared application container.
 */
function tqh_woocommerce_bootstrap( TQH_Plugin $plugin ): void {
	static $tqh_loaded = false;
	if ( $tqh_loaded ) {
		return;
	}
	$tqh_loaded = true;
	foreach ( array( 'settings.php', 'class-tqh-woocommerce-map.php', 'class-tqh-woocommerce-bindings.php', 'class-tqh-woocommerce-host.php', 'class-tqh-woocommerce-ui.php', 'class-tqh-woocommerce.php' ) as $file ) {
		require_once __DIR__ . '/' . $file;
	}
	TQH_WooCommerce::tqh_bootstrap( $plugin );
}
