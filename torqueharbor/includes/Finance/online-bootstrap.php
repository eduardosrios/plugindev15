<?php
/**
 * Complete optional online orchestration and native financial controls.
 *
 * The parent-owned Finance bootstrap may require this file and invoke its
 * entry point after the released Finance core has initialized. No provider
 * request or credential verification runs during initialization.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/class-tqh-payment-operations.php';
require_once __DIR__ . '/class-tqh-payment-facts.php';
require_once __DIR__ . '/class-tqh-finance-admin.php';

/**
 * Registers complete online commands after all selected adapters are loaded.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual initialized application services.
 */
function tqh_finance_online_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Payment_Operations::tqh_bootstrap( $plugin );
	TQH_Finance_Admin::tqh_bootstrap();
	if ( did_action( 'init' ) ) {
		tqh_finance_register_settings();
	} elseif ( false === has_action( 'init', 'tqh_finance_register_settings' ) ) {
		add_action( 'init', 'tqh_finance_register_settings', 10 );
	}
}
