<?php
/**
 * Bounded local-file iCalendar availability parser.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validates supported recurrence rather than silently approximating busy time.
 *
 * @since 1.0.0
 */
final class TQH_Calendar_Parser {

	/**
	 * Expands a local uploaded file within one explicit bounded UTC window.
	 *
	 * Floating and date-only values use the selected IANA timezone. Unsupported
	 * recurrence, ambiguous times and custom timezone identifiers are refused.
	 * No URL, attachment, alarm or external calendar is fetched or executed.
	 *
	 * @since 1.0.0
	 * @param string $bytes Actual local uploaded ICS bytes.
	 * @param string $timezone Explicit known IANA timezone.
	 * @param string $from Inclusive UTC window start.
	 * @param string $until Exclusive UTC window end, at most 366 days later.
	 * @return array Validated digest/window and busy occurrence projections.
	 * @throws TQH_Domain_Exception On malformed, unsupported or excessive input.
	 */
	public static function tqh_parse( string $bytes, string $timezone, string $from, string $until ): array {
		TQH_Data::tqh_require( 0 < strlen( $bytes ) && 1048576 >= strlen( $bytes ) && ! str_contains( $bytes, "\0" ) && 1 === preg_match( '//u', $bytes ) && in_array( $timezone, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true ) );
		$zone  = new DateTimeZone( $timezone );
		$start = new DateTimeImmutable( TQH_API_Values::tqh_instant( $from ), new DateTimeZone( 'UTC' ) );
		$end   = new DateTimeImmutable( TQH_API_Values::tqh_instant( $until ), new DateTimeZone( 'UTC' ) );
		TQH_Data::tqh_require( $start < $end && 366 * 86400 >= $end->getTimestamp() - $start->getTimestamp() );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Required scoped vendor API property.
		$prior = TorqueHarborCalendarVendor\Sabre\VObject\Settings::$maxRecurrences;
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Required scoped vendor API property.
		TorqueHarborCalendarVendor\Sabre\VObject\Settings::$maxRecurrences = 5000;
		try {
			$calendar = TorqueHarborCalendarVendor\Sabre\VObject\Reader::read( $bytes );
			TQH_Data::tqh_require( 'VCALENDAR' === $calendar->name && '2.0' === (string) $calendar->{'VERSION'} );
			$groups          = array();
			$component_count = 0;
			foreach ( $calendar->select( 'VEVENT' ) as $event ) {
				++$component_count;
				TQH_Data::tqh_require( 1000 >= $component_count && isset( $event->{'UID'} ) && 0 < strlen( (string) $event->{'UID'} ) && 500 >= strlen( (string) $event->{'UID'} ) && isset( $event->{'DTSTART'} ) && ! isset( $event->{'EXRULE'} ) && ! ( isset( $event->{'DURATION'} ) && isset( $event->{'DTEND'} ) ) && ! ( isset( $event->{'RRULE'} ) && isset( $event->{'RDATE'} ) ) );
				foreach ( array( 'UID', 'DTSTART', 'DTEND', 'DURATION', 'RRULE', 'RECURRENCE-ID' ) as $property ) {
					TQH_Data::tqh_require( 1 >= count( $event->select( $property ) ) );
				}
				foreach ( array( 'DTSTART', 'DTEND', 'RECURRENCE-ID', 'EXDATE', 'RDATE' ) as $property ) {
					foreach ( $event->select( $property ) as $value ) {
						TQH_Data::tqh_require( ! isset( $value['RANGE'] ) );
						self::tqh_dates( $value, $zone );
					}
				}
				if ( isset( $event->{'RRULE'} ) ) {
					self::tqh_rule( $event->{'RRULE'}->getParts() );
				}
				if ( isset( $event->{'DURATION'} ) ) {
					$duration = (string) $event->{'DURATION'};
					TQH_Data::tqh_require( 1 === preg_match( '/^P(?:[0-9]{1,3}W|(?:[0-9]{1,3}D)?(?:T(?:[0-9]{1,4}H)?(?:[0-9]{1,5}M)?(?:[0-9]{1,6}S)?)?)$/D', $duration ) && ! in_array( $duration, array( 'P', 'PT' ), true ) && ( $event->{'DTSTART'}->hasTime() || ! str_contains( $duration, 'T' ) ) );
				}
				$groups[ hash( 'sha256', (string) $event->{'UID'} ) ][] = $event;
			}
			TQH_Data::tqh_require( 0 < $component_count );
			$events = array();
			foreach ( $groups as $digest => $components ) {
				$master    = null;
				$overrides = array();
				foreach ( $components as $event ) {
					if ( ! isset( $event->{'RECURRENCE-ID'} ) ) {
						TQH_Data::tqh_require( null === $master );
						$master = $event;
					} else {
						$stamp = $event->{'DTSTART'}->getDateTime( $zone )->getTimestamp();
						TQH_Data::tqh_require( ! isset( $overrides[ $stamp ] ) );
						$overrides[ $stamp ] = $event;
					}
				}
				TQH_Data::tqh_require( null !== $master );
				$iterator = new TorqueHarborCalendarVendor\Sabre\VObject\Recur\EventIterator( $components, null, $zone );
				$iterator->fastForward( $start );
				while ( $iterator->valid() && $iterator->getDtStart() < $end ) {
					$begin  = $iterator->getDtStart();
					$source = $overrides[ $begin->getTimestamp() ] ?? $master;
					if ( $source->{'DTSTART'}->hasTime() ) {
						$original = $source->{'DTSTART'}->getDateTime( $zone );
						$local    = $begin->setTimezone( $original->getTimezone() );
						if ( $source === $master && isset( $master->{'RRULE'} ) ) {
							$parts = $master->{'RRULE'}->getParts();
							$hours = isset( $parts['BYHOUR'] ) ? array_map( 'intval', is_array( $parts['BYHOUR'] ) ? $parts['BYHOUR'] : explode( ',', (string) $parts['BYHOUR'] ) ) : array( (int) $original->format( 'G' ) );
							TQH_Data::tqh_require( in_array( (int) $local->format( 'G' ), $hours, true ) && $local->format( 'i:s' ) === $original->format( 'i:s' ) );
						}
						self::tqh_unique_local( $local );
					}
					$finish = $iterator->getDtEnd();
					if ( isset( $source->{'DURATION'} ) ) {
						$finish = $begin->add( new DateInterval( (string) $source->{'DURATION'} ) );
					} elseif ( ! $source->{'DTSTART'}->hasTime() ) {
						$days = isset( $source->{'DTEND'} ) ? (int) $source->{'DTSTART'}->getDateTime( $zone )->diff( $source->{'DTEND'}->getDateTime( $zone ) )->format( '%r%a' ) : 1;
						TQH_Data::tqh_require( 0 < $days && 366 >= $days );
						$finish = $begin->modify( '+' . $days . ' days' );
					}
					TQH_Data::tqh_require( $begin < $finish );
					if ( 'CANCELLED' !== strtoupper( (string) $source->{'STATUS'} ) && 'TRANSPARENT' !== strtoupper( (string) $source->{'TRANSP'} ) && $finish > $start ) {
						$events[] = array(
							'uid_digest' => $digest,
							'start_at'   => ( $begin < $start ? $start : $begin )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
							'end_at'     => ( $finish > $end ? $end : $finish )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
						);
						TQH_Data::tqh_require( 1000 >= count( $events ) );
					}
					$iterator->next();
				}
			}
			$unique = array();
			foreach ( $events as $event ) {
				$unique[ $event['uid_digest'] . ':' . $event['start_at'] . ':' . $event['end_at'] ] = $event;
			}
			$events = array_values( $unique );
			usort( $events, static fn( array $a, array $b ): int => array( $a['start_at'], $a['end_at'], $a['uid_digest'] ) <=> array( $b['start_at'], $b['end_at'], $b['uid_digest'] ) );
			return array(
				'source_digest' => hash( 'sha256', $bytes ),
				'timezone'      => $timezone,
				'from'          => $from,
				'until'         => $until,
				'events'        => $events,
			);
		} catch ( TQH_Domain_Exception $error ) {
			throw $error;
		} catch ( Throwable $error ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_calendar_parse', TQH_Guarded_Messages::tqh_get( 'This calendar file is malformed, unsupported or exceeds the import limits.', 'torqueharbor' ) );
		} finally {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Restore the exact scoped vendor API property.
			TorqueHarborCalendarVendor\Sabre\VObject\Settings::$maxRecurrences = $prior;
		}
	}

	/**
	 * Refuses unsupported recurrence fields instead of silently ignoring them.
	 *
	 * @since 1.0.0
	 * @param array $rule Parsed recurrence fields.
	 * @return void
	 */
	private static function tqh_rule( array $rule ): void {
		$fields    = array(
			'DAILY'   => array( 'BYDAY', 'BYHOUR', 'BYMONTH' ),
			'WEEKLY'  => array( 'BYDAY', 'BYHOUR', 'WKST' ),
			'MONTHLY' => array( 'BYMONTHDAY', 'BYDAY', 'BYSETPOS' ),
			'YEARLY'  => array( 'BYMONTH', 'BYYEARDAY', 'BYWEEKNO', 'BYMONTHDAY', 'BYDAY' ),
		);
		$frequency = $rule['FREQ'] ?? '';
		TQH_Data::tqh_require( is_string( $frequency ) && isset( $fields[ $frequency ] ) && array() === array_diff( array_keys( $rule ), array_merge( array( 'FREQ', 'INTERVAL', 'COUNT', 'UNTIL' ), $fields[ $frequency ] ) ) && ! ( isset( $rule['COUNT'] ) && isset( $rule['UNTIL'] ) ) );
		foreach ( array(
			'COUNT'    => 5000,
			'INTERVAL' => 366,
		) as $key => $maximum ) {
			if ( isset( $rule[ $key ] ) ) {
				TQH_Data::tqh_require( 1 === preg_match( '/^[1-9][0-9]{0,3}$/D', (string) $rule[ $key ] ) && $maximum >= (int) $rule[ $key ] );
			}
		}
		if ( 'YEARLY' === $frequency && ( isset( $rule['BYMONTHDAY'] ) || isset( $rule['BYDAY'] ) ) ) {
			TQH_Data::tqh_require( isset( $rule['BYMONTH'] ) );
		}
		foreach ( array(
			'BYMONTH'    => 12,
			'BYHOUR'     => 23,
			'BYMONTHDAY' => 31,
			'BYSETPOS'   => 366,
			'BYYEARDAY'  => 366,
			'BYWEEKNO'   => 53,
		) as $field => $maximum ) {
			if ( ! isset( $rule[ $field ] ) ) {
				continue;
			}
			$values = is_array( $rule[ $field ] ) ? $rule[ $field ] : explode( ',', (string) $rule[ $field ] );
			foreach ( $values as $value ) {
				TQH_Data::tqh_require( is_scalar( $value ) && 1 === preg_match( '/^-?[0-9]{1,3}$/D', (string) $value ) && abs( (int) $value ) <= $maximum && ( 'BYHOUR' === $field ? 0 <= (int) $value : 0 !== (int) $value ) && ( in_array( $field, array( 'BYMONTH', 'BYHOUR' ), true ) ? 0 <= (int) $value : true ) );
			}
		}
		if ( isset( $rule['BYDAY'] ) ) {
			$days = is_array( $rule['BYDAY'] ) ? $rule['BYDAY'] : explode( ',', (string) $rule['BYDAY'] );
			foreach ( $days as $day ) {
				TQH_Data::tqh_require( is_string( $day ) && 1 === preg_match( '/^(?:-?[1-5])?(MO|TU|WE|TH|FR|SA|SU)$/D', $day ) && ( in_array( $frequency, array( 'MONTHLY', 'YEARLY' ), true ) || 2 === strlen( $day ) ) );
			}
		}
		if ( isset( $rule['WKST'] ) ) {
			TQH_Data::tqh_require( in_array( $rule['WKST'], array( 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' ), true ) );
		}
		if ( isset( $rule['UNTIL'] ) ) {
			$value = $rule['UNTIL'];
			TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '/^[0-9]{8}(?:T[0-9]{6}Z)?$/D', $value ) );
			$format = 8 === strlen( $value ) ? 'Ymd' : 'Ymd\THis\Z';
			$date   = DateTimeImmutable::createFromFormat( '!' . $format, $value, new DateTimeZone( 'UTC' ) );
			TQH_Data::tqh_require( false !== $date && $date->format( $format ) === $value );
		}
	}

	/**
	 * Rejects normalized impossible or ambiguous local dates before expansion.
	 *
	 * @since 1.0.0
	 * @param object       $property Actual date property from the scoped parser.
	 * @param DateTimeZone $fallback Explicit timezone for floating/date-only values.
	 * @return void
	 */
	private static function tqh_dates( object $property, DateTimeZone $fallback ): void {
		$identifier = isset( $property['TZID'] ) ? (string) $property['TZID'] : $fallback->getName();
		TQH_Data::tqh_require( in_array( $identifier, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true ) );
		foreach ( $property->getParts() as $value ) {
			TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '/^[0-9]{8}(T[0-9]{6}Z?)?$/D', $value ) );
			$utc    = str_ends_with( $value, 'Z' );
			$zone   = new DateTimeZone( $utc ? 'UTC' : $identifier );
			$format = 8 === strlen( $value ) ? 'Ymd' : ( $utc ? 'Ymd\THis\Z' : 'Ymd\THis' );
			$date   = DateTimeImmutable::createFromFormat( '!' . $format, $value, $zone );
			TQH_Data::tqh_require( false !== $date && $date->format( $format ) === $value );
			if ( ! $utc ) {
				$naive   = DateTimeImmutable::createFromFormat( '!' . $format, $value, new DateTimeZone( 'UTC' ) )->getTimestamp();
				$offsets = array_unique( array_column( $zone->getTransitions( $date->getTimestamp() - 86400, $date->getTimestamp() + 86400 ), 'offset' ) );
				$matches = 0;
				foreach ( $offsets as $offset ) {
					$candidate = ( new DateTimeImmutable( '@' . ( $naive - $offset ) ) )->setTimezone( $zone );
					if ( $candidate->format( 'Ymd\THis' ) === ( 8 === strlen( $value ) ? $value . 'T000000' : $value ) ) {
						++$matches;
					}
				}
				TQH_Data::tqh_require( 1 === $matches );
			}
		}
	}

	/**
	 * Refuses an expanded occurrence in an ambiguous local clock interval.
	 *
	 * @since 1.0.0
	 * @param DateTimeImmutable $date Actual expanded local occurrence.
	 * @return void
	 */
	private static function tqh_unique_local( DateTimeImmutable $date ): void {
		$zone        = $date->getTimezone();
		$transitions = $zone->getTransitions( $date->getTimestamp() - 86400, $date->getTimestamp() + 86400 );
		if ( false === $transitions ) {
			return;
		}
		$naive   = DateTimeImmutable::createFromFormat( '!Ymd\THis', $date->format( 'Ymd\THis' ), new DateTimeZone( 'UTC' ) )->getTimestamp();
		$matches = 0;
		foreach ( array_unique( array_column( $transitions, 'offset' ) ) as $offset ) {
			$candidate = ( new DateTimeImmutable( '@' . ( $naive - $offset ) ) )->setTimezone( $zone );
			if ( $candidate->format( 'Ymd\THis' ) === $date->format( 'Ymd\THis' ) ) {
				++$matches;
			}
		}
		TQH_Data::tqh_require( 1 === $matches );
	}
}
