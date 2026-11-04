<?php
/**
 * Exact bounded types shared by the selected portability workflows.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps import authority and persistent values independent of browser coercion.
 *
 * @since 1.0.0
 */
final class TQH_Portability_Values {
	/**
	 * Requires the actual import manager captured before the unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Actor $actor Actual signed-in manager.
	 */
	public static function tqh_authority( TQH_Actor $actor ): void {
		TQH_Data::tqh_require( 'user' === $actor->tqh_kind() && 0 < $actor->tqh_user_id() && $actor->tqh_can( 'tqh_manage_imports' ) );
	}

	/**
	 * Refuses unknown or missing keys at a fixed input boundary.
	 *
	 * @since 1.0.0
	 * @param array $input Actual typed input.
	 * @param array $required Required literal field names.
	 * @param array $optional Optional literal field names. Default empty.
	 */
	public static function tqh_shape( array $input, array $required, array $optional = array() ): void {
		TQH_Data::tqh_require( array() === array_diff( $required, array_keys( $input ) ) && array() === array_diff( array_keys( $input ), array_merge( $required, $optional ) ) );
	}

	/**
	 * Validates a real integer without accepting numeric strings or floats.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual typed value.
	 * @param int   $minimum Optional. Inclusive minimum. Default zero.
	 * @param int   $maximum Optional. Inclusive maximum. Default PHP_INT_MAX.
	 * @return int Validated integer.
	 */
	public static function tqh_integer( mixed $value, int $minimum = 0, int $maximum = PHP_INT_MAX ): int {
		TQH_Data::tqh_require( is_int( $value ) && $minimum <= $value && $maximum >= $value );
		return $value;
	}

	/**
	 * Parses an explicit bounded native CSV/form whole number.
	 *
	 * @since 1.0.0
	 * @param mixed $value Submitted string.
	 * @param int   $minimum Optional. Inclusive minimum. Default zero.
	 * @param int   $maximum Optional. Inclusive maximum. Default PHP_INT_MAX.
	 * @return int Validated integer.
	 */
	public static function tqh_number( mixed $value, int $minimum = 0, int $maximum = PHP_INT_MAX ): int {
		TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '/^(0|[1-9][0-9]{0,17})$/D', $value ) );
		return self::tqh_integer( (int) $value, $minimum, $maximum );
	}

	/**
	 * Preserves bounded Unicode plain text and intentional multiline values.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual input string.
	 * @param int   $maximum Optional. Maximum characters. Default 200.
	 * @param bool  $multiline Optional. Whether line breaks matter. Default false.
	 * @return string Validated plain text.
	 */
	public static function tqh_text( mixed $value, int $maximum = 200, bool $multiline = false ): string {
		TQH_Data::tqh_require( is_string( $value ) && mb_check_encoding( $value, 'UTF-8' ) && $maximum >= mb_strlen( $value, 'UTF-8' ) && ! str_contains( $value, "\0" ) );
		return TQH_Guarded_Text::tqh_plain( $value, $multiline );
	}

	/**
	 * Requires a strict actual UTC timestamp, refusing normalized dates.
	 *
	 * @since 1.0.0
	 * @param mixed $value Exact Y-m-d H:i:s input.
	 * @return string Validated UTC timestamp.
	 */
	public static function tqh_instant( mixed $value ): string {
		TQH_Data::tqh_require( is_string( $value ) );
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
		TQH_Data::tqh_require( false !== $date && $date->format( 'Y-m-d H:i:s' ) === $value );
		return $value;
	}

	/**
	 * Reads all matching actual rows in deterministic bounded storage batches.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing consistent unit.
	 * @param string           $type Trusted fixed domain type.
	 * @param array            $filters Trusted fixed indexed filters.
	 * @return array Actual rows, never a transport projection.
	 */
	public static function tqh_rows( TQH_Unit_Of_Work $unit, string $type, array $filters = array() ): array {
		$rows   = array();
		$offset = 0;
		do {
			$page       = $unit->tqh_find_records( $type, $filters, 500, $offset );
			$rows       = array_merge( $rows, $page );
			$offset     = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
			$page_count = count( $page );
		} while ( 500 === $page_count );
		return $rows;
	}

	/**
	 * Resolves one exact current unarchived domain identity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param string           $type Trusted fixed type.
	 * @param int              $id Actual positive identity.
	 * @return array Actual current record.
	 */
	public static function tqh_record( TQH_Unit_Of_Work $unit, string $type, int $id ): array {
		$row = $unit->tqh_get_record( $type, self::tqh_integer( $id, 1 ) );
		TQH_Data::tqh_require( null !== $row && 0 === $row['archived'] );
		return $row;
	}
}
