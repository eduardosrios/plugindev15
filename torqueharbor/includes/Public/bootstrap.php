<?php
/**
 * Loads the shared public booking and embed consumer.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-public-attributes.php';
require_once __DIR__ . '/class-tqh-public-session.php';
require_once __DIR__ . '/class-tqh-public-challenge.php';
require_once __DIR__ . '/class-tqh-public-model.php';
require_once __DIR__ . '/class-tqh-public-intake.php';
require_once __DIR__ . '/class-tqh-public-fields.php';
require_once __DIR__ . '/class-tqh-public-rental.php';
require_once __DIR__ . '/class-tqh-public-visits.php';
require_once __DIR__ . '/class-tqh-public-api.php';
require_once __DIR__ . '/class-tqh-public-payments.php';
require_once __DIR__ . '/class-tqh-public.php';
require_once __DIR__ . '/functions.php';

/**
 * Registers the shared real public renderer after its domain dependencies load.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Initialized shared services.
 * @return void
 */
function tqh_public_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Public::tqh_bootstrap( $plugin );
	TQH_Public_Payments::tqh_bootstrap( $plugin );
}
