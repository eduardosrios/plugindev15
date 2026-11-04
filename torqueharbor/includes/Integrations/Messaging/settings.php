<?php
/**
 * Disabled-by-default installation-owned messaging accounts and factual setup state.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Returns a safe error without credentials, destinations or message content.
 *
 * @since 1.0.0
 * @param string $reason Safe internal reason.
 * @param int    $status Optional. HTTP status. Default 400.
 * @return WP_Error Safe failure.
 */
function tqh_messaging_error( string $reason, int $status = 400 ): WP_Error {
	return new WP_Error( 'tqh_messaging_' . $reason, TQH_Guarded_Messages::tqh_get( 'Messaging could not be completed. Review the channel setup and current delivery status.', 'torqueharbor' ), array( 'status' => $status ) );
}

/**
 * Checks an exact international destination without guessing a country code.
 *
 * @since 1.0.0
 * @param mixed $value Candidate phone number.
 * @return bool Whether the destination is canonical E.164.
 */
function tqh_messaging_is_phone( $value ): bool {
	return is_string( $value ) && 1 === preg_match( '/^\+[1-9][0-9]{6,14}$/D', $value );
}

/**
 * Describes only actual selected account fields.
 *
 * @since 1.0.0
 * @return array Provider definitions with safe labels and typed defaults.
 */
function tqh_messaging_definitions(): array {
	$text = static function ( string $label, bool $secret = false ): array {
		return array(
			'label'    => $label,
			'type'     => $secret ? 'secret' : 'text',
			'default'  => '',
			'required' => true,
		);
	};
	return array(
		'twilio'   => array(
			'label'  => 'Twilio SMS',
			'fields' => array(
				'account_sid' => $text( TQH_Guarded_Messages::tqh_get( 'Account SID', 'torqueharbor' ) ),
				'auth_token'  => $text( TQH_Guarded_Messages::tqh_get( 'Auth token', 'torqueharbor' ), true ),
				'from'        => $text( TQH_Guarded_Messages::tqh_get( 'Authorized sending number (E.164)', 'torqueharbor' ) ),
			),
		),
		'vonage'   => array(
			'label'  => 'Vonage SMS',
			'fields' => array(
				'api_key'          => $text( TQH_Guarded_Messages::tqh_get( 'API key', 'torqueharbor' ), true ),
				'api_secret'       => $text( TQH_Guarded_Messages::tqh_get( 'API secret', 'torqueharbor' ), true ),
				'signature_secret' => $text( TQH_Guarded_Messages::tqh_get( 'Webhook signature secret (enable SHA-256 HMAC delivery receipts in Vonage)', 'torqueharbor' ), true ),
				'from'             => $text( TQH_Guarded_Messages::tqh_get( 'Authorized sender ID or number', 'torqueharbor' ) ),
			),
		),
		'whatsapp' => array(
			'label'  => 'WhatsApp Business Platform',
			'fields' => array(
				'business_id'          => $text( TQH_Guarded_Messages::tqh_get( 'WhatsApp Business Account ID', 'torqueharbor' ) ),
				'phone_id'             => $text( TQH_Guarded_Messages::tqh_get( 'Phone number ID', 'torqueharbor' ) ),
				'api_version'          => $text( TQH_Guarded_Messages::tqh_get( 'Supported Graph API version (vNN.0)', 'torqueharbor' ) ),
				'access_token'         => $text( TQH_Guarded_Messages::tqh_get( 'Messaging access token', 'torqueharbor' ), true ),
				'app_secret'           => $text( TQH_Guarded_Messages::tqh_get( 'Meta app secret', 'torqueharbor' ), true ),
				'verify_token'         => $text( TQH_Guarded_Messages::tqh_get( 'Webhook verification token', 'torqueharbor' ), true ),
				'booking_template'     => $text( TQH_Guarded_Messages::tqh_get( 'Approved booking template', 'torqueharbor' ) ),
				'maintenance_template' => $text( TQH_Guarded_Messages::tqh_get( 'Approved maintenance template', 'torqueharbor' ) ),
				'pickup_template'      => $text( TQH_Guarded_Messages::tqh_get( 'Approved pickup template', 'torqueharbor' ) ),
				'return_template'      => $text( TQH_Guarded_Messages::tqh_get( 'Approved return template', 'torqueharbor' ) ),
				'language'             => $text( TQH_Guarded_Messages::tqh_get( 'Approved template language (for example en_US)', 'torqueharbor' ) ),
				'auto_reply'           => array(
					'label'   => TQH_Guarded_Messages::tqh_get( 'Send one unmonitored-channel response per sender within 24 hours', 'torqueharbor' ),
					'type'    => 'checkbox',
					'default' => false,
				),
			),
		),
		'telegram' => array(
			'label'  => 'Telegram staff alerts',
			'fields' => array(
				'bot_token'         => $text( TQH_Guarded_Messages::tqh_get( 'Installation bot token', 'torqueharbor' ), true ),
				'chat_id'           => $text( TQH_Guarded_Messages::tqh_get( 'Authorized staff chat ID', 'torqueharbor' ) ),
				'staff_destination' => array(
					'label'   => TQH_Guarded_Messages::tqh_get( 'I authorize this chat for operational staff alerts', 'torqueharbor' ),
					'type'    => 'checkbox',
					'default' => false,
				),
				'webhook_secret'    => $text( TQH_Guarded_Messages::tqh_get( 'Webhook secret token', 'torqueharbor' ), true ),
			),
		),
	);
}

/**
 * Validates saved account shapes without treating saved credentials as connectivity.
 *
 * @since 1.0.0
 * @param string $provider Fixed provider ID.
 * @param array  $config Complete D20 account values.
 * @return array|WP_Error Unchanged valid configuration.
 */
function tqh_messaging_validate_config( string $provider, array $config ) {
	$definitions = tqh_messaging_definitions();
	if ( ! isset( $definitions[ $provider ] ) ) {
		return tqh_messaging_error( 'provider' );
	}
	foreach ( $definitions[ $provider ]['fields'] as $key => $field ) {
		$value = $config[ $key ] ?? null;
		if ( 'checkbox' === $field['type'] ) {
			if ( ! is_bool( $value ) ) {
				return tqh_messaging_error( 'setup' ); }
			continue;
		}
		if ( ! is_string( $value ) || 4096 < strlen( $value ) || preg_match( '/[\s\x00-\x1f\x7f]/', $value ) ) {
			return tqh_messaging_error( 'setup' ); }
		if ( '' === $value ) {
			continue; }
		$pattern = match ( $key ) {
			'account_sid' => '/^AC[0-9a-fA-F]{32}$/D',
			'phone_id', 'business_id' => '/^[1-9][0-9]{4,29}$/D',
			'api_version' => '/^v[1-9][0-9]{0,2}\.0$/D',
			'language' => '/^[a-z]{2,3}(?:_[A-Z]{2})?$/D',
			'booking_template', 'maintenance_template', 'pickup_template', 'return_template' => '/^[a-z0-9_]{1,512}$/D',
			'chat_id' => '/^-?[1-9][0-9]{0,19}$/D',
			'bot_token' => '/^[1-9][0-9]{4,19}:[A-Za-z0-9_-]{20,100}$/D',
			'webhook_secret', 'verify_token' => '/^[A-Za-z0-9_-]{16,256}$/D',
			default => null,
		};
		if ( null !== $pattern && ! preg_match( $pattern, $value ) ) {
			return tqh_messaging_error( 'setup' ); }
		if ( 'from' === $key && ( 'twilio' === $provider ? ! tqh_messaging_is_phone( $value ) : ! preg_match( '/^(?:\+?[1-9][0-9]{6,14}|[A-Za-z][A-Za-z0-9]{0,10})$/D', $value ) ) ) {
			return tqh_messaging_error( 'sender' ); }
	}
	return $config;
}

/**
 * Returns factual setup state with no network call or credential disclosure.
 *
 * @since 1.0.0
 * @param string $provider Actual provider ID.
 * @param array  $config Private configuration.
 * @return array Exact D20 public status shape.
 */
function tqh_messaging_status( string $provider, array $config ): array {
	$missing = array();
	foreach ( tqh_messaging_definitions()[ $provider ]['fields'] as $key => $field ) {
		if ( ! empty( $field['required'] ) && '' === ( $config[ $key ] ?? '' ) ) {
			$missing[] = $field['label']; }
	}
	if ( 'telegram' === $provider && empty( $config['staff_destination'] ) ) {
		$missing[] = TQH_Guarded_Messages::tqh_get( 'Staff chat authorization', 'torqueharbor' ); }
	return array(
		'state'   => $missing ? 'unconfigured' : 'configured_unverified',
		'missing' => $missing,
		'message' => $missing ? TQH_Guarded_Messages::tqh_get( 'Complete this channel account and authenticated webhook setup. Local email remains available.', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Account values are saved. Sender permission, webhook activation and actual delivery remain unverified.', 'torqueharbor' ),
	);
}

/**
 * Reads private current account values and refuses new requests while Off.
 *
 * @since 1.0.0
 * @param string $provider Actual provider ID.
 * @param bool   $existing Optional. Existing receipt verification. Default false.
 * @return array|WP_Error Current validated account, never expose to clients/logs.
 */
function tqh_messaging_config( string $provider, bool $existing = false ) {
	if ( ! in_array( $provider, array( 'twilio', 'vonage', 'whatsapp', 'telegram' ), true ) ) {
		return tqh_messaging_error( 'provider' ); }
	$config = tqh_admin_get_service_config( $provider );
	if ( is_wp_error( $config ) || ( ! $existing && empty( $config['enabled'] ) ) ) {
		return tqh_messaging_error( 'setup' ); }
	$valid = tqh_messaging_validate_config( $provider, $config );
	if ( is_wp_error( $valid ) ) {
		return $valid; }
	if ( $existing ) {
		$required = match ( $provider ) {
			'twilio' => array( 'account_sid', 'auth_token' ), 'vonage' => array( 'api_key', 'signature_secret' ), 'whatsapp' => array( 'business_id', 'phone_id', 'app_secret', 'verify_token' ), 'telegram' => array( 'bot_token', 'chat_id', 'webhook_secret' ) };
		foreach ( $required as $field ) {
			if ( '' === $config[ $field ] ) {
				return tqh_messaging_error( 'setup' ); }
		}
	} elseif ( tqh_messaging_status( $provider, $config )['missing'] ) {
		return tqh_messaging_error( 'setup' ); }
	return $config;
}

/**
 * Registers all selected independent optional channels with the real admin API.
 *
 * @since 1.0.0
 */
function tqh_messaging_register_settings(): void {
	foreach ( tqh_messaging_definitions() as $provider => $definition ) {
		$definition['feature']  = TQH_Guarded_Messages::tqh_get( 'Consented service notifications and configured staff alerts', 'torqueharbor' );
		$definition['validate'] = static function ( array $config ) use ( $provider ) {
			return tqh_messaging_validate_config( $provider, $config );
		};
		$definition['status']   = static function ( array $config ) use ( $provider ): array {
			return tqh_messaging_status( $provider, $config );
		};
		tqh_admin_register_service( $provider, $definition );
	}
}
