<?php
/**
 * Actual optional local-host setup and consolidated dashboard warning.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the independently switchable bridge after init makes translation safe.
 *
 * @since 1.0.0
 */
function tqh_woocommerce_settings(): void {
	tqh_admin_register_service(
		'woocommerce',
		array(
			'label'    => __( 'WooCommerce checkout', 'torqueharbor' ),
			'feature'  => __( 'Use an installed WooCommerce gateway for selected existing bookings, rentals and purchases. Local checkout remains available. Existing orders retain their history when this bridge is Off; reactivate WooCommerce to service them.', 'torqueharbor' ),
			'fields'   => array(
				'tax_rate_map' => array(
					'label'    => __( 'Tax code mapping (JSON: source tax code to existing WooCommerce rate ID)', 'torqueharbor' ),
					'type'     => 'text',
					'default'  => '{}',
					'required' => false,
				),
			),
			'validate' => 'tqh_woocommerce_validate_settings',
			'status'   => 'tqh_woocommerce_status',
		)
	);
}

/**
 * Validates actual tax mapping shape without contacts, external calls or silent repair.
 *
 * @since 1.0.0
 * @param array $config Complete typed proposed service configuration.
 * @return array|WP_Error Unchanged valid configuration or useful setup failure.
 */
function tqh_woocommerce_validate_settings( array $config ): array|WP_Error {
	$map = json_decode( $config['tax_rate_map'], true );
	if ( ! is_array( $map ) || 100 < count( $map ) || ( array() !== $map && array_is_list( $map ) ) || 10000 < strlen( $config['tax_rate_map'] ) ) {
		return new WP_Error( 'tqh_woocommerce_tax_map', __( 'Enter a JSON object mapping source tax codes to actual WooCommerce rate IDs.', 'torqueharbor' ) );
	}
	foreach ( $map as $code => $id ) {
		if ( ! is_string( $code ) || 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $code ) || ! is_int( $id ) || 1 > $id ) {
			return new WP_Error( 'tqh_woocommerce_tax_map', __( 'Every tax code must map to a positive existing WooCommerce rate ID.', 'torqueharbor' ) );
		}
	}
	return $config;
}

/**
 * Reports factual local setup without calling a gateway or implying payment success.
 *
 * @since 1.0.0
 * @param array $config Actual complete private registry configuration.
 * @return array Exact state, safe missing categories and truthful guidance.
 */
function tqh_woocommerce_status( array $config ): array {
	$missing = array();
	if ( ! TQH_WooCommerce_Host::tqh_available() ) {
		$missing[] = 'woocommerce';
	}
	if ( ! class_exists( 'TQH_Finance_WooCommerce', false ) ) {
		$missing[] = 'finance_bridge';
	}
	if ( is_wp_error( tqh_woocommerce_validate_settings( $config ) ) ) {
		$missing[] = 'tax_rate_map';
	}
	return array(
		'state'   => $missing ? 'unconfigured' : 'configured_unverified',
		'missing' => $missing,
		'message' => $missing ? __( 'WooCommerce checkout is not ready. Keep local checkout available and configure the installed host and matching tax rates. Existing order history is preserved.', 'torqueharbor' ) : __( 'The local host is available. Gateway collection, refunds and host compatibility require actual validation. Off prevents new bridge checkouts; existing accepted orders remain serviceable.', 'torqueharbor' ),
	);
}
