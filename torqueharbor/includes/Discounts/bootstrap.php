<?php
/**
 * Discounts bootstrap candidate; parent installs after source acceptance.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads fixed owned producers without configuration, writes or delivery effects.
 *
 * @since 1.0.0
 */
function tqh_discounts_bootstrap(): void {
	foreach ( array( 'discount-values', 'coupons', 'discounts', 'loyalty', 'discount-cart', 'discount-admin' ) as $name ) {
		require_once TQH_PATH . 'includes/Discounts/class-tqh-' . $name . '.php';
	}
	add_action( 'tqh_register_commands', 'tqh_discounts_register' );
	TQH_Discount_Admin::tqh_bootstrap();
}

/**
 * Connects trusted same-unit consumers after every actual domain class is loaded.
 *
 * @since 1.0.0
 * @param TQH_Command_Bus $bus Actual initialized guarded dispatcher.
 */
function tqh_discounts_register( TQH_Command_Bus $bus ): void {
	TQH_Coupons::tqh_register( $bus );
	TQH_Discounts::tqh_register( $bus );
	TQH_Loyalty::tqh_register( $bus );
	TQH_Cart::tqh_register_discount( array( 'TQH_Discount_Cart', 'tqh_prepare' ), array( 'TQH_Discount_Cart', 'tqh_consume' ) );
}
