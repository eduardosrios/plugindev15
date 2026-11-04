<?php
/**
 * Candidate native embed bootstrap for parent-controlled integration.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads native embed adapters without loading optional host subclasses eagerly.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual application instance, reserved for module parity.
 */
function tqh_builders_bootstrap( TQH_Plugin $plugin ): void {
	require_once __DIR__ . '/class-tqh-embed.php';
	require_once __DIR__ . '/class-tqh-wpbakery-embed.php';
	require_once __DIR__ . '/class-tqh-builders.php';
	require_once dirname( __DIR__, 2 ) . '/Blocks/class-tqh-blocks.php';
	TQH_Embed::tqh_set_plugin( $plugin );
	TQH_Builders::tqh_bootstrap();
}
