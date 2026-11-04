<?php
/**
 * Native work-order module entry points.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders actual work-order operations inside the shared native admin shell.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual initialized services.
 * @param string     $screen Actual screen key.
 */
function tqh_admin_render_workorders( TQH_Plugin $plugin, string $screen ): void {
	TQH_Work_Order_Admin::tqh_render( $plugin, $screen );
}

/**
 * Enqueues only the uniquely owned native repair controls.
 *
 * @since 1.0.0
 * @param string $hook Actual WordPress admin hook.
 */
function tqh_workorders_enqueue( string $hook ): void {
	if ( false !== strpos( $hook, 'torqueharbor-work-orders' ) ) {
		wp_enqueue_script( 'tqh-workorder-controls', plugin_dir_url( __FILE__ ) . 'assets/workorders.js', array(), TQH_VERSION, true );
	}
}
