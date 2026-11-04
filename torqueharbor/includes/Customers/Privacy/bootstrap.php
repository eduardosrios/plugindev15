<?php
/**
 * Optional parent-loaded customer privacy module.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-privacy-policy.php';
require_once __DIR__ . '/class-tqh-privacy.php';
require_once __DIR__ . '/class-tqh-privacy-admin.php';

/**
 * Registers privacy commands and native WordPress adapters without running them.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Initialized plugin services.
 * @return TQH_Privacy Initialized privacy service.
 */
function tqh_privacy_bootstrap( TQH_Plugin $plugin ) {
	static $tqh_privacy = null;
	if ( null === $tqh_privacy ) {
		$tqh_privacy = new TQH_Privacy( $plugin );
		new TQH_Privacy_Admin( $plugin, $tqh_privacy );
	}
	return $tqh_privacy;
}
