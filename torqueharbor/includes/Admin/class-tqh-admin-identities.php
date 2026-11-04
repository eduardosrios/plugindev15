<?php
/**
 * Customer and individual-vehicle administration against guarded commands.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Provides real identity lists, editors, categories and attributed readings.
 *
 * @since 1.0.0
 */
final class TQH_Admin_Identities {
	/**
	 * Initialized shared services.
	 *
	 * @var TQH_Plugin
	 */
	private $tqh_plugin;

	/**
	 * Current request's plain-text feedback.
	 *
	 * @var array
	 */
	private $tqh_feedback = array();

	/**
	 * Original scalar fields retained for the affected form.
	 *
	 * @var array
	 */
	private $tqh_submitted = array();

	/**
	 * Operation UUIDs retained when completion is unconfirmed.
	 *
	 * @var array
	 */
	private $tqh_keys = array();

	/**
	 * Original revisions retained with unresolved or rejected commands.
	 *
	 * @var array
	 */
	private $tqh_revisions = array();

	/**
	 * Actual selected records after a successful command.
	 *
	 * @var array
	 */
	private $tqh_selected = array();

	/**
	 * Creates a request-local controller without reading domain records.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized shared services.
	 */
	public function __construct( TQH_Plugin $plugin ) {
		$this->tqh_plugin = $plugin;
		add_action( 'tqh_admin_render_customers', array( $this, 'tqh_render_customers' ) );
		add_action( 'tqh_admin_render_vehicles', array( $this, 'tqh_render_vehicles' ) );
		add_action( 'admin_init', array( $this, 'tqh_handle_request' ), 11 );
		add_action( 'wp_ajax_tqh_admin_identity_lookup', array( $this, 'tqh_lookup' ) );
	}

	/**
	 * Returns fixed browser-action metadata, never a browser-selected callback.
	 *
	 * @since 1.0.0
	 * @return array Command, capability and record type keyed by action.
	 */
	private function tqh_actions() {
		return array(
			'customer_save'    => array( 'customers.save', 'tqh_manage_customers', 'customer' ),
			'customer_archive' => array( 'customers.archive', 'tqh_manage_customers', 'customer' ),
			'vehicle_save'     => array( 'vehicles.save', 'tqh_manage_vehicles', 'vehicle' ),
			'vehicle_archive'  => array( 'vehicles.archive', 'tqh_manage_vehicles', 'vehicle' ),
			'category_save'    => array( 'vehicle_categories.save', 'tqh_manage_vehicles', 'vehicle_category' ),
			'reading_add'      => array( 'vehicles.reading.add', 'tqh_manage_vehicles', 'vehicle_reading' ),
		);
	}

	/**
	 * Preserves valid UTF-8 strings without corrupting multiline customer text.
	 *
	 * @since 1.0.0
	 * @param mixed $value Original browser scalar.
	 * @return string|false Original string or a rejected-input marker.
	 */
	public function tqh_scalar( $value ) {
		return is_string( $value ) && false === strpos( $value, "\0" ) && mb_check_encoding( $value, 'UTF-8' ) ? $value : false;
	}

	/**
	 * Reads one original scalar; missing and malformed values stay distinct.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed request field name.
	 * @param int    $input Optional. INPUT_GET or INPUT_POST. Default INPUT_GET.
	 * @param string $fallback Optional. Value for a genuinely absent field. Default empty.
	 * @return string Original valid scalar.
	 * @throws TQH_Domain_Exception When the request field is malformed.
	 */
	private function tqh_input( $name, $input = INPUT_GET, $fallback = '' ) {
		$value = filter_input( $input, $name, FILTER_CALLBACK, array( 'options' => array( $this, 'tqh_scalar' ) ) );
		if ( null === $value ) {
			return $fallback;
		}
		if ( ! is_string( $value ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_admin_input', TQH_Guarded_Messages::tqh_get( 'The request contains an invalid field.', 'torqueharbor' ) );
		}
		return $value;
	}

	/**
	 * Parses a bounded unsigned integer without rounding or accepting arrays.
	 *
	 * @since 1.0.0
	 * @param mixed $value Original scalar representation.
	 * @param int   $minimum Optional. Smallest allowed integer. Default zero.
	 * @param int   $maximum Optional. Largest allowed integer. Default PHP_INT_MAX.
	 * @return int Validated integer.
	 * @throws TQH_Domain_Exception When the integer is malformed or outside bounds.
	 */
	private function tqh_integer( $value, $minimum = 0, $maximum = PHP_INT_MAX ) {
		$parsed = is_string( $value ) ? filter_var(
			$value,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => $minimum,
					'max_range' => $maximum,
				),
			)
		) : false;
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(0|[1-9][0-9]{0,18})$/D', $value ) || false === $parsed ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_admin_integer', TQH_Guarded_Messages::tqh_get( 'Enter a whole number within the stated limits.', 'torqueharbor' ) );
		}
		return $parsed;
	}

	/**
	 * Reads strictly scalar form values before any registered command is called.
	 *
	 * @since 1.0.0
	 * @return array Original scalar field map, before field-specific validation.
	 * @throws TQH_Domain_Exception When the form contains missing or nested values.
	 */
	private function tqh_form_values() {
		$values = filter_input(
			INPUT_POST,
			'tqh_identity',
			FILTER_CALLBACK,
			array(
				'options' => array( $this, 'tqh_scalar' ),
				'flags'   => FILTER_REQUIRE_ARRAY,
			)
		);
		if ( ! is_array( $values ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_admin_form', TQH_Guarded_Messages::tqh_get( 'The form values are missing or malformed.', 'torqueharbor' ) );
		}
		foreach ( $values as $key => $value ) {
			if ( ! is_string( $key ) || ! is_string( $value ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_admin_form', TQH_Guarded_Messages::tqh_get( 'The form contains unsupported nested values.', 'torqueharbor' ) );
			}
		}
		return $values;
	}

	/**
	 * Defines only actual selected customer/vehicle/category/reading controls.
	 *
	 * @since 1.0.0
	 * @param string $action Fixed form action.
	 * @return array Label, input type and limit/options for each actual field.
	 */
	private function tqh_fields( $action ) {
		if ( 'customer_save' === $action ) {
			return array(
				'name'              => array( TQH_Guarded_Messages::tqh_get( 'Name', 'torqueharbor' ), 'text', 200 ),
				'email'             => array( TQH_Guarded_Messages::tqh_get( 'Email', 'torqueharbor' ), 'email', 254 ),
				'phone'             => array( TQH_Guarded_Messages::tqh_get( 'Phone', 'torqueharbor' ), 'tel', 64 ),
				'company'           => array( TQH_Guarded_Messages::tqh_get( 'Company', 'torqueharbor' ), 'text', 200 ),
				'billing_address'   => array( TQH_Guarded_Messages::tqh_get( 'Billing address', 'torqueharbor' ), 'textarea', 2000 ),
				'consent_marketing' => array( TQH_Guarded_Messages::tqh_get( 'Marketing consent', 'torqueharbor' ), 'checkbox', 0 ),
				'owner_id'          => array( TQH_Guarded_Messages::tqh_get( 'Linked customer account', 'torqueharbor' ), 'user', 0 ),
				'notes'             => array( TQH_Guarded_Messages::tqh_get( 'Staff notes', 'torqueharbor' ), 'textarea', 20000 ),
			);
		}
		if ( 'vehicle_save' === $action ) {
			return array(
				'ownership'     => array(
					TQH_Guarded_Messages::tqh_get( 'Ownership', 'torqueharbor' ),
					'select',
					array(
						'customer' => TQH_Guarded_Messages::tqh_get( 'Customer vehicle', 'torqueharbor' ),
						'company'  => TQH_Guarded_Messages::tqh_get( 'Company vehicle', 'torqueharbor' ),
					),
				),
				'customer_id'   => array( TQH_Guarded_Messages::tqh_get( 'Customer', 'torqueharbor' ), 'customer', 0 ),
				'category_id'   => array( TQH_Guarded_Messages::tqh_get( 'Vehicle category', 'torqueharbor' ), 'vehicle_category', 0 ),
				'plate'         => array( TQH_Guarded_Messages::tqh_get( 'Plate', 'torqueharbor' ), 'text', 32 ),
				'vin'           => array( TQH_Guarded_Messages::tqh_get( 'VIN / individual identifier', 'torqueharbor' ), 'text', 32 ),
				'make'          => array( TQH_Guarded_Messages::tqh_get( 'Make', 'torqueharbor' ), 'text', 100 ),
				'model'         => array( TQH_Guarded_Messages::tqh_get( 'Model', 'torqueharbor' ), 'text', 100 ),
				'year'          => array( TQH_Guarded_Messages::tqh_get( 'Year', 'torqueharbor' ), 'number', 0 ),
				'color'         => array( TQH_Guarded_Messages::tqh_get( 'Color', 'torqueharbor' ), 'text', 100 ),
				'odometer_unit' => array(
					TQH_Guarded_Messages::tqh_get( 'Odometer unit', 'torqueharbor' ),
					'select',
					array(
						'km' => TQH_Guarded_Messages::tqh_get( 'Kilometres (km)', 'torqueharbor' ),
						'mi' => TQH_Guarded_Messages::tqh_get( 'Miles (mi)', 'torqueharbor' ),
					),
				),
				'rentable'      => array( TQH_Guarded_Messages::tqh_get( 'Available for rental', 'torqueharbor' ), 'checkbox', 0 ),
				'notes'         => array( TQH_Guarded_Messages::tqh_get( 'Staff notes', 'torqueharbor' ), 'textarea', 20000 ),
			);
		}
		if ( 'category_save' === $action ) {
			return array(
				'label'       => array( TQH_Guarded_Messages::tqh_get( 'Category name', 'torqueharbor' ), 'text', 200 ),
				'description' => array( TQH_Guarded_Messages::tqh_get( 'Description', 'torqueharbor' ), 'textarea', 2000 ),
				'archived'    => array( TQH_Guarded_Messages::tqh_get( 'Archived', 'torqueharbor' ), 'checkbox', 0 ),
			);
		}
		return array(
			'kind'        => array(
				TQH_Guarded_Messages::tqh_get( 'Reading', 'torqueharbor' ),
				'select',
				array(
					'odometer'     => TQH_Guarded_Messages::tqh_get( 'Odometer', 'torqueharbor' ),
					'engine_hours' => TQH_Guarded_Messages::tqh_get( 'Engine hours', 'torqueharbor' ),
				),
			),
			'value'       => array( TQH_Guarded_Messages::tqh_get( 'Value', 'torqueharbor' ), 'decimal', 0 ),
			'measured_at' => array( TQH_Guarded_Messages::tqh_get( 'Measured at (UTC)', 'torqueharbor' ), 'datetime-local', 0 ),
		);
	}

	/**
	 * Builds a typed payload and preserves omitted custom values on updates.
	 *
	 * @since 1.0.0
	 * @param string $action Fixed action.
	 * @param array  $raw Original scalar fields.
	 * @param int    $id Existing record/vehicle ID or zero when creating.
	 * @param string $revision Original revision representation.
	 * @return array Strict command payload.
	 * @throws TQH_Domain_Exception When a field or relationship is malformed.
	 */
	private function tqh_payload( $action, $raw, $id, $revision ) {
		if ( in_array( $action, array( 'customer_archive', 'vehicle_archive' ), true ) ) {
			if ( array( 'archived' ) !== array_keys( $raw ) || ! in_array( $raw['archived'], array( '0', '1' ), true ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_admin_archive', TQH_Guarded_Messages::tqh_get( 'Choose an explicit archive or restore action.', 'torqueharbor' ) );
			}
			return array(
				'id'       => $id,
				'revision' => $this->tqh_integer( $revision, 1 ),
				'archived' => '1' === $raw['archived'],
			);
		}
		$fields = $this->tqh_fields( $action );
		if ( array_diff( array_keys( $raw ), array_keys( $fields ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_admin_fields', TQH_Guarded_Messages::tqh_get( 'The form contains an unsupported field.', 'torqueharbor' ) );
		}
		$payload = array();
		foreach ( $fields as $key => $field ) {
			if ( 'checkbox' === $field[1] ) {
				if ( isset( $raw[ $key ] ) && '1' !== $raw[ $key ] ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_admin_checkbox', TQH_Guarded_Messages::tqh_get( 'Choose a valid checkbox value.', 'torqueharbor' ) );
				}
				$payload[ $key ] = isset( $raw[ $key ] );
				continue;
			}
			if ( ! array_key_exists( $key, $raw ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_admin_fields', TQH_Guarded_Messages::tqh_get( 'Complete the fields in the affected form.', 'torqueharbor' ) );
			}
			$value = $raw[ $key ];
			if ( 'select' === $field[1] ) {
				if ( ! array_key_exists( $value, $field[2] ) ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_admin_choice', TQH_Guarded_Messages::tqh_get( 'Choose an available value.', 'torqueharbor' ) );
				}
				$payload[ $key ] = $value;
			} elseif ( in_array( $field[1], array( 'user', 'customer', 'vehicle_category' ), true ) ) {
				$payload[ $key ] = $this->tqh_integer( $value, 'vehicle_category' === $field[1] ? 1 : 0 );
			} elseif ( 'year' === $key ) {
				$payload[ $key ] = '' === $value ? null : $this->tqh_integer( $value, 1886, 1 + (int) gmdate( 'Y' ) );
			} elseif ( ! in_array( $key, array( 'value', 'measured_at' ), true ) ) {
				$payload[ $key ] = TQH_Customers::tqh_text( $value, $field[2], 'textarea' === $field[1] );
			}
		}
		if ( 'reading_add' === $action ) {
			if ( 1 !== preg_match( '/^(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,3}))?$/D', $raw['value'], $parts ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_admin_reading', TQH_Guarded_Messages::tqh_get( 'Enter a nonnegative reading with at most three decimal places.', 'torqueharbor' ) );
			}
			$payload['value_milli'] = (int) $parts[1] * 1000 + (int) str_pad( isset( $parts[2] ) ? $parts[2] : '', 3, '0' );
			if ( 9000000000000 < $payload['value_milli'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_admin_reading', TQH_Guarded_Messages::tqh_get( 'The reading exceeds the supported limit.', 'torqueharbor' ) );
			}
			$date                   = str_replace( 'T', ' ', $raw['measured_at'] );
			$date                   = 16 === strlen( $date ) ? $date . ':00' : $date;
			$vehicle                = $this->tqh_record( 'vehicle', $id );
			$payload['vehicle_id']  = $id;
			$payload['unit']        = 'engine_hours' === $payload['kind'] ? 'h' : $vehicle['data']['odometer_unit'];
			$payload['measured_at'] = $date;
			return $payload;
		}
		if ( 0 < $id ) {
			$payload['id']       = $id;
			$payload['revision'] = $this->tqh_integer( $revision, 1 );
		} elseif ( '' !== $revision ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_admin_revision', TQH_Guarded_Messages::tqh_get( 'A new record cannot reuse a saved revision.', 'torqueharbor' ) );
		}
		return $payload;
	}

	/**
	 * Dispatches one authenticated nonce-protected guarded domain mutation.
	 *
	 * @since 1.0.0
	 */
	public function tqh_handle_request() {
		if ( ! isset( $_POST['tqh_domain_action'] ) ) {
			return;
		}
		check_admin_referer( 'tqh_identity_save', 'tqh_identity_nonce' );
		try {
			$action  = $this->tqh_input( 'tqh_domain_action', INPUT_POST );
			$actions = $this->tqh_actions();
			if ( ! isset( $actions[ $action ] ) || ! current_user_can( $actions[ $action ][1] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_admin_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot perform this record action.', 'torqueharbor' ) );
			}
			$id  = $this->tqh_integer( $this->tqh_input( 'tqh_domain_id', INPUT_POST, '0' ) );
			$key = $this->tqh_input( 'tqh_domain_key', INPUT_POST );
			if ( ! wp_is_uuid( $key, 4 ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_admin_key', TQH_Guarded_Messages::tqh_get( 'Reopen the form to obtain a valid operation reference.', 'torqueharbor' ) );
			}
			$raw                            = $this->tqh_form_values();
			$revision                       = $this->tqh_input( 'tqh_domain_revision', INPUT_POST );
			$this->tqh_submitted[ $action ] = $raw;
			$this->tqh_keys[ $action ]      = $key;
			$this->tqh_revisions[ $action ] = $revision;
			$this->tqh_selected[ 'reading_add' === $action ? 'vehicle' : $actions[ $action ][2] ] = $id;
			$payload = $this->tqh_payload( $action, $raw, $id, $revision );
			$result  = $this->tqh_plugin->tqh_commands()->tqh_execute( $actions[ $action ][0], $payload, TQH_Actor::tqh_current_user(), $key );
			if ( is_wp_error( $result ) ) {
				$this->tqh_feedback = array( 'error', $result->get_error_message() );
				return;
			}
			if ( ! is_array( $result ) || ! isset( $result['id'], $result['revision'] ) || ! is_int( $result['id'] ) || 0 >= $result['id'] ) {
				$this->tqh_feedback = array( 'error', TQH_Guarded_Messages::tqh_get( 'The saved outcome is unresolved. Review the current record before repeating the action; keep the same operation reference.', 'torqueharbor' ) );
				return;
			}
			if ( 'reading_add' !== $action ) {
				$this->tqh_selected[ $actions[ $action ][2] ] = $result['id'];
			}
			unset( $this->tqh_submitted[ $action ], $this->tqh_keys[ $action ], $this->tqh_revisions[ $action ] );
			$this->tqh_feedback = array( 'success', TQH_Guarded_Messages::tqh_get( 'The record was saved. Its current details are shown below.', 'torqueharbor' ) );
		} catch ( TQH_Domain_Exception $error ) {
			$this->tqh_feedback = array( 'error', $error->getMessage() );
		}
	}

	/**
	 * Reads an actual typed record or produces a recoverable safe error.
	 *
	 * @since 1.0.0
	 * @param string $type Fixed record type.
	 * @param int    $id Positive record identifier.
	 * @return array Actual record.
	 * @throws TQH_Domain_Exception When the read fails or the record is absent.
	 */
	private function tqh_record( $type, $id ) {
		$record = 0 < $id ? $this->tqh_plugin->tqh_records()->tqh_get_record( $type, $id ) : null;
		if ( is_wp_error( $record ) || null === $record ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_admin_missing', TQH_Guarded_Messages::tqh_get( 'This record is unavailable. Return to the list and reopen it.', 'torqueharbor' ) );
		}
		return $record;
	}

	/**
	 * Renders the authorized real customer list and editor.
	 *
	 * @since 1.0.0
	 */
	public function tqh_render_customers() {
		$this->tqh_render_screen( 'customer' );
	}

	/**
	 * Renders the authorized vehicle list, editor, categories and reading history.
	 *
	 * @since 1.0.0
	 */
	public function tqh_render_vehicles() {
		$this->tqh_render_screen( 'vehicle' );
	}

	/**
	 * Resolves a current selected ID without treating invalid values as new forms.
	 *
	 * @since 1.0.0
	 * @param string $type Fixed record type.
	 * @return int Actual selection or zero for an explicit new editor.
	 * @throws TQH_Domain_Exception When the selection is malformed.
	 */
	private function tqh_selected_id( $type ) {
		return isset( $this->tqh_selected[ $type ] ) ? $this->tqh_selected[ $type ] : $this->tqh_integer( $this->tqh_input( 'vehicle_category' === $type ? 'tqh_category' : 'tqh_edit', INPUT_GET, '0' ) );
	}

	/**
	 * Renders safe feedback and the actual bounded screen content.
	 *
	 * @since 1.0.0
	 * @param string $type Customer or vehicle.
	 */
	private function tqh_render_screen( $type ) {
		if ( ! current_user_can( 'customer' === $type ? 'tqh_manage_customers' : 'tqh_manage_vehicles' ) ) {
			return;
		}
		if ( $this->tqh_feedback ) {
			echo '<div class="tqh-feedback tqh-feedback-' . esc_attr( $this->tqh_feedback[0] ) . '" role="status"><p>' . esc_html( $this->tqh_feedback[1] ) . '</p></div>';
		}
		try {
			$this->tqh_list( $type );
			$id     = $this->tqh_selected_id( $type );
			$record = 0 < $id ? $this->tqh_record( $type, $id ) : null;
			$this->tqh_editor( 'customer' === $type ? 'customer_save' : 'vehicle_save', $record );
			if ( null !== $record ) {
				$this->tqh_archive_form( $type, $record );
			}
			if ( 'vehicle' === $type ) {
				if ( null !== $record ) {
					$this->tqh_readings( $record );
				}
				$this->tqh_list( 'vehicle_category' );
				$category_id = $this->tqh_selected_id( 'vehicle_category' );
				$this->tqh_editor( 'category_save', 0 < $category_id ? $this->tqh_record( 'vehicle_category', $category_id ) : null );
			}
		} catch ( TQH_Domain_Exception $error ) {
			echo '<div class="tqh-feedback tqh-feedback-error" role="alert"><p>' . esc_html( $error->getMessage() ) . '</p></div>';
		}
	}

	/**
	 * Builds a real owned navigation URL.
	 *
	 * @since 1.0.0
	 * @param string $type Fixed record type.
	 * @param array  $args Optional. Owned query arguments. Default empty.
	 * @return string Absolute admin URL.
	 */
	private function tqh_link( $type, $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'customer' === $type ? 'torqueharbor-customers' : 'torqueharbor-vehicles' ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Renders a consistent paginated record list with real search/filter/sort.
	 *
	 * @since 1.0.0
	 * @param string $type Customer, vehicle or vehicle category.
	 * @throws TQH_Domain_Exception When the request or query is invalid.
	 */
	private function tqh_list( $type ) {
		$is_category = 'vehicle_category' === $type;
		$page_key    = $is_category ? 'tqh_category_page' : 'tqh_list_page';
		$page        = $this->tqh_integer( $this->tqh_input( $page_key, INPUT_GET, '1' ), 1, 1000000 );
		$search      = $is_category ? '' : sanitize_text_field( $this->tqh_input( 'tqh_search' ) );
		$state       = $is_category ? 'all' : $this->tqh_input( 'tqh_state', INPUT_GET, 'active' );
		$order       = $is_category ? 'ASC' : $this->tqh_input( 'tqh_order', INPUT_GET, 'ASC' );
		if ( 255 < strlen( $search ) || ! in_array( $state, array( 'active', 'archived', 'all' ), true ) || ! in_array( $order, array( 'ASC', 'DESC' ), true ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_admin_filter', TQH_Guarded_Messages::tqh_get( 'Choose valid search, status and sort values.', 'torqueharbor' ) );
		}
		$filters = array(
			'order_by' => 'label',
			'order'    => $order,
		);
		if ( '' !== $search ) {
			$filters['search'] = $search;
		}
		if ( 'all' !== $state ) {
			$filters['archived'] = 'archived' === $state ? 1 : 0;
		}
		$records = $this->tqh_plugin->tqh_records()->tqh_query_records( $type, $filters, 20, ( $page - 1 ) * 20 );
		if ( is_wp_error( $records ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_admin_list', TQH_Guarded_Messages::tqh_get( 'The record list could not be read. Try again after reviewing the connection.', 'torqueharbor' ) );
		}
		echo '<section class="tqh-panel"><h2>' . esc_html( $is_category ? TQH_Guarded_Messages::tqh_get( 'Vehicle categories', 'torqueharbor' ) : ( 'customer' === $type ? TQH_Guarded_Messages::tqh_get( 'Customer records', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Vehicle records', 'torqueharbor' ) ) ) . '</h2>';
		if ( ! $is_category ) {
			echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( 'customer' === $type ? 'torqueharbor-customers' : 'torqueharbor-vehicles' ) . '"><p><label>' . esc_html__( 'Search name or vehicle identifier', 'torqueharbor' ) . ' <input type="search" name="tqh_search" maxlength="80" value="' . esc_attr( $search ) . '"></label> <label>' . esc_html__( 'Status', 'torqueharbor' ) . ' <select name="tqh_state">';
			foreach ( array(
				'active'   => TQH_Guarded_Messages::tqh_get( 'Active', 'torqueharbor' ),
				'archived' => TQH_Guarded_Messages::tqh_get( 'Archived', 'torqueharbor' ),
				'all'      => TQH_Guarded_Messages::tqh_get( 'All', 'torqueharbor' ),
			) as $value => $label ) {
				echo '<option value="' . esc_attr( $value ) . '" ' . selected( $state, $value, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></label> <label>' . esc_html__( 'Name order', 'torqueharbor' ) . ' <select name="tqh_order"><option value="ASC" ' . selected( $order, 'ASC', false ) . '>' . esc_html__( 'A to Z', 'torqueharbor' ) . '</option><option value="DESC" ' . selected( $order, 'DESC', false ) . '>' . esc_html__( 'Z to A', 'torqueharbor' ) . '</option></select></label> <button type="submit" class="button">' . esc_html__( 'Filter', 'torqueharbor' ) . '</button></p></form>';
		}
		echo '<p><a class="tqh-button" href="' . esc_url( $this->tqh_link( $type, array( $is_category ? 'tqh_category' : 'tqh_edit' => 0 ) ) ) . '">' . esc_html( $is_category ? TQH_Guarded_Messages::tqh_get( 'Add category', 'torqueharbor' ) : ( 'customer' === $type ? TQH_Guarded_Messages::tqh_get( 'Add customer', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Add vehicle', 'torqueharbor' ) ) ) . '</a></p>';
		if ( ! $records['items'] ) {
			echo '<p>' . esc_html__( 'No matching records on this page.', 'torqueharbor' ) . '</p>';
		} else {
			echo '<div class="tqh-table-region" role="region" tabindex="0" aria-label="' . esc_attr__( 'Customer and vehicle records', 'torqueharbor' ) . '"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Name', 'torqueharbor' ) . '</th><th scope="col">' . esc_html__( 'Details', 'torqueharbor' ) . '</th><th scope="col">' . esc_html__( 'Status', 'torqueharbor' ) . '</th><th scope="col">' . esc_html__( 'Action', 'torqueharbor' ) . '</th></tr></thead><tbody>';
			foreach ( $records['items'] as $record ) {
				$detail = 'customer' === $type ? $record['data']['email'] : ( $is_category ? ( isset( $record['data']['description'] ) ? $record['data']['description'] : '' ) : $record['code'] );
				echo '<tr><th scope="row">' . esc_html( $record['label'] ) . '</th><td>' . esc_html( $detail ) . '</td><td>' . esc_html( $record['archived'] ? TQH_Guarded_Messages::tqh_get( 'Archived', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Active', 'torqueharbor' ) ) . '</td><td><a href="' . esc_url( $this->tqh_link( $type, array( $is_category ? 'tqh_category' : 'tqh_edit' => $record['id'] ) ) ) . '">' . esc_html__( 'View / edit', 'torqueharbor' ) . '<span class="screen-reader-text"> ' . esc_html( $record['label'] ) . '</span></a></td></tr>';
			}
			echo '</tbody></table></div>';
		}
		$args = array(
			'tqh_search' => $search,
			'tqh_state'  => $state,
			'tqh_order'  => $order,
		);
		$this->tqh_pagination( $type, $page_key, $page, $records['total'], $args );
		echo '</section>';
	}

	/**
	 * Outputs explicit paging without loading an entire record collection.
	 *
	 * @since 1.0.0
	 * @param string $type Route record type.
	 * @param string $key Owned page query argument.
	 * @param int    $page Current one-based page.
	 * @param int    $total Actual matching total.
	 * @param array  $args Preserved scoped query arguments.
	 */
	private function tqh_pagination( $type, $key, $page, $total, $args ) {
		echo '<nav aria-label="' . esc_attr__( 'Record pages', 'torqueharbor' ) . '"><p>';
		/* translators: 1: current page, 2: matching record count. */
		echo esc_html( sprintf( TQH_Guarded_Messages::tqh_get( 'Page %1$d · %2$d records', 'torqueharbor' ), $page, $total ) ) . ' ';
		if ( 1 < $page ) {
			echo '<a class="button" href="' . esc_url( $this->tqh_link( $type, array_merge( $args, array( $key => $page - 1 ) ) ) ) . '">' . esc_html__( 'Previous', 'torqueharbor' ) . '</a> ';
		}
		if ( $page * 20 < $total ) {
			echo '<a class="button" href="' . esc_url( $this->tqh_link( $type, array_merge( $args, array( $key => $page + 1 ) ) ) ) . '">' . esc_html__( 'Next', 'torqueharbor' ) . '</a>';
		}
		echo '</p></nav>';
	}

	/**
	 * Renders one real record form with safe redisplay and explicit revision.
	 *
	 * @since 1.0.0
	 * @param string     $action Fixed save action.
	 * @param array|null $record Existing record, or null when creating.
	 */
	private function tqh_editor( $action, $record ) {
		$values = null === $record ? array() : $record['data'];
		if ( null !== $record ) {
			$values['owner_id']    = (string) $record['owner_id'];
			$values['customer_id'] = (string) $record['customer_id'];
			$values['category_id'] = (string) $record['parent_id'];
			$values['label']       = $record['label'];
			$values['archived']    = (bool) $record['archived'];
		}
		$defaults = array(
			'owner_id'      => '0',
			'customer_id'   => '0',
			'ownership'     => 'customer',
			'odometer_unit' => 'km',
			'kind'          => 'odometer',
			'measured_at'   => gmdate( 'Y-m-d\TH:i:s' ),
		);
		$values   = array_merge( $defaults, $values );
		if ( isset( $this->tqh_submitted[ $action ] ) ) {
			foreach ( $this->tqh_fields( $action ) as $key => $field ) {
				$values[ $key ] = 'checkbox' === $field[1] ? isset( $this->tqh_submitted[ $action ][ $key ] ) : ( isset( $this->tqh_submitted[ $action ][ $key ] ) ? $this->tqh_submitted[ $action ][ $key ] : '' );
			}
		}
		$heading = 'customer_save' === $action ? TQH_Guarded_Messages::tqh_get( 'Customer details', 'torqueharbor' ) : ( 'vehicle_save' === $action ? TQH_Guarded_Messages::tqh_get( 'Vehicle details', 'torqueharbor' ) : ( 'category_save' === $action ? TQH_Guarded_Messages::tqh_get( 'Category details', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Add reading', 'torqueharbor' ) ) );
		echo '<section class="tqh-panel"><h2>' . esc_html( $heading ) . '</h2><form method="post">';
		$this->tqh_hidden_fields( $action, $record );
		foreach ( $this->tqh_fields( $action ) as $key => $field ) {
			$value    = isset( $values[ $key ] ) ? $values[ $key ] : '';
			$input_id = 'tqh-identity-' . $action . '-' . $key;
			echo '<div class="tqh-field"><label for="' . esc_attr( $input_id ) . '">' . esc_html( $field[0] ) . '</label><div>';
			if ( 'ownership' === $key && null !== $record ) {
				echo '<input id="' . esc_attr( $input_id ) . '" type="text" value="' . esc_attr( $field[2][ $record['data']['ownership'] ] ) . '" readonly><input type="hidden" name="tqh_identity[ownership]" value="' . esc_attr( $record['data']['ownership'] ) . '"><p class="tqh-help">' . esc_html__( 'Ownership is fixed after creation. Create a separate company vehicle for rental inventory.', 'torqueharbor' ) . '</p>';
			} elseif ( 'checkbox' === $field[1] ) {
				echo '<input id="' . esc_attr( $input_id ) . '" name="tqh_identity[' . esc_attr( $key ) . ']" type="checkbox" value="1" ' . checked( (bool) $value, true, false ) . '>';
			} elseif ( 'select' === $field[1] ) {
				echo '<select id="' . esc_attr( $input_id ) . '" name="tqh_identity[' . esc_attr( $key ) . ']">';
				foreach ( $field[2] as $option => $label ) {
					echo '<option value="' . esc_attr( $option ) . '" ' . selected( $value, $option, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select>';
			} elseif ( in_array( $field[1], array( 'user', 'customer', 'vehicle_category' ), true ) ) {
				$this->tqh_picker( $input_id, $key, $field[1], (string) $value );
			} elseif ( 'textarea' === $field[1] ) {
				echo '<textarea id="' . esc_attr( $input_id ) . '" name="tqh_identity[' . esc_attr( $key ) . ']" rows="4" maxlength="' . esc_attr( $field[2] ) . '">' . esc_textarea( $value ) . '</textarea>';
			} else {
				$input_type = 'decimal' === $field[1] ? 'text' : $field[1];
				echo '<input id="' . esc_attr( $input_id ) . '" name="tqh_identity[' . esc_attr( $key ) . ']" type="' . esc_attr( $input_type ) . '" value="' . esc_attr( $value ) . '"' . ( in_array( $key, array( 'name', 'email', 'label', 'value', 'measured_at' ), true ) ? ' required' : '' ) . ( 'year' === $key ? ' min="1886" max="' . esc_attr( 1 + (int) gmdate( 'Y' ) ) . '" step="1"' : '' ) . ( 'datetime-local' === $field[1] ? ' step="1"' : '' ) . ( is_int( $field[2] ) && 0 < $field[2] ? ' maxlength="' . esc_attr( $field[2] ) . '"' : '' ) . ( 'decimal' === $field[1] ? ' inputmode="decimal" pattern="[0-9]+(\.[0-9]{1,3})?"' : '' ) . '>';
			}
			if ( 'owner_id' === $key ) {
				echo '<p class="tqh-help">' . esc_html__( 'Link an account explicitly. Matching email addresses never link accounts automatically.', 'torqueharbor' ) . '</p>';
			} elseif ( 'customer_id' === $key ) {
				echo '<p class="tqh-help">' . esc_html__( 'Customer vehicles require an active customer. Company vehicles must have no customer selected.', 'torqueharbor' ) . '</p>';
			} elseif ( 'year' === $key ) {
				echo '<p class="tqh-help">' . esc_html__( 'Optional. Leave blank to clear the saved year.', 'torqueharbor' ) . '</p>';
			} elseif ( 'rentable' === $key ) {
				echo '<p class="tqh-help">' . esc_html__( 'Only company vehicles can be available for rental.', 'torqueharbor' ) . '</p>';
			} elseif ( 'kind' === $key ) {
				echo '<p class="tqh-help">' . esc_html__( 'Odometer readings use the saved vehicle unit. Engine readings use hours. Values and times must agree with the existing history.', 'torqueharbor' ) . '</p>';
			}
			echo '</div></div>';
		}
		echo '<p><button type="submit" class="tqh-button tqh-button-primary">' . esc_html( 'reading_add' === $action ? TQH_Guarded_Messages::tqh_get( 'Record reading', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Save Changes', 'torqueharbor' ) ) . '</button></p></form></section>';
	}

	/**
	 * Outputs authentication/scope/revision/idempotency metadata for one form.
	 *
	 * @since 1.0.0
	 * @param string     $action Fixed action.
	 * @param array|null $record Actual selected record or null.
	 */
	private function tqh_hidden_fields( $action, $record ) {
		wp_nonce_field( 'tqh_identity_save', 'tqh_identity_nonce' );
		$key      = isset( $this->tqh_keys[ $action ] ) ? $this->tqh_keys[ $action ] : wp_generate_uuid4();
		$revision = isset( $this->tqh_revisions[ $action ] ) ? $this->tqh_revisions[ $action ] : ( null === $record ? '' : $record['revision'] );
		echo '<input type="hidden" name="tqh_domain_action" value="' . esc_attr( $action ) . '"><input type="hidden" name="tqh_domain_id" value="' . esc_attr( null === $record ? 0 : $record['id'] ) . '"><input type="hidden" name="tqh_domain_revision" value="' . esc_attr( $revision ) . '"><input type="hidden" name="tqh_domain_key" value="' . esc_attr( $key ) . '">';
	}

	/**
	 * Renders explicit archive/restore without deleting history.
	 *
	 * @since 1.0.0
	 * @param string $type Customer or vehicle.
	 * @param array  $record Actual current record.
	 */
	private function tqh_archive_form( $type, $record ) {
		$action   = 'customer' === $type ? 'customer_archive' : 'vehicle_archive';
		$archived = isset( $this->tqh_submitted[ $action ]['archived'] ) ? $this->tqh_submitted[ $action ]['archived'] : ( $record['archived'] ? '0' : '1' );
		$label    = '0' === $archived ? TQH_Guarded_Messages::tqh_get( 'Restore record', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Archive record', 'torqueharbor' );
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Record status', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Archiving retains linked history. Restore a record when it should become active again.', 'torqueharbor' ) . '</p><form method="post" data-tqh-confirm="' . esc_attr__( 'Apply this archive or restore action to the selected record? Linked history is retained.', 'torqueharbor' ) . '">';
		$this->tqh_hidden_fields( $action, $record );
		echo '<input type="hidden" name="tqh_identity[archived]" value="' . esc_attr( $archived ) . '"><button type="submit" class="tqh-button">' . esc_html( $label ) . '</button></form></section>';
	}

	/**
	 * Renders an actual saved selection plus bounded server-side lookup controls.
	 *
	 * @since 1.0.0
	 * @param string $input_id Unique control ID.
	 * @param string $key Command field name.
	 * @param string $type Allowlisted lookup type.
	 * @param string $value Current selected numeric ID.
	 */
	private function tqh_picker( $input_id, $key, $type, $value ) {
		$label = TQH_Guarded_Messages::tqh_get( 'None selected', 'torqueharbor' );
		if ( 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', $value ) && false !== filter_var( $value, FILTER_VALIDATE_INT ) ) {
			if ( 'user' === $type ) {
				$user  = get_userdata( (int) $value );
				$label = $user ? $user->display_name . ' (' . $user->user_login . ')' : TQH_Guarded_Messages::tqh_get( 'Unavailable account', 'torqueharbor' );
			} else {
				$related = $this->tqh_plugin->tqh_records()->tqh_get_record( $type, (int) $value );
				$label   = is_array( $related ) ? $related['label'] : TQH_Guarded_Messages::tqh_get( 'Unavailable record', 'torqueharbor' );
			}
		}
		echo '<div class="tqh-lookup" data-tqh-kind="' . esc_attr( $type ) . '"><select id="' . esc_attr( $input_id ) . '" name="tqh_identity[' . esc_attr( $key ) . ']"' . ( 'vehicle_category' === $type ? ' required' : '' ) . '><option value="' . esc_attr( 'vehicle_category' === $type ? '' : '0' ) . '">' . esc_html__( 'None selected', 'torqueharbor' ) . '</option>';
		if ( '0' !== $value && '' !== $value ) {
			echo '<option value="' . esc_attr( $value ) . '" selected>' . esc_html( $label ) . '</option>';
		}
		echo '</select><p><label for="' . esc_attr( $input_id . '-search' ) . '" class="screen-reader-text">' . esc_html__( 'Search available choices', 'torqueharbor' ) . '</label><input type="search" id="' . esc_attr( $input_id . '-search' ) . '" class="tqh-lookup-search" maxlength="80" placeholder="' . esc_attr__( 'Search by name', 'torqueharbor' ) . '"></p><p><button type="button" class="button tqh-lookup-run">' . esc_html__( 'Search', 'torqueharbor' ) . '</button> <button type="button" class="button tqh-lookup-previous" disabled>' . esc_html__( 'Previous', 'torqueharbor' ) . '</button> <button type="button" class="button tqh-lookup-next" disabled>' . esc_html__( 'Next', 'torqueharbor' ) . '</button></p><p class="tqh-help tqh-lookup-status" role="status"></p></div>';
	}

	/**
	 * Serves capability-checked, nonce-protected, paginated relationship labels.
	 *
	 * @since 1.0.0
	 */
	public function tqh_lookup() {
		check_ajax_referer( 'tqh_identity_lookup', 'nonce' );
		try {
			$type = $this->tqh_input( 'kind' );
			if ( ! in_array( $type, array( 'user', 'customer', 'vehicle_category' ), true ) || ! ( current_user_can( 'user' === $type ? 'tqh_manage_customers' : 'tqh_manage_vehicles' ) || ( 'customer' === $type && current_user_can( 'tqh_manage_customers' ) ) ) ) {
				wp_send_json_error( array( 'message' => TQH_Guarded_Messages::tqh_get( 'These choices are unavailable for your access.', 'torqueharbor' ) ), 403 );
			}
			$search = sanitize_text_field( $this->tqh_input( 'search' ) );
			$page   = $this->tqh_integer( $this->tqh_input( 'lookup_page', INPUT_GET, '1' ), 1, 1000000 );
			if ( 255 < strlen( $search ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_admin_search', TQH_Guarded_Messages::tqh_get( 'Use a shorter search phrase.', 'torqueharbor' ) );
			}
			$items = array();
			if ( 'user' === $type ) {
				$query = new WP_User_Query(
					array(
						'number'         => 20,
						'offset'         => ( $page - 1 ) * 20,
						'search'         => '' === $search ? '' : '*' . $search . '*',
						'search_columns' => array( 'user_login', 'display_name' ),
						'orderby'        => 'ID',
						'order'          => 'ASC',
						'count_total'    => true,
					)
				);
				foreach ( $query->get_results() as $user ) {
					$items[] = array(
						'id'    => $user->ID,
						'label' => $user->display_name . ' (' . $user->user_login . ')',
					);
				}
				$total = $query->get_total();
			} else {
				$filters = array(
					'archived' => 0,
					'order_by' => 'label',
					'order'    => 'ASC',
				);
				if ( '' !== $search ) {
					$filters['search'] = $search;
				}
				$result = $this->tqh_plugin->tqh_records()->tqh_query_records( $type, $filters, 20, ( $page - 1 ) * 20 );
				if ( is_wp_error( $result ) ) {
					wp_send_json_error( array( 'message' => TQH_Guarded_Messages::tqh_get( 'The choices could not be read. Try again.', 'torqueharbor' ) ), 503 );
				}
				foreach ( $result['items'] as $record ) {
					$items[] = array(
						'id'    => $record['id'],
						'label' => $record['label'],
					);
				}
				$total = $result['total'];
			}
			wp_send_json_success(
				array(
					'items'    => $items,
					'page'     => $page,
					'has_more' => $page * 20 < $total,
				)
			);
		} catch ( TQH_Domain_Exception $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ), 400 );
		}
	}

	/**
	 * Renders immutable attributed readings and their actual append command.
	 *
	 * @since 1.0.0
	 * @param array $vehicle Actual selected individual vehicle.
	 * @throws TQH_Domain_Exception When the history cannot be read.
	 */
	private function tqh_readings( $vehicle ) {
		$page   = $this->tqh_integer( $this->tqh_input( 'tqh_reading_page', INPUT_GET, '1' ), 1, 1000000 );
		$result = $this->tqh_plugin->tqh_records()->tqh_query_records(
			'vehicle_reading',
			array(
				'vehicle_id' => $vehicle['id'],
				'order_by'   => 'start_at',
				'order'      => 'DESC',
			),
			20,
			( $page - 1 ) * 20
		);
		if ( is_wp_error( $result ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_admin_readings', TQH_Guarded_Messages::tqh_get( 'The vehicle reading history is unavailable.', 'torqueharbor' ) );
		}
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Reading history', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Readings retain their value, measured time and recording account. Existing readings are not overwritten.', 'torqueharbor' ) . '</p>';
		if ( $result['items'] ) {
			echo '<div class="tqh-table-region" role="region" tabindex="0" aria-label="' . esc_attr__( 'Vehicle reading history', 'torqueharbor' ) . '"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Reading', 'torqueharbor' ) . '</th><th scope="col">' . esc_html__( 'Value', 'torqueharbor' ) . '</th><th scope="col">' . esc_html__( 'Measured at (UTC)', 'torqueharbor' ) . '</th><th scope="col">' . esc_html__( 'Recorded by', 'torqueharbor' ) . '</th></tr></thead><tbody>';
			foreach ( $result['items'] as $reading ) {
				$actor = get_userdata( $reading['data']['recorded_by'] );
				$value = intdiv( $reading['quantity'], 1000 ) . '.' . str_pad( (string) ( $reading['quantity'] % 1000 ), 3, '0', STR_PAD_LEFT );
				echo '<tr><th scope="row">' . esc_html( $reading['label'] ) . '</th><td>' . esc_html( $value . ' ' . $reading['data']['unit'] ) . '</td><td>' . esc_html( $reading['start_at'] ) . '</td><td>' . esc_html( $actor ? $actor->display_name : TQH_Guarded_Messages::tqh_get( 'Unavailable account', 'torqueharbor' ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p>' . esc_html__( 'No readings recorded on this page.', 'torqueharbor' ) . '</p>';
		}
		$this->tqh_pagination( 'vehicle', 'tqh_reading_page', $page, $result['total'], array( 'tqh_edit' => $vehicle['id'] ) );
		echo '</section>';
		if ( ! $vehicle['archived'] ) {
			$this->tqh_editor( 'reading_add', $vehicle );
		}
	}
}
