<?php
/**
 * Explicit native Facebook identity controls for actual portal embedding.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders explicit link/login and current-account unlink controls, never email matching.
 *
 * @since 1.0.0
 */
function tqh_identity_facebook_render(): void {
	$config  = tqh_d18_config( 'facebook' );
	$user_id = get_current_user_id();
	echo '<section class="tqh-facebook-identity"><h3>' . esc_html__( 'Facebook access', 'torqueharbor' ) . '</h3><p>' . esc_html__( 'Link Facebook while signed in before using it to sign in. Email addresses never establish an account link.', 'torqueharbor' ) . '</p>';
	if ( ! is_wp_error( $config ) ) {
		echo '<p><a href="' . esc_url( tqh_identity_facebook_url( 0 < $user_id ? 'link' : 'login' ) ) . '">' . esc_html( 0 < $user_id ? __( 'Link a Facebook account', 'torqueharbor' ) : __( 'Sign in with a linked Facebook account', 'torqueharbor' ) ) . '</a></p>';
	} else {
		echo '<p>' . esc_html__( 'Facebook access is unavailable. Your normal WordPress sign-in remains available.', 'torqueharbor' ) . '</p>';
	}
	if ( 0 < $user_id ) {
		$page  = max( 1, min( 50000, (int) filter_input( INPUT_GET, 'tqh_identity_page', FILTER_VALIDATE_INT ) ) );
		$links = tqh_plugin()->tqh_records()->tqh_find_records(
			'external_identity',
			array(
				'owner_id' => $user_id,
				'archived' => 0,
				'status'   => 'active',
			),
			21,
			( $page - 1 ) * 20
		);
		if ( ! is_wp_error( $links ) ) {
			foreach ( array_slice( $links, 0, 20 ) as $link ) {
				if ( 'facebook' !== ( $link['data']['provider'] ?? '' ) ) {
					continue;
				}
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'tqh_facebook_unlink' );
				echo '<input type="hidden" name="action" value="tqh_facebook_unlink"><input type="hidden" name="id" value="' . esc_attr( $link['id'] ) . '"><input type="hidden" name="revision" value="' . esc_attr( $link['revision'] ) . '"><p>' . esc_html__( 'Linked Facebook account', 'torqueharbor' ) . ' <button type="submit">' . esc_html__( 'Unlink this account', 'torqueharbor' ) . '</button></p></form>';
			}
			if ( 1 < $page ) {
				echo '<a href="' . esc_url( add_query_arg( 'tqh_identity_page', $page - 1 ) ) . '">' . esc_html__( 'Previous accounts', 'torqueharbor' ) . '</a> ';
			}
			if ( 20 < count( $links ) ) {
				echo '<a href="' . esc_url( add_query_arg( 'tqh_identity_page', $page + 1 ) ) . '">' . esc_html__( 'More accounts', 'torqueharbor' ) . '</a>';
			}
		}
	}
	echo '</section>';
}
