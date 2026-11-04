<?php
/**
 * Classic WordPress widget for the shared live TorqueHarbor views.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Uses native widget persistence, controls and live rendering.
 *
 * @since 1.0.0
 */
final class TQH_Classic_Widget extends WP_Widget {
	/**
	 * Declares the native widget identity without registering a parallel workflow.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct(
			'tqh_public_view',
			__( 'TorqueHarbor view', 'torqueharbor' ),
			array(
				'description'                 => __( 'Display booking, the service catalog or the customer portal.', 'torqueharbor' ),
				'customize_selective_refresh' => true,
			)
		);
	}

	/**
	 * Renders the current native widget using the shared actual public consumer.
	 *
	 * @since 1.0.0
	 * @param array $args Native sidebar wrappers, never used as business attributes.
	 * @param array $instance Stored native shared attributes.
	 */
	public function widget( $args, $instance ) {
		echo wp_kses_post( $args['before_widget'] ?? '' );
		TQH_Embed::tqh_output( is_array( $instance ) ? $instance : array() );
		echo wp_kses_post( $args['after_widget'] ?? '' );
	}

	/**
	 * Validates posted widget settings through the shared normalizer.
	 *
	 * @since 1.0.0
	 * @param array $new_instance Native unslashed widget settings.
	 * @param array $old_instance Last saved settings, preserved after invalid input.
	 * @return array Typed shared settings or prior values with safe editor feedback.
	 */
	public function update( $new_instance, $old_instance ) {
		if ( ! is_array( $new_instance ) || ! is_array( $old_instance ) ) {
			return array();
		}
		foreach ( array( 'show_filters', 'show_faq', 'popup' ) as $key ) {
			$new_instance[ $key ] = array_key_exists( $key, $new_instance ) ? $new_instance[ $key ] : false;
		}
		$values = TQH_Embed::tqh_normalize( $new_instance );
		if ( is_wp_error( $values ) ) {
			$old_instance['_tqh_error'] = $values->get_error_message();
			return $old_instance;
		}
		return $values;
	}

	/**
	 * Provides native escaped form controls and current safe entity labels.
	 *
	 * @since 1.0.0
	 * @param array $instance Current widget settings.
	 */
	public function form( $instance ) {
		$values = array_merge( TQH_Embed::tqh_defaults(), is_array( $instance ) ? $instance : array() );
		if ( isset( $values['_tqh_error'] ) && is_string( $values['_tqh_error'] ) ) {
			echo '<p role="alert">' . esc_html( $values['_tqh_error'] ) . '</p>';
		}
		foreach ( TQH_Embed::tqh_fields() as $key => $field ) {
			$id      = $this->get_field_id( $key );
			$name    = $this->get_field_name( $key );
			$value   = $values[ $key ];
			$options = $field['options'] ?? ( 'integer' === $field['type'] ? TQH_Embed::tqh_choices( $key ) : array() );
			echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . '</label> ';
			if ( 'boolean' === $field['type'] ) {
				echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( true, $value, false ) . '>';
			} elseif ( isset( $field['options'] ) || 1 < count( $options ) ) {
				if ( 'integer' === $field['type'] && is_int( $value ) && ! isset( $options[ $value ] ) ) {
					$options[ $value ] = __( 'Current selection', 'torqueharbor' ) . ' (' . $value . ')';
				}
				echo '<select class="widefat" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
				foreach ( $options as $option => $label ) {
					echo '<option value="' . esc_attr( (string) $option ) . '" ' . selected( (string) $value, (string) $option, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select>';
			} else {
				echo '<input class="widefat" type="' . esc_attr( 'integer' === $field['type'] ? 'number' : 'text' ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . ( 'integer' === $field['type'] ? ' min="0" step="1"' : ' maxlength="100"' ) . '>';
			}
			echo '</p>';
		}
	}
}
