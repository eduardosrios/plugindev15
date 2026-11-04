<?php
/**
 * Scoped useful business CSV exports without private or connection fields.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Exports selected columns from one current permission-checked snapshot.
 *
 * @since 1.0.0
 */
final class TQH_Portability_Export {
	/**
	 * Returns fixed supported columns without raw data/ledger exposure.
	 *
	 * @since 1.0.0
	 * @param string $kind Contacts or appointments.
	 * @return array Literal useful columns.
	 */
	public static function tqh_columns( string $kind ): array {
		TQH_Data::tqh_require( in_array( $kind, array( 'contacts', 'appointments' ), true ) );
		return 'contacts' === $kind ? array( 'id', 'name', 'email', 'phone', 'company', 'billing_address', 'consent_marketing' ) : array( 'id', 'status', 'service_id', 'service', 'customer_id', 'customer', 'vehicle_id', 'vehicle', 'location_id', 'staff_id', 'start_at', 'end_at', 'participant_count', 'approval', 'currency', 'charges_minor', 'payments_minor', 'balance_minor' );
	}

	/**
	 * Reads a bounded coherent page and renders explicitly selected columns.
	 *
	 * @since 1.0.0
	 * @param array     $request Kind, columns, delimiter, limit, offset and optional UTC dates.
	 * @param TQH_Actor $actor Current import and actual domain manager.
	 * @return array|WP_Error CSV bytes and actual total/page information.
	 */
	public static function tqh_export( array $request, TQH_Actor $actor ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $request, $actor ): array {
				TQH_Portability_Values::tqh_authority( $actor );
				TQH_Portability_Values::tqh_shape( $request, array( 'kind', 'columns', 'delimiter', 'limit', 'offset', 'start_at', 'end_at' ) );
				$kind = $request['kind'];
				TQH_Data::tqh_require( is_string( $kind ) && is_array( $request['columns'] ) && array_is_list( $request['columns'] ) && array() !== $request['columns'] && count( $request['columns'] ) === count( array_unique( $request['columns'] ) ) && array() === array_diff( $request['columns'], self::tqh_columns( $kind ) ) && $actor->tqh_can( 'contacts' === $kind ? 'tqh_manage_customers' : 'tqh_manage_bookings' ) );
				$limit  = TQH_Portability_Values::tqh_integer( $request['limit'], 1, 5000 );
				$offset = TQH_Portability_Values::tqh_integer( $request['offset'], 0, 1000000 );
				$start  = $request['start_at'];
				$end    = $request['end_at'];
				TQH_Data::tqh_require( is_string( $start ) && is_string( $end ) && ( '' === $start || TQH_Portability_Values::tqh_instant( $start ) === $start ) && ( '' === $end || TQH_Portability_Values::tqh_instant( $end ) === $end ) && ( '' === $start || '' === $end || $start < $end ) );
				$all      = TQH_Portability_Values::tqh_rows( $unit, 'contacts' === $kind ? 'customer' : 'booking', array( 'archived' => 0 ) );
				$eligible = array();
				foreach ( $all as $row ) {
					if ( 'appointments' === $kind && ( ( '' !== $start && $row['start_at'] < $start ) || ( '' !== $end && $row['start_at'] >= $end ) ) ) {
						continue; }
					$eligible[] = $row;
				}
				$rows = array();
				foreach ( array_slice( $eligible, $offset, $limit ) as $row ) {
					if ( 'contacts' === $kind ) {
						$values = array(
							'id'   => $row['id'],
							'name' => $row['label'],
						) + array_intersect_key( $row['data'], array_flip( self::tqh_columns( $kind ) ) );
					} else {
						$customer = $unit->tqh_get_record( 'customer', $row['customer_id'] );
						$vehicle  = $unit->tqh_get_record( 'vehicle', $row['vehicle_id'] );
						$balance  = TQH_Finance::tqh_balance_in_unit( $unit, $row['data']['financial_account_id'] );
						$values   = array_intersect_key( $row, array_flip( self::tqh_columns( $kind ) ) ) + array(
							'service_id'        => $row['data']['service_id'],
							'service'           => $row['label'],
							'customer'          => $customer['label'] ?? '',
							'vehicle'           => $vehicle['label'] ?? '',
							'participant_count' => $row['data']['participant_count'],
							'approval'          => $row['data']['approval'],
							'charges_minor'     => $balance['charges_minor'],
							'payments_minor'    => $balance['payments_minor'],
							'balance_minor'     => $balance['due_minor'] - $balance['credit_minor'],
						);
					}
					$cells = array();
					foreach ( $request['columns'] as $column ) {
						$cells[] = $values[ $column ] ?? ''; }
					$rows[] = $cells;
				}
				return array(
					'csv'    => TQH_Portability_CSV::tqh_write( $request['columns'], $rows, $request['delimiter'] ),
					'total'  => count( $eligible ),
					'limit'  => $limit,
					'offset' => $offset,
					'count'  => count( $rows ),
				);
			}
		);
	}

	/**
	 * Exports genuine invalid/failed row outcomes for the current batch owner.
	 *
	 * @since 1.0.0
	 * @param int       $batch_id Actual protected batch.
	 * @param TQH_Actor $actor Current owner with actual domain authority.
	 * @return string|WP_Error Safe failure CSV without hidden prepared snapshots.
	 */
	public static function tqh_failures( int $batch_id, TQH_Actor $actor ): string|WP_Error {
		$summary = TQH_Portability::tqh_get( $batch_id, $actor );
		if ( $summary instanceof WP_Error ) {
			return $summary; }
		$rows = array();
		foreach ( $summary['rows'] ?? array() as $row ) {
			if ( ! $row['valid'] || 'failed' === ( $row['result']['status'] ?? '' ) ) {
				$rows[] = array( $row['row_number'], $row['valid'] ? 'failed' : 'invalid', '' !== $row['error'] ? $row['error'] : ( $row['result']['message'] ?? '' ) ); }
		}
		return TQH_Portability_CSV::tqh_write( array( 'row_number', 'status', 'message' ), $rows, ',' );
	}
}
