<?php
/**
 * Shared public renderer and external asset mounting boundary.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Supplies the same semantic booking interface to every native host.
 *
 * @since 1.0.0
 */
final class TQH_Public {
	/**
	 * Registers shared assets, shortcodes and the actual public API.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual initialized services.
	 * @return void
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'tqh_register_assets' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'tqh_register_assets' ) );
		TQH_Public_API::tqh_bootstrap( $plugin );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'tqh_enqueue' ) );
		add_action( 'elementor/preview/enqueue_scripts', array( __CLASS__, 'tqh_enqueue' ) );
		add_action( 'elementor/editor/after_enqueue_scripts', array( __CLASS__, 'tqh_enqueue' ) );
		foreach ( array(
			'torqueharbor_booking' => 'booking',
			'torqueharbor_catalog' => 'catalog',
			'torqueharbor_portal'  => 'portal',
		) as $tag => $view ) {
			add_shortcode(
				$tag,
				static function ( $attributes ) use ( $view ): string {
					$attributes         = is_array( $attributes ) ? $attributes : array();
					$attributes['view'] = $view;
					return tqh_public_render( $attributes );
				}
			);
		}
	}

	/**
	 * Registers local shared assets without injecting inline essential code.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_register_assets(): void {
		wp_register_style( 'tqh-fields', TQH_URL . 'assets/css/fields/fields.css', array(), TQH_VERSION );
		wp_register_script( 'tqh-field-inputs', TQH_URL . 'assets/js/fields/inputs.js', array( 'jquery' ), TQH_VERSION, true );
		wp_localize_script( 'tqh-field-inputs', 'tqhFieldForms', array( 'required' => __( 'Choose at least one answer.', 'torqueharbor' ) ) );
		wp_register_style( 'tqh-public', TQH_URL . 'assets/css/public/booking.css', array( 'tqh-fields' ), TQH_VERSION );
		wp_register_style( 'tqh-public-payments', TQH_URL . 'assets/css/public/payments.css', array(), TQH_VERSION );
		wp_register_script( 'tqh-payments-square', TQH_URL . 'assets/js/payments/square.js', array( 'wp-i18n' ), TQH_VERSION, true );
		wp_set_script_translations( 'tqh-payments-square', 'torqueharbor', TQH_PATH . 'languages' );
		wp_register_script( 'tqh-public-payments', TQH_URL . 'assets/js/public/payments.js', array( 'wp-i18n', 'tqh-payments-square', 'tqh-public-session' ), TQH_VERSION, true );
		wp_set_script_translations( 'tqh-public-payments', 'torqueharbor', TQH_PATH . 'languages' );
		wp_register_script( 'tqh-public-session', TQH_URL . 'assets/js/public/session.js', array(), TQH_VERSION, true );
		wp_register_style( 'tqh-maps', TQH_URL . 'assets/css/maps/maps.css', array(), TQH_VERSION );
		wp_register_script( 'tqh-maps', TQH_URL . 'assets/js/maps/maps.js', array(), TQH_VERSION, true );
		wp_register_script( 'tqh-public-visits', TQH_URL . 'assets/js/public/visits.js', array( 'wp-i18n', 'tqh-field-inputs' ), TQH_VERSION, true );
		wp_set_script_translations( 'tqh-public-visits', 'torqueharbor', TQH_PATH . 'languages' );
		wp_register_script( 'tqh-public', TQH_URL . 'assets/js/public/booking.js', array( 'wp-i18n', 'tqh-field-inputs', 'tqh-public-session', 'tqh-maps', 'tqh-public-visits' ), TQH_VERSION, true );
		wp_set_script_translations( 'tqh-public', 'torqueharbor', TQH_PATH . 'languages' );
	}

	/**
	 * Loads the shared interface in the actual rendering or editor context.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_enqueue(): void {
		self::tqh_register_assets();
		wp_enqueue_style( 'tqh-public' );
		wp_enqueue_style( 'tqh-maps' );
		wp_enqueue_script( 'tqh-public' );
		wp_enqueue_script( 'tqh-public-payments' );
		wp_enqueue_style( 'tqh-public-payments' );
	}

	/**
	 * Returns escaped semantic markup and safe external runtime configuration.
	 *
	 * The root contains no personalized customer data. The protected model is
	 * retrieved after an actual session starts; hosts cannot cache portal data
	 * into a public static preview. Essential configuration survives wp_kses.
	 *
	 * @since 1.0.0
	 * @param array $attributes Fixed shared embed attributes.
	 * @return string Actual shared interface or a safe current selection error.
	 */
	public static function tqh_render( array $attributes ): string {
		$attributes = TQH_Public_Attributes::tqh_normalize( $attributes );
		if ( is_wp_error( $attributes ) ) {
			return '<p class="tqh-public-error" role="status">' . esc_html( $attributes->get_error_message() ) . '</p>';
		}
		$actor = TQH_Public_Session::tqh_actor();
		$valid = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $attributes, $actor ): array {
				TQH_Public_Attributes::tqh_records( $unit, $attributes, $actor );
				return array( 'valid' => true );
			}
		);
		if ( is_wp_error( $valid ) ) {
			return '<p class="tqh-public-error" role="status">' . esc_html( $valid->get_error_message() ) . '</p>';
		}
		if ( 'portal' === $attributes['view'] ) {
			return self::tqh_portal( $attributes );
		}
		self::tqh_enqueue();
		$id     = wp_unique_id( 'tqh-public-' );
		$title  = 'catalog' === $attributes['view'] ? __( 'Find your next vehicle service', 'torqueharbor' ) : ( 'portal' === $attributes['view'] ? __( 'Your vehicles and service', 'torqueharbor' ) : __( 'Book your vehicle service', 'torqueharbor' ) );
		$config = array(
			'attributes' => $attributes,
			'endpoint'   => rest_url( 'torqueharbor/v1/public/' ),
			'rest_nonce' => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'css_url'    => TQH_URL . 'assets/css/public/booking.css?ver=' . rawurlencode( TQH_VERSION ),
		);
		ob_start();
		?>
		<section class="tqh-public" data-tqh-public-root data-tqh-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>" aria-labelledby="<?php echo esc_attr( $id ); ?>-title">
			<?php if ( $attributes['popup'] ) : ?>
				<button type="button" class="tqh-public-primary" data-tqh-open aria-controls="<?php echo esc_attr( $id ); ?>-dialog"><?php echo esc_html( $attributes['trigger_label'] ); ?></button>
				<dialog class="tqh-public-dialog" id="<?php echo esc_attr( $id ); ?>-dialog" aria-labelledby="<?php echo esc_attr( $id ); ?>-title">
			<?php endif; ?>
			<div class="tqh-public-shell">
				<header class="tqh-public-header">
					<div><p class="tqh-public-eyebrow"><?php esc_html_e( 'TorqueHarbor', 'torqueharbor' ); ?></p><h2 id="<?php echo esc_attr( $id ); ?>-title"><?php echo esc_html( $title ); ?></h2><p><?php esc_html_e( 'Choose your service. Review the details. Keep everything connected to your vehicle.', 'torqueharbor' ); ?></p></div>
					<?php if ( $attributes['popup'] ) : ?>
						<button type="button" class="tqh-public-close" data-tqh-close aria-label="<?php esc_attr_e( 'Close booking', 'torqueharbor' ); ?>">&#215;</button>
					<?php endif; ?>
				</header>
				<ol class="tqh-public-steps" data-tqh-steps aria-label="<?php esc_attr_e( 'Booking progress', 'torqueharbor' ); ?>">
					<?php foreach ( array( __( 'Service & vehicle', 'torqueharbor' ), __( 'Date & time', 'torqueharbor' ), __( 'Details', 'torqueharbor' ), __( 'Review & payment', 'torqueharbor' ), __( 'Result', 'torqueharbor' ) ) as $index => $label ) : ?>
						<li data-tqh-step="<?php echo esc_attr( $index ); ?>"<?php echo 0 === $index ? ' aria-current="step"' : ''; ?>><span><?php echo esc_html( $index + 1 ); ?></span><?php echo esc_html( $label ); ?></li>
					<?php endforeach; ?>
				</ol>
				<div class="tqh-public-security" data-tqh-security>
				<?php
				if ( function_exists( 'tqh_antispam_render' ) ) {
					tqh_antispam_render( 'tqh_booking' ); }
				?>
				</div>
				<div class="tqh-public-feedback" data-tqh-feedback role="status" aria-live="polite"></div>
				<div class="tqh-public-layout">
					<div class="tqh-public-content" data-tqh-content aria-busy="true"><p><?php esc_html_e( 'Loading current services…', 'torqueharbor' ); ?></p></div>
					<aside class="tqh-public-summary" data-tqh-summary aria-label="<?php esc_attr_e( 'Your selection', 'torqueharbor' ); ?>"><h3><?php esc_html_e( 'Your selection', 'torqueharbor' ); ?></h3><p><?php esc_html_e( 'Current prices and available times appear as you choose your service.', 'torqueharbor' ); ?></p></aside>
				</div>
				<noscript><p><?php esc_html_e( 'Enable JavaScript to check current availability and complete this booking form.', 'torqueharbor' ); ?></p></noscript>
			</div>
			<?php if ( $attributes['popup'] ) : ?>
				</dialog>
			<?php endif; ?>
		</section>
		<?php
		return (string) ob_get_clean();
	}
	/**
	 * Mounts the actual protected account, optionally inside the shared popup.
	 *
	 * @since 1.0.0
	 * @param array $attributes Normalized presentation attributes only.
	 * @return string Empty protected account mount and real popup controls.
	 */
	private static function tqh_portal( array $attributes ): string {
		if ( ! class_exists( 'TQH_Portal', false ) ) {
			return '<p role="status">' . esc_html__( 'Account services are temporarily unavailable.', 'torqueharbor' ) . '</p>';
		}
		$html = TQH_Portal::tqh_render();
		if ( ! $attributes['popup'] ) {
			return $html;
		}
		self::tqh_enqueue();
		$id = wp_unique_id( 'tqh-account-dialog-' );
		return '<section class="tqh-public" data-tqh-portal-popup><button type="button" class="tqh-public-primary" data-tqh-open aria-controls="' . esc_attr( $id ) . '">' . esc_html( $attributes['trigger_label'] ) . '</button><dialog class="tqh-public-dialog" id="' . esc_attr( $id ) . '" aria-label="' . esc_attr__( 'Customer account', 'torqueharbor' ) . '"><button type="button" class="tqh-public-close" data-tqh-close aria-label="' . esc_attr__( 'Close account', 'torqueharbor' ) . '">&#215;</button>' . $html . '</dialog></section>';
	}
}
