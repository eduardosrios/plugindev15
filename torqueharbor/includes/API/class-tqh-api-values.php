<?php
/**
 * Pure bounded values for installation-owned protocols.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validates protocol input without WordPress callbacks inside guarded units.
 *
 * @since 1.0.0
 */
final class TQH_API_Values {

	/**
	 * Rejects missing and undeclared keys.
	 *
	 * @since 1.0.0
	 * @param array $value Actual typed input.
	 * @param array $required Required literal keys.
	 * @param array $optional Optional literal keys.
	 * @return void
	 */
	public static function tqh_shape( array $value, array $required, array $optional = array() ): void {
		TQH_Data::tqh_require( array() === array_diff( $required, array_keys( $value ) ) && array() === array_diff( array_keys( $value ), array_merge( $required, $optional ) ) );
	}

	/**
	 * Requires an actual bounded integer without implicit casts.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual input.
	 * @param int   $minimum Inclusive minimum.
	 * @param int   $maximum Inclusive maximum.
	 * @return int Validated integer.
	 */
	public static function tqh_integer( mixed $value, int $minimum = 0, int $maximum = PHP_INT_MAX ): int {
		TQH_Data::tqh_require( is_int( $value ) && $minimum <= $value && $maximum >= $value );
		return $value;
	}

	/**
	 * Validates bounded plain text with no interpreted markup.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual input.
	 * @param int   $maximum Maximum UTF8 bytes.
	 * @param bool  $required Whether empty text is refused.
	 * @return string Validated plain text.
	 */
	public static function tqh_text( mixed $value, int $maximum = 200, bool $required = true ): string {
		TQH_Data::tqh_require( is_string( $value ) && $maximum >= strlen( $value ) && ( ! $required || '' !== trim( $value ) ) && TQH_Guarded_Text::tqh_plain( $value ) === $value );
		return $value;
	}

	/**
	 * Validates an exact UTC instant and rejects normalized invalid dates.
	 *
	 * @since 1.0.0
	 * @param mixed $value Exact UTC date and time.
	 * @return string Validated Y-m-d H:i:s.
	 */
	public static function tqh_instant( mixed $value ): string {
		TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value ) );
		$time = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
		TQH_Data::tqh_require( false !== $time && $time->format( 'Y-m-d H:i:s' ) === $value );
		return $value;
	}

	/**
	 * Loads one current nonarchived record by a trusted fixed type.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual current read/write unit.
	 * @param string           $type Trusted internal record type.
	 * @param int              $id Actual positive identifier.
	 * @return array Actual record.
	 */
	public static function tqh_record( TQH_Unit_Of_Work $unit, string $type, int $id ): array {
		$row = $unit->tqh_get_record( $type, self::tqh_integer( $id, 1 ) );
		TQH_Data::tqh_require( null !== $row && 0 === $row['archived'] );
		return $row;
	}

	/**
	 * Reads every matching record in stable bounded storage pages.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual consistent unit.
	 * @param string           $type Trusted literal type.
	 * @param array            $filters Trusted fixed filters.
	 * @return array Complete matching rows.
	 */
	public static function tqh_rows( TQH_Unit_Of_Work $unit, string $type, array $filters = array() ): array {
		$rows   = array();
		$offset = 0;
		do {
			$page = $unit->tqh_find_records( $type, $filters, 500, $offset );
			array_push( $rows, ...$page );
			$count  = count( $page );
			$offset = TQH_Money::tqh_add( $offset, $count, PHP_INT_MAX );
		} while ( 500 === $count );
		return $rows;
	}
}
