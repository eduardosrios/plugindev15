<?php
/**
 * Optional consented marketing module bootstrap.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads explicit owned source; the parent installs this as Marketing/bootstrap.php.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual shared services.
 */
function tqh_marketing_bootstrap( TQH_Plugin $plugin ): void {
	foreach ( array( 'settings.php', 'class-tqh-marketing.php', 'transport.php', 'analytics.php', 'preferences.php' ) as $file ) {
		require_once __DIR__ . '/' . $file;
	}
	tqh_d18_bootstrap_common();
	TQH_Marketing::tqh_bootstrap( $plugin );
	add_action( 'admin_post_tqh_marketing_preference', 'tqh_marketing_preference_route' );
}
