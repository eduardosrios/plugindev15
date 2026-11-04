<?php
/**
 * Optional aggregate funnel events with explicit independent browser consent.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders real per-channel opt-in/revocation controls for a clean public booking page.
 *
 * @since 1.0.0
 */
function tqh_analytics_render(): void {
	static $rendered = false;
	if ( $rendered ) {
		return;
	}
	$providers = array();
	foreach ( array( 'meta_pixel', 'google_analytics' ) as $provider ) {
		$config = tqh_d18_config( $provider );
		if ( ! is_wp_error( $config ) ) {
			$providers[ $provider ] = array(
				'id'   => $config[ 'meta_pixel' === $provider ? 'pixel_id' : 'measurement_id' ],
				'page' => $config['page_url'],
			);
		}
	}
	if ( ! $providers ) {
		return;
	}
	$rendered = true;
	wp_enqueue_script( 'tqh-d18-analytics', TQH_URL . 'assets/js/tqh-d18-analytics.js', array(), TQH_VERSION, true );
	wp_localize_script(
		'tqh-d18-analytics',
		'tqhD18Analytics',
		array(
			'providers'   => $providers,
			'inactive'    => __( 'Optional analytics are off. Booking remains available.', 'torqueharbor' ),
			'active'      => __( 'Selected aggregate booking events are enabled. Clear a checkbox to revoke consent.', 'torqueharbor' ),
			'unavailable' => __( 'Analytics stay off on this page to protect private URLs or because another tracker is already present.', 'torqueharbor' ),
		)
	);
	echo '<fieldset class="tqh-analytics"><legend>' . esc_html__( 'Optional booking analytics', 'torqueharbor' ) . '</legend><p>' . esc_html__( 'Allow aggregate booking-step events without customer, vehicle or booking details. Consent is optional and applies to this page visit.', 'torqueharbor' ) . '</p>';
	foreach ( array_keys( $providers ) as $provider ) {
		echo '<p><label><input type="checkbox" data-tqh-analytics="' . esc_attr( $provider ) . '"> ' . esc_html( 'meta_pixel' === $provider ? __( 'Allow Meta Pixel booking-step events', 'torqueharbor' ) : __( 'Allow Google Analytics booking-step events', 'torqueharbor' ) ) . '</label></p>';
	}
	echo '<p role="status" aria-live="polite">' . esc_html__( 'Optional analytics are off. Booking remains available.', 'torqueharbor' ) . '</p></fieldset>';
}
