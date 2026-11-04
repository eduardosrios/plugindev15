<?php
/**
 * Exact elapsed billing periods grouped at local pricing boundaries.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Avoids work proportional to the number of short custom billing periods.
 *
 * @since 1.0.0
 */
final class TQH_Price_Periods {
	/**
	 * Groups full elapsed periods and returns one explicit residual period.
	 *
	 * A period's price is determined at its actual UTC start. Boundaries include
	 * local midnights, every candidate rule's local time window, and actual UTC
	 * offset transitions. Both instances of a repeated wall time are retained;
	 * nonexistent wall times do not create normalized synthetic boundaries.
	 * Grace and half-day charging remain the rental policy caller's decision.
	 *
	 * @since 1.0.0
	 * @param DateTimeImmutable $start Actual UTC rental start.
	 * @param int               $duration Positive elapsed seconds, at most one year.
	 * @param int               $period Positive elapsed billing period in seconds.
	 * @param DateTimeZone      $timezone Pickup location's IANA timezone.
	 * @param array             $rules Relevant server-owned price-rule records.
	 * @return array Runs with UTC start, period count, elapsed seconds and partial flag.
	 * @throws TQH_Domain_Exception When the numeric period is invalid.
	 */
	public static function tqh_runs( DateTimeImmutable $start, int $duration, int $period, DateTimeZone $timezone, array $rules ): array {
		TQH_Money::tqh_integer( $duration, 31536000 );
		TQH_Money::tqh_integer( $period, 31536000 );
		if ( 0 === $duration || 0 === $period ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_price_period', TQH_Guarded_Messages::tqh_get( 'A billing period and selected duration must be positive.', 'torqueharbor' ) );
		}
		$stamp   = $start->getTimestamp();
		$end     = $stamp + $duration;
		$full    = intdiv( $duration, $period );
		$indices = array(
			0     => true,
			$full => true,
		);
		foreach ( self::tqh_boundaries( $stamp, $end, $timezone, $rules ) as $boundary ) {
			$delta = $boundary - $stamp;
			if ( 0 < $delta && $delta < $duration ) {
				$index = intdiv( $delta, $period ) + ( 0 !== $delta % $period ? 1 : 0 );
				if ( $index < $full ) {
					$indices[ $index ] = true;
				}
			}
		}
		$indices = array_keys( $indices );
		sort( $indices, SORT_NUMERIC );
		$runs  = array();
		$count = count( $indices );
		for ( $index = 1; $index < $count; ++$index ) {
			$first    = $indices[ $index - 1 ];
			$quantity = $indices[ $index ] - $first;
			if ( 0 < $quantity ) {
				$runs[] = array(
					'start_at' => $start->setTimestamp( $stamp + $first * $period ),
					'count'    => $quantity,
					'seconds'  => $period,
					'partial'  => false,
				);
			}
		}
		$remaining = $duration % $period;
		if ( 0 < $remaining ) {
			$runs[] = array(
				'start_at' => $start->setTimestamp( $stamp + $full * $period ),
				'count'    => 1,
				'seconds'  => $remaining,
				'partial'  => true,
			);
		}
		return $runs;
	}

	/**
	 * Finds UTC instants at which local rule predicates can change.
	 *
	 * @since 1.0.0
	 * @param int          $start Inclusive UTC start timestamp.
	 * @param int          $end Exclusive UTC end timestamp.
	 * @param DateTimeZone $timezone Actual location timezone.
	 * @param array        $rules Relevant fixed rule records.
	 * @return array Unique UTC boundary timestamps.
	 */
	private static function tqh_boundaries( int $start, int $end, DateTimeZone $timezone, array $rules ): array {
		$utc     = new DateTimeZone( 'UTC' );
		$origin  = new DateTimeImmutable( '@' . $start );
		$minutes = array( 0 => true );
		foreach ( $rules as $rule ) {
			$minutes[ $rule['data']['start_minute'] ] = true;
			$minutes[ $rule['data']['end_minute'] ]   = true;
		}
		$offsets     = array( $timezone->getOffset( $origin ) => true );
		$boundaries  = array();
		$transitions = $timezone->getTransitions( $start - 172800, $end + 172800 );
		if ( false !== $transitions ) {
			foreach ( $transitions as $transition ) {
				$offsets[ $transition['offset'] ] = true;
				$boundaries[ $transition['ts'] ]  = true;
			}
		}
		$first_date = $origin->setTimezone( $timezone )->format( 'Y-m-d' );
		$last_date  = $origin->setTimestamp( $end )->setTimezone( $timezone )->format( 'Y-m-d' );
		$day        = new DateTimeImmutable( $first_date . ' 00:00:00', $utc );
		$last       = new DateTimeImmutable( $last_date . ' 00:00:00', $utc );
		$last       = $last->modify( '+1 day' );
		for ( $day = $day->modify( '-1 day' ); $day <= $last; $day = $day->modify( '+1 day' ) ) {
			foreach ( array_keys( $minutes ) as $minute ) {
				$wall = $day->modify( '+' . $minute . ' minutes' );
				foreach ( array_keys( $offsets ) as $offset ) {
					$candidate = $wall->getTimestamp() - $offset;
					if ( $candidate > $start && $candidate < $end && $origin->setTimestamp( $candidate )->setTimezone( $timezone )->format( 'Y-m-d H:i:s' ) === $wall->format( 'Y-m-d H:i:s' ) ) {
						$boundaries[ $candidate ] = true;
					}
				}
			}
		}
		return array_keys( $boundaries );
	}
}
