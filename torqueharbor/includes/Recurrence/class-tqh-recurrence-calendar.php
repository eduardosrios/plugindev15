<?php
/**
 * Finite local-calendar recurrence without silent wall-time normalization.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Expands explicit local calendar choices into reviewed UTC occurrences.
 *
 * @since 1.0.0
 */
final class TQH_Recurrence_Calendar {

	/**
	 * Expands a finite sequence and retains every rejected or skipped position.
	 *
	 * Count bounds calendar positions, including explicitly skipped ones. Until
	 * includes that local date. Neither mode silently extends a short sequence.
	 *
	 * @since 1.0.0
	 * @param array $spec Exact recurrence choices.
	 * @return array Canonical specification, UTC occurrences and skipped positions.
	 */
	public static function tqh_expand( array $spec ): array {
		TQH_Bookings::tqh_keys( $spec, array( 'timezone', 'local_start', 'frequency', 'interval', 'count', 'until', 'ambiguous', 'nonexistent', 'invalid_month_day' ) );
		TQH_Data::tqh_require( is_string( $spec['timezone'] ) && in_array( $spec['timezone'], DateTimeZone::listIdentifiers(), true ) );
		TQH_Data::tqh_require( is_string( $spec['local_start'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $spec['local_start'] ) );
		TQH_Data::tqh_require( in_array( $spec['frequency'], array( 'daily', 'weekly', 'monthly' ), true ) && is_int( $spec['interval'] ) && 1 <= $spec['interval'] && 52 >= $spec['interval'] );
		TQH_Data::tqh_require( is_int( $spec['count'] ) && 0 <= $spec['count'] && 100 >= $spec['count'] && is_string( $spec['until'] ) && ( ( 0 < $spec['count'] && '' === $spec['until'] ) || ( 0 === $spec['count'] && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $spec['until'] ) ) ) );
		TQH_Data::tqh_require( in_array( $spec['ambiguous'], array( 'first', 'second' ), true ) && in_array( $spec['nonexistent'], array( 'reject', 'skip' ), true ) && in_array( $spec['invalid_month_day'], array( 'reject', 'skip' ), true ) );
		$utc    = new DateTimeZone( 'UTC' );
		$anchor = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $spec['local_start'], $utc );
		TQH_Data::tqh_require( false !== $anchor && $anchor->format( 'Y-m-d H:i:s' ) === $spec['local_start'] );
		if ( '' !== $spec['until'] ) {
			$until = DateTimeImmutable::createFromFormat( '!Y-m-d', $spec['until'], $utc );
			TQH_Data::tqh_require( false !== $until && $until->format( 'Y-m-d' ) === $spec['until'] && $spec['until'] >= substr( $spec['local_start'], 0, 10 ) );
		}
		$zone        = new DateTimeZone( $spec['timezone'] );
		$occurrences = array();
		$skipped     = array();
		$ended       = false;
		for ( $index = 0; $index < 100; ++$index ) {
			if ( 0 < $spec['count'] && $index >= $spec['count'] ) {
				$ended = true;
				break;
			}
			$wall = self::tqh_position( $anchor, $spec['frequency'], $spec['interval'] * $index );
			if ( '' !== $spec['until'] && substr( $wall['local'], 0, 10 ) > $spec['until'] ) {
				$ended = true;
				break;
			}
			if ( ! $wall['valid'] ) {
				TQH_Data::tqh_require( 'skip' === $spec['invalid_month_day'] );
				$skipped[] = array(
					'ordinal' => $index + 1,
					'local'   => $wall['local'],
					'reason'  => 'invalid_month_day',
				);
				continue;
			}
			$candidates = self::tqh_candidates( $wall['local'], $zone );
			if ( array() === $candidates ) {
				TQH_Data::tqh_require( 'skip' === $spec['nonexistent'] );
				$skipped[] = array(
					'ordinal' => $index + 1,
					'local'   => $wall['local'],
					'reason'  => 'nonexistent_local_time',
				);
				continue;
			}
			$instant       = 'second' === $spec['ambiguous'] ? $candidates[ count( $candidates ) - 1 ] : $candidates[0];
			$occurrences[] = array(
				'ordinal'   => $index + 1,
				'local'     => $wall['local'],
				'start_at'  => gmdate( 'Y-m-d H:i:s', $instant ),
				'offset'    => $zone->getOffset( new DateTimeImmutable( '@' . $instant ) ),
				'ambiguous' => 1 < count( $candidates ),
			);
		}
		if ( ! $ended && 100 === $spec['count'] ) {
			$ended = true;
		}
		if ( ! $ended && '' !== $spec['until'] ) {
			$next  = self::tqh_position( $anchor, $spec['frequency'], $spec['interval'] * 100 );
			$ended = substr( $next['local'], 0, 10 ) > $spec['until'];
		}
		TQH_Data::tqh_require( $ended && array() !== $occurrences );
		return array(
			'specification' => $spec,
			'occurrences'   => $occurrences,
			'skipped'       => $skipped,
		);
	}

	/**
	 * Derives a position from the original anchor, avoiding monthly drift.
	 *
	 * @since 1.0.0
	 * @param DateTimeImmutable $anchor UTC-shaped wall-clock components.
	 * @param string            $frequency Fixed frequency.
	 * @param int               $distance Calendar intervals from the original date.
	 * @return array Local representation and real-calendar validity.
	 */
	private static function tqh_position( DateTimeImmutable $anchor, string $frequency, int $distance ): array {
		if ( 'monthly' !== $frequency ) {
			$date = $anchor->modify( '+' . ( 'weekly' === $frequency ? 7 * $distance : $distance ) . ' days' );
			return array(
				'local' => $date->format( 'Y-m-d H:i:s' ),
				'valid' => true,
			);
		}
		$month = (int) $anchor->format( 'n' ) - 1 + $distance;
		$year  = (int) $anchor->format( 'Y' ) + intdiv( $month, 12 );
		$month = $month % 12 + 1;
		$day   = (int) $anchor->format( 'j' );
		TQH_Data::tqh_require( 9999 >= $year );
		return array(
			'local' => sprintf( '%04d-%02d-%02d %s', $year, $month, $day, $anchor->format( 'H:i:s' ) ),
			'valid' => checkdate( $month, $day, $year ),
		);
	}

	/**
	 * Returns exact offset candidates, including both repeated wall times.
	 *
	 * @since 1.0.0
	 * @param string       $local Valid local components.
	 * @param DateTimeZone $zone Actual IANA timezone.
	 * @return array Sorted UTC timestamps; empty means a real clock gap.
	 */
	public static function tqh_candidates( string $local, DateTimeZone $zone ): array {
		$wall = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $local, new DateTimeZone( 'UTC' ) );
		TQH_Data::tqh_require( false !== $wall && $wall->format( 'Y-m-d H:i:s' ) === $local );
		$stamp       = $wall->getTimestamp();
		$transitions = $zone->getTransitions( $stamp - 172800, $stamp + 172800 );
		$offsets     = array( $zone->getOffset( $wall ) );
		foreach ( false === $transitions ? array() : $transitions as $transition ) {
			$offsets[] = $transition['offset'];
		}
		$candidates = array();
		foreach ( array_unique( $offsets ) as $offset ) {
			$candidate = $stamp - $offset;
			if ( ( new DateTimeImmutable( '@' . $candidate ) )->setTimezone( $zone )->format( 'Y-m-d H:i:s' ) === $local ) {
				$candidates[] = $candidate;
			}
		}
		sort( $candidates, SORT_NUMERIC );
		return array_values( array_unique( $candidates ) );
	}
}
