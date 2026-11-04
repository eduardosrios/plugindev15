<?php
/**
 * Shared typed inputs for actual profile, booking and driver forms.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the same non-executable visibility rules used by server validation.
 *
 * @since 1.0.0
 */
final class TQH_Field_Form {
	/**
	 * Outputs inputs after the enclosing domain has authorized its actual context.
	 *
	 * Controllers use window.tqhFieldValues(component) for typed changed answers
	 * and pass actual saved values separately to guarded server validation. The
	 * optional trusted file renderer owns the actual protected upload transport;
	 * it receives field, native input name, current file id and disabled state.
	 *
	 * @since 1.0.0
	 * @param array         $definitions Actual authorized scope definitions.
	 * @param string        $scope Profile, booking or driver.
	 * @param array         $service_ids Actual selected services.
	 * @param array         $existing Saved answers from the authorized record.
	 * @param string        $name Optional. Native control prefix. Default tqh_answers.
	 * @param bool          $internal Optional. Trusted manager access. Default false.
	 * @param bool          $reuse_profile Optional. Booking ask-once context. Default false.
	 * @param callable|null $file_renderer Optional. Trusted protected upload renderer. Default null shows a setup warning.
	 */
	public static function tqh_render( array $definitions, $scope, array $service_ids, array $existing, $name = 'tqh_answers', $internal = false, $reuse_profile = false, $file_renderer = null ) {
		TQH_Data::tqh_require( is_string( $name ) && 1 === preg_match( '/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/D', $name ) && ( null === $file_renderer || is_callable( $file_renderer ) ) );
		$visible = TQH_Field_Values::tqh_visible( $definitions, $scope, $service_ids, $existing, $internal, $reuse_profile, $existing );
		$model   = array();
		foreach ( TQH_Field_Values::tqh_order( $definitions ) as $key => $field ) {
			if ( $scope !== $field['scope'] || ( $field['internal'] && ! $internal ) || ( $field['service_ids'] && ! array_intersect( $field['service_ids'], $service_ids ) ) ) {
				continue;
			}
			$value         = $existing[ $key ] ?? ( 'checkboxes' === $field['type'] ? array() : ( 'file' === $field['type'] ? null : '' ) );
			$model[ $key ] = array(
				'type'       => $field['type'],
				'conditions' => $field['conditions'],
				'required'   => $field['required'],
				'saved'      => array_key_exists( $key, $existing ),
				'value'      => $value,
				'reuse'      => $reuse_profile && $field['ask_once'] && null !== $value && '' !== $value && array() !== $value,
			);
		}
		wp_enqueue_style( 'tqh-fields', TQH_URL . 'assets/css/fields/fields.css', array(), TQH_VERSION );
		wp_enqueue_script( 'tqh-field-inputs', TQH_URL . 'assets/js/fields/inputs.js', array( 'jquery' ), TQH_VERSION, true );
		wp_localize_script( 'tqh-field-inputs', 'tqhFieldForms', array( 'required' => TQH_Guarded_Messages::tqh_get( 'Choose at least one answer.', 'torqueharbor' ) ) );
		$instance = wp_unique_id( 'tqh-field-form-' );
		echo '<div class="tqh-fields tqh-field-form" id="' . esc_attr( $instance ) . '" data-tqh-model="' . esc_attr( wp_json_encode( $model ) ) . '">';
		foreach ( TQH_Field_Values::tqh_order( $definitions ) as $key => $field ) {
			if ( ! isset( $model[ $key ] ) || $model[ $key ]['reuse'] ) {
				continue;
			}
			$shown = isset( $visible[ $key ] );
			$id    = $instance . '-' . $key;
			$input = $name . '[' . $key . ']';
			$value = $model[ $key ]['value'];
			echo '<fieldset class="tqh-answer" data-tqh-field="' . esc_attr( $key ) . '"' . ( $shown ? '' : ' hidden disabled' ) . '><legend>' . esc_html( $field['label'] ) . ( $field['required'] ? ' <span aria-hidden="true">*</span><span class="screen-reader-text">' . esc_html__( 'Required', 'torqueharbor' ) . '</span>' : '' ) . '</legend>';
			if ( '' !== $field['description'] ) {
				echo '<p class="tqh-field-description" id="' . esc_attr( $id . '-help' ) . '">' . esc_html( $field['description'] ) . '</p>';
			}
			if ( 'content' === $field['type'] ) {
				if ( '' !== $field['link_url'] ) {
					echo '<p><a href="' . esc_url( $field['link_url'] ) . '">' . esc_html( $field['label'] ) . '</a></p>';
				}
			} elseif ( 'file' === $field['type'] ) {
				if ( null !== $file_renderer ) {
					call_user_func( $file_renderer, $field, $input, $value, ! $shown );
				} else {
					echo '<p role="status">' . esc_html__( 'Private upload is unavailable in this form. Use the protected attachment workflow before continuing.', 'torqueharbor' ) . '</p>';
				}
			} elseif ( in_array( $field['type'], array( 'select', 'radio', 'checkboxes' ), true ) ) {
				self::tqh_choices( $field, $input, $id, $value, $shown );
			} else {
				$scalar   = is_string( $value ) ? $value : '';
				$required = $shown && $field['required'] ? ' required' : '';
				echo '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . '</label>';
				if ( in_array( $field['type'], array( 'textarea', 'address' ), true ) ) {
					echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $input ) . '" rows="3" maxlength="4000"' . ( '' !== $field['description'] ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '' ) . esc_attr( $required ) . '>' . esc_textarea( $scalar ) . '</textarea>';
				} else {
					$type = in_array( $field['type'], array( 'date', 'time', 'number' ), true ) ? $field['type'] : 'text';
					echo '<input id="' . esc_attr( $id ) . '" name="' . esc_attr( $input ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( $scalar ) . '"' . ( 'number' === $type ? ' step="0.000001"' : '' ) . ( null !== $field['minimum'] ? ' min="' . esc_attr( $field['minimum'] ) . '"' : '' ) . ( null !== $field['maximum'] ? ' max="' . esc_attr( $field['maximum'] ) . '"' : '' ) . ( '' !== $field['description'] ? ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' : '' ) . esc_attr( $required ) . '>';
				}
			}
			echo '</fieldset>';
		}
		echo '</div>';
	}

	/**
	 * Outputs typed choice inputs without interpreting labels as HTML.
	 *
	 * @since 1.0.0
	 * @param array  $field Validated choice definition.
	 * @param string $name Native input name.
	 * @param string $id Unique component input identifier.
	 * @param mixed  $value Current saved value.
	 * @param bool   $shown Whether the input is initially visible.
	 */
	private static function tqh_choices( array $field, $name, $id, $value, $shown ) {
		if ( 'select' === $field['type'] ) {
			echo '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . '</label><select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . ( $shown && $field['required'] ? ' required' : '' ) . '><option value="">' . esc_html__( 'Choose an answer', 'torqueharbor' ) . '</option>';
			foreach ( $field['options'] as $key => $label ) {
				echo '<option value="' . esc_attr( $key ) . '" ' . selected( is_string( $value ) ? $value : '', $key, false ) . '>' . esc_html( $label ) . '</option>';
			}
			if ( is_string( $value ) && '' !== $value && ! isset( $field['options'][ $value ] ) ) {
				echo '<option selected disabled value="' . esc_attr( $value ) . '">' . esc_html__( 'Saved answer retained; choose to replace', 'torqueharbor' ) . '</option>';
			}
			echo '</select>';
			return;
		}
		foreach ( $field['options'] as $key => $label ) {
			$checked = 'checkboxes' === $field['type'] ? ( is_array( $value ) && in_array( $key, $value, true ) ) : $value === $key;
			echo '<label class="tqh-choice"><input id="' . esc_attr( $id . '-' . $key ) . '" name="' . esc_attr( $name . ( 'checkboxes' === $field['type'] ? '[]' : '' ) ) . '" type="' . esc_attr( 'checkboxes' === $field['type'] ? 'checkbox' : 'radio' ) . '" value="' . esc_attr( $key ) . '" ' . checked( $checked, true, false ) . ( $shown && $field['required'] && 'radio' === $field['type'] ? ' required' : '' ) . '> ' . esc_html( $label ) . '</label>';
		}
	}
}
