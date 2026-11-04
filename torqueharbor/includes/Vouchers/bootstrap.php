<?php
/**
 * Vouchers bootstrap candidate; parent installs after source acceptance.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads local stored-value producers and actual reviewed native payment controls.
 *
 * @since 1.0.0
 */
function tqh_vouchers_bootstrap(): void {
	require_once TQH_PATH . 'includes/Vouchers/class-tqh-vouchers.php';
	require_once TQH_PATH . 'includes/Vouchers/class-tqh-voucher-payment.php';
	add_action( 'tqh_register_commands', array( 'TQH_Vouchers', 'tqh_register' ) );
	TQH_Voucher_Payment::tqh_bootstrap();
}
