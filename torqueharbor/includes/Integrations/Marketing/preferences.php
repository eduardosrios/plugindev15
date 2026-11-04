<?php
/**
 * Native current-account preference controls for parent-owned customer portals.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders a real nonce-protected owner/manager preference editor.
 *
 * @since 1.0.0
 * @param int $customer_id Actual portal customer, verified again on submission.
 */
function tqh_marketing_render_preference( int $customer_id ): void {
	$actor    = TQH_Actor::tqh_current_user();
	$customer = tqh_plugin()->tqh_records()->tqh_get_record( 'customer', $customer_id );
	if ( is_wp_error( $customer ) || null === $customer || 0 >= $actor->tqh_user_id() || ( $customer['owner_id'] !== $actor->tqh_user_id() && ! $actor->tqh_can( 'tqh_manage_customers' ) ) ) {
		return;
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tqh-marketing-preference"><fieldset><legend>' . esc_html__( 'Promotion preferences', 'torqueharbor' ) . '</legend>';
	wp_nonce_field( 'tqh_marketing_preference' );
	echo '<input type="hidden" name="action" value="tqh_marketing_preference"><input type="hidden" name="customer_id" value="' . esc_attr( $customer['id'] ) . '"><input type="hidden" name="revision" value="' . esc_attr( $customer['revision'] ) . '"><p><label><input type="checkbox" name="granted" value="1" ' . checked( true, $customer['data']['consent_marketing'] ?? false, false ) . '> ' . esc_html__( 'I want vehicle-service promotions by email. I can withdraw this choice at any time.', 'torqueharbor' ) . '</label></p><p>' . esc_html__( 'Only a verified current email is eligible. Mailchimp may require its own confirmation. Remote updates await the configured provider; local bookings do not depend on them.', 'torqueharbor' ) . '</p><button type="submit">' . esc_html__( 'Save promotion preference', 'torqueharbor' ) . '</button></fieldset></form>';
}

/**
 * Submits actual native preference changes through the guarded ownership command.
 *
 * @since 1.0.0
 */
function tqh_marketing_preference_route(): void {
	check_admin_referer( 'tqh_marketing_preference' );
	$id       = filter_input( INPUT_POST, 'customer_id', FILTER_VALIDATE_INT );
	$revision = filter_input( INPUT_POST, 'revision', FILTER_VALIDATE_INT );
	$granted  = filter_input( INPUT_POST, 'granted', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
	if ( filter_has_var( INPUT_POST, 'granted' ) && null === $granted ) {
		wp_die( esc_html__( 'The preference was not saved. Reload the current customer profile and try again.', 'torqueharbor' ) );
	}
	$result = tqh_plugin()->tqh_commands()->tqh_execute(
		'marketing.preference',
		array(
			'customer_id' => $id,
			'revision'    => $revision,
			'granted'     => null === $granted ? false : $granted,
		),
		TQH_Actor::tqh_current_user(),
		wp_generate_uuid4()
	);
	if ( is_wp_error( $result ) ) {
		wp_die( esc_html__( 'The preference was not saved. Reload the current customer profile and try again.', 'torqueharbor' ) );
	}
	$referer = wp_get_referer();
	wp_safe_redirect( $referer ? $referer : home_url( '/' ) );
	exit;
}
