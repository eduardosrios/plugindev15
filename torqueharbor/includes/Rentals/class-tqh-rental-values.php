<?php
/**
 * Pure typed rental boundaries and complete same-unit record scans.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps operational validation independent of WordPress callbacks.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Values {

	/**
	 * Requires an exact command shape without coercing API values.
	 *
	 * @since 1.0.0
	 * @param array $payload Actual typed input.
	 * @param array $required Required literal keys.
	 * @param array $optional Optional. Additional allowed keys. Default empty.
	 * @return void
	 */
	public static function tqh_shape( array $payload, array $required, array $optional = array() ): void {
		TQH_Data::tqh_require( array() === array_diff( $required, array_keys( $payload ) ) && array() === array_diff( array_keys( $payload ), array_merge( $required, $optional ) ) );
	}

	/**
	 * Requires a bounded actual integer.
	 *
	 * @since 1.0.0
	 * @param mixed $value Typed candidate.
	 * @param int   $minimum Optional. Lower bound. Default zero.
	 * @param int   $maximum Optional. Upper bound. Default PHP_INT_MAX.
	 * @return int Validated integer.
	 */
	public static function tqh_integer( mixed $value, int $minimum = 0, int $maximum = PHP_INT_MAX ): int {
		TQH_Data::tqh_require( is_int( $value ) && $minimum <= $value && $maximum >= $value );
		return $value;
	}

	/**
	 * Validates bounded Unicode plain text without platform filters.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual text candidate.
	 * @param int   $maximum Maximum Unicode characters.
	 * @param bool  $required Optional. Require nonempty text. Default false.
	 * @return string Plain text with retained line breaks.
	 */
	public static function tqh_text( mixed $value, int $maximum, bool $required = false ): string {
		TQH_Data::tqh_require( is_string( $value ) && mb_check_encoding( $value, 'UTF-8' ) && $maximum >= mb_strlen( $value, 'UTF-8' ) );
		$value = TQH_Guarded_Text::tqh_plain( $value, true );
		TQH_Data::tqh_require( ! $required || '' !== $value );
		return $value;
	}

	/**
	 * Requires an exact UTC observation, never silently normalized wall time.
	 *
	 * @since 1.0.0
	 * @param mixed $value UTC YYYY-MM-DD HH:MM:SS.
	 * @return string Exact validated UTC timestamp.
	 */
	public static function tqh_instant( mixed $value ): string {
		TQH_Data::tqh_require( is_string( $value ) );
		return TQH_Data::tqh_date( $value );
	}

	/**
	 * Resolves an active actual record of one server-fixed type.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual same-unit reader.
	 * @param string           $type Trusted fixed record type.
	 * @param int              $id Actual record identity.
	 * @return array Active current record.
	 */
	public static function tqh_active( TQH_Unit_Of_Work $unit, string $type, int $id ): array {
		self::tqh_integer( $id, 1 );
		$record = $unit->tqh_get_record( $type, $id );
		if ( null === $record || 0 !== $record['archived'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_rental_record', TQH_Guarded_Messages::tqh_get( 'The selected rental record is unavailable. Reload the current records.', 'torqueharbor' ) );
		}
		return $record;
	}

	/**
	 * Reads every matching record without an arbitrary first-page cutoff.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent reader.
	 * @param string           $type Trusted server-fixed type.
	 * @param array            $filters Supported storage filters.
	 * @return array Complete matching records in storage order.
	 */
	public static function tqh_records( TQH_Unit_Of_Work $unit, string $type, array $filters ): array {
		$result = array();
		$offset = 0;
		do {
			$page   = $unit->tqh_find_records( $type, $filters, 500, $offset );
			$count  = count( $page );
			$result = array_merge( $result, $page );
			$offset = TQH_Money::tqh_add( $offset, 500, PHP_INT_MAX );
		} while ( 500 === $count );
		return $result;
	}

	/**
	 * Requires actual rental management authority captured before the guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Actor $actor Actual trusted actor.
	 * @return void
	 */
	public static function tqh_manager( TQH_Actor $actor ): void {
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_rentals' ) );
	}

	/**
	 * Captures the canonical revision reference for a real record.
	 *
	 * @since 1.0.0
	 * @param array $record Actual typed storage record.
	 * @return array Exact type/id/revision tuple.
	 */
	public static function tqh_reference( array $record ): array {
		return array(
			'type'     => $record['type'],
			'id'       => $record['id'],
			'revision' => $record['revision'],
		);
	}
}
