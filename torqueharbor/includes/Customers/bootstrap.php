<?php
/**
 * Customer module registration.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-tqh-customers.php';
require_once __DIR__ . '/class-tqh-customer-intake.php';
require_once __DIR__ . '/class-tqh-customer-verification.php';
require_once __DIR__ . '/class-tqh-customer-merge.php';
require_once __DIR__ . '/class-tqh-customer-merge-admin.php';
require_once __DIR__ . '/Fields/bootstrap.php';
require_once __DIR__ . '/class-tqh-customer-profile-fields.php';
require_once __DIR__ . '/Privacy/bootstrap.php';

/**
 * Registers customer commands and their authorized HTTP boundary.
 *
 * @since 1.0.0
 *
 * @param TQH_Plugin $plugin Active plugin services.
 */
function tqh_customers_bootstrap( TQH_Plugin $plugin ) {
	TQH_Customers::tqh_bootstrap( $plugin );
	tqh_fields_bootstrap( $plugin );
	TQH_Customer_Profile_Fields::tqh_bootstrap( $plugin );
	TQH_Customer_Verification::tqh_bootstrap( $plugin );
	TQH_Customer_Merge::tqh_bootstrap( $plugin );
	TQH_Customer_Merge_Admin::tqh_bootstrap();
	tqh_privacy_bootstrap( $plugin );
}
