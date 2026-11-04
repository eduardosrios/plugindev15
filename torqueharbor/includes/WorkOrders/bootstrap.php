<?php
/**
 * Work-order module bootstrap.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers actual work-order commands and native controls.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual installation services.
 */
function tqh_work_orders_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Data::tqh_require( $plugin instanceof TQH_Plugin );
	foreach ( array( 'class-tqh-work-order-values.php', 'class-tqh-work-orders.php', 'class-tqh-work-order-completion.php', 'class-tqh-work-order-forms.php', 'class-tqh-work-order-admin.php', 'functions.php' ) as $file ) {
		require_once __DIR__ . '/' . $file;
	}
	add_action( 'tqh_register_commands', array( 'TQH_Work_Orders', 'tqh_register' ) );
	add_action( 'tqh_admin_render_work_orders', 'tqh_admin_render_workorders', 20, 2 );
	add_action( 'admin_enqueue_scripts', 'tqh_workorders_enqueue' );
}
