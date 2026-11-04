<?php
/**
 * Actual selected provider configuration and factual connection-test status.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Returns official regions that currently expose an SES SMTP endpoint.
 *
 * @since 1.0.0
 * @return array Region identifiers mapped to themselves for selection.
 */
function tqh_mail_ses_regions(): array {
	$regions = array( 'us-east-1', 'us-east-2', 'us-west-1', 'us-west-2', 'ap-south-1', 'ap-northeast-1', 'ap-northeast-2', 'ap-northeast-3', 'ap-southeast-1', 'ap-southeast-2', 'ca-central-1', 'eu-central-1', 'eu-west-1', 'eu-west-2', 'eu-west-3', 'eu-north-1', 'sa-east-1', 'us-gov-east-1', 'us-gov-west-1' );
	return array_combine( $regions, $regions );
}

/**
 * Defines only Mailgun API and named SendGrid/SES SMTP credentials.
 *
 * @since 1.0.0
 * @return array Provider labels and actual fields.
 */
function tqh_mail_definitions(): array {
	return array(
		'mailgun'    => array(
			'label'  => 'Mailgun',
			'fields' => array(
				'region'  => array(
					'label'   => TQH_Guarded_Messages::tqh_get( 'Mailgun region', 'torqueharbor' ),
					'type'    => 'select',
					'default' => 'us',
					'options' => array(
						'us' => TQH_Guarded_Messages::tqh_get( 'United States', 'torqueharbor' ),
						'eu' => TQH_Guarded_Messages::tqh_get( 'European Union', 'torqueharbor' ),
					),
				),
				'domain'  => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Sending domain', 'torqueharbor' ),
					'type'  => 'text',
				),
				'api_key' => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Private API or domain sending key', 'torqueharbor' ),
					'type'  => 'secret',
				),
			),
		),
		'sendgrid'   => array(
			'label'  => 'SendGrid SMTP',
			'fields' => array(
				'api_key' => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'SendGrid API key with Mail permission', 'torqueharbor' ),
					'type'  => 'secret',
				),
			),
		),
		'amazon_ses' => array(
			'label'  => 'Amazon SES SMTP',
			'fields' => array(
				'region'        => array(
					'label'   => TQH_Guarded_Messages::tqh_get( 'SES SMTP region', 'torqueharbor' ),
					'type'    => 'select',
					'default' => 'us-east-1',
					'options' => tqh_mail_ses_regions(),
				),
				'smtp_username' => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Region-specific SMTP username', 'torqueharbor' ),
					'type'  => 'secret',
				),
				'smtp_password' => array(
					'label' => TQH_Guarded_Messages::tqh_get( 'Region-specific SMTP password', 'torqueharbor' ),
					'type'  => 'secret',
				),
			),
		),
	);
}

/**
 * Validates typed saved fields without performing a provider request.
 *
 * @since 1.0.0
 * @param string $provider Actual selected provider.
 * @param array  $config Complete private configuration.
 * @return array|WP_Error Unchanged validated configuration or safe error.
 */
function tqh_mail_validate_config( string $provider, array $config ) {
	$definitions = tqh_mail_definitions();
	if ( ! isset( $definitions[ $provider ] ) ) {
		return tqh_notifications_error( 'mail_provider' );
	}
	foreach ( $definitions[ $provider ]['fields'] as $key => $field ) {
		if ( ! is_string( $config[ $key ] ?? null ) || 4096 < strlen( $config[ $key ] ) || preg_match( '/[\x00-\x20\x7F]/', $config[ $key ] ) || ( isset( $field['options'] ) && ! isset( $field['options'][ $config[ $key ] ] ) ) ) {
			return tqh_notifications_error( 'mail_configuration' );
		}
	}
	if ( 'mailgun' === $provider && '' !== $config['domain'] && ( 253 < strlen( $config['domain'] ) || ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/Di', $config['domain'] ) ) ) {
		return tqh_notifications_error( 'mail_domain' );
	}
	return $config;
}

/**
 * Derives a private configuration-bound receipt fingerprint.
 *
 * @since 1.0.0
 * @param string $provider Selected provider.
 * @param array  $config Complete private settings.
 * @return string Nonreversible private test binding, never a credential.
 */
function tqh_mail_fingerprint( string $provider, array $config ): string {
	return hash_hmac( 'sha256', wp_json_encode( array( $provider, $config ) ), wp_salt( 'auth' ) );
}

/**
 * Reports truthful setup/test state without network traffic.
 *
 * @since 1.0.0
 * @param string $provider Selected provider.
 * @param array  $config Private settings.
 * @return array Safe factual public status.
 */
function tqh_mail_setup_status( string $provider, array $config ): array {
	$missing = array();
	foreach ( tqh_mail_definitions()[ $provider ]['fields'] as $key => $field ) {
		if ( ! is_string( $config[ $key ] ?? null ) || '' === trim( $config[ $key ] ) ) {
			$missing[] = $field['label'];
		}
	}
	$state   = $missing ? 'unconfigured' : 'configured_unverified';
	$message = $missing ? TQH_Guarded_Messages::tqh_get( 'Configure the sending account and provider setup. Live delivery awaits configuration and manual review.', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Credentials are saved. Connection authentication and recipient delivery have not been verified.', 'torqueharbor' );
	$proof   = get_option( 'tqh_mail_test_' . $provider, array() );
	if ( ! $missing && is_array( $proof ) && is_string( $proof['fingerprint'] ?? null ) && hash_equals( tqh_mail_fingerprint( $provider, $config ), $proof['fingerprint'] ) ) {
		if ( 'verified' === ( $proof['state'] ?? '' ) ) {
			$message = 'mailgun' === $provider ? TQH_Guarded_Messages::tqh_get( 'The API accepted a test-mode message. Actual recipient delivery remains unverified.', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'SMTP connection and authentication passed. Actual recipient delivery remains unverified.', 'torqueharbor' );
		} elseif ( 'failed' === ( $proof['state'] ?? '' ) ) {
			$state   = 'failed';
			$message = TQH_Guarded_Messages::tqh_get( 'The explicit connection test failed. Review sending permissions, credentials and provider setup. No recipient delivery was verified.', 'torqueharbor' );
		}
	}
	return array(
		'state'   => $state,
		'missing' => $missing,
		'message' => $message,
	);
}

/**
 * Reads full private credentials only for actual provider operations.
 *
 * @since 1.0.0
 * @param string $provider Selected provider.
 * @param bool   $allow_disabled Optional. Permit an explicit connection test while Off. Default false.
 * @return array|WP_Error Private validated complete setup or safe refusal.
 */
function tqh_mail_config( string $provider, bool $allow_disabled = false ) {
	if ( ! function_exists( 'tqh_admin_get_service_config' ) || ! isset( tqh_mail_definitions()[ $provider ] ) ) {
		return tqh_notifications_error( 'mail_unconfigured' );
	}
	$config = tqh_admin_get_service_config( $provider );
	if ( is_wp_error( $config ) || ! is_array( $config ) || ( ! $allow_disabled && true !== ( $config['enabled'] ?? false ) ) ) {
		return tqh_notifications_error( 'mail_disabled' );
	}
	$validated = tqh_mail_validate_config( $provider, $config );
	return is_wp_error( $validated ) || 'unconfigured' === tqh_mail_setup_status( $provider, $config )['state'] ? tqh_notifications_error( 'mail_unconfigured' ) : $validated;
}

/**
 * Registers actual credentials, warnings and explicit connection-test tools.
 *
 * @since 1.0.0
 */
function tqh_mail_register_settings(): void {
	if ( ! function_exists( 'tqh_admin_register_service' ) ) {
		return;
	}
	foreach ( tqh_mail_definitions() as $provider => $definition ) {
		$definition['feature'] = TQH_Guarded_Messages::tqh_get( 'Email notifications', 'torqueharbor' );
		foreach ( $definition['fields'] as &$field ) {
			$field += array(
				'default'  => '',
				'required' => true,
			);
		}
		unset( $field );
		$definition['validate'] = static function ( array $config ) use ( $provider ) {
			return tqh_mail_validate_config( $provider, $config );
		};
		$definition['status']   = static function ( array $config ) use ( $provider ): array {
			return tqh_mail_setup_status( $provider, $config );
		};
		tqh_admin_register_service( $provider, $definition );
		tqh_admin_register_tool(
			'mail_test_' . $provider,
			array(
				/* translators: %s: Actual selected provider label. */
				'label'       => sprintf( TQH_Guarded_Messages::tqh_get( 'Test %s connection', 'torqueharbor' ), $definition['label'] ),
				'description' => 'mailgun' === $provider ? TQH_Guarded_Messages::tqh_get( 'Submit one Mailgun test-mode request using the saved account. This does not send an email or verify recipient delivery.', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Connect to the saved SMTP account using verified TLS, authenticate, then disconnect without sending an email. This does not verify recipient delivery.', 'torqueharbor' ),
				'capability'  => 'tqh_manage_settings',
				'execute'     => static function ( TQH_Actor $actor, string $key ) use ( $provider ) {
					return tqh_mail_test_connection( $provider, $actor, $key );
				},
			)
		);
	}
}
