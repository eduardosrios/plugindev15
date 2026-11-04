<?php
/**
 * Loads shared exact pricing primitives before other module callbacks run.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-currencies.php';
require_once __DIR__ . '/class-tqh-money.php';
require_once __DIR__ . '/class-tqh-quote-math.php';
require_once __DIR__ . '/class-tqh-pricing.php';
require_once __DIR__ . '/class-tqh-price-rules.php';
require_once __DIR__ . '/class-tqh-rule-evaluation.php';
require_once __DIR__ . '/class-tqh-price-periods.php';
require_once __DIR__ . '/class-tqh-secondary-currency.php';
require_once __DIR__ . '/class-tqh-quote-builder.php';
require_once __DIR__ . '/class-tqh-quote-availability.php';
require_once __DIR__ . '/class-tqh-quote-discounts.php';
require_once __DIR__ . '/class-tqh-quote-maps.php';
require_once __DIR__ . '/class-tqh-quotes.php';

/**
 * Loads pricing independently of the administrative request context.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Initialized plugin services.
 * @return void
 */
function tqh_pricing_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Pricing::tqh_bootstrap( $plugin );
	TQH_Secondary_Currency::tqh_bootstrap();
	add_action(
		'tqh_register_commands',
		static function () use ( $plugin ): void {
			TQH_Price_Rules::tqh_register_commands( $plugin->tqh_commands() );
			TQH_Quotes::tqh_register_commands( $plugin->tqh_commands() );
		}
	);
}
