<?php
/**
 * Checked integer money, rational rounding and deterministic allocation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shares one exact arithmetic implementation with financial consumers.
 *
 * @since 1.0.0
 */
final class TQH_Money {
	/**
	 * Hard monetary bound below the largest exactly representable JSON integer.
	 *
	 * @var int
	 */
	public const TQH_MAX_AMOUNT = 9000000000000000;

	/**
	 * Requires a real nonnegative integer within an explicit bound.
	 *
	 * @since 1.0.0
	 * @param mixed $value Candidate integer, never a silently coerced float.
	 * @param int   $limit Optional. Upper bound. Default monetary bound.
	 * @return int Validated integer.
	 * @throws TQH_Domain_Exception When shape or bounds are invalid.
	 */
	public static function tqh_integer( $value, $limit = self::TQH_MAX_AMOUNT ): int {
		if ( ! is_int( $value ) || ! is_int( $limit ) || 0 > $value || 0 > $limit || $limit < $value ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_money_bounds', TQH_Guarded_Messages::tqh_get( 'The amount or quantity exceeds the supported limits.', 'torqueharbor' ) );
		}
		return $value;
	}

	/**
	 * Adds only after proving the result fits its configured bound.
	 *
	 * @since 1.0.0
	 * @param int $first First nonnegative operand.
	 * @param int $second Second nonnegative operand.
	 * @param int $limit Optional. Upper result bound. Default monetary bound.
	 * @return int Exact bounded sum.
	 * @throws TQH_Domain_Exception When the result would overflow its bound.
	 */
	public static function tqh_add( $first, $second, $limit = self::TQH_MAX_AMOUNT ): int {
		self::tqh_integer( $first, $limit );
		self::tqh_integer( $second, $limit );
		if ( $first > $limit - $second ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_money_overflow', TQH_Guarded_Messages::tqh_get( 'The calculated amount exceeds the configured limit.', 'torqueharbor' ) );
		}
		return $first + $second;
	}

	/**
	 * Multiplies only after checking the division-based overflow bound.
	 *
	 * @since 1.0.0
	 * @param int $amount Nonnegative amount.
	 * @param int $quantity Nonnegative integer multiplier.
	 * @param int $limit Optional. Upper result bound. Default monetary bound.
	 * @return int Exact bounded product.
	 * @throws TQH_Domain_Exception When multiplication would exceed the bound.
	 */
	public static function tqh_multiply( $amount, $quantity, $limit = self::TQH_MAX_AMOUNT ): int {
		self::tqh_integer( $amount, PHP_INT_MAX );
		self::tqh_integer( $quantity, PHP_INT_MAX );
		self::tqh_integer( $limit, PHP_INT_MAX );
		if ( 0 < $quantity && $amount > intdiv( $limit, $quantity ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_money_overflow', TQH_Guarded_Messages::tqh_get( 'The calculated amount exceeds the configured limit.', 'torqueharbor' ) );
		}
		return $amount * $quantity;
	}

	/**
	 * Computes floor(a*b/d) and its remainder without forming a*b.
	 *
	 * Binary quotient/remainder accumulation proves each addition before it is
	 * performed. Remainders use subtraction-based carry checks, so even a*b
	 * larger than PHP_INT_MAX is handled exactly when the final quotient fits.
	 *
	 * @since 1.0.0
	 * @param int $amount First nonnegative factor.
	 * @param int $multiplier Second nonnegative factor.
	 * @param int $denominator Positive divisor.
	 * @param int $limit Optional. Upper quotient bound. Default monetary bound.
	 * @return array{quotient:int,remainder:int} Exact quotient and remainder.
	 * @throws TQH_Domain_Exception When inputs or quotient bounds are invalid.
	 */
	public static function tqh_divide_product( $amount, $multiplier, $denominator, $limit = self::TQH_MAX_AMOUNT ): array {
		self::tqh_integer( $amount, PHP_INT_MAX );
		self::tqh_integer( $multiplier, PHP_INT_MAX );
		self::tqh_integer( $limit, PHP_INT_MAX );
		if ( ! is_int( $denominator ) || 1 > $denominator ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_money_ratio', TQH_Guarded_Messages::tqh_get( 'The price calculation needs a positive denominator and a valid limit.', 'torqueharbor' ) );
		}
		$quotient       = 0;
		$remainder      = 0;
		$part_quotient  = intdiv( $amount, $denominator );
		$part_remainder = $amount % $denominator;
		while ( 0 < $multiplier ) {
			if ( 1 === $multiplier % 2 ) {
				$quotient = self::tqh_add( $quotient, $part_quotient, $limit );
				if ( $remainder >= $denominator - $part_remainder ) {
					$remainder -= $denominator - $part_remainder;
					$quotient   = self::tqh_add( $quotient, 1, $limit );
				} else {
					$remainder += $part_remainder;
				}
			}
			$multiplier = intdiv( $multiplier, 2 );
			if ( 0 < $multiplier ) {
				$part_quotient = self::tqh_add( $part_quotient, $part_quotient, $limit );
				if ( $part_remainder >= $denominator - $part_remainder ) {
					$part_remainder -= $denominator - $part_remainder;
					$part_quotient   = self::tqh_add( $part_quotient, 1, $limit );
				} else {
					$part_remainder += $part_remainder;
				}
			}
		}
		return array(
			'quotient'  => $quotient,
			'remainder' => $remainder,
		);
	}

	/**
	 * Rounds a nonnegative rational product half up exactly once.
	 *
	 * @since 1.0.0
	 * @param int $amount First factor.
	 * @param int $multiplier Second factor.
	 * @param int $denominator Positive divisor.
	 * @param int $limit Optional. Upper rounded bound. Default monetary bound.
	 * @return int Exactly rounded minor-unit amount.
	 * @throws TQH_Domain_Exception When the result exceeds its bound.
	 */
	public static function tqh_mul_div_half_up( $amount, $multiplier, $denominator, $limit = self::TQH_MAX_AMOUNT ): int {
		$result    = self::tqh_divide_product( $amount, $multiplier, $denominator, $limit );
		$threshold = intdiv( $denominator, 2 ) + $denominator % 2;
		return $result['remainder'] >= $threshold ? self::tqh_add( $result['quotient'], 1, $limit ) : $result['quotient'];
	}

	/**
	 * Allocates an exact total by largest remainder with stable identifier ties.
	 *
	 * @since 1.0.0
	 * @param int   $total Nonnegative amount to distribute.
	 * @param array $weights Unique nonnumeric string identifiers and integer weights.
	 * @return array<string,int> Allocations summing exactly to the requested total.
	 * @throws TQH_Domain_Exception When weights are invalid or all are zero for a nonzero total.
	 */
	public static function tqh_apportion( $total, array $weights ): array {
		self::tqh_integer( $total );
		$sum = 0;
		foreach ( $weights as $id => $weight ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[A-Za-z0-9:_-]{1,128}$/D', $id ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_money_line_id', TQH_Guarded_Messages::tqh_get( 'Each price line needs a unique stable identifier.', 'torqueharbor' ) );
			}
			$sum = self::tqh_add( $sum, self::tqh_integer( $weight, PHP_INT_MAX ), PHP_INT_MAX );
		}
		if ( 0 === $sum && 0 < $total ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_money_weights', TQH_Guarded_Messages::tqh_get( 'A nonzero amount cannot be distributed over empty price lines.', 'torqueharbor' ) );
		}
		$allocated = array();
		$ranking   = array();
		$assigned  = 0;
		foreach ( $weights as $id => $weight ) {
			$part             = 0 === $sum ? array(
				'quotient'  => 0,
				'remainder' => 0,
			) : self::tqh_divide_product( $total, $weight, $sum );
			$allocated[ $id ] = $part['quotient'];
			$assigned         = self::tqh_add( $assigned, $part['quotient'] );
			$ranking[]        = array(
				'id'        => $id,
				'remainder' => $part['remainder'],
			);
		}
		usort(
			$ranking,
			static function ( $first, $second ) {
				return $first['remainder'] === $second['remainder'] ? strcmp( $first['id'], $second['id'] ) : $second['remainder'] <=> $first['remainder'];
			}
		);
		$remaining = $total - $assigned;
		if ( count( $ranking ) < $remaining ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_money_distribution', TQH_Guarded_Messages::tqh_get( 'The price allocation could not be completed safely.', 'torqueharbor' ) );
		}
		for ( $index = 0; $index < $remaining; ++$index ) {
			$id               = $ranking[ $index ]['id'];
			$allocated[ $id ] = self::tqh_add( $allocated[ $id ], 1 );
		}
		return $allocated;
	}

	/**
	 * Parses a decimal amount without locale guessing, exponent syntax or floats.
	 *
	 * @since 1.0.0
	 * @param string $decimal Canonical nonnegative decimal using a period separator.
	 * @param int    $exponent Authoritative currency exponent.
	 * @param int    $limit Optional. Amount bound. Default monetary bound.
	 * @return int Exact minor-unit amount.
	 * @throws TQH_Domain_Exception When the decimal or precision is invalid.
	 */
	public static function tqh_from_decimal( $decimal, $exponent, $limit = self::TQH_MAX_AMOUNT ): int {
		if ( ! is_string( $decimal ) || ! is_int( $exponent ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_money_decimal', TQH_Guarded_Messages::tqh_get( 'Enter a decimal string and a whole-number currency precision.', 'torqueharbor' ) );
		}
		if ( 0 > $exponent || 4 < $exponent || 1 !== preg_match( '/^(0|[1-9][0-9]{0,15})' . ( 0 < $exponent ? '(?:\.([0-9]{1,' . $exponent . '}))?' : '' ) . '$/D', $decimal, $parts ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_money_decimal', TQH_Guarded_Messages::tqh_get( 'Enter a nonnegative price using the currency decimal precision and a period separator.', 'torqueharbor' ) );
		}
		$scale = 1;
		for ( $index = 0; $index < $exponent; ++$index ) {
			$scale *= 10;
		}
		$whole = filter_var( $parts[1], FILTER_VALIDATE_INT );
		if ( false === $whole ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_money_decimal', TQH_Guarded_Messages::tqh_get( 'The price exceeds the supported limit.', 'torqueharbor' ) );
		}
		$fraction = 0 === $exponent ? 0 : (int) str_pad( isset( $parts[2] ) ? $parts[2] : '', $exponent, '0' );
		return self::tqh_add( self::tqh_multiply( $whole, $scale, $limit ), $fraction, $limit );
	}

	/**
	 * Formats exact money for an editable decimal field, without floating point.
	 *
	 * @since 1.0.0
	 * @param int $amount Nonnegative minor-unit amount.
	 * @param int $exponent Authoritative currency exponent.
	 * @return string Canonical decimal representation.
	 * @throws TQH_Domain_Exception When the amount/exponent is invalid.
	 */
	public static function tqh_to_decimal( $amount, $exponent ): string {
		self::tqh_integer( $amount );
		if ( ! is_int( $exponent ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_money_exponent', TQH_Guarded_Messages::tqh_get( 'The currency decimal precision is unavailable.', 'torqueharbor' ) );
		}
		if ( 0 > $exponent || 4 < $exponent ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_money_exponent', TQH_Guarded_Messages::tqh_get( 'The currency decimal precision is unavailable.', 'torqueharbor' ) );
		}
		$scale = 1;
		for ( $index = 0; $index < $exponent; ++$index ) {
			$scale *= 10;
		}
		return 0 === $exponent ? (string) $amount : intdiv( $amount, $scale ) . '.' . str_pad( (string) ( $amount % $scale ), $exponent, '0', STR_PAD_LEFT );
	}
}
