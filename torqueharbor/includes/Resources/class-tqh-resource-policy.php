<?php
/**
 * Typed schedule policy shared by resources and service/location restrictions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Converts explicit customer settings into the pure calendar representation.
 *
 * @since 1.0.0
 */
final class TQH_Resource_Policy {
	/**
	 * Request-local translated schema prepared before guarded handlers run.
	 *
	 * @var array|null
	 */
	private static $tqh_fields = null;
	/**
	 * Returns fixed schedule fields for real forms and guarded commands.
	 *
	 * @since 1.0.0
	 * @return array Typed schedule fields.
	 */
	public static function tqh_fields(): array {
		if ( null !== self::$tqh_fields ) {
			return self::$tqh_fields;
		}
		$window              = array(
			'start_minute' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Opening minute after midnight', 'torqueharbor' ), 540, 1439 ),
			'end_minute'   => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Closing minute after midnight', 'torqueharbor' ), 1020, 1440 ),
		);
		$weekly              = array_merge( array( 'weekday' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Weekday', 'torqueharbor' ), 1, 6 ) ), $window );
		$date                = TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Date in YYYY-MM-DD', 'torqueharbor' ), 10, false, true );
		$special             = array(
			'date'    => $date,
			'windows' => TQH_Catalog_Values::tqh_rows( TQH_Guarded_Messages::tqh_get( 'Local opening windows', 'torqueharbor' ), $window, 12 ),
		);
		$timezone            = TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Time zone', 'torqueharbor' ), 100, false, true );
		$timezone['default'] = 'UTC';
		self::$tqh_fields    = array(
			'timezone'         => $timezone,
			'weekly'           => TQH_Catalog_Values::tqh_rows( TQH_Guarded_Messages::tqh_get( 'Weekly opening hours', 'torqueharbor' ), $weekly, 84 ),
			'breaks'           => TQH_Catalog_Values::tqh_rows( TQH_Guarded_Messages::tqh_get( 'Weekly breaks', 'torqueharbor' ), $weekly, 84 ),
			'annual_closed'    => TQH_Catalog_Values::tqh_rows( TQH_Guarded_Messages::tqh_get( 'Annual closures', 'torqueharbor' ), array( 'date' => TQH_Catalog_Values::tqh_text( TQH_Guarded_Messages::tqh_get( 'Annual date in MM-DD', 'torqueharbor' ), 5, false, true ) ), 366 ),
			'closed_dates'     => TQH_Catalog_Values::tqh_rows( TQH_Guarded_Messages::tqh_get( 'Closed dates', 'torqueharbor' ), array( 'date' => $date ), 366 ),
			'special_dates'    => TQH_Catalog_Values::tqh_rows( TQH_Guarded_Messages::tqh_get( 'Special opening dates', 'torqueharbor' ), $special, 366 ),
			'special_breaks'   => TQH_Catalog_Values::tqh_rows( TQH_Guarded_Messages::tqh_get( 'Special break dates', 'torqueharbor' ), $special, 366 ),
			'weekday_capacity' => TQH_Catalog_Values::tqh_rows(
				TQH_Guarded_Messages::tqh_get( 'Weekday capacity limits', 'torqueharbor' ),
				array(
					'weekday'  => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Weekday', 'torqueharbor' ), 1, 6 ),
					'capacity' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Available capacity', 'torqueharbor' ), 1, 100000 ),
				),
				7
			),
			'date_capacity'    => TQH_Catalog_Values::tqh_rows(
				TQH_Guarded_Messages::tqh_get( 'Date capacity limits', 'torqueharbor' ),
				array(
					'date'     => $date,
					'capacity' => TQH_Catalog_Values::tqh_int( TQH_Guarded_Messages::tqh_get( 'Available capacity', 'torqueharbor' ), 1, 100000 ),
				),
				366
			),
		);
		return self::$tqh_fields;
	}

	/**
	 * Resolves and clips actual opening windows across an elapsed UTC interval.
	 *
	 * @since 1.0.0
	 * @param array $data Validated editable schedule policy.
	 * @param int   $start Inclusive UTC timestamp.
	 * @param int   $end Exclusive UTC timestamp.
	 * @return array Disjoint opening windows intersected with the requested interval.
	 */
	public static function tqh_range( array $data, int $start, int $end ): array {
		TQH_Data::tqh_require( $start < $end );
		$zone     = new DateTimeZone( $data['timezone'] );
		$first    = ( new DateTimeImmutable( '@' . $start ) )->setTimezone( $zone )->format( 'Y-m-d' );
		$last     = ( new DateTimeImmutable( '@' . ( $end - 1 ) ) )->setTimezone( $zone )->format( 'Y-m-d' );
		$cursor   = new DateTimeImmutable( $first, new DateTimeZone( 'UTC' ) );
		$calendar = self::tqh_calendar( $data );
		$windows  = array();
		while ( $cursor->format( 'Y-m-d' ) <= $last ) {
			$windows = array_merge( $windows, TQH_Availability_Calendar::tqh_day( $calendar, $cursor->format( 'Y-m-d' ) ) );
			$cursor  = $cursor->modify( '+1 day' );
		}
		return TQH_Availability_Calendar::tqh_intersect( $windows, array( array( $start, $end ) ) );
	}

	/**
	 * Validates settings and checks calendar semantics before persistence.
	 *
	 * @since 1.0.0
	 * @param array $input Typed complete schedule settings.
	 * @param int   $physical Actual physical capacity; zero means no capacity fields.
	 * @return array Validated settings in the editable row representation.
	 * @throws TQH_Domain_Exception When dates, windows or capacity are invalid.
	 */
	public static function tqh_validate( array $input, int $physical ): array {
		$data = TQH_Catalog_Values::tqh_validate( $input, self::tqh_fields() );
		foreach ( array( 'annual_closed', 'closed_dates', 'special_dates', 'special_breaks', 'date_capacity' ) as $key ) {
			$seen = array();
			foreach ( $data[ $key ] as $row ) {
				$date = 'annual_closed' === $key ? '2000-' . $row['date'] : $row['date'];
				$day  = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new DateTimeZone( 'UTC' ) );
				if ( false === $day || $day->format( 'Y-m-d' ) !== $date || isset( $seen[ $row['date'] ] ) ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_schedule_date', TQH_Guarded_Messages::tqh_get( 'Use valid, nonduplicate schedule dates.', 'torqueharbor' ) );
				}
				$seen[ $row['date'] ] = true;
			}
		}
		$weekdays = array();
		foreach ( $data['weekday_capacity'] as $row ) {
			if ( isset( $weekdays[ $row['weekday'] ] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_schedule_capacity', TQH_Guarded_Messages::tqh_get( 'Configure each capacity weekday once.', 'torqueharbor' ) );
			}
			$weekdays[ $row['weekday'] ] = true;
		}
		foreach ( array_merge( $data['weekday_capacity'], $data['date_capacity'] ) as $row ) {
			if ( 0 >= $physical || $row['capacity'] > $physical ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_capacity_physical', TQH_Guarded_Messages::tqh_get( 'Schedule capacity must not exceed the actual resource capacity.', 'torqueharbor' ) );
			}
		}
		$calendar = self::tqh_calendar( $data );
		foreach ( array( 'weekly', 'breaks' ) as $key ) {
			foreach ( $data[ $key ] as $row ) {
				$day                     = ( new DateTimeImmutable( '2026-10-25', new DateTimeZone( 'UTC' ) ) )->modify( '+' . $row['weekday'] . ' days' )->format( 'Y-m-d' );
				$probe                   = $calendar;
				$probe['annual_closed']  = array();
				$probe['closed_dates']   = array();
				$probe['special_dates']  = array();
				$probe['special_breaks'] = array();
				TQH_Availability_Calendar::tqh_day( $probe, $day );
			}
		}
		foreach ( array( 'special_dates', 'special_breaks' ) as $key ) {
			foreach ( $calendar[ $key ] as $date => $windows ) {
				TQH_Availability_Calendar::tqh_wall_windows( $date, $data['timezone'], $windows );
			}
		}
		TQH_Availability_Calendar::tqh_wall_windows( '2026-10-28', $data['timezone'], array() );
		return $data;
	}

	/**
	 * Builds the pure calendar representation from validated editable rows.
	 *
	 * @since 1.0.0
	 * @param array $data Validated policy settings.
	 * @return array Pure calendar policy.
	 */
	public static function tqh_calendar( array $data ): array {
		$result = array(
			'timezone'       => $data['timezone'],
			'weekly'         => $data['weekly'],
			'breaks'         => $data['breaks'],
			'annual_closed'  => array_column( $data['annual_closed'], 'date' ),
			'closed_dates'   => array_column( $data['closed_dates'], 'date' ),
			'special_dates'  => array(),
			'special_breaks' => array(),
		);
		foreach ( array( 'special_dates', 'special_breaks' ) as $key ) {
			foreach ( $data[ $key ] as $row ) {
				$result[ $key ][ $row['date'] ] = array();
				foreach ( $row['windows'] as $window ) {
					$result[ $key ][ $row['date'] ][] = array( $window['start_minute'], $window['end_minute'] );
				}
			}
		}
		return $result;
	}

	/**
	 * Resolves the configured capacity for one local date.
	 *
	 * A dated value replaces the weekday limit without exceeding physical capacity.
	 *
	 * @since 1.0.0
	 * @param array  $data Validated policy.
	 * @param string $date Exact local date.
	 * @param int    $physical Actual physical capacity.
	 * @return int Effective capacity.
	 */
	public static function tqh_capacity( array $data, string $date, int $physical ): int {
		$weekday = (int) ( new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) ) )->format( 'w' );
		$result  = $physical;
		foreach ( $data['weekday_capacity'] as $row ) {
			if ( $weekday === $row['weekday'] ) {
				$result = min( $result, $row['capacity'] );
			}
		}
		foreach ( $data['date_capacity'] as $row ) {
			if ( $date === $row['date'] ) {
				$result = min( $physical, $row['capacity'] );
			}
		}
		return $result;
	}

	/**
	 * Checks a desk instant, allowing either opening or exact closing for returns.
	 *
	 * @since 1.0.0
	 * @param array $data Validated schedule.
	 * @param int   $instant Actual UTC timestamp.
	 * @param bool  $is_return Optional. Include the closing boundary for a return.
	 * @return bool Whether the actual instant meets the schedule.
	 */
	public static function tqh_contains_instant( array $data, int $instant, bool $is_return = false ): bool {
		if ( TQH_Availability_Calendar::tqh_covers( self::tqh_range( $data, $instant, $instant + 1 ), $instant, $instant + 1 ) ) {
			return true;
		}
		return $is_return && TQH_Availability_Calendar::tqh_covers( self::tqh_range( $data, $instant - 1, $instant ), $instant - 1, $instant );
	}
}
