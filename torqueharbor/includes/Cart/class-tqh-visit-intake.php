<?php
/**
 * Actual per-visit field controls shared by native grouped-visit forms.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;
/**
 * Prepares human intake outside units; domain handlers still validate current fields.
 *
 * @since 1.0.0
 */
final class TQH_Visit_Intake {
	/**
	 * Reads current booking field definitions in an actual snapshot.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual services.
	 * @return array Current definitions.
	 */
	private static function tqh_definitions( TQH_Plugin $plugin ): array {
		$definitions = $plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => TQH_Fields::tqh_definitions( $unit, 'booking' ) );
		if ( $definitions instanceof WP_Error ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_visit_fields', $definitions->get_error_message() );
		}
		return $definitions;
	}
	/**
	 * Converts only actual file-control IDs; other field input retains its type.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual services.
	 * @param array      $raw Actual per-component posted answer trees.
	 * @return array Typed answers for current guarded validation.
	 */
	public static function tqh_answers( TQH_Plugin $plugin, array $raw ): array {
		$definitions = self::tqh_definitions( $plugin );
		foreach ( $raw as &$answers ) {
			TQH_Data::tqh_require( is_array( $answers ) );
			foreach ( $definitions as $field ) {
				if ( 'file' === $field['type'] && isset( $answers[ $field['key'] ] ) ) {
					$answers[ $field['key'] ] = '' === $answers[ $field['key'] ] ? null : TQH_Catalog_Form::tqh_integer( $answers[ $field['key'] ] );
				}
			}
		}
		unset( $answers );
		return $raw;
	}
	/**
	 * Renders actual service-specific fields and protected-file controls.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual services.
	 * @param array      $selection Exact actual quote selection.
	 * @param int        $index Ordered component index.
	 * @param array      $answers Preserved current form input.
	 * @return void
	 */
	public static function tqh_render( TQH_Plugin $plugin, array $selection, int $index, array $answers ): void {
		TQH_Field_Form::tqh_render(
			self::tqh_definitions( $plugin ),
			'booking',
			array( $selection['service_id'] ),
			$answers,
			'tqh_visit_answers[' . $index . ']',
			true,
			false,
			static function ( array $field, string $name, mixed $value, bool $disabled ) use ( $selection ): void {
				TQH_Private_Files::tqh_render_control( $field, $name, $value, $disabled, $selection['customer_id'], $selection['vehicle_id'] );
			}
		);
	}
}
