<?php
/**
 * Persistent profile answers, separate from identity and booking intake.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validates actual configured profile fields through one guarded domain operation.
 *
 * @since 1.0.0
 */
final class TQH_Customer_Profile_Fields {
	/**
	 * Request-local feedback and retained unresolved input.
	 *
	 * @var array
	 */
	private static $tqh_state = array();

	/**
	 * Registers the domain command and the existing Customers-page editor.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Shared application services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ) {
		$plugin->tqh_commands()->tqh_register( 'customers.fields.save', array( __CLASS__, 'tqh_save' ), array( 'TQH_Customer_Verification', 'tqh_authorize' ) );
		add_action( 'admin_init', array( __CLASS__, 'tqh_handle' ), 13 );
		add_action( 'tqh_admin_render_customers', array( __CLASS__, 'tqh_render' ), 15 );
	}

	/**
	 * Saves configured profile values with current ownership and exact revision.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded transaction.
	 * @param array            $payload Customer id/revision and typed profile answers.
	 * @param TQH_Actor        $actor Actual captured actor.
	 * @return array Updated customer record.
	 * @throws TQH_Domain_Exception When fields or current authorization are invalid.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		TQH_Data::tqh_require( ! array_diff( array_keys( $payload ), array( 'id', 'revision', 'answers' ) ) && isset( $payload['answers'] ) && is_array( $payload['answers'] ) );
		$id       = TQH_Customers::tqh_optional_id( $payload, 'id' );
		$customer = 0 < $id ? $unit->tqh_get_record( 'customer', $id ) : null;
		TQH_Data::tqh_require( null !== $customer && 0 === $customer['archived'] );
		$revision              = TQH_Customers::tqh_revision( $payload, $customer );
		$validated             = TQH_Fields::tqh_validate( $unit, 'profile', array(), $payload['answers'], $customer['data']['custom_fields'] ?? array(), $actor, $id );
		$data                  = $customer['data'];
		$data['custom_fields'] = $validated['values'];
		return $unit->tqh_save_record(
			'customer',
			array(
				'id'   => $id,
				'data' => $data,
			),
			$revision
		);
	}

	/**
	 * Preserves original bounded scalar controls for explicit typed validation.
	 *
	 * @since 1.0.0
	 * @param mixed $value Original submitted scalar.
	 * @return string|false Valid UTF-8 scalar or rejection.
	 */
	public static function tqh_scalar( $value ) {
		return is_string( $value ) && 4000 >= mb_strlen( $value, 'UTF-8' ) && mb_check_encoding( $value, 'UTF-8' ) && false === strpos( $value, "\0" ) ? $value : false;
	}

	/**
	 * Handles only the actual manager profile-answer form.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_handle() {
		if ( ! isset( $_POST['tqh_profile_save'] ) ) {
			return;
		}
		check_admin_referer( 'tqh_profile_fields', 'tqh_profile_nonce' );
		if ( ! current_user_can( 'tqh_manage_customers' ) ) {
			wp_die( esc_html__( 'You cannot manage customer profile fields.', 'torqueharbor' ), '', array( 'response' => 403 ) );
		}
		$id       = filter_input( INPUT_POST, 'tqh_profile_customer', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$revision = filter_input( INPUT_POST, 'tqh_profile_revision', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$key      = filter_input( INPUT_POST, 'tqh_profile_key', FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_scalar' ) ) );
		$answers  = filter_input( INPUT_POST, 'tqh_answers_json', FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_json_scalar' ) ) );
		try {
			TQH_Data::tqh_require( is_int( $id ) && is_int( $revision ) && is_string( $key ) && wp_is_uuid( $key, 4 ) && is_string( $answers ) );
			$values = json_decode( $answers, true );
			TQH_Data::tqh_require( JSON_ERROR_NONE === json_last_error() && is_array( $values ) );
			self::$tqh_state = array(
				'id'       => $id,
				'revision' => $revision,
				'key'      => $key,
				'answers'  => $values,
			);
			$result          = tqh_plugin()->tqh_commands()->tqh_execute(
				'customers.fields.save',
				array(
					'id'       => $id,
					'revision' => $revision,
					'answers'  => $values,
				),
				TQH_Actor::tqh_current_user(),
				$key
			);
			if ( is_wp_error( $result ) ) {
				self::$tqh_state['error'] = $result->get_error_message();
			} else {
				self::$tqh_state = array(
					'id'      => $id,
					'success' => TQH_Guarded_Messages::tqh_get( 'The customer profile fields were saved.', 'torqueharbor' ),
				);
			}
		} catch ( TQH_Domain_Exception $error ) {
			self::$tqh_state['error'] = $error->getMessage();
		}
	}

	/**
	 * Preserves a bounded JSON transport envelope without editing its typed values.
	 *
	 * @since 1.0.0
	 * @param mixed $value Original submitted envelope.
	 * @return string|false Valid bounded UTF-8 scalar or rejection.
	 */
	public static function tqh_json_scalar( $value ) {
		return is_string( $value ) && 65536 >= strlen( $value ) && mb_check_encoding( $value, 'UTF-8' ) ? $value : false;
	}

	/**
	 * Renders normal conditional inputs for an existing explicit customer.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_render() {
		if ( ! current_user_can( 'tqh_manage_customers' ) ) {
			return;
		}
		$id = self::$tqh_state['id'] ?? filter_input( INPUT_GET, 'tqh_edit', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		if ( ! is_int( $id ) || 0 >= $id ) {
			return;
		}
		$snapshot = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id ) {
				return array(
					'customer'    => $unit->tqh_get_record( 'customer', $id ),
					'definitions' => TQH_Fields::tqh_definitions( $unit, 'profile' ),
				);
			}
		);
		if ( is_wp_error( $snapshot ) || null === $snapshot['customer'] || 1 === $snapshot['customer']['archived'] || ! $snapshot['definitions'] ) {
			return;
		}
		$customer = $snapshot['customer'];
		$existing = $customer['data']['custom_fields'] ?? array();
		$draft    = self::$tqh_state['answers'] ?? array();
		$values   = array_merge( $existing, $draft );
		echo '<section class="tqh-panel" id="tqh-profile-fields"><h2>' . esc_html__( 'Customer profile fields', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'These answers stay on this customer profile. Booking questions and driver details are collected separately.', 'torqueharbor' ) . '</p>';
		foreach ( array( 'success', 'error' ) as $kind ) {
			if ( isset( self::$tqh_state[ $kind ] ) ) {
				echo '<p class="tqh-feedback tqh-feedback-' . esc_attr( $kind ) . '" role="status">' . esc_html( self::$tqh_state[ $kind ] ) . '</p>';
			}
		}
		echo '<form method="post" class="tqh-profile-form" data-tqh-draft="' . esc_attr( wp_json_encode( $draft ) ) . '" data-tqh-customer="' . esc_attr( $id ) . '">';
		wp_nonce_field( 'tqh_profile_fields', 'tqh_profile_nonce' );
		echo '<input type="hidden" name="tqh_profile_save" value="1"><input type="hidden" name="tqh_profile_customer" value="' . esc_attr( $id ) . '"><input type="hidden" name="tqh_profile_revision" value="' . esc_attr( self::$tqh_state['revision'] ?? $customer['revision'] ) . '"><input type="hidden" name="tqh_profile_key" value="' . esc_attr( self::$tqh_state['key'] ?? wp_generate_uuid4() ) . '"><input type="hidden" name="tqh_answers_json" value="{}">';
		TQH_Field_Form::tqh_render(
			$snapshot['definitions'],
			'profile',
			array(),
			$values,
			'tqh_profile_answers',
			true,
			false,
			static function ( $field, $name, $value, $disabled ) use ( $id ) {
				TQH_Private_Files::tqh_render_control( $field, $name, $value, $disabled, $id );
			}
		);
		echo '<button class="tqh-button tqh-button-primary" type="submit">' . esc_html__( 'Save profile fields', 'torqueharbor' ) . '</button><p class="tqh-profile-status" role="status"></p></form></section>';
		wp_enqueue_script( 'tqh-profile-fields', TQH_URL . 'assets/js/fields/profile.js', array( 'jquery', 'tqh-field-inputs' ), TQH_VERSION, true );
		wp_localize_script( 'tqh-profile-fields', 'tqhProfileFields', array( 'unavailable' => TQH_Guarded_Messages::tqh_get( 'The profile form is unavailable. Reload the page before saving.', 'torqueharbor' ) ) );
	}
}
