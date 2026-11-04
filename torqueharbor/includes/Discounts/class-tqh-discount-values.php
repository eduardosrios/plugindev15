<?php
/**
 * Fixed discount identities, validation and financial input reconstruction.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps every discount decision typed and independent of WordPress callbacks.
 *
 * @since 1.0.0
 */
final class TQH_Discount_Values {
	/**
	 * Compares typed persisted facts without relying on associative insertion order.
	 *
	 * @since 1.0.0
	 * @param mixed $left Actual typed snapshot facts.
	 * @param mixed $right Actual typed current facts.
	 * @return bool Exact canonical equality; list order and scalar types are preserved.
	 */
	public static function tqh_same( mixed $left, mixed $right ): bool {
		return hash_equals( TQH_Data::tqh_json( $left ), TQH_Data::tqh_json( $right ) );
	}

	/**
	 * Rejects absent and unknown command fields without coercion.
	 *
	 * @since 1.0.0
	 * @param array $input Actual typed command.
	 * @param array $keys Exact required field names.
	 */
	public static function tqh_shape( array $input, array $keys ): void {
		TQH_Data::tqh_require( ! array_diff( array_keys( $input ), $keys ) && ! array_diff( $keys, array_keys( $input ) ) );
	}

	/**
	 * Validates a bounded unsigned integer without numeric-string conversion.
	 *
	 * @since 1.0.0
	 * @param mixed $value Typed candidate.
	 * @param int   $minimum Optional. Inclusive minimum. Default zero.
	 * @param int   $maximum Optional. Inclusive maximum. Default maximum money.
	 * @return int Exact original integer.
	 */
	public static function tqh_int( mixed $value, int $minimum = 0, int $maximum = TQH_Money::TQH_MAX_AMOUNT ): int {
		TQH_Data::tqh_require( is_int( $value ) && $minimum <= $value && $maximum >= $value );
		return $value;
	}

	/**
	 * Validates bounded Unicode plain text with a useful required-field decision.
	 *
	 * @since 1.0.0
	 * @param mixed $value Original text.
	 * @param int   $maximum Inclusive byte bound.
	 * @param bool  $required Optional. Require nonempty clean content. Default true.
	 * @return string Plain validated text.
	 */
	public static function tqh_text( mixed $value, int $maximum, bool $required = true ): string {
		TQH_Data::tqh_require( is_string( $value ) && mb_check_encoding( $value, 'UTF-8' ) && $maximum >= strlen( $value ) );
		$value = TQH_Guarded_Text::tqh_plain( $value, true );
		TQH_Data::tqh_require( ! $required || '' !== trim( $value ) );
		return $value;
	}

	/**
	 * Requires a real UTC date/time or an explicitly absent bound.
	 *
	 * @since 1.0.0
	 * @param mixed $value Nullable exact UTC string.
	 * @return string|null Validated bound.
	 */
	public static function tqh_date( mixed $value ): ?string {
		if ( null === $value ) {
			return null;
		}
		TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value ) );
		$instant = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
		TQH_Data::tqh_require( false !== $instant && $instant->format( 'Y-m-d H:i:s' ) === $value );
		return $value;
	}

	/**
	 * Checks current active linked definitions and canonicalizes their identities.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual consistent unit.
	 * @param string           $type Fixed trusted record type.
	 * @param mixed            $ids Typed selected identities.
	 * @return array Sorted unique positive identities.
	 */
	public static function tqh_ids( TQH_Unit_Of_Work $unit, string $type, mixed $ids ): array {
		TQH_Data::tqh_require( is_array( $ids ) && array_is_list( $ids ) && 500 >= count( $ids ) );
		foreach ( $ids as $id ) {
			$row = $unit->tqh_get_record( $type, self::tqh_int( $id, 1, PHP_INT_MAX ) );
			TQH_Data::tqh_require( null !== $row && 0 === $row['archived'] && 'active' === $row['status'] );
		}
		TQH_Data::tqh_require( count( array_unique( $ids ) ) === count( $ids ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * Reads bounded pages for filtering within the same strict snapshot or guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Same current unit.
	 * @param string           $type Fixed server record type.
	 * @param array            $filters Indexed allowlisted predicates.
	 * @return array Matching current records.
	 */
	public static function tqh_rows( TQH_Unit_Of_Work $unit, string $type, array $filters ): array {
		$result = array();
		$offset = 0;
		do {
			$rows   = $unit->tqh_find_records( $type, $filters, 100, $offset );
			$result = array_merge( $result, $rows );
			$count  = count( $rows );
			$offset = TQH_Money::tqh_add( $offset, $count, PHP_INT_MAX );
		} while ( 100 === $count );
		return $result;
	}

	/**
	 * Reconstructs original shared-math inputs without applying tax twice.
	 *
	 * @since 1.0.0
	 * @param array $pricing Actual authoritative Quote_Math output.
	 * @return array Server financial input rows preserving previous discounts.
	 */
	public static function tqh_lines( array $pricing ): array {
		TQH_Data::tqh_require( is_array( $pricing['lines'] ?? null ) && array_is_list( $pricing['lines'] ) );
		$lines = array();
		foreach ( $pricing['lines'] as $line ) {
			$lines[] = array(
				'id'                => $line['id'],
				'label'             => $line['label'],
				'amount_minor'      => $line['subtotal_minor'],
				'discount_minor'    => $line['discount_minor'],
				'discount_eligible' => $line['discount_eligible'],
				'tax_mode'          => $line['tax_mode'],
				'taxes'             => $line['taxes'],
			);
		}
		return $lines;
	}

	/**
	 * Returns remaining eligible price, excluding security and other liabilities.
	 *
	 * @since 1.0.0
	 * @param array $lines Trusted shared-math input rows.
	 * @return int Exact eligible amount after existing discounts.
	 */
	public static function tqh_eligible( array $lines ): int {
		$total = 0;
		foreach ( $lines as $line ) {
			if ( $line['discount_eligible'] ) {
				$total = TQH_Money::tqh_add( $total, $line['amount_minor'] - $line['discount_minor'] );
			}
		}
		return $total;
	}

	/**
	 * Computes one configured reduction using the existing exact money arithmetic.
	 *
	 * @since 1.0.0
	 * @param string $kind Fixed fixed or percent policy.
	 * @param int    $value Minor amount or basis points.
	 * @param int    $eligible Current eligible amount.
	 * @return int Capped nonnegative reduction.
	 */
	public static function tqh_amount( string $kind, int $value, int $eligible ): int {
		TQH_Data::tqh_require( in_array( $kind, array( 'fixed', 'percent' ), true ) );
		self::tqh_int( $value, 0, 'percent' === $kind ? 10000 : TQH_Money::TQH_MAX_AMOUNT );
		return min( $eligible, 'percent' === $kind ? TQH_Money::tqh_mul_div_half_up( $eligible, $value, 10000 ) : $value );
	}
}
