<?php
/**
 * Pure local-calendar and half-open UTC interval operations.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolves wall-clock policy without normalizing nonexistent local times.
 *
 * @since 1.0.0
 */
final class TQH_Availability_Calendar {
	/**
	 * Normalizes overlapping and adjacent half-open timestamp intervals.
	 *
	 * @since 1.0.0
	 * @param array $intervals Integer timestamp pairs.
	 * @return array Sorted disjoint intervals.
	 * @throws TQH_Domain_Exception When an interval is malformed.
	 */
	public static function tqh_union( array $intervals ): array {
		foreach ( $intervals as $interval ) {
			if ( ! is_array( $interval ) || array_keys( $interval ) !== array( 0, 1 ) || ! is_int( $interval[0] ) || ! is_int( $interval[1] ) || $interval[0] >= $interval[1] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_calendar_interval', TQH_Guarded_Messages::tqh_get( 'The schedule contains an invalid interval.', 'torqueharbor' ) );
			}
		}
		usort(
			$intervals,
			static function ( array $left, array $right ): int {
				return $left[0] <=> $right[0];
			}
		);
		$result = array();
		foreach ( $intervals as $interval ) {
			$last = count( $result ) - 1;
			if ( 0 <= $last && $interval[0] <= $result[ $last ][1] ) {
				$result[ $last ][1] = max( $result[ $last ][1], $interval[1] );
			} else {
				$result[] = $interval;
			}
		}
		return $result;
	}

	/**
	 * Intersects two interval sets without counting a shared boundary twice.
	 *
	 * @since 1.0.0
	 * @param array $left First interval set.
	 * @param array $right Second interval set.
	 * @return array Disjoint intersection.
	 */
	public static function tqh_intersect( array $left, array $right ): array {
		$left   = self::tqh_union( $left );
		$right  = self::tqh_union( $right );
		$result = array();
		$index  = 0;
		foreach ( $left as $interval ) {
			while ( isset( $right[ $index ] ) && $right[ $index ][1] <= $interval[0] ) {
				++$index;
			}
			for ( $next = $index; isset( $right[ $next ] ) && $right[ $next ][0] < $interval[1]; ++$next ) {
				$start = max( $interval[0], $right[ $next ][0] );
				$end   = min( $interval[1], $right[ $next ][1] );
				if ( $start < $end ) {
					$result[] = array( $start, $end );
				}
			}
		}
		return self::tqh_union( $result );
	}

	/**
	 * Removes breaks, closures or downtime from an interval set.
	 *
	 * @since 1.0.0
	 * @param array $open Opening intervals.
	 * @param array $closed Excluded intervals.
	 * @return array Remaining disjoint intervals.
	 */
	public static function tqh_subtract( array $open, array $closed ): array {
		$open   = self::tqh_union( $open );
		$closed = self::tqh_union( $closed );
		$result = array();
		foreach ( $open as $interval ) {
			$cursor = $interval[0];
			foreach ( $closed as $block ) {
				if ( $block[1] <= $cursor ) {
					continue;
				}
				if ( $block[0] >= $interval[1] ) {
					break;
				}
				if ( $cursor < $block[0] ) {
					$result[] = array( $cursor, $block[0] );
				}
				$cursor = max( $cursor, $block[1] );
				if ( $cursor >= $interval[1] ) {
					break;
				}
			}
			if ( $cursor < $interval[1] ) {
				$result[] = array( $cursor, $interval[1] );
			}
		}
		return $result;
	}

	/**
	 * Converts local wall-minute windows into their actual UTC intervals.
	 *
	 * Each constant-offset transition segment is intersected separately. Repeated
	 * local minutes produce both occurrences; missing minutes produce no time.
	 * A fold must never fill the closed gap between two partial repeated windows.
	 *
	 * @since 1.0.0
	 * @param string $date Exact local YYYY-MM-DD.
	 * @param string $timezone IANA time zone, including UTC.
	 * @param array  $windows Pairs of local minutes; end may be 1440.
	 * @return array Half-open UTC timestamp pairs.
	 * @throws TQH_Domain_Exception When the date, zone or window is invalid.
	 */
	public static function tqh_wall_windows( string $date, string $timezone, array $windows ): array {
		$day = self::tqh_date( $date );
		if ( 'UTC' !== $timezone && ! in_array( $timezone, DateTimeZone::listIdentifiers(), true ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_calendar_timezone', TQH_Guarded_Messages::tqh_get( 'Choose a valid IANA time zone.', 'torqueharbor' ) );
		}
		$zone        = new DateTimeZone( $timezone );
		$midnight    = $day->getTimestamp();
		$range_start = $midnight - 259200;
		$range_end   = $midnight + 345600;
		$transitions = $zone->getTransitions( $range_start, $range_end );
		$result      = array();
		foreach ( $windows as $window ) {
			if ( ! is_array( $window ) || array_keys( $window ) !== array( 0, 1 ) || ! is_int( $window[0] ) || ! is_int( $window[1] ) || 0 > $window[0] || 1440 < $window[1] || $window[0] >= $window[1] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_calendar_window', TQH_Guarded_Messages::tqh_get( 'Opening windows must use valid local minutes within one day.', 'torqueharbor' ) );
			}
			$wall_start = $midnight + $window[0] * 60;
			$wall_end   = $midnight + $window[1] * 60;
			foreach ( $transitions as $index => $transition ) {
				$segment_end = isset( $transitions[ $index + 1 ] ) ? $transitions[ $index + 1 ]['ts'] : $range_end;
				$start       = max( $transition['ts'], $wall_start - $transition['offset'] );
				$end         = min( $segment_end, $wall_end - $transition['offset'] );
				if ( $start < $end ) {
					$result[] = array( $start, $end );
				}
			}
		}
		return self::tqh_union( $result );
	}

	/**
	 * Resolves one local day, including previous-day overnight spill.
	 *
	 * Policy keys: timezone, weekly and breaks (weekday/start_minute/end_minute
	 * rows), annual_closed (MM-DD), closed_dates (YYYY-MM-DD), special_dates
	 * and special_breaks (date-indexed minute-pair lists). An explicit special
	 * opening replaces the whole local day, including previous overnight spill.
	 * Annual/date closures always prevail. Equal start/end is invalid; use
	 * 0..1440 for an explicit whole day. Missing hours yield no opening.
	 *
	 * @since 1.0.0
	 * @param array  $policy Validated server-owned schedule.
	 * @param string $date Exact local date.
	 * @return array UTC opening intervals after breaks.
	 */
	public static function tqh_day( array $policy, string $date ): array {
		$day = self::tqh_date( $date );
		if ( self::tqh_closed( $policy, $date ) ) {
			return array();
		}
		$previous = $day->modify( '-1 day' )->format( 'Y-m-d' );
		$open     = self::tqh_local_day( $policy, $date, $previous, 'weekly', 'special_dates' );
		$breaks   = self::tqh_local_day( $policy, $date, $previous, 'breaks', 'special_breaks' );
		$timezone = $policy['timezone'] ?? '';
		return self::tqh_subtract( self::tqh_wall_windows( $date, $timezone, $open ), self::tqh_wall_windows( $date, $timezone, $breaks ) );
	}

	/**
	 * Checks full coverage of an actual elapsed-time interval.
	 *
	 * @since 1.0.0
	 * @param array $windows UTC opening intervals.
	 * @param int   $start Requested UTC timestamp.
	 * @param int   $end Exclusive UTC end timestamp.
	 * @return bool Whether one merged opening covers the whole interval.
	 */
	public static function tqh_covers( array $windows, int $start, int $end ): bool {
		if ( $start >= $end ) {
			return false;
		}
		foreach ( self::tqh_union( $windows ) as $window ) {
			if ( $window[0] <= $start && $window[1] >= $end ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Retrieves exact dates without accepting normalized invalid calendar input.
	 *
	 * @since 1.0.0
	 * @param string $date Candidate date.
	 * @return DateTimeImmutable UTC wall-date anchor.
	 * @throws TQH_Domain_Exception When the date is not exact.
	 */
	private static function tqh_date( string $date ): DateTimeImmutable {
		$day = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new DateTimeZone( 'UTC' ) );
		if ( false === $day || $day->format( 'Y-m-d' ) !== $date ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_calendar_date', TQH_Guarded_Messages::tqh_get( 'Choose a valid calendar date.', 'torqueharbor' ) );
		}
		return $day;
	}

	/**
	 * Gives annual closures precedence over any special opening.
	 *
	 * @since 1.0.0
	 * @param array  $policy Server-owned policy.
	 * @param string $date Exact date.
	 * @return bool Whether the local day is closed.
	 */
	private static function tqh_closed( array $policy, string $date ): bool {
		return in_array( $date, $policy['closed_dates'] ?? array(), true ) || in_array( substr( $date, 5 ), $policy['annual_closed'] ?? array(), true );
	}

	/**
	 * Selects current and previous-day wall windows.
	 *
	 * @since 1.0.0
	 * @param array  $policy Server-owned schedule.
	 * @param string $date Current local date.
	 * @param string $previous Previous local date.
	 * @param string $weekly_key Weekly opening or break key.
	 * @param string $special_key Date override key.
	 * @return array Current-day local minute pairs.
	 */
	private static function tqh_local_day( array $policy, string $date, string $previous, string $weekly_key, string $special_key ): array {
		$special = $policy[ $special_key ] ?? array();
		if ( array_key_exists( $date, $special ) ) {
			return $special[ $date ];
		}
		$weekday          = (int) self::tqh_date( $date )->format( 'w' );
		$previous_weekday = (int) self::tqh_date( $previous )->format( 'w' );
		$result           = array();
		$rows             = $policy[ $weekly_key ] ?? array();
		foreach ( $rows as $row ) {
			self::tqh_validate_row( $row );
			if ( $row['weekday'] === $weekday ) {
				$result[] = array( $row['start_minute'], $row['end_minute'] > $row['start_minute'] ? $row['end_minute'] : 1440 );
			}
		}
		if ( self::tqh_closed( $policy, $previous ) ) {
			return $result;
		}
		if ( array_key_exists( $previous, $special ) ) {
			return $result;
		}
		foreach ( $rows as $row ) {
			if ( $row['weekday'] === $previous_weekday && $row['end_minute'] < $row['start_minute'] && 0 < $row['end_minute'] ) {
				$result[] = array( 0, $row['end_minute'] );
			}
		}
		return $result;
	}

	/**
	 * Validates the weekly wall-clock row before arithmetic.
	 *
	 * @since 1.0.0
	 * @param mixed $row Candidate weekly row.
	 * @return void
	 * @throws TQH_Domain_Exception When row values are malformed.
	 */
	private static function tqh_validate_row( $row ): void {
		if ( ! is_array( $row ) || ! isset( $row['weekday'], $row['start_minute'], $row['end_minute'] ) || ! is_int( $row['weekday'] ) || ! is_int( $row['start_minute'] ) || ! is_int( $row['end_minute'] ) || 0 > $row['weekday'] || 6 < $row['weekday'] || 0 > $row['start_minute'] || 1439 < $row['start_minute'] || 0 > $row['end_minute'] || 1440 < $row['end_minute'] || $row['start_minute'] === $row['end_minute'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_calendar_weekly', TQH_Guarded_Messages::tqh_get( 'Weekly schedules require valid weekdays and distinct opening and closing minutes.', 'torqueharbor' ) );
		}
	}
}
