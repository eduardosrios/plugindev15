<?php
/**
 * Strict maintenance configuration and deterministic threshold calculations.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Calculates dates and integer usage without WordPress callbacks or I/O.
 *
 * @since 1.0.0
 */
final class TQH_Maintenance_Values {

	/**
	 * Validates an exact payload shape.
	 *
	 * @since 1.0.0
	 * @param array $value Supplied associative values.
	 * @param array $keys Required keys.
	 */
	public static function tqh_shape( array $value, array $keys ): void {
		TQH_Data::tqh_require( count( $value ) === count( $keys ) && ! array_diff( array_keys( $value ), $keys ) );
	}

	/**
	 * Validates a bounded plain label or note before storage.
	 *
	 * @since 1.0.0
	 * @param mixed $value Candidate text.
	 * @param int   $maximum Maximum character count.
	 * @param bool  $multiline Optional. Whether empty multiline notes are accepted. Default false.
	 * @return string Plain text.
	 */
	public static function tqh_text( $value, int $maximum, bool $multiline = false ): string {
		TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '//u', $value ) && mb_strlen( $value ) <= $maximum && ! str_contains( $value, "\0" ) );
		$value = TQH_Guarded_Text::tqh_plain( $value, $multiline );
		TQH_Data::tqh_require( $multiline || '' !== $value );
		return $value;
	}

	/**
	 * Validates an integer rather than coercing strings, floats or booleans.
	 *
	 * @since 1.0.0
	 * @param mixed $value Candidate integer.
	 * @param int   $minimum Lower bound.
	 * @param int   $maximum Upper bound.
	 * @return int Validated value.
	 */
	public static function tqh_integer( $value, int $minimum = 0, int $maximum = PHP_INT_MAX ): int {
		TQH_Data::tqh_require( is_int( $value ) && $minimum <= $value && $maximum >= $value );
		return $value;
	}

	/**
	 * Parses a nonnullable exact UTC instant.
	 *
	 * @since 1.0.0
	 * @param mixed $value Strict UTC database timestamp.
	 * @return DateTimeImmutable Parsed timestamp.
	 */
	public static function tqh_instant( $value ): DateTimeImmutable {
		TQH_Data::tqh_require( is_string( $value ) );
		TQH_Data::tqh_date( $value );
		return new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Validates an exact maintenance configuration, including recurrence prerequisites.
	 *
	 * @since 1.0.0
	 * @param array $config Submitted configuration.
	 * @return array Uncoerced validated configuration.
	 */
	public static function tqh_config( array $config ): array {
		self::tqh_shape( $config, array( 'enabled', 'block_rentals', 'notify_owner', 'notify_days_before', 'timezone', 'date_due_on', 'date_repeat_days', 'elapsed_seconds', 'baseline_at', 'odometer_due_milli', 'odometer_interval_milli', 'engine_due_milli', 'engine_interval_milli' ) );
		foreach ( array( 'enabled', 'block_rentals', 'notify_owner' ) as $key ) {
			TQH_Data::tqh_require( is_bool( $config[ $key ] ) );
		}
		self::tqh_integer( $config['notify_days_before'], 0, 365 );
		self::tqh_integer( $config['date_repeat_days'], 0, 36500 );
		self::tqh_integer( $config['elapsed_seconds'], 0, 3153600000 );
		TQH_Data::tqh_require( is_string( $config['timezone'] ) && in_array( $config['timezone'], DateTimeZone::listIdentifiers(), true ) );
		if ( null !== $config['date_due_on'] ) {
			TQH_Data::tqh_require( is_string( $config['date_due_on'] ) );
			$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $config['date_due_on'], new DateTimeZone( $config['timezone'] ) );
			TQH_Data::tqh_require( false !== $date && $date->format( 'Y-m-d' ) === $config['date_due_on'] );
		}
		if ( null !== $config['baseline_at'] ) {
			self::tqh_instant( $config['baseline_at'] );
		}
		TQH_Data::tqh_require( ( 0 === $config['date_repeat_days'] || null !== $config['date_due_on'] ) && ( 0 === $config['elapsed_seconds'] || null !== $config['baseline_at'] ) );
		foreach ( array( 'odometer', 'engine' ) as $kind ) {
			self::tqh_integer( $config[ $kind . '_interval_milli' ], 0, 9000000000000 );
			if ( null !== $config[ $kind . '_due_milli' ] ) {
				self::tqh_integer( $config[ $kind . '_due_milli' ], 0, 9000000000000 );
			}
			TQH_Data::tqh_require( 0 === $config[ $kind . '_interval_milli' ] || null !== $config[ $kind . '_due_milli' ] );
		}
		$has_trigger = null !== $config['date_due_on'] || 0 < $config['elapsed_seconds'] || null !== $config['odometer_due_milli'] || null !== $config['engine_due_milli'];
		TQH_Data::tqh_require( ! $config['enabled'] || $has_trigger );
		return $config;
	}

	/**
	 * Identifies an unchanged threshold cycle independently of fresh readings or labels.
	 *
	 * @since 1.0.0
	 * @param array $schedule Persisted schedule.
	 * @return string SHA256 episode identity.
	 */
	public static function tqh_episode( array $schedule ): string {
		$config = $schedule['data']['config'];
		unset( $config['notify_owner'], $config['notify_days_before'], $config['enabled'] );
		return hash( 'sha256', TQH_Data::tqh_json( array( $schedule['id'], $schedule['vehicle_id'], $schedule['data']['service_id'], $schedule['data']['cycle'], $config ) ) );
	}

	/**
	 * Evaluates actual date, elapsed and usage facts with first-reached semantics.
	 *
	 * @since 1.0.0
	 * @param array  $config Validated configuration.
	 * @param string $now Strict current UTC timestamp.
	 * @param array  $readings Actual validated quantities, or null when unknown.
	 * @return array Due, upcoming and unknown flags with per-trigger facts.
	 */
	public static function tqh_evaluate( array $config, string $now, array $readings ): array {
		$config = self::tqh_config( $config );
		$clock  = self::tqh_instant( $now );
		$result = array(
			'due'      => false,
			'upcoming' => false,
			'unknown'  => false,
			'triggers' => array(),
		);
		if ( ! $config['enabled'] ) {
			return $result;
		}
		$zone  = new DateTimeZone( $config['timezone'] );
		$local = $clock->setTimezone( $zone );
		if ( null !== $config['date_due_on'] ) {
			$due                        = new DateTimeImmutable( $config['date_due_on'] . ' 00:00:00', $zone );
			$result['triggers']['date'] = array(
				'due'      => $local >= $due,
				'upcoming' => $local >= $due->modify( '-' . $config['notify_days_before'] . ' days' ),
				'at'       => $due->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
			);
		}
		if ( 0 < $config['elapsed_seconds'] ) {
			$due                           = self::tqh_instant( $config['baseline_at'] )->modify( '+' . $config['elapsed_seconds'] . ' seconds' );
			$result['triggers']['elapsed'] = array(
				'due'      => $clock >= $due,
				'upcoming' => $clock >= $due->modify( '-' . ( $config['notify_days_before'] * 86400 ) . ' seconds' ),
				'at'       => $due->format( 'Y-m-d H:i:s' ),
			);
		}
		foreach ( array( 'odometer', 'engine' ) as $kind ) {
			if ( null === $config[ $kind . '_due_milli' ] ) {
				continue;
			}
			$reading                     = $readings[ $kind ] ?? null;
			$known                       = is_int( $reading ) && 0 <= $reading && 9000000000000 >= $reading;
			$result['unknown']           = $result['unknown'] || ! $known;
			$result['triggers'][ $kind ] = array(
				'due'             => $known && $reading >= $config[ $kind . '_due_milli' ],
				'upcoming'        => false,
				'unknown'         => ! $known,
				'actual_milli'    => $known ? $reading : null,
				'threshold_milli' => $config[ $kind . '_due_milli' ],
			);
		}
		foreach ( $result['triggers'] as $trigger ) {
			$result['due']      = $result['due'] || $trigger['due'];
			$result['upcoming'] = $result['upcoming'] || $trigger['upcoming'];
		}
		$result['upcoming'] = $result['upcoming'] || $result['due'];
		return $result;
	}
}
