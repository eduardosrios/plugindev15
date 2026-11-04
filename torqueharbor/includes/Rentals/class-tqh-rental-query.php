<?php
/**
 * Consistent ownership-filtered rental reads and operational calendar data.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Applies ownership before counting or paging actual rental records.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Query {

	/**
	 * Reads a complete authorized detail without disclosing internal actor data.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual rental identity.
	 * @param TQH_Actor $actor Actual established identity.
	 * @return array|WP_Error Customer-safe detail or scoped refusal.
	 */
	public static function tqh_get( int $id, TQH_Actor $actor ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id, $actor ): array {
				$rental      = TQH_Rentals::tqh_access( $unit, $id, $actor );
				$inspections = array();
				foreach ( array( 'pickup', 'return' ) as $event ) {
					$inspection_id = $rental['data'][ $event . '_inspection_id' ];
					if ( 0 < $inspection_id ) {
						$inspection = TQH_Rental_Values::tqh_active( $unit, 'rental_inspection', $inspection_id );
						TQH_Data::tqh_require( $inspection['parent_id'] === $id && $inspection['customer_id'] === $rental['customer_id'] && $inspection['vehicle_id'] === $rental['vehicle_id'] && $event === $inspection['code'] );
						unset( $inspection['data']['actor_digest'] );
						$inspections[ $event ] = $inspection;
					}
				}
				$item = TQH_Rentals::tqh_projection( $unit, $rental );
				if ( ! $actor->tqh_can( 'tqh_manage_rentals' ) ) {
					unset( $item['future_conflicts'], $item['charge_review']['actor_digest'], $item['charge_review']['ledger_entry_ids'] );
				}
				return array(
					'rental'           => $item,
					'customer'         => $rental['data']['customer_snapshot'],
					'vehicle'          => $rental['data']['vehicle_snapshot'],
					'policy'           => $rental['data']['policy'],
					'inspections'      => $inspections,
					'contract_history' => $rental['data']['contract_history'] ?? array(),
				);
			}
		);
	}

	/**
	 * Reads matching range overlaps, filtering actual ownership before totals.
	 *
	 * @since 1.0.0
	 * @param array     $criteria Exact start_at/end_at and optional status/model/location.
	 * @param TQH_Actor $actor Actual established identity.
	 * @param int       $limit Optional. Page size 1..100. Default 25.
	 * @param int       $offset Optional. Result offset. Default 0.
	 * @return array|WP_Error Exact items/total from one consistent snapshot.
	 */
	public static function tqh_page( array $criteria, TQH_Actor $actor, int $limit = 25, int $offset = 0 ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $criteria, $actor, $limit, $offset ): array {
				TQH_Rental_Values::tqh_shape( $criteria, array( 'start_at', 'end_at' ), array( 'status', 'model_id', 'location_id' ) );
				$start = TQH_Rental_Values::tqh_instant( $criteria['start_at'] );
				$end   = TQH_Rental_Values::tqh_instant( $criteria['end_at'] );
				TQH_Data::tqh_require( $start < $end && 1 <= $limit && 100 >= $limit && 0 <= $offset );
				$status = $criteria['status'] ?? 'all';
				TQH_Data::tqh_require( in_array( $status, array( 'all', 'scheduled', 'started', 'returned', 'canceled', 'expired', 'no_show' ), true ) );
				$model_id    = TQH_Rental_Values::tqh_integer( $criteria['model_id'] ?? 0 );
				$location_id = TQH_Rental_Values::tqh_integer( $criteria['location_id'] ?? 0 );
				$items       = array();
				foreach ( TQH_Rental_Values::tqh_records(
					$unit,
					'rental',
					array(
						'archived'     => 0,
						'start_before' => $end,
						'order_by'     => 'start_at',
						'order'        => 'ASC',
					)
				) as $rental ) {
					$customer     = $unit->tqh_get_record( 'customer', $rental['customer_id'] );
					$physical_end = $rental['data']['actual_return_at'] ?? ( 'started' === $rental['status'] ? gmdate( 'Y-m-d H:i:s' ) : $rental['end_at'] );
					if ( max( $rental['end_at'], $physical_end ) <= $start || ( 0 < $model_id && $model_id !== $rental['data']['model_id'] ) || ( 0 < $location_id && $location_id !== $rental['location_id'] && $location_id !== $rental['data']['return_location_id'] ) || ( ! $actor->tqh_can( 'tqh_manage_rentals' ) && ( null === $customer || ! TQH_Catalog::tqh_owns_customer( $customer, $actor ) ) ) ) {
						continue;
					}
					$item = TQH_Rentals::tqh_projection( $unit, $rental );
					if ( ! $actor->tqh_can( 'tqh_manage_rentals' ) ) {
						unset( $item['future_conflicts'], $item['charge_review']['actor_digest'], $item['charge_review']['ledger_entry_ids'] );
					}
					if ( 'all' !== $status && $status !== $item['status'] ) {
						continue;
					}
					$item['customer_label'] = $customer['label'] ?? '';
					$vehicle                = $rental['data']['vehicle_snapshot'];
					$item['vehicle_label']  = trim( ( $vehicle['make'] ?? '' ) . ' ' . ( $vehicle['model'] ?? '' ) . ' ' . ( $vehicle['plate'] ?? '' ) );
					$items[]                = $item;
				}
				return array(
					'items'    => array_slice( $items, $offset, $limit ),
					'total'    => count( $items ),
					'limit'    => $limit,
					'offset'   => $offset,
					'criteria' => $criteria,
					'blocks'   => $actor->tqh_can( 'tqh_manage_rentals' ) ? self::tqh_calendar_blocks( $unit, $start, $end, $model_id, $location_id ) : array(),
				);
			}
		);
	}

	/**
	 * Reads recorded physical restrictions without inventing free capacity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Same manager-authorized calendar snapshot.
	 * @param string           $start Inclusive UTC range start.
	 * @param string           $end Exclusive UTC range end.
	 * @param int              $model_id Optional actual model restriction.
	 * @param int              $location_id Optional actual current location restriction.
	 * @return array Complete recorded overlapping blocks and current fleet restrictions.
	 */
	private static function tqh_calendar_blocks( TQH_Unit_Of_Work $unit, string $start, string $end, int $model_id, int $location_id ): array {
		$blocks = array();
		foreach ( TQH_Rental_Values::tqh_records( $unit, 'rental_fleet_unit', array( 'archived' => 0 ) ) as $fleet ) {
			if ( ( 0 < $model_id && $fleet['parent_id'] !== $model_id ) || ( 0 < $location_id && $fleet['location_id'] !== $location_id && ( $fleet['data']['actual_location_id'] ?? 0 ) !== $location_id ) ) {
				continue;
			}
			if ( 'ready' !== $fleet['status'] || ( $fleet['data']['actual_location_id'] ?? 0 ) !== $fleet['location_id'] ) {
				$blocks[] = array(
					'vehicle_id'    => $fleet['vehicle_id'],
					'vehicle_label' => $fleet['label'],
					'kind'          => 'current_fleet_state',
					'start_at'      => null,
					'end_at'        => null,
					'reason'        => $fleet['data']['state_reason'] ?? $fleet['status'],
				);
			}
			$rows = TQH_Rental_Values::tqh_records(
				$unit,
				'rental_block',
				array(
					'vehicle_id' => $fleet['vehicle_id'],
					'archived'   => 0,
					'status'     => 'active',
				)
			);
			if ( isset( $fleet['data']['resource_id'] ) ) {
				$rows = array_merge(
					$rows,
					TQH_Rental_Values::tqh_records(
						$unit,
						'resource_downtime',
						array(
							'parent_id' => $fleet['data']['resource_id'],
							'archived'  => 0,
							'status'    => 'active',
						)
					)
				);
			}
			foreach ( $rows as $row ) {
				if ( null === $row['start_at'] || $row['start_at'] >= $end || ( null !== $row['end_at'] && $row['end_at'] <= $start ) ) {
					continue;
				}
				$blocks[] = array(
					'id'            => $row['id'],
					'revision'      => $row['revision'],
					'vehicle_id'    => $fleet['vehicle_id'],
					'vehicle_label' => $fleet['label'],
					'kind'          => 'resource_downtime' === $row['type'] ? 'resource_downtime' : $row['code'],
					'start_at'      => $row['start_at'],
					'end_at'        => $row['end_at'],
					'reason'        => $row['data']['reason'] ?? $row['label'],
				);
			}
		}
		return $blocks;
	}

	/**
	 * Supplies the fixed portal section with current authority before pagination.
	 *
	 * @since 1.0.0
	 * @param array     $filters Optional fixed customer_id/id/status fields.
	 * @param TQH_Actor $actor Actual server-created account identity.
	 * @param int       $limit Actual page size 1..100.
	 * @param int       $offset Actual nonnegative result offset.
	 * @return array|WP_Error Safe whitelist and coherent matching count, or refusal.
	 */
	public static function tqh_portal( array $filters, TQH_Actor $actor, int $limit, int $offset ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $filters, $actor, $limit, $offset ): array {
				TQH_Rental_Values::tqh_shape( $filters, array(), array( 'customer_id', 'id', 'status' ) );
				TQH_Data::tqh_require( 1 <= $limit && 100 >= $limit && 0 <= $offset );
				$customer_id = isset( $filters['customer_id'] ) ? TQH_Rental_Values::tqh_integer( $filters['customer_id'], 1 ) : 0;
				$id          = isset( $filters['id'] ) ? TQH_Rental_Values::tqh_integer( $filters['id'], 1 ) : 0;
				$status      = $filters['status'] ?? 'all';
				TQH_Data::tqh_require( in_array( $status, array( 'all', 'scheduled', 'started', 'returned', 'canceled', 'expired', 'no_show' ), true ) );
				if ( 0 < $customer_id ) {
					$customer = TQH_Rental_Values::tqh_active( $unit, 'customer', $customer_id );
					if ( ! $actor->tqh_can( 'tqh_manage_rentals' ) && ! TQH_Catalog::tqh_owns_customer( $customer, $actor ) ) {
						TQH_Domain_Exception::tqh_raise( 'tqh_rental_access', TQH_Guarded_Messages::tqh_get( 'This rental is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
					}
				}
				$rows  = 0 < $id ? array( TQH_Rentals::tqh_access( $unit, $id, $actor ) ) : TQH_Rental_Values::tqh_records(
					$unit,
					'rental',
					array(
						'archived' => 0,
						'order_by' => 'created_at',
						'order'    => 'DESC',
					)
				);
				$items = array();
				foreach ( $rows as $rental ) {
					$customer = $unit->tqh_get_record( 'customer', $rental['customer_id'] );
					if ( ( 0 < $customer_id && $customer_id !== $rental['customer_id'] ) || ( ! $actor->tqh_can( 'tqh_manage_rentals' ) && ( null === $customer || ! TQH_Catalog::tqh_owns_customer( $customer, $actor ) ) ) ) {
						if ( 0 < $id ) {
							TQH_Domain_Exception::tqh_raise( 'tqh_rental_access', TQH_Guarded_Messages::tqh_get( 'This rental is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
						}
						continue;
					}
					$projection = TQH_Rentals::tqh_projection( $unit, $rental );
					if ( 'all' !== $status && $status !== $projection['status'] ) {
						continue;
					}
					$item                  = array_intersect_key( $projection, array_flip( array( 'id', 'revision', 'type', 'mode', 'label', 'status', 'approval', 'occupancy', 'hold_expires_at', 'customer_id', 'vehicle_id', 'location_id', 'return_location_id', 'start_at', 'end_at', 'actual_pickup_at', 'actual_return_at', 'overdue', 'pickup_inspection_id', 'return_inspection_id', 'contract_document_id', 'financial_account_id', 'balance' ) ) );
					$item['vehicle_label'] = trim( ( $rental['data']['vehicle_snapshot']['make'] ?? '' ) . ' ' . ( $rental['data']['vehicle_snapshot']['model'] ?? '' ) . ' ' . ( $rental['data']['vehicle_snapshot']['plate'] ?? '' ) );
					$quote                 = TQH_Rental_Values::tqh_active( $unit, 'quote', $rental['data']['quote_id'] );
					TQH_Data::tqh_require( $quote['customer_id'] === $rental['customer_id'] && $quote['vehicle_id'] === $rental['vehicle_id'] && 'rental' === ( $quote['data']['consumption']['type'] ?? '' ) && ( $quote['data']['consumption']['id'] ?? 0 ) === $rental['id'] );
					$item['quote_id']       = $quote['id'];
					$item['quote_revision'] = $quote['revision'];
					$item['service_id']     = $rental['data']['service_id'];
					if ( 0 < $id ) {
						$item += self::tqh_portal_detail( $unit, $rental, $quote );
					}
					$items[] = $item;
				}
				return array(
					'available' => true,
					'section'   => 'rentals',
					'items'     => array_slice( $items, $offset, $limit ),
					'total'     => count( $items ),
					'limit'     => $limit,
					'offset'    => $offset,
					'context'   => array(
						'customer_id' => $customer_id,
						'id'          => $id,
						'status'      => $status,
					),
				);
			}
		);
	}

	/**
	 * Whitelists owned detail without actor, storage or unrelated identities.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Same ownership-checked snapshot.
	 * @param array            $rental Actual accessible rental.
	 * @param array            $quote Actual reciprocally consumed rental quote.
	 * @return array Safe original selection/agreement and recorded condition links.
	 */
	private static function tqh_portal_detail( TQH_Unit_Of_Work $unit, array $rental, array $quote ): array {
		$inspections = array();
		foreach ( array( 'pickup', 'return' ) as $kind ) {
			$id = $rental['data'][ $kind . '_inspection_id' ];
			if ( 0 === $id ) {
				continue;
			}
			$event = TQH_Rental_Values::tqh_active( $unit, 'rental_inspection', $id );
			TQH_Data::tqh_require( $event['parent_id'] === $rental['id'] && $event['customer_id'] === $rental['customer_id'] && $event['vehicle_id'] === $rental['vehicle_id'] && $kind === $event['code'] );
			$photos = array();
			foreach ( $event['data']['photos'] as $photo ) {
				$photos[] = array(
					'id'    => $photo['id'],
					'label' => $photo['filename'],
					'mime'  => $photo['mime'],
				);
			}
			$inspections[] = array(
				'event'          => $kind,
				'id'             => $id,
				'revision'       => $event['revision'],
				'occurred_at'    => $event['start_at'],
				'odometer_milli' => $event['quantity'],
				'odometer_unit'  => $event['data']['odometer_unit'],
				'fuel_milli'     => $event['data']['fuel_milli'],
				'checklist'      => $event['data']['checklist'],
				'damage'         => $event['data']['damage'],
				'photos'         => $photos,
			);
		}
		$documents = array();
		$ids       = array_unique( array_merge( $rental['data']['contract_history'] ?? array(), 0 < $rental['data']['contract_document_id'] ? array( $rental['data']['contract_document_id'] ) : array() ) );
		foreach ( $ids as $id ) {
			$document = $unit->tqh_get_document( $id );
			TQH_Data::tqh_require( null !== $document && $document['record_id'] === $rental['data']['financial_account_id'] && 'contract' === $document['kind'] );
			$documents[] = array_intersect_key( $document, array_flip( array( 'id', 'number', 'kind', 'revision' ) ) );
		}
		$policy = TQH_Rental_Policy::tqh_validate( $rental['data']['policy'] );
		return array(
			'selection'                 => array_intersect_key( $quote['data']['selection'], array_flip( array( 'service_id', 'customer_id', 'vehicle_id', 'location_id', 'return_location_id', 'start_at', 'end_at', 'driver_age', 'insurance', 'extras', 'fulfillment', 'manual_address' ) ) ),
			'agreement'                 => $quote['data']['agreement'],
			'cancel_cutoff_seconds'     => $policy['cancel_cutoff_seconds'],
			'reschedule_cutoff_seconds' => $policy['reschedule_cutoff_seconds'],
			'inspections'               => $inspections,
			'contract_documents'        => $documents,
		);
	}
}
