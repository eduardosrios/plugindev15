<?php
/**
 * Current authorized custom field markup for public booking details.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reuses the actual typed field renderer and protected upload controls.
 *
 * @since 1.0.0
 */
final class TQH_Public_Fields {
	/**
	 * Reads current owned context before rendering fields outside the read unit.
	 *
	 * @since 1.0.0
	 * @param array     $payload Fixed scope and actual selected entity identifiers.
	 * @param TQH_Actor $actor Actual selecting identity.
	 * @return array|WP_Error Current escaped field HTML and customer revision.
	 */
	public static function tqh_render( array $payload, TQH_Actor $actor ): array|WP_Error {
		TQH_Bookings::tqh_keys( $payload, array( 'scope', 'customer_id', 'vehicle_id', 'service_id' ) );
		TQH_Data::tqh_require( in_array( $payload['scope'], array( 'profile', 'booking', 'driver' ), true ) );
		$context = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $payload, $actor ): array {
				$customer = TQH_Catalog_Definitions::tqh_active( $unit, 'customer', TQH_Bookings::tqh_id( $payload['customer_id'] ) );
				$vehicle  = TQH_Catalog_Definitions::tqh_active( $unit, 'vehicle', TQH_Bookings::tqh_id( $payload['vehicle_id'] ) );
				$service  = TQH_Catalog_Definitions::tqh_active( $unit, 'service', TQH_Bookings::tqh_id( $payload['service_id'] ) );
				TQH_Data::tqh_require( TQH_Catalog::tqh_owns_customer( $customer, $actor ) && TQH_Catalog::tqh_visible( $unit, $service, $actor, array( $customer['id'] ) ) );
				TQH_Data::tqh_require( 'rental' === $service['data']['mode'] ? 0 === $vehicle['customer_id'] && 'company' === $vehicle['data']['ownership'] && true === $vehicle['data']['rentable'] : $customer['id'] === $vehicle['customer_id'] );
				return array(
					'definitions' => TQH_Fields::tqh_definitions( $unit, $payload['scope'] ),
					'existing'    => 'profile' === $payload['scope'] ? ( $customer['data']['custom_fields'] ?? array() ) : array(),
					'revision'    => $customer['revision'],
				);
			}
		);
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		ob_start();
		TQH_Field_Form::tqh_render(
			$context['definitions'],
			$payload['scope'],
			array( $payload['service_id'] ),
			$context['existing'],
			'tqh_' . $payload['scope'] . '_answers',
			false,
			false,
			static function ( array $field, string $name, mixed $value, bool $disabled ) use ( $payload ): void {
				TQH_Private_Files::tqh_render_control( $field, $name, $value, $disabled, $payload['customer_id'], 'profile' === $payload['scope'] ? 0 : $payload['vehicle_id'], true );
			}
		);
		return array(
			'html'              => (string) ob_get_clean(),
			'customer_revision' => $context['revision'],
		);
	}
}
