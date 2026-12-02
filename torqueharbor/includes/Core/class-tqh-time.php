<?php
/**
 * WordPress date preferences for human labels outside guarded domain reads.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps saved display formats separate from UTC and local machine values.
 *
 * @since 1.0.0
 */
final class TQH_Time {
	/**
	 * Formats a validated UTC instant in its explicit presentation timezone.
	 *
	 * Call only after a domain snapshot has closed: WordPress option and date
	 * filters are presentation callbacks, never guarded-unit operations.
	 *
	 * @since 1.0.0
	 * @param string $utc Exact persisted UTC instant.
	 * @param string $timezone Actual selected IANA timezone.
	 * @param bool   $time_only Optional. Omit the date for a time picker. Default false.
	 * @return string Saved WordPress format with an explicit numeric UTC offset.
	 */
	public static function tqh_label( string $utc, string $timezone, bool $time_only = false ): string {
		$instant = TQH_Catalog_Selection::tqh_instant( $utc );
		$date    = get_option( 'date_format', 'F j, Y' );
		$time    = get_option( 'time_format', 'g:i a' );
		$date    = is_string( $date ) && '' !== $date ? $date : 'F j, Y';
		$time    = is_string( $time ) && '' !== $time ? $time : 'g:i a';
		$format  = ( $time_only ? '' : $date . ' ' ) . $time . ' P';
		return (string) wp_date( $format, $instant->getTimestamp(), new DateTimeZone( $timezone ) );
	}

	/**
	 * Formats a calendar day heading without changing its machine date key.
	 *
	 * @since 1.0.0
	 * @param string $day Exact calendar date in YYYY-MM-DD form.
	 * @return string Saved WordPress date format for that calendar day.
	 */
	public static function tqh_day( string $day ): string {
		$instant = TQH_Catalog_Selection::tqh_instant( $day . ' 12:00:00' );
		$format  = get_option( 'date_format', 'F j, Y' );
		$format  = is_string( $format ) && '' !== $format ? $format : 'F j, Y';
		return (string) wp_date( $format, $instant->getTimestamp(), new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Adds presentation labels after an actual read snapshot has completed.
	 *
	 * All original UTC and local fields retain their exact values.
	 *
	 * @since 1.0.0
	 * @param array  $rows Actual appointment or available-slot DTOs.
	 * @param string $timezone Actual effective IANA presentation timezone.
	 * @return array Same rows with separate human labels.
	 */
	public static function tqh_labels( array $rows, string $timezone ): array {
		foreach ( $rows as &$row ) {
			$row['display_start']      = self::tqh_label( $row['start_at'], $timezone );
			$row['display_end']        = self::tqh_label( $row['end_at'], $timezone );
			$row['display_time_start'] = self::tqh_label( $row['start_at'], $timezone, true );
		}
		unset( $row );
		return $rows;
	}
}
