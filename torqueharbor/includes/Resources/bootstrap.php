<?php
/**
 * Resource definition module bootstrap.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/Availability/class-tqh-availability-calendar.php';
require_once dirname( __DIR__ ) . '/Availability/class-tqh-availability-capacity.php';
require_once __DIR__ . '/class-tqh-resource-policy.php';
require_once __DIR__ . '/class-tqh-resource-promises.php';
require_once __DIR__ . '/class-tqh-resources.php';
require_once __DIR__ . '/class-tqh-resource-schedules.php';
require_once __DIR__ . '/class-tqh-resource-admin.php';

/**
 * Registers definitions after Catalog and pure Availability dependencies exist.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Current plugin services.
 * @return void
 */
function tqh_resources_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Resources::tqh_bootstrap();
	TQH_Resources::tqh_register( $plugin->tqh_commands() );
	foreach ( array( 'service', 'location', 'default', 'downtime' ) as $section ) {
		TQH_Resource_Schedules::tqh_fields( $section );
	}
	TQH_Resource_Admin::tqh_bootstrap();
}
