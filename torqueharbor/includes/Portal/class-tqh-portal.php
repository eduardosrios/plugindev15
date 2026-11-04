<?php
/**
 * Public-safe portal mount and local assets.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads personalized account sections only through protected no-store requests.
 *
 * @since 1.0.0
 */
final class TQH_Portal {

	/**
	 * Installs fixed routes/settings and the late selected-producer registration hook.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'rest_api_init', array( 'TQH_Portal_API', 'tqh_register' ) );
		add_action( 'init', array( 'TQH_Portal_Settings', 'tqh_register' ), 6 );
		add_action( 'init', array( __CLASS__, 'tqh_ready' ), 11 );
	}

	/**
	 * Lets real selected producers register after deterministic module loading.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_ready(): void {
		do_action( 'tqh_portal_ready' );
	}

	/**
	 * Enqueues shared Portal assets without reading records or creating a session.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_enqueue_assets(): void {
		TQH_Public::tqh_register_assets();
		wp_enqueue_script( 'tqh-public-payments' );
		wp_enqueue_style( 'tqh-public-payments' );
		wp_enqueue_style( 'tqh-fields' );
		wp_enqueue_script( 'tqh-field-inputs' );
		wp_enqueue_style( 'tqh-portal', TQH_URL . 'assets/css/portal/portal.css', array( 'tqh-fields' ), TQH_VERSION );
		wp_enqueue_script( 'tqh-portal', TQH_URL . 'assets/js/portal/portal.js', array( 'jquery', 'wp-i18n', 'tqh-field-inputs', 'tqh-public-session' ), TQH_VERSION, true );
		wp_set_script_translations( 'tqh-portal', 'torqueharbor', TQH_PATH . 'languages' );
		if ( function_exists( 'tqh_estimates_render' ) ) {
			wp_enqueue_script( 'tqh-estimate-approval', TQH_URL . 'includes/Estimates/assets/approval.js', array(), TQH_VERSION, true );
		}
	}

	/**
	 * Renders navigation and an empty mount, without customer records or balances.
	 *
	 * @since 1.0.0
	 * @param array $attributes Optional. Initial section/customer_id hints; never authority.
	 * @return string Public-safe mount; personalized responses require the actual session.
	 */
	public static function tqh_render( array $attributes = array() ): string {
		self::tqh_enqueue_assets();
		$sections    = TQH_Portal_Model::tqh_sections();
		$section     = is_string( $attributes['section'] ?? null ) && isset( $sections[ $attributes['section'] ] ) ? $attributes['section'] : 'overview';
		$customer_id = is_int( $attributes['customer_id'] ?? null ) && 0 < $attributes['customer_id'] ? $attributes['customer_id'] : 0;
		$config      = array(
			'endpoint'    => rest_url( 'torqueharbor/v1/' ),
			'rest_nonce'  => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'section'     => $section,
			'customer_id' => $customer_id,
		);
		ob_start();
		echo '<section class="tqh-portal" data-tqh-portal="' . esc_attr( wp_json_encode( $config ) ) . '"><header class="tqh-portal-header"><h2>' . esc_html__( 'My TorqueHarbor account', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Your vehicles, appointments, work, documents and current balances in one place.', 'torqueharbor' ) . '</p></header><nav class="tqh-portal-nav" aria-label="' . esc_attr__( 'Account sections', 'torqueharbor' ) . '">';
		foreach ( $sections as $id => $label ) {
			if ( TQH_Portal_Settings::tqh_enabled( $id ) ) {
				echo '<button type="button" data-tqh-section="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</button>';
			}
		}
		echo '</nav><p class="tqh-portal-feedback" role="status">' . esc_html__( 'Opening your protected account session...', 'torqueharbor' ) . '</p><div class="tqh-portal-content"></div><footer><a href="' . esc_url( wp_login_url() ) . '">' . esc_html__( 'Sign in with WordPress', 'torqueharbor' ) . '</a> <a href="' . esc_url( wp_lostpassword_url() ) . '">' . esc_html__( 'Reset password', 'torqueharbor' ) . '</a></footer><noscript><p>' . esc_html__( 'Enable JavaScript to open the protected portal. You can still use WordPress sign-in and password reset.', 'torqueharbor' ) . '</p></noscript></section>';
		return (string) ob_get_clean();
	}
}
