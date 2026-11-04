<?php
/**
 * Minimal privacy-scoped UTF8 iCalendar writer and local QR encoder.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Generates local event data without an external calendar or QR service.
 *
 * @since 1.0.0
 */
final class TQH_ICalendar {

	/**
	 * Escapes text and folds at 75 octets without splitting UTF8 characters.
	 *
	 * @since 1.0.0
	 * @param string $name Trusted literal property name.
	 * @param string $value Plain UTF8 property value.
	 * @param bool   $text Whether RFC text escaping applies.
	 * @return string CRLF terminated folded content line.
	 */
	public static function tqh_line( string $name, string $value, bool $text = true ): string {
		TQH_Data::tqh_require( 1 === preg_match( '/^[A-Z0-9;=-]+$/D', $name ) && 1 === preg_match( '//u', $value ) );
		if ( $text ) {
			$value = str_replace( array( '\\', "\r\n", "\r", "\n", ';', ',' ), array( '\\\\', '\\n', '\\n', '\\n', '\\;', '\\,' ), $value );
		} else {
			TQH_Data::tqh_require( ! str_contains( $value, "\r" ) && ! str_contains( $value, "\n" ) );
		}
		$line   = $name . ':' . $value;
		$result = '';
		$length = strlen( $line );
		while ( 75 < $length ) {
			$part    = mb_strcut( $line, 0, 75, 'UTF-8' );
			$result .= $part . "\r\n";
			$line    = ' ' . substr( $line, strlen( $part ) );
			$length  = strlen( $line );
		}
		return $result . $line . "\r\n";
	}

	/**
	 * Writes exact authorized event projections with stable UID/revision.
	 *
	 * @since 1.0.0
	 * @param array $events Trusted minimal event DTOs.
	 * @return string Actual complete iCalendar bytes.
	 */
	public static function tqh_write( array $events ): string {
		$result = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//TorqueHarbor//Local Calendar 1.0//EN\r\nCALSCALE:GREGORIAN\r\nMETHOD:PUBLISH\r\n";
		foreach ( $events as $event ) {
			$result .= "BEGIN:VEVENT\r\n";
			foreach ( array(
				'UID'      => $event['uid'],
				'SEQUENCE' => (string) $event['revision'],
				'DTSTAMP'  => self::tqh_stamp( $event['updated_at'] ),
				'DTSTART'  => self::tqh_stamp( $event['start_at'] ),
				'DTEND'    => self::tqh_stamp( $event['end_at'] ),
				'STATUS'   => $event['status'],
			) as $name => $value ) {
				$result .= self::tqh_line( $name, $value, false );
			}
			$result .= self::tqh_line( 'SUMMARY', $event['summary'] );
			$result .= self::tqh_line( 'DESCRIPTION', $event['description'] );
			if ( '' !== $event['location'] ) {
				$result .= self::tqh_line( 'LOCATION', $event['location'] );
			}
			$result .= "CLASS:PRIVATE\r\nTRANSP:OPAQUE\r\nEND:VEVENT\r\n";
		}
		return $result . "END:VCALENDAR\r\n";
	}

	/**
	 * Produces a local PNG containing the exact individual ICS bytes.
	 *
	 * @since 1.0.0
	 * @param string $ics Exact authorized individual ICS, never a token URL.
	 * @return string PNG bytes.
	 */
	public static function tqh_qr( string $ics ): string {
		TQH_Data::tqh_require( 0 < strlen( $ics ) && 2000 >= strlen( $ics ) && 1 === substr_count( $ics, 'BEGIN:VEVENT' ) );
		$writer = new TorqueHarborCalendarVendor\BaconQrCode\Writer( new TorqueHarborCalendarVendor\BaconQrCode\Renderer\GDLibRenderer( 1024 ) );
		return $writer->writeString( $ics, 'UTF-8' );
	}

	/**
	 * Converts an exact validated UTC instant to the UTC calendar representation.
	 *
	 * @since 1.0.0
	 * @param string $value Exact UTC Y-m-d H:i:s.
	 * @return string UTC iCalendar timestamp.
	 */
	private static function tqh_stamp( string $value ): string {
		TQH_API_Values::tqh_instant( $value );
		return str_replace( array( '-', ':', ' ' ), array( '', '', 'T' ), $value ) . 'Z';
	}
}
