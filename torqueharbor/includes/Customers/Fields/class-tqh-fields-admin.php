<?php
/**
 * Manager forms for typed customer, booking and driver fields.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds a real field editor to the existing customer administration screen.
 *
 * @since 1.0.0
 */
final class TQH_Fields_Admin {
	/**
	 * Shared application services.
	 *
	 * @var TQH_Plugin
	 */
	private $tqh_plugin;

	/**
	 * Typed draft retained after a rejected or unresolved save.
	 *
	 * @var array
	 */
	private $tqh_draft = array();

	/**
	 * Plain customer feedback, escaped by the renderer.
	 *
	 * @var string
	 */
	private $tqh_feedback = '';

	/**
	 * Whether the last operation failed.
	 *
	 * @var bool
	 */
	private $tqh_failed = false;

	/**
	 * Stable command identity retained while completion is unresolved.
	 *
	 * @var string
	 */
	private $tqh_key = '';

	/**
	 * Saved selection after a successful command.
	 *
	 * @var array|null
	 */
	private $tqh_selected = null;

	/**
	 * Exact archive payload retained while completion is unconfirmed.
	 *
	 * @var array
	 */
	private $tqh_pending_archive = array();

	/**
	 * Whether to clear an obsolete edit selection after an accepted archive.
	 *
	 * @var bool
	 */
	private $tqh_archived = false;

	/**
	 * Registers scoped hooks without querying or mutating domain storage.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized application.
	 */
	public function __construct( TQH_Plugin $plugin ) {
		$this->tqh_plugin = $plugin;
		add_action( 'tqh_admin_render_customers', array( $this, 'tqh_render' ), 20 );
		add_action( 'admin_init', array( $this, 'tqh_handle' ), 12 );
		add_action( 'admin_enqueue_scripts', array( $this, 'tqh_assets' ) );
		add_action( 'wp_ajax_tqh_field_services', array( $this, 'tqh_services' ) );
	}

	/**
	 * Reads one scalar through the native sanitizing input boundary.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed input name.
	 * @param int    $source Optional. Input source. Default INPUT_POST.
	 * @return string Sanitized text or empty when absent.
	 */
	private function tqh_input( $name, $source = INPUT_POST ) {
		$value = filter_input( $source, $name, FILTER_CALLBACK, array( 'options' => 'sanitize_textarea_field' ) );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Reads one bounded list through the native sanitizing input boundary.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed list name.
	 * @return array Sanitized scalar list.
	 */
	private function tqh_list( $name ) {
		$value = filter_input(
			INPUT_POST,
			$name,
			FILTER_CALLBACK,
			array(
				'flags'   => FILTER_REQUIRE_ARRAY,
				'options' => 'sanitize_text_field',
			)
		);
		return is_array( $value ) ? array_values( $value ) : array();
	}

	/**
	 * Checks an integer without silently converting invalid input to zero.
	 *
	 * @since 1.0.0
	 * @param string $value Browser scalar.
	 * @param int    $minimum Minimum accepted integer.
	 * @return int Checked integer.
	 */
	private function tqh_integer( $value, $minimum = 0 ) {
		TQH_Data::tqh_require( 1 === preg_match( '/^[0-9]{1,18}$/D', $value ) && false !== filter_var( $value, FILTER_VALIDATE_INT ) && $minimum <= (int) $value );
		return (int) $value;
	}

	/**
	 * Collects ordinary form controls into the typed command representation.
	 *
	 * @since 1.0.0
	 * @return array Complete definition command payload.
	 */
	private function tqh_payload() {
		$field = array();
		foreach ( array( 'key', 'label', 'scope', 'type', 'description', 'link_url' ) as $key ) {
			$field[ $key ] = $this->tqh_input( 'tqh_field_' . $key );
		}
		foreach ( array( 'required', 'internal', 'ask_once' ) as $key ) {
			$field[ $key ] = '1' === $this->tqh_input( 'tqh_field_' . $key );
		}
		foreach ( array( 'minimum', 'maximum' ) as $key ) {
			$value         = $this->tqh_input( 'tqh_field_' . $key );
			$field[ $key ] = '' === $value ? null : $value;
		}
		$field['sort_order']  = $this->tqh_integer( $this->tqh_input( 'tqh_field_sort_order' ) );
		$field['service_ids'] = array_map( array( $this, 'tqh_integer' ), $this->tqh_list( 'tqh_field_services' ) );
		$field['options']     = array();
		for ( $index = 0; 50 > $index; ++$index ) {
			$key   = $this->tqh_input( 'tqh_option_key_' . $index );
			$label = $this->tqh_input( 'tqh_option_label_' . $index );
			if ( '' !== $label ) {
				TQH_Data::tqh_require( ! isset( $field['options'][ $key ] ) );
				$field['options'][ $key ] = $label;
			}
		}
		$field['conditions'] = array();
		for ( $index = 0; 8 > $index; ++$index ) {
			$source = $this->tqh_input( 'tqh_rule_field_' . $index );
			if ( '' !== $source ) {
				$field['conditions'][] = array(
					'field'    => $source,
					'operator' => $this->tqh_input( 'tqh_rule_operator_' . $index ),
					'values'   => $this->tqh_list( 'tqh_rule_values_' . $index ),
				);
			}
		}
		return $field;
	}

	/**
	 * Applies nonce-protected browser commands through the shared bus.
	 *
	 * @since 1.0.0
	 */
	public function tqh_handle() {
		$action = $this->tqh_input( 'tqh_field_action' );
		if ( ! in_array( $action, array( 'save', 'archive' ), true ) ) {
			return;
		}
		try {
			TQH_Data::tqh_require( current_user_can( 'tqh_manage_customers' ) && (bool) wp_verify_nonce( $this->tqh_input( 'tqh_field_' . $action . '_nonce' ), 'tqh_field_manager' ) );
			$id            = $this->tqh_integer( $this->tqh_input( 'tqh_field_id' ) );
			$revision      = $this->tqh_input( 'tqh_field_revision' );
			$this->tqh_key = $this->tqh_input( 'tqh_field_command_key' );
			$payload       = 'save' === $action ? $this->tqh_payload() : array();
			$payload['id'] = $id;
			if ( 0 < $id ) {
				$payload['revision'] = $this->tqh_integer( $revision, 1 );
			}
			TQH_Data::tqh_require( 'archive' !== $action || 0 < $id );
			$this->tqh_draft           = 'save' === $action ? $payload : array();
			$this->tqh_pending_archive = 'archive' === $action ? $payload : array();
			$result                    = $this->tqh_plugin->tqh_commands()->tqh_execute( 'field.' . $action, $payload, TQH_Actor::tqh_current_user(), $this->tqh_key );
			if ( is_wp_error( $result ) ) {
				$this->tqh_failed   = true;
				$this->tqh_feedback = $result->get_error_message();
				return;
			}
			$this->tqh_selected        = 'save' === $action ? $result : null;
			$this->tqh_archived        = 'archive' === $action;
			$this->tqh_pending_archive = array();
			$this->tqh_feedback        = 'save' === $action ? TQH_Guarded_Messages::tqh_get( 'Custom field saved.', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Custom field archived. Saved answers are retained.', 'torqueharbor' );
			$this->tqh_draft           = array();
			$this->tqh_key             = '';
		} catch ( TQH_Domain_Exception $error ) {
			$this->tqh_failed   = true;
			$this->tqh_feedback = $error->getMessage();
		}
	}

	/**
	 * Loads assets only on the actual customer manager screen.
	 *
	 * @since 1.0.0
	 * @param string $hook Current WordPress admin hook.
	 */
	public function tqh_assets( $hook ) {
		if ( 'torqueharbor_page_torqueharbor-customers' !== $hook || ! current_user_can( 'tqh_manage_customers' ) ) {
			return;
		}
		wp_enqueue_style( 'tqh-fields', TQH_URL . 'assets/css/fields/fields.css', array(), TQH_VERSION );
		wp_enqueue_script( 'tqh-fields-manager', TQH_URL . 'assets/js/fields/manager.js', array( 'jquery' ), TQH_VERSION, true );
		wp_localize_script(
			'tqh-fields-manager',
			'tqhFieldManager',
			array(
				'url'     => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'tqh_field_services' ),
				'failure' => TQH_Guarded_Messages::tqh_get( 'Services could not be read. Try again.', 'torqueharbor' ),
				'empty'   => TQH_Guarded_Messages::tqh_get( 'No matching services.', 'torqueharbor' ),
			)
		);
	}

	/**
	 * Serves bounded service choices to the actual field editor.
	 *
	 * @since 1.0.0
	 */
	public function tqh_services() {
		check_ajax_referer( 'tqh_field_services', 'nonce' );
		if ( ! current_user_can( 'tqh_manage_customers' ) ) {
			wp_send_json_error( array( 'message' => TQH_Guarded_Messages::tqh_get( 'These services are unavailable for your access.', 'torqueharbor' ) ), 403 );
		}
		try {
			$page   = $this->tqh_input( 'lookup_page', INPUT_GET );
			$page   = '' === $page ? 1 : $this->tqh_integer( $page, 1 );
			$search = $this->tqh_input( 'search', INPUT_GET );
			TQH_Data::tqh_require( 80 >= mb_strlen( $search ) && 1000000 >= $page );
			$filters = array(
				'archived' => 0,
				'order_by' => 'label',
			);
			if ( '' !== $search ) {
				$filters['search'] = $search;
			}
			$result = $this->tqh_plugin->tqh_records()->tqh_query_records( 'service', $filters, 20, ( $page - 1 ) * 20 );
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ), 503 );
			}
			$items = array();
			foreach ( $result['items'] as $record ) {
				$items[] = array(
					'id'    => $record['id'],
					'label' => $record['label'],
				);
			}
			wp_send_json_success(
				array(
					'items' => $items,
					'page'  => $page,
					'more'  => $page * 20 < $result['total'],
				)
			);
		} catch ( TQH_Domain_Exception $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ), 400 );
		}
	}

	/**
	 * Renders saved definitions and a normal field editor in the current shell.
	 *
	 * @since 1.0.0
	 */
	public function tqh_render() {
		if ( ! current_user_can( 'tqh_manage_customers' ) ) {
			return;
		}
		try {
			$scope  = $this->tqh_input( 'tqh_field_scope', INPUT_GET );
			$scope  = in_array( $scope, array( 'profile', 'booking', 'driver' ), true ) ? $scope : 'profile';
			$id     = $this->tqh_input( 'tqh_field_edit', INPUT_GET );
			$id     = '' === $id ? 0 : $this->tqh_integer( $id );
			$id     = $this->tqh_archived ? 0 : $id;
			$record = $this->tqh_selected;
			if ( null === $record && 0 < $id ) {
				$record = $this->tqh_plugin->tqh_records()->tqh_get_record( 'custom_field', $id );
				TQH_Data::tqh_require( is_array( $record ) && ( 0 === $record['archived'] || ( $this->tqh_pending_archive && $this->tqh_pending_archive['id'] === $record['id'] ) ) );
			}
			if ( $this->tqh_draft ) {
				$scope = $this->tqh_draft['scope'];
			} elseif ( null !== $record ) {
				$scope = $record['status'];
			}
			$result = $this->tqh_plugin->tqh_records()->tqh_query_records(
				'custom_field',
				array(
					'status'   => $scope,
					'archived' => 0,
					'order_by' => 'sort_order',
				),
				101
			);
			TQH_Data::tqh_require( is_array( $result ) && 100 >= $result['total'] );
			echo '<section class="tqh-fields tqh-panel" id="tqh-custom-fields"><h2>' . esc_html__( 'Custom fields', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Keep lasting profile details separate from booking answers and driver intake. Archived fields retain previously saved answers.', 'torqueharbor' ) . '</p><nav aria-label="' . esc_attr__( 'Field scope', 'torqueharbor' ) . '">';
			foreach ( array(
				'profile' => TQH_Guarded_Messages::tqh_get( 'Customer profile', 'torqueharbor' ),
				'booking' => TQH_Guarded_Messages::tqh_get( 'Booking answers', 'torqueharbor' ),
				'driver'  => TQH_Guarded_Messages::tqh_get( 'Driver intake', 'torqueharbor' ),
			) as $key => $label ) {
				echo '<a class="button" href="' . esc_url(
					add_query_arg(
						array(
							'page'            => 'torqueharbor-customers',
							'tqh_field_scope' => $key,
						),
						admin_url( 'admin.php' )
					) . '#tqh-custom-fields'
				) . '"' . ( $scope === $key ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a> ';
			}
			echo '</nav>';
			if ( '' !== $this->tqh_feedback ) {
				echo '<p role="status" class="' . esc_attr( $this->tqh_failed ? 'tqh-fields-error' : 'tqh-fields-success' ) . '">' . esc_html( $this->tqh_feedback ) . '</p>';
			}
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Field', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Type', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Action', 'torqueharbor' ) . '</th></tr></thead><tbody>';
			foreach ( $result['items'] as $item ) {
				echo '<tr><th scope="row">' . esc_html( $item['label'] ) . '</th><td>' . esc_html( $item['data']['type'] ) . '</td><td><a href="' . esc_url(
					add_query_arg(
						array(
							'page'           => 'torqueharbor-customers',
							'tqh_field_edit' => $item['id'],
						),
						admin_url( 'admin.php' )
					) . '#tqh-field-editor'
				) . '">' . esc_html__( 'Edit field', 'torqueharbor' ) . '</a></td></tr>';
			}
			echo '</tbody></table><p><a class="button" href="' . esc_url(
				add_query_arg(
					array(
						'page'            => 'torqueharbor-customers',
						'tqh_field_scope' => $scope,
					),
					admin_url( 'admin.php' )
				) . '#tqh-field-editor'
			) . '">' . esc_html__( 'Add field', 'torqueharbor' ) . '</a></p>';
			if ( $this->tqh_pending_archive ) {
				$this->tqh_archive_form( $this->tqh_pending_archive['id'], $this->tqh_pending_archive['revision'], $this->tqh_key );
			} else {
				$this->tqh_editor( $scope, $record, $result['items'] );
			}
			echo '</section>';
		} catch ( TQH_Domain_Exception $error ) {
			echo '<p class="notice notice-error" role="alert">' . esc_html( $error->getMessage() ) . '</p>';
		}
	}

	/**
	 * Renders a connected label and one scalar input.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed input suffix.
	 * @param string $label Customer-facing label.
	 * @param string $value Current value.
	 * @param string $type Optional. Native input type. Default text.
	 * @param bool   $immutable Optional. Immutable identity control. Default false.
	 */
	private function tqh_control( $name, $label, $value, $type = 'text', $immutable = false ) {
		echo '<p><label for="tqh-field-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label><input id="tqh-field-' . esc_attr( $name ) . '" name="tqh_field_' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( $value ) . '"' . ( $immutable ? ' readonly' : '' ) . '></p>';
	}

	/**
	 * Renders type, options, service selection and typed condition controls.
	 *
	 * @since 1.0.0
	 * @param string     $scope Current profile, booking or driver scope.
	 * @param array|null $record Selected stored record or null.
	 * @param array      $records Active same-scope records for rule choices.
	 */
	private function tqh_editor( $scope, $record, array $records ) {
		$field = null === $record ? array(
			'key'         => '',
			'label'       => '',
			'scope'       => $scope,
			'type'        => 'text',
			'description' => '',
			'link_url'    => '',
			'required'    => false,
			'internal'    => false,
			'ask_once'    => false,
			'sort_order'  => 0,
			'service_ids' => array(),
			'options'     => array(),
			'conditions'  => array(),
			'minimum'     => null,
			'maximum'     => null,
		) : TQH_Fields::tqh_definition( $record );
		$field = array_merge( $field, $this->tqh_draft );
		if ( '' === $field['key'] && ! $this->tqh_draft ) {
			$field['key'] = 'field_' . str_replace( '-', '', wp_generate_uuid4() );
		}
		$id       = $this->tqh_draft['id'] ?? ( null === $record ? 0 : $record['id'] );
		$revision = $this->tqh_draft['revision'] ?? ( null === $record ? '' : $record['revision'] );
		$choices  = array();
		foreach ( $records as $item ) {
			if ( $item['code'] !== $field['key'] && in_array( $item['data']['type'], array( 'select', 'radio', 'checkboxes' ), true ) ) {
				$choices[ $item['code'] ] = array(
					'label'   => $item['label'],
					'options' => $item['data']['options'],
				);
			}
		}
		echo '<form method="post" id="tqh-field-editor" class="tqh-fields-editor" data-tqh-rule-choices="' . esc_attr( wp_json_encode( $choices ) ) . '"><h3>' . esc_html( 0 < $id ? TQH_Guarded_Messages::tqh_get( 'Edit custom field', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Add custom field', 'torqueharbor' ) ) . '</h3>';
		wp_nonce_field( 'tqh_field_manager', 'tqh_field_save_nonce' );
		echo '<input type="hidden" name="tqh_field_action" value="save"><input type="hidden" name="tqh_field_id" value="' . esc_attr( $id ) . '"><input type="hidden" name="tqh_field_revision" value="' . esc_attr( $revision ) . '"><input type="hidden" name="tqh_field_scope" value="' . esc_attr( $scope ) . '"><input type="hidden" name="tqh_field_command_key" value="' . esc_attr( '' !== $this->tqh_key ? $this->tqh_key : wp_generate_uuid4() ) . '">';
		$this->tqh_control( 'label', TQH_Guarded_Messages::tqh_get( 'Field label', 'torqueharbor' ), $field['label'] );
		echo '<input type="hidden" name="tqh_field_key" value="' . esc_attr( $field['key'] ) . '"><p class="description">' . esc_html__( 'Labels can change without losing saved answers. Choose the field type before the first save; existing answer types remain fixed.', 'torqueharbor' ) . '</p><p><label for="tqh-field-type">' . esc_html__( 'Field type', 'torqueharbor' ) . '</label><select id="tqh-field-type" name="tqh_field_type"' . ( 0 < $id ? ' disabled' : '' ) . '>';
		foreach ( array(
			'text'       => TQH_Guarded_Messages::tqh_get( 'Short text', 'torqueharbor' ),
			'textarea'   => TQH_Guarded_Messages::tqh_get( 'Long text', 'torqueharbor' ),
			'content'    => TQH_Guarded_Messages::tqh_get( 'Instructions / notice', 'torqueharbor' ),
			'select'     => TQH_Guarded_Messages::tqh_get( 'Dropdown', 'torqueharbor' ),
			'checkboxes' => TQH_Guarded_Messages::tqh_get( 'Checkbox choices', 'torqueharbor' ),
			'radio'      => TQH_Guarded_Messages::tqh_get( 'Radio choices', 'torqueharbor' ),
			'date'       => TQH_Guarded_Messages::tqh_get( 'Date', 'torqueharbor' ),
			'time'       => TQH_Guarded_Messages::tqh_get( 'Time', 'torqueharbor' ),
			'number'     => TQH_Guarded_Messages::tqh_get( 'Number', 'torqueharbor' ),
			'address'    => TQH_Guarded_Messages::tqh_get( 'Address', 'torqueharbor' ),
			'file'       => TQH_Guarded_Messages::tqh_get( 'Private attachment', 'torqueharbor' ),
		) as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $field['type'], $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>' . ( 0 < $id ? '<input type="hidden" name="tqh_field_type" value="' . esc_attr( $field['type'] ) . '">' : '' ) . '</p><p><label for="tqh-field-description">' . esc_html__( 'Help or notice text', 'torqueharbor' ) . '</label><textarea id="tqh-field-description" name="tqh_field_description" maxlength="2000" rows="3">' . esc_textarea( $field['description'] ) . '</textarea></p>';
		$this->tqh_control( 'link_url', TQH_Guarded_Messages::tqh_get( 'Notice link (optional)', 'torqueharbor' ), $field['link_url'], 'url' );
		$this->tqh_control( 'sort_order', TQH_Guarded_Messages::tqh_get( 'Display order', 'torqueharbor' ), (string) $field['sort_order'], 'number' );
		foreach ( array(
			'required' => TQH_Guarded_Messages::tqh_get( 'Require an answer when visible', 'torqueharbor' ),
			'internal' => TQH_Guarded_Messages::tqh_get( 'Managers only', 'torqueharbor' ),
			'ask_once' => TQH_Guarded_Messages::tqh_get( 'Ask once during booking (profile fields)', 'torqueharbor' ),
		) as $key => $label ) {
			echo '<p><label><input type="checkbox" name="tqh_field_' . esc_attr( $key ) . '" value="1" ' . checked( $field[ $key ], true, false ) . '> ' . esc_html( $label ) . '</label></p>';
		}
		$this->tqh_control( 'minimum', TQH_Guarded_Messages::tqh_get( 'Minimum (number, date or time)', 'torqueharbor' ), $field['minimum'] ?? '' );
		$this->tqh_control( 'maximum', TQH_Guarded_Messages::tqh_get( 'Maximum (number, date or time)', 'torqueharbor' ), $field['maximum'] ?? '' );
		$this->tqh_service_controls( $field['service_ids'] );
		echo '<fieldset class="tqh-field-options"><legend>' . esc_html__( 'Choices for dropdown, radio or checkboxes', 'torqueharbor' ) . '</legend><p class="description">' . esc_html__( 'Enter the choices customers can select. Renaming a choice keeps its saved answers linked.', 'torqueharbor' ) . '</p>';
		$options = array_keys( $field['options'] );
		for ( $index = 0; 50 > $index; ++$index ) {
			$key = $options[ $index ] ?? ( 'option_' . str_replace( '-', '', wp_generate_uuid4() ) );
			echo '<div class="tqh-option-row"' . ( $index >= max( 2, count( $options ) ) ? ' hidden' : '' ) . '><input type="hidden" name="tqh_option_key_' . esc_attr( $index ) . '" value="' . esc_attr( $key ) . '"><label>' . esc_html__( 'Choice label', 'torqueharbor' ) . ' <input name="tqh_option_label_' . esc_attr( $index ) . '" value="' . esc_attr( $field['options'][ $key ] ?? '' ) . '" maxlength="200"></label><button class="button tqh-remove-row" type="button">' . esc_html__( 'Remove choice', 'torqueharbor' ) . '</button></div>';
		}
		echo '<button class="button tqh-add-option" type="button">' . esc_html__( 'Add choice', 'torqueharbor' ) . '</button></fieldset><fieldset class="tqh-field-rules"><legend>' . esc_html__( 'Show only when all conditions match', 'torqueharbor' ) . '</legend><p class="description">' . esc_html__( 'Conditions use another visible choice field. Hidden required fields never block submission. Remove dependent conditions before archiving their source field.', 'torqueharbor' ) . '</p>';
		for ( $index = 0; 8 > $index; ++$index ) {
			$rule = $field['conditions'][ $index ] ?? array(
				'field'    => '',
				'operator' => 'in',
				'values'   => array(),
			);
			echo '<div class="tqh-rule-row"' . ( $index >= max( 1, count( $field['conditions'] ) ) ? ' hidden' : '' ) . '><label>' . esc_html__( 'Field', 'torqueharbor' ) . ' <select name="tqh_rule_field_' . esc_attr( $index ) . '" class="tqh-rule-source"><option value="">' . esc_html__( 'No condition', 'torqueharbor' ) . '</option>';
			foreach ( $choices as $key => $choice ) {
				echo '<option value="' . esc_attr( $key ) . '" ' . selected( $rule['field'], $key, false ) . '>' . esc_html( $choice['label'] ) . '</option>';
			}
			echo '</select></label><label>' . esc_html__( 'Match', 'torqueharbor' ) . ' <select name="tqh_rule_operator_' . esc_attr( $index ) . '"><option value="in" ' . selected( $rule['operator'], 'in', false ) . '>' . esc_html__( 'Any selected', 'torqueharbor' ) . '</option><option value="not_in" ' . selected( $rule['operator'], 'not_in', false ) . '>' . esc_html__( 'None selected', 'torqueharbor' ) . '</option></select></label><label>' . esc_html__( 'Choices', 'torqueharbor' ) . ' <select multiple class="tqh-rule-values" name="tqh_rule_values_' . esc_attr( $index ) . '[]">';
			foreach ( $choices[ $rule['field'] ]['options'] ?? array() as $key => $label ) {
				echo '<option value="' . esc_attr( $key ) . '" ' . selected( in_array( $key, $rule['values'], true ), true, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></label><button class="button tqh-remove-row" type="button">' . esc_html__( 'Remove condition', 'torqueharbor' ) . '</button></div>';
		}
		echo '<button class="button tqh-add-rule" type="button">' . esc_html__( 'Add condition', 'torqueharbor' ) . '</button></fieldset><p><button class="tqh-button tqh-button-primary" type="submit">' . esc_html__( 'Save field', 'torqueharbor' ) . '</button></p></form>';
		if ( 0 < $id ) {
			$this->tqh_archive_form( $id, $revision, wp_generate_uuid4() );
		}
	}

	/**
	 * Renders an exact archive operation, retaining its key after unknown outcome.
	 *
	 * @since 1.0.0
	 * @param int    $id Selected definition identifier.
	 * @param int    $revision Originally submitted revision.
	 * @param string $key Stable archive command identity.
	 */
	private function tqh_archive_form( $id, $revision, $key ) {
		echo '<form method="post"><p>' . esc_html__( 'Archiving keeps saved answers and removes this field from new forms. Retry an unconfirmed archive with the same operation.', 'torqueharbor' ) . '</p>';
		wp_nonce_field( 'tqh_field_manager', 'tqh_field_archive_nonce' );
		echo '<input type="hidden" name="tqh_field_action" value="archive"><input type="hidden" name="tqh_field_id" value="' . esc_attr( $id ) . '"><input type="hidden" name="tqh_field_revision" value="' . esc_attr( $revision ) . '"><input type="hidden" name="tqh_field_command_key" value="' . esc_attr( $key ) . '"><button class="button" type="submit">' . esc_html__( 'Archive field', 'torqueharbor' ) . '</button></form>';
	}

	/**
	 * Renders selected service labels and a paginated server-search picker.
	 *
	 * @since 1.0.0
	 * @param array $ids Actual selected positive service identifiers.
	 */
	private function tqh_service_controls( array $ids ) {
		echo '<fieldset class="tqh-field-services"><legend>' . esc_html__( 'Services', 'torqueharbor' ) . '</legend><p class="description">' . esc_html__( 'No selection applies to every service. Selected services restrict when the field appears.', 'torqueharbor' ) . '</p><label for="tqh-field-services">' . esc_html__( 'Selected services', 'torqueharbor' ) . '</label><select multiple name="tqh_field_services[]" id="tqh-field-services">';
		foreach ( $ids as $id ) {
			$record = $this->tqh_plugin->tqh_records()->tqh_get_record( 'service', $id );
			echo '<option selected value="' . esc_attr( $id ) . '">' . esc_html( is_array( $record ) ? $record['label'] : TQH_Guarded_Messages::tqh_get( 'Unavailable service', 'torqueharbor' ) ) . '</option>';
		}
		echo '</select><p><label for="tqh-field-service-search">' . esc_html__( 'Find services', 'torqueharbor' ) . '</label><input type="search" id="tqh-field-service-search" maxlength="80"> <button class="button tqh-service-search" type="button">' . esc_html__( 'Search', 'torqueharbor' ) . '</button></p><div class="tqh-service-results"></div><p><button class="button tqh-service-previous" type="button" disabled>' . esc_html__( 'Previous', 'torqueharbor' ) . '</button> <button class="button tqh-service-next" type="button" disabled>' . esc_html__( 'Next', 'torqueharbor' ) . '</button></p><p class="tqh-service-status" role="status"></p></fieldset>';
	}
}
