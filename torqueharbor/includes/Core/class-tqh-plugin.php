<?php
/**
 * Plugin lifecycle, services and deterministic module bootstrap.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Provides shared domain services without exposing raw database access to clients.
 *
 * @since 1.0.0
 */
final class TQH_Plugin {
	/**
	 * Shared plugin instance.
	 *
	 * @var TQH_Plugin|null
	 */
	private static $tqh_shared = null;
	/**
	 * Guarded commands.
	 *
	 * @var TQH_Command_Bus
	 */
	private $tqh_bus;
	/**
	 * Strict read/outbox facade.
	 *
	 * @var TQH_Records
	 */
	private $tqh_record_service;
	/**
	 * Whether modules have loaded.
	 *
	 * @var bool
	 */
	private $tqh_loaded = false;

	/**
	 * Initializes services without opening a database connection.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		$this->tqh_bus            = new TQH_Command_Bus();
		$this->tqh_record_service = new TQH_Records( $this->tqh_bus );
	}

	/**
	 * Retrieves the shared plugin service container.
	 *
	 * @since 1.0.0
	 *
	 * @return TQH_Plugin Shared services.
	 */
	public static function tqh_instance() {
		if ( null === self::$tqh_shared ) {
			self::$tqh_shared = new self();
		}
		return self::$tqh_shared;
	}

	/**
	 * Retrieves the guarded command service.
	 *
	 * @since 1.0.0
	 *
	 * @return TQH_Command_Bus Shared command service.
	 */
	public function tqh_commands() {
		return $this->tqh_bus;
	}

	/**
	 * Retrieves strict bounded domain reads and outbox persistence.
	 *
	 * @since 1.0.0
	 *
	 * @return TQH_Records Shared record facade.
	 */
	public function tqh_records() {
		return $this->tqh_record_service;
	}

	/**
	 * Loads only selected owned module bootstraps in a fixed order.
	 *
	 * @since 1.0.0
	 */
	public function tqh_bootstrap() {
		if ( $this->tqh_loaded ) {
			return;
		}
		$this->tqh_loaded = true;
		$modules          = array(
			'Customers'     => 'customers',
			'Vehicles'      => 'vehicles',
			'Leads'         => 'leads',
			'Files'         => 'files',
			'Catalog'       => 'catalog',
			'Pricing'       => 'pricing',
			'Locations'     => 'locations',
			'Resources'     => 'resources',
			'Availability'  => 'availability',
			'Bookings'      => 'bookings',
			'Rentals'       => 'rentals',
			'Inspections'   => 'inspections',
			'Finance'       => 'finance',
			'Documents'     => 'documents',
			'WorkOrders'    => 'work_orders',
			'Estimates'     => 'estimates',
			'Maintenance'   => 'maintenance',
			'Packages'      => 'packages',
			'Recurrence'    => 'recurrence',
			'Cart'          => 'cart',
			'Waitlist'      => 'waitlist',
			'Discounts'     => 'discounts',
			'Vouchers'      => 'vouchers',
			'Feedback'      => 'feedback',
			'Access'        => 'access',
			'Portal'        => 'portal',
			'Notifications' => 'notifications',
			'API'           => 'api',
			'Integrations'  => 'integrations',
			'Calendar'      => 'calendar',
			'Blocks'        => 'blocks',
			'Widgets'       => 'widgets',
			'Public'        => 'public',
			'Reports'       => 'reports',
			'Portability'   => 'portability',
			'Demo'          => 'demo',
			'Admin'         => 'admin',
		);
		foreach ( $modules as $directory => $name ) {
			$file = TQH_PATH . 'includes/' . $directory . '/bootstrap.php';
			if ( is_file( $file ) ) {
				require_once $file;
				$callback = 'tqh_' . $name . '_bootstrap';
				if ( function_exists( $callback ) ) {
					call_user_func( $callback, $this );
				}
			}
		}
		/**
		 * Registers domain commands after every selected module is loaded.
		 *
		 * @since 1.0.0
		 *
		 * @param TQH_Command_Bus $commands Shared command registration service.
		 */
		do_action( 'tqh_register_commands', $this->tqh_bus );
		add_action( 'rest_api_init', array( $this, 'tqh_register_api' ) );
		add_action( 'admin_notices', array( $this, 'tqh_schema_notice' ) );
	}

	/**
	 * Installs schema and role capabilities on authorized plugin activation.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_activate() {
		$result = TQH_Schema::tqh_install();
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), esc_html__( 'TorqueHarbor activation failed', 'torqueharbor' ), array( 'back_link' => true ) );
		}
		self::tqh_install_capabilities();
	}

	/**
	 * Stops owned scheduled delivery without deleting business records.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_deactivate() {
		remove_action( 'shutdown', array( 'TQH_Notifications', 'tqh_schedule' ) );
		remove_action( 'shutdown', array( 'TQH_Availability', 'tqh_schedule' ) );
		$hooks = array(
			'tqh_dispatch_outbox',
			'tqh_notifications_watchdog',
			'tqh_notifications_retention',
			'tqh_maintenance_due',
			'tqh_maintenance_daily',
			'tqh_maintenance_continue',
			'tqh_lead_retention',
			'tqh_waitlist_expire',
			'tqh_expire_reservations',
			'tqh_messaging_retention',
		);
		foreach ( $hooks as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * Installs least-privilege plugin roles and administrator capabilities.
	 *
	 * @since 1.0.0
	 */
	private static function tqh_install_capabilities() {
		$all         = array( 'tqh_manage_settings', 'tqh_manage_bookings', 'tqh_manage_customers', 'tqh_manage_vehicles', 'tqh_manage_work_orders', 'tqh_manage_rentals', 'tqh_view_reports', 'tqh_manage_catalog', 'tqh_manage_payments', 'tqh_manage_imports', 'tqh_manage_staff', 'tqh_view_own' );
		$operational = array_diff( $all, array( 'tqh_manage_settings', 'tqh_manage_catalog', 'tqh_manage_imports', 'tqh_manage_staff' ) );
		add_role( 'tqh_supervisor', TQH_Guarded_Messages::tqh_get( 'Vehicle supervisor', 'torqueharbor' ), array( 'read' => true ) );
		add_role( 'tqh_technician', TQH_Guarded_Messages::tqh_get( 'Vehicle technician', 'torqueharbor' ), array( 'read' => true ) );
		add_role(
			'tqh_customer',
			TQH_Guarded_Messages::tqh_get( 'Vehicle customer', 'torqueharbor' ),
			array(
				'read'         => true,
				'tqh_view_own' => true,
			)
		);
		foreach ( array(
			'administrator'  => array_merge( $all, array( 'tqh_edit_own_profile', 'tqh_edit_own_schedule', 'tqh_edit_own_special_days', 'tqh_edit_own_days_off', 'tqh_manage_own_bookings', 'tqh_view_own_customers' ) ),
			'tqh_supervisor' => $operational,
			'tqh_technician' => array( 'tqh_view_own' ),
			'tqh_customer'   => array( 'tqh_view_own' ),
		) as $role_name => $capabilities ) {
			$role = get_role( $role_name );
			if ( null !== $role ) {
				foreach ( $capabilities as $capability ) {
					$role->add_cap( $capability );
				}
			}
		}
	}

	/**
	 * Registers a protected readiness endpoint, not a generic mutation API.
	 *
	 * @since 1.0.0
	 */
	public function tqh_register_api() {
		register_rest_route(
			'torqueharbor/v1',
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'tqh_api_status' ),
				'permission_callback' => array( $this, 'tqh_api_permission' ),
			)
		);
	}

	/**
	 * Checks actual configuration capability for readiness details.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether the current user may inspect configuration.
	 */
	public function tqh_api_permission() {
		return current_user_can( 'tqh_manage_settings' );
	}

	/**
	 * Returns versioned readiness without exposing connection details.
	 *
	 * @since 1.0.0
	 *
	 * @return WP_REST_Response Safe readiness payload.
	 */
	public function tqh_api_status() {
		return new WP_REST_Response(
			array(
				'version'      => TQH_VERSION,
				'schema_ready' => TQH_VERSION === get_option( 'tqh_schema_version' ),
			)
		);
	}

	/**
	 * Explains a missing schema without silently creating a guard during a command.
	 *
	 * @since 1.0.0
	 */
	public function tqh_schema_notice() {
		if ( current_user_can( 'activate_plugins' ) && TQH_VERSION !== get_option( 'tqh_schema_version' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'TorqueHarbor requires database setup. Reactivate the plugin before changing vehicle records.', 'torqueharbor' ) . '</p></div>';
		}
	}
}
