<?php
/**
 * Immutable rental operational terms linked to shared issued contracts.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Supplies a fixed guarded snapshot and an outside-unit plain-data renderer.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Documents {

	/**
	 * Snapshots actual rental policy, locations and recorded condition identities.
	 *
	 * The shared Documents producer has already authorized its actual account and
	 * rental target. This helper accepts no client payload and issues no document.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded contract issuance unit.
	 * @param array            $rental Actual current rental resolved from the account.
	 * @return array Immutable operational terms and reciprocal evidence references.
	 */
	public static function tqh_snapshot_in_unit( TQH_Unit_Of_Work $unit, array $rental ): array {
		TQH_Data::tqh_require( 'rental' === $rental['type'] && 0 === $rental['archived'] && $unit->tqh_get_record( 'rental', $rental['id'] ) === $rental );
		$account = TQH_Rental_Values::tqh_active( $unit, 'financial_account', $rental['data']['financial_account_id'] );
		TQH_Data::tqh_require( 'rental' === $account['data']['target_type'] && $account['parent_id'] === $rental['id'] && $account['customer_id'] === $rental['customer_id'] && $account['vehicle_id'] === $rental['vehicle_id'] && $account['currency'] === $rental['currency'] );
		$locations = array();
		foreach ( array(
			'pickup' => $rental['location_id'],
			'return' => $rental['data']['return_location_id'],
		) as $kind => $id ) {
			$location = $unit->tqh_get_record( 'location', $id );
			TQH_Data::tqh_require( null !== $location );
			$locations[ $kind ] = array(
				'id'       => $id,
				'revision' => $location['revision'],
				'label'    => $location['label'],
				'address'  => $location['data']['address'] ?? '',
				'timezone' => $location['data']['timezone'] ?? 'UTC',
			);
		}
		$inspections = array();
		foreach ( array( 'pickup', 'return' ) as $kind ) {
			$id = $rental['data'][ $kind . '_inspection_id' ];
			if ( 0 < $id ) {
				$event = TQH_Rental_Values::tqh_active( $unit, 'rental_inspection', $id );
				TQH_Data::tqh_require( $event['parent_id'] === $rental['id'] && $event['customer_id'] === $rental['customer_id'] && $event['vehicle_id'] === $rental['vehicle_id'] && $kind === $event['code'] );
				$inspections[ $kind ] = array(
					'id'          => $id,
					'revision'    => $event['revision'],
					'occurred_at' => $event['start_at'],
				);
			}
		}
		return array(
			'id'                    => $rental['id'],
			'revision'              => $rental['revision'],
			'customer_id'           => $rental['customer_id'],
			'vehicle_id'            => $rental['vehicle_id'],
			'fleet_unit_id'         => $rental['parent_id'],
			'model_id'              => $rental['data']['model_id'],
			'quote_id'              => $rental['data']['quote_id'],
			'account_id'            => $account['id'],
			'currency'              => $rental['currency'],
			'start_at'              => $rental['start_at'],
			'end_at'                => $rental['end_at'],
			'actual_pickup_at'      => $rental['data']['actual_pickup_at'],
			'actual_return_at'      => $rental['data']['actual_return_at'],
			'locations'             => $locations,
			'policy_id'             => $rental['data']['policy_id'],
			'policy_revision'       => $rental['data']['policy_revision'],
			'policy'                => TQH_Rental_Policy::tqh_validate( $rental['data']['policy'] ),
			'return_buffer_seconds' => $rental['data']['return_buffer_seconds'],
			'inspections'           => $inspections,
			'previous_contract_id'  => $rental['data']['contract_previous_document_id'] ?? 0,
		);
	}

	/**
	 * Renders only the immutable operational snapshot during local PDF generation.
	 *
	 * @since 1.0.0
	 * @param array $snapshot Fixed immutable rental snapshot in an issued contract.
	 * @return string Authored escaped HTML without external resources or user markup.
	 */
	public static function tqh_html( array $snapshot ): string {
		$escape   = static fn( mixed $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
		$policy   = $snapshot['policy'];
		$exponent = TQH_Pricing::tqh_known_currency_exponent( $policy['late_currency'] );
		$rows     = array(
			__( 'Rental reference', 'torqueharbor' ) => $snapshot['id'],
			__( 'Individual vehicle reference', 'torqueharbor' ) => $snapshot['vehicle_id'],
			__( 'Saved operational policy revision', 'torqueharbor' ) => $snapshot['policy_revision'],
			__( 'Customer cancellation cutoff before pickup (seconds)', 'torqueharbor' ) => $policy['cancel_cutoff_seconds'],
			__( 'Customer change cutoff before pickup (seconds)', 'torqueharbor' ) => $policy['reschedule_cutoff_seconds'],
			__( 'Actual return buffer (seconds)', 'torqueharbor' ) => $snapshot['return_buffer_seconds'],
			__( 'Complete seven-day periods required', 'torqueharbor' ) => $policy['weekly_multiple'] ? __( 'Yes', 'torqueharbor' ) : __( 'No', 'torqueharbor' ),
			__( 'Charge per started late period', 'torqueharbor' ) => TQH_Money::tqh_to_decimal( $policy['late_amount_minor'], $exponent ) . ' ' . $policy['late_currency'],
			__( 'Late charge period (seconds)', 'torqueharbor' ) => $policy['late_period_seconds'],
			__( 'Late and excess-distance tax treatment', 'torqueharbor' ) => 'untaxed' === $policy['late_tax_treatment'] ? __( 'Explicitly untaxed', 'torqueharbor' ) : __( 'Same as the saved rental rate', 'torqueharbor' ),
		);
		$html     = '<h2>' . $escape( __( 'Individual rental operation and condition records', 'torqueharbor' ) ) . '</h2><table>';
		foreach ( $rows as $label => $value ) {
			$html .= '<tr><th>' . $escape( $label ) . '</th><td>' . $escape( $value ) . '</td></tr>';
		}
		foreach ( $snapshot['locations'] as $kind => $location ) {
			$html .= '<tr><th>' . $escape( 'pickup' === $kind ? __( 'Pickup location', 'torqueharbor' ) : __( 'Return location', 'torqueharbor' ) ) . '</th><td>' . $escape( $location['label'] . ' · ' . $location['address'] . ' · ' . $location['timezone'] ) . '</td></tr>';
		}
		$html .= '</table>';
		foreach ( array( 'pickup', 'return' ) as $kind ) {
			$html .= '<h3>' . $escape( 'pickup' === $kind ? __( 'Pickup inspection', 'torqueharbor' ) : __( 'Return inspection', 'torqueharbor' ) ) . '</h3>';
			if ( isset( $snapshot['inspections'][ $kind ] ) ) {
				$event = $snapshot['inspections'][ $kind ];
				$html .= '<p>' . $escape( $event['id'] . ' · ' . $event['occurred_at'] . ' UTC' ) . '</p>';
			} else {
				$html .= '<p>' . $escape( __( 'Not recorded at contract issuance. Later event-bound condition PDFs remain separately retrievable through this rental.', 'torqueharbor' ) ) . '</p>';
			}
			$html .= '<ul>';
			foreach ( $policy[ $kind . '_checklist' ] as $item ) {
				$html .= '<li>' . $escape( $item['label'] ) . '</li>';
			}
			$html .= '</ul>';
		}
		return $html . '<p>' . $escape( __( 'Condition observations do not authorize additional charges. Refundable security and noncash authorizations require separate recorded settlement. Issued contracts and condition reports retain their original snapshots.', 'torqueharbor' ) ) . '</p>';
	}
}
