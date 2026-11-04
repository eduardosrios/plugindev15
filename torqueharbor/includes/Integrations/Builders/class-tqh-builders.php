<?php
/**
 * Load-safe native host registration coordinator.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads optional host subclasses only at actual host registration boundaries.
 *
 * @since 1.0.0
 */
final class TQH_Builders {
	/**
	 * Installs callbacks without requiring any optional builder to be present.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'init', array( __CLASS__, 'tqh_assets' ), 5 );
		add_action( 'init', array( 'TQH_Blocks', 'tqh_register' ), 10 );
		add_action( 'widgets_init', array( __CLASS__, 'tqh_widgets' ) );
		add_action( 'rest_api_init', array( 'TQH_Embed', 'tqh_routes' ) );
		add_action( 'elementor/widgets/register', array( __CLASS__, 'tqh_elementor' ) );
		add_action( 'elementor/preview/enqueue_scripts', array( __CLASS__, 'tqh_preview_assets' ) );
		add_action( 'vc_before_init', array( 'TQH_WPBakery_Embed', 'tqh_register' ) );
		add_action( 'vc_frontend_editor_enqueue_js_css', array( __CLASS__, 'tqh_preview_assets' ) );
		add_action( 'vc_load_iframe_jscss', array( __CLASS__, 'tqh_preview_assets' ) );
	}

	/**
	 * Registers the scoped dynamic insertion bridge without loading it globally.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_assets(): void {
		wp_register_script( 'tqh-embed-hosts', plugins_url( 'assets/hosts.js', __FILE__ ), array( 'jquery' ), '1.0.0', true );
	}

	/**
	 * Preloads the shared runtime before a first native dynamic insertion.
	 *
	 * Preview HTML arrives after the document's asset collection has finished.
	 * These assets mount only actual inserted views and introduce no domain writes.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_preview_assets(): void {
		if ( class_exists( 'TQH_Public' ) ) {
			TQH_Public::tqh_enqueue();
		}
		if ( class_exists( 'TQH_Portal' ) && is_callable( array( 'TQH_Portal', 'tqh_enqueue_assets' ) ) ) {
			TQH_Portal::tqh_enqueue_assets();
		}
		wp_enqueue_script( 'tqh-embed-hosts' );
	}

	/**
	 * Registers the classic widget when WordPress's widget base is available.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_widgets(): void {
		if ( class_exists( 'WP_Widget' ) ) {
			require_once dirname( __DIR__, 2 ) . '/Widgets/class-tqh-classic-widget.php';
			register_widget( 'TQH_Classic_Widget' );
		}
	}

	/**
	 * Adds actual native Elementor widget instances.
	 *
	 * @since 1.0.0
	 * @param object $manager Actual Elementor widgets manager.
	 */
	public static function tqh_elementor( $manager ): void {
		if ( class_exists( '\Elementor\Widget_Base' ) ) {
			require_once __DIR__ . '/class-tqh-elementor-embed.php';
			require_once __DIR__ . '/class-tqh-elementor-booking.php';
			require_once __DIR__ . '/class-tqh-elementor-catalog.php';
			require_once __DIR__ . '/class-tqh-elementor-portal.php';
			$manager->register( new TQH_Elementor_Booking() );
			$manager->register( new TQH_Elementor_Catalog() );
			$manager->register( new TQH_Elementor_Portal() );
		}
	}
}
