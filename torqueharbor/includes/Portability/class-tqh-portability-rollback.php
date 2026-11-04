<?php
/**
 * Narrow rollback of untouched rows created by the selected import only.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Preserves pre-existing entities and immutable financial/audit history.
 *
 * @since 1.0.0
 */
final class TQH_Portability_Rollback {
	/**
	 * Cancels/releases and archives one exact safe import-created target.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded rollback unit.
	 * @param array            $payload Exact batch_id and logical row_number.
	 * @param TQH_Actor        $actor Current import/domain manager.
	 * @return array Actual rolled-back result identity/status.
	 */
	public static function tqh_apply( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Portability_Values::tqh_shape( $payload, array( 'batch_id', 'row_number' ) );
		$batch = TQH_Portability::tqh_batch( $unit, TQH_Portability_Values::tqh_integer( $payload['batch_id'], 1 ), $actor, '', true );
		TQH_Data::tqh_require( in_array( $batch['code'], array( 'contacts', 'appointments' ), true ) );
		$number = TQH_Portability_Values::tqh_integer( $payload['row_number'], 2, count( $batch['data']['rows'] ) + 1 );
		$result = TQH_Portability::tqh_result( $unit, $batch['id'], $number );
		TQH_Data::tqh_require( null !== $result && in_array( $result['status'], array( 'created', 'rolled_back' ), true ) && true === ( $result['data']['created'] ?? false ) );
		if ( 'rolled_back' === $result['status'] ) {
			return array(
				'id'     => $result['id'],
				'status' => 'rolled_back',
			); }
		$type = $result['data']['target_type'];
		TQH_Data::tqh_require( in_array( $type, array( 'customer', 'booking' ), true ) );
		$target = TQH_Portability_Values::tqh_record( $unit, $type, $result['data']['target_id'] );
		TQH_Data::tqh_require( $target['revision'] === $result['data']['target_revision'] && hash_equals( $result['data']['target_digest'], hash( 'sha256', TQH_Data::tqh_json( $target ) ) ) && ( $target['data']['portability']['batch_id'] ?? 0 ) === $batch['id'] && ( $target['data']['portability']['row_number'] ?? 0 ) === $number );
		if ( 'customer' === $type ) {
			TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_customers' ) && array() === $unit->tqh_find_customer_records( $target['id'], 1 ) );
			TQH_Customers::tqh_archive(
				$unit,
				array(
					'id'       => $target['id'],
					'revision' => $target['revision'],
					'archived' => true,
				),
				$actor
			);
		} else {
			TQH_Data::tqh_require(
				$actor->tqh_can( 'tqh_manage_bookings' ) && 'scheduled' === $target['status'] && array() === $unit->tqh_find_records(
					'work_order',
					array(
						'parent_id' => $target['id'],
						'code'      => 'booking',
					),
					1
				)
			);
			$account = TQH_Portability_Values::tqh_record( $unit, 'financial_account', $target['data']['financial_account_id'] );
			TQH_Data::tqh_require( $account['parent_id'] === $target['id'] && 'booking' === $account['data']['target_type'] && array() === $unit->tqh_find_documents( $account['id'], 1 ) && array() === $unit->tqh_find_records( 'payment_operation', array( 'parent_id' => $account['id'] ), 1 ) );
			foreach ( TQH_Finance::tqh_entries( $unit, $account['id'] ) as $entry ) {
				TQH_Data::tqh_require( 'charge' === $entry['kind'] && 'debit' === $entry['direction'] ); }
			TQH_Booking_Lifecycle::tqh_cancel(
				$unit,
				array(
					'type'     => 'booking',
					'id'       => $target['id'],
					'revision' => $target['revision'],
					'reason'   => TQH_Guarded_Messages::tqh_get( 'Rollback of this untouched import-created appointment. Financial audit history is retained.', 'torqueharbor' ),
				),
				$actor
			);
			$current = $unit->tqh_get_record( 'booking', $target['id'] );
			$unit->tqh_save_record(
				'booking',
				array(
					'id'       => $current['id'],
					'archived' => 1,
				),
				$current['revision']
			);
		}
		$data                   = $result['data'];
		$data['rolled_back_at'] = gmdate( 'Y-m-d H:i:s' );
		$data['rolled_back_by'] = $actor->tqh_identity();
		$saved                  = $unit->tqh_save_record(
			'portability_row',
			array(
				'id'     => $result['id'],
				'status' => 'rolled_back',
				'data'   => $data,
			),
			$result['revision']
		);
		return array(
			'id'     => $saved['id'],
			'status' => 'rolled_back',
		);
	}
}
