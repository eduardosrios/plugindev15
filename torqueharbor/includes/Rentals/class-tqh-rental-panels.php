<?php
/**
 * Functional native rental detail, fleet and operational policy panels.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Presents actual persisted facts and fixed typed actions without raw editors.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Panels {

	/**
	 * Renders actual custody, funds, evidence and authorized lifecycle actions.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual application services.
	 * @param array      $record Actual authorized rental.
	 * @param TQH_Actor  $actor Actual rental manager.
	 * @return void
	 */
	public static function tqh_detail( TQH_Plugin $plugin, array $record, TQH_Actor $actor ): void {
		$view = TQH_Rental_Query::tqh_get( $record['id'], $actor );
		TQH_Data::tqh_require( is_array( $view ) );
		$item = $view['rental'];
		echo '<section class="tqh-panel"><h2>' . esc_html( $record['label'] ) . '</h2><dl>';
		foreach ( array(
			__( 'Customer', 'torqueharbor' )            => $view['customer']['name'] ?? '',
			__( 'Vehicle', 'torqueharbor' )             => trim( ( $view['vehicle']['make'] ?? '' ) . ' ' . ( $view['vehicle']['model'] ?? '' ) . ' ' . ( $view['vehicle']['plate'] ?? '' ) ),
			__( 'Planned range (UTC)', 'torqueharbor' ) => $item['start_at'] . ' → ' . $item['end_at'],
			__( 'Operation', 'torqueharbor' )           => TQH_Rental_Admin::tqh_label( $item['status'] ),
			__( 'Approval', 'torqueharbor' )            => TQH_Rental_Admin::tqh_label( $item['approval'] ),
			__( 'Capacity', 'torqueharbor' )            => TQH_Rental_Admin::tqh_label( $item['occupancy'] ),
			__( 'Actual pickup (UTC)', 'torqueharbor' ) => $item['actual_pickup_at'] ?? __( 'Not picked up', 'torqueharbor' ),
			__( 'Actual return (UTC)', 'torqueharbor' ) => $item['actual_return_at'] ?? __( 'Not returned', 'torqueharbor' ),
		) as $label => $value ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}
		echo '</dl><p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=torqueharbor-rentals&tqh_rental_id=' . $record['id'] . '&tqh_account=' . $item['financial_account_id'] ) ) . '">' . esc_html__( 'Review payments and refundable security', 'torqueharbor' ) . '</a> <a class="button" href="' . esc_url( admin_url( 'admin.php?page=torqueharbor-rentals' ) ) . '">' . esc_html__( 'Create another rental', 'torqueharbor' ) . '</a></p>';
		if ( 'scheduled' === $item['status'] ) {
			$actions = array(
				'cancel'  => __( 'Cancel rental', 'torqueharbor' ),
				'no_show' => __( 'Record missed pickup', 'torqueharbor' ),
			);
			if ( 'pending' === $item['approval'] && 'held' === $item['occupancy'] ) {
				foreach ( array(
					'approved' => __( 'Approve rental', 'torqueharbor' ),
					'rejected' => __( 'Reject rental', 'torqueharbor' ),
				) as $decision => $label ) {
					TQH_Rental_Admin::tqh_open( 'approval', $record );
					TQH_Rental_Admin::tqh_hidden( 'tqh_rental[decision]', $decision );
					TQH_Rental_Admin::tqh_input( 'tqh_rental[reason]', __( 'Decision reason', 'torqueharbor' ), TQH_Rental_Admin::tqh_value( 'approval', 'reason' ) );
					TQH_Rental_Admin::tqh_close( $label );
				}
			}
			foreach ( $actions as $op => $label ) {
				if ( 'no_show' === $op && $record['start_at'] > gmdate( 'Y-m-d H:i:s' ) ) {
					continue;
				}
				TQH_Rental_Admin::tqh_open( $op, $record );
				TQH_Rental_Admin::tqh_input( 'tqh_rental[reason]', __( 'Reason', 'torqueharbor' ), TQH_Rental_Admin::tqh_value( $op, 'reason' ) );
				TQH_Rental_Admin::tqh_close( $label );
			}
			if ( 'approved' === $item['approval'] && 'confirmed' === $item['occupancy'] ) {
				TQH_Inspection_Admin::tqh_form( $plugin, $record, 'pickup' );
			}
		}
		if ( 'started' === $item['status'] ) {
			TQH_Inspection_Admin::tqh_form( $plugin, $record, 'return' );
		}
		foreach ( $view['inspections'] as $event => $inspection ) {
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'action'        => 'tqh_rental_condition',
						'inspection_id' => $inspection['id'],
					),
					admin_url( 'admin-post.php' )
				),
				'tqh_rental_condition'
			);
			echo '<h3>' . esc_html( 'pickup' === $event ? __( 'Recorded pickup inspection', 'torqueharbor' ) : __( 'Recorded return inspection', 'torqueharbor' ) ) . '</h3><p>' . esc_html( $inspection['start_at'] . ' UTC' ) . ' <a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Download condition PDF', 'torqueharbor' ) . '</a></p>';
			foreach ( $inspection['data']['photos'] as $photo ) {
				echo '<a href="' . esc_url( TQH_Private_Files::tqh_download_url( $photo['id'] ) ) . '">' . esc_html( $photo['filename'] ) . '</a> ';
			}
		}
		if ( $actor->tqh_can( 'tqh_manage_payments' ) ) {
			TQH_Rental_Admin::tqh_open( 'contract.issue', $record );
			TQH_Rental_Admin::tqh_close( 0 < $item['contract_document_id'] ? __( 'Confirm existing rental contract', 'torqueharbor' ) : __( 'Issue immutable rental contract', 'torqueharbor' ) );
		}
		foreach ( array_unique( array_merge( $view['contract_history'], 0 < $item['contract_document_id'] ? array( $item['contract_document_id'] ) : array() ) ) as $document_id ) {
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'action'      => 'tqh_document_download',
						'document_id' => $document_id,
						'format'      => 'pdf',
					),
					admin_url( 'admin-post.php' )
				),
				'tqh_document_download'
			);
			echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Download issued rental contract', 'torqueharbor' ) . '</a></p>';
		}
		if ( array() !== $item['future_conflicts'] ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The physical return overlaps existing promises. Their original times and allocations remain unchanged; arrange a replacement with the affected customers.', 'torqueharbor' ) . '</p><ul>';
			foreach ( $item['future_conflicts'] as $conflict ) {
				echo '<li>' . esc_html( $conflict['owner_type'] . ' ' . $conflict['owner_id'] . ' · ' . $conflict['start_at'] . ' → ' . $conflict['end_at'] . ' UTC' ) . '</li>';
			}
			echo '</ul></div>';
		}
		if ( 'returned' === $item['status'] ) {
			self::tqh_charges( $plugin, $record, $item, $actor );
		}
		echo '<p>' . esc_html__( 'Cancellation does not refund funds. Return does not settle security, authorize damage charges or create a work order.', 'torqueharbor' ) . '</p></section>';
	}

	/**
	 * Presents tax-correct computed return amounts before explicit financial action.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual shared services.
	 * @param array      $record Actual rental.
	 * @param array      $item Actual operational projection.
	 * @param TQH_Actor  $actor Actual manager.
	 * @return void
	 */
	private static function tqh_charges( TQH_Plugin $plugin, array $record, array $item, TQH_Actor $actor ): void {
		$review = $item['charge_review'];
		echo '<h3>' . esc_html__( 'Return charge review', 'torqueharbor' ) . '</h3>';
		if ( ! is_array( $review ) || 'manual_review' === $review['state'] ) {
			echo '<p role="status">' . esc_html__( 'Return is recorded. Its charge calculation needs manual review; use authorized financial adjustments with the original rate and evidence.', 'torqueharbor' ) . '</p>';
			return;
		}
		$exponent = $item['balance']['exponent'];
		foreach ( array(
			'late'    => __( 'Late-return charge including tax', 'torqueharbor' ),
			'mileage' => __( 'Excess-distance charge including tax', 'torqueharbor' ),
		) as $kind => $label ) {
			echo '<p>' . esc_html( $label . ': ' . TQH_Money::tqh_to_decimal( $review['totals'][ $kind ]['gross_minor'], $exponent ) . ' ' . $review['currency'] ) . '</p>';
		}
		if ( 'applied' === $review['state'] ) {
			echo '<p role="status">' . esc_html__( 'The reviewed charges have been recorded. Review the actual account for payment and security settlement.', 'torqueharbor' ) . '</p>';
			return;
		}
		if ( ! $actor->tqh_can( 'tqh_manage_payments' ) ) {
			echo '<p>' . esc_html__( 'A payment manager must authorize charges and settle security.', 'torqueharbor' ) . '</p>';
			return;
		}
		$account = $plugin->tqh_records()->tqh_get_record( 'financial_account', $item['financial_account_id'] );
		TQH_Data::tqh_require( is_array( $account ) );
		TQH_Rental_Admin::tqh_open( 'charges.apply', $record );
		TQH_Rental_Admin::tqh_hidden( 'tqh_rental[return_inspection_id]', $item['return_inspection_id'] );
		TQH_Rental_Admin::tqh_input( 'tqh_rental[damage_amount]', __( 'Authorized damage amount; zero means no damage charge', 'torqueharbor' ), TQH_Rental_Admin::tqh_value( 'charges.apply', 'damage_amount', '0' ) );
		TQH_Rental_Admin::tqh_input( 'tqh_rental[damage_reason]', __( 'Required damage authorization and reason', 'torqueharbor' ), TQH_Rental_Admin::tqh_value( 'charges.apply', 'damage_reason' ) );
		echo '<label for="tqh-rental-damage-tax">' . esc_html__( 'Damage charge tax treatment', 'torqueharbor' ) . '</label><select id="tqh-rental-damage-tax" name="tqh_rental[damage_tax_source_line_id]">';
		$choices = array( 'none' => __( 'Explicitly untaxed', 'torqueharbor' ) );
		foreach ( $account['data']['pricing']['known_charges']['lines'] as $line ) {
			$choices[ $line['id'] ] = $line['label'];
		}
		foreach ( $choices as $id => $label ) {
			echo '<option value="' . esc_attr( $id ) . '" ' . selected( TQH_Rental_Admin::tqh_value( 'charges.apply', 'damage_tax_source_line_id', 'none' ), $id, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select><p>' . esc_html__( 'Amounts use the selected original inclusive or exclusive tax treatment. Recording these charges does not collect payment or retain refundable security.', 'torqueharbor' ) . '</p>';
		TQH_Rental_Admin::tqh_close( __( 'Apply reviewed return charges', 'torqueharbor' ) );
	}

	/**
	 * Renders real model/location quantities, individual units and safety controls.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual shared services.
	 * @param TQH_Actor  $actor Actual rental manager.
	 * @return void
	 */
	public static function tqh_fleet( TQH_Plugin $plugin, TQH_Actor $actor ): void {
		$data = $plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ): array {
				return array(
					'models'    => TQH_Rental_Values::tqh_records( $unit, 'rental_model', array() ),
					'units'     => TQH_Rental_Values::tqh_records( $unit, 'rental_fleet_unit', array( 'archived' => 0 ) ),
					'locations' => TQH_Rental_Values::tqh_records( $unit, 'location', array( 'archived' => 0 ) ),
					'blocks'    => TQH_Rental_Values::tqh_records(
						$unit,
						'rental_block',
						array(
							'archived' => 0,
							'code'     => 'maintenance',
							'status'   => 'active',
						)
					),
				);
			}
		);
		TQH_Data::tqh_require( is_array( $data ) && $actor->tqh_can( 'tqh_manage_rentals' ) );
		$locations = array_column( $data['locations'], 'label', 'id' );
		$models    = array_column( $data['models'], null, 'id' );
		$counts    = array();
		echo '<section class="tqh-panel tqh-catalog"><h2>' . esc_html__( 'Individual fleet and model groups', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Quantities count real individual fleet records. Ready status is not a promise of availability for any date. Maintenance, actual location, opening hours and allocations are checked for the selected range.', 'torqueharbor' ) . '</p><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Vehicle / model', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Promised / actual location', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Fleet status', 'torqueharbor' ) . '</th></tr></thead><tbody>';
		foreach ( $data['units'] as $fleet_unit ) {
			$model            = $models[ $fleet_unit['parent_id'] ] ?? null;
			$group            = $fleet_unit['parent_id'] . ':' . $fleet_unit['location_id'];
			$counts[ $group ] = ( $counts[ $group ] ?? 0 ) + 1;
			echo '<tr><td><a href="' . esc_url( add_query_arg( 'tqh_unit', $fleet_unit['id'] ) ) . '#tqh-rental-unit">' . esc_html( $fleet_unit['label'] ) . '</a><br>' . esc_html( $model['label'] ?? __( 'Unavailable model', 'torqueharbor' ) ) . '</td><td>' . esc_html( ( $locations[ $fleet_unit['location_id'] ] ?? '' ) . ' / ' . ( $locations[ $fleet_unit['data']['actual_location_id'] ] ?? '' ) ) . '</td><td>' . esc_html( TQH_Rental_Admin::tqh_label( $fleet_unit['status'] ) ) . '</td></tr>';
		}
		echo '</tbody></table><ul>';
		foreach ( $counts as $group => $count ) {
			list( $model_id, $location_id ) = explode( ':', $group );
			/* translators: 1: Actual model, 2: Actual location, 3: Actual individual unit count. */
			echo '<li>' . esc_html( sprintf( __( '%1$s at %2$s: %3$d individual units.', 'torqueharbor' ), $models[ (int) $model_id ]['label'] ?? '', $locations[ (int) $location_id ] ?? '', $count ) ) . '</li>';
		}
		echo '</ul><h3>' . esc_html__( 'Model groups', 'torqueharbor' ) . '</h3><ul>';
		foreach ( $data['models'] as $model ) {
			echo '<li><a href="' . esc_url( add_query_arg( 'tqh_model', $model['id'] ) ) . '#tqh-rental-model">' . esc_html( $model['label'] ) . '</a></li>';
		}
		echo '</ul>';
		foreach ( array(
			'model' => $data['models'],
			'unit'  => $data['units'],
		) as $kind => $rows ) {
			$selected = filter_input( INPUT_GET, 'tqh_' . $kind, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
			$row      = is_int( $selected ) ? ( array_column( $rows, null, 'id' )[ $selected ] ?? null ) : null;
			$values   = null === $row ? array() : ( 'model' === $kind ? array_merge(
				$row['data'],
				array(
					'label'       => $row['label'],
					'category_id' => $row['parent_id'],
					'archived'    => 1 === $row['archived'],
				)
			) : array(
				'vehicle_id'  => $row['vehicle_id'],
				'model_id'    => $row['parent_id'],
				'location_id' => $row['location_id'],
				'resource_id' => $row['data']['resource_id'],
				'state'       => $row['status'],
				'reason'      => '',
			) );
			echo '<details id="tqh-rental-' . esc_attr( $kind ) . '"' . ( null !== $row ? ' open' : '' ) . '><summary>' . esc_html( 'model' === $kind ? __( 'Create or edit a model group', 'torqueharbor' ) : __( 'Create or edit an individual fleet link', 'torqueharbor' ) ) . '</summary>';
			TQH_Rental_Admin::tqh_open( $kind );
			TQH_Rental_Admin::tqh_hidden( 'tqh_rental[entity_id]', TQH_Rental_Admin::tqh_value( $kind, 'entity_id', (string) ( $row['id'] ?? 0 ) ) );
			TQH_Rental_Admin::tqh_hidden( 'tqh_rental[entity_revision]', TQH_Rental_Admin::tqh_value( $kind, 'entity_revision', (string) ( $row['revision'] ?? 0 ) ) );
			TQH_Catalog_Form::tqh_render( $plugin, 'model' === $kind ? TQH_Rental_Form::tqh_model_fields() : TQH_Rental_Form::tqh_unit_fields(), TQH_Rental_Admin::tqh_values( $kind, 'values', $values ), 'tqh_rental[values]' );
			TQH_Rental_Admin::tqh_close( __( 'Save fleet definition', 'torqueharbor' ) );
			echo '</details>';
			if ( 'unit' === $kind && null !== $row ) {
				foreach ( $data['blocks'] as $block ) {
					if ( $block['data']['unit_id'] !== $row['id'] ) {
						continue;
					}
					echo '<h3>' . esc_html__( 'Clear this physical return maintenance hold', 'torqueharbor' ) . '</h3><p>' . esc_html( $block['data']['reason'] ) . '</p>';
					TQH_Rental_Admin::tqh_open( 'maintenance.clear' );
					foreach ( array(
						'unit_id'        => $row['id'],
						'revision'       => $row['revision'],
						'block_id'       => $block['id'],
						'block_revision' => $block['revision'],
					) as $key => $value ) {
						TQH_Rental_Admin::tqh_hidden( 'tqh_rental[' . $key . ']', TQH_Rental_Admin::tqh_value( 'maintenance.clear', $key, (string) $value ) );
					}
					TQH_Rental_Admin::tqh_input( 'tqh_rental[reason]', __( 'Completed maintenance and clearance reason', 'torqueharbor' ), TQH_Rental_Admin::tqh_value( 'maintenance.clear', 'reason' ) );
					TQH_Rental_Admin::tqh_close( __( 'Clear this physical hold', 'torqueharbor' ) );
				}
				TQH_Rental_Admin::tqh_open( 'relocate' );
				TQH_Rental_Admin::tqh_hidden( 'tqh_rental[unit_id]', $row['id'] );
				TQH_Rental_Admin::tqh_hidden( 'tqh_rental[revision]', TQH_Rental_Admin::tqh_value( 'relocate', 'revision', (string) $row['revision'] ) );
				$field = TQH_Rental_Form::tqh_unit_fields()['location_id'];
				TQH_Catalog_Form::tqh_render( $plugin, array( 'location_id' => $field ), array( 'location_id' => TQH_Rental_Admin::tqh_value( 'relocate', 'location_id', (string) $row['data']['actual_location_id'] ) ), 'tqh_rental' );
				TQH_Rental_Admin::tqh_input( 'tqh_rental[reason]', __( 'Location reconciliation reason', 'torqueharbor' ), TQH_Rental_Admin::tqh_value( 'relocate', 'reason' ) );
				echo '<p>' . esc_html__( 'The shared individual resource must already use this location. Reconciliation refuses incompatible current or future reservations.', 'torqueharbor' ) . '</p>';
				TQH_Rental_Admin::tqh_close( __( 'Reconcile actual fleet location', 'torqueharbor' ) );
			}
		}
		echo '</section>';
	}

	/**
	 * Displays every selected operational setting with independent currency binding.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual shared services.
	 * @return void
	 */
	public static function tqh_policy( TQH_Plugin $plugin ): void {
		$record = $plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => TQH_Rental_Policy::tqh_current( $unit ) );
		TQH_Data::tqh_require( is_array( $record ) );
		$policy = $record['data'];
		$values = TQH_Rental_Admin::tqh_values( 'policy', 'policy', $policy );
		$fields = TQH_Rental_Policy::tqh_fields();
		unset( $fields['prepayment_value'], $fields['late_amount_minor'] );
		echo '<section class="tqh-panel tqh-catalog"><h2>' . esc_html__( 'Rental policy and event checklists', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'New rentals use this policy revision; existing rentals retain their saved terms. A required checklist answer can be Yes or No. A negative condition never invents a physical return or a charge.', 'torqueharbor' ) . '</p>';
		TQH_Rental_Admin::tqh_open( 'policy' );
		TQH_Rental_Admin::tqh_hidden( 'tqh_rental[entity_id]', TQH_Rental_Admin::tqh_value( 'policy', 'entity_id', (string) $record['id'] ) );
		TQH_Rental_Admin::tqh_hidden( 'tqh_rental[entity_revision]', TQH_Rental_Admin::tqh_value( 'policy', 'entity_revision', (string) $record['revision'] ) );
		TQH_Catalog_Form::tqh_render( $plugin, $fields, $values, 'tqh_rental[policy]' );
		$exponent      = TQH_Pricing::tqh_known_currency_exponent( $policy['prepayment_currency'] );
		$late_exponent = TQH_Pricing::tqh_known_currency_exponent( $policy['late_currency'] );
		foreach ( array(
			'fixed_amount'   => array( __( 'Fixed prepayment in its selected currency', 'torqueharbor' ), 'fixed' === $policy['prepayment_kind'] ? TQH_Money::tqh_to_decimal( $policy['prepayment_value'], $exponent ) : '0' ),
			'percent_amount' => array( __( 'Prepayment percentage (0–100)', 'torqueharbor' ), 'percent' === $policy['prepayment_kind'] ? TQH_Money::tqh_to_decimal( $policy['prepayment_value'], 2 ) : '0' ),
			'late_amount'    => array( __( 'Charge per started late period in its selected currency; zero disables', 'torqueharbor' ), TQH_Money::tqh_to_decimal( $policy['late_amount_minor'], $late_exponent ) ),
		) as $key => $definition ) {
			TQH_Rental_Admin::tqh_input( 'tqh_rental[policy][' . $key . ']', $definition[0], is_string( $values[ $key ] ?? null ) ? $values[ $key ] : $definition[1] );
		}
		echo '<p>' . esc_html__( 'Fixed money amounts must match the rental quote currency; no conversion is inferred. Late and excess-distance charges use the saved rental-rate tax treatment or explicit untaxed treatment. Customer change and cancellation cutoffs are measured before planned pickup; zero permits changes until pickup.', 'torqueharbor' ) . '</p>';
		TQH_Rental_Admin::tqh_close( __( 'Save rental policy', 'torqueharbor' ) );
		echo '</section>';
	}
}
