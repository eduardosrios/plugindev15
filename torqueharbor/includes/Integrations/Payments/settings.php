<?php
/**
 * Payment account fields registered with the shared private settings service.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Returns the selected providers' actual account requirements.
 *
 * @since 1.0.0
 * @return array Provider labels and typed credential/setup fields.
 */
function tqh_payments_definitions(): array {
	return array(
		'stripe'        => array(
			'label'  => 'Stripe',
			'fields' => array(
				'account_id'     => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Stripe account ID', 'torqueharbor' ),
					'type'  => 'text',
				),
				'secret_key'     => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Secret API key', 'torqueharbor' ),
					'type'  => 'secret',
				),
				'webhook_secret' => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Webhook signing secret', 'torqueharbor' ),
					'type'  => 'secret',
				),
			),
		),
		'paypal'        => array(
			'label'  => 'PayPal',
			'fields' => array(
				'client_id'     => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Client ID', 'torqueharbor' ),
					'type'  => 'text',
				),
				'client_secret' => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Client secret', 'torqueharbor' ),
					'type'  => 'secret',
				),
				'webhook_id'    => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'App webhook ID', 'torqueharbor' ),
					'type'  => 'text',
				),
				'merchant_id'   => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Receiving merchant ID', 'torqueharbor' ),
					'type'  => 'text',
				),
			),
		),
		'authorize_net' => array(
			'label'  => 'Authorize.net',
			'fields' => array(
				'api_login_id'    => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'API Login ID', 'torqueharbor' ),
					'type'  => 'text',
				),
				'transaction_key' => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Transaction Key', 'torqueharbor' ),
					'type'  => 'secret',
				),
				'signature_key'   => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Signature Key', 'torqueharbor' ),
					'type'  => 'secret',
				),
				'webhook_id'      => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Webhook ID', 'torqueharbor' ),
					'type'  => 'text',
				),
				'currency'        => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Merchant currency', 'torqueharbor' ),
					'type'  => 'text',
				),
			),
		),
		'square'        => array(
			'label'  => 'Square',
			'fields' => array(
				'access_token'   => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Access token', 'torqueharbor' ),
					'type'  => 'secret',
				),
				'application_id' => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Application ID', 'torqueharbor' ),
					'type'  => 'text',
				),
				'location_id'    => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Location ID', 'torqueharbor' ),
					'type'  => 'text',
				),
				'merchant_id'    => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Merchant ID', 'torqueharbor' ),
					'type'  => 'text',
				),
				'currency'       => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Location currency', 'torqueharbor' ),
					'type'  => 'text',
				),
				'signature_key'  => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Webhook signature key', 'torqueharbor' ),
					'type'  => 'secret',
				),
			),
		),
	);
}

/**
 * Reports factual setup without network activity or inferred verification.
 *
 * @since 1.0.0
 * @param string $provider Selected adapter.
 * @param array  $config Private settings.
 * @return array Truthful state and safe missing category labels.
 */
function tqh_payments_setup_status( string $provider, array $config ): array {
	$definitions = tqh_payments_definitions();
	$missing     = array();
	foreach ( $definitions[ $provider ]['fields'] as $key => $field ) {
		if ( ! isset( $config[ $key ] ) || ! is_string( $config[ $key ] ) || '' === trim( $config[ $key ] ) ) {
			$missing[] = $field['label'];
		}
	}
	if ( ! in_array( $config['environment'] ?? null, array( 'sandbox', 'live' ), true ) ) {
		$missing[] = TQH_Guarded_Messages::tqh_get( 'Payment environment', 'torqueharbor' );
	}
	return array(
		'state'   => count( $missing ) ? 'unconfigured' : 'configured_unverified',
		'missing' => $missing,
		'message' => count( $missing ) ? TQH_Guarded_Messages::tqh_get( 'Configure the account credentials and webhook setup to use this payment service.', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Account details are saved. Live connectivity and webhook delivery have not been verified.', 'torqueharbor' ),
	);
}

/**
 * Validates configured credential shapes without disclosing their values.
 *
 * @since 1.0.0
 * @param string $provider Selected adapter.
 * @param array  $config Complete candidate settings.
 * @return array|WP_Error Validated settings or safe configuration error.
 */
function tqh_payments_validate_config( string $provider, array $config ) {
	if ( ! in_array( $config['environment'] ?? null, array( 'sandbox', 'live' ), true ) ) {
		return tqh_payments_error( 'configuration' );
	}
	foreach ( tqh_payments_definitions()[ $provider ]['fields'] as $key => $field ) {
		if ( ! isset( $config[ $key ] ) || ! is_string( $config[ $key ] ) || preg_match( '/[\x00-\x1F\x7F]/', $config[ $key ] ) || 4096 < strlen( $config[ $key ] ) ) {
			return tqh_payments_error( 'configuration' );
		}
	}
	if ( isset( $config['currency'] ) && '' !== $config['currency'] && ! preg_match( '/^[A-Z]{3}$/D', $config['currency'] ) ) {
		return tqh_payments_error( 'currency' );
	}
	if ( 'authorize_net' === $provider && '' !== $config['signature_key'] && ! preg_match( '/^[A-Fa-f0-9]{128}$/D', $config['signature_key'] ) ) {
		return tqh_payments_error( 'configuration' );
	}
	if ( 'stripe' === $provider && ( ( 'sandbox' === $config['environment'] && preg_match( '/^(sk|rk)_live_/', $config['secret_key'] ) ) || ( 'live' === $config['environment'] && preg_match( '/^(sk|rk)_test_/', $config['secret_key'] ) ) ) ) {
		return tqh_payments_error( 'environment' );
	}
	return $config;
}

/**
 * Registers real provider fields with D20 on all request types.
 *
 * @since 1.0.0
 */
function tqh_payments_register_settings(): void {
	if ( ! function_exists( 'tqh_admin_register_service' ) ) {
		return;
	}
	foreach ( tqh_payments_definitions() as $provider => $definition ) {
		$definition['feature'] = TQH_Guarded_Messages::tqh_get( 'Online payments and security authorizations', 'torqueharbor' );
		$definition['fields']  = array_merge(
			array(
				'environment' => array(
					'label'    => TQH_Guarded_Messages::tqh_get( 'Environment', 'torqueharbor' ),
					'type'     => 'select',
					'default'  => 'sandbox',
					'required' => true,
					'options'  => array(
						'sandbox' => TQH_Guarded_Messages::tqh_get( 'Sandbox', 'torqueharbor' ),
						'live'    => TQH_Guarded_Messages::tqh_get( 'Live', 'torqueharbor' ),
					),
				),
			),
			$definition['fields']
		);
		foreach ( $definition['fields'] as &$field ) {
			$field += array(
				'default'  => '',
				'required' => true,
			);
		}
		unset( $field );
		$definition['validate'] = static function ( array $config ) use ( $provider ) {
			return tqh_payments_validate_config( $provider, $config );
		};
		$definition['status']   = static function ( array $config ) use ( $provider ): array {
			return tqh_payments_setup_status( $provider, $config );
		};
		tqh_admin_register_service( $provider, $definition );
	}
}

/**
 * Retrieves private account settings and refuses unconfigured transport.
 *
 * @since 1.0.0
 * @param string $provider Selected adapter.
 * @param bool   $allow_disabled Optional. Allow existing-funds reconciliation. Default false.
 * @return array|WP_Error Server-only configuration or unavailable setup.
 */
function tqh_payments_config( string $provider, bool $allow_disabled = false ) {
	if ( ! isset( tqh_payments_definitions()[ $provider ] ) || ! function_exists( 'tqh_admin_get_service_config' ) ) {
		return tqh_payments_error( 'unconfigured', false, 503 );
	}
	$config = tqh_admin_get_service_config( $provider );
	if ( is_wp_error( $config ) || ! is_array( $config ) || ( ! $allow_disabled && true !== ( $config['enabled'] ?? false ) ) ) {
		return tqh_payments_error( 'disabled', false, 503 );
	}
	$validated = tqh_payments_validate_config( $provider, $config );
	if ( is_wp_error( $validated ) || 'unconfigured' === tqh_payments_setup_status( $provider, $config )['state'] ) {
		return tqh_payments_error( 'unconfigured', false, 503 );
	}
	return $validated;
}
