<?php
/**
 * Real event checklist, reading, condition-mark and protected-photo controls.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps pickup and return observations separate from planned reservation times.
 *
 * @since 1.0.0
 */
final class TQH_Inspection_Admin {

	/**
	 * Renders one current authorized physical observation form.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual application services.
	 * @param array      $rental Actual authorized current rental.
	 * @param string     $event Fixed pickup or return action.
	 * @return void
	 */
	public static function tqh_form( TQH_Plugin $plugin, array $rental, string $event ): void {
		$raw = TQH_Rental_Admin::tqh_values( $event, 'inspection' );
		echo '<details class="tqh-catalog"><summary>' . esc_html( 'pickup' === $event ? __( 'Record actual pickup', 'torqueharbor' ) : __( 'Record actual return', 'torqueharbor' ) ) . '</summary>';
		TQH_Rental_Admin::tqh_open( $event, $rental );
		foreach ( array(
			'occurred_at' => array( __( 'Actual observation time (UTC, YYYY-MM-DD HH:MM:SS)', 'torqueharbor' ), gmdate( 'Y-m-d H:i:s' ) ),
			'odometer'    => array( __( 'Odometer in vehicle km or mi; up to three decimal places', 'torqueharbor' ), '' ),
			'fuel'        => array( __( 'Fuel percentage (0–100; one decimal place)', 'torqueharbor' ), '' ),
		) as $key => $control ) {
			TQH_Rental_Admin::tqh_input( 'tqh_rental[inspection][' . $key . ']', $control[0], is_string( $raw[ $key ] ?? null ) ? $raw[ $key ] : $control[1] );
		}
		echo '<fieldset><legend>' . esc_html__( 'Event checklist', 'torqueharbor' ) . '</legend>';
		foreach ( $rental['data']['policy'][ $event . '_checklist' ] as $definition ) {
			$id    = wp_unique_id( 'tqh-inspection-answer-' );
			$value = $raw['checklist'][ $definition['key'] ] ?? '';
			echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $definition['label'] ) . '</label><br><select id="' . esc_attr( $id ) . '" name="tqh_rental[inspection][checklist][' . esc_attr( $definition['key'] ) . ']"' . ( $definition['required'] ? ' required' : '' ) . '>';
			foreach ( array(
				''  => __( 'Choose the actual observation', 'torqueharbor' ),
				'1' => __( 'Yes', 'torqueharbor' ),
				'0' => __( 'No', 'torqueharbor' ),
			) as $key => $label ) {
				echo '<option value="' . esc_attr( (string) $key ) . '" ' . selected( $value, (string) $key, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></p>';
		}
		echo '</fieldset>';
		$damage = array(
			'area'        => TQH_Catalog_Values::tqh_enum( __( 'Vehicle area', 'torqueharbor' ), array( 'front', 'rear', 'left', 'right', 'roof', 'interior', 'wheels' ), 'front' ),
			'x_milli'     => TQH_Catalog_Values::tqh_int( __( 'Horizontal schematic position (0–1000)', 'torqueharbor' ), 500, 1000 ),
			'y_milli'     => TQH_Catalog_Values::tqh_int( __( 'Vertical schematic position (0–1000)', 'torqueharbor' ), 500, 1000 ),
			'description' => TQH_Catalog_Values::tqh_text( __( 'Actual observed condition', 'torqueharbor' ), 1000, true, true ),
		);
		TQH_Catalog_Form::tqh_render( $plugin, array( 'damage' => TQH_Catalog_Values::tqh_rows( __( 'Condition diagram marks', 'torqueharbor' ), $damage, 100 ) ), $raw, 'tqh_rental[inspection]' );
		echo '<p>' . esc_html__( 'Add a mark for each observed condition. Coordinates run from top-left 0 to bottom-right 1000 on the selected schematic panel; 500 is the center. The condition PDF numbers each mark and preserves its exact notes. Leave marks empty when none are observed.', 'torqueharbor' ) . '</p>';
		$photos = $plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $rental ): array {
				$items = array();
				foreach ( TQH_Rental_Values::tqh_records(
					$unit,
					'private_file',
					array(
						'customer_id' => $rental['customer_id'],
						'vehicle_id'  => $rental['vehicle_id'],
						'archived'    => 0,
						'status'      => 'active',
					)
				) as $file ) {
					if ( ( $file['data']['rental_id'] ?? 0 ) === $rental['id'] && in_array( $file['code'], array( 'vehicle_photo', 'diagnostic' ), true ) && in_array( $file['data']['mime'] ?? '', array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
						$items[] = array(
							'id'    => $file['id'],
							'label' => $file['label'],
						);
					}
				}
				return $items;
			}
		);
		TQH_Data::tqh_require( is_array( $photos ) );
		$selected = is_array( $raw['photo_ids'] ?? null ) ? $raw['photo_ids'] : array();
		echo '<fieldset class="tqh-rental-photos" data-tqh-rental="' . esc_attr( (string) $rental['id'] ) . '" data-tqh-customer="' . esc_attr( (string) $rental['customer_id'] ) . '" data-tqh-vehicle="' . esc_attr( (string) $rental['vehicle_id'] ) . '"><legend>' . esc_html__( 'Protected inspection photographs', 'torqueharbor' ) . '</legend><div class="tqh-rental-photo-choices">';
		foreach ( $photos as $photo ) {
			echo '<p><label><input type="checkbox" name="tqh_rental[inspection][photo_ids][]" value="' . esc_attr( (string) $photo['id'] ) . '" ' . checked( in_array( (string) $photo['id'], $selected, true ), true, false ) . '> ' . esc_html( $photo['label'] ) . '</label> <a href="' . esc_url( TQH_Private_Files::tqh_download_url( $photo['id'] ) ) . '">' . esc_html__( 'View protected photograph', 'torqueharbor' ) . '</a></p>';
		}
		$id = wp_unique_id( 'tqh-rental-photo-' );
		echo '</div><p><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Add a JPEG, PNG or WebP photograph (maximum 4 MiB)', 'torqueharbor' ) . '</label><br><input id="' . esc_attr( $id ) . '" class="tqh-rental-photo-file" type="file" accept="image/jpeg,image/png,image/webp"> <button class="button tqh-rental-photo-send" type="button">' . esc_html__( 'Upload protected photograph', 'torqueharbor' ) . '</button></p><p class="tqh-rental-photo-status" role="status"></p></fieldset>';
		if ( 'return' === $event ) {
			$required = TQH_Rental_Admin::tqh_value( $event, 'maintenance_required', '0' );
			echo '<p><label><input type="hidden" name="tqh_rental[maintenance_required]" value="0"><input type="checkbox" name="tqh_rental[maintenance_required]" value="1" ' . checked( $required, '1', false ) . '> ' . esc_html__( 'Keep this vehicle blocked until explicit maintenance clearance', 'torqueharbor' ) . '</label></p>';
			TQH_Rental_Admin::tqh_input( 'tqh_rental[maintenance_reason]', __( 'Required reason for a maintenance hold', 'torqueharbor' ), TQH_Rental_Admin::tqh_value( $event, 'maintenance_reason' ) );
			echo '<p>' . esc_html__( 'Record the actual return even when it is late. Future reservation conflicts and pending charges remain visible. This action does not charge damage, refund money or release a provider authorization.', 'torqueharbor' ) . '</p>';
		}
		TQH_Rental_Admin::tqh_close( 'pickup' === $event ? __( 'Record pickup and begin custody', 'torqueharbor' ) : __( 'Record physical return', 'torqueharbor' ) );
		echo '</details>';
	}
}
