<?php
/**
 * Financial account, immutable settlement and revision module bootstrap.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-financial-state.php';
require_once __DIR__ . '/class-tqh-financial-reservations.php';
require_once __DIR__ . '/class-tqh-finance-quotes.php';
require_once __DIR__ . '/class-tqh-finance-estimates.php';
require_once __DIR__ . '/class-tqh-finance.php';
require_once __DIR__ . '/class-tqh-finance-packages.php';
require_once __DIR__ . '/class-tqh-finance-woocommerce.php';
require_once __DIR__ . '/online-bootstrap.php';

/**
 * Registers actual financial facts after all producer modules load.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Shared initialized application services.
 * @return void
 */
function tqh_finance_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Finance::tqh_bootstrap( $plugin );
	tqh_finance_online_bootstrap( $plugin );
	add_action(
		'tqh_register_commands',
		static function () use ( $plugin ): void {
			TQH_Finance_Estimates::tqh_register( $plugin->tqh_commands() );
		}
	);
}
