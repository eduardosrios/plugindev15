<?php
/**
 * Private optional D18 accounts and factual setup status.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Returns a bounded public failure without provider response bodies or secrets.
 *
 * @since 1.0.0
 * @param string $reason Fixed safe reason.
 * @return WP_Error Safe integration failure.
 */
function tqh_d18_error( string $reason ): WP_Error {
	return new WP_Error( 'tqh_integration_' . $reason, __( 'This integration could not complete the request. Review its setup and try again.', 'torqueharbor' ) );
}

/**
 * Defines only the selected installation-owned service fields.
 *
 * @since 1.0.0
 * @return array Fixed service definitions.
 */
function tqh_d18_definitions(): array {
	$text = static function ( string $label, bool $secret = false ): array {
		return array(
			'label'    => $label,
			'type'     => $secret ? 'secret' : 'text',
			'default'  => '',
			'required' => true,
		);
	};
	return array(
		'mailchimp'        => array(
			'label'  => 'Mailchimp',
			'fields' => array(
				'api_key'     => $text( __( 'API key', 'torqueharbor' ), true ),
				'audience_id' => $text( __( 'Audience ID', 'torqueharbor' ) ),
			),
		),
		'facebook'         => array(
			'label'  => 'Facebook login',
			'fields' => array(
				'app_id'      => $text( __( 'App ID', 'torqueharbor' ) ),
				'app_secret'  => $text( __( 'App secret', 'torqueharbor' ), true ),
				'api_version' => $text( __( 'Supported Graph API version (vNN.0)', 'torqueharbor' ) ),
			),
		),
		'meta_pixel'       => array(
			'label'  => 'Meta Pixel',
			'fields' => array(
				'pixel_id' => $text( __( 'Pixel ID', 'torqueharbor' ) ),
				'page_url' => $text( __( 'Clean public booking page URL (HTTPS, no query or fragment)', 'torqueharbor' ) ),
			),
		),
		'google_analytics' => array(
			'label'  => 'Google Analytics',
			'fields' => array(
				'measurement_id'     => $text( __( 'GA4 measurement ID', 'torqueharbor' ) ),
				'page_url'           => $text( __( 'Clean public booking page URL (HTTPS, no query or fragment)', 'torqueharbor' ) ),
				'manual_events_only' => array(
					'label'   => __( 'I disabled Enhanced Measurement and Google signals for this dedicated stream', 'torqueharbor' ),
					'type'    => 'checkbox',
					'default' => false,
				),
			),
		),
		'turnstile'        => array(
			'label'  => 'Cloudflare Turnstile',
			'fields' => array(
				'site_key'   => $text( __( 'Site key', 'torqueharbor' ) ),
				'secret_key' => $text( __( 'Secret key', 'torqueharbor' ), true ),
				'hostname'   => $text( __( 'Exact registered website hostname', 'torqueharbor' ) ),
			),
		),
		'recaptcha'        => array(
			'label'  => 'Google reCAPTCHA v2 checkbox',
			'fields' => array(
				'site_key'   => $text( __( 'v2 checkbox site key', 'torqueharbor' ) ),
				'secret_key' => $text( __( 'Secret key', 'torqueharbor' ), true ),
				'hostname'   => $text( __( 'Exact registered website hostname', 'torqueharbor' ) ),
			),
		),
	);
}

/**
 * Checks actual saved field shapes without any connectivity claim.
 *
 * @since 1.0.0
 * @param string $provider Fixed service identifier.
 * @param array  $config Private service values.
 * @return array|WP_Error Valid values or safe setup failure.
 */
function tqh_d18_validate( string $provider, array $config ) {
	$definitions = tqh_d18_definitions();
	if ( ! isset( $definitions[ $provider ] ) ) {
		return tqh_d18_error( 'provider' );
	}
	foreach ( $definitions[ $provider ]['fields'] as $key => $field ) {
		$value = $config[ $key ] ?? null;
		if ( 'checkbox' === $field['type'] ) {
			if ( ! is_bool( $value ) ) {
				return tqh_d18_error( 'setup' );
			}
			continue;
		}
		if ( ! is_string( $value ) || 4096 < strlen( $value ) || preg_match( '/[\s\x00-\x1f\x7f]/', $value ) ) {
			return tqh_d18_error( 'setup' );
		}
		if ( '' === $value ) {
			continue;
		}
		$pattern = match ( $key ) {
			'api_key' => '/^[a-fA-F0-9]{16,64}-us[0-9]{1,3}$/D',
			'audience_id' => '/^[a-zA-Z0-9]{1,64}$/D',
			'app_id', 'pixel_id' => '/^[1-9][0-9]{4,29}$/D',
			'app_secret' => '/^[a-fA-F0-9]{32}$/D',
			'api_version' => '/^v[1-9][0-9]{0,2}\.0$/D',
			'measurement_id' => '/^G-[A-Z0-9]{4,20}$/D',
			'hostname' => '/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/D',
			'site_key', 'secret_key' => '/^[a-zA-Z0-9_-]{10,256}$/D',
			default => null,
		};
		if ( null !== $pattern && ! preg_match( $pattern, $value ) ) {
			return tqh_d18_error( 'setup' );
		}
		if ( 'hostname' === $key && strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) !== $value ) {
			return tqh_d18_error( 'hostname' );
		}
		if ( 'page_url' === $key ) {
			$parts = wp_parse_url( $value );
			if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || ( $parts['host'] ?? '' ) !== wp_parse_url( home_url(), PHP_URL_HOST ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				return tqh_d18_error( 'public_page' );
			}
		}
	}
	return $config;
}

/**
 * Provides the real admin registry with non-secret missing-setup guidance.
 *
 * @since 1.0.0
 * @param string $provider Actual selected service.
 * @param array  $config Saved private configuration.
 * @return array Factual status; credentials never prove successful verification.
 */
function tqh_d18_status( string $provider, array $config ): array {
	$missing = array();
	foreach ( tqh_d18_definitions()[ $provider ]['fields'] as $key => $field ) {
		if ( ! empty( $field['required'] ) && '' === ( $config[ $key ] ?? '' ) ) {
			$missing[] = $field['label'];
		}
	}
	if ( 'google_analytics' === $provider && true !== ( $config['manual_events_only'] ?? false ) ) {
		$missing[] = __( 'Disable automatic Enhanced Measurement and signals in the dedicated GA stream', 'torqueharbor' );
	}
	if ( in_array( $provider, array( 'turnstile', 'recaptcha' ), true ) && ! empty( $config['enabled'] ) ) {
		$other = tqh_admin_get_service_config( 'turnstile' === $provider ? 'recaptcha' : 'turnstile' );
		if ( is_array( $other ) && ! empty( $other['enabled'] ) ) {
			$missing[] = __( 'Enable exactly one anti-spam provider', 'torqueharbor' );
		}
	}
	return array(
		'state'   => $missing ? 'unconfigured' : 'configured_unverified',
		'missing' => $missing,
		'message' => __( 'Use installation-owned setup. External connectivity and provider acceptance await configuration and manual review. Disabled services make no requests.', 'torqueharbor' ),
	);
}

/**
 * Refuses Off or incomplete service operations before any provider request.
 *
 * @since 1.0.0
 * @param string $provider Fixed selected service.
 * @return array|WP_Error Current complete enabled values.
 */
function tqh_d18_config( string $provider ) {
	$config = tqh_admin_get_service_config( $provider );
	if ( is_wp_error( $config ) || empty( $config['enabled'] ) ) {
		return tqh_d18_error( 'disabled' );
	}
	$valid = tqh_d18_validate( $provider, $config );
	return is_wp_error( $valid ) || tqh_d18_status( $provider, $config )['missing'] ? tqh_d18_error( 'setup' ) : $config;
}

/**
 * Registers shared setup once even when individual module bootstraps load separately.
 *
 * @since 1.0.0
 */
function tqh_d18_bootstrap_common(): void {
	static $registered = false;
	if ( ! $registered ) {
		add_action( 'init', 'tqh_d18_register_settings', 5 );
		$registered = true;
	}
}

/**
 * Exposes actual private settings and the existing dashboard warning mechanism.
 *
 * @since 1.0.0
 */
function tqh_d18_register_settings(): void {
	foreach ( tqh_d18_definitions() as $provider => $definition ) {
		$definition['feature']  = __( 'Consented marketing, verified account access and protected public forms', 'torqueharbor' );
		$definition['validate'] = static function ( array $config ) use ( $provider ) {
			return tqh_d18_validate( $provider, $config );
		};
		$definition['status']   = static function ( array $config ) use ( $provider ): array {
			return tqh_d18_status( $provider, $config );
		};
		tqh_admin_register_service( $provider, $definition );
	}
}
