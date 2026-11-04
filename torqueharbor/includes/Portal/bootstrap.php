<?php
/**
 * Portal module bootstrap candidate; parent installs after source acceptance.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads only owned private portal classes without producer or network effects.
 *
 * @since 1.0.0
 */
function tqh_portal_bootstrap(): void {
	foreach ( array( 'portal-model', 'portal-settings', 'portal-view', 'portal-api', 'portal' ) as $name ) {
		require_once TQH_PATH . 'includes/Portal/class-tqh-' . $name . '.php';
	}
	TQH_Portal::tqh_bootstrap();
}
