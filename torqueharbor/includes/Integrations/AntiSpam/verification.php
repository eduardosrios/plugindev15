<?php
/**
 * Actual configured public-form challenge verification outside domain transactions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Selects exactly one enabled challenge provider without making a request.
 *
 * @since 1.0.0
 * @return array|WP_Error Disabled marker, complete account, or configuration failure.
 */
function tqh_antispam_config() {
	$selected = array();
	foreach ( array( 'turnstile', 'recaptcha' ) as $provider ) {
		$config = tqh_admin_get_service_config( $provider );
		if ( is_wp_error( $config ) ) {
			return tqh_d18_error( 'antispam_setup' );
		}
		if ( ! empty( $config['enabled'] ) ) {
			$selected[] = $provider;
		}
	}
	if ( ! $selected ) {
		return array( 'disabled' => true );
	}
	if ( 1 !== count( $selected ) ) {
		return tqh_d18_error( 'antispam_choose_one' );
	}
	$config = tqh_d18_config( $selected[0] );
	return is_wp_error( $config ) ? $config : array_merge(
		$config,
		array(
			'provider' => $selected[0],
			'disabled' => false,
		)
	);
}

/**
 * Validates exact provider facts without trusting browser success or forwarding IP data.
 *
 * @since 1.0.0
 * @param array  $facts Bounded decoded official response.
 * @param array  $config Current validated account and exact hostname.
 * @param string $action Fixed expected public workflow.
 * @param int    $now Captured current UTC timestamp.
 * @return bool Whether the actual challenge is successful, current and correctly bound.
 */
function tqh_antispam_valid_response( array $facts, array $config, string $action, int $now ): bool {
	if ( true !== ( $facts['success'] ?? false ) || ! is_string( $facts['hostname'] ?? null ) || strtolower( $facts['hostname'] ) !== $config['hostname'] || ! is_string( $facts['challenge_ts'] ?? null ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})$/D', $facts['challenge_ts'] ) ) {
		return false;
	}
	try {
		$challenge = new DateTimeImmutable( $facts['challenge_ts'] );
		$errors    = DateTimeImmutable::getLastErrors();
	} catch ( Exception $error ) {
		return false;
	}
	if ( false !== $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) {
		return false;
	}
	$age = $now - $challenge->getTimestamp();
	return 0 <= $age && ( 'turnstile' === $config['provider'] ? 300 : 120 ) > $age && ( 'turnstile' !== $config['provider'] || ( $facts['action'] ?? null ) === $action );
}

/**
 * Performs official single-use token verification before any protected domain mutation.
 *
 * @since 1.0.0
 * @param string $token Actual browser challenge token, never retained or logged.
 * @param string $action tqh_booking or tqh_lead, fixed by the server consumer.
 * @return array|WP_Error Explicit disabled/verified result, or fail-closed error.
 */
function tqh_antispam_verify( string $token, string $action ) {
	if ( ! in_array( $action, array( 'tqh_booking', 'tqh_lead' ), true ) ) {
		return tqh_d18_error( 'antispam_action' );
	}
	$config = tqh_antispam_config();
	if ( is_wp_error( $config ) || $config['disabled'] ) {
		return $config;
	}
	if ( '' === $token || 2048 < strlen( $token ) || preg_match( '/[\s\x00-\x1f\x7f]/', $token ) ) {
		return tqh_d18_error( 'antispam_token' );
	}
	$url = 'turnstile' === $config['provider'] ? 'https://challenges.cloudflare.com/turnstile/v0/siteverify' : 'https://www.google.com/recaptcha/api/siteverify';
	try {
		$response = wp_remote_post(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => 0,
				'sslverify'           => true,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => 32768,
				'body'                => array(
					'secret'   => $config['secret_key'],
					'response' => $token,
				),
			)
		);
	} catch ( Throwable $error ) {
		return tqh_d18_error( 'antispam_unavailable' );
	}
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return tqh_d18_error( 'antispam_unavailable' );
	}
	$facts = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $facts ) || ! tqh_antispam_valid_response( $facts, $config, $action, time() ) ) {
		return tqh_d18_error( 'antispam_rejected' );
	}
	return array(
		'disabled' => false,
		'verified' => true,
		'provider' => $config['provider'],
		'action'   => $action,
	);
}

/**
 * Renders the real provider widget only for complete selected setup.
 *
 * @since 1.0.0
 * @param string $action Server-owned booking or lead action.
 */
function tqh_antispam_render( string $action ): void {
	$config = tqh_antispam_config();
	if ( ! is_wp_error( $config ) && $config['disabled'] ) {
		return;
	}
	if ( is_wp_error( $config ) || ! in_array( $action, array( 'tqh_booking', 'tqh_lead' ), true ) ) {
		echo '<p role="alert">' . esc_html__( 'Spam protection needs configuration. Please contact the business before submitting this form.', 'torqueharbor' ) . '</p>';
		return;
	}
	wp_enqueue_script( 'tqh-d18-antispam', TQH_URL . 'assets/js/tqh-d18-antispam.js', array(), TQH_VERSION, true );
	wp_localize_script(
		'tqh-d18-antispam',
		'tqhD18AntiSpam',
		array(
			'expired'     => __( 'The challenge expired. Please complete it again.', 'torqueharbor' ),
			'unavailable' => __( 'Spam protection is unavailable. Please try again.', 'torqueharbor' ),
			'load_error'  => __( 'Spam protection could not load. Please try again.', 'torqueharbor' ),
		)
	);
	echo '<div class="tqh-antispam" data-provider="' . esc_attr( $config['provider'] ) . '" data-sitekey="' . esc_attr( $config['site_key'] ) . '" data-action="' . esc_attr( $action ) . '"><span>' . esc_html__( 'Complete the spam protection challenge before submitting.', 'torqueharbor' ) . '</span><input type="hidden" name="tqh_antispam_token" value=""><div class="tqh-antispam-widget"></div><p role="status" aria-live="polite"></p></div>';
}
