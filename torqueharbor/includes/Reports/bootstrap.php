<?php
/**
 * Read-only report module integration candidate.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-report-values.php';
require_once __DIR__ . '/class-tqh-report-labels.php';
require_once __DIR__ . '/class-tqh-report-utilization.php';
require_once __DIR__ . '/class-tqh-report-model.php';
require_once __DIR__ . '/class-tqh-reports.php';
require_once __DIR__ . '/class-tqh-report-ui.php';

/**
 * Registers the native report renderer and authenticated export endpoint.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual plugin instance.
 * @return void
 */
function tqh_reports_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Reports::tqh_bootstrap( $plugin );
	add_action( 'tqh_admin_render_reports', 'tqh_admin_render_reports', 10, 2 );
	add_action( 'admin_post_tqh_reports_export', array( 'TQH_Report_UI', 'tqh_export' ) );
	add_action( 'admin_enqueue_scripts', 'tqh_reports_assets' );
}

/**
 * Loads only the actual native Reports surface stylesheet.
 *
 * @since 1.0.0
 * @param string $hook Actual WordPress admin screen hook.
 * @return void
 */
function tqh_reports_assets( string $hook ): void {
	if ( 'torqueharbor_page_torqueharbor-reports' === $hook && current_user_can( 'tqh_view_reports' ) ) {
		wp_enqueue_style( 'tqh-reports', TQH_URL . 'assets/css/reports/tqh-reports.css', array(), TQH_VERSION );
	}
}

/**
 * Renders the Reports screen inside the actual shared admin shell.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual plugin instance.
 * @param string     $screen Actual screen key.
 * @return void
 */
function tqh_admin_render_reports( TQH_Plugin $plugin, string $screen ): void {
	if ( 'reports' === $screen ) {
		TQH_Report_UI::tqh_render();
	}
}
