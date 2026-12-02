<?php
/**
 * Consistent booking facts for native calendar, list, print and CSV surfaces.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads the same persisted records and actual current capacity assignments.
 *
 * @since 1.0.0
 */
final class TQH_Booking_Calendar {
	/**
	 * Returns a current manager-scoped view without a second data source.
	 *
	 * @since 1.0.0
	 * @param array     $filters Typed date/view/timezone/location/resource/status/search.
	 * @param TQH_Actor $actor Actual booking manager.
	 * @param int       $limit Optional. Page size 1 through 500. Default 50.
	 * @param int       $offset Optional. Matching record offset. Default zero.
	 * @return array|WP_Error Same-snapshot matches and exact current page.
	 */
	public static function tqh_query( array $filters, TQH_Actor $actor, int $limit = 50, int $offset = 0 ): array|WP_Error {
		$result = tqh_plugin()->tqh_records()->tqh_snapshot(
			static fn( TQH_Unit_Of_Work $unit ): array => self::tqh_query_in_unit( $unit, $filters, $actor, $limit, $offset )
		);
		if ( is_array( $result ) ) {
			$result['items'] = TQH_Time::tqh_labels( $result['items'], $result['filters']['timezone'] );
		}
		return $result;
	}

	/**
	 * Returns all matching export rows from one scan and evaluation instant.
	 *
	 * @since 1.0.0
	 * @param array     $filters The same typed filters used by the visible calendar.
	 * @param TQH_Actor $actor Actual booking manager.
	 * @return array|WP_Error All exact matches from one consistent snapshot.
	 */
	public static function tqh_query_all( array $filters, TQH_Actor $actor ): array|WP_Error {
		$result = tqh_plugin()->tqh_records()->tqh_snapshot(
			static fn( TQH_Unit_Of_Work $unit ): array => self::tqh_query_in_unit( $unit, $filters, $actor, 500, 0, true )
		);
		if ( is_array( $result ) ) {
			$result['items'] = TQH_Time::tqh_labels( $result['items'], $result['filters']['timezone'] );
		}
		return $result;
	}

	/**
	 * Applies the exact same filters for screen, export and print consumers.
	 *
	 * Pagination never silently truncates the reported total. Search includes
	 * actual customer and vehicle labels, plate and VIN, not private file data.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual caller-owned consistent read unit.
	 * @param array            $filters Fixed typed customer-facing view filters.
	 * @param TQH_Actor        $actor Actual booking manager.
	 * @param int              $limit Optional. Page size 1 through 500. Default 50.
	 * @param int              $offset Optional. Matching result offset. Default zero.
	 * @param bool             $all Optional. Include all matching rows in this single scan. Default false.
	 * @return array Actual matching page, total, local days and effective filters.
	 */
	public static function tqh_query_in_unit( TQH_Unit_Of_Work $unit, array $filters, TQH_Actor $actor, int $limit = 50, int $offset = 0, bool $all = false ): array {
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_bookings' ) && 1 <= $limit && 500 >= $limit && 0 <= $offset );
		$at      = gmdate( 'Y-m-d H:i:s' );
		$fields  = array(
			'view'        => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'View', 'torqueharbor' ), array( 'day', 'week', 'list' ), 'week' ),
			'date'        => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Date', 'torqueharbor' ), 10, false, true ),
			'timezone'    => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Time zone', 'torqueharbor' ), 100, false, true ),
			'location_id' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Location', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'resource_id' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Resource', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'staff_id'    => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Staff', 'torqueharbor' ), 0, PHP_INT_MAX ),
			'status'      => TQH_Catalog_Values::tqh_enum( TQH_Guarded_Messages::tqh_get( 'Status', 'torqueharbor' ), array( 'all', 'scheduled', 'in_progress', 'completed', 'canceled', 'rejected', 'expired', 'no_show' ), 'all' ),
			'search'      => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Search', 'torqueharbor' ), 200 ),
		);
		$filters = TQH_Catalog_Values::tqh_validate( $filters, $fields );
		if ( 0 < $filters['location_id'] ) {
			$location = $unit->tqh_get_record( 'location', $filters['location_id'] );
			TQH_Data::tqh_require( null !== $location );
			$filters['timezone'] = $location['data']['timezone'];
		}
		TQH_Data::tqh_require( in_array( $filters['timezone'], DateTimeZone::listIdentifiers(), true ) );
		$anchor = DateTimeImmutable::createFromFormat( '!Y-m-d', $filters['date'], new DateTimeZone( 'UTC' ) );
		TQH_Data::tqh_require( false !== $anchor && $anchor->format( 'Y-m-d' ) === $filters['date'] );
		$first     = 'week' === $filters['view'] ? $anchor->modify( 'monday this week' ) : $anchor;
		$day_count = 'day' === $filters['view'] ? 1 : ( 'week' === $filters['view'] ? 7 : 31 );
		$days      = array();
		$windows   = array();
		for ( $index = 0; $index < $day_count; ++$index ) {
			$date    = $first->modify( '+' . $index . ' days' )->format( 'Y-m-d' );
			$days[]  = $date;
			$windows = array_merge( $windows, TQH_Availability_Calendar::tqh_wall_windows( $date, $filters['timezone'], array( array( 0, 1440 ) ) ) );
		}
		$windows = TQH_Availability_Calendar::tqh_union( $windows );
		$base    = array(
			'archived' => 0,
			'order_by' => 'start_at',
			'order'    => 'ASC',
		);
		foreach ( array( 'location_id', 'staff_id' ) as $key ) {
			if ( 0 < $filters[ $key ] ) {
				$base[ $key ] = $filters[ $key ];
			}
		}
		$items = array();
		$total = 0;
		if ( array() !== $windows ) {
			$base['start_before'] = gmdate( 'Y-m-d H:i:s', $windows[ count( $windows ) - 1 ][1] );
			$base['end_after']    = gmdate( 'Y-m-d H:i:s', $windows[0][0] );
			$scan                 = 0;
			do {
				$page = $unit->tqh_find_records( 'booking', $base, 500, $scan );
				foreach ( $page as $record ) {
					$capacity_id = $record['data']['capacity_reservation_id'] ?? 0;
					$capacity    = 0 < $capacity_id ? $unit->tqh_get_record( 'capacity_reservation', $capacity_id ) : null;
					if ( 'all' !== $filters['status'] && TQH_Bookings::tqh_operational_status( $record, $capacity, $at ) !== $filters['status'] ) {
						continue;
					}
					$assignments = $capacity['data']['assignments'] ?? array();
					if ( 0 < $filters['resource_id'] && ! self::tqh_resource_matches( $assignments, $filters['resource_id'] ) ) {
						continue;
					}
					$customer       = $unit->tqh_get_record( 'customer', $record['customer_id'] );
					$vehicle        = $unit->tqh_get_record( 'vehicle', $record['vehicle_id'] );
					$customer_label = $customer['label'] ?? '';
					$vehicle_label  = $vehicle['label'] ?? '';
					$haystack       = implode( ' ', array( $record['label'], $customer_label, $vehicle_label, $vehicle['data']['plate'] ?? '', $vehicle['data']['vin'] ?? '' ) );
					if ( '' !== $filters['search'] && false === mb_stripos( $haystack, $filters['search'], 0, 'UTF-8' ) ) {
						continue;
					}
					if ( $all || ( $total >= $offset && $total < $offset + $limit ) ) {
						$item                   = TQH_Bookings::tqh_projection( $unit, $record, $at );
						$zone                   = new DateTimeZone( $filters['timezone'] );
						$item['local_start']    = TQH_Catalog_Selection::tqh_instant( $record['start_at'] )->setTimezone( $zone )->format( 'Y-m-d H:i:s P' );
						$item['local_end']      = TQH_Catalog_Selection::tqh_instant( $record['end_at'] )->setTimezone( $zone )->format( 'Y-m-d H:i:s P' );
						$item['customer_label'] = $customer_label;
						$item['vehicle_label']  = $vehicle_label;
						$item['assignments']    = $assignments;
						$items[]                = $item;
					}
					$total = TQH_Money::tqh_add( $total, 1, PHP_INT_MAX );
				}
				$scan = TQH_Money::tqh_add( $scan, 500, PHP_INT_MAX );
				$more = 500 === count( $page );
			} while ( $more );
		}
		return array(
			'items'        => $items,
			'total'        => $total,
			'limit'        => $all ? $total : $limit,
			'offset'       => $offset,
			'days'         => $days,
			'filters'      => $filters,
			'evaluated_at' => $at,
		);
	}

	/**
	 * Matches only actual selected resources, including collaborative components.
	 *
	 * @since 1.0.0
	 * @param array $assignments Actual saved current capacity plan.
	 * @param int   $resource_id Actual requested resource identity.
	 * @return bool Whether the current plan uses that resource.
	 */
	private static function tqh_resource_matches( array $assignments, int $resource_id ): bool {
		foreach ( $assignments as $assignment ) {
			if ( 'resource' === $assignment['resource_type'] && $resource_id === $assignment['resource_id'] ) {
				return true;
			}
		}
		return false;
	}
}
