<?php
/**
 * Pure report criteria and checked elapsed-time arithmetic.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps local periods explicit and amounts in their original minor units.
 *
 * @since 1.0.0
 */
final class TQH_Report_Values {

	/**
	 * Normalizes a bounded local-date report request outside the snapshot.
	 *
	 * @since 1.0.0
	 * @param array $input Untrusted scalar criteria.
	 * @param int   $now Captured UTC timestamp.
	 * @return array Canonical criteria and half-open UTC bounds.
	 */
	public static function tqh_filters( array $input, int $now ): array {
		$defaults = array(
			'from'           => gmdate( 'Y-m-01', $now ),
			'to'             => gmdate( 'Y-m-d', $now ),
			'timezone'       => 'UTC',
			'basis'          => 'scheduled',
			'overlap'        => 'starts',
			'location_id'    => 0,
			'resource_id'    => 0,
			'service_id'     => 0,
			'status'         => '',
			'currency'       => '',
			'pricing_mode'   => '',
			'price_rule_id'  => 0,
			'rental_overlap' => 'all',
		);
		$data     = array_intersect_key( $input, $defaults ) + $defaults;
		foreach ( $data as $value ) {
			TQH_Data::tqh_require( is_string( $value ) || is_int( $value ) );
		}
		TQH_Data::tqh_require( in_array( $data['basis'], array( 'created', 'scheduled', 'performed' ), true ) && in_array( $data['overlap'], array( 'starts', 'overlaps' ), true ) && in_array( $data['rental_overlap'], array( 'all', 'conflict' ), true ) );
		$fixed_offset = is_string( $data['timezone'] ) && 1 === preg_match( '/^[+-](?:(?:0[0-9]|1[0-3]):[0-5][0-9]|14:00)$/D', $data['timezone'] );
		TQH_Data::tqh_require( $fixed_offset || in_array( $data['timezone'], DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true ) );
		$zone  = new DateTimeZone( $data['timezone'] );
		$first = DateTimeImmutable::createFromFormat( '!Y-m-d', $data['from'], $zone );
		$last  = DateTimeImmutable::createFromFormat( '!Y-m-d', $data['to'], $zone );
		TQH_Data::tqh_require( false !== $first && false !== $last && $first->format( 'Y-m-d' ) === $data['from'] && $last->format( 'Y-m-d' ) === $data['to'] && $first <= $last && 366 > (int) $first->diff( $last )->format( '%a' ) );
		foreach ( array( 'location_id', 'resource_id', 'service_id', 'price_rule_id' ) as $key ) {
			TQH_Data::tqh_require( 1 === preg_match( '/^(0|[1-9][0-9]{0,9})$/D', (string) $data[ $key ] ) );
			$data[ $key ] = (int) $data[ $key ];
		}
		TQH_Data::tqh_require( '' === $data['currency'] || null !== TQH_Pricing::tqh_known_currency_exponent( $data['currency'] ) );
		foreach ( array( 'status', 'pricing_mode' ) as $key ) {
			TQH_Data::tqh_require( '' === $data[ $key ] || 1 === preg_match( '/^[a-z][a-z0-9_]{0,39}$/D', $data[ $key ] ) );
		}
		$data['start'] = $first->getTimestamp();
		$data['end']   = $last->modify( '+1 day' )->getTimestamp();
		$data['as_of'] = $now;
		return $data;
	}

	/**
	 * Parses a stored UTC value without host timezone assumptions.
	 *
	 * @since 1.0.0
	 * @param mixed $value Nullable persisted UTC datetime.
	 * @return int|null Valid timestamp or absent evidence.
	 */
	public static function tqh_time( $value ): ?int {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
		return false !== $date && $date->format( 'Y-m-d H:i:s' ) === $value ? $date->getTimestamp() : null;
	}

	/**
	 * Tests an instant or interval against the explicit report period.
	 *
	 * @since 1.0.0
	 * @param mixed $start Persisted UTC start.
	 * @param mixed $end Persisted UTC end, when relevant.
	 * @param array $filters Canonical criteria.
	 * @param bool  $interval Whether overlap applies.
	 * @return bool Actual interval/instant matches.
	 */
	public static function tqh_period( $start, $end, array $filters, bool $interval = false ): bool {
		$first = self::tqh_time( $start );
		$last  = self::tqh_time( $end );
		if ( null === $first ) {
			return false;
		}
		return $interval && 'overlaps' === $filters['overlap'] && null !== $last ? $first < $filters['end'] && $last > $filters['start'] : $first >= $filters['start'] && $first < $filters['end'];
	}

	/**
	 * Sums disjoint or overlapping half-open intervals once.
	 *
	 * @since 1.0.0
	 * @param array $windows UTC pairs.
	 * @return int Elapsed union seconds.
	 */
	public static function tqh_seconds( array $windows ): int {
		$seconds = 0;
		foreach ( TQH_Availability_Calendar::tqh_union( $windows ) as $window ) {
			$seconds += $window[1] - $window[0];
		}
		return $seconds;
	}

	/**
	 * Adds signed bounded minor units without float conversion.
	 *
	 * @since 1.0.0
	 * @param int $left Existing total.
	 * @param int $right Signed movement.
	 * @return int Checked signed total.
	 */
	public static function tqh_sum( int $left, int $right ): int {
		TQH_Data::tqh_require( abs( $left ) <= TQH_Money::TQH_MAX_AMOUNT && abs( $right ) <= TQH_Money::TQH_MAX_AMOUNT );
		if ( ( 0 <= $left && 0 <= $right ) || ( 0 >= $left && 0 >= $right ) ) {
			$value = TQH_Money::tqh_add( abs( $left ), abs( $right ) );
			return 0 > $left || 0 > $right ? -$value : $value;
		}
		return $left + $right;
	}

	/**
	 * Returns an honest integer ratio, retaining over-capacity diagnostics.
	 *
	 * @since 1.0.0
	 * @param int $numerator Count or unit-seconds.
	 * @param int $denominator Eligible count or available unit-seconds.
	 * @return int|null Basis points, or undefined for no denominator.
	 */
	public static function tqh_ratio( int $numerator, int $denominator ): ?int {
		return 0 < $denominator ? TQH_Money::tqh_mul_div_half_up( $numerator, 10000, $denominator ) : null;
	}

	/**
	 * Neutralizes spreadsheet formulas while retaining exact scalar text.
	 *
	 * @since 1.0.0
	 * @param mixed $value Safe report scalar.
	 * @return string Exportable cell.
	 */
	public static function tqh_cell( $value ): string {
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		$text = null === $value ? '' : (string) $value;
		return 1 === preg_match( '/^[\x00-\x20]*[=+@-]/', $text ) || 1 === preg_match( '/^[\t\r\n]/', $text ) ? "'" . $text : $text;
	}
}
