<?php
/**
 * Individual-vehicle rental module bootstrap.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads the complete rental source and registers fixed outside-unit entry points.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual initialized application.
 * @return void
 */
function tqh_rentals_bootstrap( TQH_Plugin $plugin ): void {
	foreach ( array( 'class-tqh-rental-values.php', 'class-tqh-rental-policy.php', 'class-tqh-rental-fleet.php', 'class-tqh-rental-availability.php', 'class-tqh-rentals.php', 'class-tqh-rental-lifecycle.php', 'class-tqh-rental-returns.php', 'class-tqh-rental-charges.php', 'class-tqh-rental-reschedule.php', 'class-tqh-rental-query.php', 'class-tqh-rental-form.php', 'class-tqh-rental-admin.php', 'class-tqh-rental-panels.php', 'class-tqh-rental-documents.php' ) as $file ) {
		require_once __DIR__ . '/' . $file;
	}
	TQH_Rentals::tqh_bootstrap( $plugin );
	TQH_Rental_Admin::tqh_bootstrap( $plugin );
}
