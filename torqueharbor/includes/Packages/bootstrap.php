<?php
/**
 * Packages module bootstrap candidate; integration owner copies it explicitly.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads actual packages services and registers trusted lifecycle consumers.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual shared application services.
 * @return void
 */
function tqh_packages_bootstrap( TQH_Plugin $plugin ): void {
	static $tqh_loaded = false;
	if ( $tqh_loaded ) {
		return;
	}
	$tqh_loaded = true;
	require_once __DIR__ . '/class-tqh-visit-values.php';
	require_once __DIR__ . '/class-tqh-packages.php';
	require_once __DIR__ . '/class-tqh-visit-model.php';
	add_action(
		'tqh_register_commands',
		static function () use ( $plugin ): void {
			$bus = $plugin->tqh_commands();
			TQH_Packages::tqh_register( $bus );
			TQH_Finance::tqh_register_balance_consumer( 'package_purchase', array( 'TQH_Packages', 'tqh_finance_changed_in_unit' ) );
		}
	);
	add_action(
		'tqh_portal_ready',
		static function (): void {
			TQH_Portal_Model::tqh_register_reader( 'entitlements', array( 'TQH_Visit_Model', 'tqh_entitlements' ) );
		}
	);}
