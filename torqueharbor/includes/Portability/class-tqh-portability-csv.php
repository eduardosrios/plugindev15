<?php
/**
 * Bounded Unicode CSV parsing, explicit mapping and safe spreadsheet exports.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Parses quoted fields without executing formulas or accepting arbitrary schemas.
 *
 * @since 1.0.0
 */
final class TQH_Portability_CSV {
	/**
	 * Parses a bounded UTF8 document including quoted multiline fields.
	 *
	 * @since 1.0.0
	 * @param string $bytes Actual local uploaded CSV bytes.
	 * @param string $delimiter Exact comma, semicolon or tab.
	 * @return array Header and ordered row-number/value arrays.
	 */
	public static function tqh_parse( string $bytes, string $delimiter ): array {
		TQH_Data::tqh_require( in_array( $delimiter, array( ',', ';', "\t" ), true ) && 0 < strlen( $bytes ) && 1048576 >= strlen( $bytes ) && mb_check_encoding( $bytes, 'UTF-8' ) && ! str_contains( $bytes, "\0" ) );
		$bytes   = str_starts_with( $bytes, "\xEF\xBB\xBF" ) ? substr( $bytes, 3 ) : $bytes;
		$records = array();
		$row     = array();
		$field   = '';
		$quoted  = false;
		$closed  = false;
		$length  = strlen( $bytes );
		for ( $index = 0; $index < $length; ++$index ) {
			$character = $bytes[ $index ];
			if ( $quoted ) {
				if ( '"' === $character ) {
					if ( $index + 1 < $length && '"' === $bytes[ $index + 1 ] ) {
						$field .= '"';
						++$index;
					} else {
						$quoted = false;
						$closed = true;
					}
				} else {
					$field .= $character;
				}
			} elseif ( '"' === $character ) {
				TQH_Data::tqh_require( '' === $field && ! $closed );
				$quoted = true;
			} elseif ( $delimiter === $character || "\r" === $character || "\n" === $character ) {
				$row[]  = $field;
				$field  = '';
				$closed = false;
				TQH_Data::tqh_require( 64 >= count( $row ) );
				if ( $delimiter !== $character ) {
					if ( "\r" === $character && $index + 1 < $length && "\n" === $bytes[ $index + 1 ] ) {
						++$index;
					}
					if ( array( '' ) !== $row ) {
						$records[] = $row;
						TQH_Data::tqh_require( 201 >= count( $records ) );
					}
					$row = array();
				}
			} else {
				TQH_Data::tqh_require( ! $closed );
				$field .= $character;
			}
			TQH_Data::tqh_require( 30000 >= strlen( $field ) );
		}
		TQH_Data::tqh_require( ! $quoted );
		if ( array() !== $row || '' !== $field || $closed ) {
			$row[]     = $field;
			$records[] = $row;
		}
		TQH_Data::tqh_require( 2 <= count( $records ) && 201 >= count( $records ) );
		$headers = array_shift( $records );
		TQH_Data::tqh_require( 0 < count( $headers ) && 64 >= count( $headers ) );
		foreach ( $headers as $header ) {
			TQH_Data::tqh_require( '' !== trim( $header ) && 200 >= mb_strlen( $header ) );
		}
		$rows = array();
		foreach ( $records as $number => $values ) {
			$rows[] = array(
				'row_number'  => $number + 2,
				'values'      => $values,
				'shape_valid' => count( $values ) === count( $headers ),
			);
		}
		return array(
			'headers' => $headers,
			'rows'    => $rows,
		);
	}

	/**
	 * Defines only the selected actual contact or appointment CSV fields.
	 *
	 * @since 1.0.0
	 * @param string $kind Fixed contacts or appointments.
	 * @return array Literal field names with translatable customer labels.
	 */
	public static function tqh_fields( string $kind ): array {
		if ( 'contacts' === $kind ) {
			return array(
				'name'              => TQH_Guarded_Messages::tqh_get( 'Name', 'torqueharbor' ),
				'email'             => TQH_Guarded_Messages::tqh_get( 'Email', 'torqueharbor' ),
				'phone'             => TQH_Guarded_Messages::tqh_get( 'Phone', 'torqueharbor' ),
				'company'           => TQH_Guarded_Messages::tqh_get( 'Company', 'torqueharbor' ),
				'billing_address'   => TQH_Guarded_Messages::tqh_get( 'Billing address', 'torqueharbor' ),
				'consent_marketing' => TQH_Guarded_Messages::tqh_get( 'Marketing consent: true or false', 'torqueharbor' ),
			);
		}
		TQH_Data::tqh_require( 'appointments' === $kind );
		return array(
			'service_id'        => TQH_Guarded_Messages::tqh_get( 'Service ID', 'torqueharbor' ),
			'customer_id'       => TQH_Guarded_Messages::tqh_get( 'Customer ID', 'torqueharbor' ),
			'vehicle_id'        => TQH_Guarded_Messages::tqh_get( 'Vehicle ID', 'torqueharbor' ),
			'location_id'       => TQH_Guarded_Messages::tqh_get( 'Location ID', 'torqueharbor' ),
			'staff_id'          => TQH_Guarded_Messages::tqh_get( 'Staff resource ID', 'torqueharbor' ),
			'start_at'          => TQH_Guarded_Messages::tqh_get( 'Start in UTC: YYYY-MM-DD HH:MM:SS', 'torqueharbor' ),
			'participant_count' => TQH_Guarded_Messages::tqh_get( 'Participants', 'torqueharbor' ),
			'symptoms'          => TQH_Guarded_Messages::tqh_get( 'Symptoms', 'torqueharbor' ),
			'payment_amount'    => TQH_Guarded_Messages::tqh_get( 'Actually collected offline amount', 'torqueharbor' ),
			'payment_currency'  => TQH_Guarded_Messages::tqh_get( 'Payment currency', 'torqueharbor' ),
			'payment_method'    => TQH_Guarded_Messages::tqh_get( 'Payment method: cash, bank or outside', 'torqueharbor' ),
			'payment_reference' => TQH_Guarded_Messages::tqh_get( 'Payment reference', 'torqueharbor' ),
		);
	}

	/**
	 * Validates explicit mapping without trusting column headings as commands.
	 *
	 * @since 1.0.0
	 * @param string $kind Fixed contacts or appointments.
	 * @param array  $mapping Literal field to zero-based column.
	 * @param int    $columns Actual header count.
	 * @return array Validated exact mapping.
	 */
	public static function tqh_mapping( string $kind, array $mapping, int $columns ): array {
		$required = 'contacts' === $kind ? array( 'name', 'email' ) : array( 'service_id', 'customer_id', 'vehicle_id', 'location_id', 'start_at' );
		TQH_Data::tqh_require( array() === array_diff( $required, array_keys( $mapping ) ) && array() === array_diff( array_keys( $mapping ), array_keys( self::tqh_fields( $kind ) ) ) && count( $mapping ) === count( array_unique( $mapping, SORT_REGULAR ) ) );
		foreach ( $mapping as $index ) {
			TQH_Portability_Values::tqh_integer( $index, 0, $columns - 1 );
		}
		return $mapping;
	}

	/**
	 * Extracts one mapped actual row, leaving semantic validation to its domain.
	 *
	 * @since 1.0.0
	 * @param array $row Parsed row with shape_valid and values.
	 * @param array $mapping Validated field-to-column map.
	 * @return array Exact mapped strings.
	 */
	public static function tqh_map( array $row, array $mapping ): array {
		TQH_Data::tqh_require( true === $row['shape_valid'] );
		$result = array();
		foreach ( $mapping as $field => $index ) {
			$result[ $field ] = $row['values'][ $index ];
		}
		return $result;
	}

	/**
	 * Writes useful fixed columns, neutralizing spreadsheet formula injection.
	 *
	 * @since 1.0.0
	 * @param array  $headers Ordered literal customer column labels.
	 * @param array  $rows Ordered scalar row arrays.
	 * @param string $delimiter Exact comma, semicolon or tab.
	 * @return string UTF8 CSV with CRLF and safely quoted values.
	 */
	public static function tqh_write( array $headers, array $rows, string $delimiter ): string {
		TQH_Data::tqh_require( in_array( $delimiter, array( ',', ';', "\t" ), true ) && 5000 >= count( $rows ) );
		$result = '';
		foreach ( array_merge( array( $headers ), $rows ) as $row ) {
			$fields = array();
			foreach ( $row as $value ) {
				TQH_Data::tqh_require( is_string( $value ) || is_int( $value ) || is_bool( $value ) || null === $value );
				$text = is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value;
				if ( 1 === preg_match( '/^[\s\x00-\x1F]*[=+@-]/u', $text ) || 1 === preg_match( '/^[\t\r\n]/', $text ) ) {
					$text = "'" . $text;
				}
				$fields[] = '"' . str_replace( '"', '""', $text ) . '"';
			}
			$result .= implode( $delimiter, $fields ) . "\r\n";
		}
		return $result;
	}
}
