<?php
/**
 * Feedback bootstrap candidate; parent installs after source acceptance.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads actual completion-bound rating, private page and native manager controls.
 *
 * @since 1.0.0
 */
function tqh_feedback_bootstrap(): void {
	foreach ( array( 'feedback', 'feedback-page', 'feedback-admin' ) as $name ) {
		require_once TQH_PATH . 'includes/Feedback/class-tqh-' . $name . '.php';
	}
	TQH_Feedback::tqh_bootstrap();
	TQH_Feedback_Page::tqh_bootstrap();
	TQH_Feedback_Admin::tqh_bootstrap();
}
