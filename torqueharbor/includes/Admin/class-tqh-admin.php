<?php
/**
 * Administrative navigation, settings forms and truthful setup notices.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders shared administration around actual registered domain handlers.
 *
 * @since 1.0.0
 */
class TQH_Admin {
	/**
	 * Initialized domain services.
	 *
	 * @var TQH_Plugin
	 */
	private $tqh_plugin;

	/**
	 * Shared configuration registry.
	 *
	 * @var TQH_Admin_Registry
	 */
	private $tqh_registry;

	/**
	 * Registered WordPress screen hooks and their logical keys.
	 *
	 * @var array
	 */
	private $tqh_hooks = array();

	/**
	 * Current request's verified work-order menu capability.
	 *
	 * @var string|null
	 */
	private $tqh_work_order_capability = null;

	/**
	 * Current request's safe feedback.
	 *
	 * @var array
	 */
	private $tqh_feedback = array();

	/**
	 * Nonsecret presentation values retained after failed validation.
	 *
	 * @var array
	 */
	private $tqh_submitted = array();

	/**
	 * Registered form whose validation or execution needs review.
	 *
	 * @var string
	 */
	private $tqh_failed_group = '';

	/**
	 * Integration whose rejected form must remain visible.
	 *
	 * @var string
	 */
	private $tqh_failed_service = '';

	/**
	 * Public integration statuses indexed for the current settings render.
	 *
	 * @var array
	 */
	private $tqh_service_statuses = array();

	/**
	 * Stable keys retained when an operation has not established completion.
	 *
	 * @var array
	 */
	private $tqh_operation_keys = array();

	/**
	 * Nonsecret integration values retained after a rejected save.
	 *
	 * @var array
	 */
	private $tqh_service_submitted = array();

	/**
	 * Rejected browser values available only to their trusted owning renderer.
	 *
	 * @var array
	 */
	private $tqh_group_submitted = array();

	/**
	 * Creates the shared shell without loading any domain data.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin         $plugin Domain services.
	 * @param TQH_Admin_Registry $registry Shared registration/configuration API.
	 */
	public function __construct( TQH_Plugin $plugin, TQH_Admin_Registry $registry ) {
		$this->tqh_plugin   = $plugin;
		$this->tqh_registry = $registry;
	}

	/**
	 * Registers only the hooks owned by the administrative module.
	 *
	 * @since 1.0.0
	 */
	public function tqh_register_hooks() {
		add_action( 'admin_menu', array( $this, 'tqh_register_menus' ) );
		add_action( 'admin_init', array( $this, 'tqh_handle_request' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'tqh_enqueue' ) );
		add_action( 'admin_notices', array( $this, 'tqh_dashboard_notice' ) );
		add_action( 'wp_ajax_tqh_dismiss_service_notice', array( $this, 'tqh_dismiss_notice' ) );
		add_action( 'wp_ajax_tqh_toggle_service', array( $this, 'tqh_toggle_service' ) );
	}

	/**
	 * Returns the one ordered navigation definition used in both menus.
	 *
	 * @since 1.0.0
	 * @return array Page title, route and capability keyed by screen.
	 */
	public function tqh_pages() {
		return array(
			'overview'      => array( TQH_Guarded_Messages::tqh_get( 'Overview', 'torqueharbor' ), 'torqueharbor', 'tqh_view_own' ),
			'calendar'      => array( TQH_Guarded_Messages::tqh_get( 'Calendar', 'torqueharbor' ), 'torqueharbor-calendar', 'tqh_manage_bookings' ),
			'work_orders'   => array( TQH_Guarded_Messages::tqh_get( 'Work Orders', 'torqueharbor' ), 'torqueharbor-work-orders', $this->tqh_work_order_capability() ),
			'vehicles'      => array( TQH_Guarded_Messages::tqh_get( 'Vehicles', 'torqueharbor' ), 'torqueharbor-vehicles', 'tqh_manage_vehicles' ),
			'customers'     => array( TQH_Guarded_Messages::tqh_get( 'Customers', 'torqueharbor' ), 'torqueharbor-customers', 'tqh_manage_customers' ),
			'rentals'       => array( TQH_Guarded_Messages::tqh_get( 'Rentals', 'torqueharbor' ), 'torqueharbor-rentals', 'tqh_manage_rentals' ),
			'catalog'       => array( TQH_Guarded_Messages::tqh_get( 'Catalog', 'torqueharbor' ), 'torqueharbor-catalog', current_user_can( 'tqh_manage_catalog' ) ? 'tqh_manage_catalog' : 'tqh_manage_staff' ),
			'reports'       => array( TQH_Guarded_Messages::tqh_get( 'Reports', 'torqueharbor' ), 'torqueharbor-reports', 'tqh_view_reports' ),
			'settings'      => array( TQH_Guarded_Messages::tqh_get( 'Settings', 'torqueharbor' ), 'torqueharbor-settings', 'tqh_manage_settings' ),
			'advanced'      => array( TQH_Guarded_Messages::tqh_get( 'Advanced', 'torqueharbor' ), 'torqueharbor-advanced', 'tqh_manage_settings' ),
			'tools'         => array( TQH_Guarded_Messages::tqh_get( 'Tools', 'torqueharbor' ), 'torqueharbor-tools', 'tqh_manage_settings' ),
			'export_import' => array( TQH_Guarded_Messages::tqh_get( 'Export/Import', 'torqueharbor' ), 'torqueharbor-export-import', 'tqh_manage_imports' ),
			'instructions'  => array( TQH_Guarded_Messages::tqh_get( 'Instructions', 'torqueharbor' ), 'torqueharbor-instructions', 'tqh_view_own' ),
			'support'       => array( TQH_Guarded_Messages::tqh_get( 'Support', 'torqueharbor' ), 'torqueharbor-support', 'tqh_view_own' ),
		);
	}

	/**
	 * Allows an active staff account to reach its assignment-scoped job renderer.
	 *
	 * Manager authority is unchanged. Customer-only accounts do not gain a staff
	 * menu; every job read and command still checks the current actual assignment.
	 *
	 * @since 1.0.0
	 * @return string Existing capability required by the current account's menu.
	 */
	private function tqh_work_order_capability() {
		if ( current_user_can( 'tqh_manage_work_orders' ) ) {
			return 'tqh_manage_work_orders';
		}
		if ( null === $this->tqh_work_order_capability ) {
			$this->tqh_work_order_capability = 'tqh_manage_work_orders';
			$actor                           = TQH_Actor::tqh_current_user();
			if ( $actor->tqh_can( 'tqh_view_own' ) && class_exists( 'TQH_Access', false ) ) {
				$staff = $this->tqh_plugin->tqh_records()->tqh_snapshot(
					static function ( TQH_Unit_Of_Work $unit ) use ( $actor ) {
						return array( 'eligible' => array() !== TQH_Access::tqh_staff_resources( $unit, $actor ) );
					}
				);
				if ( ! is_wp_error( $staff ) && true === $staff['eligible'] ) {
					$this->tqh_work_order_capability = 'tqh_view_own';
				}
			}
		}
		return $this->tqh_work_order_capability;
	}

	/**
	 * Checks the exact registered destination and its current user capability.
	 *
	 * @since 1.0.0
	 * @param string $route Requested plugin page slug.
	 * @return bool Whether a real current destination is authorized.
	 */
	public function tqh_can_access_page( string $route ): bool {
		if ( ! current_user_can( 'tqh_view_own' ) ) {
			return false;
		}
		foreach ( $this->tqh_pages() as $screen => $page ) {
			if ( $route === $page[1] ) {
				return current_user_can( $page[2] ) && $this->tqh_has_screen( $screen );
			}
		}
		return false;
	}

	/**
	 * Checks whether a page has a real owned or domain renderer.
	 *
	 * @since 1.0.0
	 * @param string $screen Logical screen key.
	 * @return bool Whether usable rendering is registered.
	 */
	private function tqh_has_screen( $screen ) {
		return in_array( $screen, array( 'overview', 'settings', 'advanced', 'tools', 'instructions', 'support' ), true ) || false !== has_action( 'tqh_admin_render_' . $screen );
	}

	/**
	 * Registers the plugin-owned top-level menu and actual child destinations.
	 *
	 * @since 1.0.0
	 */
	public function tqh_register_menus() {
		$this->tqh_hooks[ add_menu_page( TQH_Guarded_Messages::tqh_get( 'TorqueHarbor', 'torqueharbor' ), TQH_Guarded_Messages::tqh_get( 'TorqueHarbor', 'torqueharbor' ), 'tqh_view_own', 'torqueharbor', array( $this, 'tqh_render_overview_page' ), 'dashicons-car', 56 ) ] = 'overview';
		foreach ( $this->tqh_pages() as $screen => $page ) {
			if ( ! $this->tqh_has_screen( $screen ) ) {
				continue;
			}
			$callback = 'overview' === $screen ? array( $this, 'tqh_render_overview_page' ) : function () use ( $screen ) {
				$this->tqh_render_page( $screen );
			};
			$hook     = add_submenu_page( 'torqueharbor', $page[0], $page[0], $page[2], $page[1], $callback );
			if ( is_string( $hook ) ) {
				$this->tqh_hooks[ $hook ] = $screen;
			}
		}
	}

	/**
	 * Renders the top-level Overview callback.
	 *
	 * @since 1.0.0
	 */
	public function tqh_render_overview_page() {
		$this->tqh_render_page( 'overview' );
	}

	/**
	 * Resolves a bundled product URL without assuming the current host path.
	 *
	 * @since 1.0.0
	 * @param string $relative Relative product file.
	 * @return string Bundled asset/document URL.
	 */
	public function tqh_url( $relative ) {
		return plugins_url( $relative, dirname( __DIR__, 2 ) . '/torqueharbor.php' );
	}

	/**
	 * Loads scoped assets on owned screens and the actual Dashboard warning.
	 *
	 * @since 1.0.0
	 * @param string $hook Current WordPress admin screen hook.
	 */
	public function tqh_enqueue( $hook ) {
		if ( ! current_user_can( 'tqh_view_own' ) ) {
			return;
		}
		$dependencies = array( 'jquery' );
		$styles       = array();
		$vendor_path  = dirname( __DIR__, 2 ) . '/assets/vendor/simplebar/';
		if ( isset( $this->tqh_hooks[ $hook ] ) && is_file( $vendor_path . 'simplebar.js' ) && is_file( $vendor_path . 'simplebar.css' ) ) {
			wp_enqueue_style( 'tqh-simplebar', $this->tqh_url( 'assets/vendor/simplebar/simplebar.css' ), array(), '1.0.0' );
			wp_enqueue_script( 'tqh-simplebar', $this->tqh_url( 'assets/vendor/simplebar/simplebar.js' ), array(), '1.0.0', true );
			$dependencies[] = 'tqh-simplebar';
			$styles[]       = 'tqh-simplebar';
		}
		if ( isset( $this->tqh_hooks[ $hook ] ) || ( 'index.php' === $hook && current_user_can( 'tqh_manage_settings' ) && $this->tqh_warning_statuses() ) ) {
			wp_enqueue_style( 'tqh-admin', $this->tqh_url( 'assets/css/admin/admin.css' ), $styles, '1.0.0' );
		}
		wp_enqueue_script( 'tqh-admin', $this->tqh_url( 'assets/js/admin/admin.js' ), $dependencies, '1.0.0', true );
		wp_localize_script(
			'tqh-admin',
			'tqhAdmin',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'noticeNonce'  => wp_create_nonce( 'tqh_dismiss_services' ),
				'lookupNonce'  => wp_create_nonce( 'tqh_identity_lookup' ),
				'lookupError'  => TQH_Guarded_Messages::tqh_get( 'Choices could not be loaded. Your current selection is unchanged. Try the search again.', 'torqueharbor' ),
				'lookupReady'  => TQH_Guarded_Messages::tqh_get( 'Choose a matching item from the list above.', 'torqueharbor' ),
				'lookupEmpty'  => TQH_Guarded_Messages::tqh_get( 'No matching choices on this page.', 'torqueharbor' ),
				'dismissError' => TQH_Guarded_Messages::tqh_get( 'The warning could not be dismissed permanently. It will remain available when you return.', 'torqueharbor' ),
				'supportUrl'   => 'https://codecanyon.net/user/webdesigntrade',
				'toggleOn'     => TQH_Guarded_Messages::tqh_get( 'On', 'torqueharbor' ),
				'toggleOff'    => TQH_Guarded_Messages::tqh_get( 'Off', 'torqueharbor' ),
				'toggleSaving' => TQH_Guarded_Messages::tqh_get( 'Saving the integration state…', 'torqueharbor' ),
				'toggleSaved'  => TQH_Guarded_Messages::tqh_get( 'The integration state was saved. Other form edits have not been saved.', 'torqueharbor' ),
				'toggleError'  => TQH_Guarded_Messages::tqh_get( 'The integration state could not be confirmed. Reopen settings to review the saved state before trying again. Other form edits have not been saved.', 'torqueharbor' ),
			)
		);
	}

	/**
	 * Renders one authorized shell around real content.
	 *
	 * @since 1.0.0
	 * @param string $screen Registered logical screen key.
	 */
	public function tqh_render_page( $screen ) {
		$pages = $this->tqh_pages();
		if ( ! isset( $pages[ $screen ] ) || ! current_user_can( $pages[ $screen ][2] ) || ! $this->tqh_has_screen( $screen ) ) {
			wp_die( esc_html__( 'You cannot access this TorqueHarbor page.', 'torqueharbor' ), 403 );
		}
		$title = $pages[ $screen ][0];
		require dirname( __DIR__, 2 ) . '/admin/views/shell.php';
	}

	/**
	 * Outputs only actual content supplied for this selected screen.
	 *
	 * @since 1.0.0
	 * @param string $screen Logical screen key.
	 */
	public function tqh_render_content( $screen ) {
		if ( 'settings' === $screen || 'advanced' === $screen ) {
			$this->tqh_render_settings( $screen );
		} elseif ( 'instructions' === $screen ) {
			require dirname( __DIR__, 2 ) . '/admin/views/instructions.php';
		} elseif ( 'tools' === $screen ) {
			$this->tqh_render_tools();
		} elseif ( 'support' === $screen ) {
			echo '<section class="tqh-panel"><h2>' . esc_html__( 'Get support', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Open the support page for help with TorqueHarbor.', 'torqueharbor' ) . '</p><a class="tqh-button tqh-button-primary" href="https://codecanyon.net/user/webdesigntrade" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open Support (opens in a new tab)', 'torqueharbor' ) . '</a></section>';
		} elseif ( 'overview' === $screen ) {
			echo '<section class="tqh-panel"><h2>' . esc_html__( 'Keep vehicle work connected', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Open an available workflow to manage vehicle services, work orders or rentals. Connection setup remains separate from the status of your bookings and payments.', 'torqueharbor' ) . '</p></section>';
		}
		/**
		 * Renders actual domain content outside command transactions.
		 *
		 * @since 1.0.0
		 * @param TQH_Plugin $plugin Domain services.
		 * @param string     $screen Authorized screen key.
		 */
		do_action( 'tqh_admin_render_' . $screen, $this->tqh_plugin, $screen );
	}

	/**
	 * Renders safe request feedback with no provider error payloads.
	 *
	 * @since 1.0.0
	 */
	public function tqh_render_feedback() {
		foreach ( $this->tqh_feedback as $feedback ) {
			echo '<div class="tqh-feedback tqh-feedback-' . esc_attr( $feedback['kind'] ) . '" role="status"><p>' . esc_html( $feedback['message'] ) . '</p></div>';
		}
	}

	/**
	 * Renders ordinary settings or actual Advanced categories.
	 *
	 * @since 1.0.0
	 * @param string $screen Settings or Advanced.
	 */
	private function tqh_render_settings( $screen ) {
		$groups = array();
		foreach ( $this->tqh_registry->tqh_groups() as $id => $group ) {
			if ( $screen === $group['page'] && current_user_can( $group['capability'] ) ) {
				$groups[ $id ] = $group;
			}
		}
		if ( 'settings' === $screen ) {
			$this->tqh_render_main_settings( $groups );
			return;
		}
		$categories = array();
		foreach ( $groups as $group ) {
			$categories[ sanitize_title( $group['category'] ) ] = $group['category'];
		}
		if ( 'advanced' === $screen && $categories ) {
			echo '<div class="tqh-tabs" role="tablist" aria-label="' . esc_attr__( 'Advanced categories', 'torqueharbor' ) . '">';
			foreach ( $categories as $key => $label ) {
				$active = isset( $groups[ $this->tqh_failed_group ] ) && $groups[ $this->tqh_failed_group ]['category'] === $label;
				echo '<button type="button" class="tqh-tab" id="tqh-tab-' . esc_attr( $key ) . '" role="tab" aria-controls="tqh-category-' . esc_attr( $key ) . '" aria-selected="false" tabindex="-1" data-tqh-active="' . esc_attr( $active ? 'true' : 'false' ) . '">' . esc_html( $label ) . '</button>';
			}
			echo '</div>';
		}
		foreach ( $categories as $key => $label ) {
			echo '<div class="tqh-category" id="tqh-category-' . esc_attr( $key ) . '"' . ( 'advanced' === $screen ? ' role="tabpanel" aria-labelledby="tqh-tab-' . esc_attr( $key ) . '"' : '' ) . '>';
			foreach ( $groups as $id => $group ) {
				if ( $label !== $group['category'] ) {
					continue;
				}
				$values = call_user_func( $group['read'] );
				echo '<section class="tqh-panel"><h2>' . esc_html( $group['label'] ) . '</h2>';
				if ( is_wp_error( $values ) || ! is_array( $values ) ) {
					echo '<p class="tqh-field-error">' . esc_html__( 'These settings could not be read safely. Review the affected configuration before continuing.', 'torqueharbor' ) . '</p></section>';
					continue;
				}
				echo '<form method="post">';
				$this->tqh_form_fields( 'group', $id );
				call_user_func( $group['render'], $values, isset( $this->tqh_group_submitted[ $id ] ) ? $this->tqh_group_submitted[ $id ] : array() );
				echo '<p><button class="tqh-button tqh-button-primary" type="submit">' . esc_html__( 'Save Changes', 'torqueharbor' ) . '</button></p></form></section>';
			}
			echo '</div>';
		}
		if ( 'advanced' === $screen && ! $groups ) {
			echo '<section class="tqh-panel"><h2>' . esc_html__( 'Advanced settings', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'There are no advanced controls available for your current access and installed workflows.', 'torqueharbor' ) . '</p></section>';
		}
	}

	/**
	 * Groups the existing Settings controls by the customer task they support.
	 *
	 * Unrecognized registrations retain a visible category instead of being lost.
	 * Panels stay mounted so changing tabs preserves unsaved browser values.
	 *
	 * @since 1.0.0
	 * @param array $groups Authorized registered Settings groups.
	 */
	private function tqh_render_main_settings( $groups ) {
		$categories       = array(
			'general'       => array(
				'label'    => TQH_Guarded_Messages::tqh_get( 'General', 'torqueharbor' ),
				'services' => array(),
			),
			'payments'      => array(
				'label'    => TQH_Guarded_Messages::tqh_get( 'Payments', 'torqueharbor' ),
				'services' => array( 'stripe', 'paypal', 'authorize_net', 'square', 'woocommerce' ),
			),
			'notifications' => array(
				'label'    => TQH_Guarded_Messages::tqh_get( 'Notifications', 'torqueharbor' ),
				'services' => array( 'mailgun', 'sendgrid', 'amazon_ses', 'twilio', 'vonage', 'whatsapp', 'telegram' ),
			),
			'locations'     => array(
				'label'    => TQH_Guarded_Messages::tqh_get( 'Locations', 'torqueharbor' ),
				'services' => array( 'google_maps' ),
			),
			'marketing'     => array(
				'label'    => TQH_Guarded_Messages::tqh_get( 'Marketing', 'torqueharbor' ),
				'services' => array( 'mailchimp', 'meta_pixel', 'google_analytics' ),
			),
			'access'        => array(
				'label'    => TQH_Guarded_Messages::tqh_get( 'Access and protection', 'torqueharbor' ),
				'services' => array( 'facebook', 'turnstile', 'recaptcha' ),
			),
		);
		$group_categories = array(
			'finance'       => 'payments',
			'pricing'       => 'payments',
			'notifications' => 'notifications',
			'locations'     => 'locations',
		);
		$services         = $this->tqh_registry->tqh_services();
		$assigned         = array();
		foreach ( $categories as $category ) {
			$assigned = array_merge( $assigned, $category['services'] );
		}
		$other = array_diff( array_keys( $services ), $assigned );
		if ( $other ) {
			$categories['integrations'] = array(
				'label'    => TQH_Guarded_Messages::tqh_get( 'Other integrations', 'torqueharbor' ),
				'services' => $other,
			);
		}
		foreach ( $categories as $key => $category ) {
			$categories[ $key ]['groups'] = array();
		}
		foreach ( $groups as $id => $group ) {
			$key = sanitize_title( $group['category'] );
			$key = isset( $group_categories[ $key ] ) ? $group_categories[ $key ] : $key;
			if ( ! isset( $categories[ $key ] ) ) {
				$categories[ $key ] = array(
					'label'    => $group['category'],
					'services' => array(),
					'groups'   => array(),
				);
			}
			$categories[ $key ]['groups'][] = $id;
		}
		foreach ( $this->tqh_registry->tqh_get_service_statuses() as $status ) {
			$this->tqh_service_statuses[ $status['id'] ] = $status;
		}
		echo '<p id="tqh-integration-toggle-help" class="tqh-description" hidden>' . esc_html__( 'On/Off saves immediately using the saved connection settings. Use Save Changes inside Connection settings to save other edits.', 'torqueharbor' ) . '</p><div class="tqh-tabs" role="tablist" aria-label="' . esc_attr__( 'Settings categories', 'torqueharbor' ) . '">';
		foreach ( $categories as $key => $category ) {
			$active = in_array( $this->tqh_failed_service, $category['services'], true ) || in_array( $this->tqh_failed_group, $category['groups'], true );
			echo '<button type="button" class="tqh-tab" id="tqh-tab-' . esc_attr( $key ) . '" role="tab" aria-controls="tqh-category-' . esc_attr( $key ) . '" aria-selected="false" tabindex="-1" data-tqh-active="' . esc_attr( $active ? 'true' : 'false' ) . '">' . esc_html( $category['label'] ) . '</button>';
		}
		echo '</div>';
		foreach ( $categories as $key => $category ) {
			echo '<div class="tqh-category" id="tqh-category-' . esc_attr( $key ) . '" role="tabpanel" aria-labelledby="tqh-tab-' . esc_attr( $key ) . '">';
			if ( 'general' === $key ) {
				$this->tqh_render_presentation();
				$this->tqh_render_statuses();
			}
			foreach ( $category['services'] as $id ) {
				if ( isset( $services[ $id ] ) ) {
					$this->tqh_render_service( $id, $services[ $id ] );
				}
			}
			foreach ( $category['groups'] as $id ) {
				$this->tqh_render_settings_group( $id, $groups[ $id ] );
			}
			echo '</div>';
		}
	}

	/**
	 * Renders one existing registered group with its original scoped save.
	 *
	 * @since 1.0.0
	 * @param string $id Registered group ID.
	 * @param array  $group Authorized trusted group definition.
	 */
	private function tqh_render_settings_group( $id, $group ) {
		$values = call_user_func( $group['read'] );
		echo '<section class="tqh-panel"><h2>' . esc_html( $group['label'] ) . '</h2>';
		if ( is_wp_error( $values ) || ! is_array( $values ) ) {
			echo '<p class="tqh-field-error">' . esc_html__( 'These settings could not be read safely. Review the affected configuration before continuing.', 'torqueharbor' ) . '</p></section>';
			return;
		}
		echo '<form method="post">';
		$this->tqh_form_fields( 'group', $id );
		call_user_func( $group['render'], $values, isset( $this->tqh_group_submitted[ $id ] ) ? $this->tqh_group_submitted[ $id ] : array() );
		echo '<p><button class="tqh-button tqh-button-primary" type="submit">' . esc_html__( 'Save Changes', 'torqueharbor' ) . '</button></p></form></section>';
	}

	/**
	 * Returns the customer-facing label for a safe integration status.
	 *
	 * @since 1.0.0
	 * @param string $state Registry status enum.
	 * @return string Translated status label.
	 */
	private function tqh_status_label( $state ) {
		$labels = array(
			'disabled'              => TQH_Guarded_Messages::tqh_get( 'Off', 'torqueharbor' ),
			'unconfigured'          => TQH_Guarded_Messages::tqh_get( 'Setup required', 'torqueharbor' ),
			'configured_unverified' => TQH_Guarded_Messages::tqh_get( 'Configured — not verified', 'torqueharbor' ),
			'verified'              => TQH_Guarded_Messages::tqh_get( 'Verified', 'torqueharbor' ),
			'failed'                => TQH_Guarded_Messages::tqh_get( 'Needs attention', 'torqueharbor' ),
		);
		return isset( $labels[ $state ] ) ? $labels[ $state ] : $labels['failed'];
	}

	/**
	 * Outputs the bounded public presentation form.
	 *
	 * @since 1.0.0
	 */
	private function tqh_render_presentation() {
		$values = $this->tqh_registry->tqh_get_presentation();
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Public presentation', 'torqueharbor' ) . '</h2><p class="tqh-description">' . esc_html__( 'Set the headings and accent used by the service catalog and customer portal. The administration header stays blue.', 'torqueharbor' ) . '</p>';
		if ( is_wp_error( $values ) ) {
			echo '<p class="tqh-field-error">' . esc_html( $values->get_error_message() ) . '</p></section>';
			return;
		}
		$labels = array(
			'catalog_heading' => TQH_Guarded_Messages::tqh_get( 'Catalog heading', 'torqueharbor' ),
			'portal_heading'  => TQH_Guarded_Messages::tqh_get( 'Portal heading', 'torqueharbor' ),
			'accent_color'    => TQH_Guarded_Messages::tqh_get( 'Accent color', 'torqueharbor' ),
		);
		echo '<form method="post">';
		$this->tqh_form_fields( 'presentation', 'presentation', $values['_revision'] );
		foreach ( $labels as $key => $label ) {
			$value = isset( $this->tqh_submitted[ $key ] ) ? $this->tqh_submitted[ $key ] : $values[ $key ];
			echo '<div class="tqh-field"><label for="tqh-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label><div><input id="tqh-' . esc_attr( $key ) . '" name="tqh_values[' . esc_attr( $key ) . ']" type="text" value="' . esc_attr( $value ) . '" required' . ( 'accent_color' === $key ? ' pattern="#[a-fA-F0-9]{6}" maxlength="7" aria-describedby="tqh-accent-help"' : '' ) . '>';
			if ( 'accent_color' === $key ) {
				echo '<p id="tqh-accent-help" class="tqh-help">' . esc_html__( 'Use a six-digit color such as #1047DC. Keep important text and actions readable.', 'torqueharbor' ) . '</p>';
			}
			echo '</div></div>';
		}
		echo '<p class="tqh-save-row"><button type="submit" class="tqh-button tqh-button-primary">' . esc_html__( 'Save Changes', 'torqueharbor' ) . '</button></p></form></section>';
	}

	/**
	 * Outputs one registered integration form without showing secret values.
	 *
	 * @since 1.0.0
	 * @param string $id Integration ID.
	 * @param array  $definition Trusted labels and schema.
	 */
	private function tqh_render_service( $id, $definition ) {
		$config = $this->tqh_registry->tqh_get_service_config( $id );
		echo '<section class="tqh-panel tqh-service" id="tqh-service-' . esc_attr( $id ) . '" data-tqh-service="' . esc_attr( $id ) . '"><div class="tqh-service-heading"><div><h2>' . esc_html( $definition['label'] ) . '</h2><p class="tqh-description">' . esc_html( $definition['feature'] ) . '</p></div>';
		if ( ! is_wp_error( $config ) ) {
			echo '<button type="button" class="tqh-service-toggle" role="switch" aria-checked="' . esc_attr( $config['enabled'] ? 'true' : 'false' ) . '" aria-label="' . esc_attr( $definition['label'] . ': ' . TQH_Guarded_Messages::tqh_get( 'save On or Off immediately', 'torqueharbor' ) ) . '" aria-describedby="tqh-integration-toggle-help" hidden><span class="tqh-switch-track" aria-hidden="true"></span><span class="tqh-switch-label">' . esc_html( $config['enabled'] ? TQH_Guarded_Messages::tqh_get( 'On', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Off', 'torqueharbor' ) ) . '</span></button>';
		}
		echo '</div>';
		if ( isset( $this->tqh_service_statuses[ $id ] ) ) {
			$state = $this->tqh_service_statuses[ $id ]['state'];
			echo '<p class="tqh-service-state"><span class="tqh-status" data-tqh-status-id="' . esc_attr( $id ) . '" data-tqh-state="' . esc_attr( $state ) . '">' . esc_html( $this->tqh_status_label( $state ) ) . '</span></p>';
		}
		echo '<p class="tqh-toggle-feedback tqh-help" role="status" aria-live="polite"></p>';
		if ( is_wp_error( $config ) ) {
			echo '<p class="tqh-field-error">' . esc_html( $config->get_error_message() ) . '</p></section>';
			return;
		}
		$stored = $config;
		if ( isset( $this->tqh_service_submitted[ $id ] ) ) {
			$config = array_merge( $config, $this->tqh_service_submitted[ $id ] );
		}
		echo '<details class="tqh-service-details"' . ( $this->tqh_failed_service === $id ? ' open data-tqh-failed="true"' : '' ) . '><summary>' . esc_html__( 'Connection settings', 'torqueharbor' ) . '</summary><form method="post">';
		$this->tqh_form_fields( 'service', $id, $config['_revision'] );
		echo '<div class="tqh-field tqh-service-form-enabled"><span class="tqh-field-label">' . esc_html__( 'Integration', 'torqueharbor' ) . '</span><div><label class="tqh-checkbox"><input type="checkbox" name="tqh_values[enabled]" value="1" ' . checked( $config['enabled'], true, false ) . '><span>' . esc_html__( 'On — allow new use when configured. Unchecked: Off.', 'torqueharbor' ) . '</span></label></div></div>';
		if ( in_array( $id, array( 'stripe', 'paypal', 'authorize_net', 'square', 'woocommerce' ), true ) ) {
			echo '<p class="tqh-help">' . esc_html__( 'For payments, Off prevents new checkout. Existing payments can still receive authenticated reconciliation, cancellation, refunds and signed receipts.', 'torqueharbor' ) . '</p>';
		}
		foreach ( $definition['fields'] as $key => $field ) {
			$input_id = 'tqh-' . $id . '-' . $key;
			echo '<div class="tqh-field"><label for="' . esc_attr( $input_id ) . '">' . esc_html( $field['label'] ) . '</label><div>';
			if ( 'select' === $field['type'] ) {
				echo '<select id="' . esc_attr( $input_id ) . '" name="tqh_values[' . esc_attr( $key ) . ']">';
				foreach ( $field['options'] as $value => $label ) {
					echo '<option value="' . esc_attr( $value ) . '" ' . selected( $config[ $key ], $value, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select>';
			} elseif ( 'checkbox' === $field['type'] ) {
				echo '<input id="' . esc_attr( $input_id ) . '" type="checkbox" name="tqh_values[' . esc_attr( $key ) . ']" value="1" ' . checked( $config[ $key ], true, false ) . '>';
			} else {
				$type  = 'secret' === $field['type'] ? 'password' : ( 'url' === $field['type'] ? 'url' : 'text' );
				$value = 'secret' === $field['type'] ? '' : $config[ $key ];
				echo '<input id="' . esc_attr( $input_id ) . '" type="' . esc_attr( $type ) . '" name="tqh_values[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '" autocomplete="' . esc_attr( 'secret' === $field['type'] ? 'new-password' : 'off' ) . '">';
			}
			if ( 'secret' === $field['type'] ) {
				echo '<p class="tqh-help">' . esc_html( '' !== $stored[ $key ] ? TQH_Guarded_Messages::tqh_get( 'A value is stored. Leave this field blank to keep it.', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'No value is stored.', 'torqueharbor' ) ) . '</p><label class="tqh-checkbox tqh-help"><input type="checkbox" name="tqh_clear[]" value="' . esc_attr( $key ) . '">' . esc_html__( 'Clear the stored value', 'torqueharbor' ) . '</label>';
			}
			echo '</div></div>';
		}
		echo '<p class="tqh-save-row"><button type="submit" class="tqh-button tqh-button-primary">' . esc_html__( 'Save Changes', 'torqueharbor' ) . '</button><span class="tqh-help">' . esc_html__( 'Saving settings does not verify live connectivity.', 'torqueharbor' ) . '</span></p></form></details></section>';
	}

	/**
	 * Outputs common nonce, scope, revision and stable operation-key fields.
	 *
	 * @since 1.0.0
	 * @param string $action Allowlisted action family.
	 * @param string $id Registered form identifier.
	 * @param int    $revision Saved revision. Default zero.
	 */
	private function tqh_form_fields( $action, $id, $revision = 0 ) {
		wp_nonce_field( 'tqh_admin_save', 'tqh_nonce' );
		$key = isset( $this->tqh_operation_keys[ $action . ':' . $id ] ) ? $this->tqh_operation_keys[ $action . ':' . $id ] : wp_generate_uuid4();
		echo '<input type="hidden" name="tqh_action" value="' . esc_attr( $action ) . '"><input type="hidden" name="tqh_id" value="' . esc_attr( $id ) . '"><input type="hidden" name="tqh_revision" value="' . esc_attr( $revision ) . '"><input type="hidden" name="tqh_key" value="' . esc_attr( $key ) . '">';
	}

	/**
	 * Renders persistent public statuses even after Dashboard dismissal.
	 *
	 * @since 1.0.0
	 */
	private function tqh_render_statuses() {
		$statuses = $this->tqh_service_statuses ? $this->tqh_service_statuses : $this->tqh_registry->tqh_get_service_statuses();
		if ( ! $statuses ) {
			return;
		}
		$counts = array_fill_keys( array( 'disabled', 'unconfigured', 'configured_unverified', 'verified', 'failed' ), 0 );
		foreach ( $statuses as $status ) {
			++$counts[ $status['state'] ];
		}
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Connection status', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Setup and connection status are separate from whether an integration is switched on.', 'torqueharbor' ) . '</p><ul class="tqh-status-summary">';
		foreach ( $counts as $state => $count ) {
			echo '<li><strong data-tqh-count-state="' . esc_attr( $state ) . '">' . esc_html( $count ) . '</strong><span>' . esc_html( $this->tqh_status_label( $state ) ) . '</span></li>';
		}
		echo '</ul><details class="tqh-status-details"><summary>' . esc_html__( 'Review all connection statuses', 'torqueharbor' ) . '</summary><ul class="tqh-status-list">';
		foreach ( $statuses as $status ) {
			echo '<li><div><strong>' . esc_html( $status['label'] ) . '</strong><span class="tqh-status" data-tqh-status-id="' . esc_attr( $status['id'] ) . '" data-tqh-state="' . esc_attr( $status['state'] ) . '">' . esc_html( $this->tqh_status_label( $status['state'] ) ) . '</span></div><p>' . esc_html( $status['feature'] ) . '</p>';
			if ( $status['missing'] ) {
				echo '<p>' . esc_html__( 'Required setup:', 'torqueharbor' ) . ' ' . esc_html( implode( ', ', $status['missing'] ) ) . '</p>';
			}
			if ( '' !== $status['message'] ) {
				echo '<p>' . esc_html( $status['message'] ) . '</p>';
			}
			echo '<a href="' . esc_url( $status['settings_url'] ) . '">' . esc_html__( 'Review settings', 'torqueharbor' ) . '</a></li>';
		}
		echo '</ul></details></section>';
	}

	/**
	 * Returns statuses that need truthful manual setup/connectivity review.
	 *
	 * @since 1.0.0
	 * @return array Public warning records, never private configuration.
	 */
	private function tqh_warning_statuses() {
		return array_values(
			array_filter(
				$this->tqh_registry->tqh_get_service_statuses(),
				function ( $status ) {
					return in_array( $status['state'], array( 'unconfigured', 'configured_unverified', 'failed' ), true );
				}
			)
		);
	}

	/**
	 * Shows one consolidated standard WordPress Dashboard warning.
	 *
	 * @since 1.0.0
	 */
	public function tqh_dashboard_notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'dashboard' !== $screen->id || ! current_user_can( 'tqh_manage_settings' ) ) {
			return;
		}
		$statuses    = $this->tqh_warning_statuses();
		$fingerprint = wp_hash( wp_json_encode( $statuses ) );
		if ( ! $statuses || get_user_meta( get_current_user_id(), 'tqh_dismissed_service_notices', true ) === $fingerprint ) {
			return;
		}
		echo '<div class="notice notice-warning is-dismissible tqh-service-notice" data-tqh-fingerprint="' . esc_attr( $fingerprint ) . '"><p><strong>' . esc_html__( 'TorqueHarbor needs integration setup or review', 'torqueharbor' ) . '</strong></p><ul>';
		foreach ( $statuses as $status ) {
			echo '<li><strong>' . esc_html( $status['label'] ) . '</strong>: ' . esc_html( $status['feature'] ) . '. ';
			if ( $status['missing'] ) {
				echo esc_html__( 'Required setup:', 'torqueharbor' ) . ' ' . esc_html( implode( ', ', $status['missing'] ) ) . '. ';
			}
			echo '<a href="' . esc_url( $status['settings_url'] ) . '">' . esc_html__( 'Review settings', 'torqueharbor' ) . '</a></li>';
		}
		echo '</ul><p>' . esc_html__( 'Live connectivity has not been verified for these services. Configure the required account, credentials or endpoint and review connectivity manually. Independent local workflows remain available. Connection status stays in Settings after dismissal.', 'torqueharbor' ) . '</p></div>';
	}

	/**
	 * Persists dismissal only for the current user's unchanged public warning.
	 *
	 * @since 1.0.0
	 */
	public function tqh_dismiss_notice() {
		if ( ! current_user_can( 'tqh_manage_settings' ) ) {
			wp_send_json_error( array( 'message' => TQH_Guarded_Messages::tqh_get( 'You cannot dismiss this setup warning.', 'torqueharbor' ) ), 403 );
		}
		check_ajax_referer( 'tqh_dismiss_services', 'nonce' );
		$fingerprint = isset( $_POST['fingerprint'] ) && is_string( $_POST['fingerprint'] ) ? sanitize_text_field( wp_unslash( $_POST['fingerprint'] ) ) : '';
		$current     = wp_hash( wp_json_encode( $this->tqh_warning_statuses() ) );
		if ( '' === $fingerprint || ! hash_equals( $current, $fingerprint ) ) {
			wp_send_json_error( array( 'message' => TQH_Guarded_Messages::tqh_get( 'The setup status changed. Review the current warning.', 'torqueharbor' ) ), 409 );
		}
		update_user_meta( get_current_user_id(), 'tqh_dismissed_service_notices', $current );
		if ( get_user_meta( get_current_user_id(), 'tqh_dismissed_service_notices', true ) !== $current ) {
			wp_send_json_error( array( 'message' => TQH_Guarded_Messages::tqh_get( 'The dismissal could not be saved.', 'torqueharbor' ) ), 500 );
		}
		wp_send_json_success();
	}

	/**
	 * Saves only a registered integration's enabled state via authenticated AJAX.
	 *
	 * The request never accepts credentials or other configuration values.
	 *
	 * @since 1.0.0
	 */
	public function tqh_toggle_service() {
		if ( ! current_user_can( 'tqh_manage_settings' ) || ! check_ajax_referer( 'tqh_admin_save', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => TQH_Guarded_Messages::tqh_get( 'You cannot change these settings or this request expired. Reopen settings before trying again.', 'torqueharbor' ) ), 403 );
		}
		$allowed = array( 'action', 'nonce', 'id', 'enabled', 'revision' );
		$id      = isset( $_POST['id'] ) && is_string( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$enabled = isset( $_POST['enabled'] ) && is_string( $_POST['enabled'] ) ? sanitize_text_field( wp_unslash( $_POST['enabled'] ) ) : '';
		$rev     = isset( $_POST['revision'] ) && is_string( $_POST['revision'] ) ? sanitize_text_field( wp_unslash( $_POST['revision'] ) ) : '';
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || array_diff( array_keys( $_POST ), $allowed ) || ! in_array( $enabled, array( '0', '1' ), true ) || ! preg_match( '/^(0|[1-9][0-9]{0,8})$/D', $rev ) ) {
			wp_send_json_error( array( 'message' => TQH_Guarded_Messages::tqh_get( 'The integration state request is invalid. Reopen settings before trying again.', 'torqueharbor' ) ), 400 );
		}
		$result = $this->tqh_registry->tqh_toggle_service( $id, '1' === $enabled, (int) $rev );
		if ( is_wp_error( $result ) ) {
			$code = 'tqh_settings_conflict' === $result->get_error_code() ? 409 : ( 'tqh_settings_write_failed' === $result->get_error_code() ? 500 : 422 );
			wp_send_json_error( array( 'message' => $result->get_error_message() ), $code );
		}
		$config = $this->tqh_registry->tqh_get_service_config( $id );
		if ( is_wp_error( $config ) ) {
			wp_send_json_error( array( 'message' => TQH_Guarded_Messages::tqh_get( 'The saved integration state could not be confirmed. Reopen settings to review it.', 'torqueharbor' ) ), 500 );
		}
		foreach ( $this->tqh_registry->tqh_get_service_statuses() as $status ) {
			if ( $id === $status['id'] ) {
				wp_send_json_success(
					array(
						'id'       => $id,
						'enabled'  => $config['enabled'],
						'revision' => $config['_revision'],
						'state'    => $status['state'],
						'label'    => $this->tqh_status_label( $status['state'] ),
					)
				);
			}
		}
		wp_send_json_error( array( 'message' => TQH_Guarded_Messages::tqh_get( 'The saved connection status could not be confirmed. Reopen settings to review it.', 'torqueharbor' ) ), 500 );
	}

	/**
	 * Renders only genuinely registered operational tools.
	 *
	 * @since 1.0.0
	 */
	private function tqh_render_tools() {
		$count = 0;
		foreach ( $this->tqh_registry->tqh_tools() as $id => $tool ) {
			if ( ! current_user_can( $tool['capability'] ) ) {
				continue;
			}
			++$count;
			echo '<section class="tqh-panel"><h2>' . esc_html( $tool['label'] ) . '</h2><p>' . esc_html( $tool['description'] ) . '</p><form method="post" data-tqh-confirm="' . esc_attr( $tool['description'] ) . '">';
			$this->tqh_form_fields( 'tool', $id );
			echo '<button type="submit" class="tqh-button">' . esc_html( $tool['label'] ) . '</button></form></section>';
		}
		if ( 0 === $count ) {
			echo '<section class="tqh-panel"><h2>' . esc_html__( 'Operational tools', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'No operational tools are currently available for your access and installed workflows.', 'torqueharbor' ) . '</p></section>';
		}
	}

	/**
	 * Handles allowlisted settings/tool requests after capability and CSRF checks.
	 *
	 * @since 1.0.0
	 */
	public function tqh_handle_request() {
		if ( ! isset( $_POST['tqh_action'] ) ) {
			return;
		}
		if ( ! current_user_can( 'tqh_manage_settings' ) ) {
			wp_die( esc_html__( 'You cannot change these settings.', 'torqueharbor' ), 403 );
		}
		check_admin_referer( 'tqh_admin_save', 'tqh_nonce' );
		$action = is_string( $_POST['tqh_action'] ) ? sanitize_key( wp_unslash( $_POST['tqh_action'] ) ) : '';
		$id     = isset( $_POST['tqh_id'] ) && is_string( $_POST['tqh_id'] ) ? sanitize_key( wp_unslash( $_POST['tqh_id'] ) ) : '';
		$result = new WP_Error( 'tqh_invalid_request', TQH_Guarded_Messages::tqh_get( 'The requested action is not available.', 'torqueharbor' ) );
		if ( 'service' === $action ) {
			$this->tqh_failed_service = $id;
		} elseif ( 'group' === $action ) {
			$this->tqh_failed_group = $id;
		}
		$raw = $this->tqh_read_browser_values();
		if ( is_wp_error( $raw ) ) {
			$this->tqh_feedback[] = array(
				'kind'    => 'error',
				'message' => $raw->get_error_message(),
			);
			return;
		}
		$rev = isset( $_POST['tqh_revision'] ) && is_string( $_POST['tqh_revision'] ) ? sanitize_text_field( wp_unslash( $_POST['tqh_revision'] ) ) : '';
		$rev = preg_match( '/^(0|[1-9][0-9]{0,8})$/D', $rev ) ? (int) $rev : -1;
		if ( 'presentation' === $action && 'presentation' === $id ) {
			$result = $this->tqh_save_presentation( $raw, $rev );
		} elseif ( 'service' === $action ) {
			$services = $this->tqh_registry->tqh_services();
			if ( isset( $services[ $id ] ) ) {
				$values = $this->tqh_service_values( $raw, $services[ $id ] );
				$clear  = $this->tqh_clear_fields();
				$result = is_wp_error( $values ) ? $values : ( is_wp_error( $clear ) ? $clear : $this->tqh_registry->tqh_save_service( $id, $values, $clear, $rev ) );
				if ( is_wp_error( $result ) && is_array( $values ) ) {
					$this->tqh_service_submitted[ $id ] = array( 'enabled' => $values['enabled'] );
					foreach ( $services[ $id ]['fields'] as $field_id => $field ) {
						if ( 'secret' !== $field['type'] ) {
							$this->tqh_service_submitted[ $id ][ $field_id ] = $values[ $field_id ];
						}
					}
				}
			}
		} elseif ( 'group' === $action || 'tool' === $action ) {
			$key = isset( $_POST['tqh_key'] ) && is_string( $_POST['tqh_key'] ) ? sanitize_text_field( wp_unslash( $_POST['tqh_key'] ) ) : '';
			if ( wp_is_uuid( $key, 4 ) ) {
				$this->tqh_operation_keys[ $action . ':' . $id ] = $key;
				$this->tqh_failed_group                          = 'group' === $action ? $id : '';
				if ( 'group' === $action ) {
					$this->tqh_group_submitted[ $id ] = $raw;
				}
				$result = $this->tqh_execute_registered( $action, $id, $raw, $key );
				if ( ! is_wp_error( $result ) ) {
					unset( $this->tqh_operation_keys[ $action . ':' . $id ] );
				}
			}
		}
		if ( ! is_wp_error( $result ) ) {
			$this->tqh_failed_service = '';
		}
		$this->tqh_feedback[] = array(
			'kind'    => is_wp_error( $result ) ? 'error' : 'success',
			'message' => is_wp_error( $result ) ? $result->get_error_message() : TQH_Guarded_Messages::tqh_get( 'The requested changes were saved or applied. Review the current values and operation result.', 'torqueharbor' ),
		);
	}

	/**
	 * Validates a native browser scalar without changing credential bytes.
	 *
	 * PHP's input filter reads the original request before WordPress adds slashes.
	 * Declared schema/domain validators still validate each field's meaning.
	 *
	 * @since 1.0.0
	 * @param mixed $value Original request leaf.
	 * @return string|false Unchanged NUL-free string or a rejected input marker.
	 */
	public function tqh_validate_browser_scalar( $value ) {
		return is_string( $value ) && false === strpos( $value, "\0" ) ? $value : false;
	}

	/**
	 * Reads original form values with a real scalar validation callback.
	 *
	 * Native input avoids double-unslashing secret characters. Invalid leaves
	 * reject the whole form before any registered mutation can be called.
	 *
	 * @since 1.0.0
	 * @return array|WP_Error Original validated strings or malformed-form error.
	 */
	private function tqh_read_browser_values() {
		$values = filter_input(
			INPUT_POST,
			'tqh_values',
			FILTER_CALLBACK,
			array(
				'options' => array( $this, 'tqh_validate_browser_scalar' ),
				'flags'   => FILTER_REQUIRE_ARRAY,
			)
		);
		if ( null === $values ) {
			return array();
		}
		if ( ! is_array( $values ) ) {
			return new WP_Error( 'tqh_invalid_values', TQH_Guarded_Messages::tqh_get( 'The settings form contains invalid values.', 'torqueharbor' ) );
		}
		$invalid = false;
		array_walk_recursive(
			$values,
			function ( $value ) use ( &$invalid ) {
				if ( ! is_string( $value ) ) {
					$invalid = true;
				}
			}
		);
		return $invalid ? new WP_Error( 'tqh_invalid_values', TQH_Guarded_Messages::tqh_get( 'The settings form contains invalid values.', 'torqueharbor' ) ) : $values;
	}

	/**
	 * Reads the explicit clear list without coercing nested or malformed inputs.
	 *
	 * @since 1.0.0
	 * @return array|WP_Error Exact field IDs or malformed-input error.
	 */
	private function tqh_clear_fields() {
		$submitted = filter_input(
			INPUT_POST,
			'tqh_clear',
			FILTER_CALLBACK,
			array(
				'options' => array( $this, 'tqh_validate_browser_scalar' ),
				'flags'   => FILTER_REQUIRE_ARRAY,
			)
		);
		if ( null === $submitted ) {
			return array();
		}
		if ( ! is_array( $submitted ) ) {
			return new WP_Error( 'tqh_invalid_clear', TQH_Guarded_Messages::tqh_get( 'The secret-clearing request is invalid.', 'torqueharbor' ) );
		}
		$clear = array();
		foreach ( $submitted as $value ) {
			if ( ! is_string( $value ) || sanitize_key( $value ) !== $value ) {
				return new WP_Error( 'tqh_invalid_clear', TQH_Guarded_Messages::tqh_get( 'The secret-clearing request is invalid.', 'torqueharbor' ) );
			}
			$clear[] = $value;
		}
		return $clear;
	}

	/**
	 * Normalizes one declared browser form while preserving secret contents.
	 *
	 * @since 1.0.0
	 * @param array $raw Unslashed browser values.
	 * @param array $definition Registered schema.
	 * @return array|WP_Error Typed complete values or malformed-field error.
	 */
	private function tqh_service_values( $raw, $definition ) {
		$fields = array_merge( array( 'enabled' => array( 'type' => 'checkbox' ) ), $definition['fields'] );
		if ( array_diff( array_keys( $raw ), array_keys( $fields ) ) ) {
			return new WP_Error( 'tqh_invalid_fields', TQH_Guarded_Messages::tqh_get( 'The form contains unsupported settings.', 'torqueharbor' ) );
		}
		$values = array();
		foreach ( $fields as $key => $field ) {
			if ( 'checkbox' === $field['type'] ) {
				if ( isset( $raw[ $key ] ) && '1' !== $raw[ $key ] ) {
					return new WP_Error( 'tqh_invalid_checkbox', TQH_Guarded_Messages::tqh_get( 'A checkbox value is invalid.', 'torqueharbor' ) );
				}
				$values[ $key ] = isset( $raw[ $key ] );
			} elseif ( ! isset( $raw[ $key ] ) || ! is_string( $raw[ $key ] ) ) {
				return new WP_Error( 'tqh_invalid_field', TQH_Guarded_Messages::tqh_get( 'A required settings field is missing or invalid.', 'torqueharbor' ) );
			} else {
				$values[ $key ] = 'secret' === $field['type'] ? $raw[ $key ] : sanitize_text_field( $raw[ $key ] );
			}
		}
		return $values;
	}

	/**
	 * Validates and saves only the selected bounded presentation settings.
	 *
	 * @since 1.0.0
	 * @param array $raw Unslashed form values.
	 * @param int   $revision Expected stored revision.
	 * @return true|WP_Error Saved result or validation/conflict error.
	 */
	private function tqh_save_presentation( $raw, $revision ) {
		$previous = $this->tqh_registry->tqh_get_presentation();
		if ( is_wp_error( $previous ) ) {
			return $previous;
		}
		$keys = array( 'catalog_heading', 'portal_heading', 'accent_color' );
		if ( array_diff( array_keys( $raw ), $keys ) || array_diff( $keys, array_keys( $raw ) ) || $previous['_revision'] !== $revision ) {
			return new WP_Error( 'tqh_settings_conflict', TQH_Guarded_Messages::tqh_get( 'Settings changed or the form is incomplete. Reopen it before saving.', 'torqueharbor' ) );
		}
		$values = array();
		foreach ( $keys as $key ) {
			if ( ! is_string( $raw[ $key ] ) ) {
				return new WP_Error( 'tqh_invalid_presentation', TQH_Guarded_Messages::tqh_get( 'Enter valid headings and a six-digit accent color.', 'torqueharbor' ) );
			}
			$values[ $key ] = sanitize_text_field( $raw[ $key ] );
		}
		$this->tqh_submitted = $values;
		if ( '' === trim( $values['catalog_heading'] ) || '' === trim( $values['portal_heading'] ) || ! preg_match( '/^#[a-fA-F0-9]{6}$/D', $values['accent_color'] ) ) {
			return new WP_Error( 'tqh_invalid_presentation', TQH_Guarded_Messages::tqh_get( 'Enter both headings and an accent color in the form #1047DC.', 'torqueharbor' ) );
		}
		$values['_revision'] = $revision + 1;
		$updated             = update_option( 'tqh_presentation_settings', $values, false );
		return $updated || get_option( 'tqh_presentation_settings' ) === $values ? true : new WP_Error( 'tqh_save_failed', TQH_Guarded_Messages::tqh_get( 'Settings could not be saved. Review the connection and try again.', 'torqueharbor' ) );
	}

	/**
	 * Runs a registered domain save/tool without bypassing its own command path.
	 *
	 * @since 1.0.0
	 * @param string $action Group or tool.
	 * @param string $id Registry identifier.
	 * @param array  $raw Unslashed group values; tool inputs are not accepted.
	 * @param string $key Valid UUID idempotency key.
	 * @return true|WP_Error Explicit completion or truthful unresolved/error result.
	 */
	private function tqh_execute_registered( $action, $id, $raw, $key ) {
		$items = 'group' === $action ? $this->tqh_registry->tqh_groups() : $this->tqh_registry->tqh_tools();
		if ( ! isset( $items[ $id ] ) || ! current_user_can( $items[ $id ]['capability'] ) ) {
			return new WP_Error( 'tqh_forbidden', TQH_Guarded_Messages::tqh_get( 'This operation is not available for your access.', 'torqueharbor' ) );
		}
		$item  = $items[ $id ];
		$actor = TQH_Actor::tqh_current_user();
		if ( 'group' === $action ) {
			$values = call_user_func( $item['validate'], $raw );
			if ( is_wp_error( $values ) || ! is_array( $values ) ) {
				return new WP_Error( 'tqh_group_validation', TQH_Guarded_Messages::tqh_get( 'Review the values in the affected settings section.', 'torqueharbor' ) );
			}
			$result = call_user_func( $item['save'], $values, $actor, $key );
		} else {
			if ( $raw ) {
				return new WP_Error( 'tqh_tool_payload', TQH_Guarded_Messages::tqh_get( 'This operation does not accept additional form values.', 'torqueharbor' ) );
			}
			$result = call_user_func( $item['execute'], $actor, $key );
		}
		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'tqh_operation_failed', TQH_Guarded_Messages::tqh_get( 'The operation could not be confirmed. Review its current record before trying again.', 'torqueharbor' ) );
		}
		if ( true !== $result && ( ! is_array( $result ) || ! isset( $result['status'] ) || 'complete' !== $result['status'] ) ) {
			return new WP_Error( 'tqh_operation_unresolved', TQH_Guarded_Messages::tqh_get( 'The operation is still pending or unresolved. Review its current state before repeating it.', 'torqueharbor' ) );
		}
		return true;
	}
}
