<?php
/**
 * Native WPBakery element and its required shortcode protocol.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers real WPBakery controls without duplicating shortcode business logic.
 *
 * @since 1.0.0
 */
final class TQH_WPBakery_Embed {
	/**
	 * Registers the native element only when WPBakery is available.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register(): void {
		if ( ! function_exists( 'vc_map' ) ) {
			return;
		}
		$params = array();
		foreach ( TQH_Embed::tqh_fields() as $key => $field ) {
			$param   = array(
				'param_name'  => $key,
				'heading'     => $field['label'],
				'type'        => 'textfield',
				'value'       => (string) $field['default'],
				'save_always' => true,
			);
			$options = $field['options'] ?? array();
			if ( 'boolean' === $field['type'] ) {
				$options      = array(
					'on'  => __( 'Yes', 'torqueharbor' ),
					'off' => __( 'No', 'torqueharbor' ),
				);
				$param['std'] = $field['default'] ? 'on' : 'off';
			} elseif ( 'integer' === $field['type'] ) {
				$choices = TQH_Embed::tqh_choices( $key );
				if ( 1 < count( $choices ) ) {
					foreach ( $choices as $id => $label ) {
						$options[ $id ] = $label . ' (' . $id . ')';
					}
				}
			}
			if ( $options ) {
				$param['type']  = 'dropdown';
				$param['value'] = array();
				foreach ( $options as $value => $label ) {
					$param['value'][ $label ] = (string) $value;
				}
				$param['std'] = $param['std'] ?? (string) $field['default'];
			}
			$params[] = $param;
		}
		vc_map(
			array(
				'name'        => __( 'TorqueHarbor view', 'torqueharbor' ),
				'base'        => 'tqh_wpb_view',
				'category'    => 'TorqueHarbor',
				'description' => __( 'Live booking, service catalog or customer portal.', 'torqueharbor' ),
				'params'      => $params,
			)
		);
		add_shortcode( 'tqh_wpb_view', array( __CLASS__, 'tqh_render' ) );
	}

	/**
	 * Handles WPBakery's native element protocol through the actual renderer.
	 *
	 * @since 1.0.0
	 * @param array|string $attributes Native saved element attributes.
	 * @return string Live shared workflow markup.
	 */
	public static function tqh_render( $attributes ): string {
		return TQH_Embed::tqh_render( is_array( $attributes ) ? $attributes : array() );
	}
}
