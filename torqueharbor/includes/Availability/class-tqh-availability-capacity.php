<?php
/**
 * Pure weighted capacity checks shared by slot discovery and guarded allocation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Accounts for simultaneous existing and intra-group demand.
 *
 * @since 1.0.0
 */
final class TQH_Availability_Capacity {
	/**
	 * Checks all demand against physical and optional lower dated capacities.
	 *
	 * Intervals use integer start/end/units. Limits use start/end/capacity.
	 * The caller supplies only actual occupying allocations, excluding expired
	 * holds according to one captured current instant. Include every candidate
	 * in the same set so a cart cannot conflict with itself unnoticed.
	 *
	 * @since 1.0.0
	 * @param array $intervals Existing and proposed demand.
	 * @param int   $physical Actual physical resource capacity.
	 * @param array $limits Optional. Dated capacity restrictions. Default empty.
	 * @return array Available flag, peak and first violating UTC timestamp.
	 * @throws TQH_Domain_Exception When values are malformed or exceed bounds.
	 */
	public static function tqh_check( array $intervals, int $physical, array $limits = array() ): array {
		self::tqh_capacity( $physical, false );
		$events = array();
		foreach ( $intervals as $interval ) {
			self::tqh_interval( $interval, 'units' );
			self::tqh_capacity( $interval['units'], false );
			foreach ( array(
				$interval['start'] => $interval['units'],
				$interval['end']   => -$interval['units'],
			) as $time => $change ) {
				$events[ $time ] = ( $events[ $time ] ?? 0 ) + $change;
			}
		}
		foreach ( $limits as $limit ) {
			self::tqh_interval( $limit, 'capacity' );
			self::tqh_capacity( $limit['capacity'], true );
			if ( $limit['capacity'] > $physical ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_capacity_physical', TQH_Guarded_Messages::tqh_get( 'Schedule exceptions cannot exceed physical capacity.', 'torqueharbor' ) );
			}
			$events[ $limit['start'] ] = $events[ $limit['start'] ] ?? 0;
			$events[ $limit['end'] ]   = $events[ $limit['end'] ] ?? 0;
		}
		ksort( $events, SORT_NUMERIC );
		$current = 0;
		$peak    = 0;
		$failure = null;
		foreach ( $events as $time => $change ) {
			$current += $change;
			$peak     = max( $peak, $current );
			$capacity = $physical;
			foreach ( $limits as $limit ) {
				if ( $limit['start'] <= $time && $time < $limit['end'] ) {
					$capacity = min( $capacity, $limit['capacity'] );
				}
			}
			if ( $current > $capacity && null === $failure ) {
				$failure = $time;
			}
		}
		return array(
			'available' => null === $failure,
			'peak'      => $peak,
			'failure'   => $failure,
		);
	}

	/**
	 * Computes occupied weighted seconds over an assignment comparison window.
	 *
	 * @since 1.0.0
	 * @param array $intervals Actual occupying allocations.
	 * @param int   $start Inclusive comparison timestamp.
	 * @param int   $end Exclusive comparison timestamp.
	 * @return int Checked weighted seconds.
	 * @throws TQH_Domain_Exception When input or accumulated workload is invalid.
	 */
	public static function tqh_workload( array $intervals, int $start, int $end ): int {
		if ( $start >= $end ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_capacity_interval', TQH_Guarded_Messages::tqh_get( 'Choose a valid assignment comparison interval.', 'torqueharbor' ) );
		}
		$total = 0;
		foreach ( $intervals as $interval ) {
			self::tqh_interval( $interval, 'units' );
			self::tqh_capacity( $interval['units'], false );
			$seconds = min( $end, $interval['end'] ) - max( $start, $interval['start'] );
			if ( 0 < $seconds ) {
				$total = TQH_Money::tqh_add( $total, TQH_Money::tqh_multiply( $seconds, $interval['units'] ) );
			}
		}
		return $total;
	}

	/**
	 * Validates interval fields before ordering or capacity arithmetic.
	 *
	 * @since 1.0.0
	 * @param mixed  $interval Candidate interval.
	 * @param string $weight Required weight field.
	 * @return void
	 * @throws TQH_Domain_Exception When an interval is malformed.
	 */
	private static function tqh_interval( $interval, string $weight ): void {
		if ( ! is_array( $interval ) || ! isset( $interval['start'], $interval['end'], $interval[ $weight ] ) || ! is_int( $interval['start'] ) || ! is_int( $interval['end'] ) || ! is_int( $interval[ $weight ] ) || $interval['start'] >= $interval['end'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_capacity_interval', TQH_Guarded_Messages::tqh_get( 'The capacity interval is invalid.', 'torqueharbor' ) );
		}
	}

	/**
	 * Applies the supported physical and requested weight bounds.
	 *
	 * @since 1.0.0
	 * @param int  $value Candidate capacity.
	 * @param bool $allow_zero Whether a closure can set zero capacity.
	 * @return void
	 * @throws TQH_Domain_Exception When capacity is outside supported bounds.
	 */
	private static function tqh_capacity( int $value, bool $allow_zero ): void {
		if ( ( $allow_zero ? 0 : 1 ) > $value || 100000 < $value ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_capacity_value', TQH_Guarded_Messages::tqh_get( 'Enter a valid capacity between the supported limits.', 'torqueharbor' ) );
		}
	}
}
