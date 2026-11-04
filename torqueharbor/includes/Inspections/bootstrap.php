<?php
/**
 * Immutable rental inspection and protected condition-document bootstrap.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads inspection facts and registers the actual protected local PDF action.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual initialized application.
 * @return void
 */
function tqh_inspections_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Data::tqh_require( $plugin instanceof TQH_Plugin );
	foreach ( array( 'class-tqh-rental-inspections.php', 'class-tqh-condition-pdf.php', 'class-tqh-inspection-admin.php' ) as $file ) {
		require_once __DIR__ . '/' . $file;
	}
	TQH_Condition_PDF::tqh_bootstrap();
}
